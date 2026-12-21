<?php if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();
CModule::IncludeModule('sale');
CModule::IncludeModule('iblock');
require_once($_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/init_pricing.php');

if (!defined('CART_TTL_SECONDS')) define('CART_TTL_SECONDS', 2 * 3600);

$isMgr = isManager();

// Получаем корзину
$items = [];
$bRes = CSaleBasket::GetList(
    ['NAME' => 'ASC'],
    ['FUSER_ID' => CSaleBasket::GetBasketUserID(), 'ORDER_ID' => 'NULL', 'LID' => SITE_ID]
);

$totalSum = 0;
$totalClientSum = 0;
$totalQty = 0;
$totalQtyAll = 0;
$cartMaxDeliveryDays = -1;
$cartMaxDeliveryText = '';
$hasSupplierItem = false;
$hasNonReturnableItem = false;

while ($b = $bRes->Fetch()) {
    $b['PRICE_NUM'] = (float)$b['PRICE'];
    $b['QTY'] = (int)$b['QUANTITY'];
    $b['SUM_NUM'] = $b['PRICE_NUM'] * $b['QTY'];
    $b['PRICE_FMT'] = formatRub($b['PRICE_NUM']);
    $b['SUM_FMT'] = formatRub($b['SUM_NUM']);
    $b['URL'] = $b['DETAIL_PAGE_URL'] ?? '#';

    // Свойства позиции, положенные order_from_supplier.php / basket_recheck.php —
    // артикул/бренд/поставщик/склад/срок доставки/остаток/кратность/время подтверждения (TTL).
    $props = [];
    $propsRes = CSaleBasket::GetPropsList([], ['BASKET_ID' => $b['ID']]);
    while ($pr = $propsRes->Fetch()) {
        $props[$pr['CODE']] = $pr['VALUE'];
    }
    $b['PROPS'] = $props;

    $supplierCode = $props['SUPPLIER_NAME'] ?? '';
    $b['SUPPLIER_CODE'] = $supplierCode;
    $b['MULTIPLICITY'] = max(1, (int)($props['SUPPLIER_MULTIPLICITY'] ?? 1));
    $b['ARTICLE'] = $props['SUPPLIER_ARTICLE'] ?? '';
    $b['BRAND']   = $props['SUPPLIER_BRAND'] ?? '';
    if ($supplierCode !== '') $hasSupplierItem = true;

    // Менеджер видит в корзине закупочную цену (см. getDisplayPrice() —
    // $b['PRICE'] для него уже и есть закупочная), поэтому отдельно считаем
    // клиентскую по SUPPLIER_PRICE_BASE — только у заказных позиций от
    // поставщика, для товара своего склада отдельной клиентской формулы нет.
    $b['CLIENT_PRICE_NUM'] = null;
    $b['CLIENT_SUM_NUM']   = null;
    if ($isMgr && $supplierCode !== '' && isset($props['SUPPLIER_PRICE_BASE'])) {
        $b['CLIENT_PRICE_NUM'] = getClientPrice((float)$props['SUPPLIER_PRICE_BASE']);
        $b['CLIENT_SUM_NUM']   = $b['CLIENT_PRICE_NUM'] * $b['QTY'];
        $b['CLIENT_PRICE_FMT'] = formatRub($b['CLIENT_PRICE_NUM']);
        $b['CLIENT_SUM_FMT']   = formatRub($b['CLIENT_SUM_NUM']);
    }

    // Возможность возврата — только у заказных позиций от поставщика (напр.
    // ПартКом: flagReturnImpossible в ответе API), у товара своего склада
    // свойства нет — считаем его возвратным по умолчанию.
    $b['RETURNABLE'] = ($props['SUPPLIER_RETURNABLE'] ?? 'Y') !== 'N';
    if (!$b['RETURNABLE']) $hasNonReturnableItem = true;

    // Товар со своего склада (не заказная позиция от поставщика) — своих
    // артикула/бренда в свойствах корзины нет, берём их прямо с элемента каталога.
    // GetProperty() не умеет массив значений в фильтре CODE (падает при попытке
    // экранировать его как строку) — поэтому два отдельных вызова, а не один с IN.
    if (($b['ARTICLE'] === '' || $b['BRAND'] === '') && $b['PRODUCT_ID'] > 0) {
        $bProductIblockId = resolveProductIblockId($b['PRODUCT_ID']);
    }
    if ($b['ARTICLE'] === '' && $b['PRODUCT_ID'] > 0 && $bProductIblockId > 0) {
        $artRes = CIBlockElement::GetProperty($bProductIblockId, $b['PRODUCT_ID'], [], ['CODE' => 'CML2_ARTICLE']);
        if ($artRow = $artRes->Fetch()) {
            $b['ARTICLE'] = (string)($artRow['VALUE'] ?? '');
        }
    }
    if ($b['BRAND'] === '' && $b['PRODUCT_ID'] > 0 && $bProductIblockId > 0) {
        $brandRes = CIBlockElement::GetProperty($bProductIblockId, $b['PRODUCT_ID'], [], ['CODE' => 'CML2_MANUFACTURER']);
        if ($brandRow = $brandRes->Fetch()) {
            // Список (тип L) — читаемое значение в VALUE_ENUM, VALUE у него ID enum'а.
            $b['BRAND'] = (string)($brandRow['VALUE_ENUM'] ?? $brandRow['VALUE'] ?? '');
        }
    }

    $articleBrandParts = [];
    if ($b['BRAND'] !== '')   $articleBrandParts[] = 'Бренд: <b>' . htmlspecialchars($b['BRAND']) . '</b>';
    if ($b['ARTICLE'] !== '') $articleBrandParts[] = 'Артикул: <b>' . htmlspecialchars($b['ARTICLE']) . '</b>';
    $b['ARTICLE_BRAND_HTML'] = implode(' &middot; ', $articleBrandParts);

    $supplierLabel = $supplierCode;
    if ($supplierCode !== '' && function_exists('getSupplierFactory')) {
        $conn = getSupplierFactory()->get($supplierCode);
        if ($conn) $supplierLabel = $conn->getName();
    }
    $b['SUPPLIER_LABEL'] = $supplierLabel;

    $deliveryLabel = $props['SUPPLIER_DELIVERY_LABEL'] ?? '';
    $deliveryTime  = $props['SUPPLIER_DELIVERY_TIME'] ?? '';
    $deliveryDays  = isset($props['SUPPLIER_DELIVERY_DAYS']) ? (int)$props['SUPPLIER_DELIVERY_DAYS'] : null;
    if ($deliveryLabel !== '') {
        $b['DELIVERY_TEXT'] = $deliveryLabel . ($deliveryTime !== '' ? ' ' . $deliveryTime : '');
    } elseif ($deliveryDays !== null && $deliveryDays >= 0) {
        $b['DELIVERY_TEXT'] = $deliveryDays . ' дн.';
    } else {
        $b['DELIVERY_TEXT'] = '';
    }
    // Срок доставки заказа = максимальный (самый долгий) срок среди позиций —
    // раньше всех остальных курьер приехать не может.
    if ($deliveryDays !== null && $deliveryDays >= 0 && $deliveryDays > $cartMaxDeliveryDays) {
        $cartMaxDeliveryDays = $deliveryDays;
        $cartMaxDeliveryText = $b['DELIVERY_TEXT'];
    }

    $addedAt = isset($props['SUPPLIER_ADDED_AT']) ? (int)$props['SUPPLIER_ADDED_AT'] : 0;
    $b['ADDED_AT'] = $addedAt;
    // Позиции без ADDED_AT (положены до введения TTL) не считаем устаревшими,
    // чтобы не ломать уже лежащее в корзинах.
    $b['IS_STALE'] = $addedAt > 0 && (time() - $addedAt) > CART_TTL_SECONDS;

    // Чекбокс позиции — своё свойство CART_SELECTED ('Y'/'N', см.
    // ajax/basket.php, action=select) — штатного DELAY_BUY на этом проекте
    // нет. Неотмеченные позиции остаются в корзине как есть, просто не
    // попадают в заказ (фильтр в order_create_handler.php).
    $b['SELECTED'] = ($props['CART_SELECTED'] ?? 'Y') !== 'N';

    $totalQtyAll += $b['QTY'];
    if ($b['SELECTED']) {
        $totalSum += $b['SUM_NUM'];
        // Клиентская сумма по позиции без своей формулы (товар своего склада) —
        // берём как есть, наравне с закупочной: разница копится только там, где
        // мы реально знаем и закупку, и клиентскую цену (заказные позиции).
        $totalClientSum += $b['CLIENT_SUM_NUM'] ?? $b['SUM_NUM'];
        $totalQty += $b['QTY'];
    }
    $items[] = $b;
}

$totalFmt = formatRub($totalSum);
$totalClientFmt = formatRub($totalClientSum);
// Страница корзины и так уже посчитала реальное количество товаров —
// заодно подравниваем кэш счётчика в шапке (header.php), если он разошёлся
// с БД (несколько вкладок/устройств, изменения в админке и т.п.). В шапке
// считаем все позиции корзины, а не только отмеченные чекбоксом.
$_SESSION['CART_QTY'] = $totalQtyAll;
// Корзина целиком из товаров нашего склада (нет ни одной заказной позиции
// от поставщика) — забрать можно сегодня же, без ожидания поставки.
if (!empty($items) && !$hasSupplierItem) {
    $cartDeliveryFmt = 'Доступен к самовывозу сегодня';
} elseif ($cartMaxDeliveryText !== '') {
    $cartDeliveryFmt = $cartMaxDeliveryText;
} else {
    $cartDeliveryFmt = 'Рассчитывается при оформлении';
}
?>

<?php if (empty($items)): ?>
<div class="cart-page">
    <h1 class="cart-page__title">Корзина</h1>
    <div class="cart-empty">
        <div class="cart-empty__icon"><svg class="icon"><use href="#icon-cart"></use></svg></div>
        <h2>Ваша корзина пуста</h2>
        <p>Перейдите в каталог, чтобы найти нужные запчасти</p>
        <a href="/catalog/" class="btn btn--primary">Перейти в каталог</a>
    </div>
</div>
<?php else: ?>
<div class="cart-page">
    <div class="cart-page__head">
        <h1 class="cart-page__title">Корзина</h1>
        <button type="button" id="cart-clear-btn" class="cart-clear-btn">Очистить корзину</button>
    </div>
    <label class="cart-select-all">
        <input type="checkbox" id="cart-select-all-cb" <?= $totalQty > 0 && $totalQty === $totalQtyAll ? 'checked' : '' ?>>
        Выбрать все (<?= count($items) ?>)
    </label>
    <?php if ($hasNonReturnableItem): ?>
    <div class="cart-notice cart-notice--warn">
        <svg class="icon"><use href="#icon-alert"></use></svg>
        В корзине есть товар, который не подлежит возврату. При оформлении заказа потребуется подтвердить, что вы с этим ознакомлены.
    </div>
    <?php endif; ?>
    <div class="cart-layout">
        <div class="cart-items">
            <?php foreach ($items as $item):
                $searchUrl = ($item['ARTICLE'] !== '')
                    ? '/search/?q=' . urlencode($item['ARTICLE']) . '&brand=' . urlencode($item['BRAND']) . '&number=' . urlencode($item['ARTICLE'])
                    : '/search/';
            ?>
            <div class="cart-item<?= $item['IS_STALE'] ? ' cart-item--stale' : '' ?><?= !$item['SELECTED'] ? ' cart-item--unselected' : '' ?>" id="basket-row-<?= $item['ID'] ?>"
                 data-added-at="<?= (int)$item['ADDED_AT'] ?>" data-search-url="<?= htmlspecialchars($searchUrl) ?>">
                <div class="cart-item__select">
                    <input type="checkbox" class="cart-item-cb" id="cb-<?= $item['ID'] ?>" data-id="<?= $item['ID'] ?>" <?= $item['SELECTED'] ? 'checked' : '' ?>>
                </div>
                <div class="cart-item__info">
                    <a href="<?= $item['URL'] ?>" class="cart-item__name"><?= htmlspecialchars($item['NAME']) ?></a>
                    <?php if ($item['ARTICLE_BRAND_HTML'] !== ''): ?>
                    <div class="cart-item__article"><?= $item['ARTICLE_BRAND_HTML'] ?></div>
                    <?php endif; ?>
                    <?php if (!$item['RETURNABLE']): ?>
                    <div class="cart-item__no-return"><svg class="icon"><use href="#icon-x-circle"></use></svg> Товар не подлежит возврату</div>
                    <?php endif; ?>
                    <?php if ($item['CLIENT_PRICE_NUM'] !== null): ?>
                    <div class="cart-item__price-unit">Закуп: <?= $item['PRICE_FMT'] ?> / шт. &middot; Клиент: <?= $item['CLIENT_PRICE_FMT'] ?> / шт.</div>
                    <?php else: ?>
                    <div class="cart-item__price-unit"><?= $item['PRICE_FMT'] ?> / шт.</div>
                    <?php endif; ?>
                    <?php if ($item['SUPPLIER_CODE'] !== ''): ?>
                    <div class="cart-item__meta">
                        <?php if ($isMgr): ?>
                            Поставщик: <?= htmlspecialchars($item['SUPPLIER_LABEL']) ?><?php if (!empty($item['PROPS']['SUPPLIER_WAREHOUSE'])): ?> · Склад: <?= htmlspecialchars($item['PROPS']['SUPPLIER_WAREHOUSE']) ?><?php endif; ?><?php if ($item['DELIVERY_TEXT'] !== ''): ?> · Доставка: <?= htmlspecialchars($item['DELIVERY_TEXT']) ?><?php endif; ?>
                        <?php elseif ($item['DELIVERY_TEXT'] !== ''): ?>
                            Доставка: <?= htmlspecialchars($item['DELIVERY_TEXT']) ?>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="cart-item__stale-banner">
                        Информация могла устареть
                        <button type="button" class="cart-item__recheck-btn" data-recheck-id="<?= $item['ID'] ?>">Обновить</button>
                    </div>
                    <div class="cart-item__recheck-result" id="recheck-<?= $item['ID'] ?>"></div>
                </div>
                <div class="cart-item__qty">
                    <button type="button" class="cart-qty-btn" onclick="basketChange(<?= $item['ID'] ?>, -<?= $item['MULTIPLICITY'] ?>)">−</button>
                    <input type="number" class="cart-qty-input" id="qty-<?= $item['ID'] ?>"
                           value="<?= $item['QTY'] ?>" min="<?= $item['MULTIPLICITY'] ?>" max="999" step="<?= $item['MULTIPLICITY'] ?>"
                           onchange="basketSet(<?= $item['ID'] ?>, this.value)">
                    <button type="button" class="cart-qty-btn" onclick="basketChange(<?= $item['ID'] ?>, <?= $item['MULTIPLICITY'] ?>)">+</button>
                </div>
                <div class="cart-item__price">
                    <div class="cart-item__sum" id="sum-<?= $item['ID'] ?>"><?= $item['SUM_FMT'] ?></div>
                    <?php if ($item['CLIENT_PRICE_NUM'] !== null): ?>
                    <div class="cart-item__sum-label">закуп</div>
                    <div class="cart-item__sum cart-item__sum--client" id="sum-client-<?= $item['ID'] ?>"><?= $item['CLIENT_SUM_FMT'] ?></div>
                    <div class="cart-item__sum-label">клиент</div>
                    <?php endif; ?>
                </div>
                <button class="cart-item__remove" onclick="basketDelete(<?= $item['ID'] ?>)" title="Удалить"><svg class="icon"><use href="#icon-x"></use></svg></button>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="cart-sidebar">
            <div class="cart-summary">
                <h3 class="cart-summary__title">Ваш заказ</h3>
                <div class="cart-summary__rows">
                    <div class="cart-summary__row">
                        <span>Товары (<span id="cart-count"><?= $totalQty ?></span> шт.)</span>
                        <span id="cart-subtotal"><?= $totalFmt ?></span>
                    </div>
                    <div class="cart-summary__row">
                        <span>Доставка</span>
                        <span><?= htmlspecialchars($cartDeliveryFmt) ?></span>
                    </div>
                </div>
                <div class="cart-summary__total">
                    <span><?= $isMgr ? 'Итого (закупка)' : 'Итого' ?></span>
                    <span id="cart-total"><?= $totalFmt ?></span>
                </div>
                <?php if ($isMgr): ?>
                <div class="cart-summary__row cart-summary__row--client">
                    <span>Клиентская сумма</span>
                    <span id="cart-subtotal-client"><?= $totalClientFmt ?></span>
                </div>
                <?php endif; ?>
                <a href="/order/" id="checkout-link" class="btn btn--primary btn--lg btn--block">Перейти к оформлению</a>
                <a href="/catalog/" class="btn btn--outline btn--block" style="margin-top:10px;">Продолжить покупки</a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<style>
.cart-page { max-width: 1240px; margin: 0 auto; padding: 30px 20px; font-family: var(--font); }
.cart-page__head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 30px; }
.cart-page__title { font-size: 32px; font-weight: 800; color: var(--black); letter-spacing: -0.02em; }
.cart-clear-btn {
    background: transparent; border: 1px solid var(--border); color: var(--gray);
    border-radius: 999px; padding: 10px 18px; font-size: 13px; font-weight: 700;
    cursor: pointer; transition: all var(--transition);
}
.cart-clear-btn:hover { border-color: var(--red); color: var(--red); background: #fdecec; }
.cart-clear-btn:disabled { opacity: 0.6; cursor: default; }

.cart-select-all {
    display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600;
    color: var(--gray); margin: -14px 0 16px; cursor: pointer; user-select: none;
}
.cart-select-all input { width: 17px; height: 17px; cursor: pointer; accent-color: var(--blue); }

.cart-item__select { flex-shrink: 0; display: flex; align-items: center; }
.cart-item-cb { width: 18px; height: 18px; cursor: pointer; accent-color: var(--blue); }

.cart-item--unselected .cart-item__info,
.cart-item--unselected .cart-item__price { opacity: 0.5; }
.cart-empty { text-align: center; padding: 80px 20px; }
.cart-empty__icon { font-size: 60px; margin-bottom: 14px; opacity: 0.6; }
.cart-empty h2 { font-size: 18px; font-weight: 700; margin-bottom: 6px; color: var(--black); }
.cart-empty p { color: var(--gray); margin-bottom: 20px; font-size: 14px; }

.cart-layout { display: grid; grid-template-columns: 1fr 380px; gap: 20px; align-items: start; }
@media (max-width: 900px) { .cart-layout { grid-template-columns: 1fr; } }

.cart-items { display: flex; flex-direction: column; gap: 10px; }

.cart-item {
    display: flex; align-items: center; gap: 16px;
    background: var(--white); border: 1px solid var(--border);
    border-radius: 20px; padding: 20px 24px;
    transition: box-shadow var(--transition), border-color var(--transition);
}
.cart-item:hover { box-shadow: var(--shadow); border-color: rgba(102,139,234,0.35); }

.cart-item__info { flex: 1; min-width: 0; }
.cart-item__name { font-size: 14px; font-weight: 700; color: var(--black); text-decoration: none; display: block; line-height: 1.4; overflow-wrap: break-word; }
.cart-item__name:hover { color: var(--blue); }
.cart-item__article { font-size: 12px; color: var(--gray); margin-top: 4px; }
.cart-item__price-unit { font-size: 12px; color: var(--gray-light); margin-top: 4px; }
.cart-item__meta { font-size: 12px; color: var(--gray); margin-top: 4px; }
.cart-item__no-return { display: flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 700; color: var(--red); margin-top: 6px; }
.cart-item__no-return .icon { width: 14px; height: 14px; }

.cart-notice { display: flex; align-items: center; gap: 10px; border-radius: var(--radius); padding: 12px 16px; font-size: 13px; margin-bottom: 16px; }
.cart-notice .icon { width: 18px; height: 18px; flex-shrink: 0; }
.cart-notice--warn { background: #fff5e6; color: #8a5300; }

.cart-item__stale-banner { display: none; align-items: center; gap: 10px; margin-top: 8px; font-size: 12px; color: #a15c00; }
.cart-item--stale .cart-item__stale-banner { display: flex; }
.cart-item--stale .cart-item__name,
.cart-item--stale .cart-item__article,
.cart-item--stale .cart-item__price-unit,
.cart-item--stale .cart-item__meta,
.cart-item--stale .cart-item__price { opacity: 0.45; }
.cart-item--stale .cart-qty-btn,
.cart-item--stale .cart-qty-input { pointer-events: none; opacity: 0.45; }
.cart-item__recheck-btn {
    border: 1px solid #a15c00; background: #fff8ec; color: #a15c00; border-radius: 6px;
    padding: 4px 10px; font-size: 12px; font-weight: 700; cursor: pointer;
}
.cart-item__recheck-btn:hover { background: #ffefd1; }
.cart-item__recheck-btn:disabled { opacity: 0.6; cursor: default; }

.cart-item__recheck-result { font-size: 13px; margin-top: 10px; }
.cart-item__recheck-result:empty { display: none; }
.cart-item__recheck-result .rr-box { border-radius: var(--radius); padding: 12px 14px; }
.cart-item__recheck-result .rr-box--ok { background: #eafaf0; color: #1a7a3e; }
.cart-item__recheck-result .rr-box--warn { background: #fff5e6; color: #8a5300; }
.cart-item__recheck-result .rr-box--err { background: #fdecec; color: #a12626; }
.cart-item__recheck-result .rr-diff { margin: 6px 0; }
.cart-item__recheck-result .rr-actions { display: flex; gap: 8px; margin-top: 10px; }
.cart-item__recheck-result .rr-btn {
    border-radius: 6px; padding: 6px 14px; font-size: 12px; font-weight: 700; cursor: pointer; border: 1px solid transparent;
}
.cart-item__recheck-result .rr-btn--accept { background: var(--blue); color: #fff; }
.cart-item__recheck-result .rr-btn--remove { background: transparent; border-color: currentColor; }
.cart-item__recheck-result .rr-btn--search { background: var(--blue); color: #fff; text-decoration: none; display: inline-block; }

.cart-item__qty { display: flex; align-items: center; flex-shrink: 0; }
.cart-qty-btn {
    width: 34px; height: 34px; border: 1px solid var(--border); background: var(--bg);
    font-size: 16px; font-weight: 700; cursor: pointer; transition: background var(--transition);
    display: flex; align-items: center; justify-content: center; user-select: none; color: var(--black);
}
.cart-qty-btn:first-child { border-radius: 999px 0 0 999px; }
.cart-qty-btn:last-child { border-radius: 0 999px 999px 0; }
.cart-qty-btn:hover { background: var(--bg-dark); }
.cart-qty-input {
    width: 46px; height: 34px; border: 1px solid var(--border); border-left: none; border-right: none;
    text-align: center; font-size: 14px; font-weight: 700; padding: 6px; font-family: var(--font);
    -moz-appearance: textfield;
}
.cart-qty-input::-webkit-outer-spin-button,
.cart-qty-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }

.cart-item__price { text-align: right; flex-shrink: 0; min-width: 110px; }
.cart-item__sum { font-size: 17px; font-weight: 800; color: var(--black); }
.cart-item__sum--client { font-size: 14px; font-weight: 700; color: var(--gray); margin-top: 6px; }
.cart-item__sum-label { font-size: 11px; color: var(--gray-light); }
.cart-item__sum-label:first-of-type { margin-top: 2px; }

.cart-item__remove {
    background: none; border: none; font-size: 18px; color: var(--gray-light);
    cursor: pointer; padding: 8px; transition: color var(--transition); flex-shrink: 0;
    line-height: 1;
}
.cart-item__remove:hover { color: var(--red); }

.cart-sidebar { position: sticky; top: calc(var(--header-h, 72px) + 16px); }
.cart-summary {
    background: var(--white); border: 1px solid var(--border);
    border-radius: 24px; padding: 26px; box-shadow: var(--shadow);
}
.cart-summary__title { font-size: 20px; font-weight: 800; margin-bottom: 20px; color: var(--black); }
.cart-summary__rows { display: flex; flex-direction: column; gap: 12px; margin-bottom: 16px; }
.cart-summary__row { display: flex; justify-content: space-between; font-size: 14px; color: var(--gray); }
.cart-summary__row--client { color: var(--blue); font-weight: 700; margin: -10px 0 20px; }
.cart-summary__total {
    display: flex; justify-content: space-between; font-size: 18px; font-weight: 800;
    padding-top: 16px; border-top: 1px solid var(--border); margin-bottom: 20px; color: var(--black);
}

.btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; font-weight: 700; border-radius: 999px; cursor: pointer; text-decoration: none; border: 1px solid transparent; transition: all var(--transition); font-family: var(--font); line-height: 1.2; font-size: 14px; }
.btn--primary { background: var(--blue); color: #fff; border-color: var(--blue); box-shadow: 0 6px 16px rgba(102,139,234,0.28); padding: 14px 24px; }
.btn--primary:hover { background: var(--blue-dark); border-color: var(--blue-dark); color: #fff; }
.btn--outline { background: transparent; color: var(--blue); border: 1.5px solid var(--border); padding: 12px 24px; }
.btn--outline:hover { border-color: var(--blue); color: var(--blue-dark); background: rgba(102,139,234,0.08); }
.btn--lg { padding: 14px 32px; font-size: 16px; }
.btn--block { display: flex; width: 100%; }

/* На узких экранах строке .cart-item не хватало ширины: чекбокс + фикс. блок
   количества (114px) + фикс. блок суммы (110px) + кнопка удаления теснили
   название товара почти до нуля, и текст вылезал за карточку. Раскладываем
   карточку в 2 ряда: [чекбокс] [название] [удалить] / [количество] [сумма]. */
@media (max-width: 640px) {
    .cart-item {
        display: grid;
        grid-template-columns: auto 1fr auto;
        grid-template-areas:
            "select info remove"
            "qty    qty  price";
        gap: 10px 12px;
        padding: 14px 16px;
    }
    .cart-item__select { grid-area: select; align-self: start; }
    .cart-item__info { grid-area: info; min-width: 0; }
    .cart-item__remove { grid-area: remove; align-self: start; }
    .cart-item__qty { grid-area: qty; justify-self: start; }
    .cart-item__price { grid-area: price; justify-self: end; text-align: right; min-width: 0; }
}
</style>

<script>
// Как formatRub() в init_pricing.php: копейки — только если они есть.
function rubFmt(v) {
    v = Math.round(parseFloat(v) * 100) / 100;
    var dec = (Math.abs(v - Math.round(v)) >= 0.005) ? 2 : 0;
    return v.toLocaleString('ru-RU', {minimumFractionDigits: dec, maximumFractionDigits: dec}) + ' ₽';
}
function basketChange(id, delta) {
    var input = document.getElementById('qty-' + id);
    var min = parseInt(input.getAttribute('min'), 10) || 1;
    var val = parseInt(input.value, 10) || min;
    val += delta;
    if (val < min) val = min;
    if (val > 999) val = 999;
    input.value = val;
    basketUpdate(id, val);
}

function basketSet(id, val) {
    var input = document.getElementById('qty-' + id);
    var min = parseInt(input.getAttribute('min'), 10) || 1;
    val = parseInt(val, 10) || min;
    if (val < min) val = min;
    if (val > 999) val = 999;
    input.value = val;
    basketUpdate(id, val);
}

function basketUpdate(id, qty) {
    var input = document.getElementById('qty-' + id);
    if (input) input.disabled = true;

    fetch('/ajax/basket.php?action=update&id=' + id + '&quantity=' + qty)
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (input) input.disabled = false;
            if (d.status === 'ok') {
                if (input && d.quantity !== null && d.quantity !== undefined) input.value = d.quantity;
                var sumEl = document.getElementById('sum-' + id);
                if (sumEl && d.itemSum) sumEl.textContent = d.itemSum;
                var sumClientEl = document.getElementById('sum-client-' + id);
                if (sumClientEl && d.itemClientSum) sumClientEl.textContent = d.itemClientSum;
                var totalEl = document.getElementById('cart-total');
                if (totalEl && d.totalSum) totalEl.textContent = d.totalSum;
                var subtotalEl = document.getElementById('cart-subtotal');
                if (subtotalEl && d.totalSum) subtotalEl.textContent = d.totalSum;
                var subtotalClientEl = document.getElementById('cart-subtotal-client');
                if (subtotalClientEl && d.totalClientSum) subtotalClientEl.textContent = d.totalClientSum;
                var countEl = document.getElementById('cart-count');
                if (countEl && d.totalQty !== undefined) countEl.textContent = d.totalQty;
                if (window.updateCartBadge && d.totalQtyAll !== undefined) window.updateCartBadge(d.totalQtyAll);
            }
        })
        .catch(function() {
            if (input) input.disabled = false;
        });
}

function applySelectionTotals(d) {
    var totalEl = document.getElementById('cart-total');
    if (totalEl && d.totalSum) totalEl.textContent = d.totalSum;
    var subtotalEl = document.getElementById('cart-subtotal');
    if (subtotalEl && d.totalSum) subtotalEl.textContent = d.totalSum;
    var subtotalClientEl = document.getElementById('cart-subtotal-client');
    if (subtotalClientEl && d.totalClientSum) subtotalClientEl.textContent = d.totalClientSum;
    var countEl = document.getElementById('cart-count');
    if (countEl && d.totalQty !== undefined) countEl.textContent = d.totalQty;
    if (window.updateCartBadge && d.totalQtyAll !== undefined) window.updateCartBadge(d.totalQtyAll);
}

function basketSelect(id, checked) {
    return fetch('/ajax/basket.php?action=select&id=' + id + '&value=' + (checked ? 'Y' : 'N'))
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (d.status === 'ok') applySelectionTotals(d);
            else showToast('Ошибка: ' + (d.message || 'не удалось пересчитать корзину'));
            return d;
        })
        .catch(function(err) {
            showToast('Ошибка запроса: ' + err);
        });
}

document.querySelectorAll('.cart-item-cb').forEach(function(cb) {
    cb.addEventListener('change', function() {
        var row = document.getElementById('basket-row-' + this.getAttribute('data-id'));
        if (row) row.classList.toggle('cart-item--unselected', !this.checked);
        basketSelect(this.getAttribute('data-id'), this.checked).then(function() {
            syncSelectAllCheckbox();
        });
    });
});

function syncSelectAllCheckbox() {
    var all = document.getElementById('cart-select-all-cb');
    if (!all) return;
    var boxes = document.querySelectorAll('.cart-item-cb');
    var checkedCount = document.querySelectorAll('.cart-item-cb:checked').length;
    all.checked = boxes.length > 0 && checkedCount === boxes.length;
}

var selectAllCb = document.getElementById('cart-select-all-cb');
if (selectAllCb) {
    selectAllCb.addEventListener('change', function() {
        var checked = this.checked;
        fetch('/ajax/basket.php?action=selectAll&value=' + (checked ? 'Y' : 'N'))
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (d.status !== 'ok') { showToast('Ошибка: ' + (d.message || 'не удалось пересчитать корзину')); return; }
                document.querySelectorAll('.cart-item-cb').forEach(function(cb) {
                    cb.checked = checked;
                    var row = document.getElementById('basket-row-' + cb.getAttribute('data-id'));
                    if (row) row.classList.toggle('cart-item--unselected', !checked);
                });
                applySelectionTotals(d);
            })
            .catch(function() {
                showToast('Не удалось пересчитать корзину, попробуйте ещё раз');
            });
    });
}

function basketDelete(id) {
    if (!confirm('Удалить товар из корзины?')) return;
    var row = document.getElementById('basket-row-' + id);
    if (row) row.style.opacity = '0.4';

    fetch('/ajax/basket.php?action=delete&id=' + id)
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (d.status === 'ok') location.reload();
        })
        .catch(function() { location.reload(); });
}

var clearBtn = document.getElementById('cart-clear-btn');
if (clearBtn) {
    clearBtn.addEventListener('click', function() {
        if (!confirm('Очистить корзину полностью?')) return;
        clearBtn.disabled = true;
        fetch('/ajax/basket.php?action=clear')
            .then(function(r) { return r.json(); })
            .then(function() { location.reload(); })
            .catch(function() { location.reload(); });
    });
}

// ===== TTL корзины (2ч) и ревалидация через API поставщика =====
var CART_TTL_MS = <?= CART_TTL_SECONDS ?> * 1000;

function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
}

