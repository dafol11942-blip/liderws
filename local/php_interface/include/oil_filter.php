<?php
/**
 * Подбор моторного масла по заполненным свойствам инфоблока. Значения одного
 * параметра объединяются через ИЛИ, разные параметры — через И.
 */

const OIL_FILTER_FIELDS = [
    'viscosity' => [
        'title' => 'Вязкость SAE',
        'codes' => ['SAE_VISCOSITY', 'VISCOSITY', 'VISCOSITY_SAE', 'VISCOSITY_CLASS', 'SAE_VISCOSITY_CLASS', 'SAE_CLASS', 'SAE', 'VYAZKOST', 'VYAZKOST_SAE'],
        'names' => ['Вязкость', 'Вязкость SAE', 'Вязкость по SAE', 'Вязкость, SAE', 'Класс вязкости', 'Класс вязкости SAE'],
    ],
    'type' => [
        'title' => 'Тип масла',
        'codes' => ['OIL_TYPE', 'ENGINE_OIL_TYPE'],
        'names' => ['Тип масла', 'Тип базового масла', 'Базовое масло'],
    ],
    'volume' => [
        'title' => 'Объём',
        'codes' => ['VOLUME', 'OIL_VOLUME', 'VOLUME_L'],
        'names' => ['Объём', 'Объем', 'Объём, л', 'Объем, л'],
    ],
    'application' => [
        'title' => 'Область применения',
        'codes' => ['ENGINE_OIL_APPLICATION', 'OIL_APPLICATION', 'APPLICATION'],
        'names' => ['Область применения', 'Применение', 'Тип двигателя'],
    ],
    'api' => [
        'title' => 'API',
        'codes' => ['API_SPECIFICATION', 'API_SPECIFICATIONS', 'API'],
        'names' => ['API', 'Спецификация API', 'Спецификации API'],
    ],
    'acea' => [
        'title' => 'ACEA',
        'codes' => ['ACEA_SPECIFICATION', 'ACEA_SPECIFICATIONS', 'ACEA'],
        'names' => ['ACEA', 'Спецификация ACEA', 'Спецификации ACEA'],
    ],
    'ilsac' => [
        'title' => 'ILSAC',
        'codes' => ['ILSAC_SPECIFICATION', 'ILSAC_SPECIFICATIONS', 'ILSAC'],
        'names' => ['ILSAC', 'Спецификация ILSAC', 'Спецификации ILSAC'],
    ],
    'jaso' => [
        'title' => 'JASO',
        'codes' => ['JASO_SPECIFICATION', 'JASO_SPECIFICATIONS', 'JASO'],
        'names' => ['JASO', 'Спецификация JASO', 'Спецификации JASO'],
    ],
    'approvals' => [
        'title' => 'Допуски автопроизводителей',
        'codes' => ['OEM_APPROVALS', 'OEM_APPROVAL', 'APPROVALS'],
        'names' => ['Допуски', 'Допуски OEM', 'Допуски производителей', 'Допуски автопроизводителей'],
    ],
];

function oilFilterNormalizeText(string $value): string
{
    $value = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    return str_replace('ё', 'е', $value);
}

function oilFilterIsMotorSection(int $iblockId, int $sectionId): bool
{
    $chain = CIBlockSection::GetNavChain($iblockId, $sectionId, ['ID', 'NAME']);
    while ($section = $chain->Fetch()) {
        $name = oilFilterNormalizeText((string)$section['NAME']);
        if (preg_match('/^масло\s+моторное(?:\s|$)/u', $name)
            || preg_match('/^моторные\s+масла(?:\s|$)/u', $name)) {
            return true;
        }
    }
    return false;
}

function oilFilterProperties(int $iblockId): array
{
    $properties = [];
    $res = CIBlockProperty::GetList(
        ['SORT' => 'ASC', 'ID' => 'ASC'],
        ['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y']
    );
    while ($property = $res->Fetch()) {
        $code = mb_strtoupper(trim((string)$property['CODE']));
        if ($code !== '' && in_array($property['PROPERTY_TYPE'], ['S', 'N', 'L'], true)) {
            $properties[$code] = $property;
        }
    }

    $result = [];
    foreach (OIL_FILTER_FIELDS as $key => $definition) {
        $property = null;
        foreach ($definition['codes'] as $code) {
            if (isset($properties[$code])) {
                $property = $properties[$code];
                break;
            }
        }
        if ($property === null) {
            $names = array_map('oilFilterNormalizeText', $definition['names']);
            foreach ($properties as $candidate) {
                if (in_array(oilFilterNormalizeText((string)$candidate['NAME']), $names, true)) {
                    $property = $candidate;
                    break;
                }
            }
        }
        if ($property !== null) {
            $property['FILTER_KEY'] = $key;
            $result[$key] = $property;
        }
    }
    return $result;
}

