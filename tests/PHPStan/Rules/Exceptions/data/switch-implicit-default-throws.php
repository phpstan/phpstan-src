<?php

namespace SwitchImplicitDefaultThrows;

/**
 * @param 'a'|'b' $type
 * @throws \DomainException
 */
function doFoo(string $type): string
{
	switch ($type) {
		case 'a':
			return 'first';
		case 'b':
			return 'second';
	}

	throw new \DomainException($type);
}
