<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PhpParser\Node\Name;
use function array_slice;
use function count;
use function explode;

final class FunctionNameCaseHelper
{

	/**
	 * Keeps the written form of the name (fully qualified, relative, or starting with an alias)
	 * and changes only the case. Returns null when the incorrect case comes from somewhere else,
	 * like from the `use` statement or from the prefix of a group use.
	 *
	 * @param string $calledName what $name resolves to, with the incorrect case
	 */
	public static function correctCase(Name $name, string $calledName, string $functionName): ?Name
	{
		$originalName = $name->getAttribute('originalName');
		if ($originalName instanceof Name) {
			$name = $originalName;
		}

		$parts = $name->getParts();
		$calledParts = explode('\\', $calledName);
		$functionParts = explode('\\', $functionName);
		$prefixLength = count($functionParts) - count($parts);
		$startsWithAlias = array_slice($calledParts, $prefixLength) !== $parts;
		if ($startsWithAlias) {
			$prefixLength++;
		}
		if (array_slice($calledParts, 0, $prefixLength) !== array_slice($functionParts, 0, $prefixLength)) {
			return null;
		}

		$correctParts = array_slice($functionParts, $prefixLength);
		if ($startsWithAlias) {
			$correctParts = [$parts[0], ...$correctParts];
		}
		if ($correctParts === []) {
			return null;
		}

		if ($name instanceof Name\FullyQualified) {
			return new Name\FullyQualified($correctParts);
		}
		if ($name instanceof Name\Relative) {
			return new Name\Relative($correctParts);
		}

		return new Name($correctParts);
	}

}
