<?php
// Location / room tracking: assets grouped by department + location with
// per-status counts, a drill-down asset list per location, and a
// consumables-by-location summary. Bootstrap before views/header.php
// (same pattern as audit_logs.php) so guards run before any output.
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Mirror the access checks views/header.php performs.
if (!is_ip_whitelisted()) {
    http_response_code(403);
    die("Access Denied: This system is restricted to local server access only. External access via network IP is prohibited.");
}
send_security_headers();

require_login();
if (!has_privilege('manage_assets')) {
    redirect('dashboard.php');
}

// ---- Inputs ---------------------------------------------------------------
$search_query = trim((string) ($_GET['search'] ?? ''));
$like_term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search_query) . '%';

// Drill-down is active only with view=detail, so an empty department/location
// parameter can unambiguously mean the "Unassigned / Unspecified" group.
$is_detail = ($_GET['view'] ?? '') === 'detail';
$detail_department = trim((string) ($_GET['department'] ?? ''));
$detail_location = trim((string) ($_GET['location'] ?? ''));

// ---- Schema probes (deleted_at is a guarded column on both tables) -------
$column_exists = function ($table, $column) use ($pdo) {
    try {
        // $table / $column are always hard-coded literals below.
        $stmt = $pdo->query("SHOW COLUMNS FROM $table LIKE '$column'");
        return $stmt && $stmt->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
};
$assets_deleted_filter = $column_exists('assets', 'deleted_at') ? ' AND a.deleted_at IS NULL' : '';
$consumables_deleted_filter = $column_exists('consumables', 'deleted_at') ? ' AND c.deleted_at IS NULL' : '';

$status_meta = [
    'working' => ['label' => 'Working', 'class' => 'bg-success'],
    'repair' => ['label' => 'For Repair', 'class' => 'bg-warning text-dark'],
    'retired' => ['label' => 'Retired', 'class' => 'bg-secondary'],
    'missing' => ['label' => 'Missing', 'class' => 'bg-danger'],
];

// ---- Data -----------------------------------------------------------------
$location_groups = [];
$consumable_locations = [];
$detail_assets = [];
$detail_total = 0;
$assets_error = false;
$consumables_error = false;

$items_per_page = 50;
$page = max(1, (int) ($_GET['page'] ?? 1));
$offset = ($page - 1) * $items_per_page;

if ($is_detail) {
    try {
        $where = 'WHERE 1=1' . $assets_deleted_filter;
        $params = [];
        // Empty parameter = the NULL/blank group shown in the summary.
        if ($detail_department === '') {
            $where .= " AND (a.department IS NULL OR TRIM(a.department) = '')";
        } else {
            $where .= ' AND TRIM(a.department) = ?';
            $params[] = $detail_department;
        }
        if ($detail_location === '') {
            $where .= " AND (a.location IS NULL OR TRIM(a.location) = '')";
        } else {
            $where .= ' AND TRIM(a.location) = ?';
            $params[] = $detail_location;
        }
        if ($search_query !== '') {
            $where .= ' AND (a.serial_number LIKE ? OR a.item_name LIKE ? OR a.brand LIKE ?
                             OR a.model LIKE ? OR a.category LIKE ? OR a.status LIKE ?
                             OR a.received_by LIKE ?)';
            $params = array_merge($params, array_fill(0, 7, $like_term));
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM assets a $where");
        $stmt->execute($params);
        $detail_total = (int) $stmt->fetchColumn();

        // $items_per_page / $offset are ints computed above, safe to inline.
        $stmt = $pdo->prepare(
            "SELECT a.id, a.serial_number, a.item_name, a.category, a.brand, a.model,
                    a.status, a.received_by, a.deployment_date
             FROM assets a $where
             ORDER BY a.category ASC, a.item_name ASC, a.serial_number ASC
             LIMIT $items_per_page OFFSET $offset"
        );
        $stmt->execute($params);
        $detail_assets = $stmt->fetchAll();
    } catch (Exception $e) {
        error_log('Locations drill-down failed: ' . $e->getMessage());
        $assets_error = true;
    }
} else {
    try {
        $where = 'WHERE 1=1' . $assets_deleted_filter;
        $params = [];
        if ($search_query !== '') {
            $where .= ' AND (a.department LIKE ? OR a.location LIKE ?)';
            $params = [$like_term, $like_term];
        }
        $stmt = $pdo->prepare(
            // GROUP BY ordinals: MySQL would resolve GROUP BY department to
            // the raw column, splitting NULL/blank/whitespace variants.
            // *_key keeps the real value ('' for the blank group) for links,
            // so a department literally named "Unassigned" still works.
            "SELECT COALESCE(NULLIF(TRIM(a.department), ''), 'Unassigned') AS department,
                    COALESCE(NULLIF(TRIM(a.location), ''), 'Unspecified') AS location,
                    COALESCE(MAX(NULLIF(TRIM(a.department), '')), '') AS department_key,
                    COALESCE(MAX(NULLIF(TRIM(a.location), '')), '') AS location_key,
                    COUNT(*) AS total,
                    SUM(a.status = 'working') AS working,
                    SUM(a.status = 'repair') AS repair,
                    SUM(a.status = 'retired') AS retired,
                    SUM(a.status = 'missing') AS missing
             FROM assets a $where
             GROUP BY 1, 2
             ORDER BY 1 ASC, 2 ASC"
        );
        $stmt->execute($params);
        $location_groups = $stmt->fetchAll();
    } catch (Exception $e) {
        error_log('Locations summary failed: ' . $e->getMessage());
        $assets_error = true;
    }

    try {
        $where = 'WHERE 1=1' . $consumables_deleted_filter;
        $params = [];
        if ($search_query !== '') {
            $where .= ' AND (c.location LIKE ? OR c.item_name LIKE ? OR c.brand LIKE ?)';
            $params = [$like_term, $like_term, $like_term];
        }
        $stmt = $pdo->prepare(
            "SELECT COALESCE(NULLIF(TRIM(c.location), ''), 'Unspecified') AS location,
                    COUNT(*) AS item_types,
                    COALESCE(SUM(c.quantity), 0) AS total_quantity,
                    SUM(c.quantity <= c.min_quantity) AS low_stock_items
             FROM consumables c $where
             GROUP BY 1
             ORDER BY 1 ASC"
        );
        $stmt->execute($params);
        $consumable_locations = $stmt->fetchAll();
    } catch (Exception $e) {
        // Consumables table may not exist yet on a fresh install.
        error_log('Consumable locations summary failed: ' . $e->getMessage());
        $consumables_error = true;
    }
}

$total_pages = $detail_total > 0 ? (int) ceil($detail_total / $items_per_page) : 1;

$summary_totals = ['groups' => count($location_groups), 'assets' => 0, 'working' => 0, 'attention' => 0];
foreach ($location_groups as $g) {
    $summary_totals['assets'] += (int) $g['total'];
    $summary_totals['working'] += (int) $g['working'];
    $summary_totals['attention'] += (int) $g['repair'] + (int) $g['missing'];
}

// Keep empty department/location values: they select the NULL/blank group.
$detail_params = [
    'view' => 'detail',
    'department' => $detail_department,
    'location' => $detail_location,
    'search' => $search_query,
];

$page_title = $is_detail ? 'Assets by Location' : 'Locations';
require_once __DIR__ . '/../views/header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
    <div>
        <h6 class="text-secondary text-uppercase mb-1 small fw-bold" style="letter-spacing: 0.1em;">Assets</h6>
        <h1 class="h2 mb-0 fw-bold text-white">
            <?php if ($is_detail): ?>
                <?php echo esc($detail_department !== '' ? $detail_department : 'Unassigned'); ?>
                <span class="text-white-50">·</span>
                <?php echo esc($detail_location !== '' ? $detail_location : 'Unspecified location'); ?>
            <?php else: ?>
                Locations
            <?php endif; ?>
        </h1>
        <p class="text-white-50 small mb-0 mt-1">
            <?php echo $is_detail
                ? esc(number_format($detail_total)) . ' asset(s) in this department / location.'
                : 'Assets grouped by department and room/location, with status counts.'; ?>
        </p>
    </div>
    <div class="text-md-end">
        <?php if ($is_detail): ?>
            <a href="locations.php" class="btn btn-outline-secondary btn-sm">
                <i class="fas fa-arrow-left me-2"></i>All Locations
            </a>
        <?php else: ?>
            <a href="inventory.php" class="btn btn-outline-secondary btn-sm">
                <i class="fas fa-boxes me-2"></i>IT Inventory
            </a>
        <?php endif; ?>
    </div>
</div>

<?php if (!$is_detail): ?>
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Department / location groups</div>
            <div class="text-white fs-4 fw-bold"><?php echo esc(number_format($summary_totals['groups'])); ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Assets placed</div>
            <div class="text-white fs-4 fw-bold"><?php echo esc(number_format($summary_totals['assets'])); ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Working</div>
            <div class="text-success fs-4 fw-bold"><?php echo esc(number_format($summary_totals['working'])); ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-secondary border-opacity-10 bg-darker h-100"><div class="card-body p-3">
            <div class="text-white-50 small text-uppercase fw-bold">Repair / missing</div>
            <div class="<?php echo $summary_totals['attention'] > 0 ? 'text-warning' : 'text-white'; ?> fs-4 fw-bold"><?php echo esc(number_format($summary_totals['attention'])); ?></div>
        </div></div>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4 border-secondary border-opacity-10 bg-darker">
    <div class="card-body p-3">
        <form method="GET" class="row g-3 align-items-center">
            <?php if ($is_detail): ?>
                <input type="hidden" name="view" value="detail">
                <input type="hidden" name="department" value="<?php echo esc($detail_department); ?>">
                <input type="hidden" name="location" value="<?php echo esc($detail_location); ?>">
            <?php endif; ?>
            <div class="col-12 col-md-8">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-dark border-secondary border-opacity-25 text-white-50"><i class="fas fa-search"></i></span>
                    <input type="text" name="search" class="form-control bg-dark border-secondary border-opacity-25 text-white placeholder-secondary"
                           placeholder="<?php echo $is_detail ? 'Search serial, item, brand, model, accountable person...' : 'Search department or location...'; ?>"
                           value="<?php echo esc($search_query); ?>">
                </div>
            </div>
            <div class="col-12 col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-secondary btn-sm flex-fill">Apply Search</button>
                <?php if ($search_query !== ''): ?>
                    <a href="locations.php<?php echo $is_detail ? '?' . esc(http_build_query(['view' => 'detail', 'department' => $detail_department, 'location' => $detail_location])) : ''; ?>"
                       class="btn btn-outline-secondary btn-sm" title="Clear search"><i class="fas fa-times"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php if ($assets_error): ?>
    <div class="alert alert-warning bg-dark border-warning border-opacity-25 text-warning">
        <i class="fas fa-exclamation-triangle me-2"></i>
        Asset locations could not be loaded. The assets table may be missing department/location columns on this install.
    </div>
<?php endif; ?>

<?php if ($is_detail): ?>
<div class="glass-card border-secondary border-opacity-10 bg-dark">
    <div class="table-responsive">
        <table class="table table-modern align-middle mb-0">
            <thead class="bg-darker">
                <tr>
                    <th class="ps-4 py-3 text-white-50 text-uppercase small fw-bold">Serial Number</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Item</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Category</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Status</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Person Accountable</th>
                    <th class="pe-4 py-3 text-white-50 text-uppercase small fw-bold">Deployed</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($detail_assets as $asset): ?>
                    <?php $meta = $status_meta[$asset['status']] ?? ['label' => ucfirst((string) $asset['status']), 'class' => 'bg-secondary']; ?>
                    <tr>
                        <td class="ps-4 py-3">
                            <a href="inventory_details.php?id=<?php echo esc((int) $asset['id']); ?>"
                               class="text-white fw-bold font-monospace text-decoration-none"><?php echo esc($asset['serial_number']); ?></a>
                        </td>
                        <td class="py-3">
                            <div class="text-white fw-bold"><?php echo esc($asset['item_name']); ?></div>
                            <div class="text-white-50 small opacity-75"><?php echo esc(trim(($asset['brand'] ?? '') . ' ' . ($asset['model'] ?? '')) ?: '—'); ?></div>
                        </td>
                        <td class="py-3"><span class="text-white-50 small"><?php echo esc($asset['category']); ?></span></td>
                        <td class="py-3"><span class="badge <?php echo esc($meta['class']); ?>"><?php echo esc($meta['label']); ?></span></td>
                        <td class="py-3"><span class="text-white-50 small"><?php echo esc($asset['received_by'] ?: '—'); ?></span></td>
                        <td class="pe-4 py-3">
                            <span class="text-white-50 small"><?php echo esc(!empty($asset['deployment_date']) ? date('M d, Y', strtotime($asset['deployment_date'])) : '—'); ?></span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($detail_assets)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-5">
                            <div class="text-white-50 opacity-25 mb-3"><i class="fas fa-map-marker-alt fa-3x"></i></div>
                            <h6 class="text-white">No assets here</h6>
                            <p class="text-white-50 small mb-0">No assets match this department / location<?php echo $search_query !== '' ? ' and search' : ''; ?>.</p>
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
            Showing <?php echo esc($offset + 1); ?> to <?php echo esc(min($offset + $items_per_page, $detail_total)); ?> of
            <?php echo esc(number_format($detail_total)); ?> assets
        </div>
        <nav aria-label="Location Assets Pagination">
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link bg-dark border-secondary text-white"
                       href="?<?php echo esc(http_build_query(array_merge($detail_params, ['page' => max(1, $page - 1)]))); ?>">Previous</a>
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
                           href="?<?php echo esc(http_build_query(array_merge($detail_params, ['page' => $i]))); ?>"><?php echo esc($i); ?></a>
                    </li>
                <?php endfor; ?>
                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                    <a class="page-link bg-dark border-secondary text-white"
                       href="?<?php echo esc(http_build_query(array_merge($detail_params, ['page' => min($total_pages, $page + 1)]))); ?>">Next</a>
                </li>
            </ul>
        </nav>
    </div>
<?php endif; ?>

<?php else: ?>
<div class="glass-card border-secondary border-opacity-10 bg-dark mb-4">
    <div class="table-responsive">
        <table class="table table-modern align-middle mb-0">
            <thead class="bg-darker">
                <tr>
                    <th class="ps-4 py-3 text-white-50 text-uppercase small fw-bold">Department</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold">Location / Room</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Total</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Working</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Repair</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Retired</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Missing</th>
                    <th class="pe-4 py-3 text-end text-white-50 text-uppercase small fw-bold">Assets</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($location_groups as $g): ?>
                    <?php
                    // *_key is '' for the NULL/blank group (see summary query).
                    $link = 'locations.php?' . http_build_query([
                        'view' => 'detail',
                        'department' => $g['department_key'],
                        'location' => $g['location_key'],
                    ]);
                    ?>
                    <tr>
                        <td class="ps-4 py-3"><span class="text-white fw-bold"><?php echo esc($g['department']); ?></span></td>
                        <td class="py-3"><span class="text-white-50"><i class="fas fa-map-marker-alt me-1 opacity-50"></i><?php echo esc($g['location']); ?></span></td>
                        <td class="py-3 text-center"><span class="text-white fw-bold"><?php echo esc(number_format((int) $g['total'])); ?></span></td>
                        <td class="py-3 text-center"><span class="text-success"><?php echo esc(number_format((int) $g['working'])); ?></span></td>
                        <td class="py-3 text-center"><span class="<?php echo (int) $g['repair'] > 0 ? 'text-warning fw-bold' : 'text-white-50'; ?>"><?php echo esc(number_format((int) $g['repair'])); ?></span></td>
                        <td class="py-3 text-center"><span class="text-white-50"><?php echo esc(number_format((int) $g['retired'])); ?></span></td>
                        <td class="py-3 text-center"><span class="<?php echo (int) $g['missing'] > 0 ? 'text-danger fw-bold' : 'text-white-50'; ?>"><?php echo esc(number_format((int) $g['missing'])); ?></span></td>
                        <td class="pe-4 py-3 text-end">
                            <a href="<?php echo esc($link); ?>" class="btn btn-sm btn-outline-secondary">
                                <i class="fas fa-list me-1"></i>View
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($location_groups)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-5">
                            <div class="text-white-50 opacity-25 mb-3"><i class="fas fa-map-marker-alt fa-3x"></i></div>
                            <h6 class="text-white">No asset locations found</h6>
                            <p class="text-white-50 small mb-0"><?php echo $search_query !== '' ? 'No department or location matches your search.' : 'Assets will be grouped here once they have a department and location.'; ?></p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<h2 class="h5 fw-bold text-white mb-3"><i class="fas fa-tint me-2 opacity-75"></i>Consumables by Location</h2>
<?php if ($consumables_error): ?>
    <div class="alert alert-warning bg-dark border-warning border-opacity-25 text-warning">
        <i class="fas fa-exclamation-triangle me-2"></i>
        Consumables could not be loaded. The consumables table may not exist yet on this install.
    </div>
<?php else: ?>
<div class="glass-card border-secondary border-opacity-10 bg-dark">
    <div class="table-responsive">
        <table class="table table-modern align-middle mb-0">
            <thead class="bg-darker">
                <tr>
                    <th class="ps-4 py-3 text-white-50 text-uppercase small fw-bold">Location</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Item Types</th>
                    <th class="py-3 text-white-50 text-uppercase small fw-bold text-center">Total Quantity</th>
                    <th class="pe-4 py-3 text-white-50 text-uppercase small fw-bold text-center">Low-Stock Items</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($consumable_locations as $cl): ?>
                    <tr>
                        <td class="ps-4 py-3"><span class="text-white fw-bold"><?php echo esc($cl['location']); ?></span></td>
                        <td class="py-3 text-center"><span class="text-white"><?php echo esc(number_format((int) $cl['item_types'])); ?></span></td>
                        <td class="py-3 text-center"><span class="text-white"><?php echo esc(number_format((int) $cl['total_quantity'])); ?></span></td>
                        <td class="pe-4 py-3 text-center">
                            <?php if ((int) $cl['low_stock_items'] > 0): ?>
                                <span class="badge bg-danger"><?php echo esc(number_format((int) $cl['low_stock_items'])); ?> low</span>
                            <?php else: ?>
                                <span class="text-success small">OK</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($consumable_locations)): ?>
                    <tr>
                        <td colspan="4" class="text-center py-5">
                            <div class="text-white-50 opacity-25 mb-3"><i class="fas fa-tint fa-3x"></i></div>
                            <h6 class="text-white">No consumables found</h6>
                            <p class="text-white-50 small mb-0"><?php echo $search_query !== '' ? 'No consumable location matches your search.' : 'Consumable stock locations will appear here once items are added.'; ?></p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/../views/footer.php'; ?>
