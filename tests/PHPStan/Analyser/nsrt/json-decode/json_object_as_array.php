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

function () {
	// a numeric key of a JSON object decodes to an int key
	$value = json_decode('{"1":{"2":[3,{"4":5}]}}', null, 512, JSON_OBJECT_AS_ARRAY);
	assertType('array{1: array{2: array{3, array{4: 5}}}}', $value);
};

function ($mixed) {
	$value = json_decode($mixed, null, 512, JSON_OBJECT_AS_ARRAY);
	if (!is_array($value)) {
		return;
	}

	foreach ($value as $key => $item) {
		assertType('(int|string)', $key);
		assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $item);
	}

	if (isset($value[1]) && is_array($value[1])) {
		assertType('array<__recursive<(array<__recursion>|bool|float|int|string|null)>>', $value[1]);
		assertType('__recursive<(array<__recursion>|bool|float|int|string|null)>', $value[1][2]);
	}
};