function refreshStaleClasses() {
    var now = Date.now();
    document.querySelectorAll('.cart-item[data-added-at]').forEach(function(row) {
        var addedAt = parseInt(row.getAttribute('data-added-at'), 10);
        if (!addedAt) return; // позиции без TTL (добавлены до введения фичи) не помечаем
        var stale = (now - addedAt * 1000) > CART_TTL_MS;
        row.classList.toggle('cart-item--stale', stale);
    });
}
refreshStaleClasses();
setInterval(refreshStaleClasses, 60000);

function fmtDelivery(label, time) {
    if (!label) return '—';
    return label + (time ? ' ' + time : '');
}

document.addEventListener('click', function(e) {
    var btn = e.target.closest && e.target.closest('.cart-item__recheck-btn');
    if (btn) {
        recheckItem(btn.getAttribute('data-recheck-id'), 'check', btn);
        return;
    }

    var acceptBtn = e.target.closest && e.target.closest('.rr-btn--accept');
    if (acceptBtn) {
        recheckItem(acceptBtn.getAttribute('data-id'), 'apply', acceptBtn);
        return;
    }

    var removeBtn = e.target.closest && e.target.closest('.rr-btn--remove');
    if (removeBtn) {
        basketDelete(removeBtn.getAttribute('data-id'));
        return;
    }
});

