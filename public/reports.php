<?php
require_once __DIR__ . '/../views/header.php';

require_login();
if (!has_privilege('view_reports')) {
    redirect('dashboard.php');
}


$total_assets = (int) $pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL")->fetchColumn();
$working_assets = (int) $pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL AND status = 'working'")->fetchColumn();
$low_stock_count = (int) $pdo->query("SELECT COUNT(*) FROM consumables WHERE quantity <= min_quantity")->fetchColumn();
$working_rate = $total_assets > 0 ? round(($working_assets / $total_assets) * 100, 1) : 0;

$assets_by_category = $pdo->query("SELECT COALESCE(NULLIF(category, ''), 'Uncategorized') as category, COUNT(*) as count FROM assets WHERE deleted_at IS NULL GROUP BY category")->fetchAll();

$assets_by_status = $pdo->query("SELECT status, COUNT(*) as count FROM assets WHERE deleted_at IS NULL GROUP BY status")->fetchAll();

$assets_by_department = $pdo->query("
    SELECT COALESCE(NULLIF(department, ''), 'Unassigned') as department, COUNT(*) as asset_count
    FROM assets
    WHERE deleted_at IS NULL
    GROUP BY department
    ORDER BY asset_count DESC
    LIMIT 10
")->fetchAll();


?>

<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <h6 class="text-secondary text-uppercase mb-1 small fw-bold" style="letter-spacing: 0.1em;">Analytics</h6>
        <h1 class="h2 mb-0 fw-bold text-white">System Reports</h1>
    </div>
    <?php if (has_privilege('manage_assets')): ?>
    <div class="d-flex gap-2">
        <a href="inventory_export.php" class="btn btn-primary btn-sm"><i class="fas fa-download me-2"></i>Export Inventory CSV</a>
    </div>
    <?php endif; ?>
</div>


<div class="row mb-4 g-4">
    <div class="col-md-4">
        <div class="stat-card h-100" data-tilt data-tilt-glare data-tilt-max-glare="0.5">
            <div class="d-flex justify-content-between mb-4">
                <div class="stat-icon text-primary bg-primary bg-opacity-10">
                    <i class="fas fa-desktop"></i>
                </div>
                
                <div class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Live</div>
            </div>
            <h2 class="display-6 fw-bold text-white mb-1"><?php echo $total_assets; ?></h2>
            <div class="text-secondary small">Total Assets</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="stat-card h-100" data-tilt data-tilt-glare data-tilt-max-glare="0.5">
            <div class="d-flex justify-content-between mb-4">
                <div class="stat-icon text-success bg-success bg-opacity-10">
                    <i class="fas fa-check-circle"></i>
                </div>
            </div>
            <h2 class="display-6 fw-bold text-white mb-1"><?php echo $working_assets; ?></h2>
            <div class="text-secondary small">Working Assets (<?php echo $working_rate; ?>%)</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="stat-card h-100" data-tilt data-tilt-glare data-tilt-max-glare="0.5">
            <div class="d-flex justify-content-between mb-4">
                <div class="stat-icon text-info bg-info bg-opacity-10">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
            </div>
            <h2 class="display-6 fw-bold text-white mb-1"><?php echo $low_stock_count; ?></h2>
            <div class="text-secondary small">Low-Stock Consumables</div>
        </div>
    </div>
</div>


<ul class="nav nav-pills mb-4" id="analyticsTabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="category-tab" data-bs-toggle="tab" data-bs-target="#category" type="button" role="tab" aria-controls="category" aria-selected="true">
            <i class="fas fa-tags me-2"></i>Category Distribution
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="status-tab" data-bs-toggle="tab" data-bs-target="#status" type="button" role="tab" aria-controls="status" aria-selected="false">
            <i class="fas fa-layer-group me-2"></i>Status Analysis
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="department-tab" data-bs-toggle="tab" data-bs-target="#department" type="button" role="tab" aria-controls="department" aria-selected="false">
            <i class="fas fa-building me-2"></i>Assets by Department
        </button>
    </li>
</ul>


<div class="tab-content" id="analyticsTabsContent">
    
    
    <div class="tab-pane fade show active" id="category" role="tabpanel" aria-labelledby="category-tab">
        <div class="card border-secondary border-opacity-25 shadow-lg">
            <div class="card-header bg-transparent border-secondary border-opacity-25 py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 text-white fw-bold">Asset Categories (Pie)</h5>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#categoryData" aria-expanded="false">
                    <i class="fas fa-table me-1"></i> View Data
                </button>
            </div>
            <div class="card-body p-4">
                <div id="categoryChart" style="width: 100%; height: 500px;"></div>
            </div>
            <div class="collapse" id="categoryData">
                <div class="card-footer bg-transparent border-top border-secondary border-opacity-25">
                     <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 text-white">
                            <thead><tr><th>Category</th><th class="text-end">Count</th></tr></thead>
                            <tbody>
                                <?php foreach ($assets_by_category as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['category']); ?></td>
                                    <td class="text-end"><?php echo $row['count']; ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    
    <div class="tab-pane fade" id="status" role="tabpanel" aria-labelledby="status-tab">
        <div class="card border-secondary border-opacity-25 shadow-lg">
             <div class="card-header bg-transparent border-secondary border-opacity-25 py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 text-white fw-bold">Asset Statuses (3D)</h5>
                 <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#statusData" aria-expanded="false">
                    <i class="fas fa-table me-1"></i> View Data
                </button>
            </div>
            <div class="card-body p-4">
                <div id="statusChart" style="width: 100%; height: 500px;"></div>
            </div>
             <div class="collapse" id="statusData">
                <div class="card-footer bg-transparent border-top border-secondary border-opacity-25">
                     <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 text-white">
                            <thead><tr><th>Status</th><th class="text-end">Count</th></tr></thead>
                            <tbody>
                                <?php foreach ($assets_by_status as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars(ucfirst($row['status'])); ?></td>
                                    <td class="text-end"><?php echo $row['count']; ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    
    <div class="tab-pane fade" id="department" role="tabpanel" aria-labelledby="department-tab">
        <div class="card border-secondary border-opacity-25 shadow-lg">
             <div class="card-header bg-transparent border-secondary border-opacity-25 py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 text-white fw-bold">Assets per Department (Bar)</h5>
                 <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#departmentData" aria-expanded="false">
                    <i class="fas fa-table me-1"></i> View Data
                </button>
            </div>
            <div class="card-body p-4">
                <div id="departmentChart" style="width: 100%; height: 500px;"></div>
            </div>
             <div class="collapse" id="departmentData">
                <div class="card-footer bg-transparent border-top border-secondary border-opacity-25">
                     <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 text-white">
                            <thead><tr><th>Department</th><th class="text-end">Assets</th></tr></thead>
                            <tbody>
                                <?php foreach ($assets_by_department as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['department']); ?></td>
                                    <td class="text-end"><?php echo $row['asset_count']; ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>


<script src="https://cdn.jsdelivr.net/npm/echarts@5.4.3/dist/echarts.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/echarts-gl@2.0.9/dist/echarts-gl.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/vanilla-tilt/1.7.0/vanilla-tilt.min.js"></script>

<script>
    // Data from PHP
    const categoryData = <?php echo json_encode(array_map(function($row) {
        return ['name' => ucfirst($row['category']), 'value' => $row['count']];
    }, $assets_by_category), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

    const statusLabels = <?php echo json_encode(array_map('ucfirst', array_column($assets_by_status, 'status')), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    const statusValues = <?php echo json_encode(array_column($assets_by_status, 'count'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

    const departmentLabels = <?php echo json_encode(array_column($assets_by_department, 'department'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    const departmentValues = <?php echo json_encode(array_column($assets_by_department, 'asset_count'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

    const colorPalette = ['#00B5C5', '#ED1C24', '#33C9D6', '#FF7A7F', '#007E8C', '#F59E0B', '#10B981', '#94A3B8'];

    // --- Charts ---

    // 1. Category (Pie)
    const categoryChart = echarts.init(document.getElementById('categoryChart'), 'dark', {renderer: 'canvas'});
    const categoryOption = {
        color: ['#00B5C5', '#ED1C24', '#33C9D6', '#FF7A7F', '#007E8C', '#F59E0B', '#10B981', '#94A3B8'],
        backgroundColor: 'transparent',
        tooltip: { trigger: 'item', formatter: '{a} <br/>{b}: {c} ({d}%)' },
        legend: { top: 'bottom', textStyle: { color: '#ccc' } },
        series: [
            {
                name: 'Assets',
                type: 'pie',
                radius: ['40%', '70%'],
                avoidLabelOverlap: false,
                itemStyle: {
                    borderRadius: 10,
                    borderColor: '#1e1e2f',
                    borderWidth: 2
                },
                label: { show: false, position: 'center' },
                emphasis: {
                    label: { show: true, fontSize: 24, fontWeight: 'bold' }
                },
                labelLine: { show: false },
                data: categoryData
            }
        ]
    };
    categoryChart.setOption(categoryOption);

    // 2. Status (3D Bar)
    const statusChart = echarts.init(document.getElementById('statusChart'), 'dark');
    // Prepare 3D Data: [x, y, z] -> [index, 0, value]
    const statusData3D = statusValues.map((val, index) => {
        return {
            value: [index, 0, val],
            itemStyle: { color: colorPalette[index % colorPalette.length] }
        };
    });

    const statusOption = {
        backgroundColor: 'transparent',
        tooltip: {},
        xAxis3D: {
            type: 'category',
            data: statusLabels,
            name: 'Status',
            axisLabel: { color: '#ccc', interval: 0 }
        },
        yAxis3D: {
            type: 'category',
            data: [''],
            axisTick: { show: false },
            axisLabel: { show: false }
        },
        zAxis3D: {
            type: 'value',
            name: 'Count',
            axisLabel: { color: '#ccc' }
        },
        grid3D: {
            boxWidth: 200,
            boxDepth: 20,
            viewControl: {
                autoRotate: true,
                alpha: 30,
                beta: 30,
                projection: 'perspective' // or 'orthographic'
            },
            light: {
                main: { intensity: 1.2, shadow: true },
                ambient: { intensity: 0.3 }
            }
        },
        series: [{
            type: 'bar3D',
            data: statusData3D,
            shading: 'lambert',
            label: {
                show: true,
                fontSize: 14,
                borderWidth: 1,
                formatter: '{c}' // Show count
            },
            emphasis: { label: { show: true } }
        }]
    };
    statusChart.setOption(statusOption);

    // 3. Department (Horizontal Bar)
    const departmentChart = echarts.init(document.getElementById('departmentChart'), 'dark');
    const departmentOption = {
        backgroundColor: 'transparent',
        tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
        grid: { left: '3%', right: '4%', bottom: '3%', containLabel: true },
        xAxis: { type: 'value', axisLabel: { color: '#ccc' }, splitLine: { lineStyle: { color: '#333' } } },
        yAxis: { type: 'category', data: departmentLabels, axisLabel: { color: '#ccc' } },
        series: [{
            name: 'Assets',
            type: 'bar',
            data: departmentValues,
            itemStyle: {
                color: {
                    type: 'linear', x: 0, y: 0, x2: 1, y2: 0,
                    colorStops: [{ offset: 0, color: '#00B5C5' }, { offset: 1, color: '#007E8C' }]
                },
                borderRadius: [0, 5, 5, 0]
            }
        }]
    };
    departmentChart.setOption(departmentOption);


    // Resize logic
    const tabEls = document.querySelectorAll('button[data-bs-toggle="tab"]');
    tabEls.forEach(tabEl => {
        tabEl.addEventListener('shown.bs.tab', function (event) {
            categoryChart.resize();
            statusChart.resize();
            departmentChart.resize();
        });
    });

    window.addEventListener('resize', function() {
        categoryChart.resize();
        statusChart.resize();
        departmentChart.resize();
    });
</script>

<?php require_once __DIR__ . '/../views/footer.php'; ?>
