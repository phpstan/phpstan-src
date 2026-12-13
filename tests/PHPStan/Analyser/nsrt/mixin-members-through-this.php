<?php // lint >= 8.0
namespace CoverageGapB2StaticMixinMembers;
use function PHPStan\Testing\assertType;

class Helper {
	public int $count = 0;
	public function name(): string { return ''; }
}

/** @mixin Helper */
final class Host {
	public function __get(string $n): mixed { return null; }
	/** @param array<mixed> $a */
	public function __call(string $n, array $a): mixed { return null; }

	public function test(): void {
		assertType('int', $this->count);
		assertType('string', $this->name());
	}

	public static function make(): static { return new static(); }
}

function f(): void {
	$h = Host::make();
	assertType('int', $h->count);
}
