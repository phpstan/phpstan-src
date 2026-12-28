<?php // lint >= 8.1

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

class Owner
{

	public Chain $chain;

	public function __construct(public readonly Chain $readonlyChain)
	{
		$this->chain = new Chain();
	}

	/** @phpstan-impure */
	public function reload(): self
	{
		return new self(new Chain());
	}

	/**
	 * @phpstan-impure
	 * @return 'next'
	 */
	public function propertyName(): string
	{
		return 'next';
	}

}

function nestedProperty(?Owner $owner): void
{
	if ($owner?->reload()->chain->value) {
	}

	$owner?->reload();
	assertType('int|null', $owner?->reload()->chain->value);
}

function nestedReadonlyProperty(?Owner $owner): void
{
	if ($owner?->reload()->readonlyChain->value) {
	}

	$owner?->reload();
	assertType('int|null', $owner?->reload()->readonlyChain->value);
}

function propertyNamedByCall(?Owner $owner): void
{
	if ($owner?->chain->{$owner?->propertyName()}->value) {
	}

	$owner?->propertyName();
	assertType('mixed', $owner?->chain->{$owner?->propertyName()}->value);
}
