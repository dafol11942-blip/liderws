<?php
/**
 * search/ajax.php v30 — оркестрация поиска у поставщиков, переписана с нуля.
 *
 * ЦЕЛЬ: по запросу brand+article отдать (1) ВСЕ предложения точного совпадения от
 * ВСЕХ поставщиков и (2) для КАЖДОГО найденного аналога — тоже предложения ВСЕХ
 * поставщиков, которые его продают. Цена/остаток всегда живые (магазин), никогда
 * не отдаются из кэша.
 *
 * Опросить сразу всех поставщиков по всем аналогам синхронно нельзя — при 10+
 * аналогах это сотни HTTP-запросов и десятки секунд. Поэтому 2 фазы:
 *
 *   PHASE 1 (action=search, синхронно, ~10-15с):
 *     - точный запрос ко ВСЕМ поставщикам;
 *     - у поставщиков, которые умеют отдавать кроссы одним ответом, — ещё и
 *       кросс-запрос (это и есть ОБНАРУЖЕНИЕ аналогов: их бренды+артикулы
 *       складываются в crossPairs). Отдаётся сразу — пользователь видит результат.
 *
 *   PHASE 2 (action=crossload, фон, вызывается фронтендом сразу после Phase 1):
 *     - DISCOVERY: поставщики, которых нет в Phase 1 (см. NO_CROSS_DISCOVERY_SUPPLIERS),
 *       спрашиваются на СВОЙ список кроссов — иначе аналоги, известные только им,
 *       не появятся вообще;
 *     - COVERAGE: для каждой найденной пары (включая только что открытые) —
 *       запрос ко ВСЕМ поставщикам, которые её ещё не подтвердили в Phase 1.
 *
 * Три особенности поставщиков, выясненные на живых логах — их нарушение молча
 * возвращает 0 результатов, поэтому держим их явно как константы, а не забываем:
 *   - NO_CROSS_DISCOVERY_SUPPLIERS: медленно/нестабильно отвечают на массовый
 *     кросс-запрос (with_crosses=true) внутри Phase 1 — там их не трогаем.
 *   - RATE_SENSITIVE_SUPPLIERS: у них анти-бот/rate-limit защита — залп из 6+
 *     одновременных запросов (Phase 2 всегда бьёт залпом) роняет ответы в 0,
 *     единичные запросы работают нормально. Идут отдельным пулом с limit=1.
 *   - brandsMatch(): бренд у аналога почти никогда не совпадает дословно с
 *     искомым (MANN vs MANN-FILTER) — точное сравнение строк здесь неверно.
 *
 * Кэш (b_search_offer_cache) — ТОЛЬКО короткий негативный список «этого у
 * поставщика точно нет» (см. cacheSkipList/cacheSave). Он не хранит цену для
 * показа пользователю и не может её вернуть — только экономит время на заведомо
 * пустых запросах при повторной докрутке.
 */

ini_set('display_errors', 0);
set_time_limit(120);

// ═══ PROGRESS — лёгкий путь БЕЗ Bitrix bootstrap ═══
// Опрашивается каждые 700мс с фронта; полный bitrix prolog_before.php здесь не нужен
// и раньше создавал конкуренцию за PHP-FPM воркеры с самим поиском/crossload.
if (($_GET['action'] ?? '') === 'progress') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    $taskId = trim($_GET['task'] ?? '');
    $f = sys_get_temp_dir() . '/srch_' . preg_replace('/[^a-f0-9]/', '', $taskId) . '.json';
    if (!$taskId) { echo json_encode(['percent' => 0, 'message' => 'Нет задачи', 'done' => false]); exit; }
    if (file_exists($f)) { readfile($f); } else { echo json_encode(['percent' => 0, 'message' => 'Ожидание...', 'done' => false]); }
    exit;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');

CModule::IncludeModule('iblock');
CModule::IncludeModule('catalog');
require_once $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/init.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/lib/Search/BrandNormalizer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/lib/Search/OfferTokenStore.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/init_pricing.php';
use Lider\Search\BrandNormalizer;
use Lider\Search\OfferTokenStore;
use Bitrix\Main\Application;

// Роль пользователя и накопитель токенов «предложение → реальные склад/поставщик/цена»
// вычисляются один раз на запрос — см. offerRow() и sanitizeOffer() ниже.
$IS_MANAGER   = isManager();
$OFFER_TOKENS = [];

// ═══════════════════════════ КОНФИГ ═══════════════════════════

// Сколько часов доверяем "негативному" кэшу (b_search_offer_cache, quantity=-1).
const SEARCH_CACHE_SKIP_TTL_HOURS = 1;

// Верхняя граница числа кросс-пар (аналогов) за один поиск — защита от аномально
// длинных списков. Было снижено с 80 до 30: при 80 парах Phase2 регулярно рассылал
// 500-600+ запросов к 9 поставщикам и стабильно упиралось в дедлайн ~24с на каждый
// поиск — на виртуальном хостинге с ограниченными ресурсами это приводило к
// перегрузке и убийству PHP-FPM пула хостом. Поднято до 40 для замера реального
// времени докрутки при увеличенном лимите — если хостинг снова начнёт падать
// или докрутка будет стабильно не укладываться в клиентский таймаут (90с,
// см. fetchWithTimeout в search/index.php), нужно вернуть 30 или найти
// компромисс между ними.
const MAX_ANALOG_PAIRS = 40;

// Не умеют/нестабильно умеют отдавать кроссы ОДНИМ массовым запросом внутри
// Phase 1 (with_crosses=true) — там их спрашивают только на точное совпадение.
// Их собственный список кроссов узнаём отдельно в Phase 2 (блок DISCOVERY в crossload).
const NO_CROSS_DISCOVERY_SUPPLIERS = ['autoeuro', 'ixora', 'tatparts', 'autopiter'];

