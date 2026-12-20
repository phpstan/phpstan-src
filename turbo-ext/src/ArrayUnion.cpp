/*
 * PHPStanTurbo\ArrayUnion — native implementation of
 * PHPStan\Type\Combinator\ArrayUnion.
 *
 * Declared as PHPStan\Type\Combinator\ArrayUnion itself at activation: a
 * final class of static methods, which the native array rules and widening
 * steps call through the C++ entry points in ArrayUnion.h, without a frame.
 * The handle class below mirrors the twin method for method; the twin's
 * keyed arrays become index lists (ArrayUnion.h), except where their keys
 * are descriptions or array keys, which stay engine hash tables with the
 * engine's own key coercion and insertion order. reduceShapes() keeps the
 * twin's indexes of visited shapes as plain vectors: they are only ever
 * asked for sets of shapes, which the twin sorts by index before trying
 * them.
 */

#include "ArrayUnion.h"
#include "generated/ArrayUnion.h"

namespace sigs = ptdecl::ArrayUnion::sig;

#include <algorithm>
#include <map>
#include <string>
#include <unordered_map>
#include <utility>

static zend_class_entry *pt_ce_array_union = nullptr;

namespace phpstanturbo::arrays {

/* {{{ helpers */

/* PHP's crc32(): the reflected CRC-32 of IEEE 802.3 */
static uint32_t crc32Of(const char *data, size_t len)
{
	static uint32_t table[256];
	static bool initialized = false;
	if (UNEXPECTED(!initialized)) {
		for (uint32_t i = 0; i < 256; i++) {
			uint32_t c = i;
			for (int k = 0; k < 8; k++) {
				c = (c & 1) ? (0xEDB88320u ^ (c >> 1)) : (c >> 1);
			}
			table[i] = c;
		}
		initialized = true;
	}
	uint32_t crc = 0xFFFFFFFFu;
	for (size_t i = 0; i < len; i++) {
		crc = table[(crc ^ (unsigned char) data[i]) & 0xFF] ^ (crc >> 8);
	}
	return crc ^ 0xFFFFFFFFu;
}

static uint32_t crc32Of(const std::string &data)
{
	return crc32Of(data.data(), data.size());
}

/* serialize($value) of a scalar or null into out; false = pending exception
 * (a float goes through the engine's serialize(), which formats it with
 * serialize_precision) */
[[nodiscard]] static bool appendSerialized(std::string &out, zval *value)
{
	char buffer[64];
	switch (Z_TYPE_P(value)) {
		case IS_NULL:
			out.append("N;");
			return true;
		case IS_FALSE:
			out.append("b:0;");
			return true;
		case IS_TRUE:
			out.append("b:1;");
			return true;
		case IS_LONG: {
			int n = snprintf(buffer, sizeof(buffer), "i:" ZEND_LONG_FMT ";", Z_LVAL_P(value));
			out.append(buffer, (size_t) n);
			return true;
		}
		case IS_STRING: {
			int n = snprintf(buffer, sizeof(buffer), "s:%zu:\"", ZSTR_LEN(Z_STR_P(value)));
			out.append(buffer, (size_t) n);
			out.append(ZSTR_VAL(Z_STR_P(value)), ZSTR_LEN(Z_STR_P(value)));
			out.append("\";");
			return true;
		}
		default: {
			zend_function *fn = (zend_function *) zend_hash_str_find_ptr(EG(function_table), PT_LC("serialize"));
			if (UNEXPECTED(fn == NULL)) {
				zend_throw_error(NULL, "phpstan_turbo: serialize() not found");
				return false;
			}
			zval result;
			ZVAL_UNDEF(&result);
			zend_call_known_function(fn, NULL, NULL, &result, 1, value, NULL);
			zv::Val serialized = zv::Val::adopt(result);
			if (UNEXPECTED(EG(exception) != NULL || Z_TYPE_P(serialized.raw()) != IS_STRING)) {
				if (EG(exception) == NULL) zend_throw_error(NULL, "phpstan_turbo: serialize() must return string");
				return false;
			}
			out.append(Z_STRVAL_P(serialized.raw()), Z_STRLEN_P(serialized.raw()));
			return true;
		}
	}
}

/* the value of a key type ($keyType->getValue()): an int or a string;
 * UNDEF = pending exception */
static zv::Val keyValue(zval *keyType)
{
	zv::Val value = op(keyType, PT_OP_GET_VALUE);
	if (UNEXPECTED(value.isUndef())) return zv::Val();
	if (UNEXPECTED(Z_TYPE_P(value.raw()) != IS_LONG && Z_TYPE_P(value.raw()) != IS_STRING)) {
		zend_type_error("phpstan_turbo: an array key must be int or string, %s given", zend_zval_value_name(value.raw()));
		return zv::Val();
	}
	return value;
}

/* $type->describe(VerbosityLevel::<level>()) as a string; UNDEF = pending
 * exception */
static zv::Val describe(zval *type, zend_long level)
{
	zval *verbosity = pt_verbosity_level_singleton(level);
	if (UNEXPECTED(verbosity == NULL)) return zv::Val();
	zv::Val description = op(type, PT_OP_DESCRIBE, 1, verbosity);
	if (UNEXPECTED(description.isUndef())) return zv::Val();
	if (UNEXPECTED(Z_TYPE_P(description.raw()) != IS_STRING)) {
		zend_type_error("phpstan_turbo: describe() must return string");
		return zv::Val();
	}
	return description;
}

/* $array[$key] of a PHP array keyed the way PHP keys it (a numeric string
 * is an int key) */
static zval *findKey(HashTable *table, zval *key)
{
	if (Z_TYPE_P(key) == IS_LONG) return zend_hash_index_find(table, (zend_ulong) Z_LVAL_P(key));
	return zend_symtable_find(table, Z_STR_P(key));
}

static zval *updateKey(HashTable *table, zval *key, zval *value)
{
	if (Z_TYPE_P(key) == IS_LONG) return zend_hash_index_update(table, (zend_ulong) Z_LVAL_P(key), value);
	return zend_symtable_update(table, Z_STR_P(key), value);
}

/* an object the twin keeps in a function-static variable for the process:
 * here for the request (the engine frees every object at its end, so a
 * value from an earlier request is dropped, never released) */
struct RequestStatic
{
	zval value;
	uint32_t generation;
	bool set;
};

static zval *requestStatic(RequestStatic &slot)
{
	if (slot.set && slot.generation == pt_engine_generation) return &slot.value;
	return NULL;
}

static void requestStaticStore(RequestStatic &slot, zv::Val value)
{
	slot.value = value.take();
	slot.generation = pt_engine_generation;
	slot.set = true;
}

/* }}} */

/* Mirrors PHPStan\Type\Combinator\ArrayUnion (static methods only). */
class ArrayUnion
{
public:
	/* what values a shape has (the twin's OTHER_VALUES, SINGLE_VALUES and
	 * SINGLE_VALUE_SHAPE) */
	enum Values : int
	{
		OTHER_VALUES = 0,
		SINGLE_VALUES = 1,
		SINGLE_VALUE_SHAPE = 2,
	};

	/* the kinds of the hashes a shape is found by (HASH_SHAPE,
	 * HASH_WITH_KEY_MORE, HASH_OTHER_VALUE) */
	enum HashKind : int
	{
		HASH_SHAPE = 0,
		HASH_WITH_KEY_MORE = 1,
		HASH_OTHER_VALUE = 2,
	};

