<?php // lint >= 8.0

declare(strict_types = 1);

namespace NullableOffsetOfCall;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @return array{data: array{name: string}|null, x: int} */
	public function row(int $id = 1): array
	{
		return ['data' => null, 'x' => $id];
	}

	/** @return array{data: array{name: string}}|array{data: null} */
	public static function result(): array
	{
		return ['data' => null];
	}

	/** @return array{a: array{b: array{c: string}|null}|null}|null */
	public function nested(): ?array
	{
		return null;
	}

	/** @return list<array{name: string}|null> */
	public function rows(): array
	{
		return [];
	}

	/** @return 'x' */
	public function key(): string
	{
		return 'x';
	}

	public function coalesce(): void
	{
		$name = $this->row()['data']['name'] ?? null;
		assertType('string|null', $name);
		assertType('array{data: array{name: string}|null, x: int}', $this->row());

		$name = $this->row(2)['data']['name'] ?? null;
		assertType('string|null', $name);
		assertType('array{data: array{name: string}|null, x: int}', $this->row(2));

		$name = self::result()['data']['name'] ?? null;
		assertType('string|null', $name);
		assertType('array{data: array{name: string}}|array{data: null}', self::result());

		$data = $this->row(3)['data']['name'] ?? $this->row(3)['data'] ?? 5;
		assertType('5|array{name: string}|string', $data);
	}

	public function issetAndEmpty(): void
	{
		if (isset($this->row()['data']['name'])) {
			assertType('array{data: array{name: string}, x: int}', $this->row());
		} else {
			assertType('array{data: array{name: string}|null, x: int}', $this->row());
		}
		assertType('array{data: array{name: string}|null, x: int}', $this->row());

		if (empty($this->row(2)['data']['name'])) {
			assertType('array{data: array{name: string}|null, x: int}', $this->row(2));
		} else {
			assertType('array{data: array{name: non-falsy-string}, x: int}', $this->row(2));
		}
		assertType('array{data: array{name: string}|null, x: int}', $this->row(2));
	}

	public function nestedOffsets(): void
	{
		$c = $this->nested()['a']['b']['c'] ?? null;
		assertType('string|null', $c);
		assertType('array{a: array{b: array{c: string}|null}|null}|null', $this->nested());
	}

	public function offsetMightNotExist(): void
	{
		$name = $this->rows()[0]['name'] ?? null;
		assertType('string|null', $name);
		assertType('list<array{name: string}|null>', $this->rows());
	}

	/** @param array{x: array{name: string}|null}|null $row */
	public function callInOffset(?array $row): void
	{
		$name = $row[$this->key()]['name'] ?? null;
		assertType('string|null', $name);
		assertType('array{x: array{name: string}|null}|null', $row);
	}

}