// Роняют ответ в 0 при параллельном залпе из нескольких запросов (анти-бот/rate-limit
// по IP на их стороне) — Phase 2 всегда бьёт залпом по всем парам сразу, поэтому эти
// поставщики идут отдельным пулом с не более чем 1 одновременным соединением.
const RATE_SENSITIVE_SUPPLIERS = ['moskvorechie', 'partkom', 'ixora', 'autoruss', 'stparts', 'agidel'];

$action  = $_GET['action'] ?? '';
$article = trim($_GET['article'] ?? '');
$taskId  = trim($_GET['task'] ?? '');

if (!$article && $action !== 'progress' && $action !== 'crossload') {
    echo json_encode(['error' => 'Укажите артикул']);
    exit;
}

$normArt   = $article ? BrandNormalizer::normalizeArticle($article) : '';
$factory   = getSupplierFactory();
$suppliers = $factory->allAvailable();

// ═══════════════════════════ ОБЩИЕ УТИЛИТЫ ═══════════════════════════

/** MANN vs MANN-FILTER и т.п. — у аналога бренд почти никогда не совпадает дословно. */
function brandsMatch(string $a, string $b): bool {
    if ($a === $b) return true;
    $lenA = mb_strlen($a);
    $lenB = mb_strlen($b);
    if ($lenA < 4 || $lenB < 4) return false;
    return mb_strpos($a, $b) !== false || mb_strpos($b, $a) !== false;
}

/** Нормализованный артикул+бренд ответа совпадают с искомой парой? */
function itemMatchesPair($it, string $normBrand, string $normArticle): bool {
    if (BrandNormalizer::normalizeArticle((string)($it->article ?? '')) !== $normArticle) return false;
    return brandsMatch(BrandNormalizer::normalize((string)($it->brand ?? '')), $normBrand);
}

/**
 * Строка предложения для фронтенда. $preferDescription — для точного совпадения
 * приоритет description (собственное поле поставщика для найденного товара),
 * для аналогов — приоритет name (там обычно понятнее написан сам товар).
 */
function offerRow(string $code, $it, bool $preferDescription = false): array {
    global $suppliers, $OFFER_TOKENS;

    $name = (string)($it->name ?? '');
    $desc = (string)($it->description ?? '');
    $basePrice = (float)($it->price ?? 0);
    $quantity  = (int)($it->quantity ?? 0);
    $realWarehouse = (string)($it->warehouse ?? '');

    $connector = $suppliers[$code] ?? null;
    $maskedWarehouse = ($realWarehouse !== '' && $connector && method_exists($connector, 'maskWarehouseName'))
        ? $connector->maskWarehouseName($realWarehouse)
        : $realWarehouse;

    $returnable   = (bool)($it->returnable ?? true);
    // Минимальная партия заказа (кратность) — ПартКом: minQuantity, Москворечье:
    // packing. Поле выбора количества на фронте стартует с этого значения и
    // шагает им же (2 → 4 → 6…), см. addToCartControl() в search/index.php.
    $multiplicity = max(1, (int)($it->multiplicity ?? 1));
    $unit         = (string)($it->unit ?: 'шт.');
    // Вероятность поставки — чисто информационная, не нужна для оформления
    // заказа, поэтому в OFFER_TOKENS (используется только add-to-cart'ом) не
    // кладём, а сразу в отдаваемый наружу массив.
    $reliability  = $it->reliabilityPercent ?? null;
    $refusal      = $it->refusalPercent ?? null;

    $token = bin2hex(random_bytes(8));
    $OFFER_TOKENS[$token] = [
        'supplier'       => $code,
        'warehouse'      => $realWarehouse,
        'name'           => $preferDescription ? ($desc ?: $name) : ($name ?: $desc),
        'price'          => $basePrice,
        'quantity'       => $quantity,
        'delivery_days'  => (int)($it->deliveryDays ?? -1),
        'delivery_label' => $it->deliveryLabel ?? null,
        'delivery_time'  => $it->deliveryTimeLabel ?? null,
        'order_meta'     => $it->orderMeta ?? [],
        'returnable'     => $returnable,
        'multiplicity'   => $multiplicity,
        'unit'           => $unit,
    ];

    return [
        // Внутренние поля (реальные значения) — используются для сортировки/дедупа/кэша
        // ниже по файлу; наружу отдаются только через sanitizeOffer().
        'supplier'          => $code,
        'warehouse'         => $realWarehouse,
        'warehouse_masked'  => $maskedWarehouse,
        'name'              => $name,
        'description'       => $preferDescription ? ($desc ?: $name) : ($name ?: $desc),
        'price'             => $basePrice,
        'client_price'      => getClientPrice($basePrice),
        'quantity'          => $quantity,
        'quantity_label'    => $quantity > 10 ? 'Много' : (string)$quantity,
        'offer_token'       => $token,
        'delivery_days'     => (int)($it->deliveryDays ?? -1),
        'delivery_label'    => $it->deliveryLabel ?? null,
        'delivery_time'     => $it->deliveryTimeLabel ?? null,
        'delivery_today'    => (bool)($it->deliveryToday ?? false),
        'delivery_deadline' => $it->deliveryDeadline ?? null,
        'returnable'        => $returnable,
        'multiplicity'      => $multiplicity,
        'unit'              => $unit,
        'reliability_percent' => $reliability,
        'refusal_percent'     => $refusal,
    ];
}

/** Клиентский вид предложения — единственное, что уходит в JSON. Реальный склад и код
 *  поставщика для не-менеджера сюда никогда не попадают (только замаскированный склад
 *  и opaque offer_token, по которому настоящий склад восстанавливается на бэкенде при
 *  добавлении в корзину — см. OfferTokenStore). */
