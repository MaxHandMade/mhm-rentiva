=== MHM Rentiva ===
Contributors:     maxhandmade
Tags:             car rental, vehicle rental, booking, reservation, rent a car
Requires at least: 7.0
Tested up to:      7.2
Requires PHP:      8.2
Requires Plugins:  woocommerce
Stable tag:        6.9.0
License:           GPLv2 or later
License URI:       http://www.gnu.org/licenses/gpl-2.0.html
Plugin URI:        https://wpalemi.com/rentiva/
Author URI:        https://wpalemi.com/

Vehicle rental management for WordPress: fleet, availability, bookings and customers, with WooCommerce handling frontend payments.

== Description ==

MHM Rentiva is a vehicle rental management plugin for car and motorcycle rental businesses. You manage your fleet, availability and bookings from the WordPress admin; frontend payments are handled by WooCommerce, and administrators can also create and manage bookings manually.

Everything described below works in full. There are no vehicle, booking or listing caps, no feature timers, and no locked screens.

**Features:**

*   **Vehicle Management:** Add, edit and manage your fleet with detailed attributes (transmission, fuel type, seats, and your own custom features and equipment).
*   **Booking System:** Booking engine with calendar view, availability checking and automatic price calculation.
*   **Pricing calendar:** Set yearly seasons to the day, one-off special periods such as Christmas or Easter, and a multiplier for each weekday on one screen, with a twelve-month preview. A rental that runs from one season into another is priced day by day, and search, booking form, cart and order show the same total.
*   **Payment via WooCommerce:** Frontend payments go through WooCommerce, so you keep whatever payment gateways you already use. Native offline payment is supported for admin-created manual bookings.
*   **Pay at pickup (optional):** For businesses that take the whole amount when they hand over the vehicle. Visitors send a rental request without paying on the site; you approve or reject it and mark the payment at pickup. Off until you choose it under Settings > Payment.
*   **Customer Management:** Customer records, booking history, and CSV export of your customer list.
*   **Email Notifications:** Editable email templates for booking confirmations, cancellations, refunds and reminders.
*   **Customer Account Pages:** Bookings, favourites and payment history in the customer's WooCommerce account area.
*   **16 Shortcodes:** (one of them, the customer dashboard, retired in 6.2.0 and now only points to My Account) Search, results, vehicle grids and lists, vehicle details, booking form, availability calendar, comparison, testimonials, ratings, contact form, and the customer account views.
*   **16 Gutenberg Blocks:** One for each frontend shortcode, built on a Render Parity architecture — a block, its Elementor widget and its shortcode all delegate to the same renderer, so they produce identical output.
*   **17 Elementor Widgets:** The same components as Elementor widgets, with Elementor's own controls and live preview. (Two of the seventeen — Vehicle Card and Vehicles List — render the same underlying component with different presets, so the seventeen widgets cover sixteen distinct components.)
*   **Rental documents and record keeping:** Record your business details, show an optional prepayment notice at checkout, seal the rental agreement the customer accepts, issue pickup and return records from the booking screen and keep a booking's documents for a retention period you set. The agreement, the notice and the retention period are off until you turn them on; the box for pickup and return records is on every booking and can stay empty. These tools give you fields, settings and documents; meeting your legal obligations remains your business's responsibility.
*   **REST API:** Endpoints under `mhm-rentiva/v1` for availability checks, customer records and admin dashboard data.
*   **Translations:** Ships fully translated into Turkish, German, Spanish, French, Italian, Brazilian Portuguese, Dutch, Polish and Russian; translation-ready for any other language.

**Documentation and support**

