<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ArgsResult;
use PHPStan\Analyser\ArgumentsHandler;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\ConditionalTypeResolver;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\ExprHandler\Helper\DynamicReturnTypeStoragePrimer;
use PHPStan\Analyser\ExprHandler\Helper\EarlyTerminatingCallHelper;
use PHPStan\Analyser\ExprHandler\Helper\MethodCallReturnTypeHelper;
use PHPStan\Analyser\ExprHandler\Helper\MethodThrowPointHelper;
use PHPStan\Analyser\Generics\ClosureSignatureInference;
use PHPStan\Analyser\Generics\FlowSensitiveReads;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\PreservedProperties\PreservedPropertiesResolver;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyTypes;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\Expr\AlwaysRememberedExpr;
use PHPStan\Node\InvalidateExprNode;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\SideEffects;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\DynamicSideEffectsExtensionRegistry;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StaticTypeFactory;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function array_merge;
use function count;
use function strtolower;

/**
 * @implements ExprHandler<MethodCall>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/MethodCallHandler.cpp')]
final class MethodCallHandler implements ExprHandler
{

	public function __construct(
		private MethodCallReturnTypeHelper $methodCallReturnTypeHelper,
		private MethodThrowPointHelper $methodThrowPointHelper,
		private ReflectionProvider $reflectionProvider,
		#[AutowiredParameter]
		private bool $rememberPossiblyImpureFunctionValues,
		private ExpressionResultFactory $expressionResultFactory,
		private TypeSpecifier $typeSpecifier,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		private DynamicReturnTypeStoragePrimer $storagePrimer,
		private EarlyTerminatingCallHelper $earlyTerminatingHelper,
		private ArgumentsHandler $argumentsHandler,
		private PreservedPropertiesResolver $preservedPropertiesResolver,
		private DynamicSideEffectsExtensionRegistry $dynamicSideEffectsExtensionRegistry,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof MethodCall && !$expr->isPartialFunctionApplication();
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$beforeScope = $scope;
		$originalScope = $scope;
		if (
			($expr->var instanceof Expr\Closure || $expr->var instanceof Expr\ArrowFunction)
			&& $expr->name instanceof Identifier
			&& strtolower($expr->name->name) === 'call'
			&& isset($expr->getArgs()[0])
		) {
			// process the new-$this argument as a read so enterClosureCall() consumes
			// its stored ExpressionResult instead of reading the unprocessed node via
			// Scope::getType(). processArgs() below processes it again as call()'s first
			// argument; the NoopNodeCallback here avoids a duplicate node-callback.
			$newThisResult = $nodeScopeResolver->processExprNode($stmt, $expr->getArgs()[0]->value, $scope, $storage, new NoopNodeCallback(), $context->enterDeep()->withoutTemplateArgumentResolution());
			$closureCallScope = $scope->enterClosureCall(
				$newThisResult->getType(),
				$newThisResult->getNativeType(),
			);
		}

		$varResult = $nodeScopeResolver->processExprNode($stmt, $expr->var, $closureCallScope ?? $scope, $storage, $nodeCallback, $context->enterDeep());
		$hasYield = $varResult->hasYield();
		$throwPoints = $varResult->getThrowPoints();
		$impurePoints = $varResult->getImpurePoints();
		$isAlwaysTerminating = $varResult->isAlwaysTerminating();
		$scope = $varResult->getScope();
		if (isset($closureCallScope)) {
			$scope = $scope->restoreOriginalScopeAfterClosureBind($originalScope);
		}
		if ($nodeScopeResolver->observingTemplateArgumentFrame($scope) !== null) {
			// a method of a closure - __invoke(), call(), bindTo() - runs it or
			// hands it on where nothing follows its signature
			$scope = $scope->addTemplateArgumentConstraints(ClosureSignatureInference::collectEscapes($varResult->getType()));
		}
		$parametersAcceptor = null;
		$variants = [];
		$namedArgumentsVariants = null;
		$methodReflection = null;
		$nameResult = null;
		// the var was processed above as the receiver; read its already-computed
		// result instead of re-walking via Scope::getType().
		$calledOnType = $varResult->getType();
		// A plain call that is a link in a nullsafe chain may never run: the chain
		// short-circuits to null before the arguments are evaluated and before any
		// of the call's effects happen. NullsafeMethodCallHandler does the same for
		// the `?->` it owns; here the `?->` sits below a plain `->`.
		$mayShortCircuit = $varResult->containsNullsafe() && TypeCombinator::containsNull($calledOnType);
		// A call configured as early-terminating never returns: give it an explicit
		// never so the statement's exit point follows from the result type, instead of
		// NodeScopeResolver re-deriving it via Scope::getType().
		$isEarlyTerminating = !$mayShortCircuit
			&& $expr->name instanceof Identifier
			&& $this->earlyTerminatingHelper->isEarlyTerminatingMethodCall($expr->name->name, $calledOnType);
		$isAlwaysTerminating = $isAlwaysTerminating || $isEarlyTerminating;
		if ($expr->name instanceof Identifier) {
			$methodName = $expr->name->name;
			$methodReflection = $scope->getMethodReflection($calledOnType, $methodName);
			if ($methodReflection !== null) {
				$variants = $methodReflection->getVariants();
				$namedArgumentsVariants = $methodReflection->getNamedArgumentsVariants();
				// A structural acceptor (names/positions/variadic) drives argument
				// normalization, the impure point and the throw point - generics are
				// resolved type-driven by processArgs() into $resolvedParametersAcceptor.
				$parametersAcceptor = ParametersAcceptorSelector::combineVariantsForNormalization($expr->getArgs(), $variants, $namedArgumentsVariants);
			}
		} else {
			$nameResult = $nodeScopeResolver->processExprNode($stmt, $expr->name, $scope, $storage, $nodeCallback, $context->enterDeep());
			$hasYield = $hasYield || $nameResult->hasYield();
			$throwPoints = array_merge($throwPoints, $nameResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $nameResult->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $nameResult->isAlwaysTerminating();
			$scope = $nameResult->getScope();
		}

		$normalizedExpr = $expr;
		if ($parametersAcceptor !== null) {
			$normalizedExpr = ArgumentsNormalizer::reorderMethodArguments($parametersAcceptor, $expr) ?? $expr;
			$returnType = $parametersAcceptor->getReturnType();
			$isAlwaysTerminating = $isAlwaysTerminating || (!$mayShortCircuit && $returnType instanceof NeverType && $returnType->isExplicit());
		}

		$scopeBeforeArgs = $scope;
		if ($parametersAcceptor !== null && $context->getInAssignRightSideExpr() === $expr) {
			$context = $context->enterAssignRightSideCallArgs($parametersAcceptor);
		}
		$argsResult = $this->argumentsHandler->processArgs(
			$nodeScopeResolver,
			$stmt,
			$methodReflection,
			$methodReflection !== null ? $scope->getNakedMethod($calledOnType, $methodReflection->getName()) : null,
			$variants,
			$namedArgumentsVariants,
			$normalizedExpr,
			$scope,
			$storage,
			$nodeCallback,
			$context,
		);
		$resolvedParametersAcceptor = $argsResult->getResolvedParametersAcceptor();
		$scope = $argsResult->getScope();
		$this->argumentsHandler->processDroppedArgs($nodeScopeResolver, $stmt, $expr, $normalizedExpr, $scope, $storage, $context);

		// the side effects of this call when an extension describes them,
		// instead of the ones of the method reflection
		$callSideEffects = null;
		if ($methodReflection !== null) {
			// created after the args were processed - the pure-unless-callable-
			// is-impure parameters read an argument's type, which is only
			// available once its result is stored
			$callSideEffects = $this->dynamicSideEffectsExtensionRegistry->getMethodCallSideEffects($methodReflection, $normalizedExpr, $scope);
			$impurePoint = SimpleImpurePoint::createFromVariant($methodReflection, $parametersAcceptor, $scope, $expr->getArgs(), $callSideEffects);
			if ($impurePoint !== null) {
				$impurePoints[] = new ImpurePoint($scopeBeforeArgs, $expr, $impurePoint->getIdentifier(), $impurePoint->getDescription(), $impurePoint->isCertain(), $impurePoint->getSideEffects());
			}
		} else {
			$impurePoints[] = new ImpurePoint(
				$scopeBeforeArgs,
				$expr,
				'methodCall',
				'call to unknown method',
				false,
			);
		}

		// The return type is derived from $resolvedParametersAcceptor - the acceptor
		// processArgs() selected from the arg types gathered on the arg-to-arg
		// evolving scope (type-driven, generics resolved). When null
		// (native-types-promoted, or on-demand / synthetic pricing) the acceptor is
		// re-derived from the already-processed argument results on the asking scope.
		$typeCallback = $isEarlyTerminating
			? static fn (bool $nativeTypesPromoted): Type => new NeverType(true)
			: fn (bool $nativeTypesPromoted): Type => $this->resolveReturnType(
				$beforeScope,
				$nativeTypesPromoted,
				$stmt,
				$expr,
				$varResult,
				$nameResult,
				$nativeTypesPromoted ? null : $resolvedParametersAcceptor,
				$argsResult,
			);
		$walkMethodReflection = $methodReflection;
		$specifyTypesCallback = fn (TypeSpecifierContext $specifyContext, bool $nativeTypesPromoted): SpecifiedTypes => $this->specifyTypes(
			$nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope,
			$expr,
			$normalizedExpr,
			$varResult,
			$resolvedParametersAcceptor,
			$walkMethodReflection,
			$specifyContext,
			$callSideEffects,
			$argsResult,
		);

		// A type constraint on a (narrowable, i.e. non-side-effecting) method call
		// narrows the call itself - the inside-out equivalent of createForExpr's
		// MethodCall purity gate + tail entry. An impure call narrows to nothing.
		$createTypesCallback = function (Type $type, TypeSpecifierContext $createContext, bool $nativeTypesPromoted) use ($expr, $varResult, $beforeScope, $callSideEffects): SpecifiedTypes {
			$s = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;
			if (!$this->isMethodCallNarrowable($s, $expr, $varResult, $callSideEffects)) {
				// the call's value is not remembered, but a nullsafe receiver
				// chain still narrows not-null
				$resultStorage = $s->getCurrentExpressionResultStorage();

				return $this->defaultNarrowingHelper->createNullsafeReceiverOnlyTypes(
					$s,
					$expr,
					$resultStorage?->findExpressionResult($expr),
					$type,
					$createContext,
				);
			}

			// delegate with this call's own stored result (looked up at ask time,
			// never captured) so a nullsafe receiver chain fans "not null" through
			// the containsNullsafe state - the FromResultState variant skips the
			// createTypesCallback consult that would re-enter this closure
			$resultStorage = $s->getCurrentExpressionResultStorage();

			return $this->defaultNarrowingHelper->createSubjectTypesFromResultState(
				$s,
				$expr,
				$resultStorage?->findExpressionResult($expr),
				$type,
				$createContext,
			);
		};

		// Store a preliminary result carrying the type/specify callbacks before the
		// throw point is computed: the method throw point resolves the return type
		// (resolveReturnType below) through dynamic return type extensions, which can
		// narrow this very call on demand. Without a stored result that narrowing
		// would re-process this MethodCall on demand and recurse. The callbacks are
		// scope-independent, so the preliminary result answers those asks correctly;
		// finalize() below completes it with the resolved scope and
		// throw/impure points.
		$preliminaryResult = $this->expressionResultFactory->create(
			$scope,
			beforeScope: $beforeScope,
			expr: $expr,
			hasYield: $hasYield,
			isAlwaysTerminating: $isAlwaysTerminating,
			throwPoints: [],
			impurePoints: [],
			containsNullsafe: $varResult->containsNullsafe(),
			typeCallback: $typeCallback,
			specifyTypesCallback: $specifyTypesCallback,
			createTypesCallback: $createTypesCallback,
			argsResult: $argsResult,
		);
		$nodeScopeResolver->storeExpressionResult($storage, $expr, $preliminaryResult);

		if ($methodReflection !== null) {
			// The early structural check above only sees the unresolved acceptor
			// return type; a conditional-return never (e.g. `($x is Foo ? never :
			// string)`) only resolves to never once the actual argument types are
			// folded in by the type-driven resolved acceptor.
			if ($resolvedParametersAcceptor !== null && !$mayShortCircuit) {
				$resolvedReturnType = $resolvedParametersAcceptor->getReturnType();
				$isAlwaysTerminating = $isAlwaysTerminating || ($resolvedReturnType instanceof NeverType && $resolvedReturnType->isExplicit());
			}

			// The call's return type, computed from the already-processed argument
			// results (resolveReturnType reads them via the receiver/name results,
			// never re-running processArgs) - asking
			// Scope::getType() for the MethodCall here would re-enter this handler on
			// demand, as its final result is not stored yet.
			// Resolve it through the stored preliminary result so the memoized
			// value seeds the final result below - the first later type read
			// would otherwise run resolveReturnType() again.
			$methodCallReturnType = $preliminaryResult->getKeepVoidType(false);
			foreach ($this->methodThrowPointHelper->getThrowPoints($methodReflection, $parametersAcceptor, $normalizedExpr, $scope, $context, $methodCallReturnType) as $methodThrowPoint) {
				$throwPoints[] = $methodThrowPoint;
			}

			// the receiver's state: the object itself, or the static properties of its class
			$sideEffects = $callSideEffects ?? $methodReflection->getSideEffects();
			$writesReceiver = $sideEffects->has(SideEffects::WRITES_THIS)->or($sideEffects->has(SideEffects::WRITES_GLOBAL));
			if (
				$methodReflection->getName() === '__construct'
				|| $writesReceiver->yes()
				|| (!$this->rememberPossiblyImpureFunctionValues && $writesReceiver->maybe())
			) {
				$nodeScopeResolver->callNodeCallback($nodeCallback, new InvalidateExprNode($normalizedExpr->var), $scope, $storage);
				$scope = $scope->invalidateExpression(
					$normalizedExpr->var,
					true,
					$methodReflection->getDeclaringClass(),
					$methodReflection->isStatic(),
					$this->preservedPropertiesResolver->resolve($expr),
				);
			} elseif (!$writesReceiver->no()) {
				$scope = $this->preservedPropertiesResolver->forgetWrittenProperties($scope, $expr, $methodReflection);
			}
			$scope = $this->preservedPropertiesResolver->applyCalledMethodExitScope($scope, $expr, $methodReflection);
			if (!$methodReflection->isStatic()) {
				$selfOutType = $methodReflection->getSelfOutType();
				// an impure call returns another object next time, which keeps its type
				if ($selfOutType !== null && $this->defaultNarrowingHelper->isSubjectValueRemembered($varResult, $normalizedExpr->var)) {
					$acceptorForGenerics = $resolvedParametersAcceptor ?? $parametersAcceptor;
					$scope = $scope->assignExpression(
						$normalizedExpr->var,
						ConditionalTypeResolver::resolveForCall($selfOutType, $acceptorForGenerics, $normalizedExpr->getArgs(), $scope),
						$varResult->getNativeType(),
					);
				}
			}

		} else {
			if ($nameResult === null || $this->dynamicNameCallWritesReceiver($scope, $normalizedExpr, $calledOnType, $nameResult->getType())) {
				$nodeScopeResolver->callNodeCallback($nodeCallback, new InvalidateExprNode($normalizedExpr->var), $scope, $storage);
				$scope = $scope->invalidateExpression($normalizedExpr->var, true);
			}
			$throwPoints[] = InternalThrowPoint::createImplicit($scope, $expr);
		}
		if ($callSideEffects !== null) {
			// a call an extension describes forgets the global state it lists, like a built-in
			$scope = $scope->invalidateGlobalStateWrittenBy($callSideEffects);
		} elseif (
			$methodReflection === null
			|| (!$methodReflection->getDeclaringClass()->isBuiltin() && !$methodReflection->hasSideEffects()->no())
		) {
			$scope = $scope->invalidateVolatileExpressions($methodReflection !== null && $methodReflection->hasSideEffects()->yes());
		} elseif ($methodReflection->getDeclaringClass()->isBuiltin()) {
			$scope = $scope->invalidateGlobalStateWrittenBy($methodReflection->getSideEffects());
		}

		$hasYield = $hasYield || $argsResult->hasYield();
		$throwPoints = array_merge($throwPoints, $argsResult->getThrowPoints());
		$impurePoints = array_merge($impurePoints, $argsResult->getImpurePoints());
		$isAlwaysTerminating = $isAlwaysTerminating || (!$mayShortCircuit && $argsResult->isAlwaysTerminating());

		$argumentsFlow = VariableFlowBuilder::arguments($expr, $argsResult, $storage);
		$variableFlow = VariableFlow::sequence(
			$varResult->getVariableFlow(),
			$nameResult?->getVariableFlow(),
			// the short-circuited world evaluates none of the arguments
			$mayShortCircuit ? VariableFlow::choice($argumentsFlow, null) : $argumentsFlow,
			VariableFlowBuilder::throws($expr, $throwPoints),
			$isAlwaysTerminating ? VariableFlow::exit(VariableFlow::STOP) : null,
		);

		// the call's scope effects (@param-out, @phpstan-self-out, invalidations)
		// only happened in the world where the chain did not short-circuit
		if ($mayShortCircuit) {
			$scope = $scope->mergeWith($scopeBeforeArgs);
		}

		// the classes of the object, of what the call returns, of the class declaring the method and
		// of what it can make of its arguments and the object
		$dependencies = Dependencies::merge(
			$varResult->getDependencies(),
			$nameResult?->getDependencies(),
			$argsResult->getDependencies(),
			Dependencies::create(
				$beforeScope->getFile(),
				[$varResult->getType(), $preliminaryResult->getType(), ...($walkMethodReflection !== null ? DependencyTypes::ofCalledMethod($walkMethodReflection, true) : [])],
				$walkMethodReflection !== null ? [$walkMethodReflection->getDeclaringClass()->getName()] : [],
			),
		);
		return $preliminaryResult->finalize($scope, $hasYield, $isAlwaysTerminating, $throwPoints, $impurePoints, $variableFlow, $dependencies);
	}

	/**
	 * The call-expression type is derived from $preResolvedAcceptor - the acceptor
	 * processArgs() selected from the arg types gathered on the arg-to-arg evolving
	 * scope (type-driven, generics resolved). When null (native-types-promoted, or
	 * on-demand / synthetic pricing) it falls back to re-selecting from the args via
	 * MethodCallReturnTypeHelper on the asking scope.
	 *
	 * The receiver/name were processed during processExpr; their already computed
	 * results are read instead of re-walking via Scope::getType(). The dynamic-name
	 * branch builds a synthetic MethodCall priced on demand by the resolver.
	 *
	 */
	private function resolveReturnType(MutatingScope $reflectionScope, bool $nativeTypesPromoted, Stmt $stmt, MethodCall $expr, ExpressionResult $varResult, ?ExpressionResult $nameResult, ?ParametersAcceptor $preResolvedAcceptor, ?ArgsResult $argsResult): Type
	{
		// the receiver (scope-dependent) is read from the operand result; the
		// method reflection and dynamic-return-type extensions run on the
		// reflection scope (the lexical context / beforeScope).
		$calledOnType = $nativeTypesPromoted ? $varResult->getNativeType() : $varResult->getType();
		// a call on a nullsafe chain whose receiver is currently nullable
		// short-circuits to null - the receiver result carries whether the chain
		// contains a ?-> (a plain nullable receiver does not propagate).
		$shortCircuit = static fn (Type $type): Type => $varResult->containsNullsafe() && TypeCombinator::containsNull($calledOnType)
			? TypeCombinator::addNull($type)
			: $type;

		$resolveMethod = function (string $methodName, MethodCall $methodCall) use ($reflectionScope, $nativeTypesPromoted, $calledOnType, $preResolvedAcceptor, $argsResult): Type {
			if ($nativeTypesPromoted) {
				$methodReflection = $reflectionScope->getMethodReflection($calledOnType, $methodName);
				if ($methodReflection === null) {
					return new ErrorType();
				}

				return ParametersAcceptorSelector::combineAcceptors($methodReflection->getVariants())->getNativeReturnType();
			}

			return $this->methodCallReturnTypeHelper->methodCallReturnType(
				$reflectionScope,
				$calledOnType,
				$methodName,
				$methodCall,
				$preResolvedAcceptor,
				$argsResult,
			) ?? new ErrorType();
		};

		if ($expr->name instanceof Identifier) {
			$methodName = $expr->name->name;
			$frame = $nativeTypesPromoted ? null : $reflectionScope->getCurrentTemplateArgumentFrame();
			if ($frame !== null && !$frame->isObserving()) {
				// what the read saw while observing, with the writes reaching it
				$flowReadType = $frame->getFlowReadType($expr);
				if ($flowReadType !== null) {
					return $shortCircuit($flowReadType);
				}
			}
			$flowSensitiveReads = $frame?->getFlowSensitiveReads();
			if (
				$flowSensitiveReads !== null
				&& $frame->isObserving()
				&& $calledOnType->hasUnresolvedTemplateArgumentType()
				&& FlowSensitiveReads::isStraightLine($stmt, $reflectionScope)
			) {
				// the call's own arguments are written before it returns
				$readObject = $flowSensitiveReads->withReachingWrites($calledOnType, $argsResult !== null ? $argsResult->getScope() : $reflectionScope);
				if ($readObject !== $calledOnType) {
					$readType = FlowSensitiveReads::withSiteArguments(
						$this->methodCallReturnTypeHelper->methodCallReturnType($reflectionScope, $readObject, $methodName, $expr, null, $argsResult) ?? new ErrorType(),
						$calledOnType,
					);
					$flowSensitiveReads->record($expr, $readType);

					return $shortCircuit($readType);
				}
				$flowSensitiveReads->forget($expr);
			}

			return $shortCircuit($resolveMethod($methodName, $expr));
		}

		// dynamic method call $obj->$name(): resolve each possible name on the
		// reflection scope. The asking scope is not narrowed per name, so such
		// calls can be less precise. Every caller walks a non-Identifier name
		// and passes its result.
		if ($nameResult === null) {
			throw new ShouldNotHappenException();
		}
		$nameType = $nativeTypesPromoted ? $nameResult->getNativeType() : $nameResult->getType();
		if (count($nameType->getConstantStrings()) > 0) {
			return TypeCombinator::union(
				...array_map(static function ($constantString) use ($expr, $resolveMethod): Type {
					if ($constantString->getValue() === '') {
						return new ErrorType();
					}

					return $resolveMethod(
						$constantString->getValue(),
						new MethodCall($expr->var, new Identifier($constantString->getValue()), $expr->args),
					);
				}, $nameType->getConstantStrings()),
			);
		}

		return new MixedType();
	}

	/**
	 * Whether a call by a dynamic name, like `$shelf->{'get' . $kind}()`, forgets what is
	 * remembered about its receiver. Named by one of a few constant strings, it does so when
	 * a call to one of the methods they name would. A call on $this also forgets what the
	 * called method writes, which a dynamic name does not tell.
	 */
	private function dynamicNameCallWritesReceiver(MutatingScope $scope, MethodCall $call, Type $calledOnType, Type $nameType): bool
	{
		$constantStrings = $nameType->getConstantStrings();
		if ($constantStrings === [] || ($call->var instanceof Expr\Variable && $call->var->name === 'this')) {
			return true;
		}

		foreach ($constantStrings as $constantString) {
			$methodName = $constantString->getValue();
			if ($methodName === '') {
				return true;
			}
			$methodReflection = $scope->getMethodReflection($calledOnType, $methodName);
			if ($methodReflection === null || $methodReflection->getName() === '__construct') {
				return true;
			}
			$namedCall = new MethodCall($call->var, new Identifier($methodName), $call->args, $call->getAttributes());
			$sideEffects = $this->dynamicSideEffectsExtensionRegistry->getMethodCallSideEffects($methodReflection, $namedCall, $scope) ?? $methodReflection->getSideEffects();
			$writesReceiver = $sideEffects->has(SideEffects::WRITES_THIS)->or($sideEffects->has(SideEffects::WRITES_GLOBAL));
			if ($writesReceiver->yes() || (!$this->rememberPossiblyImpureFunctionValues && $writesReceiver->maybe())) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ported inside-out from the old TypeResolvingExprHandler::specifyTypes(): the
	 * MethodTypeSpecifyingExtensions, conditional-return-type and @phpstan-assert
	 * narrowing are invoked on the already-processed argument results. The acceptor
	 * is $resolvedParametersAcceptor (type-driven, generics resolved by processArgs)
	 * rather than re-selected from the args on the asking scope. The subject's own
	 * default narrowing comes from DefaultNarrowingHelper instead of
	 * TypeSpecifier::handleDefaultTruthyOrFalseyContext(), which would re-enter this
	 * expression through TypeSpecifier::create().
	 *
	 * @param MethodCall $expr
	 * @param MethodCall $normalizedExpr
	 */
	private function specifyTypes(MutatingScope $scope, Expr $expr, Expr $normalizedExpr, ExpressionResult $varResult, ?ParametersAcceptor $resolvedParametersAcceptor, ?ExtendedMethodReflection $walkMethodReflection, TypeSpecifierContext $context, ?SideEffects $callSideEffects, ?ArgsResult $argsResult = null): SpecifiedTypes
	{
		if (!$expr->name instanceof Identifier) {
			return $this->defaultMethodCallNarrowing($scope, $expr, $varResult, $context, $callSideEffects);
		}

		// the var was processed during processExpr; read its already-computed
		// result instead of re-walking via Scope::getType().
		$methodCalledOnType = $varResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		$methodReflection = $scope->getMethodReflection($methodCalledOnType, $expr->name->name);
		// a call on a nullsafe chain may never have run - the branches that still
		// admit the short-circuit's null get no callee-derived narrowing at all
		$mayHaveBeenSkipped = $this->defaultNarrowingHelper->callMayHaveBeenSkipped($varResult, $methodCalledOnType, $context);
		if ($methodReflection !== null && !$mayHaveBeenSkipped) {
			$args = $expr->getArgs();

			$referencedClasses = $methodCalledOnType->getObjectClassNames();
			if (
				count($referencedClasses) === 1
				&& $this->reflectionProvider->hasClass($referencedClasses[0])
			) {
				$methodClassReflection = $this->reflectionProvider->getClass($referencedClasses[0]);
				// runs lazily at narrowing-apply time - prime the storage with the
				// argument results so the extensions' Scope::getType() asks about
				// the arguments answer from them instead of re-walking on demand
				$popPrimedStorage = $this->storagePrimer->pushPrimedStorage($scope, $argsResult);
				try {
					foreach ($this->typeSpecifier->getMethodTypeSpecifyingExtensionsForClass($methodClassReflection->getName()) as $extension) {
						if (!$extension->isMethodSupported($methodReflection, $normalizedExpr, $context)) {
							continue;
						}

						return $extension->specifyTypes($methodReflection, $normalizedExpr, $scope, $context);
					}
				} finally {
					$popPrimedStorage();
				}
			}

			if (count($args) > 0 && $resolvedParametersAcceptor !== null) {
				$specifiedTypes = $this->defaultNarrowingHelper->specifyTypesFromConditionalReturnType($context, $expr, $resolvedParametersAcceptor, $scope);
				if ($specifiedTypes !== null) {
					return $specifiedTypes;
				}
			}

			// The assertions are paired with $resolvedParametersAcceptor, which
			// processArgs() resolved on the walk scope. $methodReflection above is
			// re-derived from the receiver type of the asking scope, so a
			// native-types-promoted ask resolves the class-level template types of
			// the assert types to their bounds while the acceptor's template map -
			// the one the narrowing checks them for unresolved templates against -
			// still resolves them from the PHPDoc receiver. The assert would look
			// resolved while carrying a bound, and `mixed` would be asserted as a
			// real type. A @phpstan-assert is a PHPDoc claim either way, so the
			// promoted ask reads it off the walk's reflection: both halves then
			// describe the same receiver.
			$assertions = ($scope->nativeTypesPromoted ? $walkMethodReflection ?? $methodReflection : $methodReflection)->getAsserts();
			if ($assertions->getAll() !== [] && $resolvedParametersAcceptor !== null) {
				$asserts = $assertions->mapTypes(static fn (Type $type) => TemplateTypeHelper::resolveTemplateTypes(
					$type,
					$resolvedParametersAcceptor->getResolvedTemplateTypeMap(),
					$resolvedParametersAcceptor instanceof ExtendedParametersAcceptor ? $resolvedParametersAcceptor->getCallSiteVarianceMap() : TemplateTypeVarianceMap::createEmpty(),
					TemplateTypeVariance::createInvariant(),
				));
				$specifiedTypes = $this->defaultNarrowingHelper->specifyTypesFromAsserts($context, $expr, $asserts, $resolvedParametersAcceptor, $scope);
				if ($specifiedTypes !== null) {
					// the asserts narrow their subjects regardless; the call's OWN
					// key goes through the same purity gate as the assert-less
					// default narrowing - an impure method evaluated a second time
					// must not read the first call's truthiness
					return $specifiedTypes
						->unionWith($this->defaultMethodCallNarrowing($scope, $expr, $varResult, $context, $callSideEffects))
						->setRootExpr($specifiedTypes->getRootExpr());
				}
			}
		}

		return $this->defaultMethodCallNarrowing($scope, $expr, $varResult, $context, $callSideEffects);
	}

	/**
	 * The default truthy/falsey narrowing of the call expression itself, gated by
	 * the same purity check TypeSpecifier::create() applies: a method with side
	 * effects (or an unknown method whose result is not remembered) is not
	 * narrowable - calling it twice may yield different values - so it contributes
	 * no entry. Mirrors create()'s MethodCall handling inside-out, without
	 * re-entering this expression through create().
	 *
	 * @param MethodCall $expr
	 */
	private function defaultMethodCallNarrowing(MutatingScope $scope, Expr $expr, ExpressionResult $varResult, TypeSpecifierContext $context, ?SideEffects $callSideEffects): SpecifiedTypes
	{
		// a truthy chain containing a nullsafe narrows its receivers not-null
		// regardless of the call's own narrowability - the old-world truthy
		// default routed through create()'s nullsafe fan
		$nullsafeFan = null;
		if ($context->truthy() && !$context->falsey()) {
			$storage = $scope->getCurrentExpressionResultStorage();
			$result = $storage?->findExpressionResult($expr);
			if ($result !== null) {
				$nullsafeFan = $this->defaultNarrowingHelper->createNullsafeReceiverOnlyTypes($scope, $expr, $result, StaticTypeFactory::falsey(), TypeSpecifierContext::createFalse());
			}
		}

		// a call on an impure receiver, like $queue->next()->isDone(), is made
		// on another object next time - only the receiver's impure points are
		// read: walking the receiver for increments at every call of a long
		// chain would cost the square of its length
		if (
			!$this->isMethodCallNarrowable($scope, $expr, $varResult, $callSideEffects)
			|| (!$expr->var instanceof AlwaysRememberedExpr && !$this->defaultNarrowingHelper->areImpurePointsRemembered($varResult))
		) {
			$base = (new SpecifiedTypes([], []))->setRootExpr($expr);

			return $nullsafeFan !== null ? $base->unionWith($nullsafeFan)->setRootExpr($expr) : $base;
		}

		$default = $this->defaultNarrowingHelper->specifyDefaultTypes($expr, $context);

		return $nullsafeFan !== null ? $default->unionWith($nullsafeFan)->setRootExpr($expr) : $default;
	}

	/**
	 * A call by a dynamic name, like `$shelf->{'get' . $kind}()`, is narrowable when every
	 * method the constant strings of its name name is.
	 *
	 * @param MethodCall $expr
	 */
	private function isMethodCallNarrowable(MutatingScope $scope, Expr $expr, ExpressionResult $varResult, ?SideEffects $callSideEffects): bool
	{
		if ($expr->name instanceof Identifier) {
			$methodNames = [$expr->name->toString()];
		} else {
			$nameResult = $scope->getCurrentExpressionResultStorage()?->findExpressionResult($expr->name);
			if ($nameResult === null) {
				return false;
			}
			$methodNames = [];
			foreach ($nameResult->getTypeOnScope($scope, $scope->nativeTypesPromoted)->getConstantStrings() as $constantString) {
				$methodNames[] = $constantString->getValue();
			}
			if ($methodNames === []) {
				return false;
			}
		}

		$calledOnType = $varResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		foreach ($methodNames as $methodName) {
			$methodReflection = $scope->getMethodReflection($calledOnType, $methodName);
			if ($methodReflection === null) {
				return false;
			}

			$resultVaries = ($callSideEffects ?? $methodReflection->getSideEffects())->isDeterministic()->negate();
			if ($resultVaries->yes() || (!$this->rememberPossiblyImpureFunctionValues && !$resultVaries->no())) {
				return false;
			}
		}

		return true;
	}

}
