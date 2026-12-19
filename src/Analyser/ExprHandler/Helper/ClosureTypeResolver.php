<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler\Helper;

use Generator;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\NodeFinder;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\Generics\ClosureSignatureInference;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\PerFileAnalysisResettable;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ThrowPoint;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\Callables\SimpleThrowPoint;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\PassedByReference;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NonAcceptingNeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use PHPStan\Type\VoidType;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function in_array;
use function is_string;
use function spl_object_id;

#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../../turbo-ext/src/ClosureTypeResolver.cpp')]
final class ClosureTypeResolver implements PerFileAnalysisResettable
{

	private const PHPSTAN_FREE_VARIABLE_ROOTS_ATTRIBUTE = 'phpstanFreeVariableRoots';

	/**
	 * Per-context resolved closure types, keyed by the closure node. Node
	 * attributes would persist on the parser cache's retained ASTs after the
	 * file's analysis ends - the per-file reset releases the Types and
	 * throw/impure points with the rest of the file's result graph.
	 *
	 * Keyed by the closure node's spl_object_id(), which PHP hands out again
	 * once a node is freed - a closure node built or parsed and dropped
	 * mid-file (a synthetic closure, see TernaryHandler::$capturedResults, or
	 * one an extension or a test walks through NodeScopeResolver) - so each
	 * entry pins the node it was built for and findCachedTypes() answers for
	 * that very node only.
	 *
	 * @var array<int, array{expr: Node\Expr\Closure|ArrowFunction, types: array<string, array{returnType: Type, throwPoints: SimpleThrowPoint[], impurePoints: SimpleImpurePoint[], invalidateExpressions: InvalidateExprNode[], usedVariables: string[]}>}>
	 */
	private array $cachedTypes = [];

	public function __construct(
		private InitializerExprTypeResolver $initializerExprTypeResolver,
		private ContextualClosureParameterResolver $contextualClosureParameterResolver,
		private ClosureSignatureInference $closureSignatureInference,
	)
	{
	}

	public function resetFileAnalysisState(): void
	{
		$this->cachedTypes = [];
	}

	/**
	 * @return array<string, array{returnType: Type, throwPoints: SimpleThrowPoint[], impurePoints: SimpleImpurePoint[], invalidateExpressions: InvalidateExprNode[], usedVariables: string[]}>
	 */
	private function findCachedTypes(Node\Expr\Closure|ArrowFunction $expr): array
	{
		$entry = $this->cachedTypes[spl_object_id($expr)] ?? null;
		if ($entry === null || $entry['expr'] !== $expr) {
			return [];
		}

		return $entry['types'];
	}

	/**
	 * The closure's signature without walking its body: the parameters, typed
	 * like the callable parameter it is passed to, plus the DECLARED return
	 * type. Used at scope ENTRY (enterAnonymousFunction()/enterArrowFunction())
	 * so entering a closure/arrow scope never walks the body - the refined
	 * return type is built afterwards from the body walk's gathered returns
	 * (see ClosureProcessor).
	 */
	public function getShallowClosureType(
		MutatingScope $scope,
		Node\Expr\Closure|ArrowFunction $expr,
		?ExpressionResultStorage $storage = null,
		?Type $passedToType = null,
	): ClosureType
	{
		[$parameters, $isVariadic] = $this->buildParametersAndAcceptors($scope, $expr, $storage, $passedToType);

		return new ClosureType(
			$parameters,
			$scope->getFunctionType($expr->returnType, false, false),
			$isVariadic,
			isStatic: TrinaryLogic::createFromBoolean($expr->static),
		);
	}

