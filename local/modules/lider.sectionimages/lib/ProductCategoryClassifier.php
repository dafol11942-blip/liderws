<?php

namespace Lider\SectionImages;

class ProductCategoryClassifier
{
    private const CATEGORIES = [
        'oil_filter' => [
            'name' => 'Фильтр масляный',
            'pattern' => '/фильтр\w*\s+масл|масл\w*\s+фильтр/iu',
        ],
        'air_filter' => [
            'name' => 'Фильтр воздушный',
            'pattern' => '/фильтр\w*\s+воздуш|воздуш\w*\s+фильтр/iu',
        ],
        'cabin_filter' => [
            'name' => 'Фильтр салонный',
            'pattern' => '/фильтр\w*\s+салон|салон\w*\s+фильтр/iu',
        ],
        'fuel_filter' => [
            'name' => 'Фильтр топливный',
            'pattern' => '/фильтр\w*\s+(?:топлив|горюч)|(?:топлив|горюч)\w*\s+фильтр/iu',
        ],
        'brake_pads' => [
            'name' => 'Колодки тормозные',
            'pattern' => '/колодк\w*\s+тормоз|тормозн\w*\s+колодк/iu',
            'exclude' => '/датчик\w*\s+износа/iu',
        ],
        'brake_disc' => [
            'name' => 'Диск тормозной',
            'pattern' => '/диск\w*\s+тормоз|тормозн\w*\s+диск/iu',
        ],
        'brake_drum' => [
            'name' => 'Барабан тормозной',
            'pattern' => '/барабан\w*\s+тормоз|тормозн\w*\s+барабан/iu',
        ],
        'brake_shoes' => [
            'name' => 'Колодки барабанные',
            'pattern' => '/колодк\w*\s+барабан|барабан\w*\s+колодк/iu',
        ],
        'brake_caliper' => [
            'name' => 'Суппорт тормозной',
            'pattern' => '/суппорт\w*\s+тормоз|тормозн\w*\s+суппорт/iu',
        ],
        'battery' => [
            'name' => 'Аккумулятор',
            'pattern' => '/(?<![а-яё])акб(?![а-яё])|аккумулятор(?:\s|$)/iu',
            'exclude' => '/^\s*(?:клемм|держател|креплен|провод|зарядн)/iu',
        ],
        'wiper' => [
            'name' => 'Щётка стеклоочистителя',
            'pattern' => '/щ[её]тк\w*\s+стекл?оочист|дворник|(?<![a-z])wiper(?![a-z])/iu',
            'exclude' => '/^\s*(?:адаптер|переходник|держател|креплен|поводок)/iu',
        ],
        'spark_plug' => [
            'name' => 'Свеча зажигания',
            'pattern' => '/свеч\w*\s+зажиган/iu',
        ],
        'glow_plug' => [
            'name' => 'Свеча накаливания',
            'pattern' => '/свеч\w*\s+накал/iu',
        ],
        'ignition_coil' => [
            'name' => 'Катушка зажигания',
            'pattern' => '/катушк\w*\s+зажиган/iu',
        ],
        'engine_oil' => [
            'name' => 'Масло моторное',
            'pattern' => '/масл\w*\s+(?:мотор|двигат)|моторн\w*\s+масл|^\s*масло\s+(?:0|5|10|15|20)\s*w\s*-?\s*\d/iu',
            'exclude' => '/трансмисс|акпп|мкпп|(?<![a-z])(?:atf|mtf)(?![a-z])/iu',
        ],
        'transmission_oil' => [
            'name' => 'Масло трансмиссионное',
            'pattern' => '/масл\w*\s+(?:трансмисс|акпп|мкпп)|трансмиссионн\w*\s+масл|(?<![a-z])(?:atf|mtf)(?![a-z])/iu',
        ],
        'antifreeze' => [
            'name' => 'Антифриз и охлаждающая жидкость',
            'pattern' => '/антифриз|тосол|охлаждающ\w*\s+жидк/iu',
        ],
        'brake_fluid' => [
            'name' => 'Жидкость тормозная',
            'pattern' => '/тормозн\w*\s+жидк/iu',
        ],
        'shock_absorber' => [
            'name' => 'Амортизатор и стойка подвески',
            'pattern' => '/амортизатор|стойк\w*\s+(?:подвеск|передн|задн)/iu',
        ],
        'suspension_arm' => [
            'name' => 'Рычаг подвески',
            'pattern' => '/рычаг\w*\s+подвеск|подвеск\w*\s+рычаг/iu',
        ],
        'ball_joint' => [
            'name' => 'Шаровая опора',
            'pattern' => '/шаров\w*\s+опор|опор\w*\s+шаров/iu',
        ],
        'tie_rod_end' => [
            'name' => 'Наконечник рулевой',
            'pattern' => '/наконечник\w*\s+рулев|рулев\w*\s+наконечник/iu',
        ],
        'stabilizer_link' => [
            'name' => 'Стойка стабилизатора',
            'pattern' => '/(?:стойк|тяг)\w*\s+стабилизатор|стабилизатор\w*\s+(?:стойк|тяг)/iu',
        ],
        'wheel_bearing' => [
            'name' => 'Подшипник ступицы',
            'pattern' => '/подшипник\w*\s+ступиц|ступичн\w*\s+подшипник/iu',
        ],
        'wheel_hub' => [
            'name' => 'Ступица колеса',
            'pattern' => '/ступиц\w*\s+колес|колес\w*\s+ступиц/iu',
            'exclude' => '/подшипник/iu',
        ],
        'timing_belt' => [
            'name' => 'Ремень ГРМ',
            'pattern' => '/ремен\w*\s+грм|грм\w*\s+ремен/iu',
        ],
        'drive_belt' => [
            'name' => 'Ремень приводной',
            'pattern' => '/ремен\w*\s+(?:привод|генератор|кондиционер|поликлин)|поликлинов\w*\s+ремен/iu',
        ],
        'belt_roller' => [
            'name' => 'Ролик ремня',
            'pattern' => '/ролик\w*\s+ремен|ремен\w*\s+ролик/iu',
        ],
        'water_pump' => [
            'name' => 'Насос водяной',
            'pattern' => '/насос\w*\s+(?:водян|охлажд)|водян\w*\s+насос|(?<![а-яё])помпа(?![а-яё])/iu',
        ],
        'fuel_pump' => [
            'name' => 'Насос топливный',
            'pattern' => '/насос\w*\s+топлив|топливн\w*\s+насос|бензонасос/iu',
        ],
        'thermostat' => [
            'name' => 'Термостат',
            'pattern' => '/термостат/iu',
        ],
        'radiator' => [
            'name' => 'Радиатор',
            'pattern' => '/радиатор/iu',
        ],
        'clutch_kit' => [
            'name' => 'Сцепление и комплект сцепления',
            'pattern' => '/комплект\w*\s+сцеплен|сцеплен\w*\s+комплект|диск\w*\s+сцеплен|корзин\w*\s+сцеплен/iu',
        ],
        'cv_joint' => [
            'name' => 'ШРУС',
            'pattern' => '/(?<![а-яё])шрус(?![а-яё])|шарнир\w*\s+равн\w*\s+углов/iu',
        ],
        'gasket' => [
            'name' => 'Прокладка',
            'pattern' => '/прокладк/iu',
        ],
        'oil_seal' => [
            'name' => 'Сальник',
            'pattern' => '/сальник/iu',
        ],
        'sensor' => [
            'name' => 'Датчик',
            'pattern' => '/датчик/iu',
        ],
        'lamp' => [
            'name' => 'Лампа автомобильная',
            'pattern' => '/ламп\w*\s+(?:автомобил|головн|ближн|дальн|h[147]|led)|(?:^|\s)лампа(?:\s|$)/iu',
        ],
    ];

