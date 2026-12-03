<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Lider\SectionImages\BraveImageClient;
use Lider\SectionImages\CandidateSelector;
use Lider\SectionImages\ImageDownloader;
use Lider\SectionImages\PreviewStore;
use Lider\SectionImages\SectionImageService;
use Lider\SectionImages\SectionRepository;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

Loc::loadMessages(__FILE__);
Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');

global $APPLICATION, $USER;
if (!$USER->IsAdmin()) {
    $APPLICATION->AuthForm('Доступ только для администраторов.');
}

$moduleId = 'lider.sectionimages';
$sessionKey = 'LIDER_SECTION_IMAGES_CANDIDATES';
$actionUrl = $APPLICATION->GetCurPage() . '?lang=' . LANGUAGE_ID;
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$errors = [];
$successes = [];
$sectionsRepository = new SectionRepository();
$environmentKey = getenv('BRAVE_SEARCH_API_KEY');
$hasEnvironmentKey = is_string($environmentKey) && trim($environmentKey) !== '';
$apiKey = $hasEnvironmentKey
    ? trim($environmentKey)
    : trim((string)Option::get($moduleId, 'brave_api_key', ''));

if (!isset($_SESSION[$sessionKey]) || !is_array($_SESSION[$sessionKey])) {
    $_SESSION[$sessionKey] = [];
}
if (($_SESSION[$sessionKey . '_VERSION'] ?? 0) !== 6) {
    $_SESSION[$sessionKey] = [];
    $_SESSION[$sessionKey . '_VERSION'] = 6;
}

if (($_GET['action'] ?? '') === 'preview') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $sectionId = (int)($_GET['section_id'] ?? 0);
    $candidateId = (string)($_GET['candidate_id'] ?? '');
    $candidate = null;
    foreach (($_SESSION[$sessionKey][$sectionId]['candidates'] ?? []) as $item) {
        if (hash_equals((string)$item['id'], $candidateId)) {
            $candidate = $item;
            break;
        }
    }
    if (!$candidate) {
        http_response_code(404);
        exit;
    }

    try {
        $store = new PreviewStore(new ImageDownloader());
        $image = $store->get(
            $candidateId,
            (string)$candidate['image_url'],
            (string)($candidate['original_url'] ?? '')
        );
        header('Content-Type: ' . $image['mime']);
        header('Content-Length: ' . filesize($image['tmp_path']));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        readfile($image['tmp_path']);
    } catch (Throwable $e) {
        http_response_code(502);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo mb_substr($e->getMessage(), 0, 300);
    }
    exit;
}

