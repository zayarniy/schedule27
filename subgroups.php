<?php
// subgroups.php

require_once 'config.php';
require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = Database::getInstance();
$message = '';
$error = '';

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterClass = isset($_GET['filter_class']) ? intval($_GET['filter_class']) : 0;
$sort = $_GET['sort'] ?? 'name';
$order = (isset($_GET['order']) && $_GET['order'] === 'desc') ? 'DESC' : 'ASC';

if (!in_array($sort, ['name', 'id', 'class_name'])) {
    $sort = 'name';
}

// ============================================
// POST-действия
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    if ($_POST['action'] === 'add') {
        $name = trim($_POST['name'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);
        if ($name === '' || $class_id <= 0) {
            $error = 'Заполните все поля';
        } else {
            try {
                $db->insert('subgroups', ['name' => $name, 'class_id' => $class_id]);
                $message = 'Подгруппа успешно добавлена';
            } catch (PDOException $e) {
                $error = $e->getCode() == 23000
                    ? 'Подгруппа с таким названием уже существует в этом классе'
                    : 'Ошибка: ' . $e->getMessage();
            }
        }
    }

    elseif ($_POST['action'] === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $class_id = intval($_POST['class_id'] ?? 0);
        if ($id > 0 && $name !== '' && $class_id > 0) {
            try {
                $db->update('subgroups', ['name' => $name, 'class_id' => $class_id], 'id = :id', ['id' => $id]);
                $message = 'Подгруппа успешно обновлена';
            } catch (PDOException $e) {
                $error = $e->getCode() == 23000
                    ? 'Подгруппа с таким названием уже существует в этом классе'
                    : 'Ошибка: ' . $e->getMessage();
            }
        } else {
            $error = 'Заполните все поля';
        }
    }

    elseif ($_POST['action'] === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        if ($id <= 0) {
            $error = 'Неверный ID';
        } else {
            try {
                $used = $db->fetchOne("SELECT COUNT(*) AS cnt FROM schedule WHERE subgroup_id = :id", ['id' => $id]);
                if ((int)$used['cnt'] > 0) {
                    $error = 'Невозможно удалить: подгруппа используется в расписании';
                } else {
                    $db->delete('subgroups', 'id = :id', ['id' => $id]);
                    $message = 'Подгруппа удалена';
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }

    elseif ($_POST['action'] === 'delete_multiple') {
        $idsRaw = $_POST['ids'] ?? [];
        $ids = is_array($idsRaw)
            ? array_map('intval', $idsRaw)
            : array_map('intval', explode(',', (string)$idsRaw));
        $ids = array_values(array_filter($ids, fn($v) => $v > 0));

        if (empty($ids)) {
            $error = 'Не выбрано ни одной подгруппы';
        } else {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                $stmt = $db->getConnection()->prepare("SELECT COUNT(*) AS cnt FROM schedule WHERE subgroup_id IN ($placeholders)");
                $stmt->execute($ids);
                $usedCount = (int)$stmt->fetch()['cnt'];

                if ($usedCount > 0) {
                    $error = "Невозможно удалить: некоторые подгруппы используются в расписании";
                } else {
                    $stmt = $db->getConnection()->prepare("DELETE FROM subgroups WHERE id IN ($placeholders)");
                    $stmt->execute($ids);
                    $message = 'Удалено подгрупп: ' . count($ids);
                }
            } catch (PDOException $e) {
                $error = 'Ошибка удаления: ' . $e->getMessage();
            }
        }
    }
}

// ============================================
// Выборка
// ============================================
$sql = "
    SELECT sg.*, c.class_number,
        (SELECT COUNT(*) FROM schedule WHERE subgroup_id = sg.id) AS schedule_count
    FROM subgroups sg
    LEFT JOIN classes c ON sg.class_id = c.id
";
$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(sg.name LIKE :search OR c.class_number LIKE :search)";
    $params['search'] = '%' . $search . '%';
}
if ($filterClass > 0) {
    $where[] = "sg.class_id = :class_id";
    $params['class_id'] = $filterClass;
}
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= $sort === 'class_name'
    ? " ORDER BY c.class_number $order, sg.name ASC"
    : " ORDER BY sg.$sort $order";

$subgroups = $db->fetchAll($sql, $params);
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");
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
        :root { --sidebar-width: 250px; }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f8f9fa; }

        .navbar-brand { font-weight: 700; }
        .navbar-brand i { color: #0d6efd; }

        .sidebar {
            position: fixed; top: 56px; left: 0; bottom: 0;
            width: var(--sidebar-width); background: #fff;
            border-right: 1px solid #dee2e6; padding: 20px 0;
            overflow-y: auto; z-index: 1000; transition: transform .3s;
        }
        .sidebar .nav-link {
            color: #495057; padding: 10px 20px;
            display: flex; align-items: center; gap: 10px;
        }
        .sidebar .nav-link:hover { background: #e9ecef; color: #0d6efd; }
        .sidebar .nav-link.active { background: #0d6efd; color: #fff; }
        .sidebar .nav-link i { width: 24px; text-align: center; }

        .main-content {
            margin-left: var(--sidebar-width);
            padding: 20px; margin-top: 56px;
            min-height: calc(100vh - 56px);
        }

        .toolbar {
            background: #fff; border-radius: 10px;
            padding: 16px 20px; margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0,0,0,.05);
        }

        .subgroups-table {
            background: #fff; border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 1px 4px rgba(0,0,0,.05);
        }
        .subgroups-table thead th {
            background: #f8f9fa; font-size: .85rem; font-weight: 600;
            text-transform: uppercase; letter-spacing: .3px;
            color: #6c757d; border-bottom: 2px solid #e9ecef;
            padding: 12px 16px; white-space: nowrap;
        }
        .subgroups-table tbody td {
            padding: 12px 16px; vertical-align: middle;
            border-bottom: 1px solid #f1f1f1;
        }
        .subgroups-table tbody tr:last-child td { border-bottom: none; }
        .subgroups-table tbody tr.row-selected { background: #e7f1ff; }
        .subgroups-table tbody tr.row-clickable { cursor: pointer; }
        .subgroups-table tbody tr.row-clickable:hover { background: #f8f9fa; }

        .row-checkbox {
            width: 18px; height: 18px; cursor: pointer;
            margin: 0; vertical-align: middle;
        }
        .row-checkbox:disabled { cursor: not-allowed; opacity: .4; }

        .action-btns {
            display: flex; gap: 4px; justify-content: flex-end;
        }
        .action-btns .btn { padding: 4px 8px; font-size: .8rem; }

        .toast-container {
            position: fixed; top: 70px; right: 20px;
            z-index: 9999; max-width: 350px;
        }
        .toast-container .toast {
            box-shadow: 0 4px 16px rgba(0,0,0,.12);
            border: none; border-radius: 10px;
        }

        .sidebar-overlay {
            display: none; position: fixed; inset: 0;
            background: rgba(0,0,0,.4); z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
        }
    </style>
</head>
<body
    data-flash-message="<?= htmlspecialchars($message, ENT_QUOTES) ?>"
    data-flash-error="<?= htmlspecialchars($error, ENT_QUOTES) ?>"
>

<!-- Navbar -->
<nav class="navbar navbar-light bg-white shadow-sm fixed-top">
    <div class="container-fluid">
        <div class="d-flex align-items-center gap-2">
            <button class="navbar-toggler d-md-none border-0" type="button" id="menuToggle">
                <span class="navbar-toggler-icon"></span>
            </button>
            <a class="navbar-brand" href="dashboard.html">
                <i class="bi bi-calendar3"></i> Расписание 27
            </a>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="text-muted small d-none d-sm-inline">Подгруппы</span>
            <a href="logout.php" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-box-arrow-right"></i>
            </a>
        </div>
    </div>
</nav>

<div class="toast-container" id="toastContainer"></div>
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

<!-- Main -->
<div class="main-content">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-0"><i class="bi bi-layers text-primary"></i> Подгруппы</h4>
            <small class="text-muted">Всего: <?= count($subgroups) ?></small>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="openAddModalBtn">
            <i class="bi bi-plus-circle"></i> Добавить подгруппу
        </button>
    </div>

    <!-- Toolbar -->
    <div class="toolbar">
        <form method="GET" class="d-flex flex-wrap gap-2 align-items-center mb-3">
            <div class="position-relative flex-grow-1" style="min-width: 200px;">
                <i class="bi bi-search position-absolute" style="left:12px;top:50%;transform:translateY(-50%);color:#6c757d;"></i>
                <input type="text" class="form-control" name="search" style="padding-left:36px;"
                       placeholder="Поиск по названию или классу..."
                       value="<?= htmlspecialchars($search) ?>" id="searchInput">
            </div>
            <select class="form-select" name="filter_class" style="width:auto;min-width:160px;">
                <option value="0">Все классы</option>
                <?php foreach ($classes as $class): ?>
                    <option value="<?= $class['id'] ?>" <?= $filterClass == $class['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($class['class_number']) ?> класс
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-search"></i> Найти
            </button>
            <?php if ($search !== '' || $filterClass > 0): ?>
                <a href="subgroups.php" class="btn btn-outline-secondary">
                    <i class="bi bi-x-circle"></i> Сбросить
                </a>
            <?php endif; ?>
        </form>

        <div class="d-flex flex-wrap align-items-center gap-3 pt-2 border-top">
            <div class="form-check mb-0">
                <input type="checkbox" class="form-check-input" id="selectAllCheckbox">
                <label class="form-check-label" for="selectAllCheckbox">
                    <strong>Выбрать все</strong>
                </label>
            </div>
            <button type="button" class="btn btn-danger btn-sm" id="deleteSelectedBtn" disabled>
                <i class="bi bi-trash"></i> Удалить выбранные (<span id="selectedCount">0</span>)
            </button>
        </div>
    </div>

    <!-- Table -->
    <?php if (empty($subgroups)): ?>
        <div class="text-center py-5 bg-white rounded">
            <i class="bi bi-layers" style="font-size:4rem;color:#dee2e6;"></i>
            <h5 class="mt-3 text-muted">Подгруппы не найдены</h5>
        </div>
    <?php else: ?>
        <div class="subgroups-table">
            <div class="table-responsive">
                <table class="table mb-0" id="subgroupsTable">
                    <thead>
                        <tr>
                            <th style="width:40px;"></th>
                            <th style="width:70px;">ID</th>
                            <th>Название</th>
                            <th style="width:140px;">Класс</th>
                            <th style="width:160px;">В расписании</th>
                            <th style="width:130px;text-align:right;">Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($subgroups as $sg): ?>
                            <?php $canDelete = (int)$sg['schedule_count'] === 0; ?>
                            <tr data-id="<?= $sg['id'] ?>"
                                class="<?= $canDelete ? 'row-clickable' : '' ?>">
                                <td>
                                    <input type="checkbox"
                                        class="form-check-input row-checkbox js-row-checkbox"
                                        value="<?= $sg['id'] ?>"
                                        data-can-delete="<?= $canDelete ? '1' : '0' ?>">
                                </td>
                                <td><span class="text-muted">#<?= $sg['id'] ?></span></td>
                                <td>
                                    <i class="bi bi-layers text-primary me-2"></i>
                                    <strong><?= htmlspecialchars($sg['name']) ?></strong>
                                </td>
                                <td>
                                    <span class="badge bg-primary bg-opacity-10 text-primary">
                                        <?= htmlspecialchars($sg['class_number']) ?> класс
                                    </span>
                                </td>
                                <td>
                                    <?php if ((int)$sg['schedule_count'] > 0): ?>
                                        <span class="badge bg-warning text-dark">
                                            <i class="bi bi-calendar-check"></i>
                                            <?= (int)$sg['schedule_count'] ?> занятий
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted small">не используется</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-btns">
                                        <button type="button"
                                                class="btn btn-outline-primary btn-sm js-edit-btn"
                                                data-id="<?= $sg['id'] ?>"
                                                data-name="<?= htmlspecialchars($sg['name'], ENT_QUOTES) ?>"
                                                data-class="<?= $sg['class_id'] ?>"
                                                title="Редактировать">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <button type="button"
                                                class="btn btn-outline-danger btn-sm js-delete-btn"
                                                data-id="<?= $sg['id'] ?>"
                                                data-name="<?= htmlspecialchars($sg['name'], ENT_QUOTES) ?>"
                                                <?= $canDelete ? '' : 'disabled' ?>
                                                title="<?= $canDelete ? 'Удалить' : 'Используется в расписании' ?>">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Modal: Add -->
<div class="modal fade" id="addModal" tabindex="-1">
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
                        <label class="form-label">Название <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="name" required
                               placeholder="Например: 8.1, 8.2, 8 мед">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Класс <span class="text-danger">*</span></label>
                        <select class="form-select" name="class_id" required>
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

<!-- Modal: Edit -->
<div class="modal fade" id="editModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" id="editId">
                    <div class="mb-3">
                        <label class="form-label">Название <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="name" id="editName" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Класс <span class="text-danger">*</span></label>
                        <select class="form-select" name="class_id" id="editClassId" required>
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

<!-- Скрытые формы -->
<form method="POST" id="deleteForm" style="display:none;">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" id="deleteId">
</form>

<form method="POST" id="deleteMultipleForm" style="display:none;">
    <input type="hidden" name="action" value="delete_multiple">
    <div id="deleteMultipleIds"></div>
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    console.log('[subgroups] DOMContentLoaded — старт');

    // ============================================
    // Toast
    // ============================================
    const toastContainer = document.getElementById('toastContainer');

    function showToast(message, type) {
        if (!message) return;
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
        const titles = {
            success: 'Успех', danger: 'Ошибка',
            warning: 'Внимание', info: 'Информация'
        };

        const id = 'toast_' + Date.now();
        const html = `
            <div id="${id}" class="toast ${colors[type] || 'bg-info'}" role="alert" data-bs-delay="5000">
                <div class="toast-header ${colors[type] || 'bg-info'}">
                    <i class="bi ${icons[type] || 'bi-info-circle'} me-2"></i>
                    <strong class="me-auto">${titles[type] || 'Инфо'}</strong>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="toast"></button>
                </div>
                <div class="toast-body">${message}</div>
            </div>
        `;
        toastContainer.insertAdjacentHTML('beforeend', html);
        const el = document.getElementById(id);
        new bootstrap.Toast(el, { autohide: true, delay: 5000 }).show();
        el.addEventListener('hidden.bs.toast', () => el.remove());
    }

    // Flash-сообщения из data-атрибутов body
    const flashMessage = document.body.dataset.flashMessage || '';
    const flashError = document.body.dataset.flashError || '';
    if (flashMessage) showToast(flashMessage, 'success');
    if (flashError) showToast(flashError, 'danger');

    // ============================================
    // Sidebar
    // ============================================
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const menuToggle = document.getElementById('menuToggle');

    if (menuToggle) menuToggle.addEventListener('click', () => {
        sidebar.classList.toggle('show');
        overlay.classList.toggle('show');
    });
    if (overlay) overlay.addEventListener('click', () => {
        sidebar.classList.remove('show');
        overlay.classList.remove('show');
    });

    // ============================================
    // ВЫБОР ЧЕКБОКСОВ
    // ============================================
    const selectAllCheckbox = document.getElementById('selectAllCheckbox');
    const deleteSelectedBtn = document.getElementById('deleteSelectedBtn');
    const selectedCountEl = document.getElementById('selectedCount');
    const table = document.getElementById('subgroupsTable');

    console.log('[subgroups] selectAllCheckbox:', selectAllCheckbox);
    console.log('[subgroups] deleteSelectedBtn:', deleteSelectedBtn);
    console.log('[subgroups] table:', table);

function getAllRowCheckboxes() {
    if (!table) return [];
    return table.querySelectorAll('.js-row-checkbox');
}

function getCheckedIds() {
    if (!table) return [];
    const ids = [];
    table.querySelectorAll('.js-row-checkbox:checked').forEach(cb => {
        ids.push(cb.value);
    });
    return ids;
}

// Получить отдельно: какие можно удалить, какие нельзя
function getCheckedSplit() {
    const deletable = [];
    const notDeletable = [];
    if (!table) return { deletable, notDeletable };
    table.querySelectorAll('.js-row-checkbox:checked').forEach(cb => {
        if (cb.dataset.canDelete === '1') deletable.push(cb.value);
        else notDeletable.push(cb.value);
    });
    return { deletable, notDeletable };
}

    function updateUI() {
        const total = getAllRowCheckboxes().length;
        const checked = getCheckedIds().length;

const { deletable, notDeletable } = getCheckedSplit();
const totalChecked = deletable.length + notDeletable.length;
if (selectedCountEl) {
    selectedCountEl.textContent = totalChecked;
    if (notDeletable.length > 0) {
        selectedCountEl.title = 'Из них можно удалить: ' + deletable.length;
    } else {
        selectedCountEl.title = '';
    }
}
        if (deleteSelectedBtn) deleteSelectedBtn.disabled = checked === 0;

if (selectAllCheckbox) {
    const total = getAllRowCheckboxes().length;
    if (total === 0) {
        selectAllCheckbox.disabled = true;
        selectAllCheckbox.checked = false;
        selectAllCheckbox.indeterminate = false;
    } else {
        selectAllCheckbox.disabled = false;
        if (totalChecked === 0) {
            selectAllCheckbox.checked = false;
            selectAllCheckbox.indeterminate = false;
        } else if (totalChecked === total) {
            selectAllCheckbox.checked = true;
            selectAllCheckbox.indeterminate = false;
        } else {
            selectAllCheckbox.checked = false;
            selectAllCheckbox.indeterminate = true;
        }
    }
}

        // Подсветка строк
        if (table) {
            table.querySelectorAll('tbody tr').forEach(tr => {
                const cb = tr.querySelector('.js-row-checkbox');
                if (cb && cb.checked) tr.classList.add('row-selected');
                else tr.classList.remove('row-selected');
            });
        }
    }

    // ==== ДЕЛЕГИРОВАНИЕ — работает всегда ====
    document.addEventListener('change', function (e) {
        if (e.target && e.target.classList.contains('js-row-checkbox')) {
            console.log('[subgroups] checkbox change:', e.target.value, e.target.checked);
            updateUI();
        }
        if (e.target && e.target.id === 'selectAllCheckbox') {
            const state = e.target.checked;
            console.log('[subgroups] selectAll changed:', state);
            getAllRowCheckboxes().forEach(cb => { cb.checked = state; });
            updateUI();
        }
    });

    // ==== КЛИК ПО СТРОКЕ — переключает чекбокс ====
    if (table) {
        table.addEventListener('click', function (e) {
            // Игнорируем клики по интерактивным элементам
            if (e.target.closest('button') ||
                e.target.closest('a') ||
                e.target.tagName === 'INPUT' ||
                e.target.tagName === 'LABEL') {
                return;
            }

            const tr = e.target.closest('tr');
            if (!tr) return;

const cb = tr.querySelector('.js-row-checkbox');
if (!cb) return;

cb.checked = !cb.checked;
updateUI();
        });
    }

    // ==== КНОПКА УДАЛЕНИЯ ВЫБРАННЫХ ====
if (deleteSelectedBtn) {
    deleteSelectedBtn.addEventListener('click', function () {
        const { deletable, notDeletable } = getCheckedSplit();

        if (deletable.length === 0 && notDeletable.length === 0) {
            showToast('Не выбрано ни одной подгруппы', 'warning');
            return;
        }

        if (deletable.length === 0) {
            showToast('Все выбранные подгруппы используются в расписании — удаление невозможно', 'danger');
            return;
        }

        let msg = 'Удалить выбранные подгруппы?\n\n';
        msg += '• Будет удалено: ' + deletable.length + '\n';
        if (notDeletable.length > 0) {
            msg += '• Будет пропущено (используются в расписании): ' + notDeletable.length;
        }

        if (!confirm(msg)) return;

        const container = document.getElementById('deleteMultipleIds');
        container.innerHTML = '';
        deletable.forEach(id => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'ids[]';
            inp.value = id;
            container.appendChild(inp);
        });

        document.getElementById('deleteMultipleForm').submit();
    });
}

    // ==== РЕДАКТИРОВАНИЕ ====
    document.addEventListener('click', function (e) {
        const editBtn = e.target.closest('.js-edit-btn');
        if (editBtn) {
            e.preventDefault();
            e.stopPropagation();

            document.getElementById('editId').value = editBtn.dataset.id;
            document.getElementById('editName').value = editBtn.dataset.name;
            document.getElementById('editClassId').value = editBtn.dataset.class;

            new bootstrap.Modal(document.getElementById('editModal')).show();
        }
    });

    // ==== УДАЛЕНИЕ ОДНОЙ ====
    document.addEventListener('click', function (e) {
        const delBtn = e.target.closest('.js-delete-btn');
        if (!delBtn) return;
        if (delBtn.disabled) return;

        e.preventDefault();
        e.stopPropagation();

        const id = delBtn.dataset.id;
        const name = delBtn.dataset.name;

        if (!confirm('Удалить подгруппу "' + name + '"?')) return;

        document.getElementById('deleteId').value = id;
        document.getElementById('deleteForm').submit();
    });

    // ==== Кнопка "Добавить" ====
    const openAddBtn = document.getElementById('openAddModalBtn');
    if (openAddBtn) {
        openAddBtn.addEventListener('click', function () {
            new bootstrap.Modal(document.getElementById('addModal')).show();
        });
    }

    // ==== Enter в поиске ====
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        searchInput.addEventListener('keypress', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                this.form.submit();
            }
        });
    }

    // Начальная синхронизация UI
    updateUI();

    console.log('[subgroups] инициализация завершена');
});
</script>
</body>
</html>