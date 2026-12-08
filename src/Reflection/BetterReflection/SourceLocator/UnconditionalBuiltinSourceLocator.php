<?php declare(strict_types = 1);

namespace PHPStan\Reflection\BetterReflection\SourceLocator;

use Override;
use PHPStan\BetterReflection\Identifier\Identifier;
use PHPStan\BetterReflection\Identifier\IdentifierType;
use PHPStan\BetterReflection\Reflection\Reflection;
use PHPStan\BetterReflection\Reflector\Reflector;
use PHPStan\BetterReflection\SourceLocator\Type\SourceLocator;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\SignatureMap\UnconditionalBuiltinProvider;

/**
 * Locates the built-in functions and classes that every build of the configured PHP version
 * has, ahead of the userland source locators. A userland declaration of such a name can never
 * be the one that runs - it is either a fallback behind a function_exists() or PHP_VERSION_ID
 * check, or a "Cannot redeclare" fatal error - but its signature would otherwise win, like the
 * untyped str_starts_with() fallback that mpdf/mpdf ships.
 *
 * A userland fallback of a built-in that a build can lack, like one of mbstring, is still
 * located by the userland source locators, as it can be the one that runs.
 */
final class UnconditionalBuiltinSourceLocator implements SourceLocator
{

	public function __construct(
		private SourceLocator $builtinSourceLocator,
		private UnconditionalBuiltinProvider $unconditionalBuiltinProvider,
		private PhpVersion $phpVersion,
	)
	{
	}

	#[Override]
	public function locateIdentifier(Reflector $reflector, Identifier $identifier): ?Reflection
	{
		if ($identifier->isFunction()) {
			$sinceVersionId = $this->unconditionalBuiltinProvider->getFunctionSinceVersionId($identifier->getName());
		} elseif ($identifier->isClass()) {
			$sinceVersionId = $this->unconditionalBuiltinProvider->getClassSinceVersionId($identifier->getName());
		} else {
			return null;
		}

		if ($sinceVersionId === null || $this->phpVersion->getVersionId() < $sinceVersionId) {
			return null;
		}

		return $this->builtinSourceLocator->locateIdentifier($reflector, $identifier);
	}

	#[Override]
	public function locateIdentifiersByType(Reflector $reflector, IdentifierType $identifierType): array
	{
		return [];
	}

}
