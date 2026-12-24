<?php

namespace ClassTemplateStub;

/**
 * @template T of string = Slot
 * @phpstan-type Slot 'select'|'where'
 */
class Query
{

	/** @param T $key */
	public function bind(string $key): void
	{
	}

}

/**
 * @template T = Node
 * @phpstan-type Node string|array<Node>
 */
class Tree
{

	/** @param Node $value */
	public function add($value): void
	{
	}

}

/**
 * @template T = Loop
 * @phpstan-type Loop Loop
 */
class Circular
{
}

(new Query())->bind('where');
(new Query())->bind('bad');
(new Tree())->add(1);