	/**
	 * The type a body walk in the same context already built, see
	 * ClosureProcessor::getClosureType(). $passedToType is the one the walk
	 * types the parameters with, its templates renamed by $templateSuffix.
	 *
	 * @param array<string, Type> $byRefUseTypes
	 */
	public function findCachedClosureType(
		MutatingScope $scope,
		Node\Expr\Closure|ArrowFunction $expr,
		?ExpressionResultStorage $storage,
		?Type $passedToType,
		?Type $nativePassedToType,
		array $byRefUseTypes,
		string $templateSuffix,
	): ?ClosureType
	{
		[$parameters, $isVariadic, $callableParameters, , $contextFree] = $this->buildParametersAndAcceptors($scope, $expr, $storage, $passedToType, $nativePassedToType);
		$cachedTypes = $this->findCachedTypes($expr);
		$cacheKey = $this->closureContextCacheKey($scope, $expr, $callableParameters, $parameters) . self::byRefUseTypesCacheKeySuffix($byRefUseTypes);
		if (!array_key_exists($cacheKey, $cachedTypes)) {
			return null;
		}

		return ClosureWalkTemplateTypes::restore($this->createClosureTypeFromCache($scope, $expr, $parameters, $isVariadic, $cachedTypes[$cacheKey], $contextFree), $templateSuffix);
	}

	/**
	 * The callable parameter type a body walk types the closure's parameters
	 * with: the one given, else the one of the call argument being walked -
	 * with the callee's templates renamed by $templateSuffix (see
	 * ClosureWalkTemplateTypes).
	 *
	 * @return array{?Type, ?Type}
	 */
	public function getWalkPassedToTypes(MutatingScope $scope, ?Type $passedToType, string $templateSuffix): array
	{
		$nativePassedToType = null;
		$inFunctionCallsStackCount = count($scope->inFunctionCallsStack);
		if ($passedToType === null && $inFunctionCallsStackCount > 0) {
			[, $inParameter] = $scope->inFunctionCallsStack[$inFunctionCallsStackCount - 1];
			if ($inParameter !== null) {
				$passedToType = $inParameter->getType();
				$nativePassedToType = $inParameter instanceof ExtendedParameterReflection ? $inParameter->getNativeType() : $inParameter->getType();
			}
		}
		if ($passedToType === null) {
			return [null, null];
		}

		return [
			ClosureWalkTemplateTypes::rename($passedToType, $templateSuffix),
			$nativePassedToType !== null ? ClosureWalkTemplateTypes::rename($nativePassedToType, $templateSuffix) : null,
		];
	}

	/** @param array<string, Type> $byRefUseTypes */
	private static function byRefUseTypesCacheKeySuffix(array $byRefUseTypes): string
	{
		$suffix = '';
		foreach ($byRefUseTypes as $name => $byRefUseType) {
			$suffix .= '/&$' . $name . '=' . $byRefUseType->describe(VerbosityLevel::cache());
		}

		return $suffix;
	}

	/**
	 * Constructs a closure type from data the engine already gathered while
	 * walking the body once (see ClosureProcessor::processClosureNode()),
	 * without a second walk. The return/yield expression types are read from
	 * their stored results.
	 *
	 * @param list<array{Node\Stmt\Return_, Scope}> $returnStatements
	 * @param list<array{Yield_|YieldFrom, Scope}> $yieldStatements
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param InternalThrowPoint[] $throwPoints the single body walk's internal throw points
	 * @param ImpurePoint[] $impurePoints already merged (property-assign impure points + statement result impure points)
	 * @param InvalidateExprNode[] $invalidateExpressions
	 * @param array<string, Type> $byRefUseTypes the types the walk entered the by-ref uses with, see ClosureProcessor::getClosureType()
	 */
	public function buildClosureTypeForClosure(
		MutatingScope $scope,
		Node\Expr\Closure $expr,
		array $returnStatements,
		array $yieldStatements,
		array $executionEnds,
		array $throwPoints,
		array $impurePoints,
		array $invalidateExpressions,
		bool $native = false,
		?ExpressionResultStorage $storage = null,
		?Type $passedToType = null,
		?Type $nativePassedToType = null,
		array $byRefUseTypes = [],
	): ClosureType
	{
		[$parameters, $isVariadic, $callableParameters, $nativeCallableParameters, $contextFree] = $this->buildParametersAndAcceptors($scope, $expr, $storage, $passedToType, $nativePassedToType);

		return $this->buildClosureTypeFromClosureWalk(
			$scope,
			$expr,
			$parameters,
			$isVariadic,
			$returnStatements,
			$yieldStatements,
			$executionEnds,
			array_map(static fn (InternalThrowPoint $throwPoint) => $throwPoint->toPublic(), $throwPoints),
			$impurePoints,
			$invalidateExpressions,
			// the flavour-correct key both keeps the native build from clobbering
			// the phpdoc cache slot and lets a later getClosureType() ask on the
			// promoted scope answer from this build instead of re-walking
			$this->closureContextCacheKey(
				$native ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope,
				$expr,
				$native ? $nativeCallableParameters : $callableParameters,
				$parameters,
			) . self::byRefUseTypesCacheKeySuffix($byRefUseTypes),
			$native,
			$storage,
			$contextFree,
		);
	}

