<?php declare(strict_types = 1);

namespace ClosureThisWhereBoundProperties;

use Closure;

class Foo
{

	private string $secret = 's';

	public function getSecret(): string
	{
		return $this->secret;
	}

}

function boundWithScope(Foo $foo): void
{
	$c = function () {
		return $this->secret;
	};
	Closure::bind($c, $foo, Foo::class)();
}

function boundWithoutScope(Foo $foo): void
{
	$c = function () {
		return $this->secret;
	};
	Closure::bind($c, $foo)();
}
