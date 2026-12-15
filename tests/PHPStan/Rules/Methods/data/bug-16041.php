<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16041Rule;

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

	public function name(): string { return ''; }
}

function linkedList(): void
{
	$b = new Box(null);
	$b->set(new Node($b->get()));
	$b->get()->nonexistent();
	$b->get()->name();
}
