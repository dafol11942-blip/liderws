<?php
namespace Lider\Supplier;

use Lider\Search\BrandNormalizer;
use Lider\Search\SearchResultItem;

class StpartsConnector implements SupplierInterface
{
    private bool $enabled;
    private string $login;
    private string $passwordMd5;
    private string $baseUrl;
    private int $timeout;

    public function __construct(array $config = [])
    {
        $this->enabled = (bool)($config['ENABLED'] ?? false);
        $this->login = trim((string)($config['LOGIN'] ?? ''));
        $passwordMd5 = strtolower(trim((string)($config['PASSWORD_MD5'] ?? '')));
        if ($passwordMd5 === '' && !empty($config['PASSWORD'])) {
            $passwordMd5 = md5((string)$config['PASSWORD']);
        }
        $this->passwordMd5 = preg_match('/^[a-f0-9]{32}$/', $passwordMd5) ? $passwordMd5 : '';
        $this->baseUrl = rtrim((string)($config['BASE_URL'] ?? 'https://stpartsru.public.api.abcp.ru'), '/');
        $this->timeout = max(3, (int)($config['TIMEOUT'] ?? 8));
    }

    public function getCode(): string
    {
        return 'stparts';
    }

    public function getName(): string
    {
        return 'STPARTS';
    }

    public function getWarehousePrefix(): string
    {
        return 'stp';
    }

    public function isAvailable(): bool
    {
        return $this->enabled && $this->login !== '' && $this->passwordMd5 !== '' && $this->baseUrl !== '';
    }

    public function supportsCrossSearch(): bool
    {
        return true;
    }

    public function getSearchTimeout(): int
    {
        return $this->timeout;
    }

    public function maskWarehouseName(string $realName): string
    {
        return $this->getWarehousePrefix() . '_' . substr(md5(mb_strtolower(trim($realName))), 0, 8);
    }

    public function buildBrandsRequest(string $article): ?array
    {
        $article = trim($article);
        if (!$this->isAvailable() || mb_strlen($article) < 2) return null;

        return $this->buildGetRequest('search/brands', [
            'number' => $article,
            'useOnlineStocks' => 1,
        ]);
    }

