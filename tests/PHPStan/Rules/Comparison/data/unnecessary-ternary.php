<?php // lint >= 8.1

namespace UnnecessaryTernary;

class Foo
{

}

enum Suit
{
	case Hearts;
	case Spades;
}

class HelloWorld
{

	public function getIntOrNull(?int $i): ?int
	{
		return $i !== null ? $i : null;
	}

	public function getIntOrNullCoalesce(?int $i): ?int
	{
		return $i ?? null;
	}

	public function identical(?int $i): ?int
	{
		return $i === null ? null : $i;
	}

	public function nullFirst(?int $i): ?int
	{
		return null !== $i ? $i : null;
	}

	public function instanceofCheck(?Foo $foo): ?Foo
	{
		return $foo instanceof Foo ? $foo : null;
	}

	public function isInt(?int $i): ?int
	{
		return is_int($i) ? $i : null;
	}

	/**
	 * @param Foo|null $foo
	 */
	public function phpDoc($foo): ?Foo
	{
		return $foo instanceof Foo ? $foo : null;
	}

	public function shortObject(?Foo $foo): ?Foo
	{
		return $foo ?: null;
	}

	public function shortBool(bool $b): bool
	{
		return $b ?: false;
	}

	/**
	 * @param array<int> $a
	 * @return array<int>
	 */
	public function shortArray(array $a): array
	{
		return $a ?: [];
	}

	public function enumCase(Suit $s): Suit
	{
		return $s !== Suit::Hearts ? $s : Suit::Hearts;
	}

	public function shortInt(?int $i): ?int
	{
		// falsy $i is 0|null
		return $i ?: null;
	}

	public function shortString(string $s): string
	{
		// falsy $s is ''|'0'
		return $s ?: '';
	}

	public function otherValue(?int $i): ?int
	{
		return $i !== null ? $i : 0;
	}

	public function float(float $f): float
	{
		return $f !== 0.0 ? $f : 0.0;
	}

	public function shortFloat(?float $f): ?float
	{
		return $f ?: null;
	}

	public function impureCondition(): ?int
	{
		return $this->next() !== null ? $this->next() : null;
	}

	public function impureElse(?Foo $foo): ?Foo
	{
		return $foo ?: $this->nothing();
	}

	public function otherVariable(?int $i, ?int $j): ?int
	{
		return $j !== null ? $i : null;
	}

	public function next(): ?int
	{
		return rand(0, 1) === 1 ? 1 : null;
	}

	public function nothing(): ?Foo
	{
		echo 'x';
		return null;
	}

}

function strlenOfFalse(string|false $blob): int
{
	return $blob === false ? 0 : strlen($blob);
}

function strlenOfString(string|false $blob): int
{
	return $blob !== false ? strlen($blob) : 0;
}

/** @return null */
function maybeSideEffects()
{
	return null;
}

function callWithMaybeSideEffects(?Foo $foo): ?Foo
{
	return $foo ?: maybeSideEffects();
}

trait FooTrait
{

	public function shortObject(?Foo $foo): ?Foo
	{
		return $foo ?: null;
	}

}

class UsesFooTrait
{

	use FooTrait;

}

class Issets
{

	public function maybeUndefined(): ?int
	{
		if (rand(0, 1)) {
			$a = 1;
		}

		return isset($a) ? $a : null;
	}

	public function property(Bar $bar): ?int
	{
		return $bar->p !== null ? $bar->p : null;
	}

	public function sameVariables(?int $a, ?int $b): ?int
	{
		return $a !== $b ? $a : $b;
	}

	/**
	 * @param 'a'|'b' $s
	 */
	public function literal(string $s): string
	{
		return $s === 'a' ? 'a' : $s;
	}

	public function booleanNot(?Foo $foo): ?Foo
	{
		return !$foo ? null : $foo;
	}

}

class Bar
{

	public ?int $p = null;

}

class FalsyObjects
{

	public function simpleXml(?\SimpleXMLElement $xml): ?\SimpleXMLElement
	{
		// an empty SimpleXMLElement is falsy
		return $xml ?: null;
	}

	public function simpleXmlNot(?\SimpleXMLElement $xml): ?\SimpleXMLElement
	{
		return !$xml ? null : $xml;
	}