	/**
	 * Constructs an arrow function type from data the engine already gathered
	 * while walking the body once (see ClosureProcessor::
	 * processArrowFunctionNode()), without a second walk. The return/yield
	 * expression types are read from their stored results on $arrowScope.
	 *
	 * @param ThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints already merged (property-assign impure points + expression result impure points)
	 * @param InvalidateExprNode[] $invalidateExpressions
	 * @param array<string, Type> $byRefUseTypes
	 */
	public function buildClosureTypeForArrowFunction(
		MutatingScope $scope,
		ArrowFunction $expr,
		MutatingScope $arrowScope,
		array $throwPoints,
		array $impurePoints,
		array $invalidateExpressions,
		bool $native = false,
		?ExpressionResultStorage $storage = null,
		?Type $passedToType = null,
		?Type $nativePassedToType = null,
		array $byRefUseTypes = [],
	): ClosureType
	{
		[$parameters, $isVariadic, $callableParameters, $nativeCallableParameters, $contextFree] = $this->buildParametersAndAcceptors($scope, $expr, $storage, $passedToType, $nativePassedToType);

		$returnType = $this->resolveArrowFunctionReturnType($scope, $arrowScope, $expr, $native, $storage);

		// the flavour-correct key both keeps the native build from clobbering the
		// phpdoc cache slot and lets a later getClosureType() ask on the promoted
		// scope answer from this build instead of re-walking
		return $this->assembleClosureType($scope, $expr, $parameters, $isVariadic, $returnType, $throwPoints, $impurePoints, $invalidateExpressions, [], $this->closureContextCacheKey(
			$native ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope,
			$expr,
			$native ? $nativeCallableParameters : $callableParameters,
			$parameters,
		) . self::byRefUseTypesCacheKeySuffix($byRefUseTypes), $contextFree);
	}

	/**
	 * The cache key of everything this closure's type can depend on: the
	 * free-variable slice of the scope plus the parameter types the caller
	 * feeds in - array_map style callers type the same closure node per
	 * element through the callable parameters.
	 *
	 * @param array<ParameterReflection>|null $callableParameters
	 * @param array<ParameterReflection> $parameters
	 */
	private function closureContextCacheKey(MutatingScope $scope, Node\Expr\Closure|ArrowFunction $expr, ?array $callableParameters, array $parameters): string
	{
		$parts = [];
		foreach ($callableParameters ?? $parameters as $parameter) {
			$parts[] = $parameter->getType()->describe(VerbosityLevel::cache());
		}

		// a closure whose body creates an unresolved template argument has the
		// same key in both passes of the enclosing body; the resolutions installed
		// for the second pass change its type
		$frame = $scope->getCurrentTemplateArgumentFrame();

		return $scope->getClosureScopeCacheKey($this->freeVariableRoots($expr)) . '/' . implode('|', $parts) . ($scope->nativeTypesPromoted ? '/native' : '/phpdoc')
			. ($frame !== null ? $frame->getResolutionCacheKeySuffix() : '');
	}

