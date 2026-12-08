<?php // lint >= 8.5

namespace PipeOperatorPartialFunctionApplication;

function doFoo(string $s): void
{
	$a = $s |> str_repeat(?, 2);
	$b = $s |> str_replace('a', 'b', ...);
	$c = $s |> trim(...);
}
