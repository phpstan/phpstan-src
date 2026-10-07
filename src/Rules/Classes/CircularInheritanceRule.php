<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function array_key_exists;
use function array_slice;
use function count;
use function sprintf;
use function strtolower;

/**
 * A class that extends itself, interfaces that extend each other and traits that use each other
 * cannot be declared in PHP. Reflection treats a class on such a cycle as having no parent, and
 * this rule reports the cycle on each of its members.
 *
 * @implements Rule<Node\Stmt\ClassLike>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 0),
	if: '%featureToggles.reportCircularInheritance%',
)]
final class CircularInheritanceRule implements Rule
{

	public function __construct(
		private ReflectionProvider $reflectionProvider,
	)
	{
	}

	public function getNodeType(): string
	{
		return Node\Stmt\ClassLike::class;
	}

	public function processNode(Node $node, Scope&DependencyTracker $scope): array
	{
		if ($node->namespacedName === null) {
			return [];
		}

		if ($node instanceof Node\Stmt\Class_) {
			$kind = 'Class';
			$verb = 'extends';
			$identifier = 'class.circularExtends';
			$declaredNames = $node->extends !== null ? [$node->extends->toString()] : [];
			$edges = static fn (ClassReflection $classReflection): array => self::parentClassNames($classReflection);
			$isOfKind = static fn (ClassReflection $classReflection): bool => $classReflection->isClass();
		} elseif ($node instanceof Node\Stmt\Interface_) {
			$kind = 'Interface';
			$verb = 'extends';
			$identifier = 'interface.circularExtends';
			$declaredNames = [];
			foreach ($node->extends as $extendedName) {
				$declaredNames[] = $extendedName->toString();
			}
			$edges = static fn (ClassReflection $classReflection): array => $classReflection->getNativeReflection()->getBetterReflection()->getInterfaceClassNames();
			$isOfKind = static fn (ClassReflection $classReflection): bool => $classReflection->isInterface();
		} elseif ($node instanceof Node\Stmt\Trait_) {
			$kind = 'Trait';
			$verb = 'uses';
			$identifier = 'trait.circularUse';
			$declaredNames = [];
			foreach ($node->getTraitUses() as $traitUse) {
				foreach ($traitUse->traits as $usedTraitName) {
					$declaredNames[] = $usedTraitName->toString();
				}
			}
			$edges = static fn (ClassReflection $classReflection): array => $classReflection->getNativeReflection()->getBetterReflection()->getTraitClassNames();
			$isOfKind = static fn (ClassReflection $classReflection): bool => $classReflection->isTrait();
		} else {
			return [];
		}

		$className = $node->namespacedName->toString();

		// a trait declaration is not analysed on its own, so its file does not depend on the traits
		// it uses; these edges re-analyse it when a used trait closes a cycle further up
		if ($node instanceof Node\Stmt\Trait_) {
			foreach ($declaredNames as $usedTraitName) {
				$scope->trackClassDependency($usedTraitName);
			}
		}

		// the first step comes from the node: with two declarations of the same name, reflection
		// may describe the other one
		$visited = [];
		$cycle = $this->findPathBack($className, $declaredNames, [$className], $visited, $edges, $isOfKind);
		if ($cycle === null) {
			return [];
		}

		// without a cycle the file depends on all the ancestors already, so closing a cycle further
		// up re-analyses it; on a cycle the ancestors are cut, so breaking it needs these edges
		foreach (array_slice($cycle, 1, -1) as $cycleMemberName) {
			$scope->trackClassDependency($cycleMemberName);
		}

		if (count($cycle) === 2) {
			$message = sprintf('%s %s %s itself.', $kind, $cycle[0], $verb);
		} else {
			$message = sprintf('%s %s %s %s', $kind, $cycle[0], $verb, $cycle[1]);
			foreach (array_slice($cycle, 2) as $className) {
				$message .= sprintf(', which %s %s', $verb, $className);
			}
			$message .= '.';
		}

		return [
			RuleErrorBuilder::message($message)
				->identifier($identifier)
				->nonIgnorable()
				->build(),
		];
	}

	/**
	 * @return list<string>
	 */
	private static function parentClassNames(ClassReflection $classReflection): array
	{
		$parentClassName = $classReflection->getNativeReflection()->getBetterReflection()->getParentClassName();
		if ($parentClassName === null) {
			return [];
		}

		return [$parentClassName];
	}

	/**
	 * Follows the edges from $nextClassNames depth first and returns the path back to $className,
	 * starting and ending with $className. Only edges to class-likes of the same kind count.
	 *
	 * @param list<string> $nextClassNames
	 * @param list<string> $path
	 * @param array<string, true> $visited
	 * @param callable(ClassReflection): list<string> $edges
	 * @param callable(ClassReflection): bool $isOfKind
	 * @return list<string>|null
	 */
	private function findPathBack(
		string $className,
		array $nextClassNames,
		array $path,
		array &$visited,
		callable $edges,
		callable $isOfKind,
	): ?array
	{
		foreach ($nextClassNames as $nextClassName) {
			$lowercasedNextClassName = strtolower($nextClassName);
			if ($lowercasedNextClassName === strtolower($className)) {
				$path[] = $className;
				return $path;
			}

			if (array_key_exists($lowercasedNextClassName, $visited)) {
				continue;
			}
			$visited[$lowercasedNextClassName] = true;

			if (!$this->reflectionProvider->hasClass($nextClassName)) {
				continue;
			}

			$nextClassReflection = $this->reflectionProvider->getClass($nextClassName);
			if (!$isOfKind($nextClassReflection)) {
				continue;
			}

			$nextPath = $path;
			$nextPath[] = $nextClassReflection->getName();
			$cycle = $this->findPathBack($className, $edges($nextClassReflection), $nextPath, $visited, $edges, $isOfKind);
			if ($cycle !== null) {
				return $cycle;
			}
		}

		return null;
	}

}
