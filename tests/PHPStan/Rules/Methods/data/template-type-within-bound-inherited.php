<?php declare(strict_types = 1);

namespace TemplateTypeWithinBoundInherited;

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

	/** @return Link<int, $this> */
	abstract public function members(): Link;

	public function check(Other $other): void
	{
		$this->follow($this->members());
		$this->follow($other->members());
	}

}

abstract class Other extends Owner
{

	/** @return Link<int, $this> */
	abstract public function members(): Link;

}

function check(Team $team, Other $other): void
{
	$team->follow($team->members());
	$team->follow($other->members());
}
