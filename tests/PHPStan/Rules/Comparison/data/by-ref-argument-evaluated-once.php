<?php declare(strict_types = 1);

namespace ByRefArgumentEvaluatedOnceRule;

function doFoo(): void
{
	$i = 0;
	$groups = [[3, 1], [2, 1]];
	sort($groups[$i++]);
	if ($i === 1) {
		echo 'one';
	}
}
