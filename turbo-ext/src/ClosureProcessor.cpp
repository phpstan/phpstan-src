/*
 * PHPStanTurbo\ClosureProcessor — native implementation of
 * PHPStan\Analyser\ClosureProcessor.
 *
 * A DI service (#[AutowiredService]): the constructor keeps the twin's
 * arginfo so Nette autowires it. processClosureNode(),
 * processArrowFunctionNode() and processImmediatelyCalledCallable() — called
 * by the closure / arrow function handlers and ArgumentsHandler — are
 * exported as pt_closure_processor_*() (Engine.h conventions). ParametersProcessor
 * is still looked up in the container per call, as the twin does (the
 * attribute → argument → closure recursion constructor injection cannot
 * express).
 *
 * The body walks recurse through NodeScopeResolver's direct entries, which
 * keep the fresh-stack guard on the path. The gatherer frames the twin pushes
 * are native closures capturing what the PHP closures capture: the closure
 * gatherer's nine lists and $closureScope by reference (the convergence loop
 * and the replay reassign $closureScope after the gatherer is created), the
 * arrow function gatherer's scope by value. The arrow function result's
 * `static fn () => new MixedType()` is a native closure too.
 *
 * ClosureParameterResolver, ClosureTypeResolver, ParametersProcessor,
 * MutatingScope, ExpressionContext / StatementContext, the storage,
 * statement / expression results, ProcessClosureResult /
 * ProcessArrowFunctionResult, VariableLivenessResolver, VariableFlow,
 * RecordingNodeCallback and NodeScopeResolver are called through their direct
 * entries; the virtual nodes the twin emits (InClosureNode,
 * ClosureReturnStatementsNode, InArrowFunctionNode, ReturnStatement,
 * InvalidateExprNode) and NodeFinder's matching stay PHP classes / the native
 * node finder.
 */

#include "support.h"
#include "generated/ClosureProcessor.h"

namespace slots = ptdecl::ClosureProcessor::slot;
namespace sigs = ptdecl::ClosureProcessor::sig;
#include "ClosureSupport.h"
#include "generated/RecordingNodeCallback.h"

zend_class_entry *pt_ce_closure_processor = nullptr;

namespace {

/* NodeScopeResolver::GENERALIZE_AFTER_ITERATION / ::LOOP_SCOPE_ITERATIONS */
constexpr zend_long PT_CP_GENERALIZE_AFTER_ITERATION_LIMIT = 1;
constexpr zend_long PT_CP_LOOP_SCOPE_ITERATIONS_LIMIT = 10;

/* the attribute names (ClosureArgVisitor::ATTRIBUTE_NAME,
 * ArrowFunctionArgVisitor::ATTRIBUTE_NAME,
 * ImmediatelyInvokedClosureVisitor::ATTRIBUTE_NAME) and 'this', permanent
 * interned strings (module startup) */
zend_string *pt_cp_closure_call_args = nullptr;
zend_string *pt_cp_arrow_function_call_args = nullptr;
zend_string *pt_cp_immediately_invoked_closure = nullptr;
zend_string *pt_cp_this = nullptr;

pt_method_site pt_cp_get_by_type_site;
pt_method_site pt_cp_invalidate_expr_node_get_expr_site;
pt_property_site pt_cp_invalidate_expr_node_expr_site;
pt_property_site pt_cp_return_node_site;

/* $this->container->getByType(ParametersProcessor::class) */
zv::Val getParametersProcessor(zval *container)
{
	if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function getByType() on %s", zend_zval_value_name(container));
		return zv::Val();
	}
	zval className;
	ZVAL_STRINGL(&className, "PHPStan\\Analyser\\ParametersProcessor", sizeof("PHPStan\\Analyser\\ParametersProcessor") - 1);
	zv::Val service = pt_call_method_cached(pt_cp_get_by_type_site, Z_OBJ_P(container), PT_LC("getbytype"), 1, &className);
	zval_ptr_dtor(&className);
	return service;
}

/* $this->container->getByType(AttributesHandler::class) */
zv::Val getAttributesHandler(zval *container)
{
	if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function getByType() on %s", zend_zval_value_name(container));
		return zv::Val();
	}
	zval className;
	ZVAL_STRINGL(&className, "PHPStan\\Analyser\\AttributesHandler", sizeof("PHPStan\\Analyser\\AttributesHandler") - 1);
	zv::Val service = pt_call_method_cached(pt_cp_get_by_type_site, Z_OBJ_P(container), PT_LC("getbytype"), 1, &className);
	zval_ptr_dtor(&className);
	return service;
}

/* $invalidateExprNode->getExpr(): the final node's promoted $expr, the method
 * of anything else; UNDEF = pending exception */
zv::Val invalidateExprNodeExpr(zval *node)
{
	if (UNEXPECTED(Z_TYPE_P(node) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function getExpr() on %s", zend_zval_value_name(node));
		return zv::Val();
	}
	zend_class_entry *invalidateExprNodeCe = pt_class(PT_CLASS_INVALIDATE_EXPR_NODE);
	if (UNEXPECTED(invalidateExprNodeCe == NULL)) return zv::Val();
	if (EXPECTED(Z_OBJCE_P(node) == invalidateExprNodeCe)) {
		zval *expr = ptclosure::prop(pt_cp_invalidate_expr_node_expr_site, node, PT_LC("expr"));
		return expr != NULL ? zv::Val::copyOf(zv::Ref(expr)) : zv::Val();
	}
	return pt_call_method_cached(pt_cp_invalidate_expr_node_get_expr_site, Z_OBJ_P(node), PT_LC("getexpr"), 0, NULL);
}

/* static function (Node $node, Scope $scope) use (&$executionEnds,
 * &$gatheredReturnStatements, &$gatheredReturnStatementsAfterFinally,
 * &$gatheredReturnStatementsWithScope, &$gatheredYieldStatements,
 * &$gatheredYieldStatementsWithScope, &$closureScope, &$closureImpurePoints,
 * &$invalidateExpressions): void — captures in that order, all by reference */
enum : uint32_t
{
	PT_CP_EXECUTION_ENDS = 0,
	PT_CP_RETURN_STATEMENTS,
	PT_CP_RETURN_STATEMENTS_AFTER_FINALLY,
	PT_CP_RETURN_STATEMENTS_WITH_SCOPE,
	PT_CP_YIELD_STATEMENTS,
	PT_CP_YIELD_STATEMENTS_WITH_SCOPE,
	PT_CP_CLOSURE_SCOPE,
	PT_CP_CLOSURE_IMPURE_POINTS,
	PT_CP_INVALIDATE_EXPRESSIONS,
	PT_CP_CLOSURE_GATHERER_CAPTURES,
};

void closureGathererBody(zval *captures, uint32_t argc, zval *argv, zval *return_value)
{
	(void) return_value;
	if (UNEXPECTED(!ptcall::requireArguments(argc, 2, "PHPStan\\Analyser\\ClosureProcessor::{closure}"))) return;
	zval *node = &argv[0];
	zval *scope = &argv[1];
	if (ptclosure::differentAnonymousFunction(scope, Z_REFVAL(captures[PT_CP_CLOSURE_SCOPE])) != 0) return;

	int is = ptclosure::instanceOf(node, PT_CLASS_PROPERTY_ASSIGN_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		(void) ptclosure::gatherPropertyAssign(node, scope, &captures[PT_CP_CLOSURE_IMPURE_POINTS], &captures[PT_CP_INVALIDATE_EXPRESSIONS]);
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_EXECUTION_END_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		ptsh::appendToReference(&captures[PT_CP_EXECUTION_ENDS], node);
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_RETURN_AFTER_FINALLY_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		zval *returnNode = ptclosure::prop(pt_cp_return_node_site, node, PT_LC("returnNode"));
		if (UNEXPECTED(returnNode == NULL)) return;
		zv::Args statementArgv{scope, returnNode};
		zv::Val statement = pt_type_new(PT_CLASS_RETURN_STATEMENT, 2, statementArgv);
		if (UNEXPECTED(statement.isUndef())) return;
		ptsh::appendToReference(&captures[PT_CP_RETURN_STATEMENTS_AFTER_FINALLY], statement.raw());
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_INVALIDATE_EXPR_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		ptsh::appendToReference(&captures[PT_CP_INVALIDATE_EXPRESSIONS], node);
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_YIELD);
	if (UNEXPECTED(is < 0)) return;
	if (!is) {
		is = ptclosure::instanceOf(node, PT_CLASS_YIELD_FROM);
		if (UNEXPECTED(is < 0)) return;
	}
	if (is) {
		ptsh::appendToReference(&captures[PT_CP_YIELD_STATEMENTS], node);
		zv::Val pair = ptclosure::pairOf(node, scope);
		ptsh::appendToReference(&captures[PT_CP_YIELD_STATEMENTS_WITH_SCOPE], pair.raw());
	}
	is = ptclosure::instanceOf(node, PT_CLASS_RETURN_STMT);
	if (UNEXPECTED(is < 0) || !is) return;

	zv::Args statementArgv{scope, node};
	zv::Val statement = pt_type_new(PT_CLASS_RETURN_STATEMENT, 2, statementArgv);
	if (UNEXPECTED(statement.isUndef())) return;
	ptsh::appendToReference(&captures[PT_CP_RETURN_STATEMENTS], statement.raw());
	zv::Val pair = ptclosure::pairOf(node, scope);
	ptsh::appendToReference(&captures[PT_CP_RETURN_STATEMENTS_WITH_SCOPE], pair.raw());
}

/* static function (Node $node, Scope $innerScope) use ($arrowFunctionScope,
 * &$arrowFunctionImpurePoints, &$invalidateExpressions, &$isGenerator): void */
void arrowFunctionGathererBody(zval *captures, uint32_t argc, zval *argv, zval *return_value)
{
	(void) return_value;
	ptclosure::arrowFunctionGatherer(captures, argc, argv, "PHPStan\\Analyser\\ClosureProcessor::{closure}", &captures[3]);
}

/* static fn () => new MixedType() */
void mixedTypeCallbackBody(zval *captures, uint32_t argc, zval *argv, zval *return_value)
{
	(void) captures;
	(void) argc;
	(void) argv;
	zv::Val type = pt_type_new_mixed_type();
	if (UNEXPECTED(type.isUndef())) return;
	type.intoReturnValue(return_value);
}

/* NodeFinder's filter `$node instanceof Variable && in_array($node->name, $uses, true)` */
struct UsedVariableFindCtx : pt_find_ctx
{
	HashTable *uses;
};

bool usedVariableMatcher(zend_object *node, void *vctx)
{
	UsedVariableFindCtx *ctx = static_cast<UsedVariableFindCtx *>(static_cast<pt_find_ctx *>(vctx));
	if (!instanceof_function(node->ce, ctx->target_ce)) return false;
	zval *name = pt_property_cached(ptclosure::variableNameSite, node, PT_LC("name"));
	if (UNEXPECTED(name == NULL)) return false;
	ZVAL_DEREF(name);
	for (zv::ArrayEntry entry : zv::TableRef(ctx->uses)) {
		if (zend_is_identical(name, entry.value().deref().raw())) return true;
	}
	return false;
}

/* array_merge($a, $b) of two lists */
zv::Val mergeLists(zval *a, zval *b)
{
	zv::Arr merged = zv::Arr::empty();
	if (UNEXPECTED(!pt_callable_array_merge_into(merged, a) || !pt_callable_array_merge_into(merged, b))) return zv::Val();
	return zv::Val(std::move(merged));
}

/* array_map(static fn (InternalThrowPoint $throwPoint) => $throwPoint->toPublic(), $throwPoints) */
zv::Val throwPointsToPublic(zval *throwPoints)
{
	HashTable *table = Z_ARRVAL_P(throwPoints);
	uint32_t count = zend_hash_num_elements(table);
	if (count == 0) return zv::Val(zv::Arr::empty());
	zv::Arr mapped = zv::Arr::create(count);
	for (zv::ArrayEntry entry : zv::TableRef(table)) {
		zv::Val publicPoint = pt_internal_throw_point_to_public(entry.value().deref().raw());
		if (UNEXPECTED(publicPoint.isUndef())) return zv::Val();
		if (entry.hasStringKey()) {
			mapped.set(entry.stringKey(), std::move(publicPoint));
		} else {
			zval value = publicPoint.take();
			zend_hash_index_update(mapped.table(), entry.indexKey(), &value);
		}
	}
	return zv::Val(std::move(mapped));
}


/* the attribute ArgumentsHandler sets through markCallbackArgument() */
zend_string *pt_cp_invoked_during_call = nullptr;

/* the private statics $closureTypeWalkDepth / $cappedClosureTypeWalks */
int pt_cp_closure_type_walk_depth = 0;
int pt_cp_capped_closure_type_walks = 0;

pt_method_site pt_cp_stats_increment_site;
pt_method_site pt_cp_walk_template_types_restore_site;
zend_string *pt_cp_node_scope_resolver_class = nullptr;

/* TemplateArgumentStats::$enabled && TemplateArgumentStats::increment('closureTypeBodyWalks'); false = pending exception */
[[nodiscard]] bool countClosureTypeBodyWalk()
{
	zend_class_entry *ce = pt_class(PT_CLASS_TEMPLATE_ARGUMENT_STATS);
	if (UNEXPECTED(ce == NULL)) return false;
	zval *enabled = zend_read_static_property(ce, PT_LC("enabled"), 0);
	if (UNEXPECTED(enabled == NULL)) return false;
	ZVAL_DEREF(enabled);
	if (EXPECTED(Z_TYPE_P(enabled) != IS_TRUE)) return true;
	zval counter;
	ZVAL_STRINGL(&counter, "closureTypeBodyWalks", sizeof("closureTypeBodyWalks") - 1);
	zv::Val result = pt_call_static_cached(pt_cp_stats_increment_site, PT_CLASS_TEMPLATE_ARGUMENT_STATS, PT_LC("increment"), 1, &counter);
	zval_ptr_dtor(&counter);
	return !result.isUndef();
}

/* ClosureWalkTemplateTypes::restore($type, $suffix) */
zv::Val walkTemplateTypesRestore(zv::Val type, zend_string *suffix)
{
	if (UNEXPECTED(type.isUndef())) return type;
	zv::Args argv{type.raw(), suffix};
	return pt_call_static_cached(pt_cp_walk_template_types_restore_site, PT_CLASS_CLOSURE_WALK_TEMPLATE_TYPES, PT_LC("restore"), 2, argv);
}

/* $readScope->resolvedTypes = [] — the public memo, written through the
 * engine path like MutatingScope's own copies of it; false = pending
 * exception */
[[nodiscard]] bool forgetResolvedTypes(zval *readScope)
{
	if (UNEXPECTED(Z_TYPE_P(readScope) != IS_OBJECT)) {
		zend_throw_error(NULL, "Attempt to assign property \"resolvedTypes\" on %s", zend_zval_value_name(readScope));
		return false;
	}
	zval empty;
	ZVAL_EMPTY_ARRAY(&empty);
	zend_object *object = Z_OBJ_P(readScope);
	zend_update_property(object->ce, object, PT_LC("resolvedTypes"), &empty);
	return EXPECTED(EG(exception) == NULL);
}

/* foreach ($statements as [, $readScope]) { $readScope->toWalkScope()->resolvedTypes = []; }
 * over the gathered [$node, $scope] pairs; false = pending exception */
[[nodiscard]] bool forgetGatheredResolvedTypes(zval *statements)
{
	for (zv::ArrayEntry entry : zv::ArrRef(statements)) {
		zval *pair = entry.value().deref().raw();
		zval *readScope = Z_TYPE_P(pair) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(pair), 1) : NULL;
		if (UNEXPECTED(readScope == NULL)) {
			zend_throw_error(NULL, "Cannot destructure the gathered statement pair");
			return false;
		}
		ZVAL_DEREF(readScope);
		if (UNEXPECTED(Z_TYPE_P(readScope) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function toWalkScope() on %s", zend_zval_value_name(readScope));
			return false;
		}
		zv::Val walkScope = pt_mutating_scope_to_walk_scope(Z_OBJ_P(readScope));
		if (UNEXPECTED(walkScope.isUndef() || !forgetResolvedTypes(walkScope.raw()))) return false;
	}
	return true;
}

/* $this->container->getByType(NodeScopeResolver::class) */
zv::Val nodeScopeResolverFromContainer(zval *container)
{
	if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function getByType() on %s", zend_zval_value_name(container));
		return zv::Val();
	}
	zval className;
	ZVAL_INTERNED_STR(&className, pt_cp_node_scope_resolver_class);
	return pt_call_method_cached(pt_cp_get_by_type_site, Z_OBJ_P(container), PT_LC("getbytype"), 1, &className);
}

