<?php
/**
 * Guide tab: the user guide (docs/user-guide.md) inside the plugin.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Guide tab: a contents sidebar with a search box, and the guide.
 *
 * Every tab is rendered on each load of the settings screen, so the HTML is
 * cached in a transient until the guide file, the renderer or the plugin
 * version changes.
 */
final class Guide {

	/**
	 * The guide, relative to the plugin folder.
	 */
	const FILE = 'docs/user-guide.md';

	/**
	 * Transient with the rendered guide.
	 */
	const CACHE = 'symelo_backups_guide';

	/**
	 * Render the tab.
	 */
	public function render_panel(): void {
		$guide = $this->load();

		if ( null === $guide ) {
			?>
			<div class="symelo-card">
				<h2><?php esc_html_e( 'User guide', 'symelo-backups-and-migration' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: %s: link to symelo.com */
						esc_html__( 'The user guide isn\'t included in this copy of the plugin. You can read it on %s.', 'symelo-backups-and-migration' ),
						'<a href="' . esc_url( SupportPage::website_url( 'guide-tab' ) ) . '" target="_blank" rel="noopener noreferrer">symelo.com</a>'
					);
					?>
				</p>
			</div>
			<?php
			return;
		}
		?>
		<div class="symelo-guide">
			<aside class="symelo-guide__aside">
				<div class="symelo-card symelo-guide__nav">
					<p class="symelo-guide__head">
						<span class="symelo-guide__title"><?php esc_html_e( 'User guide', 'symelo-backups-and-migration' ); ?></span>
						<span class="symelo-guide__version">
							<?php
							/* translators: %s: plugin version */
							echo esc_html( sprintf( __( 'Version %s', 'symelo-backups-and-migration' ), SYMELO_BACKUPS_VERSION ) );
							?>
						</span>
					</p>
					<div class="symelo-guide__find" hidden>
						<label class="screen-reader-text" for="symelo-find-in-guide"><?php esc_html_e( 'Find in this guide', 'symelo-backups-and-migration' ); ?></label>
						<input type="search" id="symelo-find-in-guide" placeholder="<?php esc_attr_e( 'Find in this guide', 'symelo-backups-and-migration' ); ?>" autocomplete="off" spellcheck="false">
					</div>
					<p class="symelo-guide__none" role="status" hidden><?php esc_html_e( 'No section mentions all of these words.', 'symelo-backups-and-migration' ); ?></p>
					<nav class="symelo-guide__toc" aria-label="<?php esc_attr_e( 'Guide contents', 'symelo-backups-and-migration' ); ?>">
						<?php $this->render_toc( $guide['toc'] ); ?>
					</nav>
				</div>
			</aside>
			<article class="symelo-card symelo-guide__body">
				<?php echo wp_kses( $guide['html'], GuideRenderer::allowed_html() ); ?>
			</article>
		</div>
		<?php
	}

	/**
	 * Contents: the h2 sections, each with its h3 subsections.
	 *
	 * @param array<int, array{level: int, id: string, text: string}> $toc Headings.
	 */
	private function render_toc( array $toc ): void {
		echo '<ol>';
		$open = false;
		$sub  = false;

		foreach ( $toc as $entry ) {
			if ( 3 === (int) $entry['level'] && $open ) {
				if ( ! $sub ) {
					echo '<ol>';
					$sub = true;
				}
				printf( '<li><a href="#%1$s">%2$s</a></li>', esc_attr( $entry['id'] ), esc_html( $entry['text'] ) );
				continue;
			}

			if ( $sub ) {
				echo '</ol>';
				$sub = false;
			}
			if ( $open ) {
				echo '</li>';
			}
			printf( '<li><a href="#%1$s">%2$s</a>', esc_attr( $entry['id'] ), esc_html( $entry['text'] ) );
			$open = true;
		}

		echo ( $sub ? '</ol>' : '' ) . ( $open ? '</li>' : '' ) . '</ol>';
	}

	/**
	 * The rendered guide: from the cache while the guide file, the renderer
	 * and the plugin version are unchanged, otherwise rendered and cached.
	 *
	 * @return array{key: string, html: string, toc: array<int, array{level: int, id: string, text: string}>}|null Null when there is no guide.
	 */
	private function load(): ?array {
		$file = SYMELO_BACKUPS_DIR . self::FILE;
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}

		$key = implode(
			'|',
			array(
				SYMELO_BACKUPS_VERSION,
				(string) filemtime( $file ),
				(string) filesize( $file ),
				(string) filemtime( __DIR__ . '/GuideRenderer.php' ),
			)
		);

		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && isset( $cached['key'], $cached['html'], $cached['toc'] ) && $key === $cached['key'] ) {
			return $cached;
		}

		$markdown = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file in the plugin folder.
		if ( false === $markdown || '' === trim( $markdown ) ) {
			return null;
		}

		$rendered = ( new GuideRenderer() )->render( $markdown );
		$guide    = array(
			'key'  => $key,
			'html' => wp_kses( $rendered['html'], GuideRenderer::allowed_html() ),
			'toc'  => $rendered['toc'],
		);
		set_transient( self::CACHE, $guide, WEEK_IN_SECONDS );

		return $guide;
	}
}
