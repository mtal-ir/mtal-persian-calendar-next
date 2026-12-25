(function () {
	'use strict';

	function initForm(form) {
		var config = window.MTALAccountAuth || {};
		var mobile = form.querySelector('[name="mobile"]');
		var code = form.querySelector('[name="otp"]');
		var status = form.querySelector('[data-status]');
		var otpStep = form.querySelector('[data-otp-step]');
		var requestButton = form.querySelector('[data-request]');
		var verifyButton = form.querySelector('[data-verify]');
		var changeButton = form.querySelector('[data-change]');
		var challengeId = '';

		if (!config.ajaxUrl || !config.nonce) {
			status.textContent = 'فرم ورود به‌درستی بارگذاری نشده است. صفحه را تازه‌سازی کنید.';
			return;
		}

		function setBusy(busy) {
			requestButton.disabled = busy;
			verifyButton.disabled = busy;
			changeButton.disabled = busy;
		}

		function post(action, values) {
			var body = new URLSearchParams();
			body.set('action', action);
			body.set('nonce', config.nonce);
			Object.keys(values).forEach(function (key) {
				body.set(key, values[key]);
			});
			return fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (response) {
				return response.json();
			});
		}

		requestButton.addEventListener('click', function () {
			var number = mobile.value.trim();
			if (!number) {
				status.textContent = 'شماره موبایل را وارد کنید.';
				mobile.focus();
				return;
			}
			setBusy(true);
			status.textContent = 'در حال بررسی درخواست...';
			post('mtal_account_request_customer_login_otp', { mobile: number })
				.then(function (response) {
					if (!response || !response.success || !response.data) {
						throw new Error(response && response.data && response.data.message ? response.data.message : 'درخواست انجام نشد. دوباره تلاش کنید.');
					}
					challengeId = response.data.challenge_id || '';
					otpStep.hidden = false;
					requestButton.hidden = true;
					verifyButton.hidden = false;
					changeButton.hidden = false;
					code.focus();
					status.textContent = response.data.message || 'در صورت اتصال شماره به حساب مشتری، کد ورود ارسال می‌شود.';
				})
				.catch(function (error) {
					status.textContent = error.message || 'درخواست انجام نشد. دوباره تلاش کنید.';
				})
				.finally(function () {
					setBusy(false);
				});
		});

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (!challengeId) {
				status.textContent = 'ابتدا درخواست دریافت کد را ثبت کنید.';
				return;
			}
			var enteredCode = code.value.trim();
			if (!enteredCode) {
				status.textContent = 'کد یک‌بارمصرف را وارد کنید.';
				code.focus();
				return;
			}
			setBusy(true);
			status.textContent = 'در حال تأیید کد...';
			post('mtal_account_verify_customer_login_otp', {
				mobile: mobile.value.trim(),
				code: enteredCode,
				challenge_id: challengeId,
				redirect_to: config.redirect || ''
			})
				.then(function (response) {
					if (!response || !response.success || !response.data) {
						throw new Error(response && response.data && response.data.message ? response.data.message : 'کد معتبر نیست یا ورود امکان‌پذیر نشد.');
					}
					status.textContent = response.data.message || 'ورود با موفقیت انجام شد.';
					window.location.assign(response.data.redirect_url || config.redirect || window.location.href);
				})
				.catch(function (error) {
					status.textContent = error.message || 'کد معتبر نیست یا ورود امکان‌پذیر نشد.';
					code.focus();
					code.select();
				})
				.finally(function () {
					setBusy(false);
				});
		});

		changeButton.addEventListener('click', function () {
			challengeId = '';
			code.value = '';
			otpStep.hidden = true;
			requestButton.hidden = false;
			verifyButton.hidden = true;
			changeButton.hidden = true;
			status.textContent = '';
			mobile.focus();
		});
	}

	function boot() {
		document.querySelectorAll('.mtal-account-auth__form').forEach(initForm);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
