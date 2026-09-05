<?php
// schedule.php - Управление расписанием

require_once 'config.php';
require_once 'db.php';

// Проверка авторизации
if (!isset($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = Database::getInstance();

// ============================================
// Получение данных для фильтров
// ============================================
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");
$templates = $db->fetchAll("SELECT DISTINCT name FROM lesson_templates ORDER BY name");

// ============================================
// Обработка AJAX-запросов
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === '1') {
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    $response = ['success' => false, 'message' => '', 'data' => null];
    
    try {
        // Обновление ячейки
        if ($action === 'update_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            $teacher_id = !empty($_POST['teacher_id']) ? intval($_POST['teacher_id']) : null;
            $subject_id = !empty($_POST['subject_id']) ? intval($_POST['subject_id']) : null;
            $room_id = !empty($_POST['room_id']) ? intval($_POST['room_id']) : null;
            $student_group_id = !empty($_POST['student_group_id']) ? intval($_POST['student_group_id']) : null;
            $additional_info = trim($_POST['additional_info'] ?? '');
            
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'teacher_id' => $teacher_id,
                    'subject_id' => $subject_id,
                    'room_id' => $room_id,
                    'student_group_id' => $student_group_id,
                    'additional_info' => $additional_info ?: null
                ], 'id = :id', ['id' => $schedule_id]);
                
                $updated = $db->fetchOne("
                    SELECT 
                        s.*,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS group_name
                    FROM schedule s
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                    WHERE s.id = :id
                ", ['id' => $schedule_id]);
                
                $response['success'] = true;
                $response['message'] = 'Ячейка обновлена';
                $response['data'] = $updated;
            }
        }
        
        // Копирование ячейки
        elseif ($action === 'copy_cell') {
            $source_id = intval($_POST['source_id'] ?? 0);
            $target_id = intval($_POST['target_id'] ?? 0);
            
            if ($source_id <= 0 || $target_id <= 0) {
                $response['message'] = 'Неверные ID записей';
            } else {
                $source = $db->fetchOne("SELECT * FROM schedule WHERE id = :id", ['id' => $source_id]);
                if (!$source) {
                    $response['message'] = 'Исходная ячейка не найдена';
                } else {
                    $db->update('schedule', [
                        'teacher_id' => $source['teacher_id'],
                        'subject_id' => $source['subject_id'],
                        'room_id' => $source['room_id'],
                        'student_group_id' => $source['student_group_id'],
                        'additional_info' => $source['additional_info']
                    ], 'id = :id', ['id' => $target_id]);
                    
                    $updated = $db->fetchOne("
                        SELECT 
                            s.*,
                            t.last_name AS teacher_last_name,
                            t.first_name AS teacher_first_name,
                            t.patronymic AS teacher_patronymic,
                            sub.name AS subject_name,
                            r.name AS room_name,
                            sg.name AS group_name
                        FROM schedule s
                        LEFT JOIN teachers t ON s.teacher_id = t.id
                        LEFT JOIN subjects sub ON s.subject_id = sub.id
                        LEFT JOIN rooms r ON s.room_id = r.id
                        LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                        WHERE s.id = :id
                    ", ['id' => $target_id]);
                    
                    $response['success'] = true;
                    $response['message'] = 'Информация скопирована в ячейку';
                    $response['data'] = $updated;
                }
            }
        }
        
        // Очистка ячейки
        elseif ($action === 'clear_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'teacher_id' => null,
                    'subject_id' => null,
                    'room_id' => null,
                    'student_group_id' => null,
                    'additional_info' => null
                ], 'id = :id', ['id' => $schedule_id]);
                
                $updated = $db->fetchOne("
                    SELECT 
                        s.*,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS group_name
                    FROM schedule s
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                    WHERE s.id = :id
                ", ['id' => $schedule_id]);
                
                $response['success'] = true;
                $response['message'] = 'Ячейка очищена';
                $response['data'] = $updated;
            }
        }
        
        // Назначение группы на ячейку
        elseif ($action === 'assign_group_to_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            $group_id = !empty($_POST['group_id']) ? intval($_POST['group_id']) : null;
            
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'student_group_id' => $group_id
                ], 'id = :id', ['id' => $schedule_id]);
                
                $updated = $db->fetchOne("
                    SELECT 
                        s.*,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS group_name
                    FROM schedule s
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                    WHERE s.id = :id
                ", ['id' => $schedule_id]);
                
                $response['success'] = true;
                $response['message'] = $group_id ? 'Группа назначена на ячейку' : 'Группа удалена с ячейки';
                $response['data'] = $updated;
            }
        }
        
        // Получение всех групп
        elseif ($action === 'get_all_groups') {
            $groups = $db->fetchAll("
                SELECT 
                    g.id, 
                    g.name,
                    COUNT(sgm.student_id) AS student_count
                FROM student_groups g
                LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                GROUP BY g.id
                ORDER BY g.name
            ");
            
            $response['success'] = true;
            $response['data'] = $groups;
        }
        
        // Создание группы
        elseif ($action === 'create_group') {
            $name = trim($_POST['group_name'] ?? '');
            $students = isset($_POST['students']) ? json_decode($_POST['students'], true) : [];
            
            if (empty($name) || empty($students)) {
                $response['message'] = 'Заполните название и выберите хотя бы одного ученика';
            } else {
                $exists = $db->fetchOne(
                    "SELECT id FROM student_groups WHERE name = :name",
                    ['name' => $name]
                );
                
                if ($exists) {
                    $response['message'] = 'Группа с таким именем уже существует';
                } else {
                    $group_id = $db->insert('student_groups', [
                        'name' => $name,
                        'subgroup_id' => null
                    ]);
                    
                    foreach ($students as $student_id) {
                        $db->insert('student_group_members', [
                            'student_id' => intval($student_id),
                            'group_id' => $group_id
                        ]);
                    }
                    
                    $groupData = $db->fetchOne("
                        SELECT 
                            g.id, 
                            g.name,
                            COUNT(sgm.student_id) AS student_count
                        FROM student_groups g
                        LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                        WHERE g.id = :id
                        GROUP BY g.id
                    ", ['id' => $group_id]);
                    
                    $response['success'] = true;
                    $response['message'] = 'Группа "' . $name . '" успешно создана с ' . count($students) . ' учениками';
                    $response['data'] = $groupData;
                }
            }
        }
        
        // Удаление группы
        elseif ($action === 'delete_group') {
            $group_id = intval($_POST['group_id'] ?? 0);
            if ($group_id <= 0) {
                $response['message'] = 'Неверный ID группы';
            } else {
                // Сначала снимаем привязку группы со всех ячеек
                $db->update('schedule', ['student_group_id' => null], 'student_group_id = :id', ['id' => $group_id]);
                // Удаляем членов группы
                $db->delete('student_group_members', 'group_id = :id', ['id' => $group_id]);
                // Удаляем группу
                $db->delete('student_groups', 'id = :id', ['id' => $group_id]);
                
                $response['success'] = true;
                $response['message'] = 'Группа удалена';
            }
        }
        
        // Получение учеников группы
        elseif ($action === 'get_group_students') {
            $group_id = intval($_POST['group_id'] ?? 0);
            if ($group_id <= 0) {
                $response['message'] = 'Неверный ID группы';
            } else {
                $students = $db->fetchAll("
                    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
                    FROM student_group_members sgm
                    JOIN students s ON sgm.student_id = s.id
                    WHERE sgm.group_id = :group_id
                    ORDER BY s.last_name, s.first_name
                ", ['group_id' => $group_id]);
                
                $response['success'] = true;
                $response['data'] = $students;
            }
        }
        
        // Получение учеников для выбора
        elseif ($action === 'get_students_for_group') {
            $class_id = intval($_POST['class_id'] ?? 0);
            $sql = "SELECT id, last_name, first_name, patronymic, class_number FROM students";
            $params = [];
            if ($class_id > 0) {
                $sql .= " WHERE class_id = :class_id";
                $params['class_id'] = $class_id;
            }
            $sql .= " ORDER BY last_name, first_name";
            
            $students = $db->fetchAll($sql, $params);
            $response['success'] = true;
            $response['data'] = $students;
        }
        
        // Быстрое добавление предмета
        elseif ($action === 'quick_add_subject') {
            $name = trim($_POST['name'] ?? '');
            if (!empty($name)) {
                $db->insert('subjects', ['name' => $name]);
                $newSubject = $db->fetchOne("SELECT * FROM subjects WHERE name = :name", ['name' => $name]);
                $response['success'] = true;
                $response['message'] = 'Предмет "' . $name . '" успешно добавлен';
                $response['data'] = $newSubject;
            } else {
                $response['message'] = 'Введите название предмета';
            }
        }
        
        // Быстрое добавление кабинета
        elseif ($action === 'quick_add_room') {
            $name = trim($_POST['name'] ?? '');
            if (!empty($name)) {
                $db->insert('rooms', ['name' => $name]);
                $newRoom = $db->fetchOne("SELECT * FROM rooms WHERE name = :name", ['name' => $name]);
                $response['success'] = true;
                $response['message'] = 'Кабинет "' . $name . '" успешно добавлен';
                $response['data'] = $newRoom;
            } else {
                $response['message'] = 'Введите название кабинета';
            }
        }
        
        // Быстрое добавление учителя
        elseif ($action === 'quick_add_teacher') {
            $last_name = trim($_POST['last_name'] ?? '');
            $first_name = trim($_POST['first_name'] ?? '');
            $patronymic = trim($_POST['patronymic'] ?? '');
            
            if (empty($last_name) || empty($first_name)) {
                $response['message'] = 'Фамилия и имя обязательны для заполнения';
            } else {
                $db->insert('teachers', [
                    'last_name' => $last_name,
                    'first_name' => $first_name,
                    'patronymic' => $patronymic ?: null,
                    'main_room_id' => null,
                    'info' => null
                ]);
                $newTeacher = $db->fetchOne(
                    "SELECT * FROM teachers WHERE last_name = :last_name AND first_name = :first_name",
                    ['last_name' => $last_name, 'first_name' => $first_name]
                );
                $response['success'] = true;
                $response['message'] = 'Учитель "' . $last_name . ' ' . $first_name . '" успешно добавлен';
                $response['data'] = $newTeacher;
            }
        }
        
        // Создание ячейки
        elseif ($action === 'create_schedule_cell') {
            $lesson_id = intval($_POST['lesson_id'] ?? 0);
            $subgroup_id = intval($_POST['subgroup_id'] ?? 0);
            
            if ($lesson_id <= 0 || $subgroup_id <= 0) {
                $response['message'] = 'Неверные параметры';
            } else {
                $exists = $db->fetchOne(
                    "SELECT id FROM schedule WHERE template_id = :template_id AND subgroup_id = :subgroup_id",
                    ['template_id' => $lesson_id, 'subgroup_id' => $subgroup_id]
                );
                
                if ($exists) {
                    $response['success'] = true;
                    $response['data'] = ['id' => $exists['id']];
                } else {
                    $id = $db->insert('schedule', [
                        'template_id' => $lesson_id,
                        'subgroup_id' => $subgroup_id,
                        'teacher_id' => null,
                        'subject_id' => null,
                        'room_id' => null,
                        'student_group_id' => null,
                        'additional_info' => null
                    ]);
                    $response['success'] = true;
                    $response['data'] = ['id' => $id];
                }
            }
        }
        
    } catch (PDOException $e) {
        $response['message'] = 'Ошибка базы данных: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit;
}

// ============================================
// Получение данных для отображения
// ============================================

// Параметры просмотра
$view_class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;
$view_template = isset($_GET['template']) ? trim($_GET['template']) : '';
$view_schedule_name = isset($_GET['schedule_name']) ? trim($_GET['schedule_name']) : '';

// Получаем подгруппы для выбранного класса
$class_subgroups = [];
$schedule_data = [];
$template_lessons = [];
$day_names = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

if ($view_class_id > 0 && !empty($view_template)) {
    $class_subgroups = $db->fetchAll(
        "SELECT * FROM subgroups WHERE class_id = :class_id ORDER BY name",
        ['class_id' => $view_class_id]
    );
    
    $template_lessons = $db->fetchAll(
        "SELECT * FROM lesson_templates WHERE name = :name ORDER BY day_of_week, lesson_order",
        ['name' => $view_template]
    );
    
    if (!empty($class_subgroups) && !empty($template_lessons)) {
        $subgroup_ids = array_column($class_subgroups, 'id');
        $template_ids = array_column($template_lessons, 'id');
        
        $sub_placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));
        $temp_placeholders = implode(',', array_fill(0, count($template_ids), '?'));
        
        $schedule_data = $db->fetchAll("
            SELECT 
                s.*,
                t.last_name AS teacher_last_name,
                t.first_name AS teacher_first_name,
                t.patronymic AS teacher_patronymic,
                sub.name AS subject_name,
                r.name AS room_name,
                sg.name AS group_name
            FROM schedule s
            LEFT JOIN teachers t ON s.teacher_id = t.id
            LEFT JOIN subjects sub ON s.subject_id = sub.id
            LEFT JOIN rooms r ON s.room_id = r.id
            LEFT JOIN student_groups sg ON s.student_group_id = sg.id
            WHERE s.template_id IN ($temp_placeholders) 
            AND s.subgroup_id IN ($sub_placeholders)
        ", array_merge($template_ids, $subgroup_ids));
        
        $schedule_indexed = [];
        foreach ($schedule_data as $row) {
            $key = $row['template_id'] . '_' . $row['subgroup_id'];
            $schedule_indexed[$key] = $row;
        }
        $schedule_data = $schedule_indexed;
    }
}

// Получаем всех учителей, предметы и кабинеты для выпадающих списков
$all_teachers = $db->fetchAll("SELECT * FROM teachers ORDER BY last_name, first_name");
$all_subjects = $db->fetchAll("SELECT * FROM subjects ORDER BY name");
$all_rooms = $db->fetchAll("SELECT * FROM rooms ORDER BY name");

// Получаем все группы
$all_groups = $db->fetchAll("
    SELECT 
        g.id, 
        g.name,
        COUNT(sgm.student_id) AS student_count
    FROM student_groups g
    LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
    GROUP BY g.id
    ORDER BY g.name
");

// ============================================
// Вспомогательные функции
// ============================================
function getTeacherFullName($teacher) {
    if (isset($teacher['teacher_last_name'])) {
        $last = $teacher['teacher_last_name'] ?? '';
        $first = $teacher['teacher_first_name'] ?? '';
        $patronymic = $teacher['teacher_patronymic'] ?? '';
    } else {
        $last = $teacher['last_name'] ?? '';
        $first = $teacher['first_name'] ?? '';
        $patronymic = $teacher['patronymic'] ?? '';
    }
    
    $name = trim($last . ' ' . $first);
    if (!empty($patronymic)) {
        $name .= ' ' . $patronymic;
    }
    return $name ?: 'Неизвестный учитель';
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Расписание — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root { --primary-color: #0d6efd; --sidebar-width: 250px; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f8f9fa; }
        
        .navbar-brand { font-weight: 700; font-size: 1.2rem; }
        .navbar-brand i { color: #0d6efd; }
        
        .sidebar {
            position: fixed; top: 56px; left: 0; bottom: 0;
            width: var(--sidebar-width); background: #fff;
            border-right: 1px solid #dee2e6; padding: 20px 0;
            overflow-y: auto; transition: transform 0.3s ease; z-index: 1000;
        }
        .sidebar .nav-link {
            color: #495057; padding: 10px 20px; border-radius: 0;
            transition: all 0.2s; display: flex; align-items: center; gap: 10px;
        }
        .sidebar .nav-link:hover { background-color: #e9ecef; color: var(--primary-color); }
        .sidebar .nav-link.active { background-color: var(--primary-color); color: #fff; }
        .sidebar .nav-link i { font-size: 1.2rem; width: 24px; text-align: center; }
        
        .main-content {
            margin-left: var(--sidebar-width); padding: 20px;
            margin-top: 56px; min-height: calc(100vh - 56px);
        }
        
        .schedule-grid {
            background: #fff;
            border-radius: 12px;
            overflow: auto;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .schedule-grid table {
            min-width: 600px;
        }
        .schedule-grid th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.85rem;
            border-bottom: 2px solid #dee2e6;
            position: sticky;
            top: 0;
            z-index: 10;
        }
        .schedule-grid td {
            vertical-align: middle;
            min-width: 120px;
            padding: 4px;
        }
        .schedule-grid .cell-content {
            min-height: 60px;
            padding: 4px;
            cursor: pointer;
            border-radius: 4px;
            transition: all 0.2s;
            position: relative;
            user-select: none;
        }
        .schedule-grid .cell-content:hover {
            background: #f0f7ff;
        }
        .schedule-grid .cell-content.dragging {
            opacity: 0.5;
            transform: scale(0.95);
        }
        .schedule-grid .cell-content.drag-over {
            background: #cfe2ff !important;
            border: 2px dashed #0d6efd;
        }
        .schedule-grid .cell-content .teacher {
            font-weight: 500;
            font-size: 0.85rem;
        }
        .schedule-grid .cell-content .subject {
            font-weight: 600;
            font-size: 0.9rem;
        }
        .schedule-grid .cell-content .room {
            font-size: 0.8rem;
            color: #6c757d;
        }
        .schedule-grid .cell-content .empty {
            color: #dee2e6;
            font-size: 0.8rem;
        }
        .schedule-grid .cell-content .group-badge {
            position: absolute;
            top: 2px;
            right: 2px;
            font-size: 0.7rem;
            padding: 1px 4px;
            border-radius: 8px;
            background: #e3f2fd;
            color: #0d6efd;
            cursor: default;
            z-index: 5;
        }
        .schedule-grid .cell-content .group-badge.has-group {
            background: #d1e7dd;
            color: #0f5132;
            cursor: default;
        }
        .schedule-grid .cell-content .drag-handle {
            position: absolute;
            bottom: 2px;
            right: 2px;
            font-size: 0.7rem;
            color: #adb5bd;
            cursor: grab;
            opacity: 0;
            transition: opacity 0.2s;
        }
        .schedule-grid .cell-content:hover .drag-handle {
            opacity: 1;
        }
        .schedule-grid .cell-content .drag-handle:active {
            cursor: grabbing;
        }
        .schedule-grid .row-header {
            font-weight: 600;
            font-size: 0.85rem;
            white-space: nowrap;
        }
        .schedule-grid .row-header .day {
            color: #0d6efd;
        }
        .schedule-grid .row-header .time {
            font-weight: normal;
            color: #6c757d;
            font-size: 0.75rem;
        }
        
        .schedule-grid .lunch-row td {
            background-color: #fff8e1 !important;
        }
        .schedule-grid .lunch-row .cell-content {
            background-color: #fff8e1 !important;
        }
        .schedule-grid .lunch-row .cell-content:hover {
            background-color: #fff3cd !important;
        }
        
        .filter-section {
            background: #fff;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        
        .subgroup-header {
            writing-mode: vertical-lr;
            text-orientation: mixed;
            transform: rotate(180deg);
            padding: 8px 4px !important;
            font-weight: 600;
            font-size: 0.85rem;
            min-width: 30px;
            max-width: 40px;
            white-space: nowrap;
        }
        
        .quick-actions {
            background: #fff;
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }
        .quick-actions .label {
            font-size: 0.8rem;
            color: #6c757d;
            font-weight: 500;
        }
        .quick-actions .btn {
            font-size: 0.8rem;
            padding: 4px 10px;
        }
        
        /* Group Tool Panel */
        .group-tool-panel {
            background: #fff;
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 16px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            border: 2px solid #e9ecef;
            transition: all 0.3s;
        }
        .group-tool-panel.active {
            border-color: #0d6efd;
            background: #f8fbff;
        }
        .group-tool-panel .panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .group-tool-panel .panel-header .title {
            font-weight: 600;
            font-size: 0.95rem;
        }
        .group-tool-panel .panel-header .title i {
            color: #0d6efd;
        }
        .group-tool-panel .selected-group {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 4px 12px;
            background: #e3f2fd;
            border-radius: 20px;
            font-size: 0.85rem;
        }
        .group-tool-panel .selected-group .group-name {
            font-weight: 500;
        }
        .group-tool-panel .selected-group .remove-group {
            cursor: pointer;
            color: #dc3545;
            padding: 0 4px;
        }
        .group-tool-panel .selected-group .remove-group:hover {
            color: #b02a37;
        }
        .group-tool-panel .group-list {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 8px;
        }
        .group-tool-panel .group-list .group-item {
            padding: 4px 12px;
            border-radius: 16px;
            font-size: 0.8rem;
            cursor: pointer;
            border: 2px solid #e9ecef;
            background: #fff;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .group-tool-panel .group-list .group-item:hover {
            border-color: #0d6efd;
            background: #f0f7ff;
        }
        .group-tool-panel .group-list .group-item.active {
            border-color: #0d6efd;
            background: #0d6efd;
            color: #fff;
        }
        .group-tool-panel .group-list .group-item .badge {
            font-size: 0.6rem;
            padding: 1px 6px;
        }
        
        .group-tool-panel .no-groups {
            color: #6c757d;
            font-size: 0.85rem;
            padding: 8px 0;
        }
        
        /* Modal group management */
        .group-manager-modal .student-list {
            max-height: 300px;
            overflow-y: auto;
        }
        .group-manager-modal .student-list .form-check {
            padding: 4px 8px;
            border-radius: 4px;
            transition: background 0.2s;
        }
        .group-manager-modal .student-list .form-check:hover {
            background: #f8f9fa;
        }
        .group-manager-modal .student-list .form-check-input:checked + .form-check-label {
            font-weight: 600;
            color: #0d6efd;
        }
        .group-manager-modal .group-students-list {
            max-height: 150px;
            overflow-y: auto;
        }
        .group-manager-modal .group-students-list .list-group-item {
            padding: 4px 12px;
            font-size: 0.9rem;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
            .schedule-grid {
                font-size: 0.8rem;
            }
            .schedule-grid .cell-content {
                min-height: 50px;
                padding: 2px;
            }
            .schedule-grid .cell-content .teacher,
            .schedule-grid .cell-content .subject {
                font-size: 0.75rem;
            }
            .subgroup-header {
                font-size: 0.7rem;
                padding: 4px 2px !important;
                min-width: 20px;
                max-width: 30px;
            }
            .quick-actions {
                flex-direction: column;
                align-items: stretch;
            }
            .quick-actions .d-flex {
                flex-wrap: wrap;
                gap: 4px;
            }
            .group-tool-panel .panel-header {
                flex-direction: column;
                align-items: stretch;
            }
            .group-tool-panel .group-list {
                justify-content: center;
            }
        }
        
        .sidebar-overlay {
            display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.4); z-index: 999;
        }
        .sidebar-overlay.show { display: block; }
        
        .fade-in {
            animation: fadeIn 0.3s ease;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .no-results {
            padding: 60px 20px;
        }
        
        .modal-cell-edit .form-label {
            font-size: 0.9rem;
            font-weight: 500;
        }
        
        .schedule-name {
            background: #fff;
            border-radius: 12px;
            padding: 12px 20px;
            margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .schedule-name .name {
            font-weight: 600;
            font-size: 1.1rem;
        }
        .schedule-name .info {
            font-size: 0.85rem;
            color: #6c757d;
        }
        
        .toast-container {
            position: fixed;
            top: 70px;
            right: 20px;
            z-index: 9999;
            max-width: 350px;
        }
        .toast-container .toast {
            box-shadow: 0 4px 16px rgba(0,0,0,0.12);
            border: none;
            border-radius: 12px;
        }
        .toast-container .toast .toast-header {
            border-bottom: none;
            padding: 10px 14px;
        }
        .toast-container .toast .toast-body {
            padding: 10px 14px;
            padding-top: 0;
            font-size: 0.95rem;
        }
        
        .drag-ghost {
            opacity: 0.8;
            transform: scale(0.95);
            box-shadow: 0 8px 24px rgba(0,0,0,0.15);
            border: 2px solid #0d6efd;
            border-radius: 8px;
            padding: 8px;
            background: #fff;
            position: fixed;
            pointer-events: none;
            z-index: 9999;
            font-size: 0.85rem;
            max-width: 200px;
        }
        .drag-ghost .subject {
            font-weight: 600;
        }
        .drag-ghost .teacher {
            font-size: 0.8rem;
            color: #6c757d;
        }
        
        .quick-add-form {
            display: inline-flex;
            gap: 4px;
            align-items: center;
        }
        .quick-add-form input {
            width: 120px;
            font-size: 0.8rem;
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #dee2e6;
        }
        .quick-add-form input:focus {
            border-color: #0d6efd;
            outline: none;
            box-shadow: 0 0 0 2px rgba(13, 110, 253, 0.15);
        }
        .quick-add-form .btn {
            font-size: 0.75rem;
            padding: 4px 10px;
        }
        
        @media (max-width: 576px) {
            .quick-add-form input {
                width: 80px;
            }
            .quick-add-form .btn {
                font-size: 0.7rem;
                padding: 3px 6px;
            }
        }
        
        .cell-updating {
            opacity: 0.5;
            pointer-events: none;
            transition: opacity 0.2s;
        }
    </style>
</head>
<body>
    <!-- Navbar -->
    <nav class="navbar navbar-light bg-white shadow-sm fixed-top">
        <div class="container-fluid">
            <div class="d-flex align-items-center gap-2">
                <button class="navbar-toggler d-md-none" type="button" id="menuToggle">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <a class="navbar-brand" href="dashboard.html">
                    <i class="bi bi-calendar3"></i> Расписание 27
                </a>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small d-none d-sm-inline">Расписание</span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm" title="Выйти">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>
    </nav>

    <!-- Toast Container -->
    <div class="toast-container" id="toastContainer"></div>

    <!-- Overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- Sidebar -->
    <div class="sidebar" id="sidebar">
        <nav class="nav flex-column">
            <a href="dashboard.html" class="nav-link"><i class="bi bi-house"></i> Главная</a>
            <a href="teachers.php" class="nav-link"><i class="bi bi-person-badge"></i> Учителя</a>
            <a href="students.php" class="nav-link"><i class="bi bi-person-rolodex"></i> Ученики</a>
            <a href="classes.php" class="nav-link"><i class="bi bi-building"></i> Классы</a>
            <a href="subgroups.php" class="nav-link"><i class="bi bi-layers"></i> Подгруппы</a>
            <a href="schedule.php" class="nav-link active"><i class="bi bi-table"></i> Расписание</a>
            <a href="rooms.php" class="nav-link"><i class="bi bi-door-closed"></i> Кабинеты</a>
            <a href="subjects.php" class="nav-link"><i class="bi bi-book"></i> Предметы</a>
            <a href="lesson_templates.php" class="nav-link"><i class="bi bi-clock"></i> Шаблоны уроков</a>
            <hr class="mx-3">
            <a href="reports.php" class="nav-link"><i class="bi bi-file-earmark-text"></i> Отчёты</a>
        </nav>
    </div>

    <!-- Main Content -->
    <div class="main-content fade-in" id="mainContent">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h4 class="mb-0"><i class="bi bi-table text-primary"></i> Расписание</h4>
                    <small class="text-muted">Перетаскивайте ячейки для копирования информации</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createScheduleModal">
                        <i class="bi bi-plus-circle"></i> Создать расписание
                    </button>
                </div>
            </div>

            <!-- Quick Actions -->
            <div class="quick-actions">
                <span class="label"><i class="bi bi-plus-circle"></i> Быстрое добавление:</span>
                
                <form class="quick-add-form" onsubmit="return quickAdd(this, 'quick_add_subject')">
                    <input type="text" name="name" placeholder="Предмет" class="form-control form-control-sm" style="width: 100px;" required>
                    <button type="submit" class="btn btn-outline-primary btn-sm" title="Добавить предмет">
                        <i class="bi bi-book"></i>
                    </button>
                </form>
                
                <form class="quick-add-form" onsubmit="return quickAdd(this, 'quick_add_room')">
                    <input type="text" name="name" placeholder="Кабинет" class="form-control form-control-sm" style="width: 80px;" required>
                    <button type="submit" class="btn btn-outline-success btn-sm" title="Добавить кабинет">
                        <i class="bi bi-door-closed"></i>
                    </button>
                </form>
                
                <form class="quick-add-form" onsubmit="return quickAddTeacher(this)">
                    <input type="text" name="last_name" placeholder="Фамилия" class="form-control form-control-sm" style="width: 80px;" required>
                    <input type="text" name="first_name" placeholder="Имя" class="form-control form-control-sm" style="width: 70px;" required>
                    <input type="text" name="patronymic" placeholder="Отчество" class="form-control form-control-sm" style="width: 70px;">
                    <button type="submit" class="btn btn-outline-warning btn-sm" title="Добавить учителя">
                        <i class="bi bi-person-badge"></i>
                    </button>
                </form>
            </div>

            <!-- Group Tool Panel -->
            <div class="group-tool-panel" id="groupToolPanel">
                <div class="panel-header">
                    <div class="title">
                        <i class="bi bi-people"></i> Инструмент групп
                        <span class="text-muted small fw-normal ms-2">Выберите группу и перетащите на ячейку</span>
                    </div>
                    <div class="d-flex gap-2">
                        <div id="selectedGroupDisplay" style="display: none;">
                            <div class="selected-group">
                                <span>Группа: <span class="group-name" id="selectedGroupName">-</span></span>
                                <span class="remove-group" id="clearSelectedGroup" title="Очистить выбор">
                                    <i class="bi bi-x-circle"></i>
                                </span>
                            </div>
                        </div>
                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#groupManagerModal">
                            <i class="bi bi-plus-circle"></i> Управление группами
                        </button>
                    </div>
                </div>
                <div class="group-list" id="groupList">
                    <?php if (empty($all_groups)): ?>
                        <div class="no-groups">Нет созданных групп. Создайте группу в окне управления.</div>
                    <?php else: ?>
                        <?php foreach ($all_groups as $group): ?>
                            <div class="group-item" onclick="selectGroupTool(<?= $group['id'] ?>, '<?= addslashes($group['name']) ?>')">
                                <?= htmlspecialchars($group['name']) ?>
                                <span class="badge bg-secondary"><?= $group['student_count'] ?? 0 ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Filter -->
            <div class="filter-section">
                <form method="GET" class="row g-2 align-items-end" id="filterForm">
                    <div class="col-12 col-md-3">
                        <label class="form-label small text-muted">Класс</label>
                        <select class="form-select" name="class_id" id="filterClass">
                            <option value="0">Выберите класс</option>
                            <?php foreach ($classes as $class): ?>
                                <option value="<?= $class['id'] ?>" <?= $view_class_id == $class['id'] ? 'selected' : '' ?>>
                                    <?= $class['class_number'] ?> класс
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small text-muted">Шаблон</label>
                        <select class="form-select" name="template" id="filterTemplate">
                            <option value="">Выберите шаблон</option>
                            <?php foreach ($templates as $template): ?>
                                <option value="<?= htmlspecialchars($template['name']) ?>" <?= $view_template == $template['name'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($template['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small text-muted">Название</label>
                        <input type="text" class="form-control" name="schedule_name" 
                               value="<?= htmlspecialchars($view_schedule_name) ?>" 
                               placeholder="Название расписания">
                    </div>
                    <div class="col-12 col-md-3">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-search"></i> Показать
                        </button>
                    </div>
                </form>
            </div>

            <!-- Schedule Grid -->
            <?php if ($view_class_id > 0 && !empty($view_template) && !empty($class_subgroups) && !empty($template_lessons)): ?>
                
                <!-- Schedule Info -->
                <div class="schedule-name">
                    <div>
                        <span class="name"><i class="bi bi-calendar3"></i> <?= htmlspecialchars($view_schedule_name ?: 'Расписание') ?></span>
                        <span class="info ms-3">
                            <i class="bi bi-building"></i> <?= $view_class_id ?> класс
                        </span>
                        <span class="info ms-2">
                            <i class="bi bi-clock"></i> <?= htmlspecialchars($view_template) ?>
                        </span>
                        <span class="info ms-2 text-muted">
                            <i class="bi bi-arrows-move"></i> Перетащите для копирования
                        </span>
                    </div>
                    <div>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Удалить это расписание?')">
                            <input type="hidden" name="action" value="delete_schedule">
                            <input type="hidden" name="class_id" value="<?= $view_class_id ?>">
                            <input type="hidden" name="template_name" value="<?= htmlspecialchars($view_template) ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <i class="bi bi-trash"></i> Удалить расписание
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Grid -->
                <div class="schedule-grid">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0" id="scheduleTable">
                            <thead>
                                <tr>
                                    <th style="min-width: 120px; position: sticky; left: 0; z-index: 11; background: #f8f9fa;">
                                        Урок
                                    </th>
                                    <?php foreach ($class_subgroups as $subgroup): ?>
                                        <th class="text-center" style="min-width: 80px;">
                                            <div class="subgroup-header"><?= htmlspecialchars($subgroup['name']) ?></div>
                                        </th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $current_day = 0;
                                foreach ($template_lessons as $lesson):
                                    $isLunch = strpos($lesson['lesson_number'], 'Обед') !== false || strpos($lesson['description'] ?? '', 'Обед') !== false;
                                    $rowClass = $isLunch ? 'lunch-row' : '';
                                    $dayChanged = $current_day != $lesson['day_of_week'];
                                    $current_day = $lesson['day_of_week'];
                                ?>
                                    <tr class="<?= $rowClass ?>" data-lesson-id="<?= $lesson['id'] ?>">
                                        <td style="position: sticky; left: 0; background: #fff; z-index: 5;" class="row-header">
                                            <?php if ($dayChanged): ?>
                                                <span class="day"><?= $day_names[$lesson['day_of_week']] ?></span>
                                            <?php endif; ?>
                                            <br>
                                            <span class="time">
                                                <?= htmlspecialchars($lesson['lesson_number']) ?>
                                                (<?= substr($lesson['start_time'], 0, 5) ?>-<?= substr($lesson['end_time'], 0, 5) ?>)
                                            </span>
                                            <?php if ($lesson['description']): ?>
                                                <br><span class="badge bg-info text-dark" style="font-size: 0.6rem;"><?= htmlspecialchars($lesson['description']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <?php foreach ($class_subgroups as $subgroup): ?>
                                            <?php 
                                            $key = $lesson['id'] . '_' . $subgroup['id'];
                                            $cell = $schedule_data[$key] ?? null;
                                            $hasData = $cell && ($cell['teacher_id'] || $cell['subject_id'] || $cell['room_id'] || $cell['student_group_id']);
                                            ?>
                                            <td class="text-center align-middle" data-subgroup-id="<?= $subgroup['id'] ?>">
                                                <div class="cell-content" 
                                                     data-schedule-id="<?= $cell ? $cell['id'] : '' ?>"
                                                     data-lesson-id="<?= $lesson['id'] ?>"
                                                     data-subgroup-id="<?= $subgroup['id'] ?>"
                                                     data-teacher-id="<?= $cell && $cell['teacher_id'] ? $cell['teacher_id'] : '' ?>"
                                                     data-subject-id="<?= $cell && $cell['subject_id'] ? $cell['subject_id'] : '' ?>"
                                                     data-room-id="<?= $cell && $cell['room_id'] ? $cell['room_id'] : '' ?>"
                                                     data-group-id="<?= $cell && $cell['student_group_id'] ? $cell['student_group_id'] : '' ?>"
                                                     data-group-name="<?= htmlspecialchars($cell && $cell['group_name'] ? $cell['group_name'] : '') ?>"
                                                     data-additional="<?= htmlspecialchars($cell && $cell['additional_info'] ? $cell['additional_info'] : '') ?>"
                                                     draggable="true"
                                                     onclick="openEditModal(this)">
                                                    <?php if ($hasData): ?>
                                                        <div class="subject"><?= htmlspecialchars($cell['subject_name'] ?? '') ?></div>
                                                        <?php if ($cell['teacher_id']): ?>
                                                            <div class="teacher"><?= getTeacherFullName($cell) ?></div>
                                                        <?php endif; ?>
                                                        <?php if ($cell['room_name']): ?>
                                                            <div class="room"><i class="bi bi-door-closed"></i> <?= htmlspecialchars($cell['room_name']) ?></div>
                                                        <?php endif; ?>
                                                        <?php if ($cell['additional_info']): ?>
                                                            <div class="small text-muted"><i class="bi bi-info-circle"></i> <?= htmlspecialchars($cell['additional_info']) ?></div>
                                                        <?php endif; ?>
                                                        <?php if ($cell['student_group_id'] && $cell['group_name']): ?>
                                                            <div class="group-badge has-group" title="Группа: <?= htmlspecialchars($cell['group_name']) ?>">
                                                                <i class="bi bi-people"></i> <?= htmlspecialchars($cell['group_name']) ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="group-badge" title="Группа не назначена">
                                                                <i class="bi bi-people"></i>
                                                            </div>
                                                        <?php endif; ?>
                                                        <div class="drag-handle" title="Перетащите для копирования">
                                                            <i class="bi bi-arrows-move"></i>
                                                        </div>
                                                    <?php else: ?>
                                                        <span class="empty"><i class="bi bi-plus-circle"></i> Назначить</span>
                                                        <div class="group-badge" title="Группа не назначена">
                                                            <i class="bi bi-people"></i>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                
            <?php elseif ($view_class_id > 0 && !empty($view_template) && empty($class_subgroups)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-layers" style="font-size: 3rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Нет подгрупп для этого класса</h5>
                    <p class="text-muted small">Сначала создайте подгруппы для класса</p>
                    <a href="subgroups.php" class="btn btn-primary btn-sm">
                        <i class="bi bi-plus-circle"></i> Создать подгруппы
                    </a>
                </div>
            <?php elseif ($view_class_id > 0 && !empty($view_template) && empty($template_lessons)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-clock" style="font-size: 3rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Нет уроков в шаблоне</h5>
                    <p class="text-muted small">Добавьте уроки в шаблон</p>
                    <a href="lesson_templates.php?template=<?= urlencode($view_template) ?>" class="btn btn-primary btn-sm">
                        <i class="bi bi-plus-circle"></i> Добавить уроки
                    </a>
                </div>
            <?php else: ?>
                <div class="text-center no-results">
                    <i class="bi bi-table" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Выберите параметры для просмотра</h5>
                    <p class="text-muted small">Выберите класс и шаблон уроков, чтобы увидеть расписание</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Создать расписание -->
    <!-- ============================================ -->
    <div class="modal fade" id="createScheduleModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Создать расписание</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="create_schedule">
                        
                        <div class="mb-3">
                            <label for="scheduleName" class="form-label">Название расписания <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="scheduleName" name="name" 
                                   placeholder="Например: Расписание 8 класса" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="scheduleClass" class="form-label">Класс <span class="text-danger">*</span></label>
                            <select class="form-select" id="scheduleClass" name="class_id" required>
                                <option value="">Выберите класс</option>
                                <?php foreach ($classes as $class): ?>
                                    <option value="<?= $class['id'] ?>">
                                        <?= $class['class_number'] ?> класс
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label for="scheduleTemplate" class="form-label">Шаблон уроков <span class="text-danger">*</span></label>
                            <select class="form-select" id="scheduleTemplate" name="template_name" required>
                                <option value="">Выберите шаблон</option>
                                <?php foreach ($templates as $template): ?>
                                    <option value="<?= htmlspecialchars($template['name']) ?>">
                                        <?= htmlspecialchars($template['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Подгруппы <span class="text-danger">*</span></label>
                            <div id="subgroupsContainer">
                                <p class="text-muted small">Сначала выберите класс</p>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-primary">Создать</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Редактировать ячейку -->
    <!-- ============================================ -->
    <div class="modal fade modal-cell-edit" id="editCellModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form id="editCellForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать ячейку</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="update_cell">
                        <input type="hidden" name="schedule_id" id="editScheduleId">
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="editTeacher" class="form-label">Учитель</label>
                                <select class="form-select" id="editTeacher" name="teacher_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($all_teachers as $teacher): ?>
                                        <option value="<?= $teacher['id'] ?>">
                                            <?= htmlspecialchars(getTeacherFullName($teacher)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text text-muted small" id="teacherAutoInfo" style="display: none;">
                                    <i class="bi bi-info-circle"></i> 
                                    <span id="autoRoomInfo"></span>
                                    <span id="autoSubjectInfo"></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label for="editSubject" class="form-label">Предмет</label>
                                <select class="form-select" id="editSubject" name="subject_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($all_subjects as $subject): ?>
                                        <option value="<?= $subject['id'] ?>">
                                            <?= htmlspecialchars($subject['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="editRoom" class="form-label">Кабинет</label>
                                <select class="form-select" id="editRoom" name="room_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($all_rooms as $room): ?>
                                        <option value="<?= $room['id'] ?>">
                                            <?= htmlspecialchars($room['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="editAdditional" class="form-label">Дополнительная информация</label>
                                <input type="text" class="form-control" id="editAdditional" name="additional_info" 
                                       placeholder="Например: Сдвоенный урок">
                            </div>
                        </div>
                        
                        <div class="mt-3 text-muted small">
                            <i class="bi bi-info-circle"></i> 
                            <span id="cellInfo">Урок: -</span>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-danger" id="clearCellBtn">
                            <i class="bi bi-eraser"></i> Очистить
                        </button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-warning">Сохранить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Управление группами -->
    <!-- ============================================ -->
    <div class="modal fade group-manager-modal" id="groupManagerModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-people text-primary"></i> Управление группами</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="gmCurrentGroupId" value="">
                    
                    <!-- Существующие группы -->
                    <div class="mb-3">
                        <label class="form-label">Существующие группы</label>
                        <div id="gmGroupsList">
                            <?php if (empty($all_groups)): ?>
                                <p class="text-muted small">Нет созданных групп</p>
                            <?php else: ?>
                                <div class="list-group">
                                    <?php foreach ($all_groups as $group): ?>
                                        <button class="list-group-item list-group-item-action" onclick="selectGroupManager(<?= $group['id'] ?>)">
                                            <?= htmlspecialchars($group['name']) ?>
                                            <span class="badge bg-secondary float-end"><?= $group['student_count'] ?? 0 ?> уч.</span>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <hr>
                    
                    <!-- Создание новой группы -->
                    <div class="mb-3">
                        <label class="form-label fw-bold">Создать новую группу</label>
                        <div class="row g-2">
                            <div class="col-md-4">
                                <input type="text" class="form-control" id="gmNewGroupName" placeholder="Название группы">
                            </div>
                            <div class="col-md-4">
                                <select class="form-select" id="gmFilterClass">
                                    <option value="0">Все классы</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= $class['class_number'] ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <button class="btn btn-success w-100" id="gmCreateGroupBtn">
                                    <i class="bi bi-plus-circle"></i> Создать группу
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Список учеников -->
                    <div class="mb-3">
                        <label class="form-label">Выберите учеников для группы</label>
                        <div class="student-list" id="gmStudentList">
                            <p class="text-muted small">Выберите класс для загрузки учеников</p>
                        </div>
                        <small class="text-muted">Выберите учеников для добавления в группу</small>
                    </div>
                    
                    <!-- Ученики в группе -->
                    <div class="mb-3">
                        <label class="form-label">Ученики в группе</label>
                        <div class="group-students-list" id="gmGroupStudentsList">
                            <p class="text-muted small">Нет учеников</p>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                    <button type="button" class="btn btn-danger" id="gmDeleteGroupBtn">
                        <i class="bi bi-trash"></i> Удалить группу
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            'use strict';

            // ============ Toast System ============
            window.showToast = function(message, type) {
                const container = document.getElementById('toastContainer');
                const toastId = 'toast_' + Date.now();
                
                const colors = {
                    success: 'bg-success text-white',
                    danger: 'bg-danger text-white',
                    warning: 'bg-warning text-dark',
                    info: 'bg-info text-dark'
                };
                
                const icons = {
                    success: 'bi-check-circle',
                    danger: 'bi-exclamation-triangle',
                    warning: 'bi-exclamation-circle',
                    info: 'bi-info-circle'
                };
                
                const toastHtml = `
                    <div id="${toastId}" class="toast ${colors[type] || 'bg-info'}" role="alert" aria-live="polite" aria-atomic="true" data-bs-delay="5000">
                        <div class="toast-header ${colors[type] || 'bg-info'}">
                            <i class="bi ${icons[type] || 'bi-info-circle'} me-2"></i>
                            <strong class="me-auto">${type === 'success' ? 'Успех' : type === 'danger' ? 'Ошибка' : 'Информация'}</strong>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="toast"></button>
                        </div>
                        <div class="toast-body">
                            ${message}
                        </div>
                    </div>
                `;
                
                container.insertAdjacentHTML('beforeend', toastHtml);
                
                const toastElement = document.getElementById(toastId);
                const toast = new bootstrap.Toast(toastElement, {
                    animation: true,
                    autohide: true,
                    delay: 5000
                });
                toast.show();
                
                toastElement.addEventListener('hidden.bs.toast', function() {
                    this.remove();
                });
            };

            // ============ AJAX Request ============
            function ajaxRequest(data, callback) {
                data.append('ajax', '1');
                
                fetch(window.location.href, {
                    method: 'POST',
                    body: data
                })
                .then(function(response) { return response.json(); })
                .then(function(result) {
                    if (result.success) {
                        if (result.message) {
                            showToast(result.message, 'success');
                        }
                    } else {
                        showToast(result.message || 'Произошла ошибка', 'danger');
                    }
                    if (callback) callback(result);
                })
                .catch(function(error) {
                    showToast('Ошибка соединения: ' + error.message, 'danger');
                    console.error(error);
                });
            }

            // ============ Quick Add ============
            window.quickAdd = function(form, action) {
                const formData = new FormData(form);
                formData.append('action', action);
                
                const input = form.querySelector('input[name="name"]');
                if (!input.value.trim()) {
                    showToast('Введите название', 'warning');
                    return false;
                }
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const selectId = action === 'quick_add_subject' ? 'editSubject' : 'editRoom';
                        const select = document.getElementById(selectId);
                        if (select) {
                            const option = document.createElement('option');
                            option.value = result.data.id;
                            option.textContent = result.data.name;
                            select.appendChild(option);
                            select.value = result.data.id;
                        }
                        input.value = '';
                    }
                });
                
                return false;
            };

            window.quickAddTeacher = function(form) {
                const lastName = form.querySelector('input[name="last_name"]');
                const firstName = form.querySelector('input[name="first_name"]');
                if (!lastName.value.trim() || !firstName.value.trim()) {
                    showToast('Фамилия и имя обязательны', 'warning');
                    return false;
                }
                
                const formData = new FormData(form);
                formData.append('action', 'quick_add_teacher');
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const select = document.getElementById('editTeacher');
                        if (select) {
                            const fullName = result.data.last_name + ' ' + result.data.first_name + 
                                            (result.data.patronymic ? ' ' + result.data.patronymic : '');
                            const option = document.createElement('option');
                            option.value = result.data.id;
                            option.textContent = fullName;
                            select.appendChild(option);
                            select.value = result.data.id;
                        }
                        lastName.value = '';
                        firstName.value = '';
                        form.querySelector('input[name="patronymic"]').value = '';
                    }
                });
                
                return false;
            };

            // ============ Navigation ============
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const menuToggle = document.getElementById('menuToggle');

            function toggleMenu() {
                sidebar.classList.toggle('show');
                overlay.classList.toggle('show');
            }

            function closeMenu() {
                sidebar.classList.remove('show');
                overlay.classList.remove('show');
            }

            if (menuToggle) {
                menuToggle.addEventListener('click', toggleMenu);
            }
            if (overlay) {
                overlay.addEventListener('click', closeMenu);
            }

            document.querySelectorAll('.sidebar .nav-link').forEach(function(link) {
                link.addEventListener('click', function() {
                    if (window.innerWidth < 768) {
                        closeMenu();
                    }
                });
            });

            window.addEventListener('resize', function() {
                if (window.innerWidth >= 768) {
                    closeMenu();
                }
            });

            // ============ Load subgroups for create modal ============
            const classSelect = document.getElementById('scheduleClass');
            const subgroupsContainer = document.getElementById('subgroupsContainer');

            if (classSelect) {
                classSelect.addEventListener('change', function() {
                    const classId = this.value;
                    if (classId) {
                        fetch('api/get_subgroups.php?class_id=' + classId)
                            .then(function(response) { return response.json(); })
                            .then(function(data) {
                                if (data.error) {
                                    subgroupsContainer.innerHTML = '<p class="text-danger small">' + data.error + '</p>';
                                    return;
                                }
                                if (data.length === 0) {
                                    subgroupsContainer.innerHTML = '<p class="text-warning small">Нет подгрупп для этого класса</p>';
                                    return;
                                }
                                let html = '';
                                data.forEach(function(subgroup) {
                                    html += '<div class="form-check">';
                                    html += '<input class="form-check-input" type="checkbox" name="subgroups[]" value="' + subgroup.id + '" id="subgroup_' + subgroup.id + '">';
                                    html += '<label class="form-check-label" for="subgroup_' + subgroup.id + '">' + subgroup.name + '</label>';
                                    html += '</div>';
                                });
                                subgroupsContainer.innerHTML = html;
                            })
                            .catch(function() {
                                subgroupsContainer.innerHTML = '<p class="text-danger small">Ошибка загрузки подгрупп</p>';
                            });
                    } else {
                        subgroupsContainer.innerHTML = '<p class="text-muted small">Сначала выберите класс</p>';
                    }
                });
            }

            // ============ Group Tool Panel ============
            let selectedGroupId = null;
            let selectedGroupName = null;

            window.selectGroupTool = function(groupId, groupName) {
                selectedGroupId = groupId;
                selectedGroupName = groupName;
                
                document.getElementById('selectedGroupDisplay').style.display = 'block';
                document.getElementById('selectedGroupName').textContent = groupName;
                document.getElementById('groupToolPanel').classList.add('active');
                
                document.querySelectorAll('.group-item').forEach(function(el) {
                    el.classList.remove('active');
                });
                document.querySelectorAll('.group-item').forEach(function(el) {
                    if (el.getAttribute('onclick').includes('selectGroupTool(' + groupId)) {
                        el.classList.add('active');
                    }
                });
                
                showToast('Выбрана группа: ' + groupName, 'info');
            };

            document.getElementById('clearSelectedGroup').addEventListener('click', function() {
                selectedGroupId = null;
                selectedGroupName = null;
                document.getElementById('selectedGroupDisplay').style.display = 'none';
                document.getElementById('groupToolPanel').classList.remove('active');
                document.querySelectorAll('.group-item').forEach(function(el) {
                    el.classList.remove('active');
                });
            });

            // ============ Group Manager Modal ============
            const groupManagerModal = new bootstrap.Modal(document.getElementById('groupManagerModal'));
            let gmSelectedGroupId = null;
            let gmSelectedStudents = [];

            window.selectGroupManager = function(groupId) {
                gmSelectedGroupId = groupId;
                document.getElementById('gmCurrentGroupId').value = groupId;
                
                document.querySelectorAll('#gmGroupsList .list-group-item').forEach(function(el) {
                    el.classList.remove('active');
                });
                document.querySelectorAll('#gmGroupsList .list-group-item').forEach(function(el) {
                    if (el.getAttribute('onclick').includes('selectGroupManager(' + groupId + ')')) {
                        el.classList.add('active');
                    }
                });
                
                loadGroupStudentsForManager(groupId);
            };

            function loadGroupStudentsForManager(groupId) {
                const container = document.getElementById('gmGroupStudentsList');
                const formData = new FormData();
                formData.append('action', 'get_group_students');
                formData.append('group_id', groupId);
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        if (result.data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет учеников в группе</p>';
                            return;
                        }
                        let html = '<ul class="list-group">';
                        result.data.forEach(function(student) {
                            html += '<li class="list-group-item d-flex justify-content-between align-items-center">';
                            html += student.last_name + ' ' + student.first_name;
                            if (student.patronymic) html += ' ' + student.patronymic;
                            html += ' <span class="badge bg-secondary">' + student.class_number + ' кл.</span>';
                            html += '</li>';
                        });
                        html += '</ul>';
                        container.innerHTML = html;
                    }
                });
            }

            // Загрузка учеников для создания группы
            document.getElementById('gmFilterClass').addEventListener('change', function() {
                const classId = this.value;
                const container = document.getElementById('gmStudentList');
                
                if (!classId || classId === '0') {
                    container.innerHTML = '<p class="text-muted small">Выберите класс для загрузки учеников</p>';
                    return;
                }
                
                const formData = new FormData();
                formData.append('action', 'get_students_for_group');
                formData.append('class_id', classId);
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        if (result.data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет учеников в этом классе</p>';
                            return;
                        }
                        let html = '';
                        result.data.forEach(function(student) {
                            const checked = gmSelectedStudents.includes(student.id) ? 'checked' : '';
                            html += '<div class="form-check">';
                            html += '<input class="form-check-input gm-student-checkbox" type="checkbox" value="' + student.id + '" id="gm_student_' + student.id + '" ' + checked + '>';
                            html += '<label class="form-check-label" for="gm_student_' + student.id + '">';
                            html += student.last_name + ' ' + student.first_name;
                            if (student.patronymic) html += ' ' + student.patronymic;
                            html += ' <span class="badge bg-secondary">' + student.class_number + ' кл.</span>';
                            html += '</label>';
                            html += '</div>';
                        });
                        container.innerHTML = html;
                        
                        document.querySelectorAll('.gm-student-checkbox').forEach(function(cb) {
                            cb.addEventListener('change', function() {
                                if (this.checked) {
                                    if (!gmSelectedStudents.includes(parseInt(this.value))) {
                                        gmSelectedStudents.push(parseInt(this.value));
                                    }
                                } else {
                                    gmSelectedStudents = gmSelectedStudents.filter(function(id) {
                                        return id != parseInt(this.value);
                                    }.bind(this));
                                }
                            });
                        });
                    }
                });
            });

            // Создание группы
            document.getElementById('gmCreateGroupBtn').addEventListener('click', function() {
                const name = document.getElementById('gmNewGroupName').value.trim();
                
                if (!name) {
                    showToast('Введите название группы', 'warning');
                    return;
                }
                
                const selected = [];
                document.querySelectorAll('.gm-student-checkbox:checked').forEach(function(cb) {
                    selected.push(cb.value);
                });
                
                if (selected.length === 0) {
                    showToast('Выберите хотя бы одного ученика', 'warning');
                    return;
                }
                
                const formData = new FormData();
                formData.append('action', 'create_group');
                formData.append('group_name', name);
                formData.append('students', JSON.stringify(selected));
                
                ajaxRequest(formData, function(result) {
                    if (result.success) {
                        document.getElementById('gmNewGroupName').value = '';
                        document.querySelectorAll('.gm-student-checkbox:checked').forEach(function(cb) {
                            cb.checked = false;
                        });
                        gmSelectedStudents = [];
                        
                        // Обновляем список групп
                        loadAllGroups();
                        // Обновляем панель инструментов
                        loadGroupsForTool();
                        // Обновляем список в модальном окне
                        refreshGroupList();
                        
                        showToast('Группа "' + name + '" создана', 'success');
                    }
                });
            });

            function refreshGroupList() {
                const formData = new FormData();
                formData.append('action', 'get_all_groups');
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const container = document.getElementById('gmGroupsList');
                        if (result.data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет созданных групп</p>';
                            return;
                        }
                        let html = '<div class="list-group">';
                        result.data.forEach(function(group) {
                            html += '<button class="list-group-item list-group-item-action" onclick="selectGroupManager(' + group.id + ')">';
                            html += group.name;
                            html += ' <span class="badge bg-secondary float-end">' + (group.student_count || 0) + ' уч.</span>';
                            html += '</button>';
                        });
                        html += '</div>';
                        container.innerHTML = html;
                    }
                });
            }

            function loadAllGroups() {
                // Обновляем список в модальном окне
                refreshGroupList();
            }

            function loadGroupsForTool() {
                const formData = new FormData();
                formData.append('action', 'get_all_groups');
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const container = document.getElementById('groupList');
                        if (result.data.length === 0) {
                            container.innerHTML = '<div class="no-groups">Нет созданных групп. Создайте группу в окне управления.</div>';
                            return;
                        }
                        let html = '';
                        result.data.forEach(function(group) {
                            const active = selectedGroupId == group.id ? 'active' : '';
                            html += `
                                <div class="group-item ${active}" onclick="selectGroupTool(${group.id}, '${group.name}')">
                                    ${group.name}
                                    <span class="badge bg-secondary">${group.student_count || 0}</span>
                                </div>
                            `;
                        });
                        container.innerHTML = html;
                    }
                });
            }

            // Удаление группы
            document.getElementById('gmDeleteGroupBtn').addEventListener('click', function() {
                const groupId = document.getElementById('gmCurrentGroupId').value;
                if (!groupId) {
                    showToast('Выберите группу для удаления', 'warning');
                    return;
                }
                
                if (!confirm('Удалить выбранную группу? Это действие нельзя отменить.')) return;
                
                const formData = new FormData();
                formData.append('action', 'delete_group');
                formData.append('group_id', groupId);
                
                ajaxRequest(formData, function(result) {
                    if (result.success) {
                        // Если выбранная группа была удалена, сбрасываем выбор
                        if (selectedGroupId == groupId) {
                            selectedGroupId = null;
                            selectedGroupName = null;
                            document.getElementById('selectedGroupDisplay').style.display = 'none';
                            document.getElementById('groupToolPanel').classList.remove('active');
                        }
                        // Обновляем списки
                        loadGroupsForTool();
                        refreshGroupList();
                        document.getElementById('gmCurrentGroupId').value = '';
                        document.getElementById('gmGroupStudentsList').innerHTML = '<p class="text-muted small">Нет учеников</p>';
                        showToast('Группа удалена', 'success');
                    }
                });
            });

            // ============ Drag and Drop для групп ============
            document.addEventListener('dragover', function(e) {
                const cell = e.target.closest('.cell-content');
                if (!cell) return;
                
                if (selectedGroupId) {
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'copy';
                    cell.classList.add('drag-over');
                }
            });

            document.addEventListener('dragleave', function(e) {
                const cell = e.target.closest('.cell-content');
                if (cell) {
                    cell.classList.remove('drag-over');
                }
            });

            document.addEventListener('drop', function(e) {
                const cell = e.target.closest('.cell-content');
                if (!cell) return;
                cell.classList.remove('drag-over');
                
                if (selectedGroupId) {
                    e.preventDefault();
                    const scheduleId = cell.getAttribute('data-schedule-id');
                    if (!scheduleId) {
                        showToast('Сначала создайте ячейку (нажмите на неё)', 'warning');
                        return;
                    }
                    
                    const formData = new FormData();
                    formData.append('action', 'assign_group_to_cell');
                    formData.append('schedule_id', scheduleId);
                    formData.append('group_id', selectedGroupId);
                    
                    cell.classList.add('cell-updating');
                    
                    ajaxRequest(formData, function(result) {
                        if (result.success && result.data) {
                            updateCellDisplay(cell, result.data);
                            showToast('Группа "' + selectedGroupName + '" назначена на ячейку', 'success');
                        }
                        cell.classList.remove('cell-updating');
                    });
                }
            });

            // ============ Edit Cell Modal ============
            const editModal = document.getElementById('editCellModal');
            let currentCell = null;
            let currentScheduleId = null;
            let lastTeacherId = '';
            let lastSubjectId = '';
            let lastRoomId = '';

            window.openEditModal = function(element) {
                currentCell = element;
                currentScheduleId = element.getAttribute('data-schedule-id');
                
                const lessonId = element.getAttribute('data-lesson-id');
                const subgroupId = element.getAttribute('data-subgroup-id');
                const teacherId = element.getAttribute('data-teacher-id');
                const subjectId = element.getAttribute('data-subject-id');
                const roomId = element.getAttribute('data-room-id');
                const additional = element.getAttribute('data-additional');
                
                if (!currentScheduleId) {
                    const formData = new FormData();
                    formData.append('action', 'create_schedule_cell');
                    formData.append('lesson_id', lessonId);
                    formData.append('subgroup_id', subgroupId);
                    
                    ajaxRequest(formData, function(result) {
                        if (result.success && result.data && result.data.id) {
                            currentScheduleId = result.data.id;
                            element.setAttribute('data-schedule-id', result.data.id);
                            document.getElementById('editScheduleId').value = result.data.id;
                            loadCellData(teacherId, subjectId, roomId, additional);
                            showModal();
                        }
                    });
                } else {
                    document.getElementById('editScheduleId').value = currentScheduleId;
                    loadCellData(teacherId, subjectId, roomId, additional);
                    showModal();
                }
                
                const cellInfo = document.getElementById('cellInfo');
                const rowHeader = element.closest('tr').querySelector('.row-header');
                let lessonInfo = 'Урок';
                if (rowHeader) {
                    const timeSpan = rowHeader.querySelector('.time');
                    const daySpan = rowHeader.querySelector('.day');
                    lessonInfo = (daySpan ? daySpan.textContent.trim() + ' ' : '') + 
                                 (timeSpan ? timeSpan.textContent.trim() : 'Урок');
                }
                cellInfo.textContent = lessonInfo;
            };

            function showModal() {
                const modal = new bootstrap.Modal(editModal);
                modal.show();
            }

            function loadCellData(teacherId, subjectId, roomId, additional) {
                document.getElementById('editTeacher').value = teacherId || '';
                document.getElementById('editSubject').value = subjectId || '';
                document.getElementById('editRoom').value = roomId || '';
                document.getElementById('editAdditional').value = additional || '';
                
                lastTeacherId = teacherId || '';
                lastSubjectId = subjectId || '';
                lastRoomId = roomId || '';
            }

            // ============ Update Cell ============
            document.getElementById('editCellForm').addEventListener('submit', function(e) {
                e.preventDefault();
                
                const formData = new FormData(this);
                const scheduleId = document.getElementById('editScheduleId').value;
                
                if (!scheduleId) {
                    showToast('Ошибка: ID записи не найден', 'danger');
                    return;
                }
                
                const cell = currentCell;
                if (cell) {
                    cell.classList.add('cell-updating');
                }
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        updateCellDisplay(cell || currentCell, result.data);
                        const modal = bootstrap.Modal.getInstance(editModal);
                        if (modal) modal.hide();
                        showToast(result.message || 'Ячейка обновлена', 'success');
                    }
                    if (cell) {
                        cell.classList.remove('cell-updating');
                    }
                });
            });

            function updateCellDisplay(cell, data) {
                if (!cell) return;
                
                cell.setAttribute('data-teacher-id', data.teacher_id || '');
                cell.setAttribute('data-subject-id', data.subject_id || '');
                cell.setAttribute('data-room-id', data.room_id || '');
                cell.setAttribute('data-group-id', data.student_group_id || '');
                cell.setAttribute('data-group-name', data.group_name || '');
                cell.setAttribute('data-additional', data.additional_info || '');
                
                const hasData = data.teacher_id || data.subject_id || data.room_id || data.student_group_id;
                
                if (hasData) {
                    let html = '';
                    if (data.subject_name) {
                        html += '<div class="subject">' + escapeHtml(data.subject_name) + '</div>';
                    }
                    if (data.teacher_id) {
                        const teacherName = data.teacher_last_name + ' ' + data.teacher_first_name + 
                                           (data.teacher_patronymic ? ' ' + data.teacher_patronymic : '');
                        html += '<div class="teacher">' + escapeHtml(teacherName) + '</div>';
                    }
                    if (data.room_name) {
                        html += '<div class="room"><i class="bi bi-door-closed"></i> ' + escapeHtml(data.room_name) + '</div>';
                    }
                    if (data.additional_info) {
                        html += '<div class="small text-muted"><i class="bi bi-info-circle"></i> ' + escapeHtml(data.additional_info) + '</div>';
                    }
                    
                    if (data.student_group_id && data.group_name) {
                        html += '<div class="group-badge has-group" title="Группа: ' + escapeHtml(data.group_name) + '">';
                        html += '<i class="bi bi-people"></i> ' + escapeHtml(data.group_name);
                        html += '</div>';
                    } else {
                        html += '<div class="group-badge" title="Группа не назначена">';
                        html += '<i class="bi bi-people"></i>';
                        html += '</div>';
                    }
                    
                    html += '<div class="drag-handle" title="Перетащите для копирования">';
                    html += '<i class="bi bi-arrows-move"></i>';
                    html += '</div>';
                    
                    cell.innerHTML = html;
                } else {
                    cell.innerHTML = '<span class="empty"><i class="bi bi-plus-circle"></i> Назначить</span>' +
                                    '<div class="group-badge" title="Группа не назначена">' +
                                    '<i class="bi bi-people"></i>' +
                                    '</div>';
                }
            }

            function escapeHtml(text) {
                if (!text) return '';
                const div = document.createElement('div');
                div.textContent = text;
                return div.innerHTML;
            }

            // ============ Clear Cell ============
            document.getElementById('clearCellBtn')?.addEventListener('click', function() {
                if (!confirm('Очистить ячейку?')) return;
                
                const scheduleId = document.getElementById('editScheduleId').value;
                if (!scheduleId) {
                    showToast('Ошибка: ID записи не найден', 'danger');
                    return;
                }
                
                const formData = new FormData();
                formData.append('action', 'clear_cell');
                formData.append('schedule_id', scheduleId);
                
                const cell = currentCell;
                if (cell) cell.classList.add('cell-updating');
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        updateCellDisplay(cell || currentCell, result.data);
                        const modal = bootstrap.Modal.getInstance(editModal);
                        if (modal) modal.hide();
                        showToast(result.message || 'Ячейка очищена', 'success');
                    }
                    if (cell) cell.classList.remove('cell-updating');
                });
            });

            // ============ Teacher auto-fill ============
            const editTeacher = document.getElementById('editTeacher');
            const editSubject = document.getElementById('editSubject');
            const editRoom = document.getElementById('editRoom');
            const teacherAutoInfo = document.getElementById('teacherAutoInfo');
            const autoRoomInfo = document.getElementById('autoRoomInfo');
            const autoSubjectInfo = document.getElementById('autoSubjectInfo');

            if (editTeacher) {
                editTeacher.addEventListener('change', function() {
                    const teacherId = this.value;
                    
                    teacherAutoInfo.style.display = 'none';
                    
                    if (!teacherId) {
                        return;
                    }
                    
                    const currentSubject = editSubject.value;
                    const currentRoom = editRoom.value;
                    
                    fetch('api/get_teacher_data.php?teacher_id=' + teacherId)
                        .then(function(response) { return response.json(); })
                        .then(function(data) {
                            let autoInfo = [];
                            
                            if (data.main_room_id) {
                                if (!currentRoom || currentRoom === lastRoomId) {
                                    editRoom.value = data.main_room_id;
                                    lastRoomId = data.main_room_id;
                                    autoInfo.push('кабинет');
                                }
                            }
                            
                            if (data.subjects && data.subjects.length > 0) {
                                if (!currentSubject || currentSubject === lastSubjectId) {
                                    editSubject.value = data.subjects[0].id;
                                    lastSubjectId = data.subjects[0].id;
                                    autoInfo.push('предмет');
                                }
                                
                                const subjectNames = data.subjects.map(function(s) { return s.name; }).join(', ');
                                autoSubjectInfo.textContent = ' (Предметы: ' + subjectNames + ')';
                            } else {
                                autoSubjectInfo.textContent = ' (Нет назначенных предметов)';
                            }
                            
                            if (autoInfo.length > 0) {
                                const roomName = editRoom.options[editRoom.selectedIndex]?.text || '';
                                autoRoomInfo.textContent = 'Авто: ' + autoInfo.join(', ') + 
                                                          (roomName ? ' → ' + roomName : '');
                                teacherAutoInfo.style.display = 'block';
                            }
                        })
                        .catch(function(error) {
                            console.error('Ошибка загрузки данных учителя:', error);
                        });
                });
            }

            // ============ Drag and Drop для копирования ячеек ============
            let dragSource = null;
            let dragData = null;
            let ghostElement = null;

            document.addEventListener('dragstart', function(e) {
                const cell = e.target.closest('.cell-content');
                if (!cell) return;
                
                const teacherId = cell.getAttribute('data-teacher-id');
                const subjectId = cell.getAttribute('data-subject-id');
                const roomId = cell.getAttribute('data-room-id');
                const groupId = cell.getAttribute('data-group-id');
                
                if (!teacherId && !subjectId && !roomId && !groupId) {
                    e.preventDefault();
                    return;
                }
                
                const scheduleId = cell.getAttribute('data-schedule-id');
                if (!scheduleId) {
                    e.preventDefault();
                    return;
                }
                
                dragData = {
                    type: 'cell',
                    scheduleId: scheduleId,
                    teacherId: teacherId,
                    subjectId: subjectId,
                    roomId: roomId,
                    groupId: groupId,
                    additional: cell.getAttribute('data-additional')
                };
                
                e.dataTransfer.setData('text/plain', JSON.stringify(dragData));
                e.dataTransfer.effectAllowed = 'copy';
                
                const subjectName = cell.querySelector('.subject')?.textContent || 'Пусто';
                const teacherName = cell.querySelector('.teacher')?.textContent || '';
                ghostElement = document.createElement('div');
                ghostElement.className = 'drag-ghost';
                ghostElement.innerHTML = '<div class="subject">' + subjectName + '</div>' +
                                         (teacherName ? '<div class="teacher">' + teacherName + '</div>' : '');
                ghostElement.style.position = 'fixed';
                ghostElement.style.pointerEvents = 'none';
                ghostElement.style.zIndex = '9999';
                document.body.appendChild(ghostElement);
                
                cell.classList.add('dragging');
                dragSource = cell;
            });

            document.addEventListener('dragend', function(e) {
                if (ghostElement) {
                    ghostElement.remove();
                    ghostElement = null;
                }
                
                if (dragSource) {
                    dragSource.classList.remove('dragging');
                    dragSource = null;
                }
                
                document.querySelectorAll('.cell-content.drag-over').forEach(function(el) {
                    el.classList.remove('drag-over');
                });
                
                dragData = null;
            });

            document.addEventListener('dragover', function(e) {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'copy';
                
                const cell = e.target.closest('.cell-content');
                document.querySelectorAll('.cell-content.drag-over').forEach(function(el) {
                    if (el !== cell) el.classList.remove('drag-over');
                });
                if (cell) {
                    cell.classList.add('drag-over');
                    
                    if (ghostElement) {
                        ghostElement.style.left = (e.clientX + 15) + 'px';
                        ghostElement.style.top = (e.clientY + 15) + 'px';
                    }
                }
            });

            document.addEventListener('drop', function(e) {
                e.preventDefault();
                
                const targetCell = e.target.closest('.cell-content');
                if (!targetCell) return;
                
                targetCell.classList.remove('drag-over');
                
                if (ghostElement) {
                    ghostElement.remove();
                    ghostElement = null;
                }
                
                if (dragSource) {
                    dragSource.classList.remove('dragging');
                }
                
                try {
                    const data = JSON.parse(e.dataTransfer.getData('text/plain'));
                    const targetId = targetCell.getAttribute('data-schedule-id');
                    
                    if (!targetId) {
                        const lessonId = targetCell.getAttribute('data-lesson-id');
                        const subgroupId = targetCell.getAttribute('data-subgroup-id');
                        
                        const formData = new FormData();
                        formData.append('action', 'create_schedule_cell');
                        formData.append('lesson_id', lessonId);
                        formData.append('subgroup_id', subgroupId);
                        
                        ajaxRequest(formData, function(result) {
                            if (result.success && result.data && result.data.id) {
                                targetCell.setAttribute('data-schedule-id', result.data.id);
                                performDrop(result.data.id, data, targetCell);
                            }
                        });
                        return;
                    }
                    
                    performDrop(targetId, data, targetCell);
                    
                } catch (error) {
                    console.error('Drop error:', error);
                }
                
                dragSource = null;
                dragData = null;
            });

            function performDrop(targetScheduleId, data, targetCell) {
                const formData = new FormData();
                formData.append('action', 'copy_cell');
                formData.append('source_id', data.scheduleId);
                formData.append('target_id', targetScheduleId);
                
                targetCell.classList.add('cell-updating');
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        updateCellDisplay(targetCell, result.data);
                        showToast(result.message || 'Информация скопирована', 'success');
                    }
                    targetCell.classList.remove('cell-updating');
                });
            }

            // ============ Auto-submit filter ============
            document.getElementById('filterClass')?.addEventListener('change', function() {
                this.closest('form').submit();
            });
            document.getElementById('filterTemplate')?.addEventListener('change', function() {
                this.closest('form').submit();
            });

            // ============ Initial load ============
            document.addEventListener('DOMContentLoaded', function() {
                // Группы уже загружены на сервере и отображены в панели
                // Подгружаем списки в модальное окно
                refreshGroupList();
                
                // Если есть выбранная группа на сервере (из сессии) - восстанавливаем
                // В данном случае просто загружаем группы
            });

        })();
    </script>
</body>
</html>