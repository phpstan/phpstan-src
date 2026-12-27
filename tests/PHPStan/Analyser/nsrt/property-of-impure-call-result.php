<?php // lint >= 8.0

namespace PropertyOfImpureCallResult;

use function PHPStan\Testing\assertType;

class Chain
{

	public int $value = 0;

	public ?self $next = null;

	/** @phpstan-impure */
	public function load(): ?self
	{
		return $this->next;
	}

	public function onProperty(): void
	{
		if ($this->next?->load()->value) {
			$this->next?->load();
			assertType('int|null', $this->next?->load()->value);
		}
	}

}

function onVariable(?Chain $chain): void
{
	if ($chain?->load()->value) {
	}

	$chain?->load();
	assertType('int|null', $chain?->load()->value);
}