function oilFilterNumber(float $value): string
{
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
}

function oilFilterOptions(int $iblockId, array $sectionIds, array $property, array $activeFilter = []): array
{
    $code = mb_strtoupper((string)$property['CODE']);
    $type = (string)$property['PROPERTY_TYPE'];
    $enums = [];
    $enumIdsByName = [];
    if ($type === 'L') {
        $rs = CIBlockPropertyEnum::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['PROPERTY_ID' => (int)$property['ID']]);
        while ($enum = $rs->Fetch()) {
            $enums[(int)$enum['ID']] = (string)$enum['VALUE'];
            $enumIdsByName[oilFilterNormalizeText((string)$enum['VALUE'])] = (int)$enum['ID'];
        }
    }

    $options = [];
    $elementFilter = array_merge([
        'IBLOCK_ID' => $iblockId,
        'ACTIVE' => 'Y',
        'SECTION_ID' => $sectionIds,
        'INCLUDE_SUBSECTIONS' => 'Y',
        '>=CATALOG_QUANTITY' => 1,
    ], $activeFilter);
    $rs = CIBlockElement::GetList([], $elementFilter, false, false, ['ID', 'PROPERTY_' . $code]);
    while ($row = $rs->Fetch()) {
        $elementId = (int)$row['ID'];
        $rawValues = $row['PROPERTY_' . $code . '_VALUE'] ?? null;
        $rawEnumIds = $row['PROPERTY_' . $code . '_ENUM_ID'] ?? null;
        $values = is_array($rawValues) ? array_values($rawValues) : [$rawValues];
        $enumIds = is_array($rawEnumIds) ? array_values($rawEnumIds) : [$rawEnumIds];
        foreach ($values as $index => $rawValue) {
            $rawValue = trim((string)$rawValue);
            $enumId = (int)($enumIds[$index] ?? $enumIds[0] ?? 0);
            if ($type === 'L') {
                if ($enumId <= 0 && $rawValue !== '') {
                    $enumId = (int)($enumIdsByName[oilFilterNormalizeText($rawValue)] ?? 0);
                }
                if ($enumId <= 0) continue;
                $key = (string)$enumId;
                $filterValue = $enumId;
                $label = $enums[$enumId] ?? $rawValue;
            } else {
                if ($rawValue === '') continue;
                if ($type === 'N') {
                    $number = str_replace([',', ' '], ['.', ''], $rawValue);
                    if (!is_numeric($number)) continue;
                    $key = oilFilterNumber((float)$number);
                } else {
                    $key = $rawValue;
                }
                $filterValue = $key;
                $label = $key;
            }
            if ($label === '') continue;
            if (!isset($options[$key])) {
                $options[$key] = [
                    'KEY' => $key,
                    'VALUE' => $filterValue,
                    'LABEL' => $label,
                    'PRODUCTS' => [],
                ];
            }
            $options[$key]['PRODUCTS'][$elementId] = true;
        }
    }

    $options = array_map(static function (array $option): array {
        $option['COUNT'] = count($option['PRODUCTS']);
        unset($option['PRODUCTS']);
        return $option;
    }, $options);
    $options = array_values($options);
    usort($options, static fn(array $a, array $b): int => strnatcasecmp($a['LABEL'], $b['LABEL']));
    return $options;
}

function oilFilterState(int $iblockId, int $sectionId, array $request, array $sectionIds = []): ?array
{
    if ($sectionId <= 0 || !CModule::IncludeModule('iblock') || !CModule::IncludeModule('catalog')) return null;
    if (defined('CATALOG_BRANCHES') && $iblockId !== (int)CATALOG_BRANCHES['maslo']['id']) return null;
    if (!oilFilterIsMotorSection($iblockId, $sectionId)) return null;

    $sectionIds = array_values(array_unique(array_filter(array_map('intval', $sectionIds))));
    if (!$sectionIds) $sectionIds = [$sectionId];
    $properties = oilFilterProperties($iblockId);
    $fields = [];
    foreach ($properties as $key => $property) {
        $options = oilFilterOptions($iblockId, $sectionIds, $property);
        if (!$options) continue;
        $fields[$key] = [
            'CODE' => mb_strtoupper((string)$property['CODE']),
            'TYPE' => (string)$property['PROPERTY_TYPE'],
            'TITLE' => OIL_FILTER_FIELDS[$key]['title'],
            'VALUES' => $options,
        ];
    }
    if (!$fields) return null;

    $filter = [];
    $selected = [];
    foreach ($fields as $key => &$field) {
        $optionsByKey = [];
        foreach ($field['VALUES'] as $option) $optionsByKey[(string)$option['KEY']] = $option;
        $requested = array_map('strval', (array)($request['oil_' . $key] ?? []));
        $chosen = array_map('strval', array_values(array_unique(array_intersect(array_keys($optionsByKey), $requested))));
        if (!$chosen) continue;
        $values = [];
        foreach ($chosen as $valueKey) $values[] = $optionsByKey[$valueKey]['VALUE'];
        $filter['PROPERTY_' . $field['CODE']] = $values;
        $selected[$key] = $chosen;
    }
    unset($field);

    // Как в умном фильтре: доступность значения зависит от остальных параметров,
    // но не от текущего, чтобы можно было выбрать несколько значений через ИЛИ.
    if ($filter) {
        foreach ($fields as $key => &$field) {
            $otherFilters = $filter;
            unset($otherFilters['PROPERTY_' . $field['CODE']]);
            if (!$otherFilters) continue;

            $available = oilFilterOptions($iblockId, $sectionIds, $properties[$key], $otherFilters);
            $counts = [];
            foreach ($available as $option) $counts[(string)$option['KEY']] = (int)$option['COUNT'];
            foreach ($field['VALUES'] as &$option) {
                $option['COUNT'] = $counts[(string)$option['KEY']] ?? 0;
            }
            unset($option);
        }
        unset($field);
    }

    return ['FIELDS' => $fields, 'SELECTED' => $selected, 'FILTER' => $filter];
}

