<?php
// Plain-PHP tests for the slot logic: php tests/run.php
require __DIR__ . '/../src/services/SlotPlanner.php';

use georgecstead\preorderslots\services\SlotPlanner;

$config = [
    'currencySymbol' => '$',
    'slotMinutes' => 30,
    'leadTimeHours' => 4,
    'horizonDays' => 14,
    'capacityPerSlot' => 4,
    'pickupEnabled' => true,
    'deliveryEnabled' => true,
    'deliveryFee' => 3.50,
    'deliveryFreeOver' => 30,
    'minOrderAmount' => 0,
    'hours' => [
        'mon' => ['open' => '08:00', 'close' => '16:00'],
        'tue' => ['open' => '08:00', 'close' => '16:00'],
        'wed' => ['open' => '08:00', 'close' => '16:00'],
        'thu' => ['open' => '08:00', 'close' => '16:00'],
        'fri' => ['open' => '08:00', 'close' => '16:00'],
        'sat' => ['open' => '08:00', 'close' => '14:00'],
        'sun' => null,
    ],
    'blackoutDates' => ['2026-12-29'],
];
// 2026-12-26 is a Saturday; 27 Sun (closed), 28 Mon, 29 Tue (blackout).
$now = '2026-12-26 06:00';

$failures = 0;
function check(string $name, bool $condition): void
{
    global $failures;
    echo ($condition ? 'PASS' : 'FAIL') . "  $name\n";
    if (!$condition) {
        $failures++;
    }
}
function slotAt(array $day, string $start): ?array
{
    foreach ($day['slots'] as $slot) {
        if ($slot['start'] === $start) {
            return $slot;
        }
    }
    return null;
}

check('config valid', SlotPlanner::validateConfig($config) === []);

$sat = SlotPlanner::slotsForDate($config, '2026-12-26', [], $now);
check('slot generation count (Sat 08:00-14:00, 30m)', $sat['ok'] === true && count($sat['slots']) === 12);
check('first and last slot', $sat['slots'][0]['label'] === '08:00–08:30'
    && $sat['slots'][11]['label'] === '13:30–14:00');
check('lead-time cutoff: 09:30 too soon', slotAt($sat, '09:30')['available'] === false
    && slotAt($sat, '09:30')['reason'] === 'lead-time');
check('lead-time boundary: 10:00 exactly is available', slotAt($sat, '10:00')['available'] === true);

$sun = SlotPlanner::slotsForDate($config, '2026-12-27', [], $now);
check('closed day', $sun['ok'] === true && $sun['closed'] === true && $sun['slots'] === []);

$blackout = SlotPlanner::slotsForDate($config, '2026-12-29', [], $now);
check('blackout date', $blackout['ok'] === true && $blackout['blackout'] === true && $blackout['slots'] === []);

$booked = ['2026-12-28' => ['10:00' => 3, '10:30' => 4, '11:00' => 9]];
$mon = SlotPlanner::slotsForDate($config, '2026-12-28', $booked, $now);
check('capacity partial: 3 booked leaves 1', slotAt($mon, '10:00')['remaining'] === 1
    && slotAt($mon, '10:00')['available'] === true);
check('capacity full: 4 booked leaves 0', slotAt($mon, '10:30')['remaining'] === 0
    && slotAt($mon, '10:30')['reason'] === 'full');
check('capacity overbooked clamps at 0', slotAt($mon, '11:00')['remaining'] === 0
    && slotAt($mon, '11:00')['available'] === false);
$flat = SlotPlanner::slotsForDate($config, '2026-12-28', ['2026-12-28 10:00' => 2], $now);
check('flat booked-count format accepted', slotAt($flat, '10:00')['remaining'] === 2);

$latest = SlotPlanner::slotsForDate($config, '2027-01-09', [], $now);
check('horizon latest date allowed', $latest['ok'] === true && $latest['beyondHorizon'] === false);
$beyond = SlotPlanner::slotsForDate($config, '2027-01-10', [], $now);
check('horizon limit rejects later date', $beyond['ok'] === false && $beyond['beyondHorizon'] === true
    && str_contains(implode(' ', $beyond['errors']), 'latest available date is 2027-01-09'));

$past = SlotPlanner::slotsForDate($config, '2026-12-25', [], $now);
check('past date rejected', $past['ok'] === false && str_contains(implode(' ', $past['errors']), 'in the past'));
$invalid = SlotPlanner::slotsForDate($config, '2026-02-30', [], $now);
check('invalid calendar date rejected', $invalid['ok'] === false);

$dates = SlotPlanner::availableDates($config, $booked, $now);
check('available dates cover horizon inclusive', $dates['ok'] === true && count($dates['dates']) === 15
    && $dates['dates'][0]['date'] === '2026-12-26' && $dates['dates'][14]['date'] === '2027-01-09');
check('available dates flag closed Sunday', $dates['dates'][1]['closed'] === true
    && $dates['dates'][1]['hasAvailability'] === false);
check('available dates count open slots', $dates['dates'][2]['availableSlots'] === 14);

$hourly = SlotPlanner::slotsForDate(array_merge($config, ['slotMinutes' => 60]), '2026-12-28', [], $now);
check('60-minute slots', count($hourly['slots']) === 8 && $hourly['slots'][0]['label'] === '08:00–09:00');

