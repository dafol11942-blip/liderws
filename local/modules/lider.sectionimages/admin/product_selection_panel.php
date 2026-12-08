<?php
use Lider\SectionImages\ProductCandidateSelector;
?>
<div class="lpi-panel" id="lpi-selection">
    <h2>Список для поиска <span class="lpi-muted">(<?= count($selectedProducts) ?>)</span></h2>
    <?php if (!$selectedProducts): ?>
        <p>Список пуст. Отмечайте товары на страницах каталога и нажимайте «Добавить в список для поиска».</p>
    <?php else: ?>
        <p class="lpi-muted">Список сохраняется при переходах между страницами и фильтрами. Для запуска отметьте не более 50 товаров.</p>
        <form method="post" action="<?= $h($actionUrl) ?>#lpi-results" id="lpi-search-form" data-queue-url="/local/modules/lider.sectionimages/admin/product_queue.php?lang=<?= LANGUAGE_ID ?>" data-results-url="/local/modules/lider.sectionimages/admin/product_results.php?lang=<?= LANGUAGE_ID ?>&image_mode=<?= $imageMode ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="search">
            <input type="hidden" name="image_mode" value="<?= $imageMode ?>">
            <div id="lpi-queue" style="display:none;margin:12px 0">
                <strong id="lpi-queue-title">Подготовка очереди…</strong>
                <progress id="lpi-queue-progress" value="0" max="100" style="display:block;width:100%;height:20px;margin:8px 0"></progress>
                <div class="lpi-muted" id="lpi-queue-status"></div>
            </div>
            <div class="lpi-toolbar">
                <input class="adm-btn adm-btn-green" id="lpi-search-submit" type="submit" value="Найти для выбранных (до 50)" <?= $apiKey === '' ? 'disabled' : '' ?>>
                <button class="adm-btn" type="button" id="lpi-select-first">Выбрать первые 50</button>
                <button class="adm-btn" type="button" id="lpi-select-none">Снять выбор</button>
                <span class="lpi-muted">Очередь обрабатывается партиями по 10 товаров.</span>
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
                    <td style="width:90px">Действие</td>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($selectedProducts as $productId => $selected): ?>
                    <?php $product = $selected['product']; ?>
                    <?php $defaultQuery = (new ProductCandidateSelector())->buildQuery($product); ?>
                    <tr>
                        <td><input class="lpi-product-checkbox" type="checkbox" name="product_ids[]" value="<?= (int)$productId ?>" checked></td>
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
                        <td><input class="adm-input" style="width:100%;min-width:220px" type="text" name="query_overrides[<?= (int)$productId ?>]" value="<?= $h($selected['query_override'] ?? '') ?>" placeholder="<?= $h($defaultQuery) ?>" maxlength="300"></td>
                        <td><button class="adm-btn" type="submit" form="lpi-selection-remove" name="product_id" value="<?= (int)$productId ?>">Удалить</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
        <form method="post" action="<?= $h($actionUrl) ?>#lpi-selection" id="lpi-selection-remove">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="selection_remove">
        </form>
        <form method="post" action="<?= $h($actionUrl) ?>#lpi-selection">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="selection_clear">
            <input class="adm-btn" type="submit" value="Очистить список для поиска">
        </form>
    <?php endif; ?>
</div>
