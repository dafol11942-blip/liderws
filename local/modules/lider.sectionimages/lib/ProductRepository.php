<?php

namespace Lider\SectionImages;

use CIBlockElement;

class ProductRepository
{
    public function getEmptyProducts(array $criteria = [], int $limit = 100): array
    {
        $criteria['image_mode'] = 'empty';

        return $this->getProducts($criteria, $limit);
    }

    public function getEmptyProduct(int $productId): ?array
    {
        return $this->getProduct($productId);
    }

    public function getProducts(array $criteria = [], int $limit = 100): array
    {
        $filter = $this->buildFilter($criteria);
        if ($filter === null) {
            return [];
        }
        $imageMode = $this->normalizeImageMode($criteria['image_mode'] ?? 'empty');
        $limit = max(1, min(100, $limit));
        $page = max(1, (int)($criteria['page'] ?? 1));

        $result = [];
        $res = CIBlockElement::GetList(
            ['ID' => 'ASC'],
            $filter,
            false,
            ['nPageSize' => $limit, 'iNumPage' => $page],
            [
                'ID', 'IBLOCK_ID', 'NAME', 'CODE', 'IBLOCK_SECTION_ID', 'DETAIL_PAGE_URL',
                'PREVIEW_PICTURE', 'DETAIL_PICTURE', 'PROPERTY_CML2_ARTICLE', 'PROPERTY_CML2_MANUFACTURER',
            ]
        );
        while ($row = $res->Fetch()) {
            $id = (int)$row['ID'];
            $hasImage = (int)$row['PREVIEW_PICTURE'] > 0 || (int)$row['DETAIL_PICTURE'] > 0;
            if ($imageMode !== 'all'
                && (($imageMode === 'empty' && $hasImage) || ($imageMode === 'with_images' && !$hasImage))) {
                continue;
            }
            $result[$id] = $this->formatProduct($row);
        }

        return $result;
    }

    public function countProducts(array $criteria = []): int
    {
        $filter = $this->buildFilter($criteria);
        if ($filter === null) {
            return 0;
        }

        return (int)CIBlockElement::GetList([], $filter, []);
    }

    private function buildFilter(array $criteria): ?array
    {
        $branch = trim((string)($criteria['branch'] ?? ''));
        $branches = $this->getBranches();
        if ($branch !== '' && !isset($branches[$branch])) {
            return null;
        }
        $imageMode = $this->normalizeImageMode($criteria['image_mode'] ?? 'empty');
        $filter = [
            'IBLOCK_ID' => $branch !== ''
                ? (int)$branches[$branch]['id']
                : array_map(static fn(array $item): int => (int)$item['id'], $branches),
            'ACTIVE' => 'Y',
        ];
        if ($imageMode === 'with_images') {
            $filter[] = [
                'LOGIC' => 'OR',
                ['!PREVIEW_PICTURE' => false],
                ['!DETAIL_PICTURE' => false],
            ];
        } elseif ($imageMode === 'empty') {
            $filter['PREVIEW_PICTURE'] = false;
            $filter['DETAIL_PICTURE'] = false;
        }
        if (array_key_exists('include_ids', $criteria)) {
            $includeIds = array_values(array_unique(array_filter(array_map('intval', (array)$criteria['include_ids']))));
            if (!$includeIds) {
                return null;
            }
            $filter['ID'] = $includeIds;
        }
        $excludeIds = array_values(array_unique(array_filter(array_map('intval', (array)($criteria['exclude_ids'] ?? [])))));
        if ($excludeIds) {
            $filter['!ID'] = $excludeIds;
        }

        $productId = (int)($criteria['id'] ?? 0);
        if ($productId > 0) {
            $filter['ID'] = $productId;
        }

        $search = trim((string)($criteria['search'] ?? ''));
        if ($search !== '') {
            $searchFilter = [
                'LOGIC' => 'OR',
                ['%NAME' => $search],
                ['%PROPERTY_CML2_ARTICLE' => $search],
                ['%PROPERTY_CML2_MANUFACTURER' => $search],
            ];
            if (ctype_digit($search)) {
                $searchFilter[] = ['ID' => (int)$search];
            }
            $filter[] = $searchFilter;
        }

        return $filter;
    }

