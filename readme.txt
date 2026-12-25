=== Perdita Core ===
Contributors: eric1985
Tags: forms, seo, caching, security, newsletter
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.19.44-beta
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The free companion plugin for the Perdita theme. SEO, forms, caching, security, email, and more, as modules you turn on one at a time.

== Description ==

Perdita Core adds the site features the Perdita theme leaves out. WordPress theme rules keep SEO output, contact forms, page caching, and custom post types out of a theme, so they live in this plugin. You set your site's design in the theme and your site's features in Perdita Core.

**Perdita Core needs the free Perdita theme.** The theme is GPL, and it isn't in the WordPress.org theme directory yet. Download the zip at https://perdita.app/download (no account, no key), upload it under Appearance, Themes, and activate the theme. With any other theme active, Perdita Core loads no module and tells you why in a notice. A firewall you turned on keeps running.

<!-- wporg-strip:start -->
Perdita Core is in public beta. Report a bug in the plugin's support forum on WordPress.org.

<!-- wporg-strip:end -->
Every feature is a module. For a module you turned off, Perdita Core adds no admin menu, touches no tables, and loads none of the module's code. The one exception: Perdita Core reads one setting on every request to see your firewall setting. Turn modules on and off under Perdita in the admin menu.

**Modules**

* **SEO.** Titles, meta descriptions, Open Graph and Twitter cards, schema, canonical URLs, and an import of your settings from another SEO plugin.
* **Breadcrumbs.** A trail for posts, pages, archives, and search, as a block, a shortcode, or a template tag.
* **Image SEO.** Alt text from the filename for new and old images, and an image sitemap.
* **IndexNow.** Tell Bing, Yandex, and other IndexNow search engines when you publish, update, or remove a post.
* **Forms.** Build a contact form, store entries in your own database, and stop spam with a honeypot, rate limiting, and optional Cloudflare Turnstile.
* **Caching and performance.** Page caching, browser cache headers, cache preloading, gzip copies, and an option to serve cached pages early.
* **Security.** A firewall, login rate limiting, security headers, a locked file editor, and blocks for XML-RPC and author enumeration.
* **Email delivery (SMTP).** Send site mail through your own SMTP server.
* **Email subscriptions.** Readers subscribe and get a note when you publish, with double opt-in and one-click unsubscribe.
* **Analytics and consent.** Google Analytics 4 and a cookie banner that sets Google Consent Mode v2.
* **Backups.** On-demand and scheduled backups of your database and files, with restore.
* **Related posts.** Matched by shared categories and tags on your own server.
* **Sales.** A small store for digital downloads and simple physical products, with Stripe Checkout.
* **Search Console and PageSpeed Insights.** Search clicks, impressions, top queries, and Core Web Vitals in wp-admin, with your own Google credentials.
* **MCP server.** Let an AI client you approve manage posts and pages through an authenticated API.
* **Switch to Perdita.** Bring your settings over from other caching, SEO, email, analytics, consent, security, and forms plugins. The Switch screen lists each plugin Perdita Core can read.

<!-- wporg-strip:start -->
**Defaults**

SEO, Forms, Breadcrumbs, and IndexNow are on when you activate, and every other module is off. With IndexNow on, your site sends api.indexnow.org the addresses of each post you publish, update, or remove, its archive pages, and your home page. Forms contacts Cloudflare only after you enter your own Turnstile keys.
<!-- wporg-strip:end -->
<!-- wporg-only:start
**Defaults**

SEO, Forms, and Breadcrumbs are on when you activate, and every other module is off. A fresh install contacts no outside service. Forms contacts Cloudflare only after you enter your own Turnstile keys.
wporg-only:end -->

**Perdita Pro**

Perdita Pro is a separate paid plugin with more modules. Perdita Core is complete without Pro. See https://perdita.app/pricing.

== Installation ==

1. Install and activate the Perdita theme from https://perdita.app/download, or a child theme of Perdita.
2. Install and activate Perdita Core from the Plugins screen.
3. Open **Perdita** in the admin menu and turn on the modules you want.

== Frequently Asked Questions ==

= Do I need the Perdita theme? =

Yes. Perdita Core builds on the theme's settings and design tokens, so your forms, banners, and store match your site. After you switch to another theme, you keep your settings and data, and you get your modules back when you activate Perdita.

= Does Perdita Core contact outside services? =

