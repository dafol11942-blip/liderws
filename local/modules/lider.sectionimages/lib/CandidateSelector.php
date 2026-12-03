<?php

namespace Lider\SectionImages;

class CandidateSelector
{
    private const BRAND_PATTERN = '/(?<![a-z0-9а-яё])(?:lada|ваз|автоваз|jac|torino|4baby|martin\s+noir|happy\s+baby|amarobaby|joie|rant|costa|renata|panasonic|gp|chery|чери|bosch|brembo|febi|valeo|sachs|zf|mahle|knecht|mann(?:-filter)?|hengst|ngk|denso|delphi|gates|dayco|skf|ina|fag|luk|bilstein|lemforder|lemförder|ate|textar|trw|wagner|ferodo|mintex|nissens|hella|osram|philips|kayaba|kyb|monroe|gabriel|sakura|filtron|fram|purflux|champion|beru|autolite|motorcraft|acdelco|ac-delco|mobil|castrol|shell|liquimoly|liqui-moly|motul|total|elf|zic|lukoil|лукойл|g-energy|rosneft|роснефть|sintec|синтек|gazprom|газпром|toyota|тойота|nissan|ниссан|renault|рено|volkswagen|фольксваген|vw|audi|ауди|skoda|шкода|mercedes|мерседес|bmw|бмв|ford|форд|chevrolet|шевроле|opel|опель|hyundai|хендай|kia|киа|mitsubishi|мицубиси|mazda|мазда|honda|хонда|suzuki|сузуки|subaru|субару|peugeot|пежо|citroen|ситроен|volvo|вольво|gaz|газ|uaz|уаз)(?![a-z0-9а-яё])/iu';

    private const QUERY_MAP = [
        'ароматизаторы' => 'автомобильный ароматизатор',
        'багажник' => 'универсальный багажник на крышу автомобиля рейлинги поперечины',
        'бар-подлокотник' => 'универсальный автомобильный подлокотник бокс',
        'батарейка' => 'батарейка таблетка CR2032 для автомобильного брелока',
        'брызговики' => 'универсальные автомобильные брызговики',
        'бустеры, детские кресла' => 'детский автомобильный бустер',
        'воронка' => 'автомобильная воронка для масла и технических жидкостей',
        'все для тех. осмотра' => 'автомобильный набор для техосмотра',
        'все для техосмотра' => 'автомобильный набор для техосмотра',
        'горелка газовая' => 'газовая горелка для автомобильного ремонта',
        'грм' => 'ремень ГРМ и ролики газораспределительного механизма',
        'кисть' => 'малярная кисть для автомобильного ремонта',
        'клапан' => 'автомобильный клапан двигателя',
        'клапана' => 'автомобильный клапан двигателя',
        'принадлежности' => 'набор автомобильных аксессуаров и принадлежностей',
        'пылесос' => 'автомобильный пылесос 12V от прикуривателя',
        'рампа' => 'топливная рампа двигателя с форсунками',
        'ключи' => 'набор гаечных ключей слесарный инструмент',
        'ключ квадратный' => 'квадратный гаечный ключ слесарный инструмент',
        'тройник' => 'тройник для автомобильных трубок',
        'ручка' => 'ручка двери автомобиля',
        'консоль' => 'консоль кузова автомобиля',
        'краб' => 'краб опоры амортизаторной стойки',
        'опора стойки' => 'опора амортизаторной стойки',
        'тяга реактивная' => 'реактивная тяга подвески автомобиля',
        'датчики' => 'датчик кислорода лямбда зонд и датчик температуры автомобиля',
        'трубки' => 'автомобильные тормозные трубки',
        'фары' => 'автомобильная фара в сборе',
        'фары, огни, фонари,стекла' => 'автомобильная фара в сборе',
        'эл.вентилятор' => 'электровентилятор охлаждения двигателя автомобиля',
        'электровентилятор' => 'электровентилятор охлаждения двигателя автомобиля',
        'крышки' => 'крышка маслозаливной горловины расширительного бачка автомобиля',
        'отбойник' => 'отбойник амортизатора подвески автомобиля',
        'патрубок впускного коллектора' => 'гофрированный резиновый воздушный патрубок впускного коллектора',
        'патрубок дроссельной заслонки' => 'гофрированный резиновый воздушный патрубок дроссельной заслонки',
        'ролики' => 'натяжной направляющий ролик приводного ремня автомобиля',
        'провода в/в' => 'высоковольтные провода зажигания автомобиля',
        'провода вв' => 'высоковольтные провода зажигания автомобиля',
    ];

