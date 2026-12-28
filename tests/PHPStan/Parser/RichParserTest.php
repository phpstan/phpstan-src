<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use Override;
use PhpParser\Node;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser as PhpParser;
use PhpParser\ParserFactory;
use PHPStan\Analyser\FileAnalyserResult;
use PHPStan\Analyser\Ignore\IgnoreLexer;
use PHPStan\DependencyInjection\DirectExtensionsCollection;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function sprintf;
use const PHP_EOL;

/**
 * @phpstan-import-type Identifier from FileAnalyserResult
 */
class RichParserTest extends PHPStanTestCase
{

	public static function dataLinesToIgnore(): iterable
	{
		yield [
			'<?php test();',
			[],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore-line',
			[
				2 => null,
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'// @phpstan-ignore-next-line' . PHP_EOL .
			'test();',
			[
				4 => null,
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore-next-line' . PHP_EOL .
			' */' .
			'test();',
			[
				6 => null,
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore test',
			[
				2 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref',
			[
				2 => [['name' => 'return.ref', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref, return.non',
			[
				2 => [['name' => 'return.ref', 'comment' => null], ['name' => 'return.non', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref, return.non (foo)',
			[
				2 => [['name' => 'return.ref', 'comment' => null], ['name' => 'return.non', 'comment' => 'foo']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref, return.non (foo, because...)',
			[
				2 => [['name' => 'return.ref', 'comment' => null], ['name' => 'return.non', 'comment' => 'foo, because...']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'/* @phpstan-ignore test */test();',
			[
				2 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'/** @phpstan-ignore test */test();',
			[
				2 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'  /** @phpstan-ignore test */test();',
			[
				2 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test();  /** @phpstan-ignore test */test();',
			[
				2 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'// @phpstan-ignore test' . PHP_EOL .
			'test();',
			[
				3 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'// @phpstan-ignore test' . PHP_EOL .
			'test(); // @phpstan-ignore test',
			[
				3 => [['name' => 'test', 'comment' => null], ['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'   // @phpstan-ignore test' . PHP_EOL .
			'test();',
			[
				3 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore test' . PHP_EOL .
			' */' . PHP_EOL .
			'test();',
			[
				6 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/** @phpstan-ignore test */' . PHP_EOL .
			'test();',
			[
				4 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore test' . PHP_EOL .
			' */ test();',
			[
				5 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'test(); /**' . PHP_EOL .
			' * @phpstan-ignore test' . PHP_EOL .
			' */',
			[
				3 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/** @phpstan-ignore test */' . PHP_EOL,
			[
				4 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/** @phpstan-ignore test */' . PHP_EOL .
			'doFoo();' . PHP_EOL,
			[
				4 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/** @phpstan-ignore test */',
			[
				3 => [['name' => 'test', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (comment), identifier2 (comment2)' . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => 'comment'], ['name' => 'identifier2', 'comment' => 'comment2']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			"test(); // @phpstan-ignore  identifier (comment1),\tidentifier2 ,  identifier3 (comment3) " . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => 'comment1'], ['name' => 'identifier2', 'comment' => null], ['name' => 'identifier3', 'comment' => 'comment3']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (comment with inner (parenthesis))' . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => 'comment with inner (parenthesis)']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier ((((multi!))))' . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => '(((multi!)))']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (var_export() is used intentionally)' . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => 'var_export() is used intentionally']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (FileSystem::write() does not support LOCK_EX)' . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => 'FileSystem::write() does not support LOCK_EX']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (type ensured in self::createClient())' . PHP_EOL,
			[
				2 => [['name' => 'identifier', 'comment' => 'type ensured in self::createClient()']],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'class MyClass {' . PHP_EOL .
			'  use MyTrait;' . PHP_EOL .
			PHP_EOL .
			'  public mixed $myProperty;' . PHP_EOL .
			PHP_EOL .
			'  function myFunction(): void {' . PHP_EOL .
			'    // @phpstan-ignore variable.undefined' . PHP_EOL .
			'    $this->myProperty = $b;' . PHP_EOL .
			'  }' . PHP_EOL .
			'}',
			[
				10 => [['name' => 'variable.undefined', 'comment' => null]],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'trait MyTrait {' . PHP_EOL .
			'}' . PHP_EOL .
			PHP_EOL .
			'class MyClass {' . PHP_EOL .
			'  use MyTrait;' . PHP_EOL .
			PHP_EOL .
			'  public mixed $myProperty;' . PHP_EOL .
			PHP_EOL .
			'  function myFunction(): void {' . PHP_EOL .
			'    // @phpstan-ignore variable.undefined' . PHP_EOL .
			'    $this->myProperty = $b;' . PHP_EOL .
			'  }' . PHP_EOL .
			'}',
			[
				13 => [['name' => 'variable.undefined', 'comment' => null]],
			],
		];
	}

	/**
	 * @param array<int, list<Identifier>|null> $expectedLines
	 */
	#[DataProvider('dataLinesToIgnore')]
	public function testLinesToIgnore(string $code, array $expectedLines): void
	{
		/** @var RichParser $parser */
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		$ast = $parser->parseString($code);
		$lines = $ast[0]->getAttribute('linesToIgnore');
		$this->assertNull($ast[0]->getAttribute('linesToIgnoreParseErrors'));
		$this->assertSame($expectedLines, $lines);
	}

	public static function dataLinesToIgnoreParseErrors(): iterable
	{
		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore return.ref,,' . PHP_EOL .
			' *                 return.non,' . PHP_EOL .
			' */',
			[
				4 => ['Unexpected comma (,) after comma (,), expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore return.ref,' . PHP_EOL .
			' */',
			[
				3 => ['Unexpected end after comma (,), expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore' . PHP_EOL .
			' */',
			[
				3 => ['Unexpected end after @phpstan-ignore, expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref,' . PHP_EOL,
			[
				2 => ['Unexpected end after comma (,), expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore test (comment),' . PHP_EOL,
			[
				2 => ['Unexpected end after comma (,), expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore ,' . PHP_EOL,
			[
				2 => ['Unexpected comma (,) after @phpstan-ignore, expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref, return.non )foo',
			[
				2 => ['Unexpected T_CLOSE_PARENTHESIS after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref, return.non (foo',
			[
				2 => ['Unexpected end, unclosed opening parenthesis'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore ()' . PHP_EOL,
			[
				2 => ['Unexpected T_OPEN_PARENTHESIS after @phpstan-ignore, expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore ' . PHP_EOL,
			[
				2 => ['Unexpected end after @phpstan-ignore, expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore ,' . PHP_EOL,
			[
				2 => ['Unexpected comma (,) after @phpstan-ignore, expected identifier'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore čumim' . PHP_EOL,
			[
				2 => ["Unexpected T_OTHER 'čumim' after @phpstan-ignore, expected identifier"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore test ((inner)' . PHP_EOL,
			[
				2 => ['Unexpected end, unclosed opening parenthesis'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref return.non',
			[
				2 => ['Unexpected identifier after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (comment))' . PHP_EOL,
			[
				2 => ['Unexpected T_CLOSE_PARENTHESIS after T_CLOSE_PARENTHESIS, expected comma (,) or end'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore mečoun two' . PHP_EOL,
			[
				2 => ["Unexpected T_OTHER 'čoun' after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore mečoun' . PHP_EOL,
			[
				2 => ["Unexpected T_OTHER 'čoun' after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore return.ref, return.non čičí',
			[
				2 => ["Unexpected T_OTHER 'čičí' after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier -- comment' . PHP_EOL, // phpcs comment style
			[
				2 => ["Unexpected T_OTHER '--' after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier [comment]' . PHP_EOL,
			[
				2 => ["Unexpected T_OTHER '[comment]' after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore identifier (comment) (comment2)' . PHP_EOL,
			[
				2 => ['Unexpected T_OPEN_PARENTHESIS after T_CLOSE_PARENTHESIS, expected comma (,) or end'],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			'test(); // @phpstan-ignore https://example.com' . PHP_EOL,
			[
				2 => ["Unexpected T_OTHER '://example.com' after identifier, expected comma (,) or end or T_OPEN_PARENTHESIS"],
			],
		];

		yield [
			'<?php' . PHP_EOL .
			PHP_EOL .
			'/**' . PHP_EOL .
			' * @phpstan-ignore return.ref,' . PHP_EOL .
			' *                 return.non,' . PHP_EOL .
			' */',
			[
				4 => ['Unexpected end after comma (,), expected identifier'],
			],
		];
	}

	/**
	 * @param array<int, non-empty-list<string>> $expectedErrors
	 */
	#[DataProvider('dataLinesToIgnoreParseErrors')]
	public function testLinesToIgnoreParseErrors(string $code, array $expectedErrors): void
	{
		/** @var RichParser $parser */
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		$ast = $parser->parseString($code);
		$errors = $ast[0]->getAttribute('linesToIgnoreParseErrors');
		$this->assertIsArray($errors);
		$this->assertSame($expectedErrors, $errors);

		$lines = $ast[0]->getAttribute('linesToIgnore');
		$this->assertIsArray($lines);
		$this->assertCount(0, $lines);
	}

	public static function dataNameResolutionErrors(): iterable
	{
		yield 'duplicate class alias' => [
			'<?php' . PHP_EOL .
			'use Ns\Foo;' . PHP_EOL .
			'use Ns\Foo2 as Foo;',
			'Cannot use Ns\Foo2 as Foo because the name is already in use',
			3,
		];

		yield 'duplicate function alias' => [
			'<?php' . PHP_EOL .
			'use function Ns\foo;' . PHP_EOL .
			'use function Ns\foo2 as foo;',
			'Cannot use function Ns\foo2 as foo because the name is already in use',
			3,
		];

		yield 'duplicate constant alias' => [
			'<?php' . PHP_EOL .
			'use const Ns\FOO;' . PHP_EOL .
			'use const Ns\FOO2 as FOO;',
			'Cannot use const Ns\FOO2 as FOO because the name is already in use',
			3,
		];

		yield 'duplicate alias in group use' => [
			'<?php' . PHP_EOL .
			'use Ns\Foo;' . PHP_EOL .
			'use Ns\{Foo2 as Foo};',
			'Cannot use Ns\Foo2 as Foo because the name is already in use',
			3,
		];

		yield 'invalid class name' => [
			'<?php' . PHP_EOL .
			'new \self();',
			"'\\self' is an invalid class name",
			2,
		];
	}

	/**
	 * Name resolution errors must be reported as ParserErrorsException so that
	 * callers looking up symbols in other files can degrade gracefully instead of
	 * having a PhpParser\Error attributed to the file they are analysing.
	 */
	#[DataProvider('dataNameResolutionErrors')]
	public function testNameResolutionErrors(string $code, string $expectedMessage, int $expectedLine): void
	{
		foreach (['currentPhpVersionRichParser', 'currentPhpVersionSimpleDirectParser', 'freshStubParser'] as $serviceName) {
			/** @var Parser $parser */
			$parser = self::getContainer()->getService($serviceName);

			try {
				$parser->parseString($code);
				$this->fail(sprintf('%s did not throw ParserErrorsException', $serviceName));
			} catch (ParserErrorsException $e) {
				$errors = $e->getErrors();
				$this->assertCount(1, $errors);
				$this->assertSame($expectedMessage, $errors[0]->getRawMessage());
				$this->assertSame($expectedLine, $errors[0]->getStartLine());
			}
		}
	}

	public function testTraitsOfPreviousCodeAreForgotten(): void
	{
		/** @var RichParser $parser */
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		$nodes = $parser->parseString("<?php trait Foo {\n\n\n}");
		$parser->parseString("<?php\n\n// @phpstan-ignore next\nclass Bar {}");
		$this->assertSame([], $nodes[0]->getAttribute('linesToIgnore'));
	}

	public function testVisitorsGetPipeAsCall(): void
	{
		$parser = new RichParser(
			(new ParserFactory())->createForNewestSupportedVersion(),
			new NameResolver(),
			new DirectExtensionsCollection([]),
			self::getContainer()->getByType(IgnoreLexer::class),
		);
		$nodes = $parser->parseString('<?php $a |> foo(...);');
		$this->assertInstanceOf(Node\Stmt\Expression::class, $nodes[0]);
		$this->assertInstanceOf(Node\Expr\BinaryOp\Pipe::class, $nodes[0]->expr);
		$this->assertSame(0, $nodes[0]->expr->getAttribute(PipeTransformerVisitor::PIPED_ARG_POSITION_ATTRIBUTE_NAME));
	}

	public function testNestedParsing(): void
	{
		$nestedParsingVisitor = new class extends NodeVisitorAbstract {

			public ?Parser $parser = null;

			/** @var list<array<int, Node\Stmt>> */
			public array $nestedNodes = [];

			private bool $isNested = false;

			#[Override]
			public function enterNode(Node $node): ?Node
			{
				if (!$node instanceof Node\Stmt\Class_ || $this->isNested || $this->parser === null) {
					return null;
				}

				$this->isNested = true;
				$this->nestedNodes[] = $this->parser->parseString("<?php\n\n\n\n\ntrait Nested {\n// @phpstan-ignore nested\n}");
				$this->isNested = false;

				return null;
			}

		};
		$container = self::getContainer();
		$phpParser = $container->getService('currentPhpVersionPhpParser');
		$this->assertInstanceOf(PhpParser::class, $phpParser);
		$parser = new RichParser(
			$phpParser,
			new NameResolver(),
			new DirectExtensionsCollection([new ParentStmtTypesVisitor(), $nestedParsingVisitor]),
			$container->getByType(IgnoreLexer::class),
		);
		$nestedParsingVisitor->parser = $parser;

		// the traverser is reused for the second time
		for ($i = 0; $i < 2; $i++) {
			$nodes = $parser->parseString("<?php\necho 1; trait Outer {\n// @phpstan-ignore outer\n}\nclass Foo {}\ntrait Another {\n// @phpstan-ignore another\n}");

			$this->assertSame([4 => [['name' => 'outer', 'comment' => null]]], $nodes[1]->getAttribute('linesToIgnore'));
			$this->assertSame([8 => [['name' => 'another', 'comment' => null]]], $nodes[3]->getAttribute('linesToIgnore'));
		}

		$this->assertCount(2, $nestedParsingVisitor->nestedNodes);
		foreach ($nestedParsingVisitor->nestedNodes as $nestedNodes) {
			$this->assertSame([8 => [['name' => 'nested', 'comment' => null]]], $nestedNodes[0]->getAttribute('linesToIgnore'));
		}
	}

}