<!-- wporg-strip:start -->
Two requests are on by default: the update check and IndexNow. The External services section names each service, what Perdita Core sends, and when.
<!-- wporg-strip:end -->
<!-- wporg-only:start
Only after you turn on a module that uses one, and Forms only after you enter your own Turnstile keys. The External services section names each service, what Perdita Core sends, and when.
wporg-only:end -->

= What happens to my data if I delete the plugin? =

Perdita Core keeps form entries, form definitions, Forms settings, subscribers, orders, products, the SMTP log, SEO settings, and backup archives. Perdita Core removes the other module settings, the module toggles, cached data in the database, rate limit records, MCP clients and tokens, scheduled tasks, page cache files, and the firewall log.

= Where do I get help? =

Ask in the plugin's support forum on WordPress.org. We answer questions about Perdita Core's own modules. We don't support custom code or other plugins. For Perdita Pro, write to support@perdita.app.

== External services ==

<!-- wporg-strip:start -->
Perdita Core contacts an outside service for the update check and for a module you turned on, and Forms only after you enter your own Turnstile keys. IndexNow and the update check are on by default.

* **Perdita update check** (always on in the copy from perdita.app). From wp-admin, cron, or WP-CLI, your site asks perdita.app for a JSON file that lists the current version. Your site sends no site data, no domain, and no identifier with the request. Remove `inc/class-perdita-core-updater.php` to turn the check off. Terms: https://perdita.app/terms Privacy: https://perdita.app/privacy
<!-- wporg-strip:end -->
<!-- wporg-only:start
Perdita Core contacts an outside service only for a module you turned on, and Forms only after you enter your own Turnstile keys. A fresh install contacts no outside service.