/* the node callback createClosureTypeGatherer() returns: static function
 * (Node $node, Scope $scope) use ($functionScope, &$impurePoints,
 * &$invalidateExpressions, &$returnStatements, &$yieldStatements,
 * &$executionEnds): void — captures in that order */
void closureTypeGathererBody(zval *captures, uint32_t argc, zval *argv, zval *return_value)
{
	(void) return_value;
	if (UNEXPECTED(!ptcall::requireArguments(argc, 2, "PHPStan\\Analyser\\ClosureProcessor::{closure}"))) return;
	zval *node = &argv[0];
	zval *scope = &argv[1];
	if (ptclosure::differentAnonymousFunction(scope, &captures[0]) != 0) return;

	int is = ptclosure::instanceOf(node, PT_CLASS_INVALIDATE_EXPR_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		ptsh::appendToReference(&captures[2], node);
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_PROPERTY_ASSIGN_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		(void) ptclosure::gatherPropertyAssign(node, scope, &captures[1], &captures[2]);
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_EXECUTION_END_NODE);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		ptsh::appendToReference(&captures[5], node);
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_RETURN_STMT);
	if (UNEXPECTED(is < 0)) return;
	if (is) {
		zv::Val pair = ptclosure::pairOf(node, scope);
		ptsh::appendToReference(&captures[3], pair.raw());
		return;
	}
	is = ptclosure::instanceOf(node, PT_CLASS_YIELD);
	if (UNEXPECTED(is < 0)) return;
	if (!is) {
		is = ptclosure::instanceOf(node, PT_CLASS_YIELD_FROM);
		if (UNEXPECTED(is < 0) || !is) return;
	}
	zv::Val pair = ptclosure::pairOf(node, scope);
	ptsh::appendToReference(&captures[4], pair.raw());
}

/* the attribute flag $expr->getAttribute($name) === true */
bool attributeIsTrue(zval *expr, zend_string *name)
{
	zval *value = ptclosure::attribute(expr, name);
	if (value == NULL) return false;
	ZVAL_DEREF(value);
	return Z_TYPE_P(value) == IS_TRUE;
}

/* Mirrors enterWhereInvoked() (the entered scope owned; UNDEF passes through) */
zv::Val enterWhereInvoked(zv::Val functionScope, zval *expr)
{
	if (UNEXPECTED(functionScope.isUndef())) return functionScope;
	if (attributeIsTrue(expr, pt_cp_immediately_invoked_closure) || attributeIsTrue(expr, pt_cp_invoked_during_call)) return functionScope;
	if (UNEXPECTED(!functionScope.ref().isObject())) {
		zend_throw_error(NULL, "Call to a member function forgetMutablePropertyFetches() on %s", zend_zval_value_name(functionScope.raw()));
		return zv::Val();
	}
	return pt_mutating_scope_forget_mutable_property_fetches(Z_OBJ_P(functionScope.raw()));
}

/* an owned `$x = []` captured by reference */
inline zv::Val newListReference()
{
	return ptsh::newArrayReference();
}

} // namespace

namespace phpstanturbo {

/* Mirrors PHPStan\Analyser\ClosureProcessor; UNDEF / false = pending
 * exception. */
class ClosureProcessor
{
public:
	explicit ClosureProcessor(zend_object *self) : self(self) {}

	/* the constructor body: the promoted properties */
	void construct(zval *container, zval *expressionResultFactory, zval *closureParameterResolver, zval *closureTypeResolver, zval *contextualClosureParameterResolver, zval *closureSignatureInference)
	{
		writeSlot(slots::container, container);
		writeSlot(slots::expressionResultFactory, expressionResultFactory);
		writeSlot(slots::closureParameterResolver, closureParameterResolver);
		writeSlot(slots::closureTypeResolver, closureTypeResolver);
		writeSlot(slots::contextualClosureParameterResolver, contextualClosureParameterResolver);
		writeSlot(slots::closureSignatureInference, closureSignatureInference);
	}

	/* Mirrors the private enterBoundThis() (the scope borrowed; the result
	 * owned) */
	zv::Val enterBoundThis(zval *scope, zval *expr) const
	{
		zv::Val bodyThis = pt_closure_signature_inference_get_body_this(slot(slots::closureSignatureInference), scope, expr);
		if (UNEXPECTED(bodyThis.isUndef())) return zv::Val();
		if (bodyThis.isNull()) return zv::Val::copyOf(zv::Ref(scope));
		zval *thisType = zend_hash_index_find(Z_ARRVAL_P(bodyThis.raw()), 0);
		zval *scopeClasses = zend_hash_index_find(Z_ARRVAL_P(bodyThis.raw()), 1);
		zv::Val nativeThisType = pt_type_new_object_without_class_type();
		if (UNEXPECTED(nativeThisType.isUndef())) return zv::Val();
		zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(scope), pt_cp_this, thisType, nativeThisType.raw(), pt_trinary_singleton(PT_TRI_YES));
		if (UNEXPECTED(assigned.isUndef())) return zv::Val();
		return pt_mutating_scope_with_closure_bind_scope_classes(Z_OBJ_P(assigned.raw()), scopeClasses);
	}

	/* Mirrors getClosureType() ($storage, $passedToType NULL for null,
	 * $byRefUseTypes NULL for []) */
	zv::Val getClosureType(zval *scope, zval *expr, zval *storage, zval *passedToTypeArg, zval *byRefUseTypes) const
	{
		zv::Str templateSuffix = zv::Str::adopt(zend_strpprintf(0, "@%u", Z_OBJ_HANDLE_P(expr)));
		zval *closureTypeResolver = slot(slots::closureTypeResolver);
		zv::Val passedToTypes = pt_closure_type_resolver_get_walk_passed_to_types(closureTypeResolver, scope, passedToTypeArg, templateSuffix.get());
		if (UNEXPECTED(passedToTypes.isUndef())) return zv::Val();
		zval *passedToType = zend_hash_index_find(Z_ARRVAL_P(passedToTypes.raw()), 0);
		zval *nativePassedToType = zend_hash_index_find(Z_ARRVAL_P(passedToTypes.raw()), 1);
		if (passedToType != NULL && Z_TYPE_P(passedToType) == IS_NULL) passedToType = NULL;
		if (nativePassedToType != NULL && Z_TYPE_P(nativePassedToType) == IS_NULL) nativePassedToType = NULL;
		zv::Val cached = pt_closure_type_resolver_find_cached_closure_type(closureTypeResolver, scope, expr, storage, passedToType, nativePassedToType, byRefUseTypes, templateSuffix.get());
		if (UNEXPECTED(cached.isUndef())) return zv::Val();
		if (!cached.isNull()) return cached;
		if (pt_cp_closure_type_walk_depth >= 2) {
			pt_cp_capped_closure_type_walks++;
			return pt_closure_type_resolver_get_shallow_closure_type(closureTypeResolver, scope, expr, storage, passedToType);
		}
		if (UNEXPECTED(!countClosureTypeBodyWalk())) return zv::Val();

		zv::Val nodeScopeResolver = nodeScopeResolverFromContainer(slot(slots::container));
		if (UNEXPECTED(nodeScopeResolver.isUndef())) return zv::Val();
		zv::Val parameters, nativeParameters;
		if (UNEXPECTED(!pt_contextual_closure_parameter_resolver_resolve(slot(slots::contextualClosureParameterResolver), scope, expr, storage, passedToType, nativePassedToType, parameters, nativeParameters))) return zv::Val();
		int isArrowFunction = ptclosure::instanceOf(expr, PT_CLASS_ARROW_FUNCTION);
		if (UNEXPECTED(isArrowFunction < 0)) return zv::Val();
		zv::Val impurePoints = ptsh::newArrayReference();
		zv::Val invalidateExpressions = ptsh::newArrayReference();
		zv::Val returnStatements = ptsh::newArrayReference();
		zv::Val yieldStatements = ptsh::newArrayReference();
		zv::Val executionEnds = ptsh::newArrayReference();
		zv::Val walkStorage = pt_expression_result_storage_new();
		if (UNEXPECTED(walkStorage.isUndef())) return zv::Val();

		zv::Val boundScope = enterBoundThis(scope, expr);
		if (UNEXPECTED(boundScope.isUndef())) return zv::Val();
		zv::Val functionScope = isArrowFunction
			? pt_mutating_scope_enter_arrow_function_without_reflection(Z_OBJ_P(boundScope.raw()), expr, parameters.raw(), nativeParameters.raw())
			: pt_mutating_scope_enter_anonymous_function_without_reflection(Z_OBJ_P(boundScope.raw()), expr, parameters.raw(), nativeParameters.raw());
		functionScope = enterWhereInvoked(std::move(functionScope), expr);
		if (UNEXPECTED(functionScope.isUndef())) return zv::Val();
		if (UNEXPECTED(!functionScope.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function pushExpressionResultStorage() on %s", zend_zval_value_name(functionScope.raw()));
			return zv::Val();
		}
		if (!isArrowFunction && byRefUseTypes != NULL) {
			for (zv::ArrayEntry entry : zv::ArrRef(byRefUseTypes)) {
				zend_string *name = entry.stringKeyOrNull();
				zv::Str nameHold = name != NULL ? zv::Str::copyOf(name) : zv::Str::adopt(zend_ulong_to_str(entry.indexKey()));
				zval *byRefUseType = entry.value().deref().raw();
				zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(functionScope.raw()), nameHold.get(), byRefUseType, byRefUseType, pt_trinary_singleton(PT_TRI_YES));
				if (UNEXPECTED(assigned.isUndef())) return zv::Val();
				functionScope = std::move(assigned);
			}
		}

		pt_cp_closure_type_walk_depth++;
		int cappedBefore = pt_cp_capped_closure_type_walks;
		zv::Val walkResult;
		if (EXPECTED(pt_mutating_scope_push_expression_result_storage(Z_OBJ_P(functionScope.raw()), walkStorage.raw()))) {
			zval captures[6];
			ZVAL_COPY_VALUE(&captures[0], functionScope.raw());
			ZVAL_COPY_VALUE(&captures[1], impurePoints.raw());
			ZVAL_COPY_VALUE(&captures[2], invalidateExpressions.raw());
			ZVAL_COPY_VALUE(&captures[3], returnStatements.raw());
			ZVAL_COPY_VALUE(&captures[4], yieldStatements.raw());
			ZVAL_COPY_VALUE(&captures[5], executionEnds.raw());
			zv::Val callback = pt_native_closure_new(&closureTypeGathererBody, 6, captures, 0b111110);
			if (isArrowFunction) {
				zval *body = ptclosure::prop(ptclosure::arrowExprSite, expr, PT_LC("expr"));
				if (EXPECTED(body != NULL)) {
					zv::Val bodyHold = zv::Val::copyOf(zv::Ref(body));
					zv::Val stmt = pt_type_new(PT_CLASS_EXPRESSION_STMT, 1, bodyHold.raw());
					zv::Val context = pt_expression_context_create_deep();
					if (EXPECTED(!stmt.isUndef() && !context.isUndef())) {
						walkResult = pt_node_scope_resolver_process_expr_node(nodeScopeResolver.raw(), stmt.raw(), bodyHold.raw(), functionScope.raw(), walkStorage.raw(), callback.raw(), context.raw());
					}
				}
			} else {
				zval *stmts = ptclosure::prop(ptclosure::stmtsSite, expr, PT_LC("stmts"));
				/* while the enclosing body observes, the body's template arguments
				 * stay unresolved in the closure type, like those of an arrow
				 * function: where the returned value goes decides them */
				zv::Val frame = pt_mutating_scope_get_current_template_argument_frame(Z_OBJ_P(scope));
				bool observingClosures = false;
				if (EXPECTED(stmts != NULL && !frame.isUndef()) && (frame.isNull() || EXPECTED(pt_template_argument_frame_is_observing_closures(frame.raw(), observingClosures)))) {
					zv::Val stmtsHold = zv::Val::copyOf(zv::Ref(stmts));
					zv::Val context = pt_statement_context_create_top_level(!observingClosures);
					if (EXPECTED(!context.isUndef())) {
						walkResult = pt_node_scope_resolver_process_stmt_nodes_internal(nodeScopeResolver.raw(), expr, stmtsHold.raw(), functionScope.raw(), walkStorage.raw(), callback.raw(), context.raw());
					}
				}
			}
			pt_finally([&]() {
				(void) pt_mutating_scope_pop_expression_result_storage(Z_OBJ_P(functionScope.raw()));
				pt_cp_closure_type_walk_depth--;
			});
		} else {
			pt_cp_closure_type_walk_depth--;
		}
		if (UNEXPECTED(walkResult.isUndef() || EG(exception) != NULL)) return zv::Val();
		bool capped = pt_cp_capped_closure_type_walks != cappedBefore;
		zval *readableStorage = capped ? NULL : walkStorage.raw();

		zv::Val throwPointsHold, impurePointsHold;
		if (isArrowFunction) {
			zval *resultThrowPoints = pt_expression_result_throw_points(walkResult.raw(), throwPointsHold);
			if (UNEXPECTED(resultThrowPoints == NULL)) return zv::Val();
			zv::Val throwPoints = throwPointsToPublic(resultThrowPoints);
			if (UNEXPECTED(throwPoints.isUndef())) return zv::Val();
			zval *resultImpurePoints = pt_expression_result_impure_points(walkResult.raw(), impurePointsHold);
			if (UNEXPECTED(resultImpurePoints == NULL)) return zv::Val();
			zv::Val allImpurePoints = mergeLists(Z_REFVAL_P(impurePoints.raw()), resultImpurePoints);
			if (UNEXPECTED(allImpurePoints.isUndef())) return zv::Val();
			if (capped && UNEXPECTED(!forgetResolvedTypes(functionScope.raw()))) return zv::Val();
			zv::Val type = walkTemplateTypesRestore(pt_closure_type_resolver_build_closure_type_for_arrow_function(closureTypeResolver, scope, expr, functionScope.raw(), throwPoints.raw(), allImpurePoints.raw(), Z_REFVAL_P(invalidateExpressions.raw()), false, readableStorage, passedToType, nativePassedToType, byRefUseTypes), templateSuffix.get());
			if (UNEXPECTED(type.isUndef())) return type;
			pt_cp_capped_closure_type_walks = cappedBefore;
			return type;
		}

		zval *resultThrowPoints = pt_internal_statement_result_throw_points(walkResult.raw(), throwPointsHold);
		if (UNEXPECTED(resultThrowPoints == NULL)) return zv::Val();
		zv::Val throwPoints = zv::Val::copyOf(zv::Ref(resultThrowPoints));
		zval *resultImpurePoints = pt_internal_statement_result_impure_points(walkResult.raw(), impurePointsHold);
		if (UNEXPECTED(resultImpurePoints == NULL)) return zv::Val();
		zv::Val allImpurePoints = mergeLists(Z_REFVAL_P(impurePoints.raw()), resultImpurePoints);
		if (UNEXPECTED(allImpurePoints.isUndef())) return zv::Val();
		if (capped && UNEXPECTED(!forgetGatheredResolvedTypes(Z_REFVAL_P(returnStatements.raw())) || !forgetGatheredResolvedTypes(Z_REFVAL_P(yieldStatements.raw())))) return zv::Val();
		zv::Val type = walkTemplateTypesRestore(pt_closure_type_resolver_build_closure_type_for_closure(closureTypeResolver, scope, expr, Z_REFVAL_P(returnStatements.raw()), Z_REFVAL_P(yieldStatements.raw()), Z_REFVAL_P(executionEnds.raw()), throwPoints.raw(), allImpurePoints.raw(), Z_REFVAL_P(invalidateExpressions.raw()), false, readableStorage, passedToType, nativePassedToType, byRefUseTypes), templateSuffix.get());
		if (UNEXPECTED(type.isUndef())) return type;
		pt_cp_capped_closure_type_walks = cappedBefore;
		return type;
	}

	/* Mirrors processClosureNode() over processClosureNodeInternal()
	 * ($passedToType / $nativePassedToType NULL for null) */
	zv::Val processClosureNode(zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *passedToType, zval *nativePassedToType) const
	{
		ClosureWalk w;
		w.nodeScopeResolver = nodeScopeResolver;
		w.stmt = stmt;
		w.expr = expr;
		w.storage = storage;
		w.nodeCallback = nodeCallback;
		w.context = context;
		w.scope = zv::Val::copyOf(zv::Ref(scope));
		if (UNEXPECTED(!enterClosure(w, passedToType, nativePassedToType))) return zv::Val();
		if (zend_hash_num_elements(w.byRefUses.table()) == 0) {
			if (UNEXPECTED(!walkClosureBody(w))) return zv::Val();
		} else {
			if (UNEXPECTED(!convergeClosureBody(w))) return zv::Val();
		}
		return finishClosure(w);
	}

