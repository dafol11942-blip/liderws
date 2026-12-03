<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

if (empty($arResult['ITEMS'])) return;

// Лицензия "Малый бизнес" не поддерживает учёт по складам, разбивка остатков
// в 1С отключена — 1С пишет только плоский QUANTITY, его и берём (как на
// карточке товара — см. её же CCatalogProduct::GetList).
CModule::IncludeModule('catalog');

$ids = array_column($arResult['ITEMS'], 'ID');
$qtyById = [];
if (!empty($ids)) {
    $rsCatalogProduct = CCatalogProduct::GetList([], ['ID' => $ids], false, false, ['ID', 'QUANTITY']);
    while ($arCatalogProduct = $rsCatalogProduct->Fetch()) {
        $qtyById[(int)$arCatalogProduct['ID']] = (int)$arCatalogProduct['QUANTITY'];
    }
}

$removedCount = 0;
foreach ($arResult['ITEMS'] as $key => $item) {
    $totalAmount = $qtyById[(int)$item['ID']] ?? 0;

    if ($totalAmount <= 0) {
        unset($arResult['ITEMS'][$key]);
        $removedCount++;
    }
}

// В листинге с INCLUDE_SUBSECTIONS поле раздела может отсутствовать, а текущий
// раздел страницы не обязан быть разделом товара. Берём фактическую привязку,
// как это делает детальная карточка, чтобы унаследовать картинку подраздела.
$sectionIdByElementId = [];
$rsElements = CIBlockElement::GetList([], ['ID' => $ids], false, false, ['ID', 'IBLOCK_SECTION_ID']);
while ($element = $rsElements->Fetch()) {
    $sectionIdByElementId[(int)$element['ID']] = (int)$element['IBLOCK_SECTION_ID'];
}
foreach ($arResult['ITEMS'] as $key => $item) {
    if (!empty($item['DETAIL_PICTURE']['SRC']) || !empty($item['PREVIEW_PICTURE']['SRC'])) {
        continue;
    }
    $sectionId = $sectionIdByElementId[(int)$item['ID']] ?? 0;
    $arResult['ITEMS'][$key]['SECTION_PICTURE_SRC'] = catalogSectionPicture($sectionId);
}

// Артикул/бренд в $item['PROPERTIES'] бывают пустыми: у части товаров
// (в т.ч. аналогов в поиске по своему складу) CML2_ARTICLE/CML2_MANUFACTURER
// не заполнены, а данные лежат в свойствах "Артикул"/"Бренд", заведённых
// вручную без CML2_-кода (их нет в PROPERTY_CODE компонента). Дочитываем
// все свойства такого товара напрямую и подставляем найденное.
$propNameAliases = ['CML2_ARTICLE' => 'артикул', 'CML2_MANUFACTURER' => 'бренд'];
foreach ($arResult['ITEMS'] as $key => $item) {
    $missing = [];
    foreach ($propNameAliases as $code => $name) {
        $value = $item['PROPERTIES'][$code]['VALUE'] ?? '';
        if (is_array($value)) $value = reset($value);
        if (trim((string)$value) === '') $missing[$code] = $name;
    }
    if (!$missing) continue;

    $found = [];
    $rsProps = CIBlockElement::GetProperty((int)$item['IBLOCK_ID'], (int)$item['ID'], ['sort' => 'asc'], ['EMPTY' => 'N']);
    while ($prop = $rsProps->Fetch()) {
        $value = trim((string)($prop['VALUE'] ?? ''));
        if ($value === '') continue;
        $propName = mb_strtolower(trim((string)$prop['NAME']));
        foreach ($missing as $code => $name) {
            if (isset($found[$code])) continue;
            if ($prop['CODE'] === $code || $propName === $name) $found[$code] = $value;
        }
    }
    foreach ($found as $code => $value) {
        $arResult['ITEMS'][$key]['PROPERTIES'][$code]['VALUE'] = $value;
    }
}

// Плашка «Зимняя» — свойство WIPER_WINTER (cron/fill_wiper_properties.php).
// В PROPERTY_CODE списка его нет, поэтому дочитываем: один запрос на инфоблок,
// и только там, где свойство заведено — фильтр по несуществующему свойству
// Битрикс игнорирует и отдал бы все товары.
$idsByIblock = [];
foreach ($arResult['ITEMS'] as $item) {
    $idsByIblock[(int)$item['IBLOCK_ID']][] = (int)$item['ID'];
}
$winterIds = [];
foreach ($idsByIblock as $iblockId => $iblockItemIds) {
    if (!CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => 'WIPER_WINTER'])->Fetch()) continue;
    $rs = CIBlockElement::GetList([], ['IBLOCK_ID' => $iblockId, 'ID' => $iblockItemIds, '!PROPERTY_WIPER_WINTER' => false], false, false, ['ID']);
    while ($row = $rs->Fetch()) $winterIds[(int)$row['ID']] = true;
}
foreach ($arResult['ITEMS'] as $key => $item) {
    $arResult['ITEMS'][$key]['IS_WINTER'] = isset($winterIds[(int)$item['ID']]);
}

if ($removedCount > 0 && isset($arResult['NAV_RESULT'])) {
    $nav = &$arResult['NAV_RESULT'];
    $nav->NavRecordCount = max(0, (int)$nav->NavRecordCount - $removedCount);
    $nav->NavPageCount = ceil($nav->NavRecordCount / $nav->NavPageSize);

    // Если текущая страница > максимума — редирект на последнюю
    if ($nav->NavPageNomer > $nav->NavPageCount && $nav->NavPageCount > 0) {
        $url = $APPLICATION->GetCurPageParam('PAGEN_1=' . $nav->NavPageCount, ['PAGEN_1']);
        LocalRedirect($url);
    }
}
