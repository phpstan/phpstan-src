<?php declare(strict_types = 1);

namespace Bug16031;

use function PHPStan\Testing\assertType;

function build(bool $flag): void
{
	if ($flag) {
		$list = [1, 2];
	} else {
		$list = ['a', 'b'];
	}
	foreach ($list as $v) {
		if ($flag) {
			assertType("1|2|'a'|'b'", $v);
			if (is_string($v)) {
				echo "string $v reached with flag=true\n";
			}
		}
		$flag = !$flag;
	}
}

function flip(bool &$flag): void
{
	$flag = !$flag;
}

function byReference(bool $flag): void
{
	if ($flag) {
		$list = [1, 2];
	} else {
		$list = ['a', 'b'];
	}
	foreach ($list as $v) {
		if ($flag) {
			assertType("1|2|'a'|'b'", $v);
		}
		flip($flag);
	}
}

function conditionNotWritten(bool $flag): void
{
	if ($flag) {
		$list = [1, 2];
	} else {
		$list = ['a', 'b'];
	}
	foreach ($list as $v) {
		if ($flag) {
			assertType('1|2', $v);
		}
	}
}
