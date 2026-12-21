/*
 * PHPStanTurbo\ShapeUnionAlgebra — native implementation of
 * PHPStan\Type\ShapeUnionAlgebra.
 *
 * Declared as PHPStan\Type\ShapeUnionAlgebra itself at activation: final,
 * static methods only. ConstantArrayType's tryUnion() (TypeTraits.cpp) and
 * ArrayUnion.cpp call the bodies below directly (UnionRules.h); the reads of
 * the shapes go through ConstantArrayType.cpp's pt_carr_* entries, which
 * take the native bodies for a shape of the native class.
 */

#include "UnionRules.h"
#include "TypeTraits.h"
#include "generated/ShapeUnionAlgebra.h"

#include <utility>
#include <vector>

namespace sigs = ptdecl::ShapeUnionAlgebra::sig;

zend_class_entry *pt_ce_shape_union_algebra = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\ShapeUnionAlgebra. Every int-returning helper
 * answers 1 / 0, or -1 with an exception pending; a zv::Val is UNDEF with
 * an exception pending (check isUndef() before isNull(), which is true for
 * UNDEF too). */
class ShapeUnionAlgebra
{
public:
	/* The most optional keys whose sets tryUnionBesideEmptyArray() counts in an integer. */
	static constexpr zend_long KEY_SETS_COUNTED_LIMIT = 62;

