<?php declare(strict_types = 1);

namespace ClosureThisWhereBound;

use Closure;
use stdClass;
use function PHPStan\Testing\assertType;

class Foo
{

	public int $x = 1;

}

/**
 * @param-closure-this Foo $cb
 */
function runWithFoo(callable $cb): void
{
}

class Runner
{

	/**
	 * @param-closure-this Foo $cb
	 */
	public static function runStatic(callable $cb): void
	{
	}

	/**
	 * @param-closure-this Foo $cb
	 */
	public function run(Closure $cb): void
	{
	}

}

function bound(): void
{
	$closure = function () {
		assertType('stdClass', $this);
	};
	$arrowFunction = fn () => assertType('stdClass', $this);

	$object = new stdClass();
	Closure::bind($closure, $object, $object)();
	Closure::bind($arrowFunction, $object, $object)();
	assertType('Closure(): void', $closure);
}

function boundWithoutScope(Foo $foo): void
{
	$closure = function () {
		assertType('ClosureThisWhereBound\\Foo', $this);
		return $this->x;
	};
	$arrowFunction = fn () => assertType('ClosureThisWhereBound\\Foo', $this);

	Closure::bind($closure, $foo)();
	Closure::bind($arrowFunction, $foo)();
}

function boundToClassName(Foo $foo): void
{
	$closure = function () {
		assertType('ClosureThisWhereBound\\Foo', $this);
	};
	Closure::bind($closure, $foo, Foo::class)();
}

function boundTwice(Foo $foo, stdClass $std): void
{
	$closure = function () {
		assertType('ClosureThisWhereBound\\Foo|stdClass', $this);
	};
	$arrowFunction = fn () => assertType('ClosureThisWhereBound\\Foo|stdClass', $this);

	Closure::bind($closure, $foo)();
	Closure::bind($closure, $std)();
	Closure::bind($arrowFunction, $foo)();
	Closure::bind($arrowFunction, $std)();
}

function paramClosureThis(Runner $runner): void
{
	$closure = function () {
		assertType('ClosureThisWhereBound\\Foo', $this);
	};
	$arrowFunction = fn () => assertType('ClosureThisWhereBound\\Foo', $this);
	runWithFoo($closure);
	runWithFoo($arrowFunction);

	$staticCallClosure = function () {
		assertType('ClosureThisWhereBound\\Foo', $this);
	};
	Runner::runStatic($staticCallClosure);

	$methodCallClosure = function () {
		assertType('ClosureThisWhereBound\\Foo', $this);
	};
	$runner->run($methodCallClosure);
}

function boundAndPassedWithClosureThis(stdClass $std): void
{
	$closure = function () {
		assertType('ClosureThisWhereBound\\Foo|stdClass', $this);
	};
	Closure::bind($closure, $std)();
	runWithFoo($closure);
}

class Creator
{

	public function bound(Foo $foo): void
	{
		$closure = function () {
			assertType('ClosureThisWhereBound\\Foo', $this);
		};
		$arrowFunction = fn () => assertType('ClosureThisWhereBound\\Foo', $this);
		Closure::bind($closure, $foo)();
		Closure::bind($arrowFunction, $foo)();
	}

	public function boundAndInvoked(Foo $foo): void
	{
		$closure = function () {
			assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		};
		$arrowFunction = fn () => assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		Closure::bind($closure, $foo)();
		Closure::bind($arrowFunction, $foo)();
		$closure();
		$arrowFunction();
	}

	public function boundAndPassed(Foo $foo): void
	{
		$closure = function () {
			assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		};
		$arrowFunction = fn () => assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		Closure::bind($closure, $foo)();
		Closure::bind($arrowFunction, $foo)();
		array_map($closure, []);
		array_map($arrowFunction, []);
	}

	public function boundAndReturned(Foo $foo): Closure
	{
		$closure = function () {
			assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		};
		Closure::bind($closure, $foo)();

		return $closure;
	}

	public function boundAndReboundWithBindTo(Foo $foo): void
	{
		$closure = function () {
			assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		};
		Closure::bind($closure, $foo)();
		$closure->bindTo($foo)();
	}

	public function boundToNull(): void
	{
		$closure = function () {
			assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		};
		Closure::bind($closure, null)();
	}

	public function notBound(): void
	{
		$closure = function () {
			assertType('$this(ClosureThisWhereBound\\Creator)', $this);
		};
		$closure();
	}

	public function nested(Foo $foo): void
	{
		$closure = function () {
			assertType('ClosureThisWhereBound\\Foo', $this);
			$inner = function () {
				assertType('ClosureThisWhereBound\\Foo', $this);
			};
			$inner();
		};
		Closure::bind($closure, $foo)();
	}

}
