<?php
// schedule.php - Управление расписанием с Drag-and-Drop

require_once 'config.php';
require_once 'db.php';

// Проверка авторизации
if (!isset($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = Database::getInstance();
$message = '';
$error = '';
$action = $_GET['action'] ?? 'list';

// ============================================
// Получение данных для фильтров
// ============================================
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");
$templates = $db->fetchAll("SELECT DISTINCT name FROM lesson_templates ORDER BY name");

// ============================================
// Обработка действий
// ============================================

// Создание расписания
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'create_schedule') {
        $name = trim($_POST['name'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);
        $template_name = trim($_POST['template_name'] ?? '');
        $subgroups = $_POST['subgroups'] ?? [];
        
        if (empty($name) || $class_id <= 0 || empty($template_name) || empty($subgroups)) {
            $error = 'Заполните все поля';
        } else {
            try {
                $lessons = $db->fetchAll(
                    "SELECT * FROM lesson_templates WHERE name = :name ORDER BY day_of_week, lesson_order",
                    ['name' => $template_name]
                );
                
                if (empty($lessons)) {
                    $error = 'В шаблоне нет уроков';
                } else {
                    $saved = 0;
                    $skipped = 0;
                    foreach ($subgroups as $subgroup_id) {
                        foreach ($lessons as $lesson) {
                            $exists = $db->fetchOne(
                                "SELECT id FROM schedule WHERE template_id = :template_id AND subgroup_id = :subgroup_id",
                                ['template_id' => $lesson['id'], 'subgroup_id' => $subgroup_id]
                            );
                            
                            if (!$exists) {
                                $db->insert('schedule', [
                                    'template_id' => $lesson['id'],
                                    'subgroup_id' => $subgroup_id,
                                    'teacher_id' => null,
                                    'subject_id' => null,
                                    'room_id' => null,
                                    'student_group_id' => null,
                                    'additional_info' => null
                                ]);
                                $saved++;
                            } else {
                                $skipped++;
                            }
                        }
                    }
                    
                    $message = "Расписание успешно создано! Добавлено $saved занятий";
                    if ($skipped > 0) {
                        $message .= ", пропущено (уже существуют): $skipped";
                    }
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Обновление ячейки расписания
    elseif ($_POST['action'] === 'update_cell') {
        $schedule_id = intval($_POST['schedule_id'] ?? 0);
        $teacher_id = !empty($_POST['teacher_id']) ? intval($_POST['teacher_id']) : null;
        $subject_id = !empty($_POST['subject_id']) ? intval($_POST['subject_id']) : null;
        $room_id = !empty($_POST['room_id']) ? intval($_POST['room_id']) : null;
        $student_group_id = !empty($_POST['student_group_id']) ? intval($_POST['student_group_id']) : null;
        $additional_info = trim($_POST['additional_info'] ?? '');
        
        if ($schedule_id <= 0) {
            $error = 'Неверный ID записи';
        } else {
            try {
                $db->update('schedule', [
                    'teacher_id' => $teacher_id,
                    'subject_id' => $subject_id,
                    'room_id' => $room_id,
                    'student_group_id' => $student_group_id,
                    'additional_info' => $additional_info ?: null
                ], 'id = :id', ['id' => $schedule_id]);
                $message = 'Ячейка обновлена';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Копирование ячейки (Drag-and-Drop)
    elseif ($_POST['action'] === 'copy_cell') {
        $source_id = intval($_POST['source_id'] ?? 0);
        $target_id = intval($_POST['target_id'] ?? 0);
        
        if ($source_id <= 0 || $target_id <= 0) {
            $error = 'Неверные ID записей';
        } else {
            try {
                // Получаем данные источника
                $source = $db->fetchOne("SELECT * FROM schedule WHERE id = :id", ['id' => $source_id]);
                if (!$source) {
                    $error = 'Исходная ячейка не найдена';
                } else {
                    // Обновляем целевую ячейку данными из источника
                    $db->update('schedule', [
                        'teacher_id' => $source['teacher_id'],
                        'subject_id' => $source['subject_id'],
                        'room_id' => $source['room_id'],
                        'student_group_id' => $source['student_group_id'],
                        'additional_info' => $source['additional_info']
                    ], 'id = :id', ['id' => $target_id]);
                    $message = 'Информация скопирована в ячейку';
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Очистка ячейки
    elseif ($_POST['action'] === 'clear_cell' && isset($_POST['schedule_id'])) {
        $schedule_id = intval($_POST['schedule_id']);
        try {
            $db->update('schedule', [
                'teacher_id' => null,
                'subject_id' => null,
                'room_id' => null,
                'student_group_id' => null,
                'additional_info' => null
            ], 'id = :id', ['id' => $schedule_id]);
            $message = 'Ячейка очищена';
        } catch (PDOException $e) {
            $error = 'Ошибка: ' . $e->getMessage();
        }
    }
    
    // Удаление расписания
    elseif ($_POST['action'] === 'delete_schedule' && isset($_POST['class_id']) && isset($_POST['template_name'])) {
        $class_id = intval($_POST['class_id']);
        $template_name = trim($_POST['template_name']);
        
        try {
            $lessons = $db->fetchAll(
                "SELECT id FROM lesson_templates WHERE name = :name",
                ['name' => $template_name]
            );
            
            if (!empty($lessons)) {
                $template_ids = array_column($lessons, 'id');
                $placeholders = implode(',', array_fill(0, count($template_ids), '?'));
                
                $subgroups = $db->fetchAll(
                    "SELECT id FROM subgroups WHERE class_id = :class_id",
                    ['class_id' => $class_id]
                );
                
                if (!empty($subgroups)) {
                    $subgroup_ids = array_column($subgroups, 'id');
                    $sub_placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));
                    
                    $stmt = $db->getConnection()->prepare("
                        DELETE FROM schedule 
                        WHERE template_id IN ($placeholders) 
                        AND subgroup_id IN ($sub_placeholders)
                    ");
                    $stmt->execute(array_merge($template_ids, $subgroup_ids));
                    $message = 'Расписание удалено';
                }
            }
        } catch (PDOException $e) {
            $error = 'Ошибка: ' . $e->getMessage();
        }
    }
    
    // Создание группы учеников
    elseif ($_POST['action'] === 'create_group') {
        $name = trim($_POST['group_name'] ?? '');
        $subgroup_id = intval($_POST['subgroup_id'] ?? 0);
        $students = $_POST['students'] ?? [];
        
        if (empty($name) || $subgroup_id <= 0 || empty($students)) {
            $error = 'Заполните все поля и выберите хотя бы одного ученика';
        } else {
            try {
                $exists = $db->fetchOne(
                    "SELECT id FROM student_groups WHERE subgroup_id = :subgroup_id AND name = :name",
                    ['subgroup_id' => $subgroup_id, 'name' => $name]
                );
                
                if ($exists) {
                    $error = 'Группа с таким именем уже существует в этой подгруппе';
                } else {
                    $group_id = $db->insert('student_groups', [
                        'name' => $name,
                        'subgroup_id' => $subgroup_id
                    ]);
                    
                    foreach ($students as $student_id) {
                        $db->insert('student_group_members', [
                            'student_id' => intval($student_id),
                            'group_id' => $group_id
                        ]);
                    }
                    
                    $message = 'Группа "' . $name . '" успешно создана с ' . count($students) . ' учениками';
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Назначение группы на ячейку
    elseif ($_POST['action'] === 'assign_group') {
        $schedule_id = intval($_POST['schedule_id'] ?? 0);
        $group_id = !empty($_POST['group_id']) ? intval($_POST['group_id']) : null;
        
        if ($schedule_id <= 0) {
            $error = 'Неверный ID записи';
        } else {
            try {
                $db->update('schedule', [
                    'student_group_id' => $group_id
                ], 'id = :id', ['id' => $schedule_id]);
                $message = 'Группа назначена на ячейку';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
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
            cursor: grab;
            transition: all 0.2s;
            z-index: 5;
        }
        .schedule-grid .cell-content .group-badge:hover {
            background: #0d6efd;
            color: #fff;
        }
        .schedule-grid .cell-content .group-badge:active {
            cursor: grabbing;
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
        
        .student-list {
            max-height: 300px;
            overflow-y: auto;
        }
        .student-list .form-check {
            padding: 4px 8px;
            border-radius: 4px;
            transition: background 0.2s;
        }
        .student-list .form-check:hover {
            background: #f8f9fa;
        }
        .student-list .form-check-input:checked + .form-check-label {
            font-weight: 600;
            color: #0d6efd;
        }
        
        .group-selector {
            max-height: 200px;
            overflow-y: auto;
        }
        .group-selector .list-group-item {
            cursor: pointer;
            transition: all 0.2s;
        }
        .group-selector .list-group-item:hover {
            background: #f0f7ff;
        }
        .group-selector .list-group-item.active {
            background: #0d6efd;
            color: #fff;
            border-color: #0d6efd;
        }
        .group-selector .list-group-item .badge {
            font-size: 0.7rem;
        }
        
        /* Drag and drop visual feedback */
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
    <div class="main-content fade-in">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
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

            <!-- Messages -->
            <?php if ($message): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle"></i> <?= htmlspecialchars($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle"></i> <?= htmlspecialchars($error) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Filter -->
            <div class="filter-section">
                <form method="GET" class="row g-2 align-items-end">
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
                        <table class="table table-bordered mb-0">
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
                                    <tr class="<?= $rowClass ?>">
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
                                            <td class="text-center align-middle">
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
                                                            <div class="group-badge" onclick="event.stopPropagation(); openGroupModal(this.parentElement)" title="Группа: <?= htmlspecialchars($cell['group_name']) ?> (перетащите для копирования)">
                                                                <i class="bi bi-people"></i> <?= htmlspecialchars($cell['group_name']) ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="group-badge" onclick="event.stopPropagation(); openGroupModal(this.parentElement)" title="Назначить группу">
                                                                <i class="bi bi-plus-circle"></i>
                                                            </div>
                                                        <?php endif; ?>
                                                        <div class="drag-handle" title="Перетащите для копирования">
                                                            <i class="bi bi-arrows-move"></i>
                                                        </div>
                                                    <?php else: ?>
                                                        <span class="empty"><i class="bi bi-plus-circle"></i> Назначить</span>
                                                        <div class="group-badge" onclick="event.stopPropagation(); openGroupModal(this.parentElement)" title="Назначить группу">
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
                <form method="POST" id="editCellForm">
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
    <!-- Modal: Управление группой -->
    <!-- ============================================ -->
    <div class="modal fade" id="groupModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-people text-primary"></i> Управление группой</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="groupScheduleId">
                    <input type="hidden" id="groupSubgroupId">
                    <input type="hidden" id="groupCurrentGroupId">
                    
                    <!-- Существующие группы -->
                    <div class="mb-3">
                        <label class="form-label">Существующие группы</label>
                        <div class="group-selector" id="existingGroups">
                            <p class="text-muted small">Загрузка групп...</p>
                        </div>
                    </div>
                    
                    <hr>
                    
                    <!-- Создание новой группы -->
                    <div class="mb-3">
                        <label class="form-label fw-bold">Создать новую группу</label>
                        <div class="row g-2">
                            <div class="col-md-4">
                                <input type="text" class="form-control" id="newGroupName" placeholder="Название группы">
                            </div>
                            <div class="col-md-4">
                                <select class="form-select" id="groupFilterClass">
                                    <option value="0">Все классы</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= $class['class_number'] ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <button class="btn btn-success w-100" id="createGroupBtn">
                                    <i class="bi bi-plus-circle"></i> Создать группу
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Список учеников -->
                    <div class="mb-3">
                        <label class="form-label">Выберите учеников для группы</label>
                        <div class="student-list" id="studentList">
                            <p class="text-muted small">Загрузка учеников...</p>
                        </div>
                        <small class="text-muted">Выберите учеников для добавления в группу</small>
                    </div>
                    
                    <!-- Текущие ученики в группе -->
                    <div class="mb-3">
                        <label class="form-label">Ученики в группе</label>
                        <div id="groupStudentsList">
                            <p class="text-muted small">Нет учеников в группе</p>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                    <button type="button" class="btn btn-danger" id="removeGroupBtn">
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

            // ============ Edit Cell Modal ============
            const editModal = document.getElementById('editCellModal');
            let currentCell = null;
            let currentScheduleId = null;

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
                    fetch('api/create_schedule_cell.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'lesson_id=' + lessonId + '&subgroup_id=' + subgroupId
                    })
                    .then(function(response) { return response.json(); })
                    .then(function(data) {
                        if (data.id) {
                            currentScheduleId = data.id;
                            element.setAttribute('data-schedule-id', data.id);
                            document.getElementById('editScheduleId').value = data.id;
                            loadCellData(teacherId, subjectId, roomId, additional);
                        } else {
                            alert('Ошибка создания ячейки: ' + (data.error || 'Неизвестная ошибка'));
                        }
                    })
                    .catch(function(error) {
                        alert('Ошибка создания ячейки');
                        console.error(error);
                    });
                } else {
                    document.getElementById('editScheduleId').value = currentScheduleId;
                    loadCellData(teacherId, subjectId, roomId, additional);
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
                
                const modal = new bootstrap.Modal(editModal);
                modal.show();
            };

            function loadCellData(teacherId, subjectId, roomId, additional) {
                document.getElementById('editTeacher').value = teacherId || '';
                document.getElementById('editSubject').value = subjectId || '';
                document.getElementById('editRoom').value = roomId || '';
                document.getElementById('editAdditional').value = additional || '';
            }

            // ============ Clear Cell ============
            document.getElementById('clearCellBtn')?.addEventListener('click', function() {
                if (confirm('Очистить ячейку?')) {
                    const form = document.getElementById('editCellForm');
                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'clear_cell';
                    form.appendChild(actionInput);
                    
                    const scheduleIdInput = document.createElement('input');
                    scheduleIdInput.type = 'hidden';
                    scheduleIdInput.name = 'schedule_id';
                    scheduleIdInput.value = document.getElementById('editScheduleId').value;
                    form.appendChild(scheduleIdInput);
                    
                    form.submit();
                }
            });

            // ============ Drag and Drop ============
            let dragSource = null;
            let dragData = null;
            let ghostElement = null;

            document.addEventListener('dragstart', function(e) {
                const cell = e.target.closest('.cell-content');
                if (!cell) return;
                
                // Проверяем, не перетаскиваем ли мы значок группы
                if (e.target.closest('.group-badge')) {
                    // Перетаскивание группы
                    const groupId = cell.getAttribute('data-group-id');
                    const groupName = cell.getAttribute('data-group-name');
                    if (groupId && groupName) {
                        dragData = {
                            type: 'group',
                            groupId: groupId,
                            groupName: groupName,
                            sourceId: cell.getAttribute('data-schedule-id')
                        };
                        e.dataTransfer.setData('text/plain', JSON.stringify(dragData));
                        e.dataTransfer.effectAllowed = 'copy';
                        
                        // Создаём ghost элемент
                        ghostElement = document.createElement('div');
                        ghostElement.className = 'drag-ghost';
                        ghostElement.innerHTML = '<div class="subject"><i class="bi bi-people"></i> ' + groupName + '</div>';
                        ghostElement.style.position = 'fixed';
                        ghostElement.style.pointerEvents = 'none';
                        ghostElement.style.zIndex = '9999';
                        document.body.appendChild(ghostElement);
                        
                        cell.classList.add('dragging');
                        dragSource = cell;
                        return;
                    }
                    return;
                }
                
                // Перетаскивание ячейки
                const scheduleId = cell.getAttribute('data-schedule-id');
                const teacherId = cell.getAttribute('data-teacher-id');
                const subjectId = cell.getAttribute('data-subject-id');
                const roomId = cell.getAttribute('data-room-id');
                const additional = cell.getAttribute('data-additional');
                const groupId = cell.getAttribute('data-group-id');
                
                // Проверяем, есть ли данные для копирования
                if (!teacherId && !subjectId && !roomId && !groupId) {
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
                    additional: additional
                };
                
                e.dataTransfer.setData('text/plain', JSON.stringify(dragData));
                e.dataTransfer.effectAllowed = 'copy';
                
                // Создаём ghost элемент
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
                // Удаляем ghost элемент
                if (ghostElement) {
                    ghostElement.remove();
                    ghostElement = null;
                }
                
                if (dragSource) {
                    dragSource.classList.remove('dragging');
                    dragSource = null;
                }
                
                // Убираем подсветку
                document.querySelectorAll('.cell-content.drag-over').forEach(function(el) {
                    el.classList.remove('drag-over');
                });
                
                dragData = null;
            });

            document.addEventListener('dragover', function(e) {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'copy';
                
                // Подсвечиваем ячейку под курсором
                const cell = e.target.closest('.cell-content');
                document.querySelectorAll('.cell-content.drag-over').forEach(function(el) {
                    if (el !== cell) el.classList.remove('drag-over');
                });
                if (cell) {
                    cell.classList.add('drag-over');
                    
                    // Обновляем позицию ghost элемента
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
                    
                    // Проверяем, что это копирование в другую ячейку
                    const targetId = targetCell.getAttribute('data-schedule-id');
                    if (!targetId) {
                        // Если у целевой ячейки нет ID, создаём её
                        const lessonId = targetCell.getAttribute('data-lesson-id');
                        const subgroupId = targetCell.getAttribute('data-subgroup-id');
                        
                        fetch('api/create_schedule_cell.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: 'lesson_id=' + lessonId + '&subgroup_id=' + subgroupId
                        })
                        .then(function(response) { return response.json(); })
                        .then(function(result) {
                            if (result.id) {
                                targetCell.setAttribute('data-schedule-id', result.id);
                                performDrop(result.id, data);
                            }
                        });
                        return;
                    }
                    
                    performDrop(targetId, data);
                    
                } catch (error) {
                    console.error('Drop error:', error);
                }
                
                dragSource = null;
                dragData = null;
            });

            function performDrop(targetScheduleId, data) {
                if (data.type === 'group') {
                    // Назначаем группу на целевую ячейку
                    const form = document.createElement('form');
                    form.method = 'POST';
                    
                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'assign_group';
                    form.appendChild(actionInput);
                    
                    const scheduleInput = document.createElement('input');
                    scheduleInput.type = 'hidden';
                    scheduleInput.name = 'schedule_id';
                    scheduleInput.value = targetScheduleId;
                    form.appendChild(scheduleInput);
                    
                    const groupInput = document.createElement('input');
                    groupInput.type = 'hidden';
                    groupInput.name = 'group_id';
                    groupInput.value = data.groupId;
                    form.appendChild(groupInput);
                    
                    document.body.appendChild(form);
                    form.submit();
                    
                } else if (data.type === 'cell') {
                    // Копируем данные из ячейки
                    const form = document.createElement('form');
                    form.method = 'POST';
                    
                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'copy_cell';
                    form.appendChild(actionInput);
                    
                    const sourceInput = document.createElement('input');
                    sourceInput.type = 'hidden';
                    sourceInput.name = 'source_id';
                    sourceInput.value = data.scheduleId;
                    form.appendChild(sourceInput);
                    
                    const targetInput = document.createElement('input');
                    targetInput.type = 'hidden';
                    targetInput.name = 'target_id';
                    targetInput.value = targetScheduleId;
                    form.appendChild(targetInput);
                    
                    document.body.appendChild(form);
                    form.submit();
                }
            }

            // ============ Group Modal ============
            const groupModal = new bootstrap.Modal(document.getElementById('groupModal'));
            let currentGroupElement = null;
            let currentGroupScheduleId = null;
            let currentGroupSubgroupId = null;
            let currentGroupId = null;
            let selectedStudents = [];

            // Сохраняем последний выбранный фильтр в localStorage
            const STORAGE_KEY = 'schedule_group_filter_class';

            window.openGroupModal = function(element) {
                currentGroupElement = element;
                currentGroupScheduleId = element.getAttribute('data-schedule-id') || '';
                currentGroupSubgroupId = element.getAttribute('data-subgroup-id') || '';
                currentGroupId = element.getAttribute('data-group-id') || '';
                
                document.getElementById('groupScheduleId').value = currentGroupScheduleId;
                document.getElementById('groupSubgroupId').value = currentGroupSubgroupId;
                document.getElementById('groupCurrentGroupId').value = currentGroupId;
                
                // Загружаем последний выбранный фильтр
                const savedFilter = localStorage.getItem(STORAGE_KEY);
                if (savedFilter) {
                    document.getElementById('groupFilterClass').value = savedFilter;
                }
                
                loadGroups();
                loadStudents();
                loadGroupStudents();
                
                groupModal.show();
            };

            function loadGroups() {
                const container = document.getElementById('existingGroups');
                if (!currentGroupSubgroupId) {
                    container.innerHTML = '<p class="text-muted small">Нет подгруппы</p>';
                    return;
                }
                
                fetch('api/get_groups.php?subgroup_id=' + currentGroupSubgroupId)
                    .then(function(response) { return response.json(); })
                    .then(function(data) {
                        if (data.error) {
                            container.innerHTML = '<p class="text-danger small">' + data.error + '</p>';
                            return;
                        }
                        if (data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет созданных групп</p>';
                            return;
                        }
                        let html = '<div class="list-group">';
                        data.forEach(function(group) {
                            const active = currentGroupId == group.id ? 'active' : '';
                            html += '<button class="list-group-item list-group-item-action ' + active + '" onclick="selectGroup(' + group.id + ', \'' + group.name + '\')">';
                            html += group.name;
                            html += ' <span class="badge bg-secondary float-end">' + group.student_count + ' уч.</span>';
                            html += '</button>';
                        });
                        html += '</div>';
                        container.innerHTML = html;
                    })
                    .catch(function() {
                        container.innerHTML = '<p class="text-danger small">Ошибка загрузки групп</p>';
                    });
            }

            window.selectGroup = function(groupId, groupName) {
                if (confirm('Назначить группу "' + groupName + '" на эту ячейку?')) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    
                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'assign_group';
                    form.appendChild(actionInput);
                    
                    const scheduleInput = document.createElement('input');
                    scheduleInput.type = 'hidden';
                    scheduleInput.name = 'schedule_id';
                    scheduleInput.value = currentGroupScheduleId;
                    form.appendChild(scheduleInput);
                    
                    const groupInput = document.createElement('input');
                    groupInput.type = 'hidden';
                    groupInput.name = 'group_id';
                    groupInput.value = groupId;
                    form.appendChild(groupInput);
                    
                    document.body.appendChild(form);
                    form.submit();
                }
            };

            function loadStudents() {
                const container = document.getElementById('studentList');
                const classFilter = document.getElementById('groupFilterClass').value;
                
                // Сохраняем выбранный фильтр
                localStorage.setItem(STORAGE_KEY, classFilter);
                
                let url = 'api/get_students.php';
                if (classFilter > 0) {
                    url += '?class_id=' + classFilter;
                }
                
                fetch(url)
                    .then(function(response) { return response.json(); })
                    .then(function(data) {
                        if (data.error) {
                            container.innerHTML = '<p class="text-danger small">' + data.error + '</p>';
                            return;
                        }
                        if (data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет учеников</p>';
                            return;
                        }
                        let html = '';
                        data.forEach(function(student) {
                            const checked = selectedStudents.includes(student.id) ? 'checked' : '';
                            html += '<div class="form-check">';
                            html += '<input class="form-check-input student-checkbox" type="checkbox" value="' + student.id + '" id="student_' + student.id + '" ' + checked + '>';
                            html += '<label class="form-check-label" for="student_' + student.id + '">';
                            html += student.last_name + ' ' + student.first_name;
                            if (student.patronymic) html += ' ' + student.patronymic;
                            html += '</label>';
                            html += '</div>';
                        });
                        container.innerHTML = html;
                        
                        // Обновляем selectedStudents при изменении чекбоксов
                        document.querySelectorAll('.student-checkbox').forEach(function(cb) {
                            cb.addEventListener('change', function() {
                                if (this.checked) {
                                    if (!selectedStudents.includes(parseInt(this.value))) {
                                        selectedStudents.push(parseInt(this.value));
                                    }
                                } else {
                                    selectedStudents = selectedStudents.filter(function(id) {
                                        return id != parseInt(this.value);
                                    }.bind(this));
                                }
                            });
                        });
                    })
                    .catch(function() {
                        container.innerHTML = '<p class="text-danger small">Ошибка загрузки учеников</p>';
                    });
            }

            function loadGroupStudents() {
                const container = document.getElementById('groupStudentsList');
                if (!currentGroupId) {
                    container.innerHTML = '<p class="text-muted small">Нет выбранной группы</p>';
                    return;
                }
                
                fetch('api/get_group_students.php?group_id=' + currentGroupId)
                    .then(function(response) { return response.json(); })
                    .then(function(data) {
                        if (data.error || data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет учеников в группе</p>';
                            return;
                        }
                        let html = '<ul class="list-group">';
                        data.forEach(function(student) {
                            html += '<li class="list-group-item d-flex justify-content-between align-items-center">';
                            html += student.last_name + ' ' + student.first_name;
                            if (student.patronymic) html += ' ' + student.patronymic;
                            html += '</li>';
                        });
                        html += '</ul>';
                        container.innerHTML = html;
                    })
                    .catch(function() {
                        container.innerHTML = '<p class="text-danger small">Ошибка загрузки учеников группы</p>';
                    });
            }

            // ============ Create Group ============
            document.getElementById('createGroupBtn')?.addEventListener('click', function() {
                const groupName = document.getElementById('newGroupName').value.trim();
                const subgroupId = document.getElementById('groupSubgroupId').value;
                
                if (!groupName) {
                    alert('Введите название группы');
                    return;
                }
                
                // Собираем выбранных учеников
                const selected = [];
                document.querySelectorAll('.student-checkbox:checked').forEach(function(cb) {
                    selected.push(cb.value);
                });
                
                if (selected.length === 0) {
                    alert('Выберите хотя бы одного ученика');
                    return;
                }
                
                const form = document.createElement('form');
                form.method = 'POST';
                
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'action';
                actionInput.value = 'create_group';
                form.appendChild(actionInput);
                
                const nameInput = document.createElement('input');
                nameInput.type = 'hidden';
                nameInput.name = 'group_name';
                nameInput.value = groupName;
                form.appendChild(nameInput);
                
                const subgroupInput = document.createElement('input');
                subgroupInput.type = 'hidden';
                subgroupInput.name = 'subgroup_id';
                subgroupInput.value = subgroupId;
                form.appendChild(subgroupInput);
                
                selected.forEach(function(studentId) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'students[]';
                    input.value = studentId;
                    form.appendChild(input);
                });
                
                document.body.appendChild(form);
                form.submit();
            });

            // ============ Remove Group ============
            document.getElementById('removeGroupBtn')?.addEventListener('click', function() {
                const groupId = document.getElementById('groupCurrentGroupId').value;
                if (!groupId) {
                    alert('Нет выбранной группы');
                    return;
                }
                
                if (confirm('Удалить группу? Это действие нельзя отменить.')) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    
                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'assign_group';
                    form.appendChild(actionInput);
                    
                    const scheduleInput = document.createElement('input');
                    scheduleInput.type = 'hidden';
                    scheduleInput.name = 'schedule_id';
                    scheduleInput.value = currentGroupScheduleId;
                    form.appendChild(scheduleInput);
                    
                    const groupInput = document.createElement('input');
                    groupInput.type = 'hidden';
                    groupInput.name = 'group_id';
                    groupInput.value = '';
                    form.appendChild(groupInput);
                    
                    document.body.appendChild(form);
                    form.submit();
                }
            });

            // ============ Filter change ============
            document.getElementById('groupFilterClass')?.addEventListener('change', function() {
                selectedStudents = [];
                loadStudents();
            });

            // ============ Auto-dismiss alerts ============
            setTimeout(function() {
                document.querySelectorAll('.alert-dismissible').forEach(function(alert) {
                    const closeBtn = alert.querySelector('.btn-close');
                    if (closeBtn) {
                        closeBtn.click();
                    }
                });
            }, 5000);

            // ============ Auto-submit filter ============
            document.getElementById('filterClass')?.addEventListener('change', function() {
                this.closest('form').submit();
            });
            document.getElementById('filterTemplate')?.addEventListener('change', function() {
                this.closest('form').submit();
            });

        })();
    </script>
</body>
</html>