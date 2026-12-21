<?php // lint >= 8.2

/*
 * instructions: 5.450B
 * cycles: 6.938B
 * memory: 39.84MiB
 */

declare(strict_types = 1);

namespace BenchPropertyInitializationMergedAtThisCalls;

/**
 * Each call on $this merges the properties initialized at the end of the called
 * method's walk into the caller's scope. Every property of this class is
 * initialized for certain in all its methods, so a merge that walked them all
 * at each call cost the number of properties times the number of calls.
 */
final readonly class Configuration
{

	private ?string $option0;
	private ?string $option1;
	private ?string $option2;
	private ?string $option3;
	private ?string $option4;
	private ?string $option5;
	private ?string $option6;
	private ?string $option7;
	private ?string $option8;
	private ?string $option9;
	private ?string $option10;
	private ?string $option11;
	private ?string $option12;
	private ?string $option13;
	private ?string $option14;
	private ?string $option15;
	private ?string $option16;
	private ?string $option17;
	private ?string $option18;
	private ?string $option19;
	private ?string $option20;
	private ?string $option21;
	private ?string $option22;
	private ?string $option23;
	private ?string $option24;
	private ?string $option25;
	private ?string $option26;
	private ?string $option27;
	private ?string $option28;
	private ?string $option29;
	private ?string $option30;
	private ?string $option31;
	private ?string $option32;
	private ?string $option33;
	private ?string $option34;
	private ?string $option35;
	private ?string $option36;
	private ?string $option37;
	private ?string $option38;
	private ?string $option39;
	private ?string $option40;
	private ?string $option41;
	private ?string $option42;
	private ?string $option43;
	private ?string $option44;
	private ?string $option45;
	private ?string $option46;
	private ?string $option47;
	private ?string $option48;
	private ?string $option49;
	private ?string $option50;
	private ?string $option51;
	private ?string $option52;
	private ?string $option53;
	private ?string $option54;
	private ?string $option55;
	private ?string $option56;
	private ?string $option57;
	private ?string $option58;
	private ?string $option59;
	private ?string $option60;
	private ?string $option61;
	private ?string $option62;
	private ?string $option63;
	private ?string $option64;
	private ?string $option65;
	private ?string $option66;
	private ?string $option67;
	private ?string $option68;
	private ?string $option69;
	private ?string $option70;
	private ?string $option71;
	private ?string $option72;
	private ?string $option73;
	private ?string $option74;
	private ?string $option75;
	private ?string $option76;
	private ?string $option77;
	private ?string $option78;
	private ?string $option79;
	private ?string $option80;
	private ?string $option81;
	private ?string $option82;
	private ?string $option83;
	private ?string $option84;
	private ?string $option85;
	private ?string $option86;
	private ?string $option87;
	private ?string $option88;
	private ?string $option89;
	private ?string $option90;
	private ?string $option91;
	private ?string $option92;
	private ?string $option93;
	private ?string $option94;
	private ?string $option95;
	private ?string $option96;
	private ?string $option97;
	private ?string $option98;
	private ?string $option99;
	private ?string $option100;
	private ?string $option101;
	private ?string $option102;
	private ?string $option103;
	private ?string $option104;
	private ?string $option105;
	private ?string $option106;
	private ?string $option107;
	private ?string $option108;
	private ?string $option109;
	private ?string $option110;
	private ?string $option111;
	private ?string $option112;
	private ?string $option113;
	private ?string $option114;
	private ?string $option115;
	private ?string $option116;
	private ?string $option117;
	private ?string $option118;
	private ?string $option119;
	private ?string $option120;
	private ?string $option121;
	private ?string $option122;
	private ?string $option123;
	private ?string $option124;
	private ?string $option125;
	private ?string $option126;
	private ?string $option127;
	private ?string $option128;
	private ?string $option129;
	private ?string $option130;
	private ?string $option131;
	private ?string $option132;
	private ?string $option133;
	private ?string $option134;
	private ?string $option135;
	private ?string $option136;
	private ?string $option137;
	private ?string $option138;
	private ?string $option139;
	private ?string $option140;
	private ?string $option141;
	private ?string $option142;
	private ?string $option143;
	private ?string $option144;
	private ?string $option145;
	private ?string $option146;
	private ?string $option147;
	private ?string $option148;
	private ?string $option149;

	public function __construct(
		?string $option0,
		?string $option1,
		?string $option2,
		?string $option3,
		?string $option4,
		?string $option5,
		?string $option6,
		?string $option7,
		?string $option8,
		?string $option9,
		?string $option10,
		?string $option11,
		?string $option12,
		?string $option13,
		?string $option14,
		?string $option15,
		?string $option16,
		?string $option17,
		?string $option18,
		?string $option19,
		?string $option20,
		?string $option21,
		?string $option22,
		?string $option23,
		?string $option24,
		?string $option25,
		?string $option26,
		?string $option27,
		?string $option28,
		?string $option29,
		?string $option30,
		?string $option31,
		?string $option32,
		?string $option33,
		?string $option34,
		?string $option35,
		?string $option36,
		?string $option37,
		?string $option38,
		?string $option39,
		?string $option40,
		?string $option41,
		?string $option42,
		?string $option43,
		?string $option44,
		?string $option45,
		?string $option46,
		?string $option47,
		?string $option48,
		?string $option49,
		?string $option50,
		?string $option51,
		?string $option52,
		?string $option53,
		?string $option54,
		?string $option55,
		?string $option56,
		?string $option57,
		?string $option58,
		?string $option59,
		?string $option60,
		?string $option61,
		?string $option62,
		?string $option63,
		?string $option64,
		?string $option65,
		?string $option66,
		?string $option67,
		?string $option68,
		?string $option69,
		?string $option70,
		?string $option71,
		?string $option72,
		?string $option73,
		?string $option74,
		?string $option75,
		?string $option76,
		?string $option77,
		?string $option78,
		?string $option79,
		?string $option80,
		?string $option81,
		?string $option82,
		?string $option83,
		?string $option84,
		?string $option85,
		?string $option86,
		?string $option87,
		?string $option88,
		?string $option89,
		?string $option90,
		?string $option91,
		?string $option92,
		?string $option93,
		?string $option94,
		?string $option95,
		?string $option96,
		?string $option97,
		?string $option98,
		?string $option99,
		?string $option100,
		?string $option101,
		?string $option102,
		?string $option103,
		?string $option104,
		?string $option105,
		?string $option106,
		?string $option107,
		?string $option108,
		?string $option109,
		?string $option110,
		?string $option111,
		?string $option112,
		?string $option113,
		?string $option114,
		?string $option115,
		?string $option116,
		?string $option117,
		?string $option118,
		?string $option119,
		?string $option120,
		?string $option121,
		?string $option122,
		?string $option123,
		?string $option124,
		?string $option125,
		?string $option126,
		?string $option127,
		?string $option128,
		?string $option129,
		?string $option130,
		?string $option131,
		?string $option132,
		?string $option133,
		?string $option134,
		?string $option135,
		?string $option136,
		?string $option137,
		?string $option138,
		?string $option139,
		?string $option140,
		?string $option141,
		?string $option142,
		?string $option143,
		?string $option144,
		?string $option145,
		?string $option146,
		?string $option147,
		?string $option148,
		?string $option149,
	)
	{
		$this->option0 = $option0;
		$this->option1 = $option1;
		$this->option2 = $option2;
		$this->option3 = $option3;
		$this->option4 = $option4;
		$this->option5 = $option5;
		$this->option6 = $option6;
		$this->option7 = $option7;
		$this->option8 = $option8;
		$this->option9 = $option9;
		$this->option10 = $option10;
		$this->option11 = $option11;
		$this->option12 = $option12;
		$this->option13 = $option13;
		$this->option14 = $option14;
		$this->option15 = $option15;
		$this->option16 = $option16;
		$this->option17 = $option17;
		$this->option18 = $option18;
		$this->option19 = $option19;
		$this->option20 = $option20;
		$this->option21 = $option21;
		$this->option22 = $option22;
		$this->option23 = $option23;
		$this->option24 = $option24;
		$this->option25 = $option25;
		$this->option26 = $option26;
		$this->option27 = $option27;
		$this->option28 = $option28;
		$this->option29 = $option29;
		$this->option30 = $option30;
		$this->option31 = $option31;
		$this->option32 = $option32;
		$this->option33 = $option33;
		$this->option34 = $option34;
		$this->option35 = $option35;
		$this->option36 = $option36;
		$this->option37 = $option37;
		$this->option38 = $option38;
		$this->option39 = $option39;
		$this->option40 = $option40;
		$this->option41 = $option41;
		$this->option42 = $option42;
		$this->option43 = $option43;
		$this->option44 = $option44;
		$this->option45 = $option45;
		$this->option46 = $option46;
		$this->option47 = $option47;
		$this->option48 = $option48;
		$this->option49 = $option49;
		$this->option50 = $option50;
		$this->option51 = $option51;
		$this->option52 = $option52;
		$this->option53 = $option53;
		$this->option54 = $option54;
		$this->option55 = $option55;
		$this->option56 = $option56;
		$this->option57 = $option57;
		$this->option58 = $option58;
		$this->option59 = $option59;
		$this->option60 = $option60;
		$this->option61 = $option61;
		$this->option62 = $option62;
		$this->option63 = $option63;
		$this->option64 = $option64;
		$this->option65 = $option65;
		$this->option66 = $option66;
		$this->option67 = $option67;
		$this->option68 = $option68;
		$this->option69 = $option69;
		$this->option70 = $option70;
		$this->option71 = $option71;
		$this->option72 = $option72;
		$this->option73 = $option73;
		$this->option74 = $option74;
		$this->option75 = $option75;
		$this->option76 = $option76;
		$this->option77 = $option77;
		$this->option78 = $option78;
		$this->option79 = $option79;
		$this->option80 = $option80;
		$this->option81 = $option81;
		$this->option82 = $option82;
		$this->option83 = $option83;
		$this->option84 = $option84;
		$this->option85 = $option85;
		$this->option86 = $option86;
		$this->option87 = $option87;
		$this->option88 = $option88;
		$this->option89 = $option89;
		$this->option90 = $option90;
		$this->option91 = $option91;
		$this->option92 = $option92;
		$this->option93 = $option93;
		$this->option94 = $option94;
		$this->option95 = $option95;
		$this->option96 = $option96;
		$this->option97 = $option97;
		$this->option98 = $option98;
		$this->option99 = $option99;
		$this->option100 = $option100;
		$this->option101 = $option101;
		$this->option102 = $option102;
		$this->option103 = $option103;
		$this->option104 = $option104;
		$this->option105 = $option105;
		$this->option106 = $option106;
		$this->option107 = $option107;
		$this->option108 = $option108;
		$this->option109 = $option109;
		$this->option110 = $option110;
		$this->option111 = $option111;
		$this->option112 = $option112;
		$this->option113 = $option113;
		$this->option114 = $option114;
		$this->option115 = $option115;
		$this->option116 = $option116;
		$this->option117 = $option117;
		$this->option118 = $option118;
		$this->option119 = $option119;
		$this->option120 = $option120;
		$this->option121 = $option121;
		$this->option122 = $option122;
		$this->option123 = $option123;
		$this->option124 = $option124;
		$this->option125 = $option125;
		$this->option126 = $option126;
		$this->option127 = $option127;
		$this->option128 = $option128;
		$this->option129 = $option129;
		$this->option130 = $option130;
		$this->option131 = $option131;
		$this->option132 = $option132;
		$this->option133 = $option133;
		$this->option134 = $option134;
		$this->option135 = $option135;
		$this->option136 = $option136;
		$this->option137 = $option137;
		$this->option138 = $option138;
		$this->option139 = $option139;
		$this->option140 = $option140;
		$this->option141 = $option141;
		$this->option142 = $option142;
		$this->option143 = $option143;
		$this->option144 = $option144;
		$this->option145 = $option145;
		$this->option146 = $option146;
		$this->option147 = $option147;
		$this->option148 = $option148;
		$this->option149 = $option149;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option0
	 */
	public function hasOption0(): bool
	{
		return $this->option0 !== null;
	}

	public function option0(): string
	{
		if (!$this->hasOption0()) {
			throw new \LogicException();
		}

		return $this->option0;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option1
	 */
	public function hasOption1(): bool
	{
		return $this->option1 !== null;
	}

	public function option1(): string
	{
		if (!$this->hasOption1()) {
			throw new \LogicException();
		}

		return $this->option1;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option2
	 */
	public function hasOption2(): bool
	{
		return $this->option2 !== null;
	}

	public function option2(): string
	{
		if (!$this->hasOption2()) {
			throw new \LogicException();
		}

		return $this->option2;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option3
	 */
	public function hasOption3(): bool
	{
		return $this->option3 !== null;
	}

	public function option3(): string
	{
		if (!$this->hasOption3()) {
			throw new \LogicException();
		}

		return $this->option3;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option4
	 */
	public function hasOption4(): bool
	{
		return $this->option4 !== null;
	}

	public function option4(): string
	{
		if (!$this->hasOption4()) {
			throw new \LogicException();
		}

		return $this->option4;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option5
	 */
	public function hasOption5(): bool
	{
		return $this->option5 !== null;
	}

	public function option5(): string
	{
		if (!$this->hasOption5()) {
			throw new \LogicException();
		}

		return $this->option5;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option6
	 */
	public function hasOption6(): bool
	{
		return $this->option6 !== null;
	}

	public function option6(): string
	{
		if (!$this->hasOption6()) {
			throw new \LogicException();
		}

		return $this->option6;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option7
	 */
	public function hasOption7(): bool
	{
		return $this->option7 !== null;
	}

	public function option7(): string
	{
		if (!$this->hasOption7()) {
			throw new \LogicException();
		}

		return $this->option7;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option8
	 */
	public function hasOption8(): bool
	{
		return $this->option8 !== null;
	}

	public function option8(): string
	{
		if (!$this->hasOption8()) {
			throw new \LogicException();
		}

		return $this->option8;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option9
	 */
	public function hasOption9(): bool
	{
		return $this->option9 !== null;
	}

	public function option9(): string
	{
		if (!$this->hasOption9()) {
			throw new \LogicException();
		}

		return $this->option9;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option10
	 */
	public function hasOption10(): bool
	{
		return $this->option10 !== null;
	}

	public function option10(): string
	{
		if (!$this->hasOption10()) {
			throw new \LogicException();
		}

		return $this->option10;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option11
	 */
	public function hasOption11(): bool
	{
		return $this->option11 !== null;
	}

	public function option11(): string
	{
		if (!$this->hasOption11()) {
			throw new \LogicException();
		}

		return $this->option11;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option12
	 */
	public function hasOption12(): bool
	{
		return $this->option12 !== null;
	}

	public function option12(): string
	{
		if (!$this->hasOption12()) {
			throw new \LogicException();
		}

		return $this->option12;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option13
	 */
	public function hasOption13(): bool
	{
		return $this->option13 !== null;
	}

	public function option13(): string
	{
		if (!$this->hasOption13()) {
			throw new \LogicException();
		}

		return $this->option13;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option14
	 */
	public function hasOption14(): bool
	{
		return $this->option14 !== null;
	}

	public function option14(): string
	{
		if (!$this->hasOption14()) {
			throw new \LogicException();
		}

		return $this->option14;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option15
	 */
	public function hasOption15(): bool
	{
		return $this->option15 !== null;
	}

	public function option15(): string
	{
		if (!$this->hasOption15()) {
			throw new \LogicException();
		}

		return $this->option15;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option16
	 */
	public function hasOption16(): bool
	{
		return $this->option16 !== null;
	}

	public function option16(): string
	{
		if (!$this->hasOption16()) {
			throw new \LogicException();
		}

		return $this->option16;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option17
	 */
	public function hasOption17(): bool
	{
		return $this->option17 !== null;
	}

	public function option17(): string
	{
		if (!$this->hasOption17()) {
			throw new \LogicException();
		}

		return $this->option17;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option18
	 */
	public function hasOption18(): bool
	{
		return $this->option18 !== null;
	}

	public function option18(): string
	{
		if (!$this->hasOption18()) {
			throw new \LogicException();
		}

		return $this->option18;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option19
	 */
	public function hasOption19(): bool
	{
		return $this->option19 !== null;
	}

	public function option19(): string
	{
		if (!$this->hasOption19()) {
			throw new \LogicException();
		}

		return $this->option19;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option20
	 */
	public function hasOption20(): bool
	{
		return $this->option20 !== null;
	}

	public function option20(): string
	{
		if (!$this->hasOption20()) {
			throw new \LogicException();
		}

		return $this->option20;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option21
	 */
	public function hasOption21(): bool
	{
		return $this->option21 !== null;
	}

	public function option21(): string
	{
		if (!$this->hasOption21()) {
			throw new \LogicException();
		}

		return $this->option21;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option22
	 */
	public function hasOption22(): bool
	{
		return $this->option22 !== null;
	}

	public function option22(): string
	{
		if (!$this->hasOption22()) {
			throw new \LogicException();
		}

		return $this->option22;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option23
	 */
	public function hasOption23(): bool
	{
		return $this->option23 !== null;
	}

	public function option23(): string
	{
		if (!$this->hasOption23()) {
			throw new \LogicException();
		}

		return $this->option23;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option24
	 */
	public function hasOption24(): bool
	{
		return $this->option24 !== null;
	}

	public function option24(): string
	{
		if (!$this->hasOption24()) {
			throw new \LogicException();
		}

		return $this->option24;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option25
	 */
	public function hasOption25(): bool
	{
		return $this->option25 !== null;
	}

	public function option25(): string
	{
		if (!$this->hasOption25()) {
			throw new \LogicException();
		}

		return $this->option25;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option26
	 */
	public function hasOption26(): bool
	{
		return $this->option26 !== null;
	}

	public function option26(): string
	{
		if (!$this->hasOption26()) {
			throw new \LogicException();
		}

		return $this->option26;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option27
	 */
	public function hasOption27(): bool
	{
		return $this->option27 !== null;
	}

	public function option27(): string
	{
		if (!$this->hasOption27()) {
			throw new \LogicException();
		}

		return $this->option27;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option28
	 */
	public function hasOption28(): bool
	{
		return $this->option28 !== null;
	}

	public function option28(): string
	{
		if (!$this->hasOption28()) {
			throw new \LogicException();
		}

		return $this->option28;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option29
	 */
	public function hasOption29(): bool
	{
		return $this->option29 !== null;
	}

	public function option29(): string
	{
		if (!$this->hasOption29()) {
			throw new \LogicException();
		}

		return $this->option29;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option30
	 */
	public function hasOption30(): bool
	{
		return $this->option30 !== null;
	}

	public function option30(): string
	{
		if (!$this->hasOption30()) {
			throw new \LogicException();
		}

		return $this->option30;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option31
	 */
	public function hasOption31(): bool
	{
		return $this->option31 !== null;
	}

	public function option31(): string
	{
		if (!$this->hasOption31()) {
			throw new \LogicException();
		}

		return $this->option31;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option32
	 */
	public function hasOption32(): bool
	{
		return $this->option32 !== null;
	}

	public function option32(): string
	{
		if (!$this->hasOption32()) {
			throw new \LogicException();
		}

		return $this->option32;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option33
	 */
	public function hasOption33(): bool
	{
		return $this->option33 !== null;
	}

	public function option33(): string
	{
		if (!$this->hasOption33()) {
			throw new \LogicException();
		}

		return $this->option33;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option34
	 */
	public function hasOption34(): bool
	{
		return $this->option34 !== null;
	}

	public function option34(): string
	{
		if (!$this->hasOption34()) {
			throw new \LogicException();
		}

		return $this->option34;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option35
	 */
	public function hasOption35(): bool
	{
		return $this->option35 !== null;
	}

	public function option35(): string
	{
		if (!$this->hasOption35()) {
			throw new \LogicException();
		}

		return $this->option35;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option36
	 */
	public function hasOption36(): bool
	{
		return $this->option36 !== null;
	}

	public function option36(): string
	{
		if (!$this->hasOption36()) {
			throw new \LogicException();
		}

		return $this->option36;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option37
	 */
	public function hasOption37(): bool
	{
		return $this->option37 !== null;
	}

	public function option37(): string
	{
		if (!$this->hasOption37()) {
			throw new \LogicException();
		}

		return $this->option37;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option38
	 */
	public function hasOption38(): bool
	{
		return $this->option38 !== null;
	}

	public function option38(): string
	{
		if (!$this->hasOption38()) {
			throw new \LogicException();
		}

		return $this->option38;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option39
	 */
	public function hasOption39(): bool
	{
		return $this->option39 !== null;
	}

	public function option39(): string
	{
		if (!$this->hasOption39()) {
			throw new \LogicException();
		}

		return $this->option39;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option40
	 */
	public function hasOption40(): bool
	{
		return $this->option40 !== null;
	}

	public function option40(): string
	{
		if (!$this->hasOption40()) {
			throw new \LogicException();
		}

		return $this->option40;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option41
	 */
	public function hasOption41(): bool
	{
		return $this->option41 !== null;
	}

	public function option41(): string
	{
		if (!$this->hasOption41()) {
			throw new \LogicException();
		}

		return $this->option41;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option42
	 */
	public function hasOption42(): bool
	{
		return $this->option42 !== null;
	}

	public function option42(): string
	{
		if (!$this->hasOption42()) {
			throw new \LogicException();
		}

		return $this->option42;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option43
	 */
	public function hasOption43(): bool
	{
		return $this->option43 !== null;
	}

	public function option43(): string
	{
		if (!$this->hasOption43()) {
			throw new \LogicException();
		}

		return $this->option43;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option44
	 */
	public function hasOption44(): bool
	{
		return $this->option44 !== null;
	}

	public function option44(): string
	{
		if (!$this->hasOption44()) {
			throw new \LogicException();
		}

		return $this->option44;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option45
	 */
	public function hasOption45(): bool
	{
		return $this->option45 !== null;
	}

	public function option45(): string
	{
		if (!$this->hasOption45()) {
			throw new \LogicException();
		}

		return $this->option45;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option46
	 */
	public function hasOption46(): bool
	{
		return $this->option46 !== null;
	}

	public function option46(): string
	{
		if (!$this->hasOption46()) {
			throw new \LogicException();
		}

		return $this->option46;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option47
	 */
	public function hasOption47(): bool
	{
		return $this->option47 !== null;
	}

	public function option47(): string
	{
		if (!$this->hasOption47()) {
			throw new \LogicException();
		}

		return $this->option47;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option48
	 */
	public function hasOption48(): bool
	{
		return $this->option48 !== null;
	}

	public function option48(): string
	{
		if (!$this->hasOption48()) {
			throw new \LogicException();
		}

		return $this->option48;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option49
	 */
	public function hasOption49(): bool
	{
		return $this->option49 !== null;
	}

	public function option49(): string
	{
		if (!$this->hasOption49()) {
			throw new \LogicException();
		}

		return $this->option49;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option50
	 */
	public function hasOption50(): bool
	{
		return $this->option50 !== null;
	}

	public function option50(): string
	{
		if (!$this->hasOption50()) {
			throw new \LogicException();
		}

		return $this->option50;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option51
	 */
	public function hasOption51(): bool
	{
		return $this->option51 !== null;
	}

	public function option51(): string
	{
		if (!$this->hasOption51()) {
			throw new \LogicException();
		}

		return $this->option51;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option52
	 */
	public function hasOption52(): bool
	{
		return $this->option52 !== null;
	}

	public function option52(): string
	{
		if (!$this->hasOption52()) {
			throw new \LogicException();
		}

		return $this->option52;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option53
	 */
	public function hasOption53(): bool
	{
		return $this->option53 !== null;
	}

	public function option53(): string
	{
		if (!$this->hasOption53()) {
			throw new \LogicException();
		}

		return $this->option53;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option54
	 */
	public function hasOption54(): bool
	{
		return $this->option54 !== null;
	}

	public function option54(): string
	{
		if (!$this->hasOption54()) {
			throw new \LogicException();
		}

		return $this->option54;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option55
	 */
	public function hasOption55(): bool
	{
		return $this->option55 !== null;
	}

	public function option55(): string
	{
		if (!$this->hasOption55()) {
			throw new \LogicException();
		}

		return $this->option55;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option56
	 */
	public function hasOption56(): bool
	{
		return $this->option56 !== null;
	}

	public function option56(): string
	{
		if (!$this->hasOption56()) {
			throw new \LogicException();
		}

		return $this->option56;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option57
	 */
	public function hasOption57(): bool
	{
		return $this->option57 !== null;
	}

	public function option57(): string
	{
		if (!$this->hasOption57()) {
			throw new \LogicException();
		}

		return $this->option57;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option58
	 */
	public function hasOption58(): bool
	{
		return $this->option58 !== null;
	}

	public function option58(): string
	{
		if (!$this->hasOption58()) {
			throw new \LogicException();
		}

		return $this->option58;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option59
	 */
	public function hasOption59(): bool
	{
		return $this->option59 !== null;
	}

	public function option59(): string
	{
		if (!$this->hasOption59()) {
			throw new \LogicException();
		}

		return $this->option59;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option60
	 */
	public function hasOption60(): bool
	{
		return $this->option60 !== null;
	}

	public function option60(): string
	{
		if (!$this->hasOption60()) {
			throw new \LogicException();
		}

		return $this->option60;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option61
	 */
	public function hasOption61(): bool
	{
		return $this->option61 !== null;
	}

	public function option61(): string
	{
		if (!$this->hasOption61()) {
			throw new \LogicException();
		}

		return $this->option61;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option62
	 */
	public function hasOption62(): bool
	{
		return $this->option62 !== null;
	}

	public function option62(): string
	{
		if (!$this->hasOption62()) {
			throw new \LogicException();
		}

		return $this->option62;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option63
	 */
	public function hasOption63(): bool
	{
		return $this->option63 !== null;
	}

	public function option63(): string
	{
		if (!$this->hasOption63()) {
			throw new \LogicException();
		}

		return $this->option63;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option64
	 */
	public function hasOption64(): bool
	{
		return $this->option64 !== null;
	}

	public function option64(): string
	{
		if (!$this->hasOption64()) {
			throw new \LogicException();
		}

		return $this->option64;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option65
	 */
	public function hasOption65(): bool
	{
		return $this->option65 !== null;
	}

	public function option65(): string
	{
		if (!$this->hasOption65()) {
			throw new \LogicException();
		}

		return $this->option65;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option66
	 */
	public function hasOption66(): bool
	{
		return $this->option66 !== null;
	}

	public function option66(): string
	{
		if (!$this->hasOption66()) {
			throw new \LogicException();
		}

		return $this->option66;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option67
	 */
	public function hasOption67(): bool
	{
		return $this->option67 !== null;
	}

	public function option67(): string
	{
		if (!$this->hasOption67()) {
			throw new \LogicException();
		}

		return $this->option67;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option68
	 */
	public function hasOption68(): bool
	{
		return $this->option68 !== null;
	}

	public function option68(): string
	{
		if (!$this->hasOption68()) {
			throw new \LogicException();
		}

		return $this->option68;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option69
	 */
	public function hasOption69(): bool
	{
		return $this->option69 !== null;
	}

	public function option69(): string
	{
		if (!$this->hasOption69()) {
			throw new \LogicException();
		}

		return $this->option69;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option70
	 */
	public function hasOption70(): bool
	{
		return $this->option70 !== null;
	}

	public function option70(): string
	{
		if (!$this->hasOption70()) {
			throw new \LogicException();
		}

		return $this->option70;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option71
	 */
	public function hasOption71(): bool
	{
		return $this->option71 !== null;
	}

	public function option71(): string
	{
		if (!$this->hasOption71()) {
			throw new \LogicException();
		}

		return $this->option71;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option72
	 */
	public function hasOption72(): bool
	{
		return $this->option72 !== null;
	}

	public function option72(): string
	{
		if (!$this->hasOption72()) {
			throw new \LogicException();
		}

		return $this->option72;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option73
	 */
	public function hasOption73(): bool
	{
		return $this->option73 !== null;
	}

	public function option73(): string
	{
		if (!$this->hasOption73()) {
			throw new \LogicException();
		}

		return $this->option73;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option74
	 */
	public function hasOption74(): bool
	{
		return $this->option74 !== null;
	}

	public function option74(): string
	{
		if (!$this->hasOption74()) {
			throw new \LogicException();
		}

		return $this->option74;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option75
	 */
	public function hasOption75(): bool
	{
		return $this->option75 !== null;
	}

	public function option75(): string
	{
		if (!$this->hasOption75()) {
			throw new \LogicException();
		}

		return $this->option75;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option76
	 */
	public function hasOption76(): bool
	{
		return $this->option76 !== null;
	}

	public function option76(): string
	{
		if (!$this->hasOption76()) {
			throw new \LogicException();
		}

		return $this->option76;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option77
	 */
	public function hasOption77(): bool
	{
		return $this->option77 !== null;
	}

	public function option77(): string
	{
		if (!$this->hasOption77()) {
			throw new \LogicException();
		}

		return $this->option77;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option78
	 */
	public function hasOption78(): bool
	{
		return $this->option78 !== null;
	}

	public function option78(): string
	{
		if (!$this->hasOption78()) {
			throw new \LogicException();
		}

		return $this->option78;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option79
	 */
	public function hasOption79(): bool
	{
		return $this->option79 !== null;
	}

	public function option79(): string
	{
		if (!$this->hasOption79()) {
			throw new \LogicException();
		}

		return $this->option79;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option80
	 */
	public function hasOption80(): bool
	{
		return $this->option80 !== null;
	}

	public function option80(): string
	{
		if (!$this->hasOption80()) {
			throw new \LogicException();
		}

		return $this->option80;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option81
	 */
	public function hasOption81(): bool
	{
		return $this->option81 !== null;
	}

	public function option81(): string
	{
		if (!$this->hasOption81()) {
			throw new \LogicException();
		}

		return $this->option81;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option82
	 */
	public function hasOption82(): bool
	{
		return $this->option82 !== null;
	}

	public function option82(): string
	{
		if (!$this->hasOption82()) {
			throw new \LogicException();
		}

		return $this->option82;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option83
	 */
	public function hasOption83(): bool
	{
		return $this->option83 !== null;
	}

	public function option83(): string
	{
		if (!$this->hasOption83()) {
			throw new \LogicException();
		}

		return $this->option83;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option84
	 */
	public function hasOption84(): bool
	{
		return $this->option84 !== null;
	}

	public function option84(): string
	{
		if (!$this->hasOption84()) {
			throw new \LogicException();
		}

		return $this->option84;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option85
	 */
	public function hasOption85(): bool
	{
		return $this->option85 !== null;
	}

	public function option85(): string
	{
		if (!$this->hasOption85()) {
			throw new \LogicException();
		}

		return $this->option85;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option86
	 */
	public function hasOption86(): bool
	{
		return $this->option86 !== null;
	}

	public function option86(): string
	{
		if (!$this->hasOption86()) {
			throw new \LogicException();
		}

		return $this->option86;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option87
	 */
	public function hasOption87(): bool
	{
		return $this->option87 !== null;
	}

	public function option87(): string
	{
		if (!$this->hasOption87()) {
			throw new \LogicException();
		}

		return $this->option87;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option88
	 */
	public function hasOption88(): bool
	{
		return $this->option88 !== null;
	}

	public function option88(): string
	{
		if (!$this->hasOption88()) {
			throw new \LogicException();
		}

		return $this->option88;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option89
	 */
	public function hasOption89(): bool
	{
		return $this->option89 !== null;
	}

	public function option89(): string
	{
		if (!$this->hasOption89()) {
			throw new \LogicException();
		}

		return $this->option89;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option90
	 */
	public function hasOption90(): bool
	{
		return $this->option90 !== null;
	}

	public function option90(): string
	{
		if (!$this->hasOption90()) {
			throw new \LogicException();
		}

		return $this->option90;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option91
	 */
	public function hasOption91(): bool
	{
		return $this->option91 !== null;
	}

	public function option91(): string
	{
		if (!$this->hasOption91()) {
			throw new \LogicException();
		}

		return $this->option91;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option92
	 */
	public function hasOption92(): bool
	{
		return $this->option92 !== null;
	}

	public function option92(): string
	{
		if (!$this->hasOption92()) {
			throw new \LogicException();
		}

		return $this->option92;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option93
	 */
	public function hasOption93(): bool
	{
		return $this->option93 !== null;
	}

	public function option93(): string
	{
		if (!$this->hasOption93()) {
			throw new \LogicException();
		}

		return $this->option93;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option94
	 */
	public function hasOption94(): bool
	{
		return $this->option94 !== null;
	}

	public function option94(): string
	{
		if (!$this->hasOption94()) {
			throw new \LogicException();
		}

		return $this->option94;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option95
	 */
	public function hasOption95(): bool
	{
		return $this->option95 !== null;
	}

	public function option95(): string
	{
		if (!$this->hasOption95()) {
			throw new \LogicException();
		}

		return $this->option95;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option96
	 */
	public function hasOption96(): bool
	{
		return $this->option96 !== null;
	}

	public function option96(): string
	{
		if (!$this->hasOption96()) {
			throw new \LogicException();
		}

		return $this->option96;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option97
	 */
	public function hasOption97(): bool
	{
		return $this->option97 !== null;
	}

	public function option97(): string
	{
		if (!$this->hasOption97()) {
			throw new \LogicException();
		}

		return $this->option97;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option98
	 */
	public function hasOption98(): bool
	{
		return $this->option98 !== null;
	}

	public function option98(): string
	{
		if (!$this->hasOption98()) {
			throw new \LogicException();
		}

		return $this->option98;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option99
	 */
	public function hasOption99(): bool
	{
		return $this->option99 !== null;
	}

	public function option99(): string
	{
		if (!$this->hasOption99()) {
			throw new \LogicException();
		}

		return $this->option99;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option100
	 */
	public function hasOption100(): bool
	{
		return $this->option100 !== null;
	}

	public function option100(): string
	{
		if (!$this->hasOption100()) {
			throw new \LogicException();
		}

		return $this->option100;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option101
	 */
	public function hasOption101(): bool
	{
		return $this->option101 !== null;
	}

	public function option101(): string
	{
		if (!$this->hasOption101()) {
			throw new \LogicException();
		}

		return $this->option101;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option102
	 */
	public function hasOption102(): bool
	{
		return $this->option102 !== null;
	}

	public function option102(): string
	{
		if (!$this->hasOption102()) {
			throw new \LogicException();
		}

		return $this->option102;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option103
	 */
	public function hasOption103(): bool
	{
		return $this->option103 !== null;
	}

	public function option103(): string
	{
		if (!$this->hasOption103()) {
			throw new \LogicException();
		}

		return $this->option103;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option104
	 */
	public function hasOption104(): bool
	{
		return $this->option104 !== null;
	}

	public function option104(): string
	{
		if (!$this->hasOption104()) {
			throw new \LogicException();
		}

		return $this->option104;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option105
	 */
	public function hasOption105(): bool
	{
		return $this->option105 !== null;
	}

	public function option105(): string
	{
		if (!$this->hasOption105()) {
			throw new \LogicException();
		}

		return $this->option105;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option106
	 */
	public function hasOption106(): bool
	{
		return $this->option106 !== null;
	}

	public function option106(): string
	{
		if (!$this->hasOption106()) {
			throw new \LogicException();
		}

		return $this->option106;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option107
	 */
	public function hasOption107(): bool
	{
		return $this->option107 !== null;
	}

	public function option107(): string
	{
		if (!$this->hasOption107()) {
			throw new \LogicException();
		}

		return $this->option107;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option108
	 */
	public function hasOption108(): bool
	{
		return $this->option108 !== null;
	}

	public function option108(): string
	{
		if (!$this->hasOption108()) {
			throw new \LogicException();
		}

		return $this->option108;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option109
	 */
	public function hasOption109(): bool
	{
		return $this->option109 !== null;
	}

	public function option109(): string
	{
		if (!$this->hasOption109()) {
			throw new \LogicException();
		}

		return $this->option109;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option110
	 */
	public function hasOption110(): bool
	{
		return $this->option110 !== null;
	}

	public function option110(): string
	{
		if (!$this->hasOption110()) {
			throw new \LogicException();
		}

		return $this->option110;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option111
	 */
	public function hasOption111(): bool
	{
		return $this->option111 !== null;
	}

	public function option111(): string
	{
		if (!$this->hasOption111()) {
			throw new \LogicException();
		}

		return $this->option111;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option112
	 */
	public function hasOption112(): bool
	{
		return $this->option112 !== null;
	}

	public function option112(): string
	{
		if (!$this->hasOption112()) {
			throw new \LogicException();
		}

		return $this->option112;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option113
	 */
	public function hasOption113(): bool
	{
		return $this->option113 !== null;
	}

	public function option113(): string
	{
		if (!$this->hasOption113()) {
			throw new \LogicException();
		}

		return $this->option113;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option114
	 */
	public function hasOption114(): bool
	{
		return $this->option114 !== null;
	}

	public function option114(): string
	{
		if (!$this->hasOption114()) {
			throw new \LogicException();
		}

		return $this->option114;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option115
	 */
	public function hasOption115(): bool
	{
		return $this->option115 !== null;
	}

	public function option115(): string
	{
		if (!$this->hasOption115()) {
			throw new \LogicException();
		}

		return $this->option115;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option116
	 */
	public function hasOption116(): bool
	{
		return $this->option116 !== null;
	}

	public function option116(): string
	{
		if (!$this->hasOption116()) {
			throw new \LogicException();
		}

		return $this->option116;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option117
	 */
	public function hasOption117(): bool
	{
		return $this->option117 !== null;
	}

	public function option117(): string
	{
		if (!$this->hasOption117()) {
			throw new \LogicException();
		}

		return $this->option117;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option118
	 */
	public function hasOption118(): bool
	{
		return $this->option118 !== null;
	}

	public function option118(): string
	{
		if (!$this->hasOption118()) {
			throw new \LogicException();
		}

		return $this->option118;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option119
	 */
	public function hasOption119(): bool
	{
		return $this->option119 !== null;
	}

	public function option119(): string
	{
		if (!$this->hasOption119()) {
			throw new \LogicException();
		}

		return $this->option119;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option120
	 */
	public function hasOption120(): bool
	{
		return $this->option120 !== null;
	}

	public function option120(): string
	{
		if (!$this->hasOption120()) {
			throw new \LogicException();
		}

		return $this->option120;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option121
	 */
	public function hasOption121(): bool
	{
		return $this->option121 !== null;
	}

	public function option121(): string
	{
		if (!$this->hasOption121()) {
			throw new \LogicException();
		}

		return $this->option121;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option122
	 */
	public function hasOption122(): bool
	{
		return $this->option122 !== null;
	}

	public function option122(): string
	{
		if (!$this->hasOption122()) {
			throw new \LogicException();
		}

		return $this->option122;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option123
	 */
	public function hasOption123(): bool
	{
		return $this->option123 !== null;
	}

	public function option123(): string
	{
		if (!$this->hasOption123()) {
			throw new \LogicException();
		}

		return $this->option123;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option124
	 */
	public function hasOption124(): bool
	{
		return $this->option124 !== null;
	}

	public function option124(): string
	{
		if (!$this->hasOption124()) {
			throw new \LogicException();
		}

		return $this->option124;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option125
	 */
	public function hasOption125(): bool
	{
		return $this->option125 !== null;
	}

	public function option125(): string
	{
		if (!$this->hasOption125()) {
			throw new \LogicException();
		}

		return $this->option125;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option126
	 */
	public function hasOption126(): bool
	{
		return $this->option126 !== null;
	}

	public function option126(): string
	{
		if (!$this->hasOption126()) {
			throw new \LogicException();
		}

		return $this->option126;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option127
	 */
	public function hasOption127(): bool
	{
		return $this->option127 !== null;
	}

	public function option127(): string
	{
		if (!$this->hasOption127()) {
			throw new \LogicException();
		}

		return $this->option127;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option128
	 */
	public function hasOption128(): bool
	{
		return $this->option128 !== null;
	}

	public function option128(): string
	{
		if (!$this->hasOption128()) {
			throw new \LogicException();
		}

		return $this->option128;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option129
	 */
	public function hasOption129(): bool
	{
		return $this->option129 !== null;
	}

	public function option129(): string
	{
		if (!$this->hasOption129()) {
			throw new \LogicException();
		}

		return $this->option129;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option130
	 */
	public function hasOption130(): bool
	{
		return $this->option130 !== null;
	}

	public function option130(): string
	{
		if (!$this->hasOption130()) {
			throw new \LogicException();
		}

		return $this->option130;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option131
	 */
	public function hasOption131(): bool
	{
		return $this->option131 !== null;
	}

	public function option131(): string
	{
		if (!$this->hasOption131()) {
			throw new \LogicException();
		}

		return $this->option131;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option132
	 */
	public function hasOption132(): bool
	{
		return $this->option132 !== null;
	}

	public function option132(): string
	{
		if (!$this->hasOption132()) {
			throw new \LogicException();
		}

		return $this->option132;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option133
	 */
	public function hasOption133(): bool
	{
		return $this->option133 !== null;
	}

	public function option133(): string
	{
		if (!$this->hasOption133()) {
			throw new \LogicException();
		}

		return $this->option133;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option134
	 */
	public function hasOption134(): bool
	{
		return $this->option134 !== null;
	}

	public function option134(): string
	{
		if (!$this->hasOption134()) {
			throw new \LogicException();
		}

		return $this->option134;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option135
	 */
	public function hasOption135(): bool
	{
		return $this->option135 !== null;
	}

	public function option135(): string
	{
		if (!$this->hasOption135()) {
			throw new \LogicException();
		}

		return $this->option135;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option136
	 */
	public function hasOption136(): bool
	{
		return $this->option136 !== null;
	}

	public function option136(): string
	{
		if (!$this->hasOption136()) {
			throw new \LogicException();
		}

		return $this->option136;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option137
	 */
	public function hasOption137(): bool
	{
		return $this->option137 !== null;
	}

	public function option137(): string
	{
		if (!$this->hasOption137()) {
			throw new \LogicException();
		}

		return $this->option137;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option138
	 */
	public function hasOption138(): bool
	{
		return $this->option138 !== null;
	}

	public function option138(): string
	{
		if (!$this->hasOption138()) {
			throw new \LogicException();
		}

		return $this->option138;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option139
	 */
	public function hasOption139(): bool
	{
		return $this->option139 !== null;
	}

	public function option139(): string
	{
		if (!$this->hasOption139()) {
			throw new \LogicException();
		}

		return $this->option139;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option140
	 */
	public function hasOption140(): bool
	{
		return $this->option140 !== null;
	}

	public function option140(): string
	{
		if (!$this->hasOption140()) {
			throw new \LogicException();
		}

		return $this->option140;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option141
	 */
	public function hasOption141(): bool
	{
		return $this->option141 !== null;
	}

	public function option141(): string
	{
		if (!$this->hasOption141()) {
			throw new \LogicException();
		}

		return $this->option141;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option142
	 */
	public function hasOption142(): bool
	{
		return $this->option142 !== null;
	}

	public function option142(): string
	{
		if (!$this->hasOption142()) {
			throw new \LogicException();
		}

		return $this->option142;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option143
	 */
	public function hasOption143(): bool
	{
		return $this->option143 !== null;
	}

	public function option143(): string
	{
		if (!$this->hasOption143()) {
			throw new \LogicException();
		}

		return $this->option143;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option144
	 */
	public function hasOption144(): bool
	{
		return $this->option144 !== null;
	}

	public function option144(): string
	{
		if (!$this->hasOption144()) {
			throw new \LogicException();
		}

		return $this->option144;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option145
	 */
	public function hasOption145(): bool
	{
		return $this->option145 !== null;
	}

	public function option145(): string
	{
		if (!$this->hasOption145()) {
			throw new \LogicException();
		}

		return $this->option145;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option146
	 */
	public function hasOption146(): bool
	{
		return $this->option146 !== null;
	}

	public function option146(): string
	{
		if (!$this->hasOption146()) {
			throw new \LogicException();
		}

		return $this->option146;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option147
	 */
	public function hasOption147(): bool
	{
		return $this->option147 !== null;
	}

	public function option147(): string
	{
		if (!$this->hasOption147()) {
			throw new \LogicException();
		}

		return $this->option147;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option148
	 */
	public function hasOption148(): bool
	{
		return $this->option148 !== null;
	}

	public function option148(): string
	{
		if (!$this->hasOption148()) {
			throw new \LogicException();
		}

		return $this->option148;
	}

	/**
	 * @phpstan-assert-if-true !null $this->option149
	 */
	public function hasOption149(): bool
	{
		return $this->option149 !== null;
	}

	public function option149(): string
	{
		if (!$this->hasOption149()) {
			throw new \LogicException();
		}

		return $this->option149;
	}

}
