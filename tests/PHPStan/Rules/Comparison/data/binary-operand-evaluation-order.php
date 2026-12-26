<?php declare(strict_types = 1);

namespace BinaryOperandEvaluationOrderRule;

function leftSideChangesRightSide(): void
{
	$i = 0;
	if ($i++ === $i) {
		echo 'same';
	}

	$i = 0;
	if ($i++ < $i) {
		echo 'smaller';
	}
}

function rightSideChangesLeftSide(int $i): void
{
	if ($i === ($i = 5)) {
		echo 'same';
	}
}
