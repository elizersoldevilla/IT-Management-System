-- ============================================================================
-- TCGH Inventory Management System -- fresh-install schema (MySQL 5.7+ / MariaDB 10.2+)
-- ============================================================================
-- Derived by auditing every PHP file in this repository (public/, public/api/,
-- public/cron/, includes/functions.php, views/, config/) for table/column
-- references: INSERT column lists, UPDATE SET clauses, SELECT lists, WHERE /
-- ORDER BY / JOIN keys, and $row['col'] accesses.
--
-- Provenance of each definition:
--   [CONFIRMED]  Verbatim CREATE TABLE / guarded ADD COLUMN from
--                public/update_db.php. Do not "improve" these without also
--                changing update_db.php, or fresh and migrated installs drift.
--   [CONFIRMED*] Verbatim CREATE TABLE found elsewhere in the codebase
--                (includes/functions.php, public/consumables.php,
--                public/inventory_add.php / inventory_edit.php /
--                inventory_categories.php).
--   [INFERRED]   No DDL exists in the repo; type/nullability/default/FK/index
--                reconstructed from code usage. Enum value sets are the exact
--                values the code validates or compares against. Confirm these
--                against the live database before treating them as canonical
--                (see uncertainties listed at the end of this header).
--
-- Table provenance (16 tables referenced by the code):
--   CONFIRMED : password_reset_requests, consumables (+2 columns, see below),
--               consumable_logs, notifications, audit_logs, system_resources,
--               and these guarded columns: users.remember_token,
--               users.privileges, users.last_password_change, users.last_ip,
--               users.last_user_agent, users.contact_no, users.address,
--               users.password_reset_token, users.password_reset_expires
--               (+ index idx_password_reset_token), users.deleted_at,
--               assets.deleted_at, assets.accountability_due_date,
--               assets.accountability_signed_by,
--               assets.accountability_signed_at, consumables.deleted_at.
--   CONFIRMED*: asset_categories, rate_limits.
--   INFERRED  : users (base columns), staff_details, user_sessions,
--               assets (base columns), asset_history, kb_articles, chat_messages,
--               audit_logs_archive
--               (must mirror audit_logs exactly -- see its comment).
--
-- Idempotent: safe to re-run. CREATE TABLE IF NOT EXISTS never alters an
-- existing table, so on an existing install this file only fills in missing
-- tables; use public/update_db.php for column-level migrations there.
--
-- Seed data: asset_categories defaults only (the code INSERT IGNOREs the same
-- list itself when the table is empty -- includes/functions.php
-- get_asset_categories(), public/inventory_add.php). NO user account is
-- seeded: create the first admin directly in the database with a
-- password_hash() value (policy: 10+ chars, upper, lower, digit, symbol --
-- is_password_strong() in includes/functions.php). See INSTALL.md.
--
-- Known code quirks this schema deliberately accommodates:
--   * assets.received_by is a free-text person name (searched with LIKE,
--     displayed via COALESCE), while assets.received_by_user_id is the user
--     link. public/cron/accountability_reminders.php joins
--     assets.received_by = users.id, which only matches if the text happens
--     to be a numeric id -- that looks like a code bug, not a schema fact.
--   * assets.category stores the category NAME, not an id, and renaming a
--     category (public/inventory_categories.php) does not rewrite assets,
--     so there is intentionally no FK to asset_categories.
--   * public/users.php hard-deletes users, so user-reference columns that
--     must survive that (assets.*_by, audit_logs.user_id)
--     carry indexes only, no FK.
--
-- Uncertainties to confirm against the live DB (SHOW CREATE TABLE):
--   * Exact types/lengths of all INFERRED columns (esp. assets.purchase_date:
--     inventory_add/edit submit '' when the date field is left blank, which a
--     DATE column rejects under strict SQL mode -- live may be VARCHAR or
--     kb_articles.content, chat_messages.message.
--   * Whether live has FKs/uniques beyond the confirmed ones (inferred here:
--     users.username/email UNIQUE, assets.serial_number UNIQUE,
--     all implied by SQLSTATE 23000 handling;
--     staff_details.user_id UNIQUE and user_sessions.session_id UNIQUE --
--     implied by ON DUPLICATE KEY UPDATE).
--   * rate_limits.action_key is indexed but NOT unique in the in-code DDL,
--     although the logic assumes one row per key. Kept verbatim.
--   * Enum vs VARCHAR for inferred status/role/category columns, and any
--     extra live-only columns the code never references.
-- ============================================================================

CREATE DATABASE IF NOT EXISTS it_management_system
    DEFAULT CHARACTER SET utf8mb4
    DEFAULT COLLATE utf8mb4_unicode_ci;
USE it_management_system;

-- ----------------------------------------------------------------------------
-- users [INFERRED base columns; guarded columns CONFIRMED, marked inline]
-- role/status value sets: public/staff_add.php, public/staff_edit.php
-- validate_in() lists. status must default to 'active': staff_add INSERT
-- omits it and login rejects 'inactive'. username/email UNIQUE: staff_add
-- maps SQLSTATE 23000 to "Username or Email already exists".
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    email VARCHAR(255) NOT NULL,
    password VARCHAR(255) NOT NULL,
    full_name VARCHAR(255) NOT NULL,
    role ENUM('admin', 'supervisor', 'technician', 'staff') NOT NULL DEFAULT 'staff',
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    privileges JSON DEFAULT NULL,                                   -- CONFIRMED
    remember_token VARCHAR(255) DEFAULT NULL,                       -- CONFIRMED
    password_reset_token VARCHAR(255) DEFAULT NULL,                 -- CONFIRMED
    password_reset_expires DATETIME DEFAULT NULL,                   -- CONFIRMED
    last_password_change TIMESTAMP DEFAULT CURRENT_TIMESTAMP,       -- CONFIRMED
    last_ip VARCHAR(45) DEFAULT NULL,                               -- CONFIRMED
    last_user_agent VARCHAR(255) DEFAULT NULL,                      -- CONFIRMED
    contact_no TEXT DEFAULT NULL,                                   -- CONFIRMED (stores encrypt_data() output)
    address TEXT DEFAULT NULL,                                      -- CONFIRMED (stores encrypt_data() output)
    deleted_at TIMESTAMP NULL DEFAULT NULL,                         -- CONFIRMED
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    KEY idx_password_reset_token (password_reset_token),            -- CONFIRMED index name
    KEY idx_users_role_status (role, status),
    KEY idx_users_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- asset_categories [CONFIRMED* verbatim from includes/functions.php /
-- public/inventory_add.php; only engine/charset added]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS asset_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default categories the code itself seeds (union of the lists in
-- includes/functions.php get_asset_categories() -- without 'AIO' -- and
-- public/inventory_add.php / inventory_edit.php / inventory_categories.php).
INSERT IGNORE INTO asset_categories (name) VALUES
    ('Laptop'), ('Desktop'), ('Monitor'), ('Printer'),
    ('Networking'), ('Peripheral'), ('AIO'), ('Other');

-- ----------------------------------------------------------------------------
-- staff_details [INFERRED. user_id UNIQUE: public/profile.php inserts with
-- ON DUPLICATE KEY UPDATE for MFA setup. mfa_secret holds the base32 TOTP
-- secret from generate_base32_secret(). skills/schedule are free-text
-- textareas in public/staff_edit.php]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS staff_details (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    position VARCHAR(255) DEFAULT NULL,
    specialization VARCHAR(255) DEFAULT NULL,
    skills TEXT DEFAULT NULL,
    schedule TEXT DEFAULT NULL,
    mfa_secret VARCHAR(255) DEFAULT NULL,
    mfa_enabled TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_staff_details_user_id (user_id),
    CONSTRAINT fk_staff_details_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- user_sessions [INFERRED. session_id UNIQUE: track_session() in
-- includes/functions.php inserts with ON DUPLICATE KEY UPDATE.
-- is_active/last_activity need defaults: the INSERT does not provide them.
-- user_agent is TEXT because real UA strings exceed VARCHAR(255)]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    session_id VARCHAR(255) NOT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent TEXT DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_activity TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_sessions_session_id (session_id),
    KEY idx_user_sessions_user_active (user_id, is_active),
    KEY idx_user_sessions_last_activity (last_activity),
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- assets [INFERRED base columns; deleted_at + accountability_* CONFIRMED.
-- status values: public/api/update_asset_status.php $valid_statuses and the
-- inventory forms. serial_number UNIQUE implied by 23000 handling in
-- inventory_add.php. category is the category name (see header).
-- received_by is free text; received_by_user_id is the user link.
-- *_by / assigned_to / received_by_user_id: indexes only, no FK (see header)]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS assets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    serial_number VARCHAR(255) NOT NULL,
    item_name VARCHAR(255) NOT NULL,
    category VARCHAR(100) NOT NULL,
    brand VARCHAR(255) DEFAULT NULL,
    model VARCHAR(255) DEFAULT NULL,
    purchase_date DATE DEFAULT NULL,
    warranty_expiry DATE DEFAULT NULL,
    status ENUM('working', 'repair', 'retired', 'missing') NOT NULL DEFAULT 'working',
    assigned_to INT DEFAULT NULL,
    deployment_date DATE DEFAULT NULL,
    department VARCHAR(255) DEFAULT NULL,
    location VARCHAR(255) DEFAULT NULL,
    deployed_by INT DEFAULT NULL,
    encoded_by INT DEFAULT NULL,
    description TEXT DEFAULT NULL,
    received_by VARCHAR(255) DEFAULT NULL,
    received_by_user_id INT DEFAULT NULL,
    accountability_due_date DATE NULL DEFAULT NULL,                 -- CONFIRMED
    accountability_signed_by INT NULL DEFAULT NULL,                 -- CONFIRMED
    accountability_signed_at TIMESTAMP NULL DEFAULT NULL,           -- CONFIRMED
    deleted_at TIMESTAMP NULL DEFAULT NULL,                         -- CONFIRMED
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_assets_serial_number (serial_number),
    KEY idx_assets_status (status),
    KEY idx_assets_category (category),
    KEY idx_assets_department (department),
    KEY idx_assets_deleted_at (deleted_at),
    KEY idx_assets_received_by_user_id (received_by_user_id),
    KEY idx_assets_accountability_due_date (accountability_due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- asset_history [INFERRED. action values written by log_asset_history()
-- callers: 'STATUS_CHANGE', 'ASSIGNMENT_CHANGE']
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS asset_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    asset_id INT NOT NULL,
    user_id INT DEFAULT NULL,
    action VARCHAR(50) NOT NULL,
    notes TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_asset_history_asset_created (asset_id, created_at),
    KEY idx_asset_history_user_id (user_id),
    CONSTRAINT fk_asset_history_asset FOREIGN KEY (asset_id)
        REFERENCES assets (id) ON DELETE CASCADE,
    CONSTRAINT fk_asset_history_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- consumables [CONFIRMED verbatim from public/update_db.php, plus:
--   deleted_at -- CONFIRMED guarded column, appended after remarks exactly
--                 as public/consumables.php adds it.
-- The idx_consumables_deleted_at index is also an INFERRED addition]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS consumables (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(255) NOT NULL,
    category ENUM('Ink', 'Cartridge', 'Toner', 'Drum') NOT NULL,
    brand VARCHAR(100),
    model_compatibility TEXT,
    quantity INT DEFAULT 0,
    min_quantity INT DEFAULT 5,
    unit VARCHAR(50) DEFAULT 'Piece',    location VARCHAR(100),
    remarks TEXT,
    deleted_at TIMESTAMP NULL DEFAULT NULL,                         -- CONFIRMED guarded column
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_consumables_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- consumable_logs [CONFIRMED columns/FK verbatim from public/update_db.php
-- (note: deliberately no FK on user_id in the original DDL); the two extra
-- indexes are INFERRED for the report queries]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS consumable_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    consumable_id INT NOT NULL,
    user_id INT NOT NULL,
    action_type ENUM('ADD', 'DEDUCT') NOT NULL,
    quantity INT NOT NULL,
    department VARCHAR(100),
    remarks TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_consumable_logs_user_id (user_id),
    KEY idx_consumable_logs_created_at (created_at),
    FOREIGN KEY (consumable_id) REFERENCES consumables (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- kb_articles [INFERRED. category is free text with datalist suggestions
-- (General/Hardware/Software/Network/Troubleshooting in kb_manage.php), so
-- VARCHAR, not ENUM]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS kb_articles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    category VARCHAR(100) NOT NULL DEFAULT 'General',
    content TEXT NOT NULL,
    author_id INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_kb_articles_category (category),
    KEY idx_kb_articles_created_at (created_at),
    KEY idx_kb_articles_author_id (author_id),
    CONSTRAINT fk_kb_articles_author FOREIGN KEY (author_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- chat_messages [INFERRED. type values: 'message'
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS chat_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    message TEXT NOT NULL,
    type ENUM('message', 'notification') NOT NULL DEFAULT 'message',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_chat_messages_user_id (user_id),
    KEY idx_chat_messages_created_at (created_at),
    CONSTRAINT fk_chat_messages_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- notifications [CONFIRMED verbatim from public/update_db.php]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    link VARCHAR(255) DEFAULT NULL,
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- audit_logs [CONFIRMED verbatim from public/update_db.php; action
-- VARCHAR(50) fits the longest written value, PASSWORD_RESET_EMAIL_VERIFIED]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT DEFAULT NULL,
    action VARCHAR(50) NOT NULL,
    details TEXT DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY user_id (user_id),
    KEY created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- audit_logs_archive [INFERRED -- no DDL in the repo, but
-- public/cron/archive_audit_logs.php runs
--   INSERT INTO audit_logs_archive SELECT * FROM audit_logs WHERE ...
-- so this table MUST have exactly the same columns, in the same order, as
-- audit_logs. Keep the two definitions in lockstep]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_logs_archive (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT DEFAULT NULL,
    action VARCHAR(50) NOT NULL,
    details TEXT DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY user_id (user_id),
    KEY created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- rate_limits [CONFIRMED* verbatim from is_rate_limited() in
-- includes/functions.php; action_key index is intentionally NOT unique,
-- matching the in-code DDL -- see header uncertainties]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rate_limits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    action_key VARCHAR(255) NOT NULL,
    attempts INT DEFAULT 1,
    first_attempt TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_attempt TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_action_key (action_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- password_reset_requests [CONFIRMED verbatim from public/update_db.php]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS password_reset_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    requested_ip VARCHAR(45) DEFAULT NULL,
    status ENUM('pending','approved','email_verified','completed','denied','expired') NOT NULL DEFAULT 'pending',
    verification_code_hash VARCHAR(64) DEFAULT NULL,
    verification_expires DATETIME DEFAULT NULL,
    approved_by INT DEFAULT NULL,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    email_verified_at TIMESTAMP NULL DEFAULT NULL,
    completed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX user_id (user_id),
    INDEX status (status),
    INDEX idx_prr_status_created (status, created_at),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- system_resources [CONFIRMED verbatim from public/update_db.php]
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS system_resources (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    category ENUM('Driver','Tool','Firmware','Utility') NOT NULL,
    version VARCHAR(50) DEFAULT NULL,
    file_path VARCHAR(255) NOT NULL,
    description TEXT DEFAULT NULL,
    related_asset_id INT DEFAULT NULL,
    uploaded_by INT DEFAULT NULL,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_category (category),
    KEY idx_deleted_at (deleted_at),
    KEY idx_uploaded_by (uploaded_by),
    CONSTRAINT fk_resource_user FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_resource_asset FOREIGN KEY (related_asset_id) REFERENCES assets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
