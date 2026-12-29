/*
 * PHPStanTurbo\VariableLivenessResolver — native implementation of
 * PHPStan\Analyser\VariableLivenessResolver.
 *
 * The twin's only public entry point is the static resolve(): it creates a
 * private instance, walks the flow tree twice (collect(), then the
 * backwards liveBefore() over the compiled access keys) and hands the
 * result to a VariableWritesNode. The native class keeps that instance's
 * state on the C stack — PHP arrays in the twin's exact shapes, so every
 * set union, key order and insertion order is the one the twin produces —
 * and never instantiates the PHP class; the private methods are C++ members
 * of the same names.
 *
 * The flow objects are the native flow classes (their readonly properties
 * read from the slots), the writes are VariableWrite instances
 * (slots when exactly that class, the getters otherwise), the Type queries
 * of the catch clauses go through the Type ops.
 */

#include "support.h"
#include "generated/VariableLivenessResolver.h"
#include "generated/VariableFlow.h"
#include "generated/VariableAccessFlow.h"
#include "generated/VariableSequenceFlow.h"
#include "generated/VariableControlFlow.h"
#include "generated/VariableInputFlow.h"

namespace sigs = ptdecl::VariableLivenessResolver::sig;
#include "zv.h"
#include "TypeTraits.h"
#include "TypeOps.h"
#include "Engine.h"

#include <cstring>
#include <unordered_map>
#include <utility>
#include <vector>

static zend_class_entry *pt_ce_variable_liveness_resolver;

namespace {

/* the twin's VariableWrite::KIND_PARAMETER / KIND_CLOSURE_USE */
const zend_long PT_VLR_KIND_PARAMETER = 12;
const zend_long PT_VLR_KIND_CLOSURE_USE = 13;

/* VariableFlow::* as an enum, PT_VLR_OTHER for any other string */
enum FlowKind
{
	PT_VLR_SEQUENCE,
	PT_VLR_CHOICE,
	PT_VLR_LOOP,
	PT_VLR_TRY_CATCH,
	PT_VLR_SWITCH,
	PT_VLR_READ,
	PT_VLR_WRITE,
	PT_VLR_DEFINE,
	PT_VLR_DISCARD,
	PT_VLR_ESCAPE,
	PT_VLR_MENTION,
	PT_VLR_READ_ALL,
	PT_VLR_MENTION_ALL,
	PT_VLR_READ_PROPERTIES,
	PT_VLR_OPAQUE,
	PT_VLR_RETURN,
	PT_VLR_BREAK,
	PT_VLR_CONTINUE,
	PT_VLR_THROW,
	PT_VLR_STOP,
	PT_VLR_ARROW,
	PT_VLR_LOOP_STATEMENT,
	PT_VLR_OTHER,
};

const struct { const char *value; size_t len; FlowKind kind; } pt_vlr_kinds[] = {
	{ PT_LC("sequence"), PT_VLR_SEQUENCE },
	{ PT_LC("choice"), PT_VLR_CHOICE },
	{ PT_LC("loop"), PT_VLR_LOOP },
	{ PT_LC("try"), PT_VLR_TRY_CATCH },
	{ PT_LC("switch"), PT_VLR_SWITCH },
	{ PT_LC("read"), PT_VLR_READ },
	{ PT_LC("write"), PT_VLR_WRITE },
	{ PT_LC("define"), PT_VLR_DEFINE },
	{ PT_LC("discard"), PT_VLR_DISCARD },
	{ PT_LC("escape"), PT_VLR_ESCAPE },
	{ PT_LC("mention"), PT_VLR_MENTION },
	{ PT_LC("readAll"), PT_VLR_READ_ALL },
	{ PT_LC("mentionAll"), PT_VLR_MENTION_ALL },
	{ PT_LC("readProperties"), PT_VLR_READ_PROPERTIES },
	{ PT_LC("opaque"), PT_VLR_OPAQUE },
	{ PT_LC("return"), PT_VLR_RETURN },
	{ PT_LC("break"), PT_VLR_BREAK },
	{ PT_LC("continue"), PT_VLR_CONTINUE },
	{ PT_LC("throw"), PT_VLR_THROW },
	{ PT_LC("stop"), PT_VLR_STOP },
	{ PT_LC("arrow"), PT_VLR_ARROW },
	{ PT_LC("loopStatement"), PT_VLR_LOOP_STATEMENT },
};

FlowKind kindOf(zend_string *kind)
{
	for (size_t i = 0; i < sizeof(pt_vlr_kinds) / sizeof(pt_vlr_kinds[0]); i++) {
		if (ZSTR_LEN(kind) == pt_vlr_kinds[i].len && memcmp(ZSTR_VAL(kind), pt_vlr_kinds[i].value, ZSTR_LEN(kind)) == 0) return pt_vlr_kinds[i].kind;
	}
	return PT_VLR_OTHER;
}

/* the property slots (OBJ_PROP byte offsets) of the four final native flow
 * classes (VariableAccessFlow.cpp, ...): the inherited $kind first, then each
 * class's promoted properties in declaration order */
struct FlowSlots
{
	/* VariableFlow::$kind */
	static constexpr uint32_t accessKind = OBJ_PROP_TO_OFFSET(ptdecl::VariableFlow::slot::kind);
	static constexpr uint32_t sequenceKind = accessKind;
	static constexpr uint32_t controlKind = accessKind;
	static constexpr uint32_t inputKind = accessKind;
	/* VariableAccessFlow */
	static constexpr uint32_t accessName = OBJ_PROP_TO_OFFSET(ptdecl::VariableAccessFlow::slot::name);
	static constexpr uint32_t accessWrite = OBJ_PROP_TO_OFFSET(ptdecl::VariableAccessFlow::slot::write);
	static constexpr uint32_t accessType = OBJ_PROP_TO_OFFSET(ptdecl::VariableAccessFlow::slot::type);
	static constexpr uint32_t accessTargetId = OBJ_PROP_TO_OFFSET(ptdecl::VariableAccessFlow::slot::targetId);
	static constexpr uint32_t accessContainer = OBJ_PROP_TO_OFFSET(ptdecl::VariableAccessFlow::slot::container);
	static constexpr uint32_t accessOffset = OBJ_PROP_TO_OFFSET(ptdecl::VariableAccessFlow::slot::offset);
	/* VariableSequenceFlow */
	static constexpr uint32_t sequenceChildren = OBJ_PROP_TO_OFFSET(ptdecl::VariableSequenceFlow::slot::children);
	/* VariableControlFlow */
	static constexpr uint32_t controlChildren = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::children);
	static constexpr uint32_t controlName = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::name);
	static constexpr uint32_t controlType = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::type);
	static constexpr uint32_t controlLevel = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::level);
	static constexpr uint32_t controlAtLeastOnce = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::atLeastOnce);
	static constexpr uint32_t controlCanExit = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::canExit);
	static constexpr uint32_t controlCatches = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::catches);
	static constexpr uint32_t controlArrow = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::arrow);
	static constexpr uint32_t controlCases = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::cases);
	static constexpr uint32_t controlCanRepeat = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::canRepeat);
	static constexpr uint32_t controlCanContainAnyThrowable = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::canContainAnyThrowable);
	static constexpr uint32_t controlStmt = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::stmt);
	static constexpr uint32_t controlBindings = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::bindings);
	static constexpr uint32_t controlOwnWrites = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::ownWrites);
	static constexpr uint32_t controlReadsProperties = OBJ_PROP_TO_OFFSET(ptdecl::VariableControlFlow::slot::readsProperties);
	/* VariableInputFlow */
	static constexpr uint32_t inputWriteId = OBJ_PROP_TO_OFFSET(ptdecl::VariableInputFlow::slot::writeId);
	static constexpr uint32_t inputTargetId = OBJ_PROP_TO_OFFSET(ptdecl::VariableInputFlow::slot::targetId);
};

/* a readonly property slot, dereferenced; NULL with the engine's Error
 * pending when it was never initialized */
zval *slotOf(zend_object *object, uint32_t offset, const char *name)
{
	zval *slot = OBJ_PROP(object, offset);
	ZVAL_DEREF(slot);
	if (UNEXPECTED(Z_TYPE_P(slot) == IS_UNDEF)) {
		zend_throw_error(NULL, "Typed property %s::$%s must not be accessed before initialization", ZSTR_VAL(object->ce->name), name);
		return NULL;
	}
	return slot;
}

/* the getters of a VariableWrite as values: the slots for an instance of
 * exactly that class, the getters otherwise */
struct WriteView
{
	zv::Val name;          /* string */
	zend_string *nameStr;  /* borrowed from name */
	zend_long id;
	zv::Val offset;        /* int|string|null */
	bool offsetIsNull;
	bool offsetWrite;
	bool parentIdIsNull;
	zend_long parentId;
	bool replacesOffset;

	/* false = pending exception */
	[[nodiscard]] bool load(zval *write)
	{
		bool error;
		const pt_variable_write_slots *slots = pt_variable_write_slots_of(Z_OBJ_P(write), error);
		zend_object *object = Z_OBJ_P(write);
		zv::Val parentIdValue;
		if (slots != NULL) {
			name = zv::Val::copyOf(zv::Ref(OBJ_PROP(object, slots->variableName)));
			id = Z_LVAL_P(OBJ_PROP(object, slots->id));
			offset = zv::Val::copyOf(zv::Ref(OBJ_PROP(object, slots->offset)).deref());
			offsetWrite = zend_is_true(OBJ_PROP(object, slots->offsetWrite));
			parentIdValue = zv::Val::copyOf(zv::Ref(OBJ_PROP(object, slots->parentId)).deref());
			replacesOffset = zend_is_true(OBJ_PROP(object, slots->replacesOffset));
		} else {
			if (UNEXPECTED(error)) return false;
			name = pt_type_call(object, PT_LC("getvariablename"), 0, NULL);
			if (UNEXPECTED(name.isUndef())) return false;
			zv::Val idValue = pt_type_call(object, PT_LC("getid"), 0, NULL);
			if (UNEXPECTED(idValue.isUndef())) return false;
			id = zval_get_long(idValue.raw());
			offset = pt_type_call(object, PT_LC("getoffset"), 0, NULL);
			if (UNEXPECTED(offset.isUndef())) return false;
			zv::Val offsetWriteValue = pt_type_call(object, PT_LC("isoffsetwrite"), 0, NULL);
			if (UNEXPECTED(offsetWriteValue.isUndef())) return false;
			offsetWrite = zend_is_true(offsetWriteValue.raw());
			parentIdValue = pt_type_call(object, PT_LC("getparentid"), 0, NULL);
			if (UNEXPECTED(parentIdValue.isUndef())) return false;
			zv::Val replacesOffsetValue = pt_type_call(object, PT_LC("replacesoffset"), 0, NULL);
			if (UNEXPECTED(replacesOffsetValue.isUndef())) return false;
			replacesOffset = zend_is_true(replacesOffsetValue.raw());
		}
		if (UNEXPECTED(Z_TYPE_P(name.raw()) != IS_STRING)) {
			zend_type_error("phpstan_turbo: VariableWrite::getVariableName() did not return a string");
			return false;
		}
		nameStr = Z_STR_P(name.raw());
		offsetIsNull = Z_TYPE_P(offset.raw()) == IS_NULL;
		parentIdIsNull = Z_TYPE_P(parentIdValue.raw()) == IS_NULL;
		parentId = parentIdIsNull ? 0 : zval_get_long(parentIdValue.raw());
		return true;
	}
};

