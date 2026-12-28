<?php
/**
 * Plain text of exception messages.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Code that runs inside WordPress escapes exception messages with esc_html()
 * where it throws them. Job files and logs, WP-CLI output, notification
 * emails and the JSON the admin screen shows with textContent are plain
 * text, so messages are turned back into plain text when they're caught.
 * HTML output escapes them again (esc_html() doesn't double-encode).
 */
final class Message {

	/**
	 * Plain text of a message that may be HTML-escaped.
	 *
	 * @param string $message Message.
	 */
	public static function plain( string $message ): string {
		return wp_specialchars_decode( $message, ENT_QUOTES );
	}

	/**
	 * Plain text of an exception's message.
	 *
	 * @param \Throwable $e Exception.
	 */
	public static function of( \Throwable $e ): string {
		return self::plain( $e->getMessage() );
	}
}
