<?php
// Unified stock movement ledger: consumable_logs (ADD/DEDUCT) UNION asset_history.
// Bootstrap before views/header.php (same pattern as audit_logs.php) so the
// CSV export can send headers before any HTML is output.
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Mirror the access checks views/header.php performs (skipped on CSV export).
if (!is_ip_whitelisted()) {
    http_response_code(403);
    die("Access Denied: This system is restricted to local server access only. External access via network IP is prohibited.");
}
send_security_headers();

require_login();
if (!has_privilege('manage_assets') && !has_privilege('manage_consumables')) {
    redirect('dashboard.php');
}

// ---- Filters -------------------------------------------------------------
$type_filter = validate_in($_GET['type'] ?? 'all', ['all', 'consumables', 'assets'], 'all');
$search_query = trim((string) ($_GET['search'] ?? ''));

$valid_date = function ($value) {
    $value = trim((string) ($value ?? ''));
    if ($value === '') {
        return '';
    }
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    return ($dt && $dt->format('Y-m-d') === $value) ? $value : '';
};
$start_date = $valid_date($_GET['start_date'] ?? '');
$end_date = $valid_date($_GET['end_date'] ?? '');
if ($start_date !== '' && $end_date !== '' && $start_date > $end_date) {
    [$start_date, $end_date] = [$end_date, $start_date];
}

// ---- Graceful handling of missing tables ---------------------------------
$table_exists = function ($table) use ($pdo) {
    try {
        // $table is always a hard-coded literal below, never user input.
        $stmt = $pdo->query("SHOW TABLES LIKE '" . $table . "'");
        return $stmt && $stmt->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
};
$has_consumable_logs = $table_exists('consumable_logs') && $table_exists('consumables');
$has_asset_history = $table_exists('asset_history') && $table_exists('assets');

// Escape LIKE wildcards so a search for "%" or "_" is literal.
$like_term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search_query) . '%';

/**
 * Build one branch of the UNION. Returns [sql, params] with the unified
 * column set: source, movement_id, item_id, item_name, item_ref, action,
 * quantity, department, user_name, notes, created_at.
 */
$build_branch = function ($source) use ($start_date, $end_date, $search_query, $like_term) {
    $params = [];
    if ($source === 'consumables') {
        $sql = "SELECT 'consumables' AS source, cl.id AS movement_id, cl.consumable_id AS item_id,
                       c.item_name AS item_name,
                       TRIM(CONCAT_WS(' ', c.brand, c.category)) AS item_ref,
                       cl.action_type AS action, cl.quantity AS quantity,
                       cl.department AS department, u.full_name AS user_name,
                       cl.remarks AS notes, cl.created_at AS created_at
                FROM consumable_logs cl
                LEFT JOIN consumables c ON c.id = cl.consumable_id
                LEFT JOIN users u ON u.id = cl.user_id
                WHERE 1=1";
        $date_col = 'cl.created_at';
        $search_cols = ['c.item_name', 'c.brand', 'c.category', 'cl.action_type', 'cl.department', 'cl.remarks', 'u.full_name'];
    } else {
        $sql = "SELECT 'assets' AS source, ah.id AS movement_id, ah.asset_id AS item_id,
                       a.item_name AS item_name, a.serial_number AS item_ref,
                       ah.action AS action, NULL AS quantity,
                       a.department AS department, u.full_name AS user_name,
                       ah.notes AS notes, ah.created_at AS created_at
                FROM asset_history ah
                LEFT JOIN assets a ON a.id = ah.asset_id
                LEFT JOIN users u ON u.id = ah.user_id
                WHERE 1=1";
        $date_col = 'ah.created_at';
        $search_cols = ['a.item_name', 'a.serial_number', 'a.brand', 'a.model', 'ah.action', 'a.department', 'ah.notes', 'u.full_name'];
    }

    if ($start_date !== '') {
        $sql .= " AND DATE($date_col) >= ?";
        $params[] = $start_date;
    }
    if ($end_date !== '') {
        $sql .= " AND DATE($date_col) <= ?";
        $params[] = $end_date;
    }
    if ($search_query !== '') {
        $sql .= ' AND (' . implode(' LIKE ? OR ', $search_cols) . ' LIKE ?)';
        foreach ($search_cols as $ignored) {
            $params[] = $like_term;
        }
    }

    return [$sql, $params];
};

