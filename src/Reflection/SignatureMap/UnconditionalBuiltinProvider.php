<?php declare(strict_types = 1);

namespace PHPStan\Reflection\SignatureMap;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileReader;
use PHPStan\Php\PhpVersionFactory;
use function array_key_exists;
use function explode;
use function preg_match;
use function str_starts_with;
use function strtolower;

/**
 * Knows the built-in functions and classes that every build of a PHP version has: those
 * php-8-stubs maps to the engine or to an extension php-src compiles into every build, minus
 * the ones php-src declares under a preprocessor condition, like symlink() or glob().
 *
 * A build can leave out an optional extension like mbstring or intl, so its functions and
 * classes are not among them. php-8-stubs starts at PHP 8.0, so neither is anything before it.
 */
#[AutowiredService]
final class UnconditionalBuiltinProvider
{

	private const STUBS_DIRECTORY = __DIR__ . '/../../../vendor/phpstan/php-8-stubs/';

	private const FIRST_PHP_VERSION_ID = 80000;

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

	/** @var array<string, int|null> */
	private array $sinceVersionIds = [];

	/** @var array<string, bool> */
	private array $unconditionalStubs = [];

	public function __construct(private Php8StubsMapFactory $php8StubsMapFactory)
	{
	}

	/**
	 * The first PHP version ID from which every build has the function, or null when not every
	 * build of any PHP version has it.
	 */
	public function getFunctionSinceVersionId(string $functionName): ?int
	{
		return $this->getSinceVersionId('function ' . strtolower($functionName));
	}

	/**
	 * The first PHP version ID from which every build has the class, interface, trait or enum,
	 * or null when not every build of any PHP version has it.
	 */
	public function getClassSinceVersionId(string $className): ?int
	{
		return $this->getSinceVersionId('class ' . strtolower($className));
	}

	private function getSinceVersionId(string $key): ?int
	{
		if (array_key_exists($key, $this->sinceVersionIds)) {
			return $this->sinceVersionIds[$key];
		}

		[$kind, $name] = explode(' ', $key, 2);

		// a symbol stays in the map once it is there, so one the newest map lacks - like every
		// userland class - is in none of them
		$newestMap = $this->php8StubsMapFactory->create(PhpVersionFactory::MAX_PHP_VERSION - PhpVersionFactory::MAX_PHP_VERSION % 100);
		$newestStub = $kind === 'function' ? $newestMap->functions[$name] ?? null : $newestMap->classes[$name] ?? null;
		if ($newestStub === null) {
			return $this->sinceVersionIds[$key] = null;
		}

		for ($versionId = self::FIRST_PHP_VERSION_ID; $versionId <= PhpVersionFactory::MAX_PHP_VERSION; $versionId += 100) {
			$map = $this->php8StubsMapFactory->create($versionId);
			$stub = $kind === 'function' ? $map->functions[$name] ?? null : $map->classes[$name] ?? null;
			if ($stub === null) {
				continue;
			}

			// the symbol stays in the map once it is there, and so does its stub
			return $this->sinceVersionIds[$key] = $this->isUnconditionalStub($stub) ? $versionId : null;
		}

		return $this->sinceVersionIds[$key] = null;
	}

	private function isUnconditionalStub(string $stub): bool
	{
		if (array_key_exists($stub, $this->unconditionalStubs)) {
			return $this->unconditionalStubs[$stub];
		}

		foreach (self::UNCONDITIONAL_STUB_DIRECTORIES as $directory) {
			if (!str_starts_with($stub, $directory)) {
				continue;
			}

			// php-8-stubs repeats the #if lines enclosing a declaration above it; a method's are indented
			return $this->unconditionalStubs[$stub] = preg_match('~^#\s*if~m', FileReader::read(self::STUBS_DIRECTORY . $stub)) !== 1;
		}

		return $this->unconditionalStubs[$stub] = false;
	}

}