	static zv::Val tryUnion(zval *array, zval *otherType)
	{
		/* a bare ConstantArrayType is the only type whose getConstantArrays() is
		 * itself; a template one is turned down below either way */
		if (!instanceOf(otherType, pt_ce_constant_array_type)) return zv::Val::null();
		int arrayTemplate = isTemplate(array);
		if (UNEXPECTED(arrayTemplate < 0)) return zv::Val();
		int otherTemplate = arrayTemplate ? 0 : isTemplate(otherType);
		if (UNEXPECTED(otherTemplate < 0)) return zv::Val();
		if (arrayTemplate || otherTemplate) return zv::Val::null();
		int itself = isOwnConstantArray(otherType);
		if (UNEXPECTED(itself < 0)) return zv::Val();
		if (!itself) return zv::Val::null();
		zend_long unsealed = pt_carr_is_unsealed(array);
		if (UNEXPECTED(unsealed < 0)) return zv::Val();
		if (unsealed == PT_TRI_YES) return zv::Val::null();
		unsealed = pt_carr_is_unsealed(otherType);
		if (UNEXPECTED(unsealed < 0)) return zv::Val();
		if (unsealed == PT_TRI_YES) return zv::Val::null();

		/* literal arrays with their keys in different orders merge as shapes whose keys come in any order */
		bool known;
		if (UNEXPECTED(!pt_carr_is_key_order_known(array, known))) return zv::Val();
		if (known && UNEXPECTED(!pt_carr_is_key_order_known(otherType, known))) return zv::Val();
		if (known) {
			bool shares;
			if (UNEXPECTED(!pt_carr_shares_key_order_with(array, otherType, shares))) return zv::Val();
			if (!shares) {
				zv::Val unorderedArray = pt_carr_forget_key_order(array);
				if (UNEXPECTED(unorderedArray.isUndef())) return zv::Val();
				zv::Val unorderedOther = pt_carr_forget_key_order(otherType);
				if (UNEXPECTED(unorderedOther.isUndef())) return zv::Val();
				bool arrayKnown = true;
				if (UNEXPECTED(!pt_carr_is_key_order_known(unorderedArray.raw(), arrayKnown))) return zv::Val();
				bool otherKnown = true;
				if (UNEXPECTED(!pt_carr_is_key_order_known(unorderedOther.raw(), otherKnown))) return zv::Val();
				if (!arrayKnown || !otherKnown) {
					return tryUnion(unorderedArray.raw(), unorderedOther.raw());
				}
			}
		}

		/* $bigger has every key of $smaller, or they cannot merge */
		zv::Val arrayKeyTypes = pt_carr_key_types(array);
		if (UNEXPECTED(arrayKeyTypes.isUndef())) return zv::Val();
		zv::Val otherKeyTypes = pt_carr_key_types(otherType);
		if (UNEXPECTED(otherKeyTypes.isUndef())) return zv::Val();
		bool arrayIsBigger = countOf(arrayKeyTypes.raw()) >= countOf(otherKeyTypes.raw());
		zval *bigger = arrayIsBigger ? array : otherType;
		zval *smaller = arrayIsBigger ? otherType : array;
		zval *biggerKeyTypes = arrayIsBigger ? arrayKeyTypes.raw() : otherKeyTypes.raw();
		zv::Val smallerKeys = pt_carr_key_index_map(smaller);
		if (UNEXPECTED(smallerKeys.isUndef())) return zv::Val();
		uint32_t smallerKeyCount = countOf(smallerKeys.raw());

		zv::Val smallerValueTypes = pt_carr_value_types(smaller);
		if (UNEXPECTED(smallerValueTypes.isUndef())) return zv::Val();
		zv::Val biggerValueTypes = pt_carr_value_types(bigger);
		if (UNEXPECTED(biggerValueTypes.isUndef())) return zv::Val();
		uint32_t matchedKeys = 0;
		uint32_t differingKeys = 0;
		/* a key of $bigger only it requires keeps it from holding $smaller */
		bool biggerRequiresOtherKey = false;
		/* two different single values at a key keep either from holding the other */
		bool hasDifferentValues = false;
		/* the keys both have, but with other values or one optional: the index in $bigger and that in $smaller */
		KeyPairs differingMatchedKeys;
		for (zv::ArrayEntry entry : zv::ArrRef(biggerKeyTypes)) {
			zend_long i = (zend_long) entry.indexKey();
			zv::Val keyValue = pt_carr_key_value(entry.value().deref().raw());
			if (UNEXPECTED(keyValue.isUndef())) return zv::Val();
			zval *jZv = findKey(smallerKeys.raw(), keyValue.raw());
			if (jZv == NULL) {
				differingKeys++;
				if (!biggerRequiresOtherKey) {
					bool optional;
					if (UNEXPECTED(!pt_carr_is_optional_key(bigger, i, optional))) return zv::Val();
					biggerRequiresOtherKey = !optional;
				}
				continue;
			}
			zend_long j = Z_LVAL_P(jZv);
			matchedKeys++;
			bool biggerOptional, smallerOptional;
			if (UNEXPECTED(!pt_carr_is_optional_key(bigger, i, biggerOptional))) return zv::Val();
			if (UNEXPECTED(!pt_carr_is_optional_key(smaller, j, smallerOptional))) return zv::Val();
			zval *biggerValue = valueAt(biggerValueTypes.raw(), i);
			if (UNEXPECTED(biggerValue == NULL)) return zv::Val();
			zval *smallerValue = valueAt(smallerValueTypes.raw(), j);
			if (UNEXPECTED(smallerValue == NULL)) return zv::Val();
			if (biggerOptional == smallerOptional) {
				int same = equals(biggerValue, smallerValue);
				if (UNEXPECTED(same < 0)) return zv::Val();
				if (same) continue;
			}
			differingKeys++;
			differingMatchedKeys.emplace_back(i, j);
			/* a union is not a single value, and asking would visit its members */
			if (hasDifferentValues || instanceOf(biggerValue, pt_ce_union_type) || instanceOf(smallerValue, pt_ce_union_type)) continue;
			zv::Val biggerValueKey = pt_single_value_union_rule_get_value_key(biggerValue);
			if (UNEXPECTED(biggerValueKey.isUndef())) return zv::Val();
			if (Z_TYPE_P(biggerValueKey.raw()) != IS_STRING) continue;
			zv::Val smallerValueKey = pt_single_value_union_rule_get_value_key(smallerValue);
			if (UNEXPECTED(smallerValueKey.isUndef())) return zv::Val();
			hasDifferentValues = Z_TYPE_P(smallerValueKey.raw()) == IS_STRING
				&& !zend_string_equals(Z_STR_P(biggerValueKey.raw()), Z_STR_P(smallerValueKey.raw()));
		}
		if (matchedKeys != smallerKeyCount) return zv::Val::null();

		if (differingKeys == 0) {
			bool shares;
			if (UNEXPECTED(!pt_carr_shares_key_order_with(bigger, smaller, shares))) return zv::Val();
			if (shares) return zv::Val::copyOf(zv::Ref(bigger));
			/* the same keys and values in another order, or in an order one does not know: the keys come in any order */
			bool biggerKnown;
			if (UNEXPECTED(!pt_carr_is_key_order_known(bigger, biggerKnown))) return zv::Val();
			return biggerKnown ? pt_carr_merge_with(smaller, bigger) : pt_carr_merge_with(bigger, smaller);
		}

		if (differingKeys == 1 && smallerKeyCount != 0) {
			zv::Val merged = pt_carr_merge_with(bigger, smaller);
			if (UNEXPECTED(merged.isUndef())) return zv::Val();
			if (countOf(biggerValueTypes.raw()) == 1) {
				zv::Val mergedValueTypes = pt_type_op(Z_OBJ_P(merged.raw()), PT_OP_GET_VALUE_TYPES, 0, NULL);
				if (UNEXPECTED(mergedValueTypes.isUndef())) return zv::Val();
				zval *mergedValue = valueAt(mergedValueTypes.raw(), 0);
				if (UNEXPECTED(mergedValue == NULL)) return zv::Val();
				if (instanceOf(mergedValue, pt_ce_union_type)) {
					/* values told apart only by the order of the keys of arrays in them merge; asked both ways, so that
					 * the union does not depend on which shape is the bigger one. Each value is traversed once: the
					 * values of nested lists hold each other at every level */
					zval *biggerFirst = valueAt(biggerValueTypes.raw(), 0);
					if (UNEXPECTED(biggerFirst == NULL)) return zv::Val();
					zval *smallerFirst = valueAt(smallerValueTypes.raw(), 0);
					if (UNEXPECTED(smallerFirst == NULL)) return zv::Val();
					zv::Val biggerValue = withoutKeyOrder(biggerFirst);
					if (UNEXPECTED(biggerValue.isUndef())) return zv::Val();
					zv::Val smallerValue = withoutKeyOrder(smallerFirst);
					if (UNEXPECTED(smallerValue.isUndef())) return zv::Val();
					/* `array{'a'}|array{'b'}` stays apart: functions that make keys of the
					 * values, such as array_fill_keys(), tell the shapes apart by them */
					zend_long biggerHolds = isSuperTypeOf(biggerValue.raw(), smallerValue.raw());
					if (UNEXPECTED(biggerHolds < 0)) return zv::Val();
					if (biggerHolds == PT_TRI_NO) return zv::Val::null();
					zend_long smallerHolds = isSuperTypeOf(smallerValue.raw(), biggerValue.raw());
					if (UNEXPECTED(smallerHolds < 0)) return zv::Val();
					if (smallerHolds == PT_TRI_NO) return zv::Val::null();
				}
			}

			return merged;
		}

		int lists = areListsOfOneLengthRange(bigger, smaller, countOf(biggerKeyTypes), smallerKeyCount, biggerValueTypes.raw(), smallerValueTypes.raw());
		if (UNEXPECTED(lists < 0)) return zv::Val();
		if (lists) return pt_carr_merge_with(bigger, smaller);

		if (hasDifferentValues) return zv::Val::null();
		/* a shape that knows its key order holds one in another order, or one that does not know it, after
		 * forgetting its order: `array{a: mixed, b: mixed}` written in code and `array{a: int, b: int}`
		 * written in PHPDoc are one unordered shape */
		if (!biggerRequiresOtherKey) {
			int holds = holdsAtKeys(bigger, smaller, differingMatchedKeys, false);
			if (UNEXPECTED(holds < 0)) return zv::Val();
			if (holds) {
				zv::Val holder = holderOf(bigger, smaller);
				if (UNEXPECTED(holder.isUndef())) return zv::Val();
				zv::Val merged = holdShape(holder.raw(), smaller);
				if (merged.isUndef() || !merged.isNull()) return merged;
			}
		}
		if (matchedKeys == countOf(biggerKeyTypes)) {
			int holds = holdsAtKeys(smaller, bigger, differingMatchedKeys, true);
			if (UNEXPECTED(holds < 0)) return zv::Val();
			if (holds) {
				zv::Val holder = holderOf(smaller, bigger);
				if (UNEXPECTED(holder.isUndef())) return zv::Val();
				return holdShape(holder.raw(), bigger);
			}
		}

		return zv::Val::null();
	}

