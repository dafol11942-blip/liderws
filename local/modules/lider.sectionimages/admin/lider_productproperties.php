<?php

use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\ProductCategoryClassifier;
use Lider\SectionImages\ProductRepository;

global $APPLICATION, $USER;

$imageMode = 'all';
$sessionKey = 'LIDER_PRODUCT_CLASSIFICATION';
$criteria = [
    'search' => trim((string)($_GET['search'] ?? '')),
    'branch' => trim((string)($_GET['branch'] ?? '')),
    'image_mode' => $imageMode,
    'page' => max(1, (int)($_GET['page'] ?? 1)),
];
$actionUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
    ['entity' => 'properties', 'lang' => LANGUAGE_ID],
    array_filter($criteria, static fn($value): bool => $value !== '')
));
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$errors = [];
$successes = [];
$productsRepository = new ProductRepository();
$classifier = new ProductCategoryClassifier();
$candidateStore = new CandidateStore((int)$USER->GetID(), 'product-categories');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_bitrix_sessid()) {
        $errors[] = 'Сессия истекла. Обновите страницу и повторите действие.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'clear') {
            $candidateStore->clear();
            $successes[] = 'Черновик классификации очищен. Товары и разделы не изменены.';
        } elseif ($action === 'classify') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['product_ids'] ?? [])))));
            if (!$selectedIds) {
                $errors[] = 'Выберите хотя бы один товар.';
            } elseif (count($selectedIds) > 50) {
                $errors[] = 'За один запуск можно классифицировать не более 50 товаров.';
            } else {
                foreach ($selectedIds as $productId) {
                    $product = $productsRepository->getProduct($productId, 'all');
                    if (!$product) {
                        $errors[] = 'Товар #' . $productId . ' не найден или неактивен.';
                        continue;
                    }
                    try {
                        $sectionPath = $productsRepository->getSectionPath(
                            (int)$product['IBLOCK_ID'],
                            (int)$product['SECTION_ID']
                        );
                        $candidateStore->put($productId, [
                            'product' => $product,
                            'section_path' => $sectionPath,
                            'classification' => $classifier->classify($product, $sectionPath),
                            'created_at' => date('c'),
                        ]);
                        $successes[] = 'Товар «' . $product['NAME'] . '» добавлен в черновик классификации.';
                    } catch (Throwable $e) {
                        $errors[] = 'Товар «' . $product['NAME'] . '»: ' . $e->getMessage();
                    }
                }
            }
        }
    }

    $_SESSION[$sessionKey . '_FLASH'] = [
        'errors' => $errors,
        'successes' => $successes,
    ];
    LocalRedirect($actionUrl . ($candidateStore->all() ? '#lpp-results' : ''));
    exit;
}

if (isset($_SESSION[$sessionKey . '_FLASH'])) {
    $flash = (array)$_SESSION[$sessionKey . '_FLASH'];
    $errors = array_merge($errors, (array)($flash['errors'] ?? []));
    $successes = array_merge($successes, (array)($flash['successes'] ?? []));
    unset($_SESSION[$sessionKey . '_FLASH']);
}

$totalProducts = $productsRepository->countProducts($criteria);
$pageCount = max(1, (int)ceil($totalProducts / 100));
if ($criteria['page'] > $pageCount) {
    $criteria['page'] = $pageCount;
}
$actionUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
    ['entity' => 'properties', 'lang' => LANGUAGE_ID],
    array_filter($criteria, static fn($value): bool => $value !== '')
));
$products = $productsRepository->getProducts($criteria);
$sectionPaths = [];
foreach ($products as $product) {
    $sectionPaths[(int)$product['ID']] = $productsRepository->getSectionPath(
        (int)$product['IBLOCK_ID'],
        (int)$product['SECTION_ID']
    );
}
$foundProducts = $candidateStore->all();
$categoryStats = [];
$needsAi = 0;
foreach ($foundProducts as $found) {
    $classification = (array)($found['classification'] ?? []);
    $categoryName = (string)($classification['category_name'] ?? 'Не определена');
    $categoryStats[$categoryName] = ($categoryStats[$categoryName] ?? 0) + 1;
    if (!empty($classification['needs_ai'])) {
        $needsAi++;
    }
}
arsort($categoryStats);

