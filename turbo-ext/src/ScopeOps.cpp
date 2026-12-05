/*
 * PHPStanTurbo\ScopeOps — native implementations of MutatingScope's hottest
 * scope-table loops: merging, conditional-expression bookkeeping, expression
 * invalidation (including a native replacement for the NodeFinder-based AST
 * walk) and clone-based scope creation.
 *
 * The ScopeOps handle class below mirrors src/Analyser/ScopeOps.php method
 * for method, in the same order; where a body departs from the twin's shape
 * for performance the comment on the method says so. The PHP_METHOD functions
 * at the bottom are only the engine ABI glue (parameter parsing + delegation).
 * Declared as PHPStan\Analyser\ScopeOps itself at activation (final, like
 * the twin), so PHP code calls the methods through the shadowed name.
 */

#include "support.h"
#include "generated/ScopeOps.h"

namespace sigs = ptdecl::ScopeOps::sig;
#include "zv.h"
#include "TypeOps.h"
#include "TypeTraits.h"

#include <cstring>

/* ScopeOps::CONDITIONAL_EXPRESSION_GUARDS_LIMIT */
#define PT_SO_CONDITIONAL_EXPRESSION_GUARDS_LIMIT 4

static zend_class_entry *pt_ce_scope_ops;

/* the twin's private COMPOSITIONAL_VIRTUAL_KEY_PREFIXES (the list
 * keyMayHideSubExpressions() walks), a persistent list built once at module
 * startup */
static const pt_superglobal_name pt_so_compositional_virtual_key_prefixes[] = {
	{ PT_LC("__phpstanForeachValueByRef(") },
	{ PT_LC("__phpstanIntertwinedVariableByReference(") },
	{ PT_LC("__phpstanObjectAlias(") },
	{ PT_LC("__phpstanOffsetWriteBase(") },
	{ PT_LC("__phpstanPropertyInitialization(") },
	{ PT_LC("__phpstanRemembered(") },
};

/* {{{ scopeWith's cached property layout (owned by the request lifecycle) */

typedef struct {
	int32_t expression_types;
	int32_t native_expression_types;
	int32_t conditional_expressions;
	int32_t currently_assigned;
	int32_t currently_allowed_undefined;
	int32_t in_function_calls_stack;
	int32_t in_first_level_statement;
	int32_t after_extract_call;
	/* the per-instance memos to reset: every typed instance property with a
	 * declared default — the twin builds a new scope, where each of them
	 * starts at that default. A promoted property never has one (typed; the
	 * untyped promoted $nodeCallback's implicit null is why untyped ones do
	 * not count), and the constructor assigns only default-less $namespace */
	uint32_t memo_count;
	uint32_t *memo_offsets;
} pt_scope_offsets;

static HashTable pt_scope_offsets_cache;
static bool pt_scope_offsets_cache_inited = false;

static void pt_scope_offsets_free(zval *zv)
{
	pt_scope_offsets *off = (pt_scope_offsets *) Z_PTR_P(zv);
	if (off->memo_offsets != NULL) efree(off->memo_offsets);
	efree(off);
}

/* collects the memo slots of ce (see pt_scope_offsets::memo_offsets) — every
 * declaring class of the chain, so a parent's private memos count too */
static void pt_scope_offsets_collect_memos(zend_class_entry *ce, pt_scope_offsets *off)
{
	off->memo_count = 0;
	off->memo_offsets = PT_CE(ce, default_properties_count) > 0
		? (uint32_t *) safe_emalloc((size_t) PT_CE(ce, default_properties_count), sizeof(uint32_t), 0)
		: NULL;
	for (zend_class_entry *declaring = ce; declaring != NULL; declaring = declaring->parent) {
		for (auto entry : zv::TableRef(&PT_CE(declaring, properties_info))) {
			zend_property_info *info = (zend_property_info *) Z_PTR_P(entry.value().raw());
			if (info->ce != declaring || (info->flags & ZEND_ACC_STATIC) != 0 || !ZEND_TYPE_IS_SET(info->type)) continue;
			if (Z_TYPE(CE_DEFAULT_PROPERTIES_TABLE(ce)[OBJ_PROP_TO_NUM(info->offset)]) == IS_UNDEF) continue;
			bool seen = false;
			for (uint32_t i = 0; i < off->memo_count; i++) {
				if (off->memo_offsets[i] == info->offset) {
					seen = true;
					break;
				}
			}
			if (!seen && off->memo_count < (uint32_t) PT_CE(ce, default_properties_count)) off->memo_offsets[off->memo_count++] = info->offset;
		}
	}
}

static pt_scope_offsets *pt_scope_offsets_for(zend_class_entry *ce)
{
	pt_scope_offsets *off;

	if (!pt_scope_offsets_cache_inited) {
		zend_hash_init(&pt_scope_offsets_cache, 4, NULL, pt_scope_offsets_free, 0);
		pt_scope_offsets_cache_inited = true;
	}
	off = (pt_scope_offsets *) zend_hash_find_ptr(&pt_scope_offsets_cache, ce->name);
	if (EXPECTED(off != NULL)) return off;

	off = (pt_scope_offsets *) emalloc(sizeof(pt_scope_offsets));
	off->expression_types = pt_instance_prop_offset(ce, "expressionTypes", sizeof("expressionTypes") - 1);
	off->native_expression_types = pt_instance_prop_offset(ce, "nativeExpressionTypes", sizeof("nativeExpressionTypes") - 1);
	off->conditional_expressions = pt_instance_prop_offset(ce, "conditionalExpressions", sizeof("conditionalExpressions") - 1);
	off->currently_assigned = pt_instance_prop_offset(ce, "currentlyAssignedExpressions", sizeof("currentlyAssignedExpressions") - 1);
	off->currently_allowed_undefined = pt_instance_prop_offset(ce, "currentlyAllowedUndefinedExpressions", sizeof("currentlyAllowedUndefinedExpressions") - 1);
	off->in_function_calls_stack = pt_instance_prop_offset(ce, "inFunctionCallsStack", sizeof("inFunctionCallsStack") - 1);
	off->in_first_level_statement = pt_instance_prop_offset(ce, "inFirstLevelStatement", sizeof("inFirstLevelStatement") - 1);
	off->after_extract_call = pt_instance_prop_offset(ce, "afterExtractCall", sizeof("afterExtractCall") - 1);
	pt_scope_offsets_collect_memos(ce, off);

	zend_hash_add_ptr(&pt_scope_offsets_cache, ce->name, off);
	return off;
}

/* }}} */

namespace phpstanturbo {

/*
 * Mirrors PHPStan\Analyser\ScopeOps. Methods returning zv::Val use UNDEF to
 * signal a pending exception; a legitimate PHP null is zv::Val::null().
 */
class ScopeOps
{
public:
	/* Mirrors ScopeOps::nodeKey() (pt_node_key carries the key caching). */
	static zv::Val nodeKey(zend_object *node, zval *exprPrinter)
	{
		zend_string *key = pt_node_key(node, exprPrinter);
		if (UNEXPECTED(key == NULL)) return zv::Val();
		return zv::Val::adoptString(key);
	}

	/*
	 * Mirrors ScopeOps::getTypeFromCache(). *keyOut receives the computed key
	 * (owned by the caller) on both hit and miss, like the twin's
	 * unconditional `$key = ...` assignment; it stays NULL only when an
	 * exception is pending. A stored null counts as a miss — the twin's
	 * `?? null` cannot distinguish it from an absent entry either.
	 */
	static zv::Val getTypeFromCache(zval *scope, zend_object *node, zend_string **keyOut)
	{
		*keyOut = NULL;

		zval *exprPrinter = pt_mutating_scope_expr_printer(scope);
		if (UNEXPECTED(exprPrinter == NULL)) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(exprPrinter) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: exprPrinter is not an object");
			return zv::Val();
		}

		zv::Str key = zv::Str::adopt(pt_node_key(node, exprPrinter));
		if (UNEXPECTED(key.isNull())) return zv::Val();

		zval *table = scopeProp(scope, "resolvedTypes", sizeof("resolvedTypes") - 1);
		if (UNEXPECTED(table == NULL)) return zv::Val();
		if (EXPECTED(Z_TYPE_P(table) == IS_ARRAY)) {
			zval *found = zend_symtable_find(Z_ARRVAL_P(table), key.get());
			if (found != NULL && Z_TYPE_P(found) != IS_NULL) {
				zv::Val result = zv::Val::copyOf(zv::Ref(found));
				*keyOut = key.take();
				return result;
			}
		}

		*keyOut = key.take();
		return zv::Val::null();
	}

	/*
	 * Mirrors ScopeOps::expressionTypeByKey(): for non-Variable/Closure/
	 * ArrowFunction nodes whose entry in expressionTypes has certainty Yes,
	 * returns the tracked type; null otherwise.
	 */
	static zv::Val expressionTypeByKey(zval *scope, zend_object *node, zend_string *exprString)
	{
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *closureCe = pt_class(PT_CLASS_CLOSURE_EXPR);
		zend_class_entry *arrowFunctionCe = pt_class(PT_CLASS_ARROW_FUNCTION);
		if (UNEXPECTED(variableCe == NULL || closureCe == NULL || arrowFunctionCe == NULL)) return zv::Val();

		if (instanceof_function(node->ce, variableCe)
			|| instanceof_function(node->ce, closureCe)
			|| instanceof_function(node->ce, arrowFunctionCe)) {
			return zv::Val::null();
		}

		zval *table = scopeArrayProp(scope, "expressionTypes", sizeof("expressionTypes") - 1);
		if (UNEXPECTED(table == NULL)) return zv::Val();
		zval *found = zend_symtable_find(Z_ARRVAL_P(table), exprString);
		if (found == NULL) return zv::Val::null();
		zv::Ref holder = zv::Ref(found).deref();
		if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
		if (pt_holder_certainty_value(holder.asObject()) != PT_TRI_YES) return zv::Val::null();
		return zv::Val::copyOf(zv::ObjRef(holder.asObject()).propAt(PT_ETH_PROP_TYPE));
	}

	/* Mirrors ScopeOps::hasExpressionType(). */
	static zv::Val hasExpressionType(zval *scope, zend_object *node, zval *exprPrinter)
	{
		pt_node_class_info *info = pt_get_node_class_info(node->ce);
		if (UNEXPECTED(info == NULL)) return zv::Val();
		if (info->is_variable && info->name_offset >= 0) {
			zv::Ref name = zv::ObjRef(node).propAtOffset((uint32_t) info->name_offset).deref();
			if (name.isString()) return hasVariableType(scope, name.asString());
		}

		zval *table = scopeArrayProp(scope, "expressionTypes", sizeof("expressionTypes") - 1);
		if (UNEXPECTED(table == NULL)) return zv::Val();

		/* A key the node has never been printed for costs a trip through the
		 * PHP pretty printer, and most such asks answer No. When the table
		 * holds no expression of the node's print kind, no key in it can equal
		 * the node's - a printed key determines its kind: PHP syntax its node
		 * class (a short list, printed like an array, shares the array's
		 * kind, see pt_node_print_kind()) and every virtual node its own
		 * __phpstan marker - so the answer is No without printing. The twin
		 * prints here; only the printer's cache attribute is left unset. */
		pt_init_strs();
		zval *cachedKey = pt_node_attribute(node, pt_str_cache_printer);
		if (cachedKey == NULL || Z_TYPE_P(cachedKey) != IS_STRING) {
			uint32_t kind = pt_node_print_kind(node);
			if (UNEXPECTED(kind == 0)) return zv::Val();
			bool present = false;
			for (auto entry : zv::ArrRef(table)) {
				zval *holder = entry.value().deref().raw();
				if (UNEXPECTED(Z_TYPE_P(holder) != IS_OBJECT)) {
					present = true;
					break;
				}
				zval *expr = OBJ_PROP_NUM(Z_OBJ_P(holder), PT_ETH_PROP_EXPR);
				ZVAL_DEREF(expr);
				if (UNEXPECTED(Z_TYPE_P(expr) != IS_OBJECT)) {
					present = true;
					break;
				}
				uint32_t entryKind = pt_node_print_kind(Z_OBJ_P(expr));
				if (UNEXPECTED(entryKind == 0)) return zv::Val();
				if (entryKind == kind) {
					present = true;
					break;
				}
			}
			if (!present) return trinarySingleton(PT_TRI_NO);
		}

		zv::Str key = zv::Str::adopt(pt_node_key(node, exprPrinter));
		if (UNEXPECTED(key.isNull())) return zv::Val();
		zval *found = zend_symtable_find(Z_ARRVAL_P(table), key.get());
		if (found == NULL) return trinarySingleton(PT_TRI_NO);
		zv::Ref holder = zv::Ref(found).deref();
		if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
		return zv::Val::copyOf(zv::ObjRef(holder.asObject()).propAt(PT_ETH_PROP_CERTAINTY));
	}

	/* Mirrors ScopeOps::hasVariableType(). */
	static zv::Val hasVariableType(zval *scope, zend_string *variableName)
	{
		if (pt_is_superglobal_name(variableName)) return trinarySingleton(PT_TRI_YES);

		zval *table = scopeProp(scope, "expressionTypes", sizeof("expressionTypes") - 1);
		if (UNEXPECTED(table == NULL)) return zv::Val();
		if (EXPECTED(Z_TYPE_P(table) == IS_ARRAY)) {
			zv::Str varKey = dollarPrefixed(variableName);
			zval *found = zend_hash_find(Z_ARRVAL_P(table), varKey.get());
			if (found != NULL) {
				zv::Ref holder = zv::Ref(found).deref();
				if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
				return zv::Val::copyOf(zv::ObjRef(holder.asObject()).propAt(PT_ETH_PROP_CERTAINTY));
			}
		}

		bool canExist;
		if (UNEXPECTED(!pt_call_scope_bool(scope, "cananyvariableexist", sizeof("cananyvariableexist") - 1, 0, NULL, &canExist))) return zv::Val();
		return trinarySingleton(canExist ? PT_TRI_MAYBE : PT_TRI_NO);
	}

	/*
	 * Mirrors ScopeOps::scopeWith(), but natively: the hot MutatingScope
	 * operations end in $this->scopeFactory->create() with ~30 arguments
	 * where only the expression tables and a couple of flags differ from the
	 * current scope. Cloning the scope and overwriting exactly those
	 * properties produces an identical object (the constructor is pure
	 * property promotion) while skipping the factory call, 30-argument
	 * dispatch and re-verification. Per-instance memo properties are reset
	 * to their fresh-constructor defaults.
	 */
	static zv::Val scopeWith(
		zval *scope,
		HashTable *expressionTypes,
		HashTable *nativeExpressionTypes,
		HashTable *conditionalExpressions,
		HashTable *currentlyAssignedExpressions,
		HashTable *currentlyAllowedUndefinedExpressions,
		HashTable *inFunctionCallsStack,
		bool inFirstLevelStatement,
		bool afterExtractCall)
	{
		pt_scope_offsets *off = pt_scope_offsets_for(Z_OBJCE_P(scope));
		if (UNEXPECTED(off->expression_types < 0 || off->native_expression_types < 0
			|| off->conditional_expressions < 0 || off->currently_assigned < 0
			|| off->currently_allowed_undefined < 0 || off->in_function_calls_stack < 0
			|| off->in_first_level_statement < 0 || off->after_extract_call < 0)) {
			zend_throw_error(NULL, "phpstan_turbo: scope property layout mismatch");
			return zv::Val();
		}

		zend_object *clone = zend_objects_clone_obj(Z_OBJ_P(scope));
		if (UNEXPECTED(EG(exception))) return zv::Val();
		zv::ObjRef cloneObj(clone);

		setTableProp(cloneObj, off->expression_types, expressionTypes);
		setTableProp(cloneObj, off->native_expression_types, nativeExpressionTypes);
		setTableProp(cloneObj, off->conditional_expressions, conditionalExpressions);
		setTableProp(cloneObj, off->currently_assigned, currentlyAssignedExpressions);
		setTableProp(cloneObj, off->currently_allowed_undefined, currentlyAllowedUndefinedExpressions);
		setTableProp(cloneObj, off->in_function_calls_stack, inFunctionCallsStack);
		cloneObj.propAtOffset((uint32_t) off->in_first_level_statement).assign(zv::Val::boolean(inFirstLevelStatement));
		cloneObj.propAtOffset((uint32_t) off->after_extract_call).assign(zv::Val::boolean(afterExtractCall));

		/* fresh-constructor defaults for per-instance memos */
		zval *defaults = CE_DEFAULT_PROPERTIES_TABLE(Z_OBJCE_P(scope));
		for (uint32_t i = 0; i < off->memo_count; i++) {
			uint32_t offset = off->memo_offsets[i];
			/* the engine's own default-property copy (a persistent default is duplicated) */
			zval fresh;
			ZVAL_COPY_OR_DUP(&fresh, &defaults[OBJ_PROP_TO_NUM(offset)]);
			cloneObj.propAtOffset(offset).assign(zv::Val::adopt(fresh));
		}

		zval out;
		ZVAL_OBJ(&out, clone);
		return zv::Val::adopt(out);
	}

	/*
	 * Mirrors ScopeOps::mergeVariableHolders(). differing (nullable) receives
	 * a true marker for every key that is not one shared holder on both sides
	 * — the twin's &$differingKeys out-parameter.
	 */
	static zv::Val mergeVariableHolders(zv::TableRef ours, zv::TableRef theirs, HashTable *differing)
	{
		zv::Arr merged = zv::Arr::create(ours.size());
		if (UNEXPECTED(!mergeVariableHoldersInto(merged, ours, theirs, differing))) return zv::Val();
		return zv::Val(std::move(merged));
	}

