<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Type\Accessory\HasMethodType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\GenericStaticType;
use PHPStan\Type\Generic\TemplateBenevolentUnionType;
use PHPStan\Type\Generic\TemplateGenericObjectType;
use PHPStan\Type\Generic\TemplateIntersectionType;
use PHPStan\Type\Generic\TemplateObjectType;
use PHPStan\Type\Generic\TemplateUnionType;
use function get_class;

/**
 * Tells whether a type may remember its members by the class of the asking
 * scope.
 */
final class ScopeClassMethods
{

	/**
	 * Types whose member prototypes read nothing but the class from the scope.
	 * A type from an extension, a subclass of these included, can read anything else.
	 */
	private const TYPES = [
		ObjectType::class => true,
		GenericObjectType::class => true,
		EnumCaseObjectType::class => true,
		TemplateObjectType::class => true,
		TemplateGenericObjectType::class => true,
		StaticType::class => true,
		ThisType::class => true,
		GenericStaticType::class => true,
		HasMethodType::class => true,
		NullType::class => true,
	];

	/** Compound types that only combine the prototypes of their members. */
	private const COMPOUND_TYPES = [
		UnionType::class => true,
		BenevolentUnionType::class => true,
		TemplateUnionType::class => true,
		TemplateBenevolentUnionType::class => true,
		IntersectionType::class => true,
		TemplateIntersectionType::class => true,
	];

	public static function dependsOnlyOnClass(StaticType $type): bool
	{
		return isset(self::TYPES[get_class($type)]);
	}

	public static function compoundDependsOnlyOnClass(UnionType|IntersectionType $compoundType): bool
	{
		if (!isset(self::COMPOUND_TYPES[get_class($compoundType)])) {
			return false;
		}

		foreach ($compoundType->getTypes() as $type) {
			if (!isset(self::TYPES[get_class($type)])) {
				return false;
			}
		}

		return true;
	}

}
