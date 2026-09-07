<?php
// personal_schedule.php - Индивидуальное расписание для ученика или учителя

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

// ============================================
// Получение данных для выбора
// ============================================
$teachers = $db->fetchAll("
    SELECT id, last_name, first_name, patronymic 
    FROM teachers 
    ORDER BY last_name, first_name
");

$students = $db->fetchAll("
    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number, c.name AS class_name, s.class_id
    FROM students s
    LEFT JOIN classes c ON s.class_id = c.id
    ORDER BY s.last_name, s.first_name
");

// ============================================
// Параметры запроса
// ============================================
$type = isset($_GET['type']) ? $_GET['type'] : 'teacher';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

$schedule_data = [];
$person_name = '';
$person_info = [];
$days_of_week = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

$conflicts = [];

if ($id > 0) {
    if ($type === 'teacher') {
        // Получаем информацию об учителе
        $teacher = $db->fetchOne("
            SELECT id, last_name, first_name, patronymic 
            FROM teachers 
            WHERE id = :id
        ", ['id' => $id]);
        
        if ($teacher) {
            $person_name = trim($teacher['last_name'] . ' ' . $teacher['first_name'] . ' ' . ($teacher['patronymic'] ?? ''));
            $person_info['type'] = 'Учитель';
            $person_info['name'] = $person_name;
            
            // Получаем расписание учителя со всеми группами
            $schedule_data = $db->fetchAll("
                SELECT 
                    s.id AS schedule_id,
                    s.additional_info,
                    lt.day_of_week,
                    lt.lesson_number,
                    lt.start_time,
                    lt.end_time,
                    lt.description AS lesson_description,
                    sub.name AS subject_name,
                    r.name AS room_name,
                    sg.name AS subgroup_name,
                    c.class_number,
                    c.name AS class_name,
                    tsg.name AS group_name,
                    tsg.id AS group_id
                FROM schedule s
                JOIN lesson_templates lt ON s.template_id = lt.id
                JOIN subgroups sg ON s.subgroup_id = sg.id
                JOIN classes c ON sg.class_id = c.id
                LEFT JOIN subjects sub ON s.subject_id = sub.id
                LEFT JOIN rooms r ON s.room_id = r.id
                LEFT JOIN student_groups tsg ON s.student_group_id = tsg.id
                WHERE s.teacher_id = :teacher_id
                ORDER BY lt.day_of_week, lt.start_time, lt.lesson_order
            ", ['teacher_id' => $id]);
        }
        
    } elseif ($type === 'student') {
        // Получаем информацию об ученике
        $student = $db->fetchOne("
            SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number, c.name AS class_name, s.class_id
            FROM students s
            LEFT JOIN classes c ON s.class_id = c.id
            WHERE s.id = :id
        ", ['id' => $id]);
        
        if ($student) {
            $person_name = trim($student['last_name'] . ' ' . $student['first_name'] . ' ' . ($student['patronymic'] ?? ''));
            $person_info['type'] = 'Ученик';
            $person_info['name'] = $person_name;
            $person_info['class'] = $student['class_name'];
            $person_info['class_number'] = $student['class_number'];
            $person_info['class_id'] = $student['class_id'];
            
            // Получаем все подгруппы класса ученика
            $subgroups = $db->fetchAll("
                SELECT id FROM subgroups WHERE class_id = :class_id
            ", ['class_id' => $student['class_id']]);
            
            $subgroup_ids = array_column($subgroups, 'id');
            
            if (!empty($subgroup_ids)) {
                $placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));
                
                // Получаем все занятия в подгруппах класса
                $all_lessons = $db->fetchAll("
                    SELECT 
                        s.id AS schedule_id,
                        s.additional_info,
                        lt.day_of_week,
                        lt.lesson_number,
                        lt.start_time,
                        lt.end_time,
                        lt.description AS lesson_description,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS subgroup_name,
                        c.class_number,
                        c.name AS class_name,
                        tsg.name AS group_name,
                        tsg.id AS group_id,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic
                    FROM schedule s
                    JOIN lesson_templates lt ON s.template_id = lt.id
                    JOIN subgroups sg ON s.subgroup_id = sg.id
                    JOIN classes c ON sg.class_id = c.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups tsg ON s.student_group_id = tsg.id
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    WHERE s.subgroup_id IN ($placeholders)
                    ORDER BY lt.day_of_week, lt.start_time, lt.lesson_order
                ", $subgroup_ids);
                
                // Получаем группы, в которых состоит ученик
                $student_groups = $db->fetchAll("
                    SELECT group_id FROM student_group_members WHERE student_id = :student_id
                ", ['student_id' => $id]);
                
                $student_group_ids = array_column($student_groups, 'group_id');
                
                // Фильтруем занятия: оставляем только те, где есть группа ученика
                $schedule_data = [];
                foreach ($all_lessons as $lesson) {
                    if ($lesson['group_id'] && in_array($lesson['group_id'], $student_group_ids)) {
                        $schedule_data[] = $lesson;
                    }
                }
                
                // Находим конфликты (занятия в одно время в разных группах)
                $conflict_map = [];
                foreach ($schedule_data as $lesson) {
                    $key = $lesson['day_of_week'] . '_' . $lesson['start_time'] . '-' . $lesson['end_time'];
                    if (!isset($conflict_map[$key])) {
                        $conflict_map[$key] = [];
                    }
                    $conflict_map[$key][] = $lesson;
                }
                
                foreach ($conflict_map as $key => $lessons) {
                    if (count($lessons) > 1) {
                        $parts = explode('_', $key);
                        $conflicts[] = [
                            'day_of_week' => $parts[0],
                            'time' => $parts[1],
                            'lessons' => $lessons
                        ];
                    }
                }
            }
        }
    }
}

// ============================================
// Группировка для учителя (по времени)
// ============================================
$grouped_schedule = [];

if ($type === 'teacher') {
    // Группируем по дню и времени
    foreach ($schedule_data as $row) {
        $day = $row['day_of_week'];
        $time_key = $row['start_time'] . '-' . $row['end_time'];
        $lesson_number = $row['lesson_number'];
        
        if (!isset($grouped_schedule[$day])) {
            $grouped_schedule[$day] = [];
        }
        
        if (!isset($grouped_schedule[$day][$time_key])) {
            $grouped_schedule[$day][$time_key] = [
                'start_time' => $row['start_time'],
                'end_time' => $row['end_time'],
                'lesson_number' => $row['lesson_number'],
                'groups' => []
            ];
        }
        
        $group_info = [
            'subject_name' => $row['subject_name'],
            'room_name' => $row['room_name'],
            'subgroup_name' => $row['subgroup_name'],
            'class_name' => $row['class_name'],
            'class_number' => $row['class_number'],
            'group_name' => $row['group_name'],
            'group_id' => $row['group_id'],
            'additional_info' => $row['additional_info'],
            'lesson_description' => $row['lesson_description']
        ];
        
        $grouped_schedule[$day][$time_key]['groups'][] = $group_info;
    }
    
    ksort($grouped_schedule);
    foreach ($grouped_schedule as $day => &$times) {
        ksort($times);
    }
    
} else {
    // Для ученика - обычная группировка по дням
    foreach ($schedule_data as $row) {
        $day = $row['day_of_week'];
        if (!isset($grouped_schedule[$day])) {
            $grouped_schedule[$day] = [];
        }
        $grouped_schedule[$day][] = $row;
    }
    
    foreach ($grouped_schedule as $day => &$lessons) {
        usort($lessons, function($a, $b) {
            return strcmp($a['start_time'], $b['start_time']);
        });
    }
}

// ============================================
// Вспомогательные функции
// ============================================
function getTeacherShortName($teacher) {
    $name = $teacher['teacher_last_name'] ?? '';
    if (!empty($teacher['teacher_first_name'])) {
        $name .= ' ' . mb_substr($teacher['teacher_first_name'], 0, 1) . '.';
    }
    if (!empty($teacher['teacher_patronymic'])) {
        $name .= ' ' . mb_substr($teacher['teacher_patronymic'], 0, 1) . '.';
    }
    return $name ?: '—';
}

function getTeacherFullName($teacher) {
    $name = $teacher['teacher_last_name'] ?? '';
    if (!empty($teacher['teacher_first_name'])) {
        $name .= ' ' . $teacher['teacher_first_name'];
    }
    if (!empty($teacher['teacher_patronymic'])) {
        $name .= ' ' . $teacher['teacher_patronymic'];
    }
    return $name ?: '—';
}

function getTeacherFullNameFromRow($row) {
    $name = $row['teacher_last_name'] ?? '';
    if (!empty($row['teacher_first_name'])) {
        $name .= ' ' . $row['teacher_first_name'];
    }
    if (!empty($row['teacher_patronymic'])) {
        $name .= ' ' . $row['teacher_patronymic'];
    }
    return $name ?: '—';
}

// Проверяем, есть ли конфликт для данного времени и дня
function hasConflict($day, $time_key) {
    global $conflicts;
    foreach ($conflicts as $conflict) {
        if ($conflict['day_of_week'] == $day && $conflict['time'] == $time_key) {
            return true;
        }
    }
    return false;
}

// Получаем конфликт для данного времени и дня
function getConflict($day, $time_key) {
    global $conflicts;
    foreach ($conflicts as $conflict) {
        if ($conflict['day_of_week'] == $day && $conflict['time'] == $time_key) {
            return $conflict;
        }
    }
    return null;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Индивидуальное расписание — Расписание 27</title>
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
        
        .filter-section {
            background: #fff;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        
        .schedule-grid {
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .schedule-grid table {
            min-width: 700px;
            width: 100%;
        }
        .schedule-grid th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.85rem;
            border-bottom: 2px solid #dee2e6;
            text-align: center;
            padding: 10px 8px;
        }
        .schedule-grid td {
            padding: 8px;
            vertical-align: top;
            min-height: 80px;
            border-right: 1px solid #dee2e6;
        }
        .schedule-grid td:last-child {
            border-right: none;
        }
        .schedule-grid .time-cell {
            font-weight: 600;
            font-size: 0.8rem;
            color: #6c757d;
            white-space: nowrap;
            text-align: right;
            padding-right: 12px;
            min-width: 80px;
        }
        .schedule-grid .lesson-item {
            background: #f8f9fa;
            border-radius: 6px;
            padding: 6px 8px;
            margin-bottom: 4px;
            border-left: 3px solid #0d6efd;
            font-size: 0.85rem;
            cursor: pointer;
            transition: all 0.2s;
        }
        .schedule-grid .lesson-item:last-child {
            margin-bottom: 0;
        }
        .schedule-grid .lesson-item:hover {
            transform: translateX(2px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }
        .schedule-grid .lesson-item .subject {
            font-weight: 600;
        }
        .schedule-grid .lesson-item .teacher {
            font-size: 0.75rem;
            color: #6c757d;
        }
        .schedule-grid .lesson-item .room {
            font-size: 0.75rem;
            color: #6c757d;
        }
        .schedule-grid .lesson-item .subgroup {
            font-size: 0.7rem;
            color: #0d6efd;
        }
        .schedule-grid .lesson-item .group-name {
            font-size: 0.7rem;
            color: #198754;
        }
        .schedule-grid .lesson-item .additional-info {
            font-size: 0.7rem;
            color: #dc3545;
        }
        .schedule-grid .lesson-item .class-name {
            font-size: 0.7rem;
            color: #6f42c1;
        }
        
        /* Стили для конфликтов */
        .schedule-grid .lesson-item.conflict {
            border-left-color: #dc3545 !important;
            background: #f8d7da !important;
            animation: pulse-red 1.5s infinite;
        }
        .schedule-grid .lesson-item.conflict .subject {
            color: #dc3545 !important;
        }
        .schedule-grid .lesson-item.conflict .conflict-badge {
            font-size: 0.6rem;
            background: #dc3545;
            color: #fff;
            padding: 1px 6px;
            border-radius: 10px;
            margin-left: 4px;
            display: inline-block;
        }
        
        @keyframes pulse-red {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }
        
        .schedule-grid .empty-day {
            color: #dee2e6;
            font-size: 0.85rem;
            text-align: center;
            padding: 20px 0;
        }
        
        .day-header {
            font-weight: 600;
            font-size: 0.9rem;
            padding: 8px;
            background: #f8f9fa;
            border-bottom: 2px solid #dee2e6;
        }
        
        .person-info {
            background: #fff;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .person-info .person-name {
            font-size: 1.2rem;
            font-weight: 600;
        }
        .person-info .person-type {
            font-size: 0.85rem;
            color: #6c757d;
        }
        
        .search-select {
            border-radius: 20px;
        }
        
        /* Модальное окно конфликта */
        .conflict-modal .conflict-item {
            border-left: 4px solid #dc3545;
            background: #fff5f5;
            padding: 12px 16px;
            margin-bottom: 10px;
            border-radius: 8px;
        }
        .conflict-modal .conflict-item .lesson-detail {
            padding: 4px 8px;
            margin: 2px 0;
            background: #fff;
            border-radius: 4px;
            border-left: 3px solid #0d6efd;
            font-size: 0.9rem;
        }
        .conflict-modal .conflict-item .lesson-detail.conflict-highlight {
            border-left-color: #dc3545;
            background: #fff5f5;
        }
        .conflict-modal .conflict-time {
            font-weight: 600;
            color: #dc3545;
        }
        
        .multiple-groups {
            border-left-color: #198754 !important;
        }
        .multiple-groups .badge-group-count {
            font-size: 0.6rem;
            background: #198754;
            color: #fff;
            padding: 1px 6px;
            border-radius: 10px;
            margin-left: 4px;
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
            .schedule-grid .lesson-item {
                padding: 4px 6px;
                font-size: 0.75rem;
            }
            .schedule-grid .time-cell {
                font-size: 0.7rem;
                min-width: 50px;
                padding-right: 6px;
            }
            .filter-section .row > div {
                margin-bottom: 8px;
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
            text-align: center;
        }
        .no-results .icon {
            font-size: 4rem;
            color: #dee2e6;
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
        
        .weekend {
            background-color: #f8f9fa;
        }
        .weekend .day-header {
            background: #e9ecef;
            color: #6c757d;
        }
        
        .lesson-item-with-conflict {
            cursor: pointer;
        }
        
        .conflict-count-badge {
            font-size: 0.6rem;
            background: #dc3545;
            color: #fff;
            padding: 1px 6px;
            border-radius: 10px;
            margin-left: 4px;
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
                <span class="text-muted small d-none d-sm-inline">Индивидуальное расписание</span>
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
            <a href="dashboard.html" class="nav-link active"><i class="bi bi-house"></i> Главная</a>
            <a href="teachers.php" class="nav-link"><i class="bi bi-person-badge"></i> Учителя</a>
            <a href="students.php" class="nav-link"><i class="bi bi-person-rolodex"></i> Ученики</a>
            <a href="classes.php" class="nav-link"><i class="bi bi-building"></i> Классы</a>
            <a href="subgroups.php" class="nav-link"><i class="bi bi-layers"></i> Подгруппы</a>
            <a href="schedule.php" class="nav-link"><i class="bi bi-table"></i> Расписание</a>
            <a href="groups.php" class="nav-link"><i class="bi bi-table"></i> Группы</a>
            <a href="rooms.php" class="nav-link"><i class="bi bi-door-closed"></i> Кабинеты</a>
            <a href="subjects.php" class="nav-link"><i class="bi bi-book"></i> Предметы</a>
            <a href="lesson_templates.php" class="nav-link"><i class="bi bi-book"></i> Уроки</a>
            <hr class="mx-3">
            <a href="view_schedule.php" class="nav-link"><i class="bi bi-eye"></i> Просмотр расписания</a>
            <a href="reports.php" class="nav-link"><i class="bi bi-file-earmark-text"></i> Отчёты</a>
            <a href="backup.php" class="nav-link"><i class="bi bi-file-earmark-text"></i> Резервные копии</a>
        </nav>
    </div>

    <!-- Main Content -->
    <div class="main-content fade-in">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h4 class="mb-0"><i class="bi bi-person-video text-primary"></i> Индивидуальное расписание</h4>
                    <small class="text-muted">Просмотр расписания для учителя или ученика</small>
                </div>
            </div>

            <!-- Filter -->
            <div class="filter-section">
                <form method="GET" class="row g-3 align-items-end">
                    <div class="col-12 col-md-4">
                        <label class="form-label small text-muted">Тип</label>
                        <select class="form-select search-select" name="type" id="typeSelect">
                            <option value="teacher" <?= $type === 'teacher' ? 'selected' : '' ?>>Учитель</option>
                            <option value="student" <?= $type === 'student' ? 'selected' : '' ?>>Ученик</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small text-muted">Выберите</label>
                        <select class="form-select search-select" name="id" id="personSelect">
                            <option value="0">-- Выберите --</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-2">
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="bi bi-search"></i> Показать
                        </button>
                    </div>
                </form>
            </div>

            <!-- Person Info -->
            <?php if ($id > 0 && !empty($person_info)): ?>
                <div class="person-info">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <span class="person-type"><?= $person_info['type'] ?></span>
                            <span class="person-name ms-2"><?= htmlspecialchars($person_info['name']) ?></span>
                            <?php if (isset($person_info['class'])): ?>
                                <span class="badge bg-secondary ms-2"><?= htmlspecialchars($person_info['class']) ?></span>
                            <?php endif; ?>
                            <?php if (isset($person_info['class_number'])): ?>
                                <span class="badge bg-info text-dark ms-2"><?= $person_info['class_number'] ?> класс</span>
                            <?php endif; ?>
                            <?php if ($type === 'student' && !empty($conflicts)): ?>
                                <span class="badge bg-danger ms-2">
                                    <i class="bi bi-exclamation-triangle"></i> <?= count($conflicts) ?> конфликт<?= count($conflicts) > 1 ? 'ов' : '' ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div>
                            <span class="text-muted small">
                                <i class="bi bi-clock"></i> Всего уроков: <strong><?= count($schedule_data) ?></strong>
                            </span>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Schedule Grid -->
            <?php if ($id > 0 && !empty($person_info) && !empty($schedule_data)): ?>
                <div class="schedule-grid">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0">
                            <thead>
                                <tr>
                                    <th style="min-width: 80px; width: 80px;">Время</th>
                                    <?php for ($d = 1; $d <= 7; $d++): ?>
                                        <?php 
                                        $isWeekend = ($d == 6 || $d == 7);
                                        $weekendClass = $isWeekend ? 'weekend' : '';
                                        $dayLessonsCount = isset($grouped_schedule[$d]) ? (
                                            $type === 'teacher' ? count($grouped_schedule[$d]) : count($grouped_schedule[$d])
                                        ) : 0;
                                        ?>
                                        <th class="<?= $weekendClass ?>" style="min-width: 150px;">
                                            <div><?= $days_of_week[$d] ?></div>
                                            <div class="text-muted small" style="font-weight: normal;">
                                                <?php 
                                                echo $dayLessonsCount . ' урок' . ($dayLessonsCount % 10 == 1 && $dayLessonsCount % 100 != 11 ? '' : ($dayLessonsCount % 10 >= 2 && $dayLessonsCount % 10 <= 4 && ($dayLessonsCount % 100 < 10 || $dayLessonsCount % 100 >= 20) ? 'а' : 'ов'));
                                                ?>
                                            </div>
                                        </th>
                                    <?php endfor; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($type === 'teacher'): ?>
                                    <?php 
                                    // Собираем все времена из всех дней для учителя
                                    $all_times = [];
                                    foreach ($grouped_schedule as $day => $times) {
                                        foreach ($times as $time_key => $time_data) {
                                            if (!isset($all_times[$time_key])) {
                                                $all_times[$time_key] = [
                                                    'start' => $time_data['start_time'],
                                                    'end' => $time_data['end_time'],
                                                    'lesson_number' => $time_data['lesson_number']
                                                ];
                                            }
                                        }
                                    }
                                    uksort($all_times, function($a, $b) {
                                        return strcmp($a, $b);
                                    });
                                    ?>
                                    <?php foreach ($all_times as $time_key => $time_info): ?>
                                        <tr>
                                            <td class="time-cell">
                                                <div><?= substr($time_info['start'], 0, 5) ?></div>
                                                <div style="font-size: 0.7rem; color: #adb5bd;">-<?= substr($time_info['end'], 0, 5) ?></div>
                                                <?php if ($time_info['lesson_number']): ?>
                                                    <div class="small text-muted" style="font-size: 0.65rem;"><?= htmlspecialchars($time_info['lesson_number']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <?php for ($d = 1; $d <= 7; $d++): ?>
                                                <td>
                                                    <?php 
                                                    $isWeekend = ($d == 6 || $d == 7);
                                                    if ($isWeekend): ?>
                                                        <div class="text-center text-muted small">Выходной</div>
                                                    <?php else: ?>
                                                        <?php 
                                                        if (isset($grouped_schedule[$d][$time_key])) {
                                                            $time_data = $grouped_schedule[$d][$time_key];
                                                            $groups = $time_data['groups'];
                                                            $count = count($groups);
                                                            ?>
                                                            <div class="lesson-item <?= $count > 1 ? 'multiple-groups' : '' ?>">
                                                                <?php foreach ($groups as $index => $group): ?>
                                                                    <?php if ($index > 0): ?>
                                                                        <hr style="margin: 4px 0; border-color: #dee2e6;">
                                                                    <?php endif; ?>
                                                                    <div class="subject">
                                                                        <?= htmlspecialchars($group['subject_name'] ?? '—') ?>
                                                                        <?php if ($count > 1): ?>
                                                                            <span class="badge-group-count"><?= $index + 1 ?></span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                    <div class="subgroup">
                                                                        <i class="bi bi-layers"></i> <?= htmlspecialchars($group['subgroup_name'] ?? '') ?>
                                                                        <?php if ($group['class_name']): ?>
                                                                            (<?= htmlspecialchars($group['class_name']) ?>)
                                                                        <?php endif; ?>
                                                                    </div>
                                                                    <?php if ($group['room_name']): ?>
                                                                        <div class="room">
                                                                            <i class="bi bi-door-closed"></i> <?= htmlspecialchars($group['room_name']) ?>
                                                                        </div>
                                                                    <?php endif; ?>
                                                                    <?php if ($group['group_name']): ?>
                                                                        <div class="group-name">
                                                                            <i class="bi bi-people"></i> <?= htmlspecialchars($group['group_name']) ?>
                                                                        </div>
                                                                    <?php endif; ?>
                                                                    <?php if ($group['additional_info']): ?>
                                                                        <div class="additional-info">
                                                                            <i class="bi bi-info-circle"></i> <?= htmlspecialchars($group['additional_info']) ?>
                                                                        </div>
                                                                    <?php endif; ?>
                                                                <?php endforeach; ?>
                                                            </div>
                                                            <?php
                                                        } else { ?>
                                                            <div class="text-muted small text-center" style="padding: 8px 0;">—</div>
                                                        <?php } ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endfor; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                    
                                <?php else: ?>
                                    <?php 
                                    // Для ученика - собираем все времена
                                    $all_times = [];
                                    foreach ($grouped_schedule as $day => $lessons) {
                                        foreach ($lessons as $lesson) {
                                            $time_key = $lesson['start_time'] . '-' . $lesson['end_time'];
                                            if (!isset($all_times[$time_key])) {
                                                $all_times[$time_key] = [
                                                    'start' => $lesson['start_time'],
                                                    'end' => $lesson['end_time'],
                                                    'lesson_number' => $lesson['lesson_number']
                                                ];
                                            }
                                        }
                                    }
                                    uksort($all_times, function($a, $b) {
                                        return strcmp($a, $b);
                                    });
                                    ?>
                                    <?php foreach ($all_times as $time_key => $time_info): ?>
                                        <tr>
                                            <td class="time-cell">
                                                <div><?= substr($time_info['start'], 0, 5) ?></div>
                                                <div style="font-size: 0.7rem; color: #adb5bd;">-<?= substr($time_info['end'], 0, 5) ?></div>
                                                <?php if ($time_info['lesson_number']): ?>
                                                    <div class="small text-muted" style="font-size: 0.65rem;"><?= htmlspecialchars($time_info['lesson_number']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <?php for ($d = 1; $d <= 7; $d++): ?>
                                                <td>
                                                    <?php 
                                                    $isWeekend = ($d == 6 || $d == 7);
                                                    if ($isWeekend): ?>
                                                        <div class="text-center text-muted small">Выходной</div>
                                                    <?php else: ?>
                                                        <?php 
                                                        $found = false;
                                                        $hasConflict = hasConflict($d, $time_key);
                                                        $conflict = getConflict($d, $time_key);
                                                        
                                                        if (isset($grouped_schedule[$d])) {
                                                            foreach ($grouped_schedule[$d] as $lesson) {
                                                                $lesson_time_key = $lesson['start_time'] . '-' . $lesson['end_time'];
                                                                if ($lesson_time_key === $time_key) {
                                                                    $found = true;
                                                                    $isConflict = $hasConflict && $conflict;
                                                                    ?>
                                                                    <div class="lesson-item <?= $isConflict ? 'conflict' : '' ?> <?= $isConflict ? 'lesson-item-with-conflict' : '' ?>" 
                                                                         <?php if ($isConflict): ?>
                                                                         onclick="showConflictModal(<?= htmlspecialchars(json_encode($conflict)) ?>)"
                                                                         title="Кликните для просмотра конфликта"
                                                                         <?php endif; ?>>
                                                                        <div class="subject">
                                                                            <?= htmlspecialchars($lesson['subject_name'] ?? '—') ?>
                                                                            <?php if ($isConflict): ?>
                                                                                <span class="conflict-badge"><i class="bi bi-exclamation-triangle"></i> Конфликт</span>
                                                                            <?php endif; ?>
                                                                        </div>
                                                                        <div class="teacher">
                                                                            <i class="bi bi-person"></i> 
                                                                            <?= getTeacherFullNameFromRow($lesson) ?>
                                                                        </div>
                                                                        <?php if ($lesson['room_name']): ?>
                                                                            <div class="room">
                                                                                <i class="bi bi-door-closed"></i> <?= htmlspecialchars($lesson['room_name']) ?>
                                                                            </div>
                                                                        <?php endif; ?>
                                                                        <?php if ($lesson['group_name']): ?>
                                                                            <div class="group-name">
                                                                                <i class="bi bi-people"></i> <?= htmlspecialchars($lesson['group_name']) ?>
                                                                            </div>
                                                                        <?php endif; ?>
                                                                        <?php if ($lesson['additional_info']): ?>
                                                                            <div class="additional-info">
                                                                                <i class="bi bi-info-circle"></i> <?= htmlspecialchars($lesson['additional_info']) ?>
                                                                            </div>
                                                                        <?php endif; ?>
                                                                        <?php if ($isConflict && $conflict): ?>
                                                                            <div class="small text-danger mt-1">
                                                                                <i class="bi bi-exclamation-triangle"></i> 
                                                                                Конфликт: еще <?= count($conflict['lessons']) - 1 ?> урок(а)
                                                                            </div>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                    <?php
                                                                }
                                                            }
                                                        }
                                                        if (!$found): ?>
                                                            <div class="text-muted small text-center" style="padding: 8px 0;">—</div>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endfor; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php elseif ($id > 0 && !empty($person_info) && empty($schedule_data)): ?>
                <div class="no-results">
                    <div class="icon">
                        <i class="bi bi-calendar-x"></i>
                    </div>
                    <h5 class="mt-3 text-muted">Расписание не найдено</h5>
                    <p class="text-muted small">
                        <?php if ($type === 'teacher'): ?>
                            Для этого учителя пока нет назначенных уроков
                        <?php elseif ($type === 'student'): ?>
                            Для этого ученика пока нет расписания (возможно, ученик не добавлен ни в одну группу)
                        <?php endif; ?>
                    </p>
                </div>
            <?php else: ?>
                <div class="no-results">
                    <div class="icon">
                        <i class="bi bi-search"></i>
                    </div>
                    <h5 class="mt-3 text-muted">Выберите учителя или ученика</h5>
                    <p class="text-muted small">Выберите тип и конкретного человека для просмотра расписания</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Конфликт -->
    <!-- ============================================ -->
    <div class="modal fade conflict-modal" id="conflictModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-exclamation-triangle text-danger"></i> Конфликт в расписании</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="conflictModalBody">
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle"></i> 
                        Ученик назначен на несколько уроков в одно и то же время
                    </div>
                    <div id="conflictDetails"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            'use strict';

            // ============ Toast System ============
            function showToast(message, type) {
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
            }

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

            // ============ Type Select Change ============
            const typeSelect = document.getElementById('typeSelect');
            const personSelect = document.getElementById('personSelect');

            const teachersData = <?= json_encode($teachers) ?>;
            const studentsData = <?= json_encode($students) ?>;

            function updatePersonSelect(type) {
                personSelect.innerHTML = '<option value="0">-- Выберите --</option>';
                
                let data = [];
                
                if (type === 'teacher') {
                    data = teachersData;
                } else if (type === 'student') {
                    data = studentsData;
                }
                
                data.forEach(function(item) {
                    const option = document.createElement('option');
                    option.value = item.id;
                    let label = '';
                    if (type === 'teacher') {
                        label = item.last_name + ' ' + item.first_name + (item.patronymic ? ' ' + item.patronymic : '');
                    } else if (type === 'student') {
                        label = item.last_name + ' ' + item.first_name + (item.patronymic ? ' ' + item.patronymic : '');
                        if (item.class_number) {
                            label += ' (' + item.class_number + ' кл.)';
                        }
                    }
                    option.textContent = label;
                    if (item.id == <?= $id ?>) {
                        option.selected = true;
                    }
                    personSelect.appendChild(option);
                });
            }

            typeSelect.addEventListener('change', function() {
                updatePersonSelect(this.value);
            });

            updatePersonSelect(typeSelect.value);

            // ============ Conflict Modal ============
            window.showConflictModal = function(conflictData) {
                const modal = new bootstrap.Modal(document.getElementById('conflictModal'));
                const container = document.getElementById('conflictDetails');
                
                const dayNames = ['', 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
                const dayName = dayNames[conflictData.day_of_week] || conflictData.day_of_week;
                
                let html = `
                    <div class="mb-3">
                        <strong><i class="bi bi-clock"></i> ${dayName}, ${conflictData.time}</strong>
                    </div>
                    <div class="alert alert-warning small">
                        <i class="bi bi-info-circle"></i> 
                        Ученик одновременно назначен на <strong>${conflictData.lessons.length}</strong> урока:
                    </div>
                `;
                
                conflictData.lessons.forEach(function(lesson, index) {
                    const isFirst = index === 0;
                    const teacherName = lesson.teacher_last_name + ' ' + lesson.teacher_first_name + (lesson.teacher_patronymic ? ' ' + lesson.teacher_patronymic : '');
                    
                    html += `
                        <div class="conflict-item">
                            <div class="lesson-detail ${isFirst ? '' : 'conflict-highlight'}">
                                <div class="fw-bold">${isFirst ? '✅ Основной урок' : '⚠️ Конфликтующий урок'}</div>
                                <div><strong>Предмет:</strong> ${lesson.subject_name || '—'}</div>
                                <div><strong>Учитель:</strong> ${teacherName || '—'}</div>
                                <div><strong>Кабинет:</strong> ${lesson.room_name || '—'}</div>
                                <div><strong>Подгруппа:</strong> ${lesson.subgroup_name || '—'}</div>
                                <div><strong>Группа:</strong> ${lesson.group_name || '—'}</div>
                                ${lesson.additional_info ? `<div><strong>Доп. инфо:</strong> ${lesson.additional_info}</div>` : ''}
                                ${lesson.class_name ? `<div><strong>Класс:</strong> ${lesson.class_name}</div>` : ''}
                            </div>
                        </div>
                    `;
                });
                
                container.innerHTML = html;
                modal.show();
            };

        })();
    </script>
</body>
</html>