<?php

namespace Bug16037Rule;

class Animal {}
class Dog extends Animal {}

/** @template T */
class Inv {
	/** @param T $v */
	public function set($v): void {}
}

/** @param Inv<*> $star */
function viaInstanceof(Inv $star): void {
	if ($star instanceof Inv) {
	}
	$star->set(1);
}

/** @param Inv<*> $star */
function viaIsA(Inv $star): void {
	if (is_a($star, Inv::class)) {
	}
	$star->set(1);
}

/** @param Inv<covariant Animal>|null $cov */
function viaNullable(?Inv $cov): void {
	if ($cov instanceof Inv) {
		$cov->set(new Dog());
	}
}
