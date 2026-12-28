<?php
/**
 * Small rendering helpers. Everything is escaped on output.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Destinations\DestinationConfig;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI helpers shared by every tab.
 */
final class Ui {

	/**
	 * Monograms for destination types without a logo in assets/logos:
	 * type => [background, text colour, initials].
	 */
	const BRANDS = array(
		'gdrive'   => array( '#1a73e8', '#ffffff', 'GD' ),
		'dropbox'  => array( '#0061ff', '#ffffff', 'Db' ),
		'onedrive' => array( '#0078d4', '#ffffff', 'OD' ),
		's3'       => array( '#232f3e', '#ff9900', 'S3' ),
		'r2'       => array( '#f38020', '#ffffff', 'R2' ),
		'b2'       => array( '#e21e29', '#ffffff', 'B2' ),
		'azure'    => array( '#0078d4', '#ffffff', 'Az' ),
	);

	/**
	 * URL of our screen.
	 *
	 * @param array<string, mixed> $args Query args.
	 */
	public static function url( array $args = array() ): string {
		$base = is_multisite() ? get_admin_url( get_main_site_id(), 'admin.php' ) : admin_url( 'admin.php' );
		return add_query_arg( array_merge( array( 'page' => Admin::PAGE ), $args ), $base );
	}

	/**
	 * Header.
	 */
	public static function header(): void {
		?>
		<h1 class="symelo-brand">
			<span class="symelo-logo" aria-hidden="true">S</span>
			<span class="symelo-brand__name"><?php esc_html_e( 'Symelo Backups and Migration', 'symelo-backups-and-migration' ); ?></span>
			<span class="symelo-brand__version"><?php echo esc_html( SYMELO_BACKUPS_VERSION ); ?></span>
		</h1>
		<hr class="wp-header-end">
		<?php
		Notices::render_flash();
	}

