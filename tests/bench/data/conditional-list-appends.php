<?php declare(strict_types = 1);

/*
 * instructions: 2.133B
 * cycles: 2.443B
 * memory: 17.54MiB
 */

namespace BenchConditionalListAppends;

/**
 * A list appended to in many branches is an exact union of a shape per
 * combination of the appends taken. Without a cap on the shapes a union keeps,
 * each join and append worked on a type quadratic in the branches.
 */
final class Holder
{

	/**
	 * @return list<int>
	 */
	public function collect(
		bool $p0,
		bool $p1,
		bool $p2,
		bool $p3,
		bool $p4,
		bool $p5,
		bool $p6,
		bool $p7,
		bool $p8,
		bool $p9,
		bool $p10,
		bool $p11,
		bool $p12,
		bool $p13,
		bool $p14,
		bool $p15,
		bool $p16,
		bool $p17,
		bool $p18,
		bool $p19,
		bool $p20,
		bool $p21,
		bool $p22,
		bool $p23,
		bool $p24,
		bool $p25,
		bool $p26,
		bool $p27,
		bool $p28,
		bool $p29,
		bool $p30,
		bool $p31,
		bool $p32,
		bool $p33,
		bool $p34,
		bool $p35,
		bool $p36,
		bool $p37,
		bool $p38,
		bool $p39,
		bool $p40,
		bool $p41,
		bool $p42,
		bool $p43,
		bool $p44,
		bool $p45,
		bool $p46,
		bool $p47,
		bool $p48,
		bool $p49,
		bool $p50,
		bool $p51,
		bool $p52,
		bool $p53,
		bool $p54,
		bool $p55,
		bool $p56,
		bool $p57,
		bool $p58,
		bool $p59,
		bool $p60,
		bool $p61,
		bool $p62,
		bool $p63,
		bool $p64,
		bool $p65,
		bool $p66,
		bool $p67,
		bool $p68,
		bool $p69,
		bool $p70,
		bool $p71,
		bool $p72,
		bool $p73,
		bool $p74,
		bool $p75,
		bool $p76,
		bool $p77,
		bool $p78,
		bool $p79,
	): array
	{
		$items = [];
		if ($p0) {
			$items[] = 0;
		}
		if ($p1) {
			$items[] = 1;
		}
		if ($p2) {
			$items[] = 2;
		}
		if ($p3) {
			$items[] = 3;
		}
		if ($p4) {
			$items[] = 4;
		}
		if ($p5) {
			$items[] = 5;
		}
		if ($p6) {
			$items[] = 6;
		}
		if ($p7) {
			$items[] = 7;
		}
		if ($p8) {
			$items[] = 8;
		}
		if ($p9) {
			$items[] = 9;
		}
		if ($p10) {
			$items[] = 10;
		}
		if ($p11) {
			$items[] = 11;
		}
		if ($p12) {
			$items[] = 12;
		}
		if ($p13) {
			$items[] = 13;
		}
		if ($p14) {
			$items[] = 14;
		}
		if ($p15) {
			$items[] = 15;
		}
		if ($p16) {
			$items[] = 16;
		}
		if ($p17) {
			$items[] = 17;
		}
		if ($p18) {
			$items[] = 18;
		}
		if ($p19) {
			$items[] = 19;
		}
		if ($p20) {
			$items[] = 20;
		}
		if ($p21) {
			$items[] = 21;
		}
		if ($p22) {
			$items[] = 22;
		}
		if ($p23) {
			$items[] = 23;
		}
		if ($p24) {
			$items[] = 24;
		}
		if ($p25) {
			$items[] = 25;
		}
		if ($p26) {
			$items[] = 26;
		}
		if ($p27) {
			$items[] = 27;
		}
		if ($p28) {
			$items[] = 28;
		}
		if ($p29) {
			$items[] = 29;
		}
		if ($p30) {
			$items[] = 30;
		}
		if ($p31) {
			$items[] = 31;
		}
		if ($p32) {
			$items[] = 32;
		}
		if ($p33) {
			$items[] = 33;
		}
		if ($p34) {
			$items[] = 34;
		}
		if ($p35) {
			$items[] = 35;
		}
		if ($p36) {
			$items[] = 36;
		}
		if ($p37) {
			$items[] = 37;
		}
		if ($p38) {
			$items[] = 38;
		}
		if ($p39) {
			$items[] = 39;
		}
		if ($p40) {
			$items[] = 40;
		}
		if ($p41) {
			$items[] = 41;
		}
		if ($p42) {
			$items[] = 42;
		}
		if ($p43) {
			$items[] = 43;
		}
		if ($p44) {
			$items[] = 44;
		}
		if ($p45) {
			$items[] = 45;
		}
		if ($p46) {
			$items[] = 46;
		}
		if ($p47) {
			$items[] = 47;
		}
		if ($p48) {
			$items[] = 48;
		}
		if ($p49) {
			$items[] = 49;
		}
		if ($p50) {
			$items[] = 50;
		}
		if ($p51) {
			$items[] = 51;
		}
		if ($p52) {
			$items[] = 52;
		}
		if ($p53) {
			$items[] = 53;
		}
		if ($p54) {
			$items[] = 54;
		}
		if ($p55) {
			$items[] = 55;
		}
		if ($p56) {
			$items[] = 56;
		}
		if ($p57) {
			$items[] = 57;
		}
		if ($p58) {
			$items[] = 58;
		}
		if ($p59) {
			$items[] = 59;
		}
		if ($p60) {
			$items[] = 60;
		}
		if ($p61) {
			$items[] = 61;
		}
		if ($p62) {
			$items[] = 62;
		}
		if ($p63) {
			$items[] = 63;
		}
		if ($p64) {
			$items[] = 64;
		}
		if ($p65) {
			$items[] = 65;
		}
		if ($p66) {
			$items[] = 66;
		}
		if ($p67) {
			$items[] = 67;
		}
		if ($p68) {
			$items[] = 68;
		}
		if ($p69) {
			$items[] = 69;
		}
		if ($p70) {
			$items[] = 70;
		}
		if ($p71) {
			$items[] = 71;
		}
		if ($p72) {
			$items[] = 72;
		}
		if ($p73) {
			$items[] = 73;
		}
		if ($p74) {
			$items[] = 74;
		}
		if ($p75) {
			$items[] = 75;
		}
		if ($p76) {
			$items[] = 76;
		}
		if ($p77) {
			$items[] = 77;
		}
		if ($p78) {
			$items[] = 78;
		}
		if ($p79) {
			$items[] = 79;
		}

		return $items;
	}

}