/* $write->getId() alone (the loop bindings and own writes) */
bool writeId(zval *write, zend_long &out)
{
	bool error;
	const pt_variable_write_slots *slots = pt_variable_write_slots_of(Z_OBJ_P(write), error);
	if (slots != NULL) {
		out = Z_LVAL_P(OBJ_PROP(Z_OBJ_P(write), slots->id));
		return true;
	}
	if (UNEXPECTED(error)) return false;
	zv::Val idValue = pt_type_call(Z_OBJ_P(write), PT_LC("getid"), 0, NULL);
	if (UNEXPECTED(idValue.isUndef())) return false;
	out = zval_get_long(idValue.raw());
	return true;
}

/* $write->getVariableName() alone (resolveDependencies) */
zv::Val writeName(zval *write)
{
	bool error;
	const pt_variable_write_slots *slots = pt_variable_write_slots_of(Z_OBJ_P(write), error);
	if (slots != NULL) return zv::Val::copyOf(zv::Ref(OBJ_PROP(Z_OBJ_P(write), slots->variableName)));
	if (UNEXPECTED(error)) return zv::Val();
	return pt_type_call(Z_OBJ_P(write), PT_LC("getvariablename"), 0, NULL);
}

/* {{{ the twin's array<string, true> / array<int, ...> tables as owned PHP
 * arrays: every operation is the PHP array operation of the same name, so
 * key order and copy-on-write behaviour are the twin's */

/* the empty array literal */
zv::Val emptyArray()
{
	zval empty;
	ZVAL_EMPTY_ARRAY(&empty);
	return zv::Val::adopt(empty);
}

HashTable *tableOf(const zv::Val &array)
{
	return Z_ARRVAL_P(const_cast<zv::Val &>(array).raw());
}

uint32_t countOf(const zv::Val &array)
{
	return zend_hash_num_elements(tableOf(array));
}

/* a shared (addref) copy */
zv::Val shareArray(const zv::Val &array)
{
	return zv::Val::copyOf(zv::Ref(const_cast<zv::Val &>(array).raw()));
}

/* $array[$key] = true / $array[$index] = true (separating a shared array) */
void setTrue(zv::Val &array, zend_string *key)
{
	SEPARATE_ARRAY(array.raw());
	zval trueValue;
	ZVAL_TRUE(&trueValue);
	zend_hash_update(Z_ARRVAL_P(array.raw()), key, &trueValue);
}

void setTrueIndex(zv::Val &array, zend_long index)
{
	SEPARATE_ARRAY(array.raw());
	zval trueValue;
	ZVAL_TRUE(&trueValue);
	zend_hash_index_update(Z_ARRVAL_P(array.raw()), (zend_ulong) index, &trueValue);
}

/* $array[$index] = $value (borrowed, addref'd) */
void setIndex(zv::Val &array, zend_long index, zval *value)
{
	SEPARATE_ARRAY(array.raw());
	Z_TRY_ADDREF_P(value);
	zend_hash_index_update(Z_ARRVAL_P(array.raw()), (zend_ulong) index, value);
}

/* unset($array[$key]) */
void unsetKey(zv::Val &array, zend_string *key)
{
	SEPARATE_ARRAY(array.raw());
	zend_hash_del(Z_ARRVAL_P(array.raw()), key);
}

/* $array[$index] ?? NULL — the inner table (borrowed), NULL when absent */
HashTable *innerTable(const zv::Val &array, zend_long index)
{
	zval *slot = zend_hash_index_find(tableOf(array), (zend_ulong) index);
	if (slot == NULL) return NULL;
	ZVAL_DEREF(slot);
	return Z_TYPE_P(slot) == IS_ARRAY ? Z_ARRVAL_P(slot) : NULL;
}

HashTable *innerTableByKey(const zv::Val &array, zend_string *key)
{
	zval *slot = zend_hash_find(tableOf(array), key);
	if (slot == NULL) return NULL;
	ZVAL_DEREF(slot);
	return Z_TYPE_P(slot) == IS_ARRAY ? Z_ARRVAL_P(slot) : NULL;
}

/* &$array[$index] as an array, created empty when absent (the twin's
 * `$this->x[$i][$j] = ...` autovivification); the returned slot is writable */
zval *innerSlot(zv::Val &array, zend_long index)
{
	SEPARATE_ARRAY(array.raw());
	zval *slot = zend_hash_index_find(Z_ARRVAL_P(array.raw()), (zend_ulong) index);
	if (slot == NULL) {
		zval empty;
		ZVAL_EMPTY_ARRAY(&empty);
		slot = zend_hash_index_add_new(Z_ARRVAL_P(array.raw()), (zend_ulong) index, &empty);
	}
	SEPARATE_ARRAY(slot);
	return slot;
}

zval *innerSlotByKey(zv::Val &array, zend_string *key)
{
	SEPARATE_ARRAY(array.raw());
	zval *slot = zend_hash_find(Z_ARRVAL_P(array.raw()), key);
	if (slot == NULL) {
		zval empty;
		ZVAL_EMPTY_ARRAY(&empty);
		slot = zend_hash_add_new(Z_ARRVAL_P(array.raw()), key, &empty);
	}
	SEPARATE_ARRAY(slot);
	return slot;
}

/* $a + $b: a copy of $a with $b's entries under keys $a lacks */
zv::Val unionOf(const zv::Val &a, HashTable *b)
{
	if (b == NULL || zend_hash_num_elements(b) == 0) return shareArray(a);
	zval result;
	ZVAL_ARR(&result, zend_array_dup(tableOf(a)));
	zend_hash_merge(Z_ARRVAL(result), b, zval_add_ref, 0);
	return zv::Val::adopt(result);
}

zv::Val unionOf(const zv::Val &a, const zv::Val &b)
{
	return unionOf(a, tableOf(b));
}

/* Mirrors withoutKeys(): unset($next[$key]) for every key of $keys,
 * walking the smaller of the two sets */
void withoutKeys(zv::Val &next, HashTable *keys)
{
	if (keys == NULL || zend_hash_num_elements(keys) == 0) return;
	if (zend_hash_num_elements(keys) <= countOf(next)) {
		for (auto entry : zv::TableRef(keys)) {
			zend_string *key = entry.stringKeyOrNull();
			if (key != NULL) {
				unsetKey(next, key);
			}
		}
		return;
	}
	/* a snapshot to walk while the live set loses keys */
	zv::Val live = shareArray(next);
	for (auto entry : zv::TableRef(tableOf(live))) {
		zend_string *key = entry.stringKeyOrNull();
		if (key == NULL || !zend_hash_exists(keys, key)) continue;
		unsetKey(next, key);
	}
}

/* $array[$index] = isset($array[$index]) ? $array[$index] + $keys : $keys
 * ($keys shared, not copied, when the entry is new) */
void addKeysAt(zv::Val &array, zend_long index, const zv::Val &keys)
{
	SEPARATE_ARRAY(array.raw());
	zval *slot = zend_hash_index_find(Z_ARRVAL_P(array.raw()), (zend_ulong) index);
	if (slot == NULL) {
		zval shared;
		ZVAL_COPY(&shared, const_cast<zv::Val &>(keys).raw());
		zend_hash_index_add_new(Z_ARRVAL_P(array.raw()), (zend_ulong) index, &shared);
		return;
	}
	SEPARATE_ARRAY(slot);
	zend_hash_merge(Z_ARRVAL_P(slot), tableOf(keys), zval_add_ref, 0);
}

/* array_fill_keys(array_keys($keys), true) */
zv::Val trueForKeys(const zv::Val &keys)
{
	zv::Val result = emptyArray();
	for (auto entry : zv::TableRef(tableOf(keys))) {
		zend_string *key = entry.stringKeyOrNull();
		if (key != NULL) {
			setTrue(result, key);
		}
	}
	return result;
}

bool isTrueAt(const zv::Val &array, zend_string *key)
{
	return zend_hash_exists(tableOf(array), key);
}

bool isTrueAtIndex(const zv::Val &array, zend_long index)
{
	return zend_hash_index_exists(tableOf(array), (zend_ulong) index);
}

/* }}} */

/* the live variables at the surrounding control-flow destinations (the
 * twin's VariableFlowContext, a value object that never leaves resolve()) */
struct Context
{
	zv::Val return_;
	std::vector<zv::Val> breaks;
	std::vector<zv::Val> continues;
	std::vector<std::pair<zval *, zv::Val>> catches; /* [Type or null (borrowed from the flow), destination] */
	zv::Val uncaught;
	bool resumesAfterThrow = false;

	Context() : return_(emptyArray()), uncaught(emptyArray()) {}
	Context(Context &&) = default;
	Context &operator=(Context &&) = default;

	static std::vector<zv::Val> shareAll(const std::vector<zv::Val> &arrays)
	{
		std::vector<zv::Val> copies;
		copies.reserve(arrays.size());
		for (const zv::Val &array : arrays) {
			copies.push_back(shareArray(array));
		}
		return copies;
	}

	static std::vector<std::pair<zval *, zv::Val>> shareCatches(const std::vector<std::pair<zval *, zv::Val>> &catches)
	{
		std::vector<std::pair<zval *, zv::Val>> copies;
		copies.reserve(catches.size());
		for (const auto &entry : catches) {
			copies.emplace_back(entry.first, shareArray(entry.second));
		}
		return copies;
	}

	/* [$first, ...$rest] */
	static std::vector<zv::Val> prepend(const zv::Val &first, const std::vector<zv::Val> &rest)
	{
		std::vector<zv::Val> result;
		result.reserve(rest.size() + 1);
		result.push_back(shareArray(first));
		for (const zv::Val &array : rest) {
			result.push_back(shareArray(array));
		}
		return result;
	}

	Context share() const
	{
		Context copy;
		copy.return_ = shareArray(return_);
		copy.breaks = shareAll(breaks);
		copy.continues = shareAll(continues);
		copy.catches = shareCatches(catches);
		copy.uncaught = shareArray(uncaught);
		copy.resumesAfterThrow = resumesAfterThrow;
		return copy;
	}

	/* Mirrors covers(): every key of $subset is in $set */
	static bool covers(const zv::Val &set, const zv::Val &subset)
	{
		if (countOf(set) < countOf(subset)) return false;
		HashTable *setTable = tableOf(set);
		for (auto entry : zv::TableRef(tableOf(subset))) {
			zend_string *key = entry.stringKeyOrNull();
			if (key != NULL ? !zend_hash_exists(setTable, key) : !zend_hash_index_exists(setTable, entry.indexKey())) {
				return false;
			}
		}
		return true;
	}

	static bool coversAll(const std::vector<zv::Val> &sets, const std::vector<zv::Val> &subsets)
	{
		if (sets.size() != subsets.size()) return false;
		for (size_t i = 0; i < sets.size(); i++) {
			if (!covers(sets[i], subsets[i])) return false;
		}
		return true;
	}

	/* Mirrors contextCovers(): each destination covers the same one of $subcontext */
	bool covers(const Context &subcontext) const
	{
		if (catches.size() != subcontext.catches.size()) return false;
		if (!covers(return_, subcontext.return_) || !covers(uncaught, subcontext.uncaught)) return false;
		if (!coversAll(breaks, subcontext.breaks) || !coversAll(continues, subcontext.continues)) return false;
		for (size_t i = 0; i < catches.size(); i++) {
			zval *type = catches[i].first;
			zval *subtype = subcontext.catches[i].first;
			bool sameType = Z_TYPE_P(type) == IS_OBJECT ? Z_TYPE_P(subtype) == IS_OBJECT && Z_OBJ_P(type) == Z_OBJ_P(subtype) : Z_TYPE_P(subtype) != IS_OBJECT;
			if (!sameType || !covers(catches[i].second, subcontext.catches[i].second)) {
				return false;
			}
		}
		return true;
	}

private:
	Context(const Context &) = delete;
};

