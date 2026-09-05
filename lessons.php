<?php
// lessons.php - Управление шаблонами уроков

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
// Параметры поиска и фильтрации
// ============================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterDay = isset($_GET['filter_day']) ? intval($_GET['filter_day']) : 0;
$sort = isset($_GET['sort']) ? $_GET['sort'] : 'name';
$order = isset($_GET['order']) && $_GET['order'] === 'desc' ? 'DESC' : 'ASC';

$allowedSortFields = ['name', 'day_of_week', 'lesson_order', 'start_time'];
if (!in_array($sort, $allowedSortFields)) {
    $sort = 'name';
}

// Дни недели
$daysOfWeek = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

// ============================================
// Обработка действий
// ============================================

// Добавление урока
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $name = trim($_POST['name'] ?? '');
        $day_of_week = intval($_POST['day_of_week'] ?? 0);
        $lesson_number = trim($_POST['lesson_number'] ?? '');
        $lesson_order = intval($_POST['lesson_order'] ?? 0);
        $start_time = $_POST['start_time'] ?? '';
        $end_time = $_POST['end_time'] ?? '';
        $description = trim($_POST['description'] ?? '');
        
        if (empty($name) || $day_of_week < 1 || $day_of_week > 7 || empty($lesson_number) || empty($start_time) || empty($end_time)) {
            $error = 'Заполните все обязательные поля';
        } elseif ($start_time >= $end_time) {
            $error = 'Время начала должно быть меньше времени окончания';
        } else {
            try {
                // Если lesson_order не указан, вычисляем автоматически
                if ($lesson_order <= 0) {
                    $maxOrder = $db->fetchOne(
                        "SELECT MAX(lesson_order) AS max_order FROM lesson_templates WHERE name = :name AND day_of_week = :day",
                        ['name' => $name, 'day' => $day_of_week]
                    );
                    $lesson_order = ($maxOrder['max_order'] ?? 0) + 1;
                }
                
                $db->insert('lesson_templates', [
                    'name' => $name,
                    'day_of_week' => $day_of_week,
                    'lesson_number' => $lesson_number,
                    'lesson_order' => $lesson_order,
                    'start_time' => $start_time,
                    'end_time' => $end_time,
                    'description' => $description ?: null
                ]);
                $message = 'Урок успешно добавлен';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Такой урок уже существует в этом шаблоне';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        }
    }
    
    // Редактирование урока
    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $day_of_week = intval($_POST['day_of_week'] ?? 0);
        $lesson_number = trim($_POST['lesson_number'] ?? '');
        $lesson_order = intval($_POST['lesson_order'] ?? 0);
        $start_time = $_POST['start_time'] ?? '';
        $end_time = $_POST['end_time'] ?? '';
        $description = trim($_POST['description'] ?? '');
        
        if ($id > 0 && !empty($name) && $day_of_week >= 1 && $day_of_week <= 7 && !empty($lesson_number) && !empty($start_time) && !empty($end_time)) {
            if ($start_time >= $end_time) {
                $error = 'Время начала должно быть меньше времени окончания';
            } else {
                try {
                    $db->update('lesson_templates', [
                        'name' => $name,
                        'day_of_week' => $day_of_week,
                        'lesson_number' => $lesson_number,
                        'lesson_order' => $lesson_order,
                        'start_time' => $start_time,
                        'end_time' => $end_time,
                        'description' => $description ?: null
                    ], 'id = :id', ['id' => $id]);
                    $message = 'Урок успешно обновлён';
                } catch (PDOException $e) {
                    if ($e->getCode() == 23000) {
                        $error = 'Такой урок уже существует в этом шаблоне';
                    } else {
                        $error = 'Ошибка: ' . $e->getMessage();
                    }
                }
            }
        } else {
            $error = 'Заполните все обязательные поля';
        }
    }
    
    // Удаление урока
    elseif ($_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            // Проверяем, используется ли шаблон в расписании
            $used = $db->fetchOne(
                "SELECT COUNT(*) AS count FROM schedule WHERE template_id = :id",
                ['id' => $id]
            );
            
            if ($used['count'] > 0) {
                $error = 'Невозможно удалить урок, он используется в расписании';
            } else {
                $db->delete('lesson_templates', 'id = :id', ['id' => $id]);
                $message = 'Урок удалён';
            }
        } catch (PDOException $e) {
            $error = 'Ошибка: ' . $e->getMessage();
        }
    }
    
    // Массовое удаление
    elseif ($_POST['action'] === 'delete_multiple' && isset($_POST['ids'])) {
        $ids = array_map('intval', $_POST['ids']);
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                // Проверяем, используются ли уроки в расписании
                $stmt = $db->getConnection()->prepare("
                    SELECT COUNT(*) AS count FROM schedule WHERE template_id IN ($placeholders)
                ");
                $stmt->execute($ids);
                $usedCount = $stmt->fetch()['count'];
                
                if ($usedCount > 0) {
                    $error = 'Невозможно удалить уроки, которые используются в расписании';
                } else {
                    $stmt = $db->getConnection()->prepare("DELETE FROM lesson_templates WHERE id IN ($placeholders)");
                    $stmt->execute($ids);
                    $message = 'Выбранные уроки удалены';
                }
            } catch (PDOException $e) {
                $error = 'Ошибка удаления: ' . $e->getMessage();
            }
        }
    }
    
    // Импорт CSV
    elseif ($_POST['action'] === 'import' && isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['csv_file'];
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($extension !== 'csv') {
            $error = 'Пожалуйста, загрузите файл в формате CSV';
        } else {
            $handle = fopen($file['tmp_name'], 'r');
            if ($handle !== false) {
                $firstLine = fgets($handle);
                rewind($handle);
                $delimiter = detectCsvDelimiter($firstLine);
                
                $imported = 0;
                $skipped = 0;
                $errors = [];
                
                // Читаем заголовок
                $header = fgetcsv($handle, 1000, $delimiter);
                $hasHeader = $header && (strpos(strtolower(implode('', $header)), 'шаблон') !== false || 
                                         strpos(strtolower(implode('', $header)), 'название') !== false);
                
                if ($hasHeader) {
                    $columns = array_map('strtolower', $header);
                } else {
                    $columns = ['name', 'day_of_week', 'lesson_number', 'lesson_order', 'start_time', 'end_time', 'description'];
                    rewind($handle);
                    fgetcsv($handle, 1000, $delimiter);
                }
                
                while (($data = fgetcsv($handle, 1000, $delimiter)) !== false) {
                    if (empty(array_filter($data))) {
                        continue;
                    }
                    
                    $row = [];
                    foreach ($columns as $index => $col) {
                        $row[$col] = trim($data[$index] ?? '');
                    }
                    
                    $name = $row['name'] ?? '';
                    $day_of_week = intval($row['day_of_week'] ?? 0);
                    $lesson_number = $row['lesson_number'] ?? '';
                    $lesson_order = intval($row['lesson_order'] ?? 0);
                    $start_time = $row['start_time'] ?? '';
                    $end_time = $row['end_time'] ?? '';
                    $description = $row['description'] ?? '';
                    
                    if (empty($name) || $day_of_week < 1 || $day_of_week > 7 || empty($lesson_number) || empty($start_time) || empty($end_time)) {
                        $errors[] = 'Пропущена строка: некорректные данные';
                        continue;
                    }
                    
                    if ($start_time >= $end_time) {
                        $errors[] = 'Пропущена строка: время начала больше времени окончания';
                        continue;
                    }
                    
                    try {
                        // Проверяем, существует ли уже
                        $exists = $db->fetchOne(
                            "SELECT id FROM lesson_templates WHERE name = :name AND day_of_week = :day AND lesson_order = :order",
                            ['name' => $name, 'day' => $day_of_week, 'order' => $lesson_order]
                        );
                        
                        if ($exists) {
                            $skipped++;
                            continue;
                        }
                        
                        $db->insert('lesson_templates', [
                            'name' => $name,
                            'day_of_week' => $day_of_week,
                            'lesson_number' => $lesson_number,
                            'lesson_order' => $lesson_order,
                            'start_time' => $start_time,
                            'end_time' => $end_time,
                            'description' => $description ?: null
                        ]);
                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = 'Ошибка при импорте: ' . $e->getMessage();
                    }
                }
                fclose($handle);
                
                $message = "Импорт завершён: добавлено $imported уроков";
                if ($skipped > 0) {
                    $message .= ", пропущено (уже существуют): $skipped";
                }
                if (!empty($errors)) {
                    $error = implode('; ', array_slice($errors, 0, 5));
                    if (count($errors) > 5) {
                        $error .= ' и ещё ' . (count($errors) - 5) . ' ошибок';
                    }
                }
            } else {
                $error = 'Не удалось открыть файл';
            }
        }
    }
}

