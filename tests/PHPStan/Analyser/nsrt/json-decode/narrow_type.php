<?php

namespace Analyser\JsonDecode;

use function PHPStan\Testing\assertType;

$value = json_decode('true');
assertType('true', $value);

$value = json_decode('1');
assertType('1', $value);

$value = json_decode('1.5');
assertType('1.5', $value);

$value = json_decode('false');
assertType('false', $value);

$value = json_decode('{}');
assertType('stdClass', $value);

$value = json_decode('[1, 2, 3]');
assertType('array{1, 2, 3}', $value);


function ($mixed) {
	$value = json_decode($mixed);
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
};

function ($mixed) {
	$value = json_decode($mixed, false);
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
};

function ($mixed, $asArray) {
	$value = json_decode($mixed, $asArray);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
};

function(string $json, ?bool $asArray): void {
	/** @var '{}'|'null' $json */
	$value = json_decode($json);
	assertType('stdClass|null', $value);

	$value = json_decode($json, true);
	assertType('array{}|null', $value);

	$value = json_decode($json, $asArray);
	assertType('array{}|stdClass|null', $value);

	$value = json_decode($json, 'foo');
	assertType('array{}|null', $value);

	$value = json_decode($json, 0);
	assertType('stdClass|null', $value);
};

function ($mixed) {
	$value = json_decode($mixed, 1);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);

	$value = json_decode($mixed, 0);
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
};

/**
 * @param array{string, bool} $args
 */
function (array $args) {
	$value = json_decode(...$args);
	assertType('mixed', $value);
};

/**
 * @param true|1 $trueOrOne
 * @param false|'0' $falseOrZeroString
 * @param 1|'yes' $truthyScalars
 * @param true|0 $trueOrZero
 * @param bool $bool
 * @param bool|int $boolOrInt
 * @param true|null $trueOrNull
 * @param false|null $falseOrNull
 */
function decodeWithScalarUnions($mixed, $trueOrOne, $falseOrZeroString, $truthyScalars, $trueOrZero, $bool, $boolOrInt, $trueOrNull, $falseOrNull): void
{
	assertType('1|true', $trueOrOne);

	$value = json_decode($mixed, $trueOrOne);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);

	$value = json_decode($mixed, $falseOrZeroString);
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);

	$value = json_decode($mixed, $truthyScalars);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);

	$value = json_decode($mixed, $trueOrZero);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);

	$value = json_decode($mixed, $bool);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);

	$value = json_decode($mixed, $boolOrInt);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);

	// a null second argument leaves the choice to JSON_OBJECT_AS_ARRAY
	$value = json_decode($mixed, $trueOrNull);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);

	$value = json_decode($mixed, $trueOrNull, 512, JSON_OBJECT_AS_ARRAY);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);

	$value = json_decode($mixed, $falseOrNull);
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);

	$value = json_decode($mixed, $falseOrNull, 512, JSON_OBJECT_AS_ARRAY);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
}
