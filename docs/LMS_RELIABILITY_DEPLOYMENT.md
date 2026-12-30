# Deploying the LMS reliability release

**Release marker:** `2026-12-30-pdf-delivery`

The PDF follow-up release preserves all existing file locations and database records. The frontend serves its matching PDF.js worker as a versioned `.js` asset so Hostinger returns a JavaScript MIME type. The backend restores delivery of PDF records whose existing `storage_disk` is `local`: serializers return `/api/training/resources/{id}/content`, and every request requires authentication and the existing role/module/section/resource access checks. Public PDFs keep their existing `/storage/...` URLs. No migration, file move, public-link fallback, or new storage permission is required.

Deploy this backend before the matching frontend so the authenticated private-PDF URL is available. The frontend must send its existing bearer token only to the exact same-origin PDF endpoint, including range requests and downloads. The endpoint returns inline `application/pdf`, private/no-store caching, and supports GET/HEAD and byte ranges. Unauthorized/locked requests remain denied; missing or invalid stored files receive controlled JSON errors. Automatic AI source extraction also honors the recorded PDF disk.


**Backend:** `https://api.zameendost.online`

**Frontend:** `https://zameendost.online`

This checklist updates the existing installation. It is not a fresh-database setup guide. Deploy the approved frontend and backend revisions together, with their matching lock files and dependencies.

## 1. Record and preserve the current installation

Before replacing code, record the current frontend/backend commit IDs and keep a recoverable copy of the deployed code. Verify that the existing database and uploaded media have current backups through the hosting backup process.

Preserve these live resources in place:

- The current database and all users, roles, modules, questions, attempts and progress.
- Existing uploads, especially `storage/app/public/training/`, and the current `public/storage` link or equivalent configured mapping.
- The existing `.env`, `APP_KEY`, database connection values and hosting environment settings.
- Any provider secrets configured on the server.

The backend bootstrap uses the existing parent-directory `.env` when one is present; otherwise it supports a project-local `.env`. Inspect the existing layout rather than moving or duplicating that file. Replacing application code must not replace the live storage directory with an empty checkout or overwrite local configuration.

**This release has no new migrations or seeders to run.** Do not run `key:generate`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate --seed`, `db:seed`, a schema import, or a blanket `migrate --force` during this update. Some older migrations contain data backfills; they are not a safe general repair for a populated installation.

## 2. Stage the backend code and matching dependencies

Use PHP 8.2 or newer for both CLI commands and the website runtime. From the staged backend directory, when Composer is available:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
```

These commands use the committed `composer.lock`. Do not run `composer update` or ignore platform requirements to force an installation. This repository retains production `vendor/` files for the existing hosting workflow; a deployment without Composer must include the complete matching production vendor tree from the approved release. Do not combine old vendor/autoload files with new application code.

Preserve the existing web routing. Laravel's public entry point must handle requests; the repository includes the current root-to-`public/` rewrite used by the hosting layout. Do not expose `.env`, framework source or vendor files as downloadable content. Do not change the existing document root merely to follow a generic installation tutorial.

Check that the PHP/web-server account can write `storage/` and `bootstrap/cache/`. Keep the existing upload mapping. If `public/storage` is absent and `storage/app/public` is confirmed as the correct existing upload directory, create the missing link:

```sh
php artisan storage:link
```

Do not force-replace an existing directory or link. Resolve any different existing storage layout before proceeding.

Refresh filesystem-backed application metadata and configuration:

```sh
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan package:discover --ansi
php artisan config:cache
```

These operations rebuild Laravel configuration/package/view/route files; they do not migrate or seed business data. Do not add a generic `cache:clear`/`optimize:clear` step when the live cache store has not been checked: that command can flush a shared application cache and may use a database-backed cache store.

The revised `composer setup` script contains only package discovery, storage-link creation and `portal:health`; the explicit steps above make existing storage handling easier to review.

## 3. Check backend readiness before switching traffic

Run:

```sh
php artisan portal:health
```

Required checks are PHP support, configured application key, installed PDF parser, database connectivity, expected existing schema and writable public-upload storage. Exit status zero means these checks passed. A nonzero status means the release is not ready. AI configuration is reported separately; a missing AI key does not disable manual question editing or make core readiness fail.

The command performs inspection only: no migration, repair, seeding, record update or remote AI request. It reports specific missing tables/columns locally. The limited public check is:

```sh
curl --fail --silent --show-error https://api.zameendost.online/api/health
```

Expected JSON for this release:

```json
{"status":"ok","release":"2026-12-30-pdf-delivery"}
```

HTTP 503 means one or more readiness checks failed; use the CLI output and private application logs for detail. A different release marker or missing endpoint means the expected code/routing has not been verified. A 200 health response does not prove that existing PDFs, authentication, provider access or browser interactions all work; perform the functional checks below as well.

### If required existing schema is missing

Keep the prior working release available while diagnosing the discrepancy. Collect the read-only output of:

```sh
php artisan portal:health
php artisan migrate:status
php artisan route:list --path=api
```

Compare missing items with the versioned schema definitions and the actual database table/column/index inventory. A migration-status row alone does not prove that every operation completed successfully.

