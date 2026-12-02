<?php // lint >= 8.4

declare(strict_types = 1);

namespace PropertyAssert;

class Foo
{

	public ?string $name = null;

	/** @phpstan-assert-if-true !null $this->name */
	public bool $hasName {
		get => $this->name !== null;
	}

	/** @phpstan-assert-if-false null $this->name */
	public true|false $hasNameToo {
		get => $this->name !== null;
	}

	/** @phpstan-assert-if-true !null $this->name */
	public string $nonBool {
		get => (string) $this->name;
	}

	/**
	 * @phpstan-assert-if-true !null $this->name
	 * @phpstan-assert-if-false null $this->name
	 */
	public ?bool $nullableBool {
		get => $this->name !== null;
	}

	/** @phpstan-assert-if-true !null $this->name */
	public bool $plain = false;

	/** @phpstan-assert-if-true !null $this->unknown */
	public bool $unknownProperty {
		get => true;
	}

	/** @phpstan-assert-if-true !null $name */
	public bool $unknownParameter {
		get => true;
	}

	/** @phpstan-assert-if-true string|null $this->name */
	public bool $alreadyNarrowed {
		get => $this->name !== null;
	}

	public bool $hookDocBlock {
		/** @phpstan-assert-if-true int $this->name */
		get => $this->name !== null;
	}

}
