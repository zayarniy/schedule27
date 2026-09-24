<?php
// classes.php - Управление классами (только числа 8-11)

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
// Параметры поиска и сортировки
// ============================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$sort = isset($_GET['sort']) ? $_GET['sort'] : 'class_number';
$order = isset($_GET['order']) && $_GET['order'] === 'desc' ? 'DESC' : 'ASC';

$allowedSortFields = ['class_number', 'id'];
if (!in_array($sort, $allowedSortFields)) {
    $sort = 'class_number';
}

// ============================================
// Обработка действий
// ============================================

// Добавление класса
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $class_number = intval($_POST['class_number'] ?? 0);
        
        if ($class_number < 8 || $class_number > 11) {
            $error = 'Некорректный номер класса (должен быть от 8 до 11)';
        } else {
            try {
                $db->insert('classes', [
                    'name' => (string)$class_number,
                    'class_number' => $class_number
                ]);
                $message = 'Класс успешно добавлен';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Класс с таким номером уже существует';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        }
    }
    
    // Редактирование класса
    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $class_number = intval($_POST['class_number'] ?? 0);
        
        if ($id > 0 && $class_number >= 8 && $class_number <= 11) {
            try {
                $db->update('classes', [
                    'name' => (string)$class_number,
                    'class_number' => $class_number
                ], 'id = :id', ['id' => $id]);
                $message = 'Класс успешно обновлён';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Класс с таким номером уже существует';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        } else {
            $error = 'Заполните все поля корректно';
        }
    }
    
    // Удаление класса
    elseif ($_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            // Проверяем, есть ли ученики в классе
            $students = $db->fetchOne("SELECT COUNT(*) AS count FROM students WHERE class_id = :id", ['id' => $id]);
            if ($students['count'] > 0) {
                $error = 'Невозможно удалить класс, в нём есть ученики';
            } else {
                // Проверяем, есть ли подгруппы
                $subgroups = $db->fetchOne("SELECT COUNT(*) AS count FROM subgroups WHERE class_id = :id", ['id' => $id]);
                if ($subgroups['count'] > 0) {
                    $error = 'Невозможно удалить класс, у него есть подгруппы';
                } else {
                    $db->delete('classes', 'id = :id', ['id' => $id]);
                    $message = 'Класс удалён';
                }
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
                $stmt = $db->getConnection()->prepare("
                    SELECT COUNT(*) AS count FROM students WHERE class_id IN ($placeholders)
                ");
                $stmt->execute($ids);
                $studentsCount = $stmt->fetch()['count'];
                
                if ($studentsCount > 0) {
                    $error = 'Невозможно удалить классы, в которых есть ученики';
                } else {
                    $stmt = $db->getConnection()->prepare("DELETE FROM classes WHERE id IN ($placeholders)");
                    $stmt->execute($ids);
                    $message = 'Выбранные классы удалены';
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
                
                $header = fgetcsv($handle, 1000, $delimiter);
                $hasHeader = $header && (strpos(strtolower(implode('', $header)), 'класс') !== false || 
                                         strpos(strtolower(implode('', $header)), 'номер') !== false);
                
                if ($hasHeader) {
                    $columns = array_map('strtolower', $header);
                } else {
                    $columns = ['class_number'];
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
                    
                    $class_number = intval($row['class_number'] ?? 0);
                    
                    if ($class_number < 8 || $class_number > 11) {
                        $errors[] = 'Пропущена строка: некорректный номер класса (должен быть от 8 до 11)';
                        continue;
                    }
                    
                    try {
                        $exists = $db->fetchOne("SELECT id FROM classes WHERE class_number = :number", ['number' => $class_number]);
                        if ($exists) {
                            $skipped++;
                            continue;
                        }
                        
                        $db->insert('classes', [
                            'name' => (string)$class_number,
                            'class_number' => $class_number
                        ]);
                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = 'Ошибка при импорте класса ' . $class_number . ': ' . $e->getMessage();
                    }
                }
                fclose($handle);
                
                $message = "Импорт завершён: добавлено $imported классов";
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
    $classes = $db->fetchAll("
        SELECT 
            c.class_number,
            COUNT(DISTINCT s.id) AS students_count,
            COUNT(DISTINCT sg.id) AS subgroups_count
        FROM classes c
        LEFT JOIN students s ON c.id = s.class_id
        LEFT JOIN subgroups sg ON c.id = sg.class_id
        GROUP BY c.id
        ORDER BY c.class_number
    ");
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="classes_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Номер класса', 'Количество учеников', 'Количество подгрупп']);
    
    foreach ($classes as $class) {
        fputcsv($output, [
            $class['class_number'],
            $class['students_count'] ?? 0,
            $class['subgroups_count'] ?? 0
        ]);
    }
    
    fclose($output);
    exit;
}

// ============================================
// Получение данных
// ============================================

$sql = "
    SELECT 
        c.*,
        COUNT(DISTINCT s.id) AS students_count,
        COUNT(DISTINCT sg.id) AS subgroups_count
    FROM classes c
    LEFT JOIN students s ON c.id = s.class_id
    LEFT JOIN subgroups sg ON c.id = sg.class_id
";

$where = [];
$params = [];

if (!empty($search)) {
    $where[] = "(c.name LIKE :search OR c.class_number LIKE :search)";
    $params['search'] = '%' . $search . '%';
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " GROUP BY c.id ORDER BY c." . $sort . " " . $order;

$classes = $db->fetchAll($sql, $params);

// ============================================
// Вспомогательная функция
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
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Классы — Расписание 27</title>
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
        
        .class-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
        }
        .class-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0,0,0,0.08);
        }
        .class-card .class-icon {
            font-size: 3rem;
            opacity: 0.6;
        }
        .class-card .class-number {
            font-size: 2.5rem;
            font-weight: 700;
            color: #0d6efd;
        }
        .class-card .class-stats {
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
        
        .color-1 .class-icon { color: #0d6efd; }
        .color-2 .class-icon { color: #198754; }
        .color-3 .class-icon { color: #dc3545; }
        .color-4 .class-icon { color: #ffc107; }
        .color-5 .class-icon { color: #6f42c1; }
        .color-6 .class-icon { color: #fd7e14; }
        .color-7 .class-icon { color: #20c997; }
        .color-8 .class-icon { color: #0dcaf0; }
        
        .no-results {
            padding: 60px 20px;
        }
        
        .highlight {
            background-color: #fff3cd;
            padding: 0 2px;
            border-radius: 2px;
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
                <span class="text-muted small d-none d-sm-inline">Классы</span>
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
                    <h4 class="mb-0"><i class="bi bi-building text-primary"></i> Классы</h4>
                    <small class="text-muted">Найдено: <?= count($classes) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv<?= !empty($search) ? '&search=' . urlencode($search) : '' ?>" class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addClassModal">
                        <i class="bi bi-plus-circle"></i> Добавить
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
                    <div class="position-relative flex-grow-1" style="min-width: 200px;">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" class="form-control search-input" name="search" 
                               placeholder="Поиск по номеру класса..." 
                               value="<?= htmlspecialchars($search) ?>"
                               id="searchInput">
                    </div>
                    
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-search"></i> Найти
                        </button>
                        <?php if (!empty($search)): ?>
                            <a href="classes.php" class="btn btn-outline-secondary btn-sm clear-btn">
                                <i class="bi bi-x-circle"></i> Сбросить
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
                
                <!-- Sort options -->
                <div class="mt-2 d-flex flex-wrap align-items-center gap-3">
                    <span class="text-muted small">Сортировка:</span>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'class_number', 'order' => ($sort == 'class_number' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'class_number' ? 'active' : '' ?>">
                        <i class="bi bi-sort-numeric-down"></i> По номеру
                        <?php if ($sort == 'class_number'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'id', 'order' => ($sort == 'id' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'id' ? 'active' : '' ?>">
                        <i class="bi bi-sort-numeric-down"></i> По ID
                        <?php if ($sort == 'id'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                </div>
            </div>

            <!-- Bulk Actions -->
            <?php if (!empty($classes)): ?>
            <div class="table-actions">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="selectAll">
                        <label class="form-check-label small" for="selectAll">Выбрать все</label>
                    </div>
                    <form method="POST" class="d-inline" id="bulkDeleteForm" onsubmit="return confirm('Удалить выбранные классы?')">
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

            <!-- Classes Grid -->
            <?php if (empty($classes)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-building" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">
                        <?= !empty($search) ? 'Классы не найдены' : 'Классы не добавлены' ?>
                    </h5>
                    <p class="text-muted small">
                        <?= !empty($search) ? 'Попробуйте изменить параметры поиска' : 'Нажмите «Добавить» или импортируйте из CSV' ?>
                    </p>
                    <?php if (!empty($search)): ?>
                        <a href="classes.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-left"></i> Вернуться к списку
                        </a>
                    <?php else: ?>
                        <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addClassModal">
                            <i class="bi bi-plus-circle"></i> Добавить первый класс
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php 
                    $colors = ['color-1', 'color-2', 'color-3', 'color-4', 'color-5', 'color-6', 'color-7', 'color-8'];
                    ?>
                    <?php foreach ($classes as $index => $class): ?>
                        <?php 
                        $colorClass = $colors[$index % count($colors)];
                        
                        // Подсветка совпадений в поиске
                        if (!empty($search)) {
                            $highlightedNumber = preg_replace('/(' . preg_quote($search, '/') . ')/iu', '<span class="highlight">$1</span>', $class['class_number']);
                        } else {
                            $highlightedNumber = $class['class_number'];
                        }
                        ?>
                        <div class="col-12 col-sm-6 col-md-4 col-lg-3">
                            <div class="card class-card h-100 <?= $colorClass ?>">
                                <div class="card-body text-center">
                                    <div class="class-icon">
                                        <i class="bi bi-building"></i>
                                    </div>
                                    <div class="class-number"><?= $highlightedNumber ?></div>
                                    <div class="class-stats mt-2">
                                        <span class="badge bg-primary bg-opacity-10 text-primary">
                                            <i class="bi bi-people"></i> <?= $class['students_count'] ?? 0 ?> уч.
                                        </span>
                                        <span class="badge bg-info bg-opacity-10 text-info">
                                            <i class="bi bi-layers"></i> <?= $class['subgroups_count'] ?? 0 ?> подгр.
                                        </span>
                                    </div>
                                    <div class="mt-2">
                                        <span class="stat-badge">ID: <?= $class['id'] ?></span>
                                    </div>
                                    <div class="mt-auto pt-2 d-flex justify-content-center gap-1">
                                        <button class="btn btn-outline-primary btn-sm" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#editClassModal"
                                                data-id="<?= $class['id'] ?>"
                                                data-number="<?= $class['class_number'] ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <?php if ($class['students_count'] == 0 && $class['subgroups_count'] == 0): ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Удалить <?= $class['class_number'] ?> класс?')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $class['id'] ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button class="btn btn-outline-secondary btn-sm" disabled title="Класс содержит учеников или подгруппы">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                        <div class="form-check mt-1">
                                            <input class="form-check-input class-checkbox" type="checkbox" 
                                                   name="class_ids[]" value="<?= $class['id'] ?>"
                                                   <?= ($class['students_count'] > 0 || $class['subgroups_count'] > 0) ? 'disabled' : '' ?>>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Добавить класс -->
    <!-- ============================================ -->
    <div class="modal fade" id="addClassModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Добавить класс</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        
                        <div class="mb-3">
                            <label for="classNumberAdd" class="form-label">Номер класса <span class="text-danger">*</span></label>
                            <select class="form-select" id="classNumberAdd" name="class_number" required>
                                <option value="">Выберите номер</option>
                                <option value="8">8</option>
                                <option value="9">9</option>
                                <option value="10">10</option>
                                <option value="11">11</option>
                            </select>
                            <small class="text-muted">Классы с 8 по 11</small>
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
    <!-- Modal: Редактировать класс -->
    <!-- ============================================ -->
    <div class="modal fade" id="editClassModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать класс</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" id="editClassId">
                        
                        <div class="mb-3">
                            <label for="classNumberEdit" class="form-label">Номер класса <span class="text-danger">*</span></label>
                            <select class="form-select" id="classNumberEdit" name="class_number" required>
                                <option value="8">8</option>
                                <option value="9">9</option>
                                <option value="10">10</option>
                                <option value="11">11</option>
                            </select>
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
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт классов из CSV</h5>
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
                        
                        <div class="mt-3">
                            <p class="text-muted small mb-1"><i class="bi bi-info-circle"></i> Формат CSV:</p>
                            <ul class="text-muted small">
                                <li>Колонка: <strong>Номер класса</strong></li>
                                <li>Заголовок <strong>обязателен</strong></li>
                                <li>Разделители: запятая, точка с запятой, табуляция</li>
                                <li>Допустимые значения: 8, 9, 10, 11</li>
                                <li>Дубликаты будут пропущены</li>
                            </ul>
                            <a href="?export=csv" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-download"></i> Скачать пример CSV
                            </a>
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
            const editModal = document.getElementById('editClassModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    document.getElementById('editClassId').value = button.getAttribute('data-id');
                    document.getElementById('classNumberEdit').value = button.getAttribute('data-number');
                });
            }

            // ============ Select All ============
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.class-checkbox:not([disabled])');
            const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
            const selectedCount = document.getElementById('selectedCount');

            function updateBulkActions() {
                const checked = document.querySelectorAll('.class-checkbox:checked');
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
                    const allCheckboxes = document.querySelectorAll('.class-checkbox:not([disabled])');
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