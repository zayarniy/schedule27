<?php
// logs_view.php - Просмотр файловых логов (только admin и tutor)

require_once 'auth.php';
requireAccess();
require_once 'db.php';

$LOGS_DIR = __DIR__ . '/logs';
$message = '';
$error = '';

// ============================================
// Безопасное получение списка лог-файлов
// ============================================
function listLogFiles(string $dir): array
{
    if (!is_dir($dir)) return [];
    $files = [];
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $f;
        if (!is_file($path)) continue;
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        if (!in_array($ext, ['log', 'txt'], true)) continue;
        $files[] = [
            'name'     => $f,
            'size'     => filesize($path),
            'modified' => filemtime($path),
        ];
    }
    usort($files, fn($a, $b) => $b['modified'] <=> $a['modified']);
    return $files;
}

/**
 * Защита от path traversal: имя файла не должно содержать слэшей и ..
 */
function safeLogPath(string $dir, string $name): ?string
{
    if ($name === '' || strpbrk($name, "/\\") !== false || str_contains($name, '..')) {
        return null;
    }
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (!is_file($path)) return null;
    return $path;
}

$files = listLogFiles($LOGS_DIR);
$current = $_GET['file'] ?? ($files[0]['name'] ?? '');
$currentPath = safeLogPath($LOGS_DIR, $current);
$lines = [];

// ============================================
// Фильтры по содержимому
// ============================================
$filterIp     = trim($_GET['ip'] ?? '');
$filterUser   = trim($_GET['user'] ?? '');
$filterEvent  = $_GET['event'] ?? '';
$filterDate   = trim($_GET['date'] ?? '');     // YYYY-MM-DD
$filterText   = trim($_GET['q'] ?? '');
$onlyProblems = isset($_GET['problems']);

$maxLinesRead = 200000;  // защита от гигантских файлов
$maxLinesShow = 5000;

if ($currentPath !== null) {
    $fh = fopen($currentPath, 'r');
    if ($fh !== false) {
        $read = 0;
        while (($line = fgets($fh)) !== false && $read < $maxLinesRead) {
            $read++;
            $line = rtrim($line, "\r\n");

            // --- фильтры ---
            if ($filterDate !== '' && strpos($line, $filterDate) === false) continue;
            if ($filterIp !== '' && stripos($line, $filterIp) === false) continue;
            if ($filterUser !== '' && stripos($line, $filterUser) === false) continue;
            if ($filterText !== '' && stripos($line, $filterText) === false) continue;

            if ($filterEvent !== '') {
                $ok = match ($filterEvent) {
                    'success' => stripos($line, 'Пароль верный') !== false,
                    'failed'  => stripos($line, 'НЕВЕРНЫЙ') !== false,
                    'notfound'=> stripos($line, 'не найден') !== false,
                    'logout'  => stripos($line, 'logout') !== false,
                    default   => true,
                };
                if (!$ok) continue;
            }
            if ($onlyProblems &&
                stripos($line, 'НЕВЕРНЫЙ') === false &&
                stripos($line, 'не найден') === false &&
                stripos($line, 'error') === false
            ) {
                continue;
            }

            $lines[] = $line;
            if (count($lines) >= $maxLinesShow) break;
        }
        fclose($fh);
    } else {
        $error = 'Не удалось открыть файл';
    }
} elseif ($current !== '') {
    $error = 'Файл не найден или недопустимое имя';
}

// ============================================
// Экспорт отфильтрованного в CSV
// ============================================
if (isset($_GET['export']) && $_GET['export'] === 'csv' && $lines) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="log_export_' . date('Y-m-d_H-i') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Лог']);
    foreach ($lines as $l) fputcsv($out, [$l]);
    fclose($out);
    exit;
}

function humanSize(int $bytes): string
{
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1024 * 1024) return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1024 / 1024, 2) . ' MB';
}

/**
 * Класс строки для подсветки
 */
