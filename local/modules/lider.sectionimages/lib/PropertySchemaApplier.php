<?php

namespace Lider\SectionImages;

use CEventLog;
use CIBlock;
use CIBlockProperty;
use CIBlockSection;
use CIBlockSectionPropertyLink;
use RuntimeException;

class PropertySchemaApplier
{
    public function apply(array $schema, array $categoryProducts, int $userId): array
    {
        $categoryId = (string)($schema['category_id'] ?? '');
        $categoryName = (string)($schema['category_name'] ?? '');
        if ($categoryId === '' || $categoryName === '' || empty($schema['properties'])) {
            throw new RuntimeException('Шаблон пуст или повреждён.');
        }
        $targets = $this->getTargets($categoryProducts);
        if (!$targets) {
            throw new RuntimeException('Не удалось определить инфоблоки и разделы категории.');
        }

        $report = [
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'created' => [],
            'existing' => [],
            'linked' => [],
            'errors' => [],
            'applied_at' => date('c'),
            'applied_by' => $userId,
        ];
        $propertyObject = new CIBlockProperty();
        foreach ($targets as $iblockId => $sectionIds) {
            $usesSectionProps = CIBlock::GetArrayByID($iblockId, 'SECTION_PROPERTY') === 'Y';
            $changed = false;
            foreach ($schema['properties'] as $index => $property) {
                $code = strtoupper((string)$property['code']);
                $name = trim((string)$property['name']);
                $existing = $this->findExisting($iblockId, $code, $name);
                $propertyId = (int)($existing['ID'] ?? 0);
                if ($propertyId > 0) {
                    $report['existing'][] = 'ИБ ' . $iblockId . ': ' . $existing['CODE'] . ' «' . $existing['NAME'] . '» (#' . $propertyId . ')';
                } else {
                    $fields = $this->buildFields($property, $iblockId, $usesSectionProps, ($index + 1) * 10);
                    $propertyId = (int)$propertyObject->Add($fields);
                    if ($propertyId <= 0) {
                        $report['errors'][] = 'ИБ ' . $iblockId . ', ' . $code . ': ' . $propertyObject->LAST_ERROR;
                        continue;
                    }
                    $report['created'][] = 'ИБ ' . $iblockId . ': ' . $code . ' «' . $fields['NAME'] . '» (#' . $propertyId . ')';
                    $changed = true;
                    CEventLog::Add([
                        'SEVERITY' => 'INFO',
                        'AUDIT_TYPE_ID' => 'LIDER_PRODUCT_PROPERTY_CREATED',
                        'MODULE_ID' => 'lider.sectionimages',
                        'ITEM_ID' => (string)$propertyId,
                        'SITE_ID' => defined('SITE_ID') ? SITE_ID : '',
                        'DESCRIPTION' => 'Создано свойство ' . $code . ' «' . $fields['NAME'] . '» в инфоблоке '
                            . $iblockId . ' для категории «' . $categoryName . '».',
                    ]);
                }

                if (!$usesSectionProps) {
                    continue;
                }
                foreach ($sectionIds as $sectionId) {
                    $linkExists = CIBlockSectionPropertyLink::CheckProperty($sectionId, $propertyId);
                    if ($linkExists) {
                        continue;
                    }
                    $linked = CIBlockSectionPropertyLink::Add($sectionId, $propertyId, [
                        'SMART_FILTER' => !empty($property['filtrable']) ? 'Y' : 'N',
                    ]);
                    if ($linked) {
                        $report['linked'][] = 'ИБ ' . $iblockId . ', раздел #' . $sectionId . ': ' . $code . ' (#' . $propertyId . ')';
                        $changed = true;
                    } else {
                        $report['errors'][] = 'ИБ ' . $iblockId . ', раздел #' . $sectionId . ': не удалось привязать ' . $code . '.';
                    }
                }
            }
            if ($changed) {
                CIBlock::clearIblockTagCache($iblockId);
            }
        }

        return $report;
    }

