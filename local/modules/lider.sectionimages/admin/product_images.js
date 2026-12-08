(function () {
    var checkboxes = Array.prototype.slice.call(document.querySelectorAll('.lpi-product-checkbox'));
    var first = document.getElementById('lpi-select-first');
    var none = document.getElementById('lpi-select-none');
    if (first) {
        first.addEventListener('click', function () {
            checkboxes.forEach(function (checkbox, index) { checkbox.checked = index < 50; });
        });
    }
    if (none) {
        none.addEventListener('click', function () {
            checkboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
    }

    var sourceCheckboxes = Array.prototype.slice.call(document.querySelectorAll('.lpi-source-checkbox'));
    var sourceAll = document.getElementById('lpi-source-select-all');
    var sourceNone = document.getElementById('lpi-source-select-none');
    if (sourceAll) {
        sourceAll.addEventListener('click', function () {
            sourceCheckboxes.forEach(function (checkbox) { checkbox.checked = true; });
        });
    }
    if (sourceNone) {
        sourceNone.addEventListener('click', function () {
            sourceCheckboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
    }

    var searchForm = document.getElementById('lpi-search-form');
    var queueRunning = false;
    if (searchForm && window.fetch && window.URLSearchParams) {
        searchForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (queueRunning) {
                return;
            }
            var selected = checkboxes.filter(function (checkbox) { return checkbox.checked; })
                .map(function (checkbox) { return checkbox.value; });
            var queue = document.getElementById('lpi-queue');
            var title = document.getElementById('lpi-queue-title');
            var status = document.getElementById('lpi-queue-status');
            queue.style.display = 'block';
            if (selected.length === 0 || selected.length > 50) {
                title.textContent = selected.length === 0
                    ? 'Выберите хотя бы один товар.'
                    : 'Можно выбрать не более 50 товаров.';
                status.textContent = '';
                return;
            }

            var batches = [];
            for (var i = 0; i < selected.length; i += 10) {
                batches.push(selected.slice(i, i + 10));
            }
            var overrides = {};
            searchForm.querySelectorAll('input[name^="query_overrides["]').forEach(function (input) {
                var match = input.name.match(/^query_overrides\[(\d+)\]$/);
                if (match) {
                    overrides[match[1]] = input.value;
                }
            });
            var sessid = searchForm.querySelector('input[name="sessid"]').value;
            var submit = document.getElementById('lpi-search-submit');
            var progress = document.getElementById('lpi-queue-progress');
            var completed = 0;
            var queueErrors = [];
            queueRunning = true;
            submit.disabled = true;
            first.disabled = true;
            none.disabled = true;
            checkboxes.forEach(function (checkbox) { checkbox.disabled = true; });
            progress.max = selected.length;
            progress.value = 0;

            var showResults = function () {
                title.textContent = 'Загружаем результаты…';
                var resultsUrl = searchForm.dataset.resultsUrl;
                resultsUrl += (resultsUrl.indexOf('?') === -1 ? '?' : '&') + 'results=' + Date.now();
                fetch(resultsUrl, {credentials: 'same-origin', cache: 'no-store'})
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('Сервер результатов вернул HTTP ' + response.status + '.');
                        }
                        return response.text();
                    })
                    .then(function (html) {
                        var parsed = new DOMParser().parseFromString(html, 'text/html');
                        var newResults = parsed.querySelector('#lpi-results');
                        if (!newResults) {
                            throw new Error('Сервер не вернул результаты поиска. Проверьте сообщения об ошибках в ответе страницы.');
                        }
                        var currentResults = document.getElementById('lpi-results');
                        if (currentResults) {
                            currentResults.replaceWith(newResults);
                        } else {
                            searchForm.closest('.lpi-panel').insertAdjacentElement('beforebegin', newResults);
                        }
                        queueRunning = false;
                        submit.disabled = false;
                        first.disabled = false;
                        none.disabled = false;
                        checkboxes.forEach(function (checkbox) { checkbox.disabled = false; });
                        if (queueErrors.length > 0) {
                            var uniqueErrors = [...new Set(queueErrors)];
                            queue.style.display = 'block';
                            title.textContent = 'Результаты загружены с пропусками';
                            status.textContent = uniqueErrors.slice(0, 8).join(' ')
                                + (uniqueErrors.length > 8 ? ' И ещё ошибок: ' + (uniqueErrors.length - 8) + '.' : '');
                        } else {
                            queue.style.display = 'none';
                        }
                        initializePreviewImages(newResults);
                        newResults.scrollIntoView({behavior: 'smooth', block: 'start'});
                    })
                    .catch(function (error) {
                        stopQueue(error.message || 'Не удалось загрузить результаты.');
                    });
            };
            var stopQueue = function (message) {
                queueRunning = false;
                title.textContent = 'Очередь остановлена';
                status.textContent = message + ' Уже найденные изображения сохранены в результатах.';
                submit.disabled = false;
                first.disabled = false;
                none.disabled = false;
                checkboxes.forEach(function (checkbox) { checkbox.disabled = false; });
                var reload = document.createElement('button');
                reload.type = 'button';
                reload.className = 'adm-btn';
                reload.style.marginLeft = '10px';
                reload.textContent = 'Показать результаты';
                reload.addEventListener('click', showResults);
                status.appendChild(reload);
            };

            var runBatch = function (index) {
                if (index >= batches.length) {
                    title.textContent = 'Очередь завершена';
                    status.textContent = 'Обработано товаров: ' + completed + '. Загружаем результаты…';
                    progress.value = completed;
                    window.setTimeout(showResults, 700);
                    return;
                }
                title.textContent = 'Обработано ' + completed + ' из ' + selected.length;
                status.textContent = 'Партия ' + (index + 1) + ' из ' + batches.length + '. Не закрывайте страницу.';
                var body = new URLSearchParams();
                body.append('action', 'search');
                body.append('ajax_queue', '1');
                body.append('sessid', sessid);
                body.append('image_mode', searchForm.querySelector('input[name="image_mode"]').value);
                batches[index].forEach(function (productId) {
                    body.append('product_ids[]', productId);
                    body.append('query_overrides[' + productId + ']', overrides[productId] || '');
                });

                fetch(searchForm.dataset.queueUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                }).then(function (response) {
                    return response.text().then(function (text) {
                        var data;
                        try {
                            data = JSON.parse(text.replace(/^\uFEFF/, '').trim());
                        } catch (e) {
                            console.error('Product images queue response:', text);
                            var details = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
                            throw new Error('HTTP ' + response.status + '. Некорректный ответ' + (details ? ': ' + details : '.'));
                        }
                        if (!response.ok || !data.success) {
                            var message = data.errors && data.errors.length ? data.errors.join(' ') : 'Партия не обработана.';
                            throw new Error('HTTP ' + response.status + ': ' + message);
                        }
                        return data;
                    });
                }).then(function (data) {
                    completed += batches[index].length;
                    progress.value = completed;
                    if (data.fatal) {
                        stopQueue((data.errors || []).join(' '));
                        return;
                    }
                    queueErrors = queueErrors.concat(data.errors || []);
                    runBatch(index + 1);
                }).catch(function (error) {
                    stopQueue(error.message || 'Ошибка соединения.');
                });
            };
            runBatch(0);
        });
    }

    var markUnavailable = function (image, reason) {
        var label = image.closest('.lpi-candidate');
        var product = image.closest('.lpi-product-card');
        var radio = label.querySelector('input[type="radio"]');
        if (label.classList.contains('lpi-candidate--unavailable')) {
            return;
        }
        label.dataset.reason = reason;
        label.classList.add('lpi-candidate--unavailable');
        radio.disabled = true;
        radio.checked = false;
        if (!product.querySelector('input[type="radio"]:checked')) {
            var next = product.querySelector('input[type="radio"]:not(:disabled)');
            if (next) {
                next.checked = true;
            } else {
                product.querySelector('input[name="apply_products[]"]').checked = false;
            }
        }
    };

    var previewQueue = [];
    var activePreviews = 0;
    var loadNextPreviews = function () {
        while (activePreviews < 4 && previewQueue.length > 0) {
            let image = previewQueue.shift();
            let settled = false;
            let finish = function () {
                if (settled) {
                    return;
                }
                settled = true;
                activePreviews--;
                loadNextPreviews();
            };
            activePreviews++;
            fetch(image.dataset.previewSrc, {credentials: 'same-origin', cache: 'force-cache'})
                .then(function (response) {
                    return response.blob().then(function (blob) {
                        if (!response.ok) {
                            return blob.text().then(function (message) {
                                throw new Error(message || 'HTTP ' + response.status);
                            });
                        }
                        if (!blob.type.startsWith('image/')) {
                            throw new Error('Сервер вернул не изображение (' + (blob.type || 'неизвестный тип') + ').');
                        }
                        return blob;
                    });
                })
                .then(function (blob) {
                    var objectUrl = URL.createObjectURL(blob);
                    image.addEventListener('load', function () {
                        URL.revokeObjectURL(objectUrl);
                        finish();
                    }, {once: true});
                    image.addEventListener('error', function () {
                        markUnavailable(image, 'Браузер не смог открыть изображение');
                        URL.revokeObjectURL(objectUrl);
                        finish();
                    }, {once: true});
                    image.src = objectUrl;
                })
                .catch(function (error) {
                    image.closest('.lpi-candidate').title = error.message;
                    markUnavailable(image, (error.message || 'Ошибка загрузки').slice(0, 100));
                    finish();
                });
        }
    };
    var queuePreview = function (image) {
        if (image.dataset.queued) {
            return;
        }
        image.dataset.queued = '1';
        previewQueue.push(image);
        loadNextPreviews();
    };

    var initializePreviewImages = function (root) {
        if ('IntersectionObserver' in window) {
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        observer.unobserve(entry.target);
                        queuePreview(entry.target);
                    }
                });
            }, {rootMargin: '400px 0px'});
            root.querySelectorAll('.lpi-candidate img[data-preview-src]').forEach(function (image) {
                observer.observe(image);
            });
        } else {
            root.querySelectorAll('.lpi-candidate img[data-preview-src]').forEach(queuePreview);
        }
    };
    initializePreviewImages(document);

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.lpi-dismiss');
        if (!button) {
            return;
        }
        event.preventDefault();
        var card = button.closest('.lpi-product-card');
        var results = document.getElementById('lpi-results');
        var status = card.querySelector('.lpi-dismiss-status');
        var sessid = results.querySelector('input[name="sessid"]').value;
        var body = new URLSearchParams();
        body.append('action', 'dismiss');
        body.append('product_id', button.dataset.productId);
        body.append('sessid', sessid);
        button.disabled = true;
        status.textContent = 'Удаляем из результатов…';

        fetch(results.dataset.queueUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        }).then(function (response) {
            return response.text().then(function (text) {
                var data;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    throw new Error('Некорректный ответ сервера.');
                }
                if (!response.ok || !data.success) {
                    throw new Error(data.errors ? data.errors.join(' ') : 'Товар не удалён.');
                }
            });
        }).then(function () {
            card.remove();
            if (!results.querySelector('.lpi-product-card')) {
                results.remove();
            }
        }).catch(function (error) {
            button.disabled = false;
            status.textContent = error.message || 'Ошибка. Повторите попытку.';
        });
    });
})();