	/* Mirrors processByRefInvocation(): [the scope, the throw points] */
	zv::Val processByRefInvocation(zval *nodeScopeResolver, zval *expr, zval *call, zval *scope, zval *storage, zval *argumentTypes, zval *creationScope, bool untilFixpoint) const
	{
		zv::Arr byRefUses = zv::Arr::empty();
		zval *uses = ptclosure::prop(ptclosure::usesSite, expr, PT_LC("uses"));
		if (UNEXPECTED(uses == NULL)) return zv::Val();
		zv::Val usesHold = zv::Val::copyOf(zv::Ref(uses));
		if (EXPECTED(Z_TYPE_P(usesHold.raw()) == IS_ARRAY)) {
			for (zv::ArrayEntry entry : zv::ArrRef(usesHold.raw())) {
				zval *use = entry.value().deref().raw();
				zval *byRef = ptclosure::prop(ptclosure::useByRefSite, use, PT_LC("byRef"));
				if (UNEXPECTED(byRef == NULL)) return zv::Val();
				if (!zend_is_true(byRef)) continue;
				byRefUses.push(zv::Ref(use));
			}
		}
		zv::Arr callableParameters = zv::Arr::empty();
		zval *params = ptclosure::prop(ptclosure::paramsSite, expr, PT_LC("params"));
		if (UNEXPECTED(params == NULL)) return zv::Val();
		zv::Val paramsHold = zv::Val::copyOf(zv::Ref(params));
		if (EXPECTED(Z_TYPE_P(paramsHold.raw()) == IS_ARRAY)) {
			for (zv::ArrayEntry entry : zv::ArrRef(paramsHold.raw())) {
				zval *param = entry.value().deref().raw();
				zval *variadic = ptclosure::prop(ptclosure::paramVariadicSite, param, PT_LC("variadic"));
				if (UNEXPECTED(variadic == NULL)) return zv::Val();
				if (zend_is_true(variadic)) break;
				zval *var = ptclosure::prop(ptclosure::paramVarSite, param, PT_LC("var"));
				if (UNEXPECTED(var == NULL)) return zv::Val();
				int isVariable = ptclosure::instanceOf(var, PT_CLASS_VARIABLE);
				if (UNEXPECTED(isVariable < 0)) return zv::Val();
				if (!isVariable) break;
				zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
				if (UNEXPECTED(name == NULL)) return zv::Val();
				if (Z_TYPE_P(name) != IS_STRING) break;
				zval *argumentType = entry.stringKeyOrNull() == NULL ? zend_hash_index_find(Z_ARRVAL_P(argumentTypes), entry.indexKey()) : NULL;
				zv::Val mixed;
				if (argumentType == NULL || Z_TYPE_P(argumentType) == IS_NULL) {
					mixed = pt_type_new_mixed_type();
					if (UNEXPECTED(mixed.isUndef())) return zv::Val();
					argumentType = mixed.raw();
				}
				zv::Val parameter = pt_dummy_parameter_new(Z_STR_P(name), argumentType, false, NULL, false, NULL);
				if (UNEXPECTED(parameter.isUndef())) return zv::Val();
				callableParameters.push(std::move(parameter));
			}
		}
		zval null;
		ZVAL_NULL(&null);
		auto enter = [&](zval *byRefSource) -> zv::Val {
			zv::Val entered = enterWithCapturedUses(scope, expr, callableParameters.raw(), creationScope);
			if (UNEXPECTED(entered.isUndef())) return zv::Val();
			return pt_mutating_scope_process_closure_scope(Z_OBJ_P(entered.raw()), byRefSource, &null, byRefUses.raw());
		};

		zval *stmts = ptclosure::prop(ptclosure::stmtsSite, expr, PT_LC("stmts"));
		if (UNEXPECTED(stmts == NULL)) return zv::Val();
		zv::Val stmtsHold = zv::Val::copyOf(zv::Ref(stmts));
		zv::Val entryScope = enter(scope);
		if (UNEXPECTED(entryScope.isUndef())) return zv::Val();
		zv::Val frame = pt_mutating_scope_get_current_template_argument_frame(Z_OBJ_P(scope));
		if (UNEXPECTED(frame.isUndef())) return zv::Val();
		bool nativeTypesPromoted;
		if (UNEXPECTED(!pt_mutating_scope_native_types_promoted(Z_OBJ_P(scope), nativeTypesPromoted))) return zv::Val();
		// the body entered in a state it was already walked from, in the same
		// pass: a closure invoked many times mostly re-enters one of a few states
		zv::Val walk;
		{
			zv::Val storedWalks = pt_expression_result_storage_find_by_ref_invocation_walks(storage, expr);
			if (UNEXPECTED(storedWalks.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(storedWalks.raw())) {
				zval *storedWalk = entry.value().deref().raw();
				zval *walkFrame = zend_hash_index_find(Z_ARRVAL_P(storedWalk), 0);
				zval *walkUntilFixpoint = zend_hash_index_find(Z_ARRVAL_P(storedWalk), 1);
				zval *walkNativeTypesPromoted = zend_hash_index_find(Z_ARRVAL_P(storedWalk), 2);
				zval *walkEntryScope = zend_hash_index_find(Z_ARRVAL_P(storedWalk), 3);
				if (UNEXPECTED(walkFrame == NULL || walkUntilFixpoint == NULL || walkNativeTypesPromoted == NULL || walkEntryScope == NULL)) continue;
				bool sameFrame = Z_TYPE_P(walkFrame) == IS_OBJECT
					? Z_TYPE_P(frame.raw()) == IS_OBJECT && Z_OBJ_P(walkFrame) == Z_OBJ_P(frame.raw())
					: Z_TYPE_P(frame.raw()) != IS_OBJECT;
				if (!sameFrame || (Z_TYPE_P(walkUntilFixpoint) == IS_TRUE) != untilFixpoint || (Z_TYPE_P(walkNativeTypesPromoted) == IS_TRUE) != nativeTypesPromoted) continue;
				bool equals = false;
				if (UNEXPECTED(!pt_mutating_scope_equals(Z_OBJ_P(walkEntryScope), Z_OBJ_P(entryScope.raw()), equals))) return zv::Val();
				if (!equals) continue;
				walk = zv::Val::copyOf(zv::Ref(storedWalk));
				break;
			}
		}
		if (walk.isUndef()) {
			zv::Val walked = walkByRefInvocation(nodeScopeResolver, expr, scope, storage, entryScope.raw(), enter, byRefUses.raw(), stmtsHold.raw(), untilFixpoint);
			if (UNEXPECTED(walked.isUndef())) return zv::Val();
			zv::Arr stored = zv::Arr::create(6);
			stored.push(zv::Val::copyOf(zv::Ref(frame.raw())));
			stored.push(zv::Val::boolean(untilFixpoint));
			stored.push(zv::Val::boolean(nativeTypesPromoted));
			stored.push(zv::Val::copyOf(zv::Ref(entryScope.raw())));
			stored.push(zv::Val::copyOf(zv::Ref(zend_hash_index_find(Z_ARRVAL_P(walked.raw()), 0))));
			stored.push(zv::Val::copyOf(zv::Ref(zend_hash_index_find(Z_ARRVAL_P(walked.raw()), 1))));
			walk = zv::Val(std::move(stored));
			if (UNEXPECTED(!pt_expression_result_storage_store_by_ref_invocation_walk(storage, expr, walk.raw()))) return zv::Val();
		}
		zval *exitScope = zend_hash_index_find(Z_ARRVAL_P(walk.raw()), 4);
		zval *bodyThrowPoints = zend_hash_index_find(Z_ARRVAL_P(walk.raw()), 5);
		if (UNEXPECTED(exitScope == NULL || bodyThrowPoints == NULL)) return zv::Val();

		zv::Arr throwPoints = zv::Arr::empty();
		for (zv::ArrayEntry entry : zv::ArrRef(bodyThrowPoints)) {
			zval *throwPoint = entry.value().deref().raw();
			zv::Val throwPointScopeHold;
			zval *throwPointScope = pt_internal_throw_point_scope(throwPoint, throwPointScopeHold);
			if (UNEXPECTED(throwPointScope == NULL)) return zv::Val();
			zv::Val throwScope = assignByRefUses(scope, throwPointScope, byRefUses.raw());
			if (UNEXPECTED(throwScope.isUndef())) return zv::Val();
			bool isExplicit;
			if (UNEXPECTED(!pt_internal_throw_point_is_explicit(throwPoint, isExplicit))) return zv::Val();
			zv::Val created;
			if (isExplicit) {
				zv::Val typeHold;
				zval *type = pt_internal_throw_point_type(throwPoint, typeHold);
				if (UNEXPECTED(type == NULL)) return zv::Val();
				bool canContainAnyThrowable;
				if (UNEXPECTED(!pt_internal_throw_point_can_contain_any_throwable(throwPoint, canContainAnyThrowable))) return zv::Val();
				created = pt_internal_throw_point_create_explicit(throwScope.raw(), type, call, canContainAnyThrowable);
			} else {
				created = pt_internal_throw_point_create_implicit(throwScope.raw(), call);
			}
			if (UNEXPECTED(created.isUndef())) return zv::Val();
			throwPoints.push(std::move(created));
		}

		zv::Val resultScope = assignByRefUses(scope, exitScope, byRefUses.raw());
		if (UNEXPECTED(resultScope.isUndef())) return zv::Val();
		zv::Arr pair = zv::Arr::create(2);
		pair.push(std::move(resultScope));
		pair.push(std::move(throwPoints));
		return zv::Val(std::move(pair));
	}

	/* Mirrors walkByRefInvocation(): [the body's exit scope, its throw points] */
	template<typename Enter>
	zv::Val walkByRefInvocation(zval *nodeScopeResolver, zval *expr, zval *scope, zval *storage, zval *firstEntryScope, Enter &enter, zval *byRefUses, zval *stmts, bool untilFixpoint) const
	{
		zv::Val entryScope = zv::Val::copyOf(zv::Ref(firstEntryScope));
		zv::Val exitScope;
		zv::Arr throwPoints = zv::Arr::empty();
		zv::Val byRefUseNames = getByRefUseNames(byRefUses);
		if (UNEXPECTED(byRefUseNames.isUndef())) return zv::Val();
		zend_long count = 0;
		do {
			zv::Val passStorage = pt_expression_result_storage_duplicate(storage);
			if (UNEXPECTED(passStorage.isUndef())) return zv::Val();
			zv::Val noop = pt_type_new(PT_CLASS_NOOP_NODE_CALLBACK, 0, NULL);
			if (UNEXPECTED(noop.isUndef())) return zv::Val();
			zv::Val context = pt_statement_context_create_top_level(false);
			if (UNEXPECTED(context.isUndef())) return zv::Val();
			zv::Val result = pt_node_scope_resolver_process_stmt_nodes_internal(nodeScopeResolver, expr, stmts, entryScope.raw(), passStorage.raw(), noop.raw(), context.raw());
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			zv::Val passExitScope;
			{
				zv::Val scopeHold, exitPointsHold;
				zval *resultScope = pt_internal_statement_result_scope(result.raw(), scopeHold);
				if (UNEXPECTED(resultScope == NULL)) return zv::Val();
				passExitScope = zv::Val::copyOf(zv::Ref(resultScope));
				zval *exitPoints = pt_internal_statement_result_exit_points(result.raw(), exitPointsHold);
				if (UNEXPECTED(exitPoints == NULL)) return zv::Val();
				zv::Val exitPointsIterated = zv::Val::copyOf(zv::Ref(exitPoints));
				for (zv::ArrayEntry entry : zv::ArrRef(exitPointsIterated.raw())) {
					zv::Val exitPointScopeHold;
					zval *exitPointScope = pt_internal_statement_exit_point_scope(entry.value().deref().raw(), exitPointScopeHold);
					if (UNEXPECTED(exitPointScope == NULL)) return zv::Val();
					zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(passExitScope.raw()), exitPointScope);
					if (UNEXPECTED(merged.isUndef())) return zv::Val();
					passExitScope = std::move(merged);
				}
			}
			if (exitScope.isUndef()) {
				exitScope = zv::Val::copyOf(zv::Ref(passExitScope.raw()));
			} else {
				zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(exitScope.raw()), passExitScope.raw());
				if (UNEXPECTED(merged.isUndef())) return zv::Val();
				exitScope = std::move(merged);
			}
			{
				zv::Val throwPointsHold;
				zval *resultThrowPoints = pt_internal_statement_result_throw_points(result.raw(), throwPointsHold);
				if (UNEXPECTED(resultThrowPoints == NULL)) return zv::Val();
				zv::Val throwPointsIterated = zv::Val::copyOf(zv::Ref(resultThrowPoints));
				for (zv::ArrayEntry entry : zv::ArrRef(throwPointsIterated.raw())) {
					throwPoints.push(entry.value().deref());
				}
			}
			if (!untilFixpoint) break;

			// the next run starts from any state a run may have left
			zv::Val entryAssigned = assignByRefUses(scope, entryScope.raw(), byRefUses);
			if (UNEXPECTED(entryAssigned.isUndef())) return zv::Val();
			zv::Val exitAssigned = assignByRefUses(scope, passExitScope.raw(), byRefUses);
			if (UNEXPECTED(exitAssigned.isUndef())) return zv::Val();
			zv::Val joined = pt_mutating_scope_merge_with(Z_OBJ_P(entryAssigned.raw()), exitAssigned.raw());
			if (UNEXPECTED(joined.isUndef())) return zv::Val();
			zv::Val nextEntryScope = enter(joined.raw());
			if (UNEXPECTED(nextEntryScope.isUndef())) return zv::Val();
			bool equals = false;
			if (UNEXPECTED(!pt_mutating_scope_equals(Z_OBJ_P(nextEntryScope.raw()), Z_OBJ_P(entryScope.raw()), equals))) return zv::Val();
			if (equals) break;
			if (count >= PT_CP_GENERALIZE_AFTER_ITERATION_LIMIT) {
				zv::Val generalized = pt_mutating_scope_generalize_with_names(Z_OBJ_P(entryScope.raw()), Z_OBJ_P(nextEntryScope.raw()), byRefUseNames.raw(), Z_OBJ_P(firstEntryScope));
				if (UNEXPECTED(generalized.isUndef())) return zv::Val();
				nextEntryScope = std::move(generalized);
			}
			entryScope = std::move(nextEntryScope);
			count++;
		} while (count < PT_CP_LOOP_SCOPE_ITERATIONS_LIMIT);

