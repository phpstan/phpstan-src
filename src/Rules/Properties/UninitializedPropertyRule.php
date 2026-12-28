<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Node\ClassPropertiesNode;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Reflection\ConstructorsHelper;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function count;
use function sprintf;

/**
 * @implements Rule<ClassPropertiesNode>
 */
#[Conditional(
	attribute: new AutowiredService(),
	if: '%checkUninitializedProperties%',
)]
final class UninitializedPropertyRule implements Rule
{

	public function __construct(
		private ConstructorsHelper $constructorsHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return ClassPropertiesNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$classReflection = $node->getClassReflection();
		[$properties, $prematureAccess] = $node->getUninitializedProperties($scope, $this->constructorsHelper->getConstructors($classReflection));

		$errors = [];
		foreach ($properties as $propertyName => $propertyNode) {
			if ($propertyNode->isReadOnly() || $propertyNode->isReadOnlyByPhpDoc() || $this->hasLazyInitializingGetter($propertyNode)) {
				continue;
			}
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Class %s has an uninitialized property $%s. Give it default value or assign it in the constructor.',
				$classReflection->getDisplayName(),
				$propertyName,
			))
				->line($propertyNode->getStartLine())
				->identifier('property.uninitialized')
				->build();
		}

		foreach ($prematureAccess as [$propertyName, $line, $propertyNode, $file, $fileDescription]) {
			if ($propertyNode->isReadOnly() || $propertyNode->isReadOnlyByPhpDoc()) {
				continue;
			}
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Access to an uninitialized property %s::$%s.',
				$classReflection->getDisplayName(),
				$propertyName,
			))
				->line($line)
				->file($file, $fileDescription)
				->identifier('property.uninitialized')
				->build();
		}

		return $errors;
	}

	private function hasLazyInitializingGetter(ClassPropertyNode $propertyNode): bool
	{
		$propertyName = $propertyNode->getName();
		foreach ($propertyNode->getHooks() as $hook) {
			if ($hook->name->toLowerString() !== 'get') {
				continue;
			}

			$statements = $hook->getStmts();
			if ($statements === null || count($statements) !== 1) {
				continue;
			}

			$statement = $statements[0];
			if (!$statement instanceof Node\Stmt\Return_ || !$statement->expr instanceof Node\Expr\AssignOp\Coalesce) {
				continue;
			}

			$assignment = $statement->expr;
			if (!self::isBackingPropertyFetch($assignment->var, $propertyName)) {
				continue;
			}

			// The initializer must not read the backing value before the assignment.
			return (new NodeFinder())->findFirst(
				[$assignment->expr],
				static fn (Node $node): bool => self::isBackingPropertyFetch($node, $propertyName),
			) === null;
		}

		return false;
	}

	private static function isBackingPropertyFetch(Node $node, string $propertyName): bool
	{
		return $node instanceof Node\Expr\PropertyFetch
			&& $node->var instanceof Node\Expr\Variable
			&& $node->var->name === 'this'
			&& $node->name instanceof Node\Identifier
			&& $node->name->toString() === $propertyName;
	}

}
