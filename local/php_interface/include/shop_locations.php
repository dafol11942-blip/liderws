<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

// Общие данные о магазинах (адреса, график, телефоны) — единый источник для
// шапки, подвала, страницы «Контакты» и автосервиса, чтобы не дублировать
// и не рассинхронизировать номера при изменениях.
function getShopLocations(): array
{
    return [
        [
            'id'      => 'neftyanikov',
            'short'   => 'Нефтяников, 4',
            'address' => 'РТ, Елабуга, пр-т Нефтяников, 4',
            // Уникальное слово из адреса — чтобы находить телефоны магазина по
            // адресу точки самовывоза из sale.order.ajax, где имя формируется
            // Bitrix-доставкой и может немного отличаться форматированием
            // (без "РТ,", с иной расстановкой запятых).
            'keyword' => 'нефтяников',
            // Описание магазина — для страницы /shop/<id>/ и разметки schema.org.
            'about'   => 'Первый магазин автозапчастей ЛИДЕР, открыт 19 июля 2014 года. Отделы запчастей для ВАЗ (LADA) и для иномарок, моторные и трансмиссионные масла, аккумуляторы, автохимия. Рядом — автосервис ЛИДЕР: ТО, замена масла, ремонт тормозов, подвески и ГРМ.',
            'hours'   => 'Пн-Вс: 8:00–19:00',
            // Открытие/закрытие в структурированном виде — для отсчёта времени
            // до закрытия в шапке (getShopOpenStatus ниже). Магазин работает
            // ежедневно, поэтому дня недели отдельно не храним.
            'open'    => '08:00',
            'close'   => '19:00',
            'schedule_overrides' => [
                '2026-12-31' => ['open' => '08:00', 'close' => '15:00'],
                '2027-01-01' => null,
                '2027-01-02' => ['open' => '08:00', 'close' => '17:00'],
            ],
            'coords'  => [55.74767080512837, 52.00686362268443],
            'phones'  => [
                ['label' => 'Отдел ВАЗ',             'display' => '+7 (85557) 3-20-50 доб.1', 'tel' => '+78555732050,1'],
                ['label' => 'Отдел ВАЗ (моб.)',       'display' => '+7 (993) 423-20-50',       'tel' => '+79934232050'],
                ['label' => 'Отдел Иномарки',         'display' => '+7 (85557) 3-20-50 доб.2', 'tel' => '+78555732050,2'],
                ['label' => 'Отдел Иномарки (моб.)',  'display' => '+7 (987) 262-45-85',       'tel' => '+79872624585'],
            ],
        ],
        [
            'id'      => 'baki-urmanche',
            'short'   => 'Баки Урманче, 17а',
            'address' => 'РТ, Елабуга, ул. Баки Урманче, 17а',
            'keyword' => 'урманче',
            'about'   => 'Второй магазин автозапчастей ЛИДЕР, открыт 19 июля 2019 года. Отделы запчастей для ВАЗ (LADA) и для иномарок, масла и технические жидкости, расходники для ТО.',
            'hours'   => 'Пн-Вс: 8:00–19:00',
            'open'    => '08:00',
            'close'   => '19:00',
            'schedule_overrides' => [
                '2026-12-31' => ['open' => '08:00', 'close' => '15:00'],
                '2027-01-01' => null,
                '2027-01-02' => null,
            ],
            'coords'  => [55.77622330421297, 52.02240121966068],
            'phones'  => [
                ['label' => 'Отдел ВАЗ',      'display' => '+7 (85557) 99-3-99',  'tel' => '+78555799399'],
                ['label' => 'Отдел Иномарки', 'display' => '+7 (919) 626-03-09', 'tel' => '+79196260309'],
            ],
        ],
    ];
}

// График на конкретную дату: null означает выходной день.
function getShopScheduleForDate(array $shop, DateTimeInterface $date): ?array
{
    $dateKey = $date->format('Y-m-d');
    $overrides = $shop['schedule_overrides'] ?? [];
    if (array_key_exists($dateKey, $overrides)) {
        return $overrides[$dateKey];
    }
    if (empty($shop['open']) || empty($shop['close'])) {
        return null;
    }
    return ['open' => $shop['open'], 'close' => $shop['close']];
}

