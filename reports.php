<?php
// reports.php - Страница отчётов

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
// Получение данных для отчётов
// ============================================

// 1. Общая статистика
$total_teachers = $db->fetchOne("SELECT COUNT(*) AS count FROM teachers")['count'] ?? 0;
$total_students = $db->fetchOne("SELECT COUNT(*) AS count FROM students")['count'] ?? 0;
$total_classes = $db->fetchOne("SELECT COUNT(*) AS count FROM classes")['count'] ?? 0;
$total_subgroups = $db->fetchOne("SELECT COUNT(*) AS count FROM subgroups")['count'] ?? 0;
$total_rooms = $db->fetchOne("SELECT COUNT(*) AS count FROM rooms")['count'] ?? 0;
$total_subjects = $db->fetchOne("SELECT COUNT(*) AS count FROM subjects")['count'] ?? 0;
$total_schedule = $db->fetchOne("SELECT COUNT(*) AS count FROM schedule")['count'] ?? 0;
$total_groups = $db->fetchOne("SELECT COUNT(*) AS count FROM student_groups")['count'] ?? 0;

// 2. Нагрузка учителей
$teacher_load = $db->fetchAll("
    SELECT 
        t.id,
        t.last_name,
        t.first_name,
        t.patronymic,
        COUNT(s.id) AS lesson_count,
        COUNT(DISTINCT s.subgroup_id) AS subgroup_count,
        COUNT(DISTINCT s.subject_id) AS subject_count,
        COUNT(DISTINCT s.room_id) AS room_count,
        COUNT(DISTINCT s.student_group_id) AS group_count
    FROM teachers t
    LEFT JOIN schedule s ON t.id = s.teacher_id
    GROUP BY t.id
    ORDER BY lesson_count DESC
");

// 3. Загруженность кабинетов
$room_load = $db->fetchAll("
    SELECT 
        r.id,
        r.name,
        COUNT(s.id) AS usage_count,
        COUNT(DISTINCT s.teacher_id) AS teacher_count,
        COUNT(DISTINCT s.subgroup_id) AS subgroup_count,
        COUNT(DISTINCT s.subject_id) AS subject_count
    FROM rooms r
    LEFT JOIN schedule s ON r.id = s.room_id
    GROUP BY r.id
    ORDER BY usage_count DESC
");

// 4. Распределение учеников по классам
$class_distribution = $db->fetchAll("
    SELECT 
        c.class_number,
        c.name,
        COUNT(DISTINCT s.id) AS student_count,
        COUNT(DISTINCT sg.id) AS subgroup_count,
        COUNT(DISTINCT sgm.group_id) AS group_count
    FROM classes c
    LEFT JOIN students s ON c.id = s.class_id
    LEFT JOIN subgroups sg ON c.id = sg.class_id
    LEFT JOIN student_groups sg2 ON c.id = sg2.class_id
    LEFT JOIN student_group_members sgm ON sg2.id = sgm.group_id
    GROUP BY c.id
    ORDER BY c.class_number
");

// 5. Конфликты в расписании (учителя)
$teacher_conflicts = $db->fetchAll("
    SELECT 
        t.id,
        t.last_name,
        t.first_name,
        t.patronymic,
        COUNT(*) AS conflict_count
    FROM schedule s1
    JOIN schedule s2 ON s1.teacher_id = s2.teacher_id 
        AND s1.id != s2.id
        AND s1.template_id != s2.template_id
    JOIN teachers t ON s1.teacher_id = t.id
    JOIN lesson_templates lt1 ON s1.template_id = lt1.id
    JOIN lesson_templates lt2 ON s2.template_id = lt2.id
    WHERE lt1.day_of_week = lt2.day_of_week
        AND lt1.start_time < lt2.end_time 
        AND lt1.end_time > lt2.start_time
    GROUP BY t.id
    HAVING conflict_count > 0
    ORDER BY conflict_count DESC
");

// 6. Конфликты в расписании (кабинеты)
$room_conflicts = $db->fetchAll("
    SELECT 
        r.id,
        r.name,
        COUNT(*) AS conflict_count
    FROM schedule s1
    JOIN schedule s2 ON s1.room_id = s2.room_id 
        AND s1.id != s2.id
        AND s1.template_id != s2.template_id
    JOIN rooms r ON s1.room_id = r.id
    JOIN lesson_templates lt1 ON s1.template_id = lt1.id
    JOIN lesson_templates lt2 ON s2.template_id = lt2.id
    WHERE lt1.day_of_week = lt2.day_of_week
        AND lt1.start_time < lt2.end_time 
        AND lt1.end_time > lt2.start_time
        AND s1.room_id IS NOT NULL
        AND s2.room_id IS NOT NULL
    GROUP BY r.id
    HAVING conflict_count > 0
    ORDER BY conflict_count DESC
");

// 7. Ученики без подгрупп
$students_without_subgroup = $db->fetchAll("
    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
    FROM students s
    LEFT JOIN subgroups sg ON s.subgroup_id = sg.id
    WHERE s.subgroup_id IS NULL
    ORDER BY s.class_number, s.last_name
");

// 8. Предметы с количеством уроков
$subject_popularity = $db->fetchAll("
    SELECT 
        sub.id,
        sub.name,
        COUNT(s.id) AS lesson_count,
        COUNT(DISTINCT s.teacher_id) AS teacher_count,
        COUNT(DISTINCT s.subgroup_id) AS subgroup_count
    FROM subjects sub
    LEFT JOIN schedule s ON sub.id = s.subject_id
    GROUP BY sub.id
    ORDER BY lesson_count DESC
");

// 9. Загруженность по дням недели
$day_names = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

$day_load = $db->fetchAll("
    SELECT 
        lt.day_of_week,
        COUNT(s.id) AS lesson_count,
        COUNT(DISTINCT s.teacher_id) AS teacher_count,
        COUNT(DISTINCT s.subgroup_id) AS subgroup_count,
        COUNT(DISTINCT s.room_id) AS room_count
    FROM schedule s
    JOIN lesson_templates lt ON s.template_id = lt.id
    GROUP BY lt.day_of_week
    ORDER BY lt.day_of_week
");

// ============================================
// Экспорт в CSV
// ============================================
if (isset($_GET['export']) && isset($_GET['report'])) {
    $report_type = $_GET['report'];
    $filename = 'report_' . $report_type . '_' . date('Y-m-d') . '.csv';
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    
    switch ($report_type) {
        case 'teacher_load':
            fputcsv($output, ['Фамилия', 'Имя', 'Отчество', 'Количество уроков', 'Количество подгрупп', 'Количество предметов', 'Количество кабинетов', 'Количество групп']);
            foreach ($teacher_load as $row) {
                fputcsv($output, [
                    $row['last_name'],
                    $row['first_name'],
                    $row['patronymic'] ?? '',
                    $row['lesson_count'],
                    $row['subgroup_count'],
                    $row['subject_count'],
                    $row['room_count'],
                    $row['group_count']
                ]);
            }
            break;
        case 'room_load':
            fputcsv($output, ['Кабинет', 'Использований', 'Учителей', 'Подгрупп', 'Предметов']);
            foreach ($room_load as $row) {
                fputcsv($output, [
                    $row['name'],
                    $row['usage_count'],
                    $row['teacher_count'],
                    $row['subgroup_count'],
                    $row['subject_count']
                ]);
            }
            break;
        case 'class_distribution':
            fputcsv($output, ['Класс', 'Название', 'Учеников', 'Подгрупп', 'Групп']);
            foreach ($class_distribution as $row) {
                fputcsv($output, [
                    $row['class_number'],
                    $row['name'],
                    $row['student_count'] ?? 0,
                    $row['subgroup_count'] ?? 0,
                    $row['group_count'] ?? 0
                ]);
            }
            break;
        case 'subject_popularity':
            fputcsv($output, ['Предмет', 'Количество уроков', 'Учителей', 'Подгрупп']);
            foreach ($subject_popularity as $row) {
                fputcsv($output, [
                    $row['name'],
                    $row['lesson_count'],
                    $row['teacher_count'],
                    $row['subgroup_count']
                ]);
            }
            break;
        case 'day_load':
            fputcsv($output, ['День недели', 'Уроков', 'Учителей', 'Подгрупп', 'Кабинетов']);
            foreach ($day_load as $row) {
                fputcsv($output, [
                    $day_names[$row['day_of_week']] ?? $row['day_of_week'],
                    $row['lesson_count'],
                    $row['teacher_count'],
                    $row['subgroup_count'],
                    $row['room_count']
                ]);
            }
            break;
    }
    
    fclose($output);
    exit;
}

// ============================================
// Вспомогательные функции
// ============================================
function getTeacherFullName($teacher) {
    $name = $teacher['last_name'] ?? '';
    if (!empty($teacher['first_name'])) {
        $name .= ' ' . $teacher['first_name'];
    }
    if (!empty($teacher['patronymic'])) {
        $name .= ' ' . $teacher['patronymic'];
    }
    return $name ?: '—';
}

function getConflictCount($id, $conflicts) {
    foreach ($conflicts as $c) {
        if ($c['id'] == $id) {
            return $c['conflict_count'];
        }
    }
    return 0;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Отчёты — Расписание 27</title>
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
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }
        .stat-card {
            background: #fff;
            border-radius: 12px;
            padding: 16px;
            text-align: center;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
            transition: transform 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
        }
        .stat-card .stat-number {
            font-size: 2rem;
            font-weight: 700;
            color: #0d6efd;
        }
        .stat-card .stat-label {
            font-size: 0.75rem;
            color: #6c757d;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .stat-card .stat-icon {
            font-size: 1.5rem;
            opacity: 0.3;
        }
        
        .report-section {
            background: #fff;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .report-section .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 16px;
        }
        .report-section .section-header h5 {
            margin: 0;
            font-weight: 600;
        }
        .report-section table {
            font-size: 0.9rem;
        }
        .report-section table th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            border-bottom: 2px solid #dee2e6;
        }
        .report-section table td {
            vertical-align: middle;
        }
        
        .conflict-badge {
            background: #dc3545;
            color: #fff;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.7rem;
            font-weight: 600;
        }
        
        .no-conflicts {
            color: #198754;
            font-size: 0.85rem;
        }
        
        .table-responsive {
            max-height: 400px;
            overflow-y: auto;
        }
        
        .export-btn {
            font-size: 0.8rem;
            padding: 4px 12px;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
            .stats-grid {
                grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
                gap: 10px;
            }
            .stat-card .stat-number {
                font-size: 1.5rem;
            }
            .report-section .section-header {
                flex-direction: column;
                align-items: stretch;
            }
            .report-section .section-header .btn-group {
                width: 100%;
            }
            .report-section .section-header .btn-group .btn {
                flex: 1;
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
                <span class="text-muted small d-none d-sm-inline">Отчёты</span>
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
            <a href="public_schedule.php" class="nav-link"><i class="bi bi-eye"></i>Расписания учеников</a>
            <a href="teachers_schedule.php" class="nav-link"><i class="bi bi-eye"></i>Расписания учителей</a>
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
                    <h4 class="mb-0"><i class="bi bi-file-earmark-text text-primary"></i> Отчёты</h4>
                    <small class="text-muted">Аналитика и статистика системы</small>
                </div>
            </div>

            <!-- Quick Stats -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-number"><?= $total_teachers ?></div>
                    <div class="stat-label">Учителя</div>
                    <div class="stat-icon"><i class="bi bi-person-badge"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_students ?></div>
                    <div class="stat-label">Ученики</div>
                    <div class="stat-icon"><i class="bi bi-person-rolodex"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_classes ?></div>
                    <div class="stat-label">Классы</div>
                    <div class="stat-icon"><i class="bi bi-building"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_subgroups ?></div>
                    <div class="stat-label">Подгруппы</div>
                    <div class="stat-icon"><i class="bi bi-layers"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_rooms ?></div>
                    <div class="stat-label">Кабинеты</div>
                    <div class="stat-icon"><i class="bi bi-door-closed"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_subjects ?></div>
                    <div class="stat-label">Предметы</div>
                    <div class="stat-icon"><i class="bi bi-book"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_groups ?></div>
                    <div class="stat-label">Группы учеников</div>
                    <div class="stat-icon"><i class="bi bi-people"></i></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?= $total_schedule ?></div>
                    <div class="stat-label">Всего занятий</div>
                    <div class="stat-icon"><i class="bi bi-table"></i></div>
                </div>
            </div>

            <!-- Report: Нагрузка учителей -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-person-badge text-primary"></i> Нагрузка учителей</h5>
                    <div class="btn-group">
                        <a href="?export=1&report=teacher_load" class="btn btn-sm btn-outline-success export-btn">
                            <i class="bi bi-download"></i> CSV
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Учитель</th>
                                <th class="text-center">Уроков</th>
                                <th class="text-center">Подгрупп</th>
                                <th class="text-center">Предметов</th>
                                <th class="text-center">Кабинетов</th>
                                <th class="text-center">Групп</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($teacher_load)): ?>
                                <tr><td colspan="6" class="text-center text-muted">Нет данных</td></tr>
                            <?php else: ?>
                                <?php foreach ($teacher_load as $teacher): ?>
                                    <tr>
                                        <td><?= htmlspecialchars(getTeacherFullName($teacher)) ?></td>
                                        <td class="text-center"><strong><?= $teacher['lesson_count'] ?></strong></td>
                                        <td class="text-center"><?= $teacher['subgroup_count'] ?></td>
                                        <td class="text-center"><?= $teacher['subject_count'] ?></td>
                                        <td class="text-center"><?= $teacher['room_count'] ?></td>
                                        <td class="text-center"><?= $teacher['group_count'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Report: Загруженность кабинетов -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-door-closed text-success"></i> Загруженность кабинетов</h5>
                    <div class="btn-group">
                        <a href="?export=1&report=room_load" class="btn btn-sm btn-outline-success export-btn">
                            <i class="bi bi-download"></i> CSV
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Кабинет</th>
                                <th class="text-center">Использований</th>
                                <th class="text-center">Учителей</th>
                                <th class="text-center">Подгрупп</th>
                                <th class="text-center">Предметов</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($room_load)): ?>
                                <tr><td colspan="5" class="text-center text-muted">Нет данных</td></tr>
                            <?php else: ?>
                                <?php foreach ($room_load as $room): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($room['name']) ?></td>
                                        <td class="text-center"><strong><?= $room['usage_count'] ?></strong></td>
                                        <td class="text-center"><?= $room['teacher_count'] ?></td>
                                        <td class="text-center"><?= $room['subgroup_count'] ?></td>
                                        <td class="text-center"><?= $room['subject_count'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Report: Распределение учеников -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-person-rolodex text-info"></i> Распределение учеников по классам</h5>
                    <div class="btn-group">
                        <a href="?export=1&report=class_distribution" class="btn btn-sm btn-outline-success export-btn">
                            <i class="bi bi-download"></i> CSV
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Класс</th>
                                <th>Название</th>
                                <th class="text-center">Учеников</th>
                                <th class="text-center">Подгрупп</th>
                                <th class="text-center">Групп</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($class_distribution)): ?>
                                <tr><td colspan="5" class="text-center text-muted">Нет данных</td></tr>
                            <?php else: ?>
                                <?php foreach ($class_distribution as $class): ?>
                                    <tr>
                                        <td><strong><?= $class['class_number'] ?></strong></td>
                                        <td><?= htmlspecialchars($class['name']) ?></td>
                                        <td class="text-center"><?= $class['student_count'] ?? 0 ?></td>
                                        <td class="text-center"><?= $class['subgroup_count'] ?? 0 ?></td>
                                        <td class="text-center"><?= $class['group_count'] ?? 0 ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Report: Конфликты -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-exclamation-triangle text-danger"></i> Конфликты в расписании</h5>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <h6 class="text-muted small">Учителя с пересечениями</h6>
                        <?php if (empty($teacher_conflicts)): ?>
                            <p class="no-conflicts"><i class="bi bi-check-circle"></i> Конфликтов нет</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover">
                                    <thead>
                                        <tr>
                                            <th>Учитель</th>
                                            <th class="text-center">Конфликтов</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($teacher_conflicts as $conflict): ?>
                                            <tr>
                                                <td><?= htmlspecialchars(getTeacherFullName($conflict)) ?></td>
                                                <td class="text-center"><span class="conflict-badge"><?= $conflict['conflict_count'] ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted small">Кабинеты с пересечениями</h6>
                        <?php if (empty($room_conflicts)): ?>
                            <p class="no-conflicts"><i class="bi bi-check-circle"></i> Конфликтов нет</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover">
                                    <thead>
                                        <tr>
                                            <th>Кабинет</th>
                                            <th class="text-center">Конфликтов</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($room_conflicts as $conflict): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($conflict['name']) ?></td>
                                                <td class="text-center"><span class="conflict-badge"><?= $conflict['conflict_count'] ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Report: Ученики без подгрупп -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-exclamation-circle text-warning"></i> Ученики без подгрупп</h5>
                </div>
                <?php if (empty($students_without_subgroup)): ?>
                    <p class="no-conflicts"><i class="bi bi-check-circle"></i> Все ученики распределены по подгруппам</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover">
                            <thead>
                                <tr>
                                    <th>Ученик</th>
                                    <th>Класс</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students_without_subgroup as $student): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($student['last_name'] . ' ' . $student['first_name'] . ($student['patronymic'] ? ' ' . $student['patronymic'] : '')) ?></td>
                                        <td><?= $student['class_number'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Report: Популярность предметов -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-book text-primary"></i> Популярность предметов</h5>
                    <div class="btn-group">
                        <a href="?export=1&report=subject_popularity" class="btn btn-sm btn-outline-success export-btn">
                            <i class="bi bi-download"></i> CSV
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Предмет</th>
                                <th class="text-center">Уроков</th>
                                <th class="text-center">Учителей</th>
                                <th class="text-center">Подгрупп</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($subject_popularity)): ?>
                                <tr><td colspan="4" class="text-center text-muted">Нет данных</td></tr>
                            <?php else: ?>
                                <?php foreach ($subject_popularity as $subject): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($subject['name']) ?></td>
                                        <td class="text-center"><strong><?= $subject['lesson_count'] ?></strong></td>
                                        <td class="text-center"><?= $subject['teacher_count'] ?></td>
                                        <td class="text-center"><?= $subject['subgroup_count'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Report: Загруженность по дням -->
            <div class="report-section">
                <div class="section-header">
                    <h5><i class="bi bi-calendar-week text-primary"></i> Загруженность по дням недели</h5>
                    <div class="btn-group">
                        <a href="?export=1&report=day_load" class="btn btn-sm btn-outline-success export-btn">
                            <i class="bi bi-download"></i> CSV
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>День недели</th>
                                <th class="text-center">Уроков</th>
                                <th class="text-center">Учителей</th>
                                <th class="text-center">Подгрупп</th>
                                <th class="text-center">Кабинетов</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($day_load)): ?>
                                <tr><td colspan="5" class="text-center text-muted">Нет данных</td></tr>
                            <?php else: ?>
                                <?php foreach ($day_load as $day): ?>
                                    <tr>
                                        <td><strong><?= $day_names[$day['day_of_week']] ?? $day['day_of_week'] ?></strong></td>
                                        <td class="text-center"><?= $day['lesson_count'] ?></td>
                                        <td class="text-center"><?= $day['teacher_count'] ?></td>
                                        <td class="text-center"><?= $day['subgroup_count'] ?></td>
                                        <td class="text-center"><?= $day['room_count'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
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

        })();
    </script>
</body>
</html>