// Branches that exist in the DB (used for the per-source summary counts).
$available_branches = [];
if ($has_consumable_logs) {
    $available_branches['consumables'] = $build_branch('consumables');
}
if ($has_asset_history) {
    $available_branches['assets'] = $build_branch('assets');
}

// Branches included in the ledger list, per the type filter.
$selected_branches = $available_branches;
if ($type_filter !== 'all') {
    $selected_branches = isset($available_branches[$type_filter])
        ? [$type_filter => $available_branches[$type_filter]]
        : [];
}

$union_sql = '';
$union_params = [];
foreach ($selected_branches as [$branch_sql, $branch_params]) {
    $union_sql .= ($union_sql === '' ? '' : ' UNION ALL ') . $branch_sql;
    $union_params = array_merge($union_params, $branch_params);
}

// ---- CSV export (all filtered rows, capped for safety) -------------------
if (($_GET['export'] ?? '') === 'csv') {
    $rows = [];
    if ($union_sql !== '') {
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM ($union_sql) AS movements
                 ORDER BY created_at DESC, source ASC, movement_id DESC LIMIT 10000"
            );
            $stmt->execute($union_params);
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    $r['created_at'],
                    $r['source'] === 'consumables' ? 'Consumable' : 'Asset',
                    $r['item_name'] ?? '',
                    $r['item_ref'] ?? '',
                    $r['action'] ?? '',
                    $r['quantity'] === null ? '' : (int) $r['quantity'],
                    $r['department'] ?? '',
                    $r['user_name'] ?? '',
                    $r['notes'] ?? '',
                ];
            }
        } catch (Exception $e) {
            error_log('Stock movements export failed: ' . $e->getMessage());
        }
    }
    export_csv('stock_movements', ['Date', 'Source', 'Item', 'Reference', 'Action', 'Quantity', 'Department', 'User', 'Notes'], $rows);
}

// ---- Ledger page data -----------------------------------------------------
$items_per_page = 50;
$page = max(1, (int) ($_GET['page'] ?? 1));
$offset = ($page - 1) * $items_per_page;

$movements = [];
$total_items = 0;
$source_counts = ['consumables' => null, 'assets' => null];
$load_error = false;

try {
    foreach ($available_branches as $source => [$branch_sql, $branch_params]) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM ($branch_sql) AS branch_count");
        $stmt->execute($branch_params);
        $source_counts[$source] = (int) $stmt->fetchColumn();
    }

    if ($union_sql !== '') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM ($union_sql) AS movements");
        $stmt->execute($union_params);
        $total_items = (int) $stmt->fetchColumn();

        // $items_per_page / $offset are ints computed above, safe to inline
        // (same approach as inventory.php).
        $stmt = $pdo->prepare(
            "SELECT * FROM ($union_sql) AS movements
             ORDER BY created_at DESC, source ASC, movement_id DESC
             LIMIT $items_per_page OFFSET $offset"
        );
        $stmt->execute($union_params);
        $movements = $stmt->fetchAll();
    }
} catch (Exception $e) {
    // Missing table/column on a partially migrated install: show empty state.
    error_log('Stock movements load failed: ' . $e->getMessage());
    $movements = [];
    $total_items = 0;
    $load_error = true;
}

$total_pages = $total_items > 0 ? (int) ceil($total_items / $items_per_page) : 1;

$filter_params = array_filter([
    'type' => $type_filter !== 'all' ? $type_filter : '',
    'start_date' => $start_date,
    'end_date' => $end_date,
    'search' => $search_query,
], fn($v) => $v !== '');

$action_badges = [
    'ADD' => 'bg-success',
    'DEDUCT' => 'bg-warning text-dark',
    'STATUS_CHANGE' => 'bg-info text-dark',
    'ASSIGNMENT_CHANGE' => 'bg-primary',
];