	/**
	 * The expression roots this closure's type can read from the enclosing
	 * scope - null when the body accesses variables dynamically and the
	 * whole scope must key the cache.
	 *
	 * @return list<string>|null
	 */
	private function freeVariableRoots(Node\Expr\Closure|ArrowFunction $expr): ?array
	{
		/** @var list<string>|false|null $cached */
		$cached = $expr->getAttribute(self::PHPSTAN_FREE_VARIABLE_ROOTS_ATTRIBUTE, false);
		if ($cached !== false) {
			return $cached;
		}

		$roots = [];
		if (!$expr->static) {
			$roots['$this'] = true;
		}

		if ($expr instanceof Node\Expr\Closure) {
			foreach ($expr->uses as $use) {
				if (!is_string($use->var->name)) {
					$expr->setAttribute(self::PHPSTAN_FREE_VARIABLE_ROOTS_ATTRIBUTE, null);
					return null;
				}
				$roots['$' . $use->var->name] = true;
			}
		} else {
			$paramNames = [];
			foreach ($expr->params as $param) {
				if (!($param->var instanceof Node\Expr\Variable) || !is_string($param->var->name)) {
					continue;
				}

				$paramNames['$' . $param->var->name] = true;
			}
			$finder = new NodeFinder();
			foreach ($finder->findInstanceOf([$expr->expr], Node\Expr\Variable::class) as $variable) {
				if (!is_string($variable->name)) {
					$expr->setAttribute(self::PHPSTAN_FREE_VARIABLE_ROOTS_ATTRIBUTE, null);
					return null;
				}
				$name = '$' . $variable->name;
				if (isset($paramNames[$name])) {
					continue;
				}
				$roots[$name] = true;
			}
			foreach ($finder->findInstanceOf([$expr->expr], Node\Expr\FuncCall::class) as $call) {
				if ($call->name instanceof Node\Name && in_array($call->name->toLowerString(), ['compact', 'extract', 'get_defined_vars'], true)) {
					$expr->setAttribute(self::PHPSTAN_FREE_VARIABLE_ROOTS_ATTRIBUTE, null);
					return null;
				}
			}
		}

		$rootList = array_keys($roots);
		$expr->setAttribute(self::PHPSTAN_FREE_VARIABLE_ROOTS_ATTRIBUTE, $rootList);

		return $rootList;
	}

	/**
	 * Reads the type of a gathered/argument expression from its stored result
	 * (the walk that produced it), the scope only when no storage is available
	 * (a rule-facing bridge ask).
	 */
	private function readExprType(?ExpressionResultStorage $storage, Node\Expr $expr, MutatingScope $readScope, bool $native): Type
	{
		$result = $storage?->findExpressionResult($expr);
		if ($result !== null) {
			return $native ? $result->getNativeType() : $result->getType();
		}

		return $readScope->getType($expr);
	}

	/**
	 * @param list<NativeParameterReflection> $parameters
	 * @param list<array{Node\Stmt\Return_, Scope}> $returnStatements
	 * @param list<array{Yield_|YieldFrom, Scope}> $yieldStatements
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param ThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints
	 * @param InvalidateExprNode[] $invalidateExpressions
	 */

