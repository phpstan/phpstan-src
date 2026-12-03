<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug12725;

class HelloWorld
{
	/**
	 * @param array{a?: string, 0: string, 1: string} $a
	 * @param array{a: string, 0: string, 1: string} $b
	 * @param array{-1?: string, 0: string, 1: string} $c
	 * @param array{-1: string, 0: string, 1: string} $d
	 * @param array{0: string, 1: string} $e
	 * @param array{1: string, 0: string} $f
	 */
	public function sayHello(array $a, array $b, array $c, array $d, array $e, array $f): void
	{
		if (array_is_list($a)) { // maybe a list - should *not* be reported
			
		}
		if (array_is_list($b)) { // can't be a list - reported
			
		}
		if (array_is_list($c)) { // maybe a list - should *not* be reported
			
		}
		if (array_is_list($d)) { // can't be a list - reported
			
		}
		if (array_is_list($e)) { // maybe a list - should *not* be reported
			
		}
		if (array_is_list($f)) { // maybe a list - should *not* be reported
			
		}
	}
}

(new HelloWorld)->sayHello(
	a: ['x', 'y'], // a list
	b: ['x', 'y', 'a' => 'a'],  // not a list
	c: ['x', 'y'], // a list
	d: ['x', 'y', -1 => 'z'], // not a list
	e: [1 => 'x', 0 =>  'y'], // not a list
	f: [0 => 'x', 1 => 'y'], // not a list
);

