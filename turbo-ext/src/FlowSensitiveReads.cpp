/*
 * PHPStanTurbo\FlowSensitiveReads — native implementation of
 * PHPStan\Analyser\Generics\FlowSensitiveReads.
 *
 * The values a read out of an object whose template argument is being
 * inferred sees where it happens. Mutable: one per body, through all of its
 * observation walks; state lives in the twin's three slots ($walk, $reads,
 * $inferredInitialTypes), changed in place. StatementsHandler.cpp creates it
 * and starts its walks, MethodCallHandler.cpp asks it and records into it, and
 * TemplateArgumentFrame.cpp carries it.
 */

#include "support.h"
#include "generated/FlowSensitiveReads.h"

namespace slots = ptdecl::FlowSensitiveReads::slot;
namespace sigs = ptdecl::FlowSensitiveReads::sig;
#include "zv.h"
#include "TypeTraits.h"
#include "Engine.h"

zend_class_entry *pt_ce_flow_sensitive_reads = nullptr;

namespace {

/* the twin's ParentStmtTypesVisitor::ATTRIBUTE_NAME */
constexpr const char pt_fsr_parent_stmt_types[] = "parentStmtTypes";

/* the twin's LOOP_STATEMENTS */
constexpr const char *pt_fsr_loop_statements[] = {
	"PhpParser\\Node\\Stmt\\For_",
	"PhpParser\\Node\\Stmt\\Foreach_",
	"PhpParser\\Node\\Stmt\\While_",
	"PhpParser\\Node\\Stmt\\Do_",
	"PhpParser\\Node\\Expr\\Closure",
};

/* in_array($className, self::LOOP_STATEMENTS, true) */
bool isLoopStatement(zend_string *className)
{
	for (const char *loopStatement : pt_fsr_loop_statements) {
		if (zend_string_equals_cstr(className, loopStatement, strlen(loopStatement))) return true;
	}
	return false;
}

/* the private LOOP_STATEMENTS constant: an immutable list of interned strings */
void loopStatementsConstant(zval *out)
{
	uint32_t count = sizeof(pt_fsr_loop_statements) / sizeof(pt_fsr_loop_statements[0]);
	HashTable *list = (HashTable *) pemalloc(sizeof(HashTable), 1);
	zend_hash_init(list, count, NULL, NULL, 1);
	zend_hash_real_init_packed(list);
	for (const char *loopStatement : pt_fsr_loop_statements) {
		zval value;
		ZVAL_INTERNED_STR(&value, zend_string_init_interned(loopStatement, strlen(loopStatement), 1));
		zend_hash_next_index_insert_new(list, &value);
	}
	GC_ADD_FLAGS(list, IS_ARRAY_IMMUTABLE);
	GC_SET_REFCOUNT(list, 2);
	ZVAL_ARR(out, list);
	Z_TYPE_INFO_P(out) = IS_ARRAY;
}

/* key(): spl_object_id($marker->getSite()) . '#' . $marker->getTemplateName();
 * NULL = pending exception */
zend_string *markerKey(zval *marker)
{
	zval *site = pt_unresolved_template_argument_type_site(marker);
	if (UNEXPECTED(site == NULL)) return NULL;
	zv::Val templateName = pt_unresolved_template_argument_type_get_template_name(marker);
	if (UNEXPECTED(templateName.isUndef())) return NULL;
	if (UNEXPECTED(!templateName.ref().isString())) {
		zend_type_error("Unsupported operand types: string . %s", zend_zval_value_name(templateName.raw()));
		return NULL;
	}
	return zend_strpprintf(0, "%u#%s", Z_OBJ_HANDLE_P(site), Z_STRVAL_P(templateName.raw()));
}

void collectKeysCallback(zval *keys, zval *state1, uint32_t argc, zval *argv, zval *return_value);
void collectMarkersCallback(zval *markers, zval *state1, uint32_t argc, zval *argv, zval *return_value);
void siteArgumentsCallback(zval *markers, zval *state1, uint32_t argc, zval *argv, zval *return_value);
void containsErrorTypeCallback(zval *contains, zval *state1, uint32_t argc, zval *argv, zval *return_value);

/* containsErrorType(); false = pending exception */
[[nodiscard]] bool containsErrorType(zval *type, bool &out)
{
	zval contains;
	ZVAL_FALSE(&contains);
	zv::Val callback = pt_type_native_callback(containsErrorTypeCallback, &contains, NULL);
	if (UNEXPECTED(callback.isUndef())) return false;
	zv::Val mapped = pt_type_traverser_map_of(type, callback.raw());
	if (UNEXPECTED(mapped.isUndef())) return false;
	out = Z_TYPE_P(pt_type_native_callback_state(callback.raw(), 0)) == IS_TRUE;
	return true;
}
void reachingWritesCallback(zval *self, zval *state1, uint32_t argc, zval *argv, zval *return_value);

/* the facts loop of withReachingWrites(): $writes and $sent of the keys in
 * $keys */
struct FactsData
{
	HashTable *keys;
	zv::Arr writes;
	zv::Arr sent;
};

bool collectFact(void *data, zval *fact);

} // namespace

