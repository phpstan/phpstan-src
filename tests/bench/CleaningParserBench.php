<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PhpParser\Node;
use PHPStan\Parser\Parser;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;
use function dirname;

final class CleaningParserBench
{

	private ?Parser $parser = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		$parser = BenchContainer::create($this->scratch)->getService('currentPhpVersionSimpleParser');
		if (!$parser instanceof Parser) {
			throw new LogicException('currentPhpVersionSimpleParser is not a parser.');
		}

		$parser->parseFile(__DIR__ . '/Warmup.php');
		$this->parser = $parser;
	}

	/**
	 * A file outside of the analysed paths: only its declarations are needed, not the function bodies.
	 *
	 * @return Node[]
	 */
	#[Expected(instructions: '6.094M', cycles: '8.565M', memory: '263.2KiB')]
	public function benchParseFile(): array
	{
		if ($this->parser === null) {
			throw new LogicException('boot() did not run.');
		}

		return $this->parser->parseFile(dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib/PhpParser/NameContext.php');
	}

}
