/* Project Management MVP — progressive enhancement helpers */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var searchInput = document.querySelector('[data-mvp-library-filter]');
        if (!searchInput) {
            return;
        }
        var items = Array.prototype.slice.call(document.querySelectorAll('[data-mvp-library-item]'));
        searchInput.addEventListener('input', function () {
            var q = (searchInput.value || '').trim().toLowerCase();
            items.forEach(function (el) {
                var text = (el.getAttribute('data-mvp-library-text') || '').toLowerCase();
                el.style.display = (q === '' || text.indexOf(q) !== -1) ? '' : 'none';
            });
        });
    });
})();
