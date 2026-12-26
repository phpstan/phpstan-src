<?php // lint >= 8.0

declare(strict_types = 1);

namespace ByRefArgumentEvaluatedOnce;

use function PHPStan\Testing\assertType;

/** @param-out 'written' $value */
function write(mixed &$value, mixed ...$other): void
{
	$value = 'written';
}

/** @phpstan-pure */
function key(): string
{
	return 'k';
}

class Foo
{

	private int $position = 0;

	/** @var array<mixed> */
	public array $values = [];

	/** @param-out 'written' $value */
	public function __construct(mixed &$value)
	{
		$value = 'written';
	}

	/** @param-out 'written' $value */
	public function write(mixed &$value): void
	{
		$value = 'written';
	}

	/** @param-out 'written' $value */
	public static function staticWrite(mixed &$value): void
	{
		$value = 'written';
	}

	public function get(int $i): self
	{
		return $this;
	}

	public function propertyOffset(): void
	{
		$this->position = 0;
		$this->values = [1, 2];
		write($this->values[$this->position++]);
		assertType('1', $this->position);
		assertType("array{'written', 2}", $this->values);
	}

}

function functions(): void
{
	$i = 0;
	$a = [1, 2];
	write($a[$i++]);
	assertType('1', $i);
	assertType("array{'written', 2}", $a);

	preg_match('~a~', 'a', $a[$i--]);
	assertType('0', $i);
	assertType("array{'written', array{}|array{non-empty-string}}", $a);
}

function methods(Foo $foo): void
{
	$i = 0;
	$a = [1, 2, 3];
	$foo->write($a[$i++]);
	Foo::staticWrite($a[$i++]);
	new Foo($a[$i++]);
	assertType('3', $i);
	assertType("array{'written', 'written', 'written'}", $a);
}

function arrayFunctions(): void
{
	$i = 0;
	$a = [[1, 5], [2, 6], [3, 7], [4, 8], [5, 9], [6, 0], [7, 1], ['b' => 1, 'a' => 2], [8]];
	array_push($a[$i++], 'x');
	array_unshift($a[$i++], 'x');
	array_pop($a[$i++]);
	array_shift($a[$i++]);
	array_splice($a[$i++], 0, 1);
	shuffle($a[$i++]);
	sort($a[$i++]);
	ksort($a[$i++]);
	array_walk($a[$i++], static function (&$value): void {
		$value = 'x';
	});
	assertType('9', $i);
	assertType("array{1, 5, 'x'}", $a[0]);
	assertType("array{'x', 2, 6}", $a[1]);
	assertType('array{3}', $a[2]);
	assertType('array{8}', $a[3]);
	assertType('array{9}', $a[4]);
	assertType('non-empty-list<0|6>', $a[5]);
	assertType('non-empty-list<1|7>', $a[6]);
	assertType('array{b: 1, a: 2}', $a[7]);
	assertType("array{'x'}", $a[8]);
}

function offsetFromCall(): void
{
	$keys = ['a', 'b'];
	$a = ['a' => ['x'], 'b' => [1]];
	array_push($a[array_shift($keys)], 'y');
	assertType("array{'b'}", $keys);
	assertType("array{a: array{'x', 'y'}, b: array{1}}", $a);
}

function compositeOffset(): void
{
	$i = 0;
	$a = ['k0' => 1, 'k1' => 2];
	write($a['k' . $i++]);
	assertType('1', $i);
	assertType("array{k0: 'written', k1: 2}", $a);
}

function innerOffset(): void
{
	$i = 0;
	$a = [[[1]], [[2]]];
	array_push($a[$i++][0], 'x');
	assertType('1', $i);
	assertType("array{array{array{1, 'x'}}, array{array{2}}}", $a);
}

function offsetChangedByLaterArgument(): void
{
	$i = 0;
	$a = [1, 2];
	write($a[$i], $i = 1);
	assertType("array{'written', 2}", $a);

	$i = 1;
	write($a[$i + 0], $i = 0);
	assertType("array{'written', 'written'}", $a);
}

function dynamicVariable(): void
{
	$i = 0;
	$v0 = 1;
	$v1 = 2;
	write(${'v' . $i++});
	assertType('1', $i);
	assertType("'written'", $v0);
	assertType('2', $v1);
}

/** @param array<int, Foo> $foos */
function receiver(array $foos, Foo $foo): void
{
	$i = 0;
	write($foos[$i++]->values['a']);
	assertType('1', $i);
	write($foo->get($i++)->values['a']);
	assertType('2', $i);
}

function loop(): void
{
	$i = 0;
	$a = [[1], [2]];
	foreach ([1, 2] as $_) {
		array_push($a[$i++], 'x');
	}
	assertType("array{array{1, 'x'}, array{2, 'x'}}", $a);
}

/** @param array<string, int> $a */
function repeatableOffset(array $a, string $key): void
{
	write($a[$key]);
	assertType("'written'", $a[$key]);
	write($a[key()]);
	assertType("'written'", $a[key()]);
}
