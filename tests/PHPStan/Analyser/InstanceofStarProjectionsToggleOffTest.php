<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Testing\TypeInferenceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_merge;

/**
 * With star projections for instanceof off, a type argument that the subject's
 * known supertypes do not determine is the default or bound, as for the class alone.
 */
class InstanceofStarProjectionsToggleOffTest extends TypeInferenceTestCase
{

	/** @return iterable<mixed> */
	public static function dataFileAsserts(): iterable
	{
		yield from self::gatherAssertTypes(__DIR__ . '/data/instanceof-uninferred-type-arguments-off.php');
	}

	/**
	 * @param mixed ...$args
	 */
	#[DataProvider('dataFileAsserts')]
	#[RequiresPhp('>= 8.0.0')]
	public function testFileAsserts(
		string $assertType,
		string $file,
		...$args,
	): void
	{
		$this->assertFileAsserts($assertType, $file, ...$args);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return array_merge(parent::getAdditionalConfigFiles(), [
			__DIR__ . '/../../../conf/bleedingEdge.neon',
			__DIR__ . '/instanceof-star-projections-off.neon',
		]);
	}

}
