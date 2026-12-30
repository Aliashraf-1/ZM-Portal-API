# Upload and mobile reliability release — safe deployment gate

## Scope

The paired frontend and backend branches are both `fix/upload-mobile-safety-20261230`. The new upload receipt API uses only existing columns and a new file path namespace for future uploads. There are **no database migrations, seeders, schema modifications, existing-file relocations, or historical record backfills in this release**. Old resource URLs are unchanged.

## Mandatory release gate (Hostinger operator)

Do not merge these branches into an automatically deployed main branch until the following is documented:

1. Establish current frontend/backend deployed commit IDs and verify the automatic deployment branches. Keep these IDs for a code-only rollback.
2. In Hostinger, create or identify a consistent, recent database backup and a backup of both public and private application storage, plus the live configuration and application key. Keep these restricted to authorized operators, outside the web root. Do not include secrets in GitHub, CI, or the report.
3. Verify recovery: restore a copy of the database and sample files to **an isolated database and directory**. Never restore over production. Confirm table counts and representative file checksums, including resources on both disks and progress rows.
4. Capture a read-only baseline of existing resource IDs, module/section associations, storage disks and paths, file availability, and representative SHA-256 hashes; also capture counts of users, progress, events, and attempts. Secure the report. Compare the same existing IDs/paths after release, allowing legitimate new user activity.
5. Review the Hostinger proxy/PHP limits and logs for an actual affected module upload. Record status, response Content-Type, and sanitized correlation reference. Do not replay the original failing upload to diagnose it.
6. Confirm CI on the **exact** paired release commit IDs. The backend must be deployed first, because the frontend relies on the new read-only receipt endpoint. Confirm the health endpoint and private authenticated PDF access before frontend rollout.
7. Do not run blanket migrations, database seeders, storage-link rebuilds, storage cleanup, application key generation, or destructive SQL as part of this release. Preserve both disks, environment files, application key, and all existing records.
8. Test in staging with clearly labeled fixtures, including direct and multi-chunk uploads, lost acknowledgement, duplicate receipt replay, conflicting chunk, database failure recovery, Unicode/long names, large files, access-denied paths, PDF render/download, and mobile navigation. Production validation should be read-only until the backup and baseline are verified. Only use isolated new test resources if production writes are explicitly necessary.
9. Check sanitized Laravel events `training_upload_response` and `training_upload_exception` using the upload request reference. These record request UUID, handler, module, status/exception class and latency, not files, names, tokens, request bodies, or passwords. If the proxy produces a response before Laravel receives it, the Hostinger proxy/PHP logs remain necessary.
10. After release, verify old files and metadata against the baseline. Review error rates, health, and upload receipt responses. If a response is uncertain, look up its reference; do not issue a new upload operation for the same file. Do not manually delete a published receipt file to fix an uncertain outcome.

## Rollback

Revert the frontend code first to the last known compatible release, then backend code if needed. Keep the database and both storage disks intact. New receipt-backed files remain under the same `training/{module}/receipts/` public storage hierarchy and the old viewer can still read their standard storage URLs. Do not restore an older production database merely to roll back code: it could erase user activity created after the snapshot.

Temporary chunk cleanup is restricted to the matching authenticated operation after a saved resource has been confirmed. An interrupted operation can leave a new receipt file or temporary chunks; treat these as recovery evidence, not deletable historical data. The lock implementation assumes the repository's configured local single-server disks; verify the hosting topology and writable framework cache before release. If the server uses multiple independent storage hosts, use a shared lock/storage design instead.

## History limits

The history endpoint reads existing database activity events and counters. It does not reconstruct dates for activity that was never recorded. It hides role-restricted resources and does not supply file URLs. Stored completion dates may reflect legacy recording behavior and are not rewritten. Reports show a recent 30-day trend and paginated saved activity.

## Verification status

Repository CI runs in isolated test databases and mocked browser APIs, not the Hostinger production database. Browser mobile emulation is not a physical Android or iPhone test. Production backup, storage comparison, affected module network captures, authenticated production checks, and live rollout require an authenticated Hostinger/operator session. Do not interpret successful CI as a verified deployment.
