<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\Type;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TemplateIntegerRangeType.cpp')]
final class TemplateIntegerRangeType extends IntegerRangeType implements TemplateType
{

	/** @use TemplateTypeTrait<IntegerRangeType> */
	use TemplateTypeTrait;

	/**
	 * @param non-empty-string $name
	 */
	public function __construct(
		TemplateTypeScope $scope,
		TemplateTypeStrategy $templateTypeStrategy,
		TemplateTypeVariance $templateTypeVariance,
		string $name,
		IntegerRangeType $bound,
		?Type $default,
	)
	{
		parent::__construct($bound->getMin(), $bound->getMax());
		$this->scope = $scope;
		$this->strategy = $templateTypeStrategy;
		$this->variance = $templateTypeVariance;
		$this->name = $name;
		$this->bound = $bound;
		$this->default = $default;
	}

	/** A T is an unknown part of its range: merged with another range it would no longer be a T. */
	public function tryUnion(Type $otherType): ?Type
	{
		return null;
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return null;
	}

}
