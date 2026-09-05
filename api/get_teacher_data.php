<?php
// api/get_teacher_data.php - Получение данных учителя (кабинет и предметы)

require_once '../config.php';
require_once '../db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;

if ($teacher_id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid teacher ID']);
    exit;
}

try {
    $db = Database::getInstance();
    
    // Получаем основный кабинет учителя
    $teacher = $db->fetchOne("
        SELECT main_room_id FROM teachers WHERE id = :id
    ", ['id' => $teacher_id]);
    
    // Получаем предметы учителя
    $subjects = $db->fetchAll("
        SELECT s.id, s.name 
        FROM teacher_subjects ts
        JOIN subjects s ON ts.subject_id = s.id
        WHERE ts.teacher_id = :teacher_id
        ORDER BY s.name
    ", ['teacher_id' => $teacher_id]);
    
    echo json_encode([
        'main_room_id' => $teacher ? $teacher['main_room_id'] : null,
        'subjects' => $subjects
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>