	/* Mirrors ScopeOps::finishMerge(). Returns [filteredMerged, mergedNative]. */
	static zv::Val finishMerge(zv::TableRef merged, zv::TableRef oursExpr, zv::TableRef theirsExpr, zv::TableRef oursNative, zv::TableRef theirsNative)
	{
		zv::Arr filteredMerged;
		if (UNEXPECTED(!filterHolders(merged, filteredMerged))) return zv::Val();

		zv::Arr oursNativeRemaining = zv::Arr::adoptTable(zend_array_dup(oursNative.table()));
		zv::Arr theirsNativeRemaining = zv::Arr::adoptTable(zend_array_dup(theirsNative.table()));
		zv::Arr mergedNative = zv::Arr::create(0);

		for (auto entry : oursNative) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong idx = entry.indexKey();
			zv::Ref holder = entry.value().deref();

			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();

			zval *theirNativeSlot = pt_ht_find(theirsNative.table(), key, idx);
			if (theirNativeSlot == NULL) continue;
			zval *ourExprSlot = pt_ht_find(oursExpr.table(), key, idx);
			if (ourExprSlot == NULL) continue;
			zval *theirExprSlot = pt_ht_find(theirsExpr.table(), key, idx);
			if (theirExprSlot == NULL) continue;

			bool equal;
			{
				zv::Ref ourExprHolder = zv::Ref(ourExprSlot).deref();
				if (UNEXPECTED(!pt_check_holder(ourExprHolder.raw()))) return zv::Val();
				if (UNEXPECTED(!pt_holder_equals(holder.raw(), ourExprHolder.raw(), &equal))) return zv::Val();
			}
			if (!equal) continue;
			{
				zv::Ref theirNativeHolder = zv::Ref(theirNativeSlot).deref();
				zv::Ref theirExprHolder = zv::Ref(theirExprSlot).deref();
				if (UNEXPECTED(!pt_check_holder(theirNativeHolder.raw())) || UNEXPECTED(!pt_check_holder(theirExprHolder.raw()))) return zv::Val();
				if (UNEXPECTED(!pt_holder_equals(theirNativeHolder.raw(), theirExprHolder.raw(), &equal))) return zv::Val();
			}
			if (!equal) continue;

			zval *mergedHolder = pt_ht_find(filteredMerged.table(), key, idx);
			if (mergedHolder == NULL) continue;

			tableUpdateCopy(mergedNative.table(), key, idx, zv::Ref(mergedHolder));
			pt_ht_del(oursNativeRemaining.table(), key, idx);
			pt_ht_del(theirsNativeRemaining.table(), key, idx);
		}

		/* mergedNative += filter(mergeVariableHolders(oursRemaining, theirsRemaining)) */
		{
			zv::Val remainingMerged = mergeVariableHolders(zv::TableRef(oursNativeRemaining.table()), zv::TableRef(theirsNativeRemaining.table()), NULL);
			if (UNEXPECTED(remainingMerged.isUndef())) return zv::Val();
			zv::Arr remainingFiltered;
			if (UNEXPECTED(!filterHolders(zv::TableRef(Z_ARRVAL_P(remainingMerged.raw())), remainingFiltered))) return zv::Val();
			for (auto entry : zv::ArrRef(remainingFiltered.raw())) {
				tableUpdateCopy(mergedNative.table(), entry.stringKeyOrNull(), entry.indexKey(), entry.value());
			}
		}

