<?php
/**
 * A step ran out of time before it had a result.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

/**
 * Thrown by methods that can't return a partial result (such as
 * TarReader::read_file()) when their deadline passes first. Nothing is
 * wrong with the data: the object that threw it is at a point where its
 * state() can be saved, and the same call continues from there in the next
 * request.
 */
final class DeadlineException extends \RuntimeException {
}
