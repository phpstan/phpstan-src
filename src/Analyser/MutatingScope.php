<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\ExprHandler\BinaryOpHandler;
use PHPStan\Analyser\ExprHandler\Helper\ClosureTypeResolver;
use PHPStan\Analyser\Generics\ClosureSignatureInference;
use PHPStan\Analyser\Generics\TemplateArgumentConstraints;
use PHPStan\Analyser\Generics\TemplateArgumentFrame;
use PHPStan\Analyser\Traverser\TransformStaticTypeTraverser;
use PHPStan\Collectors\Collector;
use PHPStan\Node\EmitCollectedDataNode;
use PHPStan\Node\Expr\AlwaysRememberedExpr;
use PHPStan\Node\Expr\CloneReinitializationExpr;
use PHPStan\Node\Expr\ClosureByRefUseExpr;
use PHPStan\Node\Expr\ForeachValueByRefExpr;
use PHPStan\Node\Expr\IntertwinedVariableByReferenceWithExpr;
use PHPStan\Node\Expr\NativeTypeExpr;
use PHPStan\Node\Expr\ObjectAliasExpr;
use PHPStan\Node\Expr\OffsetWriteBaseExpr;
use PHPStan\Node\Expr\ParameterVariableOriginalValueExpr;
use PHPStan\Node\Expr\PropertyInitializationExpr;
use PHPStan\Node\Expr\SetExistingOffsetValueTypeExpr;
use PHPStan\Node\IssetExpr;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\VirtualNode;
use PHPStan\Php\PhpVersionFactory;
use PHPStan\Php\PhpVersions;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\Php\PhpFunctionFromParserNodeReflection;
use PHPStan\Reflection\Php\PhpMethodFromParserNodeReflection;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\Reflection\SideEffects;
use PHPStan\Reflection\Type\UnionTypeClassConstantReflection;
use PHPStan\Reflection\Type\UnionTypeMethodReflection;
use PHPStan\Reflection\Type\UnionTypePropertyReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ConstantTypeHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\FloatRangeType;
use PHPStan\Type\FloatType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\RecursiveType;
use PHPStan\Type\StaticType;
use PHPStan\Type\StaticTypeFactory;
use PHPStan\Type\StringType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\TypeWithClassName;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPStan\Type\VoidType;
use Serializable;
use Throwable;
use function abs;
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_last;
use function array_map;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function ctype_alnum;
use function explode;
use function get_class;
use function implode;
use function in_array;
use function is_nan;
use function is_string;
use function ltrim;
use function max;
use function md5;
use function min;
use function preg_match;
use function preg_match_all;
use function sort;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function uksort;
use function usort;
use const INF;
use const NAN;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use const SORT_STRING;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/MutatingScope.cpp')]
class MutatingScope implements Scope, NodeCallbackInvoker, CollectedDataEmitter, DependencyTracker
{

	private const COMPLEX_UNION_TYPE_MEMBER_LIMIT = 8;

	/** Known values of a key that narrowing the value at it narrows the key to some of. */
	private const OFFSET_KEYS_LIMIT = 8;

	/** Distinct name/namespace combinations getGlobalConstantType() remembers the expression keys of. */
	private const GLOBAL_CONSTANT_FETCH_KEYS_LIMIT = 8192;

	/** Past this array nesting, widening between loop passes turns an array value whose nesting grew into mixed. */
	private const GENERALIZED_ARRAY_DEPTH_LIMIT = 2;

	/** Rounds of carrying a narrowing through tracked comparison verdicts per application, a chain `$a < $b < $c` takes one per link. */
	private const RELATIONAL_FACT_ROUNDS_LIMIT = 4;

	/** Safety net for walking object alias edges: at most this many expressions are found to hold one object. */
	private const OBJECT_ALIAS_CLASS_LIMIT = 256;

	/** Magic methods that let the author decide which properties survive a serialize()/unserialize() round trip. */
	private const CUSTOM_SERIALIZATION_METHODS = ['__sleep', '__serialize', '__unserialize'];

	/**
	 * Expression keys the constant-fetch nodes of a global constant lookup print
	 * as, by the name class, name and namespace they are built from. The nodes
	 * exist only to produce those keys, and a freshly built node can never hit
	 * the printer's node-attribute cache - so without this every lookup printed
	 * two or three of them again. PHP_VERSION_ID alone accounted for ~30% of all
	 * expression-key prints in a self-analysis run.
	 *
	 * @var array<string, list<string>>
	 */
	private static array $globalConstantFetchKeys = [];

	/**
	 * Keys of the merged calls findUninformativeMergedCalls() is resolving.
	 * Resolving a call processes its arguments again, and merging a ternary
	 * among them can make the same call a candidate again, e.g. when
	 * conditional expressions tie the call's type to the ternary's condition
	 * after `$s = strlen($s ?: '') ?: 0;`. Such a nested check keeps the
	 * merged entry instead of resolving the call once more.
	 *
	 * @var array<string, true>
	 */
	private static array $resolvingMergedCalls = [];

	/**
	 * @internal accessed by ScopeOps (native and PHP implementations)
	 * @var array<string, Type>
	 */
	public array $resolvedTypes = [];

	private ?self $nodeCallbackScope = null;

	/** @var non-empty-string|null */
	private ?string $namespace;

	private ?self $scopeOutOfFirstLevelStatement = null;

	private ?self $scopeWithPromotedNativeTypes = null;

	/** What getPhpVersion() answered for the expression types in $phpVersionExpressionTypes. */
	private ?PhpVersions $phpVersion = null;

	/** @var array<string, ExpressionTypeHolder> */
	private array $phpVersionExpressionTypes = [];

	/**
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param list<non-empty-string> $inClosureBindScopeClasses
	 * @param array<string, bool> $currentlyAssignedExpressions true when the expression is a plain write target (its writable type applies), false when it is read-modified in place (e.g. the base of `$prop[] = ...`), where its readable type applies
	 * @param array<string, true> $currentlyAllowedUndefinedExpressions
	 * @param array<string, ExpressionTypeHolder> $nativeExpressionTypes
	 * @param list<array{MethodReflection|FunctionReflection|null, ParameterReflection|null}> $inFunctionCallsStack
	 */
	public function __construct(
		private ScopeServices $services,
		protected InternalScopeFactory $scopeFactory,
		protected ScopeContext $context,
		private bool $declareStrictTypes = false,
		private PhpFunctionFromParserNodeReflection|null $function = null,
		?string $namespace = null,
		public array $expressionTypes = [],
		protected array $nativeExpressionTypes = [],
		protected array $conditionalExpressions = [],
		protected array $inClosureBindScopeClasses = [],
		private ?ClosureType $anonymousFunctionReflection = null,
		private bool $inFirstLevelStatement = true,
		protected array $currentlyAssignedExpressions = [],
		protected array $currentlyAllowedUndefinedExpressions = [],
		public array $inFunctionCallsStack = [],
		protected bool $afterExtractCall = false,
		private ?self $parentScope = null,
		public bool $nativeTypesPromoted = false,
		protected ?TemplateArgumentFrame $templateArgumentFrame = null,
		protected ?TemplateArgumentConstraints $templateArgumentConstraints = null,
	)
	{
		if ($namespace === '') {
			$namespace = null;
		}

		$this->namespace = $namespace;
	}

	public function toNodeCallbackScope(): self
	{
		if ($this->nodeCallbackScope !== null) {
			return $this->nodeCallbackScope;
		}

		$nodeCallbackScope = $this->scopeFactory->toNodeCallbackScopeFactory()->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
		if ($nodeCallbackScope instanceof NodeCallbackScope) {
			$nodeCallbackScope->seedWalkScope($this);
		}

		return $this->nodeCallbackScope = $nodeCallbackScope;
	}

	public function toWalkScope(): self
	{
		return $this;
	}

	/** @deprecated */
	public function toMutatingScope(): self
	{
		return $this;
	}

	/** @api */
	public function getFile(): string
	{
		return $this->context->getFile();
	}

	/** @api */
	public function getFileDescription(): string
	{
		if ($this->context->getTraitReflection() === null) {
			return $this->getFile();
		}

		/** @var ClassReflection $classReflection */
		$classReflection = $this->context->getClassReflection();

		$className = $classReflection->getDisplayName();
		if (!$classReflection->isAnonymous()) {
			$className = sprintf('class %s', $className);
		}

		$traitReflection = $this->context->getTraitReflection();
		if ($traitReflection->getFileName() === null) {
			throw new ShouldNotHappenException();
		}

		return sprintf(
			'%s (in context of %s)',
			$traitReflection->getFileName(),
			$className,
		);
	}

	/** @api */
	public function isDeclareStrictTypes(): bool
	{
		return $this->declareStrictTypes;
	}

