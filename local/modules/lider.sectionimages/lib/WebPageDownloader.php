<?php

namespace Lider\SectionImages;

use RuntimeException;

class WebPageDownloader
{
    private const MAX_BYTES = 2097152;
    private const MAX_TEXT_LENGTH = 15000;

    public function downloadText(string $url): string
    {
        $currentUrl = $url;
        $body = '';
        $httpCode = 0;
        $contentType = '';
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            $resolve = $this->assertPublicHttpsUrl($currentUrl);
            $body = '';
            $headers = '';
            $ch = curl_init($currentUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; LiderSectionImages/1.0; +https://liderws.ru/)',
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => $resolve,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$headers): int {
                    $headers .= $header;
                    return strlen($header);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $result = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            $error = curl_error($ch);
            curl_close($ch);

            if ($result === false || $error !== '') {
                throw new RuntimeException('Ошибка загрузки страницы: ' . $error);
            }
            if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
                if ($redirect === 3 || !preg_match('/^Location:\s*(.+?)\s*$/im', $headers, $match)) {
                    throw new RuntimeException('Страница источника вернула неподдерживаемый редирект.');
                }
                $currentUrl = $this->resolveRedirectUrl($currentUrl, trim($match[1]));
                continue;
            }
            break;
        }

        if ($httpCode !== 200 || $body === '') {
            throw new RuntimeException('Страница источника вернула HTTP ' . $httpCode . '.');
        }
        if ($contentType !== '' && !str_contains($contentType, 'html')) {
            throw new RuntimeException('Источник вернул не HTML-документ.');
        }
        $text = $this->extractText($body);
        if ($text === '') {
            throw new RuntimeException('Не удалось извлечь текст страницы.');
        }

        return mb_substr($text, 0, self::MAX_TEXT_LENGTH);
    }

    private function extractText(string $html): string
    {
        $html = (string)preg_replace('/<(script|style|noscript|svg)\b[^>]*>.*?<\/\1>/isu', ' ', $html);
        $html = (string)preg_replace('/<(?:br|\/p|\/div|\/li|\/tr|\/h[1-6]|\/section|\/article|\/table)\b[^>]*>/iu', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (preg_split('/\r?\n/u', $text) ?: [] as $line) {
            $line = trim((string)preg_replace('/\s+/u', ' ', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }
        if (preg_match('#^https://#i', $location)) {
            return $location;
        }
        $parts = parse_url($baseUrl);
        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string)($parts['path'] ?? '/');
        $directory = rtrim(str_replace(basename($path), '', $path), '/') . '/';

        return $origin . $directory . $location;
    }

    private function assertPublicHttpsUrl(string $url): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Некорректный адрес страницы.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $port = $parts['port'] ?? null;
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || ($port !== null && $port !== 443)) {
            throw new RuntimeException('Разрешена только HTTPS-загрузка публичных страниц.');
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);
        if (!is_array($addresses) || !$addresses) {
            throw new RuntimeException('Не удалось определить адрес сайта источника.');
        }
        foreach ($addresses as $address) {
            $publicIp = filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($publicIp !== false) {
                return [$host . ':443:' . $address];
            }
        }

        throw new RuntimeException('Загрузка страниц из приватной сети запрещена.');
    }
}
