<?php
/**
 * Errors from a cloud storage API.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * A failed API call. The message is plain text, safe to show to admins (no
 * tokens or upload URLs). Temporary failures (rate limits, server errors,
 * network problems) are retryable: transfers record them in their state and
 * try again in the next slice.
 */
final class ApiException extends \RuntimeException {

	private bool $retryable;
	private int $retry_after;

	/**
	 * Constructor.
	 *
	 * @param string $message     Message for admins.
	 * @param int    $status      HTTP status (0 when the server wasn't reached).
	 * @param bool   $retryable   Whether trying again later can succeed.
	 * @param int    $retry_after Seconds the provider asked us to wait (0 = no hint).
	 */
	public function __construct( string $message, int $status = 0, bool $retryable = false, int $retry_after = 0 ) {
		parent::__construct( $message, $status );
		$this->retryable   = $retryable;
		$this->retry_after = max( 0, $retry_after );
	}

	public function retryable(): bool {
		return $this->retryable;
	}

	public function retry_after(): int {
		return $this->retry_after;
	}

	/**
	 * HTTP status (0 when the server wasn't reached).
	 */
	public function status(): int {
		return (int) $this->getCode();
	}
}