	static bool getArrayMembers(TypeList &types, Indices &out)
	{
		out.clear();
		for (uint32_t i = 0; i < types.size(); i++) {
			zval *type = types[i].raw();
			zend_long mask = kindMask(type);
			if (UNEXPECTED(mask < 0)) return false;
			if ((mask & ~KIND_ARRAY) != 0) continue;
			zend_long isArray = trinaryOp(type, PT_OP_IS_ARRAY);
			if (UNEXPECTED(isArray < 0)) return false;
			if (isArray != PT_TRI_YES) continue;
			int excluded = instanceOfMap(type, PT_CLASS_LATE_RESOLVABLE_TYPE);
			if (excluded == 0) excluded = instanceOfMap(type, PT_CLASS_RECURSIVE_TYPE);
			if (excluded == 0) excluded = instanceOfMap(type, PT_CLASS_RECURSIVE_TYPE_REFERENCE);
			if (UNEXPECTED(excluded < 0)) return false;
			if (excluded) continue;
			out.push_back(i);
		}
		return true;
	}

	static TypeList replaceArrayMembers(TypeList &types, const std::vector<bool> &replaced, TypeList &arrays)
	{
		TypeList result;
		result.reserve(types.size() + arrays.size());
		for (size_t i = 0; i < types.size(); i++) {
			if (i < replaced.size() && replaced[i]) continue;
			result.push_back(copyOf(types[i].raw()));
		}
		for (zv::Val &array : arrays) {
			result.push_back(copyOf(array.raw()));
		}
		return result;
	}

