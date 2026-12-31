<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';

session_start();
header('Content-Type: application/json');

if (!is_logged_in()) {
    echo json_encode([]);
    exit;
}

$events = [];


$stmt = $pdo->query("SELECT id, item_name, deployment_date FROM assets WHERE deployment_date IS NOT NULL");
$assets = $stmt->fetchAll();

foreach ($assets as $asset) {
    $events[] = [
        'title' => "Deployed: {$asset['item_name']}",
        'start' => $asset['deployment_date'],
        'url' => "inventory_edit.php?id={$asset['id']}",
        'color' => '#28a745' 
    ];
}

// Accountability due dates (column added by update_db.php; guard its existence).
try {
    if ($pdo->query("SHOW COLUMNS FROM assets LIKE 'accountability_due_date'")->rowCount() > 0) {
        $stmt = $pdo->query("SELECT id, item_name, accountability_due_date FROM assets WHERE accountability_due_date IS NOT NULL AND deleted_at IS NULL");
        foreach ($stmt->fetchAll() as $asset) {
            $events[] = [
                'title' => "Accountability due: {$asset['item_name']}",
                'start' => $asset['accountability_due_date'],
                'url' => "inventory_details.php?id={$asset['id']}",
                'color' => '#fd7e14'
            ];
        }
    }
} catch (Exception $e) {
    error_log('Calendar accountability events failed: ' . $e->getMessage());
}

$audits = [];
if (has_role('admin')) {
    $stmt = $pdo->query("SELECT a.id, a.action, a.details, a.created_at, u.full_name FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id ORDER BY a.created_at DESC LIMIT 500");
    $audits = $stmt->fetchAll();
}

foreach ($audits as $audit) {
    $events[] = [
        'title' => ($audit['full_name'] ?: 'System') . ': ' . $audit['action'],
        'start' => date('Y-m-d', strtotime($audit['created_at'])),
        'url' => 'audit_logs.php',
        'color' => '#6c757d'
    ];
}

echo json_encode($events);