	static zv::Val tryUnionBesideEmptyArray(zval *array, zval *otherType)
	{
		int arrayTemplate = isTemplate(array);
		if (UNEXPECTED(arrayTemplate < 0)) return zv::Val();
		if (arrayTemplate) return zv::Val::null();
		int otherTemplate = isTemplate(otherType);
		if (UNEXPECTED(otherTemplate < 0)) return zv::Val();
		if (otherTemplate) return zv::Val::null();
		for (zval *shape : { array, otherType }) {
			zend_long unsealed = pt_carr_is_unsealed(shape);
			if (UNEXPECTED(unsealed < 0)) return zv::Val();
			if (unsealed == PT_TRI_YES) return zv::Val::null();
		}
		for (zval *shape : { array, otherType }) {
			zend_long list = pt_carr_is_list(shape);
			if (UNEXPECTED(list < 0)) return zv::Val();
			if (list == PT_TRI_YES) return zv::Val::null();
		}
		/* the empty array itself stays apart, see tryUnion() */
		zv::Val arrayKeyTypes = pt_carr_key_types(array);
		if (UNEXPECTED(arrayKeyTypes.isUndef())) return zv::Val();
		if (countOf(arrayKeyTypes.raw()) == 0) return zv::Val::null();
		zv::Val otherKeyTypes = pt_carr_key_types(otherType);
		if (UNEXPECTED(otherKeyTypes.isUndef())) return zv::Val();
		if (countOf(otherKeyTypes.raw()) == 0) return zv::Val::null();

		bool arrayIsBigger = countOf(arrayKeyTypes.raw()) >= countOf(otherKeyTypes.raw());
		zval *bigger = arrayIsBigger ? array : otherType;
		zval *smaller = arrayIsBigger ? otherType : array;
		zval *smallerKeyTypes = arrayIsBigger ? otherKeyTypes.raw() : arrayKeyTypes.raw();
		zv::Val biggerKeys = pt_carr_key_index_map(bigger);
		if (UNEXPECTED(biggerKeys.isUndef())) return zv::Val();

		zv::Val biggerValueTypes = pt_carr_value_types(bigger);
		if (UNEXPECTED(biggerValueTypes.isUndef())) return zv::Val();
		zv::Val smallerValueTypes = pt_carr_value_types(smaller);
		if (UNEXPECTED(smallerValueTypes.isUndef())) return zv::Val();
		zend_long biggerOptionalCount = pt_carr_optional_key_count(bigger);
		if (UNEXPECTED(biggerOptionalCount < 0)) return zv::Val();
		zend_long biggerCount = (zend_long) countOf(biggerKeys.raw());
		zend_long biggerRequired = biggerCount - biggerOptionalCount;
		zend_long smallerRequired = 0;
		/* the keys both require, and the keys either requires */
		zend_long bothRequire = 0;
		zend_long eitherRequires = biggerRequired;
		zend_long biggerRequiredInSmaller = 0;
		for (zv::ArrayEntry entry : zv::ArrRef(smallerKeyTypes)) {
			zend_long j = (zend_long) entry.indexKey();
			zv::Val keyValue = pt_carr_key_value(entry.value().deref().raw());
			if (UNEXPECTED(keyValue.isUndef())) return zv::Val();
			zval *iZv = findKey(biggerKeys.raw(), keyValue.raw());
			if (iZv == NULL) return zv::Val::null();
			zend_long i = Z_LVAL_P(iZv);
			zval *biggerValue = valueAt(biggerValueTypes.raw(), i);
			if (UNEXPECTED(biggerValue == NULL)) return zv::Val();
			zval *smallerValue = valueAt(smallerValueTypes.raw(), j);
			if (UNEXPECTED(smallerValue == NULL)) return zv::Val();
			int same = equals(biggerValue, smallerValue);
			if (UNEXPECTED(same < 0)) return zv::Val();
			if (!same) return zv::Val::null();
			bool biggerOptional;
			if (UNEXPECTED(!pt_carr_is_optional_key(bigger, i, biggerOptional))) return zv::Val();
			if (!biggerOptional) biggerRequiredInSmaller++;
			bool smallerOptional;
			if (UNEXPECTED(!pt_carr_is_optional_key(smaller, j, smallerOptional))) return zv::Val();
			if (smallerOptional) continue;
			smallerRequired++;
			if (biggerOptional) {
				eitherRequires++;
			} else {
				bothRequire++;
			}
		}
		/* the sets of keys of the merged shape and those of both, without the empty one */
		zend_long smallerCount = (zend_long) countOf(smallerKeyTypes);
		if (biggerCount - bothRequire > KEY_SETS_COUNTED_LIMIT) return zv::Val::null();
		zend_long merged = ((zend_long) 1 << (biggerCount - bothRequire)) - (bothRequire == 0 ? 1 : 0);
		/* the sets of keys both hold: from the keys either requires to the
		 * keys of the smaller one, when it has all the keys the bigger requires */
		zend_long shared = biggerRequiredInSmaller == biggerRequired ? (zend_long) 1 << (smallerCount - eitherRequires) : 0;
		zend_long unionCount = ((zend_long) 1 << (biggerCount - biggerRequired))
			+ ((zend_long) 1 << (smallerCount - smallerRequired))
			- shared
			- (biggerRequired == 0 || smallerRequired == 0 ? 1 : 0);
		if (merged != unionCount) return zv::Val::null();

		return pt_carr_merge_with(bigger, smaller);
	}

private:
	/* (index in one shape, index in the other), in the order of the first */
	typedef std::vector<std::pair<zend_long, zend_long>> KeyPairs;

