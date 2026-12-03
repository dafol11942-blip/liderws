<?php

namespace Lider\SectionImages;

use RuntimeException;

class ImageDownloader
{
    private const MAX_BYTES = 8388608;

    public function download(string $url): array
    {
        return $this->downloadFrom($url, false);
    }

    public function downloadOriginal(string $url): array
    {
        return $this->downloadFrom($url, true);
    }

    public function downloadPreferred(string $url, string $originalUrl = ''): array
    {
        try {
            return $this->download($url);
        } catch (RuntimeException $thumbnailError) {
            if ($originalUrl === '' || $originalUrl === $url) {
                throw $thumbnailError;
            }
            try {
                return $this->downloadOriginal($originalUrl);
            } catch (RuntimeException $originalError) {
                throw new RuntimeException(
                    'Миниатюра: ' . $thumbnailError->getMessage() . ' Оригинал: ' . $originalError->getMessage()
                );
            }
        }
    }

    private function downloadFrom(string $url, bool $allowOriginal): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для загрузки изображений требуется PHP-расширение cURL.');
        }
        $resolve = $allowOriginal ? $this->assertPublicUrl($url) : $this->assertBraveProxyUrl($url);

        $body = '';
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HTTPHEADER => ['Accept: image/webp,image/png,image/jpeg'],
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; LiderSectionImages/1.5; +https://liderws.ru/)',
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
        ];
        if ($resolve !== []) {
            $options[CURLOPT_RESOLVE] = $resolve;
        }
        curl_setopt_array($ch, $options);
        $result = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($result === false || $error !== '') {
            throw new RuntimeException('Ошибка скачивания: ' . $error);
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
        if ($tmpPath === false) {
            throw new RuntimeException('Не удалось создать временный файл изображения.');
        }
        if (file_put_contents($tmpPath, $body) === false) {
            unlink($tmpPath);
            throw new RuntimeException('Не удалось записать временный файл изображения.');
        }

        return [
            'tmp_path' => $tmpPath,
            'mime' => $mime,
            'extension' => $extensions[$mime],
            'width' => (int)$info[0],
            'height' => (int)$info[1],
        ];
    }

    private function parseHttpsUrl(string $url): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Некорректный адрес изображения.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $port = $parts['port'] ?? null;
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || ($port !== null && $port !== 443)) {
            throw new RuntimeException('Разрешена только HTTPS-загрузка изображений.');
        }

        return $parts;
    }

    private function assertBraveProxyUrl(string $url): array
    {
        $parts = $this->parseHttpsUrl($url);
        $host = strtolower($parts['host']);
        if ($host !== 'search.brave.com' && !str_ends_with($host, '.search.brave.com')) {
            throw new RuntimeException('Можно скачивать миниатюры только с прокси Brave Search.');
        }

        return [];
    }

    private function assertPublicUrl(string $url): array
    {
        $parts = $this->parseHttpsUrl($url);
        $host = strtolower($parts['host']);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);
        if (!is_array($addresses) || !$addresses) {
            throw new RuntimeException('Не удалось определить адрес сервера изображения.');
        }

        foreach ($addresses as $address) {
            $isPublicIpv4 = filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($isPublicIpv4 !== false) {
                return [$host . ':443:' . $address];
            }
        }

        throw new RuntimeException('Загрузка изображений из приватной сети запрещена.');
    }
}
