<?php
// api/stats.php - Получение статистики для дашборда

require_once '../config.php';
require_once '../db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

try {
    $db = Database::getInstance();
    
    $stats = [];
    $stats['teachers'] = $db->fetchOne("SELECT COUNT(*) AS count FROM teachers")['count'] ?? 0;
    $stats['students'] = $db->fetchOne("SELECT COUNT(*) AS count FROM students")['count'] ?? 0;
    $stats['classes'] = $db->fetchOne("SELECT COUNT(*) AS count FROM classes")['count'] ?? 0;
    $stats['schedule'] = $db->fetchOne("SELECT COUNT(*) AS count FROM schedule")['count'] ?? 0;
    $stats['rooms'] = $db->fetchOne("SELECT COUNT(*) AS count FROM rooms")['count'] ?? 0;
    
    echo json_encode($stats);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database error']);
}
?>