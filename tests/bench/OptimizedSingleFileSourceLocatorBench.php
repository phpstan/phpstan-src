<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\BetterReflection\Identifier\Identifier;
use PHPStan\BetterReflection\Identifier\IdentifierType;
use PHPStan\BetterReflection\Reflector\DefaultReflector;
use PHPStan\BetterReflection\Reflector\Reflector;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedSingleFileSourceLocator;
use PHPStan\Reflection\BetterReflection\SourceLocator\OptimizedSingleFileSourceLocatorRepository;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;
use function file_put_contents;
use function sprintf;

final class OptimizedSingleFileSourceLocatorBench
{

	/** A file of stubs: php-stubs/wordpress-stubs declares about 4,000 functions in 5 MB. */
	private const DECLARED_FUNCTIONS = 4000;

	private const LOCATED_FUNCTIONS = 64;

	private ?OptimizedSingleFileSourceLocator $locator = null;

	private ?Reflector $reflector = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		$code = "<?php\n";
		for ($i = 0; $i < self::DECLARED_FUNCTIONS; $i++) {
			$code .= sprintf(
				"\n/**\n * Retrieves the value number %d of the bench.\n *\n * @param string \$name Name of the value.\n * @param array<string, mixed> \$options Options of the retrieval.\n * @return string|false The value, false when there is none.\n */\nfunction bench_stub_%d(string \$name, array \$options = [])\n{\n}\n",
				$i,
				$i,
			);
		}
		$file = $this->scratch->path() . '/stubs.php';
		file_put_contents($file, $code);

		$container = BenchContainer::create($this->scratch);
		$this->locator = $container->getByType(OptimizedSingleFileSourceLocatorRepository::class)->getOrCreate($file);
		$this->reflector = new DefaultReflector($this->locator);

		// the reflections are in the cache from here on, the way a run after the first one finds them
		$this->locate();
	}

	/**
	 * Each function the analysis meets is located once per process and read from the cache,
	 * under a key with the hash of the file that declares it.
	 */
	#[Expected(instructions: '7.228M', cycles: '10.13M', memory: '223.2KiB')]
	public function benchLocateCachedFunctions(): int
	{
		return $this->locate();
	}

	private function locate(): int
	{
		if ($this->locator === null || $this->reflector === null) {
			throw new LogicException('boot() did not run.');
		}

		$located = 0;
		$type = new IdentifierType(IdentifierType::IDENTIFIER_FUNCTION);
		for ($i = 0; $i < self::LOCATED_FUNCTIONS; $i++) {
			if ($this->locator->locateIdentifier($this->reflector, new Identifier('bench_stub_' . $i, $type)) === null) {
				throw new LogicException('The function was not located.');
			}
			$located++;
		}

		return $located;
	}

}
