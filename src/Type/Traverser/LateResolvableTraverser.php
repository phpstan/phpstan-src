<?php declare(strict_types = 1);

namespace PHPStan\Type\Traverser;

use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Generic\TemplateTypeApplication;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverserCallable;

#[ReferencedByTurboExtension(key: 'lateResolvableTraverser')]
final class LateResolvableTraverser implements TypeTraverserCallable
{

	private int $ignoreResolveUnresolvableTypesLevel;

	public function __construct(
		private readonly bool $resolveUnresolvableTypes,
	)
	{
		$this->ignoreResolveUnresolvableTypesLevel = 0;
	}

	/**
	 * @param callable(Type): Type $traverse
	 */
	public function traverse(Type $type, callable $traverse): Type
	{
		// TColl<…> of a TColl not known yet is not some Coll<…>, it is the class TColl will be
		while (
			$type instanceof LateResolvableType
			&& (
				($this->resolveUnresolvableTypes && $this->ignoreResolveUnresolvableTypesLevel === 0 && !$type instanceof TemplateTypeApplication)
				|| $type->isResolvable()
			)
		) {
			$type = $type->resolve();
		}

		// a callable<T>(...) type, and an array whose key declares templates, as array<K of 'a'|'b', Config[K]>,
		// stand for what their own templates are only where they are used
		if ($type instanceof CallableType || $type instanceof ClosureType || ($type instanceof ArrayType && $type->getKeyTemplate() !== null)) {
			$this->ignoreResolveUnresolvableTypesLevel++;
			$result = $traverse($type);
			$this->ignoreResolveUnresolvableTypesLevel--;

			return $result;
		}

		return $traverse($type);
	}

}
