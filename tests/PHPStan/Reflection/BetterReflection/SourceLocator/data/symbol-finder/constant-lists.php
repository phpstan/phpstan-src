<?php // lint >= 8.1

declare(strict_types = 1);

namespace SymbolFinderTest\ConstantLists;

const FIRST = 1, SECOND = 2;

const IN_ARRAY = [1, 2], AFTER_ARRAY = 3;

const IN_CALL = new \ArrayObject([1, 2], 0), AFTER_CALL = 4;

const IN_STRING = 'a, NOT_A_CONSTANT = 1', AFTER_STRING = 5;

const IN_TERNARY = PHP_INT_SIZE > 4 ? 1 : 2, AFTER_TERNARY = 6;

const
	ON_ITS_OWN_LINE = 7,
	ON_NEXT_LINE = 8;

class ClassWithConstantList
{

	const NOT_GLOBAL = 1, ALSO_NOT_GLOBAL = 2;

}

const AFTER_CLASS = 9, ALSO_AFTER_CLASS = 10;
