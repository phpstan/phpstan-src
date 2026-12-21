<?php // lint >= 8.1

/*
 * instructions: 1.751B
 * cycles: 2.049B
 * memory: 3.697MiB
 */

namespace Bug16028;

/**
 * A call or property comparison on a union of enum cases was checked once per
 * case, with the scope narrowed to it, so a loop over E::cases() took time
 * quadratic in the number of cases. Every case resolves to the same method
 * with the same signature, so the call is checked once, and the scope for a
 * case of a property holder is narrowed only when a rule reads it.
 * phpstan/phpstan#16028.
 */
enum E: int
{

	case C0 = 0;
	case C1 = 1;
	case C2 = 2;
	case C3 = 3;
	case C4 = 4;
	case C5 = 5;
	case C6 = 6;
	case C7 = 7;
	case C8 = 8;
	case C9 = 9;
	case C10 = 10;
	case C11 = 11;
	case C12 = 12;
	case C13 = 13;
	case C14 = 14;
	case C15 = 15;
	case C16 = 16;
	case C17 = 17;
	case C18 = 18;
	case C19 = 19;
	case C20 = 20;
	case C21 = 21;
	case C22 = 22;
	case C23 = 23;
	case C24 = 24;
	case C25 = 25;
	case C26 = 26;
	case C27 = 27;
	case C28 = 28;
	case C29 = 29;
	case C30 = 30;
	case C31 = 31;
	case C32 = 32;
	case C33 = 33;
	case C34 = 34;
	case C35 = 35;
	case C36 = 36;
	case C37 = 37;
	case C38 = 38;
	case C39 = 39;
	case C40 = 40;
	case C41 = 41;
	case C42 = 42;
	case C43 = 43;
	case C44 = 44;
	case C45 = 45;
	case C46 = 46;
	case C47 = 47;
	case C48 = 48;
	case C49 = 49;
	case C50 = 50;
	case C51 = 51;
	case C52 = 52;
	case C53 = 53;
	case C54 = 54;
	case C55 = 55;
	case C56 = 56;
	case C57 = 57;
	case C58 = 58;
	case C59 = 59;
	case C60 = 60;
	case C61 = 61;
	case C62 = 62;
	case C63 = 63;
	case C64 = 64;
	case C65 = 65;
	case C66 = 66;
	case C67 = 67;
	case C68 = 68;
	case C69 = 69;
	case C70 = 70;
	case C71 = 71;
	case C72 = 72;
	case C73 = 73;
	case C74 = 74;
	case C75 = 75;
	case C76 = 76;
	case C77 = 77;
	case C78 = 78;
	case C79 = 79;
	case C80 = 80;
	case C81 = 81;
	case C82 = 82;
	case C83 = 83;
	case C84 = 84;
	case C85 = 85;
	case C86 = 86;
	case C87 = 87;
	case C88 = 88;
	case C89 = 89;
	case C90 = 90;
	case C91 = 91;
	case C92 = 92;
	case C93 = 93;
	case C94 = 94;
	case C95 = 95;
	case C96 = 96;
	case C97 = 97;
	case C98 = 98;
	case C99 = 99;

	public function label(int $pad, string $suffix): string
	{
		return str_pad($this->name, $pad) . $suffix;
	}

}

function calls(): string
{
	$s = '';
	foreach (E::cases() as $e) {
		$s .= $e->label(0, 'x0');
		$s .= $e->label(1, 'x1');
		$s .= $e->label(2, 'x2');
		$s .= $e->label(3, 'x3');
		$s .= $e->label(4, 'x4');
		$s .= $e->label(5, 'x5');
		$s .= $e->label(6, 'x6');
		$s .= $e->label(7, 'x7');
		$s .= $e->label(8, 'x8');
		$s .= $e->label(9, 'x9');
		$s .= $e->label(10, 'x10');
		$s .= $e->label(11, 'x11');
		$s .= $e->label(12, 'x12');
		$s .= $e->label(13, 'x13');
		$s .= $e->label(14, 'x14');
		$s .= $e->label(15, 'x15');
		$s .= $e->label(16, 'x16');
		$s .= $e->label(17, 'x17');
		$s .= $e->label(18, 'x18');
		$s .= $e->label(19, 'x19');
	}

	return $s;
}

function propertyComparisons(): int
{
	$n = 0;
	foreach (E::cases() as $e) {
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
		if ($e->value === null) {
			$n++;
		}
	}

	return $n;
}
