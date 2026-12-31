<?php
// Reorder planning: consumables at/below their reorder point (min_quantity),
// with suggested order quantities, a days-of-stock estimate from the last
// 90 days of DEDUCT activity, CSV export, and inline reorder-point editing.
//
// Brand + model_compatibility identify what to order.
//
// Bootstrap before views/header.php (same pattern as audit_logs.php) so the
// CSV export and the POST redirect can send headers before any HTML.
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
if (!has_privilege('manage_consumables')) {
    redirect('dashboard.php');
}

// ---- Schema probes ---------------------------------------------------------
// deleted_at is a guarded column; probe so the page works on any install state.
$column_exists = function ($table, $column) use ($pdo) {
    try {
        // $table / $column are always hard-coded literals below.
        $stmt = $pdo->query("SHOW COLUMNS FROM $table LIKE '$column'");
        return $stmt && $stmt->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
};
$has_deleted_at = $column_exists('consumables', 'deleted_at');

// ---- Filters (also used to return to the same view after a POST) ----------
$search_query = trim((string) ($_GET['search'] ?? ''));
$category_filter = validate_in($_GET['category'] ?? '', ['', 'Ink', 'Cartridge', 'Toner', 'Drum'], '');
$show_all = ($_GET['show'] ?? '') === 'all';
$return_params = array_filter([
    'search' => $search_query,
    'category' => $category_filter,
    'show' => $show_all ? 'all' : '',
], fn($v) => $v !== '');
$return_url = 'reorder.php' . ($return_params ? '?' . http_build_query($return_params) : '');

// ---- POST: update one item's reorder point --------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_min_quantity'])) {
    verify_csrf();
    $id = (int) ($_POST['consumable_id'] ?? 0);
    $new_min = filter_input(INPUT_POST, 'min_quantity', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 100000],
    ]);

    if ($id <= 0 || $new_min === false) {
        set_toast('Reorder point must be a whole number between 0 and 100,000.', 'danger');
        redirect($return_url);
    }

    try {
        $sql = 'SELECT item_name, min_quantity FROM consumables WHERE id = ?'
            . ($has_deleted_at ? ' AND deleted_at IS NULL' : '');
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$id]);
        $item = $stmt->fetch();

        if (!$item) {
            set_toast('Consumable not found.', 'danger');
            redirect($return_url);
        }

        $stmt = $pdo->prepare('UPDATE consumables SET min_quantity = ? WHERE id = ?');
        $stmt->execute([$new_min, $id]);
        log_action(
            $pdo,
            $_SESSION['user_id'],
            'UPDATE_REORDER_POINT',
            "Set reorder point for {$item['item_name']} from {$item['min_quantity']} to $new_min"
        );
        invalidate_dashboard_cache();
        set_toast("Reorder point for {$item['item_name']} set to $new_min.", 'success');
    } catch (Exception $e) {
        error_log('Reorder point update failed: ' . $e->getMessage());
        set_toast('Could not update the reorder point. Please try again.', 'danger');
    }
    redirect($return_url);
}

// ---- Load items -------------------------------------------------------------
// Default: only items at/below their reorder point (min_quantity > 0, so
// setting a reorder point of 0 opts an item out of reorder planning).
// ?show=all lists every consumable so reorder points can be tuned anytime.
$like_term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search_query) . '%';

$build_query = function ($with_usage) use (
    $has_deleted_at, $show_all, $category_filter, $search_query, $like_term
) {    $usage_expr = $with_usage ? 'COALESCE(d.deducted_90d, 0)' : 'NULL';
    $issues_expr = $with_usage ? 'COALESCE(d.issues_90d, 0)' : 'NULL';

    $sql = "SELECT c.id, c.item_name, c.category, c.brand, c.model_compatibility,
                   c.quantity, c.min_quantity, c.unit, c.location,                   $usage_expr AS deducted_90d,
                   $issues_expr AS issues_90d
            FROM consumables c";
    if ($with_usage) {
        $sql .= " LEFT JOIN (
                      SELECT consumable_id, SUM(quantity) AS deducted_90d, COUNT(*) AS issues_90d
                      FROM consumable_logs
                      WHERE action_type = 'DEDUCT'
                        AND created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
                      GROUP BY consumable_id
                  ) d ON d.consumable_id = c.id";
    }
    $sql .= ' WHERE 1=1';
    $params = [];
    if ($has_deleted_at) {
        $sql .= ' AND c.deleted_at IS NULL';
    }
    if (!$show_all) {
        $sql .= ' AND c.min_quantity > 0 AND c.quantity <= c.min_quantity';
    }
    if ($category_filter !== '') {
        $sql .= ' AND c.category = ?';
        $params[] = $category_filter;
    }
    if ($search_query !== '') {
        $sql .= ' AND (c.item_name LIKE ? OR c.brand LIKE ? OR c.model_compatibility LIKE ? OR c.location LIKE ?)';
        $params = array_merge($params, array_fill(0, 4, $like_term));
    }
    $sql .= ' ORDER BY c.item_name ASC';
    return [$sql, $params];
};

