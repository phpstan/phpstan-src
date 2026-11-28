<?php

namespace ClassTemplateCircularBound;

/**
 * @template A of B
 * @template B of A
 */
class ClassCycle
{

}

/**
 * @template T of T
 */
interface InterfaceSelfCycle
{

}

/**
 * @template T of T|null
 */
trait TraitSelfCycle
{

}

class Foo
{

	/**
	 * @template U of V
	 * @template V of U
	 * @param U $u
	 * @param V $v
	 */
	public function methodCycle($u, $v): void
	{
	}

}

/**
 * @method void magic<A of B, B of A>(A $a, B $b)
 */
class MagicCycle
{

}
