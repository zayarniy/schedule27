<?php
// logout.php - Выход из системы

require_once 'config.php';

// Очищаем все данные сессии
$_SESSION = [];

// Уничтожаем сессию
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

session_destroy();

// Перенаправляем на страницу входа
header('Location: index.html');
exit;
?>