/* the live sets after a loop and the head they resolved to */
struct LoopHead
{
	zv::Val next;
	Context context;
	zv::Val head;
};

} // namespace

namespace phpstanturbo {

/* Mirrors PHPStan\Analyser\VariableLivenessResolver; one instance per
 * resolve() call, on the C stack. A method returning bool reports a pending
 * exception with false, one returning zv::Val with UNDEF. */
class VariableLivenessResolver
{
public:
	/* Mirrors resolve(); $flow NULL for null. */
	static zv::Val resolve(zval *function, zval *flow)
	{
		VariableLivenessResolver self;
		zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
		zend_class_entry *closureCe = pt_class(PT_CLASS_CLOSURE_EXPR);
		if (UNEXPECTED(variableCe == NULL || closureCe == NULL)) return zv::Val();

		zv::Val returnsByRef = pt_type_call(Z_OBJ_P(function), PT_LC("returnsbyref"), 0, NULL);
		if (UNEXPECTED(returnsByRef.isUndef())) return zv::Val();
		self.returnsByReference = zend_is_true(returnsByRef.raw());
		zv::Arr imports = zv::Arr::empty();
		zv::Val params = pt_type_call(Z_OBJ_P(function), PT_LC("getparams"), 0, NULL);
		if (UNEXPECTED(params.isUndef())) return zv::Val();
		if (Z_TYPE_P(params.raw()) == IS_ARRAY) {
			for (auto entry : zv::TableRef(Z_ARRVAL_P(params.raw()))) {
				zv::Ref param = entry.value().deref();
				if (!param.isObject()) continue;
				zv::Ref var = zv::ObjRef(param.asObject()).prop(PT_LC("var"));
				if (var.raw() == NULL) continue;
				var = var.deref();
				zend_string *name = var.instanceOf(variableCe) ? variableName(var.asObject()) : NULL;
				if (name == NULL) continue;
				zv::Ref byRef = zv::ObjRef(param.asObject()).prop(PT_LC("byRef"));
				zv::Ref flags = zv::ObjRef(param.asObject()).prop(PT_LC("flags"));
				if ((byRef.raw() != NULL && zend_is_true(byRef.raw())) || (flags.raw() != NULL && zval_get_long(flags.deref().raw()) != 0)) {
					setTrue(self.escapedNames, name);
					continue;
				}
				if (UNEXPECTED(!self.import(imports, name, var.raw(), PT_VLR_KIND_PARAMETER))) return zv::Val();
			}
		}
		if (instanceof_function(Z_OBJCE_P(function), closureCe)) {
			zv::Ref uses = zv::ObjRef(Z_OBJ_P(function)).prop(PT_LC("uses"));
			if (uses.raw() != NULL && uses.deref().isArray()) {
				for (auto entry : zv::TableRef(uses.deref().asArrayTable())) {
					zv::Ref use = entry.value().deref();
					if (!use.isObject()) continue;
					zv::Ref var = zv::ObjRef(use.asObject()).prop(PT_LC("var"));
					if (var.raw() == NULL) continue;
					var = var.deref();
					zend_string *name = var.isObject() ? variableName(var.asObject()) : NULL;
					if (name == NULL) continue;
					zv::Ref byRef = zv::ObjRef(use.asObject()).prop(PT_LC("byRef"));
					if (byRef.raw() != NULL && zend_is_true(byRef.raw())) {
						setTrue(self.escapedNames, name);
						continue;
					}
					if (UNEXPECTED(!self.import(imports, name, var.raw(), PT_VLR_KIND_CLOSURE_USE))) return zv::Val();
				}
			}
		}
		/* VariableFlow::sequence(...[...$imports, $flow]) */
		zv::Arr sequenceArgs = zv::Arr::create(zend_hash_num_elements(imports.table()) + 1);
		for (auto entry : zv::TableRef(imports.table())) {
			sequenceArgs.push(entry.value());
		}
		if (flow != NULL) {
			sequenceArgs.push(zv::Ref(flow));
		} else {
			sequenceArgs.push(zv::Val::null());
		}
		zv::Val body = pt_variable_flow_sequence_list(sequenceArgs.table());
		if (UNEXPECTED(body.isUndef())) return zv::Val();
		zval *bodyFlow = Z_TYPE_P(body.raw()) == IS_OBJECT ? body.raw() : NULL;
		if (UNEXPECTED(!self.collect(bodyFlow))) return zv::Val();
		if (UNEXPECTED(!self.selectPropertyWrites())) return zv::Val();
		if ((countOf(self.writes) != 0 || countOf(self.propertyWrites) != 0) && !self.opaque) {
			if (UNEXPECTED(!self.compileAccesses(self.accesses) || !self.compileAccesses(self.propertyAccesses))) return zv::Val();
			Context context;
			context.return_ = shareArray(self.propertyReadKeys);
			context.uncaught = shareArray(self.propertyReadKeys);
			zv::Val live = self.liveBefore(bodyFlow, shareArray(self.propertyReadKeys), context);
			if (UNEXPECTED(live.isUndef())) return zv::Val();
			if (UNEXPECTED(!self.resolveDependencies())) return zv::Val();
			self.resolveCoverage();
		}

		zv::Arr overwrittenPropertyWrites = zv::Arr::empty();
		for (auto entry : zv::TableRef(tableOf(self.propertyWrites))) {
			zend_long id = (zend_long) entry.indexKey();
			if (!isTrueAtIndex(self.overwrittenIds, id) || isTrueAtIndex(self.observedIds, id)) continue;
			overwrittenPropertyWrites.push(entry.value());
		}

		/* new VariableWritesNode(...) */
		zv::Arr writeList = zv::Arr::create(countOf(self.writes));
		for (auto entry : zv::TableRef(tableOf(self.writes))) {
			writeList.push(entry.value());
		}
		/* how many read or escape sites each variable has */
		zv::Arr observingAccessCounts = zv::Arr::create(0);
		for (auto entry : zv::TableRef(tableOf(self.accesses))) {
			zend_long count = 0;
			for (auto access : zv::TableRef(Z_ARRVAL_P(entry.value().deref().raw()))) {
				FlowKind kind = self.kindOfFlow(Z_OBJ_P(access.value().deref().raw()), self.slots.accessKind);
				if (UNEXPECTED(EG(exception))) return zv::Val();
				if (kind == PT_VLR_READ || kind == PT_VLR_ESCAPE) count++;
			}
			if (count == 0) continue;
			zval countValue;
			ZVAL_LONG(&countValue, count);
			zend_string *name = entry.stringKeyOrNull();
			if (name != NULL) {
				zend_hash_update(observingAccessCounts.table(), name, &countValue);
			} else {
				zend_hash_index_update(observingAccessCounts.table(), entry.indexKey(), &countValue);
			}
		}

		zv::Val readWriteIds = unionOf(self.observedIds, self.readIds);
		zval argv[15];
		ZVAL_COPY_VALUE(&argv[0], function);
		ZVAL_COPY_VALUE(&argv[1], writeList.raw());
		ZVAL_COPY_VALUE(&argv[2], readWriteIds.raw());
		ZVAL_COPY_VALUE(&argv[3], self.readIds.raw());
		ZVAL_COPY_VALUE(&argv[4], self.coveredIds.raw());
		ZVAL_COPY_VALUE(&argv[5], self.overwrittenIds.raw());
		ZVAL_COPY_VALUE(&argv[6], self.readNames.raw());
		ZVAL_COPY_VALUE(&argv[7], self.redundantTypes.raw());
		ZVAL_COPY_VALUE(&argv[8], self.mentionedNames.raw());
		ZVAL_COPY_VALUE(&argv[9], self.escapedNames.raw());
		ZVAL_COPY_VALUE(&argv[10], self.variableOverwritingLoops.raw());
		ZVAL_BOOL(&argv[11], self.opaque);
		ZVAL_BOOL(&argv[12], self.allNamesMentioned);
		ZVAL_COPY_VALUE(&argv[13], observingAccessCounts.raw());
		ZVAL_COPY_VALUE(&argv[14], overwrittenPropertyWrites.raw());
		return pt_type_new(PT_CLASS_VARIABLE_WRITES_NODE, 15, argv);
	}

private:
	FlowSlots slots;
	zv::Val writes = emptyArray();
	zv::Val readIds = emptyArray();
	zv::Val observedIds = emptyArray();
	zv::Val readNames = emptyArray();
	zv::Val mentionedNames = emptyArray();
	zv::Val escapedNames = emptyArray();
	zv::Val redundantTypes = emptyArray();
	zv::Val accesses = emptyArray();
	zv::Val propertyAccesses = emptyArray();
	zv::Val propertyWrites = emptyArray();
	/* the read keys of code outside of the function, which can read every property */
	zv::Val propertyReadKeys = emptyArray();
	zv::Val readKeys = emptyArray();
	zv::Val nameKeys = emptyArray();
	zv::Val observedKeys = emptyArray();
	zv::Val killedKeys = emptyArray();
	zv::Val dependencies = emptyArray();
	zv::Val inputCopies = emptyArray();
	zv::Val inputSinks = emptyArray();
	zv::Val literalItems = emptyArray();
	zv::Val coveredIds = emptyArray();
	zv::Val overwriteMarkers = emptyArray();
	zv::Val markersBySlot = emptyArray(); /* name => slot => marker => writer id */
	zv::Val markersByName = emptyArray(); /* name => marker => writer id */
	zv::Val overwrittenIds = emptyArray();
	zv::Val allReadKeys = emptyArray();
	zv::Val loopStatements = emptyArray();
	zv::Val ownWriteIds = emptyArray();
	zv::Val variableOverwritingLoops = emptyArray();
	bool opaque = false;
	bool readsAllVariables = false;
	bool allNamesMentioned = false;
	bool returnsByReference = false;
	std::unordered_map<uint32_t, LoopHead> loopHeads; /* loop flow handle => its last resolution */

	VariableLivenessResolver() = default;

	/* a Variable node's string name (borrowed), NULL for a variable variable */
	static zend_string *variableName(zend_object *variable)
	{
		zv::Ref name = zv::ObjRef(variable).prop(PT_LC("name"));
		if (name.raw() == NULL) return NULL;
		name = name.deref();
		return name.isString() ? name.asString() : NULL;
	}

	/* $imports[] = VariableFlow::write(new VariableWrite($name, $var, spl_object_id($var), $kind)) */
	bool import(zv::Arr &imports, zend_string *name, zval *var, zend_long kind)
	{
		zv::Args argv{name, var, zend_long((zend_long) Z_OBJ_HANDLE_P(var)), zend_long(kind)};
		zv::Val write = pt_type_new(PT_CLASS_VARIABLE_WRITE, 4, argv);
		if (UNEXPECTED(write.isUndef())) return false;
		zv::Val flow = pt_variable_flow_write(write.raw(), NULL);
		if (UNEXPECTED(flow.isUndef())) return false;
		imports.push(std::move(flow));
		return true;
	}

	/* {{{ flow readers */

	zval *slot(zend_object *flow, uint32_t offset, const char *name)
	{
		return slotOf(flow, offset, name);
	}

