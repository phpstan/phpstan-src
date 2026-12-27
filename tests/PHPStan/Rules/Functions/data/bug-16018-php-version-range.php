<?php declare(strict_types = 1);

namespace Bug16018PhpVersionRange;

function codePointOfEmptyString(): int
{
	return mb_ord('', 'UTF-8');
}

function characterInBase64(): string
{
	return mb_chr(65, 'BASE64');
}
