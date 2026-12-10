<?php // lint >= 8.3

declare(strict_types = 1);

namespace Bug14467;

use DateTime;

use function PHPStan\dumpType;
use function PHPStan\Testing\assertType;

class FooException extends \Exception {}

class Foo {
	/** @throws FooException */
	public function modify(string $string): void {}
}

function test(DateTime|Foo $object, string $string): void {
	try {
		$object->modify($string);
	} catch (\DateMalformedStringException) {
		
	} catch (FooException) {
		
	}
}

function test2(Foo|DateTime $object, string $string): void {
	try {
		$object->modify($string);
	} catch (\DateMalformedStringException) {
		
	} catch (FooException) {
		
	}
}
