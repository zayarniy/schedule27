<?php
// auth.php - Централизованная проверка авторизации и прав доступа по ролям

require_once __DIR__ . '/config.php';

/**
 * Карта доступа: имя файла => массив ролей, которым разрешён доступ.
 * Проверка идёт по basename($_SERVER['SCRIPT_NAME']).
 */
$PAGE_ACCESS = [
    // Общие
    'dashboard.php'          => ['admin', 'tutor', 'teacher', 'student'],
    'dashboard.html'         => ['admin', 'tutor', 'teacher', 'student'],
    'index.html'             => ['admin', 'tutor', 'teacher', 'student'],
    'logout.php'             => ['admin', 'tutor', 'teacher', 'student'],
    'check_session.php'      => ['admin', 'tutor', 'teacher', 'student'],

    // Только администратор
    'admin.php'              => ['admin'],
    'teachers.php'           => ['admin'],
    'classes.php'            => ['admin'],
    'schedule.php'           => ['admin'],
    'groups.php'             => ['admin'],

    // Админ + тьютор + учитель
    'students.php'           => ['admin', 'tutor', 'teacher'],
    'subgroups.php'          => ['admin', 'tutor', 'teacher'],
    'rooms.php'              => ['admin', 'tutor', 'teacher'],
    'subjects.php'           => ['admin', 'tutor', 'teacher'],
    'lesson_templates.php'   => ['admin', 'tutor', 'teacher'],

    // Все роли
    'public_schedule.php'    => ['admin', 'tutor', 'teacher', 'student'],
    'teachers_schedule.php'  => ['admin', 'tutor', 'teacher', 'student'],

    // Отчёты — без учеников
    'reports.php'            => ['admin', 'tutor', 'teacher'],

    // Резервные копии — админ + тьютор
    'backup.php'             => ['admin'],
    'profile.php' => ['admin', 'tutor', 'teacher', 'student'],
    'logs_view.php' => ['admin', 'tutor']
];

/**
 * Возвращает имя текущего скрипта (например: students.php).
 */
function currentScriptName(): string
{
    return basename($_SERVER['SCRIPT_NAME'] ?? '');
}

/**
 * Возвращает роль текущего пользователя или null.
 */
function currentRole(): ?string
{
    return $_SESSION['role'] ?? null;
}

/**
 * Проверяет, авторизован ли пользователь.
 */
function isAuthenticated(): bool
{
    return !empty($_SESSION['user_id']);
}

/**
 * Проверяет, имеет ли текущий пользователь доступ к указанной странице.
 */
function canAccess(string $page, ?string $role = null): bool
{
    global $PAGE_ACCESS;
    $role = $role ?? currentRole();
    if ($role === null) {
        return false;
    }
    if (!isset($PAGE_ACCESS[$page])) {
        return false; // неизвестная страница — по умолчанию запрещено
    }
    return in_array($role, $PAGE_ACCESS[$page], true);
}

/**
 * Возвращает массив страниц, доступных указанной роли.
 * Полезно для построения меню на фронтенде.
 */
function pagesForRole(?string $role): array
{
    global $PAGE_ACCESS;
    if ($role === null) {
        return [];
    }
    $result = [];
    foreach ($PAGE_ACCESS as $page => $roles) {
        if (in_array($role, $roles, true)) {
            $result[] = $page;
        }
    }
    return $result;
}

/**
 * Требует авторизации. Если не авторизован — редирект на вход.
 */
function requireAuth(): void
{
    if (!isAuthenticated()) {
        header('Location: index.html');
        exit;
    }
    // Проверка времени жизни сессии
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_LIFETIME) {
        session_unset();
        session_destroy();
        header('Location: index.html');
        exit;
    }
    $_SESSION['last_activity'] = time();
}

/**
 * Требует доступа к указанной странице для текущей роли.
 * При отсутствии доступа отдаёт 403.
 */
function requireAccess(?string $page = null): void
{
    requireAuth();
    $page = $page ?? currentScriptName();
    if (!canAccess($page)) {
        http_response_code(403);
        // Красивая страница 403
        echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8">'
           . '<title>403 — Доступ запрещён</title>'
           . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">'
           . '</head><body class="bg-light d-flex align-items-center" style="min-height:100vh;">'
           . '<div class="container text-center">'
           . '<h1 class="display-4 text-danger">403</h1>'
           . '<p class="lead">У вас нет прав для доступа к этой странице.</p>'
           . '<p class="text-muted">Роль: <strong>' . htmlspecialchars(currentRole() ?? 'гость') . '</strong></p>'
           . '<a href="dashboard.html" class="btn btn-primary">На главную</a>'
           . '</div></body></html>';
        exit;
    }
}

/**
 * Проверяет доступ к AJAX-странице. Если нет — отдаёт JSON 403.
 */
function requireAccessJson(?string $page = null): void
{
    if (!isAuthenticated()) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'unauthenticated']);
        exit;
    }
    $page = $page ?? currentScriptName();
    if (!canAccess($page)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'forbidden', 'role' => currentRole()]);
        exit;
    }
}