<?php declare(strict_types = 1); // lint >= 8.0

namespace Bug16027Methods;

class A
{
	public int $n = 0;
	public function equals(A $other): bool { return $this->n === $other->n; }
}

class B
{
	public string $n = '';
	public function equals(B $other): bool { return $this->n === $other->n; }
}

function compareWithClone(A|B $ab): bool
{
	$copy = clone $ab;
	return $ab->equals($copy);
}

function compareWithCloneOfOther(A|B $ab, A|B $other): bool
{
	$copy = clone $other;
	return $ab->equals($copy);
}

abstract class IntBox
{
	/** @return list<int> */
	abstract public function all(): array;
	abstract public function take(int $v): void;
}

abstract class StringBox
{
	/** @return list<string> */
	abstract public function all(): array;
	abstract public function take(string $v): void;
}

function foreachOverCall(IntBox|StringBox $box): void
{
	foreach ($box->all() as $v) {
		$box->take($v);
	}
}

function copyOfCallResult(IntBox|StringBox $box): void
{
	$v = $box->all()[0] ?? null;
	if ($v !== null) {
		$box->take($v);
	}
}

function foreachOverOtherCall(IntBox|StringBox $box, IntBox|StringBox $other): void
{
	foreach ($other->all() as $v) {
		$box->take($v);
	}
}
