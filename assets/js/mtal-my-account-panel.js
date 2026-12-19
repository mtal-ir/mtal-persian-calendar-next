(function () {
	'use strict';

	function initAccountPanel(shell) {
		if (!shell || shell.dataset.mtalInitialized === '1') {
			return;
		}

		shell.dataset.mtalInitialized = '1';

		var sidebar = shell.querySelector('[data-mtal-sidebar]');
		var toggle = shell.querySelector('[data-mtal-toggle]');
		var drawerOpenButton = shell.querySelector('[data-mtal-drawer-open]');
		var closeButtons = shell.querySelectorAll('[data-mtal-drawer-close]');
		var menuLinks = shell.querySelectorAll('.mtal-account-menu__link');
		var accessModal = shell.querySelector('[data-mtal-access-modal]');
		var accessCloseButtons = accessModal ? accessModal.querySelectorAll('[data-mtal-access-close]') : [];
		var lastAccessTrigger = null;
		var avatarOpen = shell.querySelector('[data-mtal-avatar-open]');
		var avatarModal = shell.querySelector('[data-mtal-avatar-modal]');
		var avatarCloseButtons = shell.querySelectorAll('[data-mtal-avatar-close]');
		var avatarFileInput = shell.querySelector('#mtal-profile-avatar-file');
		var avatarPreview = shell.querySelector('[data-mtal-avatar-preview]');
		var support = shell.querySelector('[data-mtal-support]');
		var supportToggle = shell.querySelector('[data-mtal-support-toggle]');
		var supportPanel = shell.querySelector('#mtal-account-support-panel');
		var desktopQuery = window.matchMedia('(min-width: 769px)');
		var pinned = false;
		var drawerOpen = false;

		if (!sidebar) {
			return;
		}

		function isDesktop() {
			return desktopQuery.matches;
		}

		function syncToggle() {
			if (!toggle) {
				return;
			}
			toggle.setAttribute('aria-expanded', pinned ? 'true' : 'false');
			toggle.setAttribute('aria-label', pinned ? 'بازگشت به حالت شناور منو' : 'ثابت کردن منو');
			toggle.setAttribute('title', pinned ? 'بازگشت به حالت شناور' : 'ثابت کردن منو');
		}

		function openDrawer() {
			drawerOpen = true;
			shell.classList.add('is-drawer-open');
			document.documentElement.classList.add('mtal-account-drawer-active');
			closeButtons.forEach(function (button) {
				button.setAttribute('tabindex', '0');
			});
			if (drawerOpenButton) {
				drawerOpenButton.setAttribute('aria-expanded', 'true');
			}
			var closeButton = sidebar.querySelector('.mtal-account-drawer-close');
			if (closeButton) {
				closeButton.focus();
			}
		}

		function closeDrawer(returnFocus) {
			if (!drawerOpen) {
				return;
			}
			drawerOpen = false;
			shell.classList.remove('is-drawer-open');
			document.documentElement.classList.remove('mtal-account-drawer-active');
			closeButtons.forEach(function (button) {
				button.setAttribute('tabindex', button.classList.contains('mtal-account-backdrop') ? '-1' : '0');
			});
			if (drawerOpenButton) {
				drawerOpenButton.setAttribute('aria-expanded', 'false');
			}
			if (returnFocus && toggle) {
				toggle.focus();
			}
		}

		function openAccessModal(trigger) {
			if (!accessModal) return;
			lastAccessTrigger = trigger || document.activeElement;
			accessModal.hidden = false;
			accessModal.setAttribute('aria-hidden', 'false');
			document.documentElement.classList.add('mtal-account-access-active');
			var confirmButton = accessModal.querySelector('.mtal-account-access-modal__confirm');
			if (confirmButton) confirmButton.focus();
		}

		function closeAccessModal() {
			if (!accessModal || accessModal.hidden) return;
			accessModal.hidden = true;
			accessModal.setAttribute('aria-hidden', 'true');
			document.documentElement.classList.remove('mtal-account-access-active');
			if (lastAccessTrigger && typeof lastAccessTrigger.focus === 'function') {
				lastAccessTrigger.focus();
			}
			lastAccessTrigger = null;
		}

		accessCloseButtons.forEach(function (button) {
			button.addEventListener('click', closeAccessModal);
		});

		if (drawerOpenButton) {
			drawerOpenButton.addEventListener('click', function () {
				if (!isDesktop()) {
					openDrawer();
				}
			});
		}

		if (toggle) {
			toggle.addEventListener('click', function () {
				if (!isDesktop()) {
					if (drawerOpen) {
						closeDrawer(false);
					} else {
						openDrawer();
					}
					return;
				}

				pinned = !pinned;
				shell.classList.toggle('is-pinned', pinned);
				if (!pinned && sidebar.matches(':hover')) {
					shell.classList.add('is-hover-expanded');
				}
				syncToggle();
			});
		}

		sidebar.addEventListener('mouseenter', function () {
			if (isDesktop() && !pinned) {
				shell.classList.add('is-hover-expanded');
			}
		});

		sidebar.addEventListener('mouseleave', function () {
			if (isDesktop() && !pinned) {
				shell.classList.remove('is-hover-expanded');
			}
		});

		closeButtons.forEach(function (button) {
			button.addEventListener('click', function () {
				closeDrawer(false);
			});
		});

		menuLinks.forEach(function (link) {
			link.addEventListener('click', function (event) {
				if (link.hasAttribute('data-mtal-access-denied')) {
					event.preventDefault();
					openAccessModal(link);
					return;
				}
				if (!isDesktop()) {
					closeDrawer(false);
				}
			});
		});

		var dashboardLockedLinks = shell.querySelectorAll('.mtal-dashboard-quick-links [data-mtal-access-denied]');
		dashboardLockedLinks.forEach(function (link) {
			link.addEventListener('click', function (event) {
				event.preventDefault();
				openAccessModal(link);
			});
		});

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && accessModal && !accessModal.hidden) {
				closeAccessModal();
				return;
			}
			if (event.key === 'Escape' && drawerOpen) {
				closeDrawer(true);
			}
		});

		function handleBreakpointChange() {
			if (isDesktop()) {
				closeDrawer(false);
				shell.classList.remove('is-drawer-open');
			} else {
				shell.classList.remove('is-hover-expanded');
				shell.classList.remove('is-pinned');
			}
			syncToggle();
		}

		if (desktopQuery.addEventListener) {
			desktopQuery.addEventListener('change', handleBreakpointChange);
		} else if (desktopQuery.addListener) {
			desktopQuery.addListener(handleBreakpointChange);
		}

		if (avatarOpen && avatarModal) {
			avatarOpen.addEventListener('click', function () {
				avatarModal.classList.add('is-open');
				avatarModal.setAttribute('aria-hidden', 'false');
				var fileLabel = avatarModal.querySelector('#mtal-profile-avatar-file');
				if (fileLabel) {
					fileLabel.focus();
				}
			});
		}

		avatarCloseButtons.forEach(function (button) {
			button.addEventListener('click', function () {
				avatarModal.classList.remove('is-open');
				avatarModal.setAttribute('aria-hidden', 'true');
				if (avatarOpen) {
					avatarOpen.focus();
				}
			});
		});

		if (avatarFileInput && avatarPreview) {
			avatarPreview.addEventListener('click', function () {
				avatarFileInput.click();
			});
			avatarPreview.addEventListener('keydown', function (event) {
				if (event.key === 'Enter' || event.key === ' ') {
					event.preventDefault();
					avatarFileInput.click();
				}
			});
			avatarFileInput.addEventListener('change', function () {
				var file = avatarFileInput.files && avatarFileInput.files[0];
				if (!file) {
					return;
				}
				if (file.size > 5 * 1024 * 1024) {
					window.alert('حجم تصویر نباید بیشتر از ۵ مگابایت باشد.');
					avatarFileInput.value = '';
					return;
				}
				if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
					window.alert('فرمت تصویر باید JPG، PNG، WebP یا GIF باشد.');
					avatarFileInput.value = '';
					return;
				}
				var reader = new FileReader();
				reader.onload = function (event) {
					avatarPreview.src = event.target.result;
				};
				reader.readAsDataURL(file);
			});
		}

		if (supportToggle && supportPanel) {
			supportToggle.addEventListener('click', function () {
				var expanded = supportToggle.getAttribute('aria-expanded') === 'true';
				supportToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
				supportPanel.hidden = expanded;
			});
		}

		document.addEventListener('click', function (event) {
			if (support && supportPanel && !support.contains(event.target)) {
				supportPanel.hidden = true;
				if (supportToggle) {
					supportToggle.setAttribute('aria-expanded', 'false');
				}
			}
		});

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				if (drawerOpen) {
					closeDrawer(true);
				}
				if (avatarModal && avatarModal.classList.contains('is-open')) {
					avatarModal.classList.remove('is-open');
					avatarModal.setAttribute('aria-hidden', 'true');
					if (avatarOpen) {
						avatarOpen.focus();
					}
				}
				if (supportPanel && !supportPanel.hidden) {
					supportPanel.hidden = true;
					if (supportToggle) {
						supportToggle.setAttribute('aria-expanded', 'false');
					}
				}
			}
		});



		syncToggle();
	}


	function initDashboardInteractions() {
		if (document.documentElement.dataset.mtalDashboardInteractions === '1') {
			return;
		}
		document.documentElement.dataset.mtalDashboardInteractions = '1';
		// Dashboard suite calendars load the existing manager calendar on demand.
		var suiteCalendarModal = document.querySelector('[data-mtal-dashboard-calendar-modal]');
		var suiteCalendarRequestId = 0;

		function closeSuiteCalendarModal(returnFocus) {
			if (!suiteCalendarModal || !suiteCalendarModal.classList.contains('is-open')) return;
			suiteCalendarRequestId++;
			suiteCalendarModal.classList.remove('is-open');
			suiteCalendarModal.setAttribute('aria-hidden', 'true');
			document.documentElement.classList.remove('mtal-dashboard-calendar-open');
			var content = suiteCalendarModal.querySelector('[data-mtal-dashboard-calendar-content]');
			var status = suiteCalendarModal.querySelector('[data-mtal-dashboard-calendar-status]');
			var panel = suiteCalendarModal.querySelector('.mtal-dashboard-calendar-modal__panel');
			if (content) content.innerHTML = '';
			if (status) { status.hidden = true; status.textContent = ''; }
			if (panel) panel.setAttribute('aria-busy', 'false');
			var trigger = suiteCalendarModal._mtalTrigger;
			if (returnFocus && trigger && trigger.isConnected) trigger.focus();
		}

		document.addEventListener('click', function (event) {
			var suiteButton = event.target.closest('[data-mtal-dashboard-suite-open]');
			if (suiteButton && suiteCalendarModal) {
				event.preventDefault();
				var content = suiteCalendarModal.querySelector('[data-mtal-dashboard-calendar-content]');
				var status = suiteCalendarModal.querySelector('[data-mtal-dashboard-calendar-status]');
				var panel = suiteCalendarModal.querySelector('.mtal-dashboard-calendar-modal__panel');
				var requestId = ++suiteCalendarRequestId;
				suiteCalendarModal._mtalTrigger = suiteButton;
				suiteCalendarModal.classList.add('is-open');
				suiteCalendarModal.setAttribute('aria-hidden', 'false');
				document.documentElement.classList.add('mtal-dashboard-calendar-open');
				if (content) content.innerHTML = '';
				if (status) { status.hidden = false; status.textContent = 'در حال دریافت تقویم سوئیت...'; }
				if (panel) { panel.setAttribute('aria-busy', 'true'); panel.focus(); }
				var formData = new FormData();
				formData.append('action', 'mtal_load_dashboard_suite_calendar');
				formData.append('suite_id', suiteButton.getAttribute('data-suite-id') || '');
				formData.append('nonce', suiteCalendarModal.getAttribute('data-nonce') || '');
				fetch(suiteCalendarModal.getAttribute('data-ajax-url'), { method: 'POST', body: formData, credentials: 'same-origin' })
					.then(function (response) {
						return response.json().then(function (payload) {
							if (!response.ok || !payload || !payload.success) {
								var message = payload && payload.data && payload.data.message ? payload.data.message : 'بارگذاری تقویم با خطا روبه‌رو شد.';
								throw new Error(message);
							}
							return payload.data;
						});
					})
					.then(function (payload) {
						if (requestId !== suiteCalendarRequestId || !suiteCalendarModal.classList.contains('is-open')) return;
						if (!content || !payload || typeof payload.html !== 'string') throw new Error('پاسخ تقویم معتبر نیست.');
						content.innerHTML = payload.html;
						if (status) { status.hidden = true; status.textContent = ''; }
						if (panel) panel.setAttribute('aria-busy', 'false');
						document.dispatchEvent(new CustomEvent('mtal:calendar-content-loaded', { detail: { root: content } }));
						var closeButton = content.querySelector('[data-mtal-dashboard-calendar-close]');
						if (closeButton) closeButton.focus();
					})
					.catch(function (error) {
						if (requestId !== suiteCalendarRequestId || !suiteCalendarModal.classList.contains('is-open')) return;
						if (status) { status.hidden = false; status.textContent = error && error.message ? error.message : 'بارگذاری تقویم ممکن نشد.'; }
						if (panel) panel.setAttribute('aria-busy', 'false');
					});
				return;
			}
			var suiteCalendarClose = event.target.closest('[data-mtal-dashboard-calendar-close]');
			if (suiteCalendarClose && suiteCalendarModal && suiteCalendarModal.contains(suiteCalendarClose)) {
				closeSuiteCalendarModal(true);
			}
		});

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && suiteCalendarModal && suiteCalendarModal.classList.contains('is-open')) {
				closeSuiteCalendarModal(true);
			}
		});

		// Dashboard review dialogs use delegated events for all dynamically rendered review rows.
		function closeReviewModal(modal) {
			if (!modal) return;
			modal.classList.remove('is-open');
			modal.setAttribute('aria-hidden', 'true');
		}
		document.addEventListener('click', function (event) {
			var openButton = event.target.closest('[data-mtal-review-open]');
			if (openButton) {
				var modal = document.getElementById(openButton.getAttribute('data-mtal-review-open'));
				if (modal) {
					modal.classList.add('is-open');
					modal.setAttribute('aria-hidden', 'false');
					var closeButton = modal.querySelector('[data-mtal-review-close]');
					if (closeButton) closeButton.focus();
				}
				return;
			}
			var closeButton = event.target.closest('[data-mtal-review-close]');
			if (closeButton) {
				closeReviewModal(closeButton.closest('[data-mtal-review-modal]'));
			}
		});
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				document.querySelectorAll('[data-mtal-review-modal].is-open').forEach(closeReviewModal);
			}
		});


		document.addEventListener('submit', function (event) {
			var decisionForm = event.target.closest('[data-mtal-booking-decision-form="reject"]');
			if (decisionForm && !window.confirm('از رد این درخواست و آزاد شدن تاریخ‌های رزرو مطمئن هستید؟')) {
				event.preventDefault();
			}
		});
		document.addEventListener('click', function (event) {
			var bookingRow = event.target.closest('[data-mtal-booking-row]');
			var openButton = event.target.closest('[data-mtal-booking-open]');
			if (bookingRow && !openButton && !event.target.closest('a,button')) {
				var rowModal = document.getElementById(bookingRow.getAttribute('data-mtal-booking-row'));
				if (rowModal) {
					rowModal.classList.add('is-open');
					rowModal.setAttribute('aria-hidden', 'false');
					var rowClose = rowModal.querySelector('[data-mtal-booking-close]');
					if (rowClose) rowClose.focus();
				}
				return;
			}
			if (openButton) {
				var modal = document.getElementById(openButton.getAttribute('data-mtal-booking-open'));
				if (modal) {
					modal.classList.add('is-open');
					modal.setAttribute('aria-hidden', 'false');
					var closeButton = modal.querySelector('[data-mtal-booking-close]');
					if (closeButton) closeButton.focus();
				}
				return;
			}
			var closeButton = event.target.closest('[data-mtal-booking-close]');
			if (closeButton) {
				var activeModal = closeButton.closest('[data-mtal-booking-modal]');
				if (activeModal) {
					activeModal.classList.remove('is-open');
					activeModal.setAttribute('aria-hidden', 'true');
				}
			}
		});
		document.addEventListener('keydown', function (event) {
			var bookingRow = event.target.closest('[data-mtal-booking-row]');
			if (bookingRow && (event.key === 'Enter' || event.key === ' ')) {
				event.preventDefault();
				var rowModal = document.getElementById(bookingRow.getAttribute('data-mtal-booking-row'));
				if (rowModal) {
					rowModal.classList.add('is-open');
					rowModal.setAttribute('aria-hidden', 'false');
					var rowClose = rowModal.querySelector('[data-mtal-booking-close]');
					if (rowClose) rowClose.focus();
				}
			}
			if (event.key === 'Escape') {
				document.querySelectorAll('[data-mtal-booking-modal].is-open').forEach(function (modal) {
					modal.classList.remove('is-open');
					modal.setAttribute('aria-hidden', 'true');
				});
			}
		});

	}

	function initDashboardJalaliDates() {
		var calendar = window.MTALPersianCalendar;
		var dates = calendar && calendar.dateUtils;
		if (!dates || typeof dates.parseGregorianDate !== 'function' || typeof dates.toGregorian !== 'function') {
			return;
		}

		var weekdays = ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'];
		document.querySelectorAll('[data-mtal-jalali-picker]').forEach(function (wrapper) {
			if (wrapper.dataset.mtalDateReady === '1') return;
			var hidden = wrapper.querySelector('[data-mtal-date-value]');
			var trigger = wrapper.querySelector('[data-mtal-date-trigger]');
			if (!hidden || !trigger) return;
			wrapper.dataset.mtalDateReady = '1';

			var role = wrapper.getAttribute('data-date-role') || 'start';
			var selected = dates.parseGregorianDate(hidden.value);
			var view = selected ? { jy: selected.jy, jm: selected.jm } : dates.getToday();
			var panel = null;

			function syncDisplay() {
				trigger.textContent = selected ? dates.formatFullDate(selected) : 'انتخاب تاریخ شمسی';
				trigger.classList.toggle('has-value', Boolean(selected));
			}

			function close() {
				if (panel) panel.remove();
				panel = null;
				trigger.setAttribute('aria-expanded', 'false');
			}

			function getMinimumDate() {
				if (role !== 'end') return null;
				var form = wrapper.closest('form');
				var startField = form && form.querySelector('[data-date-role="start"] [data-mtal-date-value]');
				return dates.parseGregorianDate(startField ? startField.value : '');
			}

			function render() {
				if (panel) panel.remove();
				panel = document.createElement('div');
				panel.className = 'mtal-dashboard-jalali-picker__popover';
				panel.setAttribute('role', 'dialog');
				panel.setAttribute('aria-label', 'انتخاب تاریخ شمسی');

				var header = document.createElement('div');
				header.className = 'mtal-dashboard-jalali-picker__header';

				var previous = document.createElement('button');
				previous.type = 'button';
				previous.className = 'mtal-dashboard-jalali-picker__nav';
				previous.textContent = '‹';
				previous.setAttribute('aria-label', 'ماه قبل');
				var previousMonth = dates.addMonths(view.jy, view.jm, -1);
				previous.disabled = previousMonth.jy < 1300;
				previous.addEventListener('click', function (event) {
					event.stopPropagation();
					if (previous.disabled) return;
					view = dates.addMonths(view.jy, view.jm, -1);
					render();
				});

				var title = document.createElement('strong');
				title.textContent = dates.getMonthName(view.jm) + ' ' + dates.toPersianDigits(view.jy);

				var next = document.createElement('button');
				next.type = 'button';
				next.className = 'mtal-dashboard-jalali-picker__nav';
				next.textContent = '›';
				next.setAttribute('aria-label', 'ماه بعد');
				var nextMonth = dates.addMonths(view.jy, view.jm, 1);
				next.disabled = nextMonth.jy > 1500;
				next.addEventListener('click', function (event) {
					event.stopPropagation();
					if (next.disabled) return;
					view = dates.addMonths(view.jy, view.jm, 1);
					render();
				});

				header.append(previous, title, next);
				panel.append(header);

				var grid = document.createElement('div');
				grid.className = 'mtal-dashboard-jalali-picker__grid';
				weekdays.forEach(function (label) {
					var weekday = document.createElement('span');
					weekday.className = 'mtal-dashboard-jalali-picker__weekday';
					weekday.textContent = label;
					grid.append(weekday);
				});

				for (var offset = 0; offset < dates.getWeekdayIndex(view.jy, view.jm, 1); offset += 1) {
					var empty = document.createElement('span');
					empty.className = 'mtal-dashboard-jalali-picker__empty';
					grid.append(empty);
				}

				var minimum = getMinimumDate();
				for (var day = 1; day <= dates.getMonthDays(view.jy, view.jm); day += 1) {
					(function (dayNumber) {
						var date = { jy: view.jy, jm: view.jm, jd: dayNumber };
						var button = document.createElement('button');
						button.type = 'button';
						button.className = 'mtal-dashboard-jalali-picker__day';
						button.textContent = dates.toPersianDigits(dayNumber);
						if (selected && dates.compareDates(selected, date) === 0) {
							button.classList.add('is-selected');
						}
						if (minimum && dates.compareDates(date, minimum) < 0) {
							button.disabled = true;
							button.classList.add('is-disabled');
						}
						button.addEventListener('click', function () {
							selected = date;
							var gregorian = dates.toGregorian(date);
							hidden.value = dates.formatGregorianDate(gregorian);
							var rangeSelect = wrapper.closest('form') && wrapper.closest('form').querySelector('[name="mtal_dashboard_range"]');
							if (rangeSelect) rangeSelect.value = 'custom';
							hidden.dispatchEvent(new Event('change', { bubbles: true }));
							if (role === 'start') {
								var form = wrapper.closest('form');
								var endWrapper = form && form.querySelector('[data-date-role="end"]');
								var endHidden = endWrapper && endWrapper.querySelector('[data-mtal-date-value]');
								var endTrigger = endWrapper && endWrapper.querySelector('[data-mtal-date-trigger]');
								var endDate = dates.parseGregorianDate(endHidden ? endHidden.value : '');
								if (endDate && dates.compareDates(endDate, selected) < 0) {
									endHidden.value = '';
									endHidden.dispatchEvent(new Event('change', { bubbles: true }));
									if (endTrigger) {
										endTrigger.textContent = 'انتخاب تاریخ شمسی';
										endTrigger.classList.remove('has-value');
									}
								}
							}
							syncDisplay();
							close();
						});
						grid.append(button);
					})(day);
				}

				panel.append(grid);
				wrapper.append(panel);
			}

			trigger.addEventListener('click', function () {
				if (panel) {
					close();
					return;
				}
				selected = dates.parseGregorianDate(hidden.value);
				if (selected) view = { jy: selected.jy, jm: selected.jm };
				render();
				trigger.setAttribute('aria-expanded', 'true');
			});
			document.addEventListener('click', function (event) {
				if (panel && !wrapper.contains(event.target)) close();
			});
			document.addEventListener('keydown', function (event) {
				if (event.key === 'Escape' && panel) close();
			});
			syncDisplay();
		});

		document.querySelectorAll('[data-mtal-chart-date]').forEach(function (bar) {
			var date = dates.parseGregorianDate(bar.getAttribute('data-mtal-chart-date'));
			if (!date) return;
			var total = dates.toPersianDigits(bar.getAttribute('data-mtal-chart-total') || '0');
			bar.setAttribute('title', dates.formatFullDate(date) + '؛ ' + total + ' رزرو');
		});

		document.querySelectorAll('[data-mtal-gregorian-date]').forEach(function (node) {
			var date = dates.parseGregorianDate(node.getAttribute('data-mtal-gregorian-date'));
			if (!date) return;
			node.textContent = node.classList.contains('mtal-dashboard-analytics__axis-label')
				? (node.getAttribute('data-mtal-date-format') === 'month'
					? dates.getMonthName(date.jm) + ' ' + dates.toPersianDigits(date.jy)
					: dates.formatShortDate(date))
				: dates.formatFullDate(date);
		});
	}

	function boot() {
		initDashboardInteractions();
		initDashboardJalaliDates();
		document.querySelectorAll('[data-mtal-account-shell]').forEach(initAccountPanel);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();