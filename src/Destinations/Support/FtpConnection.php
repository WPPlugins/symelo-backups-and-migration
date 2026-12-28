<?php
/**
 * One logged-in FTP session, whatever carries it.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * What the FTP destination needs from a transport: PHP's FTP extension for
 * FTP and explicit FTPS (FtpExtConnection). Paths are absolute paths on the
 * server ("/home/user/SymeloBackups/site/…").
 *
 * Problems that retrying may fix (no connection, timeouts, dropped
 * connections) are thrown as TransientException; problems that won't go away
 * by themselves (login refused, TLS refused) as \RuntimeException.
 * Failed transfers are returned, so the destination can decide.
 */
interface FtpConnection {

	/**
	 * Folder the login lands in ("/" when the server doesn't say).
	 *
	 * @throws \RuntimeException|TransientException When the server can't be reached or refuses the login.
	 */
	public function home(): string;

	/**
	 * Size of a remote file in bytes, or -1 when it is missing or the server
	 * can't tell (no SIZE command).
	 *
	 * @param string $path Absolute path.
	 * @throws \RuntimeException|TransientException When the connection fails.
	 */
	public function size( string $path ): int;

	/**
	 * Create a folder and its parents (mkdir -p).
	 *
	 * @param string $dir Absolute folder.
	 * @throws \RuntimeException When a folder can't be created.
	 */
	public function make_dirs( string $dir ): void;

	/**
	 * Send a local file from its current position to $path: from scratch
	 * when $offset is 0, otherwise appended to the $offset bytes already
	 * there. With $may_stop, the transfer ends cleanly at $deadline (after
	 * sending something), leaving a shorter file on the server.
	 *
	 * @param string   $path     Absolute path.
	 * @param resource $handle   Local file, positioned at $offset.
	 * @param int      $offset   Bytes already on the server.
	 * @param float    $deadline microtime(true) to stop by.
	 * @param bool     $may_stop Whether to stop at the deadline.
	 * @return array{status: string, error: string, resume_refused: bool} status: done, stopped or failed.
	 * @throws \RuntimeException|TransientException When the connection fails.
	 */
	public function put( string $path, $handle, int $offset, float $deadline, bool $may_stop ): array;

	/**
	 * Receive $path from byte $offset into a local file at its current
	 * position. With $may_stop, the transfer ends at $deadline.
	 *
	 * @param string   $path     Absolute path.
	 * @param resource $handle   Local file, positioned at $offset.
	 * @param int      $offset   Bytes already received.
	 * @param float    $deadline microtime(true) to stop by.
	 * @param bool     $may_stop Whether to stop at the deadline.
	 * @return array{status: string, error: string, resume_refused: bool} status: done, stopped or failed.
	 * @throws \RuntimeException|TransientException When the connection fails or the local file can't be written.
	 */
	public function get( string $path, $handle, int $offset, float $deadline, bool $may_stop ): array;

	/**
	 * Entries of a folder: MLSD facts (arrays with lowercase keys and the
	 * "name") or, from servers without MLSD, LIST lines (strings). [] when
	 * the folder doesn't exist.
	 *
	 * @param string $dir Absolute folder.
	 * @return array<int, array<string, string>|string>
	 * @throws \RuntimeException|TransientException When the connection fails.
	 */
	public function listing( string $dir ): array;

	/**
	 * Delete a file. Returns '' when the server confirmed it, otherwise its reply.
	 *
	 * @param string $path Absolute path.
	 * @throws \RuntimeException|TransientException When the connection fails.
	 */
	public function delete( string $path ): string;

	/**
	 * Log out and close the connection (errors are ignored).
	 */
	public function close(): void;
}
