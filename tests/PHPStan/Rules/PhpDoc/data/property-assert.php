<?php // lint >= 8.4

declare(strict_types = 1);

namespace PropertyAssert;

class Foo
{

	public ?string $name = null;

	public bool $hasName {
		/** @phpstan-assert-if-true !null $this->name */
		get => $this->name !== null;
	}

	public true $alwaysTrue {
		/** @phpstan-assert-if-false null $this->name */
		get => true;
	}

	public string $nonBool {
		/** @phpstan-assert-if-true !null $this->name */
		get => (string) $this->name;
	}

	public ?bool $nullableBool {
		/**
		 * @phpstan-assert-if-true !null $this->name
		 * @phpstan-assert-if-false null $this->name
		 */
		get => $this->name !== null;
	}

	/** @phpstan-assert-if-true !null $this->name */
	public bool $plain = false;

	/**
	 * @phpstan-assert-if-true !null $this->name
	 * @phpstan-assert-if-true string $this->name
	 * @phpstan-assert !null $this->name
	 */
	public bool $aboveProperty {
		get => $this->name !== null;
	}

	public bool $unknownProperty {
		/** @phpstan-assert-if-true !null $this->unknown */
		get => true;
	}

	public bool $unknownParameter {
		/** @phpstan-assert-if-true !null $name */
		get => true;
	}

	public bool $alreadyNarrowed {
		/** @phpstan-assert-if-true string|null $this->name */
		get => $this->name !== null;
	}

	public bool $neverHappens {
		/** @phpstan-assert-if-true int $this->name */
		get => $this->name !== null;
	}

	public bool $setHook {
		get => $this->name !== null;
		/**
		 * @phpstan-assert-if-true !null $this->name
		 * @phpstan-assert !null $this->name
		 */
		set {
			$this->name = $value ? 'yes' : null;
		}
	}

	public function __construct(
		/** @phpstan-assert-if-true !null $this->name */
		public bool $promoted,
	)
	{
	}

}

interface Bar
{

	public bool $abstractHook {
		/** @phpstan-assert-if-true !null $this->unknown */
		get;
	}

}

class InheritsSetHook extends Foo
{

	public bool $setHook {
		set {
			$this->name = $value ? 'yes' : null;
		}
	}

}
