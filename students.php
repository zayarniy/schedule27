<?php
// students.php - Управление учениками

require_once 'auth.php';
requireAccess();   // возьмёт имя текущего файла автоматически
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
$filterSubgroup = isset($_GET['filter_subgroup']) ? intval($_GET['filter_subgroup']) : 0;
$sort = isset($_GET['sort']) ? $_GET['sort'] : 'last_name';
$order = isset($_GET['order']) && $_GET['order'] === 'desc' ? 'DESC' : 'ASC';

$allowedSortFields = ['last_name', 'first_name', 'class_number', 'id'];
if (!in_array($sort, $allowedSortFields)) {
    $sort = 'last_name';
}

// ============================================
// Обработка действий
// ============================================

// Добавление ученика
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $last_name = trim($_POST['last_name'] ?? '');
        $first_name = trim($_POST['first_name'] ?? '');
        $patronymic = trim($_POST['patronymic'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);
        $subgroup_id = !empty($_POST['subgroup_id']) ? intval($_POST['subgroup_id']) : null;
        $info = !empty($_POST['info']) ? $_POST['info'] : null;
        
        if (empty($last_name) || empty($first_name) || $class_id <= 0) {
            $error = 'Фамилия, имя и класс обязательны для заполнения';
        } else {
            try {
                $class = $db->fetchOne("SELECT class_number FROM classes WHERE id = :id", ['id' => $class_id]);
                
                if ($subgroup_id) {
                    $subgroup = $db->fetchOne(
                        "SELECT id FROM subgroups WHERE id = :id AND class_id = :class_id",
                        ['id' => $subgroup_id, 'class_id' => $class_id]
                    );
                    if (!$subgroup) {
                        $error = 'Выбранная подгруппа не принадлежит указанному классу';
                        throw new Exception($error);
                    }
                }
                
                $db->insert('students', [
                    'last_name' => $last_name,
                    'first_name' => $first_name,
                    'patronymic' => $patronymic ?: null,
                    'class_number' => $class['class_number'],
                    'class_id' => $class_id,
                    'subgroup_id' => $subgroup_id,
                    'info' => $info ? json_encode(['additional' => $info]) : null
                ]);
                $message = 'Ученик успешно добавлен';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
    
    // Редактирование ученика
    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $last_name = trim($_POST['last_name'] ?? '');
        $first_name = trim($_POST['first_name'] ?? '');
        $patronymic = trim($_POST['patronymic'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);
        $subgroup_id = !empty($_POST['subgroup_id']) ? intval($_POST['subgroup_id']) : null;
        $info = !empty($_POST['info']) ? $_POST['info'] : null;
        
        if ($id > 0 && !empty($last_name) && !empty($first_name) && $class_id > 0) {
            try {
                $class = $db->fetchOne("SELECT class_number FROM classes WHERE id = :id", ['id' => $class_id]);
                
                if ($subgroup_id) {
                    $subgroup = $db->fetchOne(
                        "SELECT id FROM subgroups WHERE id = :id AND class_id = :class_id",
                        ['id' => $subgroup_id, 'class_id' => $class_id]
                    );
                    if (!$subgroup) {
                        $error = 'Выбранная подгруппа не принадлежит указанному классу';
                        throw new Exception($error);
                    }
                }
                
                $db->update('students', [
                    'last_name' => $last_name,
                    'first_name' => $first_name,
                    'patronymic' => $patronymic ?: null,
                    'class_number' => $class['class_number'],
                    'class_id' => $class_id,
                    'subgroup_id' => $subgroup_id,
                    'info' => $info ? json_encode(['additional' => $info]) : null
                ], 'id = :id', ['id' => $id]);
                $message = 'Ученик успешно обновлён';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = 'Заполните все обязательные поля';
        }
    }
    
    // Удаление ученика
    elseif ($_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            $db->delete('students', 'id = :id', ['id' => $id]);
            $message = 'Ученик удалён';
        } catch (PDOException $e) {
            $error = 'Ошибка: ' . $e->getMessage();
        }
    }
    
    // Массовое удаление (ИСПРАВЛЕНО)
    elseif ($_POST['action'] === 'delete_multiple' && isset($_POST['ids'])) {
        // ids приходит как строка с запятыми, разделяем
        $idsString = $_POST['ids'] ?? '';
        $ids = array_map('intval', explode(',', $idsString));
        $ids = array_filter($ids, function($id) { return $id > 0; });
        
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                $stmt = $db->getConnection()->prepare("DELETE FROM students WHERE id IN ($placeholders)");
                $stmt->execute($ids);
                $message = 'Выбранные ученики удалены';
            } catch (PDOException $e) {
                $error = 'Ошибка удаления: ' . $e->getMessage();
            }
        } else {
            $error = 'Не выбраны ученики для удаления';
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
                    $columns = ['last_name', 'first_name', 'patronymic', 'class_number', 'subgroup', 'info'];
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
                    $classNumber = intval($row['class_number'] ?? 0);
                    $subgroupName = $row['subgroup'] ?? '';
                    $info = $row['info'] ?? '';
                    
                    if (empty($last_name) || empty($first_name) || $classNumber < 8 || $classNumber > 11) {
                        $errors[] = 'Пропущена строка: некорректные данные';
                        continue;
                    }
                    
                    try {
                        $exists = $db->fetchOne(
                            "SELECT id FROM students WHERE last_name = :last_name AND first_name = :first_name AND (patronymic = :patronymic OR (patronymic IS NULL AND :patronymic IS NULL))",
                            ['last_name' => $last_name, 'first_name' => $first_name, 'patronymic' => $patronymic ?: null]
                        );
                        
                        if ($exists) {
                            $skipped++;
                            continue;
                        }
                        
                        $class = $db->fetchOne("SELECT id FROM classes WHERE class_number = :number", ['number' => $classNumber]);
                        if (!$class) {
                            $errors[] = 'Класс ' . $classNumber . ' не найден';
                            continue;
                        }
                        
                        $subgroupId = null;
                        if (!empty($subgroupName)) {
                            $subgroup = $db->fetchOne(
                                "SELECT id FROM subgroups WHERE name = :name AND class_id = :class_id",
                                ['name' => $subgroupName, 'class_id' => $class['id']]
                            );
                            if ($subgroup) {
                                $subgroupId = $subgroup['id'];
                            }
                        }
                        
                        $db->insert('students', [
                            'last_name' => $last_name,
                            'first_name' => $first_name,
                            'patronymic' => $patronymic ?: null,
                            'class_number' => $classNumber,
                            'class_id' => $class['id'],
                            'subgroup_id' => $subgroupId,
                            'info' => !empty($info) ? json_encode(['additional' => $info]) : null
                        ]);
                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = 'Ошибка при импорте "' . $last_name . ' ' . $first_name . '": ' . $e->getMessage();
                    }
                }
                fclose($handle);
                
                $message = "Импорт завершён: добавлено $imported учеников";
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
    $students = $db->fetchAll("
        SELECT 
            s.last_name,
            s.first_name,
            s.patronymic,
            s.class_number,
            sg.name AS subgroup_name,
            s.info
        FROM students s
        LEFT JOIN subgroups sg ON s.subgroup_id = sg.id
        ORDER BY s.class_number, s.last_name, s.first_name
    ");
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="students_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Фамилия', 'Имя', 'Отчество', 'Класс', 'Подгруппа', 'Доп. информация']);
    
    foreach ($students as $student) {
        $info = '';
        if ($student['info']) {
            $infoData = json_decode($student['info'], true);
            $info = $infoData['additional'] ?? '';
        }
        
        fputcsv($output, [
            $student['last_name'],
            $student['first_name'],
            $student['patronymic'] ?? '',
            $student['class_number'],
            $student['subgroup_name'] ?? '',
            $info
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
        s.*,
        sg.name AS subgroup_name,
        c.class_number AS class_number_display
    FROM students s
    LEFT JOIN subgroups sg ON s.subgroup_id = sg.id
    LEFT JOIN classes c ON s.class_id = c.id
";

$where = [];
$params = [];

if (!empty($search)) {
    $where[] = "(s.last_name LIKE :search OR s.first_name LIKE :search OR s.patronymic LIKE :search 
                OR CONCAT_WS(' ', s.last_name, s.first_name, s.patronymic) LIKE :search)";
    $params['search'] = '%' . $search . '%';
}

if ($filterClass > 0) {
    $where[] = "s.class_id = :class_id";
    $params['class_id'] = $filterClass;
}

if ($filterSubgroup > 0) {
    $where[] = "s.subgroup_id = :subgroup_id";
    $params['subgroup_id'] = $filterSubgroup;
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " ORDER BY s." . $sort . " " . $order;

$students = $db->fetchAll($sql, $params);

// ============================================
// Получение данных для фильтров
// ============================================
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");
$subgroups = $db->fetchAll("
    SELECT sg.*, c.class_number 
    FROM subgroups sg 
    LEFT JOIN classes c ON sg.class_id = c.id 
    ORDER BY c.class_number, sg.name
");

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
    <title>Ученики — Расписание 27</title>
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
        
        .student-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
        }
        .student-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0,0,0,0.08);
        }
        .student-card .student-avatar {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            font-weight: 600;
            color: #fff;
            margin: 0 auto;
        }
        .student-card .student-name {
            font-size: 1rem;
            font-weight: 600;
            margin-top: 6px;
        }
        .student-card .student-class {
            font-size: 0.85rem;
            color: #0d6efd;
        }
        .student-card .student-subgroup {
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
            .student-card .student-avatar { width: 40px; height: 40px; font-size: 1rem; }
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
        
        .color-1 { background: linear-gradient(135deg, #0d6efd, #0a58ca); }
        .color-2 { background: linear-gradient(135deg, #198754, #157347); }
        .color-3 { background: linear-gradient(135deg, #dc3545, #b02a37); }
        .color-4 { background: linear-gradient(135deg, #ffc107, #d39e00); }
        .color-5 { background: linear-gradient(135deg, #6f42c1, #5a32a3); }
        .color-6 { background: linear-gradient(135deg, #fd7e14, #d96b0f); }
        .color-7 { background: linear-gradient(135deg, #20c997, #17a87d); }
        .color-8 { background: linear-gradient(135deg, #0dcaf0, #0bb5d6); }
        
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
                <span class="text-muted small d-none d-sm-inline">Ученики</span>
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
 <nav class="nav flex-column" id="sidebarNav">
            <a href="dashboard.html" class="nav-link active" data-page="dashboard.html"><i class="bi bi-house"></i>
                Главная</a>
            <a href="teachers.php" class="nav-link" data-page="teachers.php"><i class="bi bi-person-badge"></i>
                Учителя</a>
            <a href="students.php" class="nav-link" data-page="students.php"><i class="bi bi-person-rolodex"></i>
                Ученики</a>
            <a href="classes.php" class="nav-link" data-page="classes.php"><i class="bi bi-building"></i> Классы</a>
            <a href="subgroups.php" class="nav-link" data-page="subgroups.php"><i class="bi bi-layers"></i>
                Подгруппы</a>
            <a href="schedule.php" class="nav-link" data-page="schedule.php"><i class="bi bi-table"></i> Расписание</a>
            <a href="groups.php" class="nav-link" data-page="groups.php"><i class="bi bi-table"></i> Группы</a>
            <a href="rooms.php" class="nav-link" data-page="rooms.php"><i class="bi bi-door-closed"></i> Кабинеты</a>
            <a href="subjects.php" class="nav-link" data-page="subjects.php"><i class="bi bi-book"></i> Предметы</a>
            <a href="lesson_templates.php" class="nav-link" data-page="lesson_templates.php"><i class="bi bi-book"></i>
                Уроки</a>
            <hr class="mx-3">
            <a href="public_schedule.php" class="nav-link" data-page="public_schedule.php"><i class="bi bi-eye"></i>
                Расписания учеников</a>
            <a href="teachers_schedule.php" class="nav-link" data-page="teachers_schedule.php"><i class="bi bi-eye"></i>
                Расписания учителей</a>
            <a href="reports.php" class="nav-link" data-page="reports.php"><i class="bi bi-file-earmark-text"></i>
                Отчёты</a>
            <a href="backup.php" class="nav-link" data-page="backup.php"><i class="bi bi-file-earmark-text"></i>
                Резервные копии</a>
            <hr class="mx-3">
            <a href="admin.php" class="nav-link" data-page="admin.php"><i class="bi bi-shield-lock"></i>
                Администрирование</a>
        </nav>
    </div>

    <!-- Main Content -->
    <div class="main-content fade-in">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h4 class="mb-0"><i class="bi bi-person-rolodex text-primary"></i> Ученики</h4>
                    <small class="text-muted">Найдено: <?= count($students) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $filterClass > 0 ? '&filter_class=' . $filterClass : '' ?>" class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addStudentModal">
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
                    <div class="position-relative flex-grow-1" style="min-width: 180px;">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" class="form-control search-input" name="search" 
                               placeholder="Поиск по ФИО..." 
                               value="<?= htmlspecialchars($search) ?>"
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
                    
                    <div style="min-width: 150px;">
                        <select class="form-select filter-select" name="filter_subgroup" id="filterSubgroup">
                            <option value="0">Все подгруппы</option>
                            <?php foreach ($subgroups as $subgroup): ?>
                                <option value="<?= $subgroup['id'] ?>" <?= $filterSubgroup == $subgroup['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($subgroup['name']) ?> (<?= $subgroup['class_number'] ?> кл.)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-search"></i> Найти
                        </button>
                        <?php if (!empty($search) || $filterClass > 0 || $filterSubgroup > 0): ?>
                            <a href="students.php" class="btn btn-outline-secondary btn-sm clear-btn">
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
                    <a href="?<?= http_build_query(array_merge($_GET, ['sort' => 'class_number', 'order' => ($sort == 'class_number' && $order == 'ASC') ? 'desc' : 'asc'])) ?>" 
                       class="sort-link <?= $sort == 'class_number' ? 'active' : '' ?>">
                        <i class="bi bi-sort-numeric-down"></i> По классу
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
            <?php if (!empty($students)): ?>
            <div class="table-actions">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="selectAll">
                        <label class="form-check-label small" for="selectAll">Выбрать все</label>
                    </div>
                    <form method="POST" class="d-inline" id="bulkDeleteForm" onsubmit="return confirm('Удалить выбранных учеников?')">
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

            <!-- Students Grid -->
            <?php if (empty($students)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-person-rolodex" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">
                        <?= !empty($search) || $filterClass > 0 || $filterSubgroup > 0 ? 'Ученики не найдены' : 'Ученики не добавлены' ?>
                    </h5>
                    <p class="text-muted small">
                        <?= !empty($search) || $filterClass > 0 || $filterSubgroup > 0 ? 'Попробуйте изменить параметры поиска' : 'Нажмите «Добавить» или импортируйте из CSV' ?>
                    </p>
                    <?php if (!empty($search) || $filterClass > 0 || $filterSubgroup > 0): ?>
                        <a href="students.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-left"></i> Вернуться к списку
                        </a>
                    <?php else: ?>
                        <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addStudentModal">
                            <i class="bi bi-person-plus"></i> Добавить первого ученика
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php 
                    $colors = ['color-1', 'color-2', 'color-3', 'color-4', 'color-5', 'color-6', 'color-7', 'color-8'];
                    ?>
                    <?php foreach ($students as $index => $student): ?>
                        <?php 
                        $colorClass = $colors[$index % count($colors)];
                        $initials = mb_substr($student['first_name'], 0, 1) . mb_substr($student['last_name'], 0, 1);
                        $fullName = $student['last_name'] . ' ' . $student['first_name'] . ($student['patronymic'] ? ' ' . $student['patronymic'] : '');
                        
                        if (!empty($search)) {
                            $highlightedName = preg_replace('/(' . preg_quote($search, '/') . ')/iu', '<span class="highlight">$1</span>', htmlspecialchars($fullName));
                        } else {
                            $highlightedName = htmlspecialchars($fullName);
                        }
                        ?>
                        <div class="col-12 col-sm-6 col-md-4 col-lg-3">
                            <div class="card student-card h-100">
                                <div class="card-body text-center">
                                    <div class="student-avatar <?= $colorClass ?>">
                                        <?= strtoupper($initials) ?>
                                    </div>
                                    <div class="student-name"><?= $highlightedName ?></div>
                                    <div class="student-class">
                                        <i class="bi bi-building"></i> <?= $student['class_number'] ?> класс
                                    </div>
                                    <?php if ($student['subgroup_name']): ?>
                                        <div class="student-subgroup">
                                            <i class="bi bi-layers"></i> <?= htmlspecialchars($student['subgroup_name']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="mt-2">
                                        <span class="stat-badge">ID: <?= $student['id'] ?></span>
                                    </div>
                                    <div class="mt-auto pt-2 d-flex justify-content-center gap-1">
                                        <button class="btn btn-outline-primary btn-sm" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#editStudentModal"
                                                data-id="<?= $student['id'] ?>"
                                                data-lastname="<?= htmlspecialchars($student['last_name']) ?>"
                                                data-firstname="<?= htmlspecialchars($student['first_name']) ?>"
                                                data-patronymic="<?= htmlspecialchars($student['patronymic']) ?>"
                                                data-class="<?= $student['class_id'] ?>"
                                                data-subgroup="<?= $student['subgroup_id'] ?>"
                                                data-info="<?= htmlspecialchars($student['info'] ? json_decode($student['info'], true)['additional'] ?? '' : '') ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Удалить ученика <?= htmlspecialchars($fullName) ?>?')">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= $student['id'] ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                        <div class="form-check mt-1">
                                            <input class="form-check-input student-checkbox" type="checkbox" 
                                                   name="student_ids[]" value="<?= $student['id'] ?>">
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
    <!-- Modal: Добавить ученика -->
    <!-- ============================================ -->
    <div class="modal fade" id="addStudentModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-person-plus text-primary"></i> Добавить ученика</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="lastNameAdd" class="form-label">Фамилия <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="lastNameAdd" name="last_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="firstNameAdd" class="form-label">Имя <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="firstNameAdd" name="first_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="patronymicAdd" class="form-label">Отчество</label>
                                <input type="text" class="form-control" id="patronymicAdd" name="patronymic">
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="classAdd" class="form-label">Класс <span class="text-danger">*</span></label>
                                <select class="form-select" id="classAdd" name="class_id" required>
                                    <option value="">Выберите класс</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= htmlspecialchars($class['class_number']) ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="subgroupAdd" class="form-label">Подгруппа</label>
                                <select class="form-select" id="subgroupAdd" name="subgroup_id">
                                    <option value="">Не выбрана</option>
                                    <?php foreach ($subgroups as $subgroup): ?>
                                        <option value="<?= $subgroup['id'] ?>" data-class="<?= $subgroup['class_id'] ?>">
                                            <?= htmlspecialchars($subgroup['name']) ?> (<?= $subgroup['class_number'] ?> кл.)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">Подгруппы фильтруются по выбранному классу</small>
                            </div>
                        </div>
                        
                        <div class="mt-3">
                            <label for="infoAdd" class="form-label">Дополнительная информация</label>
                            <textarea class="form-control" id="infoAdd" name="info" rows="2" placeholder="Дата рождения, телефон родителей, адрес..."></textarea>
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
    <!-- Modal: Редактировать ученика -->
    <!-- ============================================ -->
    <div class="modal fade" id="editStudentModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать ученика</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" id="editStudentId">
                        
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="lastNameEdit" class="form-label">Фамилия <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="lastNameEdit" name="last_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="firstNameEdit" class="form-label">Имя <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="firstNameEdit" name="first_name" required>
                            </div>
                            <div class="col-md-4">
                                <label for="patronymicEdit" class="form-label">Отчество</label>
                                <input type="text" class="form-control" id="patronymicEdit" name="patronymic">
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="classEdit" class="form-label">Класс <span class="text-danger">*</span></label>
                                <select class="form-select" id="classEdit" name="class_id" required>
                                    <option value="">Выберите класс</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= htmlspecialchars($class['class_number']) ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="subgroupEdit" class="form-label">Подгруппа</label>
                                <select class="form-select" id="subgroupEdit" name="subgroup_id">
                                    <option value="">Не выбрана</option>
                                    <?php foreach ($subgroups as $subgroup): ?>
                                        <option value="<?= $subgroup['id'] ?>" data-class="<?= $subgroup['class_id'] ?>">
                                            <?= htmlspecialchars($subgroup['name']) ?> (<?= $subgroup['class_number'] ?> кл.)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">Подгруппы фильтруются по выбранному классу</small>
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
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт учеников из CSV</h5>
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
                                <li>Колонки: <strong>Фамилия, Имя, Отчество, Класс, Подгруппа, Доп. информация</strong></li>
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
    <script src="nav.js"></script>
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
            const editModal = document.getElementById('editStudentModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    
                    document.getElementById('editStudentId').value = button.getAttribute('data-id');
                    document.getElementById('lastNameEdit').value = button.getAttribute('data-lastname');
                    document.getElementById('firstNameEdit').value = button.getAttribute('data-firstname');
                    document.getElementById('patronymicEdit').value = button.getAttribute('data-patronymic') || '';
                    document.getElementById('infoEdit').value = button.getAttribute('data-info') || '';
                    
                    const classId = button.getAttribute('data-class');
                    const classSelect = document.getElementById('classEdit');
                    for (let option of classSelect.options) {
                        option.selected = option.value == classId;
                    }
                    
                    const subgroupId = button.getAttribute('data-subgroup');
                    const subgroupSelect = document.getElementById('subgroupEdit');
                    for (let option of subgroupSelect.options) {
                        option.selected = option.value == subgroupId;
                    }
                    
                    filterSubgroups(classSelect.value, subgroupSelect);
                });
            }

            // ============ Filter Subgroups ============
            function filterSubgroups(classId, subgroupSelect) {
                if (!subgroupSelect) return;
                
                const options = subgroupSelect.querySelectorAll('option');
                options.forEach(function(option) {
                    if (option.value === '') {
                        option.style.display = '';
                        return;
                    }
                    const optionClass = option.getAttribute('data-class');
                    if (optionClass == classId) {
                        option.style.display = '';
                    } else {
                        option.style.display = 'none';
                    }
                });
                
                let hasSelected = false;
                options.forEach(function(option) {
                    if (option.selected && option.style.display !== 'none') {
                        hasSelected = true;
                    }
                });
                if (!hasSelected && subgroupSelect.value !== '') {
                    subgroupSelect.value = '';
                }
            }

            // ============ Class change handlers ============
            const classAdd = document.getElementById('classAdd');
            const subgroupAdd = document.getElementById('subgroupAdd');
            const classEdit = document.getElementById('classEdit');
            const subgroupEdit = document.getElementById('subgroupEdit');

            if (classAdd && subgroupAdd) {
                classAdd.addEventListener('change', function() {
                    filterSubgroups(this.value, subgroupAdd);
                });
            }

            if (classEdit && subgroupEdit) {
                classEdit.addEventListener('change', function() {
                    filterSubgroups(this.value, subgroupEdit);
                });
            }

            // ============ Select All ============
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.student-checkbox');
            const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
            const selectedCount = document.getElementById('selectedCount');
            const bulkIds = document.getElementById('bulkIds');

            function updateBulkActions() {
                const checked = document.querySelectorAll('.student-checkbox:checked');
                const count = checked.length;
                
                if (selectedCount) {
                    selectedCount.textContent = 'Выбрано: ' + count;
                }
                
                if (bulkDeleteBtn) {
                    bulkDeleteBtn.disabled = count === 0;
                }
                
                // Собираем ID выбранных учеников в строку через запятую
                const ids = Array.from(checked).map(function(cb) { return cb.value; });
                if (bulkIds) {
                    bulkIds.value = ids.join(',');
                }
            }

            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    checkboxes.forEach(function(cb) {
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