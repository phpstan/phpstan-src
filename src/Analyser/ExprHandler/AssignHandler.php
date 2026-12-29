<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler;

use ArrayAccess;
use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Analyser\AssignTargetWalkMode;
use PHPStan\Analyser\ConditionalExpressionHolder;
use PHPStan\Analyser\ExpressionContext;
use PHPStan\Analyser\ExpressionResult;
use PHPStan\Analyser\ExpressionResultFactory;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\ExpressionTypeHolder;
use PHPStan\Analyser\ExprHandler;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\ExprHandler\Helper\IdenticalNarrowingHelper;
use PHPStan\Analyser\ExprHandler\Helper\MethodThrowPointHelper;
use PHPStan\Analyser\ExprHandler\Helper\NonNullabilityHelper;
use PHPStan\Analyser\ExprHandler\Helper\VirtualExprResultHelper;
use PHPStan\Analyser\Generics\ClosureSignatureInference;
use PHPStan\Analyser\Generics\TemplateArgumentConstraints;
use PHPStan\Analyser\Generics\TemplateArgumentObserver;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\InternalThrowPoint;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\PreparedAssignTarget;
use PHPStan\Analyser\PropertyHookThrowPointsResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeOps;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Analyser\StatementsHandler;
use PHPStan\Analyser\TypeSpecifierContext;
use PHPStan\Analyser\VarAnnotationProcessor;
use PHPStan\Analyser\VariableFlow;
use PHPStan\Analyser\VariableFlowBuilder;
use PHPStan\Analyser\VirtualAssignNodeCallback;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\Expr\ExistingArrayDimFetch;
use PHPStan\Node\Expr\ForeachValueByRefExpr;
use PHPStan\Node\Expr\IntertwinedVariableByReferenceWithExpr;
use PHPStan\Node\Expr\NativeTypeExpr;
use PHPStan\Node\Expr\OffsetWriteBaseExpr;
use PHPStan\Node\Expr\SetExistingOffsetValueTypeExpr;
use PHPStan\Node\Expr\SetOffsetValueTypeExpr;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Node\IssetExpr;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\PropertyAssignNode;
use PHPStan\Node\Variable\VariableWrite;
use PHPStan\Node\VariableAssignNode;
use PHPStan\Node\VirtualNode;
use PHPStan\Parser\VariableCopyVisitor;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayUnpackingHelper;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ConstantTypeHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticTypeFactory;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use TypeError;
use function array_key_exists;
use function array_key_last;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_slice;
use function count;
use function get_class;
use function in_array;
use function is_float;
use function is_int;
use function is_nan;
use function is_string;
use function spl_object_id;
use const PHP_INT_MAX;