    private const PATH_QUERY_MAP = [
        'инструмент' => 'слесарный инструмент',
        'кузов' => 'кузовная деталь',
        'подвеска' => 'деталь подвески',
        'электрика' => 'деталь электрооборудования',
        'крепеж' => 'автомобильный крепеж',
        'метизы' => 'автомобильный крепеж',
        'двигатель' => 'деталь двигателя',
        'тормоз' => 'деталь тормозной системы',
        'трансмисс' => 'деталь трансмиссии',
    ];

    private const EXCLUDED_METADATA_MAP = [
        'ключи' => '/(?:пульт|брелок|замок|зажигания|ключи\s+от\s+(?:машины|автомобиля))/iu',
        'ключ квадратный' => '/(?:пульт|брелок|замок|зажигания|ключи\s+от\s+(?:машины|автомобиля))/iu',
        'тройник' => '/(?:электрическ|сетев|розетк|legrand)/iu',
        'ручка' => '/(?:шариков|перьев|bento)/iu',
        'опора стойки' => '/(?:домкрат|страховочн|подставка)/iu',
        'датчики' => '/(?:манометр|динамометр|датчик\s+давления|приборн)/iu',
        'фары' => '/(?:стекло|пластик)/iu',
        'фары, огни, фонари,стекла' => '/(?:стекло|пластик)/iu',
        'эл.вентилятор' => '/(?:компьютер|салонный|настольн|процессор)/iu',
        'электровентилятор' => '/(?:компьютер|салонный|настольн|процессор)/iu',
        'крышки' => '/(?:прицеп|кузов|колпач|колпак|колес)/iu',
        'патрубок впускного коллектора' => '/(?:коллектор\s+(?:левый|правый)|коллектор\s+isuzu|металлический\s+коллектор)/iu',
        'патрубок дроссельной заслонки' => '/(?:дроссельная\s+заслонка\s+в\s+сборе)/iu',
        'ролики' => '/(?:набор\s+автозапчастей|большой\s+набор|вектор)/iu',
        'провода в/в' => '/(?:пвам|монтажн|электропроводка)/iu',
        'провода вв' => '/(?:пвам|монтажн|электропроводка)/iu',
    ];

