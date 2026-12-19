(function (window, document) {
    'use strict';
    var config = window.mtalManualBookingsCalendarConfig || {};
    function digits(value) {
        return String(value || '').replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[Number(d)]; });
    }
    function parseJalaliDate(value) {
        var normalized = String(value || '').replace(/[۰-۹٠-٩]/g, function (digit) {
            var persian = '۰۱۲۳۴۵۶۷۸۹';
            var arabic = '٠١٢٣٤٥٦٧٨٩';
            var index = persian.indexOf(digit);
            return index !== -1 ? String(index) : String(arabic.indexOf(digit));
        });
        var match = normalized.match(/^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$/);
        if (!match) return null;
        return { jy: Number(match[1]), jm: Number(match[2]), jd: Number(match[3]) };
    }
    function initForm(form) {
        var type = form.getAttribute('data-mtal-date-form');
        var picker = form.querySelector('[data-mtal-date-picker]');
        if (!picker) return;
        var suite = form.querySelector('[name="suite_id"]');
        var checkIn = picker.querySelector('[data-mtal-check-in]');
        var checkOut = picker.querySelector('[data-mtal-check-out]');
        var summary = picker.querySelector('[data-mtal-date-summary]');
        var mount = picker.querySelector('[data-mtal-calendar-mount]');
        var isHistory = type === 'history' || type === 'history-edit';
        var ready = isHistory;
        var requestId = 0;
        var previewBox = form.querySelector('[data-mtal-price-preview]');
        var previewValue = previewBox ? previewBox.querySelector('[data-mtal-price-value]') : null;
        var guestsInput = form.querySelector('[name="guests"]');
        var previewTimer = null;
        var previewRequestId = 0;
        function setPreview(message, isError) {
            if (!previewValue || (type !== 'manual' && type !== 'manual-edit')) return;
            previewValue.textContent = message;
            if (previewBox) {
                previewBox.classList.toggle('notice-error', !!isError);
                previewBox.classList.toggle('notice-info', !isError);
            }
        }
        function formatAmount(value) {
            var number = Number(value || 0);
            try { return new Intl.NumberFormat('fa-IR').format(number); }
            catch (error) { return String(number).replace(/\B(?=(\\d{3})+(?!\\d))/g, ','); }
        }
        function requestPricePreview() {
            if (type !== 'manual' && type !== 'manual-edit') return;
            var suiteId = suite ? suite.value : '';
            var guestCount = guestsInput ? Number(guestsInput.value) : 0;
            if (!suiteId || !checkIn.value || !checkOut.value || !guestCount || guestCount < 1 || guestCount > 65535) {
                setPreview('پس از انتخاب سوئیت، تاریخ ورود و خروج و تعداد معتبر مسافران نمایش داده می‌شود.', false);
                return;
            }
            var current = ++previewRequestId;
            setPreview('در حال محاسبه با موتور قیمت‌گذاری…', false);
            var body = new URLSearchParams();
            body.set('action', 'mtal_manual_booking_price_preview');
            body.set('nonce', config.pricePreviewNonce || '');
            body.set('suite_id', suiteId);
            body.set('check_in', checkIn.value);
            body.set('check_out', checkOut.value);
            body.set('guests', String(guestCount));
            if (type === 'manual-edit') {
                var bookingId = form.querySelector('[name="booking_id"]');
                if (bookingId) body.set('booking_id', bookingId.value);
            }
            window.fetch(config.ajaxUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            }).then(function (response) {
                return response.json().then(function (payload) {
                    if (!response.ok || !payload || !payload.success || !payload.data) {
                        var message = payload && payload.data && payload.data.message ? payload.data.message : 'محاسبه قیمت انجام نشد.';
                        throw new Error(message);
                    }
                    return payload.data;
                });
            }).then(function (quote) {
                if (current !== previewRequestId) return;
                var message = formatAmount(quote.totalPrice) + ' تومان برای ' + formatAmount(quote.nights) + ' شب';
                if (quote.extraGuests > 0) {
                    message += ' — نفر اضافه: ' + formatAmount(quote.extraGuests) + ' نفر؛ هزینه نفرات اضافه: ' + formatAmount(quote.extraGuestsTotal) + ' تومان';
                } else {
                    message += ' — بدون نفر اضافه (ظرفیت پایه: ' + formatAmount(quote.baseCapacity) + ' نفر)';
                }
                setPreview(message, false);
            }).catch(function (error) {
                if (current !== previewRequestId) return;
                setPreview('امکان محاسبه این بازه وجود ندارد: ' + error.message, true);
            });
        }
        function queuePricePreview() {
            if (type !== 'manual' && type !== 'manual-edit') return;
            previewRequestId++;
            window.clearTimeout(previewTimer);
            previewTimer = window.setTimeout(requestPricePreview, 250);
        }
        function onChange(payload) {
            checkIn.value = payload.checkInSlash || '';
            checkOut.value = payload.checkOutSlash || '';
            if (checkIn.value && checkOut.value) {
                summary.textContent = 'ورود: ' + digits(checkIn.value) + ' — خروج: ' + digits(checkOut.value);
            } else if (checkIn.value) {
                summary.textContent = 'تاریخ ورود انتخاب شد؛ اکنون تاریخ خروج را انتخاب کنید.';
            } else {
                summary.textContent = isHistory ? 'فقط تاریخ‌های گذشته قابل انتخاب هستند.' : 'برای انتخاب ورود و خروج از تقویم استفاده کنید.';
            }
            queuePricePreview();
        }
        function mountCalendar(rules) {
            mount.innerHTML = '';
            var calendar = new window.MTALPersianCalendar({
                mountEl: mount, mode: 'inline', context: 'manager_calendar_rules',
                visibleMonthCount: 1, browseHorizon: 'unbounded',
                selectionPolicy: isHistory ? 'past_only' : 'unbounded',
                pastOnlyYearCount: isHistory ? 10 : 0,
                enableMonthYearPicker: isHistory,
                today: config.today,
                blockedDates: (type === 'manual' || type === 'manual-edit') ? (rules.blockedDates || []) : [],
                historyDates: isHistory ? (rules.historyDates || []) : [],
                holidayDates: rules.holidayDates || [], manualPrices: rules.manualPrices || {},
                periodicDiscountCampaigns: rules.periodicDiscountCampaigns || [],
                regularPrice: rules.regularPrice || 0, weekendPrice: rules.weekendPrice || 0,
                baseCapacity: rules.baseCapacity || 2, extraGuestPrice: rules.extraGuestPrice || 0,
                onChange: onChange
            });
            if ((type === 'manual-edit' || type === 'history-edit') && !form.hasAttribute('data-mtal-initial-range-applied')) {
                var initialStart = parseJalaliDate(picker.getAttribute('data-initial-check-in'));
                var initialEnd = parseJalaliDate(picker.getAttribute('data-initial-check-out'));
                if (initialStart && initialEnd) {
                    calendar.setRange(initialStart, initialEnd, { force: true, notify: true });
                }
                form.setAttribute('data-mtal-initial-range-applied', '1');
            }
            ready = true;
            form.setAttribute('data-mtal-calendar-ready', '1');
            if (type !== 'manual-edit' && type !== 'history-edit') onChange({});
        }
        function loadCalendar() {
            if (!suite || !suite.value) return;
            var current = ++requestId;
            previewRequestId++;
            ready = false;
            form.setAttribute('data-mtal-calendar-ready', '0');
            checkIn.value = '';
            checkOut.value = '';
            summary.textContent = isHistory ? 'در حال دریافت سوابق همین سوئیت…' : 'در حال دریافت روزهای رزروشده…';
            setPreview('در حال دریافت تقویم سوئیت…', false);
            mount.innerHTML = '';
            var body = new URLSearchParams();
            body.set('action', isHistory ? 'mtal_manual_history_calendar_snapshot' : 'mtal_manual_booking_calendar_snapshot');
            body.set('nonce', config.nonce || '');
            body.set('suite_id', suite.value);
            if (type === 'history-edit') {
                var historyId = form.querySelector('[name="history_id"]');
                if (historyId) body.set('history_id', historyId.value);
            }
            if (type === 'manual-edit') {
                var bookingId = form.querySelector('[name="booking_id"]');
                if (bookingId) body.set('booking_id', bookingId.value);
            }
            window.fetch(config.ajaxUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            }).then(function (response) {
                if (!response.ok) throw new Error('Calendar request failed');
                return response.json();
            }).then(function (response) {
                if (current !== requestId) return;
                if (!response || !response.success || !response.data) throw new Error('Invalid calendar response');
                mountCalendar(response.data);
            }).catch(function () {
                if (current !== requestId) return;
                summary.textContent = 'دریافت وضعیت تقویم انجام نشد. صفحه را تازه‌سازی کنید.';
                mount.textContent = summary.textContent;
                ready = false;
            });
        }
        if (suite) suite.addEventListener('change', loadCalendar);
        if (guestsInput && (type === 'manual' || type === 'manual-edit')) {
            guestsInput.addEventListener('input', queuePricePreview);
            guestsInput.addEventListener('change', queuePricePreview);
        }
        loadCalendar();
        form.addEventListener('submit', function (event) {
            if (!ready || !checkIn.value || !checkOut.value) {
                event.preventDefault();
                summary.textContent = 'لطفاً تاریخ ورود و خروج را از تقویم انتخاب کنید.';
                if (summary.scrollIntoView) summary.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });
    }
    function init() {
        document.querySelectorAll('form[data-mtal-date-form]').forEach(initForm);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})(window, document);