<?php

namespace georgecstead\preorderslots\services;

/**
 * Pure slot logic for Preorder Slots.
 *
 * Deliberately free of Craft dependencies so it can be unit-tested with a
 * plain PHP binary (see tests/run.php) and mirrored by the frontend JS.
 * No visitor data is stored anywhere: already-booked counts per slot are
 * supplied by the template/config, e.g.
 *   ['2026-12-27' => ['08:00' => 2, '08:30' => 4]]
 * (a flat ['2026-12-27 08:00' => 2] map is also accepted).
 */
class SlotPlanner
{
    private const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    private const WEEKDAY_LABELS = [
        'mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu',
        'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun',
    ];

    /**
     * Validate a config array. Returns a list of error messages (empty =
     * valid). Also used by the settings model on save, so a bad settings
     * edit is rejected in the control panel instead of breaking the widget.
     *
     * Config: {
     *     currencySymbol: string, slotMinutes: int, leadTimeHours: float,
     *     horizonDays: int, capacityPerSlot: int,
     *     pickupEnabled: bool, deliveryEnabled: bool,
     *     deliveryFee: float, deliveryFreeOver: float (0 = never free),
     *     minOrderAmount: float (0 = no minimum),
     *     hours: {mon..sun: {open: 'HH:MM', close: 'HH:MM'}|null},
     *     blackoutDates: list of 'YYYY-MM-DD'
     * }
     *
     * @return list<string>
     */
    public static function validateConfig(array $config): array
    {
        $errors = [];

        $slotMinutes = $config['slotMinutes'] ?? null;
        if (!is_numeric($slotMinutes) || (float)$slotMinutes !== floor((float)$slotMinutes)
            || (int)$slotMinutes < 5 || (int)$slotMinutes > 480) {
            $errors[] = 'Slot length must be a whole number of minutes between 5 and 480.';
            $slotMinutes = null;
        } else {
            $slotMinutes = (int)$slotMinutes;
        }

        if (!is_numeric($config['leadTimeHours'] ?? null) || (float)$config['leadTimeHours'] < 0) {
            $errors[] = 'Lead time cannot be negative.';
        }
        if (!is_numeric($config['horizonDays'] ?? null) || (int)$config['horizonDays'] < 1) {
            $errors[] = 'Booking horizon must be at least 1 day.';
        }
        if (!is_numeric($config['capacityPerSlot'] ?? null) || (int)$config['capacityPerSlot'] < 1) {
            $errors[] = 'Capacity per slot must be at least 1.';
        }
        if ((float)($config['deliveryFee'] ?? 0) < 0) {
            $errors[] = 'Delivery fee cannot be negative.';
        }
        if ((float)($config['deliveryFreeOver'] ?? 0) < 0) {
            $errors[] = 'Free-delivery threshold cannot be negative.';
        }
        if ((float)($config['minOrderAmount'] ?? 0) < 0) {
            $errors[] = 'Minimum order amount cannot be negative.';
        }
        if (empty($config['pickupEnabled']) && empty($config['deliveryEnabled'])) {
            $errors[] = 'Enable pickup, delivery, or both.';
        }

        $hours = $config['hours'] ?? null;
        if (!is_array($hours)) {
            $errors[] = 'Opening hours must be a JSON object keyed by weekday (mon, tue, wed, thu, fri, sat, sun).';
        } else {
            $openDays = 0;
            foreach ($hours as $day => $window) {
                if (!in_array($day, self::WEEKDAYS, true)) {
                    $errors[] = sprintf(
                        'Unknown weekday "%s" in opening hours. Use mon, tue, wed, thu, fri, sat, sun.',
                        (string)$day
                    );
                    continue;
                }
                if ($window === null) {
                    continue;
                }
                $label = self::WEEKDAY_LABELS[$day];
                if (!is_array($window)
                    || self::parseTime($window['open'] ?? null, false) === null
                    || self::parseTime($window['close'] ?? null, true) === null) {
                    $errors[] = sprintf(
                        'Opening hours for %s must be {"open":"08:00","close":"16:00"} or null for closed.',
                        $label
                    );
                    continue;
                }
                $open = self::parseTime($window['open'], false);
                $close = self::parseTime($window['close'], true);
                if ($close <= $open) {
                    $errors[] = sprintf('Closing time for %s must be after opening time.', $label);
                    continue;
                }
                $openDays++;
                if ($slotMinutes !== null) {
                    $windowMinutes = $close - $open;
                    if ($windowMinutes < $slotMinutes) {
                        $errors[] = sprintf('Opening window for %s is shorter than one slot.', $label);
                    } elseif ($windowMinutes % $slotMinutes !== 0) {
                        $errors[] = sprintf(
                            'Slot length does not divide the %s opening window evenly. Adjust the slot length or hours.',
                            $label
                        );
                    }
                }
            }
            if ($openDays === 0 && $errors === []) {
                $errors[] = 'Opening hours need at least one open day.';
            }
        }

        foreach ($config['blackoutDates'] ?? [] as $date) {
            if (self::parseDate((string)$date) === null) {
                $errors[] = sprintf('Blackout date "%s" is not a YYYY-MM-DD date.', (string)$date);
            }
        }

        return $errors;
    }

