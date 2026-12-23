=== zFolio Connector ===
Contributors: bristleconeit
Tags: documentation, knowledge base, docs, feed, content sync
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Show documents and folders you write in zFolio on your WordPress site, styled by your theme.

== Description ==

zFolio Connector is the official zFolio plugin for WordPress. Write documentation and other content in zFolio, then show it on your site with a block or a shortcode. Your theme handles the look.

* **Connect a document or a folder.** In zFolio, choose Connect to WordPress and paste the feed address into Bristlecone → zFolio. A site can have several connections.
* **Only published content.** Pages change on your site only when you choose Update in zFolio, so drafts never appear.
* **Cached in WordPress.** Pages are stored in your site’s database, so visitors never wait on zFolio and an outage never empties your site.
* **Stays current.** The plugin checks each feed for changes every 15 minutes by default (every 5, 15, 30, or 60 minutes, daily, or weekly), fetches only the pages that changed, removes pages you removed, and clears page caches for the posts that show them.
* **Instant updates with webhooks (optional).** Add the connection’s webhook address in zFolio, paste the secret, and your site updates the moment you choose Update. Every webhook is signed and checked. Once webhooks arrive, you can turn scheduled checks off and update only when zFolio sends one.
* **Refresh by hand.** Refresh a whole connection or a single page, or clear stored content and fetch it again.
* **Links between pages work.** Links from one zFolio page to another point at the post that shows it on your site.
* **Math.** Formulas show as MathML, or as their TeX source if you prefer.
* **Respects the owner.** If a feed is paused or turned off in zFolio, the plugin hides its content (or keeps the last version and tells admins, if you choose that).

Use the **zFolio Page** block, or the shortcode shown next to each page in Bristlecone → zFolio:

`[zfolio connection="c1a2b3c4d5" page="pg_…"]`

**Mirror mode** publishes a whole feed as read-only WordPress pages in the same folders, such as `/docs/product-guide/setup/install/`. Pages appear, change, and disappear with the feed, folders list their pages, links between pages point at the mirrored pages, and a page that moves in zFolio redirects from its old address. A page marked `noindex` in zFolio gets a noindex robots tag and stays out of the site’s sitemap. Turn it on per connection. The mirror’s addresses exist only while a connection uses it, and the plugin won’t use an address that a page, post type, or taxonomy already has. The feed’s front page (an “index” or “README” document at its top) shows at the mirror’s root, and a folder’s own “index” or “README” document shows at the folder’s address in place of its list of pages.

**Site mode** makes one mirrored feed the whole site. Its pages get the site’s own addresses, such as `/setup/install/`, and its front page becomes the site’s front page. The mirror’s addresses forward to the new ones (and back, if you turn site mode off). With **Show only zFolio pages** (on unless you turn it off), the WordPress blog steps aside for visitors: posts, their archives and feeds, and attachment pages answer “not found”, search finds zFolio pages only, and the sitemap lists your pages. People who can edit posts still see all of WordPress, and WordPress Pages stay. Site mode needs pretty permalinks, and only one connection can use it. WordPress’s own addresses, such as `/wp-admin/`, are never taken; where a zFolio page has the same address as something else on the site (`/feed/`, say, or a WordPress Page), the zFolio page is shown. Before and after you turn site mode on, the connection’s settings show the addresses the feed starts at and list each address it shares.

* **Menus.** The feed’s links (its `_nav` document, or its top-level pages and folders when it has none) are kept as a Navigation menu under a block theme, or as a classic menu under other themes, and Use in Header puts it in the theme’s header in one click. The plugin owns these menus: changes made to them in WordPress are replaced on the next update. Classic menu items are updated one by one, so the menu and its theme location stay.
* **Blocks.** The **zFolio Navigation** block shows the feed’s links, with one level of dropdowns. The **zFolio Sidebar** block shows the feed’s pages as a tree, opened to the page being viewed, with links to the previous and next page. Both work in templates, template parts, and widget areas, in site mode or mirror mode.
* **Search engines.** Each page gets its description from zFolio and a canonical address at the root, and `noindex` pages stay out of the sitemap. With Yoast SEO, Rank Math, or All in One SEO active, the plugin hands these to that plugin instead of printing its own.
* **Paused and turned-off feeds.** Turning site mode on switches a connection to keep showing its last content while the feed is paused, since hiding it would empty the site; you can change that. If the feed is turned off in zFolio, its pages are taken down whatever that setting says, and the front page says the site has no content yet. This differs from mirror mode, where the setting applies to both.

= External Services =

This plugin connects to zFolio, a writing service run by Bristlecone IT Services, to read the documents and folders you choose to publish to your site.

