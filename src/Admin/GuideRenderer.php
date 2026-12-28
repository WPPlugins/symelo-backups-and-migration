<?php
/**
 * Turns the user guide (docs/user-guide.md) into HTML for the Guide tab.
 *
 * A small, strict Markdown renderer for the subset the guide uses: ATX
 * headings, paragraphs, bullet and numbered lists (nested, with continuation
 * lines and paragraphs), GFM tables, fenced code, rules, and inline code,
 * bold, italic and links. Every piece of text is escaped, raw HTML in the
 * Markdown is shown as text, and only the tags in allowed_html() are produced.
 *
 * Heading IDs follow GitHub's slugs with a prefix, so the guide's own
 * "#section" links keep working and never collide with admin IDs.
 *
 * The same class ships in every Symelo plugin; only the namespace differs.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Markdown to HTML for the user guide.
 */
final class GuideRenderer {

	/**
	 * Prefix of every heading ID.
	 */
	const ID_PREFIX = 'symelo-guide-';

	/**
	 * Slugs handed out so far: slug => times seen (GitHub's duplicate rule).
	 *
	 * @var array<string, int>
	 */
	private array $slugs = array();

	/**
	 * Heading IDs in the rendered HTML.
	 *
	 * @var array<string, bool>
	 */
	private array $ids = array();

	/**
	 * Level 2 and 3 headings, for the contents sidebar.
	 *
	 * @var array<int, array{level: int, id: string, text: string}>
	 */
	private array $toc = array();

	/**
	 * Render the guide.
	 *
	 * Leaves out the guide's own title, the "For … version …" line and its
	 * hand-written "Contents" section: the Guide tab shows the plugin's
	 * version and builds the contents from the headings instead.
	 *
	 * @param string $markdown Markdown.
	 * @return array{html: string, toc: array<int, array{level: int, id: string, text: string}>}
	 */
	public function render( string $markdown ): array {
		$this->slugs = array();
		$this->ids   = array();
		$this->toc   = array();

		$markdown = str_replace( array( "\r\n", "\r", "\0", "\t" ), array( "\n", "\n", "\u{FFFD}", '    ' ), $markdown );
		if ( 0 === strncmp( $markdown, "\u{FEFF}", 3 ) ) {
			$markdown = substr( $markdown, 3 );
		}

		$lines = $this->strip_front_matter( explode( "\n", $markdown ) );
		$html  = $this->render_blocks( $this->parse_blocks( $lines ), false );

		return array(
			'html' => $this->resolve_links( $html ),
			'toc'  => $this->toc,
		);
	}

	/**
	 * Tags and attributes the renderer produces, for wp_kses().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$plain = array();
		$class = array( 'class' => true );
		$id    = array( 'id' => true );

		return array(
			'h2'     => $id,
			'h3'     => $id,
			'h4'     => $id,
			'p'      => $plain,
			'hr'     => $plain,
			'ul'     => $plain,
			'ol'     => array( 'start' => true ),
			'li'     => $plain,
			'strong' => $plain,
			'em'     => $plain,
			'code'   => $plain,
			'pre'    => array(
				'class'     => true,
				'data-lang' => true,
			),
			'a'      => array(
				'href'   => true,
				'class'  => true,
				'target' => true,
				'rel'    => true,
			),
			'div'    => array(
				'class'    => true,
				'tabindex' => true,
			),
			'table'  => $plain,
			'thead'  => $plain,
			'tbody'  => $plain,
			'tr'     => $plain,
			'th'     => array(
				'class' => true,
				'scope' => true,
			),
			'td'     => $class,
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Blocks
	 * ------------------------------------------------------------------
	 */

