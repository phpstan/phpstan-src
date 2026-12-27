<?php

namespace ArrayShapeNotAList;

/** @param list{0: string, 1?: string, 2?: string} $list */
function takesOptional(array $list): void
{
}

/** @param list{string, string} $list */
function takesPair(array $list): void
{
}

/** @param list{string, ...<string>} $list */
function takesUnsealed(array $list): void
{
}

/**
 * @param array{0: string, 2: string} $gap
 * @param array{0: string, 1?: string, 2?: string} $maybeGap
 * @param array{string, string} $pair
 * @param array{0: string, 1: string} $keyedPair
 * @param list{string, string} $listPair
 */
function doFoo(array $gap, array $maybeGap, array $pair, array $keyedPair, array $listPair): void
{
	takesOptional($gap);
	takesOptional($maybeGap);
	takesOptional($pair);
	takesOptional($keyedPair);
	takesOptional($listPair);

	takesPair($pair);
	takesPair($keyedPair);
	takesPair($listPair);

	takesUnsealed($gap);
	takesUnsealed($maybeGap);
	takesUnsealed($pair);
	takesUnsealed($keyedPair);
	takesUnsealed($listPair);
}