		if (untilFixpoint) {
			// zero or more runs: the state before them joins the ones after
			zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(exitScope.raw()), entryScope.raw());
			if (UNEXPECTED(merged.isUndef())) return zv::Val();
			exitScope = std::move(merged);
			if (count >= PT_CP_LOOP_SCOPE_ITERATIONS_LIMIT) {
				// the limit is only a safety net - by-ref variables still
				// changing after it did not converge, so they keep no type
				zv::Val forgotten = pt_mutating_scope_forget_loop_written_variables(Z_OBJ_P(exitScope.raw()), byRefUseNames.raw());
				if (UNEXPECTED(forgotten.isUndef())) return zv::Val();
				exitScope = std::move(forgotten);
			}
		}

		zv::Arr pair = zv::Arr::create(2);
		pair.push(std::move(exitScope));
		pair.push(std::move(throwPoints));
		return zv::Val(std::move(pair));
	}

	/* Mirrors processDeferredByRefClosureBody(): what the body depends on;
	 * UNDEF = pending exception */
	zv::Val processDeferredByRefClosureBody(zval *nodeScopeResolver, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *byRefEntryTypes) const
	{
		ClosureWalk w;
		w.nodeScopeResolver = nodeScopeResolver;
		w.stmt = NULL;
		w.expr = expr;
		w.storage = storage;
		w.nodeCallback = nodeCallback;
		w.context = NULL;
		w.scope = zv::Val::copyOf(zv::Ref(scope));
		zval *closureCallArgs = ptclosure::attribute(expr, pt_cp_closure_call_args);
		zv::Val closureCallArgsHold = closureCallArgs != NULL ? zv::Val::copyOf(zv::Ref(closureCallArgs)) : zv::Val::null();
		if (UNEXPECTED(!pt_closure_parameter_resolver_resolve(slot(slots::closureParameterResolver), scope, expr, storage, closureCallArgsHold.raw(), NULL, NULL, w.callableParameters, w.nativeCallableParameters))) return zv::Val();
		if (UNEXPECTED(!pt_contextual_closure_parameter_resolver_resolve_expected_return_types(slot(slots::contextualClosureParameterResolver), scope, expr, NULL, NULL, w.expectedReturnType, w.nativeExpectedReturnType))) return zv::Val();

		zv::Val byRefSource = zv::Val::copyOf(zv::Ref(scope));
		zval *uses = ptclosure::prop(ptclosure::usesSite, expr, PT_LC("uses"));
		if (UNEXPECTED(uses == NULL)) return zv::Val();
		zv::Val usesHold = zv::Val::copyOf(zv::Ref(uses));
		if (EXPECTED(Z_TYPE_P(usesHold.raw()) == IS_ARRAY)) {
			for (zv::ArrayEntry entry : zv::ArrRef(usesHold.raw())) {
				zval *use = entry.value().deref().raw();
				zval *byRef = ptclosure::prop(ptclosure::useByRefSite, use, PT_LC("byRef"));
				if (UNEXPECTED(byRef == NULL)) return zv::Val();
				if (!zend_is_true(byRef)) continue;
				zval *var = ptclosure::prop(ptclosure::useVarSite, use, PT_LC("var"));
				if (UNEXPECTED(var == NULL)) return zv::Val();
				zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
				if (UNEXPECTED(name == NULL)) return zv::Val();
				if (Z_TYPE_P(name) != IS_STRING) continue;
				w.byRefUses.push(zv::Ref(use));
				zval *type = zend_symtable_find(Z_ARRVAL_P(byRefEntryTypes), Z_STR_P(name));
				if (type == NULL || Z_TYPE_P(type) == IS_NULL) continue;
				zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(byRefSource.raw()), Z_STR_P(name), type, type, pt_trinary_singleton(PT_TRI_YES));
				if (UNEXPECTED(assigned.isUndef())) return zv::Val();
				byRefSource = std::move(assigned);
			}
		}
		zv::Val closureScope = enterWhereInvoked(pt_mutating_scope_enter_anonymous_function(Z_OBJ_P(scope), expr, w.callableParameters.raw(), w.nativeCallableParameters.raw()), expr);
		if (UNEXPECTED(closureScope.isUndef())) return zv::Val();
		zval null;
		ZVAL_NULL(&null);
		closureScope = pt_mutating_scope_process_closure_scope(Z_OBJ_P(closureScope.raw()), byRefSource.raw(), &null, w.byRefUses.raw());
		if (UNEXPECTED(closureScope.isUndef())) return zv::Val();
		zv::Val closureType = pt_mutating_scope_get_anonymous_function_reflection(Z_OBJ_P(closureScope.raw()));
		if (UNEXPECTED(closureType.isUndef())) return zv::Val();
		if (UNEXPECTED(!closureType.ref().isObject() || !instanceof_function(Z_OBJCE_P(closureType.raw()), pt_ce_closure_type))) {
			pt_throw_should_not_happen();
			return zv::Val();
		}
		zv::Args inClosureArgv{closureType.raw(), expr};
		zv::Val inClosureNode = pt_type_new(PT_CLASS_IN_CLOSURE_NODE, 2, inClosureArgv);
		if (UNEXPECTED(inClosureNode.isUndef())) return zv::Val();
		if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(nodeScopeResolver, nodeCallback, inClosureNode.raw(), closureScope.raw(), storage))) return zv::Val();
		createGatherer(w, std::move(closureScope));

		zval *stmts = ptclosure::prop(ptclosure::stmtsSite, expr, PT_LC("stmts"));
		if (UNEXPECTED(stmts == NULL)) return zv::Val();
		zv::Val stmtsHold = zv::Val::copyOf(zv::Ref(stmts));
		if (UNEXPECTED(!pt_node_scope_resolver_push_node_gatherer(nodeScopeResolver, w.gatherer.raw()))) return zv::Val();
		{
			zv::Val topLevelContext = pt_statement_context_create_top_level(true);
			zv::Val statementContext = topLevelContext.isUndef() ? zv::Val() : w.withExpectedReturnType(topLevelContext.raw());
			if (EXPECTED(!statementContext.isUndef())) {
				w.statementResult = pt_node_scope_resolver_process_stmt_nodes_internal(nodeScopeResolver, expr, stmtsHold.raw(), w.closureScope(), storage, nodeCallback, statementContext.raw());
			}
		}
		pt_finally([&]() { (void) pt_node_scope_resolver_pop_node_gatherer(nodeScopeResolver); });
		if (UNEXPECTED(w.statementResult.isUndef() || EG(exception) != NULL)) return zv::Val();
		if (UNEXPECTED(finishClosure(w, true).isUndef())) return zv::Val();

		zv::Val dependenciesHold;
		zval *dependencies = pt_internal_statement_result_dependencies(w.statementResult.raw(), dependenciesHold);
		if (UNEXPECTED(dependencies == NULL)) return zv::Val();
		return zv::Val::copyOf(zv::Ref(dependencies));
	}

	/* Mirrors processImmediatelyCalledCallable() */
	zv::Val processImmediatelyCalledCallable(zval *scopeArg, zval *invalidatedExpressions, zval *usesArg) const
	{
		bool inClass = false;
		if (UNEXPECTED(!pt_mutating_scope_is_in_class(Z_OBJ_P(scopeArg), inClass))) return zv::Val();
		zv::Arr uses = zv::Arr::copyOfTable(Z_ARRVAL_P(usesArg));
		if (inClass) {
			uses.push(zv::Val::string(pt_cp_this));
		}

		zv::Val scope = zv::Val::copyOf(zv::Ref(scopeArg));
		if (zend_hash_num_elements(Z_ARRVAL_P(invalidatedExpressions)) == 0) return scope;
		UsedVariableFindCtx ctx{};
		ctx.target_ce = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(ctx.target_ce == NULL)) return zv::Val();
		ctx.uses = uses.table();
		zv::Val invalidatedHold = zv::Val::copyOf(zv::Ref(invalidatedExpressions));
		for (zv::ArrayEntry entry : zv::ArrRef(invalidatedHold.raw())) {
			zval *invalidateExpression = entry.value().deref().raw();
			zv::Val expr = invalidateExprNodeExpr(invalidateExpression);
			if (UNEXPECTED(expr.isUndef())) return zv::Val();
			if (UNEXPECTED(!expr.ref().isObject())) continue;
			zend_object *found = pt_find_first_recursive(Z_OBJ_P(expr.raw()), usedVariableMatcher, static_cast<pt_find_ctx *>(&ctx));
			if (UNEXPECTED(ctx.failed || EG(exception))) return zv::Val();
			if (found == NULL) continue;

			zv::Val requireExpr = invalidateExprNodeExpr(invalidateExpression);
			if (UNEXPECTED(requireExpr.isUndef())) return zv::Val();
			bool requireMoreCharacters = requireExpr.ref().isObject() && instanceof_function(Z_OBJCE_P(requireExpr.raw()), ctx.target_ce);
			zv::Val invalidatedExpr = invalidateExprNodeExpr(invalidateExpression);
			if (UNEXPECTED(invalidatedExpr.isUndef())) return zv::Val();
			zv::Val invalidated = pt_mutating_scope_invalidate_expression(Z_OBJ_P(scope.raw()), invalidatedExpr.raw(), requireMoreCharacters);
			if (UNEXPECTED(invalidated.isUndef())) return zv::Val();
			scope = std::move(invalidated);
		}
		return scope;
	}

	/* Mirrors processArrowFunctionNode() ($passedToType / $nativePassedToType /
	 * $context NULL for null) */
	zv::Val processArrowFunctionNode(zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scopeArg, zval *storage, zval *nodeCallback, zval *passedToType, zval *nativePassedToType, zval *contextArg) const
	{
		zv::Val contextHold;
		zval *context = contextArg;
		if (context == NULL) {
			contextHold = pt_expression_context_create_top_level();
			if (UNEXPECTED(contextHold.isUndef())) return zv::Val();
			context = contextHold.raw();
		}
		zv::Val parametersDependencies = processAttributeGroupsAndParams(nodeScopeResolver, stmt, expr, scopeArg, storage, nodeCallback);
		if (UNEXPECTED(parametersDependencies.isUndef())) return zv::Val();
		zv::Val scopeHold = zv::Val::copyOf(zv::Ref(scopeArg));
		bool observing;
		if (UNEXPECTED(!pt_closure_signature_inference_is_observing(slot(slots::closureSignatureInference), scopeArg, observing))) return zv::Val();
		if (observing) {
			zv::Val outerVariables = pt_closure_signature_inference_get_arrow_function_outer_variables(expr);
			if (UNEXPECTED(outerVariables.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(outerVariables.raw())) {
				zval *name = entry.value().deref().raw();
				if (UNEXPECTED(Z_TYPE_P(name) != IS_STRING)) continue;
				if (UNEXPECTED(!addCaptureEscapesOf(scopeHold, Z_STR_P(name), false))) return zv::Val();
			}
			scopeArg = scopeHold.raw();
		}
		zval *returnType = ptclosure::prop(ptclosure::returnTypeSite, expr, PT_LC("returnType"));
		if (UNEXPECTED(returnType == NULL)) return zv::Val();
		if (Z_TYPE_P(returnType) != IS_NULL) {
			zv::Val returnTypeHold = zv::Val::copyOf(zv::Ref(returnType));
			if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(nodeScopeResolver, nodeCallback, returnTypeHold.raw(), scopeArg, storage))) return zv::Val();
		}

		zval *callArgs = ptclosure::attribute(expr, pt_cp_arrow_function_call_args);
		zv::Val callArgsHold = callArgs != NULL ? zv::Val::copyOf(zv::Ref(callArgs)) : zv::Val::null();
		zv::Val callableParameters, nativeCallableParameters;
		if (UNEXPECTED(!pt_closure_parameter_resolver_resolve(slot(slots::closureParameterResolver), scopeArg, expr, storage, callArgsHold.raw(), passedToType, nativePassedToType, callableParameters, nativeCallableParameters))) return zv::Val();
		zv::Val expectedReturnType, nativeExpectedReturnType;
		if (UNEXPECTED(!pt_contextual_closure_parameter_resolver_resolve_expected_return_types(slot(slots::contextualClosureParameterResolver), scopeArg, expr, passedToType, nativePassedToType, expectedReturnType, nativeExpectedReturnType))) return zv::Val();
		zv::Val boundScope = enterBoundThis(scopeArg, expr);
		if (UNEXPECTED(boundScope.isUndef())) return zv::Val();
		zv::Val arrowFunctionScope = enterWhereInvoked(pt_mutating_scope_enter_arrow_function(Z_OBJ_P(boundScope.raw()), expr, callableParameters.raw(), nativeCallableParameters.raw()), expr);
		if (UNEXPECTED(arrowFunctionScope.isUndef())) return zv::Val();
		if (UNEXPECTED(!arrowFunctionScope.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getAnonymousFunctionReflection() on %s", zend_zval_value_name(arrowFunctionScope.raw()));
			return zv::Val();
		}
		{
			zv::Val reflection = pt_mutating_scope_get_anonymous_function_reflection(Z_OBJ_P(arrowFunctionScope.raw()));
			if (UNEXPECTED(reflection.isUndef())) return zv::Val();
			if (UNEXPECTED(reflection.isNull())) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
		}

		// Gather the property-assign impure points and invalidate expressions the
		// arrow function type needs (mirroring ClosureTypeResolver::getClosureType()),
		// on top of the regular rule node callback, so the single body walk here
		// feeds ClosureTypeResolver::buildClosureTypeForArrowFunction().
		zv::Val arrowFunctionImpurePoints = newListReference();
		zv::Val invalidateExpressions = newListReference();
		zval isGeneratorValue;
		ZVAL_FALSE(&isGeneratorValue);
		zval isGeneratorReference;
		ZVAL_NEW_REF(&isGeneratorReference, &isGeneratorValue);
		zv::Val isGenerator = zv::Val::adopt(isGeneratorReference);
		zval captures[4];
		ZVAL_COPY_VALUE(&captures[0], arrowFunctionScope.raw());
		ZVAL_COPY_VALUE(&captures[1], arrowFunctionImpurePoints.raw());
		ZVAL_COPY_VALUE(&captures[2], invalidateExpressions.raw());
		ZVAL_COPY_VALUE(&captures[3], isGenerator.raw());
		zv::Val gatherer = pt_native_closure_new(&arrowFunctionGathererBody, 4, captures, 0b1110);

		if (UNEXPECTED(!pt_node_scope_resolver_push_node_gatherer(nodeScopeResolver, gatherer.raw()))) return zv::Val();
		zv::Val exprResult;
		{
			zval *body = ptclosure::prop(ptclosure::arrowExprSite, expr, PT_LC("expr"));
			bool resolveTemplateArguments = false;
			if (EXPECTED(body != NULL) && EXPECTED(pt_expression_context_should_resolve_template_arguments(context, resolveTemplateArguments))) {
				zv::Val bodyHold = zv::Val::copyOf(zv::Ref(body));
				zv::Val topLevelContext = pt_expression_context_create_top_level(resolveTemplateArguments);
				zv::Val bodyContext = topLevelContext.isUndef() ? zv::Val() : pt_expression_context_enter_passed_to_type(
					topLevelContext.raw(),
					expectedReturnType.ref().isObject() ? expectedReturnType.raw() : NULL,
					nativeExpectedReturnType.ref().isObject() ? nativeExpectedReturnType.raw() : NULL);
				if (EXPECTED(!bodyContext.isUndef())) {
					exprResult = pt_node_scope_resolver_process_expr_node(nodeScopeResolver, stmt, bodyHold.raw(), arrowFunctionScope.raw(), storage, nodeCallback, bodyContext.raw());
				}
			}
		}
		pt_finally([&]() { (void) pt_node_scope_resolver_pop_node_gatherer(nodeScopeResolver); });
		if (UNEXPECTED(exprResult.isUndef() || EG(exception) != NULL)) return zv::Val();

		zv::Val scope;
		{
			zv::Val resultScopeHold;
			zval *resultScope = pt_expression_result_scope(exprResult.raw(), resultScopeHold);
			if (UNEXPECTED(resultScope == NULL)) return zv::Val();
			zv::Val constraints = pt_mutating_scope_get_template_argument_constraints(Z_OBJ_P(resultScope));
			if (UNEXPECTED(constraints.isUndef())) return zv::Val();
			scope = pt_mutating_scope_add_template_argument_constraints(Z_OBJ_P(scopeArg), constraints.raw());
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			zv::Val sendConstraints = pt_node_scope_resolver_collect_return_send(nodeScopeResolver, arrowFunctionScope.raw(), exprResult.raw());
			if (UNEXPECTED(sendConstraints.isUndef())) return zv::Val();
			scope = pt_mutating_scope_add_template_argument_constraints(Z_OBJ_P(scope.raw()), sendConstraints.raw());
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
		}

		zv::Val throwPointsHold, impurePointsHold;
		zval *throwPoints = pt_expression_result_throw_points(exprResult.raw(), throwPointsHold);
		if (UNEXPECTED(throwPoints == NULL)) return zv::Val();
		zv::Val closureTypeThrowPoints = throwPointsToPublic(throwPoints);
		if (UNEXPECTED(closureTypeThrowPoints.isUndef())) return zv::Val();
		zval *impurePoints = pt_expression_result_impure_points(exprResult.raw(), impurePointsHold);
		if (UNEXPECTED(impurePoints == NULL)) return zv::Val();
		zv::Val closureTypeImpurePoints = mergeLists(Z_REFVAL_P(arrowFunctionImpurePoints.raw()), impurePoints);
		if (UNEXPECTED(closureTypeImpurePoints.isUndef())) return zv::Val();

		// The arrow scope was entered with a shallow reflection (parameters +
		// declared return, no body walk). Now that the single body walk above has
		// run, build the refined arrow function type from the body expression's
		// stored type (no second walk) and fire InArrowFunctionNode with it.
		zv::Val invalidateHold = zv::Val::copyOf(zv::Ref(Z_REFVAL_P(invalidateExpressions.raw())));
		zv::Val refinedArrowFunctionType = pt_closure_type_resolver_build_closure_type_for_arrow_function(slot(slots::closureTypeResolver), scope.raw(), expr, arrowFunctionScope.raw(), closureTypeThrowPoints.raw(), closureTypeImpurePoints.raw(), invalidateHold.raw(), false, storage);
		if (UNEXPECTED(refinedArrowFunctionType.isUndef())) return zv::Val();
		zv::Val refinedArrowFunctionScope = pt_mutating_scope_with_anonymous_function_reflection(Z_OBJ_P(arrowFunctionScope.raw()), refinedArrowFunctionType.raw());
		if (UNEXPECTED(refinedArrowFunctionScope.isUndef())) return zv::Val();
		zv::Args nodeArgv{refinedArrowFunctionType.raw(), expr, Z_REFVAL_P(isGenerator.raw())};
		zv::Val inArrowFunctionNode = pt_type_new(PT_CLASS_IN_ARROW_FUNCTION_NODE, 3, nodeArgv);
		if (UNEXPECTED(inArrowFunctionNode.isUndef())) return zv::Val();
		if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(nodeScopeResolver, nodeCallback, inArrowFunctionNode.raw(), refinedArrowFunctionScope.raw(), storage))) return zv::Val();

		bool isAlwaysTerminating = false;
		if (UNEXPECTED(!pt_expression_result_is_always_terminating(exprResult.raw(), isAlwaysTerminating))) return zv::Val();
		zv::Val variableFlow = pt_arrow_function_handler_get_variable_flow(expr, exprResult.raw());
		if (UNEXPECTED(variableFlow.isUndef())) return zv::Val();
		zv::Val resultThrowPointsHold, resultImpurePointsHold;
		zval *resultThrowPoints = pt_expression_result_throw_points(exprResult.raw(), resultThrowPointsHold);
		if (UNEXPECTED(resultThrowPoints == NULL)) return zv::Val();
		zval *resultImpurePoints = pt_expression_result_impure_points(exprResult.raw(), resultImpurePointsHold);
		if (UNEXPECTED(resultImpurePoints == NULL)) return zv::Val();
		zv::Val typeCallback = pt_native_closure(&mixedTypeCallbackBody);
		zv::Val specifyTypesCallback = pt_specified_types_empty_specify_callback();
		if (UNEXPECTED(specifyTypesCallback.isUndef())) return zv::Val();
		zv::Val exprDependenciesHold;
		zval *exprDependencies = pt_expression_result_dependencies(exprResult.raw(), exprDependenciesHold);
		if (UNEXPECTED(exprDependencies == NULL)) return zv::Val();
		zv::Val dependencies = pt_dependencies_merge({parametersDependencies.raw(), exprDependencies});
		if (UNEXPECTED(dependencies.isUndef())) return zv::Val();
		pt_expression_result_args args(scope.raw(), scope.raw(), expr, false, isAlwaysTerminating, resultThrowPoints, resultImpurePoints, typeCallback.raw(), specifyTypesCallback.raw());
		args.withVariableFlow(variableFlow.raw()).withDependencies(dependencies.raw());
		zv::Val expressionResult = pt_expression_result_create(slot(slots::expressionResultFactory), args);
		if (UNEXPECTED(expressionResult.isUndef())) return zv::Val();

		return pt_process_arrow_function_result_new(expressionResult.raw(), arrowFunctionScope.raw(), closureTypeThrowPoints.raw(), closureTypeImpurePoints.raw(), invalidateHold.raw());
	}

