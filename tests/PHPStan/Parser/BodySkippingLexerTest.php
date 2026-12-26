<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Lexer;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Token;
use PHPStan\File\FileReader;
use PHPStan\Php\PhpVersion;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function array_diff_key;
use function array_map;
use function glob;
use function implode;
use function preg_replace;
use function rtrim;
use function serialize;
use function str_replace;
use const PHP_VERSION_ID;

class BodySkippingLexerTest extends PHPStanTestCase
{

	/** Something what the code around a body can look for in it, or an error only PhpParser reports */
	private const BODIES = [
		'return $this->x;',
		'$this->x = 1; return $this->X;',
		'return "{$this->x}";',
		'return new class { private int $x = 5; public function g(): int { return $this->x; } };',
		'return new class { public int $y { get { return $this->x + $this->y; } set => $this->x; } };',
		'function nested() { return $this->x; } return 1;',
		'if (PHP_VERSION_ID < 80000) { function nested() { return func_get_args(); } } echo 1;',
		'trait T { function g() { return $this->x; } } class C { public function __construct(public int $x { get { return $this->x; } }) { $this->x = $x; } }',
		'yield $this->x;',
		'return function () { return $this->x; };',
		'return fn () => $this->x;',
		'return func_get_args();',
		'return namespace\func_get_args();',
		'static $x = 1; global $x; return $x;',
		'return new namespace\self();',
		'return namespace\Static::X;',
		'return $a instanceof namespace\parent;',
		'return namespace\self\Foo::X;',
		'return new \self();',
		'return \Static::X;',
		'return $a instanceof \parent;',
		'try { } catch (\self $e) { }',
		'try { } catch (namespace\self $e) { }',
		'return \self();',
		'return \parent;',
		'return A\self::X;',
		'list() = $a;',
		'[] = $a;',
		'[[]] = $a;',
		'foreach ($a as list()) { }',
		'foreach ($a as []) { }',
		'foreach ($a as [, $b]) { }',
		'list(, $b) = $a;',
		'list($a, ) = $a;',
		'[$a, , ] = $a;',
		'return [1, , 2];',
		'return [/* a */ , 2];',
		'$a = &new Foo();',
		'return "\u{110000}";',
		'return 08;',
		'return 0_8 + 1_;',
		'return <<<A
			  a
			 A;',
		'return <<<A
			  {$a}
			  b
			  A;',
		'return (unset) $a;',
		'return $a{0};',
		'return new class { static function __construct() { } };',
		'return new class { const self = 1; };',
		'return new class extends self { };',
		'class self { }',
		'return function (void $a, ...$b) { };',
		'return $a |> fn ($x) => $x;',
		'return $a |> trim(...);',
		'(void) foo();',
		'goto end; end: return 1;',
		'break; continue 5;',
		'__halt_compiler();',
		'declare(ticks=1); return 1;',
		'declare(strict_types=1) { return 1; }',
		'return isset($a, ) && foo($a, );',
		'unset($a, );',
		'return foo(...$a, ...);',
		'return foo(a: 1, 2);',
		'const A = 1;',
		'use Foo;',
		'namespace Foo;',
		'return clone($a, ["x" => 1]);',
		'return match (true) { default, => 1, };',
		'?> <?= $this->x ?> <?php',
		'return new static;',
		'return exit(1);',
		'return $this?->x;',
		'return $a->{"x"} ?? $this->{"x"};',
		'return __PROPERTY__;',
		'print 1; echo 1, 2;',
	];

