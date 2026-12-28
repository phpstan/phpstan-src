/*
 * PHPStanTurbo\SwitchHandler — native implementation of
 * PHPStan\Analyser\StmtHandler\SwitchHandler.
 *
 * A DI service (#[AutowiredService]): the constructor keeps the twin's
 * arginfo so Nette autowires it. processStmt() is registered as the class's
 * statement-handler entry (Engine.h).
 *
 * The subject, the case conditions and the case bodies are walked through
 * NodeScopeResolver's direct entries; the `==` narrowing through
 * IdenticalNarrowingHelper's (the helper looked up from the container per
 * case, like the twin); ExpressionResult, MutatingScope, SpecifiedTypes,
 * VariableFlow, VariableFlowBuilder and the statement results through
 * theirs; the `==` verdict through InitializerExprTypeResolver's. The
 * synthetic Equal node, SwitchConditionArm and
 * SwitchConditionNode are PHP classes created through the class map.
 */

#include "support.h"
#include "generated/SwitchHandler.h"
#include "generated/TypeResult.h"

namespace slots = ptdecl::SwitchHandler::slot;
namespace sigs = ptdecl::SwitchHandler::sig;
#include "zv.h"
#include "TypeTraits.h"
#include "Engine.h"
#include "AnalyserValues.h"
#include "StmtHandlerCalls.h"
#include "LoopHandlerCalls.h"

zend_class_entry *pt_ce_switch_handler = nullptr;

namespace {

pt_property_site pt_swh_cond_site;
pt_property_site pt_swh_cases_site;
pt_property_site pt_swh_case_cond_site;
pt_property_site pt_swh_case_stmts_site;
pt_method_site pt_swh_get_start_line_site;

/* the `IdenticalNarrowingHelper` class name of the twin's
 * container->getByType() (module startup) */
zend_string *pt_swh_identical_narrowing_helper_class = nullptr;

/* $node->getStartLine() */
zv::Val getStartLine(zval *node)
{
	return pt_call_method_cached(pt_swh_get_start_line_site, Z_OBJ_P(node), PT_LC("getstartline"), 0, NULL);
}

/* $dependencies[] = $result->getDependencies() of an ExpressionResult /
 * an InternalStatementResult; false = pending exception */
[[nodiscard]] bool pushExpressionDependencies(zv::Arr &dependencies, zval *result)
{
	zv::Val hold;
	zval *resultDependencies = pt_expression_result_dependencies(result, hold);
	if (UNEXPECTED(resultDependencies == NULL)) return false;
	dependencies.push(zv::Ref(resultDependencies));
	return true;
}

[[nodiscard]] bool pushStatementDependencies(zv::Arr &dependencies, zval *result)
{
	zv::Val hold;
	zval *resultDependencies = pt_internal_statement_result_dependencies(result, hold);
	if (UNEXPECTED(resultDependencies == NULL)) return false;
	dependencies.push(zv::Ref(resultDependencies));
	return true;
}

/* $caseNode->name of a case list element: a node's property, or — for an
 * element a hand-built Switch_ holds that is no object — the engine's
 * warning and null (NULL = the warning turned into an exception) */
zval *caseProperty(pt_property_site &site, zval *caseNode, const char *name, size_t len)
{
	if (EXPECTED(Z_TYPE_P(caseNode) == IS_OBJECT)) return ptsh::readNodeProperty(site, caseNode, name, len);
	zend_error(E_WARNING, "Attempt to read property \"%s\" on %s", name, zend_zval_value_name(caseNode));
	if (UNEXPECTED(EG(exception))) return NULL;
	return &EG(uninitialized_zval);
}

/* $result->type of a TypeResult (the slot of the native class, the property
 * otherwise); UNDEF = pending exception */
zv::Val typeResultType(zval *result)
{
	if (EXPECTED(Z_TYPE_P(result) == IS_OBJECT && Z_OBJCE_P(result) == pt_ce_type_result)) return zv::Val::copyOf(zv::Ref(OBJ_PROP_NUM(Z_OBJ_P(result), ptdecl::TypeResult::slot::type)));
	if (UNEXPECTED(Z_TYPE_P(result) != IS_OBJECT)) {
		zend_throw_error(NULL, "Attempt to read property \"type\" on %s", zend_zval_value_name(result));
		return zv::Val();
	}
	zval rv;
	ZVAL_UNDEF(&rv);
	zval *type = zend_read_property(Z_OBJCE_P(result), Z_OBJ_P(result), PT_LC("type"), 0, &rv);
	if (UNEXPECTED(EG(exception))) {
		zval_ptr_dtor(&rv);
		return zv::Val();
	}
	if (type == &rv) return zv::Val::adopt(rv);
	return zv::Val::copyOf(zv::Ref(type));
}

} // namespace

