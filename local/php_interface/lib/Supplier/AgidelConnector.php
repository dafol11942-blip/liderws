<?php
namespace Lider\Supplier;

use Lider\Search\BrandNormalizer;
use Lider\Search\SearchResultItem;

class AgidelConnector implements SupplierInterface
{
    private bool $enabled;
    private string $apiKey;
    private string $baseUrl;
    private int $timeout;

    public function __construct(array $config = [])
    {
        $this->enabled = (bool)($config['ENABLED'] ?? false);
        $this->apiKey = trim((string)($config['API_KEY'] ?? ''));
        $this->baseUrl = rtrim((string)($config['BASE_URL'] ?? 'https://www.agdl.ru'), '/');
        $this->timeout = max(3, (int)($config['TIMEOUT'] ?? 10));
    }

    public function getCode(): string
    {
        return 'agidel';
    }

    public function getName(): string
    {
        return 'Агидель';
    }

    public function getWarehousePrefix(): string
    {
        return 'agd';
    }

    public function isAvailable(): bool
    {
        return $this->enabled && $this->apiKey !== '' && $this->baseUrl !== '';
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
        return $this->buildGetRequest('jsonGoods.py', ['isearch' => $article]);
    }

    public function parseBrandsResponse(string $responseBody, string $requestArticle = ''): array
    {
        $rows = $this->decodeGoodsResponse($responseBody, 'jsonGoods');
        $brands = [];
        foreach ($rows as $row) {
            $brand = trim((string)($row['M'] ?? ''));
            $article = trim((string)($row['A'] ?? $requestArticle));
            if ($brand === '' || $article === '') continue;

            $key = BrandNormalizer::groupKey($brand, $article);
            if (!isset($brands[$key])) {
                $brands[$key] = [
                    'brand' => $brand,
                    'article' => $article,
                    'article_nr' => $article,
                    'article_fix' => $article,
                    'description' => trim(strip_tags((string)($row['T'] ?? ''))),
                ];
            }
        }
        return array_values($brands);
    }

    public function buildSearchRequest(string $brand, string $article, bool $withCrosses = false): ?array
    {
        $brand = trim($brand);
        $article = trim($article);
        if (!$this->isAvailable() || $article === '') return null;
        if (!$withCrosses && $brand === '') return null;

        if ($withCrosses) {
            return $this->buildGetRequest('jsonCross.py', ['pn' => $article]);
        }
        return $this->buildGetRequest('jsonPartBrand.py', ['pn' => $article, 'brand' => $brand]);
    }