	/* $flow->kind; PT_VLR_OTHER with an exception pending when unreadable */
	FlowKind kindOfFlow(zend_object *flow, uint32_t kindOffset)
	{
		zval *kind = slot(flow, kindOffset, "kind");
		if (UNEXPECTED(kind == NULL || Z_TYPE_P(kind) != IS_STRING)) {
			if (kind != NULL) {
				zend_throw_error(NULL, "phpstan_turbo: VariableFlow::$kind is not a string");
			}
			return PT_VLR_OTHER;
		}
		return kindOf(Z_STR_P(kind));
	}

	/* the flow classes are final */
	static bool isAccess(zend_object *flow) { return flow->ce == pt_ce_variable_access_flow; }
	static bool isSequence(zend_object *flow) { return flow->ce == pt_ce_variable_sequence_flow; }
	static bool isControl(zend_object *flow) { return flow->ce == pt_ce_variable_control_flow; }
	static bool isInput(zend_object *flow) { return flow->ce == pt_ce_variable_input_flow; }

	/* the kind slot of whichever flow class this is */
	uint32_t kindOffsetOf(zend_object *flow) const
	{
		if (isAccess(flow)) return slots.accessKind;
		if (isSequence(flow)) return slots.sequenceKind;
		if (isControl(flow)) return slots.controlKind;
		return slots.inputKind;
	}

	/* a flow-valued slot: NULL for null, the object otherwise */
	static zval *flowOf(zval *slotValue)
	{
		return slotValue != NULL && Z_TYPE_P(slotValue) == IS_OBJECT ? slotValue : NULL;
	}

	/* $children[$i] (a list of ?VariableFlow) */
	static zval *childAt(HashTable *children, zend_long index)
	{
		zval *child = zend_hash_index_find(children, (zend_ulong) index);
		if (child == NULL) return NULL;
		ZVAL_DEREF(child);
		return flowOf(child);
	}

	/* }}} */

	/* Mirrors collect(). The flow tree nests as deep as the source (a
	 * 10000-operand `$a + $a + ...` is a 10000-deep sequence) where the twin
	 * recursed on the VM stack: the recursion moves to a fresh C stack
	 * segment when the current one runs low. */
	bool collect(zval *flowValue)
	{
		if (EXPECTED(!pt_engine_stack_low())) return collectBody(flowValue);
		bool ok = false;
		pt_engine_with_stack([&]() { ok = collectBody(flowValue); });
		return ok;
	}

	bool collectBody(zval *flowValue)
	{
		if (flowValue == NULL) return true;
		zend_object *flow = Z_OBJ_P(flowValue);
		if (isInput(flow)) return true;
		bool access = isAccess(flow);
		FlowKind kind = kindOfFlow(flow, kindOffsetOf(flow));
		if (UNEXPECTED(EG(exception))) return false;
		if (access) {
			zval *name = slot(flow, slots.accessName, "name");
			if (UNEXPECTED(name == NULL)) return false;
			if (Z_TYPE_P(name) == IS_STRING && pt_variable_flow_builder_is_property_name(Z_STR_P(name))) {
				zval *accessList = innerSlotByKey(propertyAccesses, Z_STR_P(name));
				Z_ADDREF_P(flowValue);
				zend_hash_next_index_insert(Z_ARRVAL_P(accessList), flowValue);
				return true;
			}
			if (Z_TYPE_P(name) == IS_STRING && !zend_string_equals_literal(Z_STR_P(name), "this") && !pt_is_superglobal_name(Z_STR_P(name))) {
				setTrue(mentionedNames, Z_STR_P(name));
				zval *accessList = innerSlotByKey(accesses, Z_STR_P(name));
				Z_ADDREF_P(flowValue);
				zend_hash_next_index_insert(Z_ARRVAL_P(accessList), flowValue);
				if (kind == PT_VLR_READ) {
					setTrue(readNames, Z_STR_P(name));
				} else if (kind == PT_VLR_ESCAPE) {
					setTrue(escapedNames, Z_STR_P(name));
				}
				zval *write = slot(flow, slots.accessWrite, "write");
				if (UNEXPECTED(write == NULL)) return false;
				if (Z_TYPE_P(write) == IS_OBJECT && kind != PT_VLR_DISCARD) {
					WriteView view;
					if (UNEXPECTED(!view.load(write))) return false;
					setIndex(writes, view.id, write);
					if (!view.parentIdIsNull) {
						zval *items = innerSlot(literalItems, view.parentId);
						Z_ADDREF_P(write);
						zend_hash_index_update(Z_ARRVAL_P(items), (zend_ulong) view.id, write);
					}
					zval *type = slot(flow, slots.accessType, "type");
					if (UNEXPECTED(type == NULL)) return false;
					if (Z_TYPE_P(type) != IS_NULL) {
						setIndex(redundantTypes, view.id, type);
					}
				}
			}
		}
		if (kind == PT_VLR_READ_ALL) {
			readsAllVariables = true;
		}
		if (kind == PT_VLR_OPAQUE) {
			opaque = true;
		}
		if (kind == PT_VLR_READ_ALL || kind == PT_VLR_MENTION_ALL) {
			allNamesMentioned = true;
		}
		if (access) return true;
		bool control = isControl(flow);
		if (!isSequence(flow) && !control) {
			pt_throw_should_not_happen();
			return false;
		}
		zval *children = slot(flow, control ? slots.controlChildren : slots.sequenceChildren, "children");
		if (UNEXPECTED(children == NULL)) return false;
		if (Z_TYPE_P(children) == IS_ARRAY) {
			for (auto entry : zv::TableRef(Z_ARRVAL_P(children))) {
				if (UNEXPECTED(!collect(flowOf(entry.value().deref().raw())))) return false;
			}
		}
		if (!control) return true;
		if (kind == PT_VLR_LOOP_STATEMENT) {
			zval *stmt = slot(flow, slots.controlStmt, "stmt");
			if (UNEXPECTED(stmt == NULL)) return false;
			if (Z_TYPE_P(stmt) == IS_OBJECT) {
				zval *ownWrites = slot(flow, slots.controlOwnWrites, "ownWrites");
				zval *bindings = slot(flow, slots.controlBindings, "bindings");
				if (UNEXPECTED(ownWrites == NULL || bindings == NULL)) return false;
				zv::Val ownIds = emptyArray();
				if (Z_TYPE_P(ownWrites) == IS_ARRAY) {
					for (auto entry : zv::TableRef(Z_ARRVAL_P(ownWrites))) {
						zend_long id;
						if (UNEXPECTED(!writeId(entry.value().deref().raw(), id))) return false;
						setTrueIndex(ownIds, id);
					}
				}
				if (Z_TYPE_P(bindings) == IS_ARRAY) {
					for (auto entry : zv::TableRef(Z_ARRVAL_P(bindings))) {
						zend_long id;
						if (UNEXPECTED(!writeId(entry.value().deref().raw(), id))) return false;
						setIndex(loopStatements, id, stmt);
						setIndex(ownWriteIds, id, ownIds.raw());
					}
				}
			}
		}
		if (kind == PT_VLR_RETURN && returnsByReference) {
			zval *name = slot(flow, slots.controlName, "name");
			if (UNEXPECTED(name == NULL)) return false;
			if (Z_TYPE_P(name) == IS_STRING) {
				setTrue(escapedNames, Z_STR_P(name));
			}
		}
		zval *cases = slot(flow, slots.controlCases, "cases");
		if (UNEXPECTED(cases == NULL)) return false;
		if (Z_TYPE_P(cases) == IS_ARRAY) {
			for (auto entry : zv::TableRef(Z_ARRVAL_P(cases))) {
				zv::Ref caseEntry = entry.value().deref();
				if (!caseEntry.isArray()) continue;
				if (UNEXPECTED(!collect(childAt(caseEntry.asArrayTable(), 0)) || !collect(childAt(caseEntry.asArrayTable(), 1)))) return false;
			}
		}
		zval *catches = slot(flow, slots.controlCatches, "catches");
		if (UNEXPECTED(catches == NULL)) return false;
		if (Z_TYPE_P(catches) == IS_ARRAY) {
			for (auto entry : zv::TableRef(Z_ARRVAL_P(catches))) {
				zv::Ref catchEntry = entry.value().deref();
				if (!catchEntry.isArray()) continue;
				if (UNEXPECTED(!collect(childAt(catchEntry.asArrayTable(), 1)))) return false;
			}
		}
		return true;
	}

	/* Mirrors selectPropertyWrites(); false = pending exception. */
	[[nodiscard]] bool selectPropertyWrites()
	{
		if (countOf(propertyAccesses) == 0) return true;
		zv::Val all = shareArray(propertyAccesses);
		for (auto nameEntry : zv::TableRef(tableOf(all))) {
			zend_string *name = nameEntry.stringKeyOrNull();
			zv::Val selected = emptyArray();
			for (auto entry : zv::TableRef(nameEntry.value().deref().asArrayTable())) {
				zend_object *access = Z_OBJ_P(entry.value().deref().raw());
				FlowKind kind = kindOfFlow(access, slots.accessKind);
				if (UNEXPECTED(EG(exception))) return false;
				if (kind == PT_VLR_ESCAPE) {
					selected = emptyArray();
					break;
				}
				zval *write = slot(access, slots.accessWrite, "write");
				if (UNEXPECTED(write == NULL)) return false;
				if (Z_TYPE_P(write) != IS_OBJECT) continue;
				zend_long id;
				if (UNEXPECTED(!writeId(write, id))) return false;
				setIndex(selected, id, write);
			}
			if (countOf(selected) < 2) {
				unsetKey(propertyAccesses, name);
				continue;
			}
			propertyWrites = unionOf(propertyWrites, selected);
		}
		return true;
	}

	/* Mirrors liveBefore(); $next is consumed, the result owned. On a fresh
	 * C stack segment when the current one runs low, as collect(). */
	zv::Val liveBefore(zval *flowValue, zv::Val next, const Context &context)
	{
		if (EXPECTED(!pt_engine_stack_low())) return liveBeforeBody(flowValue, std::move(next), context);
		zv::Val result;
		pt_engine_with_stack([&]() { result = liveBeforeBody(flowValue, std::move(next), context); });
		return result;
	}

