=== Symelo Backups and Migration ===
Contributors: symelo
Tags: backup, restore, migration, clone, cloud backup
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.19
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up files and database to the cloud, restore in one click even when the site is broken, and migrate to a new domain or server.

== Description ==

Symelo Backups and Migration keeps copies of your whole site somewhere safe and brings them back when you need them.

* **Manual and scheduled backups** of the database, plugins, themes, uploads, other wp-content folders and WordPress itself. Hourly to monthly schedules, each with its own destinations and retention.
* **Incremental backups**: after a full backup, later backups only store files that changed. A new full backup starts automatically every few days.
* **Destinations**: Google Drive, Dropbox, OneDrive / Microsoft 365, Amazon S3 and S3-compatible storage (Wasabi, DigitalOcean Spaces, Scaleway, MinIO), Cloudflare R2, Backblaze B2, Azure Blob Storage, SFTP, FTP/FTPS and email. Send each backup to several at once. The destination picker shows each provider's free storage (for example 10 GB free every month on Cloudflare R2 and Backblaze B2, 15 GB on Google Drive).
* **One-click restore** from the dashboard, of the whole site or only some parts. The restore runs inside WordPress from the plugin's own folder, with its own maintenance mode, and swaps in WordPress core files and the database only in its last step, so the site keeps running on its current ones until then.
* **Restore even when the site is broken**: a recovery file that you download and keep restores the files of a backup stored on this server (plugins, themes, uploads and WordPress itself) without WordPress. Once the site loads again, restore the database from the dashboard if it's needed too.
* **Before updates**: an automatic backup of the database and the plugin or theme being updated, before every plugin, theme and core update (also automatic updates).
* **Migration and cloning**: export a package and import it into another WordPress site with this plugin: pull it with a migration link, or upload it in the browser or by FTP. For a new server, install WordPress and this plugin there first. The new site keeps its own wp-config.php and security keys. URLs and paths are replaced automatically, including inside serialized data.
* **No size limits**: big packages are uploaded in small chunks, or copied to the import folder by FTP.
* **Encryption** of the database or of the whole backup with your password (XChaCha20-Poly1305, Argon2id).
* **Choose what to back up**: components, tables, excluded folders and file types, a maximum file size.
* **Retention rules**: keep a number of backups or a number of days, per schedule and on this server. Incremental chains are always kept complete.
* **Gentle on small servers**: all work runs in short steps in the background (no open browser tab needed), with a Gentle speed that pauses between steps.
* Email notifications when a backup fails, Site Health checks, WP-CLI commands and a REST API.

= Standard formats =

Backups are ordinary `.tar.gz` archives and a gzipped SQL file. An unencrypted backup can be opened with standard tools, without the plugin.

= Security =

