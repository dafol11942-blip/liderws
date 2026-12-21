<?php
require_once __DIR__ . '/lib/autoload.php';
require_once __DIR__ . '/events/order_location_handler.php';
require_once __DIR__ . '/include/order_actions.php';
require_once __DIR__ . '/include/supply_agreement.php';
require_once __DIR__ . '/include/akb_fitment.php';
require_once __DIR__ . '/include/akb_filter.php';
require_once __DIR__ . '/include/oil_filter.php';
require_once __DIR__ . '/include/catalog_section_merges.php';

// Подписанное при оформлении Соглашение на поставку — вложением в письмо о
// новом заказе (SALE_NEW_ORDER), см. include/supply_agreement.php.
AddEventHandler("main", "OnBeforeEventAdd", "attachSupplyAgreementToOrderMail");

AddEventHandler("catalog", "OnProductUpdate", "syncInStockProperty");
AddEventHandler("catalog", "OnProductAdd", "syncInStockProperty");
AddEventHandler("catalog", "OnProductSetAvailableUpdate", "syncInStockProperty");

// Быстрый путь для заказов "под удержанием оплаты" (см. план "Оплата в
// течение 15 минут", local/php_interface/order_create_handler.php): как
// только заказ помечается оплаченным — неважно, боевым платёжным модулем в
// админке или менеджером вручную — сразу пробуем отправить его поставщику,
// не дожидаясь ближайшего прохода cron/payment_hold_sweep.php (до 1 минуты).
// Событие OnSaleOrderPaid — давний, документированный (не D7) хук модуля
// sale, сработает независимо от того, какой платёжный обработчик реально
// стоит в админке. Если по какой-то причине событие не сработает — cron всё
// равно подхватит оплаченный заказ в течение минуты, это лишь ускоритель.
AddEventHandler("sale", "OnSaleOrderPaid", "dispatchHeldOrderOnPaymentEvent");

// Письма, которые реально шлёт bxmail() (tools.php), оказались без заголовка
// Message-ID (один из классических сигналов спам-фильтров, Gmail особенно
// строг — Mail.ru такие письма пропускал, Gmail молча дропал) и с
// задвоенным To: (Bitrix кладёт получателя и в $additional_headers, и
// отдельным параметром в mail()). Чинить bxmail() в ядре нельзя — у Bitrix
// специально есть событие OnBeforePhpMail именно для правки аргументов
// перед вызовом mail(), это и есть штатная точка расширения для такого
// случая (это D7-событие, поэтому регистрируется через EventManager, а не
// через AddEventHandler/GetModuleEvents).
\Bitrix\Main\EventManager::getInstance()->addEventHandler('main', 'OnBeforePhpMail', 'fixOutgoingMailHeaders');

function fixOutgoingMailHeaders(\Bitrix\Main\Event $event)
{
    $args = $event->getParameter('arguments');
    if (!$args) return;

    $args->additional_headers = preg_replace('/^To:.*\r?\n/mi', '', (string)$args->additional_headers);

    if (stripos((string)$args->additional_headers, 'Message-ID:') === false) {
        $domain = $_SERVER['SERVER_NAME'] ?? 'liderws.ru';
        $messageId = '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
        $args->additional_headers = rtrim((string)$args->additional_headers, "\r\n") . "\r\nMessage-ID: {$messageId}\r\n";
    }
}

function dispatchHeldOrderOnPaymentEvent($orderId)
{
    try {
        $orderId = (int)$orderId;
        if (!$orderId) return;
        if (!CModule::IncludeModule('sale')) return;
        require_once __DIR__ . '/order_create_handler.php';
        if (function_exists('dispatchHeldOrderIfPaid')) {
            dispatchHeldOrderIfPaid($orderId);
        }
    } catch (\Throwable $e) {
        if (function_exists('logSupplierOrderDispatch')) {
            logSupplierOrderDispatch('OnSaleOrderPaid handler упал: ' . $e->getMessage());
        }
    }
}

function syncInStockProperty($productId)
{
    if (!CModule::IncludeModule('iblock') || !CModule::IncludeModule('catalog')) return;
    $res = CIBlockElement::GetByID($productId);
    if (!$arElement = $res->GetNext()) return;
    $iblockId = $arElement['IBLOCK_ID'];
    $propCode = 'IN_STOCK';
    $dbProps = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => $propCode]);
    if (!$arProp = $dbProps->Fetch()) return;
    // Лицензия "Малый бизнес" не поддерживает учёт по складам, разбивка
    // остатков в 1С отключена — 1С пишет только плоский QUANTITY, его и берём.
    $totalAmount = 0;
    $rsCatalogProduct = CCatalogProduct::GetList([], ['ID' => $productId], false, false, ['QUANTITY']);
    if ($arCatalogProduct = $rsCatalogProduct->Fetch()) {
        $totalAmount = (int)$arCatalogProduct['QUANTITY'];
    }
    $isYes = $totalAmount > 0;
    if ($arProp['PROPERTY_TYPE'] === 'L') {
        $targetValue = $isYes ? 'Да' : 'Нет';
        $enumList = CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => $propCode, 'VALUE' => $targetValue]);
        if ($arEnum = $enumList->GetNext()) $newValue = $arEnum['ID']; else $newValue = $targetValue;
    } else {
        $newValue = $isYes ? 'Да' : 'Нет';
    }
    CIBlockElement::SetPropertyValuesEx($productId, $iblockId, [$propCode => $newValue]);
}

