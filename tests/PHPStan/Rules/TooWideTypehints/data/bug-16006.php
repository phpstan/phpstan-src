<?php

namespace Bug16006;

/**
 * @param array<mixed>|object $values
 * @return array<mixed>|\ArrayAccess<mixed, mixed>
 */
function values($values)
{
	if (!is_array($values) && !$values instanceof \ArrayAccess) {
		throw new \LogicException();
	}

	return $values; // accepted
}
