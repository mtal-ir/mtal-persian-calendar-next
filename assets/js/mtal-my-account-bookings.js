(function () {
    'use strict';

    function initBookingDetailNavigation(page) {
        const detail = page.querySelector('.mtal-account-booking-detail');
        if (!detail || detail.dataset.mtalNavigationReady === '1') return;
        detail.dataset.mtalNavigationReady = '1';

        function activate(section, updateUrl) {
            const allowed = ['details', 'lifecycle', 'edit', 'finance'];
            const target = allowed.includes(section) ? section : 'details';
            detail.querySelectorAll('[data-mtal-booking-section]').forEach((tab) => {
                const active = tab.dataset.mtalBookingSection === target;
                tab.classList.toggle('is-active', active);
                tab.setAttribute('aria-selected', active ? 'true' : 'false');
                tab.tabIndex = active ? 0 : -1;
            });
            detail.querySelectorAll('[data-mtal-booking-panel]').forEach((panel) => {
                const active = panel.dataset.mtalBookingPanel === target;
                panel.hidden = !active;
                panel.classList.toggle('is-active', active);
            });
            if (target === 'edit' && typeof window.MTALBookingEditBoot === 'function') {
                const editPanel = detail.querySelector('[data-mtal-booking-panel="edit"]');
                if (editPanel) window.MTALBookingEditBoot(editPanel);
            }
            if (updateUrl) {
                const url = new URL(window.location.href);
                url.searchParams.set('mtal_booking_section', target);
                window.history.replaceState(window.history.state, '', url.href);
            }
        }

        detail.addEventListener('click', function (event) {
            const tab = event.target.closest('[data-mtal-booking-section]');
            if (!tab || !detail.contains(tab)) return;
            activate(tab.dataset.mtalBookingSection, true);
            tab.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
        });

        window.addEventListener('popstate', function () {
            const url = new URL(window.location.href);
            activate(url.searchParams.get('mtal_booking_section') || 'details', false);
        });

        const initialUrl = new URL(window.location.href);
        activate(initialUrl.searchParams.get('mtal_booking_section') || 'details', false);
    }

    function init() {
        const page = document.querySelector('.mtal-account-bookings-page');
        if (!page) return;

        initBookingDetailNavigation(page);

        function setAdminView(view) {
            if (!page.classList.contains('mtal-wp-admin-bookings')) return;
            const selected = view === 'cards' ? 'cards' : 'table';
            page.dataset.mtalBookingsView = selected;
            page.querySelectorAll('[data-mtal-bookings-table]').forEach((table) => {
                table.hidden = selected !== 'table';
            });
            page.querySelectorAll('.mtal-admin-bookings-cards').forEach((cards) => {
                cards.hidden = selected !== 'cards';
            });
            page.querySelectorAll('[data-mtal-bookings-view-toggle]').forEach((button) => {
                const active = button.dataset.mtalBookingsViewToggle === selected;
                button.setAttribute('aria-pressed', active ? 'true' : 'false');
                button.classList.toggle('button-primary', active);
            });
        }

        page.addEventListener('click', function (event) {
            const toggle = event.target.closest('[data-mtal-bookings-view-toggle]');
            if (!toggle || !page.contains(toggle)) return;
            setAdminView(toggle.dataset.mtalBookingsViewToggle);
        });
        setAdminView(page.dataset.mtalBookingsView || 'table');

        if (page.dataset.mtalAjaxReady === '1') return;

        const form = page.querySelector('.mtal-account-bookings-filter');
        const suite = form && form.querySelector('[name="mtal_booking_suite"]');
        const typeFilter = form && form.querySelector('[name="mtal_booking_type"]');
        const bookingStatus = form && form.querySelector('[name="mtal_booking_status_select"]');
        const lifecycleStatus = form && form.querySelector('[name="mtal_booking_lifecycle_select"]');
        const search = form && form.querySelector('[name="mtal_booking_search"]');
        const statusInput = form && form.querySelector('input[name="mtal_booking_status"]');
        if (!form || !suite || !typeFilter || !bookingStatus || !lifecycleStatus || !search || !statusInput) return;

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
            const includesOnlineBookings = typeFilter.value === 'all' || typeFilter.value === 'online';
            suite.disabled = searchActive;
            bookingStatus.disabled = searchActive || !includesOnlineBookings;
            lifecycleStatus.disabled = searchActive || !includesOnlineBookings;
            if (!includesOnlineBookings) {
                bookingStatus.value = 'all';
                lifecycleStatus.value = 'all';
                statusInput.value = 'all';
            }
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
            ['mtal_booking_status', 'mtal_booking_suite', 'mtal_booking_search', 'mtal_booking_type'].forEach((key) => {
                if (params.has(key)) url.searchParams.set(key, params.get(key));
                else url.searchParams.delete(key);
            });
            url.searchParams.set('mtal_booking_page', '1');
            return url;
        }

        function syncControls(url) {
            const params = url.searchParams;
            if (params.has('mtal_booking_suite')) suite.value = params.get('mtal_booking_suite');
            if (params.has('mtal_booking_type')) typeFilter.value = params.get('mtal_booking_type');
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
                setAdminView(page.dataset.mtalBookingsView || 'table');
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

        typeFilter.addEventListener('change', function () {
            statusInput.value = 'all';
            bookingStatus.value = 'all';
            lifecycleStatus.value = 'all';
            updateFilterAvailability();
            clearTimeout(debounceTimer);
            loadResults(buildUrl(null), true);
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
