<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function sprintf;

#[AutowiredService]
final class CrossCheckInterfacesHelper
{

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function check(ClassReflection $classReflection): array
	{
		$interfaceTemplateTypeMaps = [];
		$errors = [];
		// Each ancestor is reached once from every class below it, and a class seen again
		// compares the same interfaces with the same maps, repeating only its errors - visiting
		// it every time was exponential in the depth of the hierarchy.
		$visited = [];
		$check = static function (ClassReflection $classReflection, bool $first) use (&$interfaceTemplateTypeMaps, &$check, &$errors, &$visited): void {
			if (!$first) {
				if (array_key_exists($classReflection->getName(), $visited)) {
					return;
				}
				$visited[$classReflection->getName()] = true;
			}

			foreach ($classReflection->getInterfaces() as $interface) {
				if (!$interface->isGeneric()) {
					continue;
				}

				if (array_key_exists($interface->getName(), $interfaceTemplateTypeMaps)) {
					$otherMap = $interfaceTemplateTypeMaps[$interface->getName()];
					foreach ($interface->getActiveTemplateTypeMap()->getTypes() as $name => $type) {
						$otherType = $otherMap->getType($name);
						if ($otherType === null) {
							continue;
						}

						if ($type->equals($otherType)) {
							continue;
						}

						$errors[] = RuleErrorBuilder::message(sprintf(
							'%s specifies template type %s of interface %s as %s but it\'s already specified as %s.',
							$classReflection->isInterface() ? sprintf('Interface %s', $classReflection->getName()) : sprintf('Class %s', $classReflection->getName()),
							$name,
							$interface->getName(),
							$type->describe(VerbosityLevel::value()),
							$otherType->describe(VerbosityLevel::value()),
						))->identifier('generics.interfaceConflict')->build();
					}
					continue;
				}

				$interfaceTemplateTypeMaps[$interface->getName()] = $interface->getActiveTemplateTypeMap();
			}

			$parent = $classReflection->getParentClass();
			$checkParents = true;
			if ($first && $parent !== null) {
				$extendsTags = $classReflection->getExtendsTags();
				if (!array_key_exists($parent->getName(), $extendsTags)) {
					$checkParents = false;
				}
			}

			if ($checkParents) {
				while ($parent !== null) {
					$check($parent, false);
					$parent = $parent->getParentClass();
				}
			}

			$interfaceTags = [];
			if ($first) {
				if ($classReflection->isInterface()) {
					$interfaceTags = $classReflection->getExtendsTags();
				} else {
					$interfaceTags = $classReflection->getImplementsTags();
				}
			}
			foreach ($classReflection->getInterfaces() as $interface) {
				if ($first) {
					if (!array_key_exists($interface->getName(), $interfaceTags)) {
						continue;
					}
				}
				$check($interface, false);
			}
		};

		$check($classReflection, true);

		// the closure captures itself by reference; PHPStan runs with the cycle collector disabled, so break the cycle here
		$check = null; // phpcs:ignore SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable

		return $errors;
	}

}
