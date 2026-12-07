(function () {
    'use strict';

    var API_URL = '/local/ajax/supplier_search.php';
    var FALLBACK_IMAGE = '/local/templates/lider_modern/assets/images/no-photo.svg';
    var dropdownId = 0;

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function safeUrl(value, fallback) {
        try {
            var url = new URL(value || '', window.location.origin);
            if (url.origin === window.location.origin) {
                return url.pathname + url.search + url.hash;
            }
        } catch (e) {}
        return fallback;
    }

    function formatPrice(value) {
        var price = Number(value) || 0;
        if (price <= 0) return 'Цена по запросу';
        return new Intl.NumberFormat('ru-RU', {
            maximumFractionDigits: Number.isInteger(price) ? 0 : 2
        }).format(price) + ' ₽';
    }

    function setup(form) {
        if (!form || form.dataset.liveSearchReady === '1') return;
        var input = form.querySelector('input[name="q"]');
        if (!input) return;

        form.dataset.liveSearchReady = '1';
        var dropdown = document.createElement('div');
        dropdown.className = 'live-search-dropdown';
        dropdown.id = 'live-search-' + (++dropdownId);
        dropdown.setAttribute('role', 'listbox');
        dropdown.setAttribute('aria-label', 'Подсказки поиска');
        form.appendChild(dropdown);

        input.setAttribute('autocomplete', 'off');
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', dropdown.id);
        input.setAttribute('aria-expanded', 'false');

        var timer = null;
        var controller = null;
        var requestNumber = 0;
        var activeIndex = -1;

        function hide() {
            dropdown.style.display = 'none';
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            activeIndex = -1;
        }

        function show() {
            dropdown.style.display = 'block';
            input.setAttribute('aria-expanded', 'true');
        }

        function options() {
            return Array.prototype.slice.call(dropdown.querySelectorAll('[role="option"]'));
        }

        function setActive(index) {
            var items = options();
            if (!items.length) return;
            activeIndex = (index + items.length) % items.length;
            items.forEach(function (item, i) {
                item.classList.toggle('is-active', i === activeIndex);
            });
            var active = items[activeIndex];
            input.setAttribute('aria-activedescendant', active.id);
            active.scrollIntoView({block: 'nearest'});
        }

        function searchUrl(query) {
            return '/search/?q=' + encodeURIComponent(query);
        }

        function render(data, query) {
            var html = '<a class="live-search-query" role="option" id="' + dropdown.id + '-query" href="' + searchUrl(query) + '">' +
                '<span>Искать «' + escapeHtml(query) + '»</span><span class="ls-query-arrow">→</span></a>';

            if (data.items && data.items.length) {
                data.items.forEach(function (item, index) {
                    var fallback = searchUrl(item.article || query);
                    var url = safeUrl(item.detail_url, fallback);
                    var image = safeUrl(item.image_url, FALLBACK_IMAGE);
                    var meta = [];
                    if (item.brand) meta.push(escapeHtml(item.brand));
                    if (item.article) meta.push('Арт. ' + escapeHtml(item.article));
                    html += '<a class="live-search-item" role="option" id="' + dropdown.id + '-item-' + index + '" href="' + escapeHtml(url) + '">' +
                        '<span class="ls-image"><img src="' + escapeHtml(image) + '" alt="" loading="lazy"></span>' +
                        '<span class="ls-content">' +
                            '<span class="ls-name">' + escapeHtml(item.name) + '</span>' +
                            '<span class="ls-meta">' + meta.join('<span class="ls-meta-separator">·</span>') + '</span>' +
                        '</span>' +
                        '<span class="ls-offer"><span class="ls-price">' + formatPrice(item.price) + '</span>' +
                        '<span class="ls-stock">В наличии</span></span></a>';
                });
            } else {
                html += '<div class="live-search-empty">На нашем складе ничего не найдено</div>';
            }

            html += '<a href="' + searchUrl(query) + '" class="live-search-all" role="option" id="' + dropdown.id + '-all">' +
                'Все результаты' + (data.total > 0 ? ' (' + data.total + ')' : '') + '<span>→</span></a>';
            dropdown.innerHTML = html;
            activeIndex = -1;
            input.removeAttribute('aria-activedescendant');
            show();
        }

        function load() {
            var query = input.value.trim();
            if (query.length < 2) {
                hide();
                return;
            }

            if (controller) controller.abort();
            controller = new AbortController();
            var currentRequest = ++requestNumber;
            dropdown.innerHTML = '<div class="live-search-loading">Ищем товары…</div>';
            show();

            fetch(API_URL + '?q=' + encodeURIComponent(query), {
                signal: controller.signal,
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'}
            }).then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.json();
            }).then(function (data) {
                if (currentRequest !== requestNumber || input.value.trim() !== query) return;
                if (!data.success) throw new Error(data.message || 'Ошибка поиска');
                render(data, query);
            }).catch(function (error) {
                if (error.name === 'AbortError' || currentRequest !== requestNumber) return;
                dropdown.innerHTML = '<div class="live-search-error">Не удалось загрузить подсказки</div>' +
                    '<a href="' + searchUrl(query) + '" class="live-search-all" role="option">Перейти к поиску<span>→</span></a>';
                show();
            });
        }

        input.addEventListener('input', function () {
            clearTimeout(timer);
            if (controller) controller.abort();
            if (input.value.trim().length < 2) {
                hide();
                return;
            }
            timer = setTimeout(load, 250);
        });

        input.addEventListener('focus', function () {
            if (dropdown.innerHTML.trim() && input.value.trim().length >= 2) show();
        });

        input.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                hide();
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (dropdown.style.display === 'none') show();
                var nextIndex = activeIndex === -1 && event.key === 'ArrowUp'
                    ? -1
                    : activeIndex + (event.key === 'ArrowDown' ? 1 : -1);
                setActive(nextIndex);
                return;
            }
            if (event.key === 'Enter' && activeIndex >= 0 && dropdown.style.display !== 'none') {
                var active = options()[activeIndex];
                if (active) {
                    event.preventDefault();
                    window.location.href = active.href;
                }
            }
        });

        dropdown.addEventListener('error', function (event) {
            if (event.target.tagName === 'IMG' && event.target.src.indexOf(FALLBACK_IMAGE) === -1) {
                event.target.src = FALLBACK_IMAGE;
            }
        }, true);

        form.addEventListener('submit', function () {
            clearTimeout(timer);
            if (controller) controller.abort();
            hide();
        });

        document.addEventListener('mousedown', function (event) {
            if (!form.contains(event.target)) hide();
        });
    }

    function setupAll() {
        document.querySelectorAll('.search-form, .topbar-frm, .hero-frm').forEach(setup);
    }

    document.addEventListener('focusin', function (event) {
        if (event.target.matches('input[name="q"]')) {
            setup(event.target.closest('.search-form, .topbar-frm, .hero-frm'));
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupAll);
    } else {
        setupAll();
    }
})();