$page_title = 'Stock Movements';
require_once __DIR__ . '/../views/header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
    <div>
        <h6 class="text-secondary text-uppercase mb-1 small fw-bold" style="letter-spacing: 0.1em;">Inventory</h6>
        <h1 class="h2 mb-0 fw-bold text-white">Stock Movements</h1>
        <p class="text-white-50 small mb-0 mt-1">Unified ledger of consumable stock changes and asset history.</p>
    </div>
    <div class="text-md-end">
        <a href="stock_movements.php?<?php echo esc(http_build_query(array_merge($filter_params, ['export' => 'csv']))); ?>"
           class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-file-export me-2"></i>Export CSV
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-4">
        <div class="card border-secondary border-opacity-10 bg-darker h-100">
            <div class="card-body p-3">
                <div class="text-white-50 small text-uppercase fw-bold">Movements (filtered)</div>
                <div class="text-white fs-4 fw-bold"><?php echo esc(number_format($total_items)); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-secondary border-opacity-10 bg-darker h-100">
            <div class="card-body p-3">
                <div class="text-white-50 small text-uppercase fw-bold">Consumable movements</div>
                <div class="text-white fs-4 fw-bold"><?php echo $source_counts['consumables'] === null ? '<span class="text-white-50 fs-6">Not available</span>' : esc(number_format($source_counts['consumables'])); ?></div>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="card border-secondary border-opacity-10 bg-darker h-100">
            <div class="card-body p-3">
                <div class="text-white-50 small text-uppercase fw-bold">Asset movements</div>
                <div class="text-white fs-4 fw-bold"><?php echo $source_counts['assets'] === null ? '<span class="text-white-50 fs-6">Not available</span>' : esc(number_format($source_counts['assets'])); ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4 border-secondary border-opacity-10 bg-darker">
    <div class="card-body p-3">
        <form method="GET" class="row g-3 align-items-center">
            <div class="col-12 col-md-4">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-dark border-secondary border-opacity-25 text-white-50"><i class="fas fa-search"></i></span>
                    <input type="text" name="search" class="form-control bg-dark border-secondary border-opacity-25 text-white placeholder-secondary"
                           placeholder="Search item, serial, department, user, notes..." value="<?php echo esc($search_query); ?>">
                </div>
            </div>
            <div class="col-6 col-md-2">
                <select name="type" class="form-select form-select-sm bg-dark border-secondary border-opacity-25 text-white">
                    <option value="all" class="bg-dark text-white" <?php echo $type_filter === 'all' ? 'selected' : ''; ?>>Type: All</option>
                    <option value="consumables" class="bg-dark text-white" <?php echo $type_filter === 'consumables' ? 'selected' : ''; ?>>Consumables</option>
                    <option value="assets" class="bg-dark text-white" <?php echo $type_filter === 'assets' ? 'selected' : ''; ?>>Assets</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <input type="date" name="start_date" class="form-control form-control-sm bg-dark border-secondary border-opacity-25 text-white"
                       value="<?php echo esc($start_date); ?>" aria-label="Start date">
            </div>
            <div class="col-6 col-md-2">
                <input type="date" name="end_date" class="form-control form-control-sm bg-dark border-secondary border-opacity-25 text-white"
                       value="<?php echo esc($end_date); ?>" aria-label="End date">
            </div>
            <div class="col-6 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-secondary btn-sm flex-fill">Apply Filters</button>
                <?php if (!empty($filter_params)): ?>
                    <a href="stock_movements.php" class="btn btn-outline-secondary btn-sm" title="Clear filters"><i class="fas fa-times"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php if ($load_error): ?>
    <div class="alert alert-warning bg-dark border-warning border-opacity-25 text-warning">
        <i class="fas fa-exclamation-triangle me-2"></i>
        Movement records could not be loaded. The consumable log or asset history table may be missing on this install.
    </div>
<?php elseif (!$has_consumable_logs && !$has_asset_history): ?>
    <div class="alert alert-info bg-dark border-info border-opacity-25 text-info">
        <i class="fas fa-info-circle me-2"></i>
        No movement tables found yet (consumable_logs / asset_history). Movements will appear here once stock or asset activity is recorded.
    </div>
<?php endif; ?>

