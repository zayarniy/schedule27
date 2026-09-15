<?php
// public_schedule.php - Публичный просмотр расписания ученика (без авторизации)

require_once 'config.php';
require_once 'db.php';

$db = Database::getInstance();

// ============================================
// AJAX: поиск учеников
// ============================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search_students') {
    header('Content-Type: application/json; charset=utf-8');

    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    $cls = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;

    $sql = "
        SELECT s.id, s.last_name, s.first_name, s.patronymic,
               s.class_number, s.class_id, c.name AS class_name
        FROM students s
        LEFT JOIN classes c ON s.class_id = c.id
        WHERE 1=1
    ";
    $params = [];

    if ($q !== '') {
        $sql .= " AND (s.last_name LIKE :search OR s.first_name LIKE :search OR s.patronymic LIKE :search)";
        $params['search'] = '%' . $q . '%';
    }
    if ($cls > 0) {
        $sql .= " AND s.class_id = :class_id";
        $params['class_id'] = $cls;
    }

    $sql .= " ORDER BY s.last_name, s.first_name LIMIT 50";

    $students = $db->fetchAll($sql, $params);

    $result = [];
    foreach ($students as $s) {
        $name = trim(($s['last_name'] ?? '') . ' ' . ($s['first_name'] ?? '') . ' ' . ($s['patronymic'] ?? ''));

        // Подсветка
        if ($q !== '') {
            $name = preg_replace(
                '/(' . preg_quote($q, '/') . ')/iu',
                '<span class="highlight">$1</span>',
                htmlspecialchars($name)
            );
        } else {
            $name = htmlspecialchars($name);
        }

        $result[] = [
            'id' => $s['id'],
            'name_html' => $name,
            'class_number' => htmlspecialchars($s['class_number']),
        ];
    }

    echo json_encode(['success' => true, 'students' => $result]);
    exit;
}

// ============================================
// Параметры запроса
// ============================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterClass = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;
$studentId = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;

// ============================================
// Список классов для фильтра
// ============================================
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");

// ============================================
// Поиск учеников
// ============================================
$foundStudents = [];

if ($search !== '' || $filterClass > 0) {
    $sql = "
        SELECT s.id, s.last_name, s.first_name, s.patronymic,
               s.class_number, s.class_id, c.name AS class_name
        FROM students s
        LEFT JOIN classes c ON s.class_id = c.id
        WHERE 1=1
    ";
    $params = [];

    if ($search !== '') {
        $sql .= " AND (s.last_name LIKE :search OR s.first_name LIKE :search OR s.patronymic LIKE :search)";
        $params['search'] = '%' . $search . '%';
    }

    if ($filterClass > 0) {
        $sql .= " AND s.class_id = :class_id";
        $params['class_id'] = $filterClass;
    }

    $sql .= " ORDER BY s.last_name, s.first_name LIMIT 50";

    $foundStudents = $db->fetchAll($sql, $params);
}

// ============================================
// Данные выбранного ученика
// ============================================
$student = null;
$schedule_data = [];
$grouped_schedule = [];
$conflicts = [];

$days_of_week = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

