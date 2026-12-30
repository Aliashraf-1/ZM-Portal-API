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

## Deployment gate — do not merge into auto-deploy main yet

The only new schema operation is the additive migration:

`database/migrations/2026_12_30_100000_create_training_video_progress_table.php`

It creates `training_video_progress` and does not backfill or modify existing records. Do not run blanket migrations: earlier migration files include historical record updates. The new release health check intentionally reports unavailable until this table exists. The existing application must continue serving until the database and both storage-disk backups have been verified, and a pre-change baseline recorded.

1. Record exact current deployed frontend/backend commits and verify recoverable backups of DB, uploads on both disks and configuration. Restore-test only in isolation. Record representative historical resource paths, checksums, progress and attempt IDs and values.
2. Stage the approved backend release in an isolated staging checkout using its existing configuration; run the new migration on the staging database only and run the automated suites plus authenticated tests with isolated fixtures.
3. After backup and baseline verification, stage the new migration file with the production application's existing configuration and apply **only that file** from the approved checkout: `php artisan migrate --path=database/migrations/2026_12_30_100000_create_training_video_progress_table.php --force`. Confirm that the new table exists and no other migration ran.
4. Publish backend code first and verify `php artisan portal:health` and `/api/health` report `2026-12-30-learning-lifecycle`, then publish the matching frontend code. Coordinate the brief transition: older clients cannot send the new required video interval payload, so users must refresh. Confirm the proxy forwards the playback cookie and byte-range responses.
5. Test authenticated viewing and reading, real uploaded video playback, exact saved position, repeated playback and seek behavior, locked resources, assessment receipt recovery, and user history. Verify old resource paths/bytes and historical progress/attempts against the baseline.
6. Roll back code only if needed (frontend then backend). Leave the new table, existing database and uploads intact; its destructive down migration is deliberately disabled. Never restore an old production snapshot as routine code rollback.

## Important limitations and outstanding scope

- Browser telemetry is not proof of comprehension or tamper-proof evidence of viewing. The server bounds credit by elapsed time, access and unique media intervals; a determined modified client can still fabricate plausible playback telemetry.
- Existing public /storage files and external links are not made private by a signed playback route. Full direct-URL enforcement requires verified hosting-level access control and a separately planned private-storage transition that preserves existing files and links.
- Video intervals cannot reconstruct historical unique coverage. Earlier aggregate earned seconds stay intact.
- New configurable section-level assessment placement, configurable cross-section/pass-based progression, sequential/unrestricted switches, completion percentages, server-started timed attempt/draft persistence, automatic expiry finalization, multi-answer/descriptive/manual evaluation and marking extensions are not implemented in this change. Do not call this the full final LMS acceptance release.
- Physical Android/iPhone and authenticated Hostinger production checks, backup verification and migration execution require an authenticated hosting/operator session. Automated browser tests use isolated/mocked APIs and synthetic media. No production write or database migration is authorized by the CI pipeline.
