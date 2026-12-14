<?php

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use TamirRental\DocumentExtraction\Enums\DocumentExtractionStatusEnum;
use TamirRental\DocumentExtraction\Mail\StuckExtractionsAlert;
use TamirRental\DocumentExtraction\Models\DocumentExtraction;
use TamirRental\DocumentExtraction\Providers\KoncileAi\KoncileAiIntegration;
use TamirRental\DocumentExtraction\Services\DocumentExtractionService;

beforeEach(function () {
    Mail::fake();
    config(['document-extraction.providers.koncile_ai.alert_recipients' => 'alerts@example.com']);
});

/**
 * A failed extraction that already used both automatic retries.
 *
 * @param  array<string, mixed>  $attributes
 */
function exhaustedExtraction(array $attributes = [], int $count = 1): DocumentExtraction|Collection
{
    $extractions = DocumentExtraction::factory()->count($count)->failed()->create([
        'retry_attempts' => 2,
        'updated_at' => now()->subHours(30),
        ...$attributes,
    ]);

    return $count === 1 ? $extractions->first() : $extractions;
}

/**
 * Bind a service mock whose resubmissions fail again, like a Koncile webhook reporting FAILED.
 */
function failingResubmissions(int $times): void
{
    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->times($times)->andReturnUsing(function (DocumentExtraction $extraction): void {
        $extraction->update(['status' => DocumentExtractionStatusEnum::Failed, 'error_message' => 'Provider error']);
    });
    app()->instance(DocumentExtractionService::class, $mock);
}

it('reports no pending or failed extractions when none exist', function () {
    $this->artisan('document-extraction:backfill')
        ->expectsOutputToContain('No pending or failed extractions found')
        ->assertSuccessful();
});

