# Vendors and costings removal — migration note

Vendor records and all costing/price fields were removed from the code
(pages, navigation, asset/consumable forms, reorder planning, reports,
schema). **Existing live databases are untouched**: the `vendors` table,
`assets.vendor_id`, and `consumables.unit_cost` remain until you choose
to archive/drop them. The code no longer reads or writes them, and it
keeps working whether or not those columns/table still exist.

Optional cleanup, only after exporting anything you need to keep:

```sql
-- Archive first (example)
CREATE TABLE vendors_archive_2026 AS SELECT * FROM vendors;

-- Then, when certain (drop the FK first if your install has it):
ALTER TABLE assets DROP FOREIGN KEY fk_assets_vendor;
ALTER TABLE assets DROP COLUMN vendor_id;
ALTER TABLE consumables DROP COLUMN unit_cost;
DROP TABLE IF EXISTS vendors;
```

Notes:
- If `fk_assets_vendor` does not exist on your install, skip that line
  (check with `SHOW CREATE TABLE assets;`).
- Reorder planning now works on quantities, reorder points, usage rate,
  and days-of-stock only — no prices are stored or shown anywhere.
