(function () {
	'use strict';

	const config = window.mtalBookingEditConfig || {};

	function parseJalaliDate(value) {
		const match = String(value || '').match(/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/);
		if (!match) return null;
		return {
			jy: Number(match[1]),
			jm: Number(match[2]),
			jd: Number(match[3]),
		};
	}

	function formatPrice(value, currency) {
		const amount = Math.max(0, Number(value) || 0);
		return amount.toLocaleString('fa-IR') + ' ' + (currency || 'تومان');
	}

	function initEditForm(form) {
		if (form.dataset.mtalInitialized === '1') return;
		form.dataset.mtalInitialized = '1';

		const orderId = Number(form.dataset.orderId || 0);
		const nonce = form.dataset.nonce || '';
		const suiteSelect = form.querySelector('.mtal-booking-edit__suite');
		const guestsInput = form.querySelector('.mtal-booking-edit__guests');
		const manualDiscountInput = form.querySelector('.mtal-booking-edit__manual-discount');
		const mount = form.querySelector('.mtal-booking-edit__calendar');
		const checkInInput = form.querySelector('.mtal-booking-edit__check-in');
		const checkOutInput = form.querySelector('.mtal-booking-edit__check-out');
		const priceOutput = form.querySelector('.mtal-booking-edit__price');
		const messageOutput = form.querySelector('.mtal-booking-edit__message');
		const submitButton = form.querySelector('.mtal-booking-edit__submit');

		if (!orderId || !nonce || !suiteSelect || !guestsInput || !mount || !checkInInput || !checkOutInput || !priceOutput || !submitButton || typeof window.MTALPersianCalendar !== 'function') {
			if (messageOutput) messageOutput.textContent = 'ابزار تقویم ویرایش رزرو بارگذاری نشد؛ صفحه را دوباره بارگذاری کنید.';
			return;
		}

		let calendar = null;
		let currentRules = null;
		let priceRequest = 0;
		let priceValid = false;
		let isLoading = false;

		function setMessage(message, isError) {
			messageOutput.textContent = message || '';
			messageOutput.classList.toggle('is-error', Boolean(isError));
		}

		function setBusy(busy) {
			isLoading = Boolean(busy);
			submitButton.disabled = isLoading || !priceValid;
			form.classList.toggle('is-loading', isLoading);
		}

		function request(action, fields) {
			const data = new FormData();
			data.append('action', action);
			data.append('order_id', String(orderId));
			data.append('nonce', nonce);
			Object.keys(fields || {}).forEach((key) => data.append(key, String(fields[key])));
			return fetch(config.ajaxUrl, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
			}).then((response) => response.json());
		}

		function updatePrice(preserveCurrentDisplay = false) {
			const requestId = ++priceRequest;
			priceValid = false;
			submitButton.disabled = true;

			const suiteId = Number(suiteSelect.value || 0);
			const guests = Number(guestsInput.value || 0);
			const checkIn = checkInInput.value;
			const checkOut = checkOutInput.value;
			if (!suiteId || !guests || !checkIn || !checkOut) {
				priceOutput.textContent = 'برای محاسبه قیمت، سوئیت، تاریخ ورود و خروج و تعداد نفرات را انتخاب کنید.';
				return;
			}
			if (currentRules && guests > Number(currentRules.maxCapacity || 0)) {
				priceOutput.textContent = 'تعداد نفرات از ظرفیت مجاز این سوئیت بیشتر است.';
				setMessage('حداکثر ظرفیت این سوئیت ' + currentRules.maxCapacity + ' نفر است.', true);
				return;
			}

			if (!preserveCurrentDisplay) {
				priceOutput.textContent = 'در حال محاسبه قیمت در سرور...';
			}
			setMessage('');
			request('mtal_booking_edit_calculate_price', {
				suite_id: suiteId,
				check_in: checkIn,
				check_out: checkOut,
				guests: guests,
				manual_discount_per_night: manualDiscountInput ? manualDiscountInput.value : 0,
			}).then((result) => {
				if (requestId !== priceRequest) return;
				if (!result || !result.success || !result.data) {
					priceOutput.textContent = 'قیمت قابل محاسبه نیست.';
					setMessage(result && result.data && result.data.message ? result.data.message : 'اعتبارسنجی تاریخ‌ها در سرور انجام نشد.', true);
					return;
				}
				priceValid = true;
				const discountTotal = Number(result.data.manualDiscountTotal || 0);
				priceOutput.textContent = (discountTotal > 0 ? 'مجموع تخفیف دستی: ' + formatPrice(discountTotal) + ' — ' : '') + 'مبلغ نهایی: ' + formatPrice(result.data.totalPrice);
				setMessage('قیمت و ظرفیت در سرور بررسی شد.');
				submitButton.disabled = isLoading;
			}).catch(() => {
				if (requestId !== priceRequest) return;
				priceOutput.textContent = 'محاسبه قیمت انجام نشد.';
				setMessage('ارتباط با سرور برقرار نشد؛ دوباره تلاش کنید.', true);
			});
		}

		function renderCalendar(rules) {
			currentRules = rules;
			mount.innerHTML = '';
			calendar = new window.MTALPersianCalendar({
				mode: 'inline',
				context: 'manager_booking_edit',
				browseHorizon: 'unbounded',
				selectionPolicy: 'unbounded',
				visibleMonthCount: 1,
				mountEl: mount,
				blockedDates: rules.blockedDates || [],
				holidayDates: rules.holidayDates || [],
				manualPrices: rules.manualPrices || {},
				periodicDiscountCampaigns: rules.periodicDiscountCampaigns || [],
				regularPrice: rules.regularPrice || 0,
				weekendPrice: rules.weekendPrice || 0,
				baseCapacity: rules.baseCapacity || 2,
				extraGuestPrice: rules.extraGuestPrice || 0,
				guestsCount: Number(guestsInput.value || rules.baseCapacity || 1),
				onChange(payload) {
					checkInInput.value = payload && payload.checkInSlash ? payload.checkInSlash : '';
					checkOutInput.value = payload && payload.checkOutSlash ? payload.checkOutSlash : '';
					updatePrice();
				},
			});

			const maxCapacity = Math.max(1, Number(rules.maxCapacity || 1));
			guestsInput.max = String(maxCapacity);
			if (Number(guestsInput.value) > maxCapacity) {
				guestsInput.value = String(maxCapacity);
			}

			const start = parseJalaliDate(checkInInput.value);
			const end = parseJalaliDate(checkOutInput.value);
			if (start) {
				calendar.setRange(start, end, { notify: false });
				updatePrice(true);
			} else {
				checkInInput.value = '';
				checkOutInput.value = '';
				updatePrice();
			}
		}

		function loadSuiteRules(preserveRange) {
			const oldStart = preserveRange ? checkInInput.value : '';
			const oldEnd = preserveRange ? checkOutInput.value : '';
			priceValid = false;
			submitButton.disabled = true;
			if (priceOutput.dataset.savedPrice !== '1') {
				priceOutput.textContent = 'در حال دریافت قوانین تقویم...';
			}
			setMessage('');
			request('mtal_booking_edit_calendar_rules', {
				suite_id: Number(suiteSelect.value || 0),
			}).then((result) => {
				if (!result || !result.success || !result.data) {
					throw new Error(result && result.data && result.data.message ? result.data.message : 'دریافت قوانین تقویم انجام نشد.');
				}
				checkInInput.value = oldStart;
				checkOutInput.value = oldEnd;
				renderCalendar(result.data);
			}).catch((error) => {
				currentRules = null;
				mount.innerHTML = '';
				if (priceOutput.dataset.savedPrice !== '1') {
					priceOutput.textContent = 'تقویم در دسترس نیست.';
				}
				setMessage(error.message || 'دریافت قوانین تقویم انجام نشد.', true);
			});
		}

		suiteSelect.addEventListener('change', () => loadSuiteRules(true));
		guestsInput.addEventListener('change', () => {
			if (calendar) calendar.setGuestsCount(Number(guestsInput.value || 1));
			else updatePrice();
		});
		guestsInput.addEventListener('input', () => {
			priceValid = false;
			submitButton.disabled = true;
		});
		if (manualDiscountInput) {
			manualDiscountInput.addEventListener('input', updatePrice);
		}
		form.addEventListener('submit', (event) => {
			if (!priceValid || isLoading || !checkInInput.value || !checkOutInput.value) {
				event.preventDefault();
				setMessage('ابتدا تاریخ‌ها و قیمت را با موفقیت در سرور بررسی کنید.', true);
				return;
			}
			setBusy(true);
			submitButton.textContent = 'در حال ثبت تغییرات...';
		});

		loadSuiteRules(false);
	}

	function boot(root) {
		const scope = root || document;
		const forms = [];
		if (scope.matches && scope.matches('.mtal-booking-edit__form')) forms.push(scope);
		if (scope.querySelectorAll) {
			scope.querySelectorAll('.mtal-booking-edit__form').forEach((form) => forms.push(form));
		}
		forms.forEach((form) => {
			if (form.closest('[hidden]') || form.getClientRects().length === 0) return;
			initEditForm(form);
		});
	}

	window.MTALBookingEditBoot = boot;

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => boot(document));
	} else {
		boot(document);
	}
})();
