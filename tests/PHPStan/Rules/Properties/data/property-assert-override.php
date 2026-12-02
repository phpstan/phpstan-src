<?php // lint >= 8.4

declare(strict_types = 1);

namespace PropertyAssertOverride;

class Sponsor
{

	public ?string $sponsorName = null;

	public ?string $sponsorUrl = null;

	public bool $sponsored {
		/** @phpstan-assert-if-true !null $this->sponsorName */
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

	public bool $sponsored {
		/**
		 * @phpstan-assert-if-true !null $this->sponsorName
		 * @phpstan-assert-if-true !null $this->sponsorUrl
		 */
		get => $this->sponsorName !== null && $this->sponsorUrl !== null;
	}

}

class OtherTags extends Sponsor
{

	public bool $sponsored {
		/** @phpstan-assert-if-true !null $this->sponsorUrl */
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

	public bool $hasValue {
		/** @phpstan-assert-if-true int $this->value */
		get;
	}

	public int|string|null $value { get; }

}

final class NarrowerValue implements HasValue
{

	public int|string|null $value = null;

	public bool $hasValue {
		/** @phpstan-assert-if-true positive-int $this->value */
		get => is_int($this->value) && $this->value > 0;
	}

}
