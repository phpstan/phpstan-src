<?php // lint < 8.0

use function PHPStan\Testing\assertType;

function () {
	if (!is_real($realFloat)) {
		throw new \Exception();
	}

	assertType('float', $realFloat);
};