		zv::Arr result = zv::Arr::create(2);
		result.push(std::move(filteredMerged));
		result.push(std::move(mergedNative));
		return zv::Val(std::move(result));
	}

	/* Mirrors ScopeOps::intersectConditionalExpressions(). */
	static zv::Val intersectConditionalExpressions(zv::TableRef ours, zv::TableRef theirs)
	{
		zv::Arr result = zv::Arr::create(0);

		for (auto entry : ours) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong idx = entry.indexKey();

			zval *otherHoldersSlot = pt_ht_find(theirs.table(), key, idx);
			if (otherHoldersSlot == NULL) continue;
			zv::Ref holders = entry.value().deref();
			zv::Ref otherHolders = zv::Ref(otherHoldersSlot).deref();
			if (!holders.isArray() || !otherHolders.isArray()) continue;
			HashTable *otherTable = otherHolders.asArrayTable();

			zv::Arr intersected; /* stays UNDEF until the first shared holder */
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				zend_string *holderKey = holderEntry.stringKeyOrNull();
				zend_ulong holderIdx = holderEntry.indexKey();
				if (!pt_ht_exists(otherTable, holderKey, holderIdx)) continue;
				if (intersected.isUndef()) {
					intersected = zv::Arr::create(0);
				}
				tableAddNewCopy(intersected.table(), holderKey, holderIdx, holderEntry.value());
			}

			if (intersected.isUndef()) continue;
			tableAddNew(result.table(), key, idx, std::move(intersected));
		}

		return zv::Val(std::move(result));
	}

	/* Mirrors ScopeOps::canBeUndefined(). Returns false with an exception set
	 * when the node class info cannot be resolved. */
	static bool canBeUndefined(zend_object *expr, bool *out)
	{
		pt_node_class_info *info = pt_get_node_class_info(expr->ce);
		if (UNEXPECTED(info == NULL)) return false;
		*out = info->is_variable
			&& info->name_offset >= 0
			&& zv::ObjRef(expr).propAtOffset((uint32_t) info->name_offset).deref().isString();
		return true;
	}

	/*
	 * Mirrors ScopeOps::conjoinBranchGuards(): keeps the holders only one
	 * branch of a merge has, each with guards only that branch satisfies as
	 * additional conditions. The input is duplicated only on the first
	 * holder added.
	 */
	static zv::Val conjoinBranchGuards(zv::TableRef conditional, zv::TableRef branchConditional, zv::TableRef otherConditional, zv::TableRef branchTypes, zv::TableRef otherTypes, zv::TableRef mergedTypes, zv::TableRef differingKeys)
	{
		zv::Arr result; /* stays UNDEF until the first holder is added */
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(variableCe == NULL)) return zv::Val();
		bool hasLiftable = false;
		for (auto exprEntry : branchConditional) {
			zv::Ref holders = exprEntry.value().deref();
			if (UNEXPECTED(!holders.isArray())) continue;
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				if (hasConditional(conditional.table(), exprEntry.stringKeyOrNull(), exprEntry.indexKey(), holderEntry.stringKeyOrNull(), holderEntry.indexKey())) continue;
				zv::Ref holder = holderEntry.value().deref();
				if (UNEXPECTED(!holder.instanceOf(pt_ce_cond_expr_holder))) {
					zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
					return zv::Val();
				}
				zv::Ref typeHolder = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER).deref();
				if (UNEXPECTED(!pt_check_holder(typeHolder.raw()))) return zv::Val();
				if (instanceof_function(holderExpr(typeHolder)->ce, variableCe)) {
					hasLiftable = true;
					break;
				}
			}
			if (hasLiftable) break;
		}

		/* a single guard usually tells the branches apart at once; scanning
		 * the other branch's holders for a guard set is the costly step */
		zv::Val branchGuards = createBranchGuards(branchTypes, otherTypes, differingKeys);
		if (UNEXPECTED(branchGuards.isUndef())) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(branchGuards.raw())) == 0) {
			branchGuards = createBranchGuardSet(branchTypes, otherConditional, differingKeys);
			if (UNEXPECTED(branchGuards.isUndef())) return zv::Val();
			for (auto setEntry : zv::ArrRef(branchGuards.raw())) {
				zv::Ref guardSet = setEntry.value().deref();
				for (auto diffEntry : differingKeys) {
					zend_string *key = diffEntry.stringKeyOrNull();
					zend_ulong idx = diffEntry.indexKey();
					/* the set already narrows its own expressions */
					if (pt_ht_exists(guardSet.asArrayTable(), key, idx)) continue;
					zv::Val typeHolder;
					zval *branchSlot = pt_ht_find(branchTypes.table(), key, idx);
					if (branchSlot != NULL) {
						typeHolder = zv::Val::copyOf(zv::Ref(branchSlot).deref());
					} else {
						zval *mergedSlot = pt_ht_find(mergedTypes.table(), key, idx);
						if (mergedSlot == NULL) continue;
						zv::Ref mergedHolder = zv::Ref(mergedSlot).deref();
						if (UNEXPECTED(!pt_check_holder(mergedHolder.raw()))) return zv::Val();
						bool undefinable;
						if (UNEXPECTED(!canBeUndefined(holderExpr(mergedHolder), &undefinable))) return zv::Val();
						if (!undefinable) continue;
						typeHolder = createNoErrorHolder(zv::ObjRef(mergedHolder.asObject()).propAt(PT_ETH_PROP_EXPR).raw());
						if (UNEXPECTED(typeHolder.isUndef())) return zv::Val();
					}
					if (UNEXPECTED(!putConditional(result, conditional, key, idx, zv::Arr::copyOfTable(guardSet.asArrayTable()), typeHolder.ref()))) return zv::Val();
				}
			}
		}

		if (!hasLiftable || zend_hash_num_elements(Z_ARRVAL_P(branchGuards.raw())) == 0) {
			if (!result.isUndef()) return zv::Val(std::move(result));
			return zv::Arr::copyOfTable(conditional.table());
		}
		for (auto exprEntry : branchConditional) {
			zend_string *exprKey = exprEntry.stringKeyOrNull();
			zend_ulong exprIdx = exprEntry.indexKey();
			zv::Ref holders = exprEntry.value().deref();
			if (UNEXPECTED(!holders.isArray())) continue;
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				/* already kept, by the intersection or the rescues before */
				if (hasConditional(result.isUndef() ? conditional.table() : result.table(), exprKey, exprIdx, holderEntry.stringKeyOrNull(), holderEntry.indexKey())) continue;
				zv::Ref holder = holderEntry.value().deref();
				if (UNEXPECTED(!holder.instanceOf(pt_ce_cond_expr_holder))) {
					zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
					return zv::Val();
				}
				zv::Ref typeHolder = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER).deref();
				if (UNEXPECTED(!pt_check_holder(typeHolder.raw()))) return zv::Val();
				/* holders about other expressions are many and seldom matched
				 * with more guards - not worth their cost */
				if (!instanceof_function(holderExpr(typeHolder)->ce, variableCe)) continue;

				/* a consequent the branch's own state of the target contradicts
				 * means the guards cannot hold in the branch - the holder tells
				 * nothing about its paths */
				zval *branchTargetSlot = pt_ht_find(branchTypes.table(), exprKey, exprIdx);
				if (branchTargetSlot != NULL) {
					zv::Ref branchTargetHolder = zv::Ref(branchTargetSlot).deref();
					if (UNEXPECTED(!pt_check_holder(branchTargetHolder.raw()))) return zv::Val();
					bool contradicts;
					if (pt_holder_certainty_value(typeHolder.asObject()) == PT_TRI_NO) {
						contradicts = pt_holder_certainty_value(branchTargetHolder.asObject()) == PT_TRI_YES;
					} else {
						zend_long superTypeOf;
						if (UNEXPECTED(!isSuperTypeOfValue(holderType(typeHolder), holderType(branchTargetHolder), &superTypeOf))) return zv::Val();
						contradicts = superTypeOf == PT_TRI_NO;
					}
					if (contradicts) continue;
				}

				zv::Ref guards = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS).deref();
				if (UNEXPECTED(!guards.isArray())) continue;
				/* matches only in unreachable code, where it would decide what
				 * is reported there */
				bool hasNeverGuard = false;
				for (auto guardEntry : zv::TableRef(guards.asArrayTable())) {
					zv::Ref guardHolder = guardEntry.value().deref();
					if (UNEXPECTED(!pt_check_holder(guardHolder.raw()))) return zv::Val();
					if (zv::Ref(holderType(guardHolder)).instanceOf(pt_ce_never_type)) {
						hasNeverGuard = true;
						break;
					}
				}
				if (hasNeverGuard) continue;

				uint32_t guardCount = zend_hash_num_elements(guards.asArrayTable());
				for (auto setEntry : zv::ArrRef(branchGuards.raw())) {
					HashTable *guardSet = Z_ARRVAL_P(setEntry.value().deref().raw());
					/* each merge a holder survives this way adds guards - past
					 * the limit it is dropped */
					if (guardCount + zend_hash_num_elements(guardSet) > PT_SO_CONDITIONAL_EXPRESSION_GUARDS_LIMIT) continue;
					/* a guard on the target narrows it already */
					if (pt_ht_exists(guardSet, exprKey, exprIdx)) continue;
					/* a guard replacing the holder's own guard on the same
					 * expression would widen it */
					bool sharesGuard = false;
					for (auto setGuardEntry : zv::TableRef(guardSet)) {
						if (pt_ht_exists(guards.asArrayTable(), setGuardEntry.stringKeyOrNull(), setGuardEntry.indexKey())) {
							sharesGuard = true;
							break;
						}
					}
					if (sharesGuard) continue;

					/* $guards + $guardSet: the keys are disjoint */
					zv::Arr conjoinedGuards = zv::Arr::adoptTable(zend_array_dup(guards.asArrayTable()));
					for (auto setGuardEntry : zv::TableRef(guardSet)) {
						tableAddNewCopy(conjoinedGuards.table(), setGuardEntry.stringKeyOrNull(), setGuardEntry.indexKey(), setGuardEntry.value().deref());
					}
					if (UNEXPECTED(!putConditional(result, conditional, exprKey, exprIdx, std::move(conjoinedGuards), typeHolder))) return zv::Val();
				}
			}
		}

		if (!result.isUndef()) return zv::Val(std::move(result));
		return zv::Arr::copyOfTable(conditional.table());
	}

	/*
	 * Mirrors ScopeOps::createBranchGuards(): an expression with a type the
	 * other branch cannot produce, narrowed to that type - a variable when
	 * there is one. Returns a list of at most one guard set.
	 */
	static zv::Val createBranchGuards(zv::TableRef branchTypes, zv::TableRef otherTypes, zv::TableRef differingKeys)
	{
		zend_class_entry *virtualNodeCe = pt_class(PT_CLASS_VIRTUAL_NODE);
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		if (UNEXPECTED(virtualNodeCe == NULL || variableCe == NULL)) return zv::Val();

		/* the variables first, then the other expressions, each in the
		 * differing keys' order */
		for (int variablesPass = 1; variablesPass >= 0; variablesPass--) {
			for (auto diffEntry : differingKeys) {
				zend_string *key = diffEntry.stringKeyOrNull();
				zend_ulong idx = diffEntry.indexKey();
				zval *branchSlot = pt_ht_find(branchTypes.table(), key, idx);
				if (branchSlot == NULL) continue;
				zval *otherSlot = pt_ht_find(otherTypes.table(), key, idx);
				if (otherSlot == NULL) continue;
				zv::Ref branchHolder = zv::Ref(branchSlot).deref();
				if (UNEXPECTED(!pt_check_holder(branchHolder.raw()))) return zv::Val();
				zend_object *expr = holderExpr(branchHolder);
				/* no condition narrows it */
				if (instanceof_function(expr->ce, virtualNodeCe)) continue;
				if (instanceof_function(expr->ce, variableCe) != (variablesPass == 1)) continue;

				zv::Ref otherHolder = zv::Ref(otherSlot).deref();
				if (UNEXPECTED(!pt_check_holder(otherHolder.raw()))) return zv::Val();
				zval *otherType = holderType(otherHolder);
				zv::Val remainder = createGuardType(holderType(branchHolder), otherType);
				if (UNEXPECTED(remainder.isUndef())) return zv::Val();
				/* createGuardType() keeps the whole branch type when the
				 * difference is not representable - only a remainder the other
				 * branch cannot produce tells them apart */
				zend_long superTypeOf;
				if (UNEXPECTED(!isSuperTypeOfValue(otherType, remainder.raw(), &superTypeOf))) return zv::Val();
				if (superTypeOf != PT_TRI_NO) continue;

				/* one guard keeps the holders from multiplying with every merge */
				zval guard;
				pt_holder_create(&guard, zv::ObjRef(branchHolder.asObject()).propAt(PT_ETH_PROP_EXPR).raw(), remainder.raw(), PT_TRI_YES);
				zv::Arr guardSet = zv::Arr::create(1);
				pt_ht_add_new(guardSet.table(), key, idx, &guard);
				zv::Arr sets = zv::Arr::create(1);
				sets.push(std::move(guardSet));
				return zv::Val(std::move(sets));
			}
		}

		return zv::Val(zv::Arr::create(0));
	}

	/*
	 * Mirrors ScopeOps::createBranchGuardSet(): the branch's types of the
	 * guards and the target of an other-branch holder whose consequent the
	 * branch's type of that target contradicts. Returns a list of at most one
	 * guard set.
	 */
	static zv::Val createBranchGuardSet(zv::TableRef branchTypes, zv::TableRef otherConditional, zv::TableRef differingKeys)
	{
		for (auto targetEntry : otherConditional) {
			zend_string *targetKey = targetEntry.stringKeyOrNull();
			zend_ulong targetIdx = targetEntry.indexKey();
			if (!pt_ht_exists(differingKeys.table(), targetKey, targetIdx)) continue;
			zval *branchTargetSlot = pt_ht_find(branchTypes.table(), targetKey, targetIdx);
			if (branchTargetSlot == NULL) continue;
			zv::Ref branchTargetHolder = zv::Ref(branchTargetSlot).deref();
			if (UNEXPECTED(!pt_check_holder(branchTargetHolder.raw()))) return zv::Val();
			zval *branchTargetType = holderType(branchTargetHolder);

			zv::Ref holders = targetEntry.value().deref();
			if (UNEXPECTED(!holders.isArray())) continue;
			for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
				zv::Ref holder = holderEntry.value().deref();
				if (UNEXPECTED(!holder.instanceOf(pt_ce_cond_expr_holder))) {
					zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
					return zv::Val();
				}
				zv::Ref guards = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS).deref();
				if (UNEXPECTED(!guards.isArray())) continue;
				/* the cheap lookups before comparing any types */
				bool guardsDiffer = true;
				for (auto guardEntry : zv::TableRef(guards.asArrayTable())) {
					if (!pt_ht_exists(differingKeys.table(), guardEntry.stringKeyOrNull(), guardEntry.indexKey())
						|| !pt_ht_exists(branchTypes.table(), guardEntry.stringKeyOrNull(), guardEntry.indexKey())) {
						guardsDiffer = false;
						break;
					}
				}
				if (!guardsDiffer) continue;

				zv::Ref typeHolder = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER).deref();
				if (UNEXPECTED(!pt_check_holder(typeHolder.raw()))) return zv::Val();
				/* the consequent holds on the other branch, so the branch's
				 * type of the target must contradict it */
				if (pt_holder_certainty_value(typeHolder.asObject()) != PT_TRI_NO) {
					zend_long contradicts;
					if (UNEXPECTED(!isSuperTypeOfValue(holderType(typeHolder), branchTargetType, &contradicts))) return zv::Val();
					if (contradicts != PT_TRI_NO) continue;
				}

				zv::Arr guardSet = zv::Arr::create(zend_hash_num_elements(guards.asArrayTable()) + 1);
				bool guardsHold = true;
				for (auto guardEntry : zv::TableRef(guards.asArrayTable())) {
					zv::Ref guardHolder = guardEntry.value().deref();
					zv::Ref branchGuardHolder = zv::Ref(pt_ht_find(branchTypes.table(), guardEntry.stringKeyOrNull(), guardEntry.indexKey())).deref();
					if (UNEXPECTED(!pt_check_holder(guardHolder.raw()) || !pt_check_holder(branchGuardHolder.raw()))) return zv::Val();
					/* the guards must hold on every other-branch path the set
					 * matches, for the consequent to rule them out */
					zend_long superTypeOf;
					if (UNEXPECTED(!isSuperTypeOfValue(holderType(guardHolder), holderType(branchGuardHolder), &superTypeOf))) return zv::Val();
					if (superTypeOf != PT_TRI_YES) {
						guardsHold = false;
						break;
					}
					zval guard;
					pt_holder_create(&guard, zv::ObjRef(guardHolder.asObject()).propAt(PT_ETH_PROP_EXPR).raw(), holderType(branchGuardHolder), PT_TRI_YES);
					pt_ht_update(guardSet.table(), guardEntry.stringKeyOrNull(), guardEntry.indexKey(), &guard);
				}
				if (!guardsHold) continue;
				zval targetGuard;
				pt_holder_create(&targetGuard, zv::ObjRef(typeHolder.asObject()).propAt(PT_ETH_PROP_EXPR).raw(), branchTargetType, PT_TRI_YES);
				pt_ht_update(guardSet.table(), targetKey, targetIdx, &targetGuard);

				/* one set keeps the holders from multiplying with every merge */
				zv::Arr sets = zv::Arr::create(1);
				sets.push(std::move(guardSet));
				return zv::Val(std::move(sets));
			}
		}

		return zv::Val(zv::Arr::create(0));
	}

	/* isset($table[$exprKey][$key]) */
	static bool hasConditional(HashTable *table, zend_string *exprKey, zend_ulong exprIdx, zend_string *key, zend_ulong keyIdx)
	{
		zval *inner = pt_ht_find(table, exprKey, exprIdx);
		if (inner == NULL) return false;
		ZVAL_DEREF(inner);
		if (Z_TYPE_P(inner) != IS_ARRAY) return false;
		zval *found = pt_ht_find(Z_ARRVAL_P(inner), key, keyIdx);
		return found != NULL && Z_TYPE_P(found) != IS_NULL;
	}

	/*
	 * $holder = new ConditionalExpressionHolder($conditions, $typeHolder);
	 * $result[$exprKey][$holder->getKey()] = $holder. Duplicates the input
	 * array into $result on the first call.
	 */
	static bool putConditional(zv::Arr &result, zv::TableRef input, zend_string *skey, zend_ulong idx, zv::Arr conditions, zv::Ref typeHolder)
	{
		zend_string *cehKeyRaw = pt_ceh_key_build(conditions.table(), typeHolder.raw());
		if (UNEXPECTED(cehKeyRaw == NULL)) return false;
		zv::Str cehKey = zv::Str::adopt(cehKeyRaw);

		zval cehRaw;
		object_init_ex(&cehRaw, pt_ce_cond_expr_holder);
		zv::Val ceh = zv::Val::adopt(cehRaw);
		zv::ObjRef cehObj(ceh.ref().asObject());
		cehObj.propAtWrite(PT_CEH_PROP_CONDS, std::move(conditions));
		cehObj.propAtWrite(PT_CEH_PROP_TYPEHOLDER, zv::Val::copyOf(typeHolder));

		if (result.isUndef()) {
			result = zv::Arr::adoptTable(zend_array_dup(input.table()));
		}

		zval *inner = pt_ht_find(result.table(), skey, idx);
		if (inner == NULL) {
			zval newInner;
			array_init(&newInner);
			pt_ht_add_new(result.table(), skey, idx, &newInner);
			inner = pt_ht_find(result.table(), skey, idx);
		} else {
			ZVAL_DEREF(inner);
			if (UNEXPECTED(Z_TYPE_P(inner) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: conditional expressions entry is not an array");
				return false;
			}
			SEPARATE_ARRAY(inner);
		}

		zval cehOut = ceh.take();
		zend_hash_update(Z_ARRVAL_P(inner), cehKey.get(), &cehOut);
		return true;
	}

	/*
	 * Mirrors ScopeOps::createConditionalExpressions(). The isSuperTypeOf /
	 * isConstantArray results are cached per guard, exactly like the twin's
	 * per-guard caches; the input array is only duplicated once the first
	 * conditional is actually appended.
	 */
	static zv::Val createConditionalExpressions(zv::TableRef conditional, zv::TableRef ours, zv::TableRef theirs, zv::TableRef merged, zv::TableRef differingKeys)
	{
		zend_class_entry *virtualNodeCe = pt_class(PT_CLASS_VIRTUAL_NODE);
		/* the shadowing NeverType (declared at activation, before any
		 * ScopeOps call can run) */
		zend_class_entry *neverTypeCe = pt_ce_never_type;
		if (UNEXPECTED(virtualNodeCe == NULL || neverTypeCe == NULL)) {
			if (neverTypeCe == NULL && !EG(exception)) {
				zend_throw_error(NULL, "phpstan_turbo: the shadowing NeverType is not declared");
			}
			return zv::Val();
		}

		/* Both target loops below pair targets only with guards, and a guard
		 * needs its expression certainly defined in both branches - without
		 * such a key nothing below can add a holder, so skip the passes over
		 * every key. The twin also collects these keys for its guard loop to
		 * avoid repeating the PHP-level checks; the guard loop here repeats
		 * them on every differing key, which selects the same keys in the
		 * same order. */
		bool hasGuardCandidate = false;
		for (auto diffEntry : differingKeys) {
			zend_string *key = diffEntry.stringKeyOrNull();
			zend_ulong idx = diffEntry.indexKey();

			zval *ourSlot = pt_ht_find(ours.table(), key, idx);
			if (ourSlot == NULL) continue;
			zval *theirSlot = pt_ht_find(theirs.table(), key, idx);
			if (theirSlot == NULL) continue;
			zv::Ref holder = zv::Ref(ourSlot).deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
			if (pt_holder_certainty_value(holder.asObject()) != PT_TRI_YES) continue;
			zv::Ref theirHolder = zv::Ref(theirSlot).deref();
			if (UNEXPECTED(!pt_check_holder(theirHolder.raw()))) return zv::Val();
			if (pt_holder_certainty_value(theirHolder.asObject()) != PT_TRI_YES) continue;
			hasGuardCandidate = true;
			break;
		}
		if (!hasGuardCandidate) return zv::Arr::copyOfTable(conditional.table());

		/* A guard is only ever consumed paired with a target: a *different* key
		 * in the first target loop below, any key in the second one. Deriving a
		 * guard costs a TypeCombinator::remove() of the two branch types - the
		 * most expensive step of the merge - so settle which keys can be targets
		 * with the cheap checks first, bail out when none can, and skip the
		 * subtraction for a guard no target can pair with. The first target loop
		 * reuses this set instead of repeating the checks. Mirrors the twin. */
		zv::ScratchTable targets(8);
		bool hasUndefinedTarget = false;
		for (auto diffEntry : differingKeys) {
			zend_string *key = diffEntry.stringKeyOrNull();
			zend_ulong idx = diffEntry.indexKey();

			zval *ourSlot = pt_ht_find(ours.table(), key, idx);
			zval *mergedSlot = pt_ht_find(merged.table(), key, idx);
			if (ourSlot == NULL) {
				if (mergedSlot != NULL) {
					zv::Ref mergedHolder = zv::Ref(mergedSlot).deref();
					if (UNEXPECTED(!pt_check_holder(mergedHolder.raw()))) return zv::Val();
					bool undefinable;
					if (UNEXPECTED(!canBeUndefined(holderExpr(mergedHolder), &undefinable))) return zv::Val();
					if (undefinable) {
						hasUndefinedTarget = true;
					}
				}
				continue;
			}
			zv::Ref holder = zv::Ref(ourSlot).deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
			if (instanceof_function(holderExpr(holder)->ce, virtualNodeCe)) continue;
			if (mergedSlot != NULL) {
				zv::Ref mergedHolder = zv::Ref(mergedSlot).deref();
				bool equal;
				if (UNEXPECTED(!pt_holder_equals(mergedHolder.raw(), holder.raw(), &equal))) return zv::Val();
				if (equal) continue;
			}
			zval targetTrue;
			ZVAL_TRUE(&targetTrue);
			pt_ht_update(targets.table(), key, idx, &targetTrue);
		}
		if (!hasUndefinedTarget && targets.size() == 0) return zv::Arr::copyOfTable(conditional.table());
		bool onlySelfIsTarget = !hasUndefinedTarget && targets.size() == 1;

		zv::ScratchTable guardsToExclude(8);
		zv::ScratchTable typeGuards(8);
		/* owns the remainder-typed holders created below; the scratch table
		 * only borrows them */
		zv::Arr createdGuardHolders;

		/* guardsToExclude: subtype-absorbed their-branch variables cannot be
		 * guards (their branch set difference is empty) but stay valid
		 * conditional targets. Only the merge's differing keys can qualify —
		 * iterate those (in their insertion order, like the twin) instead of
		 * the whole holder maps. */
		for (auto diffEntry : differingKeys) {
			zend_string *key = diffEntry.stringKeyOrNull();
			zend_ulong idx = diffEntry.indexKey();

			zval *theirSlot = pt_ht_find(theirs.table(), key, idx);
			if (theirSlot == NULL) continue;
			zval *mergedSlot = pt_ht_find(merged.table(), key, idx);
			if (mergedSlot == NULL) continue;
			zv::Ref holder = zv::Ref(theirSlot).deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
			bool equalTypes;
			{
				zv::Ref mergedHolder = zv::Ref(mergedSlot).deref();
				if (UNEXPECTED(!pt_check_holder(mergedHolder.raw()))) return zv::Val();
				if (UNEXPECTED(!pt_holder_equal_types(mergedHolder.raw(), holder.raw(), &equalTypes))) return zv::Val();
			}
			if (!equalTypes) continue;

			zval *ourSlot = pt_ht_find(ours.table(), key, idx);
			if (ourSlot != NULL) {
				zv::Ref ourHolder = zv::Ref(ourSlot).deref();
				if (UNEXPECTED(!pt_check_holder(ourHolder.raw()))) return zv::Val();
				if (pt_holder_certainty_value(ourHolder.asObject()) != pt_holder_certainty_value(holder.asObject())) {
					bool ourEqualTypes;
					if (UNEXPECTED(!pt_holder_equal_types(ourHolder.raw(), holder.raw(), &ourEqualTypes))) return zv::Val();
					if (ourEqualTypes) continue;
				}
			}

			zval trueZv;
			ZVAL_TRUE(&trueZv);
			pt_ht_update(guardsToExclude.table(), key, idx, &trueZv);
		}

		/* typeGuards */
		for (auto diffEntry : differingKeys) {
			zend_string *key = diffEntry.stringKeyOrNull();
			zend_ulong idx = diffEntry.indexKey();

			zval *ourSlot = pt_ht_find(ours.table(), key, idx);
			if (ourSlot == NULL) continue;
			zv::Ref holder = zv::Ref(ourSlot).deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
			if (instanceof_function(holderExpr(holder)->ce, virtualNodeCe)) continue;
			zval *mergedSlot = pt_ht_find(merged.table(), key, idx);
			if (mergedSlot == NULL) continue;
			if (pt_holder_certainty_value(holder.asObject()) != PT_TRI_YES) continue;
			if (pt_ht_exists(guardsToExclude.table(), key, idx)) continue;
			zval *theirSlot = pt_ht_find(theirs.table(), key, idx);
			if (theirSlot == NULL) {
				/* with no their-branch entry the merged holder keeps our type
				 * with lowered certainty, so no later type assertion can tell
				 * the branches apart */
				continue;
			}
			zv::Ref theirHolder = zv::Ref(theirSlot).deref();
			if (UNEXPECTED(!pt_check_holder(theirHolder.raw()))) return zv::Val();
			if (pt_holder_certainty_value(theirHolder.asObject()) != PT_TRI_YES) continue;
			bool equalTypes;
			if (UNEXPECTED(!pt_holder_equal_types(holder.raw(), theirHolder.raw(), &equalTypes))) return zv::Val();
			if (equalTypes) continue;

			if (onlySelfIsTarget && pt_ht_exists(targets.table(), key, idx)) {
				/* the sole target is this very key, which the target loop unsets
				 * from its own guard set - no pairing can use this guard */
				continue;
			}

			/* the branch set difference — see the twin for why an unchanged
			 * remainder falls back to the merged-type comparison */
			zv::Val remainder = createGuardType(holderType(holder), holderType(theirHolder));
			if (UNEXPECTED(remainder.isUndef())) return zv::Val();
			if (remainder.ref().instanceOf(neverTypeCe)) continue;
			{
				zv::Ref mergedHolder = zv::Ref(mergedSlot).deref();
				if (UNEXPECTED(!pt_check_holder(mergedHolder.raw()))) return zv::Val();
				bool mergedEqualsRemainder = pt_types_identical_or_equal(holderType(mergedHolder), remainder.raw());
				if (UNEXPECTED(EG(exception))) return zv::Val();
				if (mergedEqualsRemainder) continue;
			}

			if (Z_OBJ_P(remainder.raw()) == Z_OBJ_P(holderType(holder))) {
				/* borrowed entry — the scratch table has no destructor */
				zval borrowed;
				ZVAL_COPY_VALUE(&borrowed, holder.raw());
				pt_ht_update(typeGuards.table(), key, idx, &borrowed);
			} else {
				/* ExpressionTypeHolder::createYes($holder->expr, $remainder) —
				 * owned by createdGuardHolders, borrowed by the scratch table */
				zval created;
				pt_holder_create(&created, zv::ObjRef(holder.asObject()).propAt(PT_ETH_PROP_EXPR).raw(), remainder.raw(), PT_TRI_YES);
				zval borrowed;
				ZVAL_COPY_VALUE(&borrowed, &created);
				if (createdGuardHolders.isUndef()) {
					createdGuardHolders = zv::Arr::create(4);
				}
				createdGuardHolders.push(zv::Val::adopt(created));
				pt_ht_update(typeGuards.table(), key, idx, &borrowed);
			}
		}

		if (typeGuards.size() == 0) return zv::Arr::copyOfTable(conditional.table());

		/* Both isSuperTypeOf() results depend only on the guard, not on the
		 * target expression — cache them per guard across the target loop. */
		zv::ScratchTable guardIsSuperTypeOfTheirExprCache(8);
		zv::ScratchTable theirExprIsSuperTypeOfGuardCache(8);
		zv::ScratchTable guardIsConstantArrayCache(8);
		/* Holder keys describe both the guard and the target type: describe
		 * each guard once and each target once instead of once per pair -
		 * the descriptions of big constant arrays dominate the merge
		 * otherwise. Mirrors the twin. */
		zv::Arr guardKeyPrefixes = zv::Arr::create(8);
		zv::Arr result; /* stays UNDEF until the first append duplicates the input */

		/* main loop: pair non-merged expressions with guards - the settled
		 * target set already carries the cheap checks */
		for (auto targetEntry : zv::TableRef(targets.table())) {
			zend_string *key = targetEntry.stringKeyOrNull();
			zend_ulong idx = targetEntry.indexKey();

			zval *ourSlot = pt_ht_find(ours.table(), key, idx);
			if (UNEXPECTED(ourSlot == NULL)) continue;
			zv::Ref holder = zv::Ref(ourSlot).deref();

			bool hasSelfGuard = pt_ht_exists(typeGuards.table(), key, idx);
			if (typeGuards.size() - (hasSelfGuard ? 1 : 0) == 0) continue;
			bool exprIsGuardExcluded = pt_ht_exists(guardsToExclude.table(), key, idx);
			zv::Str targetSuffix;

			for (auto guardEntry : zv::TableRef(typeGuards.table())) {
				zend_string *guardKey = guardEntry.stringKeyOrNull();
				zend_ulong guardIdx = guardEntry.indexKey();
				zv::Ref guardHolder = guardEntry.value();

				if (sameDualKey(guardKey, guardIdx, key, idx)) continue;

				if (exprIsGuardExcluded) {
					/* a subtype-absorbed target paired with a constant-array
					 * guard never helps — skip before pricing supertype checks */
					zval *cached = pt_ht_find(guardIsConstantArrayCache.table(), guardKey, guardIdx);
					bool isConstantArray;
					if (cached != NULL) {
						isConstantArray = Z_TYPE_P(cached) == IS_TRUE;
					} else {
						if (UNEXPECTED(!isConstantArrayYes(holderType(guardHolder), &isConstantArray))) return zv::Val();
						zval cacheVal;
						ZVAL_BOOL(&cacheVal, isConstantArray);
						pt_ht_update(guardIsConstantArrayCache.table(), guardKey, guardIdx, &cacheVal);
					}
					if (isConstantArray) continue;
				}

				zval *theirGuardSlot = pt_ht_find(theirs.table(), guardKey, guardIdx);
				if (theirGuardSlot != NULL) {
					zv::Ref theirGuard = zv::Ref(theirGuardSlot).deref();
					if (pt_holder_certainty_value(theirGuard.asObject()) == PT_TRI_YES) {
						zend_long guardIsSuperTypeOfTheirExpr;
						zval *cached = pt_ht_find(guardIsSuperTypeOfTheirExprCache.table(), guardKey, guardIdx);
						if (cached != NULL) {
							guardIsSuperTypeOfTheirExpr = Z_LVAL_P(cached);
						} else {
							if (UNEXPECTED(!isSuperTypeOfValue(holderType(guardHolder), holderType(theirGuard), &guardIsSuperTypeOfTheirExpr))) {
								return zv::Val();
							}
							zval cacheVal;
							ZVAL_LONG(&cacheVal, guardIsSuperTypeOfTheirExpr);
							pt_ht_update(guardIsSuperTypeOfTheirExprCache.table(), guardKey, guardIdx, &cacheVal);
						}

						if (guardIsSuperTypeOfTheirExpr == PT_TRI_YES) continue;

						bool skip = false;
						zval *theirExprSlot = pt_ht_find(theirs.table(), key, idx);
						if (theirExprSlot != NULL) {
							zv::Ref theirExprHolder = zv::Ref(theirExprSlot).deref();
							if (pt_holder_certainty_value(theirExprHolder.asObject()) == PT_TRI_YES && guardIsSuperTypeOfTheirExpr != PT_TRI_NO) {
								skip = true;
							}
						} else if (guardIsSuperTypeOfTheirExpr != PT_TRI_NO) {
							bool typesEqual = pt_types_identical_or_equal(holderType(holder), holderType(guardHolder));
							if (UNEXPECTED(EG(exception))) return zv::Val();
							if (typesEqual) {
								skip = true;
							}
						}

						/* the reverse isSuperTypeOf() is priced last, only
						 * when the cheaper conditions did not already decide */
						if (!skip) {
							zend_long theirExprIsSuperTypeOfGuard;
							zval *cachedReverse = pt_ht_find(theirExprIsSuperTypeOfGuardCache.table(), guardKey, guardIdx);
							if (cachedReverse != NULL) {
								theirExprIsSuperTypeOfGuard = Z_LVAL_P(cachedReverse);
							} else {
								if (UNEXPECTED(!isSuperTypeOfValue(holderType(theirGuard), holderType(guardHolder), &theirExprIsSuperTypeOfGuard))) {
									return zv::Val();
								}
								zval cacheVal;
								ZVAL_LONG(&cacheVal, theirExprIsSuperTypeOfGuard);
								pt_ht_update(theirExprIsSuperTypeOfGuardCache.table(), guardKey, guardIdx, &cacheVal);
							}
							if (theirExprIsSuperTypeOfGuard == PT_TRI_YES) {
								skip = true;
							}
						}

						if (skip) continue;
					}
				}

				if (targetSuffix.isNull()) {
					targetSuffix = zv::Str::adopt(pt_ceh_key_target_part(holder.raw()));
					if (UNEXPECTED(targetSuffix.isNull())) return zv::Val();
				}
				zend_string *guardPrefix = guardKeyPrefix(guardKeyPrefixes, guardKey, guardIdx, guardHolder);
				if (UNEXPECTED(guardPrefix == NULL)) return zv::Val();
				if (UNEXPECTED(!appendConditional(result, conditional, key, idx, guardKey, guardIdx, guardHolder, holder, guardPrefix, targetSuffix.get()))) return zv::Val();
			}
		}

		/* their-only expressions: record certainty-No conditionals per guard */
		for (auto diffEntry : differingKeys) {
			zend_string *key = diffEntry.stringKeyOrNull();
			zend_ulong idx = diffEntry.indexKey();

			zval *mergedSlot = pt_ht_find(merged.table(), key, idx);
			if (mergedSlot == NULL) continue;
			if (pt_ht_exists(ours.table(), key, idx)) continue;
			zv::Ref mergedHolder = zv::Ref(mergedSlot).deref();
			if (UNEXPECTED(!pt_check_holder(mergedHolder.raw()))) return zv::Val();
			bool undefinable;
			if (UNEXPECTED(!canBeUndefined(holderExpr(mergedHolder), &undefinable))) return zv::Val();
			if (!undefinable) continue;

			/* one undefined holder shared by every guard's pair, like the twin's */
			zv::Val noHolder = createNoErrorHolder(zv::ObjRef(mergedHolder.asObject()).propAt(PT_ETH_PROP_EXPR).raw());
			if (UNEXPECTED(noHolder.isUndef())) return zv::Val();
			zv::Str targetSuffix = zv::Str::adopt(pt_ceh_key_target_part(noHolder.raw()));
			if (UNEXPECTED(targetSuffix.isNull())) return zv::Val();
			for (auto guardEntry : zv::TableRef(typeGuards.table())) {
				zend_string *guardPrefix = guardKeyPrefix(guardKeyPrefixes, guardEntry.stringKeyOrNull(), guardEntry.indexKey(), guardEntry.value());
				if (UNEXPECTED(guardPrefix == NULL)) return zv::Val();
				if (UNEXPECTED(!appendConditional(result, conditional, key, idx, guardEntry.stringKeyOrNull(), guardEntry.indexKey(), guardEntry.value(), noHolder.ref(), guardPrefix, targetSuffix.get()))) {
					return zv::Val();
				}
			}
		}

		if (!result.isUndef()) return zv::Val(std::move(result));
		return zv::Arr::copyOfTable(conditional.table());
	}

	/*
	 * Mirrors ScopeOps::createGuardType(): the part of our branch type the
	 * other branch cannot produce, with constant-array members subtracted
	 * whole - see the twin for why one the other branch can partly produce is
	 * left out instead of being enumerated by TypeCombinator::remove().
	 */
	static zv::Val createGuardType(zval *ourType, zval *theirType)
	{
		/* $ourType instanceof UnionType && !$ourType instanceof TemplateType */
		bool ourIsUnion;
		if (UNEXPECTED(!isNonTemplateUnion(ourType, &ourIsUnion))) return zv::Val();
		zv::Val ourMembersHolder;
		if (ourIsUnion) {
			ourMembersHolder = pt_union_type_get_types(Z_OBJ_P(ourType));
			if (UNEXPECTED(ourMembersHolder.isUndef())) return zv::Val();
		}

		zv::Arr guardMembers = zv::Arr::create(4);
		zv::Arr otherMembers = zv::Arr::create(4);
		uint32_t ourMemberCount = 0;
		auto visitMember = [&](zval *ourMember) -> bool {
			ourMemberCount++;
			bool memberIsConstantArray;
			if (UNEXPECTED(!isConstantArrayYes(ourMember, &memberIsConstantArray))) return false;
			if (!memberIsConstantArray) {
				otherMembers.push(zv::Ref(ourMember));
				return true;
			}
			zend_long theirIsSuperTypeOfMember;
			if (UNEXPECTED(!isSuperTypeOfValue(theirType, ourMember, &theirIsSuperTypeOfMember))) return false;
			if (theirIsSuperTypeOfMember != PT_TRI_NO) return true;
			guardMembers.push(zv::Ref(ourMember));
			return true;
		};
		if (ourIsUnion) {
			for (auto entry : zv::ArrRef(ourMembersHolder.raw())) {
				if (UNEXPECTED(!visitMember(entry.value().deref().raw()))) return zv::Val();
			}
		} else if (UNEXPECTED(!visitMember(ourType))) {
			return zv::Val();
		}

		if (otherMembers.arrRef().size() == ourMemberCount) return typeCombinatorRemove(ourType, theirType);
		if (otherMembers.arrRef().size() > 0) {
			zv::Val otherType;
			if (otherMembers.arrRef().size() == 1) {
				otherType = zv::Val::copyOf(zv::Ref(zend_hash_index_find(otherMembers.table(), 0)));
			} else {
				zval otherUnion;
				if (UNEXPECTED(!pt_union_type_new(&otherUnion, otherMembers.raw()))) return zv::Val();
				otherType = zv::Val::adopt(otherUnion);
			}
			zv::Val otherRemainder = typeCombinatorRemove(otherType.raw(), theirType);
			if (UNEXPECTED(otherRemainder.isUndef())) return zv::Val();
			bool remainderIsUnion;
			if (UNEXPECTED(!isNonTemplateUnion(otherRemainder.raw(), &remainderIsUnion))) return zv::Val();
			if (remainderIsUnion) {
				zv::Val remainderMembers = pt_union_type_get_types(Z_OBJ_P(otherRemainder.raw()));
				if (UNEXPECTED(remainderMembers.isUndef())) return zv::Val();
				for (auto entry : zv::ArrRef(remainderMembers.raw())) {
					guardMembers.push(entry.value().deref());
				}
			} else if (!otherRemainder.ref().instanceOf(pt_ce_never_type)) {
				guardMembers.push(otherRemainder.ref());
			}
		} else if (guardMembers.arrRef().size() == ourMemberCount) {
			return zv::Val::copyOf(zv::Ref(ourType));
		}

		if (guardMembers.arrRef().size() == 0) {
			zval never;
			if (UNEXPECTED(!pt_never_type_new(&never))) return zv::Val();
			return zv::Val::adopt(never);
		}
		if (guardMembers.arrRef().size() == 1) {
			return zv::Val::copyOf(zv::Ref(zend_hash_index_find(guardMembers.table(), 0)));
		}

		zval guardUnion;
		if (UNEXPECTED(!pt_union_type_new(&guardUnion, guardMembers.raw()))) return zv::Val();
		return zv::Val::adopt(guardUnion);
	}

	/*
	 * Mirrors ScopeOps::readsMethodCallOn(): whether the expression is a method
	 * call on the invalidated receiver, or a fetch or call on what such a call
	 * returned. false with *failed set = pending exception.
	 */
	static bool readsMethodCallOn(zend_object *expr, zval *exprPrinter, zend_string *exprStringToInvalidate, bool *failed)
	{
		zend_class_entry *methodCallCe = pt_class(PT_CLASS_METHOD_CALL);
		zend_class_entry *chainCes[] = {
			methodCallCe,
			pt_class(PT_CLASS_NULLSAFE_METHOD_CALL),
			pt_class(PT_CLASS_PROPERTY_FETCH),
			pt_class(PT_CLASS_NULLSAFE_PROPERTY_FETCH),
			pt_class(PT_CLASS_ARRAY_DIM_FETCH),
		};
		for (zend_class_entry *ce : chainCes) {
			if (UNEXPECTED(ce == NULL)) {
				*failed = true;
				return false;
			}
		}
		while (true) {
			bool inChain = false;
			for (zend_class_entry *ce : chainCes) {
				if (instanceof_function(expr->ce, ce)) {
					inChain = true;
					break;
				}
			}
			if (!inChain) return false;
			int32_t varOffset = pt_instance_prop_offset(expr->ce, "var", sizeof("var") - 1);
			if (varOffset < 0) return false;
			zv::Ref var = zv::ObjRef(expr).propAtOffset((uint32_t) varOffset).deref();
			if (!var.isObject()) return false;
			if (instanceof_function(expr->ce, methodCallCe)) {
				zv::Str varKey = zv::Str::adopt(pt_node_key(var.asObject(), exprPrinter));
				if (UNEXPECTED(varKey.isNull())) {
					*failed = true;
					return false;
				}
				if (zend_string_equals(varKey.get(), exprStringToInvalidate)) return true;
			}
			expr = var.asObject();
		}
	}

	/*
	 * Mirrors ScopeOps::invalidateMethodsOnExpression(): drops tracked
	 * expressions that read a method call on the invalidated key, and the
	 * conditional expressions about them or conditioned on them. Returns null
	 * when nothing changed.
	 */
	static zv::Val invalidateMethodsOnExpression(zval *exprPrinter, zend_string *exprStringToInvalidate, zv::TableRef expressionTypes, zv::TableRef nativeExpressionTypes, zv::TableRef conditionalExpressions)
	{
		bool invalidated = false;
		zv::Arr resultExpr, resultNative, resultConditional; /* stay UNDEF until the first hit */

		/* Same compositional-key shortcut as in invalidateExpressionEntries(): a
		 * method call's key embeds its receiver's key verbatim, so when the
		 * invalidated key does not occur in the entry's key, the receiver cannot
		 * match and the entry can be kept without re-printing the receiver. */
		const bool canUseKeyPrefilter = !keyMayHideSubExpressions(exprStringToInvalidate)
			&& !strContains(exprStringToInvalidate, "/*", 2);

		for (auto entry : expressionTypes) {
			zend_string *entryKey = entry.stringKeyOrNull();
			if (canUseKeyPrefilter && entryKey != NULL
				&& !strContainsStr(entryKey, exprStringToInvalidate)
				&& !keyMayHideSubExpressions(entryKey)) {
				continue;
			}
			zv::Ref holder = entry.value().deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
			bool failed = false;
			bool reads = readsMethodCallOn(holderExpr(holder), exprPrinter, exprStringToInvalidate, &failed);
			if (UNEXPECTED(failed)) return zv::Val();
			if (!reads) continue;

			if (resultExpr.isUndef()) {
				resultExpr = zv::Arr::adoptTable(zend_array_dup(expressionTypes.table()));
				resultNative = zv::Arr::adoptTable(zend_array_dup(nativeExpressionTypes.table()));
			}
			pt_ht_del(resultExpr.table(), entry.stringKeyOrNull(), entry.indexKey());
			pt_ht_del(resultNative.table(), entry.stringKeyOrNull(), entry.indexKey());
			invalidated = true;
		}

		for (auto entry : conditionalExpressions) {
			zend_string *key = entry.stringKeyOrNull();
			zv::Ref holders = entry.value().deref();
			if (!holders.isArray()) continue;
			zv::TableRef holdersTable(holders.asArrayTable());
			zv::Arr filteredGroup; /* stays UNDEF until a holder of this group is dropped */
			for (auto holderEntry : holdersTable) {
				zend_string *holderKey = holderEntry.stringKeyOrNull();
				if (canUseKeyPrefilter && key != NULL && holderKey != NULL
					&& !strContainsStr(key, exprStringToInvalidate)
					&& !strContainsStr(holderKey, exprStringToInvalidate)
					&& !keyMayHideSubExpressions(key)
					&& !keyMayHideSubExpressions(holderKey)) {
					continue;
				}
				zv::Ref holder = holderEntry.value().deref();
				if (UNEXPECTED(!holder.instanceOf(pt_ce_cond_expr_holder))) {
					zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
					return zv::Val();
				}
				zv::Ref typeHolder = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER).deref();
				if (UNEXPECTED(!pt_check_holder(typeHolder.raw()))) return zv::Val();
				bool failed = false;
				bool drop = readsMethodCallOn(holderExpr(typeHolder), exprPrinter, exprStringToInvalidate, &failed);
				if (UNEXPECTED(failed)) return zv::Val();
				zv::Ref conditions = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS);
				if (!drop && conditions.isArray()) {
					for (auto conditionEntry : zv::TableRef(conditions.asArrayTable())) {
						zv::Ref conditionHolder = conditionEntry.value().deref();
						if (UNEXPECTED(!pt_check_holder(conditionHolder.raw()))) return zv::Val();
						drop = readsMethodCallOn(holderExpr(conditionHolder), exprPrinter, exprStringToInvalidate, &failed);
						if (UNEXPECTED(failed)) return zv::Val();
						if (drop) break;
					}
				}
				if (!drop) continue;

				if (filteredGroup.isUndef()) {
					filteredGroup = zv::Arr::adoptTable(zend_array_dup(holdersTable.table()));
				}
				pt_ht_del(filteredGroup.table(), holderKey, holderEntry.indexKey());
				invalidated = true;
			}
			if (filteredGroup.isUndef()) continue;

			if (resultConditional.isUndef()) {
				resultConditional = zv::Arr::adoptTable(zend_array_dup(conditionalExpressions.table()));
			}
			if (zend_hash_num_elements(filteredGroup.table()) == 0) {
				pt_ht_del(resultConditional.table(), key, entry.indexKey());
			} else {
				zval group = filteredGroup.take();
				pt_ht_update(resultConditional.table(), key, entry.indexKey(), &group);
			}
		}

		if (!invalidated) return zv::Val::null();

		if (resultExpr.isUndef()) {
			resultExpr = zv::Arr::copyOfTable(expressionTypes.table());
			resultNative = zv::Arr::copyOfTable(nativeExpressionTypes.table());
		}
		if (resultConditional.isUndef()) {
			resultConditional = zv::Arr::copyOfTable(conditionalExpressions.table());
		}
		zv::Arr result = zv::Arr::create(3);
		result.push(std::move(resultExpr));
		result.push(std::move(resultNative));
		result.push(std::move(resultConditional));
		return zv::Val(std::move(result));
	}

	/*
	 * Mirrors ScopeOps::invalidateExpressionEntries(). Returns
	 * [expressionTypes, nativeExpressionTypes, conditionalExpressions] with
	 * the invalidated entries removed, or null when nothing changed; the
	 * expression tables are only duplicated once an entry is invalidated.
	 */
	static zv::Val invalidateExpressionEntries(
		zval *scope,
		zval *exprPrinter,
		zend_string *exprStringToInvalidate,
		zval *expressionToInvalidate,
		bool requireMoreCharacters,
		zval *invalidatingClass,
		zv::TableRef expressionTypes,
		zv::TableRef nativeExpressionTypes,
		zv::TableRef conditionalExpressions,
		bool keepPropertyFetches,
		HashTable *preservedPropertyNames)
	{
		InvalidationQuery query = {
			scope,
			exprPrinter,
			exprStringToInvalidate,
			expressionToInvalidate,
			invalidatingClass,
			zend_string_equals_literal(exprStringToInvalidate, "$this"),
			keepPropertyFetches,
			preservedPropertyNames,
		};

		/* Mirrors the twin's $canUseKeyPrefilter: outside shouldInvalidate()'s
		 * compositional-key carve-outs, a key that does not contain the
		 * invalidated key as a substring cannot belong to an expression
		 * containing the invalidated one, so the much more expensive
		 * per-expression check can be skipped without being called. */
		const bool canUseKeyPrefilter = !query.isThis
			&& !keyMayHideSubExpressions(exprStringToInvalidate)
			&& !strContains(exprStringToInvalidate, "/*", 2);

		bool invalidated = false;
		zv::Arr resultExpr, resultNative; /* stay UNDEF until the first hit */

		for (auto entry : expressionTypes) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong idx = entry.indexKey();

			if (canUseKeyPrefilter && key != NULL
				&& !strContainsStr(key, exprStringToInvalidate)
				&& !keyMayHideSubExpressions(key)) {
				continue;
			}

			zv::Ref holder = entry.value().deref();

			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return zv::Val();
			zend_object *expr = holderExpr(holder);
			zend_string *entryKey = key != NULL ? key : zend_long_to_str((zend_long) idx);
			bool failed = false;
			bool should = shouldInvalidate(query, entryKey, expr, requireMoreCharacters, &failed);
			if (key == NULL) {
				zend_string_release(entryKey);
			}
			if (!should) {
				if (UNEXPECTED(failed)) return zv::Val();
				continue;
			}
			if (resultExpr.isUndef()) {
				resultExpr = zv::Arr::adoptTable(zend_array_dup(expressionTypes.table()));
				resultNative = zv::Arr::adoptTable(zend_array_dup(nativeExpressionTypes.table()));
			}
			pt_ht_del(resultExpr.table(), key, idx);
			pt_ht_del(resultNative.table(), key, idx);
			invalidated = true;
		}

		zv::Arr resultConditional = zv::Arr::create(0);
		for (auto entry : conditionalExpressions) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong idx = entry.indexKey();
			zv::Ref holders = entry.value().deref();

			if (!holders.isArray()) continue;
			zv::TableRef holdersTable(holders.asArrayTable());
			if (holdersTable.size() == 0) continue;

			/* first holder's type-holder expr decides whole-group invalidation */
			if (!canUseKeyPrefilter
				|| key == NULL
				|| strContainsStr(key, exprStringToInvalidate)
				|| keyMayHideSubExpressions(key)) {
				zv::Ref firstHolder = (*holdersTable.begin()).value().deref();
				if (UNEXPECTED(!firstHolder.instanceOf(pt_ce_cond_expr_holder))) {
					zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
					return zv::Val();
				}
				zv::Ref firstTypeHolder = zv::ObjRef(firstHolder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER).deref();
				if (UNEXPECTED(!pt_check_holder(firstTypeHolder.raw()))) return zv::Val();
				zend_object *firstExpr = holderExpr(firstTypeHolder);
				zv::Str firstKey = zv::Str::adopt(pt_node_key(firstExpr, exprPrinter));
				if (UNEXPECTED(firstKey.isNull())) return zv::Val();
				bool failed = false;
				bool drop = shouldInvalidate(query, firstKey.get(), firstExpr, requireMoreCharacters, &failed);
				if (UNEXPECTED(failed)) return zv::Val();
				if (drop) {
					invalidated = true;
					continue;
				}
			}

			/* Lazily materialized: stays UNDEF while every holder seen so far
			 * is kept, so the common no-drop case reuses the original array
			 * instead of rebuilding it holder by holder. */
			zv::Arr filtered;
			uint32_t keptCount = 0;
			for (auto holderEntry : holdersTable) {
				zend_string *holderKey = holderEntry.stringKeyOrNull();
				zv::Ref holder = holderEntry.value().deref();

				/* The holder's array key (ConditionalExpressionHolder::getKey())
				 * embeds every condition's expression key verbatim, so when the
				 * invalidated key does not occur in it, none of the conditions
				 * can contain the invalidated expression and the holder can be
				 * kept without inspecting its conditions. */
				if (canUseKeyPrefilter && holderKey != NULL
					&& !strContainsStr(holderKey, exprStringToInvalidate)
					&& !keyMayHideSubExpressions(holderKey)) {
					if (!filtered.isUndef()) {
						tableAddNewCopy(filtered.table(), holderKey, holderEntry.indexKey(), holder);
					} else {
						keptCount++;
					}
					continue;
				}
				if (UNEXPECTED(!holder.instanceOf(pt_ce_cond_expr_holder))) {
					zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
					return zv::Val();
				}
				bool keep = true;
				zv::Ref conditions = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS);
				if (conditions.isArray()) {
					for (auto conditionEntry : zv::TableRef(conditions.asArrayTable())) {
						zv::Ref conditionHolder = conditionEntry.value().deref();
						if (UNEXPECTED(!pt_check_holder(conditionHolder.raw()))) return zv::Val();
						zend_object *conditionExpr = holderExpr(conditionHolder);
						zend_string *conditionKey = conditionEntry.stringKeyOrNull();
						zend_string *conditionKeyStr = conditionKey != NULL ? conditionKey : zend_long_to_str((zend_long) conditionEntry.indexKey());
						bool failed = false;
						bool should = shouldInvalidate(query, conditionKeyStr, conditionExpr, false, &failed);
						if (conditionKey == NULL) {
							zend_string_release(conditionKeyStr);
						}
						if (should) {
							invalidated = true;
							keep = false;
							break;
						}
						if (UNEXPECTED(failed)) return zv::Val();
					}
				}
				if (keep) {
					if (!filtered.isUndef()) {
						tableAddNewCopy(filtered.table(), holderKey, holderEntry.indexKey(), holder);
					} else {
						keptCount++;
					}
					continue;
				}

				if (filtered.isUndef()) {
					/* copy the kept prefix (mirrors the twin's array_slice) */
					filtered = zv::Arr::create(keptCount);
					uint32_t copied = 0;
					for (auto keptEntry : holdersTable) {
						if (copied == keptCount) break;
						tableAddNewCopy(filtered.table(), keptEntry.stringKeyOrNull(), keptEntry.indexKey(), keptEntry.value().deref());
						copied++;
					}
				}
			}

			if (filtered.isUndef()) {
				/* nothing dropped — share the original holders array */
				tableAddNewCopy(resultConditional.table(), key, idx, holders);
				continue;
			}
			if (zend_hash_num_elements(filtered.table()) == 0) continue;
			tableAddNew(resultConditional.table(), key, idx, std::move(filtered));
		}

		if (!invalidated) return zv::Val::null();

		if (resultExpr.isUndef()) {
			/* only conditional expressions were invalidated */
			resultExpr = zv::Arr::adoptTable(zend_array_dup(expressionTypes.table()));
			resultNative = zv::Arr::adoptTable(zend_array_dup(nativeExpressionTypes.table()));
		}

		zv::Arr result = zv::Arr::create(3);
		result.push(std::move(resultExpr));
		result.push(std::move(resultNative));
		result.push(std::move(resultConditional));
		return zv::Val(std::move(result));
	}

	/* Mirrors ScopeOps::shouldInvalidateExpression(). */
	static bool shouldInvalidateExpression(zval *scope, zval *exprPrinter, zend_string *exprStringToInvalidate, zval *exprToInvalidate, zend_object *expr, zend_string *exprString, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, HashTable *preservedPropertyNames, bool *failed)
	{
		InvalidationQuery query = {
			scope,
			exprPrinter,
			exprStringToInvalidate,
			exprToInvalidate,
			invalidatingClass,
			zend_string_equals_literal(exprStringToInvalidate, "$this"),
			keepPropertyFetches,
			preservedPropertyNames,
		};
		return shouldInvalidate(query, exprString, expr, requireMoreCharacters, failed);
	}

	/* Mirrors ScopeOps::getIntertwinedRefRootVariableName(). */
	static zv::Val getIntertwinedRefRootVariableName(zend_object *expr)
	{
		zend_string *name = intertwinedRootVariableName(expr);
		if (name != NULL) {
			/* borrowed (points into a property) — copy for the caller */
			return zv::Val::string(name);
		}
		if (UNEXPECTED(EG(exception))) return zv::Val();
		return zv::Val::null();
	}

	/*
	 * Mirrors ScopeOps::matchConditionalExpressions(): the fixed-point loop
	 * with an exact-match pass and a supertype-match pass per expression. A
	 * holder needs a guard the specification narrows; its other guards may be
	 * satisfied by the scope's state instead.
	 * Returns [conditions, specifiedExpressions].
	 */
	static zv::Val matchConditionalExpressions(zv::TableRef conditionalExpressions, zv::TableRef specifiedInput, zv::TableRef scopeTypes)
	{
		zv::Arr conditions = zv::Arr::create(0);
		zv::Arr specified = zv::Arr::adoptTable(zend_array_dup(specifiedInput.table()));

		/* Every holder has at least one condition (enforced by the
		 * ConditionalExpressionHolder constructor) and both passes require all
		 * of a holder's conditions to be among the specified expressions, so
		 * with nothing specified nothing can ever match. */
		if (zend_hash_num_elements(specified.table()) == 0) {
			zv::Arr result = zv::Arr::create(2);
			result.push(std::move(conditions));
			result.push(std::move(specified));
			return zv::Val(std::move(result));
		}

		/* After the first round, an unmatched expression can only start
		 * matching once one of its guards gets matched: the rounds after the
		 * first only revisit the expressions guarded by an expression matched
		 * since. */
		zv::Arr guardedBy = zv::Arr::create(0);
		zv::Arr candidates = zv::Arr::create(0);
		zv::Arr matchedInRound = zv::Arr::create(0);
		bool indexed = false;
		uint32_t previousCount = UINT32_MAX;

		while (zend_hash_num_elements(specified.table()) != previousCount) {
			previousCount = zend_hash_num_elements(specified.table());
			if (indexed) {
				zend_hash_clean(candidates.table());
				for (auto matchedEntry : zv::TableRef(matchedInRound.table())) {
					addGuardedCandidates(candidates, guardedBy, matchedEntry.stringKeyOrNull(), matchedEntry.indexKey());
				}
				if (zend_hash_num_elements(candidates.table()) == 0) break;
			}
			zend_hash_clean(matchedInRound.table());

			for (auto entry : conditionalExpressions) {
				zend_string *conditionalKey = entry.stringKeyOrNull();
				zend_ulong conditionalIdx = entry.indexKey();

				if (pt_ht_exists(conditions.table(), conditionalKey, conditionalIdx)) continue;
				if (indexed && !pt_ht_exists(candidates.table(), conditionalKey, conditionalIdx)) continue;
				zv::Ref holders = entry.value().deref();
				if (UNEXPECTED(!holders.isArray())) continue;
				zv::TableRef holdersTable(holders.asArrayTable());

				/* Pass 1: prefer exact matches */
				for (auto holderEntry : holdersTable) {
					zv::Ref holder = holderEntry.value().deref();
					if (UNEXPECTED(!holder.instanceOf(pt_ce_cond_expr_holder))) {
						zend_type_error("phpstan_turbo: expected ConditionalExpressionHolder");
						return zv::Val();
					}
					zv::Ref conditionHolders = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS);
					if (UNEXPECTED(!conditionHolders.isArray())) continue;
					/* a holder no guard of which this specification narrows matched before, or never will */
					if (!hasSpecifiedGuard(conditionHolders, specified)) continue;
					bool all = true;
					for (auto conditionEntry : zv::TableRef(conditionHolders.asArrayTable())) {
						zval *specifiedSlot = pt_ht_find(specified.table(), conditionEntry.stringKeyOrNull(), conditionEntry.indexKey());
						if (specifiedSlot == NULL) {
							bool satisfied;
							if (UNEXPECTED(!isGuardSatisfiedByScope(conditionEntry.stringKeyOrNull(), conditionEntry.indexKey(), conditionEntry.value().deref(), scopeTypes, satisfied))) return zv::Val();
							if (!satisfied) {
								all = false;
								break;
							}
							continue;
						}
						zv::Ref conditionHolder = conditionEntry.value().deref();
						zv::Ref specifiedHolder = zv::Ref(specifiedSlot).deref();
						if (UNEXPECTED(!pt_check_holder(conditionHolder.raw())) || UNEXPECTED(!pt_check_holder(specifiedHolder.raw()))) return zv::Val();
						bool equal;
						if (UNEXPECTED(!pt_holder_equals(conditionHolder.raw(), specifiedHolder.raw(), &equal))) return zv::Val();
						if (!equal) {
							all = false;
							break;
						}
					}
					if (!all) continue;
					zv::Ref typeHolder = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER);
					if (pt_holder_certainty_value(typeHolder.asObject()) == PT_TRI_NO
						&& pt_ht_exists(specifiedInput.table(), conditionalKey, conditionalIdx)) {
						continue;
					}

					if (UNEXPECTED(!recordMatchedCondition(conditions, specified, specifiedInput, scopeTypes, conditionalKey, conditionalIdx, holder, typeHolder))) return zv::Val();
				}

				/* Pass 2: supertype match, only when Pass 1 found nothing */
				if (!pt_ht_exists(conditions.table(), conditionalKey, conditionalIdx)) {
					for (auto holderEntry : holdersTable) {
						zv::Ref holder = holderEntry.value().deref();
						zv::Ref conditionHolders = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS);
						if (UNEXPECTED(!conditionHolders.isArray())) continue;
						if (!hasSpecifiedGuard(conditionHolders, specified)) continue;
						bool all = true;
						for (auto conditionEntry : zv::TableRef(conditionHolders.asArrayTable())) {
							zval *specifiedSlot = pt_ht_find(specified.table(), conditionEntry.stringKeyOrNull(), conditionEntry.indexKey());
							if (specifiedSlot == NULL) {
								bool satisfied;
								if (UNEXPECTED(!isGuardSatisfiedByScope(conditionEntry.stringKeyOrNull(), conditionEntry.indexKey(), conditionEntry.value().deref(), scopeTypes, satisfied))) return zv::Val();
								if (!satisfied) {
									all = false;
									break;
								}
								continue;
							}
							zv::Ref conditionHolder = conditionEntry.value().deref();
							zv::Ref specifiedHolder = zv::Ref(specifiedSlot).deref();
							/* Pass 1 validates only the entries it reaches before
							 * its first mismatch, so these can be unchecked here;
							 * the twin raises a catchable Error on wrong types */
							if (UNEXPECTED(!pt_check_holder(conditionHolder.raw()) || !pt_check_holder(specifiedHolder.raw()))) return zv::Val();
							if (pt_holder_certainty_value(conditionHolder.asObject()) != pt_holder_certainty_value(specifiedHolder.asObject())) {
								all = false;
								break;
							}
							zend_long superTypeOf;
							if (UNEXPECTED(!isSuperTypeOfValue(holderType(conditionHolder), holderType(specifiedHolder), &superTypeOf))) return zv::Val();
							if (superTypeOf != PT_TRI_YES) {
								all = false;
								break;
							}
						}
						if (!all) continue;
						zv::Ref typeHolder = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_TYPEHOLDER);
						if (pt_holder_certainty_value(typeHolder.asObject()) == PT_TRI_NO) continue;

						if (UNEXPECTED(!recordMatchedCondition(conditions, specified, specifiedInput, scopeTypes, conditionalKey, conditionalIdx, holder, typeHolder))) return zv::Val();
					}
				}

				if (!indexed || !pt_ht_exists(conditions.table(), conditionalKey, conditionalIdx)) continue;
				zval trueValue;
				ZVAL_TRUE(&trueValue);
				pt_ht_update(matchedInRound.table(), conditionalKey, conditionalIdx, &trueValue);
				addGuardedCandidates(candidates, guardedBy, conditionalKey, conditionalIdx);
			}

			if (indexed) continue;
			if (zend_hash_num_elements(specified.table()) == previousCount) break;
			/* after the first round, index the unmatched expressions by their guards */
			for (auto entry : conditionalExpressions) {
				zend_string *conditionalKey = entry.stringKeyOrNull();
				zend_ulong conditionalIdx = entry.indexKey();
				if (pt_ht_exists(conditions.table(), conditionalKey, conditionalIdx)) continue;
				zv::Ref holders = entry.value().deref();
				if (UNEXPECTED(!holders.isArray())) continue;
				for (auto holderEntry : zv::TableRef(holders.asArrayTable())) {
					zv::Ref holder = holderEntry.value().deref();
					zv::Ref conditionHolders = zv::ObjRef(holder.asObject()).propAt(PT_CEH_PROP_CONDS);
					if (UNEXPECTED(!conditionHolders.isArray())) continue;
					for (auto conditionEntry : zv::TableRef(conditionHolders.asArrayTable())) {
						zend_string *guardKey = conditionEntry.stringKeyOrNull();
						zend_ulong guardIdx = conditionEntry.indexKey();
						zval *targets = pt_ht_find(guardedBy.table(), guardKey, guardIdx);
						if (targets == NULL) {
							zval newTargets;
							array_init(&newTargets);
							pt_ht_add_new(guardedBy.table(), guardKey, guardIdx, &newTargets);
							targets = pt_ht_find(guardedBy.table(), guardKey, guardIdx);
						}
						zval trueValue;
						ZVAL_TRUE(&trueValue);
						pt_ht_update(Z_ARRVAL_P(targets), conditionalKey, conditionalIdx, &trueValue);
					}
				}
			}
			indexed = true;
			for (auto matchedEntry : zv::TableRef(conditions.table())) {
				zval trueValue;
				ZVAL_TRUE(&trueValue);
				pt_ht_update(matchedInRound.table(), matchedEntry.stringKeyOrNull(), matchedEntry.indexKey(), &trueValue);
			}
		}

		zv::Arr result = zv::Arr::create(2);
		result.push(std::move(conditions));
		result.push(std::move(specified));
		return zv::Val(std::move(result));
	}

