<?php declare(strict_types = 1);

namespace Bug16088;

use Exception;
use function PHPStan\Testing\assertType;

class Base
{

	const KEY = 'base';

	const OTHER = 'other';

	/** @var array{static::KEY: int} */
	public array $property;

	/** @return array{a: static::KEY} */
	public function constantInValue(): array
	{
		return ['a' => static::KEY];
	}

	/** @return array{static::KEY: int} */
	public function constantInKey(): array
	{
		throw new Exception();
	}

	/** @return array{static::KEY?: int} */
	public function optionalKey(): array
	{
		throw new Exception();
	}

	/** @return array{nested: array{static::KEY: static::KEY}} */
	public function nestedShape(): array
	{
		throw new Exception();
	}

	/** @return list<array{static::KEY: int}>|null */
	public function listOfShapes(): ?array
	{
		throw new Exception();
	}

	/** @return array{a: int, ...<static::KEY, string>} */
	public function unsealedKey(): array
	{
		throw new Exception();
	}

	/** @return array{a: int, ...<static::KEY|static::OTHER, string>} */
	public function unsealedUnionKey(): array
	{
		throw new Exception();
	}

	/** @return array{static::KEY: int, ...<string, string>} */
	public function unsealed(): array
	{
		throw new Exception();
	}

	/** @return array{self::KEY: int} */
	public function selfKey(): array
	{
		return [self::KEY => 1];
	}

	/** @return array{static::KEY: int} */
	public static function staticMethod(): array
	{
		throw new Exception();
	}

	/** @param array{static::KEY: int} $a */
	public function parameter(array $a): void
	{
		assertType('array{base: int}', $a);
		assertType('array{base: int}', $this->constantInKey());
		assertType('array{base: int}', $this->property);
	}

}

class Child extends Base
{

	const KEY = 'child';

	/** @return array{parent::KEY: int} */
	public function parentKey(): array
	{
		return [parent::KEY => 1];
	}

	public function parameter(array $a): void
	{
		assertType('array{child: int}', $a);
		assertType('array{child: int}', $this->constantInKey());
		assertType('array{child: int}', parent::constantInKey());
	}

}

class GrandChild extends Child
{

	const KEY = 'grandChild';

}

class ChildWithoutConstant extends Child
{

}

final class FinalChild extends Base
{

	const KEY = 'final';

	/** @return array{static::KEY: int} */
	public function ownMethod(): array
	{
		return [static::KEY => 1];
	}

}

function test(Base $base, Child $child, GrandChild $grandChild, ChildWithoutConstant $childWithoutConstant, FinalChild $finalChild): void
{
	assertType("array{a: 'child'}", $child->constantInValue());

	assertType('array{base: int}', $base->constantInKey());
	assertType('array{child: int}', $child->constantInKey());
	assertType('array{grandChild: int}', $grandChild->constantInKey());
	assertType('array{child: int}', $childWithoutConstant->constantInKey());
	assertType('array{final: int}', $finalChild->constantInKey());
	assertType('array{final: int}', $finalChild->ownMethod());

	assertType('array{child?: int}', $child->optionalKey());
	assertType("array{nested: array{child: 'child'}}", $child->nestedShape());
	assertType('list<array{child: int}>|null', $child->listOfShapes());
	assertType('array{a: int, child?: string}', $child->unsealedKey());
	assertType('array{a: int, child?: string, other?: string}', $child->unsealedUnionKey());
	assertType('array{child: int, ...<string, string>}', $child->unsealed());
	assertType('array{child: int}', Child::staticMethod());
	assertType('array{child: int}', $child->property);

	assertType('array{base: int}', $child->selfKey());
	assertType('array{base: int}', $child->parentKey());
	assertType('array{base: int}', $grandChild->parentKey());
}