namespace phpstanturbo {

/* Mirrors PHPStan\Analyser\Generics\FlowSensitiveReads. */
class FlowSensitiveReads
{
public:
	explicit FlowSensitiveReads(zend_object *self) : self(self) {}

	/* new self() */
	static zv::Val create()
	{
		zval object;
		if (UNEXPECTED(object_init_ex(&object, pt_ce_flow_sensitive_reads) != SUCCESS)) return zv::Val();
		return zv::Val::adopt(object);
	}

	/* Mirrors startWalk(): $this->walk++ */
	void startWalk() const
	{
		zval *walk = OBJ_PROP_NUM(self, slots::walk);
		ZVAL_LONG(walk, Z_LVAL_P(walk) + 1);
	}

	zend_long walk() const { return Z_LVAL_P(OBJ_PROP_NUM(self, slots::walk)); }

	/* Mirrors isStraightLine(); false = pending exception */
	[[nodiscard]] static bool isStraightLine(zval *stmt, zval *scope, bool &out)
	{
		bool inAnonymousFunction;
		if (UNEXPECTED(!pt_mutating_scope_is_in_anonymous_function(Z_OBJ_P(scope), inAnonymousFunction))) return false;
		if (inAnonymousFunction || isLoopStatement(Z_OBJCE_P(stmt)->name)) {
			out = false;
			return true;
		}
		zv::Val parentTypes = pt_engine_node_get_attribute(Z_OBJ_P(stmt), pt_fsr_parent_stmt_types, sizeof(pt_fsr_parent_stmt_types) - 1);
		if (UNEXPECTED(parentTypes.isUndef())) return false;
		out = true;
		if (!parentTypes.ref().isArray()) return true;
		for (auto entry : zv::ArrRef(parentTypes.raw())) {
			zval *parentType = entry.value().deref().raw();
			if (Z_TYPE_P(parentType) == IS_STRING && isLoopStatement(Z_STR_P(parentType))) {
				out = false;
				return true;
			}
		}
		return true;
	}

