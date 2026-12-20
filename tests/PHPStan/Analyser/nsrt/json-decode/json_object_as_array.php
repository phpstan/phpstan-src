<?php

namespace Analyser\JsonDecode;

use function PHPStan\Testing\assertType;

// @see https://3v4l.org/YFlHF
function ($mixed) {
	$value = json_decode($mixed, null, 512, JSON_OBJECT_AS_ARRAY);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);
};

function ($mixed) {
	$flagsAsVariable = JSON_OBJECT_AS_ARRAY;

	$value = json_decode($mixed, null, 512, $flagsAsVariable);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);
};

function ($mixed) {
	$value = json_decode($mixed, null, 512, JSON_OBJECT_AS_ARRAY | JSON_BIGINT_AS_STRING);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value);
};

function ($mixed) {
	$value = json_decode($mixed, null);
	assertType('__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
};

function ($mixed, $unknownFlags) {
	$value = json_decode($mixed, null, 512, $unknownFlags);
	assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>|__recursive<(bool|float|int|list<__recursion>|stdClass|string|null)>', $value);
};

function(string $json, ?bool $asArray): void {
	/** @var '{}'|'null' $json */

	$value = json_decode($json, null, 512, JSON_OBJECT_AS_ARRAY);
	assertType('array{}|null', $value);
};
