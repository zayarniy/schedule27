<?php
// schedule2.php - Расписание 2 (новая версия)

require_once 'config.php';
require_once 'db.php';

// Проверка авторизации
if (!isset($_SESSION['user_id'])) {
    header('Location: index.html');
    exit;
}

$db = Database::getInstance();

// ============================================
// Получение данных для фильтров
// ============================================
$classes = $db->fetchAll("SELECT * FROM classes ORDER BY class_number");
$templates = $db->fetchAll("SELECT DISTINCT name FROM lesson_templates ORDER BY name");

// ============================================
// Получение сохраненных расписаний
// ============================================
$savedSchedules = $db->fetchAll("
    SELECT ss.*, c.class_number, c.name as class_name
    FROM saved_schedules ss
    LEFT JOIN classes c ON ss.class_id = c.id
    ORDER BY ss.created_at DESC
");

// ============================================
// Обработка AJAX-запросов
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === '1') {
    header('Content-Type: application/json');

    $action = $_POST['action'] ?? '';
    $response = ['success' => false, 'message' => '', 'data' => null];

    try {
        // Создание расписания
        if ($action === 'create_schedule') {
            $name = trim($_POST['name'] ?? '');
            $class_id = intval($_POST['class_id'] ?? 0);
            $template_name = trim($_POST['template_name'] ?? '');
            $subgroups = isset($_POST['subgroups']) ? json_decode($_POST['subgroups'], true) : [];

            if (empty($name) || $class_id <= 0 || empty($template_name) || empty($subgroups)) {
                $response['message'] = 'Заполните все поля';
            } else {
                // Проверяем, существует ли уже такое расписание
                $existing = $db->fetchOne(
                    "SELECT id FROM saved_schedules WHERE name = :name AND class_id = :class_id AND template_name = :template_name",
                    ['name' => $name, 'class_id' => $class_id, 'template_name' => $template_name]
                );

                if ($existing) {
                    $response['message'] = 'Расписание с таким названием уже существует для этого класса и шаблона';
                } else {
                    // Сохраняем расписание в таблицу saved_schedules
                    $schedule_id = $db->insert('saved_schedules', [
                        'name' => $name,
                        'class_id' => $class_id,
                        'template_name' => $template_name,
                        'subgroups' => json_encode($subgroups)
                    ]);

                    $lessons = $db->fetchAll(
                        "SELECT * FROM lesson_templates WHERE name = :name ORDER BY day_of_week, lesson_order",
                        ['name' => $template_name]
                    );

                    if (empty($lessons)) {
                        $response['message'] = 'В шаблоне нет уроков';
                    } else {
                        $saved = 0;
                        $skipped = 0;
                        foreach ($subgroups as $subgroup_id) {
                            foreach ($lessons as $lesson) {
                                $exists = $db->fetchOne(
                                    "SELECT id FROM schedule WHERE template_id = :template_id AND subgroup_id = :subgroup_id",
                                    ['template_id' => $lesson['id'], 'subgroup_id' => $subgroup_id]
                                );

                                if (!$exists) {
                                    $db->insert('schedule', [
                                        'template_id' => $lesson['id'],
                                        'subgroup_id' => $subgroup_id,
                                        'teacher_id' => null,
                                        'subject_id' => null,
                                        'room_id' => null,
                                        'student_group_id' => null,
                                        'additional_info' => null
                                    ]);
                                    $saved++;
                                } else {
                                    $skipped++;
                                }
                            }
                        }

                        $_SESSION['schedule2_last'] = [
                            'name' => $name,
                            'class_id' => $class_id,
                            'template' => $template_name,
                            'subgroups' => $subgroups,
                            'created' => date('Y-m-d H:i:s')
                        ];

                        $response['success'] = true;
                        $response['message'] = "Расписание \"$name\" успешно создано! Добавлено $saved занятий";
                        if ($skipped > 0) {
                            $response['message'] .= ", пропущено (уже существуют): $skipped";
                        }
                        $response['data'] = [
                            'schedule_id' => $schedule_id,
                            'name' => $name,
                            'class_id' => $class_id,
                            'template_name' => $template_name
                        ];
                    }
                }
            }
        }

        // Получение списка сохраненных расписаний
        elseif ($action === 'get_saved_schedules') {
            $schedules = $db->fetchAll("
                SELECT ss.*, c.class_number, c.name as class_name
                FROM saved_schedules ss
                LEFT JOIN classes c ON ss.class_id = c.id
                ORDER BY ss.created_at DESC
            ");
            $response['success'] = true;
            $response['data'] = $schedules;
        }

        // Загрузка расписания по ID
        elseif ($action === 'load_schedule_by_id') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID расписания';
            } else {
                $schedule = $db->fetchOne("
                    SELECT ss.*, c.class_number, c.name as class_name
                    FROM saved_schedules ss
                    LEFT JOIN classes c ON ss.class_id = c.id
                    WHERE ss.id = :id
                ", ['id' => $schedule_id]);

                if (!$schedule) {
                    $response['message'] = 'Расписание не найдено';
                } else {
                    $_SESSION['schedule2_last'] = [
                        'name' => $schedule['name'],
                        'class_id' => $schedule['class_id'],
                        'template' => $schedule['template_name'],
                        'subgroups' => json_decode($schedule['subgroups'], true),
                        'created' => $schedule['created_at']
                    ];

                    $response['success'] = true;
                    $response['data'] = $schedule;
                }
            }
        }

        // Удаление расписания
        elseif ($action === 'delete_schedule') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID расписания';
            } else {
                // Получаем информацию о расписании перед удалением
                $schedule = $db->fetchOne("SELECT * FROM saved_schedules WHERE id = :id", ['id' => $schedule_id]);

                if ($schedule) {
                    // Удаляем все записи расписания для этой комбинации
                    $template_lessons = $db->fetchAll(
                        "SELECT id FROM lesson_templates WHERE name = :name",
                        ['name' => $schedule['template_name']]
                    );

                    $template_ids = array_column($template_lessons, 'id');
                    $subgroups = json_decode($schedule['subgroups'], true);

                    if (!empty($template_ids) && !empty($subgroups)) {
                        $placeholders = implode(',', array_fill(0, count($template_ids), '?'));
                        $sub_placeholders = implode(',', array_fill(0, count($subgroups), '?'));

                        $db->query(
                            "DELETE FROM schedule WHERE template_id IN ($placeholders) AND subgroup_id IN ($sub_placeholders)",
                            array_merge($template_ids, $subgroups)
                        );
                    }

                    // Удаляем запись о расписании
                    $db->delete('saved_schedules', 'id = :id', ['id' => $schedule_id]);

                    // Очищаем сессию, если это было текущее расписание
                    if (isset($_SESSION['schedule2_last']) && $_SESSION['schedule2_last']['name'] == $schedule['name']) {
                        unset($_SESSION['schedule2_last']);
                    }

                    $response['success'] = true;
                    $response['message'] = 'Расписание "' . $schedule['name'] . '" удалено вместе со всеми записями';
                } else {
                    $response['message'] = 'Расписание не найдено';
                }
            }
        }

        // Получение расписания
        elseif ($action === 'get_schedule') {
            $class_id = intval($_POST['class_id'] ?? 0);
            $template_name = trim($_POST['template_name'] ?? '');

            if ($class_id <= 0 || empty($template_name)) {
                $response['message'] = 'Неверные параметры';
            } else {
                $subgroups = $db->fetchAll(
                    "SELECT * FROM subgroups WHERE class_id = :class_id ORDER BY name",
                    ['class_id' => $class_id]
                );

                $lessons = $db->fetchAll(
                    "SELECT * FROM lesson_templates WHERE name = :name ORDER BY day_of_week, lesson_order",
                    ['name' => $template_name]
                );

                if (empty($subgroups) || empty($lessons)) {
                    $response['message'] = 'Нет данных для отображения';
                } else {
                    $subgroup_ids = array_column($subgroups, 'id');
                    $template_ids = array_column($lessons, 'id');

                    $sub_placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));
                    $temp_placeholders = implode(',', array_fill(0, count($template_ids), '?'));

                    $schedule_data = $db->fetchAll("
                        SELECT 
                            s.*,
                            t.last_name AS teacher_last_name,
                            t.first_name AS teacher_first_name,
                            t.patronymic AS teacher_patronymic,
                            sub.name AS subject_name,
                            r.name AS room_name,
                            sg.name AS group_name,
                            sg.class_id AS group_class_id,
                            sg.id AS group_id
                        FROM schedule s
                        LEFT JOIN teachers t ON s.teacher_id = t.id
                        LEFT JOIN subjects sub ON s.subject_id = sub.id
                        LEFT JOIN rooms r ON s.room_id = r.id
                        LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                        WHERE s.template_id IN ($temp_placeholders) 
                        AND s.subgroup_id IN ($sub_placeholders)
                    ", array_merge($template_ids, $subgroup_ids));

                    $schedule_indexed = [];
                    foreach ($schedule_data as $row) {
                        $key = $row['template_id'] . '_' . $row['subgroup_id'];
                        $schedule_indexed[$key] = $row;
                    }

                    $response['success'] = true;
                    $response['data'] = [
                        'subgroups' => $subgroups,
                        'lessons' => $lessons,
                        'schedule' => $schedule_indexed,
                        'day_names' => [
                            1 => 'Понедельник',
                            2 => 'Вторник',
                            3 => 'Среда',
                            4 => 'Четверг',
                            5 => 'Пятница',
                            6 => 'Суббота',
                            7 => 'Воскресенье'
                        ]
                    ];
                }
            }
        }

        // Обновление ячейки
        elseif ($action === 'update_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            $teacher_id = !empty($_POST['teacher_id']) ? intval($_POST['teacher_id']) : null;
            $subject_id = !empty($_POST['subject_id']) ? intval($_POST['subject_id']) : null;
            $room_id = !empty($_POST['room_id']) ? intval($_POST['room_id']) : null;
            $student_group_id = !empty($_POST['student_group_id']) ? intval($_POST['student_group_id']) : null;
            $additional_info = trim($_POST['additional_info'] ?? '');

            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'teacher_id' => $teacher_id,
                    'subject_id' => $subject_id,
                    'room_id' => $room_id,
                    'student_group_id' => $student_group_id,
                    'additional_info' => $additional_info ?: null
                ], 'id = :id', ['id' => $schedule_id]);

                $updated = $db->fetchOne("
                    SELECT 
                        s.*,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS group_name,
                        sg.class_id AS group_class_id,
                        sg.id AS group_id
                    FROM schedule s
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                    WHERE s.id = :id
                ", ['id' => $schedule_id]);

                $response['success'] = true;
                $response['message'] = 'Ячейка обновлена';
                $response['data'] = $updated;
            }
        }

        // Очистка ячейки
        elseif ($action === 'clear_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'teacher_id' => null,
                    'subject_id' => null,
                    'room_id' => null,
                    'student_group_id' => null,
                    'additional_info' => null
                ], 'id = :id', ['id' => $schedule_id]);

                $updated = $db->fetchOne("
                    SELECT 
                        s.*,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS group_name,
                        sg.class_id AS group_class_id,
                        sg.id AS group_id
                    FROM schedule s
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                    WHERE s.id = :id
                ", ['id' => $schedule_id]);

                $response['success'] = true;
                $response['message'] = 'Ячейка очищена';
                $response['data'] = $updated;
            }
        }

        // Копирование ячейки
        elseif ($action === 'copy_cell') {
            $source_id = intval($_POST['source_id'] ?? 0);
            $target_id = intval($_POST['target_id'] ?? 0);

            if ($source_id <= 0 || $target_id <= 0) {
                $response['message'] = 'Неверные ID записей';
            } else {
                $source = $db->fetchOne("SELECT * FROM schedule WHERE id = :id", ['id' => $source_id]);
                if (!$source) {
                    $response['message'] = 'Исходная ячейка не найдена';
                } else {
                    $db->update('schedule', [
                        'teacher_id' => $source['teacher_id'],
                        'subject_id' => $source['subject_id'],
                        'room_id' => $source['room_id'],
                        'student_group_id' => $source['student_group_id'],
                        'additional_info' => $source['additional_info']
                    ], 'id = :id', ['id' => $target_id]);

                    $updated = $db->fetchOne("
                        SELECT 
                            s.*,
                            t.last_name AS teacher_last_name,
                            t.first_name AS teacher_first_name,
                            t.patronymic AS teacher_patronymic,
                            sub.name AS subject_name,
                            r.name AS room_name,
                            sg.name AS group_name,
                            sg.class_id AS group_class_id,
                            sg.id AS group_id
                        FROM schedule s
                        LEFT JOIN teachers t ON s.teacher_id = t.id
                        LEFT JOIN subjects sub ON s.subject_id = sub.id
                        LEFT JOIN rooms r ON s.room_id = r.id
                        LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                        WHERE s.id = :id
                    ", ['id' => $target_id]);

                    $response['success'] = true;
                    $response['message'] = 'Информация скопирована в ячейку';
                    $response['data'] = $updated;
                }
            }
        }

        // Получение данных учителя
        elseif ($action === 'get_teacher_data') {
            $teacher_id = intval($_POST['teacher_id'] ?? 0);
            if ($teacher_id <= 0) {
                $response['message'] = 'Неверный ID учителя';
            } else {
                $teacher = $db->fetchOne("
                    SELECT main_room_id FROM teachers WHERE id = :id
                ", ['id' => $teacher_id]);

                $subjects = $db->fetchAll("
                    SELECT s.id, s.name 
                    FROM teacher_subjects ts
                    JOIN subjects s ON ts.subject_id = s.id
                    WHERE ts.teacher_id = :teacher_id
                    ORDER BY s.name
                ", ['teacher_id' => $teacher_id]);

                $response['success'] = true;
                $response['data'] = [
                    'main_room_id' => $teacher ? $teacher['main_room_id'] : null,
                    'subjects' => $subjects
                ];
            }
        }

        // Получение всех групп
        elseif ($action === 'get_all_groups') {
            $groups = $db->fetchAll("
                SELECT 
                    g.id, 
                    g.name,
                    g.class_id,
                    COUNT(sgm.student_id) AS student_count
                FROM student_groups g
                LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                GROUP BY g.id
                ORDER BY g.name
            ");

            $groups_with_students = [];
            foreach ($groups as $group) {
                $students = $db->fetchAll("
                    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
                    FROM student_group_members sgm
                    JOIN students s ON sgm.student_id = s.id
                    WHERE sgm.group_id = :group_id
                    ORDER BY s.last_name, s.first_name
                ", ['group_id' => $group['id']]);

                $groups_with_students[] = [
                    'id' => $group['id'],
                    'name' => $group['name'],
                    'class_id' => $group['class_id'],
                    'student_count' => $group['student_count'],
                    'students' => $students
                ];
            }

            $response['success'] = true;
            $response['data'] = $groups_with_students;
        }

        // Получение групп по классу
        elseif ($action === 'get_groups_by_class') {
            $class_id = intval($_POST['class_id'] ?? 0);

            $sql = "
                SELECT 
                    g.id, 
                    g.name,
                    g.class_id,
                    COUNT(sgm.student_id) AS student_count
                FROM student_groups g
                LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
            ";
            $params = [];

            if ($class_id > 0) {
                $sql .= " WHERE g.class_id = :class_id";
                $params['class_id'] = $class_id;
            }

            $sql .= " GROUP BY g.id ORDER BY g.name";

            $groups = $db->fetchAll($sql, $params);
            $response['success'] = true;
            $response['data'] = $groups;
        }

        // Получение данных группы
        elseif ($action === 'get_group_data') {
            $group_id = intval($_POST['group_id'] ?? 0);
            if ($group_id <= 0) {
                $response['message'] = 'Неверный ID группы';
            } else {
                $group = $db->fetchOne("
                    SELECT 
                        g.id, 
                        g.name,
                        g.class_id,
                        COUNT(sgm.student_id) AS student_count
                    FROM student_groups g
                    LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                    WHERE g.id = :id
                    GROUP BY g.id
                ", ['id' => $group_id]);

                $students = $db->fetchAll("
                    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
                    FROM student_group_members sgm
                    JOIN students s ON sgm.student_id = s.id
                    WHERE sgm.group_id = :group_id
                    ORDER BY s.last_name, s.first_name
                ", ['group_id' => $group_id]);

                $response['success'] = true;
                $response['data'] = [
                    'group' => $group,
                    'students' => $students
                ];
            }
        }

        // Удаление участника из группы
        elseif ($action === 'remove_student_from_group') {
            $group_id = intval($_POST['group_id'] ?? 0);
            $student_id = intval($_POST['student_id'] ?? 0);

            if ($group_id <= 0 || $student_id <= 0) {
                $response['message'] = 'Неверные параметры';
            } else {
                $db->delete('student_group_members', 'group_id = :group_id AND student_id = :student_id', [
                    'group_id' => $group_id,
                    'student_id' => $student_id
                ]);

                $students = $db->fetchAll("
                    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
                    FROM student_group_members sgm
                    JOIN students s ON sgm.student_id = s.id
                    WHERE sgm.group_id = :group_id
                    ORDER BY s.last_name, s.first_name
                ", ['group_id' => $group_id]);

                $group = $db->fetchOne("
                    SELECT 
                        g.id, 
                        g.name,
                        g.class_id,
                        COUNT(sgm.student_id) AS student_count
                    FROM student_groups g
                    LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                    WHERE g.id = :id
                    GROUP BY g.id
                ", ['id' => $group_id]);

                $response['success'] = true;
                $response['message'] = 'Участник удалён из группы';
                $response['data'] = [
                    'students' => $students,
                    'group' => $group
                ];
            }
        }

        // Обновление состава группы
        elseif ($action === 'update_group_students') {
            $group_id = intval($_POST['group_id'] ?? 0);
            $group_name = trim($_POST['group_name'] ?? '');
            $students = isset($_POST['students']) ? json_decode($_POST['students'], true) : [];

            if ($group_id <= 0) {
                $response['message'] = 'Неверный ID группы';
            } elseif ($group_name === '') {
                $response['message'] = 'Название группы не может быть пустым';
            } else {
                // Проверяем, есть ли другая группа с таким именем в этом же классе
                $group = $db->fetchOne(
                    "SELECT id, class_id, name FROM student_groups WHERE id = :id",
                    ['id' => $group_id]
                );

                if (!$group) {
                    $response['message'] = 'Группа не найдена';
                } else {
                    // Проверка на уникальность имени в пределах класса
                    if ($group_name !== $group['name']) {
                        $dup = $db->fetchOne(
                            "SELECT id FROM student_groups
                     WHERE name = :name
                       AND class_id = :class_id
                       AND id != :id",
                            ['name' => $group_name, 'class_id' => $group['class_id'], 'id' => $group_id]
                        );

                        if ($dup) {
                            $response['message'] = 'Группа с таким названием уже есть в этом классе';
                        } else {
                            // Обновляем имя
                            $db->update('student_groups', ['name' => $group_name], 'id = :id', ['id' => $group_id]);
                            $nameChanged = true;
                        }
                    } else {
                        $nameChanged = false;
                    }

                    // Если нет ошибки — обновляем состав
                    if (!isset($response['message']) || $response['message'] === '') {
                        $db->delete('student_group_members', 'group_id = :id', ['id' => $group_id]);

                        foreach ($students as $student_id) {
                            $db->insert('student_group_members', [
                                'student_id' => intval($student_id),
                                'group_id' => $group_id
                            ]);
                        }

                        // Возвращаем актуальные данные группы
                        $updatedGroup = $db->fetchOne("
                    SELECT g.id, g.name, g.class_id,
                           COUNT(sgm.student_id) AS student_count
                    FROM student_groups g
                    LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                    WHERE g.id = :id
                    GROUP BY g.id
                ", ['id' => $group_id]);

                        $updatedStudents = $db->fetchAll("
                    SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
                    FROM student_group_members sgm
                    JOIN students s ON sgm.student_id = s.id
                    WHERE sgm.group_id = :group_id
                    ORDER BY s.last_name, s.first_name
                ", ['group_id' => $group_id]);

                        $response['success'] = true;
                        $response['message'] = $nameChanged
                            ? 'Название и состав группы обновлены'
                            : 'Состав группы обновлён';
                        $response['data'] = [
                            'group' => $updatedGroup,
                            'students' => $updatedStudents,
                            'name_changed' => $nameChanged,
                        ];
                    }
                }
            }
        }

        // Создание группы
        elseif ($action === 'create_group') {
            $name = trim($_POST['group_name'] ?? '');
            $class_id = intval($_POST['class_id'] ?? 0);
            $students = isset($_POST['students']) ? json_decode($_POST['students'], true) : [];

            if (empty($name) || empty($students) || $class_id <= 0) {
                $response['message'] = 'Заполните все поля и выберите хотя бы одного ученика';
            } else {
                $exists = $db->fetchOne(
                    "SELECT id FROM student_groups WHERE name = :name AND class_id = :class_id",
                    ['name' => $name, 'class_id' => $class_id]
                );

                if ($exists) {
                    $response['message'] = 'Группа с таким именем уже существует в этом классе';
                } else {
                    $group_id = $db->insert('student_groups', [
                        'name' => $name,
                        'class_id' => $class_id,
                        'subgroup_id' => null
                    ]);

                    foreach ($students as $student_id) {
                        $db->insert('student_group_members', [
                            'student_id' => intval($student_id),
                            'group_id' => $group_id
                        ]);
                    }

                    $groupData = $db->fetchOne("
                        SELECT 
                            g.id, 
                            g.name,
                            g.class_id,
                            COUNT(sgm.student_id) AS student_count
                        FROM student_groups g
                        LEFT JOIN student_group_members sgm ON g.id = sgm.group_id
                        WHERE g.id = :id
                        GROUP BY g.id
                    ", ['id' => $group_id]);

                    $response['success'] = true;
                    $response['message'] = 'Группа "' . $name . '" успешно создана с ' . count($students) . ' учениками';
                    $response['data'] = $groupData;
                }
            }
        }

        // Удаление группы
        elseif ($action === 'delete_group') {
            $group_id = intval($_POST['group_id'] ?? 0);
            if ($group_id <= 0) {
                $response['message'] = 'Неверный ID группы';
            } else {
                $db->update('schedule', ['student_group_id' => null], 'student_group_id = :id', ['id' => $group_id]);
                $db->delete('student_group_members', 'group_id = :id', ['id' => $group_id]);
                $db->delete('student_groups', 'id = :id', ['id' => $group_id]);

                $response['success'] = true;
                $response['message'] = 'Группа удалена';
            }
        }

        // Назначение группы на ячейку
        elseif ($action === 'assign_group_to_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);
            $group_id = !empty($_POST['group_id']) ? intval($_POST['group_id']) : null;

            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'student_group_id' => $group_id
                ], 'id = :id', ['id' => $schedule_id]);

                $updated = $db->fetchOne("
                    SELECT 
                        s.*,
                        t.last_name AS teacher_last_name,
                        t.first_name AS teacher_first_name,
                        t.patronymic AS teacher_patronymic,
                        sub.name AS subject_name,
                        r.name AS room_name,
                        sg.name AS group_name,
                        sg.class_id AS group_class_id,
                        sg.id AS group_id
                    FROM schedule s
                    LEFT JOIN teachers t ON s.teacher_id = t.id
                    LEFT JOIN subjects sub ON s.subject_id = sub.id
                    LEFT JOIN rooms r ON s.room_id = r.id
                    LEFT JOIN student_groups sg ON s.student_group_id = sg.id
                    WHERE s.id = :id
                ", ['id' => $schedule_id]);

                $response['success'] = true;
                $response['message'] = $group_id ? 'Группа назначена на ячейку' : 'Группа удалена с ячейки';
                $response['data'] = $updated;
            }
        }

        // Проверка конфликтов для всех учеников
        elseif ($action === 'check_all_conflicts') {
            $class_id = intval($_POST['class_id'] ?? 0);
            $template_name = trim($_POST['template_name'] ?? '');

            if ($class_id <= 0 || empty($template_name)) {
                $response['message'] = 'Неверные параметры';
            } else {
                $subgroups = $db->fetchAll("
                    SELECT id FROM subgroups WHERE class_id = :class_id
                ", ['class_id' => $class_id]);

                $subgroup_ids = array_column($subgroups, 'id');

                if (empty($subgroup_ids)) {
                    $response['data'] = ['conflicts' => []];
                    $response['success'] = true;
                } else {
                    $placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));

                    $lessons = $db->fetchAll("
                        SELECT 
                            s.id AS schedule_id,
                            s.additional_info,
                            lt.day_of_week,
                            lt.lesson_number,
                            lt.start_time,
                            lt.end_time,
                            lt.description AS lesson_description,
                            sub.name AS subject_name,
                            r.name AS room_name,
                            sg.name AS subgroup_name,
                            c.class_number,
                            c.name AS class_name,
                            tsg.name AS group_name,
                            tsg.id AS group_id,
                            t.last_name AS teacher_last_name,
                            t.first_name AS teacher_first_name,
                            t.patronymic AS teacher_patronymic
                        FROM schedule s
                        JOIN lesson_templates lt ON s.template_id = lt.id
                        JOIN subgroups sg ON s.subgroup_id = sg.id
                        JOIN classes c ON sg.class_id = c.id
                        LEFT JOIN subjects sub ON s.subject_id = sub.id
                        LEFT JOIN rooms r ON s.room_id = r.id
                        LEFT JOIN student_groups tsg ON s.student_group_id = tsg.id
                        LEFT JOIN teachers t ON s.teacher_id = t.id
                        WHERE s.subgroup_id IN ($placeholders)
                        AND s.student_group_id IS NOT NULL
                        ORDER BY lt.day_of_week, lt.start_time, lt.lesson_order
                    ", $subgroup_ids);

                    $all_students = $db->fetchAll("
                        SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
                        FROM students s
                        WHERE s.class_id = :class_id
                        ORDER BY s.last_name, s.first_name
                    ", ['class_id' => $class_id]);

                    $student_groups = $db->fetchAll("
                        SELECT sgm.student_id, sgm.group_id, g.name AS group_name, g.class_id
                        FROM student_group_members sgm
                        JOIN student_groups g ON sgm.group_id = g.id
                        WHERE g.class_id = :class_id
                    ", ['class_id' => $class_id]);

                    $student_groups_map = [];
                    foreach ($student_groups as $sg) {
                        if (!isset($student_groups_map[$sg['student_id']])) {
                            $student_groups_map[$sg['student_id']] = [];
                        }
                        $student_groups_map[$sg['student_id']][] = [
                            'group_id' => $sg['group_id'],
                            'group_name' => $sg['group_name']
                        ];
                    }

                    $lessons_by_time = [];
                    foreach ($lessons as $lesson) {
                        $key = $lesson['day_of_week'] . '_' . $lesson['start_time'] . '-' . $lesson['end_time'];
                        if (!isset($lessons_by_time[$key])) {
                            $lessons_by_time[$key] = [
                                'day_of_week' => $lesson['day_of_week'],
                                'start_time' => $lesson['start_time'],
                                'end_time' => $lesson['end_time'],
                                'lessons' => []
                            ];
                        }
                        $lessons_by_time[$key]['lessons'][] = $lesson;
                    }

                    $conflicts = [];
                    foreach ($all_students as $student) {
                        $student_conflicts = [];
                        $student_groups = $student_groups_map[$student['id']] ?? [];

                        if (empty($student_groups)) {
                            continue;
                        }

                        foreach ($lessons_by_time as $time_key => $time_data) {
                            $student_lessons = [];
                            foreach ($time_data['lessons'] as $lesson) {
                                foreach ($student_groups as $sg) {
                                    if ($sg['group_id'] == $lesson['group_id']) {
                                        $student_lessons[] = $lesson;
                                        break;
                                    }
                                }
                            }

                            if (count($student_lessons) > 1) {
                                $student_conflicts[] = [
                                    'day_of_week' => $time_data['day_of_week'],
                                    'start_time' => $time_data['start_time'],
                                    'end_time' => $time_data['end_time'],
                                    'lessons' => $student_lessons
                                ];
                            }
                        }

                        if (!empty($student_conflicts)) {
                            $conflicts[] = [
                                'student' => $student,
                                'conflicts' => $student_conflicts
                            ];
                        }
                    }

                    $response['success'] = true;
                    $response['data'] = [
                        'conflicts' => $conflicts,
                        'total_students' => count($all_students),
                        'students_with_conflicts' => count($conflicts)
                    ];
                }
            }
        }

        // Удаление группы с ячейки
        elseif ($action === 'remove_group_from_cell') {
            $schedule_id = intval($_POST['schedule_id'] ?? 0);

            if ($schedule_id <= 0) {
                $response['message'] = 'Неверный ID записи';
            } else {
                $db->update('schedule', [
                    'student_group_id' => null
                ], 'id = :id', ['id' => $schedule_id]);

                $response['success'] = true;
                $response['message'] = 'Группа удалена с ячейки';
            }
        }

        // Получение учеников для выбора
        elseif ($action === 'get_students_for_group') {
            $class_id = intval($_POST['class_id'] ?? 0);
            $sql = "SELECT id, last_name, first_name, patronymic, class_number FROM students";
            $params = [];
            if ($class_id > 0) {
                $sql .= " WHERE class_id = :class_id";
                $params['class_id'] = $class_id;
            }
            $sql .= " ORDER BY last_name, first_name";

            $students = $db->fetchAll($sql, $params);
            $response['success'] = true;
            $response['data'] = $students;
        }

        // Создание ячейки
        elseif ($action === 'create_schedule_cell') {
            $lesson_id = intval($_POST['lesson_id'] ?? 0);
            $subgroup_id = intval($_POST['subgroup_id'] ?? 0);

            if ($lesson_id <= 0 || $subgroup_id <= 0) {
                $response['message'] = 'Неверные параметры';
            } else {
                $exists = $db->fetchOne(
                    "SELECT id FROM schedule WHERE template_id = :template_id AND subgroup_id = :subgroup_id",
                    ['template_id' => $lesson_id, 'subgroup_id' => $subgroup_id]
                );

                if ($exists) {
                    $response['success'] = true;
                    $response['data'] = ['id' => $exists['id']];
                } else {
                    $id = $db->insert('schedule', [
                        'template_id' => $lesson_id,
                        'subgroup_id' => $subgroup_id,
                        'teacher_id' => null,
                        'subject_id' => null,
                        'room_id' => null,
                        'student_group_id' => null,
                        'additional_info' => null
                    ]);
                    $response['success'] = true;
                    $response['data'] = ['id' => $id];
                }
            }
        }

        // Быстрое добавление предмета
        elseif ($action === 'quick_add_subject') {
            $name = trim($_POST['name'] ?? '');
            if (!empty($name)) {
                $db->insert('subjects', ['name' => $name]);
                $newSubject = $db->fetchOne("SELECT * FROM subjects WHERE name = :name", ['name' => $name]);
                $response['success'] = true;
                $response['message'] = 'Предмет "' . $name . '" успешно добавлен';
                $response['data'] = $newSubject;
            } else {
                $response['message'] = 'Введите название предмета';
            }
        }

        // Быстрое добавление кабинета
        elseif ($action === 'quick_add_room') {
            $name = trim($_POST['name'] ?? '');
            if (!empty($name)) {
                $db->insert('rooms', ['name' => $name]);
                $newRoom = $db->fetchOne("SELECT * FROM rooms WHERE name = :name", ['name' => $name]);
                $response['success'] = true;
                $response['message'] = 'Кабинет "' . $name . '" успешно добавлен';
                $response['data'] = $newRoom;
            } else {
                $response['message'] = 'Введите название кабинета';
            }
        }

        // Быстрое добавление учителя
        elseif ($action === 'quick_add_teacher') {
            $last_name = trim($_POST['last_name'] ?? '');
            $first_name = trim($_POST['first_name'] ?? '');
            $patronymic = trim($_POST['patronymic'] ?? '');

            if (empty($last_name) || empty($first_name)) {
                $response['message'] = 'Фамилия и имя обязательны для заполнения';
            } else {
                $db->insert('teachers', [
                    'last_name' => $last_name,
                    'first_name' => $first_name,
                    'patronymic' => $patronymic ?: null,
                    'main_room_id' => null,
                    'info' => null
                ]);
                $newTeacher = $db->fetchOne(
                    "SELECT * FROM teachers WHERE last_name = :last_name AND first_name = :first_name",
                    ['last_name' => $last_name, 'first_name' => $first_name]
                );
                $response['success'] = true;
                $response['message'] = 'Учитель "' . $last_name . ' ' . $first_name . '" успешно добавлен';
                $response['data'] = $newTeacher;
            }
        }

        // ============================================
// Потеряшки — ученики без уроков
// ============================================
        elseif ($action === 'find_lost_students') {
            $class_id = intval($_POST['class_id'] ?? 0);
            $template_name = trim($_POST['template_name'] ?? '');

            if ($class_id <= 0 || empty($template_name)) {
                $response['message'] = 'Неверные параметры';
            } else {
                // Все ученики класса
                $allStudents = $db->fetchAll("
            SELECT s.id, s.last_name, s.first_name, s.patronymic, s.class_number
            FROM students s
            WHERE s.class_id = :class_id
            ORDER BY s.last_name, s.first_name
        ", ['class_id' => $class_id]);

                // Все подгруппы класса
                $subgroups = $db->fetchAll("
            SELECT id FROM subgroups WHERE class_id = :class_id
        ", ['class_id' => $class_id]);
                $subgroup_ids = array_column($subgroups, 'id');

                // Все уроки выбранного шаблона для этого класса (по группам)
                $lesson_rows = [];
                if (!empty($subgroup_ids)) {
                    $sub_ph = implode(',', array_fill(0, count($subgroup_ids), '?'));

                    $lesson_rows = $db->fetchAll("
                SELECT
                    s.id            AS schedule_id,
                    s.student_group_id,
                    s.subgroup_id,
                    lt.day_of_week,
                    lt.start_time,
                    lt.end_time,
                    lt.lesson_number
                FROM schedule s
                JOIN lesson_templates lt ON s.template_id = lt.id
                JOIN subgroups sg ON s.subgroup_id = sg.id
                WHERE sg.class_id = ?
                  AND lt.name = ?
                  AND s.student_group_id IS NOT NULL
            ", array_merge([$class_id, $template_name]));
                }

                // Группы всех учеников класса
                $memberships = $db->fetchAll("
            SELECT sgm.student_id, sgm.group_id
            FROM student_group_members sgm
            JOIN student_groups g ON sgm.group_id = g.id
            WHERE g.class_id = :class_id
        ", ['class_id' => $class_id]);

                $studentGroups = [];
                foreach ($memberships as $m) {
                    $studentGroups[$m['student_id']][] = $m['group_id'];
                }

                // Индексируем уроки по group_id
                $lessonsByGroup = [];
                foreach ($lesson_rows as $row) {
                    $gid = $row['student_group_id'];
                    if (!isset($lessonsByGroup[$gid])) {
                        $lessonsByGroup[$gid] = [];
                    }
                    $lessonsByGroup[$gid][] = $row;
                }

                // Для каждого ученика считаем статистику
                $result = [];
                $lostStudents = [];

                foreach ($allStudents as $st) {
                    $groups = $studentGroups[$st['id']] ?? [];

                    // Уникальные уроки ученика (без дублей, если он в нескольких группах на одном уроке)
                    $lessonKeys = [];   // "day_start_end"
                    $lessonCount = 0;
                    $daysSet = [];      // дни недели, в которые у ученика есть уроки
                    $groupsWithLessons = [];

                    foreach ($groups as $gid) {
                        if (!isset($lessonsByGroup[$gid]))
                            continue;

                        $groupsWithLessons[] = $gid;
                        foreach ($lessonsByGroup[$gid] as $lesson) {
                            $key = $lesson['day_of_week'] . '_' . $lesson['start_time'] . '-' . $lesson['end_time'];
                            if (!isset($lessonKeys[$key])) {
                                $lessonKeys[$key] = true;
                                $lessonCount++;
                                $daysSet[(int) $lesson['day_of_week']] = true;
                            }
                        }
                    }

                    $entry = [
                        'id' => (int) $st['id'],
                        'name' => trim(($st['last_name'] ?? '') . ' ' . ($st['first_name'] ?? '') . ' ' . ($st['patronymic'] ?? '')),
                        'class_number' => $st['class_number'],
                        'groups_count' => count($groups),
                        'lesson_count' => $lessonCount,
                        'days_count' => count($daysSet),
                        'days_list' => array_keys($daysSet),
                        'is_lost' => $lessonCount === 0,
                    ];

                    $result[] = $entry;
                    if ($lessonCount === 0) {
                        $lostStudents[] = $entry;
                    }
                }

                // Сортировка: сначала потеряшки, потом по имени
                usort($result, function ($a, $b) {
                    if ($a['is_lost'] !== $b['is_lost'])
                        return $a['is_lost'] ? -1 : 1;
                    return strcmp($a['name'], $b['name']);
                });

                $response['success'] = true;
                $response['data'] = [
                    'students' => $result,
                    'lost_count' => count($lostStudents),
                    'total_count' => count($allStudents),
                    'lost_students' => $lostStudents,
                ];
            }
        }

        // Получение всех учителей, предметов, кабинетов
        elseif ($action === 'get_reference_data') {
            $teachers = $db->fetchAll("SELECT * FROM teachers ORDER BY last_name, first_name");
            $subjects = $db->fetchAll("SELECT * FROM subjects ORDER BY name");
            $rooms = $db->fetchAll("SELECT * FROM rooms ORDER BY name");

            $response['success'] = true;
            $response['data'] = [
                'teachers' => $teachers,
                'subjects' => $subjects,
                'rooms' => $rooms
            ];
        }

    } catch (PDOException $e) {
        $response['message'] = 'Ошибка базы данных: ' . $e->getMessage();
    }

    echo json_encode($response);
    exit;
}

// ============================================
// Получение данных для отображения
// ============================================

$all_teachers = $db->fetchAll("SELECT * FROM teachers ORDER BY last_name, first_name");
$all_subjects = $db->fetchAll("SELECT * FROM subjects ORDER BY name");
$all_rooms = $db->fetchAll("SELECT * FROM rooms ORDER BY name");

$last_settings = isset($_SESSION['schedule2_last']) ? $_SESSION['schedule2_last'] : null;
$view_class_id = $last_settings['class_id'] ?? 0;
$view_template = $last_settings['template'] ?? '';
$view_schedule_name = $last_settings['name'] ?? '';

$class_subgroups = [];
$schedule_data = [];
$template_lessons = [];
$day_names = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

if ($view_class_id > 0 && !empty($view_template)) {
    $class_subgroups = $db->fetchAll(
        "SELECT * FROM subgroups WHERE class_id = :class_id ORDER BY name",
        ['class_id' => $view_class_id]
    );

    $template_lessons = $db->fetchAll(
        "SELECT * FROM lesson_templates WHERE name = :name ORDER BY day_of_week, lesson_order",
        ['name' => $view_template]
    );

    if (!empty($class_subgroups) && !empty($template_lessons)) {
        $subgroup_ids = array_column($class_subgroups, 'id');
        $template_ids = array_column($template_lessons, 'id');

        $sub_placeholders = implode(',', array_fill(0, count($subgroup_ids), '?'));
        $temp_placeholders = implode(',', array_fill(0, count($template_ids), '?'));

        $schedule_data = $db->fetchAll("
            SELECT 
                s.*,
                t.last_name AS teacher_last_name,
                t.first_name AS teacher_first_name,
                t.patronymic AS teacher_patronymic,
                sub.name AS subject_name,
                r.name AS room_name,
                sg.name AS group_name,
                sg.class_id AS group_class_id,
                sg.id AS group_id
            FROM schedule s
            LEFT JOIN teachers t ON s.teacher_id = t.id
            LEFT JOIN subjects sub ON s.subject_id = sub.id
            LEFT JOIN rooms r ON s.room_id = r.id
            LEFT JOIN student_groups sg ON s.student_group_id = sg.id
            WHERE s.template_id IN ($temp_placeholders) 
            AND s.subgroup_id IN ($sub_placeholders)
        ", array_merge($template_ids, $subgroup_ids));

        $schedule_indexed = [];
        foreach ($schedule_data as $row) {
            $key = $row['template_id'] . '_' . $row['subgroup_id'];
            $schedule_indexed[$key] = $row;
        }
        $schedule_data = $schedule_indexed;
    }
}

function getTeacherFullName($teacher)
{
    $last = $teacher['last_name'] ?? '';
    $first = $teacher['first_name'] ?? '';
    $patronymic = $teacher['patronymic'] ?? '';

    $name = trim($last . ' ' . $first);
    if (!empty($patronymic)) {
        $name .= ' ' . $patronymic;
    }
    return $name ?: 'Неизвестный учитель';
}
?>
<!DOCTYPE html>
<html lang="ru">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Расписание 2 — Расписание 27</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        :root {
            --primary-color: #0d6efd;
            --sidebar-width: 250px;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f8f9fa;
        }

        .navbar-brand {
            font-weight: 700;
            font-size: 1.2rem;
        }

        .navbar-brand i {
            color: #0d6efd;
        }

        .sidebar {
            position: fixed;
            top: 56px;
            left: 0;
            bottom: 0;
            width: var(--sidebar-width);
            background: #fff;
            border-right: 1px solid #dee2e6;
            padding: 20px 0;
            overflow-y: auto;
            transition: transform 0.3s ease;
            z-index: 1000;
        }

        .sidebar .nav-link {
            color: #495057;
            padding: 10px 20px;
            border-radius: 0;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .sidebar .nav-link:hover {
            background-color: #e9ecef;
            color: var(--primary-color);
        }

        .sidebar .nav-link.active {
            background-color: var(--primary-color);
            color: #fff;
        }

        .sidebar .nav-link i {
            font-size: 1.2rem;
            width: 24px;
            text-align: center;
        }

        .main-content {
            margin-left: var(--sidebar-width);
            padding: 20px;
            margin-top: 56px;
            min-height: calc(100vh - 56px);
        }

        .schedule-grid {
            background: #fff;
            border-radius: 12px;
            overflow: auto;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
        }

        .schedule-grid table {
            min-width: 600px;
        }

        .schedule-grid th {
            background: #f8f9fa;
            font-weight: 600;
            font-size: 0.85rem;
            border-bottom: 2px solid #dee2e6;
            position: sticky;
            top: 0;
            z-index: 10;
        }

        .schedule-grid td {
            vertical-align: middle;
            min-width: 120px;
            padding: 4px;
        }

        .schedule-grid .cell-content {
            min-height: 60px;
            padding: 4px;
            cursor: pointer;
            border-radius: 4px;
            transition: all 0.2s;
            position: relative;
            user-select: none;
        }

        .schedule-grid .cell-content:hover {
            background: #f0f7ff;
        }

        .schedule-grid .cell-content.dragging {
            opacity: 0.5;
            transform: scale(0.95);
        }

        .schedule-grid .cell-content.drag-over {
            background: #cfe2ff !important;
            border: 2px dashed #0d6efd;
        }

        .schedule-grid .cell-content .teacher {
            font-weight: 500;
            font-size: 0.85rem;
        }

        .schedule-grid .cell-content .subject {
            font-weight: 600;
            font-size: 0.9rem;
        }

        .schedule-grid .cell-content .room {
            font-size: 0.8rem;
            color: #6c757d;
        }

        .schedule-grid .cell-content .empty {
            color: #dee2e6;
            font-size: 0.8rem;
        }

        .schedule-grid .cell-content .group-badge {
            position: absolute;
            top: 2px;
            right: 2px;
            font-size: 0.7rem;
            padding: 1px 4px;
            border-radius: 8px;
            background: #e3f2fd;
            color: #0d6efd;
            cursor: grab;
            z-index: 5;
            transition: all 0.2s;
            border: none;
            line-height: 1.4;
        }

        .schedule-grid .cell-content .group-badge:active {
            cursor: grabbing;
        }

        .schedule-grid .cell-content .group-badge.has-group {
            background: #d1e7dd;
            color: #0f5132;
            cursor: grab;
        }

        .schedule-grid .cell-content .group-badge.has-group:hover {
            background: #b7dfc9;
            transform: scale(1.05);
        }

        .schedule-grid .cell-content .group-badge .group-tooltip {
            display: none;
            position: absolute;
            bottom: 100%;
            right: 0;
            background: #fff;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            padding: 8px 12px;
            min-width: 200px;
            max-width: 300px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.12);
            z-index: 100;
            font-size: 0.75rem;
            color: #212529;
            text-align: left;
            font-weight: normal;
            cursor: default;
            pointer-events: none;
        }

        .schedule-grid .cell-content .group-badge.has-group:hover .group-tooltip {
            display: block;
        }

        .schedule-grid .cell-content .group-badge .group-tooltip .student-item {
            padding: 2px 0;
            border-bottom: 1px solid #f1f1f1;
        }

        .schedule-grid .cell-content .group-badge .group-tooltip .student-item:last-child {
            border-bottom: none;
        }

        .schedule-grid .cell-content .group-badge .group-tooltip .student-count {
            color: #6c757d;
            font-size: 0.7rem;
        }

        .schedule-grid .cell-content .drag-handle {
            position: absolute;
            bottom: 2px;
            right: 2px;
            font-size: 0.7rem;
            color: #adb5bd;
            cursor: grab;
            opacity: 0;
            transition: opacity 0.2s;
        }

        .schedule-grid .cell-content:hover .drag-handle {
            opacity: 1;
        }

        .schedule-grid .cell-content .drag-handle:active {
            cursor: grabbing;
        }

        .schedule-grid .row-header {
            font-weight: 600;
            font-size: 0.85rem;
            white-space: nowrap;
        }

        .schedule-grid .row-header .day {
            color: #0d6efd;
        }

        .schedule-grid .row-header .time {
            font-weight: normal;
            color: #6c757d;
            font-size: 0.75rem;
        }

        .schedule-grid .lunch-row td {
            background-color: #fff8e1 !important;
        }

        .schedule-grid .lunch-row .cell-content {
            background-color: #fff8e1 !important;
        }

        .schedule-grid .lunch-row .cell-content:hover {
            background-color: #fff3cd !important;
        }

        .filter-section {
            background: #fff;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
        }

        .subgroup-header {
            writing-mode: vertical-lr;
            text-orientation: mixed;
            transform: rotate(180deg);
            padding: 8px 4px !important;
            font-weight: 600;
            font-size: 0.85rem;
            min-width: 30px;
            max-width: 40px;
            white-space: nowrap;
        }

        .quick-actions {
            background: #fff;
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }

        .quick-actions .label {
            font-size: 0.8rem;
            color: #6c757d;
            font-weight: 500;
        }

        .quick-actions .btn {
            font-size: 0.8rem;
            padding: 4px 10px;
        }

        .group-tool-panel {
            background: #fff;
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 16px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
            border: 2px solid #e9ecef;
            transition: all 0.3s;
        }

        .group-tool-panel .panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .group-tool-panel .panel-header .title {
            font-weight: 600;
            font-size: 0.95rem;
        }

        .group-tool-panel .panel-header .title i {
            color: #0d6efd;
        }

        .group-tool-panel .panel-header .class-filter {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .group-tool-panel .panel-header .class-filter select {
            font-size: 0.8rem;
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #dee2e6;
        }

        .group-tool-panel .panel-header .panel-toggle {
            cursor: pointer;
            color: #6c757d;
            padding: 0 4px;
            font-size: 1.1rem;
        }

        .group-tool-panel .panel-header .panel-toggle:hover {
            color: #212529;
        }

        .group-tool-panel .selected-group {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 4px 12px;
            background: #e3f2fd;
            border-radius: 20px;
            font-size: 0.85rem;
        }

        .group-tool-panel .selected-group .group-name {
            font-weight: 500;
        }

        .group-tool-panel .selected-group .remove-group {
            cursor: pointer;
            color: #dc3545;
            padding: 0 4px;
        }

        .group-tool-panel .selected-group .remove-group:hover {
            color: #b02a37;
        }

        .group-tool-panel .group-list-container {
            max-height: 120px;
            overflow-y: auto;
            margin-top: 8px;
            padding-right: 4px;
            transition: max-height 0.3s ease;
        }

        .group-tool-panel .group-list-container.collapsed {
            max-height: 0;
            overflow: hidden;
            margin-top: 0;
        }

        .group-tool-panel .group-list-container::-webkit-scrollbar {
            width: 4px;
        }

        .group-tool-panel .group-list-container::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }

        .group-tool-panel .group-list-container::-webkit-scrollbar-thumb {
            background: #c1c7cd;
            border-radius: 4px;
        }

        .group-tool-panel .group-list-container::-webkit-scrollbar-thumb:hover {
            background: #a8aeb4;
        }

        .group-tool-panel .group-list {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            padding: 2px 0;
        }

        .group-tool-panel .group-list .group-item {
            padding: 4px 12px;
            border-radius: 16px;
            font-size: 0.8rem;
            cursor: grab;
            border: 2px solid #e9ecef;
            background: #fff;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
        }

        .group-tool-panel .group-list .group-item:hover {
            border-color: #0d6efd;
            background: #f0f7ff;
            transform: translateY(-1px);
        }

        .group-tool-panel .group-list .group-item:active {
            cursor: grabbing;
        }

        .group-tool-panel .group-list .group-item.active {
            border-color: #0d6efd;
            background: #0d6efd;
            color: #fff;
        }

        .group-tool-panel .group-list .group-item .badge {
            font-size: 0.6rem;
            padding: 1px 6px;
        }

        .group-tool-panel .no-groups {
            color: #6c757d;
            font-size: 0.85rem;
            padding: 8px 0;
        }

        .toast-container {
            position: fixed;
            top: 70px;
            right: 20px;
            z-index: 9999;
            max-width: 350px;
        }

        .toast-container .toast {
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.12);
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

        .toast-toggle {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.8rem;
            color: #6c757d;
            cursor: pointer;
            user-select: none;
        }

        .toast-toggle .form-switch {
            margin: 0;
        }

        .toast-toggle .form-check-input {
            width: 2rem;
            height: 1rem;
            margin: 0;
            cursor: pointer;
        }

        .drag-ghost {
            opacity: 0.8;
            transform: scale(0.95);
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.15);
            border: 2px solid #0d6efd;
            border-radius: 8px;
            padding: 8px;
            background: #fff;
            position: fixed;
            pointer-events: none;
            z-index: 9999;
            font-size: 0.85rem;
            max-width: 200px;
        }

        .drag-ghost .subject {
            font-weight: 600;
        }

        .drag-ghost .teacher {
            font-size: 0.8rem;
            color: #6c757d;
        }

        .quick-add-form {
            display: inline-flex;
            gap: 4px;
            align-items: center;
        }

        .quick-add-form input {
            width: 120px;
            font-size: 0.8rem;
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #dee2e6;
        }

        .quick-add-form input:focus {
            border-color: #0d6efd;
            outline: none;
            box-shadow: 0 0 0 2px rgba(13, 110, 253, 0.15);
        }

        .quick-add-form .btn {
            font-size: 0.75rem;
            padding: 4px 10px;
        }

        .cell-updating {
            opacity: 0.5;
            pointer-events: none;
            transition: opacity 0.2s;
        }

        .schedule-name {
            background: #fff;
            border-radius: 12px;
            padding: 12px 20px;
            margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .schedule-name .name {
            font-weight: 600;
            font-size: 1.1rem;
        }

        .schedule-name .info {
            font-size: 0.85rem;
            color: #6c757d;
        }

        .modal-cell-edit .form-label {
            font-size: 0.9rem;
            font-weight: 500;
        }

        .student-list {
            max-height: 300px;
            overflow-y: auto;
        }

        .student-list .form-check {
            padding: 4px 8px;
            border-radius: 4px;
            transition: background 0.2s;
        }

        .student-list .form-check:hover {
            background: #f8f9fa;
        }

        .student-list .form-check-input:checked+.form-check-label {
            font-weight: 600;
            color: #0d6efd;
        }

        .group-list-scroll {
            max-height: 300px;
            overflow-y: auto;
        }

        .group-list-scroll::-webkit-scrollbar {
            width: 6px;
        }

        .group-list-scroll::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }

        .group-list-scroll::-webkit-scrollbar-thumb {
            background: #c1c7cd;
            border-radius: 4px;
        }

        .group-list-scroll::-webkit-scrollbar-thumb:hover {
            background: #a8aeb4;
        }

        .group-students-list {
            max-height: 200px;
            overflow-y: auto;
        }

        .group-students-list::-webkit-scrollbar {
            width: 6px;
        }

        .group-students-list::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 4px;
        }

        .group-students-list::-webkit-scrollbar-thumb {
            background: #c1c7cd;
            border-radius: 4px;
        }

        .group-students-list::-webkit-scrollbar-thumb:hover {
            background: #a8aeb4;
        }

        .group-item-actions {
            display: flex;
            gap: 4px;
        }

        .group-item-actions .btn {
            font-size: 0.7rem;
            padding: 2px 6px;
        }

        .no-results {
            padding: 60px 20px;
        }

        .panel-toggle-icon {
            cursor: pointer;
            color: #6c757d;
            font-size: 1.1rem;
            transition: transform 0.3s;
        }

        .panel-toggle-icon:hover {
            color: #212529;
        }

        .panel-toggle-icon.rotated {
            transform: rotate(180deg);
        }

        .groups-modal-body {
            padding: 16px 20px;
        }

        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 8px;
        }

        .section-header .section-title {
            font-weight: 600;
            font-size: 0.95rem;
        }

        .section-header .section-toggle {
            cursor: pointer;
            color: #6c757d;
            font-size: 0.9rem;
        }

        .section-header .section-toggle:hover {
            color: #212529;
        }

        .collapsible-content {
            transition: all 0.3s ease;
            overflow: hidden;
        }

        .collapsible-content.collapsed {
            max-height: 0 !important;
            padding-top: 0 !important;
            padding-bottom: 0 !important;
            margin-bottom: 0 !important;
            opacity: 0;
        }

        .collapsible-content.expanded {
            max-height: 500px;
            opacity: 1;
        }

        .edit-group-modal .current-students-list {
            max-height: 200px;
            overflow-y: auto;
        }

        .edit-group-modal .student-list {
            max-height: 300px;
            overflow-y: auto;
        }

        /* Conflict modal */
        .conflict-item {
            border-left: 4px solid #dc3545;
            background: #fff;
            padding: 12px 16px;
            margin-bottom: 10px;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.06);
        }

        .conflict-item .conflict-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 8px;
        }

        .conflict-item .conflict-student {
            font-weight: 600;
            font-size: 1rem;
        }

        .conflict-item .conflict-time {
            font-size: 0.85rem;
            color: #dc3545;
        }

        .conflict-item .lesson-item {
            padding: 4px 8px;
            margin: 2px 0;
            background: #f8f9fa;
            border-radius: 4px;
            border-left: 3px solid #0d6efd;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 4px;
            font-size: 0.85rem;
        }

        .conflict-item .lesson-item.conflict-lesson {
            border-left-color: #dc3545;
            background: #fff5f5;
        }

        .conflict-item .lesson-item .lesson-info {
            flex: 1;
        }

        .conflict-item .lesson-item .lesson-actions {
            display: flex;
            gap: 4px;
        }

        .conflict-item .lesson-item .lesson-actions .btn {
            font-size: 0.7rem;
            padding: 2px 6px;
        }

        /* Стили для селектора расписаний */
        .schedule-selector {
            background: #fff;
            border-radius: 12px;
            padding: 12px 20px;
            margin-bottom: 16px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .schedule-selector select {
            flex: 1;
            min-width: 200px;
            padding: 6px 12px;
            border-radius: 6px;
            border: 1px solid #dee2e6;
            background: #fff;
        }

        .schedule-selector .btn {
            white-space: nowrap;
        }

        .schedule-selector .current-label {
            font-size: 0.85rem;
            color: #6c757d;
        }

        @media (max-width: 768px) {
            .sidebar {
                transform: translateX(-100%);
            }

            .sidebar.show {
                transform: translateX(0);
            }

            .main-content {
                margin-left: 0;
                padding: 15px;
            }

            .navbar-toggler {
                border: none;
                padding: 0.5rem;
            }

            .navbar-toggler:focus {
                box-shadow: none;
            }

            .schedule-grid {
                font-size: 0.8rem;
            }

            .schedule-grid .cell-content {
                min-height: 50px;
                padding: 2px;
            }

            .schedule-grid .cell-content .teacher,
            .schedule-grid .cell-content .subject {
                font-size: 0.75rem;
            }

            .subgroup-header {
                font-size: 0.7rem;
                padding: 4px 2px !important;
                min-width: 20px;
                max-width: 30px;
            }

            .quick-actions {
                flex-direction: column;
                align-items: stretch;
            }

            .quick-actions .d-flex {
                flex-wrap: wrap;
                gap: 4px;
            }

            .group-tool-panel .panel-header {
                flex-direction: column;
                align-items: stretch;
            }

            .group-tool-panel .panel-header .class-filter {
                justify-content: center;
            }

            .schedule-grid .cell-content .group-badge .group-tooltip {
                min-width: 150px;
                max-width: 200px;
                right: -10px;
                font-size: 0.65rem;
            }

            .quick-add-form input {
                width: 80px;
            }

            .quick-add-form .btn {
                font-size: 0.7rem;
                padding: 3px 6px;
            }

            .group-list-scroll {
                max-height: 200px;
            }

            .group-students-list {
                max-height: 150px;
            }

            .edit-group-modal .modal-dialog {
                margin: 10px;
            }

            .conflict-item .lesson-item {
                flex-direction: column;
                align-items: stretch;
            }

            .conflict-item .lesson-item .lesson-actions {
                margin-top: 4px;
                justify-content: flex-end;
            }

            .schedule-selector {
                flex-direction: column;
                align-items: stretch;
            }

            .schedule-selector select {
                min-width: 100%;
            }
        }

        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.4);
            z-index: 999;
        }

        .sidebar-overlay.show {
            display: block;
        }

        .fade-in {
            animation: fadeIn 0.3s ease;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .btn-create-schedule {
            padding: 12px 30px;
            font-weight: 600;
        }

        .sticky-top-area {
            position: sticky;
            top: 56px;
            /* высота navbar */
            z-index: 100;
            background: #f8f9fa;
            /* фон как у body, чтобы содержимое под ним не «просвечивало» */
            padding-top: 10px;
            padding-bottom: 10px;
            margin-bottom: 10px;

            /* Плавное залипание, если захотите добавить тень */
            transition: box-shadow 0.2s;
        }

        #editGroupNameInput {
            font-weight: 600;
        }

        #editGroupNameInput:focus {
            border-color: #0d6efd;
            box-shadow: 0 0 0 0.2rem rgba(13, 110, 253, 0.15);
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
                <span class="text-muted small d-none d-sm-inline">Расписание 2</span>
                <div class="toast-toggle d-flex align-items-center gap-2">
                    <span class="small">Уведомления</span>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="toastToggle" checked>
                    </div>
                </div>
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
        </nav>
    </div>

    <!-- Main Content -->
    <div class="main-content fade-in" id="mainContent">
        <div class="container-fluid">
            <div class="sticky-top-area">
                <!-- Header -->
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h4 class="mb-0"><i class="bi bi-table text-primary"></i> Расписание</h4>
                        <small class="text-muted">Новая версия расписания</small>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-primary btn-sm" data-bs-toggle="modal"
                            data-bs-target="#createScheduleModal">
                            <i class="bi bi-plus-circle"></i> Создать
                        </button>
                        <button class="btn btn-outline-danger btn-sm" id="checkConflictsBtn">
                            <i class="bi bi-exclamation-triangle"></i> Проверить конфликты
                        </button>
                        <button class="btn btn-outline-warning btn-sm" id="findLostBtn">
                            <i class="bi bi-person-x"></i> Потеряшки
                        </button>
                    </div>
                </div>

                <!-- Schedule Selector -->
                <div class="schedule-selector">
                    <span class="current-label"><i class="bi bi-list-ul"></i> Расписание:</span>
                    <select id="scheduleSelector" class="form-select form-select-sm">
                        <option value="0">-- Выберите расписание --</option>
                        <?php foreach ($savedSchedules as $schedule): ?>
                            <option value="<?= $schedule['id'] ?>" <?= ($view_schedule_name == $schedule['name'] && $view_class_id == $schedule['class_id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($schedule['name']) ?>
                                (<?= $schedule['class_number'] ?? '' ?> кл.,
                                <?= htmlspecialchars($schedule['template_name']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline-primary btn-sm" id="loadScheduleBtn">
                        <i class="bi bi-arrow-right"></i> Загрузить
                    </button>
                    <button class="btn btn-outline-danger btn-sm" id="deleteScheduleBtn">
                        <i class="bi bi-trash"></i> Удалить
                    </button>
                    <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal"
                        data-bs-target="#createScheduleModal" title="Создать новое расписание">
                        <i class="bi bi-plus-circle"></i>
                    </button>
                </div>

                <!-- Quick Actions -->
                <div class="quick-actions">
                    <span class="label"><i class="bi bi-plus-circle"></i> Быстрое добавление:</span>

                    <form class="quick-add-form" onsubmit="return quickAdd(this, 'quick_add_subject')">
                        <input type="text" name="name" placeholder="Предмет" class="form-control form-control-sm"
                            style="width: 100px;" required>
                        <button type="submit" class="btn btn-outline-primary btn-sm" title="Добавить предмет">
                            <i class="bi bi-book"></i>
                        </button>
                    </form>

                    <form class="quick-add-form" onsubmit="return quickAdd(this, 'quick_add_room')">
                        <input type="text" name="name" placeholder="Кабинет" class="form-control form-control-sm"
                            style="width: 80px;" required>
                        <button type="submit" class="btn btn-outline-success btn-sm" title="Добавить кабинет">
                            <i class="bi bi-door-closed"></i>
                        </button>
                    </form>

                    <form class="quick-add-form" onsubmit="return quickAddTeacher(this)">
                        <input type="text" name="last_name" placeholder="Фамилия" class="form-control form-control-sm"
                            style="width: 80px;" required>
                        <input type="text" name="first_name" placeholder="Имя" class="form-control form-control-sm"
                            style="width: 70px;" required>
                        <input type="text" name="patronymic" placeholder="Отчество" class="form-control form-control-sm"
                            style="width: 70px;">
                        <button type="submit" class="btn btn-outline-warning btn-sm" title="Добавить учителя">
                            <i class="bi bi-person-badge"></i>
                        </button>
                    </form>
                </div>

                <!-- Group Tool Panel -->
                <div class="group-tool-panel" id="groupToolPanel">
                    <div class="panel-header">
                        <div class="title">
                            <i class="bi bi-people"></i> Группы
                            <span class="text-muted small fw-normal ms-2">Перетащите группу на ячейку</span>
                        </div>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <div class="class-filter">
                                <select class="form-select form-select-sm" id="groupClassFilter" style="width: 130px;">
                                    <option value="0">Все классы</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= $class['class_number'] ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button class="btn btn-sm btn-outline-success" id="openCreateGroupBtn">
                                <i class="bi bi-plus-circle"></i> Добавить группу
                            </button>
                            <button class="btn btn-sm btn-outline-primary" id="openGroupsModalBtn">
                                <i class="bi bi-people"></i> Управление группами
                            </button>
                            <span class="panel-toggle-icon" id="groupPanelToggle" title="Свернуть/развернуть группы">
                                <i class="bi bi-chevron-up"></i>
                            </span>
                        </div>
                    </div>
                    <div class="group-list-container" id="groupListContainer">
                        <div class="group-list" id="groupList">
                            <div class="no-groups">Выберите класс для загрузки групп</div>
                        </div>
                    </div>
                </div>
            </div>
            <!-- Schedule Grid Container -->
            <div id="scheduleContainer">
                <?php if ($view_class_id > 0 && !empty($view_template) && !empty($class_subgroups) && !empty($template_lessons)): ?>
                <?php else: ?>
                    <div class="text-center no-results">
                        <i class="bi bi-table" style="font-size: 4rem; color: #dee2e6;"></i>
                        <h5 class="mt-3 text-muted">Выберите расписание для просмотра</h5>
                        <p class="text-muted small">Создайте новое расписание или выберите существующее из списка</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <!-- ============================================ -->
    <!-- Modal: Потеряшки -->
    <!-- ============================================ -->
    <div class="modal fade" id="lostModal" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title">
                        <i class="bi bi-person-x"></i> Потеряшки — ученики без уроков
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="lostResult">
                    <div class="text-center py-4">
                        <div class="spinner-border text-warning" role="status">
                            <span class="visually-hidden">Загрузка...</span>
                        </div>
                        <p class="mt-2 text-muted">Поиск потеряшек...</p>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                </div>
            </div>
        </div>
    </div>
    <!-- ============================================ -->
    <!-- Modal: Создать расписание -->
    <!-- ============================================ -->
    <div class="modal fade" id="createScheduleModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Создать расписание</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <form id="createScheduleForm">
                        <div class="mb-3">
                            <label for="scheduleName" class="form-label">Название расписания <span
                                    class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="scheduleName" name="name"
                                placeholder="Например: Расписание 8 класса" required>
                        </div>

                        <div class="mb-3">
                            <label for="scheduleClass" class="form-label">Класс <span
                                    class="text-danger">*</span></label>
                            <select class="form-select" id="scheduleClass" name="class_id" required>
                                <option value="">Выберите класс</option>
                                <?php foreach ($classes as $class): ?>
                                    <option value="<?= $class['id'] ?>">
                                        <?= $class['class_number'] ?> класс
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="scheduleTemplate" class="form-label">Шаблон уроков <span
                                    class="text-danger">*</span></label>
                            <select class="form-select" id="scheduleTemplate" name="template_name" required>
                                <option value="">Выберите шаблон</option>
                                <?php foreach ($templates as $template): ?>
                                    <option value="<?= htmlspecialchars($template['name']) ?>">
                                        <?= htmlspecialchars($template['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Подгруппы <span class="text-danger">*</span></label>
                            <div id="subgroupsContainer">
                                <p class="text-muted small">Сначала выберите класс</p>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="button" class="btn btn-primary" id="createScheduleBtn">
                        <i class="bi bi-plus-circle"></i> Создать
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Редактировать ячейку -->
    <!-- ============================================ -->
    <div class="modal fade modal-cell-edit" id="editCellModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать урок</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <form id="editCellForm">
                        <input type="hidden" name="action" value="update_cell">
                        <input type="hidden" name="schedule_id" id="editScheduleId">
                        <input type="hidden" name="student_group_id" id="editGroupId">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="editTeacher" class="form-label">Учитель</label>
                                <select class="form-select" id="editTeacher" name="teacher_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($all_teachers as $teacher): ?>
                                        <option value="<?= $teacher['id'] ?>">
                                            <?= htmlspecialchars(getTeacherFullName($teacher)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text text-muted small" id="teacherAutoInfo" style="display: none;">
                                    <i class="bi bi-info-circle"></i>
                                    <span id="autoRoomInfo"></span>
                                    <span id="autoSubjectInfo"></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label for="editSubject" class="form-label">Предмет</label>
                                <select class="form-select" id="editSubject" name="subject_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($all_subjects as $subject): ?>
                                        <option value="<?= $subject['id'] ?>">
                                            <?= htmlspecialchars($subject['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-6">
                                <label for="editRoom" class="form-label">Кабинет</label>
                                <select class="form-select" id="editRoom" name="room_id">
                                    <option value="">Не выбран</option>
                                    <?php foreach ($all_rooms as $room): ?>
                                        <option value="<?= $room['id'] ?>">
                                            <?= htmlspecialchars($room['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="editAdditional" class="form-label">Дополнительная информация</label>
                                <input type="text" class="form-control" id="editAdditional" name="additional_info"
                                    placeholder="Например: Сдвоенный урок">
                            </div>
                        </div>

                        <div class="mt-3 text-muted small">
                            <i class="bi bi-info-circle"></i>
                            <span id="cellInfo">Урок: -</span>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-danger" id="clearCellBtn">
                        <i class="bi bi-eraser"></i> Очистить
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="button" class="btn btn-warning" id="saveCellBtn">Сохранить</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Управление группами -->
    <!-- ============================================ -->
    <div class="modal fade" id="groupsModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-people text-primary"></i> Управление группами</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body groups-modal-body">
                    <div class="mb-3">
                        <label class="form-label">Класс</label>
                        <select class="form-select" id="groupsClassFilter">
                            <option value="0">Выберите класс</option>
                            <?php foreach ($classes as $class): ?>
                                <option value="<?= $class['id'] ?>">
                                    <?= $class['class_number'] ?> класс
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <div class="section-header">
                            <span class="section-title"><i class="bi bi-list-ul"></i> Группы</span>
                            <span class="section-toggle" id="groupsSectionToggle">
                                <i class="bi bi-chevron-up"></i>
                            </span>
                        </div>
                        <div class="collapsible-content expanded" id="groupsSectionContent">
                            <div class="group-list-scroll" id="groupsListContainer">
                                <div id="groupsList">
                                    <p class="text-muted small">Выберите класс</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3" id="groupMembersPanel" style="display: none;">
                        <div class="section-header">
                            <span class="section-title"><i class="bi bi-people"></i> Участники группы</span>
                            <span class="section-toggle" id="membersSectionToggle">
                                <i class="bi bi-chevron-up"></i>
                            </span>
                        </div>
                        <div class="collapsible-content expanded" id="membersSectionContent">
                            <div id="selectedGroupNameDisplay" class="text-muted small mb-2"></div>
                            <div class="group-students-list" id="groupMembersList">
                                <p class="text-muted small">Нет участников</p>
                            </div>
                        </div>
                    </div>

                    <hr>

                    <div class="mb-3">
                        <button class="btn btn-success" id="showCreateGroupBtn">
                            <i class="bi bi-plus-circle"></i> Создать группу
                        </button>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Редактировать группу -->
    <!-- ============================================ -->
    <div class="modal fade edit-group-modal" id="editGroupModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-pencil text-warning"></i> Редактировать группу</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="editGroupId" value="">
                    <input type="hidden" id="editGroupClassId" value="">

                    <div class="mb-3">
                        <label for="editGroupNameInput" class="form-label small fw-semibold text-muted">
                            <i class="bi bi-tag"></i> Название группы
                        </label>
                        <input type="text" class="form-control form-control-lg" id="editGroupNameInput"
                            placeholder="Введите название группы" maxlength="100">
                        <small class="text-muted d-block mt-1">
                            <span id="editGroupClassDisplay">Класс: -</span>
                            <span class="ms-3">
                                <i class="bi bi-people"></i>
                                <span id="editGroupStudentCount">0 учеников</span>
                            </span>
                        </small>
                    </div>

                    <hr>

                    <div class="mb-3">
                        <label class="form-label">Текущие участники группы</label>
                        <div class="current-students-list" id="editGroupCurrentStudents">
                            <p class="text-muted small">Загрузка...</p>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Выберите учеников для добавления</label>
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <select class="form-select" id="editGroupFilterClass">
                                    <option value="0">Все классы</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= $class['class_number'] ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <button class="btn btn-success btn-sm w-100" id="editGroupUpdateBtn">
                                    <i class="bi bi-save"></i> Обновить группу
                                </button>
                            </div>
                        </div>
                        <div class="student-list" id="editGroupStudentList">
                            <p class="text-muted small">Выберите класс для загрузки учеников</p>
                        </div>
                        <small class="text-muted">Отметьте учеников для добавления в группу</small>
                    </div>

                    <hr>

                    <div class="d-flex gap-2">
                        <button class="btn btn-danger" id="editGroupDeleteBtn">
                            <i class="bi bi-trash"></i> Удалить группу полностью
                        </button>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Создать группу -->
    <!-- ============================================ -->
    <div class="modal fade" id="createGroupModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-plus-circle text-success"></i> Создать группу</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <form id="createGroupForm">
                        <div class="mb-3">
                            <label for="newGroupName" class="form-label">Название группы <span
                                    class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="newGroupName" name="group_name"
                                placeholder="Введите название группы" required>
                        </div>

                        <div class="mb-3">
                            <label for="newGroupClass" class="form-label">Класс <span
                                    class="text-danger">*</span></label>
                            <select class="form-select" id="newGroupClass" name="class_id" required>
                                <option value="">Выберите класс</option>
                                <?php foreach ($classes as $class): ?>
                                    <option value="<?= $class['id'] ?>">
                                        <?= $class['class_number'] ?> класс
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Ученики</label>
                            <div class="mb-2">
                                <select class="form-select" id="newGroupFilterClass">
                                    <option value="0">Все классы</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>">
                                            <?= $class['class_number'] ?> класс
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div id="newGroupStudentsList" class="student-list">
                                <p class="text-muted small">Выберите класс для загрузки учеников</p>
                            </div>
                            <small class="text-muted">Выберите учеников для добавления в группу</small>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="button" class="btn btn-success" id="createGroupBtn">
                        <i class="bi bi-plus-circle"></i> Создать
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================ -->
    <!-- Modal: Проверка конфликтов -->
    <!-- ============================================ -->
    <div class="modal fade" id="conflictModal" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-exclamation-triangle text-danger"></i> Конфликты в
                        расписании</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="conflictResult">
                    <div class="text-center py-4">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Загрузка...</span>
                        </div>
                        <p class="mt-2 text-muted">Проверка конфликтов...</p>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function () {
            'use strict';

            // ============ State ============
            const state = {
                toastEnabled: true,
                selectedGroupId: null,
                selectedGroupName: null,
                currentSchedule: null,
                currentCell: null,
                currentScheduleId: null,
                lastTeacherId: '',
                lastSubjectId: '',
                lastRoomId: '',
                groupPanelCollapsed: false,
                groupsSectionCollapsed: false,
                membersSectionCollapsed: false,
                groupsCache: {},
                currentScheduleName: null
            };

            // ============ Toast System ============
            function showToast(message, type) {
                if (!state.toastEnabled) return;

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

                toastElement.addEventListener('hidden.bs.toast', function () {
                    this.remove();
                });
            }

            // ============ Toast Toggle ============
            document.getElementById('toastToggle').addEventListener('change', function () {
                state.toastEnabled = this.checked;
                localStorage.setItem('schedule2_toast_enabled', state.toastEnabled);
            });

            const savedToast = localStorage.getItem('schedule2_toast_enabled');
            if (savedToast !== null) {
                state.toastEnabled = savedToast === 'true';
                document.getElementById('toastToggle').checked = state.toastEnabled;
            }

            // ============ Panel Toggles ============
            document.getElementById('groupPanelToggle').addEventListener('click', function () {
                const container = document.getElementById('groupListContainer');
                const icon = this.querySelector('i');
                state.groupPanelCollapsed = !state.groupPanelCollapsed;
                if (state.groupPanelCollapsed) {
                    container.classList.add('collapsed');
                    icon.className = 'bi bi-chevron-down';
                } else {
                    container.classList.remove('collapsed');
                    icon.className = 'bi bi-chevron-up';
                }
                localStorage.setItem('schedule2_group_panel_collapsed', state.groupPanelCollapsed);
            });

            const savedPanelState = localStorage.getItem('schedule2_group_panel_collapsed');
            if (savedPanelState === 'true') {
                state.groupPanelCollapsed = true;
                document.getElementById('groupListContainer').classList.add('collapsed');
                document.querySelector('#groupPanelToggle i').className = 'bi bi-chevron-down';
            }

            document.getElementById('groupsSectionToggle').addEventListener('click', function () {
                const content = document.getElementById('groupsSectionContent');
                const icon = this.querySelector('i');
                state.groupsSectionCollapsed = !state.groupsSectionCollapsed;
                if (state.groupsSectionCollapsed) {
                    content.classList.remove('expanded');
                    content.classList.add('collapsed');
                    icon.className = 'bi bi-chevron-down';
                } else {
                    content.classList.remove('collapsed');
                    content.classList.add('expanded');
                    icon.className = 'bi bi-chevron-up';
                }
            });

            document.getElementById('membersSectionToggle').addEventListener('click', function () {
                const content = document.getElementById('membersSectionContent');
                const icon = this.querySelector('i');
                state.membersSectionCollapsed = !state.membersSectionCollapsed;
                if (state.membersSectionCollapsed) {
                    content.classList.remove('expanded');
                    content.classList.add('collapsed');
                    icon.className = 'bi bi-chevron-down';
                } else {
                    content.classList.remove('collapsed');
                    content.classList.add('expanded');
                    icon.className = 'bi bi-chevron-up';
                }
            });

            // ============ AJAX ============
            function ajaxRequest(data, callback) {
                data.append('ajax', '1');

                fetch(window.location.href, {
                    method: 'POST',
                    body: data
                })
                    .then(function (response) { return response.json(); })
                    .then(function (result) {
                        if (result.success) {
                            if (result.message) {
                                showToast(result.message, 'success');
                            }
                        } else {
                            showToast(result.message || 'Произошла ошибка', 'danger');
                        }
                        if (callback) callback(result);
                    })
                    .catch(function (error) {
                        showToast('Ошибка соединения: ' + error.message, 'danger');
                        console.error(error);
                    });
            }

            // ============ Quick Add ============
            window.quickAdd = function (form, action) {
                const formData = new FormData(form);
                formData.append('action', action);

                const input = form.querySelector('input[name="name"]');
                if (!input.value.trim()) {
                    showToast('Введите название', 'warning');
                    return false;
                }

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        loadReferenceData();
                        input.value = '';
                    }
                });

                return false;
            };

            window.quickAddTeacher = function (form) {
                const lastName = form.querySelector('input[name="last_name"]');
                const firstName = form.querySelector('input[name="first_name"]');
                if (!lastName.value.trim() || !firstName.value.trim()) {
                    showToast('Фамилия и имя обязательны', 'warning');
                    return false;
                }

                const formData = new FormData(form);
                formData.append('action', 'quick_add_teacher');

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        loadReferenceData();
                        lastName.value = '';
                        firstName.value = '';
                        form.querySelector('input[name="patronymic"]').value = '';
                    }
                });

                return false;
            };

            // ============ Load Reference Data ============
            function loadReferenceData() {
                const formData = new FormData();
                formData.append('action', 'get_reference_data');

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        updateSelectOptions('editTeacher', result.data.teachers, function (item) {
                            return item.last_name + ' ' + item.first_name + (item.patronymic ? ' ' + item.patronymic : '');
                        });
                        updateSelectOptions('editSubject', result.data.subjects, 'name');
                        updateSelectOptions('editRoom', result.data.rooms, 'name');
                    }
                });
            }

            function updateSelectOptions(selectId, data, labelFn) {
                const select = document.getElementById(selectId);
                if (!select) return;

                const currentValue = select.value;
                const firstOption = select.options[0];
                select.innerHTML = '';
                select.appendChild(firstOption);

                data.forEach(function (item) {
                    const option = document.createElement('option');
                    option.value = item.id;
                    if (typeof labelFn === 'function') {
                        option.textContent = labelFn(item);
                    } else {
                        option.textContent = item[labelFn];
                    }
                    select.appendChild(option);
                });

                if (currentValue) {
                    select.value = currentValue;
                }
            }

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

            document.querySelectorAll('.sidebar .nav-link').forEach(function (link) {
                link.addEventListener('click', function () {
                    if (window.innerWidth < 768) {
                        closeMenu();
                    }
                });
            });

            window.addEventListener('resize', function () {
                if (window.innerWidth >= 768) {
                    closeMenu();
                }
            });

            // ============ Load Subgroups for Create Schedule ============
            const scheduleClass = document.getElementById('scheduleClass');
            const subgroupsContainer = document.getElementById('subgroupsContainer');

            if (scheduleClass) {
                scheduleClass.addEventListener('change', function () {
                    const classId = this.value;
                    if (classId) {
                        fetch('api/get_subgroups.php?class_id=' + classId)
                            .then(function (response) { return response.json(); })
                            .then(function (data) {
                                if (data.error) {
                                    subgroupsContainer.innerHTML = '<p class="text-danger small">' + data.error + '</p>';
                                    return;
                                }
                                if (data.length === 0) {
                                    subgroupsContainer.innerHTML = '<p class="text-warning small">Нет подгрупп для этого класса</p>';
                                    return;
                                }
                                let html = '';
                                data.forEach(function (subgroup) {
                                    html += '<div class="form-check">';
                                    html += '<input class="form-check-input" type="checkbox" name="subgroups[]" value="' + subgroup.id + '" id="subgroup_' + subgroup.id + '">';
                                    html += '<label class="form-check-label" for="subgroup_' + subgroup.id + '">' + subgroup.name + '</label>';
                                    html += '</div>';
                                });
                                subgroupsContainer.innerHTML = html;
                            })
                            .catch(function () {
                                subgroupsContainer.innerHTML = '<p class="text-danger small">Ошибка загрузки подгрупп</p>';
                            });
                    } else {
                        subgroupsContainer.innerHTML = '<p class="text-muted small">Сначала выберите класс</p>';
                    }
                });
            }

            // ============ Create Schedule ============
            document.getElementById('createScheduleBtn').addEventListener('click', function () {
                const name = document.getElementById('scheduleName').value.trim();
                const classId = document.getElementById('scheduleClass').value;
                const templateName = document.getElementById('scheduleTemplate').value;

                const selectedSubgroups = [];
                document.querySelectorAll('#subgroupsContainer input[type="checkbox"]:checked').forEach(function (cb) {
                    selectedSubgroups.push(cb.value);
                });

                if (!name) {
                    showToast('Введите название расписания', 'warning');
                    return;
                }
                if (!classId) {
                    showToast('Выберите класс', 'warning');
                    return;
                }
                if (!templateName) {
                    showToast('Выберите шаблон', 'warning');
                    return;
                }
                if (selectedSubgroups.length === 0) {
                    showToast('Выберите хотя бы одну подгруппу', 'warning');
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'create_schedule');
                formData.append('name', name);
                formData.append('class_id', classId);
                formData.append('template_name', templateName);
                formData.append('subgroups', JSON.stringify(selectedSubgroups));

                ajaxRequest(formData, function (result) {
                    if (result.success) {
                        const modal = bootstrap.Modal.getInstance(document.getElementById('createScheduleModal'));
                        if (modal) modal.hide();

                        // Обновляем список расписаний
                        loadSavedSchedules(function () {
                            // Выбираем созданное расписание
                            if (result.data && result.data.schedule_id) {
                                document.getElementById('scheduleSelector').value = result.data.schedule_id;
                                loadScheduleById(result.data.schedule_id);
                            }
                        });
                    }
                });
            });

            // ============ Load Saved Schedules ============
            function loadSavedSchedules(callback) {
                const formData = new FormData();
                formData.append('action', 'get_saved_schedules');

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        const select = document.getElementById('scheduleSelector');
                        const currentValue = select.value;
                        select.innerHTML = '<option value="0">-- Выберите расписание --</option>';
                        result.data.forEach(function (schedule) {
                            const option = document.createElement('option');
                            option.value = schedule.id;
                            option.textContent = schedule.name + ' (' + (schedule.class_number || '') + ' кл., ' + schedule.template_name + ')';
                            select.appendChild(option);
                        });
                        if (currentValue && currentValue !== '0') {
                            select.value = currentValue;
                        }
                        if (callback) callback();
                    }
                });
            }

            // ============ Load Schedule by ID ============
            function loadScheduleById(scheduleId) {
                if (!scheduleId || scheduleId === '0') {
                    showToast('Выберите расписание', 'warning');
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'load_schedule_by_id');
                formData.append('schedule_id', scheduleId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        state.currentScheduleName = result.data.name;
                        loadScheduleData(result.data.class_id, result.data.template_name);
                    }
                });
            }

            // ============ Load Schedule Data ============
            function loadScheduleData(classId, templateName) {
                const formData = new FormData();
                formData.append('action', 'get_schedule');
                formData.append('class_id', classId);
                formData.append('template_name', templateName);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        renderSchedule(result.data);
                        localStorage.setItem('schedule2_class_id', classId);
                        localStorage.setItem('schedule2_template', templateName);
                    }
                });
            }

            // ============ Schedule Selector ============
            document.getElementById('loadScheduleBtn').addEventListener('click', function () {
                const selectedId = document.getElementById('scheduleSelector').value;
                loadScheduleById(selectedId);
            });

            // ============ Delete Schedule ============
            document.getElementById('deleteScheduleBtn').addEventListener('click', function () {
                const selectedId = document.getElementById('scheduleSelector').value;
                if (!selectedId || selectedId === '0') {
                    showToast('Выберите расписание для удаления', 'warning');
                    return;
                }

                const selectedOption = document.querySelector('#scheduleSelector option[value="' + selectedId + '"]');
                const scheduleName = selectedOption ? selectedOption.textContent : '';

                if (!confirm('Удалить расписание "' + scheduleName + '"?\n\nВсе связанные записи будут удалены без возможности восстановления.')) return;

                const formData = new FormData();
                formData.append('action', 'delete_schedule');
                formData.append('schedule_id', selectedId);

                ajaxRequest(formData, function (result) {
                    if (result.success) {
                        loadSavedSchedules(function () {
                            document.getElementById('scheduleSelector').value = '0';
                            document.getElementById('scheduleContainer').innerHTML = `
                                <div class="text-center no-results">
                                    <i class="bi bi-table" style="font-size: 4rem; color: #dee2e6;"></i>
                                    <h5 class="mt-3 text-muted">Выберите расписание для просмотра</h5>
                                    <p class="text-muted small">Создайте новое расписание или выберите существующее из списка</p>
                                </div>
                            `;
                            // Очищаем сессию
                            localStorage.removeItem('schedule2_class_id');
                            localStorage.removeItem('schedule2_template');
                            showToast('Расписание удалено', 'success');
                        });
                    }
                });
            });

            // ============ Render Schedule ============
            function renderSchedule(data) {
                const container = document.getElementById('scheduleContainer');
                const subgroups = data.subgroups;
                const lessons = data.lessons;
                const schedule = data.schedule;
                const dayNames = data.day_names;

                if (!subgroups || subgroups.length === 0 || !lessons || lessons.length === 0) {
                    container.innerHTML = `
                        <div class="text-center no-results">
                            <i class="bi bi-table" style="font-size: 4rem; color: #dee2e6;"></i>
                            <h5 class="mt-3 text-muted">Нет данных для отображения</h5>
                            <p class="text-muted small">Создайте расписание или выберите другие параметры</p>
                        </div>
                    `;
                    return;
                }

                let html = `
                    <div class="schedule-grid">
                        <div class="table-responsive">
                            <table class="table table-bordered mb-0" id="scheduleTable">
                                <thead>
                                    <tr>
                                        <th style="min-width: 120px; position: sticky; left: 0; z-index: 11; background: #f8f9fa;">
                                            Урок
                                        </th>
                                `;

                subgroups.forEach(function (subgroup) {
                    html += `<th class="text-center" style="min-width: 80px;">
                                <div class="subgroup-header">${subgroup.name}</div>
                             </th>`;
                });

                html += `
                                    </tr>
                                </thead>
                                <tbody>
                `;

                let current_day = 0;
                lessons.forEach(function (lesson) {
                    const isLunch = lesson.lesson_number.indexOf('Обед') !== -1 || (lesson.description && lesson.description.indexOf('Обед') !== -1);
                    const rowClass = isLunch ? 'lunch-row' : '';
                    const dayChanged = current_day !== lesson.day_of_week;
                    current_day = lesson.day_of_week;

                    html += `<tr class="${rowClass}" data-lesson-id="${lesson.id}">
                                <td style="position: sticky; left: 0; background: #fff; z-index: 5;" class="row-header">
                                    ${dayChanged ? `<span class="day">${dayNames[lesson.day_of_week]}</span>` : ''}
                                    <br>
                                    <span class="time">
                                        ${lesson.lesson_number}
                                        (${lesson.start_time.substring(0, 5)}-${lesson.end_time.substring(0, 5)})
                                    </span>
                                    ${lesson.description ? `<br><span class="badge bg-info text-dark" style="font-size: 0.6rem;">${lesson.description}</span>` : ''}
                                </td>
                    `;

                    subgroups.forEach(function (subgroup) {
                        const key = lesson.id + '_' + subgroup.id;
                        const cell = schedule[key] || null;
                        const hasData = cell && (cell.teacher_id || cell.subject_id || cell.room_id || cell.student_group_id);

                        html += `
                            <td class="text-center align-middle" data-subgroup-id="${subgroup.id}">
                                <div class="cell-content" 
                                     data-schedule-id="${cell ? cell.id : ''}"
                                     data-lesson-id="${lesson.id}"
                                     data-subgroup-id="${subgroup.id}"
                                     data-teacher-id="${cell && cell.teacher_id ? cell.teacher_id : ''}"
                                     data-subject-id="${cell && cell.subject_id ? cell.subject_id : ''}"
                                     data-room-id="${cell && cell.room_id ? cell.room_id : ''}"
                                     data-group-id="${cell && cell.student_group_id ? cell.student_group_id : ''}"
                                     data-group-name="${cell && cell.group_name ? cell.group_name : ''}"
                                     data-additional="${cell && cell.additional_info ? cell.additional_info : ''}"
                                     draggable="${hasData ? 'true' : 'false'}"
                                     onclick="openEditModal(this)">
                        `;

                        if (hasData) {
                            if (cell.subject_name) {
                                html += `<div class="subject">${cell.subject_name}</div>`;
                            }
                            if (cell.teacher_id) {
                                const teacherName = (cell.teacher_last_name || '') + ' ' + (cell.teacher_first_name || '');
                                html += `<div class="teacher">${teacherName}</div>`;
                            }
                            if (cell.room_name) {
                                html += `<div class="room"><i class="bi bi-door-closed"></i> ${cell.room_name}</div>`;
                            }
                            if (cell.additional_info) {
                                html += `<div class="small text-muted"><i class="bi bi-info-circle"></i> ${cell.additional_info}</div>`;
                            }
                            if (cell.student_group_id && cell.group_name) {
                                const tooltipData = getGroupTooltipData(cell.student_group_id);
                                html += `
                                    <div class="group-badge has-group" 
                                         data-group-id="${cell.student_group_id}"
                                         data-group-name="${cell.group_name}"
                                         data-schedule-id="${cell.id}"
                                         title="Перетащите для копирования группы | Двойной клик для редактирования"
                                         draggable="true"
                                         onclick="event.stopPropagation();"
                                         ondblclick="event.stopPropagation(); openEditGroupModalFromBadge(this)"
                                         ondragstart="event.stopPropagation(); onGroupDragStart(event, this)"
                                         ondragend="event.stopPropagation(); onGroupDragEnd(event)">
                                        <i class="bi bi-people"></i> ${cell.group_name}
                                        <div class="group-tooltip" id="tooltip_${cell.id}">
                                            ${tooltipData || '<div class="fw-bold">' + cell.group_name + '</div><div class="student-count mt-1">Загрузка...</div>'}
                                        </div>
                                    </div>
                                `;
                            } else {
                                html += `<div class="group-badge" title="Группа не назначена" onclick="event.stopPropagation();">
                                            <i class="bi bi-people"></i>
                                        </div>`;
                            }
                            html += `<div class="drag-handle" title="Перетащите для копирования">
                                        <i class="bi bi-arrows-move"></i>
                                     </div>`;
                        } else {
                            html += `<span class="empty"><i class="bi bi-plus-circle"></i> Назначить</span>
                                     <div class="group-badge" title="Группа не назначена" onclick="event.stopPropagation();">
                                         <i class="bi bi-people"></i>
                                     </div>`;
                        }

                        html += `
                                </div>
                            </td>
                        `;
                    });

                    html += `</tr>`;
                });

                html += `
                                </tbody>
                            </table>
                        </div>
                    </div>
                `;

                container.innerHTML = html;
                state.currentSchedule = data;
            }

            // ============ Загрузка всех групп в кеш ============
            function loadAllGroupsToCache() {
                const cached = localStorage.getItem('schedule2_groups_cache');
                if (cached) {
                    try {
                        const data = JSON.parse(cached);
                        if (data.timestamp && (Date.now() - data.timestamp) < 300000) {
                            state.groupsCache = data.groups || {};
                            updateAllGroupDisplays();
                            return;
                        }
                    } catch (e) { }
                }

                const formData = new FormData();
                formData.append('action', 'get_all_groups');

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        const cache = {};
                        result.data.forEach(function (group) {
                            cache[group.id] = group;
                        });
                        state.groupsCache = cache;

                        localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                            timestamp: Date.now(),
                            groups: cache
                        }));

                        updateAllGroupDisplays();
                    }
                });
            }

            function getGroupData(groupId) {
                const g = state.groupsCache[groupId];
                if (!g) return null;
                // Если students не загружены (undefined или null) — считаем, что данных нет
                if (g.students === undefined || g.students === null) return null;
                return g;
            }

            function getGroupTooltipData(groupId) {
                const group = getGroupData(groupId);
                if (!group) return null;

                const students = group.students || [];
                let html = `<div class="fw-bold">${group.name}</div>`;
                html += `<div class="student-count mt-1">${students.length} учеников</div>`;
                if (students.length > 0) {
                    html += `<div class="mt-1">`;
                    students.slice(0, 5).forEach(function (s) {
                        html += `<div class="student-item">${s.last_name} ${s.first_name}</div>`;
                    });
                    if (students.length > 5) {
                        html += `<div class="text-muted small">и ещё ${students.length - 5}...</div>`;
                    }
                    html += `</div>`;
                }
                return html;
            }

            function updateAllGroupDisplays() {
                document.querySelectorAll('.group-badge.has-group').forEach(function (el) {
                    const groupId = parseInt(el.getAttribute('data-group-id'));
                    if (!groupId) return;

                    // Обновляем текст бейджа (если имя группы изменилось)
                    const groupData = state.groupsCache[groupId];
                    if (groupData && groupData.name) {
                        // Обновляем текст, сохраняя иконку
                        const icon = el.querySelector('i');
                        const iconHtml = icon ? icon.outerHTML : '<i class="bi bi-people"></i>';
                        el.innerHTML = iconHtml + ' ' + escapeHtml(groupData.name);
                        el.setAttribute('data-group-name', groupData.name);
                    }

                    // Обновляем tooltip
                    const tooltipData = getGroupTooltipData(groupId);
                    const scheduleId = el.getAttribute('data-schedule-id');
                    if (scheduleId) {
                        const tooltip = document.getElementById('tooltip_' + scheduleId);
                        if (tooltip && tooltipData) {
                            tooltip.innerHTML = tooltipData;
                        }
                    }
                });

                const classId = document.getElementById('groupClassFilter').value;
                if (classId && classId !== '0') {
                    loadGroupsForPanel(classId);
                }

                const gmClassId = document.getElementById('groupsClassFilter').value;
                if (gmClassId && gmClassId !== '0') {
                    loadGroupsForManager(gmClassId);
                }
            }

            // ============ Edit Cell Modal ============
            const editModal = document.getElementById('editCellModal');

            window.openEditModal = function (element) {
                if (element.tagName !== 'DIV' || !element.classList.contains('cell-content')) {
                    const parent = element.closest('.cell-content');
                    if (parent) {
                        element = parent;
                    } else {
                        return;
                    }
                }

                state.currentCell = element;
                state.currentScheduleId = element.getAttribute('data-schedule-id');

                const lessonId = element.getAttribute('data-lesson-id');
                const subgroupId = element.getAttribute('data-subgroup-id');
                const teacherId = element.getAttribute('data-teacher-id');
                const subjectId = element.getAttribute('data-subject-id');
                const roomId = element.getAttribute('data-room-id');
                const additional = element.getAttribute('data-additional');
                const groupId = element.getAttribute('data-group-id');

                if (!state.currentScheduleId) {
                    const formData = new FormData();
                    formData.append('action', 'create_schedule_cell');
                    formData.append('lesson_id', lessonId);
                    formData.append('subgroup_id', subgroupId);

                    ajaxRequest(formData, function (result) {
                        if (result.success && result.data && result.data.id) {
                            state.currentScheduleId = result.data.id;
                            element.setAttribute('data-schedule-id', result.data.id);
                            document.getElementById('editScheduleId').value = result.data.id;
                            loadCellData(teacherId, subjectId, roomId, additional, groupId);
                            showEditModal(element);
                        }
                    });
                } else {
                    document.getElementById('editScheduleId').value = state.currentScheduleId;
                    loadCellData(teacherId, subjectId, roomId, additional, groupId);
                    showEditModal(element);
                }
            };

            function showEditModal(element) {
                const cellInfo = document.getElementById('cellInfo');
                const rowHeader = element.closest('tr').querySelector('.row-header');
                let lessonInfo = 'Урок';
                if (rowHeader) {
                    const timeSpan = rowHeader.querySelector('.time');
                    const daySpan = rowHeader.querySelector('.day');
                    lessonInfo = (daySpan ? daySpan.textContent.trim() + ' ' : '') +
                        (timeSpan ? timeSpan.textContent.trim() : 'Урок');
                }
                cellInfo.textContent = lessonInfo;

                const modal = new bootstrap.Modal(editModal);
                modal.show();
            }

            function loadCellData(teacherId, subjectId, roomId, additional, groupId) {
                document.getElementById('editTeacher').value = teacherId || '';
                document.getElementById('editSubject').value = subjectId || '';
                document.getElementById('editRoom').value = roomId || '';
                document.getElementById('editAdditional').value = additional || '';
                document.getElementById('editGroupId').value = groupId || '';

                state.lastTeacherId = teacherId || '';
                state.lastSubjectId = subjectId || '';
                state.lastRoomId = roomId || '';
            }

            // ============ Save Cell ============
            document.getElementById('saveCellBtn').addEventListener('click', function () {
                const form = document.getElementById('editCellForm');
                const formData = new FormData(form);

                const scheduleId = document.getElementById('editScheduleId').value;
                if (!scheduleId) {
                    showToast('Ошибка: ID записи не найден', 'danger');
                    return;
                }

                const cell = state.currentCell;
                if (cell) {
                    cell.classList.add('cell-updating');
                }

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        updateCellDisplay(cell || state.currentCell, result.data);
                        const modal = bootstrap.Modal.getInstance(editModal);
                        if (modal) modal.hide();
                        showToast(result.message || 'Ячейка обновлена', 'success');
                    }
                    if (cell) {
                        cell.classList.remove('cell-updating');
                    }
                });
            });

            // ============ Clear Cell ============
            document.getElementById('clearCellBtn').addEventListener('click', function () {
                if (!confirm('Очистить ячейку?')) return;

                const scheduleId = document.getElementById('editScheduleId').value;
                if (!scheduleId) {
                    showToast('Ошибка: ID записи не найден', 'danger');
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'clear_cell');
                formData.append('schedule_id', scheduleId);

                const cell = state.currentCell;
                if (cell) cell.classList.add('cell-updating');

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        updateCellDisplay(cell || state.currentCell, result.data);
                        const modal = bootstrap.Modal.getInstance(editModal);
                        if (modal) modal.hide();
                        showToast(result.message || 'Ячейка очищена', 'success');
                    }
                    if (cell) cell.classList.remove('cell-updating');
                });
            });

            // ============ Update Cell Display ============
            function updateCellDisplay(cell, data) {
                if (!cell) return;

                const hasGroup = data.student_group_id && data.group_name;
                cell.setAttribute('data-schedule-id', data.id || '');
                cell.setAttribute('data-teacher-id', data.teacher_id || '');
                cell.setAttribute('data-subject-id', data.subject_id || '');
                cell.setAttribute('data-room-id', data.room_id || '');
                cell.setAttribute('data-group-id', data.student_group_id || '');
                cell.setAttribute('data-group-name', data.group_name || '');
                cell.setAttribute('data-additional', data.additional_info || '');
                cell.setAttribute('draggable', 'true');

                const hasData = data.teacher_id || data.subject_id || data.room_id || data.student_group_id;

                if (hasData) {
                    let html = '';
                    if (data.subject_name) {
                        html += `<div class="subject">${escapeHtml(data.subject_name)}</div>`;
                    }
                    if (data.teacher_id) {
                        const teacherName = (data.teacher_last_name || '') + ' ' + (data.teacher_first_name || '');
                        html += `<div class="teacher">${escapeHtml(teacherName)}</div>`;
                    }
                    if (data.room_name) {
                        html += `<div class="room"><i class="bi bi-door-closed"></i> ${escapeHtml(data.room_name)}</div>`;
                    }
                    if (data.additional_info) {
                        html += `<div class="small text-muted"><i class="bi bi-info-circle"></i> ${escapeHtml(data.additional_info)}</div>`;
                    }

                    if (hasGroup) {
                        const groupId = data.student_group_id;
                        const tooltipData = getGroupTooltipData(groupId);
                        html += `
                            <div class="group-badge has-group" 
                                 data-group-id="${groupId}"
                                 data-group-name="${escapeHtml(data.group_name)}"
                                 data-schedule-id="${data.id}"
                                 title="Перетащите для копирования группы | Двойной клик для редактирования"
                                 draggable="true"
                                 onclick="event.stopPropagation();"
                                 ondblclick="event.stopPropagation(); openEditGroupModalFromBadge(this)"
                                 ondragstart="event.stopPropagation(); onGroupDragStart(event, this)"
                                 ondragend="event.stopPropagation(); onGroupDragEnd(event)">
                                <i class="bi bi-people"></i> ${escapeHtml(data.group_name)}
                                <div class="group-tooltip" id="tooltip_${data.id}">
                                    ${tooltipData || '<div class="fw-bold">' + escapeHtml(data.group_name) + '</div><div class="student-count mt-1">Загрузка...</div>'}
                                </div>
                            </div>
                        `;
                    } else {
                        html += `<div class="group-badge" title="Группа не назначена" onclick="event.stopPropagation();">
                                    <i class="bi bi-people"></i>
                                </div>`;
                    }

                    html += `<div class="drag-handle" title="Перетащите для копирования">
                                <i class="bi bi-arrows-move"></i>
                            </div>`;

                    cell.innerHTML = html;
                } else {
                    cell.setAttribute('draggable', 'false');
                    cell.innerHTML = `<span class="empty"><i class="bi bi-plus-circle"></i> Назначить</span>
                                     <div class="group-badge" title="Группа не назначена" onclick="event.stopPropagation();">
                                         <i class="bi bi-people"></i>
                                     </div>`;
                }
            }

            function escapeHtml(text) {
                if (!text) return '';
                const div = document.createElement('div');
                div.textContent = text;
                return div.innerHTML;
            }

            // ============ Teacher Auto-fill ============
            document.getElementById('editTeacher').addEventListener('change', function () {
                const teacherId = this.value;
                const autoInfo = document.getElementById('teacherAutoInfo');
                const autoRoomInfo = document.getElementById('autoRoomInfo');
                const autoSubjectInfo = document.getElementById('autoSubjectInfo');

                autoInfo.style.display = 'none';

                if (!teacherId) {
                    return;
                }

                const currentSubject = document.getElementById('editSubject').value;
                const currentRoom = document.getElementById('editRoom').value;

                const formData = new FormData();
                formData.append('action', 'get_teacher_data');
                formData.append('teacher_id', teacherId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        let autoText = [];

                        if (result.data.main_room_id) {
                            if (!currentRoom || currentRoom === state.lastRoomId) {
                                document.getElementById('editRoom').value = result.data.main_room_id;
                                state.lastRoomId = result.data.main_room_id;
                                autoText.push('кабинет');
                            }
                        }

                        if (result.data.subjects && result.data.subjects.length > 0) {
                            if (!currentSubject || currentSubject === state.lastSubjectId) {
                                document.getElementById('editSubject').value = result.data.subjects[0].id;
                                state.lastSubjectId = result.data.subjects[0].id;
                                autoText.push('предмет');
                            }

                            const subjectNames = result.data.subjects.map(function (s) { return s.name; }).join(', ');
                            autoSubjectInfo.textContent = ' (Предметы: ' + subjectNames + ')';
                        } else {
                            autoSubjectInfo.textContent = ' (Нет назначенных предметов)';
                        }

                        if (autoText.length > 0) {
                            const roomName = document.getElementById('editRoom').options[document.getElementById('editRoom').selectedIndex]?.text || '';
                            autoRoomInfo.textContent = 'Авто: ' + autoText.join(', ') +
                                (roomName ? ' → ' + roomName : '');
                            autoInfo.style.display = 'block';
                        }
                    }
                });
            });

            // ============ Group Panel ============
            function loadGroupsForPanel(classId) {
                const container = document.getElementById('groupList');

                const cachedGroups = Object.values(state.groupsCache).filter(function (g) {
                    return classId === '0' || g.class_id == classId;
                });

                if (cachedGroups.length > 0) {
                    renderPanelGroups(cachedGroups, container);
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'get_groups_by_class');
                formData.append('class_id', classId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        renderPanelGroups(result.data, container);
                    }
                });
            }

            function renderPanelGroups(groups, container) {
                if (groups.length === 0) {
                    container.innerHTML = '<div class="no-groups">Нет групп для этого класса</div>';
                    return;
                }

                const sorted = groups.sort(function (a, b) {
                    return a.name.localeCompare(b.name);
                });

                let html = '';
                sorted.forEach(function (group) {
                    const active = state.selectedGroupId == group.id ? 'active' : '';
                    html += `
                        <div class="group-item ${active}" 
                             draggable="true"
                             data-group-id="${group.id}"
                             data-group-name="${group.name}"
                             ondblclick="openEditGroupModal(${group.id})"
                             onclick="selectGroupTool(${group.id}, '${group.name}')">
                            ${group.name}
                            <span class="badge bg-secondary">${group.student_count || 0}</span>
                        </div>
                    `;
                });
                container.innerHTML = html;

                document.querySelectorAll('.group-item[draggable="true"]').forEach(function (el) {
                    el.removeEventListener('dragstart', onGroupItemDragStart);
                    el.removeEventListener('dragend', onGroupItemDragEnd);

                    el.addEventListener('dragstart', onGroupItemDragStart);
                    el.addEventListener('dragend', onGroupItemDragEnd);
                });
            }

            function onGroupItemDragStart(e) {
                const groupId = this.getAttribute('data-group-id');
                const groupName = this.getAttribute('data-group-name');

                e.dataTransfer.setData('text/plain', JSON.stringify({
                    type: 'group',
                    id: groupId,
                    name: groupName
                }));
                e.dataTransfer.effectAllowed = 'copy';
                this.style.opacity = '0.5';
            }

            function onGroupItemDragEnd(e) {
                this.style.opacity = '1';
            }

            window.selectGroupTool = function (groupId, groupName) {
                state.selectedGroupId = groupId;
                state.selectedGroupName = groupName;

                document.querySelectorAll('.group-item').forEach(function (el) {
                    el.classList.remove('active');
                });
                document.querySelectorAll('.group-item').forEach(function (el) {
                    if (el.getAttribute('onclick').includes('selectGroupTool(' + groupId)) {
                        el.classList.add('active');
                    }
                });

                showToast('Выбрана группа: ' + groupName, 'info');
            };

            document.getElementById('groupClassFilter').addEventListener('change', function () {
                const classId = this.value;
                if (classId && classId !== '0') {
                    loadGroupsForPanel(classId);
                    localStorage.setItem('schedule2_group_class', classId);
                } else {
                    document.getElementById('groupList').innerHTML = '<div class="no-groups">Выберите класс</div>';
                }
            });
            // ============ Кнопка "Добавить группу" в панели ============
            document.getElementById('openCreateGroupBtn').addEventListener('click', function () {
                // Сброс формы создания
                document.getElementById('newGroupName').value = '';

                const container = document.getElementById('newGroupStudentsList');
                if (container) {
                    container.innerHTML = '<p class="text-muted small">Выберите класс для загрузки учеников</p>';
                    container.dataset.loadedClassId = '';
                }

                // Если в фильтре панели выбран класс — сразу его подставим
                const panelClassId = document.getElementById('groupClassFilter').value;
                if (panelClassId && panelClassId !== '0') {
                    document.getElementById('newGroupClass').value = panelClassId;
                    document.getElementById('newGroupFilterClass').value = panelClassId;
                    loadStudentsForGroup(panelClassId, true);
                } else {
                    document.getElementById('newGroupClass').value = '';
                    document.getElementById('newGroupFilterClass').value = '0';
                }

                // Открываем модалку создания группы
                const modal = new bootstrap.Modal(document.getElementById('createGroupModal'));
                modal.show();
            });
            
            // ============ Groups Modal ============
            document.getElementById('openGroupsModalBtn').addEventListener('click', function () {
                const modal = new bootstrap.Modal(document.getElementById('groupsModal'));
                modal.show();

                const classId = document.getElementById('groupsClassFilter').value;
                if (classId && classId !== '0') {
                    loadGroupsForManager(classId);
                }
            });

            document.getElementById('groupsClassFilter').addEventListener('change', function () {
                const classId = this.value;
                if (classId && classId !== '0') {
                    loadGroupsForManager(classId);
                } else {
                    document.getElementById('groupsList').innerHTML = '<p class="text-muted small">Выберите класс</p>';
                    document.getElementById('groupMembersPanel').style.display = 'none';
                }
            });

            function loadGroupsForManager(classId) {
                const container = document.getElementById('groupsList');

                const cachedGroups = Object.values(state.groupsCache).filter(function (g) {
                    return g.class_id == classId;
                });

                if (cachedGroups.length > 0) {
                    renderManagerGroups(cachedGroups, container);
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'get_groups_by_class');
                formData.append('class_id', classId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        renderManagerGroups(result.data, container);
                    }
                });
            }

            function renderManagerGroups(groups, container) {
                if (groups.length === 0) {
                    container.innerHTML = '<p class="text-muted small">Нет групп для этого класса</p>';
                    document.getElementById('groupMembersPanel').style.display = 'none';
                    return;
                }

                const sorted = groups.sort(function (a, b) {
                    return a.name.localeCompare(b.name);
                });

                let html = '<div class="list-group">';
                sorted.forEach(function (group) {
                    html += `
                        <div class="list-group-item d-flex justify-content-between align-items-center">
                            <span onclick="showGroupMembers(${group.id})" style="cursor: pointer; flex: 1;">
                                ${group.name}
                                <span class="badge bg-secondary">${group.student_count || 0} уч.</span>
                            </span>
                            <div class="group-item-actions">
                                <button class="btn btn-sm btn-outline-info" onclick="openEditGroupModal(${group.id})" title="Редактировать группу">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button class="btn btn-sm btn-outline-danger" onclick="deleteGroup(${group.id})" title="Удалить группу">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </div>
                    `;
                });
                html += '</div>';
                container.innerHTML = html;
            }

            // ============ Показать участников группы ============
            window.showGroupMembers = function (groupId) {
                const panel = document.getElementById('groupMembersPanel');
                const list = document.getElementById('groupMembersList');
                const nameDisplay = document.getElementById('selectedGroupNameDisplay');

                panel.style.display = 'block';

                const groupData = getGroupData(groupId);
                if (groupData) {
                    nameDisplay.textContent = 'Группа: ' + groupData.name + ' (Класс: ' + (groupData.class_id || '-') + ')';
                    renderGroupMembers(groupData.students || [], list, groupId);
                    return;
                }

                nameDisplay.textContent = 'Загрузка...';
                list.innerHTML = '<p class="text-muted small">Загрузка...</p>';

                const membersContent = document.getElementById('membersSectionContent');
                const membersIcon = document.querySelector('#membersSectionToggle i');
                membersContent.classList.remove('collapsed');
                membersContent.classList.add('expanded');
                membersIcon.className = 'bi bi-chevron-up';
                state.membersSectionCollapsed = false;

                const formData = new FormData();
                formData.append('action', 'get_group_data');
                formData.append('group_id', groupId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        const group = result.data.group;
                        const students = result.data.students || [];

                        if (state.groupsCache[groupId]) {
                            state.groupsCache[groupId].students = students;
                            state.groupsCache[groupId].student_count = students.length;
                            localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                                timestamp: Date.now(),
                                groups: state.groupsCache
                            }));
                        }

                        nameDisplay.textContent = 'Группа: ' + group.name + ' (Класс: ' + (group.class_id || '-') + ')';
                        renderGroupMembers(students, list, groupId);
                    }
                });
            };

            function renderGroupMembers(students, list, groupId) {
                if (students.length === 0) {
                    list.innerHTML = '<p class="text-muted small">Нет участников в группе</p>';
                    return;
                }

                let html = '<ul class="list-group">';
                students.forEach(function (s) {
                    html += `
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            ${s.last_name} ${s.first_name} ${s.patronymic || ''}
                            <span class="badge bg-secondary">${s.class_number} кл.</span>
                            <button class="btn btn-sm btn-outline-danger" onclick="removeStudentFromGroup(${groupId}, ${s.id})" title="Удалить из группы">
                                <i class="bi bi-x-circle"></i>
                            </button>
                        </li>
                    `;
                });
                html += '</ul>';
                list.innerHTML = html;
            }

            // ============ Удаление участника из группы ============
            window.removeStudentFromGroup = function (groupId, studentId) {
                if (!confirm('Удалить этого ученика из группы?')) return;

                const formData = new FormData();
                formData.append('action', 'remove_student_from_group');
                formData.append('group_id', groupId);
                formData.append('student_id', studentId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        if (state.groupsCache[groupId]) {
                            state.groupsCache[groupId].students = result.data.students || [];
                            state.groupsCache[groupId].student_count = result.data.students ? result.data.students.length : 0;
                            localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                                timestamp: Date.now(),
                                groups: state.groupsCache
                            }));
                        }

                        const gmClassId = document.getElementById('groupsClassFilter').value;
                        if (gmClassId && gmClassId !== '0') {
                            loadGroupsForManager(gmClassId);
                        }

                        const panelClass = document.getElementById('groupClassFilter').value;
                        if (panelClass && panelClass !== '0') {
                            loadGroupsForPanel(panelClass);
                        }

                        showGroupMembers(groupId);

                        const editModal = document.getElementById('editGroupModal');
                        if (editModal && editModal.classList.contains('show')) {
                            loadEditGroupData(groupId);
                        }

                        updateAllGroupDisplays();

                        showToast('Участник удалён из группы', 'success');
                    }
                });
            };

            // ============ Открыть редактирование группы ============
            window.openEditGroupModal = function (groupId) {
                const modal = new bootstrap.Modal(document.getElementById('editGroupModal'));
                modal.show();

                document.getElementById('editGroupId').value = groupId;

                const groupData = getGroupData(groupId);
                if (groupData) {
                    loadEditGroupDataFromCache(groupId, groupData);
                    return;
                }

                loadEditGroupData(groupId);
            };

            function loadEditGroupDataFromCache(groupId, groupData) {
                // Название — в input
                document.getElementById('editGroupNameInput').value = groupData.name || '';
                document.getElementById('editGroupClassDisplay').textContent = 'Класс: ' + (groupData.class_id || '-');
                document.getElementById('editGroupStudentCount').textContent = (groupData.student_count || 0) + ' учеников';
                document.getElementById('editGroupClassId').value = groupData.class_id || 0;

                const container = document.getElementById('editGroupCurrentStudents');
                renderCurrentStudents(container, groupId, groupData.students || []);

                const classId = groupData.class_id || 0;
                document.getElementById('editGroupFilterClass').value = classId;
                loadEditGroupStudents(classId, groupId);
            }

            function loadEditGroupData(groupId) {
                const formData = new FormData();
                formData.append('action', 'get_group_data');
                formData.append('group_id', groupId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        const group = result.data.group;
                        const students = result.data.students || [];

                        if (state.groupsCache[groupId]) {
                            state.groupsCache[groupId].students = students;
                            state.groupsCache[groupId].student_count = students.length;
                            state.groupsCache[groupId].name = group.name; // сохраняем имя
                            localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                                timestamp: Date.now(),
                                groups: state.groupsCache
                            }));
                        }

                        document.getElementById('editGroupNameInput').value = group.name || '';
                        document.getElementById('editGroupClassDisplay').textContent = 'Класс: ' + (group.class_id || '-');
                        document.getElementById('editGroupStudentCount').textContent = students.length + ' учеников';
                        document.getElementById('editGroupClassId').value = group.class_id || 0;

                        const container = document.getElementById('editGroupCurrentStudents');
                        renderCurrentStudents(container, groupId, students);

                        const classId = group.class_id || 0;
                        document.getElementById('editGroupFilterClass').value = classId;
                        loadEditGroupStudents(classId, groupId);
                    }
                });
            }

            function renderCurrentStudents(container, groupId, students) {
                if (students.length === 0) {
                    container.innerHTML = '<p class="text-muted small">Нет учеников в группе</p>';
                    return;
                }

                let html = '<ul class="list-group">';
                students.forEach(function (s) {
                    html += `
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            ${s.last_name} ${s.first_name} ${s.patronymic || ''}
                            <span class="badge bg-secondary">${s.class_number} кл.</span>
                            <button class="btn btn-sm btn-outline-danger" onclick="removeStudentFromGroup(${groupId}, ${s.id})" title="Удалить из группы">
                                <i class="bi bi-x-circle"></i>
                            </button>
                        </li>
                    `;
                });
                html += '</ul>';
                container.innerHTML = html;
            }

            function loadEditGroupStudents(classId, groupId) {
                const container = document.getElementById('editGroupStudentList');
                const formData = new FormData();
                formData.append('action', 'get_students_for_group');
                formData.append('class_id', classId || 0);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        if (result.data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет учеников</p>';
                            return;
                        }

                        const currentIds = [];
                        document.querySelectorAll('#editGroupCurrentStudents .list-group-item').forEach(function (el) {
                            const onclickAttr = el.querySelector('button')?.getAttribute('onclick') || '';
                            const match = onclickAttr.match(/removeStudentFromGroup\(\d+, (\d+)\)/);
                            if (match) {
                                currentIds.push(parseInt(match[1]));
                            }
                        });

                        let html = '';
                        result.data.forEach(function (student) {
                            const checked = currentIds.includes(student.id) ? 'checked' : '';
                            html += `
                                <div class="form-check">
                                    <input class="form-check-input edit-group-student-checkbox" type="checkbox" value="${student.id}" id="edit_student_${student.id}" ${checked}>
                                    <label class="form-check-label" for="edit_student_${student.id}">
                                        ${student.last_name} ${student.first_name} ${student.patronymic || ''}
                                        <span class="badge bg-secondary">${student.class_number} кл.</span>
                                    </label>
                                </div>
                            `;
                        });
                        container.innerHTML = html;
                    }
                });
            }

            // ============ Обновить группу ============
            document.getElementById('editGroupUpdateBtn').addEventListener('click', function () {
                const groupId = document.getElementById('editGroupId').value;
                if (!groupId) {
                    showToast('Ошибка: ID группы не найден', 'danger');
                    return;
                }

                const newName = document.getElementById('editGroupNameInput').value.trim();
                if (!newName) {
                    showToast('Введите название группы', 'warning');
                    document.getElementById('editGroupNameInput').focus();
                    return;
                }

                const selected = [];
                document.querySelectorAll('#editGroupStudentList .edit-group-student-checkbox:checked').forEach(function (cb) {
                    selected.push(cb.value);
                });

                const btn = this;
                const originalText = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Сохранение...';

                const formData = new FormData();
                formData.append('action', 'update_group_students');
                formData.append('group_id', groupId);
                formData.append('group_name', newName);
                formData.append('students', JSON.stringify(selected));

                ajaxRequest(formData, function (result) {
                    btn.disabled = false;
                    btn.innerHTML = originalText;

                    if (result.success) {
                        // Обновляем кэш
                        if (state.groupsCache[groupId]) {
                            state.groupsCache[groupId].students = result.data.students || [];
                            state.groupsCache[groupId].student_count = result.data.students ? result.data.students.length : 0;
                            state.groupsCache[groupId].name = result.data.group.name || newName;
                            localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                                timestamp: Date.now(),
                                groups: state.groupsCache
                            }));
                        }

                        // Перезагружаем данные группы в модалке
                        loadEditGroupData(groupId);
                        showGroupMembers(groupId);

                        // Обновляем панели
                        const panelClass = document.getElementById('groupClassFilter').value;
                        if (panelClass && panelClass !== '0') {
                            loadGroupsForPanel(panelClass);
                        }
                        const gmClassId = document.getElementById('groupsClassFilter').value;
                        if (gmClassId && gmClassId !== '0') {
                            loadGroupsForManager(gmClassId);
                        }

                        // Обновляем бейджи групп в расписании (переименованные)
                        updateAllGroupDisplays();

                        if (result.data && result.data.name_changed) {
                            showToast('Название и состав группы обновлены', 'success');
                        } else {
                            showToast('Состав группы обновлён', 'success');
                        }
                    } else {
                        // При ошибке валидации имени (например, дубликат) — показываем сообщение
                        showToast(result.message || 'Ошибка сохранения', 'danger');
                    }
                });
            });

            // ============ Фильтр учеников в редактировании группы ============
            document.getElementById('editGroupFilterClass').addEventListener('change', function () {
                const classId = this.value;
                const groupId = document.getElementById('editGroupId').value;
                loadEditGroupStudents(classId, groupId);
            });

            // ============ Удаление группы полностью ============
            document.getElementById('editGroupDeleteBtn').addEventListener('click', function () {
                const groupId = document.getElementById('editGroupId').value;
                if (!groupId) {
                    showToast('Ошибка: ID группы не найден', 'danger');
                    return;
                }

                if (!confirm('Удалить эту группу полностью? Это действие нельзя отменить.')) return;

                const formData = new FormData();
                formData.append('action', 'delete_group');
                formData.append('group_id', groupId);

                ajaxRequest(formData, function (result) {
                    if (result.success) {
                        delete state.groupsCache[groupId];
                        localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                            timestamp: Date.now(),
                            groups: state.groupsCache
                        }));

                        const editModal = bootstrap.Modal.getInstance(document.getElementById('editGroupModal'));
                        if (editModal) editModal.hide();

                        const gmClassId = document.getElementById('groupsClassFilter').value;
                        if (gmClassId && gmClassId !== '0') {
                            loadGroupsForManager(gmClassId);
                        }

                        const panelClass = document.getElementById('groupClassFilter').value;
                        if (panelClass && panelClass !== '0') {
                            loadGroupsForPanel(panelClass);
                        }

                        document.getElementById('groupMembersPanel').style.display = 'none';
                        updateAllGroupDisplays();

                        showToast('Группа удалена', 'success');
                    }
                });
            });

            // ============ Создание группы ============
            document.getElementById('showCreateGroupBtn').addEventListener('click', function () {
                const groupsModal = bootstrap.Modal.getInstance(document.getElementById('groupsModal'));
                if (groupsModal) groupsModal.hide();

                // Сброс формы создания группы
                document.getElementById('newGroupName').value = '';
                const container = document.getElementById('newGroupStudentsList');
                if (container) {
                    container.innerHTML = '<p class="text-muted small">Выберите класс для загрузки учеников</p>';
                    container.dataset.loadedClassId = '';
                }

                const classId = document.getElementById('groupsClassFilter').value;
                if (classId && classId !== '0') {
                    document.getElementById('newGroupClass').value = classId;
                    document.getElementById('newGroupFilterClass').value = classId;
                    loadStudentsForGroup(classId, true); // forceReload = true при первом открытии
                }

                const modal = new bootstrap.Modal(document.getElementById('createGroupModal'));
                modal.show();
            });

            document.getElementById('newGroupClass').addEventListener('change', function () {
                const classId = this.value;
                if (classId && classId !== '0') {
                    // Пользователь сменил класс — здесь перезагрузка ОПРАВДАНА
                    document.getElementById('newGroupFilterClass').value = classId;
                    loadStudentsForGroup(classId, true);
                }
            });

            document.getElementById('newGroupFilterClass').addEventListener('change', function () {
                const classId = this.value;
                if (classId && classId !== '0') {
                    loadStudentsForGroup(classId, true);
                }
            });

            function loadStudentsForGroup(classId, forceReload) {
                const container = document.getElementById('newGroupStudentsList');
                if (!container) return;

                if (!classId || classId === '0') {
                    container.innerHTML = '<p class="text-muted small">Выберите класс для загрузки учеников</p>';
                    container.dataset.loadedClassId = '';
                    return;
                }

                // Если список уже загружен для этого класса — не перезагружаем,
                // чтобы не терять отметки пользователя
                if (!forceReload && container.dataset.loadedClassId === String(classId)) {
                    console.log('[loadStudentsForGroup] уже загружен для класса', classId, '— пропускаем');
                    return;
                }

                console.log('[loadStudentsForGroup] загружаем учеников для класса', classId);
                container.innerHTML = '<p class="text-muted small">Загрузка...</p>';

                const formData = new FormData();
                formData.append('action', 'get_students_for_group');
                formData.append('class_id', classId);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        if (result.data.length === 0) {
                            container.innerHTML = '<p class="text-muted small">Нет учеников в этом классе</p>';
                            container.dataset.loadedClassId = String(classId);
                            return;
                        }
                        let html = '';
                        result.data.forEach(function (student) {
                            html += `
                    <div class="form-check">
                        <input class="form-check-input student-checkbox" type="checkbox" value="${student.id}" id="student_${student.id}">
                        <label class="form-check-label" for="student_${student.id}">
                            ${student.last_name} ${student.first_name} ${student.patronymic || ''}
                            <span class="badge bg-secondary">${student.class_number} кл.</span>
                        </label>
                    </div>
                `;
                        });
                        container.innerHTML = html;
                        container.dataset.loadedClassId = String(classId);
                        console.log('[loadStudentsForGroup] загружено', result.data.length, 'учеников');
                    }
                });
            }

            // ============ Create Group ============
            document.getElementById('createGroupBtn').addEventListener('click', function () {
                const name = document.getElementById('newGroupName').value.trim();
                const classId = document.getElementById('newGroupClass').value;

                if (!name) {
                    showToast('Введите название группы', 'warning');
                    return;
                }
                if (!classId || classId === '0') {
                    showToast('Выберите класс для группы', 'warning');
                    return;
                }

                // Берём чекбоксы — важно: ищем и в контейнере, и по всему документу (на случай если список в модалке)
                const checkboxes = document.querySelectorAll('#newGroupStudentsList .student-checkbox');
                console.log('[create_group] всего чекбоксов:', checkboxes.length);

                const selected = [];
                checkboxes.forEach(function (cb) {
                    if (cb.checked) selected.push(cb.value);
                });
                console.log('[create_group] выбрано:', selected);

                if (selected.length === 0) {
                    showToast('Выберите хотя бы одного ученика (отметьте галочками)', 'warning');
                    return;
                }

                // Блокируем кнопку от повторных кликов
                const btn = this;
                const originalText = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Создание...';

                const formData = new FormData();
                formData.append('action', 'create_group');
                formData.append('group_name', name);
                formData.append('class_id', classId);
                formData.append('students', JSON.stringify(selected));

                ajaxRequest(formData, function (result) {
                    // Возвращаем кнопку в исходное состояние
                    btn.disabled = false;
                    btn.innerHTML = originalText;

                    if (result.success) {
                        // Кэш

                        if (result.data) {
                            // Не кэшируем группу с пустым students — иначе при первом открытии
                            // покажется пустой список. Пусть подгрузится с сервера при клике.
                            state.groupsCache[result.data.id] = {
                                id: result.data.id,
                                name: result.data.name,
                                class_id: result.data.class_id,
                                student_count: result.data.student_count || 0,
                                students: null   // null = "не загружено, нужно запросить"
                            };
                            localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                                timestamp: Date.now(),
                                groups: state.groupsCache
                            }));
                        }
                        // Очистка формы
                        document.getElementById('newGroupName').value = '';
                        checkboxes.forEach(function (cb) { cb.checked = false; });

                        // Закрыть модалку создания
                        const modal = bootstrap.Modal.getInstance(document.getElementById('createGroupModal'));
                        if (modal) modal.hide();

                        // Обновить панели
                        const filterClass = document.getElementById('groupClassFilter').value;
                        if (filterClass && filterClass !== '0') {
                            loadGroupsForPanel(filterClass);
                        }
                        const groupsClass = document.getElementById('groupsClassFilter').value;
                        if (groupsClass && groupsClass !== '0') {
                            loadGroupsForManager(groupsClass);
                        }

                        // Открыть обратно "Управление группами"
                        const groupsModal = new bootstrap.Modal(document.getElementById('groupsModal'));
                        groupsModal.show();

                        showToast('Группа создана: ' + result.data.name + ' (' + selected.length + ' уч.)', 'success');
                    }
                });
            });

            // ============ Открыть редактирование группы из значка ============
            window.openEditGroupModalFromBadge = function (element) {
                const groupId = element.getAttribute('data-group-id');
                if (groupId) {
                    openEditGroupModal(parseInt(groupId));
                }
            };

            // ============ Проверка конфликтов ============
            document.getElementById('checkConflictsBtn').addEventListener('click', function () {
                const modal = new bootstrap.Modal(document.getElementById('conflictModal'));
                modal.show();

                const container = document.getElementById('conflictResult');
                container.innerHTML = `
                    <div class="text-center py-4">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Загрузка...</span>
                        </div>
                        <p class="mt-2 text-muted">Проверка конфликтов...</p>
                    </div>
                `;

                const classId = localStorage.getItem('schedule2_class_id');
                const templateName = localStorage.getItem('schedule2_template');

                if (!classId || classId === '0') {
                    container.innerHTML = `
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle"></i> 
                            Сначала загрузите расписание
                        </div>
                    `;
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'check_all_conflicts');
                formData.append('class_id', classId);
                formData.append('template_name', templateName);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        const conflicts = result.data.conflicts || [];
                        const totalStudents = result.data.total_students || 0;
                        const studentsWithConflicts = result.data.students_with_conflicts || 0;

                        if (conflicts.length === 0) {
                            container.innerHTML = `
                                <div class="alert alert-success">
                                    <i class="bi bi-check-circle"></i> 
                                    Конфликтов не найдено! Все ${totalStudents} учеников имеют корректное расписание.
                                </div>
                            `;
                            return;
                        }

                        let html = `
                            <div class="alert alert-danger">
                                <i class="bi bi-exclamation-triangle"></i> 
                                Найдено <strong>${studentsWithConflicts}</strong> учеников с конфликтами из ${totalStudents} всего
                            </div>
                        `;

                        conflicts.forEach(function (item) {
                            const student = item.student;
                            const studentConflicts = item.conflicts;

                            html += `
                                <div class="conflict-item">
                                    <div class="conflict-header">
                                        <span class="conflict-student">
                                            <i class="bi bi-person"></i> 
                                            ${escapeHtml(student.last_name + ' ' + student.first_name + (student.patronymic ? ' ' + student.patronymic : ''))}
                                            <span class="badge bg-secondary ms-2">${student.class_number} кл.</span>
                                        </span>
                                        <span class="conflict-time">
                                            <i class="bi bi-exclamation-triangle text-danger"></i> 
                                            ${studentConflicts.length} конфликт${studentConflicts.length > 1 ? 'ов' : ''}
                                        </span>
                                    </div>
                            `;

                            studentConflicts.forEach(function (conflict) {
                                const dayName = ['', 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'][conflict.day_of_week] || conflict.day_of_week;

                                html += `
                                    <div class="mt-2">
                                        <div class="text-muted small mb-1">
                                            <i class="bi bi-clock"></i> ${dayName}, ${conflict.start_time.substring(0, 5)}-${conflict.end_time.substring(0, 5)}
                                        </div>
                                `;

                                conflict.lessons.forEach(function (lesson, idx) {
                                    const isFirst = idx === 0;
                                    html += `
                                        <div class="lesson-item ${isFirst ? '' : 'conflict-lesson'}">
                                            <div class="lesson-info">
                                                <div class="subject">${escapeHtml(lesson.subject_name || '—')}</div>
                                                <div class="teacher">
                                                    <i class="bi bi-person"></i> 
                                                    ${escapeHtml(lesson.teacher_last_name || '')} ${escapeHtml(lesson.teacher_first_name || '')}
                                                </div>
                                                ${lesson.room_name ? `<div class="room"><i class="bi bi-door-closed"></i> ${escapeHtml(lesson.room_name)}</div>` : ''}
                                                ${lesson.subgroup_name ? `<div class="subgroup"><i class="bi bi-layers"></i> ${escapeHtml(lesson.subgroup_name)}</div>` : ''}
                                                ${lesson.group_name ? `<div class="group-name"><i class="bi bi-people"></i> ${escapeHtml(lesson.group_name)}</div>` : ''}
                                                ${isFirst ? '' : '<div class="text-danger small"><i class="bi bi-exclamation-triangle"></i> КОНФЛИКТ!</div>'}
                                            </div>
                                            <div class="lesson-actions">
                                                <button class="btn btn-sm btn-outline-danger" onclick="removeGroupFromCell(${lesson.schedule_id})" title="Удалить группу с этого урока">
                                                    <i class="bi bi-x-circle"></i>
                                                </button>
                                                <button class="btn btn-sm btn-outline-info" onclick="openEditGroupModalFromConflict(${lesson.group_id})" title="Редактировать группу">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                            </div>
                                        </div>
                                    `;
                                });

                                html += `</div>`;
                            });

                            html += `</div>`;
                        });

                        container.innerHTML = html;
                    } else {
                        container.innerHTML = `
                            <div class="alert alert-danger">
                                <i class="bi bi-exclamation-triangle"></i> 
                                ${result.message || 'Ошибка проверки конфликтов'}
                            </div>
                        `;
                    }
                });
            });

            // ============ Удаление группы ============
            window.deleteGroup = function (groupId) {
                if (!groupId) {
                    showToast('Неверный ID группы', 'danger');
                    return;
                }

                const groupData = state.groupsCache[groupId];
                const groupName = groupData ? groupData.name : ('#' + groupId);

                if (!confirm('Удалить группу "' + groupName + '" полностью?\n\nЭто действие нельзя отменить.')) {
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'delete_group');
                formData.append('group_id', groupId);

                ajaxRequest(formData, function (result) {
                    if (result.success) {
                        // Убираем из кэша
                        delete state.groupsCache[groupId];
                        localStorage.setItem('schedule2_groups_cache', JSON.stringify({
                            timestamp: Date.now(),
                            groups: state.groupsCache
                        }));

                        // Обновляем панели
                        const gmClassId = document.getElementById('groupsClassFilter').value;
                        if (gmClassId && gmClassId !== '0') {
                            loadGroupsForManager(gmClassId);
                        }

                        const panelClass = document.getElementById('groupClassFilter').value;
                        if (panelClass && panelClass !== '0') {
                            loadGroupsForPanel(panelClass);
                        }

                        // Скрываем панель участников, если она показывала эту группу
                        const membersPanel = document.getElementById('groupMembersPanel');
                        if (membersPanel) membersPanel.style.display = 'none';

                        // Обновляем бейджи групп в расписании
                        updateAllGroupDisplays();

                        showToast('Группа "' + groupName + '" удалена', 'success');
                    }
                });
            };

            // ============ Удаление группы с ячейки ============
            window.removeGroupFromCell = function (scheduleId) {
                if (!confirm('Удалить группу с этой ячейки для устранения конфликта?')) return;

                const formData = new FormData();
                formData.append('action', 'remove_group_from_cell');
                formData.append('schedule_id', scheduleId);

                ajaxRequest(formData, function (result) {
                    if (result.success) {
                        document.getElementById('checkConflictsBtn').click();
                        showToast('Группа удалена с ячейки', 'success');
                    }
                });
            };

            // ============ Открыть редактирование группы из конфликта ============
            window.openEditGroupModalFromConflict = function (groupId) {
                const conflictModal = bootstrap.Modal.getInstance(document.getElementById('conflictModal'));
                if (conflictModal) conflictModal.hide();
                openEditGroupModal(groupId);
            };

            // ============ Единый Drag and Drop ============
            let dragSource = null;
            let dragData = null;
            let ghostElement = null;

            document.addEventListener('dragstart', function (e) {
                if (e.target.closest('.group-item')) {
                    return;
                }

                const cell = e.target.closest('.cell-content');
                if (!cell) return;

                const teacherId = cell.getAttribute('data-teacher-id');
                const subjectId = cell.getAttribute('data-subject-id');
                const roomId = cell.getAttribute('data-room-id');
                const groupId = cell.getAttribute('data-group-id');

                if (!teacherId && !subjectId && !roomId && !groupId) {
                    e.preventDefault();
                    return;
                }

                const scheduleId = cell.getAttribute('data-schedule-id');
                if (!scheduleId) {
                    e.preventDefault();
                    return;
                }

                dragData = {
                    type: 'cell',
                    scheduleId: scheduleId,
                    teacherId: teacherId || '',
                    subjectId: subjectId || '',
                    roomId: roomId || '',
                    groupId: groupId || '',
                    additional: cell.getAttribute('data-additional') || ''
                };

                e.dataTransfer.setData('text/plain', JSON.stringify(dragData));
                e.dataTransfer.effectAllowed = 'copy';

                const subjectName = cell.querySelector('.subject')?.textContent || 'Пусто';
                const teacherName = cell.querySelector('.teacher')?.textContent || '';
                ghostElement = document.createElement('div');
                ghostElement.className = 'drag-ghost';
                ghostElement.innerHTML = '<div class="subject">' + subjectName + '</div>' +
                    (teacherName ? '<div class="teacher">' + teacherName + '</div>' : '');
                ghostElement.style.position = 'fixed';
                ghostElement.style.pointerEvents = 'none';
                ghostElement.style.zIndex = '9999';
                ghostElement.style.left = (e.clientX + 15) + 'px';
                ghostElement.style.top = (e.clientY + 15) + 'px';
                document.body.appendChild(ghostElement);

                cell.classList.add('dragging');
                dragSource = cell;
            });

            document.addEventListener('dragend', function (e) {
                if (ghostElement) {
                    ghostElement.remove();
                    ghostElement = null;
                }

                if (dragSource) {
                    dragSource.classList.remove('dragging');
                    dragSource = null;
                }

                document.querySelectorAll('.cell-content.drag-over').forEach(function (el) {
                    el.classList.remove('drag-over');
                });
            });

            document.addEventListener('dragover', function (e) {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'copy';

                if (ghostElement) {
                    ghostElement.style.left = (e.clientX + 15) + 'px';
                    ghostElement.style.top = (e.clientY + 15) + 'px';
                }

                const cell = e.target.closest('.cell-content');
                document.querySelectorAll('.cell-content.drag-over').forEach(function (el) {
                    if (el !== cell) el.classList.remove('drag-over');
                });

                if (cell) {
                    try {
                        const data = JSON.parse(e.dataTransfer.getData('text/plain'));
                        if (data && (data.type === 'cell' || data.type === 'group' || data.type === 'group_from_cell')) {
                            cell.classList.add('drag-over');
                        }
                    } catch (err) { }
                }
            });

            document.addEventListener('drop', function (e) {
                e.preventDefault();

                const cell = e.target.closest('.cell-content');
                if (!cell) {
                    document.querySelectorAll('.cell-content.drag-over').forEach(function (el) {
                        el.classList.remove('drag-over');
                    });
                    return;
                }

                cell.classList.remove('drag-over');

                if (ghostElement) {
                    ghostElement.remove();
                    ghostElement = null;
                }

                try {
                    const data = JSON.parse(e.dataTransfer.getData('text/plain'));
                    if (!data) return;

                    if (data.type === 'group' || data.type === 'group_from_cell') {
                        const scheduleId = cell.getAttribute('data-schedule-id');
                        if (!scheduleId) {
                            showToast('Сначала создайте ячейку (двойной клик)', 'warning');
                            return;
                        }

                        const formData = new FormData();
                        formData.append('action', 'assign_group_to_cell');
                        formData.append('schedule_id', scheduleId);
                        formData.append('group_id', data.id);

                        cell.classList.add('cell-updating');

                        ajaxRequest(formData, function (result) {
                            if (result.success && result.data) {
                                updateCellDisplay(cell, result.data);
                                showToast('Группа "' + data.name + '" назначена на ячейку', 'success');
                            } else {
                                showToast(result.message || 'Ошибка назначения группы', 'danger');
                            }
                            cell.classList.remove('cell-updating');
                        });
                        return;
                    }

                    if (data.type === 'cell') {
                        const targetId = cell.getAttribute('data-schedule-id');
                        if (!targetId) {
                            showToast('Сначала создайте ячейку (двойной клик)', 'warning');
                            return;
                        }

                        if (data.scheduleId === targetId) {
                            showToast('Нельзя копировать в ту же ячейку', 'warning');
                            return;
                        }

                        const formData = new FormData();
                        formData.append('action', 'copy_cell');
                        formData.append('source_id', data.scheduleId);
                        formData.append('target_id', targetId);

                        cell.classList.add('cell-updating');

                        ajaxRequest(formData, function (result) {
                            if (result.success && result.data) {
                                updateCellDisplay(cell, result.data);
                                showToast('Информация скопирована в ячейку', 'success');
                            } else {
                                showToast(result.message || 'Ошибка копирования', 'danger');
                            }
                            cell.classList.remove('cell-updating');
                        });
                    }

                } catch (err) {
                    console.log('Drop error:', err);
                }

                if (dragSource) {
                    dragSource.classList.remove('dragging');
                    dragSource = null;
                }
                dragData = null;
            });

            // ============ Group Drag from Cell ============
            window.onGroupDragStart = function (e, element) {
                const groupId = element.getAttribute('data-group-id');
                const groupName = element.getAttribute('data-group-name');

                e.dataTransfer.setData('text/plain', JSON.stringify({
                    type: 'group_from_cell',
                    id: groupId,
                    name: groupName
                }));
                e.dataTransfer.effectAllowed = 'copy';

                const ghost = document.createElement('div');
                ghost.className = 'drag-ghost';
                ghost.innerHTML = '<div><i class="bi bi-people"></i> ' + groupName + '</div>';
                ghost.style.position = 'fixed';
                ghost.style.pointerEvents = 'none';
                ghost.style.zIndex = '9999';
                ghost.style.left = (e.clientX + 15) + 'px';
                ghost.style.top = (e.clientY + 15) + 'px';
                document.body.appendChild(ghost);

                e.dataTransfer.setDragImage(ghost, 0, 0);

                setTimeout(function () {
                    if (ghost.parentNode) {
                        ghost.remove();
                    }
                }, 100);
            };

            window.onGroupDragEnd = function (e) {
                document.querySelectorAll('.cell-content.drag-over').forEach(function (el) {
                    el.classList.remove('drag-over');
                });
            };

            // ============ Auto-load ============
            document.addEventListener('DOMContentLoaded', function () {
                loadAllGroupsToCache();
                loadSavedSchedules();

                const savedClass = localStorage.getItem('schedule2_class_id');
                const savedTemplate = localStorage.getItem('schedule2_template');
                const savedGroupClass = localStorage.getItem('schedule2_group_class');

                if (savedGroupClass) {
                    document.getElementById('groupClassFilter').value = savedGroupClass;
                    if (savedGroupClass !== '0') {
                        loadGroupsForPanel(savedGroupClass);
                    }
                }

                // Автоматически загружаем последнее расписание, если есть
                if (savedClass && savedTemplate) {
                    loadScheduleData(savedClass, savedTemplate);
                }
            });
            // ============================================
            // Потеряшки
            // ============================================
            document.getElementById('findLostBtn').addEventListener('click', function () {
                const modal = new bootstrap.Modal(document.getElementById('lostModal'));
                modal.show();

                const container = document.getElementById('lostResult');
                container.innerHTML = `
        <div class="text-center py-4">
            <div class="spinner-border text-warning" role="status">
                <span class="visually-hidden">Загрузка...</span>
            </div>
            <p class="mt-2 text-muted">Поиск потеряшек...</p>
        </div>
    `;

                const classId = localStorage.getItem('schedule2_class_id');
                const templateName = localStorage.getItem('schedule2_template');

                if (!classId || !templateName) {
                    container.innerHTML = `
            <div class="alert alert-warning mb-0">
                <i class="bi bi-exclamation-triangle"></i>
                Сначала загрузите расписание (выберите класс и шаблон)
            </div>
        `;
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'find_lost_students');
                formData.append('class_id', classId);
                formData.append('template_name', templateName);

                ajaxRequest(formData, function (result) {
                    if (result.success && result.data) {
                        renderLostStudents(result.data);
                    } else {
                        container.innerHTML = `
                <div class="alert alert-danger mb-0">
                    <i class="bi bi-exclamation-triangle"></i>
                    ${result.message || 'Ошибка поиска'}
                </div>
            `;
                    }
                });
            });

            function renderLostStudents(data) {
                const container = document.getElementById('lostResult');
                const students = data.students || [];
                const lostCount = data.lost_count || 0;
                const totalCount = data.total_count || 0;

                let html = '';

                // Сводка
                if (lostCount === 0) {
                    html += `
            <div class="alert alert-success mb-3">
                <i class="bi bi-check-circle"></i>
                <strong>Все ученики распределены.</strong>
                Потеряшек не найдено (${totalCount} учеников).
            </div>
        `;
                } else {
                    html += `
            <div class="alert alert-warning mb-3">
                <i class="bi bi-exclamation-triangle"></i>
                Найдено <strong>${lostCount}</strong>
                ${pluralize(lostCount, ['потеряшка', 'потеряшки', 'потеряшек'])}
                из ${totalCount} учеников. У них <strong>нет ни одного урока</strong> в этом расписании.
            </div>
        `;
                }

                // Таблица
                html += `
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 50px;">#</th>
                        <th>ФИО</th>
                        <th style="width: 100px;">Класс</th>
                        <th style="width: 120px;">Групп</th>
                        <th style="width: 120px;">Уроков</th>
                        <th style="width: 140px;">Дней в неделю</th>
                    </tr>
                </thead>
                <tbody>
    `;

                students.forEach(function (st, idx) {
                    const rowClass = st.is_lost ? 'table-warning' : '';
                    const lostBadge = st.is_lost
                        ? '<span class="badge bg-danger ms-2">потеряшка</span>'
                        : '';

                    const daysText = st.days_count > 0
                        ? st.days_count + ' ' + pluralize(st.days_count, ['день', 'дня', 'дней'])
                        : '—';

                    html += `
            <tr class="${rowClass}">
                <td>${idx + 1}</td>
                <td>
                    <i class="bi bi-person"></i>
                    ${escapeHtml(st.name)}
                    ${lostBadge}
                </td>
                <td>${escapeHtml(st.class_number)} кл.</td>
                <td>
                    ${st.groups_count > 0
                            ? `<span class="badge bg-info text-dark">${st.groups_count}</span>`
                            : '<span class="text-muted small">нет</span>'}
                </td>
                <td>
                    ${st.lesson_count > 0
                            ? `<span class="badge bg-success">${st.lesson_count}</span>`
                            : '<span class="badge bg-danger">0</span>'}
                </td>
                <td>
                    ${st.days_count > 0
                            ? `<span class="badge bg-primary">${daysText}</span>`
                            : '<span class="text-muted small">—</span>'}
                </td>
            </tr>
        `;
                });

                html += `
                </tbody>
            </table>
        </div>
    `;

                container.innerHTML = html;
            }

            // Вспомогательная функция для склонений
            function pluralize(n, forms) {
                const cases = [2, 0, 1, 1, 1, 2];
                return forms[(n % 100 > 4 && n % 100 < 20) ? 2 : cases[Math.min(n % 10, 5)]];
            }

        })();
    </script>
</body>

</html>