	/**
	 * Drop the title, the "For … version …" line and the "Contents"
	 * section. Their headings still count for duplicate slugs, as on GitHub.
	 *
	 * @param string[] $lines Lines.
	 * @return string[]
	 */
	private function strip_front_matter( array $lines ): array {
		$kept     = array();
		$fence    = '';
		$skipping = false;
		$preamble = true;

		foreach ( $lines as $line ) {
			// Code inside list items may be indented further than a top-level fence.
			if ( '' !== $fence ) {
				if ( preg_match( '/^\s*' . preg_quote( $fence[0], '/' ) . '{' . strlen( $fence ) . ',}\s*$/', $line ) ) {
					$fence = '';
				}
				if ( ! $skipping ) {
					$kept[] = $line;
				}
				continue;
			}

			$heading = $this->match_heading( $line );
			if ( $heading && $heading['level'] <= 2 ) {
				$skipping = false;

				if ( 1 === $heading['level'] && $preamble ) {
					$this->slug( $this->plain_text( $this->inline( $heading['text'] ) ) );
					continue;
				}
				if ( 2 === $heading['level'] ) {
					$preamble = false;
					if ( 0 === strcasecmp( $heading['text'], 'Contents' ) || 0 === strcasecmp( $heading['text'], 'Table of contents' ) ) {
						$this->slug( $heading['text'] );
						$skipping = true;
						continue;
					}
				}
			}

			if ( $skipping ) {
				continue;
			}

			if ( $preamble && preg_match( '/^For .+ version \d[0-9A-Za-z.+-]*\.?\s*$/', $line ) ) {
				continue;
			}

			if ( preg_match( '/^\s*(`{3,}|~{3,})/', $line, $m ) && ( '~' === $m[1][0] || false === strpos( substr( $line, strpos( $line, $m[1] ) + strlen( $m[1] ) ), '`' ) ) ) {
				$fence = $m[1];
			}
			$kept[] = $line;
		}

		return $kept;
	}

	/**
	 * Parse lines into blocks.
	 *
	 * Each block is either a paragraph ('p', inline HTML without the <p>,
	 * so tight lists can leave it out) or finished HTML ('html'). 'gap' says
	 * whether a blank line came before it.
	 *
	 * @param string[] $lines Lines, with any container indentation removed.
	 * @return array<int, array{type: string, html: string, gap: bool}>
	 */
	private function parse_blocks( array $lines ): array {
		$blocks = array();
		$count  = count( $lines );
		$gap    = false;
		$i      = 0;

		while ( $i < $count ) {
			$line = $lines[ $i ];

			if ( '' === trim( $line ) ) {
				$gap = true;
				++$i;
				continue;
			}

			$block = null;
			$fence = $this->match_fence( $line );

			if ( $fence ) {
				$block = $this->parse_fence( $lines, $i, $fence );
			} else {
				$heading = $this->match_heading( $line );
				if ( $heading ) {
					$block = $this->heading( $heading['level'], $heading['text'] );
					++$i;
				} elseif ( $this->is_rule( $line ) ) {
					$block = '<hr>';
					++$i;
				} elseif ( $this->starts_table( $lines, $i ) ) {
					$block = $this->parse_table( $lines, $i );
				} elseif ( $this->match_list_item( $line ) ) {
					$block = $this->parse_list( $lines, $i );
				}
			}

			if ( null !== $block ) {
				$blocks[] = array(
					'type' => 'html',
					'html' => $block,
					'gap'  => $gap,
				);
			} else {
				$blocks[] = array(
					'type' => 'p',
					'html' => $this->parse_paragraph( $lines, $i ),
					'gap'  => $gap,
				);
			}
			$gap = false;
		}

		return $blocks;
	}

	/**
	 * Join blocks into HTML.
	 *
	 * @param array<int, array{type: string, html: string, gap: bool}> $blocks Blocks.
	 * @param bool                                                     $tight  Leave out <p> around paragraphs (tight list items).
	 */
	private function render_blocks( array $blocks, bool $tight ): string {
		$html = '';
		foreach ( $blocks as $block ) {
			if ( 'p' === $block['type'] ) {
				$html .= $tight ? $block['html'] : '<p>' . $block['html'] . "</p>\n";
			} else {
				$html .= $block['html'] . "\n";
			}
		}
		return $tight ? rtrim( $html, "\n" ) : $html;
	}

	/**
	 * A paragraph: lines up to a blank line or the start of another block.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $i     Current line, moved past the paragraph.
	 */
	private function parse_paragraph( array $lines, int &$i ): string {
		$text  = array( trim( $lines[ $i ] ) );
		$count = count( $lines );
		++$i;

		while ( $i < $count && ! $this->interrupts_paragraph( $lines, $i ) ) {
			$text[] = trim( $lines[ $i ] );
			++$i;
		}

		return $this->inline( implode( "\n", $text ) );
	}

