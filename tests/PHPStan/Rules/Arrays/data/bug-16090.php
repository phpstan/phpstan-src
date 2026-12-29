<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16090;

class Foo
{
	public function get(): ?string
	{
		return null;
	}
}

/** @param array{b: Foo} $array */
function regular(array $array): string
{
	return $array['a']->get() ?? 'default'; // reported
}

/** @param array{b: Foo} $array */
function nullsafe(array $array): string
{
	return $array['a']?->get() ?? 'default'; // Warning: Undefined array key "a"
}

echo nullsafe(['b' => new Foo()]);
