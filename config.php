<?php
// config.php - Конфигурация базы данных

define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
#define('DB_NAME', 'host1340522_schedule27');
define('DB_NAME', 'schedule27');
#define('DB_USER', 'host1340522_user26');
define('DB_USER', 'root');
#define('DB_PASS', 'a32d3bd4'); // Пустой пароль для root
define('DB_PASS', ''); // Пустой пароль для root

// Настройки сессии
define('SESSION_LIFETIME', 3600); // 60 минут в секундах

// Настройки для отладки
ini_set('display_errors', 1);
error_reporting(E_ALL);

// Установка кодировки
header('Content-Type: text/html; charset=utf-8');

// Запуск сессии
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Проверка времени жизни сессии
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > SESSION_LIFETIME)) {
    // Сессия истекла
    session_unset();
    session_destroy();
    session_start();
}

// Обновление времени активности
$_SESSION['last_activity'] = time();
?>