// Инфоблок 42 ("Лидер Нефтяников") больше не пополняется из 1С — новый канал
// обмена умеет заводить только отдельные инфоблоки под группы номенклатуры.
// Три группы — три параллельных каталога-инфоблока без общего дерева
// разделов, поэтому URL каталога явно разводится по первому сегменту:
// /catalog/{branch}/... . Общее место (не только для catalog/index.php,
// но и для header.php — тот рендерится на каждой странице сайта, а не
// только каталожных, значит грузиться должно тут, а не в catalog/index.php).
const CATALOG_BRANCHES = [
    'vaz'      => ['id' => 55, 'name' => 'ВАЗ'],
    'inomarki' => ['id' => 56, 'name' => 'Иномарки'],
    'maslo'    => ['id' => 57, 'name' => 'Масла и технические жидкости'],
];

// Канонический адрес товара каталога. Роутер catalog/index.php узнаёт товар
// по последнему сегменту URL, поэтому годится и DETAIL_PAGE_URL из настроек
// инфоблока, и короткий /catalog/{ветка}/{код}/. Берём DETAIL_PAGE_URL — по
// нему ведут ссылки из листингов, — если он лежит внутри своей ветки и
// заканчивается кодом товара; иначе короткий вариант. Общая для canonical
// на детальной и для генератора sitemap (cron/sitemap_generate.php).
function catalogElementUrl(string $branch, array $element): string
{
    $prefix = '/catalog/' . $branch . '/';
    $url = (string)($element['~DETAIL_PAGE_URL'] ?? $element['DETAIL_PAGE_URL'] ?? '');
    $code = (string)($element['~CODE'] ?? $element['CODE'] ?? '');
    if ($url !== '' && strpos($url, $prefix) === 0 && substr(rtrim($url, '/'), -strlen($code) - 1) === '/' . $code) {
        return rtrim($url, '/') . '/';
    }
    return $prefix . $code . '/';
}

// Картинка раздела для товара без своего фото: берём PICTURE раздела товара,
// а если её нет — ближайшего родителя с картинкой. Ничего не пишем в товар:
// как только 1С зальёт товару своё фото, шаблоны покажут его. Кэш на запрос —
// в листинге у товаров обычно один-два общих раздела.
function catalogSectionPicture(int $sectionId): string
{
    static $cache = [];
    $visited = [];
    $src = '';
    $id = $sectionId;
    while ($id > 0 && count($visited) < 20) {
        if (array_key_exists($id, $cache)) {
            $src = $cache[$id];
            break;
        }
        $visited[] = $id;
        $row = CIBlockSection::GetList([], ['ID' => $id, 'CHECK_PERMISSIONS' => 'N'], false, ['ID', 'IBLOCK_SECTION_ID', 'PICTURE'])->Fetch();
        if (!$row) {
            break;
        }
        if ((int)$row['PICTURE'] > 0) {
            $src = (string)CFile::GetPath((int)$row['PICTURE']);
            break;
        }
        $id = (int)$row['IBLOCK_SECTION_ID'];
    }
    foreach ($visited as $v) {
        $cache[$v] = $src;
    }
    return $src;
}

// Иконка плитки раздела каталога, если у раздела нет картинки: подбираем
// символ из svg-sprite.php по ключевому слову в названии. Порядок важен —
// "Фаркоп и комплектующие" должен уйти в фаркоп, а не в общие
// "Комплектующие", поэтому общие слова стоят в конце списка.
function catalogSectionIcon(string $name): string
{
    static $map = [
        'распродаж' => 'icon-tag',
        'фаркоп'    => 'icon-cat-hitch',
        'трансмисс' => 'icon-cat-gearbox',
        'кпп'       => 'icon-cat-gearbox',
        'раздат'    => 'icon-cat-gearbox',
        'сцеплен'   => 'icon-cat-gearbox',
        'тормоз'    => 'icon-disc',
        'охлажд'    => 'icon-cat-cooling',
        'радиатор'  => 'icon-cat-cooling',
        'отоплен'   => 'icon-cat-heat',
        'впуск'     => 'icon-cat-intake',
        'выпуск'    => 'icon-cat-exhaust',
        'глушит'    => 'icon-cat-exhaust',
        'зажиган'   => 'icon-cat-spark',
        'свеч'      => 'icon-cat-spark',
        'двс'       => 'icon-cat-engine',
        'двигател'  => 'icon-cat-engine',
        'замок'     => 'icon-cat-lock',
        'замки'     => 'icon-cat-lock',
        'инструмент'=> 'icon-wrench',
        'крепеж'    => 'icon-cat-bolt',
        'крепёж'    => 'icon-cat-bolt',
        'метиз'     => 'icon-cat-bolt',
        'кузов'     => 'icon-car',
        'насос'     => 'icon-cat-pump',
        'подвеск'   => 'icon-cat-suspension',
        'амортиз'   => 'icon-cat-suspension',
        'привод'    => 'icon-cat-cv',
        'шрус'      => 'icon-cat-cv',
        'проклад'   => 'icon-cat-seal',
        'сальник'   => 'icon-cat-seal',
        'рулев'     => 'icon-cat-steering',
        'пыльник'   => 'icon-cat-boot',
        'электр'    => 'icon-cat-electric',
        'датчик'    => 'icon-cat-electric',
        'ламп'      => 'icon-cat-bulb',
        'оптик'     => 'icon-cat-bulb',
        'фильтр'    => 'icon-filter',
        'масл'      => 'icon-droplet',
        'жидкост'   => 'icon-droplet',
        'аккумулят' => 'icon-battery',
        'аксессуар' => 'icon-cat-accessory',
        'комплект'  => 'icon-settings',
    ];
    foreach ($map as $needle => $icon) {
        if (mb_stripos($name, $needle) !== false) {
            return $icon;
        }
    }
    return 'icon-folder';
}

