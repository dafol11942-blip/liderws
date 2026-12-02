<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Lider\SectionImages\BraveImageClient;
use Lider\SectionImages\CandidateSelector;
use Lider\SectionImages\ImageDownloader;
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
if (($_SESSION[$sessionKey . '_VERSION'] ?? 0) !== 3) {
    $_SESSION[$sessionKey] = [];
    $_SESSION[$sessionKey . '_VERSION'] = 3;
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
        $image = (new ImageDownloader())->download((string)$candidate['image_url']);
        header('Content-Type: ' . $image['mime']);
        header('Content-Length: ' . filesize($image['tmp_path']));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        readfile($image['tmp_path']);
        unlink($image['tmp_path']);
    } catch (Throwable $e) {
        http_response_code(502);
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
<div class="lsi-panel" id="lsi-results">
    <h2>Результаты подбора</h2>
    <form method="post" action="<?= $h($actionUrl) ?>#lsi-results">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="apply">
        <div class="lsi-section-grid">
            <?php foreach ($foundSections as $sectionId => $found): ?>
                <div class="lsi-section-card">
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
                                <img src="<?= $h($previewUrl) ?>" alt="" loading="lazy">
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
        <form method="post" action="<?= $h($actionUrl) ?>#lsi-results">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="search">
            <div class="lsi-toolbar">
                <button class="adm-btn" type="button" id="lsi-select-first">Выбрать первые 10</button>
                <button class="adm-btn" type="button" id="lsi-select-none">Снять выбор</button>
                <span class="lsi-muted">За один запуск — не более 10 разделов, существующие изображения не перезаписываются.</span>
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
                    <?php $defaultQuery = (new CandidateSelector())->buildQuery($section['NAME']); ?>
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
            <div class="lsi-toolbar">
                <input class="adm-btn adm-btn-green" type="submit" value="Найти универсальные изображения" <?= $apiKey === '' ? 'disabled' : '' ?>>
            </div>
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
            checkboxes.forEach(function (checkbox, index) { checkbox.checked = index < 10; });
        });
    }
    if (none) {
        none.addEventListener('click', function () {
            checkboxes.forEach(function (checkbox) { checkbox.checked = false; });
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
                    if (min >= 232 && max - min <= 20) {
                        lightPixels++;
                    }
                }
                if (lightPixels / 64 >= 0.7) {
                    lightCorners++;
                }
            });
            return lightCorners >= 3;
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
    document.querySelectorAll('.lsi-candidate img').forEach(function (image) {
        image.addEventListener('error', function () { markUnavailable(image, 'Изображение недоступно'); });
        image.addEventListener('load', function () { checkImage(image); });
        if (image.complete) {
            checkImage(image);
        }
    });
})();
</script>

<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
