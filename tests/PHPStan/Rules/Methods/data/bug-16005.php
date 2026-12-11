<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16005;

final class Text {}

class Base
{
	public function setValue(mixed $value): static { return $this; }
}

final class PlainInput extends Base {}

final class TextInput extends Base
{
	/** @param ?Text $value */
	public function setValue(mixed $value): static { return $this; }
}

final class Helper
{
	/**
	 * @param \Closure(): ($input is PlainInput ? ?string : Text) $getValue
	 */
	public static function setup(PlainInput|TextInput $input, \Closure $getValue): Base
	{
		return $input->setValue($getValue());
	}
}
