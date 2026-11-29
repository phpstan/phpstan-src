<?php declare(strict_types = 1);

namespace PHPStan\Type\Traits;

use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;

/** @api */
trait LateResolvableTypeTrait
{

	use DelegatingTypeTrait;

	private ?Type $result = null;

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		return $this->isSuperTypeOfDefault($type);
	}

	private function isSuperTypeOfDefault(Type $type): IsSuperTypeOfResult
	{
		if ($type instanceof NeverType) {
			return IsSuperTypeOfResult::createYes();
		}

		if ($type instanceof LateResolvableType) {
			$type = $type->resolve();
		}

		$isSuperType = $this->getDelegate()->isSuperTypeOf($type);

		if (!$this->isResolvable()) {
			$isSuperType = $isSuperType->and(IsSuperTypeOfResult::createMaybe());
		}

		return $isSuperType;
	}

	public function resolve(): Type
	{
		return $this->result ??= $this->getResult();
	}

	abstract protected function getResult(): Type;

	protected function getDelegate(): Type
	{
		return $this->resolve();
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return true;
	}

}
