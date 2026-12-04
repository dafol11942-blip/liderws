<?php

namespace Lider\SectionImages;

use CIBlockElement;

class ProductRepository
{
    public function getEmptyProducts(array $criteria = [], int $limit = 100): array
    {
        $branch = trim((string)($criteria['branch'] ?? ''));
        $branches = $this->getBranches();
        if ($branch !== '' && !isset($branches[$branch])) {
            return [];
        }

        $filter = [
            'IBLOCK_ID' => $branch !== ''
                ? (int)$branches[$branch]['id']
                : array_map(static fn(array $item): int => (int)$item['id'], $branches),
            'ACTIVE' => 'Y',
            'PREVIEW_PICTURE' => false,
            'DETAIL_PICTURE' => false,
        ];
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

        $result = [];
        $res = CIBlockElement::GetList(
            ['ID' => 'ASC'],
            $filter,
            false,
            ['nTopCount' => max(1, min(100, $limit))],
            [
                'ID', 'IBLOCK_ID', 'NAME', 'CODE', 'IBLOCK_SECTION_ID', 'DETAIL_PAGE_URL',
                'PREVIEW_PICTURE', 'DETAIL_PICTURE', 'PROPERTY_CML2_ARTICLE', 'PROPERTY_CML2_MANUFACTURER',
            ]
        );
        while ($row = $res->Fetch()) {
            $id = (int)$row['ID'];
            if ((int)$row['PREVIEW_PICTURE'] > 0 || (int)$row['DETAIL_PICTURE'] > 0) {
                continue;
            }
            $result[$id] = $this->formatProduct($row);
        }

        return $result;
    }

    public function getEmptyProduct(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }

        return $this->getEmptyProducts(['id' => $productId], 1)[$productId] ?? null;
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

        return [
            'ID' => $id,
            'IBLOCK_ID' => $iblockId,
            'NAME' => (string)$row['NAME'],
            'CODE' => (string)$row['CODE'],
            'BRAND' => $brand,
            'ARTICLE' => $article,
            'BRANCH' => $branchName,
            'BRANCH_SLUG' => $branchSlug,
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
