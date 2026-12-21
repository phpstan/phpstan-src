<?php // lint >= 8.0
namespace CoverageGapMethodTagConstDefaults;

use function PHPStan\Testing\assertType;

/**
 * @method ($asText is true ? string : list<string>) words(int $nb = 3, bool $asText = false)
 * @method ($nb is 3 ? 'three' : 'other') count(int $nb = 3)
 */
class Gen
{
	/** @param mixed[] $arguments */
	public function __call(string $name, array $arguments): mixed
	{
		return null;
	}
}

function f(Gen $g): void
{
	assertType('list<string>', $g->words());
	assertType('string', $g->words(asText: true));
	assertType("'three'", $g->count());
	assertType("'other'", $g->count(4));
}