	/**
	 * Tabs: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function tab_labels(): array {
		return array(
			'backups'      => __( 'Backups', 'symelo-backups-and-migration' ),
			'schedules'    => __( 'Schedules', 'symelo-backups-and-migration' ),
			'destinations' => __( 'Destinations', 'symelo-backups-and-migration' ),
			'migration'    => __( 'Migration', 'symelo-backups-and-migration' ),
			'recovery'     => __( 'Recovery', 'symelo-backups-and-migration' ),
			'settings'     => __( 'Settings', 'symelo-backups-and-migration' ),
			'guide'        => __( 'Guide', 'symelo-backups-and-migration' ),
			'support'      => __( 'Support', 'symelo-backups-and-migration' ),
		);
	}

	/**
	 * Tab bar. Tabs switch in the browser; without JavaScript the links
	 * reload the page.
	 *
	 * @param string $active Active tab.
	 */
	public static function tabs( string $active ): void {
		echo '<nav class="nav-tab-wrapper symelo-tabs" aria-label="' . esc_attr__( 'Symelo Backups and Migration', 'symelo-backups-and-migration' ) . '">';
		foreach ( self::tab_labels() as $slug => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s" data-tab="%3$s"%4$s>%5$s</a>',
				esc_url( self::url( array( 'tab' => $slug ) ) ),
				( $slug === $active ? ' nav-tab-active' : '' ) . ( 'support' === $slug ? ' symelo-tab-support' : '' ) . ( 'guide' === $slug ? ' symelo-tab-guide' : '' ),
				esc_attr( $slug ),
				$slug === $active ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Opening tag of a form that posts to admin-post.php, with the action
	 * and its nonce. Close it with </form>.
	 *
	 * @param string $action  Action without the "symelo_backups_" prefix.
	 * @param string $classes CSS classes.
	 * @param string $confirm Question asked before submitting ('' for none).
	 */
	public static function form( string $action, string $classes = '', string $confirm = '' ): void {
		printf(
			'<form method="post" action="%1$s"%2$s%3$s>',
			esc_url( admin_url( 'admin-post.php' ) ),
			'' !== $classes ? ' class="' . esc_attr( $classes ) . '"' : '',
			'' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : ''
		);
		self::form_action( $action );
	}

	/**
	 * Hidden inputs that make a form post to admin-post.php. The nonce field
	 * has no id, so many forms can share a page.
	 *
	 * @param string $action Action without the "symelo_backups_" prefix.
	 */
	public static function form_action( string $action ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( 'symelo_backups_' . $action ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'symelo_backups_' . $action ) ) . '">';
	}

	/**
	 * Hidden input.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 */
	public static function hidden( string $name, string $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * Status badge.
	 *
	 * @param string $status ok, warn, bad, info, muted.
	 * @param string $label  Text.
	 */
	public static function badge( string $status, string $label ): string {
		return '<span class="symelo-badge symelo-badge--' . esc_attr( sanitize_key( $status ) ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * The HTML that badge(), backup_type_badge(), JobView::status_badge()
	 * and JobView::log_link() return, for wp_kses() where they are printed.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'span' => array( 'class' => true ),
			'a'    => array(
				'href'     => true,
				'data-log' => true,
			),
		);
	}

	/**
	 * Human-readable size.
	 *
	 * @param int|float $bytes Bytes.
	 */
	public static function bytes( $bytes ): string {
		$bytes = (float) $bytes;
		return $bytes > 0 ? (string) size_format( $bytes, $bytes >= MB_IN_BYTES ? 1 : 0 ) : '0 B';
	}

	/**
	 * Date and time in the site's timezone.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function time( int $timestamp ): string {
		return $timestamp > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) : '—';
	}

	/**
	 * "3 hours ago" / "in 3 hours".
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function relative( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return '';
		}
		$diff = human_time_diff( $timestamp, time() );
		/* translators: %s: time span, e.g. "3 hours" */
		return $timestamp <= time() ? sprintf( __( '%s ago', 'symelo-backups-and-migration' ), $diff ) : sprintf( __( 'in %s', 'symelo-backups-and-migration' ), $diff );
	}

	/**
	 * An ID from a request or a stored value: letters, digits, dashes and
	 * underscores only. Backup, job, schedule and destination IDs all fit.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function id( $value ): string {
		return is_scalar( $value ) ? substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value ), 0, 100 ) : '';
	}

	/**
	 * An ID from the query string (navigation only, no state changes).
	 *
	 * @param string $key Query key.
	 */
	public static function query( string $key ): string {
		return isset( $_GET[ $key ] ) ? self::id( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
	}

	/**
	 * A labelled checkbox (a hidden 0 is sent when unchecked).
	 *
	 * @param string $name     Field name.
	 * @param bool   $checked  Checked.
	 * @param string $label    Label.
	 * @param string $help     Help text under it.
	 * @param bool   $disabled Disabled.
	 * @param string $why      Why it is disabled.
	 */
	public static function checkbox( string $name, bool $checked, string $label, string $help = '', bool $disabled = false, string $why = '' ): void {
		$id = 'symelo-' . sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) );
		?>
		<div class="symelo-check<?php echo $disabled ? ' is-disabled' : ''; ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0">
			<label for="<?php echo esc_attr( $id ); ?>">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $checked ); ?> <?php disabled( $disabled ); ?>>
				<span><?php echo esc_html( $label ); ?></span>
			</label>
			<?php if ( '' !== $help ) : ?>
				<p class="description"><?php echo esc_html( $help ); ?></p>
			<?php endif; ?>
			<?php if ( $disabled && '' !== $why ) : ?>
				<p class="symelo-unsupported"><?php echo esc_html( $why ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A read-only value with a Copy button.
	 *
	 * @param string $id    Input ID.
	 * @param string $value Value.
	 * @param string $label Label ('' for none).
	 */
	public static function copy_field( string $id, string $value, string $label = '' ): void {
		?>
		<div class="symelo-copy-field">
			<?php if ( '' !== $label ) : ?>
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<?php endif; ?>
			<div class="symelo-copy">
				<input type="text" readonly class="large-text code" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>" spellcheck="false">
				<button type="button" class="button" data-copy="#<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Copy', 'symelo-backups-and-migration' ); ?></button>
			</div>
		</div>
		<?php
	}

	/**
	 * What a backup can contain: component => [label, description].
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function components(): array {
		return array(
			'database' => array( __( 'Database', 'symelo-backups-and-migration' ), __( 'Posts, pages, comments, users, orders and settings.', 'symelo-backups-and-migration' ) ),
			'plugins'  => array( __( 'Plugins', 'symelo-backups-and-migration' ), __( 'Everything in wp-content/plugins.', 'symelo-backups-and-migration' ) ),
			'themes'   => array( __( 'Themes', 'symelo-backups-and-migration' ), __( 'Everything in wp-content/themes.', 'symelo-backups-and-migration' ) ),
			'uploads'  => array( __( 'Media uploads', 'symelo-backups-and-migration' ), __( 'Images and files in wp-content/uploads.', 'symelo-backups-and-migration' ) ),
			'others'   => array( __( 'Other content', 'symelo-backups-and-migration' ), __( 'The rest of wp-content, like must-use plugins and translations.', 'symelo-backups-and-migration' ) ),
			'core'     => array( __( 'WordPress core', 'symelo-backups-and-migration' ), __( 'wp-admin, wp-includes and the files in the main folder. Usually not needed: WordPress can be reinstalled any time.', 'symelo-backups-and-migration' ) ),
		);
	}

	/**
	 * Short label of a component.
	 *
	 * @param string $component Component.
	 */
	public static function component_label( string $component ): string {
		$all = self::components();
		return isset( $all[ $component ] ) ? $all[ $component ][0] : $component;
	}

	/**
	 * Component checkboxes (name[] = component).
	 *
	 * @param string   $name      Field name without [].
	 * @param string[] $checked   Checked components.
	 * @param string[] $available Components to offer (all when empty).
	 * @param bool     $help      Show the descriptions.
	 */
	public static function component_checkboxes( string $name, array $checked, array $available = array(), bool $help = true ): void {
		echo '<div class="symelo-choices">';
		foreach ( self::components() as $component => $text ) {
			if ( $available && ! in_array( $component, $available, true ) ) {
				continue;
			}
			printf(
				'<label class="symelo-choice"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s><span><strong>%4$s</strong>%5$s</span></label>',
				esc_attr( $name ),
				esc_attr( $component ),
				checked( in_array( $component, $checked, true ), true, false ),
				esc_html( $text[0] ),
				$help ? '<span class="description">' . esc_html( $text[1] ) . '</span>' : ''
			);
		}
		echo '</div>';
	}

	/**
	 * Label of a backup type.
	 *
	 * @param string $type full, incremental, database, files, pre-update, migration.
	 */
	public static function backup_type_label( string $type ): string {
		$labels = array(
			'full'        => __( 'Full', 'symelo-backups-and-migration' ),
			'incremental' => __( 'Incremental', 'symelo-backups-and-migration' ),
			'database'    => __( 'Database', 'symelo-backups-and-migration' ),
			'files'       => __( 'Files', 'symelo-backups-and-migration' ),
			'pre-update'  => __( 'Pre-update', 'symelo-backups-and-migration' ),
			'migration'   => __( 'Migration', 'symelo-backups-and-migration' ),
		);
		return $labels[ $type ] ?? ucfirst( $type );
	}

	/**
	 * Badge for a backup type.
	 *
	 * @param string $type Backup type.
	 */
	public static function backup_type_badge( string $type ): string {
		$styles = array(
			'full'        => 'info',
			'incremental' => 'muted',
			'database'    => 'muted',
			'files'       => 'muted',
			'pre-update'  => 'warn',
			'migration'   => 'info',
		);
		return self::badge( $styles[ $type ] ?? 'muted', self::backup_type_label( $type ) );
	}

	/**
	 * Destination logo: assets/logos/{type}.svg when present, otherwise a
	 * coloured monogram.
	 *
	 * @param string $type  Type ID.
	 * @param string $label Type label (for the monogram of unknown types).
	 */
	public static function destination_logo( string $type, string $label ): void {
		$file = 'assets/logos/' . sanitize_file_name( $type ) . '.svg';
		if ( '' !== $type && file_exists( SYMELO_BACKUPS_DIR . $file ) ) {
			echo '<img src="' . esc_url( SYMELO_BACKUPS_URL . $file ) . '" alt="" width="28" height="28" loading="lazy">';
			return;
		}

		$brand = self::BRANDS[ $type ] ?? array( '#50575e', '#ffffff', strtoupper( substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', $label ), 0, 2 ) ) );
		printf(
			'<span class="symelo-monogram" style="background:%1$s;color:%2$s" aria-hidden="true">%3$s</span>',
			esc_attr( $brand[0] ),
			esc_attr( $brand[1] ),
			esc_html( $brand[2] )
		);
	}

	/**
	 * Whether a destination type signs in with OAuth.
	 *
	 * @param string $type Type ID.
	 */
	public static function is_oauth( string $type ): bool {
		return Plugin::instance()->oauth()->supports( $type );
	}

	/**
	 * One destination settings field as a form-table row.
	 *
	 * Secret inputs are always empty: a saved secret is never sent back to
	 * the browser, and leaving the field blank keeps it.
	 *
	 * @param array<string, mixed>   $field  Field definition (see DestinationInterface::fields()).
	 * @param string                 $name   Input name.
	 * @param DestinationConfig|null $config Saved destination, if any.
	 */
	public static function field( array $field, string $name, ?DestinationConfig $config ): void {
		$key     = (string) ( $field['key'] ?? '' );
		$type    = (string) ( $field['type'] ?? 'text' );
		$id      = 'symelo-' . md5( $name );
		$default = $field['default'] ?? '';
		$value   = 'secret' === $type ? '' : ( $config ? $config->get( $key, $default ) : $default );
		$show_if = ! empty( $field['show_if'] ) && is_array( $field['show_if'] ) ? (string) wp_json_encode( $field['show_if'] ) : '';
		?>
		<tr class="symelo-field symelo-field--<?php echo esc_attr( sanitize_html_class( $type ) ); ?>" data-key="<?php echo esc_attr( $key ); ?>"<?php echo '' !== $show_if ? ' data-show-if="' . esc_attr( $show_if ) . '"' : ''; ?>>
			<th scope="row">
				<?php if ( 'checkbox' !== $type ) : ?>
					<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( (string) ( $field['label'] ?? $key ) ); ?><?php echo ! empty( $field['required'] ) ? ' <span class="symelo-required" aria-hidden="true">*</span>' : ''; ?></label>
				<?php else : ?>
					<?php echo esc_html( (string) ( $field['label'] ?? $key ) ); ?>
				<?php endif; ?>
			</th>
			<td>
				<?php
				switch ( $type ) {
					case 'secret':
						$saved      = $config && $config->has( $key );
						$unreadable = $config && $config->is_unreadable( $key );
						$hint       = $saved && ! $unreadable ? __( 'Saved. Leave blank to keep it.', 'symelo-backups-and-migration' ) : (string) ( $field['placeholder'] ?? '' );
						if ( ! empty( $field['multiline'] ) ) {
							printf(
								'<textarea class="large-text code" rows="5" id="%1$s" name="%2$s" placeholder="%3$s" autocomplete="off" spellcheck="false"></textarea>',
								esc_attr( $id ),
								esc_attr( $name ),
								esc_attr( $hint )
							);
						} else {
							printf(
								'<input type="password" class="regular-text" id="%1$s" name="%2$s" value="" placeholder="%3$s" autocomplete="new-password" spellcheck="false">',
								esc_attr( $id ),
								esc_attr( $name ),
								esc_attr( $hint )
							);
						}
						if ( $unreadable ) {
							echo '<p class="symelo-inline-error">' . esc_html__( 'The saved value can\'t be decrypted any more (the site\'s security keys changed). Enter it again.', 'symelo-backups-and-migration' ) . '</p>';
						}
						// Optional secrets can be emptied (blank keeps them otherwise).
						if ( $saved && empty( $field['required'] ) ) {
							printf(
								'<label class="symelo-clear-secret"><input type="checkbox" name="%1$s" value="%2$s"> %3$s</label>',
								esc_attr( (string) preg_replace( '/\[[^\[\]]*\]$/', '[clear_secrets][]', $name ) ),
								esc_attr( $key ),
								esc_html__( 'Remove the saved value', 'symelo-backups-and-migration' )
							);
						}
						break;

					case 'select':
						echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
						foreach ( (array) ( $field['options'] ?? array() ) as $option_value => $option_label ) {
							printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( (string) $option_value ), selected( (string) $value, (string) $option_value, false ), esc_html( (string) $option_label ) );
						}
						echo '</select>';
						break;

					case 'checkbox':
						printf(
							'<input type="hidden" name="%1$s" value="0"><label><input type="checkbox" id="%2$s" name="%1$s" value="1" %3$s> %4$s</label>',
							esc_attr( $name ),
							esc_attr( $id ),
							checked( (bool) $value, true, false ),
							esc_html( (string) ( $field['checkbox_label'] ?? __( 'Enabled', 'symelo-backups-and-migration' ) ) )
						);
						break;

					case 'number':
						printf(
							'<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$s" min="%4$s" max="%5$s" step="%6$s">',
							esc_attr( $id ),
							esc_attr( $name ),
							esc_attr( is_scalar( $value ) ? (string) $value : '' ),
							esc_attr( isset( $field['min'] ) && is_numeric( $field['min'] ) ? (string) $field['min'] : '' ),
							esc_attr( isset( $field['max'] ) && is_numeric( $field['max'] ) ? (string) $field['max'] : '' ),
							esc_attr( isset( $field['step'] ) && is_numeric( $field['step'] ) ? (string) $field['step'] : '1' )
						);
						break;

					case 'textarea':
						printf(
							'<textarea class="large-text code" rows="4" id="%1$s" name="%2$s" placeholder="%3$s" spellcheck="false">%4$s</textarea>',
							esc_attr( $id ),
							esc_attr( $name ),
							esc_attr( (string) ( $field['placeholder'] ?? '' ) ),
							esc_textarea( is_scalar( $value ) ? (string) $value : '' )
						);
						break;

					default:
						printf(
							'<input type="text" class="regular-text" id="%1$s" name="%2$s" value="%3$s" placeholder="%4$s" spellcheck="false">',
							esc_attr( $id ),
							esc_attr( $name ),
							esc_attr( is_scalar( $value ) ? (string) $value : '' ),
							esc_attr( (string) ( $field['placeholder'] ?? '' ) )
						);
				}

				if ( ! empty( $field['help'] ) ) {
					echo '<p class="description">' . esc_html( (string) $field['help'] ) . '</p>';
				}
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render a section, catching errors so one broken part (for example an
	 * unreadable backup) never blanks the whole screen.
	 *
	 * @param callable $render Prints the section.
	 * @param string   $what   What it shows, for the error message.
	 */
	public static function safely( callable $render, string $what ): void {
		ob_start();
		try {
			call_user_func( $render );
			ob_end_flush(); // The section's own output, escaped where it was printed.
		} catch ( \Throwable $e ) {
			ob_end_clean();
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: part of the screen, e.g. "The backups list", 2: error message */
						__( '%1$s couldn\'t be shown: %2$s', 'symelo-backups-and-migration' ),
						$what,
						Message::of( $e )
					)
				)
			);
		}
	}
}
