// nav.js - Единая логика: скрытие пунктов меню по правам + мобильное меню
(function () {
    'use strict';

    // ---------- Мобильное меню ----------
    const sidebar    = document.getElementById('sidebar');
    const overlay    = document.getElementById('sidebarOverlay');
    const menuToggle = document.getElementById('menuToggle');

    function closeMenu() {
        if (sidebar) sidebar.classList.remove('show');
        if (overlay) overlay.classList.remove('show');
    }
    function toggleMenu() {
        if (sidebar) sidebar.classList.toggle('show');
        if (overlay) overlay.classList.toggle('show');
    }

    if (menuToggle) menuToggle.addEventListener('click', toggleMenu);
    if (overlay)    overlay.addEventListener('click', closeMenu);

    document.querySelectorAll('.sidebar .nav-link').forEach(function (link) {
        link.addEventListener('click', function () {
            if (window.innerWidth < 768) closeMenu();
        });
    });
    window.addEventListener('resize', function () {
        if (window.innerWidth >= 768) closeMenu();
    });

    // ---------- Скрытие пунктов по правам ----------
    function applyPermissions(allowedPages) {
        const allowed = new Set(allowedPages || []);
        document.querySelectorAll('#sidebarNav .nav-link[data-page]').forEach(function (link) {
            const page = link.getAttribute('data-page');
            link.style.display = allowed.has(page) ? '' : 'none';
        });
        const nav = document.getElementById('sidebarNav');
        if (nav) nav.classList.add('permissions-ready');
    }

    // Публичная функция — можно вызвать вручную из другой страницы
    window.refreshNavPermissions = function () {
        return fetch('check_session.php', { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.authenticated) {
                    applyPermissions(d.allowed_pages);
                }
            })
            .catch(function () { /* тихо игнорируем */ });
    };

    // Автозапуск при загрузке DOM
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', window.refreshNavPermissions);
    } else {
        window.refreshNavPermissions();
    }
})();