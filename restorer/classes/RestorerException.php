<?php
/**
 * An error the restorer shows to the person running it.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

/**
 * A plain-English message plus a hint about what to do next. Both are plain
 * text; the page escapes them on output.
 */
final class RestorerException extends \RuntimeException {

	private string $hint;

	/**
	 * Constructor.
	 *
	 * @param string $message What went wrong.
	 * @param string $hint    What to do about it ('' when there's nothing useful to add).
	 */
	public function __construct( string $message, string $hint = '' ) {
		parent::__construct( $message );
		$this->hint = $hint;
	}

	/**
	 * What to do next.
	 */
	public function hint(): string {
		return $this->hint;
	}
}
