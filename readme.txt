=== LiteSpeed Cache ===
Contributors: LiteSpeedTech
Tags: caching, optimize, performance, pagespeed, seo, image optimize, object cache, redis, memcached, database cleaner
Requires at least: 6.0
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 7.9.6
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl.html

All-in-one unbeatable acceleration & PageSpeed improvement: caching, image/CSS/JS optimization...

== Description ==

LiteSpeed Cache for WordPress (LSCWP) is an all-in-one site acceleration plugin, featuring an exclusive server-level cache and a collection of optimization features.

LSCWP supports WordPress Multisite and is compatible with most popular plugins, including WooCommerce, bbPress, and Yoast SEO.

LiteSpeed Cache for WordPress is compatible with ClassicPress.

== Requirements ==
**General Features** may be used by anyone with any web server (LiteSpeed, Apache, NGINX, etc.).

**LiteSpeed Exclusive Features** require one of the following: OpenLiteSpeed, commercial LiteSpeed products, LiteSpeed-powered hosting, or QUIC.cloud CDN. [Why?](https://docs.litespeedtech.com/lscache/lscwp/faq/#why-do-the-cache-features-require-a-litespeed-server)

== Plugin Features ==

= General Features =

* Free QUIC.cloud CDN Cache
* Object Cache (Memcached/LSMCD/Redis) Support<sup>+</sup>
* Image Optimization (Lossless/Lossy)
* Minify CSS, JavaScript, and HTML
* Minify inline & external CSS/JS
* Combine CSS/JS
* Automatically generate Critical CSS
* Lazy-load images/iframes
* Responsive Image Placeholders
* Multiple CDN Support<sup>+</sup>
* Load CSS Asynchronously
* Defer/delay JS loading
* Browser Cache Support<sup>+</sup>
* Database Cleaner and Optimizer
* PageSpeed score (including Core Web Vitals) optimization
* OPcode Cache Support<sup>+</sup>
* HTTP/2 Push for CSS/JS (on web servers that support it)
* DNS Prefetch
* Cloudflare API
* Single Site and Multisite (Network) support
* Import/Export settings
* Attractive, easy-to-understand interface
* AVIF/WebP image format support
* Heartbeat control

<sup>+</sup> This service is not provided by the LSCache plugin, nor is it guaranteed to be installed by your service provider. However, the plugin is compatible with the service if it is in use on your site.

= LiteSpeed Exclusive Features =

* Automatic page caching to greatly improve site performance
* Automatic purge of related pages based on certain events
* Private cache for logged-in users
* Caching of WordPress REST API calls
* Separate caching of desktop and mobile views
* Ability to schedule purge for specified URLs
* WooCommerce and bbPress support
* [WordPress CLI](https://docs.litespeedtech.com/lscache/lscwp/cli/) commands
* API system for easy cache integration
* Exclude from cache by URI, Category, Tag, Cookie, User Agent
* Smart preload crawler with support for SEO-friendly sitemap
* Multiple crawlers for cache varies
* HTTP/2 support
* [HTTP/3 & QUIC](https://www.litespeedtech.com/http3-faq) support
* ESI (Edge Side Includes) support<sup>*</sup>
* Widgets and Shortcodes as ESI blocks<sup>*</sup> (requires Classic Widgets plugin for WP 5.8+)
* [Serve Stale](https://docs.litespeedtech.com/lscache/lscwp/cache/#serve-stale), similar to stale-while-revalidate

<sup>*</sup> Feature not available in OpenLiteSpeed

== Screenshots ==

1. Plugin Benchmarks
2. Admin - Dashboard
3. Admin - Image Optimization
4. Admin - Crawler
5. Admin Settings - Cache
6. Admin Settings - Page Optimization
7. Admin Settings - CDN
8. Admin Settings - DB Optimizer
9. Admin Settings - Toolbox
10. Cache Miss Example
11. Cache Hit Example

== LSCWP Resources ==
* [Join our Slack community](https://litespeedtech.com/slack) to connect with other LiteSpeed users.
* [Ask a question on our support forum](https://wordpress.org/support/plugin/litespeed-cache/).
* [View detailed documentation](https://docs.litespeedtech.com/lscache/lscwp/).
* [Read about LSCWP and WordPress on our blog](https://blog.litespeedtech.com/tag/wordpress/).
* [Help translate LSCWP](https://translate.wordpress.org/projects/wp-plugins/litespeed-cache/).
* [Contribute to the LSCWP GitHub repo](https://github.com/litespeedtech/lscache_wp).

== Installation ==

[View detailed documentation](https://docs.litespeedtech.com/lscache/lscwp/installation/).

= For Optimization Without a LiteSpeed Web Server =
1. Install the LiteSpeed Cache for WordPress plugin and activate it.
1. From the WordPress Dashboard, navigate to **LiteSpeed Cache > Page Optimization**. Enable the available optimization features in the various tabs.

= For Caching and Optimization With a LiteSpeed Web Server =
1. Install [LiteSpeed Web Server Enterprise](https://www.litespeedtech.com/products/litespeed-web-server) with LSCache Module, [LiteSpeed Web ADC](https://www.litespeedtech.com/products/litespeed-web-adc), or [OpenLiteSpeed](https://www.litespeedtech.com/open-source/openlitespeed) with cache module (Free). Or sign up for [QUIC.cloud CDN](https://quic.cloud).
1. Install the LiteSpeed Cache for WordPress plugin and activate it.
1. From the WordPress Dashboard, navigate to **LiteSpeed Cache > Cache**, make sure the option **Enable LiteSpeed Cache** is set to `ON`.
1. Enable any desired caching and optimization features in the various tabs.

= Notes for LiteSpeed Web Server Enterprise =

* Make sure that your license includes the LSCache module. A [2-CPU trial license with LSCache module](https://www.litespeedtech.com/products/litespeed-web-server/download/get-a-trial-license "trial license") is available for free for 15 days.
* The server must be configured to have caching enabled. If you are the server admin, [click here](https://docs.litespeedtech.com/lscache/start/#configure-cache-root-and-cache-policy) for instructions. Otherwise, please request that the server admin configure the cache root for the server.

= Notes for OpenLiteSpeed =

* This integration utilizes OpenLiteSpeed's cache module.
* If it is a fresh OLS installation, the easiest way to integrate is to use [ols1clk](https://openlitespeed.org/kb/1-click-install/). If using an existing WordPress installation, use the `--wordpresspath` parameter.
* If OLS and WordPress are both already installed, please follow the instructions in [How To Set Up LSCache For WordPress](https://openlitespeed.org/kb/how-to-setup-lscache-for-wordpress/).

== Third Party Compatibility ==

The vast majority of plugins and themes are compatible with LSCache. [Our API](https://docs.litespeedtech.com/lscache/lscwp/api/) is available for those that are not. Use the API to customize smart purging, customize cache rules, create cache varies, and make WP nonce cacheable, among other things.

== Privacy ==

This plugin includes some suggested text that you can add to your site's Privacy Policy via the Guide in the WordPress Privacy settings.

**For your own information:** LiteSpeed Cache for WordPress potentially stores a duplicate copy of every web page on display on your site. The pages are stored locally on the system where LiteSpeed server software is installed and are not transferred to or accessed by LiteSpeed employees in any way, except as necessary in providing routine technical support if you request it. All cache files are temporary, and may easily be purged before their natural expiration, if necessary, via a Purge All command. It is up to individual site administrators to come up with their own cache expiration rules.

In addition to caching, our WordPress plugin has online features provided by QUIC.cloud for Image Optimization and Page Optimization services. When one of these optimizations is requested, data is transmitted to a remote QUIC.cloud server, processed, and then transmitted back for use on your site. QUIC.cloud keeps copies of that data for up to 7 days and then permanently deletes it. Similarly, the WordPress plugin has a Reporting feature whereby a site owner can transmit an environment report to LiteSpeed so that we may better provide technical support. None of these features collects any visitor data. Only server and site data are involved.

QUIC.cloud CDN, if enabled, uses LSCache technology to access your site, and serve your content from remote global nodes. Your data is not accessed by QUIC.cloud employees in any way, except as necessary in providing maintenance or technical support.

Please see the [QUIC.cloud Privacy Policy](https://quic.cloud/privacy-policy/) for our complete Privacy/GDPR statement.

== Frequently Asked Questions ==

= Why do the cache features require LiteSpeed Server? =
This plugin communicates with your LiteSpeed Web Server and its built-in page cache (LSCache) to deliver superior performance to your WordPress site. The plugin’s cache features indicate to the server that a page is cacheable and for how long, or they invalidate particular cached pages using tags.

LSCache is a server-level cache, so it's faster than PHP-level caches. [Compare with other PHP-based caches](https://www.litespeedtech.com/benchmarks/wordpress).

A page cache allows the server to bypass PHP and database queries altogether. LSCache, in particular, because of its close relationship with the server, can remember things about the cache entries that other plugins cannot, and it can analyze dependencies. It can utilize tags to manage the smart purging of the cache, and it can use vary cookies to serve multiple versions of cached content based on things like mobile vs. desktop, geographic location, and currencies. [See our Caching 101 blog series](https://blog.litespeedtech.com/tag/caching-101/).

If all of that sounds complicated, no need to worry. LSCWP works right out of the box with default settings that are appropriate for most sites. [See the Beginner's Guide](https://docs.litespeedtech.com/lscache/lscwp/beginner/).

**Don't have a LiteSpeed server?** Try our QUIC.cloud CDN service. It allows sites on *any server* (NGINX and Apache included) to experience the power of LiteSpeed caching! [Click here](https://quic.cloud) to learn more or to give QUIC.cloud a try.

= What about the optimization features of LSCache? =

LSCWP includes additional optimization features, such as Database Optimization, Minification and Combination of CSS and JS files, HTTP/2 Push, CDN Support, Browser Cache, Object Cache, Lazy Load for Images, and Image Optimization! These features do not require the use of a LiteSpeed web server.

= Is the LiteSpeed Cache Plugin for WordPress free? =

Yes, LSCWP will always be free and open source. That said, a LiteSpeed server is required for the cache features, and there are fees associated with some LiteSpeed server editions. Some of the premium online services provided through QUIC.cloud (CDN Service, Image Optimization, Critical CSS, Low-Quality Image Placeholder, etc.) require payment at certain usage levels. You can learn more about what these services cost, and what levels of service are free, on [your QUIC.cloud dashboard](https://my.quic.cloud).

= What server software is required for this plugin? =

A LiteSpeed solution is required in order to use the **LiteSpeed Exclusive** features of this plugin. Any one of the following will work:

1. LiteSpeed Web Server Enterprise with LSCache Module (v5.0.10+)
2. OpenLiteSpeed (v1.4.17+)
3. LiteSpeed WebADC (v2.0+)
4. QUIC.cloud CDN

The **General Features** may be used with *any* web server. LiteSpeed is not required.

= Does this plugin work in a clustered environment? =

The cache entries are stored at the LiteSpeed server level. The simplest solution is to use LiteSpeed WebADC, as the cache entries will be stored at that level.

If using another load balancer, the cache entries will only be stored at the backend nodes, not at the load balancer.

The purges will also not be synchronized across the nodes, so this is not recommended.

If a customized solution is required, please contact LiteSpeed Technologies at `info@litespeedtech.com`

NOTICE: The rewrite rules created by this plugin must be copied to the Load Balancer.

= Where are the cached files stored? =

The actual cached pages are stored and managed by LiteSpeed Servers.

Nothing is stored within the WordPress file structure.

= Does LiteSpeed Cache for WordPress work with OpenLiteSpeed? =

Yes it can work well with OpenLiteSpeed, although some features may not be supported. See **Plugin Features** above for details. Any setting changes that require modifying the `.htaccess` file will require a server restart.

= Is WooCommerce supported? =

In short, yes. However, for some WooCommerce themes, the cart may not be updated correctly. Please [visit our blog](https://blog.litespeedtech.com/2017/05/31/wpw-fixing-lscachewoocommerce-conflicts/) for a quick tutorial on how to detect this problem and fix it if necessary.

= Are my images optimized? =

Images are not optimized automatically unless you set **LiteSpeed Cache > Image Optimization > Image Optimization Settings > Auto Request Cron** to `ON`. You may also optimize your images manually. [Learn more](https://docs.litespeedtech.com/lscache/lscwp/imageopt/).

= How do I make a WP nonce cacheable in my third-party plugin? =

Our API includes a function that uses ESI to "punch a hole" in a cached page for a nonce. This allows the nonce to be cached separately, regardless of the TTL of the page it is on. Learn more in [the API documentation](https://docs.litespeedtech.com/lscache/lscwp/api/#esi). We also welcome contributions to our predefined list of known third party plugin nonces that users can optionally include via [the plugin's ESI settings](https://docs.litespeedtech.com/lscache/lscwp/cache/#esi-nonce).

= How do I enable the crawler? =

The crawler is disabled by default, and must be enabled by the server admin first.

Once the crawler is enabled on the server side, navigate to **LiteSpeed Cache > Crawler > General Settings** and set **Crawler** to `ON`.

For more detailed information about crawler setup, please see [the Crawler documentation](https://docs.litespeedtech.com/lscache/lscwp/crawler/).

= What are the known compatible plugins and themes? =

* [WPML](https://wpml.org/)
* [DoLogin Security](https://wordpress.org/plugins/dologin/)
* [bbPress](https://wordpress.org/plugins/bbpress/)
* [WooCommerce](https://wordpress.org/plugins/woocommerce/)
* [Contact Form 7](https://wordpress.org/plugins/contact-form-7/)
* [All in One SEO](https://wordpress.org/plugins/all-in-one-seo-pack/)
* [Google XML Sitemaps](https://wordpress.org/plugins/google-sitemap-generator/)
* [Yoast SEO](https://wordpress.org/plugins/wordpress-seo/)
* [Wordfence Security](https://wordpress.org/plugins/wordfence/)
* [NextGen Gallery](https://wordpress.org/plugins/nextgen-gallery/)
* [ShortPixel](https://shortpixel.com/h/af/CXNO4OI28044/)
* Aelia CurrencySwitcher
* [Fast Velocity Minify](https://wordpress.org/plugins/fast-velocity-minify/) - Thanks Raul Peixoto!
* Autoptimize
* [Better WP Minify](https://wordpress.org/plugins/bwp-minify/)
* [WP Touch](https://wordpress.org/plugins/wptouch/)
* [Theme My Login](https://wordpress.org/plugins/theme-my-login/)
* [WPLister](https://www.wplab.com/plugins/wp-lister/)
* [WP-PostRatings](https://wordpress.org/plugins/wp-postratings/)
* [Avada 5.1 RC1+](https://avada.theme-fusion.com/)
* [Elegant Themes Divi 3.0.67+](https://www.elegantthemes.com/gallery/divi/)
* [Elegant Divi Builder](https://www.elegantthemes.com/plugins/divi-builder/)
* [Caldera Forms](https://wordpress.org/plugins/caldera-forms/) 1.5.6.2+
* Login With Ajax
* [Ninja Forms](https://wordpress.org/plugins/ninja-forms/)
* [Post Types Order 1.9.3.6+](https://wordpress.org/plugins/post-types-order/)
* [BoomBox — Viral Magazine WordPress Theme](https://themeforest.net/item/boombox-viral-buzz-wordpress-theme/16596434?ref=PX-lab)
* FacetWP (LSWS 5.3.6+)
* Beaver Builder
* WpDiscuz
* WP-Stateless
* Elementor
* WS Form
* WP Statistics
* [CookieYes](https://wordpress.org/plugins/cookie-law-info/)

The vast majority of plugins and themes are compatible with LiteSpeed Cache. The most up-to-date compatibility information can be found [in our documentation](https://docs.litespeedtech.com/lscache/lscwp/thirdparty/)

= How can I report security bugs? =

Report a suspected vulnerability through either channel:

* The [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/litespeed-cache), where the Patchstack team help validate and triage the report.
* Email `support@litespeedtech.com`, or open a private ticket from the LiteSpeed Client Area.

Please don't report a suspected vulnerability in this support forum. Reporting details are in `security.md` in the plugin folder.

== Changelog ==

= 7.9.6 - Dec 28 2026 =
* **Media** Lazy Load now uses native browser lazy loading instead of a JS library.
* **Cache** Temporary redirects (302, 303, 307) are no longer cached unless a TTL is set for that status code. (PR#1129)
* **Cache** Mobile pages are now cached only when `wp_is_mobile()` agrees with the mobile vary. (PR#1110)
* **Cache** The multisite activation page and requests carrying a password reset cookie are no longer cached. (xpnt)
* **Cache** Drop Query String: a request with more than 100 `&` separators in its query string is no longer cached. (xpnt)
* **Cache** Block themes: a returning commenter's details and pending comment are no longer stored in the public cache. (GoldenSW #1085)
* **ESI** Fixed ESI blocks not loading on block themes that escape `&` in the include URL. (PR#1132)
* **ESI** Fixed the admin bar Edit link pointing to the front page on URLs with a query string. (PR#1113)
* **ESI** The `[esi]` shortcode no longer passes an `is_json` attribute to the ESI block. (AndrewN)
* **Object Cache** New opt-in igbinary serialization with the `LSOC_IGBINARY` constant. (GoldenSW PR#1136)
* **Object Cache** Cache keys are now shorter; Redis ACL rules written for the old key prefix need updating. (GoldenSW PR#1137)
* **Object Cache** Fixed repeated database queries when a cached entry cannot be read. (GoldenSW PR#1135)
* **Object Cache** `wp_cache_get_multiple()` now batches its Redis and Memcached reads. (GoldenSW PR#1138, amwhite1)
* **CLI** New `wp litespeed-purge opcache` resets OPcache in web PHP; `wp litespeed-purge all` no longer tries it from CLI. (ignacyhologa #1116)
* **Cloud** Old domain errors no longer block QUIC.cloud activation. (Faisal Ahammad PR#1139)
* **Conf** Fixed "Could not save the setting" when turning off a setting that has no database row. (Faisal Ahammad PR#1141)
* **Crawler** Multisite: Cookie Simulation is now a per-site setting and is no longer taken from the primary site.
* **Core** A database upgrade now waits when an upgrade function is missing during a plugin update, instead of crashing or staying locked. (PR#1119)
* **3rd** WooCommerce: a guest's saved checkout details are no longer stored in the public cache.
* **3rd** WooCommerce: the Product Reviews blocks no longer store a returning reviewer's details and pending review in the public cache. (GoldenSW)
* **3rd** WoodMart: the ESI step now runs before the layout builder. (PR#1126)
* **FPO** QUIC.cloud can build a page from one fetch: its signed `before_optm` fetch now gets next-gen image URLs.
* **FPO** QUIC.cloud now learns about existing next-gen copies of image sizes that the page does not link. (PR#1133)
* **FPO** A page's builds now expire when its URL or the permalink structure changes.
* **FPO** Purge All - FPO now removes the whole FPO folder, and a Clear button shows while FPO is off. (PR#1130)
* **FPO** Requests to QUIC.cloud now carry the reason for the change. (PR#1117)
* **FPO** The WP Cron warning now shows only when WP Cron is not running. (PR#1118)
* **FPO** Queue rows already sent to QUIC.cloud now show in green. (PR#1134)
* **FPO** The debug log now shows whether a QUIC.cloud page fetch was signed.

= 7.9.5 - Dec 10 2026 =
* 🌱**FPO** (Beta) Full Page Optimization to maximize the page score.
* **Cloud** Queue services now pause instead of dropping unsent items while an earlier request is unfinished.
* **Cloud** Queue services send all due pages per cron run, and keep a page QUIC.cloud refused for rate limiting.
* **Page Optimize** Fixed a duplicate key database error on long URLs. (oblivyoung)
* **Page Optimize** Fixed images not loading on pages with a self-closing style tag in an inline SVG. (ww1way)
* **Page Optimize** Fixed UCSS being skipped and CCSS marked as failed when a valid stylesheet starts and ends with a comment.
* **Purge** Fixed purges made during WP-Cron not reaching the server. (PR#1109)
* **Cloud** Fixed an empty usage response not clearing the earlier balance.
* **Media** Fixed WebP/AVIF replacement in nested WooCommerce gallery slides.
* **3rd** WCML: fixed guests getting the shop currency on pages first cached in that currency.
* **CLI** Fixed multisite purges mixing tags from different blogs.
* **Purge** Multisite: purging every site by query string now needs a nonce and network permission.
* **Object Cache** Fixed the pending flush being missed when the data folder was created later.
* **GUI** The overwritten-setting notice no longer shows credential values.
* **Page Optimize** HTML Minify no longer slows down on long whitespace runs.
* **Purge** Trashing or deleting an unpublished post now only purges that post.
* **3rd** WooCommerce: cancelling an order no longer purges unless stock is restored.
* **Multisite** Only a network admin can purge the generated files of all sites.
* **Multisite** Only super admins can change Object Cache and Guest Mode settings. (Jim Biniyaz, Arturs Parker@ResilientX Security)
* **Purge** Purge All Hooks fired by non-admin users now purge the page cache only.
* **Image Optimize** Uploads can no longer take the name of an image's WebP/AVIF copy.
* **3rd** WooCommerce: stock quantity changes now follow the Product Update Interval setting.
* **Crawler** Hardened role simulation; on multisite its Server IP and users need a network admin.
* **Image Optimize** Fixed Send Optimization Request doing nothing when the next images were already optimized.
* **Cache** Drop Query String arguments are kept on same-site redirects, which are no longer cached. (tomwattsca #960 PR#1111)
* **Object Cache** Incrementing or decrementing a counter no longer removes its expiration. (brad100)
* **Toolbox** Added the `LITESPEED_DISABLE_HTACCESS_VIEWER` constant to hide .htaccess contents. (pineapplepalm)

= 7.9.4 - Nov 24 2026 =
* **Object Cache** Flush once after the backend was unreachable. (PR#1069)
* **GUI** Fixed a dark mode flash on load. (RyansGit PR#983)
* **Optimize** `litespeed_comment` now also hides the HTML Minify comment. (Tobolo #1093 PR#1094)
* **3rd** Kadence Blocks: saving a part purges related pages again. (Tobolo #1090 PR#1091)
* **Htaccess** Deactivation now removes the LiteSpeed blocks with their markers. (PR#1068)
* **Cache** Drop Query String now strips its arguments from the request too.
* **Core** Saved three option queries per request. (Tobolo PR#1095 PR#1096)
* **Htaccess** Deactivation keeps user rules after an unclosed LiteSpeed block.
* **Object Cache** A failed Memcached flush now retries on the next request.
* **3rd** Elementor: saving a Theme Builder template purges all again. (PR#1016)
* **Object Cache** A Redis connect error no longer leaves the error handler installed. (vbakkenes #1013 PR#1014)
* **Page Optimize** Fixed slow page generation with multiline SVG/MathML attributes. (#1098)
* **Core** Prevented cloud request files from remaining after uninstall.
* **Htaccess** Stopped orphan-rule notices for a parent WordPress installation.
* **LQIP** Fixed request-time warnings when generating local placeholders.
* **Cloud** Legacy Domain Key sites now require manual QUIC.cloud activation.
* **Page Optimize** Preserved JS regexes inside arrays and skipped re-minifying versioned minified assets. (#908)
* **Page Optimize** JS Delay now runs late window load listeners after delayed scripts. (MahdiAkrami01 #629)
* **Page Optimize** The empty placeholder stylesheet is no longer left in pages. (#1071)
* **Crawler** The Server IP port test now falls back to port 80 when port 443 does not serve the site.
* **Image Optimize** Media Library can now optimize a single image.
* **Page Optimize** CSS Async no longer loads the legacy preload polyfill; the Inline CSS Async Lib setting is removed. (PR#729)
* **Misc** CI now also lints PHP syntax under PHP 7.4. (Viktor Szépe PR#873)
* **ESI** Fixed widget ESI settings not showing or saving in classic widgets. (PR#775)
* **Media** Fixed Auto Rescale Original Images breaking metadata of images in older folders. (giangel84 PR#1101)
* **Media** Batch rescale no longer saves a `./` path prefix for images in the uploads root.
* **Purge** Fixed the OPcache `restrict_api` check always blocking the reset.
* **Debug** Forced and constant option values are no longer written to the debug log.
* **Core** Fixed a fatal error when a folder becomes unreadable during cleanup.
* **Cloud** Avoided a PHP 8.6 deprecation notice in signed callback validation. (dhrupo PR#1097)
* **3rd** WooCommerce: ESI nonces now work on the order review page. (PR#1102)
* **CDN** Fixed file type rewriting altering page markup when an Original URL has a wildcard.
* **Media** WebP/AVIF replacement in `data-settings` now only touches real attributes.
* **ESI** Nonce placeholders are now bound to the visitor session.
* **Page Optimize** HTML and inline JS minify can no longer turn page text into tags.
* **Media** VPI preload and iframe lazy load now only rewrite real elements.
* **Cloud** Supported the new QUIC.cloud usage format with unified optimization units.
* **Cloud** Exhausted credit is no longer rechecked every hour.
* **CLI** Multisite purges now reach every touched blog. (PR#1103)
* **3rd** WCML: guests now get the right currency cache from the first page view. (PR#1107)
* **Vary** Sub-resource requests no longer change the vary cookie.
* **Media** WebP/AVIF replacement now covers WooCommerce product gallery zoom and lightbox images. (PR#1105)

= 7.9.3 - Nov 3 2026 =
* **Object Cache** Fixed repeated database queries when Memcached rejects oversized alloptions values. (Peter Wells #1076)
* **Core** Moved uninstall handling to uninstall.php to avoid unnecessary option reads on normal requests. (Contributolo PR#1078)
* **Purge** Added the litespeed_purged action for public purge tag additions. (Contributolo PR#1072)
* **Page Optimize** Prioritized the front page in CCSS, UCSS, VPI and OptimaX queues and corrected queue capacity handling. (Faisal Ahammad PR#1064)
* **Guest Mode** Fixed PHP 8.5 deprecation warnings in CIDR checks. (deltafactory PR#1080)
* **Conf** Fixed WooCommerce option warnings with shared multisite settings. (lhero-org #1077, dassels43)
* **Page Optimize** Kept CSS/JS optimization on pages with a very large inline style or script block that previously exceeded the PCRE limit and skipped optimization. (ventio, PR#1081)
* **Crawler** Limited automatic HTTP fallback to connection failures during the Server IP HTTPS test. (unsetfocus #1074)
* **Core** Fixed constant rewrites of the shared static folder .htaccess on subdirectory multisite. (#869638)
* **Purge** Fixed excessive cache purges from non-public custom post types. (markhysted #1044, models118)
* **Purge** Purge Post Type Archive now purges only the post type archive page (e.g. the Shop page), instead of also purging every post of that type. (John-belt #310, models118)
* **Cloud** Signed the QUIC.cloud link request.
* **Cloud** Cleared the stored main domain when the QUIC.cloud registration is reset, so a deactivated site no longer reports itself as an alias of an old domain.
* **Heartbeat** Kept the configured interval on post lists and editors. (#1082)
* **3rd** Perfmatters script manager no longer disables ESI site-wide; it is now skipped only on ESI requests. (VIP PR#1055)
* **Cache** Fixed mobile cache vary detection behind LiteSpeed ADC on Apache origins. (PR#1088)
* **VPI** Preloaded responsive VPI images with their srcset and sizes, so the browser fetches the same candidate the page renders. (PR#1089)

= 7.9.2 - Oct 20 2026 =
* **Image Optimize** Fixed thumbnails skipped for images in the uploads root. (AsFLY-902 PR#1059)
* **Cloud** Retry credit sync after one hour when credit is exhausted.
* **Cache** URI rules like `Do Not Cache URIs` now ignore a leading or trailing `*`, so `/wp-json/mcp/*` matches the same as `/wp-json/mcp/`. (#1040)
* **Page Optimize** Protected HTML boundaries during resource rewriting, insertion and minification. Hardened delayed-script globals, preserved pages on parsing errors, and corrected Deferred ordering. Removed JS Delayed Includes and its public filter; global Delayed mode remains available. Improved Instant Click CDN compatibility.
* **Media** Corrected next-gen image variants, lazy-load priorities and VPI markup, and protected quoted content, raw text and noscript fallbacks. Validated LQIP and avatar paths, and made remote dimension checks opt-in.
* **Cache** Hardened visitor isolation, vary cookies, Guest Mode and cache-control permissions, including Force Public safeguards for private and authenticated responses. Corrected ignored query strings, exclusions and purge scheduling, and restricted shared-cache management to network administrators. (Ionut Platon #419630)
* **Image Optimize** Corrected callback accounting, duplicate detection, scan cursors and metadata handling. Preserved offload hooks and reported failed clean/reset writes.
* **Conf** Protected site identity and shared multisite settings, moved runtime configuration to a PHP-protected file, and improved import validation and .htaccess updates. Synchronized shared Guest settings and preserved runtime overrides during upgrades. Shared multisite settings now require network activation.
* **Presets** Prevented path traversal, isolated backups by site in protected PHP files, excluded secrets from new backups, and added a legacy-backup cleanup reminder.
* **Object Cache** Corrected Add/Replace conditions, forced reads, Redis/Memcached connections, timeouts, TTLs and flush results. Improved drop-in cleanup and disabled status, preserved runtime fallback, and removed the unused lifetime field. Isolated cache keys per installation.
* **ESI** Hardened request signatures and cleanup markers, made WooCommerce nonce fragments private by default, and preserved shortcode attributes. Clarified private-content requirements.
* **Cloud** Restricted service nodes to trusted QUIC.cloud origins and preserved replay protection. Corrected nonce parsing, site throttling and dashboard data, escaped free-text notices, and restricted news/dashboard markup.
* **CDN** Prevented HTML injection during inline CSS URL rewriting, validated mapping URLs, and preserved Cloudflare zones after failed lookups. (nathaningram)
* **Crawler** Restricted sitemap origins and role simulation, hardened hash checks, and corrected mobile/Guest variants and request isolation. Preserved successful child sitemaps and the previous map on total failure. (#866256)
* **CLI** Corrected local and multisite URL purges, required HTTPS imports, validated blog IDs, preserved nested option values, and limited sync output to usage data.
* **Database Optimize** Scoped table operations to the site's table prefix and safely quoted identifiers. Preserved recent auto drafts, bounded cleanup, invalidated caches, added confirmations, and reported cleanup and conversion failures. Restricted multisite management to network administrators.
* **Debug** Restricted beta packages to trusted sources, protected logs, and redacted credentials from logs, reports and page comments while preserving useful diagnostics. Removed the default trusted loopback IP.
* **Task** Isolated asynchronous tokens by job type, used constant-time validation, and excluded tokens from logs.
* **Purge** Corrected unpublished-post and empty-archive purges, preserved encoded paths, and prevented site cron from flushing shared backends.
* **3rd** Corrected WooCommerce and NextGEN purges, protected unvaried cart responses, and validated bulk-edit and WCML settings permissions.
* **3rd** WCML: guests in the shop currency now use the default cache, and the crawler warms it. (#1057)
* **Core** Hardened file writes, admin output and static asset headers, replaced React and Babel with plain jQuery/JavaScript forms, and improved installation, upgrade and uninstall handling.
* **Localization** Validated resource patterns while preserving comments, limited remote JavaScript downloads to 10 seconds, cleaned failed downloads, and restored HTTPS fallback redirects.

= 7.9.1 - Sep 1 2026 =
* **Core** Aligned the runtime PHP and WordPress guards with the published minimum requirements.
* **ESI** Prevented Guest Mode pages from creating ESI subrequests when an integration registered its ESI hooks before Guest Mode detection.
* **ESI** Bound ESI execution to the signed query payload so POST parameters cannot replace validated block data.
* **Image Optimize** Fixed a fatal error when the WordPress HTTP fallback could not download an image.
* **Image Optimize** The image optimization callback is now verified by a QUIC.cloud signature instead of the source IP address, and every notified download location is validated before use.
* **Image Optimize** Successful callback retries now ignore rows already returned to the raw queue without blocking other live rows in the same batch.
* **Image Optimize** An image whose queued file can no longer be verified against its attachment is now dropped instead of being sent back for optimization, so it can no longer request optimization again on every cron run.
* **Image Optimize** Bounded and expired pending image-completion notifications without keeping the image pull cron running indefinitely.
* **Image Optimize** Optimized image downloads now use the WordPress safe HTTP API, refuse redirects, and validate each response before publication.
* **Image Optimize** Image pull notices now distinguish download, remote-service, and local-save failures.
* **Cache** Do Not Cache, Private Cached, Force Cache, Optimization and Lazy Load URI rules now compare the same query string against both spellings of a REST route, so a rule naming a query argument, or anchored to an exact address, applies to plain-permalink sites the same way it does elsewhere.
* **Optimization** Remote images, avatars, localized JavaScript, CSS/JS cache files, and Guest Mode lists now share bounded streamed downloads and atomic file publication.
* **VPI** Fixed queue-key collisions on plain-permalink sites and enforced the configured queue limit.
* **Cloud** Every QUIC.cloud callback — CDN status, error domains, IP validation and ping — is now verified by a QUIC.cloud signature rather than by the source IP address, and the source IP allow list has been removed. Activation, echo, account-link and CDN-enable signatures are now bound to their purpose and site.
* **Cloud** Added stable callback error codes so QUIC.cloud can distinguish retryable timestamp, storage and replay-cache-capacity failures from terminal authorization failures.
* **REST** Removed the legacy `check_img` diagnostic endpoint.
* **API** Removed the `litespeed_is_from_cloud` filter. Each callback is now authorized by its own signature instead of by a request-wide flag.
* **API** Added the `litespeed_static_dir_htaccess` filter so hosts can remove unsupported directives from the generated static-directory protection file. (vvvllll #1043)
* **Avatar** Prevented failed on-demand avatar downloads from redirecting visitors to the WordPress admin area.

= 7.9 - Aug 5 2026 =
* **Cloud** Changed Health service to run asynchronously, resuming through WP cron when the cloud defers the request.
* **Cache** Respected the existing cache control header when sending the default WP header. (dieter93)
* **Conf** Updated default cache login value to false.
* **Core** Minimum required PHP version escalated to PHP v7.4.0.
* **Core** Minimum required WP version escalated to WP v6.0.
* **Media** Improved WebP/AVIF data handling and inline script output.
* **CDN** Stripped file types from settings when the matching Include Images/CSS/JS toggle is on.
* **CDN** Added Cloudflare purge only when Cloudflare is active. (PR#996)
* **CDN** Bypassed CDN replacement for REST JSON. (#216585)
* **Object Cache** Bypassed object cache operations after a failed connection.
* **Object Cache** Enabled Redis zstd compression via phpredis. (Octavian)
* **Object Cache** Validated the Host setting on save. (PR#889)
* **UCSS** Dropped notification step.
* **CCSS** Dropped notification step. Added try_later handling and sync mode support.
* **Page Optimize** Fixed race condition when concurrent requests come to same CSS file. (unsetfocus)
* **Page Optimize** Fixed blob execution in JS Delay. (PR#956, Zsombor Franczia, Marks Dev)
* **Page Optimize** Fixed JS Combine corrupting URLs inside template literals. (mschroettle #981)
* **Page Optimize** Fixed CSS Combine serving unstyled pages when the placeholder link tag uses default WordPress whitespace. (Faisal Ahammad #999 PR#1002)
* **Page Optimize** Resolved WP 7.0 HTML attribute parse compatibility for Font Display setting. (PR#1017)
* **Image Optimize** Skipped sending queued images from the queue when their optimized files already exist. (terratag)
* **Image Optimize** Dropped legacy image_optm table.
* **Crawler** Blacklisted a URL after 3 consecutive failures instead of the first one. (Ryan D)
* **ESI** Fixed ESI nonce generation for actions with custom nonce lifetimes. (Robert Staddon PR#1006)
* **ESI** Fixed duplicate comment form appearing alongside its ESI block on non-optimized pages.
* **ESI** Bypassed comment for silent blocks that fail `_hash` validation. (Robert Staddon PR#1008)
* **VPI** Added `fetchpriority=high` to VPI preload links. (Maciej Mroziński PR#993)
* **LQIP** Fixed LQIP generation failing for native WebP/AVIF images. (Ashok PR#976)
* **Toolbox** Delayed report submission to finish 3rd party conf injection.
* **GUI** Dropped redundant menu from WP admin Settings page.
* **GUI** Fixed styles lost on WP 7.0 when heartbeat is disabled.
* **GUI** Settings tabs no longer flash on page load, are remembered per page, and support browser Back/Forward navigation. (Ryan D PR#984)
* **3rd** Crawler can now support WCML currencies.
* **3rd** Cache purge compatibility w/ RankMath SEO. (Ryan D, PR#977)
* **3rd** DIVI 5 - Disable Rest API cache to fix the invalid_nonce issue. (PR#1004)
* **3rd** Added Gravity Forms ESI nonce detection. (pascalminator PR#1011)
* **Misc** Blocked public access to data files in the static cache folder. (Alexander #335626)
* **Misc** Deactivation survey modal now shows only until the first real deactivation, then stays suppressed. (narratorben)
* **Avatar** Disabling Avatar Cache now stops the queue counter, gravatar generation, and on-demand static avatar generation.
* **Purge** Deferred the purge-all success notice to fix the upgrade warning.

= 7.8.1 - Apr 1 2026 =
* **CDN** Fixed Cloudflare API key type detection for the compatibility w/ the new key format.

= 7.8.0.1 - Mar 17 2026 =
* **Object Cache** Improved Object Cache resilience: auto disable when connection fails, network subsites fallback to database, and dropped TTL setting to respect never-expired transients.

= 7.8 - Mar 3 2026 =
* **Cloud** Changed Health service to run asynchronously.
* **Object Cache** Dropped `Store Transients` option. Transients now always use Object Cache when available, preventing potential database bloat from expired transients not being cleared. (ravanh)
* **Media** Added extension check for WebP/AVIF replacement efficiency - only processes jpg/jpeg/png/gif, skips svg/ico/bmp etc.
* **Media** Added WebP/AVIF support for macOS Safari >= 16.4. (PR#948)
* **Media** Fixed pie chart not displaying in media library.
* **Image Optimize** Fixed infinite redirect loop issue for image optimization actions. (giangel84 PR#959)
* **Image Optimize** Fixed image optimization data not being cleared when images are replaced using third-party plugins.
* **Image Optimize** Fixed reset single image not deleting records from img_optm and img_optming database tables.
* **Page Optimize** Fixed font optimization in certain themes. (rbabt PR#955)
* **Page Optimize** Filtered HTML tags when saving CSS content.
* **Object Cache** Fixed methods returning `null` instead of `false` on failure, matching WordPress Object Cache API convention.(jkolodziej)
* **Conf** Improved network subsites config loading efficiency. (dassels43)
* **Toolbox** Added download button for log files to download complete logs.
* **3rd** Purge product cache when orders are cancelled in WooCommerce. (haralampiev12 PR#954)
* **Misc** Added Apache rewrite rule support for security check. (PR#948)
* **Misc** Split Cloud and Image Optimization classes into traits for better maintainability.
