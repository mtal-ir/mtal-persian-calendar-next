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
			link.addEventListener('click', function () {
				if (!isDesktop()) {
					closeDrawer(false);
				}
			});
		});

		document.addEventListener('keydown', function (event) {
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

		syncToggle();
	}

	function boot() {
		document.querySelectorAll('[data-mtal-account-shell]').forEach(initAccountPanel);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();