<?php

namespace Lider\SectionImages;

use RuntimeException;

class BraveWebClient
{
    private const ENDPOINT = 'https://api.search.brave.com/res/v1/web/search';

    private string $apiKey;

    public function __construct(string $apiKey)
    {
        $this->apiKey = trim($apiKey);
        if ($this->apiKey === '') {
            throw new RuntimeException('Не задан ключ Brave Search API.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для веб-поиска требуется PHP-расширение cURL.');
        }
    }

    public function search(string $query, int $count = 5): array
    {
        $url = self::ENDPOINT . '?' . http_build_query([
            'q' => mb_substr(trim($query), 0, 300),
            'country' => 'RU',
            'search_lang' => 'ru',
            'safesearch' => 'strict',
            'spellcheck' => 'true',
            'count' => max(1, min(10, $count)),
            'text_decorations' => 'false',
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-Subscription-Token: ' . $this->apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || $error !== '') {
            throw new RuntimeException('Ошибка веб-поиска Brave: ' . $error);
        }
        if ($httpCode !== 200) {
            throw new RuntimeException('Brave Web Search вернул HTTP ' . $httpCode . '.', $httpCode);
        }
        $data = json_decode((string)$response, true);
        $rows = $data['web']['results'] ?? [];
        if (!is_array($rows)) {
            throw new RuntimeException('Brave Web Search вернул некорректный ответ.');
        }

        $result = [];
        foreach (array_slice($rows, 0, $count) as $row) {
            $url = trim((string)($row['url'] ?? ''));
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                continue;
            }
            $snippets = (array)($row['extra_snippets'] ?? []);
            array_unshift($snippets, (string)($row['description'] ?? ''));
            $result[] = [
                'title' => (string)($row['title'] ?? ''),
                'url' => $url,
                'text' => mb_substr(trim(implode("\n", array_filter(array_map('strval', $snippets)))), 0, 3000),
            ];
        }

        return $result;
    }
}
