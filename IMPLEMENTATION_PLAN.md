# Training Portal Update — Brief Implementation Plan

## Existing architecture and verified findings

- **Backend:** Laravel 12 API with Sanctum. `EnsureAdmin` already protects `/api/admin/*`; learner course, progress, and assessment routes require authentication. Course-level progression and grading are implemented in `TrainingController`, `ProgressController`, and `TrainingAssessmentController`.
- **Frontend:** Next.js 15 with an existing learner catalogue/course page, `AuthGuard`, and Admin training editor. The editor already manages modules, sections, resources, and manual `TrainingTest` questions; it has no active generation UI.
- **Two test systems:** the newer `TrainingTest`/`TrainingQuestion` flow is for module progression. The legacy `Quiz`/`QuizQuestion` flow is used by applications. Keep both compatible.
- **Gaps found:** Admins are not exempt from learner locks; PDF/video order is not enforced; resource durations are only collected for videos; uploaded resources use public storage URLs; the heartbeat only stores aggregate time; Admin analytics do not include detailed activity or module-test attempts; and the legacy `QuizGenerator` uses course prose, invents a fallback question, and deletes questions on regeneration. No AI provider settings or automated backend tests are present.

## Implementation sequence

1. **Additive schema only:** add resource transcript/storage metadata and PDF/video learning durations, resource-scoped progress and activity events, published test snapshots/configuration, and persisted test attempts/results. Backfill current tests as published and retain existing resources/records.
2. **Enforce progression on the API:** let verified Admins bypass learner locks; compute the PDF/video sequence on the server; return protected content only for the currently unlocked sequence item; credit time using server elapsed-time caps; require resource completion as part of module progression while retaining existing course time/test requirements and route shapes.
3. **Repair generation:** accept selected PDF/video resource IDs; extract text from uploaded PDFs when `pdftotext` is configured and use Admin-supplied transcripts for PDFs/videos; call a server-configured OpenAI-compatible endpoint. If a source or AI configuration is missing, return a clear error. Remove fabricated questions and make generation additive to drafts so existing questions are not silently replaced.
4. **Complete test lifecycle:** retain editable draft questions separately from the published snapshot; support publish/unpublish, attempt limits, server-started attempts, server-calculated scores, and Admin-only attempt/result views. Keep the existing legacy application quiz endpoints working without auto-generating fake content.
5. **Preserve the frontend:** extend the current editor and learner page rather than redesigning them; add duration/transcript controls, generation from selected resources, test publishing/results, an Admin activity view, and a learner-facing recording disclosure.
6. **Verify:** add backend feature tests for Admin/learner permissions, sequence and timing tampering, test publication/attempts/results, and generation failures; run frontend lint/build and available regressions. Report any checks blocked by this workspace’s missing PHP/PDF tooling.

## Implementation status (2026-12-22)

- Implemented the additive schema, private signed resource delivery, ordered PDF/video learning-time progression, server-capped heartbeats, published test snapshots, resumable in-progress attempts and limits, source-based generation, legacy application-test snapshots, and Admin analytics/history endpoints.
- Integrated the learner course/test flows, Admin module and applicant-test editors, transcript/duration controls, publication/generation/history actions, the analytics view, and learner activity disclosures in the frontend.
- Frontend verification passed after the latest edits: `npm run lint`, `npm run build`, and `git diff --check`; API `git diff --check` also passed.
- Backend verification remains blocked in this workspace: `php` and `composer` executables are not installed, and no API test suite was present. Run PHP lint, `php artisan migrate --force`, route listing, and backend feature tests in the PHP 8.4 deployment/dev environment before release. PDF extraction and AI-provider calls also require deployment configuration and remain untested here.
