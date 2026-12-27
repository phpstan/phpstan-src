<?php // lint >= 8.0

declare(strict_types = 1);

namespace MissingOffsetComparedWithNull;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @var array<string, string> */
	public array $strings = [];

	/** @param array<string, string> $a */
	public function generalArray(array $a): void
	{
		if ($a['x'] === null) {
			echo 'missing';
		}
		assertType('array<string, string>', $a);
		if (null !== $a['x']) {
			assertType('array<string, string>', $a);
		}
		assertType('array<string, string>', $a);
	}

	/** @param list<int> $list */
	public function listOffset(array $list): void
	{
		if ($list[0] === null) {
			echo 'missing';
		}
		assertType('list<int>', $list);
	}

	/** @param array{foo: int, bar?: int} $a */
	public function optionalKey(array $a): void
	{
		if ($a['bar'] === null) {
			echo 'missing';
		}
		assertType('array{foo: int, bar?: int}', $a);
	}

	/** @param array{foo: int}|array{bar: string} $a */
	public function unionOfShapes(array $a): void
	{
		if ($a['foo'] === null) {
			echo 'missing';
		}
		assertType('array{bar: string}|array{foo: int}', $a);
	}

	/** @param array<string, array<string, string>> $a */
	public function nestedOffset(array $a): void
	{
		if ($a['x']['y'] === null) {
			echo 'missing';
		}
		assertType('array<string, array<string, string>>', $a);
	}

	/** @param array{x?: array{y: int}} $a */
	public function existingOffsetInMissingOne(array $a): void
	{
		if ($a['x']['y'] === null) {
			echo 'missing';
		}
		assertType('array{x?: array{y: int}}', $a);
	}

	/** @param array{y: int}|null $a */
	public function nullableArray(?array $a): void
	{
		if ($a['y'] === null) {
			echo 'missing';
		}
		assertType('array{y: int}|null', $a);
	}

	public function property(): void
	{
		if ($this->strings['x'] === null) {
			echo 'missing';
		}
		assertType('array<string, string>', $this->strings);
	}

	/** @param array<string, string> $a */
	public function assignedInCondition(array $a): void
	{
		if (($v = $w = $a['x']) === null) {
			echo 'missing';
		}
		assertType('array<string, string>', $a);
		assertType('string', $v);
	}

	/** @param array<string, string> $a */
	public function matchTrue(array $a): void
	{
		echo match (true) {
			$a['x'] === null => 'missing',
			default => 'exists',
		};
		assertType('array<string, string>', $a);
	}

	/** @param array<string, string> $a */
	public function writtenInBranch(array $a): void
	{
		if ($a['x'] === null) {
			$a['x'] = 'default';
		}
		assertType('array<string, string>', $a);
	}

	/** @param list<int> $list */
	public function coalesceProvesTheOffset(array $list): void
	{
		if (($list[0] ?? null) === null) {
			assertType('list<int>', $list);
		} else {
			assertType('non-empty-list<int>&hasOffsetValue(0, int)', $list);
		}
		assertType('list<int>', $list);
	}

	public function emptyArray(): void
	{
		$a = [];
		if ($a['x'] === null) {
			assertType('array{}', $a);
		}
		assertType('array{}', $a);
		if (!$a['x']) {
			assertType('array{}', $a);
		}
		assertType('array{}', $a);
	}

	/** @param array{foo: int} $a */
	public function keyThatDoesNotExist(array $a): void
	{
		if ($a['bar'] === null) {
			assertType('array{foo: int}', $a);
		}
		assertType('array{foo: int}', $a);
	}

	/** @param list<string> $keys */
	public function writtenLaterInLoop(array $keys): void
	{
		$a = [];
		foreach ($keys as $key) {
			if ($a['x'] === null) {
				echo 'missing';
			}
			assertType('array{}|array{x: string}', $a);
			$a['x'] = $key;
		}
		assertType('array{}|array{x: string}', $a);
	}

	/** @param array<string, string|null> $a */
	public function nullableValue(array $a): void
	{
		if ($a['x'] !== null) {
			assertType("non-empty-array<string, string|null>&hasOffsetValue('x', string)", $a);
		}
	}

}