function sanitizeOffer(array $o): array {
    global $IS_MANAGER;
    $out = [
        'warehouse'         => $IS_MANAGER ? $o['warehouse'] : $o['warehouse_masked'],
        'name'              => $o['name'],
        'description'       => $o['description'],
        'client_price'      => $o['client_price'],
        'quantity'          => $o['quantity'],
        'quantity_label'    => $IS_MANAGER ? (string)$o['quantity'] : $o['quantity_label'],
        'offer_token'       => $o['offer_token'],
        'delivery_days'     => $o['delivery_days'],
        'delivery_label'    => $o['delivery_label'],
        'delivery_time'     => $o['delivery_time'],
        'delivery_today'    => $o['delivery_today'],
        'delivery_deadline' => $o['delivery_deadline'],
        'returnable'        => (bool)($o['returnable'] ?? true),
        'multiplicity'      => (int)($o['multiplicity'] ?? 1),
        'unit'              => (string)($o['unit'] ?? 'шт.'),
        'reliability_percent' => $o['reliability_percent'] ?? null,
        'refusal_percent'     => $o['refusal_percent'] ?? null,
    ];
    if ($IS_MANAGER) {
        $out['supplier']   = $o['supplier'];
        $out['base_price'] = $o['price'];
    }
    return $out;
}

/** @param array<int,array> $offers */
function sanitizeOffers(array $offers): array {
    return array_map('sanitizeOffer', $offers);
}

function sortOffers(array &$offers): void {
    usort($offers, function ($a, $b) {
        // Сначала срок доставки (неизвестный срок -1 считаем худшим), затем клиентская цена
        // (то, что реально определяет «самое дешёвое предложение» для покупателя).
        $da = $a['delivery_days'] >= 0 ? $a['delivery_days'] : PHP_INT_MAX;
        $db = $b['delivery_days'] >= 0 ? $b['delivery_days'] : PHP_INT_MAX;
        if ($da !== $db) return $da <=> $db;
        return $a['client_price'] <=> $b['client_price'];
    });
}