	private function buildClosureTypeFromClosureWalk(
		MutatingScope $scope,
		Node\Expr\Closure $expr,
		array $parameters,
		bool $isVariadic,
		array $returnStatements,
		array $yieldStatements,
		array $executionEnds,
		array $throwPoints,
		array $impurePoints,
		array $invalidateExpressions,
		?string $cacheKey = null,
		bool $native = false,
		?ExpressionResultStorage $storage = null,
		bool $contextFree = false,
	): ClosureType
	{
		$onlyNeverExecutionEnds = $this->deriveOnlyNeverExecutionEnds($executionEnds);

		// like resolveArrowFunctionReturnType(): the single walk stored both
		// flavours on the gathered scopes, so the native flavour just reads the
		// stored native types - no second body walk on the promoted scope
		$returnTypes = [];
		$hasNull = false;
		foreach ($returnStatements as [$returnNode, $returnScope]) {
			if ($returnNode->expr === null) {
				$hasNull = true;
				continue;
			}

			$readScope = $returnScope->toWalkScope();
			if ($native) {
				$readScope = $readScope->doNotTreatPhpDocTypesAsCertain();
			}
			$returnTypes[] = $this->readExprType($storage, $returnNode->expr, $readScope, $native);
		}

		if (count($returnTypes) === 0) {
			if ($onlyNeverExecutionEnds === true && !$hasNull) {
				$returnType = new NonAcceptingNeverType();
			} else {
				$returnType = new VoidType();
			}
		} else {
			if ($onlyNeverExecutionEnds === true) {
				$returnTypes[] = new NonAcceptingNeverType();
			}
			if ($hasNull) {
				$returnTypes[] = new NullType();
			}
			$returnType = TypeCombinator::union(...$returnTypes);
		}

		if (count($yieldStatements) > 0) {
			$keyTypes = [];
			$valueTypes = [];
			foreach ($yieldStatements as [$yieldNode, $yieldScope]) {
				$readScope = $yieldScope->toWalkScope();
				if ($native) {
					$readScope = $readScope->doNotTreatPhpDocTypesAsCertain();
				}
				if ($yieldNode instanceof Yield_) {
					if ($yieldNode->key === null) {
						$keyTypes[] = new IntegerType();
					} else {
						$keyTypes[] = $this->readExprType($storage, $yieldNode->key, $readScope, $native);
					}

					if ($yieldNode->value === null) {
						$valueTypes[] = new NullType();
					} else {
						$valueTypes[] = $this->readExprType($storage, $yieldNode->value, $readScope, $native);
					}

					continue;
				}

				$yieldFromType = $this->readExprType($storage, $yieldNode->expr, $readScope, $native);
				$keyTypes[] = $readScope->getIterableKeyType($yieldFromType);
				$valueTypes[] = $readScope->getIterableValueType($yieldFromType);
			}

			$returnType = new GenericObjectType(Generator::class, [
				TypeCombinator::union(...$keyTypes),
				TypeCombinator::union(...$valueTypes),
				new MixedType(),
				$returnType,
			]);
		} else {
			if ($expr->returnType !== null) {
				$nativeReturnType = $scope->getFunctionType($expr->returnType, false, false);
				$returnType = MutatingScope::intersectButNotNever($nativeReturnType, $returnType);
			}
		}

		$usedVariables = [];
		foreach ($expr->uses as $use) {
			if (!is_string($use->var->name)) {
				continue;
			}

			$usedVariables[] = $use->var->name;
		}

		$hasByRefUse = false;
		foreach ($expr->uses as $use) {
			if (!$use->byRef) {
				continue;
			}

			$hasByRefUse = true;
			// a call may write the variable: forget what is known about
			// expressions reading it, such as count() of it or a comparison verdict
			$invalidateExpressions[] = new InvalidateExprNode($use->var);
		}
		if ($hasByRefUse) {
			$impurePoints[] = new ImpurePoint(
				$scope,
				$expr,
				'functionCall',
				'call to a Closure with by-ref use',
				true,
			);
		}

		return $this->assembleClosureType($scope, $expr, $parameters, $isVariadic, $returnType, $throwPoints, $impurePoints, $invalidateExpressions, $usedVariables, $cacheKey, $contextFree);
	}

	private function resolveArrowFunctionReturnType(
		MutatingScope $scope,
		MutatingScope $arrowScope,
		ArrowFunction $expr,
		bool $native = false,
		?ExpressionResultStorage $storage = null,
	): Type
	{
		// Unlike a closure (whose native type equals its phpdoc type), an arrow
		// function's native return type is the body expression's native type
		// (e.g. fn () => methodReturningPositiveInt() is Closure(): int natively,
		// Closure(): int<1, max> in phpdoc). The body was already processed in the
		// single walk, so the native flavour just reads the stored native types off
		// the same arrowScope - no second walk.
		$readScope = $native ? $arrowScope->doNotTreatPhpDocTypesAsCertain() : $arrowScope;

		if ($expr->expr instanceof Yield_ || $expr->expr instanceof YieldFrom) {
			$yieldNode = $expr->expr;

			if ($yieldNode instanceof Yield_) {
				if ($yieldNode->key === null) {
					$keyType = new IntegerType();
				} else {
					$keyType = $this->readExprType($storage, $yieldNode->key, $readScope, $native);
				}

				if ($yieldNode->value === null) {
					$valueType = new NullType();
				} else {
					$valueType = $this->readExprType($storage, $yieldNode->value, $readScope, $native);
				}
			} else {
				$yieldFromType = $this->readExprType($storage, $yieldNode->expr, $readScope, $native);
				$keyType = $readScope->getIterableKeyType($yieldFromType);
				$valueType = $readScope->getIterableValueType($yieldFromType);
			}

			return new GenericObjectType(Generator::class, [
				$keyType,
				$valueType,
				new MixedType(),
				new VoidType(),
			]);
		}

		// prefer the stored result of the single body walk - it carries the
		// extension-resolved type (dynamic return type extensions), which a
		// scope re-pricing of the body expression would not consult. The
		// flavour follows the read scope: a native build promotes it (either
		// via $native or by walking on an already-promoted scope).
		$storedBodyResult = $storage?->findExpressionResult($expr->expr);
		if ($storedBodyResult !== null) {
			$returnType = $storedBodyResult->getKeepVoidType($readScope->nativeTypesPromoted);
		} else {
			$returnType = $readScope->getKeepVoidType($expr->expr);
		}
		if ($expr->returnType !== null) {
			$nativeReturnType = $scope->getFunctionType($expr->returnType, false, false);
			$returnType = MutatingScope::intersectButNotNever($nativeReturnType, $returnType);
		}

		return $returnType;
	}

