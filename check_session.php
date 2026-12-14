<?php
// check_session.php - Проверка сессии и прав для AJAX

require_once 'auth.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    echo json_encode(['authenticated' => false]);
    exit;
}

// Проверка времени жизни
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_LIFETIME) {
    session_unset();
    session_destroy();
    echo json_encode(['authenticated' => false, 'expired' => true]);
    exit;
}

$_SESSION['last_activity'] = time();

echo json_encode([
    'authenticated' => true,
    'user_id'       => $_SESSION['user_id'],
    'username'      => $_SESSION['username'] ?? '',
    'full_name'     => $_SESSION['full_name'] ?? '',
    'role'          => $_SESSION['role'] ?? '',
    // Список страниц, доступных роли — для скрытия меню на клиенте
    'allowed_pages' => pagesForRole($_SESSION['role'] ?? null),
]);