    /**
     * Slots for one date.
     *
     * @param array $bookedCounts nested ['YYYY-MM-DD' => ['HH:MM' => int]]
     *                            or flat ['YYYY-MM-DD HH:MM' => int]
     * @param string $now 'YYYY-MM-DD HH:MM' (injected for testability)
     * @return array{ok: bool, errors: list<string>, date: string,
     *               weekday: string|null, weekdayLabel: string|null,
     *               closed: bool, blackout: bool, beyondHorizon: bool,
     *               message: string|null,
     *               slots: list<array{start: string, end: string, label: string,
     *                   capacity: int, booked: int, remaining: int,
     *                   available: bool, reason: string|null}>}
     */
    public static function slotsForDate(array $config, string $date, array $bookedCounts = [], string $now = ''): array
    {
        $result = [
            'ok' => false,
            'errors' => [],
            'date' => $date,
            'weekday' => null,
            'weekdayLabel' => null,
            'closed' => false,
            'blackout' => false,
            'beyondHorizon' => false,
            'message' => null,
            'slots' => [],
        ];

        $timestamp = self::parseDate($date);
        if ($timestamp === null) {
            $result['errors'][] = 'Please choose a valid date (YYYY-MM-DD).';
            return $result;
        }
        $weekday = strtolower(gmdate('D', $timestamp));
        $result['weekday'] = $weekday;
        $result['weekdayLabel'] = self::WEEKDAY_LABELS[$weekday];

        $configErrors = self::validateConfig($config);
        if ($configErrors !== []) {
            $result['errors'] = $configErrors;
            return $result;
        }

        $nowMinutes = self::parseNow($now);
        $today = gmdate('Y-m-d', (int)floor($nowMinutes / 1440) * 86400);
        if ($date < $today) {
            $result['errors'][] = 'That date is in the past. Please choose another date.';
            return $result;
        }
        $horizonDays = (int)$config['horizonDays'];
        $latest = self::addDays($today, $horizonDays);
        if ($date > $latest) {
            $result['beyondHorizon'] = true;
            $result['errors'][] = sprintf(
                'Preorders open %d days ahead. The latest available date is %s.',
                $horizonDays,
                $latest
            );
            return $result;
        }

        if (in_array($date, $config['blackoutDates'] ?? [], true)) {
            $result['ok'] = true;
            $result['blackout'] = true;
            $result['message'] = 'We are closed for preorders on that date. Please choose another date.';
            return $result;
        }

        $window = $config['hours'][$weekday] ?? null;
        if ($window === null) {
            $result['ok'] = true;
            $result['closed'] = true;
            $result['message'] = 'Closed on ' . $result['weekdayLabel'] . '. Please choose another date.';
            return $result;
        }

        $slotMinutes = (int)$config['slotMinutes'];
        $capacity = (int)$config['capacityPerSlot'];
        $open = self::parseTime($window['open'], false);
        $close = self::parseTime($window['close'], true);
        $cutoffMinutes = $nowMinutes + (float)$config['leadTimeHours'] * 60;
        $dateMinutes = intdiv($timestamp, 60);

        $slots = [];
        for ($start = $open; $start + $slotMinutes <= $close; $start += $slotMinutes) {
            $startLabel = self::formatTime($start);
            $endLabel = self::formatTime($start + $slotMinutes);
            $booked = self::bookedCount($bookedCounts, $date, $startLabel);
            $remaining = max(0, $capacity - $booked);
            $reason = null;
            if ($dateMinutes + $start < $cutoffMinutes - 1e-9) {
                $reason = 'lead-time';
            } elseif ($remaining < 1) {
                $reason = 'full';
            }
            $slots[] = [
                'start' => $startLabel,
                'end' => $endLabel,
                'label' => $startLabel . '–' . $endLabel,
                'capacity' => $capacity,
                'booked' => $booked,
                'remaining' => $remaining,
                'available' => $reason === null,
                'reason' => $reason,
            ];
        }

        $result['ok'] = true;
        $result['slots'] = $slots;
        return $result;
    }

