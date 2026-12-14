<?php

namespace TamirRental\DocumentExtraction\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use TamirRental\DocumentExtraction\Enums\DocumentExtractionStatusEnum;
use TamirRental\DocumentExtraction\Mail\StuckExtractionsAlert;
use TamirRental\DocumentExtraction\Models\DocumentExtraction;
use TamirRental\DocumentExtraction\Providers\KoncileAi\KoncileAiIntegration;
use TamirRental\DocumentExtraction\Services\DocumentExtractionService;

class BackfillExtractionsCommand extends Command
{
    /**
     * Upper bound on how many extractions are ever held in memory at once, both
     * while iterating and when listing them in the console or the alert email.
     */
    private const int CHUNK_SIZE = 100;

    /**
     * Hard cap for --limit so the manual batch snapshot stays bounded in memory.
     */
    private const int MAX_STUCK_LIMIT = 1000;

    protected $signature = 'document-extraction:backfill
                            {--dry-run : Preview actions without making changes}
                            {--stuck : Manually resubmit extractions stuck for over 48h or already alerted (requires --limit)}
                            {--limit= : Maximum number of stuck extractions to resubmit in this run (max 1000)}';

    protected $description = 'Resubmit stuck pending/failed document extractions to the provider';

    public function handle(DocumentExtractionService $service): int
    {
        if ($this->option('stuck') || $this->option('limit') !== null) {
            return $this->handleStuck($service);
        }

        $resubmitQuery = $this->resubmitQuery();
        $stuckQuery = $this->alertQuery();

        $resubmitCount = $resubmitQuery->clone()->count();
        $stuckCount = $stuckQuery->clone()->count();

        if ($resubmitCount === 0 && $stuckCount === 0) {
            $this->info('No pending or failed extractions found.');

            return self::SUCCESS;
        }

        if ($resubmitCount > 0) {
            $this->info("Found {$resubmitCount} extraction(s) to resubmit (at most ".$this->maxRetryAttempts().' automatic retries each):');
            $this->displayTable($resubmitQuery->clone()->limit(self::CHUNK_SIZE)->get(), $resubmitCount);
        }

        if ($stuckCount > 0) {
            $this->warn("Found {$stuckCount} stuck extraction(s) (retries exhausted, will notify via email):");
            $this->displayTable($stuckQuery->clone()->limit(self::CHUNK_SIZE)->get(), $stuckCount);
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry run complete. No changes were made.');

            return self::SUCCESS;
        }

        $submitted = 0;
        $errors = 0;

        if ($resubmitCount > 0) {
            $this->newLine();
            $this->info('Resubmitting extractions...');

            $resubmitQuery->clone()->chunkById(self::CHUNK_SIZE, function (Collection $extractions) use ($service, &$submitted, &$errors): void {
                foreach ($extractions as $extraction) {
                    $this->resubmit($extraction, $service, ['retry_attempts' => $extraction->retry_attempts + 1], $submitted, $errors);
                }
            });

            $this->newLine();
        }

        if ($stuckCount > 0) {
            $this->sendStuckAlert($stuckQuery, $stuckCount);
        }

        $this->newLine();
        $this->info("Summary: {$submitted} resubmitted, {$errors} error(s), {$stuckCount} flagged via email.");

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Manual mode: resubmit at most --limit of the oldest stuck extractions, giving each a fresh set of automatic retries.
     *
     * Includes non-retryable usage-limit (HTTP 402) failures on purpose: the operator has decided
     * to re-send them. Never scheduled, so the cap keeps Koncile usage under control.
     */
    private function handleStuck(DocumentExtractionService $service): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MAX_STUCK_LIMIT],
        ]);

        if (! $this->option('stuck') || $limit === false) {
            $this->error('--stuck must be combined with --limit=N (1 <= N <= '.self::MAX_STUCK_LIMIT.').');

            return self::FAILURE;
        }

        $stuckQuery = $this->stuckQuery();
        $stuckCount = $stuckQuery->clone()->count();

        if ($stuckCount === 0) {
            $this->info('No stuck extractions found.');

            return self::SUCCESS;
        }

        // Batch fixed up front (longest-stuck first) so resubmissions bumping updated_at cannot reorder or drop rows mid-run.
        $batchIds = $stuckQuery->clone()
            ->reorder('updated_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $batchSize = $batchIds->count();

        $this->info("Resubmitting {$batchSize} of {$stuckCount} stuck extraction(s):");
        $this->displayTable($this->batchQuery($batchIds->take(self::CHUNK_SIZE))->get(), $batchSize);

        if ($this->option('dry-run')) {
            $this->warn('Dry run complete. No changes were made.');

            return self::SUCCESS;
        }

        $submitted = 0;
        $errors = 0;

        foreach ($batchIds->chunk(self::CHUNK_SIZE) as $chunkIds) {
            foreach ($this->batchQuery($chunkIds)->get() as $extraction) {
                $this->resubmit($extraction, $service, ['retry_attempts' => 0, 'stuck_alerted_at' => null], $submitted, $errors);
            }
        }

        $remaining = $stuckQuery->clone()->count();

        $this->newLine();
        $this->info("Summary: {$submitted} resubmitted, {$errors} error(s), {$remaining} still stuck.");

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Load a slice of the manual batch, longest-stuck first.
     *
     * @param  Collection<int, int>  $ids
     */
    private function batchQuery(Collection $ids): Builder
    {
        return DocumentExtraction::query()
            ->whereIn('id', $ids)
            ->orderBy('updated_at')
            ->orderBy('id');
    }

    /**
     * Record the attempt before calling the provider, so an extraction that throws still uses up its retries.
     * The write only applies while the row keeps the status it was loaded with, so an extraction a webhook
     * completed in the meantime is skipped instead of being reset and submitted again.
     *
     * @param  array{retry_attempts: int, stuck_alerted_at?: null}  $retryState
     */
    private function resubmit(DocumentExtraction $extraction, DocumentExtractionService $service, array $retryState, int &$submitted, int &$errors): void
    {
        try {
            if ($extraction->status === DocumentExtractionStatusEnum::Failed) {
                $retryState += [
                    'status' => DocumentExtractionStatusEnum::Pending,
                    'error_message' => null,
                    'external_task_id' => null,
                ];
            }

            $extraction->fill($retryState);
            $claim = DocumentExtraction::query()
                ->whereKey($extraction->getKey())
                ->where('status', $extraction->getOriginal('status'));
            $claimed = $extraction->isDirty() ? $claim->update($extraction->getDirty()) > 0 : $claim->exists();

            if (! $claimed) {
                return;
            }

            $service->processExtraction($extraction->refresh());
            $submitted++;
        } catch (\Throwable $e) {
            $errors++;
            Log::error('Backfill extraction failed', [
                'extraction_id' => $extraction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Queue the stuck-extractions alert and stamp every alerted row, or skip both when no recipient is configured.
     *
     * The stamp skips updated_at so it does not push the row out of manual --stuck mode.
     */
    private function sendStuckAlert(Builder $stuckQuery, int $stuckCount): void
    {
        $recipients = $this->alertRecipients();

        if ($recipients === []) {
            $this->warn('No alert recipients configured (KONCILE_ALERT_RECIPIENTS); skipping alert email.');

            return;
        }

        Mail::to($recipients)
            ->queue(new StuckExtractionsAlert(
                $stuckQuery->clone()->limit(self::CHUNK_SIZE)->get(),
                $stuckCount,
                $this->reminderIntervalDays(),
            ));

        $stuckQuery->clone()->reorder()->toBase()->update(['stuck_alerted_at' => now()]);

        $this->info("Sent alert email for {$stuckCount} stuck extraction(s).");
    }

    /**
     * Addresses that receive the stuck-extractions alert, from the comma-separated config value.
     *
     * @return list<string>
     */
    private function alertRecipients(): array
    {
        return Str::of((string) config('document-extraction.providers.koncile_ai.alert_recipients'))
            ->explode(',')
            ->map(fn (string $address): string => trim($address))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Automatic resubmissions before an extraction is reported as stuck.
     */
    private function maxRetryAttempts(): int
    {
        return (int) config('document-extraction.retry.max_attempts', 2);
    }

    /**
     * Idle time before the nightly run touches an extraction. Just under a day by default,
     * so a row resubmitted last night is retried again tonight.
     */
    private function retryAfterHours(): int
    {
        return (int) config('document-extraction.retry.retry_after_hours', 23);
    }

    /**
     * How often an extraction that is still stuck is repeated in the alert.
     */
    private function reminderIntervalDays(): int
    {
        return (int) config('document-extraction.retry.reminder_interval_days', 7);
    }

    /**
     * Unfinished extractions left alone since the previous nightly run.
     */
    private function idleQuery(): Builder
    {
        return DocumentExtraction::query()
            ->where(function (Builder $query): void {
                $query->pending()->orWhere->failed();
            })
            ->where('updated_at', '<', now()->subHours($this->retryAfterHours()))
            ->orderBy('id');
    }

    /**
     * Idle extractions with automatic retries left, excluding non-retryable usage-limit failures.
     */
    private function resubmitQuery(): Builder
    {
        return $this->idleQuery()
            ->where('retry_attempts', '<', $this->maxRetryAttempts())
            ->where(function (Builder $query): void {
                $query->whereNull('error_message')
                    ->orWhere('error_message', '!=', KoncileAiIntegration::USAGE_LIMIT_ERROR_MESSAGE);
            });
    }

    /**
     * Idle extractions that automatic retries will not fix, not yet alerted or last alerted a week ago.
     */
    private function alertQuery(): Builder
    {
        return $this->idleQuery()
            ->where(function (Builder $query): void {
                $query->where('retry_attempts', '>=', $this->maxRetryAttempts())
                    ->orWhere('error_message', KoncileAiIntegration::USAGE_LIMIT_ERROR_MESSAGE);
            })
            ->where(function (Builder $query): void {
                $query->whereNull('stuck_alerted_at')
                    ->orWhere('stuck_alerted_at', '<=', now()->subDays($this->reminderIntervalDays()));
            });
    }

    /**
     * Extractions for manual resubmission: unfinished for over 48h, or already alerted.
     */
    private function stuckQuery(): Builder
    {
        return DocumentExtraction::query()
            ->where(function (Builder $query): void {
                $query->pending()->orWhere->failed();
            })
            ->where(function (Builder $query): void {
                $query->where('updated_at', '<', now()->subHours(48))
                    ->orWhereNotNull('stuck_alerted_at');
            })
            ->orderBy('id');
    }

    private function displayTable(Collection $extractions, int $total): void
    {
        $this->table(
            ['ID', 'Type', 'Status', 'External Task ID', 'Filename', 'Created At'],
            $extractions->map(fn (DocumentExtraction $e) => [
                $e->id,
                $e->type,
                $e->status->value,
                $e->external_task_id ?? '-',
                $e->filename,
                $e->created_at->format('Y-m-d H:i:s'),
            ]),
        );

        if ($total > $extractions->count()) {
            $this->line('... and '.($total - $extractions->count()).' more not shown.');
        }
    }
}
