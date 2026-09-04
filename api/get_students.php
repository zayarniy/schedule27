<?php
// api/get_students.php - Получение учеников с фильтром по классу

require_once '../config.php';
require_once '../db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;

try {
    $db = Database::getInstance();
    
    $sql = "SELECT id, last_name, first_name, patronymic FROM students";
    $params = [];
    
    if ($class_id > 0) {
        $sql .= " WHERE class_id = :class_id";
        $params['class_id'] = $class_id;
    }
    
    $sql .= " ORDER BY last_name, first_name";
    
    $students = $db->fetchAll($sql, $params);
    echo json_encode($students);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>