$enquiry = [
    'date' => '2026-12-28', 'slotStart' => '10:00', 'fulfilment' => 'pickup',
    'name' => 'Sam Baker', 'phone' => '07700 900123',
    'orderNote' => '1 sourdough, 6 croissants', 'orderAmount' => 24,
    'bookedCounts' => $booked, 'now' => $now,
];
$r = SlotPlanner::enquiry($config, $enquiry);
check('pickup enquiry ok', $r['ok'] === true && $r['deliveryFee'] === 0.0 && $r['total'] === 24.0);
check('reference code format', $r['referenceCode'] === 'PS-20261228-1000-P');
check('enquiry reports remaining spots', $r['remaining'] === 1);

$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['fulfilment' => 'delivery']));
check('delivery fee charged under threshold', $r['ok'] === true && $r['deliveryFee'] === 3.50
    && $r['total'] === 27.50 && $r['referenceCode'] === 'PS-20261228-1000-D');
$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['fulfilment' => 'delivery', 'orderAmount' => 30]));
check('delivery free at threshold boundary', $r['deliveryFee'] === 0.0 && $r['total'] === 30.0);
$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['fulfilment' => 'delivery', 'orderAmount' => 29.99]));
check('delivery fee just under threshold', $r['deliveryFee'] === 3.50);

$minConfig = array_merge($config, ['minOrderAmount' => 15]);
$r = SlotPlanner::enquiry($minConfig, array_merge($enquiry, ['orderAmount' => 10]));
check('minimum order enforced', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'Minimum order is $15.00'));
$r = SlotPlanner::enquiry($minConfig, array_merge($enquiry, ['orderAmount' => null]));
check('minimum order requires amount', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'enter your order amount'));

$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['slotStart' => '10:30']));
check('full slot enquiry rejected', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'fully booked'));
$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['date' => '2026-12-26', 'slotStart' => '09:30']));
check('lead-time slot enquiry rejected', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), '4 hours notice'));
$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['date' => '2026-12-27']));
check('closed day enquiry rejected', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'Closed on Sun'));
$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['slotStart' => '10:15']));
check('unknown slot rejected', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'choose a time slot'));

$r = SlotPlanner::enquiry($config, array_merge($enquiry, ['name' => ' ', 'phone' => '123']));
check('name and phone validated', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'enter your name')
    && str_contains(implode(' ', $r['errors']), 'valid phone'));
$pickupOnly = array_merge($config, ['deliveryEnabled' => false]);
$r = SlotPlanner::enquiry($pickupOnly, array_merge($enquiry, ['fulfilment' => 'delivery']));
check('disabled fulfilment rejected', $r['ok'] === false
    && str_contains(implode(' ', $r['errors']), 'Delivery is not available'));

$summary = SlotPlanner::summaryText($config, array_merge($enquiry, ['fulfilment' => 'delivery']),
    SlotPlanner::enquiry($config, array_merge($enquiry, ['fulfilment' => 'delivery'])));
check('summary has reference and slot', str_contains($summary, 'Preorder reference: PS-20261228-1000-D')
    && str_contains($summary, 'Delivery: 2026-12-28 at 10:00–10:30'));
check('summary has fee and total', str_contains($summary, 'Delivery fee: $3.50')
    && str_contains($summary, 'Estimated total: $27.50'));

// --- invalid settings ---
check('capacity below 1 rejected', SlotPlanner::validateConfig(
    array_merge($config, ['capacityPerSlot' => 0])) !== []);
check('negative lead time rejected', str_contains(implode(' ', SlotPlanner::validateConfig(
    array_merge($config, ['leadTimeHours' => -1]))), 'Lead time cannot be negative'));
check('slot length not dividing window rejected', str_contains(implode(' ', SlotPlanner::validateConfig(
    array_merge($config, ['slotMinutes' => 45]))), 'does not divide'));
$badHours = $config;
$badHours['hours']['mon'] = ['open' => '16:00', 'close' => '08:00'];
check('close before open rejected', str_contains(implode(' ', SlotPlanner::validateConfig($badHours)),
    'must be after opening time'));
$badHours = $config;
$badHours['hours'] = ['monday' => ['open' => '08:00', 'close' => '16:00']];
check('unknown weekday rejected', str_contains(implode(' ', SlotPlanner::validateConfig($badHours)),
    'Unknown weekday'));
$badHours = $config;
$badHours['hours'] = ['mon' => null, 'sun' => null];
check('no open days rejected', str_contains(implode(' ', SlotPlanner::validateConfig($badHours)),
    'at least one open day'));
check('invalid blackout date rejected', str_contains(implode(' ', SlotPlanner::validateConfig(
    array_merge($config, ['blackoutDates' => ['29-12-2026']]))), 'not a YYYY-MM-DD date'));
check('neither fulfilment rejected', str_contains(implode(' ', SlotPlanner::validateConfig(
    array_merge($config, ['pickupEnabled' => false, 'deliveryEnabled' => false]))),
    'Enable pickup, delivery, or both'));
$badDay = SlotPlanner::slotsForDate(array_merge($config, ['capacityPerSlot' => 0]), '2026-12-28', [], $now);
check('invalid config yields no slots', $badDay['ok'] === false && $badDay['slots'] === []);

echo $failures === 0 ? "\nAll tests passed.\n" : "\n$failures test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
