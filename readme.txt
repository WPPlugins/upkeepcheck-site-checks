=== UpkeepCheck Site Checks ===
Contributors: upkeepcheck
Tags: seo, canonical, h1, ads.txt, broken links
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reads your own pages the way a search engine does and lists what is wrong: noindex, H1, canonical, title length, old years and broken links.

== Description ==

UpkeepCheck Site Checks reads your home page and your newest pages and posts from the server and tells you what a search engine would trip over. Nothing on your site is changed unless you switch on a cleanup.

* Pages telling search engines to stay away (noindex tag or header)
* Missing or double H1
* Canonical missing or pointing somewhere else
* Title and meta description too long or too short
* Old years in titles and headings
* Broken buy links (a missing product page or an address that does not answer)
* AdSense code and ads.txt agree
* A launch checklist: search engines allowed, https, permalinks, sitemap, robots.txt, tagline, site icon, privacy policy, sample content, analytics

= Clean these up automatically (opt in) =

Each kind is off until you switch it on. When on, it fixes the finished page on its way to the visitor; your saved pages are never changed, and switching it off shows them exactly as stored again. It keeps a log of what it changed on the last 20 pages.

* The same picture twice in the main content
* Doubled lowercase words ("the the")
* Buy link addresses escaped twice ("&&tag=", "&amp;#038;tag=")
* CDATA wrappers and apostrophes escaped twice showing as text
* "n/a" filler
* A Sitemap line in robots.txt when it has none

It runs when you press the button, and once a day if you leave that on. It reads five pages every ten seconds, so it will not slow your site.

Checks that need a server outside your site (down alerts, domain and certificate expiry, ranking drops, title results, form monitor) are done by Upkeep Check, a separate free account. Nothing is sent there unless you connect.

== External services ==

Site Checks reads pages of your own site from the server. The broken buy links check also asks each outside address that your pages link to whether it still answers (one request for each link, with a user agent that names this plugin). Only the link address is requested; nothing about your site or your visitors is sent. The buy link check and the daily check are both off until you switch them on under Tools, Site Checks; then it happens when you press Check now, and once a day if you switch on the daily check.

Upkeep Check (https://upkeepcheck.com) is optional. Nothing is sent there unless you create an account and connect this site yourself. Upkeep Check terms: https://upkeepcheck.com/terms/ and privacy policy: https://upkeepcheck.com/privacy/

== Installation ==

1. Upload the plugin and activate it.
2. Open Tools, Site Checks and press Check my site now.

== Frequently Asked Questions ==

= Does it change my pages? =

No. The checks only read. The cleanups, if you switch any on, change the copy a visitor gets, never what is saved.

= Why does every page say no meta description? =

WordPress does not write one by itself. Add one in your SEO plugin.

= Which links count as buy links? =

Links to the shop sites on the Shop sites list, and any link marked rel="sponsored". Only a 404, 410 or an address that does not answer is reported.

== Screenshots ==

1. Tools, Site Checks.

== Changelog ==

= 1.1.1 =
* Fix: The broken buy link cleanup repairs only a double escaped address and keeps the rest of the link, such as the tag.
* Fix: The doubled word cleanup leaves two capitalised words alone, such as Walla Walla.
* Fix: A background check that stops because WP-Cron is not running now says so after 15 minutes and a new check can start.
* Fix: The cleanup log is written at most once a minute.
* The plugin description now says pages are read from your site's server.

= 1.1.0 =
* New: Clean these up automatically, an opt in setting for each kind (repeated pictures, doubled words, broken buy link addresses, leftover code in text, n/a filler, robots.txt Sitemap line), with a log of the last 20 pages it changed.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.1 =
Fixes the buy link and doubled word cleanups and shows when a background check has stopped.

= 1.1.0 =
Adds optional automatic cleanup of small page faults. Everything stays off until you switch it on.

= 1.0.0 =
First release.
