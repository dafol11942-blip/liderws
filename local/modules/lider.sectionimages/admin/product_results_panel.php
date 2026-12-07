<?php
if (!$foundProducts && empty($showEmptyResults)) {
    return;
}
?>
<?php if ($foundProducts): ?>
<div class="lpi-panel" id="lpi-results" data-queue-url="/local/modules/lider.sectionimages/admin/product_queue.php?lang=<?= LANGUAGE_ID ?>&image_mode=<?= $imageMode ?>">
    <h2>Результаты подбора изображений товаров</h2>
    <?php if ($imageMode === 'with_images'): ?>
        <div class="lpi-note">Включена замена существующих изображений. Сохраняйте только варианты, которые должны заменить текущее фото товара.</div>
    <?php endif; ?>
    <form method="post" action="<?= $h($actionUrl) ?>#lpi-results">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="apply">
        <div class="lpi-product-grid">
            <?php foreach ($foundProducts as $productId => $found): ?>
                <div class="lpi-product-card" data-product-id="<?= (int)$productId ?>">
                    <div class="lpi-product-card__head">
                        <input type="checkbox" name="apply_products[]" value="<?= (int)$productId ?>" id="lpi-apply-<?= (int)$productId ?>" checked>
                        <div>
                            <label class="lpi-product-card__title" for="lpi-apply-<?= (int)$productId ?>"><?= $h($found['product']['NAME']) ?></label>
                            <div class="lpi-muted">
                                #<?= (int)$productId ?> · <?= $h($found['product']['BRAND']) ?> · <?= $h($found['product']['ARTICLE']) ?>
                            </div>
                        </div>
                    </div>
                    <div class="lpi-query">
                        <?php if (($found['search_type'] ?? 'article') === 'name'): ?>
                            <strong>Подобрано по наименованию, совпадение артикула не найдено. Проверьте соответствие товара.</strong><br>
                        <?php endif; ?>
                        Запрос: <?= $h($found['query']) ?>
                    </div>
                    <div class="lpi-candidates">
                        <?php foreach ($found['candidates'] as $index => $candidate): ?>
                            <?php $previewUrl = $actionUrl . '&action=preview&product_id=' . (int)$productId . '&candidate_id=' . rawurlencode($candidate['id']); ?>
                            <label class="lpi-candidate">
                                <input type="radio" name="choices[<?= (int)$productId ?>]" value="<?= $h($candidate['id']) ?>" <?= $index === 0 ? 'checked' : '' ?>>
                                <img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==" data-preview-src="<?= $h($previewUrl) ?>" alt="">
                                <span class="lpi-candidate__title" title="<?= $h($candidate['title']) ?>"><?= $h($candidate['title']) ?></span>
                                <span class="lpi-candidate__meta">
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
                    <div class="lpi-toolbar">
                        <button class="adm-btn lpi-dismiss" type="button" data-product-id="<?= (int)$productId ?>">Ни один вариант не подходит</button>
                        <span class="lpi-dismiss-status lpi-muted" aria-live="polite"></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="lpi-toolbar">
            <input class="adm-btn adm-btn-green" type="submit" value="Сохранить выбранные изображения">
        </div>
    </form>
    <form method="post" action="<?= $h($actionUrl) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="clear_candidates">
        <input class="adm-btn" type="submit" value="Очистить результаты">
    </form>
</div>
<?php else: ?>
<div class="lpi-panel" id="lpi-results">
    <h2>Результаты подбора изображений товаров</h2>
    <p>Результаты отсутствуют. Запустите поиск для выбранных товаров.</p>
</div>
<?php endif; ?>