	static bool getMergeableArrays(TypeList &types, Indices &arrays, Indices &dropped)
	{
		dropped.clear();
		if (UNEXPECTED(!getArrayMembers(types, arrays))) return false;
		int emptyArray;
		if (UNEXPECTED(!findEmptyArrayNextToOversizedArray(types, arrays, emptyArray))) return false;
		if (emptyArray < 0) return true;

		Indices kept;
		kept.reserve(arrays.size());
		for (uint32_t i : arrays) {
			zval *arrayType = types[i].raw();
			zend_long isConstantArray = trinaryOp(arrayType, PT_OP_IS_CONSTANT_ARRAY);
			if (UNEXPECTED(isConstantArray < 0)) return false;
			bool isEmpty = false;
			if (isConstantArray == PT_TRI_YES) {
				zend_long nonEmpty = trinaryOp(arrayType, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
				if (UNEXPECTED(nonEmpty < 0)) return false;
				isEmpty = nonEmpty == PT_TRI_NO;
			}
			if (!isEmpty) {
				kept.push_back(i);
				continue;
			}
			if (Z_OBJ_P(arrayType) == Z_OBJ_P(types[(uint32_t) emptyArray].raw())) continue;
			dropped.push_back(i);
		}
		arrays = std::move(kept);
		return true;
	}

	/* the index of the first empty array of the members next to an
	 * oversized array, -1 for none */
	static bool findEmptyArrayNextToOversizedArray(TypeList &types, Indices &arrays, int &out)
	{
		out = -1;
		if (arrays.size() < 2) return true;

		int emptyArray = -1;
		bool hasOversizedArray = false;
		for (uint32_t i : arrays) {
			zval *arrayType = types[i].raw();
			zend_long isOversized = trinaryCall(arrayType, PT_LC("isoversizedarray"));
			if (UNEXPECTED(isOversized < 0)) return false;
			if (isOversized == PT_TRI_YES) {
				hasOversizedArray = true;
				continue;
			}
			if (emptyArray >= 0) continue;
			zend_long isConstantArray = trinaryOp(arrayType, PT_OP_IS_CONSTANT_ARRAY);
			if (UNEXPECTED(isConstantArray < 0)) return false;
			if (isConstantArray != PT_TRI_YES) continue;
			zend_long nonEmpty = trinaryOp(arrayType, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
			if (UNEXPECTED(nonEmpty < 0)) return false;
			if (nonEmpty == PT_TRI_NO) emptyArray = (int) i;
		}

		out = hasOversizedArray ? emptyArray : -1;
		return true;
	}

	/* the twin's `static $list, $listKey, $nonEmpty, $nonEmptyKey` */
	static RequestStatic listAccessory;
	static RequestStatic listAccessoryKey;
	static RequestStatic nonEmptyAccessory;
	static RequestStatic nonEmptyAccessoryKey;

	static bool accessoryStatics(zval *&list, zval *&listKey, zval *&nonEmpty, zval *&nonEmptyKey)
	{
		list = requestStatic(listAccessory);
		if (list == NULL) {
			zval created;
			if (UNEXPECTED(!pt_accessory_array_list_type_new(&created))) return false;
			zv::Val owned = zv::Val::adopt(created);
			zv::Val key = describe(owned.raw(), PT_VERBOSITY_LEVEL_CACHE);
			if (UNEXPECTED(key.isUndef())) return false;
			requestStaticStore(listAccessory, std::move(owned));
			requestStaticStore(listAccessoryKey, std::move(key));
			list = requestStatic(listAccessory);
		}
		listKey = requestStatic(listAccessoryKey);
		nonEmpty = requestStatic(nonEmptyAccessory);
		if (nonEmpty == NULL) {
			zval created;
			if (UNEXPECTED(!pt_non_empty_array_type_new(&created))) return false;
			zv::Val owned = zv::Val::adopt(created);
			zv::Val key = describe(owned.raw(), PT_VERBOSITY_LEVEL_CACHE);
			if (UNEXPECTED(key.isUndef())) return false;
			requestStaticStore(nonEmptyAccessory, std::move(owned));
			requestStaticStore(nonEmptyAccessoryKey, std::move(key));
			nonEmpty = requestStatic(nonEmptyAccessory);
		}
		nonEmptyKey = requestStatic(nonEmptyAccessoryKey);
		return true;
	}

	/* $accessoryTypes[$key][$i] = $type */
	static void addAccessory(zv::Arr &accessoryTypes, zend_string *key, zend_ulong i, zval *type)
	{
		zval *group = zend_symtable_find(accessoryTypes.table(), key);
		if (group == NULL) {
			zval empty;
			array_init(&empty);
			group = zend_symtable_update(accessoryTypes.table(), key, &empty);
		}
		Z_TRY_ADDREF_P(type);
		zend_hash_index_update(Z_ARRVAL_P(group), i, type);
	}

	static bool getCommonAccessoryTypes(TypeList &arrayTypes, TypeList &out)
	{
		out.clear();
		zval *list, *listKey, *nonEmpty, *nonEmptyKey;
		if (UNEXPECTED(!accessoryStatics(list, listKey, nonEmpty, nonEmptyKey))) return false;

		bool allIterableAtLeastOnce = true;
		zv::Arr accessoryTypes = zv::Arr::create(8);
		for (uint32_t i = 0; i < arrayTypes.size(); i++) {
			zval *arrayType = arrayTypes[i].raw();
			zend_long nonEmptyArray = trinaryOp(arrayType, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
			if (UNEXPECTED(nonEmptyArray < 0)) return false;
			if (nonEmptyArray != PT_TRI_YES) allIterableAtLeastOnce = false;

			if (instanceOf(arrayType, pt_ce_intersection_type)) {
				TypeList innerTypes;
				if (UNEXPECTED(!unionMembers(arrayType, innerTypes))) return false;
				/* asked once: the same for every hasOffset() member, and an
				 * intersection computes it from all of its members */
				zv::Val iterableValueType;
				for (zv::Val &inner : innerTypes) {
					zval *innerType = inner.raw();
					int isTemplate = instanceOfMap(innerType, PT_CLASS_TEMPLATE_TYPE);
					if (UNEXPECTED(isTemplate < 0)) return false;
					if (isTemplate) break;
					int isAccessory = instanceOfMap(innerType, PT_CLASS_ACCESSORY_TYPE);
					if (UNEXPECTED(isAccessory < 0)) return false;
					if (!isAccessory && !instanceOf(innerType, pt_ce_callable_type)) continue;
					zv::Val replaced;
					if (instanceOf(innerType, pt_ce_has_offset_type)) {
						if (iterableValueType.isUndef()) {
							iterableValueType = op(arrayType, PT_OP_GET_ITERABLE_VALUE_TYPE);
							if (UNEXPECTED(iterableValueType.isUndef())) return false;
						}
						zv::Val offsetType = call(innerType, PT_LC("getoffsettype"));
						if (UNEXPECTED(offsetType.isUndef())) return false;
						zval created;
						if (UNEXPECTED(!pt_has_offset_value_type_new(&created, offsetType.raw(), iterableValueType.raw()))) return false;
						replaced = zv::Val::adopt(created);
						innerType = replaced.raw();
					}
					if (instanceOf(innerType, pt_ce_has_offset_value_type)) {
						zv::Val offsetType = call(innerType, PT_LC("getoffsettype"));
						if (UNEXPECTED(offsetType.isUndef())) return false;
						zv::Val offsetDescription = describe(offsetType.raw(), PT_VERBOSITY_LEVEL_CACHE);
						if (UNEXPECTED(offsetDescription.isUndef())) return false;
						zend_string *key = zend_strpprintf(0, "hasOffsetValue(%s)", Z_STRVAL_P(offsetDescription.raw()));
						addAccessory(accessoryTypes, key, i, innerType);
						zend_string_release(key);
						continue;
					}

					zv::Val description = describe(innerType, PT_VERBOSITY_LEVEL_CACHE);
					if (UNEXPECTED(description.isUndef())) return false;
					addAccessory(accessoryTypes, Z_STR_P(description.raw()), i, innerType);
				}
			}

			zend_long isConstantArray = trinaryOp(arrayType, PT_OP_IS_CONSTANT_ARRAY);
			if (UNEXPECTED(isConstantArray < 0)) return false;
			if (isConstantArray != PT_TRI_YES) continue;
			zv::Val constantArrays = getConstantArrays(arrayType);
			if (UNEXPECTED(constantArrays.isUndef())) return false;

			for (zv::ArrayEntry entry : zv::ArrRef(constantArrays.raw())) {
				zval *constantArray = entry.value().deref().raw();
				zend_long isList = trinaryOp(constantArray, PT_OP_IS_LIST);
				if (UNEXPECTED(isList < 0)) return false;
				if (isList == PT_TRI_YES) {
					addAccessory(accessoryTypes, Z_STR_P(listKey), i, list);
				}

				zend_long constantNonEmpty = trinaryOp(constantArray, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
				if (UNEXPECTED(constantNonEmpty < 0)) return false;
				if (constantNonEmpty != PT_TRI_YES) continue;

				addAccessory(accessoryTypes, Z_STR_P(nonEmptyKey), i, nonEmpty);
			}
		}

		uint32_t arrayTypeCount = (uint32_t) arrayTypes.size();
		for (zv::ArrayEntry groupEntry : accessoryTypes.arrRef()) {
			HashTable *group = Z_ARRVAL_P(groupEntry.value().raw());
			if (zend_hash_num_elements(group) != arrayTypeCount) {
				zval *first = NULL;
				for (zv::ArrayEntry entry : zv::TableRef(group)) {
					first = entry.value().raw();
					break;
				}
				if (instanceOf(first, pt_ce_oversized_array_type)) {
					out.push_back(copyOf(first));
				}
				continue;
			}

			zval *zeroth = zend_hash_index_find(group, 0);
			if (instanceOf(zeroth, pt_ce_has_offset_value_type)) {
				/* of one offset, so their union is the offset of all their
				 * values, as HasOffsetValueType::tryUnion() merges two of them */
				zv::Val offsetType = call(zeroth, PT_LC("getoffsettype"));
				if (UNEXPECTED(offsetType.isUndef())) return false;
				TypeList valueTypes;
				valueTypes.reserve(arrayTypeCount);
				for (zv::ArrayEntry entry : zv::TableRef(group)) {
					zv::Val valueType = op(entry.value().raw(), PT_OP_GET_OFFSET_VALUE_TYPE, 1, offsetType.raw());
					if (UNEXPECTED(valueType.isUndef())) return false;
					valueTypes.push_back(std::move(valueType));
				}
				zv::Val unioned = combinatorUnion(valueTypes);
				if (UNEXPECTED(unioned.isUndef())) return false;
				zval created;
				if (UNEXPECTED(!pt_has_offset_value_type_new(&created, offsetType.raw(), unioned.raw()))) return false;
				out.push_back(zv::Val::adopt(created));
				continue;
			}

			out.push_back(copyOf(zeroth));
		}

		if (allIterableAtLeastOnce) {
			zval created;
			if (UNEXPECTED(!pt_non_empty_array_type_new(&created))) return false;
			out.push_back(zv::Val::adopt(created));
		}

		return true;
	}

	static zv::Val withAccessoryTypes(zval *array, TypeList &accessoryTypes)
	{
		zend_long nonEmpty = trinaryOp(array, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
		if (UNEXPECTED(nonEmpty < 0)) return zv::Val();

		/* the ones the array is already of add nothing, as list to a list shape */
		TypeList kept;
		kept.reserve(accessoryTypes.size());
		for (zv::Val &accessoryType : accessoryTypes) {
			zval *type = accessoryType.raw();
			if (nonEmpty == PT_TRI_NO && (instanceOf(type, pt_ce_oversized_array_type) || instanceOf(type, pt_ce_non_empty_array_type))) continue;
			kept.push_back(copyOf(type));
		}
		TypeList filtered;
		filtered.reserve(kept.size());
		for (zv::Val &accessoryType : kept) {
			int holds = isSuperTypeYes(accessoryType.raw(), array);
			if (UNEXPECTED(holds < 0)) return zv::Val();
			if (holds) continue;
			filtered.push_back(std::move(accessoryType));
		}
		if (filtered.empty()) return copyOf(array);

		return combinatorIntersect(array, filtered);
	}

	static zv::Val mergeIntoGeneralArray(TypeList &arrayTypes, bool widen)
	{
		if (!widen) {
			zv::Val withKeyTemplate = mergeWithKeyTemplate(arrayTypes);
			if (UNEXPECTED(withKeyTemplate.isUndef())) return zv::Val();
			if (!withKeyTemplate.isNull()) {
				TypeList accessoryTypes;
				if (UNEXPECTED(!getCommonAccessoryTypes(arrayTypes, accessoryTypes))) return zv::Val();
				return combinatorIntersect(withKeyTemplate.raw(), accessoryTypes);
			}
		}

		TypeList keyTypes;
		TypeList valueTypes;
		zv::ScratchTable seenConstantKeys(8);
		for (zv::Val &arrayTypeVal : arrayTypes) {
			zval *arrayType = arrayTypeVal.raw();
			zv::Val constantArrays = getConstantArrays(arrayType);
			if (UNEXPECTED(constantArrays.isUndef())) return zv::Val();
			if (countOf(constantArrays) == 0) {
				zv::Val arrays = getArrays(arrayType);
				if (UNEXPECTED(arrays.isUndef())) return zv::Val();
				for (zv::ArrayEntry entry : zv::ArrRef(arrays.raw())) {
					zval *type = entry.value().deref().raw();
					zv::Val keyType = op(type, PT_OP_GET_ITERABLE_KEY_TYPE);
					if (UNEXPECTED(keyType.isUndef())) return zv::Val();
					keyTypes.push_back(std::move(keyType));
					zv::Val itemType = op(type, PT_OP_GET_ITEM_TYPE);
					if (UNEXPECTED(itemType.isUndef())) return zv::Val();
					valueTypes.push_back(std::move(itemType));
				}
				continue;
			}

			for (zv::ArrayEntry entry : zv::ArrRef(constantArrays.raw())) {
				zval *constantArray = entry.value().deref().raw();
				zv::Val unsealed = call(constantArray, PT_LC("getunsealedtypes"));
				if (UNEXPECTED(unsealed.isUndef())) return zv::Val();
				if (Z_TYPE_P(unsealed.raw()) == IS_ARRAY) {
					zend_long isUnsealed = trinaryOp(constantArray, PT_OP_IS_UNSEALED);
					if (UNEXPECTED(isUnsealed < 0)) return zv::Val();
					if (isUnsealed == PT_TRI_YES) {
						zval *unsealedKey = zend_hash_index_find(Z_ARRVAL_P(unsealed.raw()), 0);
						zval *unsealedValue = zend_hash_index_find(Z_ARRVAL_P(unsealed.raw()), 1);
						if (UNEXPECTED(unsealedKey == NULL || unsealedValue == NULL)) {
							zend_throw_error(NULL, "phpstan_turbo: getUnsealedTypes() must return a pair");
							return zv::Val();
						}
						keyTypes.push_back(copyOf(unsealedKey));
						valueTypes.push_back(copyOf(unsealedValue));
					}
				}
				zv::Val constantValueTypes = getValueTypes(constantArray);
				if (UNEXPECTED(constantValueTypes.isUndef())) return zv::Val();
				zv::Val constantKeyTypes = getKeyTypes(constantArray);
				if (UNEXPECTED(constantKeyTypes.isUndef())) return zv::Val();
				for (zv::ArrayEntry keyEntry : zv::ArrRef(constantKeyTypes.raw())) {
					zval *valueType = zend_hash_index_find(Z_ARRVAL_P(constantValueTypes.raw()), keyEntry.indexKey());
					if (UNEXPECTED(valueType == NULL)) {
						zend_throw_error(NULL, "phpstan_turbo: a shape has no value type at a key");
						return zv::Val();
					}
					valueTypes.push_back(copyOf(valueType));

					zval *keyType = keyEntry.value().deref().raw();
					zv::Val key = keyValue(keyType);
					if (UNEXPECTED(key.isUndef())) return zv::Val();
					if (findKey(seenConstantKeys.table(), key.raw()) != NULL) continue;
					zval seen;
					ZVAL_TRUE(&seen);
					updateKey(seenConstantKeys.table(), key.raw(), &seen);
					keyTypes.push_back(copyOf(keyType));
				}
			}
		}

		zval *templateArrayType = NULL;
		for (zv::Val &arrayType : arrayTypes) {
			if (!instanceOf(arrayType.raw(), pt_ce_template_array_type)) {
				templateArrayType = NULL;
				break;
			}
			if (templateArrayType == NULL) templateArrayType = arrayType.raw();
		}

		/* merging the arrays into one generalizes them already, and bounds what it merges */
		TypeList widenedValueTypes;
		if (UNEXPECTED(!arrays::widen(valueTypes, widenedValueTypes))) return zv::Val();
		zv::Val valueType = combinatorUnion(widenedValueTypes);
		if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		zv::Val keyType = combinatorUnion(keyTypes);
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		if (widen) {
			valueType = combinatorWiden(valueType.raw());
			if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		}
		zval created;
		if (UNEXPECTED(!pt_array_type_new(&created, keyType.raw(), valueType.raw()))) return zv::Val();
		zv::Val arrayType = zv::Val::adopt(created);

		if (templateArrayType != NULL) {
			zv::Val scope = call(templateArrayType, PT_LC("getscope"));
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			zv::Val strategy = call(templateArrayType, PT_LC("getstrategy"));
			if (UNEXPECTED(strategy.isUndef())) return zv::Val();
			zv::Val variance = call(templateArrayType, PT_LC("getvariance"));
			if (UNEXPECTED(variance.isUndef())) return zv::Val();
			zv::Val name = call(templateArrayType, PT_LC("getname"));
			if (UNEXPECTED(name.isUndef())) return zv::Val();
			zv::Val defaultType = call(templateArrayType, PT_LC("getdefault"));
			if (UNEXPECTED(defaultType.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(name.raw()) != IS_STRING)) {
				zend_type_error("phpstan_turbo: getName() must return string");
				return zv::Val();
			}
			zval rewrapped;
			if (UNEXPECTED(!pt_template_array_type_new(&rewrapped, scope.raw(), strategy.raw(), variance.raw(), Z_STR_P(name.raw()), arrayType.raw(), defaultType.isNull() ? NULL : defaultType.raw()))) return zv::Val();
			arrayType = zv::Val::adopt(rewrapped);
		}

		TypeList accessoryTypes;
		if (UNEXPECTED(!getCommonAccessoryTypes(arrayTypes, accessoryTypes))) return zv::Val();
		return combinatorIntersect(arrayType.raw(), accessoryTypes);
	}

	/* the array whose key declares a template the other arrays are all of,
	 * a null Val for none; UNDEF = pending exception */
	static zv::Val mergeWithKeyTemplate(TypeList &arrayTypes)
	{
		TypeList generalArrays;
		bool hasKeyTemplate = false;
		for (zv::Val &arrayTypeVal : arrayTypes) {
			zval *arrayType = arrayTypeVal.raw();
			zv::Val constantArrays = getConstantArrays(arrayType);
			if (UNEXPECTED(constantArrays.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(constantArrays.raw())) {
				zval *constantArray = entry.value().deref().raw();
				/* [] adds no entries, any other shape is merged by its bound */
				zv::Val keyTypes = getKeyTypes(constantArray);
				if (UNEXPECTED(keyTypes.isUndef())) return zv::Val();
				if (countOf(keyTypes) != 0) return zv::Val::null();
				zend_long isUnsealed = trinaryOp(constantArray, PT_OP_IS_UNSEALED);
				if (UNEXPECTED(isUnsealed < 0)) return zv::Val();
				if (isUnsealed == PT_TRI_YES) return zv::Val::null();
			}
			zv::Val again = getConstantArrays(arrayType);
			if (UNEXPECTED(again.isUndef())) return zv::Val();
			if (countOf(again) != 0) continue;

			zv::Val arrays = getArrays(arrayType);
			if (UNEXPECTED(arrays.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(arrays.raw())) {
				zval *array = entry.value().deref().raw();
				if (!instanceOf(array, pt_ce_array_type)) return zv::Val::null();
				if (!hasKeyTemplate) {
					zv::Val keyTemplate = call(array, PT_LC("getkeytemplate"));
					if (UNEXPECTED(keyTemplate.isUndef())) return zv::Val();
					hasKeyTemplate = !keyTemplate.isNull();
				}
				generalArrays.push_back(copyOf(array));
			}
		}

		/* without a key template, uniting the entry types here would only
		 * repeat the union the caller makes - for every nesting level of the values */
		if (!hasKeyTemplate) return zv::Val::null();

		zv::Val entryTypes;
		for (zv::Val &array : generalArrays) {
			zv::Val declared = arrayCall(array.raw(), PT_LC("getdeclaredtypes"), "getDeclaredTypes");
			if (UNEXPECTED(declared.isUndef())) return zv::Val();
			if (entryTypes.isUndef()) {
				entryTypes = std::move(declared);
			} else {
				entryTypes = pt_array_key_template_helper_union_entry_types(entryTypes.raw(), declared.raw());
				if (UNEXPECTED(entryTypes.isUndef())) return zv::Val();
			}
		}

		zval *entryKey = zend_hash_index_find(Z_ARRVAL_P(entryTypes.raw()), 0);
		zval *entryValue = zend_hash_index_find(Z_ARRVAL_P(entryTypes.raw()), 1);
		if (UNEXPECTED(entryKey == NULL || entryValue == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: the entry types must be a pair");
			return zv::Val();
		}
		zv::Val keyTemplate = pt_array_key_template_helper_find_template(entryKey);
		if (UNEXPECTED(keyTemplate.isUndef())) return zv::Val();
		if (keyTemplate.isNull()) return zv::Val::null();

		zval created;
		if (UNEXPECTED(!pt_array_type_new(&created, entryKey, entryValue))) return zv::Val();
		return zv::Val::adopt(created);
	}

	static bool reduceShapes(TypeList &arrayTypes, TypeList &out);

private:
	struct ShapeHashes;
	class ValueHashes;
	class KeyIds;

	static bool getShapeHashes(zval *shape, ValueHashes &valueHashes, KeyIds &keyIds, ShapeHashes &out);
	static bool getSingleValueHash(zval *type, std::string &out, bool &isNull);
};

RequestStatic ArrayUnion::listAccessory = {};
RequestStatic ArrayUnion::listAccessoryKey = {};
RequestStatic ArrayUnion::nonEmptyAccessory = {};
RequestStatic ArrayUnion::nonEmptyAccessoryKey = {};

/* {{{ reduceShapes() and the hashes it finds shapes by */

/* the twin's $visitedPerKey keys: array keys, coerced the way PHP keys an
 * array, numbered in the order they are first seen */
class ArrayUnion::KeyIds
{
	zv::ScratchTable table{8};
	uint32_t next = 0;

public:
	uint32_t idOf(zval *key)
	{
		zval *found = findKey(table.table(), key);
		if (found != NULL) return (uint32_t) Z_LVAL_P(found);
		zval id;
		ZVAL_LONG(&id, (zend_long) next);
		updateKey(table.table(), key, &id);
		return next++;
	}
};

/* the twin's $valueHashes: getSingleValueHash() by spl_object_id(),
 * holding the objects so that their IDs are not reused */
class ArrayUnion::ValueHashes
{
	struct Entry
	{
		zv::Val type;
		bool isNull;
		std::string hash;
	};
	std::unordered_map<uint32_t, Entry> entries;

public:
	/* false = pending exception */
	bool get(zval *type, const std::string *&hash)
	{
		uint32_t id = Z_OBJ_HANDLE_P(type);
		auto found = entries.find(id);
		if (found == entries.end()) {
			Entry entry;
			if (UNEXPECTED(!getSingleValueHash(type, entry.hash, entry.isNull))) return false;
			entry.type = copyOf(type);
			found = entries.emplace(id, std::move(entry)).first;
		}
		hash = found->second.isNull ? NULL : &found->second.hash;
		return true;
	}
};

struct ArrayUnion::ShapeHashes
{
	std::vector<uint32_t> keys;
	std::vector<std::pair<int, zend_long>> hashes;
	std::vector<std::pair<int, zend_long>> queriedHashes;
	int values = OTHER_VALUES;
	zend_long keyCount = 0;
	zend_long requiredCount = 0;
};

bool ArrayUnion::getShapeHashes(zval *shape, ValueHashes &valueHashes, KeyIds &keyIds, ShapeHashes &out)
{
	out.keys.clear();
	out.hashes.clear();
	out.queriedHashes.clear();
	bool isAtomic = true;
	zv::Val valueTypes = getValueTypes(shape);
	if (UNEXPECTED(valueTypes.isUndef())) return false;
	zv::Val keyTypes = getKeyTypes(shape);
	if (UNEXPECTED(keyTypes.isUndef())) return false;
	zend_long all = 0;
	std::vector<std::pair<zend_long, zend_long>> keyHashes;
	keyHashes.reserve(countOf(keyTypes));
	std::string keyString;
	std::string hashed;
	for (zv::ArrayEntry entry : zv::ArrRef(keyTypes.raw())) {
		zv::Val key = keyValue(entry.value().deref().raw());
		if (UNEXPECTED(key.isUndef())) return false;
		out.keys.push_back(keyIds.idOf(key.raw()));
		zval *valueType = zend_hash_index_find(Z_ARRVAL_P(valueTypes.raw()), entry.indexKey());
		if (UNEXPECTED(valueType == NULL || Z_TYPE_P(valueType) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: a shape has no value type at a key");
			return false;
		}
		const std::string *valueHash;
		if (UNEXPECTED(!valueHashes.get(valueType, valueHash))) return false;
		/* an int key and a string key of the same digits are different keys */
		keyString.clear();
		if (Z_TYPE_P(key.raw()) == IS_LONG) {
			keyString.append("i", 2);
			keyString.append(std::to_string(Z_LVAL_P(key.raw())));
		} else {
			keyString.append("s", 2);
			keyString.append(Z_STRVAL_P(key.raw()), Z_STRLEN_P(key.raw()));
		}
		hashed.assign(keyString);
		hashed.push_back('\0');
		if (valueHash == NULL) {
			isAtomic = false;
			hashed.append(std::to_string(Z_OBJ_HANDLE_P(valueType)));
		} else {
			hashed.append(*valueHash);
		}
		zend_long keyHash = (zend_long) crc32Of(hashed);
		keyHashes.emplace_back(keyHash, (zend_long) crc32Of(keyString));
		/* summed, not xored: CRC32 is linear in xor, and the xor of the CRCs of
		 * the keys of one value would not depend on the value */
		all += keyHash;
	}

	/* a shape is found by its hashes: by all of its keys and values, by
	 * all but one of them for the shapes with that key more, and by all
	 * but the value at one key for the shapes of the same keys with
	 * another value there */
	out.hashes.emplace_back(HASH_SHAPE, all);
	out.queriedHashes.emplace_back(HASH_SHAPE, all);
	out.queriedHashes.emplace_back(HASH_WITH_KEY_MORE, all);
	for (const auto &keyHash : keyHashes) {
		zend_long withoutKey = all - keyHash.first;
		std::pair<int, zend_long> withoutValue(HASH_OTHER_VALUE, withoutKey + keyHash.second);
		out.hashes.emplace_back(HASH_WITH_KEY_MORE, withoutKey);
		out.hashes.push_back(withoutValue);
		out.queriedHashes.emplace_back(HASH_SHAPE, withoutKey);
		out.queriedHashes.push_back(withoutValue);
	}

	zv::Val optionalKeys = getOptionalKeys(shape);
	if (UNEXPECTED(optionalKeys.isUndef())) return false;
	out.keyCount = (zend_long) out.keys.size();
	out.requiredCount = out.keyCount - (zend_long) countOf(optionalKeys);
	if (!isAtomic) {
		out.values = OTHER_VALUES;
	} else {
		out.values = countOf(optionalKeys) == 0 ? SINGLE_VALUE_SHAPE : SINGLE_VALUES;
	}
	return true;
}

bool ArrayUnion::getSingleValueHash(zval *type, std::string &out, bool &isNull)
{
	out.clear();
	isNull = true;
	zend_long isConstantScalar = trinaryOp(type, PT_OP_IS_CONSTANT_SCALAR_VALUE);
	if (UNEXPECTED(isConstantScalar < 0)) return false;
	if (isConstantScalar == PT_TRI_YES) {
		zv::Val values = arrayOp(type, PT_OP_GET_CONSTANT_SCALAR_VALUES, "getConstantScalarValues");
		if (UNEXPECTED(values.isUndef())) return false;
		if (countOf(values) != 1) return true;
		zval *value = NULL;
		for (zv::ArrayEntry entry : zv::ArrRef(values.raw())) {
			value = entry.value().deref().raw();
			break;
		}

		/* -0.0 === 0.0 */
		zval zero;
		if (Z_TYPE_P(value) == IS_DOUBLE && Z_DVAL_P(value) == 0.0) {
			ZVAL_DOUBLE(&zero, 0.0);
			value = &zero;
		}
		if (UNEXPECTED(!appendSerialized(out, value))) return false;
		isNull = false;
		return true;
	}

	/* a type that contains itself has no value or infinitely many */
	int isRecursive = instanceOfMap(type, PT_CLASS_RECURSIVE_TYPE);
	if (isRecursive == 0) isRecursive = instanceOfMap(type, PT_CLASS_RECURSIVE_TYPE_REFERENCE);
	if (UNEXPECTED(isRecursive < 0)) return false;
	if (isRecursive) return true;

	zv::Val shapes = getConstantArrays(type);
	if (UNEXPECTED(shapes.isUndef())) return false;
	if (countOf(shapes) != 1) return true;
	zend_long isConstantArray = trinaryOp(type, PT_OP_IS_CONSTANT_ARRAY);
	if (UNEXPECTED(isConstantArray < 0)) return false;
	if (isConstantArray != PT_TRI_YES) return true;
	zval *shape = zend_hash_index_find(Z_ARRVAL_P(shapes.raw()), 0);
	if (UNEXPECTED(shape == NULL)) {
		zend_throw_error(NULL, "phpstan_turbo: getConstantArrays() must return a list");
		return false;
	}
	zv::Val optionalKeys = getOptionalKeys(shape);
	if (UNEXPECTED(optionalKeys.isUndef())) return false;
	if (countOf(optionalKeys) != 0) return true;
	zend_long isUnsealed = trinaryOp(shape, PT_OP_IS_UNSEALED);
	if (UNEXPECTED(isUnsealed < 0)) return false;
	if (isUnsealed == PT_TRI_YES) return true;

	std::string hash;
	zv::Val valueTypes = getValueTypes(shape);
	if (UNEXPECTED(valueTypes.isUndef())) return false;
	zv::Val keyTypes = getKeyTypes(shape);
	if (UNEXPECTED(keyTypes.isUndef())) return false;
	std::string valueHash;
	for (zv::ArrayEntry entry : zv::ArrRef(keyTypes.raw())) {
		zval *valueType = zend_hash_index_find(Z_ARRVAL_P(valueTypes.raw()), entry.indexKey());
		if (UNEXPECTED(valueType == NULL || Z_TYPE_P(valueType) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: a shape has no value type at a key");
			return false;
		}
		bool valueIsNull;
		if (UNEXPECTED(!getSingleValueHash(valueType, valueHash, valueIsNull))) return false;
		if (valueIsNull) return true;
		zv::Val key = keyValue(entry.value().deref().raw());
		if (UNEXPECTED(key.isUndef())) return false;
		if (UNEXPECTED(!appendSerialized(hash, key.raw()))) return false;
		hash.append(valueHash);
	}

	out.assign("a");
	out.append(std::to_string(crc32Of(hash)));
	isNull = false;
	return true;
}

bool ArrayUnion::reduceShapes(TypeList &arrayTypes, TypeList &out)
{
	out.clear();
	TypeList newArrays;
	TypeList shapes;
	for (zv::Val &arrayTypeVal : arrayTypes) {
		zval *arrayType = arrayTypeVal.raw();
		zend_long isConstantArray = trinaryOp(arrayType, PT_OP_IS_CONSTANT_ARRAY);
		if (UNEXPECTED(isConstantArray < 0)) return false;
		if (isConstantArray != PT_TRI_YES) {
			newArrays.push_back(copyOf(arrayType));
			continue;
		}
		zv::Val constantArrays = getConstantArrays(arrayType);
		if (UNEXPECTED(constantArrays.isUndef())) return false;
		for (zv::ArrayEntry entry : zv::ArrRef(constantArrays.raw())) {
			shapes.push_back(copyOf(entry.value().deref().raw()));
		}
	}

	/* beside the empty array, shapes merge into a shape holding it too */
	bool hasEmptyArray = false;
	for (zv::Val &shape : shapes) {
		zv::Val keyTypes = getKeyTypes(shape.raw());
		if (UNEXPECTED(keyTypes.isUndef())) return false;
		if (countOf(keyTypes) != 0) continue;
		zend_long isUnsealed = trinaryOp(shape.raw(), PT_OP_IS_UNSEALED);
		if (UNEXPECTED(isUnsealed < 0)) return false;
		if (isUnsealed == PT_TRI_YES) continue;
		hasEmptyArray = true;
		break;
	}

	/* the position of each shape in the result, a merged one taking the
	 * earlier position of the two; a shape unset is UNDEF */
	std::vector<zend_long> positions;
	positions.reserve(shapes.size());
	for (size_t i = 0; i < shapes.size(); i++) {
		positions.push_back((zend_long) i);
	}

	/* the visited shapes (and, for each, what the twin indexes it by: its
	 * keys, key count, required key count, values and hashes); a merged
	 * shape leaves the indexes */
	std::vector<ShapeHashes> visitedHashes;
	std::vector<char> visited;
	std::vector<uint32_t> visitedOrder;
	std::vector<std::vector<uint32_t>> visitedPerKey;
	std::map<std::pair<int, zend_long>, std::vector<uint32_t>> visitedPerHash;
	ValueHashes valueHashes;
	KeyIds keyIds;
	std::vector<uint32_t> candidates;
	std::unordered_map<uint32_t, zend_long> sharedKeyCounts;
	for (uint32_t x = 0; x < positions.size(); x++) {
		if (shapes[x].isUndef()) continue;
		zval *shape = shapes[x].raw();
		ShapeHashes hashes;
		if (UNEXPECTED(!getShapeHashes(shape, valueHashes, keyIds, hashes))) return false;
		zend_long keyCount = hashes.keyCount;
		zend_long requiredCount = hashes.requiredCount;

		/* The shapes differing at one key or in their optional keys only,
		 * whose hashes with that key left out, or with none, are the same. */
		candidates.clear();
		for (const auto &queried : hashes.queriedHashes) {
			auto found = visitedPerHash.find(queried);
			if (found == visitedPerHash.end()) continue;
			for (uint32_t y : found->second) {
				if (visited[y]) candidates.push_back(y);
			}
		}
		/* The shapes with all of the keys of this one or only keys it has,
		 * which may hold it or be held by it (see the twin). */
		sharedKeyCounts.clear();
		for (uint32_t key : hashes.keys) {
			if (key >= visitedPerKey.size()) continue;
			for (uint32_t y : visitedPerKey[key]) {
				if (!visited[y]) continue;
				const ShapeHashes &other = visitedHashes[y];
				zend_long count = other.keyCount;
				if (count < keyCount && requiredCount > count + 1) continue;
				if (count > keyCount && other.requiredCount > keyCount + 1) continue;
				if (
					(other.values == SINGLE_VALUE_SHAPE && hashes.values == SINGLE_VALUE_SHAPE)
					|| (other.values != OTHER_VALUES && hashes.values != OTHER_VALUES && count == keyCount)
				) {
					continue;
				}
				sharedKeyCounts[y]++;
			}
		}
		for (const auto &shared : sharedKeyCounts) {
			if (shared.second != keyCount && shared.second != visitedHashes[shared.first].keyCount) continue;
			candidates.push_back(shared.first);
		}
		for (uint32_t y : visitedOrder) {
			if (!visited[y]) continue;
			if (keyCount != 0 && visitedHashes[y].keyCount != 0) continue;
			candidates.push_back(y);
		}
		std::sort(candidates.begin(), candidates.end());
		candidates.erase(std::unique(candidates.begin(), candidates.end()), candidates.end());

		bool mergedAway = false;
		for (uint32_t y : candidates) {
			zval *other = shapes[y].raw();
			zv::Val merged = call(shape, PT_LC("tryunion"), 1, other);
			if (UNEXPECTED(merged.isUndef())) return false;
			if (merged.isNull() && hasEmptyArray) {
				static pt_method_site tryUnionBesideEmptyArraySite;
				zv::Args args{shape, other};
				merged = pt_call_static_cached(tryUnionBesideEmptyArraySite, PT_CLASS_ARRAY_ALGEBRA, PT_LC("tryunionconstantarraybesideemptyarray"), 2, args);
				if (UNEXPECTED(merged.isUndef())) return false;
			}
			if (merged.isNull()) continue;

			zv::Val mergedShapes = getConstantArrays(merged.raw());
			if (UNEXPECTED(mergedShapes.isUndef())) return false;
			visited[y] = 0;
			zend_long position = positions[y];
			shapes[x].release();
			shapes[y].release();
			for (zv::ArrayEntry entry : zv::ArrRef(mergedShapes.raw())) {
				shapes.push_back(copyOf(entry.value().deref().raw()));
				positions.push_back(position);
			}
			mergedAway = true;
			break;
		}
		if (mergedAway) continue;

		if (visitedHashes.size() <= x) {
			visitedHashes.resize(x + 1);
			visited.resize(x + 1, 0);
		}
		visited[x] = 1;
		visitedOrder.push_back(x);
		for (uint32_t key : hashes.keys) {
			if (key >= visitedPerKey.size()) visitedPerKey.resize(key + 1);
			std::vector<uint32_t> &ys = visitedPerKey[key];
			if (!ys.empty() && ys.back() == x) continue;
			ys.push_back(x);
		}
		for (const auto &hash : hashes.hashes) {
			std::vector<uint32_t> &xs = visitedPerHash[hash];
			if (!xs.empty() && xs.back() == x) continue;
			xs.push_back(x);
		}
		visitedHashes[x] = std::move(hashes);
	}

	/* the shapes with unsealed extras, which tryUnion() leaves alone, merge
	 * in pairs of which one at least is unsealed */
	std::vector<uint32_t> indices;
	std::vector<char> withExtras(shapes.size(), 0);
	bool hasUnsealed = false;
	auto hasExtras = [](zval *shape, bool &out) -> bool {
		out = false;
		zv::Val unsealed = call(shape, PT_LC("getunsealedtypes"));
		if (UNEXPECTED(unsealed.isUndef())) return false;
		if (unsealed.isNull()) return true;
		zend_long isUnsealed = trinaryOp(shape, PT_OP_IS_UNSEALED);
		if (UNEXPECTED(isUnsealed < 0)) return false;
		out = isUnsealed == PT_TRI_YES;
		return true;
	};
	for (uint32_t i = 0; i < shapes.size(); i++) {
		if (shapes[i].isUndef()) continue;
		zv::Val unsealed = call(shapes[i].raw(), PT_LC("getunsealedtypes"));
		if (UNEXPECTED(unsealed.isUndef())) return false;
		if (unsealed.isNull()) continue;
		zend_long isUnsealed = trinaryOp(shapes[i].raw(), PT_OP_IS_UNSEALED);
		if (UNEXPECTED(isUnsealed < 0)) return false;
		withExtras[i] = isUnsealed == PT_TRI_YES;
		hasUnsealed = hasUnsealed || withExtras[i];
		indices.push_back(i);
	}
	if (!hasUnsealed) indices.clear();
	size_t indicesCount = indices.size();
	for (size_t ii = 0; ii + 1 < indicesCount; ii++) {
		uint32_t i = indices[ii];
		if (shapes[i].isUndef()) continue;
		for (size_t jj = ii + 1; jj < indicesCount; jj++) {
			uint32_t j = indices[jj];
			if (shapes[j].isUndef() || (!withExtras[i] && !withExtras[j])) continue;
			zv::Val jHoldsI = call(shapes[j].raw(), PT_LC("iskeyssupersetof"), 1, shapes[i].raw());
			if (UNEXPECTED(jHoldsI.isUndef())) return false;
			if (zend_is_true(jHoldsI.raw())) {
				zv::Val mergedJ = call(shapes[j].raw(), PT_LC("mergewith"), 1, shapes[i].raw());
				if (UNEXPECTED(mergedJ.isUndef())) return false;
				shapes[j] = std::move(mergedJ);
				bool extras;
				if (UNEXPECTED(!hasExtras(shapes[j].raw(), extras))) return false;
				withExtras[j] = extras;
				positions[j] = positions[i];
				shapes[i].release();
				break;
			}
			zv::Val iHoldsJ = call(shapes[i].raw(), PT_LC("iskeyssupersetof"), 1, shapes[j].raw());
			if (UNEXPECTED(iHoldsJ.isUndef())) return false;
			if (!zend_is_true(iHoldsJ.raw())) continue;

			zv::Val mergedI = call(shapes[i].raw(), PT_LC("mergewith"), 1, shapes[j].raw());
			if (UNEXPECTED(mergedI.isUndef())) return false;
			shapes[i] = std::move(mergedI);
			bool extras;
			if (UNEXPECTED(!hasExtras(shapes[i].raw(), extras))) return false;
			withExtras[i] = extras;
			shapes[j].release();
		}
	}

	std::map<zend_long, zv::Val> result;
	for (uint32_t idx = 0; idx < shapes.size(); idx++) {
		if (shapes[idx].isUndef()) continue;
		zval *shape = shapes[idx].raw();
		/* a merge with no known keys left but with unsealed extras is the
		 * plain array, as ConstantArrayTypeBuilder::getArray() makes it */
		zv::Val keyTypes = getKeyTypes(shape);
		if (UNEXPECTED(keyTypes.isUndef())) return false;
		if (countOf(keyTypes) == 0) {
			zend_long isUnsealed = trinaryOp(shape, PT_OP_IS_UNSEALED);
			if (UNEXPECTED(isUnsealed < 0)) return false;
			if (isUnsealed == PT_TRI_YES) {
				zv::Val unsealed = call(shape, PT_LC("getunsealedtypes"));
				if (UNEXPECTED(unsealed.isUndef())) return false;
				if (Z_TYPE_P(unsealed.raw()) == IS_ARRAY) {
					zval *unsealedKey = zend_hash_index_find(Z_ARRVAL_P(unsealed.raw()), 0);
					zval *unsealedValue = zend_hash_index_find(Z_ARRVAL_P(unsealed.raw()), 1);
					if (UNEXPECTED(unsealedKey == NULL || unsealedValue == NULL)) {
						zend_throw_error(NULL, "phpstan_turbo: getUnsealedTypes() must return a pair");
						return false;
					}
					zval created;
					if (UNEXPECTED(!pt_array_type_new(&created, unsealedKey, unsealedValue))) return false;
					result[positions[idx]] = zv::Val::adopt(created);
					continue;
				}
			}
		}
		result[positions[idx]] = copyOf(shape);
	}

	out.reserve(newArrays.size() + result.size());
	for (zv::Val &array : newArrays) {
		out.push_back(std::move(array));
	}
	for (auto &entry : result) {
		out.push_back(std::move(entry.second));
	}
	return true;
}

/* }}} */

/* {{{ the entry points (ArrayUnion.h) */

bool getArrayMembers(TypeList &types, Indices &out)
{
	return ArrayUnion::getArrayMembers(types, out);
}

bool getMergeableArrays(TypeList &types, Indices &arrays, Indices &dropped)
{
	return ArrayUnion::getMergeableArrays(types, arrays, dropped);
}

TypeList replaceArrayMembers(TypeList &types, const std::vector<bool> &replaced, TypeList &arrays)
{
	return ArrayUnion::replaceArrayMembers(types, replaced, arrays);
}

bool getCommonAccessoryTypes(TypeList &arrayTypes, TypeList &out)
{
	return ArrayUnion::getCommonAccessoryTypes(arrayTypes, out);
}

zv::Val withAccessoryTypes(zval *array, TypeList &accessoryTypes)
{
	return ArrayUnion::withAccessoryTypes(array, accessoryTypes);
}

zv::Val mergeIntoGeneralArray(TypeList &arrayTypes, bool widen)
{
	return ArrayUnion::mergeIntoGeneralArray(arrayTypes, widen);
}

bool reduceShapes(TypeList &arrayTypes, TypeList &out)
{
	return ArrayUnion::reduceShapes(arrayTypes, out);
}

/* }}} */

} // namespace phpstanturbo::arrays

using phpstanturbo::arrays::ArrayUnion;
using phpstanturbo::arrays::Indices;
using phpstanturbo::arrays::TypeList;

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

/* the members by their index, as the twin's array<int, Type> */
static zv::Val indexedArray(TypeList &types, const Indices &indices)
{
	if (indices.empty()) return zv::Val(zv::Arr::empty());
	zv::Arr array = zv::Arr::create((uint32_t) indices.size());
	for (uint32_t i : indices) {
		zval *type = types[i].raw();
		Z_ADDREF_P(type);
		zend_hash_index_update(array.table(), i, type);
	}
	return zv::Val(std::move(array));
}

PT_MINIT_REGISTRATION(pt_register_array_union)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\ArrayUnion");
	ptdecl::ArrayUnion::declareClass(cls);
	ptdecl::ArrayUnion::declareProperties(cls);
	cls.privateClassConstantLong("OTHER_VALUES", ArrayUnion::OTHER_VALUES);
	cls.privateClassConstantLong("SINGLE_VALUES", ArrayUnion::SINGLE_VALUES);
	cls.privateClassConstantLong("SINGLE_VALUE_SHAPE", ArrayUnion::SINGLE_VALUE_SHAPE);
	cls.privateClassConstantLong("HASH_SHAPE", ArrayUnion::HASH_SHAPE);
	cls.privateClassConstantLong("HASH_WITH_KEY_MORE", ArrayUnion::HASH_WITH_KEY_MORE);
	cls.privateClassConstantLong("HASH_OTHER_VALUE", ArrayUnion::HASH_OTHER_VALUE);

	cls.method(sigs::getArrayMembers, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *typesArg;
		if (!zp::parse<zp::Arr>(execute_data, typesArg)) RETURN_THROWS();
		TypeList types;
		Indices arrays;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(typesArg, types) || !ArrayUnion::getArrayMembers(types, arrays))) RETURN_THROWS();
		indexedArray(types, arrays).intoReturnValue(return_value);
	});

	cls.method(sigs::replaceArrayMembers, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *arrayMembers, *arrays;
		if (!zp::parse<zp::Arr, zp::Arr, zp::Arr>(execute_data, types, arrayMembers, arrays)) RETURN_THROWS();
		/* foreach ($types as $i => $type) if (!isset($arrayMembers[$i])) $result[] = $type;
		 * return array_merge($result, $arrays); */
		zv::Arr result = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(types)) + zend_hash_num_elements(Z_ARRVAL_P(arrays)));
		for (zv::ArrayEntry entry : zv::ArrRef(types)) {
			zend_string *key = entry.stringKeyOrNull();
			zval *member = key != NULL ? zend_symtable_find(Z_ARRVAL_P(arrayMembers), key) : zend_hash_index_find(Z_ARRVAL_P(arrayMembers), entry.indexKey());
			if (member != NULL) {
				ZVAL_DEREF(member);
				if (Z_TYPE_P(member) != IS_NULL) continue;
			}
			result.push(entry.value().deref());
		}
		for (zv::ArrayEntry entry : zv::ArrRef(arrays)) {
			zend_string *key = entry.stringKeyOrNull();
			if (key != NULL) {
				result.set(key, zv::Val::copyOf(entry.value().deref()));
				continue;
			}
			result.push(entry.value().deref());
		}
		zv::Val(std::move(result)).intoReturnValue(return_value);
	});

	cls.method(sigs::getMergeableArrays, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *typesArg;
		if (!zp::parse<zp::Arr>(execute_data, typesArg)) RETURN_THROWS();
		TypeList types;
		Indices arrays, dropped;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(typesArg, types) || !ArrayUnion::getMergeableArrays(types, arrays, dropped))) RETURN_THROWS();
		zv::Arr droppedArray = dropped.empty() ? zv::Arr::empty() : zv::Arr::create((uint32_t) dropped.size());
		for (uint32_t i : dropped) {
			zval yes;
			ZVAL_TRUE(&yes);
			zend_hash_index_update(droppedArray.table(), i, &yes);
		}
		zv::Arr pair = zv::Arr::create(2);
		pair.push(indexedArray(types, arrays));
		pair.push(zv::Val(std::move(droppedArray)));
		zv::Val(std::move(pair)).intoReturnValue(return_value);
	});