	zv::Val liveBeforeBody(zval *flowValue, zv::Val next, const Context &context)
	{
		if (flowValue == NULL) return next;
		zend_object *flow = Z_OBJ_P(flowValue);
		FlowKind kind = kindOfFlow(flow, kindOffsetOf(flow));
		if (UNEXPECTED(EG(exception))) return zv::Val();
		if (isInput(flow)) {
			zval *writeIdValue = slot(flow, slots.inputWriteId, "writeId");
			zval *targetId = slot(flow, slots.inputTargetId, "targetId");
			if (UNEXPECTED(writeIdValue == NULL || targetId == NULL)) return zv::Val();
			if (Z_TYPE_P(targetId) == IS_NULL) {
				setTrueIndex(inputSinks, zval_get_long(writeIdValue));
			} else {
				zval *copies = innerSlot(inputCopies, zval_get_long(targetId));
				zval trueValue;
				ZVAL_TRUE(&trueValue);
				zend_hash_index_update(Z_ARRVAL_P(copies), (zend_ulong) zval_get_long(writeIdValue), &trueValue);
			}
			return next;
		}
		if (isAccess(flow)) {
			zval *name = slot(flow, slots.accessName, "name");
			if (UNEXPECTED(name == NULL)) return zv::Val();
			if (kind == PT_VLR_READ || kind == PT_VLR_ESCAPE) {
				// a by-reference capture aliases the variable - the value it
				// holds at that point is observable through the alias
				if (kind == PT_VLR_ESCAPE && countOf(loopStatements) != 0) {
					next = passBindingProbes(std::move(next), Z_STR_P(name), NULL, false);
					if (UNEXPECTED(next.isUndef())) return zv::Val();
				}
				return unionOf(next, innerTable(readKeys, (zend_long) flow->handle));
			}
			zval *write = slot(flow, slots.accessWrite, "write");
			if (UNEXPECTED(write == NULL)) return zv::Val();
			if (Z_TYPE_P(write) != IS_OBJECT || kind == PT_VLR_DEFINE) return next;
			WriteView view;
			if (UNEXPECTED(!view.load(write))) return zv::Val();
			if (countOf(loopStatements) != 0) {
				next = passBindingProbes(std::move(next), Z_STR_P(name), &view, kind == PT_VLR_DISCARD);
				if (UNEXPECTED(next.isUndef())) return zv::Val();
			}
			zend_long id = view.id;
			if (kind != PT_VLR_DISCARD) {
				observeWrite(id, next);
				observeOverwrite(view, next);
				HashTable *items = innerTable(literalItems, id);
				if (items != NULL) {
					for (auto entry : zv::TableRef(items)) {
						WriteView item;
						if (UNEXPECTED(!item.load(entry.value().deref().raw()))) return zv::Val();
						observeWrite(item.id, next);
						observeOverwrite(item, next);
					}
				}
			}
			withoutKeys(next, innerTable(killedKeys, id));
			killOverwriteMarkers(view, next);
			zval *marker = zend_hash_index_find(tableOf(overwriteMarkers), (zend_ulong) id);
			if (marker != NULL) {
				setTrue(next, Z_STR_P(marker));
			}
			return next;
		}
		if (isSequence(flow)) {
			zval *children = slot(flow, slots.sequenceChildren, "children");
			if (UNEXPECTED(children == NULL)) return zv::Val();
			HashTable *childTable = Z_TYPE_P(children) == IS_ARRAY ? Z_ARRVAL_P(children) : NULL;
			if (kind == PT_VLR_SEQUENCE) {
				if (childTable != NULL) {
					/* array_reverse($flow->children): the list walked backwards */
					for (zend_long i = (zend_long) zend_hash_num_elements(childTable) - 1; i >= 0; i--) {
						next = liveBefore(childAt(childTable, i), std::move(next), context);
						if (UNEXPECTED(next.isUndef())) return zv::Val();
					}
				}
				return next;
			}
			zv::Val names = emptyArray();
			if (childTable != NULL) {
				for (auto entry : zv::TableRef(childTable)) {
					zv::Val childNames = liveBefore(flowOf(entry.value().deref().raw()), shareArray(next), context);
					if (UNEXPECTED(childNames.isUndef())) return zv::Val();
					names = unionOf(names, childNames);
				}
			}
			return names;
		}
		if (!isControl(flow)) {
			pt_throw_should_not_happen();
			return zv::Val();
		}
		zval *children = slot(flow, slots.controlChildren, "children");
		if (UNEXPECTED(children == NULL)) return zv::Val();
		HashTable *childTable = Z_TYPE_P(children) == IS_ARRAY ? Z_ARRVAL_P(children) : NULL;
		if (kind == PT_VLR_LOOP_STATEMENT) {
			// a binding reusing a variable that is read after the loop: the
			// probe follows the variable backwards through the statement;
			// surviving to its entry, it is armed to catch the assignment
			// before the loop whose value the binding replaces
			zval *bindings = slot(flow, slots.controlBindings, "bindings");
			if (UNEXPECTED(bindings == NULL)) return zv::Val();
			HashTable *bindingTable = Z_TYPE_P(bindings) == IS_ARRAY ? Z_ARRVAL_P(bindings) : NULL;
			if (bindingTable != NULL) {
				for (auto entry : zv::TableRef(bindingTable)) {
					WriteView binding;
					if (UNEXPECTED(!binding.load(entry.value().deref().raw()))) return zv::Val();
					HashTable *keys = innerTableByKey(nameKeys, binding.nameStr);
					if (keys == NULL) continue;
					for (auto keyEntry : zv::TableRef(keys)) {
						zend_string *key = keyEntry.stringKeyOrNull();
						if (key == NULL || !isTrueAt(next, key)) continue;
						zv::Str probe = bindingProbe(binding, false);
						setTrue(next, probe.get());
						break;
					}
				}
			}
			zv::Val names = liveBefore(childTable != NULL ? childAt(childTable, 0) : NULL, std::move(next), context);
			if (UNEXPECTED(names.isUndef())) return zv::Val();
			if (bindingTable != NULL) {
				for (auto entry : zv::TableRef(bindingTable)) {
					WriteView binding;
					if (UNEXPECTED(!binding.load(entry.value().deref().raw()))) return zv::Val();
					zv::Str probe = bindingProbe(binding, false);
					if (!isTrueAt(names, probe.get())) continue;
					unsetKey(names, probe.get());
					zv::Str armed = bindingProbe(binding, true);
					setTrue(names, armed.get());
				}
			}
			return names;
		}
		if (kind == PT_VLR_ARROW) {
			zval *arrow = slot(flow, slots.controlArrow, "arrow");
			if (UNEXPECTED(arrow == NULL)) return zv::Val();
			if (Z_TYPE_P(arrow) == IS_OBJECT) {
				Context innerContext;
				zv::Val outputs = liveBefore(childTable != NULL ? childAt(childTable, 1) : NULL, emptyArray(), innerContext);
				if (UNEXPECTED(outputs.isUndef())) return zv::Val();
				Context bodyContext;
				bodyContext.return_ = shareArray(outputs);
				bodyContext.uncaught = shareArray(outputs);
				bodyContext.resumesAfterThrow = true;
				zv::Val names = liveBefore(childTable != NULL ? childAt(childTable, 0) : NULL, shareArray(outputs), bodyContext);
				if (UNEXPECTED(names.isUndef())) return zv::Val();
				zend_class_entry *variableCe = pt_class(PT_CLASS_VARIABLE);
				if (UNEXPECTED(variableCe == NULL)) return zv::Val();
				zv::Ref params = zv::ObjRef(Z_OBJ_P(arrow)).prop(PT_LC("params"));
				if (params.raw() != NULL && params.deref().isArray()) {
					for (auto entry : zv::TableRef(params.deref().asArrayTable())) {
						zv::Ref param = entry.value().deref();
						if (!param.isObject()) continue;
						zv::Ref var = zv::ObjRef(param.asObject()).prop(PT_LC("var"));
						if (var.raw() == NULL) continue;
						var = var.deref();
						zend_string *paramName = var.instanceOf(variableCe) ? variableName(var.asObject()) : NULL;
						if (paramName == NULL) continue;
						HashTable *keys = innerTableByKey(nameKeys, paramName);
						if (keys == NULL) continue;
						/* array_keys() snapshots the keys; $names is a
						 * different table, so walking $keys directly is the
						 * same walk */
						for (auto keyEntry : zv::TableRef(keys)) {
							zend_string *key = keyEntry.stringKeyOrNull();
							if (key != NULL) {
								unsetKey(names, key);
							}
						}
					}
				}
				// the arrow function's own writes replace nothing outside of it
				std::vector<zv::Str> ownMarkers;
				for (auto entry : zv::TableRef(tableOf(names))) {
					zend_string *key = entry.stringKeyOrNull();
					if (key == NULL || ZSTR_LEN(key) == 0 || ZSTR_VAL(key)[0] != '\1') continue;
					ownMarkers.push_back(zv::Str::copyOf(key));
				}
				for (const zv::Str &ownMarker : ownMarkers) {
					unsetKey(names, ownMarker.get());
				}
				return unionOf(next, names);
			}
		}
		if (kind == PT_VLR_LOOP) {
			zval *canRepeat = slot(flow, slots.controlCanRepeat, "canRepeat");
			zval *canExit = slot(flow, slots.controlCanExit, "canExit");
			zval *atLeastOnce = slot(flow, slots.controlAtLeastOnce, "atLeastOnce");
			if (UNEXPECTED(canRepeat == NULL || canExit == NULL || atLeastOnce == NULL)) return zv::Val();
			zval *condition = childTable != NULL ? childAt(childTable, 0) : NULL;
			zval *bodyFlow = childTable != NULL ? childAt(childTable, 1) : NULL;
			zval *updateFlow = childTable != NULL ? childAt(childTable, 2) : NULL;
			// Liveness only grows with the live sets after the loop, so the head the loop
			// resolved to for smaller sets is below the new one and the iteration can start
			// from it.
			zv::Val head = emptyArray();
			auto previous = loopHeads.find(flow->handle);
			if (previous != loopHeads.end() && Context::covers(next, previous->second.next) && context.covers(previous->second.context)) {
				head = shareArray(previous->second.head);
			}
			zv::Val body;
			uint32_t previousCount;
			do {
				previousCount = countOf(head);
				zv::Val update = liveBefore(updateFlow, shareArray(head), context);
				if (UNEXPECTED(update.isUndef())) return zv::Val();
				Context loopContext;
				loopContext.return_ = shareArray(context.return_);
				loopContext.breaks = Context::prepend(next, context.breaks);
				loopContext.continues = Context::prepend(update, context.continues);
				loopContext.catches = Context::shareCatches(context.catches);
				loopContext.uncaught = shareArray(context.uncaught);
				loopContext.resumesAfterThrow = context.resumesAfterThrow;
				body = liveBefore(bodyFlow, shareArray(update), loopContext);
				if (UNEXPECTED(body.isUndef())) return zv::Val();
				zv::Val afterCondition = zend_is_true(canRepeat)
					? (zend_is_true(canExit) ? unionOf(body, next) : shareArray(body))
					: shareArray(next);
				head = liveBefore(condition, std::move(afterCondition), context);
				if (UNEXPECTED(head.isUndef())) return zv::Val();
			} while (countOf(head) != previousCount);
			loopHeads[flow->handle] = LoopHead{shareArray(next), context.share(), shareArray(head)};

			return zend_is_true(atLeastOnce) ? liveBefore(condition, std::move(body), context) : std::move(head);
		}
		if (kind == PT_VLR_SWITCH) {
			zval *canExit = slot(flow, slots.controlCanExit, "canExit");
			zval *cases = slot(flow, slots.controlCases, "cases");
			if (UNEXPECTED(canExit == NULL || cases == NULL)) return zv::Val();
			HashTable *caseTable = Z_TYPE_P(cases) == IS_ARRAY ? Z_ARRVAL_P(cases) : NULL;
			zend_long caseCount = caseTable != NULL ? (zend_long) zend_hash_num_elements(caseTable) : 0;
			Context switchContext;
			switchContext.return_ = shareArray(context.return_);
			switchContext.breaks = Context::prepend(next, context.breaks);
			switchContext.continues = Context::prepend(next, context.continues);
			switchContext.catches = Context::shareCatches(context.catches);
			switchContext.uncaught = shareArray(context.uncaught);
			switchContext.resumesAfterThrow = context.resumesAfterThrow;
			std::vector<zv::Val> entries((size_t) caseCount);
			zv::Val caseNext = shareArray(next);
			zv::Val unmatched = zend_is_true(canExit) ? shareArray(next) : emptyArray();
			for (zend_long i = caseCount - 1; i >= 0; i--) {
				zval *caseEntry = zend_hash_index_find(caseTable, (zend_ulong) i);
				HashTable *caseParts = caseEntry != NULL && Z_TYPE_P(caseEntry) == IS_ARRAY ? Z_ARRVAL_P(caseEntry) : NULL;
				zval *bodyFlow = caseParts != NULL ? childAt(caseParts, 1) : NULL;
				zval *isDefault = caseParts != NULL ? zend_hash_index_find(caseParts, 2) : NULL;
				caseNext = liveBefore(bodyFlow, std::move(caseNext), switchContext);
				if (UNEXPECTED(caseNext.isUndef())) return zv::Val();
				entries[(size_t) i] = shareArray(caseNext);
				if (isDefault == NULL || !zend_is_true(isDefault)) continue;

				unmatched = shareArray(caseNext);
			}
			for (zend_long i = caseCount - 1; i >= 0; i--) {
				zval *caseEntry = zend_hash_index_find(caseTable, (zend_ulong) i);
				HashTable *caseParts = caseEntry != NULL && Z_TYPE_P(caseEntry) == IS_ARRAY ? Z_ARRVAL_P(caseEntry) : NULL;
				zval *condition = caseParts != NULL ? childAt(caseParts, 0) : NULL;
				zval *isDefault = caseParts != NULL ? zend_hash_index_find(caseParts, 2) : NULL;
				if (isDefault != NULL && zend_is_true(isDefault)) continue;
				unmatched = liveBefore(condition, unionOf(entries[(size_t) i], unmatched), context);
				if (UNEXPECTED(unmatched.isUndef())) return zv::Val();
			}
			return liveBefore(childTable != NULL ? childAt(childTable, 0) : NULL, std::move(unmatched), context);
		}
		if (kind == PT_VLR_RETURN) return shareArray(context.return_);
		if (kind == PT_VLR_BREAK || kind == PT_VLR_CONTINUE) {
			zval *level = slot(flow, slots.controlLevel, "level");
			if (UNEXPECTED(level == NULL)) return zv::Val();
			const std::vector<zv::Val> &destinations = kind == PT_VLR_BREAK ? context.breaks : context.continues;
			zend_long index = zval_get_long(level) - 1;
			if (index < 0 || (size_t) index >= destinations.size()) return emptyArray();
			return shareArray(destinations[(size_t) index]);
		}
		if (kind == PT_VLR_STOP) return shareArray(propertyReadKeys);
		if (kind == PT_VLR_THROW) {
			zval *canExit = slot(flow, slots.controlCanExit, "canExit");
			zval *type = slot(flow, slots.controlType, "type");
			zval *canContainAnyThrowable = slot(flow, slots.controlCanContainAnyThrowable, "canContainAnyThrowable");
			zval *readsProperties = slot(flow, slots.controlReadsProperties, "readsProperties");
			if (UNEXPECTED(canExit == NULL || type == NULL || canContainAnyThrowable == NULL || readsProperties == NULL)) return zv::Val();
			if (!zend_is_true(readsProperties) && !context.resumesAfterThrow) return next;
			// code that can throw and continue is code outside of the function
			zv::Val names = zend_is_true(canExit) ? unionOf(next, propertyReadKeys) : emptyArray();
			if (context.catches.empty()) return unionOf(names, context.uncaught);
			if (Z_TYPE_P(type) != IS_OBJECT) {
				pt_throw_should_not_happen();
				return zv::Val();
			}
			if (zend_is_true(canContainAnyThrowable)) {
				zv::Val throwable;
				{
					zval out;
					zend_string *throwableName = zend_string_init(PT_LC("Throwable"), 0);
					bool created = pt_object_type_new(&out, throwableName);
					zend_string_release(throwableName);
					if (UNEXPECTED(!created)) return zv::Val();
					throwable = zv::Val::adopt(out);
				}
				for (const auto &entry : context.catches) {
					if (Z_TYPE_P(entry.first) != IS_OBJECT) continue;
					zend_long accepts = isSuperTypeOf(entry.first, throwable.raw());
					if (UNEXPECTED(accepts < 0)) return zv::Val();
					if (accepts != PT_TRI_YES) continue;
					names = unionOf(names, entry.second);
					break;
				}
			}
			for (const auto &entry : context.catches) {
				if (Z_TYPE_P(entry.first) != IS_OBJECT) {
					names = unionOf(names, entry.second);
					continue;
				}
				zend_long accepts = isSuperTypeOf(entry.first, type);
				if (UNEXPECTED(accepts < 0)) return zv::Val();
				bool destinationReached = accepts != PT_TRI_NO;
				if (!destinationReached) {
					zend_long reverse = isSuperTypeOf(type, entry.first);
					if (UNEXPECTED(reverse < 0)) return zv::Val();
					destinationReached = reverse != PT_TRI_NO;
				}
				if (destinationReached) {
					names = unionOf(names, entry.second);
				}
				if (accepts == PT_TRI_YES) return names;
			}
			return unionOf(names, context.uncaught);
		}
		if (kind == PT_VLR_TRY_CATCH) {
			zval *finally = childTable != NULL ? childAt(childTable, 1) : NULL;
			zv::Val normal = liveBefore(finally, std::move(next), context);
			if (UNEXPECTED(normal.isUndef())) return zv::Val();
			std::vector<zv::Val> breaks;
			breaks.reserve(context.breaks.size());
			for (const zv::Val &destination : context.breaks) {
				zv::Val live = liveBefore(finally, shareArray(destination), context);
				if (UNEXPECTED(live.isUndef())) return zv::Val();
				breaks.push_back(std::move(live));
			}
			std::vector<zv::Val> continues;
			continues.reserve(context.continues.size());
			for (const zv::Val &destination : context.continues) {
				zv::Val live = liveBefore(finally, shareArray(destination), context);
				if (UNEXPECTED(live.isUndef())) return zv::Val();
				continues.push_back(std::move(live));
			}
			std::vector<std::pair<zval *, zv::Val>> outerCatches;
			outerCatches.reserve(context.catches.size());
			for (const auto &entry : context.catches) {
				zv::Val live = liveBefore(finally, shareArray(entry.second), context);
				if (UNEXPECTED(live.isUndef())) return zv::Val();
				outerCatches.emplace_back(entry.first, std::move(live));
			}
			Context catchContext;
			catchContext.return_ = liveBefore(finally, shareArray(context.return_), context);
			if (UNEXPECTED(catchContext.return_.isUndef())) return zv::Val();
			catchContext.breaks = Context::shareAll(breaks);
			catchContext.continues = Context::shareAll(continues);
			catchContext.catches = Context::shareCatches(outerCatches);
			catchContext.uncaught = liveBefore(finally, shareArray(context.uncaught), context);
			if (UNEXPECTED(catchContext.uncaught.isUndef())) return zv::Val();
			catchContext.resumesAfterThrow = true;
			zval *catches = slot(flow, slots.controlCatches, "catches");
			if (UNEXPECTED(catches == NULL)) return zv::Val();
			std::vector<std::pair<zval *, zv::Val>> allCatches;
			zval *nullType = &EG(uninitialized_zval);
			zv::Val deadCatches = emptyArray();
			if (Z_TYPE_P(catches) == IS_ARRAY) {
				for (auto entry : zv::TableRef(Z_ARRVAL_P(catches))) {
					zv::Ref catchEntry = entry.value().deref();
					if (!catchEntry.isArray()) continue;
					zval *catchType = zend_hash_index_find(catchEntry.asArrayTable(), 0);
					zval *catchFlow = childAt(catchEntry.asArrayTable(), 1);
					if (UNEXPECTED(catchType == NULL)) continue;
					ZVAL_DEREF(catchType);
					zv::Val live = liveBefore(catchFlow, shareArray(normal), catchContext);
					if (UNEXPECTED(live.isUndef())) return zv::Val();
					if (Z_TYPE_P(catchType) == IS_NULL) {
						deadCatches = unionOf(deadCatches, live);
						continue;
					}
					allCatches.emplace_back(catchType, std::move(live));
				}
			}
			bool hasDeadCatches = countOf(deadCatches) > 0;
			if (hasDeadCatches) {
				// a catch no throw point reaches counts as entered from anywhere in
				// the try block: from its start, its end, and every throw in it
				allCatches.insert(allCatches.begin(), std::make_pair(nullType, shareArray(deadCatches)));
				normal = unionOf(normal, deadCatches);
			}
			for (auto &entry : outerCatches) {
				allCatches.emplace_back(entry.first, std::move(entry.second));
			}
			Context bodyContext;
			bodyContext.return_ = shareArray(catchContext.return_);
			bodyContext.breaks = std::move(breaks);
			bodyContext.continues = std::move(continues);
			bodyContext.catches = std::move(allCatches);
			bodyContext.uncaught = shareArray(catchContext.uncaught);
			bodyContext.resumesAfterThrow = true;
			zv::Val bodyLive = liveBefore(childTable != NULL ? childAt(childTable, 0) : NULL, std::move(normal), bodyContext);
			if (UNEXPECTED(bodyLive.isUndef()) || !hasDeadCatches) return bodyLive;
			return unionOf(bodyLive, deadCatches);
		}
		if (kind == PT_VLR_READ_ALL) {
			readNames = unionOf(readNames, mentionedNames);
			return unionOf(unionOf(next, allReadKeys), propertyReadKeys);
		}
		if (kind == PT_VLR_READ_PROPERTIES) return unionOf(next, propertyReadKeys);
		return next;
	}

