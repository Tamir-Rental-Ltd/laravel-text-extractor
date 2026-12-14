<?php

/**
 * @return array{
 *     default: string,
 *     requests_per_second: int|string,
 *     retry: array{
 *         max_attempts: int|string,
 *         retry_after_hours: int|string,
 *         reminder_interval_days: int|string,
 *     },
 *     providers: array{
 *         koncile_ai: array{
 *             url: ?string,
 *             key: ?string,
 *             webhook_secret: ?string,
 *             alert_recipients: ?string,
 *         },
 *     },
 * }
 */
return [
    'default' => env('EXTRACTION_PROVIDER', 'koncile_ai'),

    // Maximum provider requests per second across all processes; 0 disables throttling.
    'requests_per_second' => env('EXTRACTION_REQUESTS_PER_SECOND', 1),

    // Used by the nightly document-extraction:backfill command.
    'retry' => [
        // Automatic resubmissions before an extraction is reported as stuck.
        'max_attempts' => env('EXTRACTION_RETRY_MAX_ATTEMPTS', 2),
        // Idle hours before an unfinished extraction is resubmitted or reported.
        'retry_after_hours' => env('EXTRACTION_RETRY_AFTER_HOURS', 23),
        // Days before a still-stuck extraction is listed again in the alert.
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
