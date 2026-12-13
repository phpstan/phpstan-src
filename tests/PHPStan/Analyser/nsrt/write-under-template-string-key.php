<?php
namespace CoverageGapB2UnsealedTemplateKey;
use function PHPStan\Testing\assertType;

/**
 * @template T of string
 * @param T $k
 */
function nonLiteral(string $k): void {
	$a = ['a' => 1, 'b' => 2];
	$a[$k] = 3;
	assertType('2|3', $a['b']);
	assertType('1|3', $a['a']);
}