/** Параллельный пул запросов. $maxPerHost=0 — без ограничения соединений на хост. */
function curlExec(array $requests, float $deadline = 15.0, int $maxPerHost = 0): array {
    if (empty($requests)) return [];
    $mh = curl_multi_init();
    if ($maxPerHost > 0 && defined('CURLMOPT_MAX_HOST_CONNECTIONS')) {
        curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, $maxPerHost);
    }
    $handles = [];
    foreach ($requests as $key => $req) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $req['url'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $req['headers'] ?? [],
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_ENCODING       => '',
        ]);
        if (($req['method'] ?? 'GET') === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if (!empty($req['body'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $req['body']);
        }
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
    }
    $running = null;
    $start = microtime(true);
    do {
        curl_multi_exec($mh, $running);
        if ($running > 0) curl_multi_select($mh, 0.1);
        if (microtime(true) - $start > $deadline) break;
    } while ($running > 0);
    $results = [];
    foreach ($handles as $key => $ch) {
        $body = curl_multi_getcontent($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $results[$key] = ($http === 200 && $body && strlen($body) > 10) ? $body : null;
    }
    curl_multi_close($mh);
    return $results;
}

/**
 * Как curlExec(), но RATE_SENSITIVE_SUPPLIERS уходят отдельным пулом с
 * limit=1 соединение на хост — общий залп им нельзя (см. константу выше).
 * $codeOf($key) должна вернуть код поставщика по ключу запроса.
 *
 * limit=1 на хост означает СТРОГО последовательные запросы к каждому из этих
 * поставщиков (параллельно друг с другом, но не сами с собой) — при 30 парах
 * аналогов (MAX_ANALOG_PAIRS) старый slowDeadline=20с успевал покрыть едва
 * ли половину пар одного такого поставщика, остальные тихо терялись без
 * ошибки (curlExec просто не успевал до них дойти). 35с — по-прежнему с
 * запасом ниже клиентского таймаута докрутки (90с, см. search/index.php)
 * и лимита PHP set_time_limit(120) с учётом discovery≤15с + fast≤25с.
 */
function curlExecSplit(array $requests, callable $codeOf, float $fastDeadline = 25.0, float $slowDeadline = 35.0, int $fastPerHost = 3): array {
    $fast = [];
    $slow = [];
    foreach ($requests as $key => $req) {
        if (in_array($codeOf($key), RATE_SENSITIVE_SUPPLIERS, true)) { $slow[$key] = $req; }
        else { $fast[$key] = $req; }
    }
    $responses = curlExec($fast, $fastDeadline, $fastPerHost);
    if (!empty($slow)) {
        $responses += curlExec($slow, $slowDeadline, 1);
    }
    return $responses;
}

function progFile($taskId) {
    return sys_get_temp_dir() . '/srch_' . preg_replace('/[^a-f0-9]/', '', $taskId) . '.json';
}
function progWrite($taskId, $pct, $msg): void {
    @file_put_contents(progFile($taskId), json_encode(
        ['percent' => (int)$pct, 'message' => $msg, 'done' => false],
        JSON_UNESCAPED_UNICODE
    ));
}

/**
 * Защита от дублирующихся запросов с ОДНИМ И ТЕМ ЖЕ task (наблюдалось в логах:
 * браузер/прокси повторяет ещё не завершившийся search/crossload — каждый такой
 * запрос это 500+ параллельных curl к 9 поставщикам и ~20-24с работы, дубль
 * поверх дубля способен исчерпать пул воркеров PHP-FPM и "уронить" сайт для
 * остальных посетителей). Второй запрос с тем же (action,taskId) ждёт первый
 * через flock() и отдаёт его уже посчитанный результат вместо повторной работы.
 */
function taskLockPath(string $action, string $taskId): string {
    return sys_get_temp_dir() . '/srch_lock_' . $action . '_' . preg_replace('/[^a-f0-9]/', '', $taskId) . '.lock';
}
function taskResultPath(string $action, string $taskId): string {
    return sys_get_temp_dir() . '/srch_result_' . $action . '_' . preg_replace('/[^a-f0-9]/', '', $taskId) . '.json';
}
/** @return resource дескриптор блокировки — держать открытым до releaseTaskLock() */
function acquireTaskLock(string $action, string $taskId) {
    $fp = @fopen(taskLockPath($action, $taskId), 'c');
    if ($fp) flock($fp, LOCK_EX);
    return $fp;
}
function releaseTaskLock($fp): void {
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
}
/** Кэшированный результат ещё свеж (тот же поиск, только что посчитан первым запросом)? */
function cachedTaskResult(string $action, string $taskId): ?string {
    $f = taskResultPath($action, $taskId);
    if (is_file($f) && (time() - filemtime($f)) < 90) {
        $body = @file_get_contents($f);
        if ($body !== false && $body !== '') return $body;
    }
    return null;
}
function saveTaskResult(string $action, string $taskId, string $json): void {
    @file_put_contents(taskResultPath($action, $taskId), $json);
}

/**
 * Глобальный лимит одновременных докруток (crossload) НА ВЕСЬ САЙТ, а не только
 * защита от дублей одного task. В логах nginx зафиксировано: несколько докруток
 * (500+ запросов и ~20-24с работы каждая) наложились друг на друга, воркер
 * бэкенда упал прямо посреди обработки ("upstream prematurely closed connection"),
 * оба backend-узла ушли в "no live upstreams", и сайт не восстанавливался сам
 * ~1.5 часа. Докрутка — это фоновое обогащение уже показанных Phase1-результатов
 * аналогами, а не обязательная часть ответа, поэтому при превышении лимита
 * безопаснее пропустить её в этот раз, чем рисковать повторным падением сайта.
 */
const CROSSLOAD_MAX_CONCURRENT = 2;

/** @return resource|null слот занят — вернуть дескриптор; все заняты — null */
function acquireCrossloadSlot() {
    for ($i = 0; $i < CROSSLOAD_MAX_CONCURRENT; $i++) {
        $fp = @fopen(sys_get_temp_dir() . "/srch_crossload_slot_$i.lock", 'c');
        if (!$fp) continue;
        if (flock($fp, LOCK_EX | LOCK_NB)) return $fp;
        fclose($fp);
    }
    return null;
}
function releaseCrossloadSlot($fp): void {
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
}

// ═══════════════════════════ КЭШ (только негативный список) ═══════════════════════════
// b_search_offer_cache: (supplier_code, brand_norm, article_norm) → офферы ИЛИ
// сентинел (quantity=-1) "проверено, пусто". Цена/остаток из кэша НИКОГДА не
// показываются пользователю — только сигнал "не спрашивать живьём повторно".

function cacheDb() {
    return Application::getConnection();
}

/** @return array<string,bool> "supplier|brand_norm|article_norm" => true (пропустить живой запрос) */
function cacheSkipList(array $pairs, int $ttlHours): array {
    if (empty($pairs)) return [];
    $db = cacheDb();
    $helper = $db->getSqlHelper();
    $conds = [];
    $seen = [];
    foreach ($pairs as $p) {
        $k = $p['brand_norm'] . '|' . $p['article_norm'];
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $conds[] = "(brand_norm='" . $helper->forSql($p['brand_norm']) . "' AND article_norm='" . $helper->forSql($p['article_norm']) . "')";
    }
    if (empty($conds)) return [];

    $ttlHours = max(1, $ttlHours);
    $sql = "SELECT supplier_code, brand_norm, article_norm
            FROM b_search_offer_cache
            WHERE quantity = -1 AND updated_at > (NOW() - INTERVAL {$ttlHours} HOUR) AND (" . implode(' OR ', $conds) . ")";

    $skip = [];
    try {
        $rows = $db->query($sql)->fetchAll();
    } catch (\Throwable $e) {
        error_log('[search/ajax] CACHE skiplist error: ' . $e->getMessage());
        return [];
    }
    foreach ($rows as $row) {
        $skip[$row['supplier_code'] . '|' . $row['brand_norm'] . '|' . $row['article_norm']] = true;
    }
    return $skip;
}

/** $offers = [] → пишет сентинел (поставщика спросили живьём, у него пусто). */
function cacheSave(string $supplierCode, string $brandNorm, string $articleNorm, array $offers): void {
    $db = cacheDb();
    $helper = $db->getSqlHelper();
    try {
        if (empty($offers)) {
            $sql = "INSERT INTO b_search_offer_cache
                    (supplier_code, brand_norm, article_norm, warehouse, name, description, price, quantity, delivery_days, updated_at)
                    VALUES ('" . $helper->forSql($supplierCode) . "','" . $helper->forSql($brandNorm) . "','" . $helper->forSql($articleNorm) . "','','','',0,-1,-1,NOW())
                    ON DUPLICATE KEY UPDATE quantity = -1, updated_at = NOW()";
            $db->query($sql);
            return;
        }
        $values = [];
        foreach ($offers as $o) {
            $values[] = "('" . $helper->forSql($supplierCode) . "','" . $helper->forSql($brandNorm) . "','" . $helper->forSql($articleNorm) . "','"
                . $helper->forSql(mb_substr((string)($o['warehouse'] ?? ''), 0, 190)) . "','"
                . $helper->forSql(mb_substr((string)($o['name'] ?? ''), 0, 255)) . "','"
                . $helper->forSql(mb_substr((string)($o['description'] ?? ''), 0, 500)) . "',"
                . (float)($o['price'] ?? 0) . "," . (int)($o['quantity'] ?? 0) . "," . (int)($o['delivery_days'] ?? -1) . ",NOW())";
        }
        $sql = "INSERT INTO b_search_offer_cache
                (supplier_code, brand_norm, article_norm, warehouse, name, description, price, quantity, delivery_days, updated_at)
                VALUES " . implode(',', $values) . "
                ON DUPLICATE KEY UPDATE name=VALUES(name), description=VALUES(description),
                    quantity=VALUES(quantity), delivery_days=VALUES(delivery_days), updated_at=NOW()";
        $db->query($sql);
    } catch (\Throwable $e) {
        error_log('[search/ajax] CACHE save error: ' . $e->getMessage());
    }
}

// ═══════════════════════════ ACTION: crossload (Phase 2) ═══════════════════════════

if ($action === 'crossload') {
    // Дубль того же task (браузер/прокси повторил ещё не завершившийся запрос) —
    // не повторяем 500+ параллельных запросов к поставщикам, ждём первый и отдаём его результат.
    $crosslockFp = acquireTaskLock('crossload', $taskId);
    $cached = cachedTaskResult('crossload', $taskId);
    if ($cached !== null) {
        releaseTaskLock($crosslockFp);
        echo $cached;
        exit;
    }

    // Глобальный лимит одновременных докруток на весь сайт — если уже CROSSLOAD_MAX_CONCURRENT
    // докруток выполняется прямо сейчас (кем угодно), не запускаем ещё одну героическую волну
    // из 500+ запросов поверх них, а мягко пропускаем докрутку в этот раз. Искомые товары
    // (Phase1) уже показаны пользователю — теряется только обогащение аналогами.
    $crossloadSlotFp = acquireCrossloadSlot();
    if ($crossloadSlotFp === null) {
        releaseTaskLock($crosslockFp);
        echo json_encode(['done' => true, 'analog_offers' => [], 'new_analogs' => [], 'throttled' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    progWrite($taskId, 1, 'Начинаем поиск аналогов...');

    $crossJson = trim($_REQUEST['crossPairs'] ?? '');
    $crossPairs = $crossJson !== '' ? json_decode($crossJson, true) : null;
    if (!is_array($crossPairs)) $crossPairs = [];
    $crossPairs = array_slice($crossPairs, 0, MAX_ANALOG_PAIRS, true);

    $brandOrig  = trim($_REQUEST['brand'] ?? '');
    $numberOrig = trim($_REQUEST['number'] ?? '');


    $analogOffers   = [];  // gk => [offer, ...]
    $newAnalogsMeta = [];  // gk => {brand, article, description} — новые карточки для фронтенда

    // ── DISCOVERY: поставщики вне Phase1-кросс-поиска (NO_CROSS_DISCOVERY_SUPPLIERS)
    // спрашиваются на СВОЙ список кроссов по исходному запросу — иначе аналоги,
    // известные только им, вообще никогда не попадут в выдачу.
    if ($brandOrig !== '' && $numberOrig !== '') {
        $discReqs = [];
        foreach (NO_CROSS_DISCOVERY_SUPPLIERS as $code) {
            if (!isset($suppliers[$code])) continue;
            $req = $suppliers[$code]->buildSearchRequest($brandOrig, $numberOrig, true);
            if ($req) $discReqs[$code] = $req;
        }
        if (!empty($discReqs)) {
            $tDisc = microtime(true);
            $discResponses = curlExec($discReqs, 15.0);
            $newPairs = 0;
            foreach ($discResponses as $code => $body) {
                if (!$body) continue;
                try { $items = $suppliers[$code]->parseSearchResponse($body, $brandOrig, $numberOrig); }
                catch (\Throwable $e) { continue; }
                foreach ($items as $it) {
                    if (count($crossPairs) >= MAX_ANALOG_PAIRS) break;
                    $ia = BrandNormalizer::normalizeArticle((string)($it->article ?? ''));
                    $ib = BrandNormalizer::normalize((string)($it->brand ?? ''));
                    $gk = $ib . '|' . $ia;
                    if (isset($crossPairs[$gk])) continue; // уже знаем эту пару от других поставщиков
                    $crossPairs[$gk] = [
                        'brand_orig'   => (string)($it->brand ?? ''),
                        'article_orig' => (string)($it->article ?? ''),
                        'brand_norm'   => $ib,
                        'article_norm' => $ia,
                        '_from'        => [$code],
                    ];
                    $newAnalogsMeta[$gk] = [
                        'brand'       => (string)($it->brand ?? ''),
                        'article'     => (string)($it->article ?? ''),
                        'description' => (string)($it->description ?? $it->name ?? ''),
                    ];
                    $analogOffers[$gk][] = offerRow($code, $it);
                    $newPairs++;
                }
            }
        }
    }

    if (empty($crossPairs)) {
        progWrite($taskId, 100, 'Поиск завершён');
        $out = json_encode(['done' => true, 'analog_offers' => $analogOffers, 'new_analogs' => $newAnalogsMeta], JSON_UNESCAPED_UNICODE);
        saveTaskResult('crossload', $taskId, $out);
        releaseTaskLock($crosslockFp);
        releaseCrossloadSlot($crossloadSlotFp);
        echo $out;
        exit;
    }

    // ── Кэш: кого не спрашиваем живьём (недавно точно пусто). Цена/остаток отсюда
    // не берутся никогда — только пропуск заведомо пустых пар.
    $lookupPairs = array_map(
        fn($p) => ['brand_norm' => $p['brand_norm'], 'article_norm' => $p['article_norm']],
        $crossPairs
    );
    $skipList = cacheSkipList($lookupPairs, SEARCH_CACHE_SKIP_TTL_HOURS);

    // ── COVERAGE: brand_orig+article_orig у КАЖДОГО поставщика, который ещё не
    // подтвердил эту пару (ни в Phase1 через _from, ни только что в discovery).
    $allReqs = [];
    $reqInfo = []; // key => [code, ck]
    foreach ($crossPairs as $ck => $pair) {
        $already = $pair['_from'] ?? [];
        foreach ($suppliers as $code => $c) {
            if (in_array($code, $already, true)) continue;
            if (isset($skipList[$code . '|' . $ck])) continue;
            $req = $c->buildSearchRequest($pair['brand_orig'], $pair['article_orig'], false);
            if (!$req) continue;
            $key = $code . '|' . $ck;
            $allReqs[$key] = $req;
            $reqInfo[$key] = [$code, $ck];
        }
    }

    $t0 = microtime(true);
    progWrite($taskId, 10, "Ищем аналоги: опрашиваем " . count($allReqs) . " предложений...");
    // Один параллельный пул вместо ручных "волн" — curl сам держит лимит соединений
    // на хост и тут же подхватывает следующий запрос, не дожидаясь остальных хостов.
    // RATE_SENSITIVE_SUPPLIERS — отдельно, см. curlExecSplit().
    $responses = curlExecSplit($allReqs, fn($key) => $reqInfo[$key][0]);
    progWrite($taskId, 90, 'Обрабатываем ответы поставщиков...');

    // ── Разбор ответов ──
    $suppStats = []; // code => [req, pass, add]
    $toCache   = []; // "code|ck" => offers[] — что реально спросили живьём сейчас

    foreach ($responses as $respKey => $body) {
        [$code, $ck] = $reqInfo[$respKey] ?? [null, null];
        if ($code === null) continue;

        $suppStats[$code] ??= [0, 0, 0];
        $suppStats[$code][0]++;

        if (!$body) continue; // нет ответа/таймаут — в кэш не пишем, попробуем в следующий поиск

        $pair = $crossPairs[$ck] ?? null;
        if (!$pair) continue;

        try {
            $items = $suppliers[$code]->parseSearchResponse($body, $pair['brand_orig'], $pair['article_orig']);
        } catch (\Throwable $e) { continue; }

        $toCache[$code . '|' . $ck] = []; // живой ответ получен, даже если ниже 0 совпадений — это факт
        $added = 0;
        foreach ($items as $it) {
            if (!itemMatchesPair($it, $pair['brand_norm'], $pair['article_norm'])) continue;
            $offer = offerRow($code, $it);
            $analogOffers[$ck][] = $offer;
            $toCache[$code . '|' . $ck][] = $offer;
            $added++;
        }
        $suppStats[$code][1] += $added;
        $suppStats[$code][2] += $added;
    }

    foreach ($toCache as $cacheKey => $offers) {
        [$code, $ck] = explode('|', $cacheKey, 2);
        $pair = $crossPairs[$ck] ?? null;
        if (!$pair) continue;
        cacheSave($code, $pair['brand_norm'], $pair['article_norm'], $offers);
    }

    $statsLines = [];
    foreach ($suppStats as $code => $st) {
        $statsLines[] = "$code:{$st[0]}req/{$st[1]}pass/{$st[2]}add";
    }

    foreach ($analogOffers as &$offers) {
        sortOffers($offers);
        $offers = sanitizeOffers($offers);
    }
    unset($offers);

    OfferTokenStore::save($taskId, $OFFER_TOKENS);

    progWrite($taskId, 100, 'Поиск завершён');
    $out = json_encode(['done' => true, 'analog_offers' => $analogOffers, 'new_analogs' => $newAnalogsMeta], JSON_UNESCAPED_UNICODE);
    saveTaskResult('crossload', $taskId, $out);
    releaseTaskLock($crosslockFp);
    releaseCrossloadSlot($crossloadSlotFp);
    echo $out;
    exit;
}

// ═══════════════════════════ ACTION: brands ═══════════════════════════

if ($action === 'brands') {

    // ВАЖНО: LOGIC=>OR должен остаться ВЛОЖЕННЫМ подмассивом, а не слитым в один
    // уровень с IBLOCK_ID/ACTIVE через array_merge — иначе весь фильтр становится
    // "IBLOCK_ID=55 ИЛИ ACTIVE=Y ИЛИ ..." и возвращает почти весь каталог.
    $localOrBlock = ['LOGIC' => 'OR',
        ['%NAME' => $article], ['PROPERTY_CML2_ARTICLE' => $article],
        ['%PROPERTY_CML2_ARTICLE' => $article], ['%DETAIL_TEXT' => $article],
        ['PROPERTY_CML2_MANUFACTURER' => $article], ['%PROPERTY_CML2_MANUFACTURER' => $article],
    ];
    // Артикулы на своём складе (и кросс-номера в DETAIL_TEXT аналогов) хранятся слитно
    // ("273012B010"), запрос с разделителями ("27301-2B010") иначе не находил ни сам
    // товар, ни его аналоги на складе — см. тот же фикс в search/index.php.
    if ($normArt !== '' && $normArt !== mb_strtolower($article)) {
        $localOrBlock[] = ['%NAME' => $normArt];
        $localOrBlock[] = ['PROPERTY_CML2_ARTICLE' => $normArt];
        $localOrBlock[] = ['%PROPERTY_CML2_ARTICLE' => $normArt];
        $localOrBlock[] = ['%DETAIL_TEXT' => $normArt];
        $localOrBlock[] = ['PROPERTY_CML2_MANUFACTURER' => $normArt];
        $localOrBlock[] = ['%PROPERTY_CML2_MANUFACTURER' => $normArt];
    }
    $localFilter = [
        'IBLOCK_ID' => [55, 56, 57],
        'ACTIVE'    => 'Y',
        $localOrBlock,
    ];
    $localRes   = CIBlockElement::GetList([], $localFilter, false, false, ['ID']);
    $localCount = $localRes->SelectedRowsCount();

    $brandReqs = [];
    foreach ($suppliers as $code => $c) {
        $req = $c->buildBrandsRequest($article);
        if ($req) $brandReqs[$code] = $req;
    }
    $responses = curlExec($brandReqs);

    $allRaw = [];
    foreach ($responses as $code => $body) {
        if (!$body) continue;
        try {
            $items = $suppliers[$code]->parseBrandsResponse($body, $article);
            foreach ($items as $it) { $it['source'] = $code; $allRaw[] = $it; }
        } catch (\Throwable $e) {}
    }

    $brandMap = [];
    foreach ($allRaw as $br) {
        $b = trim((string)($br['brand'] ?? ''));
        $a = trim((string)($br['article_nr'] ?? ($br['article'] ?? '')));
        if ($b === '' || $a === '') continue;
        $key = BrandNormalizer::groupKey($b, $a);
        if (!isset($brandMap[$key])) {
            $brandMap[$key] = ['brands' => [], 'articles' => [], 'description' => '', 'sources' => []];
        }
        $brandMap[$key]['brands'][$br['source']]   = $b;
        $brandMap[$key]['articles'][$br['source']] = $a;
        if (!in_array($br['source'], $brandMap[$key]['sources'], true)) {
            $brandMap[$key]['sources'][] = $br['source'];
        }
        $desc = (string)($br['description'] ?? '');
        if (mb_strlen($desc) > mb_strlen($brandMap[$key]['description'])) {
            $brandMap[$key]['description'] = $desc;
        }
    }

    $brands = [];
    foreach ($brandMap as $key => $info) {
        $db = BrandNormalizer::displayBrand(reset($info['brands']));
        $da = BrandNormalizer::pickDisplayArticle($info['articles'], '');
        $isExact = (BrandNormalizer::normalizeArticle($da) === $normArt);
        $brands[] = [
            'brand'       => $db,
            'article'     => $da,
            'description' => $info['description'],
            'sources'     => array_values($info['sources']),
            'type'        => $isExact ? 'exact' : 'analog',
        ];
    }
    usort($brands, function ($a, $b) {
        if ($a['type'] !== $b['type']) return $a['type'] === 'exact' ? -1 : 1;
        return count($b['sources']) - count($a['sources']);
    });

    echo json_encode([
        'brands'      => $brands,
        'local_count' => $localCount,
        'article'     => $article,
    ], JSON_UNESCAPED_UNICODE);

// ═══════════════════════════ ACTION: search (Phase 1) ═══════════════════════════

} elseif ($action === 'search') {

    $brandOrig  = trim($_GET['brand'] ?? '');
    $numberOrig = trim($_GET['number'] ?? $_GET['article'] ?? '');
    if (!$brandOrig) { echo json_encode(['error' => 'Укажите бренд']); exit; }
    if (!$taskId) { $taskId = md5($article . $brandOrig . time() . rand()); }

    // Дубль того же task (браузер/прокси повторил ещё не завершившийся запрос) —
    // не запускаем весь Phase1-опрос поставщиков заново, ждём первый и отдаём его результат.
    $searchLockFp = acquireTaskLock('search', $taskId);
    $cachedSearch = cachedTaskResult('search', $taskId);
    if ($cachedSearch !== null) {
        releaseTaskLock($searchLockFp);
        echo $cachedSearch;
        exit;
    }

    $tTotal = microtime(true);

    $normBrand = BrandNormalizer::normalize($brandOrig);
    $normNum   = BrandNormalizer::normalizeArticle($numberOrig);

    progWrite($taskId, 5, 'Запрашиваем поставщиков...');

    // "exact|" — без кроссов (точное совпадение), "cross|" — с кроссами (обнаружение
    // аналогов). Оба запроса нужны от каждого поставщика: exact| даёт максимум
    // предложений искомого товара, cross| — то же самое ПЛЮС список аналогов.
    $r1Reqs = [];
    foreach ($suppliers as $code => $c) {
        $reqExact = $c->buildSearchRequest($brandOrig, $numberOrig, false);
        if ($reqExact) $r1Reqs['exact|' . $code] = $reqExact;

        $withCrosses = !in_array($code, NO_CROSS_DISCOVERY_SUPPLIERS, true);
        $reqCross = $c->buildSearchRequest($brandOrig, $numberOrig, $withCrosses);
        if ($reqCross) $r1Reqs['cross|' . $code] = $reqCross;
    }

    $t0 = microtime(true);
    $responses = curlExec($r1Reqs, 15.0);
    progWrite($taskId, 75, 'Обрабатываем ответы поставщиков...');

    $exactOffers  = [];
    $analogGroups = []; // gk => {brand_orig, article_orig, description, offers[]}
    $crossPairs   = []; // gk => {brand_orig, article_orig, brand_norm, article_norm, _from[]}
    $seenCross    = [$normBrand . '|' . $normNum => true]; // сам искомый товар — не аналог себе

    // Цикл 1 — exact|: только точные совпадения, максимум предложений искомого.
    foreach ($responses as $respKey => $body) {
        if (!$body || strpos($respKey, 'exact|') !== 0) continue;
        $code = substr($respKey, 6);
        try { $items = $suppliers[$code]->parseSearchResponse($body, $brandOrig, $numberOrig); }
        catch (\Throwable $e) { continue; }
        foreach ($items as $it) {
            if (!itemMatchesPair($it, $normBrand, $normNum)) continue;
            $exactOffers[] = offerRow($code, $it, true);
        }
    }

    // Цикл 2 — cross|: точные совпадения (доп. подстраховка) + обнаружение аналогов.
    $toCachePhase1 = []; // "code|gk" => offers[] — сразу кладём в кэш, экономит будущим поискам
    foreach ($responses as $respKey => $body) {
        if (!$body || strpos($respKey, 'cross|') !== 0) continue;
        $code = substr($respKey, 6);
        try { $items = $suppliers[$code]->parseSearchResponse($body, $brandOrig, $numberOrig); }
        catch (\Throwable $e) { continue; }

        foreach ($items as $it) {
            $ia = BrandNormalizer::normalizeArticle((string)($it->article ?? ''));
            $ib = BrandNormalizer::normalize((string)($it->brand ?? ''));
            $gk = $ib . '|' . $ia;

            if ($ia === $normNum && brandsMatch($ib, $normBrand)) {
                $exactOffers[] = offerRow($code, $it, true);
            } else {
                if (!isset($analogGroups[$gk])) {
                    $analogGroups[$gk] = [
                        'brand_orig'   => (string)($it->brand ?? ''),
                        'article_orig' => (string)($it->article ?? ''),
                        'description'  => '',
                        'offers'       => [],
                    ];
                }
                $desc = (string)($it->description ?? '');
                if (mb_strlen($desc) > mb_strlen($analogGroups[$gk]['description'])) {
                    $analogGroups[$gk]['description'] = $desc;
                }
                $offer = offerRow($code, $it);
                $analogGroups[$gk]['offers'][] = $offer;
                $toCachePhase1[$code . '|' . $gk][] = $offer;
            }

            if (!isset($seenCross[$gk])) {
                $seenCross[$gk] = true;
                $crossPairs[$gk] = [
                    'brand_orig'   => (string)($it->brand ?? ''),
                    'article_orig' => (string)($it->article ?? ''),
                    'brand_norm'   => $ib,
                    'article_norm' => $ia,
                    '_from'        => [$code],
                ];
            } elseif (isset($crossPairs[$gk]) && !in_array($code, $crossPairs[$gk]['_from'], true)) {
                $crossPairs[$gk]['_from'][] = $code;
            }
        }
    }

    // Кросс-офферы, найденные живьём в Phase1, тоже кладём в кэш (негативный список
    // не пострадает — сюда попадают только реальные положительные результаты).
    foreach ($toCachePhase1 as $cacheKey => $offers) {
        [$code, $gk] = explode('|', $cacheKey, 2);
        [$bn, $an] = array_pad(explode('|', $gk, 2), 2, '');
        if ($bn === '' || $an === '') continue;
        cacheSave($code, $bn, $an, $offers);
    }

    // Дедуп: один и тот же оффер иногда приходит и от exact|, и от cross| одного поставщика.
    $seenExact = [];
    $uniqueExact = [];
    foreach ($exactOffers as $o) {
        $key = $o['supplier'] . '|' . $o['warehouse'] . '|' . $o['price'];
        if (isset($seenExact[$key])) continue;
        $seenExact[$key] = true;
        $uniqueExact[] = $o;
    }
    $exactOffers = $uniqueExact;

    $crossPairs = array_slice($crossPairs, 0, MAX_ANALOG_PAIRS, true);
    $crossCount = count($crossPairs);
    // $analogGroups ключи совпадают 1:1 с $crossPairs (оба заполняются в одном цикле
    // выше), но БЕЗ этого фильтра $analogGroups остаётся полным, а $crossPairs — обрезан
    // до MAX_ANALOG_PAIRS. Аналог, отброшенный из crossPairs, но оставшийся в analogGroups,
    // показывался пользователю с предложениями только того ОДНОГО поставщика, чей ответ его
    // принёс в Phase 1 — Phase 2 (докрутка по всем остальным поставщикам) его уже не видит,
    // потому что crossPairs не пришлёт его во фронтенд для докрутки. Обрезаем оба одинаково.
    $analogGroups = array_intersect_key($analogGroups, $crossPairs);

    progWrite($taskId, 100, 'Готово');

    $resp = [];
    if (!empty($exactOffers)) {
        sortOffers($exactOffers);
        $resp['exact'] = ['brand' => $brandOrig, 'article' => $numberOrig, 'suppliers' => sanitizeOffers($exactOffers)];
    }

    $analogs = [];
    foreach ($analogGroups as $gk => $grp) {
        $offers = $grp['offers'];
        sortOffers($offers);
        $prices = array_column($offers, 'client_price');
        $days   = array_column($offers, 'delivery_days');
        $qtys   = array_column($offers, 'quantity');
        $activePrices = array_filter($prices, fn($p) => $p > 0);
        $activeDays   = array_filter($days, fn($d) => $d >= 0);
        $totalQty = array_sum($qtys);
        $analogs[] = [
            'key'            => $gk,
            'brand'          => $grp['brand_orig'],
            'article'        => $grp['article_orig'],
            'description'    => $grp['description'],
            'best_price'     => $activePrices ? min($activePrices) : 0,
            'best_delivery'  => $activeDays ? min($activeDays) : null,
            'total_qty'      => $totalQty,
            'total_qty_label' => ($IS_MANAGER || $totalQty <= 10) ? ($totalQty . ' шт.') : 'Много',
            'has_instock'    => count(array_filter($qtys, fn($q) => $q > 0)) > 0,
            'suppliers'      => sanitizeOffers($offers),
        ];
    }
    usort($analogs, function ($a, $b) {
        if ($a['has_instock'] !== $b['has_instock']) return $b['has_instock'] - $a['has_instock'];
        $dA = $a['best_delivery'] ?? 999; $dB = $b['best_delivery'] ?? 999;
        if ($dA !== $dB) return $dA - $dB;
        return $a['best_price'] - $b['best_price'];
    });

    $resp['analogs']     = $analogs;
    $resp['task_id']     = $taskId;
    $resp['phase']       = 1;
    $resp['cross_count'] = $crossCount;
    $resp['crossPairs']  = $crossPairs;

    OfferTokenStore::save($taskId, $OFFER_TOKENS);

    // Без JSON_NUMERIC_CHECK: он превращал строки вида "07.10" (дата доставки) в число 7.1,
    // а артикулы с ведущими нулями — в числа. Числовые поля и так типизированы выше.
    $out = json_encode($resp, JSON_UNESCAPED_UNICODE);
    saveTaskResult('search', $taskId, $out);
    releaseTaskLock($searchLockFp);
    echo $out;

} else {
    echo json_encode(['error' => 'Неизвестный action']);
}
