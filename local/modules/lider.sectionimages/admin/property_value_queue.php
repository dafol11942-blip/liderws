<?php

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Lider\SectionImages\BraveWebClient;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\OpenAiCompatibleClient;
use Lider\SectionImages\ProductValueGenerator;
use Lider\SectionImages\PropertyRepository;
use Lider\SectionImages\WebPageDownloader;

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
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'generate_values') {
    $respond(['success' => false, 'errors' => ['Действие не поддерживается.']], 405);
}
if (!check_bitrix_sessid()) {
    $respond(['success' => false, 'errors' => ['Сессия истекла. Обновите страницу и повторите запуск.']], 403);
}

Loader::includeModule('lider.sectionimages');
Loader::includeModule('iblock');

$productId = (int)($_POST['product_id'] ?? 0);
$categoryId = (string)($_POST['category_id'] ?? '');
if ($productId <= 0 || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $categoryId)) {
    $respond(['success' => false, 'errors' => ['Некорректный товар или категория.']], 422);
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
$braveEnvironmentKey = getenv('BRAVE_SEARCH_API_KEY');
$braveApiKey = is_string($braveEnvironmentKey) && trim($braveEnvironmentKey) !== ''
    ? trim($braveEnvironmentKey)
    : trim((string)Option::get($moduleId, 'brave_api_key', ''));

$schemaStore = new CandidateStore((int)$USER->GetID(), 'property-schemas');
$schema = $schemaStore->getByKey($categoryId);
$productStore = new CandidateStore((int)$USER->GetID(), 'product-categories');
$found = $productStore->get($productId);
if (!$schema || empty($schema['last_apply_report'])) {
    $respond(['success' => false, 'errors' => ['Сначала примените шаблон свойств категории.']], 422);
}
if (!$found || (string)($found['classification']['category_id'] ?? '') !== $categoryId) {
    $respond(['success' => false, 'errors' => ['Товар не найден в выбранной категории.']], 422);
}
if ($apiKey === '') {
    $respond(['success' => false, 'errors' => ['Не задан API-ключ ИИ.']], 422);
}

@set_time_limit(360);
try {
    $client = new OpenAiCompatibleClient($apiKey, $endpoint, $model, $requestDelayMs);
    $webClient = $braveApiKey !== '' ? new BraveWebClient($braveApiKey) : null;
    $generator = new ProductValueGenerator($client, new PropertyRepository(), $webClient, new WebPageDownloader());
    $draft = $generator->generate((array)$found['product'], $schema);
    $valueStore = new CandidateStore((int)$USER->GetID(), 'property-values');
    $valueStore->put($productId, $draft);
    foreach ((array)$draft['errors'] as $error) {
        $_SESSION['LIDER_PRODUCT_CLASSIFICATION_VALUE_QUEUE_ERRORS'][] = 'Товар «' . $found['product']['NAME'] . '»: ' . $error;
    }
    $proposed = 0;
    foreach ($draft['properties'] as $property) {
        if (!empty($property['selected'])) {
            $proposed++;
        }
    }
    $respond([
        'success' => true,
        'product_id' => $productId,
        'proposed' => $proposed,
        'errors' => $draft['errors'],
    ]);
} catch (Throwable $e) {
    $message = 'Товар «' . $found['product']['NAME'] . '»: ' . $e->getMessage();
    $_SESSION['LIDER_PRODUCT_CLASSIFICATION_VALUE_QUEUE_ERRORS'][] = $message;
    $respond([
        'success' => true,
        'product_id' => $productId,
        'fatal' => in_array((int)$e->getCode(), [401, 402, 403, 429], true),
        'errors' => [$message],
    ]);
}