$items = [];
$load_error = false;
try {
    [$sql, $params] = $build_query(true);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();
} catch (Exception $e) {
    // consumable_logs may be missing: retry without the usage join so
    // the reorder list itself still works (usage shown as unknown).
    error_log('Reorder load with usage failed, retrying plain: ' . $e->getMessage());
    try {
        [$sql, $params] = $build_query(false);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll();
    } catch (Exception $e2) {
        error_log('Reorder load failed: ' . $e2->getMessage());
        $items = [];
        $load_error = true;
    }
}

// ---- Derived planning figures ------------------------------------------------
foreach ($items as &$item) {
    $qty = (int) $item['quantity'];
    $min = (int) $item['min_quantity'];
    $item['is_low'] = $min > 0 && $qty <= $min;
    // Top back up to twice the reorder point, at least one reorder-point's worth.
    $item['suggested_qty'] = $item['is_low'] ? max($min * 2 - $qty, $min) : 0;

    // Days of stock left at the average daily DEDUCT rate over the last 90 days.
    $item['days_of_stock'] = null;
    if ($item['deducted_90d'] !== null && (int) $item['deducted_90d'] > 0) {
        $daily_rate = (int) $item['deducted_90d'] / 90;
        $item['days_of_stock'] = $qty <= 0 ? 0 : (int) floor($qty / $daily_rate);
    } elseif ($qty <= 0) {
        $item['days_of_stock'] = 0;
    }
}
unset($item);

// Most urgent first: fewest days of stock, then lowest stock ratio;
// items with no usage history (unknown runway) sort last.
usort($items, function ($a, $b) {
    $da = $a['days_of_stock'];
    $db = $b['days_of_stock'];
    if ($da !== null && $db !== null && $da !== $db) {
        return $da <=> $db;
    }
    if ($da === null && $db !== null) {
        return 1;
    }
    if ($da !== null && $db === null) {
        return -1;
    }
    $ra = (int) $a['min_quantity'] > 0 ? (int) $a['quantity'] / (int) $a['min_quantity'] : PHP_FLOAT_MAX;
    $rb = (int) $b['min_quantity'] > 0 ? (int) $b['quantity'] / (int) $b['min_quantity'] : PHP_FLOAT_MAX;
    return $ra <=> $rb ?: strcmp((string) $a['item_name'], (string) $b['item_name']);
});

$low_items = array_filter($items, fn($i) => $i['is_low']);
$summary = [
    'to_reorder' => count($low_items),
    'out_of_stock' => count(array_filter($low_items, fn($i) => (int) $i['quantity'] <= 0)),
    'suggested_units' => array_sum(array_column($low_items, 'suggested_qty')),];

// ---- CSV export ---------------------------------------------------------------
if (($_GET['export'] ?? '') === 'csv') {
    $rows = [];
    foreach ($items as $item) {
        $rows[] = [
            $item['item_name'],
            $item['category'],
            $item['brand'] ?? '',
            $item['model_compatibility'] ?? '',            $item['location'] ?? '',
            (int) $item['quantity'],
            (int) $item['min_quantity'],
            $item['unit'] ?? '',
            $item['is_low'] ? $item['suggested_qty'] : '',            $item['deducted_90d'] !== null ? (int) $item['deducted_90d'] : '',
            $item['days_of_stock'] !== null ? $item['days_of_stock'] : '',
        ];
    }
    export_csv('reorder_plan', [
        'Item', 'Category', 'Brand', 'Model Compatibility', 'Location',
        'Quantity', 'Reorder Point (Min)', 'Unit', 'Suggested Order Qty',
        'Issued Last 90 Days', 'Est. Days of Stock',
    ], $rows);
}

