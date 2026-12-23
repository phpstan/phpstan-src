<?php

namespace JsonDecodeStub;

use function PHPStan\Testing\assertType;

function (string $json) {
	assertType('(array<string, __recursive<(array<__recursion>|bool|float|int|string|null)>>|null)', json_decode($json, true));
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', json_decode($json));
};
