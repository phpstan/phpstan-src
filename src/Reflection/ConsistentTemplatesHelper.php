<?php declare(strict_types = 1);

namespace PHPStan\Reflection;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Turbo\ReferencedByTurboExtension;
use function array_shift;

/**
 * `@phpstan-consistent-templates` on a class or an interface makes every class below it
 * declare the same template types and pass them on in the same order, so that the
 * class of an object together with other type arguments is a type, like `static<U>`.
 */
#[AutowiredService]
#[ReferencedByTurboExtension(key: 'consistentTemplatesHelper')]
final class ConsistentTemplatesHelper
{

	/**
	 * The class itself or the ancestor with `@phpstan-consistent-templates`, the nearest one first.
	 * Breadth-first, each ancestor once: interfaces that extend each other form diamonds.
	 */
	public function findConsistentTemplatesClass(ClassReflection $classReflection): ?ClassReflection
	{
		$queue = [$classReflection];
		$visited = [];
		while ($queue !== []) {
			$current = array_shift($queue);
			if (isset($visited[$current->getName()])) {
				continue;
			}
			$visited[$current->getName()] = true;

			$resolvedPhpDoc = $current->getResolvedPhpDoc();
			if ($resolvedPhpDoc !== null && $resolvedPhpDoc->hasConsistentTemplates()) {
				return $current;
			}

			$parent = $current->getParentClass();
			if ($parent !== null) {
				$queue[] = $parent;
			}
			foreach ($current->getImmediateInterfaces() as $interface) {
				$queue[] = $interface;
			}
		}

		return null;
	}

}