$page_title = 'Reorder Planning';
require_once __DIR__ . '/../views/header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
    <div>
        <h6 class="text-secondary text-uppercase mb-1 small fw-bold" style="letter-spacing: 0.1em;">Inventory</h6>
        <h1 class="h2 mb-0 fw-bold text-white">Reorder Planning</h1>
        <p class="text-white-50 small mb-0 mt-1">
            <?php echo $show_all
                ? 'All consumables — tune reorder points before items run low.'
                : 'Consumables at or below their reorder point. Suggested quantity tops stock back up to twice the reorder point.'; ?>
        </p>
    </div>
    <div class="text-md-end d-flex gap-2 justify-content-md-end">
        <a href="reorder.php?<?php echo esc(http_build_query(array_merge($return_params, ['show' => $show_all ? '' : 'all']))); ?>"
           class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-<?php echo $show_all ? 'exclamation-triangle' : 'list'; ?> me-2"></i><?php echo $show_all ? 'Low Stock Only' : 'Show All Items'; ?>
        </a>
        <a href="reorder.php?<?php echo esc(http_build_query(array_merge($return_params, ['export' => 'csv']))); ?>"
           class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-file-export me-2"></i>Export CSV
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-4">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Items to reorder</div>
            <div class="<?php echo $summary['to_reorder'] > 0 ? 'text-warning' : 'text-success'; ?> fs-4 fw-bold"><?php echo esc(number_format($summary['to_reorder'])); ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Out of stock</div>
            <div class="<?php echo $summary['out_of_stock'] > 0 ? 'text-danger' : 'text-white'; ?> fs-4 fw-bold"><?php echo esc(number_format($summary['out_of_stock'])); ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Suggested units</div>
            <div class="text-white fs-4 fw-bold"><?php echo esc(number_format($summary['suggested_units'])); ?></div>
        </div></div>
    </div>
</div>

<div class="card mb-4 border-secondary border-opacity-10 bg-darker">
    <div class="card-body p-3">
        <form method="GET" class="row g-3 align-items-center">
            <?php if ($show_all): ?><input type="hidden" name="show" value="all"><?php endif; ?>
            <div class="col-12 col-md-6">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-dark border-secondary border-opacity-25 text-white-50"><i class="fas fa-search"></i></span>
                    <input type="text" name="search" class="form-control bg-dark border-secondary border-opacity-25 text-white placeholder-secondary"
                           placeholder="Search name, brand, model compatibility, location..." value="<?php echo esc($search_query); ?>">
                </div>
            </div>
            <div class="col-6 col-md-4">
                <select name="category" class="form-select form-select-sm bg-dark border-secondary border-opacity-25 text-white">
                    <option value="" class="bg-dark text-white">Category: All</option>
                    <?php foreach (['Ink', 'Cartridge', 'Toner', 'Drum'] as $cat): ?>
                        <option value="<?php echo esc($cat); ?>" class="bg-dark text-white" <?php echo $category_filter === $cat ? 'selected' : ''; ?>><?php echo esc($cat); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-secondary btn-sm flex-fill">Apply Filters</button>
                <?php if ($search_query !== '' || $category_filter !== ''): ?>
                    <a href="reorder.php<?php echo $show_all ? '?show=all' : ''; ?>" class="btn btn-outline-secondary btn-sm" title="Clear filters"><i class="fas fa-times"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php if ($load_error): ?>
    <div class="alert alert-warning bg-dark border-warning border-opacity-25 text-warning">
        <i class="fas fa-exclamation-triangle me-2"></i>
        Consumables could not be loaded. The consumables table may not exist yet on this install.
    </div>
<?php endif; ?>

