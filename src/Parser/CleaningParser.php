<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PHPStan\Php\PhpVersion;
use PHPStan\Turbo\TurboExtensionEnabler;

final class CleaningParser implements Parser
{

	/** @var list<NodeVisitor> */
	private array $visitors;

	private ?RichParserNodeTraverser $traverser = null;

	public function __construct(private Parser $wrappedParser, PhpVersion $phpVersion)
	{
		$this->visitors = [
			new CleaningVisitor(),
			new RemoveUnusedCodeByPhpVersionIdVisitor($phpVersion->getVersionString()),
		];
	}

	public function parseFile(string $file): array
	{
		return $this->clean($this->wrappedParser->parseFile($file));
	}

	public function parseString(string $sourceCode): array
	{
		return $this->clean($this->wrappedParser->parseString($sourceCode));
	}

	/**
	 * @param Stmt[] $ast
	 * @return Stmt[]
	 */
	private function clean(array $ast): array
	{
		$traverser = TurboExtensionEnabler::isActive()
			? new NodeTraverser(...$this->visitors)
			: $this->traverser ??= new RichParserNodeTraverser($this->visitors);

		/** @var Stmt[] */
		return $traverser->traverse($ast);
	}

}