it('displays resubmit extractions in dry-run mode without making changes', function () {
    DocumentExtraction::factory()->pending()->create([
        'updated_at' => now()->subHours(30),
    ]);

    $this->artisan('document-extraction:backfill', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run complete')
        ->assertSuccessful();
});

it('sends alert email for extractions whose automatic retries are exhausted', function () {
    exhaustedExtraction();

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->never();
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->assertSuccessful();

    Mail::assertQueued(StuckExtractionsAlert::class);
});

it('sends the alert to every configured Koncile alert recipient', function () {
    config(['document-extraction.providers.koncile_ai.alert_recipients' => 'first@example.com, second@example.com,,']);

    exhaustedExtraction();

    $this->artisan('document-extraction:backfill')
        ->assertSuccessful();

    Mail::assertQueued(StuckExtractionsAlert::class, function (StuckExtractionsAlert $mail) {
        return $mail->hasTo('first@example.com')
            && $mail->hasTo('second@example.com')
            && count($mail->to) === 2;
    });
});

it('skips the alert email when no recipient is configured, without stamping the extraction', function () {
    config(['document-extraction.providers.koncile_ai.alert_recipients' => ' , ']);

    $extraction = exhaustedExtraction();

    $this->artisan('document-extraction:backfill')
        ->expectsOutputToContain('No alert recipients configured')
        ->assertSuccessful();

    Mail::assertNothingQueued();
    expect($extraction->fresh()->stuck_alerted_at)->toBeNull();
});

it('resubmits pending extractions between 24-48 hours old', function () {
    $extraction = DocumentExtraction::factory()->pending()->create([
        'updated_at' => now()->subHours(30),
    ]);

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->once();
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->assertSuccessful();
});

it('retries old extractions that still have automatic retries left', function () {
    $extraction = DocumentExtraction::factory()->failed()->create([
        'updated_at' => now()->subDays(50),
    ]);

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->once();
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->expectsOutputToContain('Summary: 1 resubmitted, 0 error(s), 0 flagged via email.')
        ->assertSuccessful();

    expect($extraction->fresh()->retry_attempts)->toBe(1);
    Mail::assertNothingQueued();
});

it('resets failed extractions to pending before resubmission', function () {
    $extraction = DocumentExtraction::factory()->failed()->create([
        'updated_at' => now()->subHours(30),
    ]);

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->once();
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->assertSuccessful();

    $fresh = $extraction->fresh();
    expect($fresh->status)->toBe(DocumentExtractionStatusEnum::Pending)
        ->and($fresh->error_message)->toBeNull()
        ->and($fresh->external_task_id)->toBeNull();
});

it('skips an extraction that completed after its chunk was loaded', function () {
    [$first, $second] = DocumentExtraction::factory()->count(2)->failed()->sequence(
        ['external_task_id' => 'task-1'],
        ['external_task_id' => 'task-2'],
    )->create(['updated_at' => now()->subHours(30)]);

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->once()->andReturnUsing(function () use ($second): void {
        $second->update(['status' => DocumentExtractionStatusEnum::Completed, 'error_message' => null]);
    });
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->expectsOutputToContain('Summary: 1 resubmitted, 0 error(s), 0 flagged via email.')
        ->assertSuccessful();

    $fresh = $second->fresh();
    expect($first->fresh()->retry_attempts)->toBe(1)
        ->and($fresh->status)->toBe(DocumentExtractionStatusEnum::Completed)
        ->and($fresh->external_task_id)->toBe('task-2')
        ->and($fresh->retry_attempts)->toBe(0);
});

it('ignores extractions newer than 24 hours', function () {
    DocumentExtraction::factory()->pending()->create([
        'updated_at' => now()->subHours(12),
    ]);

    $this->artisan('document-extraction:backfill')
        ->expectsOutputToContain('No pending or failed extractions found')
        ->assertSuccessful();
});

it('does not automatically retry usage-limit (HTTP 402) failures', function () {
    DocumentExtraction::factory()->failed()->create([
        'updated_at' => now()->subHours(30),
        'error_message' => KoncileAiIntegration::USAGE_LIMIT_ERROR_MESSAGE,
    ]);
    $retryable = DocumentExtraction::factory()->failed()->create([
        'updated_at' => now()->subHours(30),
        'error_message' => 'Koncile AI server error. Please try again later.',
    ]);

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')
        ->once()
        ->withArgs(fn (DocumentExtraction $extraction): bool => $extraction->is($retryable));
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->expectsOutputToContain('Found 1 extraction(s) to resubmit')
        ->assertSuccessful();
});

describe('retry limit and alert reminders', function () {
    it('retries on two nights, alerts once, then reminds weekly until handled', function () {
        $extraction = DocumentExtraction::factory()->failed()->create([
            'updated_at' => now()->subHours(30),
        ]);
        failingResubmissions(2);

        $this->artisan('document-extraction:backfill')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('document-extraction:backfill')->assertSuccessful();

        expect($extraction->fresh()->retry_attempts)->toBe(2);
        Mail::assertNothingQueued();

        $this->travel(1)->days();
        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('Summary: 0 resubmitted, 0 error(s), 1 flagged via email.')
            ->assertSuccessful();

        Mail::assertQueuedCount(1);
        expect($extraction->fresh()->stuck_alerted_at)->not->toBeNull();

        foreach (range(1, 6) as $night) {
            $this->travel(1)->days();
            $this->artisan('document-extraction:backfill')
                ->expectsOutputToContain('No pending or failed extractions found')
                ->assertSuccessful();
        }

        Mail::assertQueuedCount(1);

        $this->travel(1)->days();
        $this->artisan('document-extraction:backfill')->assertSuccessful();

        Mail::assertQueuedCount(2);
        Mail::assertQueued(StuckExtractionsAlert::class, fn (StuckExtractionsAlert $mail): bool => $mail->extractions->first()->is($extraction));
    });

    it('leaves a resubmission tonight out of the alert until it had a day to finish', function () {
        $extraction = DocumentExtraction::factory()->failed()->create([
            'retry_attempts' => 1,
            'updated_at' => now()->subHours(30),
        ]);
        failingResubmissions(1);

        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('Summary: 1 resubmitted, 0 error(s), 0 flagged via email.')
            ->assertSuccessful();

        expect($extraction->fresh()->retry_attempts)->toBe(2);
        Mail::assertNothingQueued();
    });

    it('alerts on usage-limit (HTTP 402) failures without retrying them', function () {
        $extraction = DocumentExtraction::factory()->failed()->create([
            'updated_at' => now()->subHours(30),
            'error_message' => KoncileAiIntegration::USAGE_LIMIT_ERROR_MESSAGE,
        ]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->never();
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill')->assertSuccessful();

        Mail::assertQueued(StuckExtractionsAlert::class);
        expect($extraction->fresh()->retry_attempts)->toBe(0);
    });

    it('stamps every alerted extraction, not only the listed ones', function () {
        exhaustedExtraction(count: 101);

        $this->artisan('document-extraction:backfill')->assertSuccessful();

        expect(DocumentExtraction::query()->whereNull('stuck_alerted_at')->count())->toBe(0);
    });

    it('does not alert or stamp in dry-run', function () {
        $extraction = exhaustedExtraction();

        $this->artisan('document-extraction:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 stuck extraction(s)')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        expect($extraction->fresh()->stuck_alerted_at)->toBeNull();
    });

    it('does not alert about an extraction that completed', function () {
        exhaustedExtraction(['status' => DocumentExtractionStatusEnum::Completed]);

        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('No pending or failed extractions found')
            ->assertSuccessful();
    });
});

describe('retry config', function () {
    it('alerts after the configured number of retries', function () {
        config(['document-extraction.retry.max_attempts' => 1]);
        $extraction = DocumentExtraction::factory()->failed()->create([
            'retry_attempts' => 1,
            'updated_at' => now()->subHours(30),
        ]);

        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('Summary: 0 resubmitted, 0 error(s), 1 flagged via email.')
            ->assertSuccessful();

        expect($extraction->fresh()->stuck_alerted_at)->not->toBeNull();
    });

    it('waits the configured idle hours before resubmitting', function () {
        config(['document-extraction.retry.retry_after_hours' => 48]);
        DocumentExtraction::factory()->failed()->create(['updated_at' => now()->subHours(30)]);

        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('No pending or failed extractions found')
            ->assertSuccessful();
    });

    it('reminds at the configured interval and states it in the email', function () {
        config(['document-extraction.retry.reminder_interval_days' => 3]);
        $extraction = exhaustedExtraction(['stuck_alerted_at' => now()->subDays(3)]);

        $this->artisan('document-extraction:backfill')->assertSuccessful();

        Mail::assertQueued(StuckExtractionsAlert::class, fn (StuckExtractionsAlert $mail): bool => $mail->reminderIntervalDays === 3
            && $mail->extractions->first()->is($extraction));
    });
});

describe('manual --stuck mode', function () {
    it('resubmits alerted extractions younger than 48 hours and clears their retry state', function () {
        $extraction = exhaustedExtraction(['stuck_alerted_at' => now()->subDay()]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->once();
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 3])
            ->expectsOutputToContain('Summary: 1 resubmitted, 0 error(s), 0 still stuck.')
            ->assertSuccessful();

        $fresh = $extraction->fresh();
        expect($fresh->status)->toBe(DocumentExtractionStatusEnum::Pending)
            ->and($fresh->retry_attempts)->toBe(0)
            ->and($fresh->stuck_alerted_at)->toBeNull();
    });

    it('resubmits at most --limit of the oldest stuck extractions and sends no alert', function () {
        $stuck = DocumentExtraction::factory()->count(3)->failed()->create([
            'updated_at' => now()->subHours(50),
        ]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->twice();
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 2])
            ->expectsOutputToContain('Resubmitting 2 of 3 stuck extraction(s)')
            ->expectsOutputToContain('Summary: 2 resubmitted, 0 error(s), 1 still stuck.')
            ->assertSuccessful();

        expect($stuck[0]->fresh()->status)->toBe(DocumentExtractionStatusEnum::Pending)
            ->and($stuck[1]->fresh()->status)->toBe(DocumentExtractionStatusEnum::Pending)
            ->and($stuck[2]->fresh()->status)->toBe(DocumentExtractionStatusEnum::Failed);

        Mail::assertNothingQueued();
    });

    it('resubmits the longest-stuck extractions first regardless of id order', function () {
        $newest = DocumentExtraction::factory()->failed()->create(['updated_at' => now()->subHours(50)]);
        $middle = DocumentExtraction::factory()->failed()->create(['updated_at' => now()->subHours(80)]);
        $oldest = DocumentExtraction::factory()->failed()->create(['updated_at' => now()->subHours(120)]);

        $order = [];
        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')
            ->twice()
            ->andReturnUsing(function (DocumentExtraction $extraction) use (&$order) {
                $order[] = $extraction->id;
            });
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 2])
            ->assertSuccessful();

        expect($order)->toBe([$oldest->id, $middle->id])
            ->and($newest->fresh()->status)->toBe(DocumentExtractionStatusEnum::Failed);
    });

    it('still counts a pending extraction as stuck when its resubmission throws', function () {
        DocumentExtraction::factory()->pending()->create(['updated_at' => now()->subHours(50)]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->once()->andThrow(new Exception('Connection error'));
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 5])
            ->expectsOutputToContain('Summary: 0 resubmitted, 1 error(s), 1 still stuck.')
            ->assertFailed();
    });

    it('includes usage-limit (HTTP 402) failures when resubmitting manually', function () {
        DocumentExtraction::factory()->failed()->create([
            'updated_at' => now()->subHours(50),
            'error_message' => KoncileAiIntegration::USAGE_LIMIT_ERROR_MESSAGE,
        ]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->once();
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 10])
            ->assertSuccessful();
    });

    it('leaves extractions younger than 48 hours alone', function () {
        DocumentExtraction::factory()->failed()->create([
            'updated_at' => now()->subHours(30),
        ]);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 10])
            ->expectsOutputToContain('No stuck extractions found')
            ->assertSuccessful();
    });

    it('previews without changes in dry-run', function () {
        $extraction = DocumentExtraction::factory()->failed()->create([
            'updated_at' => now()->subHours(50),
        ]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->never();
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill', ['--stuck' => true, '--limit' => 5, '--dry-run' => true])
            ->expectsOutputToContain('Dry run complete')
            ->assertSuccessful();

        expect($extraction->fresh()->status)->toBe(DocumentExtractionStatusEnum::Failed);
    });

    it('requires --stuck and --limit together', function (array $options) {
        $this->artisan('document-extraction:backfill', $options)
            ->expectsOutputToContain('--stuck must be combined with --limit=N')
            ->assertFailed();
    })->with([
        'stuck without limit' => [['--stuck' => true]],
        'limit without stuck' => [['--limit' => 5]],
        'zero limit' => [['--stuck' => true, '--limit' => 0]],
        'limit above maximum' => [['--stuck' => true, '--limit' => 1001]],
        'fractional limit' => [['--stuck' => true, '--limit' => '1.5']],
        'partially numeric limit' => [['--stuck' => true, '--limit' => '1foo']],
    ]);
});