	cls.method(sigs::getCommonAccessoryTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *arrayTypesArg;
		if (!zp::parse<zp::Arr>(execute_data, arrayTypesArg)) RETURN_THROWS();
		TypeList arrayTypes, accessoryTypes;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(arrayTypesArg, arrayTypes) || !ArrayUnion::getCommonAccessoryTypes(arrayTypes, accessoryTypes))) RETURN_THROWS();
		phpstanturbo::arrays::listToArray(accessoryTypes).intoReturnValue(return_value);
	});

	cls.method(sigs::withAccessoryTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *array, *accessoryTypesArg;
		if (!zp::parse<zp::TypeObj, zp::Arr>(execute_data, array, accessoryTypesArg)) RETURN_THROWS();
		TypeList accessoryTypes;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(accessoryTypesArg, accessoryTypes))) RETURN_THROWS();
		zv::Val result = ArrayUnion::withAccessoryTypes(array, accessoryTypes);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::mergeIntoGeneralArray, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *arrayTypesArg;
		bool widen = false;
		if (!zp::parse<zp::Arr, zp::Opt<zp::Bool>>(execute_data, arrayTypesArg, widen)) RETURN_THROWS();
		TypeList arrayTypes;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(arrayTypesArg, arrayTypes))) RETURN_THROWS();
		zv::Val result = ArrayUnion::mergeIntoGeneralArray(arrayTypes, widen);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::reduceShapes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *arrayTypesArg;
		if (!zp::parse<zp::Arr>(execute_data, arrayTypesArg)) RETURN_THROWS();
		TypeList arrayTypes, reduced;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(arrayTypesArg, arrayTypes) || !ArrayUnion::reduceShapes(arrayTypes, reduced))) RETURN_THROWS();
		phpstanturbo::arrays::listToArray(reduced).intoReturnValue(return_value);
	});

	cls.shadow(&pt_ce_array_union);
}

/* }}} */
