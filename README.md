# Zameen Dost Portal API

Laravel 12 API for Zameen Dost's training portal. The backend serves authentication, learner training/progress, admin course editing, media uploads, module assessments, and the existing application/quiz endpoints.

## Requirements

- PHP **8.4.1 or newer** (the `composer.json` constraint is `^8.4.1`); select PHP 8.4 on the hosting account.
- Composer 2.
- MySQL or MariaDB with InnoDB and JSON-column support.
- PHP extensions required by Laravel, including PDO MySQL, OpenSSL, Mbstring, Tokenizer, XML, Ctype, JSON, and Fileinfo.
- Optional Poppler `pdftotext` binary for extracting text from uploaded PDFs during source-based question generation. Admins can instead provide transcript/source text in the editor.

## Fresh local installation

From this repository's directory:

```sh
cp .env.example .env
composer install
```

Create the MySQL database named in `DB_DATABASE` (the example uses `zameen_dost_portal`), then edit `.env` with the local database host, port, username, and password. Also set `APP_URL` and `FRONTEND_URL` to the local backend and frontend origins.

Set a strong, unique `ADMIN_PASSWORD` before seeding. There is deliberately no shipped default password. If it is left empty, the first admin receives a random password that is not printed or recoverable; reset it by setting `ADMIN_PASSWORD` and running the seeder command below. The seeder only changes an existing admin password when `ADMIN_PASSWORD` is explicitly configured. To intentionally set or reset it, update that environment value and run `php artisan db:seed --class=DefaultAdminSeeder --force`.

```sh
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

The API will be available at `http://127.0.0.1:8000`. The database seeder creates the configured administrator and the five starter training modules. For a local setup, the Laravel development server is sufficient; production must serve the `public/` directory through a supported web server.

## XAMPP / phpMyAdmin database setup

Choose **one** schema path for a new, empty database:

1. **Laravel migrations (recommended):** create the database with `database/create_database.sql`, configure `.env`, then run `php artisan migrate --seed`.
2. **SQL import for the legacy XAMPP schema:** import `database/xampp_schema.sql` into phpMyAdmin. It creates the schema through migration `000008`; then configure `.env`, set `ADMIN_PASSWORD`, and run `php artisan migrate --force` followed by `php artisan db:seed` to apply the current additive migrations and add the admin and starter courses.

Do not import `xampp_schema.sql` over an existing installation. Back up populated databases and apply schema changes with `php artisan migrate --force` instead.

## Production bootstrap and updates

1. Point the site's document root at this repository's `public/` directory; do not expose the repository root, `.env`, or `vendor/` over HTTP.
2. Configure the hosting account for PHP 8.4 and create an empty MySQL/MariaDB database and restricted database user.
3. Create `.env` from `.env.example`. Set a private `APP_KEY` (`php artisan key:generate` once), `APP_ENV=production`, `APP_DEBUG=false`, the HTTPS `APP_URL`, database credentials, the deployed frontend `FRONTEND_URL`, and the administrator values. Keep `.env` out of source control and preserve `APP_KEY` across releases.
4. Install dependencies and apply migrations:

   ```sh
   composer install --no-dev --optimize-autoloader
   php artisan migrate --seed --force
   php artisan storage:link
   php artisan optimize:clear
   php artisan config:cache
   ```

   Run the seeder on the initial deployment when the administrator and starter courses should be created. On routine deployments, use `php artisan migrate --force`; do not re-run `db:seed` unless the admin password/reset behavior is intended.
5. Ensure `storage/` and `bootstrap/cache/` are writable by the PHP/web-server user. Keep uploaded media on persistent storage and verify that the `public/storage` link resolves correctly.

The repository's `.user.ini` sets PHP upload and execution limits for large media uploads. Hosting providers may impose additional limits; the admin interface uses chunked uploads for larger files, but PHP, the web server, and any proxy must still allow the chunk request size. New uploads use Laravel's private `local` disk and are delivered through short-lived signed API URLs; keep `storage/` private and writable. The public `.htaccess` explicitly denies `/storage/training` paths used by older uploads.

## Source-based question generation

Question generation is optional and uses an OpenAI-compatible chat-completions endpoint configured only on the API server. Set `TRAINING_AI_API_URL`, `TRAINING_AI_API_KEY`, and `TRAINING_AI_MODEL` in the API `.env`; never put these secrets in the frontend environment. Leave the values unset to disable generation—no placeholder or fabricated questions are created. Admins select PDF/video resources and should add video transcripts in the training editor; uploaded PDFs can be extracted when Poppler's `pdftotext` is installed (configure `PDFTOTEXT_BINARY` if it is not on `PATH`). Generated questions are drafts and must be reviewed, saved, and explicitly published before learners receive them.

## API outline

All endpoints are under `/api`. Authentication returns a Laravel Sanctum bearer token. Send it as `Authorization: Bearer <token>` and request JSON with `Accept: application/json`.

- `POST /api/auth/register`, `POST /api/auth/login`, `GET /api/auth/me`, `POST /api/auth/logout`
- Learner: `GET /api/training/courses`, `GET /api/training/courses/{slug}`, `GET /api/training/courses/{slug}/test`, `POST /api/training/courses/{slug}/test/start`, `POST /api/training/courses/{slug}/test/submit`, and `/api/training/progress`
- Signed resource delivery: `GET /api/training/resources/{resourceId}/content` (short-lived signed URL issued only when the learner's sequence permits access).
- Admin: `/api/admin/training-modules` and its sections, resources/uploads, tests, publication, generation, question, and attempt-history routes. `GET /api/admin/training-analytics` provides learner, course, test, and recent-activity summaries. These require an authenticated admin account.
- Existing application and applicant-quiz routes remain available; applicant tests use a per-application published snapshot so later edits do not change an in-progress submission.

## Operational checks

```sh
php artisan migrate:status
php artisan route:list --path=api
php artisan about
```

For production, keep `APP_DEBUG=false`, use HTTPS, restrict database access, back up the database and uploaded media, and check Laravel logs under `storage/logs/` when diagnosing server-side failures.
