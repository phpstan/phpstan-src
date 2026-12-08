<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15964;

trait ManagesTransactions
{
	/**
	 * @template TReturn of mixed
	 *
	 * @param  (\Closure(static): TReturn)  $callback
	 * @param  int  $attempts
	 * @return TReturn
	 */
	public function transaction(\Closure $callback, $attempts = 1)
	{
		return $callback($this);
	}
}

class Conn
{
	use ManagesTransactions;
}

final class Foo {}

function run(Conn $conn, ?Foo $a, ?Foo $b): ?Foo
{
	[$foo, $ok] = $conn->transaction(function () use ($a, $b): array {
		if ($a === null) {
			return [null, false];
		}

		if ($b !== null) {
			return [$b, false];
		}

		return [$a, true];
	});

	return $ok ? $foo : null;
}

enum Status
{
	case Active;
	case Inactive;
}

class Consumer
{

	/** @param array{Foo, true}|array{Foo|null, false} $pair */
	public function takeBool(array $pair): void
	{
	}

	/** @param array{Foo, Status::Active}|array{Foo|null, Status::Inactive} $pair */
	public function takeEnum(array $pair): void
	{
	}

	/** @param array{Foo, int<1, 2>}|array{Foo|null, 3} $pair */
	public function takeRange(array $pair): void
	{
	}

	/**
	 * @param array{Foo, bool} $bool
	 * @param array{Foo, Status} $enum
	 * @param array{Foo, int<1, 3>} $range
	 * @param array{Foo, int<1, 4>} $wideRange
	 * @param array{Foo|null, bool} $nullableBool
	 */
	public function doFoo(array $bool, array $enum, array $range, array $wideRange, array $nullableBool): void
	{
		$this->takeBool($bool);
		$this->takeEnum($enum);
		$this->takeRange($range);
		$this->takeRange($wideRange);
		$this->takeBool($nullableBool);
	}

}
