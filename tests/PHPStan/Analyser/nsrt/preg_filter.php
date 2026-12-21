<?php

namespace PregFilter;


use function PHPStan\Testing\assertType;

class Foo {
	function doFoo() {
		$subject = array('1', 'a', '2', 'b', '3', 'A', 'B', '4');
		$pattern = array('/\d/', '/[a-z]/', '/[1a]/');
		$replace = array('A:$0', 'B:$0', 'C:$0');

		assertType('array<0|1|2|3|4|5|6|7, string>', preg_filter($pattern, $replace, $subject));
	}

	function doFoo1() {
		$subject = array('1', 'a', '2', 'b', '3', 'A', 'B', '4');
		assertType('array<0|1|2|3|4|5|6|7, string>', preg_filter('/\d/', '$0', $subject));

		$subject = 'hallo';
		assertType('string|null', preg_filter('/\d/', '$0', $subject));
	}

	function doFoo2() {
		$subject = 123;
		assertType('string|null', preg_filter('/\d/', '$0', $subject));

		$subject = 123.123;
		assertType('string|null', preg_filter('/\d/', '$0', $subject));
	}

	public function dooFoo3(string $pattern, string $replace) {
		assertType('array<string>|string|null', preg_filter($pattern, $replace));
		assertType('array<string>|string|null', preg_filter($pattern));
		assertType('array<string>|string|null', preg_filter());
	}

	function bug664() {
		assertType('string|null', preg_filter(['#foo#'], ['bar'], 'subject'));

		assertType('array<0, string>', preg_filter(['#foo#'], ['bar'], ['subject']));
	}

	/**
	 * @param list<string> $list
	 * @param array<string, string> $byName
	 */
	function keepsTheKeysOfTheSubject(array $list, array $byName) {
		assertType("array<'a'|'b', string>", preg_filter('/\d/', 'x', ['a' => '1', 'b' => 'c']));
		assertType('array<int<0, max>, string>', preg_filter('/\d/', 'x', $list));
		assertType('array<string, string>', preg_filter('/\d/', 'x', $byName));
	}
}