function recheckItem(id, mode, triggerBtn) {
    if (triggerBtn) triggerBtn.disabled = true;
    var resultEl = document.getElementById('recheck-' + id);

    fetch('/local/ajax/basket_recheck.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'id=' + encodeURIComponent(id) + '&mode=' + encodeURIComponent(mode)
    }).then(function(r) { return r.json(); }).then(function(d) {
        if (triggerBtn) triggerBtn.disabled = false;
        var row = document.getElementById('basket-row-' + id);

        if (d.status === 'unchanged') {
            if (row) {
                row.setAttribute('data-added-at', d.added_at);
                row.classList.remove('cart-item--stale');
            }
            if (resultEl) resultEl.innerHTML = '<div class="rr-box rr-box--ok">Актуально, изменений нет.</div>';
            setTimeout(function() { if (resultEl) resultEl.innerHTML = ''; }, 4000);
            return;
        }

        if (d.status === 'changed') {
            var prev = d.previous, cur = d.current;
            var lines = '';
            if (Math.abs((cur.price||0) - (prev.price||0)) > 0.01) {
                lines += '<div class="rr-diff">Цена: было ' + rubFmt(prev.price) + ' → стало ' + rubFmt(cur.price) + '</div>';
            }
            if (cur.delivery_days !== prev.delivery_days) {
                lines += '<div class="rr-diff">Доставка: было ' + esc(fmtDelivery(prev.delivery_label, prev.delivery_time)) + ' → стало ' + esc(fmtDelivery(cur.delivery_label, cur.delivery_time)) + '</div>';
            }
            if (cur.qty_avail < d.qty_requested) {
                lines += '<div class="rr-diff">В наличии у поставщика: ' + cur.qty_avail + ' шт. (в корзине ' + d.qty_requested + ' шт.)</div>';
            }
            if (resultEl) resultEl.innerHTML = '<div class="rr-box rr-box--warn">Условия изменились.' + lines
                + '<div class="rr-actions">'
                + '<button type="button" class="rr-btn rr-btn--accept" data-id="' + id + '">Принять новые условия</button>'
                + '<button type="button" class="rr-btn rr-btn--remove" data-id="' + id + '">Удалить из корзины</button>'
                + '</div></div>';
            return;
        }

        if (d.status === 'not_found') {
            if (resultEl) resultEl.innerHTML = '<div class="rr-box rr-box--err">Товара нет в наличии у поставщика.'
                + '<div class="rr-actions">'
                + '<a href="' + esc(d.search_url) + '" class="rr-btn rr-btn--search">Повторить поиск</a>'
                + '<button type="button" class="rr-btn rr-btn--remove" data-id="' + id + '">Удалить из корзины</button>'
                + '</div></div>';
            return;
        }

        if (d.status === 'ok') return; // apply прошёл успешно — страница перезагрузится ниже

        if (resultEl) resultEl.innerHTML = '<div class="rr-box rr-box--err">' + esc(d.message || 'Не удалось обновить данные') + '</div>';
    }).then(function() {
        if (mode === 'apply') {
            // Успешное принятие новых условий — проще перерисовать всю корзину,
            // т.к. меняются цена/сумма/итоги/срок и, возможно, количество.
            location.reload();
        }
    }).catch(function() {
        if (triggerBtn) triggerBtn.disabled = false;
        if (resultEl) resultEl.innerHTML = '<div class="rr-box rr-box--err">Ошибка соединения, попробуйте ещё раз</div>';
    });
}