// ============================================
// Экспорт CSV
// ============================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $lessons = $db->fetchAll("
        SELECT 
            name,
            day_of_week,
            lesson_number,
            lesson_order,
            start_time,
            end_time,
            description
        FROM lesson_templates
        ORDER BY name, day_of_week, lesson_order
    ");
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="lessons_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Название шаблона', 'День недели (1-7)', 'Номер урока', 'Порядок', 'Время начала', 'Время окончания', 'Описание']);
    
    foreach ($lessons as $lesson) {
        fputcsv($output, [
            $lesson['name'],
            $lesson['day_of_week'],
            $lesson['lesson_number'],
            $lesson['lesson_order'],
            $lesson['start_time'],
            $lesson['end_time'],
            $lesson['description'] ?? ''
        ]);
    }
    
    fclose($output);
    exit;
}

// ============================================
// Получение данных с фильтрацией и поиском
// ============================================

$sql = "
    SELECT 
        *,
        (SELECT COUNT(*) FROM schedule WHERE template_id = lesson_templates.id) AS used_count
    FROM lesson_templates
";

$where = [];
$params = [];

if (!empty($search)) {
    $where[] = "(name LIKE :search OR lesson_number LIKE :search OR description LIKE :search)";
    $params['search'] = '%' . $search . '%';
}

