<?php
/**
 * Destinations tab: where backups are copied to.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Destinations\AbstractDestination;
use Symelo\Backups\Destinations\DestinationConfig;
use Symelo\Backups\Destinations\DestinationInterface;
use Symelo\Backups\Destinations\FreeTiers;
use Symelo\Backups\OAuth\OAuthDestinationInterface;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Lists configured destinations, adds and edits them (the settings forms
 * are built from each type's fields()), tests them, connects OAuth accounts
 * and pins SFTP host keys.
 */
final class DestinationsTab {

	/**
	 * Minutes a host key reported by a test can be trusted with one click.
	 */
	const HOST_KEY_MINUTES = 15;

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
	 * Register form handlers.
	 */
	public function register(): void {
		foreach ( array( 'save_destination', 'delete_destination', 'test_destination', 'toggle_destination', 'trust_host_key' ) as $action ) {
			add_action( 'admin_post_symelo_backups_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Destination types that can be added (everything except Local).
	 *
	 * @return array<string, DestinationInterface>
	 */
	private function types(): array {
		$types = $this->plugin->registry()->all();
		unset( $types['local'] );
		return $types;
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		$edit = Ui::query( 'destination' );

		if ( '' !== $edit && 'new' !== $edit ) {
			echo '<p><a href="' . esc_url( Ui::url( array( 'tab' => 'destinations' ) ) ) . '">&larr; ' . esc_html__( 'All destinations', 'symelo-backups-and-migration' ) . '</a></p>';
			$config = 'local' === $edit ? null : $this->plugin->destinations()->get( $edit );
			if ( ! $config ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That destination doesn\'t exist any more.', 'symelo-backups-and-migration' ) . '</p></div>';
				return;
			}
			$this->render_edit( $config );
			return;
		}

		$all    = $this->plugin->destinations()->all();
		$remote = count( $all ) - 1;
		$open   = 'new' === $edit || $remote < 1;
		?>
		<div class="symelo-intro">
			<h2><?php esc_html_e( 'Where backups are kept', 'symelo-backups-and-migration' ); ?></h2>
			<p><?php esc_html_e( 'Every backup is made on this server first. Destinations keep copies somewhere else, so you can still restore your site if the server fails or is hacked. Two places are safer than one.', 'symelo-backups-and-migration' ); ?></p>
		</div>

		<?php $this->render_list( $all ); ?>

		<?php
		$new_url = Ui::url(
			array(
				'tab'         => 'destinations',
				'destination' => 'new',
			)
		) . '#symelo-destination-new';
		?>
		<p<?php echo $open ? ' hidden' : ''; ?>>
			<a class="button button-primary" href="<?php echo esc_url( $new_url ); ?>" data-reveal="#symelo-destination-new"><?php esc_html_e( 'Add destination', 'symelo-backups-and-migration' ); ?></a>
		</p>
		<div id="symelo-destination-new"<?php echo $open ? '' : ' hidden'; ?>>
			<?php $this->render_new(); ?>
		</div>
		<?php
	}

	/**
	 * Configured destinations.
	 *
	 * @param array<string, DestinationConfig> $all Destinations (local first).
	 */
	private function render_list( array $all ): void {
		$free = Storage::free_space();
		?>
		<table class="widefat striped symelo-table symelo-table--stack symelo-destinations">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Destination', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'symelo-backups-and-migration' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $all as $id => $config ) : ?>
					<?php
					$id = (string) $id;
					if ( 'local' === $id ) :
						?>
						<tr>
							<td data-label="<?php esc_attr_e( 'Destination', 'symelo-backups-and-migration' ); ?>">
								<div class="symelo-dest">
									<span class="symelo-tile__logo"><?php Ui::destination_logo( 'local', __( 'This server', 'symelo-backups-and-migration' ) ); ?></span>
									<div>
										<strong><?php esc_html_e( 'This server', 'symelo-backups-and-migration' ); ?></strong>
										<span class="description symelo-block"><?php esc_html_e( 'Always on. Old copies are removed as set under Settings → Retention.', 'symelo-backups-and-migration' ); ?></span>
									</div>
								</div>
							</td>
							<td data-label="<?php esc_attr_e( 'Status', 'symelo-backups-and-migration' ); ?>">
								<?php
								echo wp_kses( Ui::badge( 'ok', __( 'Ready', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
								if ( null !== $free ) {
									/* translators: %s: free disk space */
									echo ' <span class="description">' . esc_html( sprintf( __( '%s free', 'symelo-backups-and-migration' ), Ui::bytes( $free ) ) ) . '</span>';
								}
								?>
							</td>
							<td class="symelo-actions">
								<div class="symelo-row-actions">
									<a class="button" href="<?php echo esc_url( Ui::url( array( 'tab' => 'settings' ) ) ); ?>#symelo-settings-retention" data-tab-link="settings"><?php esc_html_e( 'Retention', 'symelo-backups-and-migration' ); ?></a>
								</div>
							</td>
						</tr>
						<?php
						continue;
					endif;

					$type     = $this->plugin->destinations()->type_of( $config );
					$info     = $type ? (array) $this->plugin->destinations()->describe( $config ) : array();
					$folder   = (string) ( $info['values']['folder'] ?? '' );
					$edit_url = Ui::url(
						array(
							'tab'         => 'destinations',
							'destination' => $id,
						)
					);
					?>
					<tr>
						<td data-label="<?php esc_attr_e( 'Destination', 'symelo-backups-and-migration' ); ?>">
							<div class="symelo-dest">
								<span class="symelo-tile__logo"><?php Ui::destination_logo( $config->type(), $type ? $type->label() : $config->type() ); ?></span>
								<div>
									<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( '' !== $config->label() ? $config->label() : $id ); ?></a></strong>
									<span class="description symelo-block"><?php echo esc_html( ( $type ? $type->label() : $config->type() ) . ( '' !== $folder ? ' · ' . $folder : '' ) ); ?></span>
								</div>
							</div>
						</td>
						<td data-label="<?php esc_attr_e( 'Status', 'symelo-backups-and-migration' ); ?>"><?php $this->render_status( $config, $type, $info ); ?></td>
						<td class="symelo-actions">
							<div class="symelo-row-actions">
								<?php Ui::form( 'test_destination', 'symelo-inline-form' ); ?>
									<?php Ui::hidden( 'destination', $id ); ?>
									<button type="submit" class="button button-primary"><?php esc_html_e( 'Test', 'symelo-backups-and-migration' ); ?></button>
								</form>
								<a class="button" href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'symelo-backups-and-migration' ); ?></a>
								<?php $this->render_toggle( $config ); ?>
								<?php Ui::form( 'delete_destination', 'symelo-inline-form', __( 'Remove this destination? Backups already stored there stay there, but this site stops using it.', 'symelo-backups-and-migration' ) ); ?>
									<?php Ui::hidden( 'destination', $id ); ?>
									<button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Remove', 'symelo-backups-and-migration' ); ?></button>
								</form>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Turn on / Turn off button.
	 *
	 * @param DestinationConfig $config    Destination.
	 * @param bool              $from_edit Return to the edit form (otherwise to the list).
	 */
	private function render_toggle( DestinationConfig $config, bool $from_edit = false ): void {
		Ui::form( 'toggle_destination', 'symelo-inline-form' );
		Ui::hidden( 'destination', $config->id() );
		Ui::hidden( 'enabled', $config->enabled() ? '0' : '1' );
		if ( $from_edit ) {
			Ui::hidden( 'back', 'edit' );
		}
		printf(
			'<button type="submit" class="button">%s</button></form>',
			esc_html( $config->enabled() ? __( 'Turn off', 'symelo-backups-and-migration' ) : __( 'Turn on', 'symelo-backups-and-migration' ) )
		);
	}

	/**
	 * Problems with a saved destination: missing required values and
	 * secrets that can't be decrypted any more (from describe()).
	 *
	 * @param array<string, mixed> $info DestinationManager::describe().
	 * @return string[]
	 */
	private static function problems( array $info, ?DestinationInterface $type = null, ?DestinationConfig $config = null ): array {
		$problems = array_values( array_filter( array_map( 'strval', (array) ( $info['problems'] ?? array() ) ) ) );
		if ( ! $problems && $type && $config && ! $type instanceof AbstractDestination ) {
			// Types that don't report their own problems (the sign-in ones).
			$problems = self::missing_required( $type, $config );
		}
		if ( ! $problems ) {
			foreach ( (array) ( $info['secrets'] ?? array() ) as $secret ) {
				if ( is_array( $secret ) && ! empty( $secret['unreadable'] ) ) {
					$problems[] = __( 'A saved password or key can\'t be decrypted any more (the site\'s security keys changed). Enter it again.', 'symelo-backups-and-migration' );
					break;
				}
			}
		}
		return $problems;
	}

	/**
	 * Required settings of a saved destination that are empty (only those
	 * whose show_if condition holds).
	 *
	 * @param DestinationInterface $type   Type.
	 * @param DestinationConfig    $config Destination.
	 * @return string[] "Tenant is required."
	 */
	private static function missing_required( DestinationInterface $type, DestinationConfig $config ): array {
		$fields = array_filter(
			$type->fields(),
			static function ( $field ): bool {
				return is_array( $field ) && ! empty( $field['key'] );
			}
		);
		$values = array();
		foreach ( $fields as $field ) {
			if ( 'secret' !== ( $field['type'] ?? '' ) ) {
				$values[ (string) $field['key'] ] = $config->get( (string) $field['key'], $field['default'] ?? '' );
			}
		}

		$missing = array();
		foreach ( $fields as $field ) {
			$key = (string) $field['key'];
			if ( empty( $field['required'] ) || ! AbstractDestination::field_applies_to( $field, $values ) ) {
				continue;
			}
			$empty = 'secret' === ( $field['type'] ?? '' ) ? ! $config->has( $key ) : '' === trim( (string) ( is_scalar( $values[ $key ] ?? '' ) ? $values[ $key ] : '' ) );
			if ( $empty ) {
				/* translators: %s: field label */
				$missing[] = sprintf( __( '%s is required.', 'symelo-backups-and-migration' ), (string) ( $field['label'] ?? $key ) );
			}
		}
		return $missing;
	}

	/**
	 * Status of one destination.
	 *
	 * @param DestinationConfig         $config Destination.
	 * @param DestinationInterface|null $type   Its type.
	 * @param array<string, mixed>      $info   DestinationManager::describe().
	 */
	private function render_status( DestinationConfig $config, ?DestinationInterface $type, array $info ): void {
		if ( ! $type ) {
			echo wp_kses( Ui::badge( 'bad', __( 'Unknown type', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
			echo ' <span class="description">' . esc_html__( 'The add-on that provided it may be inactive.', 'symelo-backups-and-migration' ) . '</span>';
			return;
		}
		if ( ! $type->is_available() ) {
			echo wp_kses( Ui::badge( 'bad', __( 'Not available', 'symelo-backups-and-migration' ) ) . ' <span class="description">' . esc_html( $type->unavailable_reason() ) . '</span>', Ui::allowed_html() );
			return;
		}

		$problems = self::problems( $info, $type, $config );
		if ( $problems ) {
			echo wp_kses( Ui::badge( 'bad', __( 'Needs attention', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
			echo '<ul class="symelo-problems">';
			foreach ( $problems as $problem ) {
				echo '<li>' . esc_html( $problem ) . '</li>';
			}
			echo '</ul>';
			return;
		}

		if ( ! $config->enabled() ) {
			echo wp_kses( Ui::badge( 'muted', __( 'Off', 'symelo-backups-and-migration' ) ) . ' <span class="description">' . esc_html__( 'Schedules skip it.', 'symelo-backups-and-migration' ) . '</span>', Ui::allowed_html() );
			return;
		}

		if ( Ui::is_oauth( $config->type() ) ) {
			$status = (array) $this->plugin->oauth()->status( $config->id() );
			if ( ! empty( $status['error'] ) ) {
				echo wp_kses( Ui::badge( 'bad', __( 'Reconnect needed', 'symelo-backups-and-migration' ) ) . ' <span class="description">' . esc_html( (string) $status['error'] ) . '</span>', Ui::allowed_html() );
				return;
			}
			if ( empty( $status['connected'] ) ) {
				echo wp_kses( Ui::badge( 'warn', __( 'Not connected', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
				return;
			}
			echo wp_kses( Ui::badge( 'ok', __( 'Connected', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
			if ( ! empty( $status['account'] ) ) {
				echo ' <span class="description">' . esc_html( (string) $status['account'] ) . '</span>';
			}
			return;
		}

		echo wp_kses( Ui::badge( 'ok', __( 'Ready', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
	}

	/**
	 * Picker plus the settings of every type (admin.js shows the chosen
	 * one; without JavaScript they are all shown and the chosen type wins).
	 */
	private function render_new(): void {
		$types = $this->types();
		?>
		<?php Ui::form( 'save_destination', 'symelo-destination-form' ); ?>
			<?php Ui::hidden( 'destination', 'new' ); ?>

			<fieldset class="symelo-card symelo-picker">
				<legend class="symelo-picker__legend"><?php esc_html_e( 'Add a destination', 'symelo-backups-and-migration' ); ?></legend>
				<div class="symelo-picker__grid">
					<?php foreach ( $types as $type_id => $type ) : ?>
						<?php $available = $type->is_available(); ?>
						<label class="symelo-tile<?php echo $available ? '' : ' is-disabled'; ?>" title="<?php echo esc_attr( $available ? $type->description() : $type->unavailable_reason() ); ?>">
							<input type="radio" name="type" value="<?php echo esc_attr( (string) $type_id ); ?>" <?php disabled( ! $available ); ?>>
							<span class="symelo-tile__logo"><?php Ui::destination_logo( (string) $type_id, $type->label() ); ?></span>
							<span class="symelo-tile__name"><?php echo esc_html( $type->label() ); ?></span>
							<?php $free = $available ? FreeTiers::for_type( (string) $type_id ) : null; ?>
							<?php if ( $free ) : ?>
								<span class="symelo-tile__free"><?php echo wp_kses( Ui::badge( 'always' === $free['kind'] ? 'ok' : 'info', $free['badge'] ), Ui::allowed_html() ); ?></span>
							<?php endif; ?>
							<?php if ( ! $available ) : ?>
								<span class="symelo-tile__why"><?php echo esc_html( $type->unavailable_reason() ); ?></span>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</div>
				<p class="description symelo-picker__hint"><?php esc_html_e( 'Choose a service to see its settings.', 'symelo-backups-and-migration' ); ?></p>
			</fieldset>

			<?php
			foreach ( $types as $type ) {
				if ( $type->is_available() ) {
					$this->render_type_card( $type, null );
				}
			}
			?>

			<div class="symelo-card symelo-after-pick">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="symelo-destination-label"><?php esc_html_e( 'Name', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="symelo-destination-label" name="label" maxlength="100" value="" placeholder="<?php esc_attr_e( 'e.g. Google Drive (office account)', 'symelo-backups-and-migration' ); ?>">
							<p class="description"><?php esc_html_e( 'Only shown in this plugin. Defaults to the service\'s name.', 'symelo-backups-and-migration' ); ?></p>
						</td>
					</tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save destination', 'symelo-backups-and-migration' ); ?></button></p>
			</div>
		</form>
		<?php
	}

	/**
	 * What the provider offers for free, with a link to its pricing page.
	 *
	 * @param string $type_id Destination type.
	 */
	private function render_free_tier( string $type_id ): void {
		$free = FreeTiers::for_type( $type_id );
		if ( ! $free ) {
			return;
		}
		$checked = strtotime( FreeTiers::CHECKED . ' 00:00:00 UTC' );
		?>
		<div class="symelo-callout symelo-free-tier">
			<p>
				<?php echo wp_kses( Ui::badge( 'always' === $free['kind'] ? 'ok' : 'info', 'always' === $free['kind'] ? __( 'Free every month', 'symelo-backups-and-migration' ) : __( 'Free to try', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?>
				<?php echo esc_html( $free['text'] ); ?>
			</p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: date */
						__( 'Offers change: checked on %s.', 'symelo-backups-and-migration' ),
						$checked ? wp_date( get_option( 'date_format' ), $checked ) : FreeTiers::CHECKED
					)
				);
				?>
				<a href="<?php echo esc_url( $free['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Current prices', 'symelo-backups-and-migration' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Settings card of one type.
	 *
	 * @param DestinationInterface   $type   Type.
	 * @param DestinationConfig|null $config Saved destination (when editing).
	 */
	private function render_type_card( DestinationInterface $type, ?DestinationConfig $config ): void {
		$type_id = $type->type();
		$fields  = array_filter(
			$type->fields(),
			static function ( $field ): bool {
				return is_array( $field ) && ! empty( $field['key'] );
			}
		);
		?>
		<div class="symelo-card symelo-type-settings symelo-show-scope<?php echo $config ? ' is-active' : ''; ?>" data-type="<?php echo esc_attr( $type_id ); ?>">
			<div class="symelo-type-head">
				<span class="symelo-tile__logo"><?php Ui::destination_logo( $type_id, $type->label() ); ?></span>
				<div>
					<h2><?php echo esc_html( $type->label() ); ?></h2>
					<p class="description"><?php echo esc_html( $type->description() ); ?></p>
				</div>
			</div>
			<?php $this->render_free_tier( $type_id ); ?>

			<?php if ( Ui::is_oauth( $type_id ) ) : ?>
				<div class="symelo-redirect-uri">
					<?php Ui::copy_field( 'symelo-redirect-' . $type_id . ( $config ? '-edit' : '' ), (string) $this->plugin->oauth()->redirect_uri(), __( 'Redirect URI', 'symelo-backups-and-migration' ) ); ?>
					<p class="description"><?php esc_html_e( 'When you create the app with the provider, add this exact address as an authorized redirect URI. Then save the client ID and secret here and click Connect.', 'symelo-backups-and-migration' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $fields ) : ?>
				<table class="form-table" role="presentation">
					<?php
					foreach ( $fields as $field ) {
						Ui::field( $field, 'config[' . $type_id . '][' . $field['key'] . ']', $config );
					}
					?>
				</table>
			<?php else : ?>
				<p><?php esc_html_e( 'No settings needed.', 'symelo-backups-and-migration' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Edit form of a saved destination, with Connect/Disconnect for OAuth
	 * and the host key check for SFTP.
	 *
	 * @param DestinationConfig $config Destination.
	 */
	private function render_edit( DestinationConfig $config ): void {
		$type = $this->plugin->destinations()->type_of( $config );
		if ( ! $type ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This destination\'s type isn\'t available any more (the add-on that provided it may be inactive).', 'symelo-backups-and-migration' ) . '</p></div>';
			return;
		}
		$id       = $config->id();
		$problems = self::problems( (array) $this->plugin->destinations()->describe( $config ), $type, $config );
		?>
		<?php if ( ! $type->is_available() ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $type->unavailable_reason() ); ?></p></div>
		<?php endif; ?>

		<?php if ( $problems ) : ?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'This destination needs attention:', 'symelo-backups-and-migration' ); ?></p>
				<ul class="symelo-problems">
					<?php foreach ( $problems as $problem ) : ?>
						<li><?php echo esc_html( $problem ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<?php
		$this->render_host_key( $config );
		if ( Ui::is_oauth( $config->type() ) ) {
			$this->render_oauth( $config, $type, (bool) self::missing_required( $type, $config ) );
		}
		?>

		<?php Ui::form( 'save_destination', 'symelo-destination-form has-type' ); ?>
			<?php Ui::hidden( 'destination', $id ); ?>
			<?php $this->render_type_card( $type, $config ); ?>
			<div class="symelo-card">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="symelo-destination-label"><?php esc_html_e( 'Name', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="symelo-destination-label" name="label" maxlength="100" value="<?php echo esc_attr( $config->label() ); ?>">
							<p class="description"><?php esc_html_e( 'Only shown in this plugin.', 'symelo-backups-and-migration' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="symelo-button-row">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save destination', 'symelo-backups-and-migration' ); ?></button>
				</p>
			</div>
		</form>

		<div class="symelo-card">
			<h2><?php esc_html_e( 'Test, turn off or remove', 'symelo-backups-and-migration' ); ?></h2>
			<p><?php esc_html_e( 'The test uploads a tiny file, reads the folder and deletes the file again. A destination that is turned off is skipped by schedules but keeps its settings.', 'symelo-backups-and-migration' ); ?></p>
			<p>
				<?php
				echo wp_kses( $config->enabled() ? Ui::badge( 'ok', __( 'On', 'symelo-backups-and-migration' ) ) : Ui::badge( 'muted', __( 'Off', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
				?>
			</p>
			<div class="symelo-button-row">
				<?php Ui::form( 'test_destination', 'symelo-inline-form' ); ?>
					<?php Ui::hidden( 'destination', $id ); ?>
					<?php Ui::hidden( 'back', 'edit' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Test connection', 'symelo-backups-and-migration' ); ?></button>
				</form>
				<?php $this->render_toggle( $config, true ); ?>
				<?php Ui::form( 'delete_destination', 'symelo-inline-form', __( 'Remove this destination? Backups already stored there stay there, but this site stops using it.', 'symelo-backups-and-migration' ) ); ?>
					<?php Ui::hidden( 'destination', $id ); ?>
					<button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Remove destination', 'symelo-backups-and-migration' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Account card of an OAuth destination: Connect, Reconnect or Disconnect.
	 * Connect only appears once the destination is saved (it is, here) with
	 * all its required settings.
	 *
	 * @param DestinationConfig    $config     Destination.
	 * @param DestinationInterface $type       Its type.
	 * @param bool                 $incomplete Whether required settings are missing.
	 */
	private function render_oauth( DestinationConfig $config, DestinationInterface $type, bool $incomplete = false ): void {
		$id      = $config->id();
		$oauth   = $this->plugin->oauth();
		$status  = (array) $oauth->status( $id );
		$connect = $type instanceof OAuthDestinationInterface ? $type->connect_label() : __( 'Connect', 'symelo-backups-and-migration' );
		?>
		<div class="symelo-card symelo-oauth">
			<h2><?php esc_html_e( 'Account', 'symelo-backups-and-migration' ); ?></h2>
			<?php if ( ! empty( $status['connected'] ) && empty( $status['error'] ) ) : ?>
				<p>
					<?php echo wp_kses( Ui::badge( 'ok', __( 'Connected', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?>
					<?php
					if ( ! empty( $status['account'] ) ) {
						/* translators: %s: account name or email */
						echo ' ' . esc_html( sprintf( __( 'Backups are stored in %s.', 'symelo-backups-and-migration' ), (string) $status['account'] ) );
					}
					?>
				</p>
				<?php Ui::form( 'oauth_disconnect', 'symelo-inline-form', __( 'Disconnect this account? Backups can\'t be copied here until you connect again.', 'symelo-backups-and-migration' ) ); ?>
					<?php Ui::hidden( 'destination', $id ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Disconnect', 'symelo-backups-and-migration' ); ?></button>
				</form>
			<?php elseif ( ! empty( $status['error'] ) ) : ?>
				<p><?php echo wp_kses( Ui::badge( 'bad', __( 'Reconnect needed', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?></p>
				<p class="symelo-inline-error"><?php echo esc_html( (string) $status['error'] ); ?></p>
				<p><?php esc_html_e( 'Backups can\'t be copied here until you sign in again.', 'symelo-backups-and-migration' ); ?></p>
				<p class="symelo-button-row">
					<a class="button button-primary" href="<?php echo esc_url( $oauth->start_url( $id ) ); ?>"><?php esc_html_e( 'Reconnect', 'symelo-backups-and-migration' ); ?></a>
					<a class="symelo-link-danger" href="<?php echo esc_url( $oauth->disconnect_url( $id ) ); ?>" data-confirm="<?php esc_attr_e( 'Forget this account?', 'symelo-backups-and-migration' ); ?>"><?php esc_html_e( 'Disconnect', 'symelo-backups-and-migration' ); ?></a>
				</p>
			<?php elseif ( $incomplete ) : ?>
				<p><?php echo wp_kses( Ui::badge( 'warn', __( 'Not connected', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?></p>
				<p><?php esc_html_e( 'Fill in the settings marked * below and save them. Then you can sign in to allow this site to store backups in your account.', 'symelo-backups-and-migration' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Not connected yet. Save the client ID and secret below, then sign in to allow this site to store backups in your account.', 'symelo-backups-and-migration' ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( $oauth->start_url( $id ) ); ?>"><?php echo esc_html( $connect ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Host key reported by the last SFTP test, with "Trust this key".
	 *
	 * @param DestinationConfig $config Destination.
	 */
	private function render_host_key( DestinationConfig $config ): void {
		$seen = get_transient( self::host_key_transient( $config->id() ) );
		if ( 'sftp' !== $config->type() || ! is_array( $seen ) || empty( $seen['fingerprint'] ) ) {
			return;
		}
		?>
		<div class="symelo-card symelo-callout symelo-callout--warn" id="symelo-host-key">
			<h2><?php esc_html_e( 'Check the server\'s host key', 'symelo-backups-and-migration' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: 1: key type, e.g. ssh-ed25519, 2: fingerprint */
					esc_html__( 'The server answered with a %1$s key with this fingerprint: %2$s', 'symelo-backups-and-migration' ),
					esc_html( '' !== (string) ( $seen['key_type'] ?? '' ) ? (string) $seen['key_type'] : 'SSH' ),
					'<code class="symelo-fingerprint">' . esc_html( (string) $seen['fingerprint'] ) . '</code>'
				);
				?>
			</p>
			<p><?php esc_html_e( 'Compare it with the fingerprint your host gives you (or run "ssh-keyscan host | ssh-keygen -lf -" on a computer you trust). Trust it only if they match: from then on the plugin refuses to connect when the server shows a different key, which protects your backups from impostors.', 'symelo-backups-and-migration' ); ?></p>
			<?php Ui::form( 'trust_host_key', 'symelo-inline-form' ); ?>
				<?php Ui::hidden( 'destination', $config->id() ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Trust this key', 'symelo-backups-and-migration' ); ?></button>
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
	 * Per-user transient that holds the host key a test just reported, so
	 * "Trust this key" pins what the server sent, never what a browser posts.
	 *
	 * @param string $id Destination ID.
	 */
	private static function host_key_transient( string $id ): string {
		return 'symelo_backups_hostkey_' . get_current_user_id() . '_' . md5( $id );
	}

	/**
	 * Handle a test result: SFTP's "here is the server's host key" answer is
	 * kept for "Trust this key" and shown as information, not as a failure.
	 *
	 * @param string $id     Destination ID.
	 * @param mixed  $result Test result.
	 * @return bool Whether it was a host key to check.
	 */
	private static function remember_host_key( string $id, $result ): bool {
		$code = is_wp_error( $result ) ? $result->get_error_code() : '';
		if ( 'symelo_backups_sftp_fingerprint' !== $code ) {
			return false;
		}
		$data = $result->get_error_data();
		if ( ! is_array( $data ) || empty( $data['fingerprint'] ) ) {
			return false;
		}
		$seen = array( 'fingerprint' => (string) $data['fingerprint'] );
		if ( isset( $data['key_type'] ) ) {
			$seen['key_type'] = (string) $data['key_type'];
		}
		set_transient( self::host_key_transient( $id ), $seen, self::HOST_KEY_MINUTES * MINUTE_IN_SECONDS );
		Notices::flash( 'info', __( 'The server sent its host key. Check it below and click "Trust this key" if it is the right one.', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Posted values of a type's fields, by key. Values that weren't posted
	 * are left out, so DestinationManager keeps the stored ones (checkboxes
	 * post a hidden "0"). DestinationManager::save() validates and sanitizes
	 * each value by its field definition; secrets stay exactly as typed, and
	 * a blank secret keeps the saved one unless it is in clear_secrets.
	 *
	 * @param DestinationInterface $type  Type.
	 * @param array<string, mixed> $input Posted values (cleaned by Request::map()).
	 * @return array<string, mixed>
	 */
	private static function raw_values( DestinationInterface $type, array $input ): array {
		$raw     = array();
		$secrets = array();
		foreach ( $type->fields() as $field ) {
			$key = is_array( $field ) ? (string) ( $field['key'] ?? '' ) : '';
			if ( '' === $key ) {
				continue;
			}
			$kind = (string) ( $field['type'] ?? 'text' );
			if ( 'secret' === $kind ) {
				$secrets[] = $key;
			}
			if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) ) {
				continue;
			}

			$value = (string) $input[ $key ];
			if ( 'secret' === $kind ) {
				$raw[ $key ] = empty( $field['multiline'] ) ? Request::sanitize_secret( $value ) : $value;
			} elseif ( 'textarea' === $kind ) {
				$raw[ $key ] = sanitize_textarea_field( $value );
			} else {
				$raw[ $key ] = sanitize_text_field( $value );
			}
		}

		$clear                = isset( $input['clear_secrets'] ) && is_array( $input['clear_secrets'] ) ? array_map( 'strval', array_filter( $input['clear_secrets'], 'is_scalar' ) ) : array();
		$raw['clear_secrets'] = array_values( array_intersect( $secrets, $clear ) );
		return $raw;
	}

	/**
	 * Add or update a destination.
	 */
	public function handle_save_destination(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_save_destination' );

		$id     = Request::id( 'destination' );
		$is_new = '' === $id || 'new' === $id;
		$retry  = array( 'destination' => $is_new ? 'new' : $id );

		if ( $is_new ) {
			$type_id = sanitize_key( Request::text( 'type', 40 ) );
		} else {
			$existing = 'local' === $id ? null : $this->plugin->destinations()->get( $id );
			if ( ! $existing ) {
				Notices::flash( 'error', __( 'That destination doesn\'t exist any more.', 'symelo-backups-and-migration' ) );
				Admin::to_tab( 'destinations' );
			}
			$type_id = $existing->type();
		}

		$type = 'local' === $type_id ? null : $this->plugin->registry()->get( $type_id );
		if ( ! $type ) {
			Notices::flash( 'error', __( 'Choose where backups should go.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations', $retry );
		}
		if ( ! $type->is_available() ) {
			Notices::flash( 'error', $type->unavailable_reason() );
			Admin::to_tab( 'destinations', $retry );
		}

		$label  = Request::text( 'label', 100 );
		$config = Request::map( 'config' );
		$input  = isset( $config[ $type_id ] ) && is_array( $config[ $type_id ] ) ? $config[ $type_id ] : array();
		$result = $this->plugin->destinations()->save( $is_new ? null : $id, $type_id, $label, self::raw_values( $type, $input ) );

		if ( is_wp_error( $result ) ) {
			Notices::flash_error( $result, __( 'The destination wasn\'t saved:', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations', $retry );
		}

		$saved_id = Ui::id( $result );
		if ( Ui::is_oauth( $type_id ) ) {
			$status = (array) $this->plugin->oauth()->status( $saved_id );
			Notices::flash( 'success', empty( $status['connected'] ) ? __( 'Saved. Now click Connect to sign in to your account.', 'symelo-backups-and-migration' ) : __( 'Destination saved.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations', array( 'destination' => $saved_id ) );
		}

		// Check the new settings right away, so mistakes show up now rather
		// than at the next scheduled backup.
		$test = $this->plugin->destinations()->test( $saved_id );
		if ( self::remember_host_key( $saved_id, $test ) ) {
			Notices::flash( 'success', __( 'Destination saved.', 'symelo-backups-and-migration' ) );
			Admin::redirect(
				Ui::url(
					array(
						'tab'         => 'destinations',
						'destination' => $saved_id,
					)
				) . '#symelo-host-key'
			);
		}
		if ( is_wp_error( $test ) ) {
			Notices::flash(
				'warning',
				sprintf(
					/* translators: %s: error message */
					__( 'Saved, but the connection test failed: %s', 'symelo-backups-and-migration' ),
					$test->get_error_message()
				)
			);
			Admin::to_tab( 'destinations', array( 'destination' => $saved_id ) );
		}
		Notices::flash( 'success', __( 'Destination saved and tested: backups can be stored there.', 'symelo-backups-and-migration' ) );
		Admin::to_tab( 'destinations' );
	}

	/**
	 * Remove a destination.
	 */
	public function handle_delete_destination(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_delete_destination' );

		$id = Request::id( 'destination' );
		if ( '' !== $id && 'local' !== $id && $this->plugin->destinations()->get( $id ) ) {
			$this->plugin->destinations()->delete( $id );
			delete_transient( self::host_key_transient( $id ) );
			Notices::flash( 'success', __( 'Destination removed. Backups stored there were not deleted.', 'symelo-backups-and-migration' ) );

			$used_by = array();
			foreach ( $this->plugin->schedules()->all() as $schedule ) {
				if ( in_array( $id, array_map( 'strval', (array) ( $schedule['destinations'] ?? array() ) ), true ) ) {
					$used_by[] = (string) ( $schedule['label'] ?? '' );
				}
			}
			if ( $used_by ) {
				/* translators: %s: list of schedule names */
				Notices::flash( 'warning', sprintf( __( 'These schedules still copy backups to it, which will fail: %s. Edit them and choose another destination.', 'symelo-backups-and-migration' ), implode( ', ', $used_by ) ) );
			}
		}
		Admin::to_tab( 'destinations' );
	}

	/**
	 * Turn a destination on or off.
	 */
	public function handle_toggle_destination(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_toggle_destination' );

		$id      = Request::id( 'destination' );
		$enabled = Request::flag( 'enabled' );
		$back    = 'edit' === Request::text( 'back', 10 ) ? array( 'destination' => $id ) : array();
		if ( '' === $id || ! $this->plugin->destinations()->set_enabled( $id, $enabled ) ) {
			Notices::flash( 'error', __( 'That destination doesn\'t exist any more.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations' );
		}
		Notices::flash( 'success', $enabled ? __( 'Destination turned on.', 'symelo-backups-and-migration' ) : __( 'Destination turned off. Schedules skip it until you turn it on again.', 'symelo-backups-and-migration' ) );
		Admin::to_tab( 'destinations', $back );
	}

	/**
	 * Test a destination.
	 */
	public function handle_test_destination(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_test_destination' );

		$id   = Request::id( 'destination' );
		$back = 'edit' === Request::text( 'back', 10 ) ? array( 'destination' => $id ) : array();
		if ( '' === $id || ! $this->plugin->destinations()->get( $id ) ) {
			Notices::flash( 'error', __( 'That destination doesn\'t exist any more.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations' );
		}

		$result = $this->plugin->destinations()->test( $id );
		if ( self::remember_host_key( $id, $result ) ) {
			Admin::redirect(
				Ui::url(
					array(
						'tab'         => 'destinations',
						'destination' => $id,
					)
				) . '#symelo-host-key'
			);
		}
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message */
			Notices::flash( 'error', sprintf( __( 'The test failed: %s', 'symelo-backups-and-migration' ), $result->get_error_message() ) );
		} else {
			Notices::flash( 'success', __( 'It works: a test file was uploaded and deleted again.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'destinations', $back );
	}

	/**
	 * Pin the SFTP host key that the last test of this user reported. The
	 * fingerprint comes from the server-side transient, never from the form.
	 */
	public function handle_trust_host_key(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_trust_host_key' );

		$id     = Request::id( 'destination' );
		$back   = array( 'destination' => $id );
		$key    = self::host_key_transient( $id );
		$seen   = '' !== $id ? get_transient( $key ) : false;
		$config = '' !== $id ? $this->plugin->destinations()->get( $id ) : null;
		delete_transient( $key );

		if ( ! is_array( $seen ) || empty( $seen['fingerprint'] ) || ( $config && 'sftp' !== $config->type() ) ) {
			Notices::flash( 'error', __( 'The reported host key has expired. Click "Test connection" to see it again.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations', $back );
		}

		$result = $this->plugin->destinations()->pin_host_key( $id, (string) $seen['fingerprint'] );
		if ( is_wp_error( $result ) ) {
			Notices::flash_error( $result, __( 'The host key wasn\'t saved:', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'destinations', $back );
		}

		// Now log in for real with the pinned key.
		$test = $this->plugin->destinations()->test( $id );
		if ( is_wp_error( $test ) ) {
			Notices::flash(
				'warning',
				sprintf(
					/* translators: %s: error message */
					__( 'The host key is saved, but the connection test failed: %s', 'symelo-backups-and-migration' ),
					$test->get_error_message()
				)
			);
		} else {
			Notices::flash( 'success', __( 'The host key is saved and the connection works. The plugin now refuses to connect if the server shows a different key.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'destinations', $back );
	}
}
