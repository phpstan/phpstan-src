<?php declare(strict_types = 1);

namespace PHPStan\Turbo;

use Error;

/**
 * Thrown by the turbo extension's recursion watchdog into a call stack that
 * grew past TurboExtensionEnabler::RECURSION_FRAMES_LIMIT frames, before the
 * recursion exhausts the memory limit. Its trace holds only the innermost
 * and the outermost frames.
 *
 * An Error, not an Exception, so that the catch (Exception) blocks of the
 * code it unwinds let it through.
 */
final class InfiniteRecursionError extends Error
{

}