private:
	static zv::Val trinarySingleton(zend_long value)
	{
		return zv::Val::copyOf(zv::Ref(pt_trinary_singleton(value)));
	}

	/* Scope property slot by name, deref'd; NULL + throw when missing. */
	static zval *scopeProp(zval *scope, const char *name, size_t len)
	{
		zend_property_info *info = (zend_property_info *) zend_hash_str_find_ptr(&PT_CE(Z_OBJCE_P(scope), properties_info), name, len);
		if (UNEXPECTED(info == NULL || (info->flags & ZEND_ACC_STATIC) != 0)) {
			zend_throw_error(NULL, "phpstan_turbo: %s property not found", name);
			return NULL;
		}
		zval *slot = OBJ_PROP(Z_OBJ_P(scope), info->offset);
		ZVAL_DEREF(slot);
		return slot;
	}

	/* Like scopeProp(), but the property must hold an array. */
	static zval *scopeArrayProp(zval *scope, const char *name, size_t len)
	{
		zval *table = scopeProp(scope, name, len);
		if (UNEXPECTED(table == NULL)) return NULL;
		if (UNEXPECTED(Z_TYPE_P(table) != IS_ARRAY)) {
			zend_throw_error(NULL, "phpstan_turbo: %s is not an array", name);
			return NULL;
		}
		return table;
	}

	/* '$' . $name */
	static zv::Str dollarPrefixed(zend_string *name)
	{
		zend_string *key = zend_string_alloc(ZSTR_LEN(name) + 1, 0);
		ZSTR_VAL(key)[0] = '$';
		memcpy(ZSTR_VAL(key) + 1, ZSTR_VAL(name), ZSTR_LEN(name));
		ZSTR_VAL(key)[ZSTR_LEN(key)] = '\0';
		return zv::Str::adopt(key);
	}

	/* $table[$key] = $value for a key known absent (addref-copy) */
	static void tableAddNewCopy(HashTable *table, zend_string *skey, zend_ulong idx, zv::Ref value)
	{
		Z_TRY_ADDREF_P(value.raw());
		pt_ht_add_new(table, skey, idx, value.raw());
	}

	/* $table[$key] = $value for a key known absent (consumes the value) */
	static void tableAddNew(HashTable *table, zend_string *skey, zend_ulong idx, zv::Val value)
	{
		zval v = value.take();
		pt_ht_add_new(table, skey, idx, &v);
	}

	/* $table[$key] = $value (addref-copy, overwrites) */
	static void tableUpdateCopy(HashTable *table, zend_string *skey, zend_ulong idx, zv::Ref value)
	{
		Z_TRY_ADDREF_P(value.raw());
		pt_ht_update(table, skey, idx, value.raw());
	}

	/* $obj->prop = $table (addref-copy; immutable [] handled by copyOfTable) */
	static void setTableProp(zv::ObjRef obj, int32_t offset, HashTable *value)
	{
		obj.propAtOffset((uint32_t) offset).assign(zv::Arr::copyOfTable(value));
	}

	/* $holder->expr for a checked ExpressionTypeHolder */
	static zend_object *holderExpr(zv::Ref holder)
	{
		return zv::ObjRef(holder.asObject()).propAt(PT_ETH_PROP_EXPR).asObject();
	}

	/* &$holder->type slot for a checked ExpressionTypeHolder */
	static zval *holderType(zv::Ref holder)
	{
		return zv::ObjRef(holder.asObject()).propAt(PT_ETH_PROP_TYPE).raw();
	}

	static bool sameDualKey(zend_string *aKey, zend_ulong aIdx, zend_string *bKey, zend_ulong bIdx)
	{
		return aKey != NULL ? (bKey != NULL && zend_string_equals(aKey, bKey)) : (bKey == NULL && aIdx == bIdx);
	}

	/* ExpressionTypeHolder::createMaybe($holder->expr, $holder->type) */
	static zv::Val createMaybeHolder(zv::Ref holder)
	{
		zv::ObjRef holderObj(holder.asObject());
		zval created;
		pt_holder_create(&created, holderObj.propAt(PT_ETH_PROP_EXPR).raw(), holderObj.propAt(PT_ETH_PROP_TYPE).raw(), PT_TRI_MAYBE);
		return zv::Val::adopt(created);
	}

	/* $differing[$key] = true (marker insert, overwrites) */
	static void markDiffering(HashTable *differing, zend_string *skey, zend_ulong idx)
	{
		if (differing == NULL) return;
		zval trueZv;
		ZVAL_TRUE(&trueZv);
		pt_ht_update(differing, skey, idx, &trueZv);
	}

	/* The two loops of mergeVariableHolders(), filling a caller-owned table. */
	static bool mergeVariableHoldersInto(zv::Arr &merged, zv::TableRef ours, zv::TableRef theirs, HashTable *differing)
	{
		for (auto entry : ours) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong idx = entry.indexKey();
			zv::Ref holder = entry.value().deref();

			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return false;

			zval *theirSlot = pt_ht_find(theirs.table(), key, idx);
			if (theirSlot != NULL) {
				zv::Ref theirHolder = zv::Ref(theirSlot).deref();
				if (UNEXPECTED(!pt_check_holder(theirHolder.raw()))) return false;
				if (holder.asObject() == theirHolder.asObject()) {
					tableAddNewCopy(merged.table(), key, idx, holder);
				} else {
					markDiffering(differing, key, idx);
					zval andHolder;
					if (UNEXPECTED(!pt_holder_and(holder.raw(), theirHolder.raw(), &andHolder))) return false;
					tableAddNew(merged.table(), key, idx, zv::Val::adopt(andHolder));
				}
			} else {
				markDiffering(differing, key, idx);
				bool containsSuperGlobal = pt_expr_contains_superglobal(holderExpr(holder));
				if (UNEXPECTED(EG(exception))) return false;
				if (containsSuperGlobal) continue;
				tableAddNew(merged.table(), key, idx, createMaybeHolder(holder));
			}
		}

		for (auto entry : theirs) {
			zend_string *key = entry.stringKeyOrNull();
			zend_ulong idx = entry.indexKey();

			if (pt_ht_exists(merged.table(), key, idx)) continue;
			markDiffering(differing, key, idx);
			zv::Ref holder = entry.value().deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return false;
			bool containsSuperGlobal = pt_expr_contains_superglobal(holderExpr(holder));
			if (UNEXPECTED(EG(exception))) return false;
			if (containsSuperGlobal) continue;
			tableAddNew(merged.table(), key, idx, createMaybeHolder(holder));
		}

		return true;
	}

	/* finishMerge()'s $filter closure for one holder */
	static bool filterKeepsHolder(zend_object *holder, bool *keep)
	{
		if (pt_holder_certainty_value(holder) == PT_TRI_YES) {
			*keep = true;
			return true;
		}
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *funcCallCe = pt_class(PT_CLASS_FUNC_CALL);
		zend_class_entry *virtualNodeCe = pt_class(PT_CLASS_VIRTUAL_NODE);
		if (UNEXPECTED(variableCe == NULL || funcCallCe == NULL || virtualNodeCe == NULL)) return false;
		zend_class_entry *exprCe = zv::ObjRef(holder).propAt(PT_ETH_PROP_EXPR).asObject()->ce;
		*keep = instanceof_function(exprCe, variableCe)
			|| instanceof_function(exprCe, funcCallCe)
			|| instanceof_function(exprCe, virtualNodeCe);
		return true;
	}

	/* array_filter($holders, $filter) of finishMerge() */
	static bool filterHolders(zv::TableRef input, zv::Arr &filtered)
	{
		filtered = zv::Arr::create(input.size());
		for (auto entry : input) {
			zv::Ref holder = entry.value().deref();
			if (UNEXPECTED(!pt_check_holder(holder.raw()))) return false;
			bool keep;
			if (UNEXPECTED(!filterKeepsHolder(holder.asObject(), &keep))) return false;
			if (keep) {
				tableAddNewCopy(filtered.table(), entry.stringKeyOrNull(), entry.indexKey(), holder);
			}
		}
		return true;
	}

	/* TypeCombinator::remove($fromType, $typeToRemove) */
	static zv::Val typeCombinatorRemove(zval *fromType, zval *typeToRemove)
	{
		zval retval;
		if (UNEXPECTED(!pt_type_combinator_binary("remove", sizeof("remove") - 1, fromType, typeToRemove, &retval))) return zv::Val();
		zv::Val result = zv::Val::adopt(retval);
		if (UNEXPECTED(!result.ref().isObject())) {
			zend_throw_error(NULL, "phpstan_turbo: TypeCombinator::remove did not return an object");
			return zv::Val();
		}
		return result;
	}

	/* $type->isSuperTypeOf($otherType)->result->value */
	static bool isSuperTypeOfValue(zval *type, zval *otherType, zend_long *out)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, otherType);
		if (UNEXPECTED(result.isUndef())) return false;
		if (UNEXPECTED(!result.ref().isObject())) {
			zend_throw_error(NULL, "phpstan_turbo: isSuperTypeOf did not return an object");
			return false;
		}
		int32_t resultOffset = pt_instance_prop_offset(Z_OBJCE_P(result.raw()), "result", sizeof("result") - 1);
		if (UNEXPECTED(resultOffset < 0)) {
			zend_throw_error(NULL, "phpstan_turbo: IsSuperTypeOfResult::result not found");
			return false;
		}
		zv::Ref resultProp = zv::ObjRef(result.ref().asObject()).propAtOffset((uint32_t) resultOffset).deref();
		if (UNEXPECTED(!resultProp.instanceOf(pt_ce_trinary))) {
			zend_type_error("phpstan_turbo: isSuperTypeOf() must return %s", ZSTR_VAL(pt_ce_trinary->name));
			return false;
		}
		*out = pt_trinary_value(resultProp.asObject());
		return true;
	}

	/* $type instanceof UnionType && !$type instanceof TemplateType */
	static bool isNonTemplateUnion(zval *type, bool *out)
	{
		*out = false;
		if (Z_TYPE_P(type) != IS_OBJECT || !instanceof_function(Z_OBJCE_P(type), pt_ce_union_type)) return true;
		zend_class_entry *templateTypeCe = pt_class(PT_CLASS_TEMPLATE_TYPE);
		if (UNEXPECTED(templateTypeCe == NULL && EG(exception))) return false;
		*out = templateTypeCe == NULL || !instanceof_function(Z_OBJCE_P(type), templateTypeCe);
		return true;
	}

	/* $type->isConstantArray()->yes() */
	static bool isConstantArrayYes(zval *type, bool *out)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_CONSTANT_ARRAY, 0, NULL);
		if (UNEXPECTED(result.isUndef())) return false;
		if (UNEXPECTED(!result.ref().instanceOf(pt_ce_trinary))) {
			zend_type_error("phpstan_turbo: isConstantArray() must return %s", ZSTR_VAL(pt_ce_trinary->name));
			return false;
		}
		*out = pt_trinary_value(result.ref().asObject()) == PT_TRI_YES;
		return true;
	}

	/* new ExpressionTypeHolder($expr, new ErrorType(), TrinaryLogic::createNo()) */
	static zv::Val createNoErrorHolder(zval *exprSlot)
	{
		/* the shadowing ErrorType */
		zval errorTypeRaw;
		if (UNEXPECTED(!pt_error_type_new(&errorTypeRaw))) return zv::Val();
		zv::Val errorType = zv::Val::adopt(errorTypeRaw);
		/* pt_holder_create copies the type; the local ErrorType ref is released */
		zval holder;
		pt_holder_create(&holder, exprSlot, errorType.raw(), PT_TRI_NO);
		return zv::Val::adopt(holder);
	}

	/*
	 * Appends new ConditionalExpressionHolder([$guardKey => $guardHolder], $typeHolder)
	 * under $result[$exprKey][getKey()]. Duplicates the input array into
	 * $result lazily on the first append.
	 */
	/* the cached "<guard>=<type>" key part of a guard (borrowed from prefixes); NULL = pending exception */
	static zend_string *guardKeyPrefix(zv::Arr &prefixes, zend_string *guardKey, zend_ulong guardIdx, zv::Ref guardHolder)
	{
		zval *cached = pt_ht_find(prefixes.table(), guardKey, guardIdx);
		if (cached != NULL) return Z_STR_P(cached);
		zend_string *prefix = pt_ceh_key_condition_part(guardKey, guardIdx, guardHolder.raw());
		if (UNEXPECTED(prefix == NULL)) return NULL;
		zval prefixZv;
		ZVAL_STR(&prefixZv, prefix);
		pt_ht_update(prefixes.table(), guardKey, guardIdx, &prefixZv);
		return prefix;
	}

	/* cehKey: the holder's ConditionalExpressionHolder::getKey(), the guard's
	 * key part followed by the target's, each described once by the caller */
	static bool appendConditional(zv::Arr &result, zv::TableRef input, zend_string *skey, zend_ulong idx, zend_string *guardKey, zend_ulong guardIdx, zv::Ref guardHolder, zv::Ref typeHolder, zend_string *guardPrefix, zend_string *targetSuffix)
	{
		zv::Arr conditions = zv::Arr::create(1);
		tableAddNewCopy(conditions.table(), guardKey, guardIdx, guardHolder);

		zv::Str cehKey = zv::Str::adopt(zend_string_concat2(ZSTR_VAL(guardPrefix), ZSTR_LEN(guardPrefix), ZSTR_VAL(targetSuffix), ZSTR_LEN(targetSuffix)));

		zval cehRaw;
		object_init_ex(&cehRaw, pt_ce_cond_expr_holder);
		zv::Val ceh = zv::Val::adopt(cehRaw);
		zv::ObjRef cehObj(ceh.ref().asObject());
		cehObj.propAtWrite(PT_CEH_PROP_CONDS, std::move(conditions));
		cehObj.propAtWrite(PT_CEH_PROP_TYPEHOLDER, zv::Val::copyOf(typeHolder));

		if (result.isUndef()) {
			result = zv::Arr::adoptTable(zend_array_dup(input.table()));
		}

		zval *inner = pt_ht_find(result.table(), skey, idx);
		if (inner == NULL) {
			zval newInner;
			array_init(&newInner);
			pt_ht_add_new(result.table(), skey, idx, &newInner);
			inner = pt_ht_find(result.table(), skey, idx);
		} else {
			ZVAL_DEREF(inner);
			if (UNEXPECTED(Z_TYPE_P(inner) != IS_ARRAY)) {
				zend_throw_error(NULL, "phpstan_turbo: conditional expressions entry is not an array");
				return false;
			}
			SEPARATE_ARRAY(inner);
		}

		zval cehOut = ceh.take();
		zend_hash_update(Z_ARRVAL_P(inner), cehKey.get(), &cehOut);
		return true;
	}

	/* Everything shouldInvalidate() needs to know about one invalidation. */
	struct InvalidationQuery
	{
		zval *scope;
		zval *exprPrinter;
		zend_string *exprStringToInvalidate;
		zval *expressionToInvalidate;
		zval *invalidatingClass; /* may be NULL */
		bool isThis;
		bool keepPropertyFetches;
		HashTable *preservedPropertyNames; /* may be NULL */
	};

	static bool strContains(zend_string *haystack, const char *needle, size_t len)
	{
		return zend_memnstr(ZSTR_VAL(haystack), needle, len, ZSTR_VAL(haystack) + ZSTR_LEN(haystack)) != NULL;
	}

	/*
	 * Mirrors ScopeOps::keyMayHideSubExpressions(): a '__phpstan' occurrence
	 * that does not start one of the compositional virtual-node wrappers
	 * signals a key that may textually hide its sub-expressions.
	 */
	static bool keyMayHideSubExpressions(zend_string *key)
	{
		const char *pos = ZSTR_VAL(key);
		const char *end = pos + ZSTR_LEN(key);
		for (;;) {
			const char *found = zend_memnstr(pos, "__phpstan", sizeof("__phpstan") - 1, end);
			if (found == NULL) return false;
			bool isCompositional = false;
			for (const pt_superglobal_name &candidate : pt_so_compositional_virtual_key_prefixes) {
				if ((size_t) (end - found) >= candidate.len && memcmp(found, candidate.name, candidate.len) == 0) {
					pos = found + candidate.len;
					isCompositional = true;
					break;
				}
			}
			if (!isCompositional) return true;
		}
	}

	static bool strContainsStr(zend_string *haystack, zend_string *needle)
	{
		return ZSTR_LEN(needle) <= ZSTR_LEN(haystack)
			&& zend_memnstr(ZSTR_VAL(haystack), ZSTR_VAL(needle), ZSTR_LEN(needle), ZSTR_VAL(haystack) + ZSTR_LEN(haystack)) != NULL;
	}

	/* shouldInvalidate()'s per-node callback for pt_find_first_recursive() */
	static bool invalidationMatcher(zend_object *node, void *rawCtx)
	{
		pt_find_ctx *ctx = (pt_find_ctx *) rawCtx;

		if (ctx->is_this) {
			zend_class_entry *nameCe = pt_class(PT_CLASS_NAME);
			if (UNEXPECTED(nameCe == NULL)) {
				ctx->failed = true;
				return false;
			}
			if (instanceof_function(node->ce, nameCe)) {
				/* toLowerString() in [self, static, parent]? */
				zend_function *toLower = (zend_function *) zend_hash_str_find_ptr(&PT_CE(node->ce, function_table), "tolowerstring", sizeof("tolowerstring") - 1);
				if (UNEXPECTED(toLower == NULL)) {
					ctx->failed = true;
					return false;
				}
				zval lowerRaw;
				zend_call_known_function(toLower, node, node->ce, &lowerRaw, 0, NULL, NULL);
				if (UNEXPECTED(EG(exception))) {
					ctx->failed = true;
					return false;
				}
				{
					zv::Val lower = zv::Val::adopt(lowerRaw);
					if (lower.ref().stringEquals("self")
						|| lower.ref().stringEquals("static")
						|| lower.ref().stringEquals("parent")) {
						return true;
					}
				}

				/* getClassReflection() !== null && getClassReflection()->is(resolveName($node)) */
				if (!ctx->class_reflection_fetched) {
					zend_class_entry *scopeCe = Z_OBJCE_P(ctx->scope);
					zend_function *getClassReflection = (zend_function *) zend_hash_str_find_ptr(&PT_CE(scopeCe, function_table), "getclassreflection", sizeof("getclassreflection") - 1);
					if (UNEXPECTED(getClassReflection == NULL)) {
						ctx->failed = true;
						return false;
					}
					zend_call_known_function(getClassReflection, Z_OBJ_P(ctx->scope), scopeCe, &ctx->class_reflection, 0, NULL, NULL);
					if (UNEXPECTED(EG(exception))) {
						ctx->failed = true;
						return false;
					}
					ctx->class_reflection_fetched = true;
				}
				if (Z_TYPE(ctx->class_reflection) == IS_OBJECT) {
					zend_class_entry *scopeCe = Z_OBJCE_P(ctx->scope);
					zend_function *resolveName = (zend_function *) zend_hash_str_find_ptr(&PT_CE(scopeCe, function_table), "resolvename", sizeof("resolvename") - 1);
					if (UNEXPECTED(resolveName == NULL)) {
						ctx->failed = true;
						return false;
					}
					zval resolvedRaw, nodeZv;
					ZVAL_OBJ(&nodeZv, node);
					zend_call_known_function(resolveName, Z_OBJ_P(ctx->scope), scopeCe, &resolvedRaw, 1, &nodeZv, NULL);
					if (UNEXPECTED(EG(exception))) {
						ctx->failed = true;
						return false;
					}
					zv::Val resolved = zv::Val::adopt(resolvedRaw);

					zend_class_entry *reflectionCe = Z_OBJCE(ctx->class_reflection);
					zend_function *isFn = (zend_function *) zend_hash_str_find_ptr(&PT_CE(reflectionCe, function_table), "is", sizeof("is") - 1);
					if (UNEXPECTED(isFn == NULL)) {
						ctx->failed = true;
						return false;
					}
					zval isRetRaw;
					zend_call_known_function(isFn, Z_OBJ(ctx->class_reflection), reflectionCe, &isRetRaw, 1, resolved.raw(), NULL);
					if (UNEXPECTED(EG(exception))) {
						ctx->failed = true;
						return false;
					}
					zv::Val isRet = zv::Val::adopt(isRetRaw);
					if (zend_is_true(isRet.raw())) return true;
				}
			}
		}

		if (!instanceof_function(node->ce, ctx->target_ce)) return false;

		zv::Str nodeKey = zv::Str::adopt(pt_node_key(node, ctx->expr_printer));
		if (UNEXPECTED(nodeKey.isNull())) {
			ctx->failed = true;
			return false;
		}
		return zend_string_equals(nodeKey.get(), ctx->invalidate_str);
	}

	/*
	 * Mirrors ScopeOps::isPropertyFetchChainOn(): whether $expr is a chain of
	 * property fetches rooted at the invalidated expression, state a callee
	 * that never receives the object cannot change.
	 */
	static bool isPropertyFetchChainOn(zend_object *expr, zend_string *exprStringToInvalidate, zval *exprPrinter, bool *failed)
	{
		zend_class_entry *propertyFetchCe = pt_class(PT_CLASS_PROPERTY_FETCH);
		zend_class_entry *nullsafeCe = pt_class(PT_CLASS_NULLSAFE_PROPERTY_FETCH);
		zend_class_entry *identifierCe = pt_class(PT_CLASS_IDENTIFIER);
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);

		if (UNEXPECTED(propertyFetchCe == NULL || nullsafeCe == NULL || identifierCe == NULL || variableCe == NULL)) {
			*failed = true;
			return false;
		}

		if (!instanceof_function(expr->ce, propertyFetchCe) && !instanceof_function(expr->ce, nullsafeCe)) return false;

		while (instanceof_function(expr->ce, propertyFetchCe) || instanceof_function(expr->ce, nullsafeCe)) {
			int32_t nameOffset = pt_instance_prop_offset(expr->ce, "name", sizeof("name") - 1);
			int32_t varOffset = pt_instance_prop_offset(expr->ce, "var", sizeof("var") - 1);
			if (UNEXPECTED(nameOffset < 0 || varOffset < 0)) return false;

			zv::Ref name = zv::ObjRef(expr).propAtOffset((uint32_t) nameOffset).deref();
			if (!name.isObject()) return false;
			zend_class_entry *nameCe = name.asObject()->ce;
			if (!instanceof_function(nameCe, identifierCe)) {
				if (!instanceof_function(nameCe, variableCe)) return false;
				pt_node_class_info *nameInfo = pt_get_node_class_info(nameCe);
				if (nameInfo == NULL || nameInfo->name_offset < 0) return false;
				zv::Ref variableName = zv::ObjRef(name.asObject()).propAtOffset((uint32_t) nameInfo->name_offset).deref();
				if (!variableName.isString()) return false;
			}

			zv::Ref var = zv::ObjRef(expr).propAtOffset((uint32_t) varOffset).deref();
			if (!var.isObject()) return false;
			expr = var.asObject();
		}

		zv::Str rootKey = zv::Str::adopt(pt_node_key(expr, exprPrinter));
		if (UNEXPECTED(rootKey.isNull())) {
			*failed = true;
			return false;
		}

		return zend_string_equals(rootKey.get(), exprStringToInvalidate);
	}

	/*
	 * Mirrors the preservedPropertyNames check of
	 * ScopeOps::shouldInvalidateExpression(): a property the called method
	 * cannot write, fetched directly on the invalidated expression.
	 */
	static bool isPreservedPropertyFetch(zend_object *expr, zend_string *exprStringToInvalidate, zval *exprPrinter, HashTable *preservedPropertyNames, bool *failed)
	{
		zend_class_entry *propertyFetchCe = pt_class(PT_CLASS_PROPERTY_FETCH);
		zend_class_entry *nullsafeCe = pt_class(PT_CLASS_NULLSAFE_PROPERTY_FETCH);
		zend_class_entry *identifierCe = pt_class(PT_CLASS_IDENTIFIER);

		if (UNEXPECTED(propertyFetchCe == NULL || nullsafeCe == NULL || identifierCe == NULL)) {
			*failed = true;
			return false;
		}

		if (!instanceof_function(expr->ce, propertyFetchCe) && !instanceof_function(expr->ce, nullsafeCe)) return false;

		int32_t nameOffset = pt_instance_prop_offset(expr->ce, "name", sizeof("name") - 1);
		int32_t varOffset = pt_instance_prop_offset(expr->ce, "var", sizeof("var") - 1);
		if (UNEXPECTED(nameOffset < 0 || varOffset < 0)) return false;

		zv::Ref name = zv::ObjRef(expr).propAtOffset((uint32_t) nameOffset).deref();
		if (!name.isObject() || !instanceof_function(name.asObject()->ce, identifierCe)) return false;
		int32_t identifierNameOffset = pt_instance_prop_offset(name.asObject()->ce, "name", sizeof("name") - 1);
		if (UNEXPECTED(identifierNameOffset < 0)) return false;
		zv::Ref propertyName = zv::ObjRef(name.asObject()).propAtOffset((uint32_t) identifierNameOffset).deref();
		if (!propertyName.isString()) return false;
		if (zend_symtable_find(preservedPropertyNames, propertyName.asString()) == NULL) return false;

		zv::Ref var = zv::ObjRef(expr).propAtOffset((uint32_t) varOffset).deref();
		if (!var.isObject()) return false;
		zv::Str varKey = zv::Str::adopt(pt_node_key(var.asObject(), exprPrinter));
		if (UNEXPECTED(varKey.isNull())) {
			*failed = true;
			return false;
		}

		return zend_string_equals(varKey.get(), exprStringToInvalidate);
	}

	/*
	 * The core of shouldInvalidateExpression(); $requireMoreCharacters is
	 * per-call (the conditional-holder scan passes false). Returns false and
	 * sets *failed on exception.
	 */
	static bool shouldInvalidate(const InvalidationQuery &query, zend_string *exprString, zend_object *expr, bool requireMoreCharacters, bool *failed)
	{
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *intertwinedCe = pt_class(PT_CLASS_INTERTWINED_VAR);

		if (UNEXPECTED(variableCe == NULL || intertwinedCe == NULL)) {
			*failed = true;
			return false;
		}

		/* Intertwined by-reference variables are never invalidated by their root variable */
		if (instanceof_function(expr->ce, intertwinedCe)) {
			zend_class_entry *invalidateCe = Z_OBJCE_P(query.expressionToInvalidate);
			if (instanceof_function(invalidateCe, variableCe)) {
				pt_node_class_info *invalidateInfo = pt_get_node_class_info(invalidateCe);
				if (invalidateInfo != NULL && invalidateInfo->name_offset >= 0) {
					zv::Ref invalidateName = zv::ObjRef(query.expressionToInvalidate).propAtOffset((uint32_t) invalidateInfo->name_offset).deref();
					if (invalidateName.isString()) {
						zend_string *name = invalidateName.asString();
						/* $expr->getVariableName() === name */
						int32_t variableNameOffset = pt_instance_prop_offset(expr->ce, "variableName", sizeof("variableName") - 1);
						int32_t exprOffset = pt_instance_prop_offset(expr->ce, "expr", sizeof("expr") - 1);
						int32_t assignedExprOffset = pt_instance_prop_offset(expr->ce, "assignedExpr", sizeof("assignedExpr") - 1);
						if (variableNameOffset >= 0) {
							zv::Ref variableName = zv::ObjRef(expr).propAtOffset((uint32_t) variableNameOffset).deref();
							if (variableName.isString() && zend_string_equals(variableName.asString(), name)) return false;
						}
						if (exprOffset >= 0) {
							zv::Ref innerExpr = zv::ObjRef(expr).propAtOffset((uint32_t) exprOffset).deref();
							if (innerExpr.isObject()) {
								zend_string *root = intertwinedRootVariableName(innerExpr.asObject());
								if (root != NULL && zend_string_equals(root, name)) return false;
							}
						}
						if (assignedExprOffset >= 0) {
							zv::Ref assignedExpr = zv::ObjRef(expr).propAtOffset((uint32_t) assignedExprOffset).deref();
							if (assignedExpr.isObject()) {
								zend_string *root = intertwinedRootVariableName(assignedExpr.asObject());
								if (root != NULL && zend_string_equals(root, name)) return false;
							}
						}
					}
				}
			}
		}

		if (requireMoreCharacters && zend_string_equals(query.exprStringToInvalidate, exprString)) return false;

		/* the object both sides of an alias hold may change, but they still hold the same one */
		if (requireMoreCharacters) {
			zend_class_entry *objectAliasCe = pt_class(PT_CLASS_OBJECT_ALIAS_EXPR);
			if (UNEXPECTED(objectAliasCe == NULL)) {
				*failed = true;
				return false;
			}
			if (instanceof_function(expr->ce, objectAliasCe)) {
				for (const char *side : {"expr", "aliasedExpr"}) {
					int32_t offset = pt_instance_prop_offset(expr->ce, side, strlen(side));
					if (offset < 0) continue;
					zv::Ref sideExpr = zv::ObjRef(expr).propAtOffset((uint32_t) offset).deref();
					if (!sideExpr.isObject()) continue;
					zv::Val sideKey = nodeKey(sideExpr.asObject(), query.exprPrinter);
					if (UNEXPECTED(sideKey.isUndef())) {
						*failed = true;
						return false;
					}
					if (sideKey.ref().isString() && zend_string_equals(sideKey.ref().asString(), query.exprStringToInvalidate)) return false;
				}
			}
		}

		/* Variables will not contain traversable expressions: direct compare */
		{
			pt_node_class_info *info = pt_get_node_class_info(expr->ce);
			if (info != NULL && info->is_variable && info->name_offset >= 0) {
				zv::Ref name = zv::ObjRef(expr).propAtOffset((uint32_t) info->name_offset).deref();
				if (name.isString()) {
					if (requireMoreCharacters) {
						/* a variable cannot contain more than itself, and the
						 * exact match was already rejected above - this also
						 * covers the '$this' invalidation run for every impure
						 * method call, where the substring gate cannot be used */
						return false;
					}
					return zend_string_equals(query.exprStringToInvalidate, exprString);
				}
			}
		}

		if (query.keepPropertyFetches) {
			bool isChain = isPropertyFetchChainOn(expr, query.exprStringToInvalidate, query.exprPrinter, failed);
			if (UNEXPECTED(*failed) || isChain) return false;
		}

		if (query.preservedPropertyNames != NULL) {
			bool isPreserved = isPreservedPropertyFetch(expr, query.exprStringToInvalidate, query.exprPrinter, query.preservedPropertyNames, failed);
			if (UNEXPECTED(*failed) || isPreserved) return false;
		}

		/* Compositional-key substring gate */
		if (!query.isThis
			&& !keyMayHideSubExpressions(query.exprStringToInvalidate)
			&& !strContains(query.exprStringToInvalidate, "/*", 2)
			&& !strContainsStr(exprString, query.exprStringToInvalidate)
			&& !keyMayHideSubExpressions(exprString)) {
			return false;
		}

		/* AST walk */
		{
			pt_find_ctx ctx;
			memset(&ctx, 0, sizeof(ctx));
			ctx.target_ce = Z_OBJCE_P(query.expressionToInvalidate);
			ctx.invalidate_str = query.exprStringToInvalidate;
			ctx.expr_printer = query.exprPrinter;
			ctx.is_this = query.isThis;
			ctx.scope = query.scope;
			ZVAL_UNDEF(&ctx.class_reflection);
			ctx.class_reflection_fetched = false;
			ctx.failed = false;

			zend_object *found = pt_find_first_recursive(expr, invalidationMatcher, &ctx);
			if (ctx.class_reflection_fetched) {
				zval_ptr_dtor(&ctx.class_reflection);
			}
			if (UNEXPECTED(ctx.failed)) {
				*failed = true;
				return false;
			}
			if (found == NULL) return false;
		}

		/* Post-checks calling back into the scope (rare paths) */
		if (requireMoreCharacters) {
			zend_class_entry *propertyFetchCe = pt_class(PT_CLASS_PROPERTY_FETCH);
			if (UNEXPECTED(propertyFetchCe == NULL)) {
				*failed = true;
				return false;
			}
			if (instanceof_function(expr->ce, propertyFetchCe)) {
				zval argv[2];
				bool isReadonly;
				ZVAL_OBJ(&argv[0], expr);
				ZVAL_FALSE(&argv[1]);
				if (UNEXPECTED(!pt_call_scope_bool(query.scope, "isreadonlypropertyfetch", sizeof("isreadonlypropertyfetch") - 1, 2, argv, &isReadonly))) {
					*failed = true;
					return false;
				}
				if (isReadonly) return false;
			}

			if (query.invalidatingClass != NULL && Z_TYPE_P(query.invalidatingClass) == IS_OBJECT) {
				zval argv[2];
				bool isPrivateOfOtherClass;
				ZVAL_OBJ(&argv[0], expr);
				ZVAL_COPY_VALUE(&argv[1], query.invalidatingClass);
				if (UNEXPECTED(!pt_call_scope_bool(query.scope, "isprivatepropertyofdifferentclass", sizeof("isprivatepropertyofdifferentclass") - 1, 2, argv, &isPrivateOfOtherClass))) {
					*failed = true;
					return false;
				}
				if (isPrivateOfOtherClass) return false;
			}
		}

		return true;
	}

	/* getIntertwinedRefRootVariableName()'s walk; returns a borrowed string */
	static zend_string *intertwinedRootVariableName(zend_object *expr)
	{
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *arrayDimFetchCe = pt_class(PT_CLASS_ARRAY_DIM_FETCH);

		if (UNEXPECTED(variableCe == NULL || arrayDimFetchCe == NULL)) return NULL;

		for (;;) {
			if (instanceof_function(expr->ce, variableCe)) {
				pt_node_class_info *info = pt_get_node_class_info(expr->ce);
				if (info == NULL || info->name_offset < 0) return NULL;
				zv::Ref name = zv::ObjRef(expr).propAtOffset((uint32_t) info->name_offset).deref();
				return name.isString() ? name.asString() : NULL; /* borrowed */
			}
			if (instanceof_function(expr->ce, arrayDimFetchCe)) {
				int32_t varOffset = pt_instance_prop_offset(expr->ce, "var", sizeof("var") - 1);
				if (varOffset < 0) return NULL;
				zv::Ref var = zv::ObjRef(expr).propAtOffset((uint32_t) varOffset).deref();
				if (!var.isObject()) return NULL;
				expr = var.asObject();
				continue;
			}
			return NULL;
		}
	}

	/*
	 * matchConditionalExpressions()' shared tail of both passes:
	 * $conditions[$exprString][] = $conditionalExpression and
	 * $specifiedExpressions[$exprString] = addMatchedTypeHolder(...).
	 */
	/* $candidates += $guardedBy[$exprString] ?? [] */
	static void addGuardedCandidates(zv::Arr &candidates, zv::Arr &guardedBy, zend_string *key, zend_ulong idx)
	{
		zval *targets = pt_ht_find(guardedBy.table(), key, idx);
		if (targets == NULL) return;
		zend_hash_merge(candidates.table(), Z_ARRVAL_P(targets), NULL, 0);
	}

	/* the twin's hasSpecifiedGuard(): whether the specification narrows any guard */
	static bool hasSpecifiedGuard(zv::Ref conditionHolders, zv::Arr &specified)
	{
		for (auto conditionEntry : zv::TableRef(conditionHolders.asArrayTable())) {
			if (pt_ht_exists(specified.table(), conditionEntry.stringKeyOrNull(), conditionEntry.indexKey())) return true;
		}
		return false;
	}

	/* the twin's isGuardSatisfiedByScope(): the scope certainly has the
	 * expression, with a type the guard's type is a supertype of */
	static bool isGuardSatisfiedByScope(zend_string *key, zend_ulong idx, zv::Ref guardHolder, zv::TableRef scopeTypes, bool &out)
	{
		out = false;
		zval *scopeSlot = pt_ht_find(scopeTypes.table(), key, idx);
		if (scopeSlot == NULL) return true;
		zv::Ref scopeHolder = zv::Ref(scopeSlot).deref();
		if (UNEXPECTED(!pt_check_holder(scopeHolder.raw()) || !pt_check_holder(guardHolder.raw()))) return false;
		if (pt_holder_certainty_value(scopeHolder.asObject()) != PT_TRI_YES) return true;
		zend_long superTypeOf;
		if (UNEXPECTED(!isSuperTypeOfValue(holderType(guardHolder), holderType(scopeHolder), &superTypeOf))) return false;
		out = superTypeOf == PT_TRI_YES;
		return true;
	}

	/* whether a guard of the matched holder is specified as never; a guard
	 * the specification does not narrow matched through the scope's state */
	static bool hasNeverGuard(zv::Arr &specified, zv::TableRef scopeTypes, zv::Ref conditionalExpression)
	{
		zv::Ref conditionHolders = zv::ObjRef(conditionalExpression.asObject()).propAt(PT_CEH_PROP_CONDS);
		if (UNEXPECTED(!conditionHolders.isArray())) return false;
		for (auto conditionEntry : zv::TableRef(conditionHolders.asArrayTable())) {
			zval *specifiedSlot = pt_ht_find(specified.table(), conditionEntry.stringKeyOrNull(), conditionEntry.indexKey());
			if (specifiedSlot == NULL) {
				specifiedSlot = pt_ht_find(scopeTypes.table(), conditionEntry.stringKeyOrNull(), conditionEntry.indexKey());
			}
			if (specifiedSlot == NULL) continue;
			zv::Ref specifiedHolder = zv::Ref(specifiedSlot).deref();
			if (!specifiedHolder.instanceOf(pt_ce_expr_type_holder)) continue;
			if (zv::Ref(holderType(specifiedHolder)).instanceOf(pt_ce_never_type)) return true;
		}
		return false;
	}

	static bool recordMatchedCondition(zv::Arr &conditions, zv::Arr &specified, zv::TableRef originallySpecified, zv::TableRef scopeTypes, zend_string *condKey, zend_ulong condIdx, zv::Ref conditionalExpression, zv::Ref typeHolder)
	{
		zval *group = pt_ht_find(conditions.table(), condKey, condIdx);
		if (group == NULL) {
			zval newGroup;
			array_init(&newGroup);
			pt_ht_add_new(conditions.table(), condKey, condIdx, &newGroup);
			group = pt_ht_find(conditions.table(), condKey, condIdx);
		}
		Z_ADDREF_P(conditionalExpression.raw());
		add_next_index_zval(group, conditionalExpression.raw());
		/* a holder narrows what the specification already established, so
		 * the later holders keep matching against the specification */
		if (pt_ht_exists(originallySpecified.table(), condKey, condIdx)) return true;
		/* the twin's addMatchedTypeHolder(): this holder replaces one matched
		 * earlier for the expression unless their consequents contradict,
		 * which only a holder with a guard specified as never can do */
		zval *previousSlot = pt_ht_find(specified.table(), condKey, condIdx);
		if (previousSlot != NULL && hasNeverGuard(specified, scopeTypes, conditionalExpression)) {
			zv::Ref previous = zv::Ref(previousSlot).deref();
			if (UNEXPECTED(!pt_check_holder(previous.raw()) || !pt_check_holder(typeHolder.raw()))) return false;
			zv::Args args{holderType(previous), holderType(typeHolder)};
			zv::Val intersected = pt_type_combinator_intersect(2, args);
			if (UNEXPECTED(intersected.isUndef())) return false;
			if (intersected.ref().instanceOf(pt_ce_never_type)) {
				zval combined;
				pt_holder_create(&combined, zv::ObjRef(previous.asObject()).propAt(PT_ETH_PROP_EXPR).raw(), intersected.raw(), pt_holder_certainty_value(previous.asObject()));
				pt_ht_update(specified.table(), condKey, condIdx, &combined);
				return true;
			}
		}
		Z_TRY_ADDREF_P(typeHolder.raw());
		pt_ht_update(specified.table(), condKey, condIdx, typeHolder.raw());
		return true;
	}
};

} // namespace phpstanturbo

