<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Testing\TypeInferenceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use const PHP_VERSION_ID;

class Bug16049Test extends TypeInferenceTestCase
{

	public static function dataFileAsserts(): iterable
	{
		if (PHP_VERSION_ID < 80000) {
			return [];
		}

		yield from self::gatherAssertTypes(__DIR__ . '/data/bug-16049.php');
	}

	/**
	 * @param mixed ...$args
	 */
	#[DataProvider('dataFileAsserts')]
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
		return [
			__DIR__ . '/../../../conf/bleedingEdge.neon',
			__DIR__ . '/bug-16049.neon',
		];
	}

}
