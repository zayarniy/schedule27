<?php
// login.php - Обработка входа в систему

// Буферизация вывода — защита от "headers already sent"
ob_start();

// Логирование PHP-ошибок
ini_set('display_errors', 0);
ini_set('log_errors', 1);
$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
ini_set('error_log', $logDir . '/php_errors.log');

require_once 'config.php';
require_once 'db.php';

// ============================================
// Логгер входа
// ============================================
function authLog(string $message, array $context = []): void
{
    $logDir = __DIR__ . '/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    $logFile = $logDir . '/auth.log';

    $time = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    $ua = mb_substr($ua, 0, 120);

    $ctx = '';
    if (!empty($context)) {
        // Пароли и хеши никогда не пишем
        $safe = [];
        foreach ($context as $k => $v) {
            if (in_array($k, ['password', 'password_hash', 'pass'], true)) {
                $safe[$k] = '***';
            } else {
                $safe[$k] = is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
            }
        }
        $ctx = ' ' . json_encode($safe, JSON_UNESCAPED_UNICODE);
    }

    @file_put_contents(
        $logFile,
        "[$time] [$ip] $message$ctx | UA: $ua" . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

authLog('=== login.php START ===');

// Если уже авторизован, перенаправляем на дашборд
if (isset($_SESSION['user_id'])) {
    authLog('Уже авторизован, редирект на dashboard', ['user_id' => $_SESSION['user_id']]);
    ob_end_clean();
    header('Location: dashboard.html');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // === ДО отправки логина и пароля ===
    authLog('POST получен, начинаем обработку', [
        'username' => $_POST['username'] ?? '',
        'content_length' => $_SERVER['CONTENT_LENGTH'] ?? 0,
    ]);

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($username) || empty($password)) {
        authLog('Пустой логин или пароль');
        $error = 'Введите логин и пароль';
    } else {
        try {
            authLog('Подключение к БД...');
            $db = Database::getInstance();
            authLog('БД подключена, ищем пользователя');

            $user = $db->fetchOne(
                "SELECT id, username, password_hash, full_name, role, is_active
                 FROM users
                 WHERE username = :username",
                ['username' => $username]
            );

            // === ПОСЛЕ получения ответа из БД ===
            if (!$user) {
                authLog('Пользователь не найден', ['username' => $username]);
                $error = 'Неверный логин или пароль';
            } elseif ((int) $user['is_active'] !== 1) {
                authLog('Пользователь заблокирован', ['username' => $username, 'user_id' => $user['id']]);
                $error = 'Учётная запись отключена';
            } else {
                authLog('Пользователь найден, проверяем пароль', [
                    'username' => $username,
                    'user_id' => $user['id'],
                    'hash_present' => !empty($user['password_hash']),
                ]);

                if (empty($user['password_hash'])) {
                    authLog('!!! password_hash пуст в БД', ['user_id' => $user['id']]);
                    $error = 'Неверный логин или пароль';
                } elseif (password_verify($password, $user['password_hash'])) {
                    // Успех
                    authLog('Пароль верный, авторизация', [
                        'user_id' => $user['id'],
                        'role' => $user['role'],
                    ]);

                    // Защита от fixation
                    session_regenerate_id(true);

                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['last_activity'] = time();

                    // Обновляем last_login
                    try {
                        $db->update(
                            'users',
                            ['last_login' => date('Y-m-d H:i:s')],
                            'id = :id',
                            ['id' => $user['id']]
                        );
                        authLog('last_login обновлён');
                    } catch (PDOException $e) {
                        // Не критично — логируем, но не ломаем вход
                        authLog('Ошибка обновления last_login: ' . $e->getMessage());
                    }

                    authLog('Редирект на dashboard');

                    // Очищаем ВСЕ уровни буфера
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }

                    if (headers_sent($file, $line)) {
                        authLog("!!! headers_sent в $file:$line — редирект через JS");
                        // Не можем header — редирект через HTML
                        echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
                        echo '<meta http-equiv="refresh" content="0;url=dashboard.html">';
                        echo '<title>Вход выполнен</title></head><body>';
                        echo '<p>Вход выполнен. <a href="dashboard.html">Перейти</a>...</p>';
                        echo '<script>window.location.href="dashboard.html";</script>';
                        echo '</body></html>';
                        exit;
                    }

                    header('Location: dashboard.html');
                    exit;
                } else {
                    authLog('Пароль НЕВЕРНЫЙ', ['username' => $username]);
                    $error = 'Неверный логин или пароль';
                }
            }
        } catch (PDOException $e) {
            authLog('PDOException: ' . $e->getMessage(), [
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $error = 'Ошибка базы данных. Попробуйте позже.';
        } catch (Throwable $e) {
            authLog('Throwable: ' . $e->getMessage(), [
                'type' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $error = 'Внутренняя ошибка. Попробуйте позже.';
        }
    }

    if (!empty($error)) {
        authLog('Завершение с ошибкой, редирект на index.html', ['error' => $error]);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $redirectUrl = 'index.html?error=' . urlencode($error);

        if (!headers_sent()) {
            header('Location: ' . $redirectUrl);
            exit;
        }

        echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($redirectUrl) . '">';
        echo '<title>Перенаправление...</title></head><body>';
        echo '<script>window.location.href=' . json_encode($redirectUrl) . ';</script>';
        echo '</body></html>';
        exit;
    }
} else {
    authLog('GET-запрос к login.php (не POST), показываем редирект');
    ob_end_clean();
    header('Location: index.html');
    exit;
}

// Если дошли сюда — значит ни один из редиректов выше не сработал.
// Это не должно происходить, но на всякий случай — уходим на форму.
authLog('!!! Дошли до конца без редиректа — fallback на index.html');

// Очищаем буфер и принудительно редиректим
while (ob_get_level() > 0) {
    ob_end_clean();
}

// Если что-то уже вывелось (warning) — не сможем сделать header,
// тогда хотя бы покажем HTML с JS-редиректом.
if (!headers_sent()) {
    header('Location: index.html');
    exit;
}

// Fallback через HTML+JS, если header уже не отправить
echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
echo '<meta http-equiv="refresh" content="0;url=index.html">';
echo '<title>Перенаправление...</title></head><body>';
echo '<p>Перенаправление на <a href="index.html">страницу входа</a>...</p>';
echo '<script>window.location.href="index.html";</script>';
echo '</body></html>';
exit;