// Инфоблок для служебных товаров-заглушек заказов у поставщиков (см.
// local/ajax/order_from_supplier.php) — не связан с 1С-обменом, чтобы
// синхронизация каталога не деактивировала/не удаляла эти элементы.
const SERVICE_PRODUCTS_IBLOCK_ID = 58;

// 1С-обмен добавляет технические обёртки ("Товарный запас", "Каталог
// товаров <GUID>"), рядом с которыми могут быть "Архив" или параллельные
// ветки ВАЗ/Иномарки. Поэтому число разделов на уровне не определяет корень:
// сначала ищем раздел с именем своей ветки из CATALOG_BRANCHES. У масел два
// таких корня — для ВАЗ и иномарок; их дети образуют общий верхний уровень.
// rootIds содержит оба корня, skippedIds — корни и все их технических предков
// для скрытия из каталога, хлебных крошек и sitemap. Старый rootId сохранён
// для совместимости и равен нулю, если эффективных корней несколько.
function resolveEffectiveRoot($iblockId) {
    static $cache = [];
    $iblockId = (int)$iblockId;
    if (array_key_exists($iblockId, $cache)) {
        return $cache[$iblockId];
    }

    $branchSlug = '';
    foreach (CATALOG_BRANCHES as $slug => $branch) {
        if ((int)$branch['id'] === $iblockId) {
            $branchSlug = $slug;
            break;
        }
    }

    $rootIds = [];
    if ($branchSlug !== '') {
        $branchName = CATALOG_BRANCHES[$branchSlug]['name'];
        $norm = static fn($s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$s)));
        $normalizedBranchName = $norm($branchName);
        $res = CIBlockSection::GetList(
            ['DEPTH_LEVEL' => 'ASC', 'SORT' => 'ASC'],
            ['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y', '%NAME' => $branchName],
            false,
            ['ID', 'NAME']
        );
        while ($row = $res->Fetch()) {
            $name = $norm($row['NAME']);
            $matches = $branchSlug === 'maslo'
                ? mb_strpos($name, $normalizedBranchName) === 0
                : $name === $normalizedBranchName;
            if (!$matches) {
                continue;
            }
            $isArchived = false;
            $chain = CIBlockSection::GetNavChain($iblockId, (int)$row['ID'], ['ID', 'NAME']);
            while ($ancestor = $chain->Fetch()) {
                if ($norm($ancestor['NAME']) === 'архив') {
                    $isArchived = true;
                    break;
                }
            }
            if (!$isArchived) {
                $rootIds[] = (int)$row['ID'];
            }
        }
    }

    if ($rootIds) {
        $rootIds = array_values(array_unique($rootIds));
        $skippedIds = [];
        foreach ($rootIds as $rootId) {
            $chain = CIBlockSection::GetNavChain($iblockId, $rootId, ['ID']);
            while ($row = $chain->Fetch()) {
                $skippedIds[(int)$row['ID']] = true;
            }
        }
        return $cache[$iblockId] = [
            'rootId' => count($rootIds) === 1 ? $rootIds[0] : 0,
            'rootIds' => $rootIds,
            'skippedIds' => array_map('intval', array_keys($skippedIds)),
        ];
    }

    // Запасной вариант для нестандартного дерева без именованного корня.
    $skippedIds = [];
    $currentParent = 0;
    while (true) {
        $children = [];
        $res = CIBlockSection::GetList([], ['IBLOCK_ID' => $iblockId, 'SECTION_ID' => $currentParent, 'ACTIVE' => 'Y'], false, ['ID']);
        while ($row = $res->GetNext()) {
            $children[] = (int)$row['ID'];
        }
        if (count($children) !== 1) {
            break;
        }
        $currentParent = $children[0];
        $skippedIds[] = $currentParent;
    }
    return $cache[$iblockId] = [
        'rootId' => $currentParent,
        'rootIds' => [$currentParent],
        'skippedIds' => $skippedIds,
    ];
}

// Свойство "Бренд" в iblock 42 (1c_catalog) заведено вручную, без CML2_-кода
// (в отличие от CML2_MANUFACTURER, который у части товаров пуст) — ищем его
// код по имени, а не хардкодим, т.к. в разных инфоблоках он может отличаться.
function getBrandPropertyCode(int $iblockId): string
{
    static $cache = [];
    if (array_key_exists($iblockId, $cache)) return $cache[$iblockId];
    $code = '';
    if (CModule::IncludeModule('iblock')) {
        $dbProps = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'NAME' => 'Бренд']);
        if ($arProp = $dbProps->Fetch()) $code = $arProp['CODE'];
    }
    return $cache[$iblockId] = $code;
}

// Товар в корзине/заказе может быть из любого каталожного инфоблока —
// текущего (55/56/57) или старого 42 (исторические заказы, оформленные до
// переезда с 42, будут указывать на него бессрочно). CIBlockElement::GetProperty()
// принимает один конкретный IBLOCK_ID, поэтому сначала выясняем, из какого
// инфоблока элемент, вместо того чтобы перебирать варианты.
function resolveProductIblockId(int $productId): int
{
    static $cache = [];
    if (array_key_exists($productId, $cache)) return $cache[$productId];
    global $DB;
    $row = $DB->Query("SELECT IBLOCK_ID FROM b_iblock_element WHERE ID = " . (int)$productId)->Fetch();
    return $cache[$productId] = (int)($row['IBLOCK_ID'] ?? 0);
}