	/**
	 * Whether every execution end of the closure body is a "never" terminator
	 * (throw/exit) rather than a return: false once a return (or non-terminating
	 * end) is seen.
	 *
	 * The walk emits an execution end where the body's statement list ends, so
	 * with none every path left the body before its last statement - through a
	 * return, gathered separately, or through a "never" terminator.
	 *
	 * @param list<ExecutionEndNode> $executionEnds
	 */
	private function deriveOnlyNeverExecutionEnds(array $executionEnds): ?bool
	{
		if ($executionEnds === []) {
			return true;
		}

		$onlyNeverExecutionEnds = null;
		foreach ($executionEnds as $node) {
			if ($node->getStatementResult()->isAlwaysTerminating()) {
				foreach ($node->getStatementResult()->getExitPoints() as $exitPoint) {
					if ($exitPoint->getStatement() instanceof Node\Stmt\Return_) {
						$onlyNeverExecutionEnds = false;
						continue;
					}

					if ($onlyNeverExecutionEnds === null) {
						$onlyNeverExecutionEnds = true;
					}

					break;
				}

				if (count($node->getStatementResult()->getExitPoints()) === 0) {
					if ($onlyNeverExecutionEnds === null) {
						$onlyNeverExecutionEnds = true;
					}
				}
			} else {
				$onlyNeverExecutionEnds = false;
			}
		}

		return $onlyNeverExecutionEnds;
	}

	/**
	 * The declared signature's parameters, independent of the body walk and of
	 * the call site.
	 *
	 * @return array{list<NativeParameterReflection>, bool}
	 */
	private function buildDeclaredParameters(MutatingScope $scope, Node\Expr\Closure|ArrowFunction $expr): array
	{
		$parameters = [];
		$isVariadic = false;
		$firstOptionalParameterIndex = null;
		foreach ($expr->params as $i => $param) {
			$isOptionalCandidate = $param->default !== null || $param->variadic;

			if ($isOptionalCandidate) {
				if ($firstOptionalParameterIndex === null) {
					$firstOptionalParameterIndex = $i;
				}
			} else {
				$firstOptionalParameterIndex = null;
			}
		}

		foreach ($expr->params as $i => $param) {
			if ($param->variadic) {
				$isVariadic = true;
			}
			if (!$param->var instanceof Variable || !is_string($param->var->name)) {
				throw new ShouldNotHappenException();
			}
			$parameters[] = new NativeParameterReflection(
				$param->var->name,
				$firstOptionalParameterIndex !== null && $i >= $firstOptionalParameterIndex,
				$scope->getFunctionType($param->type, $scope->isParameterValueNullable($param), false),
				$param->byRef
					? PassedByReference::createCreatesNewVariable()
					: PassedByReference::createNo(),
				$param->variadic,
				// a default is a constant expression - price it without a scope
				// walk, the same way parameter defaults are priced elsewhere
				$param->default !== null ? $this->initializerExprTypeResolver->getType($param->default, InitializerExprContext::fromScope($scope)) : null,
			);
		}

		return [$parameters, $isVariadic];
	}

