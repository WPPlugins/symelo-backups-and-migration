<?php
/**
 * The backup job.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Format\BlockReader;
use Symelo\Backups\Format\BlockWriter;
use Symelo\Backups\Format\Cipher;
use Symelo\Backups\Format\Dumper;
use Symelo\Backups\Format\FileIndex;
use Symelo\Backups\Format\FormatException;
use Symelo\Backups\Format\Manifest;
use Symelo\Backups\Format\PathGuard;
use Symelo\Backups\Format\TarWriter;
use Symelo\Backups\Jobs\Context;
use Symelo\Backups\Jobs\HandlerInterface;
use Symelo\Backups\Jobs\JobException;
use Symelo\Backups\Jobs\Transfer;
use Symelo\Backups\Migration\Pull;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams list files in our own storage folder.

/**
 * Makes one backup in resumable steps:
 *
 * 1. prepare       choose full or incremental (and the parent), create the folder
 * 2. parent_index  incremental: get the parent's file index (downloaded when only
 *                  remote), read it with FileIndex::each() into shards by path
 * 3. database      dump the database into {id}.database.sql.gz[.enc]
 * 4. verify_db     read the dump back and check its end marker
 * 5. scan          list the files of the selected components
 * 6. shard, diff   incremental: compare with the parent's index (in shards, so
 *                  memory stays bounded) into files to archive, unchanged files
 *                  and deleted paths
 * 7. archive       write {id}.files.{n}.tar.gz[.enc] parts (wp-config.php is never
 *                  backed up)
 * 8. index         write {id}.index.gz[.enc]: every current file and which
 *                  backup holds its version
 * 9. finalize      checksums, signed manifest.json written last
 * 10. upload       copy to each destination, manifest last
 * 11. retention    remove old backups per the rules
 *
 * Big lists (scan results, diffs) live in the job's scratch folder; the
 * job state only holds offsets, counters and the writers' resume points.
 */
final class BackupJob implements HandlerInterface {

	const MB = 1048576;

	/**
	 * Option password_source of a migration package encrypted with its
	 * package key (instead of the site's encryption password).
	 */
	const KEY_PASSWORD = 'installer_key';

	/**
	 * Files per shard when comparing with the parent's index.
	 */
	const SHARD_FILES = 20000;