wporg-only:end -->
* **IndexNow** (IndexNow module). When you publish, update, or remove a public post, your site sends api.indexnow.org, or each hostname you enter in the Engines box, your site's hostname, your IndexNow key, the address of your key file, and the addresses of the post, its archive pages, and your home page. The request's user agent names Perdita Core's version and your site address. Your site sends nothing while WordPress discourages search engines. Service: https://www.indexnow.org/ Terms, with a privacy section: https://www.indexnow.org/terms
* **Cloudflare Turnstile** (Forms and Security modules, after you enter your own Turnstile keys). Visitors' browsers load the Turnstile script from challenges.cloudflare.com on your contact form and on the login, registration, and lost password forms. Your site sends challenges.cloudflare.com your Turnstile secret key, each visitor's Turnstile token, and the visitor's IP address to check the answer. Service: https://www.cloudflare.com/products/turnstile/ Terms: https://www.cloudflare.com/website-terms/ Privacy: https://www.cloudflare.com/turnstile-privacy-policy/
<!-- wporg-strip:start -->
* **Google Analytics** (Analytics module, after you enter a measurement ID). Visitors' browsers load gtag.js from www.googletagmanager.com, and Google receives data about each visit. In opt-in mode, the default, Perdita Core loads gtag.js only after a visitor accepts the banner, and Google receives nothing before that. In opt-out mode, Perdita Core loads it until a visitor opts out. With Global Privacy Control, Perdita Core never loads gtag.js. Service: https://developers.google.com/analytics Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy
<!-- wporg-strip:end -->
<!-- wporg-only:start
* **Google Analytics** (Analytics module, after you enter a measurement ID). Visitors' browsers load gtag.js from www.googletagmanager.com, and Google receives data about each visit. Perdita Core loads gtag.js only after a visitor accepts the banner, and Google receives nothing before that. With Global Privacy Control, Perdita Core never loads gtag.js. Service: https://developers.google.com/analytics Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy
wporg-only:end -->
* **Google PageSpeed Insights** (PageSpeed module). When you run a test, your site sends www.googleapis.com the page's address and your API key. Service: https://developers.google.com/speed/docs/insights/v5/about Terms: https://developers.google.com/terms Privacy: https://policies.google.com/privacy
* **Google Search Console** (Search Console module). You approve an OAuth app from your own Google Cloud account at accounts.google.com. Your site sends oauth2.googleapis.com and www.googleapis.com your client ID, client secret, tokens, and site address, and reads your search data. Service: https://developers.google.com/webmaster-tools Terms: https://developers.google.com/terms Privacy: https://policies.google.com/privacy
* **Stripe** (Sales module, with your own Stripe keys). At checkout, your site sends api.stripe.com the customer's email, the items, and the order number. The customer pays on Stripe's page, and Stripe keeps the card details. Service: https://stripe.com/ Terms: https://stripe.com/legal/ssa Privacy: https://stripe.com/privacy
* **WordPress.org** (Security module's core file check, off until you turn the check on). Once a day, and when you press Check now, your site asks api.wordpress.org for the official file checksums and sends your WordPress version and language. Service: https://wordpress.org/ Privacy: https://wordpress.org/about/privacy/ WordPress.org publishes no terms for this API.
* **Your SMTP server** (SMTP module). Perdita Core hands your site's email to the server you enter.
* **Your CDN** (Caching module, after you enter a CDN hostname). Visitors' browsers load your site's images, fonts, and media from the hostname you enter.
* **OpenRouter, Anthropic, or OpenAI** (the editor's Describe a section tool). You see the tool only when your copy of the Perdita theme has an AI provider connected. When you use the tool, your site sends your description to that provider. OpenRouter: https://openrouter.ai/ Terms: https://openrouter.ai/terms Privacy: https://openrouter.ai/privacy Anthropic: https://www.anthropic.com/ Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy OpenAI: https://openai.com/ Terms: https://openai.com/policies/services-agreement/ Privacy: https://openai.com/policies/privacy-policy/

With the MCP module, you open an authenticated API on your own site to an AI client you approve. Perdita Core contacts no outside service for MCP.

Perdita Core encrypts the keys, secrets, and passwords you enter with a random key it creates for your site.

== Changelog ==

= 0.19.44-beta =
* Security: Perdita Core writes no PHP file. The firewall and the page cache run from the plugin's own folder. With Perdita Pro, you keep the early firewall and the early page cache, and Perdita Pro moves your files on the first page load after the update.
* Security: without Perdita Pro, the update takes out the old firewall loader, the old cache drop-in, and their folders. The firewall runs once WordPress loads your plugins, and it keeps its log in your database.
* Security: the firewall reads no WordPress sign-in cookie. In block mode, it checks a signed-in visitor on init, by capability.
* Security: Perdita encrypts your saved passwords and keys with a random key of its own, and saves the old ones again with that key. Set PERDITA_SECRET_KEY in wp-config.php to keep the key out of your database.
* Security: Form entries, order details, the subscriber list's pages, and the cached page search ask for a WordPress nonce. On Form entries, pick a form and click View.
* Security: Perdita names its private files with a random secret of its own.
* Security: AI apps need an administrator to turn on registration before they can register themselves. Sites with registered apps keep registration on.
* Change: backups and page cache files are in uploads/perdita-core/. Perdita moves your backups. On nginx, replace your rules with the new ones on the Caching and Backups screens.
* Change: Perdita Core never edits wp-config.php. You can delete the WP_CACHE line if you don't run Perdita Pro or another cache.
* Change: the browser cache rules in .htaccess go away when you turn the setting, the module, or the plugin off.
* Fix: deleting Perdita Core removes everything it made except what the FAQ says it keeps.
* Fix: only administrators can turn modules on or off, and you can dismiss the missing-theme notice.
* Change: Perdita no longer registers Contact Form 7's shortcode name.
* Fix: a backup restores into your content folder when you renamed wp-content.
* Fix: with Trust my proxy already on and no X-Forwarded-For on your request, the Security screen tells you to ask your host for the header, not to turn the box on.
* Fix: when Perdita Core can't fetch its update manifest, the error tells you to click Check again on Dashboard, Updates, since Perdita remembers a failed fetch for 2 hours.
* Change: Switch to Perdita asks you to type your FluentSMTP password when FluentSMTP encrypted the password.
* Security: an unsubscribe click and a request for an unlock link each check a WordPress nonce.
* Security: over MCP, publishing a page needs the publish_pages capability.
* Fix: restoring your oldest backup no longer deletes that backup first.
* Fix: a backup schedule comes back when you turn Perdita Core off and on again.
* Fix: PageSpeed tells you when Google didn't return a result.
* Change: the core file check sends no site address to WordPress.org.

= 0.19.43-beta =
* Change: Perdita Core needs WordPress 6.9 or later. The page cache and the CDN rewrite now work inside WordPress's own template output buffer and open no buffer of their own.
* Change: Analytics loads Google's tag only after a visitor accepts when you ask for consent first. A decline, Global Privacy Control, or a respected Do Not Track loads nothing from Google.
* Change: the firewall log cleans every field it writes and never records a cookie value.
* Change: Perdita writes .htaccess, robots.txt, and llms.txt in your site's home folder, the one WordPress uses, and keeps the page cache in the uploads folder only.
* Security: Perdita sanitizes more request values, including the address it reads, the AI connect sign-in return, and the lost password redirect.
* Fix: a long backup or restore puts PHP's time limit back when it finishes.

= 0.19.42-beta =
* Fix: you no longer see a "versions are out of step" notice you can't clear when your Perdita Pro license expired and Pro sits behind the theme and Core.

= 0.19.41-beta =
* Maintenance release, in lock step with the Perdita theme and Perdita Pro. We changed nothing in Core.

= 0.19.40-beta =
* Security: when an AI client sends a bad connect request, Perdita shows an error page on your site and never sends the visitor to the client's address before you click Allow or Deny.
* Security: Perdita refuses to deliver a product file from its backup, cache, and Switch backup folders, or a PHP, SQL, log, or server config file, and only an administrator can type a file path for a product.
* Security: Perdita passes every table name to the database as a placeholder and checks 9 more request values.
* New: Perdita warns you on the SEO Tools tab when a physical llms.txt in the site root shadows the file Perdita serves.
* Change: Analytics says what each consent setting does and asks you to check your own legal obligations.
* Change: Perdita's LiteSpeed self-test follows WordPress's https_local_ssl_verify filter.
* Change: the IndexNow Submit button and `wp perdita indexnow submit` send nothing while you discourage search engines, and tell you why.
* Change: Perdita Core's readme lists each outside service with its terms and privacy links.

= 0.19.39-beta =
* New: when Perdita sits behind Varnish, nginx, or a load balancer on your server, Perdita warns you on the Security screen if Perdita sees every visitor as one address. Turn on Trust my proxy and Perdita reads each visitor's own address from X-Forwarded-For.
* Fix: on multisite, Perdita builds the firewall from the main site's settings alone, so Perdita keeps the firewall and its loader on for every site when an owner saves, imports with Switch to Perdita, or deactivates on a sub-site.
* Fix: on a network deactivation, Perdita removes the uploads block and the core check event from every site, or from the current site alone on a large network.
* Fix: on multisite, Perdita lets a link to any site in the network through the firewall's remote file rule.
* Fix: on nginx, Perdita prints a rule on the Security screen to keep visitors out of the firewall folder.
* Fix: Perdita reads Cloudflare's CF-Connecting-IP header the same way in the early firewall and in WordPress.
* Fix: Perdita keeps the first page someone views after you switch themes in its page cache.
* Fix: with a light primary color, Perdita keeps 4.5:1 contrast on the related-post hover and the form's required-field marker.
* Change: Forms and Security ask visitors to resubmit the form after an anti-spam check.
* Change: Perdita Core's screens, emails, and notices use plainer words.
* Change: Perdita Core's readme lists both default outbound requests, Cloudflare Turnstile, and all 26 Switch sources.
* Tested up to WordPress 7.2.

= 0.19.38-beta =
* New: Perdita Core's forms, store, and banners follow Perdita's dark mode.
* Change: Perdita Core shows the Perdita P in its admin menu.
* Change: Perdita Core's admin screens use the brand red #a3361f for danger buttons.
* Fix: "Open Perdita settings" in the block editor's Describe a section panel opens Appearance, Perdita, where you connect an AI provider.
* Fix: the Backups and Forms screens say Perdita Pro ships S3 storage and reCAPTCHA, instead of calling them planned.
* Fix: Perdita Core's readme names Breadcrumbs, IndexNow, SEO, and Forms as the modules on by default.
* Fix: Perdita Core shows the one-item Breadcrumbs trail on page 1 of the front page when you tick "Show the trail on the front page too" on the Breadcrumbs screen.
* Fix: Perdita Core names the other SEO plugin it found on the SEO screens, SEOPress included.
* Fix: Perdita Core runs a PageSpeed test only when you click Run test now, never when you open the screen.
* Fix: Perdita Core adds a newly published post to older posts' related lists without an edit to each one.
* Fix: Perdita Core labels the Store menu's items Products and Settings instead of two items named Store.

= 0.19.37-beta =
* Fix: the cookie banner rings its buttons and link in #9fb5ae (7.95:1 on the dark bar), and its link turns #c2d0cb, so keyboard focus shows with any accent color.
* Fix: form and subscribe fields take your muted text color as their border. Success and error messages use Perdita's green #2f6a3a and red #a3361f.
* Fix: Perdita Core's admin screens and the store use Perdita's colors and 8px corners, and status text there passes 4.5:1.

= 0.19.36-beta =
* Fix: we now record the request URI when WordPress loads Perdita Core, before a documentation plugin rewrites a `.md` URL on init. The page cache now sends `/help/doc.md` requests to WordPress on every site, so you never get a doc's cached HTML in place of its Markdown.

= 0.19.35-beta =
* Fix: in the page cache, we send a `.md` URL (`/help/doc.md`) or `?format=md` request to WordPress, so a documentation plugin's Markdown answer never gets the doc's cached HTML in its place.

= 0.19.34-beta =
* Maintenance release, in lock step with the Perdita theme and Perdita Pro. We changed nothing in Core.

= 0.19.33-beta =
* New: in Caching, you can let a CDN keep your public pages for a time you choose (s-maxage). We always mark logged-in, cart, form, and excluded pages private.
* New: on LiteSpeed and OpenLiteSpeed servers, we write the server's cache rules for you and turn on LiteSpeed's headers only after a live check of your home page and a post.
* New: we detect WP Engine, Pressable, and WordPress.com and clear their caches with ours, and you can add your host with a filter.
* New: you can turn on WP_CACHE with one button, and we check whether visitors can open your cache folder.

= 0.19.32-beta =
* New: in Security, you can run a firewall in monitor or block mode, as a plugin, a must-use plugin, or before WordPress loads. You choose which attack types to block: SQL injection, cross-site scripting, path traversal, remote includes, PHP uploads, scanner bots, sensitive-file probes, and XML-RPC.
* New: login protection with IP allowlists, longer lockouts for repeat offenders, one generic login error, an emailed link to end your own lockout, and Cloudflare Turnstile on the login, registration, and lost password forms.
* New: hardening options to hide the WordPress version, block PHP in uploads, turn off application passwords, hide the REST users list, and stop author scans. We also added HSTS, a daily core file check, and a status panel.
* New: you can switch to Perdita from Wordfence, Sucuri, Solid Security, All In One WP Security, Shield, Defender, and Patchstack, with a preview and an undo.
* We ship every new protection turned off, and we change nothing on your site until you choose a protection.

= 0.19.31-beta =
* Fix: we mark every page the page cache skips (search, feeds, and URLs with an unknown query arg) private and no-store, so nobody gets another visitor's search results from a CDN's cache.

= 0.19.30-beta =
* Fix: in the page cache, we send any request that asks for Markdown (Accept: text/markdown) to WordPress, so a visitor or an AI agent never gets cached HTML in place of Markdown.

= 0.19.29-beta =
* Change: we moved Perdita Core updates to perdita.app. If you run an older version, you keep getting updates through the old address until you install this version.

= 0.19.28-beta =
* Fix: in Switch to Perdita, when you deactivate Contact Form 7, Yoast SEO, Rank Math, or SEOPress, you deactivate its add-ons too, such as Flamingo, and you get those add-ons back when you reactivate the plugin.
* Fix: you can put two forms on one page, or the same form twice, and screen reader users hear the right label for each field.
* Fix: in Switch to Perdita, when you undo a cache plugin's import, you get wp-config.php back without the WP_CACHE line Perdita added, unless you still use early serving.

= 0.19.27-beta =
* Fix: in Switch to Perdita, you get your FluentSMTP password when FluentSMTP stored the password encrypted.
* Fix: in Switch to Perdita, you keep Yoast's title variables, separators, and verification codes.
* Fix: in Switch to Perdita, you keep Rank Math's robots limits as you set them in Rank Math, so you never lose your search snippets to a limit you had switched off.
* Fix: in Switch to Perdita, you get the right cache exclusions, CDN exclusions, and phone copy from W3 Total Cache, WP Fastest Cache, and Cache Enabler.
* Fix: in Switch to Perdita, you get Contact Form 7 recipients and labels without a stray comma or "(required)".

= 0.19.26-beta =
* Fix: when WooCommerce changes a product's price or stock, visitors get the new price and stock right away instead of a cached page.
* Fix: on nginx, Perdita adds a rule to the Caching screen's server rules, so visitors can't open the page cache folder.
* Fix: when you network-deactivate Perdita Core, Perdita clears its scheduled tasks on every site of the network.

= 0.19.25-beta =
* Fix: in Sales, a buyer gets one receipt when Stripe delivers the same paid event twice at once.

= 0.19.24-beta =
* Maintenance release, in lock step with the Perdita theme and Perdita Pro. Nothing changes in Core.

= 0.19.23-beta =
* New: in Switch to Perdita, you can import your Contact Form 7 forms into Perdita Forms, with their fields, notification email, and messages. After you turn Contact Form 7 off, your visitors still see each form wherever you used its old shortcode or block, and you can undo the import.
* New: in Switch to Perdita, you can see every plugin you can switch from with Perdita Pro, and what you need to run each import.

= 0.19.22-beta =
* Fix: you get your page cache's daily cleanup on a site that updates itself, with no wp-admin visit needed.
* Fix: after an automatic update, you get the new release's early-serve file in `wp-content` without opening wp-admin.

= 0.19.21-beta =
* New: in Caching, you get preload, gzip copies, serve stale while rebuilding, a separate copy for phones, rejected user agents and cookies, scheduled cleanup with a size cap, a list of cached pages, CDN URL rewriting, feed caching, and `wp perdita cache`.
* New: Switch to Perdita, under Perdita in the admin menu. You can preview and import your settings from 23 caching, SEO, email, analytics, and login-security plugins, undo an import, and then deactivate the old plugin. You can do the same from the command line with `wp perdita switch`.
* New: you get Perdita's own colors on every Perdita admin screen.
* Fix: visitors never get a cached copy of a page that sets a cookie, defines `DONOTCACHEPAGE`, or changes mid-load.
* Fix: you get a fresh page cache after you change a plugin, widget, menu, category, tag, the site title, or permalinks.
* Fix: a CDN or proxy in front of your site can no longer share a page that Perdita chose not to cache.
* Fix: visitors on tablets and phones get the right cached copy, matched to WordPress's own mobile test.
* Fix: you keep a long-dash title separator when you import from Yoast.
* Fix: you get a label on every field of the form builder, form entries, and Image SEO screens, and you can use the form builder, sales orders, IndexNow, Email, and PageSpeed screens on a phone.
* New: when your Perdita versions are out of step, you get an update button for each older piece.
* Fix: you get a fresh Perdita Core offer when you click Check again on the Updates screen, not one up to 12 hours old.

= 0.19.20-beta =
* Fix: Sales rounds a product's price and shipping to the currency's own decimals. A fractional price in a whole-unit currency like JPY no longer makes the recorded order total differ from the Stripe charge.

= 0.19.19-beta =
* Maintenance release, in lock step with the Perdita theme and Perdita Pro. Nothing changes in the plugin.

= 0.19.18-beta =
* Maintenance release, in lock step with the Perdita theme and Perdita Pro. Nothing changes in the plugin.

= 0.19.17-beta =
* Released in step with Perdita 0.19.17-beta. The newest Core zip sits at one fixed address now, linked from the Perdita screen and the README.

= 0.19.16-beta =
* Maintenance release, in lock step with the Perdita theme and Perdita Pro. Nothing changes in the plugin.

= 0.19.15-beta =
* The footer credit shortcodes ([perdita_year], [perdita_credit] and friends) expand through the theme's perdita_footer_credit_text filter, since the theme no longer runs shortcodes itself.

= 0.19.14-beta =
* Forms, related posts, subscriptions and admin cards fall back to Perdita's default palette instead of blue.
* The cookie consent banner uses the theme's primary color when no accent is set, and Perdita's fonts and colors.

= 0.19.13-beta =
* Fix: restoring a backup brings back every % in the database. Backups made earlier held a placeholder code in place of each %, which broke permalinks and saved settings. Those older backups now restore correctly too.
* Fix: a restore clears the object cache, so a site with Redis or Memcached shows the restored content right away.

= 0.19.12-beta =
* Fix: a cached page keeps WordPress's block styles. The cached copy had lost the button, group and spacer styles the first visitor saw.

= 0.19.11-beta =
* Fix: three wordpress.org Plugin Check errors in the page cache and llms.txt code. Nothing changes on your site.

= 0.19.10-beta =
* Fix: when Cloudflare rejects your Turnstile secret key, your forms keep taking messages and you see an admin notice asking you to fix the key. Visitors were turned away with "did not pass" before.

= 0.19.9-beta =
* Moving off All in One SEO keeps your titles. The settings import now carries the home page, post type and taxonomy templates, noindex rules, logo, default share image, verification codes and RSS footers, and turns AIOSEO's tags into Perdita's.
* New: "Serve before WordPress loads" on the Caching screen answers cached pages from a drop-in, the way WP Super Cache does. Perdita's cache waits while another page cache plugin is active.
* Fix: titles print as written, so a "-" separator stays a hyphen.
* Fix: archive canonicals drop tracking and cache-buster query strings.
* Fix: a hand-written excerpt is no longer cut off at 155 characters in the meta description.
* Fix: login lockouts and form throttles use the visitor's own address behind Cloudflare.
* Fix: an llms.txt left behind by AIOSEO or Yoast no longer hides Perdita's.
* Fix: the cookie consent banner no longer covers half a phone screen.
* Fix: the page cache clears after a theme, plugin or WordPress update.
* Fix: PageSpeed Insights tests the right page when the home URL carries its own query string, such as a language plugin's ?lang=fr.

= 0.19.8-beta =
* Fix: Stripe charges in JPY, KRW and other zero-decimal currencies use whole units. They were 100 times the price.
* Fix: a Turnstile outage no longer turns every visitor away from a form.
* Fix: the section sidebar loads on the post editor only.

= 0.19.7-beta =
* Automatic updates are on by default. Turn them off on the Plugins screen and they stay off.
* The one-click connect section for claude.ai and ChatGPT drops its "Pro" label. It stays free.
* Fix: IndexNow submits the category and tag archives of posts published from the block editor or the REST API.
* Fix: IndexNow submits a trashed post's original URL instead of its `__trashed` slug.

= 0.19.6-beta =
* Fix: GA4 consent is set before the first page view.
* Fix: the Search Console settings screen no longer crashes.
* Fix: IndexNow submits posts saved with WP-CLI.
* Smaller consent script on every page.
* Now in beta.

= 0.19.5-alpha =
* Works with the Perdita theme's wordpress.org build.
* Fix: MCP rate limits count each IPv4 visitor separately on hosts that report IPv4-mapped addresses.
* Fix: the Image SEO variables help text translates cleanly.

= 0.19.4-alpha =
* Analytics replaces the Simple Consent Manager plugin. Visitors who already chose there keep their choice.
* Analytics offers opt-in or opt-out consent. Global Privacy Control turns measurement off in both.
* Analytics can manage consent for Google tags other plugins add, with no measurement ID of its own.
* Consent banner: Privacy Policy link, accent color, Escape to close, and a Cookie Preferences button, shortcode and menu link.
* Optional ad signals setting. Every consent update sets all four Consent Mode signals.
* Fix: the Perdita theme's button styles no longer repaint the consent banner buttons.

= 0.19.3-alpha =
* Fix: Analytics counts page views from visitors who accepted.
* Fix: Analytics never enables ad storage.
* Analytics honors Global Privacy Control.
* Simpler default consent banner text.

= 0.19.2-alpha =
* Security: admin notices show only messages Perdita itself sent, so a crafted link cannot put fake text on a Perdita screen.
* Security: switching the Security, Backups, MCP and SMTP modules needs an administrator.
* Security: MCP app registration is bounded, and a connecting app's state value is returned unchanged.
* Fix: signing in during an MCP connection works on sites installed in a subdirectory, and http://[::1] loopback apps can register.
* Removed: sitemap pings to Google and Bing. Both retired those endpoints. IndexNow and the Sitemap line in robots.txt cover it.

= 0.19.1-alpha =
* Security: self-hosted updates install only when signed with the Perdita release key and when the download matches its checksum.
* Security: password-protected posts stay out of the page cache, the meta description, social tags, structured data and the image sitemap.
* Security: the store's order confirmation page needs the buyer's own checkout session, so order numbers cannot be guessed for download links.
* Security: form and newsletter signup limits can no longer be switched off by a request header.
* Security: MCP connections cannot read password-protected posts, and a user who loses the right to connect loses access right away.
* Fix: store orders paid by bank debit wait for the money to arrive, and abandoned checkouts give their reserved stock back.
* Fix: a post with no author no longer prints article:author as a bare /author/ URL or an empty %%AUTHORLINK%% link in feed footers, and an author with a blank display name no longer gets a nameless Person in the schema.
* Fix: a robots.txt override no longer opens a site that is set to discourage search engines.
* Fix: IndexNow submissions no longer empty the page cache after every publish.
* Fix: MCP post writes keep backslashes, and the profile screen's Revoke button works.

= 0.19.0-alpha =
* SEO: title and description templates per post type and per taxonomy, with 18 variables (%title%, %sitename%, %sep%, %tagline%, %excerpt%, %category%, %tag%, %author%, %currentyear%, %currentmonth%, %currentdate%, %archive_title%, %term_title%, %term_description%, %post_type_singular%, %post_type_plural%, %page%, %search_term%) and a perdita_seo_variables filter. Category, tag, and custom taxonomy terms get their own SEO title and description fields.
* SEO: robots directives now go through WordPress core's wp_robots, with controls for paginated archives, attachment pages (noindex or redirect to the parent), per-post-type and per-taxonomy noindex defaults, and max-snippet, max-image-preview, and max-video-preview.
* SEO: the head output is filterable (perdita_seo_description, perdita_seo_canonical, perdita_seo_og_tags, perdita_seo_json_ld, perdita_seo_article_type). Perdita Pro uses these instead of rewriting the page buffer.
* SEO: structured data is one linked graph. Every page gets a WebPage node, every public post type gets an Article node, and the author is a full Person with job title, credentials, knows-about topics, and profile links from new fields on the user profile screen. Author archives are ProfilePage.
* SEO: article Open Graph tags (published and modified time, author, section, tags), og:locale, image dimensions and alt, Twitter title, description, image, and creator, plus a Facebook app id field.
* SEO: webmaster verification tags for Google, Bing, Pinterest, Yandex, and Baidu. A robots.txt editor that keeps every Sitemap line other features add. RSS feed prefix and suffix templates, and switches to disable the comments feed or all feeds.
* SEO: llms.txt is served at /llms.txt as an index of the site's content by post type, with an optional llms-full.txt.
* New IndexNow module (on by default): serves the key file, submits new and updated URLs to IndexNow shortly after publish, pings the sitemap to Google and Bing, keeps a log, and adds wp perdita indexnow commands.
* New Breadcrumbs module (on by default): perdita_breadcrumbs() template tag, [perdita_breadcrumbs] shortcode, a Breadcrumbs block, optional automatic placement above content, and a trail that Perdita Pro reuses for BreadcrumbList schema.
* New Image SEO module (off by default): fills missing alt text from the filename on upload, a bulk fill for the existing library, and an image sitemap at /image-sitemap.xml.
* MCP server: create_post, update_post, and get_post accept and return SEO title, description, focus keyphrase, canonical, noindex, Open Graph title and description, and schema type when Perdita Pro's SEO module is active.
* Fix: five translatable SEO strings carried template tokens that read as printf placeholders, and two robots settings were saved without unslashing.

= 0.18.2-alpha =
* MCP server: writes to the OAuth storage (registered clients, tokens, connected apps) now run under a short database lock and re-read the stored row inside it, so two requests landing at once can no longer overwrite each other's tokens. A write that cannot take the lock returns a retryable 503 instead of guessing.
* MCP server: get_post caps content_raw and content_rendered at 60,000 characters each, and says truncated: true with both full lengths when it cuts, so one huge post cannot swallow an AI client's context unannounced. Change the ceiling with the perdita_mcp_get_post_max_chars filter, or pass max_chars on a call to ask for less.
* Caching: the MCP server's OAuth records changing (every token issue and refresh) no longer purges the page cache. Nothing on a rendered page depends on them.

= 0.18.1-alpha =
* Fix: the page cache now purges when ANY module's settings change (Analytics, Search Console, security, PageSpeed, related posts, sales, SMTP, subscriptions, backups), when the SEO store changes or resets, and when a module is switched on or off. Previously only the design tokens and the caching module's own settings purged the cache, so saving another module's settings (for example turning on Analytics and setting a GA4 measurement ID) could leave the previous, stale page serving until the cache TTL expired.

= 0.18.0-alpha =
* Version numbers now match the Perdita theme and Perdita Pro release for release, so 1.0.1-alpha is followed by 0.18.0-alpha on purpose. Warns in wp-admin when the three installed pieces are not on the same version.

= 1.0.1-alpha =
* SEO: import site-wide Genesis Framework SEO settings (homepage title and description, separator, title shape, archive noindex rules) from Perdita SEO > Tools, next to the Yoast and All in One SEO importers.
* The Premium feature list no longer claims a Rank Math per-post importer that does not exist.

= 1.0.0-alpha =
* First release. Split out of the Perdita theme so the theme can go to the wordpress.org theme directory, which doesn't allow plugin features in a theme.
* Carries the module registry, SEO, Forms, the footer shortcodes, the AI section builder, and all eleven folder modules (analytics, backups, caching, MCP, PageSpeed, related posts, sales, Search Console, security, SMTP, subscriptions).
* Module enable state moves from the theme's `perdita_settings` option to this plugin's own `perdita_core` option. Existing choices are copied across on first load, including the older `features.seo` and `features.forms` flags.
* The top-level Perdita admin menu now belongs to this plugin.