	/**
	 * Whether a line ends the paragraph before it.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $i     Line to check.
	 */
	private function interrupts_paragraph( array $lines, int $i ): bool {
		$line = $lines[ $i ];
		if ( '' === trim( $line ) || $this->match_fence( $line ) || $this->match_heading( $line ) || $this->is_rule( $line ) || $this->starts_table( $lines, $i ) ) {
			return true;
		}

		// As in CommonMark, a numbered list only interrupts a paragraph when it starts at 1.
		$item = $this->match_list_item( $line );
		return $item && ( ! $item['ordered'] || 1 === $item['start'] ) && '' !== trim( $item['content'] );
	}

	/**
	 * ATX heading.
	 *
	 * @param string $line Line.
	 * @return array{level: int, text: string}|null
	 */
	private function match_heading( string $line ): ?array {
		if ( ! preg_match( '/^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/', $line, $m ) ) {
			return null;
		}
		return array(
			'level' => strlen( $m[1] ),
			'text'  => isset( $m[2] ) ? trim( $m[2] ) : '',
		);
	}

	/**
	 * Heading with its prefixed GitHub-style ID. h2 and h3 go in the
	 * contents; deeper levels render as h4.
	 *
	 * @param int    $level Level (1-6).
	 * @param string $text  Markdown text.
	 */
	private function heading( int $level, string $text ): string {
		$level = max( 2, min( 4, $level ) );
		$html  = $this->inline( $text );
		$plain = $this->plain_text( $html );
		$id    = self::ID_PREFIX . $this->slug( $plain );

		$this->ids[ $id ] = true;
		if ( $level <= 3 ) {
			$this->toc[] = array(
				'level' => $level,
				'id'    => $id,
				'text'  => $plain,
			);
		}

		return sprintf( '<h%1$d id="%2$s">%3$s</h%1$d>', $level, $this->attr( $id ), $html );
	}

