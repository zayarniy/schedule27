<?php
// login.php - Обработка входа в систему

require_once 'config.php';
require_once 'db.php';

// Если уже авторизован, перенаправляем на дашборд
if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.html');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($username) || empty($password)) {
        $error = 'Введите логин и пароль';
    } else {
        try {
            $db = Database::getInstance();
            $user = $db->fetchOne(
                "SELECT id, username, password_hash, full_name, role FROM users 
                 WHERE username = :username AND is_active = 1",
                ['username' => $username]
            );
            
            if ($user && password_verify($password, $user['password_hash'])) {
                // Успешный вход
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['last_activity'] = time();
                
                // Обновляем время последнего входа
                $db->update(
                    'users',
                    ['last_login' => date('Y-m-d H:i:s')],
                    'id = :id',
                    ['id' => $user['id']]
                );
                
                // Перенаправляем на дашборд
                header('Location: dashboard.html');
                exit;
            } else {
                $error = 'Неверный логин или пароль';
            }
        } catch (PDOException $e) {
            $error = 'Ошибка базы данных. Попробуйте позже.';
        }
    }
}

// Если есть ошибка, возвращаемся на страницу входа с сообщением
if (!empty($error)) {
    header('Location: index.html?error=' . urlencode($error));
    exit;
}
?>