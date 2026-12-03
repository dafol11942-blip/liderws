<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Lider\SectionImages\BraveImageClient;
use Lider\SectionImages\CandidateSelector;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\ImageDownloader;
use Lider\SectionImages\SectionImageService;
use Lider\SectionImages\SectionRepository;

$respond = static function (array $data, int $httpCode = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($httpCode);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

ob_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

global $USER;
if (!$USER->IsAuthorized() || !$USER->IsAdmin()) {
    $respond(['success' => false, 'errors' => ['Доступ только для администраторов.']], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(['success' => false, 'errors' => ['Метод не поддерживается.']], 405);
}
if (!check_bitrix_sessid()) {
    $respond(['success' => false, 'errors' => ['Сессия истекла. Обновите страницу и повторите запуск.']], 403);
}

Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');

$moduleId = 'lider.sectionimages';
$sessionKey = 'LIDER_SECTION_IMAGES_CANDIDATES';
$candidateStore = new CandidateStore((int)$USER->GetID());
if (!$candidateStore->all() && !empty($_SESSION[$sessionKey]) && is_array($_SESSION[$sessionKey])) {
    $candidateStore->replace($_SESSION[$sessionKey]);
    unset($_SESSION[$sessionKey]);
}

if (($_POST['action'] ?? '') === 'dismiss') {
    $sectionId = (int)($_POST['section_id'] ?? 0);
    if ($sectionId <= 0) {
        $respond(['success' => false, 'errors' => ['Не указан раздел.']], 422);
    }
    $candidateStore->remove($sectionId);
    $respond(['success' => true]);
}

$selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['section_ids'] ?? [])))));
$environmentKey = getenv('BRAVE_SEARCH_API_KEY');
$apiKey = is_string($environmentKey) && trim($environmentKey) !== ''
    ? trim($environmentKey)
    : trim((string)Option::get($moduleId, 'brave_api_key', ''));

if (!$selectedIds) {
    $respond(['success' => false, 'errors' => ['Не выбраны разделы для поиска.']], 422);
}
if (count($selectedIds) > 10) {
    $respond(['success' => false, 'errors' => ['В одной партии допускается не более 10 разделов.']], 422);
}
if ($apiKey === '') {
    $respond(['success' => false, 'errors' => ['Не задан ключ Brave Search API.']], 422);
}


$errors = [];
$successes = [];
$fatal = false;
$sectionsRepository = new SectionRepository();
$emptySections = $sectionsRepository->getEmptySections();
@set_time_limit(120);

try {
    $service = new SectionImageService(
        new BraveImageClient($apiKey),
        new CandidateSelector(),
        new ImageDownloader(),
        $sectionsRepository
    );
    $completedRequests = 0;
    foreach ($selectedIds as $sectionId) {
        if (!isset($emptySections[$sectionId])) {
            $errors[] = 'Раздел #' . $sectionId . ' уже содержит изображение или недоступен.';
            continue;
        }
        if ($completedRequests > 0) {
            usleep(1100000);
        }
        try {
            $candidateStore->put($sectionId, $service->findCandidates(
                $emptySections[$sectionId],
                (string)($_POST['query_overrides'][$sectionId] ?? '')
            ));
            $successes[] = 'Для раздела «' . $emptySections[$sectionId]['NAME'] . '» подобраны изображения.';
        } catch (Throwable $e) {
            $errors[] = 'Раздел «' . $emptySections[$sectionId]['NAME'] . '»: ' . $e->getMessage();
            if ((int)$e->getCode() === 402) {
                $fatal = true;
                break;
            }
        }
        $completedRequests++;
    }
} catch (Throwable $e) {
    $errors[] = $e->getMessage();
}

$_SESSION[$sessionKey . '_QUEUE_ERRORS'] = array_merge(
    (array)($_SESSION[$sessionKey . '_QUEUE_ERRORS'] ?? []),
    $errors
);

$respond([
    'success' => true,
    'fatal' => $fatal,
    'succeeded' => count($successes),
    'errors' => $errors,
]);