	/* Mirrors withReachingWrites(); UNDEF = pending exception */
	zv::Val withReachingWrites(zval *object, zval *scope) const
	{
		int hasMarker = pt_type_has_unresolved_template_argument(object);
		if (UNEXPECTED(hasMarker < 0)) return zv::Val();
		if (hasMarker == 0) return zv::Val::copyOf(zv::Ref(object));
		zv::Val constraints = pt_mutating_scope_get_template_argument_constraints(Z_OBJ_P(scope));
		if (UNEXPECTED(constraints.isUndef())) return zv::Val();
		if (constraints.isNull()) {
			constraints = pt_template_argument_constraints_create_empty();
			if (UNEXPECTED(constraints.isUndef())) return zv::Val();
		}

		zv::Val keys(zv::Arr::create(0));
		zv::Val keysCallback = pt_type_native_callback(collectKeysCallback, keys.raw(), NULL);
		if (UNEXPECTED(keysCallback.isUndef())) return zv::Val();
		zv::Val traversed = pt_type_traverser_map_of(object, keysCallback.raw());
		if (UNEXPECTED(traversed.isUndef())) return zv::Val();
		zval *collected = pt_type_native_callback_state(keysCallback.raw(), 0);
		if (zend_hash_num_elements(Z_ARRVAL_P(collected)) == 0) return zv::Val::copyOf(zv::Ref(object));

		FactsData data{Z_ARRVAL_P(collected), zv::Arr::create(0), zv::Arr::create(0)};
		if (UNEXPECTED(!pt_template_argument_constraints_facts(constraints.raw(), collectFact, &data))) return zv::Val();

		// a later walk starts the argument from its earlier resolution (see
		// StatementsHandler::reobserveWidenedTemplateArguments()), which the
		// reads outside of loops do not see: they start from the inferred type
		zv::Arr state = zv::Arr::create(2);
		state.push(std::move(data.writes));
		state.push(std::move(data.sent));
		zv::Val stateValue(std::move(state));
		zval selfValue;
		ZVAL_OBJ(&selfValue, self);
		zv::Val callback = pt_type_native_callback(reachingWritesCallback, &selfValue, stateValue.raw());
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		return pt_type_traverser_map_of(object, callback.raw());
	}

	/* Mirrors withSiteArguments(); UNDEF = pending exception */
	static zv::Val withSiteArguments(zval *readType, zval *object)
	{
		int hasMarker = pt_type_has_unresolved_template_argument(readType);
		if (UNEXPECTED(hasMarker < 0)) return zv::Val();
		if (hasMarker == 0) return zv::Val::copyOf(zv::Ref(readType));

		zv::Val markers(zv::Arr::create(0));
		zv::Val markersCallback = pt_type_native_callback(collectMarkersCallback, markers.raw(), NULL);
		if (UNEXPECTED(markersCallback.isUndef())) return zv::Val();
		zv::Val traversed = pt_type_traverser_map_of(object, markersCallback.raw());
		if (UNEXPECTED(traversed.isUndef())) return zv::Val();
		zval *collected = pt_type_native_callback_state(markersCallback.raw(), 0);

		zv::Val callback = pt_type_native_callback(siteArgumentsCallback, collected, NULL);
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		return pt_type_traverser_map_of(readType, callback.raw());
	}

