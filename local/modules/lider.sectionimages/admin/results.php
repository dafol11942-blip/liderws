<?php

use Bitrix\Main\Loader;
use Lider\SectionImages\CandidateStore;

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
$sessionKey = 'LIDER_SECTION_IMAGES_CANDIDATES';
$candidateStore = new CandidateStore((int)$USER->GetID());
if (!$candidateStore->all() && !empty($_SESSION[$sessionKey]) && is_array($_SESSION[$sessionKey])) {
    $candidateStore->replace($_SESSION[$sessionKey]);
    unset($_SESSION[$sessionKey]);
}

$foundSections = $candidateStore->all();
$showEmptyResults = true;
$actionUrl = '/bitrix/admin/lider_sectionimages.php?lang=' . LANGUAGE_ID;
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
require __DIR__ . '/results_panel.php';
