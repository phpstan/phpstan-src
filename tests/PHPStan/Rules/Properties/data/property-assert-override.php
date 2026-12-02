<?php // lint >= 8.4

declare(strict_types = 1);

namespace PropertyAssertOverride;

class Sponsor
{

	public ?string $sponsorName = null;

	public ?string $sponsorUrl = null;

	/** @phpstan-assert-if-true !null $this->sponsorName */
	public bool $sponsored {
		get => $this->sponsorName !== null;
	}

}

class Inherits extends Sponsor
{

	public bool $sponsored {
		get => $this->sponsorName !== null && $this->sponsorUrl !== null;
	}

}

class MoreTags extends Sponsor
{

	/**
	 * @phpstan-assert-if-true !null $this->sponsorName
	 * @phpstan-assert-if-true !null $this->sponsorUrl
	 */
	public bool $sponsored {
		get => $this->sponsorName !== null && $this->sponsorUrl !== null;
	}

}

class OtherTags extends Sponsor
{

	/** @phpstan-assert-if-true !null $this->sponsorUrl */
	public bool $sponsored {
		get => $this->sponsorUrl !== null;
	}

}

class NeverTrue extends Sponsor
{

	public false $sponsored {
		get => false;
	}

}

interface HasValue
{

	/** @phpstan-assert-if-true int $this->value */
	public bool $hasValue { get; }

	public int|string|null $value { get; }

}

final class NarrowerValue implements HasValue
{

	public int|string|null $value = null;

	/** @phpstan-assert-if-true positive-int $this->value */
	public bool $hasValue {
		get => is_int($this->value) && $this->value > 0;
	}

}
