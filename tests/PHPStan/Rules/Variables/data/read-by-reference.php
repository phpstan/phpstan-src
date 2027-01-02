<?php

namespace ReadByReference;

function push(): void
{
	array_push($stack, 1);
}

function parse(\IntlDateFormatter $formatter): void
{
	datefmt_parse($formatter, '1. 1. 2027', $offset);
}
