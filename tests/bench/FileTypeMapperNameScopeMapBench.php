<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Type\FileTypeMapper;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;
use function file_put_contents;
use function getmypid;
use function sprintf;

final class FileTypeMapperNameScopeMapBench
{

	private const DECLARED_FUNCTIONS = 1000;

	/** Each function of each file has a PHPDoc of its own: PhpDocStringResolver remembers a text it has parsed. */
	private const DOC_COMMENT_FORMAT = "/**\n * Retrieves the value number %d of %s.\n *\n * @param string \$name Name of the value.\n * @param array<string, mixed> \$options Options of the retrieval.\n * @return string|false The value, false when there is none.\n */";

	private ?FileTypeMapper $fileTypeMapper = null;

	private string $file = '';

	private string $name = '';

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		$this->fileTypeMapper = BenchContainer::create($this->scratch)->getByType(FileTypeMapper::class);

		// the process ID keeps the map of the counted file out of the cache the native run filled
		$this->name = sprintf('counted-%d', (int) getmypid());
		$this->file = $this->writeStubs($this->name);
		$warmupName = sprintf('warmup-%d', (int) getmypid());
		$this->resolve($this->writeStubs($warmupName), $warmupName);
	}

	/**
	 * The PHPDoc of one function of a file of stubs is asked for. The name scopes of the
	 * whole file are mapped first, and none of its PHPDocs declares a template or a type alias.
	 */
	#[Expected(instructions: '473.2M', cycles: '557.5M', memory: '7.366MiB')]
	public function benchFirstPhpDocOfStubsFile(): ResolvedPhpDocBlock
	{
		return $this->resolve($this->file, $this->name);
	}

	private function resolve(string $file, string $name): ResolvedPhpDocBlock
	{
		if ($this->fileTypeMapper === null) {
			throw new LogicException('boot() did not run.');
		}

		return $this->fileTypeMapper->getResolvedPhpDoc($file, null, null, 'bench_stub_0', sprintf(self::DOC_COMMENT_FORMAT, 0, $name));
	}

	private function writeStubs(string $name): string
	{
		$code = "<?php\n";
		for ($i = 0; $i < self::DECLARED_FUNCTIONS; $i++) {
			$code .= sprintf("\n%s\nfunction bench_stub_%d(string \$name, array \$options = [])\n{\n}\n", sprintf(self::DOC_COMMENT_FORMAT, $i, $name), $i);
		}
		$file = sprintf('%s/%s.php', $this->scratch->path(), $name);
		file_put_contents($file, $code);

		return $file;
	}

}
