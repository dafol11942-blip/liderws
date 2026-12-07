<?php
namespace Lider\Search;

class LocalCatalogSearch
{
    private const PAGE_SIZE = 24;

    public static function isArticleQuery(string $query): bool
    {
        $query = trim($query);
        if ($query === '' || preg_match('/[А-Яа-яЁё]/u', $query)) {
            return false;
        }

        $normalized = BrandNormalizer::normalizeArticle($query);
        return $normalized !== ''
            && (bool)preg_match('/^[a-z0-9]+$/', $normalized)
            && (bool)preg_match('/\d/', $normalized);
    }

    public function search(string $query, int $page = 1, int $limit = self::PAGE_SIZE): array
    {
        $query = trim($query);
        $limit = max(1, min(100, $limit));
        if ($query === '') {
            return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $iblockIds = array_column(CATALOG_BRANCHES, 'id');
        $normalizedQuery = BrandNormalizer::normalizeArticle($query);
        $orFilter = [
            'LOGIC' => 'OR',
            ['%NAME' => $query],
            ['PROPERTY_CML2_ARTICLE' => $query],
            ['%PROPERTY_CML2_ARTICLE' => $query],
            ['%DETAIL_TEXT' => $query],
            ['PROPERTY_CML2_MANUFACTURER' => $query],
            ['%PROPERTY_CML2_MANUFACTURER' => $query],
        ];
        if ($normalizedQuery !== '' && $normalizedQuery !== mb_strtolower($query)) {
            $orFilter[] = ['%NAME' => $normalizedQuery];
            $orFilter[] = ['PROPERTY_CML2_ARTICLE' => $normalizedQuery];
            $orFilter[] = ['%PROPERTY_CML2_ARTICLE' => $normalizedQuery];
            $orFilter[] = ['%DETAIL_TEXT' => $normalizedQuery];
        }

        $words = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) > 1) {
            $nameWords = ['LOGIC' => 'AND'];
            foreach ($words as $word) {
                if (mb_strlen($word) >= 2) {
                    $nameWords[] = ['%NAME' => $word];
                }
            }
            if (count($nameWords) > 2) {
                $orFilter[] = $nameWords;
            }
        }

        $rows = [];
        $result = \CIBlockElement::GetList(
            [],
            [
                'IBLOCK_ID' => $iblockIds,
                'ACTIVE' => 'Y',
                '>=CATALOG_QUANTITY' => 1,
                $orFilter,
            ],
            false,
            false,
            ['ID', 'NAME', 'PROPERTY_CML2_ARTICLE']
        );
        while ($row = $result->Fetch()) {
            $id = (int)$row['ID'];
            $row['_rank'] = $this->relevanceRank($row, $query, $normalizedQuery);
            $rows[$id] = $row;
        }

        $rows = array_values($rows);
        usort($rows, static function (array $a, array $b): int {
            if ($a['_rank'] !== $b['_rank']) {
                return $a['_rank'] <=> $b['_rank'];
            }
            return strcmp(
                mb_strtolower((string)$a['NAME']),
                mb_strtolower((string)$b['NAME'])
            );
        });

        $total = count($rows);
        $pages = max(1, (int)ceil($total / $limit));
        $page = max(1, min($page, $pages));
        $pageRows = array_slice($rows, ($page - 1) * $limit, $limit);

