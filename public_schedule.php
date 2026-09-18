<?php
// public_schedule.php - Публичный просмотр расписания ученика (без авторизации)

require_once 'config.php';
require_once 'db.php';

$db = Database::getInstance();

// ============================================
// Параметры запроса
// ============================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$studentId = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;

// ============================================
// Поиск ученика
// ============================================
$searchStatus = 'idle'; // idle | not_found | ambiguous | found
$foundStudents = [];
$student = null;

if ($studentId > 0) {
    // Если пришёл прямой ID — берём его
    $student = $db->fetchOne("
        SELECT s.id, s.last_name, s.first_name, s.patronymic,
               s.class_number, s.class_id, c.name AS class_name
        FROM students s
        LEFT JOIN classes c ON s.class_id = c.id
        WHERE s.id = :id
    ", ['id' => $studentId]);

    if ($student) {
        $searchStatus = 'found';
    } else {
        $searchStatus = 'not_found';
    }
} elseif ($search !== '') {
    // Ищем по ФИО
    $sql = "
        SELECT s.id, s.last_name, s.first_name, s.patronymic,
               s.class_number, s.class_id, c.name AS class_name
        FROM students s
        LEFT JOIN classes c ON s.class_id = c.id
        WHERE (s.last_name LIKE :search
            OR s.first_name LIKE :search
            OR s.patronymic LIKE :search)
        ORDER BY s.last_name, s.first_name
        LIMIT 100
    ";
    $foundStudents = $db->fetchAll($sql, ['search' => '%' . $search . '%']);

    if (count($foundStudents) === 0) {
        $searchStatus = 'not_found';
    } elseif (count($foundStudents) === 1) {
        $student = $foundStudents[0];
        $searchStatus = 'found';
    } else {
        // Проверим — может быть точное совпадение по фамилии?
        // Тогда тоже просим уточнить имя
        $searchStatus = 'ambiguous';
    }
}

// ============================================
// Расписание выбранного ученика
// ============================================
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

// ============================================
// Текущее время и урок
// ============================================
date_default_timezone_set('Europe/Moscow'); // поставьте свой часовой пояс

$now = new DateTime();
$currentDayOfWeek = (int)$now->format('N'); // 1=Пн ... 7=Вс
$currentTime = $now->format('H:i:s');

if ($student) {
    $subgroups = $db->fetchAll(
        "SELECT id FROM subgroups WHERE class_id = :class_id",
        ['class_id' => $student['class_id']]
    );
    $subgroup_ids = array_column($subgroups, 'id');

    if (!empty($subgroup_ids)) {
        $placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));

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

        $student_groups = $db->fetchAll(
            "SELECT group_id FROM student_group_members WHERE student_id = :student_id",
            ['student_id' => $student['id']]
        );
        $student_group_ids = array_column($student_groups, 'group_id');

        foreach ($all_lessons as $lesson) {
            if ($lesson['group_id'] && in_array($lesson['group_id'], $student_group_ids)) {
                $schedule_data[] = $lesson;
            }
        }

        // Обед
        $lunchLessons = $db->fetchAll("
            SELECT
                NULL AS schedule_id, NULL AS additional_info,
                lt.day_of_week, lt.lesson_number, lt.start_time, lt.end_time,
                lt.description AS lesson_description,
                NULL AS subject_name, NULL AS room_name, NULL AS subgroup_name,
                NULL AS class_number, NULL AS class_name,
                NULL AS group_name, NULL AS group_id,
                NULL AS teacher_last_name, NULL AS teacher_first_name, NULL AS teacher_patronymic
            FROM lesson_templates lt
            WHERE lt.lesson_number = 'Обед'
              AND lt.name = (
                  SELECT lt2.name
                  FROM lesson_templates lt2
                  JOIN schedule s ON s.template_id = lt2.id
                  JOIN subgroups sg ON s.subgroup_id = sg.id
                  WHERE sg.class_id = :class_id
                  LIMIT 1
              )
            ORDER BY lt.day_of_week, lt.start_time
        ", ['class_id' => $student['class_id']]);

        foreach ($lunchLessons as $lunch) {
            $schedule_data[] = $lunch;
        }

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

        // ============================================
        // Определяем текущий урок
        // ============================================
        $currentLessonKey = null; // "day_time" текущего урока, например "1_09:00:00-09:45:00"

        if (!empty($schedule_data)) {
            foreach ($schedule_data as $lesson) {
                $day = (int)$lesson['day_of_week'];
                $start = $lesson['start_time'];
                $end = $lesson['end_time'];

                if ($day === $currentDayOfWeek && $currentTime >= $start && $currentTime <= $end) {
                    $currentLessonKey = $day . '_' . $start . '-' . $end;
                    break;
                }
            }
        }        

        // Конфликты (без обеда)
        $conflict_map = [];
        foreach ($schedule_data as $lesson) {
            if (($lesson['lesson_number'] ?? '') === 'Обед') continue;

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

        /* Список найденных учеников для уточнения */
        .student-results {
            background: #fff;
            border-radius: 16px;
            margin-bottom: 24px;
            overflow: hidden;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }
        .student-results .student-item {
            padding: 14px 20px;
            border-bottom: 1px solid #f1f1f1;
            cursor: pointer;
            transition: all .15s;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            text-decoration: none;
            color: inherit;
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

        .lesson-item.lunch-item {
            background: #fff8e1;
            border-left-color: #ffc107;
        }
        .lesson-item.lunch-item .subject {
            color: #b8860b;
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
            .lesson-item.lunch-item {
                background: #fff8e1 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .lesson-item.current-lesson {
    background: #d1f2d1 !important;
    box-shadow: none !important;
    animation: none !important;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
    border-left: 4px solid #198754 !important;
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
        /* Текущий урок — пульсирующая зелёная рамка */
.lesson-item.current-lesson {
    background: #d1f2d1;
    border-left-color: #198754;
    box-shadow: 0 0 0 2px #198754, 0 0 12px rgba(25, 135, 84, 0.3);
    animation: pulse-green 2s infinite;
}

.lesson-item.current-lesson .subject {
    color: #0f5132;
}

@keyframes pulse-green {
    0%, 100% {
        box-shadow: 0 0 0 2px #198754, 0 0 12px rgba(25, 135, 84, 0.3);
    }
    50% {
        box-shadow: 0 0 0 3px #198754, 0 0 20px rgba(25, 135, 84, 0.5);
    }
}

.current-badge {
    display: inline-block;
    font-size: .6rem;
    background: #198754;
    color: #fff;
    padding: 1px 6px;
    border-radius: 10px;
    margin-left: 4px;
    vertical-align: middle;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.3px;
}

.view-options {
    background: #fff;
    border-radius: 16px;
    padding: 12px 20px;
    margin-bottom: 20px;
    box-shadow: 0 2px 12px rgba(0,0,0,.06);
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.view-options .form-check-label {
    font-size: .9rem;
    font-weight: 500;
    cursor: pointer;
    user-select: none;
}
.view-options .form-check-input {
    cursor: pointer;
    width: 2.5rem;
    height: 1.25rem;
}

/* Скрытие субботней колонки */
.schedule-grid table.hide-saturday th.saturday-col,
.schedule-grid table.hide-saturday td.saturday-col {
    display: none;
}
    </style>
</head>
<body>

<!-- Header -->
<header class="page-header">
    <div class="container text-center">
        <h1><i class="bi bi-calendar3"></i> Расписание ученика</h1>
        <p>Введите свою фамилию и имя, чтобы посмотреть расписание</p>
    </div>
</header>

<div class="container pb-5">

    <!-- Search Panel -->
    <div class="search-panel no-print">
        <form method="GET" action="public_schedule.php" id="searchForm">
            <div class="row g-3 align-items-end">
                <div class="col-12 col-md-9">
                    <label class="form-label small fw-semibold text-muted">
                        <i class="bi bi-person-search"></i> Ваше ФИО
                    </label>
                    <div class="position-relative">
                        <i class="bi bi-search position-absolute" style="left:14px;top:50%;transform:translateY(-50%);color:#adb5bd;"></i>
                        <input type="text"
                               class="form-control form-control-lg"
                               name="search"
                               id="searchInput"
                               style="padding-left:42px;"
                               placeholder="Например: Иванов Иван"
                               value="<?= htmlspecialchars($search) ?>"
                               autocomplete="off"
                               autofocus>
                    </div>
                    <small class="text-muted">
                        Можно ввести только фамилию, но если таких учеников несколько — потребуется уточнить имя
                    </small>
                </div>
                <div class="col-12 col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-lg flex-grow-1">
                        <i class="bi bi-search"></i> Найти
                    </button>
                    <?php if ($search !== '' || $student): ?>
                        <a href="public_schedule.php" class="btn btn-outline-secondary btn-lg" title="Сбросить">
                            <i class="bi bi-x-circle"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
        <!-- НОВЫЙ блок: переключатель субботы -->
    <div class="view-options no-print">
        <div class="form-check form-switch mb-0">
            <input class="form-check-input" type="checkbox" id="showSaturdayToggle" checked>
            <label class="form-check-label" for="showSaturdayToggle">
                <i class="bi bi-calendar-week"></i>
                Показывать субботу
            </label>
        </div>
    </div>
    </div>

    <!-- Не найдено -->
    <?php if ($searchStatus === 'not_found'): ?>
        <div class="alert alert-warning no-print">
            <h5 class="alert-heading"><i class="bi bi-exclamation-triangle"></i> Ученик не найден</h5>
            <p class="mb-0">
                По запросу <strong>«<?= htmlspecialchars($search) ?>»</strong> никто не найден.
                Проверьте написание фамилии или попробуйте ввести фамилию и имя.
            </p>
        </div>
    <?php endif; ?>

    <!-- Уточнение: несколько учеников -->
    <?php if ($searchStatus === 'ambiguous'): ?>
        <div class="alert alert-info no-print">
            <h5 class="alert-heading"><i class="bi bi-people"></i> Найдено несколько учеников</h5>
            <p class="mb-0">
                По запросу <strong>«<?= htmlspecialchars($search) ?>»</strong> найдено
                <strong><?= count($foundStudents) ?></strong> совпадений.
                Пожалуйста, <strong>уточните ФИО</strong> — введите помимо фамилии ещё и имя
                (например: <em>Иванов Иван</em>), и нажмите «Найти» ещё раз.
            </p>
        </div>

        <!-- Список всех найденных (для ориентира) -->
        <div class="student-results no-print">
            <div class="px-3 py-2 border-bottom bg-light">
                <small class="text-muted">
                    <i class="bi bi-list-ul"></i>
                    Все совпадения по запросу:
                </small>
            </div>
            <?php foreach ($foundStudents as $fs): ?>
                <a href="?student_id=<?= $fs['id'] ?>"
                   class="student-item"
                   title="Нажмите, если это вы — сразу откроется расписание">
                    <span class="name"><?= htmlspecialchars(getStudentFullName($fs)) ?></span>
                    <span class="class-badge">
                        <i class="bi bi-building"></i> <?= htmlspecialchars($fs['class_number']) ?> класс
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Расписание ученика -->
    <?php if ($student): ?>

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
                    <i class="bi bi-clock"></i> Уроков: <strong><?= count(array_filter($schedule_data, fn($l) => ($l['lesson_number'] ?? '') !== 'Обед')) ?></strong>
                </span>
                <?php if (!empty($schedule_data)): ?>
                    <button type="button" class="btn btn-pdf no-print" id="savePdfBtn">
                        <i class="bi bi-file-earmark-pdf"></i> Сохранить в PDF
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($schedule_data)): ?>
            <?php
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
                                        $cnt = 0;
                                        if (isset($grouped_schedule[$d])) {
                                            foreach ($grouped_schedule[$d] as $l) {
                                                if (($l['lesson_number'] ?? '') !== 'Обед') $cnt++;
                                            }
                                        }
                                        ?>
                                        <th class="<?= $isWeekend ? 'weekend saturday-col' : '' ?>" style="min-width:150px;">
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
    <td class="<?= $isWeekend ? 'weekend-cell saturday-col' : '' ?>">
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
                                                                $isLunch = ($lesson['lesson_number'] ?? '') === 'Обед';

                                                                // Проверяем, текущий ли это урок
                                                                $lessonKey = $d . '_' . $lesson['start_time'] . '-' . $lesson['end_time'];
                                                                $isCurrent = ($currentLessonKey === $lessonKey);
                                                                ?>
                                                            <?php if ($isLunch): ?>
                                                                <div class="lesson-item lunch-item <?= $isCurrent ? 'current-lesson' : '' ?>">
                                                                            <div class="subject">
                                                                                <i class="bi bi-cup-hot"></i> Обед
                                                                                <?php if ($isCurrent): ?>
                                                                                    <span class="current-badge">сейчас</span>
                                                                                <?php endif; ?>
                                                                            </div>
                                                                        <?php if (!empty($lesson['lesson_description'])): ?>
                                                                        <div class="additional-info">
                                                                            <?= htmlspecialchars($lesson['lesson_description']) ?>
                                                                        </div>
                                                                    <?php endif; ?>
                                                                </div>
                                                            <?php else: ?>
                                                                <div class="lesson-item <?= $isConflict ? 'conflict' : '' ?> <?= $isCurrent ? 'current-lesson' : '' ?>"
                                                                     <?php if ($isConflict): ?>
                                                                        onclick='showConflictModal(<?= json_encode($conf, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                                                        title="Кликните для просмотра конфликта"
                                                                     <?php endif; ?>>
                                                                    <div class="subject">
                                                                        <?= htmlspecialchars($lesson['subject_name'] ?? '—') ?>
                                                                        <?php if ($isCurrent): ?>
                                                                            <span class="current-badge">сейчас</span>
                                                                        <?php endif; ?>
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
                                                            <?php endif; ?>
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

    <?php elseif ($searchStatus === 'idle'): ?>
        <div class="no-schedule">
            <div class="icon"><i class="bi bi-person-search"></i></div>
            <h5 class="mt-3 text-muted">Введите ваше ФИО</h5>
            <p class="text-muted small">
                Введите фамилию (и при необходимости имя) в поле выше,<br>
                и нажмите «Найти», чтобы увидеть своё расписание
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
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
(function () {
    'use strict';

    // ============ Focus на поле поиска при загрузке ============
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        const val = searchInput.value.trim();
        if (val !== '') {
            searchInput.focus();
            searchInput.setSelectionRange(val.length, val.length);
        }
    }

    // ============ PDF export ============
// ============ PDF export — гарантированно одна страница A4 landscape ============
const savePdfBtn = document.getElementById('savePdfBtn');
if (savePdfBtn) {
    savePdfBtn.addEventListener('click', function () {
        const btn = this;
        const originalHtml = btn.innerHTML;

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Генерация...';

        // === Имя файла ===
        const nameEl = document.querySelector('.info-card .student-name');
        let fileName = 'schedule';
        if (nameEl) {
            fileName = nameEl.textContent.trim()
                .replace(/[^\p{L}\p{N}\s\-]/gu, '')
                .replace(/\s+/g, '_');
        }

        // === Клон сетки + сжатие ===
        const sourceGrid = document.getElementById('scheduleGrid');
        const element = sourceGrid.cloneNode(true);

        // Скрываем субботу, если выключена
        const satToggle = document.getElementById('showSaturdayToggle');
        if (satToggle && !satToggle.checked) {
            element.querySelectorAll('.saturday-col').forEach(el => el.style.display = 'none');
        }

        // Сжимаем всё, чтобы влезло
        element.style.fontSize = '8px';
        element.querySelectorAll('*').forEach(el => {
            const cs = window.getComputedStyle(el);
            const fs = parseFloat(cs.fontSize);
            if (!isNaN(fs) && fs > 7) {
                el.style.fontSize = Math.max(6, fs * 0.65) + 'px';
            }
        });
        element.querySelectorAll('.lesson-item').forEach(el => {
            el.style.padding = '2px 4px';
            el.style.marginBottom = '1px';
            el.style.lineHeight = '1.15';
            el.style.animation = 'none';
        });
        element.querySelectorAll('td, th').forEach(el => {
            el.style.padding = '2px 3px';
            el.style.position = 'static';
        });
        element.querySelectorAll('.time-cell').forEach(el => {
            el.style.padding = '3px';
            el.style.minWidth = '50px';
            el.style.width = '50px';
        });
        const table = element.querySelector('table');
        if (table) {
            table.style.minWidth = '0';
            table.style.width = '100%';
            table.style.borderCollapse = 'collapse';
        }

        // === Обёртка ===
        const wrapper = document.createElement('div');
        wrapper.style.background = '#fff';
        wrapper.style.padding = '0';
        wrapper.style.width = '1100px'; // фиксированная ширина для рендера
        wrapper.style.boxSizing = 'border-box';

        // Заголовок
        const header = document.createElement('div');
        header.style.marginBottom = '6px';
        header.style.textAlign = 'center';
        header.innerHTML = `
            <h2 style="margin:0;font-family:'Segoe UI',sans-serif;color:#0d6efd;font-size:14px;">
                Расписание ученика
            </h2>
            <p style="margin:3px 0 0;font-family:'Segoe UI',sans-serif;color:#495057;font-size:11px;">
                ${nameEl ? nameEl.textContent.trim() : ''}
                ${document.querySelector('.student-class') ? ' — ' + document.querySelector('.student-class').textContent.trim() : ''}
            </p>
            <p style="margin:2px 0 0;font-family:'Segoe UI',sans-serif;color:#adb5bd;font-size:9px;">
                Сформировано: ${new Date().toLocaleString('ru-RU')}
            </p>
        `;
        wrapper.appendChild(header);
        wrapper.appendChild(element);

        // === Временный контейнер в DOM (html2canvas требует видимый элемент) ===
        const hiddenContainer = document.createElement('div');
        hiddenContainer.style.position = 'fixed';
        hiddenContainer.style.left = '-99999px';
        hiddenContainer.style.top = '0';
        hiddenContainer.style.background = '#fff';
        hiddenContainer.appendChild(wrapper);
        document.body.appendChild(hiddenContainer);

        // === Рендер в canvas ===
        html2canvas(wrapper, {
            scale: 2,
            useCORS: true,
            backgroundColor: '#ffffff',
            logging: false
        }).then(function (canvas) {
            document.body.removeChild(hiddenContainer);

            // === Создаём PDF A4 landscape ===
            const { jsPDF } = window.jspdf;
            const pdf = new jsPDF({
                unit: 'mm',
                format: 'a4',
                orientation: 'landscape'
            });

            const pageWidth = pdf.internal.pageSize.getWidth();   // ≈ 297 мм
            const pageHeight = pdf.internal.pageSize.getHeight(); // ≈ 210 мм
            const margin = 6;
            const usableWidth = pageWidth - margin * 2;
            const usableHeight = pageHeight - margin * 2;

            // Размеры картинки в мм
            const imgWidth = canvas.width;
            const imgHeight = canvas.height;
            const imgRatio = imgWidth / imgHeight;

            // Вписываем в страницу с сохранением пропорций
            let drawWidth = usableWidth;
            let drawHeight = drawWidth / imgRatio;

            if (drawHeight > usableHeight) {
                drawHeight = usableHeight;
                drawWidth = drawHeight * imgRatio;
            }

            // Центрируем
            const offsetX = margin + (usableWidth - drawWidth) / 2;
            const offsetY = margin + (usableHeight - drawHeight) / 2;

            const imgData = canvas.toDataURL('image/jpeg', 0.95);
            pdf.addImage(imgData, 'JPEG', offsetX, offsetY, drawWidth, drawHeight, undefined, 'FAST');

            pdf.save(fileName + '.pdf');

            btn.disabled = false;
            btn.innerHTML = originalHtml;
        }).catch(function (err) {
            console.error(err);
            if (hiddenContainer.parentNode) {
                document.body.removeChild(hiddenContainer);
            }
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
                    ${lesson.additional_info ? `<div><strong>Доп. инфо:</strong> ${lesson.additional_info}</div>` : ''}
                </div>
            `;
        });

        document.getElementById('conflictModalBody').innerHTML = html;
        new bootstrap.Modal(document.getElementById('conflictModal')).show();
    };
// ============ Переключатель субботы ============
(function initSaturdayToggle() {
    const toggle = document.getElementById('showSaturdayToggle');
    const table = document.querySelector('#scheduleGrid table');
    if (!toggle || !table) return;

    // Читаем сохранённое состояние
    const saved = localStorage.getItem('schedule_show_saturday');
    // По умолчанию true (показывать)
    const showSaturday = saved === null ? true : saved === '1';

    toggle.checked = showSaturday;
    table.classList.toggle('hide-saturday', !showSaturday);

    toggle.addEventListener('change', function () {
        const show = this.checked;
        table.classList.toggle('hide-saturday', !show);
        localStorage.setItem('schedule_show_saturday', show ? '1' : '0');
    });
})();
})();
</script>
</body>
</html>