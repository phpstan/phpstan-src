<?php // lint >= 8.1

declare(strict_types = 1);

namespace OverwrittenPropertyWrites;

class Foo
{

	private int $a = 0;

	private ?string $b = null;

	/** @var array<string, int> */
	private array $c = [];

	protected int $protected = 0;

	private static int $s = 0;

	private readonly int $readonly;

	public function __construct(int $a, private ?self $other, private ?\ArrayAccess $access)
	{
		$this->a = 1;
		$this->a = $a;
	}

	public function read(): void
	{
		$this->a = 1;
		echo $this->a;
		$this->a = 2;
	}

	public function call(): void
	{
		$this->a = 1;
		$this->doSomething();
		$this->a = 2;
	}

	public function functionCall(string $x): void
	{
		$this->a = 1;
		$l = strlen($x);
		$this->a = $l;
		$this->a = 2;
		\userFunction();
		$this->a = 3;
	}

	public function branches(bool $x): void
	{
		$this->a = 1;
		if ($x) {
			$this->a = 2;
		} else {
			$this->a = 3;
		}
	}

	public function oneBranch(bool $x): void
	{
		$this->a = 1;
		if ($x) {
			$this->a = 2;
		}
	}

	public function earlyReturn(bool $x): void
	{
		$this->a = 1;
		if ($x) {
			return;
		}
		$this->a = 2;
	}

	public function throwing(bool $x): void
	{
		$this->a = 1;
		if ($x) {
			throw new \Exception();
		}
		$this->a = 2;
	}

	public function exiting(bool $x): void
	{
		$this->a = 1;
		if ($x) {
			exit;
		}
		$this->a = 2;
	}

	public function finally(int $x): int
	{
		try {
			$this->a = 1;
			return $x;
		} finally {
			$this->a = 2;
		}
	}

	public function finallyAfterCall(int $x): void
	{
		try {
			$this->a = 1;
			$this->doSomething();
		} finally {
			$this->a = 2;
		}
	}

	public function otherObject(): void
	{
		$this->a = 1;
		echo $this->other?->a;
		$this->a = 2;
	}

	public function otherObjectWrite(self $o): void
	{
		$o->a = 1;
		$o->a = 2;
	}

	public function dynamic(string $x): void
	{
		$this->a = 1;
		echo $this->$x;
		$this->a = 2;
	}

	public function staticProperty(): void
	{
		self::$s = 1;
		self::$s = 2;
	}

	public function staticPropertyRead(): void
	{
		self::$s = 1;
		echo static::$s;
		self::$s = 2;
	}

	public function offsets(): void
	{
		$this->c = [];
		$this->c['a'] = 1;
		$this->c = [];
		$this->c = ['b' => 2];
	}

	public function reference(): void
	{
		$r = &$this->a;
		$this->a = 1;
		echo $r;
		$this->a = 2;
	}

	public function byRefArg(): void
	{
		sort($this->c);
		$this->c = [];
		$this->c = [];
	}

	public function clone(): self
	{
		$this->a = 1;
		$c = clone $this;
		$this->a = 2;
		return $c;
	}

	public function castToArray(): array
	{
		$this->a = 1;
		$c = (array) $this;
		$this->a = 2;
		return $c;
	}

	public function compare(object $o): bool
	{
		$this->a = 1;
		$c = $this == $o;
		$this->a = 2;
		return $c;
	}

	public function protectedProperty(): void
	{
		$this->protected = 1;
		$this->protected = 2;
	}

	public function generator(): iterable
	{
		$this->a = 1;
		yield 1;
		$this->a = 2;
	}

	public function increments(): void
	{
		$this->a++;
		$this->a = 2;
		$this->a = 3;
		$this->a .= 1;
	}

	public function self(): void
	{
		$this->a = 1;
		$this->a = $this->a + 1;
	}

	public function loop(array $xs): void
	{
		foreach ($xs as $x) {
			$this->a = 1;
			$this->a = 2;
		}
		foreach ($xs as $x) {
			$this->a = $x;
		}
	}

	public function closure(): \Closure
	{
		return function () {
			$this->a = 1;
			$this->a = 2;
		};
	}

	public function offsetSet(): void
	{
		$this->a = 1;
		$this->access['a'] = 1;
		$this->a = 2;
	}

	public function toStringInEcho(\Stringable $s): void
	{
		$this->a = 1;
		echo $s;
		$this->a = 2;
		$x = "a$s";
		$this->a = 3;
		$x .= $s;
		$this->a = 4;
		$x = 'a' . $s;
		$this->a = 5;
	}

	public function destructuring(array $x): void
	{
		$this->b = null;
		[$this->b, $y] = ['a', 'b'];
	}

	public function catchTypeError(mixed $x): void
	{
		$this->a = 1;
		try {
			$this->a = $x;
		} catch (\TypeError) {
		}
	}

	public function iterateThis(): void
	{
		$this->a = 1;
		foreach ($this as $k => $v) {
			echo $k;
		}
		$this->a = 2;
	}

	public function coalesce(): void
	{
		$this->b = null;
		$this->b ??= 'x';
		$this->b = 'y';
	}

