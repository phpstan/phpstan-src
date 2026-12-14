<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16040;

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

function stringThenCounter(): void
{
	$b = new Box(0);
	$b->set('string');
	$b->set($b->get() + 1); // TypeError at runtime: Unsupported operand types: string + int
	assertType('Bug16040\\Box<0|1|\'string\'>', $b);
	assertType('0|1|\'string\'', $b->get());
}

function counterThenString(): void
{
	$b = new Box(0);
	$b->set($b->get() + 1);
	$b->set('string');
	assertType('Bug16040\\Box<0|1|\'string\'>', $b);
	assertType('0|1|\'string\'', $b->get());
}

function nestedCounter(): void
{
	$b = new Box([0]);
	$b->set(['string']);
	$b->set([$b->get()[0] + 1]);
	assertType('Bug16040\\Box<array{\'string\'}|array{0}|array{1}>', $b);
}
