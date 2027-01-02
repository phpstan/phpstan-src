<?php // lint >= 8.0

declare(strict_types = 1);

namespace PropertyValueIds;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

interface Runner
{

	public function run(): void;

}

class Node
{

	/** @var int|non-empty-string|null */
	public $value;

	public ?Node $parent = null;

	public ?Node $next = null;

}

class Foo
{

	private int|string|null $property = null;

	/** @var int|string|null */
	private $untyped;

	/** @var array<mixed>|callable(): int */
	private $untypedCallable;

	private static int|string|null $static = null;

	private ?Node $node = null;

	private int $integer = 0;

	public function narrowsTheProperty(): void
	{
		$value = $this->property;
		if (is_int($value)) {
			assertType('int', $this->property);
			assertNativeType('int', $this->property);
		} else {
			assertType('string|null', $this->property);
		}
		assertType('int|string|null', $this->property);
	}

	public function narrowsTheVariable(): void
	{
		$value = $this->property;
		if (is_int($this->property)) {
			assertType('int', $value);
			assertNativeType('int', $value);
		} else {
			assertType('string|null', $value);
		}
		assertType('int|string|null', $value);
	}

	public function narrowsAfterEarlyExit(): void
	{
		$value = $this->property;
		if ($this->property === null) {
			return;
		}
		assertType('int|string', $value);
		if (!is_string($value)) {
			return;
		}
		assertType('string', $this->property);
	}

	public function staticProperty(): void
	{
		$value = self::$static;
		if ($value !== null) {
			assertType('int|string', self::$static);
		}
		if (is_int($value)) {
			assertType('int', self::$static);
		}
		if (is_string(self::$static)) {
			assertType('string', $value);
		}
	}

	public function chain(Node $node): void
	{
		$value = $node->value;
		if (is_string($value)) {
			assertType('non-empty-string', $node->value);
		}
		$grandparent = $node->parent?->parent;
		if ($node->parent !== null) {
			$grandparent = $node->parent->parent;
			if ($node->parent->parent !== null) {
				assertType('PropertyValueIds\Node', $grandparent);
			}
		}
	}

	public function written(int|string|null $value): void
	{
		$this->property = $value;
		if (is_int($value)) {
			assertType('int', $this->property);
		}
		if (is_string($this->property)) {
			assertType('string', $value);
		}

		self::$static = $value;
		if (self::$static === null) {
			assertType('null', $value);
			assertType('null', $this->property);
		}
	}

	/** @param int|string|null $value */
	public function writtenUntyped($value): void
	{
		$this->untyped = $value;
		if (is_int($this->untyped)) {
			assertType('int', $value);
		}
	}

	/** @param array<mixed>|callable(): int $value */
	public function callableStaysCallable($value): void
	{
		$this->untypedCallable = $value;
		$copy = $this->untypedCallable;
		if (is_callable($copy)) {
			assertType('true', is_callable($copy));
			assertType('true', is_callable($this->untypedCallable));
		}
	}

	public function dynamicName(string $name): void
	{
		$value = $this->$name;
		if (is_int($value)) {
			assertType('mixed~(0.0|\'\'|\'0\'|array{}|false|null)', $this->$name);
		}
	}

	public function anotherReferencedProperty(): void
	{
		$reference = &$this->integer;
		$value = $this->property;
		if (is_int($this->property)) {
			assertType('int|string|null', $value);
		}
	}

	public function referencedStaticProperty(): void
	{
		$reference = &self::$static;
		$value = self::$static;
		if (is_int(self::$static)) {
			assertType('int|string|null', $value);
		}
	}

	public function writtenThroughVariable(int|string|null $value): void
	{
		$this->property = $copy = $value;
		if (is_int($value)) {
			assertType('int', $copy);
			assertType('int', $this->property);
		}
	}

	/** @param int|numeric-string $value */
	public function writtenWithConversion($value, bool $strict): void
	{
		$this->integer = $value;
		if ($this->integer === 5) {
			assertType('int|numeric-string', $value);
		}
	}

	public function identicalIsNotDecided(callable $callback): void
	{
		$value = $this->property;
		assertType('bool', $value === $this->property);
		$callback();
		assertType('bool', $value === $this->property);
	}