	public function enterDeclareStrictTypes(): self
	{
		return $this->scopeFactory->create(
			$this->context,
			true,
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $currentExpressionTypes
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function rememberConstructorExpressions(array $currentExpressionTypes): array
	{
		$rememberPropertyState = !$this->classHasCustomSerialization();
		$expressionTypes = [];
		foreach ($currentExpressionTypes as $exprString => $expressionTypeHolder) {
			$expr = $expressionTypeHolder->getExpr();
			if ($expr instanceof FuncCall) {
				if (
					!$expr->name instanceof Name
					// interface_exists() etc. imply class_exists() therefore not listed here
					|| !in_array($expr->name->name, ['class_exists', 'function_exists'], true)
				) {
					continue;
				}
			} elseif ($expr instanceof PropertyFetch) {
				if (!$rememberPropertyState || !$this->isReadonlyPropertyFetch($expr, true)) {
					continue;
				}
			} elseif ($expr instanceof PropertyInitializationExpr) {
				if (!$rememberPropertyState) {
					continue;
				}
			} elseif (!$expr instanceof ConstFetch) {
				continue;
			}

			$expressionTypes[$exprString] = $expressionTypeHolder;
		}

		if (array_key_exists('$this', $currentExpressionTypes)) {
			$expressionTypes['$this'] = $currentExpressionTypes['$this'];
		}

		return $expressionTypes;
	}

	/**
	 * A class with custom serialization logic can be rebuilt by unserialize()
	 * without the constructor ever running, and the author decides which properties
	 * make the round trip - so nothing the constructor established can be relied upon
	 * in the other methods.
	 */
	private function classHasCustomSerialization(): bool
	{
		if (!$this->isInClass()) {
			return false;
		}

		$classReflection = $this->getClassReflection();
		foreach (self::CUSTOM_SERIALIZATION_METHODS as $methodName) {
			if ($classReflection->hasNativeMethod($methodName)) {
				return true;
			}
		}

		return $classReflection->implementsInterface(Serializable::class)
			&& $classReflection->hasNativeMethod('unserialize');
	}

	public function rememberConstructorScope(): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			null,
			$this->getNamespace(),
			$this->rememberConstructorExpressions($this->expressionTypes),
			$this->rememberConstructorExpressions($this->nativeExpressionTypes),
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			[],
			[],
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/** @internal called by ScopeOps */
	public function isReadonlyPropertyFetch(PropertyFetch $expr, bool $allowOnlyOnThis): bool
	{
		// the call might return another object next time, and evaluating it while it is being invalidated would invalidate again
		if ((new NodeFinder())->findFirstInstanceOf([$expr], Expr\CallLike::class) !== null) {
			return false;
		}

		while ($expr instanceof PropertyFetch) {
			if ($expr->var instanceof Variable) {
				if (
					$allowOnlyOnThis
					&& (
						! $expr->name instanceof Node\Identifier
						|| !is_string($expr->var->name)
						|| $expr->var->name !== 'this'
					)
				) {
					return false;
				}
			} elseif (!$expr->var instanceof PropertyFetch) {
				return false;
			}

			$propertyReflection = $this->services->propertyReflectionFinder->findPropertyReflectionFromNode($expr, $this);
			if ($propertyReflection === null) {
				return false;
			}

			$nativePropertyReflection = $propertyReflection->getNativeReflection();
			if ($nativePropertyReflection === null || !$nativePropertyReflection->isReadOnly()) {
				return false;
			}

			$expr = $expr->var;
		}

		$supportsReadOnlyProperties = $this->getPhpVersion()->supportsReadOnlyProperties();
		return $this->services->checkWholePhpVersionRange ? !$supportsReadOnlyProperties->no() : $supportsReadOnlyProperties->yes();
	}

	/** @api */
	public function isInClass(): bool
	{
		return $this->context->getClassReflection() !== null;
	}

	/** @api */
	public function isInTrait(): bool
	{
		return $this->context->getTraitReflection() !== null;
	}

	/** @api */
	public function getClassReflection(): ?ClassReflection
	{
		return $this->context->getClassReflection();
	}

	/** @api */
	public function getTraitReflection(): ?ClassReflection
	{
		return $this->context->getTraitReflection();
	}

	/**
	 * @api
	 */
	public function getFunction(): ?PhpFunctionFromParserNodeReflection
	{
		return $this->function;
	}

	/** @api */
	public function getFunctionName(): ?string
	{
		return $this->function?->getName();
	}

	/** @api */
	public function getNamespace(): ?string
	{
		return $this->namespace;
	}

	/** @api */
	public function getParentScope(): ?self
	{
		return $this->parentScope;
	}

	/** @api */
	public function canAnyVariableExist(): bool
	{
		return ($this->function === null && !$this->isInAnonymousFunction()) || $this->afterExtractCall;
	}

	public function afterExtractCall(): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			[],
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			true,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * Forgets what a call with $sideEffects may have changed in global state:
	 * every volatile expression when it lists writes-global, and only the
	 * calls that read the named parts when it lists sub-effects such as
	 * writes-global.stat-cache, which clearstatcache() lists. Writing the stat
	 * cache also forgets negative existence checks: the call may write a file
	 * that declares the missing class or function.
	 */
	public function invalidateGlobalStateWrittenBy(SideEffects $sideEffects): self
	{
		$writtenStates = $sideEffects->getListedSubEffects(SideEffects::WRITES_GLOBAL);
		if ($writtenStates === null) {
			return $this->invalidateVolatileExpressions();
		}
		if ($writtenStates === []) {
			return $this;
		}

		$expressionTypes = $this->expressionTypes;
		$nativeExpressionTypes = $this->nativeExpressionTypes;
		$changed = VolatileExpressionHelper::invalidateGlobalStateReads($this, $this->services->reflectionProvider, $expressionTypes, $nativeExpressionTypes, $writtenStates);
		if (in_array('stat-cache', $writtenStates, true)) {
			// the file written may declare a class or a function that autoloading then finds
			$changed = VolatileExpressionHelper::invalidateNegativeExistenceChecks($this, $expressionTypes, $nativeExpressionTypes) || $changed;
		}

		if (!$changed) {
			return $this;
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * Forgets every tracked volatile global-state expression: argument-less
	 * function-call expressions whose value reflects mutable global/output-buffer
	 * state rather than just their arguments, superglobal variables and their offsets,
	 * negative results of existence checks (function_exists(), class_exists(), ...)
	 * because the invalidating code may define the missing function/class/etc.,
	 * and with $globalStateReads calls of functions that read global state.
	 * A call that only may have side effects passes false: like the results
	 * of possibly impure calls, those of global state getters stay remembered.
	 */
	public function invalidateVolatileExpressions(bool $globalStateReads = true): self
	{
		$expressionTypes = $this->expressionTypes;
		$nativeExpressionTypes = $this->nativeExpressionTypes;

		$changed = VolatileExpressionHelper::invalidateVolatileFunctionCalls($expressionTypes, $nativeExpressionTypes);
		$changed = VolatileExpressionHelper::invalidateSuperglobals($expressionTypes, $nativeExpressionTypes) || $changed;
		$changed = VolatileExpressionHelper::invalidateNegativeExistenceChecks($this, $expressionTypes, $nativeExpressionTypes) || $changed;
		if ($globalStateReads) {
			$changed = VolatileExpressionHelper::invalidateGlobalStateReads($this, $this->services->reflectionProvider, $expressionTypes, $nativeExpressionTypes) || $changed;
		}

		if (!$changed) {
			return $this;
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * Forgets negative results of the given existence checks (function_exists(),
	 * class_exists(), ...) because declaring a symbol may define the previously-missing one.
	 *
	 * @param list<'class_exists'|'interface_exists'|'trait_exists'|'enum_exists'|'function_exists'> $functionNames existence-check function names to forget
	 */
	public function invalidateExistenceCheckExpressions(array $functionNames, ?string $declaredSymbolName): self
	{
		$expressionTypes = $this->expressionTypes;
		$nativeExpressionTypes = $this->nativeExpressionTypes;

		if (!VolatileExpressionHelper::invalidateNegativeExistenceChecks($this, $expressionTypes, $nativeExpressionTypes, $functionNames, $declaredSymbolName)) {
			return $this;
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/** @api */
	public function hasVariableType(string $variableName): TrinaryLogic
	{
		return ScopeOps::hasVariableType($this, $variableName);
	}

	/** @api */
	public function getVariableType(string $variableName): Type
	{
		// a certainly defined variable, the common case, does not need the rest
		$holder = $this->expressionTypes['$' . $variableName] ?? null;
		if ($holder !== null && $holder->getCertainty()->yes()) {
			return $holder->getType();
		}

		$hasVariableType = $this->hasVariableType($variableName);

		if ($hasVariableType->maybe()) {
			if ($variableName === 'argc') {
				return StaticTypeFactory::argc();
			}
			if ($variableName === 'argv') {
				return StaticTypeFactory::argv();
			}
			if ($this->canAnyVariableExist()) {
				return new MixedType();
			}
		}

		if ($hasVariableType->no()) {
			throw new UndefinedVariableException($this, $variableName);
		}

		$varExprString = '$' . $variableName;
		if (!array_key_exists($varExprString, $this->expressionTypes)) {
			if ($this->isGlobalVariable($variableName)) {
				return new ArrayType(new BenevolentUnionType([new IntegerType(), new StringType()]), new MixedType(true));
			}
			return new MixedType();
		}

		return $this->expressionTypes[$varExprString]->getType();
	}

	/**
	 * @api
	 * @return list<string>
	 */
	public function getDefinedVariables(): array
	{
		$variables = [];
		foreach ($this->expressionTypes as $exprString => $holder) {
			if (!$holder->getExpr() instanceof Variable) {
				continue;
			}
			if (!$holder->getCertainty()->yes()) {
				continue;
			}

			$variables[] = substr($exprString, 1);
		}

		return $variables;
	}

	/**
	 * @api
	 * @return list<string>
	 */
	public function getMaybeDefinedVariables(): array
	{
		$variables = [];
		foreach ($this->expressionTypes as $exprString => $holder) {
			if (!$holder->getExpr() instanceof Variable) {
				continue;
			}
			if (!$holder->getCertainty()->maybe()) {
				continue;
			}

			$variables[] = substr($exprString, 1);
		}

		return $variables;
	}

	private function isGlobalVariable(string $variableName): bool
	{
		return in_array($variableName, self::SUPERGLOBAL_VARIABLES, true);
	}

	/** @api */
	public function hasConstant(Name $name): bool
	{
		$isCompilerHaltOffset = $name->toString() === '__COMPILER_HALT_OFFSET__';
		if ($isCompilerHaltOffset) {
			return $this->fileHasCompilerHaltStatementCalls();
		}

		if ($this->getGlobalConstantType($name) !== null) {
			return true;
		}

		return $this->services->reflectionProvider->hasConstant($name, $this);
	}

	private function fileHasCompilerHaltStatementCalls(): bool
	{
		$nodes = $this->services->parser->parseFile($this->getFile());
		foreach ($nodes as $node) {
			if ($node instanceof Node\Stmt\HaltCompiler) {
				return true;
			}
		}

		return false;
	}

	/** @api */
	public function isInAnonymousFunction(): bool
	{
		return $this->anonymousFunctionReflection !== null;
	}

	/** @api */
	public function getAnonymousFunctionReflection(): ?ClosureType
	{
		return $this->anonymousFunctionReflection;
	}

	/** @api */
	public function getAnonymousFunctionReturnType(): ?Type
	{
		if ($this->anonymousFunctionReflection === null) {
			return null;
		}

		return $this->anonymousFunctionReflection->getReturnType();
	}

	/**
	 * Returns a scope identical to this one but with the anonymous function
	 * reflection replaced. The scope entered at a closure/arrow carries only a
	 * shallow reflection (parameters + declared return); once the single body
	 * walk has gathered the returns, the engine builds the refined ClosureType and
	 * swaps it in here so the closure/arrow return-type node and its rules see the
	 * refined expected return.
	 */
	public function withAnonymousFunctionReflection(ClosureType $anonymousFunctionReflection): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/** @api */
	public function getType(Expr $node): Type
	{
		// a variable read is scope state and a literal is a constant - neither
		// needs the node walked, so asking about them ahead of the walk is not
		// the on-demand pricing the guard exists to catch
		if (
			NodeScopeResolver::$guardNewWorld
			&& isset(NodeScopeResolver::$guardRealExprIds[spl_object_id($node)])
			&& !isset(NodeScopeResolver::$guardProcessedExprIds[spl_object_id($node)])
			&& !($node instanceof Variable && is_string($node->name))
			&& !$node instanceof Node\Scalar\String_
			&& !$node instanceof Node\Scalar\Int_
			&& !$node instanceof Node\Scalar\Float_
		) {
			throw new ShouldNotHappenException(sprintf(
				'getType() asked about non-synthetic %s on line %d before it was processed by processExprNode() - it should consume the node\'s ExpressionResult instead.',
				get_class($node),
				$node->getStartLine(),
			));
		}

		$type = ScopeOps::getTypeFromCache($this, $node, $key);
		if ($type !== null) {
			return $type;
		}

		return $this->resolvedTypes[$key] = TypeUtils::resolveLateResolvableTypes($this->resolveType($key, $node));
	}

	public function getScopeType(Expr $expr): Type
	{
		return $this->getType($expr);
	}

	public function getScopeNativeType(Expr $expr): Type
	{
		return $this->getNativeType($expr);
	}

	public function getNodeKey(Expr $node): string
	{
		// ScopeOps::nodeKey() has the same fast path, but this method is hot enough
		// that the static call and the services fetch before it are measurable
		if ($node instanceof Variable && !$node->name instanceof Expr) {
			return '$' . $node->name;
		}

		return ScopeOps::nodeKey($node, $this->services->exprPrinter);
	}

	/** @internal */
	public function getExprPrinter(): ExprPrinter
	{
		return $this->services->exprPrinter;
	}

	/**
	 * Creates a copy of this scope with the given expression tables and flags
	 * replaced, keeping context, function, namespace and everything else.
	 *
	 * @internal called by ScopeOps
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ExpressionTypeHolder> $nativeExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, bool> $currentlyAssignedExpressions
	 * @param array<string, true> $currentlyAllowedUndefinedExpressions
	 * @param list<array{FunctionReflection|MethodReflection|null, ParameterReflection|null}> $inFunctionCallsStack
	 */
	public function duplicateWith(
		array $expressionTypes,
		array $nativeExpressionTypes,
		array $conditionalExpressions,
		array $currentlyAssignedExpressions,
		array $currentlyAllowedUndefinedExpressions,
		array $inFunctionCallsStack,
		bool $inFirstLevelStatement,
		bool $afterExtractCall,
	): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$inFirstLevelStatement,
			$currentlyAssignedExpressions,
			$currentlyAllowedUndefinedExpressions,
			$inFunctionCallsStack,
			$afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * A cache key of the scope state a closure's type can depend on. With
	 * $relevantRoots (the closure's free variables, '$this' included) only
	 * the expression types rooted in them contribute - narrow enough that
	 * loop-local churn does not invalidate the closure's cached type. Null
	 * means everything contributes (dynamic variable access in the body).
	 *
	 * @param list<string>|null $relevantRoots
	 */
	public function getClosureScopeCacheKey(?array $relevantRoots = null): string
	{
		$parts = [];
		foreach ($this->expressionTypes as $exprString => $expressionTypeHolder) {
			if ($expressionTypeHolder->getExpr() instanceof VirtualNode) {
				continue;
			}
			if ($relevantRoots !== null && !self::exprStringIsRootedIn($exprString, $relevantRoots)) {
				continue;
			}
			$parts[] = sprintf('%s::%s', $exprString, $expressionTypeHolder->getType()->describe(VerbosityLevel::cache()));
		}
		$parts[] = '---';

		$parts[] = sprintf(':%d', count($this->inFunctionCallsStack));
		foreach ($this->inFunctionCallsStack as [, $parameter]) {
			if ($parameter === null) {
				$parts[] = ',null';
				continue;
			}

			$parts[] = sprintf(',%s', $parameter->getType()->describe(VerbosityLevel::cache()));
		}

		return md5(implode("\n", $parts));
	}

	/** @param list<string> $roots */
	private static function exprStringIsRootedIn(string $exprString, array $roots): bool
	{
		foreach ($roots as $root) {
			if ($exprString === $root) {
				return true;
			}
			if (!str_starts_with($exprString, $root)) {
				continue;
			}

			$next = $exprString[strlen($root)];
			if ($next !== '_' && !ctype_alnum($next)) {
				return true;
			}
		}

		return false;
	}

	private function resolveType(string $exprString, Expr $node): Type
	{
		foreach ($this->services->expressionTypeResolverExtensions->getAll() as $extension) {
			$type = $extension->getType($node, $this);
			if ($type !== null) {
				return $type;
			}
		}

		$expressionType = ScopeOps::expressionTypeByKey($this, $node, $exprString);
		if ($expressionType !== null) {
			return $expressionType;
		}

		// NodeScopeResolver intercepts a first-class callable CallLike before the
		// ExprHandler dispatch - no handler supports the original node, its closure
		// type lives on the stored result's typeCallback (see the *CallableNode
		// handlers), mirroring TypeSpecifier::specifyTypesInCondition().
		if ($node instanceof Expr\CallLike && $node->isPartialFunctionApplication()) {
			return $this->resolveTypeOfNewWorldHandlerNode($node);
		}

		$exprHandler = ExprHandlerRegistry::resolve($node, $this->services->container);
		if ($exprHandler !== null) {
			return $this->resolveTypeOfNewWorldHandlerNode($node);
		}

		return new MixedType();
	}

	/**
	 * Resolves the type of a node whose ExprHandler produced an ExpressionResult.
	 * The answer comes from the ExpressionResult stored during the analysis
	 * currently in progress (its eager type or typeCallback), or from processing
	 * the node on demand (synthetic nodes, or no analysis in progress at all).
	 *
	 * The scope deliberately does not reference the storage - that would create
	 * a reference cycle that never gets collected (see ExpressionResultStorageStack).
	 */
	private function resolveTypeOfNewWorldHandlerNode(Expr $node): Type
	{
		// the hooks are the boundary between the rule-facing world and the
		// engine - a rule's NodeCallbackScope must not flow into result
		// callbacks or on-demand processing
		$scope = $this->toWalkScope();
		$storage = $this->services->expressionResultStorageStack->getCurrent();
		$counterfactualAsk = false;
		if ($storage !== null) {
			$result = $storage->findExpressionResult($node);
			if ($result !== null && $result->canResolveOwnType()) {
				// a counterfactual ask (the asking scope re-binds a variable the
				// expression reads, e.g. array_filter pricing its callback body
				// per constant element) must re-price the node on that scope -
				// the memoized walk-position type answers a different question
				$counterfactualAsk = !$result->askScopeVariableStateMatches($scope, $scope->nativeTypesPromoted);
				if (!$counterfactualAsk) {
					return $result->getTypeOnScope($scope, $scope->nativeTypesPromoted);
				}
			}
		}

		// A closure/arrow function type is computed directly (as
		// resolveCallableTypeForScope() also does) - never by processing it on
		// demand, which would re-enter ClosureHandler::processExpr() endlessly.
		// This answers both a closure whose result is not stored yet (its own
		// body walk asks for its type, and a callable parameter is derived from
		// it while it is being processed) and a closure passed as a call argument,
		// whose result NodeScopeResolver stores without an eager type.
		// ClosureProcessor::getClosureType()'s depth guard answers the self-by-ref ask.
		if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
			return $this->services->container->getByType(ClosureProcessor::class)->getClosureType($scope, $node, $storage);
		}

		if (!$counterfactualAsk && $storage !== null && $storage->findExpressionResult($node) !== null) {
			throw new ShouldNotHappenException(sprintf(
				'ExpressionResult of %s cannot resolve its own type (no eager type, no typeCallback).',
				get_class($node),
			));
		}

		// a synthetic node, or no analysis in progress
		$onDemandResult = $this->services->container->getByType(NodeScopeResolver::class)->processExprOnDemand(
			$node,
			$scope,
			$storage !== null ? $storage->duplicate() : new ExpressionResultStorage(),
		);

		return $onDemandResult->getTypeOnScope($scope, $scope->nativeTypesPromoted);
	}

	/**
	 * Prices the current (phpdoc, native) type pair of an expression that
	 * applySpecifiedTypes() needs to intersect with or subtract from but that
	 * is not tracked in the scope. Old-world filterBySpecifiedTypes() asked
	 * Scope::getType() here; pricing from the stored ExpressionResult answers
	 * through the typeCallback for converted handlers. A synthetic node the
	 * analysis never processed - e.g. the plain-chain variant a nullsafe
	 * narrowing emits ($a->b() alongside $a?->b()) - is priced on demand,
	 * mirroring resolveTypeOfNewWorldHandlerNode(); its real subnodes answer
	 * from stored results so the on-demand walk terminates. Returns null only
	 * when there is no analysis in progress to price against.
	 *
	 * This scope might already carry a part of the narrowing. A stored result
	 * that is correct on the scope the narrowing started from is good enough.
	 *
	 * @return array{Type, Type}|null
	 */
	private function getCurrentTypesOfSpecifiedExpr(Expr $expr, self $applyingScope): ?array
	{
		$storage = $this->services->expressionResultStorageStack->getCurrent();
		if ($storage === null) {
			return null;
		}

		// a narrowable expression's scope-view type is derived from tracked
		// state - the application-point semantics this method exists for. The
		// stored result must NOT win here: a narrowing entry's node sits inside
		// the condition (the \$a of `'' !== \$a`, walked on a truthy branch), so
		// its walk-position type carries branch narrowing that would poison the
		// base the narrowing is applied to. A nullsafe-containing chain is the
		// exception: deriving it from tracked state re-prices its links on
		// receiver state an active isset/?? ensure devices non-null, losing the
		// short-circuit's null - its stored result keeps it.
		$exprResult = $storage->findExpressionResult($expr);
		if (
			(
				($expr instanceof Expr\Variable && is_string($expr->name))
				|| $expr instanceof PropertyFetch
				|| $expr instanceof Expr\ArrayDimFetch
				|| $expr instanceof Expr\StaticPropertyFetch
				// argument-less instance calls: the shape @phpstan-assert subjects
				// take (synthetic per-build nodes, never stored - a walk per
				// application otherwise)
				|| ($expr instanceof Expr\MethodCall && $expr->name instanceof Identifier && !$expr->isPartialFunctionApplication() && $expr->getArgs() === [])
			)
			&& ($exprResult === null || !$exprResult->containsNullsafe())
		) {
			return [
				$this->resolveScopeStateType($expr, $this->nativeTypesPromoted),
				$this->resolveScopeStateType($expr, true),
			];
		}

		if ($exprResult !== null) {
			foreach ([$applyingScope, $this] as $scope) {
				if (
					!$exprResult->answersOnScope($scope, $scope->nativeTypesPromoted)
					|| !$exprResult->answersOnScope($scope, true)
				) {
					continue;
				}

				// a type tracked for the whole expression on the asking scope wins over
				// the stored result's own type: a handler (e.g. isset/empty via
				// NonNullabilityHelper) may have processed the inner expression on a
				// scope that strips null, so the result's type would be stale for the
				// narrowing the caller is applying
				return [
					$exprResult->getTypeOnScope($scope, $scope->nativeTypesPromoted),
					$exprResult->getTypeOnScope($scope, true),
				];
			}
		}

		// a call subject (or a synthetic plain-chain variant) is priced on
		// demand: one walk answers both flavours. Not memoized - a census
		// showed repeat asks for the same unstored subject on one scope
		// never happen (0 hits across corpora)
		$scope = $this->toWalkScope();
		$result = $this->services->container->getByType(NodeScopeResolver::class)->processExprOnDemand(
			$expr,
			$scope,
			$storage->duplicate(),
		);

		return [
			$result->getTypeOnScope($scope, $scope->nativeTypesPromoted),
			$result->getTypeOnScope($scope, true),
		];
	}

	/**
	 * Narrowing counterpart of resolveTypeOfNewWorldHandlerNode() - the old-world
	 * TypeSpecifier dispatcher asks here for a node's narrowing. Returns null when
	 * the ExpressionResult carries no specifyTypesCallback - the dispatcher falls
	 * back to default truthy/falsey narrowing.
	 *
	 * @internal
	 */
	public function specifyTypesOfNewWorldHandlerNode(Expr $node, TypeSpecifierContext $context): SpecifiedTypes
	{
		return $this->obtainResultForNode($node)->getSpecifiedTypesForScope($this->toWalkScope(), $context);
	}

	/**
	 * Obtains the ExpressionResult of a node so its narrowing/type can be asked
	 * (getSpecifiedTypesForScope()/getTypeOnScope()): the stored result of an
	 * already-processed node, or - for a synthetic node (or with no analysis in
	 * progress) - the result of processing it on demand against a duplicate of
	 * the current storage, so the throwaway walk never pollutes the live one.
	 */
	public function obtainResultForNode(Expr $node): ExpressionResult
	{
		$storage = $this->services->expressionResultStorageStack->getCurrent();
		if ($storage !== null) {
			$result = $storage->findExpressionResult($node);
			if ($result !== null) {
				return $result;
			}
		}

		if (
			NodeScopeResolver::$guardNewWorld
			&& isset(NodeScopeResolver::$guardRealExprIds[spl_object_id($node)])
			&& !isset(NodeScopeResolver::$guardProcessedExprIds[spl_object_id($node)])
		) {
			throw new ShouldNotHappenException(sprintf(
				'obtainResultForNode() asked about non-synthetic %s on line %d before it was processed by processExprNode() - it should consume the node\'s ExpressionResult instead.',
				get_class($node),
				$node->getStartLine(),
			));
		}

		// see resolveTypeOfNewWorldHandlerNode() - rules ask the dispatcher
		// with their NodeCallbackScope (e.g. ImpossibleCheckTypeHelper), the engine
		// side of the boundary works with the mutating flavor
		$scope = $this->toWalkScope();

		// a synthetic node, or no analysis in progress
		return $this->services->container->getByType(NodeScopeResolver::class)->processExprOnDemand(
			$node,
			$scope,
			$storage !== null ? $storage->duplicate() : new ExpressionResultStorage(),
		);
	}

	/**
	 * Makes the storage answer type questions asked on this scope (and every
	 * scope sharing its ExpressionResultStorageStack) for the duration of an
	 * analysis. The caller must pop in a finally block.
	 */
	public function pushExpressionResultStorage(ExpressionResultStorage $storage): void
	{
		$this->services->expressionResultStorageStack->push($storage);
	}

	public function popExpressionResultStorage(): void
	{
		$this->services->expressionResultStorageStack->pop();
	}

	/**
	 * The ExpressionResultStorage of the analysis currently in progress, the one
	 * resolveTypeOfNewWorldHandlerNode() prices synthetic nodes against. A handler
	 * pricing a synthetic node from a lazily-invoked typeCallback must use this
	 * (not a storage captured at processExpr() time): a later re-evaluation
	 * (e.g. findEarlyTerminatingExpr()) runs under a different current storage,
	 * and the captured one would resolve the synthetic node's real subnodes from
	 * stale stored results.
	 *
	 * @internal
	 */
	/** The settled stored result of the current storage - NodeCallbackScope's no-switch fast path. */
	protected function findSettledStoredResult(Expr $node): ?ExpressionResult
	{
		$storage = $this->services->expressionResultStorageStack->getCurrent();
		if ($storage === null) {
			return null;
		}

		return $storage->findExpressionResult($node);
	}

	public function getCurrentExpressionResultStorage(): ?ExpressionResultStorage
	{
		return $this->services->expressionResultStorageStack->getCurrent();
	}

	public function withTemplateArgumentFrame(?TemplateArgumentFrame $frame): self
	{
		$scope = $this->withoutMemoizedTypes();
		$scope->templateArgumentFrame = $frame;
		return $scope;
	}

	/**
	 * The frame of the body being walked when its template arguments are
	 * inferred from their usages - null without the unresolvedTemplateArguments
	 * toggle, whose bodies are still walked in two passes.
	 */
	public function getCurrentTemplateArgumentFrame(): ?TemplateArgumentFrame
	{
		if ($this->templateArgumentFrame === null || !$this->templateArgumentFrame->resolvesTemplateArguments()) {
			return null;
		}

		return $this->templateArgumentFrame;
	}

	/** The frame of the body being walked in two passes. */
	public function getCurrentBodyFrame(): ?TemplateArgumentFrame
	{
		return $this->templateArgumentFrame;
	}

	public function getTemplateArgumentConstraints(): ?TemplateArgumentConstraints
	{
		return $this->templateArgumentConstraints;
	}

	public function withTemplateArgumentConstraints(?TemplateArgumentConstraints $constraints): self
	{
		if ($constraints === $this->templateArgumentConstraints) {
			return $this;
		}
		$scope = clone $this;
		$scope->nodeCallbackScope = null;
		$scope->scopeOutOfFirstLevelStatement = null;
		$scope->scopeWithPromotedNativeTypes = null;
		$scope->templateArgumentConstraints = $constraints;
		return $scope;
	}

	/** Inference facts join independently of variable-state convergence and branch termination. */
	public function addTemplateArgumentConstraints(?TemplateArgumentConstraints $constraints): self
	{
		if ($constraints === null || $constraints->isEmpty()) {
			return $this;
		}

		return $this->withTemplateArgumentConstraints($this->templateArgumentConstraints === null ? $constraints : $this->templateArgumentConstraints->merge($constraints));
	}

	/**
	 * A copy of this scope without its memoized type answers: the recorded
	 * entry scope of a statement the second pass re-walks answered questions
	 * during the observation pass with unresolved template arguments in them.
	 */
	public function withoutMemoizedTypes(): self
	{
		return $this->duplicateWith(
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->inFirstLevelStatement,
			$this->afterExtractCall,
		);
	}

	/**
	 * The variables spelled by the tracked expressions whose state differs
	 * between this scope and $other - a statement mentioning none of them walks
	 * the same on both - or null when a differing entry has no variable root (a
	 * static property, a class constant fetch). Every variable of an entry counts,
	 * not just its root: assigning $b invalidates $a->get($b).
	 *
	 * @return list<string>|null
	 */
	public function getDifferingVariableRoots(self $other): ?array
	{
		$roots = [];
		$tables = [
			[$this->expressionTypes, $other->expressionTypes],
			[$this->nativeExpressionTypes, $other->nativeExpressionTypes],
		];
		foreach ($tables as [$ours, $theirs]) {
			foreach ($ours as $key => $holder) {
				$theirHolder = $theirs[$key] ?? null;
				if ($theirHolder !== null && ($theirHolder === $holder || $holder->equals($theirHolder))) {
					continue;
				}
				$variables = self::getVariablesOfExpressionKey($key);
				if ($variables === null) {
					return null;
				}
				foreach ($variables as $variable) {
					$roots[$variable] = true;
				}
			}
			foreach ($theirs as $key => $holder) {
				if (isset($ours[$key])) {
					continue;
				}
				$variables = self::getVariablesOfExpressionKey($key);
				if ($variables === null) {
					return null;
				}
				foreach ($variables as $variable) {
					$roots[$variable] = true;
				}
			}
		}
		foreach ($this->conditionalExpressions as $key => $holders) {
			$theirHolders = $other->conditionalExpressions[$key] ?? null;
			if ($theirHolders !== null && ($theirHolders === $holders || self::areSameConditionalHolders($theirHolders, $holders))) {
				continue;
			}
			$variables = self::getVariablesOfExpressionKey($key);
			if ($variables === null) {
				return null;
			}
			foreach ($variables as $variable) {
				$roots[$variable] = true;
			}
		}
		foreach (array_keys($other->conditionalExpressions) as $key) {
			if (isset($this->conditionalExpressions[$key])) {
				continue;
			}
			$variables = self::getVariablesOfExpressionKey($key);
			if ($variables === null) {
				return null;
			}
			foreach ($variables as $variable) {
				$roots[$variable] = true;
			}
		}

		// a statement narrowing one of the expressions that hold the same value
		// narrows the others too, so it differs in effect even when it mentions
		// only one whose own state is the same
		$ourSharedValues = self::describeSharedValues($this->expressionTypes);
		$theirSharedValues = self::describeSharedValues($other->expressionTypes);
		foreach ($ourSharedValues + $theirSharedValues as $key => $description) {
			if (($ourSharedValues[$key] ?? null) === ($theirSharedValues[$key] ?? null)) {
				$differs = false;
				foreach (explode(' ', $description) as $sharingKey) {
					$variable = self::getRootVariableOfSharingKey($sharingKey);
					if ($variable !== null && isset($roots[$variable])) {
						$differs = true;
						break;
					}
				}
				if (!$differs) {
					continue;
				}
			}
			$variable = self::getRootVariableOfSharingKey($key);
			if ($variable === null) {
				return null;
			}
			$roots[$variable] = true;
		}

		return array_keys($roots);
	}

	/** The variable in the key of an expression with a value ID, null for a static property. */
	private static function getRootVariableOfSharingKey(string $key): ?string
	{
		if ($key[0] !== '$') {
			return null;
		}
		$end = strpos($key, '->');

		return $end === false ? substr($key, 1) : substr($key, 1, $end - 1);
	}

	/**
	 * The variables spelled by the guards of the conditional expressions only one
	 * of this scope and $other has, or null when such a guard has no variable root.
	 * A statement narrowing one of these guards applies the holder to its target on
	 * one side only, so it differs in effect even when it mentions no variable
	 * getDifferingVariableRoots() returns.
	 *
	 * @return list<string>|null
	 */
	public function getDifferingConditionalGuardRoots(self $other): ?array
	{
		$roots = [];
		$seenGuardKeys = [];
		$conditionalTables = [
			[$this->conditionalExpressions, $other->conditionalExpressions],
			[$other->conditionalExpressions, $this->conditionalExpressions],
		];
		foreach ($conditionalTables as [$ours, $theirs]) {
			foreach ($ours as $key => $holders) {
				$theirHolders = $theirs[$key] ?? [];
				if ($theirHolders === $holders) {
					continue;
				}
				foreach (array_diff_key($holders, $theirHolders) as $holder) {
					foreach (array_keys($holder->getConditionExpressionTypeHolders()) as $guardKey) {
						if (isset($seenGuardKeys[$guardKey])) {
							continue;
						}
						$seenGuardKeys[$guardKey] = true;
						$variables = self::getVariablesOfExpressionKey($guardKey);
						if ($variables === null) {
							return null;
						}
						foreach ($variables as $variable) {
							$roots[$variable] = true;
						}
					}
				}
			}
		}

		return array_keys($roots);
	}

	/**
	 * The variables an expression key spells, or null when the key is not
	 * rooted in a variable.
	 *
	 * @return list<string>|null
	 */
	private static function getVariablesOfExpressionKey(string $key): ?array
	{
		if (preg_match('/^\$[a-zA-Z_\x80-\xff]/', $key) !== 1) {
			return null;
		}

		preg_match_all('/\$([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)/', $key, $matches);

		return $matches[1];
	}

	/**
	 * Every walk of a statement creates its holders anew, so equal ones are
	 * recognized by their keys, which describe the whole holder.
	 *
	 * @param ConditionalExpressionHolder[] $holders
	 * @param ConditionalExpressionHolder[] $otherHolders
	 */
	private static function areSameConditionalHolders(array $holders, array $otherHolders): bool
	{
		return count($holders) === count($otherHolders) && array_diff_key($holders, $otherHolders) === [];
	}

	/**
	 * This scope after a statement whose recorded walk stands: the entries the
	 * statement changed or removed between its recorded entry and exit scopes
	 * are carried over, everything else keeps this scope's state.
	 */
	public function withRecordedStatementDelta(self $recordedEntry, self $recordedExit): self
	{
		$conditionalExpressions = $this->conditionalExpressions;
		foreach (array_keys($recordedExit->conditionalExpressions + $recordedEntry->conditionalExpressions) as $key) {
			$entryHolders = $recordedEntry->conditionalExpressions[$key] ?? [];
			$exitHolders = $recordedExit->conditionalExpressions[$key] ?? [];
			if ($entryHolders === $exitHolders) {
				continue;
			}
			$currentHolders = $conditionalExpressions[$key] ?? [];
			if ($currentHolders !== $entryHolders && !self::areSameConditionalHolders($currentHolders, $entryHolders)) {
				// the statement changed the holders of an expression whose holders
				// differ here (e.g. it assigned the guard of one): the recorded
				// exit's holders describe the recorded state, so keep only this
				// scope's holders that the recorded walk kept
				$exitHolders = array_intersect_key($currentHolders, $entryHolders, $exitHolders);
			}
			if ($exitHolders === []) {
				unset($conditionalExpressions[$key]);
				continue;
			}
			$conditionalExpressions[$key] = $exitHolders;
		}

		$valueIds = [];

		return $this->duplicateWith(
			self::applyRecordedHolderDelta($this->expressionTypes, $recordedEntry->expressionTypes, $recordedExit->expressionTypes, $valueIds),
			self::applyRecordedHolderDelta($this->nativeExpressionTypes, $recordedEntry->nativeExpressionTypes, $recordedExit->nativeExpressionTypes, $valueIds),
			$conditionalExpressions,
			[],
			[],
			[],
			$this->inFirstLevelStatement,
			$recordedExit->afterExtractCall,
		);
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $current
	 * @param array<string, ExpressionTypeHolder> $recordedEntry
	 * @param array<string, ExpressionTypeHolder> $recordedExit
	 * @param array<int, int> $valueIds the ID in the current scope of each value the recorded entry has an ID for
	 * @return array<string, ExpressionTypeHolder>
	 */
	private static function applyRecordedHolderDelta(array $current, array $recordedEntry, array $recordedExit, array &$valueIds): array
	{
		$entry = $current;
		$changedValueIds = [];
		foreach ($recordedExit as $key => $holder) {
			$entryHolder = $recordedEntry[$key] ?? null;
			if (
				$entryHolder !== null
				&& (
					$entryHolder === $holder
					|| ($entryHolder->getValueId() === $holder->getValueId() && $entryHolder->equals($holder))
				)
			) {
				continue;
			}
			// the statement can give another ID to a variable it does not mention, whose type can differ here
			$current[$key] = $entryHolder !== null && isset($entry[$key]) && $entryHolder->equals($holder) ? $entry[$key]->withValueId($holder->getValueId()) : $holder;
			if ($holder->getValueId() === null || $holder->getValueId() < 0) {
				continue;
			}
			$changedValueIds[$key] = $holder->getValueId();
		}
		foreach (array_keys($recordedEntry) as $key) {
			if (isset($recordedExit[$key])) {
				continue;
			}
			unset($current[$key]);
		}
		if ($changedValueIds === []) {
			return $current;
		}

		// the recorded walk knew the values the statement reads under its own IDs
		foreach ($recordedEntry as $key => $entryHolder) {
			$recordedValueId = $entryHolder->getValueId();
			if ($recordedValueId === null || $recordedValueId < 0 || !isset($entry[$key])) {
				continue;
			}
			$valueIds[$recordedValueId] ??= $entry[$key]->getValueId() ?? ExpressionTypeHolder::createValueId();
			if (!isset($current[$key]) || $current[$key] !== $entry[$key]) {
				continue;
			}
			$current[$key] = $entry[$key]->withValueId($valueIds[$recordedValueId]);
		}
		foreach ($changedValueIds as $key => $valueId) {
			if (!isset($valueIds[$valueId])) {
				continue;
			}
			$current[$key] = $current[$key]->withValueId($valueIds[$valueId]);
		}

		return $current;
	}

	/** @api */
	public function getNativeType(Expr $expr): Type
	{
		return $this->promoteNativeTypes()->getType($expr);
	}

	public function getKeepVoidType(Expr $node): Type
	{
		if (
			!$node instanceof Match_
			&& !$node instanceof Expr\Yield_
			&& !$node instanceof Expr\YieldFrom
			&& (
				(
					!$node instanceof FuncCall
					&& !$node instanceof MethodCall
					&& !$node instanceof Expr\NullsafeMethodCall
					&& !$node instanceof Expr\StaticCall
				) || $node->isPartialFunctionApplication()
			)
		) {
			return $this->getScopeStateType($node);
		}

		$originalType = $this->getScopeStateType($node);
		if (!TypeCombinator::containsNull($originalType)) {
			return $originalType;
		}

		// the null may be a projected void: read the call's/match's raw
		// (void-kept) own type. A result already stored in the current frame is
		// read directly; a node evaluated on a different scope - e.g. an arrow
		// body typed on the closure scope - is processed on demand there, its
		// raw own type keeping void without any keep-void marker on the node.
		$storage = $this->services->expressionResultStorageStack->getCurrent();
		$result = $storage?->findExpressionResult($node);
		$result ??= $this->services->container->getByType(NodeScopeResolver::class)->processExprOnDemand(
			$node,
			$this->toWalkScope(),
			$storage !== null ? $storage->duplicate() : new ExpressionResultStorage(),
		);

		return $result->getKeepVoidType($this->nativeTypesPromoted);
	}

	public function doNotTreatPhpDocTypesAsCertain(): self
	{
		return $this->promoteNativeTypes();
	}

	private function promoteNativeTypes(): self
	{
		if ($this->nativeTypesPromoted) {
			return $this;
		}

		if ($this->scopeWithPromotedNativeTypes !== null) {
			return $this->scopeWithPromotedNativeTypes;
		}

		return $this->scopeWithPromotedNativeTypes = $this->scopeFactory->create(
			$this->context,
			$this->declareStrictTypes,
			$this->function,
			$this->namespace,
			$this->nativeExpressionTypes,
			[],
			[],
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			true,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	/** @api */
	public function resolveName(Name $name): string
	{
		$originalClass = (string) $name;
		if ($this->isInClass()) {
			$lowerClass = strtolower($originalClass);
			if (in_array($lowerClass, [
				'self',
				'static',
			], true)) {
				if ($this->inClosureBindScopeClasses !== [] && $this->inClosureBindScopeClasses !== ['static']) {
					return $this->inClosureBindScopeClasses[0];
				}
				return $this->getClassReflection()->getName();
			} elseif ($lowerClass === 'parent') {
				$currentClassReflection = $this->getClassReflection();
				if ($currentClassReflection->getParentClass() !== null) {
					return $currentClassReflection->getParentClass()->getName();
				}
			}
		}

		return $originalClass;
	}

	/** @api */
	public function resolveTypeByName(Name $name): TypeWithClassName
	{
		if ($name->toLowerString() === 'static' && $this->isInClass()) {
			if ($this->inClosureBindScopeClasses !== [] && $this->inClosureBindScopeClasses !== ['static']) {
				if ($this->services->reflectionProvider->hasClass($this->inClosureBindScopeClasses[0])) {
					return new StaticType($this->services->reflectionProvider->getClass($this->inClosureBindScopeClasses[0]));
				}
			}

			return new StaticType($this->getClassReflection());
		}

		$originalClass = $this->resolveName($name);
		if ($this->isInClass()) {
			if ($this->inClosureBindScopeClasses === [$originalClass]) {
				if ($this->services->reflectionProvider->hasClass($originalClass)) {
					return new ThisType($this->services->reflectionProvider->getClass($originalClass));
				}
				return new ObjectType($originalClass);
			}

			$thisType = new ThisType($this->getClassReflection());
			$ancestor = $thisType->getAncestorWithClassName($originalClass);
			if ($ancestor !== null) {
				return $ancestor;
			}
		}

		return new ObjectType($originalClass);
	}

	/**
	 * @api
	 * @param mixed $value
	 */
	public function getTypeFromValue($value): Type
	{
		return ConstantTypeHelper::getTypeFromValue($value);
	}

	/** @api */
	public function hasExpressionType(Expr $node): TrinaryLogic
	{
		return ScopeOps::hasExpressionType($this, $node, $this->services->exprPrinter);
	}

	/**
	 * Reads the type tracked for an expression straight from its holder, skipping
	 * the extension/dispatch/cache machinery that getType() runs. Only valid when
	 * hasExpressionType($node) is yes - mirrors resolveType()'s tracked-holder
	 * early return and is what ExpressionResult uses on its tracked-holder path.
	 *
	 * @internal
	 */
	public function getTrackedExpressionType(Expr $node): Type
	{
		return $this->expressionTypes[$this->getNodeKey($node)]->getType();
	}

	/**
	 * The type of the value a narrowing refined the tracked expression's type
	 * from, null when the expression is not tracked or holds a value of its own.
	 *
	 * @internal
	 */
	public function getNarrowedFromType(Expr $node): ?Type
	{
		$exprString = $this->getNodeKey($node);
		if (!array_key_exists($exprString, $this->expressionTypes)) {
			return null;
		}

		return $this->expressionTypes[$exprString]->getNarrowedFrom();
	}

	/**
	 * @param MethodReflection|FunctionReflection|null $reflection
	 */
	public function pushInFunctionCall($reflection, ?ParameterReflection $parameter, bool $rememberTypes): self
	{
		$stack = $this->inFunctionCallsStack;
		$stack[] = [$reflection, $parameter];

		$functionScope = $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$stack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);

		if ($rememberTypes) {
			$functionScope->resolvedTypes = $this->resolvedTypes;
		}

		return $functionScope;
	}

	public function popInFunctionCall(): self
	{
		$stack = $this->inFunctionCallsStack;
		array_pop($stack);

		$parentScope = $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$stack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);

		$parentScope->resolvedTypes = $this->resolvedTypes;

		return $parentScope;
	}

	/** @api */
	public function isInClassExists(string $className): bool
	{
		foreach ($this->inFunctionCallsStack as [$inFunctionCall]) {
			if (!$inFunctionCall instanceof FunctionReflection) {
				continue;
			}

			if (in_array($inFunctionCall->getName(), [
				'class_exists',
				'interface_exists',
				'trait_exists',
				'enum_exists',
			], true)) {
				return true;
			}
		}

		// interface_exists() etc. imply class_exists() therefore not listed here
		$expr = new FuncCall(new FullyQualified('class_exists'), [
			new Arg(new String_(ltrim($className, '\\'))),
		]);

		return $this->getType($expr)->isTrue()->yes();
	}

	public function getFunctionCallStack(): array
	{
		return array_values(array_filter(
			array_map(static fn ($values) => $values[0], $this->inFunctionCallsStack),
			static fn (FunctionReflection|MethodReflection|null $reflection) => $reflection !== null,
		));
	}

	public function getFunctionCallStackWithParameters(): array
	{
		return array_values(array_filter(
			$this->inFunctionCallsStack,
			static fn ($item) => $item[0] !== null,
		));
	}

	/** @api */
	public function isInFunctionExists(string $functionName): bool
	{
		$expr = new FuncCall(new FullyQualified('function_exists'), [
			new Arg(new String_(ltrim($functionName, '\\'))),
		]);

		return $this->getType($expr)->isTrue()->yes();
	}

	/** @api */
	public function enterClass(ClassReflection $classReflection): self
	{
		$thisHolder = ExpressionTypeHolder::createYes(new Variable('this'), new ThisType($classReflection));
		$constantTypes = $this->getConstantTypes();
		$constantTypes['$this'] = $thisHolder;
		$nativeConstantTypes = $this->getNativeConstantTypes();
		$nativeConstantTypes['$this'] = $thisHolder;

		return $this->scopeFactory->create(
			$this->context->enterClass($classReflection),
			$this->isDeclareStrictTypes(),
			null,
			$this->getNamespace(),
			$constantTypes,
			$nativeConstantTypes,
			[],
			[],
			null,
			true,
			[],
			[],
			[],
			false,
			$classReflection->isAnonymous() ? $this : null,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	public function enterTrait(ClassReflection $traitReflection): self
	{
		$namespace = null;
		$traitName = $traitReflection->getName();
		$traitNameParts = explode('\\', $traitName);
		if (count($traitNameParts) > 1) {
			$namespace = implode('\\', array_slice($traitNameParts, 0, -1));
		}
		return $this->scopeFactory->create(
			$this->context->enterTrait($traitReflection),
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$namespace,
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			[],
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	/**
	 * @api
	 * @param Type[] $phpDocParameterTypes
	 * @param Type[] $parameterOutTypes
	 * @param array<string, bool> $immediatelyInvokedCallableParameters
	 * @param array<string, Type> $phpDocClosureThisTypeParameters
	 * @param array<string, bool> $phpDocPureUnlessCallableIsImpureParameters
	 * @param array<string, bool> $phpDocPureUnlessParameterPassedParameters
	 */
	public function enterClassMethod(
		Node\Stmt\ClassMethod $classMethod,
		TemplateTypeMap $templateTypeMap,
		array $phpDocParameterTypes,
		?Type $phpDocReturnType,
		?Type $throwType,
		?string $deprecatedDescription,
		bool $isDeprecated,
		bool $isInternal,
		bool $isFinal,
		?bool $isPure = null,
		bool $acceptsNamedArguments = true,
		?Assertions $asserts = null,
		?Type $selfOutType = null,
		?string $phpDocComment = null,
		array $parameterOutTypes = [],
		array $immediatelyInvokedCallableParameters = [],
		array $phpDocClosureThisTypeParameters = [],
		bool $isConstructor = false,
		?ResolvedPhpDocBlock $resolvedPhpDocBlock = null,
		array $phpDocPureUnlessCallableIsImpureParameters = [],
		array $phpDocPureUnlessParameterPassedParameters = [],
	): self
	{
		if (!$this->isInClass()) {
			throw new ShouldNotHappenException();
		}

		return $this->enterFunctionLike(
			new PhpMethodFromParserNodeReflection(
				$this->getClassReflection(),
				$classMethod,
				null,
				$this->getFile(),
				$templateTypeMap,
				$this->getRealParameterTypes($classMethod),
				array_map(fn (Type $type): Type => $this->transformStaticType(TemplateTypeHelper::toArgument($type)), $phpDocParameterTypes),
				$this->getRealParameterDefaultValues($classMethod),
				$this->getParameterAttributes($classMethod),
				$this->transformStaticType($this->getFunctionType($classMethod->returnType, false, false)),
				$phpDocReturnType !== null ? $this->transformStaticType(TemplateTypeHelper::toArgument($phpDocReturnType)) : null,
				$throwType !== null ? $this->transformStaticType(TemplateTypeHelper::toArgument($throwType)) : null,
				$deprecatedDescription,
				$isDeprecated,
				$isInternal,
				$isFinal,
				$isPure,
				$acceptsNamedArguments,
				$asserts ?? Assertions::createEmpty(),
				$selfOutType,
				$phpDocComment,
				$resolvedPhpDocBlock,
				array_map(fn (Type $type): Type => $this->transformStaticType(TemplateTypeHelper::toArgument($type)), $parameterOutTypes),
				$immediatelyInvokedCallableParameters,
				array_map(fn (Type $type): Type => $this->transformStaticType(TemplateTypeHelper::toArgument($type)), $phpDocClosureThisTypeParameters),
				$isConstructor,
				$this->services->attributeReflectionFactory->fromAttrGroups($classMethod->attrGroups, InitializerExprContext::fromStubParameter($this->getClassReflection()->getName(), $this->getFile(), $classMethod)),
				$phpDocPureUnlessCallableIsImpureParameters,
				$phpDocPureUnlessParameterPassedParameters,
			),
			!$classMethod->isStatic(),
		);
	}

	/**
	 * @param Type[] $phpDocParameterTypes
	 */
	public function enterPropertyHook(
		Node\PropertyHook $hook,
		string $propertyName,
		Identifier|Name|ComplexType|null $nativePropertyTypeNode,
		?Type $phpDocPropertyType,
		array $phpDocParameterTypes,
		?Type $throwType,
		?string $deprecatedDescription,
		bool $isDeprecated,
		?bool $isPure,
		?string $phpDocComment,
		?ResolvedPhpDocBlock $resolvedPhpDocBlock = null,
	): self
	{
		if (!$this->isInClass()) {
			throw new ShouldNotHappenException();
		}

		$phpDocParameterTypes = array_map(fn (Type $type): Type => $this->transformStaticType(TemplateTypeHelper::toArgument($type)), $phpDocParameterTypes);

		$hookName = $hook->name->toLowerString();
		if ($hookName === 'set') {
			if ($hook->params === []) {
				$hook = clone $hook;
				$hook->params = [
					new Node\Param(new Variable('value'), type: $nativePropertyTypeNode),
				];
			}

			$firstParam = $hook->params[0] ?? null;
			if (
				$firstParam !== null
				&& $phpDocPropertyType !== null
				&& $firstParam->var instanceof Variable
				&& is_string($firstParam->var->name)
			) {
				$valueParamPhpDocType = $phpDocParameterTypes[$firstParam->var->name] ?? null;
				if ($valueParamPhpDocType === null) {
					$phpDocParameterTypes[$firstParam->var->name] = $this->transformStaticType(TemplateTypeHelper::toArgument($phpDocPropertyType));
				}
			}

			$realReturnType = new VoidType();
			$phpDocReturnType = null;
		} elseif ($hookName === 'get') {
			$realReturnType = $this->getFunctionType($nativePropertyTypeNode, false, false);
			$phpDocReturnType = $phpDocPropertyType !== null ? $this->transformStaticType(TemplateTypeHelper::toArgument($phpDocPropertyType)) : null;
		} else {
			throw new ShouldNotHappenException();
		}

		$realParameterTypes = $this->getRealParameterTypes($hook);

		return $this->enterFunctionLike(
			new PhpMethodFromParserNodeReflection(
				$this->getClassReflection(),
				$hook,
				$propertyName,
				$this->getFile(),
				TemplateTypeMap::createEmpty(),
				$realParameterTypes,
				$phpDocParameterTypes,
				[],
				$this->getParameterAttributes($hook),
				$realReturnType,
				$phpDocReturnType,
				$throwType !== null ? $this->transformStaticType(TemplateTypeHelper::toArgument($throwType)) : null,
				$deprecatedDescription,
				$isDeprecated,
				false,
				false,
				$isPure,
				true,
				Assertions::createEmpty(),
				null,
				$phpDocComment,
				$resolvedPhpDocBlock,
				[],
				[],
				[],
				false,
				$this->services->attributeReflectionFactory->fromAttrGroups($hook->attrGroups, InitializerExprContext::fromStubParameter($this->getClassReflection()->getName(), $this->getFile(), $hook)),
				[],
				[],
			),
			true,
		);
	}

	private function transformStaticType(Type $type): Type
	{
		return TypeTraverser::mapMemoized($type, new TransformStaticTypeTraverser($this));
	}

	/**
	 * @return Type[]
	 */
	private function getRealParameterTypes(Node\FunctionLike $functionLike): array
	{
		$realParameterTypes = [];
		foreach ($functionLike->getParams() as $parameter) {
			if (!$parameter->var instanceof Variable || !is_string($parameter->var->name)) {
				throw new ShouldNotHappenException();
			}
			$realParameterTypes[$parameter->var->name] = $this->getFunctionType(
				$parameter->type,
				$this->isParameterValueNullable($parameter) && $parameter->flags === 0,
				false,
			);
		}

		return $realParameterTypes;
	}

	/**
	 * @return Type[]
	 */
	private function getRealParameterDefaultValues(Node\FunctionLike $functionLike): array
	{
		$realParameterDefaultValues = [];
		foreach ($functionLike->getParams() as $parameter) {
			if ($parameter->default === null) {
				continue;
			}
			if (!$parameter->var instanceof Variable || !is_string($parameter->var->name)) {
				throw new ShouldNotHappenException();
			}
			$realParameterDefaultValues[$parameter->var->name] = $this->services->initializerExprTypeResolver->getType($parameter->default, InitializerExprContext::fromScope($this));
		}

		return $realParameterDefaultValues;
	}

	/**
	 * @return array<string, list<AttributeReflection>>
	 */
	private function getParameterAttributes(ClassMethod|Function_|PropertyHook $functionLike): array
	{
		$parameterAttributes = [];
		$className = null;
		if ($this->isInClass()) {
			$className = $this->getClassReflection()->getName();
		}
		foreach ($functionLike->getParams() as $parameter) {
			if (!$parameter->var instanceof Variable || !is_string($parameter->var->name)) {
				throw new ShouldNotHappenException();
			}

			$parameterAttributes[$parameter->var->name] = $this->services->attributeReflectionFactory->fromAttrGroups($parameter->attrGroups, InitializerExprContext::fromStubParameter($className, $this->getFile(), $functionLike));
		}

		return $parameterAttributes;
	}

	/**
	 * @api
	 * @param Type[] $phpDocParameterTypes
	 * @param Type[] $parameterOutTypes
	 * @param array<string, bool> $immediatelyInvokedCallableParameters
	 * @param array<string, Type> $phpDocClosureThisTypeParameters
	 * @param array<string, bool> $pureUnlessCallableIsImpureParameters
	 * @param array<string, bool> $pureUnlessParameterPassedParameters
	 */
	public function enterFunction(
		Node\Stmt\Function_ $function,
		TemplateTypeMap $templateTypeMap,
		array $phpDocParameterTypes,
		?Type $phpDocReturnType,
		?Type $throwType,
		?string $deprecatedDescription,
		bool $isDeprecated,
		bool $isInternal,
		?bool $isPure = null,
		bool $acceptsNamedArguments = true,
		?Assertions $asserts = null,
		?string $phpDocComment = null,
		array $parameterOutTypes = [],
		array $immediatelyInvokedCallableParameters = [],
		array $phpDocClosureThisTypeParameters = [],
		array $pureUnlessCallableIsImpureParameters = [],
		array $pureUnlessParameterPassedParameters = [],
	): self
	{
		return $this->enterFunctionLike(
			new PhpFunctionFromParserNodeReflection(
				$function,
				$this->getFile(),
				$templateTypeMap,
				$this->getRealParameterTypes($function),
				array_map(static fn (Type $type): Type => TemplateTypeHelper::toArgument($type), $phpDocParameterTypes),
				$this->getRealParameterDefaultValues($function),
				$this->getParameterAttributes($function),
				$this->getFunctionType($function->returnType, $function->returnType === null, false),
				$phpDocReturnType !== null ? TemplateTypeHelper::toArgument($phpDocReturnType) : null,
				$throwType,
				$deprecatedDescription,
				$isDeprecated,
				$isInternal,
				$isPure,
				$acceptsNamedArguments,
				$asserts ?? Assertions::createEmpty(),
				$phpDocComment,
				array_map(static fn (Type $type): Type => TemplateTypeHelper::toArgument($type), $parameterOutTypes),
				$immediatelyInvokedCallableParameters,
				$phpDocClosureThisTypeParameters,
				$this->services->attributeReflectionFactory->fromAttrGroups($function->attrGroups, InitializerExprContext::fromStubParameter(null, $this->getFile(), $function)),
				$pureUnlessCallableIsImpureParameters,
				$pureUnlessParameterPassedParameters,
			),
			false,
		);
	}

	/**
	 * The ConditionalTypeForParameters in the type, without descending into them. One
	 * conditioned on a parameter of a callable it is in, like `Closure(int $a): ($a is int ? int : string)`,
	 * is the callable's own.
	 *
	 * @param list<string> $callableParameterNames
	 * @return list<ConditionalTypeForParameter>
	 */
	private static function findConditionalParameterTypes(Type $type, array $callableParameterNames): array
	{
		$conditionalParameterTypes = [];
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$conditionalParameterTypes, $callableParameterNames): Type {
			if ($type instanceof ConditionalTypeForParameter) {
				if (!in_array($type->getParameterName(), $callableParameterNames, true)) {
					$conditionalParameterTypes[] = $type;
				}

				return $type;
			}

			if ($type instanceof CallableType || $type instanceof ClosureType) {
				$innerCallableParameterNames = $callableParameterNames;
				foreach ($type->getParameters() as $callableParameter) {
					$innerCallableParameterNames[] = '$' . $callableParameter->getName();
				}
				$type->traverse(static function (Type $innerType) use (&$conditionalParameterTypes, $innerCallableParameterNames): Type {
					$conditionalParameterTypes = array_merge($conditionalParameterTypes, self::findConditionalParameterTypes($innerType, $innerCallableParameterNames));

					return $innerType;
				});

				return $type;
			}

			return $traverse($type);
		});

		return $conditionalParameterTypes;
	}

	private function enterFunctionLike(
		PhpFunctionFromParserNodeReflection $functionReflection,
		bool $preserveConstructorScope,
	): self
	{
		$parametersByName = [];

		$functionParameters = $functionReflection->getParameters();
		foreach ($functionParameters as $parameter) {
			$parametersByName[$parameter->getName()] = $parameter;
		}

		$expressionTypes = [];
		$nativeExpressionTypes = [];
		$conditionalTypes = [];

		if ($preserveConstructorScope) {
			$expressionTypes = $this->expressionTypes;
			$nativeExpressionTypes = $this->nativeExpressionTypes;
		}

		foreach ($functionParameters as $parameter) {
			$parameterType = $parameter->getType();

			// the type itself, or the ones nested in it, like `($a is int ? int : string)|null`
			// or `Closure(): ($a is int ? int : string)`
			$conditionalParameterTypes = $parameterType->hasTemplateOrLateResolvableType()
				? self::findConditionalParameterTypes($parameterType, [])
				: [];

			$targetParameterTypes = [];
			foreach ($conditionalParameterTypes as $conditionalParameterType) {
				$targetParameterName = substr($conditionalParameterType->getParameterName(), 1);
				if (!array_key_exists($targetParameterName, $parametersByName)) {
					continue;
				}

				// the target parameter's own conditional type is resolved, so a condition
				// on it matches its narrowed type and the conditions chain:
				// `$a` narrows `($a is int ? int : string) $b`, which narrows `($b is int ? … : …) $c`
				$targetParameterType = TypeUtils::resolveLateResolvableTypes($parametersByName[$targetParameterName]->getType());
				$targetParameterTypes[$conditionalParameterType->getParameterName()] = $targetParameterType;
				$subjectTypes = [
					TypeCombinator::intersect($targetParameterType, $conditionalParameterType->getTarget()),
					TypeCombinator::remove($targetParameterType, $conditionalParameterType->getTarget()),
				];
				foreach ($subjectTypes as $i => $subjectType) {
					if ($parameterType === $conditionalParameterType) {
						$isIf = ($i === 0) !== $conditionalParameterType->isNegated();
						$narrowedType = $isIf ? $conditionalParameterType->getIf() : $conditionalParameterType->getElse();
					} else {
						$narrowedType = TypeUtils::resolveLateResolvableTypes(ConditionalTypeForParameter::resolveInType(
							$parameterType,
							static fn (string $parameterName): ?Type => $parameterName === $conditionalParameterType->getParameterName() ? $subjectType : null,
						));
					}

					$holder = new ConditionalExpressionHolder([
						$conditionalParameterType->getParameterName() => ExpressionTypeHolder::createYes(new Variable($targetParameterName), $subjectType),
					], ExpressionTypeHolder::createYes(new Variable($parameter->getName()), $narrowedType));
					$conditionalTypes['$' . $parameter->getName()][$holder->getKey()] = $holder;
				}
			}

			if ($conditionalParameterTypes !== []) {
				// the holders above narrow it, so the type itself is the union of the branches;
				// narrowing an unresolved conditional type, like `is_int($b)`, would intersect
				// it into `($a is int ? int : string)&int` that matches no condition on `$b`.
				// One nested in a callable is left for the callable's own arguments,
				// so it is resolved against the type of the parameter it is conditioned on
				$parameterType = TypeUtils::resolveLateResolvableTypes(ConditionalTypeForParameter::resolveInType(
					TypeUtils::resolveLateResolvableTypes($parameterType),
					static fn (string $parameterName): ?Type => $targetParameterTypes[$parameterName] ?? null,
				));
			}

			$paramExprString = '$' . $parameter->getName();
			if ($parameter->isVariadic()) {
				if (!$this->getPhpVersion()->supportsNamedArguments()->no() && $functionReflection->acceptsNamedArguments()->yes()) {
					$parameterType = new ArrayType(new UnionType([IntegerRangeType::createAllGreaterThanOrEqualTo(0), new StringType()]), $parameterType);
				} else {
					$parameterType = new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $parameterType), new AccessoryArrayListType()]);
				}
			}
			$parameterNode = new Variable($parameter->getName());
			$expressionTypes[$paramExprString] = ExpressionTypeHolder::createYes($parameterNode, $parameterType);

			$parameterOriginalValueExpr = new ParameterVariableOriginalValueExpr($parameter->getName());
			$parameterOriginalValueExprString = $this->getNodeKey($parameterOriginalValueExpr);
			$expressionTypes[$parameterOriginalValueExprString] = ExpressionTypeHolder::createYes($parameterOriginalValueExpr, $parameterType);

			$nativeParameterType = $parameter->getNativeType();
			if ($parameter->isVariadic()) {
				if (!$this->getPhpVersion()->supportsNamedArguments()->no() && $functionReflection->acceptsNamedArguments()->yes()) {
					$nativeParameterType = new ArrayType(new UnionType([IntegerRangeType::createAllGreaterThanOrEqualTo(0), new StringType()]), $nativeParameterType);
				} else {
					$nativeParameterType = new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $nativeParameterType), new AccessoryArrayListType()]);
				}
			}
			$nativeExpressionTypes[$paramExprString] = ExpressionTypeHolder::createYes($parameterNode, $nativeParameterType);
			$nativeExpressionTypes[$parameterOriginalValueExprString] = ExpressionTypeHolder::createYes($parameterOriginalValueExpr, $nativeParameterType);
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$functionReflection,
			$this->getNamespace(),
			array_merge($this->getConstantTypes(), $expressionTypes),
			array_merge($this->getNativeConstantTypes(), $nativeExpressionTypes),
			$conditionalTypes,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	/** @api */
	public function enterNamespace(string $namespaceName): self
	{
		return $this->scopeFactory->create(
			$this->context->beginFile(),
			$this->isDeclareStrictTypes(),
			null,
			$namespaceName,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	/**
	 * @param list<non-empty-string> $scopeClasses
	 */
	public function enterClosureBind(?Type $thisType, ?Type $nativeThisType, array $scopeClasses): self
	{
		$expressionTypes = $this->expressionTypes;
		if ($thisType !== null) {
			$expressionTypes['$this'] = ExpressionTypeHolder::createYes(new Variable('this'), $thisType);
		} else {
			unset($expressionTypes['$this']);
		}

		$nativeExpressionTypes = $this->nativeExpressionTypes;
		if ($nativeThisType !== null) {
			$nativeExpressionTypes['$this'] = ExpressionTypeHolder::createYes(new Variable('this'), $nativeThisType);
		} else {
			unset($nativeExpressionTypes['$this']);
		}

		if ($scopeClasses === ['static'] && $this->isInClass()) {
			$scopeClasses = [$this->getClassReflection()->getName()];
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$scopeClasses,
			$this->anonymousFunctionReflection,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	public function restoreOriginalScopeAfterClosureBind(self $originalScope): self
	{
		$expressionTypes = $this->expressionTypes;
		if (isset($originalScope->expressionTypes['$this'])) {
			$expressionTypes['$this'] = $originalScope->expressionTypes['$this'];
		} else {
			unset($expressionTypes['$this']);
		}

		$nativeExpressionTypes = $this->nativeExpressionTypes;
		if (isset($originalScope->nativeExpressionTypes['$this'])) {
			$nativeExpressionTypes['$this'] = $originalScope->nativeExpressionTypes['$this'];
		} else {
			unset($nativeExpressionTypes['$this']);
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$originalScope->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	public function restoreThis(self $restoreThisScope): self
	{
		$expressionTypes = $this->expressionTypes;
		$nativeExpressionTypes = $this->nativeExpressionTypes;

		if ($restoreThisScope->isInClass()) {
			foreach ($restoreThisScope->expressionTypes as $exprString => $expressionTypeHolder) {
				if (!str_starts_with($exprString, '$this')) {
					continue;
				}

				$expressionTypes[$exprString] = $expressionTypeHolder;
			}

			foreach ($restoreThisScope->nativeExpressionTypes as $exprString => $expressionTypeHolder) {
				if (!str_starts_with($exprString, '$this')) {
					continue;
				}

				$nativeExpressionTypes[$exprString] = $expressionTypeHolder;
			}
		} else {
			unset($expressionTypes['$this']);
			unset($nativeExpressionTypes['$this']);
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$restoreThisScope->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			[],
			[],
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	public function enterClosureCall(Type $thisType, Type $nativeThisType): self
	{
		$expressionTypes = $this->expressionTypes;
		$expressionTypes['$this'] = ExpressionTypeHolder::createYes(new Variable('this'), $thisType);

		$nativeExpressionTypes = $this->nativeExpressionTypes;
		$nativeExpressionTypes['$this'] = ExpressionTypeHolder::createYes(new Variable('this'), $nativeThisType);

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$thisType->getObjectClassNames(),
			$this->anonymousFunctionReflection,
			templateArgumentFrame: $this->templateArgumentFrame,
			templateArgumentConstraints: $this->templateArgumentConstraints,
		);
	}

	/** @api */
	public function isInClosureBind(): bool
	{
		return $this->inClosureBindScopeClasses !== [];
	}

	/**
	 * @param list<non-empty-string> $scopeClasses
	 */
	public function withClosureBindScopeClasses(array $scopeClasses): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$scopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * @api
	 * @param ParameterReflection[]|null $callableParameters
	 * @param ParameterReflection[]|null $nativeCallableParameters
	 */
	public function enterAnonymousFunction(
		Expr\Closure $closure,
		?array $callableParameters,
		?array $nativeCallableParameters = null,
	): self
	{
		$anonymousFunctionReflection = $this->services->container->getByType(ClosureTypeResolver::class)->getShallowClosureType($this, $closure, $this->getCurrentExpressionResultStorage());

		$scope = $this->enterAnonymousFunctionWithoutReflection($closure, $callableParameters, $nativeCallableParameters);

		return $this->scopeFactory->create(
			$scope->context,
			$scope->isDeclareStrictTypes(),
			$scope->getFunction(),
			$scope->getNamespace(),
			$scope->expressionTypes,
			$scope->nativeExpressionTypes,
			$scope->conditionalExpressions,
			$scope->inClosureBindScopeClasses,
			$anonymousFunctionReflection,
			true,
			[],
			[],
			$this->inFunctionCallsStack,
			false,
			$this,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * @param ParameterReflection[]|null $callableParameters
	 * @param ParameterReflection[]|null $nativeCallableParameters
	 */
	public function enterAnonymousFunctionWithoutReflection(
		Expr\Closure $closure,
		?array $callableParameters,
		?array $nativeCallableParameters,
	): self
	{
		$expressionTypes = [];
		$nativeTypes = [];
		foreach ($closure->params as $i => $parameter) {
			if (!$parameter->var instanceof Variable || !is_string($parameter->var->name)) {
				throw new ShouldNotHappenException();
			}
			$paramExprString = sprintf('$%s', $parameter->var->name);
			$isNullable = $this->isParameterValueNullable($parameter);
			$nativeParameterType = $parameterType = $this->getFunctionType($parameter->type, $isNullable, $parameter->variadic);
			if ($callableParameters !== null) {
				$parameterType = self::intersectButNotNever($parameterType, $this->getCallableParameterType($parameter, $callableParameters, $i));
			}
			if ($nativeCallableParameters !== null) {
				$nativeParameterType = self::intersectButNotNever($nativeParameterType, $this->getCallableParameterType($parameter, $nativeCallableParameters, $i));
			}
			$expressionTypes[$paramExprString] = ExpressionTypeHolder::createYes($parameter->var, $parameterType);
			$nativeTypes[$paramExprString] = ExpressionTypeHolder::createYes($parameter->var, $nativeParameterType);
		}

		$nonRefVariableNames = [];
		$useVariableNames = [];
		foreach ($closure->uses as $use) {
			if (!is_string($use->var->name)) {
				throw new ShouldNotHappenException();
			}
			$variableName = $use->var->name;
			$paramExprString = '$' . $use->var->name;
			$useVariableNames[$paramExprString] = true;
			if ($use->byRef) {
				$holder = ExpressionTypeHolder::createYes($use->var, new MixedType());
				$expressionTypes[$paramExprString] = $holder;
				$nativeTypes[$paramExprString] = $holder;
				continue;
			}
			$nonRefVariableNames[$variableName] = true;
			if ($this->hasVariableType($variableName)->no()) {
				$variableType = new ErrorType();
				$variableNativeType = new ErrorType();
			} else {
				$variableType = $this->getVariableType($variableName);
				// a plain variable read is scope state - never priced via the
				// node, which may not have been processed yet
				$nativeScope = $this->doNotTreatPhpDocTypesAsCertain();
				$variableNativeType = $nativeScope->hasVariableType($variableName)->no() ? new ErrorType() : $nativeScope->getVariableType($variableName);
			}
			$expressionTypes[$paramExprString] = ExpressionTypeHolder::createYes($use->var, $variableType);
			$nativeTypes[$paramExprString] = ExpressionTypeHolder::createYes($use->var, $variableNativeType);
		}

		$nonStaticExpressions = $this->invalidateStaticExpressions($this->expressionTypes);
		foreach ($nonStaticExpressions as $exprString => $typeHolder) {
			$expr = $typeHolder->getExpr();

			// variables used by value are copies, without the references between the originals
			if ($expr instanceof Variable || $expr instanceof IntertwinedVariableByReferenceWithExpr) {
				continue;
			}

			$variables = (new NodeFinder())->findInstanceOf([$expr], Variable::class);
			if ($variables === [] && !$this->expressionTypeIsUnchangeable($typeHolder)) {
				continue;
			}

			foreach ($variables as $variable) {
				if (!is_string($variable->name)) {
					continue 2;
				}
				if (!array_key_exists($variable->name, $nonRefVariableNames)) {
					continue 2;
				}
			}

			$expressionTypes[$exprString] = $typeHolder;
		}

		if ($this->hasVariableType('this')->yes() && !$closure->static) {
			$node = new Variable('this');
			$expressionTypes['$this'] = ExpressionTypeHolder::createYes($node, $this->getType($node));
			$nativeTypes['$this'] = ExpressionTypeHolder::createYes($node, $this->getNativeType($node));

			foreach ($nonStaticExpressions as $exprString => $typeHolder) {
				$expr = $typeHolder->getExpr();

				if (!$expr instanceof PropertyFetch) {
					continue;
				}

				// properties of $this, readonly or not; ClosureProcessor forgets
				// the mutable ones when the closure may run later
				$fetchedOn = $expr;
				while ($fetchedOn instanceof PropertyFetch && $fetchedOn->name instanceof Node\Identifier) {
					$fetchedOn = $fetchedOn->var;
				}
				if (!$fetchedOn instanceof Variable || $fetchedOn->name !== 'this') {
					continue;
				}

				$expressionTypes[$exprString] = $typeHolder;
			}
		}

		$filteredConditionalExpressions = [];
		foreach ($this->conditionalExpressions as $conditionalExprString => $holders) {
			if (!array_key_exists($conditionalExprString, $useVariableNames)) {
				continue;
			}
			$filteredHolders = [];
			foreach ($holders as $key => $holder) {
				foreach (array_keys($holder->getConditionExpressionTypeHolders()) as $holderExprString) {
					if (!array_key_exists($holderExprString, $useVariableNames)) {
						continue 2;
					}
				}
				$filteredHolders[$key] = $holder;
			}
			if ($filteredHolders === []) {
				continue;
			}

			$filteredConditionalExpressions[$conditionalExprString] = $filteredHolders;
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			array_merge($this->getConstantTypes(), $expressionTypes),
			array_merge($this->getNativeConstantTypes(), $nativeTypes),
			$filteredConditionalExpressions,
			$this->inClosureBindScopeClasses,
			new ClosureType(),
			true,
			[],
			[],
			[],
			false,
			$this,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * Forgets what is known about properties that can be reassigned (not
	 * readonly), and the conditional narrowings involving them - see
	 * ClosureProcessor::enterWhereInvoked().
	 */
	public function forgetMutablePropertyFetches(): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->invalidateMutablePropertyFetches($this->expressionTypes),
			$this->invalidateMutablePropertyFetches($this->nativeExpressionTypes),
			$this->invalidateMutablePropertyFetchConditionalExpressions($this->conditionalExpressions),
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	private function containsMutablePropertyFetch(Expr $expr): bool
	{
		return (new NodeFinder())->findFirst(
			[$expr],
			fn (Node $node): bool => $node instanceof Expr\NullsafePropertyFetch
				|| ($node instanceof PropertyFetch && !$this->isReadonlyPropertyFetch($node, false)),
		) !== null;
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function invalidateMutablePropertyFetches(array $expressionTypes): array
	{
		$filteredExpressionTypes = [];
		foreach ($expressionTypes as $exprString => $expressionType) {
			$expr = $expressionType->getExpr();
			if (!$expr instanceof Variable && $this->containsMutablePropertyFetch($expr)) {
				continue;
			}
			$filteredExpressionTypes[$exprString] = $expressionType;
		}
		return $filteredExpressionTypes;
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function invalidateMutablePropertyFetchConditionalExpressions(array $conditionalExpressions): array
	{
		$filteredConditionalExpressions = [];
		foreach ($conditionalExpressions as $exprString => $holders) {
			$filteredHolders = [];
			foreach ($holders as $key => $holder) {
				if ($this->containsMutablePropertyFetch($holder->getTypeHolder()->getExpr())) {
					continue;
				}
				foreach ($holder->getConditionExpressionTypeHolders() as $conditionTypeHolder) {
					if ($this->containsMutablePropertyFetch($conditionTypeHolder->getExpr())) {
						continue 2;
					}
				}
				$filteredHolders[$key] = $holder;
			}
			if ($filteredHolders === []) {
				continue;
			}
			$filteredConditionalExpressions[$exprString] = $filteredHolders;
		}
		return $filteredConditionalExpressions;
	}

	private function expressionTypeIsUnchangeable(ExpressionTypeHolder $typeHolder): bool
	{
		$expr = $typeHolder->getExpr();
		$type = $typeHolder->getType();

		return $expr instanceof FuncCall
			&& !$expr->isPartialFunctionApplication()
			&& $expr->name instanceof FullyQualified
			&& in_array(
				$expr->name->toLowerString(),
				[
					'class_exists',
					'interface_exists',
					'trait_exists',
					'enum_exists',
					'function_exists',
				],
				true,
			)
			&& isset($expr->getArgs()[0])
			&& count($this->getScopeStateType($expr->getArgs()[0]->value)->getConstantStrings()) === 1
			&& $type->isTrue()->yes();
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function invalidateStaticExpressions(array $expressionTypes): array
	{
		$filteredExpressionTypes = [];
		$nodeFinder = new NodeFinder();
		foreach ($expressionTypes as $exprString => $expressionType) {
			$staticExpression = $nodeFinder->findFirst(
				[$expressionType->getExpr()],
				static fn ($node) => $node instanceof Expr\StaticCall || $node instanceof Expr\StaticPropertyFetch,
			);
			if ($staticExpression !== null) {
				continue;
			}
			$filteredExpressionTypes[$exprString] = $expressionType;
		}
		return $filteredExpressionTypes;
	}

	/**
	 * @api
	 * @param ParameterReflection[]|null $callableParameters
	 * @param ParameterReflection[]|null $nativeCallableParameters
	 */
	public function enterArrowFunction(Expr\ArrowFunction $arrowFunction, ?array $callableParameters, ?array $nativeCallableParameters = null): self
	{
		$anonymousFunctionReflection = $this->services->container->getByType(ClosureTypeResolver::class)->getShallowClosureType($this, $arrowFunction, $this->getCurrentExpressionResultStorage());

		$scope = $this->enterArrowFunctionWithoutReflection($arrowFunction, $callableParameters, $nativeCallableParameters);

		return $this->scopeFactory->create(
			$scope->context,
			$scope->isDeclareStrictTypes(),
			$scope->getFunction(),
			$scope->getNamespace(),
			$scope->expressionTypes,
			$scope->nativeExpressionTypes,
			$scope->conditionalExpressions,
			$scope->inClosureBindScopeClasses,
			$anonymousFunctionReflection,
			true,
			[],
			[],
			$this->inFunctionCallsStack,
			$scope->afterExtractCall,
			$scope->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * @param ParameterReflection[]|null $callableParameters
	 * @param ParameterReflection[]|null $nativeCallableParameters
	 */
	public function enterArrowFunctionWithoutReflection(Expr\ArrowFunction $arrowFunction, ?array $callableParameters, ?array $nativeCallableParameters): self
	{
		$arrowFunctionScope = $this->withoutVariableReferences();
		foreach ($arrowFunction->params as $i => $parameter) {
			$isNullable = $this->isParameterValueNullable($parameter);
			$nativeParameterType = $parameterType = $this->getFunctionType($parameter->type, $isNullable, $parameter->variadic);
			if ($callableParameters !== null) {
				$parameterType = self::intersectButNotNever($parameterType, $this->getCallableParameterType($parameter, $callableParameters, $i));
			}
			if ($nativeCallableParameters !== null) {
				$nativeParameterType = self::intersectButNotNever($nativeParameterType, $this->getCallableParameterType($parameter, $nativeCallableParameters, $i));
			}

			if (!$parameter->var instanceof Variable || !is_string($parameter->var->name)) {
				throw new ShouldNotHappenException();
			}
			$arrowFunctionScope = $arrowFunctionScope->assignVariable($parameter->var->name, $parameterType, $nativeParameterType, TrinaryLogic::createYes());
		}

		if ($arrowFunction->static) {
			$arrowFunctionScope = $arrowFunctionScope->invalidateExpression(new Variable('this'));
		}

		return $this->scopeFactory->create(
			$arrowFunctionScope->context,
			$this->isDeclareStrictTypes(),
			$arrowFunctionScope->getFunction(),
			$arrowFunctionScope->getNamespace(),
			$this->invalidateStaticExpressions($arrowFunctionScope->expressionTypes),
			$arrowFunctionScope->nativeExpressionTypes,
			$arrowFunctionScope->conditionalExpressions,
			$arrowFunctionScope->inClosureBindScopeClasses,
			new ClosureType(),
			true,
			[],
			[],
			[],
			$arrowFunctionScope->afterExtractCall,
			$arrowFunctionScope->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	public function isParameterValueNullable(Node\Param $parameter): bool
	{
		if ($parameter->default instanceof ConstFetch) {
			return strtolower((string) $parameter->default->name) === 'null';
		}

		return false;
	}

	/**
	 * @api
	 * @param Node\Name|Node\Identifier|Node\ComplexType|null $type
	 */
	public function getFunctionType($type, bool $isNullable, bool $isVariadic): Type
	{
		if ($isVariadic) {
			if (!$this->getPhpVersion()->supportsNamedArguments()->no()) {
				return new ArrayType(new UnionType([IntegerRangeType::createAllGreaterThanOrEqualTo(0), new StringType()]), $this->getFunctionType(
					$type,
					$isNullable,
					false,
				));
			}

			return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $this->getFunctionType(
				$type,
				$isNullable,
				false,
			)), new AccessoryArrayListType()]);
		}
		if (
			$type instanceof Name
			&& $this->inClosureBindScopeClasses !== []
			&& $this->inClosureBindScopeClasses !== ['static']
			&& in_array($type->toLowerString(), ['static', 'self', 'parent'], true)
			&& $this->services->reflectionProvider->hasClass($this->inClosureBindScopeClasses[0])
		) {
			return $this->services->initializerExprTypeResolver->getFunctionType(
				$type,
				$isNullable,
				false,
				InitializerExprContext::fromClassReflection(
					$this->services->reflectionProvider->getClass($this->inClosureBindScopeClasses[0]),
				),
			);
		}

		return $this->services->initializerExprTypeResolver->getFunctionType($type, $isNullable, false, InitializerExprContext::fromScope($this));
	}

	/**
	 * @param ParameterReflection[] $callableParameters
	 */
	private function getCallableParameterType(Node\Param $parameter, array $callableParameters, int $index): Type
	{
		if ($parameter->variadic) {
			return $this->buildVariadicArrayTypeFromCallableParameters($callableParameters, $index);
		}

		if (isset($callableParameters[$index])) {
			return $callableParameters[$index]->getType();
		}

		if (count($callableParameters) === 0) {
			return new MixedType();
		}

		$lastParameter = array_last($callableParameters);
		if ($lastParameter->isVariadic()) {
			return $lastParameter->getType();
		}

		return new MixedType();
	}

	/**
	 * @param array<ParameterReflection> $callableParameters
	 */
	private function buildVariadicArrayTypeFromCallableParameters(array $callableParameters, int $startIndex): Type
	{
		$elementTypes = [];
		$callableParametersCount = count($callableParameters);
		for ($j = $startIndex; $j < $callableParametersCount; $j++) {
			$elementTypes[] = $callableParameters[$j]->getType();
			if ($callableParameters[$j]->isVariadic()) {
				break;
			}
		}

		if ($elementTypes === [] && $callableParametersCount > 0) {
			$lastParameter = array_last($callableParameters);
			if ($lastParameter->isVariadic()) {
				$elementTypes[] = $lastParameter->getType();
			}
		}

		if ($elementTypes === []) {
			return new MixedType();
		}

		$elementType = TypeCombinator::union(...$elementTypes);

		if (!$this->getPhpVersion()->supportsNamedArguments()->no()) {
			return new ArrayType(new UnionType([IntegerRangeType::createAllGreaterThanOrEqualTo(0), new StringType()]), $elementType);
		}

		return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $elementType), new AccessoryArrayListType()]);
	}

	public static function intersectButNotNever(Type $nativeType, Type $inferredType): Type
	{
		$isSuperType = $nativeType->isSuperTypeOf($inferredType);
		if ($isSuperType->no()) {
			return $nativeType;
		}

		// the inferred type is kept also when it holds the native type, as Foo<*>
		// holds the raw Foo, because it says more - unless the two merge into one
		// type, as an explicit mixed wins over an implicit one
		$result = $isSuperType->yes()
			? $inferredType->tryIntersect($nativeType) ?? $nativeType->tryIntersect($inferredType) ?? $inferredType
			: TypeCombinator::intersect($nativeType, $inferredType);
		if ($result instanceof NeverType) {
			// the inferred type says no value is ever produced - the native
			// type's nullability must not resurrect one
			return $result;
		}

		if (TypeCombinator::containsNull($nativeType)) {
			return TypeCombinator::addNull($result);
		}

		return $result;
	}

	public function enterMatch(Expr\Match_ $expr, Type $condType, Type $condNativeType): self
	{
		if ($expr->cond instanceof Variable) {
			return $this;
		}
		if ($expr->cond instanceof AlwaysRememberedExpr) {
			$cond = $expr->cond->expr;
		} else {
			$cond = $expr->cond;
		}
		if ($cond instanceof Scalar) {
			return $this;
		}

		$type = $condType;
		$nativeType = $condNativeType;
		$condExpr = new AlwaysRememberedExpr($cond, $type, $nativeType);
		$expr->cond = $condExpr;

		return $this->assignExpression($condExpr, $type, $nativeType);
	}

	public function enterForeach(self $originalScope, Expr $iteratee, Type $iterateeType, Type $nativeIterateeType, string $valueName, ?string $keyName, bool $valueByRef): self
	{
		$valueType = $originalScope->getIterableValueType($iterateeType);
		$nativeValueType = $originalScope->getIterableValueType($nativeIterateeType);
		$scope = $this->assignVariable(
			$valueName,
			$valueType,
			$nativeValueType,
			TrinaryLogic::createYes(),
		);
		if ($valueByRef && $iterateeType->isArray()->yes() && $iterateeType->isConstantArray()->no()) {
			// the write-through rebuilds the iteratee AT FOREACH ENTRY with the
			// value variable's latest type - captured here, not read live: a
			// live read would union the transient mid-iteration value states
			// into the array (the loop convergence owns cross-iteration merging)
			$scope = $scope->assignExpression(
				new IntertwinedVariableByReferenceWithExpr($valueName, $iteratee, new SetExistingOffsetValueTypeExpr(
					new NativeTypeExpr($iterateeType, $nativeIterateeType),
					new NativeTypeExpr(
						$originalScope->getIterableKeyType($iterateeType),
						$originalScope->getIterableKeyType($nativeIterateeType),
					),
					new Variable($valueName),
				)),
				$valueType,
				$nativeValueType,
			);
		}
		if ($keyName !== null) {
			$scope = $scope->enterForeachKey($originalScope, $iteratee, $iterateeType, $nativeIterateeType, $keyName);

			if ($valueByRef && $iterateeType->isArray()->yes() && $iterateeType->isConstantArray()->no()) {
				$scope = $scope->assignExpression(
					new IntertwinedVariableByReferenceWithExpr($valueName, new Expr\ArrayDimFetch($iteratee, new Variable($keyName)), new Variable($valueName)),
					$valueType,
					$nativeValueType,
				);
			}
		}

		return $scope;
	}

	public function enterForeachKey(self $originalScope, Expr $iteratee, Type $iterateeType, Type $nativeIterateeType, string $keyName): self
	{
		$keyType = $originalScope->getIterableKeyType($iterateeType);
		$nativeKeyType = $originalScope->getIterableKeyType($nativeIterateeType);

		$scope = $this->assignVariable(
			$keyName,
			$keyType,
			$nativeKeyType,
			TrinaryLogic::createYes(),
		);

		if ($iterateeType->isArray()->yes()) {
			$scope = $scope->assignExpression(
				new Expr\ArrayDimFetch($iteratee, new Variable($keyName)),
				$originalScope->getIterableValueType($iterateeType),
				$originalScope->getIterableValueType($nativeIterateeType),
			);
		}

		return $scope;
	}

	public function enterCatchType(Type $catchType, ?string $variableName): self
	{
		if ($variableName === null) {
			return $this;
		}

		return $this->assignVariable(
			$variableName,
			TypeCombinator::intersect($catchType, new ObjectType(Throwable::class)),
			TypeCombinator::intersect($catchType, new ObjectType(Throwable::class)),
			TrinaryLogic::createYes(),
		);
	}

	public function enterExpressionAssign(Expr $expr, bool $isPlainWrite = true): self
	{
		$exprString = $this->getNodeKey($expr);
		$currentlyAssignedExpressions = $this->currentlyAssignedExpressions;
		$currentlyAssignedExpressions[$exprString] = $isPlainWrite;

		$scope = $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
		$scope->resolvedTypes = $this->resolvedTypes;

		return $scope;
	}

	public function exitExpressionAssign(Expr $expr): self
	{
		$exprString = $this->getNodeKey($expr);
		$currentlyAssignedExpressions = $this->currentlyAssignedExpressions;
		unset($currentlyAssignedExpressions[$exprString]);

		$scope = $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
		$scope->resolvedTypes = $this->resolvedTypes;

		return $scope;
	}

	/** @api */
	public function isInExpressionAssign(Expr $expr): bool
	{
		if (count($this->currentlyAssignedExpressions) === 0) {
			return false;
		}

		$exprString = $this->getNodeKey($expr);
		return array_key_exists($exprString, $this->currentlyAssignedExpressions);
	}

	/**
	 * Whether the expression is a plain write target of an assignment, as opposed to being
	 * read-modified in place (e.g. the base of `$prop[] = ...`). Used to decide whether a
	 * property fetch resolves to its writable or readable type.
	 */
	public function isInWriteExpressionAssign(Expr $expr): bool
	{
		if (count($this->currentlyAssignedExpressions) === 0) {
			return false;
		}

		$exprString = $this->getNodeKey($expr);
		return ($this->currentlyAssignedExpressions[$exprString] ?? false) === true;
	}

	public function setAllowedUndefinedExpression(Expr $expr): self
	{
		if ($expr instanceof Expr\StaticPropertyFetch) {
			return $this;
		}

		$exprString = $this->getNodeKey($expr);
		$currentlyAllowedUndefinedExpressions = $this->currentlyAllowedUndefinedExpressions;
		$currentlyAllowedUndefinedExpressions[$exprString] = true;

		$scope = $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$currentlyAllowedUndefinedExpressions,
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
		$scope->resolvedTypes = $this->resolvedTypes;

		return $scope;
	}

	public function unsetAllowedUndefinedExpression(Expr $expr): self
	{
		$exprString = $this->getNodeKey($expr);
		$currentlyAllowedUndefinedExpressions = $this->currentlyAllowedUndefinedExpressions;
		unset($currentlyAllowedUndefinedExpressions[$exprString]);

		$scope = $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->isInFirstLevelStatement(),
			$this->currentlyAssignedExpressions,
			$currentlyAllowedUndefinedExpressions,
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
		$scope->resolvedTypes = $this->resolvedTypes;

		return $scope;
	}

	/** @api */
	public function isUndefinedExpressionAllowed(Expr $expr): bool
	{
		if (count($this->currentlyAllowedUndefinedExpressions) === 0) {
			return false;
		}
		$exprString = $this->getNodeKey($expr);
		return array_key_exists($exprString, $this->currentlyAllowedUndefinedExpressions);
	}

	/**
	 * Ends the reference the expression is part of, because unset(), `=&`, global,
	 * static or a by-reference foreach binds it to something else. The other
	 * members of the reference stay connected to each other.
	 */
	public function breakReference(Expr $expr): self
	{
		$scope = $this->invalidateExpression(new ForeachValueByRefExpr($expr));
		if ($expr instanceof Variable && is_string($expr->name)) {
			$scope = $scope->invalidateExpression(new ClosureByRefUseExpr($expr->name));
		}

		$exprString = $this->getNodeKey($expr);
		$brokenReferences = [];
		$incoming = [];
		$outgoing = [];
		foreach ($scope->expressionTypes as $referenceString => $holder) {
			$reference = $holder->getExpr();
			if (!$reference instanceof IntertwinedVariableByReferenceWithExpr) {
				continue;
			}

			$source = $reference->getAssignedExpr();
			$writesFrom = $this->isExpressionOrItsOffset($source instanceof SetExistingOffsetValueTypeExpr ? $source->getValue() : $source, $exprString);
			$writesTo = $this->isExpressionOrItsOffset($reference->getExpr(), $exprString);
			if (!$writesFrom && !$writesTo) {
				continue;
			}

			$brokenReferences[] = $referenceString;
			if (!$writesFrom && $this->getNodeKey($reference->getExpr()) === $exprString) {
				$incoming[] = [$reference, $holder->getCertainty()];
			} elseif (!$writesTo && $this->getNodeKey($source) === $exprString) {
				$outgoing[] = [$reference->getExpr(), $holder];
			}
		}
		if ($brokenReferences === []) {
			return $scope;
		}

		$brokenScope = $scope;
		$scope = $scope->openSpecificationScope();
		foreach ($brokenReferences as $referenceString) {
			unset($scope->expressionTypes[$referenceString], $scope->nativeExpressionTypes[$referenceString]);
		}

		foreach ($incoming as [$reference, $certainty]) {
			foreach ($outgoing as [$writtenExpr, $holder]) {
				if ($writtenExpr instanceof Variable && $writtenExpr->name === $reference->getVariableName()) {
					continue;
				}
				$scope->specifyExpressionTypeInPlace(
					new IntertwinedVariableByReferenceWithExpr($reference->getVariableName(), $writtenExpr, $reference->getAssignedExpr()),
					$holder->getType(),
					$brokenScope->nativeExpressionTypes[$this->getNodeKey($holder->getExpr())]->getType(),
					$certainty->and($holder->getCertainty()),
				);
			}
		}

		return $scope;
	}

	/**
	 * An arrow function gets a copy of every variable, without the references
	 * between the originals.
	 */
	private function withoutVariableReferences(): self
	{
		$scope = null;
		foreach ($this->expressionTypes as $exprString => $holder) {
			$expr = $holder->getExpr();
			if (
				!$expr instanceof IntertwinedVariableByReferenceWithExpr
				&& !$expr instanceof ClosureByRefUseExpr
				&& !($expr instanceof ForeachValueByRefExpr && $expr->getExpr() instanceof Variable)
			) {
				continue;
			}

			$scope ??= $this->openSpecificationScope();
			unset($scope->expressionTypes[$exprString], $scope->nativeExpressionTypes[$exprString]);
		}

		return $scope ?? $this;
	}

	private function isExpressionOrItsOffset(Expr $expr, string $exprString): bool
	{
		while ($this->getNodeKey($expr) !== $exprString) {
			if (!$expr instanceof Expr\ArrayDimFetch) {
				return false;
			}
			$expr = $expr->var;
		}

		return true;
	}

	/**
	 * @param list<string> $intertwinedPropagatedFrom
	 * @param Type|null $writtenArrayKey The only key of the array in the variable the assignment
	 *                                   changed, written by `$a['key'] = ...`: what is known about
	 *                                   its other literal offsets is kept.
	 */
	public function assignVariable(string $variableName, Type $type, Type $nativeType, TrinaryLogic $certainty, array $intertwinedPropagatedFrom = [], ?Type $writtenArrayKey = null): self
	{
		$node = new Variable($variableName);
		$scope = $writtenArrayKey === null
			? $this->assignExpression($node, $type, $nativeType)
			: $this->invalidateExpression($node, false, null, false, null, $writtenArrayKey)->specifyAssignedExpressionType($node, $type, $nativeType);
		if ($certainty->no()) {
			throw new ShouldNotHappenException();
		} elseif (!$certainty->yes()) {
			$exprString = '$' . $variableName;
			$scope->expressionTypes[$exprString] = new ExpressionTypeHolder($node, $type, $certainty);
			$scope->nativeExpressionTypes[$exprString] = new ExpressionTypeHolder($node, $nativeType, $certainty);
		}

		foreach ($scope->expressionTypes as $exprString => $expressionType) {
			if (!$expressionType->getExpr() instanceof IntertwinedVariableByReferenceWithExpr) {
				continue;
			}
			if ($expressionType->getExpr()->getVariableName() !== $variableName) {
				continue;
			}

			$assignedExpr = $expressionType->getExpr()->getAssignedExpr();
			if (
				$assignedExpr instanceof Expr\ArrayDimFetch
				&& !$this->isDimFetchPathReachable($scope, $assignedExpr)
			) {
				unset($scope->expressionTypes[$exprString]);
				unset($scope->nativeExpressionTypes[$exprString]);
				continue;
			}

			// When the byref's dim is non-constant AND not enumerable as a
			// finite set of scalars (e.g. general `int` or `mixed`), the just-
			// performed write to $array might or might not have hit the byref's
			// slot. Union the new $array[dim] read with the byref's previous
			// type and the pre-write $array[dim] so values that could still be
			// at the slot (unmodified or shadowed by an explicit-key overwrite)
			// survive. For finitely-enumerable dims (e.g. `bool`, `int<0, 5>`)
			// the array literal builder enumerates all possibilities, so the
			// new $array[dim] read already covers every reachable slot.
			$unionWithOld = false;
			if ($assignedExpr instanceof Expr\ArrayDimFetch && $assignedExpr->dim !== null) {
				$dimType = $scope->getType($assignedExpr->dim);
				if (count($dimType->getConstantScalarValues()) !== 1 && count($dimType->getFiniteTypes()) === 0) {
					$unionWithOld = true;
				}
			}

			// Resolve the byref slot's new value directly from the just-assigned
			// root variable's type, instead of re-evaluating the (stale) $assignedExpr
			// node via Scope::getType(): the stored ArrayDimFetch result captured the
			// array variable before it existed, so re-reading it would only resolve
			// through the asking scope. We already hold the authoritative value here.
			$assignedType = $this->resolveIntertwinedAssignedType($scope, $type, $assignedExpr, $variableName, false);
			$assignedNativeType = $this->resolveIntertwinedAssignedType($scope, $nativeType, $assignedExpr, $variableName, true);

			if (!$expressionType->getCertainty()->yes()) {
				$assignedType = TypeCombinator::union($assignedType, $scope->getType($expressionType->getExpr()->getExpr()));
				$assignedNativeType = TypeCombinator::union($assignedNativeType, $scope->getNativeType($expressionType->getExpr()->getExpr()));
			}

			$has = $scope->hasExpressionType($expressionType->getExpr()->getExpr());
			if (
				$expressionType->getExpr()->getExpr() instanceof Variable
				&& is_string($expressionType->getExpr()->getExpr()->name)
				&& !$has->no()
			) {
				$targetVarName = $expressionType->getExpr()->getExpr()->name;
				if (in_array($targetVarName, $intertwinedPropagatedFrom, true)) {
					continue;
				}
				if ($unionWithOld) {
					$targetVarNode = new Variable($targetVarName);
					$rootVarNode = new Variable($variableName);
					$assignedType = TypeCombinator::union(
						$assignedType,
						$this->resolveIntertwinedAssignedType($this, $this->getType($rootVarNode), $assignedExpr, $variableName, false),
						$scope->getType($targetVarNode),
					);
					$assignedNativeType = TypeCombinator::union(
						$assignedNativeType,
						$this->resolveIntertwinedAssignedType($this, $this->getNativeType($rootVarNode), $assignedExpr, $variableName, true),
						$scope->getNativeType($targetVarNode),
					);
				}
				$scope = $scope->assignVariable(
					$targetVarName,
					$assignedType,
					$assignedNativeType,
					$has,
					array_merge($intertwinedPropagatedFrom, [$variableName]),
				);
			} else {
				$targetRootVar = ScopeOps::getIntertwinedRefRootVariableName($expressionType->getExpr()->getExpr());
				if ($targetRootVar !== null && in_array($targetRootVar, $intertwinedPropagatedFrom, true)) {
					continue;
				}
				$scope = $scope->overwriteExpression(
					$expressionType->getExpr()->getExpr(),
					$assignedType,
					$assignedNativeType,
				);
			}
		}

		return $scope;
	}

	/**
	 * assignExpression() for a value that overwrites what an already existing
	 * offset holds - a byref alias write or a setAlwaysOverwriteTypes()
	 * specification.
	 *
	 * For an `ArrayDimFetch` the new value has to be *written* into the containing
	 * array. assignExpression() would instead narrow it: specifyExpressionType()
	 * intersects the parent with HasOffsetValueType(dim, newValue), which
	 * contradicts - and collapses to `never` - a parent still holding the offset's
	 * previous (constant) value.
	 */
	private function overwriteExpression(Expr $expr, Type $type, Type $nativeType): self
	{
		if (!$expr instanceof Expr\ArrayDimFetch || $expr->dim === null) {
			return $this->assignExpression($expr, $type, $nativeType);
		}

		$dimType = $this->getType($expr->dim);
		$scope = $this->overwriteExpression(
			$expr->var,
			$this->getType($expr->var)->setExistingOffsetValueType($dimType, $type),
			$this->getNativeType($expr->var)->setExistingOffsetValueType($dimType, $nativeType),
		);

		return $scope->specifyAssignedExpressionType($expr, $type, $nativeType);
	}

	/**
	 * Resolves the type of a byref slot expression (rooted at $rootVariableName)
	 * from $rootType - the type just assigned to that root variable - by walking
	 * the offsets, without re-evaluating the stored $assignedExpr node via
	 * Scope::getType().
	 */
	private function resolveIntertwinedAssignedType(self $scope, Type $rootType, Expr $assignedExpr, string $rootVariableName, bool $native): Type
	{
		if ($assignedExpr instanceof Variable && is_string($assignedExpr->name) && $assignedExpr->name === $rootVariableName) {
			return $rootType;
		}

		if ($assignedExpr instanceof Expr\ArrayDimFetch && $assignedExpr->dim !== null) {
			return $this->resolveIntertwinedAssignedType($scope, $rootType, $assignedExpr->var, $rootVariableName, $native)
				->getOffsetValueType($native ? $scope->getNativeType($assignedExpr->dim) : $scope->getType($assignedExpr->dim));
		}

		if ($assignedExpr instanceof SetExistingOffsetValueTypeExpr) {
			// foreach-byref slot: the iteratee with its key offset set to the value
			// variable's new type ($rootType is exactly that value - the expr's
			// getValue()).
			$iterateeType = $native
				? $scope->getNativeType($assignedExpr->getVar())
				: $scope->getType($assignedExpr->getVar());

			$dimType = $native
				? $scope->getNativeType($assignedExpr->getDim())
				: $scope->getType($assignedExpr->getDim());

			return $iterateeType->setExistingOffsetValueType($dimType, $rootType);
		}

		throw new ShouldNotHappenException();
	}

	private function isDimFetchPathReachable(self $scope, Expr\ArrayDimFetch $dimFetch): bool
	{
		if ($dimFetch->dim === null) {
			return false;
		}

		if (!$dimFetch->var instanceof Expr\ArrayDimFetch) {
			return true;
		}

		$varType = $scope->getType($dimFetch->var);
		$dimType = $scope->getType($dimFetch->dim);

		if (!$varType->hasOffsetValueType($dimType)->yes()) {
			return false;
		}

		return $this->isDimFetchPathReachable($scope, $dimFetch->var);
	}

	private function unsetExpression(Expr $expr): self
	{
		$scope = $this;
		if ($expr instanceof Expr\ArrayDimFetch && $expr->dim !== null) {
			$exprVarType = $scope->getScopeStateType($expr->var);
			$dimType = $scope->getType($expr->dim);
			$unsetType = $exprVarType->unsetOffset($dimType);
			$exprVarNativeType = $scope->getScopeStateNativeType($expr->var);
			$dimNativeType = $scope->getNativeType($expr->dim);
			$unsetNativeType = $exprVarNativeType->unsetOffset($dimNativeType);
			$scope = $scope->assignExpression($expr->var, $unsetType, $unsetNativeType)->invalidateExpression(
				new FuncCall(new FullyQualified('count'), [new Arg($expr->var)]),
			)->invalidateExpression(
				new FuncCall(new FullyQualified('sizeof'), [new Arg($expr->var)]),
			)->invalidateExpression(
				new FuncCall(new Name('count'), [new Arg($expr->var)]),
			)->invalidateExpression(
				new FuncCall(new Name('sizeof'), [new Arg($expr->var)]),
			);

			if ($expr->var instanceof Expr\ArrayDimFetch && $expr->var->dim !== null) {
				$scope = $scope->assignExpression(
					$expr->var->var,
					$this->getType($expr->var->var)->setOffsetValueType(
						$scope->getType($expr->var->dim),
						$scope->getScopeStateType($expr->var),
					),
					$this->getNativeType($expr->var->var)->setOffsetValueType(
						$scope->getNativeType($expr->var->dim),
						$scope->getScopeStateNativeType($expr->var),
					),
				);
			}
		}

		return $scope->invalidateExpression($expr);
	}

	/**
	 * A narrowable expression's current type as this scope sees it, derived
	 * from tracked state (recursing into operands via reflection/offset reads)
	 * - never by processing the node. The flavour follows the scope: a
	 * native-promoted scope answers native types. Non-narrowable expressions
	 * (calls, constants) fall back to getType().
	 */
	public function getStateType(Expr $expr): Type
	{
		return $this->resolveScopeStateType($expr, $this->nativeTypesPromoted);
	}

	private function getScopeStateType(Expr $expr): Type
	{
		return $this->resolveScopeStateType($expr, false);
	}

	private function getScopeStateNativeType(Expr $expr): Type
	{
		return $this->resolveScopeStateType($expr, true);
	}

	/**
	 * Reads a narrowable expression's current type from the scope's tracked
	 * state (recursing into its operands), instead of routing through the stored
	 * ExpressionResult callbacks - so it reflects narrowings and assignments
	 * applied to this scope rather than the expression's original evaluation
	 * point (where Variable callbacks would read their captured beforeScope).
	 */
	private function resolveScopeStateType(Expr $expr, bool $native): Type
	{
		if (!$expr instanceof Variable && $this->hasExpressionType($expr)->yes()) {
			// mirror resolveType()'s tracked-holder lookup without pricing the
			// node - the tracked type IS scope state (the extension hook is
			// deliberately skipped, like the getVariableType() read below)
			$askScope = $native ? $this->doNotTreatPhpDocTypesAsCertain() : $this;
			$trackedType = ScopeOps::expressionTypeByKey($askScope, $expr, $askScope->getNodeKey($expr));
			if ($trackedType !== null) {
				return TypeUtils::resolveLateResolvableTypes($trackedType);
			}

			return $native ? $this->getNativeType($expr) : $this->getType($expr);
		}

		if ($expr instanceof Variable && is_string($expr->name)) {
			$scope = $native ? $this->doNotTreatPhpDocTypesAsCertain() : $this;

			return $scope->hasVariableType($expr->name)->no() ? new ErrorType() : $scope->getVariableType($expr->name);
		}

		if ($expr instanceof Expr\ArrayDimFetch && $expr->dim !== null) {
			$varStateType = $this->resolveScopeStateType($expr->var, $native);
			if ($varStateType instanceof NeverType) {
				// real pricing of an offset read on never yields ErrorType (a
				// benevolent mixed), never NeverType - mirror it, or a narrowing
				// applied in a dead branch intersects its type against never and
				// loses it (e.g. is_object($x[0]) no longer tracks $x[0] as object,
				// silencing rules that read the narrowed type)
				return new ErrorType();
			}

			return $varStateType->getOffsetValueType($this->resolveScopeStateType($expr->dim, $native));
		}

		if ($expr instanceof PropertyFetch && $expr->name instanceof Identifier) {
			$propertyReflection = $this->getInstancePropertyReflection(
				$this->resolveScopeStateType($expr->var, $native),
				$expr->name->toString(),
			);
			if ($propertyReflection === null) {
				return new ErrorType();
			}

			if ($native) {
				return $propertyReflection->hasNativeType() ? $propertyReflection->getNativeType() : new MixedType();
			}

			return $propertyReflection->getReadableType();
		}

		if ($expr instanceof Expr\StaticPropertyFetch && $expr->name instanceof Node\VarLikeIdentifier) {
			$fetchedOnType = $expr->class instanceof Name
				? $this->resolveTypeByName($expr->class)
				: TypeCombinator::removeNull($this->resolveScopeStateType($expr->class, $native))->getObjectTypeOrClassStringObjectType();
			$propertyReflection = $this->getStaticPropertyReflection($fetchedOnType, $expr->name->toString());
			if ($propertyReflection === null) {
				return new ErrorType();
			}

			if ($native) {
				return $propertyReflection->hasNativeType() ? $propertyReflection->getNativeType() : new MixedType();
			}

			return $propertyReflection->getReadableType();
		}

		// a nullsafe link of a chain being ensured non-null ahead of its walk
		// (isset()/empty()/?? over `$a?->b()?->c`): its state is the plain
		// link's state on the receiver's state, plus the short-circuit null -
		// the same reflection-derived read as the plain fetch/call arms below,
		// never a walk of the still-unprocessed node
		if ($expr instanceof Expr\NullsafePropertyFetch && $expr->name instanceof Identifier) {
			return TypeCombinator::addNull($this->resolveScopeStateType(new PropertyFetch($expr->var, $expr->name), $native));
		}
		if (
			$expr instanceof Expr\NullsafeMethodCall
			&& $expr->name instanceof Identifier
			&& !$expr->isPartialFunctionApplication()
			&& $expr->getArgs() === []
		) {
			$attributes = $expr->getAttributes();
			unset($attributes[ExprPrinter::ATTRIBUTE_CACHE_KEY]);
			return TypeCombinator::addNull($this->resolveScopeStateType(new Expr\MethodCall($expr->var, $expr->name, attributes: $attributes), $native));
		}

		// an argument-less instance call - the shape @phpstan-assert subjects
		// take (synthetic nodes built fresh from the assert tag, never stored):
		// its declared return type on the receiver's state is the narrowing
		// base, derived from reflection instead of walking the synthetic node.
		// A call the walk did store answers from that result: the declared
		// return type lacks what the walk resolved against the arguments (a
		// conditional return type, a template, a dynamic return type extension)
		if (
			$expr instanceof Expr\MethodCall
			&& $expr->name instanceof Identifier
			&& !$expr->isPartialFunctionApplication()
			&& $expr->getArgs() === []
		) {
			$storage = $this->services->expressionResultStorageStack->getCurrent();
			if ($storage !== null && $storage->findExpressionResult($expr) !== null) {
				return $native ? $this->getNativeType($expr) : $this->getType($expr);
			}

			$methodReflection = $this->getMethodReflection(
				$this->resolveScopeStateType($expr->var, $native),
				$expr->name->toString(),
			);
			if ($methodReflection === null) {
				return new ErrorType();
			}

			// resolved against the (empty) argument list so a template inferred
			// from an omitted parameter's default resolves the way a walk
			// resolves it (Collection::first()'s TFirstDefault -> null)
			$variant = ParametersAcceptorSelector::selectFromArgs($this, [], $methodReflection->getVariants(), $methodReflection->getNamedArgumentsVariants());

			return $native && $variant instanceof ExtendedParametersAcceptor ? $variant->getNativeReturnType() : TemplateArgumentFrame::returnTypeOfCall($variant, $this, $expr, true);
		}

		// position-independent constant expressions (isset()/?? dimensions and
		// narrowing subjects like self::KEY) are priced without walking the node
		if (
			$expr instanceof Node\Scalar\String_
			|| $expr instanceof Node\Scalar\Int_
			|| $expr instanceof Node\Scalar\Float_
			|| ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier)
			|| $expr instanceof ConstFetch
		) {
			return $this->services->initializerExprTypeResolver->getType($expr, InitializerExprContext::fromScope($this));
		}

		// genuinely non-narrowed expressions (calls, ...) have no
		// variable-callback hazard, so read them normally.
		return $native ? $this->getNativeType($expr) : $this->getType($expr);
	}

	public function specifyExpressionType(Expr $expr, Type $type, Type $nativeType, TrinaryLogic $certainty): self
	{
		if ($expr instanceof Scalar || $this->isSpecifyExpressionTypeNoop($expr, $type)) {
			return $this;
		}

		$scope = $this->openSpecificationScope();
		$scope->specifyExpressionTypeInPlace($expr, $type, $nativeType, $certainty);

		return $scope;
	}

	/** An unpublished copy of this scope that in-place specification may mutate. */
	private function openSpecificationScope(): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	private function isSpecifyExpressionTypeNoop(Expr $expr, Type $type): bool
	{
		if ($expr instanceof Scalar) {
			return true;
		}

		if ($expr instanceof ConstFetch) {
			$loweredConstName = strtolower($expr->name->toString());
			if (in_array($loweredConstName, ['true', 'false', 'null'], true)) {
				return true;
			}
		}

		if ($expr instanceof FuncCall && $expr->name instanceof Name && $type->isFalse()->yes()) {
			$functionName = $this->services->reflectionProvider->resolveFunctionName($expr->name, $this);
			if ($functionName !== null && in_array(strtolower($functionName), [
				'is_dir',
				'is_file',
				'file_exists',
			], true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The body of specifyExpressionType() writing straight into this scope's
	 * holder maps - only to be called on an unpublished scope (see
	 * openSpecificationScope()). Batching callers avoid one whole-map copy and
	 * scope construction per specification (and per array-dim level).
	 *
	 * The new holder keeps the value the previous one was narrowed from, or
	 * $narrowedFrom when the expression was not tracked yet (see
	 * ExpressionTypeHolder::and()).
	 */
	private function specifyExpressionTypeInPlace(Expr $expr, Type $type, Type $nativeType, TrinaryLogic $certainty, ?Type $narrowedFrom = null, ?Type $nativeNarrowedFrom = null): void
	{
		if ($this->isSpecifyExpressionTypeNoop($expr, $type)) {
			return;
		}

		$dim = $expr instanceof Expr\ArrayDimFetch ? $expr->dim : null;
		if ($dim instanceof Expr\Assign || $dim instanceof Expr\AssignRef || $dim instanceof Expr\AssignOp) {
			// the assignment has already run, evaluating it here would repeat it
			$dim = $dim->var;
		}

		if (
			$expr instanceof Expr\ArrayDimFetch
			&& $dim !== null
			&& !$dim instanceof Expr\List_
			&& !$dim instanceof Expr\PreInc
			&& !$dim instanceof Expr\PreDec
			&& !$dim instanceof Expr\PostDec
			&& !$dim instanceof Expr\PostInc
		) {
			$dimType = $this->getScopeStateType($dim)->toArrayKey();
			if ($dimType->isInteger()->yes() || $dimType->isString()->yes()) {
				$exprVarType = $this->getScopeStateType($expr->var);
				$isArray = $exprVarType->isArray();
				if (!$exprVarType instanceof MixedType && !$isArray->no()) {
					$varType = $exprVarType;
					if (!$isArray->yes()) {
						if ($dimType->isInteger()->yes()) {
							$varType = TypeCombinator::intersect($exprVarType, StaticTypeFactory::intOffsetAccessibleType());
						} else {
							$varType = TypeCombinator::intersect($exprVarType, StaticTypeFactory::generalOffsetAccessibleType());
						}
					}

					if ($dimType instanceof ConstantIntegerType || $dimType instanceof ConstantStringType) {
						if (!$this->isComplexUnionType($varType)) {
							$varType = TypeCombinator::intersect(
								$varType,
								new HasOffsetValueType($dimType, $type),
							);
						}
					} elseif ($certainty->yes() && $type->isNull()->no()) {
						$varType = self::removeArraysWithoutOffsetValueType($varType, $dimType, $type);
						$this->narrowKeyToOffsetsWithValueType($dim, $exprVarType, $type);
					}

					if (!$type->isNull()->no()) {
						if ($varType instanceof NeverType && !TypeCombinator::removeNull($exprVarType)->hasOffsetValueType($dimType)->yes()) {
							// an offset that the array does not have is null
							$varType = $exprVarType;
						} elseif (TypeCombinator::containsNull($exprVarType)) {
							// an offset of null is null
							$varType = TypeCombinator::addNull($varType);
						}
					}

					$this->specifyExpressionTypeInPlace(
						$expr->var,
						$varType,
						$this->getScopeStateNativeType($expr->var),
						$certainty,
					);
				}
			} elseif ($certainty->yes() && $type->isNull()->no()) {
				$exprVarType = $this->getScopeStateType($expr->var);
				$varType = self::removeArraysWithoutOffsetValueType($exprVarType, $dimType, $type);
				if ($varType !== $exprVarType) {
					$this->specifyExpressionTypeInPlace(
						$expr->var,
						$varType,
						$this->getScopeStateNativeType($expr->var),
						$certainty,
					);
				}
			}
		}

		if ($certainty->no()) {
			throw new ShouldNotHappenException();
		}

		$exprString = $this->getNodeKey($expr);
		$this->expressionTypes[$exprString] = array_key_exists($exprString, $this->expressionTypes)
			? $this->expressionTypes[$exprString]->narrow($expr, $type, $certainty)
			: new ExpressionTypeHolder($expr, $type, $certainty, $narrowedFrom);
		$this->nativeExpressionTypes[$exprString] = array_key_exists($exprString, $this->nativeExpressionTypes)
			? $this->nativeExpressionTypes[$exprString]->narrow($expr, $nativeType, $certainty)
			: new ExpressionTypeHolder($expr, $nativeType, $certainty, $nativeNarrowedFrom);

		if (!($expr instanceof AlwaysRememberedExpr)) {
			return;
		}

		$this->specifyExpressionTypeInPlace($expr->expr, $type, $nativeType, $certainty, $narrowedFrom, $nativeNarrowedFrom);
	}

	public function assignExpression(Expr $expr, Type $type, Type $nativeType): self
	{
		$scope = $this;
		if ($expr instanceof PropertyFetch) {
			$aliases = [];
			$aliasedFetchesWithFacts = [];
			if ($expr->name instanceof Node\Identifier) {
				$edges = $this->getObjectAliasEdges();
				if (count($edges) > 0) {
					foreach ($this->findObjectAliasClass($expr->var, $edges) as [$alias, $certainty]) {
						$aliases[] = $alias;
						$aliasedFetch = new PropertyFetch($alias, $expr->name);
						$aliasedFetchKey = $this->getNodeKey($aliasedFetch);
						if (
							!$certainty->yes()
							|| !array_key_exists($aliasedFetchKey, $this->expressionTypes)
							|| !$this->expressionTypes[$aliasedFetchKey]->getCertainty()->yes()
						) {
							continue;
						}
						$aliasedFetchesWithFacts[] = $aliasedFetch;
					}
				}
			}

			// invalidateExpression() also forgets the property on every alias of $expr->var
			$scope = $this->invalidateExpression($expr)
				->invalidateMethodsOnExpression($expr->var);
			foreach ($aliases as $alias) {
				$scope = $scope->invalidateMethodsOnExpression($alias);
			}
			// a remembered fact about the same property of an alias now holds the written value
			foreach ($aliasedFetchesWithFacts as $aliasedFetch) {
				$scope = $scope->specifyAssignedExpressionType($aliasedFetch, $type, $nativeType);
			}
		} elseif ($expr instanceof Expr\StaticPropertyFetch) {
			$scope = $this->invalidateExpression($expr);
		} elseif ($expr instanceof Variable) {
			$scope = $this->invalidateExpression($expr);
		}

		return $scope->specifyAssignedExpressionType($expr, $type, $nativeType);
	}

	/** specifyExpressionType() of a written value, which is not a narrowing of the one it replaces. */
	private function specifyAssignedExpressionType(Expr $expr, Type $type, Type $nativeType): self
	{
		if ($this->isSpecifyExpressionTypeNoop($expr, $type)) {
			return $this;
		}

		$scope = $this->openSpecificationScope();
		$exprString = $scope->getNodeKey($expr);
		unset($scope->expressionTypes[$exprString], $scope->nativeExpressionTypes[$exprString]);
		$scope->specifyExpressionTypeInPlace($expr, $type, $nativeType, TrinaryLogic::createYes());

		return $scope;
	}

	public function assignInitializedProperty(Type $fetchedOnType, string $propertyName): self
	{
		if (!$this->isInClass()) {
			return $this;
		}

		if (TypeUtils::findThisType($fetchedOnType) === null) {
			return $this;
		}

		$propertyReflection = $this->getInstancePropertyReflection($fetchedOnType, $propertyName);
		if ($propertyReflection === null) {
			return $this;
		}
		$declaringClass = $propertyReflection->getDeclaringClass();
		if ($this->getClassReflection()->getName() !== $declaringClass->getName()) {
			return $this;
		}
		if (!$declaringClass->hasNativeProperty($propertyName)) {
			return $this;
		}

		$scope = $this->assignExpression(new PropertyInitializationExpr($propertyName), new MixedType(), new MixedType());

		$function = $scope->getFunction();
		if (
			$function instanceof MethodReflection
			&& strtolower($function->getName()) === '__clone'
			&& $scope->getPhpVersion()->supportsReadonlyPropertyReinitializationOnClone()->yes()
		) {
			$scope = $scope->assignExpression(new CloneReinitializationExpr($propertyName), new MixedType(), new MixedType());
		}

		return $scope;
	}

	/**
	 * @param bool $keepPropertyFetches Keeps property fetches on the invalidated expression
	 *                                  (like '$this->foo') - for callees that never receive
	 *                                  the object, like static methods and static closures.
	 * @param array<string, true>|null $preservedPropertyNames Names of properties whose fetches directly
	 *                                  on the invalidated expression (like '$this->foo') are kept - for a
	 *                                  called method that cannot write them (PreservedPropertiesResolver).
	 * @param Type|null $writtenArrayKey The only key of the array in the invalidated expression that
	 *                                  changed: reads of its other literal offsets are kept.
	 */
	public function invalidateExpression(Expr $expressionToInvalidate, bool $requireMoreCharacters = false, ?ClassReflection $invalidatingClass = null, bool $keepPropertyFetches = false, ?array $preservedPropertyNames = null, ?Type $writtenArrayKey = null): self
	{
		$scope = $this->invalidateExpressionWithoutAliases($expressionToInvalidate, $requireMoreCharacters, $invalidatingClass, $keepPropertyFetches, $preservedPropertyNames, $writtenArrayKey);
		$edges = $this->getObjectAliasEdges();
		if (count($edges) === 0) {
			return $scope;
		}

		$targets = $this->findObjectAliasInvalidationTargets($expressionToInvalidate, $requireMoreCharacters, $edges);
		foreach ($targets as [$target, $targetRequiresMoreCharacters]) {
			$scope = $scope->invalidateExpressionWithoutAliases($target, $targetRequiresMoreCharacters, $invalidatingClass, $keepPropertyFetches, $preservedPropertyNames, null);
		}
		$targets[] = [$expressionToInvalidate, $requireMoreCharacters];

		return $scope->reconnectObjectAliases($edges, $targets);
	}

	/**
	 * Remembers that $variableName now holds the same object as $assignedExpr,
	 * a variable or a chain of native property fetches on one.
	 */
	public function assignObjectAlias(string $variableName, Expr $assignedExpr, ?TrinaryLogic $certainty = null): self
	{
		$certainty ??= TrinaryLogic::createYes();
		if ($assignedExpr instanceof Expr\Ternary) {
			// either arm may be the assigned object
			return $this->assignObjectAlias($variableName, $assignedExpr->if ?? $assignedExpr->cond, TrinaryLogic::createMaybe())
				->assignObjectAlias($variableName, $assignedExpr->else, TrinaryLogic::createMaybe());
		}
		if ($assignedExpr instanceof Expr\BinaryOp\Coalesce) {
			return $this->assignObjectAlias($variableName, $assignedExpr->left, TrinaryLogic::createMaybe())
				->assignObjectAlias($variableName, $assignedExpr->right, TrinaryLogic::createMaybe());
		}

		$rootVariableName = $this->getObjectAliasRootVariableName($assignedExpr);
		if ($rootVariableName === null || $rootVariableName === $variableName) {
			return $this;
		}

		$variable = new Variable($variableName);
		if ($this->getType($variable)->isObject()->no()) {
			return $this;
		}

		return $this->specifyObjectAlias($variable, $assignedExpr, $certainty);
	}

	/**
	 * The variable just assigned the value of $assignedExpr holds a narrowing of
	 * the same value $assignedExpr was narrowed from, which a scope merge must
	 * not keep as a witness type (see ExpressionTypeHolder::and()).
	 *
	 * @internal
	 */
	public function assignNarrowedFrom(string $variableName, Expr $assignedExpr): self
	{
		$exprString = '$' . $variableName;
		$assignedExprString = $this->getNodeKey($assignedExpr);
		if ($exprString === $assignedExprString) {
			return $this;
		}

		$holder = $this->expressionTypes[$exprString] ?? null;
		$assignedHolder = $this->expressionTypes[$assignedExprString] ?? null;
		if ($holder === null || $assignedHolder === null || $assignedHolder->getNarrowedFrom() === null || !$holder->equalTypes($assignedHolder)) {
			return $this;
		}

		$scope = $this->openSpecificationScope();
		$scope->expressionTypes[$exprString] = new ExpressionTypeHolder($holder->getExpr(), $holder->getType(), $holder->getCertainty(), $assignedHolder->getNarrowedFrom());

		$nativeHolder = $this->nativeExpressionTypes[$exprString] ?? null;
		$nativeAssignedHolder = $this->nativeExpressionTypes[$assignedExprString] ?? null;
		if ($nativeHolder !== null && $nativeAssignedHolder !== null && $nativeAssignedHolder->getNarrowedFrom() !== null && $nativeHolder->equalTypes($nativeAssignedHolder)) {
			$scope->nativeExpressionTypes[$exprString] = new ExpressionTypeHolder($nativeHolder->getExpr(), $nativeHolder->getType(), $nativeHolder->getCertainty(), $nativeAssignedHolder->getNarrowedFrom());
		}

		return $scope;
	}

	/**
	 * Remembers that $expr, just assigned the value of $assignedExpr, holds the
	 * same value until either of them is written. Each is a variable or a property.
	 *
	 * A property can change without the scope noticing, so every read of it gets
	 * a new ID: variables with the same ID always hold the same value.
	 */
	public function assignValueCopy(Expr $expr, Expr $assignedExpr): self
	{
		$exprString = $this->getNodeKey($expr);
		$assignedExprString = $this->getNodeKey($assignedExpr);
		$holders = [];
		foreach ([$exprString, $assignedExprString] as $key) {
			if (
				!isset($this->expressionTypes[$key])
				|| !isset($this->nativeExpressionTypes[$key])
				|| !$this->nativeExpressionTypes[$key]->getCertainty()->yes()
			) {
				return $this;
			}
			$holders[$key] = [$this->expressionTypes[$key], $this->nativeExpressionTypes[$key]];
		}

		$valueId = $assignedExpr instanceof Variable ? $this->expressionTypes[$assignedExprString]->getValueId() : null;
		$valueId ??= ExpressionTypeHolder::createValueId();
		$scope = $this->openSpecificationScope();
		foreach ($holders as $key => [$holder, $nativeHolder]) {
			$scope->expressionTypes[$key] = $holder->withValueId($valueId);
			$scope->nativeExpressionTypes[$key] = $nativeHolder->withValueId($valueId);
		}

		return $scope;
	}

	/**
	 * Gives $variableName, just bound by a foreach, the ID of the value the current
	 * iteration binds, see ExpressionTypeHolder::createForeachValueId(). The variables
	 * that have the ID hold the value of an earlier iteration, so they get another one.
	 */
	public function assignForeachValueId(string $variableName, int $valueId): self
	{
		$earlierValueId = null;
		$scope = $this->openSpecificationScope();
		$scope->expressionTypes = self::withForeachValueId($scope->expressionTypes, '$' . $variableName, $valueId, $earlierValueId);
		$scope->nativeExpressionTypes = self::withForeachValueId($scope->nativeExpressionTypes, '$' . $variableName, $valueId, $earlierValueId);

		return $scope;
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @return array<string, ExpressionTypeHolder>
	 */
	private static function withForeachValueId(array $expressionTypes, string $boundExprString, int $valueId, ?int &$earlierValueId): array
	{
		foreach ($expressionTypes as $exprString => $holder) {
			if ($exprString === $boundExprString) {
				$expressionTypes[$exprString] = $holder->withValueId($valueId);
				continue;
			}
			if ($holder->getValueId() !== $valueId) {
				continue;
			}
			$expressionTypes[$exprString] = $holder->withValueId($earlierValueId ??= ExpressionTypeHolder::createValueId());
		}

		return $expressionTypes;
	}

	/** The ID of the value the variable holds, see ExpressionTypeHolder. */
	public function getVariableValueId(string $variableName): ?int
	{
		return ($this->expressionTypes['$' . $variableName] ?? null)?->getValueId();
	}

	/**
	 * Whether the scope knows that both expressions are variables holding the same value.
	 *
	 * @internal
	 */
	public function holdsSameValue(Expr $expr, Expr $otherExpr): bool
	{
		if (!$expr instanceof Variable || !$otherExpr instanceof Variable || !is_string($expr->name) || !is_string($otherExpr->name)) {
			return false;
		}

		$holder = $this->expressionTypes['$' . $expr->name] ?? null;
		$otherHolder = $this->expressionTypes['$' . $otherExpr->name] ?? null;

		return $holder !== null
			&& $otherHolder !== null
			&& $holder->getValueId() !== null
			&& $holder->getValueId() === $otherHolder->getValueId();
	}

	/**
	 * Whether the same ones of the given variables hold the same value in both scopes.
	 *
	 * @internal
	 * @param list<string> $variableNames
	 */
	public function sharesSameValuesAs(self $other, array $variableNames): bool
	{
		$first = [];
		$otherFirst = [];
		foreach ($variableNames as $variableName) {
			$holder = $this->expressionTypes['$' . $variableName] ?? null;
			$otherHolder = $other->expressionTypes['$' . $variableName] ?? null;
			if ($holder === null || $otherHolder === null) {
				continue;
			}
			$valueId = $holder->getValueId();
			$otherValueId = $otherHolder->getValueId();
			if ($valueId !== $otherValueId && (($valueId !== null && $valueId < 0) || ($otherValueId !== null && $otherValueId < 0))) {
				return false;
			}
			$sharedWith = $valueId === null ? $variableName : ($first[$valueId] ??= $variableName);
			$otherSharedWith = $otherValueId === null ? $variableName : ($otherFirst[$otherValueId] ??= $variableName);
			if ($sharedWith !== $otherSharedWith) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the scope knows that both variables hold the same object.
	 *
	 * @internal
	 */
	public function holdsSameObject(Expr $expr, Expr $otherExpr): bool
	{
		// a property can be replaced by a call that is not known to write it, a variable only by an assignment
		if (!$expr instanceof Variable || !$otherExpr instanceof Variable) {
			return false;
		}

		$edges = [];
		foreach ($this->getObjectAliasEdges() as $edge) {
			if (!$edge[1] instanceof Variable || !$edge[3] instanceof Variable) {
				continue;
			}
			$edges[] = $edge;
		}
		if (count($edges) === 0) {
			return false;
		}

		$class = $this->findObjectAliasClass($expr, $edges);
		$otherKey = $this->getNodeKey($otherExpr);

		return array_key_exists($otherKey, $class) && $class[$otherKey][1]->yes();
	}

	private function specifyObjectAlias(Expr $expr, Expr $aliasedExpr, TrinaryLogic $certainty): self
	{
		// one key for both orders
		if (strcmp($this->getNodeKey($expr), $this->getNodeKey($aliasedExpr)) > 0) {
			[$expr, $aliasedExpr] = [$aliasedExpr, $expr];
		}

		return $this->specifyExpressionType(new ObjectAliasExpr($expr, $aliasedExpr), new MixedType(), new MixedType(), $certainty);
	}

	private function getObjectAliasRootVariableName(Expr $expr): ?string
	{
		while ($expr instanceof PropertyFetch) {
			if (!$expr->name instanceof Node\Identifier) {
				return null;
			}
			$propertyReflection = $this->services->propertyReflectionFinder->findPropertyReflectionFromNode($expr, $this);
			if (
				$propertyReflection === null
				|| !$propertyReflection->isNative()
				|| $propertyReflection->hasHook('get')
			) {
				// a magic or hooked property may return a different object on every read
				return null;
			}
			$expr = $expr->var;
		}

		if ($expr instanceof Variable && is_string($expr->name)) {
			return $expr->name;
		}

		return null;
	}

	/**
	 * @return list<array{string, Expr, string, Expr, string, TrinaryLogic}> key of the edge, each side with its key, certainty
	 */
	private function getObjectAliasEdges(): array
	{
		$edges = [];
		foreach ($this->expressionTypes as $exprString => $holder) {
			$alias = $holder->getExpr();
			if (!$alias instanceof ObjectAliasExpr) {
				continue;
			}
			$edges[] = [
				$exprString,
				$alias->getExpr(),
				$this->getNodeKey($alias->getExpr()),
				$alias->getAliasedExpr(),
				$this->getNodeKey($alias->getAliasedExpr()),
				$holder->getCertainty(),
			];
		}

		return $edges;
	}

	/**
	 * Keys of $expr and of the objects it is fetched on, each with the number of property
	 * fetches that lead from there to $expr, see getPropertyFetchChainNames(). Only the
	 * counts: a deep chain has as many prefixes as names, and few prefixes are looked up.
	 *
	 * @return array<string, int>
	 */
	private function getPropertyFetchChainPrefixes(Expr $expr, bool $includeSelf): array
	{
		$prefixes = [];
		if ($includeSelf) {
			$prefixes[$this->getNodeKey($expr)] = 0;
		}
		$depth = 0;
		while ($expr instanceof PropertyFetch && $expr->name instanceof Node\Identifier) {
			$depth++;
			$expr = $expr->var;
			$prefixes[$this->getNodeKey($expr)] = $depth;
		}

		return $prefixes;
	}

	/**
	 * The names of the property fetches that lead from the prefix of $expr that is $depth
	 * fetches deep to $expr, outermost last.
	 *
	 * @return list<Node\Identifier>
	 */
	private static function getPropertyFetchChainNames(Expr $expr, int $depth): array
	{
		$names = [];
		for ($i = 0; $i < $depth; $i++) {
			if (!$expr instanceof PropertyFetch || !$expr->name instanceof Node\Identifier) {
				throw new ShouldNotHappenException();
			}
			$names[] = $expr->name;
			$expr = $expr->var;
		}

		return array_reverse($names);
	}

	/**
	 * Every other expression that holds the object $expr holds, found by walking the alias
	 * edges: an edge relates its two sides, and also the same property fetched on them.
	 *
	 * @param list<array{string, Expr, string, Expr, string, TrinaryLogic}> $edges
	 * @return array<string, array{Expr, TrinaryLogic}>
	 */
	private function findObjectAliasClass(Expr $expr, array $edges): array
	{
		$edgesBySide = [];
		foreach ($edges as [, $a, $aKey, $b, $bKey, $certainty]) {
			$edgesBySide[$aKey][] = [$b, $certainty];
			$edgesBySide[$bKey][] = [$a, $certainty];
		}

		$exprKey = $this->getNodeKey($expr);
		$class = [$exprKey => [$expr, TrinaryLogic::createYes()]];
		$queue = [$class[$exprKey]];
		while (($item = array_shift($queue)) !== null) {
			[$member, $memberCertainty] = $item;
			foreach ($this->getPropertyFetchChainPrefixes($member, true) as $prefixKey => $depth) {
				if (!array_key_exists($prefixKey, $edgesBySide)) {
					continue;
				}
				$names = self::getPropertyFetchChainNames($member, $depth);
				foreach ($edgesBySide[$prefixKey] as [$other, $certainty]) {
					$aliased = $other;
					foreach ($names as $name) {
						$aliased = new PropertyFetch($aliased, $name);
					}
					$aliasedKey = $this->getNodeKey($aliased);
					if (array_key_exists($aliasedKey, $class)) {
						continue;
					}
					if (count($class) >= self::OBJECT_ALIAS_CLASS_LIMIT) {
						break 3;
					}
					$class[$aliasedKey] = [$aliased, $memberCertainty->and($certainty)];
					$queue[] = $class[$aliasedKey];
				}
			}
		}

		unset($class[$exprKey]);

		return $class;
	}

	/**
	 * What else changes when $expr is invalidated: when its value changes, the same property
	 * of the aliases of the object it is fetched on; when the object it holds may change,
	 * the aliases of that object and of every object reachable from it.
	 *
	 * @param list<array{string, Expr, string, Expr, string, TrinaryLogic}> $edges
	 * @return list<array{Expr, bool}> each with whether only what is fetched from it changes
	 */
	private function findObjectAliasInvalidationTargets(Expr $expr, bool $requireMoreCharacters, array $edges): array
	{
		$targets = [];
		if (!$requireMoreCharacters) {
			if ($expr instanceof PropertyFetch && $expr->name instanceof Node\Identifier) {
				foreach ($this->findObjectAliasClass($expr->var, $edges) as [$alias]) {
					$targets[] = [new PropertyFetch($alias, $expr->name), false];
				}
			}

			return $targets;
		}

		$visited = [$this->getNodeKey($expr) => true];
		$queue = [$expr];
		while (($object = array_shift($queue)) !== null) {
			$members = [$this->getNodeKey($object) => $object];
			foreach ($this->findObjectAliasClass($object, $edges) as $memberKey => [$member]) {
				$members[$memberKey] = $member;
				if (array_key_exists($memberKey, $visited)) {
					continue;
				}
				$visited[$memberKey] = true;
				$targets[] = [$member, true];
			}

			// objects held in properties of the changed object
			foreach ($edges as [, $a, $aKey, $b, $bKey]) {
				foreach ([[$a, $b, $bKey], [$b, $a, $aKey]] as [$side, $other, $otherKey]) {
					if (array_key_exists($otherKey, $visited)) {
						continue;
					}
					foreach (array_keys($this->getPropertyFetchChainPrefixes($side, false)) as $prefixKey) {
						if (!array_key_exists($prefixKey, $members)) {
							continue;
						}
						$visited[$otherKey] = true;
						$targets[] = [$other, true];
						$queue[] = $other;
						break;
					}
				}
			}
		}

		return $targets;
	}

	/**
	 * An alias edge dropped because one of its sides changed leaves the other side holding
	 * the old object; links it to another expression still holding that object, so a chain
	 * `$b = $a; $c = $a; $a = new C();` keeps `$b` and `$c` related.
	 *
	 * @param list<array{string, Expr, string, Expr, string, TrinaryLogic}> $edges the edges before the invalidation
	 * @param list<array{Expr, bool}> $targets the invalidated expressions, each with whether only what is fetched from it changed
	 */
	private function reconnectObjectAliases(array $edges, array $targets): self
	{
		$droppedEdges = [];
		foreach ($edges as $edge) {
			if (array_key_exists($edge[0], $this->expressionTypes)) {
				continue;
			}
			$droppedEdges[] = $edge;
		}
		if (count($droppedEdges) === 0) {
			return $this;
		}

		$targetKeys = [];
		foreach ($targets as [$target, $targetRequiresMoreCharacters]) {
			$targetKey = $this->getNodeKey($target);
			$targetKeys[$targetKey] = ($targetKeys[$targetKey] ?? true) && $targetRequiresMoreCharacters;
		}
		$changed = function (Expr $expr) use ($targetKeys): bool {
			foreach ($this->getPropertyFetchChainPrefixes($expr, true) as $prefixKey => $depth) {
				if (!array_key_exists($prefixKey, $targetKeys)) {
					continue;
				}
				if ($depth > 0 || !$targetKeys[$prefixKey]) {
					return true;
				}
			}

			return false;
		};

		$groups = [];
		foreach ($droppedEdges as [, $a, $aKey, $b, $bKey, $certainty]) {
			$aChanged = $changed($a);
			if ($aChanged === $changed($b)) {
				continue;
			}
			[$changedSide, $changedSideKey, $survivor] = $aChanged ? [$a, $aKey, $b] : [$b, $bKey, $a];
			$groups[$changedSideKey][0] = $changedSide;
			$groups[$changedSideKey][1][] = [$survivor, $certainty];
		}

		$scope = $this;
		foreach ($groups as [$changedSide, $survivors]) {
			$representative = null;
			foreach ($this->findObjectAliasClass($changedSide, $edges) as [$member, $memberCertainty]) {
				if ($changed($member)) {
					continue;
				}
				$representative = [$member, $memberCertainty];
				break;
			}
			if ($representative === null) {
				continue;
			}
			$representativeKey = $this->getNodeKey($representative[0]);
			foreach ($survivors as [$survivor, $certainty]) {
				if ($this->getNodeKey($survivor) === $representativeKey) {
					continue;
				}
				$scope = $scope->specifyObjectAlias($survivor, $representative[0], $certainty->and($representative[1]));
			}
		}

		return $scope;
	}

	/**
	 * @param array<string, true>|null $preservedPropertyNames
	 */
	private function invalidateExpressionWithoutAliases(Expr $expressionToInvalidate, bool $requireMoreCharacters, ?ClassReflection $invalidatingClass, bool $keepPropertyFetches, ?array $preservedPropertyNames, ?Type $writtenArrayKey): self
	{
		$exprStringToInvalidate = $this->getNodeKey($expressionToInvalidate);

		$result = ScopeOps::invalidateExpressionEntries(
			$this,
			$this->services->exprPrinter,
			$exprStringToInvalidate,
			$expressionToInvalidate,
			$requireMoreCharacters,
			$invalidatingClass,
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$keepPropertyFetches,
			$preservedPropertyNames,
			$writtenArrayKey,
		);
		if ($result === null) {
			return $this;
		}

		/** @var static */
		return ScopeOps::scopeWith(
			$this,
			$result[0],
			$result[1],
			$result[2],
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			[],
			$this->inFirstLevelStatement,
			$this->afterExtractCall,
		);
	}

	/** @internal called by ScopeOps */
	public function isPrivatePropertyOfDifferentClass(Expr $expr, ClassReflection $invalidatingClass): bool
	{
		if ($expr instanceof Expr\StaticPropertyFetch || $expr instanceof PropertyFetch) {
			// the invalidated call might return another object next time, and evaluating it here would invalidate again
			if ((new NodeFinder())->findFirstInstanceOf([$expr], Expr\CallLike::class) !== null) {
				return false;
			}

			$propertyReflection = $this->services->propertyReflectionFinder->findPropertyReflectionFromNode($expr, $this);
			if ($propertyReflection === null) {
				return false;
			}
			if (!$propertyReflection->isPrivate()) {
				return false;
			}
			return $propertyReflection->getDeclaringClass()->getName() !== $invalidatingClass->getName();
		}

		return false;
	}

	private function invalidateMethodsOnExpression(Expr $expressionToInvalidate): self
	{
		$result = ScopeOps::invalidateMethodsOnExpression(
			$this->services->exprPrinter,
			$this->getNodeKey($expressionToInvalidate),
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
		);
		if ($result === null) {
			return $this;
		}

		/** @var static */
		return ScopeOps::scopeWith(
			$this,
			$result[0],
			$result[1],
			$result[2],
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			[],
			$this->inFirstLevelStatement,
			$this->afterExtractCall,
		);
	}

	/**
	 * Certainty change for applySpecifiedTypes():
	 * it keeps the type already held for the expression instead of re-reading it
	 * via getType(). getType() only reports the type of Yes-certainty holders, so
	 * for a maybe-defined variable it broadens to the original type - which would
	 * overwrite a co-applied narrowing (e.g. isset's $a -> null in the else branch).
	 */
	private function setExpressionCertaintyKeepingType(Expr $expr, TrinaryLogic $certainty): self
	{
		$exprString = $this->getNodeKey($expr);
		if (!array_key_exists($exprString, $this->expressionTypes)) {
			throw new ShouldNotHappenException();
		}

		$exprType = $this->expressionTypes[$exprString]->getType();
		$nativeType = array_key_exists($exprString, $this->nativeExpressionTypes)
			? $this->nativeExpressionTypes[$exprString]->getType()
			: $exprType;

		return $this->specifyExpressionType(
			$expr,
			$exprType,
			$nativeType,
			$certainty,
		);
	}

	/**
	 * A union narrowed by a value at an offset that is not null, so the offset
	 * is there, without the arrays whose values cannot be that value:
	 * `list<array{key: string}>|array<stdClass>` after `is_array($a[$k])` is
	 * `list<array{key: string}>`.
	 */
	private static function removeArraysWithoutOffsetValueType(Type $varType, Type $dimType, Type $offsetValueType): Type
	{
		if (!$varType instanceof UnionType || $varType instanceof BenevolentUnionType || $varType instanceof TemplateType) {
			return $varType;
		}

		$types = $varType->getTypes();
		$kept = [];
		foreach ($types as $member) {
			if ($member->isArray()->yes() && $offsetValueType->isSuperTypeOf($member->getOffsetValueType($dimType))->no()) {
				continue;
			}
			$kept[] = $member;
		}
		if ($kept === [] || count($kept) === count($types)) {
			return $varType;
		}

		$keptType = TypeCombinator::union(...$kept);

		// null does not have the value either
		return $keptType->isNull()->yes() ? $varType : $keptType;
	}

	/**
	 * Narrows a key with a few known values to the ones whose value in the
	 * constant array can be the value at the offset: `$types[$type]['class']`
	 * narrowed to `'A'` narrows `$type` to the keys of `$types` whose `class`
	 * is `'A'`.
	 */
	private function narrowKeyToOffsetsWithValueType(Expr $dim, Type $varType, Type $offsetValueType): void
	{
		if ($varType->isConstantArray()->no()) {
			return;
		}
		$keys = $this->getScopeStateType($dim)->getFiniteTypes();
		if (count($keys) < 2 || count($keys) > self::OFFSET_KEYS_LIMIT) {
			return;
		}
		$matchingKeys = [];
		foreach ($keys as $key) {
			$arrayKey = $key->toArrayKey();
			if (
				$varType->hasOffsetValueType($arrayKey)->no()
				|| $offsetValueType->isSuperTypeOf($varType->getOffsetValueType($arrayKey))->no()
			) {
				continue;
			}
			$matchingKeys[] = $key;
		}
		if ($matchingKeys === [] || count($matchingKeys) === count($keys)) {
			return;
		}

		$this->specifyExpressionTypeInPlace($dim, TypeCombinator::union(...$matchingKeys), $this->getScopeStateNativeType($dim), TrinaryLogic::createYes());
	}

	/**
	 * Returns true when the type is a large union with intersection
	 * members that carry HasOffsetValueType — a sign of combinatorial
	 * growth from successive array|object offset access patterns.
	 * Operating on such types is expensive and should be skipped.
	 */
	private function isComplexUnionType(Type $type): bool
	{
		if (!$type instanceof UnionType) {
			return false;
		}
		$types = $type->getTypes();
		if (count($types) <= self::COMPLEX_UNION_TYPE_MEMBER_LIMIT) {
			return false;
		}
		foreach ($types as $member) {
			if (!$member instanceof IntersectionType) {
				continue;
			}
			foreach ($member->getTypes() as $innerType) {
				if ($innerType instanceof HasOffsetValueType) {
					return true;
				}
			}
		}
		return false;
	}

	public function addTypeToExpression(Expr $expr, Type $type): self
	{
		$originalExprType = $this->getScopeStateType($expr);
		if ($this->isComplexUnionType($originalExprType)) {
			return $this;
		}

		$nativeType = $this->getScopeStateNativeType($expr);

		if ($originalExprType->equals($nativeType)) {
			$newType = TypeCombinator::intersect($type, $originalExprType);
			return $this->specifyExpressionType($expr, $newType, $newType, TrinaryLogic::createYes());
		}

		return $this->specifyExpressionType(
			$expr,
			TypeCombinator::intersect($type, $originalExprType),
			TypeCombinator::intersect($type, $nativeType),
			TrinaryLogic::createYes(),
		);
	}

	public function removeTypeFromExpression(Expr $expr, Type $typeToRemove): self
	{
		if ($typeToRemove instanceof NeverType) {
			return $this;
		}

		$exprType = $this->getScopeStateType($expr);
		if ($exprType instanceof NeverType) {
			return $this;
		}

		if ($this->isComplexUnionType($exprType)) {
			return $this;
		}

		return $this->specifyExpressionType(
			$expr,
			TypeCombinator::remove($exprType, $typeToRemove),
			TypeCombinator::remove($this->getScopeStateNativeType($expr), $typeToRemove),
			TrinaryLogic::createYes(),
		);
	}

	/**
	 * @api
	 */
	public function filterByTruthyValue(Expr $expr): self
	{
		$specifiedTypes = $this->services->typeSpecifier->specifyTypesInCondition($this, $expr, TypeSpecifierContext::createTruthy());
		if ($specifiedTypes->isEquality() && $this->getType($expr)->isBoolean()->yes()) {
			$specifiedTypes = $specifiedTypes->unionWith(
				$this->services->typeSpecifier->create($expr, new ConstantBooleanType(true), TypeSpecifierContext::createTrue(), $this),
			);
		}

		return $this->applySpecifiedTypes($specifiedTypes);
	}

	/**
	 * @api
	 */
	public function filterByFalseyValue(Expr $expr): self
	{
		$specifiedTypes = $this->services->typeSpecifier->specifyTypesInCondition($this, $expr, TypeSpecifierContext::createFalsey());
		if ($specifiedTypes->isEquality() && $this->getType($expr)->isBoolean()->yes()) {
			$specifiedTypes = $specifiedTypes->unionWith(
				$this->services->typeSpecifier->create($expr, new ConstantBooleanType(false), TypeSpecifierContext::createTrue(), $this),
			);
		}

		return $this->applySpecifiedTypes($specifiedTypes);
	}

	/**
	 * Applies computed narrowing to this scope.
	 *
	 * The types inside SpecifiedTypes were already computed from ExpressionResults
	 * by the specifyTypesCallback of an ExprHandler. This method must never call
	 * Scope::getType() - it only combines the given types with already-tracked
	 * expression type holders.
	 *
	 * Tracked comparison verdicts whose operands this narrowing changed are
	 * then specified again on the narrowed scope (respecifyRelationalFacts()),
	 * so `if ($b > 0) { if ($a === $b) … }` and the reverse order narrow `$a`
	 * the same way.
	 *
	 * @return static
	 */
	public function applySpecifiedTypes(SpecifiedTypes $specifiedTypes): self
	{
		[$scope, $changedExpressions] = $this->applySpecifiedTypesBatch($specifiedTypes);
		[$scope, $changedExpressions] = $scope->narrowExpressionsHoldingSameValue($this, $changedExpressions);
		for ($round = 0; $changedExpressions !== [] && $round < self::RELATIONAL_FACT_ROUNDS_LIMIT; $round++) {
			$factTypes = $scope->respecifyRelationalFacts($changedExpressions);
			if ($factTypes === null) {
				break;
			}
			[$scope, $changedExpressions] = $scope->applySpecifiedTypesBatch($factTypes);
			[$scope, $changedExpressions] = $scope->narrowExpressionsHoldingSameValue($this, $changedExpressions);
		}

		return $scope;
	}

	/**
	 * A narrowing of one variable or property narrows its value, so every other one holding it.
	 *
	 * @param array<string, ExpressionTypeHolder> $changedExpressions
	 * @return array{static, array<string, ExpressionTypeHolder>} also $changedExpressions with the expressions narrowed here
	 */
	private function narrowExpressionsHoldingSameValue(self $before, array $changedExpressions): array
	{
		if ($changedExpressions === []) {
			return [$this, $changedExpressions];
		}

		$narrowedStrings = [];
		foreach ($this->expressionTypes as $exprString => $holder) {
			$valueId = $holder->getValueId();
			if ($valueId === null) {
				continue;
			}
			$holderBefore = $before->expressionTypes[$exprString] ?? null;
			if ($holderBefore === $holder || ($holderBefore !== null && $holderBefore->equalTypes($holder))) {
				continue;
			}
			$narrowedStrings[$valueId][] = $exprString;
		}
		if ($narrowedStrings === []) {
			return [$this, $changedExpressions];
		}

		$groups = [];
		foreach ($this->expressionTypes as $exprString => $holder) {
			$valueId = $holder->getValueId();
			if ($valueId === null || !isset($narrowedStrings[$valueId])) {
				continue;
			}
			$groups[$valueId][] = $exprString;
		}

		$scope = $this;
		$specifiedExpressions = [];
		foreach ($groups as $valueId => $group) {
			foreach ($narrowedStrings[$valueId] as $narrowedString) {
				$narrowed = $this->expressionTypes[$narrowedString];
				$narrowedNative = $this->nativeExpressionTypes[$narrowedString] ?? $narrowed;
				foreach ($group as $exprString) {
					$holder = $scope->expressionTypes[$exprString];
					if ($exprString === $narrowedString || $holder->equalTypes($narrowed)) {
						continue;
					}
					$type = self::intersectKeepingNarrower($holder->getType(), $narrowed->getType());
					if ($type->equals($holder->getType())) {
						continue;
					}
					if ($scope === $this) {
						$scope = $this->openSpecificationScope();
					}
					$nativeType = isset($scope->nativeExpressionTypes[$exprString])
						? self::intersectKeepingNarrower($scope->nativeExpressionTypes[$exprString]->getType(), $narrowedNative->getType())
						: $type;
					$scope->specifyExpressionTypeInPlace($holder->getExpr(), $type, $nativeType, TrinaryLogic::createYes());
					$specifiedExpressions[$exprString] = $scope->expressionTypes[$exprString];
				}
			}
		}
		if ($specifiedExpressions === []) {
			return [$this, $changedExpressions];
		}

		/** @var static $scope */
		$scope = $scope->processConditionalExpressionsAfterSpecifying($specifiedExpressions);

		return [$scope, $specifiedExpressions + $changedExpressions];
	}

	/** Intersecting each part of two unions can lose what the narrower one knows, so it is kept as it is. */
	private static function intersectKeepingNarrower(Type $type, Type $narrowedType): Type
	{
		if ($type->isSuperTypeOf($narrowedType)->yes()) {
			return $narrowedType;
		}
		if ($narrowedType->isSuperTypeOf($type)->yes()) {
			return $type;
		}

		return TypeCombinator::intersect($type, $narrowedType);
	}

	/**
	 * The narrowing of the tracked comparison verdicts that read a changed
	 * expression, specified again on this scope - the comparison's handler
	 * decides what the verdict implies for the other operand now.
	 *
	 * @param array<string, ExpressionTypeHolder> $changedExpressions
	 */
	private function respecifyRelationalFacts(array $changedExpressions): ?SpecifiedTypes
	{
		$factTypes = null;
		foreach ($this->expressionTypes as $factString => $factHolder) {
			$fact = $factHolder->getExpr();
			if (!BinaryOpHandler::isRelationalComparison($fact) || !$factHolder->getCertainty()->yes()) {
				continue;
			}
			$factString = (string) $factString; // @phpstan-ignore cast.useless
			if (array_key_exists($factString, $changedExpressions)) {
				continue;
			}
			$verdict = $factHolder->getType();
			if ($verdict->isTrue()->yes()) {
				$context = TypeSpecifierContext::createTruthy();
			} elseif ($verdict->isFalse()->yes()) {
				$context = TypeSpecifierContext::createFalsey();
			} else {
				continue;
			}

			// a read's key is part of the verdict's key
			$mayReadChanged = false;
			foreach (array_keys($changedExpressions) as $changedString) {
				if (str_contains($factString, (string) $changedString)) { // @phpstan-ignore cast.useless
					$mayReadChanged = true;
					break;
				}
			}
			if (!$mayReadChanged) {
				continue;
			}

			$sideChanged = [];
			foreach ([$fact->left, $fact->right] as $side) {
				$reads = BinaryOpHandler::getRelatableReads($side);
				if ($reads === null) {
					continue 2;
				}
				$changed = false;
				foreach ($reads as $read) {
					if (array_key_exists($this->getNodeKey($read), $changedExpressions)) {
						$changed = true;
						break;
					}
				}
				$sideChanged[] = $changed;
			}
			if (!$sideChanged[0] && !$sideChanged[1]) {
				continue;
			}

			// the verdict itself would decide the comparison, and a decided
			// comparison narrows nothing
			$evaluationScope = $this->openSpecificationScope();
			unset($evaluationScope->expressionTypes[$factString], $evaluationScope->nativeExpressionTypes[$factString]);
			$specified = $this->services->container->getByType(NodeScopeResolver::class)
				->processExprOnDemand($fact, $evaluationScope, new ExpressionResultStorage())
				->getSpecifiedTypes($context, $this->nativeTypesPromoted)
				->removeExpr($factString);
			// an operand learns nothing new from an unchanged other side
			if ($sideChanged[0] !== $sideChanged[1]) {
				$specified = $specified->removeExpr($this->getNodeKey($sideChanged[0] ? $fact->left : $fact->right));
			}
			$factTypes = $factTypes === null ? $specified : $factTypes->unionWith($specified);
		}

		return $factTypes;
	}

	/**
	 * Applies one batch; also returns the expressions whose tracked type it changed.
	 *
	 * @return array{static, array<string, ExpressionTypeHolder>}
	 */
	private function applySpecifiedTypesBatch(SpecifiedTypes $specifiedTypes): array
	{
		// deferred augments see this scope's pre-application state - the
		// application point of the narrowing; their entries join this batch
		$pendingAugments = $specifiedTypes->getDeferredAugments();
		while ($pendingAugments !== []) {
			$augment = array_shift($pendingAugments);
			$augmentTypes = $augment->evaluate($this);
			if ($augmentTypes === null) {
				continue;
			}

			foreach ($augmentTypes->getDeferredAugments() as $nestedAugment) {
				$pendingAugments[] = $nestedAugment;
			}
			$specifiedTypes = $specifiedTypes->unionWith($augmentTypes);
		}

		$typeSpecifications = [];
		foreach ($specifiedTypes->getSureTypes() as $exprString => [$expr, $type]) {
			if ($expr instanceof Node\Scalar || $expr instanceof Array_ || $expr instanceof Expr\UnaryMinus && $expr->expr instanceof Node\Scalar) {
				continue;
			}
			$typeSpecifications[] = [
				'sure' => true,
				'exprString' => (string) $exprString,
				'expr' => $expr,
				'type' => $type,
			];
		}
		foreach ($specifiedTypes->getSureNotTypes() as $exprString => [$expr, $type]) {
			if ($expr instanceof Node\Scalar || $expr instanceof Array_ || $expr instanceof Expr\UnaryMinus && $expr->expr instanceof Node\Scalar) {
				continue;
			}
			$typeSpecifications[] = [
				'sure' => false,
				'exprString' => (string) $exprString,
				'expr' => $expr,
				'type' => $type,
			];
		}
		foreach ($specifiedTypes->getAlternativeTypes() as $exprString => [$expr, $terms]) {
			if ($expr instanceof Node\Scalar || $expr instanceof Array_ || $expr instanceof Expr\UnaryMinus && $expr->expr instanceof Node\Scalar) {
				continue;
			}
			$typeSpecifications[] = [
				'sure' => true,
				'exprString' => (string) $exprString,
				'expr' => $expr,
				'terms' => $terms,
			];
		}

		usort($typeSpecifications, static function (array $a, array $b): int {
			$length = strlen($a['exprString']) - strlen($b['exprString']);
			if ($length !== 0) {
				return $length;
			}

			return $b['sure'] - $a['sure']; // @phpstan-ignore minus.leftNonNumeric, minus.rightNonNumeric
		});

		$scope = $this;
		// one unpublished working copy takes all in-place specifications of the
		// batch; operations that go through other scope derivations publish it
		// and a fresh copy opens on the next specification
		$scopeIsWorkingCopy = false;
		$specifiedExpressions = [];
		foreach ($typeSpecifications as $typeSpecification) {
			$expr = $typeSpecification['expr'];
			$exprString = $typeSpecification['exprString'];

			if ($expr instanceof IssetExpr) {
				$issetExpr = $expr;
				$expr = $issetExpr->getExpr();

				if ($typeSpecification['sure']) {
					$scope = $scope->setExpressionCertaintyKeepingType(
						$expr,
						TrinaryLogic::createMaybe(),
					);
				} else {
					$scope = $scope->unsetExpression($expr);
				}
				$scopeIsWorkingCopy = false;

				continue;
			}

			if (
				!$typeSpecification['sure']
				&& $expr instanceof Variable && is_string($expr->name)
				&& $scope->hasVariableType($expr->name)->no()
			) {
				// removing type from a certainly-undefined variable cannot make
				// it defined; a sure specification (e.g. is_string($a)) still can -
				// the condition can only hold for a defined variable
				continue;
			}

			// only Yes-certainty holders hold the current type of the expression -
			// a Maybe-certainty holder holds the when-defined type (e.g. after
			// merging a branch where the expression was never assigned), which
			// the certainty-aware Scope::getType() of the old world never returned
			$trackedType = null;
			$trackedNativeType = null;
			if (
				array_key_exists($exprString, $scope->expressionTypes)
				&& $scope->expressionTypes[$exprString]->getCertainty()->yes()
			) {
				$trackedType = $scope->expressionTypes[$exprString]->getType();
			}
			if (
				array_key_exists($exprString, $scope->nativeExpressionTypes)
				&& $scope->nativeExpressionTypes[$exprString]->getCertainty()->yes()
			) {
				$trackedNativeType = $scope->nativeExpressionTypes[$exprString]->getType();
			}
			if ($trackedType === null) {
				$currentTypes = $scope->getCurrentTypesOfSpecifiedExpr($expr, $this);
				if ($currentTypes !== null) {
					if ($scope->isComplexUnionType($currentTypes[0])) {
						continue;
					}

					$trackedType = $currentTypes[0];
					$trackedNativeType ??= $currentTypes[1];
				}
			} elseif (!$specifiedTypes->shouldOverwrite() && $scope->isComplexUnionType($trackedType)) {
				// mirrors addTypeToExpression()/removeTypeFromExpression(): narrowing
				// a combinatorially-grown offset union doubles it with every isset()-
				// style check and gets skipped (overwrites assign, they never narrow)
				continue;
			}

			if (isset($typeSpecification['terms'])) {
				// an alternative-form entry: the union over its terms of
				// `(sure and current) minus subtract`, evaluated here at the
				// application point - the deferred descendant of the old
				// SpecifiedTypes::normalize(). The sure type is intersected with
				// the current one before the subtraction and the union: a sure
				// type can be an accessory type alone, as non-empty-array, which
				// means something only intersected with a type it refines
				$evaluate = static function (?Type $current) use ($typeSpecification): ?Type {
					$parts = [];
					foreach ($typeSpecification['terms'] as [$sure, $subtract]) {
						if ($sure === null) {
							$base = $current;
						} elseif ($current === null) {
							$base = $sure;
						} else {
							$base = TypeCombinator::intersect($sure, $current);
						}
						if ($base === null) {
							return null;
						}
						$parts[] = $subtract !== null ? TypeCombinator::remove($base, $subtract) : $base;
					}

					return TypeCombinator::union(...$parts);
				};
				$evaluated = $evaluate($trackedType);
				if ($evaluated === null) {
					// a current-type-dependent term with no known current type -
					// nothing sound to specify (mirrors the sure-not behaviour)
					continue;
				}
				$evaluatedNative = $evaluate($trackedNativeType ?? $trackedType) ?? $evaluated;

				$newType = $trackedType !== null ? TypeCombinator::intersect($evaluated, $trackedType) : $evaluated;
				$newNativeType = $trackedNativeType !== null ? TypeCombinator::intersect($evaluatedNative, $trackedNativeType) : $evaluatedNative;
				if (!$this->isSpecifyExpressionTypeNoop($expr, $newType)) {
					if (!$scopeIsWorkingCopy) {
						$scope = $scope->openSpecificationScope();
						$scopeIsWorkingCopy = true;
					}
					$scope->specifyExpressionTypeInPlace($expr, $newType, $newNativeType, TrinaryLogic::createYes(), $trackedType, $trackedNativeType);
				}

				$holderType = array_key_exists($exprString, $scope->expressionTypes)
					? $scope->expressionTypes[$exprString]->getType()
					: $newType;
				$specifiedExpressions[$exprString] = ExpressionTypeHolder::createYes($expr, $holderType);
				continue;
			}

			$type = $typeSpecification['type'];
			if ($typeSpecification['sure']) {
				if ($specifiedTypes->shouldOverwrite()) {
					$scope = $scope->overwriteExpression($expr, $type, $type);
					$scopeIsWorkingCopy = false;
				} else {
					$newType = $trackedType !== null ? TypeCombinator::intersect($type, $trackedType) : $type;
					$newNativeType = $trackedNativeType !== null ? TypeCombinator::intersect($type, $trackedNativeType) : $type;
					if (!$this->isSpecifyExpressionTypeNoop($expr, $newType)) {
						if (!$scopeIsWorkingCopy) {
							$scope = $scope->openSpecificationScope();
							$scopeIsWorkingCopy = true;
						}
						$scope->specifyExpressionTypeInPlace($expr, $newType, $newNativeType, TrinaryLogic::createYes(), $trackedType, $trackedNativeType);
					}
				}
			} else {
				if ($type instanceof NeverType || $trackedType instanceof NeverType) {
					continue;
				}
				$newType = $trackedType !== null ? TypeCombinator::remove($trackedType, $type) : null;
				if ($newType === null) {
					// the expression is not tracked - there is nothing to subtract from
					continue;
				}
				$newNativeType = $trackedNativeType !== null ? TypeCombinator::remove($trackedNativeType, $type) : $newType;
				if (!$this->isSpecifyExpressionTypeNoop($expr, $newType)) {
					if (!$scopeIsWorkingCopy) {
						$scope = $scope->openSpecificationScope();
						$scopeIsWorkingCopy = true;
					}
					$scope->specifyExpressionTypeInPlace($expr, $newType, $newNativeType, TrinaryLogic::createYes(), $trackedType, $trackedNativeType);
				}
			}

			$holderType = array_key_exists($exprString, $scope->expressionTypes)
				? $scope->expressionTypes[$exprString]->getType()
				: $type;
			$specifiedExpressions[$exprString] = ExpressionTypeHolder::createYes($expr, $holderType);
		}

		// narrowing an offset narrows the array and the key it is read through
		// in place - conditional expressions on them hold for their new types too,
		// but only the specified expressions count as changed by the batch
		$matchedExpressions = $specifiedExpressions;
		foreach ($specifiedExpressions as $specifiedHolder) {
			for ($fetch = $specifiedHolder->getExpr(); $fetch instanceof Expr\ArrayDimFetch; $fetch = $fetch->var) {
				foreach ([$fetch->var, $fetch->dim] as $part) {
					if ($part === null || $part instanceof Node\Scalar) {
						continue;
					}
					$partString = $scope->getNodeKey($part);
					if (
						array_key_exists($partString, $matchedExpressions)
						|| !array_key_exists($partString, $scope->expressionTypes)
						|| (
							array_key_exists($partString, $this->expressionTypes)
							&& $this->expressionTypes[$partString]->equals($scope->expressionTypes[$partString])
						)
					) {
						continue;
					}
					$matchedExpressions[$partString] = $scope->expressionTypes[$partString];
				}
			}
		}

		$scope = $scope->processConditionalExpressionsAfterSpecifying($matchedExpressions);

		$newConditionalExpressionHolders = $specifiedTypes->getNewConditionalExpressionHolders();
		foreach ($specifiedTypes->getConditionalExpressionHolderRecipes() as $recipe) {
			// the recipes' state-dependent math runs here, against this scope's
			// pre-application state - the application point of the narrowing
			foreach ($recipe->evaluate($this) as $exprString => $recipeHolders) {
				foreach ($recipeHolders as $key => $holder) {
					$newConditionalExpressionHolders[$exprString][$key] = $holder;
				}
			}
		}

		$result = $scope->scopeFactory->create(
			$scope->context,
			$scope->isDeclareStrictTypes(),
			$scope->getFunction(),
			$scope->getNamespace(),
			$scope->expressionTypes,
			$scope->nativeExpressionTypes,
			$this->mergeConditionalExpressions($newConditionalExpressionHolders, $scope->conditionalExpressions),
			$scope->inClosureBindScopeClasses,
			$scope->anonymousFunctionReflection,
			$scope->inFirstLevelStatement,
			$scope->currentlyAssignedExpressions,
			$scope->currentlyAllowedUndefinedExpressions,
			$scope->inFunctionCallsStack,
			$scope->afterExtractCall,
			$scope->parentScope,
			$scope->nativeTypesPromoted,
			$scope->templateArgumentFrame,
			$scope->templateArgumentConstraints,
		);

		$changedExpressions = [];
		foreach ($specifiedExpressions as $exprString => $holder) {
			if (
				array_key_exists($exprString, $this->expressionTypes)
				&& $this->expressionTypes[$exprString]->getCertainty()->yes()
				&& $this->expressionTypes[$exprString]->getType()->equals($holder->getType())
			) {
				continue;
			}
			$changedExpressions[$exprString] = $holder;
		}
		// the consequences of the conditional expressions the batch matched
		// change tracked types too
		foreach (array_keys($this->conditionalExpressions) as $exprString) {
			$exprString = (string) $exprString; // @phpstan-ignore cast.useless
			if (
				array_key_exists($exprString, $changedExpressions)
				|| !array_key_exists($exprString, $result->expressionTypes)
			) {
				continue;
			}
			$holder = $result->expressionTypes[$exprString];
			if (
				array_key_exists($exprString, $this->expressionTypes)
				&& $this->expressionTypes[$exprString]->equals($holder)
			) {
				continue;
			}
			$changedExpressions[$exprString] = $holder;
		}

		/** @var static $result */
		return [$result, $changedExpressions];
	}

	/**
	 * Matches already-registered conditional expressions against the just-specified
	 * expression type holders and applies the matching consequences.
	 *
	 * Mutates and returns $this - only to be called on an intermediate scope
	 * that is about to be rebuilt through the scope factory.
	 *
	 * @param array<string, ExpressionTypeHolder> $specifiedExpressions
	 */
	private function processConditionalExpressionsAfterSpecifying(array $specifiedExpressions): self
	{
		$scope = $this;
		[$conditions] = ScopeOps::matchConditionalExpressions($scope->conditionalExpressions, $specifiedExpressions);

		foreach ($conditions as $conditionalExprString => $expressions) {
			$certainty = TrinaryLogic::lazyExtremeIdentity($expressions, static fn (ConditionalExpressionHolder $holder) => $holder->getTypeHolder()->getCertainty());
			if ($certainty->no()) {
				unset($scope->expressionTypes[$conditionalExprString]);
			} else {
				if (!array_key_exists($conditionalExprString, $scope->expressionTypes)) {
					if (count($expressions) === 1) {
						$scope->expressionTypes[$conditionalExprString] = $expressions[0]->getTypeHolder()->withValueId(null);
						continue;
					}
				} elseif ($scope->expressionTypes[$conditionalExprString]->getType() instanceof NeverType) {
					// the expression is already never (an unreachable branch) and no
					// consequent narrows it further - skip intersecting them
					$scope->expressionTypes[$conditionalExprString] = $scope->expressionTypes[$conditionalExprString]->narrow(
						$scope->expressionTypes[$conditionalExprString]->getExpr(),
						$scope->expressionTypes[$conditionalExprString]->getType(),
						TrinaryLogic::maxMin($scope->expressionTypes[$conditionalExprString]->getCertainty(), $certainty),
					);
					continue;
				}

				$type = $expressions[0]->getTypeHolder()->getType();
				for ($i = 1, $count = count($expressions); $i < $count; $i++) {
					$type = TypeCombinator::intersect($type, $expressions[$i]->getTypeHolder()->getType());
				}

				if (array_key_exists($conditionalExprString, $scope->expressionTypes)) {
					$scope->expressionTypes[$conditionalExprString] = $scope->expressionTypes[$conditionalExprString]->narrow(
						$scope->expressionTypes[$conditionalExprString]->getExpr(),
						self::intersectKeepingNarrower($scope->expressionTypes[$conditionalExprString]->getType(), $type),
						TrinaryLogic::maxMin($scope->expressionTypes[$conditionalExprString]->getCertainty(), $certainty),
					);
				} else {
					$holder = $expressions[0]->getTypeHolder();
					$scope->expressionTypes[$conditionalExprString] = new ExpressionTypeHolder($holder->getExpr(), $type, $holder->getCertainty());
				}
			}
		}

		return $scope;
	}

	/**
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	public function getConditionalExpressions(): array
	{
		return $this->conditionalExpressions;
	}

	/**
	 * @param ConditionalExpressionHolder[] $conditionalExpressionHolders
	 */
	public function addConditionalExpressions(string $exprString, array $conditionalExpressionHolders): self
	{
		$conditionalExpressions = $this->conditionalExpressions;
		// Merge rather than overwrite: multiple independent holders can target the same
		// expression (e.g. `$xIsA = $x instanceof A && $y instanceof A` stores a holder
		// for `$x` keyed on `$xIsA`; later `$yIsA = $y instanceof A && $x instanceof A`
		// stores another holder for the same target `$x` keyed on `$yIsA`). Replacing
		// the existing entry here would throw away the earlier binding, breaking
		// narrowing inside later `if ($xIsA) { … }` inside `if ($xIsA || $yIsA)`.
		// Holder keys (`getKey()`) disambiguate identical entries so we still dedupe.
		$existing = $conditionalExpressions[$exprString] ?? [];
		foreach ($conditionalExpressionHolders as $holder) {
			$existing[$holder->getKey()] = $holder;
		}
		$conditionalExpressions[$exprString] = $existing;

		/** @var static */
		return ScopeOps::scopeWith(
			$this,
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$conditionalExpressions,
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			$this->inFirstLevelStatement,
			$this->afterExtractCall,
		);
	}

	public function exitFirstLevelStatements(): self
	{
		if (!$this->inFirstLevelStatement) {
			return $this;
		}

		if ($this->scopeOutOfFirstLevelStatement !== null) {
			return $this->scopeOutOfFirstLevelStatement;
		}

		/** @var static $scope */
		$scope = ScopeOps::scopeWith(
			$this,
			$this->expressionTypes,
			$this->nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->currentlyAssignedExpressions,
			$this->currentlyAllowedUndefinedExpressions,
			$this->inFunctionCallsStack,
			false,
			$this->afterExtractCall,
		);
		$scope->resolvedTypes = $this->resolvedTypes;
		$this->scopeOutOfFirstLevelStatement = $scope;

		return $scope;
	}

	/** @api */
	public function isInFirstLevelStatement(): bool
	{
		return $this->inFirstLevelStatement;
	}

	/**
	 * $joinsIterations marks a join of states from different loop iterations,
	 * such as a loop head joining the back edge with the loop's entry.
	 * $branchedFrom is the scope both merged states branched from: a conditional
	 * expression one branch gained since then survives the merge, widened by the
	 * other branch's state of its target.
	 */
	public function mergeWith(?self $otherScope, bool $preserveVacuousConditionals = false, bool $joinsIterations = false, ?self $branchedFrom = null): self
	{
		if ($otherScope === null || $otherScope === $this) {
			return $this;
		}

		$merged = $this->mergeWithVariableState($otherScope, $preserveVacuousConditionals, $joinsIterations, $branchedFrom)->addTemplateArgumentConstraints($otherScope->getTemplateArgumentConstraints());
		if (
			$merged->templateArgumentConstraints === null
			|| $merged->templateArgumentFrame === null
			|| !$merged->templateArgumentFrame->isObservingClosures()
		) {
			return $merged;
		}

		return $merged->addTemplateArgumentConstraints($merged->collectAbsorbedClosures($this, $otherScope));
	}

	/**
	 * A side of a merge that did not write the offset an OffsetWriteBaseExpr is about
	 * holds that offset in its current container, so its current container is what the
	 * next write to the offset goes into. Without it, the remembered container would
	 * only be maybe-tracked after the merge and the next write would keep the value the
	 * offset held after the write on the other side, as in
	 * `if (!isset($a[$k])) { $a[$k] = []; } $a[$k][] = $v;`.
	 *
	 * @param array<string, true> $differingKeys
	 * @param array<string, ExpressionTypeHolder> $ourTypes
	 * @param array<string, ExpressionTypeHolder> $theirTypes
	 * @param array<string, ExpressionTypeHolder> $ourNativeTypes
	 * @param array<string, ExpressionTypeHolder> $theirNativeTypes
	 * @return array<string, true> the keys of the completed ones
	 */
	private function completeOffsetWriteBases(array $differingKeys, array &$ourTypes, array &$theirTypes, array &$ourNativeTypes, array &$theirNativeTypes): array
	{
		$completed = [];
		foreach (array_keys($differingKeys) as $exprString) {
			if (!str_starts_with($exprString, '__phpstanOffsetWriteBase(')) {
				continue;
			}

			if (isset($ourTypes[$exprString])) {
				if (isset($theirTypes[$exprString])) {
					continue;
				}
				if ($this->completeOffsetWriteBase($exprString, $ourTypes[$exprString], $theirTypes, $theirNativeTypes)) {
					$completed[$exprString] = true;
				}
			} elseif (isset($theirTypes[$exprString])) {
				if ($this->completeOffsetWriteBase($exprString, $theirTypes[$exprString], $ourTypes, $ourNativeTypes)) {
					$completed[$exprString] = true;
				}
			}
		}

		return $completed;
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $types
	 * @param array<string, ExpressionTypeHolder> $nativeTypes
	 */
	private function completeOffsetWriteBase(string $exprString, ExpressionTypeHolder $holder, array &$types, array &$nativeTypes): bool
	{
		$writeBaseExpr = $holder->getExpr();
		if (!$writeBaseExpr instanceof OffsetWriteBaseExpr) {
			return false;
		}

		$containerKey = $this->getNodeKey($writeBaseExpr->getDimFetch()->var);
		$containerHolder = $types[$containerKey] ?? null;
		$containerNativeHolder = $nativeTypes[$containerKey] ?? null;
		if ($containerHolder === null || $containerNativeHolder === null || !$containerHolder->getCertainty()->yes() || !$containerNativeHolder->getCertainty()->yes()) {
			return false;
		}

		$types[$exprString] = ExpressionTypeHolder::createYes($writeBaseExpr, $containerHolder->getType());
		$nativeTypes[$exprString] = ExpressionTypeHolder::createYes($writeBaseExpr, $containerNativeHolder->getType());

		return true;
	}

	/**
	 * The closures a variable held on one side of a merge and the merged
	 * variable lost - see ClosureSignatureInference::collectAbsorbed().
	 */
	private function collectAbsorbedClosures(self $ours, self $theirs): ?TemplateArgumentConstraints
	{
		$constraints = null;
		foreach ($this->expressionTypes as $key => $holder) {
			foreach ([$ours->expressionTypes[$key] ?? null, $theirs->expressionTypes[$key] ?? null] as $sideHolder) {
				if ($sideHolder === null || $sideHolder === $holder || $sideHolder->getType() === $holder->getType()) {
					continue;
				}
				$absorbed = ClosureSignatureInference::collectAbsorbed($sideHolder->getType(), $holder->getType());
				if ($absorbed->isEmpty()) {
					continue;
				}
				$constraints = $constraints === null ? $absorbed : $constraints->merge($absorbed);
			}
		}

		return $constraints;
	}

	private function mergeWithVariableState(?self $otherScope, bool $preserveVacuousConditionals, bool $joinsIterations, ?self $branchedFrom): self
	{
		if ($otherScope === null || $this === $otherScope) {
			return $this;
		}
		$ourExpressionTypes = $this->expressionTypes;
		$theirExpressionTypes = $otherScope->expressionTypes;

		$ourNativeExpressionTypes = $this->nativeExpressionTypes;
		$theirNativeExpressionTypes = $otherScope->nativeExpressionTypes;

		$differingExpressionKeys = [];
		$joinedValueIds = [];
		$mergedExpressionTypes = ScopeOps::mergeVariableHolders($ourExpressionTypes, $theirExpressionTypes, $differingExpressionKeys, $joinedValueIds);
		$completedKeys = $this->completeOffsetWriteBases($differingExpressionKeys, $ourExpressionTypes, $theirExpressionTypes, $ourNativeExpressionTypes, $theirNativeExpressionTypes);
		if ($completedKeys !== []) {
			// the holders merge one key at a time, so only the completed ones merge again
			$completedDifferingKeys = [];
			foreach (ScopeOps::mergeVariableHolders(array_intersect_key($ourExpressionTypes, $completedKeys), array_intersect_key($theirExpressionTypes, $completedKeys), $completedDifferingKeys, $joinedValueIds) as $exprString => $holder) {
				$mergedExpressionTypes[$exprString] = $holder;
			}
		}
		$differingExpressionKeys = $this->withoutPreciseClassConstantFetches($differingExpressionKeys, $ourExpressionTypes, $theirExpressionTypes);
		$conditionalExpressions = ScopeOps::intersectConditionalExpressions($this->conditionalExpressions, $otherScope->conditionalExpressions);
		if ($preserveVacuousConditionals) {
			$conditionalExpressions = $this->preserveVacuousConditionalExpressions(
				$conditionalExpressions,
				$this->conditionalExpressions,
				$ourExpressionTypes,
				$theirExpressionTypes,
				$joinsIterations,
				$branchedFrom?->conditionalExpressions,
			);
			$conditionalExpressions = $this->preserveVacuousConditionalExpressions(
				$conditionalExpressions,
				$otherScope->conditionalExpressions,
				$theirExpressionTypes,
				$ourExpressionTypes,
				$joinsIterations,
				$branchedFrom?->conditionalExpressions,
			);
		}
		$conditionalExpressions = $this->mergeSameGuardConditionalExpressions(
			$conditionalExpressions,
			$this->conditionalExpressions,
			$otherScope->conditionalExpressions,
		);
		$conditionalExpressions = ScopeOps::createConditionalExpressions(
			$conditionalExpressions,
			$ourExpressionTypes,
			$theirExpressionTypes,
			$mergedExpressionTypes,
			$differingExpressionKeys,
		);
		$conditionalExpressions = ScopeOps::createConditionalExpressions(
			$conditionalExpressions,
			$theirExpressionTypes,
			$ourExpressionTypes,
			$mergedExpressionTypes,
			$differingExpressionKeys,
		);

		[$mergedExpressionTypes, $mergedNativeTypes] = ScopeOps::finishMerge(
			$mergedExpressionTypes,
			$ourExpressionTypes,
			$theirExpressionTypes,
			$ourNativeExpressionTypes,
			$theirNativeExpressionTypes,
			$joinedValueIds,
		);

		$afterExtractCall = $this->afterExtractCall && $otherScope->afterExtractCall;

		// Remembered calls whose type differs between the branches may merge into
		// exactly what the call resolves to on its own - e.g. count($a) of
		// int<3, max> and int<0, 2> merges into int<0, max>. Such an entry adds
		// nothing and would shadow what later narrowing of $a implies for the call,
		// so it is not written into the merged scope at all.
		$callCandidates = self::findMergedCallCandidates($differingExpressionKeys, $mergedExpressionTypes);
		$scope = ScopeOps::scopeWith(
			$this,
			$callCandidates === [] ? $mergedExpressionTypes : array_diff_key($mergedExpressionTypes, $callCandidates),
			$callCandidates === [] ? $mergedNativeTypes : array_diff_key($mergedNativeTypes, $callCandidates),
			$conditionalExpressions,
			[],
			[],
			[],
			$this->inFirstLevelStatement,
			$afterExtractCall,
		);
		if ($callCandidates === []) {
			/** @var static */
			return $scope;
		}

		$uninformativeKeys = $scope->findUninformativeMergedCalls($callCandidates, $mergedNativeTypes);
		if (count($uninformativeKeys) === count($callCandidates)) {
			/** @var static */
			return $scope;
		}

		/** @var static */
		return ScopeOps::scopeWith(
			$this,
			array_diff_key($mergedExpressionTypes, $uninformativeKeys),
			array_diff_key($mergedNativeTypes, $uninformativeKeys),
			$conditionalExpressions,
			[],
			[],
			[],
			$this->inFirstLevelStatement,
			$afterExtractCall,
		);
	}

	/**
	 * Certain merged call expressions whose type differs between the merged branches.
	 *
	 * @param array<string, true> $differingExpressionKeys
	 * @param array<string, ExpressionTypeHolder> $mergedExpressionTypes
	 * @return array<string, ExpressionTypeHolder>
	 */
	private static function findMergedCallCandidates(array $differingExpressionKeys, array $mergedExpressionTypes): array
	{
		$candidates = [];
		foreach (array_keys($differingExpressionKeys) as $exprString) {
			$holder = $mergedExpressionTypes[$exprString] ?? null;
			if ($holder === null || !$holder->getCertainty()->yes()) {
				continue;
			}
			$expr = $holder->getExpr();
			if (!$expr instanceof FuncCall && !$expr instanceof MethodCall && !$expr instanceof Expr\StaticCall) {
				continue;
			}
			if (!self::hasNarrowableArgument($expr)) {
				continue;
			}
			$candidates[$exprString] = $holder;
		}

		return $candidates;
	}

	/**
	 * Whether the call has an argument that later narrowing can change - only then
	 * can its remembered entry go stale. Any other call keeps its entry even when
	 * it is uninformative: merging with a branch that lacks the entry would drop it,
	 * and no conditional guards could be derived from it.
	 */
	private static function hasNarrowableArgument(FuncCall|MethodCall|Expr\StaticCall $call): bool
	{
		foreach ($call->args as $arg) {
			if (!$arg instanceof Arg) {
				continue;
			}
			$value = $arg->value;
			if ($value instanceof Scalar && !$value instanceof Scalar\InterpolatedString) {
				continue;
			}
			if ($value instanceof ConstFetch) {
				continue;
			}
			if ($value instanceof ClassConstFetch && $value->class instanceof Name && $value->name instanceof Identifier) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Called on the merged scope without the candidates: keys of candidates whose
	 * merged type (and native type) is exactly what the call resolves to here.
	 *
	 * @param array<string, ExpressionTypeHolder> $candidates
	 * @param array<string, ExpressionTypeHolder> $mergedNativeTypes
	 * @return array<string, true>
	 */
	private function findUninformativeMergedCalls(array $candidates, array $mergedNativeTypes): array
	{
		$uninformativeKeys = [];
		foreach ($candidates as $exprString => $holder) {
			if (isset(self::$resolvingMergedCalls[$exprString])) {
				continue;
			}
			$expr = $holder->getExpr();
			$nativeHolder = $mergedNativeTypes[$exprString] ?? null;
			self::$resolvingMergedCalls[$exprString] = true;
			try {
				$isUninformative = $holder->getType()->equals($this->getType($expr))
					&& ($nativeHolder === null || $nativeHolder->getType()->equals($this->getNativeType($expr)));
			} finally {
				unset(self::$resolvingMergedCalls[$exprString]);
			}
			if (!$isUninformative) {
				continue;
			}
			$uninformativeKeys[$exprString] = true;
		}

		return $uninformativeKeys;
	}

	/**
	 * Drops the keys of class-constant fetches that resolve to their declared value.
	 *
	 * A conditional expression records "when the guard holds, this expression had
	 * that type in the branch the guard selects". Such a record can only ever pay
	 * off when the expression resolves to something less precise on its own - and
	 * a class-constant fetch with a statically known class resolves to the exact
	 * declared value, unless the constant is configured as dynamic. So the record
	 * is bookkeeping that can never narrow anything, and an expensive one: creating
	 * it compares the guard against every member of the (potentially very wide)
	 * merged guard type.
	 *
	 * @param array<string, true> $differingExpressionKeys
	 * @param array<string, ExpressionTypeHolder> $ourExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $theirExpressionTypes
	 * @return array<string, true>
	 */
	private function withoutPreciseClassConstantFetches(
		array $differingExpressionKeys,
		array $ourExpressionTypes,
		array $theirExpressionTypes,
	): array
	{
		foreach (array_keys($differingExpressionKeys) as $exprString) {
			$holder = $ourExpressionTypes[$exprString] ?? $theirExpressionTypes[$exprString] ?? null;
			if ($holder === null) {
				continue;
			}

			$expr = $holder->getExpr();
			if (
				!$expr instanceof ClassConstFetch
				|| !$expr->class instanceof Name
				|| !$expr->name instanceof Identifier
			) {
				continue;
			}

			// static::CONST is late-bound, so which class - and therefore which
			// declared value - it resolves to is not known here.
			if ($expr->class->toLowerString() === 'static') {
				continue;
			}

			if ($this->services->constantResolver->isDynamicClassConstant($this->resolveName($expr->class), $expr->name->toString())) {
				continue;
			}

			unset($differingExpressionKeys[$exprString]);
		}

		return $differingExpressionKeys;
	}

	/**
	 * Rescues one-sided conditional holders across an if-merge.
	 *
	 * A holder missing from the intersection survives when either some guard's
	 * recorded type is impossible in the other branch (the holder is vacuously
	 * true there), or the other branch's flat state for the holder's target
	 * already satisfies the holder's consequent (subtype with at-least-as-strong
	 * certainty) - the consequent then holds on both paths under the guard.
	 * Otherwise a holder the branch gained since the scope both branches came
	 * from, with guards of finite types, survives with the other branch's state
	 * of the target joined into its consequent. A holder the branch had all
	 * along, which the other branch dropped by writing its target, does not:
	 * if-chains writing one variable would carry every earlier guard along.
	 *
	 * A join of different loop iterations rescues no holder about a call: the
	 * next iteration evaluates the call again, and narrowing that new result
	 * would apply what the holder recorded about the previous one.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $currentConditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $sourceConditionalExpressions
	 * @param array<string, ExpressionTypeHolder> $sourceExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $otherExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]>|null $branchedFromConditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function preserveVacuousConditionalExpressions(
		array $currentConditionalExpressions,
		array $sourceConditionalExpressions,
		array $sourceExpressionTypes,
		array $otherExpressionTypes,
		bool $joinsIterations,
		?array $branchedFromConditionalExpressions,
	): array
	{
		// holders share guards: whether the other side rules out a guard type,
		// by the IDs of the two types, which stay alive for the whole call
		$guardRuledOut = [];
		foreach ($sourceConditionalExpressions as $exprString => $holders) {
			foreach ($holders as $key => $holder) {
				if (isset($currentConditionalExpressions[$exprString][$key])) {
					continue;
				}

				$typeHolder = $holder->getTypeHolder();
				if ($joinsIterations && self::isAboutCall($holder)) {
					continue;
				}
				if ($typeHolder->getCertainty()->no() && !$typeHolder->getExpr() instanceof Variable) {
					continue;
				}

				foreach ($holder->getConditionExpressionTypeHolders() as $guardExprString => $guardTypeHolder) {
					if (!array_key_exists($guardExprString, $otherExpressionTypes)) {
						continue;
					}

					$otherType = $otherExpressionTypes[$guardExprString]->getType();
					$guardType = $guardTypeHolder->getType();

					if ($guardRuledOut[spl_object_id($otherType) . ':' . spl_object_id($guardType)] ??= $otherType->isSuperTypeOf($guardType)->no()) {
						$currentConditionalExpressions[$exprString][$key] = $holder;
						continue 2;
					}
				}

				if ($typeHolder->getCertainty()->no() || !array_key_exists($exprString, $otherExpressionTypes)) {
					continue;
				}

				$otherTargetHolder = $otherExpressionTypes[$exprString];
				$otherTargetCertainty = $otherTargetHolder->getCertainty();
				if (!$otherTargetCertainty->yes() && !$otherTargetCertainty->equals($typeHolder->getCertainty())) {
					continue;
				}

				// An unresolved expression (e.g. an access to an undefined property) is held
				// as ErrorType. ErrorType is a subtype of everything, so a consequent or an
				// other-branch state of ErrorType would look "already satisfied" and preserve
				// a holder that tracks the expression and hides the underlying error. Such a
				// holder carries no real type relationship, so skip it.
				if ($typeHolder->getType() instanceof ErrorType || $otherTargetHolder->getType() instanceof ErrorType) {
					continue;
				}

				// A holder this branch gained since the scope both branches came from can
				// survive below with the other branch's state widened into it. Only guards
				// of a few known values match exactly what they say: a guard like
				// list<string> also matches the empty array another branch may have assigned.
				$canWiden = $branchedFromConditionalExpressions !== null && !isset($branchedFromConditionalExpressions[$exprString][$key]);
				if ($canWiden) {
					foreach ($holder->getConditionExpressionTypeHolders() as $guardTypeHolder) {
						if (count($guardTypeHolder->getType()->getFiniteTypes()) === 0) {
							$canWiden = false;
							break;
						}
					}
				}

				// Any other holder survives only when its consequent holds the other branch's
				// state, which is asked first: the union below costs more with large types.
				if (!$canWiden && !$typeHolder->getType()->isSuperTypeOf($otherTargetHolder->getType())->yes()) {
					continue;
				}

				// Array shapes are unsealed in isSuperTypeOf(): array{a?: int} is a supertype
				// of array{a?: int, b: int}, yet applying the holder would drop the 'b' key
				// the other branch tracks. The consequent only holds on both paths when the
				// other branch's state adds nothing to it.
				$joinedType = TypeCombinator::union($typeHolder->getType(), $otherTargetHolder->getType());
				if ($joinedType->equals($typeHolder->getType())) {
					$currentConditionalExpressions[$exprString][$key] = $holder;
					continue;
				}

				if (!$canWiden) {
					continue;
				}

				// Otherwise the guard leaves the target the consequent on this path and
				// its state on the other one, widened like the joins of scopes; it tells
				// something only when this path's state is not already in it
				$widenedType = TypeCombinator::widen($joinedType);
				$sourceTargetHolder = $sourceExpressionTypes[$exprString] ?? null;
				if ($sourceTargetHolder === null || $widenedType->isSuperTypeOf($sourceTargetHolder->getType())->yes()) {
					continue;
				}
				$widenedHolder = new ConditionalExpressionHolder(
					$holder->getConditionExpressionTypeHolders(),
					new ExpressionTypeHolder($typeHolder->getExpr(), $widenedType, $typeHolder->getCertainty()),
				);
				$currentConditionalExpressions[$exprString][$widenedHolder->getKey()] = $widenedHolder;
			}
		}

		return $currentConditionalExpressions;
	}

	private static function isAboutCall(ConditionalExpressionHolder $holder): bool
	{
		if ($holder->getTypeHolder()->getExpr() instanceof CallLike) {
			return true;
		}
		foreach ($holder->getConditionExpressionTypeHolders() as $guardTypeHolder) {
			if ($guardTypeHolder->getExpr() instanceof CallLike) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Merges one-sided holders that share a target and an identical guard set:
	 * whichever branch a merged path came from, the guard matching later implies
	 * one of the recorded consequents, so the union of the consequent types
	 * (under their shared certainty) holds on every merged path.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $currentConditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $ourConditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $theirConditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function mergeSameGuardConditionalExpressions(
		array $currentConditionalExpressions,
		array $ourConditionalExpressions,
		array $theirConditionalExpressions,
	): array
	{
		foreach ($ourConditionalExpressions as $exprString => $ourHolders) {
			if (!array_key_exists($exprString, $theirConditionalExpressions)) {
				continue;
			}

			$keptHolders = $currentConditionalExpressions[$exprString] ?? [];
			$ourGroups = self::groupOneSidedHoldersByGuards($ourHolders, $keptHolders);
			if ($ourGroups === []) {
				continue;
			}

			$theirGroups = self::groupOneSidedHoldersByGuards($theirConditionalExpressions[$exprString], $keptHolders);
			foreach ($ourGroups as [$ourHolder, $ourType]) {
				foreach ($theirGroups as [$theirHolder, $theirType]) {
					if (!self::haveSameGuards($ourHolder, $theirHolder)) {
						continue;
					}

					$ourTypeHolder = $ourHolder->getTypeHolder();
					$unionHolder = new ConditionalExpressionHolder(
						$ourHolder->getConditionExpressionTypeHolders(),
						new ExpressionTypeHolder(
							$ourTypeHolder->getExpr(),
							TypeCombinator::widen(TypeCombinator::union($ourType, $theirType)),
							$ourTypeHolder->getCertainty(),
						),
					);
					$currentConditionalExpressions[$exprString][$unionHolder->getKey()] = $unionHolder;
				}
			}
		}

		return $currentConditionalExpressions;
	}

	/**
	 * The holders of one branch that the other branch does not keep, grouped by their guards and
	 * certainty, each group with the intersection of its targets. Matched holders are intersected,
	 * so a group says what all of its holders say together, and uniting groups instead of every
	 * pair of holders keeps the holders from multiplying across merges.
	 *
	 * @param ConditionalExpressionHolder[] $holders
	 * @param ConditionalExpressionHolder[] $keptHolders
	 * @return list<array{ConditionalExpressionHolder, Type}>
	 */
	private static function groupOneSidedHoldersByGuards(array $holders, array $keptHolders): array
	{
		$groups = [];
		foreach ($holders as $key => $holder) {
			if (isset($keptHolders[$key]) || $holder->getTypeHolder()->getCertainty()->no()) {
				continue;
			}

			foreach ($groups as $i => [$groupHolder, $groupType]) {
				if (!self::haveSameGuards($groupHolder, $holder)) {
					continue;
				}

				$groups[$i][1] = TypeCombinator::intersect($groupType, $holder->getTypeHolder()->getType());
				continue 2;
			}

			$groups[] = [$holder, $holder->getTypeHolder()->getType()];
		}

		return $groups;
	}

	private static function haveSameGuards(ConditionalExpressionHolder $a, ConditionalExpressionHolder $b): bool
	{
		if (!$a->getTypeHolder()->getCertainty()->equals($b->getTypeHolder()->getCertainty())) {
			return false;
		}

		$aGuards = $a->getConditionExpressionTypeHolders();
		$bGuards = $b->getConditionExpressionTypeHolders();
		if (count($aGuards) !== count($bGuards)) {
			return false;
		}

		foreach ($aGuards as $guardExprString => $aGuardHolder) {
			if (
				!array_key_exists($guardExprString, $bGuards)
				|| !$aGuardHolder->equals($bGuards[$guardExprString])
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $newConditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $existingConditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private function mergeConditionalExpressions(array $newConditionalExpressions, array $existingConditionalExpressions): array
	{
		$result = $existingConditionalExpressions;
		foreach ($newConditionalExpressions as $exprString => $holders) {
			if (!array_key_exists($exprString, $result)) {
				$result[$exprString] = $holders;
			} else {
				$result[$exprString] = array_merge($result[$exprString], $holders);
			}
		}

		return $result;
	}

	public function mergeInitializedProperties(self $calledMethodScope): self
	{
		$scope = $this;
		foreach ($calledMethodScope->expressionTypes as $exprString => $typeHolder) {
			$exprString = (string) $exprString;
			if (!str_starts_with($exprString, '__phpstanPropertyInitialization(')) {
				continue;
			}
			$propertyName = substr($exprString, strlen('__phpstanPropertyInitialization('), -1);
			$propertyExpr = new PropertyInitializationExpr($propertyName);
			if (!array_key_exists($exprString, $scope->expressionTypes)) {
				$scope = $scope->assignExpression($propertyExpr, new MixedType(), new MixedType());
				$scope->expressionTypes[$exprString] = $typeHolder;
				continue;
			}

			$certainty = $scope->expressionTypes[$exprString]->getCertainty();
			if ($certainty->yes()) {
				// already initialized for certain, the called method cannot add to it
				continue;
			}
			$scope = $scope->assignExpression($propertyExpr, new MixedType(), new MixedType());
			$scope->expressionTypes[$exprString] = new ExpressionTypeHolder(
				$typeHolder->getExpr(),
				$typeHolder->getType(),
				$typeHolder->getCertainty()->or($certainty),
			);
		}

		return $scope;
	}

	public function processFinallyScope(self $finallyScope, self $originalFinallyScope): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$this->processFinallyScopeVariableTypeHolders(
				$this->expressionTypes,
				$finallyScope->expressionTypes,
				$originalFinallyScope->expressionTypes,
			),
			$this->processFinallyScopeVariableTypeHolders(
				$this->nativeExpressionTypes,
				$finallyScope->nativeExpressionTypes,
				$originalFinallyScope->nativeExpressionTypes,
			),
			ScopeOps::intersectConditionalExpressions($this->conditionalExpressions, $finallyScope->conditionalExpressions),
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			[],
			[],
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $ourVariableTypeHolders
	 * @param array<string, ExpressionTypeHolder> $finallyVariableTypeHolders
	 * @param array<string, ExpressionTypeHolder> $originalVariableTypeHolders
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function processFinallyScopeVariableTypeHolders(
		array $ourVariableTypeHolders,
		array $finallyVariableTypeHolders,
		array $originalVariableTypeHolders,
	): array
	{
		foreach ($finallyVariableTypeHolders as $exprString => $variableTypeHolder) {
			if (
				isset($originalVariableTypeHolders[$exprString])
				&& $originalVariableTypeHolders[$exprString]->equals($variableTypeHolder)
			) {
				if (
					isset($ourVariableTypeHolders[$exprString])
					&& ($variableTypeHolder->getValueId() === null || $originalVariableTypeHolders[$exprString]->getValueId() !== $variableTypeHolder->getValueId())
				) {
					// the finally block can have written a value of the same type
					$ourVariableTypeHolders[$exprString] = $ourVariableTypeHolders[$exprString]->withValueId($variableTypeHolder->getValueId());
				}
				continue;
			}

			$ourVariableTypeHolders[$exprString] = $variableTypeHolder;
		}

		foreach (array_keys($originalVariableTypeHolders) as $exprString) {
			if (isset($finallyVariableTypeHolders[$exprString])) {
				continue;
			}

			// the finally block unset or invalidated the expression
			unset($ourVariableTypeHolders[$exprString]);
		}

		return $ourVariableTypeHolders;
	}

	/**
	 * @param Node\ClosureUse[] $byRefUses
	 */
	public function processClosureScope(
		self $closureScope,
		?self $prevScope,
		array $byRefUses,
	): self
	{
		$nativeExpressionTypes = $this->nativeExpressionTypes;
		$expressionTypes = $this->expressionTypes;
		if (count($byRefUses) === 0) {
			return $this;
		}

		foreach ($byRefUses as $use) {
			if (!is_string($use->var->name)) {
				throw new ShouldNotHappenException();
			}

			$variableName = $use->var->name;
			$variableExprString = '$' . $variableName;

			if (!$closureScope->hasVariableType($variableName)->yes()) {
				$holder = ExpressionTypeHolder::createYes($use->var, new NullType());
				$expressionTypes[$variableExprString] = $holder;
				$nativeExpressionTypes[$variableExprString] = $holder;
				continue;
			}

			$variableType = $closureScope->getVariableType($variableName);

			if ($prevScope !== null) {
				$prevVariableType = $prevScope->getVariableType($variableName);
				if (!$variableType->equals($prevVariableType)) {
					$variableType = TypeCombinator::union($variableType, $prevVariableType);
					$variableType = $this->generalizeType($variableType, $prevVariableType, 0);
				}
			}

			$holder = ExpressionTypeHolder::createYes($use->var, $variableType);
			$expressionTypes[$variableExprString] = $holder;
			$nativeExpressionTypes[$variableExprString] = $holder;
		}

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$expressionTypes,
			$nativeExpressionTypes,
			$this->conditionalExpressions,
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			[],
			[],
			$this->inFunctionCallsStack,
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	public function processAlwaysIterableForeachScopeWithoutPollute(self $finalScope): self
	{
		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			self::lowerCertaintyOfNewVariables($finalScope->expressionTypes, $this->expressionTypes),
			self::lowerCertaintyOfNewVariables($finalScope->nativeExpressionTypes, $this->nativeExpressionTypes),
			ScopeOps::intersectConditionalExpressions($this->conditionalExpressions, $finalScope->conditionalExpressions),
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			[],
			[],
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $finalExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $originalExpressionTypes
	 * @return array<string, ExpressionTypeHolder>
	 */
	private static function lowerCertaintyOfNewVariables(array $finalExpressionTypes, array $originalExpressionTypes): array
	{
		$expressionTypes = [];
		foreach ($finalExpressionTypes as $exprString => $holder) {
			$expr = $holder->getExpr();
			if (array_key_exists($exprString, $originalExpressionTypes)) {
				$certainty = $holder->getCertainty()->and($originalExpressionTypes[$exprString]->getCertainty());
			} elseif ($expr instanceof Variable || $expr instanceof VirtualNode) {
				$certainty = TrinaryLogic::createMaybe();
			} else {
				continue;
			}

			$expressionTypes[$exprString] = new ExpressionTypeHolder($expr, $holder->getType(), $certainty, valueId: $certainty->yes() ? $holder->getValueId() : null);
		}

		return $expressionTypes;
	}

	/**
	 * Gives up on a loop whose scope did not converge within
	 * NodeScopeResolver::LOOP_SCOPE_ITERATIONS passes: every variable the loop
	 * can write becomes mixed, which no further pass could widen, so the loop's
	 * head is a fixpoint even though it was not reached.
	 *
	 * @param array<string, true>|null $writtenVariableNames null when the loop can write variables whose names are not known
	 */
	public function forgetLoopWrittenVariables(?array $writtenVariableNames): self
	{
		$scope = $this;
		foreach ($this->expressionTypes as $expressionTypeHolder) {
			$expr = $expressionTypeHolder->getExpr();
			if (!$expr instanceof Variable || !is_string($expr->name) || $expr->name === 'this') {
				continue;
			}
			if ($writtenVariableNames !== null && !isset($writtenVariableNames[$expr->name])) {
				continue;
			}

			$scope = $scope->assignVariable($expr->name, new MixedType(), new MixedType(), $expressionTypeHolder->getCertainty());
		}

		return $scope;
	}

	/**
	 * One pass of a loop that reached NodeScopeResolver::LOOP_SCOPE_ITERATIONS:
	 * only the variables whose type changed since $previousScope become mixed,
	 * so the variables that did converge keep their types while the loop
	 * iterates on. A variable reassigned after it was forgotten changes again
	 * and is forgotten again, so the head stops changing once every variable
	 * that does not converge is mixed.
	 *
	 * A changed variable the loop never writes, such as a receiver an extension
	 * re-specifies on every call, keeps its type from $previousScope instead:
	 * forgetting it cannot make the head converge, and once only such
	 * variables changed, the head equals $previousScope and converges at the
	 * next pass's entry check.
	 *
	 * Returns null when what changed is not a variable - forgetting cannot
	 * make such a head converge.
	 *
	 * @param array<string, true>|null $writtenVariableNames null when the loop can write variables whose names are not known
	 */
	public function forgetChangedLoopVariables(self $previousScope, ?array $writtenVariableNames): ?self
	{
		$changedVariableNames = $this->getChangedVariableNames($previousScope);
		if ($changedVariableNames !== []) {
			$scope = $this;
			foreach (array_keys($changedVariableNames) as $variableName) {
				if ($writtenVariableNames === null || isset($writtenVariableNames[$variableName])) {
					continue;
				}
				$exprString = '$' . $variableName;
				$holder = $previousScope->expressionTypes[$exprString] ?? null;
				$nativeHolder = $previousScope->nativeExpressionTypes[$exprString] ?? null;
				if ($holder === null || $nativeHolder === null) {
					// nothing to keep, so it is forgotten like a written one
					continue;
				}
				unset($changedVariableNames[$variableName]);
				$scope = $scope->assignVariable($variableName, $holder->getType(), $nativeHolder->getType(), $holder->getCertainty());
			}

			return $changedVariableNames !== [] ? $scope->forgetLoopWrittenVariables($changedVariableNames) : $scope;
		}

		// a head no variable changed in converges at the next pass's entry check
		return $this->equals($previousScope) ? $this : null;
	}

	/**
	 * Variables whose type or certainty differs between this scope and
	 * $otherScope, in either flavour.
	 *
	 * @return array<string, true>
	 */
	private function getChangedVariableNames(self $otherScope): array
	{
		$names = [];
		foreach ([
			[$this->expressionTypes, $otherScope->expressionTypes],
			[$this->nativeExpressionTypes, $otherScope->nativeExpressionTypes],
		] as [$holders, $otherHolders]) {
			foreach ([[$holders, $otherHolders], [$otherHolders, $holders]] as [$a, $b]) {
				foreach ($a as $exprString => $holder) {
					$expr = $holder->getExpr();
					if (!$expr instanceof Variable || !is_string($expr->name)) {
						continue;
					}
					if (isset($b[$exprString]) && $holder->equals($b[$exprString])) {
						continue;
					}
					$names[$expr->name] = true;
				}
			}
		}

		return $names;
	}

	/**
	 * Generalizes a type that grew in a round of a fixed point the way a loop
	 * generalizes a variable it writes: the constant parts that changed
	 * since $previousType widen, so the iteration converges.
	 */
	public function generalizeIteratedType(Type $previousType, Type $type): Type
	{
		return $this->generalizeType($previousType, $type, 0);
	}

	/**
	 * @param array<string, true>|null $writableVariableNames variables the loop can write, null when unknown
	 */
	public function generalizeWith(self $otherScope, ?array $writableVariableNames = null, ?self $loopEntryScope = null): self
	{
		return $this->generalizeWithVariableState($otherScope, $writableVariableNames, $loopEntryScope)->addTemplateArgumentConstraints($otherScope->getTemplateArgumentConstraints());
	}

	/**
	 * @param array<string, true>|null $writableVariableNames
	 */
	private function generalizeWithVariableState(self $otherScope, ?array $writableVariableNames, ?self $loopEntryScope): self
	{
		if ($writableVariableNames !== null) {
			// a reference created before the loop lets the loop write a variable it does not name
			foreach ([$this->expressionTypes, $otherScope->expressionTypes] as $expressionTypes) {
				foreach ($expressionTypes as $expressionTypeHolder) {
					$intertwinedExpr = $expressionTypeHolder->getExpr();
					if (!$intertwinedExpr instanceof IntertwinedVariableByReferenceWithExpr) {
						continue;
					}
					$writableVariableNames[$intertwinedExpr->getVariableName()] = true;
					foreach ([$intertwinedExpr->getExpr(), $intertwinedExpr->getAssignedExpr()] as $aliasedExpr) {
						$aliasedVariableName = ScopeOps::getIntertwinedRefRootVariableName($aliasedExpr);
						if ($aliasedVariableName === null) {
							continue;
						}
						$writableVariableNames[$aliasedVariableName] = true;
					}
				}
			}
		}
		$joinedValueIds = [];
		$variableTypeHolders = $this->generalizeVariableTypeHolders(
			$this->expressionTypes,
			$otherScope->expressionTypes,
			$writableVariableNames,
			$loopEntryScope !== null ? $loopEntryScope->expressionTypes : [],
			$joinedValueIds,
		);
		$nativeTypes = $this->generalizeVariableTypeHolders(
			$this->nativeExpressionTypes,
			$otherScope->nativeExpressionTypes,
			$writableVariableNames,
			$loopEntryScope !== null ? $loopEntryScope->nativeExpressionTypes : [],
			$joinedValueIds,
		);

		return $this->scopeFactory->create(
			$this->context,
			$this->isDeclareStrictTypes(),
			$this->getFunction(),
			$this->getNamespace(),
			$variableTypeHolders,
			$nativeTypes,
			self::withoutWidenedConditionalExpressions(ScopeOps::intersectConditionalExpressions($otherScope->conditionalExpressions, $this->conditionalExpressions), $otherScope->expressionTypes, $variableTypeHolders),
			$this->inClosureBindScopeClasses,
			$this->anonymousFunctionReflection,
			$this->inFirstLevelStatement,
			[],
			[],
			[],
			$this->afterExtractCall,
			$this->parentScope,
			$this->nativeTypesPromoted,
			$this->templateArgumentFrame,
			$this->templateArgumentConstraints,
		);
	}

	/**
	 * Widening replaces a variable's type with a coarser one meant to cover the
	 * passes not walked yet. The holders come from the new pass's state: one the
	 * previous pass derived may no longer hold, and kept here it would narrow the
	 * next pass's entry by itself, never contradicted again. Only the holders
	 * both passes derived are kept: one that still changes, like a target type
	 * growing by one literal per pass, is dropped as a changing variable is
	 * widened, so the holders cannot keep the loop from converging. A holder targeting a
	 * widened variable was derived from the type before widening, and applying it
	 * would narrow the variable back for the states its guards match - so holders
	 * of widened targets are dropped; the next pass derives them again if they
	 * still hold.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ExpressionTypeHolder> $generalizedExpressionTypes
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	private static function withoutWidenedConditionalExpressions(array $conditionalExpressions, array $expressionTypes, array $generalizedExpressionTypes): array
	{
		foreach (array_keys($conditionalExpressions) as $exprString) {
			$before = $expressionTypes[$exprString] ?? null;
			$after = $generalizedExpressionTypes[$exprString] ?? null;
			if ($before === $after || ($before !== null && $after !== null && $before->equals($after))) {
				continue;
			}

			unset($conditionalExpressions[$exprString]);
		}

		return $conditionalExpressions;
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $variableTypeHolders
	 * @param array<string, ExpressionTypeHolder> $otherVariableTypeHolders
	 * @param array<string, true>|null $writableVariableNames
	 * @param array<string, ExpressionTypeHolder> $entryVariableTypeHolders
	 * @param array<string, int> $joinedValueIds see ExpressionTypeHolder::joinValueId()
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function generalizeVariableTypeHolders(
		array $variableTypeHolders,
		array $otherVariableTypeHolders,
		?array $writableVariableNames,
		array $entryVariableTypeHolders,
		array &$joinedValueIds,
	): array
	{
		uksort($variableTypeHolders, static fn (string $exprA, string $exprB): int => strlen($exprA) <=> strlen($exprB));

		$generalizedExpressions = [];
		$newVariableTypeHolders = [];
		foreach ($variableTypeHolders as $variableExprString => $variableTypeHolder) {
			if (!isset($otherVariableTypeHolders[$variableExprString])) {
				foreach ($generalizedExpressions as $generalizedExprString => $generalizedExpr) {
					if (!ScopeOps::shouldInvalidateExpression($this, $this->services->exprPrinter, $generalizedExprString, $generalizedExpr, $variableTypeHolder->getExpr(), $variableExprString)) {
						continue;
					}

					// an expression on a widened root that only this pass tracks
					// would keep its precise type
					continue 2;
				}

				$newVariableTypeHolders[$variableExprString] = $variableTypeHolder->withValueId(null);
				continue;
			}

			$variableExpr = $variableTypeHolder->getExpr();
			if (
				$variableExpr instanceof OffsetWriteBaseExpr
				&& !$variableTypeHolder->getType()->equals($otherVariableTypeHolders[$variableExprString]->getType())
			) {
				// the container as it was at some point of a pass, widened apart from the
				// container itself it would describe no point at all - like the shapes the
				// offset was not written in yet merged into a general array
				continue;
			}
			if (
				$writableVariableNames !== null
				&& $variableExpr instanceof Variable
				&& is_string($variableExpr->name)
				&& !isset($writableVariableNames[$variableExpr->name])
			) {
				// the loop does not write this variable, its types differ between passes only by narrowing
				$generalizedType = TypeCombinator::union($variableTypeHolder->getType(), $otherVariableTypeHolders[$variableExprString]->getType());
			} else {
				$generalizedType = $this->generalizeType(
					$variableTypeHolder->getType(),
					$otherVariableTypeHolders[$variableExprString]->getType(),
					0,
					isset($entryVariableTypeHolders[$variableExprString]) ? $entryVariableTypeHolders[$variableExprString]->getType() : null,
				);
			}
			if (
				!$generalizedType->equals($variableTypeHolder->getType())
			) {
				$generalizedExpressions[$variableExprString] = $variableTypeHolder->getExpr();
			}
			$newVariableTypeHolders[$variableExprString] = $variableTypeHolder->generalize($otherVariableTypeHolders[$variableExprString], $generalizedType)
				->joinValueId($variableTypeHolder, $otherVariableTypeHolders[$variableExprString], $joinedValueIds);
		}

		return $newVariableTypeHolders;
	}

	/**
	 * TypeUtils::flattenTypes() expands a shape with optional keys into every
	 * concrete variant (2^N of them, four lossy representatives above ten),
	 * only for the union below to merge them back into the very same shape -
	 * quadratic in the number of variants. The per-key widening reads the
	 * shape's keys, values and optionality directly, so only unions are split.
	 *
	 * @return list<Type>
	 */
	private function flattenUnionForGeneralization(Type $type): array
	{
		if (!$type instanceof UnionType) {
			return [$type];
		}

		$types = [];
		foreach ($type->getTypes() as $innerType) {
			foreach ($this->flattenUnionForGeneralization($innerType) as $flattenedType) {
				$types[] = $flattenedType;
			}
		}

		return $types;
	}

	/**
	 * @param Type|null $entryType the type at the loop's entry: a number bound
	 *                             only moves when it leaves the loop head, the
	 *                             previous pass joined with the entry, so a value
	 *                             reset to its initial one does not open the bound
	 */
	private function generalizeType(Type $a, Type $b, int $depth, ?Type $entryType = null): Type
	{
		if ($a->equals($b)) {
			return $a;
		}

		if ($this->services->recursiveLoopTypes) {
			// a type that contains itself already holds what the next pass nests in it
			if ($a instanceof RecursiveType && $a->isSuperTypeOf($b)->yes()) {
				return $a;
			}

			// a value the loop nests in itself on every pass, like `$node = ['next' => $node]`,
			// contains itself, instead of ending in mixed below the depth limit
			$recursiveType = RecursiveType::fromRepetition($a, $b);
			if ($recursiveType !== null) {
				return $recursiveType;
			}

			// nested loops each nest it in their own shape, which would end in mixed below the depth limit
			$aDepth = self::getArrayDepth($a) + $depth;
			$bDepth = self::getArrayDepth($b) + $depth;
			if ($aDepth > self::GENERALIZED_ARRAY_DEPTH_LIMIT || $bDepth > self::GENERALIZED_ARRAY_DEPTH_LIMIT) {
				$recursiveType = RecursiveType::fromNestedShapes($a, $b);
				if ($recursiveType !== null) {
					return $recursiveType;
				}
			}
		}

		// Track whether either input carries a BenevolentUnion so the result
		// can be re-wrapped at the end. `flattenTypes` below drops the
		// BenevolentUnion wrapper, which would silently downgrade e.g.
		// `(float|int)` (numeric-accepting) to a strict `float|int`. Inside a
		// loop's fixed-point this propagates into the iterable value type of
		// an array and turns `return [..., $int]` checks into false positives
		// when the iteration body's `+ 1` arithmetic was originally produced
		// by an `ErrorType`-derived `int|float` benevolent union (the typical
		// case for reads of literally-missing keys inside the body).
		$wrapBenevolent = $a instanceof BenevolentUnionType || $b instanceof BenevolentUnionType;

		$constantIntegers = ['a' => [], 'b' => []];
		$constantFloats = ['a' => [], 'b' => []];
		$constantBooleans = ['a' => [], 'b' => []];
		$constantStrings = ['a' => [], 'b' => []];
		$constantArrays = ['a' => [], 'b' => []];
		$generalArrays = ['a' => [], 'b' => []];
		$integerRanges = ['a' => [], 'b' => []];
		$floatRanges = ['a' => [], 'b' => []];
		$otherTypes = [];

		foreach ([
			'a' => $this->flattenUnionForGeneralization($a),
			'b' => $this->flattenUnionForGeneralization($b),
		] as $key => $types) {
			foreach ($types as $type) {
				// widened part by part, a type that contains itself would be unfolded without end
				if ($this->services->recursiveLoopTypes && $type instanceof RecursiveType) {
					$otherTypes[] = $type;
					continue;
				}
				if ($type instanceof ConstantIntegerType) {
					$constantIntegers[$key][] = $type;
					continue;
				}
				if ($type instanceof ConstantFloatType) {
					$constantFloats[$key][] = $type;
					continue;
				}
				if ($type instanceof ConstantBooleanType) {
					$constantBooleans[$key][] = $type;
					continue;
				}
				if ($type instanceof ConstantStringType) {
					$constantStrings[$key][] = $type;
					continue;
				}
				if ($type->isConstantArray()->yes()) {
					$constantArrays[$key][] = $type;
					continue;
				}
				if ($type->isArray()->yes()) {
					$generalArrays[$key][] = $type;
					continue;
				}
				if ($type instanceof IntegerRangeType) {
					$integerRanges[$key][] = $type;
					continue;
				}
				if ($type instanceof FloatRangeType) {
					$floatRanges[$key][] = $type;
					continue;
				}

				$otherTypes[] = $type;
			}
		}

		// a value the previous pass already widened is compared with the new
		// pass's constants as a whole, so a literal set cannot keep growing
		// next to the general type each pass; the arrays of a side that holds
		// a general array next to its shapes are generalized together too
		if (count($generalArrays['a']) > 0) {
			$generalArrays['a'] = [...$generalArrays['a'], ...$constantArrays['a']];
			$generalArrays['b'] = [...$generalArrays['b'], ...$constantArrays['b']];
			$constantArrays['a'] = [];
			$constantArrays['b'] = [];
		}
		if (count($constantIntegers['a']) === 0 && count($integerRanges['a']) > 0) {
			$integerRanges['b'] = [...$integerRanges['b'], ...$constantIntegers['b']];
			$constantIntegers['b'] = [];
		}

		// the empty array stays apart from the shapes both sides have, as in
		// TypeCombinator::union(): merged key by key with them, it would make
		// all their keys optional. A shape that may be empty, having only
		// optional keys, holds the empty array already, and then all merge key
		// by key.
		$emptyArrays = [];
		$splitEmptyArrays = true;
		foreach ($constantArrays as $sideTypes) {
			$hasNonEmptyShape = false;
			foreach ($sideTypes as $type) {
				$isNonEmpty = $type->isIterableAtLeastOnce();
				$splitEmptyArrays = $splitEmptyArrays && !$isNonEmpty->maybe();
				$hasNonEmptyShape = $hasNonEmptyShape || $isNonEmpty->yes();
			}
			$splitEmptyArrays = $splitEmptyArrays && $hasNonEmptyShape;
		}
		if ($splitEmptyArrays) {
			foreach (['a', 'b'] as $key) {
				foreach ($constantArrays[$key] as $i => $type) {
					if (!$type->isIterableAtLeastOnce()->no()) {
						continue;
					}
					$emptyArrays[] = $type;
					unset($constantArrays[$key][$i]);
				}
			}
		}

		$entryIntegerMin = PHP_INT_MAX;
		$entryIntegerMax = PHP_INT_MIN;
		$entryFloatMin = INF;
		$entryFloatMax = -INF;
		if ($entryType !== null) {
			foreach ($this->flattenUnionForGeneralization($entryType) as $type) {
				if ($type instanceof ConstantIntegerType) {
					$entryIntegerMin = min($entryIntegerMin, $type->getValue());
					$entryIntegerMax = max($entryIntegerMax, $type->getValue());
				} elseif ($type instanceof IntegerRangeType) {
					$entryIntegerMin = min($entryIntegerMin, $type->getMin() ?? PHP_INT_MIN);
					$entryIntegerMax = max($entryIntegerMax, $type->getMax() ?? PHP_INT_MAX);
				} elseif ($type instanceof ConstantFloatType && !is_nan($type->getValue())) {
					$entryFloatMin = min($entryFloatMin, $type->getValue());
					$entryFloatMax = max($entryFloatMax, $type->getValue());
				} elseif ($type instanceof FloatRangeType) {
					$entryFloatMin = min($entryFloatMin, $type->getMin());
					$entryFloatMax = max($entryFloatMax, $type->getMax());
				}
			}
		}

		$resultTypes = [];
		foreach ([
			$constantBooleans,
			$constantStrings,
		] as $constantTypes) {
			if (count($constantTypes['a']) === 0) {
				if (count($constantTypes['b']) > 0) {
					$resultTypes[] = TypeCombinator::union(...$constantTypes['b']);
				}
				continue;
			} elseif (count($constantTypes['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$constantTypes['a']);
				continue;
			}

			$aTypes = TypeCombinator::union(...$constantTypes['a']);
			$bTypes = TypeCombinator::union(...$constantTypes['b']);
			if ($aTypes->equals($bTypes)) {
				$resultTypes[] = $aTypes;
				continue;
			}

			$resultTypes[] = TypeCombinator::union(...$constantTypes['a'], ...$constantTypes['b'])->generalize(GeneralizePrecision::moreSpecific());
		}

		if (count($constantArrays['a']) > 0) {
			if (count($constantArrays['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$constantArrays['a']);
			} else {
				$constantArraysA = TypeCombinator::union(...$constantArrays['a']);
				$constantArraysB = TypeCombinator::union(...$constantArrays['b']);
				$shapePairs = self::pairShapes($constantArraysA, $constantArraysB);
				$sameKeys = $constantArraysA->getIterableKeyType()->equals($constantArraysB->getIterableKeyType())
					&& $constantArraysA->getArraySize()->getGreaterOrEqualType($this->services->phpVersion)->isSuperTypeOf($constantArraysB->getArraySize())->yes();
				if ($shapePairs !== null) {
					// shapes with different required keys describe different kinds of
					// values, such as groups with and without a key; merged key by key,
					// every key would become optional in all of them
					foreach ($shapePairs as [$aShape, $bShape]) {
						// the paired shapes may differ in their optional keys, while
						// the unions they come from do not grow
						$resultTypes[] = $sameKeys
							? $this->generalizeShapesKeyByKey($aShape, $bShape, $depth, $constantArraysA, $constantArraysB)
							: $this->generalizeType($aShape, $bShape, $depth);
					}
				} elseif ($sameKeys) {
					$resultTypes[] = $this->generalizeShapesKeyByKey($constantArraysA, $constantArraysB, $depth, $constantArraysA, $constantArraysB);
				} else {
					// Neither input has unsealed extra keys, so their key sets
					// are finite — the constant keys of the shapes. That holds
					// for sealed shapes as well as for shapes of unknown
					// sealedness (the only kind without bleeding edge). The
					// latter report `isUnsealed()` as maybe and are deliberately
					// let through: they carry no extra key type, so only
					// `isUnsealed()->yes()` (an explicit `...<K, V>`) bails. On the
					// fall-through ArrayType path, recursing into
					// `generalizeType` would widen e.g. `0|1` to `int<0, max>`
					// — for both the keys and the values — losing the loop's
					// per-iteration precision. Keep the literal union instead
					// so the loop's bounds stay visible.
					$noneUnsealed = true;
					foreach ([...$constantArrays['a'], ...$constantArrays['b']] as $constantArrayCheck) {
						foreach ($constantArrayCheck->getConstantArrays() as $constantArrayInstance) {
							if ($constantArrayInstance->isUnsealed()->yes()) {
								$noneUnsealed = false;
								break 2;
							}
						}
					}
					if ($noneUnsealed) {
						$resultKeyType = TypeCombinator::union($constantArraysA->getIterableKeyType(), $constantArraysB->getIterableKeyType());
						$resultValueType = TypeCombinator::union($constantArraysA->getIterableValueType(), $constantArraysB->getIterableValueType());
						if ($resultValueType->isOversizedArray()->yes()) {
							// The literal value union outgrew the shape limit (a
							// deeply/widely nested value): fall back to generalizing
							// it into a bounded range-keyed array rather than
							// keeping an oversized literal shape.
							$resultValueType = TypeCombinator::union($this->generalizeType($constantArraysA->getIterableValueType(), $constantArraysB->getIterableValueType(), $depth + 1));
						}
					} else {
						$resultKeyType = TypeCombinator::union($this->generalizeType($constantArraysA->getIterableKeyType(), $constantArraysB->getIterableKeyType(), $depth + 1));
						$resultValueType = TypeCombinator::union($this->generalizeType($constantArraysA->getIterableValueType(), $constantArraysB->getIterableValueType(), $depth + 1));
					}
					$resultType = new ArrayType(
						$resultKeyType,
						$resultValueType,
					);
					$accessories = [];
					if (
						$constantArraysA->isIterableAtLeastOnce()->yes()
						&& $constantArraysB->isIterableAtLeastOnce()->yes()
						&& $constantArraysA->getArraySize()->getGreaterOrEqualType($this->services->phpVersion)->isSuperTypeOf($constantArraysB->getArraySize())->yes()
					) {
						$accessories[] = new NonEmptyArrayType();
					}
					if ($constantArraysA->isList()->yes() && $constantArraysB->isList()->yes()) {
						$accessories[] = new AccessoryArrayListType();
					}

					if (count($accessories) === 0) {
						$resultTypes[] = $resultType;
					} else {
						$resultTypes[] = TypeCombinator::intersect($resultType, ...$accessories);
					}
				}
			}
		} elseif (count($constantArrays['b']) > 0) {
			$resultTypes[] = TypeCombinator::union(...$constantArrays['b']);
		}

		if (count($generalArrays['a']) > 0) {
			if (count($generalArrays['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$generalArrays['a']);
			} else {
				$generalArraysA = TypeCombinator::union(...$generalArrays['a']);
				$generalArraysB = TypeCombinator::union(...$generalArrays['b']);

				$aValueType = $generalArraysA->getIterableValueType();
				$bValueType = $generalArraysB->getIterableValueType();
				if (
					$aValueType->isArray()->yes()
					&& $aValueType->isConstantArray()->no()
					&& $bValueType->isArray()->yes()
					&& $bValueType->isConstantArray()->no()
				) {
					$aDepth = self::getArrayDepth($aValueType) + $depth;
					$bDepth = self::getArrayDepth($bValueType) + $depth;
					if (
						($aDepth > self::GENERALIZED_ARRAY_DEPTH_LIMIT || $bDepth > self::GENERALIZED_ARRAY_DEPTH_LIMIT)
						&& abs($aDepth - $bDepth) > 0
					) {
						$aValueType = new MixedType();
						$bValueType = new MixedType();
					}
				}

				$resultType = new ArrayType(
					TypeCombinator::union($this->generalizeType($generalArraysA->getIterableKeyType(), $generalArraysB->getIterableKeyType(), $depth + 1)),
					TypeCombinator::union($this->generalizeType($aValueType, $bValueType, $depth + 1)),
				);

				$accessories = [];
				if ($generalArraysA->isIterableAtLeastOnce()->yes() && $generalArraysB->isIterableAtLeastOnce()->yes()) {
					$accessories[] = new NonEmptyArrayType();
				}
				if ($generalArraysA->isList()->yes() && $generalArraysB->isList()->yes()) {
					$accessories[] = new AccessoryArrayListType();
				}
				if ($generalArraysA->isOversizedArray()->yes() && $generalArraysB->isOversizedArray()->yes()) {
					$accessories[] = new OversizedArrayType();
				}

				if (count($accessories) === 0) {
					$resultTypes[] = $resultType;
				} else {
					$resultTypes[] = TypeCombinator::intersect($resultType, ...$accessories);
				}
			}
		} elseif (count($generalArrays['b']) > 0) {
			$resultTypes[] = TypeCombinator::union(...$generalArrays['b']);
		}

		if (count($constantFloats['a']) > 0) {
			if (count($constantFloats['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$constantFloats['a']);
			} else {
				$resultTypes[] = $this->generalizeConstantFloats($constantFloats['a'], $constantFloats['b'], $entryFloatMin, $entryFloatMax);
			}
		} elseif (count($constantFloats['b']) > 0) {
			$resultTypes[] = TypeCombinator::union(...$constantFloats['b']);
		}

		if (count($constantIntegers['a']) > 0) {
			if (count($constantIntegers['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$constantIntegers['a']);
			} else {
				$constantIntegersA = TypeCombinator::union(...$constantIntegers['a']);
				$constantIntegersB = TypeCombinator::union(...$constantIntegers['b']);

				if ($constantIntegersA->equals($constantIntegersB)) {
					$resultTypes[] = $constantIntegersA;
				} else {
					$min = null;
					$max = null;
					foreach ($constantIntegers['a'] as $int) {
						if ($min === null || $int->getValue() < $min) {
							$min = $int->getValue();
						}
						if ($max !== null && $int->getValue() <= $max) {
							continue;
						}

						$max = $int->getValue();
					}

					$newMin = $min;
					$newMax = $max;
					foreach ($constantIntegers['b'] as $int) {
						if ($int->getValue() > $newMax) {
							$newMax = $int->getValue();
						}
						if ($int->getValue() >= $newMin) {
							continue;
						}

						$newMin = $int->getValue();
					}

					$gotGreater = $newMax > max($max, $entryIntegerMax);
					$gotSmaller = $newMin < min($min, $entryIntegerMin);
					if ($gotGreater && $gotSmaller) {
						$resultTypes[] = new IntegerType();
					} elseif ($gotGreater) {
						$resultTypes[] = IntegerRangeType::fromInterval($newMin, null);
					} elseif ($gotSmaller) {
						$resultTypes[] = IntegerRangeType::fromInterval(null, $newMax);
					} else {
						$resultTypes[] = TypeCombinator::union($constantIntegersA, $constantIntegersB);
					}
				}
			}
		} elseif (count($constantIntegers['b']) > 0) {
			$resultTypes[] = TypeCombinator::union(...$constantIntegers['b']);
		}

		if (count($integerRanges['a']) > 0) {
			if (count($integerRanges['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$integerRanges['a']);
			} else {
				$integerRangesA = TypeCombinator::union(...$integerRanges['a']);
				$integerRangesB = TypeCombinator::union(...$integerRanges['b']);

				if ($integerRangesA->equals($integerRangesB)) {
					$resultTypes[] = $integerRangesA;
				} else {
					$min = null;
					$max = null;
					foreach ($integerRanges['a'] as $range) {
						if ($range->getMin() === null) {
							$rangeMin = PHP_INT_MIN;
						} else {
							$rangeMin = $range->getMin();
						}
						if ($range->getMax() === null) {
							$rangeMax = PHP_INT_MAX;
						} else {
							$rangeMax = $range->getMax();
						}

						if ($min === null || $rangeMin < $min) {
							$min = $rangeMin;
						}
						if ($max !== null && $rangeMax <= $max) {
							continue;
						}

						$max = $rangeMax;
					}

					$newMin = $min;
					$newMax = $max;
					foreach ($integerRanges['b'] as $range) {
						if ($range instanceof ConstantIntegerType) {
							$rangeMin = $range->getValue();
							$rangeMax = $range->getValue();
						} else {
							$rangeMin = $range->getMin() ?? PHP_INT_MIN;
							$rangeMax = $range->getMax() ?? PHP_INT_MAX;
						}

						if ($rangeMax > $newMax) {
							$newMax = $rangeMax;
						}
						if ($rangeMin >= $newMin) {
							continue;
						}

						$newMin = $rangeMin;
					}

					$gotGreater = $newMax > max($max, $entryIntegerMax);
					$gotSmaller = $newMin < min($min, $entryIntegerMin);

					if ($newMin === PHP_INT_MIN) {
						$newMin = null;
					}
					if ($newMax === PHP_INT_MAX) {
						$newMax = null;
					}

					if ($gotGreater && $gotSmaller) {
						$resultTypes[] = new IntegerType();
					} elseif ($gotGreater) {
						$resultTypes[] = IntegerRangeType::fromInterval($newMin, null);
					} elseif ($gotSmaller) {
						$resultTypes[] = IntegerRangeType::fromInterval(null, $newMax);
					} else {
						$resultTypes[] = TypeCombinator::union($integerRangesA, $integerRangesB);
					}
				}
			}
		} elseif (count($integerRanges['b']) > 0) {
			$resultTypes[] = TypeCombinator::union(...$integerRanges['b']);
		}

		// float ranges widen like integer ranges above: a bound that moved
		// between the iterations is opened, so a loop accumulating a bounded
		// float does not stop at the range the last iteration reached
		if (count($floatRanges['a']) > 0) {
			if (count($floatRanges['b']) === 0) {
				$resultTypes[] = TypeCombinator::union(...$floatRanges['a']);
			} else {
				$floatRangesA = TypeCombinator::union(...$floatRanges['a']);
				$floatRangesB = TypeCombinator::union(...$floatRanges['b']);

				if ($floatRangesA->equals($floatRangesB)) {
					$resultTypes[] = $floatRangesA;
				} else {
					$min = INF;
					$max = -INF;
					foreach ($floatRanges['a'] as $range) {
						$min = min($min, $range->getMin());
						$max = max($max, $range->getMax());
					}

					$newMin = $min;
					$newMax = $max;
					foreach ($floatRanges['b'] as $range) {
						$newMin = min($newMin, $range->getMin());
						$newMax = max($newMax, $range->getMax());
					}

					$gotGreater = $newMax > max($max, $entryFloatMax);
					$gotSmaller = $newMin < min($min, $entryFloatMin);

					if ($gotGreater && $gotSmaller) {
						$resultTypes[] = new FloatType();
					} elseif ($gotGreater) {
						$resultTypes[] = FloatRangeType::fromInterval($newMin, INF);
					} elseif ($gotSmaller) {
						$resultTypes[] = FloatRangeType::fromInterval(-INF, $newMax);
					} else {
						$resultTypes[] = TypeCombinator::union($floatRangesA, $floatRangesB);
					}
				}
			}
		} elseif (count($floatRanges['b']) > 0) {
			$resultTypes[] = TypeCombinator::union(...$floatRanges['b']);
		}

		// an accessory a type of the other pass may lack would leave that
		// type out of the widened one, and a convergence would keep walking
		// back to it
		$bTypes = $this->flattenUnionForGeneralization($b);
		$accessoryTypes = [];
		foreach (TypeUtils::getAccessoryTypes($a) as $accessoryType) {
			$accessoryType = $accessoryType->generalize(GeneralizePrecision::moreSpecific());
			foreach ($bTypes as $bType) {
				if ($accessoryType->isSuperTypeOf($bType)->maybe()) {
					continue 2;
				}
			}
			$accessoryTypes[] = $accessoryType;
		}

		$combined = TypeCombinator::union(...$resultTypes, ...$emptyArrays, ...$otherTypes);
		if ($wrapBenevolent) {
			$combined = TypeUtils::toBenevolentUnion($combined);
		}

		return TypeCombinator::union(TypeCombinator::intersect(
			$combined,
			...$accessoryTypes,
		), ...$otherTypes);
	}

	/**
	 * Constant floats widen like the constant integers in generalizeType(): a
	 * bound that moved between the iterations is opened. NAN has no place in
	 * the order, so it is set aside and added back to the result.
	 *
	 * @param non-empty-list<ConstantFloatType> $a
	 * @param non-empty-list<ConstantFloatType> $b
	 */
	private function generalizeConstantFloats(array $a, array $b, float $entryMin, float $entryMax): Type
	{
		$constantFloatsA = TypeCombinator::union(...$a);
		$constantFloatsB = TypeCombinator::union(...$b);
		if ($constantFloatsA->equals($constantFloatsB)) {
			return $constantFloatsA;
		}

		$hasNan = false;
		$orderedA = [];
		foreach ($a as $float) {
			if (is_nan($float->getValue())) {
				$hasNan = true;
				continue;
			}
			$orderedA[] = $float;
		}
		$orderedB = [];
		foreach ($b as $float) {
			if (is_nan($float->getValue())) {
				$hasNan = true;
				continue;
			}
			$orderedB[] = $float;
		}

		if ($orderedA === [] || $orderedB === []) {
			$result = TypeCombinator::union(...$orderedA, ...$orderedB);
		} else {
			$min = INF;
			$max = -INF;
			foreach ($orderedA as $float) {
				$min = min($min, $float->getValue());
				$max = max($max, $float->getValue());
			}

			$newMin = $min;
			$newMax = $max;
			foreach ($orderedB as $float) {
				$newMin = min($newMin, $float->getValue());
				$newMax = max($newMax, $float->getValue());
			}

			$gotGreater = $newMax > max($max, $entryMax);
			$gotSmaller = $newMin < min($min, $entryMin);
			if ($gotGreater && $gotSmaller) {
				$result = new FloatType();
			} elseif ($gotGreater) {
				$result = FloatRangeType::fromInterval($newMin, INF);
			} elseif ($gotSmaller) {
				$result = FloatRangeType::fromInterval(-INF, $newMax);
			} else {
				$result = TypeCombinator::union(...$orderedA, ...$orderedB);
			}
		}

		if ($hasNan) {
			return TypeCombinator::union($result, new ConstantFloatType(NAN));
		}

		return $result;
	}

	/**
	 * Widens two shapes, or unions of shapes, offset by offset into one shape. An offset
	 * missing on one side keeps the value of the other side and becomes optional.
	 *
	 * Whether a value nests deeper in every pass is judged by the offset in $allA and
	 * $allB, the unions the shapes come from: a single shape can hold an empty array
	 * where its partner holds a nested one, like a group without items yet.
	 */
	private function generalizeShapesKeyByKey(Type $a, Type $b, int $depth, Type $allA, Type $allB): Type
	{
		$resultArrayBuilder = ConstantArrayTypeBuilder::createEmpty();
		$keyTypes = TypeUtils::flattenTypes(TypeCombinator::union($a->getIterableKeyType(), $b->getIterableKeyType()));

		// the shape keeps the key order of the two shapes it widens when they list the same keys in it; keys
		// only one of them lists can be added in any order by the passes of a loop
		$aShapes = $a->getConstantArrays();
		$bShapes = $b->getConstantArrays();
		if (count($aShapes) === 1 && count($bShapes) === 1) {
			$mergedKeyTypes = $aShapes[0]->getKeyTypesInMergedOrderWith($bShapes[0]);
			if (
				$mergedKeyTypes !== null
				&& count($mergedKeyTypes) === count($keyTypes)
				&& count($mergedKeyTypes) === count($aShapes[0]->getKeyTypes())
				&& count($mergedKeyTypes) === count($bShapes[0]->getKeyTypes())
			) {
				$keyTypes = $mergedKeyTypes;
				$resultArrayBuilder->makeKeyOrderKnown();
			}
		}

		foreach ($keyTypes as $keyType) {
			$aHasOffset = $a->hasOffsetValueType($keyType);
			$bHasOffset = $b->hasOffsetValueType($keyType);
			$optional = !$aHasOffset->and($bHasOffset)->negate()->no();
			if ($aHasOffset->no()) {
				$resultArrayBuilder->setOffsetValueType($keyType, $b->getOffsetValueType($keyType), true);
				continue;
			}
			if ($bHasOffset->no()) {
				$resultArrayBuilder->setOffsetValueType($keyType, $a->getOffsetValueType($keyType), true);
				continue;
			}

			$aOffsetValueType = $a->getOffsetValueType($keyType);
			$bOffsetValueType = $b->getOffsetValueType($keyType);
			$aDepth = self::getArrayDepth($allA->getOffsetValueType($keyType)) + $depth;
			$bDepth = self::getArrayDepth($allB->getOffsetValueType($keyType)) + $depth;
			// a value nested deeper in every pass, like `$x = [$x]`, would
			// otherwise keep growing until the loop runs out of passes
			if (($aDepth > self::GENERALIZED_ARRAY_DEPTH_LIMIT || $bDepth > self::GENERALIZED_ARRAY_DEPTH_LIMIT) && $aDepth !== $bDepth) {
				$resultArrayBuilder->setOffsetValueType($keyType, new MixedType(), $optional);
				continue;
			}
			$resultArrayBuilder->setOffsetValueType(
				$keyType,
				$this->generalizeType($aOffsetValueType, $bOffsetValueType, $depth + 1),
				$optional,
			);
		}

		return $resultArrayBuilder->getArray();
	}

	/**
	 * Pairs each shape of $a with the shape of $b that has the same required keys,
	 * or, among several such shapes, with the only one that holds it, when there are
	 * at least two shapes and every shape on both sides has exactly one partner.
	 *
	 * @return list<array{ConstantArrayType, ConstantArrayType}>|null
	 */
	private static function pairShapes(Type $a, Type $b): ?array
	{
		$aShapes = $a->getConstantArrays();
		$bShapes = $b->getConstantArrays();
		if (count($aShapes) < 2 || count($aShapes) !== count($bShapes)) {
			return null;
		}

		$bSignatures = [];
		foreach ($bShapes as $i => $bShape) {
			$bSignatures[$i] = self::getRequiredKeysSignature($bShape);
		}

		$pairs = [];
		foreach ($aShapes as $aShape) {
			$signature = self::getRequiredKeysSignature($aShape);
			$candidates = array_keys($bSignatures, $signature, true);
			if (count($candidates) > 1) {
				$candidates = array_values(array_filter(
					$candidates,
					static fn (int $i): bool => $bShapes[$i]->isSuperTypeOf($aShape)->yes(),
				));
			}
			if (count($candidates) !== 1) {
				return null;
			}
			$pairs[] = [$aShape, $bShapes[$candidates[0]]];
			unset($bSignatures[$candidates[0]]);
		}

		return $pairs;
	}

	private static function getRequiredKeysSignature(ConstantArrayType $shape): string
	{
		$keys = [];
		foreach ($shape->getKeyTypes() as $i => $keyType) {
			if ($shape->isOptionalKey($i)) {
				continue;
			}
			$keys[] = ($keyType instanceof ConstantIntegerType ? 'i:' : 's:') . $keyType->getValue();
		}
		sort($keys);

		return implode("\0", $keys);
	}

	private static function getArrayDepth(Type $type): int
	{
		$depth = 0;
		$arrays = TypeUtils::toBenevolentUnion($type)->getArrays();
		while (count($arrays) > 0) {
			$temp = $type->getIterableValueType();
			$type = $temp;
			$arrays = TypeUtils::toBenevolentUnion($type)->getArrays();
			$depth++;
		}

		return $depth;
	}

	public function equals(self $otherScope): bool
	{
		if (!$this->context->equals($otherScope->context)) {
			return false;
		}

		if (!$this->compareVariableTypeHolders($this->expressionTypes, $otherScope->expressionTypes)) {
			return false;
		}
		if (!$this->compareVariableTypeHolders($this->nativeExpressionTypes, $otherScope->nativeExpressionTypes)) {
			return false;
		}

		return $this->compareConditionalExpressions($this->conditionalExpressions, $otherScope->conditionalExpressions);
	}

	/** Whether an expression both scopes track has a different type or holds a different value in this one. */
	public function changesTypesTrackedBy(self $before): bool
	{
		if ($this === $before) {
			return false;
		}

		foreach ($before->expressionTypes as $exprString => $typeHolder) {
			$currentTypeHolder = $this->expressionTypes[$exprString] ?? null;
			if (
				$currentTypeHolder !== null
				&& $currentTypeHolder !== $typeHolder
				&& ($currentTypeHolder->getValueId() !== $typeHolder->getValueId() || !$currentTypeHolder->equals($typeHolder))
			) {
				return true;
			}
		}

		return false;
	}

	/** Whether both scopes track the same types for the properties, offsets and calls in the expression. */
	public function tracksSameTypesIn(Expr $expr, self $other, bool $useNativeTypes): bool
	{
		$types = $useNativeTypes && !$this->nativeTypesPromoted ? $this->nativeExpressionTypes : $this->expressionTypes;
		$otherTypes = $useNativeTypes && !$other->nativeTypesPromoted ? $other->nativeExpressionTypes : $other->expressionTypes;
		if ($types === $otherTypes) {
			return true;
		}

		$key = $this->getNodeKey($expr);
		foreach ($types + $otherTypes as $exprString => $typeHolder) {
			$otherTypeHolder = $otherTypes[$exprString] ?? null;
			if (
				($types[$exprString] ?? null) === $otherTypeHolder
				|| !str_contains($key, (string) $exprString)
				|| $typeHolder->getExpr() instanceof Variable
			) {
				continue;
			}
			if (
				$otherTypeHolder === null
				|| !array_key_exists($exprString, $types)
				|| !$typeHolder->equals($otherTypeHolder)
			) {
				return false;
			}
		}

		return true;
	}

	/** Whether this scope already has everything that changed between the two given scopes. */
	public function containsChangesBetween(self $before, self $after): bool
	{
		if ($before === $after) {
			return true;
		}

		if ($this->nativeTypesPromoted) {
			$before = $before->doNotTreatPhpDocTypesAsCertain();
			$after = $after->doNotTreatPhpDocTypesAsCertain();
		}

		return $this->containsTypeHolderChanges($this->expressionTypes, $before->expressionTypes, $after->expressionTypes)
			&& $this->containsTypeHolderChanges($this->nativeExpressionTypes, $before->nativeExpressionTypes, $after->nativeExpressionTypes);
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $typeHolders
	 * @param array<string, ExpressionTypeHolder> $typeHoldersBefore
	 * @param array<string, ExpressionTypeHolder> $typeHoldersAfter
	 */
	private function containsTypeHolderChanges(array $typeHolders, array $typeHoldersBefore, array $typeHoldersAfter): bool
	{
		if ($typeHoldersBefore === $typeHoldersAfter) {
			return true;
		}

		foreach ($typeHoldersAfter as $exprString => $typeHolder) {
			$typeHolderBefore = $typeHoldersBefore[$exprString] ?? null;
			if (
				$typeHolderBefore !== null
				&& (
					$typeHolderBefore === $typeHolder
					|| ($typeHolderBefore->getValueId() === $typeHolder->getValueId() && $typeHolderBefore->equals($typeHolder))
				)
			) {
				continue;
			}
			if (
				!isset($typeHolders[$exprString])
				|| $typeHolders[$exprString]->getValueId() !== $typeHolder->getValueId()
				|| !$typeHolders[$exprString]->equals($typeHolder)
			) {
				return false;
			}
		}

		return array_intersect_key(array_diff_key($typeHoldersBefore, $typeHoldersAfter), $typeHolders) === [];
	}

	/**
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $otherConditionalExpressions
	 */
	private function compareConditionalExpressions(array $conditionalExpressions, array $otherConditionalExpressions): bool
	{
		if (count($conditionalExpressions) !== count($otherConditionalExpressions)) {
			return false;
		}
		foreach ($conditionalExpressions as $exprString => $holders) {
			if (!isset($otherConditionalExpressions[$exprString])) {
				return false;
			}
			$otherHolders = $otherConditionalExpressions[$exprString];
			if (count($holders) !== count($otherHolders)) {
				return false;
			}
			foreach ($holders as $key => $holder) {
				if (!isset($otherHolders[$key])) {
					return false;
				}
				$otherHolder = $otherHolders[$key];
				if (!$holder->getTypeHolder()->equals($otherHolder->getTypeHolder())) {
					return false;
				}
				$conditions = $holder->getConditionExpressionTypeHolders();
				$otherConditions = $otherHolder->getConditionExpressionTypeHolders();
				if (count($conditions) !== count($otherConditions)) {
					return false;
				}
				foreach ($conditions as $conditionExprString => $conditionHolder) {
					if (!isset($otherConditions[$conditionExprString])) {
						return false;
					}
					if (!$conditionHolder->equals($otherConditions[$conditionExprString])) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * @param array<string, ExpressionTypeHolder> $variableTypeHolders
	 * @param array<string, ExpressionTypeHolder> $otherVariableTypeHolders
	 */
	private function compareVariableTypeHolders(array $variableTypeHolders, array $otherVariableTypeHolders): bool
	{
		if (count($variableTypeHolders) !== count($otherVariableTypeHolders)) {
			return false;
		}
		foreach ($variableTypeHolders as $variableExprString => $variableTypeHolder) {
			if (!isset($otherVariableTypeHolders[$variableExprString])) {
				return false;
			}

			if (!$variableTypeHolder->getCertainty()->equals($otherVariableTypeHolders[$variableExprString]->getCertainty())) {
				return false;
			}

			if (!$variableTypeHolder->equalTypes($otherVariableTypeHolders[$variableExprString])) {
				return false;
			}
		}

		$sharedValues = self::describeSharedValues($variableTypeHolders);
		$otherSharedValues = self::describeSharedValues($otherVariableTypeHolders);

		return count($sharedValues) === count($otherSharedValues)
			&& array_diff_assoc($sharedValues, $otherSharedValues) === [];
	}

	/**
	 * For each variable or property that holds the same value as another one, all
	 * those holding that value. Two scopes that know the same ones to be equal
	 * give the same descriptions, whatever IDs they know the values under.
	 *
	 * The ID of a value bound by a foreach is the same in every scope, and says
	 * something about a variable that shares it with no other one, so it is a
	 * part of the description.
	 *
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @return array<string, string>
	 */
	private static function describeSharedValues(array $expressionTypes): array
	{
		$groups = [];
		foreach ($expressionTypes as $exprString => $holder) {
			$valueId = $holder->getValueId();
			if ($valueId === null) {
				continue;
			}
			$groups[$valueId][] = $exprString;
		}

		$descriptions = [];
		foreach ($groups as $valueId => $group) {
			if (count($group) < 2 && $valueId > 0) {
				continue;
			}
			sort($group, SORT_STRING);
			$description = implode(' ', $group);
			if ($valueId < 0) {
				$description .= ' ' . $valueId;
			}
			foreach ($group as $exprString) {
				$descriptions[$exprString] = $description;
			}
		}

		return $descriptions;
	}

	/**
	 * @api
	 * @deprecated Use canReadProperty() or canWriteProperty()
	 */
	public function canAccessProperty(PropertyReflection $propertyReflection): bool
	{
		if ($propertyReflection instanceof UnionTypePropertyReflection && $this->services->checkUnionReceiverMembers) {
			foreach ($propertyReflection->getProperties() as $memberPropertyReflection) {
				if (!$this->canAccessProperty($memberPropertyReflection)) {
					return false;
				}
			}

			return true;
		}

		return $this->canAccessClassMember($propertyReflection);
	}

	/** @api */
	public function canReadProperty(ExtendedPropertyReflection $propertyReflection): bool
	{
		// the property of a union is accessed on any one of its members
		if ($propertyReflection instanceof UnionTypePropertyReflection && $this->services->checkUnionReceiverMembers) {
			foreach ($propertyReflection->getProperties() as $memberPropertyReflection) {
				if (!$this->canReadProperty($memberPropertyReflection)) {
					return false;
				}
			}

			return true;
		}

		return $this->canAccessClassMember($propertyReflection);
	}

	/** @api */
	public function canWriteProperty(ExtendedPropertyReflection $propertyReflection): bool
	{
		if ($propertyReflection instanceof UnionTypePropertyReflection && $this->services->checkUnionReceiverMembers) {
			foreach ($propertyReflection->getProperties() as $memberPropertyReflection) {
				if (!$this->canWriteProperty($memberPropertyReflection)) {
					return false;
				}
			}

			return true;
		}

		if (!$propertyReflection->isPrivateSet() && !$propertyReflection->isProtectedSet()) {
			return $this->canAccessClassMember($propertyReflection);
		}

		$supportsAsymmetricVisibility = $this->getPhpVersion()->supportsAsymmetricVisibility();
		if ($this->services->checkWholePhpVersionRange ? $supportsAsymmetricVisibility->no() : !$supportsAsymmetricVisibility->yes()) {
			return $this->canAccessClassMember($propertyReflection);
		}

		$propertyDeclaringClass = $propertyReflection->getDeclaringClass();
		$canAccessClassMember = static function (ClassReflection $classReflection) use ($propertyReflection, $propertyDeclaringClass) {
			if ($propertyReflection->isPrivateSet()) {
				return $classReflection->getName() === $propertyDeclaringClass->getName();
			}

			// protected set

			if (
				$classReflection->getName() === $propertyDeclaringClass->getName()
				|| $classReflection->isSubclassOfClass($propertyDeclaringClass->removeFinalKeywordOverride())
			) {
				return true;
			}

			return $propertyReflection->getDeclaringClass()->isSubclassOfClass($classReflection);
		};

		foreach ($this->inClosureBindScopeClasses as $inClosureBindScopeClass) {
			if (!$this->services->reflectionProvider->hasClass($inClosureBindScopeClass)) {
				continue;
			}

			if ($canAccessClassMember($this->services->reflectionProvider->getClass($inClosureBindScopeClass))) {
				return true;
			}
		}

		if ($this->isInClass()) {
			return $canAccessClassMember($this->getClassReflection());
		}

		return false;
	}

	/** @api */
	public function canCallMethod(MethodReflection $methodReflection): bool
	{
		if ($methodReflection instanceof UnionTypeMethodReflection && $this->services->checkUnionReceiverMembers) {
			foreach ($methodReflection->getMethods() as $memberMethodReflection) {
				if (!$this->canCallMethod($memberMethodReflection)) {
					return false;
				}
			}

			return true;
		}

		if ($this->canAccessClassMember($methodReflection)) {
			return true;
		}

		return $this->canAccessClassMember($methodReflection->getPrototype());
	}

	/** @api */
	public function canAccessConstant(ClassConstantReflection $constantReflection): bool
	{
		if ($constantReflection instanceof UnionTypeClassConstantReflection && $this->services->checkUnionReceiverMembers) {
			foreach ($constantReflection->getConstants() as $memberConstantReflection) {
				if (!$this->canAccessConstant($memberConstantReflection)) {
					return false;
				}
			}

			return true;
		}

		return $this->canAccessClassMember($constantReflection);
	}

	private function canAccessClassMember(ClassMemberReflection $classMemberReflection): bool
	{
		if ($classMemberReflection->isPublic()) {
			return true;
		}

		$classMemberDeclaringClass = $classMemberReflection->getDeclaringClass();
		$canAccessClassMember = static function (ClassReflection $classReflection) use ($classMemberReflection, $classMemberDeclaringClass) {
			if ($classMemberReflection->isPrivate()) {
				return $classReflection->getName() === $classMemberDeclaringClass->getName();
			}

			// protected

			if (
				$classReflection->getName() === $classMemberDeclaringClass->getName()
				|| $classReflection->isSubclassOfClass($classMemberDeclaringClass->removeFinalKeywordOverride())
			) {
				return true;
			}

			return $classMemberReflection->getDeclaringClass()->isSubclassOfClass($classReflection);
		};

		foreach ($this->inClosureBindScopeClasses as $inClosureBindScopeClass) {
			if (!$this->services->reflectionProvider->hasClass($inClosureBindScopeClass)) {
				continue;
			}

			if ($canAccessClassMember($this->services->reflectionProvider->getClass($inClosureBindScopeClass))) {
				return true;
			}
		}

		if ($this->isInClass()) {
			return $canAccessClassMember($this->getClassReflection());
		}

		return false;
	}

	/**
	 * @return string[]
	 */
	public function debug(): array
	{
		$descriptions = [];
		foreach ($this->expressionTypes as $name => $variableTypeHolder) {
			$key = sprintf('%s (%s)', $name, $variableTypeHolder->getCertainty()->describe());
			$descriptions[$key] = $variableTypeHolder->getType()->describe(VerbosityLevel::precise());
		}
		foreach ($this->nativeExpressionTypes as $exprString => $nativeTypeHolder) {
			$key = sprintf('native %s (%s)', $exprString, $nativeTypeHolder->getCertainty()->describe());
			$descriptions[$key] = $nativeTypeHolder->getType()->describe(VerbosityLevel::precise());
		}

		foreach (array_keys($this->currentlyAssignedExpressions) as $exprString) {
			$descriptions[sprintf('currently assigned %s', $exprString)] = 'true';
		}

		foreach (array_keys($this->currentlyAllowedUndefinedExpressions) as $exprString) {
			$descriptions[sprintf('currently allowed undefined %s', $exprString)] = 'true';
		}

		foreach ($this->conditionalExpressions as $exprString => $holders) {
			foreach (array_values($holders) as $i => $holder) {
				$key = sprintf('condition about %s #%d', $exprString, $i + 1);
				$parts = [];
				foreach ($holder->getConditionExpressionTypeHolders() as $conditionalExprString => $expressionTypeHolder) {
					$parts[] = $conditionalExprString . '=' . $expressionTypeHolder->getType()->describe(VerbosityLevel::precise());
				}
				$condition = implode(' && ', $parts);
				$descriptions[$key] = sprintf(
					'if %s then %s is %s (%s)',
					$condition,
					$exprString,
					$holder->getTypeHolder()->getType()->describe(VerbosityLevel::precise()),
					$holder->getTypeHolder()->getCertainty()->describe(),
				);
			}
		}

		return $descriptions;
	}

	public function filterTypeWithMethod(Type $typeWithMethod, string $methodName): ?Type
	{
		if ($typeWithMethod instanceof UnionType) {
			$typeWithMethod = $typeWithMethod->filterTypes(static fn (Type $innerType) => $innerType->hasMethod($methodName)->yes());
			if ($typeWithMethod instanceof NeverType) {
				return null;
			}
		} elseif (!$typeWithMethod->hasMethod($methodName)->yes()) {
			return null;
		}

		return $typeWithMethod;
	}

	/** @api */
	public function getMethodReflection(Type $typeWithMethod, string $methodName): ?ExtendedMethodReflection
	{
		$type = $this->filterTypeWithMethod($typeWithMethod, $methodName);
		if ($type === null) {
			return null;
		}

		return $type->getMethod($methodName, $this);
	}

	public function getNakedMethod(Type $typeWithMethod, string $methodName): ?ExtendedMethodReflection
	{
		$type = $this->filterTypeWithMethod($typeWithMethod, $methodName);
		if ($type === null) {
			return null;
		}

		return $type->getUnresolvedMethodPrototype($methodName, $this)->getNakedMethod();
	}

	/**
	 * @api
	 * @deprecated Use getInstancePropertyReflection or getStaticPropertyReflection instead
	 */
	public function getPropertyReflection(Type $typeWithProperty, string $propertyName): ?ExtendedPropertyReflection
	{
		if ($typeWithProperty instanceof UnionType) {
			$typeWithProperty = $typeWithProperty->filterTypes(static fn (Type $innerType) => $innerType->hasProperty($propertyName)->yes());
			if ($typeWithProperty instanceof NeverType) {
				return null;
			}
		} elseif (!$typeWithProperty->hasProperty($propertyName)->yes()) {
			return null;
		}

		return $typeWithProperty->getProperty($propertyName, $this);
	}

	/** @api */
	public function getInstancePropertyReflection(Type $typeWithProperty, string $propertyName): ?ExtendedPropertyReflection
	{
		if ($typeWithProperty instanceof UnionType) {
			$typeWithProperty = $typeWithProperty->filterTypes(static fn (Type $innerType) => $innerType->hasInstanceProperty($propertyName)->yes());
			if ($typeWithProperty instanceof NeverType) {
				return null;
			}
		}
		if (!$typeWithProperty->hasInstanceProperty($propertyName)->yes()) {
			return null;
		}

		return $typeWithProperty->getInstanceProperty($propertyName, $this);
	}

	/** @api */
	public function getStaticPropertyReflection(Type $typeWithProperty, string $propertyName): ?ExtendedPropertyReflection
	{
		if ($typeWithProperty instanceof UnionType) {
			$typeWithProperty = $typeWithProperty->filterTypes(static fn (Type $innerType) => $innerType->hasStaticProperty($propertyName)->yes());
			if ($typeWithProperty instanceof NeverType) {
				return null;
			}
		}
		if (!$typeWithProperty->hasStaticProperty($propertyName)->yes()) {
			return null;
		}

		return $typeWithProperty->getStaticProperty($propertyName, $this);
	}

	public function getConstantReflection(Type $typeWithConstant, string $constantName): ?ClassConstantReflection
	{
		if ($typeWithConstant instanceof UnionType) {
			$typeWithConstant = $typeWithConstant->filterTypes(static fn (Type $innerType) => $innerType->hasConstant($constantName)->yes());

			if ($typeWithConstant instanceof NeverType) {
				return null;
			}
		} elseif (!$typeWithConstant->hasConstant($constantName)->yes()) {
			return null;
		}

		return $typeWithConstant->getConstant($constantName);
	}

	public function getConstantExplicitTypeFromConfig(string $constantName, Type $constantType): Type
	{
		return $this->services->constantResolver->resolveConstantType($constantName, $constantType);
	}

	/**
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function getConstantTypes(): array
	{
		$constantTypes = [];
		foreach ($this->expressionTypes as $exprString => $typeHolder) {
			$expr = $typeHolder->getExpr();
			if (!$expr instanceof ConstFetch) {
				continue;
			}
			$constantTypes[$exprString] = $typeHolder;
		}
		return $constantTypes;
	}

	private function getGlobalConstantType(Name $name): ?Type
	{
		// the namespace only takes part for a name that is not already fully qualified
		$namespace = $name->isFullyQualified() ? null : $this->getNamespace();
		$nameString = $name->toString();
		$cacheKey = get_class($name) . "\0" . $nameString . "\0" . ($namespace ?? "\0");

		$exprStrings = self::$globalConstantFetchKeys[$cacheKey] ?? null;
		if ($exprStrings === null) {
			$exprStrings = [];
			foreach (self::createGlobalConstantFetches($name, $nameString, $namespace) as $constFetch) {
				$exprStrings[] = $this->getNodeKey($constFetch);
			}

			if (count(self::$globalConstantFetchKeys) < self::GLOBAL_CONSTANT_FETCH_KEYS_LIMIT) {
				self::$globalConstantFetchKeys[$cacheKey] = $exprStrings;
			}
		}

		foreach ($exprStrings as $i => $exprString) {
			// what hasExpressionType() does for a node that is not a Variable: the
			// key is all it looks at, and the key is exactly what is memoized above
			$typeHolder = $this->expressionTypes[$exprString] ?? null;
			if ($typeHolder === null || !$typeHolder->getCertainty()->yes()) {
				continue;
			}

			return $this->getType(self::createGlobalConstantFetches($name, $nameString, $namespace)[$i]);
		}

		return null;
	}

	/**
	 * The nodes a global constant name is looked up as, in priority order: the
	 * current namespace's constant, the global one, then the name as written.
	 *
	 * Fresh nodes on every call by design - everything that keys on node identity
	 * (ExpressionResultStorage, NodeScopeResolver's processed-node guards) must
	 * keep seeing a node of its own; only the keys they print as are memoized.
	 *
	 * @param non-empty-string $nameString
	 * @return list<ConstFetch>
	 */
	private static function createGlobalConstantFetches(Name $name, string $nameString, ?string $namespace): array
	{
		$fetches = [];
		if ($namespace !== null) {
			$fetches[] = new ConstFetch(new FullyQualified([$namespace, $nameString]));
		}

		$fetches[] = new ConstFetch(new FullyQualified($nameString));
		$fetches[] = new ConstFetch($name);

		return $fetches;
	}

	/**
	 * @return array<string, ExpressionTypeHolder>
	 */
	private function getNativeConstantTypes(): array
	{
		$constantTypes = [];
		foreach ($this->nativeExpressionTypes as $exprString => $typeHolder) {
			$expr = $typeHolder->getExpr();
			if (!$expr instanceof ConstFetch) {
				continue;
			}
			$constantTypes[$exprString] = $typeHolder;
		}
		return $constantTypes;
	}

	public function getIterableKeyType(Type $iteratee): Type
	{
		if ($iteratee instanceof UnionType) {
			$filtered = $iteratee->filterTypes(static fn (Type $innerType) => $innerType->isIterable()->yes());
			if (!$filtered instanceof NeverType) {
				$iteratee = $filtered;
			}
		}

		return $iteratee->getIterableKeyType();
	}

	public function getIterableValueType(Type $iteratee): Type
	{
		if ($iteratee instanceof UnionType) {
			$filtered = $iteratee->filterTypes(static fn (Type $innerType) => $innerType->isIterable()->yes());
			if (!$filtered instanceof NeverType) {
				$iteratee = $filtered;
			}
		}

		return $iteratee->getIterableValueType();
	}

	public function getPhpVersion(): PhpVersions
	{
		// The same scope is asked over and over - on every property fetch, among others - and the
		// answer depends only on its expression types. While they are untouched, both properties
		// hold the same array and the comparison is a pointer check; a write in place separates
		// them and the answer is computed again.
		if ($this->phpVersion !== null && $this->phpVersionExpressionTypes === $this->expressionTypes) {
			return $this->phpVersion;
		}

		$this->phpVersionExpressionTypes = $this->expressionTypes;

		return $this->phpVersion = $this->resolvePhpVersion();
	}

	private function resolvePhpVersion(): PhpVersions
	{
		$constType = $this->getGlobalConstantType(new Name('PHP_VERSION_ID'));
		if ($constType !== null && !$this->isOverallPhpVersionRange($constType)) {
			if (
				$constType instanceof IntegerRangeType
				&& $constType->getMin() === ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID
				&& $constType->getMax() !== null
				&& $this->getConfiguredPhpVersionRange() === null
			) {
				// A guard like `PHP_VERSION_ID < 80400` only gives an upper bound. Without
				// a configured version range, the lower bound is merely the lowest version
				// PHPStan knows, while outside the guard the single analysed PHP version
				// applies. Keep the lower bound at that version, or as close to it as
				// the guard allows.
				$maxVersionId = $constType->getMax();
				return new PhpVersions(IntegerRangeType::fromInterval(
					min($this->services->phpVersion->getVersionId(), $maxVersionId),
					$maxVersionId,
				));
			}

			return new PhpVersions($constType);
		}

		$configuredRange = $this->getConfiguredPhpVersionRange();
		if ($configuredRange !== null) {
			return new PhpVersions($configuredRange);
		}

		return new PhpVersions(new ConstantIntegerType($this->services->phpVersion->getVersionId()));
	}

	/**
	 * The analysed PHP version range comes either from the NEON phpVersion min/max
	 * config or from the composer.json "require.php" constraint - the very same
	 * source ConstantResolver narrows PHP_VERSION_ID with, so that
	 * Scope::getPhpVersion() never contradicts the PHP_VERSION_ID constant.
	 * Null when neither is set and a single PHP version is analysed.
	 */
	private function getConfiguredPhpVersionRange(): ?Type
	{
		[$minPhpVersion, $maxPhpVersion] = $this->services->configuredPhpVersionRangeHelper->getVersionRange();
		if (
			$minPhpVersion === null
			&& ($maxPhpVersion === null || $maxPhpVersion->getVersionId() === PhpVersionFactory::MAX_PHP_VERSION)
		) {
			return null;
		}

		return IntegerRangeType::fromInterval(
			$minPhpVersion !== null ? $minPhpVersion->getVersionId() : ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID,
			$maxPhpVersion?->getVersionId(),
		);
	}

	/**
	 * Whether the type carries no information about the analysed PHP version,
	 * i.e. it spans everything PHPStan is able to analyse.
	 */
	private function isOverallPhpVersionRange(Type $type): bool
	{
		return $type instanceof IntegerRangeType
			&& $type->getMin() === ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID
			&& ($type->getMax() === null || $type->getMax() === PhpVersionFactory::MAX_PHP_VERSION);
	}

	public function invokeNodeCallback(Node $node): void
	{
		$nodeCallback = $this->services->nodeCallback;
		if ($nodeCallback === null) {
			throw new ShouldNotHappenException('Node callback is not present in this scope');
		}

		$nodeCallback($node, $this);
	}

	/**
	 * @template TNodeType of Node
	 * @template TValue
	 * @param class-string<Collector<TNodeType, TValue>> $collectorType
	 * @param TValue $data
	 */
	public function emitCollectedData(string $collectorType, mixed $data): void
	{
		$nodeCallback = $this->services->nodeCallback;
		if ($nodeCallback === null) {
			throw new ShouldNotHappenException('Node callback is not present in this scope');
		}

		$nodeCallback(new EmitCollectedDataNode($collectorType, $data), $this);
	}

	public function trackValueDependency(string $extensionClass, string $key): void
	{
		// a scope without a node callback is outside the walk of the analysed file - see ValueDependencyCollector
		$this->services->container->getByType(ValueDependencyCollector::class)->record($extensionClass, $key, $this, $this->services->nodeCallback !== null);
	}

	public function trackFileDependency(string $file): void
	{
		$this->services->container->getByType(ValueDependencyCollector::class)->recordFile($file, $this, $this->services->nodeCallback !== null);
	}

	public function trackDirectoryDependency(string $directory, string $pattern = '*'): void
	{
		$this->services->container->getByType(ValueDependencyCollector::class)->recordDirectory($directory, $pattern, $this, $this->services->nodeCallback !== null);
	}

	public function trackClassDependency(string $className): void
	{
		$this->services->container->getByType(ValueDependencyCollector::class)->recordClass($className, $this, $this->services->nodeCallback !== null);
	}

}
