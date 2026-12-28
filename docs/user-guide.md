# Symelo Backups and Migration user guide

For Symelo Backups and Migration version 1.0.18.

This guide explains how to back up your site, keep copies in the cloud, restore a backup (even when the site no longer loads), and move a site to a new domain or server. It covers what every option does and how to fix problems yourself. The last section, "For developers", covers wp-config.php constants, hooks, WP-CLI commands, the REST API and the backup file formats.

New versions, the changelog and the latest copy of this guide are on the plugin's page: [symelo.com/wordpress/plugins/symelo-backups-and-migration](https://symelo.com/wordpress/plugins/symelo-backups-and-migration). The copy downloaded from there offers new versions in **Dashboard → Updates** by itself (from a signed update feed). Need help? Write to office@symelo.com.

## Contents

1. [What it does](#what-it-does)
2. [Key terms](#key-terms)
3. [Requirements](#requirements)
4. [Quick start](#quick-start)
5. [Where to find everything](#where-to-find-everything)
6. [Backups tab](#backups-tab)
7. [Schedules tab](#schedules-tab)
8. [Destinations tab](#destinations-tab)
9. [Migration tab](#migration-tab)
10. [Recovery tab](#recovery-tab)
11. [Settings tab](#settings-tab)
12. [Support tab](#support-tab)
13. [Notices, emails and Site Health](#notices-emails-and-site-health)
14. [Setting up each destination](#setting-up-each-destination)
15. [Restoring](#restoring)
16. [Migrating and cloning](#migrating-and-cloning)
17. [Backups before updates](#backups-before-updates)
18. [Encryption](#encryption)
19. [Retention and disk space](#retention-and-disk-space)
20. [How-to recipes](#how-to-recipes)
21. [Troubleshooting](#troubleshooting)
22. [Privacy and security](#privacy-and-security)
23. [Deactivating and uninstalling](#deactivating-and-uninstalling)
24. [For developers](#for-developers)

---

## What it does

Symelo Backups and Migration keeps copies of your whole site somewhere safe and brings them back when you need them.

- **Backs up** your database, plugins, themes, media uploads, the rest of wp-content and, if you want, WordPress itself. You start backups yourself or let **schedules** make them, from every hour to once a month.
- Makes **incremental backups**: after a full backup, later backups only store the files that changed. A new full backup starts automatically every few days.
- **Copies backups to destinations**: Google Drive, Dropbox, OneDrive / Microsoft 365, Amazon S3 and S3-compatible storage (Wasabi, DigitalOcean Spaces, Scaleway, MinIO), Cloudflare R2, Backblaze B2, Microsoft Azure Blob Storage, SFTP, FTP/FTPS and email. One backup can go to several destinations.
- **Restores** a backup from the dashboard, the whole site or only some parts.
- **Restores files even when the site is broken**, with a **recovery file** that you download and keep, and that works without WordPress. Once the site loads again, you restore the database from the dashboard if it's needed too.
- **Backs up before updates**: the database and the plugin or theme being updated (or WordPress itself) are saved right before every update, automatic updates included.
- **Moves and clones sites**: a **migration package** goes into another WordPress site with this plugin, pulled there with a **migration link** or uploaded. For a new server, you install WordPress and this plugin there first. Addresses are replaced automatically, also inside serialized data.
- **Encrypts** the database or the whole backup with your password.
- **Removes old backups** by rules you choose, without ever breaking an incremental chain.
- Emails you when a backup fails, adds **Site Health** checks, and has **WP-CLI** commands and a **REST API**.

All work runs in the background in short steps. You can close the page while a backup runs. The only exception is the restore itself: keep the restore page open until it says it's done.

Backups are ordinary `.tar.gz` archives and a gzipped SQL file. An unencrypted backup can be opened with standard tools, without the plugin.

## Key terms

| Term | Meaning |
|---|---|
| **Backup** | A copy of your site at one moment: a folder with a description (`manifest.json`), the database file, one or more file archives and a file list. |
| **Component** | A part of the site you can back up and restore on its own: **Database**, **Plugins**, **Themes**, **Media uploads**, **Other content** and **WordPress core**. |
| **Full backup** | Contains every selected file. It can be restored on its own. |
| **Incremental backup** | Contains only the files that are new or changed since the backup before it. The database is always saved in full. It needs the backups it builds on. |
| **Chain** | A full backup and the incremental backups built on it. Restoring an incremental backup uses the whole chain automatically. |
| **This server** | The private backup folder on your web server, `wp-content/uploads/symelo-backups-…` (the end of the name is random), or a folder outside the web root when the plugin moved it there (see [Privacy and security](#privacy-and-security)). Every backup is made here first. |
| **Destination** | Another place that keeps copies of your backups, for example Google Drive or an S3 bucket. If the server fails or is hacked, the copies there are still safe. |
| **Job** | A task that runs in the background: a backup, preparing a restore, downloading or deleting a backup. Jobs run one at a time; others wait in line. |
| **Migration package** | A full backup made for moving a site: every component, WordPress core included. It comes with a migration link, and you import it into another WordPress site that has this plugin. Like every backup, it doesn't contain wp-config.php: the new site keeps its own. |
| **Package key** | A 24-character password shown once when you create a migration package. The package is encrypted with it (by default), so its files are useless without it. You enter it when you import downloaded package files; the migration link doesn't need it. |
| **Migration link** | A long code starting with `symelo-migrate:` that lets another site download a migration package directly, server to server. It works for 48 hours. |
| **Recovery file** | `symelo-recovery.php`, a file you download from the Recovery tab and keep, with its secret key. When the site is broken, you upload it to the site's main folder and open it: it restores the files of a backup stored on this server without WordPress (not the database). The plugin never puts it on the server. |
| **Restorer** | The restore tool. A restore from the dashboard runs inside WordPress, from the plugin's own folder, early while WordPress starts. The recovery file contains a standalone copy that restores files without WordPress. |
| **Encryption** | Optional protection of backups with your password, applied before they leave the server. Without the password, encrypted backups can't be restored by anyone. |
| **Retention** | The rules for how many old backups are kept, on this server and at destinations. |
| **From another site** | A backup whose signature this site can't check: it was made by another site, or changed afterwards, or this site's security keys changed since. Restoring it needs your confirmation. |

## Requirements

- WordPress 6.4 or newer.
- PHP 7.4 or newer. On older PHP the plugin stays inactive and shows: "Symelo Backups and Migration needs PHP 7.4 or newer. This site runs PHP …, so the plugin is inactive."
- PHP extensions:
  - **zlib**: needed for every backup and restore (compression).
  - **sodium**: strongly recommended. Encrypted backups use Argon2id to turn your password into a key, and only the sodium extension has it. Without it, the plugin falls back to WordPress's built-in sodium_compat library and PBKDF2. A backup encrypted on a server with sodium can only be decrypted on a server with sodium.
  - **SimpleXML**: needed for Amazon S3 and compatible storage, Backblaze B2 and Azure.
  - **ftp**: needed for the FTP / FTPS destination; FTPS, its encrypted mode, also needs it built with OpenSSL (almost every host has both).
  - SFTP works without extensions (the plugin brings its own SFTP library). On PHP 7 it needs the setting `mbstring.func_overload` to be off.
- Write permission for the web server on `wp-content/uploads` (backups and a restore's working files are stored there). A restore also needs write permission on the folders it restores.
- Disk space: the plugin won't start a backup with less than 50 MB free. Plan for roughly the compressed size of your site per full backup on this server, plus room to restore. See [Retention and disk space](#retention-and-disk-space).
- Background work: the site sends short requests to itself, with WP-Cron as a fallback. If your host blocks both, run a system cron job (see [Run backups from a system cron job](#run-backups-from-a-system-cron-job)).

Only administrators can see and use the plugin (the `manage_options` capability). Developers can change this; see [For developers](#for-developers).

**Multisite:** backups cover the whole network: the tables and files of every site. The plugin's screen is in the main site's dashboard and is only available to super admins. Activate the plugin network-wide or on the main site.

---

## Quick start

This gets you from installation to an automatic, offsite backup with a recovery file.

### 1. Install and activate

1. In wp-admin, go to **Plugins → Add New Plugin** and search for "Symelo Backups and Migration".
2. Click **Install Now**, then **Activate**.

To install from a .zip file instead, click **Upload Plugin** on the same screen, choose the file, click **Install Now**, then **Activate**.

A new **Backups** menu appears in the admin sidebar. The plugin creates its private backup folder and schedules its daily maintenance. Nothing is backed up yet.

### 2. Make your first backup

1. Go to **Backups**. The **Backups** tab opens and says "No backups yet. Make your first one below: it runs in the background and takes a few minutes."
2. In the **Back up now** card, leave the defaults: everything except **WordPress core**, type **Automatic (recommended)**.
3. Click **Back up now**.

You see "Backup started. It runs in the background, so you can close this page." and a progress bar. When it's done, the page says "The backup is finished." and the backup appears in the **Backups** list, stored at **This server**.

### 3. Add a destination

A backup that only lives on your server is lost if the server fails.

1. Click the **Destinations** tab. Because there's no destination yet, the **Add a destination** picker is open.
2. Click a service, for example **Amazon S3 and S3-compatible**, and fill in its settings. See [Setting up each destination](#setting-up-each-destination) for where to find each value.
3. Click **Save destination**. The plugin tests it right away: "Destination saved and tested: backups can be stored there."

For **Google Drive**, **Dropbox** and **OneDrive / Microsoft 365** you first create your own app with the provider. After saving, click **Connect …** and sign in.

### 4. Set up a schedule

1. Click the **Schedules** tab. The **New schedule** form is open.
2. The defaults make a good start: **Every day** at **03:00**, **Incremental (recommended)** with a **Full backup every** 7 days, your usual components, this server only (tick your destinations), and **Keep the newest** 7 backups.
3. Click **Add schedule**.

### 5. Set up the recovery file

1. Click the **Recovery** tab and **Set up a recovery file**.
2. Copy the **Recovery address and key** into your password manager now. It is shown only once.
3. Click **Download symelo-recovery.php** and keep the file with your other important files (not on this server).

If a bad update ever leaves you with a white screen, upload the file to the site's main folder, open the recovery address with its key, and restore the files of the newest backup from before the problem. Then log in and restore the database on the **Backups** tab if the site needs it too.

### 6. Optional, but recommended

- **Settings → Encryption**: set a password and choose **Encrypt everything**, especially when backups go to a cloud provider. See [Encryption](#encryption).
- **Settings → Notifications**: check the **Send to** address. Failure emails are on by default.

---

## Where to find everything

**Backups** in the admin sidebar opens one screen with seven tabs. They switch instantly without reloading.

| Tab | What it's for |
|---|---|
| **Backups** | Status, **Back up now**, the list of backups (restore, download, delete), recent activity and logs. |
| **Schedules** | Automatic backups: how often, what, where to, how many to keep. |
| **Destinations** | Where copies of your backups go: add, test, turn off and remove destinations. |
| **Migration** | Create a migration package; import a site from a package, an FTP upload or a migration link. |
| **Recovery** | The recovery file, which restores the files of a broken site. |
| **Settings** | What to back up, encryption, retention, notifications, backups before updates, speed and uninstall behaviour. |
| **Guide** | This user guide, inside the plugin, with a contents list and a search box ("Find in this guide"). |
| **Support** | Help links, a system information report and contact details. |

The Plugins screen has **Backups** and **Settings** links under the plugin.

When a job is running, its live progress is shown below the tab bar, whichever tab is open.

---

## Backups tab

### Status summary

The top card shows how your backups are doing:

- "Your last backup was **3 hours ago** (date)." Backups before updates and backups from another site don't count here.
- "The last backup failed: …" with a **View log** link, when the newest backup job failed.
- "No backups yet. Make your first one below: it runs in the background and takes a few minutes."

Below it:

- "Next scheduled backup: … (in 5 hours)." or "No schedule yet, so backups only happen when you start them." with a **Set up a schedule** link.
- "Backups are only kept on this server. If the server fails, they are lost with it." with an **Add a destination** link, when you have no destination.

The **Back up now** button jumps to the form. Four figures follow: **Last backup**, **Next scheduled**, **Backups** (with their total size) and **Destinations**.

### Back up now

| Setting | What it does | Default |
|---|---|---|
| **What to back up** | The components to include (table below). | As set in **Settings → What to back up** |
| **Where to keep it** | **This server** is always included: "Always. Needed for quick restores and the recovery file; old copies are removed as set under Settings → Retention." Tick the destinations that should get a copy too. Destinations that are turned off or can't run on this server are greyed out. | Every working destination ticked |
| **Type** | **Automatic (recommended)** or **Full** (see below). | Automatic |
| **Encrypt this backup** | Only shown when an encryption password is set. "Uses the password from Settings → Encryption." If encryption is **Off** in the settings, ticking it encrypts everything. | Ticked when encryption is on in the settings |
| **Note** | Optional, for example "Before the redesign". Shown in the list. | Empty |

| Component | Description in the plugin | Default |
|---|---|---|
| **Database** | Posts, pages, comments, users, orders and settings. | On |
| **Plugins** | Everything in wp-content/plugins. | On |
| **Themes** | Everything in wp-content/themes. | On |
| **Media uploads** | Images and files in wp-content/uploads. | On |
| **Other content** | The rest of wp-content, like must-use plugins and translations. | On |
| **WordPress core** | wp-admin, wp-includes and the files in the main folder. Usually not needed: WordPress can be reinstalled any time. | Off |

Good to know:

- Must-use plugins (`wp-content/mu-plugins`) belong to **Other content**: they are saved and restored with it, not with **Plugins**.
- Folders in the WordPress folder other than wp-admin, wp-includes and wp-content are never backed up.
- Symbolic links aren't backed up either; the job log lists them. The exception is a whole folder that is a link: when `wp-content/uploads`, `plugins`, `themes` or `mu-plugins` itself points to another folder, its files are backed up as usual. If that folder is missing, or also holds other parts of the site, the log says that it was not backed up.
- When a folder can't be read during an incremental backup, or a whole part of the site is suddenly missing or empty, its files from the previous backup are kept and the log has a warning, so a restore still brings them back.
- Database triggers aren't backed up (WordPress and most plugins don't use them). When a table has some, a warning names it: a restore replaces the table without them, so keep a copy of the triggers and create them again after a restore.
- wp-config.php is never backed up, not even in migration packages: it holds the database password and the security keys of your site. A restore or import keeps the current file of the site it runs on.
- The security keys and salts WordPress keeps in the database (when wp-config.php doesn't define them) are left out of the database backup too. A restore keeps the site's current ones.
- When wp-content, plugins or uploads are outside the WordPress folder (wp-config.php constants, Bedrock-style layouts), backups include them too, with paths relative to the folder that holds WordPress and them. Such files can only be restored into the same layout.

**Automatic or Full:**

- **Automatic (recommended)**: "Makes an incremental backup when a recent full one exists: only files that changed since the last backup are saved, which is much faster and smaller. Otherwise everything is saved. The database is always saved in full."
- **Full**: "Saves every file again. Takes longer, but doesn't depend on earlier backups."

With **Automatic**, the backup is incremental when all of this is true:

- an earlier backup you started yourself (not a scheduled one) has exactly the same file components;
- that backup's whole chain is complete at every destination you ticked (or on this server, when you ticked none);
- the files of that chain are still there: the plugin looks at each destination before it builds on them (Email can't be checked). If a destination can't be reached after three tries, a full backup is made;
- the chain's full backup is less than 7 days old, and the chain has fewer than 50 backups;
- if the earlier backup is encrypted with **Encrypt everything**, it was made with the current password.

Otherwise a full backup is made. A backup with only the database is always complete on its own; the list shows it as **Database**. A full backup without the database shows as **Files**.

Click **Back up now**. You see "Backup started. It runs in the background, so you can close this page." If another job is running: "Another job is running. This backup starts as soon as it is done."

A backup is refused right away when there's less than 50 MB of free disk space ("There is only … of free disk space on this server, which isn't enough to make a backup. Free up space or remove old backups first."), or when encryption is requested without a password ("Set a backup encryption password in Settings → Encryption first, or turn encryption off for this backup.").

### Progress

While a job runs, a card below the tab bar shows its title (for example **Backing up**), a status badge, a progress bar and what it's doing right now, for example "Backing up wp_posts (1,200 of 5,000 rows)" or "Uploading … to Google Drive". The note says "This runs in the background, so you can close this page."

- **Cancel** stops the job after asking "Cancel this job? Work done so far is discarded." An unfinished backup is removed; an upload that was in progress is stopped, and the files already uploaded are removed from the destination.
- **View log** opens the job's log.

While this screen is open, it also does a little of the work itself, so jobs keep moving even on hosts that block background requests.

A backup goes through these steps:

1. **Preparing the backup**: full or incremental is decided. For incremental backups, the earlier backups are checked at each destination.
2. For incremental backups: **Getting the file list of the previous backup** (downloaded from a destination if needed).
3. **Backing up the database**, table by table, then **Checking the database backup**: the dump is read back and must end with its completion marker.
4. **Looking for files**, and for incremental backups **Comparing with the previous backup** (by size and modification time).
5. **Archiving files** into one or more `.tar.gz` parts.
6. **Writing the file index** and **Calculating checksums**. The signed `manifest.json` is written last: its presence means the backup is complete.
7. **Uploading** each file to each destination, the manifest last.
8. **Removing old backups** as the retention rules say.

When the job is done, the page reloads and shows the result:

- "The backup is finished." with **View log**.
- "The backup is finished. There were 2 warnings." (yellow). Warnings don't stop a backup: a skipped unreadable file or folder, a symbolic link, a table with triggers, tight disk space, or "Uploading to … failed: … The backup is still kept on this server."
- "The backup failed: …" with the reason.
- "The backup was cancelled."

### The list of backups

The **Backups** card lists every backup on this server and at your destinations, newest first (the newest 200).

| Column | Meaning |
|---|---|
| **Date** | When it was made, and how long ago. A lock icon means **Encrypted**. Backups made by another site also show "From https://other-site.com". |
| **Type** | **Full**, **Incremental**, **Database**, **Files**, **Pre-update** or **Migration**. **Incomplete** (red) when files are missing. "Scheduled" under it when a schedule made it. |
| **Size** | The size of this backup's own files (not the chain). |
| **Contents** | The components in it. |
| **Stored at** | **This server** and the names of the destinations that have a complete copy. "Google Drive (incomplete copy)" (yellow): only some files are there, for example because deleting the backup there failed. |
| **Note** | Your note, or for example "Before updating the plugin Akismet". |

Actions:

| Action | When shown | What it does |
|---|---|---|
| **Restore** | The backup is complete on this server or at a destination that can send it back (every type except Email) | Opens the restore form. See [Restore from the dashboard](#restore-from-the-dashboard). |
| **Download** | The backup is on this server | Opens a panel. **Download all** gets every file of the backup in one ZIP archive (its size is on the button), named after the backup ID. Below it, one button per file with its name and size: **Manifest**, **Database**, **Files** (or **Files, part 1**, **part 2**…), **File index**. "To restore it elsewhere, download every file, including the manifest." See [Downloading backups](#downloading-backups). |
| **Copy to this server** | The backup is only at destinations that can send it back | "Copies the backup from its destination to this server, so you can download it. Restoring doesn't need this." Its download links appear when the copy is done. |
| A note instead of **Restore** | The backup is only stored by email | "Stored by email only: download the attachments and upload them on the Migration tab to restore." See [Email](#email). |
| **Delete** | The backup is stored somewhere | Opens a menu: **Delete it from:** with a checkbox per place, and **Delete backup**. Asks "Delete this backup from the selected places? This can't be undone." When this server also holds an unfinished copy of a backup that is complete at a destination, the menu has the extra checkbox **This server (unfinished copy)**. |
| **Log** | The job that made it is still known (jobs are kept for 30 days) | Opens that job's log. |

Deleting:

- Runs in the background: "The backup is being deleted in the background."
- A backup that newer incremental backups build on can't be deleted first: "1 newer incremental backup builds on this one and can't be restored without it. Delete it first."
- A backup that a running job is using, or that a running incremental backup builds on, can't be deleted: "This backup is being used by a running job. Try again when it has finished."
- When a destination can't delete a backup (it's offline, for example), the backup stays in the list as an incomplete copy there, and the plugin tries again once a day, up to 7 times. After that, delete it yourself with **Delete**, or click **Look for backups at destinations** to start the tries again.
- **Email** destinations can't delete emails. The backup disappears from the list for that destination, and the log says "Email can't delete files, so … stays there. Delete it there yourself if you need the space."

**Look for backups at destinations** (shown when you have destinations) opens a small panel. Click **Look for backups** in it to list this site's folder at every destination that is on and can list files (all except Email), and add the backups found there: "Looking for backups at your destinations…". Use it after restoring an older database or reinstalling the plugin.

By default it looks in the folder of this site's current address. To look in another folder, for example the one of this site's old address, fill in the optional **Site folder** ("After moving to a new address, enter the old one's folder, e.g. old-domain.com"). **Show the folders at my destinations** looks at your destinations and shows the other site folders with backups in them as buttons that fill in the field ("Folders of other sites: click one to use it.", or "No folders of other sites were found."). On big destinations this can take a while. See [After a domain change](#after-a-domain-change).

An incomplete backup on this server (one that stopped before its manifest was written) can't be restored. Click **Delete** next to it ("Delete this incomplete backup from this server? It can't be restored, and this can't be undone."), or leave it: unfinished backup folders are removed automatically after two days. A backup that a running job is still writing is never offered for deletion.

### Recent activity

The **Recent activity** card lists the last 12 jobs with **Started**, **Job** (**Backup**, **Restore**, **Import**, **Package download**, **Download**, **Delete**, **Cleanup**, **Destination check**, **Migration package**), **Status** (**Waiting to start**, **Running**, **Finished**, **Finished with warnings**, **Failed**, **Cancelled**), **Details** (the error, the progress, or "Took 3 mins" and the number of warnings) and a **View log** link.

While a prepared restore or import is waiting for you, its row says "Ready to restore. The link works until …" and has a **Continue to the restore** button. Only the administrator who started it sees the button, and only until the link expires (an hour after the backup was checked).

### Logs

**View log** opens the log in place, titled for example "Log: Backup, October 12, 2026 3:00 am". Each line has the time in UTC, a level and what happened. Passwords, keys and tokens are never written to logs. Logs and finished jobs are kept for 30 days; older ones say "This log isn't available any more. Logs are kept for 30 days."

### Downloading backups

Backups stored on this server can be downloaded from the **Download** button on the Backups tab, and from **Packages on this server** and the finished package on the Migration tab.

- **Download all** is the easiest way to keep a copy or move a backup: one ZIP file, named after the backup ID (for example `20261012-191500-migration-a1b2c3.zip`), with every file of the backup. The files inside aren't compressed again (they already are), so building the ZIP costs the server almost nothing, and ZIP files bigger than 4 GB work too. Unzip it before you use the files: unzipping gives a folder with the backup's ID as its name, ready to upload to another site's import folder by FTP, or whose files you choose under **Upload from your computer**.
- For an **incremental backup**, **Download all, with 3 earlier backups** (the number varies) downloads everything needed to restore it: the backup and the earlier backups it builds on, in one ZIP file named `{backup ID}-chain.zip`, with one folder per backup, named after its ID. Unzipped, the folders go into another site's import folder by FTP as they are, or choose all their files under **Upload from your computer** (manifest.json files included: the upload reads the backup ID from each). **Download this backup only** gives just this backup's files, which can't be restored elsewhere on their own. If an earlier backup isn't stored on this server (only at a destination), the menu says which one; download it from where it is stored, or copy it to this server first.
- The **file buttons** download single files, with their names and sizes. Use them if you only need one file, or if your computer doesn't have room for the ZIP and its contents.
- Big downloads continue where they stopped: if the connection drops, use your browser's **Resume** (in its downloads list). The download links work while you're logged in, for up to a day after the page was loaded; if one stopped working, reload the page.
- If a download can't be sent, the page says why (for example "This backup file isn't stored on this server…") with a link back.
- Safari may unpack downloaded `.gz` files ("Open safe files after downloading"). Turn that off, or use **Download all**: the files of a backup have to keep their names and `.gz` endings to be restored.

To restore an incremental backup elsewhere, you also need the backups it builds on: **Download all, with … earlier backups** gets them all at once.

---

## Schedules tab

"Schedules make backups for you. Times are in the site's timezone (…). WordPress starts them when the site gets visits, so on very quiet sites a backup can start a few minutes late."

If WP-Cron is turned off on your site, a warning says: "WP-Cron is turned off on this site (DISABLE_WP_CRON). Make sure your server calls wp-cron.php every few minutes, otherwise schedules don't run."

### Schedules list

| Column | Meaning |
|---|---|
| **Schedule** | The name (click to edit), with **Off** when it's turned off. |
| **When** | For example "Every day at 3:00 am", and "Incremental, full every 7 days" or "Full backups". |
| **Backs up** | The components, "To: …" (the destinations, or "This server") and how many are kept, for example "Keeps the newest 7". |
| **Next run** | Date and time, or — when off. |
| **Last run** | Date and time with a status: **Done**, **Done with warnings** (an upload failed), **Running**, **Skipped**, **Cancelled** or **Failed**. Below it the reason, if there is one (for example "Skipped: the previous backup of this schedule was still running." or why a backup failed), and a **View log** link to that run's log. "Not yet" before the first run. |

Actions: **Edit**, **Run now** (starts a backup with this schedule's settings now; the next regular run stays as it is; refused with "A backup for this schedule is already running." while one is queued or running), **Turn off** / **Turn on**, **Delete** ("Delete this schedule? Backups it made are kept.").

### Adding or editing a schedule

Click **Add schedule** (the form is already open when you have no schedule).

| Setting | What it does | Default |
|---|---|---|
| **Name** | Optional, for example "Nightly". Without one, the schedule is called "Daily backup", "Weekly backup" and so on. | Empty |
| **How often** | **Every hour**, **Every 6 hours**, **Every 12 hours**, **Every day**, **Every week** or **Every month**. | Every day |
| **Day of the week** | Only for **Every week**. | Monday |
| **Day of the month** | Only for **Every month**. "1 to 28, so the day exists in every month." | 1 |
| **Time** | "A quiet time of day is best. For hourly backups only the minutes count; every 6 or 12 hours counts from this time." | 03:00 |
| **Type** | **Incremental (recommended)**: "Saves only the files that changed since the last backup, which is fast and small, and makes a full backup now and then. The database is always saved in full." **Full every time**: "Every backup stands on its own. Uses more time and space." | Incremental |
| **Full backup every … days** | Only for incremental. A new full backup starts when the chain's full backup is this old. "Restoring an incremental backup needs the full backup it builds on, so those are kept too." 1 to 365. | 7 |
| **What to back up** | The components. Each schedule keeps its own choice. | As in **Settings → What to back up** |
| **Where to keep it** | **This server** (always) plus the destinations you tick. A turned-off destination shows "(turned off: skipped until you turn it on)". | This server only: tick your destinations |
| **How many to keep** | **Keep the newest … backups and delete them after … days**. "0 means no limit. Older backups from this schedule are removed after each new one." | 7 and 0 |
| **Status** | **On**. | On |

Click **Add schedule** or **Save schedule**.

How schedules work:

- Each schedule has its own chain of incremental backups. Manual backups and other schedules never mix into it.
- An incremental schedule also makes a full backup when the chain can't be continued: a destination was added, the components changed, a chain member is missing at a destination or can't be checked there, or the chain reached 50 backups.
- When a schedule's destination was removed or can't be used on this server, the backup is still made on this server, but counts as a failed upload: you get the email when failure emails are on, and Site Health reports it. A destination that is turned off is only skipped.
- If a schedule is due while its previous backup is still queued or running, that run is skipped (**Last run** shows **Skipped**).
- Different schedules that are due at the same time wait for each other: one job runs at a time.
- When a scheduled backup can't even start (for example no disk space, or encryption without a password), **Last run** shows **Failed**, and you get the email "[Site] Scheduled backup couldn't start" when failure emails are on.
- **How many to keep** applies to this schedule's backups at each of its destinations. When the schedule has no destination, it applies on this server too. The copies on this server always follow **Settings → Retention**. See [Retention and disk space](#retention-and-disk-space).

---

## Destinations tab

"Every backup is made on this server first. Destinations keep copies somewhere else, so you can still restore your site if the server fails or is hacked. Two places are safer than one."

### Destinations list

The first row is always **This server**: "Always on. Old copies are removed as set under Settings → Retention." It shows **Ready** and the free disk space, with a **Retention** link.

Each destination shows its name, type and folder, and a status:

| Status | Meaning |
|---|---|
| **Ready** | Settings complete. (Use **Test** to check the connection.) |
| **Connected** + account | Google Drive, Dropbox or OneDrive is signed in. |
| **Not connected** | Google Drive, Dropbox or OneDrive: open it and click **Connect …**. |
| **Reconnect needed** + reason | The sign-in was revoked or expired, or it can't be read any more: "The saved sign-in can't be read anymore (the site's security keys changed). Connect again." Open the destination and click **Reconnect**. |
| **Off** | "Schedules skip it." Manual backups can't choose it either. |
| **Needs attention** + problems | A required value is missing, or "A saved password or key can't be decrypted any more (the site's security keys changed). Enter it again." |
| **Not available** + reason | This server can't use this type, for example "This server's PHP doesn't have its FTP extension, so FTP can't be used. Ask your host to enable PHP's FTP extension, or use SFTP." |
| **Unknown type** | "The add-on that provided it may be inactive." |

Actions: **Edit**, **Test**, **Turn off** / **Turn on**, **Remove** ("Remove this destination? Backups already stored there stay there, but this site stops using it."). When schedules still use the destination, a warning lists them: "These schedules still copy backups to it, which will fail: … Edit them and choose another destination."

**Test** uploads a small file, finds it in the listing, reads it back and deletes it: "It works: a test file was uploaded and deleted again." or "The test failed: …".

### Adding a destination

1. Click **Add destination** (the picker is already open when you have none).
2. Under **Add a destination**, click a service tile: **Google Drive**, **Dropbox**, **OneDrive / Microsoft 365**, **Amazon S3 and S3-compatible**, **Cloudflare R2**, **Backblaze B2**, **Microsoft Azure Blob Storage**, **SFTP**, **FTP / FTPS** or **Email**. Tiles the server can't use are greyed out with the reason. Tiles also show what the provider gives away, for example **10 GB free** (green: free every month) or **Free trials** (blue: for a limited time), and the settings card explains the offer with a link to the provider's current prices. See [Free storage at a glance](#free-storage-at-a-glance).
3. Fill in the service's fields. Required fields have a red asterisk (*). Each field's help text says where to find the value; see [Setting up each destination](#setting-up-each-destination).
4. Optionally enter a **Name** ("Only shown in this plugin. Defaults to the service's name."), for example "Google Drive (office account)".
5. Click **Save destination**.

After saving:

- Most destinations are tested right away: "Destination saved and tested: backups can be stored there." or "Saved, but the connection test failed: …" (the settings are kept, so you can fix them).
- Google Drive, Dropbox, OneDrive: "Saved. Now click Connect to sign in to your account." You stay on the destination's page.
- SFTP without a host key fingerprint: "The server sent its host key. Check it below and click "Trust this key" if it is the right one." See [SFTP](#sftp).

Every destination except Email has a **Folder** (default `SymeloBackups`): "Backups are stored in this folder, in a subfolder named after this site (for example SymeloBackups/example.com/), so several sites can share one destination. Use slashes for subfolders." The subfolder is named after the site's address (host, port and path).

### Editing a destination

Click its name or **Edit**.

- Passwords, keys and secrets are never shown again. The field says "Saved. Leave blank to keep it." Type a new value to replace it. Optional secrets (for example a Dropbox app secret or an SSH key passphrase) have a **Remove the saved value** checkbox.
- The type of a destination can't be changed: add a new one instead.
- When you change where the backups go (the folder, bucket or server, for example) or connect another account, the plugin forgets the backups it knew at the old place and looks for backups at the new one. The old files stay where they are, and the next backup there is a full one. Changing the name, a password or a key doesn't do this.
- Google Drive, Dropbox and OneDrive show an **Account** card: **Connected** with "Backups are stored in you@example.com." and **Disconnect**; or **Reconnect needed** with the reason, **Reconnect** and **Disconnect**; or "Not connected yet. Save the client ID and secret below, then sign in to allow this site to store backups in your account." with **Connect …**. While a required setting is still empty (for example the OneDrive **Tenant**), it says "Fill in the settings marked * below and save them. Then you can sign in to allow this site to store backups in your account." and the destination shows **Needs attention** with, for example, "Tenant is required."
- The **Test, turn off or remove** card: "The test uploads a tiny file, reads the folder and deletes the file again. A destination that is turned off is skipped by schedules but keeps its settings." Buttons: **Test connection**, **Turn off** / **Turn on**, **Remove destination**.

Turning a destination off is useful during maintenance of the storage: schedules skip it and say so in their log ("The destination "…" is turned off and was skipped."), and nothing else changes.

You can have up to 50 destinations.

---

## Migration tab

"A migration package is a complete copy of this site (files, database and settings) that another site can import. Use it to move to a new domain or host, or to copy a site into this one."

See [Migrating and cloning](#migrating-and-cloning) for complete walkthroughs.

### Export this site

The card says that it creates a package with everything except wp-config.php (the new site keeps its own), and that when it is ready you move it to the new site in one of two ways: send it the migration link, or download the files and import them there. The package has every component, WordPress core included.

**Encrypt the package with its package key** (on by default): "Recommended: the package files are useless to anyone who finds them on a server without the key. The migration link unlocks the package by itself; for downloaded files you enter the key when you import them." The whole package is encrypted (with PBKDF2, so any server can open it), whatever the encryption setting. The import runs inside WordPress, which brings its own copy of the sodium library (sodium_compat), so a new server without the sodium extension can open the package too.

Click **Create migration package**. It runs in the background like a backup: "Creating the migration package. It runs in the background; the download links appear here when it is ready."

When it's done, the page updates by itself and the **Your migration package is ready** card shows, with when it was made and its size:

- **Send it straight to another site**: the **Migration link** in a read-only field with a **Copy** button. "On the other site, install this plugin and paste the link under Migration → Pull from another site. The link works until …. Anyone who has it can download the package, so keep it to yourself."
- **Save the package key now.** "It is shown only this once. You need it to import the downloaded package files on another site; the migration link doesn't need it." The **Package key** field has a **Copy** button. After a reload: "The package key was shown when the package was created and isn't shown again. If you didn't save it, create a new package."
- **Or download it**: "Download every file, then import them on the new site (Migration → Import a site into this one, by upload or FTP)." **Download all** (one ZIP) or the files one by one. See [Downloading backups](#downloading-backups).

If you left the page while the package was being made, the card is still there when you come back to the Migration tab within two hours, with the link and (if you haven't seen it yet) the package key.

**Packages on this server** lists up to five packages. Each one has two buttons:

- **Get link** makes a new migration link and shows it right there, with a **Copy** button and when it expires. Each link works for 48 hours; links you made before keep working until they expire. Use it whenever you need a link: the first one expired, got lost, or you want to send the package to another site.
- **Download** opens the same downloads as on the Backups tab.

"Packages are listed on the Backups tab too, where you can delete them."

Migration packages are only kept on this server; they aren't uploaded to destinations. They count towards the local retention rule (see [Retention and disk space](#retention-and-disk-space)).

### Moving to a new server

"The package goes into a WordPress site with this plugin, which replaces itself with your site:"

1. "On the new server, install WordPress (with your hosting provider's installer, or from wordpress.org), the same version as this site or newer. Its content doesn't matter: the import replaces it."
2. "Install and activate Symelo Backups and Migration there (Plugins → Add New Plugin)."
3. "Create a migration package here and save its package key."
4. "On the new site, paste the migration link under Migration → Pull from another site, or upload the package files under Migration → Import a site into this one (in the browser, or by FTP into the folder shown there)."
5. "Import the package. When it is done, log in with your username and password from this site."

The upload and FTP options are in the **Import a site into this one** part of the new site's Migration tab (below). Versions before 1.0.18 also offered a standalone `installer.php` for an empty server; it is gone, and so is its **Installer** download.

### Import a site into this one

"Importing replaces everything on this site (content, users, plugins, themes and settings) with the other site. Afterwards you log in with the other site's usernames and passwords."

Importing always takes two steps: first the package gets onto this site (uploaded, copied by FTP, or pulled from the other site), then you import it. Getting the package here changes nothing on this site. There are three ways to get a package here. They all end up under **Packages ready to import**, and the newest one that hasn't been imported yet also appears at the very top of the Migration tab (see **A package is ready to import** below).

**Upload from your computer**

"Choose all files of the package: manifest.json and the .gz files (.enc when the package is encrypted). Big files are sent in small pieces, so your host's upload limit doesn't matter, and an interrupted upload continues where it stopped."

1. Choose the files (several at once is fine).
2. Click **Upload**. Each file shows its progress ("12 MB of 480 MB"). **Pause** and **Resume** are available.
3. When a package is complete: "Package … is complete." with an **Import this package** button. Otherwise "Still missing: …".

If the upload stops, choose the same files again: the upload continues where it stopped. Files that aren't package files are refused ("Not a backup package file. Choose manifest.json and the .gz or .enc files of a backup."). The upload needs this much free disk space: the file's size plus 50 MB.

**Files uploaded by FTP**

"With FTP or your host's file manager, create a folder named after the backup ID inside the folder below, and put all package files in it. The backup ID is the start of the file names, like 20261012-191500-migration-a1b2c3." The **Import folder** field shows the folder, for example `wp-content/uploads/symelo-backups-…/import/`. "Then click "Look for packages" below."

Upload in binary mode, so the files don't get changed on the way.

**Pull from another site**

"On the other site, create a migration package (or click "Get link" next to one) and copy its migration link. Then:"

1. "**Download.** Paste the link below. This site copies the package from the other site, server to server, into its import folder. Nothing on this site changes, and you can leave the page while it downloads."
2. "**Import.** When the download is done, the package appears at the top of this tab with an Import button. Importing is a separate step that you start yourself: it replaces this site with the other one."

Paste the link into the **Migration link** field and click **Download the package**. A migration link is a long code that starts with `symelo-migrate:`, not a web address. "Paste the whole link: it starts with "symelo-migrate:" and works for 48 hours after it was made. Spaces and line breaks added while copying are ignored." Quotes or angle brackets around it are ignored too.

Before anything is downloaded, the plugin checks the link and asks the other site whether it accepts it, so problems show at once and say what is wrong: the text isn't a migration link (for example a web address), the link was cut off while copying, it has expired, the other site refused its signature, or the other site can't be reached. See [Migration problems](#migration-problems).

Then: "Downloading the package from the other site. This only copies it to this site: when it is done, it appears at the top of this tab, and nothing is imported until you click Import." The progress card at the top of the page shows the percentage and the file being downloaded ("Downloading file 2 of 5: … (120 MB of 480 MB)"), and the Pull card says "A package is downloading now." You can leave the page: the download continues in the background. Every file's checksum is checked. When the download is done, the page opens the Migration tab at the downloaded package. A migration link can't be used on the site that made it: "This migration link is from this site. Paste it into the site you are moving to."

**A package is ready to import**

As long as a complete package is waiting that hasn't been imported yet, the Migration tab starts with this card: where the package comes from (**From**), **Made on**, **Size** and whether it is **Encrypted**, then **What happens when you import it**:

1. "You check the details and confirm on the next screen. Nothing changes before that."
2. "This site checks the package. That takes a minute or two, and the site stays online."
3. "The restore screen opens and replaces this site's content, users, plugins, themes and settings with the package, step by step. Visitors see a maintenance message until it's done." With "Links to … are changed to …" when the address differs.
4. "Afterwards you log in with a username and password of the other site."

**Review and import** opens the **Import this package** form. **Back up this site first** goes to the Backups tab. With several packages waiting, the newest is shown and the card says how many more are listed below. Once an import of a package has been started, the card no longer shows it; the list marks it **Import started …**.

**Packages ready to import**

**Look for packages** refreshes the list. Each package shows **Package** (date and ID), **From** (the old address), **Size** and **Status**: **Complete**, **Imported** with the date, or **Files missing** with the missing file names. Click **Import** next to a complete package. **Delete** removes a package's files from the import folder: "Delete this package? Its files are removed from the import folder on this server. This can't be undone."

**Automatic cleanup.** "Packages are deleted automatically 7 days after their import finished, together with their working files. Packages that weren't imported stay until you delete them." An imported package shows when that happens ("Deleted automatically on …"), with **Delete now** to delete it at once and **Import again** in case you need it again before then. The cleanup runs once a day with WP-Cron, and also when an administrator opens wp-admin, if the daily run hasn't happened for 12 hours (for sites where WP-Cron is off). A package that a running job uses is kept until the next run. Packages uploaded or pulled again after an import count as new.

The **Import this package** form shows **Made on**, **Size** and **Links** (old address → this site's address), and two warnings:

- "Everything on this site is replaced. Posts, pages, users, plugins, themes, media and settings all come from the package. Afterwards you log in with a username and password from the other site. Make a backup of this site first if you might need it."
- "Your site will be in maintenance mode during the import. Keep this browser tab open until it says it's done."

"Packages from another site can't be verified here, so only import packages you made yourself or trust."

Under **What happens after you click Import** the form lists the next steps: the package is checked while the site stays online, the restore screen opens by itself and shows each step with its progress and a log, and if the connection drops, opening the restore screen's address again continues where it stopped.

Enter the **Encryption password** ("Only needed when the package is encrypted and didn't come with a migration link: enter its package key (or, for a package encrypted with the other site's settings, that site's encryption password)."). The package details say which: "Yes, with its package key, which came with the migration link: nothing to enter." or "Yes: you need its package key (…)". Tick "I understand that this site's content and users will be replaced." and click **Import and replace this site**. It asks once more: "Import this package and replace this site? This can't be undone without a backup."

The package is checked ("Getting the package ready. The import starts as soon as it has been checked."), then your browser continues to the restore page, as for a restore. See [What happens during a restore](#what-happens-during-a-restore).

An import is refused before anything changes when the package doesn't fit this site: a multisite package on a single site, a single-site package on a multisite network, or a network package from another domain or path. See [Multisite](#multisite).

Packages stay in the import folder for 7 days after the import finished, then they are deleted automatically (see **Automatic cleanup** above).

### Switch to the final domain

After an import, the site has the address of the site you imported into, for example a staging address. Often that is only a stop on the way: you check the copy, then it should take over the real domain. The plugin remembers where the site came from, and the Plugins screen and this plugin's screens say:

"This site was migrated from … to …. When you've checked that everything works, you can switch it to its final domain."

- **Change domain** opens the **Switch to the final domain** card at the top of the Migration tab.
- **Keep this domain**: the site stays at its address and the notice goes away for good ("OK: the site keeps …").
- **Not now** hides the notice for you for a week.

The card has three steps:

1. **Check the new address (dry run).** **Final address** is filled in with the address the site came from; change it if the site should go somewhere else (it has to start with `https://`). **Dry run** counts what the change would update and changes nothing: "The change updates … rows in … tables, plus the site address and the WordPress address under Settings → General. Nothing has changed yet.", with the tables that change most. Values that can't change (the new address is too long for their column) are reported separately, and **See the details in the log** lists every table. A dry run is valid for a day, for the address it was made for.
2. **Make a backup.** "If anything goes wrong, restoring a backup brings … back. The change only touches the database, so a database backup is enough." **Back up the database now** starts one (with the note "Before the domain change").
3. **Change the domain.** Read what happens: "Afterwards this site answers only at …"
   - "The domain name (DNS) and your hosting must already send … to this server, with a valid HTTPS certificate. Otherwise nobody can reach the site, you included, until they do."
   - "You are logged out here. When the change is done, this page shows a button to the admin at the new address: log in there with the same username and password."
   - The old address stops showing the site unless your hosting redirects it to the new one.
   - "It takes a few seconds to a few minutes and finishes on the server even if this page loses contact."

   Tick "I understand: the site moves to …, and I will log in again there." and click **Change the domain now** (it asks once more).

The change replaces every form of the current address the same way an import does (see [Address replacement](#address-replacement)), on the server and in short steps, table by table. The settings table (`wp_options`) comes last, in one step together with the site address and the WordPress address: many plugins keep their own copy of the address there (SSL, security, caching, multilingual or "force domain" plugins), and some of them redirect every visit to that copy, so changing them earlier would move the site while the change still runs. That last step runs in one database transaction: either all of it is saved, or nothing. It also deletes the stored permalink rules (WordPress rebuilds them) and empties the object cache. Until then the site keeps working at the current address.

The progress card at the top of the Migration tab follows the change. Your login on this address ends when the site switches, so the page keeps reading the progress with a one-time key that only shows how far the change is. When the change is done, it says:

"The domain change is complete. This site now answers at …"

- **Open the new admin** opens the login page at the new address; after you log in, you're back on the Migration tab.
- **Open the site** opens the home page at the new address.
- "If … doesn't lead to this server yet, these buttons open whatever it leads to now." The panel shows the two lines for wp-config.php that make the site answer at its old address again until the domain points here (see [Domain change problems](#domain-change-problems)); restoring the database backup you made before undoes the change.

The page doesn't go to the new address by itself. If it loses contact with the site before the change is done, it says so and shows **Open the new admin** and **Reload this page**: the change keeps running on the server, and if it has finished, the site answers at the new address. Afterwards the Migration tab at the new address shows **The domain was changed** with the log of the change and what to check: a few pages, a redirect from the old address at your hosting, and services outside WordPress that know the address (search engines, a CDN, payment or email services).

Without an import, **Change this site's domain** (a link at the top of the Migration tab) opens the same card. It isn't available on a multisite network, and not while wp-config.php sets `WP_HOME` or `WP_SITEURL` (remove those lines first): the card says why.

---

## Recovery tab

**Recovery file**: "A file you keep on your computer that restores the files of this site from a backup on this server, even when WordPress itself is broken: a white screen after an update, a crashed plugin or theme, or damaged files. When you need it, upload symelo-recovery.php to the site's main folder (with FTP or your host's file manager) and open it with its secret key. It restores plugins, themes, uploads and WordPress itself without WordPress; once the site loads again, you can restore the database too on the Backups tab. The plugin never puts it on the server."

The recovery file restores files only. It has no database code and no database login: a broken site is almost always broken by its files (a plugin, a theme or an update), and once those are back, WordPress loads again and you can restore the database from the dashboard like any other restore.

### Setting up the recovery file

Click **Set up a recovery file**. The page says "The recovery file is set up. Save the address and key below, then download the file." and shows, once:

"**Save this address with its key in your password manager now.** It is shown only this once. It opens the recovery file once you have uploaded it; without the key nobody can use the file. If you lose it, set up a new recovery file."

The **Recovery address and key** field has a **Copy** button. The address looks like `https://example.com/symelo-recovery.php#key=…`: the address of the site's WordPress folder (on multisite, the main site's) followed by the file name and the key. The key is after "#", so your browser never sends it to the server: it stays out of server, proxy and CDN logs. The page keeps it for the open tab and removes it from the address bar.

Then click **Download symelo-recovery.php** and keep the file somewhere safe, away from this server, for example with your other important files. The file contains what it needs to restore files without WordPress (the site's folders, where the backups are, and the encryption password), encrypted with the key. It doesn't contain the database login. The key itself isn't in the file, so the file is useless without it.

The status card says how things stand:

- "The recovery file is set up. You last downloaded it on …."
- "The recovery file is set up, but you haven't downloaded it yet."
- "No recovery file is set up."

and how many backups it can restore: "3 backups on this server can be restored with it." Without local backups: "There are no backups on this server yet, so the recovery file has nothing to restore. Keep at least one copy on this server."

When something the file depends on changed since your download, the card warns: "The folders or the encryption password changed since you downloaded the recovery file, or it was made by an earlier version of the plugin. Download it again and replace your copy." The download button is then highlighted. A new plugin version usually doesn't count, but files downloaded before version 1.0.18 do: they still restored the database and held its login, so after updating to 1.0.18 or later, download the file again and replace your copy. The key stays the same, so the address in your password manager keeps working with the new copy.

| Button | What it does |
|---|---|
| **Download symelo-recovery.php** | Downloads the file with the current details. You can download it as often as you like; it always opens with the same key. |
| **New key** | Sets up the recovery file again with a new key and shows the new address and key once. Asks "Set up a new recovery file? Recovery files you downloaded before stop working with the new key, so replace your copy." Download the new file and save the new key. Older copies stop working: the plugin keeps a marker of the current key in the backup folder, and a recovery file whose key doesn't match it refuses to run. |
| **Turn off** | Asks "Turn off the recovery file? Copies you downloaded stop working." The plugin forgets the key and removes the marker, so every copy you downloaded refuses to run ("This recovery file no longer works"). |

**After an update from version 1.0.13 or older**: those versions kept a restore tool in `wp-content/symelo-recovery/` and gave you a recovery link. The update removes that tool, so the old link no longer works, and the card says: "The recovery link of earlier versions no longer works: the plugin doesn't keep a restore tool on the server any more. Set up a recovery file instead and keep it with your other important files." Site Health shows the same advice.

### When your site is broken

1. "Upload symelo-recovery.php to the site's main folder, where wp-config.php is (with FTP or your host's file manager)."
2. "Open the recovery address with its key from your password manager."
3. "Choose the newest backup from before the problem started and the files to restore, and follow the steps. The file deletes itself when it's done."
4. "When the site loads again, log in. If it needs the database of that backup too, restore it on the Backups tab."

"While WordPress still loads, restore from the Backups tab instead. The recovery file only uses backups stored on this server. If the server itself is gone, install WordPress and this plugin on a new server, add the same destination, click "Look for backups at destinations" on the Backups tab (enter the old site folder if the address changed) and restore from there, or import a migration package there." See [When the site is broken: the recovery file](#when-the-site-is-broken-the-recovery-file) and [On a new server](#on-a-new-server) for the details.

---

## Settings tab

The settings are grouped in cards: **What to back up**, **Encryption**, **Retention**, **Notifications**, **Before updates** and **Advanced**. The links at the top jump to each card. Each card has its own **Save changes** button: "Settings saved."

### What to back up

"Used by "Back up now" and new schedules. Each schedule keeps its own choice."

| Setting | What it does | Default |
|---|---|---|
| Components | **Database**, **Plugins**, **Themes**, **Media uploads**, **Other content**, **WordPress core**. See [Back up now](#back-up-now). At least one is needed. | All except WordPress core |

Below the components: "wp-config.php is never backed up: it holds the database password and the security keys of your site. A restore or import keeps the current file of the site it runs on." (Versions before 1.0.14 had an **Include wp-config.php** setting; it is gone.)

**Leave out**

| Setting | What it does | Default |
|---|---|---|
| **Folders and files** | "One per line, relative to the WordPress folder. * matches anything, so */node_modules leaves out every node_modules folder. The defaults skip caches and other backup plugins' archives." On sites that keep wp-content outside the WordPress folder, paths are relative to the folder that holds both, and the description names it. Leaving out a folder leaves out everything in it. Up to 200 lines. **Use the defaults** fills in the default list again. | See below |
| **File types** | Extensions without the dot, separated by commas. | `log, tmp` |
| **Files larger than … MB** | "A size of 0 means no limit." | 0 |

The default exclusions:

```
wp-content/cache
wp-content/upgrade
wp-content/upgrade-temp-backup
wp-content/updraft
wp-content/ai1wm-backups
wp-content/backups-dup-lite
wp-content/backups-dup-pro
wp-content/wpvividbackups
wp-content/uploads/backwpup-*
*/node_modules
*/.git
```

Patterns match the whole path. For example `wp-content/uploads/2019` leaves out that year's uploads, and `*.zip` leaves out every .zip file. Patterns may contain letters, digits, spaces and `. _ * / @ + -`, but not `..`; others are refused: '"…" isn't a valid path to exclude and was left out.'

Always left out, whatever you set: the plugin's own backup folder, wp-config.php, `.maintenance`, a recovery file and its working folder in the WordPress folder (`symelo-recovery*.php`, `symelo-recovery-data-…`), the working folders of the standalone installer of versions before 1.0.18 (`symelo-installer-data…`), and the restore tools that versions 1.0.13 and older kept in wp-content.

**Database tables**

| Option | Description in the plugin |
|---|---|
| **This site's tables (starting with wp_)** (default) | "Recommended. Tables from other software in the same database are left out." On multisite this includes the tables of every site. |
| **All tables in the database** | "Includes tables that don't belong to WordPress." |
| **Only the tables I choose** | "For special setups. Leaving out WordPress tables can make a restore incomplete." A list of every table with its size appears; tick the ones to back up. |

### Encryption settings

"Encrypted backups can only be opened with your password, so a leaked or stolen backup reveals nothing. They are encrypted before they leave this server."

| Option | Description in the plugin |
|---|---|
| **Off** (default) | "Backups can be opened with ordinary tools." |
| **Encrypt the database** | "Protects user accounts, orders and settings. Other files stay readable." |
| **Encrypt everything** | "The database and all files. The safest choice when backups are stored with a cloud provider." |

Under **Password**, enter a **New password** (at least 8 characters; "a long passphrase is best") and **Repeat it**. A red callout reminds you: "If you lose this password, your encrypted backups can't be restored by anyone, including us. Save it in your password manager. You also need it to restore a backup on another site or server."

Choosing a mode without a password doesn't turn encryption on: "Set a password to turn on encryption." Once a password is set, the card shows **A password is set** ("Leave the fields blank to keep it.") and a **Remove the password** card. See [Encryption](#encryption).

### Retention

"How many backups stay on this server. Copies at destinations follow each schedule's own setting."

| Setting | Default |
|---|---|
| **Keep the newest … backups** (0 to 1000) | 5 |
| **and delete them after … days** (0 to 3650) | 0 |

"0 means no limit. Backups take disk space, so keep only what you need; the full backups that newer incremental ones build on are kept automatically." The card also shows the free disk space. See [Retention and disk space](#retention-and-disk-space).

### Notifications

| Setting | What it does | Default |
|---|---|---|
| **Email me when a backup fails** | Also when a backup finished but couldn't be copied to a destination, when a scheduled backup couldn't start, and when downloading a migration package fails. | On |
| **Also email me when a backup succeeds** | Not for backups before updates. | Off |
| **Send to** | "Separate several addresses with commas. Emails are sent with wp_mail(), so an SMTP plugin like Symelo SMTP improves delivery." Up to 10 addresses. | The site's admin email |

See [Notices, emails and Site Health](#notices-emails-and-site-health) for what the emails contain.

### Before updates

| Setting | What it does | Default |
|---|---|---|
| **Back up before updates** | "Before WordPress updates a plugin, a theme or itself (also automatic updates), a quick backup of the database and of what is being updated is made, so a bad update can be undone. It adds a few seconds to each update." | On |
| **Keep the newest … of these backups** (1 to 50) | Older backups before updates are removed. "Plugins or themes updated together from Dashboard → Updates, or automatically in one go, count as one." | 3 |

Below the settings, the card shows how the last backup before an update went: "Last backup before an update: … (… ago)" with **Done**, **Skipped** or **Failed**, and what happened, for example "Backed up before updating the plugin Akismet." or "No backup was made before updating the plugin Akismet because another backup was running. The update went ahead." Skipped and failed results are highlighted. Before the first update: "No backup has been made before an update yet."

See [Backups before updates](#backups-before-updates).

### Advanced

**Speed**: "Backups run in short steps in the background. This sets how hard they may use the server."

| Speed | Description in the plugin | Length of a step | Pause between steps | Waits when the load per CPU core is at least |
|---|---|---|---|---|
| **Fast** | "Long steps, one after another. For dedicated servers, or quiet times." | 25 s | None | Never |
| **Normal (recommended)** (default) | "Steady work that pauses when the server is overloaded." | 15 s | None | 2.0 |
| **Gentle, for small servers** | "Short steps with pauses in between, and waits whenever the server is busy. Backups take longer, but visitors won't notice." | 6 s | 20 s | 0.7 |

- A step never runs longer than PHP's time limit allows (the time limit minus 10 seconds, at least 5 seconds).
- The load check needs a server that reports its load. Where it can't (for example on Windows), work never waits.
- While the Backups screen is open, it also runs short steps of 3 to 8 seconds.
- WP-CLI, the REST API's `run` route and backups before updates don't pause and don't wait for a busy server.
- If the speed is set in wp-config.php: "Set by SYMELO_BACKUPS_SPEED in wp-config.php."

**Archives**

| Setting | What it does | Default |
|---|---|---|
| **Split archives into parts of … MB** (10 to 4096) | "Smaller parts upload more reliably to some destinations and fit email size limits. A single large file can still make a part bigger." | 500 |
| **Compression** (1 to 9) | "1 is fastest, 9 makes the smallest files. 6 is a good balance. Images and videos hardly shrink at any level." | 6 |

**When the plugin is deleted**

| Setting | What it does | Default |
|---|---|---|
| **Also delete its data** | "Removes the settings, schedules, destinations and sign-ins when you delete the plugin. Backups are never deleted: the ones on this server and at your destinations stay where they are, so you can still restore them." | Off |

Whatever you choose, deleting the plugin always removes the recovery file's settings and an unfinished restore. See [Deactivating and uninstalling](#deactivating-and-uninstalling).

---

## Support tab

- **Get help**: "Most problems come down to disk space, a destination's login details, or background requests being blocked by the host. The log of a failed job usually says exactly what went wrong." Links to **Recent activity and logs**, **Test your destinations** and **Check Site Health**, and an **Email support** button (office@symelo.com).
- **System information**: a plain-text report with the plugin version, the storage folder (its random part masked) and whether it's writable, free disk space, backups, schedules, the current and recent jobs, your settings, destinations (names and types only), WordPress and server details, PHP extensions (including whether Argon2id is available) and disabled functions. "It never includes passwords, keys, tokens or links." Click **Copy system information** and paste it into your support email.
- **Updates and user guide**: the version you have, with links to the plugin's page on symelo.com (new versions, changelog) and this guide.
- **About Symelo LTD**: who makes the plugin, with a link to symelo.com.

---

## Notices, emails and Site Health

### Admin notices

On the Plugins screen, when the newest backup job failed:

"Symelo Backups: the last backup (date) failed: …" with a **See what happened** link to its log and **Dismiss**. The notice disappears after the next successful backup; dismissed, it stays hidden for you until another backup fails. The backups list and the failure emails show it too.

After a migration, on the Plugins screen and the plugin's own screen (administrators only):

"Symelo Backups: This site was migrated from … to …. When you've checked that everything works, you can switch it to its final domain." with **Change domain**, **Keep this domain** (the notice goes away for good) and **Not now** (hidden for you for a week). See [Switch to the final domain](#switch-to-the-final-domain).

On the plugin's own screen, when the key that signs your backups had to be replaced:

"The key that signs your backups had to be replaced (the site's security keys changed). Backups made before … will show as "from another site", and restoring them needs one extra confirmation." Click **Dismiss** once you've read it. See [Backups marked as from another site](#backups-marked-as-from-another-site).

### Emails

Emails go to the **Send to** addresses in **Settings → Notifications**, as plain text through `wp_mail()`.

| Subject | When |
|---|---|
| "[Site] Backup failed" | A backup failed. "No new backup was saved; your earlier backups are not affected." |
| "[Site] Backup finished, but an upload failed" | The backup is complete on this server, but couldn't be copied to every destination, or a destination doesn't exist anymore. |
| "[Site] Backup complete" | Only with **Also email me when a backup succeeds**. |
| "[Site] Scheduled backup couldn't start" | A schedule was due but its backup couldn't start, with the reason. |
| "[Site] Migration package download failed" / "[Site] Migration package downloaded" | A pull with a migration link failed or finished. |

Backup emails list the backup ID, who started it (an administrator, a schedule, an update or a migration export), the components, the start time, duration and size, each destination ("uploaded" or "failed (…)"), up to 10 warnings, and a link to the Backups screen.

### Site Health

**Tools → Site Health** includes six checks (seven when a recovery link of an earlier version is still recorded):

| Check | Good result | Problem and fix |
|---|---|---|
| Your site has a recent backup | "The last successful backup was … ago." | "Your site has no backup yet" (make one and set up a schedule). "Scheduled backups aren't running": the last backup is more than twice your most frequent schedule's interval old. Check the Backups screen for failed jobs and make sure WP-Cron runs. |
| Backups can't be downloaded from the web | "The web server refuses requests for files in the backups folder." or "The backups are in …, outside the folders the web server serves." | "The backups folder can be opened from the web": the server ignores the protection files (Nginx, for example) and the plugin couldn't move the folder out of the web root; the result says why. See [Privacy and security](#privacy-and-security). "The protection of the backups folder couldn't be checked": the site couldn't request a test file from itself, or got an unclear answer, such as a login page or a server error. |
| Backup destinations work | "No destination reported an error recently." | "A backup destination has problems", with each destination's error from the last backup or listing. |
| There is enough disk space for backups | "… of disk space is free; the last backup needed …" | "Disk space for backups is running low" (less than twice the last backup) or "There isn't enough disk space for the next backup" (less than the last backup). |
| Backups run in the background | "No backup job is stuck." | "A backup job is stuck": a job hasn't made progress for 30 minutes. See [Jobs don't start or get stuck](#jobs-dont-start-or-get-stuck). |
| This site can recognize its own backups | "The key that marks backups as made by this site is intact, so restores can check that a backup wasn't changed." | "Older backups show as made by another site": the signing key couldn't be read any more (the security keys in wp-config.php or `SYMELO_BACKUPS_KEY` changed, or another site's database was imported), so a new one was made on the date shown. Older backups still restore, after a confirmation. Dismissing the notice on the plugin's screen also clears this result. See [Backups marked as from another site](#backups-marked-as-from-another-site). |

| The recovery link of an earlier version no longer works | (Only shown when it applies.) | "Symelo Backups and Migration no longer keeps a restore tool on the server. Set up a recovery file on the Backups screen's Recovery tab, download it and keep it with its key: it restores this site from a backup even when WordPress doesn't load." |

The protection check runs daily and is remembered for a day (an hour while the folder can be opened from the web).

**Site Health → Info → Symelo Backups and Migration** lists the version, the backups folder, free disk space, the number of backups (all, and how many of them are on this server), the last successful backup, schedules, destinations, encryption, speed, whether backups before updates are on, **Recovery file** (on or off), when the background runner last ran (and any error sending its request), and whether the scheduler event exists.

---

## Setting up each destination

General tips:

- Create a separate account, key or app just for backups, with access to the backup location only.
- Keep buckets, containers and folders private.
- After saving, check that the test passes. A destination's problems also show in the Backups list (missing copies) and in Site Health.
- Provider dashboards change often. If a menu name below doesn't match exactly, look for the closest equivalent.

### Free storage at a glance

Several providers store backups for free, which is enough for many small and medium sites, especially with incremental backups and retention rules. The offers below were checked on October 12, 2026. Providers change them, so check the provider's pricing page (linked on each destination's settings card) before you rely on one.

| Destination | Free storage | How long |
|---|---|---|
| Google Drive | 15 GB per Google account, shared with Gmail and Google Photos | Always |
| Cloudflare R2 | 10 GB (Standard storage class), 1 million write and 10 million read requests a month. Downloads are never charged, so restores are free. | Always, every month |
| Backblaze B2 | The first 10 GB. Downloads are free up to three times what you store each month. | Always |
| OneDrive / Microsoft 365 | 5 GB per Microsoft account, shared with Outlook.com attachments | Always |
| Dropbox | 2 GB (Dropbox Basic) | Always |
| Microsoft Azure Blob Storage | 5 GB of hot blob storage (locally redundant), plus $200 of credit for the first 30 days, with a new Azure free account | 12 months |
| Amazon S3 | No free storage. New AWS accounts get $100 of credit (up to $200) on the free plan. | Up to 6 months |
| Wasabi (S3-compatible) | A trial with up to 1 TB, no credit card | 30 days |
| Scaleway (S3-compatible) | 750 GB for new Object Storage users | 90 days |
| DigitalOcean Spaces (S3-compatible) | None ($5 a month for 250 GiB) | – |
| SFTP, FTP / FTPS | Your own server or hosting account | – |
| Email | Limited by your mailbox and the attachment size limit | – |

To estimate what fits: backups are compressed, but images and videos barely shrink, so a full backup is usually between half and the whole size of your site's files plus the database. Each incremental backup only stores what changed. The Backups tab shows the size of every backup.

### Google Drive

"Store backups in Google Drive (personal or Google Workspace). You sign in with Google; no password is stored."

You create your own Google app once. Steps (from the field help):

1. In the Google Cloud Console, create a project (or choose one) and enable the **Google Drive API**.
2. Open **Google Auth platform** and set the audience:
   - Google Workspace: **Internal**.
   - Personal Google account: **External**, then **Publish app**. "In Testing mode Google ends the access after 7 days."
3. Go to **Clients → Create client**, choose **Web application**, and add the **Redirect URI** shown on the destination form as an authorized redirect URI. It must match exactly.
4. Copy the **Client ID** and the **Client secret** ("Shown when you create the client (Clients → your client → Client secrets).").
5. In WordPress, add a **Google Drive** destination, paste both, set the **Folder** and click **Save destination**.
6. Click **Connect Google Drive**, choose the account and allow access. You return with "Connected to Google Drive as you@gmail.com."

| Field | What to enter | Default |
|---|---|---|
| **Redirect URI** | Read-only, with **Copy**. Add it to your Google client. | – |
| **Client ID** (required) | Ends in `.apps.googleusercontent.com`. | Empty |
| **Client secret** (required) | Stored encrypted. | Empty |
| **Folder** | "Folder in your Google Drive for the backups, e.g. SymeloBackups. Use / for subfolders. The plugin creates it: it can only see folders and files it created itself, not ones you made by hand." | SymeloBackups |

Things to know:

- "The plugin only asks for access to the files it creates, so Google doesn't require an app review." It can't see the rest of your Drive.
- Because of that, files you upload or move into the folder by hand are invisible to the plugin. If you set up the destination on a new site and want to see older backups, use the same Google app (the same client ID).
- If you change the client ID after connecting: "The client ID changed after Google Drive was connected. Reconnect Google Drive on the Destinations tab."
- **Disconnect** also revokes the access at Google.
- The plugin refreshes sign-ins that haven't been used for 7 days, so they don't expire while unused.

### Dropbox

"Store backups in Dropbox, in an app folder or anywhere in your Dropbox. You sign in with Dropbox; no password is stored."

Steps (from the field help):

1. At dropbox.com/developers/apps, click **Create app**, choose **Scoped access**, then **App folder** (backups go to `Apps/<app name>`) or **Full Dropbox**.
2. On the **Permissions** tab, turn on **files.metadata.read**, **files.content.write** and **files.content.read**, and click **Submit**.
3. On the **Settings** tab, add the **Redirect URI** from the destination form, then copy the **App key**.
4. In WordPress, add a **Dropbox** destination, paste the **App key**, and click **Save destination**.
5. Click **Connect Dropbox** and allow access.

| Field | What to enter | Default |
|---|---|---|
| **App key** (required) | From the app's Settings tab. | Empty |
| **App secret** | "Optional: sign-in uses PKCE, which doesn't need the app secret. If you enter it, it's stored encrypted." | Empty |
| **Folder** | "Folder in your Dropbox for the backups, e.g. SymeloBackups. Use / for subfolders. With an "App folder" app it's inside Apps/<app name>/." | SymeloBackups |

If a permission is missing when you connect: "Dropbox didn't grant every permission backups need (missing: …). Check the app's permissions, click "Connect" again and allow access to files." Permissions changed after connecting only take effect after connecting again. **Disconnect** also revokes the access at Dropbox.

### OneDrive / Microsoft 365

"Store backups in OneDrive or OneDrive for Business (Microsoft 365). You sign in with Microsoft; no password is stored."

Steps (from the field help):

1. In the Microsoft Entra admin center (entra.microsoft.com), go to **App registrations → New registration**. Choose who may sign in ("for a personal OneDrive, include personal Microsoft accounts").
2. Add the **Redirect URI** from the destination form with the platform **Web**.
3. Under **API permissions → Add a permission → Microsoft Graph → Delegated permissions**, add **Files.ReadWrite**, **offline_access** and **User.Read**.
4. Under **Certificates & secrets → New client secret**, create a secret and copy its **Value** (not the Secret ID).
5. In WordPress, add a **OneDrive / Microsoft 365** destination, fill in the fields below and click **Save destination**.
6. Click **Connect OneDrive**, choose the account and accept.

| Field | What to enter | Default |
|---|---|---|
| **Application (client) ID** (required) | From the app's Overview page. | Empty |
| **Client secret** (required) | The secret's Value. "Secrets expire (after 24 months at most): add a new one before then." | Empty |
| **Tenant** (required) | "Depends on the app's "Supported account types" (on its Authentication page). Single tenant, the default for new apps: the Directory (tenant) ID from the app's Overview page. Multiple Entra ID tenants (multitenant): organizations. Multitenant and personal Microsoft accounts: common. Personal Microsoft accounts only: consumers." | Empty (placeholder "Directory (tenant) ID") |
| **Folder** | "Folder in your OneDrive for the backups, e.g. SymeloBackups. Use / for subfolders. It is created when needed." | SymeloBackups |

The **Tenant** must match the "Supported account types" you chose for the app. New apps are single-tenant: they need your **Directory (tenant) ID** from the app's Overview page; `common` fails with AADSTS50194. For a personal OneDrive, the app must allow personal Microsoft accounts. Other values are refused when you save. When the client secret expires, backups to OneDrive fail with a sign-in error: create a new secret, enter it in the destination, save, and connect again. Microsoft has no simple way to revoke a sign-in from outside, so **Disconnect** deletes the stored sign-in from your site.

### Sign-in problems (Google Drive, Dropbox, OneDrive)

| Message | Fix |
|---|---|
| "The sign-in link expired or was already used. Click "Connect" again." | Finish signing in within 10 minutes, in the same browser and admin account. |
| "Signing in to … didn't finish: …" | The provider's reason follows. Often the redirect URI doesn't match: copy the **Redirect URI** again and paste it into the app exactly. |
| "… Microsoft needs this app's own tenant. Copy the Directory (tenant) ID from the app's Overview page in Microsoft Entra into the destination's Tenant field, save, and click "Connect" again." | Microsoft answered AADSTS50194 (a single-tenant app used with `common`) or AADSTS90002 (unknown tenant). As the message says. |
| "The saved sign-in can't be read anymore (the site's security keys changed). Connect again." | The security keys in wp-config.php or `SYMELO_BACKUPS_KEY` changed, or the database came from another site. Click **Connect** again. |
| "… didn't send a refresh token, so backups would stop working within hours. Remove this app's access in your account's security settings, then click "Connect" again." | As the message says. |
| "… didn't accept the client ID or client secret. Check both on the destination (client secrets can expire), save, and connect again." | As the message says. |
| "Access to … was revoked or has expired. Reconnect … on the Destinations tab." | Open the destination and click **Reconnect**. |
| "This site uses plain permalinks, so the redirect URI contains "?", which sign-in services may reject." | Choose another structure under **Settings → Permalinks** first, then copy the new redirect URI. |

If your site's address changes (a new domain, or http to https), the redirect URI changes too. Update it in your app and connect again.

### Amazon S3 and S3-compatible storage

"Amazon S3, Wasabi, DigitalOcean Spaces, Scaleway, MinIO and other S3-compatible storage. Cloudflare R2 has its own destination."

| Field | What to enter | Default |
|---|---|---|
| **Provider** | **Amazon S3**, **Wasabi**, **DigitalOcean Spaces**, **Scaleway Object Storage**, or **MinIO or another S3-compatible service (custom endpoint)**. | Amazon S3 |
| **Access key ID** (required) | "Create a key that may only list, read, write and delete objects in this bucket (for AWS: s3:ListBucket, s3:GetObject, s3:PutObject, s3:DeleteObject and s3:AbortMultipartUpload)." | Empty |
| **Secret access key** (required) | Stored encrypted. | Empty |
| **Bucket** (required) | "The bucket must exist already. Keep it private." | Empty |
| **Region** | "Where the bucket is. Amazon S3 and Wasabi: for example us-east-1 or eu-central-1. DigitalOcean Spaces: for example nyc3, ams3 or fra1. Scaleway: fr-par, nl-ams, pl-waw or it-mil. Other services: as they document it, usually us-east-1." Required for Wasabi, DigitalOcean Spaces and Scaleway. | Empty |
| **Endpoint URL** | Only for a custom endpoint (required there). "The service's S3 API address, starting with https://, with the port if it isn't the default (for MinIO often https://your-server:9000). Plain http:// only works for a server in your own network (localhost, a private IP address or a name without dots), because backups would travel unencrypted." Other `http://` addresses are refused when you save. | Empty |
| **Path-style URLs** | "Puts the bucket name in the path (https://endpoint/bucket/…) instead of the host name. Always used for custom endpoints and bucket names with dots." | Off |
| **Storage class** | Only for Amazon S3: **Standard**, **Standard-Infrequent Access**, **One Zone-Infrequent Access**, **Intelligent-Tiering**, **Glacier Instant Retrieval**, **Glacier Flexible Retrieval**, **Glacier Deep Archive**. | Standard |
| **Server-side encryption** | Only for Amazon S3: "Ask Amazon S3 to encrypt the files at rest with SSE-S3 (AES-256). New buckets do this by default; turn it on when a bucket policy requires the header." | Off |
| **Folder** | See [Adding a destination](#adding-a-destination). | SymeloBackups |

Things to know:

- About storage classes: "Glacier Flexible Retrieval and Deep Archive are the cheapest, but their files must be restored in the AWS console (hours) before this plugin can download them, and early deletion is charged. Infrequent Access and Glacier classes charge minimum storage periods." Retention deletes old backups, so minimum storage periods may cost extra. For quick restores, use Standard, Intelligent-Tiering or Glacier Instant Retrieval.
- Files over 8 MB are uploaded in parts and resume where they stopped. A cancelled upload is aborted. An unfinished multipart upload can also be cleaned up by a bucket lifecycle rule.
- Avoid lifecycle rules that delete or move backup files. The plugin's retention already removes old backups, and rules that delete files can break incremental chains.
- Every request is signed (AWS Signature Version 4) and carries a checksum, so the storage rejects anything damaged on the way.
- Server-side encryption protects the files at the provider. For end-to-end protection, also turn on the plugin's encryption.

### Cloudflare R2

"Object storage from Cloudflare with no download fees, through its S3-compatible API." R2 includes 10 GB of storage free every month (see [Free storage at a glance](#free-storage-at-a-glance)).

Set it up in the Cloudflare dashboard:

1. Open **R2** (you may need to turn R2 on for your account once). Create a bucket, for example `site-backups`. Leave public access off. Keep the default storage class **Standard**: the free tier doesn't cover Infrequent Access.
2. Copy your **Account ID** from the R2 overview page (Account details).
3. Open **Manage API tokens** and create an R2 API token with the **Object Read & Write** permission, limited to this bucket. Copy the **Access Key ID** and **Secret Access Key**: Cloudflare shows the secret only once.

| Field | What to enter | Default |
|---|---|---|
| **Account ID** (required) | "Shown in the Cloudflare dashboard on the R2 overview page (Account details), 32 letters and digits." | Empty |
| **Access key ID** (required) | "In the Cloudflare dashboard, open R2, then Manage API tokens, and create an R2 API token with the "Object Read & Write" permission, limited to this bucket. Copy the Access Key ID and Secret Access Key it shows (only once)." | Empty |
| **Secret access key** (required) | Stored encrypted. | Empty |
| **Bucket** (required) | "A bucket you created in R2. Leave public access off." | Empty |
| **Jurisdiction** | **Default (automatic location)** or **European Union (EU)**. "Choose EU only for buckets created with the EU jurisdiction, which keeps the data inside the European Union." | Default |
| **Folder** | See [Adding a destination](#adding-a-destination). | SymeloBackups |

Things to know:

- A wrong account ID gives: "Enter your Cloudflare account ID (32 letters and digits)."
- R2 always encrypts stored files, so there is no server-side encryption option. For end-to-end protection, turn on the plugin's encryption.
- Downloads from R2 are free, so restoring or copying a backup back to the server costs nothing.
- Uploads over 8 MB go in parts and resume where they stopped, like Amazon S3.

### Backblaze B2

"Low-cost cloud storage from Backblaze, through its S3-compatible API."

| Field | What to enter | Default |
|---|---|---|
| **Application key ID** (required) | "Create an application key in Backblaze under Application Keys, limited to this bucket with read and write access. The master application key doesn't work with this connection." | Empty |
| **Application key** (required) | Shown once when you create the key. Stored encrypted. | Empty |
| **Bucket** (required) | "A private bucket that already exists." | Empty |
| **Endpoint region** (required) | "The part between "s3." and ".backblazeb2.com" in the bucket's endpoint, shown on the Buckets page (for example us-west-004 or eu-central-003)." | Empty |
| **Server-side encryption** | "Ask Backblaze to encrypt the files at rest (SSE-B2). Buckets can also do this by default." | Off |
| **Folder** | See [Adding a destination](#adding-a-destination). | SymeloBackups |

A wrong region gives: "Enter the endpoint region as shown on the Backblaze Buckets page, for example us-west-004."

### Microsoft Azure Blob Storage

"Store backups in a container of an Azure storage account."

| Field | What to enter | Default |
|---|---|---|
| **Storage account name** (required) | "The name of the storage account (3 to 24 lowercase letters and digits)." | Empty |
| **Sign in with** | **Access key** or **Shared access signature (SAS token)**. "A SAS token limited to one container is safer than the account's access key." | Access key |
| **Access key** | "In the Azure portal: storage account → Security + networking → Access keys." Copy the Key value, not the connection string. | Empty |
| **SAS token** | "Create it for this container (or for the Blob service with container and object access) with the Read, Write, Delete and List permissions, HTTPS only, and a far-away expiry date. Paste the part after the "?"." | Empty |
| **Container** (required) | "A private container that already exists." 3 to 63 lowercase letters, digits and single hyphens. | Empty |
| **Azure cloud** | **Azure (global)**, **Azure operated by 21Vianet (China)** or **Azure Government (US)**. | Azure (global) |
| **Access tier** | **Account default**, **Hot**, **Cool** (30-day minimum) or **Cold** (90-day minimum). "The Archive tier isn't offered: archived backups can't be restored without rehydrating them first." | Account default |
| **Folder** | See [Adding a destination](#adding-a-destination). | SymeloBackups |

When a SAS token expires, uploads fail. Create a new token and enter it in the destination.

### SFTP

"Any server you can reach over SSH: a storage box, a VPS or a NAS. Encrypted, with the server's identity checked."

| Field | What to enter | Default |
|---|---|---|
| **Server** (required) | For example `backup.example.com` or an IP address, without `sftp://`. | Empty |
| **Port** | 1 to 65535. | 22 |
| **Username** (required) | The SSH user. | Empty |
| **Sign in with** | **Password** or **Private key**. "A private key that is used only for backups is the safest choice." | Password |
| **Password** | For password sign-in. Stored encrypted. | Empty |
| **Private key** | "Paste the whole private key (OpenSSH, PEM or PuTTY format). Add its public key to ~/.ssh/authorized_keys on the server." Stored encrypted. | Empty |
| **Key passphrase** | "Only if the private key is protected with a passphrase." | Empty |
| **Host key fingerprint** | The server's SHA-256 fingerprint, like `SHA256:…`. See below. | Empty |
| **Folder** | "Folder for the backups, relative to the folder you land in after logging in (usually your home folder). Start with / for an absolute path. Each site gets a subfolder." | SymeloBackups |

**Trusting the server's host key.** The plugin only sends your password or key to a server whose identity it has checked. It never transfers backups without a saved fingerprint.

1. Save the destination with **Host key fingerprint** empty. The plugin connects without logging in and reports: "The server sent its host key. Check it below and click "Trust this key" if it is the right one."
2. The **Check the server's host key** card shows: "The server answered with a ssh-ed25519 key with this fingerprint: SHA256:…"
3. Compare it with the fingerprint your host gives you. On a computer you trust, you can also run:
   ```sh
   ssh-keyscan backup.example.com | ssh-keygen -lf -
   ```
4. Only if they match, click **Trust this key** within 15 minutes. The plugin saves it, logs in for real and tests: "The host key is saved and the connection works. The plugin now refuses to connect if the server shows a different key."

You can also paste the fingerprint into the field yourself before saving.

If the server's key changes later (a reinstall, a move, or an attack), backups to it stop: "The server's host key doesn't match the saved fingerprint (saved: …, server: …), so the plugin didn't log in. If the server was reinstalled or moved, check the new fingerprint with your host and save it. Otherwise someone may be intercepting the connection."

Connections time out after 30 seconds.

### FTP / FTPS

"A web host or NAS that offers FTP, ideally with TLS encryption (FTPS)."

| Field | What to enter | Default |
|---|---|---|
| **Server** (required) | For example `ftp.example.com`, without `ftp://` or a folder. | Empty |
| **Port** | 1 to 65535. | 21 |
| **Username** (required) | | Empty |
| **Password** (required) | Stored encrypted. | Empty |
| **Encryption** | **Require TLS (explicit FTPS)** or **None: plain FTP (not recommended)**. "With TLS (FTPS), your password, the file names and the backups travel encrypted. FTPS encrypts the connection but, like WordPress's own FTP updates, can't check the server's certificate: for a verified connection, use SFTP. With plain FTP, your password and the backups travel unencrypted and can be read on the way: only choose it for a server in your own network." | Require TLS |
| **Passive mode** | "Leave this on unless your host tells you otherwise; it works through most firewalls." | On |
| **Folder** | "Folder for the backups, relative to the folder you land in after logging in. Start with / for an absolute path. Each site gets a subfolder. Keep it outside the public web folder." | SymeloBackups |

**How the connection is protected.** With **Require TLS**, the plugin switches the connection to TLS (AUTH TLS) before it sends the username and password. The control connection (password, commands, file names) and every data connection (backups, folder listings) are encrypted (PROT P). A server that refuses TLS gets no password, and one that refuses to encrypt the file transfers gets no files: the plugin never falls back to plain FTP by itself.

The plugin uses PHP's FTP extension, like WordPress's own FTP updates, and that extension can't check the server's certificate. So FTPS keeps your password and backups from being read on the way, but it can't prove that the server is really yours. For a verified connection, use [SFTP](#sftp), which checks the server's host key.

Things to know:

- Only explicit FTPS (AUTH TLS, usually port 21) works; implicit FTPS on port 990 isn't supported.
- If the server refuses TLS: "The server doesn't accept TLS encryption (FTPS), so the plugin didn't send your password. Ask your host to turn on FTP over TLS (explicit FTPS), or use SFTP. Choose plain FTP only for a server in your own network."
- If the TLS handshake fails: "The encrypted connection (TLS) to the server couldn't be set up, so the plugin didn't send your password: …. Check that the server offers FTP over TLS (explicit FTPS) on this port, or use SFTP."
- If the server accepts TLS for the login but not for the file transfers: "The server accepted TLS for the login but refused to encrypt the file transfers, so the plugin stopped before sending any file. Ask your host to allow encrypted data connections (PROT P), or use SFTP."
- FTP and FTPS need PHP's **ftp** extension; FTPS also needs it built with OpenSSL (almost every host has both). Without it, the destination can't be saved and existing ones show: "This server's PHP doesn't have its FTP extension, so FTP can't be used. Ask your host to enable PHP's FTP extension, or use SFTP." (or the same for FTPS), or "This server's PHP has its FTP extension, but without OpenSSL, so FTPS (FTP with TLS) can't be used. Ask your host to enable PHP's FTP extension with OpenSSL, or use SFTP."
- Uploads resume where they stopped when the server supports it (SIZE and REST); downloads resume too.

### Email

"Emails each backup file as an attachment. Only for small sites: mail servers limit the size of attachments."

| Field | What to enter | Default |
|---|---|---|
| **Send to** (required) | "One or more addresses, separated by commas. Backups contain your whole site, including user data: send them only to mailboxes you trust." Up to 10. | Empty |
| **Largest file (MB)** | 1 to 100. "Files above this size aren't emailed. Attachments grow by about a third when sent, and most mail services accept 20 to 25 MB per email in total. Lower the archive split size in the plugin settings so that the parts fit." | 20 |

Things to know:

- Each file of a backup is sent in its own email, the manifest last. Subjects look like "Backup of My Site: 20261012-030000-full-a1b2c3 (files, part 2)".
- Emails go through `wp_mail()`, so the site's email setup must work (Symelo SMTP helps).
- A file over the limit isn't sent: "… is …, more than the email limit of …, so it wasn't emailed. Send this site's backups to cloud storage or SFTP instead, or lower the archive split size in the plugin settings." Set **Settings → Advanced → Split archives into parts of** below the limit, for example 12 MB for a 20 MB limit.
- The plugin can't list, download or delete emails. A backup that is only stored by email has no **Restore** or **Copy to this server** action; the list says "Stored by email only: download the attachments and upload them on the Migration tab to restore."
- To restore from emails: save every attachment of the backup into one folder, upload them under **Migration → Upload from your computer**, then **Import**. An import replaces the whole site except WordPress core files and wp-config.php.
- **Test** sends "Test email from Symelo Backups on …" with a small attachment, `symelo-test.txt`.

---

## Restoring

There are three ways to restore:

| Situation | Use |
|---|---|
| The site works and you can log in | [Restore from the dashboard](#restore-from-the-dashboard) |
| WordPress is broken (white screen, fatal error, hacked) but the server and its backups are there | [The recovery file](#when-the-site-is-broken-the-recovery-file) |
| The server is gone, or you're setting up a site on an empty server | [A fresh WordPress with this plugin](#on-a-new-server) |

Make a backup of the current state first when you can: if the restore isn't what you wanted, you can go back.

### Restore from the dashboard

1. On the **Backups** tab, click **Restore** next to the backup.
2. The **Restore the backup from …** form opens:
   - A yellow box: "Your site will be in maintenance mode during the restore. Visitors see a short "back in a moment" message. Most restores take a few minutes; large sites take longer. Keep this browser tab open until it says it's done."
   - For a backup from another site, a red box: "This backup was made by another site (…). Backups are signed by the site that made them, and this signature can't be checked here, so there is no way to tell whether the backup was changed. Only restore it if you trust where it came from."
3. Under **What to restore**, untick the parts you want to keep as they are. Each part says what it replaces (table below).
4. Optional settings:
   - **Remove plugins and themes installed after the backup was made** (when the backup contains plugins or themes): "Leave this off to keep them. Files and folders the backup left out are never removed." Only whole plugins and themes that weren't on the site when the backup was made are removed. Everything the backup left out stays, for example because of the **Leave out** settings or because it couldn't be read. It isn't offered for backups before updates, which hold a single plugin or theme, or for backups made with version 1.0.16 or earlier, which don't record what they left out.
   - "Links are changed from https://old.example.com to https://example.com." when the backup was made at another address.
   - "This incremental backup builds on 3 earlier backups, which are used automatically."
   - **Restore from**: when the backup is in several places it can be restored from, choose which copy to use. This server is fastest. (Email copies can't be restored from.)
   - **Encryption password**, for encrypted backups: "Leave this blank to use the password saved in Settings. Enter a password only if this backup was made with an older one." It's required when no password is saved on this site any more, or the backup comes from another site.
   - For a backup from another site, tick "I trust this backup and want to replace this site with it."
5. Click **Restore now** and confirm "Restore this backup now? The parts you selected are replaced."

| Part | What restoring it does |
|---|---|
| **Database** | "Replaces all posts, pages, comments, users, orders and settings with their state on …. Anything added or changed since then is lost, and you may have to log in again." |
| **Plugins** | "Replaces the plugins in wp-content/plugins with the versions in the backup." |
| **Themes** | "Replaces the themes in wp-content/themes with the versions in the backup." |
| **Media uploads** | "Puts back the media files from the backup. Files uploaded since then are kept." |
| **Other content** | "Replaces the other files in wp-content, like must-use plugins and translations." |
| **WordPress core** | "Replaces wp-admin, wp-includes and the files in the main folder. wp-config.php is never overwritten." |

**Preparing.** First a job gets the backup ready while your site stays online: "Getting the backup ready. The restore starts as soon as it has been checked." It reads the backup's description and those of the backups it builds on, downloads the needed files from the destination if you restore from one (this needs disk space for the whole chain), checks every file's SHA-256 checksum, the signature and the encryption password. Errors stop it here, before anything changes, for example "The encryption password is wrong. Enter the password this backup was made with." or "An earlier backup that this incremental backup builds on is missing, so it can't be restored." A backup whose database doesn't fit this site is refused too: a multisite backup on a single site, a single-site backup on a network, or a network backup from another domain or path (see [Multisite](#multisite)).

**The restore page.** When everything is ready, your browser opens the restore page by itself. If it doesn't (for example because you closed the tab), the job's row under **Recent activity** says "Ready to restore. The link works until …" and has a **Continue to the restore** button; the page you started from shows "The backup is ready to restore." with the same button: "The link works for one hour. Your site is in maintenance mode while the restore runs." Only the administrator who started the restore sees the button. After the hour, start the restore again.

The restore page (title **Restore**) shows:

- **Backup**: **Backup from**, **Site**, **Contains**, **Size**, **Type** (for example "incremental, 4 backups in a row"), **Note**, **Encrypted**.
- **Server check**: **PHP**, **PHP extensions**, **Backup files**, **Encryption**, **Database** (a test table is created and dropped), **Folders** (write permission), **Disk space**, **Backup signature** (only for unverified backups, with a confirmation) and **Time limit**. Problems block the start; warnings need your confirmation.
- "Nothing has been changed yet. The restore replaces the parts listed above with the backup."
- Buttons: **Start the restore**, **Check again**, and **Cancel and go back to WordPress** (removes the prepared restore; nothing was changed).

Click **Start the restore**. The page shows **Restoring** with a progress bar and the steps (see [What happens during a restore](#what-happens-during-a-restore)). "Keep this page open until it has finished. If the connection drops, open the same link again: the work continues where it stopped."

When it's done: "Your site has been restored. The backup has been restored and maintenance mode is off." with notes such as "If WordPress asks you to log in, use your login from the time of the backup." and a **Go to your dashboard** button. The restore's working files are deleted.

A restore link must be started within an hour. Once started, the same link can continue a stopped restore for two days. Only one restore can be prepared while another one runs: a second one stops with "The restore tool could not be set up: Another restore is running on this site. Finish it first." Prepared restores that nobody touched for 3 days are deleted.

**Where the restore runs.** The restore page is an address of your site, `https://example.com/?symelo-restore=…#token=…`. The plugin answers it from its own folder early while WordPress starts, before the theme loads (once the restore has started, before every other plugin too), so the files being restored aren't in use. Nothing is copied into wp-content. When WordPress itself no longer loads, use the recovery file instead. The page doesn't use your login (the database is replaced during the restore): the token in the address is its key, so treat the address like a password while the restore runs.

### When the site is broken: the recovery file

You need a recovery file set up and downloaded beforehand (**Recovery** tab), its address with the key, and at least one complete backup on this server.

The recovery file restores **files only**: plugins, themes, media uploads, other content and WordPress itself. That is what usually breaks a site (a bad update, a crashed plugin or theme, damaged files). It doesn't touch the database. Once the site loads again, log in and restore the database on the **Backups** tab if you need it too (see [Restore from the dashboard](#restore-from-the-dashboard)).

1. Upload `symelo-recovery.php` to the site's main folder, where wp-config.php is, with FTP or your host's file manager. Keep its name.
2. Open the recovery address with its key (`https://example.com/symelo-recovery.php#key=…`). The page **Site recovery** lists the backups on this server, newest first (up to 200): date, type and note, what they contain and their size. Badges: **Verified** (signed by this site) or **Not verified**, **Encrypted**, **From …** (made at another address), **Files missing**.
3. Click **Restore…** next to the backup you want.
4. Under **What to restore**, choose the parts: every file part of the backup (the database isn't offered). **WordPress core files** is unticked by default. A backup that holds only the database can't be restored here: "Choose at least one part of the backup to restore." Optionally tick **Also remove plugins and themes installed after the backup was made** (offered for backups made with version 1.0.17 or later). If the backup is encrypted and the file doesn't know the password, enter the **Encryption password**. Click **Continue** (or **Back to the list**).
5. The **Server check** runs, as for a dashboard restore; its **Database** line says "The database isn't part of this restore." "Nothing has been changed yet. The restore replaces the files you chose with the backup's; the database stays as it is." Click **Start the restore** (or **Choose another backup**).
6. The restore first checks every backup file's checksum (**Checking the backup files**), then restores the files.
7. When it's done: "The files have been restored. The files of the backup are in place. The database wasn't changed.", the note "The database wasn't changed: logins, posts and settings are as they were. If the site needs the database of this backup too, restore it on the Backups screen now that WordPress loads again." and "The recovery file was deleted from the server. Download a new one on the Recovery tab of the plugin when you need it again." The file also deletes its working folder. If it couldn't delete itself, the note says "Delete symelo-recovery.php from your server now: it couldn't be removed automatically.", and the file refuses to run again: opening it shows **This recovery file has finished**.

Things to know:

- The recovery file runs without WordPress and doesn't need a login.
- It keeps its working files in a folder next to it whose name starts with `symelo-recovery-data-`. The folder it is in must be writable for the web server.
- It only sees backups in this server's backup folder. Packages in the import folder aren't listed.
- It knows the folders and the encryption password from the time you downloaded it, so you usually don't need to type the password. If one of them changed since, download the file again while WordPress still works (the Recovery tab tells you). It doesn't contain the database login.
- It writes nothing but its own working folder and the restored files: no maintenance mode (the site is broken anyway while you use it) and no other files.
- Recovery files downloaded before version 1.0.18 also restored the database. After updating, download the file again: the Recovery tab asks for it.
- A wrong key opens the page **This key doesn't open the recovery file**. If you enter a wrong key too often, the page is locked for 15 minutes. See [The restore or recovery page is locked](#the-restore-or-recovery-page-is-locked).
- It needs PHP's openssl or sodium extension to open its details; where it needs sodium and PHP lacks it, it uses WordPress's own copy of the library in the same folder (`wp-includes/sodium_compat`).

### On a new server

Install WordPress and this plugin on the new server first, then bring the site in. With a migration package, import it on the new site's Migration tab: see [Move to a new host](#move-to-a-new-host) for the complete steps.

If you only have regular backups at a destination (no migration package), install WordPress and this plugin on the new server at the **same address** as before, add the destination with the same settings, click **Look for backups at destinations** on the Backups tab, and restore. The new installation can't verify the old signatures, so the backups show as from another site and you confirm that you trust them. If the address is different, open **Look for backups at destinations** and enter the old address's folder (see [After a domain change](#after-a-domain-change)), or download the backup's files from the destination and import them under **Migration → Upload from your computer**.

### What happens during a restore

The restore works through these steps, in short slices, so PHP's time limit doesn't matter. A restore from the dashboard runs inside WordPress and keeps the parts WordPress loads on every request (core files, must-use plugins, drop-ins and the database) aside until the last step; the recovery file writes files in place directly and never changes the database.

| Step | What happens |
|---|---|
| **Checking the backup files** | Recovery file only (the dashboard already checked them): every file's SHA-256 checksum is compared with the manifest. |
| **Turning on maintenance mode** | Dashboard: the plugin's own maintenance mode. Every other visitor gets a short page, "Briefly unavailable for scheduled maintenance. Check back in a minute." (with HTTP status 503, so search engines come back later), and only this restore runs on the site. WP-CLI keeps working. Each step renews it for 15 minutes, so it ends by itself 15 minutes after the restore's last step. During the restore the plugin loads before every other plugin; on multisite it is the only network-active plugin until the restore ends, then the network's plugins are put back. Recovery file: no such step; it has no maintenance mode. |
| **Restoring files** | The archives of every backup in the chain are extracted in order, full backup first. After each backup, files it recorded as deleted are removed. Only the chosen parts are written. Dashboard: plugins, themes, uploads and other files are restored in place; WordPress core files (wp-admin, wp-includes, the files in the main folder), must-use plugins (`wp-content/mu-plugins`) and drop-ins (PHP files directly in wp-content, like `object-cache.php`) are unpacked into the restore's working folder first. The plugin's own folder is never restored over: the site keeps the version of Symelo Backups and Migration you have installed. |
| **Removing plugins and themes installed after the backup** | Only with the "remove plugins and themes" option: plugins and themes that weren't on the site when the backup was made are deleted. Anything the backup left out is kept, and so are files and folders that aren't a plugin or theme; the restore's log names them. When the plugins or themes folder is a symbolic link, nothing is deleted there. |
| **Restoring the database** | Dashboard only (the recovery file never restores the database). The newest backup's database dump is imported table by table. With a different table prefix, the tables are renamed, and the user roles and user settings are renamed too. Dashboard: the tables are imported next to the live ones under temporary names starting with `sbt…_` (a short code of the site's table prefix), so the site keeps using its current database until the last step. Temporary tables left by an earlier attempt are removed first. |
| **Updating addresses in the database** | Dashboard only, and only when the address or folder changed: old addresses and folder paths are replaced (see [Address replacement](#address-replacement)). The progress shows the table and its rows ("wp_postmeta (table 14 of 29), 12,000 of 48,000 rows"), and the log gets a line for every table that changed ("wp_posts: updated 1,204 of 3,310 rows."). |
| **Finishing up** | When the database was restored, the stored permalink rules are deleted (WordPress rebuilds them on the first visit). Dashboard: the waiting core files, must-use plugins and drop-ins are moved into place, each file in one move ("Moved … core files, must-use plugins and drop-ins into place."); this site's security keys are copied into the restored tables; then the restored tables replace the live ones in one step ("Replaced the database tables with the restored ones."), the old tables are deleted and WordPress's object cache is emptied. Maintenance mode is turned off and the restore's working files are deleted. Recovery file: it resets PHP's code cache, then deletes its working folder and itself. |

The restore never extracts files outside the WordPress folder: absolute paths, `..` and symbolic links in an archive are refused.

**When a file can't be written.** If the disk is full, the restore stops at that file: free up space and click **Try again**. If the server doesn't allow it to replace a file, the restore continues, and the last page says how many files couldn't be written; the log, which opens by itself, names them. Correct the permissions and restore the files again.

**What the restore screen shows.** While it loads, the first card already says where the restore stands, straight from the server: "Getting the restore ready. Nothing has been changed yet.", "A restore is in progress. It is at step 3 of 6 (Restoring the database), about 45% done." or "The restore has stopped…". While it runs: **Step 3 of 6: Restoring the database**, the progress bar with the percentage and what is being done (for example the table), "Running for 4 min 12 s · progress saved 3 s ago", and the list of steps. The **Log** lists the restore's own messages and every request the page sends, with what the restore was doing after it ("Page: Request "run": HTTP 200 in 15.0 s: Updating addresses: wp_postmeta (table 3 of 5), 484,738 of 1,000,000 rows."); failed requests are logged with their HTTP status and the beginning of the server's answer, and the log opens by itself. Each request works for about 15 seconds; while the page waits for one, it says "Still working… 12 s on this part of the restore", and the log gets "Still waiting for the answer to "run" (30 s)." every 30 seconds. The page's own lines survive a reload of the tab: they appear under "--- Before this page was reloaded ---", so a copied log shows what happened before.

**Opening the page again** (after closing the tab, a dropped connection or a reload) shows the restore where it is: "This restore was already started on …. This page continues it from where it is." If the server is still working on a step that was started before, the page says "The server is still finishing a step that was started earlier… Waiting …" and carries on by itself.

**When the browser pauses the page** (browsers stop timers in background tabs, and some freeze them), the page notices when it becomes active again: it stops waiting for a request whose answer can't come any more ("The browser paused this page…") and asks again, and if nothing is being asked while the restore runs, it continues by itself ("The page wasn't asking the server for the next part; continuing.").

**When the server doesn't answer**, the page doesn't wait forever: requests stop after a time limit (45 seconds for loading the status, 3 minutes for a work step), short interruptions are retried by themselves, and then the page explains what happened, for example "The server didn't answer", "The server couldn't be reached", "The server's answer couldn't be read" (PHP warnings or a security service changed it), "A firewall blocked the request" or "The server stopped the request" (a time limit of the host), each with what to do and a **Try again** button. The card **If the restore can't continue** at the bottom of the page explains how to continue, when to use the recovery file instead, and how maintenance mode ends.

**If a step fails**, the page shows "This step stopped: …" with the reason and a hint, and two buttons: **Try again** continues where it stopped; **Start this step over** begins the step from scratch. Click **Copy the log** under **Log** when you contact support. The site stays in maintenance mode while the restore is paused, but not forever: a restore from the dashboard ends it by itself 15 minutes after its last step. Visitors then see the site again. (The recovery file has no maintenance mode.) After a stopped dashboard restore it still runs on its old WordPress core files and database, but plugins, themes and media may already be partly restored: finish the restore (open its address again and click **Try again**, which turns maintenance mode back on) or repeat it.

### What a restore doesn't change

- **wp-config.php** is never overwritten, so a restore can't lock you out of your database. Backups don't contain it.
- **Your site's security keys and salts** stay as they are: backups don't contain the ones WordPress stores in the database, and a restore copies the site's current ones into the restored database. Passwords and sign-ins saved in this plugin stay readable.
- Files created after the backup stay in place: media uploaded since, and plugins and themes added since (unless you tick the "remove plugins and themes" option).
- Database tables that aren't in the backup (for example from a plugin installed later) stay.
- The plugin's own folder and its backup folder, a recovery file and its working folder, and `.maintenance` are never touched.
- Folders in the WordPress folder other than wp-admin, wp-includes and wp-content aren't in backups, so they aren't changed.
- Restoring the database also restores this plugin's own settings, schedules and destinations as they were then. Your list of backups isn't affected, because backups are files, not database rows.

---

## Migrating and cloning

A migration package goes into a WordPress site with this plugin installed. On a new server, install WordPress and the plugin first (see [Move to a new host](#move-to-a-new-host)). The package reaches the new site in one of these ways:

| Way | When to use it |
|---|---|
| **Pull from another site** (migration link) | WordPress and this plugin are installed on the new site, and the new site can reach the old one over the internet. Fastest: server to server. |
| **Upload from your computer** or **Files uploaded by FTP** | WordPress and this plugin are installed on the new site, but it can't reach the old one (or you have the files already). |

### Creating the package

On the old site: **Migration → Create migration package**. Save the package key right away. See [Export this site](#export-this-site).

A package contains every component, WordPress core included. It doesn't contain wp-config.php, which holds the database password and the security keys: the new site keeps its own. It is encrypted with its package key unless you untick that when you create it: a migration link carries the key, and for an uploaded package you enter the package key as its password. (Versions before 1.0.18 called it the installer key.) (Packages made before 1.0.5 were encrypted only when encryption was on in the old site's settings, with that password.)

### Importing into an existing WordPress site

1. On the new site, install WordPress (if needed: the same version as the old site or newer) and this plugin.
2. Get the package there: paste the migration link under **Pull from another site** and click **Download the package**, or upload the files. Then click **Review and import** at the top of the Migration tab.
3. Under **Packages ready to import**, click **Import**, enter the package key if the package was uploaded (a pulled one needs nothing), tick the confirmation and click **Import and replace this site**.
4. Follow the restore page to the end.
5. Log in with a username and password from the old site.

An import replaces the database, plugins, themes, media and other content. It never touches WordPress core files or wp-config.php: the new site keeps its own database login and security keys (also the ones WordPress stores in the database). Use the same or a newer WordPress version on the new site as on the old one. When the package was made with a newer WordPress, the import form shows a warning before you start ("This package was made with WordPress …, and this site runs …. An import never replaces WordPress itself, so update WordPress here first, then import."), and preparing the import adds this warning to the job's log: "This package was made with WordPress …, but this site runs WordPress …. An import doesn't change WordPress itself, so plugins, themes and the database from the newer version may not work here. Update WordPress on this site first (Dashboard → Updates), then import." The import isn't stopped, so check the version before you import.

### Address replacement

When the backup or package was made at another address, the old address is replaced with the new one throughout the database:

- `http://` and `https://` forms, addresses without a scheme (`//old.example.com`), JSON-escaped (`https:\/\/old.example.com`) and URL-encoded forms;
- inside serialized data (as many plugins store their options), with the string lengths corrected;
- without changing longer addresses that merely start the same way (`old.example.com.au` stays as it is);
- the WordPress address (siteurl) too when it differs from the site address, and the server folder path when the site moves to another folder.

Post GUIDs are left alone.

Rows are found by their table's primary key. A table without one is updated by a unique index whose columns can't be empty, or, when it has none and up to 20,000 rows, by the rows' values (all copies of a repeated row are updated). A bigger table without any key is left as it is, with a warning in the log: "The table … has no primary key or unique index and about … rows, too many to update its addresses safely without one, so they weren't changed. If a plugin keeps addresses there, change them in that plugin's settings, or with a search-and-replace tool."

A value whose new address would be longer than its column allows is never cut off: it keeps the old address, and the log says where, for example "Skipped wp_redirection_404.referrer in the row with id 1234: the new value would be 262 characters long, but the column holds at most 255 characters, so it keeps the old address. Change it by hand if it matters."

On a dashboard restore of your own backup, addresses are only replaced when the backup's address differs from this site's address.

### After a migration

- You log in with the old site's usernames and passwords.
- This plugin's settings, schedules and destinations come with the database. The new site has its own security keys (an import keeps the new site's), so saved passwords, keys and sign-ins of the old site can't be decrypted: destinations show **Needs attention** or **Reconnect needed** ("The saved sign-in can't be read anymore (the site's security keys changed). Connect again."). Enter the values again and connect again, or remove the destinations you don't want here. Set the encryption password again. (If both sites define the same `SYMELO_BACKUPS_KEY` in wp-config.php, they keep working.)
- Check the **Schedules** tab: a clone runs the same schedules as the original, to the same destinations.
- Backups made on this server before the import may now show as from another site. See [Backups marked as from another site](#backups-marked-as-from-another-site).
- Set up a recovery file on the new site and download it.
- If the site should move on to its final domain (for example after testing at a staging address), see [Switch to the final domain](#switch-to-the-final-domain).
- The imported package is deleted from the import folder 7 days later (see **Automatic cleanup** under [Import a site into this one](#import-a-site-into-this-one)).

### Multisite

- A backup of a multisite network contains every site's tables and the whole uploads folder.
- A network can only be moved to a server where it keeps its domain and path: set up WordPress there as a network at the same address first (**Tools → Network Setup**), with this plugin network-activated, then import the package. The plugin can't move a network to another domain or path (versions before 1.0.18 could, with the standalone installer).
- An import on the Migration tab, and a dashboard restore of a network backup's database, only work for a network at the same domain and path. Otherwise they're refused before anything changes, for example: "This network package was made at …, but this network is at …. An import can't move a network to another domain or path: import it into a network set up at …."
- A multisite package or backup can't go into a single site, and a single-site one can't go into a network. For example: "This package comes from a multisite network, but this site is a single site. Importing it here would break the site. Set up a network at the same address first (Tools → Network Setup), with this plugin network-activated, then import the package there."
- These checks only concern the database: restoring only files (plugins, themes, media, other content) is always possible.
- The **Switch to the final domain** card is for single sites. On a network it says: "This is a multisite network. Its domain can't be changed here: change the network's domain with WP-CLI (wp search-replace) or your hosting provider's tools."
- The plugin has no option to move a single site into a network, or one site out of a network: backups and packages always cover the whole network.

---

## Backups before updates

With **Settings → Before updates → Back up before updates** on (the default), the plugin makes a quick backup right before WordPress downloads an update:

| Update | What is backed up |
|---|---|
| A plugin | The database and that plugin's folder. |
| A theme | The database and that theme's folder. |
| WordPress | The database and WordPress core (wp-admin, wp-includes and the files in the main folder). |

Details:

- It works for updates you start and for automatic updates. New installs and translation updates are skipped.
- When several plugins are updated together from **Dashboard → Updates** or automatically, the database is backed up once, with the first one.
- It runs in the same request as the update, within about 60 seconds in total. If it can't finish in time, or another backup is running, it's skipped and the update goes ahead. An update is never blocked. **Settings → Before updates** shows how the last one went.
- These backups stay on this server; they aren't copied to destinations. They follow the encryption setting.
- They appear in the list with the type **Pre-update** and a note like "Before updating the plugin Akismet". The newest 3 are kept (**Keep the newest … of these backups**; the backups of plugins or themes updated together from **Dashboard → Updates**, or automatically in one go, count as one and are removed together; the Plugins screen updates them one by one, so there each backup has its own database copy and counts on its own); they don't count towards the other local backups.
- No success email is sent for them; failures are emailed like other backups.

**Undo a bad update:** on the **Backups** tab, click **Restore** next to the **Pre-update** backup. To put back only the old plugin version, tick **Plugins** and untick **Database**. Tick **Database** too if the update changed the database and the new version left it in a state the old one can't use.

---

## Encryption

### What is encrypted

| Setting | Encrypted | Not encrypted |
|---|---|---|
| **Encrypt the database** | The database file (`….database.sql.gz.enc`). | File archives, file index, manifest. |
| **Encrypt everything** | The database file, every file archive part and the file index (`.enc`). | The manifest. |

The manifest (`manifest.json`) is never encrypted, so the plugin can list and check backups without the password. It contains the site's name and address, the WordPress folder path, the table names with their row counts, the number and total size of files, the backup's checksums, and for incremental backups the paths of deleted files.

Files are encrypted on this server before they're uploaded, with XChaCha20-Poly1305. The key is made from your password with Argon2id when PHP has the sodium extension, or otherwise with PBKDF2-SHA256 and 600,000 rounds. Argon2id uses 64 MB of memory, or 256 MB when PHP's memory limit on the server that makes the backup is unlimited or at least 512 MB; the server that restores it needs as much. A wrong password is detected before anything is decrypted, and any change to an encrypted file is detected.

### The password

- The password is saved in the database, encrypted (see [Privacy and security](#privacy-and-security)), so scheduled backups can encrypt without asking.
- **If you lose the password, encrypted backups can't be restored by anyone.** Keep it in a password manager.
- You need it to restore a backup on another site or server, and to import a migration package encrypted with this site's settings (packages encrypted with their package key need that key instead).
- A dashboard restore uses the saved password automatically. A restore of the database brings back the password that was saved at that time.
- The recovery file knows the password that was set when you downloaded it. After a change, download it again (the Recovery tab reminds you).

### Changing or removing the password

- Enter a **New password** and **Repeat it** under **Settings → Encryption → Change the password**, then **Save changes**: "Encryption password saved. Keep it somewhere safe: without it, encrypted backups can't be restored."
- "Changing it applies to new backups only: older ones still need the password they were made with." Keep the old password as long as you keep backups made with it. To restore one, enter its password in the **Encryption password** field of the restore form.
- With **Encrypt everything**, the next incremental backup after a password change becomes a full one.
- **Remove password** (in the **Remove the password** card) turns encryption off: "New backups are no longer encrypted. Existing encrypted backups keep needing the password, so don't forget it."
- Don't change the password while a backup runs: "The encryption password changed while the backup was running. Please start the backup again."

---

## Retention and disk space

### Where the rules apply

| Rule | Set in | Applies to |
|---|---|---|
| Local | **Settings → Retention**: keep the newest 5, no age limit (defaults) | Every backup on this server except backups before updates: manual backups, scheduled backups, migration packages and copies made with **Copy to this server**. |
| Before updates | **Settings → Before updates**: keep the newest 3 | Pre-update backups on this server. Those of plugins or themes updated together from **Dashboard → Updates** or automatically count as one. |
| Per schedule | **How many to keep** of each schedule: keep the newest 7 (default) | That schedule's backups at each of its destinations; on this server too when the schedule has no destination. Backups found in another site's folder (see [After a domain change](#after-a-domain-change)) are never removed by it. |

Rules run after each backup (the local rule, or for backups before updates their own rule, plus the schedule's rule for scheduled backups) and once a day for everything.

How the rules decide:

- A backup is removed when it's beyond **Keep the newest** or older than **delete them after … days**. 0 means no limit for that part.
- The newest backup a rule covers is always kept, so an age limit can't remove everything when backups stop for a while.
- **Chains are kept complete**: a backup that a remaining incremental backup at the same place builds on is never removed. With incremental schedules you may therefore see more backups than the number you set, until a new full backup starts a new chain.
- The backup that was just made is never removed by its own run.
- Backups on this server that a prepared or interrupted restore needs are kept until that restore is finished or has expired.
- Backups you start yourself and copy to destinations aren't removed at destinations by any rule. Delete them on the Backups tab when you no longer need them.
- Migration packages count towards the local rule. Creating a package can push out an older local backup.
- Packages in the import folder aren't covered by any rule: delete them under **Migration → Packages ready to import**.
- Backups found in another site's folder at a destination (an older address, see [After a domain change](#after-a-domain-change)) are never removed automatically.

### Disk space

- Every backup is made on this server first. Expect roughly the compressed size of your site for a full backup, much less for incremental ones. Images and videos hardly compress.
- A backup doesn't start with less than 50 MB free. Before the database and file steps it estimates the space needed; it stops when there clearly isn't enough ("There isn't enough free disk space for the file archives: at least … is needed and only … is free. Free up space or remove old backups, then try again.") and warns when it's tight ("Disk space is tight: … may need up to … and … is free. The backup continues, but it may fail if the disk fills up.").
- Restoring from a destination downloads the needed files to this server first.
- Uploading or pulling a package needs its size plus 50 MB free.
- The free space is shown on the Destinations tab (**This server**), in **Settings → Retention** and in Site Health.

To free space: lower **Keep the newest** in **Settings → Retention**, delete old backups on the Backups tab, delete imported packages on the Migration tab, or exclude large folders you don't need (caches, old archives).

---

## How-to recipes

### Daily database, weekly full, to Google Drive and S3

1. Add a **Google Drive** and an **Amazon S3** destination and make sure both tests pass.
2. On **Schedules**, add a schedule:
   - **Name**: "Daily database", **How often**: **Every day**, **Time**: 02:00.
   - **What to back up**: only **Database**. (A database-only backup is always complete on its own.)
   - **Where to keep it**: both destinations.
   - **Keep the newest** 30 backups.
3. Add a second schedule:
   - **Name**: "Weekly full", **How often**: **Every week**, **Day of the week**: Sunday, **Time**: 03:30.
   - **Type**: **Full every time**.
   - **What to back up**: everything you need.
   - **Where to keep it**: both destinations. **Keep the newest** 8 backups.
4. In **Settings → Retention**, set how many stay on this server, for example 7.

Both schedules also leave their backups on this server, where the local rule applies.

### Move to a new host

1. On the new host, install WordPress (with your host's installer, or from wordpress.org), the same version as the old site or newer. Its content doesn't matter: the import replaces it. If you keep the same domain and it still points to the old server, use the address your host gives you for the new server (a temporary address), or see [Test at a temporary address, then go live](#test-at-a-temporary-address-then-go-live).
2. Install and activate this plugin there (**Plugins → Add New Plugin**).
3. On the old site: **Migration → Create migration package**. Save the package key and copy the **Migration link**.
4. On the new site, get the package there:
   - **Migration → Pull from another site**: paste the link and click **Download the package** (server to server, the fastest way); or
   - on the old site, click **Download all** (one ZIP with every package file) and unzip it on your computer, then on the new site choose all its files under **Upload from your computer**, or upload the folder by FTP into the **Import folder** and click **Look for packages**.
5. Click **Review and import** at the top of the Migration tab. For uploaded files, enter the package key as the **Encryption password**. Tick the confirmation and click **Import and replace this site**, then follow the restore page to the end.
6. Log in with your username and password from the old site. Point the domain to the new server if you haven't yet, and check the site.
7. On the new site: check destinations and schedules, add back any of your own lines from the old wp-config.php (the new site keeps its own file), and set up a recovery file.

### Clone production to staging

1. On the staging site (WordPress and this plugin installed), protect it from sending email to customers. With Symelo SMTP, add `define( 'SYMELO_SMTP_DELIVERY', 'log_only' );` to its wp-config.php before the import.
2. On production: **Migration → Create migration package**, copy the migration link.
3. On staging: **Migration → Pull from another site**, paste the link, **Download the package**, then **Review and import**.
4. After the import, log in with your production account. On staging, open **Schedules** and turn off or delete the schedules you don't want there, and review **Destinations**. (They come from production; see [After a migration](#after-a-migration).)

If staging can't reach production over the internet (for example both run on the same private network), upload the package files instead, or ask a developer about the `symelo_backups_pull_allow_private_urls` filter.

### Test at a temporary address, then go live

For a move to a new host where you want to check the site before the domain points there:

1. Install WordPress and this plugin at the new host under a temporary address (many hosts give you one).
2. Import the old site there (see [Move to a new host](#move-to-a-new-host)) and check it at the temporary address.
3. Point the domain's DNS to the new host and add the domain (with an HTTPS certificate) in the new host's settings.
4. On the new site: **Change domain** in the notice, or **Migration → Switch to the final domain**. Run the dry run for the real address, back up the database, then **Change the domain now**. When the page says "The domain change is complete", click **Open the new admin** and log in again at the real address.

### Restore one plugin

- **After a bad update**: restore the **Pre-update** backup with only **Plugins** ticked. It contains just that plugin. See [Backups before updates](#backups-before-updates).
- **From a regular backup**: restoring **Plugins** puts back every plugin as it was then, which also undoes newer updates of other plugins. To get just one plugin from an unencrypted full backup, download its **Files** parts, extract `wp-content/plugins/plugin-name/` with an archive tool, and upload that folder by FTP.

### Back up a small server gently

1. **Settings → Advanced → Speed**: **Gentle, for small servers**.
2. Lower **Compression** to 3 or 4: less CPU, slightly bigger files.
3. Leave out what you don't need: caches, old archives, `node_modules`.
4. Use an **Incremental** schedule at a quiet time, so most runs only save changed files.
5. If backups still stop with "The job stopped three times in a row because PHP ran out of memory/time…", see [Time and memory limits](#time-and-memory-limits).

### Keep backups mostly offsite

Every backup is made on this server first, and the plugin always keeps at least the newest one there (needed for quick restores and the recovery file).

1. Add at least one destination and tick it in your schedules.
2. In **Settings → Retention**, set **Keep the newest** to 1. (0 means no limit, not "none".)
3. Use **Full every time** schedules if you want only one backup on this server. With incremental schedules, the current chain stays on this server until a new full backup starts.

### Run backups from a system cron job

When your host blocks the site's requests to itself, or WP-Cron is turned off (`DISABLE_WP_CRON`), let the server's cron run the work. `wp symelo-backups run` starts the scheduled backups that are due, then works on the queued jobs until none are left.

For example, every 5 minutes:

```sh
*/5 * * * * cd /path/to/wordpress && wp symelo-backups run --max-seconds=270
```

The daily maintenance (retention, cleanup, keeping cloud sign-ins alive) still runs through WP-Cron. With WP-Cron off, add `wp cron event run --due-now --quiet` to the same cron job.

`--max-seconds` ends the run before the next cron job starts; the rest continues in the next run. `wp symelo-backups run` doesn't pause between steps and doesn't wait for a busy server.

Without WP-CLI, let a system cron job on the server request WordPress's own `wp-cron.php` instead. It runs the plugin's scheduled tasks: due schedules start, and queued jobs keep moving. Turn off WordPress's own trigger in wp-config.php:

```php
define( 'DISABLE_WP_CRON', true );
```

and request `wp-cron.php` every 5 minutes (your host's control panel usually has a page for cron jobs):

```sh
*/5 * * * * curl -s "https://example.com/wp-cron.php?doing_wp_cron" > /dev/null
```

Work then moves on at each request, so backups take longer than with WP-CLI. No login or password is involved.

---

## Troubleshooting

### Start here

1. On the **Backups** tab, look at **Recent activity** and open **View log** of the failed job. The last lines usually say exactly what went wrong.
2. Check **Tools → Site Health**.
3. On the **Destinations** tab, click **Test** for each destination.

### Jobs don't start or get stuck

The job stays at "Waiting to start…", or Site Health says "A backup job is stuck".

- Only one job runs at a time. "Waiting for the job before it to finish…" means another job is still running.
- Keep the **Backups** screen open for a minute: it runs steps itself. If the job moves now, the background start is blocked.
- Common causes: a firewall or security plugin blocking requests from the site to itself, HTTP authentication on a staging site, or WP-Cron turned off. **Site Health → Info → Symelo Backups and Migration → Background runner** shows when the runner last ran and any error sending its request.
- Fix: allow the site's requests to `wp-admin/admin-ajax.php`, or run the work from a system cron job (see [Run backups from a system cron job](#run-backups-from-a-system-cron-job)).
- A job you don't want any more: click **Cancel** on its progress card.
- Schedules don't run at all: check that WP-Cron runs. **Scheduler event** under **Site Health → Info → Symelo Backups and Migration** should say **Scheduled**. Without WP-Cron, `wp symelo-backups run` from a system cron job starts due schedules too.
- **Run now** says "A backup for this schedule is already running.": wait for that backup, or cancel it.

### Time and memory limits

The plugin works in short steps and saves its place after each one. When PHP is killed during a step, the next step continues from the last saved point with shorter steps. After three interruptions in a row, the job fails with one of these messages:

| Message | What to do |
|---|---|
| "The job stopped three times in a row because PHP ran out of memory. Ask your host to raise the PHP memory limit, or exclude very large files or folders in Settings, then try again." | As it says. Very large single files are the usual cause. |
| "The job stopped three times in a row because PHP ran out of time. Choose the speed "Gentle, for small servers" in Settings → Advanced (it works in shorter steps), or ask your host to raise max_execution_time, then try again." | As it says. |
| "The job stopped three times in a row before a step could finish (the server ended the request). Try the speed "Gentle, for small servers" in Settings → Advanced and check the PHP error log. Last error: …" | As it says; the last error helps your host. |

### Not enough disk space

| Message | What to do |
|---|---|
| "There is only … of free disk space on this server, which isn't enough to make a backup. Free up space or remove old backups first." | See [Disk space](#disk-space). |
| "There isn't enough free disk space for the database backup / the file archives: …" | Same. |
| "The archive part … wasn't written completely. The disk may be full." | Same. |

### Destination errors

| Message | Cause and fix |
|---|---|
| "Uploading to … failed: … The backup is still kept on this server." | The backup is fine; only the copy failed. The reason follows the colon. Fix the destination and test it; the next backup copies again. Temporary problems (rate limits, server errors, network trouble) are retried automatically first. |
| "… isn't connected yet. Open the destination on the Destinations tab and click "Connect …"." | Connect the account. |
| "Access to … was revoked or has expired. Reconnect … on the Destinations tab." | Click **Reconnect**. For OneDrive, also check that the client secret hasn't expired. |
| "The server's host key fingerprint isn't saved yet…" / "The server's host key doesn't match the saved fingerprint…" | SFTP. See [SFTP](#sftp). |
| "The server didn't accept the username and password." / "The server didn't accept the private key…" | SFTP login. Check the username and the key in `~/.ssh/authorized_keys`. |
| "The server doesn't accept TLS encryption (FTPS)…" / "The encrypted connection (TLS) to the server couldn't be set up…" | FTPS: the server (or this port) has no TLS. Check the port with your host, or use SFTP. See [FTP / FTPS](#ftp--ftps). |
| "The server accepted TLS for the login but refused to encrypt the file transfers…" | FTPS: ask your host to allow encrypted data connections (PROT P), or use SFTP. |
| "Logging in failed. Check the username and password." | FTP / FTPS login, with the server's reply in brackets. |
| "Couldn't connect to … on port …. Check the server name and port, and that the server allows connections from this site's IP address." | The server isn't reachable from your host. Ask both sides about firewalls. |
| "Enter the endpoint region as shown on the Backblaze Buckets page, for example us-west-004." | B2 region. |
| "Request signing doesn't work on this server…" | S3: contact support. |
| "Endpoint URL: use https://. Plain http:// is only accepted for a server in your own network…" | S3-compatible storage with a custom endpoint: use the `https://` address of the service. |
| "Tenant: enter the Directory (tenant) ID from the app's Overview page…" | OneDrive: see [OneDrive / Microsoft 365](#onedrive--microsoft-365). |
| "… is …, more than the email limit of …, so it wasn't emailed…" | Email. See [Email](#email). |
| "The email couldn't be sent: … Check this site's email setup (for example with Symelo SMTP), and that the mail server accepts attachments of this size." | Email. Check the site's email setup. |
| "The destination "…" is turned off and was skipped." | Turn it on again, or untick it in the schedule. |
| "A saved password or key can't be decrypted any more (the site's security keys changed). Enter it again." | See [The saved value can't be decrypted any more](#the-saved-value-cant-be-decrypted-any-more). |

### Backups at a destination don't show up

- Click **Look for backups at destinations** on the Backups tab.
- By default the plugin only looks in this site's folder, which is named after the site's current address (for example `SymeloBackups/example.com/`). After a change of address, the older backups are in the old folder: see [After a domain change](#after-a-domain-change).
- Google Drive only shows files the plugin itself created, with the same Google app.
- Email can't be listed.
- Open the log of the **Destination check** job under **Recent activity**: "The backups on … could not be listed: …" names the problem.

### After a domain change

Backups at destinations are stored in a folder named after the site's address. After a move to a new domain (or a new path), new backups go to a new folder, and the older ones stay in the old one. To see them again:

1. On the Backups tab, open **Look for backups at destinations**.
2. Enter the old folder under **Site folder**, for example `old-domain.com`, or click **Show the folders at my destinations** and pick it.
3. Click **Look for backups**.

The backups found there are added to the list. They show as from another site, so restoring them asks you to confirm, and their old address is replaced with the current one. They're downloaded from the old folder, new incremental backups never build on them, and schedule retention never deletes them: delete them yourself when you don't need them any more.

A multisite network's database can't be restored at another address this way: restore it into a network set up at the old address (see [Multisite](#multisite)).

### Backups marked as from another site

The list shows "From https://…" and restoring asks you to confirm that you trust the backup. That happens when:

- the backup was made by another site (an import, or a destination folder shared by mistake);
- the backup was found in the destination folder of another address, for example this site's old domain (see [After a domain change](#after-a-domain-change));
- the backup's manifest was changed after it was made;
- this site's security keys changed since the backup was made: new WordPress salts in wp-config.php, adding or changing `SYMELO_BACKUPS_KEY`, or an import of another site's database. The plugin then can't read its signing key any more and creates a new one, so all older backups look foreign, even with this site's own address. The plugin tells you when this happens, and **Tools → Site Health** shows "Older backups show as made by another site".

If you know the backup is yours, tick the confirmation and restore it.

### Restore problems

| Message or situation | What to do |
|---|---|
| "This backup is encrypted. Enter the password it was made with." / "The encryption password is wrong…" | Enter the password that was set when the backup was made. |
| "An earlier backup that this incremental backup builds on is missing, so it can't be restored." | A chain member was deleted. Restore the full backup of the chain, or another chain. |
| "This file was encrypted with Argon2id, which needs the PHP sodium extension…" | Ask your host to enable the sodium extension. |
| "The restore tool could not be set up: Another restore is running on this site. Finish it first." | Another restore's maintenance mode is on. Finish that restore (open its page again), or wait: its maintenance mode ends 15 minutes after its last step. |
| "The restore tool could not be set up: …" / "The restore could not be prepared in the backup folder. Check the free disk space and the folder permissions." | The restore keeps its plan in the backup folder (`…/restore/`). Check the free disk space and that the web server can write to the backup folder. |
| A page **This restore link doesn't work**: "The link is wrong or incomplete, it has expired, or it was already used. A restore link has to be opened within an hour, and works for one restore only." | Restore links expire after an hour if not started, and after two days once started. Go back to the Backups tab and start the restore again; if WordPress doesn't load any more, use your recovery file. When the restore has finished, its address shows your site's normal page. |
| A page **This key doesn't open the recovery file**: "The key is wrong or incomplete." | Copy the whole address with its key again (it ends with a long code after `#key=`). Use the key that belongs to this copy of the file. If WordPress still works, set up a new recovery file under **Backups → Recovery**; otherwise ask your hosting provider. |
| A page **This recovery file no longer works**: "This recovery file was turned off or replaced by one with a new key in the plugin, so it won't run." | Use your newest recovery file. The page also says: "If the backup folder was moved, download a new recovery file too: this one looks for the backups in the old place." While WordPress works, download a new one under **Backups → Recovery**. |
| A page **This recovery file has finished** | The file has already restored the site's files and couldn't delete itself. Delete it and its `symelo-recovery-data-…` folder from the server, and download a new one when you need it. |
| "The recovery file can't create its working folder … next to it." | Make the site's main folder writable for the web server, or ask your host, then try again. |
| "This link can't be used. It has expired, was already used, or isn't complete…" | Shown when the restore page was already open and the link stopped working. As for the pages above. On the recovery page the text says the key isn't right for this recovery file. |
| "This backup comes from a multisite network, but this site is a single site…" / "This backup comes from a single site, but this site is a multisite network…" / "This network backup was made at …, but this network is at …" | The database doesn't fit this site. See [Multisite](#multisite). Restoring only files is still possible. |
| "A statement in the database backup is larger than this database server accepts (max_allowed_packet is … MB)." | Ask your host to raise `max_allowed_packet` for MySQL/MariaDB. |
| "The database user can't create and delete tables: …" | Give the database user all privileges on the database. |
| "The web server can't write to …" | Fix the folder permissions, then click **Check again**. |
| The site still says "Briefly unavailable for scheduled maintenance" | The restore stopped. Open the restore page again and click **Try again**. After a restore from the dashboard, the message goes away by itself 15 minutes after the restore's last step. The recovery file has no maintenance mode; if a `.maintenance` file in the WordPress folder is left from an installer or recovery file of a version before 1.0.18, delete it (WordPress also ignores it after 10 minutes). |
| The restore page stays on its first card, and after 15 seconds shows **This page hasn't started** | The page's script was blocked: by a browser extension, or by a service that rewrites pages, such as Cloudflare Rocket Loader or PageSpeed (since 1.0.2 the page asks them not to). Reload, open the address in a private window or another browser with extensions off, or turn Rocket Loader off (Cloudflare: Speed → Optimization) and reload. The restore keeps its progress on the server. |
| "A firewall blocked the request (HTTP 403)" | A security plugin, ModSecurity or a service like Cloudflare refused the page's requests. Ask your host to allow requests to the restore page's address (your site's address with `?symelo-restore=…`, or `symelo-recovery.php`), or pause the firewall during the restore, then click **Try again**. |
| "The server's answer couldn't be read" | Something added text to the answer (PHP warnings, a security or caching service). The message shows the beginning of what the server sent. Click **Try again**; if it repeats, send the log to your host. |
| "The server didn't answer" / "The server stopped the request (HTTP 502/503/504)" | Usually a time limit of the host or proxy. Click **Try again**: the restore continues from its last saved point. |
| The page seems to stand still at **Updating addresses in the database** | Open **Log**: while the step runs, a "Page: Request "run": HTTP 200 …" line with the current table and row count appears about every 15 seconds, and "Running for … · progress saved … ago" under the progress bar keeps counting. A big table (for example wp_postmeta) can take a few minutes on a slow database server. If no new line appears for several minutes, reload the page: the restore continues where it stopped. (Before 1.0.3, this step updated one row at a time, which was very slow on some servers, and the bar only moved between tables.) |
| A table is listed with "has no primary key or unique index and about … rows" | The table was too big to update without a key; its addresses are unchanged. See [Address replacement](#address-replacement). |

### The restore or recovery page is locked

After 10 wrong keys or links from the same IP address within 15 minutes (or 100 from all addresses), the page refuses further tries for 15 minutes:

- Restore pages and the recovery file open a page **Please wait a moment**: "This page was opened with a wrong link too often, so it is locked for a while to keep your site safe." It says how long to wait, and to copy the whole link.

Wait as long as the page says and use the correct link or key. Behind a proxy or CDN, all visitors may count as one address; a wrong guess by someone else can then lock you out too. The count is kept in the restore's working folder (for the recovery file: its working folder next to it). If it can't be kept (for example because the folder isn't writable), nobody is locked out.

### Migration problems

| Message | What to do |
|---|---|
| "Paste the migration link from the other site. It starts with "symelo-migrate:"." | The field was empty. |
| "This is a web address, not a migration link…" / "This isn't a migration link. A migration link starts with "symelo-migrate:"…" | You copied something else, for example the site's address. On the old site, open **Backups → Migration** and copy the link that starts with `symelo-migrate:` (the **Copy** button copies all of it). |
| "This migration link is incomplete or damaged…" | Part of the link is missing, usually because it was cut off while copying (some chat and e-mail programs break long lines). Copy it again with the **Copy** button. |
| "This migration link expired on … (links work for 48 hours)…" / "The other site says this migration link has expired…" | On the old site, click **Get link** next to the package under **Migration → Packages on this server** and paste the new link. |
| "The other site refused this migration link because its signature doesn't match…" | The link was changed or cut off, or the old site's security keys changed after the link was made. Click **Get link** on the old site and paste the new link. |
| "This migration link is from this site. Paste it into the site you are moving to." | Use the link on the new site. |
| "This site couldn't connect to … to download the package: …" / "This site can't reach …: the name can't be found…" | The old site is offline, its address changed, or a firewall, security plugin or "coming soon" page blocks requests to `wp-admin/admin-ajax.php`. Fix that, or download the package files there and upload them here instead. |
| "… (or a firewall or security plugin in front of it) blocked the request with HTTP status 403…" | Allow requests to `wp-admin/admin-ajax.php?action=symelo_backups_pull` on the old site during the move (for example in its security plugin or CDN firewall), or upload the files instead. |
| "… didn't recognise the request. Check that Symelo Backups and Migration is installed and active on the other site." | Activate the plugin on the old site. |
| "… asks for a password (HTTP authentication)…" | The old site is behind a password prompt. Allow `wp-admin/admin-ajax.php` without it during the move, or upload the files instead. |
| "The other site doesn't have this migration package any more…" | The package was deleted on the old site. Create a new package there. |
| "This package comes from a multisite network…" / "This package comes from a single site…" / "This network package was made at …" | The package doesn't fit this site. See [Multisite](#multisite). |
| "The package could not be downloaded from the other site: …" | Network problems; the pull retries several times first. Check that the new site can reach the old one, or upload the files instead. |
| "The server refused the upload because it is too large. Ask your host to raise upload_max_filesize and post_max_size, or upload the files by FTP." | As it says. |
| "Your login session expired. Reload the page and choose the files again: the upload continues where it stopped." | As it says. |
| "This package isn't complete yet. Missing: …" | Upload the missing files. |
| "This package builds on the backup …, which isn't on this server. Upload it too." | An incremental backup needs its whole chain: upload the files of every backup it builds on. |

### Domain change problems

| Message or situation | What to do |
|---|---|
| "Enter a full address that starts with https://…" | The final address must be a complete `https://` address without a user name, `?` or `#`. |
| "Run the dry run for this address first (again, if it is older than a day or the address changed)." | Run the dry run for the address you want, then change the domain within a day. |
| "wp-config.php sets the site's address (WP_HOME or WP_SITEURL)…" | Remove the `WP_HOME` and `WP_SITEURL` lines from wp-config.php, then come back. |
| "This is a multisite network. Its domain can't be changed here…" | The domain change is for single sites. Change a network's domain with WP-CLI (`wp search-replace`) or your hosting provider's tools, and update the network's lines in wp-config.php (`DOMAIN_CURRENT_SITE`, `PATH_CURRENT_SITE`). |
| After the change, the new address doesn't open, or opens another site | Its DNS or your hosting doesn't send it to this server yet, or its HTTPS certificate is missing. Fix that at your domain provider or host; the site works as soon as they do. Until then, adding `define( 'WP_HOME', 'https://old.example' );` and `define( 'WP_SITEURL', 'https://old.example' );` (your old address) to wp-config.php makes WordPress answer at the old address again, so you can log in there; remove the two lines once the new address works. To go back for good, restore the database backup you made before the change from the Backups tab (with those lines in place, so you can log in at the old address), then remove the lines. |
| The page says "Can't reach the site right now. Trying again…" during the change | The change keeps running on the server. If it has finished, the site answers at the new address: **Open the new admin**. If that doesn't open this site yet, see the row above. **Reload this page** shows the progress again while the change is still running. |
| "The domain change stopped before it finished…" / "The domain change was cancelled." / "The domain change failed: …" with "Some rows may already use the new address…" | The site still answers at its old address: the site address and the settings table change only in the last step, all at once. Run the change again to finish it (rows that already changed are skipped), or restore the backup you made before. |
| You want to know whether a change finished, without the admin | Open `https://old.example/wp-json/` (or `?rest_route=/` on the old address): `home` and `url` show the address the site uses now. With WP-CLI: `wp option get home`. To finish a change that stopped, run `wp symelo-backups run` on the server. |

### Recovery file problems

- "The recovery link of earlier versions no longer works…": versions 1.0.13 and older kept a restore tool in wp-content; it was removed with the update. Set up a recovery file and download it.
- "The folders or the encryption password changed since you downloaded the recovery file, or it was made by an earlier version of the plugin…": download it again and replace your copy. The key stays the same. Every file downloaded before version 1.0.18 gets this warning once, because the recovery file now restores files only.
- "The recovery key can't be read any more (the site's security keys changed). Set up a new recovery file.": after a change of security keys (salts or `SYMELO_BACKUPS_KEY`) the plugin can't read its copy of the key. Click **New key**, save the new address and key, and download the file again. Copies you downloaded before still open with their old key until the details in them change.
- "The recovery file could not be built: …": the plugin's files may be incomplete. Reinstall the plugin, then try again.

### The saved value can't be decrypted any more

You see "The saved value can't be decrypted any more (the site's security keys changed). Enter it again." on a destination, destinations show **Needs attention**, or a Google Drive, Dropbox or OneDrive destination shows **Reconnect needed** with "The saved sign-in can't be read anymore (the site's security keys changed). Connect again."

Passwords, keys and sign-ins are encrypted with `SYMELO_BACKUPS_KEY` or, without it, with your site's security salts. If the key or the salts changed (some security plugins rotate salts; an import keeps the new site's salts), the old values can't be read. Enter them again, connect OAuth destinations again, and set the encryption password again. Defining a `SYMELO_BACKUPS_KEY` (and keeping it when you move the site) prevents this in future.

### Still stuck?

Go to the **Support** tab, click **Copy system information**, and email it with a description of the problem (and the job log) to office@symelo.com.

---

## Privacy and security

### What is stored, and where

| Data | Where |
|---|---|
| Backups | `wp-content/uploads/symelo-backups-{random}/backups/{backup ID}/` (on multisite, in the main site's uploads folder), or `symelo-backups-{tag}-{random}/backups/{backup ID}/` outside the web root (see below). Site Health → Info shows where. |
| Job files, logs, temporary files | `…/jobs/`, `…/logs/`, `…/tmp/` in the same folder. Logs and jobs are deleted after 30 days, temporary files after a day. |
| Uploaded and pulled packages | `…/import/{backup ID}/`. |
| A prepared or running restore | `…/restore/{random}/` in the same folder: the encrypted plan, the restore's progress and the files waiting for the last step. Removed when the restore is done, or after 3 days without use. While it exists, the option `symelo_backups_restore` notes it, and the backup folder isn't moved. |
| Recovery file | Only on your computer (and on the server while you use it). The plugin keeps the key encrypted in the option `symelo_backups_recovery`, so it can make the file again with the same key. |
| Settings, schedules, destinations, OAuth sign-ins, the list of backups at destinations | Options in the WordPress database. Passwords, keys, tokens, the encryption password and the signing key are encrypted. |

The storage folder's name has a random part, and the plugin puts `.htaccess`, `web.config` and an empty `index.html` in it that block web access on Apache, LiteSpeed and IIS. **Nginx ignores these files.**

So the plugin checks every day, whatever server you use, by requesting a test file from the folder the way anyone could. When the file loads, it **moves the whole folder out of the web root**: into the folder that contains the site's web root (for example `/home/you/symelo-backups-…` next to `/home/you/public_html`), where no web server sends files from. The move waits until no backup, restore or other task is running, and not while a restore is prepared. A recovery file you downloaded before the move still points to the old place: the Recovery tab then asks you to download it again. Site Health then says "The backups are in …, outside the folders the web server serves."

The plugin doesn't move the folder when the folder above the web root doesn't exist, PHP can't write to it (or isn't allowed to, with `open_basedir`), it looks like a web root itself (it has an `index.php` or `index.html`), or it's on another disk. Site Health then says why. Choose a folder yourself in `wp-config.php`, one outside the web root that PHP can write to, and the plugin moves the backups there:

```php
define( 'SYMELO_BACKUPS_STORAGE_DIR', '/home/you/private' );
```

Or block the folder in the server configuration (your host can help):

```nginx
location ~ /symelo-backups- { deny all; }
```

Site Health checks that backups can't be downloaded from the web. Downloads in the admin go through WordPress after a permission check; the storage folder is never linked.

A restore's plan holds the encryption password and the list of backup files, encrypted with a key derived from the token in the restore page's address, which is never stored in a file. A restore from the dashboard uses WordPress's own database connection, so its plan holds no database login. The recovery file holds the folders, where the backups are and the encryption password, encrypted with a key derived from its recovery key, which isn't in the file. It holds no database login and no database code: it restores files only. The plugin never writes a restore tool or the recovery file onto the server: you download the recovery file and upload it only when you need it.

### What is sent where

- **Backups** go only to the destinations you set up, with the account details you entered: Google Drive (oauth2.googleapis.com, accounts.google.com, www.googleapis.com), Dropbox (www.dropbox.com, api.dropboxapi.com, content.dropboxapi.com), OneDrive (login.microsoftonline.com, graph.microsoft.com), Amazon S3 (s3.{region}.amazonaws.com), Wasabi, DigitalOcean Spaces, Scaleway, Cloudflare R2 ({account}.r2.cloudflarestorage.com), Backblaze B2 (s3.{region}.backblazeb2.com), Azure Blob Storage ({account}.blob.core.windows.net), your MinIO or other custom S3 endpoint, your SFTP or FTP server, or email through `wp_mail()`. Nothing is sent until you add a destination. Backups, file names and your site address (the name of the site's folder) are sent only as needed to store and list backups. Requests to S3-compatible storage, Cloudflare R2, B2 and Azure identify themselves with a `SymeloBackups/<version>` user agent that includes your site's address.
- **Background work**: the site sends short requests to itself (`wp-admin/admin-ajax.php`, authenticated with a random per-site token) and uses WP-Cron. Site Health requests a test file from the backup folder.
- **Migration links**: the new site downloads the package from the old site, with signed requests that expire with the link.
- **Notifications** go to your notification addresses.
- Nothing is sent to Symelo LTD.

### Personal data

Backups contain your whole database: user accounts, orders, comments and everything else. Keep that in mind for data protection:

- Store backups only where you are allowed to keep personal data, and limit how long you keep them with retention rules.
- Deleting a user or erasing personal data in WordPress doesn't change existing backups. They disappear when retention removes them.
- Encryption (**Encrypt everything**) makes stolen or leaked backups useless without the password.

### Security notes

- Every admin action checks permissions and WordPress's nonce protection. REST routes need the plugin's capability, except the progress of a domain change (`migration/domain/status`): it answers only to a random key the admin page received for that change, stored only as a hash, valid for a day, and shows nothing but the state, the percentage, the step and the new login address.
- Every backup's manifest has SHA-256 checksums of its files and is signed with a key only this site knows (HMAC-SHA256). Restores check both; a backup that can't be verified needs your explicit confirmation.
- Archives are only extracted inside the WordPress folder: absolute paths, `..` and symbolic links are refused, and wp-config.php is never overwritten.
- The database import only runs the statement types a dump needs. Every database query runs through WordPress's own connection, and queries with values or table names in them are filled in by `$wpdb->prepare()`.
- Passwords, keys and tokens are stored encrypted, never shown again in the admin, never returned by the REST API, and removed from logs and the system information report.
- SFTP servers are pinned by their host key fingerprint. FTPS encrypts the password, backups and listings, but can't check the server's certificate (PHP's FTP extension can't, as with WordPress's own FTP updates); use SFTP for a verified connection. OAuth sign-ins use your own app with PKCE.
- wp-config.php and the security keys and salts WordPress keeps in the database are never in a backup.
- Restore pages and the recovery file use long random keys checked in constant time and lock out repeated wrong keys. A restore deletes its working files when done; the recovery file deletes itself and writes nothing but its own working folder and the restored files. Restore links expire after an hour if not used.
- The restore's server check asks the server whether folders are writable; it doesn't write test files into your site's folders.
- Migration links are signed, expire after 48 hours and only serve the files of that migration package.
- **Treat the recovery file's key, restore addresses, migration links and package keys like passwords.**

---

## Deactivating and uninstalling

**Deactivating** the plugin:

- stops schedules, backups before updates and all background work (a running job continues when you activate the plugin again);
- leaves backups, settings and destinations in place. A recovery file you downloaded keeps working while the plugin is inactive, because it doesn't need WordPress (its marker in the backup folder stays): that helps when plugins are deactivated while you troubleshoot a broken site.

**Deleting** the plugin (Plugins → Delete):

- Always: removes the scheduled tasks, lock files, the recovery file's settings (its key), and a prepared or unfinished restore (its working folder, its temporary database tables and its note in the database). Restore tools and recovery links that versions 1.0.13 and older kept in wp-content are removed too. The marker in the backup folder goes too, so recovery files you downloaded stop working. After a reinstall, set up a new recovery file.
- With **Settings → Advanced → Also delete its data** on: also removes the settings, schedules, destinations, OAuth sign-ins, the list of backups at destinations, and the job files, logs and temporary files. On multisite, the main site's setting decides about the files.
- **Never:** backups are not deleted, not on this server (the `backups/` and `import/` folders stay) and not at your destinations. They may be the only copy of your site.
- With **Also delete its data** off (the default), everything else stays, so a reinstall picks up where you left off.

To remove everything:

1. Delete the backups you don't need on the Backups tab, choosing every place they're stored, and the packages under **Migration → Packages ready to import**.
2. Disconnect Google Drive, Dropbox and OneDrive destinations, and delete the apps you created with these providers if you don't need them.
3. Tick **Settings → Advanced → Also delete its data** and click **Save changes**.
4. Deactivate and delete the plugin, and delete the recovery files you downloaded.
5. Delete the `symelo-backups-…` folder by FTP: in `wp-content/uploads`, or outside the web root if the plugin moved it there (Site Health → Info showed where).

---

## For developers

### wp-config.php constants

| Constant | Values | Effect |
|---|---|---|
| `SYMELO_BACKUPS_KEY` | At least 32 random characters | Key that encrypts the stored secrets (destination passwords and keys, OAuth tokens, the encryption password, the manifest signing key) instead of a key derived from the site's security salts (`wp_salt( 'secure_auth' )`). Then a copy of the database alone can't reveal them. Shorter values are ignored. |
| `SYMELO_BACKUPS_SPEED` | `fast`, `normal` or `gentle` | Locks **Settings → Advanced → Speed**. Invalid values mean `normal`. |

Set `SYMELO_BACKUPS_KEY` when you install the plugin, and keep it when you move the site:

```php
define( 'SYMELO_BACKUPS_KEY', '…64 random characters…' );
```

Adding or changing it later makes everything encrypted with the old key unreadable: re-enter destination secrets, connect OAuth destinations again, set the encryption password again and set up a new recovery file. A new signing key is created too, so existing backups show as from another site.

### Filters

| Filter | Default | Purpose |
|---|---|---|
| `symelo_backups_capability` | `'manage_options'` (`'manage_network_options'` on multisite) | Capability for the screen, every admin action and the REST API. |
| `symelo_backups_pace` | See [Advanced](#advanced) | `( array $profile, string $speed )`. Keys: `budget` (seconds per step), `pause` (seconds between steps), `max_load` (load per core at which work waits; 0 = never). |
| `symelo_backups_dispatch_args` | Non-blocking POST with the runner token | `wp_remote_post()` arguments of the request the site sends to itself. |
| `symelo_backups_http_timeout` | `60` | `( int $seconds, string $method, string $host )`. Timeout of requests to S3-compatible storage, B2 and Azure (minimum 5). |
| `symelo_backups_ftp_timeout` | `30` | FTP connection timeout in seconds (minimum 5). |
| `symelo_backups_sftp_timeout` | `30` | SFTP connection timeout in seconds (minimum 5). |
| `symelo_backups_azure_version` | `'2026-04-06'` | Azure Blob Storage REST API version. |
| `symelo_backups_pull_request_args` | – | `( array $args, string $url )`. Arguments of the requests that pull a package from another site. |
| `symelo_backups_pull_allow_private_urls` | `false` | `( bool $allow, string $url )`. Allow pulls from private and local addresses (for example two sites on one internal network). |
| `symelo_backups_notification` | – | `( array $mail )` with `to` (array), `subject`, `body`. Change or cancel (empty `to`) a notification email. |
| `symelo_backups_more_from_symelo` | `[]` | Products listed under "More from Symelo LTD" on the Support tab: `[ [ 'title' => …, 'description' => …, 'url' => … ] ]`. The card only appears when the list isn't empty. |

### Actions

| Action | Arguments | When |
|---|---|---|
| `symelo_backups_loaded` | `Plugin $plugin` | The plugin has loaded. |
| `symelo_backups_register_destinations` | `Registry $registry` | Register a custom destination with `$registry->add( new My_Destination() )`. Destinations implement `Symelo\Backups\Destinations\DestinationInterface`. |
| `symelo_backups_job_finished` | `array $job` | A job is done, failed or cancelled. Keys include `id`, `type`, `status`, `options`, `result`, `error`, `warnings`. |
| `symelo_backups_destination_saved` | `string $id, string $type, bool $new` | A destination was added or changed. |
| `symelo_backups_destination_deleted` | `string $id` | A destination was removed. |
| `symelo_backups_destination_tested` | `string $id, true\|WP_Error $result` | A destination was tested. |
| `symelo_backups_cleanup` | `JobManager $jobs` | After the daily cleanup. |

### WP-CLI

| Command | What it does |
|---|---|
| `wp symelo-backups backup [--components=<list>] [--destinations=<list>] [--type=<full\|incremental\|auto>] [--note=<note>] [--no-wait]` | Makes a backup and waits until it's finished, printing the progress. Components default to the settings, destinations to this server only, type to `full`. `--no-wait` only queues it. |
| `wp symelo-backups list [--format=<table\|csv\|json\|yaml\|ids>]` | Lists backups with ID, date, type, size, components, completeness, encryption, where they're stored and the note. |
| `wp symelo-backups restore <id> [--components=<list>] [--source=<id>] [--ask-password] [--confirm-foreign] [--no-replace-urls]` | Prepares a restore and prints the restore page's address. Nothing changes until you open it in a browser (within an hour) and start the restore there. |
| `wp symelo-backups run [--max-seconds=<seconds>]` | Starts the scheduled backups that are due, then works on queued jobs until none are left (or the time is up, minimum 10 seconds), without pauses. |
| `wp symelo-backups schedules [--format=<format>]` | Lists the schedules. |
| `wp symelo-backups destinations list` | Lists destinations with ID, name, type, whether they're on and available. |
| `wp symelo-backups destinations test <id>` | Tests a destination. |
| `wp symelo-backups self-test` | Checks archives, encryption, damage detection, a database dump and import of temporary tables, search-replace and S3 request signing on this server (10 to 30 seconds). |

Examples:

```sh
wp symelo-backups backup --components=database --note="Before the launch"
wp symelo-backups backup --destinations=s3-a1b2c3 --type=auto
wp symelo-backups restore 20261012-191500-full-a1b2c3 --components=plugins,themes
```

### REST API

All routes are under `/wp-json/symelo-backups/v1/` and need the plugin's capability (`symelo_backups_capability`: an administrator by default). They are meant for the plugin's own screens and for tools you run on your own site. The plugin has no remote control panel and connects to no service of Symelo LTD. Responses never contain secrets: destination secrets only say whether they're set, and jobs leave out package keys and migration links. To run background work from the server's cron, use WP-CLI or `wp-cron.php` (see [Run backups from a system cron job](#run-backups-from-a-system-cron-job)).

| Method and route | Parameters | What it does |
|---|---|---|
| `GET /status` | – | Version, free space, current job, number of active jobs, last successful backup, counts, recovery status, runner times. |
| `GET /backups` | – | All backups, newest first. |
| `POST /backups` | `components`, `destinations`, `type` (`full` default, `incremental`, `auto`), `note`, `encrypt` | Starts a backup. Answers 202 with the job. |
| `GET /backups/{id}` | – | The manifest (without signature) plus `locations` and `foreign`. |
| `DELETE /backups/{id}` | `locations` (default: everywhere) | Deletes a backup in the background. |
| `GET /backups/{id}/files/{file}` | – | Streams a file of a backup on this server (`manifest.json` or a file the manifest lists). Supports HTTP Range. |
| `GET /backups/{id}/archive` | `chain` (optional, `1`) | Streams every file of a backup on this server as one ZIP archive, `{id}.zip` (store only, ZIP64 when needed). With `chain=1`, also the earlier backups an incremental backup builds on, one folder per backup, as `{id}-chain.zip` (404 when one of them isn't on this server). Supports HTTP Range, so interrupted downloads resume. |
| `GET /jobs/current` | – | The running or next job. |
| `GET /jobs/{id}` | `log` (bool) | A job, optionally with the end of its log. |
| `POST /jobs/{id}/cancel` | – | Cancels a job. |
| `POST /run` | `seconds` (5–60, default 20) | Starts the scheduled backups that are due (`started`: schedule ID => job ID), then runs background work in this request for up to `seconds`, without pauses. |
| `POST /restore` | `backup_id` (required), `components`, `source`, `password`, `replace_urls` (bool or null), `delete_extra`, `confirm_foreign` | Prepares a restore (a job). When it's done, `result.restorer_url` (for the same user) is the restore page to open within an hour. |
| `GET /settings` | – | All settings, without secrets (`has_encryption_password` instead). |
| `POST /settings` | Any setting keys; `encryption_password` (write-only, `""` removes it) | Changes only the keys you send, validated like the settings screen. A new password needs at least 8 characters, and encryption can't be turned on without a password: both answer 400 and change nothing. Removing the password turns encryption off. Returns the settings, `errors` (values that were left out) and `messages`. |
| `GET /destinations` | – | Destinations with their values; secrets only as set or not, plus problems. |
| `POST /destinations` | `id` (leave out to add), `type`, `label`, `values` | Adds or changes a destination. Blank secrets keep the stored value. |
| `DELETE /destinations/{id}` | – | Removes a destination (backups stored there stay there). |
| `POST /destinations/{id}/test` | – | Tests a destination: `{ok, message}`. |
| `GET /schedules` | – | All schedules. |
| `POST /schedules` | `id` (leave out to add), `label`, `enabled`, `frequency`, `time`, `weekday`, `monthday`, `type`, `full_every`, `components`, `destinations`, `keep`, `keep_days` | Adds or changes a schedule. A new schedule takes what you leave out from the defaults: daily at 03:00, incremental with a full backup every 7 days, the components from the settings, this server, keep 7. |
| `DELETE /schedules/{id}` | – | Deletes a schedule (its backups stay). |
| `GET /recovery` | – | Recovery file status: `enabled`, `created`, `downloaded` (time of the last download, 0 = never), `outdated` (the details changed since the last download), `legacy` (a recovery link of 1.0.13 or older is still recorded). |
| `POST /recovery` | – | Sets up the recovery file with a new key: `{key, url, created}`. The response is the only place the key is shown. |
| `DELETE /recovery` | – | Turns the recovery file off (answers the status). |
| `GET /recovery/file` | – | Downloads `symelo-recovery.php` with the current details (409 when no recovery file is set up). |
| `POST /migration/export` | `encrypt`, `note` | Starts a migration package. The response (202) is the only place with the package key, `result.installer_key` (the name from versions that also had an installer). |
| `POST /migration/{id}/link` | – | A new migration link for a package on this server: `{link, expires}`. |
| `GET /migration/imports` | – | Packages in the import folder, with completeness and missing files. |
| `DELETE /migration/imports/{id}` | – | Deletes a package from the import folder (imported packages are also deleted automatically 7 days after the import). |
| `POST /migration/pull` | `link` | Pulls a package with a migration link (a job). The link is checked and the other site asked first; errors (400) say what is wrong. |
| `POST /migration/import` | `backup_id`, `password`, `confirm_foreign` | Prepares an import (a job, like `/restore`). |
| `GET /migration/domain` | – | The domain change after a migration: `record` (`from`, `to`, `package`, `kind`, `time`), `pending`, `current` addresses, `blockers`, the `dry_run` job that allows a change, `last_change`. |
| `POST /migration/domain` | `new_home` (required, https), `dry_run` (default true), `dry_run_job`, `confirm` | Starts a dry run (only counts) or the change (a job). The change needs `confirm: true` and `dry_run_job`, a finished dry run for the same address from the last 24 hours. Afterwards the site answers only at `new_home`. |
| `DELETE /migration/domain` | – | Keep this domain: removes the migration record and its notice. |
| `POST /migration/domain/status` | `job`, `token` | No login needed: the progress of a domain change for a page whose login ended when the site switched (`status`, `percent`, `step`, `login_url`). The token comes from the admin page and works for one day. |
| `POST /self-test` | – | The self-test (as in WP-CLI). |
| `GET /oauth` | – | Public: the OAuth redirect target. It only forwards the provider's answer into wp-admin, where the administrator and the sign-in request are checked. |

The migration links' download endpoint is `wp-admin/admin-ajax.php?action=symelo_backups_pull`. It needs no login; every request carries a signature derived from the link, and only the files of that migration package are served until the link expires. A refused request says why in the `X-Symelo-Pull-Error` header (`expired`, `signature`, `not_found` or `invalid`), so the pulling site can explain the problem.

IDs: backups `{Ymd}-{His}-{type}-{random}` in UTC (for example `20261012-191500-full-a1b2c3`), jobs `job-{Ymd}-{His}-{microseconds}-{random}`, destinations `{type}-{random}` (for example `s3-a1b2c3`), schedules `{frequency}-{n}` (for example `daily-1`).

### File formats

A backup is a folder `backups/{id}/` on this server, and `{folder}/{site}/{id}/` at destinations (the site part is the site's host, port and path, for example `example.com`):

| File | Content |
|---|---|
| `manifest.json` | The description: site details, components, files with sizes and SHA-256 checksums, the chain, deleted paths, encryption mode and signature. Written (and uploaded) last. |
| `{id}.database.sql.gz` | The database dump (`.enc` when encrypted). |
| `{id}.files.{n}.tar.gz` | File archive parts, n = 1, 2, … (`.enc` when encrypted). |
| `{id}.index.gz` | The file index: one JSON line per file of the complete file set, with size, modification time and the backup that holds its current version (`.enc` when encrypted). |
| `installer.json` | Migration packages only: the bcrypt hash of the package key, and the key itself (encrypted with the site's keys) when it encrypts the package. (The name comes from versions that also had a standalone installer.) |

Details:

- Archives are POSIX ustar `.tar.gz` files. Paths are relative to the WordPress folder (`wp-content/uploads/2026/10/photo.jpg`, `wp-admin/index.php`), or, when wp-content or other folders are outside it, to the folder that holds them all (the manifest's `site.core_dir` is then the WordPress folder inside it, such as `wp`). wp-config.php is never in a backup (backups made before 1.0.14 may hold a copy as `symelo-meta/wp-config.php` in part 1). Each part is a standalone archive.
- The database dump is plain SQL, UTF-8, one statement per line: `DROP TABLE IF EXISTS`, `CREATE TABLE`, then `INSERT` statements, with the original table prefix. Binary values are written as hex. Views have no `DEFINER`. The last line is `-- symelo:complete`; a dump without it is incomplete. The security keys and salts WordPress stores in the options (and, on multisite, network options) table are left out: `auth_key`, `auth_salt`, `secure_auth_key`, `secure_auth_salt`, `logged_in_key`, `logged_in_salt`, `nonce_key` and `nonce_salt`.
- Files are written as a series of gzip members, which standard tools read as one `.gz` file.
- Encrypted files (`.enc`) start with the header `SYMBKENC` and can only be opened by the plugin or the recovery file.
- `docs/architecture.md` in the plugin folder describes every format in detail.

**Opening an unencrypted backup by hand:**

```sh
# Files: extract every part. For an incremental backup, extract the full
# backup first, then each incremental backup in order (see "chain" in
# manifest.json), and delete the paths listed under files.deleted.
mkdir site && cd site
tar -xzf ../20261012-191500-full-a1b2c3.files.1.tar.gz

# Database: import the dump of the newest backup in the chain
gunzip -c ../20261012-191500-full-a1b2c3.database.sql.gz > database.sql
mysql -u dbuser -p dbname < database.sql

# File index
gunzip -c ../20261012-191500-full-a1b2c3.index.gz | head
```

When the site moves to another address this way, replace the addresses afterwards, for example with `wp search-replace`.

### Scheduled tasks

| Hook | Schedule | Purpose |
|---|---|---|
| `symelo_backups_daily` | Daily | Applies all retention rules; deletes finished jobs and logs older than 30 days, temporary files older than a day, unfinished backup folders older than two days, abandoned package uploads older than a week, prepared restores unused for 3 days and temporary database tables of restores that aren't open any more; refreshes OAuth sign-ins unused for 7 days. |
| `symelo_backups_schedules` | Every 5 minutes | Starts the schedules that are due. |
| `symelo_backups_runner` | Every minute, only while jobs are queued or running | Fallback that keeps background jobs moving. |
| `symelo_backups_runner_next` | One-off | Continues a job after a pause (Gentle speed, a busy server, or a destination that asked to retry later). |

All of them are removed on deactivation.
