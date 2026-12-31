# Ticketing removal — migration note

The ticketing module was removed from the code (pages, API, dashboard/analytics
sections, privileges, schema). **Existing live databases are untouched**: the
`tickets`, `ticket_updates`, and `attachments` tables and their data remain
until you choose to archive/drop them.

Optional cleanup, only after exporting anything you need to keep:

```sql
-- Archive first (example)
CREATE TABLE tickets_archive_2026 AS SELECT * FROM tickets;
CREATE TABLE ticket_updates_archive_2026 AS SELECT * FROM ticket_updates;
CREATE TABLE attachments_archive_2026 AS SELECT * FROM attachments;

-- Then, when certain:
DROP TABLE IF EXISTS attachments;
DROP TABLE IF EXISTS ticket_updates;
DROP TABLE IF EXISTS tickets;
```

Also remove `view_tickets` / `create_tickets` / `manage_tickets` from any
`users.privileges` JSON — the code already ignores unknown privileges, so
this is cosmetic.