// Запасной путь на случай, если PROPERTY_CODE компонента почему-то не подтянул
// getBrandPropertyCode() (например, кэш компонента собран до её резолва) —
// ищем свойство прямо в уже загруженных $item['PROPERTIES'] по имени "Бренд".
function resolveBrandFromProperties(array $properties): string
{
    foreach ($properties as $prop) {
        if (empty($prop['VALUE'])) continue;
        if (mb_strtolower(trim((string)($prop['NAME'] ?? ''))) !== 'бренд') continue;
        $value = is_array($prop['VALUE']) ? reset($prop['VALUE']) : $prop['VALUE'];
        return trim((string)$value);
    }
    return '';
}

if (!function_exists('normalizeSupplierQuantity')) {
    function normalizeSupplierQuantity(int $quantity, int $multiplicity = 1): int
    {
        $multiplicity = max(1, $multiplicity);
        $quantity = max($multiplicity, $quantity);
        return max($multiplicity, (int)(floor($quantity / $multiplicity) * $multiplicity));
    }
}

// order_meta позиции корзины (см. SupplierOrderable::placeOrder()) хранится
// ЗДЕСЬ, а не в стандартном свойстве корзины SUPPLIER_ORDER_META — то свойство
// физически VARCHAR(255) (ядро Bitrix, b_sale_basket_props.VALUE, менять
// нельзя), а у некоторых поставщиков (АвтоЕвро — offer_key ~250 символов сам
// по себе) JSON туда не помещается и молча обрезается, ломая структуру при
// обратном чтении — заказ уходит без нужных данных, хотя в корзине всё верно.
// Таблица создаётся один раз вручную, см.
// local/php_interface/db/supplier_basket_order_meta_table.sql.
function saveSupplierBasketOrderMeta(int $basketItemId, array $orderMeta): void
{
    if ($basketItemId <= 0 || empty($orderMeta)) return;
    try {
        $db     = \Bitrix\Main\Application::getConnection();
        $helper = $db->getSqlHelper();
        $json   = $helper->forSql(json_encode($orderMeta, JSON_UNESCAPED_UNICODE));
        $db->query(
            "INSERT INTO b_supplier_basket_order_meta (BASKET_ITEM_ID, ORDER_META_JSON) VALUES ({$basketItemId}, '{$json}')
             ON DUPLICATE KEY UPDATE ORDER_META_JSON = '{$json}'"
        );
    } catch (\Throwable $e) {
        // Не фатально: позиция всё равно добавится в корзину, просто не сможет
        // уйти автоматическим заказом у поставщика (dispatchSupplierOrders()
        // залогирует no_valid_items при отправке).
    }
}

function loadSupplierBasketOrderMeta(int $basketItemId): array
{
    if ($basketItemId <= 0) return [];
    try {
        $db  = \Bitrix\Main\Application::getConnection();
        $row = $db->query("SELECT ORDER_META_JSON FROM b_supplier_basket_order_meta WHERE BASKET_ITEM_ID = {$basketItemId}")->fetch();
        if (!$row) return [];
        $decoded = json_decode((string)$row['ORDER_META_JSON'], true);
        return is_array($decoded) ? $decoded : [];
    } catch (\Throwable $e) {
        return [];
    }
}

// МИГРАЦИОННАЯ ФУНКЦИЯ, новых вызовов не добавлять. Раньше при клике «Перейти
// к оформлению» неотмеченные чекбоксом позиции физически удалялись из корзины
// со снимком в PHP-сессии (action=stashUnselected, убран — см. ajax/basket.php)
// и возвращались обратно сюда при следующем заходе на /cart/. Сейчас
// исключение неотмеченных позиций из заказа делается фильтром по CART_SELECTED
// без удаления чего-либо из корзины (см. order_create_handler.php), новые
// снимки в $_SESSION не создаются — эта функция лишь доедает то, что могло
// остаться в сессиях, открытых до перехода на новую схему.
function restoreStashedCartItems(): void
{
    if (empty($_SESSION['CART_STASHED_ITEMS']) || !is_array($_SESSION['CART_STASHED_ITEMS'])) return;
    if (!CModule::IncludeModule('sale')) return;

    $stashedItems = $_SESSION['CART_STASHED_ITEMS'];

    try {
        $basket = \Bitrix\Sale\Basket::loadItemsForFUser(\Bitrix\Sale\Fuser::getId(), SITE_ID);
        $pending = [];

        foreach ($stashedItems as $stashItem) {
            $productId = (int)($stashItem['PRODUCT_ID'] ?? 0);
            if ($productId <= 0) continue;

            $newItem = $basket->createItem('catalog', $productId);
            if (!empty($stashItem['IS_SUPPLIER'])) {
                // Заказная позиция от поставщика — цена зафиксирована на момент
                // добавления, как и при первом добавлении (order_from_supplier.php).
                $newItem->setFields([
                    'QUANTITY'     => $stashItem['QUANTITY'] ?? 1,
                    'CURRENCY'     => $stashItem['CURRENCY'] ?: 'RUB',
                    'LID'          => SITE_ID,
                    'PRICE'        => $stashItem['PRICE'] ?? 0,
                    'CUSTOM_PRICE' => 'Y',
                    'NAME'         => $stashItem['NAME'] ?? '',
                ]);
            } else {
                // Товар своего склада — как при обычном добавлении в корзину
                // (ajax/add_to_basket.php), цену на актуальный момент посчитает
                // сам Bitrix через провайдер каталога.
                $newItem->setFields([
                    'QUANTITY'               => $stashItem['QUANTITY'] ?? 1,
                    'CURRENCY'               => $stashItem['CURRENCY'] ?: \Bitrix\Currency\CurrencyManager::getBaseCurrency(),
                    'LID'                    => SITE_ID,
                    'PRODUCT_PROVIDER_CLASS' => '\Bitrix\Catalog\Product\CatalogProvider',
                ]);
            }

            $propsCollection = $newItem->getPropertyCollection();
            foreach ((array)($stashItem['PROPS'] ?? []) as $pr) {
                if (($pr['CODE'] ?? '') === '') continue;
                $p = $propsCollection->createItem();
                $p->setFields([
                    'NAME'  => $pr['NAME'] ?? $pr['CODE'],
                    'CODE'  => $pr['CODE'],
                    'VALUE' => $pr['VALUE'] ?? '',
                ]);
            }

            if (!empty($stashItem['ORDER_META'])) {
                $pending[] = [$newItem, $stashItem['ORDER_META']];
            }
        }

        $basket->save();

        // basket_item_id новой позиции известен только после save() — см. тот же
        // приём в order_from_supplier.php.
        foreach ($pending as [$newItem, $meta]) {
            saveSupplierBasketOrderMeta($newItem->getId(), $meta);
        }

        // Снимок распакован успешно — только теперь можно его убрать. Если
        // упадём раньше (см. catch ниже), $_SESSION['CART_STASHED_ITEMS']
        // останется как есть, и восстановление повторится при следующем заходе.
        unset($_SESSION['CART_STASHED_ITEMS']);
    } catch (\Throwable $e) {
        // Не роняем страницу корзины — снимок остаётся в сессии, попробуем
        // восстановить его снова при следующем открытии /cart/.
    }
}

