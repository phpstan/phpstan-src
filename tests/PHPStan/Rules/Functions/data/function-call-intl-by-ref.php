<?php declare(strict_types = 1);

namespace FunctionCallIntlByRef;

function parse(\NumberFormatter $formatter, \IntlTimeZone $timeZone): void
{
	$position = 0;
	numfmt_parse($formatter, '1', \NumberFormatter::TYPE_DOUBLE, $position);

	intltz_get_offset($timeZone, 0.0, false, $rawOffset, $dstOffset);

	intltz_get_canonical_id('UTC', $isSystemId);

	numfmt_parse($formatter, '1');

	intltz_get_canonical_id('UTC');
}
