<?php
// backup.php - Резервное копирование и восстановление базы данных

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
// Настройки
// ============================================
$backup_dir = __DIR__ . '/backups/';
$backup_prefix = 'schedule27_';

// Создаём папку для бэкапов если её нет
if (!is_dir($backup_dir)) {
    mkdir($backup_dir, 0755, true);
}

// ============================================
// Список таблиц с их названиями для отображения
// ============================================
$table_names = [
    'users' => 'Пользователи',
    'teachers' => 'Учителя',
    'teacher_subjects' => 'Связь учителей и предметов',
    'students' => 'Ученики',
    'classes' => 'Классы',
    'subgroups' => 'Подгруппы',
    'student_groups' => 'Группы учеников',
    'student_group_members' => 'Участники групп',
    'subjects' => 'Предметы',
    'rooms' => 'Кабинеты',
    'lesson_templates' => 'Шаблоны уроков',
    'schedule' => 'Расписание'
];

function getTables($db) {
    $result = $db->fetchAll("SHOW TABLES");
    $tables = [];
    foreach ($result as $row) {
        $tables[] = reset($row);
    }
    return $tables;
}

// ============================================
// Вспомогательные функции
// ============================================
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' bytes';
    }
}

function getTableStructure($db, $table) {
    $result = $db->fetchAll("SHOW CREATE TABLE `$table`");
    if (!empty($result)) {
        return $result[0]['Create Table'] ?? '';
    }
    return '';
}

function getTableData($db, $table) {
    $result = $db->fetchAll("SELECT * FROM `$table`");
    return $result;
}