// Срок актуальности заказной позиции (цена/остаток у поставщика) — общий и для
// корзины (SUPPLIER_ADDED_AT в свойствах, см. sale.basket.basket/lider_style/template.php),
// и для избранного (CONFIRMED_AT в b_user_favorites, см. local/ajax/favorites.php).
if (!defined('CART_TTL_SECONDS')) define('CART_TTL_SECONDS', 2 * 3600);

// Избранное (см. local/php_interface/db/user_favorites_table.sql, local/ajax/favorites.php).
function getFavoritesCount(int $userId): int
{
    if ($userId <= 0) return 0;
    try {
        $db  = \Bitrix\Main\Application::getConnection();
        // Позиции каталога считаем только по активным товарам — personal/favorites/index.php
        // удалённые/снятые с публикации тихо пропускает, иначе счётчик в шапке не совпадает со списком.
        $row = $db->query(
            "SELECT COUNT(*) AS CNT FROM b_user_favorites f"
            . " LEFT JOIN b_iblock_element e ON e.ID = f.PRODUCT_ID"
            . " WHERE f.USER_ID = {$userId} AND (f.TYPE <> 'catalog' OR e.ACTIVE = 'Y')"
        )->fetch();
        return (int)($row['CNT'] ?? 0);
    } catch (\Throwable $e) {
        return 0;
    }
}

// Для одним запросом проставить "активное" сердечко у карточек каталога/страницы товара.
function getFavoritedCatalogIds(int $userId, array $productIds): array
{
    $productIds = array_values(array_unique(array_map('intval', $productIds)));
    if ($userId <= 0 || empty($productIds)) return [];
    try {
        $db   = \Bitrix\Main\Application::getConnection();
        $ids  = implode(',', $productIds);
        $rows = $db->query("SELECT PRODUCT_ID FROM b_user_favorites WHERE USER_ID = {$userId} AND TYPE = 'catalog' AND PRODUCT_ID IN ({$ids})")->fetchAll();
        return array_map(function ($r) { return (int)$r['PRODUCT_ID']; }, $rows);
    } catch (\Throwable $e) {
        return [];
    }
}

// Плоский список "brand|article|supplier" для гидратации состояния сердечек в search/index.php
// на клиенте — карточки офферов там рисует JS из JSON, а не PHP-цикл.
function getFavoritedSupplierKeys(int $userId): array
{
    if ($userId <= 0) return [];
    try {
        $db   = \Bitrix\Main\Application::getConnection();
        $rows = $db->query("SELECT ARTICLE, BRAND, SUPPLIER FROM b_user_favorites WHERE USER_ID = {$userId} AND TYPE = 'supplier'")->fetchAll();
        return array_map(function ($r) {
            return ($r['BRAND'] ?? '') . '|' . ($r['ARTICLE'] ?? '') . '|' . ($r['SUPPLIER'] ?? '');
        }, $rows);
    } catch (\Throwable $e) {
        return [];
    }
}

function getYandexMapsConfig(): array
{
    static $config = null;
    if ($config === null) {
        $configFile = __DIR__ . '/config/yandex_maps_config.php';
        $config = is_file($configFile) ? (array)require $configFile : [];
    }
    return $config;
}

function getYandexMapsApiKey(): string
{
    return (string)(getYandexMapsConfig()['API_KEY'] ?? '');
}

function getYandexSuggestApiKey(): string
{
    return (string)(getYandexMapsConfig()['SUGGEST_API_KEY'] ?? '');
}

function getSmsClient(): \Lider\Sms\SmsRuClient
{
    static $client = null;
    if ($client === null) {
        $configFile = __DIR__ . '/config/smsru_config.php';
        $config = is_file($configFile) ? require $configFile : [];
        $client = new \Lider\Sms\SmsRuClient(
            (string)($config['API_ID'] ?? ''),
            (string)($config['FROM'] ?? '')
        );
    }
    return $client;
}

