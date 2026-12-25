<?php declare(strict_types = 1);

namespace PHPStan\Type\Traverser;

use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateMixedType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\IterableType;
use PHPStan\Type\MixedType;
use PHPStan\Type\StrictMixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeTraverserCallable;

#[ReferencedByTurboExtension(key: 'strictMixedTraverser')]
final class StrictMixedTraverser implements TypeTraverserCallable
{

	public function __construct(
		private readonly bool $checkExplicitMixed,
		private readonly bool $checkImplicitMixed,
	)
	{
	}

	/**
	 * @param callable(Type): Type $traverse
	 */
	public function traverse(Type $type, callable $traverse): Type
	{
		if ($type instanceof MixedType) {
			if (!($type->isExplicitMixed() ? $this->checkExplicitMixed : $this->checkImplicitMixed)) {
				return $type;
			}

			return $type instanceof TemplateMixedType ? $type->toStrictMixedType() : new StrictMixedType();
		}

		if ($type instanceof StrictMixedType) {
			return $type;
		}

		$strictType = $traverse($type);
		if ($strictType instanceof TemplateType) {
			return $strictType;
		}

		if ($type instanceof GenericObjectType && $strictType instanceof GenericObjectType) {
			return new GenericObjectType(
				$strictType->getClassName(),
				$strictType->getTypes(),
				$strictType->getSubtractedType(),
				variances: $strictType->getVariances(),
				strictMixedTraverser: $this,
				writtenType: $type->getWrittenType(),
			);
		}

		if ($strictType instanceof IterableType) {
			return new IterableType($strictType->getKeyType(), $strictType->getItemType(), $this);
		}

		return $strictType;
	}

	/**
	 * @param class-string $ancestorClassName
	 */
	public function mapTypeArgument(Type $typeArgument, Type $type, string $ancestorClassName, string $templateTypeName): Type
	{
		$writtenType = $type->getTemplateType($ancestorClassName, $templateTypeName);
		if (!$typeArgument instanceof MixedType && !$typeArgument->equals($writtenType)) {
			$writtenType = $typeArgument;
		}

		// an implicit mixed marks a type argument nobody wrote
		return TypeTraverser::map($writtenType, new self($this->checkExplicitMixed, false));
	}

}