namespace phpstanturbo {

/* Mirrors PHPStan\Analyser\StmtHandler\SwitchHandler; UNDEF = pending
 * exception. */
class SwitchHandler
{
public:
	explicit SwitchHandler(zend_object *self) : self(self) {}

	/* the constructor body: the promoted properties */
	void construct(zval *container, zval *initializerExprTypeResolver)
	{
		zv::ObjRef(self).propAtWrite(slots::container, zv::Val::copyOf(zv::Ref(container)));
		zv::ObjRef(self).propAtWrite(slots::initializerExprTypeResolver, zv::Val::copyOf(zv::Ref(initializerExprTypeResolver)));
	}

	/* Mirrors supports(); false = pending exception */
	[[nodiscard]] bool supports(zval *stmt, bool &out) const
	{
		bool error = false;
		out = ptsh::isInstanceOf(stmt, PT_CLASS_SWITCH_STMT, error);
		return !error;
	}

	/* Mirrors processStmt(). */
	zv::Val processStmt(zval *nodeScopeResolver, zval *stmt, zval *entryScope, zval *storage, zval *nodeCallback, zval *context) const
	{
		zv::Arr dependencies = zv::Arr::empty();
		zv::Arr caseFlows = zv::Arr::empty();
		bool resolveTemplateArguments;
		if (UNEXPECTED(!pt_statement_context_should_resolve_template_arguments(context, resolveTemplateArguments))) return zv::Val();
		zval *subject = ptsh::readNodeProperty(pt_swh_cond_site, stmt, PT_LC("cond"));
		if (UNEXPECTED(subject == NULL)) return zv::Val();
		zv::Val subjectHold = zv::Val::copyOf(zv::Ref(subject));
		subject = subjectHold.raw();
		zv::Val condResult;
		{
			zv::Val expressionContext = pt_expression_context_create_deep(resolveTemplateArguments);
			if (UNEXPECTED(expressionContext.isUndef())) return zv::Val();
			condResult = pt_node_scope_resolver_process_expr_node(nodeScopeResolver, stmt, subject, entryScope, storage, nodeCallback, expressionContext.raw());
			if (UNEXPECTED(condResult.isUndef())) return zv::Val();
			if (UNEXPECTED(!pushExpressionDependencies(dependencies, condResult.raw()))) return zv::Val();
		}
		zv::Val scope;
		{
			zv::Val hold;
			zval *resultScope = pt_expression_result_scope(condResult.raw(), hold);
			if (UNEXPECTED(resultScope == NULL)) return zv::Val();
			scope = zv::Val::copyOf(zv::Ref(resultScope));
		}
		zv::Val scopeForBranches = zv::Val::copyOf(scope.ref());
		zv::Val finalScope = zv::Val::null();
		zv::Val prevScope = zv::Val::null();
		bool prevCasesHaveNoStatements = false;
		bool hasDefaultCase = false;
		bool alwaysTerminating = true;
		bool hasYield;
		if (UNEXPECTED(!pt_expression_result_has_yield(condResult.raw(), hasYield))) return zv::Val();
		zv::Arr exitPointsForOuterLoop = zv::Arr::empty();
		zv::Arr throwPoints, impurePoints;
		{
			zv::Val hold;
			if (UNEXPECTED(!ptlh::arrayOf(pt_expression_result_throw_points(condResult.raw(), hold), throwPoints))) return zv::Val();
		}
		{
			zv::Val hold;
			if (UNEXPECTED(!ptlh::arrayOf(pt_expression_result_impure_points(condResult.raw(), hold), impurePoints))) return zv::Val();
		}
		zv::Arr switchConditionArms = zv::Arr::empty();
		bool alwaysMatchingCaseFound = false;

		zval *cases = ptsh::readNodeProperty(pt_swh_cases_site, stmt, PT_LC("cases"));
		if (UNEXPECTED(cases == NULL)) return zv::Val();
		/* the twin's two foreach loops over something else each warn and
		 * iterate nothing (the typed property holds an array) */
		zv::Val casesValue = zv::Val::copyOf(zv::Ref(cases));
		bool casesIterable = Z_TYPE_P(casesValue.raw()) == IS_ARRAY;
		if (UNEXPECTED(!casesIterable)) {
			zend_error(E_WARNING, "foreach() argument must be of type array|object, %s given", zend_zval_value_name(casesValue.raw()));
			if (UNEXPECTED(EG(exception))) return zv::Val();
		}
		zv::Val casesHold = casesIterable ? zv::Val::copyOf(casesValue.ref()) : zv::Val(zv::Arr::empty());
		/* the key of the last case with a condition ($lastNonDefaultCaseKey) */
		bool hasLastNonDefaultCase = false;
		zend_ulong lastNonDefaultIndex = 0;
		zend_string *lastNonDefaultKey = NULL;
		for (auto entry : zv::ArrRef(casesHold.raw())) {
			zval *caseNode = entry.value().deref().raw();
			zval *caseCond = caseProperty(pt_swh_case_cond_site, caseNode, PT_LC("cond"));
			if (UNEXPECTED(caseCond == NULL)) return zv::Val();
			if (Z_TYPE_P(caseCond) == IS_NULL) continue;
			hasLastNonDefaultCase = true;
			lastNonDefaultKey = entry.stringKeyOrNull();
			lastNonDefaultIndex = entry.indexKey();
		}

		if (UNEXPECTED(!casesIterable)) {
			zend_error(E_WARNING, "foreach() argument must be of type array|object, %s given", zend_zval_value_name(casesValue.raw()));
			if (UNEXPECTED(EG(exception))) return zv::Val();
		}
		zv::Val branchFinalScopeResult;
		for (auto entry : zv::ArrRef(casesHold.raw())) {
			zval *caseNode = entry.value().deref().raw();
			zval *caseCondSlot = caseProperty(pt_swh_case_cond_site, caseNode, PT_LC("cond"));
			if (UNEXPECTED(caseCondSlot == NULL)) return zv::Val();
			zv::Val caseCond = zv::Val::copyOf(zv::Ref(caseCondSlot));
			zv::Val branchScope;
			if (!caseCond.isNull()) {
				zv::Args equalArgv{subject, caseCond.raw()};
				zv::Val condExpr = pt_type_new(PT_CLASS_EQUAL_EXPR, 2, equalArgv);
				if (UNEXPECTED(condExpr.isUndef())) return zv::Val();
				// PHP compares a case only when none of the cases above it
				// matched, also when the case above falls through into it
				zv::Val expressionContext = pt_expression_context_create_deep(resolveTemplateArguments);
				if (UNEXPECTED(expressionContext.isUndef())) return zv::Val();
				zv::Val caseResult = pt_node_scope_resolver_process_expr_node(nodeScopeResolver, stmt, caseCond.raw(), scopeForBranches.raw(), storage, nodeCallback, expressionContext.raw());
				if (UNEXPECTED(caseResult.isUndef())) return zv::Val();
				if (UNEXPECTED(!pushExpressionDependencies(dependencies, caseResult.raw()))) return zv::Val();
				zval *caseScope;
				zv::Val caseScopeHold;
				caseScope = pt_expression_result_scope(caseResult.raw(), caseScopeHold);
				if (UNEXPECTED(caseScope == NULL)) return zv::Val();
				zv::Val caseScopeValue = zv::Val::copyOf(zv::Ref(caseScope));
				if (!hasYield) {
					if (UNEXPECTED(!pt_expression_result_has_yield(caseResult.raw(), hasYield))) return zv::Val();
				}
				{
					zv::Val hold;
					zval *more = pt_expression_result_throw_points(caseResult.raw(), hold);
					if (UNEXPECTED(more == NULL || !ptlh::mergeInto(throwPoints, more))) return zv::Val();
				}
				{
					zv::Val hold;
					zval *more = pt_expression_result_impure_points(caseResult.raw(), hold);
					if (UNEXPECTED(more == NULL || !ptlh::mergeInto(impurePoints, more))) return zv::Val();
				}
				{
					zv::Val line = getStartLine(caseCond.raw());
					if (UNEXPECTED(line.isUndef())) return zv::Val();
					bool isLast = hasLastNonDefaultCase && (lastNonDefaultKey != NULL
						? entry.stringKeyOrNull() != NULL && zend_string_equals(entry.stringKeyOrNull(), lastNonDefaultKey)
						: entry.stringKeyOrNull() == NULL && entry.indexKey() == lastNonDefaultIndex);
					zv::Args armArgv{caseCond.raw(), caseScopeValue.raw(), line.raw(), isLast};
					zv::Val arm = pt_type_new(PT_CLASS_SWITCH_CONDITION_ARM, 4, armArgv);
					if (UNEXPECTED(arm.isUndef())) return zv::Val();
					switchConditionArms.push(std::move(arm));
				}
				if (!alwaysMatchingCaseFound) {
					// a case that always matches leaves no value for the
					// cases below it and for the default case, like an
					// always-true elseif; the == verdict composed from the
					// subject's narrowed state and the case's result
					zv::Val subjectType = pt_expression_result_get_type_on_scope(condResult.raw(), caseScopeValue.raw(), false);
					if (UNEXPECTED(subjectType.isUndef())) return zv::Val();
					zv::Val caseType = pt_expression_result_get_type_on_scope(caseResult.raw(), caseScopeValue.raw(), false);
					if (UNEXPECTED(caseType.isUndef())) return zv::Val();
					zv::Val phpVersions = pt_type_call(Z_OBJ_P(caseScopeValue.raw()), PT_LC("getphpversion"), 0, NULL);
					if (UNEXPECTED(phpVersions.isUndef())) return zv::Val();
					zv::Val equalResult = pt_initializer_expr_type_resolver_resolve_equal_type(OBJ_PROP_NUM(self, slots::initializerExprTypeResolver), subjectType.raw(), caseType.raw(), phpVersions.raw());
					if (UNEXPECTED(equalResult.isUndef())) return zv::Val();
					zv::Val equalType = typeResultType(equalResult.raw());
					if (UNEXPECTED(equalType.isUndef())) return zv::Val();
					if (UNEXPECTED(Z_TYPE_P(equalType.raw()) != IS_OBJECT)) {
						zend_throw_error(NULL, "Call to a member function toBoolean() on %s", zend_zval_value_name(equalType.raw()));
						return zv::Val();
					}
					zv::Val equalBoolean = pt_type_call(Z_OBJ_P(equalType.raw()), PT_LC("toboolean"), 0, NULL);
					if (UNEXPECTED(equalBoolean.isUndef())) return zv::Val();
					if (UNEXPECTED(Z_TYPE_P(equalBoolean.raw()) != IS_OBJECT)) {
						zend_throw_error(NULL, "Call to a member function isTrue() on %s", zend_zval_value_name(equalBoolean.raw()));
						return zv::Val();
					}
					zend_long isTrue = pt_type_call_trinary(Z_OBJ_P(equalBoolean.raw()), PT_LC("istrue"), 0, NULL);
					if (UNEXPECTED(isTrue < 0)) return zv::Val();
					alwaysMatchingCaseFound = isTrue == PT_TRI_YES;
				}
				// a case only cases without statements fall through into, like
				// `case 'a': case 'b':`, is narrowed on the scope merged with
				// them: the same values as its own path once merged below, but
				// the subject keeps its type whole, like a benevolent union,
				// instead of losing to the merge what the falsey narrowing of
				// the cases above split off; below a case with statements, the
				// merge would lose what ties their variables together
				zv::Val caseNarrowingScope;
				if (!prevScope.isNull() && prevCasesHaveNoStatements) {
					caseNarrowingScope = pt_mutating_scope_merge_with(Z_OBJ_P(caseScopeValue.raw()), prevScope.raw());
					if (UNEXPECTED(caseNarrowingScope.isUndef())) return zv::Val();
				} else {
					caseNarrowingScope = zv::Val::copyOf(caseScopeValue.ref());
				}
				// the == narrowing composed from the subject's and the case's
				// results (what the walked synthetic delegates to); the walk is
				// the composition's miss seam
				zval *container = OBJ_PROP_NUM(self, slots::container);
				zv::Val helper = ptlh::containerGetByType(container, pt_swh_identical_narrowing_helper_class);
				if (UNEXPECTED(helper.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(helper.raw()) != IS_OBJECT)) {
					zend_throw_error(NULL, "Call to a member function specifyEqual() on %s", zend_zval_value_name(helper.raw()));
					return zv::Val();
				}
				zend_object *truthy = pt_type_specifier_context_create_truthy();
				if (UNEXPECTED(truthy == NULL)) return zv::Val();
				zval truthyContext;
				ZVAL_OBJ(&truthyContext, truthy);
				zv::Val caseEqualTypes = pt_identical_narrowing_helper_specify_equal(helper.raw(), nodeScopeResolver, subject, caseCond.raw(), condResult.raw(), caseResult.raw(), &truthyContext, caseNarrowingScope.raw(), NULL, NULL);
				if (UNEXPECTED(caseEqualTypes.isUndef())) return zv::Val();
				if (!caseEqualTypes.isNull()) {
					zv::Val rooted = pt_specified_types_set_root_expr(Z_OBJ_P(caseEqualTypes.raw()), condExpr.raw());
					if (UNEXPECTED(rooted.isUndef())) return zv::Val();
					branchScope = pt_mutating_scope_apply_specified_types(Z_OBJ_P(caseNarrowingScope.raw()), rooted.raw());
				} else {
					branchScope = pt_node_scope_resolver_narrow_scope_with_condition(nodeScopeResolver, caseNarrowingScope.raw(), condExpr.raw(), &truthyContext);
				}
				if (UNEXPECTED(branchScope.isUndef())) return zv::Val();
				zend_object *falsey = pt_type_specifier_context_create_falsey();
				if (UNEXPECTED(falsey == NULL)) return zv::Val();
				zval falseyContext;
				ZVAL_OBJ(&falseyContext, falsey);
				zv::Val otherCasesTypes = pt_mutating_scope_specify_types_of_new_world_handler_node(Z_OBJ_P(caseScopeValue.raw()), Z_OBJ_P(condExpr.raw()), &falseyContext);
				if (UNEXPECTED(otherCasesTypes.isUndef())) return zv::Val();
				zv::Val caseReads = pt_binary_op_handler_get_relatable_reads(caseCond.raw());
				if (UNEXPECTED(caseReads.isUndef())) return zv::Val();
				if (!caseReads.isNull() && zend_hash_num_elements(Z_ARRVAL_P(caseReads.raw())) == 0) {
					// nothing compares the subject with the constant of a case again
					zv::Val condKey = pt_type_call(Z_OBJ_P(caseScopeValue.raw()), PT_LC("getnodekey"), 1, condExpr.raw());
					if (UNEXPECTED(condKey.isUndef())) return zv::Val();
					otherCasesTypes = pt_specified_types_remove_expr(Z_OBJ_P(otherCasesTypes.raw()), Z_STR_P(condKey.raw()));
					if (UNEXPECTED(otherCasesTypes.isUndef())) return zv::Val();
				}
				scopeForBranches = pt_mutating_scope_apply_specified_types(Z_OBJ_P(caseScopeValue.raw()), otherCasesTypes.raw());
				if (UNEXPECTED(scopeForBranches.isUndef())) return zv::Val();
			} else {
				hasDefaultCase = true;
				branchScope = zv::Val::copyOf(scopeForBranches.ref());
			}

			branchScope = pt_mutating_scope_merge_with(Z_OBJ_P(branchScope.raw()), prevScope.raw());
			if (UNEXPECTED(branchScope.isUndef())) return zv::Val();
			zval *caseStmts = caseProperty(pt_swh_case_stmts_site, caseNode, PT_LC("stmts"));
			if (UNEXPECTED(caseStmts == NULL)) return zv::Val();
			zv::Val caseStmtsHold = zv::Val::copyOf(zv::Ref(caseStmts));
			/* the twin's processStmtNodesInternal() parameter types, for a
			 * hand-built case list's foreign element */
			{
				bool error = false;
				if (UNEXPECTED(!ptsh::isInstanceOf(caseNode, PT_CLASS_NODE, error))) {
					if (!error) {
						zend_type_error("PHPStan\\Analyser\\NodeScopeResolver::processStmtNodesInternal(): Argument #1 ($parentNode) must be of type PhpParser\\Node, %s given", zend_zval_value_name(caseNode));
					}
					return zv::Val();
				}
				if (UNEXPECTED(Z_TYPE_P(caseStmtsHold.raw()) != IS_ARRAY)) {
					zend_type_error("PHPStan\\Analyser\\NodeScopeResolver::processStmtNodesInternal(): Argument #2 ($stmts) must be of type array, %s given", zend_zval_value_name(caseStmtsHold.raw()));
					return zv::Val();
				}
			}
			zv::Val branchScopeResult = pt_node_scope_resolver_process_stmt_nodes_internal(nodeScopeResolver, caseNode, caseStmtsHold.raw(), branchScope.raw(), storage, nodeCallback, context);
			if (UNEXPECTED(branchScopeResult.isUndef())) return zv::Val();
			if (UNEXPECTED(!pushStatementDependencies(dependencies, branchScopeResult.raw()))) return zv::Val();
			{
				zval *caseCondNow = ptsh::readNodeProperty(pt_swh_case_cond_site, caseNode, PT_LC("cond"));
				if (UNEXPECTED(caseCondNow == NULL)) return zv::Val();
				zv::Val caseCondFlow = pt_variable_flow_builder_child(caseCondNow, storage);
				if (UNEXPECTED(caseCondFlow.isUndef())) return zv::Val();
				zv::Val branchFlowHold;
				zval *branchFlow = pt_internal_statement_result_variable_flow(branchScopeResult.raw(), branchFlowHold);
				if (UNEXPECTED(branchFlow == NULL)) return zv::Val();
				caseCondNow = ptsh::readNodeProperty(pt_swh_case_cond_site, caseNode, PT_LC("cond"));
				if (UNEXPECTED(caseCondNow == NULL)) return zv::Val();
				zv::Arr caseFlow = zv::Arr::create(3);
				caseFlow.push(std::move(caseCondFlow));
				caseFlow.push(zv::Ref(branchFlow));
				caseFlow.push(zv::Val::boolean(Z_TYPE_P(caseCondNow) == IS_NULL));
				caseFlows.push(zv::Val(std::move(caseFlow)));
			}
			{
				zv::Val hold;
				zval *resultScope = pt_internal_statement_result_scope(branchScopeResult.raw(), hold);
				if (UNEXPECTED(resultScope == NULL)) return zv::Val();
				branchScope = zv::Val::copyOf(zv::Ref(resultScope));
			}
			branchFinalScopeResult = pt_internal_statement_result_filter_out_loop_exit_points(branchScopeResult.raw());
			if (UNEXPECTED(branchFinalScopeResult.isUndef())) return zv::Val();
			if (!hasYield) {
				if (UNEXPECTED(!pt_internal_statement_result_has_yield(branchFinalScopeResult.raw(), hasYield))) return zv::Val();
			}
			{
				zv::Val breaks = ptlh::breakExitPoints(branchScopeResult.raw());
				if (UNEXPECTED(breaks.isUndef())) return zv::Val();
				for (auto breakEntry : zv::ArrRef(breaks.raw())) {
					alwaysTerminating = false;
					zv::Val hold;
					zval *breakScope = pt_internal_statement_exit_point_scope(breakEntry.value().deref().raw(), hold);
					if (UNEXPECTED(breakScope == NULL)) return zv::Val();
					if (UNEXPECTED(!ptlh::otherMergeWith(breakScope, finalScope))) return zv::Val();
				}
			}
			{
				zv::Val continues = ptlh::continueExitPoints(branchScopeResult.raw());
				if (UNEXPECTED(continues.isUndef())) return zv::Val();
				for (auto continueEntry : zv::ArrRef(continues.raw())) {
					zv::Val hold;
					zval *continueScope = pt_internal_statement_exit_point_scope(continueEntry.value().deref().raw(), hold);
					if (UNEXPECTED(continueScope == NULL)) return zv::Val();
					if (UNEXPECTED(!ptlh::otherMergeWith(continueScope, finalScope))) return zv::Val();
				}
			}
			{
				zv::Val outer = pt_internal_statement_result_exit_points_for_outer_loop(branchFinalScopeResult.raw());
				if (UNEXPECTED(outer.isUndef() || !ptlh::mergeInto(exitPointsForOuterLoop, outer.raw()))) return zv::Val();
			}
			{
				zv::Val hold;
				zval *more = pt_internal_statement_result_throw_points(branchFinalScopeResult.raw(), hold);
				if (UNEXPECTED(more == NULL || !ptlh::mergeInto(throwPoints, more))) return zv::Val();
			}
			{
				zv::Val hold;
				zval *more = pt_internal_statement_result_impure_points(branchFinalScopeResult.raw(), hold);
				if (UNEXPECTED(more == NULL || !ptlh::mergeInto(impurePoints, more))) return zv::Val();
			}
			bool branchAlwaysTerminating;
			if (UNEXPECTED(!pt_internal_statement_result_is_always_terminating(branchScopeResult.raw(), branchAlwaysTerminating))) return zv::Val();
			if (branchAlwaysTerminating) {
				bool finalAlwaysTerminating;
				if (UNEXPECTED(!pt_internal_statement_result_is_always_terminating(branchFinalScopeResult.raw(), finalAlwaysTerminating))) return zv::Val();
				alwaysTerminating = alwaysTerminating && finalAlwaysTerminating;
				prevScope = zv::Val::null();
				if (!finalAlwaysTerminating) {
					zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(branchScope.raw()), finalScope.raw());
					if (UNEXPECTED(merged.isUndef())) return zv::Val();
					finalScope = std::move(merged);
				}
			} else {
				zval *caseStmtsNow = caseProperty(pt_swh_case_stmts_site, caseNode, PT_LC("stmts"));
				if (UNEXPECTED(caseStmtsNow == NULL)) return zv::Val();
				ZVAL_DEREF(caseStmtsNow);
				bool caseHasNoStatements = Z_TYPE_P(caseStmtsNow) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(caseStmtsNow)) == 0;
				prevCasesHaveNoStatements = caseHasNoStatements && (prevScope.isNull() || prevCasesHaveNoStatements);
				prevScope = std::move(branchScope);
			}
		}

