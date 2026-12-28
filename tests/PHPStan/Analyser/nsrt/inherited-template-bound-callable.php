<?php // lint >= 8.1

declare(strict_types = 1);

namespace InheritedTemplateBoundCallable;

use function PHPStan\Testing\assertType;

/**
 * @template T
 * @template TOwner
 */
class Link
{
}

abstract class Owner
{

	/**
	 * @template T
	 * @template L of Link<T, $this>
	 * @param L $link
	 */
	abstract public function follow(Link $link): void;

}

abstract class Team extends Owner
{
}

function check(Team $team): void
{
	assertType('Closure<T of mixed, L of InheritedTemplateBoundCallable\Link<T, InheritedTemplateBoundCallable\Team>>(L): void', $team->follow(...));
}