	static uint32_t countOf(zval *array)
	{
		return zend_hash_num_elements(Z_ARRVAL_P(array));
	}

	static bool instanceOf(zval *value, zend_class_entry *ce)
	{
		return Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), ce);
	}

	static int instanceOfMap(zval *value, int classIdx)
	{
		bool out;
		if (UNEXPECTED(!pt_type_instanceof(value, classIdx, out))) return -1;
		return out ? 1 : 0;
	}

	static int isTemplate(zval *type)
	{
		return instanceOfMap(type, PT_CLASS_TEMPLATE_TYPE);
	}

	/* $shape->getConstantArrays() === [$shape] of a ConstantArrayType: always
	 * for the native class, asked of a subclass */
	static int isOwnConstantArray(zval *shape)
	{
		if (EXPECTED(Z_OBJCE_P(shape) == pt_ce_constant_array_type)) return 1;
		zv::Val shapes = pt_type_op(Z_OBJ_P(shape), PT_OP_GET_CONSTANT_ARRAYS, 0, NULL);
		if (UNEXPECTED(shapes.isUndef())) return -1;
		if (Z_TYPE_P(shapes.raw()) != IS_ARRAY || countOf(shapes.raw()) != 1) return 0;
		zval *first = zend_hash_index_find(Z_ARRVAL_P(shapes.raw()), 0);
		if (first == NULL) return 0;
		ZVAL_DEREF(first);
		return Z_TYPE_P(first) == IS_OBJECT && Z_OBJ_P(first) == Z_OBJ_P(shape) ? 1 : 0;
	}

	/* $map[$key] ?? null of a key value → index map (borrowed) */
	static zval *findKey(zval *map, zval *key)
	{
		zval *found;
		if (Z_TYPE_P(key) == IS_LONG) {
			found = zend_hash_index_find(Z_ARRVAL_P(map), (zend_ulong) Z_LVAL_P(key));
		} else if (Z_TYPE_P(key) == IS_STRING) {
			found = zend_symtable_find(Z_ARRVAL_P(map), Z_STR_P(key));
		} else {
			return NULL;
		}
		if (found == NULL) return NULL;
		ZVAL_DEREF(found);
		return Z_TYPE_P(found) == IS_LONG ? found : NULL;
	}

	/* $types[$i] of a list of types (borrowed); NULL with an Error pending
	 * when it is not there */
	static zval *valueAt(zval *types, zend_long i)
	{
		zval *found = zend_hash_index_find(Z_ARRVAL_P(types), (zend_ulong) i);
		if (UNEXPECTED(found == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: no value type at index " ZEND_LONG_FMT, i);
			return NULL;
		}
		ZVAL_DEREF(found);
		if (UNEXPECTED(Z_TYPE_P(found) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: a value type must be an object, %s given", zend_zval_value_name(found));
			return NULL;
		}
		return found;
	}

	static int equals(zval *a, zval *b)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(a), PT_OP_EQUALS, 1, b);
		if (UNEXPECTED(result.isUndef())) return -1;
		return zend_is_true(result.raw()) ? 1 : 0;
	}

	/* $type->isSuperTypeOf($other) as a PT_TRI_* value; -1 = pending exception */
	static zend_long isSuperTypeOf(zval *type, zval *other)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, other);
		if (UNEXPECTED(result.isUndef())) return -1;
		return pt_type_result_trinary(result.raw());
	}

	/* $shape->sharesKeyOrderWith($other) || !$shape->isKeyOrderKnown() ? $shape : $shape->forgetKeyOrder() */
	static zv::Val holderOf(zval *shape, zval *other)
	{
		bool shares;
		if (UNEXPECTED(!pt_carr_shares_key_order_with(shape, other, shares))) return zv::Val();
		if (!shares) {
			bool known;
			if (UNEXPECTED(!pt_carr_is_key_order_known(shape, known))) return zv::Val();
			if (known) return pt_carr_forget_key_order(shape);
		}
		return zv::Val::copyOf(zv::Ref(shape));
	}

	/* Whether the union of the shapes is $holder, which has every key of
	 * $held: $holder, the merged shape when it differs from $holder only in
	 * the witness types of mixed values, or null. */
	static zv::Val holdShape(zval *holder, zval *held)
	{
		zend_long holds = isSuperTypeOf(holder, held);
		if (UNEXPECTED(holds < 0)) return zv::Val();
		if (holds != PT_TRI_YES) return zv::Val::null();
		zv::Val merged = pt_carr_merge_with(holder, held);
		if (UNEXPECTED(merged.isUndef())) return zv::Val();
		int same = equals(merged.raw(), holder);
		if (UNEXPECTED(same < 0)) return zv::Val();
		if (same) return zv::Val::copyOf(zv::Ref(holder));
		int sameWithoutWitnesses = equalsWithoutWitnessTypes(merged.raw(), holder);
		if (UNEXPECTED(sameWithoutWitnesses < 0)) return zv::Val();
		if (sameWithoutWitnesses) return merged;

		return zv::Val::null();
	}

	/* Whether $holder holds $held at the keys, as holdShape() asks of the
	 * whole shapes: the pairs index the holder first, or the held shape
	 * first when flipped. */
	static int holdsAtKeys(zval *holder, zval *held, const KeyPairs &keys, bool flipped)
	{
		zv::Val holderKeyTypes = pt_carr_key_types(holder);
		if (UNEXPECTED(holderKeyTypes.isUndef())) return -1;
		zv::Val holderValueTypes = pt_carr_value_types(holder);
		if (UNEXPECTED(holderValueTypes.isUndef())) return -1;
		for (const std::pair<zend_long, zend_long> &pair : keys) {
			zend_long i = flipped ? pair.second : pair.first;
			zend_long j = flipped ? pair.first : pair.second;
			bool holderOptional;
			if (UNEXPECTED(!pt_carr_is_optional_key(holder, i, holderOptional))) return -1;
			if (!holderOptional) {
				bool heldOptional;
				if (UNEXPECTED(!pt_carr_is_optional_key(held, j, heldOptional))) return -1;
				if (heldOptional) return 0;
			}
			zval *keyType = valueAt(holderKeyTypes.raw(), i);
			if (UNEXPECTED(keyType == NULL)) return -1;
			zval *holderValue = valueAt(holderValueTypes.raw(), i);
			if (UNEXPECTED(holderValue == NULL)) return -1;
			zv::Val heldValue = pt_carr_offset_value_type(held, keyType);
			if (UNEXPECTED(heldValue.isUndef())) return -1;
			int holds = holdsValue(holderValue, heldValue.raw());
			if (holds <= 0) return holds;
		}

		return 1;
	}

	/* Whether the union of the values is $holder, see holdShape(). */
	static int holdsValue(zval *holder, zval *held)
	{
		zend_long holds = isSuperTypeOf(holder, held);
		if (UNEXPECTED(holds < 0)) return -1;
		if (holds != PT_TRI_YES) return 0;
		/* the union as the holder alone, when it knows it, does not go through the rules of
		 * TypeCombinator::union(); a shape holding another one is usually such a union */
		zv::Val unionType = pt_type_call(Z_OBJ_P(holder), PT_LC("tryunion"), 1, held);
		if (UNEXPECTED(unionType.isUndef())) return -1;
		if (unionType.isNull()) {
			zval argv[2];
			ZVAL_COPY_VALUE(&argv[0], holder);
			ZVAL_COPY_VALUE(&argv[1], held);
			unionType = pt_type_combinator_union(2, argv);
			if (UNEXPECTED(unionType.isUndef())) return -1;
		}

		int same = equals(unionType.raw(), holder);
		if (same != 0) return same;
		return equalsWithoutWitnessTypes(unionType.raw(), holder);
	}

	/* self::withoutWitnessTypes($a)->equals(self::withoutWitnessTypes($b)) */
	static int equalsWithoutWitnessTypes(zval *a, zval *b)
	{
		zv::Val aWithout = withoutWitnessTypes(a);
		if (UNEXPECTED(aWithout.isUndef())) return -1;
		zv::Val bWithout = withoutWitnessTypes(b);
		if (UNEXPECTED(bWithout.isUndef())) return -1;
		return equals(aWithout.raw(), bWithout.raw());
	}

	/* TypeTraverser::map($type, $callback) over a native body */
	static zv::Val mapWith(zval *type, pt_native_callback body)
	{
		zv::Val callback = pt_type_native_callback(body, NULL, NULL);
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		zval mapped;
		if (UNEXPECTED(!pt_type_traverser_map(&mapped, type, callback.raw()))) return zv::Val();
		return zv::Val::adopt(mapped);
	}

	/* The type with the arrays in it, at any depth, not knowing their key order. */
	static zv::Val withoutKeyOrder(zval *type)
	{
		return mapWith(type, withoutKeyOrderCallback);
	}

	static void withoutKeyOrderCallback(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) state0;
		(void) state1;
		(void) argc;
		zval *type = &argv[0];
		zval *traverse = &argv[1];
		/* rebuilding a recursive type unions its body, which merges shapes through here again */
		int recursive = instanceOfMap(type, PT_CLASS_RECURSIVE_TYPE);
		if (UNEXPECTED(recursive < 0)) return;
		if (!recursive) recursive = instanceOfMap(type, PT_CLASS_RECURSIVE_TYPE_REFERENCE);
		if (UNEXPECTED(recursive < 0)) return;
		if (recursive) {
			ZVAL_COPY(return_value, type);
			return;
		}
		if (instanceOf(type, pt_ce_constant_array_type)) {
			int templated = isTemplate(type);
			if (UNEXPECTED(templated < 0)) return;
			bool known = false;
			if (!templated && UNEXPECTED(!pt_carr_is_key_order_known(type, known))) return;
			if (known) {
				zv::Val unordered = pt_carr_forget_key_order(type);
				if (UNEXPECTED(unordered.isUndef())) return;
				(void) pt_type_traverser_traverse(return_value, traverse, unordered.raw());
				return;
			}
		}

		(void) pt_type_traverser_traverse(return_value, traverse, type);
	}

	static zv::Val withoutWitnessTypes(zval *type)
	{
		return mapWith(type, withoutWitnessTypesCallback);
	}

	static void withoutWitnessTypesCallback(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) state0;
		(void) state1;
		(void) argc;
		zval *type = &argv[0];
		zval *traverse = &argv[1];
		if (instanceOf(type, pt_ce_mixed_type)) {
			zv::Val witness = pt_type_call(Z_OBJ_P(type), PT_LC("getwitnesstype"), 0, NULL);
			if (UNEXPECTED(witness.isUndef())) return;
			if (!witness.isNull()) {
				zval none;
				ZVAL_NULL(&none);
				zv::Val changed = pt_type_call(Z_OBJ_P(type), PT_LC("changewitnesstype"), 1, &none);
				if (UNEXPECTED(changed.isUndef())) return;
				changed.intoReturnValue(return_value);
				return;
			}
		}

		(void) pt_type_traverser_traverse(return_value, traverse, type);
	}

	/* Whether two lists are one list of the lengths of both; $bigger has every
	 * key of $smaller (see the twin). */
	static int areListsOfOneLengthRange(zval *bigger, zval *smaller, zend_long biggerMax, zend_long smallerMax, zval *biggerValueTypes, zval *smallerValueTypes)
	{
		zend_long list = pt_carr_is_list(bigger);
		if (UNEXPECTED(list < 0)) return -1;
		if (list != PT_TRI_YES) return 0;
		list = pt_carr_is_list(smaller);
		if (UNEXPECTED(list < 0)) return -1;
		if (list != PT_TRI_YES) return 0;

		zend_long biggerOptionalCount = pt_carr_optional_key_count(bigger);
		if (UNEXPECTED(biggerOptionalCount < 0)) return -1;
		zend_long smallerOptionalCount = pt_carr_optional_key_count(smaller);
		if (UNEXPECTED(smallerOptionalCount < 0)) return -1;
		zend_long biggerMin = biggerMax - biggerOptionalCount;
		zend_long smallerMin = smallerMax - smallerOptionalCount;
		if (smallerMax == 0 || smallerMax < biggerMin - 1) {
			/* the empty array stays apart, see tryUnion(); or a
			 * length of neither between them */
			return 0;
		}

		/* a list's keys are its positions in order */
		zend_long minLength = biggerMin < smallerMin ? biggerMin : smallerMin;
		/* the positions below the length where the values differ, and whether
		 * one list's values hold the other's at all of them - asked only when
		 * a length needs it, for each position at most once in each direction */
		std::vector<zend_long> differingPositions;
		bool biggerHoldsSmaller = true;
		size_t biggerChecked = 0;
		bool smallerHoldsBigger = true;
		size_t smallerChecked = 0;
		for (zend_long length = 1; length <= biggerMax; length++) {
			zend_long i = length - 1;
			if (i < smallerMax) {
				zval *biggerValue = valueAt(biggerValueTypes, i);
				if (UNEXPECTED(biggerValue == NULL)) return -1;
				zval *smallerValue = valueAt(smallerValueTypes, i);
				if (UNEXPECTED(smallerValue == NULL)) return -1;
				int same = equals(biggerValue, smallerValue);
				if (UNEXPECTED(same < 0)) return -1;
				if (!same) differingPositions.push_back(i);
			}
			if (length < minLength) continue;

			bool inBigger = length >= biggerMin;
			bool inSmaller = length >= smallerMin && length <= smallerMax;
			if (inBigger && inSmaller) {
				if (differingPositions.size() > 1) {
					int holds = holdValuesAt(biggerValueTypes, smallerValueTypes, differingPositions, biggerChecked, biggerHoldsSmaller);
					if (UNEXPECTED(holds < 0)) return -1;
					if (!holds) {
						holds = holdValuesAt(smallerValueTypes, biggerValueTypes, differingPositions, smallerChecked, smallerHoldsBigger);
						if (holds <= 0) return holds;
					}
				}
			} else if (inBigger) {
				int holds = holdValuesAt(biggerValueTypes, smallerValueTypes, differingPositions, biggerChecked, biggerHoldsSmaller);
				if (holds <= 0) return holds;
			} else {
				int holds = holdValuesAt(smallerValueTypes, biggerValueTypes, differingPositions, smallerChecked, smallerHoldsBigger);
				if (holds <= 0) return holds;
			}
		}

		return 1;
	}

	/* Whether the holder's values hold the held ones at each of the positions,
	 * continuing from the $checked positions asked before with the answer $holds. */
	static int holdValuesAt(zval *holderValueTypes, zval *heldValueTypes, const std::vector<zend_long> &positions, size_t &checked, bool &holds)
	{
		while (holds && checked < positions.size()) {
			zend_long i = positions[checked++];
			zval *holderValue = valueAt(holderValueTypes, i);
			if (UNEXPECTED(holderValue == NULL)) return -1;
			zval *heldValue = valueAt(heldValueTypes, i);
			if (UNEXPECTED(heldValue == NULL)) return -1;
			int one = holdsValue(holderValue, heldValue);
			if (UNEXPECTED(one < 0)) return -1;
			holds = one != 0;
		}

		return holds ? 1 : 0;
	}
};

} // namespace phpstanturbo

using phpstanturbo::ShapeUnionAlgebra;

zv::Val pt_shape_union_algebra_try_union(zval *array, zval *otherType)
{
	return ShapeUnionAlgebra::tryUnion(array, otherType);
}

zv::Val pt_shape_union_algebra_try_union_beside_empty_array(zval *array, zval *otherType)
{
	return ShapeUnionAlgebra::tryUnionBesideEmptyArray(array, otherType);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_shape_union_algebra)
{
	reg::Class cls("PHPStan\\Type\\ShapeUnionAlgebra");
	ptdecl::ShapeUnionAlgebra::declareClass(cls);
	ptdecl::ShapeUnionAlgebra::declareProperties(cls);
	cls.privateClassConstantLong("KEY_SETS_COUNTED_LIMIT", ShapeUnionAlgebra::KEY_SETS_COUNTED_LIMIT);

	cls.method<&ShapeUnionAlgebra::tryUnion, zp::Obj, zp::Obj>(sigs::tryUnion);
	cls.method<&ShapeUnionAlgebra::tryUnionBesideEmptyArray, zp::Obj, zp::Obj>(sigs::tryUnionBesideEmptyArray);

	cls.shadow(&pt_ce_shape_union_algebra);
}

/* }}} */
