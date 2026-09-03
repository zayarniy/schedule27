<?php
// api/get_subgroups.php - Получение подгрупп для класса

require_once '../config.php';
require_once '../db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;

if ($class_id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid class ID']);
    exit;
}

try {
    $db = Database::getInstance();
    $subgroups = $db->fetchAll(
        "SELECT id, name FROM subgroups WHERE class_id = :class_id ORDER BY name",
        ['class_id' => $class_id]
    );
    echo json_encode($subgroups);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>