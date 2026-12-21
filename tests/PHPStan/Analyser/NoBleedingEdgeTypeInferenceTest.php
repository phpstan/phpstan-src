<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Testing\TypeInferenceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runs without bleeding edge.
 */
class NoBleedingEdgeTypeInferenceTest extends TypeInferenceTestCase
{

	public static function dataAsserts(): iterable
	{
		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-15534.php');
		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-15736.php');
		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-15749.php');
		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-15760.php');
		yield from self::gatherAssertTypes(__DIR__ . '/nsrt/bug-15780.php');
		// a list that names its keys describes itself as list{...} only with bleeding edge
		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-15820-no-bleeding-edge.php');
		yield from self::gatherAssertTypes(__DIR__ . '/nsrt/bug-15860.php');
		yield from self::gatherAssertTypes(__DIR__ . '/nsrt/bug-15869.php');
		yield from self::gatherAssertTypes(__DIR__ . '/nsrt/debug-backtrace.php');
		// a shape whose keys come in any order lists them in the order the merges building it come to
		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-15870-no-bleeding-edge.php');
		yield from self::gatherAssertTypes(__DIR__ . '/data/dependent-array-unions.php');
		// a shape that does not say whether it is sealed gives a general array with offsets
		yield from self::gatherAssertTypes(__DIR__ . '/data/array-merge-replace-integer-offsets-no-bleeding-edge.php');
	}

	/**
	 * @param mixed ...$args
	 */
	#[DataProvider('dataAsserts')]
	public function testAsserts(
		string $assertType,
		string $file,
		...$args,
	): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public function testCountOfShapeThatCanHaveKeysItDoesNotList(): void
	{
		// analysed here, not in a data provider, so that mutation testing counts the code it covers
		foreach (self::gatherAssertTypes(__DIR__ . '/data/count-shape-no-bleeding-edge.php') as $args) {
			$this->assertFileAsserts(...$args);
		}
	}

}