private:
	zend_object *self;

	/* Mirrors the private enterWithCapturedUses(): the closure entered from
	 * $scope with its by-value uses as they were at its creation */
	static zv::Val enterWithCapturedUses(zval *scope, zval *expr, zval *callableParameters, zval *creationScope)
	{
		zv::Val closureScope = pt_mutating_scope_enter_anonymous_function(Z_OBJ_P(scope), expr, callableParameters, callableParameters);
		if (UNEXPECTED(closureScope.isUndef())) return zv::Val();
		zval *uses = ptclosure::prop(ptclosure::usesSite, expr, PT_LC("uses"));
		if (UNEXPECTED(uses == NULL)) return zv::Val();
		zv::Val usesHold = zv::Val::copyOf(zv::Ref(uses));
		if (UNEXPECTED(Z_TYPE_P(usesHold.raw()) != IS_ARRAY)) return closureScope;
		for (zv::ArrayEntry entry : zv::ArrRef(usesHold.raw())) {
			zval *use = entry.value().deref().raw();
			zval *byRef = ptclosure::prop(ptclosure::useByRefSite, use, PT_LC("byRef"));
			if (UNEXPECTED(byRef == NULL)) return zv::Val();
			if (zend_is_true(byRef)) continue;
			zval *var = ptclosure::prop(ptclosure::useVarSite, use, PT_LC("var"));
			if (UNEXPECTED(var == NULL)) return zv::Val();
			zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
			if (UNEXPECTED(name == NULL)) return zv::Val();
			if (Z_TYPE_P(name) != IS_STRING) continue;
			zv::Val type = variableTypeOrNull(creationScope, Z_STR_P(name));
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(closureScope.raw()), Z_STR_P(name), type.raw(), type.raw(), pt_trinary_singleton(PT_TRI_YES));
			if (UNEXPECTED(assigned.isUndef())) return zv::Val();
			closureScope = std::move(assigned);
		}
		return closureScope;
	}

	/* Mirrors the private getByRefUseNames(): array<string, true> of the
	 * by-ref uses' names; UNDEF = pending exception */
	static zv::Val getByRefUseNames(zval *byRefUses)
	{
		zv::Arr names = zv::Arr::empty();
		for (zv::ArrayEntry entry : zv::ArrRef(byRefUses)) {
			zval *var = ptclosure::prop(ptclosure::useVarSite, entry.value().deref().raw(), PT_LC("var"));
			if (UNEXPECTED(var == NULL)) return zv::Val();
			zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
			if (UNEXPECTED(name == NULL)) return zv::Val();
			if (Z_TYPE_P(name) != IS_STRING) continue;
			names.set(Z_STR_P(name), zv::Val::boolean(true));
		}
		return zv::Val(std::move(names));
	}

	/* Mirrors the private assignByRefUses(): $scope with the by-ref variables
	 * as $source has them (null where it does not define them) */
	static zv::Val assignByRefUses(zval *scope, zval *source, zval *byRefUses)
	{
		zv::Val result = zv::Val::copyOf(zv::Ref(scope));
		for (zv::ArrayEntry entry : zv::ArrRef(byRefUses)) {
			zval *var = ptclosure::prop(ptclosure::useVarSite, entry.value().deref().raw(), PT_LC("var"));
			if (UNEXPECTED(var == NULL)) return zv::Val();
			zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
			if (UNEXPECTED(name == NULL)) return zv::Val();
			if (Z_TYPE_P(name) != IS_STRING) continue;
			zv::Val type = variableTypeOrNull(source, Z_STR_P(name));
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(result.raw()), Z_STR_P(name), type.raw(), type.raw(), pt_trinary_singleton(PT_TRI_YES));
			if (UNEXPECTED(assigned.isUndef())) return zv::Val();
			result = std::move(assigned);
		}
		return result;
	}

	/* $scope->hasVariableType($name)->yes() ? $scope->getVariableType($name)
	 * : new NullType() */
	static zv::Val variableTypeOrNull(zval *scope, zend_string *name)
	{
		zv::Val has = pt_mutating_scope_has_variable_type(Z_OBJ_P(scope), name);
		if (UNEXPECTED(has.isUndef())) return zv::Val();
		if (pt_type_trinary_value(has.raw()) == PT_TRI_YES) return pt_mutating_scope_get_variable_type(Z_OBJ_P(scope), name);
		zval nullType;
		if (UNEXPECTED(!pt_null_type_new(&nullType))) return zv::Val();
		return zv::Val::adopt(nullType);
	}

	zval *slot(uint32_t index) const { return OBJ_PROP_NUM(self, index); }

	void writeSlot(uint32_t index, zval *value)
	{
		zv::ObjRef(self).propAtWrite(index, zv::Val::copyOf(zv::Ref(value)));
		Z_PROP_FLAG_P(OBJ_PROP_NUM(self, index)) = 0;
	}

	/* Mirrors processAttributeGroupsAndParams(): Dependencies::merge(
	 * $this->getAttributesHandler()->processAttributeGroups(..., $expr->attrGroups, ...),
	 * $this->getParametersProcessor()->processParams(..., $expr->params, ...));
	 * UNDEF = pending exception */
	zv::Val processAttributeGroupsAndParams(zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback) const
	{
		zv::Val attributesHandler = getAttributesHandler(slot(slots::container));
		if (UNEXPECTED(attributesHandler.isUndef())) return zv::Val();
		if (UNEXPECTED(!attributesHandler.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function processAttributeGroups() on %s", zend_zval_value_name(attributesHandler.raw()));
			return zv::Val();
		}
		zval *attrGroups = ptclosure::prop(ptclosure::attrGroupsSite, expr, PT_LC("attrGroups"));
		if (UNEXPECTED(attrGroups == NULL)) return zv::Val();
		zv::Val attrGroupsHold = zv::Val::copyOf(zv::Ref(attrGroups));
		zv::Val attributesDependencies = pt_attributes_handler_process_attribute_groups(attributesHandler.raw(), nodeScopeResolver, stmt, attrGroupsHold.raw(), scope, storage, nodeCallback);
		if (UNEXPECTED(attributesDependencies.isUndef())) return zv::Val();
		zv::Val parametersDependencies = processParams(nodeScopeResolver, stmt, expr, scope, storage, nodeCallback);
		if (UNEXPECTED(parametersDependencies.isUndef())) return zv::Val();
		return pt_dependencies_merge({attributesDependencies.raw(), parametersDependencies.raw()});
	}

	/* $this->getParametersProcessor()->processParams($nodeScopeResolver, $stmt,
	 * $expr->params, $scope, $storage, $nodeCallback): what the parameters
	 * depend on; UNDEF = pending exception */
	zv::Val processParams(zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback) const
	{
		zv::Val parametersProcessor = getParametersProcessor(slot(slots::container));
		if (UNEXPECTED(parametersProcessor.isUndef())) return zv::Val();
		if (UNEXPECTED(!parametersProcessor.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function processParams() on %s", zend_zval_value_name(parametersProcessor.raw()));
			return zv::Val();
		}
		zval *params = ptclosure::prop(ptclosure::paramsSite, expr, PT_LC("params"));
		if (UNEXPECTED(params == NULL)) return zv::Val();
		zv::Val paramsHold = zv::Val::copyOf(zv::Ref(params));
		return pt_parameters_processor_process_params(parametersProcessor.raw(), nodeScopeResolver, stmt, paramsHold.raw(), scope, storage, nodeCallback);
	}

	/* the locals of processClosureNodeInternal() */
	struct ClosureWalk
	{
		zval *nodeScopeResolver;
		zval *stmt;
		zval *expr;
		zval *storage; /* $originalStorage */
		zval *nodeCallback;
		zval *context;
		zv::Val scope;
		zv::Arr byRefUses = zv::Arr::empty();
		zv::Val callableParameters;
		zv::Val nativeCallableParameters;
		zv::Val expectedReturnType;
		zv::Val nativeExpectedReturnType;
		/* the gatherer's by-reference captures (IS_REFERENCE zvals) */
		zval captures[PT_CP_CLOSURE_GATHERER_CAPTURES];
		zv::Val gatherer;
		zv::Val statementResult; /* InternalStatementResult */
		zv::Val closureResultScope; /* UNDEF = the non-by-ref path */
		/* what the parameters depend on */
		zv::Val parametersDependencies = zv::Val::null();
		/* getByRefSiteMode(): true for 'local' */
		bool byRefLocal = false;
		/* the NoopNodeCallback of a local by-ref site's body; UNDEF = $nodeCallback */
		zv::Val bodyNodeCallback;

		zval *bodyCallback() { return bodyNodeCallback.isUndef() ? nodeCallback : bodyNodeCallback.raw(); }

		/* $statementContext->withExpectedReturnType($expectedReturnType,
		 * $nativeExpectedReturnType); UNDEF = pending exception */
		zv::Val withExpectedReturnType(zval *statementContext)
		{
			return pt_statement_context_with_expected_return_type(
				statementContext,
				expectedReturnType.ref().isObject() ? expectedReturnType.raw() : NULL,
				nativeExpectedReturnType.ref().isObject() ? nativeExpectedReturnType.raw() : NULL);
		}

		ClosureWalk()
		{
			for (uint32_t i = 0; i < PT_CP_CLOSURE_GATHERER_CAPTURES; i++) {
				ZVAL_UNDEF(&captures[i]);
			}
		}

		ClosureWalk(const ClosureWalk &) = delete;
		ClosureWalk &operator=(const ClosureWalk &) = delete;

		~ClosureWalk()
		{
			for (uint32_t i = 0; i < PT_CP_CLOSURE_GATHERER_CAPTURES; i++) {
				zval_ptr_dtor(&captures[i]);
			}
		}

		zval *list(uint32_t index) { return Z_REFVAL(captures[index]); }
		zval *closureScope() { return Z_REFVAL(captures[PT_CP_CLOSURE_SCOPE]); }

		/* $closureScope = $value */
		void setClosureScope(zv::Val value)
		{
			zval *target = Z_REFVAL(captures[PT_CP_CLOSURE_SCOPE]);
			zval old;
			ZVAL_COPY_VALUE(&old, target);
			zval v = value.take();
			ZVAL_COPY_VALUE(target, &v);
			zval_ptr_dtor(&old);
		}
	};

	/* everything of processClosureNodeInternal() ahead of the body walk: the
	 * parameters, the uses, the entered closure scope, InClosureNode and the
	 * gatherer; false = pending exception */
	[[nodiscard]] zend_never_inline bool enterClosure(ClosureWalk &w, zval *passedToType, zval *nativePassedToType) const
	{
		w.parametersDependencies = processAttributeGroupsAndParams(w.nodeScopeResolver, w.stmt, w.expr, w.scope.raw(), w.storage, w.nodeCallback);
		if (UNEXPECTED(w.parametersDependencies.isUndef())) return false;

		zval *closureCallArgs = ptclosure::attribute(w.expr, pt_cp_closure_call_args);
		zv::Val closureCallArgsHold = closureCallArgs != NULL ? zv::Val::copyOf(zv::Ref(closureCallArgs)) : zv::Val::null();
		zval *closureParameterResolver = slot(slots::closureParameterResolver);
		if (UNEXPECTED(!pt_closure_parameter_resolver_resolve(closureParameterResolver, w.scope.raw(), w.expr, w.storage, closureCallArgsHold.raw(), passedToType, nativePassedToType, w.callableParameters, w.nativeCallableParameters))) return false;
		if (UNEXPECTED(!pt_contextual_closure_parameter_resolver_resolve_expected_return_types(slot(slots::contextualClosureParameterResolver), w.scope.raw(), w.expr, passedToType, nativePassedToType, w.expectedReturnType, w.nativeExpectedReturnType))) return false;
		bool observing;
		if (UNEXPECTED(!pt_closure_signature_inference_is_observing(slot(slots::closureSignatureInference), w.scope.raw(), observing))) return false;
		if (observing) {
			// the closure's own body may invoke it (use (&$self)): its sites must
			// exist before the body is observed
			zv::Val shallowType = pt_closure_type_resolver_get_shallow_closure_type(slot(slots::closureTypeResolver), w.scope.raw(), w.expr, w.storage);
			if (UNEXPECTED(shallowType.isUndef())) return false;
			zv::Val sites = ptclosure::inferenceCollectSites(slot(slots::closureSignatureInference), w.scope.raw(), shallowType.raw());
			if (UNEXPECTED(sites.isUndef())) return false;
			zv::Val sited = pt_mutating_scope_add_template_argument_constraints(Z_OBJ_P(w.scope.raw()), sites.raw());
			if (UNEXPECTED(sited.isUndef())) return false;
			w.scope = std::move(sited);
		}

		zval *uses = ptclosure::prop(ptclosure::usesSite, w.expr, PT_LC("uses"));
		if (UNEXPECTED(uses == NULL)) return false;
		zv::Val usesHold = zv::Val::copyOf(zv::Ref(uses));
		zv::Val useScope = zv::Val::copyOf(zv::Ref(w.scope.raw()));
		if (EXPECTED(Z_TYPE_P(usesHold.raw()) == IS_ARRAY)) {
			for (zv::ArrayEntry entry : zv::ArrRef(usesHold.raw())) {
				zval *use = entry.value().deref().raw();
				zval *byRef = ptclosure::prop(ptclosure::useByRefSite, use, PT_LC("byRef"));
				if (UNEXPECTED(byRef == NULL)) return false;
				bool isByRef = zend_is_true(byRef);
				zval *var = ptclosure::prop(ptclosure::useVarSite, use, PT_LC("var"));
				if (UNEXPECTED(var == NULL)) return false;
				zv::Val varHold = zv::Val::copyOf(zv::Ref(var));
				if (isByRef) {
					w.byRefUses.push(zv::Ref(use));
					zv::Val entered = pt_mutating_scope_enter_expression_assign(Z_OBJ_P(useScope.raw()), Z_OBJ_P(varHold.raw()), true);
					if (UNEXPECTED(entered.isUndef())) return false;
					useScope = std::move(entered);
					if (UNEXPECTED(!assignRightSideUse(w, varHold.raw()))) return false;
				}
				zv::Val useContext = pt_expression_context_without_value_flow(w.context);
				if (UNEXPECTED(useContext.isUndef())) return false;
				zv::Val result = pt_node_scope_resolver_process_expr_node(w.nodeScopeResolver, w.stmt, varHold.raw(), useScope.raw(), w.storage, w.nodeCallback, useContext.raw());
				if (UNEXPECTED(result.isUndef())) return false;
				if (UNEXPECTED(!addCaptureEscapes(w.scope, varHold.raw()))) return false;
				if (!isByRef) continue;

				zv::Val exited = pt_mutating_scope_exit_expression_assign(Z_OBJ_P(useScope.raw()), Z_OBJ_P(varHold.raw()));
				if (UNEXPECTED(exited.isUndef())) return false;
				useScope = std::move(exited);
			}
		}

		zval *returnType = ptclosure::prop(ptclosure::returnTypeSite, w.expr, PT_LC("returnType"));
		if (UNEXPECTED(returnType == NULL)) return false;
		if (Z_TYPE_P(returnType) != IS_NULL) {
			zv::Val returnTypeHold = zv::Val::copyOf(zv::Ref(returnType));
			if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(w.nodeScopeResolver, w.nodeCallback, returnTypeHold.raw(), w.scope.raw(), w.storage))) return false;
		}

		// the second pass of a body whose observation followed the closure: every
		// invocation seen (local) - the effects apply where it runs and the body
		// is analysed once all of them are known (see
		// processDeferredByRefClosureBody()); escaped - the fixpoint starts from
		// the states it was created in and invoked from. Both enter with the
		// creation state joined with the invocations' ones
		zv::Val byRefEntrySource = zv::Val::copyOf(zv::Ref(w.scope.raw()));
		if (zend_hash_num_elements(w.byRefUses.table()) > 0) {
			zv::Val byRefMode = pt_closure_signature_inference_get_by_ref_site_mode(slot(slots::closureSignatureInference), w.scope.raw(), w.expr);
			if (UNEXPECTED(byRefMode.isUndef())) return false;
			if (!byRefMode.isNull()) {
				w.byRefLocal = byRefMode.ref().isString() && zend_string_equals_literal(Z_STR_P(byRefMode.raw()), "local");
				for (zv::ArrayEntry entry : zv::ArrRef(w.byRefUses.raw())) {
					zval *var = ptclosure::prop(ptclosure::useVarSite, entry.value().deref().raw(), PT_LC("var"));
					if (UNEXPECTED(var == NULL)) return false;
					zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
					if (UNEXPECTED(name == NULL)) return false;
					if (Z_TYPE_P(name) != IS_STRING) continue;
					zv::Val seed = pt_closure_signature_inference_get_by_ref_seed(slot(slots::closureSignatureInference), w.scope.raw(), w.expr, Z_STR_P(name));
					if (UNEXPECTED(seed.isUndef())) return false;
					if (seed.isNull()) continue;
					zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(byRefEntrySource.raw()), Z_STR_P(name), seed.raw(), seed.raw(), pt_trinary_singleton(PT_TRI_YES));
					if (UNEXPECTED(assigned.isUndef())) return false;
					byRefEntrySource = std::move(assigned);
				}
			}
		}
		if (w.byRefLocal) {
			w.bodyNodeCallback = pt_type_new(PT_CLASS_NOOP_NODE_CALLBACK, 0, NULL);
			if (UNEXPECTED(w.bodyNodeCallback.isUndef())) return false;
		}

		zv::Val boundScope = enterBoundThis(w.scope.raw(), w.expr);
		if (UNEXPECTED(boundScope.isUndef())) return false;
		zv::Val closureScope = enterWhereInvoked(pt_mutating_scope_enter_anonymous_function(Z_OBJ_P(boundScope.raw()), w.expr, w.callableParameters.raw(), w.nativeCallableParameters.raw()), w.expr);
		if (UNEXPECTED(closureScope.isUndef())) return false;
		if (UNEXPECTED(!closureScope.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function processClosureScope() on %s", zend_zval_value_name(closureScope.raw()));
			return false;
		}
		zval null;
		ZVAL_NULL(&null);
		closureScope = pt_mutating_scope_process_closure_scope(Z_OBJ_P(closureScope.raw()), byRefEntrySource.raw(), &null, w.byRefUses.raw());
		if (UNEXPECTED(closureScope.isUndef())) return false;
		if (UNEXPECTED(!closureScope.ref().isObject())) {
			zend_throw_error(NULL, "Call to a member function getAnonymousFunctionReflection() on %s", zend_zval_value_name(closureScope.raw()));
			return false;
		}
		zv::Val closureType = pt_mutating_scope_get_anonymous_function_reflection(Z_OBJ_P(closureScope.raw()));
		if (UNEXPECTED(closureType.isUndef())) return false;
		if (UNEXPECTED(!closureType.ref().isObject() || !instanceof_function(Z_OBJCE_P(closureType.raw()), pt_ce_closure_type))) {
			pt_throw_should_not_happen();
			return false;
		}

		zv::Args inClosureArgv{closureType.raw(), w.expr};
		zv::Val inClosureNode = pt_type_new(PT_CLASS_IN_CLOSURE_NODE, 2, inClosureArgv);
		if (UNEXPECTED(inClosureNode.isUndef())) return false;
		if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(w.nodeScopeResolver, w.bodyCallback(), inClosureNode.raw(), closureScope.raw(), w.storage))) return false;

		createGatherer(w, std::move(closureScope));
		return true;
	}

	/* the closure statements gatherer over the nine lists and $closureScope */
	static void createGatherer(ClosureWalk &w, zv::Val closureScope)
	{
		for (uint32_t i = 0; i < PT_CP_CLOSURE_GATHERER_CAPTURES; i++) {
			if (i == PT_CP_CLOSURE_SCOPE) {
				zval value = closureScope.take();
				ZVAL_NEW_REF(&w.captures[i], &value);
			} else {
				zv::Val list = newListReference();
				w.captures[i] = list.take();
			}
		}
		w.gatherer = pt_native_closure_new(&closureGathererBody, PT_CP_CLOSURE_GATHERER_CAPTURES, w.captures, (1u << PT_CP_CLOSURE_GATHERER_CAPTURES) - 1);
	}

	/* if (is_string($var->name) && $scope->hasVariableType($var->name)->yes()
	 * && $this->closureSignatureInference->isObserving($scope)) $scope =
	 * $scope->addTemplateArgumentConstraints(ClosureSignatureInference::
	 * collectCaptureEscapes($scope->getVariableType($var->name))); false =
	 * pending exception */
	[[nodiscard]] bool addCaptureEscapes(zv::Val &scope, zval *var) const
	{
		zval *name = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
		if (UNEXPECTED(name == NULL)) return false;
		if (Z_TYPE_P(name) != IS_STRING) return true;
		return addCaptureEscapesOf(scope, Z_STR_P(name), true);
	}

	/* the capture escapes of the variable $name when $scope defines it (and
	 * $checkObserving: while observing); false = pending exception */
	[[nodiscard]] bool addCaptureEscapesOf(zv::Val &scope, zend_string *name, bool checkObserving) const
	{
		zv::Val has = pt_mutating_scope_has_variable_type(Z_OBJ_P(scope.raw()), name);
		if (UNEXPECTED(has.isUndef())) return false;
		if (pt_type_trinary_value(has.raw()) != PT_TRI_YES) return true;
		if (checkObserving) {
			bool observing;
			if (UNEXPECTED(!pt_closure_signature_inference_is_observing(slot(slots::closureSignatureInference), scope.raw(), observing))) return false;
			if (!observing) return true;
		}
		zv::Val type = pt_mutating_scope_get_variable_type(Z_OBJ_P(scope.raw()), name);
		if (UNEXPECTED(type.isUndef())) return false;
		zv::Val escapes = pt_closure_signature_inference_collect_capture_escapes(type.raw());
		if (UNEXPECTED(escapes.isUndef())) return false;
		zv::Val added = pt_mutating_scope_add_template_argument_constraints(Z_OBJ_P(scope.raw()), escapes.raw());
		if (UNEXPECTED(added.isUndef())) return false;
		scope = std::move(added);
		return true;
	}

	/* the by-ref use of the variable the closure is assigned to: its type
	 * assigned on $scope before the body walk; false = pending exception */
	[[nodiscard]] zend_never_inline bool assignRightSideUse(ClosureWalk &w, zval *var) const
	{
		zv::Val inAssignRightSideVariableName = pt_expression_context_get_in_assign_right_side_variable_name(w.context);
		if (UNEXPECTED(inAssignRightSideVariableName.isUndef())) return false;
		zv::Val inAssignRightSideExpr = pt_expression_context_get_in_assign_right_side_expr(w.context);
		if (UNEXPECTED(inAssignRightSideExpr.isUndef())) return false;
		zval *varName = ptclosure::prop(ptclosure::variableNameSite, var, PT_LC("name"));
		if (UNEXPECTED(varName == NULL)) return false;
		if (!zend_is_identical(inAssignRightSideVariableName.raw(), varName) || inAssignRightSideExpr.isNull()) return true;
		if (UNEXPECTED(!inAssignRightSideVariableName.ref().isString())) {
			zend_type_error("PHPStan\\Analyser\\MutatingScope::hasVariableType(): Argument #1 ($variableName) must be of type string, %s given", zend_zval_value_name(inAssignRightSideVariableName.raw()));
			return false;
		}
		zend_string *name = Z_STR_P(inAssignRightSideVariableName.raw());
		// a call's type is carried by the context (see
		// ExpressionContext::enterAssignRightSideCallArgs()); a closure
		// right side resolves through the closure type resolver
		zv::Val inAssignRightSideType = pt_expression_context_get_in_assign_right_side_type(w.context);
		if (UNEXPECTED(inAssignRightSideType.isUndef())) return false;
		if (inAssignRightSideType.isNull()) {
			inAssignRightSideType = resolveAssignedClosureType(inAssignRightSideExpr.raw(), w.expr, w.scope.raw(), name);
			if (UNEXPECTED(inAssignRightSideType.isUndef())) return false;
		}
		zv::Val variableType = rightSideVariableType(w.scope.raw(), name, inAssignRightSideType.raw());
		if (UNEXPECTED(variableType.isUndef())) return false;

		zv::Val inAssignRightSideNativeType = pt_expression_context_get_in_assign_right_side_native_type(w.context);
		if (UNEXPECTED(inAssignRightSideNativeType.isUndef())) return false;
		if (inAssignRightSideNativeType.isNull()) {
			zv::Val nativeScope = pt_mutating_scope_do_not_treat_phpdoc_types_as_certain(Z_OBJ_P(w.scope.raw()));
			if (UNEXPECTED(nativeScope.isUndef())) return false;
			inAssignRightSideNativeType = resolveAssignedClosureType(inAssignRightSideExpr.raw(), w.expr, nativeScope.raw(), name);
			if (UNEXPECTED(inAssignRightSideNativeType.isUndef())) return false;
		}
		zv::Val variableNativeType = rightSideVariableType(w.scope.raw(), name, inAssignRightSideNativeType.raw());
		if (UNEXPECTED(variableNativeType.isUndef())) return false;

		zv::Val assigned = pt_mutating_scope_assign_variable(Z_OBJ_P(w.scope.raw()), name, variableType.raw(), variableNativeType.raw(), pt_trinary_singleton(PT_TRI_YES));
		if (UNEXPECTED(assigned.isUndef())) return false;
		w.scope = std::move(assigned);
		return true;
	}

	/* Mirrors resolveAssignedClosureType(); UNDEF = pending exception */
	zv::Val resolveAssignedClosureType(zval *rightSideExpr, zval *expr, zval *scope, zend_string *variableName) const
	{
		zv::Val type = pt_closure_parameter_resolver_resolve_callable_type_for_scope(slot(slots::closureParameterResolver), rightSideExpr, scope);
		if (UNEXPECTED(type.isUndef())) return zv::Val();
		if (Z_TYPE_P(rightSideExpr) != IS_OBJECT || Z_OBJ_P(rightSideExpr) != Z_OBJ_P(expr)) return type;
		zval *returnTypeNode = ptclosure::prop(ptclosure::returnTypeSite, expr, PT_LC("returnType"));
		if (UNEXPECTED(returnTypeNode == NULL)) return zv::Val();
		if (Z_TYPE_P(returnTypeNode) != IS_NULL) return type;
		if (Z_TYPE_P(type.raw()) != IS_OBJECT || !instanceof_function(Z_OBJCE_P(type.raw()), pt_ce_closure_type)) return type;

		zv::Val parameters = pt_type_call(Z_OBJ_P(type.raw()), PT_LC("getparameters"), 0, NULL);
		if (UNEXPECTED(parameters.isUndef())) return zv::Val();
		zv::Val variadic = pt_type_call(Z_OBJ_P(type.raw()), PT_LC("isvariadic"), 0, NULL);
		if (UNEXPECTED(variadic.isUndef())) return zv::Val();
		zval neverType;
		if (UNEXPECTED(!pt_never_type_new(&neverType))) return zv::Val();
		zv::Val returnType = zv::Val::adopt(neverType);
		for (zend_long iteration = 0; iteration < PT_CP_LOOP_SCOPE_ITERATIONS_LIMIT; iteration++) {
			zval seedZval;
			if (UNEXPECTED(!pt_closure_type_new(&seedZval, parameters.raw(), returnType.raw(), Z_TYPE_P(variadic.raw()) == IS_TRUE))) return zv::Val();
			zv::Val seed = zv::Val::adopt(seedZval);
			zv::Arr byRefUseTypes = zv::Arr::empty();
			byRefUseTypes.separate();
			Z_ADDREF_P(seed.raw());
			zend_symtable_update(byRefUseTypes.table(), variableName, seed.raw());
			zv::Val storage = pt_mutating_scope_get_current_expression_result_storage(Z_OBJ_P(scope));
			if (UNEXPECTED(storage.isUndef())) return zv::Val();
			zv::Val iterationType = getClosureType(scope, expr, storage.raw(), NULL, byRefUseTypes.raw());
			if (UNEXPECTED(iterationType.isUndef())) return zv::Val();
			zv::Val iterationReturnType = pt_type_call(Z_OBJ_P(iterationType.raw()), PT_LC("getreturntype"), 0, NULL);
			if (UNEXPECTED(iterationReturnType.isUndef())) return zv::Val();

			zval unioned;
			if (UNEXPECTED(!pt_type_combinator_binary(PT_LC("union"), returnType.raw(), iterationReturnType.raw(), &unioned))) return zv::Val();
			zv::Val nextReturnType = zv::Val::adopt(unioned);
			zv::Args equalsArgs{returnType.raw()};
			zv::Val equal = pt_type_call(Z_OBJ_P(nextReturnType.raw()), PT_LC("equals"), 1, equalsArgs);
			if (UNEXPECTED(equal.isUndef())) return zv::Val();
			if (Z_TYPE_P(equal.raw()) == IS_TRUE) return iterationType;
			if (iteration >= PT_CP_GENERALIZE_AFTER_ITERATION_LIMIT) {
				zv::Args generalizeArgs{returnType.raw(), nextReturnType.raw()};
				nextReturnType = pt_type_call(Z_OBJ_P(scope), PT_LC("generalizeiteratedtype"), 2, generalizeArgs);
				if (UNEXPECTED(nextReturnType.isUndef())) return zv::Val();
			}
			returnType = std::move(nextReturnType);
		}

		return type;
	}

	/* $rightSideType instanceof ClosureType ? $rightSideType :
	 * TypeCombinator::union($scope->hasVariableType($name)->no() ? new
	 * NullType() : $scope->getVariableType($name), $rightSideType) */
	static zv::Val rightSideVariableType(zval *scope, zend_string *name, zval *rightSideType)
	{
		if (Z_TYPE_P(rightSideType) == IS_OBJECT && instanceof_function(Z_OBJCE_P(rightSideType), pt_ce_closure_type)) return zv::Val::copyOf(zv::Ref(rightSideType));
		zv::Val has = pt_mutating_scope_has_variable_type(Z_OBJ_P(scope), name);
		if (UNEXPECTED(has.isUndef())) return zv::Val();
		zend_long hasValue = pt_type_trinary_value(has.raw());
		if (UNEXPECTED(hasValue < 0)) return zv::Val();
		zv::Val first;
		if (hasValue == PT_TRI_NO) {
			zval nullType;
			if (UNEXPECTED(!pt_null_type_new(&nullType))) return zv::Val();
			first = zv::Val::adopt(nullType);
		} else {
			first = pt_mutating_scope_get_variable_type(Z_OBJ_P(scope), name);
			if (UNEXPECTED(first.isUndef())) return zv::Val();
		}
		zv::Args unionArgv{first.raw(), rightSideType};
		return pt_type_combinator_union(2, unionArgv);
	}

	/* the body walk without by-ref uses; false = pending exception */
	[[nodiscard]] bool walkClosureBody(ClosureWalk &w) const
	{
		if (UNEXPECTED(!pt_node_scope_resolver_push_node_gatherer(w.nodeScopeResolver, w.gatherer.raw()))) return false;
		{
			zval *stmts = ptclosure::prop(ptclosure::stmtsSite, w.expr, PT_LC("stmts"));
			bool resolveTemplateArguments = false;
			if (EXPECTED(stmts != NULL) && EXPECTED(pt_expression_context_should_resolve_template_arguments(w.context, resolveTemplateArguments))) {
				zv::Val stmtsHold = zv::Val::copyOf(zv::Ref(stmts));
				zv::Val topLevelContext = pt_statement_context_create_top_level(resolveTemplateArguments);
				zv::Val statementContext = topLevelContext.isUndef() ? zv::Val() : w.withExpectedReturnType(topLevelContext.raw());
				if (EXPECTED(!statementContext.isUndef())) {
					w.statementResult = pt_node_scope_resolver_process_stmt_nodes_internal(w.nodeScopeResolver, w.expr, stmtsHold.raw(), w.closureScope(), w.storage, w.nodeCallback, statementContext.raw());
				}
			}
		}
		pt_finally([&]() { (void) pt_node_scope_resolver_pop_node_gatherer(w.nodeScopeResolver); });
		return !w.statementResult.isUndef() && EG(exception) == NULL;
	}

	/* the by-ref uses' convergence passes and the final walk (or its replay);
	 * false = pending exception */
	[[nodiscard]] zend_never_inline bool convergeClosureBody(ClosureWalk &w) const
	{
		zval *stmts = ptclosure::prop(ptclosure::stmtsSite, w.expr, PT_LC("stmts"));
		if (UNEXPECTED(stmts == NULL)) return false;
		zv::Val stmtsHold = zv::Val::copyOf(zv::Ref(stmts));

		zend_long count = 0;
		zv::Val replayBodyRecording, replayPassStorage, replayPassResult, replayEntryScope;
		bool bodyIsReplayable = false;
		if (UNEXPECTED(!pt_node_scope_resolver_is_replayable_convergence_body(w.nodeScopeResolver, w.expr, stmtsHold.raw(), bodyIsReplayable))) return false;
		zv::Val byRefUseNames = getByRefUseNames(w.byRefUses.raw());
		if (UNEXPECTED(byRefUseNames.isUndef())) return false;
		zv::Val closureEntryScope = zv::Val::copyOf(zv::Ref(w.closureScope()));
		// a local site's entry already holds every invocation's state: one walk
		// for the closure's own results (the rules and the inference of what is
		// inside run in the deferred one)
		while (!w.byRefLocal && count < PT_CP_LOOP_SCOPE_ITERATIONS_LIMIT) {
			zv::Val prevScope = zv::Val::copyOf(zv::Ref(w.closureScope()));

			zv::Val storage = pt_expression_result_storage_duplicate(w.storage);
			if (UNEXPECTED(storage.isUndef())) return false;
			zv::Val bodyRecording = bodyIsReplayable ? pt_type_new_ce(pt_ce_recording_node_callback, 0, NULL) : pt_type_new(PT_CLASS_NOOP_NODE_CALLBACK, 0, NULL);
			if (UNEXPECTED(bodyRecording.isUndef())) return false;
			// deep context, like the loop handlers' own convergence passes: inner
			// loops walk single-pass here and only the final walk below (top-level)
			// runs their full convergence
			zv::Val deepContext = pt_statement_context_create_deep(false);
			if (UNEXPECTED(deepContext.isUndef())) return false;
			zv::Val passContext = w.withExpectedReturnType(deepContext.raw());
			if (UNEXPECTED(passContext.isUndef())) return false;
			zv::Val intermediaryClosureScopeResult = pt_node_scope_resolver_process_stmt_nodes_internal(w.nodeScopeResolver, w.expr, stmtsHold.raw(), w.closureScope(), storage.raw(), bodyRecording.raw(), passContext.raw());
			if (UNEXPECTED(intermediaryClosureScopeResult.isUndef())) return false;
			// the candidate to replace the final walk when this pass's entry
			// turns out to be the fixpoint
			if (bodyIsReplayable) {
				replayBodyRecording = zv::Val::copyOf(zv::Ref(bodyRecording.raw()));
				replayPassStorage = zv::Val::copyOf(zv::Ref(storage.raw()));
				replayPassResult = zv::Val::copyOf(zv::Ref(intermediaryClosureScopeResult.raw()));
				replayEntryScope = zv::Val::copyOf(zv::Ref(prevScope.raw()));
			}
			zv::Val intermediaryClosureScope;
			{
				zv::Val scopeHold, exitPointsHold;
				zval *resultScope = pt_internal_statement_result_scope(intermediaryClosureScopeResult.raw(), scopeHold);
				if (UNEXPECTED(resultScope == NULL)) return false;
				intermediaryClosureScope = zv::Val::copyOf(zv::Ref(resultScope));
				zval *exitPoints = pt_internal_statement_result_exit_points(intermediaryClosureScopeResult.raw(), exitPointsHold);
				if (UNEXPECTED(exitPoints == NULL)) return false;
				zv::Val exitPointsIterated = zv::Val::copyOf(zv::Ref(exitPoints));
				if (EXPECTED(Z_TYPE_P(exitPointsIterated.raw()) == IS_ARRAY)) {
					for (zv::ArrayEntry entry : zv::ArrRef(exitPointsIterated.raw())) {
						zv::Val exitScopeHold;
						zval *exitScope = pt_internal_statement_exit_point_scope(entry.value().deref().raw(), exitScopeHold);
						if (UNEXPECTED(exitScope == NULL)) return false;
						zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(intermediaryClosureScope.raw()), exitScope);
						if (UNEXPECTED(merged.isUndef())) return false;
						intermediaryClosureScope = std::move(merged);
					}
				}
			}

			zval *immediatelyInvoked = ptclosure::attribute(w.expr, pt_cp_immediately_invoked_closure);
			if (immediatelyInvoked != NULL && Z_TYPE_P(immediatelyInvoked) == IS_TRUE) {
				w.closureResultScope = std::move(intermediaryClosureScope);
				break;
			}

			zv::Val entered = enterWhereInvoked(pt_mutating_scope_enter_anonymous_function(Z_OBJ_P(w.scope.raw()), w.expr, w.callableParameters.raw(), w.nativeCallableParameters.raw()), w.expr);
			if (UNEXPECTED(entered.isUndef())) return false;
			w.setClosureScope(std::move(entered));
			if (UNEXPECTED(Z_TYPE_P(w.closureScope()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function processClosureScope() on %s", zend_zval_value_name(w.closureScope()));
				return false;
			}
			zv::Val processed = pt_mutating_scope_process_closure_scope(Z_OBJ_P(w.closureScope()), intermediaryClosureScope.raw(), prevScope.raw(), w.byRefUses.raw());
			if (UNEXPECTED(processed.isUndef())) return false;
			w.setClosureScope(std::move(processed));
			if (UNEXPECTED(Z_TYPE_P(w.closureScope()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function equals() on %s", zend_zval_value_name(w.closureScope()));
				return false;
			}

			bool equals = false;
			if (UNEXPECTED(!pt_mutating_scope_equals(Z_OBJ_P(w.closureScope()), Z_OBJ_P(prevScope.raw()), equals))) return false;
			if (equals) break;
			if (count >= PT_CP_GENERALIZE_AFTER_ITERATION_LIMIT) {
				zv::Val generalized = pt_mutating_scope_generalize_with_names(Z_OBJ_P(prevScope.raw()), Z_OBJ_P(w.closureScope()), byRefUseNames.raw(), Z_OBJ_P(closureEntryScope.raw()));
				if (UNEXPECTED(generalized.isUndef())) return false;
				w.setClosureScope(std::move(generalized));
			}
			count++;
		}
		if (count >= PT_CP_LOOP_SCOPE_ITERATIONS_LIMIT) {
			// the limit is only a safety net - by-ref variables still changing
			// after it did not converge, so they keep no type
			zv::Val forgotten = pt_mutating_scope_forget_loop_written_variables(Z_OBJ_P(w.closureScope()), byRefUseNames.raw());
			if (UNEXPECTED(forgotten.isUndef())) return false;
			w.setClosureScope(std::move(forgotten));
		}

		if (w.closureResultScope.isUndef()) {
			w.closureResultScope = zv::Val::copyOf(zv::Ref(w.closureScope()));
		}

		if (UNEXPECTED(!pt_node_scope_resolver_push_node_gatherer(w.nodeScopeResolver, w.gatherer.raw()))) return false;
		(void) finalWalk(w, stmtsHold.raw(), replayBodyRecording, replayPassStorage, replayPassResult, replayEntryScope);
		pt_finally([&]() { (void) pt_node_scope_resolver_pop_node_gatherer(w.nodeScopeResolver); });
		return !w.statementResult.isUndef() && EG(exception) == NULL;
	}

	/* the try block of the final walk: the recorded fixpoint pass replayed, or
	 * the top-level walk; false = pending exception */
	[[nodiscard]] zend_never_inline bool finalWalk(ClosureWalk &w, zval *stmts, zv::Val &replayBodyRecording, zv::Val &replayPassStorage, zv::Val &replayPassResult, zv::Val &replayEntryScope) const
	{
		bool replay = !replayBodyRecording.isUndef() && !replayPassStorage.isUndef() && !replayPassResult.isUndef() && !replayEntryScope.isUndef();
		if (replay) {
			if (UNEXPECTED(Z_TYPE_P(w.closureScope()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function equals() on %s", zend_zval_value_name(w.closureScope()));
				return false;
			}
			if (UNEXPECTED(!pt_mutating_scope_equals(Z_OBJ_P(w.closureScope()), Z_OBJ_P(replayEntryScope.raw()), replay))) return false;
		}
		if (replay) {
			// the final walk would repeat the recorded fixpoint pass exactly
			// (same entry scope, deterministic walk) - adopt the pass's result
			// and replay its emissions through the real callback instead.
			w.setClosureScope(zv::Val::copyOf(zv::Ref(replayEntryScope.raw())));
			if (UNEXPECTED(!pt_expression_result_storage_merge_results(w.storage, replayPassStorage.raw()))) return false;
			if (UNEXPECTED(!pt_node_scope_resolver_replay_recording(w.nodeScopeResolver, replayBodyRecording.raw(), w.bodyCallback(), w.storage, w.closureScope()))) return false;
			w.statementResult = zv::Val::copyOf(zv::Ref(replayPassResult.raw()));
			return true;
		}
		bool resolveTemplateArguments = false;
		if (UNEXPECTED(!pt_expression_context_should_resolve_template_arguments(w.context, resolveTemplateArguments))) return false;
		zv::Val topLevelContext = pt_statement_context_create_top_level(resolveTemplateArguments);
		if (UNEXPECTED(topLevelContext.isUndef())) return false;
		zv::Val statementContext = w.withExpectedReturnType(topLevelContext.raw());
		if (UNEXPECTED(statementContext.isUndef())) return false;
		w.statementResult = pt_node_scope_resolver_process_stmt_nodes_internal(w.nodeScopeResolver, w.expr, stmts, w.closureScope(), w.storage, w.bodyCallback(), statementContext.raw());
		return !w.statementResult.isUndef();
	}

	/* everything of processClosureNodeInternal() after the body walk: the
	 * refined node scope, ClosureReturnStatementsNode, the liveness node and
	 * the result */
	zend_never_inline zv::Val finishClosure(ClosureWalk &w, bool emitOnly = false) const
	{
		zval *statementResult = w.statementResult.raw();
		if (UNEXPECTED(Z_TYPE_P(statementResult) != IS_OBJECT)) {
			zend_throw_error(NULL, "Call to a member function toPublic() on %s", zend_zval_value_name(statementResult));
			return zv::Val();
		}
		zv::Val publicStatementResult = pt_internal_statement_result_to_public(statementResult);
		if (UNEXPECTED(publicStatementResult.isUndef())) return zv::Val();

		zv::Val throwPointsHold, impurePointsHold;
		zval *throwPoints = pt_internal_statement_result_throw_points(statementResult, throwPointsHold);
		if (UNEXPECTED(throwPoints == NULL)) return zv::Val();
		zval *impurePoints = pt_internal_statement_result_impure_points(statementResult, impurePointsHold);
		if (UNEXPECTED(impurePoints == NULL)) return zv::Val();
		zv::Val closureTypeImpurePoints = mergeLists(w.list(PT_CP_CLOSURE_IMPURE_POINTS), impurePoints);
		if (UNEXPECTED(closureTypeImpurePoints.isUndef())) return zv::Val();

		zv::Val returnsWithScope = zv::Val::copyOf(zv::Ref(w.list(PT_CP_RETURN_STATEMENTS_WITH_SCOPE)));
		zv::Val yieldsWithScope = zv::Val::copyOf(zv::Ref(w.list(PT_CP_YIELD_STATEMENTS_WITH_SCOPE)));
		zv::Val executionEnds = zv::Val::copyOf(zv::Ref(w.list(PT_CP_EXECUTION_ENDS)));
		zv::Val invalidateExpressions = zv::Val::copyOf(zv::Ref(w.list(PT_CP_INVALIDATE_EXPRESSIONS)));
		zv::Val closureReturnStatementsNodeScope;
		{
			zv::Val refinedClosureType = pt_closure_type_resolver_build_closure_type_for_closure(slot(slots::closureTypeResolver), w.scope.raw(), w.expr, returnsWithScope.raw(), yieldsWithScope.raw(), executionEnds.raw(), throwPoints, closureTypeImpurePoints.raw(), invalidateExpressions.raw(), false, w.storage);
			if (UNEXPECTED(refinedClosureType.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(w.closureScope()) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function withAnonymousFunctionReflection() on %s", zend_zval_value_name(w.closureScope()));
				return zv::Val();
			}
			closureReturnStatementsNodeScope = pt_mutating_scope_with_anonymous_function_reflection(Z_OBJ_P(w.closureScope()), refinedClosureType.raw());
			if (UNEXPECTED(closureReturnStatementsNodeScope.isUndef())) return zv::Val();
		}

		{
			zv::Val publicImpurePointsHold;
			zval *publicImpurePoints = pt_statement_result_impure_points(publicStatementResult.raw(), publicImpurePointsHold);
			if (UNEXPECTED(publicImpurePoints == NULL)) return zv::Val();
			zv::Val nodeImpurePoints = mergeLists(publicImpurePoints, w.list(PT_CP_CLOSURE_IMPURE_POINTS));
			if (UNEXPECTED(nodeImpurePoints.isUndef())) return zv::Val();
			zv::Args nodeArgv{w.expr, w.list(PT_CP_RETURN_STATEMENTS), w.list(PT_CP_RETURN_STATEMENTS_AFTER_FINALLY), w.list(PT_CP_YIELD_STATEMENTS), publicStatementResult.raw(), executionEnds.raw(), nodeImpurePoints.raw()};
			zv::Val closureReturnStatementsNode = pt_type_new(PT_CLASS_CLOSURE_RETURN_STATEMENTS_NODE, 7, nodeArgv);
			if (UNEXPECTED(closureReturnStatementsNode.isUndef())) return zv::Val();
			if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(w.nodeScopeResolver, w.bodyCallback(), closureReturnStatementsNode.raw(), closureReturnStatementsNodeScope.raw(), w.storage))) return zv::Val();
		}
		{
			zv::Val flowHold;
			zval *variableFlow = pt_internal_statement_result_variable_flow(statementResult, flowHold);
			if (UNEXPECTED(variableFlow == NULL)) return zv::Val();
			zv::Val livenessNode = pt_variable_liveness_resolver_resolve(w.expr, variableFlow);
			if (UNEXPECTED(livenessNode.isUndef())) return zv::Val();
			if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(w.nodeScopeResolver, w.bodyCallback(), livenessNode.raw(), closureReturnStatementsNodeScope.raw(), w.storage))) return zv::Val();
		}
		if (emitOnly) return zv::Val::null();

		zv::Val resultScope;
		{
			zv::Val scopeHold;
			zval *statementScope = pt_internal_statement_result_scope(statementResult, scopeHold);
			if (UNEXPECTED(statementScope == NULL)) return zv::Val();
			zv::Val constraints = pt_mutating_scope_get_template_argument_constraints(Z_OBJ_P(statementScope));
			if (UNEXPECTED(constraints.isUndef())) return zv::Val();
			resultScope = pt_mutating_scope_add_template_argument_constraints(Z_OBJ_P(w.scope.raw()), constraints.raw());
			if (UNEXPECTED(resultScope.isUndef())) return zv::Val();
		}
		zv::Val resultThrowPointsHold, resultImpurePointsHold;
		zval *resultThrowPoints = pt_internal_statement_result_throw_points(statementResult, resultThrowPointsHold);
		if (UNEXPECTED(resultThrowPoints == NULL)) return zv::Val();
		zval *resultImpurePoints = pt_internal_statement_result_impure_points(statementResult, resultImpurePointsHold);
		if (UNEXPECTED(resultImpurePoints == NULL)) return zv::Val();
		zv::Val resultClosureTypeImpurePoints = mergeLists(w.list(PT_CP_CLOSURE_IMPURE_POINTS), resultImpurePoints);
		if (UNEXPECTED(resultClosureTypeImpurePoints.isUndef())) return zv::Val();
		zv::Val bodyDependenciesHold;
		zval *bodyDependencies = pt_internal_statement_result_dependencies(statementResult, bodyDependenciesHold);
		if (UNEXPECTED(bodyDependencies == NULL)) return zv::Val();
		if (w.closureResultScope.isUndef()) {
			zv::Val dependencies = pt_dependencies_merge({w.parametersDependencies.raw(), bodyDependencies});
			if (UNEXPECTED(dependencies.isUndef())) return zv::Val();
			return pt_process_closure_result_new(resultScope.raw(), resultThrowPoints, resultImpurePoints, w.list(PT_CP_INVALIDATE_EXPRESSIONS), w.list(PT_CP_RETURN_STATEMENTS_WITH_SCOPE), w.list(PT_CP_YIELD_STATEMENTS_WITH_SCOPE), w.list(PT_CP_EXECUTION_ENDS), resultClosureTypeImpurePoints.raw(), NULL, NULL, dependencies.raw());
		}
		zv::Val exitScope;
		{
			zv::Val scopeHold, exitPointsHold;
			zval *statementScope = pt_internal_statement_result_scope(statementResult, scopeHold);
			if (UNEXPECTED(statementScope == NULL)) return zv::Val();
			exitScope = zv::Val::copyOf(zv::Ref(statementScope));
			zval *exitPoints = pt_internal_statement_result_exit_points(statementResult, exitPointsHold);
			if (UNEXPECTED(exitPoints == NULL)) return zv::Val();
			zv::Val exitPointsIterated = zv::Val::copyOf(zv::Ref(exitPoints));
			for (zv::ArrayEntry entry : zv::ArrRef(exitPointsIterated.raw())) {
				zv::Val exitPointScopeHold;
				zval *exitPointScope = pt_internal_statement_exit_point_scope(entry.value().deref().raw(), exitPointScopeHold);
				if (UNEXPECTED(exitPointScope == NULL)) return zv::Val();
				zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(exitScope.raw()), exitPointScope);
				if (UNEXPECTED(merged.isUndef())) return zv::Val();
				exitScope = std::move(merged);
			}
		}
		// a local site's body is walked for its rules in the deferred walk, see processDeferredByRefClosureBody()
		zv::Val dependencies = pt_dependencies_merge({w.parametersDependencies.raw(), w.byRefLocal ? NULL : bodyDependencies});
		if (UNEXPECTED(dependencies.isUndef())) return zv::Val();
		// nothing runs at creation - an undefined by-ref variable is defined as null
		return pt_process_closure_result_new(resultScope.raw(), resultThrowPoints, resultImpurePoints, w.list(PT_CP_INVALIDATE_EXPRESSIONS), w.list(PT_CP_RETURN_STATEMENTS_WITH_SCOPE), w.list(PT_CP_YIELD_STATEMENTS_WITH_SCOPE), w.list(PT_CP_EXECUTION_ENDS), resultClosureTypeImpurePoints.raw(), w.byRefLocal ? w.scope.raw() : w.closureResultScope.raw(), w.byRefUses.raw(), dependencies.raw(), exitScope.raw());
	}
};

} // namespace phpstanturbo

