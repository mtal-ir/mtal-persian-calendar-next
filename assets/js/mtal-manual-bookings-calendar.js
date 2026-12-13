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
        var match = normalized.match(/^(\\d{4})[/-](\\d{1,2})[/-](\\d{1,2})$/);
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
        var ready = type === 'history';
        var requestId = 0;
        function onChange(payload) {
            checkIn.value = payload.checkInSlash || '';
            checkOut.value = payload.checkOutSlash || '';
            if (checkIn.value && checkOut.value) {
                summary.textContent = 'ورود: ' + digits(checkIn.value) + ' — خروج: ' + digits(checkOut.value);
            } else if (checkIn.value) {
                summary.textContent = 'تاریخ ورود انتخاب شد؛ اکنون تاریخ خروج را انتخاب کنید.';
            } else {
                summary.textContent = type === 'history' ? 'فقط تاریخ‌های گذشته قابل انتخاب هستند.' : 'برای انتخاب ورود و خروج از تقویم استفاده کنید.';
            }
        }
        function mountCalendar(rules) {
            mount.innerHTML = '';
            var calendar = new window.MTALPersianCalendar({
                mountEl: mount, mode: 'inline', context: 'manager_calendar_rules',
                visibleMonthCount: 1, browseHorizon: 'unbounded',
                selectionPolicy: type === 'history' ? 'past_only' : 'unbounded',
                enableMonthYearPicker: type === 'history',
                today: config.today,
                blockedDates: (type === 'manual' || type === 'manual-edit') ? (rules.blockedDates || []) : [],
                holidayDates: rules.holidayDates || [], manualPrices: rules.manualPrices || {},
                periodicDiscountCampaigns: rules.periodicDiscountCampaigns || [],
                regularPrice: rules.regularPrice || 0, weekendPrice: rules.weekendPrice || 0,
                baseCapacity: rules.baseCapacity || 2, extraGuestPrice: rules.extraGuestPrice || 0,
                onChange: onChange
            });
            if (type === 'manual-edit' && !form.hasAttribute('data-mtal-initial-range-applied')) {
                var initialStart = parseJalaliDate(picker.getAttribute('data-initial-check-in'));
                var initialEnd = parseJalaliDate(picker.getAttribute('data-initial-check-out'));
                if (initialStart && initialEnd) {
                    calendar.setRange(initialStart, initialEnd, { force: true, notify: true });
                }
                form.setAttribute('data-mtal-initial-range-applied', '1');
            }
            ready = true;
            form.setAttribute('data-mtal-calendar-ready', '1');
            if (type !== 'manual-edit') onChange({});
        }
        function loadCalendar() {
            if (!suite || !suite.value) return;
            var current = ++requestId;
            ready = false;
            form.setAttribute('data-mtal-calendar-ready', '0');
            checkIn.value = '';
            checkOut.value = '';
            summary.textContent = 'در حال دریافت روزهای رزروشده…';
            mount.innerHTML = '';
            var body = new URLSearchParams();
            body.set('action', 'mtal_manual_booking_calendar_snapshot');
            body.set('nonce', config.nonce || '');
            body.set('suite_id', suite.value);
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
        if (type === 'history') mountCalendar({});
        else {
            if (suite) suite.addEventListener('change', loadCalendar);
            loadCalendar();
        }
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