	public static function dataTokenize(): iterable
	{
		yield 'method' => [
			'<?php class Foo { /** Doc */ public function doFoo(int $a = 1): string { if ($a) { return "{$a} ${a} {1,$a}"; } return \'}\'; } private $b; }',
			'<?php class Foo { /** Doc */ public function doFoo(int $a = 1): string {} private $b; }',
		];
		yield 'function and by-reference method named by a keyword' => [
			'<?php function foo() { bar(); } class Foo { function &list() { return $this->a; } abstract function b(); function c() { b(); } }',
			'<?php function foo() {} class Foo { function &list() {} abstract function b(); function c() {} }',
		];
		yield 'use function' => [
			'<?php use function foo\{a, b}; use function c; function foo() { a(); }',
			'<?php use function foo\{a, b}; use function c; function foo() {}',
		];
		yield 'attributes and defaults' => [
			'<?php class Foo { function a(#[Bar(1, [2])] $a = [1, (2)], public int $b = 1 { get { return 1; } }) { echo 1; } }',
			'<?php class Foo { function a(#[Bar(1, [2])] $a = [1, (2)], public int $b = 1 { get { return 1; } }) {} }',
		];
		yield 'names of members and class constants' => [
			'<?php function foo() { $a->yield; A::class; $a->function(); }',
			'<?php function foo() {}',
		];
		yield 'try' => [
			'<?php function foo() { try { try { a(); } finally { } } catch (A $e) { } }',
			'<?php function foo() {}',
		];

		yield 'strings with braces' => [
			'<?php function foo() { $a = "}"; $b = \'{\'; $c = "{$a[\'}\']}{$b->c("}")}\{$d}"; $e = `ls {$f}`; } echo 1;',
			'<?php function foo() {} echo 1;',
		];
		yield 'heredoc and nowdoc' => [
			"<?php function foo() { \$a = <<<A\n  } {\$b['}']} \${c} {\n  A; \$d = <<<'B'\n}}{\$a\nB; } echo 1;",
			'<?php function foo() {} echo 1;',
		];
		yield 'comments with braces' => [
			"<?php function foo() /* { */ { // }\n # }\n /* } */ /** } */ } echo 1;",
			'<?php function foo() /* { */ {} echo 1;',
		];
		yield 'inline HTML in the body' => [
			'<?php function foo() { if (1) { ?> } <b>{</b> <?= $a ?> <?php } ?> } <?php } ?> } <?php echo 1;',
			'<?php function foo() {} ?> } <?php echo 1;',
		];
		yield 'nested blocks, match and static variables' => [
			'<?php function foo() { static $a = [1, [2]]; { { while (1) { switch (1) { case 1: { } } } } } return match (1) { 1 => $a{0} ?? 1, default => 2 }; } echo 1;',
			'<?php function foo() { static $a = [1, [2]]; { { while (1) { switch (1) { case 1: { } } } } } return match (1) { 1 => $a{0} ?? 1, default => 2 }; } echo 1;',
		];
		yield 'nested blocks, match and static variables without a syntax error' => [
			'<?php function foo() { static $a = [1, [2]]; { { while (1) { switch (1) { case 1: { } } } } } return match (1) { 1 => $a[0] ?? 1, default => 2 }; } echo 1;',
			'<?php function foo() {} echo 1;',
		];
		yield 'alternative syntax' => [
			'<?php function foo() { if (1): foreach ([] as $a): endforeach; else: endif; } echo 1;',
			'<?php function foo() {} echo 1;',
		];
		yield 'functions declared by the PHP version' => [
			'<?php if (PHP_VERSION_ID >= 80000) { function foo(int $a) { return 1; } } else { function foo($a) { return 2; } }',
			'<?php if (PHP_VERSION_ID >= 80000) { function foo(int $a) {} } else { function foo($a) {} }',
		];
		yield 'static, final and attributed methods' => [
			'<?php class Foo { #[Bar(["}"])] final public static function foo(): ?static { return new static(); } public function __construct(private int $a = self::B{0}) { } }',
			'<?php class Foo { #[Bar(["}"])] final public static function foo(): ?static { return new static(); } public function __construct(private int $a = self::B{0}) { } }',
		];
		yield 'static, final and attributed methods without a syntax error' => [
			'<?php class Foo { #[Bar(["}"])] final public static function foo(): ?static { return new static(); } public function __construct(private int $a = self::B) { echo 1; } }',
			'<?php class Foo { #[Bar(["}"])] final public static function foo(): ?static {} public function __construct(private int $a = self::B) {} }',
		];
		yield 'function in a closure' => [
			'<?php $a = function () { function foo() { echo 1; } return 1; }; $b = fn () => new class { function a() { echo 1; } };',
			'<?php $a = function () { function foo() {} return 1; }; $b = fn () => new class { function a() {} };',
		];

		foreach ([
			'block hook' => 'public int $x { get { return new class { function a() { return $this->x; } }; } }',
			'short hook' => 'public int $x { final &Get /* { */ => new class { function a() { return $this->x; } }; }',
			'short hook with brackets' => 'public $x { get => [get => 1, "{$this->a[1]}"] + (function (#[Foo] $a) { return new class { function a() { return $this->x; } }; })(); }',
			'hook with a parameter' => 'public int $x = 1 { #[Foo] set (#[Foo(")")] int $a) { new class { function a() { $this->x = 1; } }; } }',
		] as $name => $property) {
			yield $name => [
				'<?php class Foo { function foo() { echo 1; } ' . $property . ' function bar() { echo 2; } }',
				'<?php class Foo { function foo() {} ' . $property . ' function bar() {} }',
			];
		}
		yield 'constants and functions named like hooks' => [
			'<?php $a = [get => 1, Set => new class { function foo() { echo 1; } }]; set($a); get(1) + 2; const get = 1; function foo() { echo 1; }',
			'<?php $a = [get => 1, Set => new class { function foo() {} }]; set($a); get(1) + 2; const get = 1; function foo() {}',
		];
		yield 'methods named like hooks' => [
			'<?php abstract class Foo { abstract function set($a); abstract function get(): int; function &GET($a) { echo 1; } function set($a) { echo 1; } } $a->set(1); $a->get();',
			'<?php abstract class Foo { abstract function set($a); abstract function get(): int; function &GET($a) {} function set($a) {} } $a->set(1); $a->get();',
		];

		foreach ([
			'yield' => 'if (1) { yield 1; }',
			'yield from' => 'yield from [];',
			'closure' => '$a = function () { return 1; };',
			'arrow function' => 'fn () => 1;',
			'anonymous class' => 'new class { };',
			'declared class' => 'class Foo { }',
			'declared interface' => 'interface Foo { }',
			'declared trait' => 'trait Foo { }',
			'declared enum' => 'enum Foo { }',
			'pipe' => '$a |> trim(...);',
			'func_get_args()' => 'return FUNC_get_args();',
			'fully qualified func_num_args()' => 'return \func_num_args();',
			'qualified func_get_arg()' => 'return foo\func_get_arg(0);',
			'try without catch' => 'try { try { a(); } catch (A $e) { } }',
			'empty array item' => '[$a, , $b];',
			'destructuring with a skipped item' => '[, $b] = $a;',
			'invalid class name' => 'new \self();',
			'invalid relative class name' => 'new namespace\Self();',
			'syntax error' => '$a = ;',
			'nested function depending on the PHP version' => 'if (PHP_VERSION_ID >= 80000) { function bar() { echo 1; } }',
			'yield in a match in a string' => '"{$a[yield 1]}";',
		] as $name => $body) {
			$code = '<?php function foo() { ' . $body . ' }';
			yield $name => [$code, $code];
		}

		yield 'syntax error elsewhere' => [
			'<?php function foo() { echo 1; } $a = ;',
			'<?php function foo() { echo 1; } $a = ;',
		];
		yield 'imported func_get_args()' => [
			'<?php use function func_get_args; function foo() { echo 1; } function bar() { func_get_args(); }',
			'<?php use function func_get_args; function foo() {} function bar() { func_get_args(); }',
		];
		yield 'func_get_args() under another name' => [
			'<?php use function func_get_args as args; function foo() { args(); }',
			'<?php use function func_get_args as args; function foo() { args(); }',
		];
	}