function getMobileIdClient(): \Lider\Auth\MobileIdClient
{
    static $client = null;
    if ($client === null) {
        $configFile = __DIR__ . '/config/mobileid_config.php';
        $config = is_file($configFile) ? require $configFile : [];
        $client = new \Lider\Auth\MobileIdClient(
            (string)($config['CLIENT_ID'] ?? ''),
            (string)($config['API_SECRET'] ?? '')
        );
    }
    return $client;
}

function getSupplierFactory(): \Lider\Supplier\SupplierFactory
{
    static $factory = null;
    if ($factory === null) {
        $factory = new \Lider\Supplier\SupplierFactory();

        $factory->register(new \Lider\Supplier\MoskvorechieConnector([
            'API_KEY' => 'hRohAwdf9nEy:qb9WatcqtLCdxunJ6klPootnydulyYMZ',
            // Второй адрес — Баки Урманче, отдельный API-ключ, но ТОТ ЖЕ
            // контрагент/договор ("06/ОП/22"), проверено вживую через /profile
            // обоими ключами — только default delivery_addresses[0] другой.
            // См. MoskvorechieConnector::placeOrder()/accountsByWarehouse.
            'ACCOUNTS_BY_WAREHOUSE' => [
                'baki_urmanche' => [
                    'API_KEY' => 'TWdkozlYCGEB:L211ViycQRB69BMH6rLiEy3HSWI79u2a',
                ],
            ],
        ]));

        $factory->register(new \Lider\Supplier\RosskoConnector([
            'KEY1' => 'd6907f0f857524815255b74cda86fe9b',
            'KEY2' => 'a514b4c11299686d7cfe8fd3563d1c58',
            'DELIVERY_ID' => '000000002',
            'ADDRESS_ID' => '71520',
            'PAYMENT_ID' => 1,
            'REQUISITE_ID' => 20534,
            'CONTACT_NAME' => 'Сергей Викторович',
            'CONTACT_PHONE' => '+7(917)223-61-24',
            // Второй адрес (Баки Урманче, KEY1 c90231f7.../KEY2 67a36697...,
            // address_id=131532, requisite_id=39576) ВРЕМЕННО ОТКЛЮЧЁН —
            // ACCOUNTS_BY_WAREHOUSE намеренно не задан, все заказы уходят на
            // дефолтный аккаунт (Нефтяников), независимо от выбранного в
            // форме склада. Причина: заказы №205/206/208 (оба аккаунта,
            // разные артикулы, склад Набережные Челны) стабильно отклонялись
            // GetCheckout с "Нет в наличии" при подтверждённом реальном
            // наличии (сайт Росско и GetSearch показывают товар доступным,
            // заказ через их сайт проходит) — воспроизведено вживую 2026-09-14,
            // похоже на баг конкретного stock-кода (HST46343836) в их API,
            // не связанный с выбором аккаунта/склада (не помогло даже
            // возвращение на дефолтный ключ, см. заказ №207). Включить обратно,
            // когда Росско подтвердят исправление на своей стороне — код
            // поддержки accountsByWarehouse в RosskoConnector менять не нужно,
            // только вернуть этот блок конфигурации.
        ]));

        $factory->register(new \Lider\Supplier\BergConnector([
            'API_KEY' => '9e1cc5aea546e263e54c8ba687757a6515de9c78f52c5a9b435bd7ad8303ef36',
            'ADDRESS_ID' => 31173,
            // Второй адрес — Баки Урманче, отдельный API-ключ БЕРГ. Оба id
            // сверены вживую через GET /references/shipment_address/active —
            // каждый ключ видит только свой адрес (31173 — "...Нефтяников,
            // 4, СТО ЛИДЕР", 148074 — "...Баки Урманче, дом № 17, корпус А").
            // См. BergConnector::placeOrder()/accountsByWarehouse.
            'ACCOUNTS_BY_WAREHOUSE' => [
                'baki_urmanche' => [
                    'API_KEY'    => '2c727f00bdb6d1bcab9b3de28dee35fcefd3afe73b73dc3c8495ba518ae04245',
                    'ADDRESS_ID' => 148074,
                ],
            ],
        ]));

        $factory->register(new \Lider\Supplier\AutoeuroConnector([
            'API_KEY' => 'wK435HUkjTAbJL4RF4F5z9NBXWYqpFhSorfpVkRLFNYI60T21ksYvVQNawkX',
            // Доставка. Респ Татарстан, г Елабуга, пр-кт Нефтяников, д 4 (склад по умолчанию)
            'DELIVERY_KEY' => 'q53qrkblKN8GviqxHAUlgA0vlUZgRhN04SG01sixtCpoTjC99FJ165xxzGta89mwhLNonRBxH1vlOg8rjL2xPxAdurElATA',
            // Один аккаунт, второй адрес доставки — найден через /get_deliveries
            // ("Доставка. шнв|Респ Татарстан, г Елабуга, ул Баки Урманче, д 17А").
            // Код склада 'baki_urmanche' проставляется в order_create_handler.php
            // (resolveOrderWarehouseCode()) по выбранному в форме адресу самовывоза.
            'DELIVERY_KEYS_BY_WAREHOUSE' => [
                'baki_urmanche' => 'oQF5DLBhmuS097rxHAUlgA0vlUZgRhN04SG01sixtCpoTjC99FJ165xxzGta89mwhLNonRBxH1vlOg8rjL2xPxAdurElATA',
            ],
            // "Винокуров С.В. ИП (Елабуга)" — без префикса "ННН" у второго
            // плательщика в /get_payers (тот, судя по имени, дефолтный/неверно
            // заполненный, см. обсуждение при подключении оформления заказа).
            'PAYER_KEY' => '0Kc69cV474yHHTE31YsB5LoW6x1sbxW0Bt9mQklg1wakK5Ow21hA',
        ]));

        $factory->register(new \Lider\Supplier\PartKomConnector([
            'LOGIN' => 'lider16',
            'PASSWORD' => 'LidGates16',
            // Второй адрес — Баки Урманче, отдельный личный кабинет ПартКома.
            // Доступ по API для него включили не сразу (сначала отвечал
            // "Ошибка авторизации" даже с прод-IP, см. историю подключения) —
            // проверено вживую после включения: GET /basket/pickup-list
            // отвечает success:true. Каталог (detailNum/makerId/providerId)
            // общий для площадки, см. accountsByWarehouse в PartKomConnector.
            'ACCOUNTS_BY_WAREHOUSE' => [
                'baki_urmanche' => [
                    'LOGIN' => 'lider2-16',
                    'PASSWORD' => 'zap4ast16',
                ],
            ],
        ]));

        $factory->register(new \Lider\Supplier\IxoraConnector([
            'AUTH_CODE' => '460880B0988C8C204B2DD392EC81611D',
            'TIMEOUT' => 8,
        ]));

        $factory->register(new \Lider\Supplier\TatpartsConnector([
            'LOGIN' => 'lider-16@bk.ru',
            'PASSWORD' => "'8dTpDU8}Myr)*&",
            'TIMEOUT' => 10,
        ]));

        $factory->register(new \Lider\Supplier\AutorussConnector([
            'LOGIN' => 'Lider-16@bk.ru',
            'PASSWORD_MD5' => '00fd3781d2cfdf0d971b57fa7397cfac',
            'PAYMENT_METHOD' => 1062,
            'SHIPMENT_ADDRESS' => 1696765,
            // Оба адреса — один и тот же личный кабинет (см.
            // basket/shipmentAddresses, снято вживую) — Баки Урманче там уже
            // зарегистрирован, отдельный логин/пароль не нужен. См.
            // AutorussConnector::placeOrder()/shipmentAddressByWarehouse.
            'SHIPMENT_ADDRESS_BY_WAREHOUSE' => [
                'baki_urmanche' => 1706062,
            ],
            // Мультикорзина (см. GET basket/multibasket, снято вживую) —
            // ОТДЕЛЬНАЯ от shipmentAddress вещь: заказ №202 показал на практике,
            // что без basketId заказ всегда падает в корзину по умолчанию
            // (id=0, "Нефтяников пр-кт"), даже при верном shipmentAddress.
            // id=2 — "Баки Урманче".
            'BASKET_ID' => 0,
            'BASKET_ID_BY_WAREHOUSE' => [
                'baki_urmanche' => 2,
            ],
        ]));
        $factory->register(new \Lider\Supplier\AutopiterConnector([
            'USER_ID' => '165286',
            'PASSWORD' => 'LidGates16',
            // Второй адрес — Баки Урманче, отдельный личный кабинет Автопитера
            // (MakeOrderByItems не принимает параметр адреса вообще — адрес
            // жёстко привязан к аккаунту). Каталог общий — сверено вживую
            // (GetPriceId под обоими аккаунтами вернул идентичные DetailUid/
            // цену/остаток), переоценка не нужна, см.
            // AutopiterConnector::placeOrder()/accountsByWarehouse.
            'ACCOUNTS_BY_WAREHOUSE' => [
                'baki_urmanche' => [
                    'USER_ID' => '551324',
                    'PASSWORD' => '123456',
                ],
            ],
        ]));
        $factory->register(new \Lider\Supplier\ArmtekConnector([
            'LOGIN' => 'lider1-16@bk.ru',
            'PASSWORD' => 'LidGates166',
            // VKORG=4220 (со слов поставщика) и KUNRG=40039944 были неверны —
            // Армтек отвечал "Пользователь не настроен. Не установлена
            // сбытовая организация" / "Покупатель не может быть установлен
            // для данного пользователя [40039944]". Проверено напрямую через
            // getUserVkorgList (VKORG=4000) и getUserInfo/STRUCTURE=1 (KUNRG —
            // это RG_TAB[0].KUNNR, а не KUNAG верхнего уровня, которым
            // ошибочно был заполнен KUNRG).
            'VKORG' => '4000',
            'KUNRG' => '43039417',
            'KUNWE' => '43039417',
            'KUNZA' => '48022996',
            'VBELN' => '40359920',
            // Второй кабинет — Баки Урманче — отдельный логин lider2-16@bk.ru
            // (по аналогии с ПартКомом/Автопитером), но НЕ отдельный клиент:
            // проверено через getUserVkorgList/getUserInfo под этим логином —
            // тот же VKORG=4000, тот же покупатель KUNRG=43039417 (со слов
            // поставщика значились VKORG=4220/КУНРГ=40039944 — оба оказались
            // неверны, ровно та же ошибка "Не установлена сбытовая
            // организация", что и в первый раз; 40039944 — это KUNAG верхнего
            // уровня, а не KUNRG). Меняется только KUNZA (второй адрес в
            // ZA_TAB того же KUNRG — "...Елабуга, ул. Урманче, 17А"). VBELN —
            // тот же договор, второй VBELN из DOGOVOR_TAB (40359921) для этого
            // адреса не подошёл ("По запросу ничего не найдено" на живом
            // createTestOrder). Оба — LOGIN/PASSWORD и KUNZA — проверены живым
            // createTestOrder под lider2-16@bk.ru (ERROR:0).
            'ACCOUNTS_BY_WAREHOUSE' => [
                'baki_urmanche' => [
                    'LOGIN'    => 'lider2-16@bk.ru',
                    'PASSWORD' => 'LidGates16',
                    'KUNZA'    => '48104498',
                ],
            ],
        ]));
        $factory->register(new \Lider\Supplier\ShateMConnector([
            'API_KEY' => 'aa290d6a-2e79-4f2c-858e-c9cf5c9899f3',
            // Второй кабинет ШАТЕ-М — Баки Урманче, отдельный клиент (свой
            // customerCode "RS43516", логин "lider2-16"), не второй адрес в
            // одном аккаунте, как у АвтоЕвро (см. ShateMConnector::placeOrder()
            // / repriceItemsForAccount()). agreementCode взят из ДВУХ активных
            // договоров этого кабинета (GET /customer/agreements, снято вживую
            // 2026-09-12) — выбран БН/"Юр. лицо" (RSAGR70855), т.к. у уже
            // работающего кабинета Нефтяников (RSAGR56329) тоже группа БН, а
            // не ПК/"Физ. лицо" (RSAGR1013561). deliveryAddressCode "Д1" —
            // код локальный для этого кабинета (GET /delivery/addresses
            // резолвит его в "БАКИ УРМАНЧЕ 4", а не в Нефтяников).
            'ACCOUNTS_BY_WAREHOUSE' => [
                'baki_urmanche' => [
                    'API_KEY' => '{22ea1662-45cf-4dfb-8a57-9921142cba62}',
                    'AGREEMENT_CODE' => 'RSAGR70855',
                    'DELIVERY_ADDRESS_CODE' => 'Д1',
                ],
            ],
        ]));

        $stpartsConfig = [];
        $stpartsConfigPath = __DIR__ . '/stparts_config.php';
        if (is_file($stpartsConfigPath)) {
            $stpartsConfig = require $stpartsConfigPath;
        }
        $factory->register(new \Lider\Supplier\StpartsConnector(
            is_array($stpartsConfig) ? $stpartsConfig : []
        ));

        $agidelConfig = [];
        $agidelConfigPath = __DIR__ . '/agidel_config.php';
        if (is_file($agidelConfigPath)) {
            $agidelConfig = require $agidelConfigPath;
        }
        $factory->register(new \Lider\Supplier\AgidelConnector(
            is_array($agidelConfig) ? $agidelConfig : []
        ));
    }
    return $factory;
}

