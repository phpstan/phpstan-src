<?php
namespace CoverageGapB2MbConvertEncodingArrayFrom;
use function PHPStan\Testing\assertType;

/** @param list<string> $from */
function f(string $text, array $from): void {
	assertType('string|false', mb_convert_encoding($text, 'UTF-8', $from));
}
