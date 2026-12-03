<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\MissingReturnTypeFixer;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\MixedType;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * @implements Rule<FunctionReturnStatementsNode>
 */
#[RegisteredRule(level: 6)]
#[ValidatesStubFiles]
final class MissingFunctionReturnTypehintRule implements Rule
{

	public function __construct(
		private MissingTypehintCheck $missingTypehintCheck,
		private MissingReturnTypeFixer $fixer,
	)
	{
	}

	public function getNodeType(): string
	{
		return FunctionReturnStatementsNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$functionReflection = $node->getFunctionReflection();
		$returnType = $functionReflection->getReturnType();

		$errors = [];
		if ($returnType instanceof MixedType && !$returnType->isExplicitMixed()) {
			$errors[] = [
				sprintf('Function %s() has no return type specified.', $functionReflection->getName()),
				'missingType.return',
				null,
			];
		} else {
			foreach ($this->missingTypehintCheck->getIterableTypesWithMissingValueTypehint($returnType) as $iterableTypeDescription) {
				$errors[] = [
					sprintf('Function %s() return type has no value type specified in %s.', $functionReflection->getName(), $iterableTypeDescription),
					'missingType.iterableValue',
					MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP,
				];
			}
		}

		$messages = $this->createReturnTypeErrors($node, $errors);
		if ($returnType instanceof MixedType && !$returnType->isExplicitMixed()) {
			return $messages;
		}

		foreach ($this->missingTypehintCheck->getNonGenericObjectTypesWithGenericClass($returnType) as [$name, $genericTypeNames]) {
			$messages[] = RuleErrorBuilder::message(sprintf(
				'Function %s() return type with generic %s does not specify its types: %s',
				$functionReflection->getName(),
				$name,
				$genericTypeNames,
			))
				->identifier('missingType.generics')
				->build();
		}

		foreach ($this->missingTypehintCheck->getCallablesWithMissingSignature($returnType) as $callableType) {
			$messages[] = RuleErrorBuilder::message(sprintf(
				'Function %s() return type has no signature specified for %s.',
				$functionReflection->getName(),
				$callableType->describe(VerbosityLevel::typeOnly()),
			))->identifier('missingType.callable')->build();
		}

		return $messages;
	}

	/**
	 * With the fixMissingReturnTypes feature toggle, the errors are fixed with the returned type.
	 *
	 * @param list<array{string, 'missingType.return'|'missingType.iterableValue', string|null}> $errors
	 * @return list<IdentifierRuleError>
	 */
	private function createReturnTypeErrors(FunctionReturnStatementsNode $node, array $errors): array
	{
		if ($errors === []) {
			return [];
		}

		$function = $node->getFunction();
		$fix = null;
		if ($this->fixer->isEnabled()) {
			$type = $this->fixer->combine([$this->fixer->getReturnInfo($node)]);
			if ($type !== null) {
				$fix = $this->fixer->createFix($function->returnType !== null ? $node->getFunctionReflection()->getNativeReturnType() : null, $type, $type, null);
			}
		}

		$ruleErrors = [];
		foreach ($errors as [$message, $identifier, $tip]) {
			$builder = RuleErrorBuilder::message($message)->identifier($identifier);
			if ($tip !== null) {
				$builder->tip($tip);
			}
			if ($fix !== null) {
				$builder->fixNode($function, $fix);
			}
			$ruleErrors[] = $builder->build();
		}

		return $ruleErrors;
	}

}
