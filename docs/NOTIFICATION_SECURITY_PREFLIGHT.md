# Notification Security Preflight

## Purpose

This document records the read-only notification encryption preflight and its WordPress admin interface.

## Admin interface decision — 2026-12-19

The existing **MTAL Booking → عیب‌یابی و گزارش‌ها** submenu is reused. The stale Nias integration and suite-calendar migration diagnostic panels are removed from this screen and replaced with the notification encryption preflight.

The old screen included legacy integration checks and suite-migration details, including sample source post titles and post-meta key names. Those panels are no longer part of the current operational workflow and are not retained in the new screen.

This change removes old diagnostic presentation code only. It does **not** delete database rows, options, suite records, customer data, notification records, SMS logs, or migration state.

## New screen behavior

- Access is restricted to users with `manage_options`.
- The report is generated only after the administrator clicks **اجرای پیش‌بررسی امنیتی**.
- The screen calls `MTAL_Notification_Security_Diagnostic::build_report()`.
- The report is rendered in the same admin page; it is not persisted in options, transients, files, or database tables.
- The operation is read-only and does not send SMS, execute migration, rotate keys, update the notification DB version, or modify bookings.
- The UI displays only diagnostic booleans, version/status fields, counts, sanitized unknown key IDs, and issue identifiers. It must not display encryption keys, fingerprint key material, phone numbers, message plaintext, ciphertext, or raw fingerprints.
- A successful preflight is **not** authorization to migrate.

## Implementation

- `includes/class-mtal-suite-admin.php`: replaces the previous Nias and suite-migration diagnostic panels with the notification security preflight interface.
- `includes/class-mtal-notification-security-diagnostic.php`: existing read-only report builder reused without adding a separate command requirement for the administrator.
- `mtal-persian-calendar.php`: diagnostic class is loaded before the suite admin screen class, so the report builder is available when the page is rendered.

## Validation status

- [ ] PHP syntax check for the modified admin class.
- [ ] CI workflow on the resulting code commit.
- [ ] Verify menu visibility and access denial for non-administrators.
- [ ] Verify the page initially displays instructions and does not run the report until the button is clicked.
- [ ] Verify the button generates the report in-page.
- [ ] Verify no options, rows, files, notification records, SMS logs, or booking data change during report generation.
- [ ] Verify no secrets, phone numbers, message plaintext, ciphertext, or raw fingerprints appear in HTML or report output.
- [ ] Verify no SMS is sent and no migration is executed.
- [ ] Verify the preflight report's `writes_performed` and `secrets_or_plaintext_exposed` values are both `false`.

All runtime and staging checks above remain **NOT STARTED**. A code change or syntax/CI success must not be recorded as a runtime PASS.

## Operational boundary

No Staging or Production site was accessed or modified as part of this implementation. No migration was executed. PR #13 remains open and Draft. Merge, release, deployment, and any migration require separate explicit user approval.
