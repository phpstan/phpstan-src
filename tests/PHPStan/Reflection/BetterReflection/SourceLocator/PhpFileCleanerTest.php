<?php declare(strict_types = 1);

namespace PHPStan\Reflection\BetterReflection\SourceLocator;

use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use function preg_match;
use const PREG_OFFSET_CAPTURE;

final class PhpFileCleanerTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string, string|null}>
	 */
	public static function dataNextStops(): iterable
	{
		yield 'brace' => ['before {after', '{'];
		yield 'closing brace' => ['before }after', '}'];
		yield 'double quote' => ['before "after', '"'];
		yield 'single quote' => ["before 'after", "'"];
		yield 'close tag' => ['before ?>after', '?>'];
		yield 'heredoc' => ['before <<<NOWDOC', '<<<'];
		yield 'line comment' => ['before //after', '//'];
		yield 'block comment' => ['before /*after', '/*'];
		yield 'class' => ['before class A', 'class'];
		yield 'interface' => ['before interface I', 'interface'];
		yield 'trait' => ['before trait T', 'trait'];
		yield 'enum' => ['before enum E', 'enum'];
		yield 'const lowercase' => ['before const X', 'const'];
		yield 'const uppercase' => ['before CONST X', null];
		yield 'define lowercase' => ['before define(X)', 'define'];
		yield 'define uppercase' => ['before DEFINE(X)', null];
		yield 'no stop' => ['before lorem ipsum', null];
		yield 'class variable name' => ['$class = 1', null];
		yield 'class constant expression' => ['Foo::class', null];
		yield 'object property named class' => ['$object->class', null];
	}

	#[DataProvider('dataNextStops')]
	public function testNextStopRegex(string $contents, string|null $expected): void
	{
		$reflection = new ReflectionClass(PhpFileCleaner::class);
		$constant = $reflection->getReflectionConstant('NEXT_STOP_REGEX');
		$this->assertNotFalse($constant);
		$pattern = $constant->getValue();
		$this->assertIsString($pattern);

		$matched = preg_match($pattern, $contents, $matches, PREG_OFFSET_CAPTURE);
		if ($expected === null) {
			$this->assertSame(0, $matched);
			return;
		}

		$this->assertSame(1, $matched);
		$this->assertSame($expected, $matches[0][0]);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function dataClean(): iterable
	{
		yield 'plain code' => ['<?php lorem ipsum', '<?php lorem ipsum'];
		yield 'strings' => ['<?php "text class C {}"; class D {}', '<?php null; class D {}'];
		yield 'single-quoted strings' => ["<?php 'text class C {}'; class D {}", '<?php null; class D {}'];
		yield 'line comments' => ["<?php // class C {}\nclass D {}", "<?php \nclass D {}"];
		yield 'block comments' => ['<?php /* class C {} */ class D {}', '<?php  class D {}'];
		yield 'heredoc' => ["<?php \$text = <<<TEXT\nclass C {}\nTEXT;\nclass D {}", "<?php \$text = null;\nclass D {}"];
		yield 'braces' => ['<?php class A { const X = 1; }', '<?php class A { class_const X = 1; }'];
		yield 'close tag' => ['<?php class A {} ?> <b>class B</b> <?php class C {}', '<?php class A {} ?><?php class C {}'];
		yield 'define' => ['<?php define("FOO", 1); class A {}', '<?php  define("FOO", 1); class A {}'];
	}

	#[DataProvider('dataClean')]
	public function testClean(string $contents, string $expected): void
	{
		$this->assertSame($expected, (new PhpFileCleaner())->clean($contents, 100));
	}

}