<div class="glass-card border-secondary border-opacity-10 bg-dark">
    <div class="table-responsive">
        <table class="table table-modern align-middle mb-0">
            <thead class="bg-darker">
                <tr>
                    <th class="ps-4 py-3 text-white-50 text-uppercase small fw-bold">Date</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Item</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Action</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Qty</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Department</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">User</th>
                    <th class="pe-4 py-3 text-white-50 text-uppercase small fw-bold">Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($movements as $m): ?>
                    <?php
                    $is_consumable = $m['source'] === 'consumables';
                    $item_url = $is_consumable
                        ? 'consumables_report.php?item_id=' . (int) $m['item_id']
                        : 'inventory_details.php?id=' . (int) $m['item_id'];
                    $badge = $action_badges[$m['action']] ?? 'bg-secondary';
                    ?>
                    <tr>
                        <td class="ps-4 py-3">
                            <div class="text-white small"><?php echo esc($m['created_at'] ? format_date($m['created_at']) : '—'); ?></div>
                            <div class="text-white-50 small opacity-75"><?php echo $is_consumable ? 'Consumable' : 'Asset'; ?></div>
                        </td>
                        <td class="py-3">
                            <a href="<?php echo esc($item_url); ?>" class="text-white fw-bold text-decoration-none">
                                <?php echo esc($m['item_name'] ?: '(deleted item)'); ?>
                            </a>
                            <?php if (!empty($m['item_ref'])): ?>
                                <div class="text-white-50 small opacity-75"><?php echo esc($m['item_ref']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="py-3">
                            <span class="badge <?php echo esc($badge); ?>"><?php echo esc(str_replace('_', ' ', (string) $m['action'])); ?></span>
                        </td>
                        <td class="py-3 text-center">
                            <?php if ($m['quantity'] === null): ?>
                                <span class="text-white-50">—</span>
                            <?php elseif ($m['action'] === 'ADD'): ?>
                                <span class="text-success fw-bold">+<?php echo esc(number_format((int) $m['quantity'])); ?></span>
                            <?php elseif ($m['action'] === 'DEDUCT'): ?>
                                <span class="text-warning fw-bold">−<?php echo esc(number_format((int) $m['quantity'])); ?></span>
                            <?php else: ?>
                                <span class="text-white"><?php echo esc(number_format((int) $m['quantity'])); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3"><span class="text-white-50 small"><?php echo esc($m['department'] ?: '—'); ?></span></td>
                        <td class="py-3"><span class="text-white-50 small"><?php echo esc($m['user_name'] ?: '—'); ?></span></td>
                        <td class="pe-4 py-3">
                            <div class="text-white-50 small" style="max-width: 280px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"
                                 title="<?php echo esc($m['notes'] ?? ''); ?>">
                                <?php echo esc($m['notes'] ?: '—'); ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($movements)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5">
                            <div class="text-white-50 opacity-25 mb-3"><i class="fas fa-exchange-alt fa-3x"></i></div>
                            <h6 class="text-white">No movements found</h6>
                            <p class="text-white-50 small mb-0">No consumable or asset movements match the current filters.</p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($total_pages > 1): ?>
    <div class="d-flex justify-content-between align-items-center mt-4">
        <div class="text-white-50 small">
            Showing <?php echo esc($offset + 1); ?> to <?php echo esc(min($offset + $items_per_page, $total_items)); ?> of
            <?php echo esc(number_format($total_items)); ?> movements
        </div>
        <nav aria-label="Stock Movements Pagination">
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link bg-dark border-secondary text-white"
                       href="?<?php echo esc(http_build_query(array_merge($filter_params, ['page' => max(1, $page - 1)]))); ?>">Previous</a>
                </li>
                <?php
                $start_page = max(1, $page - 2);
                $end_page = min($total_pages, $start_page + 4);
                if ($end_page - $start_page < 4) {
                    $start_page = max(1, $end_page - 4);
                }
                for ($i = $start_page; $i <= $end_page; $i++):
                ?>
                    <li class="page-item <?php echo $page === $i ? 'active' : ''; ?>">
                        <a class="page-link <?php echo $page === $i ? 'bg-primary border-primary' : 'bg-dark border-secondary text-white'; ?>"
                           href="?<?php echo esc(http_build_query(array_merge($filter_params, ['page' => $i]))); ?>"><?php echo esc($i); ?></a>
                    </li>
                <?php endfor; ?>
                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                    <a class="page-link bg-dark border-secondary text-white"
                       href="?<?php echo esc(http_build_query(array_merge($filter_params, ['page' => min($total_pages, $page + 1)]))); ?>">Next</a>
                </li>
            </ul>
        </nav>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../views/footer.php'; ?>
