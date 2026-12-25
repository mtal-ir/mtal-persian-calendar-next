(function () {
	'use strict';

	function initForm(form) {
		var config = window.MTALAccountAuth || {};
		var identifier = form.querySelector('[name="identifier"]');
		var code = form.querySelector('[name="otp"]');
		var status = form.querySelector('[data-status]');
		var otpStep = form.querySelector('[data-otp-step]');
		var requestButton = form.querySelector('[data-request]');
		var verifyButton = form.querySelector('[data-verify]');
		var changeButton = form.querySelector('[data-change]');
		var emailVerifyRequestButton = form.querySelector('[data-request-email-verification]');
		var emailVerifyButton = form.querySelector('[data-verify-email]');
		var challengeId = '';
		var emailVerificationChallengeId = '';

		if (!config.ajaxUrl || !config.nonce) {
			status.textContent = 'فرم ورود به‌درستی بارگذاری نشده است. صفحه را تازه‌سازی کنید.';
			return;
		}

		function setBusy(busy) {
			requestButton.disabled = busy;
			verifyButton.disabled = busy;
			changeButton.disabled = busy;
			emailVerifyRequestButton.disabled = busy;
			emailVerifyButton.disabled = busy;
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

		function looksLikeEmail(value) {
			return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
		}

		emailVerifyRequestButton.hidden = !looksLikeEmail(identifier.value.trim());

		identifier.addEventListener('input', function () {
			if (!emailVerificationChallengeId && emailVerifyRequestButton) {
				emailVerifyRequestButton.hidden = !looksLikeEmail(identifier.value.trim());
			}
		});

		emailVerifyRequestButton.addEventListener('click', function () {
			var value = identifier.value.trim();
			if (!looksLikeEmail(value)) {
				status.textContent = 'ابتدا ایمیل معتبر حساب را وارد کنید.';
				identifier.focus();
				return;
			}
			setBusy(true);
			status.textContent = 'در حال درخواست کد تأیید ایمیل...';
			post('mtal_account_request_email_verification', { identifier: value })
				.then(function (response) {
					if (!response || !response.success || !response.data) {
						throw new Error(response && response.data && response.data.message ? response.data.message : 'درخواست تأیید ایمیل انجام نشد.');
					}
					if (response.data.already_verified) {
						emailVerifyRequestButton.hidden = true;
						status.textContent = response.data.message;
						return;
					}
					emailVerificationChallengeId = response.data.challenge_id || '';
					if (!emailVerificationChallengeId) {
						throw new Error('درخواست تأیید ایمیل قابل پیگیری نیست.');
					}
					otpStep.hidden = false;
					requestButton.hidden = true;
					emailVerifyRequestButton.hidden = true;
					emailVerifyButton.hidden = false;
					changeButton.hidden = false;
					code.value = '';
					code.focus();
					status.textContent = response.data.message || 'در صورت امکان، کد تأیید به ایمیل حساب ارسال می‌شود.';
				})
				.catch(function (error) {
					status.textContent = error.message || 'درخواست تأیید ایمیل انجام نشد.';
				})
				.finally(function () { setBusy(false); });
		});

		emailVerifyButton.addEventListener('click', function () {
			var enteredCode = code.value.trim();
			if (!emailVerificationChallengeId || !/^[0-9۰-۹٠-٩]{5}$/.test(enteredCode)) {
				status.textContent = 'کد تأیید باید دقیقاً پنج رقم باشد.';
				code.focus();
				return;
			}
			setBusy(true);
			status.textContent = 'در حال تأیید مالکیت ایمیل...';
			post('mtal_account_verify_email_verification', {
				identifier: identifier.value.trim(),
				code: enteredCode,
				challenge_id: emailVerificationChallengeId
			})
				.then(function (response) {
					if (!response || !response.success || !response.data) {
						throw new Error(response && response.data && response.data.message ? response.data.message : 'تأیید ایمیل انجام نشد.');
					}
					emailVerificationChallengeId = '';
					code.value = '';
					otpStep.hidden = true;
					emailVerifyButton.hidden = true;
					verifyButton.hidden = true;
					changeButton.hidden = true;
					requestButton.hidden = false;
					status.textContent = response.data.message || 'ایمیل تأیید شد؛ اکنون کد ورود را درخواست کنید.';
				})
				.catch(function (error) {
					status.textContent = error.message || 'تأیید ایمیل انجام نشد.';
					code.focus();
					code.select();
				})
				.finally(function () { setBusy(false); });
		});

		requestButton.addEventListener('click', function () {
			var value = identifier.value.trim();
			if (!value) {
				status.textContent = 'ایمیل یا شماره موبایل را وارد کنید.';
				identifier.focus();
				return;
			}
			setBusy(true);
			status.textContent = 'در حال بررسی درخواست...';
			post('mtal_account_request_customer_login_otp', { identifier: value })
				.then(function (response) {
					if (!response || !response.success || !response.data) {
						throw new Error(response && response.data && response.data.message ? response.data.message : 'درخواست انجام نشد. دوباره تلاش کنید.');
					}
					challengeId = response.data.challenge_id || '';
					otpStep.hidden = false;
					requestButton.hidden = true;
					emailVerifyRequestButton.hidden = true;
					emailVerifyButton.hidden = true;
					verifyButton.hidden = false;
					changeButton.hidden = false;
					code.focus();
					status.textContent = response.data.message || 'در صورت وجود کانال تأییدشده، کد ورود ارسال می‌شود.';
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
			if (!/^[0-9۰-۹٠-٩]{5}$/.test(enteredCode)) {
				status.textContent = 'کد باید دقیقاً پنج رقم باشد.';
				code.focus();
				return;
			}
			setBusy(true);
			status.textContent = 'در حال تأیید کد...';
			post('mtal_account_verify_customer_login_otp', {
				identifier: identifier.value.trim(),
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
			emailVerificationChallengeId = '';
			code.value = '';
			otpStep.hidden = true;
			requestButton.hidden = false;
			verifyButton.hidden = true;
			emailVerifyButton.hidden = true;
			emailVerifyRequestButton.hidden = !looksLikeEmail(identifier.value.trim());
			changeButton.hidden = true;
			status.textContent = '';
			identifier.focus();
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