* Backups are stored in a private folder with a random name, protected for Apache, LiteSpeed and IIS. Downloads go through WordPress after a permission check; the folder is never linked.
* Every backup has a manifest with SHA-256 checksums, signed with a key only this site knows. Restoring a backup from another site needs an explicit confirmation.
* Archives are extracted only inside the WordPress folder: absolute paths, `..` and symlinks are refused.
* wp-config.php and WordPress's security keys and salts are never part of a backup. A restore or import keeps the site's own keys.
* The plugin never puts a restore tool on the server and generates no code there: dashboard restores and imports run inside WordPress from the plugin's own folder, with WordPress's database connection and prepared queries. The recovery file is created when you download it; it restores files only and contains no database login.
* Passwords, keys and tokens for destinations are stored encrypted and never shown again. SFTP servers are pinned by their host key fingerprint. FTPS encrypts the connection but can't check the server's certificate (like WordPress's own FTP updates): use SFTP for a verified connection.
* Restore pages and the recovery file use long random keys checked in constant time, and lock out repeated wrong keys. A restore removes its working files when it's done; the recovery file deletes itself.

= For developers =

Filters: `symelo_backups_capability`, `symelo_backups_free_tiers`, `symelo_backups_pace`, `symelo_backups_dispatch_args`, `symelo_backups_notification`, `symelo_backups_http_timeout`, `symelo_backups_ftp_timeout`, `symelo_backups_sftp_timeout`, `symelo_backups_azure_version`, `symelo_backups_pull_request_args`, `symelo_backups_pull_allow_private_urls`, `symelo_backups_more_from_symelo`.

Actions: `symelo_backups_loaded`, `symelo_backups_register_destinations`, `symelo_backups_job_finished`, `symelo_backups_destination_saved`, `symelo_backups_destination_deleted`, `symelo_backups_destination_tested`, `symelo_backups_cleanup`.

Constants: `SYMELO_BACKUPS_KEY` (encryption key for stored secrets, at least 32 characters), `SYMELO_BACKUPS_SPEED` (fast, normal, gentle).

REST API (administrators): `/wp-json/symelo-backups/v1/` status, backups, backups/{id}, backups/{id}/files/{file} (download), jobs/current, jobs/{id}, jobs/{id}/cancel, run (starts due schedules, then one slice of work), restore, settings, destinations, destinations/{id} (DELETE), destinations/{id}/test, schedules, schedules/{id}, recovery (status, new key, turn off), recovery/file (downloads symelo-recovery.php), migration/export, migration/{id}/link, migration/imports, `DELETE migration/imports/{id}`, migration/pull, migration/import, migration/domain (the domain change after a migration: GET, POST for a dry run or the change, DELETE to keep the domain), self-test. The `oauth` route in the same namespace is the sign-in callback for Google Drive, Dropbox and OneDrive: it is public because the provider redirects there, and only forwards to wp-admin, where the logged-in administrator and the single-use sign-in state are checked.

WP-CLI: `wp symelo-backups backup|list|restore|run|schedules|destinations|self-test`. `wp symelo-backups run` starts the scheduled backups that are due and then works on queued jobs, so a system cron job running it every five minutes can replace WP-Cron. Without WP-CLI, a system cron job that requests the site's `wp-cron.php` does the same.

= Updates and user guide =

New versions, the changelog and the user guide are on the plugin's page: https://symelo.com/wordpress/plugins/symelo-backups-and-migration

New versions come from WordPress.org, through Dashboard → Updates and WordPress's automatic updates, whether you installed the plugin from WordPress.org or from symelo.com.

== External services ==

The plugin works without any external service: every backup is made and kept on your own server first. It connects to an outside service only after you add that service as a destination (Backups → Destinations), and then only to store, list, download and delete your backups there, or to sign in to it. Nothing is sent before you set up a destination, and nothing about your site is sent to Symelo LTD: the plugin has no tracking, statistics or license checks. Links to providers' pricing pages and to symelo.com are ordinary links that load nothing until you click them.

What every destination receives: the backup files (encrypted when you turn on encryption), their file names (the backup ID, for example `20261012-191500-full-a1b2c3.files.1.tar.gz`) and a small description of each backup that is never encrypted (`manifest.json`: date, type, components, table names and row counts, file sizes and checksums, and your site's name, address, folder on the server, table prefix and WordPress, PHP and database versions). Backups are stored in a folder named after your site's address (for example `SymeloBackups/example.com/`), and requests to S3-compatible storage, Cloudflare R2, Backblaze B2 and Azure name your site's address in their user agent. A backup contains your whole site, including your database, so choose providers you trust, and turn on encryption if they shouldn't be able to read it.

= Google Drive (Google) =

Stores backups in your Google Drive, using a Google Cloud app that you create. Used only when you add a Google Drive destination.

* When you click Connect, your browser goes to Google's sign-in page (accounts.google.com) with your app's client ID and this site's sign-in address. The site then sends your client ID, client secret (if you entered one) and the sign-in code to oauth2.googleapis.com and receives access tokens, which it refreshes there when needed. Disconnecting revokes the token at oauth2.googleapis.com.
* Backups are uploaded, listed, downloaded and deleted through the Google Drive API (www.googleapis.com) with the access token. The plugin reads your account's name and email address to show which account is connected.
* Google Terms of Service: https://policies.google.com/terms
* Google APIs Terms of Service: https://developers.google.com/terms
* Google Privacy Policy: https://policies.google.com/privacy

= Dropbox =

Stores backups in your Dropbox, using a Dropbox app that you create. Used only when you add a Dropbox destination.

* When you click Connect, your browser goes to Dropbox's sign-in page (www.dropbox.com) with your app key and this site's sign-in address. The site then sends your app key, app secret (if you entered one) and the sign-in code to api.dropboxapi.com and receives access tokens, which it refreshes there when needed. Disconnecting revokes the token at api.dropboxapi.com.
* Backups are uploaded, listed, downloaded and deleted through api.dropboxapi.com and content.dropboxapi.com with the access token. The plugin reads your account's email address to show which account is connected.
* Dropbox Terms of Service: https://www.dropbox.com/terms
* Dropbox Privacy Policy: https://www.dropbox.com/privacy

= OneDrive and Microsoft 365 (Microsoft) =

Stores backups in your OneDrive, using a Microsoft Entra app that you create. Used only when you add a OneDrive destination.

* When you click Connect, your browser goes to the Microsoft identity platform (login.microsoftonline.com) with your app's client ID and this site's sign-in address. The site then sends your client ID, client secret (if you entered one) and the sign-in code to login.microsoftonline.com and receives access tokens, which it refreshes there when needed.
* Backups are uploaded, listed, downloaded and deleted through Microsoft Graph (graph.microsoft.com) with the access token. The plugin reads your account's name and email address to show which account is connected.
* Microsoft Services Agreement (personal accounts): https://www.microsoft.com/servicesagreement
* Microsoft Product Terms (work and school accounts): https://www.microsoft.com/licensing/terms/
* Microsoft APIs Terms of Use: https://learn.microsoft.com/en-us/legal/microsoft-apis/terms-of-use
* Microsoft Privacy Statement: https://privacy.microsoft.com/privacystatement

= Amazon S3 (Amazon Web Services) =

Stores backups in your Amazon S3 bucket. Used only when you add an Amazon S3 destination.

* Backups are uploaded, listed, downloaded and deleted at your bucket's endpoint (s3.{region}.amazonaws.com). Requests carry your access key ID and are signed with your secret access key; the secret key itself is never sent.
* AWS Customer Agreement: https://aws.amazon.com/agreement/
* AWS Service Terms: https://aws.amazon.com/service-terms/
* AWS Privacy Notice: https://aws.amazon.com/privacy/

= Cloudflare R2 (Cloudflare) =

Stores backups in your Cloudflare R2 bucket. Used only when you add a Cloudflare R2 destination.

* Backups are uploaded, listed, downloaded and deleted at your account's R2 endpoint ({account ID}.r2.cloudflarestorage.com, or {account ID}.eu.r2.cloudflarestorage.com for the EU jurisdiction). Requests carry your R2 access key ID and are signed with your secret access key; the secret key itself is never sent.
* Cloudflare Self-Serve Subscription Agreement: https://www.cloudflare.com/terms/
* Cloudflare Privacy Policy: https://www.cloudflare.com/privacypolicy/

= Backblaze B2 (Backblaze) =

Stores backups in your Backblaze B2 bucket. Used only when you add a Backblaze B2 destination.

* Backups are uploaded, listed, downloaded and deleted at your bucket's endpoint (s3.{region}.backblazeb2.com). Requests carry your application key ID and are signed with your application key; the key itself is never sent.
* Backblaze Terms of Service: https://www.backblaze.com/company/policy/terms-of-service
* Backblaze Privacy Policy: https://www.backblaze.com/company/policy/privacy

= Azure Blob Storage (Microsoft) =

Stores backups in a container of your Azure storage account. Used only when you add an Azure Blob Storage destination.

* Backups are uploaded, listed, downloaded and deleted at your storage account's endpoint ({account}.blob.core.windows.net, or the Azure China or US Government cloud endpoint you choose). Requests are signed with your account key (the key itself is never sent) or carry the SAS token you entered.
* Microsoft Azure legal information and terms: https://azure.microsoft.com/support/legal/
* Microsoft Product Terms: https://www.microsoft.com/licensing/terms/
* Microsoft Privacy Statement: https://privacy.microsoft.com/privacystatement

= Wasabi, DigitalOcean Spaces and Scaleway =

These are presets of the "Amazon S3 and S3-compatible" destination. Each stores backups in your bucket at that provider and is used only when you add an S3 destination with that provider. Backups are uploaded, listed, downloaded and deleted at the bucket's endpoint; requests carry your access key ID and are signed with your secret key, which is never sent.

* Wasabi (s3.{region}.wasabisys.com). Customer Agreement and terms: https://wasabi.com/legal. Privacy Policy: https://wasabi.com/legal/privacy-policy
* DigitalOcean Spaces ({region}.digitaloceanspaces.com). Terms of Service: https://www.digitalocean.com/legal/terms-of-service-agreement. Privacy Policy: https://www.digitalocean.com/legal/privacy-policy
* Scaleway Object Storage (s3.{region}.scw.cloud). General Terms of Services and contracts: https://www.scaleway.com/en/contracts/. Privacy Policy: https://www.scaleway.com/en/privacy-policy/

= Your own servers: MinIO or another S3-compatible endpoint, SFTP and FTP =

These destinations connect only to the address you enter, typically your own server or your hosting provider's. They receive the backup files and their names, and the login details you entered: for S3-compatible endpoints the access key ID and signed requests, for SFTP the user name and the password or a signature made with your SSH key (the key itself is never sent), for FTP the user name and password (sent in plain text unless you choose FTPS). The terms and privacy policy of whoever runs that server apply.

= Email =

The Email destination sends each backup file as an attachment, and notifications report failed (or, if you choose, successful) backups. Both go to the addresses you enter, with your site's name in the subject and a link to the plugin's screen in the text. They are sent with WordPress's `wp_mail()`, so whatever sends your site's email delivers them: your host's mail server, or an SMTP or email service you set up with another plugin. Its terms and privacy policy apply.

= Migration links (your other site) =

When you import a package with a migration link (Backups → Migration), this site first asks the old site whose address is in the link whether it accepts the link, then downloads the package files directly from it, with signed requests that expire with the link. The request names this site's address in WordPress's standard user agent. Only your two sites are involved; the package contains the old site's database and files, never its wp-config.php or its security keys.

= Requests to your own site =

To work in the background, the site sends short requests to itself (`wp-admin/admin-ajax.php`, authenticated with a random per-site token) and uses WP-Cron. Site Health requests a test file from the backup folder. These requests never leave your server.

== Installation ==

1. In wp-admin, go to Plugins → Add New Plugin and search for "Symelo Backups and Migration". Click Install Now, then Activate. (Or upload the plugin's .zip file under Plugins → Add New Plugin → Upload Plugin, or copy the `symelo-backups-and-migration` folder to `wp-content/plugins/` by FTP and activate it on the Plugins screen.)
2. Go to Backups and click Back up now for your first backup. It runs in the background, so you can close the page.
3. On the Destinations tab, add a cloud storage service or another server, so a copy of every backup is kept away from this server.
4. On the Schedules tab, set up automatic backups with their destinations and retention.
5. On the Recovery tab, set up a recovery file: save its address and key in your password manager, and download `symelo-recovery.php` and keep it with your other important files. It restores the files of a backup even when WordPress no longer loads.

Requirements: WordPress 6.4 or newer, PHP 7.4 or newer with the zlib extension, and write access to `wp-content/uploads` (where backups are stored). The sodium extension is recommended for encrypted backups; SimpleXML is needed for S3-compatible storage, Backblaze B2 and Azure, and PHP's ftp extension for FTP (built with OpenSSL for FTPS). Migration packages are encrypted with their package key, which any WordPress site can open (with PHP's sodium extension or WordPress's own sodium_compat). To move a site to a new server, install WordPress and this plugin there first. On multisite, activate the plugin network-wide or on the main site.

The full user guide is on the plugin's Guide tab.

== Frequently Asked Questions ==

= Do I need to keep the page open while a backup runs? =

No. Backups run in the background in short steps. If your server blocks requests to itself and WP-Cron is off, run `wp symelo-backups run` from a system cron job.

= My site is broken. How do I restore? =

Upload the recovery file you downloaded from Backups → Recovery (`symelo-recovery.php`) to the site's main folder, where wp-config.php is, and open the recovery address with its key that you saved. It works without WordPress, restores the files of any backup stored on this server (plugins, themes, uploads and WordPress itself), and deletes itself when it's done. When the site loads again, log in and restore the database on the Backups screen if it's needed too. Without a recovery file, install a fresh WordPress and this plugin, then restore a backup from your destinations, or import a migration package.

= How do I move my site to a new domain or server? =

Install WordPress (the same version or newer) and this plugin on the new server. On the old site, go to Backups → Migration → Create migration package. On the new site, pull the package with its migration link, or upload its files in the browser or by FTP, then import it. URLs are replaced automatically, and you log in with your old username and password.

= I imported my site at a temporary address. How do I switch it to the real domain? =

When the copy works, point the domain to the new server (DNS and HTTPS at your host), then click Change domain in the notice "This site was migrated from …" (or Backups → Migration → Switch to the final domain). A dry run shows what changes, you can back up the database with one click, and the change replaces every form of the address, including in serialized data. Afterwards you log in at the new address. If the temporary address is the final one, click Keep this domain.

= What happens if I lose the encryption password? =

Encrypted backups can't be restored without it. Nobody, including Symelo LTD, can recover it. Keep it in a password manager.

= Does the plugin send any data to Symelo LTD? =

No. Backups go only to the destinations you set up. See "External services" for what each destination receives.

= Are backups deleted when I uninstall the plugin? =

No. Backups on this server and at your destinations are never deleted automatically. Settings are only removed when "Also delete its data" is on. An unfinished restore and the recovery file's settings are always removed, so recovery files you downloaded stop working too.

== Screenshots ==

1. Backups: status, back up now, and every backup with restore, download and delete.
2. Destinations: cloud storage with the free storage each provider offers.
3. Schedules: automatic backups with their own destinations and retention.
4. Migration: export a package, or import one by upload, FTP or migration link.
5. Switch to the final domain after a migration: a dry run, a database backup, then the change.

== Changelog ==

= 1.0.19 =
* Changed: the plugin is now on WordPress.org, and updates come from there. Copies downloaded from symelo.com switch to WordPress.org's updates with this version; nothing else changes.

= 1.0.18 =
* Changed: moving a site to a new server now works through WordPress: install WordPress and this plugin there, then import the package with the migration link, by upload or by FTP. The standalone installer.php is gone, and the "installer key" is now called the package key.
* Changed: the recovery file restores files only (plugins, themes, uploads, WordPress itself and other files) and no longer contains the database login. Once the site loads again, restore the database on the Backups screen if it's needed too. Download your recovery file again after updating.
* Changed: FTPS connections use PHP's FTP extension, like WordPress's own FTP updates. They are encrypted, but the server's certificate can't be checked: use SFTP for a verified connection. The cURL extension is no longer needed.

= 1.0.17 =
* Changed: a restore never deletes files the backup left out. The option to remove plugins and themes now only removes whole plugins and themes installed after the backup was made. It needs a backup made with this version or later; restores of older backups keep everything.
* Fixed: a file that grew over the size limit between two incremental backups was recorded as deleted, so a restore removed it. Its last saved version is kept instead.

= 1.0.16 =
* Fixed: backups of a busy site could miss rows, or fail to restore, in tables whose key has more than one column. Make a new full backup after updating.
* Fixed: a full disk during a restore could leave a damaged file. The restore now stops there, and Try again repairs it.
* Fixed: incremental backups no longer record files as deleted when their folder was only unreadable, missing or behind a link.
* Fixed: uploads, plugins, themes and mu-plugins folders that are links to another folder are backed up.
* Fixed: after you change a destination's folder, bucket, server or account, the next backup there is a full one. Incremental backups check that the earlier ones are still there.
* Fixed: updating several plugins at once no longer removes the database backup made before the first one.
* Fixed: backups that a running backup or a prepared restore needs can't be deleted.
* Fixed: a scheduled backup whose destination was removed or can't be used reports a failed upload.
* Fixed: backups that couldn't be deleted at a destination stay in the list and are tried again, and canceling a backup removes the files it had uploaded.
* Fixed: the check that backups can't be downloaded from the web no longer mistakes redirects, login pages and server errors for protection.
* Fixed: dates in some plugins' tables no longer shift when the site moves to a server in another time zone.
* Fixed: on multisite, an interrupted restore could leave the network's plugins off.
* Fixed: a full disk no longer leaves a backup stuck as running, and a large S3 upload no longer fails when only the last answer got lost.
* Improved: the last page of a restore says when files couldn't be written, and the installer then keeps its package.
* Improved: works on servers with unusual SQL modes or table name rules, and pulling a site adapts to slow connections.
* Improved: a migration package you haven't imported yet is no longer deleted after a week.
* Added: a warning for database tables with triggers, which aren't backed up.

= 1.0.15 =
* Changed: files being restored are written to the restore's private, protected working folder under random names and moved into place when complete, instead of to temporary files next to them. The installer and the recovery file write wp-config.php, .maintenance and index.php the same way.
* Fixed: restoring over a symbolic link (for example a shared object-cache.php) replaces the link instead of writing into the file it points to.
* Fixed: temporary files of interrupted restore steps are removed when the files are restored, also when the installer keeps its working folder.
* Changed: downloads no longer turn off PHP's time limit for the whole request: each piece of a file being sent gets its own limit, so large downloads still finish.

= 1.0.14 =
* Changed: restores from the dashboard run inside WordPress, from the plugin's own folder, with the plugin's own maintenance mode. Nothing is copied into wp-content any more. WordPress core files, must-use plugins, drop-ins and the database are prepared on the side and swapped in only in the last step, so the site keeps running on its current ones until then. Maintenance mode ends by itself 15 minutes after the restore's last step.
* Changed: the recovery link is replaced by a recovery file. Set it up on the Recovery tab, save its address and key in your password manager, and download symelo-recovery.php. When the site is broken, upload it to the site's main folder and open it with its key; it deletes itself when it's done. The plugin never puts it on the server. Recovery links of earlier versions no longer work and are removed with this update.
* Security: wp-config.php is no longer part of backups or migration packages (the "Include wp-config.php" setting is gone). The installer writes a new wp-config.php with fresh security keys, including the multisite settings for a network. Settings you added to the old file by hand need to be added again on the new server.
* Security: backups no longer contain the security keys and salts WordPress keeps in the database, and a restore keeps the site's own keys, so passwords and sign-ins saved in the plugin stay readable.
* Security: installer.php is created when you download it and is never stored on the server. Its working folder has a random name.
* Improved: the restore's server check no longer writes test files to check that folders are writable.

= 1.0.13 =
* Security: the copy of wp-config.php in backups and migration packages leaves out the security keys and salts, the database password and SYMELO_BACKUPS_KEY. The installer writes new keys and salts on the new server. "Include wp-config.php" is now off by default for regular backups.
* New: sites that keep wp-content, plugins or uploads outside the WordPress folder (Bedrock-style layouts) get those folders in their backups too. Such files are restored into the same layout.
* Improved: the installer only accepts database names and users made of letters, numbers and _ $ . - @.

= 1.0.12 =
* Improved: the restore and migration pages no longer open their own output buffer; PHP notices are kept out of their answers in another way.

= 1.0.11 =
* Improved: the PHP version notice only appears on the Plugins screen and can be dismissed.
* Improved: the plugin's links point to its new page on symelo.com.

= 1.0.10 =
* Changed: the warning about a failed backup and the notice after a migration no longer appear on the Dashboard; the Plugins screen still shows them. The failed-backup warning can be dismissed until another backup fails.
* Improved: ready for PHP 8.6, without deprecation notices.

= 1.0.9 =
* New: incremental backups can be downloaded together with the earlier backups they build on, as one ZIP archive with a folder per backup ("Download all, with 3 earlier backups"), so you have everything needed to restore them elsewhere in one download. "Download this backup only" is still there.

= 1.0.8 =
* Security: when the web server ignores the protection files of the backups folder (nginx, for example), the plugin moves the folder out of the web root, next to the site's folder, so backups can't be downloaded even by someone who learns its name. It checks daily, and moves the folder when no backup or restore is running. Set SYMELO_BACKUPS_STORAGE_DIR in wp-config.php to choose the folder yourself.
* Security: a recovery link created by version 1.0.4 or older (its key was in the address, where server logs can keep it) is flagged on the Recovery tab and in Site Health, with a reminder to create a new one.

= 1.0.7 =
* Fixed: after a WordPress maintenance release (such as 7.1.4), an update's "View details" no longer says the plugin hasn't been tested with your version of WordPress.

= 1.0.6 =
* Improved: more reliable updates.

= 1.0.5 =
* Security: migration packages are encrypted with their installer key by default, so package files found on a server are useless without it. The installer and migration links unlock them by themselves; for an uploaded package, enter the installer key as its password.
* Security: the installer writes a placeholder wp-config.php before it extracts any file, so WordPress's setup screen can't be used on a half-installed site, and it stops directory listings of its folder. Don't upload manifest.json next to installer.php: the installer has it built in.
* Security: wrong keys from others no longer lock the owner out of the restorer, the recovery link or the installer.
* Security: restore and recovery links carry their key after "#", so it never reaches server or CDN logs. Older links keep working.
* Security: with "Encrypt the database", the backup's copy of wp-config.php is encrypted too.
* Security: database imports only run the SET statements that database dumps contain.
* Security: FTPS checks the server's certificate, or a fingerprint saved with Test for servers with their own certificate.
* Security: SFTP no longer uses the ciphers that make the SSH library reconnect without checking the host key, and a site that pulls a package accepts only the bytes it asked for.
* Improved: the temporary installer.php isn't named .php on the server, Site Health keeps the backups folder name out of copied reports, and notification emails stay plain text when another plugin switches emails to HTML.
* Improved: the Support tab links to the plugin's page on symelo.com and the user guide, and the copy downloaded from symelo.com installs new versions through Dashboard → Updates (and automatic updates).

= 1.0.4 =
* Fixed: a domain change could stop half-way and leave the page at "Can't reach the site right now". Plugins that keep their own copy of the site address in their settings (SSL, security, caching, multilingual or "force domain" plugins) got the new address while the site still ran at the old one, and some of them then sent every request, including the change's own background steps, to the new address. The settings table is now changed in the last step, together with the site address, in one database transaction, so the site keeps answering at its old address until everything switches at once.
* Improved: the domain change finishes on the server even when the page loses contact. When it is done, the page says "The domain change is complete" with buttons to open the new admin and the site, and explains how to reach the site at its old address if the new domain doesn't point to this server yet. The page no longer leaves for the new address by itself. While it has lost contact, it shows an "Open the new admin" button. After you log in at the new address, the Migration tab shows the result and the log of the change.
* Fixed: after a dry run of the domain change, the page could stay at "Finished. Updating the page…" until it was reloaded by hand. It now shows the result by itself.

= 1.0.3 =
* Fixed: the restore screen could seem to stop for minutes at "Updating addresses in the database". The step now writes its changes in batches (one disk write per batch instead of one per row, much faster on slow disks), always pauses within its time limit, shows the table and the rows done, and logs every table it changed. While it waits for the server, the screen says "Still working…" and adds a line to the log every 30 seconds; it continues by itself when the browser paused the tab, and its log lines survive a reload of the page.
* Improved: tables without a primary key get their addresses updated too (by a unique index, or by value for tables up to 20,000 rows) instead of being skipped. Values that would become longer than their column are still skipped, and the log now names the table, the column and the row.
* New: after a migration, the Dashboard and the plugin's screens say where the site came from and offer to switch it to its final domain: a dry run that counts what changes, a one-click database backup, then the change itself (every form of the address, including serialized data, plus the site address settings), after which you log in at the new address. "Keep this domain" hides the notice for good.
* New: imported migration packages are deleted automatically 7 days after the import finished. The date is shown next to each package, with a "Delete now" button.
* Improved: the actions in every list (backups, schedules, destinations, packages) are consistent, aligned buttons; actions that delete something are red and ask first.

= 1.0.2 =
* Fixed: the restore screen could stay on "Loading…" forever, with an empty log. Services that rewrite pages (such as Cloudflare Rocket Loader or PageSpeed) changed its script so that the browser blocked it. The restore screen now opts out of such rewriting, and it explains what to do if its script still can't start.
* Improved: the restore screen shows the current step ("Step 3 of 6"), its progress, how long the restore has been running and when progress was last saved. Every request appears in the log, with its HTTP status and the server's answer when something fails. Requests that get no answer stop after a time limit with a clear message and a Try again button, and the screen always links to what to do if the restore can't continue.
* Improved: reopening the restore screen while a restore is running shows that restore and continues it; when the server is still busy with a step, the screen says so and waits.
* Improved: "Pull from another site" explains that it only downloads the package and that importing is a separate step, shows the download progress (file by file), and a downloaded or uploaded package now appears at the top of the Migration tab with what importing does and a "Review and import" button.

= 1.0.1 =
* Fixed: downloading the database, file parts and file index of a backup failed ("File wasn't available on site"); only the manifest could be downloaded.
* Fixed: "Pull from another site" refused real migration links (symelo-migrate:…). Spaces and line breaks from copying are ignored, and errors now say what is wrong: not a link, cut off, expired, wrong signature, or the other site can't be reached.
* New: "Download all" downloads every file of a backup as one ZIP archive (ZIP64 for archives over 4 GB). Every download can be resumed.
* New: clearer download buttons with each file's name and size.
* Improved: the migration link is shown as soon as a package is ready, also when you come back to the Migration tab later, and "Get link" next to each package shows a new link in place.

= 1.0.0 =
* Initial release.
