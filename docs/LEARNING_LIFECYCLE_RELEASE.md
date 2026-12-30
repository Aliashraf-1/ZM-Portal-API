# Learning lifecycle release: staging and data safety

## Implemented behavior

- Native video reader with on-demand mount, pause on navigation/hidden tab, saved resume position.
- One shared learner page/timer for module-level materials and dedicated section pages. Section cards link to the administrator's actual resource group; default ordering remains administrator-defined.
- Video credit uses continuous normal-speed media intervals, validates a server elapsed-time budget and deduplicates coverage under the learner row lock. A seek or position-only request earns no credit. Earlier aggregate video seconds are preserved; their exact watched intervals cannot be reconstructed.
- Uploaded video playback uses a signed relative route, HttpOnly nonce cookie and active issuing Sanctum token. Access is rechecked on each stream request. This supports private stored videos without putting a bearer token in the URL.
- Required accessible resources and module time gate new module assessments; a resource assessment requires its own resource time. Module progression requires the earlier module's learning requirements. Existing recorded completion remains earned. The earlier product policy that passing a module test is a separate completion step is retained; a configurable pass-to-unlock policy is not added.
- New completed assessment attempts store an idempotency reference and hash in their result snapshots. Repeated identical submissions recover the same attempt under the learner lock. The client checks a receipt before a deliberate retry. Older attempts remain intact.
- Scoped answer drafts are retained in the current browser tab's session storage. They are not server-started timed attempts.
- Learners can browse their historical completed attempts with authorized question review, and see genuine video/PDF counters and recorded activity.
- Assessment grading continues to use the existing single-choice, true/false and short-answer modes and weighted exact passing comparison.

## Deployment and targeted schema preparation

The owner has explicitly requested deployment through the existing GitHub main / Hostinger automatic rollout and stated that there is no production data yet. Backup and authenticated hosting verification remain unavailable to the GitHub integration. No destructive command is authorized.

The only new schema is `training_video_progress`. The fixed initializer in `app/Services/VideoProgressSchema.php` creates that table only if absent, verifies its columns and unique key, and uses a database-scoped advisory lock on MySQL/MariaDB. It never runs unrelated migrations, alters existing tables, writes the migration ledger, or rewrites existing progress/media. A malformed preexisting table fails safely instead of being silently repaired.

- The configured-production Composer install hook runs `php artisan portal:prepare-video-progress --if-configured` after package discovery.
- If Hostinger only pulls the repository and does not execute Composer, a successful administrator login or a validated and authorized video-progress write runs the same idempotent initializer. No anonymous request or health check initializes schema. Login remains available if preparation fails.
- The one-file Laravel migration is also idempotent: an operator may apply it later to register it normally. Do not run blanket migrations, as historical migrations contain backfills.
- If the database account cannot create the new table, the video write returns a controlled 503. An authorized hosting operator must then run `php artisan portal:prepare-video-progress` (or the exact migration `php artisan migrate --path=database/migrations/2026_12_30_100000_create_training_video_progress_table.php --force`) using the existing configured database. No privilege escalation or database reset is required or attempted by the application.
- Deploy the backend first, followed by the frontend. The public health endpoint is read-only and reports the release marker; it may report unavailable until the new table is initialized. Existing frontend clients should refresh to use the interval protocol.
- Preserve the existing environment, application key, storage disks, uploads and all existing records. Verify actual Hostinger rollout, readiness, authenticated PDF/video viewing, assessment receipts and historical records in the live environment.
- Roll back code only (frontend then backend); leave the new table and all existing storage/data intact. The destructive down migration is deliberately disabled.

## Important limitations and outstanding scope

- Browser telemetry is not proof of comprehension or tamper-proof evidence of viewing. The server bounds credit by elapsed time, access and unique media intervals; a determined modified client can still fabricate plausible playback telemetry.
- Existing public /storage files and external links are not made private by a signed playback route. Full direct-URL enforcement requires verified hosting-level access control and a separately planned private-storage transition that preserves existing files and links.
- Video intervals cannot reconstruct historical unique coverage. Earlier aggregate earned seconds stay intact.
- New configurable section-level assessment placement, configurable cross-section/pass-based progression, sequential/unrestricted switches, completion percentages, server-started timed attempt/draft persistence, automatic expiry finalization, multi-answer/descriptive/manual evaluation and marking extensions are not implemented in this change. Do not call this the full final LMS acceptance release.
- Physical Android/iPhone and authenticated Hostinger production checks, backup verification and migration execution require an authenticated hosting/operator session. Automated browser tests use isolated/mocked APIs and synthetic media. No production write or database migration is authorized by the CI pipeline.
