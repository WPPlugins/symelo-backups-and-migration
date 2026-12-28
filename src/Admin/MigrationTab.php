<?php
/**
 * Migration tab: export a package, import one.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Migration\MigrationService;
use Symelo\Backups\Migration\Pull;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Migration packages: create one (with a migration link), and import one
 * uploaded from the browser, by FTP, or pulled from another site's
 * migration link. The new site is a WordPress installation with this
 * plugin, set up first.
 */
final class MigrationTab {

	private Plugin $plugin;

	/**
	 * Packages whose import was prepared (package ID => when), see imported().
	 *
	 * @var array<string, int>|null
	 */
	private ?array $imported = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register form handlers.
	 */
	public function register(): void {
		foreach ( array( 'migration_export', 'migration_link', 'migration_pull', 'migration_import', 'delete_import' ) as $action ) {
			add_action( 'admin_post_symelo_backups_' . $action, array( $this, 'handle_' . $action ) );
		}
		( new DomainCard( $this->plugin ) )->register();
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		$import = Ui::query( 'import' );
		?>
		<div class="symelo-intro">
			<h2><?php esc_html_e( 'Move a site', 'symelo-backups-and-migration' ); ?></h2>
			<p>
				<?php esc_html_e( 'A migration package is a complete copy of this site (files, database and settings) that another site can import. Use it to move to a new domain or host, or to copy a site into this one.', 'symelo-backups-and-migration' ); ?>
				<a href="<?php echo esc_url( DomainCard::url( true ) ); ?>"><?php esc_html_e( 'Change this site\'s domain', 'symelo-backups-and-migration' ); ?></a>
			</p>
		</div>
		<?php
		Ui::safely(
			function () {
				( new DomainCard( $this->plugin ) )->render();
			},
			__( 'The domain change', 'symelo-backups-and-migration' )
		);
		if ( '' !== $import ) {
			Ui::safely(
				function () use ( $import ) {
					$this->render_import_confirm( $import );
				},
				__( 'The import form', 'symelo-backups-and-migration' )
			);
		} else {
			// A pulled or uploaded package waits for its next step: first thing on the tab.
			Ui::safely(
				function () {
					$this->render_ready();
				},
				__( 'The package ready to import', 'symelo-backups-and-migration' )
			);
		}

		$job = $this->finished_export();
		if ( null !== $job ) {
			Ui::safely(
				function () use ( $job ) {
					$this->render_export_result( $job );
				},
				__( 'The migration package', 'symelo-backups-and-migration' )
			);
		}
		?>
		<div class="symelo-columns symelo-columns--wide">
			<div>
				<?php
				Ui::safely(
					function () {
						$this->render_export();
					},
					__( 'The export', 'symelo-backups-and-migration' )
				);
				?>
			</div>
			<div>
				<?php $this->render_new_server(); ?>
			</div>
		</div>

		<h2 class="symelo-section-title"><?php esc_html_e( 'Import a site into this one', 'symelo-backups-and-migration' ); ?></h2>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'Importing replaces everything on this site (content, users, plugins, themes and settings) with the other site. Afterwards you log in with the other site\'s usernames and passwords.', 'symelo-backups-and-migration' ); ?></p></div>
		<?php
		$this->render_upload();
		$this->render_pull();
		Ui::safely(
			function () {
				$this->render_packages();
			},
			__( 'The packages to import', 'symelo-backups-and-migration' )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Export
	 * ------------------------------------------------------------------
	 */

	/**
	 * The export to show the result of: the finished export the page was
	 * opened for (?job=…, where the progress card sends the browser when the
	 * package is ready), or else an export that finished in the last two
	 * hours, so leaving the page while it runs doesn't hide its link and
	 * package key. Only while its package is still on this server.
	 *
	 * @return array<string, mixed>|null The job.
	 */
	private function finished_export(): ?array {
		$jobs   = $this->plugin->jobs();
		$job_id = Ui::query( 'job' );
		if ( '' !== $job_id ) {
			$job = $jobs->get( $job_id );
			if ( is_array( $job ) && JobView::is_export( $job ) ) {
				return 'done' === ( $job['status'] ?? '' ) && $this->is_local_package( (string) ( JobView::result( $job )['backup_id'] ?? '' ) ) ? $job : null;
			}
		}

		foreach ( $jobs->recent( 10 ) as $job ) {
			if ( ! JobView::is_export( $job ) ) {
				continue;
			}
			// Only the newest export counts.
			$fresh = 'done' === ( $job['status'] ?? '' ) && (int) ( $job['finished'] ?? 0 ) >= time() - 2 * HOUR_IN_SECONDS;
			return $fresh && $this->is_local_package( (string) ( JobView::result( $job )['backup_id'] ?? '' ) ) ? $job : null;
		}
		return null;
	}

	/**
	 * Whether a migration package is complete on this server.
	 *
	 * @param string $id Backup ID.
	 */
	private function is_local_package( string $id ): bool {
		$manifest = Storage::is_backup_id( $id ) ? $this->plugin->backups()->catalog()->local_manifest( $id ) : null;
		return is_array( $manifest ) && 'migration' === ( $manifest['type'] ?? '' );
	}

	/**
	 * "Create migration package" and the packages on this server, each with
	 * "Get link" and its downloads.
	 */
	private function render_export(): void {
		$packages = array();
		foreach ( (array) $this->plugin->backups()->list() as $backup ) {
			if ( is_array( $backup ) && 'migration' === ( $backup['type'] ?? '' ) && ! empty( $backup['complete'] ) && in_array( 'local', BackupsTab::present( $backup ), true ) ) {
				$packages[] = $backup;
			}
		}

		// A link made with "Get link" without JavaScript (shown once, in its package's row).
		$secret = Notices::take_secret( 'migration_link' );
		$made   = '' !== $secret ? json_decode( $secret, true ) : null;
		$made   = is_array( $made ) && ! empty( $made['link'] ) && is_string( $made['link'] ) ? $made : array();
		?>
		<div class="symelo-card">
			<h2><?php esc_html_e( 'Export this site', 'symelo-backups-and-migration' ); ?></h2>
			<p><?php esc_html_e( 'Creates a package with everything except wp-config.php (the new site keeps its own). When it is ready, move it to the new site in one of two ways: send it the migration link, or download the files and import them there.', 'symelo-backups-and-migration' ); ?></p>
			<?php Ui::form( 'migration_export' ); ?>
				<?php Ui::checkbox( 'encrypt', true, __( 'Encrypt the package with its package key', 'symelo-backups-and-migration' ), __( 'Recommended: the package files are useless to anyone who finds them on a server without the key. The migration link unlocks the package by itself; for downloaded files you enter the key when you import them.', 'symelo-backups-and-migration' ) ); ?>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Create migration package', 'symelo-backups-and-migration' ); ?></button></p>
			</form>

			<?php if ( $packages ) : ?>
				<h3 id="symelo-packages"><?php esc_html_e( 'Packages on this server', 'symelo-backups-and-migration' ); ?></h3>
				<ul class="symelo-packages">
					<?php foreach ( array_slice( $packages, 0, 5 ) as $package ) : ?>
						<?php $this->render_package( $package, $made ); ?>
					<?php endforeach; ?>
				</ul>
				<p class="description"><?php esc_html_e( '"Get link" makes a new migration link that works for 48 hours; links you made before keep working until they expire. Packages are listed on the Backups tab too, where you can delete them.', 'symelo-backups-and-migration' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One package of "Packages on this server".
	 *
	 * @param array<string, mixed> $package Backup summary.
	 * @param array<string, mixed> $made    Link made for a package without JavaScript: backup_id, link, expires.
	 */
	private function render_package( array $package, array $made ): void {
		$id   = Ui::id( $package['id'] ?? '' );
		$link = ( $made['backup_id'] ?? '' ) === $id ? $made : array();
		?>
		<li class="symelo-package" id="<?php echo esc_attr( 'symelo-package-' . $id ); ?>">
			<div class="symelo-package__head">
				<span class="symelo-package__title">
					<strong><?php echo esc_html( Ui::time( (int) ( $package['created'] ?? 0 ) ) ); ?></strong>
					<span class="description">
						<?php
						echo esc_html( ' · ' . Ui::bytes( (int) ( $package['size'] ?? 0 ) ) );
						if ( ! empty( $package['encrypted'] ) ) {
							echo ' <span class="dashicons dashicons-lock symelo-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Encrypted', 'symelo-backups-and-migration' ) . '</span>';
						}
						?>
					</span>
				</span>
				<span class="symelo-package__actions">
					<?php Ui::form( 'migration_link', 'symelo-inline-form symelo-get-link' ); ?>
						<?php Ui::hidden( 'package', $id ); ?>
						<button type="submit" class="button"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span> <?php esc_html_e( 'Get link', 'symelo-backups-and-migration' ); ?></button>
					</form>
					<?php BackupFiles::render_menu( $this->plugin, $id ); ?>
				</span>
			</div>
			<div class="symelo-package__link" aria-live="polite">
				<?php
				if ( $link ) {
					self::render_link( 'symelo-link-' . $id, (string) $link['link'], (int) ( $link['expires'] ?? 0 ) );
				}
				?>
			</div>
		</li>
		<?php
	}

	/**
	 * A migration link: read-only field with a Copy button and when it
	 * expires (admin.js builds the same markup for "Get link").
	 *
	 * @param string $field_id Field ID.
	 * @param string $link     Migration link.
	 * @param int    $expires  Expiry time (0: unknown).
	 */
	public static function render_link( string $field_id, string $link, int $expires ): void {
		Ui::copy_field( $field_id, $link, __( 'Migration link', 'symelo-backups-and-migration' ) );
		echo '<p class="description symelo-link-note">' . esc_html( self::link_note( $expires ) ) . '</p>';
	}

	/**
	 * The note under a migration link.
	 *
	 * @param int $expires Expiry time (0: unknown).
	 */
	public static function link_note( int $expires ): string {
		if ( $expires <= 0 ) {
			return __( 'On the other site, install this plugin and paste the link under Migration → Pull from another site. The link works for 48 hours. Anyone who has it can download the package, so keep it to yourself.', 'symelo-backups-and-migration' );
		}
		return sprintf(
			/* translators: %s: date and time */
			__( 'On the other site, install this plugin and paste the link under Migration → Pull from another site. The link works until %s. Anyone who has it can download the package, so keep it to yourself.', 'symelo-backups-and-migration' ),
			Ui::time( $expires )
		);
	}

	/**
	 * The finished package: migration link, package key (shown once) and
	 * downloads.
	 *
	 * @param array<string, mixed> $job Finished export job.
	 */
	private function render_export_result( array $job ): void {
		$result    = JobView::result( $job );
		$backup_id = Ui::id( $result['backup_id'] ?? '' );
		$key       = (string) ( $result['installer_key'] ?? '' );
		$shown     = 'symelo_backups_key_shown_' . md5( (string) ( $job['id'] ?? '' ) );
		$was_shown = '' !== $key && (bool) get_transient( $shown );
		if ( '' !== $key && ! $was_shown ) {
			set_transient( $shown, 1, 30 * DAY_IN_SECONDS );
		}
		$link    = (string) ( $result['migration_link'] ?? '' );
		$expires = (int) ( $result['link_expires'] ?? ( $result['expires'] ?? 0 ) );
		if ( $expires <= 0 && '' !== $link ) {
			$expires = (int) ( $job['finished'] ?? time() ) + 2 * DAY_IN_SECONDS;
		}
		$backup = Storage::is_backup_id( $backup_id ) ? $this->plugin->backups()->get( $backup_id ) : null;
		?>
		<div class="symelo-card symelo-export-result" id="symelo-export-result">
			<h2><?php esc_html_e( 'Your migration package is ready', 'symelo-backups-and-migration' ); ?></h2>
			<?php if ( is_array( $backup ) ) : ?>
				<p class="description">
					<?php
					/* translators: 1: date and time, 2: size */
					echo esc_html( sprintf( __( 'Made %1$s · %2$s', 'symelo-backups-and-migration' ), Ui::time( (int) ( $backup['created'] ?? 0 ) ), Ui::bytes( (int) ( $result['size'] ?? 0 ) ) ) );
					?>
				</p>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Send it straight to another site', 'symelo-backups-and-migration' ); ?></h3>
			<div class="symelo-package__link" id="<?php echo esc_attr( 'symelo-package-' . $backup_id ); ?>-result">
				<?php if ( '' !== $link && $expires > time() ) : ?>
					<?php self::render_link( 'symelo-migration-link', $link, $expires ); ?>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'The migration link of this package has expired. Click "Get link" to make a new one.', 'symelo-backups-and-migration' ); ?></p>
					<?php Ui::form( 'migration_link', 'symelo-inline-form symelo-get-link' ); ?>
						<?php Ui::hidden( 'package', $backup_id ); ?>
						<button type="submit" class="button"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span> <?php esc_html_e( 'Get link', 'symelo-backups-and-migration' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<?php if ( $was_shown ) : ?>
				<p class="description"><?php esc_html_e( 'The package key was shown when the package was created and isn\'t shown again. If you didn\'t save it, create a new package.', 'symelo-backups-and-migration' ); ?></p>
			<?php elseif ( '' !== $key ) : ?>
				<div class="symelo-callout symelo-callout--warn">
					<p><strong><?php esc_html_e( 'Save the package key now.', 'symelo-backups-and-migration' ); ?></strong> <?php esc_html_e( 'It is shown only this once. You need it to import the downloaded package files on another site; the migration link doesn\'t need it.', 'symelo-backups-and-migration' ); ?></p>
					<?php Ui::copy_field( 'symelo-installer-key', $key, __( 'Package key', 'symelo-backups-and-migration' ) ); ?>
				</div>
			<?php endif; ?>

			<?php if ( Storage::is_backup_id( $backup_id ) ) : ?>
				<h3><?php esc_html_e( 'Or download it', 'symelo-backups-and-migration' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Download every file, then import them on the new site (Migration → Import a site into this one, by upload or FTP).', 'symelo-backups-and-migration' ); ?></p>
				<?php BackupFiles::render_list( $this->plugin, $backup_id ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Moving to a new server: WordPress and this plugin first, then import.
	 */
	private function render_new_server(): void {
		?>
		<div class="symelo-card">
			<h2><?php esc_html_e( 'Moving to a new server', 'symelo-backups-and-migration' ); ?></h2>
			<p><?php esc_html_e( 'The package goes into a WordPress site with this plugin, which replaces itself with your site:', 'symelo-backups-and-migration' ); ?></p>
			<ol class="symelo-steps">
				<li><?php esc_html_e( 'On the new server, install WordPress (with your hosting provider\'s installer, or from wordpress.org), the same version as this site or newer. Its content doesn\'t matter: the import replaces it.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'Install and activate Symelo Backups and Migration there (Plugins → Add New Plugin).', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'Create a migration package here and save its package key.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'On the new site, paste the migration link under Migration → Pull from another site, or upload the package files under Migration → Import a site into this one (in the browser, or by FTP into the folder shown there).', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'Import the package. When it is done, log in with your username and password from this site.', 'symelo-backups-and-migration' ); ?></li>
			</ol>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Import
	 * ------------------------------------------------------------------
	 */

	/**
	 * Chunked upload from the computer (admin.js) and the FTP folder.
	 */
	private function render_upload(): void {
		$folder = '';
		try {
			$folder = Storage::path( 'import' );
		} catch ( \Throwable $e ) {
			$folder = '';
		}
		$wp       = trailingslashit( Fs::wp_dir() );
		$relative = '' !== $folder && 0 === strpos( $folder, $wp ) ? substr( $folder, strlen( $wp ) ) : $folder;
		?>
		<div class="symelo-columns symelo-columns--wide">
			<div class="symelo-card symelo-uploader">
				<h3><?php esc_html_e( 'Upload from your computer', 'symelo-backups-and-migration' ); ?></h3>
				<p><?php esc_html_e( 'Choose all files of the package: manifest.json and the .gz files (.enc when the package is encrypted). Big files are sent in small pieces, so your host\'s upload limit doesn\'t matter, and an interrupted upload continues where it stopped.', 'symelo-backups-and-migration' ); ?></p>
				<div class="symelo-js-only">
					<p><input type="file" id="symelo-upload-files" class="symelo-upload-input" multiple accept=".json,.gz,.enc,application/json,application/gzip"></p>
					<ul class="symelo-upload-list" aria-live="polite"></ul>
					<p class="symelo-button-row">
						<button type="button" class="button button-primary symelo-upload-start" disabled><?php esc_html_e( 'Upload', 'symelo-backups-and-migration' ); ?></button>
						<button type="button" class="button symelo-upload-pause" hidden><?php esc_html_e( 'Pause', 'symelo-backups-and-migration' ); ?></button>
						<button type="button" class="button symelo-upload-resume" hidden><?php esc_html_e( 'Resume', 'symelo-backups-and-migration' ); ?></button>
					</p>
					<div class="symelo-upload-package" hidden></div>
				</div>
				<noscript><p class="description"><?php esc_html_e( 'Uploading from your computer needs JavaScript. You can upload the files by FTP instead.', 'symelo-backups-and-migration' ); ?></p></noscript>
			</div>

			<div class="symelo-card">
				<h3><?php esc_html_e( 'Files uploaded by FTP', 'symelo-backups-and-migration' ); ?></h3>
				<p><?php esc_html_e( 'With FTP or your host\'s file manager, create a folder named after the backup ID inside the folder below, and put all package files in it. The backup ID is the start of the file names, like 20261012-191500-migration-a1b2c3.', 'symelo-backups-and-migration' ); ?></p>
				<?php if ( '' !== $relative ) : ?>
					<?php Ui::copy_field( 'symelo-import-folder', $relative . '/', __( 'Import folder', 'symelo-backups-and-migration' ) ); ?>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Then click "Look for packages" below.', 'symelo-backups-and-migration' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Pull a package with a migration link. Says plainly that this only
	 * downloads the package, and that importing is a separate step.
	 */
	private function render_pull(): void {
		$current = $this->plugin->jobs()->current();
		$pulling = is_array( $current ) && 'pull' === ( $current['type'] ?? '' ) && JobView::is_active( $current ) ? $current : null;
		?>
		<div class="symelo-card" id="symelo-pull">
			<h3><?php esc_html_e( 'Pull from another site', 'symelo-backups-and-migration' ); ?></h3>
			<p><?php esc_html_e( 'On the other site, create a migration package (or click "Get link" next to one) and copy its migration link. Then:', 'symelo-backups-and-migration' ); ?></p>
			<ol class="symelo-steps symelo-steps--numbered">
				<li><strong><?php esc_html_e( 'Download.', 'symelo-backups-and-migration' ); ?></strong> <?php esc_html_e( 'Paste the link below. This site copies the package from the other site, server to server, into its import folder. Nothing on this site changes, and you can leave the page while it downloads.', 'symelo-backups-and-migration' ); ?></li>
				<li><strong><?php esc_html_e( 'Import.', 'symelo-backups-and-migration' ); ?></strong> <?php esc_html_e( 'When the download is done, the package appears at the top of this tab with an Import button. Importing is a separate step that you start yourself: it replaces this site with the other one.', 'symelo-backups-and-migration' ); ?></li>
			</ol>
			<?php if ( null !== $pulling ) : ?>
				<div class="symelo-callout" role="status">
					<p>
						<strong><?php esc_html_e( 'A package is downloading now.', 'symelo-backups-and-migration' ); ?></strong>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: percent done, 2: what is happening, e.g. "Downloading file 2 of 5: …" */
								__( '%1$s%% done: %2$s', 'symelo-backups-and-migration' ),
								number_format_i18n( JobView::percent( $pulling ) ),
								JobView::label( $pulling )
							)
						);
						?>
					</p>
					<p><?php esc_html_e( 'The progress at the top of this page updates by itself. Nothing is imported until you click Import.', 'symelo-backups-and-migration' ); ?></p>
				</div>
			<?php endif; ?>
			<?php Ui::form( 'migration_pull', 'symelo-pull-form' ); ?>
				<p class="symelo-copy-field">
					<label for="symelo-migration-pull"><?php esc_html_e( 'Migration link', 'symelo-backups-and-migration' ); ?></label>
				</p>
				<p class="symelo-copy">
					<input type="text" class="large-text code" id="symelo-migration-pull" name="link" required placeholder="symelo-migrate:…" spellcheck="false" autocomplete="off" autocapitalize="off" aria-describedby="symelo-migration-pull-help symelo-migration-pull-error">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Download the package', 'symelo-backups-and-migration' ); ?></button>
				</p>
				<p class="symelo-inline-error" id="symelo-migration-pull-error" role="alert" hidden></p>
				<p class="description" id="symelo-migration-pull-help"><?php esc_html_e( 'Paste the whole link: it starts with "symelo-migrate:" and works for 48 hours after it was made. Spaces and line breaks added while copying are ignored.', 'symelo-backups-and-migration' ); ?></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Packages whose import was prepared or is being prepared, from the
	 * jobs (kept 30 days): package ID => when. The package stays in the
	 * import folder after an import, so it isn't offered as new again.
	 *
	 * @return array<string, int>
	 */
	private function imported(): array {
		if ( null !== $this->imported ) {
			return $this->imported;
		}
		$this->imported = array();
		foreach ( $this->plugin->jobs()->recent( 40 ) as $job ) {
			if ( 'import' !== ( $job['type'] ?? '' ) || ! in_array( $job['status'] ?? '', array( 'queued', 'running', 'done' ), true ) ) {
				continue;
			}
			$id = (string) ( $job['options']['backup_id'] ?? '' );
			if ( Storage::is_backup_id( $id ) && ! isset( $this->imported[ $id ] ) ) {
				$finished              = (int) ( $job['finished'] ?? 0 );
				$this->imported[ $id ] = $finished > 0 ? $finished : (int) ( $job['created'] ?? 0 );
			}
		}
		return $this->imported;
	}

	/**
	 * The newest package that is complete and hasn't been imported yet,
	 * first on the tab: what importing does and the button for the next step.
	 */
	private function render_ready(): void {
		$imported = $this->imported();
		$ready    = array();
		foreach ( (array) $this->plugin->migration()->imports() as $package ) {
			if ( is_array( $package ) && ! empty( $package['complete'] ) && ! isset( $imported[ (string) ( $package['id'] ?? '' ) ] ) ) {
				$ready[] = $package;
			}
		}
		if ( ! $ready ) {
			return;
		}

		$package  = $ready[0];
		$id       = Ui::id( $package['id'] ?? '' );
		$old_home = untrailingslashit( (string) ( $package['site_home'] ?? '' ) );
		$new_home = untrailingslashit( home_url() );
		$review   = Ui::url(
			array(
				'tab'    => 'migration',
				'import' => $id,
			)
		) . '#symelo-import';
		$more     = count( $ready ) - 1;
		?>
		<div class="symelo-card symelo-ready" id="symelo-ready-import">
			<h2><?php esc_html_e( 'A package is ready to import', 'symelo-backups-and-migration' ); ?></h2>
			<p><?php esc_html_e( 'It is stored on this site now. Nothing has been imported yet: that is the next step, and it only starts when you confirm it.', 'symelo-backups-and-migration' ); ?></p>
			<table class="symelo-meta">
				<?php if ( '' !== $old_home ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'From', 'symelo-backups-and-migration' ); ?></th><td><code><?php echo esc_html( $old_home ); ?></code></td></tr>
				<?php endif; ?>
				<tr><th scope="row"><?php esc_html_e( 'Made on', 'symelo-backups-and-migration' ); ?></th><td><?php echo esc_html( Ui::time( (int) ( $package['created'] ?? 0 ) ) ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Size', 'symelo-backups-and-migration' ); ?></th><td><?php echo esc_html( Ui::bytes( (int) ( $package['size'] ?? 0 ) ) ); ?></td></tr>
				<?php if ( ! empty( $package['encrypted'] ) ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Encrypted', 'symelo-backups-and-migration' ); ?></th><td><?php empty( $package['key_known'] ) ? esc_html_e( 'Yes: you need its package key (or, for a package encrypted with the other site\'s settings, that site\'s encryption password).', 'symelo-backups-and-migration' ) : esc_html_e( 'Yes, with its package key, which came with the migration link: nothing to enter.', 'symelo-backups-and-migration' ); ?></td></tr>
				<?php endif; ?>
			</table>
			<h3><?php esc_html_e( 'What happens when you import it', 'symelo-backups-and-migration' ); ?></h3>
			<ol class="symelo-steps symelo-steps--numbered">
				<li><?php esc_html_e( 'You check the details and confirm on the next screen. Nothing changes before that.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'This site checks the package. That takes a minute or two, and the site stays online.', 'symelo-backups-and-migration' ); ?></li>
				<li>
					<?php
					esc_html_e( 'The restore screen opens and replaces this site\'s content, users, plugins, themes and settings with the package, step by step. Visitors see a maintenance message until it\'s done.', 'symelo-backups-and-migration' );
					if ( '' !== $old_home && $old_home !== $new_home ) {
						echo ' ' . esc_html(
							sprintf(
								/* translators: 1: address of the other site, 2: address of this site */
								__( 'Links to %1$s are changed to %2$s.', 'symelo-backups-and-migration' ),
								$old_home,
								$new_home
							)
						);
					}
					?>
				</li>
				<li><?php esc_html_e( 'Afterwards you log in with a username and password of the other site.', 'symelo-backups-and-migration' ); ?></li>
			</ol>
			<p class="symelo-button-row">
				<a class="button button-primary button-hero" href="<?php echo esc_url( $review ); ?>"><?php esc_html_e( 'Review and import', 'symelo-backups-and-migration' ); ?></a>
				<a class="button" href="<?php echo esc_url( Ui::url( array( 'tab' => 'backups' ) ) ); ?>"><?php esc_html_e( 'Back up this site first', 'symelo-backups-and-migration' ); ?></a>
			</p>
			<?php if ( $more > 0 ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of other packages */
							_n( '%d more package is waiting under "Packages ready to import" below.', '%d more packages are waiting under "Packages ready to import" below.', $more, 'symelo-backups-and-migration' ),
							$more
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Packages waiting in the import folder.
	 */
	private function render_packages(): void {
		?>
		<div class="symelo-card" id="symelo-imports">
			<div class="symelo-card__head">
				<h3><?php esc_html_e( 'Packages ready to import', 'symelo-backups-and-migration' ); ?></h3>
				<a class="button" href="<?php echo esc_url( Ui::url( array( 'tab' => 'migration' ) ) ); ?>#symelo-imports" data-scan-imports><?php esc_html_e( 'Look for packages', 'symelo-backups-and-migration' ); ?></a>
			</div>
			<div class="symelo-imports-list">
				<?php $this->render_imports(); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Table of packages in the import folder (also sent by Ajax::imports()).
	 */
	public function render_imports(): void {
		$migration  = $this->plugin->migration();
		$packages   = array_values( array_filter( (array) $migration->imports(), 'is_array' ) );
		$can_delete = method_exists( $migration, 'delete_import' );
		$started    = $this->imported();
		$finished   = method_exists( $migration, 'imported' ) ? $migration->imported() : array();
		if ( ! $packages ) {
			echo '<p class="symelo-empty">' . esc_html__( 'No packages yet. Upload one, pull one with a migration link, or put the files in the import folder.', 'symelo-backups-and-migration' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped symelo-table symelo-table--stack">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Package', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'From', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Size', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col" class="symelo-actions"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'symelo-backups-and-migration' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $packages as $package ) : ?>
					<?php
					$id         = Ui::id( $package['id'] ?? '' );
					$missing    = array_map( 'strval', (array) ( $package['missing'] ?? array() ) );
					$imported   = (int) ( $finished[ $id ] ?? 0 );
					$deleted_on = $imported > 0 && method_exists( $migration, 'deleted_on' ) ? (int) $migration->deleted_on( $id ) : 0;
					$args       = array(
						'tab'    => 'migration',
						'import' => $id,
					);
					$import_url = Ui::url( $args ) . '#symelo-import';
					?>
					<tr>
						<td data-label="<?php esc_attr_e( 'Package', 'symelo-backups-and-migration' ); ?>">
							<strong><?php echo esc_html( Ui::time( (int) ( $package['created'] ?? 0 ) ) ); ?></strong>
							<code class="symelo-block"><?php echo esc_html( $id ); ?></code>
						</td>
						<td data-label="<?php esc_attr_e( 'From', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( '' !== (string) ( $package['site_home'] ?? '' ) ? (string) $package['site_home'] : '—' ); ?></td>
						<td class="symelo-nowrap" data-label="<?php esc_attr_e( 'Size', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( Ui::bytes( (int) ( $package['size'] ?? 0 ) ) ); ?></td>
						<td data-label="<?php esc_attr_e( 'Status', 'symelo-backups-and-migration' ); ?>">
							<?php
							if ( empty( $package['complete'] ) ) {
								echo wp_kses( Ui::badge( 'warn', __( 'Files missing', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
								if ( $missing ) {
									echo '<span class="description symelo-block">' . esc_html( implode( ', ', array_slice( $missing, 0, 6 ) ) . ( count( $missing ) > 6 ? ' …' : '' ) ) . '</span>';
								}
							} elseif ( $imported > 0 ) {
								/* translators: %s: date and time */
								echo wp_kses( Ui::badge( 'ok', sprintf( __( 'Imported %s', 'symelo-backups-and-migration' ), Ui::time( $imported ) ) ), Ui::allowed_html() );
								if ( $deleted_on > 0 ) {
									/* translators: %s: date */
									echo '<span class="description symelo-block">' . esc_html( sprintf( __( 'Deleted automatically on %s.', 'symelo-backups-and-migration' ), Ui::time( $deleted_on ) ) ) . '</span>';
								}
							} else {
								echo wp_kses( Ui::badge( 'ok', __( 'Complete', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
								if ( isset( $started[ $id ] ) ) {
									/* translators: %s: date and time */
									echo wp_kses( ' ' . Ui::badge( 'info', sprintf( __( 'Import started %s', 'symelo-backups-and-migration' ), Ui::time( $started[ $id ] ) ) ), Ui::allowed_html() );
								}
							}
							?>
						</td>
						<td class="symelo-actions">
							<div class="symelo-row-actions">
								<?php if ( ! empty( $package['complete'] ) ) : ?>
									<a class="button<?php echo $imported > 0 ? '' : ' button-primary'; ?>" href="<?php echo esc_url( $import_url ); ?>"><?php echo esc_html( $imported > 0 ? __( 'Import again', 'symelo-backups-and-migration' ) : __( 'Import', 'symelo-backups-and-migration' ) ); ?></a>
								<?php endif; ?>
								<?php if ( $can_delete ) : ?>
									<?php Ui::form( 'delete_import', 'symelo-inline-form', __( 'Delete this package? Its files are removed from the import folder on this server. This can\'t be undone.', 'symelo-backups-and-migration' ) ); ?>
										<?php Ui::hidden( 'package', $id ); ?>
										<button type="submit" class="button symelo-button-danger"><?php echo esc_html( $imported > 0 ? __( 'Delete now', 'symelo-backups-and-migration' ) : __( 'Delete', 'symelo-backups-and-migration' ) ); ?></button>
									</form>
								<?php endif; ?>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description symelo-table-note">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of days */
					_n( 'Packages are deleted automatically %d day after their import finished, together with their working files. Packages that weren\'t imported stay until you delete them.', 'Packages are deleted automatically %d days after their import finished, together with their working files. Packages that weren\'t imported stay until you delete them.', MigrationService::KEEP_IMPORTED_DAYS, 'symelo-backups-and-migration' ),
					MigrationService::KEEP_IMPORTED_DAYS
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * Confirmation before importing a package.
	 *
	 * @param string $id Package (backup) ID.
	 */
	private function render_import_confirm( string $id ): void {
		$package = null;
		foreach ( (array) $this->plugin->migration()->imports() as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['id'] ?? '' ) === $id ) {
				$package = $candidate;
				break;
			}
		}
		if ( ! $package || ! Storage::is_backup_id( $id ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That package isn\'t in the import folder any more.', 'symelo-backups-and-migration' ) . '</p></div>';
			return;
		}
		if ( empty( $package['complete'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This package is missing files. Upload the rest first.', 'symelo-backups-and-migration' ) . '</p></div>';
			return;
		}

		$old_home = untrailingslashit( (string) ( $package['site_home'] ?? '' ) );
		$new_home = untrailingslashit( home_url() );
		?>
		<div class="symelo-card symelo-restore" id="symelo-import">
			<h2><?php esc_html_e( 'Import this package', 'symelo-backups-and-migration' ); ?></h2>
			<table class="symelo-meta">
				<tr><th scope="row"><?php esc_html_e( 'Made on', 'symelo-backups-and-migration' ); ?></th><td><?php echo esc_html( Ui::time( (int) ( $package['created'] ?? 0 ) ) ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Size', 'symelo-backups-and-migration' ); ?></th><td><?php echo esc_html( Ui::bytes( (int) ( $package['size'] ?? 0 ) ) ); ?></td></tr>
				<?php if ( '' !== $old_home ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Links', 'symelo-backups-and-migration' ); ?></th><td><code><?php echo esc_html( $old_home ); ?></code> &rarr; <code><?php echo esc_html( $new_home ); ?></code></td></tr>
				<?php endif; ?>
			</table>

			<?php if ( ! empty( $package['newer_wp'] ) ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: WordPress version of the package, 2: WordPress version of this site */
								__( 'This package was made with WordPress %1$s, and this site runs %2$s. An import never replaces WordPress itself, so update WordPress here first, then import.', 'symelo-backups-and-migration' ),
								(string) ( $package['wp_version'] ?? '' ),
								get_bloginfo( 'version' )
							)
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="symelo-callout symelo-callout--bad">
				<p><strong><?php esc_html_e( 'Everything on this site is replaced.', 'symelo-backups-and-migration' ); ?></strong></p>
				<p><?php esc_html_e( 'Posts, pages, users, plugins, themes, media and settings all come from the package. Afterwards you log in with a username and password from the other site. Make a backup of this site first if you might need it.', 'symelo-backups-and-migration' ); ?></p>
			</div>
			<div class="symelo-callout symelo-callout--warn">
				<p><strong><?php esc_html_e( 'Your site will be in maintenance mode during the import.', 'symelo-backups-and-migration' ); ?></strong> <?php esc_html_e( 'Keep this browser tab open until it says it\'s done.', 'symelo-backups-and-migration' ); ?></p>
			</div>
			<h3><?php esc_html_e( 'What happens after you click Import', 'symelo-backups-and-migration' ); ?></h3>
			<ol class="symelo-steps symelo-steps--numbered">
				<li><?php esc_html_e( 'This page checks the package and shows its progress. The site stays online meanwhile.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'The restore screen opens by itself. It shows each step with its progress and a log, and replaces the site step by step.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'If the connection drops, open the restore screen\'s address again: it continues where it stopped.', 'symelo-backups-and-migration' ); ?></li>
			</ol>
			<p class="description"><?php esc_html_e( 'Packages from another site can\'t be verified here, so only import packages you made yourself or trust.', 'symelo-backups-and-migration' ); ?></p>

			<?php Ui::form( 'migration_import', 'symelo-restore-form', __( 'Import this package and replace this site? This can\'t be undone without a backup.', 'symelo-backups-and-migration' ) ); ?>
				<?php Ui::hidden( 'package', $id ); ?>
				<p class="symelo-field-line">
					<label for="symelo-import-password"><?php esc_html_e( 'Encryption password', 'symelo-backups-and-migration' ); ?></label>
					<input type="password" class="regular-text" id="symelo-import-password" name="password" value="" autocomplete="off" spellcheck="false">
				</p>
				<p class="description"><?php esc_html_e( 'Only needed when the package is encrypted and didn\'t come with a migration link: enter its package key (or, for a package encrypted with the other site\'s settings, that site\'s encryption password).', 'symelo-backups-and-migration' ); ?></p>
				<div class="symelo-check">
					<label for="symelo-import-confirm">
						<input type="checkbox" id="symelo-import-confirm" name="confirm" value="1" required>
						<span><?php esc_html_e( 'I understand that this site\'s content and users will be replaced.', 'symelo-backups-and-migration' ); ?></span>
					</label>
				</div>
				<p class="symelo-button-row">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Import and replace this site', 'symelo-backups-and-migration' ); ?></button>
					<a href="<?php echo esc_url( Ui::url( array( 'tab' => 'migration' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'symelo-backups-and-migration' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Create a migration package.
	 */
	public function handle_migration_export(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_migration_export' );

		Admin::started(
			$this->plugin->migration()->export( array( 'encrypt' => Request::flag( 'encrypt' ) ) ),
			__( 'Creating the migration package. It runs in the background; the download links appear here when it is ready.', 'symelo-backups-and-migration' ),
			'migration'
		);
	}

	/**
	 * "Get link": a fresh migration link for a package on this server. With
	 * response=json (admin.js) the link comes back as JSON and is shown in
	 * place; otherwise the page reloads and shows it once in the package's row.
	 */
	public function handle_migration_link(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_migration_link' );

		$json      = 'json' === Request::text( 'response', 10 );
		$id        = Request::id( 'package' );
		$migration = $this->plugin->migration();
		$back      = Ui::url( array( 'tab' => 'migration' ) ) . '#symelo-package-' . $id;
		$result    = Storage::is_backup_id( $id ) ? $migration->migration_link( $id ) : new \WP_Error( 'symelo_backups_not_found', __( 'Migration package not found on this server.', 'symelo-backups-and-migration' ) );
		if ( ! is_wp_error( $result ) && ( ! is_array( $result ) || empty( $result['link'] ) || ! is_string( $result['link'] ) ) ) {
			$result = new \WP_Error( 'symelo_backups_link_failed', __( 'The migration link couldn\'t be created.', 'symelo-backups-and-migration' ) );
		}

		if ( is_wp_error( $result ) ) {
			if ( $json ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
			}
			Notices::flash( 'error', $result->get_error_message() );
			Admin::redirect( $back );
		}

		$expires = (int) ( $result['expires'] ?? 0 );
		if ( $json ) {
			nocache_headers();
			wp_send_json_success(
				array(
					'link'    => $result['link'],
					'expires' => $expires,
					'note'    => self::link_note( $expires ),
					'label'   => __( 'Migration link', 'symelo-backups-and-migration' ),
				)
			);
		}

		Notices::keep_secret(
			'migration_link',
			(string) wp_json_encode(
				array(
					'backup_id' => $id,
					'link'      => $result['link'],
					'expires'   => $expires,
				)
			)
		);
		Admin::redirect( $back );
	}

	/**
	 * Delete a package from the import folder.
	 */
	public function handle_delete_import(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_delete_import' );

		$id        = Request::id( 'package' );
		$migration = $this->plugin->migration();
		$back      = Ui::url( array( 'tab' => 'migration' ) ) . '#symelo-imports';
		if ( ! Storage::is_backup_id( $id ) ) {
			Notices::flash( 'error', __( 'That package isn\'t in the import folder any more.', 'symelo-backups-and-migration' ) );
			Admin::redirect( $back );
		}
		if ( ! method_exists( $migration, 'delete_import' ) ) {
			Notices::flash( 'error', __( 'The package couldn\'t be deleted. Delete its folder in the import folder by FTP instead.', 'symelo-backups-and-migration' ) );
			Admin::redirect( $back );
		}

		$result = $migration->delete_import( $id );
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} else {
			Notices::flash( 'success', __( 'The package was deleted.', 'symelo-backups-and-migration' ) );
		}
		Admin::redirect( $back );
	}

	/**
	 * Download a package from another site's migration link.
	 */
	public function handle_migration_pull(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_migration_pull' );

		// Not Request::url(): a migration link isn't a web address (it starts
		// with "symelo-migrate:"), and esc_url_raw() would empty it.
		$link = Request::link( 'link' );
		if ( '' === $link ) {
			Notices::flash( 'error', Pull::messages()['empty'] );
			Admin::to_tab( 'migration' );
		}

		Admin::started(
			$this->plugin->migration()->pull( $link ),
			__( 'Downloading the package from the other site. This only copies it to this site: when it is done, it appears at the top of this tab, and nothing is imported until you click Import.', 'symelo-backups-and-migration' ),
			'migration'
		);
	}

	/**
	 * Import a package (prepares it; the browser then continues to the
	 * restorer, like a restore).
	 */
	public function handle_migration_import(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_migration_import' );

		$id    = Request::id( 'package' );
		$retry = array( 'import' => $id );
		if ( ! Storage::is_backup_id( $id ) ) {
			Notices::flash( 'error', __( 'That package isn\'t in the import folder any more.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'migration' );
		}
		if ( ! Request::flag( 'confirm' ) ) {
			Notices::flash( 'error', __( 'Confirm that this site may be replaced.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'migration', $retry );
		}

		$options  = array( 'confirm_foreign' => true );
		$password = Request::secret( 'password' );
		if ( '' !== $password ) {
			$options['password'] = $password;
		}

		Admin::started(
			$this->plugin->migration()->import( $id, $options ),
			__( 'Getting the package ready. The import starts as soon as it has been checked.', 'symelo-backups-and-migration' ),
			'migration',
			$retry
		);
	}
}
