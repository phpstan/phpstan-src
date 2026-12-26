<?php declare(strict_types = 1);

namespace Bug15995;

use function array_filter;
use function array_values;
use function PHPStan\Testing\assertType;
use function str_contains;

final class R
{

	/** @var array<string, list<string>> */
	public const TERMS = [
		'sv' => ['s0', 's1', 's2', 's3', 's4', 's5', 's6', 's7', 's8', 's9', 's10', 's11', 's12', 's13'],
		'da' => ['d0', 'd1', 'd2', 'd3', 'd4', 'd5', 'd6', 'd7', 'd8', 'd9', 'd10'],
		'en' => ['e0', 'e1', 'e2', 'e3', 'e4', 'e5', 'e6', 'e7', 'e8', 'e9', 'e10', 'e11'],
	];

	/** @return list<string> */
	public function check(string $language, string $visible): array
	{
		$found = array_values(array_filter(self::TERMS[$language] ?? [], static fn (string $t): bool => str_contains($visible, $t)));
		assertType("array{}|(non-empty-list<'d0'|'d1'|'d10'|'d2'|'d3'|'d4'|'d5'|'d6'|'d7'|'d8'|'d9'|'e0'|'e1'|'e10'|'e11'|'e2'|'e3'|'e4'|'e5'|'e6'|'e7'|'e8'|'e9'|'s0'|'s1'|'s10'|'s11'|'s12'|'s13'|'s2'|'s3'|'s4'|'s5'|'s6'|'s7'|'s8'|'s9'>&oversized-array)", $found);
		assertType('bool', $found === []);

		if ($found === []) {
			assertType('array{}', $found);

			return [];
		}

		assertType("non-empty-list<'d0'|'d1'|'d10'|'d2'|'d3'|'d4'|'d5'|'d6'|'d7'|'d8'|'d9'|'e0'|'e1'|'e10'|'e11'|'e2'|'e3'|'e4'|'e5'|'e6'|'e7'|'e8'|'e9'|'s0'|'s1'|'s10'|'s11'|'s12'|'s13'|'s2'|'s3'|'s4'|'s5'|'s6'|'s7'|'s8'|'s9'>&oversized-array", $found);

		return $found;
	}

}
