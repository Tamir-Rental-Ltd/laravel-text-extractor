# Changelog

All notable changes to `tamirrental/laravel-text-extractor` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-14

### Added
- This changelog.
- `document-extraction:backfill` command (TR-1221). Run it nightly: it resubmits pending or failed extractions idle for 23 hours or more, at most twice each (`retry_attempts`; both configurable). Usage-limit (HTTP 402) failures are not retried. Extractions that are still unfinished go into a `StuckExtractionsAlert` email once, then again every 7 days by default (`stuck_alerted_at`). `--stuck --limit=N` resubmits up to N extractions stuck for over 48 hours or already alerted, and resets their retry count.
- `add_retry_tracking_to_document_extractions_table` migration, adding `retry_attempts` and `stuck_alerted_at`. Publish it with `php artisan vendor:publish --tag=document-extraction-migrations`.
- `retry` config: `max_attempts` (`EXTRACTION_RETRY_MAX_ATTEMPTS`, default 2), `retry_after_hours` (`EXTRACTION_RETRY_AFTER_HOURS`, default 23) and `reminder_interval_days` (`EXTRACTION_RETRY_REMINDER_INTERVAL_DAYS`, default 7).
- `providers.koncile_ai.alert_recipients` config (`KONCILE_ALERT_RECIPIENTS`): comma-separated addresses for the stuck-extractions alert. No email is sent when it is empty.

### Upgrading
- Apps with a published `config/document-extraction.php` must add `'alert_recipients' => env('KONCILE_ALERT_RECIPIENTS'),` under `providers.koncile_ai`. Laravel does not merge nested package config into a published file, so without the key no alert is sent.
- Publish and run the new migration before scheduling `document-extraction:backfill`.

### Changed
- Development dependencies moved to Pest 5 (`pestphp/pest`, `pestphp/pest-plugin-laravel`, `pestphp/pest-plugin-type-coverage`).
- `composer.json` homepage and README badges now point to the `Tamir-Rental-Ltd` GitHub organization.

## [1.0.4] - 2026-10-30

### Added
- JPEG and PNG images over 10 MB are shrunk (re-encoded as JPEG, then resized if needed) before uploading to Koncile AI; PDFs, other image formats and smaller files are sent unchanged ([#23](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/23)).

### Changed
- Requires Laravel 13.20+ (`illuminate/*` `^13.20`); Laravel 11 and 12 are no longer supported.
- Requires `intervention/image` 4.x and the `ext-gd`, `ext-exif` and `ext-fileinfo` extensions.

## [1.0.3] - 2026-08-20

### Changed
- HTTP 402 usage-limit responses from Koncile AI fail the extraction with a stable message (`USAGE_LIMIT_ERROR_MESSAGE`) and are not retried ([#22](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/22)).

## [1.0.2] - 2026-08-19

### Added
- Koncile AI uploads are throttled to a shared per-second budget (`requests_per_second` config) via the `ThrottlesRequests` trait ([#14](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/14)).

### Security
- Updated `composer.lock` to resolve open Dependabot security alerts ([#15](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/15)).
- GitHub Actions workflows use least-privilege `GITHUB_TOKEN` permissions ([#19](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/19), [#20](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/20)).

## [1.0.1] - 2026-04-15

### Added
- Laravel 13 support, alongside Laravel 11 and 12 ([#12](https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/pull/12)).

## [1.0.0] - 2026-03-05

### Added
- Initial release: `DocumentExtraction` facade and fluent `PendingExtraction` builder, `DocumentExtractionService`, `DocumentExtractionProvider` contract, `DocumentExtraction` model and factory, `DocumentExtractionRequested` event, and the Koncile AI provider.

[Unreleased]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/compare/v1.0.4...v1.1.0
[1.0.4]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/Tamir-Rental-Ltd/laravel-text-extractor/releases/tag/v1.0.0
