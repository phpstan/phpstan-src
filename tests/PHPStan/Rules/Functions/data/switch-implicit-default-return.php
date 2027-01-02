<?php

namespace SwitchImplicitDefaultReturn;

/** @param 'a'|'b' $type */
function doFoo(string $type): string
{
	switch ($type) {
		case 'a':
			return 'first';
		case 'b':
			return 'second';
	}

	return 1;
}
