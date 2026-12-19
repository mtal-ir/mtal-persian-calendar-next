(function () {
	'use strict';

	const config = window.mtalCustomerLookupConfig || {};
	if (!config.ajaxUrl || !config.nonce) return;

	const normalizeDigits = (value) => String(value || '').replace(/[۰-۹٠-٩]/g, (digit) => {
		const persian = '۰۱۲۳۴۵۶۷۸۹';
		const arabic = '٠١٢٣٤٥٦٧٨٩';
		const p = persian.indexOf(digit);
		if (p !== -1) return String(p);
		const a = arabic.indexOf(digit);
		return a !== -1 ? String(a) : digit;
	});

	const formatHistory = (history) => {
		const items = [];
		(history.manual_bookings || []).forEach((item) => {
			items.push('رزرو دستی #' + item.id + ' — ' + item.check_in + ' تا ' + item.check_out + ' — ' + item.guests + ' نفر');
		});
		(history.historical_records || []).forEach((item) => {
			items.push('سابقه تاریخی #' + item.id + ' — ' + item.check_in + ' تا ' + item.check_out + ' — ' + item.guests + ' نفر');
		});
		(history.online_orders || []).forEach((item) => {
			items.push('رزرو آنلاین #' + item.number + ' — ' + item.check_in + ' تا ' + item.check_out + ' — ' + item.guests + ' نفر — ' + item.status);
		});
		return items;
	};

	document.querySelectorAll('form').forEach((form) => {
		const phone = form.querySelector('.mtal-customer-phone');
		const suite = form.querySelector('select[name="suite_id"]');
		const firstName = form.querySelector('.mtal-customer-first-name');
		const lastName = form.querySelector('.mtal-customer-last-name');
		const result = form.querySelector('.mtal-customer-lookup-result');
		if (!phone || !suite || !result) return;

		let timer = null;
		let lastRequest = '';
		let autoFilled = { firstName: '', lastName: '' };
		const show = (message, isError) => {
			result.textContent = message;
			result.style.color = isError ? '#b32d2e' : '#50575e';
		};

		const lookup = async () => {
			const rawPhone = normalizeDigits(phone.value).replace(/[^0-9+]/g, '');
			const digits = rawPhone.replace(/[^0-9]/g, '');
			if (digits.length < 10 || !suite.value) {
				show('', false);
				return;
			}
			const key = digits + ':' + suite.value;
			if (key === lastRequest) return;
			lastRequest = key;
			show(config.labels.checking || 'در حال جست‌وجو…', false);

			const body = new URLSearchParams({
				action: 'mtal_customer_lookup',
				nonce: config.nonce,
				phone: rawPhone,
				suite_id: suite.value
			});
			try {
				const response = await fetch(config.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: body.toString()
				});
				const payload = await response.json();
				const currentDigits = normalizeDigits(phone.value).replace(/[^0-9]/g, '');
				if (currentDigits !== digits || suite.value !== key.split(':').pop()) return;
				if (!response.ok || !payload.success) {
					show(payload && payload.data && payload.data.message ? payload.data.message : config.labels.error, true);
					return;
				}
				if (!payload.data.found) {
					show(config.labels.notFound, false);
					return;
				}
				const customer = payload.data.customer || {};
				if (firstName && customer.first_name && (!firstName.value || firstName.value === autoFilled.firstName)) {
					firstName.value = customer.first_name;
					autoFilled.firstName = customer.first_name;
				}
				if (lastName && customer.last_name && (!lastName.value || lastName.value === autoFilled.lastName)) {
					lastName.value = customer.last_name;
					autoFilled.lastName = customer.last_name;
				}

				const accountStatus = customer.account_linked ? config.labels.linked : config.labels.unlinked;
				const history = formatHistory(customer.history || {});
				const historyText = history.length ? ' سوابق این سوئیت: ' + history.join(' | ') : ' سابقه‌ای برای این سوئیت پیدا نشد.';
				show('پروفایل مشتری پیدا شد. ' + accountStatus + historyText, false);
			} catch (error) {
				show(config.labels.error, true);
			}
		};

		phone.addEventListener('input', () => {
			if (firstName && autoFilled.firstName && firstName.value === autoFilled.firstName) firstName.value = '';
			if (lastName && autoFilled.lastName && lastName.value === autoFilled.lastName) lastName.value = '';
			autoFilled = { firstName: '', lastName: '' };
			window.clearTimeout(timer);
			lastRequest = '';
			timer = window.setTimeout(lookup, 450);
		});
		phone.addEventListener('blur', lookup);
		suite.addEventListener('change', () => {
			lastRequest = '';
			lookup();
		});
	});
})();