	#[DataProvider('dataTokenize')]
	public function testTokenize(string $code, string $expectedCode): void
	{
		if (!BodySkippingLexer::canParseNatively(PHP_VERSION_ID, PHP_VERSION_ID)) {
			self::markTestSkipped('The bodies are not skipped on this PHP version.');
		}

		$lexer = new BodySkippingLexer(new Lexer(), new PhpVersion(PHP_VERSION_ID));
		$this->assertSame($expectedCode, $this->printTokens($lexer->tokenize($code, new Collecting())));
	}

	public static function dataOtherPhpVersion(): iterable
	{
		$code = '<?php function foo() { echo 1; }';
		$skipped = '<?php function foo() {}';
		yield 'older' => [80100, $code, BodySkippingLexer::canParseNatively(PHP_VERSION_ID, 80100) ? $skipped : $code];
		yield 'newer' => [80600, $code, $code];
		yield 'too old' => [70400, $code, $code];

		if (PHP_VERSION_ID >= 80400) {
			foreach ([
				'__PROPERTY__' => '<?php function foo() { echo __Property__; }',
				'asymmetric visibility' => '<?php class Foo { public Private(Set) int $a; function foo() { echo 1; } }',
			] as $name => $code) {
				yield $name . ' in an older version' => [80300, $code, $code];
			}
			yield '__PROPERTY__ in the same version' => [80400, '<?php function foo() { echo __Property__; }', BodySkippingLexer::canParseNatively(PHP_VERSION_ID, 80400) ? $skipped : '<?php function foo() { echo __Property__; }'];
		}

		if (PHP_VERSION_ID < 80500) {
			return;
		}

		foreach ([
			'pipe' => '<?php function foo() { echo 1; } function bar() { $a |> trim(...); }',
			'void cast' => '<?php function foo() { ( VOID ) bar(); }',
		] as $name => $code) {
			yield $name . ' in an older version' => [80400, $code, $code];
		}
	}

