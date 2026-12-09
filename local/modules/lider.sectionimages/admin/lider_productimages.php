<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Lider\SectionImages\BraveImageClient;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\ImageDownloader;
use Lider\SectionImages\PreviewStore;
use Lider\SectionImages\ProductCandidateSelector;
use Lider\SectionImages\ProductImageService;
use Lider\SectionImages\ProductRepository;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');

global $APPLICATION, $USER;
if (!$USER->IsAdmin()) {
    $APPLICATION->AuthForm('Доступ только для администраторов.');
}

$moduleId = 'lider.sectionimages';
$imageMode = ($_GET['image_mode'] ?? 'empty') === 'with_images' ? 'with_images' : 'empty';
$sessionKey = 'LIDER_PRODUCT_IMAGES_CANDIDATES_' . $imageMode;
$criteria = [
    'search' => trim((string)($_GET['search'] ?? '')),
    'branch' => trim((string)($_GET['branch'] ?? '')),
    'image_mode' => $imageMode,
    'page' => max(1, (int)($_GET['page'] ?? 1)),
];
$actionUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
    ['entity' => 'products', 'lang' => LANGUAGE_ID],
    array_filter($criteria, static fn($value): bool => $value !== '')
));
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$errors = [];
$successes = [];
$productsRepository = new ProductRepository();
$environmentKey = getenv('BRAVE_SEARCH_API_KEY');
$hasEnvironmentKey = is_string($environmentKey) && trim($environmentKey) !== '';
$apiKey = $hasEnvironmentKey
    ? trim($environmentKey)
    : trim((string)Option::get($moduleId, 'brave_api_key', ''));
$candidateScope = $imageMode === 'with_images' ? 'products-with-images' : 'products';
$candidateStore = new CandidateStore((int)$USER->GetID(), $candidateScope);
$selectionScope = $imageMode === 'with_images' ? 'product-selection-with-images' : 'product-selection';
$selectionStore = new CandidateStore((int)$USER->GetID(), $selectionScope);

