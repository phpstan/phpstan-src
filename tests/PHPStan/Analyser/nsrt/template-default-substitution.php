<?php

namespace TemplateDefaultSubstitution;

use function PHPStan\Testing\assertType;

/**
 * @template T of int
 * @template U of int = T
 */
final class RefsEarlier
{
}

/**
 * @template K of array-key
 * @template V = list<K>
 */
final class Wrapped
{
}

/**
 * @template A
 * @template B = A
 * @template C = array<B, A>
 */
final class Chain
{
}

/**
 * @template T = U
 * @template U = 5
 */
final class Forward
{
}

/**
 * @template K
 */
final class Holder
{

	/**
	 * @param Wrapped<string> $w
	 */
	public function inClass(Wrapped $w): void
	{
		assertType('TemplateDefaultSubstitution\Wrapped<string, list<string>>', $w);
	}

	/**
	 * @template V
	 * @param Wrapped<int> $w
	 * @param V $v
	 */
	public function inMethod(Wrapped $w, $v): void
	{
		assertType('TemplateDefaultSubstitution\Wrapped<int, list<int>>', $w);
	}

}

/**
 * @param RefsEarlier<3> $refsEarlier
 * @param RefsEarlier<3, 4> $refsEarlierExplicit
 * @param Wrapped<string> $wrapped
 * @param Chain<int> $chain
 * @param Chain<int, string> $chainPartial
 * @param Forward<1> $forward
 * @param Forward $forwardBare
 */
function test(
	RefsEarlier $refsEarlier,
	RefsEarlier $refsEarlierExplicit,
	Wrapped $wrapped,
	Chain $chain,
	Chain $chainPartial,
	Forward $forward,
	Forward $forwardBare,
): void
{
	assertType('TemplateDefaultSubstitution\RefsEarlier<3, 3>', $refsEarlier);
	assertType('TemplateDefaultSubstitution\RefsEarlier<3, 4>', $refsEarlierExplicit);
	assertType('TemplateDefaultSubstitution\Wrapped<string, list<string>>', $wrapped);
	assertType('TemplateDefaultSubstitution\Chain<int, int, array<int, int>>', $chain);
	assertType('TemplateDefaultSubstitution\Chain<int, string, array<string, int>>', $chainPartial);
	assertType('TemplateDefaultSubstitution\Forward<1, 5>', $forward);
	assertType('TemplateDefaultSubstitution\Forward', $forwardBare);
}

/**
 * @template K of array-key
 * @param Wrapped<K> $w
 * @param K $k
 */
function withOwnTemplate(Wrapped $w, $k): void
{
	assertType('TemplateDefaultSubstitution\Wrapped<K of (int|string) (function TemplateDefaultSubstitution\withOwnTemplate(), argument), list<K of (int|string) (function TemplateDefaultSubstitution\withOwnTemplate(), argument)>>', $w);
}

/**
 * @template X
 * @template T = U
 * @template U = V
 * @template V = string
 */
final class ForwardChain
{

}

/**
 * @template X
 * @template T = array<U, V>
 * @template U of array-key = V
 * @template V of array-key = 'k'
 */
final class ForwardChainWrapped
{

}

/**
 * @param ForwardChain<int> $chain
 * @param ForwardChain<int, 1> $chainFirstGiven
 * @param ForwardChainWrapped<int> $wrapped
 */
function forwardChains($chain, $chainFirstGiven, $wrapped): void
{
	assertType('TemplateDefaultSubstitution\ForwardChain<int, string, string, string>', $chain);
	assertType('TemplateDefaultSubstitution\ForwardChain<int, 1, string, string>', $chainFirstGiven);
	assertType("TemplateDefaultSubstitution\\ForwardChainWrapped<int, array<'k', 'k'>, 'k', 'k'>", $wrapped);
}
