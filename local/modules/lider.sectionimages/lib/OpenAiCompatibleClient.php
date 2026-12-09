<?php

namespace Lider\SectionImages;

use RuntimeException;

class OpenAiCompatibleClient
{
    public const DEFAULT_ENDPOINT = 'https://api.openai.com/v1/chat/completions';
    public const DEFAULT_MODEL = 'gpt-4.1-mini';

    private string $apiKey;
    private string $endpoint;
    private string $model;
    private int $requestIntervalMicroseconds;

    public function __construct(
        string $apiKey,
        string $endpoint = self::DEFAULT_ENDPOINT,
        string $model = self::DEFAULT_MODEL,
        int $requestIntervalMs = 1000
    ) {
        $this->apiKey = trim($apiKey);
        $this->endpoint = self::validateEndpoint($endpoint);
        $this->model = trim($model);
        if ($requestIntervalMs < 0 || $requestIntervalMs > 60000) {
            throw new RuntimeException('Пауза между запросами должна быть от 0 до 60000 мс.');
        }
        $this->requestIntervalMicroseconds = $requestIntervalMs * 1000;
        if ($this->apiKey === '') {
            throw new RuntimeException('Не задан API-ключ ИИ.');
        }
        if ($this->model === '' || mb_strlen($this->model) > 100) {
            throw new RuntimeException('Укажите модель ИИ длиной до 100 символов.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для работы ИИ требуется PHP-расширение cURL.');
        }
    }

    public static function validateEndpoint(string $endpoint): string
    {
        $endpoint = trim($endpoint);
        if (!filter_var($endpoint, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Endpoint ИИ должен быть корректным HTTPS-адресом.');
        }
        $scheme = strtolower((string)parse_url($endpoint, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
        if ($scheme !== 'https' || $host === ''
            || parse_url($endpoint, PHP_URL_USER) !== null
            || parse_url($endpoint, PHP_URL_PASS) !== null
            || parse_url($endpoint, PHP_URL_QUERY) !== null
            || parse_url($endpoint, PHP_URL_FRAGMENT) !== null) {
            throw new RuntimeException('Endpoint ИИ должен быть HTTPS-адресом без авторизации, параметров и якоря.');
        }
        if ($host === 'localhost' || str_ends_with($host, '.local')) {
            throw new RuntimeException('Локальный endpoint ИИ не поддерживается.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP)
            && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new RuntimeException('Endpoint ИИ не должен указывать на частный или зарезервированный IP-адрес.');
        }

        return $endpoint;
    }

    public function getRequestIntervalMicroseconds(): int
    {
        return $this->requestIntervalMicroseconds;
    }

    public function completeJson(string $systemPrompt, string $userPrompt): array
    {
        $request = [
            'model' => $this->model,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];
        if ($this->isKimiK3()) {
            $request['reasoning_effort'] = 'low';
        } else {
            $request['temperature'] = 0;
        }
        $payload = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($payload === false) {
            throw new RuntimeException('Не удалось подготовить запрос к ИИ.');
        }

        $attempt = 0;
        do {
            $attempt++;
            $ch = curl_init($this->endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $this->apiKey,
                ],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $this->isKimiK3() ? 50 : 30,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($response === false || $error !== '') {
                throw new RuntimeException('Ошибка соединения с ИИ: ' . $error);
            }
            if ($httpCode === 429 && $attempt < 3) {
                sleep(65);
                continue;
            }
            if ($httpCode !== 200) {
                $message = $this->readErrorMessage((string)$response);
                throw new RuntimeException(
                    'API ИИ вернул HTTP ' . $httpCode . ($message !== '' ? ': ' . $message : '.'),
                    $httpCode
                );
            }
        } while ($httpCode !== 200);

        $data = json_decode((string)$response, true);
        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new RuntimeException('API ИИ вернул ответ без содержимого.');
        }
        $content = trim((string)preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', trim($content)));
        $result = json_decode($content, true);
        if (!is_array($result)) {
            throw new RuntimeException('ИИ вернул некорректный JSON.');
        }

        return $result;
    }

    private function isKimiK3(): bool
    {
        return preg_match('/^kimi-k3(?:[.\-]|$)/i', $this->model) === 1;
    }

    private function readErrorMessage(string $response): string
    {
        $data = json_decode($response, true);
        $message = $data['error']['message'] ?? '';
        if (!is_string($message)) {
            return '';
        }

        return mb_substr(trim($message), 0, 300);
    }
}
