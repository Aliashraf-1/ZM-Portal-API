# AI assessment engine release (2026-12-30)

## Deployment contract and data protection

Backend first, frontend second. Both use their existing GitHub main to Hostinger rollout. The new public read-only backend release marker is 2026-12-30-ai-assessment-engine. No live credentials, application key, storage paths or prior records are replaced.

The only new table is training_ai_generation_jobs, created by a fixed idempotent schema initializer after an authenticated administrator submits a valid, configured AI generation request. Existing tables are not altered. To prepare it explicitly, use the existing production PHP/Laravel runtime:

    php artisan portal:health
    php artisan portal:prepare-ai-assessments
    php artisan portal:health

Alternatively apply only this migration after reviewing the current database and backup:

    php artisan migrate --path=database/migrations/2026_12_30_110000_create_training_ai_generation_jobs_table.php --force

Do not run blanket historical migrations, reset/refresh/seed commands, key generation, storage relocation or cleanup. The migration down operation is deliberately disabled. A malformed preexisting AI job table or insufficient DDL privilege is reported without repair. Record a verified backup and representative existing record/file checks before any risky production action. The normal LMS health endpoint is read-only and does not require an AI key or AI table.

## AI provider setup

Use a valid, appropriately scoped key from your own AI provider account and billing project. This release uses the OpenAI-compatible chat/completions protocol. Default model: gpt-4o-mini. A different model/provider must support JSON object response_format, temperature and max_tokens parameters. Set these in the existing backend environment (never in a browser bundle or Git commit):

    OPENAI_API_KEY=<your restricted backend-only key>
    OPENAI_BASE_URL=https://api.openai.com/v1
    OPENAI_MODEL=gpt-4o-mini
    AI_MAX_QUESTIONS=200
    AI_BATCH_SIZE=5
    AI_DAILY_CALLS_PER_ADMIN=100
    AI_BATCH_OUTPUT_TOKENS=6000
    AI_BATCH_TIMEOUT_SECONDS=25
    AI_ENGINE_SOURCE_CHARACTERS=120000
    AI_MAX_PDF_BYTES=20971520
    AI_DAILY_REVIEW_CALLS_PER_ADMIN=20

Allowed maximum question count is configurable between 25 and 500; individual requests can be 1 or more. Batch size 1–10, daily generation calls 1–500 per administrator, with per-job call budgets. Usage totals represent provider-reported tokens, not a monetary invoice. Unknown usage calls are tracked separately. Review suggestions and the 64-token connection probe have their own limits. Use provider-side spending limits as well. Refresh the existing Laravel configuration cache if applicable; do not create a new .env or change APP_KEY.

After signing in as an administrator, open Training > a module > AI Assessment Engine. Check provider settings and use Test AI connection. This sends a bounded request to the configured provider; it does not generate or publish an assessment. A configured key is not proof of connectivity. The ChatGPT subscription does not include AI API credits.

## Learning sources and privacy

Uploaded searchable PDFs, selected saved or pasted video transcripts, explicit module descriptions and section content, and custom plain text (including UTF-8 TXT uploads) are supported. The old source-only quick generator is retained for backward compatibility. The advanced engine supports more than 20 questions, mixed formats, configurable language/difficulty/style, question-level marks, timed attempts and administrative review. External PDF URLs are not downloaded. Binary Word documents must first be converted to searchable PDF or plain text. Automatic video transcription is not included.

Only explicitly selected source excerpts are sent to the configured external AI provider. Do not send confidential material unless this processing is approved. Source text, question audit versions and generation state are kept in the private server database; define a retention policy and include this table in future backups. Quotes must exist verbatim in source excerpts; this is an evidence check, not a guarantee of factual or pedagogical accuracy. Administrators must review every question before publishing.

Optional local OCR defaults to disabled. Enable only on a host with vetted Poppler (pdfinfo, pdftoppm), Tesseract, the required language packs and proc_open:

    AI_OCR_ENABLED=true
    AI_OCR_PDFINFO=/usr/bin/pdfinfo
    AI_OCR_PDFTOPPM=/usr/bin/pdftoppm
    AI_OCR_TESSERACT=/usr/bin/tesseract
    AI_OCR_LANGUAGES=eng+urd
    AI_OCR_MAX_PAGES=10
    AI_OCR_TIMEOUT_SECONDS=45

OCR is bounded, private and temporary; original PDFs are not rewritten. If OCR tools are unavailable, use a searchable PDF or verified plain text. Configure PHP/proxy execution limits to allow the chosen bounded extraction/provider timeout. OCR is not automatically provisioned on shared hosting.

## Verification and operating limits

- Backend tests use isolated databases and simulated provider responses. Frontend tests exercise the production build, Chromium and mobile WebKit with fixture APIs.
- Generation preserves successful batches, supports explicit resume and pause, and never automatically republishes. In-flight provider calls may still incur charges on pause or a lost connection.
- Draft extensions and selected-question regeneration are allowed only for unpublished, unattempted assessments. Prior regenerated-question versions are retained in the job audit.
- The administrator reviews descriptive answers and explicitly finalizes results. AI suggestions are advisory; objective and weighted marks are checked on the server. Passing uses exact points, not rounded percentages. Historical results are not regraded.
- Timed attempts have server-issued deadlines. They require an explicit start and are not automatically submitted when the timer expires. An expired attempt is recorded on the next start; learners must submit before expiry. Browser drafts are tab-local, not an automatic cross-device save system.
- Existing training access and progression rules are preserved; section assessments require their own section learning time and required resources. This does not add a new organization-wide pass-to-unlock policy.
- Live provider credentials, real OCR binaries, authenticated live learner/admin flows, physical phone testing and hosting backups must be independently verified. No production credentials or data are used by CI.

Roll back code only, frontend first, without deleting the new table, storage or new historical attempts. Do not downgrade to old grading code after allowing learners to attempt newly published mixed-format assessments without a compatibility review.
