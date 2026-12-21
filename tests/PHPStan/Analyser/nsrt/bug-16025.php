<?php // lint >= 8.0

namespace Bug16025;

use function PHPStan\Testing\assertType;

interface IntParser { public function parse(string $in, ?int &$result): bool; }
interface StringParser { public function parse(string $in, ?string &$result): bool; }

function parse(IntParser|StringParser $p, string $in): string
{
	if ($p->parse($in, $result) && $result !== null) {
		assertType('int|string', $result);
		return (string) $result;
	}
	return '';
}

class JsonReader { /** @param array<string, int> $into */ public function readInto(array &$into): void {} }
class CsvReader { /** @param list<string> $into */ public function readInto(array &$into): void {} }

function read(JsonReader|CsvReader $r): int
{
	$rows = [];
	$r->readInto($rows);
	assertType('array<string, int>|list<string>', $rows);
	foreach ($rows as $row) {
		echo $row;
	}
	return count($rows);
}

class OutA
{
	/** @param-out int $r */
	public function out(mixed &$r): void {}
}

class OutB
{
	public function out(?string &$r): void {}
}

function paramOut(OutA|OutB $ab): void
{
	$ab->out($r);
	assertType('int|string|null', $r);
}

class AssertA
{
	/** @phpstan-assert int $x */
	public function check(mixed $x): void {}

	/** @phpstan-assert !int $x */
	public function notCheck(mixed $x): void {}

	/** @phpstan-assert-if-true int $x */
	public function is(mixed $x): bool { return true; }
}

class AssertB
{
	public function check(mixed $x): void {}

	/** @phpstan-assert !string $x */
	public function notCheck(mixed $x): void {}

	/** @phpstan-assert-if-true string $x */
	public function is(mixed $x): bool { return true; }
}

function asserts(AssertA|AssertB $ab, int|string|null $x, int|string|null $y, int|string|null $z): void
{
	// AssertB::check() asserts nothing, so $x can still be anything
	$ab->check($x);
	assertType('int|string|null', $x);

	// one of them ruled out int, the other string
	$ab->notCheck($y);
	assertType('int|string|null', $y);

	if ($ab->is($z)) {
		assertType('int|string', $z);
	} else {
		// AssertA::is() returned false on a string, or AssertB::is() on an int
		assertType('int|string|null', $z);
	}
}

/** @template T */
class SelfOutA
{
	/** @phpstan-self-out self<int> */
	public function reset(): void {}
}

/** @template T */
class SelfOutB
{
	/** @phpstan-self-out self<float> */
	public function reset(): void {}
}

/** @param SelfOutA<string>|SelfOutB<string> $ab */
function selfOut($ab): void
{
	$ab->reset();
	assertType('Bug16025\SelfOutA<int>|Bug16025\SelfOutB<float>', $ab);
}