	private Plugin $plugin;
	private ?Catalog $catalog = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Work until the slice ends.
	 *
	 * @param Context $context Job context.
	 */
	public function run( Context $context ): bool {
		while ( true ) {
			$step = (string) $context->get( 'step', 'prepare' );
			if ( 'done' === $step ) {
				return true;
			}
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}

			switch ( $step ) {
				case 'prepare':
					$finished = $this->prepare( $context );
					break;
				case 'check_parent':
					$finished = $this->check_parent( $context );
					break;
				case 'parent_index':
					$finished = $this->parent_index( $context );
					break;
				case 'database':
					$finished = $this->database( $context );
					break;
				case 'verify_db':
					$finished = $this->verify_database( $context );
					break;
				case 'scan':
					$finished = $this->scan( $context );
					break;
				case 'shard':
					$finished = $this->shard( $context );
					break;
				case 'diff':
					$finished = $this->diff( $context );
					break;
				case 'archive':
					$finished = $this->archive( $context );
					break;
				case 'index':
					$finished = $this->index( $context );
					break;
				case 'finalize':
					$finished = $this->finalize( $context );
					break;
				case 'upload':
					$finished = $this->upload( $context );
					break;
				case 'retention':
					$finished = $this->retention( $context );
					break;
				default:
					throw new JobException( esc_html__( 'The backup job is in an unknown state. Please start the backup again.', 'symelo-backups-and-migration' ) );
			}

			$context->worked();
			if ( ! $finished ) {
				return false;
			}
			$context->checkpoint();
		}
	}

	/**
	 * Remove a backup that didn't finish. A complete backup (manifest
	 * written) is kept even when a later step failed; only the files of an
	 * unfinished upload are removed from the destination.
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
		$id = (string) $context->get( 'backup_id', '' );
		if ( ! Storage::is_backup_id( $id ) ) {
			return;
		}

		// Cancelled during an upload: stop the unfinished one on the
		// destination, and remove the files that were already there.
		$upload = (array) $context->get( 'upload', array() );
		if ( 'upload' === $context->get( 'step' ) && $upload ) {
			$destinations = array_values( (array) $context->option( 'destinations', array() ) );
			$manifest     = Catalog::read_manifest( Storage::backup_dir( $id ) . '/manifest.json' );
			$destination  = (string) ( $destinations[ (int) ( $upload['dest'] ?? 0 ) ] ?? '' );
			$manager      = $this->plugin->destinations();
			$config       = '' === $destination ? null : $manager->get( $destination );
			$type         = null === $config ? null : $manager->type_of( $config );
			if ( null !== $manifest && null !== $config && null !== $type ) {
				$files = array_merge( Catalog::files_of( $manifest ), array( 'manifest.json' ) );
				$file  = (string) ( $files[ (int) ( $upload['file'] ?? 0 ) ] ?? '' );
				if ( '' !== $file && ! empty( $upload['transfer'] ) ) {
					Transfer::abort_upload( $type, $config, $manager->remote_name( $id, $file ), (array) $upload['transfer'] );
				}
				$this->remove_partial_upload( $context, $type, $config, $id, (array) ( $upload['uploaded'][ $destination ] ?? array() ), $manifest );
			}
		}

		$dir = Storage::backup_dir( $id );
		if ( is_dir( $dir ) && ! is_file( $dir . '/manifest.json' ) ) {
			Fs::delete_tree( $dir, Storage::path( 'backups' ) );
			$context->log( 'Removed the unfinished backup folder.' );
		}
	}

	/**
	 * Step 1: decide what to make.
	 *
	 * @param Context $context Context.
	 */
	private function prepare( Context $context ): bool {
		$components = (array) $context->option( 'components', array() );
		$files      = Catalog::file_components( $components );
		$trigger    = (string) $context->option( 'trigger', 'manual' );
		$type       = (string) $context->option( 'type', 'full' );

		foreach ( (array) $context->option( 'start_warnings', array() ) as $warning ) {
			$context->warn( (string) $warning );
		}
		// Destinations that are missing or can't be used here failed already.
		$failed = (array) $context->option( 'failed_destinations', array() );
		if ( $failed ) {
			$context->result( array( 'destinations' => $failed ) );
		}

		// Remembers the password's fingerprint; all encrypted files of the
		// backup share one key derivation.
		if ( null !== $this->password( $context ) ) {
			// A package for another server, locked with its package key:
			// PBKDF2, which every server can derive (the key is long and random).
			$context->set( 'kdf', Cipher::params( self::KEY_PASSWORD === $context->option( 'password_source', '' ) ) );
		}

		$parent = null;
		if ( $files && 'full' !== $type && ! in_array( $trigger, array( 'pre-update', 'migration' ), true ) && ! $context->option( 'paths' ) ) {
			$destinations = (array) $context->option( 'destinations', array() );
			$parent       = $this->catalog()->find_parent( $files, $trigger, $destinations ? $destinations : array( 'local' ), (int) $context->option( 'full_every', 7 ) );
			// Entry names follow the folder layout (Fs::root()): a parent made
			// with another layout can't be built on.
			if ( null !== $parent && (string) ( $parent['manifest']['site']['core_dir'] ?? '' ) !== Fs::core_dir() ) {
				$context->log( 'The folders of WordPress and wp-content were laid out differently in the last backup: making a full backup.' );
				$parent = null;
			}
			if ( null === $parent && 'incremental' === $type ) {
				$context->log( 'No earlier backup to build on (or the chain is too old or incomplete): making a full backup.' );
			}
		}

		if ( null !== $parent ) {
			$index = (array) ( $parent['manifest']['files']['index'] ?? array() );
			$context->set(
				'parent',
				array(
					'id'     => $parent['id'],
					'source' => $parent['source'],
					'chain'  => Catalog::chain_of( $parent['manifest'] ),
					'index'  => array(
						'file'   => (string) ( $index['file'] ?? '' ),
						'size'   => (int) ( $index['size'] ?? -1 ),
						'sha256' => (string) ( $index['sha256'] ?? '' ),
					),
				)
			);
		}

		$this->assign_id( $context );
		$id = (string) $context->get( 'backup_id' );

		$context->log(
			sprintf(
				'Backup %1$s: %2$s, components %3$s, destinations %4$s, encryption %5$s.',
				$id,
				null !== $parent ? 'incremental on ' . $parent['id'] : 'full',
				implode( ', ', $components ),
				$context->option( 'destinations' ) ? implode( ', ', (array) $context->option( 'destinations' ) ) : 'this server only',
				(string) $context->option( 'encryption', 'off' )
			)
		);
		$context->progress( $this->percent( $context, 'prepare', 1 ), 'prepare', __( 'Preparing the backup', 'symelo-backups-and-migration' ) );

		if ( null === $parent ) {
			$context->set( 'step', $this->after_database_step( $context, true ) );
		} else {
			$context->set( 'step', $context->option( 'destinations' ) ? 'check_parent' : 'parent_index' );
		}
		return true;
	}

	/**
	 * Create the backup ID, folder and manifest skeleton (again, when an
	 * incremental backup falls back to a full one before writing anything).
	 *
	 * @param Context $context Context.
	 */
	private function assign_id( Context $context ): void {
		$components = array_values( array_intersect( \Symelo\Backups\Settings\Settings::COMPONENTS, (array) $context->option( 'components', array() ) ) );
		$files      = Catalog::file_components( $components );
		$trigger    = (string) $context->option( 'trigger', 'manual' );
		$parent     = $context->get( 'parent' );

		if ( 'pre-update' === $trigger || 'migration' === $trigger ) {
			$type = $trigger;
		} elseif ( $parent ) {
			$type = 'incremental';
		} elseif ( ! $files ) {
			$type = 'database';
		} elseif ( ! in_array( 'database', $components, true ) ) {
			$type = 'files';
		} else {
			$type = 'full';
		}

		$old = (string) $context->get( 'backup_id', '' );
		if ( Storage::is_backup_id( $old ) ) {
			Fs::delete_tree( Storage::backup_dir( $old ), Storage::path( 'backups' ) );
		}

		$id  = Storage::new_backup_id( $type );
		$dir = Storage::backup_dir( $id );
		if ( ! Fs::mkdir( $dir ) ) {
			throw new JobException( esc_html__( 'The backup folder could not be created. Check that the uploads folder is writable.', 'symelo-backups-and-migration' ) );
		}

		$mode  = (string) $context->option( 'encryption', 'off' );
		$chain = $parent ? array_merge( (array) $parent['chain'], array( $id ) ) : array( $id );

		$context->set( 'backup_id', $id );
		$context->set(
			'manifest',
			array(
				'format'         => Manifest::FORMAT,
				'format_version' => Manifest::VERSION,
				'id'             => $id,
				'created'        => time(),
				'type'           => $type,
				'trigger'        => $trigger,
				'note'           => (string) $context->option( 'note', '' ),
				'parent'         => $parent ? (string) $parent['id'] : null,
				'chain'          => $chain,
				'site'           => $this->plugin->backups()->site_info(),
				'components'     => $components,
				'database'       => null,
				'files'          => null,
				'encryption'     => 'off' === $mode ? null : array( 'files' => $mode ),
			)
		);
		if ( '' !== (string) $context->option( 'update_run', '' ) ) {
			// Backups of one update run stay together (Retention).
			$context->set( 'manifest', (array) $context->get( 'manifest' ) + array( 'update_run' => (string) $context->option( 'update_run' ) ) );
		}
	}

	/**
	 * Step 1b: make sure the backups to build on really are at every
	 * destination. The catalog only remembers what was uploaded; a cleanup
	 * rule or somebody may have removed them since. Without them a new
	 * incremental backup couldn't be restored from there, so when one is
	 * missing, or the destination can't be listed, a full backup is made.
	 * Destinations that never list files (Email) can't be checked.
	 *
	 * @param Context $context Context.
	 */
	private function check_parent( Context $context ): bool {
		$parent       = (array) $context->get( 'parent' );
		$destinations = array_values( (array) $context->option( 'destinations', array() ) );
		$manager      = $this->plugin->destinations();
		$index        = (int) $context->get( 'parent_checked', 0 );
		$total        = count( $destinations );

		while ( $index < $total ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			$config = $manager->get( (string) $destinations[ $index ] );
			$type   = null === $config ? null : $manager->type_of( $config );
			if ( null === $config || null === $type ) {
				return $this->fall_back_to_full( $context, 'A destination with the previous backup is gone.' );
			}

			if ( ! empty( $type->capabilities()['list'] ) ) {
				$context->progress(
					$this->percent( $context, 'prepare', 1 ),
					'parent_index',
					sprintf(
						/* translators: %s: destination name */
						__( 'Checking the backups on %s', 'symelo-backups-and-migration' ),
						$config->label()
					)
				);
				try {
					$listing = $type->list_files( $config, $manager->site_key() . '/' );
				} catch ( \Throwable $e ) {
					$listing = new \WP_Error( 'symelo_backups_list', Message::of( $e ) );
				}
				$context->worked();

				if ( ! is_array( $listing ) ) {
					// A short outage shouldn't cost a full backup.
					$tries = (int) $context->get( 'parent_check_tries', 0 ) + 1;
					$error = is_wp_error( $listing ) ? $listing->get_error_message() : 'invalid file list';
					if ( $tries < 3 ) {
						$context->set( 'parent_check_tries', $tries );
						$context->log( sprintf( 'The backups on %1$s could not be listed, trying again: %2$s', $config->label(), $error ), 'warning' );
						$context->delay_until( microtime( true ) + 30 );
						return false;
					}
					return $this->fall_back_to_full( $context, sprintf( 'The backups on %1$s could not be listed: %2$s', $config->label(), $error ) );
				}
				if ( ! $this->catalog()->chain_listed( (array) $parent['chain'], $listing ) ) {
					return $this->fall_back_to_full( $context, sprintf( 'The previous backup, or one it builds on, is no longer complete on %s.', $config->label() ) );
				}
			}

			++$index;
			$context->set( 'parent_checked', $index );
			$context->set( 'parent_check_tries', 0 );
		}

		$context->set( 'step', 'parent_index' );
		return true;
	}

	/**
	 * Step 2: have the parent's file index on this server.
	 *
	 * @param Context $context Context.
	 */
	private function parent_index( Context $context ): bool {
		$parent = (array) $context->get( 'parent' );
		$file   = (string) $parent['index']['file'];
		$local  = Storage::path( 'backups' ) . '/' . $parent['id'] . '/' . $file;

		$downloaded = (array) $context->get( 'parent_download', array() );
		if ( ( 'local' !== $parent['source'] || ! is_file( $local ) ) && ! ( ! empty( $downloaded['done'] ) && is_file( $context->tmp( 'parent-index' ) ) ) ) {
			$local   = $context->tmp( 'parent-index' );
			$manager = $this->plugin->destinations();
			$config  = $manager->get( (string) $parent['source'] );
			$type    = null === $config ? null : $manager->type_of( $config );
			if ( null === $config || null === $type ) {
				return $this->fall_back_to_full( $context, 'The destination with the previous backup is gone.' );
			}

			$context->progress( $this->percent( $context, 'prepare', 1 ), 'parent_index', __( 'Getting the file list of the previous backup', 'symelo-backups-and-migration' ) );
			try {
				$state = Transfer::download( $type, $config, $manager->remote_name( (string) $parent['id'], $file ), $local, (int) $parent['index']['size'], (array) $context->get( 'parent_download', array() ), $context->deadline() );
			} catch ( \Throwable $e ) {
				return $this->fall_back_to_full( $context, 'Downloading the previous backup\'s file index failed: ' . Message::of( $e ) );
			}
			$context->set( 'parent_download', $state );
			if ( empty( $state['done'] ) ) {
				if ( Transfer::retry_at( $state ) > microtime( true ) ) {
					$context->delay_until( Transfer::retry_at( $state ) );
				}
				return false;
			}
		}

		if ( ! empty( $downloaded['done'] ) && is_file( $context->tmp( 'parent-index' ) ) ) {
			$local = $context->tmp( 'parent-index' );
		}

		if ( '' !== $parent['index']['sha256'] && ! hash_equals( strtolower( (string) $parent['index']['sha256'] ), (string) hash_file( 'sha256', $local ) ) ) {
			return $this->fall_back_to_full( $context, 'The previous backup\'s file index is damaged (checksum mismatch).' );
		}

		$password = null;
		try {
			$encrypted = BlockReader::is_encrypted( $local );
			if ( $encrypted ) {
				$password = $this->plugin->settings()->encryption_password();
				$opens    = '' !== $password && BlockReader::check_password( $local, $password );
			}
		} catch ( FormatException $e ) {
			return $this->fall_back_to_full( $context, 'The previous backup\'s file index can\'t be read: ' . Message::of( $e ) );
		}
		if ( $encrypted ) {
			if ( empty( $opens ) ) {
				return $this->fall_back_to_full( $context, 'The previous backup was encrypted with another password.' );
			}
		}

		// Split the parent's index into shards by path, so comparing needs
		// little memory. FileIndex::each() checks the trailer, so a damaged
		// or truncated index means a full backup instead. It reads the
		// whole index at once: start it at the beginning of a slice.
		if ( $context->has_worked() && $context->time_left() < 2 + Fs::size( $local ) / ( 5 * self::MB ) ) {
			return false;
		}
		$count = max( 1, min( 256, (int) ceil( Fs::size( $local ) * 8 / 90 / self::SHARD_FILES ) ) );
		foreach ( (array) glob( $context->tmp( 'parent.*.jsonl' ) ) as $old ) {
			Fs::delete( (string) $old );
		}

		$handles = array();
		try {
			$entries = FileIndex::each(
				$local,
				$password,
				static function ( string $path, int $size, int $mtime, string $backup ) use ( &$handles, $count, $context ) {
					if ( 1 !== preg_match( '//u', $path ) ) {
						return; // Never in a scan (names must be UTF-8), so never compared.
					}
					$shard = self::shard_of( $path, $count );
					if ( ! isset( $handles[ $shard ] ) ) {
						$handles[ $shard ] = Fs::open_append( $context->tmp( 'parent.' . $shard . '.jsonl' ), 0 );
					}
					Fs::write( $handles[ $shard ], Fs::json_line( array( $path, $size, $mtime, $backup ) ) );
				}
			);
		} catch ( FormatException $e ) {
			return $this->fall_back_to_full( $context, 'The previous backup\'s file index can\'t be read: ' . Message::of( $e ) );
		} finally {
			foreach ( $handles as $handle ) {
				Fs::close( $handle );
			}
		}
		$context->worked();
		$context->log( sprintf( 'The previous backup lists %d files.', $entries ) );

		$context->set(
			'shard',
			array(
				'count'       => $count,
				'scan_offset' => 0,
				'todo_size'   => 0,
				'phase'       => 'scan',
			)
		);
		$context->set( 'step', $this->after_database_step( $context, true ) );
		return true;
	}

	/**
	 * Make a full backup instead of an incremental one.
	 *
	 * @param Context $context Context.
	 * @param string  $reason  Why (for the log).
	 */
	private function fall_back_to_full( Context $context, string $reason ): bool {
		$context->log( $reason . ' Making a full backup instead.', 'warning' );
		$context->set( 'parent', null );
		$context->set( 'parent_download', null );
		$context->set( 'shard', null );
		$this->assign_id( $context );
		$context->set( 'step', $this->after_database_step( $context, true ) );
		return true;
	}

	/**
	 * The step after the parent index: database, or files when the database
	 * isn't part of the backup.
	 *
	 * @param Context $context Context.
	 * @param bool    $before  True: the step that starts the data (database or scan).
	 */
	private function after_database_step( Context $context, bool $before ): string {
		$components = (array) $context->option( 'components', array() );
		if ( $before && in_array( 'database', $components, true ) ) {
			return 'database';
		}
		return Catalog::file_components( $components ) ? 'scan' : 'finalize';
	}

	/**
	 * Step 3: dump the database.
	 *
	 * @param Context $context Context.
	 */
	private function database( Context $context ): bool {
		global $wpdb;

		$id       = (string) $context->get( 'backup_id' );
		$dir      = Storage::backup_dir( $id );
		$password = $this->database_password( $context );
		$db       = new WpDb();
		$state    = (array) $context->get( 'db', array() );
		$settings = $this->plugin->settings();

		if ( ! $state ) {
			$tables = Dumper::tables( $db, (string) $wpdb->base_prefix, (string) $settings->get( 'tables' ), (array) $settings->get( 'custom_tables' ) );
			if ( ! $tables ) {
				throw new JobException( esc_html__( 'No database tables were found to back up. Check the "Tables" setting.', 'symelo-backups-and-migration' ) );
			}

			$bytes = 0;
			foreach ( $tables as $table ) {
				$bytes += (int) ( $table['bytes'] ?? 0 );
			}
			$this->check_space( $context, (int) ( $bytes * 0.2 ), (int) ( $bytes * 0.05 ) + 10 * self::MB, __( 'the database backup', 'symelo-backups-and-migration' ) );

			if ( ! Fs::write_json( $context->tmp( 'tables.json' ), $tables ) ) {
				throw new JobException( esc_html__( 'A temporary file could not be written. Check the free disk space.', 'symelo-backups-and-migration' ) );
			}

			$file   = $id . '.database.sql.gz' . ( null !== $password ? '.enc' : '' );
			$writer = BlockWriter::create( $dir . '/' . $file, $password, (int) $settings->get( 'compression' ), $this->kdf( $context, $password ) );
			$state  = array(
				'file'   => $file,
				'writer' => $writer->state(),
				'dumper' => array(),
				'tables' => count( $tables ),
				'bytes'  => $bytes,
			);
			$context->set( 'db', $state );
			$context->checkpoint();
			$context->log( sprintf( 'Dumping %d tables (about %s).', count( $tables ), size_format( $bytes ) ) );
		} else {
			$writer = BlockWriter::resume( $dir . '/' . $state['file'], (array) $state['writer'], $password );
		}

		$tables = Fs::read_json( $context->tmp( 'tables.json' ) );
		if ( ! $tables ) {
			throw new JobException( esc_html__( 'The list of tables to back up was lost. Please start the backup again.', 'symelo-backups-and-migration' ) );
		}

		// The keys and salts WordPress generates when wp-config.php doesn't
		// define them stay out of backups (sites restore or keep their own).
		$dumper = new Dumper(
			$db,
			$writer,
			$tables,
			(string) $wpdb->base_prefix,
			array(
				'omit_rows' => array(
					$wpdb->base_prefix . 'options'  => array( 'option_name', Dumper::SALT_NAMES ),
					$wpdb->base_prefix . 'sitemeta' => array( 'meta_key', Dumper::SALT_NAMES ),
				),
			)
		);
		$dump   = $dumper->run( (array) $state['dumper'], $context->deadline() );
		$context->worked();

		// The dumper's warnings add up in its state; pass on the new ones.
		$warnings = array_values( (array) ( $dump['warnings'] ?? array() ) );
		$total    = count( $warnings );
		for ( $i = (int) ( $state['warned'] ?? 0 ); $i < $total; $i++ ) {
			$context->warn( (string) $warnings[ $i ] );
		}
		$state['warned'] = $total;

		$state['dumper'] = $dump;
		$this->database_progress( $context, $dump, $tables );

		if ( ! empty( $dump['done'] ) ) {
			// The dumper wrote the end marker and finished the file itself.
			$state['writer'] = null;
			$state['done']   = true;
			$state['size']   = Fs::size( $dir . '/' . $state['file'] );
			$context->set( 'db', $state );
			$context->log( sprintf( 'Database dump written (%s).', size_format( $state['size'] ) ) );
			$context->set( 'step', 'verify_db' );
			return true;
		}

		$state['writer'] = isset( $dump['out'] ) && is_array( $dump['out'] ) ? $dump['out'] : $writer->state();
		$context->set( 'db', $state );
		return false;
	}

	/**
	 * Progress label of the database step.
	 *
	 * @param Context                          $context Context.
	 * @param array<string, mixed>             $dump    Dumper state.
	 * @param array<int, array<string, mixed>> $tables  Tables.
	 */
	private function database_progress( Context $context, array $dump, array $tables ): void {
		$table = $dump['table'] ?? '';
		if ( is_int( $table ) || ctype_digit( (string) $table ) ) {
			$index = (int) $table;
			$name  = (string) ( $tables[ $index ]['name'] ?? '' );
		} else {
			$name  = (string) $table;
			$index = 0;
			foreach ( $tables as $position => $info ) {
				if ( ( $info['name'] ?? '' ) === $name ) {
					$index = (int) $position;
					break;
				}
			}
		}

		$done     = (int) ( $dump['rows_done'] ?? 0 );
		$total    = (int) ( $dump['rows_total'] ?? 0 );
		$fraction = count( $tables ) > 0 ? ( $index + ( $total > 0 ? min( 1, $done / $total ) : 0 ) ) / count( $tables ) : 0;
		if ( ! empty( $dump['done'] ) ) {
			$fraction = 1;
		}

		$label = '' !== $name && $total > 0
			/* translators: 1: table name, 2: rows done, 3: rows in the table */
			? sprintf( __( 'Backing up %1$s (%2$s of %3$s rows)', 'symelo-backups-and-migration' ), $name, number_format_i18n( $done ), number_format_i18n( $total ) )
			: __( 'Backing up the database', 'symelo-backups-and-migration' );
		$context->progress( $this->percent( $context, 'database', $fraction ), 'database', $label );
	}

	/**
	 * Step 4: read the dump back (this checks every block) and make sure it
	 * ends with the completion marker.
	 *
	 * @param Context $context Context.
	 */
	private function verify_database( Context $context ): bool {
		$state  = (array) $context->get( 'verify', array() );
		$db     = (array) $context->get( 'db' );
		$path   = Storage::backup_dir( (string) $context->get( 'backup_id' ) ) . '/' . $db['file'];
		$tail   = isset( $state['tail'] ) ? (string) hex2bin( (string) $state['tail'] ) : '';
		$reader = new BlockReader( $path, $this->database_password( $context ), (array) ( $state['position'] ?? array() ) );
		$read   = (int) ( $state['read'] ?? 0 );
		$total  = max( 1, (int) ( $db['size'] ?? 1 ) );

		$context->progress( $this->percent( $context, 'verify_db', 0 ), 'verify_db', __( 'Checking the database backup', 'symelo-backups-and-migration' ) );

		$finished = false;
		while ( ! $context->expired() ) {
			try {
				$chunk = $reader->next();
			} catch ( FormatException $e ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: %s: error message */
							__( 'The database backup could not be read back, so it may be damaged: %s Please try again; if this keeps happening, the disk may be full or failing.', 'symelo-backups-and-migration' ),
							Message::of( $e )
						)
					)
				);
			}
			$context->worked();
			if ( null === $chunk ) {
				$finished = true;
				break;
			}
			$read += strlen( $chunk );
			$tail  = substr( $tail . $chunk, -128 );
		}

		if ( ! $finished ) {
			$context->set(
				'verify',
				array(
					'position' => $reader->position(),
					'tail'     => bin2hex( $tail ),
					'read'     => $read,
				)
			);
			$context->progress( $this->percent( $context, 'verify_db', min( 0.99, $reader->offset() / $total ) ), 'verify_db', __( 'Checking the database backup', 'symelo-backups-and-migration' ) );
			return false;
		}

		$lines = explode( "\n", rtrim( $tail ) );
		if ( '-- symelo:complete' !== trim( (string) end( $lines ) ) ) {
			throw new JobException( esc_html__( 'The database backup is incomplete: its end marker is missing. Please try again; the job log has details.', 'symelo-backups-and-migration' ) );
		}

		$context->set( 'verify', null );
		$context->log( 'Database dump checked: complete and readable.' );
		$context->set( 'step', $this->after_database_step( $context, false ) );
		return true;
	}

	/**
	 * Step 5: list the files.
	 *
	 * @param Context $context Context.
	 */
	private function scan( Context $context ): bool {
		$components = (array) $context->option( 'components', array() );
		$scanner    = Scanner::from_settings( $this->plugin->settings(), Catalog::file_components( $components ), (array) $context->option( 'paths', array() ) );
		$state      = $scanner->run( (array) $context->get( 'scan', array() ), $context->tmp( 'scan.jsonl' ), $context->deadline() );
		$context->worked();

		foreach ( (array) $state['warnings'] as $warning ) {
			$context->warn( (string) $warning );
		}
		$state['warnings'] = array();
		$context->set( 'scan', $state );

		$context->progress(
			$this->percent( $context, 'scan', $state['done'] ? 1 : 0.5 ),
			'scan',
			sprintf(
				/* translators: 1: number of files, 2: size, e.g. "1.2 GB" */
				__( 'Looking for files: %1$s found (%2$s)', 'symelo-backups-and-migration' ),
				number_format_i18n( (int) $state['files'] ),
				size_format( (int) $state['bytes'] )
			)
		);

		if ( empty( $state['done'] ) ) {
			return false;
		}

		$context->log( sprintf( 'Found %1$d files (%2$s) in %3$d folders; %4$d left out by the exclusions.', $state['files'], size_format( (int) $state['bytes'] ), $state['dirs'], $state['skipped'] ) );
		if ( (int) $state['warned'] > Scanner::MAX_WARNINGS ) {
			$context->warn(
				sprintf(
					/* translators: %d: number of warnings */
					__( '%d more files or folders were skipped; the job log has the first ones.', 'symelo-backups-and-migration' ),
					(int) $state['warned'] - Scanner::MAX_WARNINGS
				)
			);
		}

		if ( ! $context->get( 'parent' ) ) {
			$bytes = (int) $state['bytes'];
			$this->check_space( $context, $bytes, (int) ( $bytes * 0.5 ), __( 'the file archives', 'symelo-backups-and-migration' ) );
		}

		$context->set( 'step', $context->get( 'parent' ) ? 'shard' : 'archive' );
		return true;
	}

	/**
	 * Step 6a (incremental): split the scan list into shards by path, like
	 * the parent's index (split in step 2), so each shard can be compared
	 * in memory.
	 *
	 * @param Context $context Context.
	 */
	private function shard( Context $context ): bool {
		$state = (array) $context->get( 'shard', array() );
		$count = max( 1, (int) ( $state['count'] ?? 1 ) );

		$context->progress( $this->percent( $context, 'diff', 0.1 ), 'diff', __( 'Comparing with the previous backup', 'symelo-backups-and-migration' ) );

		$handles = array();
		try {
			// Scan list into shards; empty folders go straight to the archive list.
			$list  = Fs::open_read( $context->tmp( 'scan.jsonl' ), (int) $state['scan_offset'] );
			$todo  = Fs::open_append( $context->tmp( 'todo.jsonl' ), (int) $state['todo_size'] );
			$sizes = (array) ( $state['scan_sizes'] ?? array() );
			try {
				$lines = 0;
				while ( null !== $list ) {
					++$lines;
					if ( 0 === $lines % 500 && $context->should_stop() ) {
						break;
					}
					$line = fgets( $list );
					if ( false === $line || "\n" !== substr( $line, -1 ) ) {
						$state['phase'] = 'done';
						break;
					}
					$state['scan_offset'] += strlen( $line );
					$entry                 = json_decode( $line, true );
					if ( ! is_array( $entry ) || ! isset( $entry['p'] ) ) {
						continue;
					}
					if ( ! empty( $entry['d'] ) ) {
						Fs::write( $todo, $line );
						continue;
					}
					$shard = self::shard_of( (string) $entry['p'], $count );
					if ( ! isset( $handles[ 's' . $shard ] ) ) {
						$handles[ 's' . $shard ] = Fs::open_append( $context->tmp( 'scan.' . $shard . '.jsonl' ), (int) ( $sizes[ $shard ] ?? 0 ) );
					}
					Fs::write( $handles[ 's' . $shard ], $line );
				}
				if ( null === $list ) {
					$state['phase'] = 'done';
				}
			} finally {
				Fs::close( $list );
				fflush( $todo );
				$state['todo_size'] = (int) ftell( $todo );
				Fs::close( $todo );
			}
			foreach ( $handles as $key => $handle ) {
				if ( 's' === $key[0] ) {
					fflush( $handle );
					$sizes[ (int) substr( $key, 1 ) ] = (int) ftell( $handle );
				}
			}
			$state['scan_sizes'] = $sizes;
		} finally {
			foreach ( $handles as $handle ) {
				Fs::close( $handle );
			}
		}

		$context->set( 'shard', $state );
		if ( 'done' !== $state['phase'] ) {
			return false;
		}
		$context->set( 'step', 'diff' );
		return true;
	}

	/**
	 * Step 6b (incremental): compare each shard with the parent: new and
	 * changed files go to the archive list, unchanged ones keep the
	 * parent's version in the index, missing ones are "deleted". Files in
	 * folders the scan couldn't look into (Scanner: "lost") count as
	 * unchanged, with a warning: they may still exist.
	 *
	 * @param Context $context Context.
	 */
	private function diff( Context $context ): bool {
		$shard  = (array) $context->get( 'shard' );
		$scan   = (array) $context->get( 'scan' );
		$lost   = (array) ( $scan['lost'] ?? array() );
		$count  = (int) $shard['count'];
		$state  = (array) $context->get( 'diff', array() );
		$state += array(
			'shard'          => 0,
			'todo_size'      => (int) $shard['todo_size'],
			'unchanged_size' => 0,
			'deleted_size'   => 0,
			'todo_files'     => 0,
			'todo_bytes'     => 0,
			'unchanged'      => 0,
			'deleted'        => 0,
			'kept'           => array(),
		);
		if ( (int) ( $shard['scan_offset'] ?? 0 ) < (int) ( $scan['list_size'] ?? 0 ) ) {
			throw self::list_lost();
		}

		$scanner   = Scanner::from_settings( $this->plugin->settings(), Catalog::file_components( (array) $context->option( 'components', array() ) ), (array) $context->option( 'paths', array() ) );
		$todo      = Fs::open_append( $context->tmp( 'todo.jsonl' ), (int) $state['todo_size'] );
		$unchanged = Fs::open_append( $context->tmp( 'unchanged.jsonl' ), (int) $state['unchanged_size'] );
		$deleted   = Fs::open_append( $context->tmp( 'deleted.jsonl' ), (int) $state['deleted_size'] );

		try {
			for ( $i = (int) $state['shard']; $i < $count; $i++ ) {
				if ( $context->has_worked() && $context->should_stop() ) {
					break;
				}

				// The parent's files of this shard: path => [size, mtime, backup id].
				$parent = array();
				self::each_line(
					$context->tmp( 'parent.' . $i . '.jsonl' ),
					static function ( $entry ) use ( &$parent ) {
						if ( is_array( $entry ) && isset( $entry[0], $entry[3] ) ) {
							$parent[ (string) $entry[0] ] = array( (int) $entry[1], (int) $entry[2], (string) $entry[3] );
						}
					}
				);

				$seen = array();
				self::each_line(
					$context->tmp( 'scan.' . $i . '.jsonl' ),
					static function ( $entry ) use ( &$parent, &$seen, &$state, $todo, $unchanged ) {
						if ( ! is_array( $entry ) || ! isset( $entry['p'] ) ) {
							return;
						}
						$path = (string) $entry['p'];
						if ( isset( $seen[ $path ] ) ) {
							return;
						}
						$seen[ $path ] = true;
						$old           = $parent[ $path ] ?? null;
						unset( $parent[ $path ] );

						if ( ! empty( $entry['x'] ) ) {
							// Exists but can't be read now: keep the version we have.
							if ( null !== $old ) {
								Fs::write( $unchanged, Fs::json_line( self::index_entry( $path, $old[0], $old[1], $old[2] ) ) );
								++$state['unchanged'];
							}
							return;
						}

						$size  = (int) ( $entry['s'] ?? 0 );
						$mtime = (int) ( $entry['m'] ?? 0 );
						if ( null !== $old && $old[0] === $size && $old[1] === $mtime && '' !== $old[2] ) {
							Fs::write( $unchanged, Fs::json_line( self::index_entry( $path, $size, $mtime, $old[2] ) ) );
							++$state['unchanged'];
							return;
						}

						Fs::write(
							$todo,
							Fs::json_line(
								array(
									'p' => $path,
									's' => $size,
									'm' => $mtime,
								)
							)
						);
						++$state['todo_files'];
						$state['todo_bytes'] += $size;
					},
					(int) ( $shard['scan_sizes'][ $i ] ?? 0 )
				);

				// Left over: gone since the parent, unless now excluded or no
				// longer part of the selected components (for example
				// must-use plugins in a chain started when they were counted
				// as Plugins): those are dropped, not recorded as deleted. A
				// restore deletes what is recorded here, so it must be gone.
				foreach ( $parent as $path => $old ) {
					if ( PathGuard::relative( (string) $path ) === (string) $path && $scanner->covers( (string) $path ) && ! $scanner->excluded( (string) $path, false, $old[0], true ) ) {
						$folder = Scanner::lost_folder( $lost, (string) $path );
						if ( null !== $folder ) {
							Fs::write( $unchanged, Fs::json_line( self::index_entry( (string) $path, $old[0], $old[1], $old[2] ) ) );
							++$state['unchanged'];
							$state['kept'][ $folder ] = (int) ( $state['kept'][ $folder ] ?? 0 ) + 1;
							continue;
						}
						if ( file_exists( Fs::root() . '/' . $path ) ) {
							// Still there, but left out now (for example grown over the size limit): keep the version we have.
							Fs::write( $unchanged, Fs::json_line( self::index_entry( (string) $path, $old[0], $old[1], $old[2] ) ) );
							++$state['unchanged'];
							continue;
						}
						Fs::write( $deleted, Fs::json_line( array( (string) $path ) ) );
						++$state['deleted'];
					}
				}
				unset( $parent, $seen );

				fflush( $todo );
				fflush( $unchanged );
				fflush( $deleted );
				$state['todo_size']      = (int) ftell( $todo );
				$state['unchanged_size'] = (int) ftell( $unchanged );
				$state['deleted_size']   = (int) ftell( $deleted );
				$state['shard']          = $i + 1;
				$context->set( 'diff', $state );
				$context->checkpoint();
				$context->worked();
			}
		} finally {
			Fs::close( $todo );
			Fs::close( $unchanged );
			Fs::close( $deleted );
		}

		$context->set( 'diff', $state );
		$context->progress( $this->percent( $context, 'diff', $count > 0 ? $state['shard'] / $count : 1 ), 'diff', __( 'Comparing with the previous backup', 'symelo-backups-and-migration' ) );
		if ( (int) $state['shard'] < $count ) {
			return false;
		}

		foreach ( (array) $state['kept'] as $folder => $files ) {
			$context->warn(
				sprintf(
					/* translators: 1: folder path, 2: number of files */
					__( 'The folder %1$s is missing, empty, a symbolic link or can\'t be read. Its files from the previous backup (%2$s) were kept instead of being recorded as deleted. If you removed them on purpose, make a full backup.', 'symelo-backups-and-migration' ),
					'' !== (string) $folder ? (string) $folder : '/',
					number_format_i18n( (int) $files )
				)
			);
		}
		$context->log( sprintf( 'Compared with %1$s: %2$d new or changed files (%3$s), %4$d unchanged, %5$d deleted.', (string) ( $context->get( 'parent' )['id'] ?? '' ), $state['todo_files'], size_format( (int) $state['todo_bytes'] ), $state['unchanged'], $state['deleted'] ) );
		$this->check_space( $context, (int) $state['todo_bytes'], (int) ( $state['todo_bytes'] * 0.5 ), __( 'the file archives', 'symelo-backups-and-migration' ) );
		$context->set( 'step', 'archive' );
		return true;
	}

	/**
	 * Step 7: write the archive parts.
	 *
	 * @param Context $context Context.
	 */
	private function archive( Context $context ): bool {
		$id       = (string) $context->get( 'backup_id' );
		$dir      = Storage::backup_dir( $id );
		$password = $this->files_password( $context );
		$settings = $this->plugin->settings();
		$split    = max( 10, (int) $settings->get( 'split_size' ) ) * self::MB;
		$level    = (int) $settings->get( 'compression' );
		$root     = Fs::root();
		$source   = $context->tmp( $context->get( 'parent' ) ? 'todo.jsonl' : 'scan.jsonl' );
		$total    = $context->get( 'parent' ) ? (int) ( $context->get( 'diff' )['todo_bytes'] ?? 0 ) : (int) ( $context->get( 'scan' )['bytes'] ?? 0 );

		$state  = (array) $context->get( 'archive', array() );
		$state += array(
			'offset'        => 0,
			'part'          => 0,
			'part_name'     => '',
			'tar'           => null,
			'cur'           => null,
			'part_entries'  => 0,
			'entries'       => 0,
			'bytes'         => 0,
			'parts'         => array(),
			'archived_size' => 0,
			'eof'           => false,
		);

		$writer = null;
		$tar    = null;
		if ( null !== $state['tar'] ) {
			$writer = BlockWriter::resume( $dir . '/' . $state['part_name'], (array) $state['tar']['out'], $password );
			$tar    = TarWriter::resume( $writer, (array) $state['tar'] );
		}

		$list      = Fs::open_read( $source, (int) $state['offset'] );
		$list_size = (int) ( $context->get( 'parent' ) ? ( $context->get( 'diff' )['todo_size'] ?? 0 ) : ( $context->get( 'scan' )['list_size'] ?? 0 ) );
		if ( null === $list ) {
			throw self::list_lost();
		}
		$archived = Fs::open_append( $context->tmp( 'archived.jsonl' ), (int) $state['archived_size'] );

		$kdf        = $this->kdf( $context, $password );
		$open_part  = function () use ( &$writer, &$tar, &$state, $dir, $id, $password, $level, $kdf ) {
			if ( null !== $tar ) {
				return;
			}
			++$state['part'];
			$state['part_name']    = sprintf( '%s.files.%d.tar.gz%s', $id, $state['part'], null !== $password ? '.enc' : '' );
			$state['part_entries'] = 0;
			$writer                = BlockWriter::create( $dir . '/' . $state['part_name'], $password, $level, $kdf );
			$tar                   = new TarWriter( $writer );
		};
		$close_part = function () use ( &$writer, &$tar, &$state, $dir, $context ) {
			if ( null === $tar ) {
				return;
			}
			$tar->close();
			$path = $dir . '/' . $state['part_name'];
			$size = Fs::size( $path );
			if ( $size <= 0 || $size !== (int) $writer->size() ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: %s: file name */
							__( 'The archive part %s wasn\'t written completely. The disk may be full.', 'symelo-backups-and-migration' ),
							$state['part_name']
						)
					)
				);
			}
			$state['parts'][] = array(
				'file'    => $state['part_name'],
				'size'    => $size,
				'entries' => (int) $state['part_entries'],
			);
			$context->log( sprintf( 'Archive part %1$s finished (%2$s, %3$d entries).', $state['part_name'], size_format( $size ), $state['part_entries'] ) );
			foreach ( $tar->take_warnings() as $warning ) {
				$context->warn( $warning );
			}
			$writer       = null;
			$tar          = null;
			$state['tar'] = null;
		};

		try {
			while ( true ) {
				if ( $context->has_worked() && $context->should_stop() ) {
					break;
				}

				// Continue a file that didn't fit in the previous slice.
				if ( null !== $state['cur'] ) {
					$cur    = (array) $state['cur'];
					$offset = $tar->add_file( $root . '/' . $cur['p'], (string) $cur['p'], (int) $cur['o'], $context->deadline() );
					$context->worked();
					if ( null !== $tar->entry_size( (string) $cur['p'] ) ) {
						$state['cur']['o'] = $offset;
						break;
					}
					Fs::write( $archived, Fs::json_line( self::index_entry( (string) $cur['p'], (int) $cur['s'], (int) $cur['m'], $id ) ) );
					++$state['entries'];
					++$state['part_entries'];
					$state['bytes'] += (int) $cur['s'];
					$state['cur']    = null;
					continue;
				}

				if ( $state['eof'] ) {
					break;
				}

				$line = fgets( $list );
				if ( false === $line || "\n" !== substr( $line, -1 ) ) {
					if ( (int) $state['offset'] < $list_size ) {
						throw self::list_lost();
					}
					$state['eof'] = true;
					break;
				}
				$state['offset'] += strlen( $line );
				$entry            = json_decode( $line, true );
				if ( ! is_array( $entry ) || ! isset( $entry['p'] ) || ! empty( $entry['x'] ) ) {
					continue;
				}
				$path = (string) $entry['p'];

				if ( ! empty( $entry['d'] ) ) {
					$open_part();
					$tar->add_directory( $path );
					++$state['part_entries'];
					continue;
				}

				$absolute = $root . '/' . $path;
				clearstatcache( true, $absolute );
				if ( is_link( $absolute ) || ! is_file( $absolute ) ) {
					$context->log( 'Skipped (removed since the scan): ' . $path );
					continue;
				}
				if ( ! is_readable( $absolute ) ) {
					$context->warn(
						sprintf(
							/* translators: %s: file path */
							__( 'Skipped %s: the web server isn\'t allowed to read it.', 'symelo-backups-and-migration' ),
							$path
						)
					);
					continue;
				}

				if ( null !== $tar && $tar->size() >= $split ) {
					$close_part();
				}
				$open_part();

				$mtime   = (int) filemtime( $absolute );
				$entries = $tar->entries();
				try {
					$offset = $tar->add_file( $absolute, $path, 0, $context->deadline() );
				} catch ( FormatException $e ) {
					if ( FormatException::UNSAFE_PATH !== $e->getCode() ) {
						throw $e; // IO: the archive can't be written (unreadable files are only skipped).
					}
					$context->warn(
						sprintf(
							/* translators: 1: file path, 2: error message */
							__( 'Skipped %1$s: %2$s', 'symelo-backups-and-migration' ),
							$path,
							Message::of( $e )
						)
					);
					continue;
				}
				$context->worked();
				if ( $tar->entries() === $entries ) {
					continue; // Skipped by the archive (link or unreadable); its warning follows.
				}

				$recorded = $tar->entry_size( $path );
				if ( null !== $recorded ) {
					$state['cur'] = array(
						'p' => $path,
						's' => $recorded,
						'm' => $mtime,
						'o' => $offset,
					);
					break;
				}
				// Complete: the return value is the size recorded in the header.
				Fs::write( $archived, Fs::json_line( self::index_entry( $path, $offset, $mtime, $id ) ) );
				++$state['entries'];
				++$state['part_entries'];
				$state['bytes'] += $offset;
			}

			if ( $state['eof'] && null === $state['cur'] ) {
				$close_part();
			}
		} finally {
			if ( null !== $tar ) {
				foreach ( $tar->take_warnings() as $warning ) {
					$context->warn( $warning );
				}
				$state['tar'] = $tar->state();
			}
			Fs::close( $list );
			fflush( $archived );
			$state['archived_size'] = (int) ftell( $archived );
			Fs::close( $archived );
			$context->set( 'archive', $state );
		}

		$done = (int) $state['bytes'] + (int) ( $state['cur']['o'] ?? 0 );
		$context->progress(
			$this->percent( $context, 'archive', $total > 0 ? min( 1, $done / $total ) : 1 ),
			'archive',
			sprintf(
				/* translators: 1: number of files, 2: size done, 3: total size */
				__( 'Archiving files: %1$s files, %2$s of %3$s', 'symelo-backups-and-migration' ),
				number_format_i18n( (int) $state['entries'] ),
				size_format( $done ),
				size_format( $total )
			)
		);

		if ( ! $state['eof'] || null !== $state['cur'] || null !== $state['tar'] ) {
			return false;
		}

		$context->log( sprintf( 'Archived %1$d files (%2$s) in %3$d parts.', $state['entries'], size_format( (int) $state['bytes'] ), count( $state['parts'] ) ) );
		$context->set( 'step', 'index' );
		return true;
	}

	/**
	 * Step 8: write the file index.
	 *
	 * @param Context $context Context.
	 */
	private function index( Context $context ): bool {
		$id       = (string) $context->get( 'backup_id' );
		$dir      = Storage::backup_dir( $id );
		$password = $this->files_password( $context );

		$state  = (array) $context->get( 'index', array() );
		$state += array(
			'sources' => $context->get( 'parent' ) ? array( 'unchanged.jsonl', 'archived.jsonl' ) : array( 'archived.jsonl' ),
			'source'  => 0,
			'offset'  => 0,
			'index'   => null,
			'file'    => $id . '.index.gz' . ( null !== $password ? '.enc' : '' ),
		);

		$path = $dir . '/' . $state['file'];
		if ( null === $state['index'] ) {
			$index = FileIndex::writer( BlockWriter::create( $path, $password, (int) $this->plugin->settings()->get( 'compression' ), $this->kdf( $context, $password ) ) );
		} else {
			$index = FileIndex::resume( BlockWriter::resume( $path, (array) $state['index']['out'], $password ), (array) $state['index'] );
		}

		$context->progress( $this->percent( $context, 'index', 0.5 ), 'index', __( 'Writing the file index', 'symelo-backups-and-migration' ) );

		$sources = (array) $state['sources'];
		$count   = count( $sources );
		$sizes   = array(
			'unchanged.jsonl' => (int) ( $context->get( 'diff' )['unchanged_size'] ?? 0 ),
			'archived.jsonl'  => (int) ( $context->get( 'archive' )['archived_size'] ?? 0 ),
		);
		if ( Fs::size( $context->tmp( 'deleted.jsonl' ) ) < (int) ( $context->get( 'diff' )['deleted_size'] ?? 0 ) ) {
			throw self::list_lost(); // finalize() reads it for the manifest.
		}
		while ( (int) $state['source'] < $count ) {
			$source = (string) $sources[ $state['source'] ];
			$handle = Fs::open_read( $context->tmp( $source ), (int) $state['offset'] );
			$lines  = 0;
			if ( null === $handle ) {
				throw self::list_lost();
			}
			while ( true ) {
				++$lines;
				if ( 0 === $lines % 1000 && $context->should_stop() ) {
					// state() flushes the buffered lines, so it matches the offset.
					Fs::close( $handle );
					$state['index'] = $index->state();
					$context->set( 'index', $state );
					return false;
				}
				$line = fgets( $handle );
				if ( false === $line || "\n" !== substr( $line, -1 ) ) {
					break;
				}
				$state['offset'] += strlen( $line );
				$entry            = json_decode( $line, true );
				if ( ! is_array( $entry ) || ! isset( $entry['p'], $entry['s'], $entry['m'], $entry['b'] ) ) {
					continue;
				}
				try {
					$index->add( (string) $entry['p'], (int) $entry['s'], (int) $entry['m'], (string) $entry['b'] );
				} catch ( FormatException $e ) {
					if ( FormatException::UNSAFE_PATH !== $e->getCode() ) {
						throw $e;
					}
					$context->log( 'Left out of the file index: ' . Message::of( $e ), 'warning' );
				}
				$context->worked();
			}
			Fs::close( $handle );
			if ( (int) $state['offset'] < ( $sizes[ $source ] ?? 0 ) ) {
				throw self::list_lost();
			}
			++$state['source'];
			$state['offset'] = 0;
		}

		$index->close();
		$state['index'] = null;
		$state['count'] = $index->count();
		$state['size']  = Fs::size( $path );
		$context->set( 'index', $state );
		$context->log( sprintf( 'File index written (%d files).', $state['count'] ) );
		$context->set( 'step', 'finalize' );
		return true;
	}

	/**
	 * Step 9: checksums and the signed manifest (written last).
	 *
	 * @param Context $context Context.
	 */
	private function finalize( Context $context ): bool {
		$id      = (string) $context->get( 'backup_id' );
		$dir     = Storage::backup_dir( $id );
		$db      = $context->get( 'db' );
		$archive = $context->get( 'archive' );
		$index   = $context->get( 'index' );
		$hashes  = (array) $context->get( 'hashes', array() );

		$files = array();
		if ( is_array( $db ) ) {
			$files[] = (string) $db['file'];
		}
		if ( is_array( $archive ) ) {
			foreach ( (array) $archive['parts'] as $part ) {
				$files[] = (string) $part['file'];
			}
		}
		if ( is_array( $index ) ) {
			$files[] = (string) $index['file'];
		}

		foreach ( $files as $number => $file ) {
			if ( isset( $hashes[ $file ] ) ) {
				continue;
			}
			$path = $dir . '/' . $file;
			if ( ! is_file( $path ) ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: %s: file name */
							__( 'The backup file %s disappeared before the backup was finished.', 'symelo-backups-and-migration' ),
							$file
						)
					)
				);
			}
			// Hash big files at the start of a slice, so they get the whole budget.
			$size = Fs::size( $path );
			if ( $context->has_worked() && $context->time_left() < 1 + $size / ( 150 * self::MB ) ) {
				return false;
			}
			$context->progress(
				$this->percent( $context, 'finalize', count( $files ) > 0 ? $number / count( $files ) : 1 ),
				'finalize',
				__( 'Calculating checksums', 'symelo-backups-and-migration' )
			);
			$hashes[ $file ] = (string) hash_file( 'sha256', $path );
			$context->set( 'hashes', $hashes );
			$context->worked();
		}

		$manifest = (array) $context->get( 'manifest' );
		if ( is_array( $db ) ) {
			$tables = array();
			foreach ( Fs::read_json( $context->tmp( 'tables.json' ) ) as $table ) {
				if ( '' === (string) ( $table['name'] ?? '' ) ) {
					continue;
				}
				$tables[] = array(
					'name' => (string) ( $table['name'] ?? '' ),
					'rows' => (int) ( $table['rows'] ?? 0 ),
				);
			}
			$manifest['database'] = array(
				'file'      => (string) $db['file'],
				'size'      => Fs::size( $dir . '/' . $db['file'] ),
				'sha256'    => $hashes[ $db['file'] ],
				'tables'    => $tables,
				'encrypted' => null !== $this->database_password( $context ),
			);
		}

		if ( is_array( $archive ) && is_array( $index ) ) {
			$parts = array();
			foreach ( (array) $archive['parts'] as $part ) {
				$parts[] = array(
					'file'    => (string) $part['file'],
					'size'    => Fs::size( $dir . '/' . $part['file'] ),
					'sha256'  => $hashes[ $part['file'] ],
					'entries' => (int) $part['entries'],
				);
			}
			$deleted = array();
			self::each_line(
				$context->tmp( 'deleted.jsonl' ),
				static function ( $entry ) use ( &$deleted ) {
					if ( is_array( $entry ) && isset( $entry[0] ) ) {
						$deleted[] = (string) $entry[0];
					}
				}
			);
			$manifest['files'] = array(
				'parts'     => $parts,
				'index'     => array(
					'file'   => (string) $index['file'],
					'size'   => Fs::size( $dir . '/' . $index['file'] ),
					'sha256' => $hashes[ $index['file'] ],
				),
				'count'     => (int) $archive['entries'],
				'bytes'     => (int) $archive['bytes'],
				'deleted'   => $deleted,
				'wp_config' => false,
			);
			unset( $deleted );

			// What a restore must not mistake for a plugin or theme installed later.
			$present = array();
			if ( ! $context->option( 'paths', array() ) ) {
				foreach ( array_intersect( array( 'plugins', 'themes' ), (array) $manifest['components'] ) as $component ) {
					$installed = Scanner::installed( $component );
					if ( null !== $installed ) {
						$present[ $component ] = $installed;
					}
				}
			}
			if ( $present ) {
				$manifest['files']['present'] = $present;
			}
		}

		if ( null === $manifest['database'] && null === $manifest['files'] ) {
			throw new JobException( esc_html__( 'Nothing was backed up. Check the selected components and exclusions.', 'symelo-backups-and-migration' ) );
		}

		$manifest['signature'] = Manifest::sign( $manifest, $this->plugin->settings()->signing_key() );
		try {
			$manifest = Manifest::validate( $manifest );
		} catch ( FormatException $e ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: %s: error message */
						__( 'The backup description (manifest) is invalid: %s', 'symelo-backups-and-migration' ),
						Message::of( $e )
					)
				)
			);
		}

		// Migration packages: the package key's bcrypt hash (MigrationService::key_hash()).
		// When the package key also encrypts the package, it is kept
		// (encrypted) for restoring the package here and for its migration links.
		$key_hash  = (string) $context->option( 'installer_key_hash', '' );
		$installer = array(
			'key_hash' => $key_hash,
			'created'  => time(),
		);
		if ( self::KEY_PASSWORD === $context->option( 'password_source', '' ) ) {
			$installer['key_enc'] = (string) $context->option( 'installer_key_enc', '' );
		}
		if ( '' !== $key_hash && ! Fs::write_json( $dir . '/installer.json', $installer ) ) {
			throw new JobException( esc_html__( 'The package key could not be saved.', 'symelo-backups-and-migration' ) );
		}

		// The manifest is written last: its presence means "complete".
		$tmp = $dir . '/manifest.json.tmp';
		Manifest::write( $tmp, $manifest );
		if ( ! Fs::rename( $tmp, $dir . '/manifest.json' ) ) {
			Fs::delete( $tmp );
			throw new JobException( esc_html__( 'The backup could not be finished: manifest.json could not be saved.', 'symelo-backups-and-migration' ) );
		}
		$this->catalog()->invalidate();

		$result = array(
			'backup_id' => $id,
			'type'      => $manifest['type'],
			'size'      => Catalog::size_of( $manifest ),
			'files'     => (int) ( $manifest['files']['count'] ?? 0 ),
			'parent'    => $manifest['parent'],
		);
		if ( 'migration' === $manifest['type'] ) {
			// The link is a password for the package: stored encrypted, shown through JobManager::present().
			$link                         = ( new Pull( $this->plugin ) )->create( $id );
			$result['migration_link_enc'] = Crypto::encrypt( $link['link'] );
			$result['link_expires']       = $link['expires'];
			if ( '' !== (string) $context->option( 'installer_key_enc', '' ) ) {
				$result['installer_key_enc'] = (string) $context->option( 'installer_key_enc' );
			}
		}
		$context->result( $result );
		$context->log( sprintf( 'Backup %1$s is complete (%2$s).', $id, size_format( $result['size'] ) ) );

		$context->set( 'step', $context->option( 'destinations' ) ? 'upload' : 'retention' );
		return true;
	}

	/**
	 * Step 10: copy the backup to each destination, manifest last.
	 *
	 * @param Context $context Context.
	 */
	private function upload( Context $context ): bool {
		$id           = (string) $context->get( 'backup_id' );
		$dir          = Storage::backup_dir( $id );
		$destinations = array_values( (array) $context->option( 'destinations', array() ) );
		$manifest     = Catalog::read_manifest( $dir . '/manifest.json' );
		if ( null === $manifest ) {
			throw new JobException( esc_html__( 'The finished backup can\'t be read anymore, so it wasn\'t uploaded.', 'symelo-backups-and-migration' ) );
		}
		$files   = array_merge( Catalog::files_of( $manifest ), array( 'manifest.json' ) );
		$manager = $this->plugin->destinations();

		$state  = (array) $context->get( 'upload', array() );
		$state += array(
			'dest'     => 0,
			'file'     => 0,
			'transfer' => array(),
			'uploaded' => array(),
			'results'  => (array) $context->option( 'failed_destinations', array() ),
		);

		$targets = count( $destinations );
		while ( (int) $state['dest'] < $targets ) {
			$destination = (string) $destinations[ $state['dest'] ];
			$config      = $manager->get( $destination );
			$type        = null === $config ? null : $manager->type_of( $config );

			if ( null === $config || null === $type || ! $config->enabled() || ! $type->is_available() ) {
				$label = null === $config ? $destination : $config->label();
				$this->upload_failed( $context, $state, $destination, $label, __( 'The destination isn\'t available anymore.', 'symelo-backups-and-migration' ) );
				continue;
			}

			try {
				$file_count = count( $files );
				while ( (int) $state['file'] < $file_count ) {
					if ( $context->has_worked() && $context->should_stop() ) {
						$context->set( 'upload', $state );
						return false;
					}
					$file = (string) $files[ $state['file'] ];
					$context->progress(
						$this->percent( $context, 'upload', ( $state['dest'] + $state['file'] / count( $files ) ) / count( $destinations ) ),
						'upload',
						sprintf(
							/* translators: 1: file name, 2: destination name */
							__( 'Uploading %1$s to %2$s', 'symelo-backups-and-migration' ),
							$file,
							$config->label()
						)
					);

					$transfer = Transfer::upload( $type, $config, $dir . '/' . $file, $manager->remote_name( $id, $file ), (array) $state['transfer'], $context->deadline() );
					$context->worked();
					if ( empty( $transfer['done'] ) ) {
						$state['transfer'] = $transfer;
						$retry             = Transfer::retry_at( $transfer );
						if ( $retry > microtime( true ) ) {
							// A temporary failure: try again later, without spinning.
							$context->log( sprintf( 'Upload to %1$s will be retried: %2$s', $config->label(), Transfer::last_error( $transfer ) ), 'warning' );
							$context->delay_until( $retry );
							$context->set( 'upload', $state );
							return false;
						}
						continue;
					}
					$state['uploaded'][ $destination ][] = $file;
					$state['transfer']                   = array();
					++$state['file'];
					$context->set( 'upload', $state );
				}
			} catch ( \Throwable $e ) {
				if ( isset( $files[ $state['file'] ] ) ) {
					Transfer::abort_upload( $type, $config, $manager->remote_name( $id, (string) $files[ $state['file'] ] ), (array) $state['transfer'] );
				}
				$uploaded = (array) ( $state['uploaded'][ $destination ] ?? array() );
				$this->upload_failed( $context, $state, $destination, $config->label(), Message::of( $e ) );
				$this->remove_partial_upload( $context, $type, $config, $id, $uploaded, $manifest );
				continue;
			}

			$sizes = array();
			foreach ( $files as $file ) {
				$sizes[ $file ] = Fs::size( $dir . '/' . $file );
			}
			$this->catalog()->set_remote_backup(
				$destination,
				$id,
				array(
					'complete' => true,
					'files'    => $sizes,
					'manifest' => Catalog::slim( $manifest ),
					'foreign'  => false,
					'site_key' => $manager->site_key(),
				)
			);
			$state['results'][ $destination ] = array(
				'ok'    => true,
				'label' => $config->label(),
				'error' => '',
			);
			$context->log( sprintf( 'Uploaded to %s.', $config->label() ) );
			++$state['dest'];
			$state['file']     = 0;
			$state['transfer'] = array();
			$context->set( 'upload', $state );
			$context->checkpoint();
		}

		$context->result( array( 'destinations' => $state['results'] ) );
		$context->set( 'step', 'retention' );
		return true;
	}

	/**
	 * Record a failed destination and move on to the next one.
	 *
	 * @param Context              $context     Context.
	 * @param array<string, mixed> $state       Upload state.
	 * @param string               $destination Destination ID.
	 * @param string               $label       Destination name.
	 * @param string               $error       Error.
	 */
	private function upload_failed( Context $context, array &$state, string $destination, string $label, string $error ): void {
		$state['results'][ $destination ] = array(
			'ok'    => false,
			'label' => $label,
			'error' => $error,
		);
		$context->warn(
			sprintf(
				/* translators: 1: destination name, 2: error message */
				__( 'Uploading to %1$s failed: %2$s The backup is still kept on this server.', 'symelo-backups-and-migration' ),
				$label,
				rtrim( $error, '.' ) . '.'
			)
		);
		++$state['dest'];
		$state['file']     = 0;
		$state['transfer'] = array();
		$context->set( 'upload', $state );
		$context->result( array( 'destinations' => $state['results'] ) );
		$context->checkpoint();
	}

	/**
	 * Remove the files of a failed or cancelled upload from the destination.
	 * What can't be removed now is recorded, so the daily retention does it.
	 *
	 * @param Context                                          $context  Context.
	 * @param \Symelo\Backups\Destinations\DestinationInterface $type     Type.
	 * @param \Symelo\Backups\Destinations\DestinationConfig    $config   Destination.
	 * @param string                                           $id       Backup ID.
	 * @param string[]                                         $files    Uploaded files.
	 * @param array<string, mixed>                             $manifest Manifest.
	 */
	private function remove_partial_upload( Context $context, $type, $config, string $id, array $files, array $manifest ): void {
		if ( ! $files || empty( $type->capabilities()['delete'] ) ) {
			return;
		}
		$left = array();
		foreach ( $files as $file ) {
			$file = (string) $file;
			if ( $left || $context->time_left() < 2 ) {
				$left[ $file ] = 0;
				continue;
			}
			try {
				$result = $type->delete( $config, $this->plugin->destinations()->remote_name( $id, $file ) );
			} catch ( \Throwable $e ) {
				$result = new \WP_Error( 'symelo_backups_delete', Message::of( $e ) );
			}
			if ( is_wp_error( $result ) ) {
				$left[ $file ] = 0;
				$context->log( 'Could not remove a partial upload: ' . $result->get_error_message(), 'warning' );
			}
		}
		if ( $left ) {
			$context->log( sprintf( '%1$d uploaded files are still on %2$s; the daily cleanup removes them.', count( $left ), $config->label() ), 'warning' );
			$this->catalog()->mark_undeleted( $config->id(), $id, $left, Catalog::slim( $manifest ), false );
		}
	}

	/**
	 * Step 11: remove old backups per the retention rules.
	 *
	 * @param Context $context Context.
	 */
	private function retention( Context $context ): bool {
		$state = $context->get( 'retention' );
		if ( ! is_array( $state ) ) {
			$trigger = (string) $context->option( 'trigger', 'manual' );
			if ( 'pre-update' === $trigger ) {
				$scopes = array( 'pre-update' );
			} elseif ( 0 === strpos( $trigger, 'schedule:' ) ) {
				$scopes = array( 'local', $trigger );
			} else {
				$scopes = array( 'local' );
			}

			$this->catalog()->invalidate();
			$items = array();
			try {
				$items = ( new Retention( $this->plugin, $this->catalog() ) )->plan( $scopes );
			} catch ( \Exception $e ) {
				$context->warn(
					sprintf(
						/* translators: %s: error message */
						__( 'Old backups could not be cleaned up: %s', 'symelo-backups-and-migration' ),
						Message::of( $e )
					)
				);
			}
			// Never the backup just made, or an earlier one of the same update run.
			$id    = (string) $context->get( 'backup_id' );
			$run   = (string) $context->option( 'update_run', '' );
			$local = $this->catalog()->local();
			$items = array_values(
				array_filter(
					$items,
					static function ( $item ) use ( $id, $run, $local ) {
						return $item['id'] !== $id && ( '' === $run || ( $local[ $item['id'] ]['update_run'] ?? '' ) !== $run );
					}
				)
			);
			$state = array(
				'items'   => $items,
				'deleter' => array(),
			);
			if ( $items ) {
				$context->log( sprintf( 'Retention: removing %d old backup copies.', count( $items ) ) );
			}
		}

		if ( $state['items'] ) {
			$context->progress( $this->percent( $context, 'retention', 0.5 ), 'retention', __( 'Removing old backups', 'symelo-backups-and-migration' ) );
			try {
				$state['deleter'] = ( new Deleter( $this->plugin, $this->catalog() ) )->run( $context, (array) $state['items'], (array) $state['deleter'] );
			} catch ( \Exception $e ) {
				$context->warn(
					sprintf(
						/* translators: %s: error message */
						__( 'Old backups could not be cleaned up: %s', 'symelo-backups-and-migration' ),
						Message::of( $e )
					)
				);
				$state['deleter']['done'] = true;
			}
			if ( empty( $state['deleter']['done'] ) ) {
				$context->set( 'retention', $state );
				return false;
			}
			$context->result( array( 'removed_old' => (int) ( $state['deleter']['deleted'] ?? 0 ) ) );
		}

		$context->set( 'retention', array( 'items' => array() ) );
		$context->set( 'step', 'done' );
		$context->progress( 100, 'done', __( 'Backup complete', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Fail early when the disk is clearly too full, warn when it's tight.
	 *
	 * @param Context $context Context.
	 * @param int     $likely  Bytes the step will probably need.
	 * @param int     $minimum Bytes it needs at the very least.
	 * @param string  $what    What is being written, for the message.
	 * @throws JobException When there is clearly not enough space.
	 */
	private function check_space( Context $context, int $likely, int $minimum, string $what ): void {
		$free = Storage::free_space();
		if ( null === $free ) {
			return;
		}
		if ( $free < $minimum ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: 1: what is being written, 2: size needed, 3: free space */
						__( 'There isn\'t enough free disk space for %1$s: at least %2$s is needed and only %3$s is free. Free up space or remove old backups, then try again.', 'symelo-backups-and-migration' ),
						$what,
						size_format( $minimum ),
						size_format( $free )
					)
				)
			);
		}
		if ( $free < $likely ) {
			$context->warn(
				sprintf(
					/* translators: 1: what is being written, 2: size likely needed, 3: free space */
					__( 'Disk space is tight: %1$s may need up to %2$s and %3$s is free. The backup continues, but it may fail if the disk fills up.', 'symelo-backups-and-migration' ),
					$what,
					size_format( $likely ),
					size_format( $free )
				)
			);
		}
	}

	/**
	 * The encryption password of this backup (null when not encrypted).
	 * Fails when it changed since the backup started.
	 *
	 * @param Context $context Context.
	 * @throws JobException When the password was removed or changed.
	 */
	private function password( Context $context ): ?string {
		if ( 'off' === (string) $context->option( 'encryption', 'off' ) ) {
			return null;
		}
		if ( self::KEY_PASSWORD === $context->option( 'password_source', '' ) ) {
			$key = Crypto::decrypt( (string) $context->option( 'installer_key_enc', '' ) );
			if ( null === $key || '' === $key ) {
				throw new JobException( esc_html__( 'The package key of this migration package can\'t be read anymore (the site\'s security keys changed). Create the package again.', 'symelo-backups-and-migration' ) );
			}
			return $key;
		}
		$settings = $this->plugin->settings();
		$password = $settings->encryption_password();
		if ( '' === $password ) {
			throw new JobException( esc_html__( 'The encryption password was removed while the backup was running. Set it again and start the backup again.', 'symelo-backups-and-migration' ) );
		}

		$fingerprint = hash_hmac( 'sha256', $password, $settings->signing_key() );
		$saved       = (string) $context->get( 'password_check', '' );
		if ( '' === $saved ) {
			$context->set( 'password_check', $fingerprint );
		} elseif ( ! hash_equals( $saved, $fingerprint ) ) {
			throw new JobException( esc_html__( 'The encryption password changed while the backup was running. Please start the backup again.', 'symelo-backups-and-migration' ) );
		}
		return $password;
	}

	/**
	 * Password for the database file.
	 *
	 * @param Context $context Context.
	 */
	private function database_password( Context $context ): ?string {
		return in_array( $context->option( 'encryption', 'off' ), array( 'database', 'all' ), true ) ? $this->password( $context ) : null;
	}

	/**
	 * Password for the archives and the index.
	 *
	 * @param Context $context Context.
	 */
	private function files_password( Context $context ): ?string {
		return 'all' === $context->option( 'encryption', 'off' ) ? $this->password( $context ) : null;
	}

	/**
	 * Key derivation parameters shared by the backup's encrypted files.
	 *
	 * @param Context     $context  Context.
	 * @param string|null $password Password (null: not encrypted).
	 * @return array<string, mixed>
	 */
	private function kdf( Context $context, ?string $password ): array {
		return null === $password ? array() : (array) $context->get( 'kdf', array() );
	}

	/**
	 * Overall progress from a step's own progress.
	 *
	 * @param Context $context  Context.
	 * @param string  $step     Step.
	 * @param float   $fraction 0-1 within the step.
	 */
	private function percent( Context $context, string $step, float $fraction ): float {
		$components = (array) $context->option( 'components', array() );
		$database   = in_array( 'database', $components, true );
		$files      = (bool) Catalog::file_components( $components );
		$upload     = (bool) $context->option( 'destinations' );

		$weights = array(
			'prepare'   => 1,
			'database'  => $database ? ( $files ? 25 : 70 ) : 0,
			'verify_db' => $database ? 4 : 0,
			'scan'      => $files ? 4 : 0,
			'diff'      => $files && $context->get( 'parent' ) ? 3 : 0,
			'archive'   => $files ? 45 : 0,
			'index'     => $files ? 2 : 0,
			'finalize'  => 2,
			'upload'    => $upload ? 30 : 0,
			'retention' => 1,
		);

		$total  = array_sum( $weights );
		$before = 0;
		foreach ( $weights as $name => $weight ) {
			if ( $name === $step ) {
				break;
			}
			$before += $weight;
		}
		return $total > 0 ? 100 * ( $before + ( $weights[ $step ] ?? 0 ) * max( 0, min( 1, $fraction ) ) ) / $total : 0;
	}

	/**
	 * Shard of a path.
	 *
	 * @param string $path  Path.
	 * @param int    $count Number of shards.
	 */
	private static function shard_of( string $path, int $count ): int {
		if ( $count <= 1 ) {
			return 0;
		}
		$hash = md5( $path, true );
		return ( ( ord( $hash[0] ) << 16 ) | ( ord( $hash[1] ) << 8 ) | ord( $hash[2] ) ) % $count;
	}

	/**
	 * One index entry (section 6.5 of the architecture document).
	 *
	 * @param string $path      Path.
	 * @param int    $size      Size.
	 * @param int    $mtime     Modification time.
	 * @param string $backup_id Backup holding this version.
	 * @return array<string, mixed>
	 */
	private static function index_entry( string $path, int $size, int $mtime, string $backup_id ): array {
		return array(
			'p' => $path,
			's' => $size,
			'm' => $mtime,
			'b' => $backup_id,
		);
	}

	/**
	 * The error for a temporary list that was deleted or cut off: going on
	 * without its files would make an incomplete backup that looks complete.
	 */
	private static function list_lost(): JobException {
		return new JobException( esc_html__( 'The list of files to back up was lost or cut off while the backup was running. Please start the backup again.', 'symelo-backups-and-migration' ) );
	}

	/**
	 * Call $callback with each decoded JSON line of a file.
	 *
	 * @param string   $path     File; a shard without entries has none.
	 * @param callable $callback Receives the decoded line (or null when invalid).
	 * @param int      $size     Bytes the file must have at least (0: not known).
	 * @throws JobException When the file is shorter or missing.
	 */
	private static function each_line( string $path, callable $callback, int $size = 0 ): void {
		if ( Fs::size( $path ) < $size ) {
			throw self::list_lost();
		}
		$handle = Fs::open_read( $path );
		if ( null === $handle ) {
			return;
		}
		try {
			while ( true ) {
				$line = fgets( $handle );
				if ( false === $line ) {
					break;
				}
				if ( "\n" !== substr( $line, -1 ) ) {
					break; // Cut off by an interruption.
				}
				$callback( json_decode( $line, true ) );
			}
		} finally {
			Fs::close( $handle );
		}
	}

	/**
	 * The catalog.
	 */
	private function catalog(): Catalog {
		if ( null === $this->catalog ) {
			$this->catalog = new Catalog( $this->plugin );
		}
		$this->catalog->invalidate();
		return $this->catalog;
	}
}
