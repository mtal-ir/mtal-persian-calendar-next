(function () {
	'use strict';

	const Calendar = window.MTALPersianCalendar;
	const dates = Calendar && Calendar.dateUtils;
	if (!dates) return;

	const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
	const WEEKDAYS = ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'];

	function init(wrapper) {
		const display = wrapper.querySelector('.mtal-periodic-date-display');
		const hidden = wrapper.querySelector('input[type="hidden"]');
		const trigger = wrapper.querySelector('.mtal-periodic-date-trigger');
		if (!display || !hidden || !trigger) return;

		let selected = dates.parseDate(hidden.value);
		let view = selected ? { jy: selected.jy, jm: selected.jm } : dates.getToday();
		let panel = null;

		function close() {
			if (panel) panel.remove();
			panel = null;
			trigger.setAttribute('aria-expanded', 'false');
		}

		function render() {
			if (panel) panel.remove();
			panel = document.createElement('div');
			panel.className = 'mtal-periodic-date-popover';
			panel.setAttribute('role', 'dialog');
			panel.setAttribute('aria-label', 'انتخاب تاریخ شمسی');

			const header = document.createElement('div');
			header.className = 'mtal-periodic-date-header';

			const previous = document.createElement('button');
			previous.type = 'button';
			previous.className = 'mtal-periodic-date-nav';
			previous.textContent = '‹';
			previous.setAttribute('aria-label', 'ماه قبل');
			const previousMonth = dates.addMonths(view.jy, view.jm, -1);
			previous.disabled = previousMonth.jy < 1300;
			previous.addEventListener('click', (event) => {
				event.stopPropagation();
				if (previous.disabled) return;
				view = dates.addMonths(view.jy, view.jm, -1);
				render();
			});

			const title = document.createElement('strong');
			title.textContent = MONTHS[view.jm - 1] + ' ' + dates.toPersianDigits(view.jy);

			const next = document.createElement('button');
			next.type = 'button';
			next.className = 'mtal-periodic-date-nav';
			next.textContent = '›';
			next.setAttribute('aria-label', 'ماه بعد');
			const nextMonth = dates.addMonths(view.jy, view.jm, 1);
			next.disabled = nextMonth.jy > 1500;
			next.addEventListener('click', (event) => {
				event.stopPropagation();
				if (next.disabled) return;
				view = dates.addMonths(view.jy, view.jm, 1);
				render();
			});

			header.append(previous, title, next);
			panel.append(header);

			const grid = document.createElement('div');
			grid.className = 'mtal-periodic-date-grid';
			WEEKDAYS.forEach((label) => {
				const weekday = document.createElement('span');
				weekday.className = 'mtal-periodic-date-weekday';
				weekday.textContent = label;
				grid.append(weekday);
			});

			for (let offset = 0; offset < dates.getWeekdayIndex(view.jy, view.jm, 1); offset += 1) {
				const empty = document.createElement('span');
				empty.className = 'mtal-periodic-date-empty';
				grid.append(empty);
			}

			const form = wrapper.closest('form');
			const startField = form && form.querySelector('[data-date-role="start"] input[type="hidden"]');
			const startDate = dates.parseDate(startField ? startField.value : '');
			const minimum = wrapper.dataset.dateRole === 'end' ? startDate : null;

			for (let day = 1; day <= dates.getMonthDays(view.jy, view.jm); day += 1) {
				const date = { jy: view.jy, jm: view.jm, jd: day };
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'mtal-periodic-date-day';
				button.textContent = dates.toPersianDigits(day);

				if (selected && dates.compareDates(selected, date) === 0) {
					button.classList.add('is-selected');
				}
				if (minimum && dates.compareDates(date, minimum) < 0) {
					button.disabled = true;
					button.classList.add('is-disabled');
				}

				button.addEventListener('click', () => {
					selected = date;
					hidden.value = dates.formatDate(date);
					display.value = dates.toPersianDigits(hidden.value);
					hidden.dispatchEvent(new Event('change', { bubbles: true }));
					const error = form && form.querySelector('.mtal-periodic-date-error');
					if (error) error.textContent = '';
					close();
				});
				grid.append(button);
			}

			panel.append(grid);
			wrapper.append(panel);
		}

		trigger.addEventListener('click', () => {
			if (panel) {
				close();
				return;
			}
			selected = dates.parseDate(hidden.value);
			if (selected) view = { jy: selected.jy, jm: selected.jm };
			render();
			trigger.setAttribute('aria-expanded', 'true');
		});

		display.addEventListener('click', () => trigger.click());
		document.addEventListener('click', (event) => {
			if (panel && !wrapper.contains(event.target)) close();
		});

		const form = wrapper.closest('form');
		if (form) {
			form.addEventListener('submit', (event) => {
				const startField = form.querySelector('[data-date-role="start"] input[type="hidden"]');
				const endField = form.querySelector('[data-date-role="end"] input[type="hidden"]');
				const start = dates.parseDate(startField ? startField.value : '');
				const end = dates.parseDate(endField ? endField.value : '');
				if (!start || !end || dates.compareDates(end, start) < 0) {
					event.preventDefault();
					const error = form.querySelector('.mtal-periodic-date-error');
					if (error) error.textContent = !start || !end
						? 'لطفاً تاریخ شروع و پایان را از تقویم انتخاب کنید.'
						: 'تاریخ پایان نمی‌تواند قبل از تاریخ شروع باشد.';
					form.querySelector('[data-date-role="' + (!start ? 'start' : 'end') + '"] .mtal-periodic-date-trigger')?.focus();
				}
			});
		}
	}

	document.addEventListener('DOMContentLoaded', () => {
		document.querySelectorAll('.mtal-periodic-date-field').forEach(init);
	});
})();