    public function classify(array $product, string $sectionPath = ''): array
    {
        $productName = trim((string)($product['NAME'] ?? ''));
        $best = null;
        foreach (self::CATEGORIES as $categoryId => $definition) {
            if (!empty($definition['exclude']) && preg_match($definition['exclude'], $productName)) {
                continue;
            }
            $nameMatch = preg_match($definition['pattern'], $productName) === 1;
            $sectionMatch = $sectionPath !== '' && preg_match($definition['pattern'], $sectionPath) === 1;
            if (!$nameMatch && !$sectionMatch) {
                continue;
            }

            $score = ($nameMatch ? 100 : 0) + ($sectionMatch ? 30 : 0);
            if ($best === null || $score > $best['score']) {
                $best = [
                    'category_id' => $categoryId,
                    'category_name' => $definition['name'],
                    'score' => $score,
                    'name_match' => $nameMatch,
                    'section_match' => $sectionMatch,
                ];
            }
        }

        $brand = trim((string)($product['BRAND'] ?? ''));
        $article = trim((string)($product['ARTICLE'] ?? ''));
        $inputMode = match (true) {
            $brand !== '' && $article !== '' => 'Бренд + артикул + наименование',
            $brand !== '' => 'Бренд + наименование',
            default => 'Наименование',
        };

        if ($best === null) {
            return [
                'category_id' => '',
                'category_name' => 'Не определена',
                'confidence' => 'review',
                'confidence_label' => 'Требуется ИИ или проверка',
                'matched_by' => 'Подходящее правило не найдено',
                'input_mode' => $inputMode,
                'needs_ai' => true,
            ];
        }

        $matchedBy = $best['name_match'] && $best['section_match']
            ? 'Наименование и раздел'
            : ($best['name_match'] ? 'Наименование' : 'Раздел каталога');

        return [
            'category_id' => $best['category_id'],
            'category_name' => $best['category_name'],
            'confidence' => $best['name_match'] ? 'high' : 'medium',
            'confidence_label' => $best['name_match'] ? 'Высокая' : 'Средняя',
            'matched_by' => $matchedBy,
            'input_mode' => $inputMode,
            'needs_ai' => false,
        ];
    }
}