function backupSelectedTables($db, $tables, $backup_dir, $backup_prefix) {
    $filename = $backup_prefix . date('Y-m-d_H-i-s') . '.sql';
    $filepath = $backup_dir . $filename;
    
    $output = "-- ============================================\n";
    $output .= "-- Бэкап базы данных: " . DB_NAME . "\n";
    $output .= "-- Дата: " . date('d.m.Y H:i:s') . "\n";
    $output .= "-- ============================================\n\n";
    $output .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
    $output .= "SET time_zone = \"+00:00\";\n\n";
    
    $output .= "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n";
    $output .= "/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n";
    $output .= "/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n";
    $output .= "/*!40101 SET NAMES utf8 */;\n\n";
    
    $output .= "CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "`;\n";
    $output .= "USE `" . DB_NAME . "`;\n\n";
    
    foreach ($tables as $table) {
        // Структура таблицы
        $create = getTableStructure($db, $table);
        if ($create) {
            $output .= "DROP TABLE IF EXISTS `$table`;\n";
            $output .= $create . ";\n\n";
        }
        
        // Данные таблицы
        $data = getTableData($db, $table);
        if (!empty($data)) {
            $columns = array_keys($data[0]);
            $columns_str = implode('`, `', $columns);
            
            $output .= "INSERT INTO `$table` (`$columns_str`) VALUES\n";
            
            $rows = [];
            foreach ($data as $row) {
                $values = [];
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } else {
                        $values[] = "'" . addslashes($value) . "'";
                    }
                }
                $rows[] = "(" . implode(', ', $values) . ")";
            }
            $output .= implode(",\n", $rows) . ";\n\n";
        }
    }
    
    $output .= "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n";
    $output .= "/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n";
    $output .= "/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n";
    
    if (file_put_contents($filepath, $output)) {
        file_put_contents($backup_dir . 'last_backup.txt', date('d.m.Y H:i:s'));
        return ['success' => true, 'filename' => $filename, 'filepath' => $filepath];
    } else {
        return ['success' => false, 'error' => 'Не удалось создать файл бэкапа'];
    }
}

function restoreSelectedTables($db, $filepath, $tables) {
    if (!file_exists($filepath)) {
        return ['success' => false, 'error' => 'Файл бэкапа не найден'];
    }
    
    $sql = file_get_contents($filepath);
    if ($sql === false) {
        return ['success' => false, 'error' => 'Не удалось прочитать файл бэкапа'];
    }
    
    try {
        $queries = explode(";\n", $sql);
        $total = 0;
        $errors = [];
        
        foreach ($queries as $query) {
            $query = trim($query);
            if (empty($query)) continue;
            
            $is_selected = false;
            foreach ($tables as $table) {
                if (strpos($query, "`$table`") !== false || strpos($query, "FROM $table") !== false) {
                    $is_selected = true;
                    break;
                }
            }
            
            if (!$is_selected && strpos($query, 'INSERT INTO') === false && strpos($query, 'CREATE TABLE') === false) {
                if (strpos($query, 'DROP TABLE') === false) {
                    continue;
                }
            }
            
            try {
                $db->query($query);
                $total++;
            } catch (PDOException $e) {
                if (strpos($e->getMessage(), 'already exists') === false &&
                    strpos($e->getMessage(), 'Duplicate entry') === false) {
                    $errors[] = $e->getMessage();
                }
            }
        }
        
        return ['success' => true, 'total' => $total, 'errors' => $errors];
    } catch (PDOException $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

// ============================================
// Обработка действий
// ============================================

// Создание бэкапа выбранных таблиц
if (isset($_POST['action']) && $_POST['action'] === 'export_selected') {
    $selected_tables = isset($_POST['tables']) ? $_POST['tables'] : [];
    
    if (empty($selected_tables)) {
        $error = 'Выберите хотя бы одну таблицу для экспорта';
    } else {
        $result = backupSelectedTables($db, $selected_tables, $backup_dir, $backup_prefix);
        if ($result['success']) {
            $message = 'Бэкап успешно создан: ' . $result['filename'] . ' (таблиц: ' . count($selected_tables) . ')';
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $result['filename'] . '"');
            header('Content-Length: ' . filesize($result['filepath']));
            readfile($result['filepath']);
            exit;
        } else {
            $error = 'Ошибка создания бэкапа: ' . ($result['error'] ?? 'Неизвестная ошибка');
        }
    }
}

// Восстановление из бэкапа
if (isset($_POST['action']) && $_POST['action'] === 'import_selected') {
    $selected_tables = isset($_POST['tables']) ? $_POST['tables'] : [];
    $backup_file = isset($_POST['backup_file']) ? $_POST['backup_file'] : '';
    
    if (empty($selected_tables)) {
        $error = 'Выберите хотя бы одну таблицу для импорта';
    } elseif (empty($backup_file)) {
        $error = 'Выберите файл для импорта';
    } else {
        $filepath = $backup_dir . $backup_file;
        if (!file_exists($filepath)) {
            $error = 'Файл бэкапа не найден';
        } else {
            $result = restoreSelectedTables($db, $filepath, $selected_tables);
            if ($result['success']) {
                $message = 'База данных успешно восстановлена из бэкапа ' . $backup_file . ' (таблиц: ' . count($selected_tables) . ')';
                if (!empty($result['errors'])) {
                    $message .= ' (с ошибками: ' . count($result['errors']) . ')';
                }
            } else {
                $error = 'Ошибка восстановления: ' . ($result['error'] ?? 'Неизвестная ошибка');
            }
        }
    }
}

// Загрузка бэкапа
if (isset($_FILES['backup_file']) && $_FILES['backup_file']['error'] === UPLOAD_ERR_OK) {
    $uploaded_file = $_FILES['backup_file'];
    $extension = strtolower(pathinfo($uploaded_file['name'], PATHINFO_EXTENSION));
    
    if ($extension !== 'sql') {
        $error = 'Пожалуйста, загрузите файл в формате SQL';
    } else {
        $filename = basename($uploaded_file['name']);
        $filepath = $backup_dir . $filename;
        
        if (move_uploaded_file($uploaded_file['tmp_name'], $filepath)) {
            $message = 'Файл "' . $filename . '" успешно загружен';
        } else {
            $error = 'Не удалось загрузить файл';
        }
    }
}

// Удаление бэкапа
if (isset($_POST['action']) && $_POST['action'] === 'delete_backup' && isset($_POST['backup_file'])) {
    $file = basename($_POST['backup_file']);
    $filepath = $backup_dir . $file;
    
    if (file_exists($filepath)) {
        if (unlink($filepath)) {
            $message = 'Бэкап удалён: ' . $file;
        } else {
            $error = 'Не удалось удалить бэкап';
        }
    } else {
        $error = 'Файл не найден';
    }
}

// Скачивание бэкапа
if (isset($_GET['download']) && isset($_GET['file'])) {
    $file = basename($_GET['file']);
    $filepath = $backup_dir . $file;
    
    if (file_exists($filepath)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        exit;
    } else {
        $error = 'Файл не найден';
    }
}

// ============================================
// Получение списка бэкапов
// ============================================
$backups = [];
$files = glob($backup_dir . $backup_prefix . '*.sql');
foreach ($files as $file) {
    $filename = basename($file);
    $backups[] = [
        'filename' => $filename,
        'path' => $file,
        'size' => filesize($file),
        'date' => filemtime($file),
        'size_formatted' => formatFileSize(filesize($file)),
        'date_formatted' => date('d.m.Y H:i:s', filemtime($file))
    ];
}
usort($backups, function($a, $b) {
    return $b['date'] - $a['date'];
});

// Получаем дату последнего бэкапа
$last_backup = '';
if (file_exists($backup_dir . 'last_backup.txt')) {
    $last_backup = trim(file_get_contents($backup_dir . 'last_backup.txt'));
}

// Получаем список таблиц
$all_tables = getTables($db);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Резервное копирование — Расписание 27</title>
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
        
        .backup-card {
            background: #fff;
            border-radius: 12px;
            padding: 24px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        
        .backup-card .icon {
            font-size: 3rem;
            color: #0d6efd;
            opacity: 0.5;
        }
        
        .backup-card .last-backup {
            font-size: 0.9rem;
            color: #6c757d;
        }
        
        .backup-table {
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .backup-table th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.85rem;
            border-bottom: 2px solid #dee2e6;
        }
        .backup-table .file-size {
            font-size: 0.85rem;
            color: #6c757d;
        }
        .backup-table .file-date {
            font-size: 0.85rem;
        }
        
        .btn-create-backup {
            padding: 12px 30px;
            font-weight: 600;
        }
        
        /* Модальные окна - увеличенные */
        .modal-dialog.modal-xl-custom {
            max-width: 800px;
            width: 95%;
        }
        
        .table-select-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 6px;
            max-height: 350px;
            overflow-y: auto;
            padding: 8px;
            border: 1px solid #e9ecef;
            border-radius: 8px;
            background: #fafafa;
        }
        .table-select-grid .form-check {
            padding: 6px 10px;
            border-radius: 4px;
            transition: background 0.2s;
            margin: 0;
            background: #fff;
            border: 1px solid #f0f0f0;
            border-radius: 4px;
        }
        .table-select-grid .form-check:hover {
            background: #f0f7ff;
            border-color: #0d6efd;
        }
        .table-select-grid .form-check-input:checked + .form-check-label {
            font-weight: 600;
            color: #0d6efd;
        }
        .table-select-grid .form-check-label {
            font-size: 0.9rem;
            cursor: pointer;
            width: 100%;
        }
        
        .modal-body .select-all-row {
            padding: 8px 12px;
            border-bottom: 1px solid #dee2e6;
            margin-bottom: 10px;
            background: #f8f9fa;
            border-radius: 6px;
        }
        .modal-body .select-all-row .form-check {
            margin: 0;
        }
        .modal-body .select-all-row .form-check-label {
            font-weight: 600;
            cursor: pointer;
        }
        
        .file-upload-area {
            border: 2px dashed #dee2e6;
            border-radius: 12px;
            padding: 30px 20px;
            text-align: center;
            transition: all 0.3s;
            cursor: pointer;
        }
        .file-upload-area:hover,
        .file-upload-area.dragover {
            border-color: #0d6efd;
            background: #f0f7ff;
        }
        .file-upload-area i {
            font-size: 2.5rem;
            color: #6c757d;
        }
        
        /* Стили для скроллбара */
        .table-select-grid::-webkit-scrollbar {
            width: 6px;
        }
        .table-select-grid::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }
        .table-select-grid::-webkit-scrollbar-thumb {
            background: #c1c7cd;
            border-radius: 4px;
        }
        .table-select-grid::-webkit-scrollbar-thumb:hover {
            background: #a8aeb4;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
            .backup-card .icon { font-size: 2rem; }
            .btn-create-backup { width: 100%; }
            .table-select-grid {
                grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
                max-height: 250px;
            }
            .modal-dialog.modal-xl-custom {
                max-width: 100%;
                margin: 10px;
            }
        }
        
        @media (max-width: 576px) {
            .table-select-grid {
                grid-template-columns: 1fr 1fr;
                max-height: 200px;
            }
            .table-select-grid .form-check {
                padding: 4px 8px;
            }
            .table-select-grid .form-check-label {
                font-size: 0.8rem;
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
        
        .no-backups {
            padding: 40px 20px;
            text-align: center;
        }
        .no-backups .icon {
            font-size: 4rem;
            color: #dee2e6;
        }
        
        .alert {
            border-radius: 12px;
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
        
        .btn-group-actions .btn {
            font-size: 0.75rem;
            padding: 4px 8px;
        }
        
        .modal-header .modal-title {
            font-size: 1.1rem;
        }
        .modal-body {
            padding: 20px 24px;
        }
        .modal-footer {
            padding: 16px 24px;
        }
        
        .table-info-text {
            font-size: 0.85rem;
            color: #6c757d;
            margin-bottom: 12px;
            padding: 8px 12px;
            background: #f8f9fa;
            border-radius: 6px;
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
                <span class="text-muted small d-none d-sm-inline">Резервное копирование</span>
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
                    <h4 class="mb-0"><i class="bi bi-archive text-primary"></i> Резервное копирование</h4>
                    <small class="text-muted">Экспорт и импорт выбранных таблиц</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#exportModal">
                        <i class="bi bi-download"></i> Экспорт
                    </button>
                    <button class="btn btn-warning btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт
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

            <!-- Информация о последнем бэкапе -->
            <div class="backup-card">
                <div class="row align-items-center">
                    <div class="col-12 col-md-8">
                        <div class="d-flex align-items-center gap-3">
                            <div class="icon">
                                <i class="bi bi-database"></i>
                            </div>
                            <div>
                                <h5 class="mb-1">База данных: <?= DB_NAME ?></h5>
                                <div class="last-backup">
                                    <?php if ($last_backup): ?>
                                        <i class="bi bi-clock"></i> Последнее резервное копирование: <strong><?= htmlspecialchars($last_backup) ?></strong>
                                    <?php else: ?>
                                        <i class="bi bi-clock"></i> Резервное копирование ещё не выполнялось
                                    <?php endif; ?>
                                </div>
                                <div class="last-backup mt-1">
                                    <i class="bi bi-hdd"></i> Всего бэкапов: <strong><?= count($backups) ?></strong>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-md-4 text-md-end mt-3 mt-md-0">
                        <button class="btn btn-primary btn-create-backup" data-bs-toggle="modal" data-bs-target="#exportModal">
                            <i class="bi bi-plus-circle"></i> Экспорт таблиц
                        </button>
                    </div>
                </div>
            </div>

            <!-- Список бэкапов -->
            <div class="backup-table">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>Название файла</th>
                                <th>Размер</th>
                                <th>Дата создания</th>
                                <th style="width: 200px;">Действия</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($backups)): ?>
                                <tr>
                                    <td colspan="4">
                                        <div class="no-backups">
                                            <div class="icon">
                                                <i class="bi bi-archive"></i>
                                            </div>
                                            <h5 class="mt-3 text-muted">Нет созданных бэкапов</h5>
                                            <p class="text-muted small">Создайте первый бэкап, нажав кнопку "Экспорт"</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($backups as $backup): ?>
                                    <tr>
                                        <td>
                                            <i class="bi bi-file-earmark-code"></i>
                                            <?= htmlspecialchars($backup['filename']) ?>
                                        </td>
                                        <td class="file-size"><?= $backup['size_formatted'] ?></td>
                                        <td class="file-date"><?= $backup['date_formatted'] ?></td>
                                        <td>
                                            <div class="d-flex gap-1 btn-group-actions">
                                                <button class="btn btn-sm btn-outline-success" 
                                                        onclick="importFile('<?= htmlspecialchars($backup['filename']) ?>')" 
                                                        title="Импорт">
                                                    <i class="bi bi-upload"></i>
                                                </button>
                                                <a href="?download=1&file=<?= urlencode($backup['filename']) ?>" 
                                                   class="btn btn-sm btn-outline-info" 
                                                   title="Скачать">
                                                    <i class="bi bi-download"></i>
                                                </a>
                                                <form method="POST" class="d-inline" 
                                                      onsubmit="return confirm('Удалить бэкап <?= htmlspecialchars($backup['filename']) ?>?')">
                                                    <input type="hidden" name="action" value="delete_backup">
                                                    <input type="hidden" name="backup_file" value="<?= htmlspecialchars($backup['filename']) ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Удалить">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Экспорт (увеличенный) -->
    <!-- ============================================ -->
    <div class="modal fade" id="exportModal" tabindex="-1">
        <div class="modal-dialog modal-xl-custom modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-download text-success"></i> Экспорт таблиц</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="export_selected">
                        
                        <div class="table-info-text">
                            <i class="bi bi-info-circle"></i> Выберите таблицы для экспорта. Будет создан SQL-файл с выбранными данными.
                        </div>
                        
                        <div class="select-all-row">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="selectAllExport">
                                <label class="form-check-label" for="selectAllExport">
                                    <i class="bi bi-check-all"></i> Выбрать все таблицы
                                </label>
                            </div>
                        </div>
                        
                        <div class="table-select-grid">
                            <?php foreach ($all_tables as $table): ?>
                                <?php 
                                $display_name = $table_names[$table] ?? $table;
                                $checked = in_array($table, ['teachers', 'students', 'classes', 'subgroups', 'subjects', 'rooms', 'schedule']) ? 'checked' : '';
                                ?>
                                <div class="form-check">
                                    <input class="form-check-input table-checkbox export-checkbox" 
                                           type="checkbox" 
                                           name="tables[]" 
                                           value="<?= htmlspecialchars($table) ?>"
                                           id="export_<?= htmlspecialchars($table) ?>"
                                           <?= $checked ?>>
                                    <label class="form-check-label" for="export_<?= htmlspecialchars($table) ?>">
                                        <?= htmlspecialchars($display_name) ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-download"></i> Экспортировать
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Импорт (увеличенный) -->
    <!-- ============================================ -->
    <div class="modal fade" id="importModal" tabindex="-1">
        <div class="modal-dialog modal-xl-custom modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data" id="importForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-upload text-warning"></i> Импорт таблиц</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="import_selected">
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold">Выберите файл для импорта</label>
                            <div class="file-upload-area" id="fileUploadArea">
                                <i class="bi bi-file-earmark-spreadsheet"></i>
                                <p class="mt-2 mb-0"><strong>Перетащите SQL-файл сюда</strong></p>
                                <p class="text-muted small">или нажмите для выбора файла</p>
                                <input type="file" class="d-none" id="backupFileInput" name="backup_file" accept=".sql">
                                <div id="fileInfo" class="d-none mt-2">
                                    <span class="badge bg-success" id="fileName"></span>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="removeFile">
                                        <i class="bi bi-x"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                        
                        <div class="table-info-text">
                            <i class="bi bi-exclamation-triangle text-warning"></i>
                            <span class="text-warning fw-bold">Внимание!</span>
                            Импорт перезапишет данные в выбранных таблицах. Будьте осторожны!
                        </div>
                        
                        <div class="select-all-row">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="selectAllImport">
                                <label class="form-check-label" for="selectAllImport">
                                    <i class="bi bi-check-all"></i> Выбрать все таблицы
                                </label>
                            </div>
                        </div>
                        
                        <div class="table-select-grid">
                            <?php foreach ($all_tables as $table): ?>
                                <?php 
                                $display_name = $table_names[$table] ?? $table;
                                $checked = in_array($table, ['teachers', 'students', 'classes', 'subgroups', 'subjects', 'rooms', 'schedule']) ? 'checked' : '';
                                ?>
                                <div class="form-check">
                                    <input class="form-check-input table-checkbox import-checkbox" 
                                           type="checkbox" 
                                           name="tables[]" 
                                           value="<?= htmlspecialchars($table) ?>"
                                           id="import_<?= htmlspecialchars($table) ?>"
                                           <?= $checked ?>>
                                    <label class="form-check-label" for="import_<?= htmlspecialchars($table) ?>">
                                        <?= htmlspecialchars($display_name) ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-warning" id="importSubmitBtn" disabled>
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

            // ============ Toast System ============
            window.showToast = function(message, type) {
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
            };

            // ============ Select All ============
            const selectAllExport = document.getElementById('selectAllExport');
            const selectAllImport = document.getElementById('selectAllImport');

            if (selectAllExport) {
                selectAllExport.addEventListener('change', function() {
                    document.querySelectorAll('.export-checkbox').forEach(function(cb) {
                        cb.checked = this.checked;
                    }.bind(this));
                });
            }

            if (selectAllImport) {
                selectAllImport.addEventListener('change', function() {
                    document.querySelectorAll('.import-checkbox').forEach(function(cb) {
                        cb.checked = this.checked;
                    }.bind(this));
                });
            }

            // ============ File Upload ============
            const fileUploadArea = document.getElementById('fileUploadArea');
            const fileInput = document.getElementById('backupFileInput');
            const fileInfo = document.getElementById('fileInfo');
            const fileName = document.getElementById('fileName');
            const removeFile = document.getElementById('removeFile');
            const importSubmitBtn = document.getElementById('importSubmitBtn');

            if (fileUploadArea) {
                fileUploadArea.addEventListener('click', function() {
                    fileInput.click();
                });

                fileUploadArea.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.classList.add('dragover');
                });

                fileUploadArea.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                });

                fileUploadArea.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                    
                    if (e.dataTransfer.files.length > 0) {
                        const file = e.dataTransfer.files[0];
                        if (file.name.toLowerCase().endsWith('.sql')) {
                            fileInput.files = e.dataTransfer.files;
                            handleFileSelect(file);
                        } else {
                            showToast('Пожалуйста, загрузите файл в формате SQL', 'warning');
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
                importSubmitBtn.disabled = false;
            }

            if (removeFile) {
                removeFile.addEventListener('click', function() {
                    fileInput.value = '';
                    fileInfo.classList.add('d-none');
                    importSubmitBtn.disabled = true;
                });
            }

            // ============ Import from backup list ============
            window.importFile = function(filename) {
                // Открываем модальное окно импорта
                const modal = new bootstrap.Modal(document.getElementById('importModal'));
                modal.show();
                
                // Показываем информацию о файле
                const fileInfo = document.getElementById('fileInfo');
                const fileName = document.getElementById('fileName');
                fileName.textContent = filename;
                fileInfo.classList.remove('d-none');
                document.getElementById('importSubmitBtn').disabled = false;
                
                // Создаём скрытое поле для имени файла
                const form = document.getElementById('importForm');
                let hiddenInput = form.querySelector('input[name="backup_file"]');
                if (!hiddenInput) {
                    hiddenInput = document.createElement('input');
                    hiddenInput.type = 'hidden';
                    hiddenInput.name = 'backup_file';
                    form.appendChild(hiddenInput);
                }
                hiddenInput.value = filename;
            };

            // ============ Auto-dismiss alerts ============
            setTimeout(function() {
                document.querySelectorAll('.alert-dismissible').forEach(function(alert) {
                    const closeBtn = alert.querySelector('.btn-close');
                    if (closeBtn) {
                        closeBtn.click();
                    }
                });
            }, 5000);

        })();
    </script>
</body>
</html>