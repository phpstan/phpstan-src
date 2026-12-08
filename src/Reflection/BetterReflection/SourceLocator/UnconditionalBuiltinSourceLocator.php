<?php declare(strict_types = 1);

namespace PHPStan\Reflection\BetterReflection\SourceLocator;

use Override;
use PHPStan\BetterReflection\Identifier\Identifier;
use PHPStan\BetterReflection\Identifier\IdentifierType;
use PHPStan\BetterReflection\Reflection\Reflection;
use PHPStan\BetterReflection\Reflector\Reflector;
use PHPStan\BetterReflection\SourceLocator\Type\SourceLocator;
use PHPStan\File\FileReader;
use PHPStan\Php\PhpVersion;
use PHPStan\Php8StubsMap;
use function preg_match;
use function str_starts_with;
use function strtolower;

/**
 * Locates the built-in functions and classes that every build of the configured PHP version
 * has, ahead of the userland source locators. A userland declaration of such a name can never
 * be the one that runs - it is either a fallback behind a function_exists() or PHP_VERSION_ID
 * check, or a "Cannot redeclare" fatal error - but its signature would otherwise win, like the
 * untyped str_starts_with() fallback that mpdf/mpdf ships.
 *
 * A build can leave out an optional extension like mbstring or intl, and functions like
 * symlink() or glob() are compiled only under a preprocessor condition, so a userland fallback
 * of those can be the one that runs and is still located by the userland source locators.
 */
final class UnconditionalBuiltinSourceLocator implements SourceLocator
{

	private const STUBS_DIRECTORY = __DIR__ . '/../../../../vendor/phpstan/php-8-stubs/';

	/**
	 * The engine and the extensions php-src compiles into every build, which no configure
	 * option leaves out.
	 */
	private const UNCONDITIONAL_STUB_DIRECTORIES = [
		'stubs/Zend/',
		'stubs/ext/date/',
		'stubs/ext/hash/',
		'stubs/ext/json/',
		'stubs/ext/pcre/',
		'stubs/ext/random/',
		'stubs/ext/reflection/',
		'stubs/ext/spl/',
		'stubs/ext/standard/',
		'stubs/ext/uri/',
	];

	private ?Php8StubsMap $map = null;

	/** @var array<string, bool> */
	private array $unconditionalStubs = [];

	public function __construct(
		private SourceLocator $builtinSourceLocator,
		private PhpVersion $phpVersion,
	)
	{
	}

	#[Override]
	public function locateIdentifier(Reflector $reflector, Identifier $identifier): ?Reflection
	{
		if (!$this->isUnconditionalBuiltin($identifier)) {
			return null;
		}

		return $this->builtinSourceLocator->locateIdentifier($reflector, $identifier);
	}

	#[Override]
	public function locateIdentifiersByType(Reflector $reflector, IdentifierType $identifierType): array
	{
		return [];
	}

	private function isUnconditionalBuiltin(Identifier $identifier): bool
	{
		if ($this->phpVersion->getVersionId() < 80000) {
			return false;
		}

		$this->map ??= new Php8StubsMap($this->phpVersion->getVersionId());
		$name = strtolower($identifier->getName());
		if ($identifier->isFunction()) {
			$stub = $this->map->functions[$name] ?? null;
		} elseif ($identifier->isClass()) {
			$stub = $this->map->classes[$name] ?? null;
		} else {
			return false;
		}

		if ($stub === null) {
			return false;
		}

		return $this->unconditionalStubs[$stub] ??= $this->isUnconditionalStub($stub);
	}

	private function isUnconditionalStub(string $stub): bool
	{
		foreach (self::UNCONDITIONAL_STUB_DIRECTORIES as $directory) {
			if (!str_starts_with($stub, $directory)) {
				continue;
			}

			// php-8-stubs repeats the #if lines enclosing a declaration above it; a method's are indented
			return preg_match('~^#\s*if~m', FileReader::read(self::STUBS_DIRECTORY . $stub)) !== 1;
		}

		return false;
	}

}
