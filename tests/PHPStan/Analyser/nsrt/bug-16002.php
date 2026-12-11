<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug16002;

use Throwable;
use function PHPStan\Testing\assertType;

/**
 * @template-covariant TValue
 * @template-covariant TReason of Throwable
 */
interface Promise
{

	/**
	 * @template TFulfilledValue
	 * @template TFulfilledReason of Throwable
	 * @template TRejectedValue
	 * @template TRejectedReason of Throwable
	 *
	 * @param ?callable(TValue): (Promise<TFulfilledValue, TFulfilledReason>) $onFulfilled
	 * @param ?callable(Throwable): (Promise<TRejectedValue, TRejectedReason>) $onRejected
	 *
	 * @return Promise<($onFulfilled is null ? TValue : TFulfilledValue)|($onRejected is null ? never : TRejectedValue), ($onFulfilled is null ? never : TFulfilledReason)|($onRejected is null ? TReason : TRejectedReason)>
	 */
	public function then(?callable $onFulfilled = null, ?callable $onRejected = null): Promise;

}

/**
 * @template TValue
 * @implements Promise<TValue, never>
 */
final class Fulfilled implements Promise
{

	/** @var TValue */
	public $value;

	/** @param TValue $value */
	public function __construct($value)
	{
		$this->value = $value;
	}

	#[\Override]
	public function then(?callable $onFulfilled = null, ?callable $onRejected = null): never
	{
		throw new \LogicException();
	}

}

/**
 * @template TReason of Throwable
 * @implements Promise<never, TReason>
 */
final class Rejected implements Promise
{

	/** @var TReason */
	public Throwable $reason;

	/** @param TReason $reason */
	public function __construct(Throwable $reason)
	{
		$this->reason = $reason;
	}

	#[\Override]
	public function then(?callable $onFulfilled = null, ?callable $onRejected = null): never
	{
		throw new \LogicException();
	}

}

class Result {}
class FooException extends \Exception {}

class Client
{

	/**
	 * Only the fulfilled callback, returning a Fulfilled: TFulfilledReason = never.
	 *
	 * @param Promise<list<Result>, FooException> $promise
	 * @return Promise<list<Result>, FooException>
	 */
	public function onlyFulfilled(Promise $promise): Promise
	{
		$result = $promise->then(static function (array $results): Promise {
			return new Fulfilled($results);
		});
		assertType('Bug16002\\Promise<list<Bug16002\\Result>, Bug16002\\FooException>', $result);

		return $result;
	}

	/**
	 * Fulfilled callback returns Fulfilled, rejected callback returns Rejected.
	 *
	 * @param Promise<int, Throwable> $promise
	 * @return Promise<Result, FooException>
	 */
	public function both(Promise $promise): Promise
	{
		$result = $promise->then(
			static function (int $i): Fulfilled {
				return new Fulfilled(new Result());
			},
			static function (Throwable $e): Promise {
				return new Rejected(new FooException('', 0, $e));
			},
		);
		assertType('Bug16002\\Promise<Bug16002\\Result, Bug16002\\FooException>', $result);

		return $result;
	}

	/**
	 * Fulfilled callback returns an already typed promise.
	 *
	 * @param Promise<int, Throwable> $promise
	 * @return Promise<Result, FooException>
	 */
	public function typedFulfilled(Promise $promise): Promise
	{
		$result = $promise->then(
			function (int $i): Promise {
				return $this->handle();
			},
			static function (Throwable $e): Promise {
				return new Rejected(new FooException('', 0, $e));
			},
		);
		assertType('Bug16002\\Promise<Bug16002\\Result, Bug16002\\FooException>', $result);

		return $result;
	}

	/**
	 * @return Promise<Result, FooException>
	 */
	private function handle(): Promise
	{
		return new Fulfilled(new Result());
	}

}

