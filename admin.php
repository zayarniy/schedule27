<?php
// admin.php - Управление пользователями (только для admin)

require_once 'auth.php';

// ============ Проверка авторизации и прав ============
if (empty($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
if ($db->connect_error) {
    die('Ошибка подключения к БД: ' . $db->connect_error);
}
$db->set_charset('utf8mb4');

// Получаем текущего пользователя
$stmt = $db->prepare('SELECT id, username, full_name, role FROM users WHERE id = ?');
$stmt->bind_param('i', $_SESSION['user_id']);
$stmt->execute();
$currentUser = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$currentUser || $currentUser['role'] !== 'admin') {
    http_response_code(403);
    die('Доступ запрещён. Требуются права администратора.');
}

// ============ CSRF-токен ============
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// ============ Обработка POST-действий ============
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $message = 'Неверный CSRF-токен. Обновите страницу.';
        $messageType = 'danger';
    } else {
        $action = $_POST['action'] ?? '';

        // -------- Добавление --------
        if ($action === 'create') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $fullName = trim($_POST['full_name'] ?? '');
            $role     = $_POST['role'] ?? 'teacher';
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            $validRoles = ['admin', 'teacher', 'student', 'tutor'];

            if ($username === '' || $password === '' || $fullName === '') {
                $message = 'Заполните все обязательные поля.';
                $messageType = 'danger';
            } elseif (!in_array($role, $validRoles, true)) {
                $message = 'Недопустимая роль.';
                $messageType = 'danger';
            } elseif (mb_strlen($password) < 6) {
                $message = 'Пароль должен быть не короче 6 символов.';
                $messageType = 'danger';
            } else {
                // Проверка уникальности username
                $chk = $db->prepare('SELECT id FROM users WHERE username = ?');
                $chk->bind_param('s', $username);
                $chk->execute();
                if ($chk->get_result()->num_rows > 0) {
                    $message = 'Пользователь с таким логином уже существует.';
                    $messageType = 'danger';
                } else {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $ins = $db->prepare(
                        'INSERT INTO users (username, password_hash, full_name, role, is_active)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $ins->bind_param('ssssi', $username, $hash, $fullName, $role, $isActive);
                    if ($ins->execute()) {
                        $message = 'Пользователь успешно добавлен.';
                        $messageType = 'success';
                    } else {
                        $message = 'Ошибка при добавлении: ' . $ins->error;
                        $messageType = 'danger';
                    }
                    $ins->close();
                }
                $chk->close();
            }
        }

        // -------- Редактирование --------
        if ($action === 'update') {
            $id       = (int)($_POST['id'] ?? 0);
            $username = trim($_POST['username'] ?? '');
            $fullName = trim($_POST['full_name'] ?? '');
            $role     = $_POST['role'] ?? 'teacher';
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $password = $_POST['password'] ?? '';

            $validRoles = ['admin', 'teacher', 'student', 'tutor'];

            if ($id <= 0 || $username === '' || $fullName === '') {
                $message = 'Заполните все обязательные поля.';
                $messageType = 'danger';
            } elseif (!in_array($role, $validRoles, true)) {
                $message = 'Недопустимая роль.';
                $messageType = 'danger';
            } else {
                // Проверка уникальности username (кроме себя)
                $chk = $db->prepare('SELECT id FROM users WHERE username = ? AND id <> ?');
                $chk->bind_param('si', $username, $id);
                $chk->execute();
                $dup = $chk->get_result()->num_rows > 0;
                $chk->close();

                if ($dup) {
                    $message = 'Логин уже занят другим пользователем.';
                    $messageType = 'danger';
                } else {
                    // Защита: нельзя снять с себя роль admin
                    if ($id === (int)$currentUser['id'] && $role !== 'admin') {
                        $message = 'Нельзя снять с себя роль администратора.';
                        $messageType = 'danger';
                    } else {
                        // Защита: нельзя деактивировать себя
                        if ($id === (int)$currentUser['id'] && $isActive === 0) {
                            $message = 'Нельзя деактивировать собственную учётную запись.';
                            $messageType = 'danger';
                        } else {
                            if ($password !== '') {
                                if (mb_strlen($password) < 6) {
                                    $message = 'Пароль должен быть не короче 6 символов.';
                                    $messageType = 'danger';
                                } else {
                                    $hash = password_hash($password, PASSWORD_BCRYPT);
                                    $upd = $db->prepare(
                                        'UPDATE users
                                         SET username = ?, full_name = ?, role = ?, is_active = ?, password_hash = ?
                                         WHERE id = ?'
                                    );
                                    $upd->bind_param('sssisi', $username, $fullName, $role, $isActive, $hash, $id);
                                    $ok = $upd->execute();
                                    $upd->close();
                                    $message = $ok ? 'Пользователь обновлён.' : 'Ошибка обновления: ' . $db->error;
                                    $messageType = $ok ? 'success' : 'danger';
                                }
                            } else {
                                $upd = $db->prepare(
                                    'UPDATE users
                                     SET username = ?, full_name = ?, role = ?, is_active = ?
                                     WHERE id = ?'
                                );
                                $upd->bind_param('sssii', $username, $fullName, $role, $isActive, $id);
                                $ok = $upd->execute();
                                $upd->close();
                                $message = $ok ? 'Пользователь обновлён.' : 'Ошибка обновления: ' . $db->error;
                                $messageType = $ok ? 'success' : 'danger';
                            }
                        }
                    }
                }
            }
        }

        // -------- Удаление --------
        if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $message = 'Некорректный ID.';
                $messageType = 'danger';
            } elseif ($id === (int)$currentUser['id']) {
                $message = 'Нельзя удалить собственную учётную запись.';
                $messageType = 'danger';
            } else {
                // Защита: нельзя удалить последнего администратора
                $q = $db->prepare("SELECT COUNT(*) AS c FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?");
                $q->bind_param('i', $id);
                $q->execute();
                $adminsLeft = (int)$q->get_result()->fetch_assoc()['c'];
                $q->close();

                // Проверяем, является ли удаляемый админом
                $q2 = $db->prepare("SELECT role FROM users WHERE id = ?");
                $q2->bind_param('i', $id);
                $q2->execute();
                $target = $q2->get_result()->fetch_assoc();
                $q2->close();

                if ($target && $target['role'] === 'admin' && $adminsLeft < 1) {
                    $message = 'Нельзя удалить последнего администратора.';
                    $messageType = 'danger';
                } else {
                    $del = $db->prepare('DELETE FROM users WHERE id = ?');
                    $del->bind_param('i', $id);
                    $ok = $del->execute();
                    $del->close();
                    $message = $ok ? 'Пользователь удалён.' : 'Ошибка удаления: ' . $db->error;
                    $messageType = $ok ? 'success' : 'danger';
                }
            }
        }
    }
}

