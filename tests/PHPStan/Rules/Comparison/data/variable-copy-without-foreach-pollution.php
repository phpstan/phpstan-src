<?php

namespace VariableCopyWithoutForeachPollution;

function copiedInTheLoop(int $a): void
{
	$b = null;
	foreach ([1, 2] as $_) {
		$b = $a;
	}
	if ($a === $b) {
		echo 'always';
	}
}

function definedInTheLoop(): void
{
	foreach ([1, 2] as $_) {
		$a = rand();
		$b = $a;
	}
	if ($a === $b) {
		echo 'both may be undefined for the rest of the function';
	}
}