        return [
            'items' => $this->loadItems($pageRows),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    private function relevanceRank(array $row, string $query, string $normalizedQuery): int
    {
        $article = BrandNormalizer::normalizeArticle((string)($row['PROPERTY_CML2_ARTICLE_VALUE'] ?? ''));
        if ($normalizedQuery !== '' && $article === $normalizedQuery) {
            return 0;
        }

        $name = mb_strtolower(trim((string)$row['NAME']));
        $lowerQuery = mb_strtolower($query);
        if ($name === $lowerQuery) {
            return 1;
        }
        if (mb_strpos($name, $lowerQuery) === 0) {
            return 2;
        }
        if (mb_strpos($name, $lowerQuery) !== false) {
            return 3;
        }
        return 4;
    }

    private function loadItems(array $rows): array
    {
        if (!$rows) {
            return [];
        }

        $ids = array_map(static fn(array $row): int => (int)$row['ID'], $rows);
        $fieldsById = [];
        $result = \CIBlockElement::GetList(
            [],
            ['ID' => $ids, 'IBLOCK_ID' => array_column(CATALOG_BRANCHES, 'id'), 'ACTIVE' => 'Y'],
            false,
            false,
            [
                'ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'NAME', 'CODE', 'DETAIL_PAGE_URL',
                'PREVIEW_PICTURE', 'DETAIL_PICTURE',
                'PROPERTY_CML2_ARTICLE', 'PROPERTY_CML2_MANUFACTURER',
            ]
        );
        while ($fields = $result->Fetch()) {
            $fieldsById[(int)$fields['ID']] = $fields;
        }

        $prices = [];
        $priceResult = \CPrice::GetList(
            ['CATALOG_GROUP_ID' => 'ASC'],
            ['PRODUCT_ID' => $ids],
            false,
            false,
            ['PRODUCT_ID', 'PRICE']
        );
        while ($price = $priceResult->Fetch()) {
            $productId = (int)$price['PRODUCT_ID'];
            if (!isset($prices[$productId])) {
                $prices[$productId] = (float)$price['PRICE'];
            }
        }

        $quantities = [];
        $productResult = \CCatalogProduct::GetList([], ['ID' => $ids], false, false, ['ID', 'QUANTITY']);
        while ($product = $productResult->Fetch()) {
            $quantities[(int)$product['ID']] = (int)$product['QUANTITY'];
        }

        $winterIds = $this->loadWinterIds($fieldsById);
        $branchByIblock = [];
        foreach (CATALOG_BRANCHES as $branch => $config) {
            $branchByIblock[(int)$config['id']] = $branch;
        }

        $items = [];
        foreach ($rows as $row) {
            $id = (int)$row['ID'];
            $fields = $fieldsById[$id] ?? null;
            if (!$fields) {
                continue;
            }

            [$article, $brand] = $this->loadProductProperties($fields);
            $detailImage = !empty($fields['DETAIL_PICTURE'])
                ? (string)\CFile::GetPath((int)$fields['DETAIL_PICTURE'])
                : '';
            $previewImage = $detailImage === '' && !empty($fields['PREVIEW_PICTURE'])
                ? (string)\CFile::GetPath((int)$fields['PREVIEW_PICTURE'])
                : '';
            $ownImage = $detailImage !== '' ? $detailImage : $previewImage;
            $image = $ownImage
                ?: \catalogSectionPicture((int)$fields['IBLOCK_SECTION_ID'])
                ?: '/local/templates/lider_modern/assets/images/no-photo.svg';

            $branch = $branchByIblock[(int)$fields['IBLOCK_ID']] ?? '';
            $url = $branch !== '' && !empty($fields['CODE'])
                ? \catalogElementUrl($branch, $fields)
                : (string)$fields['DETAIL_PAGE_URL'];
            $price = $prices[$id] ?? 0.0;

            $items[] = [
                'ID' => $id,
                'IBLOCK_ID' => (int)$fields['IBLOCK_ID'],
                'IBLOCK_SECTION_ID' => (int)$fields['IBLOCK_SECTION_ID'],
                'NAME' => (string)$fields['NAME'],
                '~NAME' => (string)$fields['NAME'],
                'DETAIL_PAGE_URL' => $url,
                'PREVIEW_PICTURE' => $previewImage !== '' ? ['SRC' => $previewImage] : null,
                'DETAIL_PICTURE' => $detailImage !== '' ? ['SRC' => $detailImage] : null,
                'SECTION_PICTURE_SRC' => $ownImage === '' ? $image : '',
                'ITEM_PRICES' => [[
                    'PRICE' => $price,
                    'BASE_PRICE' => $price,
                ]],
                'PROPERTIES' => [
                    'CML2_ARTICLE' => ['VALUE' => $article],
                    'CML2_MANUFACTURER' => ['VALUE' => $brand],
                ],
                'QUANTITY' => $quantities[$id] ?? 0,
                'IS_WINTER' => isset($winterIds[$id]),
            ];
        }

        return $items;
    }

    private function loadProductProperties(array $fields): array
    {
        $article = trim((string)($fields['PROPERTY_CML2_ARTICLE_VALUE'] ?? ''));
        $brand = trim((string)($fields['PROPERTY_CML2_MANUFACTURER_VALUE'] ?? ''));
        if ($article !== '' && $brand !== '') {
            return [$article, $brand];
        }

        $result = \CIBlockElement::GetProperty(
            (int)$fields['IBLOCK_ID'],
            (int)$fields['ID'],
            ['sort' => 'asc'],
            ['EMPTY' => 'N']
        );
        while ($property = $result->Fetch()) {
            $name = mb_strtolower(trim((string)$property['NAME']));
            $value = trim((string)($property['VALUE_ENUM'] ?? $property['VALUE'] ?? ''));
            if ($value === '') {
                continue;
            }
            if ($article === '' && ($property['CODE'] === 'CML2_ARTICLE' || $name === 'артикул')) {
                $article = $value;
            }
            if ($brand === '' && ($property['CODE'] === 'CML2_MANUFACTURER' || $name === 'бренд')) {
                $brand = $value;
            }
        }

        return [$article, $brand];
    }

    private function loadWinterIds(array $fieldsById): array
    {
        $idsByIblock = [];
        foreach ($fieldsById as $fields) {
            $idsByIblock[(int)$fields['IBLOCK_ID']][] = (int)$fields['ID'];
        }

        $winterIds = [];
        foreach ($idsByIblock as $iblockId => $ids) {
            $property = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => 'WIPER_WINTER'])->Fetch();
            if (!$property) {
                continue;
            }
            $result = \CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => $iblockId, 'ID' => $ids, '!PROPERTY_WIPER_WINTER' => false],
                false,
                false,
                ['ID']
            );
            while ($row = $result->Fetch()) {
                $winterIds[(int)$row['ID']] = true;
            }
        }
        return $winterIds;
    }
}