using phpstanturbo::ScopeOps;

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

/* {{{ lifecycle (owns the scope-offsets cache) */

void pt_scope_ops_rinit()
{
	pt_scope_offsets_cache_inited = false;
}

void pt_scope_ops_rshutdown()
{
	if (pt_scope_offsets_cache_inited) {
		zend_hash_destroy(&pt_scope_offsets_cache);
		pt_scope_offsets_cache_inited = false;
	}
}

/* }}} */

static HashTable *pt_so_compositional_virtual_key_prefixes_list = nullptr;

static void pt_so_compositional_virtual_key_prefixes_constant(zval *out)
{
	pt_persistent_list_into(out, pt_so_compositional_virtual_key_prefixes_list);
}

PT_MINIT_REGISTRATION(pt_register_scope_ops)
{
	reg::Class cls("PHPStan\\Analyser\\ScopeOps");
	ptdecl::ScopeOps::declareClass(cls);
	ptdecl::ScopeOps::declareProperties(cls);
	cls.privateClassConstantLong("CONDITIONAL_EXPRESSION_GUARDS_LIMIT", PT_SO_CONDITIONAL_EXPRESSION_GUARDS_LIMIT);
	/* the native matcher and invalidation scan the holder table directly and
	 * keep no guard index, so the twin's cache size has no native use */
	cls.privateClassConstantLong("GUARD_INDEX_CACHE_LIMIT", 4);
	cls.privateClassConstantString("CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME", "containsSuperGlobal");
	pt_so_compositional_virtual_key_prefixes_list = pt_persistent_string_list(pt_so_compositional_virtual_key_prefixes, sizeof(pt_so_compositional_virtual_key_prefixes) / sizeof(pt_so_compositional_virtual_key_prefixes[0]));
	cls.privateClassConstantValue("COMPOSITIONAL_VIRTUAL_KEY_PREFIXES", pt_so_compositional_virtual_key_prefixes_constant);

	cls.method(sigs::mergeVariableHolders, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *ours, *theirs;
		zval *differing_zv = NULL;
		if (!zp::parse<zp::Ht, zp::Ht, zp::Opt<zp::Zval>>(execute_data, ours, theirs, differing_zv)) RETURN_THROWS();
		HashTable *differing = NULL;
		if (differing_zv != NULL && Z_ISREF_P(differing_zv)) {
			/* the twin declares `array &$differingKeys = []`; vivify like PHP
			 * would and write through the reference */
			zval *inner = Z_REFVAL_P(differing_zv);
			if (Z_TYPE_P(inner) != IS_ARRAY) {
				convert_to_array(inner);
			}
			SEPARATE_ARRAY(inner);
			differing = Z_ARRVAL_P(inner);
		}
		zv::Val result = ScopeOps::mergeVariableHolders(zv::TableRef(ours), zv::TableRef(theirs), differing);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::finishMerge, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *merged, *ours_expr, *theirs_expr, *ours_native, *theirs_native;
		if (!zp::parse<zp::Ht, zp::Ht, zp::Ht, zp::Ht, zp::Ht>(execute_data, merged, ours_expr, theirs_expr, ours_native, theirs_native)) RETURN_THROWS();
		zv::Val result = ScopeOps::finishMerge(zv::TableRef(merged), zv::TableRef(ours_expr), zv::TableRef(theirs_expr), zv::TableRef(ours_native), zv::TableRef(theirs_native));
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::intersectConditionalExpressions, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *ours, *theirs;
		if (!zp::parse<zp::Ht, zp::Ht>(execute_data, ours, theirs)) RETURN_THROWS();
		ScopeOps::intersectConditionalExpressions(zv::TableRef(ours), zv::TableRef(theirs)).intoReturnValue(return_value);
	});

	cls.method(sigs::invalidateExpressionEntries, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *expr_printer, *expr_to_invalidate, *invalidating_class = NULL;
		zend_string *invalidate_str;
		bool require_more_characters;
		bool keep_property_fetches = false;
		HashTable *expression_types, *native_expression_types, *conditional_expressions, *preserved_property_names = NULL;
		ZEND_PARSE_PARAMETERS_START(9, 11)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(expr_printer)
			Z_PARAM_STR(invalidate_str)
			Z_PARAM_OBJECT(expr_to_invalidate)
			Z_PARAM_BOOL(require_more_characters)
			Z_PARAM_OBJECT_OR_NULL(invalidating_class)
			Z_PARAM_ARRAY_HT(expression_types)
			Z_PARAM_ARRAY_HT(native_expression_types)
			Z_PARAM_ARRAY_HT(conditional_expressions)
			Z_PARAM_OPTIONAL
			Z_PARAM_BOOL(keep_property_fetches)
			Z_PARAM_ARRAY_HT_OR_NULL(preserved_property_names)
		ZEND_PARSE_PARAMETERS_END();
		pt_init_strs();
		zv::Val result = ScopeOps::invalidateExpressionEntries(scope, expr_printer, invalidate_str, expr_to_invalidate, require_more_characters, invalidating_class, zv::TableRef(expression_types), zv::TableRef(native_expression_types), zv::TableRef(conditional_expressions), keep_property_fetches, preserved_property_names);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::shouldInvalidateExpression, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *expr_printer, *expr_to_invalidate, *expr, *invalidating_class = NULL;
		zend_string *invalidate_str, *expr_string;
		bool require_more_characters = false;
		bool keep_property_fetches = false;
		HashTable *preserved_property_names = NULL;
		ZEND_PARSE_PARAMETERS_START(6, 10)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_OBJECT(expr_printer)
			Z_PARAM_STR(invalidate_str)
			Z_PARAM_OBJECT(expr_to_invalidate)
			Z_PARAM_OBJECT(expr)
			Z_PARAM_STR(expr_string)
			Z_PARAM_OPTIONAL
			Z_PARAM_BOOL(require_more_characters)
			Z_PARAM_OBJECT_OR_NULL(invalidating_class)
			Z_PARAM_BOOL(keep_property_fetches)
			Z_PARAM_ARRAY_HT_OR_NULL(preserved_property_names)
		ZEND_PARSE_PARAMETERS_END();
		pt_init_strs();
		bool failed = false;
		bool result = ScopeOps::shouldInvalidateExpression(scope, expr_printer, invalidate_str, expr_to_invalidate, Z_OBJ_P(expr), expr_string, require_more_characters, invalidating_class, keep_property_fetches, preserved_property_names, &failed);
		if (UNEXPECTED(failed)) RETURN_THROWS();
		RETURN_BOOL(result);
	});

	cls.method(sigs::getIntertwinedRefRootVariableName, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr;
		if (!zp::parse<zp::Obj>(execute_data, expr)) RETURN_THROWS();
		zv::Val result = ScopeOps::getIntertwinedRefRootVariableName(Z_OBJ_P(expr));
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::matchConditionalExpressions, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *conditional, *specified_input, *scope_expression_types;
		if (!zp::parse<zp::Ht, zp::Ht, zp::Ht>(execute_data, conditional, specified_input, scope_expression_types)) RETURN_THROWS();
		zv::Val result = ScopeOps::matchConditionalExpressions(zv::TableRef(conditional), zv::TableRef(specified_input), zv::TableRef(scope_expression_types));
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::conjoinBranchGuards, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *conditional, *branch_conditional, *other_conditional, *branch_types, *other_types, *merged_types, *differing;
		/* zp::parse covers fewer parameters */
		ZEND_PARSE_PARAMETERS_START(7, 7)
			Z_PARAM_ARRAY_HT(conditional)
			Z_PARAM_ARRAY_HT(branch_conditional)
			Z_PARAM_ARRAY_HT(other_conditional)
			Z_PARAM_ARRAY_HT(branch_types)
			Z_PARAM_ARRAY_HT(other_types)
			Z_PARAM_ARRAY_HT(merged_types)
			Z_PARAM_ARRAY_HT(differing)
		ZEND_PARSE_PARAMETERS_END();
		zv::Val result = ScopeOps::conjoinBranchGuards(zv::TableRef(conditional), zv::TableRef(branch_conditional), zv::TableRef(other_conditional), zv::TableRef(branch_types), zv::TableRef(other_types), zv::TableRef(merged_types), zv::TableRef(differing));
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::createConditionalExpressions, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *conditional, *ours, *theirs, *merged, *differing_keys;
		if (!zp::parse<zp::Ht, zp::Ht, zp::Ht, zp::Ht, zp::Ht>(execute_data, conditional, ours, theirs, merged, differing_keys)) RETURN_THROWS();
		zv::Val result = ScopeOps::createConditionalExpressions(zv::TableRef(conditional), zv::TableRef(ours), zv::TableRef(theirs), zv::TableRef(merged), zv::TableRef(differing_keys));
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::nodeKey, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *node, *expr_printer;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, node, expr_printer)) RETURN_THROWS();
		zv::Val result = ScopeOps::nodeKey(Z_OBJ_P(node), expr_printer);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::getTypeFromCache, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *node, *key_out;
		if (!zp::parse<zp::Obj, zp::Obj, zp::Zval>(execute_data, scope, node, key_out)) RETURN_THROWS();
		zend_string *key = NULL;
		zv::Val result = ScopeOps::getTypeFromCache(scope, Z_OBJ_P(node), &key);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		if (key != NULL) {
			/* hand the computed key to the by-ref parameter (hit and miss) */
			if (Z_ISREF_P(key_out)) {
				ZEND_TRY_ASSIGN_REF_STR(key_out, key);
			} else {
				zend_string_release(key);
			}
		}
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::hasVariableType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope;
		zend_string *variable_name;
		if (!zp::parse<zp::Obj, zp::Str>(execute_data, scope, variable_name)) RETURN_THROWS();
		zv::Val result = ScopeOps::hasVariableType(scope, variable_name);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::scopeWith, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope;
		HashTable *expression_types, *native_expression_types, *conditional_expressions;
		HashTable *currently_assigned, *currently_allowed_undefined, *in_function_calls_stack;
		bool in_first_level_statement, after_extract_call;
		ZEND_PARSE_PARAMETERS_START(9, 9)
			Z_PARAM_OBJECT(scope)
			Z_PARAM_ARRAY_HT(expression_types)
			Z_PARAM_ARRAY_HT(native_expression_types)
			Z_PARAM_ARRAY_HT(conditional_expressions)
			Z_PARAM_ARRAY_HT(currently_assigned)
			Z_PARAM_ARRAY_HT(currently_allowed_undefined)
			Z_PARAM_ARRAY_HT(in_function_calls_stack)
			Z_PARAM_BOOL(in_first_level_statement)
			Z_PARAM_BOOL(after_extract_call)
		ZEND_PARSE_PARAMETERS_END();
		zv::Val result = ScopeOps::scopeWith(scope, expression_types, native_expression_types, conditional_expressions, currently_assigned, currently_allowed_undefined, in_function_calls_stack, in_first_level_statement, after_extract_call);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::invalidateMethodsOnExpression, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *expr_printer;
		zend_string *invalidate_str;
		HashTable *expression_types, *native_expression_types, *conditional_expressions;
		if (!zp::parse<zp::Obj, zp::Str, zp::Ht, zp::Ht, zp::Ht>(execute_data, expr_printer, invalidate_str, expression_types, native_expression_types, conditional_expressions)) RETURN_THROWS();
		pt_init_strs();
		zv::Val result = ScopeOps::invalidateMethodsOnExpression(expr_printer, invalidate_str, zv::TableRef(expression_types), zv::TableRef(native_expression_types), zv::TableRef(conditional_expressions));
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::expressionTypeByKey, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *node;
		zend_string *expr_string;
		if (!zp::parse<zp::Obj, zp::Obj, zp::Str>(execute_data, scope, node, expr_string)) RETURN_THROWS();
		zv::Val result = ScopeOps::expressionTypeByKey(scope, Z_OBJ_P(node), expr_string);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::hasExpressionType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *scope, *node, *expr_printer;
		if (!zp::parse<zp::Obj, zp::Obj, zp::Obj>(execute_data, scope, node, expr_printer)) RETURN_THROWS();
		zv::Val result = ScopeOps::hasExpressionType(scope, Z_OBJ_P(node), expr_printer);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.shadow(&pt_ce_scope_ops);
	(void) pt_ce_scope_ops;
}

