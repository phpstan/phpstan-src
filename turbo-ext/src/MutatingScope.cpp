/*
 * PHPStanTurbo\MutatingScope — native implementation of
 * PHPStan\Analyser\MutatingScope, the class PHPStan\Analyser\MutatingScope
 * IS in a production run (reg::Class::shadow()); the PHP twin keeps its
 * body as the reference implementation and is what the prefixed
 * activation of tests/scope-family.php compares against, one process
 * holding both. The design notes below follow the twin's file order,
 * one family of methods per section.
 *
 * Design: the class, its layout, dispatch and collaborators
 * ---------------------------------------------------------
 * Class shape. Not final: NodeCallbackScope (final, native since
 * NodeCallbackScope.cpp) extends it and a third party may too. The class carries the twin's interfaces (Scope,
 * NodeCallbackInvoker, CollectedDataEmitter), so every one of their
 * methods must be declared here — linking checks that.
 *
 * Layout. The twin's properties are declared typed property slots in the
 * twin's declaration order — the seven class-body properties first
 * (resolvedTypes, nodeCallbackScope, namespace, scopeOutOfFirstLevelStatement,
 * scopeWithPromotedNativeTypes, phpVersion, phpVersionExpressionTypes), then the 32 promoted constructor
 * properties in parameter order ($namespace is the one constructor
 * parameter that is not promoted) — so the std object handlers do
 * GC/clone/free and a PHP subclass's own properties follow them. Promoted
 * properties never carry the parameter's default (IS_PROP_UNINIT until the
 * constructor writes them); the class-body ones carry theirs. The names
 * are load-bearing: ScopeOps.cpp (scopeWith(), the merge/invalidate
 * bodies) and ScopeContext.cpp (the exact-class `context` fast
 * path) resolve the twin's properties by name through
 * pt_instance_prop_offset(), and NodeCallbackScope reads
 * $this->scopeFactory, $this->context, $this->expressionTypes & co. as a
 * subclass — all of which keep working on the native class unchanged.
 *
 * Dispatch. `$this->method()` on a non-final method goes through the
 * object's class entry (thisCall(): a direct C++ call when the object is
 * exactly the native class or its method is the native handler,
 * pt_type_call() by name otherwise — NodeCallbackScope overrides
 * toNodeCallbackScope/toWalkScope/getType/getNativeType/getParentScope/
 * getScopeType/getScopeNativeType/getKeepVoidType/
 * filterByTruthyValue/filterByFalseyValue/pushInFunctionCall/popInFunctionCall
 * (its native bodies are called directly for that class: the
 * pt_node_callback_scope_* entries), and a subclass may override anything
 * else). Private methods are direct C++ calls, as PHP never dispatches
 * them.
 *
 * Collaborators. The 14 injected services (Container, InternalScopeFactory,
 * ReflectionProvider, InitializerExprTypeResolver, ExtensionsCollection,
 * ExprPrinter, TypeSpecifier, PropertyReflectionFinder, Parser,
 * ConstantResolver, ExpressionResultStorageStack, ScopeContext, PhpVersion,
 * AttributeReflectionFactory) are held as PHP objects in their slots and
 * called by name (pt_type_call) — they are PHP classes today, except
 * ScopeContext (native: ScopeContext.cpp; read through its slots when the
 * object is exactly pt_ce_scope_context, by name otherwise — the prefixed
 * harness hands the native scope a PHP context because the PHP factory's
 * create() is typed with the real name). ExpressionTypeHolder (native) is
 * read through its slots when it is one (pt_ce_expr_type_holder), by name
 * otherwise; ScopeOps' bodies through pt_scope_ops_* direct entries;
 * StaticTypeFactory and the Type constructors through their pt_* exports;
 * ExpressionResultStorageStack is a PHP class (its stack is a plain array)
 * and stays a by-name collaborator. `new` of PHP classes (ConstFetch,
 * FullyQualified, UndefinedVariableException) and static calls
 * (VolatileExpressionHelper) go through the class map (pt_type_new /
 * pt_type_call_static); the by-reference array parameters of
 * VolatileExpressionHelper are passed as fresh references and read back.
 *
 * Construction cost. LazyInternalScopeFactory::create() (1.9M/run) and
 * toNodeCallbackScope() build scopes: the constructor is zpp over the 33
 * parameters plus 37 slot writes (ZVAL_COPY into the slots, no
 * allocation besides the object; `''` → null for $namespace), and the
 * factory's create() itself stays a PHP call from here — the twin's
 * $this->scopeFactory->create(...) sites build their 18 arguments from
 * the slots (CreateArgs) and call it by name.
 *
 * Design: the type resolution core (twin 1054–1808)
 * -------------------------------------------------
 * getType() reaches ScopeOps' memo and tracked-holder fast paths through
 * direct entries (pt_scope_ops_get_type_from_cache /
 * pt_scope_ops_expression_type_by_key), TypeUtils::resolveLateResolvableTypes()
 * through pt_type_utils_resolve_late_resolvable_types(), and writes the
 * $resolvedTypes memo into its slot. The NodeScopeResolver::$guard*
 * diagnostics are read as the static properties they are (class map).
 * resolveType()'s ExpressionTypeResolverExtension sweep stays a by-name
 * call, ExprHandlerRegistry::resolve() is its direct entry
 * (pt_expr_handler_registry_resolve()); the on-demand
 * pricing (resolveTypeOfNewWorldHandlerNode & co.) goes through
 * $this->container->getByType() with the twin's compile-time class-name
 * strings, `new ExpressionResultStorage()` / findExpressionResult() /
 * duplicate() through the native storage's direct entries (which fall back
 * to the methods for a PHP twin storage — the prefixed harness's case),
 * and the ExpressionResult / ExpressionResultStorageStack collaborators by
 * name. $this->toWalkScope() is a dispatched call (NodeCallbackScope
 * overrides it): the walk scope it returns is any MutatingScope, so its
 * $nativeTypesPromoted is read through the slot when it is this class and
 * by property name otherwise. `clone $this` (withTemplateArgumentConstraints)
 * is the object's clone handler; the property write of
 * withTemplateArgumentFrame() on the factory's result goes through the
 * engine write path from the result's own class (the property is
 * protected). getClosureScopeCacheKey() builds the joined parts in a
 * smart_str and hashes them with the engine's MD5. resolveName() /
 * resolveTypeByName() use the ClassReflection and ReflectionAccess
 * readers and the StaticType / ThisType / ObjectType constructors;
 * getTypeFromValue() the ConstantTypeHelper direct entry. getKeepVoidType()
 * and getCurrentTypesOfSpecifiedExpr() go through the private
 * getScopeStateType() / resolveScopeStateType() (twin 3473 / 3490); the
 * public reflection lookups those dispatch (getInstancePropertyReflection,
 * getStaticPropertyReflection, getMethodReflection) always go through the
 * object's method, so a subclass override answers.
 *
 * Design: the in-function-call stack and the enter* families (twin 1835-2558)
 * ---------------------------------------------------------------------------
 * pushInFunctionCall() / popInFunctionCall() copy the call stack, push or
 * array_pop() it and hand it to create(); the twin's
 * `$scope->resolvedTypes = $this->resolvedTypes` goes through the engine
 * write path from the result's own class (the factory answers with any
 * MutatingScope). Both are named handlers, as are getParentScope() and
 * (later) filterByTruthyValue/filterByFalseyValue: NodeCallbackScope
 * overrides them, so a $this-dispatch must be able to identify the native
 * body. isInClassExists() / isInFunctionExists() build their
 * `\class_exists('X')` FuncCall from the node class map and ask
 * $this->getType(); the call-stack readers filter the entries that carry a
 * reflection.
 *
 * The enter* families are argument assembly: enterClass() and enterTrait()
 * build the new ScopeContext through the context's own method (by name --
 * the differential harness hands the native scope a PHP context) and pass
 * the twin's exact create() argument list. enterClassMethod(),
 * enterPropertyHook() and enterFunction() assemble a
 * PhpMethodFromParserNodeReflection / PhpFunctionFromParserNodeReflection
 * (28 / 22 constructor arguments, an Args<N> list of borrowed and owned
 * values) out of getRealParameterTypes() / getRealParameterDefaultValues()
 * / getParameterAttributes() / transformStaticType(), and hand it to
 * enterFunctionLike(), which builds the parameter tables: the
 * ConditionalTypeForParameter holders (native ConditionalExpressionHolders
 * over the native class entry), the variadic parameter's array shape, the
 * ParameterVariableOriginalValueExpr entries, and array_merge() of the
 * constant types with them (PHP's semantics: string keys of the later win,
 * integer keys are appended). The closure-bind family
 * (enterClosureBind/restoreOriginalScopeAfterClosureBind/restoreThis/
 * enterClosureCall/withClosureBindScopeClasses) rewrites the $this entry of
 * the two tables through the TablePair and reads the other scope's
 * slots directly (the parameter is class-checked against
 * pt_ce_mutating_scope), dispatching only its isInClass() by name.
 *
 * getPhpVersion(), getFunctionType() and isParameterValueNullable() sit
 * with them, out of the twin's file order (the twin dispatches the first
 * two through $this, so they are named handlers too); getPhpVersion()
 * reads the twin's PHP_MIN_ANALYZABLE_VERSION_ID / MAX_PHP_VERSION as the
 * #defines at the top of this file and builds its PhpVersions over the
 * native IntegerRangeType / ConstantIntegerType.
 *
 * Design: the function entries, assignment and specification (twin 2560-3990)
 * ---------------------------------------------------------------------------
 * This is where the twin stops answering out of one scope and starts
 * chaining: `$scope = $this->a()->b()`. The first call is a $this-dispatch;
 * every one after it runs on whatever InternalScopeFactory::create()
 * answered, which is any MutatingScope. The otherProp() / otherCall() /
 * otherPrivate() helpers cover that: a table property of another scope by
 * slot when the object is (a subclass of) the native class and by name
 * otherwise, a public method always by name, and a private method — never
 * registered, so the engine cannot find one on the native class — as the
 * native body for a native object and the object's own method otherwise.
 * The same split drives the in-place specification: specifyExpressionType()
 * opens an unpublished working copy through the factory and writes into it,
 * and assignVariable() writes holders straight into the scope the factory
 * answered (writeScopeTable(), the engine's SEPARATE_ARRAY path, never the
 * slot index of a foreign class).
 *
 * enterAnonymousFunctionWithoutReflection() and its arrow-function sibling
 * assemble the parameter and use tables (getFunctionType() narrowed by
 * getCallableParameterType(), the NodeFinder walks of
 * invalidateStaticExpressions() and the `use` filter as
 * pt_find_first_recursive() collectors), then hand them to create();
 * enterAnonymousFunction() / enterArrowFunction() only add the
 * ClosureTypeResolver's reflection and rebuild the argument list from the
 * scope their sibling answered. The invalidation family reaches ScopeOps
 * through the new pt_scope_ops_scope_with /
 * pt_scope_ops_invalidate_expression_entries /
 * pt_scope_ops_invalidate_methods_on_expression /
 * pt_scope_ops_intertwined_ref_root_variable_name direct entries (rule 4
 * forbids the class map for a shadowed class), and
 * specifyExpressionTypeInPlace()'s offset narrowing through
 * pt_static_type_factory_int_offset_accessible /
 * ..._general_offset_accessible and pt_has_offset_value_type_new().
 *
 * Design: the narrowing application and the scope merges (twin 3993-4773)
 * -----------------------------------------------------------------------
 * applySpecifiedTypes() is the batch that turns a SpecifiedTypes into a
 * scope. Its deferred augments and conditional-expression recipes are
 * evaluated against THIS scope (the application point of the narrowing)
 * before and after the batch respectively; the augment queue is a growing
 * list walked by index, which is what the twin's array_shift()/append pair
 * amounts to. The batch itself is a std::vector of TypeSpecification
 * entries collected out of getSureTypes()/getSureNotTypes()/
 * getAlternativeTypes() and std::stable_sort()ed by the twin's comparator
 * (shorter expression keys first, sure specifications before sure-not ones
 * — PHP's usort is stable). Every entry then runs on whatever scope the
 * previous one answered, so the whole loop goes through the
 * foreign-scope helpers: otherPrivate() for setExpressionCertaintyKeepingType(),
 * unsetExpression(), getCurrentTypesOfSpecifiedExpr(), isComplexUnionType(),
 * openSpecificationScope(), specifyExpressionTypeInPlace() and
 * processConditionalExpressionsAfterSpecifying(); otherProp()/otherTable()
 * for the holder maps; the public getters by name. The final create() is
 * built from that scope (fillCreateArgsFromOther()) and goes to ITS
 * factory. The holders the batch records are built with pt_holder_create()
 * — the native ExpressionTypeHolder, which is the twin's class in
 * production.
 *
 * The conditional-expression bookkeeping and the merges reach ScopeOps
 * through five new direct entries (pt_scope_ops_match_conditional_expressions,
 * ..._merge_variable_holders, ..._finish_merge,
 * ..._intersect_conditional_expressions, ..._create_conditional_expressions;
 * ..._should_invalidate_expression for the generalization), and
 * TrinaryLogic::lazyExtremeIdentity()/maxMin()/or() are the PT_TRI_* bit
 * arithmetic they are (YES = 3, MAYBE = 1, NO = 0). The three private merge
 * helpers (withoutPreciseClassConstantFetches, preserveVacuousConditional-
 * Expressions, mergeSameGuardConditionalExpressions) answer with a new
 * table, as the twin's by-value arrays do, and build their union holder
 * over pt_ce_cond_expr_holder + pt_ceh_key_build() (rule 4: never the class
 * map for a shadowed class). exitFirstLevelStatements() memoizes on the
 * scopeOutOfFirstLevelStatement slot and carries $resolvedTypes over
 * through the engine write path, like pushInFunctionCall().
 *
 * Design: the closure and loop scopes, the generalization, the
 * comparisons and the member-access queries (twin 4775-5884)
 * ---------------------------------------------------------------------
 * processClosureScope() and
 * processAlwaysIterableForeachScopeWithoutPollute() are table rewrites
 * over another scope's holders (the by-ref `use` list, the loop's final
 * scope) whose certainty arithmetic is TrinaryLogic::and() as the bitwise
 * AND it is (YES = 3, MAYBE = 1, NO = 0). generalizeWith() ->
 * generalizeWithVariableState() -> generalizeVariableTypeHolders() is the
 * loop fixed-point: the twin's `uksort(strlen <=> strlen)` is a
 * std::stable_sort over a collected entry list (PHP's sort is stable too),
 * the already-generalized expressions are re-tested through the
 * pt_scope_ops_should_invalidate_expression() direct entry, and the
 * writable-variable set is seeded from the
 * IntertwinedVariableByReferenceWithExpr holders of both scopes.
 *
 * generalizeType() is the one long body of the family: it sorts
 * the unions of both inputs, flattened, into the seven buckets the twin
 * names (constant integers / floats / booleans / strings, constant arrays,
 * general arrays, integer ranges, everything else), each bucket a pair of
 * list arrays, and rebuilds a type out of them. Every bucket test that is
 * a class test goes through the shadowed classes' own entries
 * (pt_ce_constant_integer_type & co., rule 4) and every one that is a
 * predicate through the type ops (PT_OP_IS_CONSTANT_ARRAY, PT_OP_IS_ARRAY);
 * the arithmetic of the integer and range arms is plain zend_longs with
 * ZEND_LONG_MIN/MAX for the open bounds, the shapes go through
 * pt_constant_array_type_builder_*(), and the accessories through
 * pt_non_empty_array_type_new() / pt_accessory_array_list_type_new() /
 * pt_oversized_array_type_new(). `TypeCombinator::union(...$list)` is a
 * std::vector of borrowed zvals handed to pt_type_combinator_union().
 *
 * equals() and its two private comparators walk the tables and the
 * conditional holders through the holder readers. The visibility
 * queries (canAccessProperty/canReadProperty/canWriteProperty/
 * canCallMethod/canAccessConstant) share one memberAccessibleFromScope()
 * that runs the twin's `$canAccessClassMember` closure over the
 * closure-bind classes and the scope's own class, parameterized by the
 * private predicate (isPrivate() / isPrivateSet()) the two callers pass.
 * The union-filtering member lookups (filterTypeWithMethod(),
 * getMethodReflection(), getNakedMethod(), getPropertyReflection(),
 * getInstancePropertyReflection(), getStaticPropertyReflection(),
 * getConstantReflection(), getIterableKeyType(), getIterableValueType())
 * need a PHP callable for UnionType::filterTypes(): one
 * pt_type_native_callback() holder whose state is the member name and the
 * lowercase predicate to ask of every inner type. debug() builds its
 * descriptions with the engine's spprintf and pt_type_describe_precise(),
 * and invokeNodeCallback() / emitCollectedData() enter the stored callable
 * through pt_type_call_callable().
 */

#include "TypeTraits.h"
#include "generated/MutatingScope.h"

namespace sigs = ptdecl::MutatingScope::sig;
#include "TypeOps.h"
#include "AcceptorValues.h"
#include "AnalyserValues.h"
#include "Engine.h"

#include <algorithm>
#include <string>
#include <unordered_map>
#include <unordered_set>
#include <vector>

/* md5.h carries no extern "C" guard of its own */
extern "C" {
#include "ext/standard/md5.h"
}
#include "zend_smart_str.h"

#include <cctype>
#include <cmath>
#include <limits>
#include <cstring>

zend_class_entry *pt_ce_mutating_scope = nullptr;

/* OBJ_PROP_NUM slots, in the twin's declaration order: the class-body
 * properties first, the promoted constructor properties after them */
enum : uint32_t
{
	PT_MS_PROP_RESOLVED_TYPES = 0,
	PT_MS_PROP_NODE_CALLBACK_SCOPE,
	PT_MS_PROP_NAMESPACE,
	PT_MS_PROP_SCOPE_OUT_OF_FIRST_LEVEL_STATEMENT,
	PT_MS_PROP_SCOPE_WITH_PROMOTED_NATIVE_TYPES,
	PT_MS_PROP_PHP_VERSION,
	PT_MS_PROP_PHP_VERSION_EXPRESSION_TYPES,
	PT_MS_PROP_SERVICES,
	PT_MS_PROP_SCOPE_FACTORY,
	PT_MS_PROP_CONTEXT,
	PT_MS_PROP_DECLARE_STRICT_TYPES,
	PT_MS_PROP_FUNCTION,
	PT_MS_PROP_EXPRESSION_TYPES,
	PT_MS_PROP_NATIVE_EXPRESSION_TYPES,
	PT_MS_PROP_CONDITIONAL_EXPRESSIONS,
	PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES,
	PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION,
	PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT,
	PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS,
	PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS,
	PT_MS_PROP_IN_FUNCTION_CALLS_STACK,
	PT_MS_PROP_AFTER_EXTRACT_CALL,
	PT_MS_PROP_PARENT_SCOPE,
	PT_MS_PROP_NATIVE_TYPES_PROMOTED,
	PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME,
	PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS,
	PT_MS_PROP_COUNT,
};

/* the properties of the ScopeServices object the scope's $services holds
 * (ScopeServices.php), in its declaration order */
enum : uint32_t
{
	PT_MSS_CONTAINER = 0,
	PT_MSS_REFLECTION_PROVIDER,
	PT_MSS_INITIALIZER_EXPR_TYPE_RESOLVER,
	PT_MSS_EXPRESSION_TYPE_RESOLVER_EXTENSIONS,
	PT_MSS_EXPR_PRINTER,
	PT_MSS_TYPE_SPECIFIER,
	PT_MSS_PROPERTY_REFLECTION_FINDER,
	PT_MSS_PARSER,
	PT_MSS_CONSTANT_RESOLVER,
	PT_MSS_EXPRESSION_RESULT_STORAGE_STACK,
	PT_MSS_PHP_VERSION,
	PT_MSS_ATTRIBUTE_REFLECTION_FACTORY,
	PT_MSS_CONFIGURED_PHP_VERSION_RANGE_HELPER,
	PT_MSS_CHECK_WHOLE_PHP_VERSION_RANGE,
	PT_MSS_RECURSIVE_LOOP_TYPES,
	PT_MSS_CHECK_UNION_RECEIVER_MEMBERS,
	PT_MSS_NODE_CALLBACK,
	PT_MSS_COUNT,
};

static const char *const pt_mss_names[PT_MSS_COUNT] = {
	"container",
	"reflectionProvider",
	"initializerExprTypeResolver",
	"expressionTypeResolverExtensions",
	"exprPrinter",
	"typeSpecifier",
	"propertyReflectionFinder",
	"parser",
	"constantResolver",
	"expressionResultStorageStack",
	"phpVersion",
	"attributeReflectionFactory",
	"configuredPhpVersionRangeHelper",
	"checkWholePhpVersionRange",
	"recursiveLoopTypes",
	"checkUnionReceiverMembers",
	"nodeCallback",
};

/* $services-><name>: the slot of the ScopeServices object, by offsets
 * resolved once per class entry; a static UNDEF while $services is unwritten
 * (or not a ScopeServices) */
static zval pt_mss_undef;

static zval *pt_ms_service_of(zval *services, uint32_t which)
{
	static zend_class_entry *ce = nullptr;
	static int32_t offsets[PT_MSS_COUNT];
	if (UNEXPECTED(Z_TYPE_P(services) != IS_OBJECT)) {
		ZVAL_UNDEF(&pt_mss_undef);
		return &pt_mss_undef;
	}
	zend_object *object = Z_OBJ_P(services);
	if (UNEXPECTED(object->ce != ce)) {
		for (uint32_t i = 0; i < PT_MSS_COUNT; i++) {
			offsets[i] = pt_instance_prop_offset(object->ce, pt_mss_names[i], strlen(pt_mss_names[i]));
		}
		ce = object->ce;
	}
	if (UNEXPECTED(offsets[which] < 0)) {
		ZVAL_UNDEF(&pt_mss_undef);
		return &pt_mss_undef;
	}
	zval *slot = OBJ_PROP(object, (uint32_t) offsets[which]);
	ZVAL_DEREF(slot);
	return slot;
}

/* private const COMPLEX_UNION_TYPE_MEMBER_LIMIT */
#define PT_MS_COMPLEX_UNION_TYPE_MEMBER_LIMIT 8
/* private const OFFSET_KEYS_LIMIT */
#define PT_MS_OFFSET_KEYS_LIMIT 8

/* private const GLOBAL_CONSTANT_FETCH_KEYS_LIMIT */
#define PT_MS_GLOBAL_CONSTANT_FETCH_KEYS_LIMIT 8192

/* private const GENERALIZED_ARRAY_DEPTH_LIMIT */
#define PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT 2

/* private const RELATIONAL_FACT_ROUNDS_LIMIT */
#define PT_MS_RELATIONAL_FACT_ROUNDS_LIMIT 4

/* private const OBJECT_ALIAS_CLASS_LIMIT */
#define PT_MS_OBJECT_ALIAS_CLASS_LIMIT 256

/* the twin's private CUSTOM_SERIALIZATION_METHODS (the serialization check
 * walks the same names), a persistent list built once at module startup */
static const pt_superglobal_name pt_ms_custom_serialization_methods[] = {
	{ PT_LC("__sleep") },
	{ PT_LC("__serialize") },
	{ PT_LC("__unserialize") },
};

/* PHPStan\Analyser\ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID and
 * PHPStan\Php\PhpVersionFactory::MAX_PHP_VERSION — the one place the native
 * code reads them from (getPhpVersion()) */
#define PT_MS_PHP_MIN_ANALYZABLE_VERSION_ID 50207
#define PT_MS_MAX_PHP_VERSION 80699

/* the handlers the $this-dispatch fast paths identify (a subclass may
 * override any of these) */
static void ZEND_FASTCALL msGetFile(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msIsDeclareStrictTypes(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msIsReadonlyPropertyFetch(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msIsInClass(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetClassReflection(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetFunction(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetNamespace(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msCanAnyVariableExist(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msHasVariableType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msIsInAnonymousFunction(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetNodeKey(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msHasExpressionType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msIsInFirstLevelStatement(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msToWalkScope(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetVariableType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msDuplicateWith(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msObtainResultForNode(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msWithTemplateArgumentConstraints(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msWithoutMemoizedTypes(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetNativeType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msDoNotTreatPhpDocTypesAsCertain(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msResolveName(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msResolveTypeByName(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetParentScope(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msPushInFunctionCall(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msPopInFunctionCall(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetPhpVersion(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetFunctionType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msIsParameterValueNullable(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msGetCurrentExpressionResultStorage(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msEnterAnonymousFunctionWithoutReflection(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msEnterArrowFunctionWithoutReflection(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msAssignVariable(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msAssignExpression(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msSpecifyExpressionType(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msInvalidateExpression(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msAssignObjectAlias(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msFilterByTruthyValue(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msFilterByFalseyValue(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msApplySpecifiedTypes(INTERNAL_FUNCTION_PARAMETERS);
static void ZEND_FASTCALL msFilterTypeWithMethod(INTERNAL_FUNCTION_PARAMETERS);

/* {{{ the internal scope factory's own state (LazyInternalScopeFactory)

 * Every scope the native code derives goes through
 * $this->scopeFactory->create(...), whose twin only resolves its services out
 * of the container once and then news the scope class. The services live in
 * the factory's own property slots after that first create(), so the whole
 * method is those slots plus a `new` — which is what factoryCreate() below
 * does, leaving the twin's create() to the first call of each factory (while
 * the memos are still null) and to any other InternalScopeFactory. */

/* the instance-property slot offsets of the factory's class entry, resolved
 * once (the twin is final, so there is one) and forgotten at rinit */
struct InternalScopeFactorySlots
{
	zend_class_entry *ce;
	uint32_t services;
	uint32_t createsNodeCallbackScopes;
	uint32_t twin;
	uint32_t origin;
};

static InternalScopeFactorySlots pt_isf_slots = {};

void pt_mutating_scope_rinit()
{
	pt_isf_slots.ce = NULL;
}

/* the slots of an object that is exactly a LazyInternalScopeFactory; NULL
 * when it is of some other class (the caller then calls create()) — or, with
 * `error` set and an exception pending, when the class map cannot resolve the
 * class at all */
static const InternalScopeFactorySlots *internalScopeFactorySlots(zend_object *factory, bool &error)
{
	error = false;
	if (EXPECTED(factory->ce == pt_isf_slots.ce)) return &pt_isf_slots;
	zend_class_entry *ce = pt_class_loaded(PT_CLASS_LAZY_INTERNAL_SCOPE_FACTORY);
	if (ce == NULL) {
		error = EG(exception) != NULL;
		return NULL;
	}
	if (factory->ce != ce) return NULL;
	InternalScopeFactorySlots slots;
	slots.ce = ce;
	int32_t offsets[4];
	offsets[0] = pt_instance_prop_offset(ce, PT_LC("services"));
	offsets[1] = pt_instance_prop_offset(ce, PT_LC("createsNodeCallbackScopes"));
	offsets[2] = pt_instance_prop_offset(ce, PT_LC("twin"));
	offsets[3] = pt_instance_prop_offset(ce, PT_LC("origin"));
	for (uint32_t i = 0; i < 4; i++) {
		if (UNEXPECTED(offsets[i] < 0)) {
			/* not the twin this reader knows: every call goes through the method */
			return NULL;
		}
	}
	slots.services = (uint32_t) offsets[0];
	slots.createsNodeCallbackScopes = (uint32_t) offsets[1];
	slots.twin = (uint32_t) offsets[2];
	slots.origin = (uint32_t) offsets[3];
	pt_isf_slots = slots;
	return &pt_isf_slots;
}

/* }}} */

namespace phpstanturbo {

/* the 18 arguments of InternalScopeFactory::create(), in its parameter
 * order — the twin's $this->scopeFactory->create(...) sites fill them from
 * the slots, a few literals and the dispatched getters (whose results the
 * struct keeps alive for the call) */
struct CreateArgs
{
	enum : uint32_t
	{
		CONTEXT = 0,
		DECLARE_STRICT_TYPES,
		FUNCTION,
		NAMESPACE_,
		EXPRESSION_TYPES,
		NATIVE_EXPRESSION_TYPES,
		CONDITIONAL_EXPRESSIONS,
		IN_CLOSURE_BIND_SCOPE_CLASSES,
		ANONYMOUS_FUNCTION_REFLECTION,
		IN_FIRST_LEVEL_STATEMENT,
		CURRENTLY_ASSIGNED_EXPRESSIONS,
		CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS,
		IN_FUNCTION_CALLS_STACK,
		AFTER_EXTRACT_CALL,
		PARENT_SCOPE,
		NATIVE_TYPES_PROMOTED,
		TEMPLATE_ARGUMENT_FRAME,
		TEMPLATE_ARGUMENT_CONSTRAINTS,
		COUNT,
	};

	zval argv[COUNT];
	zv::Val owned[COUNT];

	CreateArgs()
	{
		for (uint32_t i = 0; i < COUNT; i++) {
			ZVAL_NULL(&argv[i]);
		}
	}

	void set(uint32_t i, zv::Ref borrowed) { ZVAL_COPY_VALUE(&argv[i], borrowed.raw()); }
	void setBool(uint32_t i, bool value) { ZVAL_BOOL(&argv[i], value); }
	void setNull(uint32_t i) { ZVAL_NULL(&argv[i]); }
	void setEmptyArray(uint32_t i) { ZVAL_EMPTY_ARRAY(&argv[i]); }
	void setOwned(uint32_t i, zv::Val value)
	{
		owned[i] = std::move(value);
		ZVAL_COPY_VALUE(&argv[i], owned[i].raw());
	}
};

/* the argument list of a `new` of a PHP class: borrowed or owned values in
 * the constructor's parameter order */
template <uint32_t N>
struct Args
{
	zval argv[N];
	zv::Val owned[N];
	uint32_t count = 0;

	void add(zv::Ref borrowed) { ZVAL_COPY_VALUE(&argv[count++], borrowed.raw()); }
	void addBool(bool value) { ZVAL_BOOL(&argv[count++], value); }
	void addNull() { ZVAL_NULL(&argv[count++]); }
	void addEmptyArray() { ZVAL_EMPTY_ARRAY(&argv[count++]); }

	void addOwned(zv::Val value)
	{
		owned[count] = std::move(value);
		ZVAL_COPY_VALUE(&argv[count], owned[count].raw());
		count++;
	}
};

/* an owned create() argument whose producer may have thrown */
#define PT_MS_ARG_CREATE(args, index, expr) \
	do { \
		zv::Val value_ = (expr); \
		if (UNEXPECTED(value_.isUndef())) { \
			return zv::Val(); \
		} \
		(args).setOwned((index), std::move(value_)); \
	} while (0)

/* an owned argument whose producer may have thrown */
#define PT_MS_ARG_OWNED(args, expr) \
	do { \
		zv::Val value_ = (expr); \
		if (UNEXPECTED(value_.isUndef())) { \
			return zv::Val(); \
		} \
		(args).addOwned(std::move(value_)); \
	} while (0)

/* Mirrors PHPStan\Analyser\MutatingScope. State lives in the PHP object's
 * property slots. Methods returning zv::Val use UNDEF to signal a pending
 * exception; a legitimate PHP null is zv::Val::null(). */
class MutatingScope
{
public:
	explicit MutatingScope(zend_object *self) : self(self) {}

	/* {{{ the slots */

	zv::Ref slot(uint32_t index) const { return zv::ObjRef(self).propAt(index); }

	/* a slot write that also clears IS_PROP_UNINIT (the promoted typed
	 * properties start uninitialized) */
	void writeSlot(uint32_t index, zv::Val value)
	{
		zval *p = OBJ_PROP_NUM(self, index);
		zv::ObjRef(self).propAtWrite(index, std::move(value));
		Z_PROP_FLAG_P(p) = 0;
	}

	zv::Val copyOfSlot(uint32_t index) const { return zv::Val::copyOf(slot(index)); }

	/* $this->services-><name> (PT_MSS_*) — UNDEF while the constructor has
	 * not written $services */
	zv::Ref service(uint32_t which) const { return zv::Ref(pt_ms_service_of(slot(PT_MS_PROP_SERVICES).deref().raw(), which)); }

	/* $this->services->checkWholePhpVersionRange */
	bool checkWholePhpVersionRange() const { return Z_TYPE_P(service(PT_MSS_CHECK_WHOLE_PHP_VERSION_RANGE).raw()) == IS_TRUE; }

	/* $services written: the twin's Error otherwise */
	bool requireService()
	{
		if (UNEXPECTED(slot(PT_MS_PROP_SERVICES).isUndef())) {
			(void) uninitializedProperty("services");
			return false;
		}
		return true;
	}

	bool slotBool(uint32_t index) const { return Z_TYPE_P(slot(index).raw()) == IS_TRUE; }

	zval *thisZval()
	{
		ZVAL_OBJ(&selfZval, self);
		return &selfZval;
	}

	/* }}} */

	/* {{{ $this->context reads: the native ScopeContext's slots when the
	 * context is one, its methods otherwise (the differential harness
	 * builds the native scope over a PHP context) */

	zv::Val contextFile() const { return contextSlot(PT_LC("getfile"), pt_scope_context_file); }
	zv::Val contextClassReflection() const { return contextSlot(PT_LC("getclassreflection"), pt_scope_context_class_reflection); }
	zv::Val contextTraitReflection() const { return contextSlot(PT_LC("gettraitreflection"), pt_scope_context_trait_reflection); }

	zv::Val contextSlot(const char *lcname, size_t len, zval *(*reader)(zend_object *)) const
	{
		zv::Ref context = slot(PT_MS_PROP_CONTEXT);
		if (UNEXPECTED(!context.isObject())) return uninitializedProperty("context");
		if (EXPECTED(context.asObject()->ce == pt_ce_scope_context)) return zv::Val::copyOf(zv::Ref(reader(context.asObject())));
		return pt_type_call(context.asObject(), lcname, len, 0, NULL);
	}

	/* the Error the twin's typed-property read raises when the constructor
	 * never ran */
	static zv::Val uninitializedProperty(const char *name)
	{
		zend_throw_error(NULL, "Typed property PHPStan\\Analyser\\MutatingScope::$%s must not be accessed before initialization", name);
		return zv::Val();
	}

	/* }}} */

	/* {{{ $this-dispatch: through the object's class entry, straight to the
	 * C++ body when the object's method is the native one */

	template <typename Direct>
	zv::Val thisCall(const char *lcname, size_t len, zif_handler handler, uint32_t argc, zval *argv, Direct direct) { return pt_this_call(self, self->ce == pt_ce_mutating_scope, lcname, len, handler, argc, argv, direct); }

	/* the same for a bool-returning method; false = pending exception */
	template <typename Direct>
	bool thisCallBool(const char *lcname, size_t len, zif_handler handler, uint32_t argc, zval *argv, bool &out, Direct direct) { return pt_this_call_bool(self, self->ce == pt_ce_mutating_scope, lcname, len, handler, argc, argv, out, direct); }

	zv::Val thisGetFile() { return thisCall(PT_LC("getfile"), msGetFile, 0, NULL, [&]() { return getFile(); }); }
	bool thisIsDeclareStrictTypes(bool &out) { return thisCallBool(PT_LC("isdeclarestricttypes"), msIsDeclareStrictTypes, 0, NULL, out, [&](bool &o) { o = isDeclareStrictTypes(); return true; }); }
	bool thisIsInClass(bool &out) { return thisCallBool(PT_LC("isinclass"), msIsInClass, 0, NULL, out, [&](bool &o) { return isInClass(o); }); }
	zv::Val thisGetClassReflection() { return thisCall(PT_LC("getclassreflection"), msGetClassReflection, 0, NULL, [&]() { return getClassReflection(); }); }
	zv::Val thisGetFunction() { return thisCall(PT_LC("getfunction"), msGetFunction, 0, NULL, [&]() { return getFunction(); }); }
	zv::Val thisGetNamespace() { return thisCall(PT_LC("getnamespace"), msGetNamespace, 0, NULL, [&]() { return getNamespace(); }); }
	bool thisCanAnyVariableExist(bool &out) { return thisCallBool(PT_LC("cananyvariableexist"), msCanAnyVariableExist, 0, NULL, out, [&](bool &o) { return canAnyVariableExist(o); }); }
	bool thisIsInAnonymousFunction(bool &out) { return thisCallBool(PT_LC("isinanonymousfunction"), msIsInAnonymousFunction, 0, NULL, out, [&](bool &o) { o = isInAnonymousFunction(); return true; }); }
	bool thisIsInFirstLevelStatement(bool &out) { return thisCallBool(PT_LC("isinfirstlevelstatement"), msIsInFirstLevelStatement, 0, NULL, out, [&](bool &o) { o = isInFirstLevelStatement(); return true; }); }
	zv::Val thisHasVariableType(zval *variableName) { return thisCall(PT_LC("hasvariabletype"), msHasVariableType, 1, variableName, [&]() { return hasVariableType(Z_STR_P(variableName)); }); }
	zv::Val thisGetNodeKey(zval *node) { return thisCall(PT_LC("getnodekey"), msGetNodeKey, 1, node, [&]() { return getNodeKey(Z_OBJ_P(node)); }); }
	zv::Val thisHasExpressionType(zval *node) { return thisCall(PT_LC("hasexpressiontype"), msHasExpressionType, 1, node, [&]() { return hasExpressionType(Z_OBJ_P(node)); }); }

	bool thisIsReadonlyPropertyFetch(zval *expr, bool allowOnlyOnThis, bool &out)
	{
		zv::Args args{expr, allowOnlyOnThis};
		return thisCallBool(PT_LC("isreadonlypropertyfetch"), msIsReadonlyPropertyFetch, 2, args, out, [&](bool &o) { return isReadonlyPropertyFetch(Z_OBJ_P(expr), allowOnlyOnThis, o); });
	}

	/* NodeCallbackScope overrides the next three: its native bodies for that
	 * (final) class */
	zv::Val thisToWalkScope()
	{
		if (self->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_to_walk_scope(self);
		return thisCall(PT_LC("towalkscope"), msToWalkScope, 0, NULL, [&]() { return toWalkScope(); });
	}
	zv::Val thisGetVariableType(zval *variableName) { return thisCall(PT_LC("getvariabletype"), msGetVariableType, 1, variableName, [&]() { return getVariableType(Z_STR_P(variableName)); }); }
	zv::Val thisGetType(zval *node)
	{
		if (self->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_get_type(self, Z_OBJ_P(node));
		return thisCall(PT_LC("gettype"), msGetType, 1, node, [&]() { return getType(Z_OBJ_P(node)); });
	}
	zv::Val thisObtainResultForNode(zval *node) { return thisCall(PT_LC("obtainresultfornode"), msObtainResultForNode, 1, node, [&]() { return obtainResultForNode(Z_OBJ_P(node)); }); }
	zv::Val thisWithTemplateArgumentConstraints(zval *constraints) { return thisCall(PT_LC("withtemplateargumentconstraints"), msWithTemplateArgumentConstraints, 1, constraints, [&]() { return withTemplateArgumentConstraints(constraints); }); }
	zv::Val thisWithoutMemoizedTypes() { return thisCall(PT_LC("withoutmemoizedtypes"), msWithoutMemoizedTypes, 0, NULL, [&]() { return withoutMemoizedTypes(); }); }
	zv::Val thisGetNativeType(zval *expr)
	{
		if (self->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_get_native_type(self, Z_OBJ_P(expr));
		return thisCall(PT_LC("getnativetype"), msGetNativeType, 1, expr, [&]() { return getNativeType(expr); });
	}
	zv::Val thisGetParentScope()
	{
		if (self->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_get_parent_scope(self);
		return thisCall(PT_LC("getparentscope"), msGetParentScope, 0, NULL, [&]() { return getParentScope(); });
	}
	zv::Val thisDoNotTreatPhpDocTypesAsCertain() { return thisCall(PT_LC("donottreatphpdoctypesascertain"), msDoNotTreatPhpDocTypesAsCertain, 0, NULL, [&]() { return doNotTreatPhpDocTypesAsCertain(); }); }
	zv::Val thisResolveName(zval *name) { return thisCall(PT_LC("resolvename"), msResolveName, 1, name, [&]() { return resolveName(Z_OBJ_P(name)); }); }
	zv::Val thisResolveTypeByName(zval *name) { return thisCall(PT_LC("resolvetypebyname"), msResolveTypeByName, 1, name, [&]() { return resolveTypeByName(Z_OBJ_P(name)); }); }
	zv::Val thisGetPhpVersion() { return thisCall(PT_LC("getphpversion"), msGetPhpVersion, 0, NULL, [&]() { return getPhpVersion(); }); }

	zv::Val thisFilterTypeWithMethod(zval *typeWithMethod, zval *methodName)
	{
		zv::Args args{typeWithMethod, methodName};
		return thisCall(PT_LC("filtertypewithmethod"), msFilterTypeWithMethod, 2, args, [&]() { return filterTypeWithMethod(typeWithMethod, Z_STR_P(methodName)); });
	}

	bool thisIsParameterValueNullable(zval *parameter, bool &out)
	{
		return thisCallBool(PT_LC("isparametervaluenullable"), msIsParameterValueNullable, 1, parameter, out, [&](bool &o) { return isParameterValueNullable(Z_OBJ_P(parameter), o); });
	}

	zv::Val thisGetFunctionType(zval *type, bool isNullable, bool isVariadic)
	{
		zv::Args args{type, isNullable, isVariadic};
		return thisCall(PT_LC("getfunctiontype"), msGetFunctionType, 3, args, [&]() { return getFunctionType(type, isNullable, isVariadic); });
	}

	/* $this->duplicateWith(...) with its eight arguments in a zval array */
	zv::Val thisDuplicateWith(zval *args)
	{
		return thisCall(PT_LC("duplicatewith"), msDuplicateWith, 8, args, [&]() {
			return duplicateWith(&args[0], &args[1], &args[2], &args[3], &args[4], &args[5], zend_is_true(&args[6]), zend_is_true(&args[7]));
		});
	}

	/* a public method the twin calls on $this (getInstancePropertyReflection,
	 * getStaticPropertyReflection, getMethodReflection): always the
	 * object's method, so a subclass override answers */
	zv::Val thisCallByName(const char *lcname, size_t len, uint32_t argc, zval *argv) { return pt_type_call(self, lcname, len, argc, argv); }

	/* }}} */

	/* {{{ ExpressionTypeHolder reads: the native holder's slots, the
	 * methods of anything else (the twin calls them either way) */

	static zv::Val holderExpr(zv::Ref holder) { return holderRead(holder, PT_ETH_PROP_EXPR, PT_LC("getexpr")); }
	static zv::Val holderType(zv::Ref holder) { return holderRead(holder, PT_ETH_PROP_TYPE, PT_LC("gettype")); }
	static zv::Val holderNarrowedFrom(zv::Ref holder) { return holderRead(holder, PT_ETH_PROP_NARROWED_FROM, PT_LC("getnarrowedfrom")); }

	/* the PT_TRI_* value of $holder->getCertainty(); -1 = pending exception */
	[[nodiscard]] static zend_long holderCertainty(zv::Ref holder)
	{
		zv::Ref value = holder.deref();
		if (EXPECTED(value.isObject() && value.asObject()->ce == pt_ce_expr_type_holder)) return pt_holder_certainty_value(value.asObject());
		zv::Val certainty = holderRead(holder, PT_ETH_PROP_CERTAINTY, PT_LC("getcertainty"));
		if (UNEXPECTED(certainty.isUndef())) return -1;
		return pt_type_trinary_value(certainty.raw());
	}

	/* $holder->getValueId(), 0 for null; false = pending exception */
	[[nodiscard]] static bool holderValueId(zv::Ref holder, zend_long &out)
	{
		zv::Ref value = holder.deref();
		if (EXPECTED(value.isObject() && value.asObject()->ce == pt_ce_expr_type_holder)) {
			out = pt_holder_value_id(value.asObject());
			return true;
		}
		zv::Val valueId = holderRead(holder, PT_ETH_PROP_VALUE_ID, PT_LC("getvalueid"));
		if (UNEXPECTED(valueId.isUndef())) return false;
		out = valueId.ref().isLong() ? valueId.ref().asLong() : 0;
		return true;
	}

	/* $holder->withValueId($valueId), 0 for null; UNDEF = pending exception */
	static zv::Val holderWithValueId(zv::Ref holder, zend_long valueId)
	{
		zv::Ref value = holder.deref();
		if (EXPECTED(value.isObject() && value.asObject()->ce == pt_ce_expr_type_holder)) {
			zval result;
			pt_holder_with_value_id(value.raw(), valueId, &result);
			return zv::Val::adopt(result);
		}
		if (UNEXPECTED(!value.isObject())) {
			zend_throw_error(NULL, "Call to a member function withValueId() on %s", zend_zval_value_name(value.raw()));
			return zv::Val();
		}
		zval valueIdZv;
		if (valueId == 0) {
			ZVAL_NULL(&valueIdZv);
		} else {
			ZVAL_LONG(&valueIdZv, valueId);
		}
		return pt_type_call(value.asObject(), PT_LC("withvalueid"), 1, &valueIdZv);
	}

	/* $a->getValueId() === $b->getValueId() && $a->equals($b); false =
	 * pending exception */
	[[nodiscard]] static bool holderEqualsWithValue(zv::Ref a, zv::Ref b, bool &out)
	{
		zend_long aValueId, bValueId;
		if (UNEXPECTED(!holderValueId(a, aValueId) || !holderValueId(b, bValueId))) return false;
		if (aValueId != bValueId) {
			out = false;
			return true;
		}
		return holderEquals(a, b, out);
	}

	static zv::Val holderRead(zv::Ref holder, uint32_t slot, const char *lcname, size_t len)
	{
		zv::Ref value = holder.deref();
		if (EXPECTED(value.isObject())) {
			if (EXPECTED(value.asObject()->ce == pt_ce_expr_type_holder)) return zv::Val::copyOf(zv::ObjRef(value.asObject()).propAt(slot));
			return pt_type_call(value.asObject(), lcname, len, 0, NULL);
		}
		zend_throw_error(NULL, "Call to a member function %s() on %s", lcname, zend_zval_value_name(value.raw()));
		return zv::Val();
	}

	/* }}} */

	/* {{{ small helpers */

	/* $value instanceof <class-map class>; false with an exception pending
	 * when the key cannot be resolved (an undeclared class is "no") */
	[[nodiscard]] static bool isInstance(zv::Ref value, int classIdx, bool &out)
	{
		out = false;
		if (!value.isObject()) return true;
		zend_class_entry *ce = pt_class_loaded(classIdx);
		if (ce == NULL) return EG(exception) == NULL;
		out = instanceof_function(value.asObject()->ce, ce);
		return true;
	}

	/* $object->name / $object->var & co.: a public property read by name
	 * (the node classes' declared subnodes); NULL with an Error pending
	 * when the class has no such property */
	static zv::Ref nodeProp(zend_object *object, const char *name, size_t len)
	{
		zv::Ref value = zv::ObjRef(object).prop(name, len);
		if (UNEXPECTED(value.raw() == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: %s has no property $%s", ZSTR_VAL(object->ce->name), name);
		}
		return value;
	}

	static zv::Val trinary(zend_long value) { return zv::Val::copyOf(zv::Ref(pt_trinary_singleton(value))); }

	/*
	 * $factory->create(...$args) — the twin's LazyInternalScopeFactory::create()
	 * without its frame: the memoized services out of the factory's slots and
	 * the scope built here, which is all that method does once its `??=` memos
	 * are filled.
	 *
	 * The method itself answers whenever that is not provably the same thing:
	 * another InternalScopeFactory implementation, a factory whose memos the
	 * first create() has not filled yet, and — the differential tests'
	 * prefixed activation, where NodeCallbackScope extends the PHP twin
	 * instead of the native class — a run in which the classes create() would
	 * instantiate are not the native ones. UNDEF = pending exception.
	 */
	/* the native NodeCallbackScope when it is declared under the twin's name
	 * (not under the prefix of the differential tests), NULL otherwise —
	 * decided once per activation */
	static zend_class_entry *nodeCallbackScopeClass()
	{
		static zend_class_entry *decidedFor = NULL;
		static zend_class_entry *answer = NULL;
		zend_class_entry *ce = pt_ce_node_callback_scope;
		if (EXPECTED(ce == decidedFor)) return answer;
		decidedFor = ce;
		answer = ce != NULL && zend_string_equals_literal_ci(ce->name, "PHPStan\\Analyser\\NodeCallbackScope") ? ce : NULL;
		return answer;
	}

	/* $factory->toNodeCallbackScopeFactory() / ->toWalkScopeFactory(): a
	 * LazyInternalScopeFactory answers out of its slots when the answer is
	 * itself, its created $twin or its live $origin — which is all the
	 * method does then; anything else (the twin not created yet, another
	 * InternalScopeFactory) calls the method. UNDEF = pending exception */
	static zv::Val factoryFlavour(zend_object *factory, bool nodeCallback)
	{
		bool error;
		const InternalScopeFactorySlots *slots = internalScopeFactorySlots(factory, error);
		if (UNEXPECTED(error)) return zv::Val();
		if (EXPECTED(slots != NULL)) {
			zval *creates = OBJ_PROP(factory, slots->createsNodeCallbackScopes);
			if (EXPECTED(Z_TYPE_P(creates) == IS_TRUE || Z_TYPE_P(creates) == IS_FALSE)) {
				if ((Z_TYPE_P(creates) == IS_TRUE) == nodeCallback) {
					zval z;
					ZVAL_OBJ_COPY(&z, factory);
					return zv::Val::adopt(z);
				}
				/* twin(): $this->twin, then $this->origin->get() */
				zval *twin = OBJ_PROP(factory, slots->twin);
				if (Z_TYPE_P(twin) == IS_OBJECT) return zv::Val::copyOf(zv::Ref(twin));
				zval *origin = OBJ_PROP(factory, slots->origin);
				if (Z_TYPE_P(origin) == IS_OBJECT) {
					zv::Val referent = pt_weak_reference_get(Z_OBJ_P(origin));
					if (UNEXPECTED(referent.isUndef())) return zv::Val();
					if (!referent.isNull()) return referent;
				}
			}
		}
		return nodeCallback
			? pt_type_call(factory, PT_LC("tonodecallbackscopefactory"), 0, NULL)
			: pt_type_call(factory, PT_LC("towalkscopefactory"), 0, NULL);
	}

	/* $factory->create(...$args) through the method */
	static zv::Val factoryCreateCall(zend_object *factory, CreateArgs &args)
	{
		return pt_type_call(factory, PT_LC("create"), CreateArgs::COUNT, args.argv);
	}

	static zv::Val factoryCreate(zend_object *factory, CreateArgs &args)
	{
		bool error;
		const InternalScopeFactorySlots *slots = internalScopeFactorySlots(factory, error);
		if (UNEXPECTED(error)) return zv::Val();
		/* NodeCallbackScope::class is the native class while it carries the
		 * twin's name — under the prefixed activation of the differential
		 * tests it is the PHP twin, which the method instantiates */
		zend_class_entry *nodeCallbackScope = slots != NULL ? nodeCallbackScopeClass() : NULL;
		if (UNEXPECTED(nodeCallbackScope == NULL || pt_ce_mutating_scope == NULL || nodeCallbackScope->parent != pt_ce_mutating_scope)) {
			return factoryCreateCall(factory, args);
		}
		/* $this->services ??= new ScopeServices(...): the method builds it on
		 * the first create() */
		zval *services = OBJ_PROP(factory, slots->services);
		if (UNEXPECTED(Z_TYPE_P(services) != IS_OBJECT)) return factoryCreateCall(factory, args);

		/* the argument types the twin's create() signature would enforce and
		 * the new scope reads without checking; anything else is the method's
		 * TypeError to raise */
		static const uint32_t arrayArgs[] = {
			CreateArgs::EXPRESSION_TYPES,
			CreateArgs::NATIVE_EXPRESSION_TYPES,
			CreateArgs::CONDITIONAL_EXPRESSIONS,
			CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES,
			CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS,
			CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS,
			CreateArgs::IN_FUNCTION_CALLS_STACK,
		};
		if (UNEXPECTED(Z_TYPE(args.argv[CreateArgs::CONTEXT]) != IS_OBJECT)) return factoryCreateCall(factory, args);
		for (uint32_t i = 0; i < sizeof(arrayArgs) / sizeof(arrayArgs[0]); i++) {
			if (UNEXPECTED(Z_TYPE(args.argv[arrayArgs[i]]) != IS_ARRAY)) return factoryCreateCall(factory, args);
		}

		/* $className = $this->createsNodeCallbackScopes ? NodeCallbackScope::class : MutatingScope::class; */
		zend_class_entry *className = Z_TYPE_P(OBJ_PROP(factory, slots->createsNodeCallbackScopes)) == IS_TRUE
			? nodeCallbackScope
			: pt_ce_mutating_scope;
		zval scope;
		if (UNEXPECTED(object_init_ex(&scope, className) != SUCCESS)) return zv::Val();

		ConstructArgs a = {};
		zval factoryZval;
		ZVAL_OBJ(&factoryZval, factory);
		a.services = services;
		a.scopeFactory = &factoryZval;
		a.context = &args.argv[CreateArgs::CONTEXT];
		a.declareStrictTypes = Z_TYPE(args.argv[CreateArgs::DECLARE_STRICT_TYPES]) == IS_TRUE;
		a.function = &args.argv[CreateArgs::FUNCTION];
		a.ns = Z_TYPE(args.argv[CreateArgs::NAMESPACE_]) == IS_STRING ? Z_STR(args.argv[CreateArgs::NAMESPACE_]) : NULL;
		a.expressionTypes = &args.argv[CreateArgs::EXPRESSION_TYPES];
		a.nativeExpressionTypes = &args.argv[CreateArgs::NATIVE_EXPRESSION_TYPES];
		a.conditionalExpressions = &args.argv[CreateArgs::CONDITIONAL_EXPRESSIONS];
		a.inClosureBindScopeClasses = &args.argv[CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES];
		a.anonymousFunctionReflection = &args.argv[CreateArgs::ANONYMOUS_FUNCTION_REFLECTION];
		a.inFirstLevelStatement = Z_TYPE(args.argv[CreateArgs::IN_FIRST_LEVEL_STATEMENT]) == IS_TRUE;
		a.currentlyAssignedExpressions = &args.argv[CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS];
		a.currentlyAllowedUndefinedExpressions = &args.argv[CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS];
		a.inFunctionCallsStack = &args.argv[CreateArgs::IN_FUNCTION_CALLS_STACK];
		a.afterExtractCall = Z_TYPE(args.argv[CreateArgs::AFTER_EXTRACT_CALL]) == IS_TRUE;
		a.parentScope = &args.argv[CreateArgs::PARENT_SCOPE];
		a.nativeTypesPromoted = Z_TYPE(args.argv[CreateArgs::NATIVE_TYPES_PROMOTED]) == IS_TRUE;
		a.templateArgumentFrame = &args.argv[CreateArgs::TEMPLATE_ARGUMENT_FRAME];
		a.templateArgumentConstraints = &args.argv[CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS];
		MutatingScope(Z_OBJ(scope)).construct(a);
		return zv::Val::adopt(scope);
	}

	/* $this->scopeFactory->create(...$args); UNDEF = pending exception */
	zv::Val scopeFactoryCreate(CreateArgs &args)
	{
		zv::Ref factory = slot(PT_MS_PROP_SCOPE_FACTORY);
		if (UNEXPECTED(!factory.isObject())) return uninitializedProperty("scopeFactory");
		return factoryCreate(factory.asObject(), args);
	}

	/* the arguments every twin site passes from the slots unchanged; the
	 * dispatched getters are filled by the callers that use them. false =
	 * the twin's Error on a promoted property the constructor never wrote */
	bool fillFromSlots(CreateArgs &a)
	{
		if (UNEXPECTED(slot(PT_MS_PROP_CONTEXT).isUndef())) {
			(void) uninitializedProperty("context");
			return false;
		}
		if (UNEXPECTED(slot(PT_MS_PROP_EXPRESSION_TYPES).isUndef() || slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS).isUndef())) {
			(void) uninitializedProperty(slot(PT_MS_PROP_EXPRESSION_TYPES).isUndef() ? "expressionTypes" : "templateArgumentConstraints");
			return false;
		}
		a.set(CreateArgs::CONTEXT, slot(PT_MS_PROP_CONTEXT));
		a.set(CreateArgs::EXPRESSION_TYPES, slot(PT_MS_PROP_EXPRESSION_TYPES));
		a.set(CreateArgs::NATIVE_EXPRESSION_TYPES, slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES));
		a.set(CreateArgs::CONDITIONAL_EXPRESSIONS, slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS));
		a.set(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES));
		a.set(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, slot(PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION));
		a.set(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS, slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS));
		a.set(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS));
		a.set(CreateArgs::IN_FUNCTION_CALLS_STACK, slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK));
		a.set(CreateArgs::AFTER_EXTRACT_CALL, slot(PT_MS_PROP_AFTER_EXTRACT_CALL));
		a.set(CreateArgs::PARENT_SCOPE, slot(PT_MS_PROP_PARENT_SCOPE));
		a.set(CreateArgs::NATIVE_TYPES_PROMOTED, slot(PT_MS_PROP_NATIVE_TYPES_PROMOTED));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return true;
	}

	/* $this->isDeclareStrictTypes(), $this->getFunction(),
	 * $this->getNamespace(), $this->isInFirstLevelStatement() — the four
	 * dispatched getters most sites pass; false = pending exception */
	[[nodiscard]] bool fillDispatched(CreateArgs &a, bool withFunction, bool withFirstLevel)
	{
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return false;
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		if (withFunction) {
			zv::Val function = thisGetFunction();
			if (UNEXPECTED(function.isUndef())) return false;
			a.setOwned(CreateArgs::FUNCTION, std::move(function));
		}
		zv::Val ns = thisGetNamespace();
		if (UNEXPECTED(ns.isUndef())) return false;
		a.setOwned(CreateArgs::NAMESPACE_, std::move(ns));
		if (withFirstLevel) {
			bool inFirstLevelStatement;
			if (UNEXPECTED(!thisIsInFirstLevelStatement(inFirstLevelStatement))) return false;
			a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, inFirstLevelStatement);
		}
		return true;
	}

	/* }}} */

	/* {{{ __construct */

	/* the 20 constructor arguments as zpp delivers them (NULL = a defaulted
	 * optional parameter) */
	struct ConstructArgs
	{
		zval *services, *scopeFactory, *context;
		bool declareStrictTypes;
		zval *function;
		zend_string *ns;
		zval *expressionTypes, *nativeExpressionTypes, *conditionalExpressions, *inClosureBindScopeClasses, *anonymousFunctionReflection;
		bool inFirstLevelStatement;
		zval *currentlyAssignedExpressions, *currentlyAllowedUndefinedExpressions, *inFunctionCallsStack;
		bool afterExtractCall;
		zval *parentScope;
		bool nativeTypesPromoted;
		zval *templateArgumentFrame, *templateArgumentConstraints;
	};

	void construct(const ConstructArgs &a)
	{
		writeSlot(PT_MS_PROP_SERVICES, zv::Val::copyOf(zv::Ref(a.services)));
		writeSlot(PT_MS_PROP_SCOPE_FACTORY, zv::Val::copyOf(zv::Ref(a.scopeFactory)));
		writeSlot(PT_MS_PROP_CONTEXT, zv::Val::copyOf(zv::Ref(a.context)));
		writeSlot(PT_MS_PROP_DECLARE_STRICT_TYPES, zv::Val::boolean(a.declareStrictTypes));
		writeSlot(PT_MS_PROP_FUNCTION, optional(a.function));
		/* if ($namespace === '') { $namespace = null; } $this->namespace = $namespace; */
		writeSlot(PT_MS_PROP_NAMESPACE, a.ns == NULL || ZSTR_LEN(a.ns) == 0 ? zv::Val::null() : zv::Val::string(a.ns));
		writeSlot(PT_MS_PROP_EXPRESSION_TYPES, optionalArray(a.expressionTypes));
		writeSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, optionalArray(a.nativeExpressionTypes));
		writeSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, optionalArray(a.conditionalExpressions));
		writeSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, optionalArray(a.inClosureBindScopeClasses));
		writeSlot(PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION, optional(a.anonymousFunctionReflection));
		writeSlot(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, zv::Val::boolean(a.inFirstLevelStatement));
		writeSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, optionalArray(a.currentlyAssignedExpressions));
		writeSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, optionalArray(a.currentlyAllowedUndefinedExpressions));
		writeSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, optionalArray(a.inFunctionCallsStack));
		writeSlot(PT_MS_PROP_AFTER_EXTRACT_CALL, zv::Val::boolean(a.afterExtractCall));
		writeSlot(PT_MS_PROP_PARENT_SCOPE, optional(a.parentScope));
		writeSlot(PT_MS_PROP_NATIVE_TYPES_PROMOTED, zv::Val::boolean(a.nativeTypesPromoted));
		writeSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME, optional(a.templateArgumentFrame));
		writeSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, optional(a.templateArgumentConstraints));
	}

	static zv::Val optional(zval *value) { return value == NULL ? zv::Val::null() : zv::Val::copyOf(zv::Ref(value)); }
	static zv::Val optionalArray(zval *value) { return value == NULL ? zv::Val(zv::Arr::empty()) : zv::Val::copyOf(zv::Ref(value)); }

	/* }}} */

	zv::Val toNodeCallbackScope()
	{
		zv::Ref memo = slot(PT_MS_PROP_NODE_CALLBACK_SCOPE);
		if (!memo.isNull()) return zv::Val::copyOf(memo);

		zv::Ref factory = slot(PT_MS_PROP_SCOPE_FACTORY);
		if (UNEXPECTED(!factory.isObject())) return uninitializedProperty("scopeFactory");
		zv::Val nodeCallbackScopeFactory = factoryFlavour(factory.asObject(), true);
		if (UNEXPECTED(nodeCallbackScopeFactory.isUndef())) return zv::Val();
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(nodeCallbackScopeFactory.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function create() on %s", zend_zval_value_name(nodeCallbackScopeFactory.raw()));
			return zv::Val();
		}
		zv::Val nodeCallbackScope = factoryCreate(Z_OBJ_P(nodeCallbackScopeFactory.raw()), a);
		if (UNEXPECTED(nodeCallbackScope.isUndef())) return zv::Val();
		/* if ($nodeCallbackScope instanceof NodeCallbackScope) {
		 * $nodeCallbackScope->seedWalkScope($this); } — the native class's
		 * body; the PHP twin (the prefixed activation) by name */
		if (Z_TYPE_P(nodeCallbackScope.raw()) == IS_OBJECT) {
			zend_object *created = Z_OBJ_P(nodeCallbackScope.raw());
			if (EXPECTED(created->ce == pt_ce_node_callback_scope && pt_ce_node_callback_scope != NULL)) {
				if (UNEXPECTED(!pt_node_callback_scope_seed_walk_scope(created, thisZval()))) return zv::Val();
			} else if (created->ce != pt_ce_mutating_scope) {
				zend_string *twinName = zend_string_init(PT_LC("PHPStan\\Analyser\\NodeCallbackScope"), 0);
				zend_class_entry *twin = zend_lookup_class_ex(twinName, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
				zend_string_release(twinName);
				if (twin != NULL && instanceof_function(created->ce, twin)) {
					zv::Val seeded = pt_type_call(created, PT_LC("seedwalkscope"), 1, thisZval());
					if (UNEXPECTED(seeded.isUndef())) return zv::Val();
				}
			}
		}

		writeSlot(PT_MS_PROP_NODE_CALLBACK_SCOPE, zv::Val::copyOf(nodeCallbackScope.ref()));
		return nodeCallbackScope;
	}

	zv::Val toWalkScope() { return self_(); }

	/* NodeCallbackScope::toWalkScope()'s
	 * $this->scopeFactory->toWalkScopeFactory()->create(...) (twin): the walk
	 * flavour of the factory, this scope's state and the dispatched getters in
	 * the twin's argument order — $this->getParentScope() last. UNDEF =
	 * pending exception */
	zv::Val createWalkScope()
	{
		zv::Ref factory = slot(PT_MS_PROP_SCOPE_FACTORY);
		if (UNEXPECTED(!factory.isObject())) return uninitializedProperty("scopeFactory");
		zv::Val walkScopeFactory = factoryFlavour(factory.asObject(), false);
		if (UNEXPECTED(walkScopeFactory.isUndef())) return zv::Val();
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		zv::Val parentScope = thisGetParentScope();
		if (UNEXPECTED(parentScope.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::PARENT_SCOPE, std::move(parentScope));
		if (UNEXPECTED(Z_TYPE_P(walkScopeFactory.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function create() on %s", zend_zval_value_name(walkScopeFactory.raw()));
			return zv::Val();
		}
		return factoryCreate(Z_OBJ_P(walkScopeFactory.raw()), a);
	}

	/** @deprecated */
	zv::Val toMutatingScope() { return self_(); }

	zv::Val self_()
	{
		zval z;
		ZVAL_OBJ_COPY(&z, self);
		return zv::Val::adopt(z);
	}

	zv::Val getFile() { return contextFile(); }

	zv::Val getFileDescription()
	{
		zv::Val traitReflection = contextTraitReflection();
		if (UNEXPECTED(traitReflection.isUndef())) return zv::Val();
		if (traitReflection.isNull()) return thisGetFile();

		zv::Val classReflection = contextClassReflection();
		if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getDisplayName() on %s", zend_zval_value_name(classReflection.raw()));
			return zv::Val();
		}

		zv::Val className = pt_type_call(Z_OBJ_P(classReflection.raw()), PT_LC("getdisplayname"), 0, NULL);
		if (UNEXPECTED(className.isUndef())) return zv::Val();
		zv::Val isAnonymous = pt_type_call(Z_OBJ_P(classReflection.raw()), PT_LC("isanonymous"), 0, NULL);
		if (UNEXPECTED(isAnonymous.isUndef())) return zv::Val();
		if (!zend_is_true(isAnonymous.raw())) {
			zend_string *name = zval_get_string(className.raw());
			className = zv::Val::adoptString(zend_strpprintf(0, "class %s", ZSTR_VAL(name)));
			zend_string_release(name);
		}

		/* $traitReflection = $this->context->getTraitReflection(); — read again, as the twin does */
		traitReflection = contextTraitReflection();
		if (UNEXPECTED(traitReflection.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(traitReflection.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getFileName() on %s", zend_zval_value_name(traitReflection.raw()));
			return zv::Val();
		}
		zv::Val fileName = pt_type_call(Z_OBJ_P(traitReflection.raw()), PT_LC("getfilename"), 0, NULL);
		if (UNEXPECTED(fileName.isUndef())) return zv::Val();
		if (fileName.isNull()) {
			pt_throw_should_not_happen();
			return zv::Val();
		}

		zend_string *file = zval_get_string(fileName.raw());
		zend_string *name = zval_get_string(className.raw());
		zv::Val result = zv::Val::adoptString(zend_strpprintf(0, "%s (in context of %s)", ZSTR_VAL(file), ZSTR_VAL(name)));
		zend_string_release(name);
		zend_string_release(file);
		return result;
	}

	bool isDeclareStrictTypes() const { return slotBool(PT_MS_PROP_DECLARE_STRICT_TYPES); }

	zv::Val enterDeclareStrictTypes()
	{
		/* this scope's state and the dispatched getters, with
		 * declareStrictTypes forced to true */
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, true);
		return scopeFactoryCreate(a);
	}

	/* private; UNDEF = pending exception */
	zv::Val rememberConstructorExpressions(zv::Ref currentExpressionTypes)
	{
		bool hasCustomSerialization;
		if (UNEXPECTED(!classHasCustomSerialization(hasCustomSerialization))) return zv::Val();
		bool rememberPropertyState = !hasCustomSerialization;
		zv::Arr expressionTypes = zv::Arr::create(0);
		for (auto entry : zv::ArrRef(currentExpressionTypes.raw())) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			bool is;
			if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_FUNC_CALL, is))) return zv::Val();
			if (is) {
				zv::Ref name = nodeProp(Z_OBJ_P(expr.raw()), PT_LC("name"));
				if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
				bool isName;
				if (UNEXPECTED(!isInstance(name.deref(), PT_CLASS_NAME, isName))) return zv::Val();
				if (!isName) continue;
				/* interface_exists() etc. imply class_exists() therefore not listed here */
				zv::Ref functionName = nodeProp(name.deref().asObject(), PT_LC("name"));
				if (UNEXPECTED(functionName.raw() == NULL)) return zv::Val();
				zv::Ref fn = functionName.deref();
				if (!fn.stringEquals("class_exists") && !fn.stringEquals("function_exists")) continue;
			} else {
				if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_PROPERTY_FETCH, is))) return zv::Val();
				if (is) {
					bool isReadonly = false;
					if (!rememberPropertyState || !thisIsReadonlyPropertyFetch(expr.raw(), true, isReadonly)) {
						if (UNEXPECTED(EG(exception))) return zv::Val();
						continue;
					}
					if (!isReadonly) continue;
				} else {
					if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_PROPERTY_INITIALIZATION_EXPR, is))) return zv::Val();
					if (is) {
						if (!rememberPropertyState) continue;
					} else {
						if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_CONST_FETCH, is))) return zv::Val();
						if (!is) continue;
					}
				}
			}

			zval copy;
			ZVAL_COPY(&copy, entry.value().raw());
			pt_ht_update(expressionTypes.table(), entry.stringKeyOrNull(), entry.indexKey(), &copy);
		}

		zval *thisHolder = zend_hash_str_find(Z_ARRVAL_P(currentExpressionTypes.raw()), PT_LC("$this"));
		if (thisHolder != NULL) {
			zval copy;
			ZVAL_COPY(&copy, thisHolder);
			zend_hash_str_update(expressionTypes.table(), PT_LC("$this"), &copy);
		}

		return zv::Val(std::move(expressionTypes));
	}

	/* private; false = pending exception */
	[[nodiscard]] bool classHasCustomSerialization(bool &out)
	{
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return false;
		if (!inClass) {
			out = false;
			return true;
		}

		zv::Val classReflection = thisGetClassReflection();
		if (UNEXPECTED(classReflection.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function hasNativeMethod() on %s", zend_zval_value_name(classReflection.raw()));
			return false;
		}
		zend_object *reflection = Z_OBJ_P(classReflection.raw());
		for (const pt_superglobal_name &methodName : pt_ms_custom_serialization_methods) {
			bool has;
			if (UNEXPECTED(!hasNativeMethod(reflection, methodName.name, has))) return false;
			if (has) {
				out = true;
				return true;
			}
		}

		zval interfaceName;
		ZVAL_STR(&interfaceName, zend_ce_serializable->name);
		zv::Val implements = pt_type_call(reflection, PT_LC("implementsinterface"), 1, &interfaceName);
		if (UNEXPECTED(implements.isUndef())) return false;
		if (!zend_is_true(implements.raw())) {
			out = false;
			return true;
		}
		return hasNativeMethod(reflection, "unserialize", out);
	}

	static bool hasNativeMethod(zend_object *classReflection, const char *methodName, bool &out)
	{
		zval name;
		ZVAL_STRING(&name, methodName);
		zv::Val result = pt_type_call(classReflection, PT_LC("hasnativemethod"), 1, &name);
		zval_ptr_dtor(&name);
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	zv::Val rememberConstructorScope()
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, false, false))) return zv::Val();
		a.setNull(CreateArgs::FUNCTION);
		zv::Val expressionTypes = rememberConstructorExpressions(slot(PT_MS_PROP_EXPRESSION_TYPES));
		if (UNEXPECTED(expressionTypes.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, std::move(expressionTypes));
		zv::Val nativeExpressionTypes = rememberConstructorExpressions(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES));
		if (UNEXPECTED(nativeExpressionTypes.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, std::move(nativeExpressionTypes));
		a.set(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slot(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		return scopeFactoryCreate(a);
	}

	/** @internal called by ScopeOps; false = pending exception */
	/* Mirrors the $fetchedOn loop of enterAnonymousFunctionWithoutReflection():
	 * a chain of property fetches with identifier names rooted at $this. */
	[[nodiscard]] bool isPropertyFetchOnThis(zend_object *exprObject, bool &out)
	{
		zend_class_entry *propertyFetchCe = pt_class(PT_CLASS_PROPERTY_FETCH);
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *identifierCe = pt_class(PT_CLASS_IDENTIFIER);
		if (UNEXPECTED(propertyFetchCe == NULL || variableCe == NULL || identifierCe == NULL)) return false;
		zval exprZv;
		ZVAL_OBJ_COPY(&exprZv, exprObject);
		zv::Val fetchedOn = zv::Val::adopt(exprZv);
		while (Z_TYPE_P(fetchedOn.raw()) == IS_OBJECT && instanceof_function(Z_OBJCE_P(fetchedOn.raw()), propertyFetchCe)) {
			zend_object *fetch = Z_OBJ_P(fetchedOn.raw());
			zv::Ref name = nodeProp(fetch, PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return false;
			if (!name.deref().instanceOf(identifierCe)) break;
			zv::Ref var = nodeProp(fetch, PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return false;
			fetchedOn = zv::Val::copyOf(var.deref());
		}
		out = false;
		if (Z_TYPE_P(fetchedOn.raw()) != IS_OBJECT || !instanceof_function(Z_OBJCE_P(fetchedOn.raw()), variableCe)) return true;
		zv::Ref varName = nodeProp(Z_OBJ_P(fetchedOn.raw()), PT_LC("name"));
		if (UNEXPECTED(varName.raw() == NULL)) return false;
		varName = varName.deref();
		out = varName.isString() && varName.stringEquals("this");
		return true;
	}

	[[nodiscard]] bool isReadonlyPropertyFetch(zend_object *exprObject, bool allowOnlyOnThis, bool &out)
	{
		zend_class_entry *propertyFetchCe = pt_class(PT_CLASS_PROPERTY_FETCH);
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *identifierCe = pt_class(PT_CLASS_IDENTIFIER);
		if (UNEXPECTED(propertyFetchCe == NULL || variableCe == NULL || identifierCe == NULL)) return false;
		/* the call might return another object next time, and evaluating it
		 * while it is being invalidated would invalidate again */
		zv::Arr calls = zv::Arr::create(1);
		if (UNEXPECTED(!findInstancesOf(exprObject, PT_CLASS_CALL_LIKE, calls))) return false;
		if (zend_hash_num_elements(calls.table()) > 0) {
			out = false;
			return true;
		}
		/* the loop variable owns each $expr = $expr->var step */
		zval exprZv;
		ZVAL_OBJ_COPY(&exprZv, exprObject);
		zv::Val expr = zv::Val::adopt(exprZv);
		while (Z_TYPE_P(expr.raw()) == IS_OBJECT && instanceof_function(Z_OBJCE_P(expr.raw()), propertyFetchCe)) {
			zend_object *fetch = Z_OBJ_P(expr.raw());
			zv::Ref var = nodeProp(fetch, PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return false;
			var = var.deref();
			if (var.instanceOf(variableCe)) {
				if (allowOnlyOnThis) {
					zv::Ref name = nodeProp(fetch, PT_LC("name"));
					if (UNEXPECTED(name.raw() == NULL)) return false;
					zv::Ref varName = nodeProp(var.asObject(), PT_LC("name"));
					if (UNEXPECTED(varName.raw() == NULL)) return false;
					varName = varName.deref();
					if (!name.deref().instanceOf(identifierCe) || !varName.isString() || !varName.stringEquals("this")) {
						out = false;
						return true;
					}
				}
			} else if (!var.instanceOf(propertyFetchCe)) {
				out = false;
				return true;
			}

			zv::Ref finder = service(PT_MSS_PROPERTY_REFLECTION_FINDER);
			if (UNEXPECTED(!finder.isObject())) {
				(void) uninitializedProperty("propertyReflectionFinder");
				return false;
			}
			zv::Args args{expr.raw(), self};
			zv::Val propertyReflection = pt_type_call(finder.asObject(), PT_LC("findpropertyreflectionfromnode"), 2, args);
			if (UNEXPECTED(propertyReflection.isUndef())) return false;
			if (propertyReflection.isNull()) {
				out = false;
				return true;
			}
			if (UNEXPECTED(Z_TYPE_P(propertyReflection.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getNativeReflection() on %s", zend_zval_value_name(propertyReflection.raw()));
				return false;
			}

			zv::Val nativePropertyReflection = pt_type_call(Z_OBJ_P(propertyReflection.raw()), PT_LC("getnativereflection"), 0, NULL);
			if (UNEXPECTED(nativePropertyReflection.isUndef())) return false;
			if (nativePropertyReflection.isNull()) {
				out = false;
				return true;
			}
			if (UNEXPECTED(Z_TYPE_P(nativePropertyReflection.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function isReadOnly() on %s", zend_zval_value_name(nativePropertyReflection.raw()));
				return false;
			}
			bool isReadOnly;
			if (UNEXPECTED(!pt_property_adapter_is_read_only(nativePropertyReflection.raw(), isReadOnly))) return false;
			if (!isReadOnly) {
				out = false;
				return true;
			}

			expr = zv::Val::copyOf(var);
		}

		/* return $this->services->checkWholePhpVersionRange ? !$supportsReadOnlyProperties->no() : $supportsReadOnlyProperties->yes(); */
		zend_long supports = phpVersionsTrinary(PT_LC("supportsreadonlyproperties"));
		if (UNEXPECTED(supports < 0)) return false;
		out = checkWholePhpVersionRange() ? supports != PT_TRI_NO : supports == PT_TRI_YES;
		return true;
	}

	/* false = pending exception */
	[[nodiscard]] bool isInClass(bool &out)
	{
		zv::Val classReflection = contextClassReflection();
		if (UNEXPECTED(classReflection.isUndef())) return false;
		out = !classReflection.isNull();
		return true;
	}

	bool isInTrait(bool &out)
	{
		zv::Val traitReflection = contextTraitReflection();
		if (UNEXPECTED(traitReflection.isUndef())) return false;
		out = !traitReflection.isNull();
		return true;
	}

	zv::Val getClassReflection() { return contextClassReflection(); }
	zv::Val getTraitReflection() { return contextTraitReflection(); }
	zv::Val getFunction() const { return copyOfSlot(PT_MS_PROP_FUNCTION); }

	zv::Val getFunctionName()
	{
		zv::Ref function = slot(PT_MS_PROP_FUNCTION);
		if (function.isNull()) return zv::Val::null();
		if (UNEXPECTED(!function.isObject())) {
			zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(function.raw()));
			return zv::Val();
		}
		return pt_type_call(function.asObject(), PT_LC("getname"), 0, NULL);
	}

	zv::Val getNamespace() const { return copyOfSlot(PT_MS_PROP_NAMESPACE); }
	zv::Val getParentScope() const { return copyOfSlot(PT_MS_PROP_PARENT_SCOPE); }

	/* false = pending exception */
	[[nodiscard]] bool canAnyVariableExist(bool &out)
	{
		/* ($this->function === null && !$this->isInAnonymousFunction()) || $this->afterExtractCall */
		if (slot(PT_MS_PROP_FUNCTION).isNull()) {
			bool inAnonymousFunction;
			if (UNEXPECTED(!thisIsInAnonymousFunction(inAnonymousFunction))) return false;
			if (!inAnonymousFunction) {
				out = true;
				return true;
			}
		}
		out = slotBool(PT_MS_PROP_AFTER_EXTRACT_CALL);
		return true;
	}

	zv::Val afterExtractCall()
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.setEmptyArray(CreateArgs::CONDITIONAL_EXPRESSIONS);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, true);
		return scopeFactoryCreate(a);
	}

	/* the tables with $exprString dropped from both; the twin's
	 * `$expressionTypes = $this->expressionTypes; unset(...)` copy-on-write
	 * pair */
	struct TablePair
	{
		zv::Arr expressionTypes;
		zv::Arr nativeExpressionTypes;
		bool changed = false;

		explicit TablePair(const MutatingScope &scope)
			: expressionTypes(zv::Arr::copyOfTable(Z_ARRVAL_P(scope.slot(PT_MS_PROP_EXPRESSION_TYPES).raw()))),
			nativeExpressionTypes(zv::Arr::copyOfTable(Z_ARRVAL_P(scope.slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw())))
		{
		}

		void unset(zend_string *key)
		{
			expressionTypes.separate();
			zend_symtable_del(expressionTypes.table(), key);
			nativeExpressionTypes.separate();
			zend_symtable_del(nativeExpressionTypes.table(), key);
		}

		bool existsInEither(const char *key, size_t len)
		{
			return zend_hash_str_exists(expressionTypes.table(), key, len)
				|| zend_hash_str_exists(nativeExpressionTypes.table(), key, len);
		}
	};

	/* create(...) with the twin's "everything from $this, the tables
	 * replaced" argument list; consumes the pair's tables */
	zv::Val createWithTables(TablePair &tables)
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, zv::Val(std::move(tables.expressionTypes)));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Val(std::move(tables.nativeExpressionTypes)));
		return scopeFactoryCreate(a);
	}

	/* {{{ VolatileExpressionHelper::<method>(...): the twin passes the
	 * two tables by reference — fresh references around the pair's
	 * arrays, read back after the call; -1 = pending exception, else the
	 * bool result */
	int volatileHelperCall(const char *lcname, size_t len, TablePair &tables, uint32_t extraArgc, zval *extraArgv, bool withThis)
	{
		zval argv[5];
		uint32_t argc = 0;
		if (withThis) {
			ZVAL_OBJ(&argv[argc++], self);
		}
		zval exprRef, nativeRef;
		ZVAL_NEW_REF(&exprRef, tables.expressionTypes.raw());
		ZVAL_UNDEF(tables.expressionTypes.raw());
		ZVAL_NEW_REF(&nativeRef, tables.nativeExpressionTypes.raw());
		ZVAL_UNDEF(tables.nativeExpressionTypes.raw());
		ZVAL_COPY_VALUE(&argv[argc++], &exprRef);
		ZVAL_COPY_VALUE(&argv[argc++], &nativeRef);
		for (uint32_t i = 0; i < extraArgc; i++) {
			ZVAL_COPY_VALUE(&argv[argc++], &extraArgv[i]);
		}
		zv::Val result = pt_type_call_static_ce(pt_ce_volatile_expression_helper, lcname, len, argc, argv);
		/* the tables as the helper left them (unwrapped, the references dropped) */
		zval *exprInner = Z_REFVAL(exprRef);
		zval *nativeInner = Z_REFVAL(nativeRef);
		Z_TRY_ADDREF_P(exprInner);
		Z_TRY_ADDREF_P(nativeInner);
		tables.expressionTypes = zv::Arr::adoptVal(zv::Val::adopt(*exprInner));
		tables.nativeExpressionTypes = zv::Arr::adoptVal(zv::Val::adopt(*nativeInner));
		zval_ptr_dtor(&exprRef);
		zval_ptr_dtor(&nativeRef);
		if (UNEXPECTED(result.isUndef())) return -1;
		return zend_is_true(result.raw()) ? 1 : 0;
	}
	/* }}} */

	zv::Val invalidateVolatileExpressions(bool globalStateReads = true)
	{
		TablePair tables(*this);

		/* the native helper's bodies directly (the class is final and static):
		 * the tables are the by-reference arrays */
		bool changed = pt_volatile_expression_helper_invalidate_volatile_function_calls(tables.expressionTypes.raw(), tables.nativeExpressionTypes.raw());
		bool superglobals = pt_volatile_expression_helper_invalidate_superglobals(tables.expressionTypes.raw(), tables.nativeExpressionTypes.raw());
		changed = superglobals || changed;
		zv::Val existence = pt_volatile_expression_helper_invalidate_negative_existence_checks(thisZval(), tables.expressionTypes.raw(), tables.nativeExpressionTypes.raw(), NULL, NULL);
		if (UNEXPECTED(existence.isUndef())) return zv::Val();
		changed = zend_is_true(existence.raw()) || changed;
		if (globalStateReads) {
			zv::Ref reflectionProvider = service(PT_MSS_REFLECTION_PROVIDER);
			if (UNEXPECTED(!reflectionProvider.isObject())) {
				(void) uninitializedProperty("reflectionProvider");
				return zv::Val();
			}
			zv::Val readsChanged = pt_volatile_expression_helper_invalidate_global_state_reads(thisZval(), reflectionProvider.raw(), tables.expressionTypes.raw(), tables.nativeExpressionTypes.raw());
			if (UNEXPECTED(readsChanged.isUndef())) return zv::Val();
			changed = zend_is_true(readsChanged.raw()) || changed;
		}

		if (!changed) return self_();
		return createWithTables(tables);
	}

	zv::Val invalidateGlobalStateWrittenBy(zval *sideEffects)
	{
		zv::Val writtenStates = pt_side_effects_listed_sub_effects(sideEffects, PT_LC("writes-global"));
		if (UNEXPECTED(writtenStates.isUndef())) return zv::Val();
		if (Z_TYPE_P(writtenStates.raw()) == IS_NULL) return invalidateVolatileExpressions();
		if (zend_hash_num_elements(Z_ARRVAL_P(writtenStates.raw())) == 0) return self_();

		TablePair tables(*this);
		zv::Ref reflectionProvider = service(PT_MSS_REFLECTION_PROVIDER);
		if (UNEXPECTED(!reflectionProvider.isObject())) {
			(void) uninitializedProperty("reflectionProvider");
			return zv::Val();
		}
		zv::Val changed = pt_volatile_expression_helper_invalidate_global_state_reads(thisZval(), reflectionProvider.raw(), tables.expressionTypes.raw(), tables.nativeExpressionTypes.raw(), writtenStates.raw());
		if (UNEXPECTED(changed.isUndef())) return zv::Val();
		bool anyChanged = zend_is_true(changed.raw());
		/* in_array('stat-cache', $writtenStates, true) */
		bool writesStatCache = false;
		zval *writtenState;
		ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(writtenStates.raw()), writtenState) {
			if (Z_TYPE_P(writtenState) == IS_STRING && zend_string_equals_literal(Z_STR_P(writtenState), "stat-cache")) {
				writesStatCache = true;
				break;
			}
		} ZEND_HASH_FOREACH_END();
		if (writesStatCache) {
			zv::Val existence = pt_volatile_expression_helper_invalidate_negative_existence_checks(thisZval(), tables.expressionTypes.raw(), tables.nativeExpressionTypes.raw(), NULL, NULL);
			if (UNEXPECTED(existence.isUndef())) return zv::Val();
			anyChanged = zend_is_true(existence.raw()) || anyChanged;
		}
		if (!anyChanged) return self_();
		return createWithTables(tables);
	}

	zv::Val invalidateExistenceCheckExpressions(zval *functionNames, zval *declaredSymbolName)
	{
		TablePair tables(*this);

		zv::Args extra{functionNames, declaredSymbolName};
		int changed = volatileHelperCall(PT_LC("invalidatenegativeexistencechecks"), tables, 2, extra, true);
		if (UNEXPECTED(changed < 0)) return zv::Val();
		if (!changed) return self_();
		return createWithTables(tables);
	}

	zv::Val hasVariableType(zend_string *variableName) { return pt_scope_ops_has_variable_type(thisZval(), variableName); }

	zv::Val getVariableType(zend_string *variableName)
	{
		zval nameZv;
		ZVAL_STR(&nameZv, variableName);
		zv::Val hasVariableTypeResult = thisHasVariableType(&nameZv);
		if (UNEXPECTED(hasVariableTypeResult.isUndef())) return zv::Val();
		zend_long hasVariableType = pt_type_trinary_value(hasVariableTypeResult.raw());
		if (UNEXPECTED(hasVariableType < 0)) return zv::Val();

		if (hasVariableType == PT_TRI_MAYBE) {
			if (zend_string_equals_literal(variableName, "argc")) return pt_static_type_factory_argc();
			if (zend_string_equals_literal(variableName, "argv")) return pt_static_type_factory_argv();
			bool canAnyVariableExist;
			if (UNEXPECTED(!thisCanAnyVariableExist(canAnyVariableExist))) return zv::Val();
			if (canAnyVariableExist) return newMixedType(false);
		}

		if (hasVariableType == PT_TRI_NO) {
			zv::Args args{self, variableName};
			zv::Val exception = pt_type_new(PT_CLASS_UNDEFINED_VARIABLE_EXCEPTION, 2, args);
			if (UNEXPECTED(exception.isUndef())) return zv::Val();
			zval exceptionZv = exception.take();
			zend_throw_exception_object(&exceptionZv);
			return zv::Val();
		}

		zv::Str varExprString = zv::Str::adopt(zend_strpprintf(0, "$%s", ZSTR_VAL(variableName)));
		zval *holder = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), varExprString.get());
		if (holder == NULL) {
			if (isGlobalVariable(variableName)) {
				/* new ArrayType(new BenevolentUnionType([new IntegerType(), new StringType()]), new MixedType(true)) */
				zval integer, string, mixed, benevolent, array;
				if (UNEXPECTED(!pt_integer_type_new(&integer))) return zv::Val();
				if (UNEXPECTED(!pt_string_type_new(&string))) {
					zval_ptr_dtor(&integer);
					return zv::Val();
				}
				zv::Arr members = zv::Arr::create(2);
				members.push(zv::Val::adopt(integer));
				members.push(zv::Val::adopt(string));
				if (UNEXPECTED(!pt_benevolent_union_type_new(&benevolent, members.raw()))) return zv::Val();
				zv::Val benevolentVal = zv::Val::adopt(benevolent);
				if (UNEXPECTED(!pt_mixed_type_new(&mixed, true))) return zv::Val();
				zv::Val mixedVal = zv::Val::adopt(mixed);
				if (UNEXPECTED(!pt_array_type_new(&array, benevolentVal.raw(), mixedVal.raw()))) return zv::Val();
				return zv::Val::adopt(array);
			}
			return newMixedType(false);
		}

		return holderType(zv::Ref(holder));
	}

	static zv::Val newIntegerType()
	{
		zval integer;
		if (UNEXPECTED(!pt_integer_type_new(&integer))) return zv::Val();
		return zv::Val::adopt(integer);
	}

	static zv::Val newFloatType()
	{
		zval floatType;
		if (UNEXPECTED(!pt_float_type_new(&floatType))) return zv::Val();
		return zv::Val::adopt(floatType);
	}

	static zv::Val newMixedType(bool isExplicitMixed)
	{
		zval mixed;
		if (UNEXPECTED(!pt_mixed_type_new(&mixed, isExplicitMixed))) return zv::Val();
		return zv::Val::adopt(mixed);
	}

	/* getDefinedVariables() (certainty yes) / getMaybeDefinedVariables()
	 * (certainty maybe): one body, parametrized by the certainty value */
	zv::Val definedVariables(zend_long certainty)
	{
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(variableCe == NULL)) return zv::Val();
		zv::Arr variables = zv::Arr::create(0);
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_EXPRESSION_TYPES).raw())) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			if (!expr.ref().instanceOf(variableCe)) continue;
			zend_long holderCertaintyValue = holderCertainty(entry.value());
			if (UNEXPECTED(holderCertaintyValue < 0)) return zv::Val();
			if (holderCertaintyValue != certainty) continue;

			/* substr($exprString, 1) */
			zend_string *exprString = entry.stringKeyOrNull();
			zv::Str owned;
			if (exprString == NULL) {
				owned = zv::Str::adopt(zend_long_to_str((zend_long) entry.indexKey()));
				exprString = owned.get();
			}
			variables.push(zv::Val::adoptString(zend_string_init(ZSTR_VAL(exprString) + 1, ZSTR_LEN(exprString) - 1, 0)));
		}

		return zv::Val(std::move(variables));
	}

	zv::Val getDefinedVariables() { return definedVariables(PT_TRI_YES); }
	zv::Val getMaybeDefinedVariables() { return definedVariables(PT_TRI_MAYBE); }

	/* the string of a getNodeKey() result (an Error when a subclass
	 * returned something else) */
	static zend_string *keyString(zv::Val &key)
	{
		if (UNEXPECTED(Z_TYPE_P(key.raw()) != IS_STRING)) {
			zend_type_error("MutatingScope::getNodeKey(): Return value must be of type string, %s returned", zend_zval_value_name(key.raw()));
			return NULL;
		}
		return Z_STR_P(key.raw());
	}

	/* $a->isSuperTypeOf($b)->yes(); false = pending exception */
	[[nodiscard]] static bool isSuperTypeOfYes(zend_object *a, zval *b, bool &out)
	{
		zv::Val result = pt_type_op(a, PT_OP_IS_SUPER_TYPE_OF, 1, b);
		if (UNEXPECTED(result.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(result.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function yes() on %s", zend_zval_value_name(result.raw()));
			return false;
		}
		zv::Val yes = pt_type_call(Z_OBJ_P(result.raw()), PT_LC("yes"), 0, NULL);
		if (UNEXPECTED(yes.isUndef())) return false;
		out = zend_is_true(yes.raw());
		return true;
	}


	/* private */
	static bool isGlobalVariable(zend_string *variableName) { return pt_is_superglobal_name(variableName); }

	/* false = pending exception */
	[[nodiscard]] bool hasConstant(zend_object *name, bool &out)
	{
		zval nameNodeZv;
		ZVAL_OBJ(&nameNodeZv, name);
		zv::Val nameString = pt_name_node_to_string(&nameNodeZv);
		if (UNEXPECTED(nameString.isUndef())) return false;
		bool isCompilerHaltOffset = Z_TYPE_P(nameString.raw()) == IS_STRING && zend_string_equals_literal(Z_STR_P(nameString.raw()), "__COMPILER_HALT_OFFSET__");
		if (isCompilerHaltOffset) return fileHasCompilerHaltStatementCalls(out);

		zv::Val globalConstantType = getGlobalConstantType(name);
		if (UNEXPECTED(globalConstantType.isUndef())) return false;
		if (!globalConstantType.isNull()) {
			out = true;
			return true;
		}

		zv::Ref reflectionProvider = service(PT_MSS_REFLECTION_PROVIDER);
		if (UNEXPECTED(!reflectionProvider.isObject())) {
			(void) uninitializedProperty("reflectionProvider");
			return false;
		}
		zv::Args args{name, self};
		zv::Val result = pt_type_call(reflectionProvider.asObject(), PT_LC("hasconstant"), 2, args);
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	/* private; false = pending exception */
	[[nodiscard]] bool fileHasCompilerHaltStatementCalls(bool &out)
	{
		zv::Ref parser = service(PT_MSS_PARSER);
		if (UNEXPECTED(!parser.isObject())) {
			(void) uninitializedProperty("parser");
			return false;
		}
		zv::Val file = thisGetFile();
		if (UNEXPECTED(file.isUndef())) return false;
		zv::Val nodes = pt_type_call(parser.asObject(), PT_LC("parsefile"), 1, file.raw());
		if (UNEXPECTED(nodes.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(nodes.raw()) != IS_ARRAY)) {
			zend_type_error("foreach() argument must be of type array|object, %s given", zend_zval_value_name(nodes.raw()));
			return false;
		}
		for (auto entry : zv::ArrRef(nodes.raw())) {
			bool isHaltCompiler;
			if (UNEXPECTED(!isInstance(entry.value().deref(), PT_CLASS_HALT_COMPILER, isHaltCompiler))) return false;
			if (isHaltCompiler) {
				out = true;
				return true;
			}
		}

		out = false;
		return true;
	}

	bool isInAnonymousFunction() const { return !slot(PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION).isNull(); }
	zv::Val getAnonymousFunctionReflection() const { return copyOfSlot(PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION); }

	zv::Val getAnonymousFunctionReturnType()
	{
		zv::Ref reflection = slot(PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION);
		if (reflection.isNull()) return zv::Val::null();
		if (UNEXPECTED(!reflection.isObject())) {
			zend_throw_error(NULL, "Call to a member function getReturnType() on %s", zend_zval_value_name(reflection.raw()));
			return zv::Val();
		}
		return pt_type_call(reflection.asObject(), PT_LC("getreturntype"), 0, NULL);
	}

	zv::Val withAnonymousFunctionReflection(zval *anonymousFunctionReflection)
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.set(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, zv::Ref(anonymousFunctionReflection));
		return scopeFactoryCreate(a);
	}

	/* {{{ the type resolution core (twin 1054–1808) */

	/* {{{ collaborator reads shared by the type resolution core */

	/* $this->expressionResultStorageStack->getCurrent(); UNDEF = pending
	 * exception, else null or the storage */
	zv::Val currentStorage()
	{
		zv::Ref stack = service(PT_MSS_EXPRESSION_RESULT_STORAGE_STACK);
		if (UNEXPECTED(!stack.isObject())) return uninitializedProperty("expressionResultStorageStack");
		return pt_expression_result_storage_stack_current(stack.raw());
	}

	/* $storage->findExpressionResult($node) for the (non-null) result of
	 * currentStorage(); UNDEF = pending exception, else null or the result */
	static zv::Val storageFind(zv::Val &storage, zend_object *node)
	{
		if (UNEXPECTED(Z_TYPE_P(storage.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function findExpressionResult() on %s", zend_zval_value_name(storage.raw()));
			return zv::Val();
		}
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		return pt_expression_result_storage_find(storage.raw(), &nodeZv);
	}

	/* $storage !== null ? $storage->duplicate() : new ExpressionResultStorage() */
	static zv::Val onDemandStorage(zv::Val &storage)
	{
		if (storage.isNull()) return pt_expression_result_storage_new();
		if (UNEXPECTED(Z_TYPE_P(storage.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function duplicate() on %s", zend_zval_value_name(storage.raw()));
			return zv::Val();
		}
		return pt_expression_result_storage_duplicate(storage.raw());
	}

	/* $this->container->getByType($className); UNDEF = pending exception */
	zv::Val containerGetByType(const char *className, size_t len)
	{
		zv::Ref container = service(PT_MSS_CONTAINER);
		if (UNEXPECTED(!container.isObject())) return uninitializedProperty("container");
		zval name;
		ZVAL_STRINGL(&name, className, len);
		zv::Val service = pt_type_call(container.asObject(), PT_LC("getbytype"), 1, &name);
		zval_ptr_dtor(&name);
		return service;
	}

	/* the object of a getByType() / toWalkScope() result, an Error on
	 * anything else (a subclass returned a non-object) */
	static zend_object *requireObject(zv::Val &value, const char *methodName)
	{
		if (UNEXPECTED(Z_TYPE_P(value.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function %s() on %s", methodName, zend_zval_value_name(value.raw()));
			return NULL;
		}
		return Z_OBJ_P(value.raw());
	}

	/* $this->container->getByType(NodeScopeResolver::class)->processExprOnDemand($node, $scope, $storage) */
	zv::Val processExprOnDemand(zend_object *node, zval *scope, zv::Val storage)
	{
		zv::Val resolver = containerGetByType(PT_LC("PHPStan\\Analyser\\NodeScopeResolver"));
		if (UNEXPECTED(resolver.isUndef())) return zv::Val();
		zend_object *resolverObject = requireObject(resolver, "processExprOnDemand");
		if (UNEXPECTED(resolverObject == NULL)) return zv::Val();
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		return pt_node_scope_resolver_process_expr_on_demand(resolver.raw(), &nodeZv, scope, storage.raw());
	}

	/* $scope->nativeTypesPromoted of any scope object (the walk scope a
	 * subclass's toWalkScope() returns need not be this class): the slot
	 * of a native scope, the property table of anything else; false =
	 * pending exception */
	static bool scopeNativeTypesPromoted(zend_object *scope, bool &out)
	{
		if (pt_ce_mutating_scope != NULL && instanceof_function(scope->ce, pt_ce_mutating_scope)) {
			zv::Ref value = zv::ObjRef(scope).propAt(PT_MS_PROP_NATIVE_TYPES_PROMOTED);
			if (UNEXPECTED(value.isUndef())) {
				(void) uninitializedProperty("nativeTypesPromoted");
				return false;
			}
			out = value.isTrue();
			return true;
		}
		zv::Ref value = zv::ObjRef(scope).prop(PT_LC("nativeTypesPromoted"));
		if (UNEXPECTED(value.raw() == NULL)) {
			zend_error(E_WARNING, "Undefined property: %s::$nativeTypesPromoted", ZSTR_VAL(scope->ce->name));
			out = false;
			return EG(exception) == NULL;
		}
		if (UNEXPECTED(value.isUndef())) {
			zend_throw_error(NULL, "Typed property %s::$nativeTypesPromoted must not be accessed before initialization", ZSTR_VAL(scope->ce->name));
			return false;
		}
		out = zend_is_true(value.deref().raw());
		return true;
	}

	/* $result->getTypeOnScope($scope, $scope->nativeTypesPromoted) — the
	 * property read again at the call, as the twin spells it */
	static zv::Val typeOnScope(zend_object *result, zval *scope)
	{
		bool promoted;
		if (UNEXPECTED(!scopeNativeTypesPromoted(Z_OBJ_P(scope), promoted))) return zv::Val();
		zval resultZv;
		ZVAL_OBJ(&resultZv, result);
		return pt_expression_result_get_type_on_scope(&resultZv, scope, promoted);
	}

	/* a promoted slot the constructor never wrote: the twin's Error */
	bool requireSlot(uint32_t index, const char *name)
	{
		if (UNEXPECTED(slot(index).isUndef())) {
			(void) uninitializedProperty(name);
			return false;
		}
		return true;
	}

	/* $a->equals($b): the native holders' body when both are native, the
	 * method of anything else; false = pending exception */
	[[nodiscard]] static bool holderEquals(zv::Ref a, zv::Ref b, bool &out)
	{
		a = a.deref();
		b = b.deref();
		if (UNEXPECTED(!a.isObject())) {
			zend_throw_error(NULL, "Call to a member function equals() on %s", zend_zval_value_name(a.raw()));
			return false;
		}
		if (EXPECTED(a.asObject()->ce == pt_ce_expr_type_holder && b.isObject() && b.asObject()->ce == pt_ce_expr_type_holder)) {
			return pt_holder_equals(a.raw(), b.raw(), &out);
		}
		zv::Val result = pt_type_call(a.asObject(), PT_LC("equals"), 1, b.raw());
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	/* $a === $b for two objects (false for anything else, as === is) */
	static bool sameObject(zv::Ref a, zv::Ref b)
	{
		a = a.deref();
		b = b.deref();
		return a.isObject() && b.isObject() && a.asObject() == b.asObject();
	}

	/* $table[$key] for the key of a foreach entry over another table (a
	 * string key is never numeric in a PHP array — plain hash lookup) */
	static zval *findByEntryKey(HashTable *table, const zv::ArrayEntry &entry)
	{
		zend_string *key = entry.stringKeyOrNull();
		return key != NULL ? zend_hash_find(table, key) : zend_hash_index_find(table, entry.indexKey());
	}

	/* isset($table[$key]) for such a key */
	static bool issetByEntryKey(HashTable *table, const zv::ArrayEntry &entry)
	{
		zval *found = findByEntryKey(table, entry);
		if (found == NULL) return false;
		ZVAL_DEREF(found);
		return Z_TYPE_P(found) != IS_NULL;
	}

	/* $table[$key] = $value / unset($table[$key]) for such a key */
	static void updateByEntryKey(HashTable *table, const zv::ArrayEntry &entry, zval *value)
	{
		zend_string *key = entry.stringKeyOrNull();
		if (key != NULL) {
			zend_hash_update(table, key, value);
		} else {
			zend_hash_index_update(table, entry.indexKey(), value);
		}
	}

	static void deleteByEntryKey(HashTable *table, const zv::ArrayEntry &entry)
	{
		zend_string *key = entry.stringKeyOrNull();
		if (key != NULL) {
			zend_hash_del(table, key);
		} else {
			zend_hash_index_del(table, entry.indexKey());
		}
	}

	/* the string of a foreach key handed to a string parameter of a
	 * private static helper: an integer key is the twin's strict_types
	 * TypeError */
	static zend_string *entryKeyString(const zv::ArrayEntry &entry, const char *method, const char *parameter)
	{
		zend_string *key = entry.stringKeyOrNull();
		if (UNEXPECTED(key == NULL)) {
			zend_type_error("PHPStan\\Analyser\\MutatingScope::%s(): Argument #1 ($%s) must be of type string, int given", method, parameter);
			return NULL;
		}
		return key;
	}

	/* $array === ['static'] / $array === [$className]: one entry at key 0
	 * holding that string */
	static bool isSingleStringList(HashTable *array, const char *value, size_t len)
	{
		if (zend_hash_num_elements(array) != 1) return false;
		zval *first = zend_hash_index_find(array, 0);
		return first != NULL && Z_TYPE_P(first) == IS_STRING && zend_string_equals_cstr(Z_STR_P(first), value, len);
	}

	/* $this->inClosureBindScopeClasses[0] as a string return value: the
	 * twin's undefined-offset warning then the return-type TypeError when
	 * the entry is missing; NULL = pending exception */
	[[nodiscard]] static zend_string *firstBindScopeClass(HashTable *array, const char *method)
	{
		zval *first = zend_hash_index_find(array, 0);
		if (UNEXPECTED(first == NULL)) {
			zend_error(E_WARNING, "Undefined array key 0");
			if (EG(exception)) return NULL;
			zend_type_error("PHPStan\\Analyser\\MutatingScope::%s(): Return value must be of type string, null returned", method);
			return NULL;
		}
		ZVAL_DEREF(first);
		if (UNEXPECTED(Z_TYPE_P(first) != IS_STRING)) {
			zend_type_error("PHPStan\\Analyser\\MutatingScope::%s(): Return value must be of type string, %s returned", method, zend_zval_value_name(first));
			return NULL;
		}
		return Z_STR_P(first);
	}

	/* $expr instanceof Variable && is_string($expr->name); false = pending exception */
	[[nodiscard]] static bool isVariableWithStringName(zend_object *expr, bool &out)
	{
		zend_class_entry *variableCe = pt_class_loaded(PT_CLASS_VARIABLE);
		if (variableCe == NULL) {
			out = false;
			return EG(exception) == NULL;
		}
		if (!instanceof_function(expr->ce, variableCe)) {
			out = false;
			return true;
		}
		zv::Ref name = nodeProp(expr, PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return false;
		out = name.deref().isString();
		return true;
	}

	/* $expr->name instanceof <class-map class> (Identifier / VarLikeIdentifier) */
	static bool nodeNameIs(zend_object *expr, int classIdx, bool &out)
	{
		zv::Ref name = nodeProp(expr, PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return false;
		return isInstance(name.deref(), classIdx, out);
	}

	/* !$call->isPartialFunctionApplication() && $call->getArgs() === []; false = pending exception */
	[[nodiscard]] static bool isArgumentLessPlainCall(zend_object *call, bool &out)
	{
		bool fcc;
		if (UNEXPECTED(!pt_call_like_is_partial_function_application(call, fcc))) return false;
		if (fcc) {
			out = false;
			return true;
		}
		zv::Val hold;
		zval *args = pt_call_like_args(call, hold);
		if (UNEXPECTED(args == NULL)) return false;
		out = Z_TYPE_P(args) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(args)) == 0;
		return true;
	}

	/* throw new ShouldNotHappenException(sprintf('...%s on line %d...', get_class($node), $node->getStartLine())) */
	static void throwUnprocessedNode(zend_object *node, const char *format)
	{
		zv::Val line = pt_type_call(node, PT_LC("getstartline"), 0, NULL);
		if (UNEXPECTED(line.isUndef())) return;
		zend_class_entry *ce = pt_class(PT_CLASS_SHOULD_NOT_HAPPEN);
		if (UNEXPECTED(ce == NULL)) return;
		zend_throw_exception_ex(ce, 0, format, ZSTR_VAL(node->ce->name), (int) zval_get_long(line.raw()));
	}

	/* }}} */

	/* {{{ the NodeScopeResolver::$guard* diagnostics getType() and
	 * obtainResultForNode() read */

	/* NodeScopeResolver::$<name>; NULL = pending exception */
	[[nodiscard]] static zval *guardStatic(const char *name, size_t len)
	{
		zend_class_entry *ce = pt_ce_node_scope_resolver;
		if (UNEXPECTED(ce == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: PHPStan\\Analyser\\NodeScopeResolver is not activated");
			return NULL;
		}
		zval *value = zend_read_static_property(ce, name, len, 0);
		if (UNEXPECTED(value == NULL)) return NULL;
		ZVAL_DEREF(value);
		return value;
	}

	/* isset(NodeScopeResolver::$<name>[$id]); false = pending exception */
	[[nodiscard]] static bool guardIdIsSet(const char *name, size_t len, zend_ulong id, bool &out)
	{
		zval *table = guardStatic(name, len);
		if (UNEXPECTED(table == NULL)) return false;
		out = false;
		if (Z_TYPE_P(table) == IS_ARRAY) {
			zval *found = zend_hash_index_find(Z_ARRVAL_P(table), id);
			if (found != NULL) {
				ZVAL_DEREF(found);
				out = Z_TYPE_P(found) != IS_NULL;
			}
		}
		return true;
	}

	/* NodeScopeResolver::$guardNewWorld && isset($guardRealExprIds[id]) &&
	 * !isset($guardProcessedExprIds[id]); false = pending exception */
	[[nodiscard]] static bool guardFires(zend_object *node, bool &fires)
	{
		fires = false;
		zval *flag = guardStatic(PT_LC("guardNewWorld"));
		if (UNEXPECTED(flag == NULL)) return false;
		if (!zend_is_true(flag)) return true;
		bool real;
		if (UNEXPECTED(!guardIdIsSet(PT_LC("guardRealExprIds"), node->handle, real))) return false;
		if (!real) return true;
		bool processed;
		if (UNEXPECTED(!guardIdIsSet(PT_LC("guardProcessedExprIds"), node->handle, processed))) return false;
		fires = !processed;
		return true;
	}

	/* the nodes getType()'s guard exempts: a variable read is scope state
	 * and a literal is a constant */
	static bool isVariableOrLiteral(zend_object *node, bool &out)
	{
		if (UNEXPECTED(!isVariableWithStringName(node, out))) return false;
		if (out) return true;
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		static const int literalClasses[] = { PT_CLASS_SCALAR_STRING, PT_CLASS_SCALAR_INT, PT_CLASS_SCALAR_FLOAT };
		for (int classIdx : literalClasses) {
			if (UNEXPECTED(!isInstance(zv::Ref(&nodeZv), classIdx, out))) return false;
			if (out) return true;
		}
		return true;
	}

	/* }}} */

	/** @api */
	zv::Val getType(zend_object *node)
	{
		bool fires;
		if (UNEXPECTED(!guardFires(node, fires))) return zv::Val();
		if (UNEXPECTED(fires)) {
			bool exempt;
			if (UNEXPECTED(!isVariableOrLiteral(node, exempt))) return zv::Val();
			if (!exempt) {
				throwUnprocessedNode(node, "getType() asked about non-synthetic %s on line %d before it was processed by processExprNode() - it should consume the node's ExpressionResult instead.");
				return zv::Val();
			}
		}

		zend_string *keyRaw = NULL;
		zv::Val cached = pt_scope_ops_get_type_from_cache(thisZval(), node, &keyRaw);
		if (UNEXPECTED(cached.isUndef())) return zv::Val();
		zv::Str key = zv::Str::adopt(keyRaw);
		if (!cached.isNull()) return cached;

		zv::Val resolved = resolveType(key.get(), node);
		if (UNEXPECTED(resolved.isUndef())) return zv::Val();
		zv::Val type = pt_type_utils_resolve_late_resolvable_types(resolved.raw());
		if (UNEXPECTED(type.isUndef())) return zv::Val();
		/* $this->resolvedTypes[$key] = $type */
		zval *table = OBJ_PROP_NUM(self, PT_MS_PROP_RESOLVED_TYPES);
		if (UNEXPECTED(Z_TYPE_P(table) != IS_ARRAY)) {
			zend_throw_error(NULL, "Cannot use a scalar value as an array");
			return zv::Val();
		}
		SEPARATE_ARRAY(table);
		zval copy;
		ZVAL_COPY(&copy, type.raw());
		zend_symtable_update(Z_ARRVAL_P(table), key.get(), &copy);
		return type;
	}

	zv::Val getScopeType(zval *expr) { return thisGetType(expr); }

	zv::Val getScopeNativeType(zval *expr) { return thisGetNativeType(expr); }

	/* getNodeKey() 1093 and getExprPrinter() 1099: below, out of the twin's file order */

	/** @internal called by ScopeOps */
	zv::Val duplicateWith(zval *expressionTypes, zval *nativeExpressionTypes, zval *conditionalExpressions, zval *currentlyAssignedExpressions, zval *currentlyAllowedUndefinedExpressions, zval *inFunctionCallsStack, bool inFirstLevelStatement, bool afterExtractCall)
	{
		CreateArgs a;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONTEXT, "context"))) return zv::Val();
		a.set(CreateArgs::CONTEXT, slot(PT_MS_PROP_CONTEXT));
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		a.set(CreateArgs::EXPRESSION_TYPES, zv::Ref(expressionTypes));
		a.set(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Ref(nativeExpressionTypes));
		a.set(CreateArgs::CONDITIONAL_EXPRESSIONS, zv::Ref(conditionalExpressions));
		static const struct { uint32_t slot; uint32_t arg; const char *name; } fromSlots[] = {
			{ PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses" },
			{ PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION, CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, "anonymousFunctionReflection" },
		};
		for (const auto &entry : fromSlots) {
			if (UNEXPECTED(!requireSlot(entry.slot, entry.name))) return zv::Val();
			a.set(entry.arg, slot(entry.slot));
		}
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, inFirstLevelStatement);
		a.set(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS, zv::Ref(currentlyAssignedExpressions));
		a.set(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, zv::Ref(currentlyAllowedUndefinedExpressions));
		a.set(CreateArgs::IN_FUNCTION_CALLS_STACK, zv::Ref(inFunctionCallsStack));
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, afterExtractCall);
		static const struct { uint32_t slot; uint32_t arg; const char *name; } tailFromSlots[] = {
			{ PT_MS_PROP_PARENT_SCOPE, CreateArgs::PARENT_SCOPE, "parentScope" },
			{ PT_MS_PROP_NATIVE_TYPES_PROMOTED, CreateArgs::NATIVE_TYPES_PROMOTED, "nativeTypesPromoted" },
			{ PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME, CreateArgs::TEMPLATE_ARGUMENT_FRAME, "templateArgumentFrame" },
			{ PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints" },
		};
		for (const auto &entry : tailFromSlots) {
			if (UNEXPECTED(!requireSlot(entry.slot, entry.name))) return zv::Val();
			a.set(entry.arg, slot(entry.slot));
		}
		return scopeFactoryCreate(a);
	}

	/* $relevantRoots: NULL for null */
	zv::Val getClosureScopeCacheKey(zval *relevantRoots)
	{
		zval *cacheLevel = pt_verbosity_level_singleton(PT_VERBOSITY_LEVEL_CACHE);
		if (UNEXPECTED(cacheLevel == NULL)) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		/* $parts, joined by "\n" as they are collected (implode) */
		smart_str parts = {};
		bool first = true;
		auto separate = [&]() {
			if (!first) {
				smart_str_appendc(&parts, '\n');
			}
			first = false;
		};
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_EXPRESSION_TYPES).raw())) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) {
				smart_str_free(&parts);
				return zv::Val();
			}
			bool isVirtual;
			if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_VIRTUAL_NODE, isVirtual))) {
				smart_str_free(&parts);
				return zv::Val();
			}
			if (isVirtual) continue;
			zend_string *exprString = entry.stringKeyOrNull();
			if (relevantRoots != NULL) {
				if (UNEXPECTED(exprString == NULL)) {
					entryKeyString(entry, "exprStringIsRootedIn", "exprString");
					smart_str_free(&parts);
					return zv::Val();
				}
				bool rooted;
				if (UNEXPECTED(!exprStringIsRootedIn(exprString, Z_ARRVAL_P(relevantRoots), rooted))) {
					smart_str_free(&parts);
					return zv::Val();
				}
				if (!rooted) continue;
			}
			zv::Val type = holderType(entry.value());
			if (UNEXPECTED(type.isUndef())) {
				smart_str_free(&parts);
				return zv::Val();
			}
			zv::Val description = describeAt(type, cacheLevel);
			if (UNEXPECTED(description.isUndef())) {
				smart_str_free(&parts);
				return zv::Val();
			}
			separate();
			if (exprString != NULL) {
				smart_str_append(&parts, exprString);
			} else {
				smart_str_append_long(&parts, (zend_long) entry.indexKey());
			}
			smart_str_appendl(&parts, "::", 2);
			smart_str_append(&parts, Z_STR_P(description.raw()));
		}
		separate();
		smart_str_appendl(&parts, "---", 3);

		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) {
			smart_str_free(&parts);
			return zv::Val();
		}
		zv::ArrRef stack(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw());
		separate();
		smart_str_appendc(&parts, ':');
		smart_str_append_long(&parts, (zend_long) stack.size());
		for (auto entry : stack) {
			/* [, $parameter] */
			zv::Ref pair = entry.value().deref();
			zval *parameter = NULL;
			if (pair.isArray()) {
				parameter = zend_hash_index_find(Z_ARRVAL_P(pair.raw()), 1);
				if (parameter == NULL) {
					zend_error(E_WARNING, "Undefined array key 1");
					if (UNEXPECTED(EG(exception))) {
						smart_str_free(&parts);
						return zv::Val();
					}
				}
			}
			separate();
			if (parameter == NULL || Z_TYPE_P(parameter) == IS_NULL) {
				smart_str_appendl(&parts, ",null", 5);
				continue;
			}
			ZVAL_DEREF(parameter);
			if (UNEXPECTED(Z_TYPE_P(parameter) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getType() on %s", zend_zval_value_name(parameter));
				smart_str_free(&parts);
				return zv::Val();
			}
			zv::Val type = pt_type_call(Z_OBJ_P(parameter), PT_LC("gettype"), 0, NULL);
			if (UNEXPECTED(type.isUndef())) {
				smart_str_free(&parts);
				return zv::Val();
			}
			zv::Val description = describeAt(type, cacheLevel);
			if (UNEXPECTED(description.isUndef())) {
				smart_str_free(&parts);
				return zv::Val();
			}
			smart_str_appendc(&parts, ',');
			smart_str_append(&parts, Z_STR_P(description.raw()));
		}
		smart_str_0(&parts);

		/* md5(implode("\n", $parts)) */
		PHP_MD5_CTX context;
		unsigned char digest[16];
		char hex[33];
		PHP_MD5Init(&context);
		if (parts.s != NULL) {
			PHP_MD5Update(&context, (const unsigned char *) ZSTR_VAL(parts.s), ZSTR_LEN(parts.s));
		}
		PHP_MD5Final(digest, &context);
		/* make_digest_ex()'s lowercase hex, spelled out: its length parameter
		 * became a size_t in 8.5, so a call compiles differently per version */
		static const char hexDigits[] = "0123456789abcdef";
		for (size_t i = 0; i < sizeof(digest); i++) {
			hex[2 * i] = hexDigits[digest[i] >> 4];
			hex[2 * i + 1] = hexDigits[digest[i] & 0x0f];
		}
		hex[32] = '\0';
		smart_str_free(&parts);
		return zv::Val::string(hex, 32);
	}

	/* $type->describe($level) as a string; UNDEF = pending exception */
	static zv::Val describeAt(zv::Val &type, zval *level)
	{
		if (UNEXPECTED(Z_TYPE_P(type.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function describe() on %s", zend_zval_value_name(type.raw()));
			return zv::Val();
		}
		zv::Val description = pt_type_op(Z_OBJ_P(type.raw()), PT_OP_DESCRIBE, 1, level);
		if (UNEXPECTED(description.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(description.raw()) != IS_STRING)) {
			zend_string *converted = zval_get_string(description.raw());
			if (UNEXPECTED(EG(exception))) {
				zend_string_release(converted);
				return zv::Val();
			}
			return zv::Val::adoptString(converted);
		}
		return description;
	}

	/* private static; false = pending exception */
	[[nodiscard]] static bool exprStringIsRootedIn(zend_string *exprString, HashTable *roots, bool &out)
	{
		for (auto entry : zv::TableRef(roots)) {
			zv::Ref root = entry.value().deref();
			if (root.isString() && zend_string_equals(exprString, root.asString())) {
				out = true;
				return true;
			}
			if (UNEXPECTED(!root.isString())) {
				zend_type_error("str_starts_with(): Argument #2 ($needle) must be of type string, %s given", zend_zval_value_name(root.raw()));
				return false;
			}
			zend_string *rootString = root.asString();
			if (ZSTR_LEN(exprString) < ZSTR_LEN(rootString) || memcmp(ZSTR_VAL(exprString), ZSTR_VAL(rootString), ZSTR_LEN(rootString)) != 0) continue;
			/* $exprString[strlen($root)] — the strings differ, so the
			 * expression is strictly longer */
			unsigned char next = (unsigned char) ZSTR_VAL(exprString)[ZSTR_LEN(rootString)];
			if (next != '_' && !isalnum(next)) {
				out = true;
				return true;
			}
		}
		out = false;
		return true;
	}

	/* private */
	zv::Val resolveType(zend_string *exprString, zend_object *node)
	{
		zv::Ref extensions = service(PT_MSS_EXPRESSION_TYPE_RESOLVER_EXTENSIONS);
		if (UNEXPECTED(!extensions.isObject())) return uninitializedProperty("expressionTypeResolverExtensions");
		zv::Val all = pt_extensions_collection_get_all(extensions.asObject());
		if (UNEXPECTED(all.isUndef())) return zv::Val();
		if (EXPECTED(Z_TYPE_P(all.raw()) == IS_ARRAY)) {
			zv::Args args{node, self};
			for (auto entry : zv::ArrRef(all.raw())) {
				zv::Ref extension = entry.value().deref();
				if (UNEXPECTED(!extension.isObject())) {
					zend_throw_error(NULL, "Call to a member function getType() on %s", zend_zval_value_name(extension.raw()));
					return zv::Val();
				}
				zv::Val type = pt_type_call(extension.asObject(), PT_LC("gettype"), 2, args);
				if (UNEXPECTED(type.isUndef())) return zv::Val();
				if (!type.isNull()) return type;
			}
		} else {
			zend_error(E_WARNING, "foreach() argument must be of type array|object, %s given", zend_zval_value_name(all.raw()));
			if (UNEXPECTED(EG(exception))) return zv::Val();
		}

		zv::Val expressionType = pt_scope_ops_expression_type_by_key(thisZval(), node, exprString);
		if (UNEXPECTED(expressionType.isUndef())) return zv::Val();
		if (!expressionType.isNull()) return expressionType;

		/* NodeScopeResolver intercepts a first-class callable CallLike before
		 * the ExprHandler dispatch - no handler supports the original node,
		 * its closure type lives on the stored result's typeCallback */
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		bool isCallLike;
		if (UNEXPECTED(!isInstance(zv::Ref(&nodeZv), PT_CLASS_CALL_LIKE, isCallLike))) return zv::Val();
		if (isCallLike) {
			bool fcc;
			if (UNEXPECTED(!pt_call_like_is_partial_function_application(node, fcc))) return zv::Val();
			if (fcc) return resolveTypeOfNewWorldHandlerNode(node);
		}

		zv::Ref container = service(PT_MSS_CONTAINER);
		if (UNEXPECTED(!container.isObject())) return uninitializedProperty("container");
		zv::Val exprHandler = pt_expr_handler_registry_resolve(node, container.raw());
		if (UNEXPECTED(exprHandler.isUndef())) return zv::Val();
		if (!exprHandler.isNull()) return resolveTypeOfNewWorldHandlerNode(node);

		return pt_type_new_mixed_type();
	}

	/* private */
	zv::Val resolveTypeOfNewWorldHandlerNode(zend_object *node)
	{
		/* the hooks are the boundary between the rule-facing world and the
		 * engine - a rule's NodeCallbackScope must not flow into result
		 * callbacks or on-demand processing */
		zv::Val scope = thisToWalkScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		if (UNEXPECTED(requireObject(scope, "toWalkScope") == NULL)) return zv::Val();
		zv::Val storage = currentStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		bool counterfactualAsk = false;
		if (!storage.isNull()) {
			zv::Val result = storageFind(storage, node);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			if (!result.isNull()) {
				zend_object *resultObject = requireObject(result, "canResolveOwnType");
				if (UNEXPECTED(resultObject == NULL)) return zv::Val();
				bool canResolve;
				if (UNEXPECTED(!pt_expression_result_can_resolve_own_type(resultObject, canResolve))) return zv::Val();
				if (canResolve) {
					/* a counterfactual ask must re-price the node on that
					 * scope - the memoized walk-position type answers a
					 * different question */
					bool promoted;
					if (UNEXPECTED(!scopeNativeTypesPromoted(Z_OBJ_P(scope.raw()), promoted))) return zv::Val();
					bool matches;
					if (UNEXPECTED(!pt_expression_result_ask_scope_variable_state_matches(result.raw(), scope.raw(), promoted, matches))) return zv::Val();
					counterfactualAsk = !matches;
					if (!counterfactualAsk) return typeOnScope(resultObject, scope.raw());
				}
			}
		}

		/* A closure/arrow function type is computed directly - never by
		 * processing it on demand, which would re-enter
		 * ClosureHandler::processExpr() endlessly */
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		bool isClosure;
		if (UNEXPECTED(!isInstance(zv::Ref(&nodeZv), PT_CLASS_CLOSURE_EXPR, isClosure))) return zv::Val();
		if (!isClosure) {
			if (UNEXPECTED(!isInstance(zv::Ref(&nodeZv), PT_CLASS_ARROW_FUNCTION, isClosure))) return zv::Val();
		}
		if (isClosure) {
			zv::Val closureProcessor = containerGetByType(PT_LC("PHPStan\\Analyser\\ClosureProcessor"));
			if (UNEXPECTED(closureProcessor.isUndef())) return zv::Val();
			zend_object *processorObject = requireObject(closureProcessor, "getClosureType");
			if (UNEXPECTED(processorObject == NULL)) return zv::Val();
			zval nodeArg;
			ZVAL_OBJ(&nodeArg, node);
			return pt_closure_processor_get_closure_type(closureProcessor.raw(), scope.raw(), &nodeArg, storage.raw());
		}

		if (!counterfactualAsk && !storage.isNull()) {
			zv::Val stored = storageFind(storage, node);
			if (UNEXPECTED(stored.isUndef())) return zv::Val();
			if (!stored.isNull()) {
				zend_class_entry *ce = pt_class(PT_CLASS_SHOULD_NOT_HAPPEN);
				if (ce != NULL) {
					zend_throw_exception_ex(ce, 0, "ExpressionResult of %s cannot resolve its own type (no eager type, no typeCallback).", ZSTR_VAL(node->ce->name));
				}
				return zv::Val();
			}
		}

		/* a synthetic node, or no analysis in progress */
		zv::Val resolver = containerGetByType(PT_LC("PHPStan\\Analyser\\NodeScopeResolver"));
		if (UNEXPECTED(resolver.isUndef())) return zv::Val();
		zend_object *resolverObject = requireObject(resolver, "processExprOnDemand");
		if (UNEXPECTED(resolverObject == NULL)) return zv::Val();
		zv::Val onDemand = onDemandStorage(storage);
		if (UNEXPECTED(onDemand.isUndef())) return zv::Val();
		zval onDemandNode;
		ZVAL_OBJ(&onDemandNode, node);
		zv::Val onDemandResult = pt_node_scope_resolver_process_expr_on_demand(resolver.raw(), &onDemandNode, scope.raw(), onDemand.raw());
		if (UNEXPECTED(onDemandResult.isUndef())) return zv::Val();
		zend_object *onDemandObject = requireObject(onDemandResult, "getTypeOnScope");
		if (UNEXPECTED(onDemandObject == NULL)) return zv::Val();
		return typeOnScope(onDemandObject, scope.raw());
	}

	/* private; null (no analysis in progress) or [Type, Type] */
	zv::Val getCurrentTypesOfSpecifiedExpr(zend_object *expr, zval *applyingScope)
	{
		zv::Val storage = currentStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		if (storage.isNull()) return zv::Val::null();

		zv::Val exprResult = storageFind(storage, expr);
		if (UNEXPECTED(exprResult.isUndef())) return zv::Val();
		bool narrowable;
		if (UNEXPECTED(!isNarrowableSpecifiedExpr(expr, narrowable))) return zv::Val();
		if (narrowable) {
			bool containsNullsafe = false;
			if (!exprResult.isNull()) {
				zend_object *resultObject = requireObject(exprResult, "containsNullsafe");
				if (UNEXPECTED(resultObject == NULL)) return zv::Val();
				if (UNEXPECTED(!pt_expression_result_contains_nullsafe(exprResult.raw(), containsNullsafe))) return zv::Val();
			}
			if (!containsNullsafe) {
				if (UNEXPECTED(!requireSlot(PT_MS_PROP_NATIVE_TYPES_PROMOTED, "nativeTypesPromoted"))) return zv::Val();
				zv::Val phpDoc = resolveScopeStateType(expr, slotBool(PT_MS_PROP_NATIVE_TYPES_PROMOTED));
				if (UNEXPECTED(phpDoc.isUndef())) return zv::Val();
				zv::Val native = resolveScopeStateType(expr, true);
				if (UNEXPECTED(native.isUndef())) return zv::Val();
				return typePair(std::move(phpDoc), std::move(native));
			}
		}

		if (!exprResult.isNull()) {
			zend_object *resultObject = requireObject(exprResult, "answersOnScope");
			if (UNEXPECTED(resultObject == NULL)) return zv::Val();
			zval *askingScopes[] = { applyingScope, thisZval() };
			for (zval *askingScope : askingScopes) {
				bool promoted, answers;
				if (UNEXPECTED(!pt_mutating_scope_native_types_promoted(Z_OBJ_P(askingScope), promoted))) return zv::Val();
				if (UNEXPECTED(!pt_expression_result_answers_on_scope(exprResult.raw(), askingScope, promoted, answers))) return zv::Val();
				if (answers && UNEXPECTED(!pt_expression_result_answers_on_scope(exprResult.raw(), askingScope, true, answers))) return zv::Val();
				if (!answers) continue;

				/* a type tracked for the whole expression on the asking scope wins
				 * over the stored result's own type */
				zv::Val phpDoc = typeOnScope(resultObject, askingScope);
				if (UNEXPECTED(phpDoc.isUndef())) return zv::Val();
				zv::Val native = pt_expression_result_get_type_on_scope(exprResult.raw(), askingScope, true);
				if (UNEXPECTED(native.isUndef())) return zv::Val();
				return typePair(std::move(phpDoc), std::move(native));
			}
		}

		/* a call subject (or a synthetic plain-chain variant) is priced
		 * on demand: one walk answers both flavours */
		zv::Val scope = thisToWalkScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		if (UNEXPECTED(requireObject(scope, "toWalkScope") == NULL)) return zv::Val();
		zv::Val duplicated = onDemandStorage(storage);
		if (UNEXPECTED(duplicated.isUndef())) return zv::Val();
		zv::Val result = processExprOnDemand(expr, scope.raw(), std::move(duplicated));
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		zend_object *resultObject = requireObject(result, "getTypeOnScope");
		if (UNEXPECTED(resultObject == NULL)) return zv::Val();
		zv::Val phpDoc = typeOnScope(resultObject, scope.raw());
		if (UNEXPECTED(phpDoc.isUndef())) return zv::Val();
		zv::Val native = pt_expression_result_get_type_on_scope(result.raw(), scope.raw(), true);
		if (UNEXPECTED(native.isUndef())) return zv::Val();
		return typePair(std::move(phpDoc), std::move(native));
	}

	static zv::Val typePair(zv::Val phpDoc, zv::Val native)
	{
		zv::Arr pair = zv::Arr::create(2);
		pair.push(std::move(phpDoc));
		pair.push(std::move(native));
		return zv::Val(std::move(pair));
	}

	/* a variable read, property/offset fetch, or an argument-less instance
	 * call — the shapes whose scope-view type derives from tracked state */
	static bool isNarrowableSpecifiedExpr(zend_object *expr, bool &out)
	{
		if (UNEXPECTED(!isVariableWithStringName(expr, out))) return false;
		if (out) return true;
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		static const int fetchClasses[] = { PT_CLASS_PROPERTY_FETCH, PT_CLASS_ARRAY_DIM_FETCH, PT_CLASS_STATIC_PROPERTY_FETCH };
		for (int classIdx : fetchClasses) {
			if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), classIdx, out))) return false;
			if (out) return true;
		}
		bool isMethodCall;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_METHOD_CALL, isMethodCall))) return false;
		if (!isMethodCall) {
			out = false;
			return true;
		}
		bool nameIsIdentifier;
		if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, nameIsIdentifier))) return false;
		if (!nameIsIdentifier) {
			out = false;
			return true;
		}
		return isArgumentLessPlainCall(expr, out);
	}

	/** @internal */
	zv::Val specifyTypesOfNewWorldHandlerNode(zend_object *node, zval *context)
	{
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		zv::Val result = thisObtainResultForNode(&nodeZv);
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		zend_object *resultObject = requireObject(result, "getSpecifiedTypesForScope");
		if (UNEXPECTED(resultObject == NULL)) return zv::Val();
		zv::Val scope = thisToWalkScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zv::Args args{scope.raw(), context};
		return pt_type_call(resultObject, PT_LC("getspecifiedtypesforscope"), 2, args);
	}

	zv::Val obtainResultForNode(zend_object *node)
	{
		zv::Val storage = currentStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		if (!storage.isNull()) {
			zv::Val result = storageFind(storage, node);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			if (!result.isNull()) return result;
		}

		bool fires;
		if (UNEXPECTED(!guardFires(node, fires))) return zv::Val();
		if (UNEXPECTED(fires)) {
			throwUnprocessedNode(node, "obtainResultForNode() asked about non-synthetic %s on line %d before it was processed by processExprNode() - it should consume the node's ExpressionResult instead.");
			return zv::Val();
		}

		zv::Val scope = thisToWalkScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();

		/* a synthetic node, or no analysis in progress */
		zv::Val resolver = containerGetByType(PT_LC("PHPStan\\Analyser\\NodeScopeResolver"));
		if (UNEXPECTED(resolver.isUndef())) return zv::Val();
		zend_object *resolverObject = requireObject(resolver, "processExprOnDemand");
		if (UNEXPECTED(resolverObject == NULL)) return zv::Val();
		zv::Val onDemand = onDemandStorage(storage);
		if (UNEXPECTED(onDemand.isUndef())) return zv::Val();
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		return pt_node_scope_resolver_process_expr_on_demand(resolver.raw(), &nodeZv, scope.raw(), onDemand.raw());
	}

	/* false = pending exception */
	[[nodiscard]] bool pushExpressionResultStorage(zval *storage)
	{
		zv::Ref stack = service(PT_MSS_EXPRESSION_RESULT_STORAGE_STACK);
		if (UNEXPECTED(!stack.isObject())) {
			(void) uninitializedProperty("expressionResultStorageStack");
			return false;
		}
		return pt_expression_result_storage_stack_push(stack.raw(), storage);
	}

	bool popExpressionResultStorage()
	{
		zv::Ref stack = service(PT_MSS_EXPRESSION_RESULT_STORAGE_STACK);
		if (UNEXPECTED(!stack.isObject())) {
			(void) uninitializedProperty("expressionResultStorageStack");
			return false;
		}
		return pt_expression_result_storage_stack_pop(stack.raw());
	}

	/* protected: the settled stored result of the current storage -
	 * NodeCallbackScope's no-switch fast path */
	zv::Val findSettledStoredResult(zend_object *node)
	{
		zv::Val storage = currentStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		if (storage.isNull()) return zv::Val::null();
		return storageFind(storage, node);
	}

	zv::Val getCurrentExpressionResultStorage() { return currentStorage(); }

	/* $frame: IS_NULL or the frame */
	zv::Val withTemplateArgumentFrame(zval *frame)
	{
		zv::Val scope = thisWithoutMemoizedTypes();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(scope.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Attempt to assign property \"templateArgumentFrame\" on %s", zend_zval_value_name(scope.raw()));
			return zv::Val();
		}
		/* $scope->templateArgumentFrame = $frame — the engine write path
		 * from the scope's own class (the property is protected) */
		zend_object *scopeObject = Z_OBJ_P(scope.raw());
		zend_update_property(scopeObject->ce, scopeObject, PT_LC("templateArgumentFrame"), frame);
		if (UNEXPECTED(EG(exception))) return zv::Val();
		return scope;
	}

	/* Mirrors getCurrentTemplateArgumentFrame(): null for a frame that does
	 * not resolve template arguments */
	zv::Val getCurrentTemplateArgumentFrame() const
	{
		zv::Val frame = copyOfSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME);
		if (frame.isUndef() || frame.isNull()) return frame;
		bool resolves;
		if (UNEXPECTED(!pt_template_argument_frame_resolves_template_arguments(frame.raw(), resolves))) return zv::Val();
		return resolves ? std::move(frame) : zv::Val::null();
	}

	/* Mirrors getCurrentBodyFrame() */
	zv::Val getCurrentBodyFrame() const { return copyOfSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME); }

	zv::Val getTemplateArgumentConstraints() const { return copyOfSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS); }

	/* $constraints: IS_NULL or the constraints */
	zv::Val withTemplateArgumentConstraints(zval *constraints)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) return zv::Val();
		zv::Ref current = slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS);
		bool same = Z_TYPE_P(constraints) == IS_NULL
			? current.isNull()
			: (current.isObject() && current.asObject() == Z_OBJ_P(constraints));
		if (same) return self_();
		/* $scope = clone $this */
		zend_object *clone = self->handlers->clone_obj(self);
		if (UNEXPECTED(EG(exception))) {
			if (clone != NULL) {
				OBJ_RELEASE(clone);
			}
			return zv::Val();
		}
		MutatingScope scope(clone);
		scope.writeSlot(PT_MS_PROP_NODE_CALLBACK_SCOPE, zv::Val::null());
		scope.writeSlot(PT_MS_PROP_SCOPE_OUT_OF_FIRST_LEVEL_STATEMENT, zv::Val::null());
		scope.writeSlot(PT_MS_PROP_SCOPE_WITH_PROMOTED_NATIVE_TYPES, zv::Val::null());
		scope.writeSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, zv::Val::copyOf(zv::Ref(constraints)));
		zval cloneZv;
		ZVAL_OBJ(&cloneZv, clone);
		return zv::Val::adopt(cloneZv);
	}

	/* Inference facts join independently of variable-state convergence and branch termination. */
	zv::Val addTemplateArgumentConstraints(zval *constraints)
	{
		if (Z_TYPE_P(constraints) == IS_NULL) return self_();
		bool isEmpty;
		if (UNEXPECTED(!pt_template_argument_constraints_is_empty(constraints, isEmpty))) return zv::Val();
		if (isEmpty) return self_();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) return zv::Val();
		zv::Ref current = slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS);
		zv::Val merged;
		if (current.isNull()) {
			merged = zv::Val::copyOf(zv::Ref(constraints));
		} else {
			if (UNEXPECTED(!current.isObject())) {
				zend_throw_error(NULL, "Call to a member function merge() on %s", zend_zval_value_name(current.raw()));
				return zv::Val();
			}
			merged = pt_template_argument_constraints_merge(current.raw(), constraints);
			if (UNEXPECTED(merged.isUndef())) return zv::Val();
		}
		return thisWithTemplateArgumentConstraints(merged.raw());
	}

	/* A copy of this scope without its memoized type answers. */
	zv::Val withoutMemoizedTypes()
	{
		static const struct { uint32_t slot; const char *name; } tables[] = {
			{ PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes" },
			{ PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes" },
			{ PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions" },
			{ PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions" },
			{ PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions" },
			{ PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack" },
			{ PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, "inFirstLevelStatement" },
			{ PT_MS_PROP_AFTER_EXTRACT_CALL, "afterExtractCall" },
		};
		zval args[8];
		for (uint32_t i = 0; i < 8; i++) {
			if (UNEXPECTED(!requireSlot(tables[i].slot, tables[i].name))) return zv::Val();
			ZVAL_COPY_VALUE(&args[i], slot(tables[i].slot).raw());
		}
		return thisDuplicateWith(args);
	}

	/* The variables spelled by the tracked expressions whose state differs
	 * between this scope and $other; null when a differing entry has no
	 * variable root. $other is an instance of this class (a subclass
	 * included) — its slots are read directly. */
	zv::Val getDifferingVariableRoots(zend_object *otherObject)
	{
		MutatingScope other(otherObject);
		zv::Arr roots = zv::Arr::create(0);
		static const struct { uint32_t slot; const char *name; } tables[] = {
			{ PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes" },
			{ PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes" },
		};
		for (const auto &table : tables) {
			if (UNEXPECTED(!requireSlot(table.slot, table.name) || !other.requireSlot(table.slot, table.name))) return zv::Val();
			HashTable *ours = Z_ARRVAL_P(slot(table.slot).raw());
			HashTable *theirs = Z_ARRVAL_P(other.slot(table.slot).raw());
			for (auto entry : zv::TableRef(ours)) {
				zval *theirHolder = findByEntryKey(theirs, entry);
				if (theirHolder != NULL && Z_TYPE_P(theirHolder) != IS_NULL) {
					bool equal = sameObject(entry.value(), zv::Ref(theirHolder));
					if (!equal && UNEXPECTED(!holderEquals(entry.value(), zv::Ref(theirHolder), equal))) return zv::Val();
					if (equal) continue;
				}
				bool noRoot;
				if (UNEXPECTED(!addVariableRoot(roots, entry, noRoot))) return zv::Val();
				if (noRoot) return zv::Val::null();
			}
			for (auto entry : zv::TableRef(theirs)) {
				if (issetByEntryKey(ours, entry)) continue;
				bool noRoot;
				if (UNEXPECTED(!addVariableRoot(roots, entry, noRoot))) return zv::Val();
				if (noRoot) return zv::Val::null();
			}
		}

		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions") || !other.requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) {
			return zv::Val();
		}
		HashTable *ourConditionals = Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
		HashTable *theirConditionals = Z_ARRVAL_P(other.slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
		for (auto entry : zv::TableRef(ourConditionals)) {
			zval *theirHolders = findByEntryKey(theirConditionals, entry);
			if (theirHolders != NULL && Z_TYPE_P(theirHolders) != IS_NULL && areSameConditionalHolders(theirHolders, entry.value().raw())) continue;
			zend_string *key = entryKeyString(entry, "getVariablesOfExpressionKey", "key");
			if (UNEXPECTED(key == NULL)) return zv::Val();
			if (!addVariablesOfExpressionKey(roots, key)) return zv::Val::null();
		}
		for (auto entry : zv::TableRef(theirConditionals)) {
			if (issetByEntryKey(ourConditionals, entry)) continue;
			zend_string *key = entryKeyString(entry, "getVariablesOfExpressionKey", "key");
			if (UNEXPECTED(key == NULL)) return zv::Val();
			if (!addVariablesOfExpressionKey(roots, key)) return zv::Val::null();
		}

		/* a statement narrowing one of the expressions that hold the same value
		 * narrows the others too, so it differs in effect even when it mentions
		 * only one whose own state is the same */
		{
			zv::Arr ourSharedValues, theirSharedValues;
			if (UNEXPECTED(!describeSharedValues(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), ourSharedValues))) return zv::Val();
			if (UNEXPECTED(!describeSharedValues(Z_ARRVAL_P(other.slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), theirSharedValues))) return zv::Val();
			for (auto entry : ourSharedValues.arrRef()) {
				if (!addSharedValueRoots(roots, entry, zend_hash_find(theirSharedValues.table(), entry.stringKey()))) return zv::Val::null();
			}
			for (auto entry : theirSharedValues.arrRef()) {
				if (zend_hash_find(ourSharedValues.table(), entry.stringKey()) != NULL) continue;
				if (!addSharedValueRoots(roots, entry, NULL)) return zv::Val::null();
			}
		}

		/* array_keys($roots) */
		zv::Arr keys = zv::Arr::create(roots.arrRef().size());
		for (auto entry : roots.arrRef()) {
			keys.push(zv::Val::string(entry.stringKey()));
		}
		return zv::Val(std::move(keys));
	}

	/* (twin getRootVariableOfSharingKey()): the length of the variable name
	 * after the `$` of a key with a value ID, 0 for a static property */
	static size_t sharingKeyRootLength(const char *key, size_t length)
	{
		if (length == 0 || key[0] != '$') return 0;
		const char *end = zend_memnstr(key, "->", 2, key + length);
		return (end == NULL ? length : (size_t) (end - key)) - 1;
	}

	/* getDifferingVariableRoots()' step for one expression that shares its
	 * value in either scope; false when it has no variable root */
	[[nodiscard]] static bool addSharedValueRoots(zv::Arr &roots, const zv::ArrayEntry &entry, zval *theirDescription)
	{
		zend_string *key = entry.stringKey();
		zend_string *description = entry.value().asString();
		if (theirDescription != NULL && zend_string_equals(description, Z_STR_P(theirDescription))) {
			/* foreach (explode(' ', $description) as $sharingKey) */
			bool differs = false;
			const char *start = ZSTR_VAL(description);
			const char *end = start + ZSTR_LEN(description);
			while (start < end) {
				const char *separator = (const char *) memchr(start, ' ', end - start);
				if (separator == NULL) separator = end;
				size_t rootLength = sharingKeyRootLength(start, separator - start);
				if (rootLength > 0 && zend_symtable_str_find(roots.table(), start + 1, rootLength) != NULL) {
					differs = true;
					break;
				}
				start = separator + 1;
			}
			if (!differs) return true;
		}
		size_t rootLength = sharingKeyRootLength(ZSTR_VAL(key), ZSTR_LEN(key));
		if (rootLength == 0) return false;
		zv::Str root = zv::Str::adopt(zend_string_init(ZSTR_VAL(key) + 1, rootLength, 0));
		roots.set(root.get(), zv::Val::boolean(true));
		return true;
	}

	/* The variables spelled by the guards of the conditional expressions
	 * only one of this scope and $other has; null when such a guard has no
	 * variable root. */
	zv::Val getDifferingConditionalGuardRoots(zend_object *otherObject)
	{
		MutatingScope other(otherObject);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions") || !other.requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) {
			return zv::Val();
		}
		zv::Arr roots = zv::Arr::create(0);
		zv::Arr seenGuardKeys = zv::Arr::create(0);
		HashTable *ourConditionals = Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
		HashTable *theirConditionals = Z_ARRVAL_P(other.slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
		const struct { HashTable *ours; HashTable *theirs; } conditionalTables[] = {
			{ ourConditionals, theirConditionals },
			{ theirConditionals, ourConditionals },
		};
		for (const auto &table : conditionalTables) {
			for (auto entry : zv::TableRef(table.ours)) {
				zval *theirSlot = findByEntryKey(table.theirs, entry);
				HashTable *theirHolders = NULL;
				if (theirSlot != NULL) {
					ZVAL_DEREF(theirSlot);
					if (Z_TYPE_P(theirSlot) == IS_ARRAY) theirHolders = Z_ARRVAL_P(theirSlot);
				}
				zv::Ref holders = entry.value().deref();
				if (UNEXPECTED(!holders.isArray())) {
					zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
					return zv::Val();
				}
				/* $theirHolders === $holders, [] when missing */
				if (theirHolders != NULL ? zend_is_identical(theirSlot, holders.raw()) : zend_hash_num_elements(holders.asArrayTable()) == 0) continue;
				/* array_diff_key($holders, $theirHolders) */
				for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
					if (theirHolders != NULL && pt_ht_find(theirHolders, holderEntry.stringKeyOrNull(), holderEntry.indexKey()) != NULL) continue;
					zv::Val conditions = conditionalConditions(holderEntry.value().deref());
					if (UNEXPECTED(conditions.isUndef())) return zv::Val();
					if (UNEXPECTED(Z_TYPE_P(conditions.raw()) != IS_ARRAY)) {
						zend_throw_error(NULL, "phpstan_turbo: a ConditionalExpressionHolder has no conditions");
						return zv::Val();
					}
					for (auto guardEntry : zv::ArrRef(conditions.raw())) {
						zend_string *guardKey = entryKeyString(guardEntry, "getVariablesOfExpressionKey", "key");
						if (UNEXPECTED(guardKey == NULL)) return zv::Val();
						if (zend_symtable_find(seenGuardKeys.table(), guardKey) != NULL) continue;
						zval trueZv;
						ZVAL_TRUE(&trueZv);
						zend_symtable_update(seenGuardKeys.table(), guardKey, &trueZv);
						if (!addVariablesOfExpressionKey(roots, guardKey)) return zv::Val::null();
					}
				}
			}
		}

		/* array_keys($roots) */
		zv::Arr keys = zv::Arr::create(roots.arrRef().size());
		for (auto entry : roots.arrRef()) {
			keys.push(zv::Val::string(entry.stringKey()));
		}
		return zv::Val(std::move(keys));
	}

	/* $variables = self::getVariablesOfExpressionKey($key); `noRoot` when
	 * it is null (the caller returns null), else $roots[$variable] = true
	 * for each; false = pending exception */
	[[nodiscard]] static bool addVariableRoot(zv::Arr &roots, const zv::ArrayEntry &entry, bool &noRoot)
	{
		zend_string *key = entryKeyString(entry, "getVariablesOfExpressionKey", "key");
		if (UNEXPECTED(key == NULL)) return false;
		noRoot = !addVariablesOfExpressionKey(roots, key);
		return true;
	}

	static bool isVariableNameStart(unsigned char c)
	{
		return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || c == '_' || c >= 0x80;
	}

	/* private static getVariablesOfExpressionKey(): false when the key is not
	 * rooted in a variable (preg_match('/^\$[a-zA-Z_\x80-\xff]/') fails), else
	 * $roots[$variable] = true for each preg_match_all(
	 * '/\$([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)/') match */
	static bool addVariablesOfExpressionKey(zv::Arr &roots, zend_string *key)
	{
		const unsigned char *s = (const unsigned char *) ZSTR_VAL(key);
		size_t n = ZSTR_LEN(key);
		if (n < 2 || s[0] != '$' || !isVariableNameStart(s[1])) return false;
		size_t i = 0;
		while (i + 1 < n) {
			if (s[i] != '$' || !isVariableNameStart(s[i + 1])) {
				i++;
				continue;
			}
			size_t end = i + 2;
			while (end < n) {
				unsigned char c = s[end];
				if (isVariableNameStart(c) || (c >= '0' && c <= '9')) {
					end++;
				} else {
					break;
				}
			}
			zend_string *name = zend_string_init((const char *) s + i + 1, end - i - 1, 0);
			roots.set(name, zv::Val::boolean(true));
			zend_string_release(name);
			i = end;
		}
		return true;
	}

	/* (twin areSameConditionalHolders()) — every walk of a statement creates
	 * its holders anew, so equal ones are recognized by their keys */
	static bool areSameConditionalHolders(zval *holders, zval *otherHolders)
	{
		ZVAL_DEREF(holders);
		ZVAL_DEREF(otherHolders);
		if (zend_is_identical(holders, otherHolders)) return true;
		if (Z_TYPE_P(holders) != IS_ARRAY || Z_TYPE_P(otherHolders) != IS_ARRAY) return false;
		if (zend_hash_num_elements(Z_ARRVAL_P(holders)) != zend_hash_num_elements(Z_ARRVAL_P(otherHolders))) return false;
		for (auto holder : zv::TableRef(Z_ARRVAL_P(holders))) {
			if (findByEntryKey(Z_ARRVAL_P(otherHolders), holder) == NULL) return false;
		}
		return true;
	}

	/* withRecordedStatementDelta()'s step for one conditional expression
	 * key; a missing or null holder list (NULL here) is the twin's `?? []` */
	static void applyRecordedConditionalDelta(zv::Arr &conditionalExpressions, const zv::ArrayEntry &key, zval *entryHolders, zval *exitHolders)
	{
		zval empty;
		ZVAL_EMPTY_ARRAY(&empty);
		if (entryHolders == NULL || Z_TYPE_P(entryHolders) == IS_NULL) entryHolders = &empty;
		if (exitHolders == NULL || Z_TYPE_P(exitHolders) == IS_NULL) exitHolders = &empty;
		if (zend_is_identical(entryHolders, exitHolders)) return;

		zval *currentHolders = findByEntryKey(conditionalExpressions.table(), key);
		if (currentHolders == NULL || Z_TYPE_P(currentHolders) == IS_NULL) currentHolders = &empty;
		zval kept;
		if (!areSameConditionalHolders(currentHolders, entryHolders)) {
			/* array_intersect_key($currentHolders, $entryHolders, $exitHolders) */
			zv::Arr intersected = zv::Arr::create(0);
			for (auto holder : zv::TableRef(Z_ARRVAL_P(currentHolders))) {
				if (findByEntryKey(Z_ARRVAL_P(entryHolders), holder) == NULL || findByEntryKey(Z_ARRVAL_P(exitHolders), holder) == NULL) continue;
				zval copy;
				ZVAL_COPY(&copy, holder.value().raw());
				updateByEntryKey(intersected.table(), holder, &copy);
			}
			kept = intersected.take();
		} else {
			ZVAL_COPY(&kept, exitHolders);
		}

		conditionalExpressions.separate();
		if (zend_hash_num_elements(Z_ARRVAL(kept)) == 0) {
			zval_ptr_dtor(&kept);
			deleteByEntryKey(conditionalExpressions.table(), key);
			return;
		}
		updateByEntryKey(conditionalExpressions.table(), key, &kept);
	}

	/* This scope after a statement whose recorded walk stands. */
	zv::Val withRecordedStatementDelta(zend_object *recordedEntryObject, zend_object *recordedExitObject)
	{
		MutatingScope recordedEntry(recordedEntryObject);
		MutatingScope recordedExit(recordedExitObject);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions")
			|| !recordedExit.requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions")
			|| !recordedEntry.requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) {
			return zv::Val();
		}
		zv::Arr conditionalExpressions = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()));
		HashTable *entryConditionals = Z_ARRVAL_P(recordedEntry.slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
		HashTable *exitConditionals = Z_ARRVAL_P(recordedExit.slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
		/* the twin's `$recordedExit + $recordedEntry` key walk: the exit's
		 * keys, then the keys only the entry has */
		for (auto entry : zv::TableRef(exitConditionals)) {
			applyRecordedConditionalDelta(conditionalExpressions, entry, findByEntryKey(entryConditionals, entry), entry.value().raw());
		}
		for (auto entry : zv::TableRef(entryConditionals)) {
			if (findByEntryKey(exitConditionals, entry) != NULL) continue;
			applyRecordedConditionalDelta(conditionalExpressions, entry, entry.value().raw(), NULL);
		}

		static const struct { uint32_t slot; const char *name; } holderTables[] = {
			{ PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes" },
			{ PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes" },
		};
		zv::Val deltas[2];
		std::unordered_map<zend_long, zend_long> valueIds;
		for (uint32_t i = 0; i < 2; i++) {
			if (UNEXPECTED(!requireSlot(holderTables[i].slot, holderTables[i].name)
				|| !recordedEntry.requireSlot(holderTables[i].slot, holderTables[i].name)
				|| !recordedExit.requireSlot(holderTables[i].slot, holderTables[i].name))) {
				return zv::Val();
			}
			deltas[i] = applyRecordedHolderDelta(slot(holderTables[i].slot), recordedEntry.slot(holderTables[i].slot), recordedExit.slot(holderTables[i].slot), valueIds);
			if (UNEXPECTED(deltas[i].isUndef())) return zv::Val();
		}
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, "inFirstLevelStatement") || !recordedExit.requireSlot(PT_MS_PROP_AFTER_EXTRACT_CALL, "afterExtractCall"))) {
			return zv::Val();
		}

		zval args[8];
		ZVAL_COPY_VALUE(&args[0], deltas[0].raw());
		ZVAL_COPY_VALUE(&args[1], deltas[1].raw());
		ZVAL_COPY_VALUE(&args[2], conditionalExpressions.raw());
		ZVAL_EMPTY_ARRAY(&args[3]);
		ZVAL_EMPTY_ARRAY(&args[4]);
		ZVAL_EMPTY_ARRAY(&args[5]);
		ZVAL_BOOL(&args[6], slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		ZVAL_BOOL(&args[7], recordedExit.slotBool(PT_MS_PROP_AFTER_EXTRACT_CALL));
		return thisDuplicateWith(args);
	}

	/* private static; the twin's by-value $current parameter: a copy of
	 * the table, written on first change. valueIds: the ID in the current
	 * scope of each value the recorded entry has an ID for */
	static zv::Val applyRecordedHolderDelta(zv::Ref current, zv::Ref recordedEntry, zv::Ref recordedExit, std::unordered_map<zend_long, zend_long> &valueIds)
	{
		zv::Arr result = zv::Arr::copyOfTable(Z_ARRVAL_P(current.raw()));
		HashTable *entryTable = Z_ARRVAL_P(recordedEntry.raw());
		HashTable *exitTable = Z_ARRVAL_P(recordedExit.raw());
		HashTable *currentTable = Z_ARRVAL_P(current.raw());
		bool changedValueIds = false;
		for (auto entry : zv::TableRef(exitTable)) {
			zval *entryHolder = findByEntryKey(entryTable, entry);
			bool changesOnlyValueId = false;
			if (entryHolder != NULL && Z_TYPE_P(entryHolder) != IS_NULL) {
				bool equal = sameObject(zv::Ref(entryHolder), entry.value());
				if (!equal && UNEXPECTED(!holderEqualsWithValue(zv::Ref(entryHolder), entry.value(), equal))) return zv::Val();
				if (equal) continue;
				if (UNEXPECTED(!holderEquals(zv::Ref(entryHolder), entry.value(), changesOnlyValueId))) return zv::Val();
			}
			zend_long valueId;
			if (UNEXPECTED(!holderValueId(entry.value(), valueId))) return zv::Val();
			/* the statement can give another ID to a variable it does not
			 * mention, whose type can differ here */
			zval *currentHolder = changesOnlyValueId ? findByEntryKey(currentTable, entry) : NULL;
			zval changed;
			if (currentHolder != NULL && Z_TYPE_P(currentHolder) != IS_NULL) {
				zv::Val holder = holderWithValueId(zv::Ref(currentHolder), valueId);
				if (UNEXPECTED(holder.isUndef())) return zv::Val();
				changed = holder.take();
			} else {
				ZVAL_COPY(&changed, entry.value().raw());
			}
			result.separate();
			updateByEntryKey(result.table(), entry, &changed);
			if (valueId > 0) changedValueIds = true;
		}
		for (auto entry : zv::TableRef(entryTable)) {
			if (issetByEntryKey(exitTable, entry)) continue;
			result.separate();
			deleteByEntryKey(result.table(), entry);
		}
		if (!changedValueIds) return zv::Val(std::move(result));

		/* the recorded walk knew the values the statement reads under its own IDs */
		for (auto entry : zv::TableRef(entryTable)) {
			zend_long recordedValueId;
			if (UNEXPECTED(!holderValueId(entry.value(), recordedValueId))) return zv::Val();
			if (recordedValueId <= 0) continue;
			zval *currentHolder = findByEntryKey(currentTable, entry);
			if (currentHolder == NULL) continue;
			auto known = valueIds.find(recordedValueId);
			if (known == valueIds.end()) {
				zend_long currentValueId;
				if (UNEXPECTED(!holderValueId(zv::Ref(currentHolder), currentValueId))) return zv::Val();
				known = valueIds.emplace(recordedValueId, currentValueId != 0 ? currentValueId : pt_holder_create_value_id()).first;
			}
			zval *resultHolder = findByEntryKey(result.table(), entry);
			if (resultHolder == NULL || !sameObject(zv::Ref(resultHolder), zv::Ref(currentHolder))) continue;
			zv::Val holder = holderWithValueId(zv::Ref(currentHolder), known->second);
			if (UNEXPECTED(holder.isUndef())) return zv::Val();
			result.separate();
			zval taken = holder.take();
			updateByEntryKey(result.table(), entry, &taken);
		}
		for (auto entry : zv::TableRef(exitTable)) {
			zend_long valueId;
			if (UNEXPECTED(!holderValueId(entry.value(), valueId))) return zv::Val();
			if (valueId <= 0) continue;
			/* only the holders the first loop replaced */
			zval *entryHolder = findByEntryKey(entryTable, entry);
			if (entryHolder != NULL && Z_TYPE_P(entryHolder) != IS_NULL) {
				bool equal = sameObject(zv::Ref(entryHolder), entry.value());
				if (!equal && UNEXPECTED(!holderEqualsWithValue(zv::Ref(entryHolder), entry.value(), equal))) return zv::Val();
				if (equal) continue;
			}
			auto known = valueIds.find(valueId);
			if (known == valueIds.end()) continue;
			zval *resultHolder = findByEntryKey(result.table(), entry);
			if (UNEXPECTED(resultHolder == NULL)) continue;
			zv::Val holder = holderWithValueId(zv::Ref(resultHolder), known->second);
			if (UNEXPECTED(holder.isUndef())) return zv::Val();
			result.separate();
			zval taken = holder.take();
			updateByEntryKey(result.table(), entry, &taken);
		}
		return zv::Val(std::move(result));
	}

	/** @api */
	zv::Val getNativeType(zval *expr)
	{
		zv::Val promoted = promoteNativeTypes();
		if (UNEXPECTED(promoted.isUndef())) return zv::Val();
		zend_object *promotedObject = requireObject(promoted, "getType");
		if (UNEXPECTED(promotedObject == NULL)) return zv::Val();
		return MutatingScope(promotedObject).thisGetType(expr);
	}

	zv::Val getKeepVoidType(zend_object *node)
	{
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		/* !Match_ && !Yield_ && !YieldFrom && ((!FuncCall && !MethodCall &&
		 * !NullsafeMethodCall && !StaticCall) || isPartialFunctionApplication()) */
		bool plain = true;
		static const int valueClasses[] = { PT_CLASS_MATCH, PT_CLASS_YIELD, PT_CLASS_YIELD_FROM };
		for (int classIdx : valueClasses) {
			bool is;
			if (UNEXPECTED(!isInstance(zv::Ref(&nodeZv), classIdx, is))) return zv::Val();
			if (is) {
				plain = false;
				break;
			}
		}
		if (plain) {
			static const int callClasses[] = { PT_CLASS_FUNC_CALL, PT_CLASS_METHOD_CALL, PT_CLASS_NULLSAFE_METHOD_CALL, PT_CLASS_STATIC_CALL };
			bool isCall = false;
			for (int classIdx : callClasses) {
				if (UNEXPECTED(!isInstance(zv::Ref(&nodeZv), classIdx, isCall))) return zv::Val();
				if (isCall) break;
			}
			if (isCall) {
				if (UNEXPECTED(!pt_call_like_is_partial_function_application(node, plain))) return zv::Val();
			}
		}
		if (plain) return getScopeStateType(node);

		zv::Val originalType = getScopeStateType(node);
		if (UNEXPECTED(originalType.isUndef())) return zv::Val();
		bool containsNull;
		if (UNEXPECTED(!pt_type_combinator_contains_null(originalType.raw(), containsNull))) return zv::Val();
		if (!containsNull) return originalType;

		/* the null may be a projected void: read the call's/match's raw
		 * (void-kept) own type */
		zv::Val storage = currentStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		zv::Val result = zv::Val::null();
		if (!storage.isNull()) {
			result = storageFind(storage, node);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
		}
		if (result.isNull()) {
			zv::Val resolver = containerGetByType(PT_LC("PHPStan\\Analyser\\NodeScopeResolver"));
			if (UNEXPECTED(resolver.isUndef())) return zv::Val();
			zend_object *resolverObject = requireObject(resolver, "processExprOnDemand");
			if (UNEXPECTED(resolverObject == NULL)) return zv::Val();
			zv::Val scope = thisToWalkScope();
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			zv::Val onDemand = onDemandStorage(storage);
			if (UNEXPECTED(onDemand.isUndef())) return zv::Val();
			zval nodeZv;
			ZVAL_OBJ(&nodeZv, node);
			result = pt_node_scope_resolver_process_expr_on_demand(resolver.raw(), &nodeZv, scope.raw(), onDemand.raw());
			if (UNEXPECTED(result.isUndef())) return zv::Val();
		}
		zend_object *resultObject = requireObject(result, "getKeepVoidType");
		if (UNEXPECTED(resultObject == NULL)) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_NATIVE_TYPES_PROMOTED, "nativeTypesPromoted"))) return zv::Val();
		zval promoted;
		ZVAL_BOOL(&promoted, slotBool(PT_MS_PROP_NATIVE_TYPES_PROMOTED));
		return pt_type_call(resultObject, PT_LC("getkeepvoidtype"), 1, &promoted);
	}

	zv::Val doNotTreatPhpDocTypesAsCertain() { return promoteNativeTypes(); }

	/* private */
	zv::Val promoteNativeTypes()
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_NATIVE_TYPES_PROMOTED, "nativeTypesPromoted"))) return zv::Val();
		if (slotBool(PT_MS_PROP_NATIVE_TYPES_PROMOTED)) return self_();

		zv::Ref memo = slot(PT_MS_PROP_SCOPE_WITH_PROMOTED_NATIVE_TYPES);
		if (!memo.isNull()) return zv::Val::copyOf(memo);

		/* create($this->context, $this->declareStrictTypes, $this->function,
		 * $this->namespace, $this->nativeExpressionTypes, [], [], ...,
		 * nativeTypesPromoted: true) — the slots, not the dispatched getters */
		CreateArgs a;
		static const struct { uint32_t slot; uint32_t arg; const char *name; } fromSlots[] = {
			{ PT_MS_PROP_CONTEXT, CreateArgs::CONTEXT, "context" },
			{ PT_MS_PROP_DECLARE_STRICT_TYPES, CreateArgs::DECLARE_STRICT_TYPES, "declareStrictTypes" },
			{ PT_MS_PROP_FUNCTION, CreateArgs::FUNCTION, "function" },
			{ PT_MS_PROP_NAMESPACE, CreateArgs::NAMESPACE_, "namespace" },
			{ PT_MS_PROP_NATIVE_EXPRESSION_TYPES, CreateArgs::EXPRESSION_TYPES, "nativeExpressionTypes" },
			{ PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses" },
			{ PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION, CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, "anonymousFunctionReflection" },
			{ PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, CreateArgs::IN_FIRST_LEVEL_STATEMENT, "inFirstLevelStatement" },
			{ PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions" },
			{ PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions" },
			{ PT_MS_PROP_IN_FUNCTION_CALLS_STACK, CreateArgs::IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack" },
			{ PT_MS_PROP_AFTER_EXTRACT_CALL, CreateArgs::AFTER_EXTRACT_CALL, "afterExtractCall" },
			{ PT_MS_PROP_PARENT_SCOPE, CreateArgs::PARENT_SCOPE, "parentScope" },
			{ PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME, CreateArgs::TEMPLATE_ARGUMENT_FRAME, "templateArgumentFrame" },
			{ PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints" },
		};
		for (const auto &entry : fromSlots) {
			if (UNEXPECTED(!requireSlot(entry.slot, entry.name))) return zv::Val();
			a.set(entry.arg, slot(entry.slot));
		}
		a.setEmptyArray(CreateArgs::NATIVE_EXPRESSION_TYPES);
		a.setEmptyArray(CreateArgs::CONDITIONAL_EXPRESSIONS);
		a.setBool(CreateArgs::NATIVE_TYPES_PROMOTED, true);
		zv::Val created = scopeFactoryCreate(a);
		if (UNEXPECTED(created.isUndef())) return zv::Val();
		writeSlot(PT_MS_PROP_SCOPE_WITH_PROMOTED_NATIVE_TYPES, zv::Val::copyOf(created.ref()));
		return created;
	}

	/** @api */
	zv::Val resolveName(zend_object *name)
	{
		/* (string) $name */
		zval nameZv;
		ZVAL_OBJ(&nameZv, name);
		zv::Str originalClass = zv::Str::adopt(pt_name_node_cast_string(&nameZv));
		if (UNEXPECTED(originalClass.isNull())) return zv::Val();
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
		if (inClass) {
			zv::Str lowerClass = zv::Str::adopt(zend_string_tolower(originalClass.get()));
			if (zend_string_equals_literal(lowerClass.get(), "self") || zend_string_equals_literal(lowerClass.get(), "static")) {
				if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) return zv::Val();
				HashTable *bindScopeClasses = Z_ARRVAL_P(slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES).raw());
				if (zend_hash_num_elements(bindScopeClasses) != 0 && !isSingleStringList(bindScopeClasses, PT_LC("static"))) {
					zend_string *first = firstBindScopeClass(bindScopeClasses, "resolveName");
					if (UNEXPECTED(first == NULL)) return zv::Val();
					return zv::Val::string(first);
				}
				zv::Val classReflection = thisGetClassReflection();
				if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
				zend_object *reflection = requireObject(classReflection, "getName");
				if (UNEXPECTED(reflection == NULL)) return zv::Val();
				return pt_class_reflection_get_name(reflection);
			} else if (zend_string_equals_literal(lowerClass.get(), "parent")) {
				zv::Val classReflection = thisGetClassReflection();
				if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
				zend_object *reflection = requireObject(classReflection, "getParentClass");
				if (UNEXPECTED(reflection == NULL)) return zv::Val();
				zv::Val parentClass = pt_type_call(reflection, PT_LC("getparentclass"), 0, NULL);
				if (UNEXPECTED(parentClass.isUndef())) return zv::Val();
				if (!parentClass.isNull()) {
					/* $currentClassReflection->getParentClass()->getName() — read again, as the twin does */
					parentClass = pt_type_call(reflection, PT_LC("getparentclass"), 0, NULL);
					if (UNEXPECTED(parentClass.isUndef())) return zv::Val();
					zend_object *parent = requireObject(parentClass, "getName");
					if (UNEXPECTED(parent == NULL)) return zv::Val();
					return pt_class_reflection_get_name(parent);
				}
			}
		}

		return zv::Val::string(originalClass.get());
	}

	/** @api */
	zv::Val resolveTypeByName(zend_object *name)
	{
		zval nameNodeZv;
		ZVAL_OBJ(&nameNodeZv, name);
		zv::Val lower = pt_name_node_to_lower_string(&nameNodeZv);
		if (UNEXPECTED(lower.isUndef())) return zv::Val();
		if (Z_TYPE_P(lower.raw()) == IS_STRING && zend_string_equals_literal(Z_STR_P(lower.raw()), "static")) {
			bool inClass;
			if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
			if (inClass) {
				if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) return zv::Val();
				HashTable *bindScopeClasses = Z_ARRVAL_P(slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES).raw());
				if (zend_hash_num_elements(bindScopeClasses) != 0 && !isSingleStringList(bindScopeClasses, PT_LC("static"))) {
					zval *first = zend_hash_index_find(bindScopeClasses, 0);
					zval nullZv;
					ZVAL_NULL(&nullZv);
					if (first == NULL) {
						zend_error(E_WARNING, "Undefined array key 0");
						if (UNEXPECTED(EG(exception))) return zv::Val();
						first = &nullZv;
					}
					zv::Ref provider = service(PT_MSS_REFLECTION_PROVIDER);
					if (UNEXPECTED(!provider.isObject())) return uninitializedProperty("reflectionProvider");
					bool hasClass;
					if (UNEXPECTED(!pt_reflection_provider_has_class(provider.asObject(), first, hasClass))) return zv::Val();
					if (hasClass) {
						zv::Val classReflection = pt_reflection_provider_get_class(provider.asObject(), first);
						if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
						return newStaticType(classReflection, "StaticType");
					}
				}

				zv::Val classReflection = thisGetClassReflection();
				if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
				return newStaticType(classReflection, "StaticType");
			}
		}

		zval nameZv;
		ZVAL_OBJ(&nameZv, name);
		zv::Val originalClass = thisResolveName(&nameZv);
		if (UNEXPECTED(originalClass.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(originalClass.raw()) != IS_STRING)) {
			zend_type_error("PHPStan\\Analyser\\MutatingScope::resolveName(): Return value must be of type string, %s returned", zend_zval_value_name(originalClass.raw()));
			return zv::Val();
		}
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
		if (inClass) {
			if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) return zv::Val();
			HashTable *bindScopeClasses = Z_ARRVAL_P(slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES).raw());
			if (isSingleStringList(bindScopeClasses, ZSTR_VAL(Z_STR_P(originalClass.raw())), ZSTR_LEN(Z_STR_P(originalClass.raw())))) {
				zv::Ref provider = service(PT_MSS_REFLECTION_PROVIDER);
				if (UNEXPECTED(!provider.isObject())) return uninitializedProperty("reflectionProvider");
				bool hasClass;
				if (UNEXPECTED(!pt_reflection_provider_has_class(provider.asObject(), originalClass.raw(), hasClass))) return zv::Val();
				if (hasClass) {
					zv::Val classReflection = pt_reflection_provider_get_class(provider.asObject(), originalClass.raw());
					if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
					return newThisType(classReflection);
				}
				return pt_type_new_object_type(originalClass.raw());
			}

			zv::Val classReflection = thisGetClassReflection();
			if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
			zv::Val thisType = newThisType(classReflection);
			if (UNEXPECTED(thisType.isUndef())) return zv::Val();
			zv::Val ancestor = pt_type_op(Z_OBJ_P(thisType.raw()), PT_OP_GET_ANCESTOR_WITH_CLASS_NAME, 1, originalClass.raw());
			if (UNEXPECTED(ancestor.isUndef())) return zv::Val();
			if (!ancestor.isNull()) return ancestor;
		}

		return pt_type_new_object_type(originalClass.raw());
	}

	/* new StaticType($classReflection) / new ThisType($classReflection):
	 * the constructors' TypeError on anything but a ClassReflection */
	static zv::Val newStaticType(zv::Val &classReflection, const char *className)
	{
		if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
			zend_type_error("PHPStan\\Type\\%s::__construct(): Argument #1 ($classReflection) must be of type PHPStan\\Reflection\\ClassReflection, %s given", className, zend_zval_value_name(classReflection.raw()));
			return zv::Val();
		}
		zval out;
		if (UNEXPECTED(!pt_static_type_new(&out, classReflection.raw()))) return zv::Val();
		return zv::Val::adopt(out);
	}

	static zv::Val newThisType(zv::Val &classReflection)
	{
		if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
			zend_type_error("PHPStan\\Type\\ThisType::__construct(): Argument #1 ($classReflection) must be of type PHPStan\\Reflection\\ClassReflection, %s given", zend_zval_value_name(classReflection.raw()));
			return zv::Val();
		}
		zval out;
		if (UNEXPECTED(!pt_this_type_new(&out, classReflection.raw()))) return zv::Val();
		return zv::Val::adopt(out);
	}

	/** @api */
	static zv::Val getTypeFromValue(zval *value) { return pt_constant_type_helper_get_type_from_value(value); }

	/* }}} */

	/* {{{ twin 1835-2011: the in-function-call stack, enterClass(),
	 * enterTrait() */

	/* array_pop($array): drops the last entry and gives back the auto-index
	 * it took (the twin's `$stack = $this->inFunctionCallsStack; array_pop($stack)`) */
	static void arrayPop(zv::Arr &array)
	{
		if (zend_hash_num_elements(array.table()) == 0) return;
		array.separate();
		HashTable *table = array.table();
		zend_string *lastKey = NULL;
		zend_ulong lastIndex = 0;
		for (auto entry : zv::TableRef(table)) {
			lastKey = entry.stringKeyOrNull();
			lastIndex = entry.indexKey();
		}
		if (lastKey != NULL) {
			zend_hash_del(table, lastKey);
			return;
		}
		if ((zend_long) lastIndex == table->nNextFreeElement - 1) {
			table->nNextFreeElement = (zend_long) lastIndex;
		}
		zend_hash_index_del(table, lastIndex);
	}

	/* $scope->resolvedTypes = $this->resolvedTypes — the public memo, written
	 * through the engine path from the result's own class (the factory
	 * answers with any MutatingScope); false = pending exception */
	[[nodiscard]] bool assignResolvedTypes(zv::Val &scope)
	{
		if (UNEXPECTED(Z_TYPE_P(scope.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Attempt to assign property \"resolvedTypes\" on %s", zend_zval_value_name(scope.raw()));
			return false;
		}
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_RESOLVED_TYPES, "resolvedTypes"))) return false;
		zend_object *object = Z_OBJ_P(scope.raw());
		zend_update_property(object->ce, object, PT_LC("resolvedTypes"), slot(PT_MS_PROP_RESOLVED_TYPES).raw());
		return EXPECTED(EG(exception) == NULL);
	}

	/* create(...) with everything from $this and the given call stack */
	zv::Val createWithFunctionCallStack(zv::Arr stack)
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.setOwned(CreateArgs::IN_FUNCTION_CALLS_STACK, zv::Val(std::move(stack)));
		return scopeFactoryCreate(a);
	}

	/* $reflection: MethodReflection|FunctionReflection|null (untyped in the
	 * twin), $parameter: ParameterReflection|null */
	zv::Val pushInFunctionCall(zval *reflection, zval *parameter, bool rememberTypes)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) return zv::Val();
		zv::Arr stack = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw()));
		zv::Arr pair = zv::Arr::create(2);
		pair.push(zv::Ref(reflection));
		pair.push(zv::Ref(parameter));
		stack.push(zv::Val(std::move(pair)));

		zv::Val functionScope = createWithFunctionCallStack(std::move(stack));
		if (UNEXPECTED(functionScope.isUndef())) return zv::Val();
		if (rememberTypes) {
			if (UNEXPECTED(!assignResolvedTypes(functionScope))) return zv::Val();
		}
		return functionScope;
	}

	zv::Val popInFunctionCall()
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) return zv::Val();
		zv::Arr stack = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw()));
		arrayPop(stack);

		zv::Val parentScope = createWithFunctionCallStack(std::move(stack));
		if (UNEXPECTED(parentScope.isUndef())) return zv::Val();
		if (UNEXPECTED(!assignResolvedTypes(parentScope))) return zv::Val();
		return parentScope;
	}

	/* $this->inFunctionCallsStack entry's [0] — the reflection of the call,
	 * NULL when the entry carries none (the twin's list destructuring) */
	static zval *inFunctionCallReflection(zv::Ref entryValue)
	{
		zv::Ref item = entryValue.deref();
		if (!item.isArray()) return NULL;
		return zend_hash_index_find(item.asArrayTable(), 0);
	}

	/** @api; false = pending exception */
	[[nodiscard]] bool isInClassExists(zend_string *className, bool &out)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) return false;
		static const char *const classExistsFunctions[] = { "class_exists", "interface_exists", "trait_exists", "enum_exists" };
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw())) {
			zval *inFunctionCall = inFunctionCallReflection(entry.value());
			if (inFunctionCall == NULL) continue;
			zv::Ref reflection = zv::Ref(inFunctionCall).deref();
			bool isFunctionReflection;
			if (UNEXPECTED(!isInstance(reflection, PT_CLASS_FUNCTION_REFLECTION, isFunctionReflection))) return false;
			if (!isFunctionReflection) continue;
			zv::Val name = pt_type_call(reflection.asObject(), PT_LC("getname"), 0, NULL);
			if (UNEXPECTED(name.isUndef())) return false;
			for (const char *functionName : classExistsFunctions) {
				if (name.ref().isString() && zend_string_equals_cstr(name.ref().asString(), functionName, strlen(functionName))) {
					out = true;
					return true;
				}
			}
		}

		/* interface_exists() etc. imply class_exists() therefore not listed here */
		return existenceCheckIsTrue(PT_LC("class_exists"), className, out);
	}

	/** @api; false = pending exception */
	[[nodiscard]] bool isInFunctionExists(zend_string *functionName, bool &out)
	{
		return existenceCheckIsTrue(PT_LC("function_exists"), functionName, out);
	}

	/* $this->getType(new FuncCall(new FullyQualified($check), [new Arg(new
	 * String_(ltrim($name, '\\')))]))->isTrue()->yes() */
	bool existenceCheckIsTrue(const char *check, size_t checkLen, zend_string *name, bool &out)
	{
		const char *value = ZSTR_VAL(name);
		size_t valueLen = ZSTR_LEN(name);
		while (valueLen > 0 && *value == '\\') {
			value++;
			valueLen--;
		}
		zv::Val literal = zv::Val::string(value, valueLen);
		zv::Val string_ = pt_type_new(PT_CLASS_SCALAR_STRING, 1, literal.raw());
		if (UNEXPECTED(string_.isUndef())) return false;
		zv::Val arg = pt_type_new(PT_CLASS_ARG, 1, string_.raw());
		if (UNEXPECTED(arg.isUndef())) return false;
		zv::Arr args = zv::Arr::create(1);
		args.push(std::move(arg));
		zv::Val checkName = zv::Val::string(check, checkLen);
		zv::Val fullyQualified = pt_name_node_new(PT_CLASS_FULLY_QUALIFIED, checkName.raw());
		if (UNEXPECTED(fullyQualified.isUndef())) return false;
		zv::Args argv{fullyQualified.raw(), args.raw()};
		zv::Val expr = pt_type_new(PT_CLASS_FUNC_CALL, 2, argv);
		if (UNEXPECTED(expr.isUndef())) return false;
		zv::Val type = thisGetType(expr.raw());
		if (UNEXPECTED(type.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(type.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isTrue() on %s", zend_zval_value_name(type.raw()));
			return false;
		}
		zend_long isTrue = pt_type_call_trinary(Z_OBJ_P(type.raw()), PT_LC("istrue"), 0, NULL);
		if (UNEXPECTED(isTrue < 0)) return false;
		out = isTrue == PT_TRI_YES;
		return true;
	}

	/* the two call-stack readers: the entries' reflections (withParameters:
	 * the entries themselves) of the entries that carry one, reindexed */
	zv::Val functionCallStack(bool withParameters)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) return zv::Val();
		zv::Arr stack = zv::Arr::create(0);
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw())) {
			zval *inFunctionCall = inFunctionCallReflection(entry.value());
			if (inFunctionCall == NULL || zv::Ref(inFunctionCall).deref().isNull()) continue;
			stack.push(withParameters ? entry.value().deref() : zv::Ref(inFunctionCall).deref());
		}
		return zv::Val(std::move(stack));
	}

	zv::Val getFunctionCallStack() { return functionCallStack(false); }
	zv::Val getFunctionCallStackWithParameters() { return functionCallStack(true); }

	/* getConstantTypes() (twin 5763) / getNativeConstantTypes() (5798) over
	 * the given table slot */
	zv::Val constantTypesOf(uint32_t tableSlot, const char *name)
	{
		if (UNEXPECTED(!requireSlot(tableSlot, name))) return zv::Val();
		zv::Arr constantTypes = zv::Arr::create(0);
		for (auto entry : zv::ArrRef(slot(tableSlot).raw())) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			bool isConstFetch;
			if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_CONST_FETCH, isConstFetch))) return zv::Val();
			if (!isConstFetch) continue;
			zval copy;
			ZVAL_COPY(&copy, entry.value().raw());
			pt_ht_update(constantTypes.table(), entry.stringKeyOrNull(), entry.indexKey(), &copy);
		}
		return zv::Val(std::move(constantTypes));
	}

	zv::Val getConstantTypes() { return constantTypesOf(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"); }
	zv::Val getNativeConstantTypes() { return constantTypesOf(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"); }

	/* new Variable($name) */
	static zv::Val newVariable(const char *name, size_t len)
	{
		zv::Val nameVal = zv::Val::string(name, len);
		return pt_type_new(PT_CLASS_VARIABLE, 1, nameVal.raw());
	}

	/* $this->context-><method>(...$argv) — the ScopeContext is native, but
	 * its state-changing methods are called by name (the differential
	 * harness hands the native scope a PHP context) */
	zv::Val contextCall(const char *lcname, size_t len, uint32_t argc, zval *argv)
	{
		zv::Ref context = slot(PT_MS_PROP_CONTEXT);
		if (UNEXPECTED(!context.isObject())) return uninitializedProperty("context");
		return pt_type_call(context.asObject(), lcname, len, argc, argv);
	}

	/** @api */
	zv::Val enterClass(zval *classReflection)
	{
		/* $thisHolder = ExpressionTypeHolder::createYes(new Variable('this'), new ThisType($classReflection)) */
		zv::Val thisVariable = newVariable(PT_LC("this"));
		if (UNEXPECTED(thisVariable.isUndef())) return zv::Val();
		zval thisTypeZv;
		if (UNEXPECTED(!pt_this_type_new(&thisTypeZv, classReflection))) return zv::Val();
		zv::Val thisType = zv::Val::adopt(thisTypeZv);
		zval thisHolderZv;
		pt_holder_create(&thisHolderZv, thisVariable.raw(), thisType.raw(), PT_TRI_YES);
		zv::Val thisHolder = zv::Val::adopt(thisHolderZv);

		zv::Val constantTypesVal = getConstantTypes();
		if (UNEXPECTED(constantTypesVal.isUndef())) return zv::Val();
		zv::Arr constantTypes = zv::Arr::adoptVal(std::move(constantTypesVal));
		constantTypes.set("$this", zv::Val::copyOf(thisHolder.ref()));

		zv::Val nativeConstantTypesVal = getNativeConstantTypes();
		if (UNEXPECTED(nativeConstantTypesVal.isUndef())) return zv::Val();
		zv::Arr nativeConstantTypes = zv::Arr::adoptVal(std::move(nativeConstantTypesVal));
		nativeConstantTypes.set("$this", zv::Val::copyOf(thisHolder.ref()));

		zv::Val context = contextCall(PT_LC("enterclass"), 1, classReflection);
		if (UNEXPECTED(context.isUndef())) return zv::Val();

		CreateArgs a;
		a.setOwned(CreateArgs::CONTEXT, std::move(context));
		if (UNEXPECTED(!fillDispatched(a, false, false))) return zv::Val();
		a.setNull(CreateArgs::FUNCTION);
		a.setOwned(CreateArgs::EXPRESSION_TYPES, zv::Val(std::move(constantTypes)));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Val(std::move(nativeConstantTypes)));
		a.setEmptyArray(CreateArgs::CONDITIONAL_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES);
		a.setNull(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION);
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
		/* $classReflection->isAnonymous() ? $this : null */
		zv::Val isAnonymous = pt_type_call(Z_OBJ_P(classReflection), PT_LC("isanonymous"), 0, NULL);
		if (UNEXPECTED(isAnonymous.isUndef())) return zv::Val();
		if (zend_is_true(isAnonymous.raw())) {
			a.set(CreateArgs::PARENT_SCOPE, zv::Ref(thisZval()));
		} else {
			a.setNull(CreateArgs::PARENT_SCOPE);
		}
		a.setBool(CreateArgs::NATIVE_TYPES_PROMOTED, false);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) return zv::Val();
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return scopeFactoryCreate(a);
	}

	zv::Val enterTrait(zval *traitReflection)
	{
		/* $namespace = the trait name without its last segment, null when it has one segment */
		zv::Val traitName = pt_class_reflection_get_name(Z_OBJ_P(traitReflection));
		if (UNEXPECTED(traitName.isUndef())) return zv::Val();
		zend_string *name = zval_get_string(traitName.raw());
		if (UNEXPECTED(name == NULL)) return zv::Val();
		zv::Str ownedName = zv::Str::adopt(name);
		zv::Val ns = zv::Val::null();
		for (size_t i = ZSTR_LEN(name); i > 0; i--) {
			if (ZSTR_VAL(name)[i - 1] == '\\') {
				ns = zv::Val::string(ZSTR_VAL(name), i - 1);
				break;
			}
		}

		zv::Val context = contextCall(PT_LC("entertrait"), 1, traitReflection);
		if (UNEXPECTED(context.isUndef())) return zv::Val();

		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		a.setOwned(CreateArgs::CONTEXT, std::move(context));
		/* the dispatched getters this site passes, $namespace among them not */
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		zv::Val function = thisGetFunction();
		if (UNEXPECTED(function.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::FUNCTION, std::move(function));
		a.setOwned(CreateArgs::NAMESPACE_, std::move(ns));
		a.setEmptyArray(CreateArgs::CONDITIONAL_EXPRESSIONS);
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
		a.setNull(CreateArgs::PARENT_SCOPE);
		a.setBool(CreateArgs::NATIVE_TYPES_PROMOTED, false);
		return scopeFactoryCreate(a);
	}

	/* {{{ out of the twin's file order, for the function-like family:
	 * getPhpVersion() (twin 5835), isParameterValueNullable() (2868),
	 * getFunctionType() (2881) */

	zv::Val getPhpVersion()
	{
		/* the twin's memo: the answer for the expression types it was
		 * computed from - the same array while they are untouched (the
		 * pointer check `===` starts with), a separated one after a write in
		 * place */
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		zval *expressionTypes = OBJ_PROP_NUM(self, PT_MS_PROP_EXPRESSION_TYPES);
		zval *memoTypes = OBJ_PROP_NUM(self, PT_MS_PROP_PHP_VERSION_EXPRESSION_TYPES);
		zv::Ref memo = slot(PT_MS_PROP_PHP_VERSION);
		if (
			memo.isObject()
			&& Z_TYPE_P(memoTypes) == IS_ARRAY
			&& (Z_ARR_P(memoTypes) == Z_ARR_P(expressionTypes) || zend_is_identical(memoTypes, expressionTypes))
		) {
			return zv::Val::copyOf(memo);
		}

		writeSlot(PT_MS_PROP_PHP_VERSION_EXPRESSION_TYPES, zv::Val::copyOf(zv::Ref(expressionTypes)));
		zv::Val phpVersion = resolvePhpVersion();
		if (UNEXPECTED(phpVersion.isUndef())) return zv::Val();
		writeSlot(PT_MS_PROP_PHP_VERSION, zv::Val::copyOf(phpVersion.ref()));
		return phpVersion;
	}

	/* private */
	zv::Val resolvePhpVersion()
	{
		zv::Val constantName = zv::Val::string(PT_LC("PHP_VERSION_ID"));
		zv::Val nameNode = pt_name_node_new(PT_CLASS_NAME, constantName.raw());
		if (UNEXPECTED(nameNode.isUndef())) return zv::Val();
		zv::Val constType = getGlobalConstantType(Z_OBJ_P(nameNode.raw()));
		if (UNEXPECTED(constType.isUndef())) return zv::Val();

		bool isOverallPhpVersionRange = false;
		bool hasMinAnalyzableVersion = false;
		zv::Val max;
		if (constType.ref().isObject() && constType.ref().instanceOf(pt_ce_integer_range_type)) {
			zv::Val min = pt_type_call(constType.ref().asObject(), PT_LC("getmin"), 0, NULL);
			if (UNEXPECTED(min.isUndef())) return zv::Val();
			if (min.ref().isLong() && min.ref().asLong() == PT_MS_PHP_MIN_ANALYZABLE_VERSION_ID) {
				hasMinAnalyzableVersion = true;
				max = pt_type_call(constType.ref().asObject(), PT_LC("getmax"), 0, NULL);
				if (UNEXPECTED(max.isUndef())) return zv::Val();
				if (max.isNull() || (max.ref().isLong() && max.ref().asLong() == PT_MS_MAX_PHP_VERSION)) {
					isOverallPhpVersionRange = true;
				}
			}
		}

		if (!constType.isNull() && !isOverallPhpVersionRange) {
			if (hasMinAnalyzableVersion && max.ref().isLong()) {
				zv::Val configuredRange = getConfiguredPhpVersionRange();
				if (UNEXPECTED(configuredRange.isUndef())) return zv::Val();
				if (configuredRange.isNull()) {
					// A guard like `PHP_VERSION_ID < 80400` only gives an upper bound. Without
					// a configured version range, the lower bound is merely the lowest version
					// PHPStan knows, while outside the guard the single analysed PHP version
					// applies. Keep the lower bound at that version, or as close to it as
					// the guard allows.
					zv::Ref phpVersion = service(PT_MSS_PHP_VERSION);
					if (UNEXPECTED(!phpVersion.isObject())) return uninitializedProperty("phpVersion");
					zv::Val versionId = pt_php_version_get_version_id(phpVersion.raw());
					if (UNEXPECTED(versionId.isUndef())) return zv::Val();
					zend_long maxVersionId = max.ref().asLong();
					zend_long minVersionId = zval_get_long(versionId.raw());
					zval interval[2];
					ZVAL_LONG(&interval[0], minVersionId < maxVersionId ? minVersionId : maxVersionId);
					ZVAL_LONG(&interval[1], maxVersionId);
					zv::Val versionRange = pt_type_call_static_ce(pt_ce_integer_range_type, PT_LC("frominterval"), 2, interval);
					if (UNEXPECTED(versionRange.isUndef())) return zv::Val();
					return pt_type_new(PT_CLASS_PHP_VERSIONS, 1, versionRange.raw());
				}
			}

			return pt_type_new(PT_CLASS_PHP_VERSIONS, 1, constType.raw());
		}

		zv::Val configuredRange = getConfiguredPhpVersionRange();
		if (UNEXPECTED(configuredRange.isUndef())) return zv::Val();
		if (!configuredRange.isNull()) return pt_type_new(PT_CLASS_PHP_VERSIONS, 1, configuredRange.raw());

		zv::Ref phpVersion = service(PT_MSS_PHP_VERSION);
		if (UNEXPECTED(!phpVersion.isObject())) return uninitializedProperty("phpVersion");
		zv::Val versionId = pt_php_version_get_version_id(phpVersion.raw());
		if (UNEXPECTED(versionId.isUndef())) return zv::Val();
		zval constantInteger;
		if (UNEXPECTED(!pt_constant_integer_type_new(&constantInteger, zval_get_long(versionId.raw())))) return zv::Val();
		zv::Val constantIntegerType = zv::Val::adopt(constantInteger);
		return pt_type_new(PT_CLASS_PHP_VERSIONS, 1, constantIntegerType.raw());
	}

	/* The analysed PHP version range comes either from the NEON phpVersion min/max
	 * config or from the composer.json "require.php" constraint - the very same
	 * source ConstantResolver narrows PHP_VERSION_ID with, so that
	 * Scope::getPhpVersion() never contradicts the PHP_VERSION_ID constant.
	 * NULL when neither is set and a single PHP version is analysed; UNDEF =
	 * pending exception */
	zv::Val getConfiguredPhpVersionRange()
	{
		if (UNEXPECTED(!requireService())) return zv::Val();
		zv::Ref rangeHelper = service(PT_MSS_CONFIGURED_PHP_VERSION_RANGE_HELPER);
		zv::Val range = pt_type_call(rangeHelper.asObject(), PT_LC("getversionrange"), 0, NULL);
		if (UNEXPECTED(range.isUndef())) return zv::Val();
		/* [$minPhpVersion, $maxPhpVersion] = ... */
		zval *bounds[2] = { NULL, NULL };
		if (range.ref().isArray()) {
			for (zend_ulong i = 0; i < 2; i++) {
				zval *bound = zend_hash_index_find(range.ref().asArrayTable(), i);
				if (UNEXPECTED(bound == NULL)) {
					zend_error(E_WARNING, "Undefined array key " ZEND_ULONG_FMT, i);
					if (UNEXPECTED(EG(exception))) return zv::Val();
					continue;
				}
				ZVAL_DEREF(bound);
				if (Z_TYPE_P(bound) != IS_NULL) bounds[i] = bound;
			}
		}
		zval *minPhpVersion = bounds[0];
		zval *maxPhpVersion = bounds[1];
		bool narrowed = minPhpVersion != NULL;
		if (!narrowed && maxPhpVersion != NULL) {
			zv::Val maxVersionId = pt_php_version_get_version_id(maxPhpVersion);
			if (UNEXPECTED(maxVersionId.isUndef())) return zv::Val();
			narrowed = !(maxVersionId.ref().isLong() && maxVersionId.ref().asLong() == PT_MS_MAX_PHP_VERSION);
		}
		if (!narrowed) return zv::Val::null();

		zval interval[2];
		zv::Val minVersionId, maxVersionId;
		if (minPhpVersion != NULL) {
			minVersionId = pt_php_version_get_version_id(minPhpVersion);
			if (UNEXPECTED(minVersionId.isUndef())) return zv::Val();
			ZVAL_COPY_VALUE(&interval[0], minVersionId.raw());
		} else {
			ZVAL_LONG(&interval[0], PT_MS_PHP_MIN_ANALYZABLE_VERSION_ID);
		}
		if (maxPhpVersion != NULL) {
			maxVersionId = pt_php_version_get_version_id(maxPhpVersion);
			if (UNEXPECTED(maxVersionId.isUndef())) return zv::Val();
			ZVAL_COPY_VALUE(&interval[1], maxVersionId.raw());
		} else {
			ZVAL_NULL(&interval[1]);
		}
		return pt_type_call_static_ce(pt_ce_integer_range_type, PT_LC("frominterval"), 2, interval);
	}

	/* $this->getPhpVersion()->supportsNamedArguments()->no() negated — the
	 * test the variadic parameter types are built on; false = pending exception */
	[[nodiscard]] bool phpVersionSupportsNamedArguments(bool &out)
	{
		zv::Val phpVersions = thisGetPhpVersion();
		if (UNEXPECTED(phpVersions.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(phpVersions.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function supportsNamedArguments() on %s", zend_zval_value_name(phpVersions.raw()));
			return false;
		}
		zend_long supports = pt_type_call_trinary(Z_OBJ_P(phpVersions.raw()), PT_LC("supportsnamedarguments"), 0, NULL);
		if (UNEXPECTED(supports < 0)) return false;
		out = supports != PT_TRI_NO;
		return true;
	}

	/* $this->getPhpVersion()-><lcMethod>() as PT_TRI_*; negative = pending exception */
	[[nodiscard]] zend_long phpVersionsTrinary(const char *lcMethod, size_t lcMethodLength)
	{
		zv::Val phpVersions = thisGetPhpVersion();
		if (UNEXPECTED(phpVersions.isUndef())) return -1;
		if (UNEXPECTED(Z_TYPE_P(phpVersions.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function %s() on %s", lcMethod, zend_zval_value_name(phpVersions.raw()));
			return -1;
		}
		return pt_type_call_trinary(Z_OBJ_P(phpVersions.raw()), lcMethod, lcMethodLength, 0, NULL);
	}

	/* IntegerRangeType::createAllGreaterThanOrEqualTo(0) */
	static zv::Val allGreaterThanOrEqualToZero()
	{
		zval zero;
		ZVAL_LONG(&zero, 0);
		return pt_type_call_static_ce(pt_ce_integer_range_type, PT_LC("createallgreaterthanorequalto"), 1, &zero);
	}

	/* the variadic parameter's array type: keyed by int|string under named
	 * arguments, a list otherwise */
	static zv::Val variadicArrayType(zval *itemType, bool supportsNamedArguments)
	{
		zv::Val keyType = allGreaterThanOrEqualToZero();
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		if (supportsNamedArguments) {
			zval stringTypeZv;
			if (UNEXPECTED(!pt_string_type_new(&stringTypeZv))) return zv::Val();
			zv::Val stringType = zv::Val::adopt(stringTypeZv);
			zv::Arr keyTypes = zv::Arr::create(2);
			keyTypes.push(keyType.ref());
			keyTypes.push(stringType.ref());
			zval unionZv;
			if (UNEXPECTED(!pt_union_type_new(&unionZv, keyTypes.raw()))) return zv::Val();
			zv::Val unionType = zv::Val::adopt(unionZv);
			zval arrayZv;
			if (UNEXPECTED(!pt_array_type_new(&arrayZv, unionType.raw(), itemType))) return zv::Val();
			return zv::Val::adopt(arrayZv);
		}

		zval arrayZv;
		if (UNEXPECTED(!pt_array_type_new(&arrayZv, keyType.raw(), itemType))) return zv::Val();
		zv::Val arrayType = zv::Val::adopt(arrayZv);
		zval listZv;
		if (UNEXPECTED(!pt_accessory_array_list_type_new(&listZv))) return zv::Val();
		zv::Val listType = zv::Val::adopt(listZv);
		zv::Arr types = zv::Arr::create(2);
		types.push(arrayType.ref());
		types.push(listType.ref());
		zval intersectionZv;
		if (UNEXPECTED(!pt_intersection_type_new(&intersectionZv, types.raw()))) return zv::Val();
		return zv::Val::adopt(intersectionZv);
	}

	/** @api */
	bool isParameterValueNullable(zend_object *parameter, bool &out)
	{
		zv::Ref defaultValue = nodeProp(parameter, PT_LC("default"));
		if (UNEXPECTED(defaultValue.raw() == NULL)) return false;
		bool isConstFetch;
		if (UNEXPECTED(!isInstance(defaultValue.deref(), PT_CLASS_CONST_FETCH, isConstFetch))) return false;
		if (!isConstFetch) {
			out = false;
			return true;
		}
		/* strtolower((string) $parameter->default->name) === 'null' */
		zv::Ref name = nodeProp(defaultValue.deref().asObject(), PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return false;
		zend_string *nameString = pt_name_node_cast_string(name.deref().raw());
		if (UNEXPECTED(nameString == NULL)) return false;
		zend_string *lower = zend_string_tolower(nameString);
		zend_string_release(nameString);
		out = zend_string_equals_literal(lower, "null");
		zend_string_release(lower);
		return EXPECTED(EG(exception) == NULL);
	}

	/** @api; $type: Name|Identifier|ComplexType|null */
	zv::Val getFunctionType(zval *type, bool isNullable, bool isVariadic)
	{
		if (isVariadic) {
			bool supportsNamedArguments;
			if (UNEXPECTED(!phpVersionSupportsNamedArguments(supportsNamedArguments))) return zv::Val();
			zv::Val itemType = thisGetFunctionType(type, isNullable, false);
			if (UNEXPECTED(itemType.isUndef())) return zv::Val();
			return variadicArrayType(itemType.raw(), supportsNamedArguments);
		}

		bool isName;
		if (UNEXPECTED(!isInstance(zv::Ref(type), PT_CLASS_NAME, isName))) return zv::Val();
		if (isName) {
			if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) return zv::Val();
			HashTable *bindScopeClasses = Z_ARRVAL_P(slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES).raw());
			if (zend_hash_num_elements(bindScopeClasses) != 0 && !isSingleStringList(bindScopeClasses, PT_LC("static"))) {
				zv::Val lower = pt_name_node_to_lower_string(type);
				if (UNEXPECTED(lower.isUndef())) return zv::Val();
				bool isRelativeName = lower.ref().isString()
					&& (zend_string_equals_literal(lower.ref().asString(), "static")
						|| zend_string_equals_literal(lower.ref().asString(), "self")
						|| zend_string_equals_literal(lower.ref().asString(), "parent"));
				if (isRelativeName) {
					zval nullZv;
					ZVAL_NULL(&nullZv);
					zval *first = zend_hash_index_find(bindScopeClasses, 0);
					if (UNEXPECTED(first == NULL)) {
						zend_error(E_WARNING, "Undefined array key 0");
						if (UNEXPECTED(EG(exception))) return zv::Val();
						first = &nullZv;
					}
					zv::Ref provider = service(PT_MSS_REFLECTION_PROVIDER);
					if (UNEXPECTED(!provider.isObject())) return uninitializedProperty("reflectionProvider");
					bool hasClass;
					if (UNEXPECTED(!pt_reflection_provider_has_class(provider.asObject(), first, hasClass))) return zv::Val();
					if (hasClass) {
						zv::Val classReflection = pt_reflection_provider_get_class(provider.asObject(), first);
						if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
						zv::Val context = pt_initializer_expr_context_from_class_reflection(classReflection.raw());
						if (UNEXPECTED(context.isUndef())) return zv::Val();
						return initializerExprTypeResolverFunctionType(type, isNullable, context.raw());
					}
				}
			}
		}

		zv::Val context = pt_initializer_expr_context_from_scope(thisZval());
		if (UNEXPECTED(context.isUndef())) return zv::Val();
		return initializerExprTypeResolverFunctionType(type, isNullable, context.raw());
	}

	/* $this->initializerExprTypeResolver->getFunctionType($type, $isNullable, false, $context) */
	zv::Val initializerExprTypeResolverFunctionType(zval *type, bool isNullable, zval *context)
	{
		zv::Ref resolver = service(PT_MSS_INITIALIZER_EXPR_TYPE_RESOLVER);
		if (UNEXPECTED(!resolver.isObject())) return uninitializedProperty("initializerExprTypeResolver");
		return pt_initializer_expr_type_resolver_get_function_type(resolver.raw(), type, isNullable, false, context);
	}

	/* }}} */

	/* {{{ twin 2012-2369: the function-like family */

	/* array_map(static fn (Type $type): Type => TemplateTypeHelper::toArgument($type), $types),
	 * with $this->transformStaticType() around it where the twin has it
	 * (array_map over one array keeps the keys) */
	zv::Val mapToArgument(zval *types, bool transform)
	{
		zv::Arr result = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(types)));
		for (auto entry : zv::ArrRef(types)) {
			zv::Val mapped = pt_type_call_static_ce(pt_ce_template_type_helper, PT_LC("toargument"), 1, entry.value().deref().raw());
			if (UNEXPECTED(mapped.isUndef())) return zv::Val();
			if (transform) {
				zv::Val transformed = transformStaticType(mapped.raw());
				if (UNEXPECTED(transformed.isUndef())) return zv::Val();
				mapped = std::move(transformed);
			}
			zval value = mapped.take();
			pt_ht_update(result.table(), entry.stringKeyOrNull(), entry.indexKey(), &value);
		}
		return zv::Val(std::move(result));
	}

	/* array_merge($first, $second) */
	static zv::Val arrayMerge(HashTable *first, HashTable *second)
	{
		zv::Arr merged = zv::Arr::create(zend_hash_num_elements(first) + zend_hash_num_elements(second));
		for (HashTable *table : { first, second }) {
			for (auto entry : zv::TableRef(table)) {
				zval copy;
				ZVAL_COPY(&copy, entry.value().deref().raw());
				if (entry.stringKeyOrNull() != NULL) {
					zend_hash_update(merged.table(), entry.stringKeyOrNull(), &copy);
				} else {
					zend_hash_next_index_insert(merged.table(), &copy);
				}
			}
		}
		return zv::Val(std::move(merged));
	}

	/* $parameter->var->name of a Node\Param, the twin's
	 * ShouldNotHappenException when it is not a plain Variable; NULL =
	 * pending exception */
	static zend_string *parameterVariableName(zend_object *parameter)
	{
		zv::Ref var = nodeProp(parameter, PT_LC("var"));
		if (UNEXPECTED(var.raw() == NULL)) return NULL;
		bool isVariable;
		if (UNEXPECTED(!isInstance(var.deref(), PT_CLASS_VARIABLE, isVariable))) return NULL;
		if (isVariable) {
			zv::Ref name = nodeProp(var.deref().asObject(), PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return NULL;
			if (name.deref().isString()) return name.deref().asString();
		}
		pt_throw_should_not_happen();
		return NULL;
	}

	/* $functionLike->getParams() */
	static zv::Val functionLikeParams(zend_object *functionLike)
	{
		return pt_type_call(functionLike, PT_LC("getparams"), 0, NULL);
	}

	/* private (twin 2164) */
	zv::Val transformStaticType(zval *type)
	{
		zv::Val traverser = pt_type_new(PT_CLASS_TRANSFORM_STATIC_TYPE_TRAVERSER, 1, thisZval());
		if (UNEXPECTED(traverser.isUndef())) return zv::Val();
		zval mapped;
		if (UNEXPECTED(!pt_type_traverser_map_memoized(&mapped, type, traverser.raw()))) return zv::Val();
		return zv::Val::adopt(mapped);
	}

	/* private (twin 2172) */
	zv::Val getRealParameterTypes(zend_object *functionLike)
	{
		zv::Val params = functionLikeParams(functionLike);
		if (UNEXPECTED(params.isUndef())) return zv::Val();
		if (UNEXPECTED(!params.ref().isArray())) {
			zend_type_error("phpstan_turbo: getParams() must return array, %s returned", zend_zval_value_name(params.raw()));
			return zv::Val();
		}
		zv::Arr realParameterTypes = zv::Arr::create(zend_hash_num_elements(params.ref().asArrayTable()));
		for (auto entry : zv::ArrRef(params.raw())) {
			zv::Ref parameter = entry.value().deref();
			if (UNEXPECTED(!parameter.isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_string *name = parameterVariableName(parameter.asObject());
			if (UNEXPECTED(name == NULL)) return zv::Val();
			zv::Str ownedName = zv::Str::copyOf(name);
			bool nullable;
			if (UNEXPECTED(!thisIsParameterValueNullable(parameter.raw(), nullable))) return zv::Val();
			zv::Ref flags = nodeProp(parameter.asObject(), PT_LC("flags"));
			if (UNEXPECTED(flags.raw() == NULL)) return zv::Val();
			zv::Ref type = nodeProp(parameter.asObject(), PT_LC("type"));
			if (UNEXPECTED(type.raw() == NULL)) return zv::Val();
			bool isNullable = nullable && flags.deref().isLong() && flags.deref().asLong() == 0;
			zv::Val parameterType = thisGetFunctionType(type.deref().raw(), isNullable, false);
			if (UNEXPECTED(parameterType.isUndef())) return zv::Val();
			realParameterTypes.set(ownedName.get(), std::move(parameterType));
		}
		return zv::Val(std::move(realParameterTypes));
	}

	/* private (twin 2192) */
	zv::Val getRealParameterDefaultValues(zend_object *functionLike)
	{
		zv::Val params = functionLikeParams(functionLike);
		if (UNEXPECTED(params.isUndef())) return zv::Val();
		if (UNEXPECTED(!params.ref().isArray())) {
			zend_type_error("phpstan_turbo: getParams() must return array, %s returned", zend_zval_value_name(params.raw()));
			return zv::Val();
		}
		zv::Arr defaultValues = zv::Arr::create(0);
		for (auto entry : zv::ArrRef(params.raw())) {
			zv::Ref parameter = entry.value().deref();
			if (UNEXPECTED(!parameter.isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zv::Ref defaultValue = nodeProp(parameter.asObject(), PT_LC("default"));
			if (UNEXPECTED(defaultValue.raw() == NULL)) return zv::Val();
			if (defaultValue.deref().isNull()) continue;
			zend_string *name = parameterVariableName(parameter.asObject());
			if (UNEXPECTED(name == NULL)) return zv::Val();
			zv::Str ownedName = zv::Str::copyOf(name);
			zv::Val context = pt_initializer_expr_context_from_scope(thisZval());
			if (UNEXPECTED(context.isUndef())) return zv::Val();
			zv::Ref resolver = service(PT_MSS_INITIALIZER_EXPR_TYPE_RESOLVER);
			if (UNEXPECTED(!resolver.isObject())) return uninitializedProperty("initializerExprTypeResolver");
			zv::Val type = pt_initializer_expr_type_resolver_get_type(resolver.raw(), defaultValue.deref().raw(), context.raw());
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			defaultValues.set(ownedName.get(), std::move(type));
		}
		return zv::Val(std::move(defaultValues));
	}

	/* private (twin 2211) */
	zv::Val getParameterAttributes(zend_object *functionLike)
	{
		zval classNameZv = {};
		ZVAL_NULL(&classNameZv);
		zv::Val className;
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
		if (inClass) {
			zv::Val classReflection = thisGetClassReflection();
			if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(classReflection.raw()));
				return zv::Val();
			}
			className = pt_class_reflection_get_name(Z_OBJ_P(classReflection.raw()));
			if (UNEXPECTED(className.isUndef())) return zv::Val();
			ZVAL_COPY_VALUE(&classNameZv, className.raw());
		}

		zv::Val params = functionLikeParams(functionLike);
		if (UNEXPECTED(params.isUndef())) return zv::Val();
		if (UNEXPECTED(!params.ref().isArray())) {
			zend_type_error("phpstan_turbo: getParams() must return array, %s returned", zend_zval_value_name(params.raw()));
			return zv::Val();
		}
		zv::Arr parameterAttributes = zv::Arr::create(zend_hash_num_elements(params.ref().asArrayTable()));
		for (auto entry : zv::ArrRef(params.raw())) {
			zv::Ref parameter = entry.value().deref();
			if (UNEXPECTED(!parameter.isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_string *name = parameterVariableName(parameter.asObject());
			if (UNEXPECTED(name == NULL)) return zv::Val();
			zv::Str ownedName = zv::Str::copyOf(name);
			zv::Ref attrGroups = nodeProp(parameter.asObject(), PT_LC("attrGroups"));
			if (UNEXPECTED(attrGroups.raw() == NULL)) return zv::Val();
			zv::Val attributes = attributesFromAttrGroups(attrGroups.deref().raw(), &classNameZv, functionLike);
			if (UNEXPECTED(attributes.isUndef())) return zv::Val();
			parameterAttributes.set(ownedName.get(), std::move(attributes));
		}
		return zv::Val(std::move(parameterAttributes));
	}

	/* $this->attributeReflectionFactory->fromAttrGroups($attrGroups,
	 * InitializerExprContext::fromStubParameter($className, $this->getFile(), $functionLike)) */
	zv::Val attributesFromAttrGroups(zval *attrGroups, zval *className, zend_object *functionLike)
	{
		zv::Val file = thisGetFile();
		if (UNEXPECTED(file.isUndef())) return zv::Val();
		zval functionLikeZv;
		ZVAL_OBJ(&functionLikeZv, functionLike);
		zv::Val context = pt_initializer_expr_context_from_stub_parameter(className, file.raw(), &functionLikeZv);
		if (UNEXPECTED(context.isUndef())) return zv::Val();
		zv::Ref factory = service(PT_MSS_ATTRIBUTE_REFLECTION_FACTORY);
		if (UNEXPECTED(!factory.isObject())) return uninitializedProperty("attributeReflectionFactory");
		zv::Args argv{attrGroups, context.raw()};
		return pt_type_call(factory.asObject(), PT_LC("fromattrgroups"), 2, argv);
	}

	/* Assertions::createEmpty() */
	static zv::Val emptyAssertions() { return pt_assertions_create_empty(); }

	/** @api (twin 2012) */
	zv::Val enterClassMethod(zval *classMethod, zval *templateTypeMap, zval *phpDocParameterTypes, zval *phpDocReturnType, zval *throwType, zval *deprecatedDescription, bool isDeprecated, bool isInternal, bool isFinal, zval *isPure, bool acceptsNamedArguments, zval *asserts, zval *selfOutType, zval *phpDocComment, zval *parameterOutTypes, zval *immediatelyInvokedCallableParameters, zval *phpDocClosureThisTypeParameters, bool isConstructor, zval *resolvedPhpDocBlock, zval *phpDocPureUnlessCallableIsImpureParameters, zval *phpDocPureUnlessParameterPassedParameters)
	{
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
		if (!inClass) {
			pt_throw_should_not_happen();
			return zv::Val();
		}

		zend_object *classMethodObject = Z_OBJ_P(classMethod);
		Args<29> a;
		PT_MS_ARG_OWNED(a, thisGetClassReflection());
		a.add(zv::Ref(classMethod));
		a.addNull();
		PT_MS_ARG_OWNED(a, thisGetFile());
		a.add(zv::Ref(templateTypeMap));
		PT_MS_ARG_OWNED(a, getRealParameterTypes(classMethodObject));
		PT_MS_ARG_OWNED(a, mapToArgument(phpDocParameterTypes, true));
		PT_MS_ARG_OWNED(a, getRealParameterDefaultValues(classMethodObject));
		PT_MS_ARG_OWNED(a, getParameterAttributes(classMethodObject));
		{
			zv::Ref returnType = nodeProp(classMethodObject, PT_LC("returnType"));
			if (UNEXPECTED(returnType.raw() == NULL)) return zv::Val();
			zv::Val functionType = thisGetFunctionType(returnType.deref().raw(), false, false);
			if (UNEXPECTED(functionType.isUndef())) return zv::Val();
			PT_MS_ARG_OWNED(a, transformStaticType(functionType.raw()));
		}
		PT_MS_ARG_OWNED(a, transformedArgumentOrNull(phpDocReturnType));
		PT_MS_ARG_OWNED(a, transformedArgumentOrNull(throwType));
		a.add(zv::Ref(deprecatedDescription));
		a.addBool(isDeprecated);
		a.addBool(isInternal);
		a.addBool(isFinal);
		a.add(zv::Ref(isPure));
		a.addBool(acceptsNamedArguments);
		if (Z_TYPE_P(asserts) == IS_NULL) {
			PT_MS_ARG_OWNED(a, emptyAssertions());
		} else {
			a.add(zv::Ref(asserts));
		}
		a.add(zv::Ref(selfOutType));
		a.add(zv::Ref(phpDocComment));
		a.add(zv::Ref(resolvedPhpDocBlock));
		PT_MS_ARG_OWNED(a, mapToArgument(parameterOutTypes, true));
		a.add(zv::Ref(immediatelyInvokedCallableParameters));
		PT_MS_ARG_OWNED(a, mapToArgument(phpDocClosureThisTypeParameters, true));
		a.addBool(isConstructor);
		{
			zv::Val classReflection = thisGetClassReflection();
			if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(classReflection.raw()));
				return zv::Val();
			}
			zv::Val className = pt_class_reflection_get_name(Z_OBJ_P(classReflection.raw()));
			if (UNEXPECTED(className.isUndef())) return zv::Val();
			zv::Ref attrGroups = nodeProp(classMethodObject, PT_LC("attrGroups"));
			if (UNEXPECTED(attrGroups.raw() == NULL)) return zv::Val();
			PT_MS_ARG_OWNED(a, attributesFromAttrGroups(attrGroups.deref().raw(), className.raw(), classMethodObject));
		}
		a.add(zv::Ref(phpDocPureUnlessCallableIsImpureParameters));
		a.add(zv::Ref(phpDocPureUnlessParameterPassedParameters));

		zv::Val reflection = pt_type_new(PT_CLASS_PHP_METHOD_FROM_PARSER_NODE_REFLECTION, a.count, a.argv);
		if (UNEXPECTED(reflection.isUndef())) return zv::Val();
		zv::Val isStatic = pt_type_call(classMethodObject, PT_LC("isstatic"), 0, NULL);
		if (UNEXPECTED(isStatic.isUndef())) return zv::Val();
		return enterFunctionLike(reflection.raw(), !zend_is_true(isStatic.raw()));
	}

	/* $type !== null ? $this->transformStaticType(TemplateTypeHelper::toArgument($type)) : null */
	zv::Val transformedArgumentOrNull(zval *type)
	{
		if (Z_TYPE_P(type) == IS_NULL) return zv::Val::null();
		zv::Val argument = pt_type_call_static_ce(pt_ce_template_type_helper, PT_LC("toargument"), 1, type);
		if (UNEXPECTED(argument.isUndef())) return zv::Val();
		return transformStaticType(argument.raw());
	}

	/* (twin 2077) */
	zv::Val enterPropertyHook(zval *hook, zend_string *propertyName, zval *nativePropertyTypeNode, zval *phpDocPropertyType, zval *phpDocParameterTypes, zval *throwType, zval *deprecatedDescription, bool isDeprecated, zval *isPure, zval *phpDocComment, zval *resolvedPhpDocBlock)
	{
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
		if (!inClass) {
			pt_throw_should_not_happen();
			return zv::Val();
		}

		zv::Val mappedParameterTypes = mapToArgument(phpDocParameterTypes, true);
		if (UNEXPECTED(mappedParameterTypes.isUndef())) return zv::Val();
		zv::Arr parameterTypes = zv::Arr::adoptVal(std::move(mappedParameterTypes));

		zend_object *hookObject = Z_OBJ_P(hook);
		zv::Ref hookName = nodeProp(hookObject, PT_LC("name"));
		if (UNEXPECTED(hookName.raw() == NULL)) return zv::Val();
		if (UNEXPECTED(!hookName.deref().isObject())) {
			zend_throw_error(NULL, "Call to a member function toLowerString() on %s", zend_zval_value_name(hookName.deref().raw()));
			return zv::Val();
		}
		zv::Val lowerName = pt_name_node_to_lower_string(hookName.deref().raw());
		if (UNEXPECTED(lowerName.isUndef())) return zv::Val();
		bool isSet = lowerName.ref().isString() && zend_string_equals_literal(lowerName.ref().asString(), "set");
		bool isGet = lowerName.ref().isString() && zend_string_equals_literal(lowerName.ref().asString(), "get");

		zv::Val ownedHook;
		zv::Val realReturnType;
		zv::Val phpDocReturnType = zv::Val::null();
		if (isSet) {
			zv::Ref params = nodeProp(hookObject, PT_LC("params"));
			if (UNEXPECTED(params.raw() == NULL)) return zv::Val();
			if (params.deref().isArray() && zend_hash_num_elements(params.deref().asArrayTable()) == 0) {
				/* $hook = clone $hook; $hook->params = [new Node\Param(new Variable('value'), type: $nativePropertyTypeNode)]; */
				zend_object *clone = hookObject->handlers->clone_obj(hookObject);
				if (UNEXPECTED(EG(exception))) {
					if (clone != NULL) {
						OBJ_RELEASE(clone);
					}
					return zv::Val();
				}
				zval cloneZv;
				ZVAL_OBJ(&cloneZv, clone);
				ownedHook = zv::Val::adopt(cloneZv);
				hookObject = clone;

				zv::Val valueVariable = newVariable(PT_LC("value"));
				if (UNEXPECTED(valueVariable.isUndef())) return zv::Val();
				zv::Args paramArgs{valueVariable.raw(), zv::null, nativePropertyTypeNode};
				zv::Val param = pt_type_new(PT_CLASS_PARAM, 3, paramArgs);
				if (UNEXPECTED(param.isUndef())) return zv::Val();
				zv::Arr newParams = zv::Arr::create(1);
				newParams.push(std::move(param));
				zend_update_property(hookObject->ce, hookObject, PT_LC("params"), newParams.raw());
				if (UNEXPECTED(EG(exception))) return zv::Val();
			}

			zv::Ref currentParams = nodeProp(hookObject, PT_LC("params"));
			if (UNEXPECTED(currentParams.raw() == NULL)) return zv::Val();
			zval *firstParam = currentParams.deref().isArray() ? zend_hash_index_find(currentParams.deref().asArrayTable(), 0) : NULL;
			if (firstParam != NULL && Z_TYPE_P(phpDocPropertyType) != IS_NULL) {
				zv::Ref var = zv::Ref(firstParam).deref().isObject() ? nodeProp(Z_OBJ_P(zv::Ref(firstParam).deref().raw()), PT_LC("var")) : zv::Ref(NULL);
				if (var.raw() != NULL) {
					bool isVariable;
					if (UNEXPECTED(!isInstance(var.deref(), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
					if (isVariable) {
						zv::Ref varName = nodeProp(var.deref().asObject(), PT_LC("name"));
						if (UNEXPECTED(varName.raw() == NULL)) return zv::Val();
						if (varName.deref().isString()) {
							zend_string *key = varName.deref().asString();
							if (zend_symtable_find(parameterTypes.table(), key) == NULL) {
								zv::Val valueParamType = transformedArgumentOrNull(phpDocPropertyType);
								if (UNEXPECTED(valueParamType.isUndef())) return zv::Val();
								parameterTypes.set(key, std::move(valueParamType));
							}
						}
					}
				} else if (UNEXPECTED(EG(exception))) {
					return zv::Val();
				}
			}

			zval voidType;
			if (UNEXPECTED(!pt_void_type_new(&voidType))) return zv::Val();
			realReturnType = zv::Val::adopt(voidType);
		} else if (isGet) {
			realReturnType = thisGetFunctionType(nativePropertyTypeNode, false, false);
			if (UNEXPECTED(realReturnType.isUndef())) return zv::Val();
			phpDocReturnType = transformedArgumentOrNull(phpDocPropertyType);
			if (UNEXPECTED(phpDocReturnType.isUndef())) return zv::Val();
		} else {
			pt_throw_should_not_happen();
			return zv::Val();
		}

		zv::Val realParameterTypes = getRealParameterTypes(hookObject);
		if (UNEXPECTED(realParameterTypes.isUndef())) return zv::Val();

		Args<29> a;
		PT_MS_ARG_OWNED(a, thisGetClassReflection());
		{
			zval hookZv;
			ZVAL_OBJ(&hookZv, hookObject);
			a.add(zv::Ref(&hookZv));
		}
		a.addOwned(zv::Val::string(propertyName));
		PT_MS_ARG_OWNED(a, thisGetFile());
		{
			zval emptyMap;
			if (UNEXPECTED(!pt_template_type_map_empty(&emptyMap))) return zv::Val();
			a.addOwned(zv::Val::adopt(emptyMap));
		}
		a.addOwned(std::move(realParameterTypes));
		a.addOwned(zv::Val(std::move(parameterTypes)));
		a.addEmptyArray();
		PT_MS_ARG_OWNED(a, getParameterAttributes(hookObject));
		a.addOwned(std::move(realReturnType));
		a.addOwned(std::move(phpDocReturnType));
		PT_MS_ARG_OWNED(a, transformedArgumentOrNull(throwType));
		a.add(zv::Ref(deprecatedDescription));
		a.addBool(isDeprecated);
		a.addBool(false);
		a.addBool(false);
		a.add(zv::Ref(isPure));
		a.addBool(true);
		PT_MS_ARG_OWNED(a, emptyAssertions());
		a.addNull();
		a.add(zv::Ref(phpDocComment));
		a.add(zv::Ref(resolvedPhpDocBlock));
		a.addEmptyArray();
		a.addEmptyArray();
		a.addEmptyArray();
		a.addBool(false);
		{
			zv::Val classReflection = thisGetClassReflection();
			if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(classReflection.raw()));
				return zv::Val();
			}
			zv::Val className = pt_class_reflection_get_name(Z_OBJ_P(classReflection.raw()));
			if (UNEXPECTED(className.isUndef())) return zv::Val();
			zv::Ref attrGroups = nodeProp(hookObject, PT_LC("attrGroups"));
			if (UNEXPECTED(attrGroups.raw() == NULL)) return zv::Val();
			PT_MS_ARG_OWNED(a, attributesFromAttrGroups(attrGroups.deref().raw(), className.raw(), hookObject));
		}
		a.addEmptyArray();
		a.addEmptyArray();

		zv::Val reflection = pt_type_new(PT_CLASS_PHP_METHOD_FROM_PARSER_NODE_REFLECTION, a.count, a.argv);
		if (UNEXPECTED(reflection.isUndef())) return zv::Val();
		return enterFunctionLike(reflection.raw(), true);
	}

	/** @api (twin 2237) */
	zv::Val enterFunction(zval *function, zval *templateTypeMap, zval *phpDocParameterTypes, zval *phpDocReturnType, zval *throwType, zval *deprecatedDescription, bool isDeprecated, bool isInternal, zval *isPure, bool acceptsNamedArguments, zval *asserts, zval *phpDocComment, zval *parameterOutTypes, zval *immediatelyInvokedCallableParameters, zval *phpDocClosureThisTypeParameters, zval *pureUnlessCallableIsImpureParameters, zval *pureUnlessParameterPassedParameters)
	{
		zend_object *functionObject = Z_OBJ_P(function);
		Args<28> a;
		a.add(zv::Ref(function));
		PT_MS_ARG_OWNED(a, thisGetFile());
		a.add(zv::Ref(templateTypeMap));
		PT_MS_ARG_OWNED(a, getRealParameterTypes(functionObject));
		PT_MS_ARG_OWNED(a, mapToArgument(phpDocParameterTypes, false));
		PT_MS_ARG_OWNED(a, getRealParameterDefaultValues(functionObject));
		PT_MS_ARG_OWNED(a, getParameterAttributes(functionObject));
		{
			zv::Ref returnType = nodeProp(functionObject, PT_LC("returnType"));
			if (UNEXPECTED(returnType.raw() == NULL)) return zv::Val();
			PT_MS_ARG_OWNED(a, thisGetFunctionType(returnType.deref().raw(), returnType.deref().isNull(), false));
		}
		if (Z_TYPE_P(phpDocReturnType) == IS_NULL) {
			a.addNull();
		} else {
			PT_MS_ARG_OWNED(a, pt_type_call_static_ce(pt_ce_template_type_helper, PT_LC("toargument"), 1, phpDocReturnType));
		}
		a.add(zv::Ref(throwType));
		a.add(zv::Ref(deprecatedDescription));
		a.addBool(isDeprecated);
		a.addBool(isInternal);
		a.add(zv::Ref(isPure));
		a.addBool(acceptsNamedArguments);
		if (Z_TYPE_P(asserts) == IS_NULL) {
			PT_MS_ARG_OWNED(a, emptyAssertions());
		} else {
			a.add(zv::Ref(asserts));
		}
		a.add(zv::Ref(phpDocComment));
		PT_MS_ARG_OWNED(a, mapToArgument(parameterOutTypes, false));
		a.add(zv::Ref(immediatelyInvokedCallableParameters));
		a.add(zv::Ref(phpDocClosureThisTypeParameters));
		{
			zval nullClassName;
			ZVAL_NULL(&nullClassName);
			zv::Ref attrGroups = nodeProp(functionObject, PT_LC("attrGroups"));
			if (UNEXPECTED(attrGroups.raw() == NULL)) return zv::Val();
			PT_MS_ARG_OWNED(a, attributesFromAttrGroups(attrGroups.deref().raw(), &nullClassName, functionObject));
		}
		a.add(zv::Ref(pureUnlessCallableIsImpureParameters));
		a.add(zv::Ref(pureUnlessParameterPassedParameters));

		zv::Val reflection = pt_type_new(PT_CLASS_PHP_FUNCTION_FROM_PARSER_NODE_REFLECTION, a.count, a.argv);
		if (UNEXPECTED(reflection.isUndef())) return zv::Val();
		return enterFunctionLike(reflection.raw(), false);
	}

	/* private (twin 2285) */
	zv::Val enterFunctionLike(zval *functionReflection, bool preserveConstructorScope)
	{
		zend_object *reflection = Z_OBJ_P(functionReflection);
		zv::Val functionParameters = pt_type_call(reflection, PT_LC("getparameters"), 0, NULL);
		if (UNEXPECTED(functionParameters.isUndef())) return zv::Val();
		if (UNEXPECTED(!functionParameters.ref().isArray())) {
			zend_type_error("phpstan_turbo: getParameters() must return array, %s returned", zend_zval_value_name(functionParameters.raw()));
			return zv::Val();
		}

		zv::Arr parametersByName = zv::Arr::create(zend_hash_num_elements(functionParameters.ref().asArrayTable()));
		for (auto entry : zv::ArrRef(functionParameters.raw())) {
			zv::Ref parameter = entry.value().deref();
			if (UNEXPECTED(!parameter.isObject())) {
				zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(parameter.raw()));
				return zv::Val();
			}
			zv::Val name = pt_type_call(parameter.asObject(), PT_LC("getname"), 0, NULL);
			if (UNEXPECTED(name.isUndef())) return zv::Val();
			zend_string *key = zval_get_string(name.raw());
			if (UNEXPECTED(key == NULL)) return zv::Val();
			zval copy;
			ZVAL_COPY(&copy, parameter.raw());
			zend_symtable_update(parametersByName.table(), key, &copy);
			zend_string_release(key);
		}

		zv::Arr expressionTypes;
		zv::Arr nativeExpressionTypes;
		if (preserveConstructorScope) {
			if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes") || !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) {
				return zv::Val();
			}
			expressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()));
			nativeExpressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()));
		} else {
			expressionTypes = zv::Arr::create(0);
			nativeExpressionTypes = zv::Arr::create(0);
		}
		zv::Arr conditionalTypes = zv::Arr::create(0);

		for (auto entry : zv::ArrRef(functionParameters.raw())) {
			zv::Ref parameter = entry.value().deref();
			zend_object *parameterObject = parameter.asObject();
			zv::Val parameterType = pt_type_call(parameterObject, PT_LC("gettype"), 0, NULL);
			if (UNEXPECTED(parameterType.isUndef())) return zv::Val();
			zv::Val name = pt_type_call(parameterObject, PT_LC("getname"), 0, NULL);
			if (UNEXPECTED(name.isUndef())) return zv::Val();
			zend_string *parameterNameRaw = zval_get_string(name.raw());
			if (UNEXPECTED(parameterNameRaw == NULL)) return zv::Val();
			zv::Str parameterName = zv::Str::adopt(parameterNameRaw);

			/* the type itself, or the ones nested in it, like `($a is int ? int : string)|null`
			 * or `Closure(): ($a is int ? int : string)` */
			bool hasConditionalParameterTypes = false;
			zv::Arr targetParameterTypes = zv::Arr::create(0);
			if (parameterType.ref().isObject()) {
				zv::Val hasLateResolvable = pt_type_op(parameterType.ref().asObject(), PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE, 0, NULL);
				if (UNEXPECTED(hasLateResolvable.isUndef())) return zv::Val();
				if (zend_is_true(hasLateResolvable.raw())) {
					zv::Arr noCallableParameterNames = zv::Arr::empty();
					zv::Val conditionalParameterTypes = findConditionalParameterTypes(parameterType.raw(), noCallableParameterNames.raw());
					if (UNEXPECTED(conditionalParameterTypes.isUndef())) return zv::Val();
					if (conditionalParameterTypes.ref().isArray()) {
						for (auto conditional : zv::ArrRef(conditionalParameterTypes.raw())) {
							hasConditionalParameterTypes = true;
							if (UNEXPECTED(!addConditionalParameterTypes(conditionalTypes, parametersByName, targetParameterTypes, conditional.value().deref(), parameterType.raw(), parameterName.get()))) return zv::Val();
						}
					}
				}
			}

			if (hasConditionalParameterTypes) {
				/* the holders narrow it, so the type itself is the union of the branches;
				 * one nested in a callable is left for the callable's own arguments, so it
				 * is resolved against the type of the parameter it is conditioned on:
				 * TypeUtils::resolveLateResolvableTypes(ConditionalTypeForParameter::resolveInType(
				 * TypeUtils::resolveLateResolvableTypes($parameterType),
				 * fn ($name) => $targetParameterTypes[$name] ?? null)) */
				zv::Val branches = pt_type_utils_resolve_late_resolvable_types(parameterType.raw());
				if (UNEXPECTED(branches.isUndef())) return zv::Val();
				zv::Val resolvedInType = pt_conditional_type_for_parameter_resolve_in_type_with_args(branches.raw(), targetParameterTypes.raw());
				if (UNEXPECTED(resolvedInType.isUndef())) return zv::Val();
				zv::Val resolved = pt_type_utils_resolve_late_resolvable_types(resolvedInType.raw());
				if (UNEXPECTED(resolved.isUndef())) return zv::Val();
				parameterType = std::move(resolved);
			}

			zv::Str paramExprString = zv::Str::adopt(zend_strpprintf(0, "$%s", ZSTR_VAL(parameterName.get())));
			zv::Val isVariadic = pt_type_call(parameterObject, PT_LC("isvariadic"), 0, NULL);
			if (UNEXPECTED(isVariadic.isUndef())) return zv::Val();
			if (zend_is_true(isVariadic.raw())) {
				bool named;
				if (UNEXPECTED(!acceptsNamedArgumentsHere(reflection, named))) return zv::Val();
				zv::Val wrapped = variadicArrayType(parameterType.raw(), named);
				if (UNEXPECTED(wrapped.isUndef())) return zv::Val();
				parameterType = std::move(wrapped);
			}

			zv::Val parameterNode = newVariable(ZSTR_VAL(parameterName.get()), ZSTR_LEN(parameterName.get()));
			if (UNEXPECTED(parameterNode.isUndef())) return zv::Val();
			zval holderZv;
			pt_holder_create(&holderZv, parameterNode.raw(), parameterType.raw(), PT_TRI_YES);
			expressionTypes.set(paramExprString.get(), zv::Val::adopt(holderZv));

			zv::Val originalValueName = zv::Val::string(parameterName.get());
			zv::Val parameterOriginalValueExpr = pt_type_new(PT_CLASS_PARAMETER_VARIABLE_ORIGINAL_VALUE_EXPR, 1, originalValueName.raw());
			if (UNEXPECTED(parameterOriginalValueExpr.isUndef())) return zv::Val();
			zv::Val originalValueExprString = thisGetNodeKey(parameterOriginalValueExpr.raw());
			if (UNEXPECTED(originalValueExprString.isUndef())) return zv::Val();
			zend_string *originalValueKeyRaw = zval_get_string(originalValueExprString.raw());
			if (UNEXPECTED(originalValueKeyRaw == NULL)) return zv::Val();
			zv::Str originalValueKey = zv::Str::adopt(originalValueKeyRaw);
			pt_holder_create(&holderZv, parameterOriginalValueExpr.raw(), parameterType.raw(), PT_TRI_YES);
			expressionTypes.set(originalValueKey.get(), zv::Val::adopt(holderZv));

			zv::Val nativeParameterType = pt_type_call(parameterObject, PT_LC("getnativetype"), 0, NULL);
			if (UNEXPECTED(nativeParameterType.isUndef())) return zv::Val();
			if (zend_is_true(isVariadic.raw())) {
				bool named;
				if (UNEXPECTED(!acceptsNamedArgumentsHere(reflection, named))) return zv::Val();
				zv::Val wrapped = variadicArrayType(nativeParameterType.raw(), named);
				if (UNEXPECTED(wrapped.isUndef())) return zv::Val();
				nativeParameterType = std::move(wrapped);
			}
			pt_holder_create(&holderZv, parameterNode.raw(), nativeParameterType.raw(), PT_TRI_YES);
			nativeExpressionTypes.set(paramExprString.get(), zv::Val::adopt(holderZv));
			pt_holder_create(&holderZv, parameterOriginalValueExpr.raw(), nativeParameterType.raw(), PT_TRI_YES);
			nativeExpressionTypes.set(originalValueKey.get(), zv::Val::adopt(holderZv));
		}

		CreateArgs a;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONTEXT, "context"))) return zv::Val();
		a.set(CreateArgs::CONTEXT, slot(PT_MS_PROP_CONTEXT));
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		a.set(CreateArgs::FUNCTION, zv::Ref(functionReflection));
		zv::Val ns = thisGetNamespace();
		if (UNEXPECTED(ns.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::NAMESPACE_, std::move(ns));
		zv::Val constantTypes = getConstantTypes();
		if (UNEXPECTED(constantTypes.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, arrayMerge(Z_ARRVAL_P(constantTypes.raw()), expressionTypes.table()));
		zv::Val nativeConstantTypes = getNativeConstantTypes();
		if (UNEXPECTED(nativeConstantTypes.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, arrayMerge(Z_ARRVAL_P(nativeConstantTypes.raw()), nativeExpressionTypes.table()));
		a.setOwned(CreateArgs::CONDITIONAL_EXPRESSIONS, zv::Val(std::move(conditionalTypes)));
		a.setEmptyArray(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES);
		a.setNull(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION);
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
		a.setNull(CreateArgs::PARENT_SCOPE);
		a.setBool(CreateArgs::NATIVE_TYPES_PROMOTED, false);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) return zv::Val();
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return scopeFactoryCreate(a);
	}

	/* !$this->getPhpVersion()->supportsNamedArguments()->no() && $functionReflection->acceptsNamedArguments()->yes() */
	bool acceptsNamedArgumentsHere(zend_object *functionReflection, bool &out)
	{
		bool supportsNamedArguments;
		if (UNEXPECTED(!phpVersionSupportsNamedArguments(supportsNamedArguments))) return false;
		if (!supportsNamedArguments) {
			out = false;
			return true;
		}
		zend_long accepts = pt_type_call_trinary(functionReflection, PT_LC("acceptsnamedarguments"), 0, NULL);
		if (UNEXPECTED(accepts < 0)) return false;
		out = accepts == PT_TRI_YES;
		return true;
	}

	/* MutatingScope::findConditionalParameterTypes($type, $callableParameterNames): the
	 * ConditionalTypeForParameters in the type, without descending into them, except
	 * those conditioned on a parameter of a callable they are in; UNDEF = pending exception */
	static zv::Val findConditionalParameterTypes(zval *type, zval *callableParameterNames)
	{
		zv::Arr collected = zv::Arr::empty();
		zv::Val callback = pt_type_native_callback(findConditionalParameterTypesCallback, collected.raw(), callableParameterNames);
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		zv::Val mapped = pt_type_traverser_map_of(type, callback.raw());
		if (UNEXPECTED(mapped.isUndef())) return zv::Val();
		return zv::Val::copyOf(zv::Ref(pt_type_native_callback_state(callback.raw(), 0)));
	}

	/* its traversal: static function (Type $type, callable $traverse)
	 * use (&$conditionalParameterTypes, $callableParameterNames): Type */
	static void findConditionalParameterTypesCallback(zval *conditionalParameterTypes, zval *callableParameterNames, uint32_t argc, zval *argv, zval *return_value)
	{
		if (UNEXPECTED(argc != 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: TypeTraverser::map() must call back with a Type and the traverse callable");
			return;
		}
		zval *type = &argv[0];
		zend_class_entry *ce = Z_OBJCE_P(type);
		if (instanceof_function(ce, pt_ce_conditional_type_for_parameter)) {
			zv::Val name = pt_type_call(Z_OBJ_P(type), PT_LC("getparametername"), 0, NULL);
			if (UNEXPECTED(name.isUndef())) return;
			/* in_array($type->getParameterName(), $callableParameterNames, true) */
			bool isCallableParameter = false;
			if (name.ref().isString() && Z_TYPE_P(callableParameterNames) == IS_ARRAY) {
				for (auto entry : zv::ArrRef(callableParameterNames)) {
					zval *callableParameterName = entry.value().deref().raw();
					if (Z_TYPE_P(callableParameterName) == IS_STRING && zend_string_equals(Z_STR_P(callableParameterName), Z_STR_P(name.raw()))) {
						isCallableParameter = true;
						break;
					}
				}
			}
			if (!isCallableParameter) {
				if (Z_TYPE_P(conditionalParameterTypes) != IS_ARRAY) {
					ZVAL_EMPTY_ARRAY(conditionalParameterTypes);
				}
				zv::ArrRef(conditionalParameterTypes).push(zv::Ref(type));
			}
			ZVAL_COPY(return_value, type);
			return;
		}
		if (instanceof_function(ce, pt_ce_callable_type) || instanceof_function(ce, pt_ce_closure_type)) {
			zv::Val parameters = pt_type_call(Z_OBJ_P(type), PT_LC("getparameters"), 0, NULL);
			if (UNEXPECTED(parameters.isUndef())) return;
			if (UNEXPECTED(!parameters.ref().isArray())) {
				zend_type_error("phpstan_turbo: getParameters() must return array, %s returned", zend_zval_value_name(parameters.raw()));
				return;
			}
			zv::Val innerCallableParameterNames = zv::Val::copyOf(zv::Ref(callableParameterNames));
			if (!innerCallableParameterNames.ref().isArray()) {
				innerCallableParameterNames = zv::Val(zv::Arr::empty());
			}
			for (auto entry : zv::ArrRef(parameters.raw())) {
				zv::Ref callableParameter = entry.value().deref();
				if (UNEXPECTED(!callableParameter.isObject())) {
					zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(callableParameter.raw()));
					return;
				}
				zv::Val callableParameterName = pt_type_call(callableParameter.asObject(), PT_LC("getname"), 0, NULL);
				if (UNEXPECTED(callableParameterName.isUndef())) return;
				zend_string *rawCallableParameterName = zval_get_string(callableParameterName.raw());
				if (UNEXPECTED(rawCallableParameterName == NULL)) return;
				zv::Val prefixed = zv::Val::adoptString(zend_strpprintf(0, "$%s", ZSTR_VAL(rawCallableParameterName)));
				zend_string_release(rawCallableParameterName);
				zv::ArrRef(innerCallableParameterNames.raw()).push(prefixed.ref());
			}
			/* $type->traverse(static function (Type $innerType) use (&$conditionalParameterTypes,
			 * $innerCallableParameterNames): Type { ... }) — the holder appends to its own
			 * copy of the collected types, which then replaces this one's */
			zv::Val innerCallback = pt_type_native_callback(collectInCallableCallback, conditionalParameterTypes, innerCallableParameterNames.raw());
			if (UNEXPECTED(innerCallback.isUndef())) return;
			zv::Val traversed = pt_type_call(Z_OBJ_P(type), PT_LC("traverse"), 1, innerCallback.raw());
			if (UNEXPECTED(traversed.isUndef())) return;
			zval collected;
			ZVAL_COPY(&collected, pt_type_native_callback_state(innerCallback.raw(), 0));
			zval_ptr_dtor(conditionalParameterTypes);
			ZVAL_COPY_VALUE(conditionalParameterTypes, &collected);
			ZVAL_COPY(return_value, type);
			return;
		}
		zv::Val traversed = pt_type_call_callable(&argv[1], 1, type);
		if (UNEXPECTED(traversed.isUndef())) return;
		traversed.intoReturnValue(return_value);
	}

	/* the callable's traverse() callback: array_merge($conditionalParameterTypes,
	 * self::findConditionalParameterTypes($innerType, $innerCallableParameterNames)) */
	static void collectInCallableCallback(zval *conditionalParameterTypes, zval *callableParameterNames, uint32_t argc, zval *argv, zval *return_value)
	{
		if (UNEXPECTED(argc < 1 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: Type::traverse() must call back with a Type");
			return;
		}
		zv::Val found = findConditionalParameterTypes(&argv[0], callableParameterNames);
		if (UNEXPECTED(found.isUndef())) return;
		if (Z_TYPE_P(conditionalParameterTypes) != IS_ARRAY) {
			ZVAL_EMPTY_ARRAY(conditionalParameterTypes);
		}
		if (found.ref().isArray()) {
			for (auto entry : zv::ArrRef(found.raw())) {
				zv::ArrRef(conditionalParameterTypes).push(entry.value().deref());
			}
		}
		ZVAL_COPY(return_value, &argv[0]);
	}

	/* the two ConditionalExpressionHolders a ConditionalTypeForParameter in
	 * the type of a parameter adds to $conditionalTypes: conditionalType is
	 * parameterType itself or one nested in it; the target parameter's resolved
	 * type goes into targetParameterTypes under the condition's parameter name;
	 * false = pending exception */
	[[nodiscard]] bool addConditionalParameterTypes(zv::Arr &conditionalTypes, zv::Arr &parametersByName, zv::Arr &targetParameterTypes, zv::Ref conditionalType, zval *parameterType, zend_string *parameterName)
	{
		zend_object *conditional = conditionalType.asObject();
		bool isTopLevel = Z_TYPE_P(parameterType) == IS_OBJECT && Z_OBJ_P(parameterType) == conditional;
		zv::Val targetParameterName = pt_type_call(conditional, PT_LC("getparametername"), 0, NULL);
		if (UNEXPECTED(targetParameterName.isUndef())) return false;
		zend_string *rawTargetName = zval_get_string(targetParameterName.raw());
		if (UNEXPECTED(rawTargetName == NULL)) return false;
		zv::Str fullTargetName = zv::Str::adopt(rawTargetName);
		/* substr($parameterType->getParameterName(), 1) */
		zv::Str targetName = zv::Str::adopt(ZSTR_LEN(fullTargetName.get()) == 0
			? zend_string_init("", 0, 0)
			: zend_string_init(ZSTR_VAL(fullTargetName.get()) + 1, ZSTR_LEN(fullTargetName.get()) - 1, 0));
		zval *targetParameter = zend_symtable_find(parametersByName.table(), targetName.get());
		if (targetParameter == NULL) return true;
		if (UNEXPECTED(Z_TYPE_P(targetParameter) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getType() on %s", zend_zval_value_name(targetParameter));
			return false;
		}

		zv::Val isNegated = pt_type_call(conditional, PT_LC("isnegated"), 0, NULL);
		if (UNEXPECTED(isNegated.isUndef())) return false;
		bool negated = zend_is_true(isNegated.raw());
		zv::Val ifType = negated
			? pt_type_call(conditional, PT_LC("getelse"), 0, NULL)
			: pt_type_call(conditional, PT_LC("getif"), 0, NULL);
		if (UNEXPECTED(ifType.isUndef())) return false;
		zv::Val elseType = negated
			? pt_type_call(conditional, PT_LC("getif"), 0, NULL)
			: pt_type_call(conditional, PT_LC("getelse"), 0, NULL);
		if (UNEXPECTED(elseType.isUndef())) return false;
		zv::Val declaredTargetParameterType = pt_type_call(Z_OBJ_P(targetParameter), PT_LC("gettype"), 0, NULL);
		if (UNEXPECTED(declaredTargetParameterType.isUndef())) return false;
		/* TypeUtils::resolveLateResolvableTypes($targetParameter->getType()): a condition
		 * on a parameter with its own conditional type matches its narrowed type */
		zv::Val targetParameterType = pt_type_utils_resolve_late_resolvable_types(declaredTargetParameterType.raw());
		if (UNEXPECTED(targetParameterType.isUndef())) return false;
		targetParameterTypes.set(fullTargetName.get(), zv::Val::copyOf(targetParameterType.ref()));
		zv::Val target = pt_type_call(conditional, PT_LC("gettarget"), 0, NULL);
		if (UNEXPECTED(target.isUndef())) return false;

		zv::Args intersectArgs{targetParameterType.raw(), target.raw()};
		zv::Val intersected = pt_type_combinator_intersect(2, intersectArgs);
		if (UNEXPECTED(intersected.isUndef())) return false;
		zv::Val removed = pt_type_combinator_remove(targetParameterType.raw(), target.raw());
		if (UNEXPECTED(removed.isUndef())) return false;

		zv::Val targetVariable = newVariable(ZSTR_VAL(targetName.get()), ZSTR_LEN(targetName.get()));
		if (UNEXPECTED(targetVariable.isUndef())) return false;
		zv::Val parameterVariable = newVariable(ZSTR_VAL(parameterName), ZSTR_LEN(parameterName));
		if (UNEXPECTED(parameterVariable.isUndef())) return false;

		zv::Str key = zv::Str::adopt(zend_strpprintf(0, "$%s", ZSTR_VAL(parameterName)));
		zval *bucket = zend_symtable_find(conditionalTypes.table(), key.get());
		zv::Arr holders;
		if (bucket != NULL && Z_TYPE_P(bucket) == IS_ARRAY) {
			holders = zv::Arr::copyOfTable(Z_ARRVAL_P(bucket));
			holders.separate();
		} else {
			holders = zv::Arr::create(2);
		}

		for (uint32_t i = 0; i < 2; i++) {
			zval conditionHolder;
			pt_holder_create(&conditionHolder, targetVariable.raw(), i == 0 ? intersected.raw() : removed.raw(), PT_TRI_YES);
			zv::Val condition = zv::Val::adopt(conditionHolder);
			zv::Arr conditions = zv::Arr::create(1);
			conditions.set(fullTargetName.get(), std::move(condition));
			zv::Val narrowedType;
			if (isTopLevel) {
				narrowedType = zv::Val::copyOf(zv::Ref(i == 0 ? ifType.raw() : elseType.raw()));
			} else {
				/* TypeUtils::resolveLateResolvableTypes(ConditionalTypeForParameter::resolveInType(
				 * $parameterType, fn ($name) => $name === $targetName ? $subjectType : null)) */
				zv::Arr subjectArgs = zv::Arr::create(1);
				subjectArgs.set(fullTargetName.get(), zv::Val::copyOf(zv::Ref(i == 0 ? intersected.raw() : removed.raw())));
				zv::Val resolvedInType = pt_conditional_type_for_parameter_resolve_in_type_with_args(parameterType, subjectArgs.raw());
				if (UNEXPECTED(resolvedInType.isUndef())) return false;
				narrowedType = pt_type_utils_resolve_late_resolvable_types(resolvedInType.raw());
				if (UNEXPECTED(narrowedType.isUndef())) return false;
			}
			zval typeHolder;
			pt_holder_create(&typeHolder, parameterVariable.raw(), narrowedType.raw(), PT_TRI_YES);
			zv::Val holderType = zv::Val::adopt(typeHolder);
			zv::Args holderArgs{conditions.raw(), holderType.raw()};
			zv::Val holder = pt_type_new_ce(pt_ce_cond_expr_holder, 2, holderArgs);
			if (UNEXPECTED(holder.isUndef())) return false;
			zv::Val holderKey = pt_type_call(Z_OBJ_P(holder.raw()), PT_LC("getkey"), 0, NULL);
			if (UNEXPECTED(holderKey.isUndef())) return false;
			zend_string *rawHolderKey = zval_get_string(holderKey.raw());
			if (UNEXPECTED(rawHolderKey == NULL)) return false;
			holders.set(rawHolderKey, std::move(holder));
			zend_string_release(rawHolderKey);
		}

		conditionalTypes.set(key.get(), zv::Val(std::move(holders)));
		return true;
	}

	/** @api (twin 2370) */
	zv::Val enterNamespace(zend_string *namespaceName)
	{
		zv::Val context = contextCall(PT_LC("beginfile"), 0, NULL);
		if (UNEXPECTED(context.isUndef())) return zv::Val();
		CreateArgs a;
		a.setOwned(CreateArgs::CONTEXT, std::move(context));
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		a.setNull(CreateArgs::FUNCTION);
		a.setOwned(CreateArgs::NAMESPACE_, zv::Val::string(namespaceName));
		a.setEmptyArray(CreateArgs::EXPRESSION_TYPES);
		a.setEmptyArray(CreateArgs::NATIVE_EXPRESSION_TYPES);
		a.setEmptyArray(CreateArgs::CONDITIONAL_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES);
		a.setNull(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION);
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
		a.setNull(CreateArgs::PARENT_SCOPE);
		a.setBool(CreateArgs::NATIVE_TYPES_PROMOTED, false);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) return zv::Val();
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return scopeFactoryCreate(a);
	}

	/* }}} */

	/* {{{ twin 2385-2558: the closure-bind family */

	/* the two tables with $this set to the given types (IS_NULL drops the
	 * entry), as enterClosureBind() and enterClosureCall() build them */
	bool bindThisTables(TablePair &tables, zval *thisType, zval *nativeThisType)
	{
		zv::Str ownedKey = zv::Str::adopt(zend_string_init(PT_LC("$this"), 0));
		zend_string *key = ownedKey.get();
		for (uint32_t i = 0; i < 2; i++) {
			zval *type = i == 0 ? thisType : nativeThisType;
			zv::Arr &table = i == 0 ? tables.expressionTypes : tables.nativeExpressionTypes;
			table.separate();
			if (Z_TYPE_P(type) == IS_NULL) {
				zend_symtable_del(table.table(), key);
				continue;
			}
			/* a Variable of its own per table, as the twin writes it */
			zv::Val thisVariable = newVariable(PT_LC("this"));
			if (UNEXPECTED(thisVariable.isUndef())) return false;
			zval holder;
			pt_holder_create(&holder, thisVariable.raw(), type, PT_TRI_YES);
			zend_symtable_update(table.table(), key, &holder);
		}
		return true;
	}

	/* create(...) with the twin's closure-bind argument list: the tables,
	 * the given bind scope classes, everything else from $this */
	zv::Val createWithTablesAndBindScopeClasses(TablePair &tables, zv::Val scopeClasses)
	{
		CreateArgs a;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONTEXT, "context") || !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions") || !requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) {
			return zv::Val();
		}
		a.set(CreateArgs::CONTEXT, slot(PT_MS_PROP_CONTEXT));
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		zv::Val function = thisGetFunction();
		if (UNEXPECTED(function.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::FUNCTION, std::move(function));
		zv::Val ns = thisGetNamespace();
		if (UNEXPECTED(ns.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::NAMESPACE_, std::move(ns));
		a.setOwned(CreateArgs::EXPRESSION_TYPES, zv::Val(std::move(tables.expressionTypes)));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Val(std::move(tables.nativeExpressionTypes)));
		a.set(CreateArgs::CONDITIONAL_EXPRESSIONS, slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS));
		a.setOwned(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, std::move(scopeClasses));
		a.set(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, slot(PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
		a.setNull(CreateArgs::PARENT_SCOPE);
		a.setBool(CreateArgs::NATIVE_TYPES_PROMOTED, false);
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return scopeFactoryCreate(a);
	}

	zv::Val enterClosureBind(zval *thisType, zval *nativeThisType, zval *scopeClasses)
	{
		TablePair tables(*this);
		if (UNEXPECTED(!bindThisTables(tables, thisType, nativeThisType))) return zv::Val();

		/* if ($scopeClasses === ['static'] && $this->isInClass()) { $scopeClasses = [$this->getClassReflection()->getName()]; } */
		zv::Val ownScopeClasses = zv::Val::copyOf(zv::Ref(scopeClasses));
		if (isSingleStringList(Z_ARRVAL_P(scopeClasses), PT_LC("static"))) {
			bool inClass;
			if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
			if (inClass) {
				zv::Val classReflection = thisGetClassReflection();
				if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(classReflection.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(classReflection.raw()));
					return zv::Val();
				}
				zv::Val className = pt_class_reflection_get_name(Z_OBJ_P(classReflection.raw()));
				if (UNEXPECTED(className.isUndef())) return zv::Val();
				zv::Arr single = zv::Arr::create(1);
				single.push(std::move(className));
				ownScopeClasses = zv::Val(std::move(single));
			}
		}

		return createWithTablesAndBindScopeClasses(tables, std::move(ownScopeClasses));
	}

	zv::Val restoreOriginalScopeAfterClosureBind(zend_object *originalScopeObject)
	{
		MutatingScope originalScope(originalScopeObject);
		if (UNEXPECTED(!originalScope.requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !originalScope.requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !originalScope.requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) {
			return zv::Val();
		}
		TablePair tables(*this);
		zend_string *key = zend_string_init(PT_LC("$this"), 0);
		zv::Str ownedKey = zv::Str::adopt(key);
		for (uint32_t i = 0; i < 2; i++) {
			uint32_t sourceSlot = i == 0 ? PT_MS_PROP_EXPRESSION_TYPES : PT_MS_PROP_NATIVE_EXPRESSION_TYPES;
			zv::Arr &table = i == 0 ? tables.expressionTypes : tables.nativeExpressionTypes;
			zval *holder = zend_symtable_find(Z_ARRVAL_P(originalScope.slot(sourceSlot).raw()), key);
			table.separate();
			if (holder == NULL || Z_TYPE_P(holder) == IS_NULL) {
				zend_symtable_del(table.table(), key);
				continue;
			}
			zval copy;
			ZVAL_COPY(&copy, holder);
			zend_symtable_update(table.table(), key, &copy);
		}

		return createWithTablesAndBindScopeClasses(tables, zv::Val::copyOf(originalScope.slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES)));
	}

	zv::Val restoreThis(zend_object *restoreThisScopeObject)
	{
		MutatingScope restoreThisScope(restoreThisScopeObject);
		if (UNEXPECTED(!restoreThisScope.requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !restoreThisScope.requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !restoreThisScope.requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) {
			return zv::Val();
		}
		TablePair tables(*this);
		zv::Val inClassResult = pt_type_call(restoreThisScopeObject, PT_LC("isinclass"), 0, NULL);
		if (UNEXPECTED(inClassResult.isUndef())) return zv::Val();
		if (zend_is_true(inClassResult.raw())) {
			for (uint32_t i = 0; i < 2; i++) {
				uint32_t sourceSlot = i == 0 ? PT_MS_PROP_EXPRESSION_TYPES : PT_MS_PROP_NATIVE_EXPRESSION_TYPES;
				zv::Arr &table = i == 0 ? tables.expressionTypes : tables.nativeExpressionTypes;
				for (auto entry : zv::ArrRef(restoreThisScope.slot(sourceSlot).raw())) {
					zend_string *exprString = entry.stringKeyOrNull();
					if (exprString == NULL || ZSTR_LEN(exprString) < 5 || memcmp(ZSTR_VAL(exprString), "$this", 5) != 0) continue;
					table.separate();
					zval copy;
					ZVAL_COPY(&copy, entry.value().raw());
					zend_symtable_update(table.table(), exprString, &copy);
				}
			}
		} else {
			zv::Str thisKey = zv::Str::adopt(zend_string_init(PT_LC("$this"), 0));
			tables.unset(thisKey.get());
		}

		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		zv::Val function = thisGetFunction();
		if (UNEXPECTED(function.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::FUNCTION, std::move(function));
		zv::Val ns = thisGetNamespace();
		if (UNEXPECTED(ns.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::NAMESPACE_, std::move(ns));
		a.setOwned(CreateArgs::EXPRESSION_TYPES, zv::Val(std::move(tables.expressionTypes)));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Val(std::move(tables.nativeExpressionTypes)));
		a.set(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, restoreThisScope.slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES));
		/* the twin passes $this->inFirstLevelStatement, not the getter */
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		return scopeFactoryCreate(a);
	}

	zv::Val enterClosureCall(zval *thisType, zval *nativeThisType)
	{
		TablePair tables(*this);
		if (UNEXPECTED(!bindThisTables(tables, thisType, nativeThisType))) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(thisType) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getObjectClassNames() on %s", zend_zval_value_name(thisType));
			return zv::Val();
		}
		zv::Val classNames = pt_type_op(Z_OBJ_P(thisType), PT_OP_GET_OBJECT_CLASS_NAMES, 0, NULL);
		if (UNEXPECTED(classNames.isUndef())) return zv::Val();
		return createWithTablesAndBindScopeClasses(tables, std::move(classNames));
	}

	/** @api */
	bool isInClosureBind(bool &out)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, "inClosureBindScopeClasses"))) return false;
		out = zend_hash_num_elements(Z_ARRVAL_P(slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES).raw())) != 0;
		return true;
	}

	zv::Val withClosureBindScopeClasses(zval *scopeClasses)
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.set(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, zv::Ref(scopeClasses));
		return scopeFactoryCreate(a);
	}

	/* }}} */

	/* }}} */

	/* {{{ the $this-dispatch helpers of the assignment family */

	static void optionalArg(zval *out, zval *value)
	{
		if (value == NULL) {
			ZVAL_NULL(out);
		} else {
			ZVAL_COPY_VALUE(out, value);
		}
	}

	zv::Val thisGetCurrentExpressionResultStorage()
	{
		return thisCall(PT_LC("getcurrentexpressionresultstorage"), msGetCurrentExpressionResultStorage, 0, NULL, [&]() { return getCurrentExpressionResultStorage(); });
	}

	zv::Val thisEnterAnonymousFunctionWithoutReflection(zend_object *closure, zval *callableParameters, zval *nativeCallableParameters)
	{
		zval args[3];
		ZVAL_OBJ(&args[0], closure);
		optionalArg(&args[1], callableParameters);
		optionalArg(&args[2], nativeCallableParameters);
		return thisCall(PT_LC("enteranonymousfunctionwithoutreflection"), msEnterAnonymousFunctionWithoutReflection, 3, args, [&]() {
			return enterAnonymousFunctionWithoutReflection(closure, callableParameters, nativeCallableParameters);
		});
	}

	zv::Val thisEnterArrowFunctionWithoutReflection(zend_object *arrowFunction, zval *callableParameters, zval *nativeCallableParameters)
	{
		zval args[3];
		ZVAL_OBJ(&args[0], arrowFunction);
		optionalArg(&args[1], callableParameters);
		optionalArg(&args[2], nativeCallableParameters);
		return thisCall(PT_LC("enterarrowfunctionwithoutreflection"), msEnterArrowFunctionWithoutReflection, 3, args, [&]() {
			return enterArrowFunctionWithoutReflection(arrowFunction, callableParameters, nativeCallableParameters);
		});
	}

	/* $this->assignVariable($name, $type, $nativeType, $certainty, $intertwinedPropagatedFrom) */
	zv::Val thisAssignVariable(zval *args)
	{
		return thisCall(PT_LC("assignvariable"), msAssignVariable, 5, args, [&]() {
			return assignVariable(Z_STR(args[0]), &args[1], &args[2], &args[3], &args[4], NULL);
		});
	}

	zv::Val thisAssignExpression(zval *expr, zval *type, zval *nativeType)
	{
		zv::Args args{expr, type, nativeType};
		return thisCall(PT_LC("assignexpression"), msAssignExpression, 3, args, [&]() { return assignExpression(Z_OBJ_P(expr), type, nativeType); });
	}

	zv::Val thisSpecifyExpressionType(zval *expr, zval *type, zval *nativeType, zval *certainty)
	{
		zv::Args args{expr, type, nativeType, certainty};
		return thisCall(PT_LC("specifyexpressiontype"), msSpecifyExpressionType, 4, args, [&]() { return specifyExpressionType(Z_OBJ_P(expr), type, nativeType, certainty); });
	}

	zv::Val thisApplySpecifiedTypes(zval *specifiedTypes)
	{
		return thisCall(PT_LC("applyspecifiedtypes"), msApplySpecifiedTypes, 1, specifiedTypes, [&]() { return applySpecifiedTypes(specifiedTypes); });
	}

	zv::Val thisInvalidateExpression(zval *expr, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, zval *writtenArrayKey = NULL)
	{
		zval args[6];
		ZVAL_COPY_VALUE(&args[0], expr);
		ZVAL_BOOL(&args[1], requireMoreCharacters);
		optionalArg(&args[2], invalidatingClass);
		ZVAL_BOOL(&args[3], keepPropertyFetches);
		ZVAL_NULL(&args[4]);
		optionalArg(&args[5], writtenArrayKey);
		return thisCall(PT_LC("invalidateexpression"), msInvalidateExpression, writtenArrayKey == NULL ? 4 : 6, args, [&]() {
			return invalidateExpression(expr, requireMoreCharacters, invalidatingClass, keepPropertyFetches, NULL, writtenArrayKey);
		});
	}

	/* }}} */

	/* {{{ twin 2560-3990: the anonymous- and arrow-function
	 * entries, the assignment / invalidation family and the specification
	 * machinery */

	/* {{{ foreign scope objects: the twin writes $scope = $this->a()->b(),
	 * so every call after the first runs on whatever the factory answered
	 * — any MutatingScope, a PHP twin under the differential prefix */

	/* a table property of another scope object: its own slot when the
	 * object is (a subclass of) the native class, resolved by name
	 * otherwise; NULL with an Error pending when it has no such property */
	[[nodiscard]] static zval *otherProp(zend_object *object, uint32_t nativeSlot, const char *name, size_t len)
	{
		if (EXPECTED(pt_ce_mutating_scope != NULL && instanceof_function(object->ce, pt_ce_mutating_scope))) return OBJ_PROP_NUM(object, nativeSlot);
		int32_t offset = pt_instance_prop_offset(object->ce, name, len);
		if (UNEXPECTED(offset < 0)) {
			zend_throw_error(NULL, "phpstan_turbo: %s has no property $%s", ZSTR_VAL(object->ce->name), name);
			return NULL;
		}
		return OBJ_PROP(object, (uint32_t) offset);
	}

	/* $other->services, deref'd; NULL with an Error pending */
	[[nodiscard]] static zval *otherServicesSlot(zend_object *object)
	{
		zval *services = otherProp(object, PT_MS_PROP_SERVICES, PT_LC("services"));
		if (UNEXPECTED(services == NULL)) return NULL;
		ZVAL_DEREF(services);
		return services;
	}

	/* $other->services-><name> of another scope object (see otherProp());
	 * NULL with an Error pending when it has no $services */
	[[nodiscard]] static zval *otherService(zend_object *object, uint32_t which)
	{
		zval *services = otherProp(object, PT_MS_PROP_SERVICES, PT_LC("services"));
		if (UNEXPECTED(services == NULL)) return NULL;
		ZVAL_DEREF(services);
		return pt_ms_service_of(services, which);
	}

	/* $other-><method>() answering a bool; false = pending exception */
	[[nodiscard]] static bool otherCallBool(zend_object *object, const char *lcname, size_t len, bool &out)
	{
		zv::Val result = pt_type_call(object, lcname, len, 0, NULL);
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	/* a private method of the twin on another scope object: the native body
	 * when the object is (a subclass of) the native class — private methods
	 * are never registered, so the engine would not find one there — the
	 * object's own method otherwise (the PHP twin under the prefix) */
	template <typename Direct>
	static zv::Val otherPrivate(zend_object *object, const char *lcname, size_t len, uint32_t argc, zval *argv, Direct direct)
	{
		if (EXPECTED(pt_ce_mutating_scope != NULL && instanceof_function(object->ce, pt_ce_mutating_scope))) {
			MutatingScope other(object);
			return direct(other);
		}
		return pt_type_call(object, lcname, len, argc, argv);
	}

	/* $other->getType($expr) / ->getNativeType($expr) */
	static zv::Val otherGetType(zend_object *object, zval *expr, bool native)
	{
		if (native) return pt_mutating_scope_get_native_type(object, expr);
		return pt_mutating_scope_get_type(object, expr);
	}

	/* }}} */

	/* {{{ the NodeFinder walks of these entries: findInstanceOf() collects
	 * every match in the same pre-order pt_find_first_recursive() visits,
	 * findFirst() stops at the first one */

	struct InstanceOfCtx
	{
		pt_find_ctx base;
		zend_class_entry *ce;
		zv::Arr *found;
	};

	static bool instanceOfCollector(zend_object *node, void *vctx)
	{
		InstanceOfCtx *ctx = (InstanceOfCtx *) vctx;
		if (instanceof_function(node->ce, ctx->ce)) {
			zval nodeZv;
			ZVAL_OBJ(&nodeZv, node);
			ctx->found->push(zv::Ref(&nodeZv));
		}
		return false;
	}

	/* (new NodeFinder())->findInstanceOf([$expr], $className) */
	static bool findInstancesOf(zend_object *expr, int classIdx, zv::Arr &out)
	{
		zend_class_entry *ce = pt_class(classIdx);
		if (UNEXPECTED(ce == NULL)) return false;
		InstanceOfCtx ctx;
		memset(&ctx, 0, sizeof(ctx));
		ctx.ce = ce;
		ctx.found = &out;
		pt_find_first_recursive(expr, instanceOfCollector, &ctx);
		return EXPECTED(!ctx.base.failed && EG(exception) == NULL);
	}

	struct StaticExprCtx
	{
		pt_find_ctx base;
		zend_class_entry *staticCall;
		zend_class_entry *staticPropertyFetch;
	};

	static bool staticExprMatcher(zend_object *node, void *vctx)
	{
		StaticExprCtx *ctx = (StaticExprCtx *) vctx;
		return instanceof_function(node->ce, ctx->staticCall) || instanceof_function(node->ce, ctx->staticPropertyFetch);
	}

	/* }}} */

	/** @api (twin 2560) */
	zv::Val enterAnonymousFunction(zend_object *closure, zval *callableParameters, zval *nativeCallableParameters)
	{
		zv::Val closureTypeResolver = containerGetByType(PT_LC("PHPStan\\Analyser\\ExprHandler\\Helper\\ClosureTypeResolver"));
		if (UNEXPECTED(closureTypeResolver.isUndef())) return zv::Val();
		zend_object *resolverObject = requireObject(closureTypeResolver, "getShallowClosureType");
		if (UNEXPECTED(resolverObject == NULL)) return zv::Val();
		zv::Val storage = thisGetCurrentExpressionResultStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		zval closureArg;
		ZVAL_OBJ(&closureArg, closure);
		zv::Val anonymousFunctionReflection = pt_closure_type_resolver_get_shallow_closure_type(closureTypeResolver.raw(), thisZval(), &closureArg, storage.raw());
		if (UNEXPECTED(anonymousFunctionReflection.isUndef())) return zv::Val();

		zv::Val scope = thisEnterAnonymousFunctionWithoutReflection(closure, callableParameters, nativeCallableParameters);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "isDeclareStrictTypes");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		return createForFunctionEntry(scopeObject, std::move(anonymousFunctionReflection), false);
	}

	/* the create() argument list enterAnonymousFunction() (2560) and
	 * enterArrowFunction() (2791) build out of the scope their
	 * *WithoutReflection() sibling answered — the arrow function keeps that
	 * scope's afterExtractCall and parentScope, the closure resets them */
	zv::Val createForFunctionEntry(zend_object *scopeObject, zv::Val anonymousFunctionReflection, bool fromArrowFunction)
	{
		CreateArgs a;
		zval *context = otherProp(scopeObject, PT_MS_PROP_CONTEXT, PT_LC("context"));
		zval *expressionTypes = otherProp(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		zval *nativeExpressionTypes = otherProp(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		zval *conditionalExpressions = otherProp(scopeObject, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		zval *inClosureBindScopeClasses = otherProp(scopeObject, PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, PT_LC("inClosureBindScopeClasses"));
		if (UNEXPECTED(context == NULL || expressionTypes == NULL || nativeExpressionTypes == NULL || conditionalExpressions == NULL || inClosureBindScopeClasses == NULL)) {
			return zv::Val();
		}
		a.set(CreateArgs::CONTEXT, zv::Ref(context));
		bool declareStrictTypes;
		if (UNEXPECTED(!otherCallBool(scopeObject, PT_LC("isdeclarestricttypes"), declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		PT_MS_ARG_CREATE(a, CreateArgs::FUNCTION, pt_type_call(scopeObject, PT_LC("getfunction"), 0, NULL));
		PT_MS_ARG_CREATE(a, CreateArgs::NAMESPACE_, pt_type_call(scopeObject, PT_LC("getnamespace"), 0, NULL));
		a.set(CreateArgs::EXPRESSION_TYPES, zv::Ref(expressionTypes));
		a.set(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Ref(nativeExpressionTypes));
		a.set(CreateArgs::CONDITIONAL_EXPRESSIONS, zv::Ref(conditionalExpressions));
		a.set(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, zv::Ref(inClosureBindScopeClasses));
		a.setOwned(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, std::move(anonymousFunctionReflection));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack") || !requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) {
			return zv::Val();
		}
		a.set(CreateArgs::IN_FUNCTION_CALLS_STACK, slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK));
		if (fromArrowFunction) {
			zval *afterExtractCall = otherProp(scopeObject, PT_MS_PROP_AFTER_EXTRACT_CALL, PT_LC("afterExtractCall"));
			zval *parentScope = otherProp(scopeObject, PT_MS_PROP_PARENT_SCOPE, PT_LC("parentScope"));
			if (UNEXPECTED(afterExtractCall == NULL || parentScope == NULL)) return zv::Val();
			a.set(CreateArgs::AFTER_EXTRACT_CALL, zv::Ref(afterExtractCall));
			a.set(CreateArgs::PARENT_SCOPE, zv::Ref(parentScope));
		} else {
			a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
			a.set(CreateArgs::PARENT_SCOPE, zv::Ref(thisZval()));
		}
		a.set(CreateArgs::NATIVE_TYPES_PROMOTED, slot(PT_MS_PROP_NATIVE_TYPES_PROMOTED));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return scopeFactoryCreate(a);
	}

	/* '$' . $name */
	static zend_string *dollarName(zend_string *name)
	{
		return zend_strpprintf(0, "$%s", ZSTR_VAL(name));
	}

	/* ExpressionTypeHolder::createYes($expr, $type) into $table[$key] */
	static void setHolder(zv::Arr &table, zend_string *key, zval *expr, zval *type, zend_long certainty)
	{
		zval holder;
		pt_holder_create(&holder, expr, type, certainty);
		table.set(key, zv::Val::adopt(holder));
	}

	/* the parameter tables of the anonymous- and arrow-function entries:
	 * $this->getFunctionType() narrowed by the callable parameter at $index
	 * where one is given; false = pending exception */
	[[nodiscard]] bool parameterTypes(zend_object *parameter, zval *callableParameters, zval *nativeCallableParameters, zend_long index, zv::Val &parameterType, zv::Val &nativeParameterType)
	{
		zv::Ref typeNode = nodeProp(parameter, PT_LC("type"));
		zv::Ref variadic = nodeProp(parameter, PT_LC("variadic"));
		if (UNEXPECTED(typeNode.raw() == NULL || variadic.raw() == NULL)) return false;
		zval parameterZv;
		ZVAL_OBJ(&parameterZv, parameter);
		bool isNullable;
		if (UNEXPECTED(!thisIsParameterValueNullable(&parameterZv, isNullable))) return false;
		parameterType = thisGetFunctionType(typeNode.deref().raw(), isNullable, zend_is_true(variadic.deref().raw()));
		if (UNEXPECTED(parameterType.isUndef())) return false;
		nativeParameterType = zv::Val::copyOf(parameterType.ref());
		if (callableParameters != NULL) {
			zv::Val callableType = getCallableParameterType(parameter, callableParameters, index);
			if (UNEXPECTED(callableType.isUndef())) return false;
			parameterType = intersectButNotNever(parameterType.raw(), callableType.raw());
			if (UNEXPECTED(parameterType.isUndef())) return false;
		}
		if (nativeCallableParameters != NULL) {
			zv::Val callableType = getCallableParameterType(parameter, nativeCallableParameters, index);
			if (UNEXPECTED(callableType.isUndef())) return false;
			nativeParameterType = intersectButNotNever(nativeParameterType.raw(), callableType.raw());
			if (UNEXPECTED(nativeParameterType.isUndef())) return false;
		}
		return true;
	}

	/* (twin 2596) */
	zv::Val enterAnonymousFunctionWithoutReflection(zend_object *closure, zval *callableParameters, zval *nativeCallableParameters)
	{
		zv::Arr expressionTypes = zv::Arr::create(0);
		zv::Arr nativeTypes = zv::Arr::create(0);

		zv::Ref params = nodeProp(closure, PT_LC("params"));
		if (UNEXPECTED(params.raw() == NULL)) return zv::Val();
		for (auto entry : zv::ArrRef(params.deref().raw())) {
			zv::Ref parameter = entry.value().deref();
			if (UNEXPECTED(!parameter.isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_string *name = parameterVariableName(parameter.asObject());
			if (UNEXPECTED(name == NULL)) return zv::Val();
			zv::Str key = zv::Str::adopt(dollarName(name));
			zv::Val parameterType, nativeParameterType;
			if (UNEXPECTED(!parameterTypes(parameter.asObject(), callableParameters, nativeCallableParameters, (zend_long) entry.indexKey(), parameterType, nativeParameterType))) {
				return zv::Val();
			}
			zv::Ref var = nodeProp(parameter.asObject(), PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
			setHolder(expressionTypes, key.get(), var.deref().raw(), parameterType.raw(), PT_TRI_YES);
			setHolder(nativeTypes, key.get(), var.deref().raw(), nativeParameterType.raw(), PT_TRI_YES);
		}

		zv::ScratchTable nonRefVariableNames(8);
		zv::ScratchTable useVariableNames(8);
		zval marker;
		ZVAL_TRUE(&marker);
		zv::Ref uses = nodeProp(closure, PT_LC("uses"));
		if (UNEXPECTED(uses.raw() == NULL)) return zv::Val();
		for (auto entry : zv::ArrRef(uses.deref().raw())) {
			zv::Ref use = entry.value().deref();
			if (UNEXPECTED(!use.isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zv::Ref var = nodeProp(use.asObject(), PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
			if (UNEXPECTED(!var.deref().isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zv::Ref nameRef = nodeProp(var.deref().asObject(), PT_LC("name"));
			if (UNEXPECTED(nameRef.raw() == NULL)) return zv::Val();
			if (UNEXPECTED(!nameRef.deref().isString())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_string *variableName = nameRef.deref().asString();
			zv::Str key = zv::Str::adopt(dollarName(variableName));
			zend_symtable_update(useVariableNames.table(), key.get(), &marker);

			zv::Ref byRef = nodeProp(use.asObject(), PT_LC("byRef"));
			if (UNEXPECTED(byRef.raw() == NULL)) return zv::Val();
			if (zend_is_true(byRef.deref().raw())) {
				zval mixedZv;
				if (UNEXPECTED(!pt_mixed_type_new(&mixedZv))) return zv::Val();
				zv::Val mixedType = zv::Val::adopt(mixedZv);
				zval holderZv;
				pt_holder_create(&holderZv, var.deref().raw(), mixedType.raw(), PT_TRI_YES);
				zv::Val holder = zv::Val::adopt(holderZv);
				expressionTypes.set(key.get(), zv::Val::copyOf(holder.ref()));
				nativeTypes.set(key.get(), std::move(holder));
				continue;
			}
			zend_symtable_update(nonRefVariableNames.table(), variableName, &marker);

			zval nameZv;
			ZVAL_STR(&nameZv, variableName);
			zv::Val variableType, variableNativeType;
			zv::Val has = thisHasVariableType(&nameZv);
			if (UNEXPECTED(has.isUndef())) return zv::Val();
			zend_long certainty = pt_type_trinary_value(has.raw());
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			if (certainty == PT_TRI_NO) {
				zval errorZv;
				if (UNEXPECTED(!pt_error_type_new(&errorZv))) return zv::Val();
				variableType = zv::Val::adopt(errorZv);
				zval nativeErrorZv;
				if (UNEXPECTED(!pt_error_type_new(&nativeErrorZv))) return zv::Val();
				variableNativeType = zv::Val::adopt(nativeErrorZv);
			} else {
				variableType = thisGetVariableType(&nameZv);
				if (UNEXPECTED(variableType.isUndef())) return zv::Val();
				/* a plain variable read is scope state — never priced via
				 * the node, which may not have been processed yet */
				zv::Val nativeScope = thisDoNotTreatPhpDocTypesAsCertain();
				if (UNEXPECTED(nativeScope.isUndef())) return zv::Val();
				zend_object *nativeScopeObject = requireObject(nativeScope, "hasVariableType");
				if (UNEXPECTED(nativeScopeObject == NULL)) return zv::Val();
				zv::Val nativeHas = pt_type_call(nativeScopeObject, PT_LC("hasvariabletype"), 1, &nameZv);
				if (UNEXPECTED(nativeHas.isUndef())) return zv::Val();
				zend_long nativeCertainty = pt_type_trinary_value(nativeHas.raw());
				if (UNEXPECTED(nativeCertainty < 0)) return zv::Val();
				if (nativeCertainty == PT_TRI_NO) {
					zval errorZv;
					if (UNEXPECTED(!pt_error_type_new(&errorZv))) return zv::Val();
					variableNativeType = zv::Val::adopt(errorZv);
				} else {
					variableNativeType = pt_type_call(nativeScopeObject, PT_LC("getvariabletype"), 1, &nameZv);
					if (UNEXPECTED(variableNativeType.isUndef())) return zv::Val();
				}
			}
			setHolder(expressionTypes, key.get(), var.deref().raw(), variableType.raw(), PT_TRI_YES);
			setHolder(nativeTypes, key.get(), var.deref().raw(), variableNativeType.raw(), PT_TRI_YES);
		}

		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		zv::Val nonStaticExpressions = invalidateStaticExpressions(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()));
		if (UNEXPECTED(nonStaticExpressions.isUndef())) return zv::Val();
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *intertwinedCe = pt_class(PT_CLASS_INTERTWINED_VAR);
		if (UNEXPECTED(variableCe == NULL || intertwinedCe == NULL)) return zv::Val();
		for (auto entry : zv::ArrRef(nonStaticExpressions.raw())) {
			zend_string *exprString = entry.stringKeyOrNull();
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			if (UNEXPECTED(!expr.ref().isObject())) {
				zend_throw_error(NULL, "phpstan_turbo: ExpressionTypeHolder::getExpr() must return an object");
				return zv::Val();
			}
			// variables used by value are copies, without the references between the originals
			if (instanceof_function(expr.ref().asObject()->ce, variableCe) || instanceof_function(expr.ref().asObject()->ce, intertwinedCe)) continue;
			zv::Arr variables = zv::Arr::create(0);
			if (UNEXPECTED(!findInstancesOf(expr.ref().asObject(), PT_CLASS_VARIABLE, variables))) return zv::Val();
			if (zend_hash_num_elements(variables.table()) == 0) {
				bool unchangeable;
				if (UNEXPECTED(!expressionTypeIsUnchangeable(entry.value(), unchangeable))) return zv::Val();
				if (!unchangeable) continue;
			}
			bool skip = false;
			for (auto variableEntry : variables.arrRef()) {
				zv::Ref variableName = nodeProp(Z_OBJ_P(variableEntry.value().raw()), PT_LC("name"));
				if (UNEXPECTED(variableName.raw() == NULL)) return zv::Val();
				if (!variableName.deref().isString()
					|| !zend_hash_exists(nonRefVariableNames.table(), variableName.deref().asString())) {
					skip = true;
					break;
				}
			}
			if (skip) continue;
			if (exprString == NULL) continue;
			expressionTypes.set(exprString, zv::Val::copyOf(entry.value().deref()));
		}

		zval thisNameZv;
		ZVAL_STR(&thisNameZv, ZSTR_KNOWN(ZEND_STR_THIS));
		zv::Val hasThis = thisHasVariableType(&thisNameZv);
		if (UNEXPECTED(hasThis.isUndef())) return zv::Val();
		zend_long thisCertainty = pt_type_trinary_value(hasThis.raw());
		if (UNEXPECTED(thisCertainty < 0)) return zv::Val();
		zv::Ref isStatic = nodeProp(closure, PT_LC("static"));
		if (UNEXPECTED(isStatic.raw() == NULL)) return zv::Val();
		if (thisCertainty == PT_TRI_YES && !zend_is_true(isStatic.deref().raw())) {
			zv::Val node = newVariable(PT_LC("this"));
			if (UNEXPECTED(node.isUndef())) return zv::Val();
			zv::Val type = thisGetType(node.raw());
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			zv::Val nativeType = thisGetNativeType(node.raw());
			if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
			zv::Str thisKey = zv::Str::adopt(zend_string_init(PT_LC("$this"), 0));
			setHolder(expressionTypes, thisKey.get(), node.raw(), type.raw(), PT_TRI_YES);
			setHolder(nativeTypes, thisKey.get(), node.raw(), nativeType.raw(), PT_TRI_YES);

			for (auto entry : zv::ArrRef(nonStaticExpressions.raw())) {
				zend_string *exprString = entry.stringKeyOrNull();
				if (exprString == NULL) continue;
				zv::Val expr = holderExpr(entry.value());
				if (UNEXPECTED(expr.isUndef())) return zv::Val();
				bool isPropertyFetch;
				if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_PROPERTY_FETCH, isPropertyFetch))) return zv::Val();
				if (!isPropertyFetch) continue;
				/* properties of $this, readonly or not; ClosureProcessor forgets
				 * the mutable ones when the closure may run later */
				bool onThis;
				if (UNEXPECTED(!isPropertyFetchOnThis(Z_OBJ_P(expr.raw()), onThis))) return zv::Val();
				if (!onThis) continue;
				expressionTypes.set(exprString, zv::Val::copyOf(entry.value().deref()));
			}
		}

		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return zv::Val();
		zv::Arr filteredConditionalExpressions = zv::Arr::create(0);
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw())) {
			zend_string *conditionalExprString = entry.stringKeyOrNull();
			if (conditionalExprString == NULL || !zend_hash_exists(useVariableNames.table(), conditionalExprString)) continue;
			zv::Arr filteredHolders = zv::Arr::create(0);
			for (auto holderEntry : zv::ArrRef(entry.value().deref().raw())) {
				if (UNEXPECTED(!holderEntry.value().deref().isObject())) {
					zend_throw_error(NULL, "Call to a member function getConditionExpressionTypeHolders() on %s", zend_zval_value_name(holderEntry.value().deref().raw()));
					return zv::Val();
				}
				zv::Val conditionHolders = pt_type_call(holderEntry.value().deref().asObject(), PT_LC("getconditionexpressiontypeholders"), 0, NULL);
				if (UNEXPECTED(conditionHolders.isUndef())) return zv::Val();
				bool allUsed = true;
				for (auto conditionEntry : zv::ArrRef(conditionHolders.raw())) {
					zend_string *holderExprString = conditionEntry.stringKeyOrNull();
					if (holderExprString == NULL || !zend_hash_exists(useVariableNames.table(), holderExprString)) {
						allUsed = false;
						break;
					}
				}
				if (!allUsed) continue;
				zval copy;
				ZVAL_COPY(&copy, holderEntry.value().deref().raw());
				pt_ht_update(filteredHolders.table(), holderEntry.stringKeyOrNull(), holderEntry.indexKey(), &copy);
			}
			if (zend_hash_num_elements(filteredHolders.table()) == 0) continue;
			filteredConditionalExpressions.set(conditionalExprString, zv::Val(std::move(filteredHolders)));
		}

		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		zv::Val constantTypes = getConstantTypes();
		if (UNEXPECTED(constantTypes.isUndef())) return zv::Val();
		PT_MS_ARG_CREATE(a, CreateArgs::EXPRESSION_TYPES, arrayMerge(Z_ARRVAL_P(constantTypes.raw()), expressionTypes.table()));
		zv::Val nativeConstantTypes = getNativeConstantTypes();
		if (UNEXPECTED(nativeConstantTypes.isUndef())) return zv::Val();
		PT_MS_ARG_CREATE(a, CreateArgs::NATIVE_EXPRESSION_TYPES, arrayMerge(Z_ARRVAL_P(nativeConstantTypes.raw()), nativeTypes.table()));
		a.setOwned(CreateArgs::CONDITIONAL_EXPRESSIONS, zv::Val(std::move(filteredConditionalExpressions)));
		zval closureTypeZv;
		if (UNEXPECTED(!pt_closure_type_new(&closureTypeZv))) return zv::Val();
		a.setOwned(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, zv::Val::adopt(closureTypeZv));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.setBool(CreateArgs::AFTER_EXTRACT_CALL, false);
		a.set(CreateArgs::PARENT_SCOPE, zv::Ref(thisZval()));
		return scopeFactoryCreate(a);
	}

	/* Mirrors forgetMutablePropertyFetches() */
	zv::Val forgetMutablePropertyFetches()
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		PT_MS_ARG_CREATE(a, CreateArgs::EXPRESSION_TYPES, invalidateMutablePropertyFetches(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw())));
		PT_MS_ARG_CREATE(a, CreateArgs::NATIVE_EXPRESSION_TYPES, invalidateMutablePropertyFetches(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw())));
		PT_MS_ARG_CREATE(a, CreateArgs::CONDITIONAL_EXPRESSIONS, invalidateMutablePropertyFetchConditionalExpressions(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw())));
		return scopeFactoryCreate(a);
	}

	struct MutablePropertyFetchCtx
	{
		pt_find_ctx base;
		MutatingScope *scope;
		zend_class_entry *propertyFetch;
		zend_class_entry *nullsafePropertyFetch;
	};

	static bool mutablePropertyFetchMatcher(zend_object *node, void *vctx)
	{
		MutablePropertyFetchCtx *ctx = (MutablePropertyFetchCtx *) vctx;
		if (ctx->base.failed) return false;
		if (instanceof_function(node->ce, ctx->nullsafePropertyFetch)) return true;
		if (!instanceof_function(node->ce, ctx->propertyFetch)) return false;
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		bool readonly;
		if (UNEXPECTED(!ctx->scope->thisIsReadonlyPropertyFetch(&nodeZv, false, readonly))) {
			ctx->base.failed = true;
			return false;
		}
		return !readonly;
	}

	/* private containsMutablePropertyFetch(); false = pending exception */
	[[nodiscard]] bool containsMutablePropertyFetch(zend_object *expr, bool &out)
	{
		MutablePropertyFetchCtx ctx;
		memset(&ctx, 0, sizeof(ctx));
		ctx.scope = this;
		ctx.propertyFetch = pt_class(PT_CLASS_PROPERTY_FETCH);
		ctx.nullsafePropertyFetch = pt_class(PT_CLASS_NULLSAFE_PROPERTY_FETCH);
		if (UNEXPECTED(ctx.propertyFetch == NULL || ctx.nullsafePropertyFetch == NULL)) return false;
		zend_object *found = pt_find_first_recursive(expr, mutablePropertyFetchMatcher, &ctx);
		if (UNEXPECTED(ctx.base.failed)) return false;
		out = found != NULL;
		return true;
	}

	/* private invalidateMutablePropertyFetches() */
	zv::Val invalidateMutablePropertyFetches(HashTable *expressionTypes)
	{
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(variableCe == NULL)) return zv::Val();
		zv::Arr filtered = zv::Arr::create(zend_hash_num_elements(expressionTypes));
		for (auto entry : zv::TableRef(expressionTypes)) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			if (UNEXPECTED(!expr.ref().isObject())) {
				zend_throw_error(NULL, "phpstan_turbo: ExpressionTypeHolder::getExpr() must return an object");
				return zv::Val();
			}
			if (!instanceof_function(expr.ref().asObject()->ce, variableCe)) {
				bool mutable_;
				if (UNEXPECTED(!containsMutablePropertyFetch(expr.ref().asObject(), mutable_))) return zv::Val();
				if (mutable_) continue;
			}
			zval copy;
			ZVAL_COPY(&copy, entry.value().deref().raw());
			pt_ht_update(filtered.table(), entry.stringKeyOrNull(), entry.indexKey(), &copy);
		}
		return zv::Val(std::move(filtered));
	}

	/* whether the holder's expression contains a mutable property fetch;
	 * false = pending exception */
	[[nodiscard]] bool holderContainsMutablePropertyFetch(zv::Ref holder, bool &out)
	{
		zv::Val expr = holderExpr(holder);
		if (UNEXPECTED(expr.isUndef())) return false;
		if (UNEXPECTED(!expr.ref().isObject())) {
			zend_throw_error(NULL, "phpstan_turbo: ExpressionTypeHolder::getExpr() must return an object");
			return false;
		}
		return containsMutablePropertyFetch(expr.ref().asObject(), out);
	}

	/* private invalidateMutablePropertyFetchConditionalExpressions() */
	zv::Val invalidateMutablePropertyFetchConditionalExpressions(HashTable *conditionalExpressions)
	{
		zv::Arr filtered = zv::Arr::create(0);
		for (auto entry : zv::TableRef(conditionalExpressions)) {
			zv::Arr filteredHolders = zv::Arr::create(0);
			for (auto holderEntry : zv::ArrRef(entry.value().deref().raw())) {
				zv::Ref holder = holderEntry.value().deref();
				if (UNEXPECTED(!holder.isObject())) {
					zend_throw_error(NULL, "Call to a member function getTypeHolder() on %s", zend_zval_value_name(holder.raw()));
					return zv::Val();
				}
				zv::Val typeHolder = pt_type_call(holder.asObject(), PT_LC("gettypeholder"), 0, NULL);
				if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				bool mutable_;
				if (UNEXPECTED(!holderContainsMutablePropertyFetch(typeHolder.ref(), mutable_))) return zv::Val();
				if (mutable_) continue;
				zv::Val conditionHolders = pt_type_call(holder.asObject(), PT_LC("getconditionexpressiontypeholders"), 0, NULL);
				if (UNEXPECTED(conditionHolders.isUndef())) return zv::Val();
				bool skip = false;
				for (auto conditionEntry : zv::ArrRef(conditionHolders.raw())) {
					if (UNEXPECTED(!holderContainsMutablePropertyFetch(conditionEntry.value(), mutable_))) return zv::Val();
					if (mutable_) {
						skip = true;
						break;
					}
				}
				if (skip) continue;
				zval copy;
				ZVAL_COPY(&copy, holder.raw());
				pt_ht_update(filteredHolders.table(), holderEntry.stringKeyOrNull(), holderEntry.indexKey(), &copy);
			}
			zend_string *exprString = entry.stringKeyOrNull();
			if (exprString == NULL || zend_hash_num_elements(filteredHolders.table()) == 0) continue;
			filtered.set(exprString, zv::Val(std::move(filteredHolders)));
		}
		return zv::Val(std::move(filtered));
	}

	/* private (twin 2741); false = pending exception */
	[[nodiscard]] bool expressionTypeIsUnchangeable(zv::Ref typeHolder, bool &out)
	{
		out = false;
		zv::Val expr = holderExpr(typeHolder);
		if (UNEXPECTED(expr.isUndef())) return false;
		bool isFuncCall;
		if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_FUNC_CALL, isFuncCall))) return false;
		if (!isFuncCall) return true;
		zend_object *call = expr.ref().asObject();
		bool firstClassCallable;
		if (UNEXPECTED(!pt_call_like_is_partial_function_application(call, firstClassCallable))) return false;
		if (firstClassCallable) return true;
		zv::Ref name = nodeProp(call, PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return false;
		bool isFullyQualified;
		if (UNEXPECTED(!isInstance(name.deref(), PT_CLASS_FULLY_QUALIFIED, isFullyQualified))) return false;
		if (!isFullyQualified) return true;
		zv::Val lower = pt_name_node_to_lower_string(name.deref().raw());
		if (UNEXPECTED(lower.isUndef())) return false;
		static const char *const existenceChecks[] = {
			"class_exists", "interface_exists", "trait_exists", "enum_exists", "function_exists",
		};
		bool isExistenceCheck = false;
		if (lower.ref().isString()) {
			for (const char *candidate : existenceChecks) {
				if (zend_string_equals_cstr(lower.ref().asString(), candidate, strlen(candidate))) {
					isExistenceCheck = true;
					break;
				}
			}
		}
		if (!isExistenceCheck) return true;
		zv::Val argsHold;
		zval *args = pt_call_like_args(call, argsHold);
		if (UNEXPECTED(args == NULL)) return false;
		zval *firstArg = zend_hash_index_find(Z_ARRVAL_P(args), 0);
		if (firstArg == NULL || Z_TYPE_P(firstArg) == IS_NULL) return true;
		zv::Ref value = nodeProp(Z_OBJ_P(firstArg), PT_LC("value"));
		if (UNEXPECTED(value.raw() == NULL)) return false;
		if (UNEXPECTED(!value.deref().isObject())) {
			zend_type_error("PHPStan\\Analyser\\MutatingScope::getScopeStateType(): Argument #1 ($expr) must be of type PhpParser\\Node\\Expr, %s given", zend_zval_value_name(value.deref().raw()));
			return false;
		}
		zv::Val argType = getScopeStateType(value.deref().asObject());
		if (UNEXPECTED(argType.isUndef())) return false;
		if (UNEXPECTED(!argType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getConstantStrings() on %s", zend_zval_value_name(argType.raw()));
			return false;
		}
		zv::Val constantStrings = pt_type_call(argType.ref().asObject(), PT_LC("getconstantstrings"), 0, NULL);
		if (UNEXPECTED(constantStrings.isUndef())) return false;
		if (Z_TYPE_P(constantStrings.raw()) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(constantStrings.raw())) != 1) return true;
		zv::Val type = holderType(typeHolder);
		if (UNEXPECTED(type.isUndef())) return false;
		if (UNEXPECTED(!type.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function isTrue() on %s", zend_zval_value_name(type.raw()));
			return false;
		}
		zv::Val isTrue = pt_type_call(type.ref().asObject(), PT_LC("istrue"), 0, NULL);
		if (UNEXPECTED(isTrue.isUndef())) return false;
		out = pt_type_trinary_value(isTrue.raw()) == PT_TRI_YES;
		return EXPECTED(EG(exception) == NULL);
	}

	/* private (twin 2769) */
	zv::Val invalidateStaticExpressions(HashTable *expressionTypes)
	{
		StaticExprCtx ctx;
		memset(&ctx, 0, sizeof(ctx));
		ctx.staticCall = pt_class(PT_CLASS_STATIC_CALL);
		ctx.staticPropertyFetch = pt_class(PT_CLASS_STATIC_PROPERTY_FETCH);
		if (UNEXPECTED(ctx.staticCall == NULL || ctx.staticPropertyFetch == NULL)) return zv::Val();
		zv::Arr filtered = zv::Arr::create(zend_hash_num_elements(expressionTypes));
		for (auto entry : zv::TableRef(expressionTypes)) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			if (UNEXPECTED(!expr.ref().isObject())) {
				zend_throw_error(NULL, "phpstan_turbo: ExpressionTypeHolder::getExpr() must return an object");
				return zv::Val();
			}
			ctx.base.failed = false;
			zend_object *staticExpression = pt_find_first_recursive(expr.ref().asObject(), staticExprMatcher, &ctx);
			if (UNEXPECTED(ctx.base.failed)) return zv::Val();
			if (staticExpression != NULL) continue;
			zval copy;
			ZVAL_COPY(&copy, entry.value().deref().raw());
			pt_ht_update(filtered.table(), entry.stringKeyOrNull(), entry.indexKey(), &copy);
		}
		return zv::Val(std::move(filtered));
	}

	/** @api (twin 2791) */
	zv::Val enterArrowFunction(zend_object *arrowFunction, zval *callableParameters, zval *nativeCallableParameters)
	{
		zv::Val closureTypeResolver = containerGetByType(PT_LC("PHPStan\\Analyser\\ExprHandler\\Helper\\ClosureTypeResolver"));
		if (UNEXPECTED(closureTypeResolver.isUndef())) return zv::Val();
		zend_object *resolverObject = requireObject(closureTypeResolver, "getShallowClosureType");
		if (UNEXPECTED(resolverObject == NULL)) return zv::Val();
		zv::Val storage = thisGetCurrentExpressionResultStorage();
		if (UNEXPECTED(storage.isUndef())) return zv::Val();
		zval arrowFunctionArg;
		ZVAL_OBJ(&arrowFunctionArg, arrowFunction);
		zv::Val anonymousFunctionReflection = pt_closure_type_resolver_get_shallow_closure_type(closureTypeResolver.raw(), thisZval(), &arrowFunctionArg, storage.raw());
		if (UNEXPECTED(anonymousFunctionReflection.isUndef())) return zv::Val();

		zv::Val scope = thisEnterArrowFunctionWithoutReflection(arrowFunction, callableParameters, nativeCallableParameters);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "isDeclareStrictTypes");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		return createForFunctionEntry(scopeObject, std::move(anonymousFunctionReflection), true);
	}

	/* (twin 2823) */
	zv::Val enterArrowFunctionWithoutReflection(zend_object *arrowFunction, zval *callableParameters, zval *nativeCallableParameters)
	{
		zv::Val arrowFunctionScope = withoutVariableReferences();
		if (UNEXPECTED(arrowFunctionScope.isUndef())) return zv::Val();
		zv::Ref params = nodeProp(arrowFunction, PT_LC("params"));
		if (UNEXPECTED(params.raw() == NULL)) return zv::Val();
		for (auto entry : zv::ArrRef(params.deref().raw())) {
			zv::Ref parameter = entry.value().deref();
			if (UNEXPECTED(!parameter.isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zv::Val parameterType, nativeParameterType;
			if (UNEXPECTED(!parameterTypes(parameter.asObject(), callableParameters, nativeCallableParameters, (zend_long) entry.indexKey(), parameterType, nativeParameterType))) {
				return zv::Val();
			}
			zend_string *name = parameterVariableName(parameter.asObject());
			if (UNEXPECTED(name == NULL)) return zv::Val();
			zval assignArgs[5];
			ZVAL_STR(&assignArgs[0], name);
			ZVAL_COPY_VALUE(&assignArgs[1], parameterType.raw());
			ZVAL_COPY_VALUE(&assignArgs[2], nativeParameterType.raw());
			ZVAL_COPY_VALUE(&assignArgs[3], pt_trinary_singleton(PT_TRI_YES));
			ZVAL_EMPTY_ARRAY(&assignArgs[4]);
			zend_object *scopeObject = requireObject(arrowFunctionScope, "assignVariable");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			arrowFunctionScope = pt_type_call(scopeObject, PT_LC("assignvariable"), 5, assignArgs);
			if (UNEXPECTED(arrowFunctionScope.isUndef())) return zv::Val();
		}

		zv::Ref isStatic = nodeProp(arrowFunction, PT_LC("static"));
		if (UNEXPECTED(isStatic.raw() == NULL)) return zv::Val();
		if (zend_is_true(isStatic.deref().raw())) {
			zv::Val thisVariable = newVariable(PT_LC("this"));
			if (UNEXPECTED(thisVariable.isUndef())) return zv::Val();
			zend_object *scopeObject = requireObject(arrowFunctionScope, "invalidateExpression");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			arrowFunctionScope = pt_type_call(scopeObject, PT_LC("invalidateexpression"), 1, thisVariable.raw());
			if (UNEXPECTED(arrowFunctionScope.isUndef())) return zv::Val();
		}

		zend_object *scopeObject = requireObject(arrowFunctionScope, "getFunction");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zval *context = otherProp(scopeObject, PT_MS_PROP_CONTEXT, PT_LC("context"));
		zval *scopeExpressionTypes = otherProp(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		zval *scopeNativeExpressionTypes = otherProp(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		zval *scopeConditionalExpressions = otherProp(scopeObject, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		zval *scopeInClosureBindScopeClasses = otherProp(scopeObject, PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, PT_LC("inClosureBindScopeClasses"));
		zval *scopeAfterExtractCall = otherProp(scopeObject, PT_MS_PROP_AFTER_EXTRACT_CALL, PT_LC("afterExtractCall"));
		zval *scopeParentScope = otherProp(scopeObject, PT_MS_PROP_PARENT_SCOPE, PT_LC("parentScope"));
		if (UNEXPECTED(context == NULL || scopeExpressionTypes == NULL || scopeNativeExpressionTypes == NULL
			|| scopeConditionalExpressions == NULL || scopeInClosureBindScopeClasses == NULL
			|| scopeAfterExtractCall == NULL || scopeParentScope == NULL)) {
			return zv::Val();
		}

		CreateArgs a;
		a.set(CreateArgs::CONTEXT, zv::Ref(context));
		bool declareStrictTypes;
		if (UNEXPECTED(!thisIsDeclareStrictTypes(declareStrictTypes))) return zv::Val();
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		PT_MS_ARG_CREATE(a, CreateArgs::FUNCTION, pt_type_call(scopeObject, PT_LC("getfunction"), 0, NULL));
		PT_MS_ARG_CREATE(a, CreateArgs::NAMESPACE_, pt_type_call(scopeObject, PT_LC("getnamespace"), 0, NULL));
		zv::Val expressionTypes = invalidateStaticExpressions(Z_ARRVAL_P(scopeExpressionTypes));
		if (UNEXPECTED(expressionTypes.isUndef())) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, std::move(expressionTypes));
		a.set(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Ref(scopeNativeExpressionTypes));
		a.set(CreateArgs::CONDITIONAL_EXPRESSIONS, zv::Ref(scopeConditionalExpressions));
		a.set(CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, zv::Ref(scopeInClosureBindScopeClasses));
		zval closureTypeZv;
		if (UNEXPECTED(!pt_closure_type_new(&closureTypeZv))) return zv::Val();
		a.setOwned(CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, zv::Val::adopt(closureTypeZv));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, true);
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		a.set(CreateArgs::AFTER_EXTRACT_CALL, zv::Ref(scopeAfterExtractCall));
		a.set(CreateArgs::PARENT_SCOPE, zv::Ref(scopeParentScope));
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, "templateArgumentConstraints"))) return zv::Val();
		a.set(CreateArgs::NATIVE_TYPES_PROMOTED, slot(PT_MS_PROP_NATIVE_TYPES_PROMOTED));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_FRAME, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME));
		a.set(CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, slot(PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS));
		return scopeFactoryCreate(a);
	}

	/* the last value of a list, NULL for an empty one (array_last()) */
	static zval *arrayLast(HashTable *table)
	{
		zval *last = NULL;
		for (auto entry : zv::TableRef(table)) {
			last = entry.value().deref().raw();
		}
		return last;
	}

	/* $parameter->getType() of a ParameterReflection; UNDEF = pending exception */
	static zv::Val parameterReflectionType(zval *parameter)
	{
		if (UNEXPECTED(Z_TYPE_P(parameter) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getType() on %s", zend_zval_value_name(parameter));
			return zv::Val();
		}
		return pt_type_call(Z_OBJ_P(parameter), PT_LC("gettype"), 0, NULL);
	}

	/* $parameter->isVariadic(); false with an exception pending on failure */
	[[nodiscard]] static bool parameterReflectionIsVariadic(zval *parameter, bool &out)
	{
		if (UNEXPECTED(Z_TYPE_P(parameter) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isVariadic() on %s", zend_zval_value_name(parameter));
			return false;
		}
		return otherCallBool(Z_OBJ_P(parameter), PT_LC("isvariadic"), out);
	}

	/* private (twin 2921) */
	zv::Val getCallableParameterType(zend_object *parameter, zval *callableParameters, zend_long index)
	{
		zv::Ref variadic = nodeProp(parameter, PT_LC("variadic"));
		if (UNEXPECTED(variadic.raw() == NULL)) return zv::Val();
		if (zend_is_true(variadic.deref().raw())) return buildVariadicArrayTypeFromCallableParameters(callableParameters, index);
		HashTable *parameters = Z_ARRVAL_P(callableParameters);
		zval *atIndex = zend_hash_index_find(parameters, (zend_ulong) index);
		if (atIndex != NULL && Z_TYPE_P(atIndex) != IS_NULL) return parameterReflectionType(atIndex);
		if (zend_hash_num_elements(parameters) != 0) {
			zval *lastParameter = arrayLast(parameters);
			bool isVariadic;
			if (UNEXPECTED(!parameterReflectionIsVariadic(lastParameter, isVariadic))) return zv::Val();
			if (isVariadic) return parameterReflectionType(lastParameter);
		}
		zval mixedZv;
		if (UNEXPECTED(!pt_mixed_type_new(&mixedZv))) return zv::Val();
		return zv::Val::adopt(mixedZv);
	}

	/* private (twin 2946) */
	zv::Val buildVariadicArrayTypeFromCallableParameters(zval *callableParameters, zend_long startIndex)
	{
		HashTable *parameters = Z_ARRVAL_P(callableParameters);
		uint32_t count = zend_hash_num_elements(parameters);
		zv::Arr elementTypes = zv::Arr::create(0);
		for (zend_long j = startIndex; j < (zend_long) count; j++) {
			zval *parameter = zend_hash_index_find(parameters, (zend_ulong) j);
			if (parameter == NULL) {
				zend_error(E_WARNING, "Undefined array key " ZEND_LONG_FMT, j);
				if (UNEXPECTED(EG(exception))) return zv::Val();
			}
			zval nullZv;
			ZVAL_NULL(&nullZv);
			zval *entry = parameter == NULL ? &nullZv : parameter;
			zv::Val type = parameterReflectionType(entry);
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			elementTypes.push(std::move(type));
			bool isVariadic;
			if (UNEXPECTED(!parameterReflectionIsVariadic(entry, isVariadic))) return zv::Val();
			if (isVariadic) break;
		}

		if (zend_hash_num_elements(elementTypes.table()) == 0 && count > 0) {
			zval *lastParameter = arrayLast(parameters);
			bool isVariadic;
			if (UNEXPECTED(!parameterReflectionIsVariadic(lastParameter, isVariadic))) return zv::Val();
			if (isVariadic) {
				zv::Val type = parameterReflectionType(lastParameter);
				if (UNEXPECTED(type.isUndef())) return zv::Val();
				elementTypes.push(std::move(type));
			}
		}

		if (zend_hash_num_elements(elementTypes.table()) == 0) {
			zval mixedZv;
			if (UNEXPECTED(!pt_mixed_type_new(&mixedZv))) return zv::Val();
			return zv::Val::adopt(mixedZv);
		}

		uint32_t elementCount = zend_hash_num_elements(elementTypes.table());
		ALLOCA_FLAG(useHeap)
		zval *unionArgv = (zval *) do_alloca(sizeof(zval) * elementCount, useHeap);
		uint32_t i = 0;
		for (auto entry : elementTypes.arrRef()) {
			ZVAL_COPY_VALUE(&unionArgv[i++], entry.value().deref().raw());
		}
		zv::Val elementType = pt_type_combinator_union(elementCount, unionArgv);
		free_alloca(unionArgv, useHeap);
		if (UNEXPECTED(elementType.isUndef())) return zv::Val();
		bool supportsNamedArguments;
		if (UNEXPECTED(!phpVersionSupportsNamedArguments(supportsNamedArguments))) return zv::Val();
		return variadicArrayType(elementType.raw(), supportsNamedArguments);
	}

	/** @api (twin 2977, static) */
	static zv::Val intersectButNotNever(zval *nativeType, zval *inferredType)
	{
		if (UNEXPECTED(Z_TYPE_P(nativeType) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isSuperTypeOf() on %s", zend_zval_value_name(nativeType));
			return zv::Val();
		}
		zv::Val isSuperType = pt_type_op(Z_OBJ_P(nativeType), PT_OP_IS_SUPER_TYPE_OF, 1, inferredType);
		if (UNEXPECTED(isSuperType.isUndef())) return zv::Val();
		if (UNEXPECTED(!isSuperType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function no() on %s", zend_zval_value_name(isSuperType.raw()));
			return zv::Val();
		}
		bool no;
		if (UNEXPECTED(!resultNo(isSuperType.ref().asObject(), no))) return zv::Val();
		if (no) return zv::Val::copyOf(zv::Ref(nativeType));

		// the inferred type is kept also when it holds the native type, as Foo<*>
		// holds the raw Foo, because it says more - unless the two merge into one
		// type, as an explicit mixed wins over an implicit one
		bool yes;
		if (UNEXPECTED(!resultYes(isSuperType.ref().asObject(), yes))) return zv::Val();
		zv::Val result;
		if (yes) {
			if (UNEXPECTED(Z_TYPE_P(inferredType) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function tryIntersect() on %s", zend_zval_value_name(inferredType));
				return zv::Val();
			}
			result = pt_type_call(Z_OBJ_P(inferredType), PT_LC("tryintersect"), 1, nativeType);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			if (result.isNull()) {
				result = pt_type_call(Z_OBJ_P(nativeType), PT_LC("tryintersect"), 1, inferredType);
				if (UNEXPECTED(result.isUndef())) return zv::Val();
				if (result.isNull()) result = zv::Val::copyOf(zv::Ref(inferredType));
			}
		} else {
			zv::Args args{nativeType, inferredType};
			result = pt_type_combinator_intersect(2, args);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
		}
		// the inferred type says no value is ever produced - the native
		// type's nullability must not resurrect one
		if (zv::Ref(result.raw()).instanceOf(pt_ce_never_type)) return result;
		bool containsNull;
		if (UNEXPECTED(!pt_type_combinator_contains_null(nativeType, containsNull))) return zv::Val();
		if (containsNull) return pt_type_combinator_add_null(result.raw());
		return result;
	}

	/* (twin 2991) */
	zv::Val enterMatch(zend_object *expr, zval *condType, zval *condNativeType)
	{
		zv::Ref cond = nodeProp(expr, PT_LC("cond"));
		if (UNEXPECTED(cond.raw() == NULL)) return zv::Val();
		bool isVariable;
		if (UNEXPECTED(!isInstance(cond.deref(), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
		if (isVariable) return self_();
		zv::Val inner;
		bool isAlwaysRemembered;
		if (UNEXPECTED(!isInstance(cond.deref(), PT_CLASS_ALWAYS_REMEMBERED_EXPR, isAlwaysRemembered))) return zv::Val();
		if (isAlwaysRemembered) {
			zv::Ref wrapped = nodeProp(cond.deref().asObject(), PT_LC("expr"));
			if (UNEXPECTED(wrapped.raw() == NULL)) return zv::Val();
			inner = zv::Val::copyOf(wrapped.deref());
		} else {
			inner = zv::Val::copyOf(cond.deref());
		}
		bool isScalar;
		if (UNEXPECTED(!isInstance(inner.ref(), PT_CLASS_SCALAR, isScalar))) return zv::Val();
		if (isScalar) return self_();

		zv::Args condArgs{inner.raw(), condType, condNativeType};
		zv::Val condExpr = pt_type_new(PT_CLASS_ALWAYS_REMEMBERED_EXPR, 3, condArgs);
		if (UNEXPECTED(condExpr.isUndef())) return zv::Val();
		zend_update_property(expr->ce, expr, PT_LC("cond"), condExpr.raw());
		if (UNEXPECTED(EG(exception))) return zv::Val();
		return thisAssignExpression(condExpr.raw(), condType, condNativeType);
	}

	/* $originalScope->getIterableKeyType($type) / ->getIterableValueType($type) */
	static zv::Val iterableType(zend_object *originalScope, zval *iteratee, bool key)
	{
		if (key) return pt_mutating_scope_get_iterable_key_type(originalScope, iteratee);
		return pt_mutating_scope_get_iterable_value_type(originalScope, iteratee);
	}

	/* $scope->assignExpression($expr, $type, $nativeType) on any scope */
	static zv::Val otherAssignExpression(zv::Val &scope, zval *expr, zval *type, zval *nativeType)
	{
		zend_object *object = requireObject(scope, "assignExpression");
		if (UNEXPECTED(object == NULL)) return zv::Val();
		zv::Args args{expr, type, nativeType};
		return pt_type_call(object, PT_LC("assignexpression"), 3, args);
	}

	/* $scope->overwriteExpression($expr, $type, $nativeType) on any scope */
	static zv::Val otherOverwriteExpression(zv::Val &scope, zval *expr, zval *type, zval *nativeType)
	{
		zend_object *object = requireObject(scope, "overwriteExpression");
		if (UNEXPECTED(object == NULL)) return zv::Val();
		zv::Args args{expr, type, nativeType};
		return otherPrivate(object, PT_LC("overwriteexpression"), 3, args, [&](MutatingScope &other) {
			return other.overwriteExpression(expr, type, nativeType);
		});
	}

	/* (twin 3013) */
	zv::Val enterForeach(zend_object *originalScope, zval *iteratee, zval *iterateeType, zval *nativeIterateeType, zend_string *valueName, zend_string *keyName, bool valueByRef)
	{
		zv::Val valueType = iterableType(originalScope, iterateeType, false);
		if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		zv::Val nativeValueType = iterableType(originalScope, nativeIterateeType, false);
		if (UNEXPECTED(nativeValueType.isUndef())) return zv::Val();
		zval assignArgs[5];
		ZVAL_STR(&assignArgs[0], valueName);
		ZVAL_COPY_VALUE(&assignArgs[1], valueType.raw());
		ZVAL_COPY_VALUE(&assignArgs[2], nativeValueType.raw());
		ZVAL_COPY_VALUE(&assignArgs[3], pt_trinary_singleton(PT_TRI_YES));
		ZVAL_EMPTY_ARRAY(&assignArgs[4]);
		zv::Val scope = thisAssignVariable(assignArgs);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();

		bool writeThrough;
		if (UNEXPECTED(!iterateeIsNonConstantArray(iterateeType, writeThrough))) return zv::Val();
		writeThrough = writeThrough && valueByRef;
		if (writeThrough) {
			/* the write-through rebuilds the iteratee AT FOREACH ENTRY with
			 * the value variable's latest type - captured here, not read live */
			zv::Val keyTypeExpr = nativeTypeExprOf(iterableType(originalScope, iterateeType, true), iterableType(originalScope, nativeIterateeType, true));
			if (UNEXPECTED(keyTypeExpr.isUndef())) return zv::Val();
			zv::Args iterateeTypeArgs{iterateeType, nativeIterateeType};
			zv::Val iterateeTypeExpr = pt_type_new(PT_CLASS_NATIVE_TYPE_EXPR, 2, iterateeTypeArgs);
			if (UNEXPECTED(iterateeTypeExpr.isUndef())) return zv::Val();
			zv::Val valueVariable = newVariable(ZSTR_VAL(valueName), ZSTR_LEN(valueName));
			if (UNEXPECTED(valueVariable.isUndef())) return zv::Val();
			zv::Args setArgs{iterateeTypeExpr.raw(), keyTypeExpr.raw(), valueVariable.raw()};
			zv::Val setExpr = pt_type_new(PT_CLASS_SET_EXISTING_OFFSET_VALUE_TYPE_EXPR, 3, setArgs);
			if (UNEXPECTED(setExpr.isUndef())) return zv::Val();
			zv::Args intertwinedArgs{valueName, iteratee, setExpr.raw()};
			zv::Val intertwined = pt_type_new(PT_CLASS_INTERTWINED_VAR, 3, intertwinedArgs);
			if (UNEXPECTED(intertwined.isUndef())) return zv::Val();
			scope = otherAssignExpression(scope, intertwined.raw(), valueType.raw(), nativeValueType.raw());
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
		}

		if (keyName != NULL) {
			zend_object *scopeObject = requireObject(scope, "enterForeachKey");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			zv::Args keyArgs{originalScope, iteratee, iterateeType, nativeIterateeType, keyName};
			scope = pt_type_call(scopeObject, PT_LC("enterforeachkey"), 5, keyArgs);
			if (UNEXPECTED(scope.isUndef())) return zv::Val();

			if (writeThrough) {
				zv::Val keyVariable = newVariable(ZSTR_VAL(keyName), ZSTR_LEN(keyName));
				if (UNEXPECTED(keyVariable.isUndef())) return zv::Val();
				zv::Args dimArgs{iteratee, keyVariable.raw()};
				zv::Val dimFetch = pt_type_new(PT_CLASS_ARRAY_DIM_FETCH, 2, dimArgs);
				if (UNEXPECTED(dimFetch.isUndef())) return zv::Val();
				zv::Val valueVariable = newVariable(ZSTR_VAL(valueName), ZSTR_LEN(valueName));
				if (UNEXPECTED(valueVariable.isUndef())) return zv::Val();
				zv::Args intertwinedArgs{valueName, dimFetch.raw(), valueVariable.raw()};
				zv::Val intertwined = pt_type_new(PT_CLASS_INTERTWINED_VAR, 3, intertwinedArgs);
				if (UNEXPECTED(intertwined.isUndef())) return zv::Val();
				scope = otherAssignExpression(scope, intertwined.raw(), valueType.raw(), nativeValueType.raw());
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
		}

		return scope;
	}

	/* new NativeTypeExpr($phpdocType, $nativeType) over two producers that
	 * may have thrown */
	static zv::Val nativeTypeExprOf(zv::Val phpdocType, zv::Val nativeType)
	{
		if (UNEXPECTED(phpdocType.isUndef() || nativeType.isUndef())) return zv::Val();
		zv::Args args{phpdocType.raw(), nativeType.raw()};
		return pt_type_new(PT_CLASS_NATIVE_TYPE_EXPR, 2, args);
	}

	/* $iterateeType->isArray()->yes() && $iterateeType->isConstantArray()->no() */
	static bool iterateeIsNonConstantArray(zval *iterateeType, bool &out)
	{
		out = false;
		if (UNEXPECTED(Z_TYPE_P(iterateeType) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isArray() on %s", zend_zval_value_name(iterateeType));
			return false;
		}
		zend_long isArray = pt_type_op_trinary(Z_OBJ_P(iterateeType), PT_OP_IS_ARRAY, 0, NULL);
		if (UNEXPECTED(isArray < 0)) return false;
		if (isArray != PT_TRI_YES) return true;
		zend_long isConstantArray = pt_type_op_trinary(Z_OBJ_P(iterateeType), PT_OP_IS_CONSTANT_ARRAY, 0, NULL);
		if (UNEXPECTED(isConstantArray < 0)) return false;
		out = isConstantArray == PT_TRI_NO;
		return true;
	}

	/* (twin 3061) */
	zv::Val enterForeachKey(zend_object *originalScope, zval *iteratee, zval *iterateeType, zval *nativeIterateeType, zend_string *keyName)
	{
		zv::Val keyType = iterableType(originalScope, iterateeType, true);
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		zv::Val nativeKeyType = iterableType(originalScope, nativeIterateeType, true);
		if (UNEXPECTED(nativeKeyType.isUndef())) return zv::Val();
		zval assignArgs[5];
		ZVAL_STR(&assignArgs[0], keyName);
		ZVAL_COPY_VALUE(&assignArgs[1], keyType.raw());
		ZVAL_COPY_VALUE(&assignArgs[2], nativeKeyType.raw());
		ZVAL_COPY_VALUE(&assignArgs[3], pt_trinary_singleton(PT_TRI_YES));
		ZVAL_EMPTY_ARRAY(&assignArgs[4]);
		zv::Val scope = thisAssignVariable(assignArgs);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();

		if (UNEXPECTED(Z_TYPE_P(iterateeType) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isArray() on %s", zend_zval_value_name(iterateeType));
			return zv::Val();
		}
		zend_long isArray = pt_type_op_trinary(Z_OBJ_P(iterateeType), PT_OP_IS_ARRAY, 0, NULL);
		if (UNEXPECTED(isArray < 0)) return zv::Val();
		if (isArray == PT_TRI_YES) {
			zv::Val keyVariable = newVariable(ZSTR_VAL(keyName), ZSTR_LEN(keyName));
			if (UNEXPECTED(keyVariable.isUndef())) return zv::Val();
			zv::Args dimArgs{iteratee, keyVariable.raw()};
			zv::Val dimFetch = pt_type_new(PT_CLASS_ARRAY_DIM_FETCH, 2, dimArgs);
			if (UNEXPECTED(dimFetch.isUndef())) return zv::Val();
			zv::Val valueType = iterableType(originalScope, iterateeType, false);
			if (UNEXPECTED(valueType.isUndef())) return zv::Val();
			zv::Val nativeValueType = iterableType(originalScope, nativeIterateeType, false);
			if (UNEXPECTED(nativeValueType.isUndef())) return zv::Val();
			scope = otherAssignExpression(scope, dimFetch.raw(), valueType.raw(), nativeValueType.raw());
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
		}

		return scope;
	}

	/* (twin 3086) */
	zv::Val enterCatchType(zval *catchType, zend_string *variableName)
	{
		if (variableName == NULL) return self_();
		zval throwableZv;
		zv::Str throwableName = zv::Str::adopt(zend_string_init(PT_LC("Throwable"), 0));
		if (UNEXPECTED(!pt_object_type_new(&throwableZv, throwableName.get()))) return zv::Val();
		zv::Val throwableType = zv::Val::adopt(throwableZv);
		zv::Args args{catchType, throwableType.raw()};
		zv::Val intersected = pt_type_combinator_intersect(2, args);
		if (UNEXPECTED(intersected.isUndef())) return zv::Val();
		/* the twin builds the intersection twice, once per table */
		zval nativeThrowableZv;
		if (UNEXPECTED(!pt_object_type_new(&nativeThrowableZv, throwableName.get()))) return zv::Val();
		zv::Val nativeThrowableType = zv::Val::adopt(nativeThrowableZv);
		zv::Args nativeArgs{catchType, nativeThrowableType.raw()};
		zv::Val nativeIntersected = pt_type_combinator_intersect(2, nativeArgs);
		if (UNEXPECTED(nativeIntersected.isUndef())) return zv::Val();
		zval assignArgs[5];
		ZVAL_STR(&assignArgs[0], variableName);
		ZVAL_COPY_VALUE(&assignArgs[1], intersected.raw());
		ZVAL_COPY_VALUE(&assignArgs[2], nativeIntersected.raw());
		ZVAL_COPY_VALUE(&assignArgs[3], pt_trinary_singleton(PT_TRI_YES));
		ZVAL_EMPTY_ARRAY(&assignArgs[4]);
		return thisAssignVariable(assignArgs);
	}

	/* create(...) with the twin's expression-assign argument list: the two
	 * currently-* tables as given, an empty call stack, everything else
	 * from $this — and $this->resolvedTypes carried onto the result */
	zv::Val createWithCurrentlyTables(zv::Val currentlyAssignedExpressions, zv::Val currentlyAllowedUndefinedExpressions)
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, true))) return zv::Val();
		a.setOwned(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS, std::move(currentlyAssignedExpressions));
		a.setOwned(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, std::move(currentlyAllowedUndefinedExpressions));
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		zv::Val scope = scopeFactoryCreate(a);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		if (UNEXPECTED(!assignResolvedTypes(scope))) return zv::Val();
		return scope;
	}

	/* (twin 3100) */
	zv::Val enterExpressionAssign(zend_object *expr, bool isPlainWrite)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions"))) {
			return zv::Val();
		}
		zv::Arr currentlyAssignedExpressions = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw()));
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		currentlyAssignedExpressions.set(key.get(), zv::Val::boolean(isPlainWrite));
		return createWithCurrentlyTables(zv::Val(std::move(currentlyAssignedExpressions)), copyOfSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS));
	}

	/* (twin 3131) */
	zv::Val exitExpressionAssign(zend_object *expr)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions"))) {
			return zv::Val();
		}
		zv::Arr currentlyAssignedExpressions = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw()));
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		currentlyAssignedExpressions.separate();
		zend_symtable_del(currentlyAssignedExpressions.table(), key.get());
		return createWithCurrentlyTables(zv::Val(std::move(currentlyAssignedExpressions)), copyOfSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS));
	}

	/** @api (twin 3163) */
	bool isInExpressionAssign(zend_object *expr, bool &out)
	{
		out = false;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions"))) return false;
		HashTable *assigned = Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw());
		if (zend_hash_num_elements(assigned) == 0) return true;
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return false;
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		out = zend_symtable_exists(assigned, key.get());
		return true;
	}

	/* (twin 3178) */
	bool isInWriteExpressionAssign(zend_object *expr, bool &out)
	{
		out = false;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions"))) return false;
		HashTable *assigned = Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw());
		if (zend_hash_num_elements(assigned) == 0) return true;
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return false;
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		zval *value = zend_symtable_find(assigned, key.get());
		out = value != NULL && Z_TYPE_P(zv::Ref(value).deref().raw()) == IS_TRUE;
		return true;
	}

	/* (twin 3188) */
	zv::Val setAllowedUndefinedExpression(zend_object *expr)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		bool isStaticPropertyFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_STATIC_PROPERTY_FETCH, isStaticPropertyFetch))) return zv::Val();
		if (isStaticPropertyFetch) return self_();
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions"))) {
			return zv::Val();
		}
		zv::Arr allowed = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw()));
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		allowed.set(key.get(), zv::Val::boolean(true));
		return createWithCurrentlyTables(copyOfSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS), zv::Val(std::move(allowed)));
	}

	/* (twin 3223) */
	zv::Val unsetAllowedUndefinedExpression(zend_object *expr)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions"))) {
			return zv::Val();
		}
		zv::Arr allowed = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw()));
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		allowed.separate();
		zend_symtable_del(allowed.table(), key.get());
		return createWithCurrentlyTables(copyOfSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS), zv::Val(std::move(allowed)));
	}

	/** @api (twin 3255) */
	bool isUndefinedExpressionAllowed(zend_object *expr, bool &out)
	{
		out = false;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions"))) return false;
		HashTable *allowed = Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw());
		if (zend_hash_num_elements(allowed) == 0) return true;
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return false;
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		out = zend_symtable_exists(allowed, key.get());
		return true;
	}

	/* Mirrors breakReference(). */
	zv::Val breakReference(zval *expr)
	{
		zv::Val scope;
		{
			zv::Val marker = pt_type_new(PT_CLASS_FOREACH_VALUE_BY_REF_EXPR, 1, expr);
			if (UNEXPECTED(marker.isUndef())) return zv::Val();
			scope = thisInvalidateExpression(marker.raw(), false, NULL, false);
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
		}
		bool isVariable;
		if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
		if (isVariable) {
			zv::Ref name = nodeProp(Z_OBJ_P(expr), PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
			if (name.deref().isString()) {
				zv::Val marker = pt_closure_by_ref_use_expr_new(name.deref().asString());
				if (UNEXPECTED(marker.isUndef())) return zv::Val();
				zend_object *scopeObject = requireObject(scope, "invalidateExpression");
				if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
				scope = pt_mutating_scope_invalidate_expression(scopeObject, marker.raw());
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
		}

		zv::Val exprKey = thisGetNodeKey(expr);
		if (UNEXPECTED(exprKey.isUndef())) return zv::Val();
		zend_string *exprString = keyString(exprKey);
		if (UNEXPECTED(exprString == NULL)) return zv::Val();

		zend_object *scopeObject = requireObject(scope, "openSpecificationScope");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zval *table = otherProp(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		zval *nativeTable = otherProp(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(table == NULL || nativeTable == NULL)) return zv::Val();
		zv::Val expressionTypes = zv::Val::copyOf(zv::Ref(table).deref());
		zv::Val nativeExpressionTypes = zv::Val::copyOf(zv::Ref(nativeTable).deref());

		struct Incoming
		{
			zv::Val variableName;
			zv::Val source;
			zend_long certainty;
		};
		struct Outgoing
		{
			zv::Val writtenExpr;
			zv::Val type;
			zv::Val nativeType;
			zend_long certainty;
		};
		std::vector<zend_string *> brokenReferences; /* borrowed from expressionTypes */
		std::vector<Incoming> incoming;
		std::vector<Outgoing> outgoing;
		for (auto entry : zv::ArrRef(expressionTypes.raw())) {
			zend_string *referenceString = entry.stringKeyOrNull();
			zv::Val reference = holderExpr(entry.value());
			if (UNEXPECTED(reference.isUndef())) return zv::Val();
			bool isIntertwined;
			if (UNEXPECTED(!isInstance(reference.ref(), PT_CLASS_INTERTWINED_VAR, isIntertwined))) return zv::Val();
			if (!isIntertwined || referenceString == NULL) continue;

			zv::Val source = pt_type_call(reference.ref().asObject(), PT_LC("getassignedexpr"), 0, NULL);
			if (UNEXPECTED(source.isUndef())) return zv::Val();
			bool isSetExisting;
			if (UNEXPECTED(!isInstance(source.ref(), PT_CLASS_SET_EXISTING_OFFSET_VALUE_TYPE_EXPR, isSetExisting))) return zv::Val();
			bool writesFrom;
			if (isSetExisting) {
				zv::Val value = pt_type_call(source.ref().asObject(), PT_LC("getvalue"), 0, NULL);
				if (UNEXPECTED(value.isUndef() || !isExpressionOrItsOffset(value.raw(), exprString, writesFrom))) return zv::Val();
			} else if (UNEXPECTED(!isExpressionOrItsOffset(source.raw(), exprString, writesFrom))) {
				return zv::Val();
			}
			zv::Val target = pt_type_call(reference.ref().asObject(), PT_LC("getexpr"), 0, NULL);
			if (UNEXPECTED(target.isUndef())) return zv::Val();
			bool writesTo;
			if (UNEXPECTED(!isExpressionOrItsOffset(target.raw(), exprString, writesTo))) return zv::Val();
			if (!writesFrom && !writesTo) continue;

			brokenReferences.push_back(referenceString);
			if (writesFrom && writesTo) continue;
			zv::Val sideKey = thisGetNodeKey(writesFrom ? source.raw() : target.raw());
			if (UNEXPECTED(sideKey.isUndef())) return zv::Val();
			zend_string *sideString = keyString(sideKey);
			if (UNEXPECTED(sideString == NULL)) return zv::Val();
			if (!zend_string_equals(sideString, exprString)) continue;
			zend_long certainty = holderCertainty(entry.value());
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			if (!writesFrom) {
				zv::Val variableName = pt_type_call(reference.ref().asObject(), PT_LC("getvariablename"), 0, NULL);
				if (UNEXPECTED(variableName.isUndef())) return zv::Val();
				incoming.push_back(Incoming{std::move(variableName), std::move(source), certainty});
				continue;
			}
			zv::Val type = holderType(entry.value());
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			zval *nativeHolder = zend_symtable_find(Z_ARRVAL_P(nativeExpressionTypes.raw()), referenceString);
			if (UNEXPECTED(nativeHolder == NULL)) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zv::Val nativeType = holderType(zv::Ref(nativeHolder));
			if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
			outgoing.push_back(Outgoing{std::move(target), std::move(type), std::move(nativeType), certainty});
		}
		if (brokenReferences.empty()) return scope;

		scope = otherPrivate(scopeObject, PT_LC("openspecificationscope"), 0, NULL, [&](MutatingScope &other) { return other.openSpecificationScope(); });
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		scopeObject = requireObject(scope, "specifyExpressionTypeInPlace");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		for (zend_string *referenceString : brokenReferences) {
			if (UNEXPECTED(!unsetScopeExpression(scopeObject, referenceString))) return zv::Val();
		}

		for (Incoming &in : incoming) {
			for (Outgoing &out : outgoing) {
				bool writtenIsVariable;
				if (UNEXPECTED(!isInstance(out.writtenExpr.ref(), PT_CLASS_VARIABLE, writtenIsVariable))) return zv::Val();
				if (writtenIsVariable) {
					zv::Ref writtenName = nodeProp(out.writtenExpr.ref().asObject(), PT_LC("name"));
					if (UNEXPECTED(writtenName.raw() == NULL)) return zv::Val();
					if (writtenName.deref().isString() && in.variableName.ref().isString() && zend_string_equals(writtenName.deref().asString(), in.variableName.ref().asString())) continue;
				}
				zv::Args argv{in.variableName.raw(), out.writtenExpr.raw(), in.source.raw()};
				zv::Val connected = pt_type_new(PT_CLASS_INTERTWINED_VAR, 3, argv);
				if (UNEXPECTED(connected.isUndef())) return zv::Val();
				if (UNEXPECTED(!otherSpecifyInPlace(scopeObject, Z_OBJ_P(connected.raw()), out.type.raw(), out.nativeType.raw(), pt_trinary_singleton(pt_trinary_and(in.certainty, out.certainty))))) return zv::Val();
			}
		}

		return scope;
	}

	/* Mirrors the private withoutVariableReferences(). */
	zv::Val withoutVariableReferences()
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		zv::Val scope;
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_EXPRESSION_TYPES).raw())) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			bool isReference;
			if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_INTERTWINED_VAR, isReference))) return zv::Val();
			if (!isReference && UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_CLOSURE_BY_REF_USE_EXPR, isReference))) return zv::Val();
			if (!isReference) {
				bool isForeachValue;
				if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_FOREACH_VALUE_BY_REF_EXPR, isForeachValue))) return zv::Val();
				if (!isForeachValue) continue;
				zv::Val value = pt_type_call(expr.ref().asObject(), PT_LC("getexpr"), 0, NULL);
				if (UNEXPECTED(value.isUndef() || !isInstance(value.ref(), PT_CLASS_VARIABLE, isReference))) return zv::Val();
			}
			zend_string *exprString = entry.stringKeyOrNull();
			if (!isReference || exprString == NULL) continue;

			if (scope.isUndef()) {
				scope = openSpecificationScope();
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
			zend_object *scopeObject = requireObject(scope, "openSpecificationScope");
			if (UNEXPECTED(scopeObject == NULL || !unsetScopeExpression(scopeObject, exprString))) return zv::Val();
		}

		return scope.isUndef() ? self_() : std::move(scope);
	}

	/* Mirrors the private isExpressionOrItsOffset(); false = pending exception */
	[[nodiscard]] bool isExpressionOrItsOffset(zval *exprArg, zend_string *exprString, bool &out)
	{
		out = false;
		zval *expr = exprArg;
		while (true) {
			zv::Val key = thisGetNodeKey(expr);
			if (UNEXPECTED(key.isUndef())) return false;
			zend_string *string = keyString(key);
			if (UNEXPECTED(string == NULL)) return false;
			if (zend_string_equals(string, exprString)) {
				out = true;
				return true;
			}
			bool isDimFetch;
			if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_ARRAY_DIM_FETCH, isDimFetch))) return false;
			if (!isDimFetch) return true;
			zv::Ref var = nodeProp(Z_OBJ_P(expr), PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return false;
			expr = var.deref().raw();
		}
	}

	/* unset($scope->expressionTypes[$key], $scope->nativeExpressionTypes[$key]); false = pending exception */
	[[nodiscard]] static bool unsetScopeExpression(zend_object *scopeObject, zend_string *key)
	{
		return writeScopeTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), key, NULL)
			&& writeScopeTable(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), key, NULL);
	}

	/* $scope-><table>[$key] = $holder, or unset(...) for a NULL holder — on
	 * any scope object (the twin writes into the scope the factory
	 * answered); false = pending exception */
	[[nodiscard]] static bool writeScopeTable(zend_object *object, uint32_t nativeSlot, const char *name, size_t len, zend_string *key, zval *holder)
	{
		zval *table = otherProp(object, nativeSlot, name, len);
		if (UNEXPECTED(table == NULL)) return false;
		ZVAL_DEREF(table);
		if (UNEXPECTED(Z_TYPE_P(table) != IS_ARRAY)) {
			zend_throw_error(NULL, "Cannot use a scalar value as an array");
			return false;
		}
		SEPARATE_ARRAY(table);
		if (holder == NULL) {
			zend_symtable_del(Z_ARRVAL_P(table), key);
			return true;
		}
		Z_TRY_ADDREF_P(holder);
		zend_symtable_update(Z_ARRVAL_P(table), key, holder);
		return true;
	}

	/* in_array($needle, $haystack, true) over a list of strings */
	static bool listContainsString(zval *list, zend_string *needle)
	{
		for (auto entry : zv::ArrRef(list)) {
			zv::Ref value = entry.value().deref();
			if (value.isString() && zend_string_equals(value.asString(), needle)) return true;
		}
		return false;
	}

	/* private (twin 3378) */
	zv::Val resolveIntertwinedAssignedType(zend_object *scope, zval *rootType, zend_object *assignedExpr, zend_string *rootVariableName, bool native)
	{
		zval assignedZv;
		ZVAL_OBJ(&assignedZv, assignedExpr);
		bool isVariable;
		if (UNEXPECTED(!isInstance(zv::Ref(&assignedZv), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
		if (isVariable) {
			zv::Ref name = nodeProp(assignedExpr, PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
			if (name.deref().isString() && zend_string_equals(name.deref().asString(), rootVariableName)) return zv::Val::copyOf(zv::Ref(rootType));
		}

		bool isArrayDimFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&assignedZv), PT_CLASS_ARRAY_DIM_FETCH, isArrayDimFetch))) return zv::Val();
		if (isArrayDimFetch) {
			zv::Ref dim = nodeProp(assignedExpr, PT_LC("dim"));
			zv::Ref var = nodeProp(assignedExpr, PT_LC("var"));
			if (UNEXPECTED(dim.raw() == NULL || var.raw() == NULL)) return zv::Val();
			if (!dim.deref().isNull()) {
				if (UNEXPECTED(!var.deref().isObject())) {
					pt_throw_should_not_happen();
					return zv::Val();
				}
				zv::Val varType = resolveIntertwinedAssignedType(scope, rootType, var.deref().asObject(), rootVariableName, native);
				if (UNEXPECTED(varType.isUndef())) return zv::Val();
				zv::Val dimType = otherGetType(scope, dim.deref().raw(), native);
				if (UNEXPECTED(dimType.isUndef())) return zv::Val();
				if (UNEXPECTED(!varType.ref().isObject())) {
					zend_throw_error(NULL, "Call to a member function getOffsetValueType() on %s", zend_zval_value_name(varType.raw()));
					return zv::Val();
				}
				return pt_type_op(varType.ref().asObject(), PT_OP_GET_OFFSET_VALUE_TYPE, 1, dimType.raw());
			}
		}

		bool isSetExisting;
		if (UNEXPECTED(!isInstance(zv::Ref(&assignedZv), PT_CLASS_SET_EXISTING_OFFSET_VALUE_TYPE_EXPR, isSetExisting))) return zv::Val();
		if (isSetExisting) {
			/* the foreach-byref slot: the iteratee with its key offset set to
			 * the value variable's new type */
			zv::Val var = pt_type_call(assignedExpr, PT_LC("getvar"), 0, NULL);
			if (UNEXPECTED(var.isUndef())) return zv::Val();
			zv::Val iterateeType = otherGetType(scope, var.raw(), native);
			if (UNEXPECTED(iterateeType.isUndef())) return zv::Val();
			zv::Val dim = pt_type_call(assignedExpr, PT_LC("getdim"), 0, NULL);
			if (UNEXPECTED(dim.isUndef())) return zv::Val();
			zv::Val dimType = otherGetType(scope, dim.raw(), native);
			if (UNEXPECTED(dimType.isUndef())) return zv::Val();
			if (UNEXPECTED(!iterateeType.ref().isObject())) {
				zend_throw_error(NULL, "Call to a member function setExistingOffsetValueType() on %s", zend_zval_value_name(iterateeType.raw()));
				return zv::Val();
			}
			zv::Args args{dimType.raw(), rootType};
			return pt_type_call(iterateeType.ref().asObject(), PT_LC("setexistingoffsetvaluetype"), 2, args);
		}

		pt_throw_should_not_happen();
		return zv::Val();
	}

	/* private (twin 3403); false = pending exception */
	[[nodiscard]] bool isDimFetchPathReachable(zend_object *scope, zend_object *dimFetch, bool &out)
	{
		out = false;
		zv::Ref dim = nodeProp(dimFetch, PT_LC("dim"));
		zv::Ref var = nodeProp(dimFetch, PT_LC("var"));
		if (UNEXPECTED(dim.raw() == NULL || var.raw() == NULL)) return false;
		if (dim.deref().isNull()) return true;
		bool varIsDimFetch;
		if (UNEXPECTED(!isInstance(var.deref(), PT_CLASS_ARRAY_DIM_FETCH, varIsDimFetch))) return false;
		if (!varIsDimFetch) {
			out = true;
			return true;
		}
		zv::Val varType = otherGetType(scope, var.deref().raw(), false);
		if (UNEXPECTED(varType.isUndef())) return false;
		zv::Val dimType = otherGetType(scope, dim.deref().raw(), false);
		if (UNEXPECTED(dimType.isUndef())) return false;
		if (UNEXPECTED(!varType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function hasOffsetValueType() on %s", zend_zval_value_name(varType.raw()));
			return false;
		}
		zend_long has = pt_type_op_trinary(varType.ref().asObject(), PT_OP_HAS_OFFSET_VALUE_TYPE, 1, dimType.raw());
		if (UNEXPECTED(has < 0)) return false;
		if (has != PT_TRI_YES) return true;
		return isDimFetchPathReachable(scope, var.deref().asObject(), out);
	}

	/* (twin 3267) */
	zv::Val assignVariable(zend_string *variableName, zval *type, zval *nativeType, zval *certainty, zval *intertwinedPropagatedFrom, zval *writtenArrayKey)
	{
		zv::Val node = newVariable(ZSTR_VAL(variableName), ZSTR_LEN(variableName));
		if (UNEXPECTED(node.isUndef())) return zv::Val();
		zv::Val scope;
		if (writtenArrayKey == NULL) {
			scope = thisAssignExpression(node.raw(), type, nativeType);
		} else {
			zv::Val invalidated = thisInvalidateExpression(node.raw(), false, NULL, false, writtenArrayKey);
			if (UNEXPECTED(invalidated.isUndef())) return zv::Val();
			zend_object *invalidatedObject = requireObject(invalidated, "specifyAssignedExpressionType");
			if (UNEXPECTED(invalidatedObject == NULL)) return zv::Val();
			scope = otherSpecifyAssignedExpressionType(invalidatedObject, Z_OBJ_P(node.raw()), type, nativeType);
		}
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_long certaintyValue = pt_type_trinary_value(certainty);
		if (UNEXPECTED(certaintyValue < 0)) return zv::Val();
		if (certaintyValue == PT_TRI_NO) {
			pt_throw_should_not_happen();
			return zv::Val();
		}
		zend_object *scopeObject = requireObject(scope, "hasExpressionType");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zv::Str variableKey = zv::Str::adopt(dollarName(variableName));
		if (certaintyValue != PT_TRI_YES) {
			zval holder;
			pt_holder_create(&holder, node.raw(), type, certaintyValue);
			zv::Val ownedHolder = zv::Val::adopt(holder);
			if (UNEXPECTED(!writeScopeTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), variableKey.get(), ownedHolder.raw()))) {
				return zv::Val();
			}
			zval nativeHolder;
			pt_holder_create(&nativeHolder, node.raw(), nativeType, certaintyValue);
			zv::Val ownedNativeHolder = zv::Val::adopt(nativeHolder);
			if (UNEXPECTED(!writeScopeTable(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), variableKey.get(), ownedNativeHolder.raw()))) {
				return zv::Val();
			}
		}

		/* foreach ($scope->expressionTypes as ...) — over the table as it
		 * stands here; PHP's by-value iteration sees neither the unsets
		 * below nor the tables of the scopes the loop moves on to */
		zval *initialTable = otherProp(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(initialTable == NULL)) return zv::Val();
		zv::Val snapshot = zv::Val::copyOf(zv::Ref(initialTable).deref());
		for (auto entry : zv::ArrRef(snapshot.raw())) {
			zend_string *exprString = entry.stringKeyOrNull();
			zv::Val holderExprVal = holderExpr(entry.value());
			if (UNEXPECTED(holderExprVal.isUndef())) return zv::Val();
			bool isIntertwined;
			if (UNEXPECTED(!isInstance(holderExprVal.ref(), PT_CLASS_INTERTWINED_VAR, isIntertwined))) return zv::Val();
			if (!isIntertwined) continue;
			zend_long holderCertaintyValue = holderCertainty(entry.value());
			if (UNEXPECTED(holderCertaintyValue < 0)) return zv::Val();
			zend_object *intertwined = holderExprVal.ref().asObject();
			zv::Val intertwinedVariableName = pt_type_call(intertwined, PT_LC("getvariablename"), 0, NULL);
			if (UNEXPECTED(intertwinedVariableName.isUndef())) return zv::Val();
			if (!intertwinedVariableName.ref().isString() || !zend_string_equals(intertwinedVariableName.ref().asString(), variableName)) continue;

			zv::Val assignedExpr = pt_type_call(intertwined, PT_LC("getassignedexpr"), 0, NULL);
			if (UNEXPECTED(assignedExpr.isUndef())) return zv::Val();
			if (UNEXPECTED(!assignedExpr.ref().isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_object *assignedExprObject = assignedExpr.ref().asObject();
			scopeObject = requireObject(scope, "hasExpressionType");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			bool assignedIsDimFetch;
			if (UNEXPECTED(!isInstance(assignedExpr.ref(), PT_CLASS_ARRAY_DIM_FETCH, assignedIsDimFetch))) return zv::Val();
			if (assignedIsDimFetch) {
				bool reachable;
				if (UNEXPECTED(!isDimFetchPathReachable(scopeObject, assignedExprObject, reachable))) return zv::Val();
				if (!reachable) {
					if (exprString == NULL) continue;
					if (UNEXPECTED(!writeScopeTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), exprString, NULL)
						|| !writeScopeTable(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), exprString, NULL))) {
						return zv::Val();
					}
					continue;
				}
			}

			/* When the byref's dim is non-constant AND not enumerable as a
			 * finite set of scalars, the just-performed write to the array
			 * might or might not have hit the byref's slot */
			bool unionWithOld = false;
			if (assignedIsDimFetch) {
				zv::Ref dim = nodeProp(assignedExprObject, PT_LC("dim"));
				if (UNEXPECTED(dim.raw() == NULL)) return zv::Val();
				if (!dim.deref().isNull()) {
					zv::Val dimType = otherGetType(scopeObject, dim.deref().raw(), false);
					if (UNEXPECTED(dimType.isUndef())) return zv::Val();
					if (UNEXPECTED(!dimType.ref().isObject())) {
						zend_throw_error(NULL, "Call to a member function getConstantScalarValues() on %s", zend_zval_value_name(dimType.raw()));
						return zv::Val();
					}
					zv::Val constantScalarValues = pt_type_op(dimType.ref().asObject(), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
					if (UNEXPECTED(constantScalarValues.isUndef())) return zv::Val();
					zv::Val finiteTypes = pt_type_call(dimType.ref().asObject(), PT_LC("getfinitetypes"), 0, NULL);
					if (UNEXPECTED(finiteTypes.isUndef())) return zv::Val();
					unionWithOld = zend_hash_num_elements(Z_ARRVAL_P(constantScalarValues.raw())) != 1
						&& zend_hash_num_elements(Z_ARRVAL_P(finiteTypes.raw())) == 0;
				}
			}

			/* Resolve the byref slot's new value directly from the
			 * just-assigned root variable's type */
			zv::Val assignedType = resolveIntertwinedAssignedType(scopeObject, type, assignedExprObject, variableName, false);
			if (UNEXPECTED(assignedType.isUndef())) return zv::Val();
			zv::Val assignedNativeType = resolveIntertwinedAssignedType(scopeObject, nativeType, assignedExprObject, variableName, true);
			if (UNEXPECTED(assignedNativeType.isUndef())) return zv::Val();

			zv::Val target = pt_type_call(intertwined, PT_LC("getexpr"), 0, NULL);
			if (UNEXPECTED(target.isUndef())) return zv::Val();
			if (UNEXPECTED(!target.ref().isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			if (holderCertaintyValue != PT_TRI_YES) {
				if (UNEXPECTED(!unionWithTypeOf(assignedType, scopeObject, target.raw(), false)
					|| !unionWithTypeOf(assignedNativeType, scopeObject, target.raw(), true))) {
					return zv::Val();
				}
			}

			zv::Val has = pt_type_call(scopeObject, PT_LC("hasexpressiontype"), 1, target.raw());
			if (UNEXPECTED(has.isUndef())) return zv::Val();
			zend_long hasValue = pt_type_trinary_value(has.raw());
			if (UNEXPECTED(hasValue < 0)) return zv::Val();
			bool targetIsVariable;
			if (UNEXPECTED(!isInstance(target.ref(), PT_CLASS_VARIABLE, targetIsVariable))) return zv::Val();
			zend_string *targetVarName = NULL;
			if (targetIsVariable) {
				zv::Ref targetName = nodeProp(target.ref().asObject(), PT_LC("name"));
				if (UNEXPECTED(targetName.raw() == NULL)) return zv::Val();
				if (targetName.deref().isString()) {
					targetVarName = targetName.deref().asString();
				}
			}

			if (targetVarName != NULL && hasValue != PT_TRI_NO) {
				if (listContainsString(intertwinedPropagatedFrom, targetVarName)) continue;
				if (unionWithOld) {
					zv::Val targetVarNode = newVariable(ZSTR_VAL(targetVarName), ZSTR_LEN(targetVarName));
					zv::Val rootVarNode = newVariable(ZSTR_VAL(variableName), ZSTR_LEN(variableName));
					if (UNEXPECTED(targetVarNode.isUndef() || rootVarNode.isUndef())) return zv::Val();
					if (UNEXPECTED(!unionAssignedWithOld(assignedType, rootVarNode.raw(), targetVarNode.raw(), assignedExprObject, variableName, scopeObject, false))) {
						return zv::Val();
					}
					if (UNEXPECTED(!unionAssignedWithOld(assignedNativeType, rootVarNode.raw(), targetVarNode.raw(), assignedExprObject, variableName, scopeObject, true))) {
						return zv::Val();
					}
				}
				zv::Arr propagated = zv::Arr::copyOfTable(Z_ARRVAL_P(intertwinedPropagatedFrom));
				propagated.push(zv::Val::string(variableName));
				zv::Args assignArgs{targetVarName, assignedType.raw(), assignedNativeType.raw(), has.raw(), propagated.raw()};
				scope = pt_type_call(scopeObject, PT_LC("assignvariable"), 5, assignArgs);
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			} else {
				zv::Val targetRootVar = pt_scope_ops_intertwined_ref_root_variable_name(target.ref().asObject());
				if (UNEXPECTED(targetRootVar.isUndef())) return zv::Val();
				if (targetRootVar.ref().isString() && listContainsString(intertwinedPropagatedFrom, targetRootVar.ref().asString())) continue;
				scope = otherOverwriteExpression(scope, target.raw(), assignedType.raw(), assignedNativeType.raw());
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
		}

		return scope;
	}

	/* $assigned = TypeCombinator::union($assigned, $scope-><read>($expr)); false = pending exception */
	[[nodiscard]] bool unionWithTypeOf(zv::Val &assigned, zend_object *scopeObject, zval *expr, bool native)
	{
		zv::Val exprType = otherGetType(scopeObject, expr, native);
		if (UNEXPECTED(exprType.isUndef())) return false;
		zv::Args args{assigned.raw(), exprType.raw()};
		zv::Val united = pt_type_combinator_union(2, args);
		if (UNEXPECTED(united.isUndef())) return false;
		assigned = std::move(united);
		return true;
	}

	/* TypeCombinator::union($assigned, $this->resolveIntertwinedAssignedType($this, <root type>, ...), $scope-><read>($targetVarNode));
	 * in place on $assigned; false = pending exception */
	[[nodiscard]] bool unionAssignedWithOld(zv::Val &assigned, zval *rootVarNode, zval *targetVarNode, zend_object *assignedExpr, zend_string *variableName, zend_object *scopeObject, bool native)
	{
		zv::Val rootType = native ? thisGetNativeType(rootVarNode) : thisGetType(rootVarNode);
		if (UNEXPECTED(rootType.isUndef())) return false;
		zv::Val fromRoot = resolveIntertwinedAssignedType(self, rootType.raw(), assignedExpr, variableName, native);
		if (UNEXPECTED(fromRoot.isUndef())) return false;
		zv::Val targetType = otherGetType(scopeObject, targetVarNode, native);
		if (UNEXPECTED(targetType.isUndef())) return false;
		zv::Args args{assigned.raw(), fromRoot.raw(), targetType.raw()};
		zv::Val united = pt_type_combinator_union(3, args);
		if (UNEXPECTED(united.isUndef())) return false;
		assigned = std::move(united);
		return true;
	}

	/* private (twin 3423); its only caller is applySpecifiedTypes() */
	zv::Val unsetExpression(zend_object *expr)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val scope = unsetOffsetOfDimFetch(expr);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "invalidateExpression");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		return pt_type_call(scopeObject, PT_LC("invalidateexpression"), 1, &exprZv);
	}

	/* the ArrayDimFetch arm of unsetExpression(): the scope carrying the
	 * unset offset (and the invalidated count()/sizeof() calls), $this for
	 * anything else */
	zv::Val unsetOffsetOfDimFetch(zend_object *expr)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		bool isArrayDimFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_ARRAY_DIM_FETCH, isArrayDimFetch))) return zv::Val();
		if (!isArrayDimFetch) return self_();
		zv::Ref dim = nodeProp(expr, PT_LC("dim"));
		zv::Ref var = nodeProp(expr, PT_LC("var"));
		if (UNEXPECTED(dim.raw() == NULL || var.raw() == NULL)) return zv::Val();
		if (dim.deref().isNull()) return self_();
		if (UNEXPECTED(!var.deref().isObject())) {
			pt_throw_should_not_happen();
			return zv::Val();
		}
		zv::Val exprVarType = getScopeStateType(var.deref().asObject());
		if (UNEXPECTED(exprVarType.isUndef())) return zv::Val();
		zv::Val dimType = thisGetType(dim.deref().raw());
		if (UNEXPECTED(dimType.isUndef())) return zv::Val();
		zv::Val unsetType = unsetOffset(exprVarType, dimType.raw());
		if (UNEXPECTED(unsetType.isUndef())) return zv::Val();
		zv::Val exprVarNativeType = getScopeStateNativeType(var.deref().asObject());
		if (UNEXPECTED(exprVarNativeType.isUndef())) return zv::Val();
		zv::Val dimNativeType = thisGetNativeType(dim.deref().raw());
		if (UNEXPECTED(dimNativeType.isUndef())) return zv::Val();
		zv::Val unsetNativeType = unsetOffset(exprVarNativeType, dimNativeType.raw());
		if (UNEXPECTED(unsetNativeType.isUndef())) return zv::Val();
		zv::Val thisScope = self_();
		zv::Val scope = otherAssignExpression(thisScope, var.deref().raw(), unsetType.raw(), unsetNativeType.raw());
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		static const struct { const char *name; bool fullyQualified; } countCalls[] = {
			{"count", true}, {"sizeof", true}, {"count", false}, {"sizeof", false},
		};
		for (const auto &countCall : countCalls) {
			zv::Val call = newCountCall(countCall.name, countCall.fullyQualified, var.deref().raw());
			if (UNEXPECTED(call.isUndef())) return zv::Val();
			zend_object *scopeObject = requireObject(scope, "invalidateExpression");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			scope = pt_type_call(scopeObject, PT_LC("invalidateexpression"), 1, call.raw());
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
		}

		bool varIsArrayDimFetch;
		if (UNEXPECTED(!isInstance(var.deref(), PT_CLASS_ARRAY_DIM_FETCH, varIsArrayDimFetch))) return zv::Val();
		if (!varIsArrayDimFetch) return scope;
		zend_object *varObject = var.deref().asObject();
		zv::Ref varDim = nodeProp(varObject, PT_LC("dim"));
		zv::Ref varVar = nodeProp(varObject, PT_LC("var"));
		if (UNEXPECTED(varDim.raw() == NULL || varVar.raw() == NULL)) return zv::Val();
		if (varDim.deref().isNull()) return scope;
		zend_object *scopeObject = requireObject(scope, "getType");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zv::Val outer = setOffsetFromScopeState(varVar.deref().raw(), varDim.deref().raw(), varObject, scopeObject, false);
		if (UNEXPECTED(outer.isUndef())) return zv::Val();
		zv::Val outerNative = setOffsetFromScopeState(varVar.deref().raw(), varDim.deref().raw(), varObject, scopeObject, true);
		if (UNEXPECTED(outerNative.isUndef())) return zv::Val();
		return otherAssignExpression(scope, varVar.deref().raw(), outer.raw(), outerNative.raw());
	}

	/* $this-><read>($outerVar)->setOffsetValueType($scope-><read>($outerDim), $scope->getScopeState<flavour>Type($inner)) */
	zv::Val setOffsetFromScopeState(zval *outerVar, zval *outerDim, zend_object *inner, zend_object *scopeObject, bool native)
	{
		zv::Val outerType = native ? thisGetNativeType(outerVar) : thisGetType(outerVar);
		if (UNEXPECTED(outerType.isUndef())) return zv::Val();
		zv::Val dimType = otherGetType(scopeObject, outerDim, native);
		if (UNEXPECTED(dimType.isUndef())) return zv::Val();
		zval innerZv;
		ZVAL_OBJ(&innerZv, inner);
		auto readState = [&](MutatingScope &other) { return native ? other.getScopeStateNativeType(inner) : other.getScopeStateType(inner); };
		zv::Val innerType = native
			? otherPrivate(scopeObject, PT_LC("getscopestatenativetype"), 1, &innerZv, readState)
			: otherPrivate(scopeObject, PT_LC("getscopestatetype"), 1, &innerZv, readState);
		if (UNEXPECTED(innerType.isUndef())) return zv::Val();
		if (UNEXPECTED(!outerType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function setOffsetValueType() on %s", zend_zval_value_name(outerType.raw()));
			return zv::Val();
		}
		zv::Args args{dimType.raw(), innerType.raw()};
		return pt_type_call(outerType.ref().asObject(), PT_LC("setoffsetvaluetype"), 2, args);
	}

	/* $type->unsetOffset($dimType) */
	static zv::Val unsetOffset(zv::Val &type, zval *dimType)
	{
		if (UNEXPECTED(!type.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function unsetOffset() on %s", zend_zval_value_name(type.raw()));
			return zv::Val();
		}
		return pt_type_call(type.ref().asObject(), PT_LC("unsetoffset"), 1, dimType);
	}

	/* new FuncCall(new FullyQualified|Name($name), [new Arg($var)]) */
	static zv::Val newCountCall(const char *name, bool fullyQualified, zval *var)
	{
		zv::Val nameVal = zv::Val::string(name, strlen(name));
		zv::Val nameNode = fullyQualified
			? pt_name_node_new(PT_CLASS_FULLY_QUALIFIED, nameVal.raw())
			: pt_name_node_new(PT_CLASS_NAME, nameVal.raw());
		if (UNEXPECTED(nameNode.isUndef())) return zv::Val();
		zv::Val arg = pt_type_new(PT_CLASS_ARG, 1, var);
		if (UNEXPECTED(arg.isUndef())) return zv::Val();
		zv::Arr args = zv::Arr::create(1);
		args.push(arg.ref());
		zv::Args callArgs{nameNode.raw(), args.raw()};
		return pt_type_new(PT_CLASS_FUNC_CALL, 2, callArgs);
	}

	/* (twin 3468) */
	zv::Val getStateType(zend_object *expr) { return resolveScopeStateType(expr, slotBool(PT_MS_PROP_NATIVE_TYPES_PROMOTED)); }

	/* private (twin 3478) */
	zv::Val getScopeStateNativeType(zend_object *expr) { return resolveScopeStateType(expr, true); }

	/* (twin 3625) */
	zv::Val specifyExpressionType(zend_object *expr, zval *type, zval *nativeType, zval *certainty)
	{
		bool noop;
		if (UNEXPECTED(!isSpecifyExpressionTypeNoop(expr, type, noop))) return zv::Val();
		if (noop) return self_();
		zv::Val scope = openSpecificationScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "specifyExpressionTypeInPlace");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		if (UNEXPECTED(!otherSpecifyInPlace(scopeObject, expr, type, nativeType, certainty))) return zv::Val();
		return scope;
	}

	/* $scope->specifyExpressionTypeInPlace(...) on any scope object */
	static bool otherSpecifyInPlace(zend_object *scopeObject, zend_object *expr, zval *type, zval *nativeType, zval *certainty, zval *narrowedFrom = NULL, zval *nativeNarrowedFrom = NULL)
	{
		zval nullZv;
		ZVAL_NULL(&nullZv);
		zv::Args args{expr, type, nativeType, certainty, narrowedFrom != NULL ? narrowedFrom : &nullZv, nativeNarrowedFrom != NULL ? nativeNarrowedFrom : &nullZv};
		zv::Val result = otherPrivate(scopeObject, PT_LC("specifyexpressiontypeinplace"), 6, args, [&](MutatingScope &other) {
			if (UNEXPECTED(!other.specifyExpressionTypeInPlace(expr, type, nativeType, certainty, narrowedFrom, nativeNarrowedFrom))) return zv::Val();
			return zv::Val::null();
		});
		return EXPECTED(!result.isUndef());
	}

	/* private (twin 3637) — an unpublished copy of this scope that in-place
	 * specification may mutate */
	zv::Val openSpecificationScope()
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		/* the twin passes $this->inFirstLevelStatement, not the getter */
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		return scopeFactoryCreate(a);
	}

	/* private (twin 3660); false = pending exception */
	[[nodiscard]] bool isSpecifyExpressionTypeNoop(zend_object *expr, zval *type, bool &out)
	{
		out = false;
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		bool isScalar;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_SCALAR, isScalar))) return false;
		if (isScalar) {
			out = true;
			return true;
		}
		bool isConstFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_CONST_FETCH, isConstFetch))) return false;
		if (isConstFetch) {
			zv::Ref name = nodeProp(expr, PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return false;
			if (UNEXPECTED(!name.deref().isObject())) {
				zend_throw_error(NULL, "Call to a member function toString() on %s", zend_zval_value_name(name.deref().raw()));
				return false;
			}
			zv::Val nameString = pt_name_node_to_string(name.deref().raw());
			if (UNEXPECTED(nameString.isUndef())) return false;
			zend_string *raw = zval_get_string(nameString.raw());
			if (UNEXPECTED(raw == NULL)) return false;
			zend_string *lowered = zend_string_tolower(raw);
			zend_string_release(raw);
			bool isConstant = zend_string_equals_literal(lowered, "true")
				|| zend_string_equals_literal(lowered, "false")
				|| zend_string_equals_literal(lowered, "null");
			zend_string_release(lowered);
			if (isConstant) {
				out = true;
				return true;
			}
		}

		bool isFuncCall;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_FUNC_CALL, isFuncCall))) return false;
		if (!isFuncCall) return true;
		zv::Ref name = nodeProp(expr, PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return false;
		bool isName;
		if (UNEXPECTED(!isInstance(name.deref(), PT_CLASS_NAME, isName))) return false;
		if (!isName) return true;
		if (UNEXPECTED(Z_TYPE_P(type) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isFalse() on %s", zend_zval_value_name(type));
			return false;
		}
		zv::Val isFalse = pt_type_call(Z_OBJ_P(type), PT_LC("isfalse"), 0, NULL);
		if (UNEXPECTED(isFalse.isUndef())) return false;
		if (pt_type_trinary_value(isFalse.raw()) != PT_TRI_YES) return EXPECTED(EG(exception) == NULL);
		zv::Ref provider = service(PT_MSS_REFLECTION_PROVIDER);
		if (UNEXPECTED(!provider.isObject())) {
			(void) uninitializedProperty("reflectionProvider");
			return false;
		}
		zv::Args resolveArgs{name.deref().raw(), thisZval()};
		zv::Val functionName = pt_type_call(provider.asObject(), PT_LC("resolvefunctionname"), 2, resolveArgs);
		if (UNEXPECTED(functionName.isUndef())) return false;
		if (functionName.ref().isNull()) return true;
		zend_string *raw = zval_get_string(functionName.raw());
		if (UNEXPECTED(raw == NULL)) return false;
		zend_string *lowered = zend_string_tolower(raw);
		zend_string_release(raw);
		out = zend_string_equals_literal(lowered, "is_dir")
			|| zend_string_equals_literal(lowered, "is_file")
			|| zend_string_equals_literal(lowered, "file_exists");
		zend_string_release(lowered);
		return true;
	}

	/* private (twin 3692) — writes straight into this scope's holder maps;
	 * only to be called on an unpublished scope (openSpecificationScope());
	 * false = pending exception */
	[[nodiscard]] bool specifyExpressionTypeInPlace(zend_object *expr, zval *type, zval *nativeType, zval *certainty, zval *narrowedFrom = NULL, zval *nativeNarrowedFrom = NULL)
	{
		bool noop;
		if (UNEXPECTED(!isSpecifyExpressionTypeNoop(expr, type, noop))) return false;
		if (noop) return true;

		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		bool isArrayDimFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_ARRAY_DIM_FETCH, isArrayDimFetch))) return false;
		if (isArrayDimFetch) {
			zv::Ref dim = nodeProp(expr, PT_LC("dim"));
			zv::Ref var = nodeProp(expr, PT_LC("var"));
			if (UNEXPECTED(dim.raw() == NULL || var.raw() == NULL)) return false;
			bool skipped = false;
			if (!dim.deref().isNull()) {
				for (int classIdx : { PT_CLASS_ASSIGN_EXPR, PT_CLASS_ASSIGN_REF_EXPR, PT_CLASS_ASSIGN_OP_EXPR }) {
					bool is;
					if (UNEXPECTED(!isInstance(dim.deref(), classIdx, is))) return false;
					if (!is) continue;
					// the assignment has already run, evaluating it here would repeat it
					dim = nodeProp(dim.deref().asObject(), PT_LC("var"));
					if (UNEXPECTED(dim.raw() == NULL)) return false;
					break;
				}
				for (int classIdx : { PT_CLASS_LIST_EXPR, PT_CLASS_PRE_INC, PT_CLASS_PRE_DEC, PT_CLASS_POST_DEC, PT_CLASS_POST_INC }) {
					bool is;
					if (UNEXPECTED(!isInstance(dim.deref(), classIdx, is))) return false;
					if (is) {
						skipped = true;
						break;
					}
				}
			}
			if (!dim.deref().isNull() && !skipped) {
				if (UNEXPECTED(!dim.deref().isObject() || !var.deref().isObject())) {
					pt_throw_should_not_happen();
					return false;
				}
				if (UNEXPECTED(!specifyArrayDimVarInPlace(dim.deref().asObject(), var.deref().asObject(), type, certainty))) return false;
			}
		}

		if (pt_type_trinary_value(certainty) == PT_TRI_NO) {
			pt_throw_should_not_happen();
			return false;
		}
		if (UNEXPECTED(EG(exception))) return false;

		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return false;
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		zend_long certaintyValue = pt_type_trinary_value(certainty);
		if (UNEXPECTED(certaintyValue < 0)) return false;
		/* the new holder keeps the value the previous one was narrowed from,
		 * or $narrowedFrom when the expression was not tracked yet */
		zval holder;
		zval *existing = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw()), key.get());
		if (existing != NULL) {
			pt_holder_narrow(zv::Ref(existing).deref().raw(), &exprZv, type, certaintyValue, &holder);
		} else {
			pt_holder_create_narrowed(&holder, &exprZv, type, certaintyValue, narrowedFrom);
		}
		zv::Val ownedHolder = zv::Val::adopt(holder);
		zval nativeHolder;
		zval *nativeTableZv = slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).deref().raw();
		zval *existingNative = Z_TYPE_P(nativeTableZv) == IS_ARRAY ? zend_symtable_find(Z_ARRVAL_P(nativeTableZv), key.get()) : NULL;
		if (existingNative != NULL) {
			pt_holder_narrow(zv::Ref(existingNative).deref().raw(), &exprZv, nativeType, certaintyValue, &nativeHolder);
		} else {
			pt_holder_create_narrowed(&nativeHolder, &exprZv, nativeType, certaintyValue, nativeNarrowedFrom);
		}
		zv::Val ownedNativeHolder = zv::Val::adopt(nativeHolder);
		if (UNEXPECTED(!writeScopeTable(self, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), key.get(), ownedHolder.raw())
			|| !writeScopeTable(self, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), key.get(), ownedNativeHolder.raw()))) {
			return false;
		}

		bool isAlwaysRemembered;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_ALWAYS_REMEMBERED_EXPR, isAlwaysRemembered))) return false;
		if (!isAlwaysRemembered) return true;
		zv::Ref inner = nodeProp(expr, PT_LC("expr"));
		if (UNEXPECTED(inner.raw() == NULL)) return false;
		if (UNEXPECTED(!inner.deref().isObject())) {
			pt_throw_should_not_happen();
			return false;
		}
		return specifyExpressionTypeInPlace(inner.deref().asObject(), type, nativeType, certainty, narrowedFrom, nativeNarrowedFrom);
	}

	/* `$certainty->yes() && $type->isNull()->no()`: the narrowed offset is
	 * there. false = pending exception */
	[[nodiscard]] static bool narrowsToExistingOffset(zval *type, zval *certainty, bool &out)
	{
		out = false;
		zend_long certaintyValue = pt_type_trinary_value(certainty);
		if (UNEXPECTED(certaintyValue < 0)) return false;
		if (certaintyValue != PT_TRI_YES) return true;
		if (UNEXPECTED(Z_TYPE_P(type) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isNull() on %s", zend_zval_value_name(type));
			return false;
		}
		zend_long isNull = pt_type_op_trinary(Z_OBJ_P(type), PT_OP_IS_NULL, 0, NULL);
		if (UNEXPECTED(isNull < 0)) return false;
		out = isNull == PT_TRI_NO;
		return true;
	}

	/* (twin removeArraysWithoutOffsetValueType()) the union without the
	 * arrays whose values at $dimType cannot be $offsetValueType; $varType
	 * itself when none or all of them go or only null stays. UNDEF = pending exception */
	[[nodiscard]] static zv::Val removeArraysWithoutOffsetValueType(zval *varType, zval *dimType, zval *offsetValueType)
	{
		if (Z_TYPE_P(varType) != IS_OBJECT || pt_ce_union_type == NULL || !instanceof_function(Z_OBJCE_P(varType), pt_ce_union_type)
			|| (pt_ce_benevolent_union_type != NULL && instanceof_function(Z_OBJCE_P(varType), pt_ce_benevolent_union_type))) {
			return zv::Val::copyOf(zv::Ref(varType));
		}
		bool isTemplate;
		if (UNEXPECTED(!isInstance(zv::Ref(varType), PT_CLASS_TEMPLATE_TYPE, isTemplate))) return zv::Val();
		if (isTemplate) return zv::Val::copyOf(zv::Ref(varType));

		zv::Val types = pt_type_op(Z_OBJ_P(varType), PT_OP_GET_TYPES, 0, NULL);
		if (UNEXPECTED(types.isUndef())) return zv::Val();
		// borrowed from types, which outlives the union() call
		std::vector<zval> kept;
		uint32_t count = 0;
		for (zv::ArrayEntry entry : zv::ArrRef(types.raw())) {
			count++;
			zval *member = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(member) != IS_OBJECT)) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_long isArray = pt_type_op_trinary(Z_OBJ_P(member), PT_OP_IS_ARRAY, 0, NULL);
			if (UNEXPECTED(isArray < 0)) return zv::Val();
			if (isArray == PT_TRI_YES) {
				zv::Val memberValueType = pt_type_op(Z_OBJ_P(member), PT_OP_GET_OFFSET_VALUE_TYPE, 1, dimType);
				if (UNEXPECTED(memberValueType.isUndef())) return zv::Val();
				zv::Val isSuperType = pt_type_op(Z_OBJ_P(offsetValueType), PT_OP_IS_SUPER_TYPE_OF, 1, memberValueType.raw());
				if (UNEXPECTED(isSuperType.isUndef())) return zv::Val();
				zend_long isSuperTypeValue = pt_type_result_trinary(isSuperType.raw());
				if (UNEXPECTED(isSuperTypeValue < 0)) return zv::Val();
				if (isSuperTypeValue == PT_TRI_NO) continue;
			}
			kept.push_back(*member);
		}
		if (kept.empty() || kept.size() == count) return zv::Val::copyOf(zv::Ref(varType));

		zv::Val keptType = pt_type_combinator_union((uint32_t) kept.size(), kept.data());
		if (UNEXPECTED(keptType.isUndef())) return zv::Val();
		zend_long isNull = pt_type_op_trinary(Z_OBJ_P(keptType.raw()), PT_OP_IS_NULL, 0, NULL);
		if (UNEXPECTED(isNull < 0)) return zv::Val();
		// null does not have the value either
		return isNull == PT_TRI_YES ? zv::Val::copyOf(zv::Ref(varType)) : std::move(keptType);
	}

	/* (twin narrowKeyToOffsetsWithValueType()) a key with a few known values
	 * narrowed in place to the ones whose value in the constant array can be
	 * the value at the offset; false = pending exception */
	[[nodiscard]] bool narrowKeyToOffsetsWithValueType(zend_object *dim, zval *varType, zval *offsetValueType)
	{
		zend_long isConstantArray = pt_type_op_trinary(Z_OBJ_P(varType), PT_OP_IS_CONSTANT_ARRAY, 0, NULL);
		if (UNEXPECTED(isConstantArray < 0)) return false;
		if (isConstantArray == PT_TRI_NO) return true;
		zv::Val dimType = getScopeStateType(dim);
		if (UNEXPECTED(dimType.isUndef())) return false;
		if (UNEXPECTED(!dimType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getFiniteTypes() on %s", zend_zval_value_name(dimType.raw()));
			return false;
		}
		zv::Val keys = pt_type_call(dimType.ref().asObject(), PT_LC("getfinitetypes"), 0, NULL);
		if (UNEXPECTED(keys.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(keys.raw()) != IS_ARRAY)) {
			pt_throw_should_not_happen();
			return false;
		}
		uint32_t keyCount = zend_hash_num_elements(Z_ARRVAL_P(keys.raw()));
		if (keyCount < 2 || keyCount > PT_MS_OFFSET_KEYS_LIMIT) return true;
		// borrowed from keys, which outlives the union() call
		std::vector<zval> matchingKeys;
		for (zv::ArrayEntry entry : zv::ArrRef(keys.raw())) {
			zval *key = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(key) != IS_OBJECT)) {
				pt_throw_should_not_happen();
				return false;
			}
			zv::Val arrayKey = pt_type_op(Z_OBJ_P(key), PT_OP_TO_ARRAY_KEY, 0, NULL);
			if (UNEXPECTED(arrayKey.isUndef())) return false;
			zend_long hasOffset = pt_type_op_trinary(Z_OBJ_P(varType), PT_OP_HAS_OFFSET_VALUE_TYPE, 1, arrayKey.raw());
			if (UNEXPECTED(hasOffset < 0)) return false;
			if (hasOffset == PT_TRI_NO) continue;
			zv::Val keyValueType = pt_type_op(Z_OBJ_P(varType), PT_OP_GET_OFFSET_VALUE_TYPE, 1, arrayKey.raw());
			if (UNEXPECTED(keyValueType.isUndef())) return false;
			zv::Val isSuperType = pt_type_op(Z_OBJ_P(offsetValueType), PT_OP_IS_SUPER_TYPE_OF, 1, keyValueType.raw());
			if (UNEXPECTED(isSuperType.isUndef())) return false;
			zend_long isSuperTypeValue = pt_type_result_trinary(isSuperType.raw());
			if (UNEXPECTED(isSuperTypeValue < 0)) return false;
			if (isSuperTypeValue == PT_TRI_NO) continue;
			matchingKeys.push_back(*key);
		}
		if (matchingKeys.empty() || matchingKeys.size() == keyCount) return true;

		zv::Val matchingKeyType = pt_type_combinator_union((uint32_t) matchingKeys.size(), matchingKeys.data());
		if (UNEXPECTED(matchingKeyType.isUndef())) return false;
		zv::Val dimNativeType = getScopeStateNativeType(dim);
		if (UNEXPECTED(dimNativeType.isUndef())) return false;
		return specifyExpressionTypeInPlace(dim, matchingKeyType.raw(), dimNativeType.raw(), pt_trinary_singleton(PT_TRI_YES));
	}

	/* the ArrayDimFetch arm of specifyExpressionTypeInPlace(): the var's
	 * offset-accessible narrowing, applied in place */
	bool specifyArrayDimVarInPlace(zend_object *dim, zend_object *var, zval *type, zval *certainty)
	{
		zv::Val rawDimType = getScopeStateType(dim);
		if (UNEXPECTED(rawDimType.isUndef())) return false;
		if (UNEXPECTED(!rawDimType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function toArrayKey() on %s", zend_zval_value_name(rawDimType.raw()));
			return false;
		}
		zv::Val dimType = pt_type_op(rawDimType.ref().asObject(), PT_OP_TO_ARRAY_KEY, 0, NULL);
		if (UNEXPECTED(dimType.isUndef())) return false;
		if (UNEXPECTED(!dimType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function isInteger() on %s", zend_zval_value_name(dimType.raw()));
			return false;
		}
		zend_long dimIsInteger = pt_type_op_trinary(dimType.ref().asObject(), PT_OP_IS_INTEGER, 0, NULL);
		if (UNEXPECTED(dimIsInteger < 0)) return false;
		if (dimIsInteger != PT_TRI_YES) {
			zend_long dimIsString = pt_type_op_trinary(dimType.ref().asObject(), PT_OP_IS_STRING, 0, NULL);
			if (UNEXPECTED(dimIsString < 0)) return false;
			if (dimIsString != PT_TRI_YES) {
				bool narrows;
				if (UNEXPECTED(!narrowsToExistingOffset(type, certainty, narrows))) return false;
				if (!narrows) return true;
				zv::Val otherKeyVarType = getScopeStateType(var);
				if (UNEXPECTED(otherKeyVarType.isUndef())) return false;
				zv::Val narrowedVarType = removeArraysWithoutOffsetValueType(otherKeyVarType.raw(), dimType.raw(), type);
				if (UNEXPECTED(narrowedVarType.isUndef())) return false;
				if (Z_TYPE_P(narrowedVarType.raw()) == IS_OBJECT && Z_TYPE_P(otherKeyVarType.raw()) == IS_OBJECT && Z_OBJ_P(narrowedVarType.raw()) == Z_OBJ_P(otherKeyVarType.raw())) return true;
				zv::Val otherKeyVarNativeType = getScopeStateNativeType(var);
				if (UNEXPECTED(otherKeyVarNativeType.isUndef())) return false;
				return specifyExpressionTypeInPlace(var, narrowedVarType.raw(), otherKeyVarNativeType.raw(), certainty);
			}
		}

		zv::Val exprVarType = getScopeStateType(var);
		if (UNEXPECTED(exprVarType.isUndef())) return false;
		if (UNEXPECTED(!exprVarType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function isArray() on %s", zend_zval_value_name(exprVarType.raw()));
			return false;
		}
		zend_long isArray = pt_type_op_trinary(exprVarType.ref().asObject(), PT_OP_IS_ARRAY, 0, NULL);
		if (UNEXPECTED(isArray < 0)) return false;
		bool isMixed = pt_ce_mixed_type != NULL && instanceof_function(exprVarType.ref().asObject()->ce, pt_ce_mixed_type);
		if (isMixed || isArray == PT_TRI_NO) return true;

		zv::Val varType = zv::Val::copyOf(exprVarType.ref());
		if (isArray != PT_TRI_YES) {
			zv::Val accessible = dimIsInteger == PT_TRI_YES
				? pt_static_type_factory_int_offset_accessible()
				: pt_static_type_factory_general_offset_accessible();
			if (UNEXPECTED(accessible.isUndef())) return false;
			zv::Args args{exprVarType.raw(), accessible.raw()};
			varType = pt_type_combinator_intersect(2, args);
			if (UNEXPECTED(varType.isUndef())) return false;
		}

		zend_class_entry *dimCe = dimType.ref().asObject()->ce;
		if ((pt_ce_constant_integer_type != NULL && instanceof_function(dimCe, pt_ce_constant_integer_type))
			|| (pt_ce_constant_string_type != NULL && instanceof_function(dimCe, pt_ce_constant_string_type))) {
			bool complex_;
			if (UNEXPECTED(!isComplexUnionType(varType.raw(), complex_))) return false;
			if (!complex_) {
				zval hasOffsetZv;
				if (UNEXPECTED(!pt_has_offset_value_type_new(&hasOffsetZv, dimType.raw(), type))) return false;
				zv::Val hasOffset = zv::Val::adopt(hasOffsetZv);
				zv::Args args{varType.raw(), hasOffset.raw()};
				zv::Val narrowed = pt_type_combinator_intersect(2, args);
				if (UNEXPECTED(narrowed.isUndef())) return false;
				varType = std::move(narrowed);
			}
		} else {
			bool narrows;
			if (UNEXPECTED(!narrowsToExistingOffset(type, certainty, narrows))) return false;
			if (narrows) {
				zv::Val narrowed = removeArraysWithoutOffsetValueType(varType.raw(), dimType.raw(), type);
				if (UNEXPECTED(narrowed.isUndef())) return false;
				varType = std::move(narrowed);
				if (UNEXPECTED(!narrowKeyToOffsetsWithValueType(dim, exprVarType.raw(), type))) return false;
			}
		}

		zend_long typeIsNull = pt_type_op_trinary(Z_OBJ_P(type), PT_OP_IS_NULL, 0, NULL);
		if (UNEXPECTED(typeIsNull < 0)) return false;
		if (typeIsNull != PT_TRI_NO) {
			bool offsetMightBeMissing = false;
			if (varType.ref().instanceOf(pt_ce_never_type)) {
				zv::Val withoutNull = pt_type_combinator_remove_null(exprVarType.raw());
				if (UNEXPECTED(withoutNull.isUndef())) return false;
				zend_long hasOffset = pt_type_op_trinary(withoutNull.ref().asObject(), PT_OP_HAS_OFFSET_VALUE_TYPE, 1, dimType.raw());
				if (UNEXPECTED(hasOffset < 0)) return false;
				offsetMightBeMissing = hasOffset != PT_TRI_YES;
			}
			if (offsetMightBeMissing) {
				// an offset that the array does not have is null
				varType = zv::Val::copyOf(exprVarType.ref());
			} else {
				bool varMightBeNull;
				if (UNEXPECTED(!pt_type_combinator_contains_null(exprVarType.raw(), varMightBeNull))) return false;
				if (varMightBeNull) {
					// an offset of null is null
					varType = pt_type_combinator_add_null(varType.raw());
					if (UNEXPECTED(varType.isUndef())) return false;
				}
			}
		}

		zv::Val varNativeType = getScopeStateNativeType(var);
		if (UNEXPECTED(varNativeType.isUndef())) return false;
		return specifyExpressionTypeInPlace(var, varType.raw(), varNativeType.raw(), certainty);
	}

	/* (twin 3757) */
	zv::Val assignExpression(zend_object *expr, zval *type, zval *nativeType)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val scope = self_();
		bool isPropertyFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_PROPERTY_FETCH, isPropertyFetch))) return zv::Val();
		if (isPropertyFetch) {
			std::vector<zv::Val> aliases;
			std::vector<zv::Val> aliasedFetchesWithFacts;
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, nameIsIdentifier))) return zv::Val();
			if (nameIsIdentifier) {
				std::vector<ObjectAliasEdge> edges;
				if (UNEXPECTED(!getObjectAliasEdges(edges))) return zv::Val();
				if (!edges.empty()) {
					zv::Ref fetchedOn = nodeProp(expr, PT_LC("var"));
					zv::Ref name = nodeProp(expr, PT_LC("name"));
					if (UNEXPECTED(fetchedOn.raw() == NULL || name.raw() == NULL)) return zv::Val();
					std::vector<ObjectAliasMember> members;
					if (UNEXPECTED(!findObjectAliasClass(fetchedOn.deref().raw(), edges, members))) return zv::Val();
					std::vector<zval *> names{name.deref().raw()};
					HashTable *expressionTypes = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw());
					for (ObjectAliasMember &member : members) {
						aliases.push_back(zv::Val::copyOf(zv::Ref(member.expr.raw())));
						zv::Val aliasedFetch = objectAliasFetchChain(member.expr.raw(), names);
						if (UNEXPECTED(aliasedFetch.isUndef())) return zv::Val();
						zv::Str aliasedFetchKey;
						if (UNEXPECTED(!objectAliasNodeKey(aliasedFetch.raw(), aliasedFetchKey))) return zv::Val();
						if (member.certainty != PT_TRI_YES) continue;
						zval *holder = zend_symtable_find(expressionTypes, aliasedFetchKey.get());
						if (holder == NULL) continue;
						zend_long holderCertaintyValue = holderCertainty(zv::Ref(holder));
						if (UNEXPECTED(holderCertaintyValue < 0)) return zv::Val();
						if (holderCertaintyValue != PT_TRI_YES) continue;
						aliasedFetchesWithFacts.push_back(std::move(aliasedFetch));
					}
				}
			}

			/* invalidateExpression() also forgets the property on every alias of $expr->var */
			scope = thisInvalidateExpression(&exprZv, false, NULL, false);
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			zend_object *scopeObject = requireObject(scope, "invalidateMethodsOnExpression");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			zv::Ref var = nodeProp(expr, PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
			if (UNEXPECTED(!var.deref().isObject())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_object *varObject = var.deref().asObject();
			zval varZv;
			ZVAL_OBJ(&varZv, varObject);
			scope = otherPrivate(scopeObject, PT_LC("invalidatemethodsonexpression"), 1, &varZv, [&](MutatingScope &other) {
				return other.invalidateMethodsOnExpression(varObject);
			});
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			for (zv::Val &alias : aliases) {
				scopeObject = requireObject(scope, "invalidateMethodsOnExpression");
				if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
				zend_object *aliasObject = alias.ref().asObject();
				scope = otherPrivate(scopeObject, PT_LC("invalidatemethodsonexpression"), 1, alias.raw(), [&](MutatingScope &other) {
					return other.invalidateMethodsOnExpression(aliasObject);
				});
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
			/* a remembered fact about the same property of an alias now holds the written value */
			for (zv::Val &aliasedFetch : aliasedFetchesWithFacts) {
				scopeObject = requireObject(scope, "specifyExpressionType");
				if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
				scope = otherSpecifyAssignedExpressionType(scopeObject, aliasedFetch.ref().asObject(), type, nativeType);
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
		} else {
			bool invalidate;
			if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_STATIC_PROPERTY_FETCH, invalidate))) return zv::Val();
			if (!invalidate) {
				if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_VARIABLE, invalidate))) return zv::Val();
			}
			if (invalidate) {
				scope = thisInvalidateExpression(&exprZv, false, NULL, false);
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
		}

		zend_object *scopeObject = requireObject(scope, "specifyAssignedExpressionType");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		return otherSpecifyAssignedExpressionType(scopeObject, expr, type, nativeType);
	}

	/* $scope->specifyAssignedExpressionType(...) on any scope object */
	static zv::Val otherSpecifyAssignedExpressionType(zend_object *scopeObject, zend_object *expr, zval *type, zval *nativeType)
	{
		zv::Args args{expr, type, nativeType};
		return otherPrivate(scopeObject, PT_LC("specifyassignedexpressiontype"), 3, args, [&](MutatingScope &other) {
			return other.specifyAssignedExpressionType(expr, type, nativeType);
		});
	}

	/* private (twin) — specifyExpressionType() of a written value, which is
	 * not a narrowing of the one it replaces */
	zv::Val specifyAssignedExpressionType(zend_object *expr, zval *type, zval *nativeType)
	{
		bool noop;
		if (UNEXPECTED(!isSpecifyExpressionTypeNoop(expr, type, noop))) return zv::Val();
		if (noop) return self_();
		zv::Val scope = openSpecificationScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "specifyExpressionTypeInPlace");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = MutatingScope(scopeObject).thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		if (UNEXPECTED(!writeScopeTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), key.get(), NULL)
			|| !writeScopeTable(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), key.get(), NULL))) {
			return zv::Val();
		}
		if (UNEXPECTED(!otherSpecifyInPlace(scopeObject, expr, type, nativeType, pt_trinary_singleton(PT_TRI_YES)))) return zv::Val();
		return scope;
	}

	/* private (twin 3382): assignExpression() for a value that overwrites
	 * what an already existing offset holds - a byref alias write or a
	 * setAlwaysOverwriteTypes() specification. An ArrayDimFetch gets the
	 * value written into the containing array (setExistingOffsetValueType()
	 * all the way up) instead of the parent being narrowed with
	 * HasOffsetValueType(dim, value), which collapses to never when the
	 * parent still holds the offset's previous constant value. */
	zv::Val overwriteExpression(zval *expr, zval *type, zval *nativeType)
	{
		bool isArrayDimFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_ARRAY_DIM_FETCH, isArrayDimFetch))) return zv::Val();
		zv::Ref dim(NULL);
		if (isArrayDimFetch) {
			dim = nodeProp(Z_OBJ_P(expr), PT_LC("dim"));
			if (UNEXPECTED(dim.raw() == NULL)) return zv::Val();
		}
		if (!isArrayDimFetch || dim.deref().isNull()) return thisAssignExpression(expr, type, nativeType);

		zv::Ref var = nodeProp(Z_OBJ_P(expr), PT_LC("var"));
		if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
		zv::Val dimType = thisGetType(dim.deref().raw());
		if (UNEXPECTED(dimType.isUndef())) return zv::Val();

		zv::Val varType = thisGetType(var.deref().raw());
		if (UNEXPECTED(varType.isUndef())) return zv::Val();
		if (UNEXPECTED(!varType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function setExistingOffsetValueType() on %s", zend_zval_value_name(varType.raw()));
			return zv::Val();
		}
		zv::Args typeArgs{dimType.raw(), type};
		zv::Val newVarType = pt_type_call(varType.ref().asObject(), PT_LC("setexistingoffsetvaluetype"), 2, typeArgs);
		if (UNEXPECTED(newVarType.isUndef())) return zv::Val();

		zv::Val varNativeType = thisGetNativeType(var.deref().raw());
		if (UNEXPECTED(varNativeType.isUndef())) return zv::Val();
		if (UNEXPECTED(!varNativeType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function setExistingOffsetValueType() on %s", zend_zval_value_name(varNativeType.raw()));
			return zv::Val();
		}
		zv::Args nativeTypeArgs{dimType.raw(), nativeType};
		zv::Val newVarNativeType = pt_type_call(varNativeType.ref().asObject(), PT_LC("setexistingoffsetvaluetype"), 2, nativeTypeArgs);
		if (UNEXPECTED(newVarNativeType.isUndef())) return zv::Val();

		zv::Val scope = overwriteExpression(var.deref().raw(), newVarType.raw(), newVarNativeType.raw());
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "specifyAssignedExpressionType");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		return otherSpecifyAssignedExpressionType(scopeObject, Z_OBJ_P(expr), type, nativeType);
	}

	/* (twin 3785) */
	zv::Val assignInitializedProperty(zval *fetchedOnType, zend_string *propertyName)
	{
		bool inClass;
		if (UNEXPECTED(!thisIsInClass(inClass))) return zv::Val();
		if (!inClass) return self_();
		zv::Val thisType = pt_type_call_static_ce(pt_ce_type_utils, PT_LC("findthistype"), 1, fetchedOnType);
		if (UNEXPECTED(thisType.isUndef())) return zv::Val();
		if (thisType.ref().isNull()) return self_();
		zv::Args propertyArgs{fetchedOnType, propertyName};
		zv::Val propertyReflection = thisCallByName(PT_LC("getinstancepropertyreflection"), 2, propertyArgs);
		if (UNEXPECTED(propertyReflection.isUndef())) return zv::Val();
		if (propertyReflection.ref().isNull()) return self_();
		if (UNEXPECTED(!propertyReflection.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getDeclaringClass() on %s", zend_zval_value_name(propertyReflection.raw()));
			return zv::Val();
		}
		zv::Val declaringClass = pt_extended_property_reflection_call(propertyReflection.raw(), PT_PROP_GET_DECLARING_CLASS);
		if (UNEXPECTED(declaringClass.isUndef())) return zv::Val();
		if (UNEXPECTED(!declaringClass.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(declaringClass.raw()));
			return zv::Val();
		}
		zv::Val classReflection = thisGetClassReflection();
		if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
		if (UNEXPECTED(!classReflection.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(classReflection.raw()));
			return zv::Val();
		}
		zv::Val ownName = pt_class_reflection_get_name(classReflection.ref().asObject());
		zv::Val declaringName = pt_class_reflection_get_name(declaringClass.ref().asObject());
		if (UNEXPECTED(ownName.isUndef() || declaringName.isUndef())) return zv::Val();
		if (!ownName.ref().isString() || !declaringName.ref().isString() || !zend_string_equals(ownName.ref().asString(), declaringName.ref().asString())) {
			return self_();
		}
		zval propertyNameZv;
		ZVAL_STR(&propertyNameZv, propertyName);
		zv::Val hasNativeProperty = pt_type_call(declaringClass.ref().asObject(), PT_LC("hasnativeproperty"), 1, &propertyNameZv);
		if (UNEXPECTED(hasNativeProperty.isUndef())) return zv::Val();
		if (!zend_is_true(hasNativeProperty.raw())) return self_();

		zv::Val initializationExpr = pt_type_new(PT_CLASS_PROPERTY_INITIALIZATION_EXPR, 1, &propertyNameZv);
		if (UNEXPECTED(initializationExpr.isUndef())) return zv::Val();
		zval mixedZv, nativeMixedZv;
		if (UNEXPECTED(!pt_mixed_type_new(&mixedZv) || !pt_mixed_type_new(&nativeMixedZv))) return zv::Val();
		zv::Val mixedType = zv::Val::adopt(mixedZv);
		zv::Val nativeMixedType = zv::Val::adopt(nativeMixedZv);
		zv::Val scope = thisAssignExpression(initializationExpr.raw(), mixedType.raw(), nativeMixedType.raw());
		if (UNEXPECTED(scope.isUndef())) return zv::Val();

		zend_object *scopeObject = requireObject(scope, "getFunction");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zv::Val function = pt_type_call(scopeObject, PT_LC("getfunction"), 0, NULL);
		if (UNEXPECTED(function.isUndef())) return zv::Val();
		bool isMethod;
		if (UNEXPECTED(!isInstance(function.ref(), PT_CLASS_METHOD_REFLECTION, isMethod))) return zv::Val();
		if (!isMethod) return scope;
		zv::Val functionName = pt_type_call(function.ref().asObject(), PT_LC("getname"), 0, NULL);
		if (UNEXPECTED(functionName.isUndef())) return zv::Val();
		zend_string *raw = zval_get_string(functionName.raw());
		if (UNEXPECTED(raw == NULL)) return zv::Val();
		zend_string *lowered = zend_string_tolower(raw);
		zend_string_release(raw);
		bool isClone = zend_string_equals_literal(lowered, "__clone");
		zend_string_release(lowered);
		if (!isClone) return scope;
		/* $scope->getPhpVersion()->supportsReadonlyPropertyReinitializationOnClone()->yes() */
		zend_long supports = pt_mutating_scope_php_versions_trinary(scopeObject, PT_LC("supportsreadonlypropertyreinitializationonclone"));
		if (UNEXPECTED(supports < 0)) return zv::Val();
		if (supports != PT_TRI_YES) return scope;
		zv::Val reinitializationExpr = pt_type_new(PT_CLASS_CLONE_REINITIALIZATION_EXPR, 1, &propertyNameZv);
		if (UNEXPECTED(reinitializationExpr.isUndef())) return zv::Val();
		zval cloneMixedZv, cloneNativeMixedZv;
		if (UNEXPECTED(!pt_mixed_type_new(&cloneMixedZv) || !pt_mixed_type_new(&cloneNativeMixedZv))) return zv::Val();
		zv::Val cloneMixed = zv::Val::adopt(cloneMixedZv);
		zv::Val cloneNativeMixed = zv::Val::adopt(cloneNativeMixedZv);
		return otherAssignExpression(scope, reinitializationExpr.raw(), cloneMixed.raw(), cloneNativeMixed.raw());
	}

	/* (twin invalidateExpression()) */
	zv::Val invalidateExpression(zval *expressionToInvalidate, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, zval *preservedPropertyNames, zval *writtenArrayKey)
	{
		zv::Val scope = invalidateExpressionWithoutAliases(expressionToInvalidate, requireMoreCharacters, invalidatingClass, keepPropertyFetches, preservedPropertyNames, writtenArrayKey);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		std::vector<ObjectAliasEdge> edges;
		if (UNEXPECTED(!getObjectAliasEdges(edges))) return zv::Val();
		if (edges.empty()) return scope;

		std::vector<ObjectAliasTarget> targets;
		if (UNEXPECTED(!findObjectAliasInvalidationTargets(expressionToInvalidate, requireMoreCharacters, edges, targets))) return zv::Val();
		for (ObjectAliasTarget &target : targets) {
			zend_object *scopeObject = requireScope(scope, "invalidateExpressionWithoutAliases");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			scope = MutatingScope(scopeObject).invalidateExpressionWithoutAliases(target.expr.raw(), target.requireMoreCharacters, invalidatingClass, keepPropertyFetches, preservedPropertyNames, NULL);
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
		}
		targets.push_back(ObjectAliasTarget{zv::Val::copyOf(zv::Ref(expressionToInvalidate)), requireMoreCharacters});

		zend_object *scopeObject = requireScope(scope, "reconnectObjectAliases");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		return MutatingScope(scopeObject).reconnectObjectAliases(edges, targets);
	}

	/* {{{ object aliases (twin assignObjectAlias() .. reconnectObjectAliases()) */

	struct ObjectAliasEdge
	{
		zv::Str key;
		zv::Val a;
		zv::Str aKey;
		zv::Val b;
		zv::Str bKey;
		zend_long certainty;
	};

	struct ObjectAliasMember
	{
		zv::Str key;
		zv::Val expr;
		zend_long certainty;
	};

	struct ObjectAliasPrefix
	{
		zv::Str key;
		/* the number of property fetches from this prefix to the expression, see objectAliasFetchChainNames() */
		size_t depth;
	};

	struct ObjectAliasTarget
	{
		zv::Val expr;
		bool requireMoreCharacters;
	};

	struct ZendStringHash
	{
		size_t operator()(zend_string *s) const { return (size_t) ZSTR_HASH(s); }
	};

	struct ZendStringEquals
	{
		bool operator()(zend_string *a, zend_string *b) const { return zend_string_equals(a, b); }
	};

	typedef std::unordered_set<zend_string *, ZendStringHash, ZendStringEquals> ZendStringSet;

	/* a scope result that the alias walk keeps calling private methods on */
	static zend_object *requireScope(zv::Val &value, const char *methodName)
	{
		zend_object *object = requireObject(value, methodName);
		if (UNEXPECTED(object == NULL)) return NULL;
		if (UNEXPECTED(!instanceof_function(object->ce, pt_ce_mutating_scope))) {
			pt_throw_should_not_happen();
			return NULL;
		}
		return object;
	}

	[[nodiscard]] bool objectAliasNodeKey(zval *node, zv::Str &out)
	{
		zv::Val key = thisGetNodeKey(node);
		if (UNEXPECTED(key.isUndef())) return false;
		if (UNEXPECTED(!key.ref().isString())) {
			pt_throw_should_not_happen();
			return false;
		}
		out = zv::Str::copyOf(key.ref().asString());
		return true;
	}

	/* $this->assignObjectAlias($variableName, $assignedExpr, $certainty) */
	zv::Val thisAssignObjectAlias(zend_string *variableName, zval *assignedExpr, zend_long certainty)
	{
		zv::Args args{variableName, assignedExpr, pt_trinary_singleton(certainty)};
		return thisCall(PT_LC("assignobjectalias"), msAssignObjectAlias, 3, args, [&]() { return assignObjectAlias(variableName, assignedExpr, certainty); });
	}

	/* (twin assignObjectAlias()) */
	zv::Val assignObjectAlias(zend_string *variableName, zval *assignedExpr, zend_long certainty)
	{
		bool isTernary, isCoalesce;
		if (UNEXPECTED(!isInstance(zv::Ref(assignedExpr), PT_CLASS_TERNARY_EXPR, isTernary))) return zv::Val();
		if (UNEXPECTED(!isInstance(zv::Ref(assignedExpr), PT_CLASS_COALESCE_EXPR, isCoalesce))) return zv::Val();
		if (isTernary || isCoalesce) {
			/* either arm may be the assigned object */
			zv::Ref first = isTernary ? nodeProp(Z_OBJ_P(assignedExpr), PT_LC("if")) : nodeProp(Z_OBJ_P(assignedExpr), PT_LC("left"));
			if (UNEXPECTED(first.raw() == NULL)) return zv::Val();
			if (isTernary && first.deref().isNull()) {
				first = nodeProp(Z_OBJ_P(assignedExpr), PT_LC("cond"));
				if (UNEXPECTED(first.raw() == NULL)) return zv::Val();
			}
			zv::Ref second = isTernary ? nodeProp(Z_OBJ_P(assignedExpr), PT_LC("else")) : nodeProp(Z_OBJ_P(assignedExpr), PT_LC("right"));
			if (UNEXPECTED(second.raw() == NULL)) return zv::Val();
			zv::Val firstExpr = zv::Val::copyOf(first.deref());
			zv::Val secondExpr = zv::Val::copyOf(second.deref());
			zv::Val scope = thisAssignObjectAlias(variableName, firstExpr.raw(), PT_TRI_MAYBE);
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			zend_object *scopeObject = requireObject(scope, "assignObjectAlias");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			return pt_mutating_scope_assign_object_alias(scopeObject, variableName, secondExpr.raw(), PT_TRI_MAYBE);
		}

		zv::Str rootVariableName;
		if (UNEXPECTED(!getObjectAliasRootVariableName(assignedExpr, rootVariableName))) return zv::Val();
		if (rootVariableName.isNull() || zend_string_equals(rootVariableName.get(), variableName)) return self_();

		zval variableNameZv;
		ZVAL_STR(&variableNameZv, variableName);
		zv::Val variable = pt_type_new(PT_CLASS_VARIABLE, 1, &variableNameZv);
		if (UNEXPECTED(variable.isUndef())) return zv::Val();
		zv::Val variableType = thisGetType(variable.raw());
		if (UNEXPECTED(variableType.isUndef())) return zv::Val();
		if (UNEXPECTED(!variableType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function isObject() on %s", zend_zval_value_name(variableType.raw()));
			return zv::Val();
		}
		zend_long isObject = pt_type_call_trinary(variableType.ref().asObject(), PT_LC("isobject"), 0, NULL);
		if (UNEXPECTED(isObject < 0)) return zv::Val();
		if (isObject == PT_TRI_NO) return self_();

		return specifyObjectAlias(variable.raw(), assignedExpr, certainty);
	}

	/* (twin assignNarrowedFrom()) — the variable just assigned the value of
	 * $assignedExpr holds a narrowing of the value $assignedExpr was narrowed
	 * from */
	zv::Val assignNarrowedFrom(zend_string *variableName, zval *assignedExpr)
	{
		zv::Str exprString = zv::Str::adopt(zend_string_concat2("$", 1, ZSTR_VAL(variableName), ZSTR_LEN(variableName)));
		zv::Val assignedKey = thisGetNodeKey(assignedExpr);
		if (UNEXPECTED(assignedKey.isUndef())) return zv::Val();
		zend_string *assignedExprString = keyString(assignedKey);
		if (UNEXPECTED(assignedExprString == NULL)) return zv::Val();
		if (zend_string_equals(exprString.get(), assignedExprString)) return self_();

		zval *holder, *assignedHolder;
		bool qualifies;
		if (UNEXPECTED(!narrowedFromHolders(PT_MS_PROP_EXPRESSION_TYPES, exprString.get(), assignedExprString, holder, assignedHolder, qualifies))) return zv::Val();
		if (!qualifies) return self_();
		zval *nativeHolder, *nativeAssignedHolder;
		bool nativeQualifies;
		if (UNEXPECTED(!narrowedFromHolders(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, exprString.get(), assignedExprString, nativeHolder, nativeAssignedHolder, nativeQualifies))) return zv::Val();

		zv::Val scope = openSpecificationScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "assignNarrowedFrom");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		if (UNEXPECTED(!writeNarrowedFromHolder(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), exprString.get(), holder, assignedHolder))) return zv::Val();
		if (nativeQualifies && UNEXPECTED(!writeNarrowedFromHolder(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), exprString.get(), nativeHolder, nativeAssignedHolder))) return zv::Val();

		return scope;
	}

	/* $holder = $table[$exprString] ?? null, $assignedHolder =
	 * $table[$assignedExprString] ?? null, and whether both exist, the
	 * assigned one was narrowed and they hold equal types; false = pending
	 * exception */
	[[nodiscard]] bool narrowedFromHolders(uint32_t tableSlot, zend_string *exprString, zend_string *assignedExprString, zval *&holder, zval *&assignedHolder, bool &out)
	{
		out = false;
		zv::Ref table = slot(tableSlot).deref();
		holder = table.isArray() ? zend_symtable_find(Z_ARRVAL_P(table.raw()), exprString) : NULL;
		assignedHolder = table.isArray() ? zend_symtable_find(Z_ARRVAL_P(table.raw()), assignedExprString) : NULL;
		if (holder == NULL || assignedHolder == NULL) return true;
		zv::Val narrowedFrom = holderNarrowedFrom(zv::Ref(assignedHolder));
		if (UNEXPECTED(narrowedFrom.isUndef())) return false;
		if (narrowedFrom.ref().isNull()) return true;

		return pt_holder_equal_types(zv::Ref(holder).deref().raw(), zv::Ref(assignedHolder).deref().raw(), &out);
	}

	/* $scope-><table>[$exprString] = new ExpressionTypeHolder($holder->getExpr(),
	 * $holder->getType(), $holder->getCertainty(), $assignedHolder->getNarrowedFrom());
	 * false = pending exception */
	[[nodiscard]] static bool writeNarrowedFromHolder(zend_object *scopeObject, uint32_t tableSlot, const char *name, size_t len, zend_string *exprString, zval *holder, zval *assignedHolder)
	{
		zv::Val expr = holderExpr(zv::Ref(holder));
		if (UNEXPECTED(expr.isUndef())) return false;
		zv::Val type = holderType(zv::Ref(holder));
		if (UNEXPECTED(type.isUndef())) return false;
		zend_long certainty = holderCertainty(zv::Ref(holder));
		if (UNEXPECTED(certainty < 0)) return false;
		zv::Val narrowedFrom = holderNarrowedFrom(zv::Ref(assignedHolder));
		if (UNEXPECTED(narrowedFrom.isUndef())) return false;
		zval newHolder;
		pt_holder_create_narrowed(&newHolder, expr.raw(), type.raw(), certainty, narrowedFrom.raw());
		zv::Val ownedHolder = zv::Val::adopt(newHolder);

		return writeScopeTable(scopeObject, tableSlot, name, len, exprString, ownedHolder.raw());
	}

	/* (twin assignValueCopy()) — $expr, just assigned the value of
	 * $assignedExpr, holds the same value until either is written. A property
	 * can change without the scope noticing, so every read of it gets a new ID:
	 * variables with the same ID always hold the same value. */
	zv::Val assignValueCopy(zval *expr, zval *assignedExpr)
	{
		static const struct { uint32_t slot; const char *name; size_t len; } tables[2] = {
			{ PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes") },
			{ PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes") },
		};
		zval *exprs[2] = { expr, assignedExpr };
		zv::Val keyValues[2];
		zend_string *keys[2];
		for (int i = 0; i < 2; i++) {
			keyValues[i] = thisGetNodeKey(exprs[i]);
			if (UNEXPECTED(keyValues[i].isUndef())) return zv::Val();
			keys[i] = keyString(keyValues[i]);
			if (UNEXPECTED(keys[i] == NULL)) return zv::Val();
		}
		zv::Val holders[2][2];
		for (int i = 0; i < 2; i++) {
			for (int j = 0; j < 2; j++) {
				if (UNEXPECTED(!requireSlot(tables[j].slot, tables[j].name))) return zv::Val();
				zval *holder = zend_symtable_find(Z_ARRVAL_P(slot(tables[j].slot).deref().raw()), keys[i]);
				if (holder == NULL) return self_();
				holders[i][j] = zv::Val::copyOf(zv::Ref(holder).deref());
			}
			zend_long certainty = holderCertainty(holders[i][1].ref());
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			if (certainty != PT_TRI_YES) return self_();
		}

		zend_long valueId = 0;
		bool isVariable;
		if (UNEXPECTED(!isInstance(zv::Ref(assignedExpr), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
		if (isVariable && UNEXPECTED(!holderValueId(holders[1][0].ref(), valueId))) return zv::Val();
		if (valueId == 0) valueId = pt_holder_create_value_id();
		zv::Val scope = openSpecificationScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "assignValueCopy");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		for (int i = 0; i < 2; i++) {
			for (int j = 0; j < 2; j++) {
				zv::Val holder = holderWithValueId(holders[i][j].ref(), valueId);
				if (UNEXPECTED(holder.isUndef())) return zv::Val();
				if (UNEXPECTED(!writeScopeTable(scopeObject, tables[j].slot, tables[j].name, tables[j].len, keys[i], holder.raw()))) return zv::Val();
			}
		}

		return scope;
	}

	/* (twin assignForeachValueId()) */
	zv::Val assignForeachValueId(zend_string *variableName, zend_long valueId)
	{
		static const struct { uint32_t slot; const char *name; size_t len; } tables[2] = {
			{ PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes") },
			{ PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes") },
		};
		zv::Str boundKey = zv::Str::adopt(zend_string_concat2("$", 1, ZSTR_VAL(variableName), ZSTR_LEN(variableName)));
		zv::Val scope = openSpecificationScope();
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		zend_object *scopeObject = requireObject(scope, "assignForeachValueId");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zend_long earlierValueId = 0;
		for (const auto &table : tables) {
			if (UNEXPECTED(!requireSlot(table.slot, table.name))) return zv::Val();
			/* withForeachValueId() */
			for (auto entry : zv::TableRef(Z_ARRVAL_P(slot(table.slot).deref().raw()))) {
				zend_string *key = entry.stringKeyOrNull();
				if (key == NULL) continue;
				zend_long newValueId = valueId;
				if (!zend_string_equals(key, boundKey.get())) {
					zend_long holderId;
					if (UNEXPECTED(!holderValueId(entry.value(), holderId))) return zv::Val();
					if (EXPECTED(holderId != valueId)) continue;
					if (earlierValueId == 0) earlierValueId = pt_holder_create_value_id();
					newValueId = earlierValueId;
				}
				zv::Val holder = holderWithValueId(entry.value(), newValueId);
				if (UNEXPECTED(holder.isUndef())) return zv::Val();
				if (UNEXPECTED(!writeScopeTable(scopeObject, table.slot, table.name, table.len, key, holder.raw()))) return zv::Val();
			}
		}

		return scope;
	}

	/* (twin getVariableValueId()), 0 for null; false = pending exception */
	[[nodiscard]] bool getVariableValueId(zend_string *variableName, zend_long &out)
	{
		out = 0;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		zv::Str key = zv::Str::adopt(zend_string_concat2("$", 1, ZSTR_VAL(variableName), ZSTR_LEN(variableName)));
		zval *holder = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw()), key.get());
		return holder == NULL || holderValueId(zv::Ref(holder), out);
	}

	/* (twin holdsSameValue()) */
	[[nodiscard]] bool holdsSameValue(zval *expr, zval *otherExpr, bool &out)
	{
		out = false;
		zval *holders[2] = { NULL, NULL };
		zval *exprs[2] = { expr, otherExpr };
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		for (int i = 0; i < 2; i++) {
			bool isVariable;
			if (UNEXPECTED(!isInstance(zv::Ref(exprs[i]), PT_CLASS_VARIABLE, isVariable))) return false;
			if (!isVariable) return true;
			zv::Ref name = nodeProp(Z_OBJ_P(exprs[i]), PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return false;
			name = name.deref();
			if (!name.isString()) return true;
			zv::Str key = zv::Str::adopt(zend_string_concat2("$", 1, ZSTR_VAL(name.asString()), ZSTR_LEN(name.asString())));
			holders[i] = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw()), key.get());
		}
		if (holders[0] == NULL || holders[1] == NULL) return true;

		zend_long valueId, otherValueId;
		if (UNEXPECTED(!holderValueId(zv::Ref(holders[0]), valueId) || !holderValueId(zv::Ref(holders[1]), otherValueId))) return false;
		out = valueId != 0 && valueId == otherValueId;
		return true;
	}

	/* (twin sharesSameValuesAs()); false = pending exception */
	[[nodiscard]] bool sharesSameValuesAs(zend_object *otherObject, HashTable *variableNames, bool &out)
	{
		out = true;
		HashTable *otherTypes = otherTable(otherObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(otherTypes == NULL || !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		HashTable *types = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw());
		if (types == otherTypes) return true;
		/* the first of the variables holding each value, by its position */
		std::vector<std::pair<zend_long, size_t>> first, otherFirst;
		const auto sharedWith = [](std::vector<std::pair<zend_long, size_t>> &known, zend_long valueId, size_t position) -> size_t {
			if (valueId == 0) return position;
			for (const auto &pair : known) {
				if (pair.first == valueId) return pair.second;
			}
			known.emplace_back(valueId, position);
			return position;
		};
		size_t position = 0;
		for (auto entry : zv::TableRef(variableNames)) {
			position++;
			zv::Ref name = entry.value().deref();
			if (UNEXPECTED(!name.isString())) {
				zend_type_error("phpstan_turbo: a variable name must be of type string, %s given", zend_zval_value_name(name.raw()));
				return false;
			}
			zv::Str key = zv::Str::adopt(zend_string_concat2("$", 1, ZSTR_VAL(name.asString()), ZSTR_LEN(name.asString())));
			zval *holder = zend_symtable_find(types, key.get());
			zval *otherHolder = zend_symtable_find(otherTypes, key.get());
			if (holder == NULL || otherHolder == NULL) continue;
			zend_long valueId, otherValueId;
			if (UNEXPECTED(!holderValueId(zv::Ref(holder), valueId) || !holderValueId(zv::Ref(otherHolder), otherValueId))) return false;
			if ((valueId == otherValueId || (valueId >= 0 && otherValueId >= 0))
				&& sharedWith(first, valueId, position) == sharedWith(otherFirst, otherValueId, position)) continue;
			out = false;
			return true;
		}

		return true;
	}

	/* (twin holdsSameObject()) */
	[[nodiscard]] bool holdsSameObject(zval *expr, zval *otherExpr, bool &out)
	{
		out = false;
		/* a property can be replaced by a call that is not known to write it, a variable only by an assignment */
		bool exprIsVariable, otherIsVariable;
		if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_VARIABLE, exprIsVariable))) return false;
		if (UNEXPECTED(!isInstance(zv::Ref(otherExpr), PT_CLASS_VARIABLE, otherIsVariable))) return false;
		if (!exprIsVariable || !otherIsVariable) return true;

		std::vector<ObjectAliasEdge> allEdges;
		if (UNEXPECTED(!getObjectAliasEdges(allEdges))) return false;
		std::vector<ObjectAliasEdge> edges;
		for (ObjectAliasEdge &edge : allEdges) {
			bool aIsVariable, bIsVariable;
			if (UNEXPECTED(!isInstance(edge.a.ref(), PT_CLASS_VARIABLE, aIsVariable))) return false;
			if (UNEXPECTED(!isInstance(edge.b.ref(), PT_CLASS_VARIABLE, bIsVariable))) return false;
			if (!aIsVariable || !bIsVariable) continue;
			edges.push_back(std::move(edge));
		}
		if (edges.empty()) return true;

		std::vector<ObjectAliasMember> members;
		if (UNEXPECTED(!findObjectAliasClass(expr, edges, members))) return false;
		zv::Str otherKey;
		if (UNEXPECTED(!objectAliasNodeKey(otherExpr, otherKey))) return false;
		for (ObjectAliasMember &member : members) {
			if (!zend_string_equals(member.key.get(), otherKey.get())) continue;
			out = member.certainty == PT_TRI_YES;
			break;
		}
		return true;
	}

	/* private (twin specifyObjectAlias()) */
	zv::Val specifyObjectAlias(zval *expr, zval *aliasedExpr, zend_long certainty)
	{
		zv::Str exprKey, aliasedKey;
		if (UNEXPECTED(!objectAliasNodeKey(expr, exprKey) || !objectAliasNodeKey(aliasedExpr, aliasedKey))) return zv::Val();
		/* one key for both orders */
		if (zend_binary_strcmp(ZSTR_VAL(exprKey.get()), ZSTR_LEN(exprKey.get()), ZSTR_VAL(aliasedKey.get()), ZSTR_LEN(aliasedKey.get())) > 0) {
			std::swap(expr, aliasedExpr);
		}

		zv::Args args{expr, aliasedExpr};
		zv::Val alias = pt_type_new(PT_CLASS_OBJECT_ALIAS_EXPR, 2, args);
		if (UNEXPECTED(alias.isUndef())) return zv::Val();
		zval mixedZv, nativeMixedZv;
		if (UNEXPECTED(!pt_mixed_type_new(&mixedZv))) return zv::Val();
		zv::Val mixedType = zv::Val::adopt(mixedZv);
		if (UNEXPECTED(!pt_mixed_type_new(&nativeMixedZv))) return zv::Val();
		zv::Val nativeMixedType = zv::Val::adopt(nativeMixedZv);
		return pt_mutating_scope_specify_expression_type(self, alias.ref().asObject(), mixedType.raw(), nativeMixedType.raw(), pt_trinary_singleton(certainty));
	}

	/* private (twin getObjectAliasRootVariableName()); out stays NULL for null */
	[[nodiscard]] bool getObjectAliasRootVariableName(zval *exprArg, zv::Str &out)
	{
		out = zv::Str();
		zv::Val expr = zv::Val::copyOf(zv::Ref(exprArg));
		while (true) {
			bool isPropertyFetch;
			if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_PROPERTY_FETCH, isPropertyFetch))) return false;
			if (!isPropertyFetch) break;
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(expr.ref().asObject(), PT_CLASS_IDENTIFIER, nameIsIdentifier))) return false;
			if (!nameIsIdentifier) return true;
			zv::Ref finder = service(PT_MSS_PROPERTY_REFLECTION_FINDER);
			if (UNEXPECTED(!finder.isObject())) {
				(void) uninitializedProperty("propertyReflectionFinder");
				return false;
			}
			zv::Args args{expr.raw(), self};
			zv::Val propertyReflection = pt_type_call(finder.asObject(), PT_LC("findpropertyreflectionfromnode"), 2, args);
			if (UNEXPECTED(propertyReflection.isUndef())) return false;
			/* a magic or hooked property may return a different object on every read */
			if (propertyReflection.isNull()) return true;
			if (UNEXPECTED(!propertyReflection.ref().isObject())) {
				zend_throw_error(NULL, "Call to a member function isNative() on %s", zend_zval_value_name(propertyReflection.raw()));
				return false;
			}
			zv::Val isNative = pt_type_call(propertyReflection.ref().asObject(), PT_LC("isnative"), 0, NULL);
			if (UNEXPECTED(isNative.isUndef())) return false;
			if (!zend_is_true(isNative.raw())) return true;
			zv::Val hookType = zv::Val::string(PT_LC("get"));
			zv::Val hasHook = pt_type_call(propertyReflection.ref().asObject(), PT_LC("hashook"), 1, hookType.raw());
			if (UNEXPECTED(hasHook.isUndef())) return false;
			if (zend_is_true(hasHook.raw())) return true;
			zv::Ref var = nodeProp(expr.ref().asObject(), PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return false;
			zv::Val next = zv::Val::copyOf(var.deref());
			expr = std::move(next);
		}

		bool isVariable;
		if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_VARIABLE, isVariable))) return false;
		if (!isVariable) return true;
		zv::Ref name = nodeProp(expr.ref().asObject(), PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return false;
		if (name.deref().isString()) out = zv::Str::copyOf(name.deref().asString());
		return true;
	}

	/* private (twin getObjectAliasEdges()) */
	[[nodiscard]] bool getObjectAliasEdges(std::vector<ObjectAliasEdge> &edges)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		zend_class_entry *aliasCe = pt_class_loaded(PT_CLASS_OBJECT_ALIAS_EXPR);
		if (aliasCe == NULL) return EG(exception) == NULL;
		for (auto entry : zv::ArrRef(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw())) {
			zend_string *exprString = entry.stringKeyOrNull();
			/* the printer starts every alias key with this, a cheap filter before the holder read */
			if (exprString == NULL || !zend_string_starts_with_literal(exprString, "__phpstanObjectAlias(")) continue;
			zv::Val alias = holderExpr(entry.value());
			if (UNEXPECTED(alias.isUndef())) return false;
			if (!alias.ref().isObject() || !instanceof_function(alias.ref().asObject()->ce, aliasCe)) continue;
			zend_long certainty = holderCertainty(entry.value());
			if (UNEXPECTED(certainty < 0)) return false;
			zv::Ref a = nodeProp(alias.ref().asObject(), PT_LC("expr"));
			zv::Ref b = nodeProp(alias.ref().asObject(), PT_LC("aliasedExpr"));
			if (UNEXPECTED(a.raw() == NULL || b.raw() == NULL)) return false;
			ObjectAliasEdge edge{zv::Str::copyOf(exprString), zv::Val::copyOf(a.deref()), zv::Str(), zv::Val::copyOf(b.deref()), zv::Str(), certainty};
			if (UNEXPECTED(!objectAliasNodeKey(edge.a.raw(), edge.aKey) || !objectAliasNodeKey(edge.b.raw(), edge.bKey))) return false;
			edges.push_back(std::move(edge));
		}
		return true;
	}

	/* private (twin getPropertyFetchChainPrefixes()) */
	[[nodiscard]] bool getPropertyFetchChainPrefixes(zval *exprArg, bool includeSelf, std::vector<ObjectAliasPrefix> &prefixes)
	{
		/* a key seen again keeps its position and takes the new depth, like a PHP array key */
		std::unordered_map<zend_string *, size_t, ZendStringHash, ZendStringEquals> positions;
		auto put = [&prefixes, &positions](zv::Str key, size_t depth) {
			auto found = positions.find(key.get());
			if (found != positions.end()) {
				prefixes[found->second].depth = depth;
				return;
			}
			positions.emplace(key.get(), prefixes.size());
			prefixes.push_back(ObjectAliasPrefix{std::move(key), depth});
		};
		size_t depth = 0;
		if (includeSelf) {
			zv::Str key;
			if (UNEXPECTED(!objectAliasNodeKey(exprArg, key))) return false;
			put(std::move(key), depth);
		}
		zval *expr = exprArg;
		while (true) {
			bool isPropertyFetch;
			if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_PROPERTY_FETCH, isPropertyFetch))) return false;
			if (!isPropertyFetch) break;
			zv::Ref name = nodeProp(Z_OBJ_P(expr), PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return false;
			bool nameIsIdentifier;
			if (UNEXPECTED(!isInstance(name.deref(), PT_CLASS_IDENTIFIER, nameIsIdentifier))) return false;
			if (!nameIsIdentifier) break;
			depth++;
			zv::Ref var = nodeProp(Z_OBJ_P(expr), PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return false;
			expr = var.deref().raw();
			zv::Str key;
			if (UNEXPECTED(!objectAliasNodeKey(expr, key))) return false;
			put(std::move(key), depth);
		}
		return true;
	}

	/* twin getPropertyFetchChainNames(): borrowed Identifier nodes of the $depth fetches of $expr, outermost last */
	[[nodiscard]] static bool objectAliasFetchChainNames(zval *expr, size_t depth, std::vector<zval *> &names)
	{
		names.assign(depth, NULL);
		for (size_t i = depth; i > 0; i--) {
			zv::Ref name = nodeProp(Z_OBJ_P(expr), PT_LC("name"));
			zv::Ref var = nodeProp(Z_OBJ_P(expr), PT_LC("var"));
			if (UNEXPECTED(name.raw() == NULL || var.raw() == NULL)) return false;
			names[i - 1] = name.deref().raw();
			expr = var.deref().raw();
		}
		return true;
	}

	/* new PropertyFetch(...new PropertyFetch($object, $names[0])..., $names[n]) */
	static zv::Val objectAliasFetchChain(zval *object, const std::vector<zval *> &names)
	{
		zv::Val fetch = zv::Val::copyOf(zv::Ref(object));
		for (zval *name : names) {
			zv::Args args{fetch.raw(), name};
			zv::Val next = pt_type_new(PT_CLASS_PROPERTY_FETCH, 2, args);
			if (UNEXPECTED(next.isUndef())) return zv::Val();
			fetch = std::move(next);
		}
		return fetch;
	}

	/* private (twin findObjectAliasClass()): the members without $expr itself */
	[[nodiscard]] bool findObjectAliasClass(zval *expr, std::vector<ObjectAliasEdge> &edges, std::vector<ObjectAliasMember> &out)
	{
		/* side key => (edge, whether the other side is b), in the twin's $edgesBySide order */
		std::unordered_map<zend_string *, std::vector<std::pair<size_t, bool>>, ZendStringHash, ZendStringEquals> edgesBySide;
		for (size_t i = 0; i < edges.size(); i++) {
			edgesBySide[edges[i].aKey.get()].emplace_back(i, true);
			edgesBySide[edges[i].bKey.get()].emplace_back(i, false);
		}

		std::vector<ObjectAliasMember> members;
		ZendStringSet seen;
		{
			zv::Str exprKey;
			if (UNEXPECTED(!objectAliasNodeKey(expr, exprKey))) return false;
			members.push_back(ObjectAliasMember{std::move(exprKey), zv::Val::copyOf(zv::Ref(expr)), PT_TRI_YES});
			seen.insert(members[0].key.get());
		}
		for (size_t queueIndex = 0; queueIndex < members.size(); queueIndex++) {
			zend_long memberCertainty = members[queueIndex].certainty;
			zv::Val member = zv::Val::copyOf(zv::Ref(members[queueIndex].expr.raw()));
			std::vector<ObjectAliasPrefix> prefixes;
			if (UNEXPECTED(!getPropertyFetchChainPrefixes(member.raw(), true, prefixes))) return false;
			for (const ObjectAliasPrefix &prefix : prefixes) {
				auto found = edgesBySide.find(prefix.key.get());
				if (found == edgesBySide.end()) continue;
				std::vector<zval *> names;
				if (UNEXPECTED(!objectAliasFetchChainNames(member.raw(), prefix.depth, names))) return false;
				for (const std::pair<size_t, bool> &side : found->second) {
					ObjectAliasEdge &edge = edges[side.first];
					zv::Val aliased = objectAliasFetchChain(side.second ? edge.b.raw() : edge.a.raw(), names);
					if (UNEXPECTED(aliased.isUndef())) return false;
					zv::Str aliasedKey;
					if (UNEXPECTED(!objectAliasNodeKey(aliased.raw(), aliasedKey))) return false;
					if (seen.count(aliasedKey.get()) > 0) continue;
					if (members.size() >= PT_MS_OBJECT_ALIAS_CLASS_LIMIT) goto done;
					seen.insert(aliasedKey.get());
					members.push_back(ObjectAliasMember{std::move(aliasedKey), std::move(aliased), pt_trinary_and(memberCertainty, edge.certainty)});
				}
			}
		}
	done:
		for (size_t i = 1; i < members.size(); i++) out.push_back(std::move(members[i]));
		return true;
	}

	/* private (twin findObjectAliasInvalidationTargets()) */
	[[nodiscard]] bool findObjectAliasInvalidationTargets(zval *expr, bool requireMoreCharacters, std::vector<ObjectAliasEdge> &edges, std::vector<ObjectAliasTarget> &targets)
	{
		if (!requireMoreCharacters) {
			bool isPropertyFetch;
			if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_PROPERTY_FETCH, isPropertyFetch))) return false;
			if (!isPropertyFetch) return true;
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(Z_OBJ_P(expr), PT_CLASS_IDENTIFIER, nameIsIdentifier))) return false;
			if (!nameIsIdentifier) return true;
			zv::Ref var = nodeProp(Z_OBJ_P(expr), PT_LC("var"));
			zv::Ref name = nodeProp(Z_OBJ_P(expr), PT_LC("name"));
			if (UNEXPECTED(var.raw() == NULL || name.raw() == NULL)) return false;
			std::vector<ObjectAliasMember> members;
			if (UNEXPECTED(!findObjectAliasClass(var.deref().raw(), edges, members))) return false;
			std::vector<zval *> names{name.deref().raw()};
			for (ObjectAliasMember &member : members) {
				zv::Val fetch = objectAliasFetchChain(member.expr.raw(), names);
				if (UNEXPECTED(fetch.isUndef())) return false;
				targets.push_back(ObjectAliasTarget{std::move(fetch), false});
			}
			return true;
		}

		std::vector<zv::Str> visitedKeys;
		ZendStringSet visited;
		{
			zv::Str exprKey;
			if (UNEXPECTED(!objectAliasNodeKey(expr, exprKey))) return false;
			visited.insert(exprKey.get());
			visitedKeys.push_back(std::move(exprKey));
		}
		std::vector<zv::Val> queue;
		queue.push_back(zv::Val::copyOf(zv::Ref(expr)));
		for (size_t queueIndex = 0; queueIndex < queue.size(); queueIndex++) {
			zv::Val object = zv::Val::copyOf(zv::Ref(queue[queueIndex].raw()));
			zv::Str objectKey;
			if (UNEXPECTED(!objectAliasNodeKey(object.raw(), objectKey))) return false;
			ZendStringSet members{objectKey.get()};
			std::vector<ObjectAliasMember> objectClass;
			if (UNEXPECTED(!findObjectAliasClass(object.raw(), edges, objectClass))) return false;
			for (ObjectAliasMember &member : objectClass) {
				members.insert(member.key.get());
				if (visited.count(member.key.get()) > 0) continue;
				visited.insert(member.key.get());
				visitedKeys.push_back(zv::Str::copyOf(member.key.get()));
				targets.push_back(ObjectAliasTarget{zv::Val::copyOf(zv::Ref(member.expr.raw())), true});
			}

			/* objects held in properties of the changed object */
			for (ObjectAliasEdge &edge : edges) {
				for (int orientation = 0; orientation < 2; orientation++) {
					zv::Val &side = orientation == 0 ? edge.a : edge.b;
					zv::Val &other = orientation == 0 ? edge.b : edge.a;
					zend_string *otherKey = orientation == 0 ? edge.bKey.get() : edge.aKey.get();
					if (visited.count(otherKey) > 0) continue;
					std::vector<ObjectAliasPrefix> prefixes;
					if (UNEXPECTED(!getPropertyFetchChainPrefixes(side.raw(), false, prefixes))) return false;
					for (const ObjectAliasPrefix &prefix : prefixes) {
						if (members.count(prefix.key.get()) == 0) continue;
						visited.insert(otherKey);
						targets.push_back(ObjectAliasTarget{zv::Val::copyOf(zv::Ref(other.raw())), true});
						queue.push_back(zv::Val::copyOf(zv::Ref(other.raw())));
						break;
					}
				}
			}
		}
		return true;
	}

	/* the twin's $changed closure of reconnectObjectAliases() */
	[[nodiscard]] bool objectAliasSideChanged(zval *expr, const std::unordered_map<zend_string *, bool, ZendStringHash, ZendStringEquals> &targetKeys, bool &out)
	{
		out = false;
		std::vector<ObjectAliasPrefix> prefixes;
		if (UNEXPECTED(!getPropertyFetchChainPrefixes(expr, true, prefixes))) return false;
		for (const ObjectAliasPrefix &prefix : prefixes) {
			auto found = targetKeys.find(prefix.key.get());
			if (found == targetKeys.end()) continue;
			if (prefix.depth > 0 || !found->second) {
				out = true;
				return true;
			}
		}
		return true;
	}

	/* private (twin reconnectObjectAliases()) */
	zv::Val reconnectObjectAliases(std::vector<ObjectAliasEdge> &edges, std::vector<ObjectAliasTarget> &targets)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		HashTable *expressionTypes = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw());
		std::vector<size_t> droppedEdges;
		for (size_t i = 0; i < edges.size(); i++) {
			if (zend_symtable_find(expressionTypes, edges[i].key.get()) != NULL) continue;
			droppedEdges.push_back(i);
		}
		if (droppedEdges.empty()) return self_();

		std::vector<zv::Str> targetKeyStrings;
		std::unordered_map<zend_string *, bool, ZendStringHash, ZendStringEquals> targetKeys;
		for (ObjectAliasTarget &target : targets) {
			zv::Str targetKey;
			if (UNEXPECTED(!objectAliasNodeKey(target.expr.raw(), targetKey))) return zv::Val();
			auto found = targetKeys.find(targetKey.get());
			if (found != targetKeys.end()) {
				found->second = found->second && target.requireMoreCharacters;
				continue;
			}
			targetKeys.emplace(targetKey.get(), target.requireMoreCharacters);
			targetKeyStrings.push_back(std::move(targetKey));
		}

		struct Group
		{
			zend_string *changedSideKey;
			zval *changedSide;
			std::vector<std::pair<zval *, zend_long>> survivors;
		};
		std::vector<Group> groups;
		for (size_t index : droppedEdges) {
			ObjectAliasEdge &edge = edges[index];
			bool aChanged, bChanged;
			if (UNEXPECTED(!objectAliasSideChanged(edge.a.raw(), targetKeys, aChanged))) return zv::Val();
			if (UNEXPECTED(!objectAliasSideChanged(edge.b.raw(), targetKeys, bChanged))) return zv::Val();
			if (aChanged == bChanged) continue;
			zval *changedSide = aChanged ? edge.a.raw() : edge.b.raw();
			zend_string *changedSideKey = aChanged ? edge.aKey.get() : edge.bKey.get();
			zval *survivor = aChanged ? edge.b.raw() : edge.a.raw();
			Group *group = NULL;
			for (Group &existing : groups) {
				if (zend_string_equals(existing.changedSideKey, changedSideKey)) {
					group = &existing;
					break;
				}
			}
			if (group == NULL) {
				groups.push_back(Group{changedSideKey, changedSide, {}});
				group = &groups.back();
			}
			group->changedSide = changedSide;
			group->survivors.emplace_back(survivor, edge.certainty);
		}

		zv::Val scope = self_();
		for (const Group &group : groups) {
			std::vector<ObjectAliasMember> members;
			if (UNEXPECTED(!findObjectAliasClass(group.changedSide, edges, members))) return zv::Val();
			ObjectAliasMember *representative = NULL;
			for (ObjectAliasMember &member : members) {
				bool memberChanged;
				if (UNEXPECTED(!objectAliasSideChanged(member.expr.raw(), targetKeys, memberChanged))) return zv::Val();
				if (memberChanged) continue;
				representative = &member;
				break;
			}
			if (representative == NULL) continue;
			zv::Str representativeKey;
			if (UNEXPECTED(!objectAliasNodeKey(representative->expr.raw(), representativeKey))) return zv::Val();
			for (const std::pair<zval *, zend_long> &survivor : group.survivors) {
				zv::Str survivorKey;
				if (UNEXPECTED(!objectAliasNodeKey(survivor.first, survivorKey))) return zv::Val();
				if (zend_string_equals(survivorKey.get(), representativeKey.get())) continue;
				zend_object *scopeObject = requireScope(scope, "specifyObjectAlias");
				if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
				scope = MutatingScope(scopeObject).specifyObjectAlias(survivor.first, representative->expr.raw(), pt_trinary_and(survivor.second, representative->certainty));
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
			}
		}
		return scope;
	}

	/* }}} */

	/* private (twin invalidateExpressionWithoutAliases()) */
	zv::Val invalidateExpressionWithoutAliases(zval *expressionToInvalidate, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, zval *preservedPropertyNames, zval *writtenArrayKey)
	{
		zv::Val exprString = thisGetNodeKey(expressionToInvalidate);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		zv::Ref exprPrinter = service(PT_MSS_EXPR_PRINTER);
		if (UNEXPECTED(!exprPrinter.isObject())) return uninitializedProperty("exprPrinter");
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) {
			return zv::Val();
		}
		zv::Val result = pt_scope_ops_invalidate_expression_entries(
			thisZval(),
			exprPrinter.raw(),
			key.get(),
			expressionToInvalidate,
			requireMoreCharacters,
			invalidatingClass,
			Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()),
			keepPropertyFetches,
			preservedPropertyNames != NULL && Z_TYPE_P(preservedPropertyNames) == IS_ARRAY ? Z_ARRVAL_P(preservedPropertyNames) : NULL,
			writtenArrayKey);
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		if (result.ref().isNull()) return self_();
		zval *expressionTypes = zend_hash_index_find(Z_ARRVAL_P(result.raw()), 0);
		zval *nativeExpressionTypes = zend_hash_index_find(Z_ARRVAL_P(result.raw()), 1);
		zval *conditionalExpressions = zend_hash_index_find(Z_ARRVAL_P(result.raw()), 2);
		if (UNEXPECTED(expressionTypes == NULL || nativeExpressionTypes == NULL || conditionalExpressions == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: ScopeOps::invalidateExpressionEntries() answered an unexpected shape");
			return zv::Val();
		}
		return scopeWith(Z_ARRVAL_P(expressionTypes), Z_ARRVAL_P(nativeExpressionTypes), Z_ARRVAL_P(conditionalExpressions), true);
	}

	/* ScopeOps::scopeWith($this, ...) with the twin's argument list: the
	 * three tables as given, an empty call stack, the rest from $this */
	zv::Val scopeWith(HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions, bool emptyCallStack)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions")
			|| !requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) {
			return zv::Val();
		}
		return pt_scope_ops_scope_with(
			thisZval(),
			expressionTypes,
			nativeExpressionTypes,
			conditionalExpressions,
			Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw()),
			emptyCallStack ? (HashTable *) &zend_empty_array : Z_ARRVAL_P(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw()),
			slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT),
			slotBool(PT_MS_PROP_AFTER_EXTRACT_CALL));
	}

	/** @internal called by ScopeOps (twin 3846); false = pending exception */
	[[nodiscard]] bool isPrivatePropertyOfDifferentClass(zend_object *expr, zval *invalidatingClass, bool &out)
	{
		out = false;
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		bool isFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_STATIC_PROPERTY_FETCH, isFetch))) return false;
		if (!isFetch) {
			if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_PROPERTY_FETCH, isFetch))) return false;
		}
		if (!isFetch) return true;
		/* the invalidated call might return another object next time, and
		 * evaluating it here would invalidate again */
		zv::Arr calls = zv::Arr::create(1);
		if (UNEXPECTED(!findInstancesOf(expr, PT_CLASS_CALL_LIKE, calls))) return false;
		if (zend_hash_num_elements(calls.table()) > 0) return true;
		zv::Ref finder = service(PT_MSS_PROPERTY_REFLECTION_FINDER);
		if (UNEXPECTED(!finder.isObject())) {
			(void) uninitializedProperty("propertyReflectionFinder");
			return false;
		}
		zv::Args args{&exprZv, thisZval()};
		zv::Val propertyReflection = pt_type_call(finder.asObject(), PT_LC("findpropertyreflectionfromnode"), 2, args);
		if (UNEXPECTED(propertyReflection.isUndef())) return false;
		if (propertyReflection.ref().isNull()) return true;
		if (UNEXPECTED(!propertyReflection.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function isPrivate() on %s", zend_zval_value_name(propertyReflection.raw()));
			return false;
		}
		bool isPrivate;
		if (UNEXPECTED(!pt_extended_property_reflection_bool(propertyReflection.raw(), PT_PROP_IS_PRIVATE, isPrivate))) return false;
		if (!isPrivate) return true;
		zv::Val declaringClass = pt_extended_property_reflection_call(propertyReflection.raw(), PT_PROP_GET_DECLARING_CLASS);
		if (UNEXPECTED(declaringClass.isUndef())) return false;
		if (UNEXPECTED(!declaringClass.ref().isObject() || Z_TYPE_P(invalidatingClass) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getName() on %s", zend_zval_value_name(declaringClass.raw()));
			return false;
		}
		zv::Val declaringName = pt_class_reflection_get_name(declaringClass.ref().asObject());
		zv::Val invalidatingName = pt_class_reflection_get_name(Z_OBJ_P(invalidatingClass));
		if (UNEXPECTED(declaringName.isUndef() || invalidatingName.isUndef())) return false;
		out = !(declaringName.ref().isString() && invalidatingName.ref().isString()
			&& zend_string_equals(declaringName.ref().asString(), invalidatingName.ref().asString()));
		return true;
	}

	/* private (twin 3863) */
	zv::Val invalidateMethodsOnExpression(zend_object *expressionToInvalidate)
	{
		zv::Ref exprPrinter = service(PT_MSS_EXPR_PRINTER);
		if (UNEXPECTED(!exprPrinter.isObject())) return uninitializedProperty("exprPrinter");
		zval exprZv;
		ZVAL_OBJ(&exprZv, expressionToInvalidate);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return zv::Val();
		zv::Val result = pt_scope_ops_invalidate_methods_on_expression(
			exprPrinter.raw(),
			key.get(),
			Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()));
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		if (result.ref().isNull()) return self_();
		zval *expressionTypes = zend_hash_index_find(Z_ARRVAL_P(result.raw()), 0);
		zval *nativeExpressionTypes = zend_hash_index_find(Z_ARRVAL_P(result.raw()), 1);
		zval *conditionalExpressions = zend_hash_index_find(Z_ARRVAL_P(result.raw()), 2);
		if (UNEXPECTED(expressionTypes == NULL || nativeExpressionTypes == NULL || conditionalExpressions == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: ScopeOps::invalidateMethodsOnExpression() answered an unexpected shape");
			return zv::Val();
		}
		return scopeWith(Z_ARRVAL_P(expressionTypes), Z_ARRVAL_P(nativeExpressionTypes), Z_ARRVAL_P(conditionalExpressions), true);
	}

	/* private (twin 3893); its only caller is applySpecifiedTypes() */
	zv::Val setExpressionCertaintyKeepingType(zend_object *expr, zval *certainty)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zv::Val exprString = thisGetNodeKey(&exprZv);
		if (UNEXPECTED(exprString.isUndef())) return zv::Val();
		zv::Str key = zv::Str::adopt(zval_get_string(exprString.raw()));
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		zval *holder = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), key.get());
		if (holder == NULL) {
			pt_throw_should_not_happen();
			return zv::Val();
		}
		zv::Val exprType = holderType(zv::Ref(holder));
		if (UNEXPECTED(exprType.isUndef())) return zv::Val();
		zval *nativeHolder = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()), key.get());
		zv::Val nativeType;
		if (nativeHolder != NULL) {
			nativeType = holderType(zv::Ref(nativeHolder));
			if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
		} else {
			nativeType = zv::Val::copyOf(exprType.ref());
		}
		return thisSpecifyExpressionType(&exprZv, exprType.raw(), nativeType.raw(), certainty);
	}

	/* private (twin 3916) — a large union whose intersection members carry
	 * HasOffsetValueType; false = pending exception */
	[[nodiscard]] bool isComplexUnionType(zval *type, bool &out)
	{
		out = false;
		bool isUnion;
		if (UNEXPECTED(!pt_type_instanceof_ce(type, pt_ce_union_type, isUnion))) return false;
		if (!isUnion) return true;
		zv::Val types = pt_type_op(Z_OBJ_P(type), PT_OP_GET_TYPES, 0, NULL);
		if (UNEXPECTED(types.isUndef())) return false;
		if (zend_hash_num_elements(Z_ARRVAL_P(types.raw())) <= PT_MS_COMPLEX_UNION_TYPE_MEMBER_LIMIT) return true;
		for (auto entry : zv::ArrRef(types.raw())) {
			bool isIntersection;
			if (UNEXPECTED(!pt_type_instanceof_ce(entry.value().deref().raw(), pt_ce_intersection_type, isIntersection))) return false;
			if (!isIntersection) continue;
			zv::Val innerTypes = pt_type_op(entry.value().deref().asObject(), PT_OP_GET_TYPES, 0, NULL);
			if (UNEXPECTED(innerTypes.isUndef())) return false;
			for (auto innerEntry : zv::ArrRef(innerTypes.raw())) {
				bool hasOffsetValue;
				if (UNEXPECTED(!pt_type_instanceof_ce(innerEntry.value().deref().raw(), pt_ce_has_offset_value_type, hasOffsetValue))) return false;
				if (hasOffsetValue) {
					out = true;
					return true;
				}
			}
		}
		return true;
	}

	/* (twin 3930) */
	zv::Val addTypeToExpression(zend_object *expr, zval *type)
	{
		zv::Val originalExprType = getScopeStateType(expr);
		if (UNEXPECTED(originalExprType.isUndef())) return zv::Val();
		bool complex_;
		if (UNEXPECTED(!isComplexUnionType(originalExprType.raw(), complex_))) return zv::Val();
		if (complex_) return self_();
		zv::Val nativeType = getScopeStateNativeType(expr);
		if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		if (UNEXPECTED(!originalExprType.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function equals() on %s", zend_zval_value_name(originalExprType.raw()));
			return zv::Val();
		}
		zv::Val equals = pt_type_op(originalExprType.ref().asObject(), PT_OP_EQUALS, 1, nativeType.raw());
		if (UNEXPECTED(equals.isUndef())) return zv::Val();
		zv::Args intersectArgs{type, originalExprType.raw()};
		zv::Val newType = pt_type_combinator_intersect(2, intersectArgs);
		if (UNEXPECTED(newType.isUndef())) return zv::Val();
		if (zend_is_true(equals.raw())) return thisSpecifyExpressionType(&exprZv, newType.raw(), newType.raw(), pt_trinary_singleton(PT_TRI_YES));
		zv::Args nativeIntersectArgs{type, nativeType.raw()};
		zv::Val newNativeType = pt_type_combinator_intersect(2, nativeIntersectArgs);
		if (UNEXPECTED(newNativeType.isUndef())) return zv::Val();
		return thisSpecifyExpressionType(&exprZv, newType.raw(), newNativeType.raw(), pt_trinary_singleton(PT_TRI_YES));
	}

	/* (twin 3950) */
	zv::Val removeTypeFromExpression(zend_object *expr, zval *typeToRemove)
	{
		bool isNever;
		if (UNEXPECTED(!pt_type_instanceof_ce(typeToRemove, pt_ce_never_type, isNever))) return zv::Val();
		if (isNever) return self_();
		zv::Val exprType = getScopeStateType(expr);
		if (UNEXPECTED(exprType.isUndef())) return zv::Val();
		if (UNEXPECTED(!pt_type_instanceof_ce(exprType.raw(), pt_ce_never_type, isNever))) return zv::Val();
		if (isNever) return self_();
		bool complex_;
		if (UNEXPECTED(!isComplexUnionType(exprType.raw(), complex_))) return zv::Val();
		if (complex_) return self_();
		zv::Val removed = pt_type_combinator_remove(exprType.raw(), typeToRemove);
		if (UNEXPECTED(removed.isUndef())) return zv::Val();
		zv::Val nativeType = getScopeStateNativeType(expr);
		if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
		zv::Val removedNative = pt_type_combinator_remove(nativeType.raw(), typeToRemove);
		if (UNEXPECTED(removedNative.isUndef())) return zv::Val();
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		return thisSpecifyExpressionType(&exprZv, removed.raw(), removedNative.raw(), pt_trinary_singleton(PT_TRI_YES));
	}

	/* }}} */

	/* {{{ twin 3993-4773: the narrowing application, the
	 * conditional-expression bookkeeping and the scope merges */

	/* a table property of another scope object as a HashTable; NULL with an
	 * exception pending when the property is missing or unwritten */
	static HashTable *otherTable(zend_object *object, uint32_t nativeSlot, const char *name, size_t len)
	{
		zval *value = otherProp(object, nativeSlot, name, len);
		if (UNEXPECTED(value == NULL)) return NULL;
		ZVAL_DEREF(value);
		if (UNEXPECTED(Z_TYPE_P(value) != IS_ARRAY)) {
			zend_throw_error(NULL, "Typed property %s::$%s must not be accessed before initialization", ZSTR_VAL(object->ce->name), name);
			return NULL;
		}
		return Z_ARRVAL_P(value);
	}

	/* a bool property of another scope object; false = pending exception */
	[[nodiscard]] static bool otherBool(zend_object *object, uint32_t nativeSlot, const char *name, size_t len, bool &out)
	{
		zval *value = otherProp(object, nativeSlot, name, len);
		if (UNEXPECTED(value == NULL)) return false;
		ZVAL_DEREF(value);
		if (UNEXPECTED(Z_TYPE_P(value) == IS_UNDEF)) {
			zend_throw_error(NULL, "Typed property %s::$%s must not be accessed before initialization", ZSTR_VAL(object->ce->name), name);
			return false;
		}
		out = zend_is_true(value);
		return true;
	}

	/* $scope->scopeFactory->create(...) on any scope object */
	static zv::Val otherScopeFactoryCreate(zend_object *scopeObject, CreateArgs &args)
	{
		zval *factory = otherProp(scopeObject, PT_MS_PROP_SCOPE_FACTORY, PT_LC("scopeFactory"));
		if (UNEXPECTED(factory == NULL)) return zv::Val();
		ZVAL_DEREF(factory);
		if (UNEXPECTED(Z_TYPE_P(factory) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function create() on %s", zend_zval_value_name(factory));
			return zv::Val();
		}
		return factoryCreate(Z_OBJ_P(factory), args);
	}

	/* $a->isSuperTypeOf($b)->no(); false = pending exception */
	[[nodiscard]] static bool isSuperTypeOfNo(zend_object *a, zval *b, bool &out)
	{
		zv::Val result = pt_type_op(a, PT_OP_IS_SUPER_TYPE_OF, 1, b);
		if (UNEXPECTED(result.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(result.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function no() on %s", zend_zval_value_name(result.raw()));
			return false;
		}
		return resultNo(Z_OBJ_P(result.raw()), out);
	}

	/* $result->no() of an IsSuperTypeOfResult: the native result's value, the
	 * method of anything else; false = pending exception */
	[[nodiscard]] static bool resultNo(zend_object *result, bool &out)
	{
		if (EXPECTED(result->ce == pt_ce_is_super_type_of_result)) {
			zend_long value = pt_result_value(result);
			if (UNEXPECTED(value < 0)) return false;
			out = value == PT_TRI_NO;
			return true;
		}
		zv::Val no = pt_type_call(result, PT_LC("no"), 0, NULL);
		if (UNEXPECTED(no.isUndef())) return false;
		out = zend_is_true(no.raw());
		return true;
	}

	/* $result->yes() of an IsSuperTypeOfResult, like resultNo(); false = pending exception */
	[[nodiscard]] static bool resultYes(zend_object *result, bool &out)
	{
		if (EXPECTED(result->ce == pt_ce_is_super_type_of_result)) {
			zend_long value = pt_result_value(result);
			if (UNEXPECTED(value < 0)) return false;
			out = value == PT_TRI_YES;
			return true;
		}
		zv::Val yes = pt_type_call(result, PT_LC("yes"), 0, NULL);
		if (UNEXPECTED(yes.isUndef())) return false;
		out = zend_is_true(yes.raw());
		return true;
	}

	/* TypeCombinator::intersect($a, $b) */
	static zv::Val intersectTypes(zval *a, zval *b)
	{
		zv::Args args{a, b};
		return pt_type_combinator_intersect(2, args);
	}

	/* TypeCombinator::union($a, $b) */
	static zv::Val unionTypes(zval *a, zval *b)
	{
		zv::Args args{a, b};
		return pt_type_combinator_union(2, args);
	}

	/* $holder->getKey() of a ConditionalExpressionHolder: the native key
	 * builder for a native holder, the method otherwise; NULL = pending
	 * exception */
	static zend_string *conditionalHolderKey(zv::Ref holder)
	{
		holder = holder.deref();
		if (UNEXPECTED(!holder.isObject())) {
			zend_throw_error(NULL, "Call to a member function getKey() on %s", zend_zval_value_name(holder.raw()));
			return NULL;
		}
		if (EXPECTED(holder.asObject()->ce == pt_ce_cond_expr_holder)) {
			zv::ObjRef object(holder.asObject());
			zv::Ref conditions = object.propAt(PT_CEH_PROP_CONDS).deref();
			zv::Ref typeHolder = object.propAt(PT_CEH_PROP_TYPEHOLDER).deref();
			if (UNEXPECTED(!conditions.isArray() || !typeHolder.isObject())) {
				zend_throw_error(NULL, "phpstan_turbo: ConditionalExpressionHolder is not initialized");
				return NULL;
			}
			return pt_ceh_key_build(conditions.asArrayTable(), typeHolder.raw());
		}
		zv::Val key = pt_type_call(holder.asObject(), PT_LC("getkey"), 0, NULL);
		if (UNEXPECTED(key.isUndef())) return NULL;
		return zval_get_string(key.raw());
	}

	/* $holder->getTypeHolder() / ->getConditionExpressionTypeHolders() of a
	 * ConditionalExpressionHolder: its slots when it is the native class,
	 * its methods otherwise */
	static zv::Val conditionalHolderRead(zv::Ref holder, uint32_t slot, const char *lcname, size_t len)
	{
		holder = holder.deref();
		if (UNEXPECTED(!holder.isObject())) {
			zend_throw_error(NULL, "Call to a member function %s() on %s", lcname, zend_zval_value_name(holder.raw()));
			return zv::Val();
		}
		if (EXPECTED(holder.asObject()->ce == pt_ce_cond_expr_holder)) return zv::Val::copyOf(zv::ObjRef(holder.asObject()).propAt(slot).deref());
		return pt_type_call(holder.asObject(), lcname, len, 0, NULL);
	}

	static zv::Val conditionalTypeHolder(zv::Ref holder) { return conditionalHolderRead(holder, PT_CEH_PROP_TYPEHOLDER, PT_LC("gettypeholder")); }
	static zv::Val conditionalConditions(zv::Ref holder) { return conditionalHolderRead(holder, PT_CEH_PROP_CONDS, PT_LC("getconditionexpressiontypeholders")); }

	/* new ConditionalExpressionHolder($conditions, $typeHolder) — the
	 * shadowed class through its own class entry (rule 4) */
	static zv::Val newConditionalExpressionHolder(zv::Ref conditions, zv::Ref typeHolder)
	{
		zval raw;
		object_init_ex(&raw, pt_ce_cond_expr_holder);
		zv::Val holder = zv::Val::adopt(raw);
		zv::ObjRef object(holder.ref().asObject());
		object.propAtWrite(PT_CEH_PROP_CONDS, zv::Val::copyOf(conditions.deref()));
		object.propAtWrite(PT_CEH_PROP_TYPEHOLDER, zv::Val::copyOf(typeHolder.deref()));
		return holder;
	}

	/* (twin 3993 / 4003) */
	zv::Val filterByValue(zend_object *expr, bool truthy)
	{
		zv::Ref typeSpecifier = service(PT_MSS_TYPE_SPECIFIER);
		if (UNEXPECTED(!typeSpecifier.isObject())) return uninitializedProperty("typeSpecifier");
		/* the singleton, borrowed: the context registry holds it */
		zend_object *context = truthy ? pt_type_specifier_context_create_truthy() : pt_type_specifier_context_create_falsey();
		if (UNEXPECTED(context == NULL)) return zv::Val();
		zv::Val specifiedTypes = pt_type_specifier_specify_types_in_condition(typeSpecifier.asObject(), thisZval(), expr, context);
		if (UNEXPECTED(specifiedTypes.isUndef())) return zv::Val();

		/* if ($specifiedTypes->isEquality() && $this->getType($expr)->isBoolean()->yes()) {
		 *     $specifiedTypes = $specifiedTypes->unionWith($this->typeSpecifier->create(
		 *         $expr, new ConstantBooleanType($truthy), TypeSpecifierContext::createTrue(), $this)); } */
		bool isEquality;
		if (UNEXPECTED(!pt_specified_types_is_equality(specifiedTypes.raw(), isEquality))) return zv::Val();
		if (isEquality) {
			zval exprValue;
			ZVAL_OBJ(&exprValue, expr);
			zv::Val exprType = thisGetType(&exprValue);
			if (UNEXPECTED(exprType.isUndef())) return zv::Val();
			zend_long isBoolean = pt_type_op_trinary(Z_OBJ_P(exprType.raw()), PT_OP_IS_BOOLEAN, 0, NULL);
			if (UNEXPECTED(isBoolean < 0)) return zv::Val();
			if (isBoolean == PT_TRI_YES) {
				zval constantBoolean;
				if (UNEXPECTED(!pt_constant_boolean_type_new(&constantBoolean, truthy))) return zv::Val();
				zv::Val booleanType = zv::Val::adopt(constantBoolean);
				zend_object *trueContext = pt_type_specifier_context_create_true();
				if (UNEXPECTED(trueContext == NULL)) return zv::Val();
				zval createArgs[4];
				ZVAL_OBJ(&createArgs[0], expr);
				ZVAL_COPY_VALUE(&createArgs[1], booleanType.raw());
				ZVAL_OBJ(&createArgs[2], trueContext);
				ZVAL_COPY_VALUE(&createArgs[3], thisZval());
				zv::Val equalityTypes = pt_type_call(typeSpecifier.asObject(), PT_LC("create"), 4, createArgs);
				if (UNEXPECTED(equalityTypes.isUndef())) return zv::Val();
				specifiedTypes = pt_specified_types_union_with(Z_OBJ_P(specifiedTypes.raw()), equalityTypes.raw());
				if (UNEXPECTED(specifiedTypes.isUndef())) return zv::Val();
			}
		}

		return thisApplySpecifiedTypes(specifiedTypes.raw());
	}

	/* one entry of applySpecifiedTypes()' sorted batch; exprString is
	 * borrowed from the batch's key owner, expr / type / terms from the
	 * SpecifiedTypes tables the caller holds */
	struct TypeSpecification
	{
		bool sure;
		zend_string *exprString;
		zval *expr;
		zval *type;
		zval *terms;
	};

	/* an owned copy of an array key, kept alive by $owner */
	static zend_string *ownedKey(zv::Arr &owner, zend_string *skey, zend_ulong idx)
	{
		zend_string *key = skey != NULL ? zend_string_copy(skey) : zend_long_to_str((zend_long) idx);
		zval value;
		ZVAL_STR(&value, key);
		owner.push(zv::Val::adopt(value));
		return key;
	}

	/* $expr instanceof Node\Scalar || $expr instanceof Array_ || $expr
	 * instanceof Expr\UnaryMinus && $expr->expr instanceof Node\Scalar */
	static bool isNeverSpecifiedExpr(zval *expr, bool &out)
	{
		out = false;
		bool is;
		if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_SCALAR, is))) return false;
		if (is) {
			out = true;
			return true;
		}
		if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_ARRAY_EXPR, is))) return false;
		if (is) {
			out = true;
			return true;
		}
		if (UNEXPECTED(!isInstance(zv::Ref(expr), PT_CLASS_UNARY_MINUS, is))) return false;
		if (!is) return true;
		zv::Ref inner = nodeProp(Z_OBJ_P(expr), PT_LC("expr"));
		if (UNEXPECTED(inner.raw() == NULL)) return false;
		return isInstance(inner.deref(), PT_CLASS_SCALAR, out);
	}

	/* one of the three SpecifiedTypes tables into the batch */
	static bool collectTypeSpecifications(zval *table, bool sure, bool alternative, std::vector<TypeSpecification> &out, zv::Arr &keyOwner)
	{
		if (UNEXPECTED(Z_TYPE_P(table) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: SpecifiedTypes did not answer with an array");
			return false;
		}
		for (auto entry : zv::ArrRef(table)) {
			zv::Ref pair = entry.value().deref();
			if (UNEXPECTED(!pair.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: a SpecifiedTypes entry is not an array");
				return false;
			}
			zval *expr = zend_hash_index_find(pair.asArrayTable(), 0);
			zval *second = zend_hash_index_find(pair.asArrayTable(), 1);
			if (UNEXPECTED(expr == NULL || second == NULL)) {
				zend_throw_error(NULL, "phpstan_turbo: a SpecifiedTypes entry has an unexpected shape");
				return false;
			}
			ZVAL_DEREF(expr);
			ZVAL_DEREF(second);
			if (UNEXPECTED(Z_TYPE_P(expr) != IS_OBJECT)) {
				zend_throw_error(NULL, "phpstan_turbo: a SpecifiedTypes entry has no expression");
				return false;
			}
			bool skip;
			if (UNEXPECTED(!isNeverSpecifiedExpr(expr, skip))) return false;
			if (skip) continue;
			TypeSpecification spec;
			spec.sure = sure;
			spec.exprString = ownedKey(keyOwner, entry.stringKeyOrNull(), entry.indexKey());
			spec.expr = expr;
			spec.type = alternative ? NULL : second;
			spec.terms = alternative ? second : NULL;
			out.push_back(spec);
		}
		return true;
	}

	/* $specifiedTypes->shouldOverwrite(); false = pending exception */
	[[nodiscard]] static bool shouldOverwrite(zend_object *specifiedTypes, bool &out)
	{
		return pt_specified_types_should_overwrite(specifiedTypes, out);
	}

	/* $scope->isComplexUnionType($type) on any scope object */
	static bool otherIsComplexUnionType(zend_object *scopeObject, zval *type, bool &out)
	{
		zv::Val result = otherPrivate(scopeObject, PT_LC("iscomplexuniontype"), 1, type, [&](MutatingScope &other) {
			bool value;
			if (UNEXPECTED(!other.isComplexUnionType(type, value))) return zv::Val();
			return zv::Val::boolean(value);
		});
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	/*
	 * applySpecifiedTypes()' alternative-form evaluator: the union over the
	 * entry's terms of `(sure ?? current) minus subtract`. $current may be
	 * NULL; $isNull is the twin's null answer (a current-type-dependent term
	 * with no known current type). false = pending exception.
	 */
	[[nodiscard]] static bool evaluateAlternativeTerms(zval *terms, zval *current, zv::Val &out, bool &isNull)
	{
		isNull = false;
		if (UNEXPECTED(Z_TYPE_P(terms) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: an alternative SpecifiedTypes entry has no terms");
			return false;
		}
		uint32_t count = zend_hash_num_elements(Z_ARRVAL_P(terms));
		std::vector<zval> argv;
		std::vector<zv::Val> owned;
		argv.reserve(count);
		owned.reserve(2 * count);
		for (auto entry : zv::ArrRef(terms)) {
			zv::Ref term = entry.value().deref();
			if (UNEXPECTED(!term.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: an alternative term is not an array");
				return false;
			}
			zval *sure = zend_hash_index_find(term.asArrayTable(), 0);
			zval *subtract = zend_hash_index_find(term.asArrayTable(), 1);
			if (UNEXPECTED(sure == NULL || subtract == NULL)) {
				zend_throw_error(NULL, "phpstan_turbo: an alternative term has an unexpected shape");
				return false;
			}
			ZVAL_DEREF(sure);
			ZVAL_DEREF(subtract);
			bool hasCurrent = current != NULL && Z_TYPE_P(current) != IS_NULL;
			zval *base = Z_TYPE_P(sure) != IS_NULL ? sure : current;
			if (base == NULL || Z_TYPE_P(base) == IS_NULL) {
				isNull = true;
				return true;
			}
			if (Z_TYPE_P(sure) != IS_NULL && hasCurrent) {
				// a sure type can be an accessory type alone, as
				// non-empty-array, which means something only intersected
				// with a type it refines
				zval intersectArgs[2];
				ZVAL_COPY_VALUE(&intersectArgs[0], sure);
				ZVAL_COPY_VALUE(&intersectArgs[1], current);
				zv::Val intersected = pt_type_combinator_intersect(2, intersectArgs);
				if (UNEXPECTED(intersected.isUndef())) return false;
				owned.push_back(std::move(intersected));
				base = owned.back().raw();
			}
			if (Z_TYPE_P(subtract) != IS_NULL) {
				zv::Val removed = pt_type_combinator_remove(base, subtract);
				if (UNEXPECTED(removed.isUndef())) return false;
				argv.push_back(*removed.raw());
				owned.push_back(std::move(removed));
			} else {
				argv.push_back(*base);
			}
		}
		out = pt_type_combinator_union((uint32_t) argv.size(), argv.data());
		return EXPECTED(!out.isUndef());
	}

	/* applySpecifiedTypes()' in-place specification step: the batch's one
	 * unpublished working copy opens on the first specification and takes
	 * every later one. false = pending exception */
	[[nodiscard]] bool specifyInBatch(zend_object *expr, zval *newType, zval *newNativeType, zv::Val &scope, zend_object *&scopeObject, bool &scopeIsWorkingCopy, zval *trackedType, zval *trackedNativeType)
	{
		bool noop;
		if (UNEXPECTED(!isSpecifyExpressionTypeNoop(expr, newType, noop))) return false;
		if (noop) return true;
		if (!scopeIsWorkingCopy) {
			zv::Val opened = otherPrivate(scopeObject, PT_LC("openspecificationscope"), 0, NULL, [&](MutatingScope &other) { return other.openSpecificationScope(); });
			if (UNEXPECTED(opened.isUndef())) return false;
			zend_object *openedObject = requireObject(opened, "specifyExpressionTypeInPlace");
			if (UNEXPECTED(openedObject == NULL)) return false;
			scope = std::move(opened);
			scopeObject = openedObject;
			scopeIsWorkingCopy = true;
		}
		return otherSpecifyInPlace(scopeObject, expr, newType, newNativeType, pt_trinary_singleton(PT_TRI_YES), trackedType, trackedNativeType);
	}

	/* $specifiedExpressions[$exprString] = ExpressionTypeHolder::createYes($expr, $holderType) */
	static bool recordSpecifiedExpression(zv::Arr &specifiedExpressions, zend_object *scopeObject, zend_string *exprString, zend_object *expr, zval *fallbackType)
	{
		HashTable *table = otherTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(table == NULL)) return false;
		zval *existing = zend_symtable_find(table, exprString);
		zv::Val trackedType;
		if (existing != NULL) {
			trackedType = holderType(zv::Ref(existing));
			if (UNEXPECTED(trackedType.isUndef())) return false;
		} else {
			trackedType = zv::Val::copyOf(zv::Ref(fallbackType));
		}
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		zval holder;
		pt_holder_create(&holder, &exprZv, trackedType.raw(), PT_TRI_YES);
		specifiedExpressions.set(exprString, zv::Val::adopt(holder));
		return true;
	}

	/* (twin) — the batch, then the rounds over the tracked comparison
	 * verdicts whose reads the batch changed */
	zv::Val applySpecifiedTypes(zval *specifiedTypesArg)
	{
		zv::Val pair = applySpecifiedTypesBatch(specifiedTypesArg);
		zv::Val scope;
		zv::Val changed;
		if (UNEXPECTED(!unpackBatch(pair, scope, changed))) return zv::Val();
		if (UNEXPECTED(!narrowCopiesAfterBatch(scope, changed))) return zv::Val();
		for (int round = 0; zend_hash_num_elements(Z_ARRVAL_P(changed.raw())) > 0 && round < PT_MS_RELATIONAL_FACT_ROUNDS_LIMIT; round++) {
			zend_object *scopeObject = Z_OBJ_P(scope.raw());
			zv::Val factTypes = otherPrivate(scopeObject, PT_LC("respecifyrelationalfacts"), 1, changed.raw(), [&](MutatingScope &other) {
				return other.respecifyRelationalFacts(Z_ARRVAL_P(changed.raw()));
			});
			if (UNEXPECTED(factTypes.isUndef())) return zv::Val();
			if (factTypes.ref().isNull()) break;
			zv::Val next = otherPrivate(scopeObject, PT_LC("applyspecifiedtypesbatch"), 1, factTypes.raw(), [&](MutatingScope &other) {
				return other.applySpecifiedTypesBatch(factTypes.raw());
			});
			if (UNEXPECTED(!unpackBatch(next, scope, changed))) return zv::Val();
			if (UNEXPECTED(!narrowCopiesAfterBatch(scope, changed))) return zv::Val();
		}

		return scope;
	}

	/* [$scope, $changedExpressions] = $scope->narrowExpressionsHoldingSameValue($this, $changedExpressions);
	 * false = pending exception */
	[[nodiscard]] bool narrowCopiesAfterBatch(zv::Val &scope, zv::Val &changed)
	{
		if (zend_hash_num_elements(Z_ARRVAL_P(changed.raw())) == 0) return true;
		zv::Args args{self, changed.raw()};
		zv::Val narrowed = otherPrivate(Z_OBJ_P(scope.raw()), PT_LC("narrowexpressionsholdingsamevalue"), 2, args, [&](MutatingScope &other) {
			return other.narrowExpressionsHoldingSameValue(self, changed.raw());
		});
		return unpackBatch(narrowed, scope, changed);
	}

	/* private static (twin intersectKeepingNarrower()): intersecting each part
	 * of two unions can lose what the narrower one knows, so it is kept as it is */
	static zv::Val intersectKeepingNarrower(zval *type, zval *narrowedType)
	{
		bool contains;
		if (UNEXPECTED(!isSuperTypeOfYes(Z_OBJ_P(type), narrowedType, contains))) return zv::Val();
		if (contains) return zv::Val::copyOf(zv::Ref(narrowedType));
		if (UNEXPECTED(!isSuperTypeOfYes(Z_OBJ_P(narrowedType), type, contains))) return zv::Val();
		if (contains) return zv::Val::copyOf(zv::Ref(type));
		return intersectTypes(type, narrowedType);
	}

	/* (twin) narrowExpressionsHoldingSameValue(): [$scope, $changedExpressions] */
	zv::Val narrowExpressionsHoldingSameValue(zend_object *before, zval *changedExpressions)
	{
		zv::Arr pair = zv::Arr::create(2);
		zv::Val scope = self_();
		zend_object *scopeObject = self;
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes") || !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) return zv::Val();

		/* the names and holders of the variables that hold each value, held:
		 * the types' methods can reach userland code */
		struct Member
		{
			zv::Str key;
			zv::Val holder;
		};
		std::vector<std::pair<zend_long, std::vector<Member>>> groups;
		/* the values one of whose holders was narrowed, usually none */
		std::vector<zend_long> narrowedValueIds;
		zv::Val heldTypes = zv::Val::copyOf(slot(PT_MS_PROP_EXPRESSION_TYPES).deref());
		if (zend_hash_num_elements(Z_ARRVAL_P(changedExpressions)) > 0) {
			for (auto entry : zv::ArrRef(heldTypes.raw())) {
				zend_long valueId;
				if (UNEXPECTED(!holderValueId(entry.value(), valueId))) return zv::Val();
				if (EXPECTED(valueId == 0) || entry.stringKeyOrNull() == NULL) continue;
				if (std::find(narrowedValueIds.begin(), narrowedValueIds.end(), valueId) != narrowedValueIds.end()) continue;
				HashTable *typesBefore = otherTable(before, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
				if (UNEXPECTED(typesBefore == NULL)) return zv::Val();
				zval *holderBefore = zend_symtable_find(typesBefore, entry.stringKeyOrNull());
				if (holderBefore != NULL) {
					bool same = sameObject(zv::Ref(holderBefore), entry.value());
					if (!same && UNEXPECTED(!holderEqualTypes(zv::Ref(holderBefore), entry.value(), same))) return zv::Val();
					if (same) continue;
				}
				narrowedValueIds.push_back(valueId);
			}
		}
		if (!narrowedValueIds.empty()) {
			for (auto entry : zv::ArrRef(heldTypes.raw())) {
				zend_long valueId;
				if (UNEXPECTED(!holderValueId(entry.value(), valueId))) return zv::Val();
				if (EXPECTED(valueId == 0) || entry.stringKeyOrNull() == NULL) continue;
				if (std::find(narrowedValueIds.begin(), narrowedValueIds.end(), valueId) == narrowedValueIds.end()) continue;
				std::vector<Member> *members = NULL;
				for (auto &group : groups) {
					if (group.first != valueId) continue;
					members = &group.second;
					break;
				}
				if (members == NULL) {
					groups.emplace_back(valueId, std::vector<Member>());
					members = &groups.back().second;
				}
				members->push_back({ zv::Str::copyOf(entry.stringKey()), zv::Val::copyOf(entry.value().deref()) });
			}
		}

		zv::Arr specifiedExpressions = zv::Arr::create(0);
		for (auto &group : groups) {
			for (Member &narrowedMember : group.second) {
				zv::Ref narrowed = narrowedMember.holder.ref();
				HashTable *typesBefore = otherTable(before, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
				if (UNEXPECTED(typesBefore == NULL)) return zv::Val();
				zval *holderBefore = zend_symtable_find(typesBefore, narrowedMember.key.get());
				if (holderBefore != NULL) {
					bool same = sameObject(zv::Ref(holderBefore), narrowed);
					if (!same && UNEXPECTED(!holderEqualTypes(zv::Ref(holderBefore), narrowed, same))) return zv::Val();
					if (same) continue;
				}
				zval *narrowedNative = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).deref().raw()), narrowedMember.key.get());
				zv::Val narrowedType = holderType(narrowed);
				zv::Val narrowedNativeType = holderType(narrowedNative != NULL ? zv::Ref(narrowedNative) : narrowed);
				if (UNEXPECTED(narrowedType.isUndef() || narrowedNativeType.isUndef())) return zv::Val();
				for (Member &member : group.second) {
					if (&member == &narrowedMember) continue;
					HashTable *types = otherTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
					if (UNEXPECTED(types == NULL)) return zv::Val();
					zval *found = zend_symtable_find(types, member.key.get());
					if (UNEXPECTED(found == NULL)) {
						pt_throw_should_not_happen();
						return zv::Val();
					}
					zv::Val holder = zv::Val::copyOf(zv::Ref(found).deref());
					bool same;
					if (UNEXPECTED(!holderEqualTypes(holder.ref(), narrowed, same))) return zv::Val();
					if (same) continue;
					zv::Val heldType = holderType(holder.ref());
					if (UNEXPECTED(heldType.isUndef())) return zv::Val();
					zv::Val type = intersectKeepingNarrower(heldType.raw(), narrowedType.raw());
					if (UNEXPECTED(type.isUndef())) return zv::Val();
					if (UNEXPECTED(!typeEquals(type.raw(), heldType.raw(), same))) return zv::Val();
					if (same) continue;
					if (scopeObject == self) {
						scope = openSpecificationScope();
						if (UNEXPECTED(scope.isUndef())) return zv::Val();
						scopeObject = requireObject(scope, "specifyExpressionTypeInPlace");
						if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
					}
					HashTable *nativeTypes = otherTable(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
					if (UNEXPECTED(nativeTypes == NULL)) return zv::Val();
					zval *nativeHolder = zend_symtable_find(nativeTypes, member.key.get());
					zv::Val nativeType;
					if (nativeHolder != NULL) {
						zv::Val heldNativeType = holderType(zv::Ref(nativeHolder));
						if (UNEXPECTED(heldNativeType.isUndef())) return zv::Val();
						nativeType = intersectKeepingNarrower(heldNativeType.raw(), narrowedNativeType.raw());
						if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
					} else {
						nativeType = zv::Val::copyOf(type.ref());
					}
					zv::Val expr = holderExpr(holder.ref());
					if (UNEXPECTED(expr.isUndef())) return zv::Val();
					if (UNEXPECTED(!otherSpecifyInPlace(scopeObject, Z_OBJ_P(expr.raw()), type.raw(), nativeType.raw(), pt_trinary_singleton(PT_TRI_YES)))) return zv::Val();
					types = otherTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
					if (UNEXPECTED(types == NULL)) return zv::Val();
					found = zend_symtable_find(types, member.key.get());
					if (UNEXPECTED(found == NULL)) {
						pt_throw_should_not_happen();
						return zv::Val();
					}
					specifiedExpressions.set(member.key.get(), zv::Val::copyOf(zv::Ref(found).deref()));
				}
			}
		}
		if (zend_hash_num_elements(specifiedExpressions.table()) == 0) {
			pair.push(std::move(scope));
			pair.push(zv::Val::copyOf(zv::Ref(changedExpressions)));
			return zv::Val(std::move(pair));
		}

		zv::Val processed = otherPrivate(scopeObject, PT_LC("processconditionalexpressionsafterspecifying"), 1, specifiedExpressions.raw(), [&](MutatingScope &other) {
			return other.processConditionalExpressionsAfterSpecifying(specifiedExpressions.table());
		});
		if (UNEXPECTED(processed.isUndef())) return zv::Val();

		/* $specifiedExpressions + $changedExpressions */
		specifiedExpressions.separate();
		for (auto entry : zv::ArrRef(changedExpressions)) {
			if (pt_ht_exists(specifiedExpressions.table(), entry.stringKeyOrNull(), entry.indexKey())) continue;
			zval copy;
			ZVAL_COPY(&copy, entry.value().raw());
			pt_ht_add_new(specifiedExpressions.table(), entry.stringKeyOrNull(), entry.indexKey(), &copy);
		}
		pair.push(std::move(processed));
		pair.push(zv::Val(std::move(specifiedExpressions)));
		return zv::Val(std::move(pair));
	}

	/* [$scope, $changedExpressions] = <applySpecifiedTypesBatch()'s answer>;
	 * false = pending exception */
	[[nodiscard]] static bool unpackBatch(zv::Val &pair, zv::Val &scope, zv::Val &changed)
	{
		if (UNEXPECTED(pair.isUndef())) return false;
		zval *scopeZv = Z_TYPE_P(pair.raw()) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(pair.raw()), 0) : NULL;
		zval *changedZv = Z_TYPE_P(pair.raw()) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(pair.raw()), 1) : NULL;
		if (UNEXPECTED(scopeZv == NULL || changedZv == NULL || Z_TYPE_P(scopeZv) != IS_OBJECT || Z_TYPE_P(changedZv) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: applySpecifiedTypesBatch() answered an unexpected shape");
			return false;
		}
		zv::Val nextScope = zv::Val::copyOf(zv::Ref(scopeZv));
		zv::Val nextChanged = zv::Val::copyOf(zv::Ref(changedZv));
		scope = std::move(nextScope);
		changed = std::move(nextChanged);
		return true;
	}

	/* (twin) Mirrors respecifyRelationalFacts() */
	zv::Val respecifyRelationalFacts(HashTable *changedExpressions)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		zv::Val factTypes;
		bool hasFactTypes = false;
		bool nativeTypesPromoted = slotBool(PT_MS_PROP_NATIVE_TYPES_PROMOTED);
		zv::Arr expressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()));
		for (auto entry : zv::TableRef(expressionTypes.table())) {
			zv::Ref factHolder = entry.value().deref();
			zv::Val fact = holderExpr(factHolder);
			if (UNEXPECTED(fact.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(fact.raw()) != IS_OBJECT)) {
				zend_type_error("phpstan_turbo: ExpressionTypeHolder::getExpr() did not answer with an object");
				return zv::Val();
			}
			int relational = pt_binary_op_handler_is_relational_comparison(fact.raw());
			if (UNEXPECTED(relational < 0)) return zv::Val();
			if (!relational) continue;
			zend_long certainty = holderCertainty(factHolder);
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			if (certainty != PT_TRI_YES) continue;
			zend_string *skey = entry.stringKeyOrNull();
			zv::Str factString = zv::Str::adopt(skey != NULL ? zend_string_copy(skey) : zend_long_to_str((zend_long) entry.indexKey()));
			if (zend_symtable_exists(changedExpressions, factString.get())) continue;
			zv::Val verdict = holderType(factHolder);
			if (UNEXPECTED(verdict.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(verdict.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function isTrue() on %s", zend_zval_value_name(verdict.raw()));
				return zv::Val();
			}
			zend_object *context;
			zv::Val isTrue = pt_type_call(Z_OBJ_P(verdict.raw()), PT_LC("istrue"), 0, NULL);
			if (UNEXPECTED(isTrue.isUndef())) return zv::Val();
			zend_long isTrueValue = pt_type_trinary_value(isTrue.raw());
			if (UNEXPECTED(isTrueValue < 0)) return zv::Val();
			if (isTrueValue == PT_TRI_YES) {
				context = pt_type_specifier_context_create_truthy();
			} else {
				zv::Val isFalse = pt_type_call(Z_OBJ_P(verdict.raw()), PT_LC("isfalse"), 0, NULL);
				if (UNEXPECTED(isFalse.isUndef())) return zv::Val();
				zend_long isFalseValue = pt_type_trinary_value(isFalse.raw());
				if (UNEXPECTED(isFalseValue < 0)) return zv::Val();
				if (isFalseValue != PT_TRI_YES) continue;
				context = pt_type_specifier_context_create_falsey();
			}
			if (UNEXPECTED(context == NULL)) return zv::Val();

			/* a read's key is part of the verdict's key */
			bool mayReadChanged = false;
			for (auto changedEntry : zv::TableRef(changedExpressions)) {
				zend_string *changedKey = changedEntry.stringKeyOrNull();
				zv::Str changedString = zv::Str::adopt(changedKey != NULL ? zend_string_copy(changedKey) : zend_long_to_str((zend_long) changedEntry.indexKey()));
				if (ZSTR_LEN(changedString.get()) == 0 || zend_memnstr(ZSTR_VAL(factString.get()), ZSTR_VAL(changedString.get()), ZSTR_LEN(changedString.get()), ZSTR_VAL(factString.get()) + ZSTR_LEN(factString.get())) != NULL) {
					mayReadChanged = true;
					break;
				}
			}
			if (!mayReadChanged) continue;

			zend_object *factObject = Z_OBJ_P(fact.raw());
			zv::Ref left = nodeProp(factObject, PT_LC("left"));
			zv::Ref right = nodeProp(factObject, PT_LC("right"));
			if (UNEXPECTED(left.raw() == NULL || right.raw() == NULL)) return zv::Val();
			zval *sides[2] = { left.deref().raw(), right.deref().raw() };
			bool sideChanged[2] = { false, false };
			bool relatable = true;
			for (int side = 0; side < 2; side++) {
				zv::Val reads = pt_binary_op_handler_get_relatable_reads(sides[side]);
				if (UNEXPECTED(reads.isUndef())) return zv::Val();
				if (reads.ref().isNull()) {
					relatable = false;
					break;
				}
				for (auto readEntry : zv::ArrRef(reads.raw())) {
					zv::Val readKey = thisGetNodeKey(readEntry.value().deref().raw());
					if (UNEXPECTED(readKey.isUndef())) return zv::Val();
					if (UNEXPECTED(Z_TYPE_P(readKey.raw()) != IS_STRING)) {
						zend_type_error("MutatingScope::getNodeKey(): Return value must be of type string, %s returned", zend_zval_value_name(readKey.raw()));
						return zv::Val();
					}
					if (zend_symtable_exists(changedExpressions, Z_STR_P(readKey.raw()))) {
						sideChanged[side] = true;
						break;
					}
				}
			}
			if (!relatable) continue;
			if (!sideChanged[0] && !sideChanged[1]) continue;

			/* the verdict itself would decide the comparison, and a decided
			 * comparison narrows nothing */
			zv::Val evaluationScope = openSpecificationScope();
			if (UNEXPECTED(evaluationScope.isUndef())) return zv::Val();
			zend_object *evaluationObject = requireObject(evaluationScope, "respecifyRelationalFacts");
			if (UNEXPECTED(evaluationObject == NULL)) return zv::Val();
			if (UNEXPECTED(!writeScopeTable(evaluationObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), factString.get(), NULL)
				|| !writeScopeTable(evaluationObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"), factString.get(), NULL))) {
				return zv::Val();
			}
			zv::Val storage = pt_expression_result_storage_new();
			if (UNEXPECTED(storage.isUndef())) return zv::Val();
			zv::Val result = processExprOnDemand(factObject, evaluationScope.raw(), std::move(storage));
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			zval contextZv;
			ZVAL_OBJ(&contextZv, context);
			zv::Val specified = pt_expression_result_get_specified_types(result.raw(), &contextZv, nativeTypesPromoted);
			if (UNEXPECTED(specified.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(specified.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function removeExpr() on %s", zend_zval_value_name(specified.raw()));
				return zv::Val();
			}
			specified = pt_specified_types_remove_expr(Z_OBJ_P(specified.raw()), factString.get());
			if (UNEXPECTED(specified.isUndef())) return zv::Val();
			/* an operand learns nothing new from an unchanged other side */
			if (sideChanged[0] != sideChanged[1]) {
				zv::Val changedSideKey = thisGetNodeKey(sides[sideChanged[0] ? 0 : 1]);
				if (UNEXPECTED(changedSideKey.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(changedSideKey.raw()) != IS_STRING)) {
					zend_type_error("MutatingScope::getNodeKey(): Return value must be of type string, %s returned", zend_zval_value_name(changedSideKey.raw()));
					return zv::Val();
				}
				specified = pt_specified_types_remove_expr(Z_OBJ_P(specified.raw()), Z_STR_P(changedSideKey.raw()));
				if (UNEXPECTED(specified.isUndef())) return zv::Val();
			}
			if (!hasFactTypes) {
				factTypes = std::move(specified);
				hasFactTypes = true;
			} else {
				factTypes = pt_specified_types_union_with(Z_OBJ_P(factTypes.raw()), specified.raw());
				if (UNEXPECTED(factTypes.isUndef())) return zv::Val();
			}
		}

		if (!hasFactTypes) return zv::Val::null();
		return factTypes;
	}

	/* (twin) applySpecifiedTypesBatch(): [the narrowed scope, the
	 * expressions whose tracked type it changed] */
	zv::Val applySpecifiedTypesBatch(zval *specifiedTypesArg)
	{
		if (UNEXPECTED(Z_TYPE_P(specifiedTypesArg) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getDeferredAugments() on %s", zend_zval_value_name(specifiedTypesArg));
			return zv::Val();
		}
		zv::Val specifiedTypes = zv::Val::copyOf(zv::Ref(specifiedTypesArg));

		/* the deferred augments see this scope's pre-application state — the
		 * application point of the narrowing; their entries join this batch */
		zv::Val augments = pt_specified_types_get_deferred_augments(Z_OBJ_P(specifiedTypes.raw()));
		if (UNEXPECTED(augments.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(augments.raw()) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: getDeferredAugments() did not answer with an array");
			return zv::Val();
		}
		if (zend_hash_num_elements(Z_ARRVAL_P(augments.raw())) > 0) {
			zv::Arr pending = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(augments.raw())));
			for (auto entry : zv::ArrRef(augments.raw())) {
				pending.push(entry.value().deref());
			}
			for (zend_ulong cursor = 0;; cursor++) {
				zval *slotZv = zend_hash_index_find(pending.table(), cursor);
				if (slotZv == NULL) break;
				zv::Val augment = zv::Val::copyOf(zv::Ref(slotZv).deref());
				if (UNEXPECTED(Z_TYPE_P(augment.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function evaluate() on %s", zend_zval_value_name(augment.raw()));
					return zv::Val();
				}
				zend_object *augmentObject = Z_OBJ_P(augment.raw());
				zv::Val augmentTypes = augmentObject->ce == pt_ce_disjunction_holder_projection_augment
					? pt_disjunction_holder_projection_augment_evaluate(augmentObject, thisZval())
					: pt_disjunction_branch_union_augment_evaluate(augmentObject, thisZval());
				if (UNEXPECTED(augmentTypes.isUndef())) return zv::Val();
				if (Z_TYPE_P(augmentTypes.raw()) == IS_NULL) continue;
				if (UNEXPECTED(Z_TYPE_P(augmentTypes.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function getDeferredAugments() on %s", zend_zval_value_name(augmentTypes.raw()));
					return zv::Val();
				}
				zv::Val nested = pt_specified_types_get_deferred_augments(Z_OBJ_P(augmentTypes.raw()));
				if (UNEXPECTED(nested.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(nested.raw()) != IS_ARRAY)) {
					zend_throw_error(NULL, "phpstan_turbo: getDeferredAugments() did not answer with an array");
					return zv::Val();
				}
				for (auto entry : zv::ArrRef(nested.raw())) {
					pending.push(entry.value().deref());
				}
				zv::Val united = pt_specified_types_union_with(Z_OBJ_P(specifiedTypes.raw()), augmentTypes.raw());
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(united.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "phpstan_turbo: unionWith() did not answer with an object");
					return zv::Val();
				}
				specifiedTypes = std::move(united);
			}
		}

		zend_object *specifiedTypesObject = Z_OBJ_P(specifiedTypes.raw());
		zv::Val sureTypes = pt_specified_types_get_sure_types(specifiedTypesObject);
		if (UNEXPECTED(sureTypes.isUndef())) return zv::Val();
		zv::Val sureNotTypes = pt_specified_types_get_sure_not_types(specifiedTypesObject);
		if (UNEXPECTED(sureNotTypes.isUndef())) return zv::Val();
		zv::Val alternativeTypes = pt_specified_types_get_alternative_types(specifiedTypesObject);
		if (UNEXPECTED(alternativeTypes.isUndef())) return zv::Val();

		std::vector<TypeSpecification> typeSpecifications;
		zv::Arr keyOwner = zv::Arr::create(8);
		if (UNEXPECTED(!collectTypeSpecifications(sureTypes.raw(), true, false, typeSpecifications, keyOwner)
			|| !collectTypeSpecifications(sureNotTypes.raw(), false, false, typeSpecifications, keyOwner)
			|| !collectTypeSpecifications(alternativeTypes.raw(), true, true, typeSpecifications, keyOwner))) {
			return zv::Val();
		}

		/* the twin's usort(): shorter keys first, sure specifications before
		 * sure-not ones; PHP's sort is stable */
		std::stable_sort(typeSpecifications.begin(), typeSpecifications.end(), [](const TypeSpecification &a, const TypeSpecification &b) {
			if (ZSTR_LEN(a.exprString) != ZSTR_LEN(b.exprString)) return ZSTR_LEN(a.exprString) < ZSTR_LEN(b.exprString);
			return a.sure && !b.sure;
		});

		zv::Val scope = self_();
		zend_object *scopeObject = self;
		/* one unpublished working copy takes all in-place specifications of
		 * the batch; operations that go through other scope derivations
		 * publish it and a fresh copy opens on the next specification */
		bool scopeIsWorkingCopy = false;
		zv::Arr specifiedExpressions = zv::Arr::create((uint32_t) typeSpecifications.size());

		for (const TypeSpecification &specification : typeSpecifications) {
			zend_object *expr = Z_OBJ_P(specification.expr);
			zend_string *exprString = specification.exprString;

			bool isIssetExpr;
			if (UNEXPECTED(!isInstance(zv::Ref(specification.expr), PT_CLASS_ISSET_EXPR, isIssetExpr))) return zv::Val();
			if (isIssetExpr) {
				zv::Val inner = pt_type_call(expr, PT_LC("getexpr"), 0, NULL);
				if (UNEXPECTED(inner.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(inner.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "phpstan_turbo: IssetExpr::getExpr() did not answer with an object");
					return zv::Val();
				}
				zv::Val next;
				if (specification.sure) {
					zv::Args args{inner.raw(), pt_trinary_singleton(PT_TRI_MAYBE)};
					next = otherPrivate(scopeObject, PT_LC("setexpressioncertaintykeepingtype"), 2, args, [&](MutatingScope &other) {
						return other.setExpressionCertaintyKeepingType(Z_OBJ_P(inner.raw()), &args[1]);
					});
				} else {
					zval arg;
					ZVAL_COPY_VALUE(&arg, inner.raw());
					next = otherPrivate(scopeObject, PT_LC("unsetexpression"), 1, &arg, [&](MutatingScope &other) {
						return other.unsetExpression(Z_OBJ_P(inner.raw()));
					});
				}
				if (UNEXPECTED(next.isUndef())) return zv::Val();
				zend_object *nextObject = requireObject(next, "applySpecifiedTypes");
				if (UNEXPECTED(nextObject == NULL)) return zv::Val();
				scope = std::move(next);
				scopeObject = nextObject;
				scopeIsWorkingCopy = false;
				continue;
			}

			if (!specification.sure) {
				/* removing type from a certainly-undefined variable cannot
				 * make it defined; a sure specification still can */
				bool isVariable;
				if (UNEXPECTED(!isInstance(zv::Ref(specification.expr), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
				if (isVariable) {
					zv::Ref nameProp = nodeProp(expr, PT_LC("name"));
					if (UNEXPECTED(nameProp.raw() == NULL)) return zv::Val();
					zv::Ref name = nameProp.deref();
					if (name.isString()) {
						zv::Val has = pt_mutating_scope_has_variable_type(scopeObject, name.asString());
						if (UNEXPECTED(has.isUndef())) return zv::Val();
						zend_long value = pt_type_trinary_value(has.raw());
						if (UNEXPECTED(value < 0)) return zv::Val();
						if (value == PT_TRI_NO) continue;
					}
				}
			}

			/* only Yes-certainty holders hold the current type of the
			 * expression */
			zv::Val trackedType, trackedNativeType;
			bool hasTracked = false, hasTrackedNative = false;
			{
				HashTable *table = otherTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
				if (UNEXPECTED(table == NULL)) return zv::Val();
				zval *holder = zend_symtable_find(table, exprString);
				if (holder != NULL) {
					zend_long certainty = holderCertainty(zv::Ref(holder));
					if (UNEXPECTED(certainty < 0)) return zv::Val();
					if (certainty == PT_TRI_YES) {
						trackedType = holderType(zv::Ref(holder));
						if (UNEXPECTED(trackedType.isUndef())) return zv::Val();
						hasTracked = true;
					}
				}
			}
			{
				HashTable *table = otherTable(scopeObject, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
				if (UNEXPECTED(table == NULL)) return zv::Val();
				zval *holder = zend_symtable_find(table, exprString);
				if (holder != NULL) {
					zend_long certainty = holderCertainty(zv::Ref(holder));
					if (UNEXPECTED(certainty < 0)) return zv::Val();
					if (certainty == PT_TRI_YES) {
						trackedNativeType = holderType(zv::Ref(holder));
						if (UNEXPECTED(trackedNativeType.isUndef())) return zv::Val();
						hasTrackedNative = true;
					}
				}
			}
			bool skipSpecification = false;
			if (!hasTracked) {
				zval currentTypesArgs[2];
				ZVAL_OBJ(&currentTypesArgs[0], expr);
				ZVAL_OBJ(&currentTypesArgs[1], self);
				zv::Val currentTypes = otherPrivate(scopeObject, PT_LC("getcurrenttypesofspecifiedexpr"), 2, currentTypesArgs, [&](MutatingScope &other) {
					return other.getCurrentTypesOfSpecifiedExpr(expr, &currentTypesArgs[1]);
				});
				if (UNEXPECTED(currentTypes.isUndef())) return zv::Val();
				if (Z_TYPE_P(currentTypes.raw()) != IS_NULL) {
					if (UNEXPECTED(Z_TYPE_P(currentTypes.raw()) != IS_ARRAY)) {
						zend_throw_error(NULL, "phpstan_turbo: getCurrentTypesOfSpecifiedExpr() answered an unexpected shape");
						return zv::Val();
					}
					zval *phpDoc = zend_hash_index_find(Z_ARRVAL_P(currentTypes.raw()), 0);
					zval *native = zend_hash_index_find(Z_ARRVAL_P(currentTypes.raw()), 1);
					if (UNEXPECTED(phpDoc == NULL || native == NULL)) {
						zend_throw_error(NULL, "phpstan_turbo: getCurrentTypesOfSpecifiedExpr() answered an unexpected shape");
						return zv::Val();
					}
					bool complexUnion;
					if (UNEXPECTED(!otherIsComplexUnionType(scopeObject, phpDoc, complexUnion))) return zv::Val();
					if (complexUnion) continue;
					trackedType = zv::Val::copyOf(zv::Ref(phpDoc));
					hasTracked = true;
					if (!hasTrackedNative) {
						trackedNativeType = zv::Val::copyOf(zv::Ref(native));
						hasTrackedNative = true;
					}
				}
			} else {
				bool overwrite;
				if (UNEXPECTED(!shouldOverwrite(specifiedTypesObject, overwrite))) return zv::Val();
				if (!overwrite) {
					/* mirrors addTypeToExpression()/removeTypeFromExpression() */
					bool complexUnion;
					if (UNEXPECTED(!otherIsComplexUnionType(scopeObject, trackedType.raw(), complexUnion))) return zv::Val();
					if (complexUnion) {
						skipSpecification = true;
					}
				}
			}
			if (skipSpecification) continue;

			if (specification.terms != NULL) {
				/* an alternative-form entry: the union over its terms of
				 * `(sure ?? current) minus subtract`, evaluated here at the
				 * application point */
				zv::Val evaluated;
				bool isNull;
				if (UNEXPECTED(!evaluateAlternativeTerms(specification.terms, hasTracked ? trackedType.raw() : NULL, evaluated, isNull))) return zv::Val();
				if (isNull) continue;
				zval *nativeCurrent = hasTrackedNative ? trackedNativeType.raw() : (hasTracked ? trackedType.raw() : NULL);
				zv::Val evaluatedNative;
				bool nativeIsNull;
				if (UNEXPECTED(!evaluateAlternativeTerms(specification.terms, nativeCurrent, evaluatedNative, nativeIsNull))) return zv::Val();
				if (nativeIsNull) {
					evaluatedNative = zv::Val::copyOf(evaluated.ref());
				}
				zv::Val newType = hasTracked ? intersectTypes(evaluated.raw(), trackedType.raw()) : zv::Val::copyOf(evaluated.ref());
				if (UNEXPECTED(newType.isUndef())) return zv::Val();
				zv::Val newNativeType = hasTrackedNative ? intersectTypes(evaluatedNative.raw(), trackedNativeType.raw()) : std::move(evaluatedNative);
				if (UNEXPECTED(newNativeType.isUndef())) return zv::Val();
				if (UNEXPECTED(!specifyInBatch(expr, newType.raw(), newNativeType.raw(), scope, scopeObject, scopeIsWorkingCopy, hasTracked ? trackedType.raw() : NULL, hasTrackedNative ? trackedNativeType.raw() : NULL))) return zv::Val();
				if (UNEXPECTED(!recordSpecifiedExpression(specifiedExpressions, scopeObject, exprString, expr, newType.raw()))) return zv::Val();
				continue;
			}

			zval *type = specification.type;
			if (specification.sure) {
				bool overwrite;
				if (UNEXPECTED(!shouldOverwrite(specifiedTypesObject, overwrite))) return zv::Val();
				if (overwrite) {
					zval exprZv;
					ZVAL_OBJ(&exprZv, expr);
					zv::Val assigned = otherOverwriteExpression(scope, &exprZv, type, type);
					if (UNEXPECTED(assigned.isUndef())) return zv::Val();
					zend_object *assignedObject = requireObject(assigned, "applySpecifiedTypes");
					if (UNEXPECTED(assignedObject == NULL)) return zv::Val();
					scope = std::move(assigned);
					scopeObject = assignedObject;
					scopeIsWorkingCopy = false;
				} else {
					zv::Val newType = hasTracked ? intersectTypes(type, trackedType.raw()) : zv::Val::copyOf(zv::Ref(type));
					if (UNEXPECTED(newType.isUndef())) return zv::Val();
					zv::Val newNativeType = hasTrackedNative ? intersectTypes(type, trackedNativeType.raw()) : zv::Val::copyOf(zv::Ref(type));
					if (UNEXPECTED(newNativeType.isUndef())) return zv::Val();
					if (UNEXPECTED(!specifyInBatch(expr, newType.raw(), newNativeType.raw(), scope, scopeObject, scopeIsWorkingCopy, hasTracked ? trackedType.raw() : NULL, hasTrackedNative ? trackedNativeType.raw() : NULL))) return zv::Val();
				}
			} else {
				bool isNever;
				if (UNEXPECTED(!pt_type_instanceof_ce(type, pt_ce_never_type, isNever))) return zv::Val();
				if (!isNever && hasTracked) {
					if (UNEXPECTED(!pt_type_instanceof_ce(trackedType.raw(), pt_ce_never_type, isNever))) return zv::Val();
				}
				if (isNever) continue;
				if (!hasTracked) {
					/* the expression is not tracked - there is nothing to
					 * subtract from */
					continue;
				}
				zv::Val newType = pt_type_combinator_remove(trackedType.raw(), type);
				if (UNEXPECTED(newType.isUndef())) return zv::Val();
				zv::Val newNativeType = hasTrackedNative ? pt_type_combinator_remove(trackedNativeType.raw(), type) : zv::Val::copyOf(newType.ref());
				if (UNEXPECTED(newNativeType.isUndef())) return zv::Val();
				if (UNEXPECTED(!specifyInBatch(expr, newType.raw(), newNativeType.raw(), scope, scopeObject, scopeIsWorkingCopy, hasTracked ? trackedType.raw() : NULL, hasTrackedNative ? trackedNativeType.raw() : NULL))) return zv::Val();
			}

			if (UNEXPECTED(!recordSpecifiedExpression(specifiedExpressions, scopeObject, exprString, expr, type))) return zv::Val();
		}

		/* narrowing an offset narrows the array and the key it is read
		 * through in place - conditional expressions on them hold for their
		 * new types too, but only the specified expressions count as changed
		 * by the batch */
		zv::Arr matchedExpressions = zv::Arr::copyOfTable(specifiedExpressions.table());
		{
			HashTable *narrowedTypes = otherTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
			if (UNEXPECTED(narrowedTypes == NULL)) return zv::Val();
			if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
			HashTable *beforeTypes = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw());
			for (auto specifiedEntry : zv::TableRef(specifiedExpressions.table())) {
				zv::Ref specifiedHolder = specifiedEntry.value().deref();
				zv::Val fetch = zv::Val::copyOf(zv::Ref(OBJ_PROP_NUM(specifiedHolder.asObject(), PT_ETH_PROP_EXPR)));
				while (true) {
					bool isFetch;
					if (UNEXPECTED(!isInstance(fetch.ref(), PT_CLASS_ARRAY_DIM_FETCH, isFetch))) return zv::Val();
					if (!isFetch) break;
					zv::Ref fetchVar = nodeProp(fetch.ref().asObject(), PT_LC("var"));
					zv::Ref fetchDim = nodeProp(fetch.ref().asObject(), PT_LC("dim"));
					if (UNEXPECTED(fetchVar.raw() == NULL || fetchDim.raw() == NULL)) return zv::Val();
					zv::Val parts[2] = {zv::Val::copyOf(fetchVar.deref()), zv::Val::copyOf(fetchDim.deref())};
					for (zv::Val &part : parts) {
						if (!part.ref().isObject()) continue;
						bool isScalar;
						if (UNEXPECTED(!isInstance(part.ref(), PT_CLASS_SCALAR, isScalar))) return zv::Val();
						if (isScalar) continue;
						zv::Val partKey = getNodeKey(part.ref().asObject());
						if (UNEXPECTED(partKey.isUndef())) return zv::Val();
						if (UNEXPECTED(Z_TYPE_P(partKey.raw()) != IS_STRING)) {
							pt_throw_should_not_happen();
							return zv::Val();
						}
						zend_string *partString = Z_STR_P(partKey.raw());
						if (zend_symtable_exists(matchedExpressions.table(), partString)) continue;
						zval *narrowed = zend_symtable_find(narrowedTypes, partString);
						if (narrowed == NULL) continue;
						ZVAL_DEREF(narrowed);
						zval *tracked = zend_symtable_find(beforeTypes, partString);
						if (tracked != NULL) {
							bool same;
							if (UNEXPECTED(!holderEquals(zv::Ref(tracked).deref(), zv::Ref(narrowed), same))) return zv::Val();
							if (same) continue;
						}
						matchedExpressions.set(partString, zv::Val::copyOf(zv::Ref(narrowed)));
					}
					fetch = zv::Val::copyOf(fetchVar.deref());
				}
			}
		}

		{
			zval matchedExpressionsZv;
			ZVAL_COPY_VALUE(&matchedExpressionsZv, matchedExpressions.raw());
			zv::Val processed = otherPrivate(scopeObject, PT_LC("processconditionalexpressionsafterspecifying"), 1, &matchedExpressionsZv, [&](MutatingScope &other) {
				return other.processConditionalExpressionsAfterSpecifying(matchedExpressions.table());
			});
			if (UNEXPECTED(processed.isUndef())) return zv::Val();
			zend_object *processedObject = requireObject(processed, "applySpecifiedTypes");
			if (UNEXPECTED(processedObject == NULL)) return zv::Val();
			scope = std::move(processed);
			scopeObject = processedObject;
		}

		zv::Val newHolders = pt_specified_types_get_new_conditional_expression_holders(specifiedTypesObject);
		if (UNEXPECTED(newHolders.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(newHolders.raw()) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: getNewConditionalExpressionHolders() did not answer with an array");
			return zv::Val();
		}
		zv::Arr newConditionalExpressionHolders = zv::Arr::copyOfTable(Z_ARRVAL_P(newHolders.raw()));
		zv::Val recipes = pt_specified_types_get_conditional_expression_holder_recipes(specifiedTypesObject);
		if (UNEXPECTED(recipes.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(recipes.raw()) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: getConditionalExpressionHolderRecipes() did not answer with an array");
			return zv::Val();
		}
		for (auto recipeEntry : zv::ArrRef(recipes.raw())) {
			zv::Ref recipe = recipeEntry.value().deref();
			if (UNEXPECTED(!recipe.isObject())) {
				zend_throw_error(NULL, "Call to a member function evaluate() on %s", zend_zval_value_name(recipe.raw()));
				return zv::Val();
			}
			/* the recipes' state-dependent math runs here, against this
			 * scope's pre-application state */
			zv::Val evaluated = pt_conditional_expression_holder_recipe_evaluate(recipe.asObject(), thisZval());
			if (UNEXPECTED(evaluated.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(evaluated.raw()) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: a ConditionalExpressionHolderRecipe did not answer with an array");
				return zv::Val();
			}
			for (auto entry : zv::ArrRef(evaluated.raw())) {
				zv::Ref recipeHolders = entry.value().deref();
				if (UNEXPECTED(!recipeHolders.isArray())) {
					zend_throw_error(NULL, "phpstan_turbo: a recipe entry is not an array");
					return zv::Val();
				}
				newConditionalExpressionHolders.separate();
				zend_string *key = entry.stringKeyOrNull();
				zend_ulong index = entry.indexKey();
				zval *inner = pt_ht_find(newConditionalExpressionHolders.table(), key, index);
				if (inner == NULL) {
					zval fresh;
					array_init(&fresh);
					pt_ht_add_new(newConditionalExpressionHolders.table(), key, index, &fresh);
					inner = pt_ht_find(newConditionalExpressionHolders.table(), key, index);
				} else {
					ZVAL_DEREF(inner);
					if (UNEXPECTED(Z_TYPE_P(inner) != IS_ARRAY)) {
						zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
						return zv::Val();
					}
					SEPARATE_ARRAY(inner);
				}
				for (auto holderEntry : zv::TableRef(recipeHolders.asArrayTable())) {
					zval copy;
					ZVAL_COPY(&copy, holderEntry.value().deref().raw());
					pt_ht_update(Z_ARRVAL_P(inner), holderEntry.stringKeyOrNull(), holderEntry.indexKey(), &copy);
				}
			}
		}

		CreateArgs a;
		if (UNEXPECTED(!fillCreateArgsFromOther(a, scopeObject))) return zv::Val();
		HashTable *scopeConditionalExpressions = otherTable(scopeObject, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		if (UNEXPECTED(scopeConditionalExpressions == NULL)) return zv::Val();
		PT_MS_ARG_CREATE(a, CreateArgs::CONDITIONAL_EXPRESSIONS, mergeConditionalExpressions(newConditionalExpressionHolders.table(), scopeConditionalExpressions));
		zv::Val result = otherScopeFactoryCreate(scopeObject, a);
		if (UNEXPECTED(result.isUndef())) return zv::Val();

		/* the expressions whose tracked type the batch changed */
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		HashTable *before = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw());
		zv::Arr changedExpressions = zv::Arr::create(0);
		for (auto entry : zv::TableRef(specifiedExpressions.table())) {
			zend_string *skey = entry.stringKeyOrNull();
			zv::Str exprString = zv::Str::adopt(skey != NULL ? zend_string_copy(skey) : zend_long_to_str((zend_long) entry.indexKey()));
			zv::Ref holder = entry.value().deref();
			zval *tracked = zend_symtable_find(before, exprString.get());
			if (tracked != NULL) {
				zend_long certainty = holderCertainty(zv::Ref(tracked));
				if (UNEXPECTED(certainty < 0)) return zv::Val();
				if (certainty == PT_TRI_YES) {
					zv::Val trackedType = holderType(zv::Ref(tracked));
					if (UNEXPECTED(trackedType.isUndef())) return zv::Val();
					zv::Val newType = holderType(holder);
					if (UNEXPECTED(newType.isUndef())) return zv::Val();
					if (UNEXPECTED(Z_TYPE_P(trackedType.raw()) != IS_OBJECT)) {
						zend_throw_error(NULL, "Call to a member function equals() on %s", zend_zval_value_name(trackedType.raw()));
						return zv::Val();
					}
					bool same;
					if (UNEXPECTED(!typeEquals(trackedType.raw(), newType.raw(), same))) return zv::Val();
					if (same) continue;
				}
			}
			changedExpressions.set(exprString.get(), zv::Val::copyOf(holder));
		}
		/* the consequences of the conditional expressions the batch matched
		 * change tracked types too */
		{
			if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return zv::Val();
			HashTable *conditionalExpressions = Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw());
			zend_object *resultObject = requireObject(result, "applySpecifiedTypes");
			if (UNEXPECTED(resultObject == NULL)) return zv::Val();
			HashTable *after = otherTable(resultObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
			if (UNEXPECTED(after == NULL)) return zv::Val();
			for (auto entry : zv::TableRef(conditionalExpressions)) {
				zend_string *skey = entry.stringKeyOrNull();
				zv::Str exprString = zv::Str::adopt(skey != NULL ? zend_string_copy(skey) : zend_long_to_str((zend_long) entry.indexKey()));
				if (zend_symtable_exists(changedExpressions.table(), exprString.get())) continue;
				zval *holder = zend_symtable_find(after, exprString.get());
				if (holder == NULL) continue;
				ZVAL_DEREF(holder);
				zval *tracked = zend_symtable_find(before, exprString.get());
				if (tracked != NULL) {
					bool same;
					if (UNEXPECTED(!holderEquals(zv::Ref(tracked).deref(), zv::Ref(holder), same))) return zv::Val();
					if (same) continue;
				}
				changedExpressions.set(exprString.get(), zv::Val::copyOf(zv::Ref(holder)));
			}
		}

		zv::Arr pair = zv::Arr::create(2);
		pair.push(std::move(result));
		pair.push(zv::Val(std::move(changedExpressions)));
		return zv::Val(std::move(pair));
	}

	/* the create() argument list every narrowing-application site builds
	 * out of another scope: its properties as the twin spells them, its dispatched
	 * isDeclareStrictTypes() / getFunction() / getNamespace() */
	static bool fillCreateArgsFromOther(CreateArgs &a, zend_object *scopeObject)
	{
		struct
		{
			uint32_t arg;
			uint32_t slot;
			const char *name;
			size_t len;
		} properties[] = {
			{ CreateArgs::CONTEXT, PT_MS_PROP_CONTEXT, PT_LC("context") },
			{ CreateArgs::EXPRESSION_TYPES, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes") },
			{ CreateArgs::NATIVE_EXPRESSION_TYPES, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes") },
			{ CreateArgs::CONDITIONAL_EXPRESSIONS, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions") },
			{ CreateArgs::IN_CLOSURE_BIND_SCOPE_CLASSES, PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES, PT_LC("inClosureBindScopeClasses") },
			{ CreateArgs::ANONYMOUS_FUNCTION_REFLECTION, PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION, PT_LC("anonymousFunctionReflection") },
			{ CreateArgs::IN_FIRST_LEVEL_STATEMENT, PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, PT_LC("inFirstLevelStatement") },
			{ CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS, PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, PT_LC("currentlyAssignedExpressions") },
			{ CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, PT_LC("currentlyAllowedUndefinedExpressions") },
			{ CreateArgs::IN_FUNCTION_CALLS_STACK, PT_MS_PROP_IN_FUNCTION_CALLS_STACK, PT_LC("inFunctionCallsStack") },
			{ CreateArgs::AFTER_EXTRACT_CALL, PT_MS_PROP_AFTER_EXTRACT_CALL, PT_LC("afterExtractCall") },
			{ CreateArgs::PARENT_SCOPE, PT_MS_PROP_PARENT_SCOPE, PT_LC("parentScope") },
			{ CreateArgs::NATIVE_TYPES_PROMOTED, PT_MS_PROP_NATIVE_TYPES_PROMOTED, PT_LC("nativeTypesPromoted") },
			{ CreateArgs::TEMPLATE_ARGUMENT_FRAME, PT_MS_PROP_TEMPLATE_ARGUMENT_FRAME, PT_LC("templateArgumentFrame") },
			{ CreateArgs::TEMPLATE_ARGUMENT_CONSTRAINTS, PT_MS_PROP_TEMPLATE_ARGUMENT_CONSTRAINTS, PT_LC("templateArgumentConstraints") },
		};
		for (auto &property : properties) {
			zval *value = otherProp(scopeObject, property.slot, property.name, property.len);
			if (UNEXPECTED(value == NULL)) return false;
			ZVAL_DEREF(value);
			if (UNEXPECTED(Z_TYPE_P(value) == IS_UNDEF)) {
				zend_throw_error(NULL, "Typed property %s::$%s must not be accessed before initialization", ZSTR_VAL(scopeObject->ce->name), property.name);
				return false;
			}
			a.set(property.arg, zv::Ref(value));
		}
		bool declareStrictTypes;
		if (UNEXPECTED(!pt_mutating_scope_is_declare_strict_types(scopeObject, declareStrictTypes))) return false;
		a.setBool(CreateArgs::DECLARE_STRICT_TYPES, declareStrictTypes);
		zv::Val function = pt_mutating_scope_get_function(scopeObject);
		if (UNEXPECTED(function.isUndef())) return false;
		a.setOwned(CreateArgs::FUNCTION, std::move(function));
		zv::Val namespace_ = pt_mutating_scope_get_namespace(scopeObject);
		if (UNEXPECTED(namespace_.isUndef())) return false;
		a.setOwned(CreateArgs::NAMESPACE_, std::move(namespace_));
		return true;
	}

	/* $a->equalTypes($b): the native holders' body when both are native, the
	 * method of anything else; false = pending exception */
	[[nodiscard]] static bool holderEqualTypes(zv::Ref a, zv::Ref b, bool &out)
	{
		a = a.deref();
		b = b.deref();
		if (UNEXPECTED(!a.isObject())) {
			zend_throw_error(NULL, "Call to a member function equalTypes() on %s", zend_zval_value_name(a.raw()));
			return false;
		}
		if (EXPECTED(a.asObject()->ce == pt_ce_expr_type_holder && b.isObject() && b.asObject()->ce == pt_ce_expr_type_holder)) {
			return pt_holder_equal_types(a.raw(), b.raw(), &out);
		}
		zv::Val result = pt_type_call(a.asObject(), PT_LC("equaltypes"), 1, b.raw());
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	/* $table[$exprKey][$key] = $holder, vivifying the inner array like PHP */
	static bool appendConditionalHolder(zv::Arr &result, zend_string *exprKey, zend_ulong exprIdx, zend_string *key, zend_ulong keyIdx, zv::Ref holder)
	{
		result.separate();
		zval *inner = pt_ht_find(result.table(), exprKey, exprIdx);
		if (inner == NULL) {
			zval fresh;
			array_init(&fresh);
			pt_ht_add_new(result.table(), exprKey, exprIdx, &fresh);
			inner = pt_ht_find(result.table(), exprKey, exprIdx);
		} else {
			ZVAL_DEREF(inner);
			if (UNEXPECTED(Z_TYPE_P(inner) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
				return false;
			}
			SEPARATE_ARRAY(inner);
		}
		zval copy;
		ZVAL_COPY(&copy, holder.deref().raw());
		pt_ht_update(Z_ARRVAL_P(inner), key, keyIdx, &copy);
		return true;
	}

	/* isset($table[$exprKey][$key]) */
	static bool conditionalHolderIsSet(zv::Arr &table, zend_string *exprKey, zend_ulong exprIdx, zend_string *key, zend_ulong keyIdx)
	{
		zval *inner = pt_ht_find(table.table(), exprKey, exprIdx);
		if (inner == NULL) return false;
		ZVAL_DEREF(inner);
		if (Z_TYPE_P(inner) != IS_ARRAY) return false;
		zval *found = pt_ht_find(Z_ARRVAL_P(inner), key, keyIdx);
		return found != NULL && Z_TYPE_P(found) != IS_NULL;
	}

	/*
	 * private (twin 4283) — matches the registered conditional expressions
	 * against the just-specified holders and applies the consequences.
	 * Mutates and returns $this.
	 */
	zv::Val processConditionalExpressionsAfterSpecifying(HashTable *specifiedExpressions)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions")
			|| !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) {
			return zv::Val();
		}
		zv::Val matched = pt_scope_ops_match_conditional_expressions(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()), specifiedExpressions);
		if (UNEXPECTED(matched.isUndef())) return zv::Val();
		zval *conditions = zend_hash_index_find(Z_ARRVAL_P(matched.raw()), 0);
		if (UNEXPECTED(conditions == NULL || Z_TYPE_P(conditions) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: ScopeOps::matchConditionalExpressions() answered an unexpected shape");
			return zv::Val();
		}
		zv::Arr matchedConditions = zv::Arr::copyOfTable(Z_ARRVAL_P(conditions));
		for (auto entry : zv::TableRef(matchedConditions.table())) {
			zend_string *skey = entry.stringKeyOrNull();
			zv::Str conditionalExprString = zv::Str::adopt(skey != NULL ? zend_string_copy(skey) : zend_long_to_str((zend_long) entry.indexKey()));
			zv::Ref expressions = entry.value().deref();
			if (UNEXPECTED(!expressions.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: a matched conditional expressions entry is not an array");
				return zv::Val();
			}
			HashTable *holders = expressions.asArrayTable();

			/* TrinaryLogic::lazyExtremeIdentity(): the operands' value when
			 * they all agree, Maybe when any differs */
			zend_long certainty = 0;
			bool first = true, differs = false;
			for (auto holderEntry : zv::TableRef(holders)) {
				zv::Val typeHolder = conditionalTypeHolder(holderEntry.value());
				if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				zend_long value = holderCertainty(typeHolder.ref());
				if (UNEXPECTED(value < 0)) return zv::Val();
				if (first) {
					certainty = value;
					first = false;
					continue;
				}
				if (certainty != value) {
					differs = true;
					break;
				}
			}
			if (UNEXPECTED(first)) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			if (differs) {
				certainty = PT_TRI_MAYBE;
			}

			if (certainty == PT_TRI_NO) {
				if (UNEXPECTED(!writeScopeTable(self, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), conditionalExprString.get(), NULL))) {
					return zv::Val();
				}
				continue;
			}

			zval *existing = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), conditionalExprString.get());

			/* already never (an unreachable branch): no consequent narrows it
			 * further, so skip intersecting them - see the twin */
			if (existing != NULL) {
				zv::Val existingType = holderType(zv::Ref(existing));
				if (UNEXPECTED(existingType.isUndef())) return zv::Val();
				if (existingType.ref().instanceOf(pt_ce_never_type)) {
					zv::Val existingExpr = holderExpr(zv::Ref(existing));
					if (UNEXPECTED(existingExpr.isUndef())) return zv::Val();
					zend_long existingCertainty = holderCertainty(zv::Ref(existing));
					if (UNEXPECTED(existingCertainty < 0)) return zv::Val();
					/* TrinaryLogic::maxMin() */
					zend_long maxMin = ((existingCertainty | certainty) == PT_TRI_YES) ? PT_TRI_YES : (existingCertainty & certainty);
					zval holder;
					pt_holder_narrow(zv::Ref(existing).deref().raw(), existingExpr.raw(), existingType.raw(), maxMin, &holder);
					zv::Val holderValue = zv::Val::adopt(holder);
					if (UNEXPECTED(!writeScopeTable(self, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), conditionalExprString.get(), holderValue.raw()))) {
						return zv::Val();
					}
					continue;
				}
			}

			zv::Val type;
			for (auto holderEntry : zv::TableRef(holders)) {
				zv::Val typeHolder = conditionalTypeHolder(holderEntry.value());
				if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				zv::Val holderTypeValue = holderType(typeHolder.ref());
				if (UNEXPECTED(holderTypeValue.isUndef())) return zv::Val();
				if (type.isUndef()) {
					type = std::move(holderTypeValue);
					continue;
				}
				zv::Val intersected = intersectTypes(type.raw(), holderTypeValue.raw());
				if (UNEXPECTED(intersected.isUndef())) return zv::Val();
				type = std::move(intersected);
			}
			if (existing == NULL) {
				zv::Val typeHolder = conditionalTypeHolder((*zv::TableRef(holders).begin()).value());
				if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				zv::Val firstType = holderType(typeHolder.ref());
				if (UNEXPECTED(firstType.isUndef())) return zv::Val();
				if (Z_OBJ_P(firstType.raw()) != Z_OBJ_P(type.raw())) {
					zv::Val firstExpr = holderExpr(typeHolder.ref());
					if (UNEXPECTED(firstExpr.isUndef())) return zv::Val();
					zend_long firstCertainty = holderCertainty(typeHolder.ref());
					if (UNEXPECTED(firstCertainty < 0)) return zv::Val();
					zval intersectedHolder;
					pt_holder_create(&intersectedHolder, firstExpr.raw(), type.raw(), firstCertainty);
					typeHolder = zv::Val::adopt(intersectedHolder);
				} else {
					typeHolder = holderWithValueId(typeHolder.ref(), 0);
					if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				}
				if (UNEXPECTED(!writeScopeTable(self, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), conditionalExprString.get(), typeHolder.raw()))) {
					return zv::Val();
				}
				continue;
			}
			zv::Val existingExpr = holderExpr(zv::Ref(existing));
			zv::Val existingType = holderType(zv::Ref(existing));
			if (UNEXPECTED(existingExpr.isUndef() || existingType.isUndef())) return zv::Val();
			zend_long existingCertainty = holderCertainty(zv::Ref(existing));
			if (UNEXPECTED(existingCertainty < 0)) return zv::Val();
			zv::Val intersected = intersectKeepingNarrower(existingType.raw(), type.raw());
			if (UNEXPECTED(intersected.isUndef())) return zv::Val();
			/* TrinaryLogic::maxMin() */
			zend_long maxMin = ((existingCertainty | certainty) == PT_TRI_YES) ? PT_TRI_YES : (existingCertainty & certainty);
			zval holder;
			pt_holder_narrow(zv::Ref(existing).deref().raw(), existingExpr.raw(), intersected.raw(), maxMin, &holder);
			zv::Val holderValue = zv::Val::adopt(holder);
			if (UNEXPECTED(!writeScopeTable(self, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), conditionalExprString.get(), holderValue.raw()))) {
				return zv::Val();
			}
		}

		return self_();
	}

	/* (twin 4316) */
	zv::Val getConditionalExpressions()
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return zv::Val();
		return copyOfSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS);
	}

	/* ScopeOps::scopeWith($this, ...) with the twin's full argument list */
	zv::Val scopeWithTables(HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions, HashTable *currentlyAssignedExpressions, HashTable *currentlyAllowedUndefinedExpressions, HashTable *inFunctionCallsStack, bool inFirstLevelStatement, bool afterExtractCall)
	{
		return pt_scope_ops_scope_with(thisZval(), expressionTypes, nativeExpressionTypes, conditionalExpressions, currentlyAssignedExpressions, currentlyAllowedUndefinedExpressions, inFunctionCallsStack, inFirstLevelStatement, afterExtractCall);
	}

	/* (twin 4324) */
	zv::Val addConditionalExpressions(zend_string *exprString, HashTable *conditionalExpressionHolders)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions")
			|| !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions")
			|| !requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) {
			return zv::Val();
		}
		zv::Arr conditionalExpressions = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()));
		zval *entry = zend_symtable_find(conditionalExpressions.table(), exprString);
		if (entry != NULL) {
			ZVAL_DEREF(entry);
		}
		/* Merge rather than overwrite: holder keys disambiguate identical
		 * entries so the earlier bindings survive */
		zv::Arr existing = (entry != NULL && Z_TYPE_P(entry) == IS_ARRAY)
			? zv::Arr::copyOfTable(Z_ARRVAL_P(entry))
			: zv::Arr::create(zend_hash_num_elements(conditionalExpressionHolders));
		for (auto holderEntry : zv::TableRef(conditionalExpressionHolders)) {
			zend_string *key = conditionalHolderKey(holderEntry.value());
			if (UNEXPECTED(key == NULL)) return zv::Val();
			zv::Str keyString = zv::Str::adopt(key);
			existing.separate();
			zval copy;
			ZVAL_COPY(&copy, holderEntry.value().deref().raw());
			zend_hash_update(existing.table(), keyString.get(), &copy);
		}
		conditionalExpressions.set(exprString, zv::Val(std::move(existing)));

		return scopeWithTables(
			Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()),
			conditionalExpressions.table(),
			Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw()),
			slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT),
			slotBool(PT_MS_PROP_AFTER_EXTRACT_CALL));
	}

	/* (twin 4354) */
	zv::Val exitFirstLevelStatements()
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, "inFirstLevelStatement"))) return zv::Val();
		if (!slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT)) return self_();
		zv::Ref memo = slot(PT_MS_PROP_SCOPE_OUT_OF_FIRST_LEVEL_STATEMENT);
		if (!memo.isUndef() && Z_TYPE_P(memo.raw()) != IS_NULL) return zv::Val::copyOf(memo);
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions")
			|| !requireSlot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK, "inFunctionCallsStack"))) {
			return zv::Val();
		}
		zv::Val scope = scopeWithTables(
			Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw()),
			Z_ARRVAL_P(slot(PT_MS_PROP_IN_FUNCTION_CALLS_STACK).raw()),
			false,
			slotBool(PT_MS_PROP_AFTER_EXTRACT_CALL));
		if (UNEXPECTED(scope.isUndef())) return zv::Val();
		if (UNEXPECTED(!assignResolvedTypes(scope))) return zv::Val();
		writeSlot(PT_MS_PROP_SCOPE_OUT_OF_FIRST_LEVEL_STATEMENT, zv::Val::copyOf(scope.ref()));
		return scope;
	}

	/* (twin 4388) */
	zv::Val mergeWith(zval *otherScope, bool preserveVacuousConditionals, bool joinsIterations, zval *branchedFrom)
	{
		zv::Val merged = mergeWithVariableState(otherScope, preserveVacuousConditionals, joinsIterations, branchedFrom);
		if (UNEXPECTED(merged.isUndef())) return zv::Val();
		zend_object *mergedObject = requireObject(merged, "addTemplateArgumentConstraints");
		if (UNEXPECTED(mergedObject == NULL)) return zv::Val();
		zv::Val constraints;
		if (otherScope != NULL && Z_TYPE_P(otherScope) == IS_OBJECT) {
			constraints = pt_mutating_scope_get_template_argument_constraints(Z_OBJ_P(otherScope));
			if (UNEXPECTED(constraints.isUndef())) return zv::Val();
		} else {
			constraints = zv::Val::null();
		}
		zv::Val result = pt_mutating_scope_add_template_argument_constraints(mergedObject, constraints.raw());
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		if (otherScope == NULL || Z_TYPE_P(otherScope) != IS_OBJECT) return result;
		zend_object *resultObject = requireObject(result, "collectAbsorbedClosures");
		if (UNEXPECTED(resultObject == NULL)) return zv::Val();
		zv::Val resultConstraints = pt_mutating_scope_get_template_argument_constraints(resultObject);
		if (UNEXPECTED(resultConstraints.isUndef())) return zv::Val();
		if (resultConstraints.isNull()) return result;
		zv::Val frame = pt_mutating_scope_get_current_template_argument_frame(resultObject);
		if (UNEXPECTED(frame.isUndef())) return zv::Val();
		if (frame.isNull()) return result;
		bool observingClosures;
		if (UNEXPECTED(!pt_template_argument_frame_is_observing_closures(frame.raw(), observingClosures))) return zv::Val();
		if (!observingClosures) return result;

		zv::Val absorbed = collectAbsorbedClosures(resultObject, self, Z_OBJ_P(otherScope));
		if (UNEXPECTED(absorbed.isUndef())) return zv::Val();
		return pt_mutating_scope_add_template_argument_constraints(resultObject, absorbed.raw());
	}

	/* private (twin collectAbsorbedClosures(), called on the merged scope):
	 * the closures a variable held on one side of the merge and the merged
	 * variable lost - PHP null when there are none */
	static zv::Val collectAbsorbedClosures(zend_object *merged, zend_object *ours, zend_object *theirs)
	{
		zval *mergedTypes = otherProp(merged, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(mergedTypes == NULL)) return zv::Val();
		HashTable *ourTable = otherTable(ours, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(ourTable == NULL)) return zv::Val();
		HashTable *theirTable = otherTable(theirs, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(theirTable == NULL)) return zv::Val();
		zv::Val mergedHold = zv::Val::copyOf(zv::Ref(mergedTypes).deref());
		if (UNEXPECTED(!mergedHold.ref().isArray())) return zv::Val::null();
		zv::Val constraints = zv::Val::null();
		for (auto entry : zv::ArrRef(mergedHold.raw())) {
			zval *holder = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(holder) != IS_OBJECT)) continue;
			zval *holderType = OBJ_PROP_NUM(Z_OBJ_P(holder), PT_ETH_PROP_TYPE);
			zend_string *key = entry.stringKeyOrNull();
			HashTable *sides[2] = {ourTable, theirTable};
			for (HashTable *side : sides) {
				zval *sideHolder = key != NULL ? zend_hash_find(side, key) : zend_hash_index_find(side, entry.indexKey());
				if (sideHolder == NULL) continue;
				ZVAL_DEREF(sideHolder);
				if (Z_TYPE_P(sideHolder) != IS_OBJECT || Z_OBJ_P(sideHolder) == Z_OBJ_P(holder)) continue;
				zval *sideType = OBJ_PROP_NUM(Z_OBJ_P(sideHolder), PT_ETH_PROP_TYPE);
				if (Z_TYPE_P(sideType) == IS_OBJECT && Z_TYPE_P(holderType) == IS_OBJECT && Z_OBJ_P(sideType) == Z_OBJ_P(holderType)) continue;
				zv::Val absorbed = pt_closure_signature_inference_collect_absorbed(sideType, holderType);
				if (UNEXPECTED(absorbed.isUndef())) return zv::Val();
				bool isEmpty;
				if (UNEXPECTED(!pt_template_argument_constraints_is_empty(absorbed.raw(), isEmpty))) return zv::Val();
				if (isEmpty) continue;
				if (constraints.isNull()) {
					constraints = std::move(absorbed);
					continue;
				}
				constraints = pt_template_argument_constraints_merge(constraints.raw(), absorbed.raw());
				if (UNEXPECTED(constraints.isUndef())) return zv::Val();
			}
		}
		return constraints;
	}

	/* private (twin 4393) */
	/* private (twin completeOffsetWriteBases()): a side of a merge that did
	 * not write the offset an OffsetWriteBaseExpr is about holds that offset
	 * in its current container; adds the keys of the completed ones to
	 * completedKeys, -1 = pending exception */
	[[nodiscard]] int completeOffsetWriteBases(HashTable *differingKeys, zv::Arr &ourTypes, zv::Arr &theirTypes, zv::Arr &ourNativeTypes, zv::Arr &theirNativeTypes, zv::Arr &completedKeys)
	{
		for (auto entry : zv::TableRef(differingKeys)) {
			zend_string *exprString = entry.stringKeyOrNull();
			if (exprString == NULL || !zend_string_starts_with_literal(exprString, "__phpstanOffsetWriteBase(")) continue;
			zval *ours = zend_symtable_find(ourTypes.table(), exprString);
			zval *theirs = zend_symtable_find(theirTypes.table(), exprString);
			int done;
			if (ours != NULL) {
				if (theirs != NULL) continue;
				done = completeOffsetWriteBase(exprString, ours, theirTypes, theirNativeTypes);
			} else if (theirs != NULL) {
				done = completeOffsetWriteBase(exprString, theirs, ourTypes, ourNativeTypes);
			} else {
				continue;
			}
			if (UNEXPECTED(done < 0)) return -1;
			if (done == 1) completedKeys.set(exprString, zv::Val::boolean(true));
		}
		return 0;
	}

	/* private (twin completeOffsetWriteBase()); -1 = pending exception */
	[[nodiscard]] int completeOffsetWriteBase(zend_string *exprString, zval *holder, zv::Arr &types, zv::Arr &nativeTypes)
	{
		zv::Val writeBaseExpr = holderExpr(zv::Ref(holder));
		if (UNEXPECTED(writeBaseExpr.isUndef())) return -1;
		zend_class_entry *writeBaseCe = pt_class_loaded(PT_CLASS_OFFSET_WRITE_BASE_EXPR);
		if (writeBaseCe == NULL) return EG(exception) != NULL ? -1 : 0;
		if (!writeBaseExpr.ref().isObject() || !instanceof_function(writeBaseExpr.ref().asObject()->ce, writeBaseCe)) return 0;

		zv::Ref dimFetch = nodeProp(writeBaseExpr.ref().asObject(), PT_LC("dimFetch"));
		if (UNEXPECTED(dimFetch.raw() == NULL)) return -1;
		if (UNEXPECTED(!dimFetch.deref().isObject())) {
			pt_throw_should_not_happen();
			return -1;
		}
		zv::Ref container = nodeProp(dimFetch.deref().asObject(), PT_LC("var"));
		if (UNEXPECTED(container.raw() == NULL)) return -1;
		zv::Val containerKey = thisGetNodeKey(container.deref().raw());
		if (UNEXPECTED(containerKey.isUndef())) return -1;
		if (UNEXPECTED(!containerKey.ref().isString())) {
			pt_throw_should_not_happen();
			return -1;
		}
		zval *containerHolder = zend_symtable_find(types.table(), containerKey.ref().asString());
		zval *containerNativeHolder = zend_symtable_find(nativeTypes.table(), containerKey.ref().asString());
		if (containerHolder == NULL || containerNativeHolder == NULL) return 0;
		zend_long certainty = holderCertainty(zv::Ref(containerHolder));
		if (UNEXPECTED(certainty < 0)) return -1;
		if (certainty != PT_TRI_YES) return 0;
		zend_long nativeCertainty = holderCertainty(zv::Ref(containerNativeHolder));
		if (UNEXPECTED(nativeCertainty < 0)) return -1;
		if (nativeCertainty != PT_TRI_YES) return 0;

		zv::Val type = holderType(zv::Ref(containerHolder));
		if (UNEXPECTED(type.isUndef())) return -1;
		zv::Val nativeType = holderType(zv::Ref(containerNativeHolder));
		if (UNEXPECTED(nativeType.isUndef())) return -1;
		setHolder(types, exprString, writeBaseExpr.raw(), type.raw(), PT_TRI_YES);
		setHolder(nativeTypes, exprString, writeBaseExpr.raw(), nativeType.raw(), PT_TRI_YES);
		return 1;
	}

	zv::Val mergeWithVariableState(zval *otherScopeZval, bool preserveVacuousConditionals, bool joinsIterations, zval *branchedFromZval)
	{
		if (otherScopeZval == NULL || Z_TYPE_P(otherScopeZval) != IS_OBJECT) return self_();
		zend_object *otherScope = Z_OBJ_P(otherScopeZval);
		if (otherScope == self) return self_();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions")
			|| !requireSlot(PT_MS_PROP_AFTER_EXTRACT_CALL, "afterExtractCall")
			|| !requireSlot(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT, "inFirstLevelStatement"))) {
			return zv::Val();
		}
		HashTable *theirExpressionTypesTable = otherTable(otherScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		HashTable *theirNativeExpressionTypesTable = theirExpressionTypesTable == NULL ? NULL : otherTable(otherScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		HashTable *theirConditionalExpressionsTable = theirNativeExpressionTypesTable == NULL ? NULL : otherTable(otherScope, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		if (UNEXPECTED(theirConditionalExpressionsTable == NULL)) return zv::Val();
		bool theirAfterExtractCall;
		if (UNEXPECTED(!otherBool(otherScope, PT_MS_PROP_AFTER_EXTRACT_CALL, PT_LC("afterExtractCall"), theirAfterExtractCall))) return zv::Val();
		/* every table is held for the whole merge: the ScopeOps bodies read
		 * them repeatedly and a foreign scope's slot may be rewritten */
		zv::Arr ourExpressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()));
		zv::Arr theirExpressionTypes = zv::Arr::copyOfTable(theirExpressionTypesTable);
		zv::Arr ourNativeExpressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()));
		zv::Arr theirNativeExpressionTypes = zv::Arr::copyOfTable(theirNativeExpressionTypesTable);
		zv::Arr ourConditionalExpressions = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()));
		zv::Arr theirConditionalExpressions = zv::Arr::copyOfTable(theirConditionalExpressionsTable);

		zv::Arr differingExpressionKeys = zv::Arr::create(8);
		zv::Arr joinedValueIds = zv::Arr::create(0);
		zv::Val mergedExpressionTypes = pt_scope_ops_merge_variable_holders(ourExpressionTypes.table(), theirExpressionTypes.table(), differingExpressionKeys.table(), joinedValueIds.table());
		if (UNEXPECTED(mergedExpressionTypes.isUndef())) return zv::Val();
		zv::Arr completedKeys = zv::Arr::create(0);
		if (UNEXPECTED(completeOffsetWriteBases(differingExpressionKeys.table(), ourExpressionTypes, theirExpressionTypes, ourNativeExpressionTypes, theirNativeExpressionTypes, completedKeys) < 0)) return zv::Val();
		if (zend_hash_num_elements(completedKeys.table()) > 0) {
			// the holders merge one key at a time, so only the completed ones merge again
			uint32_t completedCount = zend_hash_num_elements(completedKeys.table());
			zv::Arr ourCompleted = zv::Arr::create(completedCount);
			zv::Arr theirCompleted = zv::Arr::create(completedCount);
			for (auto entry : zv::TableRef(completedKeys.table())) {
				zend_string *key = entry.stringKeyOrNull();
				zval *ours = zend_symtable_find(ourExpressionTypes.table(), key);
				zval *theirs = zend_symtable_find(theirExpressionTypes.table(), key);
				if (ours != NULL) ourCompleted.set(key, zv::Val::copyOf(zv::Ref(ours)));
				if (theirs != NULL) theirCompleted.set(key, zv::Val::copyOf(zv::Ref(theirs)));
			}
			zv::Arr completedDifferingKeys = zv::Arr::create(completedCount);
			zv::Val remerged = pt_scope_ops_merge_variable_holders(ourCompleted.table(), theirCompleted.table(), completedDifferingKeys.table(), joinedValueIds.table());
			if (UNEXPECTED(remerged.isUndef())) return zv::Val();
			zv::Arr merged = zv::Arr::adoptVal(std::move(mergedExpressionTypes));
			for (auto entry : zv::TableRef(Z_ARRVAL_P(remerged.raw()))) {
				merged.set(entry.stringKeyOrNull(), zv::Val::copyOf(entry.value()));
			}
			mergedExpressionTypes = zv::Val(std::move(merged));
		}
		zv::Val differing = withoutPreciseClassConstantFetches(differingExpressionKeys.table(), ourExpressionTypes.table(), theirExpressionTypes.table());
		if (UNEXPECTED(differing.isUndef())) return zv::Val();
		zv::Val conditionalExpressions = pt_scope_ops_intersect_conditional_expressions(ourConditionalExpressions.table(), theirConditionalExpressions.table());
		if (UNEXPECTED(conditionalExpressions.isUndef())) return zv::Val();
		if (preserveVacuousConditionals) {
			/* the conditional expressions of the scope both branches came
			 * from; NULL when unknown, which widens no holder */
			zv::Arr branchedFromConditionalExpressions;
			HashTable *branchedFromTable = NULL;
			if (branchedFromZval != NULL && Z_TYPE_P(branchedFromZval) == IS_OBJECT) {
				HashTable *table = otherTable(Z_OBJ_P(branchedFromZval), PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
				if (UNEXPECTED(table == NULL)) return zv::Val();
				branchedFromConditionalExpressions = zv::Arr::copyOfTable(table);
				branchedFromTable = branchedFromConditionalExpressions.table();
			}
			zv::Val preserved = preserveVacuousConditionalExpressions(Z_ARRVAL_P(conditionalExpressions.raw()), ourConditionalExpressions.table(), ourExpressionTypes.table(), theirExpressionTypes.table(), joinsIterations, branchedFromTable);
			if (UNEXPECTED(preserved.isUndef())) return zv::Val();
			conditionalExpressions = std::move(preserved);
			zv::Val preservedTheirs = preserveVacuousConditionalExpressions(Z_ARRVAL_P(conditionalExpressions.raw()), theirConditionalExpressions.table(), theirExpressionTypes.table(), ourExpressionTypes.table(), joinsIterations, branchedFromTable);
			if (UNEXPECTED(preservedTheirs.isUndef())) return zv::Val();
			conditionalExpressions = std::move(preservedTheirs);
		}
		zv::Val sameGuard = mergeSameGuardConditionalExpressions(Z_ARRVAL_P(conditionalExpressions.raw()), ourConditionalExpressions.table(), theirConditionalExpressions.table());
		if (UNEXPECTED(sameGuard.isUndef())) return zv::Val();
		conditionalExpressions = std::move(sameGuard);
		zv::Val created = pt_scope_ops_create_conditional_expressions(Z_ARRVAL_P(conditionalExpressions.raw()), ourExpressionTypes.table(), theirExpressionTypes.table(), Z_ARRVAL_P(mergedExpressionTypes.raw()), Z_ARRVAL_P(differing.raw()));
		if (UNEXPECTED(created.isUndef())) return zv::Val();
		conditionalExpressions = std::move(created);
		zv::Val createdReversed = pt_scope_ops_create_conditional_expressions(Z_ARRVAL_P(conditionalExpressions.raw()), theirExpressionTypes.table(), ourExpressionTypes.table(), Z_ARRVAL_P(mergedExpressionTypes.raw()), Z_ARRVAL_P(differing.raw()));
		if (UNEXPECTED(createdReversed.isUndef())) return zv::Val();
		conditionalExpressions = std::move(createdReversed);

		zv::Val finished = pt_scope_ops_finish_merge(Z_ARRVAL_P(mergedExpressionTypes.raw()), ourExpressionTypes.table(), theirExpressionTypes.table(), ourNativeExpressionTypes.table(), theirNativeExpressionTypes.table(), joinedValueIds.table());
		if (UNEXPECTED(finished.isUndef())) return zv::Val();
		zval *mergedTypes = zend_hash_index_find(Z_ARRVAL_P(finished.raw()), 0);
		zval *mergedNativeTypes = zend_hash_index_find(Z_ARRVAL_P(finished.raw()), 1);
		if (UNEXPECTED(mergedTypes == NULL || mergedNativeTypes == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: ScopeOps::finishMerge() answered an unexpected shape");
			return zv::Val();
		}

		bool afterExtractCall = slotBool(PT_MS_PROP_AFTER_EXTRACT_CALL) && theirAfterExtractCall;

		/* merged calls no more precise than the call itself are never written
		 * into the merged scope */
		zv::Val callCandidates = findMergedCallCandidates(Z_ARRVAL_P(differing.raw()), Z_ARRVAL_P(mergedTypes));
		if (UNEXPECTED(callCandidates.isUndef())) return zv::Val();
		HashTable *candidateTable = Z_ARRVAL_P(callCandidates.raw());
		uint32_t candidateCount = zend_hash_num_elements(candidateTable);
		if (candidateCount == 0) {
			return scopeWithTables(
				Z_ARRVAL_P(mergedTypes),
				Z_ARRVAL_P(mergedNativeTypes),
				Z_ARRVAL_P(conditionalExpressions.raw()),
				(HashTable *) &zend_empty_array,
				(HashTable *) &zend_empty_array,
				(HashTable *) &zend_empty_array,
				slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT),
				afterExtractCall);
		}

		zv::Arr withoutTypes = withoutKeys(Z_ARRVAL_P(mergedTypes), candidateTable);
		zv::Arr withoutNativeTypes = withoutKeys(Z_ARRVAL_P(mergedNativeTypes), candidateTable);
		zv::Val scope = scopeWithTables(
			withoutTypes.table(),
			withoutNativeTypes.table(),
			Z_ARRVAL_P(conditionalExpressions.raw()),
			(HashTable *) &zend_empty_array,
			(HashTable *) &zend_empty_array,
			(HashTable *) &zend_empty_array,
			slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT),
			afterExtractCall);
		if (UNEXPECTED(scope.isUndef())) return zv::Val();

		zv::Val uninformativeKeys = findUninformativeMergedCalls(scope, candidateTable, Z_ARRVAL_P(mergedNativeTypes));
		if (UNEXPECTED(uninformativeKeys.isUndef())) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(uninformativeKeys.raw())) == candidateCount) return scope;

		zv::Arr prunedTypes = withoutKeys(Z_ARRVAL_P(mergedTypes), Z_ARRVAL_P(uninformativeKeys.raw()));
		zv::Arr prunedNativeTypes = withoutKeys(Z_ARRVAL_P(mergedNativeTypes), Z_ARRVAL_P(uninformativeKeys.raw()));
		return scopeWithTables(
			prunedTypes.table(),
			prunedNativeTypes.table(),
			Z_ARRVAL_P(conditionalExpressions.raw()),
			(HashTable *) &zend_empty_array,
			(HashTable *) &zend_empty_array,
			(HashTable *) &zend_empty_array,
			slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT),
			afterExtractCall);
	}

	/* array_diff_key($table, $keys) */
	static zv::Arr withoutKeys(HashTable *table, HashTable *keys)
	{
		zv::Arr result = zv::Arr::copyOfTable(table);
		result.separate();
		for (auto entry : zv::TableRef(keys)) {
			zend_string *key = entry.stringKeyOrNull();
			if (key != NULL) {
				zend_hash_del(result.table(), key);
			} else {
				zend_hash_index_del(result.table(), entry.indexKey());
			}
		}
		return result;
	}

	/* private static (twin findMergedCallCandidates()): certain merged call
	 * expressions whose type differs between the merged branches */
	static zv::Val findMergedCallCandidates(HashTable *differingExpressionKeys, HashTable *mergedExpressionTypes)
	{
		static const int callClasses[] = { PT_CLASS_FUNC_CALL, PT_CLASS_METHOD_CALL, PT_CLASS_STATIC_CALL };
		zv::Arr candidates = zv::Arr::create(0);
		for (auto entry : zv::TableRef(differingExpressionKeys)) {
			zend_string *key = entry.stringKeyOrNull();
			zval *holder = key != NULL ? zend_hash_find(mergedExpressionTypes, key) : zend_hash_index_find(mergedExpressionTypes, entry.indexKey());
			if (holder == NULL) continue;
			zend_long certainty = holderCertainty(zv::Ref(holder));
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			if (certainty != PT_TRI_YES) continue;
			zv::Val expr = holderExpr(zv::Ref(holder));
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			bool isCall = false;
			for (int classIdx : callClasses) {
				if (UNEXPECTED(!isInstance(expr.ref(), classIdx, isCall))) return zv::Val();
				if (isCall) break;
			}
			if (!isCall) continue;
			bool narrowable;
			if (UNEXPECTED(!hasNarrowableArgument(expr.ref().asObject(), narrowable))) return zv::Val();
			if (!narrowable) continue;
			candidates.separate();
			Z_TRY_ADDREF_P(holder);
			if (key != NULL) {
				zend_hash_add_new(candidates.table(), key, holder);
			} else {
				zend_hash_index_add_new(candidates.table(), entry.indexKey(), holder);
			}
		}
		return zv::Val(std::move(candidates));
	}

	/* private static (twin hasNarrowableArgument()): an Arg in $call->args
	 * whose value is not a Scalar other than an InterpolatedString, a
	 * ConstFetch, or a ClassConstFetch of a Name and an Identifier; false =
	 * pending exception */
	[[nodiscard]] static bool hasNarrowableArgument(zend_object *call, bool &out)
	{
		out = false;
		zv::Ref args = nodeProp(call, PT_LC("args"));
		if (UNEXPECTED(args.raw() == NULL)) return false;
		for (auto entry : zv::ArrRef(args.deref().raw())) {
			zv::Ref arg = entry.value().deref();
			bool is;
			if (UNEXPECTED(!isInstance(arg, PT_CLASS_ARG, is))) return false;
			if (!is) continue;
			zv::Ref valueSlot = nodeProp(arg.asObject(), PT_LC("value"));
			if (UNEXPECTED(valueSlot.raw() == NULL)) return false;
			zv::Ref value = valueSlot.deref();
			if (UNEXPECTED(!isInstance(value, PT_CLASS_SCALAR, is))) return false;
			if (is) {
				if (UNEXPECTED(!isInstance(value, PT_CLASS_INTERPOLATED_STRING, is))) return false;
				if (!is) continue;
			} else {
				if (UNEXPECTED(!isInstance(value, PT_CLASS_CONST_FETCH, is))) return false;
				if (is) continue;
				if (UNEXPECTED(!isInstance(value, PT_CLASS_CLASS_CONST_FETCH, is))) return false;
				if (is) {
					zv::Ref classSlot = nodeProp(value.asObject(), PT_LC("class"));
					if (UNEXPECTED(classSlot.raw() == NULL)) return false;
					bool classIsName;
					if (UNEXPECTED(!isInstance(classSlot.deref(), PT_CLASS_NAME, classIsName))) return false;
					bool nameIsIdentifier = false;
					if (classIsName && UNEXPECTED(!nodeNameIs(value.asObject(), PT_CLASS_IDENTIFIER, nameIsIdentifier))) return false;
					if (nameIsIdentifier) continue;
				}
			}
			out = true;
			return true;
		}
		return true;
	}

	/* MutatingScope::$resolvingMergedCalls - the same static property the twin
	 * guards findUninformativeMergedCalls() with; NULL = pending exception */
	[[nodiscard]] static zval *resolvingMergedCallsTable()
	{
		if (UNEXPECTED(pt_ce_mutating_scope == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: MutatingScope class entry is not available");
			return NULL;
		}
		zval *table = zend_read_static_property(pt_ce_mutating_scope, PT_LC("resolvingMergedCalls"), 0);
		if (UNEXPECTED(table == NULL)) return NULL;
		ZVAL_DEREF(table);
		if (UNEXPECTED(Z_TYPE_P(table) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: MutatingScope::$resolvingMergedCalls is not an array");
			return NULL;
		}
		return table;
	}

	/* the twin's `self::$resolvingMergedCalls[$exprString] = true` before
	 * resolving a candidate and the `unset()` in its `finally`. The static
	 * property's slot stays put, its array does not - nested checks separate
	 * and grow it - so it is looked up through the slot on both ends */
	class ResolvingMergedCall
	{
	public:
		ResolvingMergedCall(zval *table, zend_string *key, zend_ulong index) : table(table), key(key), index(index)
		{
			SEPARATE_ARRAY(table);
			zval trueZv;
			ZVAL_TRUE(&trueZv);
			pt_ht_update(Z_ARRVAL_P(table), key, index, &trueZv);
		}

		~ResolvingMergedCall()
		{
			if (!pt_ht_exists(Z_ARRVAL_P(table), key, index)) return;
			SEPARATE_ARRAY(table);
			pt_ht_del(Z_ARRVAL_P(table), key, index);
		}

		ResolvingMergedCall(const ResolvingMergedCall &) = delete;
		ResolvingMergedCall &operator=(const ResolvingMergedCall &) = delete;

	private:
		zval *table;
		zend_string *key;
		zend_ulong index;
	};

	/* private (twin findUninformativeMergedCalls(), called on the merged scope
	 * without the candidates): keys of candidates whose merged type (and
	 * native type) is exactly what the call resolves to there. A candidate
	 * that resolving another candidate (or itself) led back to is kept, like
	 * the twin's `isset(self::$resolvingMergedCalls[...])` */
	static zv::Val findUninformativeMergedCalls(zv::Val &scope, HashTable *candidates, HashTable *mergedNativeTypes)
	{
		zend_object *scopeObject = requireObject(scope, "getType");
		if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
		zval *resolving = resolvingMergedCallsTable();
		if (UNEXPECTED(resolving == NULL)) return zv::Val();

		zv::Arr uninformativeKeys = zv::Arr::create(0);
		for (auto entry : zv::TableRef(candidates)) {
			zend_string *key = entry.stringKeyOrNull();
			if (pt_ht_exists(Z_ARRVAL_P(resolving), key, entry.indexKey())) continue;
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			zv::Val type = holderType(entry.value());
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			ResolvingMergedCall resolvingCall(resolving, key, entry.indexKey());
			zv::Val freshType = pt_mutating_scope_get_type(scopeObject, expr.raw());
			if (UNEXPECTED(freshType.isUndef())) return zv::Val();
			bool equal = pt_call_type_equals(type.raw(), freshType.raw());
			if (UNEXPECTED(EG(exception) != NULL)) return zv::Val();
			if (!equal) continue;
			zval *nativeHolder = key != NULL ? zend_hash_find(mergedNativeTypes, key) : zend_hash_index_find(mergedNativeTypes, entry.indexKey());
			if (nativeHolder != NULL) {
				zv::Val nativeType = holderType(zv::Ref(nativeHolder));
				if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
				zv::Val freshNativeType = pt_mutating_scope_get_native_type(scopeObject, expr.raw());
				if (UNEXPECTED(freshNativeType.isUndef())) return zv::Val();
				bool nativeEqual = pt_call_type_equals(nativeType.raw(), freshNativeType.raw());
				if (UNEXPECTED(EG(exception) != NULL)) return zv::Val();
				if (!nativeEqual) continue;
			}
			uninformativeKeys.separate();
			zval trueZv;
			ZVAL_TRUE(&trueZv);
			if (key != NULL) {
				zend_hash_add_new(uninformativeKeys.table(), key, &trueZv);
			} else {
				zend_hash_index_add_new(uninformativeKeys.table(), entry.indexKey(), &trueZv);
			}
		}
		return zv::Val(std::move(uninformativeKeys));
	}

	/* private (twin 4476) — drops the keys of class-constant fetches that
	 * resolve to their declared value */
	zv::Val withoutPreciseClassConstantFetches(HashTable *differingExpressionKeys, HashTable *ourExpressionTypes, HashTable *theirExpressionTypes)
	{
		zv::Arr result = zv::Arr::copyOfTable(differingExpressionKeys);
		zv::Arr keys = zv::Arr::create(zend_hash_num_elements(differingExpressionKeys));
		for (auto entry : zv::TableRef(differingExpressionKeys)) {
			zval key;
			if (entry.stringKeyOrNull() != NULL) {
				ZVAL_STR_COPY(&key, entry.stringKeyOrNull());
			} else {
				ZVAL_LONG(&key, (zend_long) entry.indexKey());
			}
			keys.push(zv::Val::adopt(key));
		}
		for (auto keyEntry : zv::TableRef(keys.table())) {
			zv::Ref keyValue = keyEntry.value().deref();
			zend_string *skey = keyValue.isString() ? keyValue.asString() : NULL;
			zend_ulong index = keyValue.isString() ? 0 : (zend_ulong) Z_LVAL_P(keyValue.raw());
			zval *holder = pt_ht_find(ourExpressionTypes, skey, index);
			if (holder == NULL) {
				holder = pt_ht_find(theirExpressionTypes, skey, index);
			}
			if (holder == NULL) continue;
			zv::Val expr = holderExpr(zv::Ref(holder));
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			bool is;
			if (UNEXPECTED(!isInstance(expr.ref(), PT_CLASS_CLASS_CONST_FETCH, is))) return zv::Val();
			if (!is) continue;
			zv::Ref classNode = nodeProp(Z_OBJ_P(expr.raw()), PT_LC("class"));
			zv::Ref nameNode = nodeProp(Z_OBJ_P(expr.raw()), PT_LC("name"));
			if (UNEXPECTED(classNode.raw() == NULL || nameNode.raw() == NULL)) return zv::Val();
			if (UNEXPECTED(!isInstance(classNode.deref(), PT_CLASS_NAME, is))) return zv::Val();
			if (!is) continue;
			if (UNEXPECTED(!isInstance(nameNode.deref(), PT_CLASS_IDENTIFIER, is))) return zv::Val();
			if (!is) continue;
			/* static::CONST is late-bound */
			zv::Val lowerClassName = pt_name_node_to_lower_string(classNode.deref().raw());
			if (UNEXPECTED(lowerClassName.isUndef())) return zv::Val();
			if (Z_TYPE_P(lowerClassName.raw()) == IS_STRING && zend_string_equals_literal(Z_STR_P(lowerClassName.raw()), "static")) continue;
			zv::Val className = thisResolveName(classNode.deref().raw());
			if (UNEXPECTED(className.isUndef())) return zv::Val();
			zv::Val constantName = pt_name_node_to_string(nameNode.deref().raw());
			if (UNEXPECTED(constantName.isUndef())) return zv::Val();
			zv::Ref constantResolver = service(PT_MSS_CONSTANT_RESOLVER);
			if (UNEXPECTED(!constantResolver.isObject())) {
				(void) uninitializedProperty("constantResolver");
				return zv::Val();
			}
			zv::Args args{className.raw(), constantName.raw()};
			zv::Val dynamic = pt_type_call(constantResolver.asObject(), PT_LC("isdynamicclassconstant"), 2, args);
			if (UNEXPECTED(dynamic.isUndef())) return zv::Val();
			if (zend_is_true(dynamic.raw())) continue;
			result.separate();
			pt_ht_del(result.table(), skey, index);
		}

		return zv::Val(std::move(result));
	}

	/* private static isAboutCall(): the holder's target or one of its guards
	 * is a CallLike; false = pending exception */
	[[nodiscard]] static bool isAboutCall(zv::Ref holder, zv::Ref typeHolder, bool &out)
	{
		out = false;
		zv::Val typeHolderExpr = holderExpr(typeHolder);
		if (UNEXPECTED(typeHolderExpr.isUndef())) return false;
		if (UNEXPECTED(!isInstance(typeHolderExpr.ref(), PT_CLASS_CALL_LIKE, out))) return false;
		if (out) return true;
		zv::Val conditions = conditionalConditions(holder);
		if (UNEXPECTED(conditions.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(conditions.raw()) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: a ConditionalExpressionHolder has no conditions");
			return false;
		}
		for (auto guardEntry : zv::ArrRef(conditions.raw())) {
			zv::Val guardExpr = holderExpr(guardEntry.value());
			if (UNEXPECTED(guardExpr.isUndef())) return false;
			if (UNEXPECTED(!isInstance(guardExpr.ref(), PT_CLASS_CALL_LIKE, out))) return false;
			if (out) return true;
		}
		return true;
	}

	/* private (twin 4527) — rescues one-sided conditional holders across an
	 * if-merge; a join of different loop iterations rescues no holder about
	 * a call */
	static zv::Val preserveVacuousConditionalExpressions(HashTable *currentConditionalExpressions, HashTable *sourceConditionalExpressions, HashTable *sourceExpressionTypes, HashTable *otherExpressionTypes, bool joinsIterations, HashTable *branchedFromConditionalExpressions)
	{
		zv::Arr result = zv::Arr::copyOfTable(currentConditionalExpressions);
		/* holders share guards: whether the other side rules out a guard
		 * type, by the handles of the two types (twin: spl_object_id()), which
		 * the holders keep alive for the whole call */
		std::unordered_map<uint64_t, bool> guardRuledOut;
		for (auto sourceEntry : zv::TableRef(sourceConditionalExpressions)) {
			zend_string *exprKey = sourceEntry.stringKeyOrNull();
			zend_ulong exprIndex = sourceEntry.indexKey();
			zv::Ref holders = sourceEntry.value().deref();
			if (UNEXPECTED(!holders.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
				return zv::Val();
			}
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				zend_string *key = holderEntry.stringKeyOrNull();
				zend_ulong keyIndex = holderEntry.indexKey();
				if (conditionalHolderIsSet(result, exprKey, exprIndex, key, keyIndex)) continue;
				zv::Ref holder = holderEntry.value().deref();
				zv::Val typeHolder = conditionalTypeHolder(holder);
				if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				if (joinsIterations) {
					bool aboutCall;
					if (UNEXPECTED(!isAboutCall(holder, typeHolder.ref(), aboutCall))) return zv::Val();
					if (aboutCall) continue;
				}
				zend_long certainty = holderCertainty(typeHolder.ref());
				if (UNEXPECTED(certainty < 0)) return zv::Val();
				if (certainty == PT_TRI_NO) {
					zv::Val typeHolderExpr = holderExpr(typeHolder.ref());
					if (UNEXPECTED(typeHolderExpr.isUndef())) return zv::Val();
					bool isVariable;
					if (UNEXPECTED(!isInstance(typeHolderExpr.ref(), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
					if (!isVariable) continue;
				}

				zv::Val conditions = conditionalConditions(holder);
				if (UNEXPECTED(conditions.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(conditions.raw()) != IS_ARRAY)) {
					zend_throw_error(NULL, "phpstan_turbo: a ConditionalExpressionHolder has no conditions");
					return zv::Val();
				}
				bool vacuous = false;
				for (auto guardEntry : zv::ArrRef(conditions.raw())) {
					zval *otherHolder = pt_ht_find(otherExpressionTypes, guardEntry.stringKeyOrNull(), guardEntry.indexKey());
					if (otherHolder == NULL) continue;
					zv::Val otherType = holderType(zv::Ref(otherHolder));
					zv::Val guardType = holderType(guardEntry.value());
					if (UNEXPECTED(otherType.isUndef() || guardType.isUndef())) return zv::Val();
					if (UNEXPECTED(Z_TYPE_P(otherType.raw()) != IS_OBJECT)) {
						zend_throw_error(NULL, "Call to a member function isSuperTypeOf() on %s", zend_zval_value_name(otherType.raw()));
						return zv::Val();
					}
					bool no;
					if (Z_TYPE_P(guardType.raw()) == IS_OBJECT) {
						uint64_t memoKey = (static_cast<uint64_t>(Z_OBJ_HANDLE_P(otherType.raw())) << 32) | Z_OBJ_HANDLE_P(guardType.raw());
						auto found = guardRuledOut.find(memoKey);
						if (found != guardRuledOut.end()) {
							no = found->second;
						} else {
							if (UNEXPECTED(!isSuperTypeOfNo(Z_OBJ_P(otherType.raw()), guardType.raw(), no))) return zv::Val();
							guardRuledOut.emplace(memoKey, no);
						}
					} else if (UNEXPECTED(!isSuperTypeOfNo(Z_OBJ_P(otherType.raw()), guardType.raw(), no))) {
						return zv::Val();
					}
					if (no) {
						vacuous = true;
						break;
					}
				}
				if (vacuous) {
					if (UNEXPECTED(!appendConditionalHolder(result, exprKey, exprIndex, key, keyIndex, holder))) return zv::Val();
					continue;
				}

				if (certainty == PT_TRI_NO) continue;
				zval *otherTargetHolder = pt_ht_find(otherExpressionTypes, exprKey, exprIndex);
				if (otherTargetHolder == NULL) continue;
				zend_long otherTargetCertainty = holderCertainty(zv::Ref(otherTargetHolder));
				if (UNEXPECTED(otherTargetCertainty < 0)) return zv::Val();
				if (otherTargetCertainty != PT_TRI_YES && otherTargetCertainty != certainty) continue;
				zv::Val typeHolderType = holderType(typeHolder.ref());
				zv::Val otherTargetType = holderType(zv::Ref(otherTargetHolder));
				if (UNEXPECTED(typeHolderType.isUndef() || otherTargetType.isUndef())) return zv::Val();
				/* an ErrorType consequent or other-branch state would look
				 * "already satisfied" and hide the underlying error */
				bool isError;
				if (UNEXPECTED(!pt_type_instanceof_ce(typeHolderType.raw(), pt_ce_error_type, isError))) return zv::Val();
				if (!isError) {
					if (UNEXPECTED(!pt_type_instanceof_ce(otherTargetType.raw(), pt_ce_error_type, isError))) return zv::Val();
				}
				if (isError) continue;
				if (UNEXPECTED(Z_TYPE_P(typeHolderType.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function isSuperTypeOf() on %s", zend_zval_value_name(typeHolderType.raw()));
					return zv::Val();
				}
				/* a holder this branch gained since the scope both branches came
				 * from can survive below with the other branch's state widened
				 * into it; only guards of a few known values match exactly what
				 * they say */
				bool canWiden = branchedFromConditionalExpressions != NULL;
				if (canWiden) {
					zval *branchedFromHolders = pt_ht_find(branchedFromConditionalExpressions, exprKey, exprIndex);
					if (branchedFromHolders != NULL) {
						ZVAL_DEREF(branchedFromHolders);
						if (Z_TYPE_P(branchedFromHolders) == IS_ARRAY) {
							zval *branchedFromHolder = pt_ht_find(Z_ARRVAL_P(branchedFromHolders), key, keyIndex);
							if (branchedFromHolder != NULL && Z_TYPE_P(branchedFromHolder) != IS_NULL) canWiden = false;
						}
					}
				}
				if (canWiden) {
					for (auto guardEntry : zv::ArrRef(conditions.raw())) {
						zv::Val guardType = holderType(guardEntry.value());
						if (UNEXPECTED(guardType.isUndef())) return zv::Val();
						if (UNEXPECTED(Z_TYPE_P(guardType.raw()) != IS_OBJECT)) {
							zend_throw_error(NULL, "Call to a member function getFiniteTypes() on %s", zend_zval_value_name(guardType.raw()));
							return zv::Val();
						}
						zv::Val finiteTypes = pt_type_call(Z_OBJ_P(guardType.raw()), PT_LC("getfinitetypes"), 0, NULL);
						if (UNEXPECTED(finiteTypes.isUndef())) return zv::Val();
						if (Z_TYPE_P(finiteTypes.raw()) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(finiteTypes.raw())) == 0) {
							canWiden = false;
							break;
						}
					}
				}

				/* any other holder survives only when its consequent holds the
				 * other branch's state, which is asked first: the union below
				 * costs more with large types */
				if (!canWiden) {
					bool holds;
					if (UNEXPECTED(!isSuperTypeOfYes(Z_OBJ_P(typeHolderType.raw()), otherTargetType.raw(), holds))) return zv::Val();
					if (!holds) continue;
				}

				/* array shapes are unsealed in isSuperTypeOf() - the consequent
				 * only holds on both paths when the other branch's state adds
				 * nothing to it */
				zv::Val joined = unionTypes(typeHolderType.raw(), otherTargetType.raw());
				if (UNEXPECTED(joined.isUndef())) return zv::Val();
				bool unchanged;
				if (UNEXPECTED(!typeEquals(joined.raw(), typeHolderType.raw(), unchanged))) return zv::Val();
				if (unchanged) {
					if (UNEXPECTED(!appendConditionalHolder(result, exprKey, exprIndex, key, keyIndex, holder))) return zv::Val();
					continue;
				}
				if (!canWiden) continue;

				/* widened like the joins of scopes; it tells something only when
				 * this path's state is not already in it */
				zv::Val widened = pt_type_combinator_call(PT_LC("widen"), 1, joined.raw());
				if (UNEXPECTED(widened.isUndef())) return zv::Val();
				zval *sourceTargetHolder = pt_ht_find(sourceExpressionTypes, exprKey, exprIndex);
				if (sourceTargetHolder == NULL) continue;
				zv::Val sourceTargetType = holderType(zv::Ref(sourceTargetHolder));
				if (UNEXPECTED(sourceTargetType.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(widened.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function isSuperTypeOf() on %s", zend_zval_value_name(widened.raw()));
					return zv::Val();
				}
				bool covered;
				if (UNEXPECTED(!isSuperTypeOfYes(Z_OBJ_P(widened.raw()), sourceTargetType.raw(), covered))) return zv::Val();
				if (covered) continue;
				zv::Val typeHolderExpr = holderExpr(typeHolder.ref());
				if (UNEXPECTED(typeHolderExpr.isUndef())) return zv::Val();
				zval widenedTypeHolder;
				pt_holder_create(&widenedTypeHolder, typeHolderExpr.raw(), widened.raw(), certainty);
				zv::Val widenedTypeHolderValue = zv::Val::adopt(widenedTypeHolder);
				zv::Val widenedHolder = newConditionalExpressionHolder(conditions.ref(), widenedTypeHolderValue.ref());
				if (UNEXPECTED(widenedHolder.isUndef())) return zv::Val();
				zend_string *widenedKey = conditionalHolderKey(widenedHolder.ref());
				if (UNEXPECTED(widenedKey == NULL)) return zv::Val();
				zv::Str widenedKeyString = zv::Str::adopt(widenedKey);
				if (UNEXPECTED(!appendConditionalHolder(result, exprKey, exprIndex, widenedKeyString.get(), 0, widenedHolder.ref()))) return zv::Val();
			}
		}

		return zv::Val(std::move(result));
	}

	/* private (twin 4599) — merges one-sided holders that share a target and
	 * an identical guard set, a group of them per side at once */
	static zv::Val mergeSameGuardConditionalExpressions(HashTable *currentConditionalExpressions, HashTable *ourConditionalExpressions, HashTable *theirConditionalExpressions)
	{
		zv::Arr result = zv::Arr::copyOfTable(currentConditionalExpressions);
		for (auto ourEntry : zv::TableRef(ourConditionalExpressions)) {
			zend_string *exprKey = ourEntry.stringKeyOrNull();
			zend_ulong exprIndex = ourEntry.indexKey();
			zval *theirSlot = pt_ht_find(theirConditionalExpressions, exprKey, exprIndex);
			if (theirSlot == NULL) continue;
			ZVAL_DEREF(theirSlot);
			zv::Ref ourHolders = ourEntry.value().deref();
			if (UNEXPECTED(!ourHolders.isArray() || Z_TYPE_P(theirSlot) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
				return zv::Val();
			}
			std::vector<HolderGroup> ourGroups;
			if (UNEXPECTED(!groupOneSidedHoldersByGuards(ourHolders.asArrayTable(), result, exprKey, exprIndex, ourGroups))) return zv::Val();
			if (ourGroups.empty()) continue;
			zv::Arr theirHolders = zv::Arr::copyOfTable(Z_ARRVAL_P(theirSlot));
			std::vector<HolderGroup> theirGroups;
			if (UNEXPECTED(!groupOneSidedHoldersByGuards(theirHolders.table(), result, exprKey, exprIndex, theirGroups))) return zv::Val();
			for (HolderGroup &ourGroup : ourGroups) {
				for (HolderGroup &theirGroup : theirGroups) {
					bool same;
					if (UNEXPECTED(!haveSameGuards(ourGroup, theirGroup, same))) return zv::Val();
					if (!same) continue;
					zv::Val ourExpr = holderExpr(ourGroup.typeHolder.ref());
					if (UNEXPECTED(ourExpr.isUndef())) return zv::Val();
					/* TypeCombinator::widen(TypeCombinator::union(...)): a join of branches, widened like the joins of scopes */
					zv::Val joined = unionTypes(ourGroup.type.raw(), theirGroup.type.raw());
					if (UNEXPECTED(joined.isUndef())) return zv::Val();
					zv::Val united = pt_type_combinator_call(PT_LC("widen"), 1, joined.raw());
					if (UNEXPECTED(united.isUndef())) return zv::Val();
					zval typeHolder;
					pt_holder_create(&typeHolder, ourExpr.raw(), united.raw(), ourGroup.certainty);
					zv::Val typeHolderValue = zv::Val::adopt(typeHolder);
					zv::Val unionHolder = newConditionalExpressionHolder(ourGroup.guards.ref(), typeHolderValue.ref());
					zend_string *unionKey = conditionalHolderKey(unionHolder.ref());
					if (UNEXPECTED(unionKey == NULL)) return zv::Val();
					zv::Str unionKeyString = zv::Str::adopt(unionKey);
					if (UNEXPECTED(!appendConditionalHolder(result, exprKey, exprIndex, unionKeyString.get(), 0, unionHolder.ref()))) return zv::Val();
				}
			}
		}

		return zv::Val(std::move(result));
	}

	/* a group of groupOneSidedHoldersByGuards(): its first holder's guards,
	 * type holder and certainty, and the intersection of its targets */
	struct HolderGroup
	{
		zv::Val guards;
		zv::Val typeHolder;
		zend_long certainty;
		zv::Val type;
	};

	/* private static (twin) — the holders the merge result does not keep yet,
	 * grouped by guards and certainty, each with the intersection of its targets */
	[[nodiscard]] static bool groupOneSidedHoldersByGuards(HashTable *holders, zv::Arr &kept, zend_string *exprKey, zend_ulong exprIndex, std::vector<HolderGroup> &groups)
	{
		for (auto holderEntry : zv::TableRef(holders)) {
			if (conditionalHolderIsSet(kept, exprKey, exprIndex, holderEntry.stringKeyOrNull(), holderEntry.indexKey())) continue;
			zv::Ref holder = holderEntry.value().deref();
			HolderGroup candidate;
			candidate.typeHolder = conditionalTypeHolder(holder);
			if (UNEXPECTED(candidate.typeHolder.isUndef())) return false;
			candidate.certainty = holderCertainty(candidate.typeHolder.ref());
			if (UNEXPECTED(candidate.certainty < 0)) return false;
			if (candidate.certainty == PT_TRI_NO) continue;
			candidate.guards = conditionalConditions(holder);
			if (UNEXPECTED(candidate.guards.isUndef())) return false;
			if (UNEXPECTED(Z_TYPE_P(candidate.guards.raw()) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: a ConditionalExpressionHolder has no conditions");
				return false;
			}
			candidate.type = holderType(candidate.typeHolder.ref());
			if (UNEXPECTED(candidate.type.isUndef())) return false;
			bool grouped = false;
			for (HolderGroup &group : groups) {
				bool same;
				if (UNEXPECTED(!haveSameGuards(group, candidate, same))) return false;
				if (!same) continue;
				zv::Val intersected = intersectTypes(group.type.raw(), candidate.type.raw());
				if (UNEXPECTED(intersected.isUndef())) return false;
				group.type = std::move(intersected);
				grouped = true;
				break;
			}
			if (!grouped) groups.push_back(std::move(candidate));
		}
		return true;
	}

	/* private static (twin) */
	[[nodiscard]] static bool haveSameGuards(HolderGroup &a, HolderGroup &b, bool &out)
	{
		out = false;
		if (a.certainty != b.certainty) return true;
		HashTable *aGuards = Z_ARRVAL_P(a.guards.raw());
		HashTable *bGuards = Z_ARRVAL_P(b.guards.raw());
		if (zend_hash_num_elements(aGuards) != zend_hash_num_elements(bGuards)) return true;
		for (auto guardEntry : zv::TableRef(aGuards)) {
			zval *bGuard = pt_ht_find(bGuards, guardEntry.stringKeyOrNull(), guardEntry.indexKey());
			if (bGuard == NULL) return true;
			bool equal;
			if (UNEXPECTED(!holderEquals(guardEntry.value(), zv::Ref(bGuard), equal))) return false;
			if (!equal) return true;
		}
		out = true;
		return true;
	}

	/* private (twin 4667) */
	static zv::Val mergeConditionalExpressions(HashTable *newConditionalExpressions, HashTable *existingConditionalExpressions)
	{
		zv::Arr result = zv::Arr::copyOfTable(existingConditionalExpressions);
		for (auto entry : zv::TableRef(newConditionalExpressions)) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong index = entry.indexKey();
			zv::Ref holders = entry.value().deref();
			result.separate();
			zval *existing = pt_ht_find(result.table(), key, index);
			if (existing == NULL) {
				zval copy;
				ZVAL_COPY(&copy, holders.raw());
				pt_ht_add_new(result.table(), key, index, &copy);
				continue;
			}
			ZVAL_DEREF(existing);
			if (UNEXPECTED(Z_TYPE_P(existing) != IS_ARRAY || !holders.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
				return zv::Val();
			}
			zv::Val merged = arrayMerge(Z_ARRVAL_P(existing), holders.asArrayTable());
			zval mergedZv = merged.take();
			pt_ht_update(result.table(), key, index, &mergedZv);
		}

		return zv::Val(std::move(result));
	}

	/* (twin 4681) */
	zv::Val mergeInitializedProperties(zend_object *calledMethodScope)
	{
		static const char prefix[] = "__phpstanPropertyInitialization(";
		zv::Val scope = self_();
		zend_object *scopeObject = self;
		HashTable *calledTable = otherTable(calledMethodScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(calledTable == NULL)) return zv::Val();
		zv::Arr calledExpressionTypes = zv::Arr::copyOfTable(calledTable);
		for (auto entry : zv::TableRef(calledExpressionTypes.table())) {
			zend_string *skey = entry.stringKeyOrNull();
			zv::Str exprString = zv::Str::adopt(skey != NULL ? zend_string_copy(skey) : zend_long_to_str((zend_long) entry.indexKey()));
			if (ZSTR_LEN(exprString.get()) < sizeof(prefix) - 1
				|| memcmp(ZSTR_VAL(exprString.get()), prefix, sizeof(prefix) - 1) != 0) {
				continue;
			}
			size_t start = sizeof(prefix) - 1;
			size_t length = ZSTR_LEN(exprString.get()) > start ? ZSTR_LEN(exprString.get()) - start - 1 : 0;
			zv::Str propertyName = zv::Str::adopt(zend_string_init(ZSTR_VAL(exprString.get()) + start, length, 0));
			zval propertyNameZv;
			ZVAL_STR(&propertyNameZv, propertyName.get());
			zv::Val propertyExpr = pt_type_new(PT_CLASS_PROPERTY_INITIALIZATION_EXPR, 1, &propertyNameZv);
			if (UNEXPECTED(propertyExpr.isUndef())) return zv::Val();
			HashTable *scopeTable = otherTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
			if (UNEXPECTED(scopeTable == NULL)) return zv::Val();
			zval *existing = zend_symtable_find(scopeTable, exprString.get());
			zend_long certainty = 0;
			if (existing != NULL) {
				certainty = holderCertainty(zv::Ref(existing));
				if (UNEXPECTED(certainty < 0)) return zv::Val();
				if (certainty == PT_TRI_YES) {
					// already initialized for certain, the called method cannot add to it
					continue;
				}
			}
			zval mixedZv, nativeMixedZv;
			if (UNEXPECTED(!pt_mixed_type_new(&mixedZv) || !pt_mixed_type_new(&nativeMixedZv))) return zv::Val();
			zv::Val mixed = zv::Val::adopt(mixedZv);
			zv::Val nativeMixed = zv::Val::adopt(nativeMixedZv);
			zv::Val assigned = otherAssignExpression(scope, propertyExpr.raw(), mixed.raw(), nativeMixed.raw());
			if (UNEXPECTED(assigned.isUndef())) return zv::Val();
			zend_object *assignedObject = requireObject(assigned, "mergeInitializedProperties");
			if (UNEXPECTED(assignedObject == NULL)) return zv::Val();
			scope = std::move(assigned);
			scopeObject = assignedObject;
			if (existing == NULL) {
				zval holder;
				ZVAL_COPY_VALUE(&holder, entry.value().deref().raw());
				if (UNEXPECTED(!writeScopeTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), exprString.get(), &holder))) {
					return zv::Val();
				}
				continue;
			}
			zv::Val theirExpr = holderExpr(entry.value());
			zv::Val theirType = holderType(entry.value());
			if (UNEXPECTED(theirExpr.isUndef() || theirType.isUndef())) return zv::Val();
			zend_long theirCertainty = holderCertainty(entry.value());
			if (UNEXPECTED(theirCertainty < 0)) return zv::Val();
			zval mergedHolder;
			pt_holder_create(&mergedHolder, theirExpr.raw(), theirType.raw(), theirCertainty | certainty);
			zv::Val mergedHolderValue = zv::Val::adopt(mergedHolder);
			if (UNEXPECTED(!writeScopeTable(scopeObject, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"), exprString.get(), mergedHolderValue.raw()))) {
				return zv::Val();
			}
		}

		return scope;
	}

	/* (twin 4709) */
	zv::Val processFinallyScope(zend_object *finallyScope, zend_object *originalFinallyScope)
	{
		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		HashTable *finallyTypes = otherTable(finallyScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		HashTable *originalTypes = finallyTypes == NULL ? NULL : otherTable(originalFinallyScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		HashTable *finallyNativeTypes = originalTypes == NULL ? NULL : otherTable(finallyScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		HashTable *originalNativeTypes = finallyNativeTypes == NULL ? NULL : otherTable(originalFinallyScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		HashTable *finallyConditional = originalNativeTypes == NULL ? NULL : otherTable(finallyScope, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		if (UNEXPECTED(finallyConditional == NULL)) return zv::Val();
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) {
			return zv::Val();
		}
		PT_MS_ARG_CREATE(a, CreateArgs::EXPRESSION_TYPES, processFinallyScopeVariableTypeHolders(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), finallyTypes, originalTypes));
		PT_MS_ARG_CREATE(a, CreateArgs::NATIVE_EXPRESSION_TYPES, processFinallyScopeVariableTypeHolders(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()), finallyNativeTypes, originalNativeTypes));
		PT_MS_ARG_CREATE(a, CreateArgs::CONDITIONAL_EXPRESSIONS, pt_scope_ops_intersect_conditional_expressions(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()), finallyConditional));
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		return scopeFactoryCreate(a);
	}

	/* private (twin 4747) */
	static zv::Val processFinallyScopeVariableTypeHolders(HashTable *ourVariableTypeHolders, HashTable *finallyVariableTypeHolders, HashTable *originalVariableTypeHolders)
	{
		zv::Arr result = zv::Arr::copyOfTable(ourVariableTypeHolders);
		for (auto entry : zv::TableRef(finallyVariableTypeHolders)) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong index = entry.indexKey();
			zval *original = pt_ht_find(originalVariableTypeHolders, key, index);
			if (original != NULL && Z_TYPE_P(original) != IS_NULL) {
				bool equal;
				if (UNEXPECTED(!holderEquals(zv::Ref(original), entry.value(), equal))) return zv::Val();
				if (equal) {
					zend_long valueId, originalValueId;
					if (UNEXPECTED(!holderValueId(entry.value(), valueId) || !holderValueId(zv::Ref(original), originalValueId))) return zv::Val();
					if (valueId != 0 && originalValueId == valueId) continue;
					/* the finally block can have written a value of the same type */
					zval *ours = pt_ht_find(result.table(), key, index);
					if (ours == NULL) continue;
					zend_long ourValueId;
					if (UNEXPECTED(!holderValueId(zv::Ref(ours), ourValueId))) return zv::Val();
					if (ourValueId == valueId) continue;
					zv::Val holder = holderWithValueId(zv::Ref(ours), valueId);
					if (UNEXPECTED(holder.isUndef())) return zv::Val();
					result.separate();
					zval taken = holder.take();
					pt_ht_update(result.table(), key, index, &taken);
					continue;
				}
			}
			result.separate();
			zval copy;
			ZVAL_COPY(&copy, entry.value().deref().raw());
			pt_ht_update(result.table(), key, index, &copy);
		}
		for (auto entry : zv::TableRef(originalVariableTypeHolders)) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong index = entry.indexKey();
			zval *kept = pt_ht_find(finallyVariableTypeHolders, key, index);
			if (kept != NULL && Z_TYPE_P(kept) != IS_NULL) continue;
			/* the finally block unset or invalidated the expression */
			if (pt_ht_find(result.table(), key, index) == NULL) continue;
			result.separate();
			pt_ht_del(result.table(), key, index);
		}

		return zv::Val(std::move(result));
	}

	/* }}} */

	/* {{{ twin 4775-5884: the closure and loop scopes, the
	 * generalization, the scope comparison, the member-access queries and
	 * the remaining readers */

	/* $a->equals($b); false = pending exception */
	[[nodiscard]] static bool typeEquals(zval *a, zval *b, bool &out)
	{
		if (UNEXPECTED(Z_TYPE_P(a) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function equals() on %s", zend_zval_value_name(a));
			return false;
		}
		return pt_type_op_bool(Z_OBJ_P(a), PT_OP_EQUALS, 1, b, out);
	}

	/* TypeCombinator::union(...$first, ...$second) over two list tables
	 * ($second may be NULL for the one-list spelling) */
	static zv::Val unionOfLists(HashTable *first, HashTable *second)
	{
		std::vector<zval> args;
		args.reserve(zend_hash_num_elements(first) + (second != NULL ? zend_hash_num_elements(second) : 0));
		for (auto entry : zv::TableRef(first)) {
			args.push_back(*entry.value().deref().raw());
		}
		if (second != NULL) {
			for (auto entry : zv::TableRef(second)) {
				args.push_back(*entry.value().deref().raw());
			}
		}
		return pt_type_combinator_union((uint32_t) args.size(), args.empty() ? NULL : args.data());
	}

	static zv::Val unionOfList(HashTable *list) { return unionOfLists(list, NULL); }

	/* $type->generalize(GeneralizePrecision::moreSpecific()) */
	static zv::Val generalizeMoreSpecific(zval *type)
	{
		if (UNEXPECTED(Z_TYPE_P(type) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function generalize() on %s", zend_zval_value_name(type));
			return zv::Val();
		}
		zv::Val precision = pt_type_call_static(PT_CLASS_GENERALIZE_PRECISION, PT_LC("morespecific"), 0, NULL);
		if (UNEXPECTED(precision.isUndef())) return zv::Val();
		return pt_type_call(Z_OBJ_P(type), PT_LC("generalize"), 1, precision.raw());
	}

	/* the PT_TRI_* value of a TrinaryLogic-returning op; -1 = pending exception */
	[[nodiscard]] static zend_long typeOpTrinary(zend_object *type, pt_type_op_id op, uint32_t argc, zval *argv)
	{
		zv::Val result = pt_type_op(type, op, argc, argv);
		if (UNEXPECTED(result.isUndef())) return -1;
		return pt_type_trinary_value(result.raw());
	}

	/* an array key as the string PHP's `foreach ($a as $k => ...)` would
	 * hand a `string $k` parameter */
	static zv::Str entryKey(zend_string *key, zend_ulong index)
	{
		return zv::Str::adopt(key != NULL ? zend_string_copy(key) : zend_long_to_str((zend_long) index));
	}

	/* (twin 4775) */
	zv::Val processClosureScope(zend_object *closureScope, zval *prevScope, HashTable *byRefUses)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) {
			return zv::Val();
		}
		zv::Arr nativeExpressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()));
		zv::Arr expressionTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()));
		if (zend_hash_num_elements(byRefUses) == 0) return self_();

		for (auto entry : zv::TableRef(byRefUses)) {
			zv::Ref use = entry.value().deref();
			if (UNEXPECTED(!use.isObject())) {
				zend_throw_error(NULL, "phpstan_turbo: a by-ref use is not a node");
				return zv::Val();
			}
			zv::Ref var = nodeProp(use.asObject(), PT_LC("var"));
			if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
			var = var.deref();
			if (UNEXPECTED(!var.isObject())) {
				zend_throw_error(NULL, "phpstan_turbo: a by-ref use has no variable node");
				return zv::Val();
			}
			zv::Ref name = nodeProp(var.asObject(), PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
			name = name.deref();
			if (!name.isString()) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			zend_string *variableName = name.asString();
			zv::Str variableExprString = zv::Str::adopt(dollarName(variableName));

			zval variableNameZv;
			ZVAL_STR(&variableNameZv, variableName);
			zend_long hasVariableType = pt_type_call_trinary(closureScope, PT_LC("hasvariabletype"), 1, &variableNameZv);
			if (UNEXPECTED(hasVariableType < 0)) return zv::Val();
			if (hasVariableType != PT_TRI_YES) {
				zval nullTypeZv;
				if (UNEXPECTED(!pt_null_type_new(&nullTypeZv))) return zv::Val();
				zv::Val nullType = zv::Val::adopt(nullTypeZv);
				zval holderZv;
				pt_holder_create(&holderZv, var.raw(), nullType.raw(), PT_TRI_YES);
				zv::Val holder = zv::Val::adopt(holderZv);
				expressionTypes.set(variableExprString.get(), zv::Val::copyOf(holder.ref()));
				nativeExpressionTypes.set(variableExprString.get(), std::move(holder));
				continue;
			}

			zv::Val variableType = pt_type_call(closureScope, PT_LC("getvariabletype"), 1, &variableNameZv);
			if (UNEXPECTED(variableType.isUndef())) return zv::Val();
			if (prevScope != NULL) {
				zv::Val prevVariableType = pt_type_call(Z_OBJ_P(prevScope), PT_LC("getvariabletype"), 1, &variableNameZv);
				if (UNEXPECTED(prevVariableType.isUndef())) return zv::Val();
				bool equal;
				if (UNEXPECTED(!typeEquals(variableType.raw(), prevVariableType.raw(), equal))) return zv::Val();
				if (!equal) {
					zv::Val united = unionTypes(variableType.raw(), prevVariableType.raw());
					if (UNEXPECTED(united.isUndef())) return zv::Val();
					variableType = generalizeType(united.raw(), prevVariableType.raw(), 0);
					if (UNEXPECTED(variableType.isUndef())) return zv::Val();
				}
			}

			zval holderZv;
			pt_holder_create(&holderZv, var.raw(), variableType.raw(), PT_TRI_YES);
			zv::Val holder = zv::Val::adopt(holderZv);
			expressionTypes.set(variableExprString.get(), zv::Val::copyOf(holder.ref()));
			nativeExpressionTypes.set(variableExprString.get(), std::move(holder));
		}

		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, zv::Val(std::move(expressionTypes)));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, zv::Val(std::move(nativeExpressionTypes)));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		return scopeFactoryCreate(a);
	}

	/* (twin 4839) */
	zv::Val processAlwaysIterableForeachScopeWithoutPollute(zend_object *finalScope)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		HashTable *finalExpressionTypes = otherTable(finalScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(finalExpressionTypes == NULL)) return zv::Val();
		zv::Val expressionTypes = lowerCertaintyOfNewVariables(finalExpressionTypes, Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()));
		if (UNEXPECTED(expressionTypes.isUndef())) return zv::Val();

		if (UNEXPECTED(!requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) return zv::Val();
		HashTable *finalNativeTypes = otherTable(finalScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(finalNativeTypes == NULL)) return zv::Val();
		zv::Val nativeTypes = lowerCertaintyOfNewVariables(finalNativeTypes, Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()));
		if (UNEXPECTED(nativeTypes.isUndef())) return zv::Val();

		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, std::move(expressionTypes));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, std::move(nativeTypes));
		HashTable *finalConditional = otherTable(finalScope, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		if (UNEXPECTED(finalConditional == NULL || !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return zv::Val();
		PT_MS_ARG_CREATE(a, CreateArgs::CONDITIONAL_EXPRESSIONS, pt_scope_ops_intersect_conditional_expressions(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()), finalConditional));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		return scopeFactoryCreate(a);
	}

	/* (twin lowerCertaintyOfNewVariables()) */
	static zv::Val lowerCertaintyOfNewVariables(HashTable *finalExpressionTypes, HashTable *originalExpressionTypes)
	{
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *virtualNodeCe = pt_class(PT_CLASS_VIRTUAL_NODE);
		if (UNEXPECTED(variableCe == NULL || virtualNodeCe == NULL)) return zv::Val();
		zv::Arr expressionTypes = zv::Arr::create(zend_hash_num_elements(finalExpressionTypes));
		for (auto entry : zv::TableRef(finalExpressionTypes)) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong index = entry.indexKey();
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			zval *original = pt_ht_find(originalExpressionTypes, key, index);
			zend_long certainty;
			if (original != NULL) {
				zend_long finalCertainty = holderCertainty(entry.value());
				zend_long originalCertainty = holderCertainty(zv::Ref(original));
				if (UNEXPECTED(finalCertainty < 0 || originalCertainty < 0)) return zv::Val();
				/* TrinaryLogic::and(): YES = 3, MAYBE = 1, NO = 0 */
				certainty = finalCertainty & originalCertainty;
			} else if (instanceof_function(expr.ref().asObject()->ce, variableCe) || instanceof_function(expr.ref().asObject()->ce, virtualNodeCe)) {
				certainty = PT_TRI_MAYBE;
			} else {
				continue;
			}
			zv::Val type = holderType(entry.value());
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			zval holderZv;
			pt_holder_create(&holderZv, expr.raw(), type.raw(), certainty);
			zend_long valueId = 0;
			if (UNEXPECTED(certainty == PT_TRI_YES && !holderValueId(entry.value(), valueId))) {
				zval_ptr_dtor(&holderZv);
				return zv::Val();
			}
			if (valueId != 0) {
				zv::Val holder = holderWithValueId(zv::Ref(&holderZv), valueId);
				zval_ptr_dtor(&holderZv);
				if (UNEXPECTED(holder.isUndef())) return zv::Val();
				holderZv = holder.take();
			}
			pt_ht_update(expressionTypes.table(), key, index, &holderZv);
		}

		return zv::Val(std::move(expressionTypes));
	}

	/* (twin 4893) */
	zv::Val generalizeWith(zend_object *otherScope, HashTable *writableVariableNames, zend_object *loopEntryScope = NULL)
	{
		zv::Val generalized = generalizeWithVariableState(otherScope, writableVariableNames, loopEntryScope);
		if (UNEXPECTED(generalized.isUndef())) return zv::Val();
		zend_object *generalizedObject = requireObject(generalized, "addTemplateArgumentConstraints");
		if (UNEXPECTED(generalizedObject == NULL)) return zv::Val();
		zv::Val constraints = pt_mutating_scope_get_template_argument_constraints(otherScope);
		if (UNEXPECTED(constraints.isUndef())) return zv::Val();
		return pt_mutating_scope_add_template_argument_constraints(generalizedObject, constraints.raw());
	}

	/* (twin forgetLoopWrittenVariables()) — every variable a loop that did
	 * not converge can write becomes mixed; writtenVariableNames NULL = the
	 * loop can write variables whose names are not known */
	zv::Val forgetLoopWrittenVariables(HashTable *writtenVariableNames)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		/* foreach ($this->expressionTypes ...) iterates a snapshot */
		zv::Val table = zv::Val::copyOf(slot(PT_MS_PROP_EXPRESSION_TYPES));
		zv::Val scope = zv::Val::copyOf(zv::Ref(thisZval()));
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(variableCe == NULL)) return zv::Val();
		for (auto entry : zv::TableRef(Z_ARRVAL_P(table.raw()))) {
			zv::Val expr = holderExpr(entry.value());
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			if (!expr.ref().isObject() || !instanceof_function(expr.ref().asObject()->ce, variableCe)) continue;
			zv::Ref name = nodeProp(expr.ref().asObject(), PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
			name = name.deref();
			if (!name.isString() || zend_string_equals_literal(name.asString(), "this")) continue;
			if (writtenVariableNames != NULL && zend_symtable_find(writtenVariableNames, name.asString()) == NULL) continue;
			zend_long certainty = holderCertainty(entry.value());
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			zv::Val mixed = newMixedType(false);
			if (UNEXPECTED(mixed.isUndef())) return zv::Val();
			zv::Val nativeMixed = newMixedType(false);
			if (UNEXPECTED(nativeMixed.isUndef())) return zv::Val();
			zend_object *scopeObject = requireObject(scope, "assignVariable");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			zv::Val next = pt_mutating_scope_assign_variable(scopeObject, name.asString(), mixed.raw(), nativeMixed.raw(), pt_trinary_singleton(certainty));
			if (UNEXPECTED(next.isUndef())) return zv::Val();
			scope = std::move(next);
		}
		return scope;
	}

	/* (twin forgetChangedLoopVariables()) — the variables changed since
	 * previousScope become mixed, a changed one the loop never writes keeps
	 * its holder from previousScope; null = what changed is not a variable */
	zv::Val forgetChangedLoopVariables(zend_object *previousScope, HashTable *writtenVariableNames)
	{
		zv::Val changed = getChangedVariableNames(previousScope);
		if (UNEXPECTED(changed.isUndef())) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(changed.raw())) != 0) {
			zv::Val scope = zv::Val::copyOf(zv::Ref(thisZval()));
			if (writtenVariableNames != NULL) {
				HashTable *previousExpressionTypes = otherTable(previousScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
				if (UNEXPECTED(previousExpressionTypes == NULL)) return zv::Val();
				HashTable *previousNativeTypes = otherTable(previousScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
				if (UNEXPECTED(previousNativeTypes == NULL)) return zv::Val();
				/* snapshots: assignVariable() may call back into PHP */
				zv::Arr previous = zv::Arr::copyOfTable(previousExpressionTypes);
				zv::Arr previousNative = zv::Arr::copyOfTable(previousNativeTypes);
				zv::Arr names = zv::Arr::copyOfTable(Z_ARRVAL_P(changed.raw()));
				for (auto entry : zv::TableRef(names.table())) {
					zend_string *name = entry.stringKeyOrNull();
					zv::Str ownedName;
					if (name == NULL) {
						ownedName = zv::Str::adopt(zend_long_to_str((zend_long) entry.indexKey()));
						name = ownedName.get();
					}
					if (zend_symtable_find(writtenVariableNames, name) != NULL) continue;
					zv::Str exprString = zv::Str::adopt(zend_strpprintf(0, "$%s", ZSTR_VAL(name)));
					zval *holder = zend_symtable_find(previous.table(), exprString.get());
					zval *nativeHolder = zend_symtable_find(previousNative.table(), exprString.get());
					// nothing to keep, so it is forgotten like a written one
					if (holder == NULL || nativeHolder == NULL) continue;
					zend_symtable_del(Z_ARRVAL_P(changed.raw()), name);
					zv::Val type = holderType(zv::Ref(holder));
					if (UNEXPECTED(type.isUndef())) return zv::Val();
					zv::Val nativeType = holderType(zv::Ref(nativeHolder));
					if (UNEXPECTED(nativeType.isUndef())) return zv::Val();
					zend_long certainty = holderCertainty(zv::Ref(holder));
					if (UNEXPECTED(certainty < 0)) return zv::Val();
					zend_object *scopeObject = requireObject(scope, "assignVariable");
					if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
					zv::Val next = pt_mutating_scope_assign_variable(scopeObject, name, type.raw(), nativeType.raw(), pt_trinary_singleton(certainty));
					if (UNEXPECTED(next.isUndef())) return zv::Val();
					scope = std::move(next);
				}
			}
			if (zend_hash_num_elements(Z_ARRVAL_P(changed.raw())) == 0) return scope;
			zend_object *scopeObject = requireObject(scope, "forgetLoopWrittenVariables");
			if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
			return pt_mutating_scope_forget_loop_written_variables(scopeObject, changed.raw());
		}
		// a head no variable changed in converges at the next pass's entry check
		bool equal;
		if (UNEXPECTED(!equals(previousScope, equal))) return zv::Val();
		return equal ? zv::Val::copyOf(zv::Ref(thisZval())) : zv::Val::null();
	}

	/* private (twin getChangedVariableNames()) — the variables whose holder
	 * differs between the two scopes or exists in only one, in either flavour */
	zv::Val getChangedVariableNames(zend_object *otherScope)
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes") || !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) return zv::Val();
		HashTable *otherExpressionTypes = otherTable(otherScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(otherExpressionTypes == NULL)) return zv::Val();
		HashTable *otherNativeTypes = otherTable(otherScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(otherNativeTypes == NULL)) return zv::Val();
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(variableCe == NULL)) return zv::Val();
		/* snapshots: holderEquals() may call back into PHP */
		zv::Val ours = zv::Val::copyOf(slot(PT_MS_PROP_EXPRESSION_TYPES));
		zv::Val ourNative = zv::Val::copyOf(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES));
		zv::Arr theirs = zv::Arr::copyOfTable(otherExpressionTypes);
		zv::Arr theirNative = zv::Arr::copyOfTable(otherNativeTypes);
		zv::Arr names = zv::Arr::create(0);
		HashTable *pairs[4][2] = {
			{ Z_ARRVAL_P(ours.raw()), theirs.table() },
			{ theirs.table(), Z_ARRVAL_P(ours.raw()) },
			{ Z_ARRVAL_P(ourNative.raw()), theirNative.table() },
			{ theirNative.table(), Z_ARRVAL_P(ourNative.raw()) },
		};
		for (auto &pair : pairs) {
			for (auto entry : zv::TableRef(pair[0])) {
				zv::Val expr = holderExpr(entry.value());
				if (UNEXPECTED(expr.isUndef())) return zv::Val();
				if (!expr.ref().isObject() || !instanceof_function(expr.ref().asObject()->ce, variableCe)) continue;
				zv::Ref name = nodeProp(expr.ref().asObject(), PT_LC("name"));
				if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
				name = name.deref();
				if (!name.isString()) continue;
				zend_string *exprString = entry.stringKeyOrNull();
				zv::Str ownedKey;
				if (exprString == NULL) {
					ownedKey = zv::Str::adopt(zend_long_to_str((zend_long) entry.indexKey()));
					exprString = ownedKey.get();
				}
				zval *other = zend_symtable_find(pair[1], exprString);
				if (other != NULL) {
					bool equal;
					if (UNEXPECTED(!holderEquals(entry.value(), zv::Ref(other), equal))) return zv::Val();
					if (equal) continue;
				}
				zval trueValue;
				ZVAL_TRUE(&trueValue);
				zend_symtable_update(names.table(), name.asString(), &trueValue);
			}
		}
		return zv::Val(std::move(names));
	}

	/* private (twin 4901) */
	zv::Val generalizeWithVariableState(zend_object *otherScope, HashTable *writableVariableNames, zend_object *loopEntryScope)
	{
		HashTable *otherExpressionTypes = otherTable(otherScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(otherExpressionTypes == NULL || !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return zv::Val();
		HashTable *ourExpressionTypes = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw());

		zv::Arr writable;
		if (writableVariableNames != NULL) {
			/* a reference created before the loop lets the loop write a
			 * variable it does not name */
			writable = zv::Arr::copyOfTable(writableVariableNames);
			HashTable *tables[2] = { ourExpressionTypes, otherExpressionTypes };
			for (uint32_t i = 0; i < 2; i++) {
				for (auto entry : zv::TableRef(tables[i])) {
					zv::Val intertwinedExpr = holderExpr(entry.value());
					if (UNEXPECTED(intertwinedExpr.isUndef())) return zv::Val();
					bool isIntertwined;
					if (UNEXPECTED(!isInstance(intertwinedExpr.ref(), PT_CLASS_INTERTWINED_VAR, isIntertwined))) return zv::Val();
					if (!isIntertwined) continue;
					zend_object *intertwined = Z_OBJ_P(intertwinedExpr.raw());
					zv::Val variableName = pt_type_call(intertwined, PT_LC("getvariablename"), 0, NULL);
					if (UNEXPECTED(variableName.isUndef())) return zv::Val();
					zend_string *variableNameStr = zval_get_string(variableName.raw());
					writable.set(variableNameStr, zv::Val::boolean(true));
					zend_string_release(variableNameStr);
					zv::Val aliasedExprs[2];
					aliasedExprs[0] = pt_type_call(intertwined, PT_LC("getexpr"), 0, NULL);
					if (UNEXPECTED(aliasedExprs[0].isUndef())) return zv::Val();
					aliasedExprs[1] = pt_type_call(intertwined, PT_LC("getassignedexpr"), 0, NULL);
					if (UNEXPECTED(aliasedExprs[1].isUndef())) return zv::Val();
					for (uint32_t j = 0; j < 2; j++) {
						if (UNEXPECTED(Z_TYPE_P(aliasedExprs[j].raw()) != IS_OBJECT)) {
							zend_throw_error(NULL, "phpstan_turbo: an intertwined expression is not a node");
							return zv::Val();
						}
						zv::Val aliasedVariableName = pt_scope_ops_intertwined_ref_root_variable_name(Z_OBJ_P(aliasedExprs[j].raw()));
						if (UNEXPECTED(aliasedVariableName.isUndef())) return zv::Val();
						if (aliasedVariableName.isNull()) continue;
						zend_string *aliasedStr = zval_get_string(aliasedVariableName.raw());
						writable.set(aliasedStr, zv::Val::boolean(true));
						zend_string_release(aliasedStr);
					}
				}
			}
		}

		HashTable *writableTable = writableVariableNames == NULL ? NULL : writable.table();
		HashTable *entryExpressionTypes = NULL;
		HashTable *entryNativeTypes = NULL;
		if (loopEntryScope != NULL) {
			entryExpressionTypes = otherTable(loopEntryScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
			if (UNEXPECTED(entryExpressionTypes == NULL)) return zv::Val();
			entryNativeTypes = otherTable(loopEntryScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
			if (UNEXPECTED(entryNativeTypes == NULL)) return zv::Val();
		}
		zv::Arr joinedValueIds = zv::Arr::create(0);
		zv::Val variableTypeHolders = generalizeVariableTypeHolders(ourExpressionTypes, otherExpressionTypes, writableTable, entryExpressionTypes, joinedValueIds.table());
		if (UNEXPECTED(variableTypeHolders.isUndef())) return zv::Val();
		HashTable *otherNativeTypes = otherTable(otherScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(otherNativeTypes == NULL || !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) return zv::Val();
		zv::Val nativeTypes = generalizeVariableTypeHolders(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()), otherNativeTypes, writableTable, entryNativeTypes, joinedValueIds.table());
		if (UNEXPECTED(nativeTypes.isUndef())) return zv::Val();

		/* the holders of the new pass's state that the previous pass derived too, as the twin */
		HashTable *otherConditionalExpressions = otherTable(otherScope, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		if (UNEXPECTED(otherConditionalExpressions == NULL || !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return zv::Val();
		zv::Val keptConditionalExpressions = pt_scope_ops_intersect_conditional_expressions(otherConditionalExpressions, Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()));
		if (UNEXPECTED(keptConditionalExpressions.isUndef())) return zv::Val();
		zv::Val conditionalExpressions = withoutWidenedConditionalExpressions(Z_ARRVAL_P(keptConditionalExpressions.raw()), otherExpressionTypes, Z_ARRVAL_P(variableTypeHolders.raw()));
		if (UNEXPECTED(conditionalExpressions.isUndef())) return zv::Val();

		CreateArgs a;
		if (UNEXPECTED(!fillFromSlots(a))) return zv::Val();
		if (UNEXPECTED(!fillDispatched(a, true, false))) return zv::Val();
		a.setOwned(CreateArgs::EXPRESSION_TYPES, std::move(variableTypeHolders));
		a.setOwned(CreateArgs::NATIVE_EXPRESSION_TYPES, std::move(nativeTypes));
		a.setOwned(CreateArgs::CONDITIONAL_EXPRESSIONS, std::move(conditionalExpressions));
		a.setBool(CreateArgs::IN_FIRST_LEVEL_STATEMENT, slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT));
		a.setEmptyArray(CreateArgs::CURRENTLY_ASSIGNED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS);
		a.setEmptyArray(CreateArgs::IN_FUNCTION_CALLS_STACK);
		return scopeFactoryCreate(a);
	}

	/* whether the holder of a key differs between the two tables (absent on one
	 * side counts); false = pending exception */
	[[nodiscard]] static bool isWidenedHolder(zval *before, zval *after, bool &out)
	{
		if (before == after || (before != NULL && after != NULL && sameObject(zv::Ref(before), zv::Ref(after)))) {
			out = false;
			return true;
		}
		if (before == NULL || after == NULL) {
			out = true;
			return true;
		}
		bool equal;
		if (UNEXPECTED(!holderEquals(zv::Ref(before), zv::Ref(after), equal))) return false;
		out = !equal;
		return true;
	}

	/* private static (twin withoutWidenedConditionalExpressions()): the holders
	 * of the targets generalizing left unchanged; UNDEF = pending exception */
	static zv::Val withoutWidenedConditionalExpressions(HashTable *conditionalExpressions, HashTable *expressionTypes, HashTable *generalizedExpressionTypes)
	{
		zv::Arr result = zv::Arr::copyOfTable(conditionalExpressions);
		for (auto entry : zv::TableRef(conditionalExpressions)) {
			bool widened;
			if (UNEXPECTED(!isWidenedHolder(findByEntryKey(expressionTypes, entry), findByEntryKey(generalizedExpressionTypes, entry), widened))) return zv::Val();
			if (!widened) continue;
			result.separate();
			deleteByEntryKey(result.table(), entry);
		}
		return zv::Val::copyOf(zv::Ref(result.raw()));
	}

	/* private (twin 4961) */
	zv::Val generalizeVariableTypeHolders(HashTable *variableTypeHolders, HashTable *otherVariableTypeHolders, HashTable *writableVariableNames, HashTable *entryVariableTypeHolders, HashTable *joinedValueIds)
	{
		/* uksort(fn ($a, $b) => strlen($a) <=> strlen($b)) — PHP's sort is
		 * stable, so equal lengths keep their insertion order */
		struct SortedEntry
		{
			zend_string *key;
			zend_ulong index;
			zval *value;
			size_t length;
		};
		std::vector<SortedEntry> sorted;
		sorted.reserve(zend_hash_num_elements(variableTypeHolders));
		for (auto entry : zv::TableRef(variableTypeHolders)) {
			zend_string *key = entry.stringKeyOrNull();
			size_t length;
			if (key != NULL) {
				length = ZSTR_LEN(key);
			} else {
				zend_string *rendered = zend_long_to_str((zend_long) entry.indexKey());
				length = ZSTR_LEN(rendered);
				zend_string_release(rendered);
			}
			sorted.push_back({ key, entry.indexKey(), entry.value().deref().raw(), length });
		}
		std::stable_sort(sorted.begin(), sorted.end(), [](const SortedEntry &x, const SortedEntry &y) {
			return x.length < y.length;
		});

		zv::Arr generalizedExpressions = zv::Arr::create(0);
		zv::Arr newVariableTypeHolders = zv::Arr::create(0);
		zv::Ref exprPrinter = service(PT_MSS_EXPR_PRINTER);
		if (UNEXPECTED(!exprPrinter.isObject())) return uninitializedProperty("exprPrinter");
		for (const SortedEntry &entry : sorted) {
			zv::Str variableExprString = entryKey(entry.key, entry.index);
			zv::Val variableExpr = holderExpr(zv::Ref(entry.value));
			if (UNEXPECTED(variableExpr.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(variableExpr.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "phpstan_turbo: an expression type holder has no expression");
				return zv::Val();
			}
			zval *otherHolder = pt_ht_find(otherVariableTypeHolders, entry.key, entry.index);
			if (otherHolder == NULL || Z_TYPE_P(otherHolder) == IS_NULL) {
				bool invalidated = false;
				for (auto generalized : zv::TableRef(generalizedExpressions.table())) {
					zv::Str generalizedExprString = entryKey(generalized.stringKeyOrNull(), generalized.indexKey());
					bool failed = false;
					bool should = pt_scope_ops_should_invalidate_expression(
						thisZval(),
						exprPrinter.raw(),
						generalizedExprString.get(),
						generalized.value().deref().raw(),
						Z_OBJ_P(variableExpr.raw()),
						variableExprString.get(),
						false,
						NULL,
						false,
						NULL,
						&failed);
					if (UNEXPECTED(failed)) return zv::Val();
					if (!should) continue;
					invalidated = true;
					break;
				}
				/* an expression on a widened root that only this pass tracks
				 * would keep its precise type */
				if (invalidated) continue;

				zv::Val ownHolder = holderWithValueId(zv::Ref(entry.value), 0);
				if (UNEXPECTED(ownHolder.isUndef())) return zv::Val();
				newVariableTypeHolders.set(variableExprString.get(), std::move(ownHolder));
				continue;
			}

			{
				zend_class_entry *writeBaseCe = pt_class_loaded(PT_CLASS_OFFSET_WRITE_BASE_EXPR);
				if (UNEXPECTED(writeBaseCe == NULL && EG(exception) != NULL)) return zv::Val();
				if (writeBaseCe != NULL && instanceof_function(Z_OBJCE_P(variableExpr.raw()), writeBaseCe)) {
					zv::Val writeBaseType = holderType(zv::Ref(entry.value));
					zv::Val otherWriteBaseType = holderType(zv::Ref(otherHolder));
					if (UNEXPECTED(writeBaseType.isUndef() || otherWriteBaseType.isUndef())) return zv::Val();
					bool sameWriteBase;
					if (UNEXPECTED(!pt_type_op_bool(Z_OBJ_P(writeBaseType.raw()), PT_OP_EQUALS, 1, otherWriteBaseType.raw(), sameWriteBase))) return zv::Val();
					/* the container as it was at some point of a pass, widened apart
					 * from the container itself it would describe no point at all */
					if (!sameWriteBase) continue;
				}
			}

			bool byNarrowingOnly = false;
			if (writableVariableNames != NULL) {
				bool isVariable;
				if (UNEXPECTED(!isInstance(variableExpr.ref(), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
				if (isVariable) {
					zv::Ref name = nodeProp(Z_OBJ_P(variableExpr.raw()), PT_LC("name"));
					if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
					name = name.deref();
					if (name.isString() && zend_symtable_find(writableVariableNames, name.asString()) == NULL) {
						byNarrowingOnly = true;
					}
				}
			}

			zv::Val ourType = holderType(zv::Ref(entry.value));
			zv::Val theirType = holderType(zv::Ref(otherHolder));
			if (UNEXPECTED(ourType.isUndef() || theirType.isUndef())) return zv::Val();
			/* the loop does not write this variable, its types differ between
			 * passes only by narrowing */
			zv::Val entryType;
			if (!byNarrowingOnly && entryVariableTypeHolders != NULL) {
				zval *entryHolder = pt_ht_find(entryVariableTypeHolders, entry.key, entry.index);
				if (entryHolder != NULL && Z_TYPE_P(entryHolder) != IS_NULL) {
					entryType = holderType(zv::Ref(entryHolder));
					if (UNEXPECTED(entryType.isUndef())) return zv::Val();
				}
			}
			zv::Val generalizedType = byNarrowingOnly
				? unionTypes(ourType.raw(), theirType.raw())
				: generalizeType(ourType.raw(), theirType.raw(), 0, entryType.isUndef() ? NULL : entryType.raw());
			if (UNEXPECTED(generalizedType.isUndef())) return zv::Val();
			bool equal;
			if (UNEXPECTED(!typeEquals(generalizedType.raw(), ourType.raw(), equal))) return zv::Val();
			if (!equal) {
				generalizedExpressions.set(variableExprString.get(), zv::Val::copyOf(variableExpr.ref()));
			}
			zval holderZv;
			if (UNEXPECTED(!pt_holder_generalize(entry.value, zv::Ref(otherHolder).deref().raw(), generalizedType.raw(), &holderZv))) return zv::Val();
			zv::Val generalizedHolder = zv::Val::adopt(holderZv);
			zval joinedHolder;
			pt_holder_join_value_id(generalizedHolder.raw(), entry.value, zv::Ref(otherHolder).deref().raw(), joinedValueIds, &joinedHolder);
			newVariableTypeHolders.set(variableExprString.get(), zv::Val::adopt(joinedHolder));
		}

		return zv::Val(std::move(newVariableTypeHolders));
	}

	/* the 'a' / 'b' pair of type lists generalizeType() sorts its inputs
	 * into (the twin's `['a' => [], 'b' => []]`) */
	/* private (twin generalizeConstantFloats()) — constant floats widen
	 * like constant integers, NAN set aside; UNDEF = pending exception */
	zv::Val generalizeConstantFloats(HashTable *a, HashTable *b, double entryMin, double entryMax)
	{
		zv::Val constantFloatsA = unionOfList(a);
		if (UNEXPECTED(constantFloatsA.isUndef())) return zv::Val();
		zv::Val constantFloatsB = unionOfList(b);
		if (UNEXPECTED(constantFloatsB.isUndef())) return zv::Val();
		bool same;
		if (UNEXPECTED(!typeEquals(constantFloatsA.raw(), constantFloatsB.raw(), same))) return zv::Val();
		if (same) return constantFloatsA;

		bool hasNan = false;
		zv::Arr ordered[2] = { zv::Arr::create(0), zv::Arr::create(0) };
		HashTable *sides[2] = { a, b };
		for (int side = 0; side < 2; side++) {
			for (auto entry : zv::TableRef(sides[side])) {
				double value;
				if (UNEXPECTED(!pt_constant_float_get_value(entry.value().deref().asObject(), value))) return zv::Val();
				if (std::isnan(value)) {
					hasNan = true;
					continue;
				}
				ordered[side].push(entry.value().deref());
			}
		}

		zv::Val result;
		if (zend_hash_num_elements(ordered[0].table()) == 0 || zend_hash_num_elements(ordered[1].table()) == 0) {
			result = unionOfLists(ordered[0].table(), ordered[1].table());
		} else {
			double min = HUGE_VAL, max = -HUGE_VAL;
			for (auto entry : zv::TableRef(ordered[0].table())) {
				double value;
				if (UNEXPECTED(!pt_constant_float_get_value(entry.value().deref().asObject(), value))) return zv::Val();
				if (value < min) min = value;
				if (value > max) max = value;
			}
			double newMin = min, newMax = max;
			for (auto entry : zv::TableRef(ordered[1].table())) {
				double value;
				if (UNEXPECTED(!pt_constant_float_get_value(entry.value().deref().asObject(), value))) return zv::Val();
				if (value < newMin) newMin = value;
				if (value > newMax) newMax = value;
			}

			bool gotGreater = newMax > std::max(max, entryMax);
			bool gotSmaller = newMin < std::min(min, entryMin);
			if (gotGreater && gotSmaller) {
				result = newFloatType();
			} else if (gotGreater) {
				result = pt_float_range_from_interval(newMin, HUGE_VAL);
			} else if (gotSmaller) {
				result = pt_float_range_from_interval(-HUGE_VAL, newMax);
			} else {
				result = unionOfLists(ordered[0].table(), ordered[1].table());
			}
		}
		if (UNEXPECTED(result.isUndef())) return zv::Val();

		if (!hasNan) return result;
		zv::Val nan = pt_type_new_constant_float(std::numeric_limits<double>::quiet_NaN());
		if (UNEXPECTED(nan.isUndef())) return zv::Val();
		return unionTypes(result.raw(), nan.raw());
	}

	struct GeneralizeBucket
	{
		zv::Arr list[2];

		GeneralizeBucket()
		{
			list[0] = zv::Arr::create(0);
			list[1] = zv::Arr::create(0);
		}

		HashTable *table(int side) { return list[side].table(); }
		uint32_t count(int side) { return zend_hash_num_elements(list[side].table()); }
	};

	/* $type->getArraySize()->getGreaterOrEqualType($this->phpVersion)->isSuperTypeOf($other->getArraySize())->yes();
	 * false = pending exception */
	[[nodiscard]] bool arraySizeGreaterOrEqual(zval *type, zval *other, bool &out)
	{
		zv::Val size = pt_type_call(Z_OBJ_P(type), PT_LC("getarraysize"), 0, NULL);
		if (UNEXPECTED(size.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(size.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function getGreaterOrEqualType() on %s", zend_zval_value_name(size.raw()));
			return false;
		}
		zv::Ref phpVersion = service(PT_MSS_PHP_VERSION);
		if (UNEXPECTED(!phpVersion.isObject())) {
			(void) uninitializedProperty("phpVersion");
			return false;
		}
		zv::Val greaterOrEqual = pt_type_call(Z_OBJ_P(size.raw()), PT_LC("getgreaterorequaltype"), 1, phpVersion.raw());
		if (UNEXPECTED(greaterOrEqual.isUndef())) return false;
		zv::Val otherSize = pt_type_call(Z_OBJ_P(other), PT_LC("getarraysize"), 0, NULL);
		if (UNEXPECTED(otherSize.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(greaterOrEqual.raw()) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function isSuperTypeOf() on %s", zend_zval_value_name(greaterOrEqual.raw()));
			return false;
		}
		return isSuperTypeOfYes(Z_OBJ_P(greaterOrEqual.raw()), otherSize.raw(), out);
	}

	/* private flattenUnionForGeneralization(): a union's members, flattened
	 * recursively, any other type as the only element — the shapes stay
	 * whole (TypeUtils::flattenTypes() would expand optional keys into every
	 * variant only for generalizeType() to merge them back); false = pending
	 * exception */
	[[nodiscard]] static bool flattenUnionForGeneralization(zval *type, zv::Arr &out)
	{
		if (Z_TYPE_P(type) != IS_OBJECT || !instanceof_function(Z_OBJCE_P(type), pt_ce_union_type)) {
			out.push(zv::Ref(type));
			return true;
		}
		zv::Val innerTypes = pt_type_call(Z_OBJ_P(type), PT_LC("gettypes"), 0, NULL);
		if (UNEXPECTED(innerTypes.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(innerTypes.raw()) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: UnionType::getTypes() did not answer with an array");
			return false;
		}
		for (auto entry : zv::TableRef(Z_ARRVAL_P(innerTypes.raw()))) {
			if (UNEXPECTED(!flattenUnionForGeneralization(entry.value().deref().raw(), out))) return false;
		}
		return true;
	}

	/* private (twin 5011) */
	/* $entryType: the type at the loop's entry, NULL for none — a number
	 * bound only moves when it leaves the loop head (see the twin) */
	/* private static (twin pairShapes()): each shape of $a with the shape of
	 * $b that has the same required keys, or, among several such shapes, with
	 * the only one that holds it; out = null when not every shape on both
	 * sides has exactly one partner; false = pending exception */
	[[nodiscard]] static bool pairShapes(zval *a, zval *b, zv::Val &out)
	{
		out = zv::Val::null();
		zv::Val aShapes = pt_type_op(Z_OBJ_P(a), PT_OP_GET_CONSTANT_ARRAYS, 0, NULL);
		if (UNEXPECTED(aShapes.isUndef())) return false;
		zv::Val bShapes = pt_type_op(Z_OBJ_P(b), PT_OP_GET_CONSTANT_ARRAYS, 0, NULL);
		if (UNEXPECTED(bShapes.isUndef())) return false;
		if (UNEXPECTED(!aShapes.ref().isArray() || !bShapes.ref().isArray())) {
			pt_throw_should_not_happen();
			return false;
		}
		uint32_t aCount = zend_hash_num_elements(Z_ARRVAL_P(aShapes.raw()));
		if (aCount < 2 || aCount != zend_hash_num_elements(Z_ARRVAL_P(bShapes.raw()))) return true;

		std::vector<zval *> bShapeList;
		std::vector<std::string> bSignatures;
		std::vector<bool> bTaken;
		for (auto entry : zv::TableRef(Z_ARRVAL_P(bShapes.raw()))) {
			zval *bShape = entry.value().deref().raw();
			std::string signature;
			if (UNEXPECTED(!getRequiredKeysSignature(bShape, signature))) return false;
			bShapeList.push_back(bShape);
			bSignatures.push_back(std::move(signature));
			bTaken.push_back(false);
		}

		zv::Arr pairs = zv::Arr::create(aCount);
		for (auto entry : zv::TableRef(Z_ARRVAL_P(aShapes.raw()))) {
			zval *aShape = entry.value().deref().raw();
			std::string signature;
			if (UNEXPECTED(!getRequiredKeysSignature(aShape, signature))) return false;
			std::vector<size_t> candidates;
			for (size_t i = 0; i < bSignatures.size(); i++) {
				if (!bTaken[i] && bSignatures[i] == signature) candidates.push_back(i);
			}
			if (candidates.size() > 1) {
				std::vector<size_t> holding;
				for (size_t i : candidates) {
					bool holds;
					if (UNEXPECTED(!isSuperTypeOfYes(Z_OBJ_P(bShapeList[i]), aShape, holds))) return false;
					if (holds) holding.push_back(i);
				}
				candidates = std::move(holding);
			}
			if (candidates.size() != 1) return true;
			zv::Arr pair = zv::Arr::create(2);
			pair.push(zv::Val::copyOf(zv::Ref(aShape)));
			pair.push(zv::Val::copyOf(zv::Ref(bShapeList[candidates[0]])));
			pairs.push(zv::Val(std::move(pair)));
			bTaken[candidates[0]] = true;
		}

		out = zv::Val(std::move(pairs));
		return true;
	}

	/* private static (twin getRequiredKeysSignature()); false = pending exception */
	[[nodiscard]] static bool getRequiredKeysSignature(zval *shape, std::string &out)
	{
		zv::Val keyTypes = pt_type_call(Z_OBJ_P(shape), PT_LC("getkeytypes"), 0, NULL);
		if (UNEXPECTED(keyTypes.isUndef())) return false;
		if (UNEXPECTED(!keyTypes.ref().isArray())) {
			pt_throw_should_not_happen();
			return false;
		}
		std::vector<std::string> keys;
		for (auto entry : zv::TableRef(Z_ARRVAL_P(keyTypes.raw()))) {
			zval index;
			ZVAL_LONG(&index, (zend_long) entry.indexKey());
			zv::Val optional = pt_type_call(Z_OBJ_P(shape), PT_LC("isoptionalkey"), 1, &index);
			if (UNEXPECTED(optional.isUndef())) return false;
			if (zend_is_true(optional.raw())) continue;
			zval *keyType = entry.value().deref().raw();
			zv::Val value = pt_type_call(Z_OBJ_P(keyType), PT_LC("getvalue"), 0, NULL);
			if (UNEXPECTED(value.isUndef())) return false;
			bool isInteger = pt_ce_constant_integer_type != NULL && instanceof_function(Z_OBJCE_P(keyType), pt_ce_constant_integer_type);
			zend_string *valueString = zval_get_string(value.raw());
			std::string key = isInteger ? "i:" : "s:";
			key.append(ZSTR_VAL(valueString), ZSTR_LEN(valueString));
			zend_string_release(valueString);
			keys.push_back(std::move(key));
		}
		std::sort(keys.begin(), keys.end());
		out.clear();
		for (size_t i = 0; i < keys.size(); i++) {
			if (i > 0) out.push_back('\0');
			out.append(keys[i]);
		}
		return true;
	}

	/* (twin generalizeShapesKeyByKey()) two shapes, or unions of shapes,
	 * widened offset by offset into one shape; whether a value nests deeper
	 * in every pass is judged by the offset in $allA and $allB; UNDEF =
	 * pending exception */
	zv::Val generalizeShapesKeyByKey(zval *a, zval *b, zend_long depth, zval *allA, zval *allB)
	{
		zv::Val builder = pt_constant_array_type_builder_create_empty();
		if (UNEXPECTED(builder.isUndef())) return zv::Val();
		zv::Val keyTypeA = pt_type_op(Z_OBJ_P(a), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
		if (UNEXPECTED(keyTypeA.isUndef())) return zv::Val();
		zv::Val keyTypeB = pt_type_op(Z_OBJ_P(b), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
		if (UNEXPECTED(keyTypeB.isUndef())) return zv::Val();
		zv::Val keyTypes = unionTypes(keyTypeA.raw(), keyTypeB.raw());
		if (UNEXPECTED(keyTypes.isUndef())) return zv::Val();
		zv::Val flattenedKeys = pt_type_utils_flatten_types(keyTypes.raw());
		if (UNEXPECTED(flattenedKeys.isUndef() || Z_TYPE_P(flattenedKeys.raw()) != IS_ARRAY)) return zv::Val();

		/* the shape keeps the key order of the two shapes it widens when they list the same keys in it; keys
		 * only one of them lists can be added in any order by the passes of a loop */
		zv::Val aShapes = pt_type_op(Z_OBJ_P(a), PT_OP_GET_CONSTANT_ARRAYS, 0, NULL);
		if (UNEXPECTED(aShapes.isUndef() || Z_TYPE_P(aShapes.raw()) != IS_ARRAY)) return zv::Val();
		zv::Val bShapes = pt_type_op(Z_OBJ_P(b), PT_OP_GET_CONSTANT_ARRAYS, 0, NULL);
		if (UNEXPECTED(bShapes.isUndef() || Z_TYPE_P(bShapes.raw()) != IS_ARRAY)) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(aShapes.raw())) == 1 && zend_hash_num_elements(Z_ARRVAL_P(bShapes.raw())) == 1) {
			zval *aShape = zend_hash_index_find(Z_ARRVAL_P(aShapes.raw()), 0);
			zval *bShape = zend_hash_index_find(Z_ARRVAL_P(bShapes.raw()), 0);
			if (UNEXPECTED(aShape == NULL || bShape == NULL)) return zv::Val();
			zv::Args mergedArgs{bShape};
			zv::Val mergedKeyTypes = pt_type_call(Z_OBJ_P(aShape), PT_LC("getkeytypesinmergedorderwith"), 1, mergedArgs);
			if (UNEXPECTED(mergedKeyTypes.isUndef())) return zv::Val();
			zv::Val aKeyTypes = pt_type_call(Z_OBJ_P(aShape), PT_LC("getkeytypes"), 0, NULL);
			if (UNEXPECTED(aKeyTypes.isUndef() || Z_TYPE_P(aKeyTypes.raw()) != IS_ARRAY)) return zv::Val();
			zv::Val bKeyTypes = pt_type_call(Z_OBJ_P(bShape), PT_LC("getkeytypes"), 0, NULL);
			if (UNEXPECTED(bKeyTypes.isUndef() || Z_TYPE_P(bKeyTypes.raw()) != IS_ARRAY)) return zv::Val();
			if (
				Z_TYPE_P(mergedKeyTypes.raw()) == IS_ARRAY
				&& zend_hash_num_elements(Z_ARRVAL_P(mergedKeyTypes.raw())) == zend_hash_num_elements(Z_ARRVAL_P(flattenedKeys.raw()))
				&& zend_hash_num_elements(Z_ARRVAL_P(mergedKeyTypes.raw())) == zend_hash_num_elements(Z_ARRVAL_P(aKeyTypes.raw()))
				&& zend_hash_num_elements(Z_ARRVAL_P(mergedKeyTypes.raw())) == zend_hash_num_elements(Z_ARRVAL_P(bKeyTypes.raw()))
			) {
				flattenedKeys = std::move(mergedKeyTypes);
				if (UNEXPECTED(!pt_constant_array_type_builder_make_key_order_known(builder.raw()))) return zv::Val();
			}
		}

		for (auto keyEntry : zv::TableRef(Z_ARRVAL_P(flattenedKeys.raw()))) {
			zv::Ref keyType = keyEntry.value().deref();
			zend_long hasA = typeOpTrinary(Z_OBJ_P(a), PT_OP_HAS_OFFSET_VALUE_TYPE, 1, keyType.raw());
			if (UNEXPECTED(hasA < 0)) return zv::Val();
			zend_long hasB = typeOpTrinary(Z_OBJ_P(b), PT_OP_HAS_OFFSET_VALUE_TYPE, 1, keyType.raw());
			if (UNEXPECTED(hasB < 0)) return zv::Val();
			/* !$hasA->and($hasB)->negate()->no() — negate()->no() holds
			 * exactly when the and() is Yes */
			bool optional = (hasA & hasB) != PT_TRI_YES;
			if (hasA == PT_TRI_NO || hasB == PT_TRI_NO) {
				zval *present = hasA == PT_TRI_NO ? b : a;
				zv::Val value = pt_type_op(Z_OBJ_P(present), PT_OP_GET_OFFSET_VALUE_TYPE, 1, keyType.raw());
				if (UNEXPECTED(value.isUndef())) return zv::Val();
				if (UNEXPECTED(!pt_constant_array_type_builder_set_offset_value_type(builder.raw(), keyType.raw(), value.raw(), true))) {
					return zv::Val();
				}
				continue;
			}

			zv::Val valueA = pt_type_op(Z_OBJ_P(a), PT_OP_GET_OFFSET_VALUE_TYPE, 1, keyType.raw());
			if (UNEXPECTED(valueA.isUndef())) return zv::Val();
			zv::Val valueB = pt_type_op(Z_OBJ_P(b), PT_OP_GET_OFFSET_VALUE_TYPE, 1, keyType.raw());
			if (UNEXPECTED(valueB.isUndef())) return zv::Val();
			zv::Val allValueA = pt_type_op(Z_OBJ_P(allA), PT_OP_GET_OFFSET_VALUE_TYPE, 1, keyType.raw());
			if (UNEXPECTED(allValueA.isUndef())) return zv::Val();
			zv::Val allValueB = pt_type_op(Z_OBJ_P(allB), PT_OP_GET_OFFSET_VALUE_TYPE, 1, keyType.raw());
			if (UNEXPECTED(allValueB.isUndef())) return zv::Val();
			zend_long aDepth, bDepth;
			if (UNEXPECTED(!getArrayDepth(allValueA.raw(), aDepth) || !getArrayDepth(allValueB.raw(), bDepth))) return zv::Val();
			aDepth += depth;
			bDepth += depth;
			zv::Val generalizedValue;
			/* a value nested deeper in every pass, like `$x = [$x]`, would
			 * otherwise keep growing until the loop runs out of passes */
			if ((aDepth > PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT || bDepth > PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT) && aDepth != bDepth) {
				zval mixedZv;
				if (UNEXPECTED(!pt_mixed_type_new(&mixedZv))) return zv::Val();
				generalizedValue = zv::Val::adopt(mixedZv);
			} else {
				generalizedValue = generalizeType(valueA.raw(), valueB.raw(), depth + 1);
				if (UNEXPECTED(generalizedValue.isUndef())) return zv::Val();
			}
			if (UNEXPECTED(!pt_constant_array_type_builder_set_offset_value_type(builder.raw(), keyType.raw(), generalizedValue.raw(), optional))) {
				return zv::Val();
			}
		}

		return pt_constant_array_type_builder_get_array(builder.raw());
	}

	zv::Val generalizeType(zval *a, zval *b, zend_long depth, zval *entryType = NULL)
	{
		bool equal;
		if (UNEXPECTED(!typeEquals(a, b, equal))) return zv::Val();
		if (equal) return zv::Val::copyOf(zv::Ref(a));

		if (Z_TYPE_P(service(PT_MSS_RECURSIVE_LOOP_TYPES).raw()) == IS_TRUE) {
			/* a type that contains itself already holds what the next pass nests in it */
			zend_class_entry *recursiveType = pt_class_loaded(PT_CLASS_RECURSIVE_TYPE);
			if (UNEXPECTED(recursiveType == NULL && EG(exception) != NULL)) return zv::Val();
			if (recursiveType != NULL && zv::Ref(a).instanceOf(recursiveType)) {
				bool holds;
				if (UNEXPECTED(!isSuperTypeOfYes(Z_OBJ_P(a), b, holds))) return zv::Val();
				if (holds) return zv::Val::copyOf(zv::Ref(a));
			}

			/* $recursiveType = RecursiveType::fromRepetition($a, $b): a value the loop
			 * nests in itself on every pass contains itself */
			static pt_method_site fromRepetitionSite;
			zv::Args argv{a, b};
			zv::Val recursive = pt_call_static_cached(fromRepetitionSite, PT_CLASS_RECURSIVE_TYPE, PT_LC("fromrepetition"), 2, argv);
			if (UNEXPECTED(recursive.isUndef())) return zv::Val();
			if (Z_TYPE_P(recursive.raw()) != IS_NULL) return recursive;

			/* nested loops each nest it in their own shape, which would end in mixed
			 * below the depth limit: RecursiveType::fromNestedShapes($a, $b) */
			zend_long aDepth, bDepth;
			if (UNEXPECTED(!getArrayDepth(a, aDepth) || !getArrayDepth(b, bDepth))) return zv::Val();
			if (aDepth + depth > PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT || bDepth + depth > PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT) {
				static pt_method_site fromNestedShapesSite;
				zv::Val nested = pt_call_static_cached(fromNestedShapesSite, PT_CLASS_RECURSIVE_TYPE, PT_LC("fromnestedshapes"), 2, argv);
				if (UNEXPECTED(nested.isUndef())) return zv::Val();
				if (Z_TYPE_P(nested.raw()) != IS_NULL) return nested;
			}
		}

		/* Track whether either input carries a BenevolentUnion so the result
		 * can be re-wrapped at the end (see the twin's comment) */
		bool wrapBenevolent = zv::Ref(a).instanceOf(pt_ce_benevolent_union_type) || zv::Ref(b).instanceOf(pt_ce_benevolent_union_type);

		GeneralizeBucket constantIntegers, constantFloats, constantBooleans, constantStrings, constantArrays, generalArrays, integerRanges, floatRanges;
		zv::Arr otherTypes = zv::Arr::create(0);

		/* not loaded yet: no member is one */
		zend_class_entry *recursiveTypeClass = NULL;
		if (Z_TYPE_P(service(PT_MSS_RECURSIVE_LOOP_TYPES).raw()) == IS_TRUE) {
			recursiveTypeClass = pt_class_loaded(PT_CLASS_RECURSIVE_TYPE);
			if (UNEXPECTED(recursiveTypeClass == NULL && EG(exception) != NULL)) return zv::Val();
		}

		for (int side = 0; side < 2; side++) {
			zv::Arr flattenedTypes = zv::Arr::create(4);
			if (UNEXPECTED(!flattenUnionForGeneralization(side == 0 ? a : b, flattenedTypes))) return zv::Val();
			zv::Val flattened(std::move(flattenedTypes));
			for (auto entry : zv::TableRef(Z_ARRVAL_P(flattened.raw()))) {
				zv::Ref type = entry.value().deref();
				if (UNEXPECTED(!type.isObject())) {
					zend_throw_error(NULL, "phpstan_turbo: a flattened type is not a Type");
					return zv::Val();
				}
				zend_class_entry *ce = type.asObject()->ce;
				/* widened part by part, a type that contains itself would be unfolded without end */
				if (recursiveTypeClass != NULL && instanceof_function(ce, recursiveTypeClass)) {
					otherTypes.push(type);
					continue;
				}
				if (instanceof_function(ce, pt_ce_constant_integer_type)) {
					constantIntegers.list[side].push(type);
					continue;
				}
				if (instanceof_function(ce, pt_ce_constant_float_type)) {
					constantFloats.list[side].push(type);
					continue;
				}
				if (instanceof_function(ce, pt_ce_constant_boolean_type)) {
					constantBooleans.list[side].push(type);
					continue;
				}
				if (instanceof_function(ce, pt_ce_constant_string_type)) {
					constantStrings.list[side].push(type);
					continue;
				}
				zend_long isConstantArray = typeOpTrinary(type.asObject(), PT_OP_IS_CONSTANT_ARRAY, 0, NULL);
				if (UNEXPECTED(isConstantArray < 0)) return zv::Val();
				if (isConstantArray == PT_TRI_YES) {
					constantArrays.list[side].push(type);
					continue;
				}
				zend_long isArray = typeOpTrinary(type.asObject(), PT_OP_IS_ARRAY, 0, NULL);
				if (UNEXPECTED(isArray < 0)) return zv::Val();
				if (isArray == PT_TRI_YES) {
					generalArrays.list[side].push(type);
					continue;
				}
				if (instanceof_function(ce, pt_ce_integer_range_type)) {
					integerRanges.list[side].push(type);
					continue;
				}
				if (instanceof_function(ce, pt_ce_float_range_type)) {
					floatRanges.list[side].push(type);
					continue;
				}

				otherTypes.push(type);
			}
		}

		/* a value the previous pass already widened is compared with the new
		 * pass's constants as a whole, so a literal set cannot keep growing
		 * next to the general type each pass; the arrays of a side that holds
		 * a general array next to its shapes are generalized together too */
		if (generalArrays.count(0) > 0) {
			for (auto entry : zv::TableRef(constantArrays.table(0))) generalArrays.list[0].push(entry.value().deref());
			for (auto entry : zv::TableRef(constantArrays.table(1))) generalArrays.list[1].push(entry.value().deref());
			constantArrays.list[0] = zv::Arr::create(0);
			constantArrays.list[1] = zv::Arr::create(0);
		}
		if (constantIntegers.count(0) == 0 && integerRanges.count(0) > 0) {
			for (auto entry : zv::TableRef(constantIntegers.table(1))) integerRanges.list[1].push(entry.value().deref());
			constantIntegers.list[1] = zv::Arr::create(0);
		}

		/* the empty array stays apart from the shapes both sides have (see the
		 * twin's comment) */
		zv::Arr emptyArrays = zv::Arr::create(0);
		bool splitEmptyArrays = true;
		for (int side = 0; side < 2; side++) {
			bool hasNonEmptyShape = false;
			for (auto entry : zv::TableRef(constantArrays.table(side))) {
				zend_long isIterableAtLeastOnce = typeOpTrinary(entry.value().deref().asObject(), PT_OP_IS_ITERABLE_AT_LEAST_ONCE, 0, NULL);
				if (UNEXPECTED(isIterableAtLeastOnce < 0)) return zv::Val();
				splitEmptyArrays = splitEmptyArrays && isIterableAtLeastOnce != PT_TRI_MAYBE;
				hasNonEmptyShape = hasNonEmptyShape || isIterableAtLeastOnce == PT_TRI_YES;
			}
			splitEmptyArrays = splitEmptyArrays && hasNonEmptyShape;
		}
		for (int side = 0; splitEmptyArrays && side < 2; side++) {
			zv::Arr kept = zv::Arr::create(constantArrays.count(side));
			for (auto entry : zv::TableRef(constantArrays.table(side))) {
				zv::Ref type = entry.value().deref();
				zend_long isIterableAtLeastOnce = typeOpTrinary(type.asObject(), PT_OP_IS_ITERABLE_AT_LEAST_ONCE, 0, NULL);
				if (UNEXPECTED(isIterableAtLeastOnce < 0)) return zv::Val();
				if (isIterableAtLeastOnce == PT_TRI_NO) {
					emptyArrays.push(type);
				} else {
					kept.push(type);
				}
			}
			constantArrays.list[side] = std::move(kept);
		}

		zend_long entryIntegerMin = ZEND_LONG_MAX, entryIntegerMax = ZEND_LONG_MIN;
		double entryFloatMin = HUGE_VAL, entryFloatMax = -HUGE_VAL;
		if (entryType != NULL) {
			zv::Arr entryFlattened = zv::Arr::create(4);
			if (UNEXPECTED(!flattenUnionForGeneralization(entryType, entryFlattened))) return zv::Val();
			for (auto entry : zv::TableRef(entryFlattened.table())) {
				zv::Ref type = entry.value().deref();
				if (!type.isObject()) continue;
				zend_class_entry *ce = type.asObject()->ce;
				if (instanceof_function(ce, pt_ce_constant_integer_type)) {
					zend_long value;
					if (UNEXPECTED(!pt_constant_integer_get_value(type.asObject(), value))) return zv::Val();
					entryIntegerMin = std::min(entryIntegerMin, value);
					entryIntegerMax = std::max(entryIntegerMax, value);
				} else if (instanceof_function(ce, pt_ce_integer_range_type)) {
					zend_long rangeMin, rangeMax;
					if (UNEXPECTED(!rangeBounds(type.asObject(), rangeMin, rangeMax))) return zv::Val();
					entryIntegerMin = std::min(entryIntegerMin, rangeMin);
					entryIntegerMax = std::max(entryIntegerMax, rangeMax);
				} else if (instanceof_function(ce, pt_ce_constant_float_type)) {
					double value;
					if (UNEXPECTED(!pt_constant_float_get_value(type.asObject(), value))) return zv::Val();
					if (std::isnan(value)) continue;
					entryFloatMin = std::min(entryFloatMin, value);
					entryFloatMax = std::max(entryFloatMax, value);
				} else if (instanceof_function(ce, pt_ce_float_range_type)) {
					double rangeMin, rangeMax;
					if (UNEXPECTED(!pt_float_range_bounds(type.asObject(), rangeMin, rangeMax))) return zv::Val();
					entryFloatMin = std::min(entryFloatMin, rangeMin);
					entryFloatMax = std::max(entryFloatMax, rangeMax);
				}
			}
		}

		zv::Arr resultTypes = zv::Arr::create(0);
		GeneralizeBucket *scalarBuckets[2] = { &constantBooleans, &constantStrings };
		for (uint32_t i = 0; i < 2; i++) {
			GeneralizeBucket &bucket = *scalarBuckets[i];
			if (bucket.count(0) == 0) {
				if (bucket.count(1) > 0) {
					zv::Val united = unionOfList(bucket.table(1));
					if (UNEXPECTED(united.isUndef())) return zv::Val();
					resultTypes.push(std::move(united));
				}
				continue;
			} else if (bucket.count(1) == 0) {
				zv::Val united = unionOfList(bucket.table(0));
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				resultTypes.push(std::move(united));
				continue;
			}

			zv::Val aTypes = unionOfList(bucket.table(0));
			if (UNEXPECTED(aTypes.isUndef())) return zv::Val();
			zv::Val bTypes = unionOfList(bucket.table(1));
			if (UNEXPECTED(bTypes.isUndef())) return zv::Val();
			bool sameTypes;
			if (UNEXPECTED(!typeEquals(aTypes.raw(), bTypes.raw(), sameTypes))) return zv::Val();
			if (sameTypes) {
				resultTypes.push(std::move(aTypes));
				continue;
			}

			zv::Val both = unionOfLists(bucket.table(0), bucket.table(1));
			if (UNEXPECTED(both.isUndef())) return zv::Val();
			zv::Val generalized = generalizeMoreSpecific(both.raw());
			if (UNEXPECTED(generalized.isUndef())) return zv::Val();
			resultTypes.push(std::move(generalized));
		}

		if (constantArrays.count(0) > 0) {
			if (constantArrays.count(1) == 0) {
				zv::Val united = unionOfList(constantArrays.table(0));
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				resultTypes.push(std::move(united));
			} else {
				zv::Val constantArraysA = unionOfList(constantArrays.table(0));
				if (UNEXPECTED(constantArraysA.isUndef())) return zv::Val();
				zv::Val constantArraysB = unionOfList(constantArrays.table(1));
				if (UNEXPECTED(constantArraysB.isUndef())) return zv::Val();
				zv::Val shapePairs;
				if (UNEXPECTED(!pairShapes(constantArraysA.raw(), constantArraysB.raw(), shapePairs))) return zv::Val();
				zv::Val keyTypeA = pt_type_op(Z_OBJ_P(constantArraysA.raw()), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
				if (UNEXPECTED(keyTypeA.isUndef())) return zv::Val();
				zv::Val keyTypeB = pt_type_op(Z_OBJ_P(constantArraysB.raw()), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
				if (UNEXPECTED(keyTypeB.isUndef())) return zv::Val();
				bool sameKeys;
				if (UNEXPECTED(!typeEquals(keyTypeA.raw(), keyTypeB.raw(), sameKeys))) return zv::Val();
				if (sameKeys) {
					bool sizeGreaterOrEqual = false;
					if (UNEXPECTED(!arraySizeGreaterOrEqual(constantArraysA.raw(), constantArraysB.raw(), sizeGreaterOrEqual))) return zv::Val();
					sameKeys = sizeGreaterOrEqual;
				}
				if (!shapePairs.isNull()) {
					/* shapes with different required keys describe different kinds
					 * of values; merged key by key, every key would become optional
					 * in all of them */
					for (auto pairEntry : zv::TableRef(Z_ARRVAL_P(shapePairs.raw()))) {
						HashTable *pair = Z_ARRVAL_P(pairEntry.value().deref().raw());
						/* the paired shapes may differ in their optional keys, while
						 * the unions they come from do not grow */
						zv::Val generalizedPair = sameKeys
							? generalizeShapesKeyByKey(zend_hash_index_find(pair, 0), zend_hash_index_find(pair, 1), depth, constantArraysA.raw(), constantArraysB.raw())
							: generalizeType(zend_hash_index_find(pair, 0), zend_hash_index_find(pair, 1), depth);
						if (UNEXPECTED(generalizedPair.isUndef())) return zv::Val();
						resultTypes.push(std::move(generalizedPair));
					}
				} else {
					if (sameKeys) {
						zv::Val resultArray = generalizeShapesKeyByKey(constantArraysA.raw(), constantArraysB.raw(), depth, constantArraysA.raw(), constantArraysB.raw());
						if (UNEXPECTED(resultArray.isUndef())) return zv::Val();
						resultTypes.push(std::move(resultArray));
					} else {
						/* Neither input has unsealed extra keys — see the twin's
						 * comment: keep the literal union instead of widening the
						 * keys and values. Shapes of unknown sealedness (isUnsealed
						 * maybe) are deliberately let through; only yes bails */
						bool noneUnsealed = true;
						for (uint32_t side = 0; side < 2 && noneUnsealed; side++) {
							for (auto checkEntry : zv::TableRef(constantArrays.table((int) side))) {
								zv::Val constantArrayInstances = pt_type_op(checkEntry.value().deref().asObject(), PT_OP_GET_CONSTANT_ARRAYS, 0, NULL);
								if (UNEXPECTED(constantArrayInstances.isUndef() || Z_TYPE_P(constantArrayInstances.raw()) != IS_ARRAY)) return zv::Val();
								for (auto instance : zv::TableRef(Z_ARRVAL_P(constantArrayInstances.raw()))) {
									zend_long isUnsealed = pt_type_call_trinary(instance.value().deref().asObject(), PT_LC("isunsealed"), 0, NULL);
									if (UNEXPECTED(isUnsealed < 0)) return zv::Val();
									if (isUnsealed == PT_TRI_YES) {
										noneUnsealed = false;
										break;
									}
								}
								if (!noneUnsealed) break;
							}
						}

						zv::Val valueTypeA = pt_type_op(Z_OBJ_P(constantArraysA.raw()), PT_OP_GET_ITERABLE_VALUE_TYPE, 0, NULL);
						if (UNEXPECTED(valueTypeA.isUndef())) return zv::Val();
						zv::Val valueTypeB = pt_type_op(Z_OBJ_P(constantArraysB.raw()), PT_OP_GET_ITERABLE_VALUE_TYPE, 0, NULL);
						if (UNEXPECTED(valueTypeB.isUndef())) return zv::Val();
						zv::Val resultKeyType, resultValueType;
						if (noneUnsealed) {
							resultKeyType = unionTypes(keyTypeA.raw(), keyTypeB.raw());
							if (UNEXPECTED(resultKeyType.isUndef())) return zv::Val();
							resultValueType = unionTypes(valueTypeA.raw(), valueTypeB.raw());
							if (UNEXPECTED(resultValueType.isUndef())) return zv::Val();
							zend_long isOversized = pt_type_call_trinary(Z_OBJ_P(resultValueType.raw()), PT_LC("isoversizedarray"), 0, NULL);
							if (UNEXPECTED(isOversized < 0)) return zv::Val();
							if (isOversized == PT_TRI_YES) {
								/* the literal value union outgrew the shape limit */
								zv::Val generalizedValue = generalizeType(valueTypeA.raw(), valueTypeB.raw(), depth + 1);
								if (UNEXPECTED(generalizedValue.isUndef())) return zv::Val();
								resultValueType = pt_type_combinator_union(1, generalizedValue.raw());
								if (UNEXPECTED(resultValueType.isUndef())) return zv::Val();
							}
						} else {
							zv::Val generalizedKey = generalizeType(keyTypeA.raw(), keyTypeB.raw(), depth + 1);
							if (UNEXPECTED(generalizedKey.isUndef())) return zv::Val();
							resultKeyType = pt_type_combinator_union(1, generalizedKey.raw());
							if (UNEXPECTED(resultKeyType.isUndef())) return zv::Val();
							zv::Val generalizedValue = generalizeType(valueTypeA.raw(), valueTypeB.raw(), depth + 1);
							if (UNEXPECTED(generalizedValue.isUndef())) return zv::Val();
							resultValueType = pt_type_combinator_union(1, generalizedValue.raw());
							if (UNEXPECTED(resultValueType.isUndef())) return zv::Val();
						}

						zval resultTypeZv;
						if (UNEXPECTED(!pt_array_type_new(&resultTypeZv, resultKeyType.raw(), resultValueType.raw()))) return zv::Val();
						zv::Val resultType = zv::Val::adopt(resultTypeZv);

						zv::Arr accessories = zv::Arr::create(2);
						zend_long iterableA = typeOpTrinary(Z_OBJ_P(constantArraysA.raw()), PT_OP_IS_ITERABLE_AT_LEAST_ONCE, 0, NULL);
						if (UNEXPECTED(iterableA < 0)) return zv::Val();
						bool nonEmpty = iterableA == PT_TRI_YES;
						if (nonEmpty) {
							zend_long iterableB = typeOpTrinary(Z_OBJ_P(constantArraysB.raw()), PT_OP_IS_ITERABLE_AT_LEAST_ONCE, 0, NULL);
							if (UNEXPECTED(iterableB < 0)) return zv::Val();
							nonEmpty = iterableB == PT_TRI_YES;
						}
						if (nonEmpty) {
							bool greaterOrEqual;
							if (UNEXPECTED(!arraySizeGreaterOrEqual(constantArraysA.raw(), constantArraysB.raw(), greaterOrEqual))) return zv::Val();
							nonEmpty = greaterOrEqual;
						}
						if (nonEmpty) {
							zval nonEmptyZv;
							if (UNEXPECTED(!pt_non_empty_array_type_new(&nonEmptyZv))) return zv::Val();
							accessories.push(zv::Val::adopt(nonEmptyZv));
						}
						zend_long listA = typeOpTrinary(Z_OBJ_P(constantArraysA.raw()), PT_OP_IS_LIST, 0, NULL);
						if (UNEXPECTED(listA < 0)) return zv::Val();
						if (listA == PT_TRI_YES) {
							zend_long listB = typeOpTrinary(Z_OBJ_P(constantArraysB.raw()), PT_OP_IS_LIST, 0, NULL);
							if (UNEXPECTED(listB < 0)) return zv::Val();
							if (listB == PT_TRI_YES) {
								zval listZv;
								if (UNEXPECTED(!pt_accessory_array_list_type_new(&listZv))) return zv::Val();
								accessories.push(zv::Val::adopt(listZv));
							}
						}

						if (zend_hash_num_elements(accessories.table()) == 0) {
							resultTypes.push(std::move(resultType));
						} else {
							zv::Val intersected = intersectWithAccessories(resultType.raw(), accessories.table());
							if (UNEXPECTED(intersected.isUndef())) return zv::Val();
							resultTypes.push(std::move(intersected));
						}
					}
				}
			}
		} else if (constantArrays.count(1) > 0) {
			zv::Val united = unionOfList(constantArrays.table(1));
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		}

		if (generalArrays.count(0) > 0) {
			if (generalArrays.count(1) == 0) {
				zv::Val united = unionOfList(generalArrays.table(0));
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				resultTypes.push(std::move(united));
			} else {
				zv::Val generalArraysA = unionOfList(generalArrays.table(0));
				if (UNEXPECTED(generalArraysA.isUndef())) return zv::Val();
				zv::Val generalArraysB = unionOfList(generalArrays.table(1));
				if (UNEXPECTED(generalArraysB.isUndef())) return zv::Val();
				zv::Val aValueType = pt_type_op(Z_OBJ_P(generalArraysA.raw()), PT_OP_GET_ITERABLE_VALUE_TYPE, 0, NULL);
				if (UNEXPECTED(aValueType.isUndef())) return zv::Val();
				zv::Val bValueType = pt_type_op(Z_OBJ_P(generalArraysB.raw()), PT_OP_GET_ITERABLE_VALUE_TYPE, 0, NULL);
				if (UNEXPECTED(bValueType.isUndef())) return zv::Val();
				bool nestedArrays;
				if (UNEXPECTED(!isNonConstantArray(aValueType.raw(), nestedArrays))) return zv::Val();
				if (nestedArrays && UNEXPECTED(!isNonConstantArray(bValueType.raw(), nestedArrays))) return zv::Val();
				if (nestedArrays) {
					zend_long aDepth, bDepth;
					if (UNEXPECTED(!getArrayDepth(aValueType.raw(), aDepth) || !getArrayDepth(bValueType.raw(), bDepth))) return zv::Val();
					aDepth += depth;
					bDepth += depth;
					if ((aDepth > PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT || bDepth > PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT) && aDepth != bDepth) {
						zval aMixed, bMixed;
						if (UNEXPECTED(!pt_mixed_type_new(&aMixed))) return zv::Val();
						aValueType = zv::Val::adopt(aMixed);
						if (UNEXPECTED(!pt_mixed_type_new(&bMixed))) return zv::Val();
						bValueType = zv::Val::adopt(bMixed);
					}
				}

				zv::Val keyTypeA = pt_type_op(Z_OBJ_P(generalArraysA.raw()), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
				if (UNEXPECTED(keyTypeA.isUndef())) return zv::Val();
				zv::Val keyTypeB = pt_type_op(Z_OBJ_P(generalArraysB.raw()), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
				if (UNEXPECTED(keyTypeB.isUndef())) return zv::Val();
				zv::Val generalizedKey = generalizeType(keyTypeA.raw(), keyTypeB.raw(), depth + 1);
				if (UNEXPECTED(generalizedKey.isUndef())) return zv::Val();
				zv::Val resultKeyType = pt_type_combinator_union(1, generalizedKey.raw());
				if (UNEXPECTED(resultKeyType.isUndef())) return zv::Val();
				zv::Val generalizedValue = generalizeType(aValueType.raw(), bValueType.raw(), depth + 1);
				if (UNEXPECTED(generalizedValue.isUndef())) return zv::Val();
				zv::Val resultValueType = pt_type_combinator_union(1, generalizedValue.raw());
				if (UNEXPECTED(resultValueType.isUndef())) return zv::Val();
				zval resultTypeZv;
				if (UNEXPECTED(!pt_array_type_new(&resultTypeZv, resultKeyType.raw(), resultValueType.raw()))) return zv::Val();
				zv::Val resultType = zv::Val::adopt(resultTypeZv);

				zv::Arr accessories = zv::Arr::create(3);
				bool both;
				if (UNEXPECTED(!bothYes(generalArraysA.raw(), generalArraysB.raw(), PT_OP_IS_ITERABLE_AT_LEAST_ONCE, both))) return zv::Val();
				if (both) {
					zval nonEmptyZv;
					if (UNEXPECTED(!pt_non_empty_array_type_new(&nonEmptyZv))) return zv::Val();
					accessories.push(zv::Val::adopt(nonEmptyZv));
				}
				if (UNEXPECTED(!bothYes(generalArraysA.raw(), generalArraysB.raw(), PT_OP_IS_LIST, both))) return zv::Val();
				if (both) {
					zval listZv;
					if (UNEXPECTED(!pt_accessory_array_list_type_new(&listZv))) return zv::Val();
					accessories.push(zv::Val::adopt(listZv));
				}
				zend_long oversizedA = pt_type_call_trinary(Z_OBJ_P(generalArraysA.raw()), PT_LC("isoversizedarray"), 0, NULL);
				if (UNEXPECTED(oversizedA < 0)) return zv::Val();
				if (oversizedA == PT_TRI_YES) {
					zend_long oversizedB = pt_type_call_trinary(Z_OBJ_P(generalArraysB.raw()), PT_LC("isoversizedarray"), 0, NULL);
					if (UNEXPECTED(oversizedB < 0)) return zv::Val();
					if (oversizedB == PT_TRI_YES) {
						zval oversizedZv;
						if (UNEXPECTED(!pt_oversized_array_type_new(&oversizedZv))) return zv::Val();
						accessories.push(zv::Val::adopt(oversizedZv));
					}
				}

				if (zend_hash_num_elements(accessories.table()) == 0) {
					resultTypes.push(std::move(resultType));
				} else {
					zv::Val intersected = intersectWithAccessories(resultType.raw(), accessories.table());
					if (UNEXPECTED(intersected.isUndef())) return zv::Val();
					resultTypes.push(std::move(intersected));
				}
			}
		} else if (generalArrays.count(1) > 0) {
			zv::Val united = unionOfList(generalArrays.table(1));
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		}

		if (constantFloats.count(0) > 0) {
			zv::Val united = constantFloats.count(1) == 0
				? unionOfList(constantFloats.table(0))
				: generalizeConstantFloats(constantFloats.table(0), constantFloats.table(1), entryFloatMin, entryFloatMax);
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		} else if (constantFloats.count(1) > 0) {
			zv::Val united = unionOfList(constantFloats.table(1));
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		}

		if (constantIntegers.count(0) > 0) {
			if (constantIntegers.count(1) == 0) {
				zv::Val united = unionOfList(constantIntegers.table(0));
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				resultTypes.push(std::move(united));
			} else {
				zv::Val constantIntegersA = unionOfList(constantIntegers.table(0));
				if (UNEXPECTED(constantIntegersA.isUndef())) return zv::Val();
				zv::Val constantIntegersB = unionOfList(constantIntegers.table(1));
				if (UNEXPECTED(constantIntegersB.isUndef())) return zv::Val();
				bool same;
				if (UNEXPECTED(!typeEquals(constantIntegersA.raw(), constantIntegersB.raw(), same))) return zv::Val();
				if (same) {
					resultTypes.push(std::move(constantIntegersA));
				} else {
					bool hasMin = false, hasMax = false;
					zend_long min = 0, max = 0;
					for (auto intEntry : zv::TableRef(constantIntegers.table(0))) {
						zend_long value;
						if (UNEXPECTED(!pt_constant_integer_get_value(intEntry.value().deref().asObject(), value))) return zv::Val();
						if (!hasMin || value < min) {
							min = value;
							hasMin = true;
						}
						if (hasMax && value <= max) continue;
						max = value;
						hasMax = true;
					}

					zend_long newMin = min, newMax = max;
					for (auto intEntry : zv::TableRef(constantIntegers.table(1))) {
						zend_long value;
						if (UNEXPECTED(!pt_constant_integer_get_value(intEntry.value().deref().asObject(), value))) return zv::Val();
						if (value > newMax) {
							newMax = value;
						}
						if (value >= newMin) continue;
						newMin = value;
					}

					bool gotGreater = newMax > std::max(max, entryIntegerMax);
					bool gotSmaller = newMin < std::min(min, entryIntegerMin);
					if (gotGreater && gotSmaller) {
						zv::Val integer = newIntegerType();
						if (UNEXPECTED(integer.isUndef())) return zv::Val();
						resultTypes.push(std::move(integer));
					} else if (gotGreater) {
						zv::Val range = pt_integer_range_from_interval(phpstanturbo::NullableLong::of(newMin), phpstanturbo::NullableLong::null(), 0);
						if (UNEXPECTED(range.isUndef())) return zv::Val();
						resultTypes.push(std::move(range));
					} else if (gotSmaller) {
						zv::Val range = pt_integer_range_from_interval(phpstanturbo::NullableLong::null(), phpstanturbo::NullableLong::of(newMax), 0);
						if (UNEXPECTED(range.isUndef())) return zv::Val();
						resultTypes.push(std::move(range));
					} else {
						zv::Val united = unionTypes(constantIntegersA.raw(), constantIntegersB.raw());
						if (UNEXPECTED(united.isUndef())) return zv::Val();
						resultTypes.push(std::move(united));
					}
				}
			}
		} else if (constantIntegers.count(1) > 0) {
			zv::Val united = unionOfList(constantIntegers.table(1));
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		}

		if (integerRanges.count(0) > 0) {
			if (integerRanges.count(1) == 0) {
				zv::Val united = unionOfList(integerRanges.table(0));
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				resultTypes.push(std::move(united));
			} else {
				zv::Val integerRangesA = unionOfList(integerRanges.table(0));
				if (UNEXPECTED(integerRangesA.isUndef())) return zv::Val();
				zv::Val integerRangesB = unionOfList(integerRanges.table(1));
				if (UNEXPECTED(integerRangesB.isUndef())) return zv::Val();
				bool same;
				if (UNEXPECTED(!typeEquals(integerRangesA.raw(), integerRangesB.raw(), same))) return zv::Val();
				if (same) {
					resultTypes.push(std::move(integerRangesA));
				} else {
					bool hasMin = false, hasMax = false;
					zend_long min = 0, max = 0;
					for (auto rangeEntry : zv::TableRef(integerRanges.table(0))) {
						zend_long rangeMin, rangeMax;
						if (UNEXPECTED(!rangeBounds(rangeEntry.value().deref().asObject(), rangeMin, rangeMax))) return zv::Val();
						if (!hasMin || rangeMin < min) {
							min = rangeMin;
							hasMin = true;
						}
						if (hasMax && rangeMax <= max) continue;
						max = rangeMax;
						hasMax = true;
					}

					zend_long newMin = min, newMax = max;
					for (auto rangeEntry : zv::TableRef(integerRanges.table(1))) {
						zend_long rangeMin, rangeMax;
						zend_object *rangeObject = rangeEntry.value().deref().asObject();
						if (instanceof_function(rangeObject->ce, pt_ce_constant_integer_type)) {
							if (UNEXPECTED(!pt_constant_integer_get_value(rangeObject, rangeMin))) return zv::Val();
							rangeMax = rangeMin;
						} else if (UNEXPECTED(!rangeBounds(rangeObject, rangeMin, rangeMax))) {
							return zv::Val();
						}
						if (rangeMax > newMax) {
							newMax = rangeMax;
						}
						if (rangeMin >= newMin) continue;
						newMin = rangeMin;
					}

					bool gotGreater = newMax > std::max(max, entryIntegerMax);
					bool gotSmaller = newMin < std::min(min, entryIntegerMin);
					phpstanturbo::NullableLong newMinValue = newMin == ZEND_LONG_MIN ? phpstanturbo::NullableLong::null() : phpstanturbo::NullableLong::of(newMin);
					phpstanturbo::NullableLong newMaxValue = newMax == ZEND_LONG_MAX ? phpstanturbo::NullableLong::null() : phpstanturbo::NullableLong::of(newMax);

					zv::Val result;
					if (gotGreater && gotSmaller) {
						result = newIntegerType();
					} else if (gotGreater) {
						result = pt_integer_range_from_interval(newMinValue, phpstanturbo::NullableLong::null(), 0);
					} else if (gotSmaller) {
						result = pt_integer_range_from_interval(phpstanturbo::NullableLong::null(), newMaxValue, 0);
					} else {
						result = unionTypes(integerRangesA.raw(), integerRangesB.raw());
					}
					if (UNEXPECTED(result.isUndef())) return zv::Val();
					resultTypes.push(std::move(result));
				}
			}
		} else if (integerRanges.count(1) > 0) {
			zv::Val united = unionOfList(integerRanges.table(1));
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		}

		/* float ranges widen like integer ranges (see the twin's comment) */
		if (floatRanges.count(0) > 0) {
			if (floatRanges.count(1) == 0) {
				zv::Val united = unionOfList(floatRanges.table(0));
				if (UNEXPECTED(united.isUndef())) return zv::Val();
				resultTypes.push(std::move(united));
			} else {
				zv::Val floatRangesA = unionOfList(floatRanges.table(0));
				if (UNEXPECTED(floatRangesA.isUndef())) return zv::Val();
				zv::Val floatRangesB = unionOfList(floatRanges.table(1));
				if (UNEXPECTED(floatRangesB.isUndef())) return zv::Val();
				bool same;
				if (UNEXPECTED(!typeEquals(floatRangesA.raw(), floatRangesB.raw(), same))) return zv::Val();
				if (same) {
					resultTypes.push(std::move(floatRangesA));
				} else {
					/* PHP's min()/max() over floats that are never NAN */
					double min = HUGE_VAL, max = -HUGE_VAL;
					for (auto rangeEntry : zv::TableRef(floatRanges.table(0))) {
						double rangeMin, rangeMax;
						if (UNEXPECTED(!pt_float_range_bounds(rangeEntry.value().deref().asObject(), rangeMin, rangeMax))) return zv::Val();
						if (rangeMin < min) min = rangeMin;
						if (rangeMax > max) max = rangeMax;
					}

					double newMin = min, newMax = max;
					for (auto rangeEntry : zv::TableRef(floatRanges.table(1))) {
						double rangeMin, rangeMax;
						if (UNEXPECTED(!pt_float_range_bounds(rangeEntry.value().deref().asObject(), rangeMin, rangeMax))) return zv::Val();
						if (rangeMin < newMin) newMin = rangeMin;
						if (rangeMax > newMax) newMax = rangeMax;
					}

					bool gotGreater = newMax > std::max(max, entryFloatMax);
					bool gotSmaller = newMin < std::min(min, entryFloatMin);

					zv::Val result;
					if (gotGreater && gotSmaller) {
						result = newFloatType();
					} else if (gotGreater) {
						result = pt_float_range_from_interval(newMin, HUGE_VAL);
					} else if (gotSmaller) {
						result = pt_float_range_from_interval(-HUGE_VAL, newMax);
					} else {
						result = unionTypes(floatRangesA.raw(), floatRangesB.raw());
					}
					if (UNEXPECTED(result.isUndef())) return zv::Val();
					resultTypes.push(std::move(result));
				}
			}
		} else if (floatRanges.count(1) > 0) {
			zv::Val united = unionOfList(floatRanges.table(1));
			if (UNEXPECTED(united.isUndef())) return zv::Val();
			resultTypes.push(std::move(united));
		}

		/* an accessory a type of the other pass may lack is left out (see the twin) */
		zv::Arr bTypesList = zv::Arr::create(4);
		if (UNEXPECTED(!flattenUnionForGeneralization(b, bTypesList))) return zv::Val();
		zv::Val bTypes(std::move(bTypesList));
		zv::Val accessoryTypes = pt_type_call_static_ce(pt_ce_type_utils, PT_LC("getaccessorytypes"), 1, a);
		if (UNEXPECTED(accessoryTypes.isUndef() || Z_TYPE_P(accessoryTypes.raw()) != IS_ARRAY)) return zv::Val();
		zv::Arr generalizedAccessories = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(accessoryTypes.raw())));
		for (auto accessoryEntry : zv::TableRef(Z_ARRVAL_P(accessoryTypes.raw()))) {
			zv::Val generalized = generalizeMoreSpecific(accessoryEntry.value().deref().raw());
			if (UNEXPECTED(generalized.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(generalized.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function isSuperTypeOf() on %s", zend_zval_value_name(generalized.raw()));
				return zv::Val();
			}
			bool lackedByB = false;
			for (auto bEntry : zv::TableRef(Z_ARRVAL_P(bTypes.raw()))) {
				zv::Val superResult = pt_type_op(Z_OBJ_P(generalized.raw()), PT_OP_IS_SUPER_TYPE_OF, 1, bEntry.value().deref().raw());
				if (UNEXPECTED(superResult.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(superResult.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function maybe() on %s", zend_zval_value_name(superResult.raw()));
					return zv::Val();
				}
				zv::Val maybe = pt_type_call(Z_OBJ_P(superResult.raw()), PT_LC("maybe"), 0, NULL);
				if (UNEXPECTED(maybe.isUndef())) return zv::Val();
				if (zend_is_true(maybe.raw())) {
					lackedByB = true;
					break;
				}
			}
			if (lackedByB) continue;
			generalizedAccessories.push(std::move(generalized));
		}

		for (auto entry : zv::TableRef(emptyArrays.table())) resultTypes.push(entry.value().deref());
		zv::Val combined = unionOfLists(resultTypes.table(), otherTypes.table());
		if (UNEXPECTED(combined.isUndef())) return zv::Val();
		if (wrapBenevolent) {
			combined = pt_union_to_benevolent(combined.raw());
			if (UNEXPECTED(combined.isUndef())) return zv::Val();
		}

		zv::Val intersected = intersectWithAccessories(combined.raw(), generalizedAccessories.table());
		if (UNEXPECTED(intersected.isUndef())) return zv::Val();
		zv::Arr head = zv::Arr::create(1);
		head.push(intersected.ref());
		return unionOfLists(head.table(), otherTypes.table());
	}

	/* TypeCombinator::intersect($type, ...$accessories) */
	static zv::Val intersectWithAccessories(zval *type, HashTable *accessories)
	{
		std::vector<zval> args;
		args.reserve(zend_hash_num_elements(accessories) + 1);
		args.push_back(*type);
		for (auto entry : zv::TableRef(accessories)) {
			args.push_back(*entry.value().deref().raw());
		}
		return pt_type_combinator_intersect((uint32_t) args.size(), args.data());
	}

	/* $a-><op>()->yes() && $b-><op>()->yes(); false = pending exception */
	[[nodiscard]] static bool bothYes(zval *a, zval *b, pt_type_op_id op, bool &out)
	{
		out = false;
		zend_long first = typeOpTrinary(Z_OBJ_P(a), op, 0, NULL);
		if (UNEXPECTED(first < 0)) return false;
		if (first != PT_TRI_YES) return true;
		zend_long second = typeOpTrinary(Z_OBJ_P(b), op, 0, NULL);
		if (UNEXPECTED(second < 0)) return false;
		out = second == PT_TRI_YES;
		return true;
	}

	/* $type->isArray()->yes() && $type->isConstantArray()->no(); false =
	 * pending exception */
	static bool isNonConstantArray(zval *type, bool &out)
	{
		out = false;
		zend_long isArray = typeOpTrinary(Z_OBJ_P(type), PT_OP_IS_ARRAY, 0, NULL);
		if (UNEXPECTED(isArray < 0)) return false;
		if (isArray != PT_TRI_YES) return true;
		zend_long isConstantArray = typeOpTrinary(Z_OBJ_P(type), PT_OP_IS_CONSTANT_ARRAY, 0, NULL);
		if (UNEXPECTED(isConstantArray < 0)) return false;
		out = isConstantArray == PT_TRI_NO;
		return true;
	}

	/* $range->getMin() / getMax() with PHP_INT_MIN / PHP_INT_MAX for null,
	 * as the integer-range arm of generalizeType() spells it; false =
	 * pending exception */
	static bool rangeBounds(zend_object *range, zend_long &min, zend_long &max)
	{
		phpstanturbo::NullableLong rangeMin, rangeMax;
		if (UNEXPECTED(!pt_integer_range_bounds(range, rangeMin, rangeMax))) return false;
		min = rangeMin.isNull ? ZEND_LONG_MIN : rangeMin.value;
		max = rangeMax.isNull ? ZEND_LONG_MAX : rangeMax.value;
		return true;
	}

	/* private static (twin 5393) */
	static bool getArrayDepth(zval *type, zend_long &out)
	{
		zend_long depth = 0;
		zv::Val current = zv::Val::copyOf(zv::Ref(type));
		for (;;) {
			zv::Val benevolent = pt_union_to_benevolent(current.raw());
			if (UNEXPECTED(benevolent.isUndef())) return false;
			if (UNEXPECTED(Z_TYPE_P(benevolent.raw()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getArrays() on %s", zend_zval_value_name(benevolent.raw()));
				return false;
			}
			zv::Val arrays = pt_type_call(Z_OBJ_P(benevolent.raw()), PT_LC("getarrays"), 0, NULL);
			if (UNEXPECTED(arrays.isUndef())) return false;
			if (Z_TYPE_P(arrays.raw()) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(arrays.raw())) == 0) break;
			zv::Val next = pt_type_op(Z_OBJ_P(current.raw()), PT_OP_GET_ITERABLE_VALUE_TYPE, 0, NULL);
			if (UNEXPECTED(next.isUndef())) return false;
			current = std::move(next);
			depth++;
		}
		out = depth;
		return true;
	}

	/* (twin 5407) */
	bool equals(zend_object *otherScope, bool &out)
	{
		out = false;
		zv::Ref context = slot(PT_MS_PROP_CONTEXT);
		if (UNEXPECTED(!context.isObject())) {
			(void) uninitializedProperty("context");
			return false;
		}
		zval *otherContext = otherProp(otherScope, PT_MS_PROP_CONTEXT, PT_LC("context"));
		if (UNEXPECTED(otherContext == NULL)) return false;
		ZVAL_DEREF(otherContext);
		zv::Val contextsEqual = pt_type_call(context.asObject(), PT_LC("equals"), 1, otherContext);
		if (UNEXPECTED(contextsEqual.isUndef())) return false;
		if (!zend_is_true(contextsEqual.raw())) return true;

		HashTable *otherExpressionTypes = otherTable(otherScope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(otherExpressionTypes == NULL || !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		bool same;
		if (UNEXPECTED(!compareVariableTypeHolders(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), otherExpressionTypes, same))) return false;
		if (!same) return true;

		HashTable *otherNativeTypes = otherTable(otherScope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(otherNativeTypes == NULL || !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) return false;
		if (UNEXPECTED(!compareVariableTypeHolders(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()), otherNativeTypes, same))) return false;
		if (!same) return true;

		HashTable *otherConditional = otherTable(otherScope, PT_MS_PROP_CONDITIONAL_EXPRESSIONS, PT_LC("conditionalExpressions"));
		if (UNEXPECTED(otherConditional == NULL || !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) return false;
		return compareConditionalExpressions(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()), otherConditional, out);
	}

	/* Mirrors changesTypesTrackedBy(); false = pending exception */
	[[nodiscard]] bool changesTypesTrackedBy(zend_object *before, bool &out)
	{
		out = false;
		if (self == before) return true;

		HashTable *typesBefore = otherTable(before, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(typesBefore == NULL || !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		HashTable *types = Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw());
		if (types == typesBefore) return true;
		for (auto entry : zv::TableRef(typesBefore)) {
			zval *typeHolder = pt_ht_find(types, entry.stringKeyOrNull(), entry.indexKey());
			if (typeHolder == NULL) continue;
			bool unchanged;
			if (UNEXPECTED(!holderEqualsWithValue(zv::Ref(typeHolder), entry.value(), unchanged))) return false;
			if (unchanged) continue;
			out = true;
			return true;
		}

		return true;
	}

	/* Mirrors tracksSameTypesIn(); false = pending exception */
	[[nodiscard]] bool tracksSameTypesIn(zval *expr, zend_object *other, bool useNativeTypes, bool &out)
	{
		out = true;
		HashTable *types = typesOfFlavour(self, useNativeTypes);
		if (UNEXPECTED(types == NULL)) return false;
		HashTable *otherTypes = typesOfFlavour(other, useNativeTypes);
		if (UNEXPECTED(otherTypes == NULL)) return false;
		if (types == otherTypes) return true;
		zv::Val key = thisGetNodeKey(expr);
		if (UNEXPECTED(key.isUndef())) return false;
		zend_string *keyStr = keyString(key);
		if (UNEXPECTED(keyStr == NULL)) return false;

		/* the twin loops over the union of both tables */
		for (HashTable *table : { types, otherTypes }) {
			HashTable *counterpart = table == types ? otherTypes : types;
			for (auto entry : zv::TableRef(table)) {
				zend_string *exprString = entry.stringKeyOrNull();
				zval *otherTypeHolder = pt_ht_find(counterpart, exprString, entry.indexKey());
				zv::Ref typeHolder = entry.value().deref();
				if (otherTypeHolder != NULL) {
					if (table == otherTypes) continue;
					ZVAL_DEREF(otherTypeHolder);
					if (Z_TYPE_P(otherTypeHolder) == IS_OBJECT && typeHolder.isObject() && Z_OBJ_P(otherTypeHolder) == typeHolder.asObject()) continue;
				}
				zv::Str partKey = zv::Str::adopt(exprString != NULL ? zend_string_copy(exprString) : zend_long_to_str((zend_long) entry.indexKey()));
				if (
					ZSTR_LEN(partKey.get()) > ZSTR_LEN(keyStr)
					|| zend_memnstr(ZSTR_VAL(keyStr), ZSTR_VAL(partKey.get()), ZSTR_LEN(partKey.get()), ZSTR_VAL(keyStr) + ZSTR_LEN(keyStr)) == NULL
				) {
					continue;
				}
				zv::Val partExpr = holderExpr(typeHolder);
				if (UNEXPECTED(partExpr.isUndef())) return false;
				bool isVariable;
				if (UNEXPECTED(!isInstance(partExpr.ref(), PT_CLASS_VARIABLE, isVariable))) return false;
				if (isVariable) continue;
				if (otherTypeHolder == NULL) {
					out = false;
					return true;
				}
				if (UNEXPECTED(!holderEquals(typeHolder, zv::Ref(otherTypeHolder), out))) return false;
				if (!out) return true;
			}
		}

		return true;
	}

	/* the types the scope tracks, or the native ones; NULL = pending exception */
	static HashTable *typesOfFlavour(zend_object *scope, bool useNativeTypes)
	{
		bool promoted;
		if (UNEXPECTED(!pt_mutating_scope_native_types_promoted(scope, promoted))) return NULL;
		return useNativeTypes && !promoted
			? otherTable(scope, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"))
			: otherTable(scope, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
	}

	/* Mirrors containsChangesBetween(); false = pending exception */
	[[nodiscard]] bool containsChangesBetween(zend_object *before, zend_object *after, bool &out)
	{
		out = true;
		if (before == after) return true;

		bool promoted;
		if (UNEXPECTED(!pt_mutating_scope_native_types_promoted(self, promoted))) return false;
		zv::Val beforeHolder, afterHolder;
		if (promoted) {
			beforeHolder = pt_mutating_scope_do_not_treat_phpdoc_types_as_certain(before);
			if (UNEXPECTED(beforeHolder.isUndef())) return false;
			afterHolder = pt_mutating_scope_do_not_treat_phpdoc_types_as_certain(after);
			if (UNEXPECTED(afterHolder.isUndef())) return false;
			before = Z_OBJ_P(beforeHolder.raw());
			after = Z_OBJ_P(afterHolder.raw());
		}

		HashTable *typesBefore = otherTable(before, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(typesBefore == NULL)) return false;
		HashTable *typesAfter = otherTable(after, PT_MS_PROP_EXPRESSION_TYPES, PT_LC("expressionTypes"));
		if (UNEXPECTED(typesAfter == NULL || !requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes"))) return false;
		if (UNEXPECTED(!containsTypeHolderChanges(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), typesBefore, typesAfter, out))) return false;
		if (!out) return true;

		HashTable *nativeTypesBefore = otherTable(before, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(nativeTypesBefore == NULL)) return false;
		HashTable *nativeTypesAfter = otherTable(after, PT_MS_PROP_NATIVE_EXPRESSION_TYPES, PT_LC("nativeExpressionTypes"));
		if (UNEXPECTED(nativeTypesAfter == NULL || !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes"))) return false;
		return containsTypeHolderChanges(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()), nativeTypesBefore, nativeTypesAfter, out);
	}

	/* Mirrors containsTypeHolderChanges(); false = pending exception */
	[[nodiscard]] static bool containsTypeHolderChanges(HashTable *typeHolders, HashTable *typeHoldersBefore, HashTable *typeHoldersAfter, bool &out)
	{
		out = true;
		if (typeHoldersBefore == typeHoldersAfter) return true;

		for (auto entry : zv::TableRef(typeHoldersAfter)) {
			zval *typeHolderBefore = pt_ht_find(typeHoldersBefore, entry.stringKeyOrNull(), entry.indexKey());
			if (typeHolderBefore != NULL) {
				bool unchanged;
				if (UNEXPECTED(!holderEqualsWithValue(zv::Ref(typeHolderBefore), entry.value(), unchanged))) return false;
				if (unchanged) continue;
			}
			zval *typeHolder = pt_ht_find(typeHolders, entry.stringKeyOrNull(), entry.indexKey());
			if (typeHolder == NULL) {
				out = false;
				return true;
			}
			if (UNEXPECTED(!holderEqualsWithValue(zv::Ref(typeHolder), entry.value(), out))) return false;
			if (!out) return true;
		}

		for (auto entry : zv::TableRef(typeHoldersBefore)) {
			if (pt_ht_find(typeHoldersAfter, entry.stringKeyOrNull(), entry.indexKey()) != NULL) continue;
			if (pt_ht_find(typeHolders, entry.stringKeyOrNull(), entry.indexKey()) == NULL) continue;
			out = false;
			return true;
		}

		return true;
	}

	/* private (twin 5427) */
	static bool compareConditionalExpressions(HashTable *conditionalExpressions, HashTable *otherConditionalExpressions, bool &out)
	{
		out = false;
		if (zend_hash_num_elements(conditionalExpressions) != zend_hash_num_elements(otherConditionalExpressions)) return true;
		for (auto entry : zv::TableRef(conditionalExpressions)) {
			zval *otherHolders = pt_ht_find(otherConditionalExpressions, entry.stringKeyOrNull(), entry.indexKey());
			if (otherHolders == NULL || Z_TYPE_P(otherHolders) == IS_NULL) return true;
			ZVAL_DEREF(otherHolders);
			zv::Ref holders = entry.value().deref();
			if (UNEXPECTED(!holders.isArray() || Z_TYPE_P(otherHolders) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
				return false;
			}
			if (zend_hash_num_elements(holders.asArrayTable()) != zend_hash_num_elements(Z_ARRVAL_P(otherHolders))) return true;
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				zval *otherHolder = pt_ht_find(Z_ARRVAL_P(otherHolders), holderEntry.stringKeyOrNull(), holderEntry.indexKey());
				if (otherHolder == NULL || Z_TYPE_P(otherHolder) == IS_NULL) return true;
				zv::Val typeHolder = conditionalTypeHolder(holderEntry.value());
				zv::Val otherTypeHolder = conditionalTypeHolder(zv::Ref(otherHolder));
				if (UNEXPECTED(typeHolder.isUndef() || otherTypeHolder.isUndef())) return false;
				bool equal;
				if (UNEXPECTED(!holderEquals(typeHolder.ref(), otherTypeHolder.ref(), equal))) return false;
				if (!equal) return true;
				zv::Val conditions = conditionalConditions(holderEntry.value());
				zv::Val otherConditions = conditionalConditions(zv::Ref(otherHolder));
				if (UNEXPECTED(conditions.isUndef() || otherConditions.isUndef())) return false;
				if (UNEXPECTED(Z_TYPE_P(conditions.raw()) != IS_ARRAY || Z_TYPE_P(otherConditions.raw()) != IS_ARRAY)) {
					zend_throw_error(NULL, "phpstan_turbo: a conditional expression holder has no conditions");
					return false;
				}
				if (zend_hash_num_elements(Z_ARRVAL_P(conditions.raw())) != zend_hash_num_elements(Z_ARRVAL_P(otherConditions.raw()))) return true;
				for (auto conditionEntry : zv::TableRef(Z_ARRVAL_P(conditions.raw()))) {
					zval *otherCondition = pt_ht_find(Z_ARRVAL_P(otherConditions.raw()), conditionEntry.stringKeyOrNull(), conditionEntry.indexKey());
					if (otherCondition == NULL || Z_TYPE_P(otherCondition) == IS_NULL) return true;
					if (UNEXPECTED(!holderEquals(conditionEntry.value(), zv::Ref(otherCondition), equal))) return false;
					if (!equal) return true;
				}
			}
		}

		out = true;
		return true;
	}

	/* private (twin 5471) */
	static bool compareVariableTypeHolders(HashTable *variableTypeHolders, HashTable *otherVariableTypeHolders, bool &out)
	{
		out = false;
		if (zend_hash_num_elements(variableTypeHolders) != zend_hash_num_elements(otherVariableTypeHolders)) return true;
		for (auto entry : zv::TableRef(variableTypeHolders)) {
			zval *otherHolder = pt_ht_find(otherVariableTypeHolders, entry.stringKeyOrNull(), entry.indexKey());
			if (otherHolder == NULL || Z_TYPE_P(otherHolder) == IS_NULL) return true;
			zend_long certainty = holderCertainty(entry.value());
			zend_long otherCertainty = holderCertainty(zv::Ref(otherHolder));
			if (UNEXPECTED(certainty < 0 || otherCertainty < 0)) return false;
			if (certainty != otherCertainty) return true;
			bool equalTypes;
			if (UNEXPECTED(!holderEqualTypes(entry.value(), zv::Ref(otherHolder), equalTypes))) return false;
			if (!equalTypes) return true;
		}

		zv::Arr sharedValues, otherSharedValues;
		if (UNEXPECTED(!describeSharedValues(variableTypeHolders, sharedValues) || !describeSharedValues(otherVariableTypeHolders, otherSharedValues))) return false;
		if (sharedValues.arrRef().size() != otherSharedValues.arrRef().size()) return true;
		for (auto entry : sharedValues.arrRef()) {
			zval *otherDescription = zend_hash_find(otherSharedValues.table(), entry.stringKey());
			if (otherDescription == NULL || !zend_string_equals(entry.value().asString(), Z_STR_P(otherDescription))) return true;
		}

		out = true;
		return true;
	}

	/* private static (twin describeSharedValues()): out is a table of the
	 * descriptions by variable key; false = pending exception */
	[[nodiscard]] static bool describeSharedValues(HashTable *expressionTypes, zv::Arr &out)
	{
		out = zv::Arr::create(0);
		std::vector<std::pair<zend_long, std::vector<zend_string *>>> groups;
		for (auto entry : zv::TableRef(expressionTypes)) {
			zend_long valueId;
			if (UNEXPECTED(!holderValueId(entry.value(), valueId))) return false;
			if (EXPECTED(valueId == 0) || entry.stringKeyOrNull() == NULL) continue;
			std::vector<zend_string *> *group = NULL;
			for (auto &known : groups) {
				if (known.first != valueId) continue;
				group = &known.second;
				break;
			}
			if (group == NULL) {
				groups.emplace_back(valueId, std::vector<zend_string *>());
				group = &groups.back().second;
			}
			group->push_back(entry.stringKey());
		}

		for (auto &pair : groups) {
			std::vector<zend_string *> &group = pair.second;
			if (group.size() < 2 && pair.first > 0) continue;
			std::sort(group.begin(), group.end(), [](zend_string *a, zend_string *b) {
				return zend_binary_strcmp(ZSTR_VAL(a), ZSTR_LEN(a), ZSTR_VAL(b), ZSTR_LEN(b)) < 0;
			});
			smart_str joined = {NULL, 0};
			for (size_t i = 0; i < group.size(); i++) {
				if (i > 0) smart_str_appendc(&joined, ' ');
				smart_str_append(&joined, group[i]);
			}
			if (pair.first < 0) {
				/* the ID of a value bound by a foreach is the same in every scope */
				smart_str_appendc(&joined, ' ');
				smart_str_append_long(&joined, pair.first);
			}
			smart_str_0(&joined);
			zv::Str description = zv::Str::adopt(joined.s);
			for (zend_string *key : group) {
				out.set(key, zv::Val::string(description.get()));
			}
		}
		return true;
	}

	/**
	 * @api
	 * @deprecated Use canReadProperty() or canWriteProperty()
	 * (twin 5497)
	 */
	bool canAccessProperty(zend_object *propertyReflection, bool &out)
	{
		bool isUnion;
		if (UNEXPECTED(!everyUnionMember(propertyReflection, PT_CLASS_UNION_TYPE_PROPERTY_REFLECTION, PT_LC("getproperties"), isUnion, out, [this](zend_object *member, bool &memberOut) { return canAccessProperty(member, memberOut); }))) return false;
		if (isUnion) return true;
		return canAccessClassMember(propertyReflection, out);
	}

	/** @api (twin 5503) */
	bool canReadProperty(zend_object *propertyReflection, bool &out)
	{
		bool isUnion;
		if (UNEXPECTED(!everyUnionMember(propertyReflection, PT_CLASS_UNION_TYPE_PROPERTY_REFLECTION, PT_LC("getproperties"), isUnion, out, [this](zend_object *member, bool &memberOut) { return canReadProperty(member, memberOut); }))) return false;
		if (isUnion) return true;
		return canAccessClassMember(propertyReflection, out);
	}

	/** @api (twin 5509) */
	bool canWriteProperty(zend_object *propertyReflection, bool &out)
	{
		bool isUnion;
		if (UNEXPECTED(!everyUnionMember(propertyReflection, PT_CLASS_UNION_TYPE_PROPERTY_REFLECTION, PT_LC("getproperties"), isUnion, out, [this](zend_object *member, bool &memberOut) { return canWriteProperty(member, memberOut); }))) return false;
		if (isUnion) return true;
		zval propertyReflectionZv;
		ZVAL_OBJ(&propertyReflectionZv, propertyReflection);
		bool isPrivateSet;
		if (UNEXPECTED(!pt_extended_property_reflection_bool(&propertyReflectionZv, PT_PROP_IS_PRIVATE_SET, isPrivateSet))) return false;
		if (!isPrivateSet) {
			bool isProtectedSet;
			if (UNEXPECTED(!pt_extended_property_reflection_bool(&propertyReflectionZv, PT_PROP_IS_PROTECTED_SET, isProtectedSet))) return false;
			if (!isProtectedSet) return canAccessClassMember(propertyReflection, out);
		}

		/* $this->services->checkWholePhpVersionRange ? $supportsAsymmetricVisibility->no() : !$supportsAsymmetricVisibility->yes() */
		zend_long supportsAsymmetricVisibility = phpVersionsTrinary(PT_LC("supportsasymmetricvisibility"));
		if (UNEXPECTED(supportsAsymmetricVisibility < 0)) return false;
		if (checkWholePhpVersionRange() ? supportsAsymmetricVisibility == PT_TRI_NO : supportsAsymmetricVisibility != PT_TRI_YES) return canAccessClassMember(propertyReflection, out);

		return memberAccessibleFromScope(propertyReflection, PT_LC("isprivateset"), out);
	}

	/** @api (twin 5555) */
	bool canCallMethod(zend_object *methodReflection, bool &out)
	{
		bool isUnion;
		if (UNEXPECTED(!everyUnionMember(methodReflection, PT_CLASS_UNION_TYPE_METHOD_REFLECTION, PT_LC("getmethods"), isUnion, out, [this](zend_object *member, bool &memberOut) { return canCallMethod(member, memberOut); }))) return false;
		if (isUnion) return true;
		if (UNEXPECTED(!canAccessClassMember(methodReflection, out))) return false;
		if (out) return true;
		zval methodReflectionZv;
		ZVAL_OBJ(&methodReflectionZv, methodReflection);
		zv::Val prototype = pt_extended_method_reflection_call(&methodReflectionZv, PT_MR_GET_PROTOTYPE);
		if (UNEXPECTED(prototype.isUndef())) return false;
		zend_object *prototypeObject = requireObject(prototype, "canAccessClassMember");
		if (UNEXPECTED(prototypeObject == NULL)) return false;
		return canAccessClassMember(prototypeObject, out);
	}

	/** @api (twin 5565) */
	bool canAccessConstant(zend_object *constantReflection, bool &out)
	{
		bool isUnion;
		if (UNEXPECTED(!everyUnionMember(constantReflection, PT_CLASS_UNION_TYPE_CLASS_CONSTANT_REFLECTION, PT_LC("getconstants"), isUnion, out, [this](zend_object *member, bool &memberOut) { return canAccessConstant(member, memberOut); }))) return false;
		if (isUnion) return true;
		return canAccessClassMember(constantReflection, out);
	}

	/* the `instanceof UnionType*Reflection` branches of the access queries:
	 * isUnion tells whether the reflection is of the class-map class
	 * classIdx; out is whether check() allows each of the members its
	 * getter returns; false = pending exception */
	template<typename Check>
	[[nodiscard]] bool everyUnionMember(zend_object *reflection, int classIdx, const char *getterLcname, size_t getterLen, bool &isUnion, bool &out, Check check) const
	{
		zval reflectionZv;
		ZVAL_OBJ(&reflectionZv, reflection);
		if (UNEXPECTED(!isInstance(zv::Ref(&reflectionZv), classIdx, isUnion))) return false;
		if (!isUnion) return true;
		/* && $this->services->checkUnionReceiverMembers */
		if (Z_TYPE_P(service(PT_MSS_CHECK_UNION_RECEIVER_MEMBERS).raw()) != IS_TRUE) {
			isUnion = false;
			return true;
		}
		zv::Val members = pt_type_call(reflection, getterLcname, getterLen, 0, NULL);
		if (UNEXPECTED(members.isUndef())) return false;
		for (zv::ArrayEntry entry : zv::ArrRef(members.raw())) {
			if (UNEXPECTED(!check(entry.value().deref().asObject(), out))) return false;
			if (!out) return true;
		}
		out = true;
		return true;
	}

	/* private (twin 5570) */
	bool canAccessClassMember(zend_object *classMemberReflection, bool &out)
	{
		zval classMemberReflectionZv;
		ZVAL_OBJ(&classMemberReflectionZv, classMemberReflection);
		bool isPublic;
		if (UNEXPECTED(!pt_class_member_reflection_bool(&classMemberReflectionZv, PT_CMR_IS_PUBLIC, isPublic))) return false;
		if (isPublic) {
			out = true;
			return true;
		}

		return memberAccessibleFromScope(classMemberReflection, PT_LC("isprivate"), out);
	}

	/* the `$canAccessClassMember` closure of canAccessClassMember() and
	 * canWriteProperty() run over the closure-bind classes and the scope's
	 * own class; $privateLcName picks isPrivate() or isPrivateSet() */
	bool memberAccessibleFromScope(zend_object *memberReflection, const char *privateLcName, size_t privateLen, bool &out)
	{
		out = false;
		zval memberReflectionZv;
		ZVAL_OBJ(&memberReflectionZv, memberReflection);
		zv::Val declaringClass = pt_class_member_reflection_call(&memberReflectionZv, PT_CMR_GET_DECLARING_CLASS);
		if (UNEXPECTED(declaringClass.isUndef())) return false;
		zend_object *declaringClassObject = requireObject(declaringClass, "getName");
		if (UNEXPECTED(declaringClassObject == NULL)) return false;

		zv::Ref inClosureBindScopeClasses = slot(PT_MS_PROP_IN_CLOSURE_BIND_SCOPE_CLASSES);
		if (UNEXPECTED(!inClosureBindScopeClasses.isArray())) {
			(void) uninitializedProperty("inClosureBindScopeClasses");
			return false;
		}
		zv::Ref reflectionProvider = service(PT_MSS_REFLECTION_PROVIDER);
		if (UNEXPECTED(!reflectionProvider.isObject())) {
			(void) uninitializedProperty("reflectionProvider");
			return false;
		}
		for (auto entry : zv::TableRef(inClosureBindScopeClasses.asArrayTable())) {
			zval *className = entry.value().deref().raw();
			bool hasClass;
			if (UNEXPECTED(!pt_reflection_provider_has_class(reflectionProvider.asObject(), className, hasClass))) return false;
			if (!hasClass) continue;
			zv::Val classReflection = pt_reflection_provider_get_class(reflectionProvider.asObject(), className);
			if (UNEXPECTED(classReflection.isUndef())) return false;
			zend_object *classReflectionObject = requireObject(classReflection, "getName");
			if (UNEXPECTED(classReflectionObject == NULL)) return false;
			bool accessible;
			if (UNEXPECTED(!memberAccessibleFrom(classReflectionObject, memberReflection, declaringClassObject, privateLcName, privateLen, accessible))) {
				return false;
			}
			if (accessible) {
				out = true;
				return true;
			}
		}

		bool isInClass;
		if (UNEXPECTED(!thisIsInClass(isInClass))) return false;
		if (!isInClass) return true;
		zv::Val classReflection = thisGetClassReflection();
		if (UNEXPECTED(classReflection.isUndef())) return false;
		zend_object *classReflectionObject = requireObject(classReflection, "getName");
		if (UNEXPECTED(classReflectionObject == NULL)) return false;
		return memberAccessibleFrom(classReflectionObject, memberReflection, declaringClassObject, privateLcName, privateLen, out);
	}

	/* one evaluation of that closure for one ClassReflection */
	static bool memberAccessibleFrom(zend_object *classReflection, zend_object *memberReflection, zend_object *declaringClass, const char *privateLcName, size_t privateLen, bool &out)
	{
		out = false;
		zval memberReflectionZv;
		ZVAL_OBJ(&memberReflectionZv, memberReflection);
		/* $classMemberReflection->isPrivate() / $propertyReflection->isPrivateSet() */
		zv::Val isPrivate = privateLen == sizeof("isprivateset") - 1
			? pt_extended_property_reflection_call(&memberReflectionZv, PT_PROP_IS_PRIVATE_SET)
			: pt_class_member_reflection_call(&memberReflectionZv, PT_CMR_IS_PRIVATE);
		if (UNEXPECTED(isPrivate.isUndef())) return false;
		zv::Val className = pt_class_reflection_get_name(classReflection);
		if (UNEXPECTED(className.isUndef())) return false;
		zv::Val declaringClassName = pt_class_reflection_get_name(declaringClass);
		if (UNEXPECTED(declaringClassName.isUndef())) return false;
		bool sameName = Z_TYPE_P(className.raw()) == IS_STRING
			&& Z_TYPE_P(declaringClassName.raw()) == IS_STRING
			&& zend_string_equals(Z_STR_P(className.raw()), Z_STR_P(declaringClassName.raw()));
		if (zend_is_true(isPrivate.raw())) {
			out = sameName;
			return true;
		}

		/* protected */
		if (sameName) {
			out = true;
			return true;
		}
		zv::Val withoutFinalOverride = pt_type_call(declaringClass, PT_LC("removefinalkeywordoverride"), 0, NULL);
		if (UNEXPECTED(withoutFinalOverride.isUndef())) return false;
		zv::Val isSubclass = pt_type_call(classReflection, PT_LC("issubclassofclass"), 1, withoutFinalOverride.raw());
		if (UNEXPECTED(isSubclass.isUndef())) return false;
		if (zend_is_true(isSubclass.raw())) {
			out = true;
			return true;
		}

		zv::Val memberDeclaringClass = pt_class_member_reflection_call(&memberReflectionZv, PT_CMR_GET_DECLARING_CLASS);
		if (UNEXPECTED(memberDeclaringClass.isUndef())) return false;
		zend_object *memberDeclaringClassObject = requireObject(memberDeclaringClass, "isSubclassOfClass");
		if (UNEXPECTED(memberDeclaringClassObject == NULL)) return false;
		zval classReflectionZv;
		ZVAL_OBJ(&classReflectionZv, classReflection);
		zv::Val result = pt_type_call(memberDeclaringClassObject, PT_LC("issubclassofclass"), 1, &classReflectionZv);
		if (UNEXPECTED(result.isUndef())) return false;
		out = zend_is_true(result.raw());
		return true;
	}

	/* TrinaryLogic::describe() — the twin's final class, its three labels */
	static const char *certaintyLabel(zend_long certainty)
	{
		return certainty == PT_TRI_YES ? "Yes" : (certainty == PT_TRI_MAYBE ? "Maybe" : "No");
	}

	/* (twin 5614) */
	zv::Val debug()
	{
		if (UNEXPECTED(!requireSlot(PT_MS_PROP_EXPRESSION_TYPES, "expressionTypes")
			|| !requireSlot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES, "nativeExpressionTypes")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS, "currentlyAssignedExpressions")
			|| !requireSlot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS, "currentlyAllowedUndefinedExpressions")
			|| !requireSlot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS, "conditionalExpressions"))) {
			return zv::Val();
		}
		zv::Arr descriptions = zv::Arr::create(0);
		for (auto entry : zv::TableRef(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()))) {
			if (UNEXPECTED(!describeHolder(descriptions, entry, NULL))) return zv::Val();
		}
		for (auto entry : zv::TableRef(Z_ARRVAL_P(slot(PT_MS_PROP_NATIVE_EXPRESSION_TYPES).raw()))) {
			if (UNEXPECTED(!describeHolder(descriptions, entry, "native "))) return zv::Val();
		}
		for (auto entry : zv::TableRef(Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ASSIGNED_EXPRESSIONS).raw()))) {
			zv::Str exprString = entryKey(entry.stringKeyOrNull(), entry.indexKey());
			zv::Str key = zv::Str::adopt(zend_strpprintf(0, "currently assigned %s", ZSTR_VAL(exprString.get())));
			descriptions.set(key.get(), zv::Val::string("true", 4));
		}
		for (auto entry : zv::TableRef(Z_ARRVAL_P(slot(PT_MS_PROP_CURRENTLY_ALLOWED_UNDEFINED_EXPRESSIONS).raw()))) {
			zv::Str exprString = entryKey(entry.stringKeyOrNull(), entry.indexKey());
			zv::Str key = zv::Str::adopt(zend_strpprintf(0, "currently allowed undefined %s", ZSTR_VAL(exprString.get())));
			descriptions.set(key.get(), zv::Val::string("true", 4));
		}
		for (auto entry : zv::TableRef(Z_ARRVAL_P(slot(PT_MS_PROP_CONDITIONAL_EXPRESSIONS).raw()))) {
			zv::Str exprString = entryKey(entry.stringKeyOrNull(), entry.indexKey());
			zv::Ref holders = entry.value().deref();
			if (UNEXPECTED(!holders.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: a conditional expressions entry is not an array");
				return zv::Val();
			}
			zend_long index = 0;
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				zv::Str key = zv::Str::adopt(zend_strpprintf(0, "condition about %s #" ZEND_LONG_FMT, ZSTR_VAL(exprString.get()), index + 1));
				index++;
				zv::Val conditions = conditionalConditions(holderEntry.value());
				if (UNEXPECTED(conditions.isUndef() || Z_TYPE_P(conditions.raw()) != IS_ARRAY)) {
					zend_throw_error(NULL, "phpstan_turbo: a conditional expression holder has no conditions");
					return zv::Val();
				}
				smart_str condition = {};
				bool first = true;
				for (auto conditionEntry : zv::TableRef(Z_ARRVAL_P(conditions.raw()))) {
					if (!first) {
						smart_str_appendl(&condition, " && ", 4);
					}
					first = false;
					zv::Str conditionalExprString = entryKey(conditionEntry.stringKeyOrNull(), conditionEntry.indexKey());
					smart_str_append(&condition, conditionalExprString.get());
					smart_str_appendc(&condition, '=');
					zv::Val conditionType = holderType(conditionEntry.value());
					zval described;
					if (UNEXPECTED(conditionType.isUndef() || !pt_type_describe_precise(conditionType.raw(), &described))) {
						smart_str_free(&condition);
						return zv::Val();
					}
					zv::Val describedValue = zv::Val::adopt(described);
					if (EXPECTED(Z_TYPE_P(describedValue.raw()) == IS_STRING)) {
						smart_str_append(&condition, Z_STR_P(describedValue.raw()));
					}
				}
				zv::Str conditionString = zv::Str::adopt(smart_str_extract(&condition));

				zv::Val typeHolder = conditionalTypeHolder(holderEntry.value());
				if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
				zv::Val type = holderType(typeHolder.ref());
				zend_long certainty = holderCertainty(typeHolder.ref());
				if (UNEXPECTED(type.isUndef() || certainty < 0)) return zv::Val();
				zval described;
				if (UNEXPECTED(!pt_type_describe_precise(type.raw(), &described))) return zv::Val();
				zv::Val describedValue = zv::Val::adopt(described);
				zend_string *describedString = zval_get_string(describedValue.raw());
				zv::Str value = zv::Str::adopt(zend_strpprintf(
					0,
					"if %s then %s is %s (%s)",
					ZSTR_VAL(conditionString.get()),
					ZSTR_VAL(exprString.get()),
					ZSTR_VAL(describedString),
					certaintyLabel(certainty)));
				zend_string_release(describedString);
				descriptions.set(key.get(), zv::Val::string(value.get()));
			}
		}

		return zv::Val(std::move(descriptions));
	}

	/* one `$name (certainty) => description` line of debug() */
	static bool describeHolder(zv::Arr &descriptions, zv::ArrayEntry entry, const char *prefix)
	{
		zv::Str name = entryKey(entry.stringKeyOrNull(), entry.indexKey());
		zend_long certainty = holderCertainty(entry.value());
		if (UNEXPECTED(certainty < 0)) return false;
		zv::Str key = zv::Str::adopt(prefix == NULL
			? zend_strpprintf(0, "%s (%s)", ZSTR_VAL(name.get()), certaintyLabel(certainty))
			: zend_strpprintf(0, "%s%s (%s)", prefix, ZSTR_VAL(name.get()), certaintyLabel(certainty)));
		zv::Val type = holderType(entry.value());
		if (UNEXPECTED(type.isUndef())) return false;
		zval described;
		if (UNEXPECTED(!pt_type_describe_precise(type.raw(), &described))) return false;
		descriptions.set(key.get(), zv::Val::adopt(described));
		return true;
	}

	/* the predicates the filterTypes() sites pass: state0 is the member name
	 * (null where the predicate takes none), state1 the lowercase method to
	 * ask of every inner type */
	static void filterPredicate(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		if (UNEXPECTED(argc < 1 || Z_TYPE_P(argv) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: a type filter was called without a Type");
			return;
		}
		zend_long value = Z_TYPE_P(state0) == IS_STRING
			? pt_type_call_trinary(Z_OBJ_P(argv), Z_STRVAL_P(state1), Z_STRLEN_P(state1), 1, state0)
			: pt_type_call_trinary(Z_OBJ_P(argv), Z_STRVAL_P(state1), Z_STRLEN_P(state1), 0, NULL);
		if (UNEXPECTED(value < 0)) return;
		ZVAL_BOOL(return_value, value == PT_TRI_YES);
	}

	/* $type->filterTypes(static fn (Type $innerType) => $innerType-><method>($name)->yes()) */
	static zv::Val filterUnionTypes(zval *type, const char *lcname, size_t len, zval *memberName)
	{
		zval method;
		ZVAL_STRINGL(&method, lcname, len);
		zv::Val methodValue = zv::Val::adopt(method);
		zval noName;
		ZVAL_NULL(&noName);
		zv::Val callback = pt_type_native_callback(filterPredicate, memberName != NULL ? memberName : &noName, methodValue.raw());
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		return pt_type_call(Z_OBJ_P(type), PT_LC("filtertypes"), 1, callback.raw());
	}

	/* (twin 5655) */
	zv::Val filterTypeWithMethod(zval *typeWithMethod, zend_string *methodName)
	{
		zval methodNameZv;
		ZVAL_STR(&methodNameZv, methodName);
		if (zv::Ref(typeWithMethod).instanceOf(pt_ce_union_type)) {
			zv::Val filtered = filterUnionTypes(typeWithMethod, PT_LC("hasmethod"), &methodNameZv);
			if (UNEXPECTED(filtered.isUndef())) return zv::Val();
			if (filtered.ref().instanceOf(pt_ce_never_type)) return zv::Val::null();
			return filtered;
		}

		zend_long hasMethod = typeOpTrinary(Z_OBJ_P(typeWithMethod), PT_OP_HAS_METHOD, 1, &methodNameZv);
		if (UNEXPECTED(hasMethod < 0)) return zv::Val();
		if (hasMethod != PT_TRI_YES) return zv::Val::null();

		return zv::Val::copyOf(zv::Ref(typeWithMethod));
	}

	/** @api (twin 5670) */
	zv::Val getMethodReflection(zval *typeWithMethod, zend_string *methodName)
	{
		zval methodNameZv;
		ZVAL_STR(&methodNameZv, methodName);
		zv::Val type = thisFilterTypeWithMethod(typeWithMethod, &methodNameZv);
		if (UNEXPECTED(type.isUndef())) return zv::Val();
		if (type.isNull()) return zv::Val::null();
		zv::Args args{methodName, self};
		return pt_type_op(Z_OBJ_P(type.raw()), PT_OP_GET_METHOD, 2, args);
	}

	/* (twin 5680) */
	zv::Val getNakedMethod(zval *typeWithMethod, zend_string *methodName)
	{
		zval methodNameZv;
		ZVAL_STR(&methodNameZv, methodName);
		zv::Val type = thisFilterTypeWithMethod(typeWithMethod, &methodNameZv);
		if (UNEXPECTED(type.isUndef())) return zv::Val();
		if (type.isNull()) return zv::Val::null();
		zv::Args args{methodName, self};
		zv::Val prototype = pt_type_op(Z_OBJ_P(type.raw()), PT_OP_GET_UNRESOLVED_METHOD_PROTOTYPE, 2, args);
		if (UNEXPECTED(prototype.isUndef())) return zv::Val();
		zend_object *prototypeObject = requireObject(prototype, "getNakedMethod");
		if (UNEXPECTED(prototypeObject == NULL)) return zv::Val();
		return pt_type_op(prototypeObject, PT_OP_GET_NAKED_METHOD, 0, NULL);
	}

	/**
	 * @api
	 * @deprecated Use getInstancePropertyReflection or getStaticPropertyReflection instead
	 * (twin 5694)
	 */
	zv::Val getPropertyReflection(zval *typeWithProperty, zend_string *propertyName)
	{
		zval propertyNameZv;
		ZVAL_STR(&propertyNameZv, propertyName);
		zv::Val filtered;
		zval *type = typeWithProperty;
		if (zv::Ref(typeWithProperty).instanceOf(pt_ce_union_type)) {
			filtered = filterUnionTypes(typeWithProperty, PT_LC("hasproperty"), &propertyNameZv);
			if (UNEXPECTED(filtered.isUndef())) return zv::Val();
			if (filtered.ref().instanceOf(pt_ce_never_type)) return zv::Val::null();
			type = filtered.raw();
		} else {
			zend_long hasProperty = pt_type_call_trinary(Z_OBJ_P(type), PT_LC("hasproperty"), 1, &propertyNameZv);
			if (UNEXPECTED(hasProperty < 0)) return zv::Val();
			if (hasProperty != PT_TRI_YES) return zv::Val::null();
		}

		zv::Args args{propertyName, self};
		return pt_type_call(Z_OBJ_P(type), PT_LC("getproperty"), 2, args);
	}

	/** @api (twin 5709) */
	zv::Val getInstancePropertyReflection(zval *typeWithProperty, zend_string *propertyName)
	{
		return propertyReflectionOf(typeWithProperty, propertyName, PT_LC("hasinstanceproperty"), PT_LC("getinstanceproperty"));
	}

	/** @api (twin 5725) */
	zv::Val getStaticPropertyReflection(zval *typeWithProperty, zend_string *propertyName)
	{
		return propertyReflectionOf(typeWithProperty, propertyName, PT_LC("hasstaticproperty"), PT_LC("getstaticproperty"));
	}

	/* the shared body of getInstancePropertyReflection() and
	 * getStaticPropertyReflection(): the union filter, then the same
	 * has*()/get*() pair on whatever came out */
	zv::Val propertyReflectionOf(zval *typeWithProperty, zend_string *propertyName, const char *hasLcName, size_t hasLen, const char *getLcName, size_t getLen)
	{
		zval propertyNameZv;
		ZVAL_STR(&propertyNameZv, propertyName);
		zv::Val filtered;
		zval *type = typeWithProperty;
		if (zv::Ref(typeWithProperty).instanceOf(pt_ce_union_type)) {
			filtered = filterUnionTypes(typeWithProperty, hasLcName, hasLen, &propertyNameZv);
			if (UNEXPECTED(filtered.isUndef())) return zv::Val();
			if (filtered.ref().instanceOf(pt_ce_never_type)) return zv::Val::null();
			type = filtered.raw();
		}

		zend_long hasProperty = pt_type_call_trinary(Z_OBJ_P(type), hasLcName, hasLen, 1, &propertyNameZv);
		if (UNEXPECTED(hasProperty < 0)) return zv::Val();
		if (hasProperty != PT_TRI_YES) return zv::Val::null();

		zv::Args args{propertyName, self};
		return pt_type_call(Z_OBJ_P(type), getLcName, getLen, 2, args);
	}

	/* (twin 5740) */
	zv::Val getConstantReflection(zval *typeWithConstant, zend_string *constantName)
	{
		zval constantNameZv;
		ZVAL_STR(&constantNameZv, constantName);
		zv::Val filtered;
		zval *type = typeWithConstant;
		if (zv::Ref(typeWithConstant).instanceOf(pt_ce_union_type)) {
			filtered = filterUnionTypes(typeWithConstant, PT_LC("hasconstant"), &constantNameZv);
			if (UNEXPECTED(filtered.isUndef())) return zv::Val();
			if (filtered.ref().instanceOf(pt_ce_never_type)) return zv::Val::null();
			type = filtered.raw();
		} else {
			zend_long hasConstant = pt_type_call_trinary(Z_OBJ_P(type), PT_LC("hasconstant"), 1, &constantNameZv);
			if (UNEXPECTED(hasConstant < 0)) return zv::Val();
			if (hasConstant != PT_TRI_YES) return zv::Val::null();
		}

		return pt_type_call(Z_OBJ_P(type), PT_LC("getconstant"), 1, &constantNameZv);
	}

	/* (twin 5755) */
	zv::Val getConstantExplicitTypeFromConfig(zend_string *constantName, zval *constantType)
	{
		zv::Ref constantResolver = service(PT_MSS_CONSTANT_RESOLVER);
		if (UNEXPECTED(!constantResolver.isObject())) return uninitializedProperty("constantResolver");
		zv::Args args{constantName, constantType};
		return pt_type_call(constantResolver.asObject(), PT_LC("resolveconstanttype"), 2, args);
	}

	/* (twin 5811 / 5823) */
	zv::Val getIterableKeyType(zval *iteratee) { return iterableTypeOf(iteratee, PT_OP_GET_ITERABLE_KEY_TYPE); }
	zv::Val getIterableValueType(zval *iteratee) { return iterableTypeOf(iteratee, PT_OP_GET_ITERABLE_VALUE_TYPE); }

	zv::Val iterableTypeOf(zval *iteratee, pt_type_op_id op)
	{
		zv::Val filtered;
		zval *type = iteratee;
		if (zv::Ref(iteratee).instanceOf(pt_ce_union_type)) {
			filtered = filterUnionTypes(iteratee, PT_LC("isiterable"), NULL);
			if (UNEXPECTED(filtered.isUndef())) return zv::Val();
			if (!filtered.ref().instanceOf(pt_ce_never_type)) {
				type = filtered.raw();
			}
		}

		return pt_type_op(Z_OBJ_P(type), op, 0, NULL);
	}

	/* (twin 5858) */
	bool invokeNodeCallback(zend_object *node)
	{
		zv::Ref nodeCallback = service(PT_MSS_NODE_CALLBACK);
		if (UNEXPECTED(nodeCallback.isUndef())) {
			(void) uninitializedProperty("nodeCallback");
			return false;
		}
		if (nodeCallback.isNull()) {
			throwNodeCallbackMissing();
			return false;
		}
		zv::Args args{node, self};
		zv::Val result = pt_type_call_callable(nodeCallback.raw(), 2, args);
		return !result.isUndef();
	}

	/* (twin 5874) */
	bool emitCollectedData(zend_string *collectorType, zval *data)
	{
		zv::Ref nodeCallback = service(PT_MSS_NODE_CALLBACK);
		if (UNEXPECTED(nodeCallback.isUndef())) {
			(void) uninitializedProperty("nodeCallback");
			return false;
		}
		if (nodeCallback.isNull()) {
			throwNodeCallbackMissing();
			return false;
		}
		zv::Args nodeArgs{collectorType, data};
		zv::Val node = pt_type_new(PT_CLASS_EMIT_COLLECTED_DATA_NODE, 2, nodeArgs);
		if (UNEXPECTED(node.isUndef())) return false;
		zv::Args args{node.raw(), self};
		zv::Val result = pt_type_call_callable(nodeCallback.raw(), 2, args);
		return !result.isUndef();
	}

	/* $this->container->getByType(ValueDependencyCollector::class)->record($extensionClass, $key,
	 * $this, $this->nodeCallback !== null) */
	bool trackValueDependency(zend_string *extensionClass, zend_string *key)
	{
		zval extensionClassZv, keyZv;
		ZVAL_STR(&extensionClassZv, extensionClass);
		ZVAL_STR(&keyZv, key);
		return callValueDependencyCollector(PT_LC("record"), &extensionClassZv, &keyZv);
	}

	/* $this->container->getByType(ValueDependencyCollector::class)->recordFile($file, $this,
	 * $this->nodeCallback !== null) */
	bool trackFileDependency(zend_string *file)
	{
		zval fileZv;
		ZVAL_STR(&fileZv, file);
		return callValueDependencyCollector(PT_LC("recordfile"), &fileZv, NULL);
	}

	/* $this->container->getByType(ValueDependencyCollector::class)->recordDirectory($directory,
	 * $pattern, $this, $this->nodeCallback !== null) */
	bool trackDirectoryDependency(zend_string *directory, zend_string *pattern)
	{
		zval directoryZv, patternZv;
		ZVAL_STR(&directoryZv, directory);
		ZVAL_STR(&patternZv, pattern);
		return callValueDependencyCollector(PT_LC("recorddirectory"), &directoryZv, &patternZv);
	}

	/* $this->container->getByType(ValueDependencyCollector::class)->recordClass($className, $this,
	 * $this->nodeCallback !== null) */
	bool trackClassDependency(zend_string *className)
	{
		zval classNameZv;
		ZVAL_STR(&classNameZv, className);
		return callValueDependencyCollector(PT_LC("recordclass"), &classNameZv, NULL);
	}

	/* the collector's method (lowercase name) with the arguments, the scope and whether it is inside the walk */
	bool callValueDependencyCollector(const char *method, size_t methodLength, zval *first, zval *second)
	{
		zv::Ref nodeCallback = service(PT_MSS_NODE_CALLBACK);
		if (UNEXPECTED(nodeCallback.isUndef())) {
			(void) uninitializedProperty("nodeCallback");
			return false;
		}
		zval insideWalk;
		ZVAL_BOOL(&insideWalk, !nodeCallback.isNull());
		zv::Val collector = containerGetByType(PT_LC("PHPStan\\Analyser\\ValueDependencyCollector"));
		if (UNEXPECTED(collector.isUndef())) return false;
		zend_object *collectorObject = requireObject(collector, method);
		if (UNEXPECTED(collectorObject == NULL)) return false;
		if (second == NULL) {
			zv::Args args{first, self, &insideWalk};
			zv::Val result = pt_type_call(collectorObject, method, methodLength, 3, args);
			return !result.isUndef();
		}
		zv::Args args{first, second, self, &insideWalk};
		zv::Val result = pt_type_call(collectorObject, method, methodLength, 4, args);
		return !result.isUndef();
	}

	static void throwNodeCallbackMissing()
	{
		zend_class_entry *ce = pt_class(PT_CLASS_SHOULD_NOT_HAPPEN);
		if (ce == NULL) return; /* error already thrown */
		zend_throw_exception(ce, "Node callback is not present in this scope", 0);
	}

	/* }}} */

	/* {{{ out of the twin's file order: getNodeKey() 1093, getExprPrinter() 1099,
	 * hasExpressionType() 1814, getTrackedExpressionType() 1827,
	 * isInFirstLevelStatement() 4383, getGlobalConstantType() 5776 */

	zv::Val getNodeKey(zend_object *node)
	{
		zv::Ref exprPrinter = service(PT_MSS_EXPR_PRINTER);
		if (UNEXPECTED(!exprPrinter.isObject())) return uninitializedProperty("exprPrinter");
		zend_string *key = pt_node_key(node, exprPrinter.raw());
		if (UNEXPECTED(key == NULL)) return zv::Val();
		return zv::Val::adoptString(key);
	}

	/** @internal */
	zv::Val getExprPrinter() const { return zv::Val::copyOf(service(PT_MSS_EXPR_PRINTER)); }

	zv::Val hasExpressionType(zend_object *node)
	{
		zv::Ref exprPrinter = service(PT_MSS_EXPR_PRINTER);
		if (UNEXPECTED(!exprPrinter.isObject())) return uninitializedProperty("exprPrinter");
		return pt_scope_ops_has_expression_type(thisZval(), node, exprPrinter.raw());
	}

	/** @internal */
	zv::Val getTrackedExpressionType(zend_object *node)
	{
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		zv::Val key = thisGetNodeKey(&nodeZv);
		if (UNEXPECTED(key.isUndef())) return zv::Val();
		zend_string *keyStr = keyString(key);
		if (UNEXPECTED(keyStr == NULL)) return zv::Val();
		zval *holder = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).raw()), keyStr);
		if (holder == NULL) {
			/* the twin's undefined-offset read: the warning, then the Error
			 * of the method call on null */
			zend_error(E_WARNING, "Undefined array key \"%s\"", ZSTR_VAL(keyStr));
			if (UNEXPECTED(EG(exception))) return zv::Val();
			zend_throw_error(NULL, "Call to a member function getType() on null");
			return zv::Val();
		}
		return holderType(zv::Ref(holder));
	}

	/** @internal (twin getNarrowedFromType()) */
	zv::Val getNarrowedFromType(zend_object *node)
	{
		zval nodeZv;
		ZVAL_OBJ(&nodeZv, node);
		zv::Val key = thisGetNodeKey(&nodeZv);
		if (UNEXPECTED(key.isUndef())) return zv::Val();
		zend_string *keyStr = keyString(key);
		if (UNEXPECTED(keyStr == NULL)) return zv::Val();
		zval *holder = zend_symtable_find(Z_ARRVAL_P(slot(PT_MS_PROP_EXPRESSION_TYPES).deref().raw()), keyStr);
		if (holder == NULL) return zv::Val::null();
		return holderNarrowedFrom(zv::Ref(holder));
	}

	/* {{{ out of the twin's file order: getScopeStateType() 3473 and
	 * resolveScopeStateType() 3490 (private; getKeepVoidType() and
	 * getCurrentTypesOfSpecifiedExpr() call them) */

	zv::Val getScopeStateType(zend_object *expr) { return resolveScopeStateType(expr, false); }

	/* Reads a narrowable expression's current type from the scope's
	 * tracked state (recursing into its operands), instead of routing
	 * through the stored ExpressionResult callbacks. */
	zv::Val resolveScopeStateType(zend_object *expr, bool native)
	{
		zval exprZv;
		ZVAL_OBJ(&exprZv, expr);
		bool isVariable;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_VARIABLE, isVariable))) return zv::Val();
		if (!isVariable) {
			zv::Val has = thisHasExpressionType(&exprZv);
			if (UNEXPECTED(has.isUndef())) return zv::Val();
			zend_long certainty = pt_type_trinary_value(has.raw());
			if (UNEXPECTED(certainty < 0)) return zv::Val();
			if (certainty == PT_TRI_YES) {
				/* mirror resolveType()'s tracked-holder lookup without
				 * pricing the node - the tracked type IS scope state */
				zv::Val askScope = native ? thisDoNotTreatPhpDocTypesAsCertain() : self_();
				if (UNEXPECTED(askScope.isUndef())) return zv::Val();
				zend_object *askObject = requireObject(askScope, "getNodeKey");
				if (UNEXPECTED(askObject == NULL)) return zv::Val();
				zv::Val key = MutatingScope(askObject).thisGetNodeKey(&exprZv);
				if (UNEXPECTED(key.isUndef())) return zv::Val();
				zend_string *keyStr = keyString(key);
				if (UNEXPECTED(keyStr == NULL)) return zv::Val();
				zv::Val trackedType = pt_scope_ops_expression_type_by_key(askScope.raw(), expr, keyStr);
				if (UNEXPECTED(trackedType.isUndef())) return zv::Val();
				if (!trackedType.isNull()) return pt_type_utils_resolve_late_resolvable_types(trackedType.raw());

				return native ? thisGetNativeType(&exprZv) : thisGetType(&exprZv);
			}
		}

		if (isVariable) {
			zv::Ref name = nodeProp(expr, PT_LC("name"));
			if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
			name = name.deref();
			if (name.isString()) {
				zv::Val scope = native ? thisDoNotTreatPhpDocTypesAsCertain() : self_();
				if (UNEXPECTED(scope.isUndef())) return zv::Val();
				zend_object *scopeObject = requireObject(scope, "hasVariableType");
				if (UNEXPECTED(scopeObject == NULL)) return zv::Val();
				MutatingScope asked(scopeObject);
				zv::Val has = asked.thisHasVariableType(name.raw());
				if (UNEXPECTED(has.isUndef())) return zv::Val();
				zend_long certainty = pt_type_trinary_value(has.raw());
				if (UNEXPECTED(certainty < 0)) return zv::Val();
				if (certainty == PT_TRI_NO) return pt_type_new_error_type();
				return asked.thisGetVariableType(name.raw());
			}
		}

		bool isArrayDimFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_ARRAY_DIM_FETCH, isArrayDimFetch))) return zv::Val();
		if (isArrayDimFetch) {
			zv::Ref dim = nodeProp(expr, PT_LC("dim"));
			if (UNEXPECTED(dim.raw() == NULL)) return zv::Val();
			dim = dim.deref();
			if (!dim.isNull()) {
				zv::Ref var = nodeProp(expr, PT_LC("var"));
				if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
				zv::Val varStateType = resolveScopeStateType(Z_OBJ_P(var.deref().raw()), native);
				if (UNEXPECTED(varStateType.isUndef())) return zv::Val();
				bool isNever;
				pt_type_instanceof_ce(varStateType.raw(), pt_ce_never_type, isNever);
				if (isNever) {
					/* real pricing of an offset read on never yields ErrorType
					 * (a benevolent mixed), never NeverType - mirror it */
					return pt_type_new_error_type();
				}
				zv::Val dimStateType = resolveScopeStateType(Z_OBJ_P(dim.raw()), native);
				if (UNEXPECTED(dimStateType.isUndef())) return zv::Val();
				zend_object *varTypeObject = requireObject(varStateType, "getOffsetValueType");
				if (UNEXPECTED(varTypeObject == NULL)) return zv::Val();
				return pt_type_op(varTypeObject, PT_OP_GET_OFFSET_VALUE_TYPE, 1, dimStateType.raw());
			}
		}

		bool isPropertyFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_PROPERTY_FETCH, isPropertyFetch))) return zv::Val();
		if (isPropertyFetch) {
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, nameIsIdentifier))) return zv::Val();
			if (nameIsIdentifier) {
				zv::Val propertyReflection = memberReflectionOfFetch(expr, native, false);
				if (UNEXPECTED(propertyReflection.isUndef())) return zv::Val();
				return propertyStateType(propertyReflection, native);
			}
		}

		bool isStaticPropertyFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_STATIC_PROPERTY_FETCH, isStaticPropertyFetch))) return zv::Val();
		if (isStaticPropertyFetch) {
			bool nameIsVarLike;
			if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_VAR_LIKE_IDENTIFIER, nameIsVarLike))) return zv::Val();
			if (nameIsVarLike) {
				zv::Ref classNode = nodeProp(expr, PT_LC("class"));
				if (UNEXPECTED(classNode.raw() == NULL)) return zv::Val();
				classNode = classNode.deref();
				bool classIsName;
				if (UNEXPECTED(!isInstance(classNode, PT_CLASS_NAME, classIsName))) return zv::Val();
				zv::Val fetchedOnType;
				if (classIsName) {
					fetchedOnType = thisResolveTypeByName(classNode.raw());
				} else {
					if (UNEXPECTED(!classNode.isObject())) {
						zend_type_error("PHPStan\\Analyser\\MutatingScope::resolveScopeStateType(): Argument #1 ($expr) must be of type PhpParser\\Node\\Expr, %s given", zend_zval_value_name(classNode.raw()));
						return zv::Val();
					}
					zv::Val classStateType = resolveScopeStateType(classNode.asObject(), native);
					if (UNEXPECTED(classStateType.isUndef())) return zv::Val();
					zv::Val withoutNull = pt_type_combinator_remove_null(classStateType.raw());
					if (UNEXPECTED(withoutNull.isUndef())) return zv::Val();
					zend_object *withoutNullObject = requireObject(withoutNull, "getObjectTypeOrClassStringObjectType");
					if (UNEXPECTED(withoutNullObject == NULL)) return zv::Val();
					fetchedOnType = pt_type_call(withoutNullObject, PT_LC("getobjecttypeorclassstringobjecttype"), 0, NULL);
				}
				if (UNEXPECTED(fetchedOnType.isUndef())) return zv::Val();
				zv::Val nameString = memberNameString(expr);
				if (UNEXPECTED(nameString.isUndef())) return zv::Val();
				zv::Args args{fetchedOnType.raw(), nameString.raw()};
				zv::Val propertyReflection = thisCallByName(PT_LC("getstaticpropertyreflection"), 2, args);
				if (UNEXPECTED(propertyReflection.isUndef())) return zv::Val();
				return propertyStateType(propertyReflection, native);
			}
		}

		/* a nullsafe link of a chain being ensured non-null ahead of its
		 * walk: the plain link's state on the receiver's state, plus the
		 * short-circuit null */
		bool isNullsafePropertyFetch;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_NULLSAFE_PROPERTY_FETCH, isNullsafePropertyFetch))) return zv::Val();
		if (isNullsafePropertyFetch) {
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, nameIsIdentifier))) return zv::Val();
			if (nameIsIdentifier) {
				zv::Ref var = nodeProp(expr, PT_LC("var"));
				zv::Ref name = nodeProp(expr, PT_LC("name"));
				if (UNEXPECTED(var.raw() == NULL || name.raw() == NULL)) return zv::Val();
				zv::Args args{var.deref().raw(), name.deref().raw()};
				zv::Val plainFetch = pt_type_new(PT_CLASS_PROPERTY_FETCH, 2, args);
				if (UNEXPECTED(plainFetch.isUndef())) return zv::Val();
				zv::Val plainType = resolveScopeStateType(Z_OBJ_P(plainFetch.raw()), native);
				if (UNEXPECTED(plainType.isUndef())) return zv::Val();
				return pt_type_combinator_add_null(plainType.raw());
			}
		}
		bool isNullsafeMethodCall;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_NULLSAFE_METHOD_CALL, isNullsafeMethodCall))) return zv::Val();
		if (isNullsafeMethodCall) {
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, nameIsIdentifier))) return zv::Val();
			if (nameIsIdentifier) {
				bool argumentLess;
				if (UNEXPECTED(!isArgumentLessPlainCall(expr, argumentLess))) return zv::Val();
				if (argumentLess) {
					/* new Expr\MethodCall($expr->var, $expr->name, attributes: $expr->getAttributes()) */
					zv::Ref var = nodeProp(expr, PT_LC("var"));
					zv::Ref name = nodeProp(expr, PT_LC("name"));
					if (UNEXPECTED(var.raw() == NULL || name.raw() == NULL)) return zv::Val();
					zv::Val originalAttributes = pt_type_call(expr, PT_LC("getattributes"), 0, NULL);
					if (UNEXPECTED(originalAttributes.isUndef())) return zv::Val();
					zv::Val attributes = pt_attributes_without_expression_key(originalAttributes.raw());
					zval args[4];
					ZVAL_COPY_VALUE(&args[0], var.deref().raw());
					ZVAL_COPY_VALUE(&args[1], name.deref().raw());
					ZVAL_EMPTY_ARRAY(&args[2]);
					ZVAL_COPY_VALUE(&args[3], attributes.raw());
					zv::Val plainCall = pt_type_new(PT_CLASS_METHOD_CALL, 4, args);
					if (UNEXPECTED(plainCall.isUndef())) return zv::Val();
					zv::Val plainType = resolveScopeStateType(Z_OBJ_P(plainCall.raw()), native);
					if (UNEXPECTED(plainType.isUndef())) return zv::Val();
					return pt_type_combinator_add_null(plainType.raw());
				}
			}
		}

		/* an argument-less instance call - the shape @phpstan-assert
		 * subjects take: its declared return type on the receiver's state
		 * is the narrowing base, derived from reflection instead of walking
		 * the synthetic node. A call the walk did store answers from that
		 * result. */
		bool isMethodCall;
		if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_METHOD_CALL, isMethodCall))) return zv::Val();
		if (isMethodCall) {
			bool nameIsIdentifier;
			if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, nameIsIdentifier))) return zv::Val();
			if (nameIsIdentifier) {
				bool argumentLess;
				if (UNEXPECTED(!isArgumentLessPlainCall(expr, argumentLess))) return zv::Val();
				if (argumentLess) {
					zv::Val storage = currentStorage();
					if (UNEXPECTED(storage.isUndef())) return zv::Val();
					if (!storage.isNull()) {
						zv::Val stored = storageFind(storage, expr);
						if (UNEXPECTED(stored.isUndef())) return zv::Val();
						if (!stored.isNull()) return native ? thisGetNativeType(&exprZv) : thisGetType(&exprZv);
					}

					zv::Val methodReflection = memberReflectionOfFetch(expr, native, true);
					if (UNEXPECTED(methodReflection.isUndef())) return zv::Val();
					if (methodReflection.isNull()) return pt_type_new_error_type();
					zend_object *methodObject = requireObject(methodReflection, "getVariants");
					if (UNEXPECTED(methodObject == NULL)) return zv::Val();

					/* resolved against the (empty) argument list so a template
					 * inferred from an omitted parameter's default resolves the
					 * way a walk resolves it */
					zv::Val variants = pt_extended_method_reflection_call(methodReflection.raw(), PT_MR_GET_VARIANTS);
					if (UNEXPECTED(variants.isUndef())) return zv::Val();
					zv::Val namedArgumentsVariants = pt_extended_method_reflection_call(methodReflection.raw(), PT_MR_GET_NAMED_ARGUMENTS_VARIANTS);
					if (UNEXPECTED(namedArgumentsVariants.isUndef())) return zv::Val();
					zval selectArgs[4];
					ZVAL_OBJ(&selectArgs[0], self);
					ZVAL_EMPTY_ARRAY(&selectArgs[1]);
					ZVAL_COPY_VALUE(&selectArgs[2], variants.raw());
					ZVAL_COPY_VALUE(&selectArgs[3], namedArgumentsVariants.raw());
					zv::Val variant = pt_parameters_acceptor_selector_select_from_args(&selectArgs[0], &selectArgs[1], &selectArgs[2], &selectArgs[3]);
					if (UNEXPECTED(variant.isUndef())) return zv::Val();

					if (native) {
						bool isExtended;
						if (UNEXPECTED(!isInstance(variant.ref(), PT_CLASS_EXTENDED_PARAMETERS_ACCEPTOR, isExtended))) return zv::Val();
						if (isExtended) return pt_parameters_acceptor_call(variant.raw(), PT_PA_GET_NATIVE_RETURN_TYPE);
					}
					zval selfZv, siteZv;
					ZVAL_OBJ(&selfZv, self);
					ZVAL_OBJ(&siteZv, expr);
					return pt_template_argument_frame_return_type_of_call(variant.raw(), &selfZv, &siteZv, 1);
				}
			}
		}

		/* position-independent constant expressions are priced without
		 * walking the node */
		bool isConstantExpr = false;
		static const int constantClasses[] = { PT_CLASS_SCALAR_STRING, PT_CLASS_SCALAR_INT, PT_CLASS_SCALAR_FLOAT };
		for (int classIdx : constantClasses) {
			if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), classIdx, isConstantExpr))) return zv::Val();
			if (isConstantExpr) break;
		}
		if (!isConstantExpr) {
			bool isClassConstFetch;
			if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_CLASS_CONST_FETCH, isClassConstFetch))) return zv::Val();
			if (isClassConstFetch) {
				zv::Ref classNode = nodeProp(expr, PT_LC("class"));
				if (UNEXPECTED(classNode.raw() == NULL)) return zv::Val();
				bool classIsName;
				if (UNEXPECTED(!isInstance(classNode.deref(), PT_CLASS_NAME, classIsName))) return zv::Val();
				if (classIsName) {
					if (UNEXPECTED(!nodeNameIs(expr, PT_CLASS_IDENTIFIER, isConstantExpr))) return zv::Val();
				}
			}
		}
		if (!isConstantExpr) {
			if (UNEXPECTED(!isInstance(zv::Ref(&exprZv), PT_CLASS_CONST_FETCH, isConstantExpr))) return zv::Val();
		}
		if (isConstantExpr) {
			zv::Ref resolver = service(PT_MSS_INITIALIZER_EXPR_TYPE_RESOLVER);
			if (UNEXPECTED(!resolver.isObject())) return uninitializedProperty("initializerExprTypeResolver");
			zval selfZv;
			ZVAL_OBJ(&selfZv, self);
			zv::Val context = pt_initializer_expr_context_from_scope(&selfZv);
			if (UNEXPECTED(context.isUndef())) return zv::Val();
			return pt_initializer_expr_type_resolver_get_type(resolver.raw(), &exprZv, context.raw());
		}

		/* genuinely non-narrowed expressions (calls, ...) have no
		 * variable-callback hazard, so read them normally */
		return native ? thisGetNativeType(&exprZv) : thisGetType(&exprZv);
	}

	/* $this-><method>($this->resolveScopeStateType($expr->var, $native), $expr->name->toString()) */
	zv::Val memberReflectionOfFetch(zend_object *expr, bool native, bool method)
	{
		zv::Ref var = nodeProp(expr, PT_LC("var"));
		if (UNEXPECTED(var.raw() == NULL)) return zv::Val();
		var = var.deref();
		if (UNEXPECTED(!var.isObject())) {
			zend_type_error("PHPStan\\Analyser\\MutatingScope::resolveScopeStateType(): Argument #1 ($expr) must be of type PhpParser\\Node\\Expr, %s given", zend_zval_value_name(var.raw()));
			return zv::Val();
		}
		zv::Val varStateType = resolveScopeStateType(var.asObject(), native);
		if (UNEXPECTED(varStateType.isUndef())) return zv::Val();
		zv::Val nameString = memberNameString(expr);
		if (UNEXPECTED(nameString.isUndef())) return zv::Val();
		/* $this->getMethodReflection(...) / ->getInstancePropertyReflection(...):
		 * the dispatching entries (a string name — memberNameString() —
		 * and an object type take the native body) */
		if (EXPECTED(varStateType.ref().isObject() && nameString.ref().isString())) {
			return method
				? pt_mutating_scope_get_method_reflection(self, varStateType.raw(), Z_STR_P(nameString.raw()))
				: pt_mutating_scope_get_instance_property_reflection(self, varStateType.raw(), Z_STR_P(nameString.raw()));
		}
		zv::Args args{varStateType.raw(), nameString.raw()};
		return method ? thisCallByName(PT_LC("getmethodreflection"), 2, args) : thisCallByName(PT_LC("getinstancepropertyreflection"), 2, args);
	}

	/* $expr->name->toString() */
	static zv::Val memberNameString(zend_object *expr)
	{
		zv::Ref name = nodeProp(expr, PT_LC("name"));
		if (UNEXPECTED(name.raw() == NULL)) return zv::Val();
		name = name.deref();
		if (UNEXPECTED(!name.isObject())) {
			zend_throw_error(NULL, "Call to a member function toString() on %s", zend_zval_value_name(name.raw()));
			return zv::Val();
		}
		return pt_name_node_to_string(name.raw());
	}

	/* the (readable / native) type of a property reflection lookup, an
	 * ErrorType for none */
	static zv::Val propertyStateType(zv::Val &propertyReflection, bool native)
	{
		if (propertyReflection.isNull()) return pt_type_new_error_type();
		zend_object *reflection = requireObject(propertyReflection, native ? "hasNativeType" : "getReadableType");
		if (UNEXPECTED(reflection == NULL)) return zv::Val();
		if (native) {
			bool hasNativeType;
			if (UNEXPECTED(!pt_extended_property_reflection_bool(propertyReflection.raw(), PT_PROP_HAS_NATIVE_TYPE, hasNativeType))) return zv::Val();
			if (hasNativeType) return pt_extended_property_reflection_call(propertyReflection.raw(), PT_PROP_GET_NATIVE_TYPE);
			return pt_type_new_mixed_type();
		}
		return pt_extended_property_reflection_call(propertyReflection.raw(), PT_PROP_GET_READABLE_TYPE);
	}

	/* }}} */

	bool isInFirstLevelStatement() const { return slotBool(PT_MS_PROP_IN_FIRST_LEVEL_STATEMENT); }

	/* private; null when no fetch is tracked, UNDEF = pending exception */
	zv::Val getGlobalConstantType(zend_object *name)
	{
		/* the namespace only takes part for a name that is not already fully qualified */
		zval nameNodeZv;
		ZVAL_OBJ(&nameNodeZv, name);
		bool isFullyQualifiedName;
		if (UNEXPECTED(!pt_name_node_is_fully_qualified(&nameNodeZv, isFullyQualifiedName))) return zv::Val();
		zv::Val ns = zv::Val::null();
		if (!isFullyQualifiedName) {
			ns = thisGetNamespace();
			if (UNEXPECTED(ns.isUndef())) return zv::Val();
		}

		zv::Val nameString = pt_name_node_to_string(&nameNodeZv);
		if (UNEXPECTED(nameString.isUndef())) return zv::Val();
		if (UNEXPECTED(!nameString.ref().isString())) {
			zend_throw_error(NULL, "phpstan_turbo: Name::toString() did not return a string");
			return zv::Val();
		}

		zv::Str cacheKey = globalConstantFetchCacheKey(name->ce->name, nameString.ref().asString(), ns.ref());
		zval *keysTable = globalConstantFetchKeysTable();
		if (UNEXPECTED(keysTable == NULL)) return zv::Val();

		zv::Val exprStrings;
		zval *memo = zend_hash_find(Z_ARRVAL_P(keysTable), cacheKey.get());
		if (memo != NULL) {
			zv::Ref memoRef = zv::Ref(memo).deref();
			if (UNEXPECTED(!memoRef.isArray())) {
				zend_throw_error(NULL, "phpstan_turbo: globalConstantFetchKeys entry is not an array");
				return zv::Val();
			}
			exprStrings = zv::Val::copyOf(memoRef);
		} else {
			zv::Val fetches[3];
			uint32_t count = 0;
			if (UNEXPECTED(!createGlobalConstantFetches(name, nameString.ref().asString(), ns.ref(), fetches, count))) return zv::Val();

			zv::Arr keys = zv::Arr::create(count);
			for (uint32_t i = 0; i < count; i++) {
				zv::Val key = thisGetNodeKey(fetches[i].raw());
				if (UNEXPECTED(key.isUndef())) return zv::Val();
				keys.push(std::move(key));
			}

			if (zend_hash_num_elements(Z_ARRVAL_P(keysTable)) < PT_MS_GLOBAL_CONSTANT_FETCH_KEYS_LIMIT) {
				SEPARATE_ARRAY(keysTable);
				zval stored;
				ZVAL_COPY(&stored, keys.raw());
				zend_hash_update(Z_ARRVAL_P(keysTable), cacheKey.get(), &stored);
			}
			exprStrings = std::move(keys);
		}

		zv::Ref expressionTypes = slot(PT_MS_PROP_EXPRESSION_TYPES);
		if (UNEXPECTED(!expressionTypes.isArray())) return uninitializedProperty("expressionTypes");

		uint32_t i = 0;
		for (auto entry : zv::ArrRef(exprStrings.raw())) {
			/* hasExpressionType() looks at nothing but the key for a node that is
			 * not a Variable, and the key is exactly what is memoized above */
			zv::Ref exprString = entry.value().deref();
			if (UNEXPECTED(!exprString.isString())) {
				zend_throw_error(NULL, "phpstan_turbo: globalConstantFetchKeys entry is not a string");
				return zv::Val();
			}
			zval *holder = zend_symtable_find(Z_ARRVAL_P(expressionTypes.raw()), exprString.asString());
			if (holder != NULL) {
				zend_long certainty = holderCertainty(zv::Ref(holder).deref());
				if (UNEXPECTED(certainty < 0)) return zv::Val();
				if (certainty == PT_TRI_YES) {
					zv::Val fetches[3];
					uint32_t count = 0;
					if (UNEXPECTED(!createGlobalConstantFetches(name, nameString.ref().asString(), ns.ref(), fetches, count))) return zv::Val();
					return thisGetType(fetches[i].raw());
				}
			}
			i++;
		}

		return zv::Val::null();
	}

	/*
	 * The nodes a global constant name is looked up as, in priority order: the
	 * current namespace's constant, the global one, then the name as written.
	 *
	 * Fresh nodes on every call by design - everything that keys on node identity
	 * (ExpressionResultStorage, NodeScopeResolver's processed-node guards) must
	 * keep seeing a node of its own; only the keys they print as are memoized.
	 *
	 * false = pending exception
	 */
	[[nodiscard]] static bool createGlobalConstantFetches(zend_object *name, zend_string *nameString, zv::Ref ns, zv::Val (&fetches)[3], uint32_t &count)
	{
		count = 0;

		if (!ns.isNull()) {
			zv::Arr parts = zv::Arr::create(2);
			parts.push(ns);
			parts.push(zv::Val::string(nameString));
			zv::Val fetch = newConstFetchOfFullyQualified(parts.raw());
			if (UNEXPECTED(fetch.isUndef())) return false;
			fetches[count++] = std::move(fetch);
		}

		zval nameStringZv;
		ZVAL_STR(&nameStringZv, nameString);
		zv::Val fetch = newConstFetchOfFullyQualified(&nameStringZv);
		if (UNEXPECTED(fetch.isUndef())) return false;
		fetches[count++] = std::move(fetch);

		zval nameZv;
		ZVAL_OBJ(&nameZv, name);
		fetch = pt_type_new(PT_CLASS_CONST_FETCH, 1, &nameZv);
		if (UNEXPECTED(fetch.isUndef())) return false;
		fetches[count++] = std::move(fetch);

		return true;
	}

	/* the twin's get_class($name) . "\0" . $name->toString() . "\0" . ($namespace ?? "\0") */
	static zv::Str globalConstantFetchCacheKey(zend_string *nameClass, zend_string *nameString, zv::Ref ns)
	{
		smart_str key = {};
		smart_str_append(&key, nameClass);
		smart_str_appendc(&key, '\0');
		smart_str_append(&key, nameString);
		smart_str_appendc(&key, '\0');
		if (ns.isNull()) {
			smart_str_appendc(&key, '\0');
		} else {
			smart_str_append(&key, ns.asString());
		}
		return zv::Str::adopt(smart_str_extract(&key));
	}

	/* MutatingScope::$globalConstantFetchKeys - the same static property the twin
	 * memoizes into; NULL = pending exception */
	[[nodiscard]] static zval *globalConstantFetchKeysTable()
	{
		if (UNEXPECTED(pt_ce_mutating_scope == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: MutatingScope class entry is not available");
			return NULL;
		}
		zval *table = zend_read_static_property(pt_ce_mutating_scope, PT_LC("globalConstantFetchKeys"), 0);
		if (UNEXPECTED(table == NULL)) return NULL;
		ZVAL_DEREF(table);
		if (UNEXPECTED(Z_TYPE_P(table) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: MutatingScope::$globalConstantFetchKeys is not an array");
			return NULL;
		}
		return table;
	}

	/* new ConstFetch(new FullyQualified($nameOrParts)) */
	static zv::Val newConstFetchOfFullyQualified(zval *nameOrParts)
	{
		zv::Val fullyQualified = pt_name_node_new(PT_CLASS_FULLY_QUALIFIED, nameOrParts);
		if (UNEXPECTED(fullyQualified.isUndef())) return zv::Val();
		return pt_type_new(PT_CLASS_CONST_FETCH, 1, fullyQualified.raw());
	}

	/* }}} */

private:
	zend_object *self;
	zval selfZval;
};

} // namespace phpstanturbo

using phpstanturbo::MutatingScope;

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS MutatingScope(Z_OBJ_P(ZEND_THIS))

/* a `bool method(bool &out)` body into return_value */
#define PT_MS_RETURN_BOOL(expr) \
	do { \
		bool out_; \
		if (UNEXPECTED(!(expr))) { \
			RETURN_THROWS(); \
		} \
		RETURN_BOOL(out_); \
	} while (0)

namespace pt_ms {
/* the twin's parameter and return class names (persistent literals) */
inline constexpr const char *self = "PHPStan\\Analyser\\MutatingScope";
inline constexpr const char *container = "PHPStan\\DependencyInjection\\Container";
inline constexpr const char *internalScopeFactory = "PHPStan\\Analyser\\InternalScopeFactory";
inline constexpr const char *scopeServices = "PHPStan\\Analyser\\ScopeServices";
inline constexpr const char *reflectionProvider = "PHPStan\\Reflection\\ReflectionProvider";
inline constexpr const char *initializerExprTypeResolver = "PHPStan\\Reflection\\InitializerExprTypeResolver";
inline constexpr const char *extensionsCollection = "PHPStan\\DependencyInjection\\ExtensionsCollection";
inline constexpr const char *exprPrinter = "PHPStan\\Node\\Printer\\ExprPrinter";
inline constexpr const char *typeSpecifier = "PHPStan\\Analyser\\TypeSpecifier";
inline constexpr const char *propertyReflectionFinder = "PHPStan\\Rules\\Properties\\PropertyReflectionFinder";
inline constexpr const char *parser = "PHPStan\\Parser\\Parser";
inline constexpr const char *constantResolver = "PHPStan\\Analyser\\ConstantResolver";
inline constexpr const char *expressionResultStorageStack = "PHPStan\\Analyser\\ExpressionResultStorageStack";
inline constexpr const char *scopeContext = "PHPStan\\Analyser\\ScopeContext";
inline constexpr const char *phpVersion = "PHPStan\\Php\\PhpVersion";
inline constexpr const char *attributeReflectionFactory = "PHPStan\\Reflection\\AttributeReflectionFactory";
inline constexpr const char *configuredPhpVersionRangeHelper = "PHPStan\\Php\\ConfiguredPhpVersionRangeHelper";
inline constexpr const char *phpFunctionFromParserNodeReflection = "PHPStan\\Reflection\\Php\\PhpFunctionFromParserNodeReflection";
inline constexpr const char *closureType = "PHPStan\\Type\\ClosureType";
inline constexpr const char *templateArgumentFrame = "PHPStan\\Analyser\\Generics\\TemplateArgumentFrame";
inline constexpr const char *templateArgumentConstraints = "PHPStan\\Analyser\\Generics\\TemplateArgumentConstraints";
inline constexpr const char *classReflection = "PHPStan\\Reflection\\ClassReflection";
inline constexpr const char *expr = "PhpParser\\Node\\Expr";
inline constexpr const char *name = "PhpParser\\Node\\Name";
inline constexpr const char *trinaryLogic = "PHPStan\\TrinaryLogic";
inline constexpr const char *type = "PHPStan\\Type\\Type";
inline constexpr const char *specifiedTypes = "PHPStan\\Analyser\\SpecifiedTypes";
inline constexpr const char *parameterReflection = "PHPStan\\Reflection\\ParameterReflection";
inline constexpr const char *phpVersions = "PHPStan\\Php\\PhpVersions";
inline constexpr const char *param = "PhpParser\\Node\\Param";
inline constexpr const char *classMethodNode = "PhpParser\\Node\\Stmt\\ClassMethod";
inline constexpr const char *functionNode = "PhpParser\\Node\\Stmt\\Function_";
inline constexpr const char *propertyHook = "PhpParser\\Node\\PropertyHook";
inline constexpr const char *identifierOrNameOrComplexType = "PhpParser\\Node\\Identifier|PhpParser\\Node\\Name|PhpParser\\Node\\ComplexType";
inline constexpr const char *templateTypeMap = "PHPStan\\Type\\Generic\\TemplateTypeMap";
inline constexpr const char *assertions = "PHPStan\\Reflection\\Assertions";
inline constexpr const char *resolvedPhpDocBlock = "PHPStan\\PhpDoc\\ResolvedPhpDocBlock";
inline constexpr const char *closureNode = "PhpParser\\Node\\Expr\\Closure";
inline constexpr const char *arrowFunctionNode = "PhpParser\\Node\\Expr\\ArrowFunction";
inline constexpr const char *node = "PhpParser\\Node";
inline constexpr const char *propertyReflection = "PHPStan\\Reflection\\PropertyReflection";
inline constexpr const char *methodReflection = "PHPStan\\Reflection\\MethodReflection";

/* `?bool $x` — reg::boolArg() is never nullable */
constexpr reg::Arg nullableBool(const char *name)
{
	return { name, MAY_BE_BOOL | MAY_BE_NULL | reg::detail::flagBits(false, false), nullptr };
}

inline constexpr reg::Arg returnsSelf = reg::obj("", self);
} // namespace pt_ms

/* the handlers the $this-dispatch fast paths identify */
static void ZEND_FASTCALL msGetFile(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getFile());
}

static void ZEND_FASTCALL msIsDeclareStrictTypes(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	RETURN_BOOL(PT_THIS.isDeclareStrictTypes());
}

static void ZEND_FASTCALL msIsReadonlyPropertyFetch(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *expr;
	bool allowOnlyOnThis;
	zend_class_entry *propertyFetchCe = pt_class(PT_CLASS_PROPERTY_FETCH);
	if (UNEXPECTED(propertyFetchCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_OBJECT_OF_CLASS(expr, propertyFetchCe)
		Z_PARAM_BOOL(allowOnlyOnThis)
	ZEND_PARSE_PARAMETERS_END();
	PT_MS_RETURN_BOOL(PT_THIS.isReadonlyPropertyFetch(Z_OBJ_P(expr), allowOnlyOnThis, out_));
}

static void ZEND_FASTCALL msIsInClass(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_MS_RETURN_BOOL(PT_THIS.isInClass(out_));
}

static void ZEND_FASTCALL msGetClassReflection(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getClassReflection());
}

static void ZEND_FASTCALL msGetFunction(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getFunction());
}

static void ZEND_FASTCALL msGetNamespace(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getNamespace());
}

static void ZEND_FASTCALL msCanAnyVariableExist(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_MS_RETURN_BOOL(PT_THIS.canAnyVariableExist(out_));
}

static void ZEND_FASTCALL msHasVariableType(INTERNAL_FUNCTION_PARAMETERS)
{
	zend_string *variableName;
	if (!zp::parse<zp::Str>(execute_data, variableName)) RETURN_THROWS();
	PT_RETURN_VAL(PT_THIS.hasVariableType(variableName));
}

static void ZEND_FASTCALL msIsInAnonymousFunction(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	RETURN_BOOL(PT_THIS.isInAnonymousFunction());
}

static void ZEND_FASTCALL msGetNodeKey(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *node;
	if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
	PT_RETURN_VAL(PT_THIS.getNodeKey(Z_OBJ_P(node)));
}

static void ZEND_FASTCALL msHasExpressionType(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *node;
	if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
	PT_RETURN_VAL(PT_THIS.hasExpressionType(Z_OBJ_P(node)));
}

static void ZEND_FASTCALL msIsInFirstLevelStatement(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	RETURN_BOOL(PT_THIS.isInFirstLevelStatement());
}

static void ZEND_FASTCALL msToWalkScope(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.toWalkScope());
}

static void ZEND_FASTCALL msGetVariableType(INTERNAL_FUNCTION_PARAMETERS)
{
	zend_string *variableName;
	if (!zp::parse<zp::Str>(execute_data, variableName)) RETURN_THROWS();
	PT_RETURN_VAL(PT_THIS.getVariableType(variableName));
}

/* the one Expr argument of getType() & co. */
/* a nullable object / string / array parameter as a zval the handle class takes */
#define PT_MS_OBJ_ZVAL(name) \
	zval name##Zv; \
	if ((name) == NULL) { \
		ZVAL_NULL(&name##Zv); \
		(name) = &name##Zv; \
	}

#define PT_MS_STR_ZVAL(name) \
	zval name##Zv; \
	if ((name) == NULL) { \
		ZVAL_NULL(&name##Zv); \
	} else { \
		ZVAL_STR(&name##Zv, (name)); \
	}

#define PT_MS_ARRAY_ZVAL(name) \
	zval name##Zv; \
	if ((name) == NULL) { \
		ZVAL_EMPTY_ARRAY(&name##Zv); \
		(name) = &name##Zv; \
	}

/* The parameter is declared as PHPStan\Reflection\ClassReflection, so the
 * check resolves that NAME: in production it is the shadowing class itself,
 * under the prefixed differential activation the PHP twin (the native class
 * lives beside it as PHPStanTurbo\ClassReflection). Resolved once and
 * cached; the class is loaded by the time a scope is entered. */
static zend_class_entry *msClassReflectionCe()
{
	static zend_class_entry *cached = NULL;
	if (EXPECTED(cached != NULL)) return cached;
	zend_string *name = zend_string_init("PHPStan\\Reflection\\ClassReflection", sizeof("PHPStan\\Reflection\\ClassReflection") - 1, 0);
	cached = zend_lookup_class_ex(name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
	zend_string_release(name);
	return cached;
}

#define PT_MS_PARSE_CLASS_REFLECTION(var) \
	zval *var; \
	do { \
		zend_class_entry *classReflectionCe_ = msClassReflectionCe(); \
		if (UNEXPECTED(classReflectionCe_ == NULL)) { \
			zend_throw_error(NULL, "phpstan_turbo: PHPStan\\Reflection\\ClassReflection is not loaded"); \
			RETURN_THROWS(); \
		} \
		ZEND_PARSE_PARAMETERS_START(1, 1) \
			Z_PARAM_OBJECT_OF_CLASS(var, classReflectionCe_) \
		ZEND_PARSE_PARAMETERS_END(); \
	} while (0)

#define PT_MS_PARSE_EXPR(var) \
	zval *var; \
	do { \
		zend_class_entry *exprCe_ = pt_class(PT_CLASS_EXPR); \
		if (UNEXPECTED(exprCe_ == NULL)) { \
			RETURN_THROWS(); \
		} \
		ZEND_PARSE_PARAMETERS_START(1, 1) \
			Z_PARAM_OBJECT_OF_CLASS(var, exprCe_) \
		ZEND_PARSE_PARAMETERS_END(); \
	} while (0)

static void ZEND_FASTCALL msGetType(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(node);
	PT_RETURN_VAL(PT_THIS.getType(Z_OBJ_P(node)));
}

static void ZEND_FASTCALL msDuplicateWith(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *expressionTypes, *nativeExpressionTypes, *conditionalExpressions, *currentlyAssignedExpressions, *currentlyAllowedUndefinedExpressions, *inFunctionCallsStack;
	bool inFirstLevelStatement, afterExtractCall;
	ZEND_PARSE_PARAMETERS_START(8, 8)
		Z_PARAM_ARRAY(expressionTypes)
		Z_PARAM_ARRAY(nativeExpressionTypes)
		Z_PARAM_ARRAY(conditionalExpressions)
		Z_PARAM_ARRAY(currentlyAssignedExpressions)
		Z_PARAM_ARRAY(currentlyAllowedUndefinedExpressions)
		Z_PARAM_ARRAY(inFunctionCallsStack)
		Z_PARAM_BOOL(inFirstLevelStatement)
		Z_PARAM_BOOL(afterExtractCall)
	ZEND_PARSE_PARAMETERS_END();
	PT_RETURN_VAL(PT_THIS.duplicateWith(expressionTypes, nativeExpressionTypes, conditionalExpressions, currentlyAssignedExpressions, currentlyAllowedUndefinedExpressions, inFunctionCallsStack, inFirstLevelStatement, afterExtractCall));
}

static void ZEND_FASTCALL msObtainResultForNode(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(node);
	PT_RETURN_VAL(PT_THIS.obtainResultForNode(Z_OBJ_P(node)));
}

static void ZEND_FASTCALL msWithTemplateArgumentConstraints(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *constraints;
	if (!zp::parse<zp::ObjOrNull>(execute_data, constraints)) RETURN_THROWS();
	zval nullZv;
	if (constraints == NULL) {
		ZVAL_NULL(&nullZv);
		constraints = &nullZv;
	}
	PT_RETURN_VAL(PT_THIS.withTemplateArgumentConstraints(constraints));
}

static void ZEND_FASTCALL msWithoutMemoizedTypes(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.withoutMemoizedTypes());
}

static void ZEND_FASTCALL msGetNativeType(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(expr);
	PT_RETURN_VAL(PT_THIS.getNativeType(expr));
}

static void ZEND_FASTCALL msDoNotTreatPhpDocTypesAsCertain(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.doNotTreatPhpDocTypesAsCertain());
}

/* the one Name argument of resolveName() / resolveTypeByName() */
#define PT_MS_PARSE_NAME(var) \
	zval *var; \
	do { \
		zend_class_entry *nameCe_ = pt_class(PT_CLASS_NAME); \
		if (UNEXPECTED(nameCe_ == NULL)) { \
			RETURN_THROWS(); \
		} \
		ZEND_PARSE_PARAMETERS_START(1, 1) \
			Z_PARAM_OBJECT_OF_CLASS(var, nameCe_) \
		ZEND_PARSE_PARAMETERS_END(); \
	} while (0)

static void ZEND_FASTCALL msResolveName(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_NAME(name);
	PT_RETURN_VAL(PT_THIS.resolveName(Z_OBJ_P(name)));
}

static void ZEND_FASTCALL msResolveTypeByName(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_NAME(name);
	PT_RETURN_VAL(PT_THIS.resolveTypeByName(Z_OBJ_P(name)));
}

static void ZEND_FASTCALL msGetParentScope(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getParentScope());
}

static void ZEND_FASTCALL msPushInFunctionCall(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *reflection, *parameter;
	bool rememberTypes;
	if (!zp::parse<zp::Zval, zp::ObjOrNull, zp::Bool>(execute_data, reflection, parameter, rememberTypes)) RETURN_THROWS();
	ZVAL_DEREF(reflection);
	zval nullZv;
	if (parameter == NULL) {
		ZVAL_NULL(&nullZv);
		parameter = &nullZv;
	}
	PT_RETURN_VAL(PT_THIS.pushInFunctionCall(reflection, parameter, rememberTypes));
}

static void ZEND_FASTCALL msPopInFunctionCall(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.popInFunctionCall());
}

static void ZEND_FASTCALL msGetPhpVersion(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getPhpVersion());
}

static void ZEND_FASTCALL msIsParameterValueNullable(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *parameter;
	zend_class_entry *paramCe = pt_class(PT_CLASS_PARAM);
	if (UNEXPECTED(paramCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_OBJECT_OF_CLASS(parameter, paramCe)
	ZEND_PARSE_PARAMETERS_END();
	PT_MS_RETURN_BOOL(PT_THIS.isParameterValueNullable(Z_OBJ_P(parameter), out_));
}

static void ZEND_FASTCALL msGetFunctionType(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *type;
	bool isNullable, isVariadic;
	if (!zp::parse<zp::Zval, zp::Bool, zp::Bool>(execute_data, type, isNullable, isVariadic)) RETURN_THROWS();
	ZVAL_DEREF(type);
	PT_RETURN_VAL(PT_THIS.getFunctionType(type, isNullable, isVariadic));
}

static void ZEND_FASTCALL msGetCurrentExpressionResultStorage(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(PT_THIS.getCurrentExpressionResultStorage());
}

/* the ($functionLike, ?array, ?array) argument list of the two
 * *WithoutReflection() entries */
#define PT_MS_PARSE_FUNCTION_ENTRY(var, classIdx) \
	zval *var, *callableParameters = NULL, *nativeCallableParameters = NULL; \
	do { \
		zend_class_entry *ce_ = pt_class(classIdx); \
		if (UNEXPECTED(ce_ == NULL)) { \
			RETURN_THROWS(); \
		} \
		ZEND_PARSE_PARAMETERS_START(3, 3) \
			Z_PARAM_OBJECT_OF_CLASS(var, ce_) \
			Z_PARAM_ARRAY_OR_NULL(callableParameters) \
			Z_PARAM_ARRAY_OR_NULL(nativeCallableParameters) \
		ZEND_PARSE_PARAMETERS_END(); \
	} while (0)

static void ZEND_FASTCALL msEnterAnonymousFunctionWithoutReflection(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_FUNCTION_ENTRY(closure, PT_CLASS_CLOSURE_EXPR);
	PT_RETURN_VAL(PT_THIS.enterAnonymousFunctionWithoutReflection(Z_OBJ_P(closure), callableParameters, nativeCallableParameters));
}

static void ZEND_FASTCALL msEnterArrowFunctionWithoutReflection(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_FUNCTION_ENTRY(arrowFunction, PT_CLASS_ARROW_FUNCTION);
	PT_RETURN_VAL(PT_THIS.enterArrowFunctionWithoutReflection(Z_OBJ_P(arrowFunction), callableParameters, nativeCallableParameters));
}

static void ZEND_FASTCALL msAssignVariable(INTERNAL_FUNCTION_PARAMETERS)
{
	zend_string *variableName;
	zval *type, *nativeType, *certainty, *intertwinedPropagatedFrom = NULL, *writtenArrayKey = NULL;
	if (!zp::parse<zp::Str, zp::Obj, zp::Obj, zp::Obj, zp::Opt<zp::Arr>, zp::Opt<zp::TypeObjOrNull>>(execute_data, variableName, type, nativeType, certainty, intertwinedPropagatedFrom, writtenArrayKey)) RETURN_THROWS();
	PT_MS_ARRAY_ZVAL(intertwinedPropagatedFrom);
	PT_RETURN_VAL(PT_THIS.assignVariable(variableName, type, nativeType, certainty, intertwinedPropagatedFrom, writtenArrayKey));
}

static void ZEND_FASTCALL msAssignExpression(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *expr, *type, *nativeType;
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
		Z_PARAM_OBJECT(type)
		Z_PARAM_OBJECT(nativeType)
	ZEND_PARSE_PARAMETERS_END();
	PT_RETURN_VAL(PT_THIS.assignExpression(Z_OBJ_P(expr), type, nativeType));
}

static void ZEND_FASTCALL msSpecifyExpressionType(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *expr, *type, *nativeType, *certainty;
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(4, 4)
		Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
		Z_PARAM_OBJECT(type)
		Z_PARAM_OBJECT(nativeType)
		Z_PARAM_OBJECT(certainty)
	ZEND_PARSE_PARAMETERS_END();
	PT_RETURN_VAL(PT_THIS.specifyExpressionType(Z_OBJ_P(expr), type, nativeType, certainty));
}

static void ZEND_FASTCALL msInvalidateExpression(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *expressionToInvalidate, *invalidatingClass = NULL, *preservedPropertyNames = NULL, *writtenArrayKey = NULL;
	bool requireMoreCharacters = false, keepPropertyFetches = false;
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(1, 6)
		Z_PARAM_OBJECT_OF_CLASS(expressionToInvalidate, exprCe)
		Z_PARAM_OPTIONAL
		Z_PARAM_BOOL(requireMoreCharacters)
		Z_PARAM_OBJECT_OR_NULL(invalidatingClass)
		Z_PARAM_BOOL(keepPropertyFetches)
		Z_PARAM_ARRAY_OR_NULL(preservedPropertyNames)
		Z_PARAM_OBJECT_OR_NULL(writtenArrayKey)
	ZEND_PARSE_PARAMETERS_END();
	PT_RETURN_VAL(PT_THIS.invalidateExpression(expressionToInvalidate, requireMoreCharacters, invalidatingClass, keepPropertyFetches, preservedPropertyNames, writtenArrayKey));
}

static void ZEND_FASTCALL msAssignObjectAlias(INTERNAL_FUNCTION_PARAMETERS)
{
	zend_string *variableName;
	zval *assignedExpr, *certainty = NULL;
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(2, 3)
		Z_PARAM_STR(variableName)
		Z_PARAM_OBJECT_OF_CLASS(assignedExpr, exprCe)
		Z_PARAM_OPTIONAL
		Z_PARAM_OBJECT_OR_NULL(certainty)
	ZEND_PARSE_PARAMETERS_END();
	zend_long certaintyValue = PT_TRI_YES;
	if (certainty != NULL) {
		certaintyValue = pt_type_trinary_value(certainty);
		if (UNEXPECTED(certaintyValue < 0)) RETURN_THROWS();
	}
	PT_RETURN_VAL(PT_THIS.assignObjectAlias(variableName, assignedExpr, certaintyValue));
}

static void ZEND_FASTCALL msFilterByTruthyValue(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(expr);
	PT_RETURN_VAL(PT_THIS.filterByValue(Z_OBJ_P(expr), true));
}

static void ZEND_FASTCALL msFilterByFalseyValue(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(expr);
	PT_RETURN_VAL(PT_THIS.filterByValue(Z_OBJ_P(expr), false));
}

static void ZEND_FASTCALL msApplySpecifiedTypes(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *specifiedTypes;
	if (!zp::parse<zp::Obj>(execute_data, specifiedTypes)) RETURN_THROWS();
	PT_RETURN_VAL(PT_THIS.applySpecifiedTypes(specifiedTypes));
}

static void ZEND_FASTCALL msFilterTypeWithMethod(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *typeWithMethod;
	zend_string *methodName;
	if (!zp::parse<zp::Obj, zp::Str>(execute_data, typeWithMethod, methodName)) RETURN_THROWS();
	PT_RETURN_VAL(PT_THIS.filterTypeWithMethod(typeWithMethod, methodName));
}

/* named handlers: the direct entries below identify the native bodies by
 * them */
static void ZEND_FASTCALL msIsInExpressionAssign(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(expr);
	PT_MS_RETURN_BOOL(PT_THIS.isInExpressionAssign(Z_OBJ_P(expr), out_));
}

static void ZEND_FASTCALL msIsInTrait(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_MS_RETURN_BOOL(PT_THIS.isInTrait(out_));
}

/* whether the scope's method of that (lowercase literal) name is the one
 * MutatingScope declares: exactly a MutatingScope, or a subclass inheriting
 * it — NodeCallbackScope for every method it does not override — memoized
 * per expansion (PT_TYPE_METHOD_INHERITED), so a direct entry takes the
 * native body for such a receiver without a function-table lookup per call */
#define PT_MS_INHERITS(scope, lcname) (EXPECTED((scope)->ce == pt_ce_mutating_scope) || PT_TYPE_METHOD_INHERITED((scope), pt_ce_mutating_scope, PT_LC(lcname)))

/* {{{ direct entries for native callers (ClassStatementsGatherer.cpp): the
 * native body while the scope's method is still the native handler (a
 * MutatingScope, or a subclass not overriding it such as NodeCallbackScope),
 * the method by name otherwise */

static bool msCallBool(zend_object *scope, const char *lcname, size_t len, uint32_t argc, zval *argv, bool &out)
{
	zv::Val result = pt_type_call(scope, lcname, len, argc, argv);
	if (UNEXPECTED(result.isUndef())) return false;
	out = zend_is_true(result.raw());
	return true;
}

bool pt_mutating_scope_is_in_expression_assign(zend_object *scope, zend_object *expr, bool &out)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("isinexpressionassign"), msIsInExpressionAssign))) return MutatingScope(scope).isInExpressionAssign(expr, out);
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	return msCallBool(scope, PT_LC("isinexpressionassign"), 1, &exprZv, out);
}

bool pt_mutating_scope_is_in_trait(zend_object *scope, bool &out)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("isintrait"), msIsInTrait))) return MutatingScope(scope).isInTrait(out);
	return msCallBool(scope, PT_LC("isintrait"), 0, NULL, out);
}

bool pt_mutating_scope_is_in_anonymous_function(zend_object *scope, bool &out)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("isinanonymousfunction"), msIsInAnonymousFunction))) {
		out = MutatingScope(scope).isInAnonymousFunction();
		return true;
	}
	return msCallBool(scope, PT_LC("isinanonymousfunction"), 0, NULL, out);
}

zv::Val pt_mutating_scope_get_function(zend_object *scope)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("getfunction"), msGetFunction))) return MutatingScope(scope).getFunction();
	return pt_type_call(scope, PT_LC("getfunction"), 0, NULL);
}

/* the engine ports' reads (Engine.h): exactly a MutatingScope takes the
 * native body without a lookup, a subclass inheriting the method too */
zv::Val pt_mutating_scope_do_not_treat_phpdoc_types_as_certain(zend_object *scope)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("donottreatphpdoctypesascertain"), msDoNotTreatPhpDocTypesAsCertain))) return MutatingScope(scope).doNotTreatPhpDocTypesAsCertain();
	return pt_type_call(scope, PT_LC("donottreatphpdoctypesascertain"), 0, NULL);
}

bool pt_mutating_scope_changes_types_tracked_by(zend_object *scope, zend_object *before, bool &out)
{
	return MutatingScope(scope).changesTypesTrackedBy(before, out);
}

bool pt_mutating_scope_tracks_same_types_in(zend_object *scope, zval *expr, zend_object *other, bool useNativeTypes, bool &out)
{
	return MutatingScope(scope).tracksSameTypesIn(expr, other, useNativeTypes, out);
}

bool pt_mutating_scope_contains_changes_between(zend_object *scope, zend_object *before, zend_object *after, bool &out)
{
	return MutatingScope(scope).containsChangesBetween(before, after, out);
}

zv::Val pt_mutating_scope_has_variable_type(zend_object *scope, zend_string *variableName)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("hasvariabletype"), msHasVariableType))) return MutatingScope(scope).hasVariableType(variableName);
	zval nameZv;
	ZVAL_STR(&nameZv, variableName);
	return pt_type_call(scope, PT_LC("hasvariabletype"), 1, &nameZv);
}

zv::Val pt_mutating_scope_get_variable_type(zend_object *scope, zend_string *variableName)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("getvariabletype"), msGetVariableType))) return MutatingScope(scope).getVariableType(variableName);
	zval nameZv;
	ZVAL_STR(&nameZv, variableName);
	return pt_type_call(scope, PT_LC("getvariabletype"), 1, &nameZv);
}

zv::Val pt_mutating_scope_apply_specified_types(zend_object *scope, zval *specifiedTypes)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("applyspecifiedtypes"), msApplySpecifiedTypes))) return MutatingScope(scope).applySpecifiedTypes(specifiedTypes);
	return pt_type_call(scope, PT_LC("applyspecifiedtypes"), 1, specifiedTypes);
}

/* the scope reads of the analyser value classes (IssetabilityDescriptor.cpp),
 * the same way ($node / $expr an Expr) */
zend_long pt_mutating_scope_has_expression_type(zend_object *scope, zval *node)
{
	/* the PT_TRI_* value straight out of the singleton the body answers with */
	zv::Val result = pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("hasexpressiontype"), msHasExpressionType, 1, node, [&]() { return MutatingScope(scope).hasExpressionType(Z_OBJ_P(node)); });
	if (UNEXPECTED(result.isUndef())) return -1;
	return pt_type_trinary_value(result.raw());
}

zv::Val pt_mutating_scope_get_type(zend_object *scope, zval *node)
{
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_get_type(scope, Z_OBJ_P(node));
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("gettype"), msGetType, 1, node, [&]() { return MutatingScope(scope).getType(Z_OBJ_P(node)); });
}

zv::Val pt_mutating_scope_get_native_type(zend_object *scope, zval *expr)
{
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_get_native_type(scope, Z_OBJ_P(expr));
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("getnativetype"), msGetNativeType, 1, expr, [&]() { return MutatingScope(scope).getNativeType(expr); });
}

/* the template-inference and merge entries of the statement results
 * (InternalStatementResult.cpp): addTemplateArgumentConstraints() and
 * mergeWith() by their named handlers, getTemplateArgumentConstraints() by
 * its generated one; $constraints / $otherScope IS_NULL or NULL for null */
static void ZEND_FASTCALL msAddTemplateArgumentConstraints(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *constraints;
	if (!zp::parse<zp::ObjOrNull>(execute_data, constraints)) RETURN_THROWS();
	zval nullZv;
	if (constraints == NULL) {
		ZVAL_NULL(&nullZv);
		constraints = &nullZv;
	}
	PT_RETURN_VAL(PT_THIS.addTemplateArgumentConstraints(constraints));
}

static void ZEND_FASTCALL msMergeWith(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *otherScope;
	bool preserveVacuousConditionals = false;
	bool joinsIterations = false;
	zval *branchedFrom = NULL;
	ZEND_PARSE_PARAMETERS_START(1, 4)
		Z_PARAM_OBJECT_OF_CLASS_OR_NULL(otherScope, pt_ce_mutating_scope)
		Z_PARAM_OPTIONAL
		Z_PARAM_BOOL(preserveVacuousConditionals)
		Z_PARAM_BOOL(joinsIterations)
		Z_PARAM_OBJECT_OF_CLASS_OR_NULL(branchedFrom, pt_ce_mutating_scope)
	ZEND_PARSE_PARAMETERS_END();
	PT_RETURN_VAL(PT_THIS.mergeWith(otherScope, preserveVacuousConditionals, joinsIterations, branchedFrom));
}

zv::Val pt_mutating_scope_get_template_argument_constraints(zend_object *scope)
{
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("gettemplateargumentconstraints"), &reg::detail::Bound<&MutatingScope::getTemplateArgumentConstraints>::handle, 0, NULL, [&]() { return MutatingScope(scope).getTemplateArgumentConstraints(); });
}

zv::Val pt_mutating_scope_add_template_argument_constraints(zend_object *scope, zval *constraints)
{
	zval nullZv;
	if (constraints == NULL) {
		ZVAL_NULL(&nullZv);
		constraints = &nullZv;
	}
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("addtemplateargumentconstraints"), msAddTemplateArgumentConstraints, 1, constraints, [&]() { return MutatingScope(scope).addTemplateArgumentConstraints(constraints); });
}

/* the template-frame reads of TemplateArgumentFrame::returnTypeOfCall()
 * (TemplateArgumentFrame.cpp) */
zv::Val pt_mutating_scope_get_current_template_argument_frame(zend_object *scope)
{
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("getcurrenttemplateargumentframe"), &reg::detail::Bound<&MutatingScope::getCurrentTemplateArgumentFrame>::handle, 0, NULL, [&]() { return MutatingScope(scope).getCurrentTemplateArgumentFrame(); });
}

zv::Val pt_mutating_scope_get_current_body_frame(zend_object *scope)
{
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("getcurrentbodyframe"), &reg::detail::Bound<&MutatingScope::getCurrentBodyFrame>::handle, 0, NULL, [&]() { return MutatingScope(scope).getCurrentBodyFrame(); });
}

zv::Val pt_mutating_scope_forget_mutable_property_fetches(zend_object *scope)
{
	return pt_this_call(scope, scope->ce == pt_ce_mutating_scope, PT_LC("forgetmutablepropertyfetches"), &reg::detail::Bound<&MutatingScope::forgetMutablePropertyFetches>::handle, 0, NULL, [&]() { return MutatingScope(scope).forgetMutablePropertyFetches(); });
}

zend_long pt_mutating_scope_php_versions_trinary(zend_object *scope, const char *lcMethod, size_t lcMethodLength)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope)) return MutatingScope(scope).phpVersionsTrinary(lcMethod, lcMethodLength);
	zv::Val phpVersions = pt_type_call(scope, PT_LC("getphpversion"), 0, NULL);
	if (UNEXPECTED(phpVersions.isUndef())) return -1;
	if (UNEXPECTED(Z_TYPE_P(phpVersions.raw()) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function %s() on %s", lcMethod, zend_zval_value_name(phpVersions.raw()));
		return -1;
	}
	return pt_type_call_trinary(Z_OBJ_P(phpVersions.raw()), lcMethod, lcMethodLength, 0, NULL);
}

bool pt_mutating_scope_native_types_promoted(zend_object *scope, bool &out)
{
	return MutatingScope::scopeNativeTypesPromoted(scope, out);
}

zv::Val pt_mutating_scope_merge_with(zend_object *scope, zval *otherScope, bool preserveVacuousConditionals, bool joinsIterations, zval *branchedFrom)
{
	if (otherScope != NULL && Z_TYPE_P(otherScope) == IS_NULL) {
		otherScope = NULL;
	}
	if (branchedFrom != NULL && Z_TYPE_P(branchedFrom) == IS_NULL) {
		branchedFrom = NULL;
	}
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("mergewith"), msMergeWith))) {
		/* the handler's Z_PARAM_OBJECT_OF_CLASS_OR_NULL check */
		if (EXPECTED((otherScope == NULL || instanceof_function(Z_OBJCE_P(otherScope), pt_ce_mutating_scope))
			&& (branchedFrom == NULL || instanceof_function(Z_OBJCE_P(branchedFrom), pt_ce_mutating_scope)))) return MutatingScope(scope).mergeWith(otherScope, preserveVacuousConditionals, joinsIterations, branchedFrom);
	}
	zval argv[4];
	if (otherScope != NULL) {
		ZVAL_COPY_VALUE(&argv[0], otherScope);
	} else {
		ZVAL_NULL(&argv[0]);
	}
	ZVAL_BOOL(&argv[1], preserveVacuousConditionals);
	ZVAL_BOOL(&argv[2], joinsIterations);
	if (branchedFrom != NULL) {
		ZVAL_COPY_VALUE(&argv[3], branchedFrom);
	} else {
		ZVAL_NULL(&argv[3]);
	}
	return pt_type_call(scope, PT_LC("mergewith"), 4, argv);
}

/* the entries the helper ports call (MethodCallReturnTypeHelper.cpp,
 * MethodThrowPointHelper.cpp, the narrowing helpers and augments,
 * TypeSpecifier.cpp): the same contract, with the exact class tested before
 * the function-table probe */

static void ZEND_FASTCALL msGetStateType(INTERNAL_FUNCTION_PARAMETERS)
{
	PT_MS_PARSE_EXPR(expr);
	PT_RETURN_VAL(PT_THIS.getStateType(Z_OBJ_P(expr)));
}

static void ZEND_FASTCALL msSpecifyTypesOfNewWorldHandlerNode(INTERNAL_FUNCTION_PARAMETERS)
{
	zval *node, *context;
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_OBJECT_OF_CLASS(node, exprCe)
		Z_PARAM_OBJECT(context)
	ZEND_PARSE_PARAMETERS_END();
	PT_RETURN_VAL(PT_THIS.specifyTypesOfNewWorldHandlerNode(Z_OBJ_P(node), context));
}

/* whether the scope's method is MutatingScope's own handler: exactly a
 * MutatingScope, or a subclass inheriting it (NodeCallbackScope) — memoized
 * per expansion (PT_TYPE_METHOD_IS) */
#define PT_MS_NATIVE(scope, ...) (EXPECTED((scope)->ce == pt_ce_mutating_scope) || PT_TYPE_METHOD_IS((scope), __VA_ARGS__))

zv::Val pt_mutating_scope_filter_type_with_method(zend_object *scope, zval *typeWithMethod, zend_string *methodName)
{
	if (EXPECTED(Z_TYPE_P(typeWithMethod) == IS_OBJECT) && PT_MS_NATIVE(scope, PT_LC("filtertypewithmethod"), msFilterTypeWithMethod)) return MutatingScope(scope).filterTypeWithMethod(typeWithMethod, methodName);
	zv::Args args{typeWithMethod, methodName};
	return pt_type_call(scope, PT_LC("filtertypewithmethod"), 2, args);
}

zv::Val pt_mutating_scope_get_method_reflection(zend_object *scope, zval *typeWithMethod, zend_string *methodName)
{
	if (EXPECTED(Z_TYPE_P(typeWithMethod) == IS_OBJECT) && PT_MS_NATIVE(scope, PT_LC("getmethodreflection"), &reg::detail::Bound<&MutatingScope::getMethodReflection, zp::Obj, zp::Str>::handle)) return MutatingScope(scope).getMethodReflection(typeWithMethod, methodName);
	zv::Args args{typeWithMethod, methodName};
	return pt_type_call(scope, PT_LC("getmethodreflection"), 2, args);
}

zv::Val pt_mutating_scope_get_state_type(zend_object *scope, zend_object *expr)
{
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) return zv::Val();
	if (EXPECTED(instanceof_function(expr->ce, exprCe)) && PT_MS_NATIVE(scope, PT_LC("getstatetype"), msGetStateType)) return MutatingScope(scope).getStateType(expr);
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	return pt_type_call(scope, PT_LC("getstatetype"), 1, &exprZv);
}

zv::Val pt_mutating_scope_get_conditional_expressions(zend_object *scope)
{
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("getconditionalexpressions"), &reg::detail::Bound<&MutatingScope::getConditionalExpressions>::handle))) return MutatingScope(scope).getConditionalExpressions();
	return pt_type_call(scope, PT_LC("getconditionalexpressions"), 0, NULL);
}

zv::Val pt_mutating_scope_get_current_expression_result_storage(zend_object *scope)
{
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("getcurrentexpressionresultstorage"), &reg::detail::Bound<&MutatingScope::getCurrentExpressionResultStorage>::handle))) return MutatingScope(scope).getCurrentExpressionResultStorage();
	return pt_type_call(scope, PT_LC("getcurrentexpressionresultstorage"), 0, NULL);
}

zv::Val pt_mutating_scope_resolve_type_by_name(zend_object *scope, zend_object *name)
{
	zend_class_entry *nameCe = pt_class(PT_CLASS_NAME);
	if (UNEXPECTED(nameCe == NULL)) return zv::Val();
	if (EXPECTED(instanceof_function(name->ce, nameCe)) && PT_MS_NATIVE(scope, PT_LC("resolvetypebyname"), msResolveTypeByName)) return MutatingScope(scope).resolveTypeByName(name);
	zval nameZv;
	ZVAL_OBJ(&nameZv, name);
	return pt_type_call(scope, PT_LC("resolvetypebyname"), 1, &nameZv);
}

zv::Val pt_mutating_scope_specify_types_of_new_world_handler_node(zend_object *scope, zend_object *node, zval *context)
{
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) return zv::Val();
	if (EXPECTED(instanceof_function(node->ce, exprCe) && Z_TYPE_P(context) == IS_OBJECT) && PT_MS_NATIVE(scope, PT_LC("specifytypesofnewworldhandlernode"), msSpecifyTypesOfNewWorldHandlerNode)) return MutatingScope(scope).specifyTypesOfNewWorldHandlerNode(node, context);
	zv::Args args{node, context};
	return pt_type_call(scope, PT_LC("specifytypesofnewworldhandlernode"), 2, args);
}

/* the statement handlers' reads (ExpressionHandler.cpp, ...) */
zv::Val pt_mutating_scope_get_anonymous_function_reflection(zend_object *scope)
{
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("getanonymousfunctionreflection"), &reg::detail::Bound<&MutatingScope::getAnonymousFunctionReflection>::handle))) return MutatingScope(scope).getAnonymousFunctionReflection();
	return pt_type_call(scope, PT_LC("getanonymousfunctionreflection"), 0, NULL);
}

/* the statement handlers' scope derivations (ClassMethodHandler.cpp,
 * FunctionHandler.cpp, ClassLikeHandler.cpp): the native body for exactly a
 * MutatingScope whose arguments pass the glue's parameter checks, the method
 * by name otherwise (which raises the checks' errors) */

namespace {

inline bool msIsObjectOrNull(zval *value) { return Z_TYPE_P(value) == IS_OBJECT || Z_TYPE_P(value) == IS_NULL; }
inline bool msIsStringOrNull(zval *value) { return Z_TYPE_P(value) == IS_STRING || Z_TYPE_P(value) == IS_NULL; }
inline bool msIsBool(zval *value) { return Z_TYPE_P(value) == IS_TRUE || Z_TYPE_P(value) == IS_FALSE; }
inline bool msIsBoolOrNull(zval *value) { return msIsBool(value) || Z_TYPE_P(value) == IS_NULL; }

} // namespace

zv::Val pt_mutating_scope_enter_class_method(zend_object *scope, zval *argv)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope
		&& Z_TYPE(argv[0]) == IS_OBJECT && Z_TYPE(argv[1]) == IS_OBJECT && Z_TYPE(argv[2]) == IS_ARRAY
		&& msIsObjectOrNull(&argv[3]) && msIsObjectOrNull(&argv[4]) && msIsStringOrNull(&argv[5])
		&& msIsBool(&argv[6]) && msIsBool(&argv[7]) && msIsBool(&argv[8]) && msIsBoolOrNull(&argv[9]) && msIsBool(&argv[10])
		&& msIsObjectOrNull(&argv[11]) && msIsObjectOrNull(&argv[12]) && msIsStringOrNull(&argv[13])
		&& Z_TYPE(argv[14]) == IS_ARRAY && Z_TYPE(argv[15]) == IS_ARRAY && Z_TYPE(argv[16]) == IS_ARRAY
		&& msIsBool(&argv[17]) && msIsObjectOrNull(&argv[18]) && Z_TYPE(argv[19]) == IS_ARRAY && Z_TYPE(argv[20]) == IS_ARRAY)) {
		return MutatingScope(scope).enterClassMethod(&argv[0], &argv[1], &argv[2], &argv[3], &argv[4], &argv[5], Z_TYPE(argv[6]) == IS_TRUE, Z_TYPE(argv[7]) == IS_TRUE, Z_TYPE(argv[8]) == IS_TRUE, &argv[9], Z_TYPE(argv[10]) == IS_TRUE, &argv[11], &argv[12], &argv[13], &argv[14], &argv[15], &argv[16], Z_TYPE(argv[17]) == IS_TRUE, &argv[18], &argv[19], &argv[20]);
	}
	return pt_type_call(scope, PT_LC("enterclassmethod"), 21, argv);
}

zv::Val pt_mutating_scope_enter_function(zend_object *scope, zval *argv)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope
		&& Z_TYPE(argv[0]) == IS_OBJECT && Z_TYPE(argv[1]) == IS_OBJECT && Z_TYPE(argv[2]) == IS_ARRAY
		&& msIsObjectOrNull(&argv[3]) && msIsObjectOrNull(&argv[4]) && msIsStringOrNull(&argv[5])
		&& msIsBool(&argv[6]) && msIsBool(&argv[7]) && msIsBoolOrNull(&argv[8]) && msIsBool(&argv[9])
		&& msIsObjectOrNull(&argv[10]) && msIsStringOrNull(&argv[11])
		&& Z_TYPE(argv[12]) == IS_ARRAY && Z_TYPE(argv[13]) == IS_ARRAY && Z_TYPE(argv[14]) == IS_ARRAY && Z_TYPE(argv[15]) == IS_ARRAY && Z_TYPE(argv[16]) == IS_ARRAY)) {
		return MutatingScope(scope).enterFunction(&argv[0], &argv[1], &argv[2], &argv[3], &argv[4], &argv[5], Z_TYPE(argv[6]) == IS_TRUE, Z_TYPE(argv[7]) == IS_TRUE, &argv[8], Z_TYPE(argv[9]) == IS_TRUE, &argv[10], &argv[11], &argv[12], &argv[13], &argv[14], &argv[15], &argv[16]);
	}
	return pt_type_call(scope, PT_LC("enterfunction"), 17, argv);
}

zv::Val pt_mutating_scope_enter_class(zend_object *scope, zval *classReflection)
{
	zend_class_entry *classReflectionCe = msClassReflectionCe();
	if (EXPECTED(scope->ce == pt_ce_mutating_scope && classReflectionCe != NULL && Z_TYPE_P(classReflection) == IS_OBJECT && instanceof_function(Z_OBJCE_P(classReflection), classReflectionCe))) return MutatingScope(scope).enterClass(classReflection);
	return pt_type_call(scope, PT_LC("enterclass"), 1, classReflection);
}

zv::Val pt_mutating_scope_remember_constructor_scope(zend_object *scope)
{
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("rememberconstructorscope"), &reg::detail::Bound<&MutatingScope::rememberConstructorScope>::handle))) return MutatingScope(scope).rememberConstructorScope();
	return pt_type_call(scope, PT_LC("rememberconstructorscope"), 0, NULL);
}

zv::Val pt_mutating_scope_invalidate_existence_check_expressions(zend_object *scope, zval *functionNames, zval *declaredSymbolName)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope && Z_TYPE_P(functionNames) == IS_ARRAY && msIsStringOrNull(declaredSymbolName))) return MutatingScope(scope).invalidateExistenceCheckExpressions(functionNames, declaredSymbolName);
	zv::Args args{functionNames, declaredSymbolName};
	return pt_type_call(scope, PT_LC("invalidateexistencecheckexpressions"), 2, args);
}

zv::Val pt_mutating_scope_get_namespace(zend_object *scope)
{
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("getnamespace"), msGetNamespace))) return MutatingScope(scope).getNamespace();
	return pt_type_call(scope, PT_LC("getnamespace"), 0, NULL);
}

/* the entries ArgumentsHandler.cpp calls: the same contract (the exact class
 * first; a named handler probed for a subclass where the registration has
 * one, the method by name otherwise) */

zv::Val pt_mutating_scope_push_in_function_call(zend_object *scope, zval *reflection, zval *parameter, bool rememberTypes)
{
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_push_in_function_call(scope, reflection, parameter, rememberTypes);
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("pushinfunctioncall"), msPushInFunctionCall))) return MutatingScope(scope).pushInFunctionCall(reflection, parameter, rememberTypes);
	zv::Args args{reflection, parameter, rememberTypes};
	return pt_type_call(scope, PT_LC("pushinfunctioncall"), 3, args);
}

zv::Val pt_mutating_scope_pop_in_function_call(zend_object *scope)
{
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_pop_in_function_call(scope);
	if (EXPECTED(PT_MS_NATIVE(scope, PT_LC("popinfunctioncall"), msPopInFunctionCall))) return MutatingScope(scope).popInFunctionCall();
	return pt_type_call(scope, PT_LC("popinfunctioncall"), 0, NULL);
}

zv::Val pt_mutating_scope_with_closure_bind_scope_classes(zend_object *scope, zval *scopeClasses)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope && Z_TYPE_P(scopeClasses) == IS_ARRAY)) return MutatingScope(scope).withClosureBindScopeClasses(scopeClasses);
	return pt_type_call(scope, PT_LC("withclosurebindscopeclasses"), 1, scopeClasses);
}

zv::Val pt_mutating_scope_restore_this(zend_object *scope, zval *restoreThisScope)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope && Z_TYPE_P(restoreThisScope) == IS_OBJECT && instanceof_function(Z_OBJCE_P(restoreThisScope), pt_ce_mutating_scope))) return MutatingScope(scope).restoreThis(Z_OBJ_P(restoreThisScope));
	return pt_type_call(scope, PT_LC("restorethis"), 1, restoreThisScope);
}

zv::Val pt_mutating_scope_get_iterable_value_type(zend_object *scope, zval *type)
{
	if (EXPECTED(PT_MS_INHERITS(scope, "getiterablevaluetype") && Z_TYPE_P(type) == IS_OBJECT)) return MutatingScope(scope).getIterableValueType(type);
	return pt_type_call(scope, PT_LC("getiterablevaluetype"), 1, type);
}

zv::Val pt_mutating_scope_get_iterable_key_type(zend_object *scope, zval *type)
{
	if (EXPECTED(PT_MS_INHERITS(scope, "getiterablekeytype") && Z_TYPE_P(type) == IS_OBJECT)) return MutatingScope(scope).getIterableKeyType(type);
	return pt_type_call(scope, PT_LC("getiterablekeytype"), 1, type);
}
/* }}} */

/* {{{ direct entries for the NodeScopeResolver / StatementsHandler /
 * NonNullabilityHelper ports: a MutatingScope, or a subclass inheriting the
 * method (PT_MS_INHERITS), takes the native body, anything else
 * (NodeCallbackScope's overrides, a third-party subclass's) the method
 * through its class entry */

namespace {

inline bool msExact(zend_object *scope)
{
	return EXPECTED(scope->ce == pt_ce_mutating_scope);
}

[[nodiscard]] bool msCallBoolResult(zend_object *scope, const char *lcname, size_t len, uint32_t argc, zval *argv, bool &out)
{
	zv::Val result = pt_type_call(scope, lcname, len, argc, argv);
	if (UNEXPECTED(result.isUndef())) return false;
	out = Z_TYPE_P(result.raw()) == IS_TRUE;
	return true;
}

} // namespace

zv::Val pt_mutating_scope_to_node_callback_scope(zend_object *scope)
{
	if (scope->ce == pt_ce_node_callback_scope) {
		zval z;
		ZVAL_OBJ_COPY(&z, scope);
		return zv::Val::adopt(z);
	}
	if (PT_MS_INHERITS(scope, "tonodecallbackscope")) return MutatingScope(scope).toNodeCallbackScope();
	return pt_type_call(scope, PT_LC("tonodecallbackscope"), 0, NULL);
}

bool pt_mutating_scope_push_expression_result_storage(zend_object *scope, zval *storage)
{
	if (PT_MS_INHERITS(scope, "pushexpressionresultstorage")) return MutatingScope(scope).pushExpressionResultStorage(storage);
	return !pt_type_call(scope, PT_LC("pushexpressionresultstorage"), 1, storage).isUndef();
}

bool pt_mutating_scope_pop_expression_result_storage(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "popexpressionresultstorage")) return MutatingScope(scope).popExpressionResultStorage();
	return !pt_type_call(scope, PT_LC("popexpressionresultstorage"), 0, NULL).isUndef();
}

zv::Val pt_mutating_scope_exit_first_level_statements(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "exitfirstlevelstatements")) return MutatingScope(scope).exitFirstLevelStatements();
	return pt_type_call(scope, PT_LC("exitfirstlevelstatements"), 0, NULL);
}

zv::Val pt_mutating_scope_with_template_argument_frame(zend_object *scope, zval *frame)
{
	if (PT_MS_INHERITS(scope, "withtemplateargumentframe")) return MutatingScope(scope).withTemplateArgumentFrame(frame);
	return pt_type_call(scope, PT_LC("withtemplateargumentframe"), 1, frame);
}

zv::Val pt_mutating_scope_with_template_argument_constraints(zend_object *scope, zval *constraints)
{
	if (PT_MS_INHERITS(scope, "withtemplateargumentconstraints")) return MutatingScope(scope).withTemplateArgumentConstraints(constraints);
	return pt_type_call(scope, PT_LC("withtemplateargumentconstraints"), 1, constraints);
}

zv::Val pt_mutating_scope_get_narrowed_from_type(zend_object *scope, zend_object *expr)
{
	if (PT_MS_INHERITS(scope, "getnarrowedfromtype")) return MutatingScope(scope).getNarrowedFromType(expr);
	zv::Args argv{expr};
	return pt_type_call(scope, PT_LC("getnarrowedfromtype"), 1, argv);
}

zv::Val pt_mutating_scope_assign_narrowed_from(zend_object *scope, zend_string *variableName, zval *assignedExpr)
{
	if (PT_MS_INHERITS(scope, "assignnarrowedfrom")) return MutatingScope(scope).assignNarrowedFrom(variableName, assignedExpr);
	zv::Args argv{variableName, assignedExpr};
	return pt_type_call(scope, PT_LC("assignnarrowedfrom"), 2, argv);
}

zv::Val pt_mutating_scope_assign_value_copy(zend_object *scope, zval *expr, zval *assignedExpr)
{
	if (PT_MS_INHERITS(scope, "assignvaluecopy")) return MutatingScope(scope).assignValueCopy(expr, assignedExpr);
	zv::Args argv{expr, assignedExpr};
	return pt_type_call(scope, PT_LC("assignvaluecopy"), 2, argv);
}

zv::Val pt_mutating_scope_assign_foreach_value_id(zend_object *scope, zend_string *variableName, zend_long valueId)
{
	if (PT_MS_INHERITS(scope, "assignforeachvalueid")) return MutatingScope(scope).assignForeachValueId(variableName, valueId);
	zv::Args argv{variableName, valueId};
	return pt_type_call(scope, PT_LC("assignforeachvalueid"), 2, argv);
}

bool pt_mutating_scope_get_variable_value_id(zend_object *scope, zend_string *variableName, zend_long &out)
{
	if (PT_MS_INHERITS(scope, "getvariablevalueid")) return MutatingScope(scope).getVariableValueId(variableName, out);
	zv::Args argv{variableName};
	zv::Val valueId = pt_type_call(scope, PT_LC("getvariablevalueid"), 1, argv);
	if (UNEXPECTED(valueId.isUndef())) return false;
	out = Z_TYPE_P(valueId.raw()) == IS_LONG ? Z_LVAL_P(valueId.raw()) : 0;
	return true;
}

bool pt_mutating_scope_shares_same_values_as(zend_object *scope, zend_object *other, zval *variableNames, bool &out)
{
	if (PT_MS_INHERITS(scope, "sharessamevaluesas")) return MutatingScope(scope).sharesSameValuesAs(other, Z_ARRVAL_P(variableNames), out);
	zv::Args argv{other, variableNames};
	return msCallBoolResult(scope, PT_LC("sharessamevaluesas"), 2, argv, out);
}

zv::Val pt_mutating_scope_get_tracked_expression_type(zend_object *scope, zend_object *expr)
{
	if (PT_MS_INHERITS(scope, "gettrackedexpressiontype")) return MutatingScope(scope).getTrackedExpressionType(expr);
	zv::Args argv{expr};
	return pt_type_call(scope, PT_LC("gettrackedexpressiontype"), 1, argv);
}

bool pt_mutating_scope_equals(zend_object *scope, zend_object *otherScope, bool &out)
{
	if (PT_MS_INHERITS(scope, "equals")) return MutatingScope(scope).equals(otherScope, out);
	zv::Args argv{otherScope};
	return msCallBoolResult(scope, PT_LC("equals"), 1, argv, out);
}

zv::Val pt_mutating_scope_generalize_with(zend_object *scope, zend_object *otherScope)
{
	if (PT_MS_INHERITS(scope, "generalizewith")) return MutatingScope(scope).generalizeWith(otherScope, NULL);
	zv::Args argv{otherScope};
	return pt_type_call(scope, PT_LC("generalizewith"), 1, argv);
}

zv::Val pt_mutating_scope_get_differing_variable_roots(zend_object *scope, zend_object *other)
{
	if (PT_MS_INHERITS(scope, "getdifferingvariableroots")) return MutatingScope(scope).getDifferingVariableRoots(other);
	zv::Args argv{other};
	return pt_type_call(scope, PT_LC("getdifferingvariableroots"), 1, argv);
}

zv::Val pt_mutating_scope_get_differing_conditional_guard_roots(zend_object *scope, zend_object *other)
{
	if (PT_MS_INHERITS(scope, "getdifferingconditionalguardroots")) return MutatingScope(scope).getDifferingConditionalGuardRoots(other);
	zv::Args argv{other};
	return pt_type_call(scope, PT_LC("getdifferingconditionalguardroots"), 1, argv);
}

zv::Val pt_mutating_scope_with_recorded_statement_delta(zend_object *scope, zend_object *recordedEntry, zend_object *recordedExit)
{
	if (PT_MS_INHERITS(scope, "withrecordedstatementdelta")) return MutatingScope(scope).withRecordedStatementDelta(recordedEntry, recordedExit);
	zv::Args argv{recordedEntry, recordedExit};
	return pt_type_call(scope, PT_LC("withrecordedstatementdelta"), 2, argv);
}

zv::Val pt_mutating_scope_set_allowed_undefined_expression(zend_object *scope, zend_object *expr)
{
	if (PT_MS_INHERITS(scope, "setallowedundefinedexpression")) return MutatingScope(scope).setAllowedUndefinedExpression(expr);
	zv::Args argv{expr};
	return pt_type_call(scope, PT_LC("setallowedundefinedexpression"), 1, argv);
}

zv::Val pt_mutating_scope_unset_allowed_undefined_expression(zend_object *scope, zend_object *expr)
{
	if (PT_MS_INHERITS(scope, "unsetallowedundefinedexpression")) return MutatingScope(scope).unsetAllowedUndefinedExpression(expr);
	zv::Args argv{expr};
	return pt_type_call(scope, PT_LC("unsetallowedundefinedexpression"), 1, argv);
}

bool pt_mutating_scope_is_undefined_expression_allowed(zend_object *scope, zend_object *expr, bool &out)
{
	if (PT_MS_INHERITS(scope, "isundefinedexpressionallowed")) return MutatingScope(scope).isUndefinedExpressionAllowed(expr, out);
	zv::Args argv{expr};
	return msCallBoolResult(scope, PT_LC("isundefinedexpressionallowed"), 1, argv, out);
}

zv::Val pt_mutating_scope_break_reference(zend_object *scope, zval *expr)
{
	if (PT_MS_INHERITS(scope, "breakreference")) return MutatingScope(scope).breakReference(expr);
	return pt_type_call(scope, PT_LC("breakreference"), 1, expr);
}

zv::Val pt_mutating_scope_get_anonymous_function_return_type(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "getanonymousfunctionreturntype")) return MutatingScope(scope).getAnonymousFunctionReturnType();
	return pt_type_call(scope, PT_LC("getanonymousfunctionreturntype"), 0, NULL);
}

bool pt_mutating_scope_is_in_class(zend_object *scope, bool &out)
{
	if (PT_MS_INHERITS(scope, "isinclass")) return MutatingScope(scope).isInClass(out);
	return msCallBoolResult(scope, PT_LC("isinclass"), 0, NULL, out);
}

zv::Val pt_mutating_scope_get_class_reflection(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "getclassreflection")) return MutatingScope(scope).getClassReflection();
	return pt_type_call(scope, PT_LC("getclassreflection"), 0, NULL);
}

zv::Val pt_mutating_scope_get_trait_reflection(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "gettraitreflection")) return MutatingScope(scope).getTraitReflection();
	return pt_type_call(scope, PT_LC("gettraitreflection"), 0, NULL);
}

zv::Val pt_mutating_scope_get_file(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "getfile")) return MutatingScope(scope).getFile();
	return pt_type_call(scope, PT_LC("getfile"), 0, NULL);
}

bool pt_mutating_scope_can_any_variable_exist(zend_object *scope, bool &out)
{
	if (PT_MS_INHERITS(scope, "cananyvariableexist")) return MutatingScope(scope).canAnyVariableExist(out);
	return msCallBoolResult(scope, PT_LC("cananyvariableexist"), 0, NULL, out);
}

zv::Val pt_mutating_scope_assign_variable(zend_object *scope, zend_string *variableName, zval *type, zval *nativeType, zval *certainty, zval *writtenArrayKey)
{
	if (PT_MS_INHERITS(scope, "assignvariable")) {
		zval intertwinedPropagatedFrom;
		ZVAL_EMPTY_ARRAY(&intertwinedPropagatedFrom);
		return MutatingScope(scope).assignVariable(variableName, type, nativeType, certainty, &intertwinedPropagatedFrom, writtenArrayKey);
	}
	if (writtenArrayKey != NULL) {
		zval emptyArray;
		ZVAL_EMPTY_ARRAY(&emptyArray);
		zv::Args argv{variableName, type, nativeType, certainty, &emptyArray, writtenArrayKey};
		return pt_type_call(scope, PT_LC("assignvariable"), 6, argv);
	}
	zv::Args argv{variableName, type, nativeType, certainty};
	return pt_type_call(scope, PT_LC("assignvariable"), 4, argv);
}

zv::Val pt_mutating_scope_assign_expression(zend_object *scope, zend_object *expr, zval *type, zval *nativeType)
{
	if (PT_MS_INHERITS(scope, "assignexpression")) return MutatingScope(scope).assignExpression(expr, type, nativeType);
	zv::Args argv{expr, type, nativeType};
	return pt_type_call(scope, PT_LC("assignexpression"), 3, argv);
}

zv::Val pt_mutating_scope_assign_object_alias(zend_object *scope, zend_string *variableName, zval *assignedExpr, zend_long certainty)
{
	if (PT_MS_INHERITS(scope, "assignobjectalias")) return MutatingScope(scope).assignObjectAlias(variableName, assignedExpr, certainty);
	zv::Args argv{variableName, assignedExpr, pt_trinary_singleton(certainty)};
	return pt_type_call(scope, PT_LC("assignobjectalias"), 3, argv);
}

zv::Val pt_mutating_scope_specify_expression_type(zend_object *scope, zend_object *expr, zval *type, zval *nativeType, zval *certainty)
{
	if (PT_MS_INHERITS(scope, "specifyexpressiontype")) return MutatingScope(scope).specifyExpressionType(expr, type, nativeType, certainty);
	zv::Args argv{expr, type, nativeType, certainty};
	return pt_type_call(scope, PT_LC("specifyexpressiontype"), 4, argv);
}

zv::Val pt_mutating_scope_invalidate_expression(zend_object *scope, zval *expressionToInvalidate, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, zval *preservedPropertyNames)
{
	if (invalidatingClass != NULL && Z_TYPE_P(invalidatingClass) == IS_NULL) invalidatingClass = NULL;
	if (preservedPropertyNames != NULL && Z_TYPE_P(preservedPropertyNames) != IS_ARRAY) preservedPropertyNames = NULL;
	if (PT_MS_INHERITS(scope, "invalidateexpression")) return MutatingScope(scope).invalidateExpression(expressionToInvalidate, requireMoreCharacters, invalidatingClass, keepPropertyFetches, preservedPropertyNames, NULL);
	if (!requireMoreCharacters && invalidatingClass == NULL && !keepPropertyFetches && preservedPropertyNames == NULL) return pt_type_call(scope, PT_LC("invalidateexpression"), 1, expressionToInvalidate);
	if (preservedPropertyNames != NULL) {
		zval argv5[5];
		ZVAL_COPY_VALUE(&argv5[0], expressionToInvalidate);
		ZVAL_BOOL(&argv5[1], requireMoreCharacters);
		if (invalidatingClass != NULL) {
			ZVAL_COPY_VALUE(&argv5[2], invalidatingClass);
		} else {
			ZVAL_NULL(&argv5[2]);
		}
		ZVAL_BOOL(&argv5[3], keepPropertyFetches);
		ZVAL_COPY_VALUE(&argv5[4], preservedPropertyNames);
		return pt_type_call(scope, PT_LC("invalidateexpression"), 5, argv5);
	}
	zval argv[4];
	ZVAL_COPY_VALUE(&argv[0], expressionToInvalidate);
	ZVAL_BOOL(&argv[1], requireMoreCharacters);
	if (invalidatingClass != NULL) {
		ZVAL_COPY_VALUE(&argv[2], invalidatingClass);
	} else {
		ZVAL_NULL(&argv[2]);
	}
	ZVAL_BOOL(&argv[3], keepPropertyFetches);
	return pt_type_call(scope, PT_LC("invalidateexpression"), 4, argv);
}

/* the method call handler's (MethodCallHandler.cpp) */
zv::Val pt_mutating_scope_get_naked_method(zend_object *scope, zval *typeWithMethod, zend_string *methodName)
{
	if (PT_MS_INHERITS(scope, "getnakedmethod")) return MutatingScope(scope).getNakedMethod(typeWithMethod, methodName);
	zv::Args argv{typeWithMethod, methodName};
	return pt_type_call(scope, PT_LC("getnakedmethod"), 2, argv);
}

zv::Val pt_mutating_scope_invalidate_volatile_expressions(zend_object *scope, bool globalStateReads)
{
	if (PT_MS_INHERITS(scope, "invalidatevolatileexpressions")) return MutatingScope(scope).invalidateVolatileExpressions(globalStateReads);
	zval argv[1];
	ZVAL_BOOL(&argv[0], globalStateReads);
	return pt_type_call(scope, PT_LC("invalidatevolatileexpressions"), 1, argv);
}

zv::Val pt_mutating_scope_enter_closure_call(zend_object *scope, zval *thisType, zval *nativeThisType)
{
	if (PT_MS_INHERITS(scope, "enterclosurecall")) return MutatingScope(scope).enterClosureCall(thisType, nativeThisType);
	zv::Args argv{thisType, nativeThisType};
	return pt_type_call(scope, PT_LC("enterclosurecall"), 2, argv);
}

zv::Val pt_mutating_scope_restore_original_scope_after_closure_bind(zend_object *scope, zval *originalScope)
{
	/* the handler's Z_PARAM_OBJECT_OF_CLASS check */
	if (PT_MS_INHERITS(scope, "restoreoriginalscopeafterclosurebind") && EXPECTED(instanceof_function(Z_OBJCE_P(originalScope), pt_ce_mutating_scope))) return MutatingScope(scope).restoreOriginalScopeAfterClosureBind(Z_OBJ_P(originalScope));
	return pt_type_call(scope, PT_LC("restoreoriginalscopeafterclosurebind"), 1, originalScope);
}

zv::Val pt_mutating_scope_merge_initialized_properties(zend_object *scope, zval *calledMethodScope)
{
	/* the handler's Z_PARAM_OBJECT_OF_CLASS check */
	if (PT_MS_INHERITS(scope, "mergeinitializedproperties") && EXPECTED(instanceof_function(Z_OBJCE_P(calledMethodScope), pt_ce_mutating_scope))) return MutatingScope(scope).mergeInitializedProperties(Z_OBJ_P(calledMethodScope));
	return pt_type_call(scope, PT_LC("mergeinitializedproperties"), 1, calledMethodScope);
}

zv::Val pt_mutating_scope_get_function_name(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "getfunctionname")) return MutatingScope(scope).getFunctionName();
	return pt_type_call(scope, PT_LC("getfunctionname"), 0, NULL);
}

/* the assignment handlers' (AssignHandler.cpp, AssignOpHandler.cpp) */
zv::Val pt_mutating_scope_enter_expression_assign(zend_object *scope, zend_object *expr, bool isPlainWrite)
{
	if (PT_MS_INHERITS(scope, "enterexpressionassign")) return MutatingScope(scope).enterExpressionAssign(expr, isPlainWrite);
	zv::Args argv{expr, isPlainWrite};
	return pt_type_call(scope, PT_LC("enterexpressionassign"), 2, argv);
}

zv::Val pt_mutating_scope_exit_expression_assign(zend_object *scope, zend_object *expr)
{
	if (PT_MS_INHERITS(scope, "exitexpressionassign")) return MutatingScope(scope).exitExpressionAssign(expr);
	zv::Args argv{expr};
	return pt_type_call(scope, PT_LC("exitexpressionassign"), 1, argv);
}

zv::Val pt_mutating_scope_assign_initialized_property(zend_object *scope, zval *fetchedOnType, zend_string *propertyName)
{
	if (PT_MS_INHERITS(scope, "assigninitializedproperty")) return MutatingScope(scope).assignInitializedProperty(fetchedOnType, propertyName);
	zv::Args argv{fetchedOnType, propertyName};
	return pt_type_call(scope, PT_LC("assigninitializedproperty"), 2, argv);
}

zv::Val pt_mutating_scope_add_conditional_expressions(zend_object *scope, zend_string *exprString, HashTable *conditionalExpressionHolders)
{
	if (PT_MS_INHERITS(scope, "addconditionalexpressions")) return MutatingScope(scope).addConditionalExpressions(exprString, conditionalExpressionHolders);
	zv::Args argv{exprString, conditionalExpressionHolders};
	return pt_type_call(scope, PT_LC("addconditionalexpressions"), 2, argv);
}

zv::Val pt_mutating_scope_get_static_property_reflection(zend_object *scope, zval *typeWithProperty, zend_string *propertyName)
{
	if (PT_MS_INHERITS(scope, "getstaticpropertyreflection")) return MutatingScope(scope).getStaticPropertyReflection(typeWithProperty, propertyName);
	zv::Args argv{typeWithProperty, propertyName};
	return pt_type_call(scope, PT_LC("getstaticpropertyreflection"), 2, argv);
}

zv::Val pt_mutating_scope_get_defined_variables(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "getdefinedvariables")) return MutatingScope(scope).getDefinedVariables();
	return pt_type_call(scope, PT_LC("getdefinedvariables"), 0, NULL);
}

zv::Val pt_mutating_scope_get_maybe_defined_variables(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "getmaybedefinedvariables")) return MutatingScope(scope).getMaybeDefinedVariables();
	return pt_type_call(scope, PT_LC("getmaybedefinedvariables"), 0, NULL);
}

bool pt_mutating_scope_is_declare_strict_types(zend_object *scope, bool &out)
{
	if (EXPECTED(PT_MS_INHERITS(scope, "isdeclarestricttypes"))) {
		out = MutatingScope(scope).isDeclareStrictTypes();
		return true;
	}
	return msCallBool(scope, PT_LC("isdeclarestricttypes"), 0, NULL, out);
}

/* the static call and new handlers' scope calls */
zv::Val pt_mutating_scope_resolve_name(zend_object *scope, zend_object *name)
{
	zend_class_entry *nameCe = pt_class(PT_CLASS_NAME);
	if (UNEXPECTED(nameCe == NULL)) return zv::Val();
	if (EXPECTED(instanceof_function(name->ce, nameCe)) && PT_MS_NATIVE(scope, PT_LC("resolvename"), msResolveName)) return MutatingScope(scope).resolveName(name);
	zval nameZv;
	ZVAL_OBJ(&nameZv, name);
	return pt_type_call(scope, PT_LC("resolvename"), 1, &nameZv);
}

zv::Val pt_mutating_scope_enter_closure_bind(zend_object *scope, zval *thisType, zval *nativeThisType, zval *scopeClasses)
{
	zval nullZv;
	ZVAL_NULL(&nullZv);
	if (thisType == NULL) thisType = &nullZv;
	if (nativeThisType == NULL) nativeThisType = &nullZv;
	if (PT_MS_INHERITS(scope, "enterclosurebind") && EXPECTED(Z_TYPE_P(scopeClasses) == IS_ARRAY)) return MutatingScope(scope).enterClosureBind(thisType, nativeThisType, scopeClasses);
	zv::Args argv{thisType, nativeThisType, scopeClasses};
	return pt_type_call(scope, PT_LC("enterclosurebind"), 3, argv);
}

zv::Val pt_mutating_scope_after_extract_call(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "afterextractcall")) return MutatingScope(scope).afterExtractCall();
	return pt_type_call(scope, PT_LC("afterextractcall"), 0, NULL);
}

zv::Val pt_mutating_scope_invalidate_global_state_written_by(zend_object *scope, zval *sideEffects)
{
	if (PT_MS_INHERITS(scope, "invalidateglobalstatewrittenby")) return MutatingScope(scope).invalidateGlobalStateWrittenBy(sideEffects);
	zv::Args argv{sideEffects};
	return pt_type_call(scope, PT_LC("invalidateglobalstatewrittenby"), 1, argv);
}

/* }}} */

/* $scope->services->exprPrinter for ScopeOps (the native class's slot, the
 * property by name on another class); NULL with an Error pending */
zval *pt_mutating_scope_expr_printer(zval *scope)
{
	zend_object *object = Z_OBJ_P(scope);
	zval *services = phpstanturbo::MutatingScope::otherServicesSlot(object);
	if (UNEXPECTED(services == NULL)) return NULL;
	return pt_ms_service_of(services, PT_MSS_EXPR_PRINTER);
}

static HashTable *pt_ms_custom_serialization_methods_list = nullptr;

static void pt_ms_custom_serialization_methods_constant(zval *out)
{
	pt_persistent_list_into(out, pt_ms_custom_serialization_methods_list);
}

PT_MINIT_REGISTRATION(pt_register_mutating_scope)
{
	using namespace pt_ms;


	reg::Class cls("PHPStan\\Analyser\\MutatingScope");
	/* not final: NodeCallbackScope extends it in PHP (and a third party
	 * may too), so every method stays dispatched through the object's
	 * class entry */
	ptdecl::MutatingScope::declareClass(cls);

	/* {{{ the slots, in the twin's declaration order (the PT_MS_PROP_*
	 * enum): the class-body properties with their defaults, then the
	 * promoted constructor properties, uninitialized until the
	 * constructor writes them */
	cls.property("resolvedTypes", ZEND_ACC_PUBLIC, reg::PropertyKind::TypedEmptyArray, MAY_BE_ARRAY);
	cls.property("nodeCallbackScope", ZEND_ACC_PRIVATE, reg::PropertyKind::TypedNull, MAY_BE_NULL, "self");
	cls.property("namespace", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, MAY_BE_STRING | MAY_BE_NULL);
	cls.property("scopeOutOfFirstLevelStatement", ZEND_ACC_PRIVATE, reg::PropertyKind::TypedNull, MAY_BE_NULL, "self");
	cls.property("scopeWithPromotedNativeTypes", ZEND_ACC_PRIVATE, reg::PropertyKind::TypedNull, MAY_BE_NULL, "self");
	cls.property("phpVersion", ZEND_ACC_PRIVATE, reg::PropertyKind::TypedNull, MAY_BE_NULL, phpVersions);
	cls.property("phpVersionExpressionTypes", ZEND_ACC_PRIVATE, reg::PropertyKind::TypedEmptyArray, MAY_BE_ARRAY);
	cls.property("services", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, 0, scopeServices);
	cls.property("scopeFactory", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, 0, internalScopeFactory);
	cls.property("context", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, 0, scopeContext);
	cls.property("declareStrictTypes", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, MAY_BE_BOOL);
	cls.property("function", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, MAY_BE_NULL, phpFunctionFromParserNodeReflection);
	cls.property("expressionTypes", ZEND_ACC_PUBLIC, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("nativeExpressionTypes", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("conditionalExpressions", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("inClosureBindScopeClasses", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("anonymousFunctionReflection", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, MAY_BE_NULL, closureType);
	cls.property("inFirstLevelStatement", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, MAY_BE_BOOL);
	cls.property("currentlyAssignedExpressions", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("currentlyAllowedUndefinedExpressions", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("inFunctionCallsStack", ZEND_ACC_PUBLIC, reg::PropertyKind::Typed, MAY_BE_ARRAY);
	cls.property("afterExtractCall", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_BOOL);
	cls.property("parentScope", ZEND_ACC_PRIVATE, reg::PropertyKind::Typed, MAY_BE_NULL, "self");
	cls.property("nativeTypesPromoted", ZEND_ACC_PUBLIC, reg::PropertyKind::Typed, MAY_BE_BOOL);
	cls.property("templateArgumentFrame", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_NULL, templateArgumentFrame);
	cls.property("templateArgumentConstraints", ZEND_ACC_PROTECTED, reg::PropertyKind::Typed, MAY_BE_NULL, templateArgumentConstraints);
	/* the twin's `private static array $globalConstantFetchKeys = []`, which
	 * getGlobalConstantType() memoizes into on both sides. Declared after the
	 * instance properties even though the twin declares it before them: a
	 * static takes no OBJ_PROP_NUM slot, and keeping it out of the run above
	 * keeps that run a literal transcript of the PT_MS_PROP_* enum */
	cls.privateStaticTypedArrayPropertyDefaultEmpty("globalConstantFetchKeys");
	/* the twin's `private static array $resolvingMergedCalls = []`, the
	 * re-entry guard of findUninformativeMergedCalls() on both sides */
	cls.privateStaticTypedArrayPropertyDefaultEmpty("resolvingMergedCalls");
	cls.privateClassConstantLong("COMPLEX_UNION_TYPE_MEMBER_LIMIT", PT_MS_COMPLEX_UNION_TYPE_MEMBER_LIMIT);
	cls.privateClassConstantLong("OFFSET_KEYS_LIMIT", PT_MS_OFFSET_KEYS_LIMIT);
	cls.privateClassConstantLong("GLOBAL_CONSTANT_FETCH_KEYS_LIMIT", PT_MS_GLOBAL_CONSTANT_FETCH_KEYS_LIMIT);
	cls.privateClassConstantLong("GENERALIZED_ARRAY_DEPTH_LIMIT", PT_MS_GENERALIZED_ARRAY_DEPTH_LIMIT);
	cls.privateClassConstantLong("RELATIONAL_FACT_ROUNDS_LIMIT", PT_MS_RELATIONAL_FACT_ROUNDS_LIMIT);
	cls.privateClassConstantLong("OBJECT_ALIAS_CLASS_LIMIT", PT_MS_OBJECT_ALIAS_CLASS_LIMIT);
	pt_ms_custom_serialization_methods_list = pt_persistent_string_list(pt_ms_custom_serialization_methods, sizeof(pt_ms_custom_serialization_methods) / sizeof(pt_ms_custom_serialization_methods[0]));
	cls.privateClassConstantValue("CUSTOM_SERIALIZATION_METHODS", pt_ms_custom_serialization_methods_constant);
	/* }}} */

	cls.method("__construct", reg::Public, 3, {
		reg::obj("services", scopeServices),
		reg::obj("scopeFactory", internalScopeFactory),
		reg::obj("context", scopeContext),
		reg::withDefault(reg::boolArg("declareStrictTypes"), "false"),
		reg::withDefault(reg::obj("function", phpFunctionFromParserNodeReflection, true), "null"),
		reg::withDefault(reg::stringArg("namespace", true), "null"),
		reg::withDefault(reg::arrayArg("expressionTypes"), "[]"),
		reg::withDefault(reg::arrayArg("nativeExpressionTypes"), "[]"),
		reg::withDefault(reg::arrayArg("conditionalExpressions"), "[]"),
		reg::withDefault(reg::arrayArg("inClosureBindScopeClasses"), "[]"),
		reg::withDefault(reg::obj("anonymousFunctionReflection", closureType, true), "null"),
		reg::withDefault(reg::boolArg("inFirstLevelStatement"), "true"),
		reg::withDefault(reg::arrayArg("currentlyAssignedExpressions"), "[]"),
		reg::withDefault(reg::arrayArg("currentlyAllowedUndefinedExpressions"), "[]"),
		reg::withDefault(reg::arrayArg("inFunctionCallsStack"), "[]"),
		reg::withDefault(reg::boolArg("afterExtractCall"), "false"),
		reg::withDefault(reg::obj("parentScope", self, true), "null"),
		reg::withDefault(reg::boolArg("nativeTypesPromoted"), "false"),
		reg::withDefault(reg::obj("templateArgumentFrame", templateArgumentFrame, true), "null"),
		reg::withDefault(reg::obj("templateArgumentConstraints", templateArgumentConstraints, true), "null"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		MutatingScope::ConstructArgs a = {};
		a.inFirstLevelStatement = true;
		ZEND_PARSE_PARAMETERS_START(3, 20)
			Z_PARAM_OBJECT(a.services)
			Z_PARAM_OBJECT(a.scopeFactory)
			Z_PARAM_OBJECT(a.context)
			Z_PARAM_OPTIONAL
			Z_PARAM_BOOL(a.declareStrictTypes)
			Z_PARAM_OBJECT_OR_NULL(a.function)
			Z_PARAM_STR_OR_NULL(a.ns)
			Z_PARAM_ARRAY(a.expressionTypes)
			Z_PARAM_ARRAY(a.nativeExpressionTypes)
			Z_PARAM_ARRAY(a.conditionalExpressions)
			Z_PARAM_ARRAY(a.inClosureBindScopeClasses)
			Z_PARAM_OBJECT_OR_NULL(a.anonymousFunctionReflection)
			Z_PARAM_BOOL(a.inFirstLevelStatement)
			Z_PARAM_ARRAY(a.currentlyAssignedExpressions)
			Z_PARAM_ARRAY(a.currentlyAllowedUndefinedExpressions)
			Z_PARAM_ARRAY(a.inFunctionCallsStack)
			Z_PARAM_BOOL(a.afterExtractCall)
			Z_PARAM_OBJECT_OR_NULL(a.parentScope)
			Z_PARAM_BOOL(a.nativeTypesPromoted)
			Z_PARAM_OBJECT_OR_NULL(a.templateArgumentFrame)
			Z_PARAM_OBJECT_OR_NULL(a.templateArgumentConstraints)
		ZEND_PARSE_PARAMETERS_END();
		PT_THIS.construct(a);
	});

	cls.method<&MutatingScope::toNodeCallbackScope>(sigs::toNodeCallbackScope);

	cls.method(sigs::toWalkScope, msToWalkScope);

	cls.method<&MutatingScope::toMutatingScope>(sigs::toMutatingScope);

	cls.method(sigs::getFile, msGetFile);

	cls.method<&MutatingScope::getFileDescription>(sigs::getFileDescription);

	cls.method(sigs::isDeclareStrictTypes, msIsDeclareStrictTypes);

	cls.method<&MutatingScope::enterDeclareStrictTypes>(sigs::enterDeclareStrictTypes);

	cls.method<&MutatingScope::rememberConstructorScope>(sigs::rememberConstructorScope);

	cls.method(sigs::isReadonlyPropertyFetch, msIsReadonlyPropertyFetch);
	cls.method(sigs::isInClass, msIsInClass);

	cls.method(sigs::isInTrait, msIsInTrait);

	cls.method(sigs::getClassReflection, msGetClassReflection);

	cls.method<&MutatingScope::getTraitReflection>(sigs::getTraitReflection);

	cls.method(sigs::getFunction, msGetFunction);

	cls.method<&MutatingScope::getFunctionName>(sigs::getFunctionName);

	cls.method(sigs::getNamespace, msGetNamespace);

	/* a named handler: NodeCallbackScope overrides it (as it does
	 * pushInFunctionCall / popInFunctionCall / filterByTruthyValue /
	 * filterByFalseyValue), so a $this-dispatch must be able to identify
	 * the native body */
	cls.method(sigs::getParentScope, msGetParentScope);

	cls.method(sigs::canAnyVariableExist, msCanAnyVariableExist);

	cls.method<&MutatingScope::afterExtractCall>(sigs::afterExtractCall);


	cls.method<&MutatingScope::invalidateGlobalStateWrittenBy, zp::Obj>(sigs::invalidateGlobalStateWrittenBy);

	cls.method(sigs::invalidateVolatileExpressions, [](INTERNAL_FUNCTION_PARAMETERS) {
		bool globalStateReads = true;
		if (!zp::parse<zp::Opt<zp::Bool>>(execute_data, globalStateReads)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.invalidateVolatileExpressions(globalStateReads));
	});

	cls.method(sigs::invalidateExistenceCheckExpressions, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *functionNames;
		zend_string *declaredSymbolName;
		if (!zp::parse<zp::Arr, zp::StrOrNull>(execute_data, functionNames, declaredSymbolName)) RETURN_THROWS();
		zval declaredSymbolNameZv = {};
		if (declaredSymbolName == NULL) {
			ZVAL_NULL(&declaredSymbolNameZv);
		} else {
			ZVAL_STR(&declaredSymbolNameZv, declaredSymbolName);
		}
		PT_RETURN_VAL(PT_THIS.invalidateExistenceCheckExpressions(functionNames, &declaredSymbolNameZv));
	});

	cls.method(sigs::hasVariableType, msHasVariableType);

	cls.method(sigs::getVariableType, msGetVariableType);

	cls.method<&MutatingScope::getDefinedVariables>(sigs::getDefinedVariables);

	cls.method<&MutatingScope::getMaybeDefinedVariables>(sigs::getMaybeDefinedVariables);

	cls.method(sigs::hasConstant, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nameArg;
		zend_class_entry *nameCe = pt_class(PT_CLASS_NAME);
		if (UNEXPECTED(nameCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(nameArg, nameCe)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.hasConstant(Z_OBJ_P(nameArg), out_));
	});

	cls.method(sigs::isInAnonymousFunction, msIsInAnonymousFunction);

	cls.method<&MutatingScope::getAnonymousFunctionReflection>(sigs::getAnonymousFunctionReflection);

	cls.method<&MutatingScope::getAnonymousFunctionReturnType>(sigs::getAnonymousFunctionReturnType);

	cls.method(sigs::withAnonymousFunctionReflection, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *anonymousFunctionReflection;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(anonymousFunctionReflection, pt_ce_closure_type)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.withAnonymousFunctionReflection(anonymousFunctionReflection));
	});

	/* {{{ the type resolution core (twin 1054–1808) */

	cls.method(sigs::getType, msGetType);

	cls.method(sigs::getScopeType, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(exprArg);
		PT_RETURN_VAL(PT_THIS.getScopeType(exprArg));
	});

	cls.method(sigs::getScopeNativeType, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(exprArg);
		PT_RETURN_VAL(PT_THIS.getScopeNativeType(exprArg));
	});

	/* getNodeKey() / getExprPrinter(): registered below */

	cls.method("duplicateWith", reg::Public, 8, {
		reg::arrayArg("expressionTypes"),
		reg::arrayArg("nativeExpressionTypes"),
		reg::arrayArg("conditionalExpressions"),
		reg::arrayArg("currentlyAssignedExpressions"),
		reg::arrayArg("currentlyAllowedUndefinedExpressions"),
		reg::arrayArg("inFunctionCallsStack"),
		reg::boolArg("inFirstLevelStatement"),
		reg::boolArg("afterExtractCall"),
	}, msDuplicateWith, &returnsSelf);

	cls.method(sigs::getClosureScopeCacheKey, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *relevantRoots = NULL;
		if (!zp::parse<zp::Opt<zp::ArrOrNull>>(execute_data, relevantRoots)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.getClosureScopeCacheKey(relevantRoots));
	});

	cls.method(sigs::specifyTypesOfNewWorldHandlerNode, msSpecifyTypesOfNewWorldHandlerNode);

	cls.method(sigs::obtainResultForNode, msObtainResultForNode);

	cls.method(sigs::pushExpressionResultStorage, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *storage;
		if (!zp::parse<zp::Obj>(execute_data, storage)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.pushExpressionResultStorage(storage))) RETURN_THROWS();
	});

	cls.method(sigs::popExpressionResultStorage, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		if (UNEXPECTED(!PT_THIS.popExpressionResultStorage())) RETURN_THROWS();
	});

	cls.method(sigs::findSettledStoredResult, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(node);
		PT_RETURN_VAL(PT_THIS.findSettledStoredResult(Z_OBJ_P(node)));
	});

	cls.method<&MutatingScope::getCurrentExpressionResultStorage>(sigs::getCurrentExpressionResultStorage);

	cls.method(sigs::withTemplateArgumentFrame, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *frame;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OR_NULL(frame)
		ZEND_PARSE_PARAMETERS_END();
		/* the twin's ?TemplateArgumentFrame parameter: the shadowing class,
		 * or the class of that name (the PHP twin next to the prefixed
		 * native classes in the differential tests) */
		if (UNEXPECTED(frame != NULL && Z_OBJCE_P(frame) != pt_ce_template_argument_frame && !zend_string_equals_literal(Z_OBJCE_P(frame)->name, "PHPStan\\Analyser\\Generics\\TemplateArgumentFrame"))) {
			zend_argument_type_error(1, "must be of type ?PHPStan\\Analyser\\Generics\\TemplateArgumentFrame, %s given", zend_zval_value_name(frame));
			RETURN_THROWS();
		}
		zval nullZv;
		if (frame == NULL) {
			ZVAL_NULL(&nullZv);
			frame = &nullZv;
		}
		PT_RETURN_VAL(PT_THIS.withTemplateArgumentFrame(frame));
	});

	cls.method<&MutatingScope::getCurrentTemplateArgumentFrame>(sigs::getCurrentTemplateArgumentFrame);
	cls.method<&MutatingScope::getCurrentBodyFrame>(sigs::getCurrentBodyFrame);
	cls.method<&MutatingScope::forgetMutablePropertyFetches>(sigs::forgetMutablePropertyFetches);

	cls.method<&MutatingScope::getTemplateArgumentConstraints>(sigs::getTemplateArgumentConstraints);

	cls.method(sigs::withTemplateArgumentConstraints, msWithTemplateArgumentConstraints);

	cls.method(sigs::addTemplateArgumentConstraints, msAddTemplateArgumentConstraints);

	cls.method(sigs::withoutMemoizedTypes, msWithoutMemoizedTypes);

	cls.method(sigs::getDifferingVariableRoots, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *other;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(other, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.getDifferingVariableRoots(Z_OBJ_P(other)));
	});

	cls.method(sigs::getDifferingConditionalGuardRoots, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *other;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(other, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.getDifferingConditionalGuardRoots(Z_OBJ_P(other)));
	});

	cls.method(sigs::withRecordedStatementDelta, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *recordedEntry, *recordedExit;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(recordedEntry, pt_ce_mutating_scope)
			Z_PARAM_OBJECT_OF_CLASS(recordedExit, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.withRecordedStatementDelta(Z_OBJ_P(recordedEntry), Z_OBJ_P(recordedExit)));
	});

	cls.method(sigs::getNativeType, msGetNativeType);

	cls.method(sigs::getKeepVoidType, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(node);
		PT_RETURN_VAL(PT_THIS.getKeepVoidType(Z_OBJ_P(node)));
	});

	cls.method(sigs::doNotTreatPhpDocTypesAsCertain, msDoNotTreatPhpDocTypesAsCertain);
	cls.method(sigs::resolveName, msResolveName);
	cls.method(sigs::resolveTypeByName, msResolveTypeByName);

	cls.method<&MutatingScope::getTypeFromValue, zp::Zval>(sigs::getTypeFromValue);

	/* }}} */

	/* {{{ twin 1835-2011 */

	cls.method("pushInFunctionCall", reg::Public, 3, {
		reg::any("reflection"),
		reg::obj("parameter", parameterReflection, true),
		reg::boolArg("rememberTypes"),
	}, msPushInFunctionCall, &returnsSelf);

	cls.method(sigs::popInFunctionCall, msPopInFunctionCall);

	cls.method(sigs::isInClassExists, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *className;
		if (!zp::parse<zp::Str>(execute_data, className)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.isInClassExists(className, out_));
	});

	cls.method<&MutatingScope::getFunctionCallStack>(sigs::getFunctionCallStack);

	cls.method<&MutatingScope::getFunctionCallStackWithParameters>(sigs::getFunctionCallStackWithParameters);

	cls.method(sigs::isInFunctionExists, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *functionName;
		if (!zp::parse<zp::Str>(execute_data, functionName)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.isInFunctionExists(functionName, out_));
	});

	cls.method(sigs::enterClass, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_CLASS_REFLECTION(classReflectionArg);
		PT_RETURN_VAL(PT_THIS.enterClass(classReflectionArg));
	});

	cls.method(sigs::enterTrait, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_CLASS_REFLECTION(traitReflection);
		PT_RETURN_VAL(PT_THIS.enterTrait(traitReflection));
	});

	/* out of the twin's file order, for the function-like family */
	cls.method(sigs::getPhpVersion, msGetPhpVersion);

	cls.method(sigs::isParameterValueNullable, msIsParameterValueNullable);

	cls.method(sigs::getFunctionType, msGetFunctionType);

	/* {{{ twin 2012-2369: the function-like family */

	cls.method("enterClassMethod", reg::Public, 9, {
		reg::obj("classMethod", classMethodNode),
		reg::obj("templateTypeMap", templateTypeMap),
		reg::arrayArg("phpDocParameterTypes"),
		reg::obj("phpDocReturnType", type, true),
		reg::obj("throwType", type, true),
		reg::stringArg("deprecatedDescription", true),
		reg::boolArg("isDeprecated"),
		reg::boolArg("isInternal"),
		reg::boolArg("isFinal"),
		reg::withDefault(nullableBool("isPure"), "null"),
		reg::withDefault(reg::boolArg("acceptsNamedArguments"), "true"),
		reg::withDefault(reg::obj("asserts", assertions, true), "null"),
		reg::withDefault(reg::obj("selfOutType", type, true), "null"),
		reg::withDefault(reg::stringArg("phpDocComment", true), "null"),
		reg::withDefault(reg::arrayArg("parameterOutTypes"), "[]"),
		reg::withDefault(reg::arrayArg("immediatelyInvokedCallableParameters"), "[]"),
		reg::withDefault(reg::arrayArg("phpDocClosureThisTypeParameters"), "[]"),
		reg::withDefault(reg::boolArg("isConstructor"), "false"),
		reg::withDefault(reg::obj("resolvedPhpDocBlock", resolvedPhpDocBlock, true), "null"),
		reg::withDefault(reg::arrayArg("phpDocPureUnlessCallableIsImpureParameters"), "[]"),
		reg::withDefault(reg::arrayArg("phpDocPureUnlessParameterPassedParameters"), "[]"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *classMethod, *templateTypeMapArg, *phpDocParameterTypes, *phpDocReturnType = NULL, *throwType = NULL, *asserts = NULL, *selfOutType = NULL, *resolvedPhpDocBlock = NULL;
		zval *parameterOutTypes = NULL, *immediatelyInvokedCallableParameters = NULL, *phpDocClosureThisTypeParameters = NULL, *phpDocPureUnlessCallableIsImpureParameters = NULL, *phpDocPureUnlessParameterPassedParameters = NULL;
		zend_string *deprecatedDescription = NULL, *phpDocComment = NULL;
		bool isDeprecated, isInternal, isFinal, isPure = false, isPureIsNull = true, acceptsNamedArguments = true, isConstructor = false;
		ZEND_PARSE_PARAMETERS_START(9, 21)
			Z_PARAM_OBJECT(classMethod)
			Z_PARAM_OBJECT(templateTypeMapArg)
			Z_PARAM_ARRAY(phpDocParameterTypes)
			Z_PARAM_OBJECT_OR_NULL(phpDocReturnType)
			Z_PARAM_OBJECT_OR_NULL(throwType)
			Z_PARAM_STR_OR_NULL(deprecatedDescription)
			Z_PARAM_BOOL(isDeprecated)
			Z_PARAM_BOOL(isInternal)
			Z_PARAM_BOOL(isFinal)
			Z_PARAM_OPTIONAL
			Z_PARAM_BOOL_OR_NULL(isPure, isPureIsNull)
			Z_PARAM_BOOL(acceptsNamedArguments)
			Z_PARAM_OBJECT_OR_NULL(asserts)
			Z_PARAM_OBJECT_OR_NULL(selfOutType)
			Z_PARAM_STR_OR_NULL(phpDocComment)
			Z_PARAM_ARRAY(parameterOutTypes)
			Z_PARAM_ARRAY(immediatelyInvokedCallableParameters)
			Z_PARAM_ARRAY(phpDocClosureThisTypeParameters)
			Z_PARAM_BOOL(isConstructor)
			Z_PARAM_OBJECT_OR_NULL(resolvedPhpDocBlock)
			Z_PARAM_ARRAY(phpDocPureUnlessCallableIsImpureParameters)
			Z_PARAM_ARRAY(phpDocPureUnlessParameterPassedParameters)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_OBJ_ZVAL(phpDocReturnType);
		PT_MS_OBJ_ZVAL(throwType);
		PT_MS_OBJ_ZVAL(asserts);
		PT_MS_OBJ_ZVAL(selfOutType);
		PT_MS_OBJ_ZVAL(resolvedPhpDocBlock);
		PT_MS_STR_ZVAL(deprecatedDescription);
		PT_MS_STR_ZVAL(phpDocComment);
		PT_MS_ARRAY_ZVAL(parameterOutTypes);
		PT_MS_ARRAY_ZVAL(immediatelyInvokedCallableParameters);
		PT_MS_ARRAY_ZVAL(phpDocClosureThisTypeParameters);
		PT_MS_ARRAY_ZVAL(phpDocPureUnlessCallableIsImpureParameters);
		PT_MS_ARRAY_ZVAL(phpDocPureUnlessParameterPassedParameters);
		zval isPureZv;
		if (isPureIsNull) {
			ZVAL_NULL(&isPureZv);
		} else {
			ZVAL_BOOL(&isPureZv, isPure);
		}
		PT_RETURN_VAL(PT_THIS.enterClassMethod(classMethod, templateTypeMapArg, phpDocParameterTypes, phpDocReturnType, throwType, &deprecatedDescriptionZv, isDeprecated, isInternal, isFinal, &isPureZv, acceptsNamedArguments, asserts, selfOutType, &phpDocCommentZv, parameterOutTypes, immediatelyInvokedCallableParameters, phpDocClosureThisTypeParameters, isConstructor, resolvedPhpDocBlock, phpDocPureUnlessCallableIsImpureParameters, phpDocPureUnlessParameterPassedParameters));
	}, &returnsSelf);

	cls.method("enterPropertyHook", reg::Public, 10, {
		reg::obj("hook", propertyHook),
		reg::stringArg("propertyName"),
		reg::obj("nativePropertyTypeNode", identifierOrNameOrComplexType, true),
		reg::obj("phpDocPropertyType", type, true),
		reg::arrayArg("phpDocParameterTypes"),
		reg::obj("throwType", type, true),
		reg::stringArg("deprecatedDescription", true),
		reg::boolArg("isDeprecated"),
		nullableBool("isPure"),
		reg::stringArg("phpDocComment", true),
		reg::withDefault(reg::obj("resolvedPhpDocBlock", resolvedPhpDocBlock, true), "null"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *hook, *nativePropertyTypeNode = NULL, *phpDocPropertyType = NULL, *phpDocParameterTypes, *throwType = NULL, *resolvedPhpDocBlock = NULL;
		zend_string *propertyName, *deprecatedDescription = NULL, *phpDocComment = NULL;
		bool isDeprecated, isPure = false, isPureIsNull = true;
		ZEND_PARSE_PARAMETERS_START(10, 11)
			Z_PARAM_OBJECT(hook)
			Z_PARAM_STR(propertyName)
			Z_PARAM_OBJECT_OR_NULL(nativePropertyTypeNode)
			Z_PARAM_OBJECT_OR_NULL(phpDocPropertyType)
			Z_PARAM_ARRAY(phpDocParameterTypes)
			Z_PARAM_OBJECT_OR_NULL(throwType)
			Z_PARAM_STR_OR_NULL(deprecatedDescription)
			Z_PARAM_BOOL(isDeprecated)
			Z_PARAM_BOOL_OR_NULL(isPure, isPureIsNull)
			Z_PARAM_STR_OR_NULL(phpDocComment)
			Z_PARAM_OPTIONAL
			Z_PARAM_OBJECT_OR_NULL(resolvedPhpDocBlock)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_OBJ_ZVAL(nativePropertyTypeNode);
		PT_MS_OBJ_ZVAL(phpDocPropertyType);
		PT_MS_OBJ_ZVAL(throwType);
		PT_MS_OBJ_ZVAL(resolvedPhpDocBlock);
		PT_MS_STR_ZVAL(deprecatedDescription);
		PT_MS_STR_ZVAL(phpDocComment);
		zval isPureZv;
		if (isPureIsNull) {
			ZVAL_NULL(&isPureZv);
		} else {
			ZVAL_BOOL(&isPureZv, isPure);
		}
		PT_RETURN_VAL(PT_THIS.enterPropertyHook(hook, propertyName, nativePropertyTypeNode, phpDocPropertyType, phpDocParameterTypes, throwType, &deprecatedDescriptionZv, isDeprecated, &isPureZv, &phpDocCommentZv, resolvedPhpDocBlock));
	}, &returnsSelf);

	cls.method("enterFunction", reg::Public, 8, {
		reg::obj("function", functionNode),
		reg::obj("templateTypeMap", templateTypeMap),
		reg::arrayArg("phpDocParameterTypes"),
		reg::obj("phpDocReturnType", type, true),
		reg::obj("throwType", type, true),
		reg::stringArg("deprecatedDescription", true),
		reg::boolArg("isDeprecated"),
		reg::boolArg("isInternal"),
		reg::withDefault(nullableBool("isPure"), "null"),
		reg::withDefault(reg::boolArg("acceptsNamedArguments"), "true"),
		reg::withDefault(reg::obj("asserts", assertions, true), "null"),
		reg::withDefault(reg::stringArg("phpDocComment", true), "null"),
		reg::withDefault(reg::arrayArg("parameterOutTypes"), "[]"),
		reg::withDefault(reg::arrayArg("immediatelyInvokedCallableParameters"), "[]"),
		reg::withDefault(reg::arrayArg("phpDocClosureThisTypeParameters"), "[]"),
		reg::withDefault(reg::arrayArg("pureUnlessCallableIsImpureParameters"), "[]"),
		reg::withDefault(reg::arrayArg("pureUnlessParameterPassedParameters"), "[]"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *function = NULL, *templateTypeMapArg = NULL, *phpDocParameterTypes = NULL, *phpDocReturnType = NULL, *throwType = NULL, *asserts = NULL;
		zval *parameterOutTypes = NULL, *immediatelyInvokedCallableParameters = NULL, *phpDocClosureThisTypeParameters = NULL, *pureUnlessCallableIsImpureParameters = NULL, *pureUnlessParameterPassedParameters = NULL;
		zend_string *deprecatedDescription = NULL, *phpDocComment = NULL;
		bool isDeprecated = false, isInternal = false, isPure = false, isPureIsNull = true, acceptsNamedArguments = true;
		ZEND_PARSE_PARAMETERS_START(8, 17)
			Z_PARAM_OBJECT(function)
			Z_PARAM_OBJECT(templateTypeMapArg)
			Z_PARAM_ARRAY(phpDocParameterTypes)
			Z_PARAM_OBJECT_OR_NULL(phpDocReturnType)
			Z_PARAM_OBJECT_OR_NULL(throwType)
			Z_PARAM_STR_OR_NULL(deprecatedDescription)
			Z_PARAM_BOOL(isDeprecated)
			Z_PARAM_BOOL(isInternal)
			Z_PARAM_OPTIONAL
			Z_PARAM_BOOL_OR_NULL(isPure, isPureIsNull)
			Z_PARAM_BOOL(acceptsNamedArguments)
			Z_PARAM_OBJECT_OR_NULL(asserts)
			Z_PARAM_STR_OR_NULL(phpDocComment)
			Z_PARAM_ARRAY(parameterOutTypes)
			Z_PARAM_ARRAY(immediatelyInvokedCallableParameters)
			Z_PARAM_ARRAY(phpDocClosureThisTypeParameters)
			Z_PARAM_ARRAY(pureUnlessCallableIsImpureParameters)
			Z_PARAM_ARRAY(pureUnlessParameterPassedParameters)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_OBJ_ZVAL(phpDocReturnType);
		PT_MS_OBJ_ZVAL(throwType);
		PT_MS_OBJ_ZVAL(asserts);
		PT_MS_STR_ZVAL(deprecatedDescription);
		PT_MS_STR_ZVAL(phpDocComment);
		PT_MS_ARRAY_ZVAL(parameterOutTypes);
		PT_MS_ARRAY_ZVAL(immediatelyInvokedCallableParameters);
		PT_MS_ARRAY_ZVAL(phpDocClosureThisTypeParameters);
		PT_MS_ARRAY_ZVAL(pureUnlessCallableIsImpureParameters);
		PT_MS_ARRAY_ZVAL(pureUnlessParameterPassedParameters);
		zval isPureZv;
		if (isPureIsNull) {
			ZVAL_NULL(&isPureZv);
		} else {
			ZVAL_BOOL(&isPureZv, isPure);
		}
		PT_RETURN_VAL(PT_THIS.enterFunction(function, templateTypeMapArg, phpDocParameterTypes, phpDocReturnType, throwType, &deprecatedDescriptionZv, isDeprecated, isInternal, &isPureZv, acceptsNamedArguments, asserts, &phpDocCommentZv, parameterOutTypes, immediatelyInvokedCallableParameters, phpDocClosureThisTypeParameters, pureUnlessCallableIsImpureParameters, pureUnlessParameterPassedParameters));
	}, &returnsSelf);

	cls.method<&MutatingScope::enterNamespace, zp::Str>(sigs::enterNamespace);

	/* }}} */

	/* {{{ twin 2385-2558: the closure-bind family */

	cls.method(sigs::enterClosureBind, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *thisType = NULL, *nativeThisType = NULL, *scopeClasses;
		if (!zp::parse<zp::ObjOrNull, zp::ObjOrNull, zp::Arr>(execute_data, thisType, nativeThisType, scopeClasses)) RETURN_THROWS();
		PT_MS_OBJ_ZVAL(thisType);
		PT_MS_OBJ_ZVAL(nativeThisType);
		PT_RETURN_VAL(PT_THIS.enterClosureBind(thisType, nativeThisType, scopeClasses));
	});

	cls.method(sigs::restoreOriginalScopeAfterClosureBind, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *originalScope;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(originalScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.restoreOriginalScopeAfterClosureBind(Z_OBJ_P(originalScope)));
	});

	cls.method(sigs::restoreThis, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *restoreThisScope;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(restoreThisScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.restoreThis(Z_OBJ_P(restoreThisScope)));
	});

	cls.method<&MutatingScope::enterClosureCall, zp::Obj, zp::Obj>(sigs::enterClosureCall);

	cls.method(sigs::isInClosureBind, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		PT_MS_RETURN_BOOL(PT_THIS.isInClosureBind(out_));
	});

	cls.method<&MutatingScope::withClosureBindScopeClasses, zp::Arr>(sigs::withClosureBindScopeClasses);

	/* }}} */

	/* }}} */

	/* {{{ twin 2560-3990: the anonymous- and arrow-function
	 * entries, the assignment / invalidation family and the specification
	 * machinery */

	cls.method("enterAnonymousFunction", reg::Public, 2, {
		reg::obj("closure", closureNode),
		reg::arrayArg("callableParameters", true),
		reg::withDefault(reg::arrayArg("nativeCallableParameters", true), "null"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *closure, *callableParameters = NULL, *nativeCallableParameters = NULL;
		zend_class_entry *closureCe = pt_class(PT_CLASS_CLOSURE_EXPR);
		if (UNEXPECTED(closureCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 3)
			Z_PARAM_OBJECT_OF_CLASS(closure, closureCe)
			Z_PARAM_ARRAY_OR_NULL(callableParameters)
			Z_PARAM_OPTIONAL
			Z_PARAM_ARRAY_OR_NULL(nativeCallableParameters)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.enterAnonymousFunction(Z_OBJ_P(closure), callableParameters, nativeCallableParameters));
	}, &returnsSelf);

	cls.method("enterAnonymousFunctionWithoutReflection", reg::Public, 3, {
		reg::obj("closure", closureNode),
		reg::arrayArg("callableParameters", true),
		reg::arrayArg("nativeCallableParameters", true),
	}, msEnterAnonymousFunctionWithoutReflection, &returnsSelf);

	cls.method("enterArrowFunction", reg::Public, 2, {
		reg::obj("arrowFunction", arrowFunctionNode),
		reg::arrayArg("callableParameters", true),
		reg::withDefault(reg::arrayArg("nativeCallableParameters", true), "null"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *arrowFunction, *callableParameters = NULL, *nativeCallableParameters = NULL;
		zend_class_entry *arrowFunctionCe = pt_class(PT_CLASS_ARROW_FUNCTION);
		if (UNEXPECTED(arrowFunctionCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 3)
			Z_PARAM_OBJECT_OF_CLASS(arrowFunction, arrowFunctionCe)
			Z_PARAM_ARRAY_OR_NULL(callableParameters)
			Z_PARAM_OPTIONAL
			Z_PARAM_ARRAY_OR_NULL(nativeCallableParameters)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.enterArrowFunction(Z_OBJ_P(arrowFunction), callableParameters, nativeCallableParameters));
	}, &returnsSelf);

	cls.method("enterArrowFunctionWithoutReflection", reg::Public, 3, {
		reg::obj("arrowFunction", arrowFunctionNode),
		reg::arrayArg("callableParameters", true),
		reg::arrayArg("nativeCallableParameters", true),
	}, msEnterArrowFunctionWithoutReflection, &returnsSelf);

	cls.method(sigs::intersectButNotNever, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nativeType, *inferredType;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, nativeType, inferredType)) RETURN_THROWS();
		zv::Val result = MutatingScope::intersectButNotNever(nativeType, inferredType);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::enterMatch, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *condType, *condNativeType;
		zend_class_entry *matchCe = pt_class(PT_CLASS_MATCH);
		if (UNEXPECTED(matchCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(3, 3)
			Z_PARAM_OBJECT_OF_CLASS(expr, matchCe)
			Z_PARAM_OBJECT(condType)
			Z_PARAM_OBJECT(condNativeType)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.enterMatch(Z_OBJ_P(expr), condType, condNativeType));
	});

	cls.method("enterForeach", reg::Public, 7, {
		reg::obj("originalScope", self),
		reg::obj("iteratee", expr),
		reg::obj("iterateeType", type),
		reg::obj("nativeIterateeType", type),
		reg::stringArg("valueName"),
		reg::stringArg("keyName", true),
		reg::boolArg("valueByRef"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *originalScope, *iteratee, *iterateeType, *nativeIterateeType;
		zend_string *valueName, *keyName = NULL;
		bool valueByRef;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(7, 7)
			Z_PARAM_OBJECT_OF_CLASS(originalScope, pt_ce_mutating_scope)
			Z_PARAM_OBJECT_OF_CLASS(iteratee, exprCe)
			Z_PARAM_OBJECT(iterateeType)
			Z_PARAM_OBJECT(nativeIterateeType)
			Z_PARAM_STR(valueName)
			Z_PARAM_STR_OR_NULL(keyName)
			Z_PARAM_BOOL(valueByRef)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.enterForeach(Z_OBJ_P(originalScope), iteratee, iterateeType, nativeIterateeType, valueName, keyName, valueByRef));
	}, &returnsSelf);

	cls.method("enterForeachKey", reg::Public, 5, {
		reg::obj("originalScope", self),
		reg::obj("iteratee", expr),
		reg::obj("iterateeType", type),
		reg::obj("nativeIterateeType", type),
		reg::stringArg("keyName"),
	}, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *originalScope, *iteratee, *iterateeType, *nativeIterateeType;
		zend_string *keyName;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(5, 5)
			Z_PARAM_OBJECT_OF_CLASS(originalScope, pt_ce_mutating_scope)
			Z_PARAM_OBJECT_OF_CLASS(iteratee, exprCe)
			Z_PARAM_OBJECT(iterateeType)
			Z_PARAM_OBJECT(nativeIterateeType)
			Z_PARAM_STR(keyName)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.enterForeachKey(Z_OBJ_P(originalScope), iteratee, iterateeType, nativeIterateeType, keyName));
	}, &returnsSelf);

	cls.method(sigs::enterCatchType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *catchType;
		zend_string *variableName = NULL;
		if (!zp::parse<zp::Obj, zp::StrOrNull>(execute_data, catchType, variableName)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.enterCatchType(catchType, variableName));
	});

	cls.method(sigs::enterExpressionAssign, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr;
		bool isPlainWrite = true;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(1, 2)
			Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
			Z_PARAM_OPTIONAL
			Z_PARAM_BOOL(isPlainWrite)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.enterExpressionAssign(Z_OBJ_P(expr), isPlainWrite));
	});

	cls.method(sigs::exitExpressionAssign, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(expr);
		PT_RETURN_VAL(PT_THIS.exitExpressionAssign(Z_OBJ_P(expr)));
	});

	cls.method(sigs::isInExpressionAssign, msIsInExpressionAssign);

	cls.method(sigs::isInWriteExpressionAssign, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(expr);
		PT_MS_RETURN_BOOL(PT_THIS.isInWriteExpressionAssign(Z_OBJ_P(expr), out_));
	});

	cls.method(sigs::setAllowedUndefinedExpression, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(expr);
		PT_RETURN_VAL(PT_THIS.setAllowedUndefinedExpression(Z_OBJ_P(expr)));
	});

	cls.method(sigs::unsetAllowedUndefinedExpression, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(expr);
		PT_RETURN_VAL(PT_THIS.unsetAllowedUndefinedExpression(Z_OBJ_P(expr)));
	});

	cls.method(sigs::isUndefinedExpressionAllowed, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(expr);
		PT_MS_RETURN_BOOL(PT_THIS.isUndefinedExpressionAllowed(Z_OBJ_P(expr), out_));
	});

	cls.method(sigs::breakReference, [](INTERNAL_FUNCTION_PARAMETERS) {
		PT_MS_PARSE_EXPR(expr);
		PT_RETURN_VAL(PT_THIS.breakReference(expr));
	});

	cls.method("assignVariable", reg::Public, 4, {
		reg::stringArg("variableName"),
		reg::obj("type", type),
		reg::obj("nativeType", type),
		reg::obj("certainty", trinaryLogic),
		reg::withDefault(reg::arrayArg("intertwinedPropagatedFrom"), "[]"),
		reg::withDefault(reg::obj("writtenArrayKey", type, true), "null"),
	}, msAssignVariable, &returnsSelf);

	cls.method(sigs::getStateType, msGetStateType);

	cls.method("specifyExpressionType", reg::Public, 4, {
		reg::obj("expr", expr),
		reg::obj("type", type),
		reg::obj("nativeType", type),
		reg::obj("certainty", trinaryLogic),
	}, msSpecifyExpressionType, &returnsSelf);

	cls.method(sigs::assignExpression, msAssignExpression);

	cls.method<&MutatingScope::assignInitializedProperty, zp::Obj, zp::Str>(sigs::assignInitializedProperty);

	cls.method("invalidateExpression", reg::Public, 1, {
		reg::obj("expressionToInvalidate", expr),
		reg::withDefault(reg::boolArg("requireMoreCharacters"), "false"),
		reg::withDefault(reg::obj("invalidatingClass", classReflection, true), "null"),
		reg::withDefault(reg::boolArg("keepPropertyFetches"), "false"),
		reg::withDefault(reg::arrayArg("preservedPropertyNames", true), "null"),
		reg::withDefault(reg::obj("writtenArrayKey", type, true), "null"),
	}, msInvalidateExpression, &returnsSelf);

	cls.method(sigs::assignObjectAlias, msAssignObjectAlias);

	cls.method<&MutatingScope::assignValueCopy, zp::Obj, zp::Obj>(sigs::assignValueCopy);

	cls.method(sigs::assignForeachValueId, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *variableName;
		zend_long valueId;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_STR(variableName)
			Z_PARAM_LONG(valueId)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.assignForeachValueId(variableName, valueId));
	});

	cls.method(sigs::getVariableValueId, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *variableName;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_STR(variableName)
		ZEND_PARSE_PARAMETERS_END();
		zend_long valueId;
		if (UNEXPECTED(!PT_THIS.getVariableValueId(variableName, valueId))) RETURN_THROWS();
		if (valueId == 0) RETURN_NULL();
		RETURN_LONG(valueId);
	});

	cls.method(sigs::holdsSameValue, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *otherExpr;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
			Z_PARAM_OBJECT_OF_CLASS(otherExpr, exprCe)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.holdsSameValue(expr, otherExpr, out_));
	});

	cls.method(sigs::sharesSameValuesAs, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *other;
		HashTable *variableNames;
		if (!zp::parse<zp::Obj, zp::Ht>(execute_data, other, variableNames)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.sharesSameValuesAs(Z_OBJ_P(other), variableNames, out_));
	});

	cls.method(sigs::holdsSameObject, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *otherExpr;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
			Z_PARAM_OBJECT_OF_CLASS(otherExpr, exprCe)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.holdsSameObject(expr, otherExpr, out_));
	});

	cls.method(sigs::isPrivatePropertyOfDifferentClass, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *invalidatingClass;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		zend_class_entry *classReflectionCe = msClassReflectionCe();
		if (UNEXPECTED(exprCe == NULL || classReflectionCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
			Z_PARAM_OBJECT_OF_CLASS(invalidatingClass, classReflectionCe)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.isPrivatePropertyOfDifferentClass(Z_OBJ_P(expr), invalidatingClass, out_));
	});

	cls.method(sigs::addTypeToExpression, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *type;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
			Z_PARAM_OBJECT(type)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.addTypeToExpression(Z_OBJ_P(expr), type));
	});

	cls.method(sigs::removeTypeFromExpression, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *typeToRemove;
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) RETURN_THROWS();
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(expr, exprCe)
			Z_PARAM_OBJECT(typeToRemove)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.removeTypeFromExpression(Z_OBJ_P(expr), typeToRemove));
	});

	/* }}} */

	/* {{{ twin 3993-4773: the narrowing application, the
	 * conditional-expression bookkeeping and the scope merges */

	cls.method(sigs::filterByTruthyValue, msFilterByTruthyValue);
	cls.method(sigs::filterByFalseyValue, msFilterByFalseyValue);
	cls.method(sigs::applySpecifiedTypes, msApplySpecifiedTypes);

	cls.method<&MutatingScope::getConditionalExpressions>(sigs::getConditionalExpressions);

	cls.method<&MutatingScope::addConditionalExpressions, zp::Str, zp::Ht>(sigs::addConditionalExpressions);

	cls.method<&MutatingScope::exitFirstLevelStatements>(sigs::exitFirstLevelStatements);

	cls.method(sigs::mergeWith, msMergeWith);

	cls.method(sigs::mergeInitializedProperties, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *calledMethodScope;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(calledMethodScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.mergeInitializedProperties(Z_OBJ_P(calledMethodScope)));
	});

	cls.method(sigs::processFinallyScope, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *finallyScope, *originalFinallyScope;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(finallyScope, pt_ce_mutating_scope)
			Z_PARAM_OBJECT_OF_CLASS(originalFinallyScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.processFinallyScope(Z_OBJ_P(finallyScope), Z_OBJ_P(originalFinallyScope)));
	});

	/* }}} */

	/* {{{ twin 4775-5884: the closure and loop scopes, the
	 * generalization, the scope comparison, the member-access queries and
	 * the remaining readers */

	cls.method(sigs::processClosureScope, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *closureScope, *prevScope;
		HashTable *byRefUses;
		ZEND_PARSE_PARAMETERS_START(3, 3)
			Z_PARAM_OBJECT_OF_CLASS(closureScope, pt_ce_mutating_scope)
			Z_PARAM_OBJECT_OF_CLASS_OR_NULL(prevScope, pt_ce_mutating_scope)
			Z_PARAM_ARRAY_HT(byRefUses)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.processClosureScope(Z_OBJ_P(closureScope), prevScope, byRefUses));
	});

	cls.method(sigs::processAlwaysIterableForeachScopeWithoutPollute, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *finalScope;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(finalScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.processAlwaysIterableForeachScopeWithoutPollute(Z_OBJ_P(finalScope)));
	});

	cls.method(sigs::generalizeIteratedType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *previousType, *type;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, previousType, type)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.generalizeType(previousType, type, 0));
	});

	cls.method(sigs::generalizeWith, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *otherScope;
		HashTable *writableVariableNames = NULL;
		zval *loopEntryScope = NULL;
		ZEND_PARSE_PARAMETERS_START(1, 3)
			Z_PARAM_OBJECT_OF_CLASS(otherScope, pt_ce_mutating_scope)
			Z_PARAM_OPTIONAL
			Z_PARAM_ARRAY_HT_OR_NULL(writableVariableNames)
			Z_PARAM_OBJECT_OF_CLASS_OR_NULL(loopEntryScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.generalizeWith(Z_OBJ_P(otherScope), writableVariableNames, loopEntryScope != NULL ? Z_OBJ_P(loopEntryScope) : NULL));
	});

	cls.method(sigs::forgetLoopWrittenVariables, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *writtenVariableNames = NULL;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_ARRAY_HT_OR_NULL(writtenVariableNames)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.forgetLoopWrittenVariables(writtenVariableNames));
	});

	cls.method(sigs::forgetChangedLoopVariables, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *previousScope;
		HashTable *writtenVariableNames = NULL;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(previousScope, pt_ce_mutating_scope)
			Z_PARAM_ARRAY_HT_OR_NULL(writtenVariableNames)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.forgetChangedLoopVariables(Z_OBJ_P(previousScope), writtenVariableNames));
	});

	cls.method(sigs::equals, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *otherScope;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(otherScope, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.equals(Z_OBJ_P(otherScope), out_));
	});

	cls.method(sigs::changesTypesTrackedBy, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *before;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(before, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.changesTypesTrackedBy(Z_OBJ_P(before), out_));
	});

	cls.method(sigs::tracksSameTypesIn, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr, *other;
		bool useNativeTypes;
		ZEND_PARSE_PARAMETERS_START(3, 3)
			Z_PARAM_OBJECT_OF_CLASS(expr, pt_class(PT_CLASS_EXPR))
			Z_PARAM_OBJECT_OF_CLASS(other, pt_ce_mutating_scope)
			Z_PARAM_BOOL(useNativeTypes)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.tracksSameTypesIn(expr, Z_OBJ_P(other), useNativeTypes, out_));
	});

	cls.method(sigs::containsChangesBetween, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *before, *after;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(before, pt_ce_mutating_scope)
			Z_PARAM_OBJECT_OF_CLASS(after, pt_ce_mutating_scope)
		ZEND_PARSE_PARAMETERS_END();
		PT_MS_RETURN_BOOL(PT_THIS.containsChangesBetween(Z_OBJ_P(before), Z_OBJ_P(after), out_));
	});

	cls.method(sigs::canAccessProperty, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *reflection;
		if (!zp::parse<zp::Obj>(execute_data, reflection)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.canAccessProperty(Z_OBJ_P(reflection), out_));
	});

	cls.method(sigs::canReadProperty, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *reflection;
		if (!zp::parse<zp::Obj>(execute_data, reflection)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.canReadProperty(Z_OBJ_P(reflection), out_));
	});

	cls.method(sigs::canWriteProperty, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *reflection;
		if (!zp::parse<zp::Obj>(execute_data, reflection)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.canWriteProperty(Z_OBJ_P(reflection), out_));
	});

	cls.method(sigs::canCallMethod, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *reflection;
		if (!zp::parse<zp::Obj>(execute_data, reflection)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.canCallMethod(Z_OBJ_P(reflection), out_));
	});

	cls.method(sigs::canAccessConstant, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *reflection;
		if (!zp::parse<zp::Obj>(execute_data, reflection)) RETURN_THROWS();
		PT_MS_RETURN_BOOL(PT_THIS.canAccessConstant(Z_OBJ_P(reflection), out_));
	});

	cls.method<&MutatingScope::debug>(sigs::debug);

	cls.method(sigs::filterTypeWithMethod, msFilterTypeWithMethod);

	cls.method<&MutatingScope::getMethodReflection, zp::Obj, zp::Str>(sigs::getMethodReflection);

	cls.method<&MutatingScope::getNakedMethod, zp::Obj, zp::Str>(sigs::getNakedMethod);

	cls.method<&MutatingScope::getPropertyReflection, zp::Obj, zp::Str>(sigs::getPropertyReflection);

	cls.method<&MutatingScope::getInstancePropertyReflection, zp::Obj, zp::Str>(sigs::getInstancePropertyReflection);

	cls.method<&MutatingScope::getStaticPropertyReflection, zp::Obj, zp::Str>(sigs::getStaticPropertyReflection);

	cls.method<&MutatingScope::getConstantReflection, zp::Obj, zp::Str>(sigs::getConstantReflection);

	cls.method<&MutatingScope::getConstantExplicitTypeFromConfig, zp::Str, zp::Obj>(sigs::getConstantExplicitTypeFromConfig);

	cls.method<&MutatingScope::getIterableKeyType, zp::Obj>(sigs::getIterableKeyType);

	cls.method<&MutatingScope::getIterableValueType, zp::Obj>(sigs::getIterableValueType);

	cls.method(sigs::invokeNodeCallback, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nodeArg;
		if (!zp::parse<zp::Obj>(execute_data, nodeArg)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.invokeNodeCallback(Z_OBJ_P(nodeArg)))) RETURN_THROWS();
	});

	cls.method(sigs::emitCollectedData, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *collectorType;
		zval *data;
		if (!zp::parse<zp::Str, zp::Zval>(execute_data, collectorType, data)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.emitCollectedData(collectorType, data))) RETURN_THROWS();
	});

	cls.method(sigs::trackValueDependency, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *extensionClass, *key;
		if (!zp::parse<zp::Str, zp::Str>(execute_data, extensionClass, key)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.trackValueDependency(extensionClass, key))) RETURN_THROWS();
	});

	cls.method(sigs::trackFileDependency, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *file;
		if (!zp::parse<zp::Str>(execute_data, file)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.trackFileDependency(file))) RETURN_THROWS();
	});

	cls.method(sigs::trackDirectoryDependency, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *directory, *pattern = NULL;
		if (!zp::parse<zp::Str, zp::Opt<zp::Str>>(execute_data, directory, pattern)) RETURN_THROWS();
		zend_string *defaultPattern = pattern == NULL ? zend_string_init("*", 1, 0) : NULL;
		bool ok = PT_THIS.trackDirectoryDependency(directory, pattern != NULL ? pattern : defaultPattern);
		if (defaultPattern != NULL) zend_string_release(defaultPattern);
		if (UNEXPECTED(!ok)) RETURN_THROWS();
	});

	cls.method(sigs::trackClassDependency, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *className;
		if (!zp::parse<zp::Str>(execute_data, className)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.trackClassDependency(className))) RETURN_THROWS();
	});

	/* }}} */

	/* out of the twin's file order (see the handle class) */
	cls.method(sigs::getNodeKey, msGetNodeKey);

	cls.method<&MutatingScope::getExprPrinter>(sigs::getExprPrinter);

	cls.method(sigs::hasExpressionType, msHasExpressionType);

	cls.method(sigs::getTrackedExpressionType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *node;
		if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.getTrackedExpressionType(Z_OBJ_P(node)));
	});

	cls.method(sigs::getNarrowedFromType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *node;
		if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.getNarrowedFromType(Z_OBJ_P(node)));
	});

	cls.method(sigs::assignNarrowedFrom, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *variableName;
		zval *assignedExpr;
		if (!zp::parse<zp::Str, zp::Obj>(execute_data, variableName, assignedExpr)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.assignNarrowedFrom(variableName, assignedExpr));
	});

	cls.method(sigs::isInFirstLevelStatement, msIsInFirstLevelStatement);

	cls.shadow(&pt_ce_mutating_scope);
}

/* }}} */

/* {{{ direct entries for the narrowing helpers (DefaultNarrowingHelper.cpp):
 * $scope->toWalkScope() — the native body while the scope's method is
 * MutatingScope's own handler (NodeCallbackScope overrides it), the method
 * by name otherwise */

zv::Val pt_mutating_scope_to_walk_scope(zend_object *scope)
{
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_to_walk_scope(scope);
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("towalkscope"), msToWalkScope))) return MutatingScope(scope).toWalkScope();
	return pt_type_call(scope, PT_LC("towalkscope"), 0, NULL);
}

/* }}} */

/* {{{ direct entries for the fetch handlers (PropertyFetchHandler.cpp,
 * StaticPropertyFetchHandler.cpp, ConstFetchHandler.cpp):
 * $scope->getInstancePropertyReflection($type, $name) /
 * ->isInWriteExpressionAssign($expr) — the native body for exactly a
 * MutatingScope, the method otherwise */

zv::Val pt_mutating_scope_get_instance_property_reflection(zend_object *scope, zval *typeWithProperty, zend_string *propertyName)
{
	if (PT_MS_INHERITS(scope, "getinstancepropertyreflection")) return MutatingScope(scope).getInstancePropertyReflection(typeWithProperty, propertyName);
	zv::Args argv{typeWithProperty, propertyName};
	return pt_type_call(scope, PT_LC("getinstancepropertyreflection"), 2, argv);
}

bool pt_mutating_scope_is_in_write_expression_assign(zend_object *scope, zend_object *expr, bool &out)
{
	if (PT_MS_INHERITS(scope, "isinwriteexpressionassign")) return MutatingScope(scope).isInWriteExpressionAssign(expr, out);
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	return msCallBool(scope, PT_LC("isinwriteexpressionassign"), 1, &exprZv, out);
}

/* }}} */

/* {{{ direct entries for the closure ports (ClosureTypeResolver.cpp,
 * ClosureProcessor.cpp): exactly a MutatingScope takes the native body,
 * anything else the method through its class entry ($callableParameters /
 * $nativeCallableParameters / $relevantRoots NULL or IS_NULL for null) */

namespace {

inline zval *msNullableArray(zval *value)
{
	return value == NULL || Z_TYPE_P(value) == IS_NULL ? NULL : value;
}

inline zval *msNullOr(zval *value, zval *null)
{
	return value == NULL ? null : value;
}

} // namespace

zv::Val pt_mutating_scope_get_function_type(zend_object *scope, zval *type, bool isNullable, bool isVariadic)
{
	if (PT_MS_INHERITS(scope, "getfunctiontype")) return MutatingScope(scope).getFunctionType(type, isNullable, isVariadic);
	zv::Args argv{type, isNullable, isVariadic};
	return pt_type_call(scope, PT_LC("getfunctiontype"), 3, argv);
}

bool pt_mutating_scope_is_parameter_value_nullable(zend_object *scope, zval *parameter, bool &out)
{
	if (PT_MS_INHERITS(scope, "isparametervaluenullable") && EXPECTED(Z_TYPE_P(parameter) == IS_OBJECT)) return MutatingScope(scope).isParameterValueNullable(Z_OBJ_P(parameter), out);
	return msCallBoolResult(scope, PT_LC("isparametervaluenullable"), 1, parameter, out);
}

zv::Val pt_mutating_scope_get_closure_scope_cache_key(zend_object *scope, zval *relevantRoots)
{
	relevantRoots = msNullableArray(relevantRoots);
	if (PT_MS_INHERITS(scope, "getclosurescopecachekey") && EXPECTED(relevantRoots == NULL || Z_TYPE_P(relevantRoots) == IS_ARRAY)) return MutatingScope(scope).getClosureScopeCacheKey(relevantRoots);
	zval null = {};
	ZVAL_NULL(&null);
	return pt_type_call(scope, PT_LC("getclosurescopecachekey"), 1, msNullOr(relevantRoots, &null));
}

zv::Val pt_mutating_scope_enter_anonymous_function_without_reflection(zend_object *scope, zval *closure, zval *callableParameters, zval *nativeCallableParameters)
{
	callableParameters = msNullableArray(callableParameters);
	nativeCallableParameters = msNullableArray(nativeCallableParameters);
	if (PT_MS_INHERITS(scope, "enteranonymousfunctionwithoutreflection") && EXPECTED(Z_TYPE_P(closure) == IS_OBJECT && (callableParameters == NULL || Z_TYPE_P(callableParameters) == IS_ARRAY) && (nativeCallableParameters == NULL || Z_TYPE_P(nativeCallableParameters) == IS_ARRAY))) {
		return MutatingScope(scope).enterAnonymousFunctionWithoutReflection(Z_OBJ_P(closure), callableParameters, nativeCallableParameters);
	}
	zval null = {};
	ZVAL_NULL(&null);
	zv::Args argv{closure, msNullOr(callableParameters, &null), msNullOr(nativeCallableParameters, &null)};
	return pt_type_call(scope, PT_LC("enteranonymousfunctionwithoutreflection"), 3, argv);
}

zv::Val pt_mutating_scope_enter_arrow_function_without_reflection(zend_object *scope, zval *arrowFunction, zval *callableParameters, zval *nativeCallableParameters)
{
	callableParameters = msNullableArray(callableParameters);
	nativeCallableParameters = msNullableArray(nativeCallableParameters);
	if (PT_MS_INHERITS(scope, "enterarrowfunctionwithoutreflection") && EXPECTED(Z_TYPE_P(arrowFunction) == IS_OBJECT && (callableParameters == NULL || Z_TYPE_P(callableParameters) == IS_ARRAY) && (nativeCallableParameters == NULL || Z_TYPE_P(nativeCallableParameters) == IS_ARRAY))) {
		return MutatingScope(scope).enterArrowFunctionWithoutReflection(Z_OBJ_P(arrowFunction), callableParameters, nativeCallableParameters);
	}
	zval null = {};
	ZVAL_NULL(&null);
	zv::Args argv{arrowFunction, msNullOr(callableParameters, &null), msNullOr(nativeCallableParameters, &null)};
	return pt_type_call(scope, PT_LC("enterarrowfunctionwithoutreflection"), 3, argv);
}

zv::Val pt_mutating_scope_get_keep_void_type(zend_object *scope, zval *node)
{
	if (scope->ce == pt_ce_node_callback_scope && Z_TYPE_P(node) == IS_OBJECT) {
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) return zv::Val();
		if (EXPECTED(instanceof_function(Z_OBJCE_P(node), exprCe))) return pt_node_callback_scope_get_keep_void_type(scope, Z_OBJ_P(node));
	}
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) return zv::Val();
	if (PT_MS_INHERITS(scope, "getkeepvoidtype") && EXPECTED(Z_TYPE_P(node) == IS_OBJECT && instanceof_function(Z_OBJCE_P(node), exprCe))) return MutatingScope(scope).getKeepVoidType(Z_OBJ_P(node));
	return pt_type_call(scope, PT_LC("getkeepvoidtype"), 1, node);
}

zv::Val pt_mutating_scope_intersect_but_not_never(zval *nativeType, zval *inferredType)
{
	return MutatingScope::intersectButNotNever(nativeType, inferredType);
}

zval *pt_mutating_scope_in_function_calls_stack(zend_object *scope)
{
	zval *stack = OBJ_PROP_NUM(scope, PT_MS_PROP_IN_FUNCTION_CALLS_STACK);
	if (EXPECTED(Z_TYPE_P(stack) != IS_UNDEF)) return stack;
	zend_throw_error(NULL, "Typed property PHPStan\\Analyser\\MutatingScope::$inFunctionCallsStack must not be accessed before initialization");
	return NULL;
}

zval *pt_mutating_scope_anonymous_function_reflection_slot(zend_object *scope)
{
	if (UNEXPECTED(!msExact(scope))) return NULL;
	zval *reflection = OBJ_PROP_NUM(scope, PT_MS_PROP_ANONYMOUS_FUNCTION_REFLECTION);
	return EXPECTED(Z_TYPE_P(reflection) != IS_UNDEF) ? reflection : NULL;
}

zv::Val pt_mutating_scope_enter_anonymous_function(zend_object *scope, zval *closure, zval *callableParameters, zval *nativeCallableParameters)
{
	callableParameters = msNullableArray(callableParameters);
	nativeCallableParameters = msNullableArray(nativeCallableParameters);
	if (PT_MS_INHERITS(scope, "enteranonymousfunction") && EXPECTED(Z_TYPE_P(closure) == IS_OBJECT && (callableParameters == NULL || Z_TYPE_P(callableParameters) == IS_ARRAY) && (nativeCallableParameters == NULL || Z_TYPE_P(nativeCallableParameters) == IS_ARRAY))) {
		return MutatingScope(scope).enterAnonymousFunction(Z_OBJ_P(closure), callableParameters, nativeCallableParameters);
	}
	zval null = {};
	ZVAL_NULL(&null);
	zv::Args argv{closure, msNullOr(callableParameters, &null), msNullOr(nativeCallableParameters, &null)};
	return pt_type_call(scope, PT_LC("enteranonymousfunction"), 3, argv);
}

zv::Val pt_mutating_scope_enter_arrow_function(zend_object *scope, zval *arrowFunction, zval *callableParameters, zval *nativeCallableParameters)
{
	callableParameters = msNullableArray(callableParameters);
	nativeCallableParameters = msNullableArray(nativeCallableParameters);
	if (PT_MS_INHERITS(scope, "enterarrowfunction") && EXPECTED(Z_TYPE_P(arrowFunction) == IS_OBJECT && (callableParameters == NULL || Z_TYPE_P(callableParameters) == IS_ARRAY) && (nativeCallableParameters == NULL || Z_TYPE_P(nativeCallableParameters) == IS_ARRAY))) {
		return MutatingScope(scope).enterArrowFunction(Z_OBJ_P(arrowFunction), callableParameters, nativeCallableParameters);
	}
	zval null = {};
	ZVAL_NULL(&null);
	zv::Args argv{arrowFunction, msNullOr(callableParameters, &null), msNullOr(nativeCallableParameters, &null)};
	return pt_type_call(scope, PT_LC("enterarrowfunction"), 3, argv);
}

zv::Val pt_mutating_scope_process_closure_scope(zend_object *scope, zval *closureScope, zval *prevScope, zval *byRefUses)
{
	prevScope = prevScope != NULL && Z_TYPE_P(prevScope) == IS_NULL ? NULL : prevScope;
	if (PT_MS_INHERITS(scope, "processclosurescope") && EXPECTED(Z_TYPE_P(closureScope) == IS_OBJECT && instanceof_function(Z_OBJCE_P(closureScope), pt_ce_mutating_scope) && (prevScope == NULL || (Z_TYPE_P(prevScope) == IS_OBJECT && instanceof_function(Z_OBJCE_P(prevScope), pt_ce_mutating_scope))) && Z_TYPE_P(byRefUses) == IS_ARRAY)) {
		return MutatingScope(scope).processClosureScope(Z_OBJ_P(closureScope), prevScope, Z_ARRVAL_P(byRefUses));
	}
	zval null = {};
	ZVAL_NULL(&null);
	zv::Args argv{closureScope, msNullOr(prevScope, &null), byRefUses};
	return pt_type_call(scope, PT_LC("processclosurescope"), 3, argv);
}

zv::Val pt_mutating_scope_with_anonymous_function_reflection(zend_object *scope, zval *anonymousFunctionReflection)
{
	if (PT_MS_INHERITS(scope, "withanonymousfunctionreflection") && EXPECTED(Z_TYPE_P(anonymousFunctionReflection) == IS_OBJECT && instanceof_function(Z_OBJCE_P(anonymousFunctionReflection), pt_ce_closure_type))) return MutatingScope(scope).withAnonymousFunctionReflection(anonymousFunctionReflection);
	return pt_type_call(scope, PT_LC("withanonymousfunctionreflection"), 1, anonymousFunctionReflection);
}

/* }}} */

/* {{{ direct entries for the loop and control-flow statement handlers
 * (WhileHandler.cpp, ForHandler.cpp, ForeachHandler.cpp, TryCatchHandler.cpp,
 * ...): the native body for exactly a MutatingScope, the method through the
 * class entry for anything else (every argument borrowed) */

zv::Val pt_mutating_scope_generalize_with_names(zend_object *scope, zend_object *otherScope, zval *writableVariableNames, zend_object *loopEntryScope)
{
	if (writableVariableNames != NULL && Z_TYPE_P(writableVariableNames) == IS_NULL) writableVariableNames = NULL;
	if (PT_MS_INHERITS(scope, "generalizewith") && EXPECTED(otherScope->ce == pt_ce_mutating_scope || instanceof_function(otherScope->ce, pt_ce_mutating_scope)) && EXPECTED(loopEntryScope == NULL || instanceof_function(loopEntryScope->ce, pt_ce_mutating_scope)) && EXPECTED(writableVariableNames == NULL || Z_TYPE_P(writableVariableNames) == IS_ARRAY)) {
		return MutatingScope(scope).generalizeWith(otherScope, writableVariableNames != NULL ? Z_ARRVAL_P(writableVariableNames) : NULL, loopEntryScope);
	}
	zval argv[3];
	ZVAL_OBJ(&argv[0], otherScope);
	if (writableVariableNames != NULL) {
		ZVAL_COPY_VALUE(&argv[1], writableVariableNames);
	} else {
		ZVAL_NULL(&argv[1]);
	}
	if (loopEntryScope != NULL) {
		ZVAL_OBJ(&argv[2], loopEntryScope);
	} else {
		ZVAL_NULL(&argv[2]);
	}
	return pt_type_call(scope, PT_LC("generalizewith"), 3, argv);
}

zv::Val pt_mutating_scope_forget_changed_loop_variables(zend_object *scope, zend_object *previousScope, zval *writtenVariableNames)
{
	if (writtenVariableNames != NULL && Z_TYPE_P(writtenVariableNames) == IS_NULL) writtenVariableNames = NULL;
	if (PT_MS_INHERITS(scope, "forgetchangedloopvariables") && EXPECTED(instanceof_function(previousScope->ce, pt_ce_mutating_scope))) {
		return MutatingScope(scope).forgetChangedLoopVariables(previousScope, writtenVariableNames != NULL ? Z_ARRVAL_P(writtenVariableNames) : NULL);
	}
	zval argv[2];
	ZVAL_OBJ(&argv[0], previousScope);
	if (writtenVariableNames != NULL) {
		ZVAL_COPY_VALUE(&argv[1], writtenVariableNames);
	} else {
		ZVAL_NULL(&argv[1]);
	}
	return pt_type_call(scope, PT_LC("forgetchangedloopvariables"), 2, argv);
}

zv::Val pt_mutating_scope_forget_loop_written_variables(zend_object *scope, zval *writtenVariableNames)
{
	if (writtenVariableNames != NULL && Z_TYPE_P(writtenVariableNames) == IS_NULL) writtenVariableNames = NULL;
	if (PT_MS_INHERITS(scope, "forgetloopwrittenvariables") && EXPECTED(writtenVariableNames == NULL || Z_TYPE_P(writtenVariableNames) == IS_ARRAY)) {
		return MutatingScope(scope).forgetLoopWrittenVariables(writtenVariableNames != NULL ? Z_ARRVAL_P(writtenVariableNames) : NULL);
	}
	zval argv[1];
	if (writtenVariableNames != NULL) {
		ZVAL_COPY_VALUE(&argv[0], writtenVariableNames);
	} else {
		ZVAL_NULL(&argv[0]);
	}
	return pt_type_call(scope, PT_LC("forgetloopwrittenvariables"), 1, argv);
}

zv::Val pt_mutating_scope_enter_foreach(zend_object *scope, zend_object *originalScope, zval *iteratee, zval *iterateeType, zval *nativeIterateeType, zend_string *valueName, zend_string *keyName, bool valueByRef)
{
	if (PT_MS_INHERITS(scope, "enterforeach") && EXPECTED(instanceof_function(originalScope->ce, pt_ce_mutating_scope))) return MutatingScope(scope).enterForeach(originalScope, iteratee, iterateeType, nativeIterateeType, valueName, keyName, valueByRef);
	zval argv[7];
	ZVAL_OBJ(&argv[0], originalScope);
	ZVAL_COPY_VALUE(&argv[1], iteratee);
	ZVAL_COPY_VALUE(&argv[2], iterateeType);
	ZVAL_COPY_VALUE(&argv[3], nativeIterateeType);
	ZVAL_STR(&argv[4], valueName);
	if (keyName != NULL) {
		ZVAL_STR(&argv[5], keyName);
	} else {
		ZVAL_NULL(&argv[5]);
	}
	ZVAL_BOOL(&argv[6], valueByRef);
	return pt_type_call(scope, PT_LC("enterforeach"), 7, argv);
}

zv::Val pt_mutating_scope_enter_foreach_key(zend_object *scope, zend_object *originalScope, zval *iteratee, zval *iterateeType, zval *nativeIterateeType, zend_string *keyName)
{
	if (PT_MS_INHERITS(scope, "enterforeachkey") && EXPECTED(instanceof_function(originalScope->ce, pt_ce_mutating_scope))) return MutatingScope(scope).enterForeachKey(originalScope, iteratee, iterateeType, nativeIterateeType, keyName);
	zv::Args argv{originalScope, iteratee, iterateeType, nativeIterateeType, keyName};
	return pt_type_call(scope, PT_LC("enterforeachkey"), 5, argv);
}

zv::Val pt_mutating_scope_enter_catch_type(zend_object *scope, zval *catchType, zend_string *variableName)
{
	if (PT_MS_INHERITS(scope, "entercatchtype")) return MutatingScope(scope).enterCatchType(catchType, variableName);
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], catchType);
	if (variableName != NULL) {
		ZVAL_STR(&argv[1], variableName);
	} else {
		ZVAL_NULL(&argv[1]);
	}
	return pt_type_call(scope, PT_LC("entercatchtype"), 2, argv);
}

zv::Val pt_mutating_scope_process_finally_scope(zend_object *scope, zend_object *finallyScope, zend_object *originalFinallyScope)
{
	if (PT_MS_INHERITS(scope, "processfinallyscope") && EXPECTED(instanceof_function(finallyScope->ce, pt_ce_mutating_scope) && instanceof_function(originalFinallyScope->ce, pt_ce_mutating_scope))) return MutatingScope(scope).processFinallyScope(finallyScope, originalFinallyScope);
	zv::Args argv{finallyScope, originalFinallyScope};
	return pt_type_call(scope, PT_LC("processfinallyscope"), 2, argv);
}

zv::Val pt_mutating_scope_process_always_iterable_foreach_scope_without_pollute(zend_object *scope, zend_object *finalScope)
{
	if (PT_MS_INHERITS(scope, "processalwaysiterableforeachscopewithoutpollute") && EXPECTED(instanceof_function(finalScope->ce, pt_ce_mutating_scope))) return MutatingScope(scope).processAlwaysIterableForeachScopeWithoutPollute(finalScope);
	zv::Args argv{finalScope};
	return pt_type_call(scope, PT_LC("processalwaysiterableforeachscopewithoutpollute"), 1, argv);
}

/* }}} */

/* {{{ the declaration handlers' scope calls (TraitUseHandler.cpp,
 * PropertyHooksProcessor.cpp, NamespaceHandler.cpp, DeclareHandler.cpp):
 * the native body for exactly a MutatingScope, the method otherwise */

zv::Val pt_mutating_scope_get_parent_scope(zend_object *scope)
{
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_get_parent_scope(scope);
	if (PT_MS_INHERITS(scope, "getparentscope")) return MutatingScope(scope).getParentScope();
	return pt_type_call(scope, PT_LC("getparentscope"), 0, NULL);
}

zv::Val pt_mutating_scope_enter_trait(zend_object *scope, zval *traitReflection)
{
	/* the handler's ClassReflection parameter check */
	if (PT_MS_INHERITS(scope, "entertrait") && EXPECTED(Z_TYPE_P(traitReflection) == IS_OBJECT && instanceof_function(Z_OBJCE_P(traitReflection), pt_ce_class_reflection))) return MutatingScope(scope).enterTrait(traitReflection);
	return pt_type_call(scope, PT_LC("entertrait"), 1, traitReflection);
}

zv::Val pt_mutating_scope_enter_namespace(zend_object *scope, zval *namespaceName)
{
	if (PT_MS_INHERITS(scope, "enternamespace") && EXPECTED(Z_TYPE_P(namespaceName) == IS_STRING)) return MutatingScope(scope).enterNamespace(Z_STR_P(namespaceName));
	return pt_type_call(scope, PT_LC("enternamespace"), 1, namespaceName);
}

zv::Val pt_mutating_scope_enter_declare_strict_types(zend_object *scope)
{
	if (PT_MS_INHERITS(scope, "enterdeclarestricttypes")) return MutatingScope(scope).enterDeclareStrictTypes();
	return pt_type_call(scope, PT_LC("enterdeclarestricttypes"), 0, NULL);
}

zv::Val pt_mutating_scope_enter_property_hook(zend_object *scope, zval *hook, zval *propertyName, zval *nativePropertyTypeNode, zval *phpDocPropertyType, zval *phpDocParameterTypes, zval *throwType, zval *deprecatedDescription, zval *isDeprecated, zval *isPure, zval *phpDocComment, zval *resolvedPhpDocBlock)
{
	auto objectOrNull = [](zval *value) { return Z_TYPE_P(value) == IS_OBJECT || Z_TYPE_P(value) == IS_NULL; };
	auto stringOrNull = [](zval *value) { return Z_TYPE_P(value) == IS_STRING || Z_TYPE_P(value) == IS_NULL; };
	/* the handler's parameter checks; anything else takes the method and its
	 * coercion or TypeError */
	if (PT_MS_INHERITS(scope, "enterpropertyhook") && EXPECTED(Z_TYPE_P(hook) == IS_OBJECT && Z_TYPE_P(propertyName) == IS_STRING && objectOrNull(nativePropertyTypeNode) && objectOrNull(phpDocPropertyType) && Z_TYPE_P(phpDocParameterTypes) == IS_ARRAY && objectOrNull(throwType) && stringOrNull(deprecatedDescription) && (Z_TYPE_P(isDeprecated) == IS_TRUE || Z_TYPE_P(isDeprecated) == IS_FALSE) && (Z_TYPE_P(isPure) == IS_TRUE || Z_TYPE_P(isPure) == IS_FALSE || Z_TYPE_P(isPure) == IS_NULL) && stringOrNull(phpDocComment) && objectOrNull(resolvedPhpDocBlock))) {
		return MutatingScope(scope).enterPropertyHook(hook, Z_STR_P(propertyName), nativePropertyTypeNode, phpDocPropertyType, phpDocParameterTypes, throwType, deprecatedDescription, Z_TYPE_P(isDeprecated) == IS_TRUE, isPure, phpDocComment, resolvedPhpDocBlock);
	}
	zval argv[11];
	ZVAL_COPY_VALUE(&argv[0], hook);
	ZVAL_COPY_VALUE(&argv[1], propertyName);
	ZVAL_COPY_VALUE(&argv[2], nativePropertyTypeNode);
	ZVAL_COPY_VALUE(&argv[3], phpDocPropertyType);
	ZVAL_COPY_VALUE(&argv[4], phpDocParameterTypes);
	ZVAL_COPY_VALUE(&argv[5], throwType);
	ZVAL_COPY_VALUE(&argv[6], deprecatedDescription);
	ZVAL_COPY_VALUE(&argv[7], isDeprecated);
	ZVAL_COPY_VALUE(&argv[8], isPure);
	ZVAL_COPY_VALUE(&argv[9], phpDocComment);
	ZVAL_COPY_VALUE(&argv[10], resolvedPhpDocBlock);
	return pt_type_call(scope, PT_LC("enterpropertyhook"), 11, argv);
}

/* }}} */

/* {{{ the unary, cast and string expression handlers' reads */

zv::Val pt_mutating_scope_obtain_result_for_node(zend_object *scope, zend_object *node)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope || PT_TYPE_METHOD_IS(scope, PT_LC("obtainresultfornode"), msObtainResultForNode))) return MutatingScope(scope).obtainResultForNode(node);
	zv::Args argv{node};
	return pt_type_call(scope, PT_LC("obtainresultfornode"), 1, argv);
}

/* }}} */

/* {{{ the match expression's scope calls (MatchHandler.cpp): the native body
 * for a MutatingScope (or a subclass inheriting the method), the method
 * otherwise */

zv::Val pt_mutating_scope_enter_match(zend_object *scope, zend_object *expr, zval *condType, zval *condNativeType)
{
	if (PT_MS_INHERITS(scope, "entermatch")) {
		zend_class_entry *matchCe = pt_class(PT_CLASS_MATCH);
		if (UNEXPECTED(matchCe == NULL)) return zv::Val();
		if (EXPECTED(instanceof_function(expr->ce, matchCe) && Z_TYPE_P(condType) == IS_OBJECT && Z_TYPE_P(condNativeType) == IS_OBJECT)) return MutatingScope(scope).enterMatch(expr, condType, condNativeType);
	}
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	zv::Args argv{&exprZv, condType, condNativeType};
	return pt_type_call(scope, PT_LC("entermatch"), 3, argv);
}

zv::Val pt_mutating_scope_add_type_to_expression(zend_object *scope, zend_object *expr, zval *type)
{
	if (PT_MS_INHERITS(scope, "addtypetoexpression")) {
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) return zv::Val();
		if (EXPECTED(instanceof_function(expr->ce, exprCe) && Z_TYPE_P(type) == IS_OBJECT)) return MutatingScope(scope).addTypeToExpression(expr, type);
	}
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	zv::Args argv{&exprZv, type};
	return pt_type_call(scope, PT_LC("addtypetoexpression"), 2, argv);
}

zv::Val pt_mutating_scope_remove_type_from_expression(zend_object *scope, zend_object *expr, zval *typeToRemove)
{
	if (PT_MS_INHERITS(scope, "removetypefromexpression")) {
		zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
		if (UNEXPECTED(exprCe == NULL)) return zv::Val();
		if (EXPECTED(instanceof_function(expr->ce, exprCe) && Z_TYPE_P(typeToRemove) == IS_OBJECT)) return MutatingScope(scope).removeTypeFromExpression(expr, typeToRemove);
	}
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	zv::Args argv{&exprZv, typeToRemove};
	return pt_type_call(scope, PT_LC("removetypefromexpression"), 2, argv);
}

/* }}} */

/* {{{ NodeCallbackScope.cpp's entries: the MutatingScope bodies its
 * overrides wrap (parent::...), the protected findSettledStoredResult() it
 * inherits, the walk-flavour create() of its toWalkScope(), and a dispatched
 * filterBy*Value() on any scope */

zv::Val pt_mutating_scope_find_settled_stored_result(zend_object *scope, zend_object *node)
{
	return MutatingScope(scope).findSettledStoredResult(node);
}

zv::Val pt_mutating_scope_parent_filter_by_value(zend_object *scope, zend_object *expr, bool truthy)
{
	return MutatingScope(scope).filterByValue(expr, truthy);
}

zv::Val pt_mutating_scope_parent_push_in_function_call(zend_object *scope, zval *reflection, zval *parameter, bool rememberTypes)
{
	return MutatingScope(scope).pushInFunctionCall(reflection, parameter, rememberTypes);
}

zv::Val pt_mutating_scope_parent_pop_in_function_call(zend_object *scope)
{
	return MutatingScope(scope).popInFunctionCall();
}

zv::Val pt_mutating_scope_parent_get_parent_scope(zend_object *scope)
{
	return MutatingScope(scope).getParentScope();
}

zv::Val pt_mutating_scope_create_walk_scope(zend_object *scope)
{
	return MutatingScope(scope).createWalkScope();
}

zv::Val pt_mutating_scope_filter_by_value(zend_object *scope, zend_object *expr, bool truthy)
{
	if (EXPECTED(scope->ce == pt_ce_mutating_scope)) return MutatingScope(scope).filterByValue(expr, truthy);
	if (scope->ce == pt_ce_node_callback_scope) return pt_node_callback_scope_filter_by_value(scope, expr, truthy);
	zend_class_entry *exprCe = pt_class(PT_CLASS_EXPR);
	if (UNEXPECTED(exprCe == NULL)) return zv::Val();
	if (EXPECTED(instanceof_function(expr->ce, exprCe))) {
		if (truthy ? PT_TYPE_METHOD_IS(scope, PT_LC("filterbytruthyvalue"), msFilterByTruthyValue) : PT_TYPE_METHOD_IS(scope, PT_LC("filterbyfalseyvalue"), msFilterByFalseyValue)) return MutatingScope(scope).filterByValue(expr, truthy);
	}
	zval exprZv;
	ZVAL_OBJ(&exprZv, expr);
	return truthy ? pt_type_call(scope, PT_LC("filterbytruthyvalue"), 1, &exprZv) : pt_type_call(scope, PT_LC("filterbyfalseyvalue"), 1, &exprZv);
}

/* }}} */
