<?php

namespace FixTooWideReturnTypeFunction;

function nullableNative(): ?string
{
	return 'foo';
}

/**
 * @return string|int|null The value.
 */
function phpDocOnly()
{
	return 'foo';
}

/**
 * @return string|null
 */
function nativeAndPhpDoc(): ?string
{
	return 'foo';
}

/**
 * @return bool
 */
function alwaysTrue(): bool
{
	if (rand(0, 1)) {
		return true;
	}

	return true;
}

/**
 * @return non-empty-string|null
 */
function narrowerPhpDocThanNative(): ?string
{
	return 'foo';
}

/**
 * @return ?string
 */
function nullablePhpDocOnly()
{
	return 'foo';
}

/**
 * @return ?non-empty-string The value.
 */
function nullablePhpDocAndNative(): ?string
{
	return 'foo';
}

final class PhpDocProperty
{

	/** @var string */
	private $name = 'foo';

	public function setName(?string $name): void
	{
		$this->name = $name;
	}

	public function getName(): ?string
	{
		return $this->name;
	}

	/**
	 * @return string|null
	 */
	public function getNameWithTag(): ?string
	{
		return $this->name;
	}

	public function getNameNatively(): ?string
	{
		return (string) $this->name;
	}

}

function inlineVarTag(): ?\stdClass
{
	/** @var \stdClass $object */
	$object = rand(0, 1) ? new \stdClass() : null;

	return $object;
}

function coercedToFloat(bool $b): ?float
{
	if ($b) {
		return 1;
	}

	return null;
}

/**
 * @return \DateTimeImmutable|\Exception|null
 */
function returnsUndeclaredType(bool $b)
{
	if ($b) {
		return new \stdClass();
	}

	return null;
}