if ($filterDay > 0) {
    $where[] = "day_of_week = :day";
    $params['day'] = $filterDay;
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " ORDER BY " . $sort . " " . $order;

$lessons = $db->fetchAll($sql, $params);

// ============================================
// Вспомогательные функции
// ============================================
function detectCsvDelimiter($line) {
    $delimiters = [',', ';', "\t", '|'];
    $counts = [];
    foreach ($delimiters as $delimiter) {
        $counts[$delimiter] = substr_count($line, $delimiter);
    }
    arsort($counts);
    return key($counts);
}

function getDayName($day) {
    $days = [
        1 => 'Пн',
        2 => 'Вт',
        3 => 'Ср',
        4 => 'Чт',
        5 => 'Пт',
        6 => 'Сб',
        7 => 'Вс'
    ];
    return $days[$day] ?? $day;
}

function getFullDayName($day) {
    $days = [
        1 => 'Понедельник',
        2 => 'Вторник',
        3 => 'Среда',
        4 => 'Четверг',
        5 => 'Пятница',
        6 => 'Суббота',
        7 => 'Воскресенье'
    ];
    return $days[$day] ?? $day;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Уроки — Расписание 27</title>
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
        
        .lesson-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
        }
        .lesson-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0,0,0,0.08);
        }
        .lesson-card .lesson-icon {
            font-size: 2rem;
            opacity: 0.5;
        }
        .lesson-card .lesson-name {
            font-size: 1rem;
            font-weight: 600;
        }
        .lesson-card .lesson-time {
            font-size: 0.9rem;
            color: #0d6efd;
        }
        .lesson-card .lesson-number {
            font-size: 1.2rem;
            font-weight: 700;
            color: #6c757d;
        }
        .lesson-card .lesson-day {
            font-size: 0.8rem;
            color: #6c757d;
        }
        
        .stat-badge {
            background: #f8f9fa;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.75rem;
            color: #6c757d;
        }
        
        .badge-used {
            font-size: 0.65rem;
            padding: 2px 8px;
        }
        
        /* Search & Filter */
        .filter-section {
            background: #fff;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .filter-section .search-input {
            border-radius: 20px;
            padding-left: 36px;
        }
        .filter-section .search-icon {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #6c757d;
        }
        .filter-section .filter-select {
            border-radius: 20px;
        }
        .filter-section .clear-btn {
            border-radius: 20px;
        }
        
        .sort-link {
            color: #495057;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 0.85rem;
        }
        .sort-link:hover {
            color: var(--primary-color);
        }
        .sort-link.active {
            color: var(--primary-color);
            font-weight: 600;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
            .filter-section .d-flex {
                flex-direction: column;
                gap: 8px;
            }
            .filter-section .d-flex > * {
                width: 100%;
            }
        }
        
        .sidebar-overlay {
            display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.4); z-index: 999;
        }
        .sidebar-overlay.show { display: block; }
        
        .csv-import-drop {
            border: 2px dashed #dee2e6;
            border-radius: 12px;
            padding: 30px 20px;
            text-align: center;
            transition: all 0.3s;
            cursor: pointer;
        }
        .csv-import-drop:hover,
        .csv-import-drop.dragover {
            border-color: var(--primary-color);
            background: rgba(13, 110, 253, 0.05);
        }
        .csv-import-drop i {
            font-size: 2.5rem;
            color: #6c757d;
        }
        
        .fade-in {
            animation: fadeIn 0.3s ease;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .table-actions {
            background: #fff;
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        
        .color-1 .lesson-icon { color: #0d6efd; }
        .color-2 .lesson-icon { color: #198754; }
        .color-3 .lesson-icon { color: #dc3545; }
        .color-4 .lesson-icon { color: #ffc107; }
        .color-5 .lesson-icon { color: #6f42c1; }
        .color-6 .lesson-icon { color: #fd7e14; }
        .color-7 .lesson-icon { color: #20c997; }
        .color-8 .lesson-icon { color: #0dcaf0; }
        
        .no-results {
            padding: 60px 20px;
        }
        
        .highlight {
            background-color: #fff3cd;
            padding: 0 2px;
            border-radius: 2px;
        }
        
        .template-group {
            margin-bottom: 30px;
        }
        .template-group .template-header {
            background: #fff;
            border-radius: 12px;
            padding: 12px 20px;
            margin-bottom: 15px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
            border-left: 4px solid var(--primary-color);
        }
        .template-group .template-header h6 {
            margin: 0;
            font-weight: 600;
        }
        .template-group .template-header .badge {
            font-size: 0.7rem;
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
                <span class="text-muted small d-none d-sm-inline">Уроки</span>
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
        <nav class="nav flex-column">
            <a href="dashboard.html" class="nav-link active">
                <i class="bi bi-house"></i> Главная
            </a>
            <a href="teachers.php" class="nav-link">
                <i class="bi bi-person-badge"></i> Учителя
            </a>
            <a href="students.php" class="nav-link">
                <i class="bi bi-person-rolodex"></i> Ученики
            </a>
            <a href="classes.php" class="nav-link">
                <i class="bi bi-building"></i> Классы
            </a>
            <a href="subgroups.php" class="nav-link">
                <i class="bi bi-layers"></i> Подгруппы
            </a>
            <a href="schedule.php" class="nav-link">
                <i class="bi bi-table"></i> Расписание
            </a>
            <a href="rooms.php" class="nav-link">
                <i class="bi bi-door-closed"></i> Кабинеты
            </a>
            <a href="subjects.php" class="nav-link">
                <i class="bi bi-book"></i> Предметы
            </a>
            <a href="lesson_templates.php" class="nav-link">
                <i class="bi bi-book"></i> Уроки
            </a>
            <hr class="mx-3">
            <a href="reports.php" class="nav-link">
                <i class="bi bi-file-earmark-text"></i> Отчёты
            </a>
        </nav>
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
                    <h4 class="mb-0"><i class="bi bi-clock text-primary"></i> Шаблоны уроков</h4>
                    <small class="text-muted">Найдено: <?= count($lessons) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $filterDay > 0 ? '&filter_day=' . $filterDay : '' ?>" class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addLessonModal">
                        <i class="bi bi-plus-circle"></i> Добавить урок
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

            <!-- Search & Filter -->
            <div class="filter-section">
                <form method="GET" id="filterForm" class="d-flex flex-wrap gap-2 align-items-center">
                    <div class="position-relative flex-grow-1" style="min-width: 180px;">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" class="form-control search-input" name="search" 
                               placeholder="Поиск по названию шаблона..." 
                               value="<?= htmlspecialchars($search) ?>"
                               id="searchInput">
                    </div>
                    
                    <div style="min-width: 150px;">
                        <select class="form-select filter-select" name="filter_day" id="filterDay">
                            <option value="0">Все дни</option>
                            <option value="1" <?= $filterDay == 1 ? 'selected' : '' ?>>Понедельник</option>
                            <option value="2" <?= $filterDay == 2 ? 'selected' : '' ?>>Вторник</option>
                            <option value="3" <?= $filterDay == 3 ? 'selected' : '' ?>>Среда</option>
                            <option value="4" <?= $filterDay == 4 ? 'selected' : '' ?>>Четверг</option>
                            <option value="5" <?= $filterDay == 5 ? 'selected' : '' ?>>Пятница</option>
                            <option value="6" <?= $filterDay == 6 ? 'selected' : '' ?>>Суббота</option>
                            <option value="7" <?= $filterDay == 7 ? 'selected' : '' ?>>Воскресенье</option>
                        </select>
                    </div>
                    
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-search"></i> Найти
                        </button>
                        <?php if (!empty($search) || $filterDay > 0): ?>
                            <a href="lessons.php" class="btn btn-outline-secondary btn-sm clear-btn">
                                <i class="bi bi-x-circle"></i> Сбросить
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
                
                <!-- Sort options -->
                <div class="mt-2 d-flex flex-wrap align-items-center gap-3">
                    <span class="text-muted small">Сортировка:</span>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'name', 'order' => ($sort == 'name' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'name' ? 'active' : '' ?>">
                        <i class="bi bi-sort-alpha-down"></i> По шаблону
                        <?php if ($sort == 'name'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'day_of_week', 'order' => ($sort == 'day_of_week' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'day_of_week' ? 'active' : '' ?>">
                        <i class="bi bi-sort-numeric-down"></i> По дню недели
                        <?php if ($sort == 'day_of_week'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'lesson_order', 'order' => ($sort == 'lesson_order' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'lesson_order' ? 'active' : '' ?>">
                        <i class="bi bi-sort-numeric-down"></i> По порядку
                        <?php if ($sort == 'lesson_order'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'start_time', 'order' => ($sort == 'start_time' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'start_time' ? 'active' : '' ?>">
                        <i class="bi bi-sort-numeric-down"></i> По времени
                        <?php if ($sort == 'start_time'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                </div>
            </div>

            <!-- Bulk Actions -->
            <?php if (!empty($lessons)): ?>
            <div class="table-actions">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="selectAll">
                        <label class="form-check-label small" for="selectAll">Выбрать все</label>
                    </div>
                    <form method="POST" class="d-inline" id="bulkDeleteForm" onsubmit="return confirm('Удалить выбранные уроки?')">
                        <input type="hidden" name="action" value="delete_multiple">
                        <input type="hidden" name="ids[]" id="bulkIds" value="">
                        <button type="submit" class="btn btn-outline-danger btn-sm" id="bulkDeleteBtn" disabled>
                            <i class="bi bi-trash"></i> Удалить выбранные
                        </button>
                    </form>
                    <span class="text-muted small ms-auto" id="selectedCount">Выбрано: 0</span>
                </div>
            </div>
            <?php endif; ?>

            <!-- Lessons Grid -->
            <?php if (empty($lessons)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-clock" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">
                        <?= !empty($search) || $filterDay > 0 ? 'Уроки не найдены' : 'Уроки не добавлены' ?>
                    </h5>
                    <p class="text-muted small">
                        <?= !empty($search) || $filterDay > 0 ? 'Попробуйте изменить параметры поиска' : 'Нажмите «Добавить урок» или импортируйте из CSV' ?>
                    </p>
                    <?php if (!empty($search) || $filterDay > 0): ?>
                        <a href="lessons.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-left"></i> Вернуться к списку
                        </a>
                    <?php else: ?>
                        <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addLessonModal">
                            <i class="bi bi-plus-circle"></i> Добавить первый урок
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php
                // Группируем уроки по шаблонам и дням недели
                $grouped = [];
                foreach ($lessons as $lesson) {
                    $key = $lesson['name'] . '_' . $lesson['day_of_week'];
                    if (!isset($grouped[$key])) {
                        $grouped[$key] = [
                            'name' => $lesson['name'],
                            'day_of_week' => $lesson['day_of_week'],
                            'day_name' => getFullDayName($lesson['day_of_week']),
                            'lessons' => []
                        ];
                    }
                    $grouped[$key]['lessons'][] = $lesson;
                }
                
                // Сортируем по дню недели
                uasort($grouped, function($a, $b) {
                    if ($a['day_of_week'] == $b['day_of_week']) {
                        return strcmp($a['name'], $b['name']);
                    }
                    return $a['day_of_week'] - $b['day_of_week'];
                });
                ?>
                
                <?php foreach ($grouped as $group): ?>
                    <div class="template-group">
                        <div class="template-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div>
                                <h6><i class="bi bi-calendar3"></i> <?= htmlspecialchars($group['name']) ?></h6>
                                <span class="badge bg-primary bg-opacity-10 text-primary">
                                    <i class="bi bi-clock"></i> <?= $group['day_name'] ?>
                                </span>
                                <span class="badge bg-secondary bg-opacity-10 text-secondary">
                                    <i class="bi bi-list"></i> <?= count($group['lessons']) ?> уроков
                                </span>
                            </div>
                        </div>
                        
                        <div class="row g-3">
                            <?php 
                            $colors = ['color-1', 'color-2', 'color-3', 'color-4', 'color-5', 'color-6', 'color-7', 'color-8'];
                            foreach ($group['lessons'] as $index => $lesson): 
                                $colorClass = $colors[$index % count($colors)];
                            ?>
                                <div class="col-12 col-sm-6 col-md-4 col-lg-3">
                                    <div class="card lesson-card h-100 <?= $colorClass ?>">
                                        <div class="card-body text-center">
                                            <div class="lesson-icon">
                                                <i class="bi bi-clock"></i>
                                            </div>
                                            <div class="lesson-number"><?= htmlspecialchars($lesson['lesson_number']) ?></div>
                                            <div class="lesson-name"><?= htmlspecialchars($lesson['name']) ?></div>
                                            <div class="lesson-time">
                                                <i class="bi bi-hourglass-split"></i>
                                                <?= substr($lesson['start_time'], 0, 5) ?> - <?= substr($lesson['end_time'], 0, 5) ?>
                                            </div>
                                            <?php if ($lesson['description']): ?>
                                                <div class="lesson-day mt-1">
                                                    <small><?= htmlspecialchars($lesson['description']) ?></small>
                                                </div>
                                            <?php endif; ?>
                                            <div class="mt-2">
                                                <span class="stat-badge">Порядок: <?= $lesson['lesson_order'] ?></span>
                                                <?php if ($lesson['used_count'] > 0): ?>
                                                    <span class="badge bg-warning bg-opacity-10 text-warning badge-used">
                                                        <i class="bi bi-calendar"></i> В расписании
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="mt-auto pt-2 d-flex justify-content-center gap-1">
                                                <button class="btn btn-outline-primary btn-sm" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#editLessonModal"
                                                        data-id="<?= $lesson['id'] ?>"
                                                        data-name="<?= htmlspecialchars($lesson['name']) ?>"
                                                        data-day="<?= $lesson['day_of_week'] ?>"
                                                        data-number="<?= htmlspecialchars($lesson['lesson_number']) ?>"
                                                        data-order="<?= $lesson['lesson_order'] ?>"
                                                        data-start="<?= $lesson['start_time'] ?>"
                                                        data-end="<?= $lesson['end_time'] ?>"
                                                        data-description="<?= htmlspecialchars($lesson['description'] ?? '') ?>">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <?php if ($lesson['used_count'] == 0): ?>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Удалить урок <?= htmlspecialchars($lesson['lesson_number']) ?>?')">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?= $lesson['id'] ?>">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <button class="btn btn-outline-secondary btn-sm" disabled title="Урок используется в расписании">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                <?php endif; ?>
                                                <div class="form-check mt-1">
                                                    <input class="form-check-input lesson-checkbox" type="checkbox" 
                                                           name="lesson_ids[]" value="<?= $lesson['id'] ?>"
                                                           <?= $lesson['used_count'] > 0 ? 'disabled' : '' ?>>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Добавить урок -->
    <!-- ============================================ -->
    <div class="modal fade" id="addLessonModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Добавить урок</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        
                        <div class="mb-3">
                            <label for="lessonNameAdd" class="form-label">Название шаблона <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="lessonNameAdd" name="name" 
                                   placeholder="Например: Стандартный, Понедельник_8А" required autofocus>
                            <small class="text-muted">Шаблон может содержать несколько уроков</small>
                        </div>
                        
                        <div class="mb-3">
                            <label for="dayAdd" class="form-label">День недели <span class="text-danger">*</span></label>
                            <select class="form-select" id="dayAdd" name="day_of_week" required>
                                <option value="">Выберите день</option>
                                <option value="1">Понедельник</option>
                                <option value="2">Вторник</option>
                                <option value="3">Среда</option>
                                <option value="4">Четверг</option>
                                <option value="5">Пятница</option>
                                <option value="6">Суббота</option>
                                <option value="7">Воскресенье</option>
                            </select>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="numberAdd" class="form-label">Номер урока <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="numberAdd" name="lesson_number" 
                                       placeholder="1, 2, 3-4, 6-7" required>
                                <small class="text-muted">Можно указывать сдвоенные: 3-4</small>
                            </div>
                            <div class="col-md-6">
                                <label for="orderAdd" class="form-label">Порядок</label>
                                <input type="number" class="form-control" id="orderAdd" name="lesson_order" 
                                       placeholder="Оставьте пустым для авто" min="1">
                                <small class="text-muted">Автоматически, если не указан</small>
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-1">
                            <div class="col-md-6">
                                <label for="startAdd" class="form-label">Время начала <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="startAdd" name="start_time" required>
                            </div>
                            <div class="col-md-6">
                                <label for="endAdd" class="form-label">Время окончания <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="endAdd" name="end_time" required>
                            </div>
                        </div>
                        
                        <div class="mt-3">
                            <label for="descAdd" class="form-label">Описание</label>
                            <input type="text" class="form-control" id="descAdd" name="description" 
                                   placeholder="Например: Сдвоенная лабораторная работа">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-primary">Добавить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Редактировать урок -->
    <!-- ============================================ -->
    <div class="modal fade" id="editLessonModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать урок</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" id="editLessonId">
                        
                        <div class="mb-3">
                            <label for="lessonNameEdit" class="form-label">Название шаблона <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="lessonNameEdit" name="name" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="dayEdit" class="form-label">День недели <span class="text-danger">*</span></label>
                            <select class="form-select" id="dayEdit" name="day_of_week" required>
                                <option value="1">Понедельник</option>
                                <option value="2">Вторник</option>
                                <option value="3">Среда</option>
                                <option value="4">Четверг</option>
                                <option value="5">Пятница</option>
                                <option value="6">Суббота</option>
                                <option value="7">Воскресенье</option>
                            </select>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="numberEdit" class="form-label">Номер урока <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="numberEdit" name="lesson_number" required>
                            </div>
                            <div class="col-md-6">
                                <label for="orderEdit" class="form-label">Порядок <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" id="orderEdit" name="lesson_order" required min="1">
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-1">
                            <div class="col-md-6">
                                <label for="startEdit" class="form-label">Время начала <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="startEdit" name="start_time" required>
                            </div>
                            <div class="col-md-6">
                                <label for="endEdit" class="form-label">Время окончания <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="endEdit" name="end_time" required>
                            </div>
                        </div>
                        
                        <div class="mt-3">
                            <label for="descEdit" class="form-label">Описание</label>
                            <input type="text" class="form-control" id="descEdit" name="description" placeholder="Например: Сдвоенная лабораторная работа">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-warning">Сохранить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Импорт CSV -->
    <!-- ============================================ -->
    <div class="modal fade" id="importModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт уроков из CSV</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="import">
                        
                        <div class="csv-import-drop" id="dropZone">
                            <i class="bi bi-file-earmark-spreadsheet"></i>
                            <p class="mt-2 mb-0"><strong>Перетащите CSV-файл сюда</strong></p>
                            <p class="text-muted small">или нажмите для выбора файла</p>
                            <input type="file" class="d-none" id="csvFileInput" name="csv_file" accept=".csv">
                            <div id="fileInfo" class="d-none mt-2">
                                <span class="badge bg-success" id="fileName"></span>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="removeFile">
                                    <i class="bi bi-x"></i>
                                </button>
                            </div>
                        </div>
                        
                        <div class="mt-4">
                            <h6 class="text-muted"><i class="bi bi-info-circle"></i> Формат CSV:</h6>
                            <ul class="text-muted small">
                                <li>Колонки: <strong>Название шаблона, День недели (1-7), Номер урока, Порядок, Время начала, Время окончания, Описание</strong></li>
                                <li>Заголовок <strong>обязателен</strong></li>
                                <li>Разделители: запятая, точка с запятой, табуляция</li>
                                <li>Дубликаты будут пропущены</li>
                            </ul>
                            
                            <hr>
                            <h6 class="text-muted"><i class="bi bi-file-earmark-text"></i> Пример CSV:</h6>
                            <pre class="bg-light p-3 rounded small" style="font-size: 0.8rem; overflow-x: auto;">
Название шаблона,День недели (1-7),Номер урока,Порядок,Время начала,Время окончания,Описание
Стандартный,1,1,1,09:00:00,09:45:00,
Стандартный,1,2,2,09:55:00,10:40:00,
Стандартный,1,3,3,10:50:00,11:35:00,
Стандартный,1,4,4,11:45:00,12:30:00,
Стандартный,1,5,5,12:40:00,13:25:00,
Стандартный,1,6,6,13:35:00,14:20:00,
Стандартный,1,7,7,14:30:00,15:15:00,
Стандартный,1,8,8,15:25:00,16:10:00,
Понедельник_8А,1,1,1,09:00:00,09:45:00,
Понедельник_8А,1,2,2,09:55:00,10:40:00,
Понедельник_8А,1,3-4,3,10:50:00,12:20:00,Сдвоенная физика
Понедельник_8А,1,5,4,13:00:00,13:45:00,Обед сдвинут
Понедельник_8А,1,7-8,6,14:50:00,16:20:00,Сдвоенная физкультура</pre>
                            
                            <div class="mt-2">
                                <a href="?export=csv" class="btn btn-outline-secondary btn-sm">
                                    <i class="bi bi-download"></i> Скачать пример CSV
                                </a>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-success" id="importBtn" disabled>
                            <i class="bi bi-upload"></i> Импортировать
                        </button>
                    </div>
                </form>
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

            // ============ Edit Modal ============
            const editModal = document.getElementById('editLessonModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    
                    document.getElementById('editLessonId').value = button.getAttribute('data-id');
                    document.getElementById('lessonNameEdit').value = button.getAttribute('data-name');
                    document.getElementById('dayEdit').value = button.getAttribute('data-day');
                    document.getElementById('numberEdit').value = button.getAttribute('data-number');
                    document.getElementById('orderEdit').value = button.getAttribute('data-order');
                    document.getElementById('startEdit').value = button.getAttribute('data-start');
                    document.getElementById('endEdit').value = button.getAttribute('data-end');
                    document.getElementById('descEdit').value = button.getAttribute('data-description') || '';
                });
            }

            // ============ Select All ============
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.lesson-checkbox:not([disabled])');
            const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
            const selectedCount = document.getElementById('selectedCount');

            function updateBulkActions() {
                const checked = document.querySelectorAll('.lesson-checkbox:checked');
                const count = checked.length;
                
                if (selectedCount) {
                    selectedCount.textContent = 'Выбрано: ' + count;
                }
                
                if (bulkDeleteBtn) {
                    bulkDeleteBtn.disabled = count === 0;
                }
                
                const ids = Array.from(checked).map(function(cb) { return cb.value; });
                const bulkIds = document.getElementById('bulkIds');
                if (bulkIds) {
                    bulkIds.value = ids.join(',');
                }
            }

            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    const allCheckboxes = document.querySelectorAll('.lesson-checkbox:not([disabled])');
                    allCheckboxes.forEach(function(cb) {
                        cb.checked = selectAll.checked;
                    });
                    updateBulkActions();
                });
            }

            checkboxes.forEach(function(cb) {
                cb.addEventListener('change', updateBulkActions);
            });

            updateBulkActions();

            // ============ CSV Import ============
            const dropZone = document.getElementById('dropZone');
            const fileInput = document.getElementById('csvFileInput');
            const fileInfo = document.getElementById('fileInfo');
            const fileName = document.getElementById('fileName');
            const removeFile = document.getElementById('removeFile');
            const importBtn = document.getElementById('importBtn');

            if (dropZone) {
                dropZone.addEventListener('click', function() {
                    fileInput.click();
                });

                dropZone.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.classList.add('dragover');
                });

                dropZone.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                });

                dropZone.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                    
                    if (e.dataTransfer.files.length > 0) {
                        const file = e.dataTransfer.files[0];
                        if (file.name.toLowerCase().endsWith('.csv')) {
                            fileInput.files = e.dataTransfer.files;
                            handleFileSelect(file);
                        } else {
                            alert('Пожалуйста, загрузите файл в формате CSV');
                        }
                    }
                });
            }

            if (fileInput) {
                fileInput.addEventListener('change', function() {
                    if (this.files.length > 0) {
                        handleFileSelect(this.files[0]);
                    }
                });
            }

            function handleFileSelect(file) {
                fileName.textContent = file.name + ' (' + (file.size / 1024).toFixed(1) + ' КБ)';
                fileInfo.classList.remove('d-none');
                importBtn.disabled = false;
            }

            if (removeFile) {
                removeFile.addEventListener('click', function() {
                    fileInput.value = '';
                    fileInfo.classList.add('d-none');
                    importBtn.disabled = true;
                });
            }

            // ============ Auto-dismiss alerts ============
            setTimeout(function() {
                document.querySelectorAll('.alert-dismissible').forEach(function(alert) {
                    const closeBtn = alert.querySelector('.btn-close');
                    if (closeBtn) {
                        closeBtn.click();
                    }
                });
            }, 5000);

            // ============ Auto-submit on Enter in search ============
            const searchInput = document.getElementById('searchInput');
            if (searchInput) {
                searchInput.addEventListener('keypress', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        document.getElementById('filterForm').submit();
                    }
                });
            }

        })();
    </script>
</body>
</html>