if (($_GET['action'] ?? '') === 'preview') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $productId = (int)($_GET['product_id'] ?? 0);
    $candidateId = (string)($_GET['candidate_id'] ?? '');
    $candidate = null;
    foreach (($candidateStore->get($productId)['candidates'] ?? []) as $item) {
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

$createService = static function () use ($apiKey, $productsRepository): ProductImageService {
    return new ProductImageService(
        new BraveImageClient($apiKey),
        new ProductCandidateSelector(),
        new ImageDownloader(),
        $productsRepository
    );
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_bitrix_sessid()) {
        $errors[] = 'Сессия истекла. Обновите страницу и повторите действие.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'selection_add') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['source_ids'] ?? [])))));
            if (!$selectedIds) {
                $errors[] = 'Отметьте товары на текущей странице для добавления в список.';
            } else {
                $added = 0;
                $skipped = 0;
                foreach ($selectedIds as $productId) {
                    $product = $productsRepository->getProduct($productId, $imageMode);
                    if (!$product) {
                        $skipped++;
                        continue;
                    }
                    $selectionStore->put($productId, [
                        'product' => $product,
                        'query_override' => trim((string)($_POST['query_overrides'][$productId] ?? '')),
                    ]);
                    $added++;
                }
                if ($added > 0) {
                    $successes[] = 'В список для поиска добавлено товаров: ' . $added . '.';
                }
                if ($skipped > 0) {
                    $errors[] = 'Не добавлены товары, которые больше не соответствуют выбранному режиму: ' . $skipped . '.';
                }
            }
        } elseif ($action === 'selection_remove') {
            $selectionStore->remove((int)($_POST['product_id'] ?? 0));
            $successes[] = 'Товар удалён из списка для поиска.';
        } elseif ($action === 'selection_clear') {
            $selectionStore->clear();
            $successes[] = 'Список для поиска очищен.';
        } elseif ($action === 'clear_candidates') {
            $candidateStore->clear();
            $successes[] = 'Результаты подбора очищены.';
        } elseif ($action === 'search') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['product_ids'] ?? [])))));
            if (!$selectedIds) {
                $errors[] = 'Выберите хотя бы один товар.';
            } elseif (count($selectedIds) > 10) {
                $errors[] = 'За один запуск можно обработать не более 10 товаров.';
            } elseif ($apiKey === '') {
                $errors[] = 'Сначала укажите ключ Brave Search API в настройках модуля.';
            } else {
                @set_time_limit(120);
                try {
                    $service = $createService();
                    $completedRequests = 0;
                    foreach ($selectedIds as $productId) {
                        $product = $productsRepository->getProduct($productId, $imageMode);
                        if (!$product) {
                            $errors[] = 'Товар #' . $productId . ' не соответствует выбранному режиму или недоступен.';
                            continue;
                        }
                        if ($completedRequests > 0) {
                            usleep(1100000);
                        }
                        try {
                            $candidateStore->put($productId, $service->findCandidates(
                                $product,
                                (string)($_POST['query_overrides'][$productId] ?? '')
                            ));
                            $successes[] = 'Для товара «' . $product['NAME'] . '» подобраны изображения.';
                        } catch (Throwable $e) {
                            $errors[] = 'Товар «' . $product['NAME'] . '»: ' . $e->getMessage();
                        }
                        $completedRequests++;
                    }
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($action === 'apply') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['apply_products'] ?? [])))));
            $choices = (array)($_POST['choices'] ?? []);
            if (!$selectedIds) {
                $errors[] = 'Выберите хотя бы один товар для сохранения.';
            } elseif ($apiKey === '') {
                $errors[] = 'Для сохранения результатов необходим ключ Brave Search API.';
            } else {
                @set_time_limit(120);
                try {
                    $service = $createService();
                    foreach ($selectedIds as $productId) {
                        $found = $candidateStore->get($productId);
                        if (!is_array($found)) {
                            $errors[] = 'Результаты поиска для товара #' . $productId . ' устарели. Выполните подбор повторно.';
                            continue;
                        }
                        $choiceId = (string)($choices[$productId] ?? '');
                        $candidate = null;
                        foreach (($found['candidates'] ?? []) as $item) {
                            if (hash_equals((string)$item['id'], $choiceId)) {
                                $candidate = $item;
                                break;
                            }
                        }
                        if (!$candidate) {
                            $errors[] = 'Для товара «' . $found['product']['NAME'] . '» не выбрано изображение.';
                            continue;
                        }
                        try {
                            $service->assign($productId, $candidate, $imageMode);
                            $candidateStore->remove($productId);
                            $selectionStore->remove($productId);
                            $successes[] = 'Изображение сохранено для товара «' . $found['product']['NAME'] . '».';
                        } catch (Throwable $e) {
                            $errors[] = 'Товар «' . $found['product']['NAME'] . '»: ' . $e->getMessage();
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
    $selectionAction = in_array(
        (string)($_POST['action'] ?? ''),
        ['selection_add', 'selection_remove', 'selection_clear'],
        true
    );
    $anchor = $selectionAction ? '#lpi-selection' : ($candidateStore->all() ? '#lpi-results' : '');
    LocalRedirect($actionUrl . $anchor);
    exit;
}

if (isset($_SESSION[$sessionKey . '_FLASH'])) {
    $flash = (array)$_SESSION[$sessionKey . '_FLASH'];
    $errors = array_merge($errors, (array)($flash['errors'] ?? []));
    $successes = array_merge($successes, (array)($flash['successes'] ?? []));
    unset($_SESSION[$sessionKey . '_FLASH']);
}
if (!empty($_SESSION[$sessionKey . '_QUEUE_ERRORS'])) {
    $errors = array_merge($errors, (array)$_SESSION[$sessionKey . '_QUEUE_ERRORS']);
    unset($_SESSION[$sessionKey . '_QUEUE_ERRORS']);
}

$totalProducts = $productsRepository->countProducts($criteria);
$pageCount = max(1, (int)ceil($totalProducts / 100));
if ($criteria['page'] > $pageCount) {
    $criteria['page'] = $pageCount;
}
$actionUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
    ['entity' => 'products', 'lang' => LANGUAGE_ID],
    array_filter($criteria, static fn($value): bool => $value !== '')
));
$products = $productsRepository->getProducts($criteria);
$selectedProducts = $selectionStore->all();
$foundProducts = [];
foreach ($candidateStore->all() as $productId => $found) {
    if ($productsRepository->getProduct((int)$productId, $imageMode)) {
        $foundProducts[$productId] = $found;
    }
}
$branches = defined('CATALOG_BRANCHES') ? constant('CATALOG_BRANCHES') : [
    'vaz' => ['id' => 55, 'name' => 'ВАЗ'],
    'inomarki' => ['id' => 56, 'name' => 'Иномарки'],
    'maslo' => ['id' => 57, 'name' => 'Масла и технические жидкости'],
];
$buildPageUrl = static function (int $pageNumber) use ($APPLICATION, $criteria): string {
    return $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
        ['entity' => 'products', 'lang' => LANGUAGE_ID],
        $criteria,
        ['page' => $pageNumber]
    ));
};