/* }}} */

/* {{{ direct entries for the native MutatingScope (MutatingScope.cpp): the
 * bodies the twin reaches through ScopeOps::hasVariableType() /
 * ScopeOps::hasExpressionType() static calls, without the method-call ABI */

zv::Val pt_scope_ops_has_variable_type(zval *scope, zend_string *variableName)
{
	return ScopeOps::hasVariableType(scope, variableName);
}

zv::Val pt_scope_ops_has_expression_type(zval *scope, zend_object *node, zval *exprPrinter)
{
	return ScopeOps::hasExpressionType(scope, node, exprPrinter);
}

zv::Val pt_scope_ops_get_type_from_cache(zval *scope, zend_object *node, zend_string **keyOut)
{
	return ScopeOps::getTypeFromCache(scope, node, keyOut);
}

zv::Val pt_scope_ops_expression_type_by_key(zval *scope, zend_object *node, zend_string *exprString)
{
	return ScopeOps::expressionTypeByKey(scope, node, exprString);
}

zv::Val pt_scope_ops_scope_with(zval *scope, HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions, HashTable *currentlyAssignedExpressions, HashTable *currentlyAllowedUndefinedExpressions, HashTable *inFunctionCallsStack, bool inFirstLevelStatement, bool afterExtractCall)
{
	return ScopeOps::scopeWith(scope, expressionTypes, nativeExpressionTypes, conditionalExpressions, currentlyAssignedExpressions, currentlyAllowedUndefinedExpressions, inFunctionCallsStack, inFirstLevelStatement, afterExtractCall);
}

