<?php

namespace MultiAssign;

use function PHPStan\Testing\assertType;

function (): void {
	$foo = $bar = $baz = null;
	assertType('null', $foo);
	assertType('null', $bar);
	assertType('null', $baz);
	if (!$foo) {
		assertType('null', $foo);
		assertType('null', $bar);
		assertType('null', $baz);
	}

	if (!$bar) {
		assertType('null', $foo);
		assertType('null', $bar);
		assertType('null', $baz);
	}
};

function (bool $b): void {
	$foo = $bar = $baz = $b;
	if ($b) {
		assertType('true', $b);
		assertType('true', $foo);
		assertType('true', $bar);
		assertType('true', $baz);
	} else {
		assertType('false', $b);
		assertType('false', $foo);
		assertType('false', $bar);
		assertType('false', $baz);
	}
};

function (bool $b): void {
	$foo = $bar = $baz = $b;
	if ($foo) {
		assertType('true', $b);
		assertType('true', $foo);
		assertType('true', $bar);
		assertType('true', $baz);
	} else {
		assertType('false', $b);
		assertType('false', $foo);
		assertType('false', $bar);
		assertType('false', $baz);
	}
};

function (bool $b): void {
	$foo = $bar = $baz = $b;
	if ($bar) {
		assertType('true', $b);
		assertType('true', $foo);
		assertType('true', $bar);
		assertType('true', $baz);
	} else {
		assertType('false', $b);
		assertType('false', $foo);
		assertType('false', $bar);
		assertType('false', $baz);
	}
};

function (bool $b): void {
	$foo = $bar = $baz = $b;
	if ($baz) {
		assertType('true', $b);
		assertType('true', $foo);
		assertType('true', $bar);
		assertType('true', $baz);
	} else {
		assertType('false', $b);
		assertType('false', $foo);
		assertType('false', $bar);
		assertType('false', $baz);
	}
};
