<?php
// api/get_groups.php - Получение групп для подгруппы

require_once '../config.php';
require_once '../db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$subgroup_id = isset($_GET['subgroup_id']) ? intval($_GET['subgroup_id']) : 0;

if ($subgroup_id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid subgroup ID']);
    exit;
}

try {
    $db = Database::getInstance();
    $groups = $db->fetchAll("
        SELECT 
            g.id, 
            g.name,
            COUNT(sgm.student_id) AS student_count
        FROM student_groups g
        LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
        WHERE g.subgroup_id = :subgroup_id
        GROUP BY g.id
        ORDER BY g.name
    ", ['subgroup_id' => $subgroup_id]);
    
    echo json_encode($groups);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>