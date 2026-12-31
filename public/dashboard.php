<?php
require_once __DIR__ . '/../views/header.php';
require_login();

$stats = get_dashboard_stats($pdo);
$recent_activity = get_recent_activity($pdo, 8);
$low_stock_items = get_low_stock_consumables($pdo);

$recent_movements = [];
try {
    $recent_movements = $pdo->query("
        SELECT h.id, h.asset_id, h.action, h.notes, h.created_at,
               a.item_name, a.serial_number, a.status AS asset_status,
               u.full_name AS user_name
        FROM asset_history h
        JOIN assets a ON h.asset_id = a.id
        LEFT JOIN users u ON h.user_id = u.id
        ORDER BY h.created_at DESC
        LIMIT 8
    ")->fetchAll();
} catch (Exception $e) {
    error_log('Dashboard recent movements failed: ' . $e->getMessage());
}
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
    <div>
        <h6 class="text-secondary text-uppercase mb-1 small fw-bold" style="letter-spacing: 0.1em;">Overview</h6>
        <h1 class="h2 mb-0 fw-bold text-white">Dashboard</h1>
    </div>
    <?php if (has_privilege('manage_assets')): ?>
    <div class="d-flex gap-2">
        <a href="inventory_export.php" class="btn btn-outline-secondary btn-sm flex-fill flex-md-grow-0">
            <i class="fas fa-download me-2"></i>Export Inventory
        </a>
        <a href="inventory_add.php" class="btn btn-primary btn-sm flex-fill flex-md-grow-0">
            <i class="fas fa-plus me-2"></i>Add Asset
        </a>
    </div>
    <?php endif; ?>
</div>


<div class="row g-3 g-lg-4 mb-4">
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="glass-card stats-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between mb-3">
                    <div class="stat-icon text-primary bg-primary bg-opacity-10 rounded-3 d-flex align-items-center justify-content-center" style="width: 48px; height: 48px;">
                        <i class="fas fa-desktop"></i>
                    </div>
                    <div class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">
                        <i class="fas fa-check me-1 small"></i><?php echo (int) $stats['assets_working']; ?> working
                    </div>
                </div>
                <h2 class="display-6 fw-bold text-white mb-1"><?php echo (int) $stats['assets_total']; ?></h2>
                <div class="text-secondary small">Total Assets Managed</div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="glass-card stats-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between mb-3">
                    <div class="stat-icon text-danger bg-danger bg-opacity-10 rounded-3 d-flex align-items-center justify-content-center" style="width: 48px; height: 48px;">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>
                    <?php if ($stats['low_stock_count'] > 0): ?>
                        <div class="badge bg-danger rounded-pill px-3 animate-pulse">Action Req</div>
                    <?php endif; ?>
                </div>
                <h2 class="display-6 fw-bold text-white mb-1"><?php echo (int) $stats['low_stock_count']; ?></h2>
                <div class="text-secondary small">Low-Stock Consumables (of <?php echo (int) $stats['consumables_total']; ?>)</div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="glass-card stats-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between mb-3">
                    <div class="stat-icon text-warning bg-warning bg-opacity-10 rounded-3 d-flex align-items-center justify-content-center" style="width: 48px; height: 48px;">
                        <i class="fas fa-clipboard-list"></i>
                    </div>
                    <?php if ($stats['accountability_pending'] > 0): ?>
                        <a href="accountability_tally.php" class="badge bg-warning bg-opacity-10 text-warning rounded-pill px-3 text-decoration-none">Review</a>
                    <?php endif; ?>
                </div>
                <h2 class="display-6 fw-bold text-white mb-1"><?php echo (int) $stats['accountability_pending']; ?></h2>
                <div class="text-secondary small">Accountability Pending / Overdue</div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="glass-card stats-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between mb-3">
                    <div class="stat-icon text-success bg-success bg-opacity-10 rounded-3 d-flex align-items-center justify-content-center" style="width: 48px; height: 48px;">
                        <i class="fas fa-users"></i>
                    </div>
                </div>
                <h2 class="display-6 fw-bold text-white mb-1"><?php echo (int) $stats['staff_active']; ?></h2>
                <div class="text-secondary small">Active Tech Staff</div>
            </div>
        </div>
    </div>
</div>

<div class="glass-card mb-4">
    <div class="card-body d-flex flex-wrap align-items-center gap-2 py-3">
        <span class="text-secondary small fw-bold text-uppercase me-2" style="letter-spacing: 0.05em;">Assets by Status</span>
        <span class="badge rounded-pill bg-success bg-opacity-10 text-success px-3">Working: <?php echo (int) $stats['assets_working']; ?></span>
        <span class="badge rounded-pill bg-warning bg-opacity-10 text-warning px-3">For Repair: <?php echo (int) $stats['assets_repair']; ?></span>
        <span class="badge rounded-pill bg-danger bg-opacity-10 text-danger px-3">Missing: <?php echo (int) $stats['assets_missing']; ?></span>
        <span class="badge rounded-pill bg-secondary bg-opacity-10 text-secondary px-3">Retired: <?php echo (int) $stats['assets_retired']; ?></span>
    </div>
</div>

<?php if (!empty($low_stock_items)): ?>
<div class="glass-card border-danger border-opacity-25 mb-4">
    <div class="card-header bg-danger bg-opacity-10 border-danger border-opacity-25 d-flex justify-content-between align-items-center py-3">
        <h5 class="mb-0 text-white fw-bold"><i class="fas fa-exclamation-triangle me-2 text-danger"></i>Low Stock Alert</h5>
        <a href="consumables.php" class="btn btn-sm btn-outline-danger">View All</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-modern align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-4">Item</th>
                        <th class="text-center">Current Stock</th>
                        <th class="text-center">Min. Stock</th>
                        <th class="text-center">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($low_stock_items as $item): ?>
                        <tr>
                            <td class="ps-4">
                                <div class="text-white fw-medium"><?php echo esc($item['item_name']); ?></div>
                                <div class="text-white-50 small"><?php echo esc($item['brand']); ?> • <?php echo esc($item['category']); ?></div>
                            </td>
                            <td class="text-center">
                                <span class="text-danger fw-bold"><?php echo (int) $item['quantity']; ?></span>
                                <span class="text-white-50 small"><?php echo esc($item['unit']); ?>s</span>
                            </td>
                            <td class="text-center">
                                <span class="text-white-50"><?php echo (int) $item['min_quantity']; ?></span>
                            </td>
                            <td class="text-center">
                                <?php if ($item['quantity'] == 0): ?>
                                    <span class="badge bg-danger text-uppercase">Out of Stock</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark text-uppercase">Low Stock</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card border-secondary border-opacity-25 mb-4">
    <div
        class="card-header border-secondary border-opacity-25 bg-transparent d-flex justify-content-between align-items-center py-3">
        <h5 class="mb-0 text-white fw-bold"><i class="fas fa-exchange-alt me-2 text-primary"></i>Recent Asset Movements</h5>
        <a href="inventory.php" class="btn btn-link btn-sm text-decoration-none text-primary fw-medium">View Inventory <i
                class="fas fa-arrow-right ms-1"></i></a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead>
                    <tr>
                        <th class="ps-4">Asset</th>
                        <th>Action</th>
                        <th>Status</th>
                        <th>By</th>
                        <th class="text-end pe-4">When</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_movements as $movement): ?>
                        <tr>
                            <td class="ps-4">
                                <div class="text-white fw-medium">
                                    <a href="inventory_details.php?id=<?php echo (int) $movement['asset_id']; ?>" class="text-white text-decoration-none"><?php echo esc($movement['item_name']); ?></a>
                                </div>
                                <div class="text-muted small" style="font-size: 0.75rem;">
                                    <?php echo esc($movement['serial_number'] ?: 'No serial'); ?> • <?php echo esc($movement['notes']); ?>
                                </div>
                            </td>
                            <td><span class="badge rounded-pill bg-primary bg-opacity-10 text-primary text-uppercase"
                                    style="letter-spacing:0.05em;"><?php echo esc(str_replace('_', ' ', $movement['action'])); ?></span></td>
                            <td><span
                                    class="badge rounded-pill <?php echo get_status_badge($movement['asset_status']); ?> bg-opacity-10"><?php echo esc(ucfirst($movement['asset_status'])); ?></span>
                            </td>
                            <td>
                                <span class="text-secondary small"><?php echo esc($movement['user_name'] ?: 'System'); ?></span>
                            </td>
                            <td class="text-end pe-4">
                                <span class="small text-white-50"><?php echo esc(time_ago($movement['created_at'])); ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($recent_movements)): ?>
                        <tr>
                            <td colspan="5" class="text-center py-5 text-muted">
                                <i class="fas fa-boxes fa-3x mb-3 opacity-25"></i>
                                <p>No recent asset movements found.</p>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card border-secondary border-opacity-25">
    <div class="card-header border-secondary border-opacity-25 bg-transparent d-flex justify-content-between align-items-center py-3">
        <h5 class="mb-0 text-white fw-bold"><i class="fas fa-wave-square me-2 text-success"></i>Recent Activity</h5>
        <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Live</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead>
                    <tr>
                        <th class="ps-4">User</th>
                        <th>Action</th>
                        <th>Details</th>
                        <th class="text-end pe-4">Time</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_activity as $log): ?>
                        <tr>
                            <td class="ps-4">
                                <div class="d-flex align-items-center">
                                    <div class="avatar-circle bg-dark border border-secondary text-secondary rounded-circle d-flex align-items-center justify-content-center me-2"
                                        style="width:32px;height:32px;font-size:0.7rem;">
                                        <?php echo esc($log['full_name'] ? substr($log['full_name'], 0, 1) : '?'); ?>
                                    </div>
                                    <span class="small text-white"><?php echo esc($log['full_name'] ?: 'System'); ?></span>
                                </div>
                            </td>
                            <td>
                                <?php
                                    $action = strtoupper($log['action']);
                                    $badgeClass = 'bg-secondary text-secondary';
                                    if (str_contains($action, 'DELETE')) { $badgeClass = 'bg-danger text-danger'; }
                                    elseif (str_contains($action, 'CREATE') || str_contains($action, 'ADD')) { $badgeClass = 'bg-success text-success'; }
                                    elseif (str_contains($action, 'UPDATE') || str_contains($action, 'EDIT')) { $badgeClass = 'bg-warning text-warning'; }
                                    elseif (str_contains($action, 'LOGIN') || str_contains($action, 'LOGOUT')) { $badgeClass = 'bg-info text-info'; }
                                ?>
                                <span class="badge rounded-pill <?php echo $badgeClass; ?> bg-opacity-10 text-uppercase" style="font-size:0.65rem; letter-spacing:0.05em;">
                                    <?php echo esc($log['action']); ?>
                                </span>
                            </td>
                            <td>
                                <div class="text-white-50 small text-truncate" style="max-width: 300px;" title="<?php echo esc($log['details']); ?>">
                                    <?php echo esc($log['details']); ?>
                                </div>
                            </td>
                            <td class="text-end pe-4">
                                <span class="small text-white-50"><?php echo esc(time_ago($log['created_at'])); ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($recent_activity)): ?>
                        <tr>
                            <td colspan="4" class="text-center py-5 text-muted">
                                <i class="fas fa-wave-square fa-3x mb-3 opacity-25"></i>
                                <p>No recent activity found.</p>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/vanilla-tilt/1.7.0/vanilla-tilt.min.js"></script>

<?php require_once __DIR__ . '/../views/footer.php'; ?>
