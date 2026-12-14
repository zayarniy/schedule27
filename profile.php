<?php
// profile.php - Личный кабинет пользователя

require_once 'auth.php';
requireAuth();               // доступна всем авторизованным
require_once 'db.php';

$db = Database::getInstance();

$userId = (int)$_SESSION['user_id'];
$message = '';
$error = '';

// ============ CSRF ============
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

// ============ Обработка POST ============
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $error = 'Неверный CSRF-токен. Обновите страницу.';
    } else {
        $action = $_POST['action'];

        // -------- Смена данных профиля --------
        if ($action === 'update_profile') {
            $fullName = trim($_POST['full_name'] ?? '');
            $username = trim($_POST['username'] ?? '');

            if ($fullName === '' || $username === '') {
                $error = 'Заполните все поля';
            } elseif (mb_strlen($username) > 50) {
                $error = 'Логин не должен превышать 50 символов';
            } else {
                // Проверка уникальности логина (кроме себя)
                $dup = $db->fetchOne(
                    "SELECT id FROM users WHERE username = :u AND id <> :id",
                    ['u' => $username, 'id' => $userId]
                );
                if ($dup) {
                    $error = 'Логин уже занят другим пользователем';
                } else {
                    try {
                        $db->update(
                            'users',
                            ['username' => $username, 'full_name' => $fullName],
                            'id = :id',
                            ['id' => $userId]
                        );
                        // Обновляем сессию
                        $_SESSION['username']  = $username;
                        $_SESSION['full_name'] = $fullName;
                        $message = 'Данные профиля обновлены';
                    } catch (PDOException $e) {
                        $error = 'Ошибка: ' . $e->getMessage();
                    }
                }
            }
        }

        // -------- Смена пароля --------
        elseif ($action === 'change_password') {
            $current = $_POST['current_password'] ?? '';
            $new     = $_POST['new_password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';

            if ($current === '' || $new === '' || $confirm === '') {
                $error = 'Заполните все поля пароля';
            } elseif (mb_strlen($new) < 6) {
                $error = 'Новый пароль должен быть не короче 6 символов';
            } elseif ($new !== $confirm) {
                $error = 'Новый пароль и подтверждение не совпадают';
            } elseif ($new === $current) {
                $error = 'Новый пароль должен отличаться от текущего';
            } else {
                $user = $db->fetchOne(
                    "SELECT password_hash FROM users WHERE id = :id",
                    ['id' => $userId]
                );
                if (!$user || !password_verify($current, $user['password_hash'])) {
                    $error = 'Текущий пароль указан неверно';
                } else {
                    $hash = password_hash($new, PASSWORD_BCRYPT);
                    try {
                        $db->update('users', ['password_hash' => $hash], 'id = :id', ['id' => $userId]);
                        $message = 'Пароль успешно изменён';
                    } catch (PDOException $e) {
                        $error = 'Ошибка: ' . $e->getMessage();
                    }
                }
            }
        }
    }
}

// ============ Данные пользователя ============
$user = $db->fetchOne(
    "SELECT id, username, full_name, role, is_active, last_login, created_at
     FROM users WHERE id = :id",
    ['id' => $userId]
);

if (!$user) {
    // Пользователь удалён — разлогинить
    session_unset();
    session_destroy();
    header('Location: index.html');
    exit;
}