function oilFilterDropdown(string $key, array $field, array $selected): string
{
    $h = static fn($value) => htmlspecialcharsbx((string)$value);
    $optionsByKey = [];
    foreach ($field['VALUES'] as $option) $optionsByKey[(string)$option['KEY']] = $option;
    $selected = array_map('strval', $selected);
    $chosen = array_map('strval', array_values(array_intersect(array_keys($optionsByKey), $selected)));
    $summary = !$chosen ? 'Любой' : (count($chosen) === 1 ? $optionsByKey[$chosen[0]]['LABEL'] : 'Выбрано: ' . count($chosen));
    if ($key === 'volume' && count($chosen) === 1) $summary .= ' л';
    $visibleOptions = array_values(array_filter(
        $field['VALUES'],
        static fn(array $option): bool => (int)$option['COUNT'] > 0 || in_array((string)$option['KEY'], $chosen, true)
    ));
    ob_start(); ?>
    <div class="akb-filter__field">
        <div class="akb-filter__label"><?= $h($field['TITLE']) ?></div>
        <details class="akb-dd oil-filter__dropdown">
            <summary class="akb-dd__summary"><span class="akb-dd__value"><?= $h($summary) ?></span></summary>
            <div class="akb-dd__panel">
                <?php if (count($visibleOptions) > 8): ?>
                    <input type="text" class="filter__search oil-filter__search" placeholder="Найти значение" autocomplete="off">
                <?php endif; ?>
                <?php foreach ($visibleOptions as $option): ?>
                    <label class="filter__checkbox">
                        <input type="checkbox" name="oil_<?= $h($key) ?>[]" value="<?= $h($option['KEY']) ?>" data-label="<?= $h($option['LABEL']) ?>"<?= in_array((string)$option['KEY'], $chosen, true) ? ' checked' : '' ?>>
                        <span class="filter__checkmark"></span>
                        <span class="filter__label"><?= $h($option['LABEL']) ?><?= $key === 'volume' ? ' л' : '' ?></span>
                        <span class="filter__count"><?= (int)$option['COUNT'] ?></span>
                    </label>
                <?php endforeach; ?>
                <div class="oil-filter__empty"<?= $visibleOptions ? ' hidden' : '' ?>>Нет доступных значений</div>
            </div>
        </details>
    </div>
    <?php
    return ob_get_clean();
}

function oilFilterRender(array $state): string
{
    ob_start(); ?>
    <div class="akb-filter oil-filter">
        <div class="akb-filter__head">
            <div class="akb-filter__title"><svg class="icon"><use href="#icon-droplet"></use></svg> Подбор моторного масла</div>
        </div>
        <form class="akb-filter__form js-oil-form" method="get">
            <div class="akb-filter__grid">
                <?php foreach ($state['FIELDS'] as $key => $field): ?>
                    <?= oilFilterDropdown((string)$key, $field, $state['SELECTED'][$key] ?? []) ?>
                <?php endforeach; ?>
            </div>
            <div class="akb-filter__notice">
                Можно выбрать несколько значений. Вязкость, спецификации и допуски должны соответствовать руководству по эксплуатации автомобиля.
            </div>
            <div class="akb-filter__buttons">
                <button type="submit" class="btn btn--primary btn--sm">Подобрать</button>
                <a href="?" class="btn btn--outline btn--sm oil-filter__reset">Сбросить</a>
            </div>
        </form>
    </div>
    <?php
    return ob_get_clean();
}