/**
 * ID → название статуса (заказа и отгрузки — обе категории в одной таблице
 * b_sale_status). Не доверяем $arResult['INFO']['STATUS'] ядровых компонентов
 * sale.personal.order.* — он не подхватывает свежесозданные статусы (см.
 * список заказов/детали заказа), поэтому резолвим сами тем же джойном, каким
 * статусы уже сверялись через Adminer.
 */
function getOrderStatusNameMap(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            $db = \Bitrix\Main\Application::getConnection();
            // Не фильтруем по LID='ru' жёстко — статусы, заведённые вручную в
            // админке (SO/ST/SR/SX), у некоторых инсталляций сохраняются под
            // другим LID (не обязательно 'ru'), и тогда жёсткий JOIN ... AND
            // LID='ru' их молча теряет — сайт показывает сырой код статуса
            // вместо имени. Берём имя для LID='ru', если оно есть, иначе —
            // любое доступное (лучше показать что-то осмысленное, чем код).
            $rows = $db->query(
                "SELECT s.ID, sl.NAME, sl.LID FROM b_sale_status s
                 JOIN b_sale_status_lang sl ON sl.STATUS_ID = s.ID
                 ORDER BY (sl.LID = 'ru') DESC"
            )->fetchAll();
            foreach ($rows as $row) {
                if (!isset($map[$row['ID']])) {
                    $map[$row['ID']] = $row['NAME'];
                }
            }
        } catch (\Throwable $e) {
            // если БД недоступна — вызывающий код увидит сырой код статуса, не хуже прежнего
        }
    }
    return $map;
}