function roleLabelP(string $role): string {
    return [
        'admin'   => 'Администратор',
        'teacher' => 'Учитель',
        'student' => 'Ученик',
        'tutor'   => 'Тьютор',
    ][$role] ?? $role;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Профиль — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root { --primary-color: #0d6efd; --sidebar-width: 250px; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f8f9fa; }

        .navbar-brand { font-weight: 700; font-size: 1.2rem; }
        .navbar-brand i { color: #0d6efd; }

        .sidebar {
            position: fixed; top: 56px; left: 0; bottom: 0;
            width: var(--sidebar-width); background: #fff;
            border-right: 1px solid #dee2e6; padding: 20px 0;
            overflow-y: auto; transition: transform 0.3s ease; z-index: 1000;
        }
        .sidebar .nav-link {
            color: #495057; padding: 10px 20px;
            display: flex; align-items: center; gap: 10px;
        }
        .sidebar .nav-link:hover { background: #e9ecef; color: var(--primary-color); }
        .sidebar .nav-link.active { background: var(--primary-color); color: #fff; }
        .sidebar .nav-link i { font-size: 1.2rem; width: 24px; text-align: center; }

        .main-content {
            margin-left: var(--sidebar-width); padding: 20px;
            margin-top: 56px; min-height: calc(100vh - 56px);
        }

        .profile-header {
            background: linear-gradient(135deg, #0d6efd, #0a58ca);
            color: #fff; border-radius: 12px;
            padding: 24px; margin-bottom: 20px;
            display: flex; align-items: center; gap: 20px;
        }
        .profile-avatar {
            width: 80px; height: 80px; border-radius: 50%;
            background: rgba(255,255,255,0.25);
            display: flex; align-items: center; justify-content: center;
            font-size: 2rem; font-weight: 700;
            flex-shrink: 0;
        }
        .profile-header h4 { margin: 0 0 4px 0; }
        .profile-header .meta { opacity: .85; font-size: .9rem; }

        .card { border: none; box-shadow: 0 2px 8px rgba(0,0,0,.06); border-radius: 12px; }
        .card-header { background: #fff; border-bottom: 1px solid #e9ecef; font-weight: 600; }
        .form-label { font-weight: 500; }
        .info-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px dashed #e9ecef; }
        .info-row:last-child { border-bottom: none; }
        .info-row .label { color: #6c757d; }
        .info-row .value { font-weight: 500; }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .profile-header { flex-direction: column; text-align: center; }
        }

        .sidebar-overlay {
            display: none; position: fixed; inset: 0;
            background: rgba(0,0,0,.4); z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        .fade-in { animation: fadeIn .3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body>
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
                <span class="text-muted small d-none d-sm-inline">Профиль</span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm" title="Выйти">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>
    </nav>

    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <?php $activePage = 'profile.php'; include 'sidebar.php'; ?>

    <!-- Main -->
    <div class="main-content fade-in">
        <div class="container-fluid">

            <!-- Профиль-хедер -->
            <div class="profile-header">
                <div class="profile-avatar" id="profileAvatar">
                    <?= htmlspecialchars(mb_substr($user['full_name'], 0, 1)) ?>
                </div>
                <div>
                    <h4><?= htmlspecialchars($user['full_name']) ?></h4>
                    <div class="meta">
                        <i class="bi bi-person-badge"></i> <?= htmlspecialchars(roleLabelP($user['role'])) ?>
                        &nbsp;·&nbsp;
                        <i class="bi bi-at"></i> <?= htmlspecialchars($user['username']) ?>
                    </div>
                </div>
            </div>

            <!-- Сообщения -->
            <?php if ($message !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle"></i> <?= htmlspecialchars($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle"></i> <?= htmlspecialchars($error) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="row g-3">

                <!-- Левая колонка: данные профиля -->
                <div class="col-12 col-lg-7">
                    <div class="card">
                        <div class="card-header">
                            <i class="bi bi-person-gear text-primary"></i> Данные профиля
                        </div>
                        <div class="card-body">
                            <form method="POST" autocomplete="off">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="action" value="update_profile">

                                <div class="mb-3">
                                    <label class="form-label">ФИО <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="full_name"
                                           value="<?= htmlspecialchars($user['full_name']) ?>"
                                           required maxlength="255">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Логин <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="username"
                                           value="<?= htmlspecialchars($user['username']) ?>"
                                           required maxlength="50">
                                    <div class="form-text">Должен быть уникальным.</div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Роль</label>
                                    <input type="text" class="form-control" value="<?= htmlspecialchars(roleLabelP($user['role'])) ?>" disabled>
                                    <div class="form-text">Роль меняет только администратор.</div>
                                </div>

                                <button type="submit" class="btn btn-primary">
                                    <i class="bi bi-check-lg"></i> Сохранить изменения
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Правая колонка: инфо + смена пароля -->
                <div class="col-12 col-lg-5">

                    <!-- Информация -->
                    <div class="card mb-3">
                        <div class="card-header">
                            <i class="bi bi-info-circle text-info"></i> Информация
                        </div>
                        <div class="card-body">
                            <div class="info-row">
                                <span class="label">ID</span>
                                <span class="value">#<?= (int)$user['id'] ?></span>
                            </div>
                            <div class="info-row">
                                <span class="label">Статус</span>
                                <span class="value">
                                    <?php if ((int)$user['is_active'] === 1): ?>
                                        <span class="badge bg-success">Активен</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Отключён</span>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="info-row">
                                <span class="label">Последний вход</span>
                                <span class="value">
                                    <?= $user['last_login']
                                        ? htmlspecialchars(date('d.m.Y H:i', strtotime($user['last_login'])))
                                        : '—' ?>
                                </span>
                            </div>
                            <div class="info-row">
                                <span class="label">Создан</span>
                                <span class="value">
                                    <?= htmlspecialchars(date('d.m.Y', strtotime($user['created_at']))) ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Смена пароля -->
                    <div class="card">
                        <div class="card-header">
                            <i class="bi bi-key text-warning"></i> Смена пароля
                        </div>
                        <div class="card-body">
                            <form method="POST" autocomplete="off">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="action" value="change_password">

                                <div class="mb-3">
                                    <label class="form-label">Текущий пароль <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" name="current_password"
                                           required autocomplete="current-password">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Новый пароль <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" name="new_password"
                                           required minlength="6" autocomplete="new-password">
                                    <div class="form-text">Минимум 6 символов.</div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Подтверждение <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" name="confirm_password"
                                           required minlength="6" autocomplete="new-password">
                                </div>

                                <button type="submit" class="btn btn-warning">
                                    <i class="bi bi-key"></i> Изменить пароль
                                </button>
                            </form>
                        </div>
                    </div>

                </div>
            </div>

        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="nav.js"></script>
    <script>
        // Автоскрытие алертов через 5 секунд
        setTimeout(function () {
            document.querySelectorAll('.alert-dismissible').forEach(function (a) {
                var b = a.querySelector('.btn-close');
                if (b) b.click();
            });
        }, 5000);
    </script>
</body>
</html>