		// the Switch_ callback is deferred from processStmtNode(): it fires
		// after every case condition's walk stored its result, with the entry
		// scope, so rules pricing the case conditions answer from the storage
		if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(nodeScopeResolver, nodeCallback, stmt, entryScope, storage))) return zv::Val();

		if (zend_hash_num_elements(switchConditionArms.table()) > 0) {
			zval *subjectNow = ptsh::readNodeProperty(pt_swh_cond_site, stmt, PT_LC("cond"));
			if (UNEXPECTED(subjectNow == NULL)) return zv::Val();
			zv::Args nodeArgv{subjectNow, switchConditionArms.raw(), stmt};
			zv::Val conditionNode = pt_type_new(PT_CLASS_SWITCH_CONDITION_NODE, 3, nodeArgv);
			if (UNEXPECTED(conditionNode.isUndef())) return zv::Val();
			if (UNEXPECTED(!pt_node_scope_resolver_call_node_callback(nodeScopeResolver, nodeCallback, conditionNode.raw(), scope.raw(), storage))) return zv::Val();
		}

		// $scopeForBranches is the subject narrowed by "none of the cases
		// matched". The narrowing is tracked by the scope (getTypeOnScope's
		// authoritative read); only an untracked subject needs reprocessing there.
		zv::Val remainingCaseType;
		{
			bool answers;
			if (UNEXPECTED(!pt_expression_result_answers_on_scope(condResult.raw(), scopeForBranches.raw(), false, answers))) return zv::Val();
			if (answers) {
				remainingCaseType = pt_expression_result_get_type_on_scope(condResult.raw(), scopeForBranches.raw(), false);
			} else {
				zval *subjectNow = ptsh::readNodeProperty(pt_swh_cond_site, stmt, PT_LC("cond"));
				if (UNEXPECTED(subjectNow == NULL)) return zv::Val();
				zv::Val subjectNowHold = zv::Val::copyOf(zv::Ref(subjectNow));
				zv::Val freshStorage = pt_expression_result_storage_new();
				if (UNEXPECTED(freshStorage.isUndef())) return zv::Val();
				zv::Val onDemand = pt_node_scope_resolver_process_expr_on_demand(nodeScopeResolver, subjectNowHold.raw(), scopeForBranches.raw(), freshStorage.raw());
				if (UNEXPECTED(onDemand.isUndef())) return zv::Val();
				remainingCaseType = pt_expression_result_get_type(onDemand.raw());
			}
			if (UNEXPECTED(remainingCaseType.isUndef())) return zv::Val();
		}
		bool exhaustive = alwaysMatchingCaseFound || (Z_TYPE_P(remainingCaseType.raw()) == IS_OBJECT && instanceof_function(Z_OBJCE_P(remainingCaseType.raw()), pt_ce_never_type));

		if (!hasDefaultCase && !exhaustive) {
			alwaysTerminating = false;
		}

		if (!prevScope.isNull()) {
			zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(prevScope.raw()), finalScope.raw());
			if (UNEXPECTED(merged.isUndef())) return zv::Val();
			finalScope = std::move(merged);
			if (alwaysTerminating) {
				if (UNEXPECTED(!pt_internal_statement_result_is_always_terminating(branchFinalScopeResult.raw(), alwaysTerminating))) return zv::Val();
			}
		}

		if ((!hasDefaultCase && !exhaustive) || finalScope.isNull()) {
			zv::Val merged = pt_mutating_scope_merge_with(Z_OBJ_P(scopeForBranches.raw()), finalScope.raw());
			if (UNEXPECTED(merged.isUndef())) return zv::Val();
			finalScope = std::move(merged);
		}

		zv::Val condFlow = pt_expression_result_variable_flow(condResult.raw());
		if (UNEXPECTED(condFlow.isUndef())) return zv::Val();
		zv::Val variableFlow = pt_variable_flow_switch(condFlow.raw(), caseFlows.raw(), hasDefaultCase);
		if (UNEXPECTED(variableFlow.isUndef())) return zv::Val();
		zv::Val mergedDependencies = pt_dependencies_merge_list(dependencies.table());
		if (UNEXPECTED(mergedDependencies.isUndef())) return zv::Val();
		return pt_internal_statement_result_new(finalScope.raw(), hasYield, alwaysTerminating, exitPointsForOuterLoop.raw(), throwPoints.raw(), impurePoints.raw(), NULL, variableFlow.raw(), -1, mergedDependencies.raw());
	}

	/* the statement-handler entry (Engine.h) */
	static zv::Val processStmtEntry(zend_object *handler, zval *nodeScopeResolver, zval *stmt, zval *scope, zval *storage, zval *nodeCallback, zval *context)
	{
		return SwitchHandler(handler).processStmt(nodeScopeResolver, stmt, scope, storage, nodeCallback, context);
	}

