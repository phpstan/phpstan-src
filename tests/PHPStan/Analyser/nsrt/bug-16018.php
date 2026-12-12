<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16018;

use function PHPStan\Testing\assertType;

function codePoints(int $code, bool $bool): void
{
	assertType('string|false', mb_chr($code));
	assertType('string|false', mb_chr($code, 'UTF-8'));
	assertType('string|false', mb_chr($code, 'ISO-8859-1'));
	assertType('*NEVER*', mb_chr($code, 'foo'));

	assertType("'D'", mb_chr(68));
	assertType("'D'", mb_chr(68, 'UTF-8'));
	assertType("'é'", mb_chr(0xE9, 'UTF-8'));
	assertType('false', mb_chr(0xD800, 'UTF-8'));
	assertType('false', mb_chr(0x110000, 'UTF-8'));
	assertType('false', mb_chr(-1, 'UTF-8'));
	assertType('false', mb_chr(0x80, 'ASCII'));
	assertType('false', mb_chr(0x100, 'ISO-8859-1'));
	assertType("'D'|false", mb_chr($bool ? 68 : 0xD800, 'UTF-8'));
	assertType('*NEVER*', mb_chr(65, 'BASE64'));
}

function characters(string $character, bool $bool): void
{
	assertType('int|false', mb_ord($character));
	assertType('int|false', mb_ord($character, 'UTF-8'));
	assertType('int|false', mb_ord($character, 'SJIS'));
	assertType('*NEVER*', mb_ord($character, 'foo'));

	assertType('68', mb_ord('D'));
	assertType('68', mb_ord('D', 'UTF-8'));
	assertType('233', mb_ord('é', 'UTF-8'));
	assertType('false', mb_ord("\xFF", 'UTF-8'));
	assertType('false', mb_ord("\xED\xA0\x80", 'UTF-8'));
	assertType('68|false', mb_ord($bool ? 'D' : "\xFF", 'UTF-8'));
	assertType('*NEVER*', mb_ord('', 'UTF-8'));
	assertType('68', mb_ord($bool ? 'D' : '', 'UTF-8'));
}