	/* the traversal of withReachingWrites() at a marker of the object: the
	 * marker with what the read sees as its initial type, or the marker
	 * itself; UNDEF = pending exception */
	zv::Val markerWithReachingWrites(zval *marker, HashTable *writes, HashTable *sent) const
	{
		zv::Str key = zv::Str::adopt(markerKey(marker));
		if (UNEXPECTED(key.get() == NULL)) return zv::Val();
		bool closureSignature;
		if (UNEXPECTED(!pt_unresolved_template_argument_type_is_closure_signature(marker, closureSignature))) return zv::Val();
		if (closureSignature || zend_symtable_find(sent, key.get()) != NULL) return zv::Val::copyOf(zv::Ref(marker));

		zval *inferred = OBJ_PROP_NUM(self, slots::inferredInitialTypes);
		if (walk() == 1 && zend_symtable_find(Z_ARRVAL_P(inferred), key.get()) == NULL) {
			zv::Val initialType = pt_unresolved_template_argument_type_get_initial_type(marker);
			if (UNEXPECTED(initialType.isUndef())) return zv::Val();
			zval value = initialType.take();
			// raw form: the slot is changed in place, as `$this->inferredInitialTypes[$key] = ...`
			SEPARATE_ARRAY(inferred);
			zend_symtable_update(Z_ARRVAL_P(inferred), key.get(), &value);
		}
		zval *initial = zend_symtable_find(Z_ARRVAL_P(inferred), key.get());
		if (initial == NULL) return zv::Val::copyOf(zv::Ref(marker));

		zv::Arr seen = zv::Arr::create(0);
		if (Z_TYPE_P(initial) != IS_NULL) seen.push(zv::Ref(initial));
		zval *keyWrites = zend_symtable_find(writes, key.get());
		if (keyWrites != NULL) {
			for (auto entry : zv::ArrRef(keyWrites)) {
				seen.push(entry.value().deref());
			}
		}
		HashTable *seenTable = seen.table();
		uint32_t seenCount = zend_hash_num_elements(seenTable);
		if (seenCount == 0) return zv::Val::copyOf(zv::Ref(marker));

		zv::Val union_ = EXPECTED(HT_IS_PACKED(seenTable) && seenTable->nNumUsed == seenCount)
			? pt_type_combinator_union(seenCount, seenTable->arPacked)
			: pt_type_combinator_call_spread(PT_LC("union"), seenTable);
		if (UNEXPECTED(union_.isUndef())) return zv::Val();
		zv::Val seenType = pt_unresolved_template_argument_type_unwrap_bare(union_.raw());
		if (UNEXPECTED(seenType.isUndef())) return zv::Val();
		if (instanceof_function(Z_OBJCE_P(seenType.raw()), pt_ce_unresolved_template_argument_type)) return zv::Val::copyOf(zv::Ref(marker));
		zv::Val delegate = pt_unresolved_template_argument_type_get_delegate(marker);
		if (UNEXPECTED(delegate.isUndef())) return zv::Val();
		int equal = pt_type_call_is_true(Z_OBJ_P(seenType.raw()), PT_LC("equals"), 1, delegate.raw());
		if (UNEXPECTED(equal < 0)) return zv::Val();
		if (equal) return zv::Val::copyOf(zv::Ref(marker));

		return pt_unresolved_template_argument_type_with_initial_type(marker, seenType.raw());
	}

	/* Mirrors record() */
	void record(zval *call, zval *type) const
	{
		zend_ulong id = Z_OBJ_HANDLE_P(call);
		zval *reads = OBJ_PROP_NUM(self, slots::reads);
		zv::Val recordedType;
		zval *recorded = zend_hash_index_find(Z_ARRVAL_P(reads), id);
		if (recorded != NULL && Z_TYPE_P(recorded) == IS_ARRAY && sameWalk(recorded)) {
			zval *recordedRead = zend_hash_index_find(Z_ARRVAL_P(recorded), 1);
			if (recordedRead != NULL) {
				zv::Args unionArgv{recordedRead, type};
				recordedType = pt_type_combinator_union(2, unionArgv);
				if (UNEXPECTED(recordedType.isUndef())) return;
				type = recordedType.raw();
			}
		}
		zv::Arr read = zv::Arr::create(3);
		read.push(zv::Ref(call));
		read.push(zv::Ref(type));
		zval walkValue;
		ZVAL_LONG(&walkValue, walk());
		read.push(zv::Ref(&walkValue));
		zval value = zv::Val(std::move(read)).take();
		// raw form: the slot is changed in place, as `$this->reads[$id] = ...`
		SEPARATE_ARRAY(reads);
		zend_hash_index_update(Z_ARRVAL_P(reads), id, &value);
	}

	/* Mirrors forget() */
	void forget(zval *call) const
	{
		zend_ulong id = Z_OBJ_HANDLE_P(call);
		zval *reads = OBJ_PROP_NUM(self, slots::reads);
		zval *recorded = zend_hash_index_find(Z_ARRVAL_P(reads), id);
		if (recorded == NULL || Z_TYPE_P(recorded) == IS_NULL || (Z_TYPE_P(recorded) == IS_ARRAY && sameWalk(recorded))) return;
		SEPARATE_ARRAY(reads);
		zend_hash_index_del(Z_ARRVAL_P(reads), id);
	}

	/* Mirrors getReads(): the slot */
	zv::Val getReads() const { return zv::Val::copyOf(zv::Ref(OBJ_PROP_NUM(self, slots::reads))); }

