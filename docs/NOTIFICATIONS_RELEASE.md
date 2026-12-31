# Notification deployment (additive)

The notification system uses four new tables only. Before applying the migration, take and verify a production backup of the database and storage and confirm the correct Laravel environment. On Hostinger, run from the backend directory:
```
php artisan migrate --path=database/migrations/2027_01_01_000001_create_portal_notifications.php --force
```
Do not run migrate:fresh, reset, or rollback. Until the schema is installed, core login, assessment, and progress operations still work; notification APIs return 503 with a clear setup message. New automatic events are recorded after successful core actions and deduplicated by event key. A missing schema or database failure may prevent an event from being recorded; it must not invalidate already committed learning activity. Historical login and event data is not invented. No unrelated browser or device activity is collected. Manual notification delivery is an in-app persisted record, not proof of device display. Module/role recipient filters rely on existing learning access; no branch field was assumed. The initial release supports immediate in-app delivery and read status, not scheduled delivery or push notifications.
