<?php declare(strict_types = 1);

namespace Bug16037;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

class Animal {}
class Dog extends Animal {}

/** @template T */
class Inv {
	/** @param T $v */
	public function set($v): void {}
}

/**
 * @template U
 * @extends Inv<U>
 */
class SubInv extends Inv {}

/** @param Inv<*> $star */
function viaInstanceof(Inv $star): void {
	if ($star instanceof Inv) {
		assertType('Bug16037\Inv<*>', $star);
	}
	assertType('Bug16037\Inv<*>', $star);
}

/** @param Inv<*> $star */
function viaIsA(Inv $star): void {
	if (is_a($star, Inv::class)) {
		assertType('Bug16037\Inv<*>', $star);
	}
	assertType('Bug16037\Inv<*>', $star);
}

/** @param Inv<covariant Animal>|null $cov */
function viaNullable(?Inv $cov): void {
	if ($cov instanceof Inv) {
		assertType('Bug16037\Inv<covariant Bug16037\Animal>', $cov);
	}
	assertType('Bug16037\Inv<covariant Bug16037\Animal>|null', $cov);
}

/** @param Inv<*>|null $star */
function viaNullableIsA(?Inv $star): void {
	if (is_a($star, Inv::class)) {
		assertType('Bug16037\Inv<*>', $star);
	}
}

/** @param Inv<*> $star */
function viaDynamicInstanceof(Inv $star): void {
	$class = Inv::class;
	if ($star instanceof $class) {
		assertType('Bug16037\Inv<*>', $star);
	}
}

/**
 * @param class-string<Dog> $dogClass
 * @param Dog $dog
 */
function narrowerPhpDocDoesNotReachNativeType(string $dogClass, Animal $dog): void {
	if (is_a($dogClass, Animal::class, true)) {
		assertType('class-string<Bug16037\Dog>', $dogClass);
		assertNativeType('class-string<Bug16037\Animal>', $dogClass);
	}
	$class = Animal::class;
	if ($dog instanceof $class) {
		assertType('Bug16037\Dog', $dog);
		assertNativeType('Bug16037\Animal', $dog);
	}
}

/**
 * @param Inv<*> $star
 * @param Inv<covariant Animal> $cov
 * @param Inv<contravariant Dog> $contra
 */
function subclass(Inv $star, Inv $cov, Inv $contra): void {
	if ($star instanceof SubInv) {
		assertType('Bug16037\SubInv<*>', $star);
	}
	if ($cov instanceof SubInv) {
		assertType('Bug16037\SubInv<covariant Bug16037\Animal>', $cov);
	}
	if ($contra instanceof SubInv) {
		assertType('Bug16037\SubInv<contravariant Bug16037\Dog>', $contra);
	}
}
