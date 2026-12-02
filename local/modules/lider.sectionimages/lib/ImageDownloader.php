<?php

namespace Lider\SectionImages;

use RuntimeException;

class ImageDownloader
{
    private const MAX_BYTES = 8388608;

    public function download(string $url): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для загрузки изображений требуется PHP-расширение cURL.');
        }
        $this->assertBraveProxyUrl($url);

        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HTTPHEADER => ['Accept: image/webp,image/png,image/jpeg'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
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
        $error = curl_error($ch);
        curl_close($ch);

        if ($result === false || $error !== '') {
            throw new RuntimeException('Не удалось скачать изображение: ' . $error);
        }
        if ($httpCode !== 200 || $body === '') {
            throw new RuntimeException('Сервер изображения вернул HTTP ' . $httpCode . '.');
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('Изображение превышает 8 МБ.');
        }

        $info = @getimagesizefromstring($body);
        if (!is_array($info)) {
            throw new RuntimeException('Скачанный файл не является изображением.');
        }
        $mime = strtolower((string)($info['mime'] ?? ''));
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extensions[$mime])) {
            throw new RuntimeException('Поддерживаются только JPEG, PNG и WebP.');
        }
        if ((int)$info[0] < 120 || (int)$info[1] < 120) {
            throw new RuntimeException('Изображение слишком маленькое: минимум 120×120 пикселей.');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'lider_section_image_');
        if ($tmpPath === false || file_put_contents($tmpPath, $body) === false) {
            throw new RuntimeException('Не удалось создать временный файл изображения.');
        }

        return [
            'tmp_path' => $tmpPath,
            'mime' => $mime,
            'extension' => $extensions[$mime],
            'width' => (int)$info[0],
            'height' => (int)$info[1],
        ];
    }

    private function assertBraveProxyUrl(string $url): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Некорректный адрес изображения.');
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT);
        $user = parse_url($url, PHP_URL_USER);

        if ($scheme !== 'https' || $host === '' || $user !== null || ($port !== null && $port !== 443)) {
            throw new RuntimeException('Разрешена только безопасная загрузка изображений Brave.');
        }
        if ($host !== 'search.brave.com' && !str_ends_with($host, '.search.brave.com')) {
            throw new RuntimeException('Можно сохранять только изображения с прокси Brave Search.');
        }
    }
}