* **What is sent and when:** your site requests the feed and any changed pages from the feed host, `zfolio.zuuid.cc`, when you add a connection, when you choose Test Connection or Refresh Now, on each scheduled check (every 15 minutes by default, or on the schedule you choose, from every 5 minutes to weekly), and after each webhook from zFolio. If you choose to check only when zFolio sends a webhook, there are no scheduled checks. Your site also checks again a few times, at growing intervals, when zFolio couldn’t be reached or hasn’t caught up with a webhook yet, and tries pages it couldn’t fetch again at growing intervals. The plugin accepts feed addresses on that host only. Each request carries the feed address you pasted and a User-Agent naming the plugin and WordPress versions. Nothing about your site’s visitors is sent.
* **Webhooks (only if you set them up):** zFolio sends your site a short signed notice when the feed changes, to the webhook address shown in Bristlecone → zFolio. The notice names the feed and the pages that changed, never their content. Your site answers with a status code and nothing else, then fetches the changes from the feed host.
* **Images:** pages show their images from zFolio’s image host, `zfolio-images.zuuid.cc`. Each visitor’s browser loads those images from that host, which receives the visitor’s IP address and browser details, as any web host does. In site mode, that applies to every page of your site that shows a zFolio page with images.
* **Menus and site mode** make no requests of their own: they are built from the feed your site has already stored.
* zFolio [Terms of Use](https://bristleconeit.com/policies/terms/zsuite/zfolio/) and [Privacy Policy](https://bristleconeit.com/policies/privacy/zsuite/zfolio/).

== Installation ==

1. Install and activate the plugin.
2. In zFolio, open the document or folder you want on your site and choose Connect to WordPress.
3. In WordPress, go to Bristlecone → zFolio, choose Add Connection, and paste the feed address.
4. Add a zFolio Page block to a post or page and choose the page to show.

== Frequently Asked Questions ==

= Does my site need to be public? =

No. The plugin checks for changes on a schedule, so it works on any site that can reach zFolio. A low-traffic site may check a little later than scheduled, because WordPress runs scheduled tasks when someone visits. Webhooks are the exception: zFolio must reach your site over HTTPS to send them.

= What if a webhook is missed? =

That depends on Check for Updates:

* **Every 5 to 60 minutes, Daily, or Weekly:** nothing breaks. Scheduled checks keep running with webhooks on, so a late or lost webhook only means the change shows up on the next check: within the hour, or within a day or a week.
* **Only when zFolio sends a webhook:** there is no scheduled check to catch up, so the change waits until the next webhook arrives or you choose Refresh Now. The setting becomes available only after the connection has received a correctly signed webhook. Bristlecone → zFolio shows when the last one arrived, and the plugin warns admins when none has arrived for 7 days. A feed that hasn’t changed sends none either, so the warning is a prompt to check the endpoint in zFolio, not proof that one was missed.

= My host turned WordPress cron off. Do webhooks still work? =

Yes. With `DISABLE_WP_CRON`, the plugin fetches the changes right after answering the webhook, where the server allows it (PHP-FPM or LiteSpeed). Otherwise it leaves the work to the server’s own scheduled tasks, which a site with WordPress cron turned off normally runs.

= Is the feed address secret? =

Yes. Anyone with the address can read the feed, so the plugin hides it once saved. If it leaks, rotate it in zFolio and paste the new one.

= Can I edit mirrored pages in WordPress? =

No. zFolio is the source, so mirrored pages are read-only and change only when you choose Update in zFolio. You can add them to menus like any page.

= How do I set the menu in site mode? =

Write a `_nav` document at the top of the feed’s folder in zFolio, or leave it out to list the feed’s top-level pages and folders. Under a block theme, choose Use in Header in the connection’s settings, or add a zFolio Navigation block to the header in the Site Editor. Under a classic theme, the menu named after the feed fills the theme’s main menu location if that shows no menu yet; Use in Header puts it there in place of another menu, or you can assign it under Appearance → Menus.

= Can I keep my blog in site mode? =

Yes. Turn off **Show only zFolio pages** in the connection’s settings, and visitors see your posts, their archives, and their feeds beside the zFolio pages. Or leave site mode off and use mirror mode, which keeps the feed under its own address, such as `/docs/`.

= Who can see zFolio pages before they are published? =

Anyone who can edit posts, by default. That covers listing a feed’s pages in the block, the block’s preview in the editor, post previews and drafts that show a page, and the plugin’s notes (such as “not fetched yet”). To narrow it, for a feed not every author should read, filter `bristlecone_zfolio_editor_capability`, for example to `publish_posts`. Once a post that shows a page is published, every visitor sees it, whether it uses the block or the shortcode.

= Does WordPress see my Markdown? =

No. zFolio sends finished HTML, and the plugin cleans it again with a fixed list of allowed elements before storing it.

== Screenshots ==

1. Your zFolio connections, with their status, page count, and last check.
2. One connection's pages, each with its shortcode.
3. Connection settings: how often to check, what to do when a feed is paused, mirror mode, site mode, and webhooks.
4. The zFolio Page block in the editor.
5. A mirrored page, shown with your theme's page template.
6. Site mode under a block theme: the feed's links in the header, and the zFolio Sidebar block beside the page, with previous and next links.

== Changelog ==

= 1.2.0 =
* Site mode: one mirrored feed becomes the whole site, at the site’s own addresses, with its front page as the site’s front page. The mirror’s addresses forward to the new ones, and back when site mode is turned off. With Show only zFolio pages, on by default, the WordPress blog steps aside for visitors and search finds zFolio pages only; editors still see everything. The settings preview the feed’s addresses, and list any it shares with the site, before site mode is turned on.
* The feed’s front page shows at the root of a mirror, and a folder’s landing page at the folder’s address, in mirror mode and site mode. Links to those pages point there, and a page that becomes a landing page forwards from its old address.
* Site mode keeps the feed’s links as a Navigation menu (block themes) or a classic menu (other themes), updated with the feed. Use in Header shows it in the theme’s header, and a classic menu fills an empty main menu location by itself.
* New blocks: zFolio Navigation, the feed’s links with one level of dropdowns, and zFolio Sidebar, the feed’s pages as a tree with previous and next links.
* Mirrored pages get a description from zFolio, and Yoast SEO, Rank Math, and All in One SEO get the description and `noindex` through their own settings, sitemaps included.
* Folders in mirrored feeds now sort among pages where their first page is in the feed, as zFolio orders them.
* Remembered old addresses now forward on sites installed in a subdirectory and for addresses with accented or non-Latin letters.
* A feed turned off in zFolio takes its pages down in site mode, whatever the paused-feed setting says, and the front page then says the site has no content yet. Blocks and shortcodes for that feed hide its content too.

= 1.1.1 =
* A page that fails to fetch because zFolio timed out or had a server error is now tried again at growing intervals, for about 10 hours, instead of being given up after three tries. Pages that fail for good are tried again when the feed next changes, on Refresh Now, and on Clear Content.
* A large feed that is still being fetched continues within minutes after Refresh Now or Save, whatever the Check for Updates setting.
* If a webhook announces a change that zFolio hasn’t served yet, the site checks again shortly. Any connection now retries a failed check when that comes before its next scheduled one.
* Mirror mode: its addresses exist only while a connection uses it, so a page or post type at `/docs/` is no longer hidden, and the plugin refuses an address something else already has. An empty Address now comes from the feed title, as the form says; existing mirrors keep their addresses.
* Mirror mode honors `noindex` from zFolio with a robots tag and leaves those pages out of the sitemap.
* Mirrored pages no longer replace what other plugins add to them, or other text filtered while they show.
* The editor capability filter now also covers block previews, post previews, drafts, and the plugin’s notes. The block now renders in REST responses for published posts, as the shortcode does.
* Pages with emoji now save on sites whose table was created without full Unicode support, and overlong dates or language tags no longer stop a page from saving.
* Safer handling when a webhook and an update run at the same moment.
* The block shows a clear message when the editor can’t load connections or pages.
* Uninstalling removes every option the plugin stored, and network deactivation stops updates on every site.

= 1.1.0 =
* Check for Updates adds Daily, Weekly, and “Only when zFolio sends a webhook”. The last choice turns scheduled checks off; it becomes available once the connection has received a signed webhook.
* Bristlecone → zFolio shows when the last webhook arrived, and warns admins when a webhook-only connection hasn’t had one for 7 days.
* A webhook-only connection retries a few times, at growing intervals, if zFolio couldn’t be reached.
* On sites with `DISABLE_WP_CRON`, a webhook’s changes are fetched right after the webhook is answered, where the server allows it.
* A webhook that arrives while an update is running now starts another check a minute later, so the change isn’t missed.

= 1.0.0 =
* First release.
* Connect one or more zFolio feeds, checked on a schedule and stored on your site.
* The zFolio Page block and the `[zfolio]` shortcode.
* Signed webhooks for instant updates, with pause, turn-off, page removal, and address and secret rotation handled.
* Mirror mode: a feed's folders and pages as read-only WordPress pages, with redirects when a page moves. Mirrored pages use the theme's page template, and an opening heading that repeats the title is dropped (filter `bristlecone_zfolio_mirror_strip_title`).

== Upgrade Notice ==

= 1.2.0 =
Site mode makes a zFolio feed your whole site, with menus kept for your theme, front and landing pages, and new Navigation and Sidebar blocks.

= 1.1.1 =
Pages that fail to fetch are retried properly, mirror mode no longer reserves /docs/ on sites that don’t use it, and noindex pages stay out of search.

= 1.1.0 =
New Check for Updates choices: Daily, Weekly, and only when zFolio sends a webhook.

= 1.0.0 =
First release.