	public function pureBuiltins(array $x, array $y): void
	{
		$this->c = [];
		$this->c = array_combine(['a'], [count([])]);
		$this->b = 'a';
		$this->b = implode(',', array_keys($y));
		$this->a = 1;
		$this->a = count(array_map(fn () => $this->a, $x));
	}

	public function pureBuiltinInTry(string $x): int
	{
		try {
			$this->a = 1;
			strlen($x);
			$this->a = 2;
		} catch (\Throwable) {
			return $this->a;
		}
		return 0;
	}

	public function pureBuiltinInTryFinally(string $x): void
	{
		try {
			$this->a = 1;
			$l = strlen($x);
			$this->a = $l;
		} finally {
			echo $this->a;
		}
	}

	public function mixedToString(mixed $x): void
	{
		$this->a = 1;
		echo "a$x";
		$this->a = 2;
	}

	public function shell(\Stringable $x): void
	{
		$this->a = 1;
		$y = `ls $x`;
		$this->a = 2;
	}

	public function foreachByRef(): void
	{
		$this->c = ['a' => 1];
		foreach ($this->c as &$v) {
			$v++;
		}
		$this->c = [];
	}

	private ?Guard $guard = null;

	public function destructor(): void
	{
		$this->guard = new Guard();
		$this->a = 1;
		$this->guard = null;
	}

	private ?object $anyGuard = null;

	public function destructorOfInferredType(): void
	{
		$this->anyGuard = new Guard();
		$this->anyGuard = null;
	}

	public function issetMagic(Magic $m): void
	{
		$this->a = 1;
		if (isset($m->foo)) {
		}
		$this->a = 2;
		if (empty($m['x'])) {
		}
		$this->a = 3;
		unset($m['x']);
		$this->a = 4;
		unset($m->foo);
		$this->a = 5;
		$m['x'] = 1;
		$this->a = 6;
		$m->foo = 1;
		$this->a = 7;
		$z = $m->foo;
		$this->a = 8;
		$z = $m['x'];
		$this->a = 9;
	}

	public function selfUse(): void
	{
		$this->b = null;
		$this->b = $this->other === null ? 'a' : 'b';
		$this->a = 1;
		$this->a = $this->a + 1;
		$this->a = 1;
		if ($this->b === 'a') {
			$this->a = 1;
		} elseif ($this->b === 'b') {
			$this->a = 2;
		} else {
			return;
		}
	}

	public function selfUseTotal(): void
	{
		$this->a = 1;
		$this->a = match ($this->b) { 'a' => 1, default => 2 };
	}

	/** @param array<string, int>|\ArrayAccess<string, int> $maybeObject */
	public function unsetOffset(array|\ArrayAccess $maybeObject, array $array): void
	{
		$this->a = 1;
		unset($maybeObject['x']);
		$this->a = 2;
		unset($array['x']);
		$this->a = 3;
	}

	/** @param array<\Stringable>|null $objects */
	public function maybeArrayOfObjects(?array $objects): void
	{
		$this->b = 'a';
		$this->b = implode(',', $objects);
	}

	/**
	 * @param callable-string $callback
	 * @param array<int> $x
	 */
	public function callbackName(string $callback, array $x): void
	{
		$this->c = [];
		$this->c = array_map($callback, $x);
	}

	public function maybeObjectToString(Guard|string $x): void
	{
		$this->a = 1;
		echo "a$x";
		$this->a = 2;
	}

	/** @param array<int>|VoidIterator $x */
	public function iterateMaybeObject(array|VoidIterator $x): void
	{
		$this->a = 1;
		foreach ($x as $y) {
			echo $y;
		}
		$this->a = 2;
	}

	private function doSomething(): void
	{
	}

}

class Guard { public function __destruct() { echo 'x'; } }
/** @implements \IteratorAggregate<int, int> */
class VoidIterator implements \IteratorAggregate {
	/**
	 * @return \Iterator<int, int>
	 * @throws void
	 */
	public function getIterator(): \Iterator { return new \ArrayIterator([1]); }
}
/** @property int $foo */
class Magic implements \ArrayAccess {
	public function __isset(string $n): bool { return true; }
	public function __get(string $n): mixed { return 1; }
	public function __set(string $n, mixed $v): void { }
	public function __unset(string $n): void { }
	public function offsetExists(mixed $o): bool { return true; }
	public function offsetGet(mixed $o): mixed { return 1; }
	public function offsetSet(mixed $o, mixed $v): void { }
	public function offsetUnset(mixed $o): void { }
}
trait T {
	private int $inTrait = 0;
	private static int $sInTrait = 0;
	public function t(): void {
		$this->inTrait = 1;
		self::$sInTrait = 1;
		$this->inTrait = 2;
		self::$sInTrait = 2;
	}
	public function u(): void {
		$this->usesT = 1;
		$this->usesT = 2;
	}
	public function get(): int { return $this->inTrait + self::$sInTrait; }
}
class UsesT { use T; private int $usesT = 0; public function get2(): int { return $this->usesT; } }
class UsesTPublic { use T; public int $usesT = 0; }
class ChildUsesT extends UsesT { public function x(): void { $this->t(); } }
