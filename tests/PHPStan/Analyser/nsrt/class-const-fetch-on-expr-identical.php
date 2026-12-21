<?php
namespace CoverageGapClassConstFetchOnExprIdentical;

use function PHPStan\Testing\assertType;

class Pen
{
	const LIMIT = 100;
}

function test(Pen $pen): void
{
	$limit = $pen::LIMIT;
	assertType('mixed', $limit);
	if ($limit === 100) {
		assertType('100', $limit);
		assertType('mixed~(0|0.0|\'\'|\'0\'|array{}|false|null)', $pen::LIMIT); // could be 100
	} else {
		assertType('mixed~100', $limit);
	}
}
