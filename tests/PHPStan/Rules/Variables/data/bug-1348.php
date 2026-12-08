<?php declare(strict_types = 1);

namespace Bug1348;

use Closure;
use stdClass;

function doFoo(): void
{
	$closure = function () {
		$this->foo = 'bar';
	};

	$object = new stdClass();
	Closure::bind($closure, $object, $object)();

	Closure::bind(
		function () {
			$this->foo = 'bar';
		},
		$object,
		$object
	)();
}

function invokedUnbound(): void
{
	$closure = function () {
		$this->foo = 'bar';
	};

	$object = new stdClass();
	Closure::bind($closure, $object, $object)();
	$closure();
}

function staticClosures(): void
{
	$closure = static function () {
		$this->foo = 'bar';
	};
	$arrowFunction = static fn () => $this->foo;

	$object = new stdClass();
	Closure::bind($closure, $object, $object)();
	Closure::bind($arrowFunction, $object, $object)();
}