$APPLICATION->SetTitle('Изображения товаров каталога');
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
.lpi-panel { background: #fff; border: 1px solid #d7e0e8; border-radius: 4px; padding: 18px; margin-bottom: 18px; }
.lpi-panel h2 { margin: 0 0 12px; font-size: 18px; }
.lpi-muted { color: #667482; }
.lpi-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: 12px 0; }
.lpi-product-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 14px; }
.lpi-product-card { border: 1px solid #d7e0e8; border-radius: 4px; padding: 14px; }
.lpi-product-card__head { display: flex; align-items: flex-start; gap: 9px; margin-bottom: 10px; }
.lpi-product-card__title { font-weight: 600; }
.lpi-query { margin: 5px 0 10px; color: #667482; font-size: 12px; word-break: break-word; }
.lpi-candidates { display: grid; grid-template-columns: repeat(auto-fit, minmax(125px, 1fr)); gap: 8px; }
.lpi-candidate { position: relative; display: block; border: 1px solid #d7e0e8; border-radius: 4px; padding: 8px; cursor: pointer; }
.lpi-candidate:has(input:checked) { border-color: #2e89c7; box-shadow: 0 0 0 1px #2e89c7; }
.lpi-candidate input { position: absolute; top: 8px; left: 8px; }
.lpi-candidate img { display: block; width: 100%; height: 125px; object-fit: contain; background: #fff; }
.lpi-candidate--unavailable { opacity: .55; cursor: not-allowed; }
.lpi-candidate--unavailable img { visibility: hidden; }
.lpi-candidate--unavailable::after { content: attr(data-reason); position: absolute; top: 60px; left: 4px; right: 4px; text-align: center; color: #a33; font-size: 11px; }
.lpi-candidate__title { display: block; height: 32px; overflow: hidden; margin-top: 7px; font-size: 11px; line-height: 14px; }
.lpi-candidate__meta { display: block; margin-top: 4px; color: #667482; font-size: 11px; }
.lpi-note { padding: 10px 12px; background: #fff8db; border-left: 3px solid #e5b943; margin-bottom: 14px; }
@media (max-width: 700px) { .lpi-product-grid { grid-template-columns: 1fr; } }
</style>
<link rel="stylesheet" href="/local/modules/lider.sectionimages/admin/module.css?v=1.13.0">

<div class="lpi-note">
    <?php if ($imageMode === 'with_images'): ?>
        <strong>Режим замены существующих изображений.</strong> Показаны товары, у которых заполнено хотя бы одно поле
        «Картинка для анонса» или «Детальная картинка». После ручного сохранения новое фото заменит текущее детальное изображение.
    <?php else: ?>
        Показаны только активные товары с пустыми полями «Картинка для анонса» и «Детальная картинка».
        Наследуемое изображение раздела не считается собственным.
    <?php endif; ?>
    Сначала выполняется поиск по артикулу без учёта дефисов, пробелов и placeholder xxx/ххх, затем — по наименованию.
    Перед сохранением проверьте соответствие фото. Права на использование внешних изображений также необходимо учитывать.
</div>

<div class="lpi-panel">
    <h2>Найти товары</h2>
    <form method="get" action="<?= $h($APPLICATION->GetCurPage()) ?>">
        <input type="hidden" name="entity" value="products">
        <input type="hidden" name="lang" value="<?= $h(LANGUAGE_ID) ?>">
        <div class="lpi-toolbar">
            <label for="lpi-image-mode">Выборка</label>
            <select class="adm-input" id="lpi-image-mode" name="image_mode">
                <option value="empty" <?= $imageMode === 'empty' ? 'selected' : '' ?>>Без собственных изображений</option>
                <option value="with_images" <?= $imageMode === 'with_images' ? 'selected' : '' ?>>С изображениями — поиск замены</option>
            </select>
            <label for="lpi-search">ID, название, бренд или артикул</label>
            <input class="adm-input" id="lpi-search" type="search" name="search" value="<?= $h($criteria['search']) ?>" size="45" maxlength="300" placeholder="Например: 9091520005">
            <select class="adm-input" name="branch">
                <option value="">Все ветки каталога</option>
                <?php foreach ($branches as $slug => $branch): ?>
                    <option value="<?= $h($slug) ?>" <?= $criteria['branch'] === $slug ? 'selected' : '' ?>><?= $h($branch['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input class="adm-btn" type="submit" value="Показать товары">
        </div>
    </form>
    <p class="lpi-muted">Товары разбиты на страницы по 100. Всего в текущей выборке: <?= (int)$totalProducts ?>.</p>
    <?php if ($apiKey === ''): ?>
        <p><a href="lider_sectionimages.php?lang=<?= $h(LANGUAGE_ID) ?>">Задайте ключ Brave Search API в настройках модуля</a>.</p>
    <?php endif; ?>
</div>

<div class="lpi-panel">
    <h2><?= $imageMode === 'with_images' ? 'Товары с изображениями — поиск замены' : 'Товары без собственных изображений' ?> <span class="lpi-muted">(<?= count($products) ?> из <?= (int)$totalProducts ?>)</span></h2>
    <?php if ($pageCount > 1): ?>
        <div class="lpi-toolbar">
            <?php if ($criteria['page'] > 1): ?>
                <a class="adm-btn" href="<?= $h($buildPageUrl($criteria['page'] - 1)) ?>">Предыдущая страница</a>
            <?php endif; ?>
            <span>Страница <?= (int)$criteria['page'] ?> из <?= (int)$pageCount ?></span>
            <?php if ($criteria['page'] < $pageCount): ?>
                <a class="adm-btn" href="<?= $h($buildPageUrl($criteria['page'] + 1)) ?>">Следующая страница</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (!$products): ?>
        <p>По заданным условиям товары не найдены.</p>
    <?php else: ?>
        <form method="post" action="<?= $h($actionUrl) ?>#lpi-selection" id="lpi-source-form">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="selection_add">
            <div class="lpi-toolbar">
                <input class="adm-btn adm-btn-green" type="submit" value="Добавить в список для поиска">
                <button class="adm-btn" type="button" id="lpi-source-select-all">Выбрать все на странице</button>
                <button class="adm-btn" type="button" id="lpi-source-select-none">Снять выбор</button>
                <span class="lpi-muted">Добавление не расходует запросы Brave. Можно продолжить выбор на других страницах.</span>
            </div>
            <table class="adm-list-table" style="width:100%">
                <thead>
                <tr class="adm-list-table-header">
                    <td style="width:35px"></td>
                    <td>Товар</td>
                    <?php if ($imageMode === 'with_images'): ?>
                        <td style="width:85px">Текущее фото</td>
                    <?php endif; ?>
                    <td style="width:150px">Бренд</td>
                    <td style="width:150px">Артикул</td>
                    <td style="width:30%">Свой запрос (необязательно)</td>
                    <td style="width:70px">ID</td>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($products as $productId => $product): ?>
                    <?php $defaultQuery = (new ProductCandidateSelector())->buildQuery($product); ?>
                    <tr>
                        <td><input class="lpi-source-checkbox" type="checkbox" name="source_ids[]" value="<?= (int)$productId ?>"></td>
                        <td><a href="<?= $h($product['URL']) ?>" target="_blank" rel="noopener"><?= $h($product['NAME']) ?></a></td>
                        <?php if ($imageMode === 'with_images'): ?>
                            <td>
                                <?php if ($product['IMAGE_URL'] !== ''): ?>
                                    <a href="<?= $h($product['IMAGE_URL']) ?>" target="_blank" rel="noopener">
                                        <img src="<?= $h($product['IMAGE_URL']) ?>" alt="" loading="lazy" style="width:60px;height:60px;object-fit:contain;background:#fff">
                                    </a>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td><?= $h($product['BRAND']) ?></td>
                        <td><?= $h($product['ARTICLE']) ?></td>
                        <td><input class="adm-input" style="width:100%;min-width:220px" type="text" name="query_overrides[<?= (int)$productId ?>]" value="" placeholder="<?= $h($defaultQuery) ?>" maxlength="300"></td>
                        <td><?= (int)$productId ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/product_selection_panel.php'; ?>
<?php require __DIR__ . '/product_results_panel.php'; ?>

<script src="/local/modules/lider.sectionimages/admin/product_images.js?v=3"></script>

<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