    /**
     * Bookable dates from today through the horizon (inclusive), for a
     * date picker.
     *
     * @return array{ok: bool, errors: list<string>, dates: list<array{
     *     date: string, weekday: string, weekdayLabel: string, closed: bool,
     *     blackout: bool, totalSlots: int, availableSlots: int,
     *     hasAvailability: bool}>}
     */
    public static function availableDates(array $config, array $bookedCounts = [], string $now = ''): array
    {
        $configErrors = self::validateConfig($config);
        if ($configErrors !== []) {
            return ['ok' => false, 'errors' => $configErrors, 'dates' => []];
        }
        $nowMinutes = self::parseNow($now);
        $today = gmdate('Y-m-d', (int)floor($nowMinutes / 1440) * 86400);
        $dates = [];
        for ($offset = 0; $offset <= (int)$config['horizonDays']; $offset++) {
            $date = self::addDays($today, $offset);
            $day = self::slotsForDate($config, $date, $bookedCounts, $now);
            $available = 0;
            foreach ($day['slots'] as $slot) {
                if ($slot['available']) {
                    $available++;
                }
            }
            $dates[] = [
                'date' => $date,
                'weekday' => $day['weekday'],
                'weekdayLabel' => $day['weekdayLabel'],
                'closed' => $day['closed'],
                'blackout' => $day['blackout'],
                'totalSlots' => count($day['slots']),
                'availableSlots' => $available,
                'hasAvailability' => $available > 0,
            ];
        }
        return ['ok' => true, 'errors' => [], 'dates' => $dates];
    }

