<?php // lint >= 8.0

namespace RememberedCondition;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

class Foo
{

	/** @phpstan-impure */
	private function impure(): void
	{
	}

	/** @phpstan-impure */
	private function impureValue(): mixed
	{
		return rand(0, 1);
	}

	/** @param array<mixed> $a */
	public function sameQuestion(string $s, array $a): void
	{
		if ($s == 'banana') {
			assertType('true', $s == 'banana');
			assertType('true', 'banana' == $s);
			assertType('false', $s != 'banana');
		} else {
			assertType('false', $s == 'banana');
			assertType('true', $s != 'banana');
		}
		if ($s == '1') {
			assertType('bool', $s == '1.0');
		}
		if (is_numeric($s)) {
			assertType('true', is_numeric($s));
		}
		if (in_array('x', $a, true)) {
			assertType('true', in_array('x', $a, true));
			assertType('bool', in_array('y', $a, true));
		} else {
			assertType('false', in_array('x', $a, true));
		}
	}

	/** @param array<string, int> $a */
	public function changedArgument(string $s, string $t, array $a): void
	{
		if ($s == 'banana') {
			$s = $t;
			assertType('bool', $s == 'banana');
		}
		if (!array_key_exists($t, $a)) {
			$a[$t] = 1;
			assertType('bool', array_key_exists($t, $a));
		}
		while (!in_array(5, $a, true)) {
			$a[] = rand(0, 10);
			assertType('bool', in_array(5, $a, true));
		}
	}

	/**
	 * @param list<string> $a
	 * @param list<mixed> $b
	 */
	public function anotherValueEachTime(array $a, array $b, int $i): void
	{
		if (is_numeric(array_pop($a))) {
			assertType('bool', is_numeric(array_pop($a)));
		}
		if (is_numeric($b[$i++])) {
			assertType('bool', is_numeric($b[$i++]));
		}
		if (is_numeric($this->impureValue())) {
			assertType('bool', is_numeric($this->impureValue()));
		}
		if ($this->impureValue() == 'x') {
			assertType('bool', $this->impureValue() == 'x');
		}
	}

	public function superglobal(string $s): void
	{
		if ($_SESSION['user'] == $s) {
			assertType('true', $_SESSION['user'] == $s);
			$this->impure();
			assertType('bool', $_SESSION['user'] == $s);
		}
		if ('x' == $_SESSION['user']) {
			assertType('true', $_SESSION['user'] == 'x');
			$this->impure();
			assertType('bool', 'x' == $_SESSION['user']);
		}
		if (is_numeric($_SESSION['user'])) {
			assertType('true', is_numeric($_SESSION['user']));
			$this->impure();
			assertType('bool', is_numeric($_SESSION['user']));
		}
	}

	public function nestedSuperglobalOffset(): void
	{
		if ($_SESSION['user']['name'] === 'x') {
			assertType("'x'", $_SESSION['user']['name']);
			$this->impure();
			assertType('mixed', $_SESSION['user']['name']);
		}
	}

	public function notSuperglobal(string $_SESSIONS): void
	{
		if ($_SESSIONS == 'x') {
			$this->impure();
			assertType('true', $_SESSIONS == 'x');
		}
	}

	public function operandNarrowedAfterMerge(string $s): void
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
			assertType('bool', $s == 'b');
			if ($s !== 'a') {
				assertType('array{1}', array_filter([1], static fn (int $i) => $s == 'b'));
				assertType('true', $s == 'b');
				assertNativeType('true', $s == 'b');
				assertType("'yes'", $s == 'b' ? 'yes' : 'no');
			}
		}
	}

}
