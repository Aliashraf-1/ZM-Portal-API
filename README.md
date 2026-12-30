# Zameen Dost Portal API

Laravel 12 API for authentication, training, roles, media, assessments, progress and applications.

**Release: `2026-12-30-learning-lifecycle`.** The matching frontend is maintained in the separate frontend repository. Follow [the learning lifecycle release checklist](docs/LEARNING_LIFECYCLE_RELEASE.md) for the existing Hostinger installation.

## Existing installation: preserve its data

This release adds only the isolated video-progress table and requires no seeding, database reset, question replacement or historical regrading. The production Composer install hook prepares this table if absent; Git-only deployments also prepare it after a successful administrator login or a validated, authorized video-progress request. No unrelated migrations or backfills run. The optional command `php artisan portal:prepare-video-progress` performs the same limited operation. Preserve the existing database, uploaded files, environment file and application key. Install the approved code and its matching dependencies, then run the read-only readiness check.

Do not use old fresh-install instructions on the live database. In particular, do not run migration refresh/reset commands, blanket old migrations, seeders, schema imports or application-key generation as part of this update. A missing schema item needs a separate, reviewed additive repair based on the actual database inventory.

## Runtime requirements

- PHP **8.2 or newer**, with the extensions required by the committed Composer lock file. Check the actual hosting runtime with `composer check-platform-reqs --no-dev`.
- Composer 2 when installing dependencies on the host.
- The existing MySQL/MariaDB database and its existing configuration.
- Writable Laravel `storage/` and `bootstrap/cache/`, with existing uploads preserved.

`composer.lock` fixes the release dependency versions. The repository retains a matching production `vendor/` tree for the existing hosting workflow. Use `composer install --no-dev --prefer-dist --optimize-autoloader` when Composer is available; do not use `composer update` during deployment or mix dependencies from different releases.

The `composer setup` script remains limited to package discovery, storage-link creation and the readiness check. The separate production install hook prepares only the new video table. It never creates a key, seeds, or runs old migrations. The detailed checklist gives the explicit steps so an existing storage link can be inspected before any link command.

## Configuration and readiness

Keep the environment file in its current location. The bootstrap prefers the existing parent-directory `.env` used by Hostinger when present, and otherwise supports the project-local `.env`. Do not copy an example file over either location.

For this installation, the backend URL is `https://api.zameendost.online` and the frontend URL is `https://zameendost.online`. Preserve the existing database connection and `APP_KEY`; keep `APP_ENV=production` and `APP_DEBUG=false`.

```sh
php artisan portal:health
```

The command checks PHP, the application-key presence, the PDF parser, database connectivity, required schema and upload-directory readiness. It prints missing schema items and sends no AI request. It returns a nonzero exit code when a required check fails.

`GET /api/health` provides a limited public readiness response: HTTP 200 with `status: "ok"`, or HTTP 503 with `status: "unavailable"`, plus the release marker. It does not expose database details, filesystem paths or credentials. Readiness checks do not repair the installation.

## Assessments and AI generation

- Module and final tests use the latest published test. New AI tests start as drafts; an administrator reviews and explicitly publishes them. Creating a draft leaves the current published test active.
- Existing tests, questions, attempts and earned pass flags are preserved. Historical review uses saved attempt snapshots; it does not regrade against current questions.
- One-time answer locking begins after the first submitted attempt. Answers can be changed before that submission.
- AI generation reads the actual selected uploaded PDFs, or the transcript/captions supplied for each selected video. A title, external PDF URL or video URL alone is not lesson content.
- Scanned PDFs require OCR to produce searchable text before generation. Plain text, SRT and WebVTT video transcripts are accepted. Automated video transcription is not included in this release.

Existing applicant quizzes use a separate legacy schema. Prepared quizzes remain available, but reading a quiz no longer creates questions from module text and the legacy regeneration endpoint no longer replaces saved questions. If no prepared applicant quiz exists, the applicant can apply without a test; the new training-test editor is the supported PDF/video generation workflow. No quiz IDs or historical application records are migrated.

Set the optional provider configuration only on the backend. The exact environment variables, defaults and troubleshooting steps are in [the deployment checklist](docs/LMS_RELIABILITY_DEPLOYMENT.md#ai-generation-configuration).

## Development verification

Run these checks in a disposable development or CI checkout, not against the live database:

```sh
composer install
php vendor/bin/phpunit
```

The test bootstrap forces SQLite `:memory:` before Laravel starts, rejects a persistent database connection, and blocks unexpected HTTP calls. Its fixture migrations and records exist only in that isolated test database. Do not reuse a production environment file for tests.

## API outline

Endpoints are under `/api`; protected requests use Laravel Sanctum bearer tokens and `Accept: application/json`.

- Authentication: `/auth/register`, `/auth/login`, `/auth/me`, `/auth/select-role`, `/auth/logout`.
- Learning: `/training/courses`, course detail and module-test routes, `/training/tests/{id}` and submission/locked-answer routes, `/training/progress` and its heartbeat.
- Administration: `/admin/roles`, `/admin/users`, `/admin/training-modules`, section/resource/test/question routes and saved attempt review.
- Existing applications and applicant-quiz endpoints remain available.

Use `php artisan route:list --path=api` for the complete routes in the installed revision. Check Laravel logs privately when diagnosing failures; do not publish environment files or credentials.