    /**
     * Validate a preorder enquiry and price the delivery fee.
     *
     * @param array $input {date, slotStart: 'HH:MM', fulfilment:
     *     'pickup'|'delivery', name, phone, orderNote?, orderAmount?,
     *     bookedCounts?, now?}
     * @return array{ok: bool, errors: list<string>, date: string,
     *               slotStart: string|null, slotEnd: string|null,
     *               slotLabel: string|null, fulfilment: string,
     *               orderAmount: float|null, deliveryFee: float,
     *               total: float|null, remaining: int|null,
     *               referenceCode: string}
     */
    public static function enquiry(array $config, array $input): array
    {
        $errors = self::validateConfig($config);
        $symbol = (string)($config['currencySymbol'] ?? '$');
        $date = (string)($input['date'] ?? '');
        $slotStart = isset($input['slotStart']) ? (string)$input['slotStart'] : null;
        $fulfilment = (string)($input['fulfilment'] ?? '');
        $now = (string)($input['now'] ?? '');
        $bookedCounts = is_array($input['bookedCounts'] ?? null) ? $input['bookedCounts'] : [];

        if (trim((string)($input['name'] ?? '')) === '') {
            $errors[] = 'Please enter your name.';
        }
        if (strlen(preg_replace('/[^0-9]/', '', (string)($input['phone'] ?? ''))) < 7) {
            $errors[] = 'Please enter a valid phone number.';
        }

        if ($fulfilment !== 'pickup' && $fulfilment !== 'delivery') {
            $errors[] = 'Please choose pickup or delivery.';
        } elseif ($fulfilment === 'pickup' && empty($config['pickupEnabled'])) {
            $errors[] = 'Pickup is not available. Please choose delivery.';
        } elseif ($fulfilment === 'delivery' && empty($config['deliveryEnabled'])) {
            $errors[] = 'Delivery is not available. Please choose pickup.';
        }

        $orderAmount = null;
        $rawAmount = $input['orderAmount'] ?? null;
        $minOrder = max(0.0, (float)($config['minOrderAmount'] ?? 0));
        if ($rawAmount === null || $rawAmount === '') {
            if ($minOrder > 0) {
                $errors[] = 'Please enter your order amount.';
            }
        } elseif (!is_numeric($rawAmount) || (float)$rawAmount < 0) {
            $errors[] = 'Order amount cannot be negative.';
        } else {
            $orderAmount = round((float)$rawAmount, 2);
            if ($minOrder > 0 && $orderAmount < $minOrder) {
                $errors[] = sprintf(
                    'Minimum order is %s%s. Please add a little more to your order.',
                    $symbol,
                    number_format($minOrder, 2)
                );
            }
        }

        $slot = null;
        if ($errors === [] || self::validateConfig($config) === []) {
            $day = self::slotsForDate($config, $date, $bookedCounts, $now);
            foreach ($day['errors'] as $error) {
                $errors[] = $error;
            }
            if ($day['closed'] || $day['blackout']) {
                $errors[] = $day['message'];
            } elseif ($day['ok']) {
                foreach ($day['slots'] as $candidate) {
                    if ($candidate['start'] === $slotStart) {
                        $slot = $candidate;
                        break;
                    }
                }
                if ($slot === null) {
                    $errors[] = 'Please choose a time slot.';
                } elseif ($slot['reason'] === 'full') {
                    $errors[] = 'That time slot is fully booked. Please choose another slot.';
                } elseif ($slot['reason'] === 'lead-time') {
                    $errors[] = sprintf(
                        'That time slot is too soon. We need %s hours notice.',
                        self::trimNumber((float)$config['leadTimeHours'])
                    );
                }
            }
        }

        $deliveryFee = 0.0;
        if ($fulfilment === 'delivery') {
            $deliveryFee = round(max(0.0, (float)($config['deliveryFee'] ?? 0)), 2);
            $freeOver = max(0.0, (float)($config['deliveryFreeOver'] ?? 0));
            if ($freeOver > 0 && $orderAmount !== null && $orderAmount >= $freeOver) {
                $deliveryFee = 0.0;
            }
        }
        $total = $orderAmount !== null ? round($orderAmount + $deliveryFee, 2) : null;

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'date' => $date,
            'slotStart' => $slot['start'] ?? $slotStart,
            'slotEnd' => $slot['end'] ?? null,
            'slotLabel' => $slot['label'] ?? null,
            'fulfilment' => $fulfilment,
            'orderAmount' => $orderAmount,
            'deliveryFee' => $deliveryFee,
            'total' => $total,
            'remaining' => $slot['remaining'] ?? null,
            'referenceCode' => self::referenceCode($date, $slotStart, $fulfilment),
        ];
    }

    /**
     * Plain-text enquiry summary a visitor can send via WhatsApp or email.
     */
    public static function summaryText(array $config, array $input, array $result): string
    {
        $symbol = (string)($config['currencySymbol'] ?? '$');
        $money = static fn(float $value): string => $symbol . number_format($value, 2);

        $parts = ['Hello, I would like to preorder please.'];
        $parts[] = 'Preorder reference: ' . $result['referenceCode'];
        $parts[] = ucfirst($result['fulfilment']) . ': ' . $result['date']
            . ' at ' . ($result['slotLabel'] ?? $result['slotStart']);
        $parts[] = 'Name: ' . trim((string)($input['name'] ?? ''));
        $parts[] = 'Phone: ' . trim((string)($input['phone'] ?? ''));
        if (trim((string)($input['orderNote'] ?? '')) !== '') {
            $parts[] = 'Order: ' . trim((string)$input['orderNote']);
        }
        if ($result['orderAmount'] !== null) {
            $parts[] = 'Order amount: ' . $money($result['orderAmount']);
        }
        if ($result['fulfilment'] === 'delivery') {
            $parts[] = 'Delivery fee: ' . ($result['deliveryFee'] > 0 ? $money($result['deliveryFee']) : 'Free');
        }
        if ($result['total'] !== null) {
            $parts[] = 'Estimated total: ' . $money($result['total']);
        }
        $parts[] = 'This is a preorder enquiry from your website. Please confirm availability.';

        return implode("\n", $parts);
    }

    /** Stable reference: PS-<date>-<slot start>-<P pickup|D delivery>. */
    private static function referenceCode(string $date, ?string $slotStart, string $fulfilment): string
    {
        $initial = $fulfilment === 'delivery' ? 'D' : ($fulfilment === 'pickup' ? 'P' : 'X');
        return sprintf(
            'PS-%s-%s-%s',
            str_replace('-', '', $date),
            str_replace(':', '', (string)$slotStart),
            $initial
        );
    }

    private static function bookedCount(array $bookedCounts, string $date, string $start): int
    {
        $value = $bookedCounts[$date][$start] ?? $bookedCounts[$date . ' ' . $start] ?? 0;
        return max(0, (int)$value);
    }

    /** 'HH:MM' -> minutes after midnight, or null. Close may be 24:00. */
    private static function parseTime(mixed $value, bool $allowMidnight): ?int
    {
        if (!is_string($value) || !preg_match('/^(\d{2}):(\d{2})$/', $value, $m)) {
            return null;
        }
        $hour = (int)$m[1];
        $minute = (int)$m[2];
        if ($minute > 59 || $hour > 24 || ($hour === 24 && ($minute !== 0 || !$allowMidnight))) {
            return null;
        }
        return $hour * 60 + $minute;
    }

    private static function formatTime(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** 'YYYY-MM-DD' -> UTC timestamp at midnight, or null if not a real date. */
    private static function parseDate(string $date): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return null;
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return null;
        }
        return gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** 'YYYY-MM-DD HH:MM' (or date only) -> minutes since epoch (UTC maths). */
    private static function parseNow(string $now): float
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', $now, $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $timestamp = gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
            return intdiv($timestamp, 60) + (int)($m[4] ?? 0) * 60 + (int)($m[5] ?? 0);
        }
        return time() / 60;
    }

    private static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', self::parseDate($date) + $days * 86400);
    }

    /** 4.50 -> "4.5", 4.00 -> "4" (mirrored in the frontend JS). */
    private static function trimNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
