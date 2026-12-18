<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Testing\TypeInferenceTestCase;

class Bug16049Test extends TypeInferenceTestCase
{

	public function testFileAsserts(): void
	{
		// analysed here, not in a data provider, so that mutation testing counts the code it covers
		foreach (self::gatherAssertTypes(__DIR__ . '/data/bug-16049.php') as $args) {
			$this->assertFileAsserts(...$args);
		}
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/../../../conf/bleedingEdge.neon',
			__DIR__ . '/bug-16049.neon',
		];
	}

}