/**
 * Цвет для бейджа статуса ЗАКАЗА (b_sale_status.ID) — единая цветовая
 * индикация везде, где показывается статус (список заказов, детали заказа).
 * Неизвестный/ручной статус — нейтральный серый, а не ошибка: список статусов
 * в магазине может расширяться руками в админке, это ожидаемо.
 */
function getOrderStatusColor(string $statusId): string
{
    static $colors = [
        'N'  => 'blue',   // Принят, ожидается оплата
        'PA' => 'green',  // Оплата поступила, заказ обрабатывается (rbs.payment)
        'S'  => 'blue',   // Ожидает обработки
        'SO' => 'indigo', // Заказан у поставщика
        'ST' => 'purple', // Товар в пути от поставщика
        'SR' => 'green',  // Товар готов к выдаче
        'F'  => 'teal',   // Выполнен
        'SX' => 'red',    // Отказано поставщиком
        'DN' => 'gray',   // Ожидает обработки (отгрузка)
        'DF' => 'blue',   // Отгружен
    ];
    return $colors[$statusId] ?? 'gray';
}

/** Цвет и подпись для поставщико-независимого этапа позиции (см. PartKomConnector::normalizeStage()). */
function getSupplierStageColor(?string $stage): string
{
    static $colors = [
        'ordered'    => 'blue',
        'in_transit' => 'purple',
        'ready'      => 'green',
        'refused'    => 'red',
    ];
    return $colors[$stage] ?? 'gray';
}

function getSupplierStageLabel(?string $stage): string
{
    static $labels = [
        'ordered'    => 'Заказан у поставщика',
        'in_transit' => 'В пути',
        'ready'      => 'Готов к выдаче',
        'refused'    => 'Отказано',
    ];
    return $labels[$stage] ?? 'Статус не определён';
}
