<?php
/**
 * Parses the small XML documents storage APIs return.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * XML to nested arrays (SimpleXML, no network access, no DTDs).
 *
 * Shape: elements with text become strings, empty elements become empty
 * arrays, repeated elements become lists. Use items() and text() to read
 * values without caring which case applies.
 */
final class Xml {

	/**
	 * Parse a document. Returns array( root element name => contents ) or
	 * null when the body isn't XML (or contains a DTD, which we never need).
	 *
	 * @param string $body Response body.
	 * @return array<string, mixed>|null
	 */
	public static function parse( string $body ): ?array {
		$body = trim( $body );
		if ( '' === $body || '<' !== $body[0] || false !== stripos( $body, '<!DOCTYPE' ) || false !== stripos( $body, '<!ENTITY' ) || ! function_exists( 'simplexml_load_string' ) ) {
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( false === $xml ) {
			return null;
		}

		$data = json_decode( (string) wp_json_encode( $xml ), true );
		return array( $xml->getName() => is_array( $data ) ? $data : (string) $xml );
	}

	/**
	 * A value as a list of elements (a single element becomes a list of one).
	 *
	 * @param mixed $value Parsed value.
	 * @return array<int, mixed>
	 */
	public static function items( $value ): array {
		if ( null === $value || ( is_array( $value ) && ! $value ) ) {
			return array();
		}
		if ( is_array( $value ) && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			return $value;
		}
		return array( $value );
	}

	/**
	 * A value as text ('' for empty or nested elements).
	 *
	 * @param mixed $value Parsed value.
	 */
	public static function text( $value ): string {
		return is_string( $value ) || is_numeric( $value ) ? (string) $value : '';
	}

	/**
	 * Escape text for an XML element.
	 *
	 * @param string $text Text.
	 */
	public static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