    private function findExisting(int $iblockId, string $code, string $name): ?array
    {
        $res = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => $code]);
        $property = $res->Fetch();
        if ($property) {
            return $property;
        }
        $res = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'NAME' => $name]);

        return $res->Fetch() ?: null;
    }

    private function buildFields(array $property, int $iblockId, bool $usesSectionProps, int $sort): array
    {
        $name = trim((string)$property['name']);
        $unit = trim((string)($property['unit'] ?? ''));
        if ($unit !== '' && mb_stripos($name, $unit) === false) {
            $name .= ', ' . $unit;
        }
        $type = in_array($property['type'], ['S', 'N', 'L'], true) ? $property['type'] : 'S';
        $fields = [
            'IBLOCK_ID' => $iblockId,
            'NAME' => $name,
            'CODE' => strtoupper((string)$property['code']),
            'PROPERTY_TYPE' => $type,
            'SORT' => $sort,
            'ACTIVE' => 'Y',
            'MULTIPLE' => !empty($property['multiple']) ? 'Y' : 'N',
            'FILTRABLE' => !empty($property['filtrable']) ? 'Y' : 'N',
            'SMART_FILTER' => !empty($property['filtrable']) ? 'Y' : 'N',
        ];
        if ($type === 'L') {
            $fields['LIST_TYPE'] = 'L';
            $fields['VALUES'] = [];
            $enumSort = 10;
            foreach ((array)($property['values'] ?? []) as $value) {
                $value = trim((string)$value);
                if ($value === '') {
                    continue;
                }
                $fields['VALUES'][] = [
                    'VALUE' => $value,
                    'XML_ID' => 'value_' . substr(hash('sha256', mb_strtolower($value)), 0, 16),
                    'SORT' => $enumSort,
                    'DEF' => 'N',
                ];
                $enumSort += 10;
            }
        }
        if ($usesSectionProps) {
            $fields['SECTION_PROPERTY'] = 'N';
        }

        return $fields;
    }

    private function getTargets(array $products): array
    {
        $targets = [];
        foreach ($products as $product) {
            $iblockId = (int)($product['IBLOCK_ID'] ?? 0);
            $sectionId = (int)($product['SECTION_ID'] ?? 0);
            if ($iblockId <= 0 || $sectionId <= 0) {
                continue;
            }
            foreach ($this->getSectionIds($iblockId, $sectionId) as $linkedSectionId) {
                $targets[$iblockId][$linkedSectionId] = $linkedSectionId;
            }
        }
        foreach ($targets as &$sectionIds) {
            $sectionIds = array_values($sectionIds);
            sort($sectionIds);
        }
        unset($sectionIds);

        return $targets;
    }

    private function getSectionIds(int $iblockId, int $sectionId): array
    {
        $root = function_exists('resolveEffectiveRoot') ? resolveEffectiveRoot($iblockId) : ['rootIds' => [], 'skippedIds' => []];
        $skippedIds = array_map('intval', (array)($root['skippedIds'] ?? []));
        $sectionIds = [$sectionId];
        $chain = CIBlockSection::GetNavChain($iblockId, $sectionId, ['ID']);
        while ($row = $chain->Fetch()) {
            $ancestorId = (int)$row['ID'];
            if ($ancestorId > 0 && !in_array($ancestorId, $skippedIds, true)) {
                $sectionIds[] = $ancestorId;
            }
        }

        if (function_exists('catalogSectionMerges')) {
            $merges = catalogSectionMerges($iblockId, (array)($root['rootIds'] ?? []));
            $primary = $merges['PRIMARY_BY_SOURCE'][$sectionId] ?? null;
            if (is_array($primary) && (int)$primary['ID'] > 0) {
                $primaryId = (int)$primary['ID'];
                $sectionIds[] = $primaryId;
                $chain = CIBlockSection::GetNavChain($iblockId, $primaryId, ['ID']);
                while ($row = $chain->Fetch()) {
                    $ancestorId = (int)$row['ID'];
                    if ($ancestorId > 0 && !in_array($ancestorId, $skippedIds, true)) {
                        $sectionIds[] = $ancestorId;
                    }
                }
            }
        }

        return array_values(array_unique($sectionIds));
    }
}