	#[DataProvider('dataOtherPhpVersion')]
	public function testOtherPhpVersion(int $versionId, string $code, string $expectedCode): void
	{
		$phpVersion = new PhpVersion($versionId);
		$lexer = new BodySkippingLexer((new LexerFactory($phpVersion))->create(), $phpVersion);
		$this->assertSame($expectedCode, $this->printTokens($lexer->tokenize($code)));
	}

	public static function dataOnlyEmptyBodies(): iterable
	{
		yield 'empty bodies' => ["<?php function foo(int \$a): (A&B)|null {}\nclass Foo { function bar()\n{\n} abstract function baz(); }", true];
		yield 'no functions' => ['<?php class Foo { const A = 1; }', true];
		yield 'one body with a statement' => ['<?php function foo() {} function bar(): (A&B)|null { echo 1; }', false];
	}

	#[DataProvider('dataOnlyEmptyBodies')]
	public function testOnlyEmptyBodiesUseOriginalLexer(string $code, bool $expected): void
	{
		if (!BodySkippingLexer::canParseNatively(PHP_VERSION_ID, PHP_VERSION_ID)) {
			self::markTestSkipped('The original lexer is always used.');
		}

		$tokens = [new Token(0, 'original')];
		$originalLexer = $this->createMock(Lexer::class);
		$originalLexer->expects($expected ? self::once() : self::never())->method('tokenize')->willReturn($tokens);

		$result = (new BodySkippingLexer($originalLexer, new PhpVersion(PHP_VERSION_ID)))->tokenize($code);
		$this->assertSame($expected, $result === $tokens);
	}

	public static function dataCanParseNatively(): iterable
	{
		yield [80500, 80500, true];
		yield [80513, 80502, true];
		yield [80500, 80100, true];
		yield [80400, 80400, true];
		yield [80400, 80500, false];
		yield [80300, 80300, false];
		yield [80200, 80100, false];
		yield [80500, 80000, false];
		yield [80200, 80400, false];
		yield [70400, 70400, false];

		// the syntax of these versions is not known yet
		yield [80600, 80600, false];
		yield [80600, 80500, false];
		yield [80600, 80200, false];
		yield [80500, 80600, false];
		yield [90000, 80400, false];
	}

	#[DataProvider('dataCanParseNatively')]
	public function testCanParseNatively(int $runningVersionId, int $analysedVersionId, bool $expected): void
	{
		$this->assertSame($expected, BodySkippingLexer::canParseNatively($runningVersionId, $analysedVersionId));
	}

	public static function dataSameCleanedAst(): iterable
	{
		foreach ([
			__DIR__ . '/data',
			__DIR__ . '/../Analyser/data',
			__DIR__ . '/../Reflection/data',
			__DIR__ . '/../Rules/Classes/data',
			__DIR__ . '/../Rules/Functions/data',
			__DIR__ . '/../Rules/Generators/data',
			__DIR__ . '/../Rules/Properties/data',
		] as $directory) {
			foreach ([PHP_VERSION_ID, 80400, 80200, 80100, 80000] as $versionId) {
				yield [$directory, $versionId];
			}
		}
	}

	#[DataProvider('dataSameCleanedAst')]
	public function testSameCleanedAst(string $directory, int $versionId): void
	{
		$phpVersion = new PhpVersion($versionId);
		$files = glob($directory . '/*.php');
		$this->assertNotFalse($files);
		$this->assertNotSame([], $files);
		$lexerFactory = new LexerFactory($phpVersion);
		foreach ($files as $file) {
			$code = FileReader::read($file);
			$this->assertTrue($this->getCleanedAst($lexerFactory->create(), $phpVersion, $code) === $this->getCleanedAst(new BodySkippingLexer($lexerFactory->create(), $phpVersion), $phpVersion, $code), $file);
		}
	}

