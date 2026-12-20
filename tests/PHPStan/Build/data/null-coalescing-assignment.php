<?php // lint >= 8.0

namespace NullCoalescingAssignment;

final class A
{
	private ?string $foo = null;
	private ?string $bar = null;
	private string|false $buz = false;

	public function getFoo()
	{
		if ($this->foo === null) {
			$this->foo = random_bytes(1);
		}

		return $this->foo;
	}

	public function getBar()
	{
		if ($this->bar === null) {
			$this->bar = random_bytes(1);
		}

		return $this->bar;
	}

	/** Not applicable because it has an else clause in the if. */
	public function getBarElse()
	{
		if ($this->bar === null) {
			$this->bar = random_bytes(1);
		} else {
			// no-op
		}

		return $this->bar;
	}

	/** Not applicable because it has an elseif clause in the if. */
	public function getBarElseIf()
	{
		if ($this->bar === null) {
			$this->bar = random_bytes(1);
		} elseif (false) {
			// no-op
		}

		return $this->bar;
	}

	public function getBarReceiveParam(int $length)
	{
		if ($this->bar === null) {
			$this->bar = random_bytes($length);
		}

		return $this->bar;
	}

	/** Not applicable because the body of if is not just an assignment. */
	public function getBarComplex()
	{
		if ($this->bar === null) {
			$rand = random_bytes(1);
			$this->bar = $rand;
		}

		return $this->bar;
	}

	/** Not applicable because it is comparing a property with a non-null value. */
	public function getBuz()
	{
		if ($this->buz === false) {
			$this->buz = random_bytes(1);
		}

		return $this->buz;
	}

	public function printFoo(): void
	{
		if ($this->foo === null) {
			$this->foo = random_bytes(1);
		}

		echo $this->foo;
	}

	private static ?self $singleton = null;

	public static function singleton(): self
	{
		if (self::$singleton === null) {
			self::$singleton = new self();
		}

		return self::$singleton;
	}

	/** Not applicable because property names are not matched. */
	public static function singletonBadProperty(): self
	{
		if (self::$singleton === null) {
			self::$singletom = new self();
		}

		return self::$singleton;
	}

	public function variable(?string $name): string
	{
		if ($name === null) {
			$name = 'default';
		}

		return $name;
	}

	public function issetVariable(): string
	{
		if (rand(0, 1) === 1) {
			$name = 'foo';
		}

		if (!isset($name)) {
			$name = 'default';
		}

		return $name;
	}

	/** @var array<string, array<string, string>> */
	private array $items = [];

	public function issetArrayItem(string $a, string $b): string
	{
		if (!isset($this->items[$a][$b])) {
			$this->items[$a][$b] = random_bytes(1);
		}

		return $this->items[$a][$b];
	}

	/** Not applicable because array keys are not matched. */
	public function issetDifferentArrayItem(array $items): array
	{
		if (!isset($items['a'])) {
			$items['b'] = 1;
		}

		return $items;
	}

	/** Not applicable because isset() checks more than one variable. */
	public function issetMultiple(?string $a, ?string $b): ?string
	{
		if (!isset($a, $b)) {
			$a = 'default';
		}

		return $a;
	}

	/** Not applicable because isset() is not negated. */
	public function issetNotNegated(?string $a): ?string
	{
		if (isset($a)) {
			$a = 'default';
		}

		return $a;
	}

	/** Not applicable because isset() does not check the value of ArrayAccess offset. */
	public function issetArrayAccess(\ArrayAccess $items): \ArrayAccess
	{
		if (!isset($items['a'])) {
			$items['a'] = 1;
		}

		return $items;
	}

	public function multiLine(?array $items): array
	{
		if ($items === null) {
			$items = array_merge(
				['a' => random_bytes(1)],
				['b' => random_bytes(1)],
			);
		}

		return $items;
	}

	public function keepComments(?string $name): string
	{
		// comment above
		if ($name === null) {
			// comment inside
			$name = 'default';
		}

		return $name;
	}

	/** Not applicable because ??= evaluates the key once, the if evaluates it twice. */
	public function keyWithSideEffect(array $items, \Iterator $keys): array
	{
		if ($items[$keys->key()] === null) {
			$items[$keys->key()] = 1;
		}

		return $items;
	}

	/** Not applicable because === null calls only offsetGet() on ArrayAccess, ??= calls offsetExists() too. */
	public function identicalArrayAccess(\ArrayAccess $items): \ArrayAccess
	{
		if ($items['a'] === null) {
			$items['a'] = 1;
		}

		return $items;
	}

	/**
	 * Not applicable because the if reads $items['a'] through offsetGet() only.
	 *
	 * @param \ArrayAccess<string, array<string, int|null>> $items
	 */
	public function nestedInArrayAccess(\ArrayAccess $items): \ArrayAccess
	{
		if ($items['a']['b'] === null) {
			$items['a']['b'] = 1;
		}

		return $items;
	}

}