describe('bounded memory usage', function () {
    /**
     * Regression for Nightwatch #79: the command used to `->get()` the whole
     * pending/failed backlog, which only ever grows, and hand that entire
     * collection to the console table and to the queued alert mailable.
     */
    it('never lists more than one chunk of stuck extractions, but reports the true total', function () {
        exhaustedExtraction(count: 101);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->never();
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('Found 101 stuck extraction(s)')
            ->expectsOutputToContain('... and 1 more not shown.')
            ->assertSuccessful();

        Mail::assertQueued(StuckExtractionsAlert::class, function (StuckExtractionsAlert $mail) {
            return $mail->total === 101 && $mail->extractions->count() === 100;
        });
    });

    it('resubmits every extraction when the backlog spans more than one chunk', function () {
        DocumentExtraction::factory()->count(101)->pending()->create([
            'updated_at' => now()->subHours(30),
        ]);

        $mock = Mockery::mock(DocumentExtractionService::class);
        $mock->shouldReceive('processExtraction')->times(101);
        $this->app->instance(DocumentExtractionService::class, $mock);

        $this->artisan('document-extraction:backfill')
            ->expectsOutputToContain('Summary: 101 resubmitted')
            ->assertSuccessful();
    });
});

it('returns failure exit code when resubmission errors occur, still counting the attempt', function () {
    $extraction = DocumentExtraction::factory()->pending()->create([
        'updated_at' => now()->subHours(30),
    ]);

    $mock = Mockery::mock(DocumentExtractionService::class);
    $mock->shouldReceive('processExtraction')->once()->andThrow(new Exception('Connection error'));
    $this->app->instance(DocumentExtractionService::class, $mock);

    $this->artisan('document-extraction:backfill')
        ->assertFailed();

    expect($extraction->fresh()->retry_attempts)->toBe(1);
});
