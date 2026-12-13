<?php // lint >= 8.0
namespace CoverageGapNullsafePropNarrowingExtension;

use function PHPStan\Testing\assertType;

class Item {}
class SpecialItem extends Item {}

final class Holder {
	/** @var array{0: 'a', 1: 'b', 2: 'c'} */
	public $tags = ['a', 'b', 'c'];

	public ?Item $item = null;
}

function inArray(?Holder $h, string $x): void {
	if (in_array($x, $h?->tags, true)) {
		assertType('string', $x); // could be 'a'|'b'|'c'
		assertType('CoverageGapNullsafePropNarrowingExtension\\Holder', $h);
	}
}

function isA(?Holder $h): void {
	if (is_a($h?->item, SpecialItem::class)) {
		assertType('CoverageGapNullsafePropNarrowingExtension\\SpecialItem', $h->item);
		assertType('CoverageGapNullsafePropNarrowingExtension\\Holder', $h);
	}
}
