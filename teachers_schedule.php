<?php
// teachers_schedule.php - Расписание учителя (публичное)

require_once 'auth.php';
requireAccess();
require_once 'db.php';

$db = Database::getInstance();

// ============================================
// AJAX: информация о группе
// ============================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'group_info') {
    header('Content-Type: application/json; charset=utf-8');

    $groupId = intval($_GET['group_id'] ?? 0);
    if ($groupId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Неверный ID группы']);
        exit;
    }

    $group = $db->fetchOne("
        SELECT g.id, g.name, g.class_id, c.class_number
        FROM student_groups g
        LEFT JOIN classes c ON g.class_id = c.id
        WHERE g.id = :id
    ", ['id' => $groupId]);

    if (!$group) {
        echo json_encode(['success' => false, 'message' => 'Группа не найдена']);
        exit;
    }

    $students = $db->fetchAll("
        SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
        FROM student_group_members sgm
        JOIN students s ON sgm.student_id = s.id
        WHERE sgm.group_id = :id
        ORDER BY s.last_name, s.first_name
    ", ['id' => $groupId]);

    echo json_encode([
        'success' => true,
        'group' => $group,
        'students' => $students
    ]);
    exit;
}

// ============================================
// AJAX: полная информация об уроке
// ============================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'lesson_info') {
    header('Content-Type: application/json; charset=utf-8');

    $scheduleId = intval($_GET['schedule_id'] ?? 0);
    if ($scheduleId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Неверный ID урока']);
        exit;
    }

    $lesson = $db->fetchOne("
        SELECT
            s.id, s.additional_info,
            lt.day_of_week, lt.lesson_number, lt.start_time, lt.end_time, lt.description,
            sub.name AS subject_name,
            r.name AS room_name,
            sg.name AS subgroup_name,
            c.class_number, c.name AS class_name,
            t.last_name AS teacher_last_name, t.first_name AS teacher_first_name, t.patronymic AS teacher_patronymic,
            tsg.id AS group_id, tsg.name AS group_name
        FROM schedule s
        JOIN lesson_templates lt ON s.template_id = lt.id
        JOIN subgroups sg ON s.subgroup_id = sg.id
        JOIN classes c ON sg.class_id = c.id
        LEFT JOIN subjects sub ON s.subject_id = sub.id
        LEFT JOIN rooms r ON s.room_id = r.id
        LEFT JOIN teachers t ON s.teacher_id = t.id
        LEFT JOIN student_groups tsg ON s.student_group_id = tsg.id
        WHERE s.id = :id
    ", ['id' => $scheduleId]);

    if (!$lesson) {
        echo json_encode(['success' => false, 'message' => 'Урок не найден']);
        exit;
    }

    $students = [];
    if ($lesson['group_id']) {
        $students = $db->fetchAll("
            SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
            FROM student_group_members sgm
            JOIN students s ON sgm.student_id = s.id
            WHERE sgm.group_id = :id
            ORDER BY s.last_name, s.first_name
        ", ['id' => $lesson['group_id']]);
    }

    echo json_encode([
        'success' => true,
        'lesson' => $lesson,
        'students' => $students
    ]);
    exit;
}

// ============================================
// Параметры
// ============================================
$teacherId = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;

// Список учителей
$teachers = $db->fetchAll("
    SELECT id, last_name, first_name, patronymic
    FROM teachers
    ORDER BY last_name, first_name, patronymic
");

// Информация о выбранном учителе
$teacher = null;
$lessons = [];
$grouped = [];
$currentLessonKey = null;

date_default_timezone_set('Europe/Moscow');
$now = new DateTime();
$currentDay = (int)$now->format('N');
$currentTime = $now->format('H:i:s');

$daysOfWeek = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

if ($teacherId > 0) {
    $teacher = $db->fetchOne("
        SELECT id, last_name, first_name, patronymic
        FROM teachers
        WHERE id = :id
    ", ['id' => $teacherId]);

    if ($teacher) {
        $lessons = $db->fetchAll("
            SELECT
                s.id AS schedule_id,
                s.additional_info,
                lt.day_of_week, lt.lesson_number, lt.start_time, lt.end_time, lt.lesson_order,
                sub.name AS subject_name,
                r.name AS room_name,
                sg.name AS subgroup_name,
                c.class_number, c.name AS class_name,
                tsg.id AS group_id, tsg.name AS group_name
            FROM schedule s
            JOIN lesson_templates lt ON s.template_id = lt.id
            JOIN subgroups sg ON s.subgroup_id = sg.id
            JOIN classes c ON sg.class_id = c.id
            LEFT JOIN subjects sub ON s.subject_id = sub.id
            LEFT JOIN rooms r ON s.room_id = r.id
            LEFT JOIN student_groups tsg ON s.student_group_id = tsg.id
            WHERE s.teacher_id = :teacher_id
            ORDER BY lt.day_of_week, lt.lesson_order, lt.start_time
        ", ['teacher_id' => $teacherId]);

        // Группировка по дню и времени
        foreach ($lessons as $l) {
            $day = (int)$l['day_of_week'];
            $timeKey = $l['start_time'] . '-' . $l['end_time'];
            if (!isset($grouped[$day])) $grouped[$day] = [];
            if (!isset($grouped[$day][$timeKey])) {
                $grouped[$day][$timeKey] = [
                    'start' => $l['start_time'],
                    'end' => $l['end_time'],
                    'lesson_number' => $l['lesson_number'],
                    'lessons' => []
                ];
            }
            $grouped[$day][$timeKey]['lessons'][] = $l;

            if ($day === $currentDay && $currentTime >= $l['start_time'] && $currentTime <= $l['end_time']) {
                $currentLessonKey = $day . '_' . $timeKey;
            }
        }

        // Сортируем дни
        ksort($grouped);
        foreach ($grouped as $d => &$times) {
            ksort($times);
        }
        unset($times);
    }
}

function teacherFullName($t) {
    return trim(($t['last_name'] ?? '') . ' ' . ($t['first_name'] ?? '') . ' ' . ($t['patronymic'] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Расписание учителя — Расписание 27</title>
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
            padding: 32px 20px;
            margin-bottom: 24px;
            box-shadow: 0 4px 20px rgba(13,110,253,.15);
        }
        .page-header h1 { font-weight: 700; font-size: 1.6rem; margin: 0; }
        .page-header p { margin: 6px 0 0; opacity: .9; font-size: .9rem; }

        .filter-panel {
            background: #fff;
            border-radius: 16px;
            padding: 20px 24px;
            margin-bottom: 20px;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }

        .info-card {
            background: #fff;
            border-radius: 16px;
            padding: 16px 24px;
            margin-bottom: 16px;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .info-card .teacher-name {
            font-size: 1.25rem;
            font-weight: 700;
            color: #212529;
        }

        .schedule-grid {
            background: #fff;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }
        .schedule-grid table {
            width: 100%;
            min-width: 1000px;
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
            padding: 10px 6px;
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
            padding: 4px;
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
            padding: 8px 6px;
            min-width: 80px;
            width: 80px;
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
        }
        .schedule-grid td.weekend-cell {
            background: #f8f9fa;
        }
        .schedule-grid .weekend-label {
            text-align: center;
            color: #ced4da;
            font-size: .75rem;
            padding: 16px 0;
        }

        /* Ячейка урока */
        .lesson-cell {
            background: #f0f7ff;
            border-radius: 8px;
            padding: 6px 8px;
            border-left: 4px solid #0d6efd;
            font-size: .8rem;
            line-height: 1.3;
            cursor: pointer;
            transition: all .15s;
            margin-bottom: 3px;
        }
        .lesson-cell:last-child { margin-bottom: 0; }
        .lesson-cell:hover {
            box-shadow: 0 2px 8px rgba(13,110,253,.2);
            transform: translateY(-1px);
        }
        .lesson-cell.current-lesson {
            background: #d1f2d1;
            border-left-color: #198754;
            box-shadow: 0 0 0 2px #198754;
            animation: pulse-green 2s infinite;
        }
        .lesson-cell .subject {
            font-weight: 700;
            color: #0a58ca;
            font-size: .85rem;
            margin-bottom: 2px;
        }
        .lesson-cell.current-lesson .subject { color: #0f5132; }
        .lesson-cell .class-info {
            font-size: .7rem;
            color: #6f42c1;
        }
        .lesson-cell .room {
            font-size: .7rem;
            color: #6c757d;
        }
        .lesson-cell .group-badge {
            display: inline-block;
            font-size: .68rem;
            background: #d1e7dd;
            color: #0f5132;
            padding: 1px 7px;
            border-radius: 10px;
            margin-top: 3px;
            cursor: help;
        }
        .lesson-cell .current-badge {
            display: inline-block;
            font-size: .6rem;
            background: #198754;
            color: #fff;
            padding: 1px 6px;
            border-radius: 10px;
            margin-left: 4px;
            font-weight: 600;
            text-transform: uppercase;
        }
        @keyframes pulse-green {
            0%, 100% { box-shadow: 0 0 0 2px #198754, 0 0 10px rgba(25,135,84,.3); }
            50% { box-shadow: 0 0 0 3px #198754, 0 0 18px rgba(25,135,84,.5); }
        }

        .empty-slot {
            text-align: center;
            color: #dee2e6;
            font-size: .8rem;
            padding: 12px 0;
        }

        /* Floating tooltip */
        #floatingTooltip {
            position: fixed;
            display: none;
            background: #fff;
            border: 1px solid #dee2e6;
            border-radius: 10px;
            padding: 10px 14px;
            min-width: 220px;
            max-width: 320px;
            box-shadow: 0 8px 24px rgba(0,0,0,.15);
            z-index: 2147483647;
            font-size: .8rem;
            color: #212529;
            line-height: 1.4;
            pointer-events: none;
        }
        #floatingTooltip .tt-title {
            font-weight: 700;
            color: #0d6efd;
            margin-bottom: 4px;
        }
        #floatingTooltip .tt-count {
            color: #6c757d;
            font-size: .72rem;
            margin-bottom: 6px;
        }
        #floatingTooltip .tt-student {
            padding: 1px 0;
            border-bottom: 1px solid #f1f1f1;
        }
        #floatingTooltip .tt-student:last-child { border-bottom: none; }
        #floatingTooltip .tt-more {
            color: #adb5bd;
            font-size: .7rem;
            margin-top: 4px;
        }

        .no-schedule {
            background: #fff;
            border-radius: 16px;
            padding: 60px 20px;
            text-align: center;
            box-shadow: 0 2px 12px rgba(0,0,0,.06);
        }
        .no-schedule .icon { font-size: 4rem; color: #dee2e6; }

        .view-options {
            background: #fff;
            border-radius: 16px;
            padding: 12px 20px;
            margin-bottom: 16px;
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

        .schedule-grid table.hide-saturday th.saturday-col,
        .schedule-grid table.hide-saturday td.saturday-col {
            display: none;
        }

        /* Modal */
        .lesson-modal .modal-header {
            background: linear-gradient(135deg, #0d6efd 0%, #0a58ca 100%);
            color: #fff;
        }
        .lesson-modal .modal-title { font-weight: 600; }
        .lesson-modal .info-row {
            display: flex;
            padding: 8px 0;
            border-bottom: 1px solid #f1f1f1;
        }
        .lesson-modal .info-row:last-child { border-bottom: none; }
        .lesson-modal .info-label {
            color: #6c757d;
            min-width: 130px;
            font-size: .9rem;
        }
        .lesson-modal .info-value {
            font-weight: 500;
            color: #212529;
        }
        .lesson-modal .students-list {
            max-height: 320px;
            overflow-y: auto;
            border: 1px solid #e9ecef;
            border-radius: 8px;
        }
        .lesson-modal .students-list .student-row {
            padding: 8px 14px;
            border-bottom: 1px solid #f1f1f1;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .lesson-modal .students-list .student-row:last-child { border-bottom: none; }
        .lesson-modal .students-list .student-row:hover { background: #f8f9fa; }

        @media (max-width: 768px) {
            .page-header { padding: 20px 16px; }
            .page-header h1 { font-size: 1.3rem; }
            .filter-panel { padding: 14px; }
        }
    </style>
</head>
<body>

<header class="page-header">
    <div class="container text-center">
        <h1><i class="bi bi-person-badge"></i> Расписание учителя</h1>
        <p>Выберите учителя из списка, чтобы посмотреть расписание</p>
    </div>
</header>

<div class="container pb-5">

    <!-- Filter -->
    <div class="filter-panel">
        <form method="GET" action="teachers_schedule.php" id="filterForm">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-md-9">
                    <label class="form-label small fw-semibold text-muted">
                        <i class="bi bi-person-badge"></i> Выберите учителя
                    </label>
                    <select class="form-select form-select-lg" name="teacher_id" id="teacherSelect"
                            onchange="this.form.submit()">
                        <option value="0">-- Выберите учителя --</option>
                        <?php foreach ($teachers as $t): ?>
                            <option value="<?= $t['id'] ?>" <?= $teacherId == $t['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars(teacherFullName($t)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-3">
                    <button type="submit" class="btn btn-primary btn-lg w-100">
                        <i class="bi bi-search"></i> Показать
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Saturday toggle -->
    <?php if ($teacher && !empty($lessons)): ?>
        <div class="view-options">
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" id="showSaturdayToggle">
                <label class="form-check-label" for="showSaturdayToggle">
                    <i class="bi bi-calendar-week"></i>
                    Показывать субботу
                </label>
            </div>
        </div>
    <?php endif; ?>

    <!-- Teacher schedule -->
    <?php if ($teacher && !empty($lessons)): ?>

        <div class="info-card">
            <div>
                <span class="teacher-name">
                    <i class="bi bi-person-circle text-primary"></i>
                    <?= htmlspecialchars(teacherFullName($teacher)) ?>
                </span>
            </div>
            <div>
                <span class="text-muted small">
                    <i class="bi bi-clock"></i> Всего уроков: <strong><?= count($lessons) ?></strong>
                </span>
            </div>
        </div>

        <?php
        // Собираем все уникальные времена
        $allTimes = [];
        foreach ($grouped as $day => $times) {
            foreach ($times as $tk => $tInfo) {
                if (!isset($allTimes[$tk])) {
                    $allTimes[$tk] = [
                        'start' => $tInfo['start'],
                        'end' => $tInfo['end'],
                        'lesson_number' => $tInfo['lesson_number'],
                    ];
                }
            }
        }
        uksort($allTimes, fn($a, $b) => strcmp($a, $b));
        ?>

        <div class="schedule-grid" id="scheduleGrid">
            <div class="table-responsive">
                <table class="table table-bordered mb-0">
                    <thead>
                        <tr>
                            <th style="min-width:80px;width:80px;">
                                <i class="bi bi-clock"></i> Время
                            </th>
                            <?php for ($d = 1; $d <= 6; $d++): ?>
                                <?php
                                $isWeekend = ($d == 6);
                                $cnt = 0;
                                if (isset($grouped[$d])) {
                                    foreach ($grouped[$d] as $t) {
                                        $cnt += count($t['lessons']);
                                    }
                                }
                                ?>
                                <th class="<?= $isWeekend ? 'weekend saturday-col' : '' ?>" style="min-width:170px;">
                                    <?= $daysOfWeek[$d] ?>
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
                        <?php foreach ($allTimes as $timeKey => $timeInfo): ?>
                            <tr>
                                <td class="time-cell">
                                    <div><?= substr($timeInfo['start'], 0, 5) ?></div>
                                    <div class="time-end">– <?= substr($timeInfo['end'], 0, 5) ?></div>
                                    <?php if (!empty($timeInfo['lesson_number'])): ?>
                                        <div class="lesson-num"><?= htmlspecialchars($timeInfo['lesson_number']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php for ($d = 1; $d <= 6; $d++): ?>
                                    <?php $isWeekend = ($d == 6); ?>
                                    <td class="<?= $isWeekend ? 'weekend-cell saturday-col' : '' ?>">
                                        <?php if ($isWeekend): ?>
                                            <div class="weekend-label">—</div>
                                        <?php else: ?>
                                            <?php if (isset($grouped[$d][$timeKey])): ?>
                                                <?php
                                                $timeData = $grouped[$d][$timeKey];
                                                $isCurrent = ($currentLessonKey === $d . '_' . $timeKey);
                                                ?>
                                                <?php foreach ($timeData['lessons'] as $lesson): ?>
                                                    <div class="lesson-cell <?= $isCurrent ? 'current-lesson' : '' ?>"
                                                         data-schedule-id="<?= $lesson['schedule_id'] ?>"
                                                         onclick="openLessonModal(<?= $lesson['schedule_id'] ?>)"
                                                         title="Щелчок — подробнее об уроке">
                                                        <div class="subject">
                                                            <?= htmlspecialchars($lesson['subject_name'] ?? '—') ?>
                                                            <?php if ($isCurrent): ?>
                                                                <span class="current-badge">сейчас</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="class-info">
                                                            <i class="bi bi-building"></i>
                                                            <?= htmlspecialchars($lesson['class_number']) ?> класс
                                                            <?php if (!empty($lesson['subgroup_name'])): ?>
                                                                · <?= htmlspecialchars($lesson['subgroup_name']) ?>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if ($lesson['room_name']): ?>
                                                            <div class="room">
                                                                <i class="bi bi-door-closed"></i>
                                                                <?= htmlspecialchars($lesson['room_name']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if ($lesson['group_id'] && $lesson['group_name']): ?>
                                                            <span class="group-badge"
                                                                  data-group-id="<?= $lesson['group_id'] ?>">
                                                                <i class="bi bi-people"></i>
                                                                <?= htmlspecialchars($lesson['group_name']) ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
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

    <?php elseif ($teacherId > 0): ?>
        <div class="no-schedule">
            <div class="icon"><i class="bi bi-calendar-x"></i></div>
            <h5 class="mt-3 text-muted">Расписание не найдено</h5>
            <p class="text-muted small">У этого учителя пока нет назначенных уроков</p>
        </div>
    <?php else: ?>
        <div class="no-schedule">
            <div class="icon"><i class="bi bi-person-badge"></i></div>
            <h5 class="mt-3 text-muted">Выберите учителя</h5>
            <p class="text-muted small">Выберите учителя из списка выше, чтобы посмотреть его расписание</p>
        </div>
    <?php endif; ?>

</div>

<!-- Floating tooltip -->
<div id="floatingTooltip"></div>

<!-- Modal: подробности урока -->
<div class="modal fade lesson-modal" id="lessonModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-journal-text"></i> Информация об уроке</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="lessonModalBody">
                <div class="text-center py-4">
                    <div class="spinner-border text-primary" role="status"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    'use strict';

    // ============================================
    // Переключатель субботы
    // ============================================
    (function initSaturdayToggle() {
        const toggle = document.getElementById('showSaturdayToggle');
        const table = document.querySelector('#scheduleGrid table');
        if (!toggle || !table) return;

        const saved = localStorage.getItem('schedule_show_saturday');
        const showSaturday = saved === null ? false : saved === '1'; // по умолчанию ВЫКЛ

        toggle.checked = showSaturday;
        table.classList.toggle('hide-saturday', !showSaturday);

        toggle.addEventListener('change', function () {
            const show = this.checked;
            table.classList.toggle('hide-saturday', !show);
            localStorage.setItem('schedule_show_saturday', show ? '1' : '0');
        });
    })();

    // ============================================
    // Floating tooltip группы
    // ============================================
    const tooltip = document.getElementById('floatingTooltip');
    const groupCache = {}; // groupId -> {name, students}
    let currentGroupId = null;

    function escapeHtml(text) {
        if (text == null) return '';
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function pluralize(n, forms) {
        const cases = [2, 0, 1, 1, 1, 2];
        return forms[(n % 100 > 4 && n % 100 < 20) ? 2 : cases[Math.min(n % 10, 5)]];
    }

    function buildTooltipHtml(groupId) {
        const group = groupCache[groupId];
        if (!group) {
            return '<div class="tt-title"><i class="bi bi-people"></i> Группа</div>' +
                   '<div class="text-muted small">Загрузка...</div>';
        }

        const students = group.students || [];
        let html = `<div class="tt-title"><i class="bi bi-people"></i> ${escapeHtml(group.name)}</div>`;
        html += `<div class="tt-count">${students.length} ${pluralize(students.length, ['ученик', 'ученика', 'учеников'])}</div>`;

        if (students.length > 0) {
            students.slice(0, 8).forEach(function (s) {
                html += `<div class="tt-student">${escapeHtml(s.last_name)} ${escapeHtml(s.first_name)}</div>`;
            });
            if (students.length > 8) {
                html += `<div class="tt-more">и ещё ${students.length - 8}...</div>`;
            }
        } else {
            html += '<div class="text-muted small">Нет участников</div>';
        }

        return html;
    }

    function positionTooltip(x, y) {
        tooltip.style.visibility = 'hidden';
        tooltip.style.display = 'block';

        const tw = tooltip.offsetWidth;
        const th = tooltip.offsetHeight;

        let left = x + 16;
        let top = y + 16;
        const edge = 12;

        if (left + tw + edge > window.innerWidth) {
            left = x - tw - 16;
            if (left < edge) left = edge;
        }
        if (top + th + edge > window.innerHeight) {
            top = y - th - 16;
            if (top < edge) top = edge;
        }

        tooltip.style.left = left + 'px';
        tooltip.style.top = top + 'px';
        tooltip.style.visibility = 'visible';
    }

    function loadGroupInfo(groupId, callback) {
        if (groupCache[groupId]) {
            if (callback) callback();
            return;
        }

        fetch('?ajax=group_info&group_id=' + groupId)
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    groupCache[groupId] = {
                        name: data.group.name,
                        students: data.students || []
                    };
                    if (callback) callback();
                }
            })
            .catch(err => console.error('group_info error:', err));
    }

    document.addEventListener('mouseover', function (e) {
        const badge = e.target.closest('.group-badge');
        if (!badge) return;

        const groupId = badge.dataset.groupId;
        if (!groupId) return;

        if (currentGroupId === groupId && tooltip.style.display === 'block') return;
        currentGroupId = groupId;

        loadGroupInfo(groupId, function () {
            if (currentGroupId !== groupId) return;
            tooltip.innerHTML = buildTooltipHtml(groupId);
            positionTooltip(e.clientX, e.clientY);
        });
    });

    document.addEventListener('mousemove', function (e) {
        if (tooltip.style.display !== 'block') return;
        if (!currentGroupId) return;
        positionTooltip(e.clientX, e.clientY);
    });

    document.addEventListener('mouseout', function (e) {
        const badge = e.target.closest('.group-badge');
        if (!badge) return;

        const related = e.relatedTarget;
        if (related && badge.contains(related)) return;

        tooltip.style.display = 'none';
        currentGroupId = null;
    });

    window.addEventListener('scroll', function () {
        if (tooltip.style.display === 'block') {
            tooltip.style.display = 'none';
            currentGroupId = null;
        }
    }, { passive: true });

    // ============================================
    // Модальное окно урока
    // ============================================
    window.openLessonModal = function (scheduleId) {
        if (!scheduleId) return;

        const modal = new bootstrap.Modal(document.getElementById('lessonModal'));
        modal.show();

        const body = document.getElementById('lessonModalBody');
        body.innerHTML = `
            <div class="text-center py-4">
                <div class="spinner-border text-primary" role="status"></div>
                <p class="mt-2 text-muted">Загрузка...</p>
            </div>
        `;

        fetch('?ajax=lesson_info&schedule_id=' + scheduleId)
            .then(r => r.json())
            .then(data => {
                if (!data.success) {
                    body.innerHTML = `<div class="alert alert-danger mb-0">${escapeHtml(data.message || 'Ошибка')}</div>`;
                    return;
                }
                renderLessonModal(data.lesson, data.students);
            })
            .catch(err => {
                console.error(err);
                body.innerHTML = '<div class="alert alert-danger mb-0">Ошибка загрузки</div>';
            });
    };

    function renderLessonModal(lesson, students) {
        const body = document.getElementById('lessonModalBody');
        const daysNames = ['', 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
        const teacherName = [lesson.teacher_last_name, lesson.teacher_first_name, lesson.teacher_patronymic]
            .filter(Boolean).join(' ');
        const timeStr = (lesson.start_time || '').substring(0, 5) + ' – ' + (lesson.end_time || '').substring(0, 5);

        let html = `
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="info-row">
                        <div class="info-label"><i class="bi bi-book"></i> Предмет:</div>
                        <div class="info-value">${escapeHtml(lesson.subject_name || '—')}</div>
                    </div>
                    <div class="info-row">
                        <div class="info-label"><i class="bi bi-building"></i> Класс:</div>
                        <div class="info-value">${escapeHtml(lesson.class_number || '—')} класс</div>
                    </div>
                    <div class="info-row">
                        <div class="info-label"><i class="bi bi-layers"></i> Подгруппа:</div>
                        <div class="info-value">${escapeHtml(lesson.subgroup_name || '—')}</div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="info-row">
                        <div class="info-label"><i class="bi bi-calendar"></i> День:</div>
                        <div class="info-value">${escapeHtml(daysNames[lesson.day_of_week] || '—')}</div>
                    </div>
                    <div class="info-row">
                        <div class="info-label"><i class="bi bi-clock"></i> Время:</div>
                        <div class="info-value">${escapeHtml(timeStr)}</div>
                    </div>
                    <div class="info-row">
                        <div class="info-label"><i class="bi bi-door-closed"></i> Кабинет:</div>
                        <div class="info-value">${escapeHtml(lesson.room_name || '—')}</div>
                    </div>
                </div>
            </div>
        `;

        if (lesson.group_name) {
            html += `
                <div class="alert alert-info d-flex align-items-center gap-2 py-2 mb-3">
                    <i class="bi bi-people-fill"></i>
                    <div>
                        <strong>Группа:</strong> ${escapeHtml(lesson.group_name)}
                        <span class="text-muted ms-2">(${students.length} ${pluralize(students.length, ['ученик', 'ученика', 'учеников'])})</span>
                    </div>
                </div>
            `;
        }

        if (lesson.additional_info) {
            html += `
                <div class="alert alert-warning py-2 mb-3">
                    <i class="bi bi-info-circle"></i>
                    <strong>Дополнительно:</strong> ${escapeHtml(lesson.additional_info)}
                </div>
            `;
        }

        if (students.length > 0) {
            html += `
                <h6 class="mt-3 mb-2">
                    <i class="bi bi-people"></i> Ученики группы (${students.length})
                </h6>
                <div class="students-list">
            `;
            students.forEach(function (s) {
                const name = [s.last_name, s.first_name, s.patronymic].filter(Boolean).join(' ');
                html += `
                    <div class="student-row">
                        <span>${escapeHtml(name)}</span>
                        <span class="badge bg-secondary">${escapeHtml(s.class_number)} кл.</span>
                    </div>
                `;
            });
            html += '</div>';
        } else if (lesson.group_name) {
            html += '<div class="text-muted text-center py-3">В группе пока нет учеников</div>';
        } else {
            html += '<div class="text-muted text-center py-3">Группа не назначена на этот урок</div>';
        }

        body.innerHTML = html;
    }
})();
</script>
</body>
</html>