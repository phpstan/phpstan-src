<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\AnalysedCodeException;
use PHPStan\BetterReflection\NodeCompiler\Exception\UnableToCompileNode;
use PHPStan\BetterReflection\Reflection\Exception\CircularReference;
use PHPStan\BetterReflection\Reflector\Exception\IdentifierNotFound;
use function sprintf;

/**
 * Turns an exception that the analysed code can cause into the error reported for it,
 * with the stack trace as metadata.
 */
final class AnalysisExceptionErrorFactory
{

	public static function create(
		AnalysedCodeException|IdentifierNotFound|UnableToCompileNode|CircularReference $e,
		string $file,
		?int $line,
	): Error
	{
		if ($e instanceof AnalysedCodeException) {
			$error = (new Error($e->getMessage(), $file, $line, $e, tip: $e->getTip()))
				->withIdentifier('phpstan.internal');
		} elseif ($e instanceof IdentifierNotFound) {
			$error = (new Error(sprintf('Reflection error: %s not found.', $e->getIdentifier()->getName()), $file, $line, $e, tip: 'Learn more at https://phpstan.org/user-guide/discovering-symbols'))
				->withIdentifier('phpstan.reflection');
		} else {
			$error = (new Error(sprintf('Reflection error: %s', $e->getMessage()), $file, $line, $e))
				->withIdentifier('phpstan.reflection');
		}

		return $error->withMetadata([
			InternalError::STACK_TRACE_METADATA_KEY => InternalError::prepareTrace($e),
			InternalError::STACK_TRACE_AS_STRING_METADATA_KEY => $e->getTraceAsString(),
		]);
	}

}