	/**
	 * The closure's declared signature: the parameters as written plus the
	 * DECLARED return type - no invocation-argument inference, no body walk.
	 * The call handler walks an immediately invoked closure's arguments on it
	 * before the closure itself, whose untyped parameters they then type.
	 */
	public function getDeclaredClosureType(MutatingScope $scope, Node\Expr\Closure|ArrowFunction $expr): ClosureType
	{
		[$parameters, $isVariadic] = $this->buildDeclaredParameters($scope, $expr);

		return new ClosureType(
			$parameters,
			$scope->getFunctionType($expr->returnType, false, false),
			$isVariadic,
			isStatic: TrinaryLogic::createFromBoolean($expr->static),
		);
	}

	/**
	 * Builds the closure/arrow function's declared parameters (independent of the
	 * body walk) and the callable parameter acceptors derived from the call site.
	 *
	 * The last element tells whether nothing types the closure where it is
	 * written - its signature is then inferred from its usages (see
	 * ClosureSignatureInference) and the parameters reflect that.
	 *
	 * @return array{list<NativeParameterReflection>, bool, ParameterReflection[]|null, ParameterReflection[]|null, bool}
	 */
	private function buildParametersAndAcceptors(
		MutatingScope $scope,
		Node\Expr\Closure|ArrowFunction $expr,
		?ExpressionResultStorage $storage = null,
		?Type $passedToType = null,
		?Type $nativePassedToType = null,
	): array
	{
		[$parameters, $isVariadic] = $this->buildDeclaredParameters($scope, $expr);
		$inFunctionCallsStackCount = count($scope->inFunctionCallsStack);
		if ($passedToType === null && $inFunctionCallsStackCount > 0) {
			[, $inParameter] = $scope->inFunctionCallsStack[$inFunctionCallsStackCount - 1];
			if ($inParameter !== null) {
				$passedToType = $inParameter->getType();
				$nativePassedToType = $inParameter instanceof ExtendedParameterReflection ? $inParameter->getNativeType() : $inParameter->getType();
			}
		}
		$parameterTypes = $this->contextualClosureParameterResolver->resolve($scope, $expr, $storage, $passedToType, $nativePassedToType);
		$contextFree = $passedToType === null && !$this->contextualClosureParameterResolver->hasOwnContext($expr);
		if ($contextFree) {
			$parameters = $this->closureSignatureInference->getSignatureParameters($scope, $expr, $parameters);
		}

		return [$parameters, $isVariadic, $parameterTypes->parameters, $parameterTypes->nativeParameters, $contextFree];
	}

	/**
	 * @param list<NativeParameterReflection> $parameters
	 * @param array{returnType: Type, throwPoints: SimpleThrowPoint[], impurePoints: SimpleImpurePoint[], invalidateExpressions: InvalidateExprNode[], usedVariables: string[]} $cachedClosureData
	 */
	private function createClosureTypeFromCache(
		MutatingScope $scope,
		Node\Expr\Closure|ArrowFunction $expr,
		array $parameters,
		bool $isVariadic,
		array $cachedClosureData,
		bool $contextFree,
	): ClosureType
	{
		$mustUseReturnValue = TrinaryLogic::createNo();
		foreach ($expr->attrGroups as $attrGroup) {
			foreach ($attrGroup->attrs as $attr) {
				if ($attr->name->toLowerString() === 'nodiscard') {
					$mustUseReturnValue = TrinaryLogic::createYes();
					break;
				}
			}
		}

		return new ClosureType(
			$parameters,
			$contextFree ? $this->closureSignatureInference->getSignatureReturnType($scope, $expr, $cachedClosureData['returnType']) : $cachedClosureData['returnType'],
			$isVariadic,
			TemplateTypeMap::createEmpty(),
			TemplateTypeMap::createEmpty(),
			TemplateTypeVarianceMap::createEmpty(),
			throwPoints: $cachedClosureData['throwPoints'],
			impurePoints: $cachedClosureData['impurePoints'],
			invalidateExpressions: $cachedClosureData['invalidateExpressions'],
			usedVariables: $cachedClosureData['usedVariables'],
			acceptsNamedArguments: TrinaryLogic::createYes(),
			mustUseReturnValue: $mustUseReturnValue,
			isStatic: TrinaryLogic::createFromBoolean($expr->static),
			byRefUseTypes: $contextFree ? $this->closureSignatureInference->getByRefUseMarkers($scope, $expr) : [],
			thisMarker: $contextFree ? $this->closureSignatureInference->getThisMarker($scope, $expr) : null,
		);
	}