if ($studentId > 0) {
    $student = $db->fetchOne("
        SELECT s.id, s.last_name, s.first_name, s.patronymic,
               s.class_number, s.class_id, c.name AS class_name
        FROM students s
        LEFT JOIN classes c ON s.class_id = c.id
        WHERE s.id = :id
    ", ['id' => $studentId]);

    if ($student) {
        // Подгруппы класса ученика
        $subgroups = $db->fetchAll(
            "SELECT id FROM subgroups WHERE class_id = :class_id",
            ['class_id' => $student['class_id']]
        );
        $subgroup_ids = array_column($subgroups, 'id');

        if (!empty($subgroup_ids)) {
            $placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));

            // Все занятия в подгруппах класса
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

            // Группы ученика
            $student_groups = $db->fetchAll(
                "SELECT group_id FROM student_group_members WHERE student_id = :student_id",
                ['student_id' => $studentId]
            );
            $student_group_ids = array_column($student_groups, 'group_id');

            // Оставляем только занятия групп ученика
            foreach ($all_lessons as $lesson) {
                if ($lesson['group_id'] && in_array($lesson['group_id'], $student_group_ids)) {
                    $schedule_data[] = $lesson;
                }
            }

            // Группировка по дням
            foreach ($schedule_data as $row) {
                $day = $row['day_of_week'];
                if (!isset($grouped_schedule[$day])) {
                    $grouped_schedule[$day] = [];
                }
                $grouped_schedule[$day][] = $row;
            }

            foreach ($grouped_schedule as $day => &$lessons) {
                usort($lessons, function ($a, $b) {
                    return strcmp($a['start_time'], $b['start_time']);
                });
            }
            unset($lessons);

            // Конфликты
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

// ============================================
// Вспомогательные функции
// ============================================
function getTeacherFullNameFromRow($row)
{
    $name = $row['teacher_last_name'] ?? '';
    if (!empty($row['teacher_first_name'])) $name .= ' ' . $row['teacher_first_name'];
    if (!empty($row['teacher_patronymic'])) $name .= ' ' . $row['teacher_patronymic'];
    return trim($name) ?: '—';
}

function hasConflict($day, $time_key, $conflicts)
{
    foreach ($conflicts as $c) {
        if ($c['day_of_week'] == $day && $c['time'] == $time_key) return true;
    }
    return false;
}

function getConflict($day, $time_key, $conflicts)
{
    foreach ($conflicts as $c) {
        if ($c['day_of_week'] == $day && $c['time'] == $time_key) return $c;
    }
    return null;
}

function getStudentFullName($s)
{
    return trim(($s['last_name'] ?? '') . ' ' . ($s['first_name'] ?? '') . ' ' . ($s['patronymic'] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Расписание ученика — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root { --primary-color: #0d6efd; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f8f9fa;
            min-height: 100vh;
        }

        .page-header {
            background: linear-gradient(135deg, #0d6efd 0%, #0a58ca 100%);
            color: #fff;
            padding: 40px 20px;
            margin-bottom: 30px;
            box-shadow: 0 4px 20px rgba(13,110,253,.15);
        }
        .page-header h1 { font-weight: 700; font-size: 1.8rem; margin: 0; }
        .page-header p { margin: 8px 0 0; opacity: .9; }

        .search-panel {
            background: #fff;
            border-radius: 16px;
            padding: 24px;
            margin-bottom: 24px;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }

        .student-results {
            background: #fff;
            border-radius: 16px;
            margin-bottom: 24px;
            overflow: hidden;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
            max-height: 380px;
            overflow-y: auto;
        }
        .student-results .student-item {
            padding: 12px 20px;
            border-bottom: 1px solid #f1f1f1;
            cursor: pointer;
            transition: all .15s;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .student-results .student-item:last-child { border-bottom: none; }
        .student-results .student-item:hover {
            background: #f0f7ff;
            transform: translateX(2px);
        }
        .student-results .student-item .name {
            font-weight: 500;
            color: #212529;
        }
        .student-results .student-item .class-badge {
            background: #e3f2fd;
            color: #0d6efd;
            padding: 3px 12px;
            border-radius: 20px;
            font-size: .8rem;
            font-weight: 600;
            white-space: nowrap;
        }
        .student-results .student-item.active {
            background: #e7f1ff;
            border-left: 4px solid #0d6efd;
        }

        .info-card {
            background: #fff;
            border-radius: 16px;
            padding: 20px 24px;
            margin-bottom: 20px;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .info-card .student-name {
            font-size: 1.3rem;
            font-weight: 700;
            color: #212529;
        }
        .info-card .student-class {
            display: inline-block;
            background: #0d6efd;
            color: #fff;
            padding: 4px 14px;
            border-radius: 20px;
            font-size: .85rem;
            font-weight: 600;
            margin-left: 10px;
            vertical-align: middle;
        }

        /* ==== Schedule Grid ==== */
        .schedule-grid {
            background: #fff;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }
        .schedule-grid table {
            width: 100%;
            min-width: 900px;
            border-collapse: separate;
            border-spacing: 0;
            margin: 0;
        }
        .schedule-grid th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: .85rem;
            border-bottom: 2px solid #dee2e6;
            text-align: center;
            padding: 12px 8px;
            position: sticky;
            top: 0;
            z-index: 5;
            color: #495057;
        }
        .schedule-grid th.weekend {
            background: #f1f3f5;
            color: #adb5bd;
        }
        .schedule-grid th .day-lessons {
            font-weight: 400;
            font-size: .7rem;
            color: #6c757d;
            display: block;
            margin-top: 2px;
        }
        .schedule-grid td {
            padding: 6px;
            vertical-align: top;
            border-right: 1px solid #dee2e6;
            border-bottom: 1px solid #dee2e6;
            height: 1px;
        }
        .schedule-grid td:last-child { border-right: none; }
        .schedule-grid tr:last-child td { border-bottom: none; }
        .schedule-grid .time-cell {
            background: #f8f9fa;
            font-weight: 600;
            font-size: .8rem;
            color: #495057;
            white-space: nowrap;
            text-align: center;
            padding: 10px 8px;
            min-width: 90px;
            width: 90px;
            position: sticky;
            left: 0;
            z-index: 3;
        }
        .schedule-grid .time-cell .time-end {
            font-size: .7rem;
            color: #adb5bd;
            font-weight: 400;
        }
        .schedule-grid .time-cell .lesson-num {
            font-size: .65rem;
            color: #6c757d;
            font-weight: 400;
            margin-top: 2px;
        }
        .schedule-grid td.weekend-cell {
            background: #f8f9fa;
        }
        .schedule-grid .weekend-label {
            text-align: center;
            color: #ced4da;
            font-size: .75rem;
            padding: 20px 0;
        }

        .lesson-item {
            background: #f0f7ff;
            border-radius: 8px;
            padding: 8px 10px;
            border-left: 4px solid #0d6efd;
            font-size: .82rem;
            line-height: 1.35;
            cursor: default;
            transition: all .15s;
            margin-bottom: 4px;
        }
        .lesson-item:last-child { margin-bottom: 0; }
        .lesson-item:hover {
            box-shadow: 0 2px 8px rgba(13,110,253,.15);
        }
        .lesson-item .subject {
            font-weight: 700;
            color: #0a58ca;
            font-size: .88rem;
            margin-bottom: 3px;
        }
        .lesson-item .teacher {
            font-size: .75rem;
            color: #495057;
        }
        .lesson-item .room {
            font-size: .75rem;
            color: #6c757d;
        }        
        .lesson-item .additional-info {
            font-size: .7rem;
            color: #dc3545;
        }

        .lesson-item.conflict {
            background: #fff5f5;
            border-left-color: #dc3545;
            cursor: pointer;
            animation: pulse-red 2s infinite;
        }
        .lesson-item.conflict .subject { color: #dc3545; }
        .lesson-item.conflict .conflict-badge {
            display: inline-block;
            font-size: .6rem;
            background: #dc3545;
            color: #fff;
            padding: 1px 6px;
            border-radius: 10px;
            margin-left: 4px;
            vertical-align: middle;
        }

        @keyframes pulse-red {
            0%, 100% { opacity: 1; }
            50% { opacity: .75; }
        }

        .empty-slot {
            text-align: center;
            color: #dee2e6;
            font-size: .8rem;
            padding: 14px 0;
        }

        .no-schedule {
            background: #fff;
            border-radius: 16px;
            padding: 60px 20px;
            text-align: center;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }
        .no-schedule .icon {
            font-size: 4rem;
            color: #dee2e6;
        }

        .btn-pdf {
            background: #dc3545;
            color: #fff;
            border: none;
            font-weight: 600;
        }
        .btn-pdf:hover {
            background: #bb2d3b;
            color: #fff;
        }

        /* Print styles */
        @media print {
            body { background: #fff; }
            .no-print { display: none !important; }
            .page-header { display: none; }
            .info-card {
                box-shadow: none;
                border: 1px solid #dee2e6;
                margin-bottom: 12px;
            }
            .schedule-grid {
                box-shadow: none;
                border: 1px solid #dee2e6;
            }
            .schedule-grid th {
                background: #f8f9fa !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .schedule-grid .time-cell {
                background: #f8f9fa !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .lesson-item {
                background: #f0f7ff !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                page-break-inside: avoid;
            }
            .lesson-item.conflict {
                background: #fff5f5 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            @page { size: A4 landscape; margin: 10mm; }
        }

        @media (max-width: 768px) {
            .page-header { padding: 24px 16px; }
            .page-header h1 { font-size: 1.4rem; }
            .search-panel { padding: 16px; }
            .info-card { padding: 16px; }
            .info-card .student-name { font-size: 1.1rem; }
        }

        .highlight {
            background: #fff3cd;
            padding: 0 2px;
            border-radius: 2px;
        }
    </style>
</head>
<body>

<!-- Header -->
<header class="page-header">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h1><i class="bi bi-calendar3"></i> Расписание ученика</h1>
                <p>Найдите себя в списке, чтобы посмотреть расписание</p>
            </div>
            <a href="dashboard.html" class="btn btn-light no-print d-none">
                <i class="bi bi-arrow-left"></i> На главную
            </a>
        </div>
    </div>
</header>

<div class="container pb-5">

    <!-- Search Panel -->
    <div class="search-panel no-print">
        <div  class="row g-3 align-items-end" id="searchForm">
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold text-muted">
                    <i class="bi bi-person-search"></i> Поиск по фамилии
                </label>
                <div class="position-relative">
                    <i class="bi bi-search position-absolute" style="left:14px;top:50%;transform:translateY(-50%);color:#adb5bd;"></i>
                    <input type="text"
                           class="form-control form-control-lg"
                           name="search"
                           id="searchInput"
                           style="padding-left:42px;"
                           placeholder="Начните вводить фамилию..."
                           value="<?= htmlspecialchars($search) ?>"
                           autocomplete="off">
                </div>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold text-muted">
                    <i class="bi bi-building"></i> Класс
                </label>
                <select class="form-select form-select-lg" name="class_id" id="classSelect">
                    <option value="0">Все классы</option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $filterClass == $c['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['class_number']) ?> класс
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-lg flex-grow-1">
                    <i class="bi bi-search"></i> Найти
                </button>
                <?php if ($search !== '' || $filterClass > 0 || $studentId > 0): ?>
                    <a href="public_schedule.php" class="btn btn-outline-secondary btn-lg" title="Сбросить">
                        <i class="bi bi-x-circle"></i>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Results -->
    <?php if (($search !== '' || $filterClass > 0) && empty($foundStudents)): ?>
        <div class="alert alert-warning no-print">
            <i class="bi bi-exclamation-triangle"></i>
            Ученики не найдены. Попробуйте изменить параметры поиска.
        </div>
    <?php endif; ?>

        <div class="student-results no-print" id="studentResults" style="display:none;">
        <div class="px-3 py-2 border-bottom bg-light">
            <small class="text-muted" id="resultsInfo"></small>
        </div>
        <div id="resultsList"></div>
    </div>
    

    <!-- Student Schedule -->
    <?php if ($student): ?>

        <!-- Info card -->
        <div class="info-card">
            <div>
                <span class="student-name">
                    <i class="bi bi-person-circle text-primary"></i>
                    <?= htmlspecialchars(getStudentFullName($student)) ?>
                </span>
                <span class="student-class">
                    <?= htmlspecialchars($student['class_number']) ?> класс
                </span>
                <?php if (!empty($conflicts)): ?>
                    <span class="badge bg-danger ms-2">
                        <i class="bi bi-exclamation-triangle"></i>
                        <?= count($conflicts) ?> конфликт<?= count($conflicts) > 1 ? 'ов' : '' ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="d-flex align-items-center gap-3">
                <span class="text-muted small">
                    <i class="bi bi-clock"></i> Уроков: <strong><?= count($schedule_data) ?></strong>
                </span>
                <?php if (!empty($schedule_data)): ?>
                    <button type="button" class="btn btn-pdf no-print" id="savePdfBtn">
                        <i class="bi bi-file-earmark-pdf"></i> Сохранить в PDF
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- Schedule grid -->
        <?php if (!empty($schedule_data)): ?>
            <?php
            // Собираем все времена
            $all_times = [];
            foreach ($grouped_schedule as $day => $lessons) {
                foreach ($lessons as $lesson) {
                    $tk = $lesson['start_time'] . '-' . $lesson['end_time'];
                    if (!isset($all_times[$tk])) {
                        $all_times[$tk] = [
                            'start' => $lesson['start_time'],
                            'end' => $lesson['end_time'],
                            'lesson_number' => $lesson['lesson_number']
                        ];
                    }
                }
            }
            uksort($all_times, function ($a, $b) { return strcmp($a, $b); });
            ?>

            <div class="schedule-grid" id="scheduleGrid">
                <div class="table-responsive">
                    <table class="table table-bordered mb-0">
                        <thead>
                            <tr>
                                <th style="min-width:90px;width:90px;">
                                    <i class="bi bi-clock"></i> Время
                                </th>
                                <?php for ($d = 1; $d <= 6; $d++): ?>
                                    <?php
                                    $isWeekend = ($d == 6);
                                    $cnt = isset($grouped_schedule[$d]) ? count($grouped_schedule[$d]) : 0;
                                    ?>
                                    <th class="<?= $isWeekend ? 'weekend' : '' ?>" style="min-width:150px;">
                                        <?= $days_of_week[$d] ?>
                                        <?php if (!$isWeekend): ?>
                                            <span class="day-lessons">
                                                <?= $cnt ?> урок<?= ($cnt % 10 == 1 && $cnt % 100 != 11) ? '' : (($cnt % 10 >= 2 && $cnt % 10 <= 4 && ($cnt % 100 < 10 || $cnt % 100 >= 20)) ? 'а' : 'ов') ?>
                                            </span>
                                        <?php endif; ?>
                                    </th>
                                <?php endfor; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($all_times as $time_key => $time_info): ?>
                                <tr>
                                    <td class="time-cell">
                                        <div><?= substr($time_info['start'], 0, 5) ?></div>
                                        <div class="time-end">– <?= substr($time_info['end'], 0, 5) ?></div>
                                        <?php if (!empty($time_info['lesson_number'])): ?>
                                            <div class="lesson-num"><?= htmlspecialchars($time_info['lesson_number']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <?php for ($d = 1; $d <= 6; $d++): ?>
                                        <?php $isWeekend = ($d == 6); ?>
                                        <td class="<?= $isWeekend ? 'weekend-cell' : '' ?>">
                                            <?php if ($isWeekend): ?>
                                                <div class="weekend-label">—</div>
                                            <?php else: ?>
                                                <?php
                                                $found = false;
                                                $hasConf = hasConflict($d, $time_key, $conflicts);
                                                $conf = getConflict($d, $time_key, $conflicts);

                                                if (isset($grouped_schedule[$d])) {
                                                    foreach ($grouped_schedule[$d] as $lesson) {
                                                        $ltk = $lesson['start_time'] . '-' . $lesson['end_time'];
                                                        if ($ltk === $time_key) {
                                                            $found = true;
                                                            $isConflict = $hasConf && $conf;
                                                            ?>
                                                            <div class="lesson-item <?= $isConflict ? 'conflict' : '' ?>"
                                                                 <?php if ($isConflict): ?>
                                                                    onclick='showConflictModal(<?= json_encode($conf, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                                                    title="Кликните для просмотра конфликта"
                                                                 <?php endif; ?>>
                                                                <div class="subject">
                                                                    <?= htmlspecialchars($lesson['subject_name'] ?? '—') ?>
                                                                    <?php if ($isConflict): ?>
                                                                        <span class="conflict-badge">конфликт</span>
                                                                    <?php endif; ?>
                                                                </div>
                                                                <div class="teacher">
                                                                    <i class="bi bi-person"></i>
                                                                    <?= htmlspecialchars(getTeacherFullNameFromRow($lesson)) ?>
                                                                </div>
                                                                <?php if ($lesson['room_name']): ?>
                                                                    <div class="room">
                                                                        <i class="bi bi-door-closed"></i>
                                                                        <?= htmlspecialchars($lesson['room_name']) ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                                <?php if ($lesson['additional_info']): ?>
                                                                    <div class="additional-info">
                                                                        <i class="bi bi-info-circle"></i>
                                                                        <?= htmlspecialchars($lesson['additional_info']) ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <?php
                                                        }
                                                    }
                                                }
                                                if (!$found): ?>
                                                    <div class="empty-slot">—</div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                    <?php endfor; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php else: ?>
            <div class="no-schedule">
                <div class="icon"><i class="bi bi-calendar-x"></i></div>
                <h5 class="mt-3 text-muted">Расписание не найдено</h5>
                <p class="text-muted small">
                    Для этого ученика пока нет расписания.<br>
                    Возможно, ученик не добавлен ни в одну группу, или расписание ещё не составлено.
                </p>
            </div>
        <?php endif; ?>

    <?php elseif ($studentId > 0): ?>
        <div class="alert alert-warning">
            <i class="bi bi-exclamation-triangle"></i>
            Ученик не найден.
        </div>
    <?php elseif ($search === '' && $filterClass == 0): ?>
        <div class="no-schedule">
            <div class="icon"><i class="bi bi-person-search"></i></div>
            <h5 class="mt-3 text-muted">Начните поиск</h5>
            <p class="text-muted small">
                Введите фамилию ученика в поле поиска или выберите класс,<br>
                затем выберите себя из списка
            </p>
        </div>
    <?php endif; ?>

</div>

<!-- Conflict modal -->
<div class="modal fade" id="conflictModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title">
                    <i class="bi bi-exclamation-triangle"></i> Конфликт в расписании
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="conflictModalBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
(function () {
    'use strict';

    // ============================================
// AJAX поиск учеников (без перезагрузки страницы)
// ============================================
const searchInput = document.getElementById('searchInput');
const classSelect = document.getElementById('classSelect');
const studentResults = document.getElementById('studentResults');
const resultsList = document.getElementById('resultsList');
const resultsInfo = document.getElementById('resultsInfo');
let searchTimer = null;

function renderStudents(students, query) {
    if (!studentResults || !resultsList || !resultsInfo) return;

    if (students.length === 0) {
        studentResults.style.display = 'block';
        resultsList.innerHTML = `
            <div class="px-3 py-4 text-center text-muted">
                <i class="bi bi-search"></i> Ничего не найдено
            </div>
        `;
        resultsInfo.innerHTML = 'Найдено: <strong>0</strong>';
        return;
    }

    resultsInfo.innerHTML = 'Найдено: <strong>' + students.length + '</strong>'
        + (students.length >= 50 ? ' (показаны первые 50 — уточните запрос)' : '');

    let html = '';
    students.forEach(function (s) {
        const url = '?student_id=' + s.id
            + '&search=' + encodeURIComponent(query)
            + '&class_id=' + (classSelect ? classSelect.value : 0);

        html += `
            <a href="${url}" class="student-item text-decoration-none">
                <span class="name">${s.name_html}</span>
                <span class="class-badge">
                    <i class="bi bi-building"></i> ${s.class_number} класс
                </span>
            </a>
        `;
    });

    resultsList.innerHTML = html;
    studentResults.style.display = 'block';
}

function searchStudents() {
    if (!searchInput) return;

    const q = searchInput.value.trim();
    const cls = classSelect ? classSelect.value : 0;

    if (q === '' && cls === '0') {
        if (studentResults) studentResults.style.display = 'none';
        return;
    }

    const url = '?ajax=search_students'
        + '&q=' + encodeURIComponent(q)
        + '&class_id=' + cls;

    fetch(url)
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.success) {
                renderStudents(data.students, q);
            }
        })
        .catch(function (err) {
            console.error('Ошибка поиска:', err);
        });
}

if (searchInput) {
    // Ввод — поиск с задержкой 300 мс
    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(searchStudents, 300);
    });

    // Enter — сразу открыть первого найденного ученика
    searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(searchTimer);

            const firstLink = resultsList ? resultsList.querySelector('.student-item') : null;
            if (firstLink) {
                window.location.href = firstLink.getAttribute('href');
            } else {
                searchStudents();
            }
        }
    });

    // Поле остаётся в фокусе всегда — никаких reload'ов
}

if (classSelect) {
    classSelect.addEventListener('change', function () {
        clearTimeout(searchTimer);
        searchStudents();
    });
}

// Инициализация — если на странице уже есть search или class, подгружаем список
document.addEventListener('DOMContentLoaded', function () {
    if (searchInput) {
        const hasQuery = searchInput.value.trim() !== '' ||
                         (classSelect && classSelect.value !== '0');
        if (hasQuery) {
            searchStudents();
        }
        // Фокус возвращаем в любом случае, если пользователь что-то ввёл
        if (searchInput.value.trim() !== '') {
            searchInput.focus();
            const len = searchInput.value.length;
            searchInput.setSelectionRange(len, len);
        }
    }
});

    // ============ PDF export ============
    const savePdfBtn = document.getElementById('savePdfBtn');
    if (savePdfBtn) {
        savePdfBtn.addEventListener('click', function () {
            const btn = this;
            const originalHtml = btn.innerHTML;

            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Генерация...';

            // Получаем имя ученика для названия файла
            const nameEl = document.querySelector('.info-card .student-name');
            let fileName = 'schedule';
            if (nameEl) {
                fileName = nameEl.textContent.trim()
                    .replace(/[^\p{L}\p{N}\s\-]/gu, '')
                    .replace(/\s+/g, '_');
            }

            // Создаём контейнер для PDF
            const element = document.getElementById('scheduleGrid').cloneNode(true);
            const wrapper = document.createElement('div');
            wrapper.style.padding = '10px';
            wrapper.style.background = '#fff';

            // Заголовок
            const header = document.createElement('div');
            header.style.marginBottom = '16px';
            header.style.textAlign = 'center';
            header.innerHTML = `
                <h2 style="margin:0;font-family:'Segoe UI',sans-serif;color:#0d6efd;font-size:20px;">
                    Расписание ученика
                </h2>
                <p style="margin:6px 0 0;font-family:'Segoe UI',sans-serif;color:#495057;font-size:14px;">
                    ${nameEl ? nameEl.textContent.trim() : ''}
                    ${document.querySelector('.student-class') ? ' — ' + document.querySelector('.student-class').textContent.trim() : ''}
                </p>
                <p style="margin:2px 0 0;font-family:'Segoe UI',sans-serif;color:#adb5bd;font-size:11px;">
                    Сформировано: ${new Date().toLocaleString('ru-RU')}
                </p>
            `;
            wrapper.appendChild(header);
            wrapper.appendChild(element);

            const options = {
                margin: [5, 5, 5, 5],
                filename: fileName + '.pdf',
                image: { type: 'jpeg', quality: 0.98 },
                html2canvas: { scale: 2, useCORS: true, backgroundColor: '#ffffff' },
                jsPDF: { unit: 'mm', format: 'a4', orientation: 'landscape' }
            };

            html2pdf().set(options).from(wrapper).save().then(function () {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }).catch(function (err) {
                console.error(err);
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                alert('Не удалось создать PDF. Попробуйте ещё раз.');
            });
        });
    }

    // ============ Conflict modal ============
    window.showConflictModal = function (conflictData) {
        const dayNames = ['', 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
        const dayName = dayNames[conflictData.day_of_week] || conflictData.day_of_week;

        let html = `
            <div class="alert alert-danger mb-3">
                <i class="bi bi-exclamation-triangle"></i>
                <strong>${dayName}, ${conflictData.time}</strong><br>
                Ученик одновременно назначен на <strong>${conflictData.lessons.length}</strong> урока(ов)
            </div>
        `;

        conflictData.lessons.forEach(function (lesson, index) {
            const isFirst = index === 0;
            const teacherName = [lesson.teacher_last_name, lesson.teacher_first_name, lesson.teacher_patronymic]
                .filter(Boolean).join(' ');

            html += `
                <div class="border-start border-4 ${isFirst ? 'border-primary' : 'border-danger'} ps-3 py-2 mb-2 bg-light rounded">
                    <div class="fw-bold ${isFirst ? 'text-primary' : 'text-danger'} mb-1">
                        ${isFirst ? '✅ Основной урок' : '⚠️ Конфликтующий урок'}
                    </div>
                    <div><strong>Предмет:</strong> ${lesson.subject_name || '—'}</div>
                    <div><strong>Учитель:</strong> ${teacherName || '—'}</div>
                    <div><strong>Кабинет:</strong> ${lesson.room_name || '—'}</div>
                    <div><strong>Подгруппа:</strong> ${lesson.subgroup_name || '—'}</div>
                    <div><strong>Группа:</strong> ${lesson.group_name || '—'}</div>
                    ${lesson.additional_info ? `<div><strong>Доп. инфо:</strong> ${lesson.additional_info}</div>` : ''}
                </div>
            `;
        });

        document.getElementById('conflictModalBody').innerHTML = html;
        new bootstrap.Modal(document.getElementById('conflictModal')).show();
    };

})();
</script>
</body>
</html>