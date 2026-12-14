<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierAwareExtension;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\FunctionTypeSpecifyingExtension;
use PHPStan\Type\MixedType;
use function count;
use function str_contains;
use function str_starts_with;
use function substr;

#[AutowiredService]
final class DefinedConstantTypeSpecifyingExtension implements FunctionTypeSpecifyingExtension, TypeSpecifierAwareExtension
{

	private TypeSpecifier $typeSpecifier;

	public function __construct(private ConstantHelper $constantHelper)
	{
	}

	public function setTypeSpecifier(TypeSpecifier $typeSpecifier): void
	{
		$this->typeSpecifier = $typeSpecifier;
	}

	public function isFunctionSupported(
		FunctionReflection $functionReflection,
		FuncCall $node,
		TypeSpecifierContext $context,
	): bool
	{
		return $functionReflection->getName() === 'defined'
			&& count($node->getArgs()) >= 1
			&& $context->true();
	}

	public function specifyTypes(
		FunctionReflection $functionReflection,
		FuncCall $node,
		Scope $scope,
		TypeSpecifierContext $context,
	): SpecifiedTypes
	{
		$name = $node->getArgs()[0]->value;
		$specifiedTypes = new SpecifiedTypes([], []);

		// defined($class . '::NAME') tells that $class::NAME exists
		$classConstFetch = $this->createClassConstFetchFromNameExpr($name);
		if ($classConstFetch !== null) {
			$specifiedTypes = $this->typeSpecifier->create(
				$classConstFetch,
				new MixedType(),
				$context,
				$scope,
			);
		}

		$constantNames = $scope->getType($name)->getConstantStrings();
		if (count($constantNames) !== 1) {
			return $specifiedTypes;
		}

		$expr = $this->constantHelper->createExprFromConstantName($constantNames[0]->getValue());
		if ($expr === null) {
			return $specifiedTypes;
		}

		return $specifiedTypes->unionWith($this->typeSpecifier->create(
			$expr,
			new MixedType(),
			$context,
			$scope,
		));
	}

	/**
	 * Matches $class . '::NAME', "$class::NAME" and sprintf('%s::NAME', $class).
	 */
	private function createClassConstFetchFromNameExpr(Expr $name): ?ClassConstFetch
	{
		$classExpr = null;
		$suffix = null;
		if ($name instanceof Concat && $name->right instanceof String_) {
			$classExpr = $name->left;
			$suffix = $name->right->value;
		} elseif (
			$name instanceof InterpolatedString
			&& count($name->parts) === 2
			&& $name->parts[0] instanceof Expr
			&& $name->parts[1] instanceof InterpolatedStringPart
		) {
			$classExpr = $name->parts[0];
			$suffix = $name->parts[1]->value;
		} elseif (
			$name instanceof FuncCall
			&& $name->name instanceof Name
			&& $name->name->toLowerString() === 'sprintf'
			&& !$name->isFirstClassCallable()
		) {
			$sprintfArgs = $name->getArgs();
			if (
				count($sprintfArgs) === 2
				&& !$sprintfArgs[1]->unpack
				&& $sprintfArgs[0]->value instanceof String_
				&& str_starts_with($sprintfArgs[0]->value->value, '%s::')
				&& !str_contains(substr($sprintfArgs[0]->value->value, 2), '%')
			) {
				$classExpr = $sprintfArgs[1]->value;
				$suffix = substr($sprintfArgs[0]->value->value, 2);
			}
		}

		if ($classExpr === null || !str_starts_with($suffix, '::')) {
			return null;
		}

		$classConstantName = substr($suffix, 2);
		if ($classConstantName === '') {
			return null;
		}

		return new ClassConstFetch($classExpr, new Identifier($classConstantName));
	}

}
