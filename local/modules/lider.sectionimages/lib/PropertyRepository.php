<?php

namespace Lider\SectionImages;

use CIBlockElement;
use CIBlockProperty;
use CIBlockPropertyEnum;

class PropertyRepository
{
    private ?array $properties = null;

    public function getAll(): array
    {
        if ($this->properties !== null) {
            return $this->properties;
        }

        $iblockIds = [];
        foreach ($this->getBranches() as $branch) {
            $iblockIds[] = (int)$branch['id'];
        }
        $this->properties = [];
        foreach ($iblockIds as $iblockId) {
            $res = CIBlockProperty::GetList(
                ['SORT' => 'ASC', 'ID' => 'ASC'],
                ['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y']
            );
            while ($row = $res->Fetch()) {
                $this->properties[] = [
                    'ID' => (int)$row['ID'],
                    'IBLOCK_ID' => (int)$row['IBLOCK_ID'],
                    'NAME' => (string)$row['NAME'],
                    'CODE' => (string)$row['CODE'],
                    'PROPERTY_TYPE' => (string)$row['PROPERTY_TYPE'],
                    'USER_TYPE' => (string)$row['USER_TYPE'],
                    'MULTIPLE' => (string)$row['MULTIPLE'],
                    'FILTRABLE' => (string)$row['FILTRABLE'],
                    'SMART_FILTER' => (string)$row['SMART_FILTER'],
                ];
            }
        }

        return $this->properties;
    }

    public function getForIblocks(array $iblockIds): array
    {
        $iblockIds = array_map('intval', $iblockIds);

        return array_values(array_filter(
            $this->getAll(),
            static fn(array $property): bool => in_array($property['IBLOCK_ID'], $iblockIds, true)
        ));
    }

    public function findForIblock(int $iblockId, string $code, string $name): ?array
    {
        $matches = $this->findMatches($code, $name, [$iblockId]);
        if (!$matches) {
            return null;
        }
        foreach ($matches as $match) {
            if (strtoupper($match['CODE']) === strtoupper($code)) {
                return $match;
            }
        }

        return $matches[0];
    }

    public function getEnumValues(int $propertyId): array
    {
        $values = [];
        $res = CIBlockPropertyEnum::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['PROPERTY_ID' => $propertyId]);
        while ($row = $res->Fetch()) {
            $values[] = [
                'ID' => (int)$row['ID'],
                'VALUE' => (string)$row['VALUE'],
                'XML_ID' => (string)$row['XML_ID'],
            ];
        }

        return $values;
    }

    public function getElementValues(int $iblockId, int $productId, string $code): array
    {
        $values = [];
        $res = CIBlockElement::GetProperty($iblockId, $productId, ['SORT' => 'ASC'], ['CODE' => $code]);
        while ($row = $res->Fetch()) {
            $value = trim((string)($row['VALUE_ENUM'] ?? $row['VALUE'] ?? ''));
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return array_values(array_unique($values));
    }

    public function findMatches(string $code, string $name, array $iblockIds): array
    {
        $code = strtoupper(trim($code));
        $normalizedName = $this->normalizeName($name);
        $matches = [];
        foreach ($this->getForIblocks($iblockIds) as $property) {
            $codeMatch = $code !== '' && strtoupper($property['CODE']) === $code;
            $nameMatch = $normalizedName !== '' && $this->normalizeName($property['NAME']) === $normalizedName;
            if (!$codeMatch && !$nameMatch) {
                continue;
            }
            $matches[] = $property + ['MATCH_BY' => $codeMatch ? 'code' : 'name'];
        }

        return $matches;
    }

    private function normalizeName(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = (string)preg_replace('/\s+/u', ' ', $name);

        return str_replace(['ё', ',', '.'], ['е', '', ''], $name);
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
