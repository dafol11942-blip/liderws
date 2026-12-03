<?php
if (!$foundSections && empty($showEmptyResults)) {
    return;
}
?>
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
<?php else: ?>
<div class="lsi-panel" id="lsi-results">
    <h2>Результаты подбора</h2>
    <p>Результаты отсутствуют. Запустите поиск для выбранных разделов.</p>
</div>
<?php endif; ?>
