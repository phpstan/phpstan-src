<?php declare(strict_types = 1);

namespace PHPStan\Type\Traits;

use PHPStan\TrinaryLogic;
use PHPStan\Type\StringRefinement;

/**
 * The string predicates of a string accessory type, decided by the cells its
 * getStringRefinement() declares: yes when they all hold the predicate's
 * strings, no when none does.
 */
trait StringRefinementTypeTrait
{

	public function isNumericString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::NUMERIC_STRING);
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::DECIMAL_INTEGER_STRING);
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::NON_EMPTY_STRING);
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::NON_FALSY_STRING);
	}

	public function isLiteralString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::LITERAL);
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::LOWERCASE_STRING);
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return StringRefinement::isWithin($this->getStringRefinement(), StringRefinement::UPPERCASE_STRING);
	}

}