/**
 * @implements ExprHandler<Assign|AssignRef>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/AssignHandler.cpp')]
final class AssignHandler implements ExprHandler
{

	private const TERNARY_ARM_EXCLUDED_VALUES_LIMIT = 3;

	private const DERIVED_CONDITIONAL_EXPRESSIONS_LIMIT = 16;

	private const DESTRUCTURED_MEMBERS_LIMIT = 8;

	private const DESTRUCTURED_VARIABLES_LIMIT = 8;

	/** The most members of a variable picking a read that the value read is tied to. */
	private const PICKER_MEMBERS_LIMIT = 8;

	/** Evaluations of one read for the members of all the variables picking it. */
	private const PICKER_EVALUATIONS_LIMIT = 16;

	private const ASSIGN_OP_BINARY_OPS = [
		Expr\AssignOp\BitwiseAnd::class => Expr\BinaryOp\BitwiseAnd::class,
		Expr\AssignOp\BitwiseOr::class => Expr\BinaryOp\BitwiseOr::class,
		Expr\AssignOp\BitwiseXor::class => Expr\BinaryOp\BitwiseXor::class,
		Expr\AssignOp\Coalesce::class => Expr\BinaryOp\Coalesce::class,
		Expr\AssignOp\Concat::class => Expr\BinaryOp\Concat::class,
		Expr\AssignOp\Div::class => Expr\BinaryOp\Div::class,
		Expr\AssignOp\Minus::class => Expr\BinaryOp\Minus::class,
		Expr\AssignOp\Mod::class => Expr\BinaryOp\Mod::class,
		Expr\AssignOp\Mul::class => Expr\BinaryOp\Mul::class,
		Expr\AssignOp\Plus::class => Expr\BinaryOp\Plus::class,
		Expr\AssignOp\Pow::class => Expr\BinaryOp\Pow::class,
		Expr\AssignOp\ShiftLeft::class => Expr\BinaryOp\ShiftLeft::class,
		Expr\AssignOp\ShiftRight::class => Expr\BinaryOp\ShiftRight::class,
	];

	public function __construct(
		private TemplateArgumentObserver $templateArgumentObserver,
		private VarAnnotationProcessor $varAnnotationProcessor,
		private ExprPrinter $exprPrinter,
		private MatchHandler $matchHandler,
		private TernaryHandler $ternaryHandler,
		private ExpressionResultFactory $expressionResultFactory,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		private IdenticalNarrowingHelper $identicalNarrowingHelper,
		private PropertyReflectionFinder $propertyReflectionFinder,
		private VirtualExprResultHelper $virtualExprResultHelper,
		private NonNullabilityHelper $nonNullabilityHelper,
		private VariableHandler $variableHandler,
		private ArrayDimFetchHandler $arrayDimFetchHandler,
		private PropertyFetchHandler $propertyFetchHandler,
		private StaticPropertyFetchHandler $staticPropertyFetchHandler,
		private MethodThrowPointHelper $methodThrowPointHelper,
		private PropertyHookThrowPointsResolver $propertyHookThrowPointsResolver,
		private StatementsHandler $statementsHandler,
		private ArrayUnpackingHelper $arrayUnpackingHelper,
		#[AutowiredParameter(ref: '%featureToggles.checkWholePhpVersionRange%')]
		private bool $checkWholePhpVersionRange,
	)
	{
	}

	public function supports(Expr $expr): bool
	{
		return $expr instanceof Assign || $expr instanceof AssignRef;
	}

	public function processExpr(NodeScopeResolver $nodeScopeResolver, Stmt $stmt, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage, callable $nodeCallback, ExpressionContext $context): ExpressionResult
	{
		$beforeScope = $scope;
		$target = $this->prepareTarget(
			$nodeScopeResolver,
			// `=&` writes nothing into the array element the variable is bound to
			$expr instanceof AssignRef ? $scope->invalidateExpression(new ForeachValueByRefExpr($expr->var)) : $scope,
			$storage,
			$stmt,
			$expr->var,
			$expr->expr,
			$nodeCallback,
			$context,
			AssignTargetWalkMode::assign(),
		);

		$valueBeforeScope = $target->getScope();
		$valueScope = $valueBeforeScope;
		$valueImpurePoints = [];
		if ($expr instanceof AssignRef) {
			$referencedExpr = $expr->expr;
			while ($referencedExpr instanceof ArrayDimFetch) {
				$referencedExpr = $referencedExpr->var;
			}

			if ($referencedExpr instanceof PropertyFetch || $referencedExpr instanceof StaticPropertyFetch) {
				$valueImpurePoints[] = new ImpurePoint(
					$valueScope,
					$expr,
					'propertyAssignByRef',
					'property assignment by reference',
					false,
				);
			}

			$valueScope = $valueScope->enterExpressionAssign($expr->expr);
		}

		$valueContext = $context;
		if ($expr->var instanceof Variable && is_string($expr->var->name)) {
			$valueContext = $valueContext->enterRightSideAssign(
				$expr->var->name,
				$expr->expr,
			);
		}

		$valueFlowWrite = $expr instanceof Assign ? VariableFlowBuilder::writeSite($expr->var, VariableWrite::KIND_ASSIGN, $valueScope, $storage) : null;
		$valueContext = $valueFlowWrite !== null ? $valueContext->enterDeep()->enterValueFlow($valueFlowWrite, true) : $valueContext->enterDeep();
		$assignedExprResult = $nodeScopeResolver->processExprNode($stmt, $expr->expr, $valueScope, $storage, $nodeCallback, $valueContext);
		$valueImpurePoints = array_merge($valueImpurePoints, $assignedExprResult->getImpurePoints());
		$valueScope = $assignedExprResult->getScope();

		if ($expr instanceof AssignRef) {
			$valueScope = $valueScope->exitExpressionAssign($expr->expr);
			if (
				$expr->expr instanceof ArrayDimFetch
				&& $expr->var instanceof Variable
				&& is_string($expr->var->name)
				&& $referencedExpr instanceof Variable
				&& $referencedExpr->name === $expr->var->name
			) {
				// writes to $node after `$node = &$node['key']` change this offset of what $node was a reference to
				$valueScope = $this->processVirtualAssign(
					$nodeScopeResolver,
					$valueScope,
					$storage,
					$stmt,
					$this->createDimFetchWithEvaluatedOffsets($nodeScopeResolver, $expr->expr, new Variable($expr->var->name), $storage),
					new TypeExpr(new MixedType()),
					new NoopNodeCallback(),
				)->getScope();
			}
			$valueScope = $valueScope->breakReference($expr->var);
		}

		$result = $this->applyWrite(
			$nodeScopeResolver,
			$target,
			$this->expressionResultFactory->create(
				$valueScope,
				beforeScope: $valueBeforeScope,
				expr: $expr->expr,
				hasYield: $assignedExprResult->hasYield(),
				isAlwaysTerminating: $assignedExprResult->isAlwaysTerminating(),
				throwPoints: $assignedExprResult->getThrowPoints(),
				impurePoints: $valueImpurePoints,
				typeCallback: static fn (bool $nativeTypesPromoted): Type => $nativeTypesPromoted ? $assignedExprResult->getNativeType() : $assignedExprResult->getType(),
				specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
			),
			$assignedExprResult,
			$stmt,
			$storage,
			$nodeCallback,
			$context,
		);
		$scope = $result->getScope();

		if (
			$expr instanceof AssignRef
			&& $expr->var instanceof Variable
			&& is_string($expr->var->name)
			&& $expr->expr instanceof Variable
			&& is_string($expr->expr->name)
		) {
			$varName = $expr->var->name;
			$refName = $expr->expr->name;
			// a plain variable read is scope state - no result or walk needed
			$type = $scope->hasVariableType($varName)->no() ? new ErrorType() : $scope->getVariableType($varName);
			$nativeScope = $scope->doNotTreatPhpDocTypesAsCertain();
			$nativeType = $nativeScope->hasVariableType($varName)->no() ? new ErrorType() : $nativeScope->getVariableType($varName);

			// When $varName is assigned, update $refName
			$scope = $scope->assignExpression(
				new IntertwinedVariableByReferenceWithExpr($varName, new Variable($refName), new Variable($varName)),
				$type,
				$nativeType,
			);

			// When $refName is assigned, update $varName
			$scope = $scope->assignExpression(
				new IntertwinedVariableByReferenceWithExpr($refName, new Variable($varName), new Variable($refName)),
				$type,
				$nativeType,
			);
		}

		$vars = $nodeScopeResolver->getAssignedVariables($expr->var);
		if (count($vars) > 0) {
			$varChangedScope = false;
			$scope = $this->varAnnotationProcessor->processVarAnnotation($scope, $vars, $stmt, $varChangedScope);
			if (!$varChangedScope) {
				$scope = $this->statementsHandler->processStmtVarAnnotation($nodeScopeResolver, $scope, $storage, $stmt, null, $nodeCallback);
			} else {
				// the @var tag is a declared type the assigned value flows into
				$templateArgumentFrame = $nodeScopeResolver->observingTemplateArgumentFrame($scope);
				if ($templateArgumentFrame !== null) {
					foreach ($vars as $var) {
						if ($scope->hasVariableType($var)->no()) {
							continue;
						}
						$scope = $scope->addTemplateArgumentConstraints($this->templateArgumentObserver->collectSend($scope->getVariableType($var), $assignedExprResult->getType()));
					}
				}
			}
		}

		$redundantType = $expr instanceof Assign
			? self::redundant($assignedExprResult, $expr->var, $storage)
			: null;
		$variableFlow = VariableFlow::sequence(
			VariableFlowBuilder::targetRead($expr->var, $storage, false),
			$assignedExprResult->getVariableFlow(),
			$valueFlowWrite !== null && $context->isValueConsumed() ? VariableFlow::inputs($valueFlowWrite->getId(), $context->getValueFlowTarget() !== null ? $context->getValueFlowTarget()->getId() : null) : null,
			// the write itself throws or runs code: a set hook, __set(), offsetSet(), a type that does not accept the value
			count($result->getThrowPoints()) > count($target->getThrowPoints()) + count($assignedExprResult->getThrowPoints()) ? VariableFlow::all(VariableFlow::READ_PROPERTIES) : null,
			VariableFlowBuilder::targetWrite($expr->var, VariableWrite::KIND_ASSIGN, $scope, $storage, $redundantType),
		);
		if ($expr instanceof Assign && $expr->expr instanceof Expr\Array_ && self::hasArrayReference($expr->expr)) {
			$variableFlow = VariableFlow::sequence($variableFlow, VariableFlowBuilder::escapeRoot($expr->var));
		}
		if ($expr instanceof AssignRef) {
			$variableFlow = VariableFlow::sequence($variableFlow, VariableFlowBuilder::escapeRoot($expr->var), VariableFlowBuilder::escapeRoot($expr->expr));
		}

		return $this->expressionResultFactory->create(
			$scope,
			beforeScope: $beforeScope,
			expr: $expr,
			variableFlow: $variableFlow,
			hasYield: $result->hasYield(),
			isAlwaysTerminating: $result->isAlwaysTerminating(),
			throwPoints: $result->getThrowPoints(),
			impurePoints: $result->getImpurePoints(),
			typeCallback: static fn (bool $nativeTypesPromoted): Type => $nativeTypesPromoted ? $assignedExprResult->getNativeType() : $assignedExprResult->getType(),
			specifyTypesCallback: $expr instanceof Assign ? $this->createSpecifyTypesCallback($expr, $assignedExprResult, $beforeScope, $storage) : fn (TypeSpecifierContext $context, bool $nativeTypesPromoted): SpecifiedTypes => $this->defaultNarrowingHelper->specifyDefaultTypes($expr, $context),
			createTypesCallback: $expr instanceof Assign ? $this->createCreateTypesCallback($expr, $assignedExprResult, $beforeScope) : null,
			dependencies: Dependencies::merge($assignedExprResult->getDependencies(), $result->getDependencies()),
		);
	}

	/**
	 * Results of a walked call's arguments (and of the count()-minus-one shape's
	 * call), keyed by the argument value expression - the sources the lazy
	 * assignment narrowing reads.
	 *
	 * @return array<int, ExpressionResult>
	 */
	private function captureAssignedCallArgResults(Expr $assignedExpr, ExpressionResultStorage $storage): array
	{
		$call = null;
		if ($assignedExpr instanceof FuncCall) {
			$call = $assignedExpr;
		} elseif ($assignedExpr instanceof Expr\BinaryOp\Minus && $assignedExpr->left instanceof FuncCall) {
			$call = $assignedExpr->left;
		}
		if ($call === null || $call->isPartialFunctionApplication()) {
			return [];
		}

		$argResults = [];
		foreach ($call->getArgs() as $arg) {
			$argResult = $storage->findExpressionResult($arg->value);
			if ($argResult === null) {
				continue;
			}

			$argResults[spl_object_id($arg->value)] = $argResult;
		}

		return $argResults;
	}

	/**
	 * A type constraint on an assignment constrains the assigned variable
	 * and the assigned expression - what TypeSpecifier::create() recovered
	 * by unwrapping assign chains. Nested assignments compose through the
	 * assigned expression's own result.
	 *
	 * @return Closure(Type, TypeSpecifierContext, bool): SpecifiedTypes
	 */
	private function createCreateTypesCallback(Assign $expr, ExpressionResult $assignedExprResult, MutatingScope $beforeScope): Closure
	{
		return function (Type $type, TypeSpecifierContext $context, bool $nativeTypesPromoted) use ($expr, $assignedExprResult, $beforeScope): SpecifiedTypes {
			$s = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;
			$types = $this->defaultNarrowingHelper->createSubjectTypes($s, $expr->var, null, $type, $context);

			return $types->unionWith(
				$this->defaultNarrowingHelper->createSubjectTypes($s, $expr->expr, $assignedExprResult, $type, $context),
			);
		};
	}

	/**
	 * New-world copy of the non-null contexts of specifyTypes(): the assigned
	 * variable narrows by the boolean outcome, plus the $arr[$key] inference
	 * after $key = array_key_first/array_key_last/array_search/array_find_key.
	 * The null-context inferences stay in specifyTypes() - result-based asks
	 * are always truthy or falsey.
	 *
	 * @return Closure(TypeSpecifierContext, bool): SpecifiedTypes
	 */
	private function createSpecifyTypesCallback(Assign $expr, ExpressionResult $assignedExprResult, MutatingScope $beforeScope, ExpressionResultStorage $storage): Closure
	{
		// the value expression's call arguments were walked as its children -
		// capture their results now so the lazy narrowing below reads them
		// instead of the storage
		$argResults = $this->captureAssignedCallArgResults($expr->expr, $storage);

		return function (TypeSpecifierContext $context, bool $nativeTypesPromoted) use ($expr, $assignedExprResult, $beforeScope, $argResults): SpecifiedTypes {
			$s = $nativeTypesPromoted ? $beforeScope->doNotTreatPhpDocTypesAsCertain() : $beforeScope;
			$argType = static function (Expr $e) use ($argResults, $s): Type {
				$result = $argResults[spl_object_id($e)] ?? null;
				if ($result !== null) {
					return $result->getTypeOnScope($s, $s->nativeTypesPromoted);
				}

				// every argument of the walked call has a captured result
				throw new ShouldNotHappenException();
			};
			if ($context->null()) {
				$assignedScope = $s->exitFirstLevelStatements();
				$specifiedTypes = $assignedExprResult->getSpecifiedTypesForScope($assignedScope, $context)->setRootExpr($expr);
				$specifiedTypes = $specifiedTypes->removeExpr($this->exprPrinter->printExpr($expr->var));
			} else {
				$specifiedTypes = $this->defaultNarrowingHelper->specifyDefaultTypes($expr->var, $context)->setRootExpr($expr);
			}

			// infer $arr[$key] after $key = array_key_first/last($arr)
			if (
				$expr->expr instanceof FuncCall
				&& $expr->expr->name instanceof Name
				&& !$expr->expr->isPartialFunctionApplication()
				&& in_array($expr->expr->name->toLowerString(), ['array_key_first', 'array_key_last'], true)
				&& count($expr->expr->getArgs()) >= 1
			) {
				$arrayArg = $expr->expr->getArgs()[0]->value;
				$arrayType = $argType($arrayArg);

				if ($arrayType->isArray()->yes()) {
					if ($context->true()) {
						$specifiedTypes = $specifiedTypes->unionWith(
							$this->defaultNarrowingHelper->createSubjectTypes($s, $arrayArg, null, new NonEmptyArrayType(), TypeSpecifierContext::createTrue()),
						);
						$isNonEmpty = true;
					} else {
						$isNonEmpty = $arrayType->isIterableAtLeastOnce()->yes();
					}

					if ($isNonEmpty) {
						$dimFetch = new ArrayDimFetch($arrayArg, $expr->var);
						$specifiedTypes = $specifiedTypes->unionWith(
							$this->defaultNarrowingHelper->createSubjectTypes($s, $dimFetch, null, $arrayType->getIterableValueType(), TypeSpecifierContext::createTrue()),
						);
					} elseif ($expr->var instanceof Variable && is_string($expr->var->name)) {
						$keyType = $assignedExprResult->getTypeOnScope($s, $s->nativeTypesPromoted);
						$nonNullKeyType = TypeCombinator::removeNull($keyType);
						if (!$nonNullKeyType instanceof NeverType) {
							$specifiedTypes = $specifiedTypes->unionWith(
								$this->createArrayDimFetchConditionalExpressionHolder($expr->var, $arrayArg, $nonNullKeyType, $arrayType->getIterableValueType()),
							);
						}
					}
				}
			}

			// infer $arr[$key] after $key = array_search($needle, $arr) or $key = array_find_key($arr, $callback)
			if (
				$expr->expr instanceof FuncCall
				&& $expr->expr->name instanceof Name
				&& !$expr->expr->isPartialFunctionApplication()
				&& count($expr->expr->getArgs()) >= 2
			) {
				$funcName = $expr->expr->name->toLowerString();
				$arrayArg = null;
				$sentinelType = null;
				$isStrictArraySearch = false;

				if ($funcName === 'array_search') {
					$arrayArg = $expr->expr->getArgs()[1]->value;
					$sentinelType = new ConstantBooleanType(false);
					$isStrictArraySearch = count($expr->expr->getArgs()) >= 3 && $argType($expr->expr->getArgs()[2]->value)->isTrue()->yes();
				} elseif ($funcName === 'array_find_key') {
					$arrayArg = $expr->expr->getArgs()[0]->value;
					$sentinelType = new NullType();
				}

				if ($arrayArg !== null) {
					$arrayType = $argType($arrayArg);

					if ($arrayType->isArray()->yes()) {
						if ($context->true()) {
							$specifiedTypes = $specifiedTypes->unionWith(
								$this->defaultNarrowingHelper->createSubjectTypes($s, $arrayArg, null, new NonEmptyArrayType(), TypeSpecifierContext::createTrue()),
							);

							$dimFetch = new ArrayDimFetch($arrayArg, $expr->var);

							if ($isStrictArraySearch) {
								$needleType = $argType($expr->expr->getArgs()[0]->value);
								$dimFetchType = TypeCombinator::intersect($needleType, $arrayType->getIterableValueType());
							} else {
								$dimFetchType = $arrayType->getIterableValueType();
							}

							$specifiedTypes = $specifiedTypes->unionWith(
								$this->defaultNarrowingHelper->createSubjectTypes($s, $dimFetch, null, $dimFetchType, TypeSpecifierContext::createTrue()),
							);
						} elseif ($expr->var instanceof Variable && is_string($expr->var->name)) {
							$keyType = $assignedExprResult->getTypeOnScope($s, $s->nativeTypesPromoted);
							$narrowedKeyType = TypeCombinator::remove($keyType, $sentinelType);
							if (!$narrowedKeyType instanceof NeverType) {
								if ($isStrictArraySearch) {
									$needleType = $argType($expr->expr->getArgs()[0]->value);
									$dimFetchType = TypeCombinator::intersect($needleType, $arrayType->getIterableValueType());
								} else {
									$dimFetchType = $arrayType->getIterableValueType();
								}
								$specifiedTypes = $specifiedTypes->unionWith(
									$this->createArrayDimFetchConditionalExpressionHolder($expr->var, $arrayArg, $narrowedKeyType, $dimFetchType),
								);
							}
						}
					}
				}
			}

			if ($context->null()) {
				// infer $arr[$key] after $key = array_rand($arr)
				if (
					$expr->expr instanceof FuncCall
					&& $expr->expr->name instanceof Name
					&& !$expr->expr->isPartialFunctionApplication()
					&& in_array($expr->expr->name->toLowerString(), ['array_rand'], true)
					&& count($expr->expr->getArgs()) >= 1
				) {
					$numArg = null;
					$args = $expr->expr->getArgs();
					$arrayArg = $args[0]->value;
					if (count($args) > 1) {
						$numArg = $args[1]->value;
					}
					$one = new ConstantIntegerType(1);
					$arrayType = $argType($arrayArg);

					if (
						$arrayType->isArray()->yes()
						&& $arrayType->isIterableAtLeastOnce()->yes()
						&& ($numArg === null || $one->isSuperTypeOf($argType($numArg))->yes())
					) {
						$dimFetch = new ArrayDimFetch($arrayArg, $expr->var);

						return $specifiedTypes->unionWith(
							$this->defaultNarrowingHelper->createSubjectTypes($s, $dimFetch, null, $arrayType->getIterableValueType(), TypeSpecifierContext::createTrue()),
						);
					}
				}

				// infer $list[$count] after $count = count($list) - 1
				if (
					$expr->expr instanceof Expr\BinaryOp\Minus
					&& $expr->expr->left instanceof FuncCall
					&& $expr->expr->left->name instanceof Name
					&& !$expr->expr->left->isPartialFunctionApplication()
					&& $expr->expr->right instanceof Node\Scalar\Int_
					&& $expr->expr->right->value === 1
					&& in_array($expr->expr->left->name->toLowerString(), ['count', 'sizeof'], true)
					&& count($expr->expr->left->getArgs()) >= 1
				) {
					$arrayArg = $expr->expr->left->getArgs()[0]->value;
					$arrayType = $argType($arrayArg);
					if (
						$arrayType->isList()->yes()
						&& $arrayType->isIterableAtLeastOnce()->yes()
					) {
						$dimFetch = new ArrayDimFetch($arrayArg, $expr->var);

						return $specifiedTypes->unionWith(
							$this->defaultNarrowingHelper->createSubjectTypes($s, $dimFetch, null, $arrayType->getIterableValueType(), TypeSpecifierContext::createTrue()),
						);
					}
				}
			}

			return $specifiedTypes;
		};
	}

	/** The offsets are replaced by their types, so that walking the result does not repeat their side effects. */
	private function createDimFetchWithEvaluatedOffsets(NodeScopeResolver $nodeScopeResolver, ArrayDimFetch $dimFetch, Variable $root, ExpressionResultStorage $storage): ArrayDimFetch
	{
		return new ArrayDimFetch(
			$dimFetch->var instanceof ArrayDimFetch ? $this->createDimFetchWithEvaluatedOffsets($nodeScopeResolver, $dimFetch->var, $root, $storage) : $root,
			$dimFetch->dim !== null ? new TypeExpr($nodeScopeResolver->readStoredResult($dimFetch->dim, $storage)->getType()) : null,
		);
	}

	/**
	 * Writes what a call assigns to an argument passed by reference. The
	 * reference is bound when the argument is evaluated, so the write goes to
	 * the offsets the argument had then: `f($a[$i++], $i = 5)`.
	 *
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function processByRefArgumentWrite(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, Node\Stmt $stmt, Expr $argValue, NativeTypeExpr $writtenType, callable $nodeCallback): MutatingScope
	{
		return $this->processVirtualAssign(
			$nodeScopeResolver,
			$scope,
			$storage,
			$stmt,
			$this->createEvaluatedTarget($nodeScopeResolver, $argValue, $scope, $storage),
			$writtenType,
			$nodeCallback,
		)->getScope();
	}

	/**
	 * The already walked target, with the parts that another walk on the given
	 * scope would evaluate differently replaced by the types they had.
	 */
	public function createEvaluatedTarget(NodeScopeResolver $nodeScopeResolver, Expr $target, MutatingScope $scope, ExpressionResultStorage $storage): Expr
	{
		if ($target instanceof Variable) {
			if (is_string($target->name)) {
				return $target;
			}

			$name = $this->createEvaluatedPart($nodeScopeResolver, $target->name, $scope, $storage);

			return $name === $target->name ? $target : new Variable($name, self::getPositionAttributes($target));
		}

		if ($target instanceof ArrayDimFetch) {
			$var = $this->createEvaluatedTarget($nodeScopeResolver, $target->var, $scope, $storage);
			$dim = $target->dim !== null ? $this->createEvaluatedPart($nodeScopeResolver, $target->dim, $scope, $storage) : null;

			return $var === $target->var && $dim === $target->dim ? $target : new ArrayDimFetch($var, $dim, self::getPositionAttributes($target));
		}

		if ($target instanceof PropertyFetch) {
			$var = $this->createEvaluatedTarget($nodeScopeResolver, $target->var, $scope, $storage);
			$name = $target->name instanceof Expr ? $this->createEvaluatedPart($nodeScopeResolver, $target->name, $scope, $storage) : $target->name;

			return $var === $target->var && $name === $target->name ? $target : new PropertyFetch($var, $name, self::getPositionAttributes($target));
		}

		if ($target instanceof StaticPropertyFetch) {
			$class = $target->class instanceof Expr ? $this->createEvaluatedPart($nodeScopeResolver, $target->class, $scope, $storage) : $target->class;
			$name = $target->name instanceof Expr ? $this->createEvaluatedPart($nodeScopeResolver, $target->name, $scope, $storage) : $target->name;

			return $class === $target->class && $name === $target->name ? $target : new StaticPropertyFetch($class, $name, self::getPositionAttributes($target));
		}

		return $this->createEvaluatedPart($nodeScopeResolver, $target, $scope, $storage);
	}

	private function createEvaluatedPart(NodeScopeResolver $nodeScopeResolver, Expr $expr, MutatingScope $scope, ExpressionResultStorage $storage): Expr
	{
		$result = $nodeScopeResolver->readStoredResult($expr, $storage);

		return $result->isRepeatableOnScope($scope) ? $expr : new NativeTypeExpr($result->getType(), $result->getNativeType());
	}

	/**
	 * @return array{startLine: int, endLine: int}
	 */
	private static function getPositionAttributes(Expr $expr): array
	{
		return ['startLine' => $expr->getStartLine(), 'endLine' => $expr->getEndLine()];
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function processVirtualAssign(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, Node\Stmt $stmt, Expr $var, Expr $assignedExpr, callable $nodeCallback, ?ExpressionResult $assignedExprResult = null): ExpressionResult
	{
		// work off an available result for the assigned expr: passed by the
		// caller, or fabricated from a type-carrying virtual node - threaded
		// straight into applyWrite() so its reads compose instead of falling
		// back to on-demand pricing of the type, the truthy/falsey narrowing,
		// and the synthetic sentinel comparisons
		if (
			$assignedExprResult === null
			&& ($assignedExpr instanceof TypeExpr || $assignedExpr instanceof NativeTypeExpr)
			&& $storage->findExpressionResult($assignedExpr) === null
		) {
			$assignedExprResult = $this->virtualExprResultHelper->createTypeExprResult($scope, $assignedExpr);
		}

		$virtualAssignNodeCallback = VirtualAssignNodeCallback::create($nodeCallback);
		$target = $this->prepareTarget(
			$nodeScopeResolver,
			$scope,
			$storage,
			$stmt,
			$var,
			$assignedExpr,
			$virtualAssignNodeCallback,
			ExpressionContext::createDeep(),
			AssignTargetWalkMode::virtualAssign(),
		);

		return $this->applyWrite(
			$nodeScopeResolver,
			$target,
			$this->expressionResultFactory->create(
				$target->getScope(),
				beforeScope: $target->getScope(),
				expr: $assignedExpr,
				hasYield: false,
				isAlwaysTerminating: false,
				throwPoints: [],
				impurePoints: [],
				typeCallback: static fn () => new MixedType(),
				specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
			),
			$assignedExprResult,
			$stmt,
			$storage,
			$virtualAssignNodeCallback,
			ExpressionContext::createDeep(),
		);
	}

	/**
	 * The pre-value half of an assignment: walks the target's sub-expressions
	 * (root, dimensions, receiver, dynamic name) in PHP's evaluation order and
	 * captures everything applyWrite() needs into a PreparedAssignTarget. The
	 * caller processes the assigned value on PreparedAssignTarget::getScope()
	 * between the two calls.
	 *
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function prepareTarget(
		NodeScopeResolver $nodeScopeResolver,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		Node\Stmt $stmt,
		Expr $var,
		Expr $assignedExpr,
		callable $nodeCallback,
		ExpressionContext $context,
		AssignTargetWalkMode $mode,
	): PreparedAssignTarget
	{
		// The raw target's node callback fires after the walk below composed and
		// stored the target's read result, with the scope captured at entry -
		// a synchronously invoked rule (the plain resolver, PHP < 8.1) then
		// answers its asks from the storage instead of re-walking on demand,
		// same as NodeScopeResolver::processExprNodeInternal().
		$prepared = $this->doPrepareTarget($nodeScopeResolver, $scope, $storage, $stmt, $var, $assignedExpr, $nodeCallback, $context, $mode);
		$nodeScopeResolver->callNodeCallback($nodeCallback, $var, $mode->enterExpressionAssign() ? $scope->enterExpressionAssign($var) : $scope, $storage);

		return $prepared;
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	private function doPrepareTarget(
		NodeScopeResolver $nodeScopeResolver,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		Node\Stmt $stmt,
		Expr $var,
		Expr $assignedExpr,
		callable $nodeCallback,
		ExpressionContext $context,
		AssignTargetWalkMode $mode,
	): PreparedAssignTarget
	{
		$enterExpressionAssign = $mode->enterExpressionAssign();
		$targetReadResult = null;
		$targetChainResults = [];
		$beforeScope = $scope;
		$hasYield = false;
		$throwPoints = [];
		$impurePoints = [];
		$isAlwaysTerminating = false;
		$isAssignOp = $assignedExpr instanceof Expr\AssignOp && !$enterExpressionAssign;
		if ($var instanceof Variable) {
			$variableNameResult = null;
			if ($mode->producesTargetReadResult()) {
				// `$lvalue OP= ...` reads the old value of `$lvalue`; the write walk
				// processes a Variable target only as an assignment target, never as
				// a read. The read result is composed here without a walk - the
				// ??= read with isset() semantics (mirroring CoalesceHandler's
				// left-side processing, with the isset descriptor - bug-13623).
				if (!is_string($var->name)) {
					// `$$name OP= ...` evaluates the name before reading the old
					// value: walk it once here, the write flow consumes the result
					$variableNameResult = $nodeScopeResolver->processExprNode($stmt, $var->name, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
					$hasYield = $variableNameResult->hasYield();
					$throwPoints = $variableNameResult->getThrowPoints();
					$impurePoints = $variableNameResult->getImpurePoints();
					$isAlwaysTerminating = $variableNameResult->isAlwaysTerminating();
					$scope = $variableNameResult->getScope();
				}
				$readScope = $scope;
				if ($mode->issetSemanticsForRead()) {
					$nonNullabilityResult = $this->nonNullabilityHelper->ensureNonNullability($scope, $var);
					$readScope = $nodeScopeResolver->lookForSetAllowedUndefinedExpressions($nonNullabilityResult->getScope(), $var);
				}
				$targetReadResult = $this->variableHandler->composeResult($nodeScopeResolver, $var, $variableNameResult, $storage, $readScope);
				if ($mode->issetSemanticsForRead()) {
					$targetChainResults[spl_object_id($var)] = $targetReadResult;
				}
			}

			return new PreparedAssignTarget(
				PreparedAssignTarget::KIND_VARIABLE,
				$var,
				$assignedExpr,
				$beforeScope,
				$scope,
				$enterExpressionAssign,
				$isAssignOp,
				$hasYield,
				$throwPoints,
				$impurePoints,
				$isAlwaysTerminating,
				targetReadResult: $targetReadResult,
				targetChainResults: $targetChainResults,
				variableNameResult: $variableNameResult,
				dependencies: $variableNameResult?->getDependencies(),
			);
		}

		if ($var instanceof ArrayDimFetch) {
			$dimFetchStack = [];
			$originalVar = $var;
			$scopeBeforeTargetWalk = $scope;
			while ($var instanceof ArrayDimFetch) {
				$dimFetchStack[] = $var;
				$var = $var->var;
			}

			// 1. eval root expr
			// The root is read to obtain the container that receives the offset write, so a
			// property root must resolve to its readable type (not its writable one) even
			// though it sits on the left-hand side of the assignment.
			if ($enterExpressionAssign) {
				$scope = $scope->enterExpressionAssign($var, false);
			}
			$varResult = $nodeScopeResolver->processExprNode($stmt, $var, $scope, $storage, $nodeCallback, $context->enterDeep());
			$hasYield = $varResult->hasYield();
			$throwPoints = $varResult->getThrowPoints();
			$impurePoints = $varResult->getImpurePoints();
			$isAlwaysTerminating = $varResult->isAlwaysTerminating();
			$scope = $varResult->getScope();
			if ($enterExpressionAssign) {
				$scope = $scope->exitExpressionAssign($var);
			}

			// 1b. build the write chain (Set*OffsetValueTypeExpr nesting) after
			// the root walk, so a property base's holder and current types are
			// read from its stored result instead of pricing the unwalked fetch
			$assignedPropertyExpr = $this->getWrittenExpr($assignedExpr);
			$chainVar = $originalVar;
			while ($chainVar instanceof ArrayDimFetch) {
				$varForSetOffsetValue = $chainVar->var;
				if ($varForSetOffsetValue instanceof PropertyFetch || $varForSetOffsetValue instanceof StaticPropertyFetch) {
					$varForSetOffsetValue = new TypeExpr($this->getOriginalPropertyType($nodeScopeResolver, $varForSetOffsetValue, $scope));
				}

				if (
					$chainVar === $originalVar
					&& $chainVar->dim !== null
					&& $scopeBeforeTargetWalk->hasExpressionType($chainVar)->yes()
				) {
					$assignedPropertyExpr = new SetExistingOffsetValueTypeExpr(
						$varForSetOffsetValue,
						$chainVar->dim,
						$assignedPropertyExpr,
					);
				} else {
					$assignedPropertyExpr = new SetOffsetValueTypeExpr(
						$varForSetOffsetValue,
						$chainVar->dim,
						$assignedPropertyExpr,
					);
				}
				$chainVar = $chainVar->var;
			}

			// 2. eval dimensions
			$offsetTypes = [];
			$offsetNativeTypes = [];
			$dimResults = [];
			$deferredDimFetchResults = [];
			$dimFetchStack = array_reverse($dimFetchStack);
			$lastDimKey = array_key_last($dimFetchStack);
			$previousLinkResult = $varResult;
			foreach ($dimFetchStack as $key => $dimFetch) {
				$dimExpr = $dimFetch->dim;
				$callbackScope = $scope;

				if ($dimExpr === null) {
					$offsetTypes[] = [null, $dimFetch];
					$offsetNativeTypes[] = [null, $dimFetch];
					$dimResults[$key] = null;
					$fabricatedResult = $this->expressionResultFactory->create(
						$scope,
						beforeScope: $scope,
						expr: $dimFetch,
						hasYield: false,
						isAlwaysTerminating: false,
						throwPoints: [],
						impurePoints: [],
						typeCallback: static fn (): Type => new NeverType(),
						specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
					);
					$deferredDimFetchResults[] = [$dimFetch, $fabricatedResult];
					$previousLinkResult = $fabricatedResult;

				} else {
					if ($enterExpressionAssign) {
						$scope->enterExpressionAssign($dimExpr);
					}
					// process the dimension first, then consume its ExpressionResult
					// (single-pass inside-out) rather than reading it before processExprNode()
					$result = $nodeScopeResolver->processExprNode($stmt, $dimExpr, $scope, $storage, $nodeCallback, $context->enterDeep());
					$dimResults[$key] = $result;
					$offsetTypes[] = [$result->getType(), $dimFetch];
					$offsetNativeTypes[] = [$result->getNativeType(), $dimFetch];
					$hasYield = $hasYield || $result->hasYield();
					$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
					$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
					$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();

					$dimNodeResult = $result;
					$fabricatedResult = $this->expressionResultFactory->create(
						$scope,
						beforeScope: $scope,
						expr: $dimFetch,
						hasYield: false,
						isAlwaysTerminating: false,
						throwPoints: [],
						impurePoints: [],
						typeCallback: static function (bool $nativeTypesPromoted) use ($previousLinkResult, $dimNodeResult, $scope): Type {
							$s = $nativeTypesPromoted ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope;

							return $previousLinkResult->getTypeOnScope($s, $s->nativeTypesPromoted)->getOffsetValueType($dimNodeResult->getTypeOnScope($s, $s->nativeTypesPromoted));
						},
						specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
					);
					$deferredDimFetchResults[] = [$dimFetch, $fabricatedResult];
					$previousLinkResult = $fabricatedResult;
					$scope = $result->getScope();

					if ($enterExpressionAssign) {
						$scope = $scope->exitExpressionAssign($dimExpr);
					}
				}

				// The whole target's callback fires in prepareTarget() after the
				// walk; an intermediate link's fires here, after its dimension was
				// processed and its write-flavoured result stored, so callback-side
				// asks answer from the storage with the link's entry scope.
				if ($key === $lastDimKey) {
					continue;
				}

				$nodeScopeResolver->storeExpressionResult($storage, $dimFetch, $previousLinkResult);
				$nodeScopeResolver->callNodeCallback($nodeCallback, $dimFetch, $enterExpressionAssign ? $callbackScope->enterExpressionAssign($dimFetch) : $callbackScope, $storage);
			}

			if ($mode->issetSemanticsForRead()) {
				// `$lvalue ??= ...` reads the chain with isset() semantics. The root
				// and dimensions were just walked, so each chain link's read is
				// composed from their results - no re-walk. The reads carry the isset
				// descriptor (bug-13623) and are stored, which is what parked rule
				// asks observe; the write-flavoured results below then replace them
				// in storage, exactly as before.
				$nonNullabilityResult = $this->nonNullabilityHelper->ensureNonNullability($scope, $originalVar);
				$readScope = $nodeScopeResolver->lookForSetAllowedUndefinedExpressions($nonNullabilityResult->getScope(), $originalVar);
				$levelReadResult = $varResult;
				foreach ($dimFetchStack as $key => $dimFetch) {
					$levelReadResult = $this->arrayDimFetchHandler->composeResult($nodeScopeResolver, $stmt, $dimFetch, $dimResults[$key], $levelReadResult, $storage, $context, $readScope, $levelReadResult->getScope(), $readScope);
					$nodeScopeResolver->storeExpressionResult($storage, $dimFetch, $levelReadResult);
					$targetChainResults[spl_object_id($dimFetch)] = $levelReadResult;
					if ($dimFetch->dim === null || $dimResults[$key] === null) {
						continue;
					}

					$targetChainResults[spl_object_id($dimFetch->dim)] = $dimResults[$key];
				}
				$targetReadResult = $levelReadResult;
				// the root (and, when it is itself a fetch chain, its links) was
				// stored by its own walk above
				$this->defaultNarrowingHelper->captureChainResults($var, $storage, $targetChainResults);
			} elseif ($mode->producesTargetReadResult()) {
				// `$lvalue OP= ...`: the value the target reads is the write-flavoured
				// result of the whole chain, fabricated above
				[, $targetReadResult] = $deferredDimFetchResults[count($deferredDimFetchResults) - 1];
			}
			foreach ($deferredDimFetchResults as [$deferredDimFetch, $deferredResult]) {
				$nodeScopeResolver->storeExpressionResult($storage, $deferredDimFetch, $deferredResult);
			}
			// the root and the dimensions, and the classes in the types at the offsets
			$targetDependencies = [$varResult->getDependencies()];
			foreach ($dimResults as $dimResult) {
				if ($dimResult === null) {
					continue;
				}

				$targetDependencies[] = $dimResult->getDependencies();
			}
			$linkTypes = [];
			foreach ($deferredDimFetchResults as [$deferredDimFetch, $deferredResult]) {
				if ($deferredDimFetch->dim === null) {
					continue;
				}

				$linkTypes[] = $deferredResult->getType();
			}
			$targetDependencies[] = Dependencies::create($beforeScope->getFile(), $linkTypes);
			$targetDependencies = Dependencies::merge(...$targetDependencies);
			// the chain link the write's ArrayAccess::offsetSet would be invoked on:
			// the second-outermost link, or the root for a single-dimension target
			$offsetSetTargetResult = count($deferredDimFetchResults) >= 2
				? $deferredDimFetchResults[count($deferredDimFetchResults) - 2][1]
				: $varResult;

			return new PreparedAssignTarget(
				PreparedAssignTarget::KIND_ARRAY_DIM_FETCH,
				$originalVar,
				$assignedExpr,
				$beforeScope,
				$scope,
				$enterExpressionAssign,
				$isAssignOp,
				$hasYield,
				$throwPoints,
				$impurePoints,
				$isAlwaysTerminating,
				rootVar: $var,
				varResult: $varResult,
				dimFetchStack: $dimFetchStack,
				assignedPropertyExpr: $assignedPropertyExpr,
				offsetTypes: $offsetTypes,
				offsetNativeTypes: $offsetNativeTypes,
				offsetSetTargetResult: $offsetSetTargetResult,
				targetReadResult: $targetReadResult,
				targetChainResults: $targetChainResults,
				dependencies: $targetDependencies,
			);
		}

		if ($var instanceof PropertyFetch) {
			$scopeBeforeVar = $scope;
			$objectResult = $nodeScopeResolver->processExprNode($stmt, $var->var, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
			$hasYield = $objectResult->hasYield();
			$throwPoints = $objectResult->getThrowPoints();
			$impurePoints = $objectResult->getImpurePoints();
			$isAlwaysTerminating = $objectResult->isAlwaysTerminating();
			$scope = $objectResult->getScope();

			$propertyName = null;
			$propertyNameResult = null;
			if ($var->name instanceof Node\Identifier) {
				$propertyName = $var->name->name;
			} else {
				$propertyNameResult = $nodeScopeResolver->processExprNode($stmt, $var->name, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
				$hasYield = $hasYield || $propertyNameResult->hasYield();
				$throwPoints = array_merge($throwPoints, $propertyNameResult->getThrowPoints());
				$impurePoints = array_merge($impurePoints, $propertyNameResult->getImpurePoints());
				$isAlwaysTerminating = $isAlwaysTerminating || $propertyNameResult->isAlwaysTerminating();
				$scope = $propertyNameResult->getScope();
			}

			$scopeBeforeAssignEval = $scope;
			if ($mode->issetSemanticsForRead()) {
				// `$lvalue ??= ...` reads the property with isset() semantics: the
				// read is composed from the just-walked receiver and name results -
				// no re-walk - and carries the isset descriptor (bug-13623). Stored
				// so parked rule asks observe the read flavour, exactly as they
				// observed the former pre-read's store.
				$nonNullabilityResult = $this->nonNullabilityHelper->ensureNonNullability($scope, $var);
				$readScope = $nodeScopeResolver->lookForSetAllowedUndefinedExpressions($nonNullabilityResult->getScope(), $var);
				$targetReadResult = $this->propertyFetchHandler->composeResult($nodeScopeResolver, $var, $objectResult, $propertyNameResult, $scopeBeforeVar, $readScope);
				$nodeScopeResolver->storeExpressionResult($storage, $var, $targetReadResult);
				$this->defaultNarrowingHelper->captureChainResults($var, $storage, $targetChainResults);
			}
			// The raw target fetch was emitted to node callbacks at the top of
			// prepareTarget() but the assign flow never processes it as a
			// read. Compose and store it once here from the receiver's and
			// name's results, so askers parked on it (property rules) resume
			// with its pre-assign type. What the target depends on is read from
			// it too.
			$parkedReadResult = $this->propertyFetchHandler->composeResult($nodeScopeResolver, $var, $objectResult, $propertyNameResult, $scopeBeforeVar, $scopeBeforeAssignEval);
			$nodeScopeResolver->storeExpressionResult($storage, $var, $parkedReadResult);
			if ($mode->producesTargetReadResult() && !$mode->issetSemanticsForRead()) {
				$targetReadResult = $parkedReadResult;
			}

			return new PreparedAssignTarget(
				PreparedAssignTarget::KIND_PROPERTY_FETCH,
				$var,
				$assignedExpr,
				$beforeScope,
				$scope,
				$enterExpressionAssign,
				$isAssignOp,
				$hasYield,
				$throwPoints,
				$impurePoints,
				$isAlwaysTerminating,
				objectResult: $objectResult,
				propertyName: $propertyName,
				targetReadResult: $targetReadResult,
				targetChainResults: $targetChainResults,
				dependencies: $parkedReadResult->getDependencies(),
			);
		}

		if ($var instanceof Expr\StaticPropertyFetch) {
			$classResult = null;
			if ($var->class instanceof Node\Name) {
				$propertyHolderType = $scope->resolveTypeByName($var->class);
			} else {
				$classResult = $nodeScopeResolver->processExprNode($stmt, $var->class, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
				$propertyHolderType = $classResult->getType();
				$hasYield = $classResult->hasYield();
				$throwPoints = $classResult->getThrowPoints();
				$impurePoints = $classResult->getImpurePoints();
				$isAlwaysTerminating = $classResult->isAlwaysTerminating();
				$scope = $classResult->getScope();
			}

			$propertyName = null;
			$propertyNameResult = null;
			if ($var->name instanceof Node\Identifier) {
				$propertyName = $var->name->name;
			} else {
				$propertyNameResult = $nodeScopeResolver->processExprNode($stmt, $var->name, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
				$hasYield = $hasYield || $propertyNameResult->hasYield();
				$throwPoints = array_merge($throwPoints, $propertyNameResult->getThrowPoints());
				$impurePoints = array_merge($impurePoints, $propertyNameResult->getImpurePoints());
				$isAlwaysTerminating = $isAlwaysTerminating || $propertyNameResult->isAlwaysTerminating();
				$scope = $propertyNameResult->getScope();
			}

			$scopeBeforeAssignEval = $scope;
			if ($mode->issetSemanticsForRead()) {
				// Same as the PropertyFetch branch above: the ??= read is composed
				// from the just-walked class/name results on the isset-semantics
				// scope - no re-walk.
				$nonNullabilityResult = $this->nonNullabilityHelper->ensureNonNullability($scope, $var);
				$readScope = $nodeScopeResolver->lookForSetAllowedUndefinedExpressions($nonNullabilityResult->getScope(), $var);
				$targetReadResult = $this->staticPropertyFetchHandler->composeResult($var, $classResult, $propertyNameResult, $readScope);
				$nodeScopeResolver->storeExpressionResult($storage, $var, $targetReadResult);
				$this->defaultNarrowingHelper->captureChainResults($var, $storage, $targetChainResults);
			}
			// Same as the PropertyFetch branch above: the emitted target fetch
			// needs a stored result for parked askers.
			$parkedReadResult = $this->staticPropertyFetchHandler->composeResult($var, $classResult, $propertyNameResult, $scopeBeforeAssignEval);
			$nodeScopeResolver->storeExpressionResult($storage, $var, $parkedReadResult);
			if ($mode->producesTargetReadResult() && !$mode->issetSemanticsForRead()) {
				$targetReadResult = $parkedReadResult;
			}

			return new PreparedAssignTarget(
				PreparedAssignTarget::KIND_STATIC_PROPERTY_FETCH,
				$var,
				$assignedExpr,
				$beforeScope,
				$scope,
				$enterExpressionAssign,
				$isAssignOp,
				$hasYield,
				$throwPoints,
				$impurePoints,
				$isAlwaysTerminating,
				propertyName: $propertyName,
				propertyHolderType: $propertyHolderType,
				targetReadResult: $targetReadResult,
				targetChainResults: $targetChainResults,
				dependencies: $parkedReadResult->getDependencies(),
			);
		}

		if ($var instanceof List_) {
			return new PreparedAssignTarget(
				PreparedAssignTarget::KIND_LIST,
				$var,
				$assignedExpr,
				$beforeScope,
				$scope,
				$enterExpressionAssign,
				$isAssignOp,
				$hasYield,
				$throwPoints,
				$impurePoints,
				$isAlwaysTerminating,
			);
		}

		if ($var instanceof ExistingArrayDimFetch) {
			$originalVar = $var;
			$dimFetchStack = [];
			$assignedPropertyExpr = $this->getWrittenExpr($assignedExpr);
			while ($var instanceof ExistingArrayDimFetch) {
				$varForSetOffsetValue = $var->getVar();
				if ($varForSetOffsetValue instanceof PropertyFetch || $varForSetOffsetValue instanceof StaticPropertyFetch) {
					$varForSetOffsetValue = new TypeExpr($this->getOriginalPropertyType($nodeScopeResolver, $varForSetOffsetValue, $scope));
				}
				$assignedPropertyExpr = new SetExistingOffsetValueTypeExpr(
					$varForSetOffsetValue,
					$var->getDim(),
					$assignedPropertyExpr,
				);
				$dimFetchStack[] = $var;
				$var = $var->getVar();
			}

			// the chain links reference the original, already-processed AST nodes
			// (see the Unset_ handling) - read their stored results, no walk
			$varResult = $nodeScopeResolver->readStoredResult($var, $storage);

			$offsetTypes = [];
			$offsetNativeTypes = [];
			foreach (array_reverse($dimFetchStack) as $dimFetch) {
				$dimResult = $nodeScopeResolver->readStoredResult($dimFetch->getDim(), $storage);
				$offsetTypes[] = [$dimResult->getType(), $dimFetch];
				$offsetNativeTypes[] = [$dimResult->getNativeType(), $dimFetch];
			}

			return new PreparedAssignTarget(
				PreparedAssignTarget::KIND_EXISTING_ARRAY_DIM_FETCH,
				$originalVar,
				$assignedExpr,
				$beforeScope,
				$scope,
				$enterExpressionAssign,
				$isAssignOp,
				$hasYield,
				$throwPoints,
				$impurePoints,
				$isAlwaysTerminating,
				rootVar: $var,
				varResult: $varResult,
				assignedPropertyExpr: $assignedPropertyExpr,
				existingOffsetTypes: $offsetTypes,
				existingOffsetNativeTypes: $offsetNativeTypes,
			);
		}

		$varResult = $nodeScopeResolver->processExprNode($stmt, $var, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
		$hasYield = $varResult->hasYield();
		$throwPoints = array_merge($throwPoints, $varResult->getThrowPoints());
		$impurePoints = array_merge($impurePoints, $varResult->getImpurePoints());
		$isAlwaysTerminating = $varResult->isAlwaysTerminating();
		$scope = $varResult->getScope();

		if ($mode->producesTargetReadResult()) {
			// a synthetic op=/??= target (e.g. InvalidBinaryOperationRule's
			// TypeExpr-operand clone priced on demand): the walk above already
			// priced the target as a read - its result is the read
			$targetReadResult = $varResult;
			if ($mode->issetSemanticsForRead()) {
				$targetChainResults[spl_object_id($var)] = $varResult;
			}
		}

		return new PreparedAssignTarget(
			PreparedAssignTarget::KIND_FALLBACK,
			$var,
			$assignedExpr,
			$beforeScope,
			$scope,
			$enterExpressionAssign,
			$isAssignOp,
			$hasYield,
			$throwPoints,
			$impurePoints,
			$isAlwaysTerminating,
			targetReadResult: $targetReadResult,
			targetChainResults: $targetChainResults,
			dependencies: $varResult->getDependencies(),
		);
	}

	/**
	 * The post-value half of an assignment: performs the write and its
	 * bookkeeping (narrowing, conditional expressions, node callbacks) for a
	 * target walked by prepareTarget(), consuming the caller-processed value
	 * result. $valueResult carries the value evaluation's scope and points;
	 * $assignedValueResult is the result standing for the assigned expression
	 * itself (the value to write) - null lets the reads fall back to stored
	 * results or on-demand pricing.
	 *
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function applyWrite(
		NodeScopeResolver $nodeScopeResolver,
		PreparedAssignTarget $target,
		ExpressionResult $valueResult,
		?ExpressionResult $assignedValueResult,
		Node\Stmt $stmt,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		ExpressionContext $context,
	): ExpressionResult
	{
		$kind = $target->getKind();
		$var = $target->getVar();
		$assignedExpr = $target->getAssignedExpr();
		$beforeScope = $target->getBeforeScope();
		$scope = $target->getScope();
		$enterExpressionAssign = $target->enterExpressionAssign();
		$isAssignOp = $target->isAssignOp();
		$hasYield = $target->hasYield();
		$throwPoints = $target->getThrowPoints();
		$impurePoints = $target->getImpurePoints();
		$isAlwaysTerminating = $target->isAlwaysTerminating();
		$writeDependencies = [$target->getDependencies()];
		if ($kind === PreparedAssignTarget::KIND_VARIABLE) {
			if (!$var instanceof Variable) {
				throw new ShouldNotHappenException();
			}
			$result = $valueResult;
			// a read-modify-write target walked its dynamic name in prepareTarget()
			$hasYield = $hasYield || $result->hasYield();
			$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();
			$scopeBeforeAssignEval = $scope;
			$scope = $result->getScope();
			if (is_string($var->name)) {
				if (in_array($var->name, Scope::SUPERGLOBAL_VARIABLES, true)) {
					$impurePoints[] = new ImpurePoint($scopeBeforeAssignEval, $var, 'superglobal', 'assign to superglobal variable', true);
				}
				$assignedExpr = $this->unwrapAssign($assignedExpr);
				// the caller-passed value result; a nested assign chain's value is the
				// innermost assigned expression, whose result comes from the storage
				// the walk just wrote into (the one read this method cannot avoid)
				$storedAssignedExprResult = $assignedExpr === $target->getAssignedExpr()
					? $assignedValueResult ?? $storage->findExpressionResult($assignedExpr)
					: $storage->findExpressionResult($assignedExpr);
				$type = $this->readAssignedValueType($nodeScopeResolver, $storedAssignedExprResult, $assignedExpr, $scopeBeforeAssignEval);

				$conditionalExpressions = [];
				if ($assignedExpr instanceof Ternary) {
					// a short ternary's truthy arm is its condition
					$if = $assignedExpr->if;
					$if ??= $assignedExpr->cond;
					// the walk already evaluated the arms on the cond-filtered
					// scopes - read the captured results instead of re-walking
					$capturedTernary = $this->ternaryHandler->getCapturedResults($assignedExpr);
					if ($capturedTernary !== null) {
						[$ternaryCondResult, $ternaryIfResult, $ternaryElseResult] = $capturedTernary;
						$condScope = $ternaryCondResult->getScope();
						$truthySpecifiedTypes = $ternaryCondResult->getSpecifiedTypesForScope($condScope, TypeSpecifierContext::createTruthy());
						$falseySpecifiedTypes = $ternaryCondResult->getSpecifiedTypesForScope($condScope, TypeSpecifierContext::createFalsey());
						$truthyType = $ternaryIfResult->getType();
						$falseyType = $ternaryElseResult->getType();
						// the arm scopes the value-implied narrowings below are read on -
						// the captured path never needed them, the unwalked one builds
						// the same pair to re-price the arms
						$truthyScope = $condScope->applySpecifiedTypes($truthySpecifiedTypes);
						$falsyScope = $condScope->applySpecifiedTypes($falseySpecifiedTypes);
					} else {
						$condScope = $nodeScopeResolver->processExprNode($stmt, $assignedExpr->cond, $scope, $storage->duplicate(), new NoopNodeCallback(), ExpressionContext::createDeep(resolveTemplateArguments: false))->getScope();
						$truthySpecifiedTypes = $this->defaultNarrowingHelper->specifyTypesForNode($condScope, $assignedExpr->cond, TypeSpecifierContext::createTruthy());
						$falseySpecifiedTypes = $this->defaultNarrowingHelper->specifyTypesForNode($condScope, $assignedExpr->cond, TypeSpecifierContext::createFalsey());
						$truthyScope = $condScope->applySpecifiedTypes($truthySpecifiedTypes);
						$falsyScope = $condScope->applySpecifiedTypes($falseySpecifiedTypes);
						// the arms of this unwalked ternary are re-priced on the
						// narrowed cond scopes - scope state answers plain reads,
						// anything else is priced on demand
						$truthyType = $nodeScopeResolver->findScopeStateType($if, $truthyScope)
							?? $nodeScopeResolver->processSyntheticOnDemand($if, $truthyScope)->getTypeOnScope($truthyScope, $truthyScope->nativeTypesPromoted);
						$falseyType = $nodeScopeResolver->findScopeStateType($assignedExpr->else, $falsyScope)
							?? $nodeScopeResolver->processSyntheticOnDemand($assignedExpr->else, $falsyScope)->getTypeOnScope($falsyScope, $falsyScope->nativeTypesPromoted);
					}

					// The variable can prove an arm was taken even when the arm types overlap:
					// the part of an arm's type not producible by the other arm implies that
					// arm's condition outcome. With fully disjoint arms both remainders are
					// the full arm types. Disjointness is checked in both directions because
					// isSuperTypeOf() is not symmetric for constant arrays that are not
					// sealed - array{'a'} is a supertype of array{'a', 'b'} - and a remainder
					// matching values of the other arm would prove the wrong outcome.
					$truthyRemainder = TypeCombinator::remove($truthyType, $falseyType);
					if ($falseyType->isSuperTypeOf($truthyRemainder)->no() && $truthyRemainder->isSuperTypeOf($falseyType)->no()) {
						$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $condScope, $storage, $var->name, $conditionalExpressions, $truthySpecifiedTypes, $truthyRemainder, $impurePoints, $assignedExpr, $storedAssignedExprResult);
						$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $condScope, $storage, $var->name, $conditionalExpressions, $truthySpecifiedTypes, $truthyRemainder, $impurePoints, $assignedExpr, $storedAssignedExprResult);
						$conditionalExpressions = $this->processTernaryArmValueImpliedTypesAfterAssign($nodeScopeResolver, $truthyScope, $storage, $var->name, $conditionalExpressions, $if, $truthyRemainder, $falseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
					}
					$falseyRemainder = TypeCombinator::remove($falseyType, $truthyType);
					if ($truthyType->isSuperTypeOf($falseyRemainder)->no() && $falseyRemainder->isSuperTypeOf($truthyType)->no()) {
						$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $condScope, $storage, $var->name, $conditionalExpressions, $falseySpecifiedTypes, $falseyRemainder, $impurePoints, $assignedExpr, $storedAssignedExprResult);
						$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $condScope, $storage, $var->name, $conditionalExpressions, $falseySpecifiedTypes, $falseyRemainder, $impurePoints, $assignedExpr, $storedAssignedExprResult);
						$conditionalExpressions = $this->processTernaryArmValueImpliedTypesAfterAssign($nodeScopeResolver, $falsyScope, $storage, $var->name, $conditionalExpressions, $assignedExpr->else, $falseyRemainder, $truthyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
					}

					$conditionalExpressions = $this->mergeConditionalExpressions(
						$conditionalExpressions,
						$this->processTernaryArmScopesForConditionalExpressionsAfterAssign($scopeBeforeAssignEval, $truthyScope, $falsyScope, $var->name, $truthyType, $falseyType, $impurePoints, $assignedExpr),
					);
				}

				if ($assignedExpr instanceof Match_) {
					$conditionalExpressions = $this->mergeConditionalExpressions(
						$conditionalExpressions,
						$this->processMatchForConditionalExpressionsAfterAssign($scopeBeforeAssignEval, $var->name, $assignedExpr),
					);
				}

				$assignedArgResult = $this->identicalNarrowingHelper->captureFirstArgResult($assignedExpr, $storage);

				if ($assignedExpr instanceof FuncCall) {
					$conditionalExpressions = $this->processInArrayForConditionalExpressionsAfterAssign($nodeScopeResolver, $scopeBeforeAssignEval, $var->name, $conditionalExpressions, $assignedExpr, $type, $impurePoints);
				}

				$conditionalExpressions = $this->processDerivedConditionalExpressionsAfterAssign($nodeScopeResolver, $scopeBeforeAssignEval, $var->name, $conditionalExpressions, $assignedExpr, $type, $impurePoints);

				$pickerMemberHolders = $this->createPickerMemberConditionalExpressionHolders($nodeScopeResolver, $scopeBeforeAssignEval, $scope, $var->name, [$var->name], $assignedExpr, $assignedValueResult?->getVariableFlow(), $type, false);
				if ($pickerMemberHolders !== []) {
					$conditionalExpressions = $this->mergeConditionalExpressions($conditionalExpressions, ['$' . $var->name => $pickerMemberHolders]);
				}

				$truthyType = TypeCombinator::removeFalsey($type);
				// Value comparison, not identity: remove() happens to hand back the very same
				// instance when it removes nothing, but that is not part of its contract — the
				// falsey loop below already compares with equals(). The identity check is only
				// a fast path (equals() has no such shortcut, and no-op removal is the common
				// case here).
				if ($truthyType !== $type && !$truthyType->equals($type)) {
					$truthySpecifiedTypes = $storedAssignedExprResult !== null
						? $storedAssignedExprResult->getSpecifiedTypesForScope($scope, TypeSpecifierContext::createTruthy())
						: $this->defaultNarrowingHelper->specifyTypesForNode($scope, $assignedExpr, TypeSpecifierContext::createTruthy());
					$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $truthySpecifiedTypes, $truthyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
					$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $truthySpecifiedTypes, $truthyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);

					$falseyType = TypeCombinator::intersect($type, StaticTypeFactory::falsey());
					$falseySpecifiedTypes = $storedAssignedExprResult !== null
						? $storedAssignedExprResult->getSpecifiedTypesForScope($scope, TypeSpecifierContext::createFalsey())
						: $this->defaultNarrowingHelper->specifyTypesForNode($scope, $assignedExpr, TypeSpecifierContext::createFalsey());
					$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $falseySpecifiedTypes, $falseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
					$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $falseySpecifiedTypes, $falseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
				}

				foreach ([null, false, 0, 0.0, '', '0', []] as $falseyScalar) {
					$falseyType = ConstantTypeHelper::getTypeFromValue($falseyScalar);
					$withoutFalseyType = TypeCombinator::remove($type, $falseyType);
					if (
						$withoutFalseyType->equals($type)
						|| $withoutFalseyType->equals($truthyType)
					) {
						continue;
					}

					if ($falseyScalar === null) {
						$astNode = new ConstFetch(new Name('null'));
					} elseif ($falseyScalar === false) {
						$astNode = new ConstFetch(new Name('false'));
					} elseif ($falseyScalar === 0) {
						$astNode = new Node\Scalar\Int_($falseyScalar);
					} elseif ($falseyScalar === 0.0) {
						$astNode = new Node\Scalar\Float_($falseyScalar);
					} elseif (in_array($falseyScalar, ['', '0'], true)) {
						$astNode = new Node\Scalar\String_($falseyScalar);
					} elseif ($falseyScalar === []) {
						$astNode = new Node\Expr\Array_($falseyScalar);
					}

					// the identical verdict of "assigned expr vs the sentinel":
					// the loop guarantees the sentinel is a possible value, so
					// only always-the-sentinel is decided
					$identicalTypeCallback = static fn (): Type => $type->equals($falseyType)
						? new ConstantBooleanType(true)
						: new BooleanType();

					$notIdenticalSpecifiedTypes = $storedAssignedExprResult !== null
						? $this->identicalNarrowingHelper->specifyIdenticalAgainstType($assignedExpr, $storedAssignedExprResult, $astNode, $falseyType, TypeSpecifierContext::createFalse(), $scope, $assignedArgResult, $identicalTypeCallback)
						: null;
					$notIdenticalSpecifiedTypes ??= $this->defaultNarrowingHelper->specifyTypesForNode($scope, new Expr\BinaryOp\NotIdentical($assignedExpr, $astNode), TypeSpecifierContext::createTrue());
					$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $notIdenticalSpecifiedTypes, $withoutFalseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
					$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $notIdenticalSpecifiedTypes, $withoutFalseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);

					$identicalSpecifiedTypes = $storedAssignedExprResult !== null
						? $this->identicalNarrowingHelper->specifyIdenticalAgainstType($assignedExpr, $storedAssignedExprResult, $astNode, $falseyType, TypeSpecifierContext::createTrue(), $scope, $assignedArgResult, $identicalTypeCallback)
						: null;
					$identicalSpecifiedTypes ??= $this->defaultNarrowingHelper->specifyTypesForNode($scope, new Expr\BinaryOp\Identical($assignedExpr, $astNode), TypeSpecifierContext::createTrue());
					$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $identicalSpecifiedTypes, $falseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
					$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $scope, $storage, $var->name, $conditionalExpressions, $identicalSpecifiedTypes, $falseyType, $impurePoints, $assignedExpr, $storedAssignedExprResult);
				}

				$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($var, $this->getWrittenExpr($assignedExpr)), $scopeBeforeAssignEval, $storage);

				$nativeType = $this->readAssignedValueType($nodeScopeResolver, $storedAssignedExprResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain());
				$scope = $scope->assignVariable(
					$var->name,
					$type,
					$nativeType,
					TrinaryLogic::createYes(),
					[],
				)->assignObjectAlias($var->name, $assignedExpr)->assignNarrowedFrom($var->name, $assignedExpr);
				if ($var->getAttribute(VariableCopyVisitor::ATTRIBUTE_NAME) === $assignedExpr) {
					if ($assignedExpr instanceof Variable) {
						$scope = $scope->assignValueCopy($var, $assignedExpr);
					} elseif (
						$storedAssignedExprResult !== null
						&& $this->defaultNarrowingHelper->isSubjectValueRemembered($storedAssignedExprResult, $assignedExpr)
						&& $this->isExistingProperty($nodeScopeResolver, $assignedExpr, $scope)
					) {
						$scope = $scope->specifyExpressionType($assignedExpr, $type, $nativeType, TrinaryLogic::createYes())
							->assignValueCopy($var, $assignedExpr);
					}
				}
				foreach ($conditionalExpressions as $exprString => $holders) {
					$scope = $scope->addConditionalExpressions((string) $exprString, $holders);
				}

				if ($assignedExpr instanceof Expr\Array_) {
					$scope = $this->processArrayByRefItems($nodeScopeResolver, $scope, $storage, $var->name, $assignedExpr, new Variable($var->name));
				}
			} else {
				$nameExprResult = $target->getVariableNameResult();
				if ($nameExprResult === null) {
					// Read-modify-write targets already evaluated the dynamic name in prepareTarget().
					$nameExprResult = $nodeScopeResolver->processExprNode($stmt, $var->name, $scope, $storage, $nodeCallback, $context->withoutValueFlow());
					$hasYield = $hasYield || $nameExprResult->hasYield();
					$throwPoints = array_merge($throwPoints, $nameExprResult->getThrowPoints());
					$impurePoints = array_merge($impurePoints, $nameExprResult->getImpurePoints());
					$isAlwaysTerminating = $isAlwaysTerminating || $nameExprResult->isAlwaysTerminating();
					$scope = $nameExprResult->getScope();
				}
				$storedAssignedExprResult = $assignedValueResult ?? $storage->findExpressionResult($assignedExpr);
				$scope = $this->assignDynamicVariable(
					$scope,
					$nameExprResult,
					$this->readAssignedValueType($nodeScopeResolver, $storedAssignedExprResult, $assignedExpr, $scopeBeforeAssignEval),
					$this->readAssignedValueType($nodeScopeResolver, $storedAssignedExprResult, $assignedExpr, $scopeBeforeAssignEval->doNotTreatPhpDocTypesAsCertain()),
				);
			}
		} elseif ($kind === PreparedAssignTarget::KIND_ARRAY_DIM_FETCH) {
			if (!$var instanceof ArrayDimFetch) {
				throw new ShouldNotHappenException();
			}
			$var = $target->getRootVar();
			$varResult = $target->getVarResult();
			$dimFetchStack = $target->getDimFetchStack();
			$assignedPropertyExpr = $target->getAssignedPropertyExpr();
			$offsetTypes = $target->getOffsetTypes();
			$offsetNativeTypes = $target->getOffsetNativeTypes();
			// 3. eval assigned expr first, then read the assigned value on the pre-eval
			// scope - so the read consumes the now-stored result of $assignedExpr (and
			// of its operands) instead of pricing unprocessed nodes (mirrors the
			// Variable branch above). The ??= left side's optional array{} branch is
			// preserved by the coalesce typeCallback carrying the isset descriptor, not
			// by reading a stale resolvedTypes cache (bug-13623).
			$scopeBeforeAssignEval = $scope;
			$result = $valueResult;
			$hasYield = $hasYield || $result->hasYield();
			$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();
			$scope = $result->getScope();

			// read from the storage the walk just wrote into - the scope's storage
			// stack misses it on loop-convergence passes (the temp storage is never
			// pushed), which fell back to a full on-demand re-walk of the assigned
			// expression for both flavours
			$storedValueResult = $assignedValueResult ?? $storage->findExpressionResult($assignedExpr);
			$nativeScopeBeforeAssignEval = $scopeBeforeAssignEval->doNotTreatPhpDocTypesAsCertain();
			$valueToWrite = $this->readAssignedValueType($nodeScopeResolver, $storedValueResult, $assignedExpr, $scopeBeforeAssignEval);
			$nativeValueToWrite = $this->readAssignedValueType($nodeScopeResolver, $storedValueResult, $assignedExpr, $nativeScopeBeforeAssignEval);
			// the value the write puts in, before the chain walk below rebuilds
			// $valueToWrite into the containers of the enclosing dimensions
			$writtenValueType = $valueToWrite;

			[$varType, $varNativeType] = $this->resolveContainerTypesAfterAssignedExprEval($nodeScopeResolver, $var, $varResult, $scope, $scopeBeforeAssignEval, $storage);

			// 4. compose types
			$isImplicitArrayCreation = $this->isImplicitArrayCreation($dimFetchStack, $scope);
			if ($isImplicitArrayCreation->yes()) {
				$varType = new ConstantArrayType([], []);
				$varNativeType = new ConstantArrayType([], []);
			}
			$offsetValueType = $varType;
			$offsetNativeValueType = $varNativeType;

			[$valueToWrite, $additionalExpressions] = $this->produceArrayDimFetchAssignValueToWrite($nodeScopeResolver, $dimFetchStack, $offsetTypes, $offsetValueType, $valueToWrite, $scope, $storage, $scope);

			if (!$offsetValueType->equals($offsetNativeValueType) || !$valueToWrite->equals($nativeValueToWrite)) {
				[$nativeValueToWrite, $additionalNativeExpressions] = $this->produceArrayDimFetchAssignValueToWrite($nodeScopeResolver, $dimFetchStack, $offsetNativeTypes, $offsetNativeValueType, $nativeValueToWrite, $scope, $storage, $scope->doNotTreatPhpDocTypesAsCertain());
			} else {
				$rewritten = false;
				foreach ($offsetTypes as $i => [$offsetType]) {
					[$offsetNativeType] = $offsetNativeTypes[$i];

					if ($offsetType === null) {
						if ($offsetNativeType !== null) {
							throw new ShouldNotHappenException();
						}

						continue;
					} elseif ($offsetNativeType === null) {
						throw new ShouldNotHappenException();
					}
					if ($offsetType->equals($offsetNativeType)) {
						continue;
					}

					[$nativeValueToWrite] = $this->produceArrayDimFetchAssignValueToWrite($nodeScopeResolver, $dimFetchStack, $offsetNativeTypes, $offsetNativeValueType, $nativeValueToWrite, $scope, $storage, $scope->doNotTreatPhpDocTypesAsCertain());
					$rewritten = true;
					break;
				}

				if (!$rewritten) {
					$nativeValueToWrite = $valueToWrite;
				}
			}

			if ($varType->isArray()->yes() || !(new ObjectType(ArrayAccess::class))->isSuperTypeOf($varType)->yes()) {
				if ($var instanceof Variable && is_string($var->name)) {
					$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($var, new TypeExpr($valueToWrite)), $scopeBeforeAssignEval, $storage);
					// writing one literal offset of an array leaves the others as they were
					$writtenArrayKey = null;
					if (
						!$isImplicitArrayCreation->yes()
						&& $varType->isArray()->yes()
						&& $dimFetchStack[0]->dim !== null
					) {
						$writtenArrayKey = ScopeOps::getLiteralArrayKeyType($dimFetchStack[0]->dim);
					}
					$scope = $scope->assignVariable(
						$var->name,
						$valueToWrite,
						$nativeValueToWrite,
						TrinaryLogic::createYes(),
						[],
						$writtenArrayKey,
					);
					if ($nodeScopeResolver->observingTemplateArgumentFrame($scope) !== null) {
						// the array's value type may absorb the closures written into it
						$scope = $scope->addTemplateArgumentConstraints(ClosureSignatureInference::collectAbsorbed($writtenValueType, $valueToWrite));
					}
				} else {
					if ($var instanceof PropertyFetch || $var instanceof StaticPropertyFetch) {
						$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $assignedPropertyExpr, $isAssignOp), $scopeBeforeAssignEval, $storage);
						if ($var instanceof PropertyFetch && $var->name instanceof Node\Identifier && !$isAssignOp) {
							// the chain root's receiver was walked by prepareTarget()
							$scope = $scope->assignInitializedProperty($nodeScopeResolver->readStoredResult($var->var, $storage)->getTypeOnScope($scope, $scope->nativeTypesPromoted), $var->name->toString());
						}
					}
					$scope = $scope->assignExpression(
						$var,
						$valueToWrite,
						$nativeValueToWrite,
					);
				}
			} else {
				if ($var instanceof Variable) {
					$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($var, $assignedPropertyExpr), $scopeBeforeAssignEval, $storage);
				} elseif ($var instanceof PropertyFetch || $var instanceof StaticPropertyFetch) {
					$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $assignedPropertyExpr, $isAssignOp), $scopeBeforeAssignEval, $storage);
					if ($var instanceof PropertyFetch && $var->name instanceof Node\Identifier && !$isAssignOp) {
						// the chain root's receiver was walked by prepareTarget()
						$scope = $scope->assignInitializedProperty($nodeScopeResolver->readStoredResult($var->var, $storage)->getTypeOnScope($scope, $scope->nativeTypesPromoted), $var->name->toString());
					}
				}
			}

			if (
				(!$var instanceof Variable || !is_string($var->name) || in_array($var->name, Scope::SUPERGLOBAL_VARIABLES, true))
				&& $nodeScopeResolver->observingTemplateArgumentFrame($scope) !== null
			) {
				// an offset of a property or a superglobal: whoever reads it later
				// can invoke the closures written into it with anything
				$scope = $scope->addTemplateArgumentConstraints($this->templateArgumentObserver->collectEscape($writtenValueType));
			}

			foreach ($additionalExpressions as $k => $additionalExpression) {
				[$expr, $type] = $additionalExpression;
				$nativeType = $type;
				if (isset($additionalNativeExpressions[$k])) {
					[, $nativeType] = $additionalNativeExpressions[$k];
				}

				$scope = $scope->assignExpression($expr, $type, $nativeType);
			}

			// the second-outermost chain link's result (for a single-dimension
			// target: the root), threaded from the walk
			$setVarType = $target->getOffsetSetTargetResult()->getTypeOnScope($scope, $scope->nativeTypesPromoted);
			if (
				!$setVarType instanceof ErrorType
				&& !$setVarType->isArray()->yes()
				&& !(new ObjectType(ArrayAccess::class))->isSuperTypeOf($setVarType)->no()
			) {
				$scope = $scope->addTemplateArgumentConstraints($this->collectOffsetSetUsage(
					$nodeScopeResolver,
					$scope,
					$setVarType,
					$offsetTypes[count($offsetTypes) - 1][0],
					$writtenValueType,
				));
				$throwPoints = array_merge($throwPoints, $this->methodThrowPointHelper->getThrowPointsForCallOnType(
					$scope,
					$context,
					$setVarType,
					new MethodCall(new TypeExpr($setVarType), 'offsetSet'),
				));
			}
		} elseif ($kind === PreparedAssignTarget::KIND_PROPERTY_FETCH) {
			if (!$var instanceof PropertyFetch) {
				throw new ShouldNotHappenException();
			}
			$objectResult = $target->getObjectResult();
			$propertyName = $target->getPropertyName();
			$scopeBeforeAssignEval = $scope;
			$result = $valueResult;
			$hasYield = $hasYield || $result->hasYield();
			$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();
			$scope = $result->getScope();

			if ($var->name instanceof Expr) {
				$supportsPropertyHooks = $scope->getPhpVersion()->supportsPropertyHooks();
				if ($this->checkWholePhpVersionRange ? !$supportsPropertyHooks->no() : $supportsPropertyHooks->yes()) {
					$throwPoints[] = InternalThrowPoint::createImplicit($scope, $var);
				}
			}

			$propertyHolderType = $objectResult->getType();
			if ($propertyName !== null && $propertyHolderType->hasInstanceProperty($propertyName)->yes()) {
				$propertyReflection = $propertyHolderType->getInstanceProperty($propertyName, $scope);
				$assignedExprType = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope);
				$templateArgumentFrame = $nodeScopeResolver->observingTemplateArgumentFrame($scope);
				if ($templateArgumentFrame !== null) {
					$scope = $scope->addTemplateArgumentConstraints($this->templateArgumentObserver->collectSend($propertyReflection->getWritableType(), $assignedExprType));
				}
				$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $this->getWrittenExpr($assignedExpr), $isAssignOp), $scopeBeforeAssignEval, $storage);
				if ($propertyReflection->canChangeTypeAfterAssignment()) {
					if ($propertyReflection->hasNativeType()) {
						$propertyNativeType = $propertyReflection->getNativeType();

						$assignedTypeIsCompatible = $propertyNativeType->isSuperTypeOf($assignedExprType)->yes();
						if (!$assignedTypeIsCompatible) {
							foreach (TypeUtils::flattenTypes($propertyNativeType) as $type) {
								if ($type->isSuperTypeOf($assignedExprType)->yes()) {
									$assignedTypeIsCompatible = true;
									break;
								}
							}
						}

						if ($assignedTypeIsCompatible) {
							$scope = $scope->assignExpression($var, $assignedExprType, $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain()));
							$scope = $this->assignValueCopyToProperty($scope, $var, $assignedExpr, $propertyReflection, $propertyName);
						} else {
							$scope = $scope->assignExpression(
								$var,
								TypeCombinator::intersect($assignedExprType->toCoercedArgumentType($scope->isDeclareStrictTypes()), $propertyNativeType),
								TypeCombinator::intersect($this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain())->toCoercedArgumentType($scope->isDeclareStrictTypes()), $propertyNativeType),
							);
						}
					} else {
						$scope = $scope->assignExpression($var, $assignedExprType, $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain()));
						$scope = $this->assignValueCopyToProperty($scope, $var, $assignedExpr, $propertyReflection, $propertyName);
					}
				}
				$declaringClass = $propertyReflection->getDeclaringClass();
				if ($declaringClass->hasNativeProperty($propertyName)) {
					$nativeProperty = $declaringClass->getNativeProperty($propertyName);
					$propertyNativeType = $nativeProperty->getNativeType();

					$assignedTypeIsCompatible = $propertyNativeType->isSuperTypeOf($assignedExprType)->yes();
					if (!$assignedTypeIsCompatible && !$assignedExprType instanceof MixedType) {
						foreach (TypeUtils::flattenTypes($assignedExprType->toCoercedArgumentType(true)) as $type) {
							$accepts = $propertyNativeType->accepts($type, true);
							if ($accepts->yes()) {
								$assignedTypeIsCompatible = true;
								continue;
							}
							$assignedTypeIsCompatible = false;
							break;
						}
					}

					if (
						!$assignedTypeIsCompatible
					) {
						$throwPoints[] = InternalThrowPoint::createExplicit($scope, new ObjectType(TypeError::class), $assignedExpr, false);
					}
					$supportsPropertyHooks = $scope->getPhpVersion()->supportsPropertyHooks();
					if ($this->checkWholePhpVersionRange ? !$supportsPropertyHooks->no() : $supportsPropertyHooks->yes()) {
						$throwPoints = array_merge($throwPoints, $this->propertyHookThrowPointsResolver->getThrowPointsFromPropertyHook($scope, $var, $nativeProperty, 'set'));
					}
					if ($enterExpressionAssign) {
						$scope = $scope->assignInitializedProperty($propertyHolderType, $propertyName);
					}
				}
			} else {
				// fallback
				$assignedExprType = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope);
				$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $this->getWrittenExpr($assignedExpr), $isAssignOp), $scopeBeforeAssignEval, $storage);
				$scope = $scope->assignExpression($var, $assignedExprType, $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain()));
				// simulate dynamic property assign by __set to get throw points
				if (!$propertyHolderType->hasMethod('__set')->no()) {
					$throwPoints = array_merge($throwPoints, $this->methodThrowPointHelper->getThrowPointsForCallOnType(
						$scope,
						$context,
						$propertyHolderType,
						new MethodCall($var->var, '__set'),
					));
				}
			}

		} elseif ($kind === PreparedAssignTarget::KIND_STATIC_PROPERTY_FETCH) {
			if (!$var instanceof Expr\StaticPropertyFetch) {
				throw new ShouldNotHappenException();
			}
			$propertyHolderType = $target->getPropertyHolderType();
			$propertyName = $target->getPropertyName();
			$scopeBeforeAssignEval = $scope;
			$result = $valueResult;
			$hasYield = $hasYield || $result->hasYield();
			$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();
			$scope = $result->getScope();

			if ($propertyName !== null) {
				$propertyReflection = $scope->getStaticPropertyReflection($propertyHolderType, $propertyName);
				$assignedExprType = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope);
				if ($propertyReflection !== null) {
					$templateArgumentFrame = $nodeScopeResolver->observingTemplateArgumentFrame($scope);
					if ($templateArgumentFrame !== null) {
						$scope = $scope->addTemplateArgumentConstraints($this->templateArgumentObserver->collectSend($propertyReflection->getWritableType(), $assignedExprType));
					}
				}
				$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $this->getWrittenExpr($assignedExpr), $isAssignOp), $scopeBeforeAssignEval, $storage);
				if ($propertyReflection !== null && $propertyReflection->canChangeTypeAfterAssignment()) {
					if ($propertyReflection->hasNativeType()) {
						$propertyNativeType = $propertyReflection->getNativeType();
						$assignedTypeIsCompatible = $propertyNativeType->isSuperTypeOf($assignedExprType)->yes();

						if (!$assignedTypeIsCompatible) {
							foreach (TypeUtils::flattenTypes($propertyNativeType) as $type) {
								if ($type->isSuperTypeOf($assignedExprType)->yes()) {
									$assignedTypeIsCompatible = true;
									break;
								}
							}
						}

						if ($assignedTypeIsCompatible) {
							$scope = $scope->assignExpression($var, $assignedExprType, $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain()));
							$scope = $this->assignValueCopyToProperty($scope, $var, $assignedExpr, $propertyReflection, $propertyName);
						} else {
							$scope = $scope->assignExpression(
								$var,
								TypeCombinator::intersect($assignedExprType->toCoercedArgumentType($scope->isDeclareStrictTypes()), $propertyNativeType),
								TypeCombinator::intersect($this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain())->toCoercedArgumentType($scope->isDeclareStrictTypes()), $propertyNativeType),
							);
						}
					} else {
						$scope = $scope->assignExpression($var, $assignedExprType, $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain()));
						$scope = $this->assignValueCopyToProperty($scope, $var, $assignedExpr, $propertyReflection, $propertyName);
					}
				}
			} else {
				// fallback
				$assignedExprType = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope);
				$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $this->getWrittenExpr($assignedExpr), $isAssignOp), $scopeBeforeAssignEval, $storage);
				$scope = $scope->assignExpression($var, $assignedExprType, $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain()));
			}
		} elseif ($kind === PreparedAssignTarget::KIND_LIST) {
			if (!$var instanceof List_) {
				throw new ShouldNotHappenException();
			}
			$result = $valueResult;
			$hasYield = $result->hasYield();
			$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
			$isAlwaysTerminating = $result->isAlwaysTerminating();
			$scope = $result->getScope();
			$assignedExprType = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope);
			$assignedExprNativeType = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain());
			$destructuredVariables = [];
			foreach ($var->items as $i => $arrayItem) {
				if ($arrayItem === null) {
					continue;
				}

				$itemScope = $scope;
				if ($enterExpressionAssign) {
					$itemScope = $itemScope->enterExpressionAssign($arrayItem->value);
				}
				$itemScope = $nodeScopeResolver->lookForSetAllowedUndefinedExpressions($itemScope, $arrayItem->value);
				$keyResult = null;
				if ($arrayItem->key !== null) {
					$keyResult = $nodeScopeResolver->processExprNode($stmt, $arrayItem->key, $itemScope, $storage, $nodeCallback, $context->enterDeep());
					$hasYield = $hasYield || $keyResult->hasYield();
					$throwPoints = array_merge($throwPoints, $keyResult->getThrowPoints());
					$impurePoints = array_merge($impurePoints, $keyResult->getImpurePoints());
					$isAlwaysTerminating = $isAlwaysTerminating || $keyResult->isAlwaysTerminating();
					$scope = $keyResult->getScope();
				}
				// the item fires after its key so a rule reading the key's type
				// consumes the key's result instead of pricing the node ahead of
				// its walk (the literal-array handler orders the two the same way)
				$nodeScopeResolver->callNodeCallback($nodeCallback, $arrayItem, $itemScope, $storage);

				if ($keyResult !== null) {
					$dimType = $keyResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
					$nativeDimType = $keyResult->getTypeOnScope($scope, true);
				} else {
					$dimType = new ConstantIntegerType($i);
					$nativeDimType = $dimType;
				}
				if ($arrayItem->value instanceof Variable && is_string($arrayItem->value->name) && !$arrayItem->byRef) {
					$destructuredVariables[] = [$arrayItem->value->name, $dimType];
				}
				$getOffsetValueTypeExpr = new NativeTypeExpr(
					$assignedExprType->getOffsetValueType($dimType),
					$assignedExprNativeType->getOffsetValueType($nativeDimType),
				);
				// store the fabricated result so narrowing walks over the item value
				// compose from it instead of falling back to on-demand pricing
				$itemValueResult = $this->virtualExprResultHelper->createTypeExprResult($scope, $getOffsetValueTypeExpr);
				$nodeScopeResolver->storeExpressionResult($storage, $getOffsetValueTypeExpr, $itemValueResult);
				if ($arrayItem->byRef) {
					$scope = $scope->breakReference($arrayItem->value);
				}
				$itemTarget = $this->prepareTarget(
					$nodeScopeResolver,
					$scope,
					$storage,
					$stmt,
					$arrayItem->value,
					$getOffsetValueTypeExpr,
					$nodeCallback,
					$context,
					$enterExpressionAssign ? AssignTargetWalkMode::assign() : AssignTargetWalkMode::virtualAssign(),
				);
				$result = $this->applyWrite(
					$nodeScopeResolver,
					$itemTarget,
					$this->expressionResultFactory->create(
						$itemTarget->getScope(),
						beforeScope: $itemTarget->getScope(),
						expr: $getOffsetValueTypeExpr,
						hasYield: false,
						isAlwaysTerminating: false,
						throwPoints: [],
						impurePoints: [],
						typeCallback: static fn () => new MixedType(),
						specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
					),
					$itemValueResult,
					$stmt,
					$storage,
					$nodeCallback,
					$context,
				);
				$scope = $result->getScope();
				$hasYield = $hasYield || $result->hasYield();
				$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
				$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
				$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();
				$writeDependencies[] = $keyResult?->getDependencies();
				$writeDependencies[] = $result->getDependencies();
			}
			$scope = $this->addDestructuredMemberConditionalHolders($scope, $assignedExprType, $destructuredVariables);
		} elseif ($kind === PreparedAssignTarget::KIND_EXISTING_ARRAY_DIM_FETCH) {
			$var = $target->getRootVar();
			$varResult = $target->getVarResult();
			$assignedPropertyExpr = $target->getAssignedPropertyExpr();
			$offsetTypes = $target->getExistingOffsetTypes();
			$offsetNativeTypes = $target->getExistingOffsetNativeTypes();
			$valueToWrite = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope);
			$nativeValueToWrite = $this->readAssignedValueType($nodeScopeResolver, $assignedValueResult, $assignedExpr, $scope->doNotTreatPhpDocTypesAsCertain());
			[$varType, $varNativeType] = $this->resolveContainerTypesAfterAssignedExprEval($nodeScopeResolver, $var, $varResult, $scope, null, $storage);

			$offsetValueType = $varType;
			$offsetNativeValueType = $varNativeType;
			$offsetValueTypeStack = [$offsetValueType];
			$offsetValueNativeTypeStack = [$offsetNativeValueType];
			foreach (array_slice($offsetTypes, 0, -1) as [$offsetType]) {
				$offsetValueType = $offsetValueType->getOffsetValueType($offsetType);
				$offsetValueTypeStack[] = $offsetValueType;
			}
			foreach (array_slice($offsetNativeTypes, 0, -1) as [$offsetNativeType]) {
				$offsetNativeValueType = $offsetNativeValueType->getOffsetValueType($offsetNativeType);
				$offsetValueNativeTypeStack[] = $offsetNativeValueType;
			}

			foreach (array_reverse($offsetTypes) as [$offsetType]) {
				/** @var Type $offsetValueType */
				$offsetValueType = array_pop($offsetValueTypeStack);
				$valueToWrite = $offsetValueType->setExistingOffsetValueType($offsetType, $valueToWrite);
			}
			foreach (array_reverse($offsetNativeTypes) as [$offsetNativeType]) {
				/** @var Type $offsetNativeValueType */
				$offsetNativeValueType = array_pop($offsetValueNativeTypeStack);
				$nativeValueToWrite = $offsetNativeValueType->setExistingOffsetValueType($offsetNativeType, $nativeValueToWrite);
			}

			if ($var instanceof Variable && is_string($var->name)) {
				$nodeScopeResolver->callNodeCallback($nodeCallback, new VariableAssignNode($var, $assignedPropertyExpr), $scope, $storage);
				$scope = $scope->assignVariable($var->name, $valueToWrite, $nativeValueToWrite, TrinaryLogic::createYes());
			} else {
				if ($var instanceof PropertyFetch || $var instanceof StaticPropertyFetch) {
					$nodeScopeResolver->callNodeCallback($nodeCallback, new PropertyAssignNode($var, $assignedPropertyExpr, $isAssignOp), $scope, $storage);
				}
				$scope = $scope->assignExpression(
					$var,
					$valueToWrite,
					$nativeValueToWrite,
				);
			}
		} else {
			$result = $valueResult;
			$hasYield = $hasYield || $result->hasYield();
			$throwPoints = array_merge($throwPoints, $result->getThrowPoints());
			$impurePoints = array_merge($impurePoints, $result->getImpurePoints());
			$isAlwaysTerminating = $isAlwaysTerminating || $result->isAlwaysTerminating();
			$scope = $result->getScope();
		}

		// stored where prepareTarget/applyWrite are called
		return $this->expressionResultFactory->create(
			$scope,
			$beforeScope,
			$var,
			$hasYield,
			$isAlwaysTerminating,
			$throwPoints,
			$impurePoints,
			typeCallback: static fn () => new MixedType(),
			specifyTypesCallback: SpecifiedTypes::emptySpecifyCallback(),
			dependencies: Dependencies::merge(...$writeDependencies),
		);
	}

	/**
	 * A write through ArrayAccess (`$storage[$key] = $value`) reaches the
	 * object's template arguments exactly like the offsetSet() call it stands
	 * for, so observe both the key and the written value against that method's
	 * parameters resolved on the receiver.
	 */
	private function collectOffsetSetUsage(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, Type $receiverType, ?Type $keyType, Type $valueType): TemplateArgumentConstraints
	{
		$constraints = TemplateArgumentConstraints::createEmpty();
		$frame = $nodeScopeResolver->observingTemplateArgumentFrame($scope);
		if ($frame === null || !$receiverType->hasMethod('offsetSet')->yes()) {
			return $constraints;
		}

		$parameters = $receiverType->getMethod('offsetSet', $scope)->getOnlyVariant()->getParameters();
		if ($keyType !== null && isset($parameters[0])) {
			$constraints = $constraints->merge($this->templateArgumentObserver->collectArgument($parameters[0]->getType(), $keyType));
		}
		if (!isset($parameters[1])) {
			return $constraints;
		}

		$constraints = $constraints->merge($this->templateArgumentObserver->collectArgument($parameters[1]->getType(), $valueType));
		$constraints = $constraints->merge($this->templateArgumentObserver->collectClosureArgument($parameters[1]->getType(), $valueType));
		return $constraints;
	}

	/**
	 * A destructuring reads all of its variables from the same member of a
	 * union like `array{kind: 'int', payload: int}|array{kind: 'string', payload: string}`.
	 * Ties the variables together by the member: `$kind === 'int'` narrows
	 * `$payload` to `int`. A variable guards the others only when its types in
	 * the members are equal or share no value, so that it tells the members apart.
	 *
	 * @param list<array{string, Type}> $destructuredVariables variable names with their offsets
	 */
	private function addDestructuredMemberConditionalHolders(MutatingScope $scope, Type $assignedType, array $destructuredVariables): MutatingScope
	{
		if (count($destructuredVariables) < 2 || count($destructuredVariables) > self::DESTRUCTURED_VARIABLES_LIMIT || !$assignedType->isConstantArray()->yes()) {
			return $scope;
		}
		$members = $assignedType->getConstantArrays();
		if (count($members) < 2 || count($members) > self::DESTRUCTURED_MEMBERS_LIMIT) {
			return $scope;
		}

		$memberTypes = [];
		foreach ($destructuredVariables as [$variableName, $offsetType]) {
			if (array_key_exists($variableName, $memberTypes)) {
				return $scope;
			}
			foreach ($members as $member) {
				if (!$member->hasOffsetValueType($offsetType)->yes()) {
					return $scope;
				}
				$memberTypes[$variableName][] = $member->getOffsetValueType($offsetType);
			}
		}

		$holders = [];
		foreach ($memberTypes as $guardName => $guardTypes) {
			$groupTypes = [];
			$groupMemberIndices = [];
			foreach ($guardTypes as $i => $guardType) {
				foreach ($groupTypes as $g => $groupType) {
					if ($groupType->equals($guardType)) {
						$groupMemberIndices[$g][] = $i;
						continue 2;
					}
					if (!$groupType->isSuperTypeOf($guardType)->no()) {
						continue 3;
					}
				}
				$groupTypes[] = $guardType;
				$groupMemberIndices[] = [$i];
			}
			if (count($groupTypes) < 2) {
				continue;
			}

			$guardExprString = '$' . $guardName;
			foreach ($groupTypes as $g => $guardType) {
				$memberIndices = $groupMemberIndices[$g];
				$conditions = [$guardExprString => ExpressionTypeHolder::createYes(new Variable($guardName), $guardType)];
				foreach ($memberTypes as $targetName => $targetTypes) {
					if ($targetName === $guardName) {
						continue;
					}
					$groupTargetTypes = [];
					foreach ($memberIndices as $i) {
						$groupTargetTypes[] = $targetTypes[$i];
					}
					$holder = new ConditionalExpressionHolder($conditions, ExpressionTypeHolder::createYes(new Variable($targetName), TypeCombinator::union(...$groupTargetTypes)));
					$holders['$' . $targetName][$holder->getKey()] = $holder;
				}
			}
		}

		foreach ($holders as $target => $targetHolders) {
			$scope = $scope->addConditionalExpressions($target, $targetHolders);
		}

		return $scope;
	}

	private function createArrayDimFetchConditionalExpressionHolder(
		Expr\Variable $keyVar,
		Expr $arrayArg,
		Type $narrowedKeyType,
		Type $dimFetchType,
	): SpecifiedTypes
	{
		$dimFetch = new ArrayDimFetch($arrayArg, $keyVar);
		$dimFetchString = $this->exprPrinter->printExpr($dimFetch);
		$keyExprString = $this->exprPrinter->printExpr($keyVar);

		$holder = new ConditionalExpressionHolder(
			[$keyExprString => ExpressionTypeHolder::createYes($keyVar, $narrowedKeyType)],
			ExpressionTypeHolder::createYes($dimFetch, $dimFetchType),
		);

		return (new SpecifiedTypes([], []))->setNewConditionalExpressionHolders([
			$dimFetchString => [$holder->getKey() => $holder],
		]);
	}

	/**
	 * The assigned value's type at the given scope, read off the threaded result
	 * when available. No threaded result means a virtual assign: the value is a
	 * synthetic node (TypeExpr, or a composed dim fetch enterForeach() tracks in
	 * scope state).
	 */
	private function readAssignedValueType(NodeScopeResolver $nodeScopeResolver, ?ExpressionResult $assignedValueResult, Expr $assignedExpr, MutatingScope $scope): Type
	{
		if ($assignedValueResult !== null) {
			return $assignedValueResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		}

		return $nodeScopeResolver->findScopeStateType($assignedExpr, $scope)
			?? $nodeScopeResolver->processSyntheticOnDemand($assignedExpr, $scope)->getTypeOnScope($scope, $scope->nativeTypesPromoted);
	}

	/**
	 * The container's (phpdoc, native) type pair AFTER the assigned expression
	 * ran. The target's pre-eval walk result is stale when the assigned
	 * expression changed the container ($arr[2] = f($arr = [...]), an impure
	 * call invalidating the fetched property): a variable root and a
	 * still-tracked fetch read the post-eval state, a fetch the assigned
	 * expression invalidated (tracked before the eval, untracked after) is
	 * re-priced on the post-eval scope, and an untracked-throughout root keeps
	 * the walk-position type - nothing the assigned expression did could have
	 * changed what it reads.
	 *
	 * @return array{Type, Type}
	 */
	private function resolveContainerTypesAfterAssignedExprEval(
		NodeScopeResolver $nodeScopeResolver,
		Expr $var,
		ExpressionResult $varResult,
		MutatingScope $postEvalScope,
		?MutatingScope $preEvalScope,
		ExpressionResultStorage $storage,
	): array
	{
		if ($var instanceof Variable && is_string($var->name)) {
			// A superglobal keeps composing over the pre-eval view: a volatile
			// invalidation between the walk and this read (any maybe-impure call
			// in the assigned expression) would otherwise degrade the write to
			// the raw superglobal array (see bug-14999).
			if (
				!in_array($var->name, Scope::SUPERGLOBAL_VARIABLES, true)
				&& !$varResult->askScopeVariableStateMatches($postEvalScope, false)
			) {
				// the assigned expression reassigned the root variable itself
				return [
					$postEvalScope->getVariableType($var->name),
					$postEvalScope->doNotTreatPhpDocTypesAsCertain()->getVariableType($var->name),
				];
			}

			return [$varResult->getType(), $varResult->getNativeType()];
		}

		if ($postEvalScope->hasExpressionType($var)->yes()) {
			return [
				$varResult->getTypeOnScope($postEvalScope, false),
				$varResult->getTypeOnScope($postEvalScope, true),
			];
		}

		if ($preEvalScope !== null && $preEvalScope->hasExpressionType($var)->yes()) {
			// a fetch the assigned expression invalidated (tracked before the
			// eval, untracked after) - re-price it at the post-eval position
			$reprocessed = $nodeScopeResolver->processExprOnDemand($var, $postEvalScope, $storage->duplicate());

			return [$reprocessed->getType(), $reprocessed->getNativeType()];
		}

		// untracked throughout - nothing the assigned expression did could have
		// changed what the walk read
		return [$varResult->getType(), $varResult->getNativeType()];
	}

	private function assignDynamicVariable(MutatingScope $scope, ExpressionResult $nameResult, Type $valueType, Type $nativeValueType): MutatingScope
	{
		$nameType = $nameResult->getType()->toString();
		$nativeNameType = $nameResult->getNativeType()->toString();
		$names = [];
		foreach ($nameType->getConstantStrings() as $name) {
			$names[$name->getValue()] = $name;
		}
		foreach (array_merge($scope->getDefinedVariables(), $scope->getMaybeDefinedVariables()) as $name) {
			$nameStringType = new ConstantStringType($name);
			if ($nameType->isSuperTypeOf($nameStringType)->no()) {
				continue;
			}
			$names[$name] = $nameStringType;
		}

		$beforeScope = $scope;
		foreach ($names as $nameStringType) {
			$name = $nameStringType->getValue();
			if ($name === 'this') {
				continue;
			}
			$certainty = $beforeScope->hasVariableType($name);
			$type = $valueType;
			$nativeType = $nativeValueType;
			if (!$certainty->no()) {
				if (!$nameType->equals($nameStringType)) {
					$type = TypeCombinator::union($beforeScope->getVariableType($name), $type);
				}
				if (!$nativeNameType->equals($nameStringType)) {
					$nativeType = TypeCombinator::union($beforeScope->doNotTreatPhpDocTypesAsCertain()->getVariableType($name), $nativeType);
				}
			}
			$scope = $scope->assignVariable($name, $type, $nativeType, $nameType->equals($nameStringType) ? TrinaryLogic::createYes() : $certainty->or(TrinaryLogic::createMaybe()));
		}
		return $scope;
	}

	/**
	 * `$lvalue ??= value` writes only `value` - the type of the whole
	 * expression also covers the non-null old value it keeps in place.
	 */
	private function getWrittenExpr(Expr $assignedExpr): Expr
	{
		if ($assignedExpr instanceof Expr\AssignOp\Coalesce) {
			return $assignedExpr->expr;
		}

		return $assignedExpr;
	}

	/** Tracking an undefined property would hide that the next read of it is undefined too. */
	private function isExistingProperty(NodeScopeResolver $nodeScopeResolver, Expr $expr, MutatingScope $scope): bool
	{
		if ($expr instanceof PropertyFetch && $expr->name instanceof Node\Identifier) {
			return $nodeScopeResolver->readTypeOfMaybeStored($expr->var, $scope)->hasInstanceProperty($expr->name->toString())->yes();
		}

		return $expr instanceof StaticPropertyFetch
			&& $expr->class instanceof Name
			&& $expr->name instanceof Node\VarLikeIdentifier
			&& $scope->resolveTypeByName($expr->class)->hasStaticProperty($expr->name->toString())->yes();
	}

	/** A magic property need not give back what was written, and a typed one only when the type did not convert it. */
	private function assignValueCopyToProperty(MutatingScope $scope, PropertyFetch|StaticPropertyFetch $propertyFetch, Expr $assignedExpr, ExtendedPropertyReflection $propertyReflection, string $propertyName): MutatingScope
	{
		$assignedExpr = $this->unwrapAssign($assignedExpr);
		if (
			$propertyFetch->getAttribute(VariableCopyVisitor::ATTRIBUTE_NAME) !== $assignedExpr
			|| !$propertyReflection->getDeclaringClass()->hasNativeProperty($propertyName)
		) {
			return $scope;
		}

		return $scope->assignValueCopy($propertyFetch, $assignedExpr);
	}

	private function unwrapAssign(Expr $expr): Expr
	{
		if ($expr instanceof Assign) {
			return $this->unwrapAssign($expr->expr);
		}

		return $expr;
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param ImpurePoint[] $rhsImpurePoints
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processSureTypesForConditionalExpressionsAfterAssign(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, string $variableName, array $conditionalExpressions, SpecifiedTypes $specifiedTypes, Type $variableType, array $rhsImpurePoints, Expr $assignedExpr, ?ExpressionResult $assignedValueResult): array
	{
		foreach ($specifiedTypes->getSureTypes() as $exprString => [$expr, $exprType]) {
			if (!$this->isExprSafeToProjectThroughVariable($expr, $variableName, $rhsImpurePoints, $assignedExpr)) {
				continue;
			}

			if ($expr instanceof IssetExpr) {
				$innerExpr = $expr->getExpr();
				$conditionalExpressions = $this->addConditionalExpressionHolder(
					$conditionalExpressions,
					$variableName,
					$variableType,
					$innerExpr,
					$this->exprPrinter->printExpr($innerExpr),
					$this->currentTypeForConditionalHolder($nodeScopeResolver, $scope, $storage, $innerExpr, $assignedExpr, $assignedValueResult),
					TrinaryLogic::createMaybe(),
				);
				continue;
			}

			$exprString = (string) $exprString;

			$conditionalExpressions = $this->addConditionalExpressionHolder(
				$conditionalExpressions,
				$variableName,
				$variableType,
				$expr,
				$exprString,
				TypeCombinator::intersect($this->currentTypeForConditionalHolder($nodeScopeResolver, $scope, $storage, $expr, $assignedExpr, $assignedValueResult), $exprType),
				TrinaryLogic::createYes(),
			);
		}

		return $conditionalExpressions;
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param ImpurePoint[] $rhsImpurePoints
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processSureNotTypesForConditionalExpressionsAfterAssign(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, string $variableName, array $conditionalExpressions, SpecifiedTypes $specifiedTypes, Type $variableType, array $rhsImpurePoints, Expr $assignedExpr, ?ExpressionResult $assignedValueResult): array
	{
		foreach ($specifiedTypes->getSureNotTypes() as $exprString => [$expr, $exprType]) {
			if (!$this->isExprSafeToProjectThroughVariable($expr, $variableName, $rhsImpurePoints, $assignedExpr)) {
				continue;
			}

			if ($expr instanceof IssetExpr) {
				$innerExpr = $expr->getExpr();
				$conditionalExpressions = $this->addConditionalExpressionHolder(
					$conditionalExpressions,
					$variableName,
					$variableType,
					$innerExpr,
					$this->exprPrinter->printExpr($innerExpr),
					new NeverType(),
					TrinaryLogic::createNo(),
				);
				continue;
			}

			$exprString = (string) $exprString;

			$conditionalExpressions = $this->addConditionalExpressionHolder(
				$conditionalExpressions,
				$variableName,
				$variableType,
				$expr,
				$exprString,
				TypeCombinator::remove($this->currentTypeForConditionalHolder($nodeScopeResolver, $scope, $storage, $expr, $assignedExpr, $assignedValueResult), $exprType),
				TrinaryLogic::createYes(),
			);
		}

		return $conditionalExpressions;
	}

	/**
	 * Current type of a conditional-holder expression, used to refine the holder's
	 * projected type. Prefers the tracked scope state over the stored result,
	 * which can be stale after a by-ref write - e.g.
	 * preg_match($p, $s, $matches) updates $matches in the scope state but leaves the
	 * stored result from the earlier `$matches = []` untouched, so reading it back would
	 * intersect the matched shape against the stale array{} and collapse to NEVER.
	 */
	private function currentTypeForConditionalHolder(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, Expr $expr, Expr $assignedExpr, ?ExpressionResult $assignedValueResult): Type
	{
		// A by-ref write lands in the variable's tracked type, so read it from the
		// scope state (getVariableType is null-safe for superglobals/undefined too).
		// Method calls and other non-variable holder exprs have no by-ref hazard and
		// keep reading their stored result.
		if ($expr instanceof Variable && is_string($expr->name) && $scope->hasVariableType($expr->name)->yes()) {
			return $scope->getVariableType($expr->name);
		}

		// the assigned expression's own result is threaded in by the caller - its
		// processing is still in flight, so an on-demand walk would re-enter it
		if ($expr === $assignedExpr && $assignedValueResult !== null) {
			return $assignedValueResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		}

		// holder exprs are usually subexpressions of the walked condition - read
		// them from the walk's own storage (the scope's storage stack misses it
		// on loop-convergence passes); synthetic terms narrowing extensions built
		// (@phpstan-assert property fetches etc.) answer from scope state or a walk
		$storedResult = $storage->findExpressionResult($expr);
		if ($storedResult !== null && $storedResult->answersOnScope($scope, $scope->nativeTypesPromoted)) {
			return $storedResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
		}

		return $nodeScopeResolver->readScopeStateOrSyntheticType($expr, $scope);
	}

	/**
	 * A ternary-assigned variable holding a value only one arm can produce proves that
	 * arm's expression produced it — so the arm expression's value is also outside the
	 * other arm's type. For each concrete value of the other arm's type this projects
	 * the narrowings of `$armExpr !== $value` (e.g. `array_key_first($arr) !== null`
	 * implying a non-empty `$arr`) into conditional expressions guarded by the variable.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param ImpurePoint[] $rhsImpurePoints
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processTernaryArmValueImpliedTypesAfterAssign(
		NodeScopeResolver $nodeScopeResolver,
		MutatingScope $armScope,
		ExpressionResultStorage $storage,
		string $variableName,
		array $conditionalExpressions,
		Expr $armExpr,
		Type $remainderType,
		Type $otherArmType,
		array $rhsImpurePoints,
		Expr $assignedExpr,
		?ExpressionResult $assignedValueResult,
	): array
	{
		$otherArmFiniteTypes = $otherArmType->getFiniteTypes();
		if (count($otherArmFiniteTypes) === 0 || count($otherArmFiniteTypes) > self::TERNARY_ARM_EXCLUDED_VALUES_LIMIT) {
			return $conditionalExpressions;
		}

		foreach ($otherArmFiniteTypes as $finiteType) {
			if (!$remainderType->isSuperTypeOf($finiteType)->no()) {
				continue;
			}

			$specifiedTypes = $this->defaultNarrowingHelper->specifyTypesForNode(
				$armScope,
				new Expr\BinaryOp\NotIdentical($armExpr, new TypeExpr($finiteType)),
				TypeSpecifierContext::createTrue(),
			);
			$conditionalExpressions = $this->processSureTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $armScope, $storage, $variableName, $conditionalExpressions, $specifiedTypes, $remainderType, $rhsImpurePoints, $assignedExpr, $assignedValueResult);
			$conditionalExpressions = $this->processSureNotTypesForConditionalExpressionsAfterAssign($nodeScopeResolver, $armScope, $storage, $variableName, $conditionalExpressions, $specifiedTypes, $remainderType, $rhsImpurePoints, $assignedExpr, $assignedValueResult);
		}

		return $conditionalExpressions;
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function addConditionalExpressionHolder(
		array $conditionalExpressions,
		string $variableName,
		Type $variableType,
		Expr $holderExpr,
		string $holderExprString,
		Type $holderType,
		TrinaryLogic $holderCertainty,
	): array
	{
		$conditionalExpressions[$holderExprString] ??= [];

		$holder = new ConditionalExpressionHolder([
			'$' . $variableName => ExpressionTypeHolder::createYes(new Variable($variableName), $variableType),
		], new ExpressionTypeHolder(
			$holderExpr,
			$holderType,
			$holderCertainty,
		));
		$conditionalExpressions[$holderExprString][$holder->getKey()] = $holder;

		return $conditionalExpressions;
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $newConditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function mergeConditionalExpressions(array $conditionalExpressions, array $newConditionalExpressions): array
	{
		foreach ($newConditionalExpressions as $exprString => $holders) {
			foreach ($holders as $key => $holder) {
				$conditionalExpressions[$exprString][$key] = $holder;
			}
		}

		return $conditionalExpressions;
	}

	/**
	 * The ternary's arm scopes tell what the assigned variable holds in each outcome
	 * of the condition: `$lines = $withImages ? 5 : 4` makes `$lines` 5 wherever
	 * `$withImages` is true. Each arm's value is assigned on its cond-narrowed scope
	 * and the two scopes are merged the way the equivalent `if`/`else` would be, and
	 * the holders that narrow the variable under a condition are kept. The opposite
	 * direction, the variable's value narrowing the condition, is recorded from the
	 * arm remainders above.
	 *
	 * @param ImpurePoint[] $rhsImpurePoints
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processTernaryArmScopesForConditionalExpressionsAfterAssign(
		MutatingScope $scope,
		MutatingScope $truthyScope,
		MutatingScope $falsyScope,
		string $variableName,
		Type $truthyType,
		Type $falseyType,
		array $rhsImpurePoints,
		Expr $assignedExpr,
	): array
	{
		$mergedScope = $falsyScope->assignVariable($variableName, $falseyType, $falseyType, TrinaryLogic::createYes())
			->mergeWith($truthyScope->assignVariable($variableName, $truthyType, $truthyType, TrinaryLogic::createYes()), true);

		$targetExprString = '$' . $variableName;
		$existingHolders = $scope->getConditionalExpressions()[$targetExprString] ?? [];
		$newHolders = [];
		foreach ($mergedScope->getConditionalExpressions()[$targetExprString] ?? [] as $key => $holder) {
			if (isset($existingHolders[$key])) {
				continue;
			}
			foreach ($holder->getConditionExpressionTypeHolders() as $conditionHolder) {
				if (!$this->isExprSafeToProjectThroughVariable($conditionHolder->getExpr(), $variableName, $rhsImpurePoints, $assignedExpr)) {
					continue 2;
				}
			}
			$newHolders[$key] = $holder;
		}

		return $newHolders === [] ? [] : [$targetExprString => $newHolders];
	}

	/**
	 * Recovers the relationship between a `$var = match (...) { … }` result and the
	 * match subject. Each arm body is assigned to `$var` inside the scope where the
	 * subject is narrowed to that arm's condition, then the per-arm scopes are merged
	 * the same way an equivalent `if`/`elseif`/`else` chain would be — reusing
	 * MutatingScope's merge machinery so the resulting conditional-expression holders
	 * are identical to the `if` form. A later narrowing of `$var` then narrows the
	 * subject accordingly.
	 *
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processMatchForConditionalExpressionsAfterAssign(
		MutatingScope $scope,
		string $variableName,
		Match_ $expr,
	): array
	{
		// the pairs were captured while the match (the assigned expression) was
		// processed just above - no arm re-walk
		$armScopesAndTypes = $this->matchHandler->getCapturedArmScopesAndTypes($expr);
		if ($armScopesAndTypes === null || count($armScopesAndTypes) < 2) {
			return [];
		}

		$armScopes = [];
		foreach ($armScopesAndTypes as [$armScope, $armType]) {
			$armScopes[] = $armScope->assignVariable(
				$variableName,
				$armType,
				$armType,
				TrinaryLogic::createYes(),
			);
		}

		$mergedScope = $armScopes[0];
		for ($i = 1, $count = count($armScopes); $i < $count; $i++) {
			$mergedScope = $armScopes[$i]->mergeWith($mergedScope, true);
		}

		$existingConditionalExpressions = $scope->getConditionalExpressions();
		$newConditionalExpressions = [];
		foreach ($mergedScope->getConditionalExpressions() as $exprString => $holders) {
			foreach ($holders as $key => $holder) {
				if (isset($existingConditionalExpressions[$exprString][$key])) {
					continue;
				}
				$newConditionalExpressions[$exprString][$key] = $holder;
			}
		}

		return $newConditionalExpressions;
	}

	/**
	 * Propagates conditional expressions through a derived assignment: when the
	 * right-hand side reads a variable that existing conditional expressions describe
	 * (e.g. `if $key = 'test1' then $functionName is 'Test'`), the assigned variable
	 * gets its own conditional expressions under the same conditions, with the
	 * right-hand side re-evaluated under each consequent
	 * (`if $key = 'test1' then $functionToCall is 'fetchTest'`).
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param ImpurePoint[] $rhsImpurePoints
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processDerivedConditionalExpressionsAfterAssign(
		NodeScopeResolver $nodeScopeResolver,
		MutatingScope $scope,
		string $variableName,
		array $conditionalExpressions,
		Expr $assignedExpr,
		Type $assignedType,
		array $rhsImpurePoints,
	): array
	{
		if (count($rhsImpurePoints) > 0) {
			return $conditionalExpressions;
		}
		$scopeConditionalExpressions = $scope->getConditionalExpressions();
		if (count($scopeConditionalExpressions) === 0) {
			return $conditionalExpressions;
		}

		// `$var op= value` writes `$var op value` - pricing the AssignOp itself
		// would walk its write again, re-deriving conditional expressions under
		// every evaluation (exponential in the number of described reads)
		$pricedExpr = $assignedExpr;
		if ($assignedExpr instanceof Expr\AssignOp) {
			$pricedExpr = null;
			foreach (self::ASSIGN_OP_BINARY_OPS as $assignOpClass => $binaryOpClass) {
				if ($assignedExpr instanceof $assignOpClass) {
					$pricedExpr = new $binaryOpClass($assignedExpr->var, $assignedExpr->expr);
					break;
				}
			}
			if ($pricedExpr === null) {
				throw new ShouldNotHappenException();
			}
		}

		$targetExprString = '$' . $variableName;
		$evaluations = 0;
		$seenReadExprStrings = [];
		/** @var Variable[] $readVariables */
		$readVariables = (new NodeFinder())->findInstanceOf([$assignedExpr], Variable::class);
		// arithmetic over variables reads nothing but their types: a condition on another
		// variable cannot change what it evaluates to and is not assigned, and with no
		// condition left the result depends on the consequent alone
		$readVariableNames = null;
		if (self::readsOnlyItsVariables($pricedExpr)) {
			$readVariableNames = [];
			foreach ($readVariables as $readVariable) {
				if (!is_string($readVariable->name)) {
					continue;
				}
				$readVariableNames['$' . $readVariable->name] = true;
			}
		}
		foreach ($readVariables as $readVariable) {
			if (!is_string($readVariable->name) || $readVariable->name === $variableName) {
				continue;
			}
			$readExprString = '$' . $readVariable->name;
			if (array_key_exists($readExprString, $seenReadExprStrings)) {
				continue;
			}
			$seenReadExprStrings[$readExprString] = true;

			$derivedTypesByConsequent = [];
			foreach ($scopeConditionalExpressions[$readExprString] ?? [] as $holder) {
				$consequent = $holder->getTypeHolder();
				if (!$consequent->getCertainty()->yes()) {
					continue;
				}

				$conditionHolders = $holder->getConditionExpressionTypeHolders();
				$assignedConditionHolders = [];
				foreach ($conditionHolders as $conditionExprString => $conditionHolder) {
					if ($conditionExprString === $targetExprString || !$conditionHolder->getCertainty()->yes()) {
						// a condition on the just-overwritten variable is stale
						continue 2;
					}
					if ($readVariableNames !== null && $conditionHolder->getExpr() instanceof Variable && !isset($readVariableNames[$conditionExprString])) {
						continue;
					}
					$assignedConditionHolders[] = $conditionHolder;
				}

				if (++$evaluations > self::DERIVED_CONDITIONAL_EXPRESSIONS_LIMIT) {
					return $conditionalExpressions;
				}

				$derivedType = null;
				if ($readVariableNames !== null && count($assignedConditionHolders) === 0) {
					foreach ($derivedTypesByConsequent as [$consequentType, $consequentDerivedType]) {
						if ($consequentType->equals($consequent->getType())) {
							$derivedType = $consequentDerivedType;
							break;
						}
					}
				}
				if ($derivedType === null) {
					$evalScope = $scope;
					foreach ($assignedConditionHolders as $conditionHolder) {
						$evalScope = $evalScope->assignExpression($conditionHolder->getExpr(), $conditionHolder->getType(), $conditionHolder->getType());
					}
					$evalScope = $evalScope->assignExpression($consequent->getExpr(), $consequent->getType(), $consequent->getType());
					$derivedType = $nodeScopeResolver->readScopeStateOrSyntheticType($pricedExpr, $evalScope);
					if ($readVariableNames !== null && count($assignedConditionHolders) === 0) {
						$derivedTypesByConsequent[] = [$consequent->getType(), $derivedType];
					}
				}
				if ($derivedType->equals($assignedType)) {
					continue;
				}

				$derivedHolder = new ConditionalExpressionHolder(
					$conditionHolders,
					ExpressionTypeHolder::createYes(new Variable($variableName), $derivedType),
				);
				$conditionalExpressions[$targetExprString][$derivedHolder->getKey()] = $derivedHolder;
			}
		}

		return $conditionalExpressions;
	}

	/**
	 * Whether the type of $expr is read from the types of the variables it mentions alone:
	 * arithmetic, concatenation and bitwise operators over named variables, literals and
	 * constants - nothing in it is read in a narrowed scope or calls anything that could
	 * look up another variable.
	 */
	private static function readsOnlyItsVariables(Expr $expr): bool
	{
		if ($expr instanceof Variable) {
			return is_string($expr->name);
		}
		if ($expr instanceof Node\Scalar) {
			return !$expr instanceof Node\Scalar\InterpolatedString;
		}
		if ($expr instanceof Expr\ConstFetch) {
			return true;
		}
		if ($expr instanceof Expr\UnaryMinus || $expr instanceof Expr\UnaryPlus || $expr instanceof Expr\Cast) {
			return self::readsOnlyItsVariables($expr->expr);
		}
		if ($expr instanceof Expr\BinaryOp && !$expr instanceof Expr\BinaryOp\Coalesce && in_array(get_class($expr), self::ASSIGN_OP_BINARY_OPS, true)) {
			return self::readsOnlyItsVariables($expr->left) && self::readsOnlyItsVariables($expr->right);
		}

		return false;
	}

	/**
	 * A value read through a picker of a few members is what the read gives for the member
	 * the picker is. A picker is the variable the value is read through by a call, a
	 * property or `clone`, optionally followed by further calls, properties, offsets and
	 * `??`, as `$box` in `$box->first()` on `IntBox|StringBox` or in `$box->all()[0] ?? null`,
	 * the receiver expression of the call read, as `$shelf->{'get' . $kind}()` in
	 * `$shelf->{'get' . $kind}()->toArray()`, or the array or the key an offset is read by,
	 * as `$entry` in `$entry['elements']` on a union of constant arrays or `$type` in
	 * `$types[$type]['class']` with `$type` one of a few values. After
	 * `$value = $box->first()`, `$value` is int wherever `$box` is IntBox, so a call checked
	 * once per member of its receiver, like `$box->take($value)`, reads `$value` as it reads
	 * `$box->first()` written inline. A picker that mentions a variable the statement
	 * writes, or that the read itself changes, is not tied. With $readsIterableValue, the
	 * variable is the value iterated from what the read gives.
	 *
	 * @param list<string> $writtenVariableNames
	 * @return array<string, ConditionalExpressionHolder>
	 */
	public function createPickerMemberConditionalExpressionHolders(
		NodeScopeResolver $nodeScopeResolver,
		MutatingScope $scope,
		MutatingScope $scopeAfterRead,
		string $variableName,
		array $writtenVariableNames,
		Expr $readExpr,
		?VariableFlow $readFlow,
		Type $readType,
		bool $readsIterableValue,
	): array
	{
		if ($readExpr instanceof Expr\AssignOp) {
			return [];
		}

		/** @var array<string, array{Expr, list<Type>}> $pickers */
		$pickers = [];
		// the receiver a call or a property write on it is checked against the members of - see CallMethodsRule
		$receiver = self::findReadReceiver($readExpr);
		if (
			$receiver !== null
			&& is_string($receiver->name)
			&& !$scope->hasVariableType($receiver->name)->no()
		) {
			$receiverType = $scope->getVariableType($receiver->name);
			if ($receiverType instanceof UnionType && !$receiverType instanceof BenevolentUnionType && !$receiverType instanceof TemplateType) {
				$pickers['$' . $receiver->name] = [$receiver, $receiverType->getTypes()];
			}
		}
		// a call read on a receiver that is not a variable, like `$shelf->{'get' . $kind}()->first()`
		$receiverExpr = null;
		if ($readExpr instanceof MethodCall) {
			$receiverExpr = $readExpr->var;
		} elseif ($readExpr instanceof StaticCall && $readExpr->class instanceof Expr) {
			$receiverExpr = $readExpr->class;
		}
		if ($receiverExpr !== null && !$receiverExpr instanceof Variable && $readExpr->name instanceof Node\Identifier) {
			$receiverType = $nodeScopeResolver->readScopeStateOrSyntheticType($receiverExpr, $scope);
			if ($receiverType instanceof UnionType && !$receiverType instanceof BenevolentUnionType && !$receiverType instanceof TemplateType) {
				$pickers[$scope->getNodeKey($receiverExpr)] = [$receiverExpr, $receiverType->getTypes()];
			}
		}
		foreach ((new NodeFinder())->findInstanceOf([$readExpr], ArrayDimFetch::class) as $fetch) {
			if ($fetch->dim instanceof Variable && is_string($fetch->dim->name)) {
				$keys = $nodeScopeResolver->requireScopeStateType($fetch->dim, $scope)->getFiniteTypes();
				if (count($keys) >= 2 && $nodeScopeResolver->readScopeStateOrSyntheticType($fetch->var, $scope)->getConstantArrays() !== []) {
					$pickers['$' . $fetch->dim->name] ??= [$fetch->dim, $keys];
				}
			}
			if (!$fetch->var instanceof Variable || !is_string($fetch->var->name)) {
				continue;
			}
			$arrays = $nodeScopeResolver->requireScopeStateType($fetch->var, $scope)->getConstantArrays();
			if (count($arrays) < 2) {
				continue;
			}
			$pickers['$' . $fetch->var->name] ??= [$fetch->var, $arrays];
		}

		if ($pickers === []) {
			return [];
		}

		$allWrittenVariableNames = VariableFlowBuilder::writtenVariableNames($readFlow);
		foreach ($writtenVariableNames as $writtenVariableName) {
			$allWrittenVariableNames[$writtenVariableName] = true;
		}

		$variableType = $readsIterableValue ? $scope->getIterableValueType($readType) : $readType;
		$holders = [];
		$evaluations = 0;
		foreach ($pickers as $pickerKey => [$picker, $members]) {
			if (
				count($members) > self::PICKER_MEMBERS_LIMIT
				|| (new NodeFinder())->findFirst([$picker], static fn (Node $node): bool => $node instanceof Variable && is_string($node->name) && isset($allWrittenVariableNames[$node->name])) !== null
				|| !$nodeScopeResolver->readScopeStateOrSyntheticType($picker, $scopeAfterRead)->equals($nodeScopeResolver->readScopeStateOrSyntheticType($picker, $scope))
			) {
				continue;
			}
			foreach ($members as $member) {
				if (++$evaluations > self::PICKER_EVALUATIONS_LIMIT) {
					return $holders;
				}
				// what the scope remembers about the read, like `$types[$type]` after an isset(), is for all the members
				$memberScope = $scope->filterByTruthyValue(new Expr\BinaryOp\Identical($picker, new TypeExpr($member)))->invalidateExpression($picker, true);
				$memberReadExpr = $readExpr;
				if ($picker === $receiverExpr) {
					// the read would reuse what its receiver gave when it was walked, the whole union,
					// as the variables the receiver reads are the same in the member scope
					if ($readExpr instanceof MethodCall) {
						$memberReadExpr = new MethodCall(new TypeExpr($member), $readExpr->name, $readExpr->args, $readExpr->getAttributes());
					} elseif ($readExpr instanceof StaticCall) {
						$memberReadExpr = new StaticCall(new TypeExpr($member), $readExpr->name, $readExpr->args, $readExpr->getAttributes());
					}
				}
				$memberType = $nodeScopeResolver->readScopeStateOrSyntheticType($memberReadExpr, $memberScope);
				if ($readsIterableValue) {
					$memberType = $memberScope->getIterableValueType($memberType);
				}
				// a member without the method reads as an error type, which leaves the variable as it is
				$memberType = TypeCombinator::intersect($memberType, $variableType);
				if ($memberType->equals($variableType)) {
					continue;
				}

				$holder = new ConditionalExpressionHolder(
					[$pickerKey => ExpressionTypeHolder::createYes($picker, $member)],
					ExpressionTypeHolder::createYes(new Variable($variableName), $memberType),
				);
				$holders[$holder->getKey()] = $holder;
			}
		}

		return $holders;
	}

	private static function findReadReceiver(Expr $expr): ?Variable
	{
		while (true) {
			if ($expr instanceof ArrayDimFetch) {
				$inner = $expr->var;
			} elseif ($expr instanceof Expr\BinaryOp\Coalesce) {
				$inner = $expr->left;
			} elseif (
				$expr instanceof MethodCall
				|| $expr instanceof NullsafeMethodCall
				|| $expr instanceof PropertyFetch
				|| $expr instanceof Expr\NullsafePropertyFetch
			) {
				$inner = $expr->var;
			} elseif (($expr instanceof StaticCall || $expr instanceof StaticPropertyFetch) && $expr->class instanceof Expr) {
				$inner = $expr->class;
			} elseif ($expr instanceof Expr\Clone_) {
				$inner = $expr->expr;
			} else {
				return null;
			}

			if ($inner instanceof Variable) {
				// the per-member check splits only the receiver of a call or a property
				return $expr instanceof ArrayDimFetch || $expr instanceof Expr\BinaryOp\Coalesce ? null : $inner;
			}
			$expr = $inner;
		}
	}

	/**
	 * Records the reverse implication of a `$var = in_array($needle, [...known values])`
	 * assignment: a needle that is one of the haystack's always-present values makes the
	 * call return true, whether the comparison is loose or strict (`==` cannot miss an
	 * identical value). A later narrowing of the needle below the recorded value union
	 * then forces `$var` to true — and cascades into conditional expressions guarded
	 * by `$var`.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param ImpurePoint[] $rhsImpurePoints
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function processInArrayForConditionalExpressionsAfterAssign(
		NodeScopeResolver $nodeScopeResolver,
		MutatingScope $scope,
		string $variableName,
		array $conditionalExpressions,
		FuncCall $assignedExpr,
		Type $assignedType,
		array $rhsImpurePoints,
	): array
	{
		if (
			!$assignedExpr->name instanceof Name
			|| $assignedExpr->name->toLowerString() !== 'in_array'
			|| $assignedExpr->isPartialFunctionApplication()
			|| !$assignedType->isTrue()->maybe()
		) {
			return $conditionalExpressions;
		}

		$args = $assignedExpr->getArgs();
		if (count($args) < 2 || $args[0]->name !== null || $args[0]->unpack || $args[1]->name !== null || $args[1]->unpack) {
			return $conditionalExpressions;
		}

		$needleExpr = $args[0]->value;
		if (!$this->isExprSafeToProjectThroughVariable($needleExpr, $variableName, $rhsImpurePoints, $assignedExpr)) {
			return $conditionalExpressions;
		}

		$haystackType = $nodeScopeResolver->readScopeStateOrSyntheticType($args[1]->value, $scope);
		if (!$haystackType->isConstantArray()->yes()) {
			return $conditionalExpressions;
		}
		$constantArrays = $haystackType->getConstantArrays();
		if (count($constantArrays) !== 1) {
			return $conditionalExpressions;
		}

		$guaranteedValueTypes = [];
		$constantArray = $constantArrays[0];
		foreach ($constantArray->getValueTypes() as $i => $valueType) {
			if ($constantArray->isOptionalKey($i)) {
				continue;
			}
			if (!$valueType->isConstantScalarValue()->yes()) {
				continue;
			}
			$scalarValues = $valueType->getConstantScalarValues();
			if (count($scalarValues) !== 1) {
				continue;
			}
			if (is_float($scalarValues[0]) && is_nan($scalarValues[0])) {
				// NAN never compares equal, not even to itself
				continue;
			}

			$guaranteedValueTypes[] = $valueType;
		}

		if (count($guaranteedValueTypes) === 0) {
			return $conditionalExpressions;
		}

		$holder = new ConditionalExpressionHolder(
			[$this->exprPrinter->printExpr($needleExpr) => ExpressionTypeHolder::createYes($needleExpr, TypeCombinator::union(...$guaranteedValueTypes))],
			ExpressionTypeHolder::createYes(new Variable($variableName), new ConstantBooleanType(true)),
		);
		$conditionalExpressions['$' . $variableName][$holder->getKey()] = $holder;

		return $conditionalExpressions;
	}

	/**
	 * We're about to remember "when $variableName is truthy/falsy, $expr has a narrower type".
	 * Whether that's safe to project forward depends on whether re-evaluating $expr later will
	 * still return the same value as when we observed the narrowing — i.e. whether $expr is
	 * referentially transparent with respect to the intervening code.
	 *
	 * Scalar/const-fetch literals are never narrowing targets, so skip them up front (they also
	 * happen to stringify to numeric exprStrings which collide with PHP's numeric-string
	 * array-key autocast).
	 *
	 * A plain variable is always safe: reading it doesn't produce side effects, and if it gets
	 * reassigned the existing conditional-expression-holder machinery invalidates the binding.
	 * This case matters for e.g. `$ok = preg_match(..., $matches); if ($ok) { use $matches }` —
	 * `preg_match` itself has impure points, but `$matches` is a plain variable and the
	 * narrowing attached to it should still survive.
	 *
	 * Other common tracked expressions (property/dim fetches, function/method calls) can always
	 * carry narrowings: PHPStan already memoises their types per exprString, and condition
	 * checks like `$x = $obj->foo() !== null; if ($x) { $obj->foo(); }` rely on this even when
	 * the RHS itself has impure points (as a method call without @phpstan-pure always does).
	 *
	 * Anything else is accepted only when the right-hand side evaluation recorded zero impure
	 * points — in that case all sub-expressions it produced sure types for were evaluated
	 * without side effects and can be re-evaluated later with the same result.
	 *
	 * @param ImpurePoint[] $rhsImpurePoints
	 */
	private function isExprSafeToProjectThroughVariable(Expr $expr, string $variableName, array $rhsImpurePoints, Expr $assignedExpr): bool
	{
		if ($expr instanceof IssetExpr) {
			return $this->isExprSafeToProjectThroughVariable($expr->getExpr(), $variableName, $rhsImpurePoints, $assignedExpr);
		}

		// Scalar/const-fetch literals and PHPStan virtual nodes (e.g. NativeTypeExpr) are never
		// narrowing targets at a usage site — skip them so they don't collide with PHP's
		// numeric-string array-key autocast or leak internal virtual expressions into the
		// conditional-expression map.
		if ($expr instanceof Node\Scalar || $expr instanceof ConstFetch || $expr instanceof VirtualNode || $expr instanceof Expr\UnaryMinus && $expr->expr instanceof Node\Scalar) {
			return false;
		}

		// after `$c = $c->parent` the expression `$c->parent` names the new value's
		// property, not the one the narrowing was about
		if ($expr instanceof Variable) {
			return is_string($expr->name) && $expr->name !== $variableName;
		}

		if (
			$expr instanceof PropertyFetch
			|| $expr instanceof ArrayDimFetch
		) {
			return !self::readsVariable($expr, $variableName);
		}

		if (
			$expr instanceof FuncCall
			|| $expr instanceof MethodCall
			|| $expr instanceof NullsafeMethodCall
			|| $expr instanceof StaticCall
		) {
			// A call's type can change between evaluations. We're willing to project the
			// narrowing through a stored boolean only when the sure-type expression is a
			// *sub*-expression of the assigned RHS — e.g. `$ok = $x->foo() !== null` builds
			// a sure type for the sub-call `$x->foo()`. In that case the RHS as a whole
			// carries the comparison result, and later `if ($ok)` usefully re-narrows the
			// remembered sub-call. When the sure-type expression IS the whole RHS (e.g.
			// `$device = $this->nullable(); if ($device === null) { … }` with the
			// falsey-scalar loop producing `$this->nullable() === null` narrowings), the
			// projection would survive across subsequent reassignments of the target
			// expression and wrongly re-narrow fresh calls — so skip it.
			return $expr !== $assignedExpr && !self::readsVariable($expr, $variableName);
		}

		return count($rhsImpurePoints) === 0 && !self::readsVariable($expr, $variableName);
	}

	/** Searched last, as the checks before it settle most expressions without walking them. */
	private static function readsVariable(Expr $expr, string $variableName): bool
	{
		foreach ((new NodeFinder())->findInstanceOf([$expr], Variable::class) as $readVariable) {
			if ($readVariable->name === $variableName) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<ArrayDimFetch> $dimFetchStack
	 */
	private function isImplicitArrayCreation(array $dimFetchStack, Scope $scope): TrinaryLogic
	{
		if (count($dimFetchStack) === 0) {
			return TrinaryLogic::createNo();
		}

		$varNode = $dimFetchStack[0]->var;
		if (!$varNode instanceof Variable) {
			return TrinaryLogic::createNo();
		}

		if (!is_string($varNode->name)) {
			return TrinaryLogic::createNo();
		}

		return $scope->hasVariableType($varNode->name)->negate();
	}

	private function processArrayByRefItems(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, string $rootVarName, Expr\Array_ $arrayExpr, Expr $parentExpr): MutatingScope
	{
		[$scope] = $this->processArrayByRefItemsWithImplicitIndex($nodeScopeResolver, $scope, $storage, $rootVarName, $arrayExpr, $parentExpr, 0);

		return $scope;
	}

	/**
	 * @param int|null $implicitIndex Next implicit index, or null when it cannot be determined
	 *
	 * @return array{MutatingScope, int|null}
	 */
	private function processArrayByRefItemsWithImplicitIndex(NodeScopeResolver $nodeScopeResolver, MutatingScope $scope, ExpressionResultStorage $storage, string $rootVarName, Expr\Array_ $arrayExpr, Expr $parentExpr, ?int $implicitIndex): array
	{
		foreach ($arrayExpr->items as $arrayItem) {
			if ($arrayItem->unpack) {
				// Unpacked items are flattened into the surrounding array, so they take up
				// as many implicit indices as the unpacked value has integer keys.
				if ($arrayItem->value instanceof Expr\Array_ && $this->isFlattenableUnpackedArray($arrayItem->value)) {
					[$scope, $implicitIndex] = $this->processArrayByRefItemsWithImplicitIndex($nodeScopeResolver, $scope, $storage, $rootVarName, $arrayItem->value, $parentExpr, $implicitIndex);
					continue;
				}

				if ($implicitIndex !== null) {
					// the unpacked value was walked as part of the assigned array literal
					$unpackedType = $nodeScopeResolver->readStoredResult($arrayItem->value, $storage)->getTypeOnScope($scope, $scope->nativeTypesPromoted);
					$unpackedIntegerKeysCount = $this->arrayUnpackingHelper->getImplicitIndexCount($unpackedType);
					if ($unpackedIntegerKeysCount === null) {
						$implicitIndex = null;
					} else {
						for ($i = 0; $i < $unpackedIntegerKeysCount && $implicitIndex !== null; $i++) {
							$implicitIndex = $this->advanceImplicitIndex($implicitIndex);
						}
					}
				}

				continue;
			}

			if ($arrayItem->key !== null) {
				// the key was walked as part of the assigned array literal
				$keyType = $nodeScopeResolver->readStoredResult($arrayItem->key, $storage)->getTypeOnScope($scope, $scope->nativeTypesPromoted)->toArrayKey();

				if ($implicitIndex !== null) {
					$keyValues = $keyType->getConstantScalarValues();
					if (count($keyValues) === 1) {
						$keyValue = $keyValues[0];
						if (is_int($keyValue) && $keyValue >= $implicitIndex) {
							$implicitIndex = $this->advanceImplicitIndex($keyValue);
						}
					} elseif (!$keyType->isInteger()->no()) {
						// Key could be an integer, but we don't know which one,
						// so subsequent implicit indices are unpredictable
						$implicitIndex = null;
					}
				}

				$dimExpr = $arrayItem->key;
			} elseif ($implicitIndex !== null) {
				$dimExpr = new Node\Scalar\Int_($implicitIndex);
				$implicitIndex = $this->advanceImplicitIndex($implicitIndex);
			} else {
				$dimExpr = new TypeExpr(new IntegerType());
			}

			if ($arrayItem->value instanceof Expr\Array_) {
				$dimFetchExpr = new ArrayDimFetch($parentExpr, $dimExpr);
				[$scope] = $this->processArrayByRefItemsWithImplicitIndex($nodeScopeResolver, $scope, $storage, $rootVarName, $arrayItem->value, $dimFetchExpr, 0);
			}

			if (!$arrayItem->byRef || !$arrayItem->value instanceof Variable || !is_string($arrayItem->value->name)) {
				continue;
			}

			$refVarName = $arrayItem->value->name;
			// `$root = [&$ref]` aliases the two slots from now on
			$dimFetchExpr = new ArrayDimFetch($parentExpr, $dimExpr);
			// a plain variable read is scope state - no need to price a synthetic
			// Variable node on demand (mirrors VariableHandler's typeCallback)
			$nativeScope = $scope->doNotTreatPhpDocTypesAsCertain();
			$refType = $scope->hasVariableType($refVarName)->no() ? new ErrorType() : $scope->getVariableType($refVarName);
			$refNativeType = $nativeScope->hasVariableType($refVarName)->no() ? new ErrorType() : $nativeScope->getVariableType($refVarName);

			// When $rootVarName's array key changes, update $refVarName
			$scope = $scope->assignExpression(
				new IntertwinedVariableByReferenceWithExpr($rootVarName, new Variable($refVarName), $dimFetchExpr),
				$refType,
				$refNativeType,
			);

			// When $refVarName changes, update $rootVarName's array key
			$scope = $scope->assignExpression(
				new IntertwinedVariableByReferenceWithExpr($refVarName, $dimFetchExpr, new Variable($refVarName)),
				$refType,
				$refNativeType,
			);
		}

		return [$scope, $implicitIndex];
	}

	/**
	 * Unpacking renumbers integer keys, so a by-reference item inside the unpacked array
	 * literal only stays at the key it's written with if all of its items are keyless.
	 */
	private function isFlattenableUnpackedArray(Expr\Array_ $arrayExpr): bool
	{
		foreach ($arrayExpr->items as $arrayItem) {
			if ($arrayItem->key !== null) {
				return false;
			}
		}

		return true;
	}

	private const ARRAY_DIM_FETCH_WRITE_DEPTH_LIMIT = 5;

	/**
	 * Null means the next implicit key is unpredictable: PHP throws
	 * "Cannot add element to the array as the next element is already occupied"
	 * instead of wrapping the auto-index around to a float.
	 */
	private function advanceImplicitIndex(int $index): ?int
	{
		return $index === PHP_INT_MAX ? null : $index + 1;
	}

	/**
	 * @param non-empty-list<ArrayDimFetch> $dimFetchStack
	 * @param non-empty-list<array{Type|null, ArrayDimFetch}> $offsetTypes
	 *
	 * @param MutatingScope $writeBaseScope the scope to read the remembered containers from (see OffsetWriteBaseExpr)
	 *
	 * @return array{Type, list<array{Expr, Type}>}
	 */
	private function produceArrayDimFetchAssignValueToWrite(NodeScopeResolver $nodeScopeResolver, array $dimFetchStack, array $offsetTypes, Type $offsetValueType, Type $valueToWrite, MutatingScope $scope, ExpressionResultStorage $storage, MutatingScope $writeBaseScope): array
	{
		$originalValueToWrite = $valueToWrite;

		$offsetValueTypeStack = [$offsetValueType];
		$dimDepth = 0;
		foreach (array_slice($offsetTypes, 0, -1) as [$offsetType, $dimFetch]) {
			$dimDepth++;
			if ($offsetType === null) {
				$offsetValueType = new ConstantArrayType([], []);
			} else {
				if ($dimDepth > self::ARRAY_DIM_FETCH_WRITE_DEPTH_LIMIT && $offsetValueType->isOversizedArray()->yes()) {
					$offsetValueType = new MixedType();
				} else {
					$has = $offsetValueType->hasOffsetValueType($offsetType);
					if ($has->yes()) {
						if ($scope->hasExpressionType($dimFetch)->yes()) {
							$offsetValueType = $scope->getStateType($dimFetch);
						} else {
							$offsetValueType = $offsetValueType->getOffsetValueType($offsetType);
						}
					} elseif ($has->maybe()) {
						if ($scope->hasExpressionType($dimFetch)->yes()) {
							$offsetValueType = $scope->getStateType($dimFetch);
						} else {
							$offsetValueType = TypeCombinator::union($offsetValueType->getOffsetValueType($offsetType), new ConstantArrayType([], []));
						}
					} else {
						$offsetValueType = new ConstantArrayType([], []);
					}
				}
			}

			$offsetValueTypeStack[] = $offsetValueType;
		}

		$lastDimKey = array_key_last($dimFetchStack);
		$firstKeyReadingRoot = $this->findFirstKeyReadingWrittenRoot($dimFetchStack, $scope);
		$computedContainerValues = [];
		$writeBases = [];
		foreach (array_reverse($offsetTypes) as $i => [$offsetType, $writtenDimFetch]) {
			/** @var Type $offsetValueType */
			$offsetValueType = array_pop($offsetValueTypeStack);
			$offsetValueType = $this->narrowToOffsetAccessible($offsetValueType, $offsetType);

			// the container as it was before this offset was first written - writing
			// into it instead of into the current container drops the value the
			// offset held after the previous write to it
			$writeBase = null;
			if (
				$offsetType !== null
				&& !($i === 0 && $this->writesShapeAtLiteralKey($offsetValueType, $writtenDimFetch))
				&& $this->denotesSameOffsetEveryTime($writtenDimFetch, $storage)
				&& ($firstKeyReadingRoot === null || $lastDimKey - $i < $firstKeyReadingRoot)
			) {
				$writeBaseExpr = new OffsetWriteBaseExpr($writtenDimFetch);
				if ($writeBaseScope->hasExpressionType($writeBaseExpr)->yes()) {
					$writeBase = $this->narrowToOffsetAccessible($writeBaseScope->getStateType($writeBaseExpr), $offsetType);
					if ($this->hasOffsetsMissingFrom($offsetValueType, $writeBase, $offsetType)) {
						$writeBase = null;
					}
				}
				$writeBases[] = [$writeBaseExpr, $writeBase ?? $offsetValueType];
			}

			// the link of the chain that is looked up in the scope: the written
			// dim fetch itself for a one-dimensional write, another link of the
			// same chain for a nested one
			$trackedDimFetch = $dimFetchStack[$i] ?? null;
			if (
				$offsetType !== null
				&& $trackedDimFetch !== null
				&& $scope->hasExpressionType($trackedDimFetch)->yes()
				&& !$offsetValueType->hasOffsetValueType($offsetType)->no()
				&& (
					$trackedDimFetch === $writtenDimFetch
					|| $this->trackedLinkImpliesOffset($offsetValueType, $offsetType, $writtenDimFetch, $scope)
				)
			) {
				$hasOffsetType = null;
				if ($offsetType instanceof ConstantStringType || $offsetType instanceof ConstantIntegerType) {
					$hasOffsetType = new HasOffsetValueType($offsetType, $valueToWrite);
				}
				if ($writeBase === null) {
					$valueToWrite = $offsetValueType->setExistingOffsetValueType($offsetType, $valueToWrite);
				} elseif ($writeBase->hasOffsetValueType($offsetType)->yes()) {
					$valueToWrite = $writeBase->setExistingOffsetValueType($offsetType, $valueToWrite);
				} else {
					$valueToWrite = $writeBase->setOffsetValueType($offsetType, $valueToWrite);
				}

				if ($valueToWrite->isArray()->yes()) {
					if ($hasOffsetType !== null) {
						$valueToWrite = TypeCombinator::intersect(
							$valueToWrite,
							$hasOffsetType,
						);
					} else {
						$valueToWrite = TypeCombinator::intersect(
							$valueToWrite,
							new NonEmptyArrayType(),
						);
					}
				}

			} else {
				$valueToWrite = ($writeBase ?? $offsetValueType)->setOffsetValueType($offsetType, $valueToWrite);
			}

			if ($offsetValueType->isList()->yes() && $this->shouldKeepList($nodeScopeResolver, $writtenDimFetch, $scope, $storage, $offsetValueType, $offsetType)) {
				$valueToWrite = TypeCombinator::intersect($valueToWrite, new AccessoryArrayListType());
			}

			$containerKey = $lastDimKey - $i - 1;
			if ($containerKey < 0) {
				continue;
			}

			$computedContainerValues[$containerKey] = $valueToWrite;
		}

		$additionalExpressions = [];
		foreach ($dimFetchStack as $key => $dimFetch) {
			if ($dimFetch->dim === null || ($firstKeyReadingRoot !== null && $key >= $firstKeyReadingRoot)) {
				continue;
			}

			if ($key === $lastDimKey) {
				$additionalValueType = $originalValueToWrite;
			} elseif (isset($computedContainerValues[$key])) {
				$additionalValueType = $computedContainerValues[$key];
			} else {
				// the dimension's walk-captured type, aligned with the stack by key
				$offsetType = $offsetTypes[$key][0];
				if ($offsetType === null) {
					throw new ShouldNotHappenException();
				}
				$additionalValueType = $valueToWrite->getOffsetValueType($offsetType);
			}

			$additionalExpressions[] = [$dimFetch, $additionalValueType];
		}

		return [$valueToWrite, array_merge($additionalExpressions, $writeBases)];
	}

	/**
	 * The position in the chain, innermost link first, of the first link whose key
	 * reads the variable or property the write changes, like `$list[count($list)]`:
	 * after the write the key can evaluate to another offset, so that link and every
	 * link around it no longer denote the written offset. Null when no key does.
	 *
	 * @param non-empty-list<ArrayDimFetch> $dimFetchStack
	 */
	private function findFirstKeyReadingWrittenRoot(array $dimFetchStack, MutatingScope $scope): ?int
	{
		$root = $dimFetchStack[0]->var;
		$rootKey = $scope->getNodeKey($root);
		foreach ($dimFetchStack as $key => $dimFetch) {
			$dim = $dimFetch->dim;
			if ($dim === null || $dim instanceof Node\Scalar\String_ || $dim instanceof Node\Scalar\Int_) {
				continue;
			}
			if (ScopeOps::shouldInvalidateExpression($scope, $this->exprPrinter, $rootKey, $root, $dim, $scope->getNodeKey($dim))) {
				return $key;
			}
		}

		return null;
	}

	/**
	 * Whether the write goes into array shapes at a literal key. A shape takes such a
	 * write at exactly that key, so a later write to it has no previous value to drop,
	 * and the container before its first write is not remembered - a shape written at
	 * many keys under conditions would otherwise carry one remembered container per
	 * key into every merge. A key written through a variable is remembered: it can be
	 * one key on a pass of a loop and other keys on the next.
	 */
	private function writesShapeAtLiteralKey(Type $container, ArrayDimFetch $dimFetch): bool
	{
		return ($dimFetch->dim instanceof Node\Scalar\String_ || $dimFetch->dim instanceof Node\Scalar\Int_)
			&& $container->getConstantArrays() !== [];
	}

	/** The part of a container that takes offsets, without the `false` a rule reports. */
	private function narrowToOffsetAccessible(Type $container, ?Type $offsetType): Type
	{
		if ($container instanceof MixedType || $container->isArray()->yes()) {
			return $container;
		}

		if ($offsetType !== null && $offsetType->isInteger()->yes()) {
			return TypeCombinator::intersect($container, StaticTypeFactory::intOffsetAccessibleType());
		}

		return TypeCombinator::intersect($container, StaticTypeFactory::generalOffsetAccessibleType());
	}

	/**
	 * Whether the container knows of an offset other than the written one that the
	 * remembered one does not - the container was narrowed since, like by isset() of
	 * another offset, and writing into the remembered one would make that offset
	 * optional again.
	 */
	private function hasOffsetsMissingFrom(Type $container, Type $writeBase, Type $writtenOffsetType): bool
	{
		foreach ($container->getConstantArrays() as $shape) {
			foreach ($shape->getKeyTypes() as $keyType) {
				if ($keyType->equals($writtenOffsetType)) {
					continue;
				}
				if ($container->hasOffsetValueType($keyType)->yes() && !$writeBase->hasOffsetValueType($keyType)->yes()) {
					return true;
				}
			}
		}

		return false;
	}

	private function shouldKeepList(NodeScopeResolver $nodeScopeResolver, ArrayDimFetch $arrayDimFetch, MutatingScope $scope, ExpressionResultStorage $storage, Type $offsetValueType, ?Type $offsetType): bool
	{
		if ($arrayDimFetch->dim instanceof Expr\BinaryOp\Plus) {
			if ( // keep list for $list[$index + 1] assignments
				$arrayDimFetch->dim->right instanceof Variable
				&& $arrayDimFetch->dim->left instanceof Node\Scalar\Int_
				&& $arrayDimFetch->dim->left->value === 1
				&& $scope->hasExpressionType(new ArrayDimFetch($arrayDimFetch->var, $arrayDimFetch->dim->right))->yes()
			) {
				return true;
			} elseif ( // keep list for $list[1 + $index] assignments
				$arrayDimFetch->dim->left instanceof Variable
				&& $arrayDimFetch->dim->right instanceof Node\Scalar\Int_
				&& $arrayDimFetch->dim->right->value === 1
				&& $scope->hasExpressionType(new ArrayDimFetch($arrayDimFetch->var, $arrayDimFetch->dim->left))->yes()
			) {
				return true;
			}
		} elseif ( // keep list for $list[count($list) - n] assignments
			$arrayDimFetch->dim instanceof Expr\BinaryOp\Minus
			&& $arrayDimFetch->dim->right instanceof Node\Scalar\Int_
			&& $arrayDimFetch->dim->left instanceof Expr\FuncCall
			&& $arrayDimFetch->dim->left->name instanceof Name
			&& in_array($arrayDimFetch->dim->left->name->toLowerString(), ['count', 'sizeof'], true)
			&& count($arrayDimFetch->dim->left->getArgs()) === 1 // could support COUNT_RECURSIVE, COUNT_NORMAL
			&& $this->isSameVariable($arrayDimFetch->var, $arrayDimFetch->dim->left->getArgs()[0]->value)
			// the dimension was walked as part of the assign target chain
			&& IntegerRangeType::fromInterval(0, null)->isSuperTypeOf($nodeScopeResolver->readStoredResult($arrayDimFetch->dim, $storage)->getTypeOnScope($scope, $scope->nativeTypesPromoted))->yes()
			&& $offsetValueType->isIterableAtLeastOnce()->yes()
		) {
			return true;
		} elseif ( // keep list for $list[array_key_last($list)] and $list[array_key_first($list)] assignments
			$arrayDimFetch->dim instanceof Expr\FuncCall
			&& $arrayDimFetch->dim->name instanceof Name
			&& in_array($arrayDimFetch->dim->name->toLowerString(), ['array_key_last', 'array_key_first'], true)
			&& count($arrayDimFetch->dim->getArgs()) >= 1
			&& $this->isSameVariable($arrayDimFetch->var, $arrayDimFetch->dim->getArgs()[0]->value)
		) {
			return true;
		} elseif ( // keep list for $list[array_search($needle, $list)] assignments
			$arrayDimFetch->dim instanceof Expr\FuncCall
			&& $arrayDimFetch->dim->name instanceof Name
			&& $arrayDimFetch->dim->name->toLowerString() === 'array_search'
			&& count($arrayDimFetch->dim->getArgs()) >= 2 // the haystack is the second argument
			&& $this->isSameVariable($arrayDimFetch->var, $arrayDimFetch->dim->getArgs()[1]->value)
		) {
			return true;
		}

		// keep list for a write to an offset known to be there, as
		// $list[$k]['x'] = ... after is_array($list[$k])
		return $offsetType !== null
			&& !$offsetValueType->hasOffsetValueType($offsetType)->no()
			&& $scope->hasExpressionType($arrayDimFetch)->yes();
	}

	/**
	 * Whether evaluating the expression again yields the same value as long as nothing
	 * it consists of is reassigned - which invalidates what the scope remembers about it.
	 * `$a[rand()]` or `$a[]` denote a new offset every time.
	 */
	private function denotesSameOffsetEveryTime(Expr $expr, ExpressionResultStorage $storage): bool
	{
		if ($expr instanceof Variable) {
			return is_string($expr->name);
		}
		if ($expr instanceof ArrayDimFetch) {
			return $expr->dim !== null && $this->denotesSameOffsetEveryTime($expr->var, $storage) && $this->denotesSameOffsetEveryTime($expr->dim, $storage);
		}
		if ($expr instanceof PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) {
			return $expr->name instanceof Node\Identifier && $this->denotesSameOffsetEveryTime($expr->var, $storage);
		}
		if ($expr instanceof StaticPropertyFetch) {
			return $expr->class instanceof Name && $expr->name instanceof Node\VarLikeIdentifier;
		}
		if ($expr instanceof Expr\ClassConstFetch) {
			return $expr->class instanceof Name && $expr->name instanceof Node\Identifier;
		}
		if ($expr instanceof Expr\ConstFetch) {
			return true;
		}
		if ($expr instanceof Node\Scalar\InterpolatedString) {
			foreach ($expr->parts as $part) {
				if (!$part instanceof Node\InterpolatedStringPart && !$this->denotesSameOffsetEveryTime($part, $storage)) {
					return false;
				}
			}

			return true;
		}
		if ($expr instanceof Node\Scalar) {
			return true;
		}
		if ($expr instanceof Expr\BinaryOp) {
			return $this->denotesSameOffsetEveryTime($expr->left, $storage) && $this->denotesSameOffsetEveryTime($expr->right, $storage);
		}
		if (
			$expr instanceof Expr\UnaryMinus
			|| $expr instanceof Expr\UnaryPlus
			|| $expr instanceof Expr\BitwiseNot
			|| $expr instanceof Expr\BooleanNot
			|| $expr instanceof Expr\Cast
		) {
			return $this->denotesSameOffsetEveryTime($expr->expr, $storage);
		}
		if (
			($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier && $this->denotesSameOffsetEveryTime($expr->var, $storage))
			|| ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && $expr->name instanceof Node\Identifier)
			|| ($expr instanceof FuncCall && $expr->name instanceof Name)
		) {
			// a call the scope remembers the value of, like a getter
			if ($expr->isFirstClassCallable()) {
				return false;
			}
			foreach ($expr->getArgs() as $arg) {
				if ($arg->unpack || !$this->denotesSameOffsetEveryTime($arg->value, $storage)) {
					return false;
				}
			}
			$result = $storage->findExpressionResult($expr);

			return $result !== null && $this->defaultNarrowingHelper->isSubjectValueRemembered($result, $expr);
		}

		return false;
	}

	/**
	 * A link of the chain other than the written one being tracked does not
	 * prove the written offset is there. It is the usual evidence when the
	 * offset is the key of a foreach over the written structure, like in
	 * `foreach ($rows as $k => $row) { foreach ($row as $c => $v) { $rows[$k][$c] = ...; } }`,
	 * so it only counts for an unmodified foreach key that stays within the keys
	 * the container can have. Any other offset in that range, like `rand(0, 100)`
	 * on a list, may be a new key.
	 */
	private function trackedLinkImpliesOffset(Type $offsetValueType, Type $offsetType, ArrayDimFetch $writtenDimFetch, MutatingScope $scope): bool
	{
		if (!$offsetValueType->isArray()->yes()) {
			return true;
		}

		$dim = $writtenDimFetch->dim;
		if (
			!$dim instanceof Variable
			|| !is_string($dim->name)
			|| !ExpressionTypeHolder::isForeachKeyValueId($scope->getVariableValueId($dim->name))
		) {
			return false;
		}

		return $offsetValueType->getIterableKeyType()->isSuperTypeOf($offsetType)->yes();
	}

	/**
	 * Whether both expressions denote the same container - the write target's
	 * `$container[...]` and the `$container` handed to count()/array_key_last()
	 * and friends. Only side-effect-free forms are compared, so that reading the
	 * container twice is guaranteed to yield the same array.
	 */
	private function isSameVariable(Expr $a, Expr $b): bool
	{
		if ($a instanceof Variable && $b instanceof Variable) {
			return is_string($a->name) && is_string($b->name) && $a->name === $b->name;
		}

		if ($a instanceof PropertyFetch && $b instanceof PropertyFetch) {
			return $a->name instanceof Node\Identifier
				&& $b->name instanceof Node\Identifier
				&& $a->name->toString() === $b->name->toString()
				&& $this->isSameVariable($a->var, $b->var);
		}

		if ($a instanceof StaticPropertyFetch && $b instanceof StaticPropertyFetch) {
			return $a->class instanceof Name
				&& $b->class instanceof Name
				&& $a->class->toLowerString() === $b->class->toLowerString()
				&& $a->name instanceof Node\VarLikeIdentifier
				&& $b->name instanceof Node\VarLikeIdentifier
				&& $a->name->toString() === $b->name->toString();
		}

		if ($a instanceof ArrayDimFetch && $b instanceof ArrayDimFetch) {
			return $a->dim !== null
				&& $b->dim !== null
				&& $this->isSameOffset($a->dim, $b->dim)
				&& $this->isSameVariable($a->var, $b->var);
		}

		return false;
	}

	private function isSameOffset(Expr $a, Expr $b): bool
	{
		$aKeyType = ScopeOps::getLiteralArrayKeyType($a);
		if ($aKeyType !== null) {
			$bKeyType = ScopeOps::getLiteralArrayKeyType($b);

			return $bKeyType !== null && $aKeyType->equals($bKeyType);
		}

		return $this->isSameVariable($a, $b);
	}

	/**
	 * Returns the property's readable (declared) type, filtered down to the union
	 * members that are not disjoint from the currently narrowed property type.
	 */
	private function getOriginalPropertyType(NodeScopeResolver $nodeScopeResolver, PropertyFetch|StaticPropertyFetch $propertyFetch, MutatingScope $scope): Type
	{
		// the fetch is a write target inside an offset chain - nothing of it is
		// processed yet, so the holder type is read maybe-stored (a plain variable
		// receiver like $this answers from scope state without a walk)
		if ($propertyFetch instanceof PropertyFetch) {
			$propertyHolderType = $nodeScopeResolver->readTypeOfMaybeStored($propertyFetch->var, $scope);
		} elseif ($propertyFetch->class instanceof Name) {
			$propertyHolderType = $scope->resolveTypeByName($propertyFetch->class);
		} else {
			$propertyHolderType = $nodeScopeResolver->readTypeOfMaybeStored($propertyFetch->class, $scope);
		}
		$propertyReflection = $this->propertyReflectionFinder->findPropertyReflectionFromNodeWithHolderType($propertyFetch, $propertyHolderType, $scope);
		$originalPropertyType = $propertyReflection !== null ? $propertyReflection->getReadableType() : new ErrorType();
		if ($originalPropertyType instanceof UnionType) {
			$currentPropertyType = $nodeScopeResolver->readTypeOfMaybeStored($propertyFetch, $scope);
			$originalPropertyType = $originalPropertyType->filterTypes(static fn (Type $innerType) => !$innerType->isSuperTypeOf($currentPropertyType)->no());
		}

		return $originalPropertyType;
	}

	private static function hasArrayReference(Expr\Array_ $array): bool
	{
		foreach ($array->items as $item) {
			if ($item->byRef || ($item->value instanceof Expr\Array_ && self::hasArrayReference($item->value))) {
				return true;
			}
		}
		return false;
	}

	private static function redundant(ExpressionResult $rhs, Expr $target, ExpressionResultStorage $storage): ?Type
	{
		$dimensions = [];
		while ($target instanceof ArrayDimFetch) {
			if ($target->dim === null) {
				return null;
			}
			$dimResult = $storage->findExpressionResult($target->dim);
			if ($dimResult === null || count($dimResult->getType()->toArrayKey()->getConstantScalarValues()) !== 1) {
				return null;
			}
			$dimensions[] = $dimResult;
			$target = $target->var;
		}
		if (!$target instanceof Variable || !is_string($target->name)) {
			return null;
		}
		$name = $target->name;
		$scope = $rhs->getScope();
		$nativeScope = $scope->doNotTreatPhpDocTypesAsCertain();
		if (!$scope->hasVariableType($name)->yes() || !$nativeScope->hasVariableType($name)->yes()) {
			return null;
		}
		$type = $scope->getVariableType($name);
		$nativeType = $nativeScope->getVariableType($name);
		foreach (array_reverse($dimensions) as $dimension) {
			$offset = $dimension->getType()->toArrayKey();
			$nativeOffset = $dimension->getNativeType()->toArrayKey();
			if (!$type->isArray()->yes() || !$nativeType->isArray()->yes() || !$type->hasOffsetValueType($offset)->yes() || !$nativeType->hasOffsetValueType($nativeOffset)->yes()) {
				return null;
			}
			$type = $type->getOffsetValueType($offset);
			$nativeType = $nativeType->getOffsetValueType($nativeOffset);
		}
		$values = $type->getFiniteTypes();
		if (count($values) !== 1 || !$values[0]->equals($rhs->getType())) {
			return null;
		}
		$nativeValues = $nativeType->getFiniteTypes();
		return count($nativeValues) === 1 && $nativeValues[0]->equals($rhs->getNativeType()) ? $rhs->getType() : null;
	}

}
