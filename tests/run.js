// Node tests for the frontend slot-logic mirror: node tests/run.js
'use strict';
const { validateConfig, slotsForDate, availableDates, enquiry, summaryText } =
  require('../src/assets/dist/preorder-slots.js');

const config = {
  currencySymbol: '$', slotMinutes: 30, leadTimeHours: 4, horizonDays: 14,
  capacityPerSlot: 4, pickupEnabled: true, deliveryEnabled: true,
  deliveryFee: 3.50, deliveryFreeOver: 30, minOrderAmount: 0,
  hours: {
    mon: { open: '08:00', close: '16:00' }, tue: { open: '08:00', close: '16:00' },
    wed: { open: '08:00', close: '16:00' }, thu: { open: '08:00', close: '16:00' },
    fri: { open: '08:00', close: '16:00' }, sat: { open: '08:00', close: '14:00' },
    sun: null
  },
  blackoutDates: ['2026-12-29']
};
// 2026-12-26 is a Saturday; 27 Sun (closed), 28 Mon, 29 Tue (blackout).
const now = '2026-12-26 06:00';

let failures = 0;
function check(name, cond) { console.log((cond ? 'PASS' : 'FAIL') + '  ' + name); if (!cond) failures++; }
function slotAt(day, start) { return day.slots.filter(s => s.start === start)[0] || null; }

check('config valid', validateConfig(config).length === 0);

const sat = slotsForDate(config, '2026-12-26', {}, now);
check('slot generation count (Sat 08:00-14:00, 30m)', sat.ok === true && sat.slots.length === 12);
check('first and last slot', sat.slots[0].label === '08:00–08:30' && sat.slots[11].label === '13:30–14:00');
check('lead-time cutoff: 09:30 too soon', slotAt(sat, '09:30').available === false &&
  slotAt(sat, '09:30').reason === 'lead-time');
check('lead-time boundary: 10:00 exactly is available', slotAt(sat, '10:00').available === true);

const sun = slotsForDate(config, '2026-12-27', {}, now);
check('closed day', sun.ok === true && sun.closed === true && sun.slots.length === 0);

const blackout = slotsForDate(config, '2026-12-29', {}, now);
check('blackout date', blackout.ok === true && blackout.blackout === true && blackout.slots.length === 0);

const booked = { '2026-12-28': { '10:00': 3, '10:30': 4, '11:00': 9 } };
const mon = slotsForDate(config, '2026-12-28', booked, now);
check('capacity partial: 3 booked leaves 1', slotAt(mon, '10:00').remaining === 1 &&
  slotAt(mon, '10:00').available === true);
check('capacity full: 4 booked leaves 0', slotAt(mon, '10:30').remaining === 0 &&
  slotAt(mon, '10:30').reason === 'full');
check('capacity overbooked clamps at 0', slotAt(mon, '11:00').remaining === 0 &&
  slotAt(mon, '11:00').available === false);
check('flat booked-count format accepted',
  slotAt(slotsForDate(config, '2026-12-28', { '2026-12-28 10:00': 2 }, now), '10:00').remaining === 2);

const latest = slotsForDate(config, '2027-01-09', {}, now);
check('horizon latest date allowed', latest.ok === true && latest.beyondHorizon === false);
const beyond = slotsForDate(config, '2027-01-10', {}, now);
check('horizon limit rejects later date', beyond.ok === false && beyond.beyondHorizon === true &&
  beyond.errors.join(' ').includes('latest available date is 2027-01-09'));

check('past date rejected', slotsForDate(config, '2026-12-25', {}, now).ok === false);
check('invalid calendar date rejected', slotsForDate(config, '2026-02-30', {}, now).ok === false);

const dates = availableDates(config, booked, now);
check('available dates cover horizon inclusive', dates.ok === true && dates.dates.length === 15 &&
  dates.dates[0].date === '2026-12-26' && dates.dates[14].date === '2027-01-09');
check('available dates flag closed Sunday', dates.dates[1].closed === true &&
  dates.dates[1].hasAvailability === false);
check('available dates count open slots', dates.dates[2].availableSlots === 14);

const hourly = slotsForDate({ ...config, slotMinutes: 60 }, '2026-12-28', {}, now);
check('60-minute slots', hourly.slots.length === 8 && hourly.slots[0].label === '08:00–09:00');

