<?php // lint >= 8.3

declare(strict_types = 1);

namespace SideEffectsRandomClockPhp83;

use Random\Randomizer;
use function PHPStan\Testing\assertType;

final class RandomizerCoverage
{
	public function retryWithJitter(Randomizer $randomizer): void
	{
		if ($randomizer->getFloat(0.0, 1.0) === 0.5) {
			assertType('float', $randomizer->getFloat(0.0, 1.0));
		}
	}

	public function sampleRequest(Randomizer $randomizer): void
	{
		if ($randomizer->nextFloat() === 0.5) {
			assertType('float', $randomizer->nextFloat());
		}
	}

	public function generateShortCode(Randomizer $randomizer): void
	{
		if ($randomizer->getBytesFromString('abc', 3) === 'abc') {
			assertType('non-empty-string', $randomizer->getBytesFromString('abc', 3));
		}
	}
}
