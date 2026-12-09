<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Lider\SectionImages\AiProductCategoryClassifier;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\OpenAiCompatibleClient;
use Lider\SectionImages\ProductCategoryClassifier;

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
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'classify_ai') {
    $respond(['success' => false, 'errors' => ['Действие не поддерживается.']], 405);
}
if (!check_bitrix_sessid()) {
    $respond(['success' => false, 'errors' => ['Сессия истекла. Обновите страницу и повторите запуск.']], 403);
}

Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');

$productId = (int)($_POST['product_id'] ?? 0);
if ($productId <= 0) {
    $respond(['success' => false, 'errors' => ['Не указан товар.']], 422);
}

$moduleId = 'lider.sectionimages';
$environmentKey = getenv('OPENAI_API_KEY');
$apiKey = is_string($environmentKey) && trim($environmentKey) !== ''
    ? trim($environmentKey)
    : trim((string)Option::get($moduleId, 'ai_api_key', ''));
$environmentEndpoint = getenv('OPENAI_CHAT_COMPLETIONS_URL');
$endpoint = is_string($environmentEndpoint) && trim($environmentEndpoint) !== ''
    ? trim($environmentEndpoint)
    : trim((string)Option::get($moduleId, 'ai_endpoint', OpenAiCompatibleClient::DEFAULT_ENDPOINT));
$environmentModel = getenv('OPENAI_MODEL');
$model = is_string($environmentModel) && trim($environmentModel) !== ''
    ? trim($environmentModel)
    : trim((string)Option::get($moduleId, 'ai_model', OpenAiCompatibleClient::DEFAULT_MODEL));
$requestDelayMs = (int)Option::get($moduleId, 'ai_request_delay_ms', 1000);
if ($apiKey === '') {
    $respond(['success' => false, 'errors' => ['Не задан API-ключ ИИ.']], 422);
}

$candidateStore = new CandidateStore((int)$USER->GetID(), 'product-categories');
$found = $candidateStore->get($productId);
if (!$found || empty($found['classification']['needs_ai'])) {
    $respond(['success' => false, 'errors' => ['Товар уже имеет категорию или отсутствует в черновике.']], 422);
}

@set_time_limit(360);
try {
    $client = new OpenAiCompatibleClient($apiKey, $endpoint, $model, $requestDelayMs);
    $classifier = new AiProductCategoryClassifier($client, new ProductCategoryClassifier());
    $found['classification'] = $classifier->classify(
        (array)$found['product'],
        (string)$found['section_path']
    );
    $found['ai_model'] = $model;
    $found['updated_at'] = date('c');
    $candidateStore->put($productId, $found);
    $respond([
        'success' => true,
        'product_id' => $productId,
        'classification' => $found['classification'],
        'errors' => [],
    ]);
} catch (Throwable $e) {
    $message = 'Товар «' . $found['product']['NAME'] . '»: ' . $e->getMessage();
    $_SESSION['LIDER_PRODUCT_CLASSIFICATION_QUEUE_ERRORS'][] = $message;
    $respond([
        'success' => true,
        'product_id' => $productId,
        'fatal' => in_array((int)$e->getCode(), [401, 402, 403, 429], true),
        'errors' => [$message],
    ]);
}