    public function parseSearchResponse(string $responseBody, string $brand, string $article): array
    {
        $rows = $this->decodeGoodsResponse($responseBody, 'search/articles');
        $results = [];
        $seen = [];

        foreach ($rows as $row) {
            $item = $this->buildResultItem($row, $brand, $article);
            if ($item === null) continue;

            $key = $item->stockId . '|' . $item->price . '|' . BrandNormalizer::groupKey($item->brand, $item->article);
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
        $response = $this->execCurl($request, 'jsonGoods');
        return $response !== null ? $this->parseBrandsResponse($response, $article) : [];
    }

    public function searchByBrandArticle(string $brand, string $article): array
    {
        $request = $this->buildSearchRequest($brand, $article);
        if (!$request) return [];
        $response = $this->execCurl($request, 'jsonPartBrand');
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
        $brand = trim((string)($row['M'] ?? $defaultBrand));
        $article = trim((string)($row['A'] ?? $defaultArticle));
        if ($brand === '' || $article === '') return null;

        $price = $this->number($row['P'] ?? 0);
        $quantity = max(0, (int)($row['K'] ?? 0));
        if ($price <= 0 && $quantity <= 0) return null;

        $offerId = (string)($row['Id'] ?? '');
        if ($offerId === '') return null;

        $warehouse = (int)$offerId > 0 ? 'Склад Агидель' : 'Склад партнёра Агидель';
        [$deliveryDays, $deliveryLabel] = $this->resolveDelivery($row);

        $item = new SearchResultItem();
        $item->source = $this->getCode();
        $item->article = $article;
        $item->brand = $brand;
        $item->name = trim(strip_tags((string)($row['T'] ?? '')));
        $item->price = $price;
        $item->quantity = $quantity;
        $item->multiplicity = $this->resolveMultiplicity($row);
        $item->unit = $this->unit($row);
        $item->deliveryDays = $deliveryDays;
        $item->deliveryPeriod = $deliveryDays === null ? null : $deliveryDays * 24;
        $item->deliveryLabel = $deliveryLabel;
        $item->deliveryToday = $deliveryDays === 0;
        $item->warehouse = $warehouse;
        $item->stockId = $offerId;
        $item->supplierName = $this->getName();
        $item->isSched = $quantity <= 0;
        $item->returnable = true;
        $item->orderMeta = [
            'id' => $offerId,
            'brand' => $brand,
            'number' => $article,
        ];
        $item->raw = [
            'di' => $row['di'] ?? null,
            'gid' => $row['gid'] ?? [],
            'mi' => $row['mi'] ?? null,
        ];
        return $item;
    }

    private function resolveDelivery(array $row, ?int $now = null): array
    {
        $now ??= time();
        $today = strtotime('today', $now);
        $actualTs = $this->nextIssueTimestamp($now);

        $rawDate = trim((string)($row['di'] ?? ''));
        if ($rawDate !== '') {
            $arrivalTs = strtotime($rawDate . ' 00:00:00');
            if ($arrivalTs !== false && $arrivalTs >= $today) {
                $apiActualTs = strtotime('+1 day', $arrivalTs);
                if ($apiActualTs > $actualTs) $actualTs = $apiActualTs;
            }
        }

        $days = (int)ceil(($actualTs - $today) / 86400);
        return [$days, $this->dayLabel($days, $actualTs)];
    }

    private function nextIssueTimestamp(int $now): int
    {
        // Рейсы: пн→ср, вт→пт, ср→пт, чт→вс, пт→вс, сб→ср, вс→ср.
        $offsets = [1 => 2, 2 => 3, 3 => 2, 4 => 3, 5 => 2, 6 => 4, 7 => 3];
        return strtotime(date('Y-m-d', $now) . ' +' . $offsets[(int)date('N', $now)] . ' days');
    }

    private function dayLabel(int $days, int $timestamp): string
    {
        if ($days === 0) return 'Сегодня';
        if ($days === 1) return 'Завтра';
        return date('d.m', $timestamp);
    }

    private function resolveMultiplicity(array $row): int
    {
        if (!empty($row['L']) && (int)$row['L'] > 0) return (int)$row['L'];

        $text = mb_strtolower(trim(strip_tags((string)($row['T'] ?? ''))));
        $patterns = [
            '/(?:в\s+уп\.?|уп\.)\s*(\d+)\s*шт/u',
            '/(?:упаковка|миним\.?\s*кол-во заказа|мин\.)\s*(\d+)\s*шт/u',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) return max(1, (int)$matches[1]);
        }
        return 1;
    }

    private function unit(array $row): string
    {
        foreach (['E', 'J'] as $field) {
            $unit = trim(strip_tags((string)($row[$field] ?? '')));
            if ($unit !== '' && mb_strlen($unit) <= 16) return $unit;
        }
        return 'шт.';
    }

    private function number($value): float
    {
        return is_numeric($value) ? (float)$value : (float)str_replace(',', '.', (string)$value);
    }

    private function buildGetRequest(string $operation, array $params): array
    {
        $params['uid'] = $this->apiKey;
        return [
            'url' => $this->baseUrl . '/' . ltrim($operation, '/') . '?' . http_build_query($params),
            'headers' => ['Accept: application/json'],
            'method' => 'GET',
            'body' => null,
        ];
    }

    private function decodeGoodsResponse(string $responseBody, string $operation): array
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
        if (isset($data['error'])) {
            $this->log($operation . ': API error ' . (string)$data['error']);
            return [];
        }
        return isset($data['goods']) && is_array($data['goods']) ? $data['goods'] : [];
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
            $root . '/upload/logs/agidel_' . date('Y-m-d') . '.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n",
            FILE_APPEND
        );
    }
}
