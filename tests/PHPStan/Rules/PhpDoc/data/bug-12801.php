<?php declare(strict_types = 1);

namespace Bug12801;

/**
 * @phpstan-assert-if-true =int $data
 * @param int $data
 * @param-out int|null $data
 */
function narrowsWidenedType(int &$data): bool
{
	if (rand(0, 1) === 1) {
		return true;
	}
	if (rand(0, 1) === 1) {
		$data = null;
	}

	return false;
}

/**
 * @phpstan-assert-if-true =string $data
 * @param int $data
 * @param-out string|null $data
 */
function narrowsDifferentType(int &$data): bool
{
	$data = rand(0, 1) === 1 ? 'foo' : null;

	return $data !== null;
}

/**
 * @phpstan-assert-if-true =int $data
 * @param int|null $data
 * @param-out int $data
 */
function outTypeIsAlreadyNarrow(?int &$data): bool
{
	$data = 1;

	return true;
}

/**
 * @phpstan-assert-if-true =int $data
 * @param int $data
 * @param-out string $data
 */
function outTypeCanNeverMatch(int &$data): bool
{
	$data = 'foo';

	return true;
}

/**
 * @phpstan-assert-if-true =int $data
 */
function withoutParamOut(int &$data): bool
{
	return true;
}