private:
	zend_object *self;
};

} // namespace phpstanturbo

using phpstanturbo::SwitchHandler;

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_switch_handler)
{
	pt_swh_identical_narrowing_helper_class = zend_string_init_interned(PT_LC("PHPStan\\Analyser\\ExprHandler\\Helper\\IdenticalNarrowingHelper"), 1);

	reg::Class cls("PHPStan\\Analyser\\StmtHandler\\SwitchHandler");
	ptdecl::SwitchHandler::declareClass(cls);
	ptdecl::SwitchHandler::declareProperties(cls);

	cls.method<&SwitchHandler::supports, zp::Obj>(sigs::supports);

	/* the real parameter class name: the DI container autowires the
	 * service by reflecting the constructor */
	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *container, *initializerExprTypeResolver;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, container, initializerExprTypeResolver)) RETURN_THROWS();
		SwitchHandler(Z_OBJ_P(ZEND_THIS)).construct(container, initializerExprTypeResolver);
	});

	cls.method(sigs::processStmt, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *nodeScopeResolver, *stmt, *scope, *storage, *nodeCallback, *context;
		ZEND_PARSE_PARAMETERS_START(6, 6)
			Z_PARAM_OBJECT(nodeScopeResolver)
			Z_PARAM_OBJECT(stmt)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(storage)
			Z_PARAM_ZVAL(nodeCallback)
			Z_PARAM_OBJECT(context)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(SwitchHandler(Z_OBJ_P(ZEND_THIS)).processStmt(nodeScopeResolver, stmt, scope, storage, nodeCallback, context));
	});

	cls.shadow(&pt_ce_switch_handler);
	pt_stmt_handler_entry_register(&pt_ce_switch_handler, &SwitchHandler::processStmtEntry);
}

/* }}} */