zv::Val pt_scope_ops_invalidate_expression_entries(zval *scope, zval *exprPrinter, zend_string *exprStringToInvalidate, zval *expressionToInvalidate, bool requireMoreCharacters, zval *invalidatingClass, HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions, bool keepPropertyFetches, HashTable *preservedPropertyNames)
{
	pt_init_strs();
	return ScopeOps::invalidateExpressionEntries(scope, exprPrinter, exprStringToInvalidate, expressionToInvalidate, requireMoreCharacters, invalidatingClass, zv::TableRef(expressionTypes), zv::TableRef(nativeExpressionTypes), zv::TableRef(conditionalExpressions), keepPropertyFetches, preservedPropertyNames);
}

zv::Val pt_scope_ops_invalidate_methods_on_expression(zval *exprPrinter, zend_string *exprStringToInvalidate, HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions)
{
	pt_init_strs();
	return ScopeOps::invalidateMethodsOnExpression(exprPrinter, exprStringToInvalidate, zv::TableRef(expressionTypes), zv::TableRef(nativeExpressionTypes), zv::TableRef(conditionalExpressions));
}

zv::Val pt_scope_ops_intertwined_ref_root_variable_name(zend_object *expr)
{
	return ScopeOps::getIntertwinedRefRootVariableName(expr);
}

