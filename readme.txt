=== MHM Rentiva – Car Rental Booking for WooCommerce ===
Contributors:     maxhandmade
Tags:             car rental, vehicle rental, rent a car, booking, rental
Requires at least: 7.0
Tested up to:      7.2
Requires PHP:      8.2
Requires Plugins:  woocommerce
Stable tag:        6.10.0
License:           GPLv2 or later
License URI:       http://www.gnu.org/licenses/gpl-2.0.html
Plugin URI:        https://wpalemi.com/rentiva/
Author URI:        https://wpalemi.com/

Car rental plugin for WooCommerce: fleet, availability calendar, seasonal prices, deposit or pay at pickup. No vehicle or booking limits.

== Description ==

MHM Rentiva turns a WooCommerce shop into a booking site for a car or motorcycle rental business. Visitors search by date, see the total and book; you manage fleet, prices and bookings in the WordPress admin.

Everything on this page works in full. There are no vehicle, booking or listing caps, no feature timers and no locked screens.

= Vehicles and availability =

*   Your fleet with photos, transmission, fuel type, seats and your own features and equipment.
*   An availability calendar on the vehicle page, and a check against every booking before a sale.
*   Search by date with filters; the cards show the total for the chosen days.

= Prices =

*   Yearly seasons to the day, special periods such as Christmas or Easter, and a multiplier for each weekday, with a twelve-month preview.
*   A rental that runs from one season into another is priced day by day. Search, booking form, cart and order show the same total.

= Bookings and payment =

*   Full payment or a deposit, through the WooCommerce payment methods you already use. The rest is paid at pickup or online.
*   Pay at pickup, if you prefer: visitors send a request without paying on the site, and you approve or decline it. Off until you choose it.
*   One-page booking: dates, extras, rental agreement and payment together on the checkout page.
*   Bookings you enter by hand, with offline payment.

= Customers =

*   Bookings, favourites and payment history in the customer's WooCommerce account.
*   E-mails for confirmation, cancellation, refund and reminder, with texts you can edit.
*   Customer records and a CSV export.
*   Rental agreement, pickup and return records and a retention period. These tools give you fields, settings and documents; meeting your legal obligations remains your business's responsibility.

= Your pages =

*   16 blocks, 17 Elementor widgets and 16 shortcodes that draw the same output. One of the shortcodes, the customer dashboard, now only points to My Account.
*   Ready in Turkish, German, Spanish, French, Italian, Brazilian Portuguese, Dutch, Polish and Russian. On a multilingual site links follow the visitor's language.
*   A REST API under `mhm-rentiva/v1` for availability, customers and dashboard data.

= Documentation and support =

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

WordPress.org shows at most 5,000 characters of this section, so it lists what a site owner needs for the release since the version in the directory. Older releases are in changelog.json and changelog-tr.json, which ship with the plugin and are [on GitHub](https://github.com/MaxHandMade/mhm-rentiva/blob/main/changelog.json).

= 6.10.0 =
* MHM Rentiva Pro users: update Pro to 6.10.0 too, Pro first. No database step runs when you update from 6.7.x or newer.
* New: on a multilingual site (tested with Polylang) links, vehicle addresses, the language menu and hreflang lead to the page in the visitor's language.
* New: a warning when your language plugin keeps a translated copy of every vehicle, because one car could then be rented twice.
* Fixed: on a Polish or Russian site the date fields of the booking form stayed locked.
* New: Dutch, Polish and Russian translations.
* New: Settings > Payment > "One-page booking": dates, extras and payment on the checkout page. On for a first installation, off on a site that already runs the plugin.
* New: a search with dates is filtered and sorted by the total its cards show.
* Changed: a cancelled booking that shares its order refunds its own share through the order's payment method; when the share is not certain, a person decides.
* Fixed: a refund that was sent, but whose record WooCommerce could not keep, is not sent a second time by MHM Rentiva.
* Changed: bank transfers get 24 hours on a first installation, never longer than the pickup; an existing site is asked once. E-mail and My Account show the bank accounts and the amount to send.
* Fixed: "Approve" on a booking whose payment deadline has passed checks the dates first.
* Fixed: a vehicle with a password is not named in lists, search, feeds and the sitemap; its page asks for the password.
* Fixed: the booking form works again after the browser's back button, and chosen extras survive a reload.
* Fixed: every vehicle page names its own address to search engines, and opens when WordPress is installed in a folder.
* Changed: clearly visible form field edges, smaller photos on phones, search filters that close where they do not fit.
* Privacy: what was typed into the contact and review forms never reaches the address bar; a transfer passenger's address is exported and erased with the other personal data.

= 6.9.0 =
* MHM Rentiva Pro users: update Pro to 6.9.1 before you turn on "Pay at pickup"; an older Pro counts requests nobody has paid as revenue. No database step runs when you update from 6.7.x or 6.8.x.
* New: Settings > Payment > Rental Payment Type > "Pay at pickup". Visitors send a rental request without paying on the site, staff approve or reject it, and the whole amount is due at pickup. Off until you choose it.
* New: a request nobody approves in time is cancelled by itself, the payment is marked in the booking, and three customer e-mails go with a request (received, approved, declined).
* Fixed: cancelling one vehicle of an unpaid order that holds several no longer cancels the others.
* Fixed: a refund the payment method had already sent is no longer deleted from the order when the booking could not be read at that moment.
* Fixed: "Approve" on a bookings list left open no longer confirms a booking that was cancelled meanwhile.

== Upgrade Notice ==

= 6.10.0 =
Links follow the visitor's language on multilingual sites; Polish and Russian booking forms work again. MHM Rentiva Pro: update Pro to 6.10.0 first. Coming from 6.6.x or older, this also moves season prices into the pricing calendar.
