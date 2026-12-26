<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PHPStan\File\FileReader;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\TurboExtensionEnabler;

final class SimpleParser implements Parser
{

	private ?RichParserNodeTraverser $nodeTraverser = null;

	public function __construct(
		private \PhpParser\Parser $parser,
		private NameResolver $nameResolver,
	)
	{
	}

	/**
	 * @param string $file path to a file to parse
	 * @return Node\Stmt[]
	 */
	public function parseFile(string $file): array
	{
		try {
			return $this->parseString(FileReader::read($file));
		} catch (ParserErrorsException $e) {
			throw new ParserErrorsException($e->getErrors(), $file);
		}
	}

	/**
	 * @return Node\Stmt[]
	 */
	public function parseString(string $sourceCode): array
	{
		$errorHandler = new Collecting();
		$nodes = ParserRunner::parse($this->parser, $sourceCode, $errorHandler);
		if ($errorHandler->hasErrors()) {
			throw new ParserErrorsException($errorHandler->getErrors(), null);
		}
		if ($nodes === null) {
			throw new ShouldNotHappenException();
		}

		$nodeTraverser = TurboExtensionEnabler::isActive()
			? new NodeTraverser($this->nameResolver)
			: $this->nodeTraverser ??= new RichParserNodeTraverser([$this->nameResolver]);

		try {
			/** @var array<Node\Stmt> */
			return $nodeTraverser->traverse($nodes);
		} catch (Error $e) {
			throw new ParserErrorsException([$e], null);
		}
	}

}
