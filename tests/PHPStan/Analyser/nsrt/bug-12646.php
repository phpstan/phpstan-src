<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug12646;

use function PHPStan\Testing\assertType;

class Promise {
	public function doPromise(): string {
		return "promise";
	}
}

interface Result {}
class ResultA implements Result {
	public function doA(): string {
		return "a";
	}
}

/**
 * @template TypeConcurrent of bool
 * @phpstan-consistent-templates
 */
abstract class Communicator
{
	/** @param TypeConcurrent $concurrent */
	public function __construct(readonly private bool $concurrent) {}
	/**
	 * @template TypeResult of Result
	 * @param class-string<TypeResult> $resultClass
	 * @return (TypeConcurrent is true ? Promise : TypeResult)
	 */
	protected function getResultOrPromise(string $resultClass): Result|Promise
	{
		return $this->concurrent ? new Promise() : new $resultClass();
	}
}

/**
 * @template TypeConcurrent of bool
 * @extends Communicator<TypeConcurrent>
 */
class ACommunicator extends Communicator
{
	/** @param TypeConcurrent $concurrent */
	public function __construct(bool $concurrent)
	{
		parent::__construct($concurrent);
	}
	/** @return (TypeConcurrent is true ? Promise : ResultA) */
    public function findResult(): ResultA|Promise
	{
		return $this->getResultOrPromise(ResultA::class);
	}
}

/**
 * @template TypeCommunicator of Communicator
 * @template TypeConcurrent of bool
 * @param class-string<TypeCommunicator> $communicatorClass
 * @param TypeConcurrent $concurrent 
 * @return TypeCommunicator<TypeConcurrent>
 */
function communicatorFactory(string $communicatorClass, bool $concurrent): Communicator
{
	return new $communicatorClass($concurrent);
}

(new ACommunicator(false))->findResult()->doA();
(new ACommunicator(true))->findResult()->doPromise();

// [QUESTION] Why dont these work, if above works?
assertType('Bug12646\\ACommunicator<false>', communicatorFactory(ACommunicator::class, false));
assertType('Bug12646\\ResultA', communicatorFactory(ACommunicator::class, false)->findResult());
communicatorFactory(ACommunicator::class, false)->findResult()->doA();
assertType('Bug12646\\Promise', communicatorFactory(ACommunicator::class, true)->findResult());
communicatorFactory(ACommunicator::class, true)->findResult()->doPromise();