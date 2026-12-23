<?php

namespace JsonDecodeRecursiveTypeOff;

use function PHPStan\Testing\assertType;

function ($mixed, $asArray) {
	assertType('mixed', json_decode($mixed));
	assertType('mixed~object', json_decode($mixed, true));
	assertType('mixed', json_decode($mixed, $asArray));
	assertType('mixed', json_decode($mixed, 1));
	assertType('stdClass', json_decode('{"a":1}', $asArray));
	assertType('stdClass', json_decode('{"a":1}', 1));
};

/**
 * @param array{string, bool} $args
 */
function (array $args) {
	assertType('mixed', json_decode(...$args));
};
