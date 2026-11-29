/*
 * The native body of OperatorTypeTrait::arrayUnion(), the array + operator
 * (src/Type/Traits/OperatorTypeTrait.php): pt_type_trait_operator() in
 * TypeTraits.cpp registers it. The other operators of the trait hand their
 * operands' ValueSets over (ValueSet.cpp, NumberSet.cpp and StringSet.cpp).
 */

#include "support.h"

#include "zv.h"
#include "IetrSupport.h"
#include "TypeTraits.h"

using namespace phpstanturbo::ietr;

/* Mirrors OperatorTypeTrait::arrayUnion() of $leftType: $this, $rightType: $right */
zv::Val pt_operator_type_trait_array_union(zval *leftType, zval *rightType)
{
	IETR_VAL(leftConstantArrays, callOn(leftType, mGetConstantArrays));
	IETR_VAL(rightConstantArrays, callOn(rightType, mGetConstantArrays));
	if (UNEXPECTED(!requireArray(leftConstantArrays.raw()) || !requireArray(rightConstantArrays.raw()))) return zv::Val();

	zend_long leftCount = zend_hash_num_elements(Z_ARRVAL_P(leftConstantArrays.raw()));
	zend_long rightCount = zend_hash_num_elements(Z_ARRVAL_P(rightConstantArrays.raw()));
	if (leftCount > 0 && rightCount > 0
		&& (leftCount + rightCount < PT_CONSTANT_ARRAY_TYPE_BUILDER_ARRAY_COUNT_LIMIT)) {
		zv::Arr resultTypes = zv::Arr::create((uint32_t) (leftCount * rightCount));
		for (zv::ArrayEntry rightEntry : zv::ArrRef(rightConstantArrays.raw())) {
			zval *rightConstantArray = rightEntry.value().raw();
			for (zv::ArrayEntry leftEntry : zv::ArrRef(leftConstantArrays.raw())) {
				zval *leftConstantArray = leftEntry.value().raw();
				IETR_VAL(array, pt_operator_type_trait_union_constant_arrays(leftConstantArray, rightConstantArray));
				resultTypes.push(std::move(array));
			}
		}
		return unionOf(resultTypes);
	}

	// `array{...} + array<TKey, TValue>` keeps the known keyed prefix and
	// folds the right-hand side into an open `...<TKey, TValue>` tail. This
	// only applies when the left arrays' sealedness is known (bleeding edge);
	// otherwise the legacy behavior below is kept for backward compatibility.
	if (leftCount > 0 && rightCount == 0
		&& leftCount < PT_CONSTANT_ARRAY_TYPE_BUILDER_ARRAY_COUNT_LIMIT) {
		IETR_TRI(rightIsArray, triOn(rightType, mIsArray));
		if (rightIsArray == PT_TRI_YES) {
			bool allSealednessKnown = true;
			for (zv::ArrayEntry leftEntry : zv::ArrRef(leftConstantArrays.raw())) {
				IETR_TRI(unsealed, triOn(leftEntry.value().raw(), mIsUnsealed));
				if (unsealed == PT_TRI_MAYBE) {
					allSealednessKnown = false;
					break;
				}
			}

			if (allSealednessKnown) {
				IETR_VAL(rightKeyType, callOn(rightType, mGetIterableKeyType));
				IETR_VAL(rightValueType, callOn(rightType, mGetIterableValueType));
				zv::Arr resultTypes = zv::Arr::create((uint32_t) leftCount);
				for (zv::ArrayEntry leftEntry : zv::ArrRef(leftConstantArrays.raw())) {
					zval *leftConstantArray = leftEntry.value().raw();
					IETR_VAL(newArrayBuilder, pt_constant_array_type_builder_create_from_constant_array(leftConstantArray));
					IETR_VAL(existingUnsealed, pt_type_call(Z_OBJ_P(leftConstantArray), PT_LC("getunsealeddeclaredtypes"), 0, NULL));
					IETR_TRI(unsealed, triOn(leftConstantArray, mIsUnsealed));
					if (unsealed == PT_TRI_YES && Z_TYPE_P(existingUnsealed.raw()) != IS_NULL) {
						/* ArrayKeyTemplateHelper::unionEntryTypes($existingUnsealed, [$rightKeyType, $rightValueType]) */
						zv::Arr entry = zv::Arr::create(2);
						entry.push(zv::Ref(rightKeyType.raw()));
						entry.push(zv::Ref(rightValueType.raw()));
						IETR_VAL(merged, pt_array_key_template_helper_union_entry_types(existingUnsealed.raw(), entry.raw()));
						zval *mergedKey = arrayIndex(merged.raw(), 0);
						zval *mergedValue = arrayIndex(merged.raw(), 1);
						if (UNEXPECTED(mergedKey == NULL || mergedValue == NULL)) return zv::Val();
						if (UNEXPECTED(!pt_constant_array_type_builder_make_unsealed(newArrayBuilder.raw(), mergedKey, mergedValue))) return zv::Val();
					} else {
						if (UNEXPECTED(!pt_constant_array_type_builder_make_unsealed(newArrayBuilder.raw(), rightKeyType.raw(), rightValueType.raw()))) return zv::Val();
					}
					IETR_VAL(array, pt_constant_array_type_builder_get_array(newArrayBuilder.raw()));
					resultTypes.push(std::move(array));
				}
				return unionOf(resultTypes);
			}
		}
	}

	IETR_TRI(leftIsArray, triOn(leftType, mIsArray));
	IETR_TRI(rightIsArray, triOn(rightType, mIsArray));
	if (leftIsArray == PT_TRI_YES && rightIsArray == PT_TRI_YES) {
		IETR_VAL(leftKeyTypeForEquals, callOn(leftType, mGetIterableKeyType));
		IETR_VAL(rightKeyTypeForEquals, callOn(rightType, mGetIterableKeyType));
		zv::Val keyType;
		{
			zv::Val equalsHold = callOn(leftKeyTypeForEquals.raw(), mEquals, 1, rightKeyTypeForEquals.raw());
			if (UNEXPECTED(equalsHold.isUndef())) return zv::Val();
			if (zend_is_true(equalsHold.raw())) {
				// to preserve BenevolentUnionType
				keyType = callOn(leftType, mGetIterableKeyType);
			} else {
				IETR_VAL(leftKey, callOn(leftType, mGetIterableKeyType));
				IETR_VAL(rightKey, callOn(rightType, mGetIterableKeyType));
				keyType = union2(leftKey.raw(), rightKey.raw());
			}
			if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		}

		IETR_VAL(leftIterableValueType, callOn(leftType, mGetIterableValueType));
		IETR_VAL(rightIterableValueType, callOn(rightType, mGetIterableValueType));
		IETR_VAL(valueUnion, union2(leftIterableValueType.raw(), rightIterableValueType.raw()));
		IETR_VAL(arrayType, newArrayType(keyType.raw(), valueUnion.raw()));

		zv::Arr accessories = zv::Arr::create(4);
		if (leftCount > 0) {
			// Use the first constant array as a reference to list potential offsets.
			// We only need to check the first array because we're looking for offsets that exist in ALL arrays.
			zval *constantArray = arrayIndex(leftConstantArrays.raw(), 0);
			if (UNEXPECTED(constantArray == NULL)) return zv::Val();
			IETR_VAL(keyTypes, callOn(constantArray, mGetKeyTypes));
			if (UNEXPECTED(!requireArray(keyTypes.raw()))) return zv::Val();
			for (zv::ArrayEntry keyEntry : zv::ArrRef(keyTypes.raw())) {
				zval *offsetType = keyEntry.value().raw();
				IETR_TRI(hasOffset, triOn(leftType, mHasOffsetValueType, 1, offsetType));
				if (hasOffset != PT_TRI_YES) {
					continue;
				}

				IETR_VAL(valueType, callOn(leftType, mGetOffsetValueType, 1, offsetType));
				zval accessory;
				if (UNEXPECTED(!pt_has_offset_value_type_new(&accessory, offsetType, valueType.raw()))) return zv::Val();
				accessories.push(zv::Val::adopt(accessory));
			}
		}

		if (rightCount > 0) {
			// Use the first constant array as a reference to list potential offsets.
			// We only need to check the first array because we're looking for offsets that exist in ALL arrays.
			zval *constantArray = arrayIndex(rightConstantArrays.raw(), 0);
			if (UNEXPECTED(constantArray == NULL)) return zv::Val();
			IETR_VAL(keyTypes, callOn(constantArray, mGetKeyTypes));
			if (UNEXPECTED(!requireArray(keyTypes.raw()))) return zv::Val();
			for (zv::ArrayEntry keyEntry : zv::ArrRef(keyTypes.raw())) {
				zval *offsetType = keyEntry.value().raw();
				IETR_TRI(hasOffset, triOn(rightType, mHasOffsetValueType, 1, offsetType));
				if (hasOffset != PT_TRI_YES) {
					continue;
				}

				IETR_VAL(rightOffsetValueType, callOn(rightType, mGetOffsetValueType, 1, offsetType));
				IETR_VAL(valueType, union2(leftIterableValueType.raw(), rightOffsetValueType.raw()));
				zval accessory;
				if (UNEXPECTED(!pt_has_offset_value_type_new(&accessory, offsetType, valueType.raw()))) return zv::Val();
				accessories.push(zv::Val::adopt(accessory));
			}
		}

		IETR_TRI(leftAtLeastOnce, triOn(leftType, mIsIterableAtLeastOnce));
		bool nonEmpty = leftAtLeastOnce == PT_TRI_YES;
		if (!nonEmpty) {
			IETR_TRI(rightAtLeastOnce, triOn(rightType, mIsIterableAtLeastOnce));
			nonEmpty = rightAtLeastOnce == PT_TRI_YES;
		}
		if (nonEmpty) {
			zval accessory;
			if (UNEXPECTED(!pt_non_empty_array_type_new(&accessory))) return zv::Val();
			accessories.push(zv::Val::adopt(accessory));
		}
		IETR_TRI(leftIsList, triOn(leftType, mIsList));
		if (leftIsList == PT_TRI_YES) {
			IETR_TRI(rightIsList, triOn(rightType, mIsList));
			if (rightIsList == PT_TRI_YES) {
				zval accessory;
				if (UNEXPECTED(!pt_accessory_array_list_type_new(&accessory))) return zv::Val();
				accessories.push(zv::Val::adopt(accessory));
			}
		}

		uint32_t accessoryCount = zend_hash_num_elements(accessories.table());
		if (accessoryCount > 0) {
			zv::Arr intersectArgs = zv::Arr::create(accessoryCount + 1);
			intersectArgs.push(std::move(arrayType));
			for (zv::ArrayEntry entry : zv::ArrRef(accessories.raw())) {
				intersectArgs.push(entry.value());
			}
			return pt_type_combinator_intersect(accessoryCount + 1, intersectArgs.table()->arPacked);
		}

		return arrayType;
	}

	return newErrorType();
}

