# Laravel Text Extractor

[![Tests](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/actions/workflows/run-tests.yml/badge.svg)](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/actions/workflows/run-tests.yml)
[![Type Coverage](https://img.shields.io/badge/type--coverage-100%25-success)](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor)
[![PHP](https://img.shields.io/badge/php-8.4%2B-blue)](https://www.php.net)
[![Laravel](https://img.shields.io/badge/laravel-13.20%2B-red)](https://laravel.com)

A Laravel package for extracting structured data from documents (images, PDFs) via OCR APIs. Ships with a [Koncile AI](https://koncile.ai) provider out of the box.

## Features

- Extract structured data from documents using OCR providers
- Fluent API — chainable `metadata()`, `force()`, and `submit()` methods
- Async processing via Laravel queues
- Pluggable provider architecture — bring your own OCR provider
- Facade for clean, expressive syntax
- Built-in model scopes for querying extractions

## Requirements

- PHP 8.4+ with the GD, EXIF and fileinfo extensions
- Laravel 13.20+

## Installation

```bash
composer require tamirrental/laravel-text-extractor
```

Run the install command to publish the config file and migration:

```bash
php artisan document-extraction:install
```

Then run the migration:

```bash
php artisan migrate
```

## Configuration

### `config/document-extraction.php`

Provider connection settings.

```php
return [
    'default' => env('EXTRACTION_PROVIDER', 'koncile_ai'),

    // Maximum provider requests per second across all processes; 0 disables throttling.
    'requests_per_second' => env('EXTRACTION_REQUESTS_PER_SECOND', 1),

    // Used by the nightly document-extraction:backfill command.
    'retry' => [
        'max_attempts' => env('EXTRACTION_RETRY_MAX_ATTEMPTS', 2),
        'retry_after_hours' => env('EXTRACTION_RETRY_AFTER_HOURS', 23),
        'reminder_interval_days' => env('EXTRACTION_RETRY_REMINDER_INTERVAL_DAYS', 7),
    ],

    'providers' => [
        'koncile_ai' => [
            'url' => env('KONCILE_AI_API_URL', 'https://api.koncile.ai'),
            'key' => env('KONCILE_AI_API_KEY'),
            'webhook_secret' => env('KONCILE_AI_WEBHOOK_SECRET'),
            // Comma-separated addresses that get the stuck-extractions alert from document-extraction:backfill.
            'alert_recipients' => env('KONCILE_ALERT_RECIPIENTS'),
        ],
    ],
];
```

Provider requests are throttled through a rate limiter stored in the application cache, so the
per-second budget is shared by every queue worker and console process on every server.
The default cache store **must be shared across all workers and servers and support atomic
locks** (Redis, or the database store with the `cache_locks` table); a per-process store such
as `array` or `file` would give each process its own budget.
Set `requests_per_second` to `0` to disable throttling; any other value must be a positive
integer, otherwise the provider refuses to boot.

The throttle is provider-agnostic: any provider can opt in with the
`TamirRental\DocumentExtraction\Concerns\ThrottlesRequests` trait and call
`awaitRequestSlot($key, $requestsPerSecond)` before each outbound request.

### Environment Variables

Add these to your `.env` file:

```env
KONCILE_AI_API_KEY=your-api-key
KONCILE_AI_WEBHOOK_SECRET=your-webhook-secret
EXTRACTION_REQUESTS_PER_SECOND=1
KONCILE_ALERT_RECIPIENTS=ops@example.com,dev@example.com
EXTRACTION_RETRY_MAX_ATTEMPTS=2
EXTRACTION_RETRY_AFTER_HOURS=23
EXTRACTION_RETRY_REMINDER_INTERVAL_DAYS=7
```

## Usage

### Basic Usage with Facade

```php
use TamirRental\DocumentExtraction\Facades\DocumentExtraction;

// Store the uploaded file
$path = $file->store('documents/car-licenses', 's3');

// Extract — creates a record and dispatches async processing
$extraction = DocumentExtraction::extract('car_license', $path)
    ->metadata([
        'template_id' => 'your-koncile-template-id',
        'folder_id' => 'optional-folder-id',         // optional
        'identifier_field' => 'license_number',       // optional — used to resolve identifier from extracted data
    ])
    ->submit();
```

The package automatically dispatches a queued job to download the file from storage, upload it to the OCR provider, and track the result.

### Metadata

The `metadata()` method accepts a key-value array that gets stored on the extraction record and passed to the provider. This is how you supply provider-specific data without any config files.

| Key | Required | Description |
|-----|----------|-------------|
| `template_id` | Yes (Koncile AI) | The OCR template ID on the provider side |
| `folder_id` | No | Optional folder/organization ID on the provider side |
| `identifier_field` | No | The field name from extracted data to use as a unique identifier (e.g. `license_number`) |

### Force Re-extraction

If an extraction already exists for a file, chain `force()` to create a new one:

```php
$extraction = DocumentExtraction::extract('car_license', $path)
    ->metadata(['template_id' => 'your-template-id'])
    ->force()
    ->submit();
```

### Conditional Force

Using the `Conditionable` trait, you can conditionally chain methods:

```php
$extraction = DocumentExtraction::extract('car_license', $path)
    ->metadata(['template_id' => 'your-template-id'])
    ->when($shouldForce, fn ($pending) => $pending->force())
    ->submit();
```

### Checking Extraction Status

```php
use TamirRental\DocumentExtraction\Enums\DocumentExtractionStatusEnum;
use TamirRental\DocumentExtraction\Models\DocumentExtraction;

$extraction = DocumentExtraction::find($id);

if ($extraction->status === DocumentExtractionStatusEnum::Completed) {
    $data = $extraction->extracted_data;
    $identifier = $extraction->identifier; // e.g. "12-345-67"
}
```

### Querying Extractions

The `DocumentExtraction` model includes useful scopes:

```php
use TamirRental\DocumentExtraction\Models\DocumentExtraction;

// Filter by status
DocumentExtraction::pending()->get();
DocumentExtraction::completed()->get();
DocumentExtraction::failed()->get();

// Filter by type or file
DocumentExtraction::forType('car_license')->get();
DocumentExtraction::forFile('documents/license.png')->get();

// Combine scopes
DocumentExtraction::forType('car_license')->completed()->latest()->first();
```

## How It Works

```
1. Your App                    2. Queue Worker               3. Provider (Koncile AI)
   │                              │                              │
   ├─ Store file to Storage       │                              │
   ├─ extract()->submit() ───────►│                              │
   │  (auto-dispatches event)     ├─ Download from Storage       │
   │                              ├─ Upload to provider ────────►│
   │                              ├─ Save external_task_id       │
   │                              │                              ├─ OCR Processing...
   │                              │                              │
   │◄─────────────── Provider webhook callback ◄────────────────┤
   ├─ Your controller handles it  │                              │
   ├─ complete() / fail()         │                              │
   │                              │                              │
   ├─ Check status / display      │                              │
```

### Extraction Lifecycle

| Stage | Status | external_task_id | extracted_data |
|-------|--------|------------------|----------------|
| Record created | `pending` | `null` | `{}` |
| Sent to provider | `pending` | `task-abc-123` | `{}` |
| Provider succeeds | `completed` | `task-abc-123` | `{...provider data}` |
| Provider fails | `failed` | `task-abc-123` | `{}` |

### Retrying Stuck Extractions

Schedule the backfill command once a night:

```php
// routes/console.php
Schedule::command('document-extraction:backfill')->dailyAt('00:00')->onOneServer()->withoutOverlapping();
```

If your app published `config/document-extraction.php` before 1.1.0, add the `alert_recipients` key shown above to it; the package's default is not merged into a published `providers` array.

Each run resubmits pending or failed extractions that have been idle for `retry.retry_after_hours` (default 23) or more, at most `retry.max_attempts` times per extraction (default 2, counted in `retry_attempts`). Usage-limit (HTTP 402) failures are never retried automatically. Extractions still unfinished after their last retry are emailed once to `KONCILE_ALERT_RECIPIENTS`, then listed again every `retry.reminder_interval_days` (default 7, tracked in `stuck_alerted_at`) until they complete or are resubmitted.

To resubmit by hand, which also resets the retry count:

```bash
php artisan document-extraction:backfill --stuck --limit=10            # stuck over 48h, or already alerted
php artisan document-extraction:backfill --stuck --limit=10 --dry-run  # preview only
```

## Handling Webhooks

The package does **not** register webhook routes — you own the entire webhook flow. Create your own controller to receive provider callbacks and use the service to update extractions:

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use TamirRental\DocumentExtraction\Services\DocumentExtractionService;

class KoncileWebhookController extends Controller
{
    public function handle(Request $request, DocumentExtractionService $service): JsonResponse
    {
        // Validate the webhook (signature verification, etc.)

        $taskId = $request->input('task_id');
        $status = $request->input('status');

        match ($status) {
            'DONE' => $service->complete(
                $taskId,
                (object) $request->all(),
                $request->input('General_fields.license_number.value', ''),
            ),
            'FAILED' => $service->fail($taskId, $request->input('error_message', 'Provider error')),
            default => null,
        };

        return response()->json(['message' => 'Webhook processed']);
    }
}
```

Then register the route in your application:

```php
// routes/api.php
Route::post('/webhooks/koncile', [KoncileWebhookController::class, 'handle']);
```

### Available Service Methods

| Method | Description |
|--------|-------------|
| `$service->complete(string $taskId, object $data, string $identifier = '')` | Mark extraction as completed with extracted data |
| `$service->fail(string $taskId, string $message)` | Mark extraction as failed with error message |

## Custom Providers

You can create your own extraction provider by implementing the `DocumentExtractionProvider` contract:

```php
<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use TamirRental\DocumentExtraction\Contracts\DocumentExtractionProvider;
use TamirRental\DocumentExtraction\Enums\DocumentExtractionStatusEnum;
use TamirRental\DocumentExtraction\Models\DocumentExtraction;

class MyCustomProvider implements DocumentExtractionProvider
{
    /**
     * Process a document extraction request.
     *
     * The provider owns the full workflow: downloading the file,
     * calling the extraction API, and updating the model.
     */
    public function process(DocumentExtraction $extraction): void
    {
        // Your extraction logic here...
        // Download file: Storage::get($extraction->filename)
        // Call your API, then update the model:

        $extraction->update([
            'status' => DocumentExtractionStatusEnum::Completed,
            'extracted_data' => (object) ['field' => 'value'],
            'identifier' => 'parsed-id',
        ]);
    }
}
```

Then register it in the service provider by extending the package's binding:

```php
// AppServiceProvider.php
use TamirRental\DocumentExtraction\Contracts\DocumentExtractionProvider;

public function register(): void
{
    $this->app->bind(DocumentExtractionProvider::class, MyCustomProvider::class);
}
```

## Events

| Event | Dispatched When |
|-------|----------------|
| `DocumentExtractionRequested` | Automatically dispatched when `extract()->submit()` creates a new extraction |

The event is dispatched internally — you don't need to dispatch it yourself. The queued listener downloads the file from storage and uploads it to the provider.

Listen for extraction completion in your app by creating your own listener that watches for model updates.

## Testing

The package ships with model factories for testing:

```php
use TamirRental\DocumentExtraction\Models\DocumentExtraction;

// Default (pending, no task ID)
$extraction = DocumentExtraction::factory()->create();

// With external task ID
$extraction = DocumentExtraction::factory()->pending()->create();

// Completed with data
$extraction = DocumentExtraction::factory()->completed()->create();

// Failed with error
$extraction = DocumentExtraction::factory()->failed()->create();

// With metadata
$extraction = DocumentExtraction::factory()->create([
    'metadata' => [
        'template_id' => 'your-template-id',
        'identifier_field' => 'license_number',
    ],
]);
```

## License

MIT
