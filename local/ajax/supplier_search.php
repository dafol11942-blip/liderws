<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php');

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$query = trim((string)($_GET['q'] ?? ''));
$query = mb_substr($query, 0, 120);
if (mb_strlen($query) < 2) {
    echo json_encode([
        'success' => false,
        'message' => 'Введите не менее двух символов.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

CModule::IncludeModule('iblock');
CModule::IncludeModule('catalog');

$cacheKey = 'livesearch_v2_' . md5(mb_strtolower($query));
$cache = new \Lider\Search\SearchCacheManager('/search/livesearch', 120);
$payload = $cache->get($cacheKey);

if ($payload === null) {
    try {
        $result = (new \Lider\Search\LocalCatalogSearch())->search($query, 1, 8);
        $items = [];
        foreach ($result['items'] as $item) {
            $image = $item['DETAIL_PICTURE']['SRC']
                ?? $item['PREVIEW_PICTURE']['SRC']
                ?? $item['SECTION_PICTURE_SRC']
                ?? '/local/templates/lider_modern/assets/images/no-photo.svg';
            $items[] = [
                'name' => $item['NAME'],
                'article' => (string)($item['PROPERTIES']['CML2_ARTICLE']['VALUE'] ?? ''),
                'brand' => (string)($item['PROPERTIES']['CML2_MANUFACTURER']['VALUE'] ?? ''),
                'price' => (float)($item['ITEM_PRICES'][0]['PRICE'] ?? 0),
                'quantity' => (int)$item['QUANTITY'],
                'image_url' => $image,
                'detail_url' => $item['DETAIL_PAGE_URL'],
                'local_id' => (int)$item['ID'],
            ];
        }
        $payload = ['total' => $result['total'], 'items' => $items];
        $cache->set($cacheKey, $payload, 120);
    } catch (\Throwable $e) {
        error_log('[live-search] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Не удалось выполнить поиск. Попробуйте ещё раз.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

echo json_encode([
    'success' => true,
    'query' => $query,
    'total' => (int)$payload['total'],
    'items' => $payload['items'],
], JSON_UNESCAPED_UNICODE);
