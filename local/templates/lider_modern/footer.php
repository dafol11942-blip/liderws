</main><!-- /main -->
<?php if (!empty($_GET['return_url'])): ?>
<div style="background:var(--bg);border-top:1px solid var(--border);border-bottom:1px solid var(--border);padding:16px 0;margin-bottom:0;">
    <div class="container">
        <a href="<?= htmlspecialchars($_GET['return_url']) ?>" class="btn btn--white" style="font-size:14px;">
            ← Назад к подбору запчастей
        </a>
    </div>
</div>
<?php endif; ?>

    <footer class="footer">
        <div class="footer__new-year-decor" aria-hidden="true">
            <img class="footer__new-year-branches" src="<?= SITE_TEMPLATE_PATH ?>/assets/images/new-year-pine.svg" alt="" loading="lazy">
            <svg class="icon footer__snowflake footer__snowflake--one"><use href="#icon-snowflake"></use></svg>
            <svg class="icon footer__snowflake footer__snowflake--two"><use href="#icon-snowflake"></use></svg>
            <svg class="icon footer__snowflake footer__snowflake--three"><use href="#icon-snowflake"></use></svg>
            <svg class="icon footer__snowflake footer__snowflake--four"><use href="#icon-snowflake"></use></svg>
        </div>
        <div class="container footer__brand">
            <img src="<?= SITE_TEMPLATE_PATH ?>/assets/images/logo.png" alt="Лидер — автотехцентр">
            <span class="footer__new-year-note"><svg class="icon" aria-hidden="true"><use href="#icon-snowflake"></use></svg> Тёплых праздников!</span>
        </div>
        <div class="container footer__grid">
            <div class="footer__col">
                <h4>Каталог</h4>
                <a href="/catalog/vaz/">Запчасти ВАЗ</a>
                <a href="/catalog/inomarki/">Запчасти для иномарок</a>
                <a href="/catalog/maslo/">Масла и жидкости</a>
                <a href="/catalog/inomarki/filtry/">Фильтры</a>
                <a href="/catalog/inomarki/tormoznaya_sistema/">Тормозные колодки</a>
                <a href="/catalog/vaz/akb/">Аккумуляторы</a>
            </div>
            <div class="footer__col">
                <h4>Покупателям</h4>
                <a href="/about/">О компании</a>
                <a href="/klientam/delivery/">Доставка</a>
                <a href="/klientam/oplata/">Оплата</a>
                <a href="/klientam/garantiya-i-vozvrat/">Гарантия и возврат</a>
                <a href="/klientam/soglashenie-o-postavke/">Соглашение на поставку</a>
                <a href="/podbor-po-vin/">Подбор по VIN</a>
                <a href="/soglasie/">Обработка персональных данных</a>
                <a href="/rekvizity/">Юридическая информация</a>
            </div>
            <div class="footer__col">
                <h4>Услуги</h4>
                <a href="/autoservice/">Автосервис</a>
                <a href="/shinomontazh/">Шиномонтаж</a>
            </div>
            <?php require_once $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/include/shop_locations.php'; ?>
            <?php foreach (getShopLocations() as $shop): ?>
            <div class="footer__col">
                <h4><a href="/shop/<?= htmlspecialchars($shop['id']) ?>/" class="footer__store-link"><?= htmlspecialchars($shop['short']) ?> <span class="footer__store-link-arrow">→</span></a></h4>
                <p><svg class="icon"><use href="#icon-pin"></use></svg> <?= htmlspecialchars($shop['address']) ?></p>
                <?php if (!empty($shop['hours'])): ?>
                <p><svg class="icon"><use href="#icon-clock"></use></svg> <?= htmlspecialchars($shop['hours']) ?></p>
                <?php endif; ?>
                <div class="footer__phone-block">
                    <?php foreach ($shop['phones'] as $phone): ?>
                    <div class="footer__phone-row">
                        <a href="tel:<?= htmlspecialchars($phone['tel']) ?>"><?= htmlspecialchars($phone['display']) ?></a>
                        <small><?= htmlspecialchars($phone['label']) ?></small>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <div class="footer__col">
                <h4>Контакты</h4>
                <p><svg class="icon"><use href="#icon-mail"></use></svg> <a href="mailto:lider-16@bk.ru" style="color:inherit;">lider-16@bk.ru</a></p>
                <p><a href="/contacts/" style="color:#fff;font-weight:700;">Все контакты и карта →</a></p>
            </div>
        </div>
        <div class="footer__bottom">
            <div class="container footer__bottom-inner">
                <p>© <?= date('Y') ?> Лидер — магазин автозапчастей в Елабуге. Все права защищены.</p>
                <div class="footer__legal-links">
                    <a href="/rekvizity/" class="footer__legal-link">Юридическая информация</a>
                    <a href="/soglasie/" class="footer__legal-link">Согласие на обработку персональных данных</a>
                </div>
            </div>
        </div>
    </footer>

    <?php require __DIR__ . '/include/cookie-consent.php'; ?>

    <button type="button" id="backToTop" class="back-to-top" title="Наверх">
        <svg class="icon"><use href="#icon-arrow-up"></use></svg>
        <span>Наверх</span>
    </button>

    <script src="<?= SITE_TEMPLATE_PATH ?>/assets/js/search-suggest.js?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . SITE_TEMPLATE_PATH . '/assets/js/search-suggest.js') ?: '1' ?>"></script>
    <script src="<?= SITE_TEMPLATE_PATH ?>/assets/js/main.js?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . SITE_TEMPLATE_PATH . '/assets/js/main.js') ?: '1' ?>"></script>
    <script src="<?= SITE_TEMPLATE_PATH ?>/assets/js/favorites.js"></script>
</body>
</html>
