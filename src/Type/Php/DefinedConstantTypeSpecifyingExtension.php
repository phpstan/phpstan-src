<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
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
use function array_slice;
use function count;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

#[AutowiredService]
final class DefinedConstantTypeSpecifyingExtension implements FunctionTypeSpecifyingExtension, TypeSpecifierAwareExtension
{

	private const CLASS_PLACEHOLDER = "\0class\0";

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
		$classConstFetch = $this->createClassConstFetchFromNameExpr($name, $scope);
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
	 * Finds the expression that names the class in $class . '::NAME', "$class::NAME",
	 * sprintf('%s::NAME', $class) and similar: each candidate is replaced with a
	 * placeholder and the scope tells whether the name becomes placeholder::NAME.
	 * The synthetic nodes get no attributes, so they do not share the cached
	 * printed key of the nodes they replace.
	 */
	private function createClassConstFetchFromNameExpr(Expr $name, Scope $scope): ?ClassConstFetch
	{
		$placeholder = new String_(self::CLASS_PLACEHOLDER);
		$candidates = [];
		if ($name instanceof Concat) {
			$candidates[] = [$name->left, new Concat($placeholder, $name->right)];
		} elseif ($name instanceof InterpolatedString && $name->parts[0] instanceof Expr) {
			$parts = $name->parts;
			$parts[0] = $placeholder;
			$candidates[] = [$name->parts[0], new InterpolatedString($parts)];
		} elseif ($name instanceof FuncCall && !$name->isFirstClassCallable()) {
			$args = $name->getArgs();
			foreach ($args as $i => $arg) {
				if ($arg->unpack) {
					continue;
				}

				$candidates[] = [$arg->value, new FuncCall($name->name, [
					...array_slice($args, 0, $i),
					new Arg($placeholder, name: $arg->name),
					...array_slice($args, $i + 1),
				])];
			}
		}

		$prefix = self::CLASS_PLACEHOLDER . '::';
		foreach ($candidates as [$classExpr, $replacedName]) {
			$constantNames = $scope->getType($replacedName)->getConstantStrings();
			if (count($constantNames) !== 1 || !str_starts_with($constantNames[0]->getValue(), $prefix)) {
				continue;
			}

			$classConstantName = substr($constantNames[0]->getValue(), strlen($prefix));
			if ($classConstantName === '' || str_contains($classConstantName, self::CLASS_PLACEHOLDER)) {
				continue;
			}

			return new ClassConstFetch($classExpr, new Identifier($classConstantName));
		}

		return null;
	}

}
