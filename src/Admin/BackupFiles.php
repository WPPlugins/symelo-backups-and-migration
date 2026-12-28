<?php
/**
 * The downloadable files of a backup.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads of a local backup: the handler that streams one file or the
 * whole backup as a ZIP (BackupService::download_url() / archive_url()), and
 * the buttons for them. The storage folder is never linked.
 */
final class BackupFiles {

	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register the download handler: admin-post.php, and admin-ajax.php for
	 * links on pages rendered by version 1.0.0.
	 */
	public function register(): void {
		add_action( 'admin_post_' . BackupService::DOWNLOAD_ACTION, array( $this, 'handle_download' ) );
		add_action( 'wp_ajax_' . BackupService::DOWNLOAD_ACTION, array( $this, 'handle_download' ) );
	}

	/**
	 * Stream a backup file, or with all=1 every file as one ZIP archive
	 * (all=chain: with the earlier backups an incremental backup builds on).
	 * Problems end on a page that says what went wrong (the links have no
	 * "download" attribute, so the browser shows it instead of a failed
	 * download).
	 */
	public function handle_download(): void {
		Admin::authorize();
		check_admin_referer( BackupService::DOWNLOAD_NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked just above.
		$id   = isset( $_GET['backup'] ) ? sanitize_text_field( wp_unslash( $_GET['backup'] ) ) : '';
		$file = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		$all  = isset( $_GET['all'] ) ? sanitize_key( wp_unslash( $_GET['all'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$backups = $this->plugin->backups();
		if ( '' !== $all && '0' !== $all ) {
			$error = $backups->send_archive( $id, 'chain' === $all );
		} else {
			// The name is compared with the manifest as it is: sanitize_file_name()
			// would turn "x.database.sql.gz" into "x.database.sql_.gz".
			$path = $backups->local_file( $id, $file );
			if ( ! is_wp_error( $path ) ) {
				BackupService::send_file( $path, $file );
			}
			$error = $path;
		}

		wp_die(
			esc_html( is_wp_error( $error ) ? $error->get_error_message() : __( 'The file couldn\'t be sent.', 'symelo-backups-and-migration' ) ),
			esc_html__( 'Download failed', 'symelo-backups-and-migration' ),
			array(
				'response'  => is_wp_error( $error ) ? (int) ( $error->get_error_data()['status'] ?? 404 ) : 500,
				'back_link' => true,
			)
		);
	}

	/**
	 * Files of a backup: file, label, size.
	 *
	 * @param Plugin $plugin    Plugin.
	 * @param string $backup_id Backup ID.
	 * @return array<int, array{file: string, label: string, size: int}>
	 */
	public static function all( Plugin $plugin, string $backup_id ): array {
		if ( ! Storage::is_backup_id( $backup_id ) ) {
			return array();
		}
		$manifest = $plugin->backups()->get( $backup_id );
		if ( ! is_array( $manifest ) ) {
			return array();
		}

		$path  = $plugin->backups()->local_file( $backup_id, 'manifest.json' );
		$files = array(
			array(
				'file'  => 'manifest.json',
				'label' => __( 'Manifest', 'symelo-backups-and-migration' ),
				'size'  => is_string( $path ) ? (int) @filesize( $path ) : 0, // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Only a size to show.
			),
		);

		$database = is_array( $manifest['database'] ?? null ) ? $manifest['database'] : array();
		if ( ! empty( $database['file'] ) ) {
			$files[] = array(
				'file'  => basename( (string) $database['file'] ),
				'label' => __( 'Database', 'symelo-backups-and-migration' ),
				'size'  => (int) ( $database['size'] ?? 0 ),
			);
		}

		$archive = is_array( $manifest['files'] ?? null ) ? $manifest['files'] : array();
		$parts   = array_values( array_filter( (array) ( $archive['parts'] ?? array() ), 'is_array' ) );
		foreach ( $parts as $index => $part ) {
			if ( empty( $part['file'] ) ) {
				continue;
			}
			$files[] = array(
				'file'  => basename( (string) $part['file'] ),
				/* translators: %d: part number */
				'label' => count( $parts ) > 1 ? sprintf( __( 'Files, part %d', 'symelo-backups-and-migration' ), $index + 1 ) : __( 'Files', 'symelo-backups-and-migration' ),
				'size'  => (int) ( $part['size'] ?? 0 ),
			);
		}

		$index = is_array( $archive['index'] ?? null ) ? $archive['index'] : array();
		if ( ! empty( $index['file'] ) ) {
			$files[] = array(
				'file'  => basename( (string) $index['file'] ),
				'label' => __( 'File index', 'symelo-backups-and-migration' ),
				'size'  => (int) ( $index['size'] ?? 0 ),
			);
		}

		// Only names that look like backup files are linked.
		return array_values(
			array_filter(
				$files,
				static function ( array $file ): bool {
					return 'manifest.json' === $file['file'] || ( BackupService::is_file_name( $file['file'] ) && (bool) preg_match( '/\.(gz|enc)$/', $file['file'] ) );
				}
			)
		);
	}

	/**
	 * The "Download" button of a row: a menu with the downloads.
	 *
	 * @param Plugin $plugin    Plugin.
	 * @param string $backup_id Backup ID.
	 */
	public static function render_menu( Plugin $plugin, string $backup_id ): void {
		?>
		<details class="symelo-menu symelo-downloads">
			<summary class="button"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download', 'symelo-backups-and-migration' ); ?></summary>
			<div class="symelo-menu__panel">
				<?php self::render_list( $plugin, $backup_id ); ?>
			</div>
		</details>
		<?php
	}

	/**
	 * The downloads of a local backup: "Download all" (one ZIP), a button
	 * per file with its name and size, and what to download to restore
	 * elsewhere. An incremental
	 * backup gets "Download all" for its whole chain (the earlier backups it
	 * builds on, each in its own folder) first, then its own ZIP.
	 *
	 * @param Plugin $plugin    Plugin.
	 * @param string $backup_id Backup ID.
	 */
	public static function render_list( Plugin $plugin, string $backup_id ): void {
		$files = self::all( $plugin, $backup_id );
		if ( ! $files ) {
			echo '<p class="description">' . esc_html__( 'The files of this backup can\'t be read.', 'symelo-backups-and-migration' ) . '</p>';
			return;
		}

		$backups  = $plugin->backups();
		$archive  = $backups->archive( $backup_id );
		$manifest = $backups->catalog()->local_manifest( $backup_id );
		$earlier  = is_array( $manifest ) ? count( Catalog::chain_of( $manifest ) ) - 1 : 0;
		$chain    = $earlier > 0 ? $backups->archive( $backup_id, true ) : null;
		?>
		<div class="symelo-downloads__list">
			<?php if ( $earlier > 0 && ! is_wp_error( $chain ) && null !== $chain ) : ?>
				<p class="symelo-downloads__all">
					<a class="button button-primary symelo-download-all" href="<?php echo esc_url( $backups->archive_url( $backup_id, true ) ); ?>">
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of earlier backups */
								_n( 'Download all, with %d earlier backup', 'Download all, with %d earlier backups', $earlier, 'symelo-backups-and-migration' ),
								$earlier
							)
						);
						?>
						<span class="symelo-download__size"><?php echo esc_html( Ui::bytes( $chain['zip']->size() ) ); ?></span>
					</a>
				</p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of earlier backups, 2: ZIP file name */
							_n( 'Everything needed to restore this incremental backup: it and the %1$d earlier backup it builds on, each in a folder named after its ID, in one ZIP archive, %2$s. Unzip it before you upload the files to another site.', 'Everything needed to restore this incremental backup: it and the %1$d earlier backups it builds on, each in a folder named after its ID, in one ZIP archive, %2$s. Unzip it before you upload the files to another site.', $earlier, 'symelo-backups-and-migration' ),
							$earlier,
							$chain['name']
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! is_wp_error( $archive ) ) : ?>
				<p class="symelo-downloads__all">
					<a class="button <?php echo esc_attr( $earlier > 0 ? 'button-secondary' : 'button-primary' ); ?> symelo-download-all" href="<?php echo esc_url( $backups->archive_url( $backup_id ) ); ?>">
						<span class="dashicons dashicons-download" aria-hidden="true"></span>
						<?php echo esc_html( $earlier > 0 ? __( 'Download this backup only', 'symelo-backups-and-migration' ) : __( 'Download all', 'symelo-backups-and-migration' ) ); ?>
						<span class="symelo-download__size"><?php echo esc_html( Ui::bytes( $archive['zip']->size() ) ); ?></span>
					</a>
				</p>
				<p class="description">
					<?php
					if ( $earlier > 0 ) {
						echo esc_html(
							sprintf(
								/* translators: 1: number of files, 2: ZIP file name */
								_n( 'Its %1$d file in one ZIP archive, %2$s. It can\'t be restored elsewhere without the earlier backups.', 'Its %1$d files in one ZIP archive, %2$s. It can\'t be restored elsewhere without the earlier backups.', count( $files ), 'symelo-backups-and-migration' ),
								count( $files ),
								$archive['name']
							)
						);
					} else {
						echo esc_html(
							sprintf(
								/* translators: 1: number of files, 2: ZIP file name */
								_n( '%1$d file in one ZIP archive, %2$s. Unzip it before you upload the file to another site.', 'All %1$d files in one ZIP archive, %2$s. Unzip it before you upload the files to another site.', count( $files ), 'symelo-backups-and-migration' ),
								count( $files ),
								$archive['name']
							)
						);
					}
					?>
				</p>
			<?php endif; ?>
			<?php if ( $earlier > 0 && is_wp_error( $chain ) ) : ?>
				<p class="description symelo-downloads__chain-missing"><?php echo esc_html( $chain->get_error_message() ); ?></p>
			<?php endif; ?>
			<ul class="symelo-files">
				<?php foreach ( $files as $file ) : ?>
					<li>
						<a class="symelo-file" href="<?php echo esc_url( $backups->download_url( $backup_id, $file['file'] ) ); ?>">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<span class="symelo-file__text">
								<span class="symelo-file__label"><?php echo esc_html( $file['label'] ); ?></span>
								<span class="symelo-file__name"><?php echo esc_html( $file['file'] ); ?></span>
							</span>
							<span class="symelo-file__size"><?php echo esc_html( $file['size'] > 0 ? Ui::bytes( $file['size'] ) : '' ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="description">
				<?php
				if ( $earlier > 0 ) {
					esc_html_e( 'To restore it elsewhere, download every file of this backup and of the earlier backups it builds on, including their manifests.', 'symelo-backups-and-migration' );
				} else {
					esc_html_e( 'To restore it elsewhere, download every file, including the manifest.', 'symelo-backups-and-migration' );
				}
				?>
			</p>
		</div>
		<?php
	}
}
