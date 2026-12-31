# TCGH Inventory Management System

Full inventory management system built for **Taguig City General Hospital (TCGH)** — equipment/assets, consumables stock, accountability, and stock movements in one system, replacing manual logs and spreadsheets for the hospital IT department.

Built and maintained by **Elizer John B. Soldevilla** (IT Technician / Programmer, TCGH).

> ⚠️ This is an internal hospital system. It contains no patient data, credentials, or production data, but if you fork it, review the [Security](#security) section and consider keeping your deployment on a private network.

## Features

- **Inventory & assets** — asset registry with categories, QR labels, details/history, CSV import/export, status tracking
- **Stock movements** — unified ledger of consumable add/deduct logs and asset history, filterable and exportable
- **Locations** — assets and consumables grouped by department/room with status counts
- **Reorder planning** — low-stock items with suggested order quantities, usage-rate estimates, and editable reorder points
- **Consumables** — ink/toner/cartridge stock, add/deduct logs, low-stock alerts, usage analytics and forecasting, reports
- **Accountability** — asset accountability signing and tally, due-date reminders (cron)
- **People** — staff directory, user accounts with roles/privileges
- **Knowledge base** — internal articles for common IT issues
- **Communication** — internal chat, notifications, calendar of deployments and accountability due dates
- **Admin & audit** — analytics dashboard, audit logs with archival, session management, database backup, system resources (drivers/tools)
- **Account security** — Argon2id password hashing, CSRF protection, rate-limited login, remember-me with token rotation, self-service password reset with emailed verification codes, optional TOTP MFA helpers, IP allow-listing for admin access

## Screenshots

<!-- TODO (Ej): drop real screenshots in docs/screenshots/ and uncomment.
     Suggested: dashboard.png, inventory.png, stock-movements.png, consumables.png
     Use demo/sample data only — no real staff names, IPs, or asset tags. -->
_Screenshots coming soon — see `docs/screenshots/`._

## Tech stack

| Layer | Choice |
|---|---|
| Language | PHP 8.1+ (no framework — deliberate: runs on the hospital's existing Apache/XAMPP-style stack) |
| Database | MySQL 5.7+ / MariaDB, PDO with prepared statements |
| Mail | PHPMailer (SMTP) for password reset / verification |
| Frontend | Bootstrap 5, Font Awesome, vanilla JS |
| Server | Apache (`.htaccess` included) or Nginx |

## Quickstart

Full guide: **[INSTALL.md](INSTALL.md)**. Short version:

```bash
git clone https://github.com/elizersoldevilla/IT-Management-System.git
cd IT-Management-System
composer install
cp .env.example .env        # fill in DB + mail + secrets
mysql -u root -p < database/schema.sql
# point your web server at the project root (public/ is the web entry)
```

Then create the first admin account directly in the database (no default credentials ship with this system — see INSTALL.md), and sign in.

## Architecture

```
public/            Web entry points (one PHP file per page)
  api/             JSON endpoints (chat, notifications, calendar events)
  cron/            Secret-guarded scheduled jobs (backup, reminders, archival)
  assets/          CSS / JS / images served to the browser
views/             Shared header, sidebar, footer
includes/          functions.php — auth, CSRF, uploads, mail, helpers
config/            database.php (PDO + session), env.php (.env loader)
database/          schema.sql — fresh-install schema
scripts/           lint.php smoke check (no DB needed)
uploads/           Runtime uploads (gitignored, script execution blocked)
```

Every page follows the same contract: session + IP check → `require_login()` / role or privilege check → CSRF verification on state-changing requests → prepared statements → escaped output.

## Security

- Passwords hashed with Argon2id (bcrypt fallback), strong-password policy enforced
- All state-changing forms carry CSRF tokens; login and password reset are rate-limited
- Uploads are extension + MIME allow-listed, randomly renamed, stored outside `public/`
- Secrets live only in `.env` (gitignored); cron endpoints fail closed without `CRON_SECRET`
- Security headers + CSP set in `views/header.php` and `.htaccess`
- Admin/supervisor access can be restricted to office networks via `IP_WHITELIST`

Found a vulnerability? Please contact the maintainer privately instead of opening a public issue.

## Development

```bash
composer lint     # php -l every PHP file (also runs in CI)
```

CI (`.github/workflows/ci.yml`) runs the syntax check, a committed-secrets grep, and a schema presence check on every push/PR.

## Roadmap

- [ ] Real screenshots + demo seed data
- [ ] Automated tests beyond syntax linting
- [ ] Move web root fully to `public/` (config/includes outside docroot)
- [ ] Enforce TOTP MFA for admin/supervisor sign-in
- [ ] Pagination on large inventory lists

## License

Proprietary — internal TCGH system. All rights reserved.