$createService = static function () use ($apiKey, $sectionsRepository): SectionImageService {
    return new SectionImageService(
        new BraveImageClient($apiKey),
        new CandidateSelector(),
        new ImageDownloader(),
        $sectionsRepository
    );
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_bitrix_sessid()) {
        $errors[] = 'Сессия истекла. Обновите страницу и повторите действие.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save_settings') {
            if ($hasEnvironmentKey) {
                $successes[] = 'Используется ключ из переменной окружения BRAVE_SEARCH_API_KEY. Настройка в базе не требуется.';
            } elseif (!empty($_POST['remove_api_key'])) {
                Option::delete($moduleId, 'brave_api_key');
                $apiKey = '';
                $successes[] = 'Ключ Brave Search API удалён.';
            } else {
                $newKey = trim((string)($_POST['brave_api_key'] ?? ''));
                if ($newKey !== '') {
                    Option::set($moduleId, 'brave_api_key', $newKey);
                    $apiKey = $newKey;
                    $successes[] = 'Ключ Brave Search API сохранён.';
                } else {
                    $successes[] = 'Сохранённый ключ не изменён.';
                }
            }
        } elseif ($action === 'clear_candidates') {
            $_SESSION[$sessionKey] = [];
            $successes[] = 'Результаты подбора очищены.';
        } elseif ($action === 'search') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['section_ids'] ?? [])))));
            if (!$selectedIds) {
                $errors[] = 'Выберите хотя бы один раздел.';
            } elseif (count($selectedIds) > 10) {
                $errors[] = 'За один запуск можно обработать не более 10 разделов.';
            } elseif ($apiKey === '') {
                $errors[] = 'Сначала укажите ключ Brave Search API в настройках модуля.';
            } else {
                @set_time_limit(120);
                $emptySections = $sectionsRepository->getEmptySections();
                try {
                    $service = $createService();
                    $completedRequests = 0;
                    foreach ($selectedIds as $sectionId) {
                        if (!isset($emptySections[$sectionId])) {
                            $errors[] = 'Раздел #' . $sectionId . ' уже содержит изображение или недоступен.';
                            continue;
                        }
                        if ($completedRequests > 0) {
                            usleep(1100000);
                        }
                        try {
                            $_SESSION[$sessionKey][$sectionId] = $service->findCandidates(
                                $emptySections[$sectionId],
                                (string)($_POST['query_overrides'][$sectionId] ?? '')
                            );
                            $successes[] = 'Для раздела «' . $emptySections[$sectionId]['NAME'] . '» подобраны изображения.';
                        } catch (Throwable $e) {
                            $errors[] = 'Раздел «' . $emptySections[$sectionId]['NAME'] . '»: ' . $e->getMessage();
                        }
                        $completedRequests++;
                    }
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($action === 'apply') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['apply_sections'] ?? [])))));
            $choices = (array)($_POST['choices'] ?? []);
            if (!$selectedIds) {
                $errors[] = 'Выберите хотя бы один раздел для сохранения.';
            } elseif ($apiKey === '') {
                $errors[] = 'Для сохранения результатов необходим ключ Brave Search API.';
            } else {
                @set_time_limit(120);
                try {
                    $service = $createService();
                    foreach ($selectedIds as $sectionId) {
                        $found = $_SESSION[$sessionKey][$sectionId] ?? null;
                        if (!is_array($found)) {
                            $errors[] = 'Результаты поиска для раздела #' . $sectionId . ' устарели. Выполните подбор повторно.';
                            continue;
                        }
                        $choiceId = (string)($choices[$sectionId] ?? '');
                        $candidate = null;
                        foreach (($found['candidates'] ?? []) as $item) {
                            if (hash_equals((string)$item['id'], $choiceId)) {
                                $candidate = $item;
                                break;
                            }
                        }
                        if (!$candidate) {
                            $errors[] = 'Для раздела «' . $found['section']['NAME'] . '» не выбрано изображение.';
                            continue;
                        }
                        try {
                            $service->assign($sectionId, $candidate);
                            unset($_SESSION[$sessionKey][$sectionId]);
                            $successes[] = 'Изображение сохранено для раздела «' . $found['section']['NAME'] . '».';
                        } catch (Throwable $e) {
                            $errors[] = 'Раздел «' . $found['section']['NAME'] . '»: ' . $e->getMessage();
                        }
                    }
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }
    }
}

$isQueueAjax = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'search'
    && !empty($_POST['ajax_queue']);
