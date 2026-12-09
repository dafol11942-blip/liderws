<?php

namespace Lider\SectionImages;

use RuntimeException;

class CandidateStore
{
    private string $directory;
    private string $path;

    public function __construct(int $userId, string $scope = 'sections')
    {
        if ($userId <= 0) {
            throw new RuntimeException('Не удалось определить администратора для хранения результатов.');
        }
        $directories = [
            'sections' => 'candidates',
            'products' => 'product-candidates',
            'products-with-images' => 'product-candidates-with-images',
            'product-selection' => 'product-selection',
            'product-selection-with-images' => 'product-selection-with-images',
            'product-categories' => 'product-categories',
            'property-schemas' => 'property-schemas',
            'property-values' => 'property-values',
        ];
        if (!isset($directories[$scope])) {
            throw new RuntimeException('Неизвестный тип результатов поиска.');
        }
        $this->directory = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/upload/lider.sectionimages/' . $directories[$scope];
        $this->path = $this->directory . '/' . $userId . '.json';
    }

    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть файл результатов поиска.');
        }
        try {
            flock($handle, LOCK_SH);
            $json = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        $data = $json !== false && $json !== '' ? json_decode($json, true) : [];

        return is_array($data) ? $data : [];
    }

    public function get(int $sectionId): ?array
    {
        $result = $this->all()[$sectionId] ?? null;

        return is_array($result) ? $result : null;
    }

    public function put(int $sectionId, array $result): void
    {
        $this->update(static function (array $data) use ($sectionId, $result): array {
            $data[$sectionId] = $result;
            return $data;
        });
    }

    public function remove(int $sectionId): void
    {
        $this->update(static function (array $data) use ($sectionId): array {
            unset($data[$sectionId]);
            return $data;
        });
    }

    public function getByKey(string $key): ?array
    {
        $this->assertKey($key);
        $result = $this->all()[$key] ?? null;

        return is_array($result) ? $result : null;
    }

    public function putByKey(string $key, array $result): void
    {
        $this->assertKey($key);
        $this->update(static function (array $data) use ($key, $result): array {
            $data[$key] = $result;
            return $data;
        });
    }

    public function removeByKey(string $key): void
    {
        $this->assertKey($key);
        $this->update(static function (array $data) use ($key): array {
            unset($data[$key]);
            return $data;
        });
    }

    public function replace(array $results): void
    {
        $this->update(static fn(array $data): array => $results);
    }

    public function clear(): void
    {
        $this->replace([]);
    }

    private function assertKey(string $key): void
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $key)) {
            throw new RuntimeException('Некорректный ключ результата обработки.');
        }
    }

    private function update(callable $callback): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Не удалось создать каталог результатов поиска.');
        }
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть файл результатов поиска для записи.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Файл результатов поиска занят другим процессом.');
            }
            $json = stream_get_contents($handle);
            $data = $json !== false && $json !== '' ? json_decode($json, true) : [];
            if (!is_array($data)) {
                $data = [];
            }
            $data = $callback($data);
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded === false || !rewind($handle) || !ftruncate($handle, 0)) {
                throw new RuntimeException('Не удалось подготовить файл результатов поиска.');
            }
            if (fwrite($handle, $encoded) === false || !fflush($handle)) {
                throw new RuntimeException('Не удалось записать результаты поиска.');
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        @chmod($this->path, 0644);
    }
}