zv::Val pt_scope_ops_match_conditional_expressions(HashTable *conditionalExpressions, HashTable *specifiedExpressions, HashTable *scopeExpressionTypes)
{
	return ScopeOps::matchConditionalExpressions(zv::TableRef(conditionalExpressions), zv::TableRef(specifiedExpressions), zv::TableRef(scopeExpressionTypes));
}

zv::Val pt_scope_ops_merge_variable_holders(HashTable *ourVariableTypeHolders, HashTable *theirVariableTypeHolders, HashTable *differingKeys)
{
	return ScopeOps::mergeVariableHolders(zv::TableRef(ourVariableTypeHolders), zv::TableRef(theirVariableTypeHolders), differingKeys);
}

zv::Val pt_scope_ops_finish_merge(HashTable *mergedExpressionTypes, HashTable *ourExpressionTypes, HashTable *theirExpressionTypes, HashTable *ourNativeExpressionTypes, HashTable *theirNativeExpressionTypes)
{
	return ScopeOps::finishMerge(zv::TableRef(mergedExpressionTypes), zv::TableRef(ourExpressionTypes), zv::TableRef(theirExpressionTypes), zv::TableRef(ourNativeExpressionTypes), zv::TableRef(theirNativeExpressionTypes));
}

zv::Val pt_scope_ops_intersect_conditional_expressions(HashTable *ourConditionalExpressions, HashTable *theirConditionalExpressions)
{
	return ScopeOps::intersectConditionalExpressions(zv::TableRef(ourConditionalExpressions), zv::TableRef(theirConditionalExpressions));
}

zv::Val pt_scope_ops_conjoin_branch_guards(HashTable *conditionalExpressions, HashTable *branchConditionalExpressions, HashTable *otherConditionalExpressions, HashTable *branchExpressionTypes, HashTable *otherExpressionTypes, HashTable *mergedExpressionTypes, HashTable *differingKeys)
{
	return ScopeOps::conjoinBranchGuards(zv::TableRef(conditionalExpressions), zv::TableRef(branchConditionalExpressions), zv::TableRef(otherConditionalExpressions), zv::TableRef(branchExpressionTypes), zv::TableRef(otherExpressionTypes), zv::TableRef(mergedExpressionTypes), zv::TableRef(differingKeys));
}

zv::Val pt_scope_ops_create_conditional_expressions(HashTable *conditionalExpressions, HashTable *ourExpressionTypes, HashTable *theirExpressionTypes, HashTable *mergedExpressionTypes, HashTable *differingKeys)
{
	return ScopeOps::createConditionalExpressions(zv::TableRef(conditionalExpressions), zv::TableRef(ourExpressionTypes), zv::TableRef(theirExpressionTypes), zv::TableRef(mergedExpressionTypes), zv::TableRef(differingKeys));
}

bool pt_scope_ops_should_invalidate_expression(zval *scope, zval *exprPrinter, zend_string *exprStringToInvalidate, zval *exprToInvalidate, zend_object *expr, zend_string *exprString, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, HashTable *preservedPropertyNames, bool *failed)
{
	pt_init_strs();
	return ScopeOps::shouldInvalidateExpression(scope, exprPrinter, exprStringToInvalidate, exprToInvalidate, expr, exprString, requireMoreCharacters, invalidatingClass, keepPropertyFetches, preservedPropertyNames, failed);
}

/* }}} */
