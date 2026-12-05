<?php declare(strict_types = 1);

namespace RandomAndClock;

use Random\Randomizer;

function twoChances(Randomizer $randomizer): bool
{
	return $randomizer->getInt(1, 6) === 6 || $randomizer->getInt(1, 6) === 6;
}

function waitForNextSecond(): void
{
	if (strftime('%S') === '59') {
		usleep(1000000);
		if (strftime('%S') === '59') {
			echo 'still';
		}
	}
}
