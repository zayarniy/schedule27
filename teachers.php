<?php
// teachers.php - Управление учителями

require_once 'auth.php';
requireAccess();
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
$filterSubject = isset($_GET['filter_subject']) ? intval($_GET['filter_subject']) : 0;
$sort = isset($_GET['sort']) ? $_GET['sort'] : 'last_name';
$order = isset($_GET['order']) && $_GET['order'] === 'desc' ? 'DESC' : 'ASC';

$allowedSortFields = ['last_name', 'first_name', 'id'];
if (!in_array($sort, $allowedSortFields)) {
    $sort = 'last_name';
}

// ============================================
// Обработка действий
// ============================================

// Добавление учителя
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $last_name = trim($_POST['last_name'] ?? '');
        $first_name = trim($_POST['first_name'] ?? '');
        $patronymic = trim($_POST['patronymic'] ?? '');
        $main_room_id = !empty($_POST['main_room_id']) ? intval($_POST['main_room_id']) : null;
        $info = !empty($_POST['info']) ? $_POST['info'] : null;
        $subjects = $_POST['subjects'] ?? [];

        if (empty($last_name) || empty($first_name)) {
            $error = 'Фамилия и имя обязательны для заполнения';
        } else {
            try {
                $teacherId = $db->insert('teachers', [
                    'last_name' => $last_name,
                    'first_name' => $first_name,
                    'patronymic' => $patronymic ?: null,
                    'main_room_id' => $main_room_id,
                    'info' => $info ? json_encode(['additional' => $info]) : null
                ]);

                if (!empty($subjects)) {
                    foreach ($subjects as $subjectId) {
                        $db->insert('teacher_subjects', [
                            'teacher_id' => $teacherId,
                            'subject_id' => intval($subjectId)
                        ]);
                    }
                }

                $message = 'Учитель успешно добавлен';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }

    // Редактирование учителя
    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $last_name = trim($_POST['last_name'] ?? '');
        $first_name = trim($_POST['first_name'] ?? '');
        $patronymic = trim($_POST['patronymic'] ?? '');
        $main_room_id = !empty($_POST['main_room_id']) ? intval($_POST['main_room_id']) : null;
        $info = !empty($_POST['info']) ? $_POST['info'] : null;
        $subjects = $_POST['subjects'] ?? [];

        if ($id > 0 && !empty($last_name) && !empty($first_name)) {
            try {
                $db->update('teachers', [
                    'last_name' => $last_name,
                    'first_name' => $first_name,
                    'patronymic' => $patronymic ?: null,
                    'main_room_id' => $main_room_id,
                    'info' => $info ? json_encode(['additional' => $info]) : null
                ], 'id = :id', ['id' => $id]);

                $db->delete('teacher_subjects', 'teacher_id = :id', ['id' => $id]);
                if (!empty($subjects)) {
                    foreach ($subjects as $subjectId) {
                        $db->insert('teacher_subjects', [
                            'teacher_id' => $id,
                            'subject_id' => intval($subjectId)
                        ]);
                    }
                }

                $message = 'Учитель успешно обновлён';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        } else {
            $error = 'Заполните все обязательные поля';
        }
    }

    // Удаление учителя
    elseif ($_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            $db->delete('teacher_subjects', 'teacher_id = :id', ['id' => $id]);
            $db->delete('teachers', 'id = :id', ['id' => $id]);
            $message = 'Учитель удалён';
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                $error = 'Невозможно удалить учителя, так как он используется в расписании';
            } else {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }

    // Массовое удаление (ИСПРАВЛЕНО)
    elseif ($_POST['action'] === 'delete_multiple' && isset($_POST['ids'])) {
        // ids приходит как строка с запятыми, разделяем
        $idsString = $_POST['ids'] ?? '';
        $ids = array_map('intval', explode(',', $idsString));
        $ids = array_filter($ids, function ($id) {
            return $id > 0; });

        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                // Удаляем связи с предметами
                $stmt = $db->getConnection()->prepare("DELETE FROM teacher_subjects WHERE teacher_id IN ($placeholders)");
                $stmt->execute($ids);
                // Удаляем учителей
                $stmt = $db->getConnection()->prepare("DELETE FROM teachers WHERE id IN ($placeholders)");
                $stmt->execute($ids);
                $message = 'Выбранные учителя удалены';
            } catch (PDOException $e) {
                $error = 'Ошибка удаления: ' . $e->getMessage();
            }
        } else {
            $error = 'Не выбраны учителя для удаления';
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
                $hasHeader = $header && (strpos(strtolower(implode('', $header)), 'фамилия') !== false);

                if ($hasHeader) {
                    $columns = array_map('strtolower', $header);
                } else {
                    $columns = ['last_name', 'first_name', 'patronymic', 'subjects', 'main_room'];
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

                    $last_name = $row['last_name'] ?? '';
                    $first_name = $row['first_name'] ?? '';
                    $patronymic = $row['patronymic'] ?? '';
                    $subjectsStr = $row['subjects'] ?? '';
                    $main_room = $row['main_room'] ?? '';

                    if (empty($last_name) || empty($first_name)) {
                        $errors[] = 'Пропущена строка: фамилия или имя пустые';
                        continue;
                    }

                    try {
                        $exists = $db->fetchOne(
                            "SELECT id FROM teachers WHERE last_name = :last_name AND first_name = :first_name",
                            ['last_name' => $last_name, 'first_name' => $first_name]
                        );

                        if ($exists) {
                            $skipped++;
                            continue;
                        }

                        $roomId = null;
                        if (!empty($main_room)) {
                            $room = $db->fetchOne("SELECT id FROM rooms WHERE name = :name", ['name' => $main_room]);
                            if ($room) {
                                $roomId = $room['id'];
                            }
                        }

                        $teacherId = $db->insert('teachers', [
                            'last_name' => $last_name,
                            'first_name' => $first_name,
                            'patronymic' => $patronymic ?: null,
                            'main_room_id' => $roomId,
                            'info' => null
                        ]);

                        if (!empty($subjectsStr)) {
                            $subjectNames = array_map('trim', explode(',', $subjectsStr));
                            foreach ($subjectNames as $subjectName) {
                                if (!empty($subjectName)) {
                                    $subject = $db->fetchOne("SELECT id FROM subjects WHERE name = :name", ['name' => $subjectName]);
                                    if ($subject) {
                                        $db->insert('teacher_subjects', [
                                            'teacher_id' => $teacherId,
                                            'subject_id' => $subject['id']
                                        ]);
                                    }
                                }
                            }
                        }

                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = 'Ошибка при импорте "' . $last_name . ' ' . $first_name . '": ' . $e->getMessage();
                    }
                }
                fclose($handle);

                $message = "Импорт завершён: добавлено $imported учителей";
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
    $teachers = $db->fetchAll("
        SELECT 
            t.id,
            t.last_name,
            t.first_name,
            t.patronymic,
            r.name AS main_room,
            GROUP_CONCAT(s.name ORDER BY s.name SEPARATOR ', ') AS subjects
        FROM teachers t
        LEFT JOIN rooms r ON t.main_room_id = r.id
        LEFT JOIN teacher_subjects ts ON t.id = ts.teacher_id
        LEFT JOIN subjects s ON ts.subject_id = s.id
        GROUP BY t.id
        ORDER BY t.last_name, t.first_name
    ");

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="teachers_' . date('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Фамилия', 'Имя', 'Отчество', 'Предметы', 'Основной кабинет']);

    foreach ($teachers as $teacher) {
        fputcsv($output, [
            $teacher['last_name'],
            $teacher['first_name'],
            $teacher['patronymic'] ?? '',
            $teacher['subjects'] ?? '',
            $teacher['main_room'] ?? ''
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
        t.*,
        r.name AS main_room_name,
        GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') AS subjects_list,
        GROUP_CONCAT(DISTINCT s.id ORDER BY s.name SEPARATOR ',') AS subject_ids
    FROM teachers t
    LEFT JOIN rooms r ON t.main_room_id = r.id
    LEFT JOIN teacher_subjects ts ON t.id = ts.teacher_id
    LEFT JOIN subjects s ON ts.subject_id = s.id
";

$where = [];
$params = [];

if (!empty($search)) {
    $where[] = "(t.last_name LIKE :search OR t.first_name LIKE :search OR t.patronymic LIKE :search 
                OR CONCAT_WS(' ', t.last_name, t.first_name, t.patronymic) LIKE :search 
                OR CONCAT_WS(' ', t.last_name, t.first_name) LIKE :search)";
    $params['search'] = '%' . $search . '%';
}

if ($filterSubject > 0) {
    $where[] = "t.id IN (SELECT teacher_id FROM teacher_subjects WHERE subject_id = :subject_id)";
    $params['subject_id'] = $filterSubject;
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " GROUP BY t.id ORDER BY t." . $sort . " " . $order;

$teachers = $db->fetchAll($sql, $params);

// Проверяем, используется ли учитель в расписании
foreach ($teachers as &$teacher) {
    $used = $db->fetchOne(
        "SELECT COUNT(*) AS count FROM schedule WHERE teacher_id = :id",
        ['id' => $teacher['id']]
    );
    $teacher['used_in_schedule'] = ($used['count'] ?? 0) > 0;
}

// ============================================
// Получение данных для фильтров
// ============================================
$rooms = $db->fetchAll("SELECT * FROM rooms ORDER BY name");
$subjects = $db->fetchAll("SELECT * FROM subjects ORDER BY name");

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
    <title>Учителя — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        /* ... стили такие же как были ... */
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

        .teacher-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
        }

        .teacher-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
        }

        .teacher-card .teacher-avatar {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            font-weight: 600;
            color: #fff;
            margin: 0 auto;
        }

        .teacher-card .teacher-name {
            font-size: 1rem;
            font-weight: 600;
            margin-top: 8px;
        }

        .teacher-card .teacher-subjects {
            font-size: 0.8rem;
            color: #6c757d;
        }

        .teacher-card .teacher-room {
            font-size: 0.75rem;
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

            .teacher-card .teacher-avatar {
                width: 50px;
                height: 50px;
                font-size: 1.2rem;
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

        .color-1 {
            background: linear-gradient(135deg, #0d6efd, #0a58ca);
        }

        .color-2 {
            background: linear-gradient(135deg, #198754, #157347);
        }

        .color-3 {
            background: linear-gradient(135deg, #dc3545, #b02a37);
        }

        .color-4 {
            background: linear-gradient(135deg, #ffc107, #d39e00);
        }

        .color-5 {
            background: linear-gradient(135deg, #6f42c1, #5a32a3);
        }

        .color-6 {
            background: linear-gradient(135deg, #fd7e14, #d96b0f);
        }

        .color-7 {
            background: linear-gradient(135deg, #20c997, #17a87d);
        }

        .color-8 {
            background: linear-gradient(135deg, #0dcaf0, #0bb5d6);
        }

        .highlight {
            background-color: #fff3cd;
            padding: 0 2px;
            border-radius: 2px;
        }

        .no-results {
            padding: 60px 20px;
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
                <span class="text-muted small d-none d-sm-inline">Учителя</span>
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
                    <h4 class="mb-0"><i class="bi bi-person-badge text-primary"></i> Учителя</h4>
                    <small class="text-muted">Найдено: <?= count($teachers) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $filterSubject > 0 ? '&filter_subject=' . $filterSubject : '' ?>"
                        class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addTeacherModal">
                        <i class="bi bi-person-plus"></i> Добавить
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
                        <input type="text" class="form-control search-input" name="search" placeholder="Поиск по ФИО..."
                            value="<?= htmlspecialchars($search) ?>" id="searchInput">
                    </div>

                    <div style="min-width: 180px;">
                        <select class="form-select filter-select" name="filter_subject" id="filterSubject">
                            <option value="0">Все предметы</option>
                            <?php foreach ($subjects as $subject): ?>
                                <option value="<?= $subject['id'] ?>" <?= $filterSubject == $subject['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($subject['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-search"></i> Найти
                        </button>
                        <?php if (!empty($search) || $filterSubject > 0): ?>
                            <a href="teachers.php" class="btn btn-outline-secondary btn-sm clear-btn">
                                <i class="bi bi-x-circle"></i> Сбросить
                            </a>
                        <?php endif; ?>
                    </div>
                </form>

                <!-- Sort options -->
                <div class="mt-2 d-flex flex-wrap align-items-center gap-3">
                    <span class="text-muted small">Сортировка:</span>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'last_name', 'order' => ($sort == 'last_name' && $order == 'ASC') ? 'desc' : 'asc'])) ?>"
                        class="sort-link <?= $sort == 'last_name' ? 'active' : '' ?>">
                        <i class="bi bi-sort-alpha-down"></i> По фамилии
                        <?php if ($sort == 'last_name'): ?>
                            <i class="bi bi-caret-<?= $order == 'ASC' ? 'up' : 'down' ?>-fill"></i>
                        <?php endif; ?>
                    </a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'first_name', 'order' => ($sort == 'first_name' && $order == 'ASC') ? 'desc' : 'asc'])) ?>"
                        class="sort-link <?= $sort == 'first_name' ? 'active' : '' ?>">
                        <i class="bi bi-sort-alpha-down"></i> По имени
                        <?php if ($sort == 'first_name'): ?>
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
            <?php if (!empty($teachers)): ?>
                <div class="table-actions">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="selectAll">
                            <label class="form-check-label small" for="selectAll">Выбрать все</label>
                        </div>
                        <form method="POST" class="d-inline" id="bulkDeleteForm"
                            onsubmit="return confirm('Удалить выбранных учителей?')">
                            <input type="hidden" name="action" value="delete_multiple">
                            <input type="hidden" name="ids" id="bulkIds" value="">
                            <button type="submit" class="btn btn-outline-danger btn-sm" id="bulkDeleteBtn" disabled>
                                <i class="bi bi-trash"></i> Удалить выбранные
                            </button>
                        </form>
                        <span class="text-muted small ms-auto" id="selectedCount">Выбрано: 0</span>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Teachers Grid -->
            <?php if (empty($teachers)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-person-badge" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">
                        <?= !empty($search) || $filterSubject > 0 ? 'Учителя не найдены' : 'Учителя не добавлены' ?>
                    </h5>
                    <p class="text-muted small">
                        <?= !empty($search) || $filterSubject > 0 ? 'Попробуйте изменить параметры поиска' : 'Нажмите «Добавить» или импортируйте из CSV' ?>
                    </p>
                    <?php if (!empty($search) || $filterSubject > 0): ?>
                        <a href="teachers.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-left"></i> Вернуться к списку
                        </a>
                    <?php else: ?>
                        <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addTeacherModal">
                            <i class="bi bi-person-plus"></i> Добавить первого учителя
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php
                    $colors = ['color-1', 'color-2', 'color-3', 'color-4', 'color-5', 'color-6', 'color-7', 'color-8'];
                    ?>
                    <?php foreach ($teachers as $index => $teacher): ?>
                        <?php
                        $colorClass = $colors[$index % count($colors)];
                        $initials = mb_substr($teacher['first_name'], 0, 1) . mb_substr($teacher['last_name'], 0, 1);

                        $fullName = $teacher['last_name'] . ' ' . $teacher['first_name'] . ($teacher['patronymic'] ? ' ' . $teacher['patronymic'] : '');
                        if (!empty($search)) {
                            $highlightedName = preg_replace('/(' . preg_quote($search, '/') . ')/iu', '<span class="highlight">$1</span>', htmlspecialchars($fullName));
                        } else {
                            $highlightedName = htmlspecialchars($fullName);
                        }
                        ?>
                        <div class="col-12 col-sm-6 col-md-4 col-lg-3">
                            <div class="card teacher-card h-100">
                                <div class="card-body text-center">
                                    <div class="teacher-avatar <?= $colorClass ?>">
                                        <?= strtoupper($initials) ?>
                                    </div>
                                    <div class="teacher-name"><?= $highlightedName ?></div>
                                    <div class="teacher-subjects mt-1">
                                        <?php if ($teacher['subjects_list']): ?>
                                            <i class="bi bi-book"></i> <?= htmlspecialchars($teacher['subjects_list']) ?>
                                        <?php else: ?>
                                            <span class="text-muted">Нет предметов</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($teacher['main_room_name']): ?>
                                        <div class="teacher-room mt-1">
                                            <i class="bi bi-door-closed"></i> <?= htmlspecialchars($teacher['main_room_name']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="mt-2">
                                        <span class="stat-badge">ID: <?= $teacher['id'] ?></span>
                                        <?php if ($teacher['used_in_schedule']): ?>
                                            <span class="badge bg-warning bg-opacity-10 text-warning badge-used">
                                                <i class="bi bi-calendar"></i> В расписании
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mt-auto pt-2 d-flex justify-content-center gap-1">
                                        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal"
                                            data-bs-target="#editTeacherModal" data-id="<?= $teacher['id'] ?>"
                                            data-lastname="<?= htmlspecialchars($teacher['last_name']) ?>"
                                            data-firstname="<?= htmlspecialchars($teacher['first_name']) ?>"
                                            data-patronymic="<?= htmlspecialchars($teacher['patronymic']) ?>"
                                            data-mainroom="<?= $teacher['main_room_id'] ?>"
                                            data-subjects="<?= htmlspecialchars($teacher['subject_ids']) ?>"
                                            data-info="<?= htmlspecialchars($teacher['info'] ? json_decode($teacher['info'], true)['additional'] ?? '' : '') ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <?php if (!$teacher['used_in_schedule']): ?>
                                            <form method="POST" class="d-inline"
                                                onsubmit="return confirm('Удалить учителя <?= htmlspecialchars($teacher['last_name'] . ' ' . $teacher['first_name']) ?>?')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $teacher['id'] ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button class="btn btn-outline-secondary btn-sm" disabled
                                                title="Учитель используется в расписании">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                        <div class="form-check mt-1">
                                            <input class="form-check-input teacher-checkbox" type="checkbox"
                                                name="teacher_ids[]" value="<?= $teacher['id'] ?>"
                                                <?= $teacher['used_in_schedule'] ? 'disabled' : '' ?>>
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
    <!-- Modal: Добавить учителя -->
    <!-- ============================================ -->
    <div class="modal fade" id="addTeacherModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-person-plus text-primary"></i> Добавить учителя</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="lastNameAdd" class="form-label">Фамилия <span
                                        class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="lastNameAdd" name="last_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="firstNameAdd" class="form-label">Имя <span
                                        class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="firstNameAdd" name="first_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="patronymicAdd" class="form-label">Отчество</label>
                                <input type="text" class="form-control" id="patronymicAdd" name="patronymic">
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="mainRoomAdd" class="form-label">Основной кабинет</label>
                                <select class="form-select" id="mainRoomAdd" name="main_room_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($rooms as $room): ?>
                                        <option value="<?= $room['id'] ?>"><?= htmlspecialchars($room['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="subjectsAdd" class="form-label">Предметы</label>
                                <select class="form-select" id="subjectsAdd" name="subjects[]" multiple size="4">
                                    <?php foreach ($subjects as $subject): ?>
                                        <option value="<?= $subject['id'] ?>"><?= htmlspecialchars($subject['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">Удерживайте Ctrl для выбора нескольких</small>
                            </div>
                        </div>

                        <div class="mt-3">
                            <label for="infoAdd" class="form-label">Дополнительная информация</label>
                            <textarea class="form-control" id="infoAdd" name="info" rows="2"
                                placeholder="Телефон, email, квалификация..."></textarea>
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
    <!-- Modal: Редактировать учителя -->
    <!-- ============================================ -->
    <div class="modal fade" id="editTeacherModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать учителя</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" id="editTeacherId">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="lastNameEdit" class="form-label">Фамилия <span
                                        class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="lastNameEdit" name="last_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="firstNameEdit" class="form-label">Имя <span
                                        class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="firstNameEdit" name="first_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="patronymicEdit" class="form-label">Отчество</label>
                                <input type="text" class="form-control" id="patronymicEdit" name="patronymic">
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="mainRoomEdit" class="form-label">Основной кабинет</label>
                                <select class="form-select" id="mainRoomEdit" name="main_room_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($rooms as $room): ?>
                                        <option value="<?= $room['id'] ?>"><?= htmlspecialchars($room['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="subjectsEdit" class="form-label">Предметы</label>
                                <select class="form-select" id="subjectsEdit" name="subjects[]" multiple size="4">
                                    <?php foreach ($subjects as $subject): ?>
                                        <option value="<?= $subject['id'] ?>"><?= htmlspecialchars($subject['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">Удерживайте Ctrl для выбора нескольких</small>
                            </div>
                        </div>

                        <div class="mt-3">
                            <label for="infoEdit" class="form-label">Дополнительная информация</label>
                            <textarea class="form-control" id="infoEdit" name="info" rows="2"></textarea>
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
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт учителей из CSV</h5>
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
                                <li>Колонки: <strong>Фамилия, Имя, Отчество, Предметы, Основной кабинет</strong></li>
                                <li>Предметы перечисляются через запятую</li>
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
            const editModal = document.getElementById('editTeacherModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function (event) {
                    const button = event.relatedTarget;

                    document.getElementById('editTeacherId').value = button.getAttribute('data-id');
                    document.getElementById('lastNameEdit').value = button.getAttribute('data-lastname');
                    document.getElementById('firstNameEdit').value = button.getAttribute('data-firstname');
                    document.getElementById('patronymicEdit').value = button.getAttribute('data-patronymic') || '';
                    document.getElementById('infoEdit').value = button.getAttribute('data-info') || '';

                    const mainRoom = button.getAttribute('data-mainroom');
                    const roomSelect = document.getElementById('mainRoomEdit');
                    for (let option of roomSelect.options) {
                        option.selected = option.value == mainRoom;
                    }

                    const subjectsStr = button.getAttribute('data-subjects') || '';
                    const subjectIds = subjectsStr ? subjectsStr.split(',').map(Number) : [];
                    const subjectSelect = document.getElementById('subjectsEdit');
                    for (let option of subjectSelect.options) {
                        option.selected = subjectIds.includes(Number(option.value));
                    }
                });
            }

            // ============ Select All ============
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.teacher-checkbox:not([disabled])');
            const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
            const selectedCount = document.getElementById('selectedCount');
            const bulkIds = document.getElementById('bulkIds');

            function updateBulkActions() {
                const checked = document.querySelectorAll('.teacher-checkbox:checked');
                const count = checked.length;

                if (selectedCount) {
                    selectedCount.textContent = 'Выбрано: ' + count;
                }

                if (bulkDeleteBtn) {
                    bulkDeleteBtn.disabled = count === 0;
                }

                // Собираем ID выбранных учителей в строку через запятую
                const ids = Array.from(checked).map(function (cb) { return cb.value; });
                if (bulkIds) {
                    bulkIds.value = ids.join(',');
                }
            }

            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    const allCheckboxes = document.querySelectorAll('.teacher-checkbox:not([disabled])');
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