if ($isQueueAjax) {
    $_SESSION[$sessionKey . '_QUEUE_ERRORS'] = array_merge(
        (array)($_SESSION[$sessionKey . '_QUEUE_ERRORS'] ?? []),
        $errors
    );
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => true,
        'succeeded' => count($successes),
        'errors' => $errors,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION[$sessionKey . '_FLASH'] = [
        'errors' => $errors,
        'successes' => $successes,
    ];
    LocalRedirect($actionUrl . (!empty($_SESSION[$sessionKey]) ? '#lsi-results' : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_SESSION[$sessionKey . '_FLASH'])) {
    $flash = (array)$_SESSION[$sessionKey . '_FLASH'];
    $errors = array_merge($errors, (array)($flash['errors'] ?? []));
    $successes = array_merge($successes, (array)($flash['successes'] ?? []));
    unset($_SESSION[$sessionKey . '_FLASH']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_SESSION[$sessionKey . '_QUEUE_ERRORS'])) {
    $errors = array_merge($errors, (array)$_SESSION[$sessionKey . '_QUEUE_ERRORS']);
    unset($_SESSION[$sessionKey . '_QUEUE_ERRORS']);
}

$sections = $sectionsRepository->getEmptySections();
$foundSections = array_intersect_key($_SESSION[$sessionKey], $sections);

$APPLICATION->SetTitle(Loc::getMessage('LIDER_SECTIONIMAGES_PAGE_TITLE'));
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

if ($errors) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => implode('<br>', array_map($h, $errors)),
        'TYPE' => 'ERROR',
        'HTML' => true,
    ]);
}
if ($successes) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => implode('<br>', array_map($h, $successes)),
        'TYPE' => 'OK',
        'HTML' => true,
    ]);
}
?>
<style>
.lsi-panel { background: #fff; border: 1px solid #d7e0e8; border-radius: 4px; padding: 18px; margin-bottom: 18px; }
.lsi-panel h2 { margin: 0 0 12px; font-size: 18px; }
.lsi-muted { color: #667482; }
.lsi-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: 12px 0; }
.lsi-section-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 14px; }
.lsi-section-card { border: 1px solid #d7e0e8; border-radius: 4px; padding: 14px; }
.lsi-section-card__head { display: flex; align-items: flex-start; gap: 9px; margin-bottom: 10px; }
.lsi-section-card__title { font-weight: 600; }
.lsi-query { margin: 5px 0 10px; color: #667482; font-size: 12px; word-break: break-word; }
.lsi-candidates { display: grid; grid-template-columns: repeat(auto-fit, minmax(125px, 1fr)); gap: 8px; }
.lsi-candidate { position: relative; display: block; border: 1px solid #d7e0e8; border-radius: 4px; padding: 8px; cursor: pointer; }
.lsi-candidate:has(input:checked) { border-color: #2e89c7; box-shadow: 0 0 0 1px #2e89c7; }
.lsi-candidate input { position: absolute; top: 8px; left: 8px; }
.lsi-candidate img { display: block; width: 100%; height: 125px; object-fit: contain; background: #fff; }
.lsi-candidate--unavailable { opacity: .55; cursor: not-allowed; }
.lsi-candidate--unavailable img { visibility: hidden; }
.lsi-candidate--unavailable::after { content: attr(data-reason); position: absolute; top: 60px; left: 4px; right: 4px; text-align: center; color: #a33; font-size: 11px; }
.lsi-candidate__title { display: block; height: 32px; overflow: hidden; margin-top: 7px; font-size: 11px; line-height: 14px; }
.lsi-candidate__meta { display: block; margin-top: 4px; color: #667482; font-size: 11px; }
.lsi-table input { vertical-align: middle; }
.lsi-note { padding: 10px 12px; background: #fff8db; border-left: 3px solid #e5b943; margin-bottom: 14px; }
@media (max-width: 700px) { .lsi-section-grid { grid-template-columns: 1fr; } }
</style>

<div class="lsi-panel">
    <h2>Настройка Brave Image Search</h2>
    <?php if ($hasEnvironmentKey): ?>
        <p>Ключ задан через серверную переменную <code>BRAVE_SEARCH_API_KEY</code>. Это предпочтительный способ хранения.</p>
    <?php else: ?>
        <p class="lsi-muted"><?= $apiKey !== '' ? 'Ключ сохранён в настройках модуля.' : 'Ключ ещё не задан.' ?></p>
    <?php endif; ?>
    <form method="post" action="<?= $h($actionUrl) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="save_settings">
        <?php if (!$hasEnvironmentKey): ?>
            <div class="lsi-toolbar">
                <label for="lsi-api-key">Новый API-ключ</label>
                <input class="adm-input" type="password" id="lsi-api-key" name="brave_api_key" value="" autocomplete="new-password" size="45">
                <?php if ($apiKey !== ''): ?>
                    <label><input type="checkbox" name="remove_api_key" value="Y"> удалить сохранённый ключ</label>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <input class="adm-btn" type="submit" value="Сохранить настройки">
    </form>
</div>

<div class="lsi-note">
    Модуль исключает известные бренды по метаданным, но Brave не распознаёт логотипы на самом изображении.
    Перед сохранением проверьте предпросмотр: нужна одна универсальная деталь без бренда, упаковки и текста.
    Права на использование внешних изображений также необходимо учитывать.
</div>

<?php if ($foundSections): ?>
<div class="lsi-panel" id="lsi-results" data-queue-url="/local/modules/lider.sectionimages/admin/queue.php?lang=<?= LANGUAGE_ID ?>">
    <h2>Результаты подбора</h2>
    <form method="post" action="<?= $h($actionUrl) ?>#lsi-results">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="apply">
        <div class="lsi-section-grid">
            <?php foreach ($foundSections as $sectionId => $found): ?>
                <div class="lsi-section-card" data-section-id="<?= (int)$sectionId ?>">
                    <div class="lsi-section-card__head">
                        <input type="checkbox" name="apply_sections[]" value="<?= (int)$sectionId ?>" id="lsi-apply-<?= (int)$sectionId ?>" checked>
                        <div>
                            <label class="lsi-section-card__title" for="lsi-apply-<?= (int)$sectionId ?>"><?= $h($found['section']['NAME']) ?></label>
                            <div class="lsi-muted">#<?= (int)$sectionId ?> · <?= $h($found['section']['BRANCH']) ?></div>
                        </div>
                    </div>
                    <div class="lsi-query">Запрос: <?= $h($found['query']) ?></div>
                    <div class="lsi-candidates">
                        <?php foreach ($found['candidates'] as $index => $candidate): ?>
                            <?php $previewUrl = $actionUrl . '&action=preview&section_id=' . (int)$sectionId . '&candidate_id=' . rawurlencode($candidate['id']); ?>
                            <label class="lsi-candidate">
                                <input type="radio" name="choices[<?= (int)$sectionId ?>]" value="<?= $h($candidate['id']) ?>" <?= $index === 0 ? 'checked' : '' ?>>
                                <img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==" data-preview-src="<?= $h($previewUrl) ?>" alt="">
                                <span class="lsi-candidate__title" title="<?= $h($candidate['title']) ?>"><?= $h($candidate['title']) ?></span>
                                <span class="lsi-candidate__meta">
                                    <?php if ($candidate['width'] > 0 && $candidate['height'] > 0): ?>
                                        <?= (int)$candidate['width'] ?>×<?= (int)$candidate['height'] ?>
                                    <?php endif; ?>
                                    <?php if ($candidate['page_url'] !== ''): ?>
                                        · <a href="<?= $h($candidate['page_url']) ?>" target="_blank" rel="noopener noreferrer nofollow">источник</a>
                                    <?php endif; ?>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="lsi-toolbar">
                        <button class="adm-btn lsi-dismiss" type="button" data-section-id="<?= (int)$sectionId ?>">Ни один вариант не подходит</button>
                        <span class="lsi-dismiss-status lsi-muted" aria-live="polite"></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="lsi-toolbar">
            <input class="adm-btn adm-btn-green" type="submit" value="Сохранить выбранные изображения">
        </div>
    </form>
    <form method="post" action="<?= $h($actionUrl) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="clear_candidates">
        <input class="adm-btn" type="submit" value="Очистить результаты">
    </form>
</div>
<?php endif; ?>

<div class="lsi-panel">
    <h2>Разделы без изображений <span class="lsi-muted">(<?= count($sections) ?>)</span></h2>
    <?php if (!$sections): ?>
        <p>Во всех доступных разделах каталога заполнено поле «Изображение».</p>
    <?php else: ?>
        <form method="post" action="<?= $h($actionUrl) ?>#lsi-results" id="lsi-search-form" data-queue-url="/local/modules/lider.sectionimages/admin/queue.php?lang=<?= LANGUAGE_ID ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="search">
            <div id="lsi-queue" style="display:none;margin:12px 0">
                <strong id="lsi-queue-title">Подготовка очереди…</strong>
                <progress id="lsi-queue-progress" value="0" max="100" style="display:block;width:100%;height:20px;margin:8px 0"></progress>
                <div class="lsi-muted" id="lsi-queue-status"></div>
            </div>
            <div class="lsi-toolbar">
                <input class="adm-btn adm-btn-green" id="lsi-search-submit" type="submit" value="Найти для выбранных (до 50)" <?= $apiKey === '' ? 'disabled' : '' ?>>
                <button class="adm-btn" type="button" id="lsi-select-first">Выбрать первые 50</button>
                <button class="adm-btn" type="button" id="lsi-select-none">Снять выбор</button>
                <span class="lsi-muted">Очередь обрабатывается партиями по 10 разделов.</span>
            </div>
            <table class="adm-list-table" style="width:100%">
                <thead>
                <tr class="adm-list-table-header">
                    <td style="width:35px"></td>
                    <td>Раздел</td>
                    <td style="width:38%">Свой запрос (необязательно)</td>
                    <td style="width:120px">Ветка</td>
                    <td style="width:70px">ID</td>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($sections as $sectionId => $section): ?>
                    <?php $defaultQuery = (new CandidateSelector())->buildQuery($section['NAME'], $section['PATH']); ?>
                    <tr>
                        <td><input class="lsi-section-checkbox" type="checkbox" name="section_ids[]" value="<?= (int)$sectionId ?>"></td>
                        <td>
                            <a href="<?= $h($section['URL']) ?>" target="_blank" rel="noopener"><?= $h($section['PATH']) ?></a>
                        </td>
                        <td>
                            <input class="adm-input" style="width:100%;min-width:240px" type="text" name="query_overrides[<?= (int)$sectionId ?>]" value="<?= $h($_POST['query_overrides'][$sectionId] ?? '') ?>" placeholder="<?= $h($defaultQuery) ?>" maxlength="300">
                        </td>
                        <td><?= $h($section['BRANCH']) ?></td>
                        <td><?= (int)$sectionId ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var checkboxes = Array.prototype.slice.call(document.querySelectorAll('.lsi-section-checkbox'));
    var first = document.getElementById('lsi-select-first');
    var none = document.getElementById('lsi-select-none');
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

    var searchForm = document.getElementById('lsi-search-form');
    var queueRunning = false;
    if (searchForm && window.fetch && window.URLSearchParams) {
        searchForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (queueRunning) {
                return;
            }
            var selected = checkboxes.filter(function (checkbox) { return checkbox.checked; })
                .map(function (checkbox) { return checkbox.value; });
            var queue = document.getElementById('lsi-queue');
            var title = document.getElementById('lsi-queue-title');
            var status = document.getElementById('lsi-queue-status');
            queue.style.display = 'block';
            if (selected.length === 0 || selected.length > 50) {
                title.textContent = selected.length === 0
                    ? 'Выберите хотя бы один раздел.'
                    : 'Можно выбрать не более 50 разделов.';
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
            var submit = document.getElementById('lsi-search-submit');
            var progress = document.getElementById('lsi-queue-progress');
            var completed = 0;
            queueRunning = true;
            submit.disabled = true;
            first.disabled = true;
            none.disabled = true;
            checkboxes.forEach(function (checkbox) { checkbox.disabled = true; });
            progress.max = selected.length;
            progress.value = 0;

            var showResults = function () {
                title.textContent = 'Загружаем результаты…';
                var resultsUrl = searchForm.action.split('#')[0];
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
                        var newResults = parsed.querySelector('#lsi-results');
                        if (!newResults) {
                            throw new Error('Сервер не вернул результаты поиска. Проверьте сообщения об ошибках в ответе страницы.');
                        }
                        var currentResults = document.getElementById('lsi-results');
                        if (currentResults) {
                            currentResults.replaceWith(newResults);
                        } else {
                            searchForm.closest('.lsi-panel').insertAdjacentElement('beforebegin', newResults);
                        }
                        queueRunning = false;
                        submit.disabled = false;
                        first.disabled = false;
                        none.disabled = false;
                        checkboxes.forEach(function (checkbox) { checkbox.disabled = false; });
                        queue.style.display = 'none';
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
                    status.textContent = 'Обработано разделов: ' + completed + '. Загружаем результаты…';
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
                batches[index].forEach(function (sectionId) {
                    body.append('section_ids[]', sectionId);
                    body.append('query_overrides[' + sectionId + ']', overrides[sectionId] || '');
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
                            console.error('Section images queue response:', text);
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
                    if (data.succeeded === 0 && data.errors.length > 0) {
                        stopQueue('В партии не найдено подходящих изображений.');
                        return;
                    }
                    runBatch(index + 1);
                }).catch(function (error) {
                    stopQueue(error.message || 'Ошибка соединения.');
                });
            };
            runBatch(0);
        });
    }

    var markUnavailable = function (image, reason) {
        var label = image.closest('.lsi-candidate');
        var section = image.closest('.lsi-section-card');
        var radio = label.querySelector('input[type="radio"]');
        if (label.classList.contains('lsi-candidate--unavailable')) {
            return;
        }
        label.dataset.reason = reason;
        label.classList.add('lsi-candidate--unavailable');
        radio.disabled = true;
        radio.checked = false;
        if (!section.querySelector('input[type="radio"]:checked')) {
            var next = section.querySelector('input[type="radio"]:not(:disabled)');
            if (next) {
                next.checked = true;
            } else {
                section.querySelector('input[name="apply_sections[]"]').checked = false;
            }
        }
    };
    var hasLightBackground = function (image) {
        try {
            var canvas = document.createElement('canvas');
            canvas.width = 64;
            canvas.height = 64;
            var context = canvas.getContext('2d');
            context.fillStyle = '#fff';
            context.fillRect(0, 0, 64, 64);
            context.drawImage(image, 0, 0, 64, 64);
            var corners = [[0, 0], [56, 0], [0, 56], [56, 56]];
            var lightCorners = 0;
            corners.forEach(function (corner) {
                var pixels = context.getImageData(corner[0], corner[1], 8, 8).data;
                var lightPixels = 0;
                for (var i = 0; i < pixels.length; i += 4) {
                    var min = Math.min(pixels[i], pixels[i + 1], pixels[i + 2]);
                    var max = Math.max(pixels[i], pixels[i + 1], pixels[i + 2]);
                    if (min >= 215 && max - min <= 25) {
                        lightPixels++;
                    }
                }
                if (lightPixels / 64 >= 0.6) {
                    lightCorners++;
                }
            });
            return lightCorners >= 2;
        } catch (e) {
            return true;
        }
    };
    var checkImage = function (image) {
        if (image.naturalWidth === 0) {
            markUnavailable(image, 'Изображение недоступно');
        } else if (!hasLightBackground(image)) {
            markUnavailable(image, 'Фон не белый');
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
                    let objectUrl = URL.createObjectURL(blob);
                    image.addEventListener('load', function () {
                        checkImage(image);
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
                    image.closest('.lsi-candidate').title = error.message;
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
            root.querySelectorAll('.lsi-candidate img[data-preview-src]').forEach(function (image) {
                observer.observe(image);
            });
        } else {
            root.querySelectorAll('.lsi-candidate img[data-preview-src]').forEach(queuePreview);
        }
    };
    initializePreviewImages(document);

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.lsi-dismiss');
        if (!button) {
            return;
        }
        event.preventDefault();
        var card = button.closest('.lsi-section-card');
        var results = document.getElementById('lsi-results');
        var status = card.querySelector('.lsi-dismiss-status');
        var sessid = results.querySelector('input[name="sessid"]').value;
        var body = new URLSearchParams();
        body.append('action', 'dismiss');
        body.append('section_id', button.dataset.sectionId);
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
                    throw new Error(data.errors ? data.errors.join(' ') : 'Раздел не удалён.');
                }
            });
        }).then(function () {
            card.remove();
            if (!results.querySelector('.lsi-section-card')) {
                results.remove();
            }
        }).catch(function (error) {
            button.disabled = false;
            status.textContent = error.message || 'Ошибка. Повторите попытку.';
        });
    });
})();
</script>

<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