    public function getProduct(int $productId, string $imageMode = 'empty'): ?array
    {
        if ($productId <= 0) {
            return null;
        }

        return $this->getProducts(['id' => $productId, 'image_mode' => $imageMode], 1)[$productId] ?? null;
    }

    private function formatProduct(array $row): array
    {
        $id = (int)$row['ID'];
        $iblockId = (int)$row['IBLOCK_ID'];
        $article = trim((string)($row['PROPERTY_CML2_ARTICLE_VALUE'] ?? ''));
        $brand = trim((string)($row['PROPERTY_CML2_MANUFACTURER_VALUE'] ?? ''));
        if ($article === '' || $brand === '') {
            $properties = $this->readProperties($iblockId, $id);
            $article = $article !== '' ? $article : $properties['article'];
            $brand = $brand !== '' ? $brand : $properties['brand'];
        }

        $branchSlug = '';
        $branchName = '';
        foreach ($this->getBranches() as $slug => $branch) {
            if ((int)$branch['id'] === $iblockId) {
                $branchSlug = (string)$slug;
                $branchName = (string)$branch['name'];
                break;
            }
        }

        $imageId = (int)($row['DETAIL_PICTURE'] ?: $row['PREVIEW_PICTURE']);

        return [
            'ID' => $id,
            'IBLOCK_ID' => $iblockId,
            'NAME' => (string)$row['NAME'],
            'CODE' => (string)$row['CODE'],
            'SECTION_ID' => (int)$row['IBLOCK_SECTION_ID'],
            'BRAND' => $brand,
            'ARTICLE' => $article,
            'BRANCH' => $branchName,
            'BRANCH_SLUG' => $branchSlug,
            'IMAGE_URL' => $imageId > 0 ? (string)\CFile::GetPath($imageId) : '',
            'URL' => function_exists('catalogElementUrl')
                ? catalogElementUrl($branchSlug, $row)
                : '/catalog/' . $branchSlug . '/' . $row['CODE'] . '/',
        ];
    }

    private function readProperties(int $iblockId, int $productId): array
    {
        $result = ['article' => '', 'brand' => ''];
        $res = CIBlockElement::GetProperty($iblockId, $productId, ['sort' => 'asc'], ['EMPTY' => 'N']);
        while ($row = $res->Fetch()) {
            $value = trim((string)($row['VALUE_ENUM'] ?? $row['VALUE'] ?? ''));
            if ($value === '') {
                continue;
            }
            $name = mb_strtolower(trim((string)($row['NAME'] ?? '')));
            if ($result['article'] === '' && ($row['CODE'] === 'CML2_ARTICLE' || $name === 'артикул')) {
                $result['article'] = $value;
            }
            if ($result['brand'] === '' && ($row['CODE'] === 'CML2_MANUFACTURER' || $name === 'бренд')) {
                $result['brand'] = $value;
            }
            if ($result['article'] !== '' && $result['brand'] !== '') {
                break;
            }
        }

        return $result;
    }

    public function getSectionPath(int $iblockId, int $sectionId): string
    {
        static $paths = [];
        $key = $iblockId . ':' . $sectionId;
        if (array_key_exists($key, $paths)) {
            return $paths[$key];
        }
        if ($iblockId <= 0 || $sectionId <= 0) {
            return $paths[$key] = '';
        }

        $names = [];
        $res = \CIBlockSection::GetNavChain($iblockId, $sectionId);
        while ($row = $res->Fetch()) {
            $names[] = (string)$row['NAME'];
        }

        return $paths[$key] = implode(' / ', $names);
    }

    private function normalizeImageMode(string $imageMode): string
    {
        return in_array($imageMode, ['empty', 'with_images', 'all'], true) ? $imageMode : 'empty';
    }

    private function getBranches(): array
    {
        if (defined('CATALOG_BRANCHES')) {
            return constant('CATALOG_BRANCHES');
        }

        return [
            'vaz' => ['id' => 55, 'name' => 'ВАЗ'],
            'inomarki' => ['id' => 56, 'name' => 'Иномарки'],
            'maslo' => ['id' => 57, 'name' => 'Масла и технические жидкости'],
        ];
    }
}