	/**
	 * GitHub's heading slug: lowercase, punctuation and symbols removed,
	 * each space a hyphen; repeats get -1, -2 and so on.
	 *
	 * @param string $text Heading text.
	 */
	private function slug( string $text ): string {
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $text ), 'UTF-8' ) : strtolower( trim( $text ) );
		$slug = str_replace( ' ', '-', (string) preg_replace( '/[^\p{L}\p{M}\p{N}\p{Pc}\- ]/u', '', $text ) );
		if ( '' === $slug ) {
			$slug = 'section';
		}

		$base = $slug;
		while ( isset( $this->slugs[ $slug ] ) ) {
			++$this->slugs[ $base ];
			$slug = $base . '-' . $this->slugs[ $base ];
		}
		$this->slugs[ $slug ] = 0;

		return $slug;
	}

	/**
	 * A thematic break: three or more -, * or _ on their own.
	 *
	 * @param string $line Line.
	 */
	private function is_rule( string $line ): bool {
		return (bool) preg_match( '/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/', $line );
	}

	/*
	 * ------------------------------------------------------------------
	 * Fenced code
	 * ------------------------------------------------------------------
	 */

	/**
	 * Opening code fence.
	 *
	 * @param string $line Line.
	 * @return array{indent: int, marker: string, lang: string}|null
	 */
	private function match_fence( string $line ): ?array {
		if ( ! preg_match( '/^( {0,3})(`{3,}|~{3,})[ \t]*([^`]*)$/', $line, $m ) ) {
			return null;
		}
		$info = preg_split( '/\s+/', trim( $m[3] ) );
		return array(
			'indent' => strlen( $m[1] ),
			'marker' => $m[2],
			'lang'   => (string) preg_replace( '/[^A-Za-z0-9_+-]/', '', is_array( $info ) ? (string) $info[0] : '' ),
		);
	}

	/**
	 * Whether a line closes a fence opened with $marker.
	 *
	 * @param string $line   Line.
	 * @param string $marker Opening marker, e.g. ```.
	 */
	private function closes_fence( string $line, string $marker ): bool {
		return (bool) preg_match( '/^ {0,3}' . preg_quote( $marker[0], '/' ) . '{' . strlen( $marker ) . ',}[ \t]*$/', $line );
	}

	/**
	 * Fenced code block. Runs to the closing fence or the end.
	 *
	 * @param string[]                                         $lines Lines.
	 * @param int                                              $i     Opening line, moved past the block.
	 * @param array{indent: int, marker: string, lang: string} $fence Opening fence.
	 */
	private function parse_fence( array $lines, int &$i, array $fence ): string {
		$code  = array();
		$count = count( $lines );
		++$i;

		while ( $i < $count && ! $this->closes_fence( $lines[ $i ], $fence['marker'] ) ) {
			$line   = $lines[ $i ];
			$strip  = min( $fence['indent'], strlen( $line ) - strlen( ltrim( $line, ' ' ) ) );
			$code[] = (string) substr( $line, $strip );
			++$i;
		}
		++$i;

		return sprintf(
			'<pre class="symelo-guide__code"%1$s><code>%2$s</code></pre>',
			'' !== $fence['lang'] ? ' data-lang="' . $this->attr( $fence['lang'] ) . '"' : '',
			$this->text( implode( "\n", $code ) )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Lists
	 * ------------------------------------------------------------------
	 */

	/**
	 * List item marker.
	 *
	 * @param string $line Line.
	 * @return array{indent: int, ordered: bool, marker: string, start: int, offset: int, content: string}|null
	 */
	private function match_list_item( string $line ): ?array {
		if ( ! preg_match( '/^( {0,3})([-+*]|(\d{1,9})([.)]))( +|$)(.*)$/', $line, $m ) ) {
			return null;
		}

		$indent  = strlen( $m[1] );
		$ordered = '' !== $m[3];
		$spaces  = strlen( $m[5] );
		$content = $m[6];

		// Five or more spaces would be indented code; treat the extra as content.
		if ( $spaces > 4 ) {
			$content = str_repeat( ' ', $spaces - 1 ) . $content;
			$spaces  = 1;
		}

		return array(
			'indent'  => $indent,
			'ordered' => $ordered,
			'marker'  => $ordered ? $m[4] : $m[2],
			'start'   => $ordered ? (int) $m[3] : 1,
			'offset'  => $indent + strlen( $m[2] ) + max( 1, $spaces ),
			'content' => $content,
		);
	}

	/**
	 * Leading spaces of a line.
	 *
	 * @param string $line Line.
	 */
	private function indent( string $line ): int {
		return strlen( $line ) - strlen( ltrim( $line, ' ' ) );
	}

	/**
	 * A bullet or numbered list with its items.
	 *
	 * Lines indented to the item's content belong to it. A list marker
	 * indented further than the item's own marker starts a nested list even
	 * when it's indented less than the content (2 spaces under "1."), and a
	 * plain line right after the item's text continues it.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $i     First item, moved past the list.
	 */
	private function parse_list( array $lines, int &$i ): string {
		$count = count( $lines );
		$first = (array) $this->match_list_item( $lines[ $i ] );
		$items = array();
		$loose = false;
		$item  = $first;

		while ( $item ) {
			$body = array( $item['content'] );
			++$i;

			while ( $i < $count ) {
				$line   = $lines[ $i ];
				$indent = $this->indent( $line );

				if ( '' === trim( $line ) ) {
					$body[] = '';
					++$i;
					continue;
				}

				$marker = $this->match_list_item( $line );
				if ( $indent >= $item['offset'] || ( $marker && $indent > $item['indent'] ) ) {
					$body[] = (string) substr( $line, min( $indent, $item['offset'] ) );
					++$i;
					continue;
				}

				// Lazy continuation of the item's last paragraph.
				$last = end( $body );
				if ( '' !== $last && ! $marker && ! $this->interrupts_paragraph( $lines, $i ) && ! $this->match_fence( (string) $last ) ) {
					$body[] = trim( $line );
					++$i;
					continue;
				}

				break;
			}

			// Blank lines at the end separate this item from the next one.
			$trailing = 0;
			$size     = count( $body );
			while ( $size > 1 && '' === $body[ $size - 1 ] ) {
				array_pop( $body );
				--$size;
				++$trailing;
			}

			$blocks = $this->parse_blocks( $body );
			foreach ( $blocks as $index => $block ) {
				if ( $index > 0 && $block['gap'] ) {
					$loose = true;
				}
			}

			$items[] = $blocks;

			$next = $i < $count ? $this->match_list_item( $lines[ $i ] ) : null;
			if ( ! $next || $next['ordered'] !== $first['ordered'] || $next['marker'] !== $first['marker'] ) {
				// The list ends here; blank lines before what follows belong to the parent.
				$i -= $trailing;
				break;
			}
			if ( $trailing > 0 ) {
				$loose = true;
			}
			$item = $next;
		}

		$html = '';
		foreach ( $items as $blocks ) {
			$html .= '<li>' . $this->render_blocks( $blocks, ! $loose ) . "</li>\n";
		}

		if ( $first['ordered'] ) {
			return ( 1 !== $first['start'] ? '<ol start="' . $first['start'] . '">' : '<ol>' ) . "\n" . $html . '</ol>';
		}
		return "<ul>\n" . $html . '</ul>';
	}

	/*
	 * ------------------------------------------------------------------
	 * Tables
	 * ------------------------------------------------------------------
	 */

	/**
	 * Whether a GFM table starts here: a header row, then a delimiter row
	 * with as many cells.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $i     Line to check.
	 */
	private function starts_table( array $lines, int $i ): bool {
		if ( ! isset( $lines[ $i + 1 ] ) || false === strpos( $lines[ $i ], '|' ) || $this->indent( $lines[ $i ] ) > 3 ) {
			return false;
		}
		$align = $this->table_alignments( $lines[ $i + 1 ] );
		return null !== $align && count( $align ) === count( $this->table_cells( $lines[ $i ] ) );
	}

	/**
	 * Alignments from a delimiter row (|---|:---:|), or null if it isn't one.
	 *
	 * @param string $line Line.
	 * @return string[]|null
	 */
	private function table_alignments( string $line ): ?array {
		if ( false === strpos( $line, '-' ) || ! preg_match( '/^ {0,3}\|?[ \t]*:?-+:?[ \t]*(\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/', $line ) ) {
			return null;
		}
		if ( false === strpos( $line, '|' ) ) {
			return null;
		}

		$align = array();
		foreach ( $this->table_cells( $line ) as $cell ) {
			$left    = ':' === substr( $cell, 0, 1 );
			$right   = ':' === substr( $cell, -1 );
			$align[] = $left && $right ? 'center' : ( $right ? 'right' : ( $left ? 'left' : '' ) );
		}
		return $align;
	}

	/**
	 * Cells of a table row. "\|" is a literal pipe, also inside code.
	 *
	 * @param string $line Row.
	 * @return string[]
	 */
	private function table_cells( string $line ): array {
		$line = trim( $line );
		if ( '|' === substr( $line, 0, 1 ) ) {
			$line = substr( $line, 1 );
		}
		if ( '|' === substr( $line, -1 ) && '\\|' !== substr( $line, -2 ) ) {
			$line = substr( $line, 0, -1 );
		}

		$cells   = array();
		$current = '';
		$length  = strlen( $line );
		for ( $c = 0; $c < $length; $c++ ) {
			$char = $line[ $c ];
			if ( '\\' === $char && $c + 1 < $length && '|' === $line[ $c + 1 ] ) {
				$current .= '|';
				++$c;
			} elseif ( '|' === $char ) {
				$cells[] = trim( $current );
				$current = '';
			} else {
				$current .= $char;
			}
		}
		$cells[] = trim( $current );

		return $cells;
	}

	/**
	 * GFM table, wrapped so it scrolls sideways on its own.
	 *
	 * @param string[] $lines Lines.
	 * @param int      $i     Header row, moved past the table.
	 */
	private function parse_table( array $lines, int &$i ): string {
		$align   = (array) $this->table_alignments( $lines[ $i + 1 ] );
		$columns = count( $align );
		$header  = $this->table_cells( $lines[ $i ] );
		$count   = count( $lines );
		$i      += 2;

		$html = '<div class="symelo-guide__table" tabindex="0"><table><thead><tr>';
		foreach ( $header as $c => $cell ) {
			$html .= '<th scope="col"' . $this->align_class( $align[ $c ] ) . '>' . $this->inline( $cell ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		while ( $i < $count && '' !== trim( $lines[ $i ] ) && false !== strpos( $lines[ $i ], '|' ) && ! $this->match_fence( $lines[ $i ] ) && ! $this->match_heading( $lines[ $i ] ) ) {
			$cells = array_pad( array_slice( $this->table_cells( $lines[ $i ] ), 0, $columns ), $columns, '' );
			$html .= '<tr>';
			foreach ( $cells as $c => $cell ) {
				$html .= '<td' . $this->align_class( $align[ $c ] ) . '>' . $this->inline( $cell ) . '</td>';
			}
			$html .= '</tr>';
			++$i;
		}

		return $html . '</tbody></table></div>';
	}

	/**
	 * Class attribute for a column alignment.
	 *
	 * @param string $align left, center, right or ''.
	 */
	private function align_class( string $align ): string {
		return '' !== $align ? ' class="symelo-guide__align-' . $align . '"' : '';
	}

	/*
	 * ------------------------------------------------------------------
	 * Inline
	 * ------------------------------------------------------------------
	 */

	/**
	 * Inline Markdown: code spans, backslash escapes, entities, links,
	 * then emphasis by CommonMark's delimiter rules. Everything else is text.
	 *
	 * @param string $text Markdown.
	 */
	private function inline( string $text ): string {
		$nodes  = array();
		$buffer = '';
		$length = strlen( $text );
		$i      = 0;

		while ( $i < $length ) {
			$char = $text[ $i ];

			if ( '\\' === $char && $i + 1 < $length && false !== strpos( '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~', $text[ $i + 1 ] ) ) {
				$buffer .= $text[ $i + 1 ];
				$i      += 2;
				continue;
			}

			if ( '`' === $char ) {
				$run = strspn( $text, '`', $i );
				$end = $this->code_span_end( $text, $i + $run, $run );
				if ( null === $end ) {
					$buffer .= str_repeat( '`', $run );
				} else {
					$this->flush( $nodes, $buffer );
					$nodes[] = array( 'html', '<code>' . $this->text( $this->code_span( substr( $text, $i + $run, $end - $i - $run ) ) ) . '</code>' );
					$run    += $end - $i;
				}
				$i += $run;
				continue;
			}

			if ( '&' === $char && preg_match( '/\G&(?:#[xX][0-9a-fA-F]{1,6}|#[0-9]{1,7}|[A-Za-z][A-Za-z0-9]{1,31});/', $text, $m, 0, $i ) ) {
				$decoded = html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$buffer .= $decoded;
				$i      += strlen( $m[0] );
				continue;
			}

			if ( '[' === $char ) {
				$link = $this->match_link( $text, $i );
				if ( $link ) {
					$this->flush( $nodes, $buffer );
					$nodes[] = array( 'html', $this->link( $link['label'], $link['url'] ) );
					$i       = $link['end'];
					continue;
				}
			}

			if ( '*' === $char || '_' === $char ) {
				$this->flush( $nodes, $buffer );
				$run     = strspn( $text, $char, $i );
				$nodes[] = $this->delimiter( $text, $i, $run );
				$i      += $run;
				continue;
			}

			$buffer .= $char;
			++$i;
		}
		$this->flush( $nodes, $buffer );

		return $this->emphasis( $nodes );
	}

	/**
	 * Move buffered text into the node list.
	 *
	 * @param array<int, array<int, mixed>> $nodes  Nodes.
	 * @param string                        $buffer Text, emptied.
	 */
	private function flush( array &$nodes, string &$buffer ): void {
		if ( '' !== $buffer ) {
			$nodes[] = array( 'text', $buffer );
			$buffer  = '';
		}
	}

	/**
	 * Where the code span closes: the next run of exactly $run backticks.
	 *
	 * @param string $text  Text.
	 * @param int    $from  Offset after the opening run.
	 * @param int    $run   Length of the opening run.
	 */
	private function code_span_end( string $text, int $from, int $run ): ?int {
		$length = strlen( $text );
		while ( $from < $length ) {
			$next = strpos( $text, '`', $from );
			if ( false === $next ) {
				return null;
			}
			$found = strspn( $text, '`', $next );
			if ( $found === $run ) {
				return $next;
			}
			$from = $next + $found;
		}
		return null;
	}

	/**
	 * Code span content: line breaks become spaces, and one space is
	 * stripped from both ends when both have one.
	 *
	 * @param string $code Raw content.
	 */
	private function code_span( string $code ): string {
		$code = str_replace( "\n", ' ', $code );
		if ( strlen( $code ) > 2 && ' ' === $code[0] && ' ' === substr( $code, -1 ) && '' !== trim( $code ) ) {
			$code = substr( $code, 1, -1 );
		}
		return $code;
	}

	/**
	 * A delimiter run of * or _ with CommonMark's flanking rules.
	 *
	 * @param string $text Text.
	 * @param int    $i    Offset of the run.
	 * @param int    $run  Length.
	 * @return array<int, mixed> ['delim', char, count, original count, can open, can close]
	 */
	private function delimiter( string $text, int $i, int $run ): array {
		$char   = $text[ $i ];
		$before = $this->char_before( $text, $i );
		$after  = $this->char_after( $text, $i + $run );

		$space_before = '' === $before || (bool) preg_match( '/^\s$/u', $before );
		$space_after  = '' === $after || (bool) preg_match( '/^\s$/u', $after );
		$punct_before = ! $space_before && (bool) preg_match( '/^[\p{P}\p{S}]$/u', $before );
		$punct_after  = ! $space_after && (bool) preg_match( '/^[\p{P}\p{S}]$/u', $after );

		$left  = ! $space_after && ( ! $punct_after || $space_before || $punct_before );
		$right = ! $space_before && ( ! $punct_before || $space_after || $punct_after );

		if ( '*' === $char ) {
			$open  = $left;
			$close = $right;
		} else {
			$open  = $left && ( ! $right || $punct_before );
			$close = $right && ( ! $left || $punct_after );
		}

		return array( 'delim', $char, $run, $run, $open, $close );
	}

	/**
	 * The UTF-8 character before an offset ('' at the start).
	 *
	 * @param string $text Text.
	 * @param int    $i    Offset.
	 */
	private function char_before( string $text, int $i ): string {
		$start = $i - 1;
		while ( $start > 0 && 0x80 === ( ord( $text[ $start ] ) & 0xC0 ) ) {
			--$start;
		}
		return $start >= 0 ? substr( $text, $start, $i - $start ) : '';
	}

	/**
	 * The UTF-8 character at an offset ('' at the end).
	 *
	 * @param string $text Text.
	 * @param int    $i    Offset.
	 */
	private function char_after( string $text, int $i ): string {
		if ( $i >= strlen( $text ) ) {
			return '';
		}
		return preg_match( '/\G./us', $text, $m, 0, $i ) ? $m[0] : $text[ $i ];
	}

	/**
	 * Inline link [label](url "title") starting at $i.
	 *
	 * @param string $text Text.
	 * @param int    $i    Offset of "[".
	 * @return array{label: string, url: string, end: int}|null
	 */
	private function match_link( string $text, int $i ): ?array {
		$length = strlen( $text );
		$depth  = 0;
		$close  = null;

		for ( $c = $i; $c < $length; $c++ ) {
			$char = $text[ $c ];
			if ( '\\' === $char ) {
				++$c;
			} elseif ( '`' === $char ) {
				$run = strspn( $text, '`', $c );
				$end = $this->code_span_end( $text, $c + $run, $run );
				$c   = null === $end ? $c + $run - 1 : $end + $run - 1;
			} elseif ( '[' === $char ) {
				++$depth;
			} elseif ( ']' === $char && 0 === --$depth ) {
				$close = $c;
				break;
			}
		}

		if ( null === $close || ! preg_match( '/\G\(\s*(<[^<>\n]*>|(?:[^\s()\\\\]|\\\\.|\([^\s()]*\))*)(?:\s+("[^"]*"|\'[^\']*\'))?\s*\)/', $text, $m, 0, $close + 1 ) ) {
			return null;
		}

		$url = $m[1];
		if ( '<' === substr( $url, 0, 1 ) ) {
			$url = substr( $url, 1, -1 );
		}

		return array(
			'label' => substr( $text, $i + 1, $close - $i - 1 ),
			'url'   => html_entity_decode( (string) preg_replace( '/\\\\([[:punct:]])/', '$1', $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'end'   => $close + 1 + strlen( $m[0] ),
		);
	}

	/**
	 * A link. "#section" links point at the prefixed heading IDs (and are
	 * checked once the whole guide is rendered), web links open in a new
	 * tab, and anything else (relative or mailto: links) stays plain text.
	 *
	 * @param string $label Markdown label.
	 * @param string $url   Destination.
	 */
	private function link( string $label, string $url ): string {
		$inner = $this->inline( $label );

		if ( '#' === substr( $url, 0, 1 ) ) {
			$slug = rawurldecode( substr( $url, 1 ) );
			return '<a href="#' . $this->attr( self::ID_PREFIX . $slug ) . '">' . $inner . '</a>';
		}

		if ( preg_match( '#^https?://#i', $url ) ) {
			$href = esc_url( $url, array( 'http', 'https' ) );
			if ( '' !== $href ) {
				return '<a href="' . $href . '" class="symelo-guide__external" target="_blank" rel="noopener noreferrer">' . $inner . '</a>';
			}
		}

		return $inner;
	}

	/**
	 * Point internal links at the heading IDs; links to headings that
	 * don't exist (GitHub is case-insensitive here) become plain text.
	 *
	 * @param string $html HTML.
	 */
	private function resolve_links( string $html ): string {
		$prefix = preg_quote( $this->attr( self::ID_PREFIX ), '/' );
		return (string) preg_replace_callback(
			'/<a href="#(' . $prefix . '[^"]*)">(.*?)<\/a>/s',
			function ( array $m ): string {
				$id = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( ! isset( $this->ids[ $id ] ) ) {
					$id = function_exists( 'mb_strtolower' ) ? mb_strtolower( $id, 'UTF-8' ) : strtolower( $id );
				}
				if ( ! isset( $this->ids[ $id ] ) ) {
					return $m[2];
				}
				return '<a href="#' . $this->attr( $id ) . '">' . $m[2] . '</a>';
			},
			$html
		);
	}

	/**
	 * Process emphasis (CommonMark's algorithm, simplified: delimiters
	 * between a matched pair turn into text) and return the HTML.
	 *
	 * @param array<int, array<int, mixed>> $nodes Text, HTML and delimiter nodes.
	 */
	private function emphasis( array $nodes ): string {
		$i = 0;
		while ( isset( $nodes[ $i ] ) ) {
			$closer = $nodes[ $i ];
			if ( 'delim' !== $closer[0] || ! $closer[5] || $closer[2] < 1 ) {
				++$i;
				continue;
			}

			$found = -1;
			for ( $j = $i - 1; $j >= 0; $j-- ) {
				$opener = $nodes[ $j ];
				if ( 'delim' !== $opener[0] || $opener[1] !== $closer[1] || ! $opener[4] || $opener[2] < 1 ) {
					continue;
				}
				// The "multiple of 3" rule.
				if ( ( $opener[5] || $closer[4] ) && 0 === ( $opener[3] + $closer[3] ) % 3 && ( 0 !== $opener[3] % 3 || 0 !== $closer[3] % 3 ) ) {
					continue;
				}
				$found = $j;
				break;
			}

			if ( $found < 0 ) {
				++$i;
				continue;
			}

			$use   = $nodes[ $found ][2] >= 2 && $closer[2] >= 2 ? 2 : 1;
			$tag   = 2 === $use ? 'strong' : 'em';
			$inner = $this->render_nodes( array_slice( $nodes, $found + 1, $i - $found - 1 ) );

			$nodes[ $found ][2] -= $use;
			$nodes[ $i ][2]     -= $use;
			array_splice( $nodes, $found + 1, $i - $found - 1, array( array( 'html', '<' . $tag . '>' . $inner . '</' . $tag . '>' ) ) );
			$i = $found + 2;
		}

		return $this->render_nodes( $nodes );
	}

	/**
	 * HTML of a node list. Unmatched delimiters are text.
	 *
	 * @param array<int, array<int, mixed>> $nodes Nodes.
	 */
	private function render_nodes( array $nodes ): string {
		$html = '';
		foreach ( $nodes as $node ) {
			if ( 'html' === $node[0] ) {
				$html .= $node[1];
			} elseif ( 'text' === $node[0] ) {
				$html .= $this->text( $node[1] );
			} else {
				$html .= $this->text( str_repeat( $node[1], $node[2] ) );
			}
		}
		return $html;
	}

	/*
	 * ------------------------------------------------------------------
	 * Escaping
	 * ------------------------------------------------------------------
	 */

	/**
	 * Escape text. Unlike esc_html(), existing entities are escaped too, so
	 * "&lt;" in a code span shows as written.
	 *
	 * @param string $text Text.
	 */
	private function text( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escape an attribute value.
	 *
	 * @param string $value Value.
	 */
	private function attr( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Text content of rendered inline HTML.
	 *
	 * @param string $html HTML.
	 */
	private function plain_text( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
