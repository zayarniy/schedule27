<?php
// groups.php - Управление группами учеников в расписании

require_once 'config.php';
require_once 'db.php';

// Проверка авторизации
if (!isset($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = Database::getInstance();

// Получаем данные для фильтров
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");
$templates = $db->fetchAll("SELECT DISTINCT name FROM lesson_templates ORDER BY name");

// Получаем параметры
$view_class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;
$view_template = isset($_GET['template']) ? trim($_GET['template']) : '';
$view_schedule_name = isset($_GET['schedule_name']) ? trim($_GET['schedule_name']) : '';
$view_subgroup_id = isset($_GET['subgroup_id']) ? intval($_GET['subgroup_id']) : 0;

// Получаем данные для отображения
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
    
    // Если указана конкретная подгруппа, фильтруем
    if ($view_subgroup_id > 0) {
        $class_subgroups = array_filter($class_subgroups, function($sg) use ($view_subgroup_id) {
            return $sg['id'] == $view_subgroup_id;
        });
    }
    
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
                sg.name AS group_name
            FROM schedule s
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

// Получаем всех учеников для создания групп
$all_students = $db->fetchAll("
    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_id, c.class_number
    FROM students s
    LEFT JOIN classes c ON s.class_id = c.id
    ORDER BY c.class_number, s.last_name, s.first_name
");

// Обработка AJAX-запросов
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === '1') {
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    $response = ['success' => false, 'message' => '', 'data' => null];
    
    try {
        // Назначение группы на ячейку
        if ($action === 'assign_group') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            $group_id = !empty($_POST['group_id']) ? intval($_POST['group_id']) : null;
            
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'student_group_id' => $group_id
                ], 'id = :id', ['id' => $schedule_id]);
                
                $response['success'] = true;
                $response['message'] = $group_id ? 'Группа назначена на ячейку' : 'Группа удалена с ячейки';
                $response['data'] = ['group_id' => $group_id];
            }
        }
        
        // Создание группы
        elseif ($action === 'create_group') {
            $name = trim($_POST['group_name'] ?? '');
            $subgroup_id = intval($_POST['subgroup_id'] ?? 0);
            $students = isset($_POST['students']) ? json_decode($_POST['students'], true) : [];
            
            if (empty($name) || $subgroup_id <= 0 || empty($students)) {
                $response['message'] = 'Заполните все поля и выберите хотя бы одного ученика';
            } else {
                $exists = $db->fetchOne(
                    "SELECT id FROM student_groups WHERE subgroup_id = :subgroup_id AND name = :name",
                    ['subgroup_id' => $subgroup_id, 'name' => $name]
                );
                
                if ($exists) {
                    $response['message'] = 'Группа с таким именем уже существует в этой подгруппе';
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
        
        // Получение групп для подгруппы
        elseif ($action === 'get_groups') {
            $subgroup_id = intval($_POST['subgroup_id'] ?? 0);
            $groups = $db->fetchAll("
                SELECT 
                    g.id, 
                    g.name,
                    COUNT(sgm.student_id) AS student_count
                FROM student_groups g
                LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                WHERE g.subgroup_id = :subgroup_id
                GROUP BY g.id
                ORDER BY g.name
            ", ['subgroup_id' => $subgroup_id]);
            
            $response['success'] = true;
            $response['data'] = $groups;
        }
        
        // Получение учеников группы
        elseif ($action === 'get_group_students') {
            $group_id = intval($_POST['group_id'] ?? 0);
            $students = $db->fetchAll("
                SELECT s.id, s.last_name, s.first_name, s.patronymic
                FROM student_group_members sgm
                JOIN students s ON sgm.student_id = s.id
                WHERE sgm.group_id = :group_id
                ORDER BY s.last_name, s.first_name
            ", ['group_id' => $group_id]);
            
            $response['success'] = true;
            $response['data'] = $students;
        }
        
        // Получение учеников с фильтром по классу
        elseif ($action === 'get_students') {
            $class_id = intval($_POST['class_id'] ?? 0);
            $sql = "SELECT id, last_name, first_name, patronymic FROM students";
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
        
    } catch (PDOException $e) {
        $response['message'] = 'Ошибка базы данных: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Группы — Расписание 27</title>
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
            padding: 16px 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        
        .groups-grid {
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .groups-grid table {
            min-width: 600px;
        }
        .groups-grid th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.85rem;
            border-bottom: 2px solid #dee2e6;
            position: sticky;
            top: 0;
            z-index: 10;
        }
        .groups-grid td {
            vertical-align: middle;
            padding: 8px;
        }
        .groups-grid .cell-content {
            min-height: 50px;
            padding: 4px;
            cursor: pointer;
            border-radius: 4px;
            transition: all 0.2s;
            position: relative;
        }
        .groups-grid .cell-content:hover {
            background: #f0f7ff;
        }
        .groups-grid .cell-content .group-name {
            font-weight: 600;
            font-size: 0.9rem;
        }
        .groups-grid .cell-content .group-count {
            font-size: 0.75rem;
            color: #6c757d;
        }
        .groups-grid .cell-content .empty {
            color: #dee2e6;
            font-size: 0.8rem;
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
        
        .no-results {
            padding: 60px 20px;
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
        
        .modal-lg-custom {
            max-width: 700px;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
            .modal-lg-custom { max-width: 100%; }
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
        
        .badge-group-assigned {
            background: #d1e7dd;
            color: #0f5132;
            font-size: 0.6rem;
            padding: 2px 6px;
            border-radius: 10px;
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
                <span class="text-muted small d-none d-sm-inline">Группы</span>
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
            <!--<a href="reports.php" class="nav-link">
                <i class="bi bi-file-earmark-text"></i> Отчёты
            </a>-->
            <a href="backup.php" class="nav-link"><i class="bi bi-file-earmark-text"></i> Резервные копии</a>
        </nav>
    </div>

    <!-- Main Content -->
    <div class="main-content fade-in" id="mainContent">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h4 class="mb-0"><i class="bi bi-people text-primary"></i> Группы учеников</h4>
                    <small class="text-muted">Назначение групп учеников на ячейки расписания</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="schedule.php<?= $view_class_id > 0 ? '?class_id=' . $view_class_id . '&template=' . urlencode($view_template) . '&schedule_name=' . urlencode($view_schedule_name) : '' ?>" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-table"></i> Вернуться к расписанию
                    </a>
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

            <!-- Groups Grid -->
            <?php if ($view_class_id > 0 && !empty($view_template) && !empty($class_subgroups) && !empty($template_lessons)): ?>
                
                <div class="schedule-name">
                    <div>
                        <span class="name"><i class="bi bi-people"></i> <?= htmlspecialchars($view_schedule_name ?: 'Расписание') ?></span>
                        <span class="info ms-3">
                            <i class="bi bi-building"></i> <?= $view_class_id ?> класс
                        </span>
                        <span class="info ms-2">
                            <i class="bi bi-clock"></i> <?= htmlspecialchars($view_template) ?>
                        </span>
                    </div>
                    <div>
                        <span class="text-muted small">
                            <i class="bi bi-info-circle"></i> Кликните по ячейке для управления группой
                        </span>
                    </div>
                </div>

                <div class="groups-grid">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0">
                            <thead>
                                <tr>
                                    <th style="min-width: 120px; position: sticky; left: 0; z-index: 11; background: #f8f9fa;">
                                        Урок
                                    </th>
                                    <?php foreach ($class_subgroups as $subgroup): ?>
                                        <th class="text-center" style="min-width: 150px;">
                                            <?= htmlspecialchars($subgroup['name']) ?>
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
                                        </td>
                                        <?php foreach ($class_subgroups as $subgroup): ?>
                                            <?php 
                                            $key = $lesson['id'] . '_' . $subgroup['id'];
                                            $cell = $schedule_data[$key] ?? null;
                                            ?>
                                            <td class="text-center align-middle">
                                                <div class="cell-content" 
                                                     data-schedule-id="<?= $cell ? $cell['id'] : '' ?>"
                                                     data-lesson-id="<?= $lesson['id'] ?>"
                                                     data-subgroup-id="<?= $subgroup['id'] ?>"
                                                     data-group-id="<?= $cell && $cell['student_group_id'] ? $cell['student_group_id'] : '' ?>"
                                                     onclick="openGroupModal(this)">
                                                    <?php if ($cell && $cell['student_group_id'] && $cell['group_name']): ?>
                                                        <div class="group-name"><?= htmlspecialchars($cell['group_name']) ?></div>
                                                        <div class="group-count">
                                                            <i class="bi bi-people"></i> 
                                                            <?php 
                                                            $count = $db->fetchOne(
                                                                "SELECT COUNT(*) AS count FROM student_group_members WHERE group_id = :id",
                                                                ['id' => $cell['student_group_id']]
                                                            );
                                                            echo $count['count'] ?? 0;
                                                            ?> уч.
                                                        </div>
                                                        <span class="badge-group-assigned">
                                                            <i class="bi bi-check-circle"></i> назначена
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="empty"><i class="bi bi-plus-circle"></i> Назначить группу</span>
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
                    <i class="bi bi-people" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Выберите параметры для просмотра</h5>
                    <p class="text-muted small">Выберите класс и шаблон уроков, чтобы управлять группами</p>
                    <p class="text-muted small">Или перейдите из <a href="schedule.php">расписания</a></p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Управление группой -->
    <!-- ============================================ -->
    <div class="modal fade" id="groupModal" tabindex="-1">
        <div class="modal-dialog modal-lg-custom">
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
                        <div id="existingGroups" style="max-height: 200px; overflow-y: auto;">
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
                        <i class="bi bi-trash"></i> Удалить группу с ячейки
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

            // ============ Group Modal ============
            const groupModal = new bootstrap.Modal(document.getElementById('groupModal'));
            let currentGroupElement = null;
            let currentGroupScheduleId = null;
            let currentGroupSubgroupId = null;
            let currentGroupId = null;
            let selectedStudents = [];

            const STORAGE_KEY = 'group_filter_class';

            window.openGroupModal = function(element) {
                currentGroupElement = element;
                currentGroupScheduleId = element.getAttribute('data-schedule-id') || '';
                currentGroupSubgroupId = element.getAttribute('data-subgroup-id') || '';
                currentGroupId = element.getAttribute('data-group-id') || '';
                
                document.getElementById('groupScheduleId').value = currentGroupScheduleId;
                document.getElementById('groupSubgroupId').value = currentGroupSubgroupId;
                document.getElementById('groupCurrentGroupId').value = currentGroupId;
                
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
                
                const formData = new FormData();
                formData.append('action', 'get_groups');
                formData.append('subgroup_id', currentGroupSubgroupId);
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const data = result.data;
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
                    }
                });
            }

            window.selectGroup = function(groupId, groupName) {
                if (!confirm('Назначить группу "' + groupName + '" на эту ячейку?')) return;
                
                const formData = new FormData();
                formData.append('action', 'assign_group');
                formData.append('schedule_id', currentGroupScheduleId);
                formData.append('group_id', groupId);
                
                const cell = currentGroupElement;
                if (cell) cell.style.opacity = '0.5';
                
                ajaxRequest(formData, function(result) {
                    if (result.success) {
                        updateCellDisplay(cell, groupId, groupName);
                        groupModal.hide();
                        showToast('Группа "' + groupName + '" назначена', 'success');
                    }
                    if (cell) cell.style.opacity = '1';
                });
            };

            function updateCellDisplay(cell, groupId, groupName) {
                if (!cell) return;
                cell.setAttribute('data-group-id', groupId);
                
                if (groupId && groupName) {
                    // Подсчитываем количество учеников в группе
                    const formData = new FormData();
                    formData.append('action', 'get_group_students');
                    formData.append('group_id', groupId);
                    
                    ajaxRequest(formData, function(result) {
                        if (result.success && result.data) {
                            const count = result.data.length;
                            cell.innerHTML = '<div class="group-name">' + escapeHtml(groupName) + '</div>' +
                                            '<div class="group-count"><i class="bi bi-people"></i> ' + count + ' уч.</div>' +
                                            '<span class="badge-group-assigned"><i class="bi bi-check-circle"></i> назначена</span>';
                        }
                    });
                } else {
                    cell.innerHTML = '<span class="empty"><i class="bi bi-plus-circle"></i> Назначить группу</span>';
                }
            }

            function escapeHtml(text) {
                if (!text) return '';
                const div = document.createElement('div');
                div.textContent = text;
                return div.innerHTML;
            }

            function loadStudents() {
                const container = document.getElementById('studentList');
                const classFilter = document.getElementById('groupFilterClass').value;
                
                localStorage.setItem(STORAGE_KEY, classFilter);
                
                const formData = new FormData();
                formData.append('action', 'get_students');
                formData.append('class_id', classFilter);
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const data = result.data;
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
                    }
                });
            }

            function loadGroupStudents() {
                const container = document.getElementById('groupStudentsList');
                if (!currentGroupId) {
                    container.innerHTML = '<p class="text-muted small">Нет выбранной группы</p>';
                    return;
                }
                
                const formData = new FormData();
                formData.append('action', 'get_group_students');
                formData.append('group_id', currentGroupId);
                
                ajaxRequest(formData, function(result) {
                    if (result.success && result.data) {
                        const data = result.data;
                        if (data.length === 0) {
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
                    }
                });
            }

            // ============ Create Group ============
            document.getElementById('createGroupBtn')?.addEventListener('click', function() {
                const groupName = document.getElementById('newGroupName').value.trim();
                const subgroupId = document.getElementById('groupSubgroupId').value;
                
                if (!groupName) {
                    showToast('Введите название группы', 'warning');
                    return;
                }
                
                const selected = [];
                document.querySelectorAll('.student-checkbox:checked').forEach(function(cb) {
                    selected.push(cb.value);
                });
                
                if (selected.length === 0) {
                    showToast('Выберите хотя бы одного ученика', 'warning');
                    return;
                }
                
                const formData = new FormData();
                formData.append('action', 'create_group');
                formData.append('group_name', groupName);
                formData.append('subgroup_id', subgroupId);
                formData.append('students', JSON.stringify(selected));
                
                ajaxRequest(formData, function(result) {
                    if (result.success) {
                        if (result.data) {
                            // Добавляем группу в список
                            const container = document.getElementById('existingGroups');
                            const listGroup = container.querySelector('.list-group');
                            if (listGroup) {
                                const btn = document.createElement('button');
                                btn.className = 'list-group-item list-group-item-action';
                                btn.setAttribute('onclick', 'selectGroup(' + result.data.id + ', \'' + result.data.name + '\')');
                                btn.innerHTML = result.data.name + ' <span class="badge bg-secondary float-end">' + 
                                                (result.data.student_count || 0) + ' уч.</span>';
                                listGroup.appendChild(btn);
                            } else {
                                loadGroups();
                            }
                            
                            // Назначаем созданную группу на ячейку
                            const formData2 = new FormData();
                            formData2.append('action', 'assign_group');
                            formData2.append('schedule_id', currentGroupScheduleId);
                            formData2.append('group_id', result.data.id);
                            
                            ajaxRequest(formData2, function(result2) {
                                if (result2.success) {
                                    updateCellDisplay(currentGroupElement, result.data.id, result.data.name);
                                    groupModal.hide();
                                    showToast('Группа "' + result.data.name + '" создана и назначена', 'success');
                                }
                            });
                        }
                        document.getElementById('newGroupName').value = '';
                        document.querySelectorAll('.student-checkbox:checked').forEach(function(cb) {
                            cb.checked = false;
                        });
                        selectedStudents = [];
                    }
                });
            });

            // ============ Remove Group ============
            document.getElementById('removeGroupBtn')?.addEventListener('click', function() {
                const groupId = document.getElementById('groupCurrentGroupId').value;
                if (!groupId) {
                    showToast('Нет выбранной группы', 'warning');
                    return;
                }
                
                if (!confirm('Снять группу с этой ячейки?')) return;
                
                const formData = new FormData();
                formData.append('action', 'assign_group');
                formData.append('schedule_id', currentGroupScheduleId);
                formData.append('group_id', '');
                
                const cell = currentGroupElement;
                if (cell) cell.style.opacity = '0.5';
                
                ajaxRequest(formData, function(result) {
                    if (result.success) {
                        updateCellDisplay(cell, null, null);
                        groupModal.hide();
                        showToast('Группа снята с ячейки', 'success');
                    }
                    if (cell) cell.style.opacity = '1';
                });
            });

            // ============ Filter change ============
            document.getElementById('groupFilterClass')?.addEventListener('change', function() {
                selectedStudents = [];
                loadStudents();
            });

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