using phpstanturbo::ClosureProcessor;

/* {{{ direct entries (support.h) */

zv::Val pt_closure_processor_get_closure_type(zval *processor, zval *scope, zval *expr, zval *storage, zval *passedToType, zval *byRefUseTypes)
{
	if (storage != NULL && Z_TYPE_P(storage) == IS_NULL) storage = NULL;
	if (passedToType != NULL && Z_TYPE_P(passedToType) == IS_NULL) passedToType = NULL;
	if (byRefUseTypes != NULL && zend_hash_num_elements(Z_ARRVAL_P(byRefUseTypes)) == 0) byRefUseTypes = NULL;
	if (EXPECTED(Z_TYPE_P(processor) == IS_OBJECT && Z_OBJCE_P(processor) == pt_ce_closure_processor)) return ClosureProcessor(Z_OBJ_P(processor)).getClosureType(scope, expr, storage, passedToType, byRefUseTypes);
	if (UNEXPECTED(Z_TYPE_P(processor) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function getClosureType() on %s", zend_zval_value_name(processor));
		return zv::Val();
	}
	zval null, empty;
	ZVAL_NULL(&null);
	ZVAL_EMPTY_ARRAY(&empty);
	zv::Args argv{scope, expr, storage != NULL ? storage : &null, passedToType != NULL ? passedToType : &null, byRefUseTypes != NULL ? byRefUseTypes : &empty};
	return pt_type_call(Z_OBJ_P(processor), PT_LC("getclosuretype"), 5, argv);
}

void pt_closure_processor_mark_callback_argument(zval *expr, bool invokedDuringCall)
{
	zval value;
	ZVAL_BOOL(&value, invokedDuringCall);
	(void) pt_node_set_attribute(Z_OBJ_P(expr), pt_cp_invoked_during_call, &value);
}

zv::Val pt_closure_processor_process_closure_node(zval *processor, zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *passedToType, zval *nativePassedToType)
{
	if (passedToType != NULL && Z_TYPE_P(passedToType) == IS_NULL) passedToType = NULL;
	if (nativePassedToType != NULL && Z_TYPE_P(nativePassedToType) == IS_NULL) nativePassedToType = NULL;
	if (EXPECTED(Z_TYPE_P(processor) == IS_OBJECT && Z_OBJCE_P(processor) == pt_ce_closure_processor)) return ClosureProcessor(Z_OBJ_P(processor)).processClosureNode(nodeScopeResolver, stmt, expr, scope, storage, nodeCallback, context, passedToType, nativePassedToType);
	if (UNEXPECTED(Z_TYPE_P(processor) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function processClosureNode() on %s", zend_zval_value_name(processor));
		return zv::Val();
	}
	zval null;
	ZVAL_NULL(&null);
	zv::Args argv{nodeScopeResolver, stmt, expr, scope, storage, nodeCallback, context, passedToType != NULL ? passedToType : &null, nativePassedToType != NULL ? nativePassedToType : &null};
	return pt_type_call(Z_OBJ_P(processor), PT_LC("processclosurenode"), 9, argv);
}

zv::Val pt_closure_processor_process_arrow_function_node(zval *processor, zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *passedToType, zval *nativePassedToType, zval *context)
{
	if (passedToType != NULL && Z_TYPE_P(passedToType) == IS_NULL) passedToType = NULL;
	if (nativePassedToType != NULL && Z_TYPE_P(nativePassedToType) == IS_NULL) nativePassedToType = NULL;
	if (context != NULL && Z_TYPE_P(context) == IS_NULL) context = NULL;
	if (EXPECTED(Z_TYPE_P(processor) == IS_OBJECT && Z_OBJCE_P(processor) == pt_ce_closure_processor)) return ClosureProcessor(Z_OBJ_P(processor)).processArrowFunctionNode(nodeScopeResolver, stmt, expr, scope, storage, nodeCallback, passedToType, nativePassedToType, context);
	if (UNEXPECTED(Z_TYPE_P(processor) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function processArrowFunctionNode() on %s", zend_zval_value_name(processor));
		return zv::Val();
	}
	zval null;
	ZVAL_NULL(&null);
	zv::Args argv{nodeScopeResolver, stmt, expr, scope, storage, nodeCallback, passedToType != NULL ? passedToType : &null, nativePassedToType != NULL ? nativePassedToType : &null, context != NULL ? context : &null};
	return pt_type_call(Z_OBJ_P(processor), PT_LC("processarrowfunctionnode"), 9, argv);
}

zv::Val pt_closure_processor_process_immediately_called_callable(zval *processor, zval *scope, zval *invalidatedExpressions, zval *uses)
{
	if (EXPECTED(Z_TYPE_P(processor) == IS_OBJECT && Z_OBJCE_P(processor) == pt_ce_closure_processor && Z_TYPE_P(scope) == IS_OBJECT && Z_TYPE_P(invalidatedExpressions) == IS_ARRAY && Z_TYPE_P(uses) == IS_ARRAY)) return ClosureProcessor(Z_OBJ_P(processor)).processImmediatelyCalledCallable(scope, invalidatedExpressions, uses);
	if (UNEXPECTED(Z_TYPE_P(processor) != IS_OBJECT)) {
		zend_throw_error(NULL, "Call to a member function processImmediatelyCalledCallable() on %s", zend_zval_value_name(processor));
		return zv::Val();
	}
	zv::Args argv{scope, invalidatedExpressions, uses};
	return pt_type_call(Z_OBJ_P(processor), PT_LC("processimmediatelycalledcallable"), 3, argv);
}

zv::Val pt_closure_processor_process_by_ref_invocation(zval *processor, zval *nodeScopeResolver, zval *expr, zval *call, zval *scope, zval *storage, zval *argumentTypes, zval *creationScope, bool untilFixpoint)
{
	if (EXPECTED(Z_TYPE_P(processor) == IS_OBJECT && Z_OBJCE_P(processor) == pt_ce_closure_processor)) return ClosureProcessor(Z_OBJ_P(processor)).processByRefInvocation(nodeScopeResolver, expr, call, scope, storage, argumentTypes, creationScope, untilFixpoint);
	zval untilFixpointZv;
	ZVAL_BOOL(&untilFixpointZv, untilFixpoint);
	zv::Args argv{nodeScopeResolver, expr, call, scope, storage, argumentTypes, creationScope, &untilFixpointZv};
	return pt_type_call(Z_OBJ_P(processor), PT_LC("processbyrefinvocation"), 8, argv);
}

zv::Val pt_closure_processor_process_deferred_by_ref_closure_body(zval *processor, zval *nodeScopeResolver, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *byRefEntryTypes)
{
	if (EXPECTED(Z_TYPE_P(processor) == IS_OBJECT && Z_OBJCE_P(processor) == pt_ce_closure_processor)) return ClosureProcessor(Z_OBJ_P(processor)).processDeferredByRefClosureBody(nodeScopeResolver, expr, scope, storage, nodeCallback, byRefEntryTypes);
	zv::Args argv{nodeScopeResolver, expr, scope, storage, nodeCallback, byRefEntryTypes};
	return pt_type_call(Z_OBJ_P(processor), PT_LC("processdeferredbyrefclosurebody"), 6, argv);
}

/* }}} */

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_closure_processor)
{
	ptclosure::initStrings();
	pt_cp_closure_call_args = zend_string_init_interned(PT_LC("closureCallArgs"), 1);
	pt_cp_arrow_function_call_args = zend_string_init_interned(PT_LC("arrowFunctionCallArgs"), 1);
	pt_cp_immediately_invoked_closure = zend_string_init_interned(PT_LC("isImmediatelyInvokedClosure"), 1);
	pt_cp_invoked_during_call = zend_string_init_interned(PT_LC("phpstanInvokedDuringCall"), 1);
	pt_cp_node_scope_resolver_class = zend_string_init_interned(PT_LC("PHPStan\\Analyser\\NodeScopeResolver"), 1);
	pt_cp_this = zend_string_init_interned(PT_LC("this"), 1);

	reg::Class cls("PHPStan\\Analyser\\ClosureProcessor");
	ptdecl::ClosureProcessor::declareClass(cls);
	ptdecl::ClosureProcessor::declareProperties(cls);
	cls.privateClassConstantString("INVOKED_DURING_CALL_ATTRIBUTE", "phpstanInvokedDuringCall");

	/* the DI service's constructor: the generated arginfo names the twin's
	 * parameter classes exactly */
	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *container, *expressionResultFactory, *closureParameterResolver, *closureTypeResolver, *contextualClosureParameterResolver, *closureSignatureInference;
		if (!zp::parse<zp::Obj, zp::Obj, zp::Obj, zp::Obj, zp::Obj, zp::Obj>(execute_data, container, expressionResultFactory, closureParameterResolver, closureTypeResolver, contextualClosureParameterResolver, closureSignatureInference)) RETURN_THROWS();
		ClosureProcessor(Z_OBJ_P(ZEND_THIS)).construct(container, expressionResultFactory, closureParameterResolver, closureTypeResolver, contextualClosureParameterResolver, closureSignatureInference);
	});

	cls.method(sigs::markCallbackArgument, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr;
		bool invokedDuringCall;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_BOOL(invokedDuringCall)
		ZEND_PARSE_PARAMETERS_END();
		pt_closure_processor_mark_callback_argument(expr, invokedDuringCall);
	});

	cls.method(sigs::getClosureType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *expr, *storage = NULL, *passedToType = NULL, *byRefUseTypes = NULL;
		ZEND_PARSE_PARAMETERS_START(2, 5)
			Z_PARAM_OBJECT_OF_CLASS(scope, pt_ce_mutating_scope)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_OPTIONAL
			Z_PARAM_OBJECT_OR_NULL(storage)
			Z_PARAM_OBJECT_OR_NULL(passedToType)
			Z_PARAM_ARRAY(byRefUseTypes)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(pt_closure_processor_get_closure_type(ZEND_THIS, scope, expr, storage, passedToType, byRefUseTypes));
	});

	cls.method(sigs::processClosureNode, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nodeScopeResolver, *stmt, *expr, *scope, *storage, *nodeCallback, *context, *passedToType, *nativePassedToType = NULL;
		ZEND_PARSE_PARAMETERS_START(8, 9)
			Z_PARAM_OBJECT(nodeScopeResolver)
			Z_PARAM_OBJECT(stmt)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(storage)
			Z_PARAM_ZVAL(nodeCallback)
			Z_PARAM_OBJECT(context)
			Z_PARAM_OBJECT_OR_NULL(passedToType)
			Z_PARAM_OPTIONAL
			Z_PARAM_OBJECT_OR_NULL(nativePassedToType)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(ClosureProcessor(Z_OBJ_P(ZEND_THIS)).processClosureNode(nodeScopeResolver, stmt, expr, scope, storage, nodeCallback, context, passedToType, nativePassedToType));
	});

	cls.method(sigs::processImmediatelyCalledCallable, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *invalidatedExpressions, *uses;
		ZEND_PARSE_PARAMETERS_START(3, 3)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_ARRAY(invalidatedExpressions)
			Z_PARAM_ARRAY(uses)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(ClosureProcessor(Z_OBJ_P(ZEND_THIS)).processImmediatelyCalledCallable(scope, invalidatedExpressions, uses));
	});

	cls.method(sigs::processArrowFunctionNode, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nodeScopeResolver, *stmt, *expr, *scope, *storage, *nodeCallback, *passedToType, *nativePassedToType = NULL, *context = NULL;
		ZEND_PARSE_PARAMETERS_START(7, 9)
			Z_PARAM_OBJECT(nodeScopeResolver)
			Z_PARAM_OBJECT(stmt)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(storage)
			Z_PARAM_ZVAL(nodeCallback)
			Z_PARAM_OBJECT_OR_NULL(passedToType)
			Z_PARAM_OPTIONAL
			Z_PARAM_OBJECT_OR_NULL(nativePassedToType)
			Z_PARAM_OBJECT_OR_NULL(context)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(ClosureProcessor(Z_OBJ_P(ZEND_THIS)).processArrowFunctionNode(nodeScopeResolver, stmt, expr, scope, storage, nodeCallback, passedToType, nativePassedToType, context));
	});

	cls.method(sigs::processByRefInvocation, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nodeScopeResolver, *expr, *call, *scope, *storage, *argumentTypes, *creationScope;
		bool untilFixpoint;
		ZEND_PARSE_PARAMETERS_START(8, 8)
			Z_PARAM_OBJECT(nodeScopeResolver)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_OBJECT(call)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(storage)
			Z_PARAM_ARRAY(argumentTypes)
			Z_PARAM_OBJECT(creationScope)
			Z_PARAM_BOOL(untilFixpoint)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(ClosureProcessor(Z_OBJ_P(ZEND_THIS)).processByRefInvocation(nodeScopeResolver, expr, call, scope, storage, argumentTypes, creationScope, untilFixpoint));
	});

	cls.method(sigs::processDeferredByRefClosureBody, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nodeScopeResolver, *expr, *scope, *storage, *nodeCallback, *byRefEntryTypes;
		ZEND_PARSE_PARAMETERS_START(6, 6)
			Z_PARAM_OBJECT(nodeScopeResolver)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(storage)
			Z_PARAM_ZVAL(nodeCallback)
			Z_PARAM_ARRAY(byRefEntryTypes)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(ClosureProcessor(Z_OBJ_P(ZEND_THIS)).processDeferredByRefClosureBody(nodeScopeResolver, expr, scope, storage, nodeCallback, byRefEntryTypes));
	});

	cls.shadow(&pt_ce_closure_processor);
}

/* }}} */