*   [mhmrentiva.com](https://mhmrentiva.com/en/) — the plugin's own site: what it does, pricing and tutorials
*   [Documentation](https://maxhandmade.github.io/mhm-rentiva-docs/) — setup, pricing calendar, shortcodes, blocks and Elementor widgets, in English, Turkish, Spanish and German
*   [Support forum](https://wordpress.org/support/plugin/mhm-rentiva/)
*   [Source code and issue tracker on GitHub](https://github.com/MaxHandMade/mhm-rentiva)
*   [wpalemi.com](https://wpalemi.com/) — the author's site
*   [MaxHandMade on YouTube](https://www.youtube.com/channel/UC3qBE6ZCCEc8ugFUYXwtcpA) — WordPress and WooCommerce videos from the author

**Requirements:** WooCommerce. It is declared in the plugin header and checked on activation, so the plugin will not activate without it. WooCommerce provides the cart, checkout and payment gateways used for frontend bookings.

= External services =

This plugin makes no requests of its own to any third-party service: no analytics, no geolocation lookups, no remotely-hosted fonts or scripts. Every asset it loads, including its webfonts, is served from your own site. Nothing about your site, your bookings or your customers leaves your server through this plugin, unless you run Akismet as described next.

One thing you can choose: if you run the Akismet plugin on your site with your own API key, the contact form asks it about each message that passed the plugin's own spam rules, through Akismet's own code and under your Akismet account. That sends the sender's name, e-mail address, IP address, browser user-agent and the message, with your site address and language, to Akismet (terms: [https://akismet.com/tos/](https://akismet.com/tos/), privacy: [https://automattic.com/privacy/](https://automattic.com/privacy/)). This plugin opens no connection of its own for it, holds no key and does not ship Akismet. Without that plugin and key nothing is sent.

For completeness, the plugin's admin screens do contain ordinary hyperlinks to pages outside your site, which open only if you click them and send nothing when you do:

*   Its documentation at [https://maxhandmade.github.io/mhm-rentiva-docs/](https://maxhandmade.github.io/mhm-rentiva-docs/) (source: [https://github.com/MaxHandMade/mhm-rentiva-docs](https://github.com/MaxHandMade/mhm-rentiva-docs))
*   Its issue tracker at [https://github.com/MaxHandMade/mhm-rentiva/issues](https://github.com/MaxHandMade/mhm-rentiva/issues), linked from the About screen
*   The author's site and support page at [https://wpalemi.com/](https://wpalemi.com/) — terms: [https://wpalemi.com/terms/](https://wpalemi.com/terms/) , privacy policy: [https://wpalemi.com/privacy/](https://wpalemi.com/privacy/)
*   This plugin's own support forum at [https://wordpress.org/support/plugin/mhm-rentiva/](https://wordpress.org/support/plugin/mhm-rentiva/) and, in the setup wizard's e-mail step, links to the wp-mail-smtp and fluent-smtp plugin pages on WordPress.org
*   The author's YouTube channel at [https://www.youtube.com/channel/UC3qBE6ZCCEc8ugFUYXwtcpA](https://www.youtube.com/channel/UC3qBE6ZCCEc8ugFUYXwtcpA), linked from the About screen

These are links, not integrations: the plugin performs no HTTP request to any of them. A check in our build guards against reintroducing the specific third-party services earlier versions used — geolocation lookups, CDN-hosted fonts and scripts, analytics and Gravatar — by failing if any of those hosts reappears in the PHP we ship.

= Privacy =

MHM Rentiva stores its booking and customer records (such as names, e-mail addresses and phone numbers) locally in your WordPress database and does not transmit them anywhere.

Four other things it keeps are worth naming; three of them record an IP address, which in most jurisdictions counts as personal data in its own right.

If you publish the plugin's **contact form**, each submission is saved as a private record holding the sender's name, e-mail address, telephone number, company, the message itself, any file they attached, and the **IP address** and **browser user-agent** it was sent from. The record also keeps the rest of what the form submitted: which vehicle the enquiry was about, a preferred date, a priority, a rating, and which variant of the form was used. These records have no retention setting and are never removed automatically; you read and delete them yourself under MHM Rentiva → Contact Messages. A message the plugin's spam rules catch is saved the same way, without its file, and is listed under the Spam filter on that screen. Files attached to a contact message are stored in a plugin-owned folder inside your uploads directory (`wp-content/uploads/mhm-rentiva-private/contact/`) under a random name with no file extension. They are **not encrypted**. On Apache the folder ships with an `.htaccess` that denies direct access; on nginx you must add a `location ^~ /wp-content/uploads/mhm-rentiva-private/ { deny all; }` rule yourself, otherwise the only protection is the unguessable name and the folder's empty index page. If you use a plugin that copies every upload to external storage (a CDN or cloud offload plugin), exclude the `mhm-rentiva-private` folder in its settings, or it may copy these files as well — or, if it moves files away from your server, contact attachments may fail to upload. The file is deleted when the message is permanently deleted, and when the plugin is deleted with its "Wipe all data on uninstall" setting turned on. On a multisite network that wipe covers the main site only: delete the other sites' `mhm-rentiva-private/contact/` folders by hand. A copy is also sent as an attachment of the notification e-mail, which this plugin does not control once sent. Attachments saved by earlier versions were public files in the normal uploads folder; updating moves those it can positively identify into the private folder and lists the rest in an admin notice.

If you publish the plugin's **rating form**, each review is stored as an ordinary WordPress comment, so WordPress itself records the reviewer's IP address and browser user-agent alongside it, exactly as it does for any comment — and for a review left by someone who is not logged in, the name and e-mail address they typed. Those guest reviews are reachable through Tools → Export/Erase Personal Data, which matches comments by e-mail address. From version 6.0.1, a review left by a logged-in customer is saved the same way WordPress saves any comment from a signed-in visitor: against their user ID, and with the display name, e-mail address and website address from their profile written onto the comment. Those reviews are matched by the same Export/Erase tools, on the account's e-mail address. Reviews that logged-in customers left in earlier versions carry no name and no e-mail address on the comment, and updating does not fill them in, so the Export/Erase tools — which look comments up by e-mail address — do not return those older ones; remove them from the Comments screen instead.

The **activity log** records, for each entry, the IP address and browser user-agent of the request that produced it, along with the WordPress user ID where there is one. Unlike contact messages, log entries are deleted automatically after a retention period you set in the plugin's settings (30 days by default).

The **e-mail log** records, for each message sent through the plugin's notification system, the recipient address, the subject, whether delivery succeeded, and the booking details the message was built from — which for a booking e-mail means the customer's name, contact details and rental dates. The assembled message body itself is not stored. This log has its own retention setting on the same terms (also 30 days by default).

Booking records themselves do not store an IP address: no code path in this version writes one, whether the booking comes through WooCommerce checkout or an administrator enters it by hand. Records created by older versions may still carry an IP address and user-agent; where they exist they have no expiry and go only when the booking is permanently deleted.

If you keep a privacy policy, these are the parts of the plugin it should describe.

The plugin registers personal-data exporters and erasers with Tools → Export/Erase Personal Data: bookings, contact messages, the e-mail log and account details are exported; the same four and the application log are erased. A closed booking is anonymised; an active booking is kept, so the rental can still be carried out, and the erasure report names it.

= A paid version exists =

A separate paid Rentiva plugin adds a multi-vendor marketplace, VIP transfers with location-based routes, customer messaging, advanced reports and vendor payouts. It is a separate add-on plugin. Nothing described on this page is withheld or limited to promote it, and this plugin never advertises it to you in the admin.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/mhm-rentiva` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Install and activate WooCommerce first. It is a required dependency: activation is refused without it.
4. Use the Settings menu to configure your vehicle features, equipment, and module preferences.

== Source code ==

Most of this plugin is plain, human-readable PHP with no build step.

Six admin screens (Dashboard, Pricing calendar, Customers, Contact Messages, About and Shortcode Pages) are built in React. Their compiled bundles ship in `build/admin/`. They are generated from un-minified React sources that are NOT part of this ZIP: those live in the public GitHub repository linked below, under `src-react/`, next to the build tooling. What does ship under `src-react/` is plain CSS: the six screens' stylesheets and the shared admin stylesheet (`src-react/shared/admin.css`) that the vehicle, booking and add-on list screens load directly. No obfuscated code is bundled.

The build tooling itself (`package.json`, `webpack.config.js`) is not included in this plugin's ZIP -- it lives only in the public GitHub repository, alongside the same `src-react/` sources:

[https://github.com/MaxHandMade/mhm-rentiva](https://github.com/MaxHandMade/mhm-rentiva)

To rebuild the admin bundles from source, clone or download that repository and run the following from the repository root:

`npm install`
`npm run build`

The build uses [@wordpress/scripts](https://www.npmjs.com/package/@wordpress/scripts) (webpack). Run `npm start` instead of `npm run build` for a watched development build.

= Bundled third-party libraries =

Three bundled JavaScript libraries and one webfont ship with the plugin -- two of the libraries on the front end, one in the admin dashboard only -- all permissively licensed and with public upstream source.

Two are pre-built (minified) under `assets/vendor/`:

*   **flatpickr** v4.6.13 — date picker, MIT License. Source: [https://github.com/flatpickr/flatpickr](https://github.com/flatpickr/flatpickr)
*   **Swiper** 14.1.0 — touch slider, MIT License. Source: [https://github.com/nolimits4web/swiper](https://github.com/nolimits4web/swiper)

One is compiled into the admin dashboard bundle (`build/admin/dashboard.js`) by the build described above, and is declared as a dependency in `package.json`:

*   **Chart.js** v4.5.1 — dashboard charts, MIT License. Source: [https://github.com/chartjs/Chart.js](https://github.com/chartjs/Chart.js)

One webfont is bundled under `assets/vendor/fonts/`, served from your own site rather than from a font CDN:

*   **Plus Jakarta Sans** — SIL Open Font License 1.1, with the license text shipped alongside it at `assets/vendor/fonts/LICENSE-Plus-Jakarta-Sans.txt`. Source: [https://github.com/tokotype/PlusJakartaSans](https://github.com/tokotype/PlusJakartaSans)

None of these libraries is modified from its upstream release; their full source is public on the repositories linked above.

== Frequently Asked Questions ==

= Does it work with WooCommerce? =
It requires it. WooCommerce handles frontend checkout and payment, so your existing payment gateways
work as they are, and the plugin will not activate without it. Bookings an administrator creates by
hand can still be settled offline, without going through checkout.

= When does the customer pay the remainder of a deposit booking? =
You choose under Settings → Booking → Remaining payment; both options are free. The default is "At pickup": the customer pays the deposit online and the rest when collecting the vehicle, as before. With "Online, by the end of the free cancellation period" the customer pays the remainder through your site before the free cancellation period ends. If it is not paid by then, the booking is cancelled and the deposit is not refunded. The deposit option is not offered when pickup is less than the cancellation period plus 24 hours away; the customer then pays in full.

= Can I charge different prices by season, on holidays or at weekends? =
Yes. Under MHM Rentiva → Pricing calendar you add seasons that repeat every year, special periods with their own dates and a multiplier for each day of the week. Tick "Apply season and special period prices" to use the seasons and special periods; the preview shows the price rule of every day for the next twelve months before you save.

= Can I add custom features to vehicles? =
Absolutely. You can add, rename, or remove custom features and equipment via the Vehicle Settings page.

= Are there any limits on how many vehicles or bookings I can have? =
No. There are no caps of any kind.

= Does the plugin contact any external server? =
No. It makes no third-party requests of its own — see the "External services" section above, which also covers the Akismet plugin if you run it yourself.

= Is it mobile-ready? =
Yes, all frontend components and admin settings are fully responsive.

= Does it work on a WordPress multisite network? =
Yes, and it can be network-activated. One limit is worth knowing before you plan around it: the
parts that manage WordPress user accounts -- the Customers screens and creating a customer account
from a booking -- require a Super Admin. WordPress itself reserves user management for the network
level on multisite, so a site administrator will not see those screens even though they can use
everything else. Vehicles, bookings, add-ons, payments and all frontend features work normally for
a site administrator.

= Does it work on a multilingual site? =
Yes, tested with Polylang. Make the plugin's pages (search results, vehicle details, booking form) once per language and connect them as translations; links then lead to the page in the visitor's language. Do not translate the vehicles themselves: each copy would have its own calendar and the same vehicle could be rented twice for the same days. MHM Rentiva warns you in the admin area when your language plugin is set that way. Texts you typed for a vehicle, such as its description, are shown as you wrote them in every language.

= Which page builders are supported? =
Gutenberg and Elementor, plus plain shortcodes for any other theme or builder. All three render identical output.

= Why does wp-login.php send me to the My Account page, and can I turn that off? =
By default the plugin routes wp-login.php to your WooCommerce My Account page, so customers meet one
login form styled like the rest of your site rather than the plain WordPress one. It deliberately steps
aside where the real form is needed: submitting the login form itself, logging out, password reset and
lost-password links, e-mail confirmation links, anyone who can manage plugins, and any site where
WooCommerce is inactive.

If you would rather keep the standard WordPress login page, add this to your theme's functions.php or a
small plugin of your own:

`add_filter( 'mhmrentiva_takeover_login', '__return_false' );`

The default is `true`. The filter is read while the plugin sets up its hooks, on the `init` action at
priority 2, so add it somewhere that runs before then — a theme's functions.php or an ordinary plugin
file is early enough.

= My site is behind Cloudflare (or another reverse proxy / CDN) — will rate limiting still work correctly? =

By default, no — and this is worth fixing. The plugin's anonymous rate limits (contact form submissions,
price and availability lookups on the booking form, and others) are counted per visitor IP address, read
from the server's `REMOTE_ADDR`. Behind Cloudflare or any reverse proxy, `REMOTE_ADDR` is the proxy's own
edge IP, the same for every visitor — so instead of limiting each visitor separately, the plugin
effectively limits your whole site to one shared bucket (for example, the contact form's default of 5
submissions per 5 minutes becomes 5 submissions per 5 minutes for every visitor combined).

This default is intentional, not an oversight: trusting a header like `X-Forwarded-For` automatically
would let anyone bypass rate limiting outright, since that header can be set by any visitor unless your
proxy is configured to overwrite it. If you know your proxy overwrites it — which Cloudflare does — you
can opt the specific header back in:

`add_filter( 'mhmrentiva_trusted_proxy_ip_headers', function () {
    return array( 'HTTP_CF_CONNECTING_IP' ); // Cloudflare
} );`

Add this to your theme's functions.php or a small plugin of your own. List headers in priority order —
the plugin uses the first one present that holds a valid public IP address, falling back to `REMOTE_ADDR`
if none match. Only add a header your proxy is actually configured to set and protect; adding one that
ordinary visitors can also send re-opens the bypass this default closes.

== Screenshots ==

1. Search and results: the search strip, filters, and vehicle cards with the total for the chosen dates.
2. Vehicle page: photo gallery, highlights, rental conditions, the availability calendar and the booking card.
3. Booking form: dates, additional services, the rental agreement the customer accepts, and the price summary with the deposit.
4. My Account: the customer's upcoming, past and cancelled bookings.
5. Admin dashboard: bookings, booking value, upcoming operations, booking statuses and quick actions.
6. Bookings list: status tabs, payment and payment-method filters, deposit and remaining amounts.
7. Vehicle editor: gallery, daily price, specifications, deposit and features.
8. Settings: booking rules such as the default rental days, cancellation deadline and payment deadline.
9. Pricing calendar: twelve-month preview, yearly seasons, weekday multipliers and the price worked out for one day.
10. Pricing calendar: editing a special period with its own dates and multiplier.

== Changelog ==

WordPress.org shows at most 5,000 characters of this section, so it lists what a site owner needs for the release since the version in the directory. The complete history, in English and Turkish, ships with the plugin as changelog.json and changelog-tr.json.

= 6.9.0 =
* MHM Rentiva Pro users: update Pro to 6.9.1 before you turn on "Pay at pickup"; an older Pro counts requests nobody has paid as revenue. No database step runs when you update from 6.7.x or 6.8.x.
* New: Settings > Payment > Rental Payment Type > "Pay at pickup". Visitors send a rental request without paying on the site, staff approve or reject it, and the whole amount is due at pickup. Off until you choose it.
* New: a request nobody approves in time is cancelled by itself, the payment is marked in the booking, and three customer e-mails go with a request (received, approved, declined).
* Fixed: cancelling one vehicle of an unpaid order that holds several no longer cancels the others.
* Fixed: a refund the payment method had already sent is no longer deleted from the order when the booking could not be read at that moment.
* Fixed: "Approve" on a bookings list left open no longer confirms a booking that was cancelled meanwhile.

= 6.8.0 =
* MHM Rentiva Pro needs no update: Pro 6.9.0 works with this release. No database step runs when you update from 6.7.x.
* Fixed: cancelling one of several bookings paid in the same order no longer refunds the whole order or cancels the others. The cancelled booking waits for a refund review; refund its own order line in WooCommerce.
* Fixed: My Account, e-mails and the booking screens show what was paid and refunded for that booking, not for the whole order.
* Fixed: once the payment of a booking has gone back, its refund box says so instead of "no money moved". When the refund was only recorded, it asks you to check the transfer.
* Changed: the same-day and advance booking rules are also checked by the server: booking form, price, availability, search and a rental waiting in the cart. Bookings entered by staff are not limited.
* Fixed: the booking form offers half hours and says why a date cannot be booked; the vehicle page opens on free dates.
* Added: a theme package can add sample vehicles, which visitors see but cannot rent, and its own setup wizard steps. The wizard deletes untouched samples in one step.
* Fixed: a vehicle that does not exist answers "not found"; sliders, vehicle cards, My Account and the cart fit phones and block themes better.

= 6.7.1 =
* MHM Rentiva now requires PHP 8.2 or newer (it was 8.1). WordPress does not install this update on PHP 8.1; ask your host for a newer PHP. No database step runs. MHM Rentiva Pro needs no update.
* Fixed: with WooCommerce 11.4, a customer who retried a refused payment could, in a rare case, land on "order received" with nothing paid and nothing booked.
* Fixed: the vehicle list, the grid and the featured vehicles sort by newest, popularity, price and rating as chosen. Sorting by rating keeps vehicles without reviews; sorting by featured no longer slows the page down.
* Tested with WooCommerce 11.4, Elementor 4.4 and PHP 8.5.

= 6.7.0 =
* MHM Rentiva Pro users: update MHM Rentiva first, then Pro to 6.9.0. This update runs one database step: it moves your season and weekend settings into the new pricing calendar. Your prices stay the same (two rare exceptions are in changelog.json).
* New: MHM Rentiva > Pricing calendar: yearly seasons to the day, one-off special periods, a multiplier for each weekday and a twelve-month preview. The season, weekend and base price fields left Settings > Vehicle Management.
* Changed: the minimum and maximum rental days apply in the booking form, the cart, checkout and bookings entered or changed by staff. Staff can save outside the rules; the booking history notes it.
* Changed: a rental waiting in the cart moves to the current price. If the total changed, the order is refused once so that the customer sees the new total before paying.
* Fixed: after a declined payment the customer can try again, or switch between deposit and full payment, without being blocked by their own first attempt.
* Fixed: a rental paid in full keeps no leftover deposit; a failed order no longer changes a rental under way or removes a payment recorded by hand; the vehicle list sorts by price and by featured as documented.
* Fixed: on WordPress 7.2 the database step could stop one request with a fatal error when it wrote to the log.

= 6.6.3 =
* MHM Rentiva Pro needs no update: Pro 6.8.1 works with this release. No database step runs on this update.
* Fixed: on the booking screen, "Update" did not save a booking without an agreement copy, for example one entered by staff, until both reason fields of the "Handover and return" box were filled in, one of them in the hidden Return tab. Empty fields in that box no longer stop it.

== Upgrade Notice ==

= 6.9.0 =
Adds "Pay at pickup": rental requests without a payment on the site, off until you choose it. MHM Rentiva Pro: update Pro to 6.9.1 before you turn it on. Coming from 6.6.x or older, this also moves season prices into the pricing calendar.

= 6.8.0 =
Cancelling one of several bookings paid in one order no longer refunds the whole order. Date rules are checked by the server too. Coming from 6.6.x or older, it also moves season prices into the pricing calendar; then update MHM Rentiva Pro to 6.9.0.

= 6.7.1 =
Requires PHP 8.2. Fixes a rare payment problem with WooCommerce 11.4 and the sorting of vehicle lists; sorting by featured is also much faster. No Pro update needed.

= 6.7.0 =
Adds the pricing calendar and moves your season and weekend prices into it; your prices stay the same. Rental day limits apply on every booking path and carts follow the current price. MHM Rentiva Pro: update Pro to 6.9.0 after this.

= 6.6.3 =
Fixes "Update" not saving bookings without an agreement copy, for example those entered by staff. No Pro update needed.

= 6.6.2 =
Shows booked days in the booking form's and the vehicle page's date pickers, groups search-bar pickup locations by city and makes damage notes multi-line. No Pro update needed.

= 6.6.1 =
Stops payment buttons from re-confirming cancelled bookings, counts money paid through a replaced remaining-payment link and stops the agreement print page from saving. MHM Rentiva Pro: update Pro to 6.8.1 as well.

= 6.6.0 =
Adds optional rental documents: business details, a prepayment notice, the sealed rental agreement, pickup and return records and a retention period. MHM Rentiva Pro: update Pro to 6.8.0 together with this.

= 6.5.2 =
Prints e-mail placeholder values as text (security), shows bank-transfer customers the time to pay by, groups the pickup location filter by city and fixes several booking and account details. MHM Rentiva Pro: update Pro to 6.7.2 together with this.

= 6.5.1 =
Orders calendar vehicles by next pickup, opens the search bar on your Default Rental Days setting and fixes several admin and booking-form details. MHM Rentiva Pro: update Pro to 6.7.1 after this.

= 6.5.0 =
Adds an optional online payment of the remaining amount (Settings > Booking Management > Remaining payment; At pickup stays the default) and five bundled translations, and escapes formulas in the customer CSV. MHM Rentiva Pro: update Pro to 6.7.0 after this.

= 6.4.1 =
Fixes the bookings calendar summary (times, prices, dates) and dashboard dates, and sends one welcome e-mail when WooCommerce creates the customer's account.

= 6.4.0 =
Requires WordPress 7.0. New search, booking form, calendar and vehicle card markup: clear your page cache after updating. Taxes now come only from WooCommerce > Settings > Tax, and seasonal prices are charged as shown. MHM Rentiva Pro: update Pro to 6.5.0 after this.

= 6.3.1 =
Elementor-built pages are found: "Book now" buttons open your booking page again. On Elementor sites the vehicle pages may move under your vehicle-details page (old addresses redirect).

= 6.3.0 =
Unticked e-mail templates and the "Send Booking Notifications" switch now really stop sending, and cancelled bookings send the customer one e-mail. Check your e-mail settings and Settings > Payment after updating. MHM Rentiva Pro users: update Pro to 6.4.0 after this.

= 6.2.1 =
Privacy fix: Elementor pages with Rentiva widgets could expose the saving user's account data to site search. A background job cleans affected pages. Purge page caches and search indexes after updating.

= 6.2.0 =
Contact attachments move to a private folder and the customer dashboard is retired. Ten hooks were removed: custom code using them stops working. MHM Rentiva Pro 6.1.0 or older breaks on the vendor panel: update MHM Rentiva Pro to 6.3.0.

= 6.0.1 =
Cleanup and bug-fix release. No action required; an automatic one-time migration removes some internal database indexes. If you build pages with this plugin's blocks, this release repairs the favourite and compare buttons on them.

= 6.0.0 =
Major release. Data migrates automatically, but 113 hooks and every post type name were renamed: custom code that hooks or queries them stops working silently. See the changelog before updating.

= 5.1.0 =
Security hardening and WordPress.org compliance. No action required; your settings and data are unaffected.

= 5.0.2 =
Compliance housekeeping and translation improvements. No action required; your settings and data are unaffected.

= 5.0.1 =
Maintenance and translation update. No action required.

= 5.0.0 =
First WordPress.org release.
