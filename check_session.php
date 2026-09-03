<?php
// check_session.php - Проверка сессии для AJAX-запросов

require_once 'config.php';

if (isset($_SESSION['user_id'])) {
    // Проверяем время жизни сессии
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_LIFETIME) {
        // Сессия истекла
        session_unset();
        session_destroy();
        echo json_encode(['authenticated' => false, 'expired' => true]);
        exit;
    }
    
    // Обновляем время активности
    $_SESSION['last_activity'] = time();
    
    echo json_encode([
        'authenticated' => true,
        'user_id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'full_name' => $_SESSION['full_name'],
        'role' => $_SESSION['role']
    ]);
} else {
    echo json_encode(['authenticated' => false]);
}
?>