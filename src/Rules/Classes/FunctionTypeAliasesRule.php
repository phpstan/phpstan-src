<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Rules\Rule;
use PHPStan\Type\FileTypeMapper;
use function sprintf;

/**
 * @implements Rule<Node\FunctionLike>
 */
#[RegisteredRule(level: 0)]
#[ValidatesStubFiles]
final class FunctionTypeAliasesRule implements Rule
{

	public function __construct(
		private FileTypeMapper $fileTypeMapper,
		private LocalTypeAliasesCheck $check,
	)
	{
	}

	public function getNodeType(): string
	{
		return Node\FunctionLike::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof Node\Stmt\Function_) {
			if (!isset($node->namespacedName)) {
				return [];
			}
			$className = null;
			$traitName = null;
			$functionName = (string) $node->namespacedName;
			$description = sprintf('function %s()', $functionName);
		} elseif ($node instanceof Node\Stmt\ClassMethod) {
			if (!$scope->isInClass()) {
				return [];
			}
			$classReflection = $scope->getClassReflection();
			$className = $classReflection->getName();
			$traitName = $scope->isInTrait() ? $scope->getTraitReflection()->getName() : null;
			$functionName = $node->name->toString();
			$description = sprintf('method %s::%s()', $classReflection->getDisplayName(), $functionName);
		} else {
			return [];
		}

		$docComment = $node->getDocComment();
		if ($docComment === null) {
			return [];
		}

		$resolvedPhpDoc = $this->fileTypeMapper->getResolvedPhpDoc(
			$scope->getFile(),
			$className,
			$traitName,
			$functionName,
			$docComment->getText(),
		);

		return $this->check->checkFunction($scope, $resolvedPhpDoc, $description, $node);
	}

}
