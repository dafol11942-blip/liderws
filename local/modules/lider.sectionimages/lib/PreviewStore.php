<?php

namespace Lider\SectionImages;

use RuntimeException;

class PreviewStore
{
    private const TTL = 172800;

    private const MIMES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    private ImageDownloader $downloader;
    private string $directory;

    public function __construct(ImageDownloader $downloader)
    {
        $this->downloader = $downloader;
        $this->directory = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/upload/lider.sectionimages/previews';
    }

    public function get(string $candidateId, string $url, string $originalUrl = ''): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $candidateId)) {
            throw new RuntimeException('Некорректный идентификатор изображения.');
        }
        $cached = $this->findCached($candidateId);
        if ($cached !== null) {
            return $cached;
        }

        $image = $this->downloader->downloadPreferred($url, $originalUrl);
        if (!is_dir($this->directory) && !mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            unlink($image['tmp_path']);
            throw new RuntimeException('Не удалось создать каталог кэша превью.');
        }

        $path = $this->directory . '/' . $candidateId . '.' . $image['extension'];
        if (!@rename($image['tmp_path'], $path)) {
            if (!copy($image['tmp_path'], $path)) {
                unlink($image['tmp_path']);
                throw new RuntimeException('Не удалось сохранить превью в кэш.');
            }
            unlink($image['tmp_path']);
        }
        @chmod($path, 0644);
        $image['tmp_path'] = $path;

        if (mt_rand(1, 100) === 1) {
            $this->cleanup();
        }

        return $image;
    }

    private function findCached(string $candidateId): ?array
    {
        foreach (self::MIMES as $extension => $mime) {
            $path = $this->directory . '/' . $candidateId . '.' . $extension;
            if (!is_file($path)) {
                continue;
            }
            if (filemtime($path) < time() - self::TTL) {
                unlink($path);
                continue;
            }

            return [
                'tmp_path' => $path,
                'mime' => $mime,
                'extension' => $extension,
            ];
        }

        return null;
    }

    private function cleanup(): void
    {
        foreach (array_keys(self::MIMES) as $extension) {
            foreach (glob($this->directory . '/*.' . $extension) ?: [] as $path) {
                if (is_file($path) && filemtime($path) < time() - self::TTL) {
                    unlink($path);
                }
            }
        }
    }
}
