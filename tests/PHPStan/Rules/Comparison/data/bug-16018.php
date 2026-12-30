<?php declare(strict_types = 1);

namespace Bug16018;

function fromCode(int $code): string
{
	$character = mb_chr($code, 'UTF-8');

	if ($character === false) {
		throw new \LogicException('No character of Unicode.');
	}

	return $character;
}

function codePoint(string $character): int
{
	$code = mb_ord($character, 'UTF-8');

	if ($code === false) {
		throw new \LogicException('No valid UTF-8.');
	}

	return $code;
}

var_dump(mb_chr(0xD800, 'UTF-8')); // false
var_dump(mb_ord("\xFF", 'UTF-8')); // false
