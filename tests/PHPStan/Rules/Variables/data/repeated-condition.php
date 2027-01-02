<?php // lint >= 8.0

namespace RepeatedCondition;

class Foo
{

	public const NAME = 'banana';

	/** @param array<mixed> $a */
	public function offset(array $a): void
	{
		if ($a['k'] == 'banana') {
			$x = 1;
		}
		if ($a['k'] == 'banana') {
			echo $x;
		}
		if ('banana' == $a['k']) {
			echo $x;
		}
		if ($a['k'] != 'banana') {
			echo $x;
		} else {
			echo $x;
		}
	}

	public function looseComparison(string $s, mixed $m, ?string $n, float $f): void
	{
		if ($s == 'banana') {
			$x = 1;
		}
		if ($s == 'banana') {
			echo $x;
		}
		if ($m == 'banana') {
			$y = 1;
		}
		if ($m == 'banana') {
			echo $y;
		}
		if ($n == 'banana') {
			$z = 1;
		}
		if ($n == 'banana') {
			echo $z;
		}
		if ($f != 5) {
			$w = 1;
		}
		if ($f != 5) {
			echo $w;
		}
	}

	public function constant(string $s): void
	{
		if ($s == self::NAME) {
			$x = 1;
		}
		if ($s == self::NAME) {
			echo $x;
		}
		if ($s == PHP_EOL) {
			$y = 1;
		}
		if ($s == PHP_EOL) {
			echo $y;
		}
	}

	public function superglobal(): void
	{
		if ($_GET['k'] > 5) {
			$x = 1;
		}
		if ($_GET['k'] > 5) {
			echo $x;
		}
	}

	/** @param array<mixed> $a */
	public function functionCall(array $a, string $s): void
	{
		if (in_array('x', $a, true)) {
			$x = 1;
		}
		if (in_array('x', $a, true)) {
			echo $x;
		}
		if (array_is_list($a)) {
			$y = 1;
		}
		if (array_is_list($a)) {
			echo $y;
		}
		if (array_key_exists($s, $a)) {
			$z = 1;
		}
		if (array_key_exists($s, $a)) {
			echo $z;
		}
	}

	/** @param array<mixed> $a */
	public function offsetAssignedInBetween(array $a, mixed $m): void
	{
		if ($a['k'] == 'banana') {
			$x = 1;
		}
		$a['k'] = $m;
		if ($a['k'] == 'banana') {
			echo $x;
		}
	}

	public function variableAssignedInBetween(string $s, string $t): void
	{
		if ($s == 'banana') {
			$x = 1;
		}
		$s = $t;
		if ($s == 'banana') {
			echo $x;
		}
	}

	/** @param array<mixed> $a */
	public function argumentAssignedInBetween(array $a, mixed $m): void
	{
		if (in_array('x', $a, true)) {
			$x = 1;
		}
		$a[] = $m;
		if (in_array('x', $a, true)) {
			echo $x;
		}
	}

	public function impureOperand(string $s): void
	{
		if ($s == rand(0, 5)) {
			$x = 1;
		}
		if ($s == rand(0, 5)) {
			echo $x;
		}
	}

	public function maybeInteger(mixed $m, int|string $i): void
	{
		if ($m == 5) {
			$x = 1;
		}
		if ($m == 5) {
			echo $x;
		}
		if ($i > 5) {
			$y = 1;
		}
		if ($i > 5) {
			echo $y;
		}
	}

	public function numericString(string $s): void
	{
		if (is_numeric($s)) {
			$x = 1;
		}
		if (is_numeric($s)) {
			echo $x;
		}
	}

	public function eitherValueTwice(string $s): void
	{
		if ($s == 'a' || $s == 'b') {
			if ($s == 'a') {
				echo 1;
			}
			if ($s == 'b') {
				echo 2;
			}
		}
		if ($s == 'a' || $s == 'b') {
			if ($s == 'a') {
				$x = 1;
			} elseif ($s == 'b') {
				$x = 2;
			}
			echo $x;
		}
	}

	/** @param array<string> $strings */
	public function eitherValueInLoop(string $s, array $strings): void
	{
		foreach ($strings as $string) {
			if ($s == 'a') {
				echo $string;
			}
			if ($s == 'b') {
				$s = $string;
			}
		}
		if ($s == 'a' || $s == 'b') {
			if ($s == 'a') {
				$x = 1;
			} elseif ($s == 'b') {
				$x = 2;
			}
			echo $x;
		}
	}

}
