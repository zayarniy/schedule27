<?php
// subjects.php - Управление предметами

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
// Обработка действий
// ============================================

// Добавление предмета
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $name = trim($_POST['name'] ?? '');
        if (!empty($name)) {
            try {
                $db->insert('subjects', ['name' => $name]);
                $message = 'Предмет успешно добавлен';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Предмет с таким названием уже существует';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        } else {
            $error = 'Введите название предмета';
        }
    }
    
    // Редактирование предмета
    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        if ($id > 0 && !empty($name)) {
            try {
                $db->update('subjects', ['name' => $name], 'id = :id', ['id' => $id]);
                $message = 'Предмет успешно обновлён';
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $error = 'Предмет с таким названием уже существует';
                } else {
                    $error = 'Ошибка: ' . $e->getMessage();
                }
            }
        } else {
            $error = 'Заполните все поля';
        }
    }
    
    // Удаление предмета
    elseif ($_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            $db->delete('subjects', 'id = :id', ['id' => $id]);
            $message = 'Предмет удалён';
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                $error = 'Невозможно удалить предмет, так как он используется в расписании или привязан к учителю';
            } else {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Массовое удаление
    elseif ($_POST['action'] === 'delete_multiple' && isset($_POST['ids'])) {
        $ids = array_map('intval', $_POST['ids']);
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                $stmt = $db->getConnection()->prepare("DELETE FROM subjects WHERE id IN ($placeholders)");
                $stmt->execute($ids);
                $message = 'Выбранные предметы удалены';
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
                // Определяем разделитель
                $firstLine = fgets($handle);
                rewind($handle);
                
                $delimiter = detectCsvDelimiter($firstLine);
                
                $imported = 0;
                $skipped = 0;
                $errors = [];
                
                while (($data = fgetcsv($handle, 1000, $delimiter)) !== false) {
                    // Проверяем, что строка не пустая
                    if (empty(array_filter($data))) {
                        continue;
                    }
                    
                    $name = trim($data[0] ?? '');
                    if (!empty($name)) {
                        try {
                            // Проверяем, существует ли уже
                            $exists = $db->fetchOne("SELECT id FROM subjects WHERE name = :name", ['name' => $name]);
                            if (!$exists) {
                                $db->insert('subjects', ['name' => $name]);
                                $imported++;
                            } else {
                                $skipped++;
                            }
                        } catch (PDOException $e) {
                            $errors[] = 'Ошибка при импорте "' . $name . '": ' . $e->getMessage();
                        }
                    }
                }
                fclose($handle);
                
                $message = "Импорт завершён: добавлено $imported предметов";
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
    $subjects = $db->fetchAll("SELECT name FROM subjects ORDER BY name");
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="subjects_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Название предмета']);
    
    foreach ($subjects as $subject) {
        fputcsv($output, [$subject['name']]);
    }
    
    fclose($output);
    exit;
}

// ============================================
// Получение списка предметов
// ============================================
$subjects = $db->fetchAll("SELECT * FROM subjects ORDER BY name");

// Проверяем, используется ли предмет в расписании
foreach ($subjects as &$subject) {
    $used = $db->fetchOne(
        "SELECT COUNT(*) AS count FROM schedule WHERE subject_id = :id",
        ['id' => $subject['id']]
    );
    $subject['used_in_schedule'] = ($used['count'] ?? 0) > 0;
    
    $usedTeachers = $db->fetchOne(
        "SELECT COUNT(*) AS count FROM teacher_subjects WHERE subject_id = :id",
        ['id' => $subject['id']]
    );
    $subject['used_by_teachers'] = ($usedTeachers['count'] ?? 0) > 0;
}

// ============================================
// Вспомогательная функция для определения разделителя CSV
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
    <title>Предметы — Расписание 27</title>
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
        
        .subject-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
        }
        .subject-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0,0,0,0.08);
        }
        .subject-card .subject-icon {
            font-size: 2.5rem;
            opacity: 0.5;
        }
        .subject-card .subject-name {
            font-size: 1.1rem;
            font-weight: 600;
        }
        .subject-card .subject-icon.math { color: #0d6efd; }
        .subject-card .subject-icon.language { color: #198754; }
        .subject-card .subject-icon.science { color: #ffc107; }
        .subject-card .subject-icon.history { color: #dc3545; }
        .subject-card .subject-icon.art { color: #6f42c1; }
        .subject-card .subject-icon.sport { color: #fd7e14; }
        
        .stat-badge {
            background: #f8f9fa;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.75rem;
            color: #6c757d;
        }
        
        .badge-used {
            font-size: 0.7rem;
            padding: 2px 8px;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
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
        
        .subject-count {
            font-size: 0.85rem;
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
                <span class="text-muted small d-none d-sm-inline">Предметы</span>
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
                    <h4 class="mb-0"><i class="bi bi-book text-primary"></i> Предметы</h4>
                    <small class="text-muted">Всего: <?= count($subjects) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv" class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addSubjectModal">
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

            <!-- Bulk Actions -->
            <?php if (!empty($subjects)): ?>
            <div class="table-actions">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="selectAll">
                        <label class="form-check-label small" for="selectAll">Выбрать все</label>
                    </div>
                    <form method="POST" class="d-inline" id="bulkDeleteForm" onsubmit="return confirm('Удалить выбранные предметы?')">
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

            <!-- Subjects Grid -->
            <?php if (empty($subjects)): ?>
                <div class="text-center py-5">
                    <i class="bi bi-book" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Предметы не добавлены</h5>
                    <p class="text-muted small">Нажмите «Добавить» или импортируйте из CSV</p>
                    <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addSubjectModal">
                        <i class="bi bi-plus-circle"></i> Добавить первый предмет
                    </button>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php 
                    $icons = [
                        'math' => ['icon' => 'bi bi-calculator', 'class' => 'math'],
                        'language' => ['icon' => 'bi bi-book', 'class' => 'language'],
                        'science' => ['icon' => 'bi bi-flask', 'class' => 'science'],
                        'history' => ['icon' => 'bi bi-clock-history', 'class' => 'history'],
                        'art' => ['icon' => 'bi bi-palette', 'class' => 'art'],
                        'sport' => ['icon' => 'bi bi-heart-pulse', 'class' => 'sport']
                    ];
                    $iconKeys = array_keys($icons);
                    ?>
                    <?php foreach ($subjects as $index => $subject): ?>
                        <?php 
                        $iconKey = $iconKeys[$index % count($iconKeys)];
                        $iconData = $icons[$iconKey];
                        ?>
                        <div class="col-6 col-sm-4 col-md-3 col-lg-2">
                            <div class="card subject-card h-100 text-center">
                                <div class="card-body d-flex flex-column">
                                    <div class="subject-icon <?= $iconData['class'] ?>">
                                        <i class="<?= $iconData['icon'] ?>"></i>
                                    </div>
                                    <div class="subject-name mt-2"><?= htmlspecialchars($subject['name']) ?></div>
                                    <div class="mt-1">
                                        <span class="stat-badge">ID: <?= $subject['id'] ?></span>
                                    </div>
                                    <div class="mt-1 d-flex flex-wrap justify-content-center gap-1">
                                        <?php if ($subject['used_in_schedule']): ?>
                                            <span class="badge bg-warning bg-opacity-10 text-warning badge-used">
                                                <i class="bi bi-calendar"></i> В расписании
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($subject['used_by_teachers']): ?>
                                            <span class="badge bg-info bg-opacity-10 text-info badge-used">
                                                <i class="bi bi-person"></i> У учителей
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mt-auto pt-2 d-flex justify-content-center gap-1">
                                        <button class="btn btn-outline-primary btn-sm" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#editSubjectModal"
                                                data-id="<?= $subject['id'] ?>"
                                                data-name="<?= htmlspecialchars($subject['name']) ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <?php if (!$subject['used_in_schedule'] && !$subject['used_by_teachers']): ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Удалить предмет «<?= htmlspecialchars($subject['name']) ?>»?')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $subject['id'] ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button class="btn btn-outline-secondary btn-sm" disabled title="Предмет используется и не может быть удалён">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                        <div class="form-check mt-1">
                                            <input class="form-check-input subject-checkbox" type="checkbox" 
                                                   name="subject_ids[]" value="<?= $subject['id'] ?>"
                                                   <?= ($subject['used_in_schedule'] || $subject['used_by_teachers']) ? 'disabled' : '' ?>>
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
    <!-- Modal: Добавить предмет -->
    <!-- ============================================ -->
    <div class="modal fade" id="addSubjectModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Добавить предмет</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        <div class="mb-3">
                            <label for="subjectNameAdd" class="form-label">Название предмета</label>
                            <input type="text" class="form-control" id="subjectNameAdd" name="name" 
                                   placeholder="Например: Математика, Физика, Литература" required autofocus>
                        </div>
                        <div class="text-muted small">
                            <i class="bi bi-info-circle"></i> Название должно быть уникальным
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
    <!-- Modal: Редактировать предмет -->
    <!-- ============================================ -->
    <div class="modal fade" id="editSubjectModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать предмет</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" id="editSubjectId">
                        <div class="mb-3">
                            <label for="subjectNameEdit" class="form-label">Название предмета</label>
                            <input type="text" class="form-control" id="subjectNameEdit" name="name" required>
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
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт предметов из CSV</h5>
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
                                <li>Первая колонка — название предмета</li>
                                <li>Заголовок <strong>не обязателен</strong></li>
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
            const editModal = document.getElementById('editSubjectModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    const id = button.getAttribute('data-id');
                    const name = button.getAttribute('data-name');
                    
                    document.getElementById('editSubjectId').value = id;
                    document.getElementById('subjectNameEdit').value = name;
                });
            }

            // ============ Select All ============
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.subject-checkbox:not([disabled])');
            const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
            const selectedCount = document.getElementById('selectedCount');

            function updateBulkActions() {
                const checked = document.querySelectorAll('.subject-checkbox:checked');
                const count = checked.length;
                
                if (selectedCount) {
                    selectedCount.textContent = 'Выбрано: ' + count;
                }
                
                if (bulkDeleteBtn) {
                    bulkDeleteBtn.disabled = count === 0;
                }
                
                // Update hidden input with selected IDs
                const ids = Array.from(checked).map(function(cb) { return cb.value; });
                const bulkIds = document.getElementById('bulkIds');
                if (bulkIds) {
                    bulkIds.value = ids.join(',');
                }
            }

            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    const allCheckboxes = document.querySelectorAll('.subject-checkbox:not([disabled])');
                    allCheckboxes.forEach(function(cb) {
                        cb.checked = selectAll.checked;
                    });
                    updateBulkActions();
                });
            }

            checkboxes.forEach(function(cb) {
                cb.addEventListener('change', updateBulkActions);
            });

            // Initial update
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

        })();
    </script>
</body>
</html>