/* Mirrors OperatorTypeTrait::unionConstantArrays(): $left + $right — the
 * entries of $left, in its order, then the ones $right has at the keys
 * $left does not have */
zv::Val pt_operator_type_trait_union_constant_arrays(zval *left, zval *right)
{
	IETR_VAL(builder, pt_constant_array_type_builder_create_from_constant_array(left));

	/* $leftKeys[$keyType->getValue()] = true */
	zval leftKeysZv;
	array_init(&leftKeysZv);
	zv::Val leftKeysHold = zv::Val::adopt(leftKeysZv);
	HashTable *leftKeys = Z_ARRVAL(leftKeysZv);
	zval trueZv;
	ZVAL_TRUE(&trueZv);

	IETR_VAL(leftKeyTypes, callOn(left, mGetKeyTypes));
	if (UNEXPECTED(!requireArray(leftKeyTypes.raw()))) return zv::Val();
	zv::Val leftValueTypes;
	for (zv::ArrayEntry keyEntry : zv::ArrRef(leftKeyTypes.raw())) {
		zval *keyType = keyEntry.value().raw();
		IETR_VAL(value, callOn(keyType, mGetValue));
		if (Z_TYPE_P(value.raw()) == IS_LONG) {
			zend_hash_index_update(leftKeys, Z_LVAL_P(value.raw()), &trueZv);
		} else if (EXPECTED(Z_TYPE_P(value.raw()) == IS_STRING)) {
			zend_symtable_update(leftKeys, Z_STR_P(value.raw()), &trueZv);
		} else {
			zend_type_error("phpstan_turbo: a constant array key must be int|string");
			return zv::Val();
		}
		zval i;
		entryKey(keyEntry, i);
		IETR_VAL(optionalHold, callOn(left, mIsOptionalKey, 1, &i));
		if (!zend_is_true(optionalHold.raw())) continue;

		/* where $left may not have the key, it has what $right has there */
		IETR_TRI(rightHasOffset, triOn(right, mHasOffsetValueType, 1, keyType));
		if (rightHasOffset == PT_TRI_NO) continue;
		IETR_VAL(rightValueType, callOn(right, mGetOffsetValueType, 1, keyType));
		if (rightHasOffset == PT_TRI_YES) {
			if (leftValueTypes.isUndef()) {
				leftValueTypes = callOn(left, mGetValueTypes);
				if (UNEXPECTED(leftValueTypes.isUndef() || !requireArray(leftValueTypes.raw()))) return zv::Val();
			}
			zval *leftValueType = arrayIndex(leftValueTypes.raw(), Z_LVAL(i));
			if (UNEXPECTED(leftValueType == NULL)) return zv::Val();
			IETR_VAL(merged, union2(leftValueType, rightValueType.raw()));
			if (UNEXPECTED(!pt_constant_array_type_builder_set_offset_value_type(builder.raw(), keyType, merged.raw(), false))) return zv::Val();
		} else {
			if (UNEXPECTED(!pt_constant_array_type_builder_set_offset_value_type(builder.raw(), keyType, rightValueType.raw(), true))) return zv::Val();
		}
	}

	IETR_VAL(rightKeyTypes, callOn(right, mGetKeyTypes));
	if (UNEXPECTED(!requireArray(rightKeyTypes.raw()))) return zv::Val();
	zv::Val rightValueTypes;
	for (zv::ArrayEntry keyEntry : zv::ArrRef(rightKeyTypes.raw())) {
		zval *keyType = keyEntry.value().raw();
		IETR_VAL(value, callOn(keyType, mGetValue));
		bool known = Z_TYPE_P(value.raw()) == IS_LONG
			? zend_hash_index_exists(leftKeys, Z_LVAL_P(value.raw()))
			: (Z_TYPE_P(value.raw()) == IS_STRING && zend_symtable_exists(leftKeys, Z_STR_P(value.raw())));
		if (known) continue;

		/* a key of the extras of $left keeps what $left may have there */
		zval j;
		entryKey(keyEntry, j);
		if (rightValueTypes.isUndef()) {
			rightValueTypes = callOn(right, mGetValueTypes);
			if (UNEXPECTED(rightValueTypes.isUndef() || !requireArray(rightValueTypes.raw()))) return zv::Val();
		}
		zval *rightValueType = arrayIndex(rightValueTypes.raw(), Z_LVAL(j));
		if (UNEXPECTED(rightValueType == NULL)) return zv::Val();
		zv::Val valueType = zv::Val::copyOf(zv::Ref(rightValueType));
		IETR_TRI(leftHasOffset, triOn(left, mHasOffsetValueType, 1, keyType));
		if (leftHasOffset != PT_TRI_NO) {
			IETR_VAL(leftValueType, callOn(left, mGetOffsetValueType, 1, keyType));
			IETR_VAL(merged, union2(leftValueType.raw(), valueType.raw()));
			valueType = std::move(merged);
		}
		IETR_VAL(optionalHold, callOn(right, mIsOptionalKey, 1, &j));
		if (UNEXPECTED(!pt_constant_array_type_builder_set_offset_value_type(builder.raw(), keyType, valueType.raw(), zend_is_true(optionalHold.raw())))) return zv::Val();
	}

	IETR_VAL(rightUnsealed, pt_type_call(Z_OBJ_P(right), PT_LC("getunsealeddeclaredtypes"), 0, NULL));
	IETR_TRI(rightIsUnsealed, triOn(right, mIsUnsealed));
	if (rightIsUnsealed == PT_TRI_YES && Z_TYPE_P(rightUnsealed.raw()) != IS_NULL) {
		zval *unsealedKey = arrayIndex(rightUnsealed.raw(), 0);
		zval *unsealedValue = arrayIndex(rightUnsealed.raw(), 1);
		if (UNEXPECTED(unsealedKey == NULL || unsealedValue == NULL)) return zv::Val();
		if (UNEXPECTED(!pt_constant_array_type_builder_merge_unsealed(builder.raw(), unsealedKey, unsealedValue))) return zv::Val();
	}

	return pt_constant_array_type_builder_get_array(builder.raw());
}
