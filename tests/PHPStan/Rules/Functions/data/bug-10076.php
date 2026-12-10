<?php

namespace Bug10076;

use DateTime;

/**
 * @template T
 *
 * @param 'object'|'array'|class-string<T> $type
 *
 * @return list<mixed>
 */
function result($type = 'object'): array
{
	return [];
}

result();
result('object');
result('array');
result(DateTime::class);
