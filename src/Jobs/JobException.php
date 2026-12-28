<?php
/**
 * A job failure with a message for admins.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by job handlers when a job can't continue. The message is shown to
 * admins as the job's error (plain text, translated, escaped on output).
 */
final class JobException extends \RuntimeException {
}