	/* $a->isSuperTypeOf($b)->result as a PT_TRI_* value; -1 = pending exception */
	[[nodiscard]] static zend_long isSuperTypeOf(zval *a, zval *b)
	{
		if (UNEXPECTED(Z_TYPE_P(a) != IS_OBJECT || Z_TYPE_P(b) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: expected a Type in a catch clause");
			return -1;
		}
		zv::Val result = pt_type_op(Z_OBJ_P(a), PT_OP_IS_SUPER_TYPE_OF, 1, b);
		if (UNEXPECTED(result.isUndef())) return -1;
		if (UNEXPECTED(Z_TYPE_P(result.raw()) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: isSuperTypeOf() did not return a result object");
			return -1;
		}
		return pt_result_value(Z_OBJ_P(result.raw()));
	}

	/*
	 * Mirrors bindingProbe(): sprintf("\0%s\0%d%s", name, id, armed ? "\0" : "")
	 * — a key no read can produce.
	 */
	static zv::Str bindingProbe(const WriteView &binding, bool armed)
	{
		zend_string *name = binding.nameStr;
		smart_str probe = { NULL, 0 };
		smart_str_appendc(&probe, '\0');
		smart_str_append(&probe, name);
		smart_str_appendc(&probe, '\0');
		smart_str_append_long(&probe, binding.id);
		if (armed) {
			smart_str_appendc(&probe, '\0');
		}
		smart_str_0(&probe);
		return zv::Str::adopt(probe.s);
	}

	/* Mirrors passBindingProbes(); $write NULL for null; UNDEF = pending exception. */
	zv::Val passBindingProbes(zv::Val next, zend_string *name, const WriteView *write, bool discard)
	{
		/* sprintf("\0%s\0", $name) */
		size_t prefixLen = ZSTR_LEN(name) + 2;
		zv::Str prefixStr = zv::Str::adopt(zend_string_alloc(prefixLen, 0));
		char *prefix = ZSTR_VAL(prefixStr.get());
		prefix[0] = '\0';
		memcpy(prefix + 1, ZSTR_VAL(name), ZSTR_LEN(name));
		prefix[prefixLen - 1] = '\0';
		prefix[prefixLen] = '\0';
		/* array_keys($next) snapshots the keys: the table walked is the one
		 * before any removal (a removal separates a shared table and marks a
		 * bucket of an unshared one — the walk sees every original key
		 * either way) */
		HashTable *keys = tableOf(next);
		for (auto entry : zv::TableRef(keys)) {
			zend_string *key = entry.stringKeyOrNull();
			if (key == NULL || ZSTR_LEN(key) < prefixLen || memcmp(ZSTR_VAL(key), prefix, prefixLen) != 0) continue;
			const char *id = ZSTR_VAL(key) + prefixLen;
			size_t idLen = ZSTR_LEN(key) - prefixLen;
			bool armed = idLen > 0 && id[idLen - 1] == '\0';
			zend_long bindingId = ZEND_STRTOL(id, NULL, 10);
			if (write != NULL) {
				HashTable *ownIds = innerTable(ownWriteIds, bindingId);
				if (ownIds != NULL && zend_hash_index_exists(ownIds, (zend_ulong) write->id)) continue;
			}
			if (armed && !discard) {
				zval *statement = zend_hash_index_find(tableOf(loopStatements), (zend_ulong) bindingId);
				if (statement != NULL) {
					setIndex(variableOverwritingLoops, bindingId, statement);
				} else {
					/* the twin reads an undefined offset here: a warning and null */
					zend_error(E_WARNING, "Undefined array key " ZEND_LONG_FMT, bindingId);
					zval nullValue;
					ZVAL_NULL(&nullValue);
					setIndex(variableOverwritingLoops, bindingId, &nullValue);
				}
			}
			if (write == NULL || write->offsetWrite) {
				// an alias or an offset write keeps the variable - the probe
				// carries on to the assignment that created it
				continue;
			}
			zv::Str held = zv::Str::copyOf(key);
			unsetKey(next, held.get());
		}

		return next;
	}

	/* Mirrors offsetKey(): (is_int($offset) ? 'i:' : 's:') . $offset */
	static zv::Str offsetKey(zval *offset)
	{
		smart_str key = { NULL, 0 };
		if (Z_TYPE_P(offset) == IS_LONG) {
			smart_str_appendl(&key, "i:", 2);
			smart_str_append_long(&key, Z_LVAL_P(offset));
		} else {
			smart_str_appendl(&key, "s:", 2);
			zend_string *str = zval_get_string(offset);
			smart_str_append(&key, str);
			zend_string_release(str);
		}
		smart_str_0(&key);
		return zv::Str::adopt(key.s);
	}

	/* $name . "\0" . $slot . "\0" . $targetId */
	static zv::Str accessKey(zend_string *name, zend_string *slotName, zend_long targetId)
	{
		smart_str key = { NULL, 0 };
		smart_str_append(&key, name);
		smart_str_appendc(&key, '\0');
		smart_str_append(&key, slotName);
		smart_str_appendc(&key, '\0');
		smart_str_append_long(&key, targetId);
		smart_str_0(&key);
		return zv::Str::adopt(key.s);
	}

	/* Mirrors compileAccesses(); false = pending exception. */
	[[nodiscard]] bool compileAccesses(const zv::Val &accessesByName)
	{
		zend_string *containerSlot = zend_string_init(PT_LC("container"), 0);
		zend_string *unknownSlot = zend_string_init(PT_LC("unknown"), 0);
		bool ok = compileAccessesWith(accessesByName, containerSlot, unknownSlot);
		zend_string_release(containerSlot);
		zend_string_release(unknownSlot);
		return ok;
	}

	bool compileAccessesWith(const zv::Val &accessesByName, zend_string *containerSlot, zend_string *unknownSlot)
	{
		for (auto nameEntry : zv::TableRef(tableOf(accessesByName))) {
			zend_string *name = nameEntry.stringKeyOrNull();
			zv::Ref accessList = nameEntry.value().deref();
			if (UNEXPECTED(name == NULL || !accessList.isArray())) continue;
			HashTable *accessTable = accessList.asArrayTable();
			/* $slots = ['container' => true, 'unknown' => true] + every offset */
			zv::Val slotSet = emptyArray();
			setTrue(slotSet, containerSlot);
			setTrue(slotSet, unknownSlot);
			for (auto entry : zv::TableRef(accessTable)) {
				zend_object *access = Z_OBJ_P(entry.value().deref().raw());
				zval *write = slot(access, slots.accessWrite, "write");
				if (UNEXPECTED(write == NULL)) return false;
				zv::Val offset;
				if (Z_TYPE_P(write) == IS_OBJECT) {
					WriteView view;
					if (UNEXPECTED(!view.load(write))) return false;
					offset = std::move(view.offset);
				} else {
					zval *accessOffset = slot(access, slots.accessOffset, "offset");
					if (UNEXPECTED(accessOffset == NULL)) return false;
					offset = zv::Val::copyOf(zv::Ref(accessOffset));
				}
				if (Z_TYPE_P(offset.raw()) == IS_NULL) continue;

				zv::Str key = offsetKey(offset.raw());
				setTrue(slotSet, key.get());
			}
			zv::Val keysBySlot = emptyArray();
			for (auto entry : zv::TableRef(accessTable)) {
				zend_object *access = Z_OBJ_P(entry.value().deref().raw());
				FlowKind kind = kindOfFlow(access, slots.accessKind);
				if (UNEXPECTED(EG(exception))) return false;
				if (kind != PT_VLR_READ && kind != PT_VLR_ESCAPE) continue;
				zval *container = slot(access, slots.accessContainer, "container");
				zval *accessOffset = slot(access, slots.accessOffset, "offset");
				zval *targetId = slot(access, slots.accessTargetId, "targetId");
				if (UNEXPECTED(container == NULL || accessOffset == NULL || targetId == NULL)) return false;
				zv::Val selected;
				if (zend_is_true(container)) {
					selected = emptyArray();
					setTrue(selected, containerSlot);
				} else if (Z_TYPE_P(accessOffset) != IS_NULL) {
					selected = emptyArray();
					setTrue(selected, containerSlot);
					zv::Str key = offsetKey(accessOffset);
					setTrue(selected, key.get());
				} else {
					selected = shareArray(slotSet);
				}
				zend_long targetIdValue = Z_TYPE_P(targetId) == IS_NULL ? 0 : zval_get_long(targetId);
				for (auto slotEntry : zv::TableRef(tableOf(selected))) {
					zend_string *slotName = slotEntry.stringKeyOrNull();
					if (slotName == NULL) continue;
					zv::Str key = accessKey(name, slotName, targetIdValue);
					zval *bySlot = innerSlotByKey(keysBySlot, slotName);
					Z_TRY_ADDREF_P(targetId);
					zend_hash_update(Z_ARRVAL_P(bySlot), key.get(), targetId);
					zval *byAccess = innerSlot(readKeys, (zend_long) access->handle);
					zval trueValue;
					ZVAL_TRUE(&trueValue);
					zend_hash_update(Z_ARRVAL_P(byAccess), key.get(), &trueValue);
					zval *byName = innerSlotByKey(nameKeys, name);
					zend_hash_update(Z_ARRVAL_P(byName), key.get(), &trueValue);
				}
			}
			// A dynamic observation sees every offset, including ones never named by a read.
			if (readsAllVariables) {
				for (auto slotEntry : zv::TableRef(tableOf(slotSet))) {
					zend_string *slotName = slotEntry.stringKeyOrNull();
					if (slotName == NULL) continue;
					zv::Str key = accessKey(name, slotName, 0);
					zval *bySlot = innerSlotByKey(keysBySlot, slotName);
					zval nullValue;
					ZVAL_NULL(&nullValue);
					zend_hash_update(Z_ARRVAL_P(bySlot), key.get(), &nullValue);
					setTrue(allReadKeys, key.get());
					zval *byName = innerSlotByKey(nameKeys, name);
					zval trueValue;
					ZVAL_TRUE(&trueValue);
					zend_hash_update(Z_ARRVAL_P(byName), key.get(), &trueValue);
				}
			}
			if (isTrueAt(propertyAccesses, name)) {
				zv::Str key = accessKey(name, unknownSlot, 0);
				zval *bySlot = innerSlotByKey(keysBySlot, unknownSlot);
				zval nullValue;
				ZVAL_NULL(&nullValue);
				zend_hash_update(Z_ARRVAL_P(bySlot), key.get(), &nullValue);
				setTrue(propertyReadKeys, key.get());
			}
			/* the keys of every slot, shared by all writes of the whole
			 * variable instead of copied into each of them */
			zv::Val allKeys = emptyArray();
			for (auto slotEntry : zv::TableRef(tableOf(keysBySlot))) {
				zv::Ref keys = slotEntry.value().deref();
				if (!keys.isArray()) continue;
				SEPARATE_ARRAY(allKeys.raw());
				zend_hash_merge(Z_ARRVAL_P(allKeys.raw()), keys.asArrayTable(), zval_add_ref, 0);
			}
			zv::Val offsetKeys = shareArray(allKeys);
			HashTable *containerKeys = innerTableByKey(keysBySlot, containerSlot);
			if (containerKeys != NULL) {
				for (auto keyEntry : zv::TableRef(containerKeys)) {
					zend_string *key = keyEntry.stringKeyOrNull();
					if (key != NULL) {
						unsetKey(offsetKeys, key);
					}
				}
			}
			zv::Val allKills = trueForKeys(allKeys);
			for (auto entry : zv::TableRef(accessTable)) {
				zend_object *access = Z_OBJ_P(entry.value().deref().raw());
				zval *write = slot(access, slots.accessWrite, "write");
				if (UNEXPECTED(write == NULL)) return false;
				if (Z_TYPE_P(write) != IS_OBJECT) continue;
				WriteView view;
				if (UNEXPECTED(!view.load(write))) return false;
				zend_long id = view.id;
				zv::Val keys;
				bool kills;
				bool whole = false;
				if (view.offsetWrite && !view.offsetIsNull) {
					zv::Str slotName = offsetKey(view.offset.raw());
					HashTable *slotKeys = innerTableByKey(keysBySlot, slotName.get());
					zval keysValue = (slotKeys != NULL ? zv::Arr::copyOfTable(slotKeys) : zv::Arr::empty()).take();
					keys = zv::Val::adopt(keysValue);
					kills = view.replacesOffset;
				} else {
					whole = !view.offsetWrite;
					keys = shareArray(whole ? allKeys : offsetKeys);
					kills = whole;
				}
				if (countOf(keys) == 0) continue;
				addKeysAt(observedKeys, id, keys);
				if (!kills) continue;

				if (whole) {
					addKeysAt(killedKeys, id, allKills);
				} else {
					addKeysAt(killedKeys, id, trueForKeys(keys));
				}
			}
			if (UNEXPECTED(!compileOverwrites(name, accessTable))) return false;
		}
		return true;
	}

	/* Mirrors compileOverwrites(); false = pending exception. */
	[[nodiscard]] bool compileOverwrites(zend_string *name, HashTable *accessTable)
	{
		zv::Val slotMarkers = emptyArray();
		for (auto entry : zv::TableRef(accessTable)) {
			zend_object *access = Z_OBJ_P(entry.value().deref().raw());
			zval *write = slot(access, slots.accessWrite, "write");
			if (UNEXPECTED(write == NULL)) return false;
			if (Z_TYPE_P(write) != IS_OBJECT) continue;
			FlowKind kind = kindOfFlow(access, slots.accessKind);
			if (UNEXPECTED(EG(exception))) return false;
			if (kind != PT_VLR_WRITE) continue;
			WriteView view;
			if (UNEXPECTED(!view.load(write))) return false;
			zv::Str slotName;
			if (!replacedSlot(view, slotName)) continue;
			/* "\1" . $name . "\0" . $slot . "\0" . $id */
			smart_str key = { NULL, 0 };
			smart_str_appendc(&key, '\1');
			smart_str_append(&key, name);
			smart_str_appendc(&key, '\0');
			smart_str_append(&key, slotName.get());
			smart_str_appendc(&key, '\0');
			smart_str_append_long(&key, view.id);
			smart_str_0(&key);
			zv::Str marker = zv::Str::adopt(key.s);
			zval *bySlot = innerSlotByKey(slotMarkers, slotName.get());
			zval idValue;
			ZVAL_LONG(&idValue, view.id);
			zend_hash_update(Z_ARRVAL_P(bySlot), marker.get(), &idValue);
			zval markerValue;
			ZVAL_STR(&markerValue, marker.get());
			setIndex(overwriteMarkers, view.id, &markerValue);
		}
		if (countOf(slotMarkers) == 0) return true;

		zval *stored = innerSlotByKey(markersBySlot, name);
		zval_ptr_dtor(stored);
		ZVAL_COPY(stored, slotMarkers.raw());
		zv::Val markersOfName = emptyArray();
		for (auto slotEntry : zv::TableRef(tableOf(slotMarkers))) {
			zv::Ref markers = slotEntry.value().deref();
			if (!markers.isArray()) continue;
			SEPARATE_ARRAY(markersOfName.raw());
			zend_hash_merge(Z_ARRVAL_P(markersOfName.raw()), markers.asArrayTable(), zval_add_ref, 0);
		}
		zval *storedOfName = innerSlotByKey(markersByName, name);
		zval_ptr_dtor(storedOfName);
		ZVAL_COPY(storedOfName, markersOfName.raw());
		return true;
	}

	/* Mirrors replacedSlot(); false for null. */
	static bool replacedSlot(WriteView &view, zv::Str &slotName)
	{
		if (!view.offsetWrite) {
			slotName = zv::Str::copyOf(ZSTR_EMPTY_ALLOC());
			return true;
		}
		if (view.offsetIsNull || !view.replacesOffset) return false;
		slotName = offsetKey(view.offset.raw());
		return true;
	}

	/* Mirrors observeOverwrite(). */
	void observeOverwrite(WriteView &write, const zv::Val &next)
	{
		HashTable *bySlot = innerTableByKey(markersBySlot, write.nameStr);
		if (bySlot == NULL) return;
		if (observesOverwriteMarker(write, zend_hash_find(bySlot, ZSTR_EMPTY_ALLOC()), next)) {
			setTrueIndex(overwrittenIds, write.id);
			return;
		}
		if (write.offsetWrite && !write.offsetIsNull) {
			zv::Str offsetSlot = offsetKey(write.offset.raw());
			if (observesOverwriteMarker(write, zend_hash_find(bySlot, offsetSlot.get()), next)) {
				setTrueIndex(overwrittenIds, write.id);
			}
		}
	}

	/* whether $next holds one of $markers left by another write than $write
	 * and the array literal it is an item of - walking the smaller of the two */
	static bool observesOverwriteMarker(const WriteView &write, zval *markersValue, const zv::Val &next)
	{
		if (markersValue == NULL) return false;
		ZVAL_DEREF(markersValue);
		if (Z_TYPE_P(markersValue) != IS_ARRAY) return false;
		HashTable *markers = Z_ARRVAL_P(markersValue);
		bool walkMarkers = zend_hash_num_elements(markers) <= countOf(next);
		for (auto entry : zv::TableRef(walkMarkers ? markers : tableOf(next))) {
			zend_string *key = entry.stringKeyOrNull();
			if (key == NULL) continue;
			zval *writer;
			if (walkMarkers) {
				if (!isTrueAt(next, key)) continue;
				writer = entry.value().deref().raw();
			} else {
				writer = zend_hash_find(markers, key);
				if (writer == NULL) continue;
				ZVAL_DEREF(writer);
			}
			// a loop running the same write again replaces nothing it
			// wrote - nor the items of the array literal it assigns
			zend_long writerId = zval_get_long(writer);
			if (writerId == write.id || (!write.parentIdIsNull && writerId == write.parentId)) continue;
			return true;
		}
		return false;
	}

	/* Mirrors killOverwriteMarkers(). */
	void killOverwriteMarkers(WriteView &write, zv::Val &next)
	{
		HashTable *bySlot = innerTableByKey(markersBySlot, write.nameStr);
		if (bySlot == NULL) return;
		zv::Str slotName;
		if (!replacedSlot(write, slotName)) return;
		if (ZSTR_LEN(slotName.get()) == 0) {
			withoutKeys(next, innerTableByKey(markersByName, write.nameStr));
			return;
		}
		zval *markers = zend_hash_find(bySlot, slotName.get());
		if (markers == NULL) return;
		ZVAL_DEREF(markers);
		if (Z_TYPE_P(markers) != IS_ARRAY) return;
		withoutKeys(next, Z_ARRVAL_P(markers));
	}

	/* Mirrors observeWrite(). */
	void observeWrite(zend_long id, const zv::Val &next)
	{
		HashTable *observed = innerTable(observedKeys, id);
		if (observed == NULL) return;
		/* walk the smaller of the two sets */
		zv::Val live;
		if (zend_hash_num_elements(observed) > countOf(next)) {
			live = emptyArray();
			for (auto entry : zv::TableRef(tableOf(next))) {
				zend_string *key = entry.stringKeyOrNull();
				if (key == NULL) continue;
				zval *targetId = zend_hash_find(observed, key);
				if (targetId == NULL) continue;
				SEPARATE_ARRAY(live.raw());
				Z_TRY_ADDREF_P(targetId);
				zend_hash_update(Z_ARRVAL_P(live.raw()), key, targetId);
			}
			observed = tableOf(live);
		}
		for (auto entry : zv::TableRef(observed)) {
			zend_string *key = entry.stringKeyOrNull();
			if (key == NULL || !isTrueAt(next, key)) continue;
			setTrueIndex(observedIds, id);
			zv::Ref targetId = entry.value().deref();
			if (targetId.isNull()) {
				setTrueIndex(readIds, id);
			} else {
				zval *dependents = innerSlot(dependencies, targetId.toLong());
				zval trueValue;
				ZVAL_TRUE(&trueValue);
				zend_hash_index_update(Z_ARRVAL_P(dependents), (zend_ulong) id, &trueValue);
			}
		}
	}

	/* Mirrors resolveDependencies(); false = pending exception. */
	[[nodiscard]] bool resolveDependencies()
	{
		std::vector<std::pair<zend_long, bool>> stack;
		for (auto entry : zv::TableRef(tableOf(readIds))) {
			stack.emplace_back((zend_long) entry.indexKey(), false);
		}
		for (auto entry : zv::TableRef(tableOf(inputSinks))) {
			stack.emplace_back((zend_long) entry.indexKey(), true);
		}
		for (auto entry : zv::TableRef(tableOf(writes))) {
			zv::Val name = writeName(entry.value().deref().raw());
			if (UNEXPECTED(name.isUndef())) return false;
			if (Z_TYPE_P(name.raw()) != IS_STRING || !isTrueAt(escapedNames, Z_STR_P(name.raw()))) continue;
			// a write to an aliased variable is observable through the alias,
			// so whatever flows into it is used; whether the write itself is
			// read stays with the flow-sensitive capture read
			stack.emplace_back((zend_long) entry.indexKey(), false);
			stack.emplace_back((zend_long) entry.indexKey(), true);
		}
		/* $visited["$id:inputs"] / ["$id:value"] as (id, inputs) pairs */
		zv::ScratchTable visited(16);
		while (!stack.empty()) {
			std::pair<zend_long, bool> top = stack.back();
			stack.pop_back();
			zend_long id = top.first;
			bool inputs = top.second;
			zend_ulong visitedKey = ((zend_ulong) id << 1) | (inputs ? 1 : 0);
			if (zend_hash_index_exists(visited.table(), visitedKey)) continue;
			zval marker;
			ZVAL_TRUE(&marker);
			zend_hash_index_add_new(visited.table(), visitedKey, &marker);
			HashTable *dependents = innerTable(dependencies, id);
			if (dependents != NULL) {
				for (auto entry : zv::TableRef(dependents)) {
					setTrueIndex(readIds, (zend_long) entry.indexKey());
					stack.emplace_back((zend_long) entry.indexKey(), false);
				}
			}
			HashTable *sources = innerTable(inputCopies, id);
			if (sources != NULL) {
				for (auto entry : zv::TableRef(sources)) {
					stack.emplace_back((zend_long) entry.indexKey(), true);
				}
			}
			if (!inputs) continue;
			HashTable *items = innerTable(literalItems, id);
			if (items != NULL) {
				for (auto entry : zv::TableRef(items)) {
					zend_long itemId;
					if (UNEXPECTED(!writeId(entry.value().deref().raw(), itemId))) return false;
					stack.emplace_back(itemId, true);
				}
			}
		}
		return true;
	}

	/* Mirrors resolveCoverage(). */
	void resolveCoverage()
	{
		std::vector<zend_long> stack;
		for (auto entry : zv::TableRef(tableOf(writes))) {
			zend_long id = (zend_long) entry.indexKey();
			if (isTrueAtIndex(observedIds, id) || isTrueAtIndex(readIds, id)) continue;

			stack.push_back(id);
		}
		zv::ScratchTable visited(16);
		while (!stack.empty()) {
			zend_long id = stack.back();
			stack.pop_back();
			if (zend_hash_index_exists(visited.table(), (zend_ulong) id)) continue;
			zval marker;
			ZVAL_TRUE(&marker);
			zend_hash_index_add_new(visited.table(), (zend_ulong) id, &marker);
			std::vector<zend_long> sources;
			HashTable *dependents = innerTable(dependencies, id);
			if (dependents != NULL) {
				for (auto entry : zv::TableRef(dependents)) {
					sources.push_back((zend_long) entry.indexKey());
				}
			}
			HashTable *copies = innerTable(inputCopies, id);
			if (copies != NULL) {
				for (auto entry : zv::TableRef(copies)) {
					// the inputs of $copied flow into $id as well
					HashTable *copiedDependents = innerTable(dependencies, (zend_long) entry.indexKey());
					if (copiedDependents == NULL) continue;
					for (auto dependent : zv::TableRef(copiedDependents)) {
						sources.push_back((zend_long) dependent.indexKey());
					}
				}
			}
			for (zend_long source : sources) {
				setTrueIndex(coveredIds, source);
				stack.push_back(source);
			}
		}
	}
};

} // namespace phpstanturbo

using phpstanturbo::VariableLivenessResolver;

zv::Val pt_variable_liveness_resolver_resolve(zval *function, zval *flow)
{
	return VariableLivenessResolver::resolve(function, flow != NULL && Z_TYPE_P(flow) == IS_NULL ? NULL : flow);
}

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_variable_liveness_resolver)
{
	reg::Class cls("PHPStan\\Analyser\\VariableLivenessResolver");
	ptdecl::VariableLivenessResolver::declareClass(cls);
	/* the twin's per-resolution state; resolve() keeps it in C++ and never
	 * instantiates the class, but the declaration is the twin's */
	ptdecl::VariableLivenessResolver::declareProperties(cls);

	cls.method(sigs::resolve, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *function, *flow;
		if (!zp::parse<zp::Obj, zp::ObjOrNull>(execute_data, function, flow)) RETURN_THROWS();
		zv::Val result = VariableLivenessResolver::resolve(function, flow);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.shadow(&pt_ce_variable_liveness_resolver);
}

/* }}} */
