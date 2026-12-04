<?php

namespace Lider\SectionImages;

class ProductCandidateSelector
{
    private function removePlaceholder(string $value): string
    {
        $value = (string)preg_replace('/[\s\-–—_.\/]*[xх]{3,}[\s\-–—_.\/]*/iu', ' ', trim($value));

        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }

    public function buildQuery(array $product): string
    {
        $name = $this->removePlaceholder((string)($product['NAME'] ?? ''));
        $brand = trim((string)($product['BRAND'] ?? ''));
        $article = $this->removePlaceholder((string)($product['ARTICLE'] ?? ''));
        $parts = [$name];
        if ($brand !== '' && mb_stripos($name, $brand) === false) {
            $parts[] = $brand;
        }
        if ($article !== '' && mb_stripos($name, $article) === false) {
            $parts[] = $article;
        }
        $query = trim(implode(' ', array_filter($parts, static fn(string $value): bool => $value !== '')));

        return mb_substr($query . ' фото товара', 0, 300);
    }

    public function buildNameQuery(array $product): string
    {
        $product['ARTICLE'] = '';

        return $this->buildQuery($product);
    }

    public function hasSearchableArticle(array $product): bool
    {
        return $this->normalize($this->removePlaceholder((string)($product['ARTICLE'] ?? ''))) !== '';
    }

    public function select(array $response, array $product, int $limit = 5, bool $filterByArticle = true): array
    {
        $article = $this->normalize($this->removePlaceholder((string)($product['ARTICLE'] ?? '')));
        $brand = $this->normalize((string)($product['BRAND'] ?? ''));
        $selected = [];
        foreach (($response['results'] ?? []) as $position => $result) {
            $imageUrl = trim((string)($result['thumbnail']['src'] ?? ''));
            if (!$this->isValidWebUrl($imageUrl, true)) {
                continue;
            }

            $title = trim((string)($result['title'] ?? ''));
            $pageUrl = trim((string)($result['url'] ?? ''));
            $source = trim((string)($result['source'] ?? ''));
            $originalUrl = trim((string)($result['properties']['url'] ?? ''));
            $metadata = $this->normalize(implode(' ', [$title, $pageUrl, $source, $originalUrl]));
            if ($filterByArticle && $article !== '' && !str_contains($metadata, $article)) {
                continue;
            }
            if (preg_match('/(?:коллаж|икон|vector|векторн|черт[её]ж|схема\s+(?:двигателя|устройства))/iu', $title)) {
                continue;
            }

            $width = (int)($result['thumbnail']['width'] ?? $result['properties']['width'] ?? 0);
            $height = (int)($result['thumbnail']['height'] ?? $result['properties']['height'] ?? 0);
            if (($width > 0 && $width < 120) || ($height > 0 && $height < 120)) {
                continue;
            }

            $selected[] = [
                'id' => hash('sha256', $imageUrl),
                'title' => $title !== '' ? $title : (string)$product['NAME'],
                'image_url' => $imageUrl,
                'original_url' => $this->isValidWebUrl($originalUrl, true) ? $originalUrl : '',
                'page_url' => $this->isValidWebUrl($pageUrl) ? $pageUrl : '',
                'source' => $source,
                'width' => $width,
                'height' => $height,
                'confidence' => (string)($result['confidence'] ?? ''),
                'score' => $this->score($result, $metadata, $brand, $width, $height),
                'position' => (int)$position,
            ];
        }

        usort($selected, static function (array $a, array $b): int {
            return [$b['score'], $a['position']] <=> [$a['score'], $b['position']];
        });

        return array_slice($selected, 0, $limit);
    }

    private function score(array $result, string $metadata, string $brand, int $width, int $height): int
    {
        $score = match ((string)($result['confidence'] ?? '')) {
            'high' => 30,
            'medium' => 15,
            default => 0,
        };
        if ($brand !== '' && str_contains($metadata, $brand)) {
            $score += 20;
        }
        if ($width >= 300 && $height >= 300) {
            $score += 10;
        }
        if ($width > 0 && $height > 0) {
            $ratio = $width / $height;
            if ($ratio >= 0.75 && $ratio <= 1.33) {
                $score += 10;
            } elseif ($ratio >= 0.4 && $ratio <= 2.5) {
                $score += 5;
            }
        }
        if (preg_match('/(?:бел(?:ый|ом)\s+фон|white\s+background|изолирован|isolated)/iu', (string)($result['title'] ?? ''))) {
            $score += 8;
        }

        return $score;
    }

    private function normalize(string $value): string
    {
        return mb_strtolower((string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value));
    }

    private function isValidWebUrl(string $url, bool $httpsOnly = false): bool
    {
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        return $httpsOnly ? $scheme === 'https' : in_array($scheme, ['http', 'https'], true);
    }
}