	public function countable(?\Countable $c): ?\Countable
	{
		// an empty SimpleXMLElement is a Countable
		return $c ?: null;
	}

	public function traversable(?\Traversable $t): ?\Traversable
	{
		return $t ?: null;
	}

	public function stringable(?\Stringable $s): ?\Stringable
	{
		return $s ?: null;
	}

	public function arrayAccess(?\ArrayAccess $a): ?\ArrayAccess
	{
		return $a ?: null;
	}

	public function object(?object $o): ?object
	{
		return $o ?: null;
	}

	public function notEmpty(?\SimpleXMLElement $xml): ?\SimpleXMLElement
	{
		return !empty($xml) ? $xml : null;
	}

	public function boolCast(?\SimpleXMLElement $xml): ?\SimpleXMLElement
	{
		return (bool) $xml ? $xml : null;
	}

	public function looseNull(?\SimpleXMLElement $xml): ?\SimpleXMLElement
	{
		return $xml == null ? null : $xml;
	}

	public function gmp(?\GMP $gmp): ?\GMP
	{
		// a zero GMP is falsy
		return $gmp == 0 ? null : $gmp;
	}

	public function finalClass(?FinalFoo $f): ?FinalFoo
	{
		// still reported: a final class cannot be a SimpleXMLElement
		return $f ?: null;
	}

}

final class FinalFoo
{

}

class ConstantCondition
{

	public function alwaysFalse(): int
	{
		// TernaryOperatorConstantConditionRule reports this
		$i = 0;
		return $i ?: 0;
	}

}

class UnionOfConstants
{

	public function sign(mixed $a, mixed $b, string $ordering): int
	{
		// both branches are 1|-1, but they never have the same value
		if ($a === null || $b === null) {
			$nullsFirst = $ordering === 'ASC_NULLS_FIRST' ? 1 : -1;
			return $b === null ? $nullsFirst : -$nullsFirst;
		}

		return 0;
	}

}

class PhpDocReceiverTarget
{

	/** @phpstan-pure */
	public function ok(): bool
	{
		return true;
	}

}

class PhpDocReceiver
{

	/**
	 * @param PhpDocReceiverTarget $t
	 */
	public function method($t, ?int $i): ?int
	{
		// without the PHPDoc type, $t->ok() can be a call on null
		return $t->ok() === true || $i !== null ? $i : null;
	}

}

class UnionReceiver
{

	public function method(PhpDocReceiverTarget|Foo $t, ?int $i): ?int
	{
		// Foo has no ok(), so the call can throw an Error
		return $t->ok() === true || $i !== null ? $i : null;
	}

}

class FalsyObjectIntersection
{

	public function jsonSerializable(?\JsonSerializable $j): ?\JsonSerializable
	{
		// a subclass of SimpleXMLElement can implement JsonSerializable
		return $j ?: null;
	}

	public function shortGmp(?\GMP $gmp): ?\GMP
	{
		// a zero GMP is falsy
		return $gmp ?: null;
	}

}

class Offsets
{

	/** @param array{k?: int|null} $a */
	public function maybeMissing(array $a): ?int
	{
		// without the ternary, $a['k'] would be read when it is missing
		return !isset($a['k']) ? null : $a['k'];
	}

	/** @param \ArrayAccess<string, int|null> $a */
	public function arrayAccess(\ArrayAccess $a): ?int
	{
		// offsetGet() can have side effects without an impure point
		return $a['k'] === null ? null : $a['k'];
	}

}

class FalsyCondition
{

	public function linkedVariable(?\SimpleXMLElement $xml): ?int
	{
		$i = $xml !== null ? 1 : null;

		// an empty SimpleXMLElement picks null, but $i is 1
		return $xml ? $i : null;
	}

}

/**
 * @property ?int $x
 */
class MagicGet
{

	public function __get(string $name): ?int
	{
		return null;
	}

	public function read(self $m): ?int
	{
		// __get() can have side effects without an impure point
		return $m->x !== null ? $m->x : null;
	}

}

class MaybeDefined
{

	public function variable(bool $b, ?int $i): ?int
	{
		if ($b) {
			$x = $i;
		}

		// $x can be undefined when it is null
		return isset($x) ? $x : null;
	}

}