	/**
	 * Constructs the final ClosureType from the resolved return type and the
	 * gathered throw/impure/invalidate points. Adds the by-ref-parameter impure
	 * point, populates the per-scope phpdoc-type cache (closures only), and
	 * resolves the #[NoDiscard] attribute.
	 *
	 * @param list<NativeParameterReflection> $parameters
	 * @param ThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints
	 * @param InvalidateExprNode[] $invalidateExpressions
	 * @param string[] $usedVariables
	 */
	private function assembleClosureType(
		MutatingScope $scope,
		Node\Expr\Closure|ArrowFunction $expr,
		array $parameters,
		bool $isVariadic,
		Type $returnType,
		array $throwPoints,
		array $impurePoints,
		array $invalidateExpressions,
		array $usedVariables,
		?string $cacheKey = null,
		bool $contextFree = false,
	): ClosureType
	{
		foreach ($parameters as $parameter) {
			if ($parameter->passedByReference()->no()) {
				continue;
			}

			$impurePoints[] = new ImpurePoint(
				$scope,
				$expr,
				'functionCall',
				'call to a Closure with by-ref parameter',
				true,
			);
		}

		$throwPointsForClosureType = array_map(static fn (ThrowPoint $throwPoint) => $throwPoint->isExplicit() ? SimpleThrowPoint::createExplicit($throwPoint->getType(), $throwPoint->canContainAnyThrowable()) : SimpleThrowPoint::createImplicit(), $throwPoints);
		$impurePointsForClosureType = array_map(static fn (ImpurePoint $impurePoint) => new SimpleImpurePoint($impurePoint->getIdentifier(), $impurePoint->getDescription(), $impurePoint->isCertain()), $impurePoints);

		$cachedTypes = $this->findCachedTypes($expr);
		$cacheKey ??= $this->closureContextCacheKey($scope, $expr, null, $parameters);
		$cachedTypes[$cacheKey] = [
			'returnType' => $returnType,
			'throwPoints' => $throwPointsForClosureType,
			'impurePoints' => $impurePointsForClosureType,
			'invalidateExpressions' => $invalidateExpressions,
			'usedVariables' => $usedVariables,
		];
		$this->cachedTypes[spl_object_id($expr)] = ['expr' => $expr, 'types' => $cachedTypes];

		$mustUseReturnValue = TrinaryLogic::createNo();
		foreach ($expr->attrGroups as $attrGroup) {
			foreach ($attrGroup->attrs as $attr) {
				if ($attr->name->toLowerString() === 'nodiscard') {
					$mustUseReturnValue = TrinaryLogic::createYes();
					break;
				}
			}
		}

		return new ClosureType(
			$parameters,
			$contextFree ? $this->closureSignatureInference->getSignatureReturnType($scope, $expr, $returnType) : $returnType,
			$isVariadic,
			TemplateTypeMap::createEmpty(),
			TemplateTypeMap::createEmpty(),
			TemplateTypeVarianceMap::createEmpty(),
			throwPoints: $throwPointsForClosureType,
			impurePoints: $impurePointsForClosureType,
			invalidateExpressions: $invalidateExpressions,
			usedVariables: $usedVariables,
			acceptsNamedArguments: TrinaryLogic::createYes(),
			mustUseReturnValue: $mustUseReturnValue,
			isStatic: TrinaryLogic::createFromBoolean($expr->static),
			byRefUseTypes: $contextFree ? $this->closureSignatureInference->getByRefUseMarkers($scope, $expr) : [],
			thisMarker: $contextFree ? $this->closureSignatureInference->getThisMarker($scope, $expr) : null,
		);
	}

}
