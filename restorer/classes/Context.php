<?php
/**
 * What the restorer knows about the current request.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

/**
 * Mode, location and secrets of an authenticated request.
 */
final class Context {

	/**
	 * Restore or recovery.
	 *
	 * @var string
	 */
	public string $mode;

	/**
	 * Folder of the entry script (the restorer folder, or the folder the recovery file is in).
	 *
	 * @var string
	 */
	public string $base;

	/**
	 * File name of the entry script.
	 *
	 * @var string
	 */
	public string $script;

	/**
	 * Working files.
	 *
	 * @var Store
	 */
	public Store $store;

	/**
	 * Key for the encrypted state.
	 *
	 * @var string
	 */
	public string $key;

	/**
	 * The decrypted plan.
	 *
	 * @var array<string, mixed>
	 */
	public array $plan;

	/**
	 * WordPress, for restores that run inside it (null for the recovery file).
	 *
	 * @var Host|null
	 */
	public ?Host $host = null;

	/**
	 * Constructor.
	 *
	 * @param string               $mode   Mode.
	 * @param string               $base   Folder of the entry script.
	 * @param string               $script Entry script file name.
	 * @param Store                $store  Working files.
	 * @param string               $key    State key.
	 * @param array<string, mixed> $plan   Plan or package.
	 * @param Host|null            $host   WordPress, when the restore runs inside it.
	 */
	public function __construct( string $mode, string $base, string $script, Store $store, string $key, array $plan, ?Host $host = null ) {
		$this->mode   = $mode;
		$this->base   = Fs::untrail( Fs::normalize( $base ) );
		$this->script = $script;
		$this->store  = $store;
		$this->key    = $key;
		$this->plan   = $plan;
		$this->host   = $host;
	}
}
