<?php

namespace Lider\SectionImages;

use RuntimeException;

class BraveImageClient
{
    private const ENDPOINT = 'https://api.search.brave.com/res/v1/images/search';

    private string $apiKey;

    public function __construct(string $apiKey)
    {
        $this->apiKey = trim($apiKey);
        if ($this->apiKey === '') {
            throw new RuntimeException('Не задан ключ Brave Search API.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для работы модуля требуется PHP-расширение cURL.');
        }
    }

    public function search(string $query, int $count = 12): array
    {
        $url = self::ENDPOINT . '?' . http_build_query([
            'q' => $query,
            'country' => 'RU',
            'search_lang' => 'ru',
            'safesearch' => 'strict',
            'spellcheck' => 'true',
            'count' => max(1, min(50, $count)),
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
            throw new RuntimeException('Ошибка соединения с Brave Search: ' . $error);
        }
        if ($httpCode === 401 || $httpCode === 403) {
            throw new RuntimeException('Brave Search отклонил API-ключ (HTTP ' . $httpCode . ').');
        }
        if ($httpCode === 402) {
            throw new RuntimeException(
                'Требуется оплата или продление тарифа Brave Search (HTTP 402). Проверьте баланс и подписку в кабинете Brave.',
                402
            );
        }
        if ($httpCode === 429) {
            throw new RuntimeException('Превышен лимит запросов Brave Search. Повторите попытку позже.');
        }
        if ($httpCode === 400) {
            throw new RuntimeException('Brave Search отклонил запрос. Проверьте, что Image Search включён в тариф API.');
        }
        if ($httpCode !== 200) {
            throw new RuntimeException('Brave Search вернул HTTP ' . $httpCode . '.');
        }

        $data = json_decode((string)$response, true);
        if (!is_array($data) || !isset($data['results']) || !is_array($data['results'])) {
            throw new RuntimeException('Brave Search вернул некорректный ответ.');
        }

        return $data;
    }
}
