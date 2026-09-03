<?php
// api/create_schedule_cell.php - Создание ячейки расписания

require_once '../config.php';
require_once '../db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$lesson_id = isset($_POST['lesson_id']) ? intval($_POST['lesson_id']) : 0;
$subgroup_id = isset($_POST['subgroup_id']) ? intval($_POST['subgroup_id']) : 0;

if ($lesson_id <= 0 || $subgroup_id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid parameters']);
    exit;
}

try {
    $db = Database::getInstance();
    
    // Проверяем, не существует ли уже
    $exists = $db->fetchOne(
        "SELECT id FROM schedule WHERE template_id = :template_id AND subgroup_id = :subgroup_id",
        ['template_id' => $lesson_id, 'subgroup_id' => $subgroup_id]
    );
    
    if ($exists) {
        echo json_encode(['id' => $exists['id']]);
        exit;
    }
    
    $id = $db->insert('schedule', [
        'template_id' => $lesson_id,
        'subgroup_id' => $subgroup_id,
        'teacher_id' => null,
        'subject_id' => null,
        'room_id' => null,
        'student_group_id' => null,
        'additional_info' => null
    ]);
    
    echo json_encode(['id' => $id]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>