Prepare a narrowly scoped additive repair for only the confirmed missing items, validate it against a disposable copy, and review it as a separate database change. Preserve all existing rows and historical results. Do not rerun old migrations indiscriminately, import a replacement schema, mark unexecuted migrations as complete, or run seeders to make the error disappear. This release does not automatically repair an unknown production schema.

## 4. Build and deploy the frontend separately

The frontend is a separate Next.js repository and Node application. Use Node.js 20.9 or newer as declared by its package configuration. Configure this server-side hosting/build variable before building:

```dotenv
LARAVEL_API_ORIGIN=https://api.zameendost.online
```

Then, in the frontend checkout:

```sh
npm ci
npm run build
```

Deploy the built revision and restart the existing Node application using its `npm run start` start command and the host's existing port configuration. The install/build hooks copy the PDF.js worker and supporting assets from the installed PDF.js package; do not manually substitute a worker from another release.

The frontend requires the Next.js server runtime because `/api/*` and `/storage/*` are proxied to Laravel. A static-file-only upload does not execute those rewrites. Preserve existing frontend environment settings. Provider API keys belong only on the backend, never in browser-exposed environment variables.

After the frontend restart, verify the proxy reaches the same backend release:

```sh
curl --fail --silent --show-error https://zameendost.online/api/health
```

A backend-only deployment does not update the viewer, role form or browser test UI. A frontend-only deployment does not update role validation, assessment grading or readiness logic.

## AI generation configuration

The configuration below matches `config/services.php`. Set it in the existing backend environment, keeping the real key private:

| Variable | Default / meaning |
| --- | --- |
| `OPENAI_BASE_URL` | `https://api.openai.com/v1`; the implementation appends `/chat/completions`. |
| `OPENAI_API_KEY` | No default; leave empty to disable AI generation while retaining manual authoring. |
| `OPENAI_MODEL` | `gpt-4o-mini`; choose a model actually available to the configured provider account. |
| `OPENAI_TIMEOUT_SECONDS` | `60`; provider timeout is bounded to 10–120 seconds by the service. |
| `AI_MAX_SOURCE_CHARACTERS` | `60000`; combined selected text limit, bounded to 1,000–120,000 characters. |
| `AI_MAX_PDF_BYTES` | `20971520` (20 MiB); subject to the extractor's hard limit. |

After an authorized environment change, rebuild the Laravel configuration cache. A readiness report that says the provider is configured checks key presence; it does not validate provider credentials, quota, model availability or billing. Provider failures return a useful error without creating a partial test. Requests are not automatically retried.

### Source and publication workflow

1. Select the actual PDF/video resources belonging to the module. Upload linked PDFs as module resources before using them for generation; the generator does not download external PDF URLs.
2. For PDFs, use searchable text. Image-only scans need OCR before upload. The viewer may display a scanned PDF even when it has no text suitable for generation.
3. For each video, supply its actual transcript or captions as plain text, SRT or WebVTT. Video titles and URLs are not substitutes for source content; this release does not automatically transcribe video audio.
4. Generate a new draft, then review the questions, answer choices, correct answers, pass mark and settings. Explicitly publish the displayed test when ready.
5. The latest published module/final test becomes active. Creating a draft leaves the existing published test available. Older tests and attempts remain stored, and existing earned module passes remain valid.

Generation does not replace current questions, copy old attempts into a new test, reset progress or regrade history. Historical review uses saved snapshots. One-time answer locking starts after the first submitted attempt, so a later failed locked attempt cannot be made editable by reloading. Malformed existing questions or lock history produce an administrator-facing repair need rather than an automatic data rewrite.

## 5. Functional verification

First use existing read-only views: sign in, load modules and role lists, open an existing uploaded PDF, change PDF pages and zoom, and inspect saved learner results. Check that the worker and PDF requests succeed and the viewer leaves its loading state.

Verify role creation/editing, empty section assignments, assessment submission and AI draft generation on staging with disposable accounts/content. These operations create or change application data; do not perform them against real learners merely to test deployment. Use explicitly designated production test accounts/content only if that live smoke test has been authorized.

For learning-time checks, use a test learner. The course page owns one heartbeat. PDF resource credit requires visible, successfully rendered content; video resource credit requires visible playback. Hidden pages do not earn resource time. Existing saved counters are retained. Confirm that reaching a resource's required time refreshes the next item's availability.

Application access checks hide restricted sections and redact locked resource URLs. Existing files already served publicly under `/storage` remain public at the web-server level; this release does not move, remove or change permissions on stored uploads.

## 6. Code-only rollback

If the release fails verification, restore the recorded previous frontend/backend code revisions together with their matching lock files and production dependencies. Preserve the current database, uploads, environment files and application key, including any legitimate new activity recorded since deployment.

Rebuild the previous frontend and restart its Node application; rebuild the backend's filesystem configuration/package caches as above. Verify the previous release's expected routes and existing read paths. Rollback restores the previous code's behavior, including its known limitations.

Do not use `migrate:rollback`, delete new attempts, run seeders, regenerate the application key or restore an old database snapshot as a routine code rollback. This release introduces no schema change requiring reversal. Any database restoration is a separate recovery decision with its own data-loss implications.
