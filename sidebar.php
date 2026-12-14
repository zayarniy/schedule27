<?php
// sidebar.php - Единый сайдбар для всех страниц
// Требует: $activePage (string) — имя текущего файла, например 'subgroups.php'
$activePage = $activePage ?? basename($_SERVER['SCRIPT_NAME']);
?>
<div class="sidebar" id="sidebar">
    <nav class="nav flex-column" id="sidebarNav">
        <a href="dashboard.html" class="nav-link <?= $activePage === 'dashboard.html' ? 'active' : '' ?>"
            data-page="dashboard.html">
            <i class="bi bi-house"></i> Главная
        </a>
        <a href="teachers.php" class="nav-link <?= $activePage === 'teachers.php' ? 'active' : '' ?>"
            data-page="teachers.php">
            <i class="bi bi-person-badge"></i> Учителя
        </a>
        <a href="students.php" class="nav-link <?= $activePage === 'students.php' ? 'active' : '' ?>"
            data-page="students.php">
            <i class="bi bi-person-rolodex"></i> Ученики
        </a>
        <a href="classes.php" class="nav-link <?= $activePage === 'classes.php' ? 'active' : '' ?>"
            data-page="classes.php">
            <i class="bi bi-building"></i> Классы
        </a>
        <a href="subgroups.php" class="nav-link <?= $activePage === 'subgroups.php' ? 'active' : '' ?>"
            data-page="subgroups.php">
            <i class="bi bi-layers"></i> Подгруппы
        </a>
        <a href="schedule.php" class="nav-link <?= $activePage === 'schedule.php' ? 'active' : '' ?>"
            data-page="schedule.php">
            <i class="bi bi-table"></i> Расписание
        </a>
        <a href="groups.php" class="nav-link <?= $activePage === 'groups.php' ? 'active' : '' ?>"
            data-page="groups.php">
            <i class="bi bi-table"></i> Группы
        </a>
        <a href="rooms.php" class="nav-link <?= $activePage === 'rooms.php' ? 'active' : '' ?>" data-page="rooms.php">
            <i class="bi bi-door-closed"></i> Кабинеты
        </a>
        <a href="subjects.php" class="nav-link <?= $activePage === 'subjects.php' ? 'active' : '' ?>"
            data-page="subjects.php">
            <i class="bi bi-book"></i> Предметы
        </a>
        <a href="lesson_templates.php" class="nav-link <?= $activePage === 'lesson_templates.php' ? 'active' : '' ?>"
            data-page="lesson_templates.php">
            <i class="bi bi-book"></i> Уроки
        </a>
        <hr class="mx-3">
        <a href="public_schedule.php" class="nav-link <?= $activePage === 'public_schedule.php' ? 'active' : '' ?>"
            data-page="public_schedule.php">
            <i class="bi bi-eye"></i> Расписания учеников
        </a>
        <a href="teachers_schedule.php" class="nav-link <?= $activePage === 'teachers_schedule.php' ? 'active' : '' ?>"
            data-page="teachers_schedule.php">
            <i class="bi bi-eye"></i> Расписания учителей
        </a>
        <a href="reports.php" class="nav-link <?= $activePage === 'reports.php' ? 'active' : '' ?>"
            data-page="reports.php">
            <i class="bi bi-file-earmark-text"></i> Отчёты
        </a>
        <a href="backup.php" class="nav-link <?= $activePage === 'backup.php' ? 'active' : '' ?>"
            data-page="backup.php">
            <i class="bi bi-file-earmark-text"></i> Резервные копии
        </a>

        <hr class="mx-3">
        <a href="admin.php" class="nav-link <?= $activePage === 'admin.php' ? 'active' : '' ?>" data-page="admin.php">
            <i class="bi bi-shield-lock"></i> Администрирование
        </a>
        <a href="logs_view.php" class="nav-link <?= $activePage === 'logs_view.php' ? 'active' : '' ?>"
            data-page="logs_view.php">
            <i class="bi bi-folder-symlink"></i> Логи (файлы)
        </a>
        <hr class="mx-3">
        <a href="profile.php" class="nav-link <?= $activePage === 'profile.php' ? 'active' : '' ?>"
            data-page="profile.php">
            <i class="bi bi-person-circle"></i> Профиль
        </a>
    </nav>

    <div class="sidebar-footer">
        <hr>
        <div class="text-center text-muted small">
            <i class="bi bi-shield-check"></i> v1.0.0
        </div>
    </div>
</div>