	public function readTwice(callable $callback): void
	{
		$before = self::$static;
		$callback();
		$after = self::$static;
		assertType('bool', $before === $after);
		$copy = $after;
		assertType('true', $copy === $after);
		assertType('bool', $before === $copy);
		if (is_int($after)) {
			assertType('int|string|null', $before);
			assertType('int', self::$static);
		}
	}

	public function readTwiceInstance(callable $callback): void
	{
		$before = $this->property;
		$callback();
		$after = $this->property;
		assertType('bool', $before === $after);
		if (is_int($this->property)) {
			assertType('int', $after);
			assertType('int|string|null', $before);
		}
	}

	private function change(): void
	{
		$this->property = rand(0, 1) === 0 ? 1 : 'x';
		self::$static = rand(0, 1) === 0 ? 1 : 'x';
	}

	public function changedByMethod(): void
	{
		$before = $this->property;
		$this->change();
		if ($before === null) {
			assertType("1|'x'", $this->property);
		}
		if (is_int($this->property)) {
			assertType('int|string|null', $before);
		}
	}

	public function overwrittenProperty(int|string|null $other): void
	{
		$value = $this->property;
		$this->property = $other;
		if (is_int($value)) {
			assertType('int|string|null', $this->property);
			assertType('int|string|null', $other);
		}
	}

	public function overwrittenVariable(int|string|null $other): void
	{
		$value = $this->property;
		$value = $other;
		if (is_int($value)) {
			assertType('int|string|null', $this->property);
			assertType('int', $other);
		}
	}

	public function overwrittenThroughAlias(Node $node): void
	{
		$alias = $node;
		$value = $node->value;
		$alias->value = 'x';
		if ($value === null) {
			assertType("'x'", $node->value);
		}
	}

	public function overwrittenObject(Node $node): void
	{
		while ($node->parent !== null) {
			$node = $node->parent;
			assertType('PropertyValueIds\Node', $node);
			assertType('PropertyValueIds\Node|null', $node->parent);
		}
		assertType('null', $node->parent);
	}

	public function referencedProperty(): void
	{
		$reference = &$this->property;
		$value = $this->property;
		$reference = 'x';
		if (is_int($this->property)) {
			assertType('int|string|null', $value);
		}
	}

	public function referencedVariable(callable $callback): void
	{
		$value = null;
		$closure = static function () use (&$value): void {
			$value = 5;
		};
		$value = $this->property;
		$closure();
		if ($this->property === null) {
			assertType('5', $value);
		}
	}

	public function loop(): void
	{
		$previous = null;
		while (rand(0, 1) === 0) {
			$current = $this->property;
			assertType('bool', $previous === $current);
			if ($current === null) {
				assertType('int|string|null', $previous);
				assertType('null', $this->property);
			}
			$previous = $current;
			$this->change();
			if (is_int($this->property)) {
				assertType('int|string|null', $current);
			}
		}
	}

	public function notWrittenInLoop(int $times): void
	{
		$value = $this->property;
		for ($i = 0; $i < $times; $i++) {
			if (is_int($this->property)) {
				assertType('int', $value);
			}
		}
		if (is_int($value)) {
			assertType('int', $this->property);
		}
	}

	public function readInOneBranch(bool $c): void
	{
		$value = null;
		if ($c) {
			$value = $this->property;
		}
		if ($this->property === null) {
			assertType('int|string|null', $value);
		}
		if (is_int($value)) {
			assertType('int|string', $this->property);
		}
	}

	public function writtenInFinally(int|string|null $other): void
	{
		$value = $this->property;
		try {
			$this->run();
		} finally {
			$this->property = $other;
		}
		if (is_int($value)) {
			assertType('int|string|null', $this->property);
		}
	}

	private function run(): void
	{
		echo 'x';
	}

	public function object(Runner $runner): void
	{
		$node = $this->node;
		if ($this->node === null) {
			return;
		}
		assertType('PropertyValueIds\Node', $node);
		$runner->run();
		assertType('PropertyValueIds\Node', $node);
	}

}

/**
 * @property int|string|null $magic
 */
class Magic
{

	public function __get(string $name): mixed
	{
		return rand();
	}

	public function __set(string $name, mixed $value): void
	{
	}

	public function write(int|string|null $value): void
	{
		$this->magic = $value;
		if ($this->magic === null) {
			assertType('int|string|null', $value);
		}
	}

}
