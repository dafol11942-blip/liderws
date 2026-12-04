<?php

use Bitrix\Main\Loader;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\ProductRepository;

ob_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

global $USER;
if (!$USER->IsAuthorized() || !$USER->IsAdmin()) {
    http_response_code(403);
    echo 'Доступ только для администраторов.';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');
$candidateStore = new CandidateStore((int)$USER->GetID(), 'products');
$productsRepository = new ProductRepository();
$foundProducts = [];
foreach ($candidateStore->all() as $productId => $found) {
    if ($productsRepository->getEmptyProduct((int)$productId)) {
        $foundProducts[$productId] = $found;
    }
}
$showEmptyResults = true;
$actionUrl = '/bitrix/admin/lider_sectionimages.php?entity=products&lang=' . LANGUAGE_ID;
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
require __DIR__ . '/product_results_panel.php';
