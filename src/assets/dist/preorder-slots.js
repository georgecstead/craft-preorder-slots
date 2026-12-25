/* Preorder Slots widget. Mirrors SlotPlanner.php exactly; no network calls,
   no tracking. The enquiry leaves via the visitor's own WhatsApp/email app. */
(function () {
  'use strict';

  var WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
  var WEEKDAY_LABELS = { mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri', sat: 'Sat', sun: 'Sun' };

  function round2(n) {
    var sign = n < 0 ? -1 : 1;
    return sign * Math.round(Math.abs(n) * 100 + 1e-6) / 100;
  }
  function trimNumber(n) { return String(parseFloat(n.toFixed(2))); }
  function money(symbol, value) {
    var parts = value.toFixed(2).split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return symbol + parts.join('.');
  }
  function parseTime(value, allowMidnight) {
    if (typeof value !== 'string') return null;
    var m = value.match(/^(\d{2}):(\d{2})$/);
    if (!m) return null;
    var hour = +m[1], minute = +m[2];
    if (minute > 59 || hour > 24 || (hour === 24 && (minute !== 0 || !allowMidnight))) return null;
    return hour * 60 + minute;
  }
  function formatTime(minutes) {
    var h = Math.floor(minutes / 60), m = minutes % 60;
    return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
  }
  function parseDate(date) {
    var m = String(date).match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) return null;
    var ts = Date.UTC(+m[1], +m[2] - 1, +m[3]);
    var d = new Date(ts);
    if (d.getUTCFullYear() !== +m[1] || d.getUTCMonth() !== +m[2] - 1 || d.getUTCDate() !== +m[3]) return null;
    return ts;
  }
  function addDays(dateStr, days) {
    return new Date(parseDate(dateStr) + days * 86400000).toISOString().slice(0, 10);
  }
  function parseNow(now) {
    var m = String(now || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
    if (m && parseDate(m[1] + '-' + m[2] + '-' + m[3]) !== null) {
      return parseDate(m[1] + '-' + m[2] + '-' + m[3]) / 60000 + (+(m[4] || 0)) * 60 + (+(m[5] || 0));
    }
    return Date.now() / 60000;
  }
  function todayOf(nowMinutes) {
    return new Date(Math.floor(nowMinutes / 1440) * 86400000).toISOString().slice(0, 10);
  }
  function bookedCount(bookedCounts, date, start) {
    var value = 0;
    if (bookedCounts && bookedCounts[date] && bookedCounts[date][start] != null) value = bookedCounts[date][start];
    else if (bookedCounts && bookedCounts[date + ' ' + start] != null) value = bookedCounts[date + ' ' + start];
    return Math.max(0, parseInt(value, 10) || 0);
  }

  function validateConfig(config) {
    var errors = [];
    var slotMinutes = config.slotMinutes;
    if (slotMinutes == null || isNaN(+slotMinutes) || +slotMinutes !== Math.floor(+slotMinutes) ||
        +slotMinutes < 5 || +slotMinutes > 480) {
      errors.push('Slot length must be a whole number of minutes between 5 and 480.');
      slotMinutes = null;
    } else {
      slotMinutes = +slotMinutes;
    }
    if (config.leadTimeHours == null || isNaN(+config.leadTimeHours) || +config.leadTimeHours < 0) {
      errors.push('Lead time cannot be negative.');
    }
    if (config.horizonDays == null || isNaN(+config.horizonDays) || parseInt(config.horizonDays, 10) < 1) {
      errors.push('Booking horizon must be at least 1 day.');
    }
    if (config.capacityPerSlot == null || isNaN(+config.capacityPerSlot) || parseInt(config.capacityPerSlot, 10) < 1) {
      errors.push('Capacity per slot must be at least 1.');
    }
    if ((+config.deliveryFee || 0) < 0) errors.push('Delivery fee cannot be negative.');
    if ((+config.deliveryFreeOver || 0) < 0) errors.push('Free-delivery threshold cannot be negative.');
    if ((+config.minOrderAmount || 0) < 0) errors.push('Minimum order amount cannot be negative.');
    if (!config.pickupEnabled && !config.deliveryEnabled) errors.push('Enable pickup, delivery, or both.');

    var hours = config.hours;
    if (!hours || typeof hours !== 'object' || Array.isArray(hours)) {
      errors.push('Opening hours must be a JSON object keyed by weekday (mon, tue, wed, thu, fri, sat, sun).');
    } else {
      var openDays = 0;
      Object.keys(hours).forEach(function (day) {
        var window = hours[day];
        if (WEEKDAYS.indexOf(day) === -1) {
          errors.push('Unknown weekday "' + day + '" in opening hours. Use mon, tue, wed, thu, fri, sat, sun.');
          return;
        }
        if (window === null) return;
        var label = WEEKDAY_LABELS[day];
        if (!window || typeof window !== 'object' ||
            parseTime(window.open, false) === null || parseTime(window.close, true) === null) {
          errors.push('Opening hours for ' + label + ' must be {"open":"08:00","close":"16:00"} or null for closed.');
          return;
        }
        var open = parseTime(window.open, false);
        var close = parseTime(window.close, true);
        if (close <= open) {
          errors.push('Closing time for ' + label + ' must be after opening time.');
          return;
        }
        openDays++;
        if (slotMinutes !== null) {
          var windowMinutes = close - open;
          if (windowMinutes < slotMinutes) {
            errors.push('Opening window for ' + label + ' is shorter than one slot.');
          } else if (windowMinutes % slotMinutes !== 0) {
            errors.push('Slot length does not divide the ' + label + ' opening window evenly. Adjust the slot length or hours.');
          }
        }
      });
      if (openDays === 0 && errors.length === 0) errors.push('Opening hours need at least one open day.');
    }

    (config.blackoutDates || []).forEach(function (date) {
      if (parseDate(date) === null) errors.push('Blackout date "' + date + '" is not a YYYY-MM-DD date.');
    });
    return errors;
  }

  function slotsForDate(config, date, bookedCounts, now) {
    bookedCounts = bookedCounts || {};
    var result = {
      ok: false, errors: [], date: date, weekday: null, weekdayLabel: null,
      closed: false, blackout: false, beyondHorizon: false, message: null, slots: []
    };
    var timestamp = parseDate(date);
    if (timestamp === null) {
      result.errors.push('Please choose a valid date (YYYY-MM-DD).');
      return result;
    }
    var weekday = WEEKDAYS[(new Date(timestamp).getUTCDay() + 6) % 7];
    result.weekday = weekday;
    result.weekdayLabel = WEEKDAY_LABELS[weekday];

    var configErrors = validateConfig(config);
    if (configErrors.length) { result.errors = configErrors; return result; }

    var nowMinutes = parseNow(now);
    var today = todayOf(nowMinutes);
    if (date < today) {
      result.errors.push('That date is in the past. Please choose another date.');
      return result;
    }
    var horizonDays = parseInt(config.horizonDays, 10);
    var latest = addDays(today, horizonDays);
    if (date > latest) {
      result.beyondHorizon = true;
      result.errors.push('Preorders open ' + horizonDays + ' days ahead. The latest available date is ' + latest + '.');
      return result;
    }
    if ((config.blackoutDates || []).indexOf(date) !== -1) {
      result.ok = true;
      result.blackout = true;
      result.message = 'We are closed for preorders on that date. Please choose another date.';
      return result;
    }
    var window = config.hours[weekday];
    if (window == null) {
      result.ok = true;
      result.closed = true;
      result.message = 'Closed on ' + result.weekdayLabel + '. Please choose another date.';
      return result;
    }

    var slotMinutes = +config.slotMinutes;
    var capacity = parseInt(config.capacityPerSlot, 10);
    var open = parseTime(window.open, false);
    var close = parseTime(window.close, true);
    var cutoffMinutes = nowMinutes + (+config.leadTimeHours) * 60;
    var dateMinutes = timestamp / 60000;

    for (var start = open; start + slotMinutes <= close; start += slotMinutes) {
      var startLabel = formatTime(start);
      var endLabel = formatTime(start + slotMinutes);
      var booked = bookedCount(bookedCounts, date, startLabel);
      var remaining = Math.max(0, capacity - booked);
      var reason = null;
      if (dateMinutes + start < cutoffMinutes - 1e-9) reason = 'lead-time';
      else if (remaining < 1) reason = 'full';
      result.slots.push({
        start: startLabel, end: endLabel, label: startLabel + '–' + endLabel,
        capacity: capacity, booked: booked, remaining: remaining,
        available: reason === null, reason: reason
      });
    }
    result.ok = true;
    return result;
  }

  function availableDates(config, bookedCounts, now) {
    bookedCounts = bookedCounts || {};
    var configErrors = validateConfig(config);
    if (configErrors.length) return { ok: false, errors: configErrors, dates: [] };
    var today = todayOf(parseNow(now));
    var dates = [];
    for (var offset = 0; offset <= parseInt(config.horizonDays, 10); offset++) {
      var date = addDays(today, offset);
      var day = slotsForDate(config, date, bookedCounts, now);
      var available = day.slots.filter(function (s) { return s.available; }).length;
      dates.push({
        date: date, weekday: day.weekday, weekdayLabel: day.weekdayLabel,
        closed: day.closed, blackout: day.blackout,
        totalSlots: day.slots.length, availableSlots: available,
        hasAvailability: available > 0
      });
    }
    return { ok: true, errors: [], dates: dates };
  }

  function referenceCode(date, slotStart, fulfilment) {
    var initial = fulfilment === 'delivery' ? 'D' : (fulfilment === 'pickup' ? 'P' : 'X');
    return 'PS-' + String(date).replace(/-/g, '') + '-' +
      String(slotStart || '').replace(/:/g, '') + '-' + initial;
  }

  function enquiry(config, input) {
    var errors = validateConfig(config);
    var symbol = config.currencySymbol || '$';
    var date = input.date || '';
    var slotStart = input.slotStart != null ? String(input.slotStart) : null;
    var fulfilment = input.fulfilment || '';
    var bookedCounts = input.bookedCounts || {};

    if (!String(input.name || '').trim()) errors.push('Please enter your name.');
    if (String(input.phone || '').replace(/[^0-9]/g, '').length < 7) {
      errors.push('Please enter a valid phone number.');
    }
    if (fulfilment !== 'pickup' && fulfilment !== 'delivery') {
      errors.push('Please choose pickup or delivery.');
    } else if (fulfilment === 'pickup' && !config.pickupEnabled) {
      errors.push('Pickup is not available. Please choose delivery.');
    } else if (fulfilment === 'delivery' && !config.deliveryEnabled) {
      errors.push('Delivery is not available. Please choose pickup.');
    }

    var orderAmount = null;
    var minOrder = Math.max(0, +config.minOrderAmount || 0);
    if (input.orderAmount == null || input.orderAmount === '') {
      if (minOrder > 0) errors.push('Please enter your order amount.');
    } else if (isNaN(+input.orderAmount) || +input.orderAmount < 0) {
      errors.push('Order amount cannot be negative.');
    } else {
      orderAmount = round2(+input.orderAmount);
      if (minOrder > 0 && orderAmount < minOrder) {
        errors.push('Minimum order is ' + money(symbol, minOrder) + '. Please add a little more to your order.');
      }
    }

    var slot = null;
    if (validateConfig(config).length === 0) {
      var day = slotsForDate(config, date, bookedCounts, input.now);
      day.errors.forEach(function (e) { errors.push(e); });
      if (day.closed || day.blackout) {
        errors.push(day.message);
      } else if (day.ok) {
        day.slots.forEach(function (candidate) {
          if (candidate.start === slotStart) slot = candidate;
        });
        if (!slot) errors.push('Please choose a time slot.');
        else if (slot.reason === 'full') errors.push('That time slot is fully booked. Please choose another slot.');
        else if (slot.reason === 'lead-time') {
          errors.push('That time slot is too soon. We need ' + trimNumber(+config.leadTimeHours) + ' hours notice.');
        }
      }
    }

    var deliveryFee = 0;
    if (fulfilment === 'delivery') {
      deliveryFee = round2(Math.max(0, +config.deliveryFee || 0));
      var freeOver = Math.max(0, +config.deliveryFreeOver || 0);
      if (freeOver > 0 && orderAmount !== null && orderAmount >= freeOver) deliveryFee = 0;
    }

    return {
      ok: errors.length === 0, errors: errors, date: date,
      slotStart: slot ? slot.start : slotStart,
      slotEnd: slot ? slot.end : null,
      slotLabel: slot ? slot.label : null,
      fulfilment: fulfilment, orderAmount: orderAmount,
      deliveryFee: deliveryFee,
      total: orderAmount !== null ? round2(orderAmount + deliveryFee) : null,
      remaining: slot ? slot.remaining : null,
      referenceCode: referenceCode(date, slotStart, fulfilment)
    };
  }

  function summaryText(config, input, result) {
    var symbol = config.currencySymbol || '$';
    var parts = ['Hello, I would like to preorder please.'];
    parts.push('Preorder reference: ' + result.referenceCode);
    parts.push((result.fulfilment.charAt(0).toUpperCase() + result.fulfilment.slice(1)) +
      ': ' + result.date + ' at ' + (result.slotLabel || result.slotStart));
    parts.push('Name: ' + String(input.name || '').trim());
    parts.push('Phone: ' + String(input.phone || '').trim());
    if (String(input.orderNote || '').trim()) parts.push('Order: ' + String(input.orderNote).trim());
    if (result.orderAmount !== null) parts.push('Order amount: ' + money(symbol, result.orderAmount));
    if (result.fulfilment === 'delivery') {
      parts.push('Delivery fee: ' + (result.deliveryFee > 0 ? money(symbol, result.deliveryFee) : 'Free'));
    }
    if (result.total !== null) parts.push('Estimated total: ' + money(symbol, result.total));
    parts.push('This is a preorder enquiry from your website. Please confirm availability.');
    return parts.join('\n');
  }

  function init(root) {
    var config = JSON.parse(root.getAttribute('data-ps-config'));
    var bookedCounts = JSON.parse(root.getAttribute('data-ps-booked') || '{}');
    var now = root.getAttribute('data-ps-now');
    var form = root.querySelector('form');
    var dateSelect = form.querySelector('[name="date"]');
    var slotSelect = form.querySelector('[name="slotStart"]');
    var out = root.querySelector('.ps-result');
    var errorsBox = root.querySelector('.ps-errors');
    var whatsappBtn = root.querySelector('.ps-whatsapp');
    var emailBtn = root.querySelector('.ps-email');

    var dates = availableDates(config, bookedCounts, now);
    dates.dates.forEach(function (d) {
      var option = document.createElement('option');
      option.value = d.date;
      option.textContent = d.weekdayLabel + ' ' + d.date +
        (d.closed ? ' — closed' : d.blackout ? ' — unavailable' :
          d.hasAvailability ? ' — ' + d.availableSlots + ' slots' : ' — fully booked');
      option.disabled = !d.hasAvailability;
      dateSelect.appendChild(option);
    });
    var firstAvailable = dates.dates.filter(function (d) { return d.hasAvailability; })[0];
    if (firstAvailable) dateSelect.value = firstAvailable.date;

    function populateSlots() {
      var previous = slotSelect.value;
      slotSelect.innerHTML = '';
      var day = slotsForDate(config, dateSelect.value, bookedCounts, now);
      if (!day.slots.length) {
        var option = document.createElement('option');
        option.value = '';
        option.textContent = day.message || 'No slots available';
        slotSelect.appendChild(option);
        return;
      }
      day.slots.forEach(function (slot) {
        var option = document.createElement('option');
        option.value = slot.start;
        option.disabled = !slot.available;
        option.textContent = slot.label + (slot.available
          ? ' — ' + slot.remaining + (slot.remaining === 1 ? ' spot' : ' spots') + ' left'
          : slot.reason === 'full' ? ' — fully booked' : ' — too soon');
        slotSelect.appendChild(option);
      });
      var keep = day.slots.filter(function (s) { return s.start === previous && s.available; })[0];
      var first = day.slots.filter(function (s) { return s.available; })[0];
      slotSelect.value = keep ? keep.start : (first ? first.start : '');
    }

    function fieldValue(name) {
      var el = form.querySelector('[name="' + name + '"]');
      return el ? el.value : '';
    }

    function readInput() {
      var checked = form.querySelector('input[name="fulfilment"]:checked');
      var amount = fieldValue('orderAmount');
      return {
        date: dateSelect.value,
        slotStart: slotSelect.value || null,
        fulfilment: checked ? checked.value : '',
        name: fieldValue('name'),
        phone: fieldValue('phone'),
        orderNote: fieldValue('orderNote'),
        orderAmount: amount === '' ? null : parseFloat(amount),
        bookedCounts: bookedCounts,
        now: now
      };
    }

    function render() {
      var input = readInput();
      var result = enquiry(config, input);
      errorsBox.innerHTML = result.errors.map(function (e) { return '<p role="alert">' + e + '</p>'; }).join('');
      var html = '<ul class="ps-lines">';
      if (result.slotLabel) {
        html += '<li><span>' + (result.fulfilment === 'delivery' ? 'Delivery' : 'Pickup') +
          '</span><strong>' + result.date + ' ' + result.slotLabel + '</strong></li>';
      }
      if (result.orderAmount !== null) {
        html += '<li><span>Order amount</span><strong>' + money(config.currencySymbol, result.orderAmount) + '</strong></li>';
      }
      if (result.fulfilment === 'delivery') {
        html += '<li><span>Delivery fee</span><strong>' +
          (result.deliveryFee > 0 ? money(config.currencySymbol, result.deliveryFee) : 'Free') + '</strong></li>';
      }
      if (result.total !== null) {
        html += '<li class="ps-total"><span>Estimated total</span><strong>' +
          money(config.currencySymbol, result.total) + '</strong></li>';
      }
      html += '</ul>';
      html += '<p class="ps-reference"><small>Preorder reference: ' + result.referenceCode + '</small></p>';
      out.innerHTML = html;

      var text = encodeURIComponent(summaryText(config, input, result));
      if (whatsappBtn) {
        whatsappBtn.href = 'https://wa.me/' + config.whatsappNumber + '?text=' + text;
        whatsappBtn.classList.toggle('ps-disabled', !result.ok);
        whatsappBtn.setAttribute('aria-disabled', String(!result.ok));
      }
      if (emailBtn) {
        emailBtn.href = 'mailto:' + config.contactEmail + '?subject=' +
          encodeURIComponent('Preorder enquiry ' + result.referenceCode) + '&body=' + text;
        emailBtn.classList.toggle('ps-disabled', !result.ok);
        emailBtn.setAttribute('aria-disabled', String(!result.ok));
      }
    }

    dateSelect.addEventListener('change', function () { populateSlots(); render(); });
    form.addEventListener('input', render);
    form.addEventListener('submit', function (e) { e.preventDefault(); render(); });
    populateSlots();
    render();
  }

  if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-ps-root]').forEach(init);
  }
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      validateConfig: validateConfig, slotsForDate: slotsForDate,
      availableDates: availableDates, enquiry: enquiry, summaryText: summaryText
    };
  }
})();
