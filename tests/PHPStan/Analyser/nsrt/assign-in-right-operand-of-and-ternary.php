<?php
namespace CoverageGapAssignInRightOperandOfAnd;

use function PHPStan\Testing\assertType;

function fresh(): ?string
{
	return null;
}

function ternary(?string $name): string
{
	$result = null === $name && null !== ($name = fresh()) ? 'assigned' : $name;
	assertType('string|null', $name);
	assertType('string|null', $result);

	return (string) $result;
}
