=== Silkrix – Broken Link Checker & Fixer ===
Contributors: marcmenez
Tags: broken links, link checker, redirects, 404, seo
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds and fixes broken links without leaving WordPress. Every fix can be undone.

== Description ==

Silkrix finds the broken links in your posts and pages and lets you fix them from one screen, without opening each post. Every fix changes only the link, saves a revision first and can be undone.

= How a scan works =

1. Silkrix reads your content and collects every link, button and image.
2. It checks each different URL once, from your server.
3. A link to another site that fails is checked again before it is marked as broken, so a site that is down for a moment is not reported. A link to a page that does not exist on your own site is marked right away.

Results are sorted into **Broken**, **Cannot verify** (the other site blocked the check or did not answer) and **Redirects**. The status of each link shows the path it took, such as `301 → 200`.

= Fix links from one screen =

* **Remove link**: the link goes and its text stays in place.
* **Remove button**: removes a button block, and its group if it was the only button.
* **Replace URL**: changes only the address.
* **Update to final URL**: points a redirect straight to where it ends.
* **Group by URL**: fix the same URL in every post at once.
* **Ignore** a link, or **Check again now**.

Filter by status, content type, domain, or internal and external links, search by URL or link text, and export the list as CSV.

= Every fix can be undone =

* Before each fix the post gets a revision.
* The History tab lists every fix: when, by whom, in which post and what changed.
* Undo puts the post back as it was, as long as nobody edited it afterwards. If someone did, Compare revisions opens the WordPress revisions screen so you can restore it by hand without losing their changes.

= Automatic scans and e-mail =

* Scan every day or every week in the background with WP-Cron.
* Get one e-mail per scan when new broken links are found.
* Choose how long the fix history is kept.

= Works with your content =

* Links, buttons and images in the block editor and the classic editor.
* Links inside WPBakery and Divi shortcodes are found and listed. They are fixed in the page builder's editor.
* Domain rules: mark sites that block automated checks as "cannot verify", or never check some domains.

= WP-CLI =

`wp silkrix index`, `wp silkrix check`, `wp silkrix status`, `wp silkrix list`, `wp silkrix fix`, `wp silkrix undo` and more. Run `wp help silkrix` for the full list.

== Privacy ==

Silkrix does not collect data and does not use an external service.

To check a link, your server sends a request to the URL of that link, the same as a visitor opening it. The request identifies itself as Silkrix in its User-Agent and does not include information about your site or its users. Addresses on private or local networks are not checked, except your own site.

Scan results and the history of fixes are stored in your database. Deleting the plugin removes them; your posts and their revisions are not changed.

== Installation ==

1. In your admin, go to Plugins > Add New, search for "Silkrix" and click Install Now. Or upload the `silkrix` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Go to Tools > Broken Links and click Start scan.

== Frequently Asked Questions ==

= Who can use Silkrix? =

Users who can manage options, usually administrators.

= What does "Cannot verify" mean? =

The other site blocked the check or did not answer. Many large sites do this with automated requests. These links may work in a browser: open them to check by hand. You can add those domains to the "Always cannot verify" rule in Settings.

= Does Silkrix slow down my site? =

Checks run in small batches, one request at a time and at most one per site per second. While the Broken Links screen is open, the scan runs from there; otherwise it continues in the background with WP-Cron.

= My site has WP-Cron turned off. =

Keep the Summary tab open while a scan runs, or set up a server cron job that runs WP-Cron.

= What is scanned? =

The content of the post types you choose in Settings: every public post type except media by default. Drafts are optional. Menus, widgets, comments and custom fields are not scanned.

= Can a fix break my post? =

A fix changes only the bytes of the link. If saving the post would change anything else, for example because a plugin filters post content on save, Silkrix does not save it and asks you to fix the link in the editor.

== Screenshots ==

1. The Links tab lists each broken link with its status, the element it is in and the post that uses it.
2. Replace URL changes only the link address. Every fix saves a revision first.
3. The History tab lists every fix. Undo puts the post back as it was.
4. The Summary tab counts broken links, links that cannot be verified and redirects.
5. Redirects show the path each link takes, such as 301 → 200.
6. Settings: content types, automatic scans, e-mail alerts, fix history and domain rules.

== Development ==

The source code, including the unminified JavaScript of the admin screen, is at [github.com/MarcoJmz/silkrix](https://github.com/MarcoJmz/silkrix). Run `npm install` and `npm run build` to build `assets/build/` from `assets/src/`.

== Changelog ==

= 0.1.2 =
* Fixed: a scan no longer gets stuck when several links do not respond. Each result is saved right away, and slow links go to the end of the queue.

= 0.1.1 =
Run a new scan after updating, so every link gets its current status and path. You may see more redirects than before, because redirects of links to your own site are now found.

* New: redirects of links to your own site are found, such as http to https, a missing trailing slash or `?p=123`.
* New: `wp silkrix list` lists the links with the IDs that `wp silkrix fix` and `wp silkrix fix-link` need.
* New: Update to final URL warns when a redirect is temporary (302, 303 or 307).
* Fixed: Update to final URL keeps the #anchor of each link, and Replace URL shows it in the field.
* Fixed: a redirect that ends in an error shows its path, such as `301 → 404`, and a link that no longer redirects does not keep its old path.
* Fixed: a background scan goes on if the server stops it halfway. Before, automatic scans could stop.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 0.1.2 =
Fixes scans that got stuck when several links did not respond.

= 0.1.1 =
Keeps link anchors when fixing and finds redirects within your own site. Run a new scan after updating.
