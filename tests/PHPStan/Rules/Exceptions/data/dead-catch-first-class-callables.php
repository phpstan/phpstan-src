<?php // lint >= 8.1

namespace DeadCatchFirstClassCallables;

class Foo
{

	public function doFoo(): void
	{
		try {
			$this->doBar();
		} catch (\InvalidArgumentException $e) {

		}
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function doBar(): void
	{
		throw new \InvalidArgumentException();
	}

	public function doBaz(): void
	{
		try {
			$this->doBar(...);
		} catch (\InvalidArgumentException $e) {

		}
	}

	public function doJson(string $s): void
	{
		$decode = json_decode(...);
		try {
			$decode($s, false, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {

		}

		try {
			$decode($s);
		} catch (\JsonException $e) {

		}
	}

	/**
	 * @param callable(): int $callback
	 * @param-immediately-invoked-callable $callback
	 * @throws void
	 */
	public function callNow(callable $callback): int
	{
		return $callback();
	}

	/**
	 * @param callable(): int $callback
	 * @param-later-invoked-callable $callback
	 * @throws void
	 */
	public function callLater(callable $callback): int
	{
		return 1;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function throwing(): int
	{
		throw new \InvalidArgumentException();
	}

	public function doCallback(): void
	{
		$now = $this->callNow(...);
		try {
			$now(function (): int {
				throw new \InvalidArgumentException();
			});
		} catch (\InvalidArgumentException $e) {

		}

		try {
			$now(fn (): int => $this->throwing());
		} catch (\InvalidArgumentException $e) {

		}

		$later = $this->callLater(...);
		try {
			$later(function (): int {
				throw new \InvalidArgumentException();
			});
		} catch (\InvalidArgumentException $e) {

		}
	}

}