function lineClass(string $line): string
{
    if (stripos($line, 'Пароль НЕВЕРНЫЙ') !== false) return 'log-line log-danger';
    if (stripos($line, 'не найден') !== false)       return 'log-line log-warning';
    if (stripos($line, 'Пароль верный') !== false)   return 'log-line log-success';
    if (stripos($line, 'error') !== false)           return 'log-line log-danger';
    return 'log-line';
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Логи — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root { --primary-color: #0d6efd; --sidebar-width: 250px; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f8f9fa; }
        .navbar-brand { font-weight: 700; }
        .navbar-brand i { color: #0d6efd; }
        .sidebar {
            position: fixed; top: 56px; left: 0; bottom: 0;
            width: var(--sidebar-width); background: #fff;
            border-right: 1px solid #dee2e6; padding: 20px 0;
            overflow-y: auto; transition: transform .3s; z-index: 1000;
        }
        .sidebar .nav-link { color: #495057; padding: 10px 20px; display: flex; align-items: center; gap: 10px; }
        .sidebar .nav-link:hover { background: #e9ecef; color: var(--primary-color); }
        .sidebar .nav-link.active { background: var(--primary-color); color: #fff; }
        .sidebar .nav-link i { width: 24px; text-align: center; }
        .main-content { margin-left: var(--sidebar-width); padding: 20px; margin-top: 56px; min-height: calc(100vh - 56px); }

        .file-list { max-height: 70vh; overflow-y: auto; }
        .file-list .list-group-item { font-size: .875rem; cursor: pointer; }
        .file-list .list-group-item.active { background: var(--primary-color); border-color: var(--primary-color); }
        .file-list .file-meta { font-size: .75rem; color: #6c757d; }
        .file-list .list-group-item.active .file-meta { color: rgba(255,255,255,.8); }

        .log-viewer {
            background: #1e1e1e;
            color: #d4d4d4;
            border-radius: 8px;
            padding: 12px 0;
            font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
            font-size: .8rem;
            max-height: 70vh;
            overflow: auto;
            white-space: pre;
        }
        .log-line { padding: 1px 12px; border-left: 3px solid transparent; }
        .log-line:hover { background: rgba(255,255,255,.04); }
        .log-success { border-left-color: #198754; }
        .log-danger  { border-left-color: #dc3545; background: rgba(220,53,69,.07); }
        .log-warning { border-left-color: #ffc107; background: rgba(255,193,7,.07); }

        .filters-card { background: #fff; border-radius: 10px; padding: 16px; box-shadow: 0 1px 4px rgba(0,0,0,.05); }
        .card { border: none; box-shadow: 0 2px 8px rgba(0,0,0,.06); border-radius: 12px; }
        .fade-in { animation: fadeIn .3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px);} to { opacity: 1; transform: translateY(0);} }
        .sidebar-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.4); z-index: 999; }
        .sidebar-overlay.show { display: block; }
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
        }
    </style>
</head>
<body>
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
                <span class="text-muted small d-none d-sm-inline">Логи</span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm" title="Выйти">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>
    </nav>

    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    <?php $activePage = 'logs_view.php'; include 'sidebar.php'; ?>

    <div class="main-content fade-in">
        <div class="container-fluid">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h4 class="mb-1"><i class="bi bi-folder-symlink text-primary"></i> Логи (файлы)</h4>
                    <small class="text-muted">
                        Папка <code>logs/</code> · файлов: <?= count($files) ?>
                    </small>
                </div>
                <?php if ($lines): ?>
                <a href="?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>"
                   class="btn btn-outline-info btn-sm">
                    <i class="bi bi-download"></i> Экспорт результата
                </a>
                <?php endif; ?>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="row g-3">

                <!-- Левая колонка: список файлов -->
                <div class="col-12 col-lg-3">
                    <div class="card">
                        <div class="card-header bg-white fw-semibold">
                            <i class="bi bi-files text-primary"></i> Файлы
                        </div>
                        <?php if (empty($files)): ?>
                            <div class="card-body text-muted small text-center py-4">
                                <i class="bi bi-inbox" style="font-size:2rem;"></i>
                                <p class="mt-2 mb-0">Файлов нет</p>
                            </div>
                        <?php else: ?>
                            <div class="list-group list-group-flush file-list">
                                <?php foreach ($files as $f): ?>
                                    <?php
                                    $isActive = $f['name'] === $current;
                                    $qs = $_GET;
                                    $qs['file'] = $f['name'];
                                    ?>
                                    <a href="?<?= http_build_query($qs) ?>"
                                       class="list-group-item list-group-item-action <?= $isActive ? 'active' : '' ?>">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <span class="text-truncate" title="<?= htmlspecialchars($f['name']) ?>">
                                                <i class="bi bi-file-earmark-text"></i>
                                                <?= htmlspecialchars($f['name']) ?>
                                            </span>
                                        </div>
                                        <div class="file-meta">
                                            <?= htmlspecialchars(date('d.m.Y H:i', $f['modified'])) ?>
                                            · <?= humanSize($f['size']) ?>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Правая колонка: фильтры + содержимое -->
                <div class="col-12 col-lg-9">

                    <!-- Фильтры -->
                    <form method="GET" class="filters-card mb-3">
                        <input type="hidden" name="file" value="<?= htmlspecialchars($current) ?>">
                        <div class="row g-2">
                            <div class="col-12 col-md-3">
                                <label class="form-label small text-muted mb-1">IP</label>
                                <input type="text" class="form-control form-control-sm" name="ip"
                                       value="<?= htmlspecialchars($filterIp) ?>" placeholder="91.212.">
                            </div>
                            <div class="col-12 col-md-3">
                                <label class="form-label small text-muted mb-1">Логин</label>
                                <input type="text" class="form-control form-control-sm" name="user"
                                       value="<?= htmlspecialchars($filterUser) ?>" placeholder="admin">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label small text-muted mb-1">Дата</label>
                                <input type="date" class="form-control form-control-sm" name="date"
                                       value="<?= htmlspecialchars($filterDate) ?>">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label small text-muted mb-1">Событие</label>
                                <select class="form-select form-select-sm" name="event">
                                    <option value="">— Все —</option>
                                    <option value="success"  <?= $filterEvent === 'success'  ? 'selected' : '' ?>>Успех</option>
                                    <option value="failed"   <?= $filterEvent === 'failed'   ? 'selected' : '' ?>>Неудачный пароль</option>
                                    <option value="notfound" <?= $filterEvent === 'notfound' ? 'selected' : '' ?>>Логин не найден</option>
                                    <option value="logout"   <?= $filterEvent === 'logout'   ? 'selected' : '' ?>>Выход</option>
                                </select>
                            </div>
                            <div class="col-12 col-md-2">
                                <label class="form-label small text-muted mb-1">Текст</label>
                                <input type="text" class="form-control form-control-sm" name="q"
                                       value="<?= htmlspecialchars($filterText) ?>" placeholder="Строка...">
                            </div>
                        </div>
                        <div class="mt-2 d-flex flex-wrap align-items-center gap-2">
                            <button class="btn btn-primary btn-sm"><i class="bi bi-funnel"></i> Применить</button>
                            <a href="?file=<?= urlencode($current) ?>" class="btn btn-outline-secondary btn-sm">Сбросить</a>
                            <div class="form-check ms-2 mb-0">
                                <input class="form-check-input" type="checkbox" name="problems" id="problems"
                                       <?= $onlyProblems ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="problems">
                                    Только ошибки
                                </label>
                            </div>
                            <span class="ms-auto text-muted small">
                                Показано: <?= count($lines) ?>
                                <?php if (count($lines) >= $maxLinesShow): ?>
                                    (лимит <?= $maxLinesShow ?>)
                                <?php endif; ?>
                            </span>
                        </div>
                    </form>

                    <!-- Содержимое -->
                    <?php if ($currentPath === null && $current !== ''): ?>
                        <div class="alert alert-warning">Выберите файл слева</div>
                    <?php elseif (empty($lines)): ?>
                        <div class="card">
                            <div class="card-body text-center text-muted py-5">
                                <i class="bi bi-search" style="font-size:3rem;color:#dee2e6;"></i>
                                <p class="mt-2 mb-0">По фильтрам ничего не найдено</p>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="card">
                            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                                <span class="fw-semibold">
                                    <i class="bi bi-file-earmark-text text-primary"></i>
                                    <?= htmlspecialchars($current) ?>
                                </span>
                                <small class="text-muted"><?= count($lines) ?> строк</small>
                            </div>
                            <div class="card-body p-0">
                                <div class="log-viewer">
                                    <?php foreach ($lines as $line): ?>
                                        <div class="<?= lineClass($line) ?>"><?= htmlspecialchars($line) ?></div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                </div>
            </div>

        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="nav.js"></script>
</body>
</html>