function getShopCurrentHours(array $shop, ?DateTimeImmutable $now = null): string
{
    $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
    $dateKey = $now->format('Y-m-d');
    $overrides = $shop['schedule_overrides'] ?? [];
    if (!array_key_exists($dateKey, $overrides)) {
        return $shop['hours'] ?? '';
    }
    $schedule = $overrides[$dateKey];
    return $schedule
        ? 'Сегодня: ' . $schedule['open'] . '–' . $schedule['close']
        : 'Сегодня: выходной';
}

// Статус и следующее открытие считаем по московскому времени с учётом
// праздничных исключений конкретного магазина.
function getShopOpenStatus(array $shop, ?DateTimeImmutable $now = null): array
{
    $timezone = new DateTimeZone('Europe/Moscow');
    $now = $now
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($timezone)
        : new DateTimeImmutable('now', $timezone);
    $todaySchedule = getShopScheduleForDate($shop, $now);

    if ($todaySchedule) {
        $dateKey = $now->format('Y-m-d');
        $open = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $dateKey . ' ' . $todaySchedule['open'], $timezone);
        $close = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $dateKey . ' ' . $todaySchedule['close'], $timezone);
        if ($open && $close && $now >= $open && $now < $close) {
            $minutesLeft = (int)ceil(($close->getTimestamp() - $now->getTimestamp()) / 60);
            $h = intdiv($minutesLeft, 60);
            $m = $minutesLeft % 60;
            $parts = [];
            if ($h > 0) $parts[] = $h . ' ч';
            if ($m > 0 || !$parts) $parts[] = $m . ' мин';
            return ['isOpen' => true, 'text' => 'закроется через ' . implode(' ', $parts)];
        }
    }

    $nextOpen = null;
    for ($dayOffset = 0; $dayOffset <= 14; $dayOffset++) {
        $date = $now->modify('+' . $dayOffset . ' days');
        $schedule = getShopScheduleForDate($shop, $date);
        if (!$schedule) {
            continue;
        }
        $candidate = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            $date->format('Y-m-d') . ' ' . $schedule['open'],
            $timezone
        );
        if ($candidate && $candidate > $now) {
            $nextOpen = $candidate;
            break;
        }
    }
    if (!$nextOpen) {
        return ['isOpen' => null, 'text' => ''];
    }

    if ($nextOpen->format('Y-m-d') === $now->format('Y-m-d')) {
        $openingDay = 'в';
    } elseif ($nextOpen->format('Y-m-d') === $now->modify('+1 day')->format('Y-m-d')) {
        $openingDay = 'завтра в';
    } else {
        $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        $openingDay = $nextOpen->format('j') . ' ' . $months[(int)$nextOpen->format('n')] . ' в';
    }

    return [
        'isOpen' => false,
        'text' => 'закрыто, откроется ' . $openingDay . ' ' . $nextOpen->format('H:i'),
    ];
}

// Находит магазин по адресу точки самовывоза (например, из имени доставки
// в sale.order.ajax) — сравнение по ключевому слову, а не по строке целиком,
// т.к. формат адреса у доставки и у магазина может немного отличаться.
function findShopByAddress(string $address): ?array
{
    $needle = mb_strtolower($address);
    foreach (getShopLocations() as $shop) {
        if (mb_strpos($needle, $shop['keyword']) !== false) {
            return $shop;
        }
    }
    return null;
}

// Телефоны для записи на СТО (автосервис) — отдельная пара номеров,
// озвученных для этой цели отдельно от общих отделов магазина.
function getAutoservicePhones(): array
{
    return [
        ['display' => '+7 (85557) 3-20-50 доб.4', 'tel' => '+78555732050,4'],
        ['display' => '+7 (987) 262-45-85',       'tel' => '+79872624585'],
    ];
}