    public function buildQuery(string $sectionName, string $sectionPath = ''): string
    {
        $name = preg_replace(
            '/(?<![\p{L}\p{N}_])(?:ваз|lada|иномарки)(?![\p{L}\p{N}_])/iu',
            ' ',
            $sectionName
        );
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)$name));
        if ($name === '') {
            $name = trim($sectionName);
        }
        $normalizedName = mb_strtolower(str_replace('ё', 'е', $name));
        $normalizedPath = mb_strtolower(str_replace('ё', 'е', $sectionPath));
        if (isset(self::QUERY_MAP[$normalizedName])) {
            $query = self::QUERY_MAP[$normalizedName];
        } elseif (mb_strpos($normalizedPath, 'аксессуар') !== false) {
            $query = $name . ' автомобильный аксессуар';
        } else {
            $query = 'автозапчасть ' . $name;
            foreach (self::PATH_QUERY_MAP as $needle => $context) {
                if (mb_strpos($normalizedPath, $needle) !== false) {
                    $query = $context . ' ' . $name;
                    break;
                }
            }
        }

        return $query . ' для автомобиля изолировано белый фон без логотипа без надписей';
    }

    public function select(array $response, string $sectionName, int $limit = 5, bool $allowBrands = false): array
    {
        $normalizedSectionName = preg_replace(
            '/(?<![\p{L}\p{N}_])(?:ваз|lada|иномарки)(?![\p{L}\p{N}_])/iu',
            ' ',
            $sectionName
        );
        $normalizedSectionName = mb_strtolower(str_replace(
            'ё',
            'е',
            trim((string)preg_replace('/\s+/u', ' ', (string)$normalizedSectionName))
        ));
        $excludedPattern = self::EXCLUDED_METADATA_MAP[$normalizedSectionName] ?? '';
        $selected = [];
        foreach (($response['results'] ?? []) as $position => $result) {
            $imageUrl = trim((string)($result['thumbnail']['src'] ?? ''));
            if (!$this->isValidWebUrl($imageUrl, true)) {
                continue;
            }

            $title = trim((string)($result['title'] ?? ''));
            $pageUrl = trim((string)($result['url'] ?? ''));
            $source = trim((string)($result['source'] ?? ''));
            $originalUrl = trim((string)($result['properties']['url'] ?? ''));
            $metadata = implode(' ', [$title, $pageUrl, $source, $originalUrl]);
            if (!$allowBrands && preg_match(self::BRAND_PATTERN, $metadata)) {
                continue;
            }
            if ($excludedPattern !== '' && preg_match($excludedPattern, $metadata)) {
                continue;
            }
            if (preg_match('/(?:логотип|logo|упаковк|пакет|бопп|коллаж|икон|символы|vector|векторн|стоковое\s+фото|черт[её]ж|схема\s+(?:двигателя|устройства))/iu', $title)) {
                continue;
            }

            $width = (int)($result['thumbnail']['width'] ?? $result['properties']['width'] ?? 0);
            $height = (int)($result['thumbnail']['height'] ?? $result['properties']['height'] ?? 0);
            if (($width > 0 && $width < 120) || ($height > 0 && $height < 120)) {
                continue;
            }

            $score = $this->score($result, $sectionName, $width, $height);
            $selected[] = [
                'id' => hash('sha256', $imageUrl),
                'title' => $title !== '' ? $title : $sectionName,
                'image_url' => $imageUrl,
                'original_url' => $this->isValidWebUrl($originalUrl, true) ? $originalUrl : '',
                'page_url' => $this->isValidWebUrl($pageUrl) ? $pageUrl : '',
                'source' => $source,
                'width' => $width,
                'height' => $height,
                'confidence' => (string)($result['confidence'] ?? ''),
                'score' => $score,
                'position' => (int)$position,
            ];
        }

        usort($selected, static function (array $a, array $b): int {
            return [$b['score'], $a['position']] <=> [$a['score'], $b['position']];
        });

        return array_slice($selected, 0, $limit);
    }

    private function score(array $result, string $sectionName, int $width, int $height): int
    {
        $score = match ((string)($result['confidence'] ?? '')) {
            'high' => 30,
            'medium' => 15,
            default => 0,
        };

        if ($width >= 300 && $height >= 300) {
            $score += 10;
        }
        if ($width > 0 && $height > 0) {
            $ratio = $width / $height;
            if ($ratio >= 0.75 && $ratio <= 1.33) {
                $score += 10;
            } elseif ($ratio >= 0.4 && $ratio <= 2.5) {
                $score += 5;
            }
        }

        $title = (string)($result['title'] ?? '');
        if (preg_match('/(?:бел(?:ый|ом)\s+фон|white\s+background|изолирован|isolated)/iu', $title)) {
            $score += 8;
        }

        $cleanName = trim((string)preg_replace(
            '/(?<![\p{L}\p{N}_])(?:ваз|lada|иномарки)(?![\p{L}\p{N}_])/iu',
            ' ',
            $sectionName
        ));
        if ($cleanName !== '' && mb_stripos($title, $cleanName) !== false) {
            $score += 10;
        }

        return $score;
    }

    private function isValidWebUrl(string $url, bool $httpsOnly = false): bool
    {
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        return $httpsOnly ? $scheme === 'https' : in_array($scheme, ['http', 'https'], true);
    }
}
