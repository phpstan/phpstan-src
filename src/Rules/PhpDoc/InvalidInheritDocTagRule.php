<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InClassMethodNode;
use PHPStan\PhpDoc\PhpDocInheritanceResolver;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Comparison\ConstantConditionInTraitHelper;
use PHPStan\Rules\Methods\ParentMethodHelper;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FileTypeMapper;
use function array_unique;
use function sprintf;
use function strtolower;

/**
 * In a trait, the tag is reported only if no class using the trait gives it a PHPDoc to inherit.
 *
 * @implements Rule<InClassMethodNode>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 2),
	if: '%featureToggles.reportInvalidInheritDocTag%',
)]
final class InvalidInheritDocTagRule implements Rule
{

	public function __construct(
		private FileTypeMapper $fileTypeMapper,
		private PhpDocInheritanceResolver $phpDocInheritanceResolver,
		private ParentMethodHelper $parentMethodHelper,
		private ReflectionProvider $reflectionProvider,
		private ConstantConditionInTraitHelper $constantConditionInTraitHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return InClassMethodNode::class;
	}

	public function processNode(Node $node, Scope&NodeCallbackInvoker&CollectedDataEmitter $scope): array
	{
		$method = $node->getOriginalNode();
		$docComment = $method->getDocComment();
		if ($docComment === null) {
			return [];
		}

		$classReflection = $node->getClassReflection();
		$inheritDocTagName = $this->findInheritDocTagName(
			$scope,
			$classReflection,
			$method->name->name,
			$docComment->getText(),
		);
		if ($inheritDocTagName === null) {
			return [];
		}

		$declaringClass = $classReflection;
		$methodName = $method->name->name;
		if ($scope->isInTrait()) {
			$declaringClass = $scope->getTraitReflection();
			$methodName = $declaringClass->getNativeReflection()->getMethod($method->getAttribute('originalTraitMethodName') ?? $methodName)->getName();
		}

		// the name node of an aliased method has the line of the alias, not of the method
		$traitErrorKey = new Node\Name([$methodName], $method->getAttributes());

		// PhpDocInheritanceResolver lets an abstract method of a trait inherit its own PHPDoc
		$isAbstractTraitMethod = $scope->isInTrait() && $method->isAbstract();
		$parentMethods = [];
		$inheritsPhpDoc = false;
		// an aliased method can also implement a method that has the name of the alias
		foreach (array_unique([$methodName, $method->name->name]) as $inheritedName) {
			foreach ($this->parentMethodHelper->collectParentMethods($inheritedName, $classReflection) as [$parentMethod, $parentDeclaringClass]) {
				// an abstract method of a trait is collected as a parent of itself
				if ($scope->isInTrait() && $parentDeclaringClass->getName() === $declaringClass->getName()) {
					continue;
				}

				$parentMethods[] = $parentMethod;
				$inheritsPhpDoc = $inheritsPhpDoc || $parentMethod->getResolvedPhpDoc() !== null;
			}

			$inheritsPhpDoc = $inheritsPhpDoc
				|| (!$isAbstractTraitMethod && $this->phpDocInheritanceResolver->resolvePhpDocForMethod($classReflection, $inheritedName, null, []) !== null);
		}

		if ($inheritsPhpDoc || $this->hasUnknownAncestor($classReflection)) {
			$this->constantConditionInTraitHelper->emitNoError(self::class, $scope, $traitErrorKey);
			return [];
		}

		if ($parentMethods === []) {
			$ruleError = RuleErrorBuilder::message(sprintf(
				'PHPDoc tag %s on method %s::%s() refers to non-existent parent method.',
				$inheritDocTagName,
				$declaringClass->getDisplayName(),
				$methodName,
			))->line($node->getStartLine())->identifier('inheritDoc.noParent')->build();
		} else {
			$ruleError = RuleErrorBuilder::message(sprintf(
				'PHPDoc tag %s on method %s::%s() refers to a parent method that does not have a PHPDoc.',
				$inheritDocTagName,
				$declaringClass->getDisplayName(),
				$methodName,
			))->line($node->getStartLine())->identifier('inheritDoc.parentWithoutPhpDoc')->build();
		}

		if ($scope->isInTrait()) {
			$this->constantConditionInTraitHelper->emitError(self::class, $scope, $traitErrorKey, true, $ruleError);
			return [];
		}

		return [$ruleError];
	}

	private function findInheritDocTagName(Scope $scope, ClassReflection $classReflection, string $methodName, string $docComment): ?string
	{
		$resolvedPhpDoc = $this->fileTypeMapper->getResolvedPhpDoc(
			$scope->getFile(),
			$classReflection->getName(),
			$scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
			$methodName,
			$docComment,
		);

		foreach ($resolvedPhpDoc->getPhpDocNodes() as $phpDocNode) {
			foreach ($phpDocNode->getTags() as $tag) {
				if (strtolower($tag->name) === '@inheritdoc') {
					return $tag->name;
				}
			}
		}

		return null;
	}

	/**
	 * ClassReflection leaves out the ancestors that cannot be found.
	 */
	private function hasUnknownAncestor(ClassReflection $classReflection): bool
	{
		foreach ($classReflection->getAncestors() as $ancestor) {
			$betterReflection = $ancestor->getNativeReflection()->getBetterReflection();
			$ancestorNames = [...$betterReflection->getInterfaceClassNames(), ...$betterReflection->getTraitClassNames()];
			$parentClassName = $betterReflection->getParentClassName();
			if ($parentClassName !== null) {
				$ancestorNames[] = $parentClassName;
			}

			foreach ($ancestorNames as $ancestorName) {
				if (!$this->reflectionProvider->hasClass($ancestorName)) {
					return true;
				}
			}
		}

		return false;
	}

}
