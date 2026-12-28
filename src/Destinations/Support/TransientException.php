<?php
/**
 * A destination failure that may go away on its own.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Timeouts, rate limits (HTTP 429), server errors (5xx) and dropped
 * connections. Destinations catch it inside upload()/download() and return
 * their state, so the next slice tries again after a short pause; after too
 * many failures in a row they throw a plain \RuntimeException instead (see
 * AbstractDestination::transient()).
 *
 * It extends \RuntimeException, so code that doesn't know about it treats it
 * as a normal failure.
 */
final class TransientException extends \RuntimeException {
}
