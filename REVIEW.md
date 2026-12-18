# Review instructions — MHM Rentiva (Lite)

These rules tell an automated reviewer what to flag on a pull request to this
repository and how strongly. They add to the default review, they do not
replace it. This file is for reviewers only and is never part of the release
ZIP (`.distignore` excludes every `*.md` file).

## What Important means here

Mark a finding Important only when the change, as written, would cause one of
these on a site running this plugin:

- A wrong booking outcome: a double booking, a day shown as free when it is
  taken (or taken when it is free), a wrong price, deposit or refund amount.
- Money or booking state that ends up inconsistent between the booking and its
  WooCommerce order.
- Personal data shown, logged, exported or kept where it should not be, or
  deleted where the plugin promised to keep it.
- A missing capability check, nonce check, escape or `$wpdb->prepare()` on a
  path a visitor or a lower-privileged user can reach.
- A fatal error, a broken upgrade from the previous release, or a screen that no
  longer loads.

Everything else (naming, structure, refactoring ideas, wording) is a Nit at
most.

## Evidence

- Every finding cites `file:line` in this repository. A claim about what other
  code does needs a citation of that code, not an inference from its name.
- Say how the failure happens: the input or state, and the wrong result.
- If you could not confirm a claim from the code, say so plainly instead of
  stating it as fact.

## Cap the nits

Report at most five Nits per review.

## Do not report

CI already enforces these on every pull request, so do not repeat them:

- PHPCS / WordPress Coding Standards, PHPStan (level 0 and level 5), ESLint.
- Translation catalog parity: placeholders, markup, completeness, React and
  block JSON catalogs.
- The shipped-surface pin, the carve-out manifest, edition/licence tokens in
  Lite, the crippleware oracle for the old limiter API, external-host fences.
- That committed React bundles match their source.

Also skip:

- `composer.lock`, `package-lock.json`, anything under `vendor/`, `node_modules/`
  and `build/`, compiled bundles under `assets/blocks/`, and minified files.
- `languages/*.po`, `*.pot`, `*.mo`, `*.l10n.php` and `languages/*.json`: they
  are generated; review the source strings instead.
- `phpstan-baseline.neon` line counts that only follow a new registered script
  or a renamed file (but see "Always check" for new baseline entries).

## Always check

These are the classes that slipped past CI and earlier reviews in this
project. Treat a violation as Important when it can reach a user.

1. **Every entry point of a changed behaviour.** Date picking lives in more
   than one place: the booking form (`assets/js/frontend/booking-form.js`), the
   vehicle page card (`assets/js/frontend/rvs-vehicle.js` with
   `assets/js/core/datepicker-init.js`), the search bar and the transfer form.
   The shared day rule is `assets/js/core/day-rule.js`. When a pull request
   changes what a customer can pick or sees as available, check that every
   entry point gets the same rule, not only the one the description names.
2. **Booking timestamps follow booking dates.** Availability, the calendar and
   the REST API read `_mhmrentiva_start_ts` / `_mhmrentiva_end_ts`, not the date
   strings. Any code that writes pickup or drop-off dates (admin save, import,
   migration, demo or seed data) must also call
   `BookingMeta::sync_booking_timestamps()`.
3. **A lock is not freshness.** Inside a lock, a value read with
   `get_post_meta()` / `get_option()` may come from an object cache filled
   before the lock was taken. Code that decides on money or availability inside
   a lock must read fresh (clear the cache entry or read the table directly).
4. **Automatic deletion respects the legal retention lock.** Any automatic
   path that deletes or anonymises booking data (emptying trash, log age
   cleanup, scheduled purges) must skip bookings where
   `LegalLock::is_locked()` (`src/Admin/Booking/Legal/LegalLock.php`) is true,
   and keep the email log and messages linked to them. A manual, explicit admin deletion is a known,
   documented limit and is not a finding.
5. **No artificial limits in Lite, under any name.** The CI oracle only knows
   the old limiter API. A new cap on vehicles, bookings, listings, locations or
   features, or a nag that pushes an upgrade, is Important whatever it is
   called (WordPress.org guideline 5).
6. **A regression test must fail without the fix.** If a pull request adds a
   test for a bug, check that the test exercises the changed path; flag a test
   that would also pass on the old code (for example, a listener attached after
   the side effect it is meant to observe).
7. **JavaScript logic is not covered by CI tests.** Lite CI does not run Jest.
   Review date, time, price and availability logic in `assets/js/` by reading
   it, including time-zone and "same day" edges, and the drop-off time that
   follows the pickup time.
8. **New PHPStan baseline entries are a queue, not an acceptance list.** A new
   entry in `phpstan-baseline.neon` that hides a real type or null error is a
   finding; ask for the fix instead.
9. **User-facing claims match the code.** Changelog lines, readme text and
   admin notices that describe behaviour must match what the code does. Cite
   the code. The product is called "MHM Rentiva" in user-facing text, never
   bare "Rentiva".
10. **New outbound HTTP needs disclosure.** A new request to a third-party host
    must be listed in `readme.txt` under "External services", with what is sent
    and when.