	public static function dataSameCleanedAstOfBody(): iterable
	{
		$places = [
			'function' => 'function f() { %s }',
			'method' => 'class A { public int $x = 1; public function f() { %s } }',
			'method of a trait' => 'trait A { private $x; abstract function g(); static function &f() { %s } }',
			'method of an enum' => 'enum A: int { case B = 1; public function f() { %s } }',
			'closure' => '$a = function () use ($b) { %s };',
			'function in a closure' => '$a = function () { function f() { %s } };',
			'method in an arrow function' => '$a = fn () => new class { function f() { %s } };',
			'promoted constructor' => 'class A { public function __construct(public int $x, private $y = 1) { %s } }',
			'function in an unused branch' => 'if (PHP_VERSION_ID < 50000) { function f() { %s } }',
		];
		if (PHP_VERSION_ID >= 80400) {
			$places += [
				'hook' => 'class A { public int $x { get { %s } } }',
				'closure in a hook' => 'class A { public int $x { get { $a = function () { %s }; } } }',
				'function in a hook' => 'class A { public int $x = 1 { #[B] final &GET { function f() { %s } } } }',
				'method in a hook' => 'class A { public int $x { get { return new class { function f() { %s } }; } } public function g() { return $this->x; } }',
				'method in a short hook' => 'class A { public int $x { set(int $x) => new class { function f() { %s } }; get => 1; } }',
				'method in a second hook' => 'class A { public array $x = [1, 2] { get => [1, "}", "{$this->y}"]; set (#[B(")")] $x) { return new class { function f() { %s } }; } } }',
				'method in a hook of a trait' => 'trait A { public int $x { set { $a = new class { function f() { %s } }; } } }',
				'method in a hook in a method in a hook' => 'class A { public int $x { get { return new class { public int $y { get { return new class { function f() { %s } }; } } }; } } }',
				'method in a hook of a promoted property' => 'class A { public function __construct(public int $x { get { return new class { function f() { %s } }; } }) { echo 1; } }',
				'method in a hook of a promoted property without a body' => 'abstract class A { abstract public function __construct(public int $x { get { return new class { function f() { %s } }; } }); }',
				'constructor with a hook' => 'class A { public function __construct(public int $x { get => $this->x; }) { %s } }',
				'method after a hook' => 'class A { public int $x { get { return $this->x; } } public function f() { %s } }',
			];
		}

		foreach ($places as $placeName => $place) {
			foreach ([PHP_VERSION_ID, 80200] as $versionId) {
				yield $placeName . ' on ' . $versionId => ['<?php ' . $place . ' class Last { function last() { echo 1; } }', $versionId];
			}
		}
	}

	#[DataProvider('dataSameCleanedAstOfBody')]
	public function testSameCleanedAstOfBody(string $place, int $versionId): void
	{
		$phpVersion = new PhpVersion($versionId);
		$lexerFactory = new LexerFactory($phpVersion);
		$different = [];
		foreach (self::BODIES as $body) {
			$code = str_replace('%s', $body, $place);
			$expected = $this->getCleanedAst($lexerFactory->create(), $phpVersion, $code);
			if ($expected === $this->getCleanedAst(new BodySkippingLexer($lexerFactory->create(), $phpVersion), $phpVersion, $code)) {
				continue;
			}

			$different[] = $body;
		}
		$this->assertSame([], $different);
	}

	private function getCleanedAst(Lexer $lexer, PhpVersion $phpVersion, string $code): string
	{
		$parser = new CleaningParser(new SimpleParser((new PhpParserFactory($lexer, $phpVersion))->create(), new NameResolver()), $phpVersion);
		try {
			$result = serialize($parser->parseString($code));
		} catch (ParserErrorsException $e) {
			return implode("\n", array_map(static fn (Error $error): string => $error->getMessage() . serialize(array_diff_key($error->getAttributes(), ['startTokenPos' => 1, 'endTokenPos' => 1])), $e->getErrors()));
		}

		// the positions count only the tokens which were not left out
		return (string) preg_replace('~TokenPos";i:-?\d++~', 'TokenPos"', $result);
	}

	/**
	 * @param Token[] $tokens
	 */
	private function printTokens(array $tokens): string
	{
		return rtrim(implode('', $tokens), "\0");
	}

}
