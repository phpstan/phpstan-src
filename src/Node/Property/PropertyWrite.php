<?php declare(strict_types = 1);

namespace PHPStan\Node\Property;

use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Param;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Node\PropertyAssignNode;
use PHPStan\Turbo\ReferencedByTurboExtension;

/**
 * @api
 */
#[ReferencedByTurboExtension(key: 'propertyWrite')]
final class PropertyWrite
{

	public function __construct(
		private PropertyFetch|StaticPropertyFetch $fetch,
		private Scope $scope,
		private bool $promotedPropertyWrite,
		private ClassPropertyNode|PropertyAssignNode|AssignRef|null $originalNode = null,
	)
	{
	}

	/**
	 * @return PropertyFetch|StaticPropertyFetch
	 */
	public function getFetch()
	{
		return $this->fetch;
	}

	public function getScope(): Scope
	{
		return $this->scope;
	}

	public function isPromotedPropertyWrite(): bool
	{
		return $this->promotedPropertyWrite;
	}

	/**
	 * Whether the write binds the property to a reference ($this->prop = &$var,
	 * $var = &$this->prop, a by-ref promoted parameter), so what is later
	 * written to the property can be read through the other side.
	 */
	public function isByReference(): bool
	{
		if ($this->originalNode instanceof AssignRef) {
			return true;
		}

		if (!$this->originalNode instanceof ClassPropertyNode) {
			return false;
		}

		$propertyNode = $this->originalNode->getOriginalNode();

		return $propertyNode instanceof Param && $propertyNode->byRef;
	}

	/**
	 * Whether the write happens through offset access ($this->prop[...] = ...)
	 * on an ArrayAccess object, which goes through offsetSet() rather than
	 * reassigning the property itself.
	 */
	public function isViaOffsetAccess(): bool
	{
		if (!$this->originalNode instanceof PropertyAssignNode) {
			return false;
		}

		return $this->originalNode->isArrayAccessOffsetWrite($this->scope);
	}

}
