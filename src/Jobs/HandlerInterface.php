<?php
/**
 * Contract for the code that does the work of one job type.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * A job handler works in slices: run() does as much as it can before the
 * context's deadline, keeps its progress in the context's state and returns
 * whether the job is finished. It is called again in the next slice
 * (possibly in another PHP request) until it returns true.
 *
 * Throw JobException with a message for admins when the job can't
 * continue; abort() then removes partial output.
 */
interface HandlerInterface {

	/**
	 * Work until the deadline.
	 *
	 * @param Context $context Job context.
	 * @return bool True when the job is finished.
	 */
	public function run( Context $context ): bool;

	/**
	 * Clean up after a failure or cancellation (partial files and folders).
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void;
}
