<?php
// subgroups.php - Управление подгруппами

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
$filterClass = isset($_GET['filter_class']) ? intval($_GET['filter_class']) : 0;
$sort = isset($_GET['sort']) ? $_GET['sort'] : 'name';
$order = isset($_GET['order']) && $_GET['order'] === 'desc' ? 'DESC' : 'ASC';

$allowedSortFields = ['name', 'id', 'class_name'];
if (!in_array($sort, $allowedSortFields)) {
    $sort = 'name';
}

// ============================================
// Обработка действий
// ============================================

// Добавление подгруппы
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $name = trim($_POST['name'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);

        if (empty($name) || $class_id <= 0) {
            $error = 'Заполните все поля';
        } else {
            try {
                $db->insert('subgroups', [
                    'name' => $name,
                    'class_id' => $class_id
                ]);
                $message = 'Подгруппа успешно добавлена';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Подгруппа с таким названием уже существует в этом классе';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        }
    }

    // Редактирование подгруппы
    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);

        if ($id > 0 && !empty($name) && $class_id > 0) {
            try {
                $db->update('subgroups', [
                    'name' => $name,
                    'class_id' => $class_id
                ], 'id = :id', ['id' => $id]);
                $message = 'Подгруппа успешно обновлена';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Подгруппа с таким названием уже существует в этом классе';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        } else {
            $error = 'Заполните все поля';
        }
    }

    // Удаление подгруппы
    elseif ($_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            // Проверяем, используется ли подгруппа в расписании
            $used = $db->fetchOne(
                "SELECT COUNT(*) AS count FROM schedule WHERE subgroup_id = :id",
                ['id' => $id]
            );

            if ($used['count'] > 0) {
                $error = 'Невозможно удалить подгруппу, она используется в расписании';
            } else {
                $db->delete('subgroups', 'id = :id', ['id' => $id]);
                $message = 'Подгруппа удалена';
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
                // Проверяем, используются ли подгруппы в расписании
                $stmt = $db->getConnection()->prepare("
                    SELECT COUNT(*) AS count FROM schedule WHERE subgroup_id IN ($placeholders)
                ");
                $stmt->execute($ids);
                $usedCount = $stmt->fetch()['count'];

                if ($usedCount > 0) {
                    $error = 'Невозможно удалить подгруппы, которые используются в расписании';
                } else {
                    $stmt = $db->getConnection()->prepare("DELETE FROM subgroups WHERE id IN ($placeholders)");
                    $stmt->execute($ids);
                    $message = 'Выбранные подгруппы удалены';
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
                $hasHeader = $header && (strpos(strtolower(implode('', $header)), 'подгруппа') !== false ||
                    strpos(strtolower(implode('', $header)), 'название') !== false);

                if ($hasHeader) {
                    $columns = array_map('strtolower', $header);
                } else {
                    $columns = ['name', 'class_name'];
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
                    $className = $row['class_name'] ?? '';

                    if (empty($name) || empty($className)) {
                        $errors[] = 'Пропущена строка: некорректные данные';
                        continue;
                    }

                    try {
                        // Находим класс (по номеру класса)
                        $class = $db->fetchOne("SELECT id FROM classes WHERE class_number = :number", ['number' => intval($className)]);
                        if (!$class) {
                            $errors[] = 'Класс "' . $className . '" не найден';
                            continue;
                        }

                        // Проверяем, существует ли подгруппа
                        $exists = $db->fetchOne(
                            "SELECT id FROM subgroups WHERE name = :name AND class_id = :class_id",
                            ['name' => $name, 'class_id' => $class['id']]
                        );

                        if ($exists) {
                            $skipped++;
                            continue;
                        }

                        $db->insert('subgroups', [
                            'name' => $name,
                            'class_id' => $class['id']
                        ]);
                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = 'Ошибка при импорте "' . $name . '": ' . $e->getMessage();
                    }
                }
                fclose($handle);

                $message = "Импорт завершён: добавлено $imported подгрупп";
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
    $subgroups = $db->fetchAll("
        SELECT 
            sg.name AS subgroup_name,
            c.class_number AS class_number,
            COUNT(DISTINCT s.id) AS students_count
        FROM subgroups sg
        LEFT JOIN classes c ON sg.class_id = c.id
        LEFT JOIN student_groups stg ON sg.id = stg.subgroup_id
        LEFT JOIN student_group_members sgm ON stg.id = sgm.group_id
        LEFT JOIN students s ON sgm.student_id = s.id
        GROUP BY sg.id
        ORDER BY c.class_number, sg.name
    ");

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="subgroups_' . date('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Название подгруппы', 'Класс', 'Количество учеников']);

    foreach ($subgroups as $subgroup) {
        fputcsv($output, [
            $subgroup['subgroup_name'],
            $subgroup['class_number'],
            $subgroup['students_count'] ?? 0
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
        sg.*,
        c.class_number,
        COUNT(DISTINCT s.id) AS students_count,
        (SELECT COUNT(*) FROM schedule WHERE subgroup_id = sg.id) AS schedule_count
    FROM subgroups sg
    LEFT JOIN classes c ON sg.class_id = c.id
    LEFT JOIN student_groups stg ON sg.id = stg.subgroup_id
    LEFT JOIN student_group_members sgm ON stg.id = sgm.group_id
    LEFT JOIN students s ON sgm.student_id = s.id
";

$where = [];
$params = [];

if (!empty($search)) {
    $where[] = "(sg.name LIKE :search OR c.class_number LIKE :search)";
    $params['search'] = '%' . $search . '%';
}

if ($filterClass > 0) {
    $where[] = "sg.class_id = :class_id";
    $params['class_id'] = $filterClass;
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " GROUP BY sg.id ORDER BY " . ($sort == 'class_name' ? 'c.class_number' : 'sg.' . $sort) . " " . $order;

$subgroups = $db->fetchAll($sql, $params);

// ============================================
// Получение данных для фильтров
// ============================================
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");

// ============================================
// Вспомогательная функция
// ============================================
function detectCsvDelimiter($line)
{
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
    <title>Подгруппы — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root {
            --primary-color: #0d6efd;
            --sidebar-width: 250px;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f8f9fa;
        }

        .navbar-brand {
            font-weight: 700;
            font-size: 1.2rem;
        }

        .navbar-brand i {
            color: #0d6efd;
        }

        .sidebar {
            position: fixed;
            top: 56px;
            left: 0;
            bottom: 0;
            width: var(--sidebar-width);
            background: #fff;
            border-right: 1px solid #dee2e6;
            padding: 20px 0;
            overflow-y: auto;
            transition: transform 0.3s ease;
            z-index: 1000;
        }

        .sidebar .nav-link {
            color: #495057;
            padding: 10px 20px;
            border-radius: 0;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .sidebar .nav-link:hover {
            background-color: #e9ecef;
            color: var(--primary-color);
        }

        .sidebar .nav-link.active {
            background-color: var(--primary-color);
            color: #fff;
        }

        .sidebar .nav-link i {
            font-size: 1.2rem;
            width: 24px;
            text-align: center;
        }

        .main-content {
            margin-left: var(--sidebar-width);
            padding: 20px;
            margin-top: 56px;
            min-height: calc(100vh - 56px);
        }

        .subgroup-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
        }

        .subgroup-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
        }

        .subgroup-card .subgroup-icon {
            font-size: 2.5rem;
            opacity: 0.5;
        }

        .subgroup-card .subgroup-name {
            font-size: 1.1rem;
            font-weight: 600;
        }

        .subgroup-card .subgroup-class {
            font-size: 0.85rem;
            color: #0d6efd;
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
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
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
            .sidebar {
                transform: translateX(-100%);
            }

            .sidebar.show {
                transform: translateX(0);
            }

            .main-content {
                margin-left: 0;
                padding: 15px;
            }

            .navbar-toggler {
                border: none;
                padding: 0.5rem;
            }

            .navbar-toggler:focus {
                box-shadow: none;
            }

            .filter-section .d-flex {
                flex-direction: column;
                gap: 8px;
            }

            .filter-section .d-flex>* {
                width: 100%;
            }
        }

        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.4);
            z-index: 999;
        }

        .sidebar-overlay.show {
            display: block;
        }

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
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .table-actions {
            background: #fff;
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
        }

        .color-1 .subgroup-icon {
            color: #0d6efd;
        }

        .color-2 .subgroup-icon {
            color: #198754;
        }

        .color-3 .subgroup-icon {
            color: #dc3545;
        }

        .color-4 .subgroup-icon {
            color: #ffc107;
        }

        .color-5 .subgroup-icon {
            color: #6f42c1;
        }

        .color-6 .subgroup-icon {
            color: #fd7e14;
        }

        .color-7 .subgroup-icon {
            color: #20c997;
        }

        .color-8 .subgroup-icon {
            color: #0dcaf0;
        }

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
                <span class="text-muted small d-none d-sm-inline">Подгруппы</span>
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
            <a href="view_schedule.php" class="nav-link"><i class="bi bi-eye"></i> Просмотр расписания</a>
            <!--<a href="reports.php" class="nav-link">
                <i class="bi bi-file-earmark-text"></i> Отчёты
            </a>-->
            <a href="backup.php" class="nav-link"><i class="bi bi-file-earmark-text"></i> Резервные копии</a>
        </nav>

    </div>

    <!-- Main Content -->
    <div class="main-content fade-in">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h4 class="mb-0"><i class="bi bi-layers text-primary"></i> Подгруппы</h4>
                    <small class="text-muted">Найдено: <?= count($subgroups) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $filterClass > 0 ? '&filter_class=' . $filterClass : '' ?>"
                        class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addSubgroupModal">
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
                    <div class="position-relative flex-grow-1" style="min-width: 180px;">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" class="form-control search-input" name="search"
                            placeholder="Поиск по названию..." value="<?= htmlspecialchars($search) ?>"
                            id="searchInput">
                    </div>

                    <div style="min-width: 150px;">
                        <select class="form-select filter-select" name="filter_class" id="filterClass">
                            <option value="0">Все классы</option>
                            <?php foreach ($classes as $class): ?>
                                <option value="<?= $class['id'] ?>" <?= $filterClass == $class['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($class['class_number']) ?> класс
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-search"></i> Найти
                        </button>
                        <?php if (!empty($search) || $filterClass > 0): ?>
                            <a href="subgroups.php" class="btn btn-outline-secondary btn-sm clear-btn">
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
                        <i class="bi bi-sort-alpha-down"></i> По названию
                        <?php if ($sort == 'name'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'class_name', 'order' => ($sort == 'class_name' && $order == 'ASC') ? 'desc' : 'asc'])) ?>"
                        class="sort-link <?= $sort == 'class_name' ? 'active' : '' ?>">
                        <i class="bi bi-sort-alpha-down"></i> По классу
                        <?php if ($sort == 'class_name'): ?>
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
            <?php if (!empty($subgroups)): ?>
                <div class="table-actions">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="selectAll">
                            <label class="form-check-label small" for="selectAll">Выбрать все</label>
                        </div>
                        <form method="POST" class="d-inline" id="bulkDeleteForm"
                            onsubmit="return confirm('Удалить выбранные подгруппы?')">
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

            <!-- Subgroups Grid -->
            <?php if (empty($subgroups)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-layers" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">
                        <?= !empty($search) || $filterClass > 0 ? 'Подгруппы не найдены' : 'Подгруппы не добавлены' ?>
                    </h5>
                    <p class="text-muted small">
                        <?= !empty($search) || $filterClass > 0 ? 'Попробуйте изменить параметры поиска' : 'Нажмите «Добавить» или импортируйте из CSV' ?>
                    </p>
                    <?php if (!empty($search) || $filterClass > 0): ?>
                        <a href="subgroups.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-left"></i> Вернуться к списку
                        </a>
                    <?php else: ?>
                        <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addSubgroupModal">
                            <i class="bi bi-plus-circle"></i> Добавить первую подгруппу
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php
                    $colors = ['color-1', 'color-2', 'color-3', 'color-4', 'color-5', 'color-6', 'color-7', 'color-8'];
                    ?>
                    <?php foreach ($subgroups as $index => $subgroup): ?>
                        <?php
                        $colorClass = $colors[$index % count($colors)];

                        // Подсветка совпадений в поиске
                        if (!empty($search)) {
                            $highlightedName = preg_replace('/(' . preg_quote($search, '/') . ')/iu', '<span class="highlight">$1</span>', htmlspecialchars($subgroup['name']));
                            $highlightedClass = preg_replace('/(' . preg_quote($search, '/') . ')/iu', '<span class="highlight">$1</span>', $subgroup['class_number']);
                        } else {
                            $highlightedName = htmlspecialchars($subgroup['name']);
                            $highlightedClass = $subgroup['class_number'];
                        }
                        ?>
                        <div class="col-12 col-sm-6 col-md-4 col-lg-3">
                            <div class="card subgroup-card h-100 <?= $colorClass ?>">
                                <div class="card-body text-center">
                                    <div class="subgroup-icon">
                                        <i class="bi bi-layers"></i>
                                    </div>
                                    <div class="subgroup-name"><?= $highlightedName ?></div>
                                    <div class="subgroup-class">
                                        <i class="bi bi-building"></i> <?= $highlightedClass ?> класс
                                    </div>
                                    <div class="mt-2 d-flex justify-content-center gap-2 flex-wrap">
                                        <?php if ($subgroup['students_count'] > 0): ?>
                                            <span class="badge bg-success bg-opacity-10 text-success">
                                                <i class="bi bi-people"></i> <?= $subgroup['students_count'] ?> уч.
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($subgroup['schedule_count'] > 0): ?>
                                            <span class="badge bg-warning bg-opacity-10 text-warning">
                                                <i class="bi bi-calendar"></i> <?= $subgroup['schedule_count'] ?> зан.
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mt-2">
                                        <span class="stat-badge">ID: <?= $subgroup['id'] ?></span>
                                    </div>
                                    <div class="mt-auto pt-2 d-flex justify-content-center gap-1">
                                        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal"
                                            data-bs-target="#editSubgroupModal" data-id="<?= $subgroup['id'] ?>"
                                            data-name="<?= htmlspecialchars($subgroup['name']) ?>"
                                            data-class="<?= $subgroup['class_id'] ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <?php if ($subgroup['schedule_count'] == 0): ?>
                                            <form method="POST" class="d-inline"
                                                onsubmit="return confirm('Удалить подгруппу <?= htmlspecialchars($subgroup['name']) ?>?')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $subgroup['id'] ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button class="btn btn-outline-secondary btn-sm" disabled
                                                title="Подгруппа используется в расписании">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                        <div class="form-check mt-1">
                                            <input class="form-check-input subgroup-checkbox" type="checkbox"
                                                name="subgroup_ids[]" value="<?= $subgroup['id'] ?>"
                                                <?= $subgroup['schedule_count'] > 0 ? 'disabled' : '' ?>>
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
    <!-- Modal: Добавить подгруппу -->
    <!-- ============================================ -->
    <div class="modal fade" id="addSubgroupModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Добавить подгруппу</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">

                        <div class="mb-3">
                            <label for="subgroupNameAdd" class="form-label">Название подгруппы <span
                                    class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="subgroupNameAdd" name="name"
                                placeholder="Например: 8.1, 8.2, 8 мед" required autofocus>
                            <small class="text-muted">Уникальное название в рамках класса</small>
                        </div>

                        <div class="mb-3">
                            <label for="subgroupClassAdd" class="form-label">Класс <span
                                    class="text-danger">*</span></label>
                            <select class="form-select" id="subgroupClassAdd" name="class_id" required>
                                <option value="">Выберите класс</option>
                                <?php foreach ($classes as $class): ?>
                                    <option value="<?= $class['id'] ?>">
                                        <?= htmlspecialchars($class['class_number']) ?> класс
                                    </option>
                                <?php endforeach; ?>
                            </select>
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
    <!-- Modal: Редактировать подгруппу -->
    <!-- ============================================ -->
    <div class="modal fade" id="editSubgroupModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать подгруппу</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" id="editSubgroupId">

                        <div class="mb-3">
                            <label for="subgroupNameEdit" class="form-label">Название подгруппы <span
                                    class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="subgroupNameEdit" name="name" required>
                        </div>

                        <div class="mb-3">
                            <label for="subgroupClassEdit" class="form-label">Класс <span
                                    class="text-danger">*</span></label>
                            <select class="form-select" id="subgroupClassEdit" name="class_id" required>
                                <option value="">Выберите класс</option>
                                <?php foreach ($classes as $class): ?>
                                    <option value="<?= $class['id'] ?>">
                                        <?= htmlspecialchars($class['class_number']) ?> класс
                                    </option>
                                <?php endforeach; ?>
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
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт подгрупп из CSV</h5>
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
                                <li>Колонки: <strong>Название подгруппы, Класс</strong></li>
                                <li>Заголовок <strong>обязателен</strong></li>
                                <li>Разделители: запятая, точка с запятой, табуляция</li>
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
        (function () {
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

            document.querySelectorAll('.sidebar .nav-link').forEach(function (link) {
                link.addEventListener('click', function () {
                    if (window.innerWidth < 768) {
                        closeMenu();
                    }
                });
            });

            window.addEventListener('resize', function () {
                if (window.innerWidth >= 768) {
                    closeMenu();
                }
            });

            // ============ Edit Modal ============
            const editModal = document.getElementById('editSubgroupModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function (event) {
                    const button = event.relatedTarget;
                    document.getElementById('editSubgroupId').value = button.getAttribute('data-id');
                    document.getElementById('subgroupNameEdit').value = button.getAttribute('data-name');
                    document.getElementById('subgroupClassEdit').value = button.getAttribute('data-class');
                });
            }

            // ============ Select All ============
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.subgroup-checkbox:not([disabled])');
            const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
            const selectedCount = document.getElementById('selectedCount');

            function updateBulkActions() {
                const checked = document.querySelectorAll('.subgroup-checkbox:checked');
                const count = checked.length;

                if (selectedCount) {
                    selectedCount.textContent = 'Выбрано: ' + count;
                }

                if (bulkDeleteBtn) {
                    bulkDeleteBtn.disabled = count === 0;
                }

                const ids = Array.from(checked).map(function (cb) { return cb.value; });
                const bulkIds = document.getElementById('bulkIds');
                if (bulkIds) {
                    bulkIds.value = ids.join(',');
                }
            }

            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    const allCheckboxes = document.querySelectorAll('.subgroup-checkbox:not([disabled])');
                    allCheckboxes.forEach(function (cb) {
                        cb.checked = selectAll.checked;
                    });
                    updateBulkActions();
                });
            }

            checkboxes.forEach(function (cb) {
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
                dropZone.addEventListener('click', function () {
                    fileInput.click();
                });

                dropZone.addEventListener('dragover', function (e) {
                    e.preventDefault();
                    this.classList.add('dragover');
                });

                dropZone.addEventListener('dragleave', function (e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                });

                dropZone.addEventListener('drop', function (e) {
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
                fileInput.addEventListener('change', function () {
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
                removeFile.addEventListener('click', function () {
                    fileInput.value = '';
                    fileInfo.classList.add('d-none');
                    importBtn.disabled = true;
                });
            }

            // ============ Auto-dismiss alerts ============
            setTimeout(function () {
                document.querySelectorAll('.alert-dismissible').forEach(function (alert) {
                    const closeBtn = alert.querySelector('.btn-close');
                    if (closeBtn) {
                        closeBtn.click();
                    }
                });
            }, 5000);

            // ============ Auto-submit on Enter in search ============
            const searchInput = document.getElementById('searchInput');
            if (searchInput) {
                searchInput.addEventListener('keypress', function (e) {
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