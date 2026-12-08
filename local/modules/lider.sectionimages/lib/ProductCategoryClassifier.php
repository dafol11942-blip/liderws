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
        'cleaner' => [
            'name' => 'Очиститель',
            'pattern' => '/очистител|чистящ\w*\s+средств/iu',
        ],
        'polish' => [
            'name' => 'Полироль',
            'pattern' => '/полирол|полировочн\w*\s+(?:паст|средств)/iu',
        ],
        'lapping_paste' => [
            'name' => 'Паста притирочная',
            'pattern' => '/притирочн\w*\s+паст|паст\w*\s+притирочн/iu',
        ],
        'lubricant' => [
            'name' => 'Смазка',
            'pattern' => '/смазк/iu',
        ],
        'primer' => [
            'name' => 'Грунт',
            'pattern' => '/(?<![а-яё])грунт/iu',
        ],
        'paint' => [
            'name' => 'Краска и автоэмаль',
            'pattern' => '/автоэмал|кисть\s*-?\s*краск|(?<![а-яё])краск/iu',
        ],
        'anticorrosion' => [
            'name' => 'Антикоррозийное средство',
            'pattern' => '/антикор|антиграв|антисправ|мовил|преобразовател\w*\s+ржав/iu',
        ],
        'cold_weld' => [
            'name' => 'Холодная сварка',
            'pattern' => '/холодн\w*\s+сварк/iu',
        ],
        'sealant' => [
            'name' => 'Герметик',
            'pattern' => '/герметик/iu',
        ],
        'adhesive' => [
            'name' => 'Клей',
            'pattern' => '/(?<![а-яё])клей|клеящ/iu',
        ],
        'additive' => [
            'name' => 'Присадка',
            'pattern' => '/присадк/iu',
        ],
        'flush' => [
            'name' => 'Промывка',
            'pattern' => '/промывк/iu',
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

    public function getCategories(): array
    {
        $categories = [];
        foreach (self::CATEGORIES as $categoryId => $definition) {
            $categories[$categoryId] = $definition['name'];
        }

        return $categories;
    }

    public function resolveCategoryName(string $categoryName): ?array
    {
        $categoryName = trim((string)preg_replace('/\s+/u', ' ', $categoryName));
        if (mb_strlen($categoryName) < 2 || mb_strlen($categoryName) > 100
            || mb_strtolower($categoryName) === 'не определена') {
            return null;
        }
        foreach ($this->getCategories() as $categoryId => $knownName) {
            if (mb_strtolower($categoryName) === mb_strtolower($knownName)) {
                return ['id' => $categoryId, 'name' => $knownName];
            }
        }

        return [
            'id' => 'custom_' . substr(hash('sha256', mb_strtolower($categoryName)), 0, 16),
            'name' => $categoryName,
        ];
    }

    public function classifyManually(string $categoryName, array $product): array
    {
        $category = $this->resolveCategoryName($categoryName);
        if ($category === null) {
            throw new \InvalidArgumentException('Укажите корректное название категории длиной от 2 до 100 символов.');
        }

        return [
            'category_id' => $category['id'],
            'category_name' => $category['name'],
            'confidence' => 'high',
            'confidence_label' => 'Выбрано вручную',
            'matched_by' => 'Ручная корректировка',
            'input_mode' => $this->getInputMode($product),
            'needs_ai' => false,
            'needs_review' => false,
            'source' => 'manual',
        ];
    }

    public function getInputMode(array $product): string
    {
        $brand = trim((string)($product['BRAND'] ?? ''));
        $article = trim((string)($product['ARTICLE'] ?? ''));

        return match (true) {
            $brand !== '' && $article !== '' => 'Бренд + артикул + наименование',
            $brand !== '' => 'Бренд + наименование',
            default => 'Наименование',
        };
    }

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

        $inputMode = $this->getInputMode($product);

        if ($best === null) {
            return [
                'category_id' => '',
                'category_name' => 'Не определена',
                'confidence' => 'review',
                'confidence_label' => 'Требуется ИИ или проверка',
                'matched_by' => 'Подходящее правило не найдено',
                'input_mode' => $inputMode,
                'needs_ai' => true,
                'needs_review' => true,
                'source' => 'rules',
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
            'needs_review' => $best['name_match'] === false,
            'source' => 'rules',
        ];
    }
}