	/* whether $this->reads is not [] */
	bool hasReads() const { return zend_hash_num_elements(Z_ARRVAL_P(OBJ_PROP_NUM(self, slots::reads))) != 0; }

private:
	zend_object *self;

	/* $recorded[2] === $this->walk */
	bool sameWalk(zval *recorded) const
	{
		zval *recordedWalk = zend_hash_index_find(Z_ARRVAL_P(recorded), 2);
		return recordedWalk != NULL && Z_TYPE_P(recordedWalk) == IS_LONG && Z_LVAL_P(recordedWalk) == walk();
	}
};

} // namespace phpstanturbo

using phpstanturbo::FlowSensitiveReads;

namespace {

/* withReachingWrites()'s first traversal: static function (Type $type,
 * callable $traverse) use (&$keys): Type — the keys in the first state slot */
void collectKeysCallback(zval *keys, zval *state1, uint32_t argc, zval *argv, zval *return_value)
{
	(void) state1;
	if (UNEXPECTED(argc < 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
		zend_type_error("FlowSensitiveReads traversal: expected (Type $type, callable $traverse)");
		return;
	}
	zval *type = &argv[0];
	if (instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) {
		bool closureSignature;
		if (UNEXPECTED(!pt_unresolved_template_argument_type_is_closure_signature(type, closureSignature))) return;
		if (!closureSignature) {
			zv::Str key = zv::Str::adopt(markerKey(type));
			if (UNEXPECTED(key.get() == NULL)) return;
			zval value;
			ZVAL_TRUE(&value);
			SEPARATE_ARRAY(keys);
			zend_symtable_update(Z_ARRVAL_P(keys), key.get(), &value);
		}
		ZVAL_COPY(return_value, type);
		return;
	}
	zv::Val traversed = pt_type_call_callable(&argv[1], 1, type);
	if (UNEXPECTED(traversed.isUndef())) return;
	traversed.intoReturnValue(return_value);
}

/* withSiteArguments()'s first traversal: static function (Type $type,
 * callable $traverse) use (&$markers): Type — the markers by key in the
 * first state slot */
void collectMarkersCallback(zval *markers, zval *state1, uint32_t argc, zval *argv, zval *return_value)
{
	(void) state1;
	if (UNEXPECTED(argc < 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
		zend_type_error("FlowSensitiveReads traversal: expected (Type $type, callable $traverse)");
		return;
	}
	zval *type = &argv[0];
	if (instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) {
		zv::Str key = zv::Str::adopt(markerKey(type));
		if (UNEXPECTED(key.get() == NULL)) return;
		SEPARATE_ARRAY(markers);
		Z_TRY_ADDREF_P(type);
		zend_symtable_update(Z_ARRVAL_P(markers), key.get(), type);
		ZVAL_COPY(return_value, type);
		return;
	}
	zv::Val traversed = pt_type_call_callable(&argv[1], 1, type);
	if (UNEXPECTED(traversed.isUndef())) return;
	traversed.intoReturnValue(return_value);
}

/* withSiteArguments()'s second traversal: static function (Type $type,
 * callable $traverse) use ($markers): Type — the markers by key in the first
 * state slot */
void siteArgumentsCallback(zval *markers, zval *state1, uint32_t argc, zval *argv, zval *return_value)
{
	(void) state1;
	if (UNEXPECTED(argc < 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
		zend_type_error("FlowSensitiveReads traversal: expected (Type $type, callable $traverse)");
		return;
	}
	zval *type = &argv[0];
	if (instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) {
		zv::Str key = zv::Str::adopt(markerKey(type));
		if (UNEXPECTED(key.get() == NULL)) return;
		zval *marker = zend_symtable_find(Z_ARRVAL_P(markers), key.get());
		ZVAL_COPY(return_value, marker != NULL ? marker : type);
		return;
	}
	zv::Val traversed = pt_type_call_callable(&argv[1], 1, type);
	if (UNEXPECTED(traversed.isUndef())) return;
	traversed.intoReturnValue(return_value);
}

/* containsErrorType()'s traversal: static function (Type $type, callable
 * $traverse) use (&$contains): Type — $contains in the first state slot */
void containsErrorTypeCallback(zval *contains, zval *state1, uint32_t argc, zval *argv, zval *return_value)
{
	(void) state1;
	if (UNEXPECTED(argc < 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
		zend_type_error("FlowSensitiveReads traversal: expected (Type $type, callable $traverse)");
		return;
	}
	zval *type = &argv[0];
	if (Z_TYPE_P(contains) == IS_TRUE || instanceof_function(Z_OBJCE_P(type), pt_ce_error_type)) {
		ZVAL_TRUE(contains);
		ZVAL_COPY(return_value, type);
		return;
	}
	zv::Val traversed = pt_type_call_callable(&argv[1], 1, type);
	if (UNEXPECTED(traversed.isUndef())) return;
	traversed.intoReturnValue(return_value);
}

/* withReachingWrites()'s second traversal: function (Type $type, callable
 * $traverse) use ($writes, $sent): Type — $this in the first state slot,
 * [$writes, $sent] in the second */
void reachingWritesCallback(zval *self, zval *state1, uint32_t argc, zval *argv, zval *return_value)
{
	if (UNEXPECTED(argc < 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
		zend_type_error("FlowSensitiveReads traversal: expected (Type $type, callable $traverse)");
		return;
	}
	zval *type = &argv[0];
	if (!instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) {
		zv::Val traversed = pt_type_call_callable(&argv[1], 1, type);
		if (UNEXPECTED(traversed.isUndef())) return;
		traversed.intoReturnValue(return_value);
		return;
	}
	zval *writes = zend_hash_index_find(Z_ARRVAL_P(state1), 0);
	zval *sent = zend_hash_index_find(Z_ARRVAL_P(state1), 1);
	zv::Val marker = FlowSensitiveReads(Z_OBJ_P(self)).markerWithReachingWrites(type, Z_ARRVAL_P(writes), Z_ARRVAL_P(sent));
	if (UNEXPECTED(marker.isUndef())) return;
	marker.intoReturnValue(return_value);
}

/* one fact of withReachingWrites()'s loop over $constraints->getFacts() */
bool collectFact(void *data, zval *fact)
{
	FactsData *facts = static_cast<FactsData *>(data);
	if (UNEXPECTED(Z_TYPE_P(fact) != IS_ARRAY)) return true;
	zval *marker = zend_hash_index_find(Z_ARRVAL_P(fact), 0);
	zval *type = zend_hash_index_find(Z_ARRVAL_P(fact), 1);
	zval *variance = zend_hash_index_find(Z_ARRVAL_P(fact), 2);
	zval *unconstraining = zend_hash_index_find(Z_ARRVAL_P(fact), 3);
	if (UNEXPECTED(marker == NULL || type == NULL || variance == NULL || unconstraining == NULL || Z_TYPE_P(marker) != IS_OBJECT)) return true;
	zv::Str key = zv::Str::adopt(markerKey(marker));
	if (UNEXPECTED(key.get() == NULL)) return false;
	if (zend_symtable_find(facts->keys, key.get()) == NULL) return true;
	// sent to a parameter or a property, the object can be written to
	// where the read does not see it: the read sees the whole argument
	if (Z_TYPE_P(variance) != IS_NULL || zend_is_true(unconstraining)) {
		zval value;
		ZVAL_TRUE(&value);
		zend_symtable_update(facts->sent.table(), key.get(), &value);
		return true;
	}
	// a value the body failed to compute is never stored - the solver
	// skips it too (TemplateArgumentSolver::containsErrorType())
	if (Z_TYPE_P(type) == IS_NULL) return true;
	bool failed;
	if (UNEXPECTED(!containsErrorType(type, failed))) return false;
	if (failed) return true;
	zval *keyWrites = zend_symtable_find(facts->writes.table(), key.get());
	if (keyWrites == NULL) {
		zval empty;
		ZVAL_EMPTY_ARRAY(&empty);
		keyWrites = zend_symtable_update(facts->writes.table(), key.get(), &empty);
	}
	SEPARATE_ARRAY(keyWrites);
	Z_TRY_ADDREF_P(type);
	zend_hash_next_index_insert(Z_ARRVAL_P(keyWrites), type);
	return true;
}

} // namespace

/* {{{ exported helpers: the shadowing class for native callers */

zv::Val pt_flow_sensitive_reads_new()
{
	return FlowSensitiveReads::create();
}

void pt_flow_sensitive_reads_start_walk(zval *reads)
{
	FlowSensitiveReads(Z_OBJ_P(reads)).startWalk();
}

bool pt_flow_sensitive_reads_is_straight_line(zval *stmt, zval *scope, bool &out)
{
	return FlowSensitiveReads::isStraightLine(stmt, scope, out);
}

zv::Val pt_flow_sensitive_reads_with_reaching_writes(zval *reads, zval *object, zval *scope)
{
	return FlowSensitiveReads(Z_OBJ_P(reads)).withReachingWrites(object, scope);
}

zv::Val pt_flow_sensitive_reads_with_site_arguments(zval *readType, zval *object)
{
	return FlowSensitiveReads::withSiteArguments(readType, object);
}

bool pt_flow_sensitive_reads_record(zval *reads, zval *call, zval *type)
{
	FlowSensitiveReads(Z_OBJ_P(reads)).record(call, type);
	return !EG(exception);
}

void pt_flow_sensitive_reads_forget(zval *reads, zval *call)
{
	FlowSensitiveReads(Z_OBJ_P(reads)).forget(call);
}

zv::Val pt_flow_sensitive_reads_get_reads(zval *reads)
{
	return FlowSensitiveReads(Z_OBJ_P(reads)).getReads();
}

bool pt_flow_sensitive_reads_has_reads(zval *reads)
{
	return FlowSensitiveReads(Z_OBJ_P(reads)).hasReads();
}

/* }}} */

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_flow_sensitive_reads)
{
	reg::Class cls("PHPStan\\Analyser\\Generics\\FlowSensitiveReads");
	ptdecl::FlowSensitiveReads::declareClass(cls);
	cls.privateClassConstantValue("LOOP_STATEMENTS", loopStatementsConstant);
	ptdecl::FlowSensitiveReads::declareProperties(cls);

	cls.method(sigs::startWalk, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		FlowSensitiveReads(Z_OBJ_P(ZEND_THIS)).startWalk();
	});

	cls.method(sigs::isStraightLine, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *stmt, *scope;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, stmt, scope)) RETURN_THROWS();
		bool straightLine;
		if (UNEXPECTED(!FlowSensitiveReads::isStraightLine(stmt, scope, straightLine))) RETURN_THROWS();
		RETURN_BOOL(straightLine);
	});

	cls.method(sigs::withReachingWrites, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *object, *scope;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, object, scope)) RETURN_THROWS();
		PT_RETURN_VAL(FlowSensitiveReads(Z_OBJ_P(ZEND_THIS)).withReachingWrites(object, scope));
	});

	cls.method(sigs::withSiteArguments, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *readType, *object;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, readType, object)) RETURN_THROWS();
		PT_RETURN_VAL(FlowSensitiveReads::withSiteArguments(readType, object));
	});

	cls.method(sigs::record, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *call, *type;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, call, type)) RETURN_THROWS();
		FlowSensitiveReads(Z_OBJ_P(ZEND_THIS)).record(call, type);
		if (UNEXPECTED(EG(exception))) RETURN_THROWS();
	});

	cls.method(sigs::forget, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *call;
		if (!zp::parse<zp::Obj>(execute_data, call)) RETURN_THROWS();
		FlowSensitiveReads(Z_OBJ_P(ZEND_THIS)).forget(call);
	});

	cls.method(sigs::getReads, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		PT_RETURN_VAL(FlowSensitiveReads(Z_OBJ_P(ZEND_THIS)).getReads());
	});

	cls.shadow(&pt_ce_flow_sensitive_reads);
}

/* }}} */