$branches = defined('CATALOG_BRANCHES') ? constant('CATALOG_BRANCHES') : [
    'vaz' => ['id' => 55, 'name' => 'ВАЗ'],
    'inomarki' => ['id' => 56, 'name' => 'Иномарки'],
    'maslo' => ['id' => 57, 'name' => 'Масла и технические жидкости'],
];
$buildPageUrl = static function (int $pageNumber) use ($APPLICATION, $criteria): string {
    return $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
        ['entity' => 'properties', 'lang' => LANGUAGE_ID],
        $criteria,
        ['page' => $pageNumber]
    ));
};

$APPLICATION->SetTitle('Категории и свойства товаров');
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

if ($errors) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => implode('<br>', array_map($h, $errors)),
        'TYPE' => 'ERROR',
        'HTML' => true,
    ]);
}
if ($successes) {
    $message = count($successes) > 5
        ? 'Черновик классификации обновлён: ' . count($successes) . ' операций.'
        : implode('<br>', array_map($h, $successes));
    CAdminMessage::ShowMessage([
        'MESSAGE' => $message,
        'TYPE' => 'OK',
        'HTML' => true,
    ]);
}
?>
<style>
.lpp-panel { background: #fff; border: 1px solid #d7e0e8; border-radius: 4px; padding: 18px; margin-bottom: 18px; }
.lpp-panel h2 { margin: 0 0 12px; font-size: 18px; }
.lpp-muted { color: #667482; }
.lpp-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: 12px 0; }
.lpp-note { padding: 10px 12px; background: #fff8db; border-left: 3px solid #e5b943; margin-bottom: 14px; }
.lpp-stats { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0; }
.lpp-stat { padding: 6px 10px; border: 1px solid #d7e0e8; border-radius: 3px; background: #f7f9fb; }
.lpp-confidence--high { color: #25733a; }
.lpp-confidence--medium { color: #8a6500; }
.lpp-confidence--review { color: #a33; }
</style>

<div class="lpp-note">
    <strong>Этап 1 — только черновик категорий.</strong> Классификация выполняется по правилам с учётом наименования и текущего раздела.
    Товары не перемещаются, свойства и их значения не создаются и не изменяются. Внешний ИИ на этом запуске не вызывается.
    Для нераспознанных товаров потребуется ИИ или ручная проверка на следующем согласованном этапе.
</div>

<?php if ($foundProducts): ?>
    <div class="lpp-panel" id="lpp-results">
        <h2>Черновик классификации <span class="lpp-muted">(<?= count($foundProducts) ?>)</span></h2>
        <p class="lpp-muted">Определено по правилам: <?= count($foundProducts) - $needsAi ?>; требуется ИИ или проверка: <?= $needsAi ?>.</p>
        <div class="lpp-stats">
            <?php foreach ($categoryStats as $categoryName => $count): ?>
                <span class="lpp-stat"><?= $h($categoryName) ?>: <strong><?= (int)$count ?></strong></span>
            <?php endforeach; ?>
        </div>
        <form method="post" action="<?= $h($actionUrl) ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="clear">
            <input class="adm-btn" type="submit" value="Очистить черновик">
        </form>
        <table class="adm-list-table" style="width:100%;margin-top:14px">
            <thead>
            <tr class="adm-list-table-header">
                <td>Товар</td>
                <td style="width:20%">Текущий раздел</td>
                <td style="width:16%">Категория</td>
                <td style="width:14%">Основание</td>
                <td style="width:15%">Исходные данные</td>
                <td style="width:130px">Надёжность</td>
                <td style="width:70px">ID</td>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($foundProducts as $productId => $found): ?>
                <?php $product = (array)$found['product']; ?>
                <?php $classification = (array)$found['classification']; ?>
                <tr>
                    <td>
                        <a href="<?= $h($product['URL']) ?>" target="_blank" rel="noopener"><?= $h($product['NAME']) ?></a><br>
                        <span class="lpp-muted"><?= $h(trim($product['BRAND'] . ' ' . $product['ARTICLE'])) ?></span>
                    </td>
                    <td><?= $h($found['section_path']) ?></td>
                    <td><strong><?= $h($classification['category_name']) ?></strong></td>
                    <td><?= $h($classification['matched_by']) ?></td>
                    <td><?= $h($classification['input_mode']) ?></td>
                    <td class="lpp-confidence--<?= $h($classification['confidence']) ?>"><?= $h($classification['confidence_label']) ?></td>
                    <td><?= (int)$productId ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<div class="lpp-panel">
    <h2>Найти товары</h2>
    <form method="get" action="<?= $h($APPLICATION->GetCurPage()) ?>">
        <input type="hidden" name="entity" value="properties">
        <input type="hidden" name="lang" value="<?= $h(LANGUAGE_ID) ?>">
        <div class="lpp-toolbar">
            <label for="lpp-search">ID, название, бренд или артикул</label>
            <input class="adm-input" id="lpp-search" type="search" name="search" value="<?= $h($criteria['search']) ?>" size="45" maxlength="300">
            <select class="adm-input" name="branch">
                <option value="">Все ветки каталога</option>
                <?php foreach ($branches as $slug => $branch): ?>
                    <option value="<?= $h($slug) ?>" <?= $criteria['branch'] === $slug ? 'selected' : '' ?>><?= $h($branch['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input class="adm-btn" type="submit" value="Показать товары">
        </div>
    </form>
    <p class="lpp-muted">Показаны все активные товары независимо от наличия изображений. Всего в выборке: <?= (int)$totalProducts ?>.</p>
</div>

<div class="lpp-panel">
    <h2>Товары для классификации <span class="lpp-muted">(<?= count($products) ?> из <?= (int)$totalProducts ?>)</span></h2>
    <?php if ($pageCount > 1): ?>
        <div class="lpp-toolbar">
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
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-results" id="lpp-classify-form">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="classify">
            <div class="lpp-toolbar">
                <input class="adm-btn adm-btn-green" type="submit" value="Классифицировать выбранные (до 50)">
                <button class="adm-btn" type="button" id="lpp-select-first">Выбрать первые 50</button>
                <button class="adm-btn" type="button" id="lpp-select-none">Снять выбор</button>
                <span class="lpp-muted">Повторный запуск заменяет только черновик выбранного товара.</span>
            </div>
            <table class="adm-list-table" style="width:100%">
                <thead>
                <tr class="adm-list-table-header">
                    <td style="width:35px"></td>
                    <td>Товар</td>
                    <td style="width:28%">Текущий раздел</td>
                    <td style="width:150px">Бренд</td>
                    <td style="width:150px">Артикул</td>
                    <td style="width:70px">ID</td>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($products as $productId => $product): ?>
                    <tr>
                        <td><input class="lpp-product-checkbox" type="checkbox" name="product_ids[]" value="<?= (int)$productId ?>"></td>
                        <td><a href="<?= $h($product['URL']) ?>" target="_blank" rel="noopener"><?= $h($product['NAME']) ?></a></td>
                        <td><?= $h($sectionPaths[$productId]) ?></td>
                        <td><?= $h($product['BRAND']) ?></td>
                        <td><?= $h($product['ARTICLE']) ?></td>
                        <td><?= (int)$productId ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var checkboxes = Array.prototype.slice.call(document.querySelectorAll('.lpp-product-checkbox'));
    var first = document.getElementById('lpp-select-first');
    var none = document.getElementById('lpp-select-none');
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
})();
</script>

<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
