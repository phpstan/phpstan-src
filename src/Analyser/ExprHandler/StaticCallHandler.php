<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ArgsResult;
use PHPStan\Analyser\ArgumentsHandler;
use PHPStan\Analyser\ArgumentsNormalizer;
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
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\SideEffects;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\DynamicSideEffectsExtensionRegistry;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeWithClassName;
use ReflectionProperty;
use function array_map;
use function array_merge;
use function count;
use function in_array;
use function strtolower;

/**
 * @implements ExprHandler<StaticCall>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/StaticCallHandler.cpp')]
final class StaticCallHandler implements ExprHandler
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
		return $expr instanceof StaticCall && !$expr->isPartialFunctionApplication();
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$beforeScope = $scope;
		$hasYield = false;
		$throwPoints = [];
		$impurePoints = [];
		$isAlwaysTerminating = false;
		$containsNullsafe = false;
		$classResult = null;
		$nameResult = null;
		if ($expr->class instanceof Expr) {
			$classResult = $nodeScopeResolver->processExprNode($stmt, $expr->class, $scope, $storage, $nodeCallback, $context->enterDeep());
			$hasYield = $classResult->hasYield();
			$throwPoints = array_merge($throwPoints, $classResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $classResult->getImpurePoints());
			$isAlwaysTerminating = $classResult->isAlwaysTerminating();

			$scope = $classResult->getScope();
			$containsNullsafe = $classResult->containsNullsafe();
		}

		// `$a?->b::c()` is a link in a nullsafe chain and may never run: the chain
		// short-circuits to null before the arguments are evaluated and before any
		// of the call's effects happen. See MethodCallHandler::processExpr().
		$mayShortCircuit = $classResult !== null
			&& $containsNullsafe
			&& TypeCombinator::containsNull($classResult->getType());
		// A static call configured as early-terminating never returns: give it an
		// explicit never so the statement's exit point follows from the result type,
		// instead of NodeScopeResolver re-deriving it via Scope::getType().
		$isEarlyTerminating = false;
		if ($expr->name instanceof Identifier && !$mayShortCircuit) {
			$earlyTerminatingClassType = $expr->class instanceof Name
				? $scope->resolveTypeByName($expr->class)
				: $classResult->getType();
			$isEarlyTerminating = $this->earlyTerminatingHelper->isEarlyTerminatingMethodCall($expr->name->name, $earlyTerminatingClassType);
		}
		$isAlwaysTerminating = $isAlwaysTerminating || $isEarlyTerminating;

		$parametersAcceptor = null;
		$variants = [];
		$namedArgumentsVariants = null;
		$methodReflection = null;
		$closureBindScopeFactory = null;
		if ($expr->name instanceof Identifier) {
			if ($expr->class instanceof Name) {
				// the acceptor selected here feeds the call's return type - a
				// STATIC method called through an explicit class name binds
				// `static` to that class, so select from the demoted type
				$classType = $this->resolveTypeByNameWithLateStaticBinding($scope, $expr->class, $expr->name->name);
				$methodName = $expr->name->name;
				if ($classType->hasMethod($methodName)->yes()) {
					$methodReflection = $classType->getMethod($methodName, $scope);
					$variants = $methodReflection->getVariants();
					$namedArgumentsVariants = $methodReflection->getNamedArgumentsVariants();
					// A structural acceptor (names/positions/variadic) drives argument
					// normalization, the impure point and the throw point - generics are
					// resolved type-driven by processArgs() into $resolvedParametersAcceptor.
					$parametersAcceptor = ParametersAcceptorSelector::combineVariantsForNormalization($expr->getArgs(), $variants, $namedArgumentsVariants);

					$declaringClass = $methodReflection->getDeclaringClass();
					if (
						$declaringClass->getName() === 'Closure'
						&& strtolower($methodName) === 'bind'
					) {
						$closureBindScopeFactory = static function (MutatingScope $boundScope) use ($expr, $storage): MutatingScope {
							// invoked while the closure argument is walked; the other
							// arguments were processed before it (processArgs orders
							// closures last)
							[$thisType, $nativeThisType, $scopeClasses] = self::resolveClosureBindThis($expr, $boundScope, $storage);
							return $boundScope->enterClosureBind($thisType, $nativeThisType, $scopeClasses);
						};
					}
				} else {
					$throwPoints[] = InternalThrowPoint::createImplicit($scope, $expr);
				}
			} elseif ($expr->class instanceof Expr) {
				// the class expr was processed above as the receiver; read its
				// already-computed result instead of re-walking via Scope::getType().
				// A nullsafe receiver's null is the chain short-circuit, not a
				// callee - strip it before the reflection lookup, like the
				// return-type resolution does.
				$classType = TypeCombinator::removeNull($classResult->getType())->getObjectTypeOrClassStringObjectType();
				$methodName = $expr->name->name;
				$methodReflection = $scope->getMethodReflection($classType, $methodName);
				if ($methodReflection !== null) {
					$variants = $methodReflection->getVariants();
					$namedArgumentsVariants = $methodReflection->getNamedArgumentsVariants();
					$parametersAcceptor = ParametersAcceptorSelector::combineVariantsForNormalization($expr->getArgs(), $variants, $namedArgumentsVariants);
				}
			}
		} else {
			$nameResult = $nodeScopeResolver->processExprNode($stmt, $expr->name, $scope, $storage, $nodeCallback, $context->enterDeep());
			$hasYield = $hasYield || $nameResult->hasYield();
			$throwPoints = array_merge($throwPoints, $nameResult->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $nameResult->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $nameResult->isAlwaysTerminating();
			$scope = $nameResult->getScope();
		}

		if ($expr->class instanceof Expr) {
			// the class expr was processed above as the receiver; read its
			// already-computed result instead of re-walking via Scope::getType().
			$objectClasses = $classResult->getType()->getObjectClassNames();
			if (count($objectClasses) !== 1) {
				// the receiver may be a class-string instead of an object - the
				// instantiated type is what `new` would produce, read from the
				// same result instead of walking a synthetic New_ node
				$objectClasses = $classResult->getType()->getObjectTypeOrClassStringObjectType()->getObjectClassNames();
			}
			if (count($objectClasses) === 1) {
				// walked for its throw points only, as its own statement - the
				// argument-less call must not narrow like the real one
				$objectExpr = new StaticCall(new Name($objectClasses[0]), $expr->name, []);
				$objectExprResult = $nodeScopeResolver->processExprNode(new Stmt\Expression($objectExpr), $objectExpr, $scope, $storage, new NoopNodeCallback(), $context->enterDeep()->withoutTemplateArgumentResolution());
				$additionalThrowPoints = $objectExprResult->getThrowPoints();
			} else {
				$additionalThrowPoints = [InternalThrowPoint::createImplicit($scope, $expr)];
			}
			foreach ($additionalThrowPoints as $throwPoint) {
				$throwPoints[] = $throwPoint;
			}
		}

		$normalizedExpr = $expr;
		if ($parametersAcceptor !== null) {
			$normalizedExpr = ArgumentsNormalizer::reorderStaticCallArguments($parametersAcceptor, $expr) ?? $expr;
			$returnType = $parametersAcceptor->getReturnType();
			$isAlwaysTerminating = $isAlwaysTerminating || (!$mayShortCircuit && $returnType instanceof NeverType && $returnType->isExplicit());
		}
		$scopeBeforeArgs = $scope;
		if ($parametersAcceptor !== null && $context->getInAssignRightSideExpr() === $expr) {
			$context = $context->enterAssignRightSideCallArgs($parametersAcceptor);
		}
		$argsResult = $this->argumentsHandler->processArgs($nodeScopeResolver, $stmt, $methodReflection, null, $variants, $namedArgumentsVariants, $normalizedExpr, $scope, $storage, $nodeCallback, $context, $closureBindScopeFactory);
		$resolvedParametersAcceptor = $argsResult->getResolvedParametersAcceptor();
		$scope = $argsResult->getScope();
		if (
			$closureBindScopeFactory !== null
			&& isset($expr->getArgs()[0])
			&& !$expr->getArgs()[0]->value instanceof Expr\Closure
			&& !$expr->getArgs()[0]->value instanceof Expr\ArrowFunction
			&& $nodeScopeResolver->observingTemplateArgumentFrame($scope) !== null
		) {
			// a closure written where nothing types it runs with the `$this`
			// it is bound to here (see ClosureSignatureInference)
			$closureArgResult = $storage->findExpressionResult($expr->getArgs()[0]->value);
			if ($closureArgResult !== null) {
				[$thisType, , $scopeClasses] = self::resolveClosureBindThis($expr, $scope, $storage);
				$scopeTypes = [];
				foreach ($scopeClasses === ['static'] ? [] : $scopeClasses as $scopeClass) {
					$scopeTypes[] = new ObjectType($scopeClass);
				}
				$scope = $scope->addTemplateArgumentConstraints(ClosureSignatureInference::collectClosureThis(
					$closureArgResult->getType(),
					$thisType,
					$scopeTypes === [] ? null : TypeCombinator::union(...$scopeTypes),
				));
			}
		}
		$this->argumentsHandler->processDroppedArgs($nodeScopeResolver, $stmt, $expr, $normalizedExpr, $scope, $storage, $context);

		// the side effects of this call when an extension describes them,
		// instead of the ones of the method reflection
		$callSideEffects = null;
		if ($methodReflection !== null) {
			// created after the args were processed - the pure-unless-callable-
			// is-impure parameters read an argument's type, which is only
			// available once its result is stored
			$callSideEffects = $this->dynamicSideEffectsExtensionRegistry->getStaticCallSideEffects($methodReflection, $normalizedExpr, $scope);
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
		$scopeFunction = $scope->getFunction();

		// The early structural check above only sees the unresolved acceptor return
		// type; a conditional-return never (e.g. `($x is Foo ? never : string)`)
		// only resolves to never once the actual argument types are folded in by the
		// type-driven resolved acceptor.
		if ($resolvedParametersAcceptor !== null && !$mayShortCircuit) {
			$resolvedReturnType = $resolvedParametersAcceptor->getReturnType();
			$isAlwaysTerminating = $isAlwaysTerminating || ($resolvedReturnType instanceof NeverType && $resolvedReturnType->isExplicit());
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
				$expr,
				$classResult,
				$nameResult,
				$nativeTypesPromoted ? null : $resolvedParametersAcceptor,
				$argsResult,
			);
		$walkMethodReflection = $methodReflection;
		$specifyTypesCallback = fn (TypeSpecifierContext $specifyContext, bool $nativeTypesPromoted): SpecifiedTypes => $this->specifyTypes(
			$nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope,
			$expr,
			$normalizedExpr,
			$classResult,
			$resolvedParametersAcceptor,
			$walkMethodReflection,
			$specifyContext,
			$callSideEffects,
			$argsResult,
		);

		// A type constraint on a (narrowable, i.e. non-side-effecting) static call
		// narrows the call itself - the inside-out equivalent of createForExpr's
		// StaticCall purity gate + tail entry. An impure call narrows to nothing.
		$createTypesCallback = function (Type $type, TypeSpecifierContext $createContext, bool $nativeTypesPromoted) use ($expr, $classResult, $beforeScope, $callSideEffects): SpecifiedTypes {
			$s = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;

			return $this->isStaticCallNarrowable($s, $expr, $classResult, $callSideEffects)
				? $this->defaultNarrowingHelper->createSubjectTypes($s, $expr, null, $type, $createContext)
				: new SpecifiedTypes([], []);
		};

		// Store a preliminary result carrying the type/specify callbacks before the
		// throw point is computed: the method throw point resolves the return type
		// (resolveReturnType below) through dynamic static-method return type
		// extensions, which can narrow this very call on demand. Without a stored
		// result that narrowing would re-process this StaticCall on demand and
		// recurse. The callbacks are scope-independent, so the preliminary result
		// answers those asks correctly; finalize() below completes it with the
		// resolved scope and throw/impure points.
		$preliminaryResult = $this->expressionResultFactory->create(
			$scope,
			beforeScope: $beforeScope,
			expr: $expr,
			hasYield: $hasYield,
			isAlwaysTerminating: $isAlwaysTerminating,
			throwPoints: [],
			impurePoints: [],
			containsNullsafe: $containsNullsafe,
			typeCallback: $typeCallback,
			specifyTypesCallback: $specifyTypesCallback,
			createTypesCallback: $createTypesCallback,
			argsResult: $argsResult,
		);
		$nodeScopeResolver->storeExpressionResult($storage, $expr, $preliminaryResult);

		if ($methodReflection !== null) {
			// The call's return type, computed from the already-processed argument
			// results (resolveReturnType reads them via the class/name results,
			// never re-running processArgs) - asking
			// Scope::getType() for the StaticCall here would re-enter this handler on
			// demand, as its final result is not stored yet.
			// Resolve it through the stored preliminary result so the memoized
			// value seeds the final result below - the first later type read
			// would otherwise run resolveReturnType() again.
			$staticCallReturnType = $preliminaryResult->getKeepVoidType(false);
			foreach ($this->methodThrowPointHelper->getThrowPoints($methodReflection, $parametersAcceptor, $normalizedExpr, $scope, $context, $staticCallReturnType) as $methodThrowPoint) {
				$throwPoints[] = $methodThrowPoint;
			}
		}

		// the receiver's state: $this, or the static properties of the class
		$writesReceiver = $methodReflection !== null
			? ($callSideEffects ?? $methodReflection->getSideEffects())->has(SideEffects::WRITES_THIS)->or(($callSideEffects ?? $methodReflection->getSideEffects())->has(SideEffects::WRITES_GLOBAL))
			: TrinaryLogic::createNo();
		if (
			$expr->class instanceof Name
			&& $methodReflection !== null
			&& (
				(
					!$methodReflection->isStatic()
					&& $methodReflection->getName() === '__construct'
				)
				|| $writesReceiver->yes()
				|| (!$this->rememberPossiblyImpureFunctionValues && $writesReceiver->maybe())
			)
			&& $scope->isInClass()
			&& $scope->getClassReflection()->is($methodReflection->getDeclaringClass()->getName())
		) {
			// a static method never receives $this, so property fetches on it survive
			$scope = $scope->invalidateExpression(
				new Variable('this'),
				true,
				$methodReflection->getDeclaringClass(),
				$methodReflection->isStatic(),
				$this->preservedPropertiesResolver->resolve($expr),
			);
		} elseif (
			$expr->class instanceof Name
			&& $methodReflection !== null
			&& !$writesReceiver->no()
		) {
			$scope = $this->preservedPropertiesResolver->forgetWrittenProperties($scope, $expr, $methodReflection);
		}
		if ($methodReflection !== null) {
			$scope = $this->preservedPropertiesResolver->applyCalledMethodExitScope($scope, $expr, $methodReflection);
		}

		if (
			$expr->class instanceof Name
			&& $methodReflection !== null
			&& !$methodReflection->isStatic()
			&& $methodReflection->getName() === '__construct'
			&& $scopeFunction instanceof MethodReflection
			&& !$scopeFunction->isStatic()
			&& $scope->isInClass()
			&& $scope->getClassReflection()->isSubclassOfClass($methodReflection->getDeclaringClass())
		) {
			$thisType = $scope->getVariableType('this');
			$methodClassReflection = $methodReflection->getDeclaringClass();
			foreach ($methodClassReflection->getNativeReflection()->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED) as $property) {
				if (!$property->isPromoted() || $property->getDeclaringClass()->getName() !== $methodClassReflection->getName()) {
					continue;
				}

				$scope = $scope->assignInitializedProperty($thisType, $property->getName());
			}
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
			$classResult?->getVariableFlow(),
			$nameResult?->getVariableFlow(),
			// the short-circuited world evaluates none of the arguments
			$mayShortCircuit ? VariableFlow::choice($argumentsFlow, null) : $argumentsFlow,
			VariableFlowBuilder::throws($expr, $throwPoints),
			$isAlwaysTerminating ? VariableFlow::exit(VariableFlow::STOP) : null,
		);

		// the call's scope effects (@param-out, invalidations) only happened in the
		// world where the chain did not short-circuit
		if ($mayShortCircuit) {
			$scope = $scope->mergeWith($scopeBeforeArgs);
		}

		// the class, what the call returns, the class declaring the method and what it can make of
		// its arguments
		$calledOnTypes = [$preliminaryResult->getType()];
		$calledOnClassNames = [];
		if ($classResult !== null) {
			$calledOnTypes[] = $classResult->getType();
		} elseif ($expr->class instanceof Name) {
			$calledOnClassNames[] = $beforeScope->resolveName($expr->class);
		}
		if ($walkMethodReflection !== null) {
			$calledOnClassNames[] = $walkMethodReflection->getDeclaringClass()->getName();
			$calledOnTypes = [...$calledOnTypes, ...DependencyTypes::ofCalledMethod($walkMethodReflection, true)];
		}
		$dependencies = Dependencies::merge(
			$classResult?->getDependencies(),
			$nameResult?->getDependencies(),
			$argsResult->getDependencies(),
			Dependencies::create($beforeScope->getFile(), $calledOnTypes, $calledOnClassNames),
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
	 * The class/name were processed during processExpr; their already computed
	 * results are read instead of re-walking via Scope::getType(). The dynamic-name
	 * branch builds a synthetic StaticCall priced on demand by the resolver.
	 *
	 */
	private function resolveReturnType(MutatingScope $reflectionScope, bool $nativeTypesPromoted, StaticCall $expr, ?ExpressionResult $classResult, ?ExpressionResult $nameResult, ?ParametersAcceptor $preResolvedAcceptor, ?ArgsResult $argsResult): Type
	{
		$classType = $classResult !== null
			? ($nativeTypesPromoted ? $classResult->getNativeType() : $classResult->getType())
			: null;
		// a call on a nullsafe chain whose class-receiver is currently nullable
		// short-circuits to null - the class result carries whether the chain
		// contains a ?-> (a plain nullable receiver does not propagate).
		$shortCircuit = static fn (Type $type): Type => $expr->class instanceof Expr
			&& $classResult !== null
			&& $classResult->containsNullsafe()
			&& TypeCombinator::containsNull($classType)
			? TypeCombinator::addNull($type)
			: $type;

		// the method reflection and dynamic-return-type extensions run on the
		// reflection scope (the lexical context / beforeScope); the class-
		// expression type is read from the operand result above.
		$resolveStaticMethod = function (string $methodName, StaticCall $staticCall) use ($reflectionScope, $nativeTypesPromoted, $classType, $expr, $preResolvedAcceptor, $argsResult): Type {
			if ($nativeTypesPromoted) {
				if ($expr->class instanceof Name) {
					$staticMethodCalledOnType = $this->resolveTypeByNameWithLateStaticBinding($reflectionScope, $expr->class, $methodName);
				} else {
					if ($classType === null) {
						throw new ShouldNotHappenException();
					}
					$staticMethodCalledOnType = $classType;
				}
				$methodReflection = $reflectionScope->getMethodReflection($staticMethodCalledOnType, $methodName);
				if ($methodReflection === null) {
					return new ErrorType();
				}

				return ParametersAcceptorSelector::combineAcceptors($methodReflection->getVariants())->getNativeReturnType();
			}

			if ($expr->class instanceof Name) {
				$staticMethodCalledOnType = $this->resolveTypeByNameWithLateStaticBinding($reflectionScope, $expr->class, $methodName);
			} else {
				if ($classType === null) {
					throw new ShouldNotHappenException();
				}
				$staticMethodCalledOnType = TypeCombinator::removeNull($classType)->getObjectTypeOrClassStringObjectType();
			}

			return $this->methodCallReturnTypeHelper->methodCallReturnType(
				$reflectionScope,
				$staticMethodCalledOnType,
				$methodName,
				$staticCall,
				$preResolvedAcceptor,
				$argsResult,
			) ?? new ErrorType();
		};

		if ($expr->name instanceof Identifier) {
			return $shortCircuit($resolveStaticMethod($expr->name->toString(), $expr));
		}

		// dynamic static call Foo::{$name}(): resolve each possible name on the
		// reflection scope. The asking scope is not narrowed per name, so such
		// calls can be less precise.
		if ($nameResult === null) {
			throw new ShouldNotHappenException();
		}

		$nameType = $nativeTypesPromoted ? $nameResult->getNativeType() : $nameResult->getType();
		if (count($nameType->getConstantStrings()) > 0) {
			return TypeCombinator::union(
				...array_map(static function ($constantString) use ($expr, $resolveStaticMethod): Type {
					if ($constantString->getValue() === '') {
						return new ErrorType();
					}

					return $resolveStaticMethod(
						$constantString->getValue(),
						new StaticCall($expr->class, new Identifier($constantString->getValue()), $expr->args),
					);
				}, $nameType->getConstantStrings()),
			);
		}

		return new MixedType();
	}

	/**
	 * Ported inside-out from the old TypeResolvingExprHandler::specifyTypes(): the
	 * StaticMethodTypeSpecifyingExtensions, conditional-return-type and assert
	 * narrowing are invoked on the already-processed argument
	 * results. The acceptor is $resolvedParametersAcceptor (type-driven, generics
	 * resolved by processArgs) rather than re-selected from the args on the asking
	 * scope. The subject's own default narrowing comes from DefaultNarrowingHelper
	 * instead of TypeSpecifier::handleDefaultTruthyOrFalseyContext(), which would
	 * re-enter this expression through TypeSpecifier::create().
	 *
	 * @param StaticCall $expr
	 * @param StaticCall $normalizedExpr
	 */
	private function specifyTypes(MutatingScope $scope, Expr $expr, Expr $normalizedExpr, ?ExpressionResult $classResult, ?ParametersAcceptor $resolvedParametersAcceptor, ?ExtendedMethodReflection $walkMethodReflection, TypeSpecifierContext $context, ?SideEffects $callSideEffects, ?ArgsResult $argsResult = null): SpecifiedTypes
	{
		if (!$expr->name instanceof Identifier) {
			return $this->defaultNarrowingHelper->specifyDefaultTypes($expr, $context);
		}

		if ($expr->class instanceof Name) {
			$calleeType = $scope->resolveTypeByName($expr->class);
		} else {
			// the class expr was processed during processExpr; its result is
			// always captured for an expression class
			if ($classResult === null) {
				throw new ShouldNotHappenException();
			}
			$calleeType = $classResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		}

		$staticMethodReflection = $scope->getMethodReflection($calleeType, $expr->name->name);
		// see MethodCallHandler::specifyTypes() - `$a?->b::c()` short-circuits too,
		// so the branches admitting its null get no callee-derived narrowing
		$mayHaveBeenSkipped = $this->defaultNarrowingHelper->callMayHaveBeenSkipped($classResult, $calleeType, $context);
		if ($staticMethodReflection !== null && !$mayHaveBeenSkipped) {
			$args = $expr->getArgs();

			$referencedClasses = $calleeType->getObjectClassNames();
			if (
				count($referencedClasses) === 1
				&& $this->reflectionProvider->hasClass($referencedClasses[0])
			) {
				$staticMethodClassReflection = $this->reflectionProvider->getClass($referencedClasses[0]);
				foreach ($this->typeSpecifier->getStaticMethodTypeSpecifyingExtensionsForClass($staticMethodClassReflection->getName()) as $extension) {
					if (!$extension->isStaticMethodSupported($staticMethodReflection, $normalizedExpr, $context)) {
						continue;
					}

					// runs lazily at narrowing-apply time - prime the storage with the
					// argument results, see MethodCallHandler::specifyTypes()
					$popPrimedStorage = $this->storagePrimer->pushPrimedStorage($scope, $argsResult);
					try {
						return $extension->specifyTypes($staticMethodReflection, $normalizedExpr, $scope, $context);
					} finally {
						$popPrimedStorage();
					}
				}
			}

			if (count($args) > 0 && $resolvedParametersAcceptor !== null) {
				$specifiedTypes = $this->defaultNarrowingHelper->specifyTypesFromConditionalReturnType($context, $expr, $resolvedParametersAcceptor, $scope);
				if ($specifiedTypes !== null) {
					return $specifiedTypes;
				}
			}

			// see MethodCallHandler::specifyTypes() - `$obj::m()` resolves its callee
			// from the receiver type of the asking scope, so a native-types-promoted
			// ask reads the assertions off the walk's reflection to keep them paired
			// with the walk's acceptor
			$assertions = ($scope->nativeTypesPromoted ? $walkMethodReflection ?? $staticMethodReflection : $staticMethodReflection)->getAsserts();
			if ($assertions->getAll() !== [] && $resolvedParametersAcceptor !== null) {
				$asserts = $assertions->mapTypes(static fn (Type $type) => TemplateTypeHelper::resolveTemplateTypes(
					$type,
					$resolvedParametersAcceptor->getResolvedTemplateTypeMap(),
					$resolvedParametersAcceptor instanceof ExtendedParametersAcceptor ? $resolvedParametersAcceptor->getCallSiteVarianceMap() : TemplateTypeVarianceMap::createEmpty(),
					TemplateTypeVariance::createInvariant(),
				));
				$specifiedTypes = $this->defaultNarrowingHelper->specifyTypesFromAsserts($context, $expr, $asserts, $resolvedParametersAcceptor, $scope);
				if ($specifiedTypes !== null) {
					// see MethodCallHandler::specifyTypes() - the call's own key gets
					// the purity gate, the asserts narrow their subjects regardless
					return $specifiedTypes
						->unionWith($this->defaultStaticCallNarrowing($scope, $expr, $classResult, $context, $callSideEffects))
						->setRootExpr($specifiedTypes->getRootExpr());
				}
			}
		}

		return $this->defaultStaticCallNarrowing($scope, $expr, $classResult, $context, $callSideEffects);
	}

	/**
	 * The default truthy/falsey narrowing of the call expression itself, gated by
	 * the same purity check TypeSpecifier::create() applies: a static method with
	 * side effects (or an unknown method whose result is not remembered) is not
	 * narrowable - calling it twice may yield different values - so it contributes
	 * no entry. Mirrors create()'s StaticCall handling inside-out, without
	 * re-entering this expression through create().
	 *
	 * @param StaticCall $expr
	 */
	private function defaultStaticCallNarrowing(MutatingScope $scope, Expr $expr, ?ExpressionResult $classResult, TypeSpecifierContext $context, ?SideEffects $callSideEffects): SpecifiedTypes
	{
		// in the null context the call itself narrows nothing, narrowable or not
		if (!$context->null() && !$this->isStaticCallNarrowable($scope, $expr, $classResult, $callSideEffects)) {
			return (new SpecifiedTypes([], []))->setRootExpr($expr);
		}

		return $this->defaultNarrowingHelper->specifyDefaultTypes($expr, $context);
	}

	/**
	 * A call by a dynamic name, like `Shelf::{'get' . $kind}()`, is narrowable when every
	 * method the constant strings of its name name is.
	 *
	 * @param StaticCall $expr
	 */
	private function isStaticCallNarrowable(MutatingScope $scope, Expr $expr, ?ExpressionResult $classResult, ?SideEffects $callSideEffects): bool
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

		if ($expr->class instanceof Name) {
			$calleeType = $scope->resolveTypeByName($expr->class);
		} else {
			if ($classResult === null) {
				throw new ShouldNotHappenException();
			}
			$calleeType = $classResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		}

		foreach ($methodNames as $methodName) {
			$methodReflection = $scope->getMethodReflection($calleeType, $methodName);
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

	/**
	 * An explicit class name within the current hierarchy resolves to a
	 * StaticType, but calling a STATIC method through it binds `static` to the
	 * named class - demote to the plain object type so `A::retStatic()` is `A`,
	 * not `static(self)`. self/static/parent keep late static binding.
	 */
	private function resolveTypeByNameWithLateStaticBinding(MutatingScope $scope, Name $class, string $methodName): TypeWithClassName
	{
		$classType = $scope->resolveTypeByName($class);

		if (
			$classType instanceof StaticType
			&& !in_array($class->toLowerString(), ['self', 'static', 'parent'], true)
		) {
			$methodReflectionCandidate = $scope->getMethodReflection(
				$classType,
				$methodName,
			);
			if ($methodReflectionCandidate !== null && $methodReflectionCandidate->isStatic()) {
				$classType = $classType->getStaticObjectType();
			}
		}

		return $classType;
	}

	/**
	 * The `$this`, its native type and the class scope Closure::bind() binds
	 * its closure to, read from the stored results of the other arguments. A
	 * missing result means degenerate code (a closure passed where the bound
	 * $this/scope belongs) - priced as mixed instead of walking on demand.
	 *
	 * @return array{?Type, ?Type, list<non-empty-string>}
	 */
	private static function resolveClosureBindThis(StaticCall $expr, MutatingScope $scope, ExpressionResultStorage $storage): array
	{
		$readArgType = static function (Expr $argValue, bool $useNativeTypes) use ($scope, $storage): Type {
			$argResult = $storage->findExpressionResult($argValue);
			return $argResult !== null
				? $argResult->getTypeOnScope($scope, $useNativeTypes)
				: new MixedType();
		};
		$thisType = null;
		$nativeThisType = null;
		if (isset($expr->getArgs()[1])) {
			$argType = $readArgType($expr->getArgs()[1]->value, false);
			if (!$argType->isNull()->yes()) {
				$thisType = $argType;
			}

			$nativeArgType = $readArgType($expr->getArgs()[1]->value, true);
			if (!$nativeArgType->isNull()->yes()) {
				$nativeThisType = $nativeArgType;
			}
		}
		$scopeClasses = ['static'];
		if (isset($expr->getArgs()[2])) {
			$argValue = $expr->getArgs()[2]->value;
			$argValueType = $readArgType($argValue, false);

			$directClassNames = $argValueType->getObjectClassNames();
			if (count($directClassNames) > 0) {
				$scopeClasses = $directClassNames;
				$thisTypes = [];
				foreach ($directClassNames as $directClassName) {
					$thisTypes[] = new ObjectType($directClassName);
				}
				$thisType = TypeCombinator::union(...$thisTypes);
			} else {
				$thisType = $argValueType->getClassStringObjectType();
				$scopeClasses = $thisType->getObjectClassNames();
			}
		}
		return [$thisType, $nativeThisType, $scopeClasses];
	}

}
