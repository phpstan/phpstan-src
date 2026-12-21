<?php declare(strict_types = 1);

/*
 * instructions: 8.757B
 * cycles: 10.92B
 * memory: 46.98MiB
 */

namespace BenchOffsetWriteBaseInSwitchLoop;

/**
 * A loop over command line options with a switch that assigns a variable per
 * option, appends to nullable lists, and writes to an offset of the loop
 * variable in one case and to an offset of an array in another. The remembered
 * containers of those offset writes are missing on the branches of the switch
 * that do not write them, and completing them made every merge of the branches
 * merge all the variables a second time.
 */
final class Builder
{

	/**
	 * @param list<array{0: string, 1: ?string}> $options
	 * @return list<mixed>
	 */
	public function fromOptions(array $options): array
	{
		$value0 = null;
		$value1 = null;
		$value2 = null;
		$value3 = null;
		$value4 = null;
		$value5 = null;
		$value6 = null;
		$value7 = null;
		$value8 = null;
		$value9 = null;
		$value10 = null;
		$value11 = null;
		$value12 = null;
		$value13 = null;
		$value14 = null;
		$value15 = null;
		$value16 = null;
		$value17 = null;
		$value18 = null;
		$value19 = null;
		$value20 = null;
		$value21 = null;
		$value22 = null;
		$value23 = null;
		$value24 = null;
		$value25 = null;
		$value26 = null;
		$value27 = null;
		$value28 = null;
		$value29 = null;
		$value30 = null;
		$value31 = null;
		$value32 = null;
		$value33 = null;
		$value34 = null;
		$value35 = null;
		$value36 = null;
		$value37 = null;
		$value38 = null;
		$value39 = null;
		$value40 = null;
		$value41 = null;
		$value42 = null;
		$value43 = null;
		$value44 = null;
		$value45 = null;
		$value46 = null;
		$value47 = null;
		$value48 = null;
		$value49 = null;
		$value50 = null;
		$value51 = null;
		$value52 = null;
		$value53 = null;
		$value54 = null;
		$value55 = null;
		$value56 = null;
		$value57 = null;
		$value58 = null;
		$value59 = null;
		$value60 = null;
		$value61 = null;
		$value62 = null;
		$value63 = null;
		$value64 = null;
		$value65 = null;
		$value66 = null;
		$value67 = null;
		$value68 = null;
		$value69 = null;
		$value70 = null;
		$value71 = null;
		$value72 = null;
		$value73 = null;
		$value74 = null;
		$value75 = null;
		$value76 = null;
		$value77 = null;
		$value78 = null;
		$value79 = null;
		$value80 = null;
		$value81 = null;
		$value82 = null;
		$value83 = null;
		$value84 = null;
		$value85 = null;
		$value86 = null;
		$value87 = null;
		$value88 = null;
		$value89 = null;
		$value90 = null;
		$value91 = null;
		$value92 = null;
		$value93 = null;
		$value94 = null;
		$value95 = null;
		$value96 = null;
		$value97 = null;
		$value98 = null;
		$value99 = null;
		$value100 = null;
		$value101 = null;
		$value102 = null;
		$value103 = null;
		$value104 = null;
		$value105 = null;
		$value106 = null;
		$value107 = null;
		$value108 = null;
		$value109 = null;
		$value110 = null;
		$value111 = null;
		$value112 = null;
		$value113 = null;
		$value114 = null;
		$value115 = null;
		$value116 = null;
		$value117 = null;
		$value118 = null;
		$value119 = null;
		$list0 = null;
		$list1 = null;
		$list2 = null;
		$list3 = null;
		$list4 = null;
		$list5 = null;
		$list6 = null;
		$list7 = null;
		$list8 = null;
		$list9 = null;
		$list10 = null;
		$list11 = null;
		$list12 = null;
		$list13 = null;
		$list14 = null;
		$list15 = null;
		$iniSettings = [];

		foreach ($options as $option) {
			switch ($option[0]) {
				case '--option-0':
					if ($option[1] === null) {
						$option[1] = 'php://stdout';
					}

					$value0 = $option[1];

					break;

				case '--option-1':
					$value1 = true;

					break;

				case '--option-2':
					$value2 = $option[1];

					break;

				case '--option-3':
					$value3 = $option[1];

					break;

				case '--option-4':
					$value4 = true;

					break;

				case '--option-5':
					$value5 = $option[1];

					break;

				case '--option-6':
					$value6 = $option[1];

					break;

				case '--option-7':
					$value7 = true;

					break;

				case '--option-8':
					$value8 = $option[1];

					break;

				case '--option-9':
					$value9 = $option[1];

					break;

				case '--option-10':
					$value10 = true;

					break;

				case '--option-11':
					$value11 = $option[1];

					break;

				case '--option-12':
					$value12 = $option[1];

					break;

				case '--option-13':
					$value13 = true;

					break;

				case '--option-14':
					$value14 = $option[1];

					break;

				case '--option-15':
					$value15 = $option[1];

					break;

				case '--option-16':
					$value16 = true;

					break;

				case '--option-17':
					$value17 = $option[1];

					break;

				case '--option-18':
					$value18 = $option[1];

					break;

				case '--option-19':
					$value19 = true;

					break;

				case '--option-20':
					$value20 = $option[1];

					break;

				case '--option-21':
					$value21 = $option[1];

					break;

				case '--option-22':
					$value22 = true;

					break;

				case '--option-23':
					$value23 = $option[1];

					break;

				case '--option-24':
					$value24 = $option[1];

					break;

				case '--option-25':
					$value25 = true;

					break;

				case '--option-26':
					$value26 = $option[1];

					break;

				case '--option-27':
					$value27 = $option[1];

					break;

				case '--option-28':
					$value28 = true;

					break;

				case '--option-29':
					$value29 = $option[1];

					break;

				case '--option-30':
					$value30 = $option[1];

					break;

				case '--option-31':
					$value31 = true;

					break;

				case '--option-32':
					$value32 = $option[1];

					break;

				case '--option-33':
					$value33 = $option[1];

					break;

				case '--option-34':
					$value34 = true;

					break;

				case '--option-35':
					$value35 = $option[1];

					break;

				case '--option-36':
					$value36 = $option[1];

					break;

				case '--option-37':
					$value37 = true;

					break;

				case '--option-38':
					$value38 = $option[1];

					break;

				case '--option-39':
					$value39 = $option[1];

					break;

				case '--option-40':
					$value40 = true;

					break;

				case '--option-41':
					$value41 = $option[1];

					break;

				case '--option-42':
					$value42 = $option[1];

					break;

				case '--option-43':
					$value43 = true;

					break;

				case '--option-44':
					$value44 = $option[1];

					break;

				case '--option-45':
					$value45 = $option[1];

					break;

				case '--option-46':
					$value46 = true;

					break;

				case '--option-47':
					$value47 = $option[1];

					break;

				case '--option-48':
					$value48 = $option[1];

					break;

				case '--option-49':
					$value49 = true;

					break;

				case '--option-50':
					$value50 = $option[1];

					break;

				case '--option-51':
					$value51 = $option[1];

					break;

				case '--option-52':
					$value52 = true;

					break;

				case '--option-53':
					$value53 = $option[1];

					break;

				case '--option-54':
					$value54 = $option[1];

					break;

				case '--option-55':
					$value55 = true;

					break;

				case '--option-56':
					$value56 = $option[1];

					break;

				case '--option-57':
					$value57 = $option[1];

					break;

				case '--option-58':
					$value58 = true;

					break;

				case '--option-59':
					$value59 = $option[1];

					break;

				case '--option-60':
					$value60 = $option[1];

					break;

				case '--option-61':
					$value61 = true;

					break;

				case '--option-62':
					$value62 = $option[1];

					break;

				case '--option-63':
					$value63 = $option[1];

					break;

				case '--option-64':
					$value64 = true;

					break;

				case '--option-65':
					$value65 = $option[1];

					break;

				case '--option-66':
					$value66 = $option[1];

					break;

				case '--option-67':
					$value67 = true;

					break;

				case '--option-68':
					$value68 = $option[1];

					break;

				case '--option-69':
					$value69 = $option[1];

					break;

				case '--option-70':
					$value70 = true;

					break;

				case '--option-71':
					$value71 = $option[1];

					break;

				case '--option-72':
					$value72 = $option[1];

					break;

				case '--option-73':
					$value73 = true;

					break;

				case '--option-74':
					$value74 = $option[1];

					break;

				case '--option-75':
					$value75 = $option[1];

					break;

				case '--option-76':
					$value76 = true;

					break;

				case '--option-77':
					$value77 = $option[1];

					break;

				case '--option-78':
					$value78 = $option[1];

					break;

				case '--option-79':
					$value79 = true;

					break;

				case '--option-80':
					$value80 = $option[1];

					break;

				case '--option-81':
					$value81 = $option[1];

					break;

				case '--option-82':
					$value82 = true;

					break;

				case '--option-83':
					$value83 = $option[1];

					break;

				case '--option-84':
					$value84 = $option[1];

					break;

				case '--option-85':
					$value85 = true;

					break;

				case '--option-86':
					$value86 = $option[1];

					break;

				case '--option-87':
					$value87 = $option[1];

					break;

				case '--option-88':
					$value88 = true;

					break;

				case '--option-89':
					$value89 = $option[1];

					break;

				case '--option-90':
					$value90 = $option[1];

					break;

				case '--option-91':
					$value91 = true;

					break;

				case '--option-92':
					$value92 = $option[1];

					break;

				case '--option-93':
					$value93 = $option[1];

					break;

				case '--option-94':
					$value94 = true;

					break;

				case '--option-95':
					$value95 = $option[1];

					break;

				case '--option-96':
					$value96 = $option[1];

					break;

				case '--option-97':
					$value97 = true;

					break;

				case '--option-98':
					$value98 = $option[1];

					break;

				case '--option-99':
					$value99 = $option[1];

					break;

				case '--option-100':
					$value100 = true;

					break;

				case '--option-101':
					$value101 = $option[1];

					break;

				case '--option-102':
					$value102 = $option[1];

					break;

				case '--option-103':
					$value103 = true;

					break;

				case '--option-104':
					$value104 = $option[1];

					break;

				case '--option-105':
					$value105 = $option[1];

					break;

				case '--option-106':
					$value106 = true;

					break;

				case '--option-107':
					$value107 = $option[1];

					break;

				case '--option-108':
					$value108 = $option[1];

					break;

				case '--option-109':
					$value109 = true;

					break;

				case '--option-110':
					$value110 = $option[1];

					break;

				case '--option-111':
					$value111 = $option[1];

					break;

				case '--option-112':
					$value112 = true;

					break;

				case '--option-113':
					$value113 = $option[1];

					break;

				case '--option-114':
					$value114 = $option[1];

					break;

				case '--option-115':
					$value115 = true;

					break;

				case '--option-116':
					$value116 = $option[1];

					break;

				case '--option-117':
					$value117 = $option[1];

					break;

				case '--option-118':
					$value118 = true;

					break;

				case '--option-119':
					$value119 = $option[1];

					break;

				case '--list-0':
					if ($list0 === null) {
						$list0 = [];
					}

					$list0[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-1':
					if ($list1 === null) {
						$list1 = [];
					}

					$list1[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-2':
					if ($list2 === null) {
						$list2 = [];
					}

					$list2[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-3':
					if ($list3 === null) {
						$list3 = [];
					}

					$list3[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-4':
					if ($list4 === null) {
						$list4 = [];
					}

					$list4[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-5':
					if ($list5 === null) {
						$list5 = [];
					}

					$list5[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-6':
					if ($list6 === null) {
						$list6 = [];
					}

					$list6[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-7':
					if ($list7 === null) {
						$list7 = [];
					}

					$list7[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-8':
					if ($list8 === null) {
						$list8 = [];
					}

					$list8[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-9':
					if ($list9 === null) {
						$list9 = [];
					}

					$list9[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-10':
					if ($list10 === null) {
						$list10 = [];
					}

					$list10[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-11':
					if ($list11 === null) {
						$list11 = [];
					}

					$list11[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-12':
					if ($list12 === null) {
						$list12 = [];
					}

					$list12[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-13':
					if ($list13 === null) {
						$list13 = [];
					}

					$list13[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-14':
					if ($list14 === null) {
						$list14 = [];
					}

					$list14[] = $this->requireNonEmptyValue($option[1]);

					break;

				case '--list-15':
					if ($list15 === null) {
						$list15 = [];
					}

					$list15[] = $this->requireNonEmptyValue($option[1]);

					break;

				case 'd':
					$tmp = explode('=', (string) $option[1]);

					if (isset($tmp[1])) {
						$iniSettings[$tmp[0]] = $tmp[1];
					} else {
						$iniSettings[$tmp[0]] = '1';
					}

					break;
			}
		}

		return [$value0, $value1, $value2, $value3, $value4, $value5, $value6, $value7, $value8, $value9, $value10, $value11, $value12, $value13, $value14, $value15, $value16, $value17, $value18, $value19, $value20, $value21, $value22, $value23, $value24, $value25, $value26, $value27, $value28, $value29, $value30, $value31, $value32, $value33, $value34, $value35, $value36, $value37, $value38, $value39, $value40, $value41, $value42, $value43, $value44, $value45, $value46, $value47, $value48, $value49, $value50, $value51, $value52, $value53, $value54, $value55, $value56, $value57, $value58, $value59, $value60, $value61, $value62, $value63, $value64, $value65, $value66, $value67, $value68, $value69, $value70, $value71, $value72, $value73, $value74, $value75, $value76, $value77, $value78, $value79, $value80, $value81, $value82, $value83, $value84, $value85, $value86, $value87, $value88, $value89, $value90, $value91, $value92, $value93, $value94, $value95, $value96, $value97, $value98, $value99, $value100, $value101, $value102, $value103, $value104, $value105, $value106, $value107, $value108, $value109, $value110, $value111, $value112, $value113, $value114, $value115, $value116, $value117, $value118, $value119, $list0, $list1, $list2, $list3, $list4, $list5, $list6, $list7, $list8, $list9, $list10, $list11, $list12, $list13, $list14, $list15, $iniSettings];
	}

	/**
	 * @return non-empty-string
	 */
	private function requireNonEmptyValue(?string $value): string
	{
		if ($value === null || $value === '') {
			throw new \InvalidArgumentException();
		}

		return $value;
	}

}
