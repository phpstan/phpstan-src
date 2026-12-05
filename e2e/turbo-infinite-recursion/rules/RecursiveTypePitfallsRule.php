<?php declare(strict_types = 1);

namespace TurboInfiniteRecursionE2E;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ArrayType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function count;
use function sprintf;
use function strtolower;

/**
 * Three ways an extension walks a type that never end on a recursive type,
 * like `@phpstan-type Tree array<string, Tree>`: the values of a recursive
 * type are the type again.
 *
 * @implements Rule<FuncCall>
 */
final class RecursiveTypePitfallsRule implements Rule
{

	public function getNodeType(): string
	{
		return FuncCall::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$node->name instanceof Name || count($node->getArgs()) !== 1) {
			return [];
		}

		$type = $scope->getType($node->getArgs()[0]->value);
		switch (strtolower($node->name->getLast())) {
			case 'arraydepth':
				$message = sprintf('Array depth: %d', $this->arrayDepth($type));
				break;
			case 'leafcount':
				$message = sprintf('Leaves: %d', $this->leafCount($type));
				break;
			case 'generalizestrings':
				$message = sprintf('Generalized: %s', $this->generalizeStrings($type)->describe(VerbosityLevel::precise()));
				break;
			default:
				return [];
		}

		return [RuleErrorBuilder::message($message)->identifier('turboInfiniteRecursion.result')->build()];
	}

	/** Descends into the values until they are not arrays. */
	private function arrayDepth(Type $type): int
	{
		if (!$type->isArray()->yes()) {
			return 0;
		}

		return 1 + $this->arrayDepth($type->getIterableValueType());
	}

	/** Descends into every value of every shape and list. */
	private function leafCount(Type $type): int
	{
		$constantArrays = $type->getConstantArrays();
		if ($constantArrays !== []) {
			$count = 0;
			foreach ($constantArrays as $constantArray) {
				foreach ($constantArray->getValueTypes() as $valueType) {
					$count += $this->leafCount($valueType);
				}
			}

			return $count;
		}
		if ($type->isList()->yes()) {
			return $this->leafCount($type->getIterableValueType());
		}

		return 1;
	}

	/**
	 * Rebuilds the arrays from their values instead of letting $traverse
	 * walk them, which ends at the references of a recursive type.
	 */
	private function generalizeStrings(Type $type): Type
	{
		return TypeTraverser::map($type, function (Type $type, callable $traverse): Type {
			if ($type->isString()->yes()) {
				return new StringType();
			}
			if ($type->isArray()->yes() && !$type->isConstantArray()->yes()) {
				return new ArrayType($type->getIterableKeyType(), $this->generalizeStrings($type->getIterableValueType()));
			}

			return $traverse($type);
		});
	}

}
