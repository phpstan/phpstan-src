<?php // lint >= 8.0

declare(strict_types = 1);

namespace OffsetPickerWrittenByRead;

use function PHPStan\Testing\assertType;

class PickerWrittenByRead
{

	public function value(): int
	{
		return 1;
	}

	/**
	 * @param array{a: 1, b: 'x'} $values
	 * @param 'a'|'b' $key
	 */
	public function assignedKey(array $values, string $key): void
	{
		$value = $values[$key] . ($key = random_int(0, 1) === 0 ? 'a' : 'b');
		if ($key === 'a') {
			assertType("'1a'|'1b'|'xa'|'xb'", $value);
		}
	}

	/**
	 * @param array{a: 1, b: 'x'} $values
	 * @param 'a'|'b' $key
	 */
	public function maybeAssignedKey(array $values, string $key, bool $assign): void
	{
		$value = [$values[$key], $assign && ($key = random_int(0, 1) === 0 ? 'a' : 'b') === 'a'];
		if ($key === 'a') {
			assertType("array{1|'x', bool}", $value);
		}
	}

	/**
	 * @param array{a: 1, b: 'x'} $values
	 * @param 'a'|'b' $key
	 */
	public function keyPassedByReference(array $values, string $key): void
	{
		$value = [$values[$key], $this->otherKey($key)];
		if ($key === 'a') {
			assertType("array{1|'x', true}", $value);
		}
	}

	/**
	 * @param 'a'|'b' $key
	 * @param-out 'a'|'b' $key
	 * @return true
	 */
	private function otherKey(string &$key): bool
	{
		$key = $key === 'a' ? 'b' : 'a';

		return true;
	}

	/** @param array{kind: 'int', value: int}|array{kind: 'string', value: string} $entry */
	public function arrayPassedByReference(array $entry): void
	{
		$value = [$entry['value'], $this->otherEntry($entry)];
		if ($entry['kind'] === 'int') {
			assertType('array{int|string, true}', $value);
		}
	}

	/**
	 * @param array{kind: 'int', value: int}|array{kind: 'string', value: string} $entry
	 * @param-out array{kind: 'int', value: int}|array{kind: 'string', value: string} $entry
	 * @return true
	 */
	private function otherEntry(array &$entry): bool
	{
		$entry = $entry['kind'] === 'int' ? ['kind' => 'string', 'value' => 'x'] : ['kind' => 'int', 'value' => 1];

		return true;
	}

	public function assignedReceiver(self|StringValue $object): void
	{
		$value = $object->value(...[$object = random_int(0, 1) === 0 ? new self() : new StringValue()]);
		if ($object instanceof self) {
			assertType('int|string', $value);
		}
	}

	/**
	 * @param array{a: 1, b: 'x'} $values
	 * @param 'a'|'b' $key
	 */
	public function assignedInForeach(array $values, string $key): void
	{
		foreach ([$values[$key], $key = random_int(0, 1) === 0 ? 'a' : 'b'] as $value) {
			if ($key === 'a') {
				assertType("1|'a'|'b'|'x'", $value);
			}
		}
	}

	/**
	 * @param array{a: 1, b: 'x'} $values
	 * @param 'a'|'b' $key
	 */
	public function otherVariableAssigned(array $values, string $key): void
	{
		$value = [$values[$key], $other = 'b'];
		if ($key === 'a') {
			assertType("array{1, 'b'}", $value);
		}
	}

}

class StringValue
{

	public function value(): string
	{
		return 'x';
	}

}
