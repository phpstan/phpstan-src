<?php
namespace CoverageGapB2ConditionalStaticGeneric;
use function PHPStan\Testing\assertType;

/**
 * @template TKey
 * @template TValue
 */
abstract class Collection {
	/**
	 * @return ($preserveKeys is true ? static<int, static> : static<int, static<int, TValue>>)
	 */
	abstract public function chunk(int $size, bool $preserveKeys = true);
}

/**
 * @param Collection<int, string> $tokens
 */
function foo(Collection $tokens): void {
	assertType('CoverageGapB2ConditionalStaticGeneric\Collection<int, CoverageGapB2ConditionalStaticGeneric\Collection<int, string>>', $tokens->chunk(500));
	assertType('CoverageGapB2ConditionalStaticGeneric\Collection<int, CoverageGapB2ConditionalStaticGeneric\Collection<int, string>>', $tokens->chunk(500, false));
}
