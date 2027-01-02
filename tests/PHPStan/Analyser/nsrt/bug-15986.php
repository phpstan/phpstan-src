<?php

namespace Bug15986Nsrt;

use function array_map;
use function is_array;
use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Row array{a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: int, j: int, k: int, l: int, m: int, n: int, o: int, p: int}
 * @phpstan-type Rows array{a: Row, b: Row, c: Row, d: Row, e: Row, f: Row, g: Row, h: Row, i: Row}
 * @phpstan-type Section array{name: string, rows: Rows, otherRows: Rows}
 */
class Foo
{

	/** @param array{section: Section} $config */
	public function onlyKey(array $config): void
	{
		assertType('string', $config['section']['name']);
		assertType('int', $config['section']['rows']['a']['a']);

		foreach ($config as $section) {
			assertType('string', $section['name']);
		}
	}

	/** @param array{section?: Section} $config */
	public function onlyOptionalKey(array $config): void
	{
		if (!isset($config['section'])) {
			return;
		}

		assertType('string', $config['section']['name']);
	}

	/** @param array{0: Section, name: string} $config */
	public function oneMatchingKey(array $config, int $key): void
	{
		assertType('string', $config[$key]['name']);
	}

	/** @param array{prod: Section, dev: Section, test?: Section} $config */
	public function equalValues(array $config, string $key): void
	{
		assertType('string', $config[$key]['name']);
		assertType('array{prod: string, dev: string, test?: string}', array_map(static fn (array $section): string => $section['name'], $config));

		foreach ($config as $section) {
			assertType('string', $section['name']);
		}
	}

	/** @param array{section: Section, otherSection: Section|null, debug: bool} $config */
	public function valuesWithoutArrays(array $config, string $key): void
	{
		assertType('string|null', $config[$key]['name'] ?? null);

		foreach ($config as $value) {
			if (!is_array($value)) {
				continue;
			}

			assertType('string', $value['name']);
		}
	}

	/** @param array{section: Section}|array{section: Section, debug: bool} $config */
	public function unionOfShapes(array $config): void
	{
		foreach ($config as $value) {
			if (!is_array($value)) {
				continue;
			}

			assertType('string', $value['name']);
		}
	}

	/** @param array{a: array<int, int>, b: array<int, string>, c: array<int, float>, d: array<int, bool>, e: array<int, object>, f: array<string, int>, g: array<string, string>, h: array<string, float>, i: array<string, bool>} $config */
	public function joinWithMoreArrays(array $config, string $key): void
	{
		assertType('array<int, bool>|array<int, float>|array<int, int|string>|array<int, object>|array<string, bool>|array<string, float>|array<string, int>|array<string, string>', $config[$key]);
	}

	/** @param array{name: string, ...<int, Section>} $config */
	public function onlyExtraKeys(array $config, int $key): void
	{
		assertType('string', $config[$key]['name']);

		unset($config['name']);
		foreach ($config as $section) {
			assertType('string', $section['name']);
		}
	}

}
