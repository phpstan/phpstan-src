<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PhpParser\Node;
use PHPStan\Parser\Parser;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;
use function dirname;

final class RichParserBench
{

	private ?Parser $parser = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		$parser = BenchContainer::create($this->scratch)->getService('currentPhpVersionRichParser');
		if (!$parser instanceof Parser) {
			throw new LogicException('currentPhpVersionRichParser is not a parser.');
		}

		$parser->parseFile(__DIR__ . '/Warmup.php');
		$this->parser = $parser;
	}

	/**
	 * An analysed file, with the visitors which give its nodes the attributes the analysis reads.
	 *
	 * @return Node[]
	 */
	#[Expected(instructions: '22.97M', cycles: '31.02M', memory: '721.3KiB')]
	public function benchParseFile(): array
	{
		if ($this->parser === null) {
			throw new LogicException('boot() did not run.');
		}

		return $this->parser->parseFile(dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib/PhpParser/NameContext.php');
	}

}