<div class="glass-card border-secondary border-opacity-10 bg-dark">
    <div class="table-responsive">
        <table class="table table-modern align-middle mb-0">
            <thead class="bg-darker">
                <tr>
                    <th class="ps-4 py-3 text-white-50 text-uppercase small fw-bold">Item</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Stock / Reorder Point</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Suggested Order</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Issued (90 days)</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Days of Stock</th>
                    <th class="pe-4 py-3 text-end text-white-50 text-uppercase small fw-bold">Set Reorder Point</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item): ?>
                    <?php
                    $qty = (int) $item['quantity'];
                    $days = $item['days_of_stock'];
                    if ($qty <= 0) {
                        $stock_badge = '<span class="badge bg-danger text-uppercase" style="font-size: 0.6rem;">Out of Stock</span>';
                    } elseif ($item['is_low']) {
                        $stock_badge = '<span class="badge bg-warning text-dark text-uppercase" style="font-size: 0.6rem;">Low Stock</span>';
                    } else {
                        $stock_badge = '<span class="badge bg-success text-uppercase" style="font-size: 0.6rem;">OK</span>';
                    }
                    $days_class = $days === null ? 'text-white-50' : ($days <= 7 ? 'text-danger fw-bold' : ($days <= 30 ? 'text-warning fw-bold' : 'text-success'));
                    ?>
                    <tr>
                        <td class="ps-4 py-3">
                            <div class="text-white fw-bold"><?php echo esc($item['item_name']); ?></div>
                            <div class="text-white-50 small opacity-75">
                                <?php echo esc(trim(($item['brand'] ?? '') . ($item['model_compatibility'] ? ' · ' . $item['model_compatibility'] : '')) ?: '—'); ?>
                            </div>
                            <div class="small mt-1">
                                <span class="badge bg-secondary bg-opacity-25 border border-secondary border-opacity-25 text-white-50"><?php echo esc($item['category']); ?></span>
                                <?php if (!empty($item['location'])): ?>
                                    <span class="text-white-50 ms-1"><i class="fas fa-map-marker-alt me-1 opacity-50"></i><?php echo esc($item['location']); ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="py-3 text-center">
                            <div class="<?php echo $qty <= 0 ? 'text-danger' : ($item['is_low'] ? 'text-warning' : 'text-success'); ?> fs-5 fw-bold">
                                <?php echo esc(number_format($qty)); ?>
                                <span class="small opacity-50">/ <?php echo esc(number_format((int) $item['min_quantity'])); ?> <?php echo esc($item['unit'] ?: 'Piece'); ?>s</span>
                            </div>
                            <?php echo $stock_badge; ?>
                        </td>
                        <td class="py-3 text-center">
                            <?php if ($item['is_low']): ?>
                                <span class="text-white fs-5 fw-bold"><?php echo esc(number_format($item['suggested_qty'])); ?></span>
                                <span class="text-white-50 small"><?php echo esc($item['unit'] ?: 'Piece'); ?>s</span>
                            <?php else: ?>
                                <span class="text-white-50">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 text-center">
                            <?php if ($item['deducted_90d'] === null): ?>
                                <span class="text-white-50 small">Unknown</span>
                            <?php else: ?>
                                <div class="text-white"><?php echo esc(number_format((int) $item['deducted_90d'])); ?></div>
                                <div class="text-white-50 small opacity-75"><?php echo esc(number_format((int) $item['issues_90d'])); ?> issue(s)</div>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 text-center">
                            <?php if ($days === null): ?>
                                <span class="text-white-50 small" title="No stock issued in the last 90 days">No recent usage</span>
                            <?php else: ?>
                                <span class="<?php echo esc($days_class); ?>"><?php echo esc(number_format($days)); ?> day<?php echo $days === 1 ? '' : 's'; ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="pe-4 py-3 text-end">
                            <form method="POST" action="<?php echo esc($return_url); ?>" class="d-flex gap-1 justify-content-end">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="consumable_id" value="<?php echo esc((int) $item['id']); ?>">
                                <input type="number" name="min_quantity" min="0" max="100000" step="1" required
                                       value="<?php echo esc((int) $item['min_quantity']); ?>"
                                       class="form-control form-control-sm bg-dark border-secondary border-opacity-25 text-white text-center"
                                       style="width: 5.5rem;" aria-label="Reorder point for <?php echo esc($item['item_name']); ?>"
                                       title="Reorder point (0 = do not reorder-plan this item)">
                                <button type="submit" name="update_min_quantity" value="1" class="btn btn-sm btn-outline-primary" title="Save reorder point">
                                    <i class="fas fa-save"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-5">
                            <div class="text-white-50 opacity-25 mb-3"><i class="fas fa-<?php echo $show_all ? 'tint' : 'check-circle'; ?> fa-3x"></i></div>
                            <h6 class="text-white"><?php echo $show_all ? 'No consumables found' : 'All stocked up'; ?></h6>
                            <p class="text-white-50 small mb-0">
                                <?php echo $show_all
                                    ? 'No consumables match the current filters.'
                                    : 'No consumables are at or below their reorder point. Use “Show All Items” to tune reorder points.'; ?>
                            </p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<p class="text-white-50 small mt-3 mb-0">
    <i class="fas fa-info-circle me-1"></i>
    Days of stock uses the average daily issue rate from the last 90 days of deductions.
    Setting a reorder point of 0 removes an item from reorder planning.
</p>

<?php require_once __DIR__ . '/../views/footer.php'; ?>
