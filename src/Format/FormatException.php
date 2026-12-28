<?php
/**
 * Errors from the backup format code.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

/**
 * Raised for corrupt or tampered files, wrong passwords, database errors and
 * unsafe paths. Messages are plain text, safe to show to admins (escape them
 * on output).
 */
final class FormatException extends \RuntimeException {

	const CORRUPT        = 1;
	const WRONG_PASSWORD = 2;
	const DATABASE       = 3;
	const UNSAFE_PATH    = 4;
	const UNSUPPORTED    = 5;
	const IO             = 6;
}
