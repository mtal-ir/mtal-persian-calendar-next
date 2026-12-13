/**
 * MTAL Persian Calendar Coordinator, Guest Counter Modal (+/-),
 * AJAX Rules Sync, Hidden Form Fields & Admin Rules Manager
 */
(function () {
	'use strict';

	if (typeof window.MTALPersianCalendar !== 'function') {
		return;
	}

	const cfg = window.mtalCalendarConfig || {};

	// Share identical in-flight suite-rules requests between the booking and display calendars.
	// The complete request fields are part of the key so booking-token requests never
	// share a response with ordinary public requests.
	const rulesRequestBroker = window.MTALSuiteRulesRequestBroker || (function () {
		const inFlight = new Map();

		return {
			request: function (url, fields) {
				const normalizedFields = {};
				Object.keys(fields || {}).sort().forEach((key) => {
					normalizedFields[key] = String(fields[key]);
				});
				const requestKey = String(url) + '|' + JSON.stringify(normalizedFields);

				if (inFlight.has(requestKey)) {
					return inFlight.get(requestKey);
				}

				const body = new FormData();
				Object.keys(normalizedFields).forEach((key) => body.append(key, normalizedFields[key]));

				const request = fetch(url, {
					method: 'POST',
					body: body,
					credentials: 'same-origin'
				}).then((response) => {
					if (!response.ok) throw new Error('Suite rules request failed');
					return response.json();
				});

				inFlight.set(requestKey, request);
				const clearRequest = () => {
					if (inFlight.get(requestKey) === request) inFlight.delete(requestKey);
				};
				request.then(clearRequest, clearRequest);
				return request;
			}
		};
	})();
	window.MTALSuiteRulesRequestBroker = rulesRequestBroker;
	// WordPress may localize a guest boolean as an empty string.
	const isGuestUser = [false, '', null, 0, '0'].includes(cfg.isUserLoggedIn);
	const globalMaxMonths = cfg.maxMonths ? parseInt(cfg.maxMonths, 10) : 3;

	const VALID_MODES = ['inline', 'inline_2col', 'modal_3months'];
	const instancesByKey = new Map();
	const calendarEntries = [];
	let isSyncing = false;

	let guestModalBackdrop = null;
	let activeGuestContext = null;

	function toPersianDigits(input) {
		const map = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
		return String(input).replace(/\d/g, (d) => map[Number(d)]);
	}

	function toEnglishDigits(input) {
		const persianMap = {
			'۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
			'۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
			'٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
			'٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9',
		};
		return String(input).replace(/[۰-۹٠-٩]/g, (ch) => persianMap[ch] || ch);
	}

	function parsePositiveInt(val, fallback = 0) {
		if (val === undefined || val === null || val === '') return fallback;
		const cleaned = toEnglishDigits(String(val)).replace(/[^\d-]/g, '');
		const num = parseInt(cleaned, 10);
		return Number.isNaN(num) ? fallback : num;
	}

	function getStorageKey(scope, targetSelector) {
		const cleanScope = scope || 'default';
		const cleanTarget = targetSelector || 'default_target';
		return `mtal_cal_range__${cleanScope}__${cleanTarget}`;
	}

	function getGuestsStorageKey(scope, targetSelector) {
		const cleanScope = scope || 'default';
		const cleanTarget = targetSelector || 'default_target';
		return `mtal_cal_guests__${cleanScope}__${cleanTarget}`;
	}

	function parseJsonAttr(raw, fallback) {
		if (!raw) return fallback;
		try {
			const parsed = JSON.parse(raw);
			return parsed !== null && parsed !== undefined ? parsed : fallback;
		} catch (e) {
			return fallback;
		}
	}

	function parseRangeString(raw) {
		if (!raw || typeof raw !== 'string') return null;
		const matches = raw.match(/\d{4}\/\d{1,2}\/\d{1,2}/g);
		if (!matches || !matches.length) return null;

		const parsePart = (s) => {
			const p = s.split('/').map((n) => parseInt(n, 10));
			if (p.length !== 3 || !p[0] || !p[1] || !p[2]) return null;
			return { jy: p[0], jm: p[1], jd: p[2] };
		};

		const start = parsePart(matches[0]);
		const end = matches.length > 1 ? parsePart(matches[1]) : null;
		return start ? { start, end } : null;
	}

	function savePersistedValue(storageKey, valueStr) {
		try {
			if (valueStr !== '' && valueStr !== null && valueStr !== undefined) {
				window.localStorage.setItem(storageKey, String(valueStr));
			} else {
				window.localStorage.removeItem(storageKey);
			}
		} catch (e) {}
	}

	function readPersistedValue(storageKey) {
		try {
			return window.localStorage.getItem(storageKey) || '';
		} catch (e) {
			return '';
		}
	}

	function getActiveBookingForSuite(postId) {
		try {
			const active = JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null');
			if (!active || !active.orderId || !active.token || Number(active.deadline) <= Date.now()) return null;
			if (active.postId && String(active.postId) !== String(postId)) return null;
			return active;
		} catch (e) {
			return null;
		}
	}

	// Release the customer-side selection lock before clearing a terminal request.
	// Refresh handlers will then restore any normal capacity-based disabled states.
	function unlockBookingSelection(host, form) {
		const targetHost = host || (form && (form._mtalCalendarHost || form.closest('.mtal-calendar-host, [data-mtal-post-id]')));
		const targetForm = form || (targetHost && (targetHost._mtalBookingForm || targetHost.closest('form')));
		const cal = targetHost && targetHost._mtalCalendarInstance;
		if (cal && typeof cal.setInteractionLocked === 'function') cal.setInteractionLocked(false);
		if (targetHost) {
			targetHost.classList.remove('mtal-booking-selection-locked');
			targetHost.querySelectorAll('.mtal-qty-btn, .mtal-cal-clear-btn, .mtal-guest-modal button, .mtal-guest-modal select').forEach((control) => {
				control.disabled = false;
			});
			if (typeof targetHost._mtalRefreshGuestCounter === 'function') {
				targetHost._mtalRefreshGuestCounter();
			}
		}
		if (targetForm) {
			targetForm.querySelectorAll('#form-field-mtal_qty, input[name*="mtal_qty"]').forEach((input) => {
				input.readOnly = false;
				input.removeAttribute('aria-readonly');
			});
			targetForm._mtalBookingApproved = false;
			targetForm._mtalBookingSelectionSynced = false;
		}
	}

	function resolveSuiteMaxCapacity(host, fallbackMax) {
		// The calendar host carries the suite-specific value from the independent
		// MTAL suite record. Never replace it with page-wide or title-based guesses.
		const hostMax = parsePositiveInt(host.getAttribute('data-mtal-max-guests'), 0);
		if (hostMax > 0) return hostMax;

		// Older embeds may not have the host attribute; retain a safe global default.
		return Math.max(1, parsePositiveInt(fallbackMax, 5));
	}
	function setElementValue(el, outVal) {
		if (!el) return;
		let strVal = outVal !== undefined && outVal !== null ? String(outVal) : '';
		if (
			'value' in el &&
			(el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT')
		) {
			// Numeric Elementor fields must never receive the human-readable guest summary.
			if (el.tagName === 'INPUT' && el.type === 'number' && strVal !== '') {
				const numericMatch = strVal.trim().match(/^-?\d+(?:\.\d+)?/);
				if (!numericMatch) return;
				strVal = numericMatch[0];
				const numericValue = Number(strVal);
				if ((el.min !== '' && numericValue < Number(el.min)) || (el.max !== '' && numericValue > Number(el.max))) {
					return;
				}
			}
			if (el.value !== strVal) {
				el.value = strVal;
				el.dispatchEvent(new Event('input', { bubbles: true }));
				el.dispatchEvent(new Event('change', { bubbles: true }));
			}
		} else {
			el.textContent = strVal;
		}
	}

	function writeValueToSelector(selector, outVal, scopeContainer = document) {
		if (!selector) return;
		let targets = scopeContainer.querySelectorAll(selector);
		if (!targets.length && scopeContainer !== document) {
			targets = document.querySelectorAll(selector);
		}
		targets.forEach((el) => setElementValue(el, outVal));
	}

	// پر کردن تمام فیلدهای مخفی فرم المنتور (تاریخ، مبلغ کل، نفر اضافه و تعداد نفرات)
	function syncAllHiddenFormFields(host, cal, payload) {
		const bookingForm = host._mtalBookingForm || findBookingForm(host);
		const container = bookingForm || host.closest('.elementor-widget, .jet-listing-grid__item') || document;
		const ensureHiddenField = (id, name) => {
			if (!bookingForm) return null;
			let field = bookingForm.querySelector('#' + CSS.escape(id) + ', input[name="' + name + '"]');
			if (!field) {
				field = document.createElement('input');
				field.type = 'hidden';
				field.id = id;
				field.name = name;
				bookingForm.appendChild(field);
			}
			return field;
		};

		// ۱. فیلد تاریخ ورود و خروج
		const targetSelector = host.getAttribute('data-mtal-target') || '';
		const dateVal = payload && payload.value ? payload.value : '';
		// Always synchronize the native MTAL form date field. The standalone
		// booking form does not require an Elementor selector to be configured.
		if (targetSelector) {
			writeValueToSelector(targetSelector, dateVal, container);
		}
		const nativeDateField = ensureHiddenField('form-field-checkin_checkout', 'form_fields[checkin_checkout]');
		if (nativeDateField) {
			setElementValue(nativeDateField, dateVal);
		} else {
			writeValueToSelector('#form-field-checkin_checkout, input[name="form_fields[checkin_checkout]"]', dateVal, container);
		}

		// ۲. فیلد مبلغ کل
		const totalPriceSelector = host.getAttribute('data-mtal-target-total-price') || '';
		const totalPriceVal = payload && payload.totalPrice > 0 ? String(payload.totalPrice) : '';
		if (totalPriceSelector) {
			writeValueToSelector(totalPriceSelector, totalPriceVal, container);
		} else {
			container
				.querySelectorAll('#form-field-total_price, #form-field-mtal_total_price, input[name*="total_price"]')
				.forEach((el) => setElementValue(el, totalPriceVal));
		}

		// ۳. فیلد نفر اضافه (تعداد و مبلغ کل نفر اضافه)
		const extraGuestSelector = host.getAttribute('data-mtal-target-extra-guest') || '';
		let extraGuestSummary = '';
		if (payload && payload.checkIn && payload.checkOut) {
			if (payload.extraGuests > 0 && payload.extraGuestsTotal > 0) {
				extraGuestSummary = `${payload.extraGuests} نفر اضافه (${payload.extraGuestsTotal.toLocaleString('en-US')} تومان)`;
			} else if (payload.extraGuests > 0) {
				extraGuestSummary = `${payload.extraGuests} نفر اضافه`;
			} else {
				extraGuestSummary = '0';
			}
		}

		if (extraGuestSelector) {
			writeValueToSelector(extraGuestSelector, extraGuestSummary, container);
		} else {
			container
				.querySelectorAll('#form-field-extra_guests, #form-field-mtal_extra_guests, input[name*="extra_guest"]')
				.forEach((el) => setElementValue(el, extraGuestSummary));
		}

		// شناسه سوئیت برای اتصال امن درخواست Elementor به قیمت‌گذاری سمت سرور.
		const suiteId = host.getAttribute('data-mtal-post-id') || '';
		if (suiteId) {
			const suiteField = ensureHiddenField('form-field-mtal_post_id', 'form_fields[mtal_post_id]');
			if (suiteField) setElementValue(suiteField, suiteId);
			else writeValueToSelector('#form-field-mtal_post_id, input[name="form_fields[mtal_post_id]"]', suiteId, container);
		}

		// ۴. فیلد تعداد نفرات کل
		let qtyInputs = container.querySelectorAll('#form-field-mtal_qty, input[name="form_fields[mtal_qty]"], input[name*="mtal_qty"]');
		if (!qtyInputs.length) {
			const qtyField = ensureHiddenField('form-field-mtal_qty', 'form_fields[mtal_qty]');
			if (qtyField) qtyInputs = [qtyField];
		}
		qtyInputs.forEach((input) => setElementValue(input, String(cal.guestsCount)));
	}

	function syncHostCounterDisplay(host, count) {
		const countEl = host.querySelector('.mtal-qty-val');
		const lblEl = host.querySelector('.mtal-guests-count-label');
		if (countEl) countEl.textContent = toPersianDigits(count);
		if (lblEl) lblEl.textContent = `${toPersianDigits(count)} نفر`;
	}

	function applyRulesToSuiteCalendars(postId, rules = {}) {
		const normalized = {};

		if (Array.isArray(rules.blockedDates)) {
			normalized.blockedDates = [...rules.blockedDates];
		} else if (Array.isArray(rules.blocked_dates)) {
			normalized.blockedDates = [...rules.blocked_dates];
		}
		if (Array.isArray(rules.reservedDates)) {
			normalized.blockedDates = [...new Set([...(normalized.blockedDates || []), ...rules.reservedDates])];
		}

		if (Array.isArray(rules.holidayDates)) {
			normalized.holidayDates = rules.holidayDates;
		} else if (Array.isArray(rules.holiday_dates)) {
			normalized.holidayDates = rules.holiday_dates;
		}

		if (rules.manualPrices && typeof rules.manualPrices === 'object') {
			normalized.manualPrices = rules.manualPrices;
		} else if (rules.manual_prices && typeof rules.manual_prices === 'object') {
			normalized.manualPrices = rules.manual_prices;
		}

		if (Array.isArray(rules.periodicDiscountCampaigns)) {
			normalized.periodicDiscountCampaigns = rules.periodicDiscountCampaigns;
		}

		const regRaw = rules.regularPrice !== undefined ? rules.regularPrice : rules.regular_price;
		if (regRaw !== undefined) {
			normalized.regularPrice = Math.max(0, parsePositiveInt(regRaw, 0));
		}

		const wkRaw = rules.weekendPrice !== undefined ? rules.weekendPrice : rules.weekend_price;
		if (wkRaw !== undefined) {
			normalized.weekendPrice = Math.max(0, parsePositiveInt(wkRaw, 0));
		}

		const capRaw = rules.baseCapacity !== undefined ? rules.baseCapacity : rules.base_capacity;
		if (capRaw !== undefined) {
			normalized.baseCapacity = Math.max(1, parsePositiveInt(capRaw, 2));
		}

		const extraRaw =
			rules.extraGuestPrice !== undefined
				? rules.extraGuestPrice
				: rules.extra_guest_price !== undefined
					? rules.extra_guest_price
					: rules.extraPersonPrice !== undefined
						? rules.extraPersonPrice
						: rules.extra_person_price;

		if (extraRaw !== undefined) {
			normalized.extraGuestPrice = Math.max(0, parsePositiveInt(extraRaw, 0));
		}

		calendarEntries.forEach((entry) => {
			const matchesPost = !postId || !entry.postId || Number(entry.postId) === Number(postId);
			if (matchesPost) {
				if (entry.host) {
					if (normalized.blockedDates !== undefined) {
						entry.host.setAttribute('data-mtal-blocked-dates', JSON.stringify(normalized.blockedDates));
					}
					if (normalized.holidayDates !== undefined) {
						entry.host.setAttribute('data-mtal-holiday-dates', JSON.stringify(normalized.holidayDates));
					}
					if (normalized.manualPrices !== undefined) {
						entry.host.setAttribute('data-mtal-manual-prices', JSON.stringify(normalized.manualPrices));
					}
					if (normalized.periodicDiscountCampaigns !== undefined) {
						entry.host.setAttribute('data-mtal-periodic-campaigns', JSON.stringify(normalized.periodicDiscountCampaigns));
					}
					if (normalized.regularPrice !== undefined) {
						entry.host.setAttribute('data-mtal-regular-price', String(normalized.regularPrice));
					}
					if (normalized.weekendPrice !== undefined) {
						entry.host.setAttribute('data-mtal-weekend-price', String(normalized.weekendPrice));
					}
					if (normalized.baseCapacity !== undefined) {
						entry.host.setAttribute('data-mtal-base-capacity', String(normalized.baseCapacity));
					}
					if (normalized.extraGuestPrice !== undefined) {
						entry.host.setAttribute('data-mtal-extra-guest-price', String(normalized.extraGuestPrice));
					}
				}
				entry.cal.updateRules(normalized);
				if (entry.awaitingAvailability) {
					entry.cal.setInteractionLocked(false);
					entry.awaitingAvailability = false;
					if (entry.pendingRange && entry.pendingRange.start) {
						entry.cal.setRange(entry.pendingRange.start, entry.pendingRange.end, { notify: false, syncDraft: true });
						entry.pendingRange = null;
					}
				}
				entry.cal.emitChange(true);
				if (entry.host) {
					syncHostCounterDisplay(entry.host, entry.cal.guestsCount);
					// Calendar rendering updates its own controls; refresh the separate
					// guest counter too so its disabled state follows the current lock/capacity.
					if (typeof entry.host._mtalRefreshGuestCounter === 'function') {
						entry.host._mtalRefreshGuestCounter();
					}
				}
			}
		});
	}

	window.MTALCalendarRefreshRules = function (rules, postId = 0) {
		if (!rules || typeof rules !== 'object') return;
		applyRulesToSuiteCalendars(postId || rules.postId || rules.post_id || 0, rules);
	};

	function ensureGuestModal() {
		if (guestModalBackdrop) return guestModalBackdrop;

		const backdrop = document.createElement('div');
		backdrop.className = 'mtal-cal-modal-backdrop mtal-guest-modal-backdrop';
		backdrop.setAttribute('role', 'dialog');
		backdrop.setAttribute('aria-modal', 'true');
		backdrop.setAttribute('dir', 'rtl');

		backdrop.addEventListener('click', (e) => {
			if (e.target === backdrop) {
				closeGuestModal();
			}
		});

		const sheet = document.createElement('div');
		sheet.className = 'mtal-cal-modal-sheet mtal-guest-modal-sheet';

		const header = document.createElement('div');
		header.className = 'mtal-cal-modal-header';
		header.innerHTML = `<div class="mtal-cal-modal-title">تعیین تعداد مسافران</div>`;

		const closeBtn = document.createElement('button');
		closeBtn.type = 'button';
		closeBtn.className = 'mtal-cal-modal-close';
		closeBtn.setAttribute('aria-label', 'بستن');
		closeBtn.textContent = '×';
		closeBtn.addEventListener('click', () => closeGuestModal());
		header.appendChild(closeBtn);

		const body = document.createElement('div');
		body.className = 'mtal-cal-modal-body';
		body.innerHTML = `
			<div class="mtal-guests-box is-inside-modal">
				<div class="mtal-guests-info">
					<span class="mtal-guests-icon" aria-hidden="true">👥</span>
					<div class="mtal-guests-texts">
						<span class="mtal-guests-title">تعداد مسافران</span>
						<span class="mtal-guests-sub mtal-modal-guest-sub"></span>
					</div>
				</div>
				<div class="mtal-guests-controls">
					<button type="button" class="mtal-qty-btn mtal-modal-qty-plus" aria-label="افزایش تعداد مسافران">+</button>
					<span class="mtal-qty-val mtal-modal-qty-val"></span>
					<button type="button" class="mtal-qty-btn mtal-modal-qty-minus" aria-label="کاهش تعداد مسافران">−</button>
				</div>
			</div>
		`;

		const footer = document.createElement('div');
		footer.className = 'mtal-cal-modal-footer';

		const confirmBtn = document.createElement('button');
		confirmBtn.type = 'button';
		confirmBtn.className = 'mtal-cal-confirm-btn mtal-modal-guest-confirm';
		confirmBtn.textContent = 'تایید تعداد مسافران';
		footer.appendChild(confirmBtn);

		sheet.appendChild(header);
		sheet.appendChild(body);
		sheet.appendChild(footer);
		backdrop.appendChild(sheet);
		document.body.appendChild(backdrop);

		const plusBtn = backdrop.querySelector('.mtal-modal-qty-plus');
		const minusBtn = backdrop.querySelector('.mtal-modal-qty-minus');
		const valSpan = backdrop.querySelector('.mtal-modal-qty-val');
		const subSpan = backdrop.querySelector('.mtal-modal-guest-sub');

		let tempCount = 1;

		function refreshModalCounter() {
			if (!activeGuestContext) return;
			const maxCap = activeGuestContext.maxGuests;
			const baseCap = activeGuestContext.cal.baseCapacity;
			const extraPrice = activeGuestContext.cal.extraGuestPrice;

			valSpan.textContent = toPersianDigits(tempCount);
			let hint = `${toPersianDigits(tempCount)} نفر (ظرفیت پایه: ${toPersianDigits(baseCap)} نفر)`;
			if (tempCount > baseCap && extraPrice > 0) {
				hint += ` · ${toPersianDigits(tempCount - baseCap)} نفر اضافه (${toPersianDigits(extraPrice.toLocaleString('en-US'))} تومان/شب)`;
			}
			subSpan.textContent = hint;

			minusBtn.disabled = tempCount <= 1;
			plusBtn.disabled = tempCount >= maxCap;
		}

		plusBtn.addEventListener('click', () => {
			if (!activeGuestContext) return;
			if (tempCount < activeGuestContext.maxGuests) {
				tempCount += 1;
				refreshModalCounter();
			}
		});

		minusBtn.addEventListener('click', () => {
			if (tempCount > 1) {
				tempCount -= 1;
				refreshModalCounter();
			}
		});

		confirmBtn.addEventListener('click', () => {
			if (activeGuestContext) {
				activeGuestContext.onConfirm(tempCount);
			}
			closeGuestModal();
		});

		backdrop._openWith = (ctx) => {
			activeGuestContext = ctx;
			tempCount = Math.min(ctx.maxGuests, Math.max(1, ctx.cal.guestsCount));
			refreshModalCounter();
			backdrop.classList.add('is-open');
			document.documentElement.classList.add('mtal-modal-open');
		};

		guestModalBackdrop = backdrop;
		return backdrop;
	}

	function openGuestModalForHost(host, cal, maxGuests, onConfirm) {
		const modal = ensureGuestModal();
		modal._openWith({ host, cal, maxGuests, onConfirm });
	}

	function closeGuestModal() {
		if (!guestModalBackdrop) return;
		guestModalBackdrop.classList.remove('is-open');
		activeGuestContext = null;
		const anyOpen = document.querySelector('.mtal-cal-modal-backdrop.is-open');
		if (!anyOpen) {
			document.documentElement.classList.remove('mtal-modal-open');
		}
	}

	function syncSiblings(key, sourceInstance, payload, storageKey, guestsStorageKey) {
		if (isSyncing) return;
		isSyncing = true;

		try {
			const valStr = payload && payload.value ? payload.value : '';
			savePersistedValue(storageKey, valStr);
			if (payload && payload.guestsCount) {
				savePersistedValue(guestsStorageKey, String(payload.guestsCount));
			}

			const group = instancesByKey.get(key) || [];
			group.forEach((item) => {
				if (item.cal !== sourceInstance) {
					if (payload && payload.checkIn) {
						item.cal.setRange(payload.checkIn, payload.checkOut, {
							notify: false,
							syncDraft: true,
						});
					} else {
						item.cal.clear({ notify: false });
					}
					if (payload && payload.guestsCount) {
						item.cal.setGuestsCount(payload.guestsCount, { notify: false });
					}
					if (item.host) {
						syncAllHiddenFormFields(item.host, item.cal, payload);
						syncHostCounterDisplay(item.host, item.cal.guestsCount);
					}
					if (typeof item.onSync === 'function') {
						item.onSync(item.cal.buildPayload(item.cal.startDate, item.cal.endDate));
					}
				}
			});
		} finally {
			isSyncing = false;
		}
	}

	function buildExternalDateFields(host, cal) {
		const wrap = document.createElement('div');
		wrap.className = 'mtal-date-fields';
		wrap.setAttribute('dir', 'rtl');
		const makeField = (label, className) => {
			const field = document.createElement('button');
			field.type = 'button';
			field.className = 'mtal-date-field ' + className;
			field.setAttribute('aria-label', label + '؛ باز کردن تقویم');
			field.innerHTML = '<span class="mtal-date-field-label">' + label + '</span><span class="mtal-date-field-value">انتخاب تاریخ</span>';
			field.addEventListener('click', () => cal.openModal());
			return field;
		};
		const checkInField = makeField('تاریخ ورود', 'mtal-checkin-field');
		const checkOutField = makeField('تاریخ خروج', 'mtal-checkout-field');
		wrap.appendChild(checkInField);
		wrap.appendChild(checkOutField);
		host.appendChild(wrap);
		const update = (payload) => {
			const inValue = checkInField.querySelector('.mtal-date-field-value');
			const outValue = checkOutField.querySelector('.mtal-date-field-value');
			const checkIn = payload ? payload.checkIn : cal.startDate;
			const checkOut = payload ? payload.checkOut : cal.endDate;
			inValue.textContent = checkIn ? formatDateForDisplay(checkIn, cal) : 'انتخاب تاریخ ورود';
			outValue.textContent = checkOut ? formatDateForDisplay(checkOut, cal) : 'انتخاب تاریخ خروج';
			checkInField.classList.toggle('has-value', Boolean(checkIn));
			checkOutField.classList.toggle('has-value', Boolean(checkOut));
		};
		update();
		return update;
	}
	function buildExternalStaySummary(host, cal) {
		const summary = document.createElement('div');
		summary.className = 'mtal-external-stay-summary';
		summary.setAttribute('dir', 'rtl');
		summary.setAttribute('aria-live', 'polite');
		host.appendChild(summary);
		let bookingSnapshotPricing = null;
		const update = (payload) => {
			const checkIn = payload ? payload.checkIn : cal.startDate;
			const checkOut = payload ? payload.checkOut : cal.endDate;
			summary.innerHTML = '';
			if (!checkIn || !checkOut || !cal.isRangeAllowed(checkIn, checkOut)) {
				const hint = document.createElement('div');
				hint.className = 'mtal-external-stay-hint';
				hint.textContent = checkIn ? 'تاریخ ورود ثبت شد؛ تاریخ خروج را انتخاب کنید.' : 'پس از انتخاب تاریخ ورود و خروج، جزئیات اقامت و قیمت نمایش داده می‌شود.';
				summary.appendChild(hint);
				return;
			}
			const breakdown = cal.createPricingBreakdownBox(checkIn, checkOut);
			if (breakdown) {
				const total = payload && Number(payload.totalPrice) > 0 ? Number(payload.totalPrice) : 0;
				const totalValue = breakdown.querySelector('.mtal-breakdown-row.is-total strong');
				if (total && totalValue) {
					totalValue.textContent = toPersianDigits(total.toLocaleString('en-US')) + ' تومان';
				}
				summary.appendChild(breakdown);
				if (bookingSnapshotPricing) {
					update.setConfirmedPricing(bookingSnapshotPricing);
				} else if (payload && payload.serverPricing) {
					update.setConfirmedPricing(payload.serverPricing);
				}
			}
		};
		update.setBookingSnapshotPricing = (pricing) => {
			if (!pricing || Number(pricing.grandTotal || 0) <= 0) return;
			bookingSnapshotPricing = Object.assign({}, pricing);
			update.setConfirmedPricing(bookingSnapshotPricing);
		};
		update.setConfirmedPricing = (pricing) => {
			const breakdown = summary.querySelector('.mtal-pricing-breakdown');
			if (!breakdown || !pricing) return;
			const totalRow = breakdown.querySelector('.mtal-breakdown-row.is-total');
			const totalValue = totalRow && totalRow.querySelector('strong');
			const grandTotal = Math.max(0, Number(pricing.grandTotal || pricing.totalPrice) || 0);
			const longStayDiscountTotal = Math.max(0, Number(pricing.longStayDiscountTotal) || 0);
			const longStayDiscountPercentage = Math.max(0, Number(pricing.longStayDiscountPercentage) || 0);
			const discountTotal = Math.max(0, Number(pricing.manualDiscountTotal) || 0);
			const periodicDiscountTotal = Math.max(0, Number(pricing.periodicDiscountTotal || pricing.campaignDiscountTotal) || 0);
			const periodicCampaignTitles = Array.isArray(pricing.periodicDiscountCampaignTitles)
				? pricing.periodicDiscountCampaignTitles.filter(Boolean)
				: Array.from(new Set((Array.isArray(pricing.breakdown) ? pricing.breakdown : [])
					.map((night) => night && night.campaign && night.campaign.title ? String(night.campaign.title) : '')
					.filter(Boolean)));

			if (totalValue && grandTotal > 0) {
				totalValue.textContent = toPersianDigits(grandTotal.toLocaleString('en-US')) + ' تومان';
			}
			let longStayDiscountRow = breakdown.querySelector('.mtal-breakdown-row.is-long-stay-discount');
			if (longStayDiscountTotal > 0) {
				if (!longStayDiscountRow) {
					longStayDiscountRow = document.createElement('div');
					longStayDiscountRow.className = 'mtal-breakdown-row is-long-stay-discount';
					const label = document.createElement('span');
					const value = document.createElement('strong');
					value.setAttribute('dir', 'rtl');
					longStayDiscountRow.appendChild(label);
					longStayDiscountRow.appendChild(value);
					const manualRow = breakdown.querySelector('.mtal-breakdown-row.is-manual-discount');
					if (manualRow) breakdown.insertBefore(longStayDiscountRow, manualRow);
					else if (totalRow) breakdown.insertBefore(longStayDiscountRow, totalRow);
					else breakdown.appendChild(longStayDiscountRow);
				}
				const label = longStayDiscountRow.querySelector('span');
				const value = longStayDiscountRow.querySelector('strong');
				if (label) {
					label.textContent = 'تخفیف اقامت طولانی' +
						(longStayDiscountPercentage > 0 ? ' (' + toPersianDigits(longStayDiscountPercentage) + '٪)' : '');
				}
				if (value) {
					value.textContent = '−' + toPersianDigits(longStayDiscountTotal.toLocaleString('en-US')) + ' تومان';
				}
			} else if (longStayDiscountRow) {
				longStayDiscountRow.remove();
			}
			let discountRow = breakdown.querySelector('.mtal-breakdown-row.is-manual-discount');
			if (discountTotal > 0) {
				if (!discountRow) {
					discountRow = document.createElement('div');
					discountRow.className = 'mtal-breakdown-row is-manual-discount';
					const label = document.createElement('span');
					label.textContent = 'تخفیف دستی';
					const value = document.createElement('strong');
					value.setAttribute('dir', 'rtl');
					discountRow.appendChild(label);
					discountRow.appendChild(value);
					if (totalRow) breakdown.insertBefore(discountRow, totalRow);
					else breakdown.appendChild(discountRow);
				}
				const discountValue = discountRow.querySelector('strong');
				if (discountValue) {
					discountValue.textContent = '−' + toPersianDigits(discountTotal.toLocaleString('en-US')) + ' تومان';
				}
			} else if (discountRow) {
				discountRow.remove();
			}
			let periodicRow = breakdown.querySelector('.mtal-breakdown-row.is-periodic-discount');
			if (periodicDiscountTotal > 0) {
				if (!periodicRow) {
					periodicRow = document.createElement('div');
					periodicRow.className = 'mtal-breakdown-row is-periodic-discount';
					const label = document.createElement('span');
					label.textContent = 'تخفیف دوره‌ای' + (periodicCampaignTitles.length ? ' (' + periodicCampaignTitles.join('، ') + ')' : '');
					const value = document.createElement('strong');
					value.setAttribute('dir', 'rtl');
					periodicRow.appendChild(label);
					periodicRow.appendChild(value);
					if (totalRow) breakdown.insertBefore(periodicRow, totalRow);
					else breakdown.appendChild(periodicRow);
				}
				const periodicValue = periodicRow.querySelector('strong');
				if (periodicValue) periodicValue.textContent = '−' + toPersianDigits(periodicDiscountTotal.toLocaleString('en-US')) + ' تومان';
			} else if (periodicRow) {
				periodicRow.remove();
			}
		};
		update();
		return update;
	}

	function formatDateForDisplay(date, cal) {
		if (!date) return '';
		const value = date.jy + '/' + String(date.jm).padStart(2, '0') + '/' + String(date.jd).padStart(2, '0');
		const formattedDate = value.replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
		// Reuse the calendar's own Jalali weekday formatter without changing stored dates.
		const rangeText = cal && typeof cal.buildPayload === 'function'
			? cal.buildPayload(date, null).rangeText
			: '';
		const weekdayMatch = rangeText.match(/تاریخ ورود:\s*(\S+)/);
		return (weekdayMatch ? weekdayMatch[1] + ' ' : '') + formattedDate;
	}

	function buildGuestCounterBox(host, cal, maxGuests) {
		const showCounter = host.getAttribute('data-mtal-show-guests') !== '0';
		if (!showCounter) return;

		const existing = host.querySelector('.mtal-guests-box:not(.is-inside-modal)');
		if (existing) existing.remove();

		const box = document.createElement('div');
		box.className = 'mtal-guests-box';
		box.setAttribute('dir', 'rtl');

		const infoWrap = document.createElement('div');
		infoWrap.className = 'mtal-guests-info';
		infoWrap.innerHTML = `
			<span class="mtal-guests-icon" aria-hidden="true">👥</span>
			<div class="mtal-guests-texts">
				<span class="mtal-guests-title">تعداد مسافران</span>
				<span class="mtal-guests-sub mtal-guests-count-label">${toPersianDigits(cal.guestsCount)} نفر</span>
			</div>
		`;

		const controlsWrap = document.createElement('div');
		controlsWrap.className = 'mtal-guests-controls';

		const plusBtn = document.createElement('button');
		plusBtn.type = 'button';
		plusBtn.className = 'mtal-qty-btn mtal-qty-plus';
		plusBtn.setAttribute('aria-label', 'افزایش تعداد مسافران');
		plusBtn.textContent = '+';

		const valSpan = document.createElement('span');
		valSpan.className = 'mtal-qty-val';
		valSpan.textContent = toPersianDigits(cal.guestsCount);

		const minusBtn = document.createElement('button');
		minusBtn.type = 'button';
		minusBtn.className = 'mtal-qty-btn mtal-qty-minus';
		minusBtn.setAttribute('aria-label', 'کاهش تعداد مسافران');
		minusBtn.textContent = '−';

		const getCurrentMaxGuests = () => resolveSuiteMaxCapacity(host, maxGuests);
		function refreshCounterUI() {
			valSpan.textContent = toPersianDigits(cal.guestsCount);
			const lbl = box.querySelector('.mtal-guests-count-label');
			if (lbl) {
				lbl.textContent = `${toPersianDigits(cal.guestsCount)} نفر`;
			}
			minusBtn.disabled = cal.interactionLocked || cal.guestsCount <= 1;
			plusBtn.disabled = cal.interactionLocked || cal.guestsCount >= getCurrentMaxGuests();
		}
		// Keep this external counter in sync when availability or booking locks change.
		host._mtalRefreshGuestCounter = refreshCounterUI;

		plusBtn.addEventListener('click', () => {
			if (cal.guestsCount < getCurrentMaxGuests()) {
				cal.setGuestsCount(cal.guestsCount + 1, { notify: true });
				refreshCounterUI();
			}
		});

		minusBtn.addEventListener('click', () => {
			if (cal.guestsCount > 1) {
				cal.setGuestsCount(cal.guestsCount - 1, { notify: true });
				refreshCounterUI();
			}
		});

		controlsWrap.appendChild(plusBtn);
		controlsWrap.appendChild(valSpan);
		controlsWrap.appendChild(minusBtn);

		box.appendChild(infoWrap);
		box.appendChild(controlsWrap);

		host.appendChild(box);
		refreshCounterUI();

		const container = host.closest('form, .elementor-widget, .jet-listing-grid__item') || document;
		const qtyInputs = container.querySelectorAll('#form-field-mtal_qty, input[name*="mtal_qty"]');
		qtyInputs.forEach((input) => {
			input.setAttribute('min', '1');
			input.setAttribute('max', String(maxGuests));
			const onExternalQty = () => {
				if (cal.interactionLocked) {
					input.value = String(cal.guestsCount);
					return;
				}
				let v = parsePositiveInt(input.value, NaN);
				if (Number.isNaN(v)) return;
				if (v > maxGuests) v = maxGuests;
				if (v < 1) v = 1;
				input.value = String(v);
				cal.setGuestsCount(v, { notify: true });
				refreshCounterUI();
			};
			input.addEventListener('input', onExternalQty);
			input.addEventListener('change', onExternalQty);
		});
	}

	function findBookingForm(host) {
		const directForm = host.closest('form');
		if (directForm) return directForm;

		const suiteId = host.getAttribute('data-mtal-post-id') || '';
		const scope = host.closest('.e-con, .elementor-section, .elementor-column, .elementor-widget-wrap, .elementor') || document;
		const forms = Array.from(scope.querySelectorAll('form.elementor-form, form'));
		const candidates = forms.length ? forms : Array.from(document.querySelectorAll('form.elementor-form, form'));
		if (!candidates.length) return null;

		const scored = candidates.map((form) => {
			let score = 0;
			if (form.querySelector('#form-field-mtal_qty, input[name*="mtal_qty"]')) score += 4;
			if (form.querySelector('#form-field-checkin_checkout, input[name*="checkin_checkout"], input[name*="date"]')) score += 2;
			const idField = form.querySelector('#form-field-mtal_post_id, input[name="form_fields[mtal_post_id]"]');
			if (suiteId && idField && String(idField.value) === String(suiteId)) score += 8;
			return { form, score };
		}).sort((a, b) => b.score - a.score);
		return scored[0] && scored[0].score > 0 ? scored[0].form : null;
	}

	function getRequiredFieldLabel(field) {
		const group = field.closest('.elementor-field-group');
		const label = group && group.querySelector('label');
		return label ? label.textContent.replace(/[*：:]/g, '').trim() : (field.getAttribute('placeholder') || field.name || 'یک فیلد ضروری');
	}

	function validateBookingForm(form, host, cal) {
		const missing = [];
		if (!cal.startDate || !cal.endDate || !cal.isRangeAllowed(cal.startDate, cal.endDate)) {
			missing.push('تاریخ ورود و خروج');
		}
		if (!form) missing.push('فرم رزرو');
		if (form) {
			const fields = Array.from(form.querySelectorAll('input[required], select[required], textarea[required]'));
			fields.forEach((field) => {
				if (field.disabled || field.type === 'hidden' || field.type === 'submit' || field.type === 'button' || !field.getClientRects().length) return;
				if (field.type === 'checkbox' || field.type === 'radio') {
					const group = form.querySelectorAll('[name="' + CSS.escape(field.name) + '"]');
					if (Array.from(group).some((item) => item.checked)) return;
				} else if (String(field.value || '').trim() !== '' && field.checkValidity()) {
					return;
				}
				const label = getRequiredFieldLabel(field);
				if (!missing.includes(label)) missing.push(label);
			});
			if (!form.checkValidity() && !missing.length) missing.push('اطلاعات فرم را بررسی کنید');
		}
		return missing;
	}

	function buildCalendarBookingAction(host, cal, groupKey) {
		const wrap = document.createElement('div');
		wrap.className = 'mtal-booking-action';
		wrap.setAttribute('dir', 'rtl');

		const message = document.createElement('div');
		message.className = 'mtal-booking-form-hint';
		message.setAttribute('role', 'status');
		message.setAttribute('aria-live', 'polite');

		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'mtal-cal-confirm-btn mtal-booking-submit';
		button.textContent = 'ارسال درخواست رزرو';
		button.disabled = true;

		const paymentButton = document.createElement('button');
		paymentButton.type = 'button';
		paymentButton.className = 'mtal-booking-payment-button';
		paymentButton.textContent = 'پرداخت و نهایی‌سازی رزرو';
		paymentButton.hidden = true;
		paymentButton.style.cssText = 'display:none;width:100%;margin-top:10px;padding:12px 18px;border:0;border-radius:10px;background:#198754;color:#fff;font-weight:700;cursor:pointer;';
		paymentButton._mtalPaymentUrl = '';
		paymentButton.addEventListener('click', () => {
			if (paymentButton._mtalPaymentUrl) window.location.assign(paymentButton._mtalPaymentUrl);
		});

		const form = findBookingForm(host);
		if (form) {
			form._mtalCalendarHost = host;
			form._mtalBookingForm = form;
			host._mtalBookingForm = form;
			form._mtalBookingActionButton = button;
			form._mtalBookingPaymentButton = paymentButton;
		}
		let bookingSubmitted = (() => {
			try {
				const active = JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null');
				return Boolean(active && active.orderId && active.token && Number(active.deadline) > Date.now() && (!active.postId || String(active.postId) === String(host.getAttribute('data-mtal-post-id') || '')));
			} catch (e) { return false; }
		})();
		if (form) {
			form._mtalBookingSubmitted = bookingSubmitted;
			form._mtalBookingFinalized = false;
		}
		function refreshState() {
			bookingSubmitted = Boolean(form && form._mtalBookingSubmitted);
			if (bookingSubmitted) {
				button.classList.remove('mtal-login');
				button.disabled = false;
				button.textContent = 'لغو درخواست رزرو';
				button.classList.add('is-cancel-action');
				message.textContent = 'درخواست شما در حال بررسی است؛ در صورت تمایل می‌توانید آن را لغو کنید.';
				return;
			}
			button.textContent = 'ارسال درخواست رزرو';
			// Let the site's SMS login plugin open its modal on this same page.
			if (isGuestUser) {
				button.classList.add('mtal-login');
				button.disabled = false;
				message.textContent = 'برای ثبت درخواست رزرو، ابتدا وارد حساب کاربری شوید یا ثبت‌نام کنید.';
				return;
			}
			button.classList.remove('mtal-login');
			const missing = validateBookingForm(form, host, cal);
			const payload = host._mtalLatestPayload || cal.buildPayload(cal.startDate, cal.endDate);
			const priceReady = Boolean(payload && Number(payload.totalPrice) > 0);
			const ready = Boolean(form && missing.length === 0 && priceReady);
			button.disabled = !ready;
			if (!form) {
				message.textContent = 'فرم رزرو مرتبط پیدا نشد؛ فرم المنتور و فیلد تعداد نفرات را بررسی کنید.';
			} else if (missing.length) {
				message.textContent = 'برای فعال شدن ارسال، این موارد را تکمیل کنید: ' + missing.join('، ') + (priceReady ? '' : '، محاسبه مبلغ رزرو');
			} else if (!priceReady) {
				message.textContent = 'لطفاً منتظر بمانید تا مبلغ رزرو محاسبه شود.';
			} else {
				message.textContent = 'اطلاعات کامل است؛ می‌توانید درخواست رزرو را ارسال کنید.';
			}
		}
		button.addEventListener('click', () => {
			// Guests may browse the calendar, but must sign in before submitting a booking.
			if (isGuestUser && !(form && form._mtalBookingSubmitted)) {
				// The mtal-login class is handled by the SMS login plugin.
				// Keep the visitor on this page; server-side login enforcement remains active.
				return;
			}
			// Keep the click handler in sync with the form state set by startBookingCountdown.
			// This ensures the very first click after a successful booking enters the cancel flow.
			if (bookingSubmitted || (form && form._mtalBookingSubmitted)) {
				bookingSubmitted = true;
				const saved = (() => { try { return JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null'); } catch(e) { return null; } })();
				if (!saved || !saved.orderId || !saved.token || !cfg.ajaxUrl) { message.textContent = 'اطلاعات امن درخواست برای لغو پیدا نشد؛ صفحه را تازه‌سازی کنید.'; return; }
				button.disabled = true;
				button.classList.add('is-cancelling');
				button.setAttribute('aria-busy', 'true');
				button.textContent = 'در حال لغو...';
				message.textContent = 'درخواست لغو شما در حال ارسال به سرور است؛ لطفاً کمی صبر کنید.';
				// به محض کلیک، شمارش سبز متوقف و همان محل به لودر تبدیل می‌شود.
				const countdown = form && form._mtalBookingCountdown;
				if (countdown) {
					if (countdown._mtalInterval) window.clearInterval(countdown._mtalInterval);
					if (countdown._mtalStatusInterval) window.clearInterval(countdown._mtalStatusInterval);
					countdown.classList.remove('is-final-status', 'is-rejected');
					countdown.classList.add('is-cancelling');
					countdown.textContent = 'در حال لغو درخواست...';
				}
				const fd = new FormData(); fd.append('action', 'mtal_booking_cancel'); fd.append('order_id', saved.orderId); fd.append('token', saved.token);
				fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).then(result => {
					button.classList.remove('is-cancelling');
					button.removeAttribute('aria-busy');
					if (!result || !result.success) {
						button.disabled = false; button.textContent = 'لغو درخواست رزرو';
						if (countdown) {
							countdown.classList.remove('is-cancelling');
							startBookingCountdown(form, { data: { mtal_booking_order_id: saved.orderId, mtal_booking_access_token: saved.token, mtal_booking_expires_at: Math.floor(Number(saved.deadline) / 1000) } });
						}
						message.textContent = result && result.data && result.data.message ? result.data.message : 'لغو درخواست انجام نشد؛ دوباره تلاش کنید.';
						return;
					}
					if (countdown) {
						countdown.classList.remove('is-cancelling');
						countdown.classList.add('is-final-status', 'is-rejected');
						countdown.textContent = result.data.message || 'درخواست شما لغو شد و تاریخ‌های انتخابی آزاد شدند.';
					}
					message.textContent = result.data.message || 'درخواست شما لغو شد.';
					// Refresh the calendar immediately; do not wait for the periodic availability poll.
					if (typeof refreshServerAvailability === 'function') refreshServerAvailability();
					bookingSubmitted = false;
					if (form) { form._mtalBookingSubmitted = false; form._mtalBookingFinalized = false; }
					button.classList.remove('is-cancel-action');
					// Clear the cancelled stay from every synchronized calendar and its persisted state.
					const synchronizedCalendars = instancesByKey.get(host._mtalGroupKey || groupKey) || [];
					synchronizedCalendars.forEach((item) => {
						unlockBookingSelection(item.host, form);
						item.cal.clear({ notify: true });
						item.cal.setGuestsCount(item.cal.baseCapacity, { notify: true });
					});
					try {
						window.localStorage.removeItem('mtal_booking_active_request');
						if (saved.orderId) window.localStorage.removeItem('mtal_booking_deadline_' + saved.orderId);
						synchronizedCalendars.forEach((item) => {
							window.localStorage.removeItem(item.storageKey);
							window.localStorage.removeItem(item.guestsStorageKey);
						});
					} catch (e) {}
					button.textContent = 'ارسال درخواست رزرو';
					refreshState();
				}).catch(() => {
					button.classList.remove('is-cancelling'); button.removeAttribute('aria-busy');
					button.disabled = false; button.textContent = 'لغو درخواست رزرو';
					if (countdown) {
						countdown.classList.remove('is-cancelling');
						startBookingCountdown(form, { data: { mtal_booking_order_id: saved.orderId, mtal_booking_access_token: saved.token, mtal_booking_expires_at: Math.floor(Number(saved.deadline) / 1000) } });
					}
					message.textContent = 'ارتباط با سرور برقرار نشد؛ دوباره تلاش کنید.';
				});
				return;
			}
			refreshState();
			if (button.disabled || !form) return;
			if (typeof form.requestSubmit === 'function') form.requestSubmit();
			else form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		});
		if (form) {
			['input', 'change', 'keyup'].forEach((eventName) => {
				form.addEventListener(eventName, refreshState);
			});
			form.addEventListener('submit', (event) => {
				if (bookingSubmitted) {
					event.preventDefault();
					event.stopImmediatePropagation();
					return;
				}
				const missing = validateBookingForm(form, host, cal);
				const payload = host._mtalLatestPayload || cal.buildPayload(cal.startDate, cal.endDate);
				if (missing.length || !payload || !(Number(payload.totalPrice) > 0)) {
					event.preventDefault();
					event.stopImmediatePropagation();
					refreshState();
				}
			}, true);
			if (form.classList.contains('mtal-booking-native-form') && !form.dataset.mtalNativeSubmitBound) {
				form.dataset.mtalNativeSubmitBound = '1';
				form.addEventListener('submit', (event) => {
					event.preventDefault();
					if (form._mtalNativeSubmitting || form._mtalBookingSubmitted) return;
					const nonceField = form.querySelector('[name="mtal_booking_form_nonce"]');
					const suiteField = form.querySelector('#form-field-mtal_post_id');
					const dateField = form.querySelector('#form-field-checkin_checkout');
					const guestsField = form.querySelector('#form-field-mtal_qty');
					if (!cfg.ajaxUrl || !nonceField || !nonceField.value || !suiteField || !dateField || !guestsField) {
						message.textContent = 'فرم مستقل رزرو کامل بارگذاری نشده است؛ صفحه را تازه‌سازی کنید.';
						return;
					}
					const request = new FormData();
					request.append('action', 'mtal_submit_booking');
					request.append('nonce', nonceField.value);
					request.append('suite_id', suiteField.value);
					request.append('checkin_checkout', dateField.value);
					request.append('mtal_qty', guestsField.value);
					form._mtalNativeSubmitting = true;
					button.disabled = true;
					button.textContent = 'در حال ثبت درخواست...';
					message.textContent = 'درخواست رزرو در حال بررسی و ثبت امن در سرور است.';
					fetch(cfg.ajaxUrl, { method: 'POST', body: request, credentials: 'same-origin' })
						.then((response) => response.json())
						.then((result) => {
							form._mtalNativeSubmitting = false;
							if (!result || !result.success || !startBookingCountdown(form, result)) {
								button.disabled = false;
							refreshState();
							message.textContent = result && result.data && result.data.message
								? result.data.message
								: 'ثبت درخواست انجام نشد؛ لطفاً دوباره تلاش کنید.';
								return;
							}
							refreshState();
							if (typeof refreshServerAvailability === 'function') refreshServerAvailability();
						})
						.catch(() => {
							form._mtalNativeSubmitting = false;
							button.disabled = false;
							refreshState();
							message.textContent = 'ارتباط با سرور برقرار نشد؛ وضعیت رزرو را بررسی و سپس دوباره تلاش کنید.';
						});
				}, false);
			}
			host.addEventListener('mtal:bookingFinalized', (event) => {
				const status = event.detail && event.detail.status;
				if (status === 'cancelled') {
					bookingSubmitted = false;
					form._mtalBookingSubmitted = false;
					form._mtalBookingFinalized = false;
					button.classList.remove('is-cancel-action');
					// Reset every calendar linked to this suite as soon as cancellation is final.
					const synchronizedCalendars = instancesByKey.get(host._mtalGroupKey || groupKey) || [];
					synchronizedCalendars.forEach((item) => {
						unlockBookingSelection(item.host, form);
						item.cal.clear({ notify: true });
						item.cal.setGuestsCount(item.cal.baseCapacity, { notify: true });
					});
					try {
						window.localStorage.removeItem('mtal_booking_active_request');
						synchronizedCalendars.forEach((item) => {
							window.localStorage.removeItem(item.storageKey);
							window.localStorage.removeItem(item.guestsStorageKey);
						});
					} catch (e) {}
					button.textContent = 'ارسال درخواست رزرو';
					refreshState();
				} else {
					bookingSubmitted = true;
					form._mtalBookingSubmitted = true;
					form._mtalBookingFinalized = true;
					button.classList.remove('is-cancel-action');
					button.disabled = true;
					button.textContent = 'درخواست رزرو نهایی شد';
					message.textContent = event.detail && event.detail.message ? event.detail.message : 'وضعیت درخواست رزرو نهایی شده است.';
				}
			});
		}
		host.addEventListener('mtal:calendarChange', refreshState);
		host.addEventListener('mtal:serverPriceCalculated', (event) => {
			if (host._mtalLatestPayload) host._mtalLatestPayload.totalPrice = Number(event.detail && event.detail.totalPrice) || 0;
			if (host._mtalLatestPayload && typeof host._mtalUpdateStaySummary === 'function') host._mtalUpdateStaySummary(host._mtalLatestPayload);
			refreshState();
		});
		host.addEventListener('mtal:serverPriceError', refreshState);
		wrap.appendChild(button);
		wrap.appendChild(paymentButton);
		wrap.appendChild(message);
		host.appendChild(wrap);
		refreshState();
	}

	function initCalendarHosts(root = document) {
		const scope = root && root.jquery ? root[0] : root;
		const selector = '.mtal-cal-inline-host:not([data-mtal-initialized="1"]), .mtal-cal-modal-host:not([data-mtal-initialized="1"])';
		const hosts = [];
		if (scope && scope.matches && scope.matches(selector)) hosts.push(scope);
		if (scope && scope.querySelectorAll) hosts.push(...scope.querySelectorAll(selector));

		hosts.forEach((host) => {

			const modeAttr = host.getAttribute('data-mtal-mode');
			const mode = VALID_MODES.includes(modeAttr) ? modeAttr : 'inline';
			const mountEl = host.querySelector('.mtal-cal-inline-mount') || host;
			const targetSelector = host.getAttribute('data-mtal-target') || '';
			const baseScope = host.getAttribute('data-mtal-storage-scope') || 'global';
			const triggerLabel = host.getAttribute('data-mtal-trigger-label') || 'انتخاب تاریخ سفر';
			const attrMax = parsePositiveInt(host.getAttribute('data-mtal-max-months'), NaN);
			const maxMonths = !Number.isNaN(attrMax) ? Math.max(1, Math.min(3, attrMax)) : globalMaxMonths;
			let postId = parsePositiveInt(host.getAttribute('data-mtal-post-id') || cfg.postId, 0);
			// Each suite needs isolated date/guest persistence and sibling synchronization.
			let scope = `${baseScope}::suite-${postId || 'unknown'}`;

			const blockedDates = parseJsonAttr(host.getAttribute('data-mtal-blocked-dates'), cfg.blockedDates || []);
			const holidayDates = parseJsonAttr(host.getAttribute('data-mtal-holiday-dates'), cfg.holidayDates || []);
			const manualPrices = parseJsonAttr(host.getAttribute('data-mtal-manual-prices'), cfg.manualPrices || {});
			const periodicDiscountCampaigns = parseJsonAttr(
				host.getAttribute('data-mtal-periodic-campaigns'),
				cfg.periodicDiscountCampaigns || []
			);
			const regularPrice = parsePositiveInt(
				host.getAttribute('data-mtal-regular-price') || cfg.regularPrice,
				0
			);
			const weekendPrice = parsePositiveInt(
				host.getAttribute('data-mtal-weekend-price') || cfg.weekendPrice,
				0
			);

			let baseCapacity = Math.max(
				1,
				parsePositiveInt(host.getAttribute('data-mtal-base-capacity') || cfg.baseCapacity, 2)
			);
			const extraGuestPrice = Math.max(
				0,
				parsePositiveInt(
					host.getAttribute('data-mtal-extra-guest-price') ||
						cfg.extraGuestPrice ||
						cfg.extra_guest_price,
					0
				)
			);
			let maxGuests = resolveSuiteMaxCapacity(host, cfg.maxGuests || 5);

			let groupKey = `${scope}::${targetSelector}`;
			let storageKey = getStorageKey(scope, targetSelector);
			let guestsStorageKey = getGuestsStorageKey(scope, targetSelector);
			host._mtalGroupKey = groupKey;

			const savedGuests = parsePositiveInt(readPersistedValue(guestsStorageKey), 0);
			const initialGuests = Math.min(
				maxGuests,
				Math.max(
					1,
					savedGuests > 0
						? savedGuests
						: parsePositiveInt(host.getAttribute('data-mtal-guests') || cfg.guestsCount, baseCapacity)
				)
			);

			const openGuestModalAfterCheckout =
				host.getAttribute('data-mtal-guest-modal-on-checkout') !== '0';

			let updateExternalDateFields = null;
			let updateExternalStaySummary = null;

			const initialAvailabilityPending = Boolean(cfg.ajaxUrl && postId && !isElementorEditorPreview());
			const cal = new window.MTALPersianCalendar({
				mode,
				context: 'customer_booking',
				browseHorizon: 'limited',
				selectionPolicy: 'limited',
				visibleMonthCount: mode === 'modal_3months' ? 3 : (mode === 'inline_2col' || mode === 'inline_responsive' ? 2 : 1),
				mountEl,
				triggerLabel,
				maxMonths,
				blockedDates,
				holidayDates,
				manualPrices,
				periodicDiscountCampaigns,
				regularPrice,
				weekendPrice,
				baseCapacity,
				extraGuestPrice,
				guestsCount: initialGuests,
				onChange(payload) {
					if (isElementorEditorPreview()) return;
					host._mtalLatestPayload = payload;
					if (payload && payload.checkIn && payload.checkOut && cfg.ajaxUrl && postId) {
						payload.totalPrice = 0;
						delete payload.serverPricing;
						if (updateExternalDateFields) updateExternalDateFields(payload);
						if (updateExternalStaySummary) updateExternalStaySummary(payload);
						const requestId = (host._mtalPriceRequestId || 0) + 1;
						host._mtalPriceRequestId = requestId;
						payload.totalPrice = 0;
						syncAllHiddenFormFields(host, cal, payload);
						const fd = new FormData();
						fd.append('action', 'mtal_calculate_suite_price');
						fd.append('nonce', cfg.nonce || '');
						fd.append('post_id', String(postId));
						fd.append('check_in', payload.checkInSlash || '');
						fd.append('check_out', payload.checkOutSlash || '');
						fd.append('guests', String(cal.guestsCount || 1));
						fd.append('max_months', String(maxMonths));
						const activeBooking = getActiveBookingForSuite(postId);
						if (activeBooking) {
							fd.append('order_id', String(activeBooking.orderId));
							fd.append('token', String(activeBooking.token));
						}
						fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
							.then((response) => response.json())
							.then((result) => {
								if (host._mtalPriceRequestId !== requestId) return;
								if (!result || !result.success || !result.data) {
									payload.totalPrice = 0;
									const totalValue = host.querySelector('.mtal-pricing-breakdown .mtal-breakdown-row.is-total strong');
									if (totalValue) totalValue.textContent = 'محاسبه قیمت ناموفق بود؛ دوباره تلاش کنید';
									host.dispatchEvent(new CustomEvent('mtal:serverPriceError', { detail: result && result.data ? result.data : {}, bubbles: true }));
									return;
								}
								payload.totalPrice = Number(result.data.totalPrice) || 0;
								payload.serverPricing = result.data;
								if (updateExternalStaySummary) updateExternalStaySummary(payload);
								syncAllHiddenFormFields(host, cal, payload);
								syncSiblings(groupKey, cal, payload, storageKey, guestsStorageKey);
								host.dispatchEvent(new CustomEvent('mtal:serverPriceCalculated', { detail: result.data, bubbles: true }));
							})
							.catch(() => {
								if (host._mtalPriceRequestId !== requestId) return;
								payload.totalPrice = 0;
								const totalValue = host.querySelector('.mtal-pricing-breakdown .mtal-breakdown-row.is-total strong');
								if (totalValue) totalValue.textContent = 'محاسبه قیمت ناموفق بود؛ دوباره تلاش کنید';
								host.dispatchEvent(new CustomEvent('mtal:serverPriceError', { detail: { message: 'محاسبه مبلغ در سرور انجام نشد.' }, bubbles: true }));
							});
					} else {
						if (updateExternalDateFields) updateExternalDateFields(payload);
						if (updateExternalStaySummary) updateExternalStaySummary(payload);
						host._mtalPriceRequestId = (host._mtalPriceRequestId || 0) + 1;
						syncAllHiddenFormFields(host, cal, payload);
					}
					syncSiblings(groupKey, cal, payload, storageKey, guestsStorageKey);
					syncHostCounterDisplay(host, cal.guestsCount);

					host.dispatchEvent(
						new CustomEvent('mtal:calendarChange', {
							detail: payload,
							bubbles: true,
						})
					);
				},
				onRangeCompleted(payload) {
					if (isElementorEditorPreview()) return;
					if (cal.interactionLocked || !openGuestModalAfterCheckout || !payload || !payload.checkOut) return;
					window.setTimeout(() => {
						openGuestModalForHost(host, cal, maxGuests, (selectedCount) => {
							cal.setGuestsCount(selectedCount, { notify: true });
							syncHostCounterDisplay(host, selectedCount);
						});
					}, 180);
				},
			});
			if (initialAvailabilityPending && typeof cal.setInteractionLocked === 'function') {
				cal.setInteractionLocked(true);
			}

			host.setAttribute('data-mtal-initialized', '1');
			host._mtalCalendarInstance = cal;
			updateExternalDateFields = buildExternalDateFields(host, cal);
			buildGuestCounterBox(host, cal, maxGuests);
			updateExternalStaySummary = buildExternalStaySummary(host, cal);
			host._mtalUpdateStaySummary = updateExternalStaySummary;
			if (cal.triggerBtnEl) cal.triggerBtnEl.remove();
			if (!isElementorEditorPreview()) {
				buildCalendarBookingAction(host, cal, groupKey);
			}

			const syncItem = { cal, targetSelector, storageKey, guestsStorageKey, host };
			const calendarEntry = {
				cal,
				postId,
				host,
				maxGuests,
				syncItem,
				awaitingAvailability: initialAvailabilityPending,
				pendingRange: null,
				switchSuite(nextPostId, rules) {
					const nextId = parsePositiveInt(nextPostId, 0);
					if (!nextId || !rules || typeof rules !== 'object') return false;

					const oldGroup = instancesByKey.get(groupKey) || [];
					const oldIndex = oldGroup.findIndex((item) => item.cal === cal);
					if (oldIndex >= 0) oldGroup.splice(oldIndex, 1);
					if (!oldGroup.length) instancesByKey.delete(groupKey);

					postId = nextId;
					baseCapacity = Math.max(1, parsePositiveInt(rules.baseCapacity, 2));
					maxGuests = Math.max(baseCapacity, parsePositiveInt(rules.maxCapacity, baseCapacity));
					scope = `${baseScope}::suite-${postId}`;
					groupKey = `${scope}::${targetSelector}`;
					storageKey = getStorageKey(scope, targetSelector);
					guestsStorageKey = getGuestsStorageKey(scope, targetSelector);
					host._mtalGroupKey = groupKey;
					host.setAttribute('data-mtal-post-id', String(postId));
					host.setAttribute('data-mtal-max-guests', String(maxGuests));
					host.setAttribute('data-mtal-base-capacity', String(baseCapacity));
					if (typeof host._mtalRefreshGuestCounter === 'function') {
						host._mtalRefreshGuestCounter();
					}
					host.setAttribute('data-mtal-regular-price', String(parsePositiveInt(rules.regularPrice, 0)));
					host.setAttribute('data-mtal-weekend-price', String(parsePositiveInt(rules.weekendPrice, 0)));
				host.setAttribute('data-mtal-extra-guest-price', String(parsePositiveInt(rules.extraGuestPrice, 0)));
					host.setAttribute('data-mtal-blocked-dates', JSON.stringify(rules.blockedDates || []));
					host.setAttribute('data-mtal-holiday-dates', JSON.stringify(rules.holidayDates || []));
					host.setAttribute('data-mtal-manual-prices', JSON.stringify(rules.manualPrices || {}));
					host.setAttribute('data-mtal-periodic-campaigns', JSON.stringify(rules.periodicDiscountCampaigns || []));
					if (host._mtalBookingForm) {
						host._mtalBookingForm.querySelectorAll('#form-field-mtal_qty, input[name*="mtal_qty"]').forEach((input) => {
							input.setAttribute('min', '1');
							input.setAttribute('max', String(maxGuests));
						});
					}

					cal.clear({ notify: false });
					cal.updateRules(rules);
					cal.setGuestsCount(baseCapacity, { notify: false });

					syncItem.storageKey = storageKey;
					syncItem.guestsStorageKey = guestsStorageKey;
					if (!instancesByKey.has(groupKey)) instancesByKey.set(groupKey, []);
					instancesByKey.get(groupKey).push(syncItem);
					calendarEntry.postId = postId;
					calendarEntry.maxGuests = maxGuests;
					calendarEntry.groupKey = groupKey;
					syncAllHiddenFormFields(host, cal, cal.buildPayload(null, null));
					return true;
				}
			};
			calendarEntry.groupKey = groupKey;
			calendarEntries.push(calendarEntry);

			if (!instancesByKey.has(groupKey)) {
				instancesByKey.set(groupKey, []);
			}
			instancesByKey.get(groupKey).push(syncItem);

			// Keep the active booking's dates and guest count visible until its deadline/status ends.
			try {
				const activeBooking = JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null');
				if (activeBooking && Number(activeBooking.deadline) > Date.now() &&
					(!activeBooking.postId || String(activeBooking.postId) === String(postId))) {
					if (activeBooking.checkIn && activeBooking.checkOut) {
						const persistedRange = activeBooking.checkIn + ' - ' + activeBooking.checkOut;
						savePersistedValue(storageKey, persistedRange);
					}
					if (activeBooking.guests) {
						savePersistedValue(guestsStorageKey, activeBooking.guests);
						const restoredGuests = Math.min(maxGuests, Math.max(1, parsePositiveInt(activeBooking.guests, initialGuests)));
						if (restoredGuests !== cal.guestsCount) cal.setGuestsCount(restoredGuests, { notify: true });
					}
				}
			} catch (e) {}
			let savedRaw = readPersistedValue(storageKey);
			if (!savedRaw && targetSelector) {
				const targetEl = document.querySelector(targetSelector);
				if (targetEl && 'value' in targetEl && targetEl.value) {
					savedRaw = targetEl.value;
				}
			}

			if (savedRaw) {
				const parsed = parseRangeString(savedRaw);
				if (parsed && parsed.start) {
					if (calendarEntry.awaitingAvailability) {
						calendarEntry.pendingRange = parsed;
					} else {
						cal.setRange(parsed.start, parsed.end, {
							notify: true,
							syncDraft: true,
						});
					}
				}
			} else {
				syncAllHiddenFormFields(host, cal, cal.buildPayload(null, null));
			}
		});
	}

	window.MTALBookingBridge = {
		connectDisplayCalendar(options = {}) {
			const referenceId = parsePositiveInt(options.postId, 0);
			const displayCal = options.calendar;
			if (!referenceId || !displayCal || !options.rules) return false;

			const candidates = calendarEntries.filter((entry) => entry.host && entry.host.isConnected);
			let target = null;
			if (options.targetSelector) {
				try {
					target = candidates.find((entry) =>
						entry.host.matches(options.targetSelector) || entry.host.closest(options.targetSelector)
					) || null;
				} catch (error) {
					return false;
				}
			} else {
				target = candidates[0] || null;
			}
			if (!target || !target.host._mtalBookingForm || target.host._mtalBookingForm._mtalBookingSubmitted) return false;
			if (Number(target.postId) !== referenceId) {
				if (!target.switchSuite(referenceId, options.rules)) return false;
				target.cal.clear({ notify: false });
			}

			const oldKey = displayCal._mtalBookingSyncGroupKey;
			if (oldKey && oldKey !== target.groupKey) {
				const oldGroup = instancesByKey.get(oldKey) || [];
				const oldIndex = oldGroup.findIndex((item) => item.cal === displayCal);
				if (oldIndex >= 0) oldGroup.splice(oldIndex, 1);
				if (!oldGroup.length) instancesByKey.delete(oldKey);
			}
			const group = instancesByKey.get(target.groupKey) || [];
			let displayItem = group.find((item) => item.cal === displayCal);
			if (!displayItem) {
				displayItem = {
					cal: displayCal,
					targetSelector: target.syncItem.targetSelector,
					storageKey: target.syncItem.storageKey,
					guestsStorageKey: target.syncItem.guestsStorageKey,
					host: null,
					onSync: options.onSync
				};
				group.push(displayItem);
				instancesByKey.set(target.groupKey, group);
			}
			displayItem.onSync = options.onSync;
			displayCal._mtalBookingSyncGroupKey = target.groupKey;
			return { target, displayItem };
		},
		syncDisplayRange(options = {}) {
			const connected = this.connectDisplayCalendar(options);
			if (!connected) return false;
			const target = connected.target;
			const payload = options.payload;
			if (payload && payload.checkIn) {
				target.cal.setRange(payload.checkIn, payload.checkOut, { notify: true, syncDraft: true });
			} else {
				target.cal.clear({ notify: true });
			}
			return true;
		},
		startFromDisplay(options = {}) {
			const referenceId = parsePositiveInt(options.postId, 0);
			const checkIn = options.checkIn;
			const checkOut = options.checkOut;
			if (!referenceId || !checkIn || !checkOut || !options.rules) return false;

			const candidates = calendarEntries.filter((entry) => entry.host && entry.host.isConnected);
			let target = null;
			if (options.targetSelector) {
				try {
					target = candidates.find((entry) => entry.host.matches(options.targetSelector) || entry.host.closest(options.targetSelector)) || null;
				} catch (error) {
					return false;
				}
				if (!target) return false;
			} else {
				target = candidates[0] || null;
			}
			if (!target || !target.host._mtalBookingForm) return false;
			if (target.host._mtalBookingForm._mtalBookingSubmitted) return false;
			if (!target.switchSuite(referenceId, options.rules)) return false;

			target.cal.setRange(checkIn, checkOut, { notify: true, syncDraft: true });
			target.host.scrollIntoView({ behavior: 'smooth', block: 'center' });
			window.setTimeout(() => {
				openGuestModalForHost(target.host, target.cal, target.maxGuests, (selectedCount) => {
					target.cal.setGuestsCount(selectedCount, { notify: true });
					syncHostCounterDisplay(target.host, selectedCount);
				});
			}, 550);
			return true;
		}
	};

	function initAdminHosts(root = document) {
		const adminHosts = root.querySelectorAll('.mtal-admin-cal-host:not([data-mtal-admin-init="1"])');
		if (!adminHosts.length) return;

		adminHosts.forEach((host) => {
			host.setAttribute('data-mtal-admin-init', '1');
			const mount = host.querySelector('.mtal-admin-cal-mount') || host;
			const postId = parsePositiveInt(host.getAttribute('data-mtal-suite-id') || host.getAttribute('data-mtal-post-id') || cfg.postId, 0);

			let blockedList = Array.isArray(parseJsonAttr(host.getAttribute('data-mtal-blocked-dates'), []))
				? [...parseJsonAttr(host.getAttribute('data-mtal-blocked-dates'), [])]
				: [];
			let holidayList = Array.isArray(parseJsonAttr(host.getAttribute('data-mtal-holiday-dates'), []))
				? [...parseJsonAttr(host.getAttribute('data-mtal-holiday-dates'), [])]
				: [];
			let reservedList = Array.isArray(parseJsonAttr(host.getAttribute('data-mtal-reserved-dates'), []))
				? [...parseJsonAttr(host.getAttribute('data-mtal-reserved-dates'), [])]
				: [];
			let manualPricesObj = Object.assign({}, parseJsonAttr(host.getAttribute('data-mtal-manual-prices'), {}));
			let periodicCampaigns = parseJsonAttr(host.getAttribute('data-mtal-periodic-campaigns'), []);
			const helperCal = new window.MTALPersianCalendar({
				mode: 'inline',
				context: 'manager_calendar_rules',
				browseHorizon: 'unbounded',
				selectionPolicy: 'unbounded',
				visibleMonthCount: 1,
				context: 'manager_calendar_rules',
				browseHorizon: 'unbounded',
				selectionPolicy: 'unbounded',
				visibleMonthCount: 1,
				mountEl: document.createElement('div'),
				blockedDates: blockedList,
				holidayDates: holidayList,
				manualPrices: manualPricesObj,
				periodicDiscountCampaigns: Array.isArray(periodicCampaigns) ? periodicCampaigns : [],
				regularPrice: parsePositiveInt(host.getAttribute('data-mtal-regular-price'), 0),
				weekendPrice: parsePositiveInt(host.getAttribute('data-mtal-weekend-price'), 0),
				baseCapacity: parsePositiveInt(host.getAttribute('data-mtal-base-capacity'), 2),
				extraGuestPrice: parsePositiveInt(host.getAttribute('data-mtal-extra-guest-price'), 0),
			});
			let actionMode = 'free';
			let selectedManualDate = '';
			let saveStatus = '';
			let saveStatusType = '';
			let isSaving = false;
			let viewYear = helperCal.today.jy;
			let viewMonth = helperCal.today.jm;

			function toSlash(d) {
				return helperCal.formatDateKey(d);
			}

			function isBlocked(s) {
				return blockedList.includes(s);
			}

			function isHoliday(s) {
				return holidayList.includes(s);
			}

			function isReserved(s) {
				return reservedList.includes(s);
			}

			function toggleItem(arr, s) {
				const idx = arr.indexOf(s);
				if (idx >= 0) {
					arr.splice(idx, 1);
				} else {
					arr.push(s);
					arr.sort();
				}
			}

			function getCurrentRulesPayload() {
				return {
					postId,
					blockedDates: [...blockedList],
					reservedDates: [...reservedList],
					holidayDates: [...holidayList],
					manualPrices: Object.assign({}, manualPricesObj),
				};
			}

			function renderAdminUI() {
				mount.innerHTML = '';
				const box = document.createElement('div');
				box.className = 'mtal-admin-panel';
				box.setAttribute('dir', 'rtl');

				const modeBar = document.createElement('div');
				modeBar.className = 'mtal-admin-modes';
				modeBar.innerHTML = `
					<button type="button" class="mtal-admin-mode-btn ${actionMode === 'free' ? 'is-active' : ''}" data-mode="free">تقویم آزاد</button>
					<button type="button" class="mtal-admin-mode-btn ${actionMode === 'toggle_block' ? 'is-active' : ''}" data-mode="toggle_block">بستن / باز کردن روز</button>
					<button type="button" class="mtal-admin-mode-btn ${actionMode === 'toggle_holiday' ? 'is-active' : ''}" data-mode="toggle_holiday">تعطیلات رسمی</button>
					<button type="button" class="mtal-admin-mode-btn ${actionMode === 'set_manual_price' ? 'is-active' : ''}" data-mode="set_manual_price">قیمت دستی روز</button>
				`;

				modeBar.querySelectorAll('.mtal-admin-mode-btn').forEach((btn) => {
					btn.addEventListener('click', () => {
						if (isSaving) return;
						actionMode = btn.getAttribute('data-mode');
						renderAdminUI();
					});
				});
				box.appendChild(modeBar);

				const modeHint = document.createElement('div');
				modeHint.className = 'mtal-admin-mode-hint';
				modeHint.textContent = actionMode === 'free'
					? 'تقویم در حالت آزاد است؛ انتخاب روزها هیچ تغییری ایجاد نمی‌کند.'
					: actionMode === 'toggle_block'
						? 'برای بستن یا آزاد کردن روز، روی تاریخ موردنظر کلیک کنید.'
						: actionMode === 'toggle_holiday'
							? 'برای علامت‌گذاری یا برداشتن تعطیلی، روی تاریخ موردنظر کلیک کنید.'
							: 'برای ثبت یا ویرایش قیمت دستی، روز موردنظر را انتخاب کنید.';
				box.appendChild(modeHint);

				const nav = document.createElement('div');
				nav.className = 'mtal-cal-header';
				const nextBtn = document.createElement('button');
				nextBtn.type = 'button';
				nextBtn.className = 'mtal-cal-nav';
				nextBtn.setAttribute('aria-label', 'ماه بعد');
				nextBtn.textContent = '›';
				nextBtn.addEventListener('click', () => {
					if (isSaving) return;
					const nextMonth = helperCal.addMonths(viewYear, viewMonth, 1);
					viewYear = nextMonth.jy;
					viewMonth = nextMonth.jm;
					renderAdminUI();
				});

				const title = document.createElement('div');
				title.className = 'mtal-cal-month-title';
				title.textContent = helperCal.getMonthTitle(viewYear, viewMonth);

				const prevBtn = document.createElement('button');
				prevBtn.type = 'button';
				prevBtn.className = 'mtal-cal-nav';
				prevBtn.setAttribute('aria-label', 'ماه قبل');
				prevBtn.textContent = '‹';
				prevBtn.addEventListener('click', () => {
					if (isSaving) return;
					const previousMonth = helperCal.addMonths(viewYear, viewMonth, -1);
					const minIdx = helperCal.today.jy * 12 + (helperCal.today.jm - 1);
					const previousIdx = previousMonth.jy * 12 + (previousMonth.jm - 1);
					if (previousIdx >= minIdx) {
						viewYear = previousMonth.jy;
						viewMonth = previousMonth.jm;
						renderAdminUI();
					}
				});

				nav.appendChild(prevBtn);
				nav.appendChild(title);
				nav.appendChild(nextBtn);
				box.appendChild(nav);

				const weekdayRow = document.createElement('div');
				weekdayRow.className = 'mtal-admin-weekdays';
				helperCal.getWeekdayLabels().forEach((label) => {
					const dayLabel = document.createElement('div');
					dayLabel.textContent = label;
					weekdayRow.appendChild(dayLabel);
				});
				box.appendChild(weekdayRow);

				const grid = document.createElement('div');
				grid.className = 'mtal-cal-days';
				const monthGridInfo = helperCal.getMonthGridInfo(viewYear, viewMonth);
				const gFirst = monthGridInfo.firstWeekday;
				const totalDays = monthGridInfo.totalDays;

				for (let i = 0; i < gFirst; i++) {
					const emp = document.createElement('div');
					emp.className = 'mtal-cal-day is-empty';
					grid.appendChild(emp);
				}

				for (let d = 1; d <= totalDays; d++) {
					const dObj = { jy: viewYear, jm: viewMonth, jd: d };
					const s = toSlash(dObj);
					const btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'mtal-cal-day';

					const dayNumber = document.createElement('span');
					dayNumber.className = 'mtal-day-num';
					dayNumber.textContent = helperCal.formatDayNumber(d);
					btn.appendChild(dayNumber);

					const past = helperCal.isPastDate(dObj);
					const reserved = isReserved(s);
					const blocked = isBlocked(s);
					if (blocked) btn.classList.add('is-blocked', 'is-disabled');
					if (reserved) {
						btn.classList.add('is-reserved', 'is-disabled');
						btn.disabled = true;
						btn.title = 'این شب به‌واسطه رزرو فعال یا نگهداری معتبر اشغال است.';
					}
					if (past) {
						btn.classList.add('is-past', 'is-disabled');
						btn.disabled = true;
						btn.title = 'تاریخ گذشته قابل ویرایش نیست.';
					}
					if (!past && (isHoliday(s) || helperCal.isHoliday(dObj))) btn.classList.add('is-holiday');
					if (!past && helperCal.isFriday(dObj)) btn.classList.add('is-friday');
					if (s === toSlash(helperCal.today)) btn.classList.add('is-today');
					if (!past && !reserved && manualPricesObj[s]) btn.classList.add('has-manual-price');

					if (reserved) {
						const reservedLabel = document.createElement('span');
						reservedLabel.className = 'mtal-day-status';
						reservedLabel.textContent = 'رزرو';
						btn.appendChild(reservedLabel);
					} else if (!past && !blocked) {
						const dayPrice = helperCal.getDayPrice(dObj);
						if (dayPrice.originalPrice && dayPrice.campaignDiscount > 0) {
							const originalTag = document.createElement('span');
							originalTag.className = 'mtal-day-price mtal-day-price-original';
							originalTag.textContent = helperCal.formatDayPrice(dayPrice.originalPrice, true);
							btn.appendChild(originalTag);
						}
						if (dayPrice.price > 0 || dayPrice.campaignDiscount > 0) {
							const priceTag = document.createElement('span');
							priceTag.className = 'mtal-day-price' + (dayPrice.campaignDiscount > 0 ? ' mtal-day-price-discounted' : '');
							priceTag.textContent = helperCal.formatDayPrice(dayPrice.price, dayPrice.campaignDiscount > 0);
							btn.appendChild(priceTag);
						}
					}

					btn.addEventListener('click', () => {
						if (isSaving || actionMode === 'free' || reserved || past) return;
						if (actionMode === 'toggle_block') {
							toggleItem(blockedList, s);
						} else if (actionMode === 'toggle_holiday') {
							toggleItem(holidayList, s);
							helperCal.updateRules({ holidayDates: holidayList });
						} else if (actionMode === 'set_manual_price') {
							selectedManualDate = s;
						}
						renderAdminUI();
					});

					grid.appendChild(btn);
				}

				box.appendChild(grid);

				const legend = document.createElement('div');
				legend.className = 'mtal-admin-legend';
				legend.innerHTML = `
					<span><i class="is-reserved"></i>رزرو فعال</span>
					<span><i class="is-blocked"></i>مسدود دستی</span>
					<span><i class="is-holiday"></i>تعطیل رسمی</span>
					<span><i class="has-manual-price"></i>قیمت دستی</span>
				`;
				box.appendChild(legend);

				if (actionMode === 'set_manual_price' && selectedManualDate) {
					const editor = document.createElement('div');
					editor.className = 'mtal-admin-manual-editor';
					const currentPrice = manualPricesObj[selectedManualDate] || '';
					editor.innerHTML = `
						<div class="mtal-admin-manual-title">قیمت دستی تاریخ ${selectedManualDate}</div>
						<label>قیمت این روز (تومان)
							<input type="text" inputmode="numeric" class="mtal-manual-price-input" value="${currentPrice ? Number(currentPrice).toLocaleString('en-US') : ''}" placeholder="مثلاً ۱٬۵۰۰٬۰۰۰">
						</label>
						<div class="mtal-admin-manual-actions">
							<button type="button" class="mtal-admin-manual-save">ثبت قیمت</button>
							<button type="button" class="mtal-admin-manual-remove">حذف قیمت دستی</button>
							<button type="button" class="mtal-admin-manual-cancel">انصراف</button>
						</div>
					`;
					const priceInput = editor.querySelector('.mtal-manual-price-input');
					priceInput.addEventListener('input', () => {
						const digits = priceInput.value.replace(/[^0-9۰-۹٠-٩]/g, '').replace(/[۰-۹]/g, d => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g, d => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));
						priceInput.value = digits ? Number(digits).toLocaleString('en-US') : '';
					});
					editor.querySelector('.mtal-admin-manual-save').addEventListener('click', () => {
						const amount = parsePositiveInt(priceInput.value, 0);
						if (amount > 0) manualPricesObj[selectedManualDate] = amount;
						else delete manualPricesObj[selectedManualDate];
						helperCal.updateRules({ manualPrices: manualPricesObj });
						selectedManualDate = '';
						renderAdminUI();
					});
					editor.querySelector('.mtal-admin-manual-remove').addEventListener('click', () => {
						delete manualPricesObj[selectedManualDate];
						helperCal.updateRules({ manualPrices: manualPricesObj });
						selectedManualDate = '';
						renderAdminUI();
					});
					editor.querySelector('.mtal-admin-manual-cancel').addEventListener('click', () => {
						selectedManualDate = '';
						renderAdminUI();
					});
					box.appendChild(editor);
				}

				const saveRow = document.createElement('div');
				saveRow.className = 'mtal-admin-save-row';
				const saveBtn = document.createElement('button');
				saveBtn.type = 'button';
				saveBtn.className = 'mtal-cal-confirm-btn';
				saveBtn.textContent = 'ذخیره تغییرات تقویم';

				const statusMsg = document.createElement('div');
				statusMsg.className = 'mtal-admin-status' + (saveStatusType ? ' is-' + saveStatusType : '');
				statusMsg.setAttribute('role', 'status');
				statusMsg.setAttribute('aria-live', 'polite');
				statusMsg.textContent = saveStatus;
				saveBtn.disabled = isSaving;
				if (isSaving) {
					saveBtn.classList.add('is-saving');
					saveBtn.setAttribute('aria-busy', 'true');
					saveBtn.textContent = 'در حال ذخیره...';
				}

				saveBtn.addEventListener('click', () => {
					if (isSaving) return;
					const payload = getCurrentRulesPayload();

					if (!cfg.ajaxUrl || !postId) {
						applyRulesToSuiteCalendars(postId, payload);
						host.dispatchEvent(new CustomEvent('mtal:rulesUpdated', { detail: payload, bubbles: true }));
						saveStatus = 'تغییرات فقط روی تقویم‌های همین صفحه اعمال شد؛ ذخیره در سرور انجام نشد.';
						saveStatusType = 'info';
						statusMsg.className = 'mtal-admin-status is-info';
						statusMsg.textContent = saveStatus;
						return;
					}

					const fd = new FormData();
					fd.append('action', 'mtal_save_suite_calendar_rules');
					fd.append('nonce', cfg.nonce || '');
					fd.append('post_id', String(postId));
					fd.append('blocked_dates', JSON.stringify(blockedList));
					fd.append('holiday_dates', JSON.stringify(holidayList));
					fd.append('manual_prices', JSON.stringify(manualPricesObj));

					isSaving = true;
					saveBtn.disabled = true;
					saveBtn.classList.add('is-saving');
					saveBtn.setAttribute('aria-busy', 'true');
					saveBtn.textContent = 'در حال ذخیره...';
					saveStatus = 'در حال ذخیره تغییرات...';
					saveStatusType = 'saving';
					statusMsg.className = 'mtal-admin-status is-saving';
					statusMsg.textContent = saveStatus;
					let refreshAfterSave = false;

					fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success) {
								const d = res.data || {};
								const savedObj = d.data && typeof d.data === 'object' ? d.data : d;
								const syncedPayload = { ...payload, ...savedObj };
								if (Array.isArray(savedObj.blockedDates)) blockedList = [...savedObj.blockedDates];
								if (Array.isArray(savedObj.holidayDates)) holidayList = [...savedObj.holidayDates];
								if (savedObj.manualPrices && typeof savedObj.manualPrices === 'object') manualPricesObj = { ...savedObj.manualPrices };
								if (Array.isArray(savedObj.periodicDiscountCampaigns)) periodicCampaigns = [...savedObj.periodicDiscountCampaigns];
								if (Array.isArray(savedObj.reservedDates)) reservedList = [...savedObj.reservedDates];
								if (selectedManualDate && reservedList.includes(selectedManualDate)) selectedManualDate = '';
								helperCal.updateRules({
									blockedDates: syncedPayload.blockedDates || blockedList,
									holidayDates: syncedPayload.holidayDates || holidayList,
									manualPrices: syncedPayload.manualPrices || manualPricesObj,
									periodicDiscountCampaigns: syncedPayload.periodicDiscountCampaigns || periodicCampaigns,
								});
								applyRulesToSuiteCalendars(postId, syncedPayload);
								host.dispatchEvent(new CustomEvent('mtal:rulesUpdated', { detail: syncedPayload, bubbles: true }));
								saveStatus = d.message ? d.message : 'تغییرات با موفقیت ذخیره شد.';
								saveStatusType = 'success';
								refreshAfterSave = true;
							} else {
								saveStatus = res && res.data && res.data.message ? res.data.message : 'ذخیره تغییرات انجام نشد.';
								saveStatusType = 'error';
								statusMsg.className = 'mtal-admin-status is-error';
								statusMsg.textContent = saveStatus;
							}
						})
						.catch(() => {
							saveStatus = 'خطای ارتباط با سرور؛ ذخیره انجام نشد.';
							saveStatusType = 'error';
							statusMsg.className = 'mtal-admin-status is-error';
							statusMsg.textContent = saveStatus;
						})
						.finally(() => {
							isSaving = false;
							if (refreshAfterSave) {
								renderAdminUI();
							} else {
								saveBtn.disabled = false;
								saveBtn.classList.remove('is-saving');
								saveBtn.removeAttribute('aria-busy');
							saveBtn.textContent = 'ذخیره تغییرات تقویم';
							}
						});
				});

				saveRow.appendChild(saveBtn);
				box.appendChild(saveRow);
				box.appendChild(statusMsg);

				mount.appendChild(box);
			}

			renderAdminUI();
		});
	}

	document.addEventListener('mtal:rulesUpdated', (e) => {
		const detail = e && e.detail ? e.detail : null;
		if (detail && typeof detail === 'object') {
			applyRulesToSuiteCalendars(detail.postId || detail.post_id || 0, detail);
		}
	});

	document.addEventListener('click', (e) => {
		const btn = e.target.closest('.mtal-open-calendar-modal');
		if (!btn) return;
		e.preventDefault();

		for (const group of instancesByKey.values()) {
			const modalEntry = group.find((item) => item.cal.mode === 'modal_3months');
			if (modalEntry) {
				modalEntry.cal.openModal();
				break;
			}
		}
	});

	function isElementorEditorPreview() {
		const frontend = window.elementorFrontend;
		return Boolean(
			(frontend && typeof frontend.isEditMode === 'function' && frontend.isEditMode()) ||
			(document.body && (
				document.body.classList.contains('elementor-editor-active') ||
				document.body.classList.contains('elementor-editor-preview')
			))
		);
	}

	function bootAll(root = document) {
		initCalendarHosts(root);
		initAdminHosts(root);
	}

	document.addEventListener('mtal:calendar-content-loaded', (event) => {
		const root = event && event.detail && event.detail.root ? event.detail.root : document;
		bootAll(root);
	});

	function registerElementorCalendarHook() {
		const frontend = window.elementorFrontend;
		if (
			!frontend ||
			!frontend.hooks ||
			typeof frontend.hooks.addAction !== 'function' ||
			window._mtalElementorCalendarHookRegistered
		) {
			return;
		}
		frontend.hooks.addAction('frontend/element_ready/mtal_inline_persian_calendar.default', ($scope) => {
			const root = $scope && $scope.jquery ? $scope[0] : $scope;
			bootAll(root || document);
		});
		window._mtalElementorCalendarHookRegistered = true;
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => bootAll(), { once: true });
	} else {
		bootAll();
	}

	if (window.jQuery) {
		window.jQuery(window).on('elementor/frontend/init', registerElementorCalendarHook);
	}
	registerElementorCalendarHook();

	window.addEventListener('elementor/popup/show', (event) => {
		const popupEl =
			event && event.detail && event.detail.instance && event.detail.instance.$element
				? event.detail.instance.$element[0]
				: document;
		bootAll(popupEl);
	});

	if (window.jQuery) {
		window.jQuery(document).on(
			'submit_success elementor/popup/show jet-engine/ajax-filters/applied',
			function (event, xhr) {
				if (xhr && xhr.responseText) {
					try {
						const parsed = JSON.parse(xhr.responseText);
						const outer = parsed && parsed.data && typeof parsed.data === 'object' ? parsed.data : parsed;
						const payload = outer && outer.data && typeof outer.data === 'object' ? outer.data : outer;
						if (
							payload &&
							(payload.extra_guest_price !== undefined ||
								payload.extraGuestPrice !== undefined ||
								payload.base_capacity !== undefined ||
								payload.baseCapacity !== undefined)
						) {
							applyRulesToSuiteCalendars(payload.post_id || payload.postId || 0, payload);
						}
					} catch (err) {}
				}
				setTimeout(() => bootAll(), 300);
			}
		);
	}


	/**
	 * Refresh temporary holds so rejected/expired requests become selectable
	 * without requiring visitors to reload the page.
	 */
	const availabilitySnapshots = new Map();
	let availabilityRefreshInFlight = false;

	function refreshServerAvailability() {
		if (
			!cfg.ajaxUrl ||
			!calendarEntries.length ||
			availabilityRefreshInFlight ||
			document.visibilityState === 'hidden' ||
			!navigator.onLine
		) return;

		const postIds = Array.from(new Set(calendarEntries.map((entry) => Number(entry.postId)).filter(Boolean)));
		if (!postIds.length) return;

		availabilityRefreshInFlight = true;
		Promise.all(postIds.map((postId) => {
			const fd = new FormData();
			fd.append('action', 'mtal_get_suite_calendar_rules');
			fd.append('post_id', String(postId));
			const activeBooking = getActiveBookingForSuite(postId);
			if (activeBooking) {
				fd.append('order_id', String(activeBooking.orderId));
				fd.append('token', String(activeBooking.token));
			}
			const requestFields = {
				action: 'mtal_get_suite_calendar_rules',
				post_id: postId
			};
			if (activeBooking) {
				requestFields.order_id = activeBooking.orderId;
				requestFields.token = activeBooking.token;
			}
			return rulesRequestBroker.request(cfg.ajaxUrl, requestFields)
				.then((result) => {
					if (!result || !result.success || !result.data) return;
					const snapshot = JSON.stringify(result.data);
					const hasPendingAvailability = calendarEntries.some(
						(entry) => Number(entry.postId) === Number(postId) && entry.awaitingAvailability
					);
					if (availabilitySnapshots.get(postId) === snapshot && !hasPendingAvailability) return;
					availabilitySnapshots.set(postId, snapshot);
					applyRulesToSuiteCalendars(postId, result.data);
				})
				.catch(() => {});
		})).finally(() => {
			availabilityRefreshInFlight = false;
		});
	}

	// Poll less often, avoid duplicate requests, and do no background work while offline/hidden.
	window.setInterval(refreshServerAvailability, 15000);
	document.addEventListener('visibilitychange', () => {
		if (document.visibilityState === 'visible') refreshServerAvailability();
	});
	window.addEventListener('online', refreshServerAvailability);

	// Fetch the latest reservation availability as soon as the calendar is ready.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', refreshServerAvailability, { once: true });
	} else {
		refreshServerAvailability();
	}

	/**
	 * Show the server workflow's 30-minute request window after Elementor succeeds.
	 * The server remains authoritative; this is a visual countdown only.
	 */
	function startBookingCountdown(form, response) {
		if (!form) return;
		const responseData = response && response.data ? response.data : {};
		const nestedData = responseData.data && typeof responseData.data === 'object' ? responseData.data : {};
		const pick = (key) => responseData[key] !== undefined && responseData[key] !== '' ? responseData[key] : nestedData[key];
		let previous = null;
		try { previous = JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null'); } catch (e) {}
		const receivedOrderId = pick('mtal_booking_order_id');
		const receivedToken = pick('mtal_booking_access_token');
		// A generic Elementor success event is not proof of a booking. Require
		// the server workflow's order ID and one-time access token in this response.
		if (!receivedOrderId || !receivedToken) return false;
		const orderId = String(receivedOrderId);
		const sameRequest = Boolean(previous && String(previous.orderId) === orderId);
		const serverExpiry = parseInt(pick('mtal_booking_expires_at') || '0', 10);
		const deadline = serverExpiry > 0 ? serverExpiry * 1000 : (sameRequest && Number(previous.deadline) > 0 ? Number(previous.deadline) : Date.now() + 30 * 60 * 1000);
		const key = 'mtal_booking_deadline_' + (orderId || form.id || 'latest');
		try {
			window.localStorage.setItem(key, String(deadline));
			const calendarHost = form._mtalCalendarHost || form.closest('.mtal-calendar-host, [data-mtal-post-id]') || null;
			const getFieldValue = (selectors) => {
				for (const selector of selectors) {
					const field = form.querySelector(selector);
					if (field && field.value) return field.value;
				}
				return '';
			};
			const token = String(receivedToken);
			const dateRangeSelector = calendarHost && calendarHost.getAttribute('data-mtal-target') ? calendarHost.getAttribute('data-mtal-target') : '';
			const combinedDateRange = getFieldValue([dateRangeSelector, '#form-field-checkin_checkout', 'input[name*="checkin_checkout"]', 'input[name*="date_range"]'].filter(Boolean));
			const dateParts = String(combinedDateRange || '').match(/\d{4}\/\d{1,2}\/\d{1,2}/g) || [];
			const checkIn = pick('mtal_booking_check_in') || getFieldValue(['[name*="check_in"]','[name*="checkin"]']) || dateParts[0] || (sameRequest ? previous.checkIn : '');
			const checkOut = pick('mtal_booking_check_out') || getFieldValue(['[name*="check_out"]','[name*="checkout"]']) || dateParts[1] || (sameRequest ? previous.checkOut : '');
			const guests = pick('mtal_booking_guests') || getFieldValue(['#form-field-mtal_qty','input[name*="mtal_qty"]']) || (sameRequest ? previous.guests : '');
			const postId = (calendarHost && calendarHost.getAttribute('data-mtal-post-id')) || (sameRequest ? previous.postId : '') || '';
			// پاسخ‌های تکراری یا ناقص نباید توکن/تاریخ‌های معتبر درخواست قبلی را پاک کنند.
			if (orderId && token) {
				window.localStorage.setItem('mtal_booking_active_request', JSON.stringify({
					orderId: orderId, token: String(token), deadline: deadline,
					checkIn: String(checkIn || ''), checkOut: String(checkOut || ''),
					guests: String(guests || ''), postId: String(postId)
				}));
			}
		} catch (e) {}
		const calendarHost = form._mtalCalendarHost || null;
		const timerContainer = calendarHost && calendarHost.querySelector('.mtal-booking-action');
		let timer = timerContainer ? timerContainer.querySelector('.mtal-booking-countdown') : form.querySelector('.mtal-booking-countdown');
		if (!timer) {
			timer = document.createElement('div');
			timer.className = 'mtal-booking-countdown';
			timer.setAttribute('role', 'status');
			timer.setAttribute('aria-live', 'polite');
		}
		(timerContainer || form).appendChild(timer);
		form._mtalBookingCountdown = timer;
		if (timerContainer) timerContainer.classList.add('has-countdown');
		form._mtalBookingSubmitted = true;
		form._mtalBookingFinalized = false;
		if (form._mtalBookingActionButton) {
			form._mtalBookingActionButton.classList.add('is-cancel-action');
			form._mtalBookingActionButton.disabled = false;
			form._mtalBookingActionButton.textContent = 'لغو درخواست رزرو';
		}
		if (timer._mtalInterval) window.clearInterval(timer._mtalInterval);
		if (timer._mtalStatusInterval) window.clearInterval(timer._mtalStatusInterval);
		let finalStatus = false;
		let approvedForPayment = false;
		const activeRequest = (() => { try { return JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null'); } catch (e) { return null; } })();
		const requestToken = pick('mtal_booking_access_token') || (activeRequest && activeRequest.orderId === orderId ? activeRequest.token : '');
		const render = () => {
			if (finalStatus) return;
			const remaining = Math.max(0, deadline - Date.now());
			const minutes = Math.floor(remaining / 60000);
			const seconds = Math.floor((remaining % 60000) / 1000);
			if (remaining <= 0) {
				timer.textContent = approvedForPayment ? 'مهلت پرداخت رزرو تأییدشده به پایان رسید.' : 'مهلت درخواست به پایان رسید؛ لطفاً درخواست رزرو جدید ثبت کنید.';
				window.clearInterval(timer._mtalInterval);
				return;
			}
			timer.textContent = (approvedForPayment ? 'درخواست تأیید شد؛ مهلت پرداخت: ' : 'مهلت بررسی درخواست: ') + toPersianDigits(String(minutes).padStart(2, '0')) + ':' + toPersianDigits(String(seconds).padStart(2, '0'));
		};
		render();
		timer._mtalInterval = window.setInterval(render, 1000);
		if (orderId && requestToken && cfg.ajaxUrl) {
			const lockBookingSelection = (statusData) => {
				const host = form._mtalCalendarHost || form.closest('.mtal-calendar-host, [data-mtal-post-id]');
				const cal = host && host._mtalCalendarInstance;
				const guests = Math.max(1, parseInt(statusData && statusData.guests, 10) || 1);
				const parseDate = (value) => {
					const ascii = String(value || '').replace(/[۰-۹]/g, (digit) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)));
					const match = ascii.match(/(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})/);
					return match ? { jy: parseInt(match[1], 10), jm: parseInt(match[2], 10), jd: parseInt(match[3], 10) } : null;
				};
				if (cal) {
					const start = parseDate(statusData && statusData.checkIn);
					const end = parseDate(statusData && statusData.checkOut);
					const sameDate = (left, right) => Boolean(left && right && left.jy === right.jy && left.jm === right.jm && left.jd === right.jd);
					const needsSync = !form._mtalBookingSelectionSynced || cal.guestsCount !== guests
						|| (start && !sameDate(cal.startDate, start)) || (end && !sameDate(cal.endDate, end));
					if (needsSync) {
						cal.setGuestsCount(guests, { notify: false, force: true });
						if (start && end) cal.setRange(start, end, { notify: true, force: true });
					}
					cal.setInteractionLocked(true);
				}
				if (host) {
					host.classList.add('mtal-booking-selection-locked');
					host.querySelectorAll('.mtal-qty-btn, .mtal-cal-clear-btn, .mtal-guest-modal button, .mtal-guest-modal select').forEach((control) => { control.disabled = true; });
				}
				form.querySelectorAll('#form-field-mtal_qty, input[name*="mtal_qty"]').forEach((input) => {
					input.value = String(guests);
					if ('hidden' !== input.type) {
						input.readOnly = true;
						input.setAttribute('aria-readonly', 'true');
					}
				});
				const isApproved = Boolean(statusData && statusData.status === 'pending');
				const bookingMessage = form._mtalBookingActionButton && form._mtalBookingActionButton.parentElement
					? form._mtalBookingActionButton.parentElement.querySelector('.mtal-booking-form-hint')
					: null;
				if (bookingMessage) {
					bookingMessage.textContent = isApproved
						? 'رزرو توسط مدیر تأیید شد؛ تاریخ‌ها و تعداد نفرات قفل شده‌اند و برای تغییر آن‌ها با مدیر هماهنگ کنید.'
						: 'درخواست رزرو با موفقیت ثبت شد و در انتظار بررسی مدیر است؛ تا اعلام نتیجه امکان تغییر تاریخ‌ها و تعداد نفرات وجود ندارد.';
				}
				form._mtalBookingApproved = isApproved;
				form._mtalBookingSelectionSynced = true;
			};
			const initialSelection = activeRequest || {
				checkIn: pick('mtal_booking_check_in') || '',
				checkOut: pick('mtal_booking_check_out') || '',
				guests: pick('mtal_booking_guests') || ''
			};
			lockBookingSelection(initialSelection);
			const checkStatus = () => {
				const fd = new FormData();
				fd.append('action', 'mtal_booking_status');
				fd.append('order_id', orderId);
				fd.append('token', requestToken);
				fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).then(result => {
					if (!result || !result.success || !result.data) return;
					const paymentButton = form._mtalBookingPaymentButton;
					lockBookingSelection(result.data);
					if (result.data.status === 'mtal-pending') {
						approvedForPayment = false;
						timer.classList.remove('is-approved-payment');
						if (paymentButton) {
							paymentButton._mtalPaymentUrl = '';
							paymentButton.hidden = true;
							paymentButton.style.display = 'none';
						}
						render();
						return;
					}
					const confirmedPricing = result.data.pricing || null;
					if (confirmedPricing && Number(confirmedPricing.grandTotal || 0) > 0) {
						const pricingHost = form._mtalCalendarHost || form.closest('.mtal-calendar-host, [data-mtal-post-id]');
						const summaryUpdater = pricingHost && pricingHost._mtalUpdateStaySummary;
						if (typeof summaryUpdater === 'function' && typeof summaryUpdater.setBookingSnapshotPricing === 'function') {
							summaryUpdater.setBookingSnapshotPricing(confirmedPricing);
						} else if (typeof summaryUpdater === 'function' && typeof summaryUpdater.setConfirmedPricing === 'function') {
							summaryUpdater.setConfirmedPricing(confirmedPricing);
						} else {
							let pricingNotice = form._mtalBookingPricingNotice;
						if (!pricingNotice) {
							pricingNotice = document.createElement('div');
							pricingNotice.className = 'mtal-booking-confirmed-pricing';
							pricingNotice.setAttribute('role', 'status');
							pricingNotice.setAttribute('aria-live', 'polite');
							timer.insertAdjacentElement('afterend', pricingNotice);
							form._mtalBookingPricingNotice = pricingNotice;
						}
						const symbol = result.data.currencySymbol || '';
						const money = (amount) => Math.max(0, Number(amount) || 0).toLocaleString('fa-IR') + (symbol ? ' ' + symbol : '');
						const lines = [];
						if (Number(confirmedPricing.manualDiscountTotal || 0) > 0) lines.push('تخفیف دستی: ' + money(confirmedPricing.manualDiscountTotal));
						lines.push('مبلغ نهایی رزرو: ' + money(confirmedPricing.grandTotal));
						pricingNotice.textContent = lines.join(' — ');
						}
					}
					if (result.data.status === 'pending') {
						approvedForPayment = true;
						lockBookingSelection(result.data);
						timer.classList.add('is-approved-payment');
						if (paymentButton) {
							paymentButton._mtalPaymentUrl = result.data.paymentUrl || '';
							paymentButton.hidden = !paymentButton._mtalPaymentUrl;
							paymentButton.style.display = paymentButton._mtalPaymentUrl ? 'block' : 'none';
						}
						render();
						return;
					}
					finalStatus = true;
					if (paymentButton) {
						paymentButton._mtalPaymentUrl = '';
						paymentButton.hidden = true;
						paymentButton.style.display = 'none';
					}
					window.clearInterval(timer._mtalInterval);
					window.clearInterval(timer._mtalStatusInterval);
					timer.textContent = result.data.message;
					timer.classList.add('is-final-status');
					timer.classList.toggle('is-rejected', result.data.status === 'cancelled');
					if (result.data.status === 'cancelled') {
						form._mtalBookingSubmitted = false;
						form._mtalBookingFinalized = false;
					} else {
						form._mtalBookingSubmitted = true;
						form._mtalBookingFinalized = true;
					}
					if (form._mtalBookingActionButton) {
						form._mtalBookingActionButton.classList.remove('is-cancel-action');
						form._mtalBookingActionButton.disabled = result.data.status !== 'cancelled';
						form._mtalBookingActionButton.textContent = result.data.status === 'cancelled' ? 'ارسال درخواست رزرو جدید' : 'درخواست رزرو نهایی شد';
					}
					const stateHost = form._mtalCalendarHost || form.closest('.mtal-calendar-host, [data-mtal-post-id]');
					if (stateHost) stateHost.dispatchEvent(new CustomEvent('mtal:bookingFinalized', { detail: { status: result.data.status, message: result.data.message || '' } }));
					// Make rejected/expired requests clear the live calendar state directly as
					// well as notifying the form listener; this avoids stale selections when
					// the status poll runs after an administrator decision.
					if (result.data.status === 'cancelled') {
						const finalSuiteId = Number(result.data.suiteId || (activeRequest && activeRequest.postId) || 0);
						calendarEntries.filter((entry) => !finalSuiteId || Number(entry.postId) === finalSuiteId).forEach((entry) => {
							unlockBookingSelection(entry.host, form);
							entry.cal.clear({ notify: true });
							entry.cal.setGuestsCount(entry.cal.baseCapacity, { notify: true });
							const group = instancesByKey.get(entry.host && entry.host.getAttribute('data-mtal-sync-key')) || [];
							group.forEach((item) => {
								try {
									window.localStorage.removeItem(item.storageKey);
									window.localStorage.removeItem(item.guestsStorageKey);
								} catch (e) {}
							});
						});
					}
					try {
						const current = JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null');
						if (current && current.orderId === orderId) {
							const suiteId = String(result.data.suiteId || current.postId || '');
							if (result.data.status !== 'cancelled') {
								// Keep the selected stay and guest count after non-cancellation final states.
								const checkIn = result.data.checkIn || current.checkIn || '';
								const checkOut = result.data.checkOut || current.checkOut || '';
								const guests = result.data.guests || current.guests || '';
								if (suiteId) {
									const range = checkIn && checkOut ? String(checkIn).replace(/-/g, '/') + ' - ' + String(checkOut).replace(/-/g, '/') : '';
									for (let index = 0; index < window.localStorage.length; index++) {
										const storageKey = window.localStorage.key(index);
										if (!storageKey || !storageKey.includes('suite-' + suiteId + '__')) continue;
										if (range && storageKey.startsWith('mtal_cal_range__')) window.localStorage.setItem(storageKey, range);
										if (guests && storageKey.startsWith('mtal_cal_guests__')) window.localStorage.setItem(storageKey, String(guests));
									}
								}
							} else if (suiteId) {
								// A cancelled request must not restore its previous dates or guest count.
								const keysToRemove = [];
								for (let index = 0; index < window.localStorage.length; index++) {
									const storageKey = window.localStorage.key(index);
									if (storageKey && storageKey.includes('suite-' + suiteId + '__') &&
										(storageKey.startsWith('mtal_cal_range__') || storageKey.startsWith('mtal_cal_guests__'))) {
										keysToRemove.push(storageKey);
										}
								}
								keysToRemove.forEach((storageKey) => window.localStorage.removeItem(storageKey));
							}
							window.localStorage.removeItem('mtal_booking_active_request');
						}
						window.localStorage.removeItem(key);
					} catch (e) {}
				}).catch(() => {});
			};
			checkStatus();
			timer._mtalStatusInterval = window.setInterval(checkStatus, 15000);
		}
		return true;
	}
	function handleElementorBookingSuccess(form, response) {
		if (!form || !form._mtalBookingActionButton) return;
		const started = startBookingCountdown(form, response || {});
		if (started) return;
		// Elementor may report a successful form submission even when the booking
		// workflow did not create an order (for example, missing booking fields).
		// Keep the action in submit mode and tell the visitor no booking was confirmed.
		form._mtalBookingSubmitted = false;
		form._mtalBookingFinalized = false;
		const button = form._mtalBookingActionButton;
		button.classList.remove('is-cancel-action', 'is-cancelling');
		button.removeAttribute('aria-busy');
		button.textContent = 'ارسال درخواست رزرو';
		const host = form._mtalCalendarHost || null;
		const hint = host && host.querySelector('.mtal-booking-form-hint');
		if (hint) hint.textContent = 'فرم ارسال شد، اما سرور شناسه سفارش و تأیید ثبت رزرو را برنگرداند؛ درخواست رزرو ثبت‌شده محسوب نمی‌شود. اطلاعات فرم را بررسی کنید و در صورت تکرار، با پشتیبانی تماس بگیرید.';
	}
	if (window.jQuery) {
		window.jQuery(document).on('submit_success', 'form.elementor-form', function (event, response) {
			handleElementorBookingSuccess(this, response || {});
		});
		window.jQuery(document).on('submit_success', function (event, response) {
			const form = event.target && event.target.closest ? event.target.closest('form') : null;
			if (form && !form.matches('form.elementor-form')) handleElementorBookingSuccess(form, response || {});
		});
	}

 // Restore the active request countdown after page refresh.
 function restoreActiveBookingCountdown() {
  let saved; try { saved=JSON.parse(window.localStorage.getItem('mtal_booking_active_request') || 'null'); } catch(e) { saved=null; }
  if (!saved || !saved.orderId || !saved.token) return;
  const forms=Array.from(document.querySelectorAll('form'));
  const form=forms.find(item=>{
   const host=item._mtalCalendarHost || item.closest('.mtal-calendar-host, [data-mtal-post-id]');
   const hostId=host && host.getAttribute('data-mtal-post-id');
   const idField=item.querySelector('#form-field-mtal_post_id, input[name="form_fields[mtal_post_id]"]');
   const formId=idField && idField.value;
   return (saved.postId && String(hostId || formId || '')===String(saved.postId)) || (!saved.postId && (item._mtalCalendarHost || item.matches('form.elementor-form')));
  });
  if (!form) return;
  startBookingCountdown(form,{data:{mtal_booking_order_id:saved.orderId,mtal_booking_access_token:saved.token,mtal_booking_expires_at:Math.floor((Number(saved.deadline)||Date.now())/1000),mtal_booking_check_in:saved.checkIn||'',mtal_booking_check_out:saved.checkOut||'',mtal_booking_guests:saved.guests||''}});
 }
 if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',restoreActiveBookingCountdown,{once:true});
 else window.setTimeout(restoreActiveBookingCountdown,0);
})();