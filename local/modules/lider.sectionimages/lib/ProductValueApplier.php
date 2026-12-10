<?php

namespace Lider\SectionImages;

use CEventLog;
use CIBlock;
use CIBlockElement;
use RuntimeException;
use Throwable;

class ProductValueApplier
{
    private PropertyRepository $properties;
    private ProductValueGenerator $generator;

    public function __construct(PropertyRepository $properties)
    {
        $this->properties = $properties;
        $this->generator = new ProductValueGenerator(null, $properties);
    }

    public function apply(array $draft, int $userId): array
    {
        $product = (array)$draft['product'];
        $productId = (int)$product['ID'];
        $iblockId = (int)$product['IBLOCK_ID'];
        $report = ['written' => [], 'existing' => [], 'errors' => [], 'applied_at' => date('c'), 'applied_by' => $userId];
        foreach ((array)$draft['properties'] as $property) {
            if (empty($property['selected']) || $property['value'] === null || $property['value'] === []) {
                continue;
            }
            $code = (string)$property['code'];
            try {
                $definition = $this->properties->findForIblock($iblockId, $code, (string)$property['name']);
                if (!$definition) {
                    throw new RuntimeException('Свойство не найдено в инфоблоке.');
                }
                $code = (string)$definition['CODE'];
                if ($code === 'COUNTRY_OF_ORIGIN'
                    && ($property['source'] ?? '') !== 'manual'
                    && empty($property['source_url'])) {
                    throw new RuntimeException('Страна производства не записана: нужен источник или ручное подтверждение.');
                }
                $current = $this->properties->getElementValues($iblockId, $productId, $code);
                if ($current) {
                    $report['existing'][] = $code . ': ' . implode(', ', $current);
                    continue;
                }
                $type = in_array($definition['PROPERTY_TYPE'], ['S', 'N', 'L'], true)
                    ? $definition['PROPERTY_TYPE']
                    : 'S';
                $enumValues = $type === 'L' ? $this->properties->getEnumValues((int)$definition['ID']) : [];
                $allowedValues = array_map(static fn(array $value): string => (string)$value['VALUE'], $enumValues);
                $normalized = $this->generator->normalizeManualValue($property['value'], [
                    'type' => $type,
                    'multiple' => ($definition['MULTIPLE'] ?? 'N') === 'Y',
                    'allowed_values' => $allowedValues,
                ]);
                if ($normalized === null || $normalized === []) {
                    throw new RuntimeException('Нет корректного значения для записи.');
                }
                $writeValue = $normalized;
                if ($type === 'L') {
                    $values = is_array($normalized) ? $normalized : [$normalized];
                    $enumIds = [];
                    foreach ($values as $value) {
                        $enumId = $this->findEnumId($enumValues, (string)$value);
                        if ($enumId <= 0) {
                            throw new RuntimeException('Вариант «' . $value . '» не найден в списке свойства.');
                        }
                        $enumIds[] = $enumId;
                    }
                    $writeValue = ($definition['MULTIPLE'] ?? 'N') === 'Y' ? $enumIds : reset($enumIds);
                }
                $result = CIBlockElement::SetPropertyValuesEx($productId, $iblockId, [$code => $writeValue]);
                if ($result === false) {
                    throw new RuntimeException('Битрикс отклонил сохранение значения.');
                }
                $report['written'][] = $code . ' «' . $definition['NAME'] . '»: '
                    . implode(', ', array_map('strval', (array)$normalized));
            } catch (Throwable $e) {
                $report['errors'][] = $code . ': ' . $e->getMessage();
            }
        }

        if ($report['written']) {
            CIBlock::clearIblockTagCache($iblockId);
            CEventLog::Add([
                'SEVERITY' => 'INFO',
                'AUDIT_TYPE_ID' => 'LIDER_PRODUCT_VALUES_SET',
                'MODULE_ID' => 'lider.sectionimages',
                'ITEM_ID' => (string)$productId,
                'SITE_ID' => defined('SITE_ID') ? SITE_ID : '',
                'DESCRIPTION' => 'Заполнены свойства товара «' . $product['NAME'] . '»: '
                    . implode('; ', $report['written']),
            ]);
        }

        return $report;
    }

    private function findEnumId(array $enumValues, string $value): int
    {
        foreach ($enumValues as $enumValue) {
            if (mb_strtolower((string)$enumValue['VALUE']) === mb_strtolower($value)) {
                return (int)$enumValue['ID'];
            }
        }

        return 0;
    }
}
