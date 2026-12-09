<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\OpenAiCompatibleClient;
use Lider\SectionImages\PropertyRepository;
use Lider\SectionImages\PropertySchemaGenerator;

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
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'generate_schema') {
    $respond(['success' => false, 'errors' => ['Действие не поддерживается.']], 405);
}
if (!check_bitrix_sessid()) {
    $respond(['success' => false, 'errors' => ['Сессия истекла. Обновите страницу и повторите запуск.']], 403);
}

Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');

$categoryId = (string)($_POST['category_id'] ?? '');
if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $categoryId)) {
    $respond(['success' => false, 'errors' => ['Некорректная категория.']], 422);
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

$categoryName = '';
$sampleProducts = [];
$productStore = new CandidateStore((int)$USER->GetID(), 'product-categories');
foreach ($productStore->all() as $found) {
    $classification = (array)($found['classification'] ?? []);
    if ((string)($classification['category_id'] ?? '') !== $categoryId
        || !empty($classification['needs_ai'])) {
        continue;
    }
    $categoryName = (string)$classification['category_name'];
    $sampleProducts[] = (array)$found['product'];
    if (count($sampleProducts) >= 5) {
        break;
    }
}
if ($categoryName === '' || !$sampleProducts) {
    $respond(['success' => false, 'errors' => ['Категория не найдена в черновике классификации.']], 422);
}

@set_time_limit(360);
try {
    $client = new OpenAiCompatibleClient($apiKey, $endpoint, $model, $requestDelayMs);
    $generator = new PropertySchemaGenerator($client, new PropertyRepository());
    $schema = $generator->generate($categoryId, $categoryName, $sampleProducts);
    $schema['ai_model'] = $model;
    $schemaStore = new CandidateStore((int)$USER->GetID(), 'property-schemas');
    $schemaStore->putByKey($categoryId, $schema);
    $respond([
        'success' => true,
        'category_id' => $categoryId,
        'category_name' => $categoryName,
        'property_count' => count($schema['properties']),
        'errors' => [],
    ]);
} catch (Throwable $e) {
    $message = 'Категория «' . $categoryName . '»: ' . $e->getMessage();
    $_SESSION['LIDER_PRODUCT_CLASSIFICATION_SCHEMA_QUEUE_ERRORS'][] = $message;
    $respond([
        'success' => true,
        'category_id' => $categoryId,
        'fatal' => in_array((int)$e->getCode(), [401, 402, 403, 429], true),
        'errors' => [$message],
    ]);
}
