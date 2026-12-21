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
	/**
	 * @param T $v
	 * @return (T is int ? 'int' : 'other')
	 */
	public function put(mixed $v): string { $this->v = $v; return is_int($v) ? 'int' : 'other'; }
	/**
	 * @param T $v
	 * @return $this
	 */
	public function with(mixed $v): self { $this->v = $v; return $this; }
}

/** @template U */
final class Node
{
	/** @param U $inner */
	public function __construct(public mixed $inner) {}
}

/** @param Box<int> $b */
function fill(Box $b): void
{
	$b->set(5);
}

function linkedList(): void
{
	$b = new Box(null);
	$b->set(new Node($b->get()));
	assertType('Bug16041\Box<Bug16041\Node<null>|null>', $b);
	assertType('Bug16041\Node<null>|null', $b->get());
}

function linkedListInLoop(): void
{
	$b = new Box(null);
	foreach ([1, 2, 3] as $_) {
		$b->set(new Node($b->get()));
	}
	assertType('Bug16041\Box<__recursive<Bug16041\Node<__recursion|null>>|null>', $b);

	$node = $b->get();
	if ($node !== null) {
		assertType('__recursive<Bug16041\Node<__recursion|null>>|null', $node->inner);
	}
}

function loopAlsoWritesAnotherNode(): void
{
	$b = new Box(null);
	foreach ([1, 2, 3] as $_) {
		$b->set(new Node($b->get()));
		$b->set(new Node(1));
	}
	assertType('Bug16041\Box<Bug16041\Node<mixed>|null>', $b);
}

function readSeesTheWriteOfItsOwnArgument(): void
{
	$b = new Box('a');
	assertType("'int'|'other'", $b->put(1));
	assertType("Bug16041\Box<1|'a'>", $b);
}

function returnedObjectIsNotWhatTheReadSaw(): void
{
	$b = new Box(0);
	$b->with('x');
	fill($b);
	assertType('Bug16041\Box<int>', $b);
}

function writtenWhereTheReadDoesNotSeeIt(): void
{
	$b = new Box(0);
	$b->set(1);
	fill($b);
	assertType('int', $b->get());
}
