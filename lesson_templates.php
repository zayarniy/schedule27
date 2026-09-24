<?php
// lesson_templates.php - Управление шаблонами уроков

require_once 'config.php';
require_once 'db.php';

// Проверка авторизации
if (!isset($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = Database::getInstance();
$message = '';
$error = '';

// ============================================
// Обработка действий
// ============================================

// Создание нового шаблона
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'create_template') {
        $name = trim($_POST['template_name'] ?? '');
        $description = trim($_POST['template_description'] ?? '');
        
        if (empty($name)) {
            $error = 'Введите название шаблона';
        } else {
            try {
                $exists = $db->fetchOne("SELECT id FROM lesson_templates WHERE name = :name", ['name' => $name]);
                if ($exists) {
                    $error = 'Шаблон с таким названием уже существует';
                } else {
                    $db->insert('lesson_templates', [
                        'name' => $name,
                        'day_of_week' => 1,
                        'lesson_number' => '1',
                        'lesson_order' => 1,
                        'start_time' => '09:00:00',
                        'end_time' => '09:45:00',
                        'description' => $description ?: null
                    ]);
                    $message = 'Шаблон "' . $name . '" успешно создан';
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Копирование шаблона
    elseif ($_POST['action'] === 'copy_template') {
        $source_name = trim($_POST['source_name'] ?? '');
        $new_name = trim($_POST['new_name'] ?? '');
        
        if (empty($source_name) || empty($new_name)) {
            $error = 'Введите название исходного и нового шаблона';
        } else {
            try {
                $source_lessons = $db->fetchAll(
                    "SELECT * FROM lesson_templates WHERE name = :name",
                    ['name' => $source_name]
                );
                
                if (empty($source_lessons)) {
                    $error = 'Исходный шаблон не найден';
                } else {
                    $exists = $db->fetchOne("SELECT id FROM lesson_templates WHERE name = :name", ['name' => $new_name]);
                    if ($exists) {
                        $error = 'Шаблон с названием "' . $new_name . '" уже существует';
                    } else {
                        foreach ($source_lessons as $lesson) {
                            $db->insert('lesson_templates', [
                                'name' => $new_name,
                                'day_of_week' => $lesson['day_of_week'],
                                'lesson_number' => $lesson['lesson_number'],
                                'lesson_order' => $lesson['lesson_order'],
                                'start_time' => $lesson['start_time'],
                                'end_time' => $lesson['end_time'],
                                'description' => $lesson['description']
                            ]);
                        }
                        $message = 'Шаблон "' . $source_name . '" скопирован в "' . $new_name . '"';
                    }
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Переименование шаблона
    elseif ($_POST['action'] === 'rename_template') {
        $old_name = trim($_POST['old_name'] ?? '');
        $new_name = trim($_POST['new_name'] ?? '');
        
        if (empty($old_name) || empty($new_name)) {
            $error = 'Введите название шаблона';
        } elseif ($old_name === $new_name) {
            $error = 'Новое название совпадает со старым';
        } else {
            try {
                $exists = $db->fetchOne("SELECT id FROM lesson_templates WHERE name = :name LIMIT 1", ['name' => $old_name]);
                if (!$exists) {
                    $error = 'Исходный шаблон не найден';
                } else {
                    $duplicate = $db->fetchOne("SELECT id FROM lesson_templates WHERE name = :name LIMIT 1", ['name' => $new_name]);
                    if ($duplicate) {
                        $error = 'Шаблон с названием "' . $new_name . '" уже существует';
                    } else {
                        $db->update('lesson_templates', ['name' => $new_name], 'name = :old_name', ['old_name' => $old_name]);
                        $message = 'Шаблон "' . $old_name . '" переименован в "' . $new_name . '"';
                        
                        header('Location: lesson_templates.php?template=' . urlencode($new_name));
                        exit;
                    }
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Добавление урока в шаблон
    elseif ($_POST['action'] === 'add_lesson') {
        $template_name = trim($_POST['template_name'] ?? '');
        $day_of_week = intval($_POST['day_of_week'] ?? 0);
        $lesson_number = trim($_POST['lesson_number'] ?? '');
        $lesson_order = intval($_POST['lesson_order'] ?? 0);
        $start_time = $_POST['start_time'] ?? '';
        $end_time = $_POST['end_time'] ?? '';
        $description = trim($_POST['description'] ?? '');
        
        if (empty($template_name) || $day_of_week < 1 || $day_of_week > 7 || 
            empty($lesson_number) || $lesson_order <= 0 || 
            empty($start_time) || empty($end_time)) {
            $error = 'Заполните все обязательные поля';
        } else {
            try {
                $exists = $db->fetchOne("SELECT id FROM lesson_templates WHERE name = :name", ['name' => $template_name]);
                if (!$exists) {
                    $error = 'Шаблон не найден';
                } else {
                    $check = $db->fetchOne(
                        "SELECT id FROM lesson_templates WHERE name = :name AND day_of_week = :day AND lesson_order = :order",
                        ['name' => $template_name, 'day' => $day_of_week, 'order' => $lesson_order]
                    );
                    if ($check) {
                        $error = 'Урок с таким порядковым номером уже существует в этом шаблоне и дне недели';
                    } else {
                        $db->insert('lesson_templates', [
                            'name' => $template_name,
                            'day_of_week' => $day_of_week,
                            'lesson_number' => $lesson_number,
                            'lesson_order' => $lesson_order,
                            'start_time' => $start_time,
                            'end_time' => $end_time,
                            'description' => $description ?: null
                        ]);
                        $message = 'Урок успешно добавлен';
                    }
                }
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Редактирование урока
    elseif ($_POST['action'] === 'edit_lesson') {
        $id = intval($_POST['id'] ?? 0);
        $day_of_week = intval($_POST['day_of_week'] ?? 0);
        $lesson_number = trim($_POST['lesson_number'] ?? '');
        $lesson_order = intval($_POST['lesson_order'] ?? 0);
        $start_time = $_POST['start_time'] ?? '';
        $end_time = $_POST['end_time'] ?? '';
        $description = trim($_POST['description'] ?? '');
        
        if ($id <= 0 || $day_of_week < 1 || $day_of_week > 7 || 
            empty($lesson_number) || $lesson_order <= 0 || 
            empty($start_time) || empty($end_time)) {
            $error = 'Заполните все обязательные поля';
        } else {
            try {
                $db->update('lesson_templates', [
                    'day_of_week' => $day_of_week,
                    'lesson_number' => $lesson_number,
                    'lesson_order' => $lesson_order,
                    'start_time' => $start_time,
                    'end_time' => $end_time,
                    'description' => $description ?: null
                ], 'id = :id', ['id' => $id]);
                $message = 'Урок успешно обновлён';
            } catch (PDOException $e) {
                $error = 'Ошибка: ' . $e->getMessage();
            }
        }
    }
    
    // Удаление урока
    elseif ($_POST['action'] === 'delete_lesson' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        try {
            $lesson = $db->fetchOne("SELECT name FROM lesson_templates WHERE id = :id", ['id' => $id]);
            if ($lesson) {
                $db->delete('lesson_templates', 'id = :id', ['id' => $id]);
                $message = 'Урок удалён';
            }
        } catch (PDOException $e) {
            $error = 'Ошибка: ' . $e->getMessage();
        }
    }
    
    // Удаление шаблона (ИСПРАВЛЕНО)
    elseif ($_POST['action'] === 'delete_template' && isset($_POST['template_name'])) {
        $template_name = trim($_POST['template_name']);
        try {
            // Проверяем, используется ли шаблон в расписании
            $used = $db->fetchOne(
                "SELECT COUNT(*) AS count FROM schedule WHERE template_id IN (SELECT id FROM lesson_templates WHERE name = :name)",
                ['name' => $template_name]
            );
            
            if ($used['count'] > 0) {
                $error = 'Невозможно удалить шаблон, он используется в расписании';
            } else {
                // Удаляем все уроки шаблона
                $db->delete('lesson_templates', 'name = :name', ['name' => $template_name]);
                $message = 'Шаблон "' . $template_name . '" удалён';
                
                // Перенаправляем на страницу без выбранного шаблона
                header('Location: lesson_templates.php');
                exit;
            }
        } catch (PDOException $e) {
            $error = 'Ошибка: ' . $e->getMessage();
        }
    }
    
    // Импорт CSV
    elseif ($_POST['action'] === 'import' && isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
        // ... код импорта без изменений ...
        $file = $_FILES['csv_file'];
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($extension !== 'csv') {
            $error = 'Пожалуйста, загрузите файл в формате CSV';
        } else {
            $handle = fopen($file['tmp_name'], 'r');
            if ($handle !== false) {
                $firstLine = fgets($handle);
                rewind($handle);
                $delimiter = detectCsvDelimiter($firstLine);
                
                $imported = 0;
                $skipped = 0;
                $errors = [];
                
                $header = fgetcsv($handle, 1000, $delimiter);
                $hasHeader = $header && (strpos(strtolower(implode('', $header)), 'шаблон') !== false || 
                                         strpos(strtolower(implode('', $header)), 'название') !== false);
                
                if ($hasHeader) {
                    $columns = array_map('strtolower', $header);
                } else {
                    $columns = ['template_name', 'day_of_week', 'lesson_order', 'lesson_number', 'start_time', 'end_time', 'description'];
                    rewind($handle);
                    fgetcsv($handle, 1000, $delimiter);
                }
                
                while (($data = fgetcsv($handle, 1000, $delimiter)) !== false) {
                    if (empty(array_filter($data))) {
                        continue;
                    }
                    
                    $row = [];
                    foreach ($columns as $index => $col) {
                        $row[$col] = trim($data[$index] ?? '');
                    }
                    
                    $template_name = $row['template_name'] ?? '';
                    $day_of_week = intval($row['day_of_week'] ?? 0);
                    $lesson_order = intval($row['lesson_order'] ?? 0);
                    $lesson_number = $row['lesson_number'] ?? '';
                    $start_time = $row['start_time'] ?? '';
                    $end_time = $row['end_time'] ?? '';
                    $description = $row['description'] ?? '';
                    
                    if (empty($template_name) || $day_of_week < 1 || $day_of_week > 7 || 
                        empty($lesson_number) || $lesson_order <= 0 || 
                        empty($start_time) || empty($end_time)) {
                        $errors[] = 'Пропущена строка: некорректные данные';
                        continue;
                    }
                    
                    try {
                        $check = $db->fetchOne(
                            "SELECT id FROM lesson_templates WHERE name = :name AND day_of_week = :day AND lesson_order = :order",
                            ['name' => $template_name, 'day' => $day_of_week, 'order' => $lesson_order]
                        );
                        if ($check) {
                            $skipped++;
                            continue;
                        }
                        
                        $db->insert('lesson_templates', [
                            'name' => $template_name,
                            'day_of_week' => $day_of_week,
                            'lesson_number' => $lesson_number,
                            'lesson_order' => $lesson_order,
                            'start_time' => $start_time,
                            'end_time' => $end_time,
                            'description' => $description ?: null
                        ]);
                        $imported++;
                    } catch (PDOException $e) {
                        $errors[] = 'Ошибка при импорте: ' . $e->getMessage();
                    }
                }
                fclose($handle);
                
                $message = "Импорт завершён: добавлено $imported уроков";
                if ($skipped > 0) {
                    $message .= ", пропущено (уже существуют): $skipped";
                }
                if (!empty($errors)) {
                    $error = implode('; ', array_slice($errors, 0, 5));
                    if (count($errors) > 5) {
                        $error .= ' и ещё ' . (count($errors) - 5) . ' ошибок';
                    }
                }
            } else {
                $error = 'Не удалось открыть файл';
            }
        }
    }
}

// ============================================
// Экспорт CSV
// ============================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $templates = $db->fetchAll("
        SELECT 
            name AS template_name,
            day_of_week,
            lesson_order,
            lesson_number,
            start_time,
            end_time,
            description
        FROM lesson_templates
        ORDER BY name, day_of_week, lesson_order
    ");
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="lesson_templates_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Название шаблона', 'День недели', 'Порядок', 'Номер урока', 'Время начала', 'Время окончания', 'Примечание']);
    
    foreach ($templates as $template) {
        fputcsv($output, [
            $template['template_name'],
            $template['day_of_week'],
            $template['lesson_order'],
            $template['lesson_number'],
            $template['start_time'],
            $template['end_time'],
            $template['description'] ?? ''
        ]);
    }
    
    fclose($output);
    exit;
}

// ============================================
// Получение данных
// ============================================

$templates = $db->fetchAll("
    SELECT DISTINCT name 
    FROM lesson_templates 
    ORDER BY name
");

$selectedTemplate = isset($_GET['template']) ? trim($_GET['template']) : '';
$lessons = [];
$templateExists = false;

if ($selectedTemplate) {
    $lessons = $db->fetchAll("
        SELECT * FROM lesson_templates 
        WHERE name = :name 
        ORDER BY day_of_week, lesson_order
    ", ['name' => $selectedTemplate]);
    $templateExists = !empty($lessons);
}

$daysOfWeek = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

// ============================================
// Создание стандартного шаблона ТОЛЬКО при первом запуске
// Проверяем, есть ли вообще какие-либо шаблоны
// ============================================
$anyTemplate = $db->fetchOne("SELECT id FROM lesson_templates LIMIT 1");
if (!$anyTemplate) {
    // Создаём стандартный шаблон только если нет ни одного шаблона
    $standardLessons = [
        ['day' => 1, 'order' => 1, 'number' => '1', 'start' => '09:00:00', 'end' => '09:45:00', 'desc' => null],
        ['day' => 1, 'order' => 2, 'number' => '2', 'start' => '09:55:00', 'end' => '10:40:00', 'desc' => null],
        ['day' => 1, 'order' => 3, 'number' => '3', 'start' => '10:50:00', 'end' => '11:35:00', 'desc' => null],
        ['day' => 1, 'order' => 4, 'number' => '4', 'start' => '11:45:00', 'end' => '12:30:00', 'desc' => null],
        ['day' => 1, 'order' => 5, 'number' => 'Обед', 'start' => '12:30:00', 'end' => '13:30:00', 'desc' => 'Большая перемена'],
        ['day' => 1, 'order' => 6, 'number' => '5', 'start' => '13:30:00', 'end' => '14:15:00', 'desc' => null],
        ['day' => 1, 'order' => 7, 'number' => '6', 'start' => '14:25:00', 'end' => '15:10:00', 'desc' => null],
        ['day' => 1, 'order' => 8, 'number' => '7', 'start' => '15:20:00', 'end' => '16:05:00', 'desc' => null],
        ['day' => 1, 'order' => 9, 'number' => '8', 'start' => '16:15:00', 'end' => '17:00:00', 'desc' => null],
        ['day' => 2, 'order' => 1, 'number' => '1', 'start' => '09:00:00', 'end' => '09:45:00', 'desc' => null],
        ['day' => 2, 'order' => 2, 'number' => '2', 'start' => '09:55:00', 'end' => '10:40:00', 'desc' => null],
        ['day' => 2, 'order' => 3, 'number' => '3', 'start' => '10:50:00', 'end' => '11:35:00', 'desc' => null],
        ['day' => 2, 'order' => 4, 'number' => '4', 'start' => '11:45:00', 'end' => '12:30:00', 'desc' => null],
        ['day' => 2, 'order' => 5, 'number' => 'Обед', 'start' => '12:30:00', 'end' => '13:30:00', 'desc' => 'Большая перемена'],
        ['day' => 2, 'order' => 6, 'number' => '5', 'start' => '13:30:00', 'end' => '14:15:00', 'desc' => null],
        ['day' => 2, 'order' => 7, 'number' => '6', 'start' => '14:25:00', 'end' => '15:10:00', 'desc' => null],
        ['day' => 2, 'order' => 8, 'number' => '7', 'start' => '15:20:00', 'end' => '16:05:00', 'desc' => null],
        ['day' => 2, 'order' => 9, 'number' => '8', 'start' => '16:15:00', 'end' => '17:00:00', 'desc' => null],
        ['day' => 3, 'order' => 1, 'number' => '1', 'start' => '09:00:00', 'end' => '09:45:00', 'desc' => null],
        ['day' => 3, 'order' => 2, 'number' => '2', 'start' => '09:55:00', 'end' => '10:40:00', 'desc' => null],
        ['day' => 3, 'order' => 3, 'number' => '3', 'start' => '10:50:00', 'end' => '11:35:00', 'desc' => null],
        ['day' => 3, 'order' => 4, 'number' => '4', 'start' => '11:45:00', 'end' => '12:30:00', 'desc' => null],
        ['day' => 3, 'order' => 5, 'number' => 'Обед', 'start' => '12:30:00', 'end' => '13:30:00', 'desc' => 'Большая перемена'],
        ['day' => 3, 'order' => 6, 'number' => '5', 'start' => '13:30:00', 'end' => '14:15:00', 'desc' => null],
        ['day' => 3, 'order' => 7, 'number' => '6', 'start' => '14:25:00', 'end' => '15:10:00', 'desc' => null],
        ['day' => 3, 'order' => 8, 'number' => '7', 'start' => '15:20:00', 'end' => '16:05:00', 'desc' => null],
        ['day' => 3, 'order' => 9, 'number' => '8', 'start' => '16:15:00', 'end' => '17:00:00', 'desc' => null],
        ['day' => 4, 'order' => 1, 'number' => '1', 'start' => '09:00:00', 'end' => '09:45:00', 'desc' => null],
        ['day' => 4, 'order' => 2, 'number' => '2', 'start' => '09:55:00', 'end' => '10:40:00', 'desc' => null],
        ['day' => 4, 'order' => 3, 'number' => '3', 'start' => '10:50:00', 'end' => '11:35:00', 'desc' => null],
        ['day' => 4, 'order' => 4, 'number' => '4', 'start' => '11:45:00', 'end' => '12:30:00', 'desc' => null],
        ['day' => 4, 'order' => 5, 'number' => 'Обед', 'start' => '12:30:00', 'end' => '13:30:00', 'desc' => 'Большая перемена'],
        ['day' => 4, 'order' => 6, 'number' => '5', 'start' => '13:30:00', 'end' => '14:15:00', 'desc' => null],
        ['day' => 4, 'order' => 7, 'number' => '6', 'start' => '14:25:00', 'end' => '15:10:00', 'desc' => null],
        ['day' => 4, 'order' => 8, 'number' => '7', 'start' => '15:20:00', 'end' => '16:05:00', 'desc' => null],
        ['day' => 4, 'order' => 9, 'number' => '8', 'start' => '16:15:00', 'end' => '17:00:00', 'desc' => null],
        ['day' => 5, 'order' => 1, 'number' => '1', 'start' => '09:00:00', 'end' => '09:45:00', 'desc' => null],
        ['day' => 5, 'order' => 2, 'number' => '2', 'start' => '09:55:00', 'end' => '10:40:00', 'desc' => null],
        ['day' => 5, 'order' => 3, 'number' => '3', 'start' => '10:50:00', 'end' => '11:35:00', 'desc' => null],
        ['day' => 5, 'order' => 4, 'number' => '4', 'start' => '11:45:00', 'end' => '12:30:00', 'desc' => null],
        ['day' => 5, 'order' => 5, 'number' => 'Обед', 'start' => '12:30:00', 'end' => '13:30:00', 'desc' => 'Большая перемена'],
        ['day' => 5, 'order' => 6, 'number' => '5', 'start' => '13:30:00', 'end' => '14:15:00', 'desc' => null],
        ['day' => 5, 'order' => 7, 'number' => '6', 'start' => '14:25:00', 'end' => '15:10:00', 'desc' => null],
        ['day' => 5, 'order' => 8, 'number' => '7', 'start' => '15:20:00', 'end' => '16:05:00', 'desc' => null],
        ['day' => 5, 'order' => 9, 'number' => '8', 'start' => '16:15:00', 'end' => '17:00:00', 'desc' => null],
    ];
    
    foreach ($standardLessons as $lesson) {
        $db->insert('lesson_templates', [
            'name' => 'Стандартный',
            'day_of_week' => $lesson['day'],
            'lesson_number' => $lesson['number'],
            'lesson_order' => $lesson['order'],
            'start_time' => $lesson['start'],
            'end_time' => $lesson['end'],
            'description' => $lesson['desc']
        ]);
    }
}

// ============================================
// Вспомогательная функция
// ============================================
function detectCsvDelimiter($line) {
    $delimiters = [',', ';', "\t", '|'];
    $counts = [];
    foreach ($delimiters as $delimiter) {
        $counts[$delimiter] = substr_count($line, $delimiter);
    }
    arsort($counts);
    return key($counts);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Шаблоны уроков — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root { --primary-color: #0d6efd; --sidebar-width: 250px; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f8f9fa; }
        
        .navbar-brand { font-weight: 700; font-size: 1.2rem; }
        .navbar-brand i { color: #0d6efd; }
        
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
        
        .main-content {
            margin-left: var(--sidebar-width); padding: 20px;
            margin-top: 56px; min-height: calc(100vh - 56px);
        }
        
        .template-card {
            transition: all 0.2s;
            border: 1px solid #e9ecef;
            cursor: pointer;
            position: relative;
        }
        .template-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 4px 16px rgba(0,0,0,0.08);
        }
        .template-card.active {
            border-color: var(--primary-color);
            background: #f0f7ff;
        }
        .template-card .template-icon {
            font-size: 2rem;
            opacity: 0.5;
        }
        .template-card .template-name {
            font-size: 1.1rem;
            font-weight: 600;
        }
        .template-card .template-count {
            font-size: 0.8rem;
            color: #6c757d;
        }
        .template-card .template-actions {
            position: absolute;
            top: 8px;
            right: 8px;
            display: flex;
            gap: 4px;
        }
        .template-card .template-actions .btn {
            font-size: 0.7rem;
            padding: 2px 6px;
        }
        .template-card .template-delete-btn {
            position: absolute;
            bottom: 8px;
            right: 8px;
        }
        
        .lesson-table {
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .lesson-table th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.85rem;
            border-bottom: 2px solid #dee2e6;
        }
        .lesson-table td {
            vertical-align: middle;
        }
        .lesson-table .lesson-row:hover {
            background: #f8f9fa;
        }
        
        .filter-section {
            background: #fff;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        
        .day-badge {
            font-size: 0.75rem;
            padding: 2px 8px;
            border-radius: 12px;
        }
        .day-badge.monday { background: #e3f2fd; color: #0d6efd; }
        .day-badge.tuesday { background: #f3e5f5; color: #6f42c1; }
        .day-badge.wednesday { background: #e8f5e9; color: #198754; }
        .day-badge.thursday { background: #fff3e0; color: #fd7e14; }
        .day-badge.friday { background: #fce4ec; color: #dc3545; }
        .day-badge.saturday { background: #e0f7fa; color: #0dcaf0; }
        .day-badge.sunday { background: #fafafa; color: #6c757d; }
        .day-badge.lunch { background: #fff8e1; color: #ffc107; }
        
        .template-selector {
            max-height: 400px;
            overflow-y: auto;
        }
        
        .csv-import-drop {
            border: 2px dashed #dee2e6;
            border-radius: 12px;
            padding: 30px 20px;
            text-align: center;
            transition: all 0.3s;
            cursor: pointer;
        }
        .csv-import-drop:hover,
        .csv-import-drop.dragover {
            border-color: var(--primary-color);
            background: rgba(13, 110, 253, 0.05);
        }
        .csv-import-drop i {
            font-size: 2.5rem;
            color: #6c757d;
        }
        
        .fade-in {
            animation: fadeIn 0.3s ease;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .no-results {
            padding: 60px 20px;
        }
        
        .lunch-row {
            background-color: #fff8e1 !important;
        }
        .lunch-row:hover {
            background-color: #fff3cd !important;
        }
        
        /* Toast */
        .toast-container {
            position: fixed;
            top: 70px;
            right: 20px;
            z-index: 9999;
            max-width: 350px;
        }
        .toast-container .toast {
            box-shadow: 0 4px 16px rgba(0,0,0,0.12);
            border: none;
            border-radius: 12px;
        }
        .toast-container .toast .toast-header {
            border-bottom: none;
            padding: 10px 14px;
        }
        .toast-container .toast .toast-body {
            padding: 10px 14px;
            padding-top: 0;
            font-size: 0.95rem;
        }
        
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.show { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 15px; }
            .navbar-toggler { border: none; padding: 0.5rem; }
            .navbar-toggler:focus { box-shadow: none; }
            .lesson-table {
                font-size: 0.85rem;
            }
            .table-responsive {
                overflow-x: auto;
            }
            .template-card {
                min-width: 80px !important;
                padding: 12px !important;
            }
            .template-card .template-name {
                font-size: 0.9rem;
            }
            .template-card .template-actions {
                position: static;
                margin-top: 8px;
            }
        }
        
        .sidebar-overlay {
            display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.4); z-index: 999;
        }
        .sidebar-overlay.show { display: block; }
        
        .btn-add-row {
            border: 2px dashed #dee2e6;
            border-radius: 8px;
            padding: 10px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s;
            color: #6c757d;
        }
        .btn-add-row:hover {
            border-color: var(--primary-color);
            color: var(--primary-color);
            background: #f0f7ff;
        }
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
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small d-none d-sm-inline">Шаблоны уроков</span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm" title="Выйти">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>
    </nav>

    <!-- Toast Container -->
    <div class="toast-container" id="toastContainer"></div>

    <!-- Overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- Sidebar -->
    <div class="sidebar" id="sidebar">
        <nav class="nav flex-column">
            <a href="dashboard.html" class="nav-link active"><i class="bi bi-house"></i> Главная</a>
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
        </nav>    </div>

    <!-- Main Content -->
    <div class="main-content fade-in">
        <div class="container-fluid">
            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h4 class="mb-0"><i class="bi bi-clock text-primary"></i> Шаблоны уроков</h4>
                    <small class="text-muted">Всего шаблонов: <?= count($templates) ?></small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#importModal">
                        <i class="bi bi-upload"></i> Импорт CSV
                    </button>
                    <a href="?export=csv" class="btn btn-outline-info btn-sm">
                        <i class="bi bi-download"></i> Экспорт CSV
                    </a>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createTemplateModal">
                        <i class="bi bi-plus-circle"></i> Создать шаблон
                    </button>
                </div>
            </div>

            <!-- Template Selector -->
            <div class="filter-section">
                <div class="row g-2">
                    <div class="col-12 col-md-8">
                        <label class="form-label fw-bold small text-muted">Выберите шаблон:</label>
                        <div class="d-flex flex-wrap gap-2 template-selector">
                            <?php foreach ($templates as $template): ?>
                                <?php 
                                $isActive = $selectedTemplate == $template['name'];
                                $count = $db->fetchOne(
                                    "SELECT COUNT(*) AS count FROM lesson_templates WHERE name = :name",
                                    ['name' => $template['name']]
                                );
                                ?>
                                <div class="template-card card text-center p-3 <?= $isActive ? 'active' : '' ?>"
                                     style="min-width: 100px; flex: 0 1 auto;">
                                    <a href="?template=<?= urlencode($template['name']) ?>" class="text-decoration-none text-dark">
                                        <div class="template-icon">
                                            <i class="bi bi-clock-history"></i>
                                        </div>
                                        <div class="template-name"><?= htmlspecialchars($template['name']) ?></div>
                                        <div class="template-count"><?= $count['count'] ?? 0 ?> уроков</div>
                                    </a>
                                    <div class="template-actions">
                                        <div class="btn-group btn-group-sm">
                                            <button class="btn btn-outline-secondary btn-sm" 
                                                    data-bs-toggle="modal" 
                                                    data-bs-target="#copyTemplateModal"
                                                    data-name="<?= htmlspecialchars($template['name']) ?>"
                                                    title="Копировать шаблон">
                                                <i class="bi bi-copy"></i>
                                            </button>
                                            <button class="btn btn-outline-primary btn-sm" 
                                                    data-bs-toggle="modal" 
                                                    data-bs-target="#renameTemplateModal"
                                                    data-name="<?= htmlspecialchars($template['name']) ?>"
                                                    title="Переименовать шаблон">
                                                <i class="bi bi-pencil"></i>
                                            </button>
                                            <?php if ($isActive): ?>
                                                <form method="POST" class="d-inline" id="deleteTemplateForm_<?= md5($template['name']) ?>" 
                                                      onsubmit="return confirm('Удалить шаблон «<?= htmlspecialchars($template['name']) ?>»?')">
                                                    <input type="hidden" name="action" value="delete_template">
                                                    <input type="hidden" name="template_name" value="<?= htmlspecialchars($template['name']) ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm" title="Удалить шаблон">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button class="btn btn-outline-danger btn-sm" 
                                                        onclick="if(confirm('Удалить шаблон «<?= htmlspecialchars($template['name']) ?>»?')) { 
                                                            var form = document.createElement('form');
                                                            form.method = 'POST';
                                                            var actionInput = document.createElement('input');
                                                            actionInput.type = 'hidden';
                                                            actionInput.name = 'action';
                                                            actionInput.value = 'delete_template';
                                                            form.appendChild(actionInput);
                                                            var nameInput = document.createElement('input');
                                                            nameInput.type = 'hidden';
                                                            nameInput.name = 'template_name';
                                                            nameInput.value = '<?= htmlspecialchars($template['name']) ?>';
                                                            form.appendChild(nameInput);
                                                            document.body.appendChild(form);
                                                            form.submit();
                                                        }"
                                                        title="Удалить шаблон">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            
                            <?php if (empty($templates)): ?>
                                <div class="text-muted small p-3">
                                    <i class="bi bi-info-circle"></i> Нет созданных шаблонов
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-12 col-md-4 text-md-end">
                        <?php if ($selectedTemplate): ?>
                            <button class="btn btn-success btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#addLessonModal">
                                <i class="bi bi-plus-circle"></i> Добавить урок
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Lessons Table -->
            <?php if ($selectedTemplate && $templateExists): ?>
                <div class="lesson-table">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 120px;">День недели</th>
                                    <th style="width: 80px;">Порядок</th>
                                    <th style="width: 100px;">Номер урока</th>
                                    <th style="width: 120px;">Время начала</th>
                                    <th style="width: 120px;">Время окончания</th>
                                    <th>Примечание</th>
                                    <th style="width: 100px;">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lessons as $lesson): ?>
                                    <?php 
                                    $isLunch = strpos($lesson['lesson_number'], 'Обед') !== false;
                                    $dayClass = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'][$lesson['day_of_week'] - 1];
                                    $rowClass = $isLunch ? 'lunch-row' : '';
                                    ?>
                                    <tr class="lesson-row <?= $rowClass ?>">
                                        <td>
                                            <span class="day-badge <?= $dayClass ?>">
                                                <?= $daysOfWeek[$lesson['day_of_week']] ?>
                                            </span>
                                        </td>
                                        <td><?= $lesson['lesson_order'] ?></td>
                                        <td><strong><?= htmlspecialchars($lesson['lesson_number']) ?></strong></td>
                                        <td><?= substr($lesson['start_time'], 0, 5) ?></td>
                                        <td><?= substr($lesson['end_time'], 0, 5) ?></td>
                                        <td class="text-muted small">
                                            <?= htmlspecialchars($lesson['description'] ?? '') ?>
                                        </td>
                                        <td>
                                            <div class="btn-group btn-group-sm">
                                                <button class="btn btn-outline-primary" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#editLessonModal"
                                                        data-id="<?= $lesson['id'] ?>"
                                                        data-day="<?= $lesson['day_of_week'] ?>"
                                                        data-number="<?= htmlspecialchars($lesson['lesson_number']) ?>"
                                                        data-order="<?= $lesson['lesson_order'] ?>"
                                                        data-start="<?= $lesson['start_time'] ?>"
                                                        data-end="<?= $lesson['end_time'] ?>"
                                                        data-description="<?= htmlspecialchars($lesson['description'] ?? '') ?>">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Удалить урок?')">
                                                    <input type="hidden" name="action" value="delete_lesson">
                                                    <input type="hidden" name="id" value="<?= $lesson['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php elseif ($selectedTemplate && !$templateExists): ?>
                <div class="text-center py-5">
                    <i class="bi bi-clock" style="font-size: 3rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Шаблон не найден</h5>
                    <p class="text-muted small">Выберите существующий шаблон или создайте новый</p>
                </div>
            <?php elseif (empty($templates)): ?>
                <div class="text-center no-results">
                    <i class="bi bi-clock-history" style="font-size: 4rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Нет созданных шаблонов</h5>
                    <p class="text-muted small">Создайте шаблон уроков, чтобы начать работу</p>
                    <button class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#createTemplateModal">
                        <i class="bi bi-plus-circle"></i> Создать первый шаблон
                    </button>
                </div>
            <?php else: ?>
                <div class="text-center py-5">
                    <i class="bi bi-arrow-left" style="font-size: 3rem; color: #dee2e6;"></i>
                    <h5 class="mt-3 text-muted">Выберите шаблон</h5>
                    <p class="text-muted small">Выберите шаблон из списка выше для просмотра уроков</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Создать шаблон -->
    <!-- ============================================ -->
    <div class="modal fade" id="createTemplateModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="createTemplateForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Создать шаблон</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="create_template">
                        <div class="mb-3">
                            <label for="templateName" class="form-label">Название шаблона <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="templateName" name="template_name" 
                                   placeholder="Например: Стандартный, Понедельник_8А" required>
                            <small class="text-muted">Уникальное название шаблона</small>
                        </div>
                        <div class="mb-3">
                            <label for="templateDescription" class="form-label">Описание</label>
                            <input type="text" class="form-control" id="templateDescription" name="template_description" 
                                   placeholder="Например: Для 8-х классов, понедельник">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-primary" id="createTemplateBtn">Создать</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Копировать шаблон -->
    <!-- ============================================ -->
    <div class="modal fade" id="copyTemplateModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="copyTemplateForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-copy text-info"></i> Копировать шаблон</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="copy_template">
                        <input type="hidden" name="source_name" id="copySourceName">
                        
                        <div class="mb-3">
                            <label class="form-label">Исходный шаблон</label>
                            <input type="text" class="form-control" id="copySourceDisplay" disabled>
                        </div>
                        <div class="mb-3">
                            <label for="copyNewName" class="form-label">Название нового шаблона <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="copyNewName" name="new_name" 
                                   placeholder="Введите название для копии" required>
                            <small class="text-muted">Введите уникальное название для копии шаблона</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-info" id="copyTemplateBtn">Создать копию</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Переименовать шаблон -->
    <!-- ============================================ -->
    <div class="modal fade" id="renameTemplateModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="renameTemplateForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-primary"></i> Переименовать шаблон</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="rename_template">
                        <input type="hidden" name="old_name" id="renameOldName">
                        
                        <div class="mb-3">
                            <label class="form-label">Текущее название</label>
                            <input type="text" class="form-control" id="renameCurrentName" disabled>
                        </div>
                        <div class="mb-3">
                            <label for="renameNewName" class="form-label">Новое название <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="renameNewName" name="new_name" 
                                   placeholder="Введите новое название шаблона" required>
                            <small class="text-muted">Название должно быть уникальным</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-primary" id="renameTemplateBtn">Переименовать</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Добавить урок -->
    <!-- ============================================ -->
    <div class="modal fade" id="addLessonModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="addLessonForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle text-success"></i> Добавить урок</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add_lesson">
                        <input type="hidden" name="template_name" value="<?= htmlspecialchars($selectedTemplate) ?>">
                        
                        <div class="mb-3">
                            <label class="form-label">Шаблон</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($selectedTemplate) ?>" disabled>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="dayAdd" class="form-label">День недели <span class="text-danger">*</span></label>
                                <select class="form-select" id="dayAdd" name="day_of_week" required>
                                    <option value="">Выберите</option>
                                    <?php foreach ($daysOfWeek as $num => $name): ?>
                                        <option value="<?= $num ?>"><?= $name ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="lessonOrderAdd" class="form-label">Порядок <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" id="lessonOrderAdd" name="lesson_order" 
                                       placeholder="1, 2, 3..." required min="1">
                            </div>
                            <div class="col-md-4">
                                <label for="lessonNumberAdd" class="form-label">Номер урока <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="lessonNumberAdd" name="lesson_number" 
                                       placeholder="1, 3-4, 6-7, Обед" required>
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="startTimeAdd" class="form-label">Время начала <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="startTimeAdd" name="start_time" required>
                            </div>
                            <div class="col-md-6">
                                <label for="endTimeAdd" class="form-label">Время окончания <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="endTimeAdd" name="end_time" required>
                            </div>
                        </div>
                        
                        <div class="mt-3">
                            <label for="descriptionAdd" class="form-label">Примечание</label>
                            <input type="text" class="form-control" id="descriptionAdd" name="description" 
                                   placeholder="Например: Сдвоенный урок, Большая перемена">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-success" id="addLessonBtn">Добавить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Редактировать урок -->
    <!-- ============================================ -->
    <div class="modal fade" id="editLessonModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="editLessonForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать урок</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit_lesson">
                        <input type="hidden" name="id" id="editLessonId">
                        
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="dayEdit" class="form-label">День недели <span class="text-danger">*</span></label>
                                <select class="form-select" id="dayEdit" name="day_of_week" required>
                                    <?php foreach ($daysOfWeek as $num => $name): ?>
                                        <option value="<?= $num ?>"><?= $name ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="lessonOrderEdit" class="form-label">Порядок <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" id="lessonOrderEdit" name="lesson_order" required min="1">
                            </div>
                            <div class="col-md-4">
                                <label for="lessonNumberEdit" class="form-label">Номер урока <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="lessonNumberEdit" name="lesson_number" required>
                            </div>
                        </div>
                        
                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="startTimeEdit" class="form-label">Время начала <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="startTimeEdit" name="start_time" required>
                            </div>
                            <div class="col-md-6">
                                <label for="endTimeEdit" class="form-label">Время окончания <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="endTimeEdit" name="end_time" required>
                            </div>
                        </div>
                        
                        <div class="mt-3">
                            <label for="descriptionEdit" class="form-label">Примечание</label>
                            <input type="text" class="form-control" id="descriptionEdit" name="description">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-warning" id="editLessonBtn">Сохранить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Импорт CSV -->
    <!-- ============================================ -->
    <div class="modal fade" id="importModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data" id="importForm">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-upload text-success"></i> Импорт шаблонов из CSV</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="import">
                        
                        <div class="csv-import-drop" id="dropZone">
                            <i class="bi bi-file-earmark-spreadsheet"></i>
                            <p class="mt-2 mb-0"><strong>Перетащите CSV-файл сюда</strong></p>
                            <p class="text-muted small">или нажмите для выбора файла</p>
                            <input type="file" class="d-none" id="csvFileInput" name="csv_file" accept=".csv">
                            <div id="fileInfo" class="d-none mt-2">
                                <span class="badge bg-success" id="fileName"></span>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="removeFile">
                                    <i class="bi bi-x"></i>
                                </button>
                            </div>
                        </div>
                        
                        <div class="mt-3">
                            <p class="text-muted small mb-1"><i class="bi bi-info-circle"></i> Формат CSV:</p>
                            <ul class="text-muted small">
                                <li>Колонки: <strong>Название шаблона, День недели (1-7), Порядок, Номер урока, Время начала, Время окончания, Примечание</strong></li>
                                <li>Заголовок <strong>обязателен</strong></li>
                                <li>Разделители: запятая, точка с запятой, табуляция</li>
                                <li>Дубликаты будут пропущены</li>
                            </ul>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#exampleCSV">
                                <i class="bi bi-eye"></i> Показать пример
                            </button>
                            <div class="collapse mt-2" id="exampleCSV">
                                <div class="card card-body bg-light">
                                    <pre class="small mb-0" style="white-space: pre-wrap; font-family: monospace; font-size: 0.75rem;">
Название шаблона,День недели,Порядок,Номер урока,Время начала,Время окончания,Примечание
Стандартный,1,1,1,09:00:00,09:45:00,
Стандартный,1,2,2,09:55:00,10:40:00,
Стандартный,1,3,3,10:50:00,11:35:00,
Стандартный,1,4,4,11:45:00,12:30:00,
Стандартный,1,5,Обед,12:30:00,13:30:00,Большая перемена
Стандартный,1,6,5,13:30:00,14:15:00,
Стандартный,1,7,6,14:25:00,15:10:00,
Стандартный,1,8,7,15:20:00,16:05:00,
Стандартный,1,9,8,16:15:00,17:00:00,
Понедельник_8А,1,1,1,09:00:00,09:45:00,
Понедельник_8А,1,2,2,09:55:00,10:40:00,
Понедельник_8А,1,3,3-4,10:50:00,12:20:00,Сдвоенная физика
Понедельник_8А,1,4,5,13:00:00,13:45:00,Обед сдвинут
Понедельник_8А,1,5,6,13:55:00,14:40:00,
Понедельник_8А,1,6,7-8,14:50:00,16:20:00,Сдвоенная физкультура</pre>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-success" id="importBtn" disabled>Импортировать</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            'use strict';

            // ============ Navigation ============
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const menuToggle = document.getElementById('menuToggle');

            function toggleMenu() {
                sidebar.classList.toggle('show');
                overlay.classList.toggle('show');
            }

            function closeMenu() {
                sidebar.classList.remove('show');
                overlay.classList.remove('show');
            }

            if (menuToggle) {
                menuToggle.addEventListener('click', toggleMenu);
            }
            if (overlay) {
                overlay.addEventListener('click', closeMenu);
            }

            document.querySelectorAll('.sidebar .nav-link').forEach(function(link) {
                link.addEventListener('click', function() {
                    if (window.innerWidth < 768) {
                        closeMenu();
                    }
                });
            });

            window.addEventListener('resize', function() {
                if (window.innerWidth >= 768) {
                    closeMenu();
                }
            });

            // ============ Toast System ============
            function showToast(message, type) {
                const container = document.getElementById('toastContainer');
                const toastId = 'toast_' + Date.now();
                
                const colors = {
                    success: 'bg-success text-white',
                    danger: 'bg-danger text-white',
                    warning: 'bg-warning text-dark',
                    info: 'bg-info text-dark'
                };
                
                const icons = {
                    success: 'bi-check-circle',
                    danger: 'bi-exclamation-triangle',
                    warning: 'bi-exclamation-circle',
                    info: 'bi-info-circle'
                };
                
                const toastHtml = `
                    <div id="${toastId}" class="toast ${colors[type] || 'bg-info'}" role="alert" aria-live="polite" aria-atomic="true" data-bs-delay="5000">
                        <div class="toast-header ${colors[type] || 'bg-info'}">
                            <i class="bi ${icons[type] || 'bi-info-circle'} me-2"></i>
                            <strong class="me-auto">${type === 'success' ? 'Успех' : type === 'danger' ? 'Ошибка' : 'Информация'}</strong>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="toast"></button>
                        </div>
                        <div class="toast-body">
                            ${message}
                        </div>
                    </div>
                `;
                
                container.insertAdjacentHTML('beforeend', toastHtml);
                
                const toastElement = document.getElementById(toastId);
                const toast = new bootstrap.Toast(toastElement, {
                    animation: true,
                    autohide: true,
                    delay: 5000
                });
                toast.show();
                
                toastElement.addEventListener('hidden.bs.toast', function() {
                    this.remove();
                });
            }

            // ============ Copy Modal ============
            const copyModal = document.getElementById('copyTemplateModal');
            if (copyModal) {
                copyModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    const name = button.getAttribute('data-name');
                    document.getElementById('copySourceName').value = name;
                    document.getElementById('copySourceDisplay').value = name;
                    document.getElementById('copyNewName').value = name + ' (копия)';
                });
                
                document.getElementById('copyTemplateForm').addEventListener('submit', function(e) {
                    const newName = document.getElementById('copyNewName').value.trim();
                    if (!newName) {
                        e.preventDefault();
                        showToast('Введите название для копии', 'warning');
                    }
                });
            }

            // ============ Rename Modal ============
            const renameModal = document.getElementById('renameTemplateModal');
            if (renameModal) {
                renameModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    const name = button.getAttribute('data-name');
                    document.getElementById('renameOldName').value = name;
                    document.getElementById('renameCurrentName').value = name;
                    document.getElementById('renameNewName').value = name;
                });
                
                document.getElementById('renameTemplateForm').addEventListener('submit', function(e) {
                    const newName = document.getElementById('renameNewName').value.trim();
                    const oldName = document.getElementById('renameOldName').value;
                    
                    if (!newName) {
                        e.preventDefault();
                        showToast('Введите новое название', 'warning');
                        return;
                    }
                    
                    if (newName === oldName) {
                        e.preventDefault();
                        showToast('Новое название совпадает со старым', 'warning');
                    }
                });
            }

            // ============ Edit Modal ============
            const editModal = document.getElementById('editLessonModal');
            if (editModal) {
                editModal.addEventListener('show.bs.modal', function(event) {
                    const button = event.relatedTarget;
                    
                    document.getElementById('editLessonId').value = button.getAttribute('data-id');
                    document.getElementById('dayEdit').value = button.getAttribute('data-day');
                    document.getElementById('lessonOrderEdit').value = button.getAttribute('data-order');
                    document.getElementById('lessonNumberEdit').value = button.getAttribute('data-number');
                    document.getElementById('startTimeEdit').value = button.getAttribute('data-start');
                    document.getElementById('endTimeEdit').value = button.getAttribute('data-end');
                    document.getElementById('descriptionEdit').value = button.getAttribute('data-description') || '';
                });
            }

            // ============ CSV Import ============
            const dropZone = document.getElementById('dropZone');
            const fileInput = document.getElementById('csvFileInput');
            const fileInfo = document.getElementById('fileInfo');
            const fileName = document.getElementById('fileName');
            const removeFile = document.getElementById('removeFile');
            const importBtn = document.getElementById('importBtn');

            if (dropZone) {
                dropZone.addEventListener('click', function() {
                    fileInput.click();
                });

                dropZone.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.classList.add('dragover');
                });

                dropZone.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                });

                dropZone.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.classList.remove('dragover');
                    
                    if (e.dataTransfer.files.length > 0) {
                        const file = e.dataTransfer.files[0];
                        if (file.name.toLowerCase().endsWith('.csv')) {
                            fileInput.files = e.dataTransfer.files;
                            handleFileSelect(file);
                        } else {
                            showToast('Пожалуйста, загрузите файл в формате CSV', 'warning');
                        }
                    }
                });
            }

            if (fileInput) {
                fileInput.addEventListener('change', function() {
                    if (this.files.length > 0) {
                        handleFileSelect(this.files[0]);
                    }
                });
            }

            function handleFileSelect(file) {
                fileName.textContent = file.name + ' (' + (file.size / 1024).toFixed(1) + ' КБ)';
                fileInfo.classList.remove('d-none');
                importBtn.disabled = false;
            }

            if (removeFile) {
                removeFile.addEventListener('click', function() {
                    fileInput.value = '';
                    fileInfo.classList.add('d-none');
                    importBtn.disabled = true;
                });
            }

            // ============ Create Template ============
            document.getElementById('createTemplateForm').addEventListener('submit', function(e) {
                const name = document.getElementById('templateName').value.trim();
                if (!name) {
                    e.preventDefault();
                    showToast('Введите название шаблона', 'warning');
                }
            });

            // ============ Add Lesson ============
            document.getElementById('addLessonForm').addEventListener('submit', function(e) {
                const day = document.getElementById('dayAdd').value;
                const order = document.getElementById('lessonOrderAdd').value;
                const number = document.getElementById('lessonNumberAdd').value.trim();
                const start = document.getElementById('startTimeAdd').value;
                const end = document.getElementById('endTimeAdd').value;
                
                if (!day || !order || !number || !start || !end) {
                    e.preventDefault();
                    showToast('Заполните все обязательные поля', 'warning');
                }
            });

            // ============ Edit Lesson ============
            document.getElementById('editLessonForm').addEventListener('submit', function(e) {
                const order = document.getElementById('lessonOrderEdit').value;
                const number = document.getElementById('lessonNumberEdit').value.trim();
                const start = document.getElementById('startTimeEdit').value;
                const end = document.getElementById('endTimeEdit').value;
                
                if (!order || !number || !start || !end) {
                    e.preventDefault();
                    showToast('Заполните все обязательные поля', 'warning');
                }
            });

            // ============ Показываем Toast для сообщений из PHP ============
            <?php if ($message): ?>
                document.addEventListener('DOMContentLoaded', function() {
                    showToast('<?= addslashes($message) ?>', 'success');
                });
            <?php endif; ?>
            
            <?php if ($error): ?>
                document.addEventListener('DOMContentLoaded', function() {
                    showToast('<?= addslashes($error) ?>', 'danger');
                });
            <?php endif; ?>

        })();
    </script>
</body>
</html>