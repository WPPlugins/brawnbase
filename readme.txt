=== Brawnbase – Backup, Migration, Asset Library & Security ===
Contributors: brawnbase, nickea
Tags: backup, restore, media library, image cdn, security
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Off-site WordPress backups with restore free on every plan, plus one asset library shared by all your sites, an image CDN and security scans.

== Description ==

Brawnbase backs up your WordPress site off-site, and restoring it is never limited by your plan or by payment. The same account gives every site you connect one shared asset library, an image CDN and security scans: one plugin and one account for all four. This plugin connects your site to your Brawnbase account (https://brawnbase.com/), where the backups run and are stored.

**Backup and restore.** Brawnbase backs up your whole site, its content, themes, plugins, uploads and database, on a schedule. You can leave folders out. **Back up now** starts a backup straight away, without waiting for WordPress's scheduled tasks, and the Backup screen shows each step while it runs. Restore the whole site from the plugin's Backup screen. A full-site restore restores your database and every file the backup holds in wp-content from the backup's own copy: uploads, each plugin and theme (premium, custom and changed ones included), must-use plugins, drop-ins, translations and other folders. It sets your site's copy of each aside first, restores it if the restore cannot finish, and keeps it once the restore finishes, in a copy you can delete from the Backup screen. A plugin, theme or must-use plugin you added after the backup is moved aside into a copy you can delete too, and the restore lists each one. A plugins folder outside wp-content is not in the backup, so its plugins stay as your site has them, and WordPress core's own files are never written. Every backup comes with a report of what it captured and counted, and of anything it left out and why. Incremental backups store only what changed since the last one.

**Migrate to a new host.** Restore a backup onto a new WordPress install. Brawnbase rewrites the site's URLs and paths in post content, options and page-builder data so they work on the new host. As in any restore, every plugin and theme comes from the backup's own files, so premium and custom ones move with the site.

**Asset Library.** The core of digital asset management (DAM), for every site you connect: your images and files are kept once in your Brawnbase account, in folders, not on one site, so one upload serves all of them. A **Brawnbase Library** tab in the Media window lets you browse, search, upload and insert them without leaving WordPress, and **Copy to Brawnbase Library** brings over files already in your Media Library. Alt text and tags are written once, on the file. Brawnbase shows which of your sites use each file, and warns you before you delete one that is still in use. Images you insert from the library come in the sizes each visitor's screen needs and, once their WebP copies are made, as WebP to browsers that accept it.

**Image CDN.** A site administrator can turn on the Image CDN. Images from your uploads folder are then served from Brawnbase's CDN, converted to AVIF or WebP for browsers that accept them.

**Security scans.** Brawnbase scans your installed plugins, themes and WordPress core for known vulnerabilities, lists them on the Security tab, and says when an update fixes one. Scanning changes nothing; an administrator can have WordPress update a vulnerable plugin there, after a backup. File-integrity checking compares your WordPress core files and your WordPress.org plugins with their official release, and for a flagged file WordPress can restore, the Security tab names the WordPress screen that does it. Themes, and plugins WordPress.org has no copy of, are reported as not covered, never as clean.

Some of these need a paid plan: *What do Brawnbase's plans include?*, below, lists which.

= Third-party service disclosure =

This plugin is a client for the Brawnbase cloud service (https://brawnbase.com/). When you click "Connect your Brawnbase account," your browser opens app.brawnbase.com, where you sign in and approve the connection; the plugin then exchanges a short-lived one-time code for a scoped API credential. Once connected, the plugin calls the Brawnbase API (https://app.brawnbase.com) to: confirm the credential is still valid and replace it on a schedule; read your backup history and storage use; start backups, confirm the restores you start on the Backup screen, read the backup being restored and the files it needs, and report each step's progress and, if a restore fails, why; read the backup settings you choose in your Brawnbase dashboard and send the ones you set on the site (the email addresses that get backup alerts and the storage alert threshold) and which parts of the site you back up; browse and upload files to your Brawnbase library, read the WebP copies of library images your pages show, and, when you save or delete a post or page, activate or connect the plugin, restore the site, or another plugin or theme adds a type of content, report which library files your site starts or stops using (by their library ids), and read back the ids it has reported; turn the Image CDN and its hotlink protection on or off and report which image files you delete while it is on; read product news for the Roadmap tab; report a failed credential replacement or a refused library report; report how plugin updates went; and report your installed plugins (must-use plugins included) and whether WordPress updates each one automatically, themes, WordPress version and PHP version, plus a daily check of your WordPress core files against WordPress.org's published checksums, for security reports. Every call to the Brawnbase API that carries your site's Brawnbase credential also carries your site's address and its WordPress environment type (production, staging, development or local), so that Brawnbase can tell a copy of your site, such as a staging site, from the site you connected, and pause the copy until an administrator says which it is. A backup's files are uploaded straight to Brawnbase's storage on Cloudflare R2 (an r2.cloudflarestorage.com address), and a restore downloads them from it, through short-lived links the Brawnbase API hands the plugin. While a backup runs, Brawnbase's servers also send your site signed requests that ask the plugin to carry on with it, and that read your site's content, drafts included, through WordPress's REST API as the WordPress user who connected the site; the plugin fetches Brawnbase's public keys to check those signatures. A restore moves only while an administrator has the Backup screen open, or on WordPress's scheduled tasks. Vulnerability and file-integrity findings are reported, and Brawnbase never updates, changes or removes a plugin because of one: a vulnerable plugin is updated only by WordPress, when an administrator clicks its update on the Security tab (Brawnbase backs up the site first), or by WordPress's own auto-update, before which Brawnbase backs up the site when it learns a release fixes the vulnerability before WordPress installs it. Around each of those updates, Brawnbase's servers have Cloudflare Browser Run (https://www.cloudflare.com/products/browser-run/), a headless browser service, load your site's public home page (or another page of your site you choose in your Brawnbase dashboard), signed out, before and after it, and keep a picture of it with the backup from before the update; when an auto-update runs before Brawnbase learns of the fix, there is no picture from before it. The Security tab shows the pictures from Brawnbase's storage on Cloudflare R2, through short-lived links. Nothing is sent to Brawnbase before you click "Connect."

The plugin also uses WordPress.org's own services, as WordPress does. Once connected, it asks api.wordpress.org once a day, and again within minutes after WordPress updates or re-installs its own files, or stops partway through doing so, for the official checksums of your WordPress version, sending that version and its language. When an administrator clicks View changes beside a changed file on the Security tab, it asks api.wordpress.org (for a WordPress file, sending your WordPress version and its language) or downloads.wordpress.org (for a plugin's, sending the plugin's slug and version) for the official checksums, and then downloads that one file's official copy from core.svn.wordpress.org or plugins.svn.wordpress.org to show beside yours. As WordPress's own requests do, each of these also carries your site's address and WordPress version. Updating a plugin from the Security tab also has WordPress contact api.wordpress.org and downloads.wordpress.org, as any plugin update does. WordPress.org's privacy policy: https://wordpress.org/about/privacy/

Images you insert from your Brawnbase library are not copied to your site: your pages link to them on Brawnbase's asset host (https://assets.brawnbase.com, or an asset domain of your own that you set up in Brawnbase), and each visitor's browser requests them from there, whether or not the Image CDN is on.

The Image CDN is off by default. Only a site administrator can turn it on, on the plugin's Asset Library tab. While it is on, the images your pages show are served from the Brawnbase CDN, on the same asset host (https://assets.brawnbase.com): the plugin rewrites their URLs as a page is built, in the finished page's HTML as well as through WordPress's image functions, each visitor's browser requests those URLs from the CDN, and the first request for each size makes Brawnbase fetch that image file from your site, convert it and keep the result. It runs on Cloudflare. Turn it off, or deactivate this plugin, and every image goes back to your site's own URLs straight away; the converted copies are deleted 30 days later, or at once for an image you delete. Files behind a password, anything outside your uploads folder, images on another host, images named only in a separate stylesheet, GIFs and other animated images, CSS masks, and images a page asks for with a crossorigin attribute stay on your own server.

* Brawnbase Terms of Service: https://brawnbase.com/legal/terms
* Brawnbase Privacy Policy: https://brawnbase.com/legal/privacy
* Brawnbase Sub-processor Register: https://brawnbase.com/legal/sub-processors
* Cloudflare Terms of Service (R2 storage, the asset host and Browser Run): https://www.cloudflare.com/terms/
* Cloudflare Privacy Policy: https://www.cloudflare.com/privacypolicy/

= What data leaves this site, and where is it stored? =

Once connected, this plugin sends your site's content (posts, pages, media, theme and plugin files, your database, and page-builder data) to the Brawnbase cloud service with each backup, and reads it back on restore. For security reports it sends an inventory of your installed plugins (must-use plugins included) and themes, with each one's name, slug, version and where it comes from (WordPress.org, a premium vendor or custom code), and for a plugin whether WordPress updates it automatically, plus your WordPress and PHP versions; and, once a day, the result of comparing your WordPress core files with WordPress.org's published checksums: your WordPress version and language, and the paths of core files that are modified, missing, or not part of that version, with a hash of each file that is not part of it. Only file-integrity checking reads that result. It sends the backup settings you set on the site (the email addresses that get backup alerts and the storage alert threshold) and which parts of the site you back up, and, when you save or delete a post or page, activate or connect the plugin, restore the site, or another plugin or theme adds a type of content, the library ids of the Asset Library files your site starts or stops using. If replacing the credential fails, or that report is refused, it sends an error code, any HTTP status and the refused ids. If you turn on the Image CDN, the plugin also sends the path of your uploads folder and the path of each image file you delete, and image files reach Brawnbase when a visitor's browser first asks for them. Requests to WordPress.org are described under *Third-party service disclosure*, above. After each plugin update this plugin starts, and each one WordPress's auto-updater makes, it reports how the update went: the plugin's slug, the versions before and after, the result of any check of your site made after it, any backup made before it, whether an administrator's click or WordPress's auto-update started it, when it ran, and the error message WordPress gave if it failed, which can name a folder on your server. All of it is stored by Brawnbase's cloud infrastructure, with your connected Brawnbase account, until a backup ages out of your retention period or you delete it in your Brawnbase dashboard, or until the erasure date that deleting the site or closing your account sets (*How do I delete my data?*, below).

= How do I delete my data? =

**Uninstalling this plugin** (deleting it from the Plugins screen, not only deactivating it) removes what the plugin stored on your WordPress site: the connection credential, your preferences, and any backup or restore files it was still working on. A message it showed you once is left to expire on its own, within 15 minutes. A copy of your previous files that a full-site restore kept is the exception, since it can be the only copy of them: it stays in the `brawnbase` folder in your uploads folder, in a folder whose name starts with `staging-`, and so does the one setting that names that folder, so that Site Health lists the copy if you install the plugin again. Delete the folder once you no longer need the copy. It does **not** delete what is already stored in your Brawnbase account. Disconnecting or uninstalling ends the connection from then on; it does not erase earlier backups at once: see *How long does the free plan keep a backup?*

**Deleting a site from your Brawnbase account** is in the site's backup settings in your Brawnbase dashboard, for the account's owners and admins. The plugin is disconnected at once, and your WordPress site itself keeps running. On the date the dashboard shows, its backups and everything else Brawnbase holds for it are erased; until then, old backups still age out as usual. Before that date, an owner or admin can restore the site from **Deleted sites** in the workspace settings and reconnect the plugin, if the account still has room for it, or erase it sooner.

**Closing your Brawnbase account** is in the account's settings, for the account's owner. Every site, backup and file in it is erased on the date shown when you close it, except a site you deleted earlier, which keeps its own earlier date. We email a reminder before that date. Until then, the owner can reopen the account by choosing a paid plan, or erase it sooner.

Delete backups from the site's backup history in your Brawnbase dashboard, if your role can restore them. The plugin cannot delete one. If you cannot sign in, use https://brawnbase.com/contact.

= Support =

Sign in to Brawnbase and open a ticket from **Support** in the dashboard; the plugin's **Get help** link opens one for the connected site. We email you when we reply, and the whole conversation stays in your dashboard. Without an account, or if you cannot sign in, contact us at https://brawnbase.com/contact. You can also ask questions about this plugin in its WordPress.org support forum.

== Installation ==

1. Install and activate the plugin.
2. Go to **Brawnbase** in your WordPress admin menu.
3. Click **Connect your Brawnbase account**. A new tab opens, where you sign in (or sign up) and approve the connection.
4. Approving connects the site and brings you back to the plugin. If it does not, copy the connection code shown on the Brawnbase page, paste it into **Connection code** on the plugin's screen, and click **Connect**.
5. Your first backup runs on schedule, or click **Back up now** to start one straight away.

== Frequently Asked Questions ==

= Does this plugin require a Brawnbase account? =

Yes. The plugin is free and open source (GPLv2 or later), and connecting it needs a free Brawnbase account. Backups, the Asset Library and security scans run in Brawnbase's cloud service, which is not open source.

= Is restoring my site free? =

Yes, always. Restoring your own site is never limited by your plan or by payment, so a lapsed card never stands between you and your backup.

= How long does the free plan keep a backup? =

A site's latest backup is kept while the site connects to Brawnbase. Once the site has not connected for at least 14 days, that backup is deleted, and the account's owners and admins are emailed 7 days and 1 day before.

= What do Brawnbase's plans include? =

Every plan, including the free one, includes scheduled off-site backups, full-site restore, moving a site to a new host, the Asset Library, vulnerability scans, and updating a vulnerable plugin after a backup. Paid plans add incremental backups, the Image CDN, more frequent backups and scans, longer backup history and more storage, locking a backup so it is not removed as old, and storage past your allowance can be billed by what you use. A higher plan adds file-integrity checking of your WordPress core files and WordPress.org plugins. Restore stays free whatever you pay. Current plans and prices: https://brawnbase.com/wordpress/pricing

= What does this plugin change on my site? =

It adds a **Brawnbase** admin page with Backup, Asset Library, Security, Roadmap and Settings tabs, and a **Brawnbase Library** tab in the Media window. It stores its connection credential encrypted, in the `brawnbase_connection` option, and your preferences in WordPress options. It registers the `brawnbase/v1` REST API namespace, which Brawnbase's cloud uses to read page-builder data and content counts for a backup, to ask the plugin to carry on with a backup while it runs, and to tell it that something it acts on changed, such as a setting you saved in your dashboard; each request is signed by Brawnbase, and none changes your site's content. A restore is fetched by the plugin itself, after an administrator starts it, and restores the backup's files in wp-content in place of your site's copies. It updates a plugin only when an administrator asks on the Security tab, through WordPress's own updater, and turns a plugin's auto-updates on or off only through WordPress's own setting. If your site is copied or its address changes, it pauses until an administrator says whether the site moved or is a copy. Backups and restores keep their working files in a protected folder with a random name, inside a `brawnbase` folder in your uploads folder. It schedules WP-Cron events that replace its credential weekly, check every five minutes for backup or restore work, for settings you changed on the site and for changes to your installed plugins and themes, send Brawnbase those changes, and, while the Image CDN is on, read its settings once a day, plus one-off events for follow-up work such as reading the copies of a library image. The five-minute check asks Brawnbase for your settings and any backup to capture only when it is due: every five minutes while there is work to do or while Brawnbase and your site cannot reach each other, and once a day otherwise. It loads no script or stylesheet on your site's front end, and makes no request to Brawnbase while a page loads. On public pages it changes only images. An image you inserted from your Brawnbase library gets the sizes of its copies, and once its WebP copies are made, it is wrapped in a `picture` element that offers them. While the Image CDN is on, images from your uploads folder are served from the CDN.

= Does Brawnbase work on a multisite network? =

Not yet. Multisite support is coming soon. On a multisite network the plugin shows that on its screen and does not start a connection, a backup or a restore.

= Can I move my site to a new host? =

Yes. A backup can be restored onto a different WordPress install, not only the one it was taken from, with serialized data (post content, options, page-builder data) rewritten so URLs and paths are correct on the new host. Plugins and themes move with it, premium, custom and changed ones included, from the backup's own files. If the restore cannot restore the old site's theme, such as one needing a newer PHP than the new host has, it stops and changes nothing. A cache drop-in, such as object-cache.php, is restored only where the new host already has one, and the new host's own must-use plugins stay. If your plan has no room for another site, first disconnect the old site, in its plugin or under **Connected sites** in your Brawnbase dashboard, and the new install takes its place. A disconnect in the plugin frees the place only when the plugin can reach Brawnbase at that moment; if it could not, revoke the old site's access in the dashboard.

= Does this plugin scan for known vulnerabilities? =

Yes. Brawnbase scans your installed plugins, themes and WordPress core for known vulnerabilities on a schedule, and the Security tab says when an update fixes each one. Scanning changes nothing on your site. From that tab, an administrator can have WordPress update a vulnerable plugin after Brawnbase backs up the site, or turn on WordPress's auto-updates for it.

= What is file-integrity checking? =

File-integrity checking compares your WordPress core files and your WordPress.org plugins with their official release. It flags a changed file, a missing core file, and an added file PHP can run. Themes are not compared, since WordPress.org publishes no checksums for them. For each flagged file, the Security tab names the WordPress screen that restores WordPress.org's copy: **Re-install** on Dashboard → Updates for a core file, and for a plugin, its update, or an upload of the official zip of your installed version with **Replace current with uploaded**. Re-install replaces every WordPress file outside wp-content, and the update or upload replaces the plugin's whole folder, with WordPress.org's copy. A file added to wp-admin or wp-includes is shown by its path, since no WordPress screen removes it, and so is a changed WordPress file in wp-content (its index.php files and hello.php), which Re-install leaves alone. File-integrity checking itself writes nothing into WordPress core or plugin folders.

== Screenshots ==

1. The Backup tab: backup status, storage, your plan and full-site restore.
2. The Brawnbase Library tab in WordPress's Media window: one asset library, in folders, for every connected site.
3. The Security tab: vulnerability findings and file-integrity checking.
4. The Settings tab: your backup schedule and retention, and what each backup captures.

== Changelog ==

= 1.6.1 =
* Improved: A full-site restore restores everything the backup holds in wp-content, not only plugins, themes and uploads: must-use plugins, language files, drop-ins and every other folder. When you move to a new host, that host's own must-use plugins stay, and a cache drop-in is restored only where that host has one.
* Changed: After a full-site restore, a plugin, theme or must-use plugin you added since the backup is moved aside into a copy you can delete from the Backup screen, and the restore lists each one. Before, it stayed on your site, not active.
* Improved: On a site where WordPress runs its scheduled tasks only when someone visits, a backup or restore keeps going step after step instead of waiting minutes between steps.
* Improved: When your site cannot reach Brawnbase, the Backup tab checks again by itself for a while, and shows your backups if Brawnbase answers.
* Fixed: Back up and update works on hosts that check each visitor with a cookie before letting them through.
* Fixed: A full-site restore keeps the symbolic links your site has inside the folders it restores.
* Fixed: Restoring a backup made under another database table prefix onto the same site stops before it changes anything, and says why.
* Fixed: When a full-site restore fails while it switches your site over, your Brawnbase dashboard says why.
* Fixed: A full-site restore whose backup can no longer be downloaded (the site was disconnected, or the backup was removed while it ran) now stops and says so, instead of waiting forever and holding back your backups.
* Fixed: The Backup tab shows how a full-site restore ended as soon as it ends, and keeps it even if the host stops the request that finished it.
* Fixed: Your Asset Library hears when a post stops showing a file you imported from the Media Library.
* Fixed: Security improvements.
* Fixed: Smaller fixes to backups, restores and the connection.

= 1.6.0 =
* Changed: The free plan now keeps a site's latest backup only while the site stays in touch with Brawnbase. After 14 days or more without the site connecting, that backup is deleted, with an email 7 days and again 1 day ahead. *How long does the free plan keep a backup?* explains it.
* New: Update a vulnerable plugin from the Security tab. Brawnbase backs up your site first and WordPress installs the update. If an active plugin's update stops your home page or wp-admin loading, the old version is restored. If it cannot be, the Security tab says so and offers the backup.
* New: Turn on WordPress's auto-updates for a vulnerable plugin from the same row, and see pictures of your public page taken around an update.
* New: A copied or re-addressed site, such as a staging copy, pauses until an administrator says whether the site moved or is a copy, so a copy does not act as your live site.
* New: View changes shows a changed file beside WordPress.org's official copy.
* New: Filter your backup history by full or incremental, open a backup's details, and see which backups are locked. Paid plans can lock a backup so it is not removed as old.
* New: Delete the copies of your previous files that a restore kept, from the Backup tab.
* New: A warning before you restore, from your backup history, a backup whose files did not pass Brawnbase's completeness check.
* New: Hotlink protection for the Image CDN refuses most attempts by other websites to embed your images.
* New: Once your site is connected, the Brawnbase entry in the WordPress admin menu lists each tab and Get help, and shows how many security issues are open.
* Improved: A full-site restore restores every plugin and theme from the backup's own files, premium, custom and changed ones included, and no longer downloads any from WordPress.org. It sets your site's copy of each aside first, and restores it if the restore cannot finish. Moving to a new host brings your premium and custom plugins and themes with the site.
* Improved: The Backup, Asset Library, Security, Roadmap and Settings tabs are redesigned.
* Improved: Where it can, a full-site restore keeps the files that already match the backup and downloads only the rest.
* Improved: An incomplete backup says why in a few words, and an incomplete or failed one has a Why? button for the full reason.
* Improved: Backup times are shown in your site's time zone and date format.
* Improved: Backups store most images, videos, zip files and PDFs as they are, which is less work for your server.
* Improved: Backups record where each database table is, so you can download chosen tables from your Brawnbase dashboard.
* Improved: Far fewer background requests: Brawnbase tells your site how soon to check in again, once a day when nothing is going on.
* Improved: WordPress's own files are checked again shortly after WordPress updates or re-installs them.
* Improved: Your Brawnbase dashboard now shows when renewing the site's connection fails, or when Brawnbase refuses its report of the library files it uses.
* Improved: If Brawnbase changes the key it signs its requests with, your site fetches the new key straight away instead of refusing those requests until its daily check.
* Fixed: An incremental backup is compared only with the backup it builds on, so a file cannot be left out between them.
* Fixed: Translated sites no longer see WordPress's language files listed as changed files.
* Fixed: The Brawnbase Library tab no longer shows in some image pickers where choosing from it did nothing, such as some in WooCommerce and Advanced Custom Fields' image, file and gallery fields.
* Fixed: Site Health no longer suggests deleting a folder that an unfinished restore still needs.
* Fixed: A full-site restore restores a theme or plugins folder kept inside your uploads folder one theme or plugin at a time, never the whole folder, and leaves a must-use plugins folder there as your site has it.
* Fixed: Smaller fixes to backups, restores and the connection.

= 1.5.1 =
* Changed: **Restore full site** is now the one way to restore a backup, content included. The separate content restore (the **Restore** button) and the **Default restore scope** setting, which had no effect, are removed.
* Fixed: When a full-site restore is interrupted while it switches your site over, finishing it no longer makes WordPress log a notice that translations were loaded too early.
* Fixed: When a full-site restore is interrupted while it installs a plugin or theme your site did not have, and then restores your site's own files, its result names what may be left incomplete, so you can delete it.
* Fixed: A full-site restore's confirmation lists the files and folders on your site it keeps, each once and on its own line, instead of every kind of file backups leave out, most of which your site may not have.
* Fixed: Your Asset Library is told when a post or page starts or stops showing one of its files, even when WordPress loses the scheduled task that reports it.
* Fixed: After you reactivate, reinstall or reconnect the plugin, your Asset Library catches up on which of its files your site shows, including posts edited or deleted while the plugin was off.
* Fixed: After a full-site restore, your Asset Library lists the files your restored posts and pages show as used on your site.
* Fixed: While your site is not connected to Brawnbase, the plugin no longer adds errors to WordPress's debug log every five minutes.

= 1.5.0 =
* Improved: Backups and restores keep their working files in a protected brawnbase folder inside your uploads folder, instead of a folder at the top of wp-content. So a site that keeps its uploads folder in remote storage, not on its own server, can no longer be backed up or restored: each stops before changing anything, and says why.
* Improved: A full-site restore restores your database, your uploads, and each plugin and theme whose backed-up files match WordPress.org's copy of that version exactly, which it downloads from WordPress.org and installs with WordPress's own installer, the way a WordPress update does. Any other plugin or theme that differs from your site's, such as a premium, custom or changed one, stays as your site has it, and the result says why. Where your plugins folder is not wp-content's own, every plugin stays as your site has it. It leaves everything else in wp-content as your site has it, including must-use plugins, drop-ins, and any plugin or theme your backup does not hold. A restore that would leave your site without its theme stops before changing anything.
* Improved: While a full-site restore switches your site over, visitors see WordPress's own maintenance message. The restore now needs WordPress to be able to write its own folder, as a WordPress update does, and checks that before changing anything.
* Improved: The Security tab links a changed or missing WordPress file outside wp-content, or a file of a plugin from WordPress.org, to the WordPress screen that restores it: Re-install on the Updates screen, or the plugin's update or a fresh copy from WordPress.org. Clean-file restore, which replaced those files itself, is removed, along with its fixes waiting to be applied and the undo of earlier ones.
* Improved: Security improvements.
* Improved: The plugin's screens use WordPress's own font.
* Improved: After a move to a new host, the restore no longer deletes Divi's saved page styles. Its result says where in Divi to clear them.
* Fixed: Before you connect, the plugin no longer asks WordPress.org for your WordPress version's checksums, and once connected it asks once a day even while Brawnbase cannot be reached.
* Fixed: A content restore now restores a missing audio or video file.
* Fixed: Smaller fixes to restores.

= 1.3.1 =
* Content backups capture the page set as your site's Privacy Policy again, including the draft WordPress creates when it is installed. Content backups made with 1.3.0 do not include it, so take a new backup after updating.

= 1.3.0 =
* A content restore asked for from your Brawnbase dashboard now waits on the Backup tab, and a file fix on the Security tab, until an administrator applies it there. Nothing on your site changes before then.
* A restore moves only while an administrator has the Backup tab open, or on WordPress's scheduled tasks. Brawnbase's servers no longer move it along, and the plugin fetches a content restore itself.
* Before a full-site restore, the plugin compares the backup with the record your site keeps of the backups it uploads. It refuses a backup that does not match that record, and asks you to confirm one it has no record of, such as a backup taken before this version or on another site.
* Backups and restores keep their working files in a protected folder inside wp-content. A full-site restore interrupted while it moves files carries on from where it stopped, and one that cannot move a file restores what it moved. If even that fails, restores stay off until it is resolved, and Site Health lists the folder holding your previous files. Site Health also lists any copy of your previous files a restore kept.
* A full-site restore that restores files now needs a host that lets WordPress write its own files directly, as most hosts do, and refuses a folder in wp-content that it finds on another disk. It checks both before changing anything, and says why it stopped.
* Clean-file restore fixes a core or plugin file only with WordPress.org's own copy of it, and refuses when it cannot download one.
* The page visitors see while a restore replaces your database now uses WordPress's own page layout.
* Security improvements.
* Smaller fixes and improvements.

= 1.2.1 =
* A clearer plugin description and FAQ, including how to move a site to a new host when your account has no room for another site.

= 1.2.0 =
* Backups and restores no longer wait on WP-Cron between steps. Back up now and Restore full site start straight away and keep going until the work is done.
* While a backup or restore runs, the Backup tab shows each step with its progress and the time so far, and it picks up a backup or restore started elsewhere, such as from your Brawnbase dashboard.
* You can follow a full-site restore to the end, even when it signs you out, and the restored site stays connected to Brawnbase.
* Storage past your plan's allowance can now be billed by what you use, and the Backup tab links to it.
* The Image CDN card says when your account is near or over this month's image traffic limit, and when the limit resets. Images keep loading from your own server past it.
* Security improvements.
* Smaller fixes and improvements.

= 1.1.0 =
* The Brawnbase tab in the media modal and the plugin's screens now call your files the Asset Library.
* Clearer wording on the Settings tab's backup checklist and the security counts.
* A refreshed Brawnbase icon in the admin menu.

= 1.0.0 =
* Initial release: automatic scheduled backups, one-click restore, portability reporting, a Brawnbase tab in the media modal, and the Brawnbase settings page.

== Upgrade Notice ==

= 1.6.1 =
Full-site restore now restores everything in wp-content, and backups keep going on sites without a server cron. Also security improvements.

= 1.6.0 =
Restore premium and custom plugins and themes from your backup, update a vulnerable plugin with a backup first, and pause copied sites until you say whether they moved. Also redesigned screens.

= 1.5.1 =
The content restore is removed, and one still waiting will not run. Use Restore full site, which restores your database, uploads, and plugins and themes that match WordPress.org.

= 1.5.0 =
Clean-file restore and its undo are removed: apply waiting fixes or undo applied ones first. Full-site restore replaces only your database, uploads, and plugins and themes that match WordPress.org, and needs a writable WordPress folder. Sites with remote-storage uploads cannot back up or restore.

= 1.3.1 =
Content backups capture your Privacy Policy page again. Backups made with 1.3.0 lack it: take a new one after updating.

= 1.3.0 =
Restores and file fixes asked for from your Brawnbase dashboard now wait for an administrator, and a restore moves only while the Backup tab is open or on scheduled tasks. Restoring files needs a host where WordPress writes its own files.

= 1.2.1 =
A clearer description and FAQ. Nothing changes in how backups and restores run.
