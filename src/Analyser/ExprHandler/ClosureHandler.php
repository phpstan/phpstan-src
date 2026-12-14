<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ClosureProcessor;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\ExprHandler\Helper\ClosureTypeResolver;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\Generics\ClosureSignatureInference;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyTypes;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\Expr\ClosureByRefUseExpr;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ClosureType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use function array_keys;
use function is_string;

/**
 * @implements ExprHandler<Closure>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ClosureHandler.cpp')]
final class ClosureHandler implements ExprHandler
{

	public function __construct(
		private ClosureTypeResolver $closureTypeResolver,
		private ExpressionResultFactory $expressionResultFactory,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		private ClosureProcessor $closureProcessor,
		private ClosureSignatureInference $closureSignatureInference,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof Closure;
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$processClosureResult = $this->closureProcessor->processClosureNode($nodeScopeResolver, $stmt, $expr, $scope, $storage, $nodeCallback, $context, $context->getPassedToType(), $context->getNativePassedToType());

		// A plain typeCallback recursing through getClosureType() would re-walk
		// the body each getType() ask before the cache populates and hang;
		// ExpressionResult excludes closures from its tracked-type early return.
		// Compute the ClosureType once here and store it as an eager value.
		//
		// The phpdoc flavour is built from the returns/yields the single body walk
		// in processClosureNode() already gathered, without a second walk.
		//
		// A closure carries no @param/@return of its own, and its native type
		// resolves the body the same way its phpdoc type does (a closure's native
		// type equals its phpdoc type - e.g. a closure returning a positive-int
		// method is Closure(): int<1, max> in both flavours). So the native
		// flavour reuses the phpdoc ClosureType - no native walk.
		$type = $this->closureTypeResolver->buildClosureTypeForClosure(
			$scope,
			$expr,
			$processClosureResult->getGatheredReturnStatements(),
			$processClosureResult->getGatheredYieldStatements(),
			$processClosureResult->getExecutionEnds(),
			$processClosureResult->getThrowPoints(),
			$processClosureResult->getClosureTypeImpurePoints(),
			$processClosureResult->getInvalidateExpressions(),
			false,
			$storage,
			$context->getPassedToType(),
			$context->getNativePassedToType(),
		);
		$resultScope = $processClosureResult->applyByRefUseScope($processClosureResult->getScope());
		if (!$this->closureSignatureInference->analysesClosureInvocations($scope)) {
			$byRefUseExitTypes = $processClosureResult->getByRefUseExitTypes();
			$type = self::withByRefUseExitTypes($type, $byRefUseExitTypes);
			foreach (array_keys($byRefUseExitTypes) as $name) {
				$resultScope = $resultScope->assignExpression(new ClosureByRefUseExpr($name), new MixedType(), new MixedType());
			}
		}
		$nativeType = $type;

		return $this->expressionResultFactory->create(
			$resultScope->addTemplateArgumentConstraints($this->closureSignatureInference->collectSites($scope, $type)),
			beforeScope: $scope,
			expr: $expr,
			variableFlow: self::getVariableFlow($expr),
			hasYield: false,
			isAlwaysTerminating: false,
			throwPoints: [],
			impurePoints: [],
			specifyTypesCallback: fn (TypeSpecifierContext $c, bool $nativeTypesPromoted) => $this->defaultNarrowingHelper->specifyDefaultTypes($expr, $c),
			type: $type,
			nativeType: $nativeType,
			typeCallback: null,
			dependencies: Dependencies::merge($processClosureResult->getDependencies(), Dependencies::create($scope->getFile(), DependencyTypes::ofClosureType($type, $scope, $expr))),
		);
	}

	/**
	 * A closure created where its invocations are not analysed (see
	 * ClosureSignatureInference::analysesClosureInvocations()) keeps its by-ref
	 * variables at the fixpoint of any number of invocations from its creation.
	 * Its type carries what an invocation leaves them as, so that the call
	 * widens them back, undoing what was narrowed since
	 * (FuncCallHandler::processByRefInvocations()). The call widens only a
	 * variable the scope still tracks a ClosureByRefUseExpr of: one of the same
	 * name in another function, or created after an unset(), is not the one the
	 * closure writes to.
	 *
	 * @param array<string, Type> $byRefUseExitTypes
	 */
	private static function withByRefUseExitTypes(ClosureType $type, array $byRefUseExitTypes): ClosureType
	{
		if ($byRefUseExitTypes === []) {
			return $type;
		}

		return new ClosureType(
			$type->getParameters(),
			$type->getReturnType(),
			$type->isVariadic(),
			$type->getTemplateTypeMap(),
			$type->getResolvedTemplateTypeMap(),
			$type->getCallSiteVarianceMap(),
			$type->getTemplateTags(),
			$type->getThrowPoints(),
			$type->getImpurePoints(),
			$type->getInvalidateExpressions(),
			$type->getUsedVariables(),
			$type->acceptsNamedArguments(),
			$type->mustUseReturnValue(),
			$type->getAsserts(),
			$type->isStaticClosure(),
			$byRefUseExitTypes,
			$type->getOrigin(),
			$type->getThisMarker(),
		);
	}

	public static function getVariableFlow(Closure $expr): ?VariableFlow
	{
		$uses = [];
		foreach ($expr->uses as $use) {
			if (!is_string($use->var->name)) {
				continue;
			}

			$uses[] = $use->byRef ? VariableFlow::escape($use->var->name) : VariableFlow::read($use->var->name);
		}
		return VariableFlow::sequence(...$uses);
	}

}