// ============ Получение списка пользователей ============
$search = trim($_GET['q'] ?? '');
if ($search !== '') {
    $like = '%' . $search . '%';
    $stmt = $db->prepare(
        'SELECT id, username, full_name, role, is_active, last_login, created_at
         FROM users
         WHERE username LIKE ? OR full_name LIKE ?
         ORDER BY id DESC'
    );
    $stmt->bind_param('ss', $like, $like);
} else {
    $stmt = $db->prepare(
        'SELECT id, username, full_name, role, is_active, last_login, created_at
         FROM users
         ORDER BY id DESC'
    );
}
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Редактируемый пользователь (если передан ?edit=ID)
$editUser = null;
if (!empty($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    $es = $db->prepare('SELECT id, username, full_name, role, is_active FROM users WHERE id = ?');
    $es->bind_param('i', $eid);
    $es->execute();
    $editUser = $es->get_result()->fetch_assoc();
    $es->close();
}

function roleLabel(string $role): string {
    return [
        'admin'   => 'Администратор',
        'teacher' => 'Учитель',
        'student' => 'Ученик',
        'tutor'   => 'Тьютор',
    ][$role] ?? $role;
}

function roleBadge(string $role): string {
    $map = [
        'admin'   => 'danger',
        'teacher' => 'primary',
        'student' => 'success',
        'tutor'   => 'warning',
    ];
    $color = $map[$role] ?? 'secondary';
    return '<span class="badge bg-' . $color . '">' . htmlspecialchars(roleLabel($role)) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="ru">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Администрирование — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root { --primary-color: #0d6efd; --sidebar-width: 250px; }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f8f9fa; }

        .navbar-brand { font-weight: 700; font-size: 1.2rem; }
        .navbar-brand i { color: #0d6efd; }
        .navbar .user-info { display: flex; align-items: center; gap: 12px; }
        .navbar .user-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: linear-gradient(135deg, #0d6efd, #0a58ca);
            color: #fff; display: flex; align-items: center; justify-content: center;
            font-weight: 600; font-size: 0.9rem;
        }
        .navbar .user-name { font-size: 0.9rem; font-weight: 500; }
        .navbar .user-role { font-size: 0.75rem; color: #6c757d; }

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
        .sidebar .sidebar-footer { position: absolute; bottom: 20px; left: 0; right: 0; padding: 0 20px; }

        .main-content {
            margin-left: var(--sidebar-width); padding: 20px;
            margin-top: 56px; min-height: calc(100vh - 56px);
        }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar .user-name { display: none; }
        }

        .sidebar-overlay {
            display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.4); z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        .card { border: none; box-shadow: 0 2px 8px rgba(0,0,0,0.06); border-radius: 12px; }
        .table > :not(caption) > * > * { vertical-align: middle; }
        .table thead th { font-size: 0.8rem; text-transform: uppercase; letter-spacing: .5px; color: #6c757d; }
        .role-badge { font-size: .75rem; }

        .fade-in { animation: fadeIn .4s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px);} to { opacity:1; transform: translateY(0);} }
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
            <div class="user-info">
                <div class="user-avatar"><?= htmlspecialchars(mb_substr($currentUser['full_name'], 0, 1)) ?></div>
                <div class="d-none d-md-block">
                    <div class="user-name"><?= htmlspecialchars($currentUser['full_name']) ?></div>
                    <div class="user-role"><?= htmlspecialchars($currentUser['role']) ?></div>
                </div>
                <a href="logout.php" class="btn btn-outline-danger btn-sm" title="Выйти">
                    <i class="bi bi-box-arrow-right"></i>
                    <span class="d-none d-sm-inline">Выйти</span>
                </a>
            </div>
        </div>
    </nav>

    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- Sidebar -->
    <div class="sidebar" id="sidebar">
        <nav class="nav flex-column">
            <a href="dashboard.html" class="nav-link"><i class="bi bi-house"></i> Главная</a>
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
            <hr class="mx-3">
            <a href="admin.php" class="nav-link active"><i class="bi bi-shield-lock"></i> Администрирование</a>
        </nav>
        <div class="sidebar-footer">
            <hr>
            <div class="text-center text-muted small">
                <i class="bi bi-shield-check"></i> v1.0.0
            </div>
        </div>
    </div>

    <!-- Main -->
    <div class="main-content fade-in">
        <div class="container-fluid">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h4 class="mb-1"><i class="bi bi-shield-lock"></i> Администрирование</h4>
                    <p class="text-muted small mb-0">Управление учётными записями пользователей</p>
                </div>
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createModal">
                    <i class="bi bi-person-plus"></i> Добавить пользователя
                </button>
            </div>

            <?php if ($message !== ''): ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Поиск -->
            <form class="row g-2 mb-3" method="get">
                <div class="col-12 col-md-6">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" class="form-control" name="q" placeholder="Поиск по логину или ФИО"
                               value="<?= htmlspecialchars($search) ?>">
                        <button class="btn btn-outline-secondary" type="submit">Найти</button>
                        <?php if ($search !== ''): ?>
                            <a href="admin.php" class="btn btn-outline-secondary"><i class="bi bi-x-lg"></i></a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>

            <!-- Таблица -->
            <div class="card">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>ID</th>
                                    <th>Логин</th>
                                    <th>ФИО</th>
                                    <th>Роль</th>
                                    <th>Статус</th>
                                    <th>Последний вход</th>
                                    <th class="text-end">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($users)): ?>
                                    <tr><td colspan="7" class="text-center text-muted py-4">Пользователи не найдены</td></tr>
                                <?php else: ?>
                                    <?php foreach ($users as $u): ?>
                                        <tr>
                                            <td><?= (int)$u['id'] ?></td>
                                            <td><code><?= htmlspecialchars($u['username']) ?></code></td>
                                            <td><?= htmlspecialchars($u['full_name']) ?></td>
                                            <td><?= roleBadge($u['role']) ?></td>
                                            <td>
                                                <?php if ((int)$u['is_active'] === 1): ?>
                                                    <span class="badge bg-success">Активен</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Отключён</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-muted small">
                                                <?= $u['last_login'] ? htmlspecialchars(date('d.m.Y H:i', strtotime($u['last_login']))) : '—' ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="admin.php?edit=<?= (int)$u['id'] ?>"
                                                   class="btn btn-sm btn-outline-primary" title="Редактировать">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                                <?php if ((int)$u['id'] !== (int)$currentUser['id']): ?>
                                                    <form method="post" class="d-inline"
                                                          onsubmit="return confirm('Удалить пользователя &laquo;<?= htmlspecialchars(addslashes($u['username'])) ?>&raquo;?');">
                                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                        <button class="btn btn-sm btn-outline-danger" title="Удалить">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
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
    </div>

    <!-- Модалка добавления -->
    <div class="modal fade" id="createModal" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" method="post">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="create">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-person-plus"></i> Новый пользователь</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Логин <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="username" required maxlength="50">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">ФИО <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="full_name" required maxlength="255">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Пароль <span class="text-danger">*</span></label>
                        <input type="password" class="form-control" name="password" required minlength="6">
                        <div class="form-text">Минимум 6 символов.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Роль</label>
                        <select class="form-select" name="role">
                            <option value="teacher" selected>Учитель</option>
                            <option value="tutor">Тьютор</option>
                            <option value="student">Ученик</option>
                            <option value="admin">Администратор</option>
                        </select>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_active" id="createActive" checked>
                        <label class="form-check-label" for="createActive">Активен</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Создать</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Модалка редактирования -->
    <?php if ($editUser): ?>
    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" method="post">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" value="<?= (int)$editUser['id'] ?>">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-pencil"></i> Редактировать пользователя #<?= (int)$editUser['id'] ?></h5>
                    <a href="admin.php" class="btn-close"></a>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Логин <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="username" required maxlength="50"
                               value="<?= htmlspecialchars($editUser['username']) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">ФИО <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="full_name" required maxlength="255"
                               value="<?= htmlspecialchars($editUser['full_name']) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Новый пароль</label>
                        <input type="password" class="form-control" name="password" minlength="6">
                        <div class="form-text">Оставьте пустым, чтобы не менять пароль.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Роль</label>
                        <select class="form-select" name="role">
                            <?php foreach (['teacher'=>'Учитель','tutor'=>'Тьютор','student'=>'Ученик','admin'=>'Администратор'] as $val=>$lbl): ?>
                                <option value="<?= $val ?>" <?= $editUser['role'] === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_active" id="editActive"
                               <?= (int)$editUser['is_active'] === 1 ? 'checked' : '' ?>>
                        <label class="form-check-label" for="editActive">Активен</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <a href="admin.php" class="btn btn-secondary">Отмена</a>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Сохранить</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Мобильное меню
        (function () {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const toggle  = document.getElementById('menuToggle');
            if (toggle) toggle.addEventListener('click', () => {
                sidebar.classList.toggle('show');
                overlay.classList.toggle('show');
            });
            if (overlay) overlay.addEventListener('click', () => {
                sidebar.classList.remove('show');
                overlay.classList.remove('show');
            });
        })();

        // Автооткрытие модалки редактирования
        <?php if ($editUser): ?>
        document.addEventListener('DOMContentLoaded', function () {
            new bootstrap.Modal(document.getElementById('editModal')).show();
        });
        <?php endif; ?>
    </script>
</body>
</html>