    public function parseBrandsResponse(string $responseBody, string $requestArticle = ''): array
    {
        $rows = $this->decodeListResponse($responseBody, 'search/brands');
        $brands = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $brand = trim((string)($row['brand'] ?? ''));
            $article = trim((string)($row['number'] ?? $row['articleCode'] ?? $requestArticle));
            if ($brand === '' || $article === '') continue;

            $key = BrandNormalizer::groupKey($brand, $article);
            if (!isset($brands[$key])) {
                $brands[$key] = [
                    'brand' => $brand,
                    'article' => $article,
                    'article_nr' => $article,
                    'article_fix' => (string)($row['numberFix'] ?? $row['articleCodeFix'] ?? $article),
                    'description' => (string)($row['description'] ?? ''),
                ];
            }
        }
        return array_values($brands);
    }

    public function buildSearchRequest(string $brand, string $article, bool $withCrosses = false): ?array
    {
        $brand = trim($brand);
        $article = trim($article);
        if (!$this->isAvailable() || $brand === '' || $article === '') return null;

        return $this->buildGetRequest('search/articles', [
            'number' => $article,
            'brand' => $brand,
            'useOnlineStocks' => 1,
            'withOutAnalogs' => $withCrosses ? 0 : 1,
        ]);
    }

    public function parseSearchResponse(string $responseBody, string $brand, string $article): array
    {
        $rows = $this->decodeListResponse($responseBody, 'search/articles');
        $results = [];
        $seen = [];

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $item = $this->buildResultItem($row, $brand, $article);
            if ($item === null) continue;

            $key = $item->stockId . '|' . ($item->raw['item_key'] ?? '')
                . '|' . $item->price . '|' . BrandNormalizer::groupKey($item->brand, $item->article);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $results[] = $item;
            if (count($results) >= 160) break;
        }

        usort($results, function (SearchResultItem $a, SearchResultItem $b) {
            if ($a->isSched !== $b->isSched) return $a->isSched <=> $b->isSched;
            $daysA = $a->deliveryDays ?? PHP_INT_MAX;
            $daysB = $b->deliveryDays ?? PHP_INT_MAX;
            return $daysA <=> $daysB ?: $a->price <=> $b->price;
        });

        return $results;
    }

    public function searchBrands(string $article): array
    {
        $request = $this->buildBrandsRequest($article);
        if (!$request) return [];
        $response = $this->execCurl($request, 'search/brands');
        return $response !== null ? $this->parseBrandsResponse($response, $article) : [];
    }

    public function searchByBrandArticle(string $brand, string $article): array
    {
        $request = $this->buildSearchRequest($brand, $article);
        if (!$request) return [];
        $response = $this->execCurl($request, 'search/articles');
        return $response !== null ? $this->parseSearchResponse($response, $brand, $article) : [];
    }

    public function getDetail(string $article, string $brand): ?SearchResultItem
    {
        $items = $this->searchByBrandArticle($brand, $article);
        foreach ($items as $item) {
            if (!$item->isSched && $item->price > 0) return $item;
        }
        return $items[0] ?? null;
    }

    public function search(string $query): array
    {
        $query = trim($query);
        if (!$this->isAvailable() || mb_strlen($query) < 2) return [];

        $results = [];
        $seen = [];
        foreach (array_slice($this->searchBrands($query), 0, 5) as $brandRow) {
            foreach ($this->searchByBrandArticle($brandRow['brand'], $brandRow['article']) as $item) {
                $key = $item->source . '|' . $item->stockId . '|' . $item->price . '|' . $item->getDedupeKey();
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $results[] = $item;
                if (count($results) >= 30) break 2;
            }
        }
        return $results;
    }

    private function buildResultItem(array $row, string $defaultBrand, string $defaultArticle): ?SearchResultItem
    {
        $brand = trim((string)($row['brand'] ?? $defaultBrand));
        $article = trim((string)($row['number'] ?? $row['articleCode'] ?? $defaultArticle));
        if ($brand === '' || $article === '') return null;

        $price = $this->number($row['priceIn'] ?? $row['price'] ?? 0);
        $quantity = $this->parseAvailability($row['availability'] ?? 0);
        if ($price <= 0 && $quantity <= 0) return null;

        $hours = $this->deliveryHours($row);
        $deliveryDays = $hours === null ? null : (int)ceil($hours / 24);
        $warehouse = trim(html_entity_decode(strip_tags((string)($row['supplierDescription'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($warehouse === '') $warehouse = trim((string)($row['distributorCode'] ?? ''));
        if ($warehouse === '') $warehouse = $this->getName();

        $item = new SearchResultItem();
        $item->source = $this->getCode();
        $item->article = $article;
        $item->brand = $brand;
        $item->name = (string)($row['description'] ?? '');
        $item->price = $price;
        $item->quantity = $quantity;
        $item->multiplicity = max(1, (int)($row['packing'] ?? 1));
        $item->unit = 'шт.';
        $item->deliveryDays = $deliveryDays;
        $item->deliveryPeriod = $hours;
        $item->deliveryLabel = $deliveryDays === null ? null : $this->dayLabel($deliveryDays);
        $item->deliveryToday = $deliveryDays === 0;
        $item->warehouse = $warehouse;
        $item->stockId = (string)($row['supplierCode'] ?? $row['distributorId'] ?? '')
            . '|' . (string)($row['itemKey'] ?? '');
        $item->supplierName = $this->getName();
        $item->isSched = $quantity <= 0;
        $item->returnable = empty($row['noReturn']);
        $item->reliabilityPercent = !empty($row['deliveryProbability']) && is_numeric($row['deliveryProbability'])
            ? max(0, min(100, (int)round((float)$row['deliveryProbability']))) : null;
        $item->orderMeta = [
            'brand' => $brand,
            'number' => $article,
            'item_key' => (string)($row['itemKey'] ?? ''),
            'supplier_code' => (string)($row['supplierCode'] ?? ''),
            'code' => (string)($row['code'] ?? ''),
            'deadline' => isset($row['deliveryPeriod']) ? (int)$row['deliveryPeriod'] : null,
            'deadline_max' => isset($row['deliveryPeriodMax']) ? (int)$row['deliveryPeriodMax'] : null,
        ];
        $item->raw = [
            'item_key' => (string)($row['itemKey'] ?? ''),
            'distributor_id' => (string)($row['distributorId'] ?? ''),
            'last_update_time' => (string)($row['lastUpdateTime'] ?? ''),
            'availability_raw' => (string)($row['availability'] ?? ''),
        ];
        return $item;
    }

    private function parseAvailability($value): int
    {
        if (is_string($value)) $value = trim(str_replace(',', '.', $value));
        if (is_numeric($value)) {
            $number = (int)$value;
            if ($number >= 0) return $number;
            // ABCP: -1…-9 — неточное наличие, -10 и ниже — под заказ.
            return $number > -10 ? max(1, abs($number)) : 0;
        }

        $text = mb_strtolower(trim((string)$value));
        if ($text === '') return 0;
        if (str_contains($text, 'много') || str_contains($text, 'достаточно')) return 100;
        if (str_contains($text, 'мало') || str_contains($text, 'есть')) return 1;
        return 0;
    }

    private function deliveryHours(array $row): ?int
    {
        $period = isset($row['deliveryPeriod']) && is_numeric($row['deliveryPeriod'])
            ? max(0, (int)$row['deliveryPeriod']) : null;
        $periodMax = isset($row['deliveryPeriodMax']) && is_numeric($row['deliveryPeriodMax'])
            ? max(0, (int)$row['deliveryPeriodMax']) : null;

        if (!$periodMax && isset($row['deadlineReplace']) && is_numeric($row['deadlineReplace'])) {
            $period = max(0, (int)$row['deadlineReplace']);
        }
        if ($period === null && $periodMax === null) return null;
        return max($period ?? 0, $periodMax ?? 0);
    }

    private function dayLabel(int $days): string
    {
        if ($days === 0) return 'Сегодня';
        if ($days === 1) return 'Завтра';
        return date('d.m', strtotime('+' . $days . ' days'));
    }

    private function number($value): float
    {
        return is_numeric($value) ? (float)$value : (float)str_replace(',', '.', (string)$value);
    }

    private function buildGetRequest(string $operation, array $params): array
    {
        $params = array_merge([
            'userlogin' => $this->login,
            'userpsw' => $this->passwordMd5,
        ], $params);
        return [
            'url' => $this->baseUrl . '/' . ltrim($operation, '/') . '?' . http_build_query($params),
            'headers' => ['Accept: application/json'],
            'method' => 'GET',
            'body' => null,
        ];
    }

    private function decodeListResponse(string $responseBody, string $operation): array
    {
        if (strlen($responseBody) > 5000000) {
            $this->log($operation . ': ответ больше 5 МБ, пропущен');
            return [];
        }
        $data = json_decode($responseBody, true);
        if (!is_array($data)) {
            $this->log($operation . ': некорректный JSON');
            return [];
        }
        if (isset($data['errorCode']) || isset($data['errorMessage'])) {
            $this->log($operation . ': API error ' . (string)($data['errorCode'] ?? '')
                . ' ' . (string)($data['errorMessage'] ?? ''));
            return [];
        }
        if (array_is_list($data)) return $data;
        if (isset($data['items']) && is_array($data['items'])) return $data['items'];
        if (isset($data['data']) && is_array($data['data'])) return $data['data'];
        if (isset($data['brand']) && ($data['number'] ?? $data['articleCode'] ?? '') !== '') return [$data];

        $rows = [];
        foreach ($data as $row) {
            if (!is_array($row)) return [];
            $rows[] = $row;
        }
        return $rows;
    }

    private function execCurl(array $request, string $operation): ?string
    {
        $ch = curl_init($request['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $request['headers'],
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
        ]);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error !== '' || $httpCode !== 200 || !is_string($response)) {
            $this->log($operation . ': HTTP ' . $httpCode . ($error !== '' ? ' ' . $error : ''));
            return null;
        }
        return $response;
    }

    private function log(string $message): void
    {
        $root = $_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__, 4);
        @file_put_contents(
            $root . '/upload/logs/stparts_' . date('Y-m-d') . '.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n",
            FILE_APPEND
        );
    }
}
