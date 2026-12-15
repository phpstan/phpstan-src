<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16041;

use function PHPStan\Testing\assertType;

/** @template T */
final class Box
{
	/** @param T $v */
	public function __construct(private mixed $v) {}
	/** @return T */
	public function get(): mixed { return $this->v; }
	/** @param T $v */
	public function set(mixed $v): void { $this->v = $v; }
}

/** @template U */
final class Node
{
	/** @param U $inner */
	public function __construct(public mixed $inner) {}
}

function linkedList(): void
{
	$b = new Box(null);
	$b->set(new Node($b->get()));
	assertType('Bug16041\Box<__recursive<Bug16041\Node<__recursion|null>>|null>', $b);
	assertType('__recursive<Bug16041\Node<__recursion|null>>|null', $b->get());

	$node = $b->get();
	if ($node !== null) {
		assertType('__recursive<Bug16041\Node<__recursion|null>>|null', $node->inner);
	}
}

function alsoWritesAnotherNode(): void
{
	$b = new Box(null);
	$b->set(new Node($b->get()));
	$b->set(new Node(1));
	assertType('Bug16041\Box<Bug16041\Node<mixed>|null>', $b);
}
