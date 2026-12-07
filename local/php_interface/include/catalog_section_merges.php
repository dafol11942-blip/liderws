<?php

function catalogSectionMerges(int $iblockId, array $rootIds): array
{
    static $cache = [];

    $rootIds = array_values(array_unique(array_filter(array_map('intval', $rootIds))));
    sort($rootIds);
    $cacheKey = $iblockId . ':' . implode(',', $rootIds);
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $result = ['GROUPS' => [], 'PRIMARY_BY_SOURCE' => []];
    if ($iblockId !== (int)CATALOG_BRANCHES['maslo']['id'] || !$rootIds) {
        return $cache[$cacheKey] = $result;
    }

    // Только виртуальное отображение: разделы, XML_ID и привязки товаров 1С не меняются.
    $pairs = [
        'жидкость гур' => ['жидкость гур иномарки'],
        'масло моторное' => ['масло моторное иномарки'],
        'масло трансмиссионное' => ['масло трансмиссионное иномарки'],
        'охлаждающая жидкость' => ['антифриз иномарки'],
        'тормозная жидкость' => ['тормозная жидкость иномарки'],
    ];

    $sectionsByName = [];
    $res = CIBlockSection::GetList(
        ['SORT' => 'ASC', 'NAME' => 'ASC'],
        ['IBLOCK_ID' => $iblockId, 'SECTION_ID' => $rootIds, 'ACTIVE' => 'Y'],
        false,
        ['ID', 'NAME', 'CODE', 'IBLOCK_SECTION_ID']
    );
    while ($row = $res->GetNext()) {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$row['NAME'])));
        $sectionsByName[$name][] = $row;
    }

    foreach ($pairs as $primaryName => $sourceNames) {
        if (count($sectionsByName[$primaryName] ?? []) !== 1) {
            continue;
        }
        $primary = $sectionsByName[$primaryName][0];
        $sources = [];
        foreach ($sourceNames as $sourceName) {
            if (count($sectionsByName[$sourceName] ?? []) !== 1) {
                continue;
            }
            $source = $sectionsByName[$sourceName][0];
            $sources[] = $source;
            $result['PRIMARY_BY_SOURCE'][(int)$source['ID']] = $primary;
        }
        if (!$sources) {
            continue;
        }
        $sourceIds = array_map(static fn(array $row): int => (int)$row['ID'], $sources);
        $result['GROUPS'][(int)$primary['ID']] = [
            'PRIMARY' => $primary,
            'SOURCES' => $sources,
            'SOURCE_IDS' => $sourceIds,
            'SECTION_IDS' => array_merge([(int)$primary['ID']], $sourceIds),
        ];
    }

    return $cache[$cacheKey] = $result;
}

function catalogMergedSectionIds(array $merges, int $sectionId): array
{
    return $merges['GROUPS'][$sectionId]['SECTION_IDS'] ?? [$sectionId];
}
