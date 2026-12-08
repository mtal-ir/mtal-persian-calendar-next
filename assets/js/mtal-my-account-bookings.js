(function () {
    'use strict';

    function init() {
        const page = document.querySelector('.mtal-account-bookings-page');
        if (!page || page.dataset.mtalAjaxReady === '1') return;

        const form = page.querySelector('.mtal-account-bookings-filter');
        const suite = form && form.querySelector('[name="mtal_booking_suite"]');
        const bookingStatus = form && form.querySelector('[name="mtal_booking_status_select"]');
        const lifecycleStatus = form && form.querySelector('[name="mtal_booking_lifecycle_select"]');
        const search = form && form.querySelector('[name="mtal_booking_search"]');
        const statusInput = form && form.querySelector('input[name="mtal_booking_status"]');
        if (!form || !suite || !bookingStatus || !lifecycleStatus || !search || !statusInput) return;

        page.dataset.mtalAjaxReady = '1';
        let debounceTimer = null;
        let requestSequence = 0;
        let previousSearch = search.value.trim();

        function setStatusValue(value) {
            statusInput.value = value || 'all';
            if (String(value).indexOf('lifecycle:') === 0) {
                lifecycleStatus.value = value;
                bookingStatus.value = 'all';
            } else {
                bookingStatus.value = value || 'all';
                lifecycleStatus.value = 'all';
            }
        }

        function updateFilterAvailability() {
            const searchActive = search.value.trim() !== '';
            suite.disabled = searchActive;
            bookingStatus.disabled = searchActive;
            lifecycleStatus.disabled = searchActive;
            if (searchActive) {
                suite.value = '0';
                bookingStatus.value = 'all';
                lifecycleStatus.value = 'all';
                statusInput.value = 'all';
            }
        }

        function buildUrl(submitter) {
            const url = new URL(window.location.href);
            const params = new URLSearchParams(new FormData(form));
            if (submitter && submitter.name && submitter.value) {
                params.set(submitter.name, submitter.value);
            }
            if ((params.get('mtal_booking_search') || '').trim() !== '') {
                params.set('mtal_booking_status', 'all');
                params.set('mtal_booking_suite', '0');
            } else {
                params.set('mtal_booking_status', statusInput.value || 'all');
            }
            ['mtal_booking_status', 'mtal_booking_suite', 'mtal_booking_search'].forEach((key) => {
                if (params.has(key)) url.searchParams.set(key, params.get(key));
                else url.searchParams.delete(key);
            });
            url.searchParams.set('mtal_booking_page', '1');
            return url;
        }

        function syncControls(url) {
            const params = url.searchParams;
            if (params.has('mtal_booking_suite')) suite.value = params.get('mtal_booking_suite');
            if (params.has('mtal_booking_search')) search.value = params.get('mtal_booking_search');
            if (params.has('mtal_booking_status')) setStatusValue(params.get('mtal_booking_status'));
            previousSearch = search.value.trim();
            updateFilterAvailability();
        }

        async function loadResults(url, updateHistory) {
            const sequence = ++requestSequence;
            const oldResults = page.querySelector('.mtal-account-bookings-results');
            if (!oldResults) {
                window.location.assign(url.href);
                return;
            }
            page.classList.add('is-loading');
            oldResults.classList.add('is-loading');
            oldResults.setAttribute('aria-busy', 'true');
            try {
                const response = await fetch(url.href, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (!response.ok) throw new Error('Request failed');
                const html = await response.text();
                if (sequence !== requestSequence) return;
                const parsed = new DOMParser().parseFromString(html, 'text/html');
                const nextResults = parsed.querySelector('.mtal-account-bookings-results');
                if (!nextResults) throw new Error('Results container missing');
                oldResults.replaceWith(nextResults);
                if (typeof window.MTALBookingEditBoot === 'function') {
                    window.MTALBookingEditBoot(nextResults);
                }
                syncControls(url);
                if (updateHistory) window.history.pushState({ mtalBookings: true }, '', url.href);
            } catch (error) {
                if (sequence === requestSequence) window.location.assign(url.href);
            } finally {
                if (sequence === requestSequence) {
                    page.classList.remove('is-loading');
                    const current = page.querySelector('.mtal-account-bookings-results');
                    if (current) {
                        current.classList.remove('is-loading');
                        current.setAttribute('aria-busy', 'false');
                    }
                }
            }
        }

        updateFilterAvailability();

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            clearTimeout(debounceTimer);
            loadResults(buildUrl(event.submitter || null), true);
        });

        suite.addEventListener('change', function () {
            clearTimeout(debounceTimer);
            loadResults(buildUrl(null), true);
        });

        bookingStatus.addEventListener('change', function () {
            lifecycleStatus.value = 'all';
            statusInput.value = bookingStatus.value || 'all';
            clearTimeout(debounceTimer);
            loadResults(buildUrl(null), true);
        });

        lifecycleStatus.addEventListener('change', function () {
            statusInput.value = lifecycleStatus.value !== 'all'
                ? lifecycleStatus.value
                : (bookingStatus.value || 'all');
            clearTimeout(debounceTimer);
            loadResults(buildUrl(null), true);
        });

        search.addEventListener('input', function () {
            const currentSearch = search.value.trim();
            if ((!previousSearch && currentSearch) || (previousSearch && !currentSearch)) {
                suite.value = '0';
            }
            previousSearch = currentSearch;
            updateFilterAvailability();
            clearTimeout(debounceTimer);
            debounceTimer = window.setTimeout(function () {
                loadResults(buildUrl(null), true);
            }, 400);
        });

        page.addEventListener('click', function (event) {
            const tab = event.target.closest('.mtal-account-booking-modal__tab[data-mtal-booking-tab]');
            if (!tab || !page.contains(tab)) return;
            const dialog = tab.closest('.mtal-account-booking-dialog');
            if (!dialog) return;
            const target = tab.dataset.mtalBookingTab;
            dialog.querySelectorAll('.mtal-account-booking-modal__tab').forEach((item) => {
                const active = item === tab;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
                item.tabIndex = active ? 0 : -1;
            });
            dialog.querySelectorAll('.mtal-account-booking-modal__panel[data-mtal-booking-panel]').forEach((panel) => {
                const active = panel.dataset.mtalBookingPanel === target;
                panel.hidden = !active;
                panel.classList.toggle('is-active', active);
            });
            tab.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
        });

        page.addEventListener('click', function (event) {
            const link = event.target.closest('.mtal-account-bookings-pagination a.page-numbers');
            if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            clearTimeout(debounceTimer);
            loadResults(new URL(link.href, window.location.href), true);
        });

        window.addEventListener('popstate', function () {
            const url = new URL(window.location.href);
            syncControls(url);
            loadResults(url, false);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
