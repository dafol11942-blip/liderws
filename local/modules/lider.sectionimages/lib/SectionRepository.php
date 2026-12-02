<?php

namespace Lider\SectionImages;

use CIBlockSection;

class SectionRepository
{
    public function getEmptySections(): array
    {
        $result = [];
        foreach ($this->getBranches() as $slug => $branch) {
            $iblockId = (int)$branch['id'];
            $skippedIds = $this->getSkippedRootIds($iblockId);
            $rows = [];
            $res = CIBlockSection::GetList(
                ['LEFT_MARGIN' => 'ASC'],
                ['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y'],
                false,
                ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'IBLOCK_SECTION_ID', 'PICTURE']
            );
            while ($row = $res->Fetch()) {
                $rows[(int)$row['ID']] = $row;
            }

            foreach ($rows as $id => $row) {
                if ((int)$row['PICTURE'] > 0 || in_array($id, $skippedIds, true)) {
                    continue;
                }
                $result[$id] = [
                    'ID' => $id,
                    'IBLOCK_ID' => $iblockId,
                    'NAME' => (string)$row['NAME'],
                    'CODE' => (string)$row['CODE'],
                    'BRANCH' => (string)$branch['name'],
                    'BRANCH_SLUG' => (string)$slug,
                    'PATH' => $this->buildPath($rows, $row),
                    'URL' => '/catalog/' . $slug . '/' . $row['CODE'] . '/',
                ];
            }
        }

        return $result;
    }

    public function getEmptySection(int $sectionId): ?array
    {
        foreach ($this->getBranches() as $slug => $branch) {
            $iblockId = (int)$branch['id'];
            $res = CIBlockSection::GetList(
                [],
                ['ID' => $sectionId, 'IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y'],
                false,
                ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'PICTURE']
            );
            $row = $res->Fetch();
            if (!$row) {
                continue;
            }
            if ((int)$row['PICTURE'] > 0 || in_array($sectionId, $this->getSkippedRootIds($iblockId), true)) {
                return null;
            }

            return [
                'ID' => $sectionId,
                'IBLOCK_ID' => $iblockId,
                'NAME' => (string)$row['NAME'],
                'CODE' => (string)$row['CODE'],
                'BRANCH' => (string)$branch['name'],
                'BRANCH_SLUG' => (string)$slug,
                'PATH' => (string)$row['NAME'],
                'URL' => '/catalog/' . $slug . '/' . $row['CODE'] . '/',
            ];
        }

        return null;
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

    private function getSkippedRootIds(int $iblockId): array
    {
        if (!function_exists('resolveEffectiveRoot')) {
            return [];
        }
        $root = resolveEffectiveRoot($iblockId);

        return array_map('intval', (array)($root['skippedIds'] ?? []));
    }

    private function buildPath(array $rows, array $row): string
    {
        $path = [(string)$row['NAME']];
        $parentId = (int)$row['IBLOCK_SECTION_ID'];
        $depth = 0;
        while ($parentId > 0 && isset($rows[$parentId]) && $depth < 20) {
            array_unshift($path, (string)$rows[$parentId]['NAME']);
            $parentId = (int)$rows[$parentId]['IBLOCK_SECTION_ID'];
            $depth++;
        }

        return implode(' / ', $path);
    }
}