var checkoutLink = document.getElementById('checkout-link');
if (checkoutLink) {
    checkoutLink.addEventListener('click', function(e) {
        e.preventDefault();

        if (document.querySelectorAll('.cart-item-cb:checked').length === 0) {
            showToast('Выберите хотя бы одну позицию для оформления');
            return;
        }
        var staleSelected = false;
        document.querySelectorAll('.cart-item-cb:checked').forEach(function(cb) {
            var row = document.getElementById('basket-row-' + cb.getAttribute('data-id'));
            if (row && row.classList.contains('cart-item--stale')) staleSelected = true;
        });
        if (staleSelected) {
            showToast('Обновите устаревшие позиции перед оформлением заказа');
            return;
        }

        // Неотмеченные чекбоксом позиции в заказ не попадут — фильтр по
        // CART_SELECTED применяется на странице /order/ и при создании заказа
        // (см. order_create_handler.php, sale.order.ajax/lider_style/template.php).
        // Сама корзина при переходе к оформлению больше не трогается — раньше
        // такие позиции временно удалялись и снимок хранился в PHP-сессии
        // (action=stashUnselected), из-за чего давно снятые с продажи позиции
        // могли неожиданно вернуться в корзину при следующем заходе на /cart/,
        // и корзина расходилась между устройствами (сессия per-браузер).
        window.location.href = checkoutLink.getAttribute('href');
    });
}

function showToast(msg) {
    var t = document.createElement('div');
    t.textContent = msg;
    t.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#2b2b2b;color:#fff;padding:12px 20px;border-radius:8px;font-size:14px;z-index:9999;box-shadow:0 4px 16px rgba(0,0,0,.2)';
    document.body.appendChild(t);
    setTimeout(function() { t.remove(); }, 4000);
}
</script>