const input = {
  date: '2026-12-28', slotStart: '10:00', fulfilment: 'pickup',
  name: 'Sam Baker', phone: '07700 900123',
  orderNote: '1 sourdough, 6 croissants', orderAmount: 24,
  bookedCounts: booked, now
};
const r = enquiry(config, input);
check('pickup enquiry ok', r.ok === true && r.deliveryFee === 0 && r.total === 24);
check('reference code format', r.referenceCode === 'PS-20261228-1000-P');
check('enquiry reports remaining spots', r.remaining === 1);

const delivery = enquiry(config, { ...input, fulfilment: 'delivery' });
check('delivery fee charged under threshold', delivery.ok === true && delivery.deliveryFee === 3.50 &&
  delivery.total === 27.50 && delivery.referenceCode === 'PS-20261228-1000-D');
check('delivery free at threshold boundary',
  enquiry(config, { ...input, fulfilment: 'delivery', orderAmount: 30 }).deliveryFee === 0);
check('delivery fee just under threshold',
  enquiry(config, { ...input, fulfilment: 'delivery', orderAmount: 29.99 }).deliveryFee === 3.50);

const minConfig = { ...config, minOrderAmount: 15 };
check('minimum order enforced', enquiry(minConfig, { ...input, orderAmount: 10 }).ok === false &&
  enquiry(minConfig, { ...input, orderAmount: 10 }).errors.join(' ').includes('Minimum order is $15.00'));
check('minimum order requires amount', enquiry(minConfig, { ...input, orderAmount: null }).ok === false);

check('full slot enquiry rejected', enquiry(config, { ...input, slotStart: '10:30' }).ok === false);
check('lead-time slot enquiry rejected',
  enquiry(config, { ...input, date: '2026-12-26', slotStart: '09:30' }).ok === false);
check('closed day enquiry rejected', enquiry(config, { ...input, date: '2026-12-27' }).ok === false);
check('unknown slot rejected', enquiry(config, { ...input, slotStart: '10:15' }).ok === false);

const badContact = enquiry(config, { ...input, name: ' ', phone: '123' });
check('name and phone validated', badContact.ok === false &&
  badContact.errors.join(' ').includes('enter your name') &&
  badContact.errors.join(' ').includes('valid phone'));
check('disabled fulfilment rejected',
  enquiry({ ...config, deliveryEnabled: false }, { ...input, fulfilment: 'delivery' }).ok === false);

const summary = summaryText(config, { ...input, fulfilment: 'delivery' }, delivery);
check('summary has reference and slot', summary.includes('Preorder reference: PS-20261228-1000-D') &&
  summary.includes('Delivery: 2026-12-28 at 10:00–10:30'));
check('summary has fee and total', summary.includes('Delivery fee: $3.50') &&
  summary.includes('Estimated total: $27.50'));

// --- invalid settings ---
check('capacity below 1 rejected', validateConfig({ ...config, capacityPerSlot: 0 }).length > 0);
check('negative lead time rejected',
  validateConfig({ ...config, leadTimeHours: -1 }).join(' ').includes('Lead time cannot be negative'));
check('slot length not dividing window rejected',
  validateConfig({ ...config, slotMinutes: 45 }).join(' ').includes('does not divide'));
check('close before open rejected', validateConfig({ ...config,
  hours: { ...config.hours, mon: { open: '16:00', close: '08:00' } } })
  .join(' ').includes('must be after opening time'));
check('unknown weekday rejected', validateConfig({ ...config,
  hours: { monday: { open: '08:00', close: '16:00' } } }).join(' ').includes('Unknown weekday'));
check('no open days rejected', validateConfig({ ...config,
  hours: { mon: null, sun: null } }).join(' ').includes('at least one open day'));
check('invalid blackout date rejected',
  validateConfig({ ...config, blackoutDates: ['29-12-2026'] }).join(' ').includes('not a YYYY-MM-DD date'));
check('neither fulfilment rejected', validateConfig({ ...config,
  pickupEnabled: false, deliveryEnabled: false }).join(' ').includes('Enable pickup, delivery, or both'));
const badDay = slotsForDate({ ...config, capacityPerSlot: 0 }, '2026-12-28', {}, now);
check('invalid config yields no slots', badDay.ok === false && badDay.slots.length === 0);

console.log(failures === 0 ? '\nAll tests passed.' : '\n' + failures + ' test(s) failed.');
process.exit(failures === 0 ? 0 : 1);
