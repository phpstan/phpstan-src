/*
 * PHPStanTurbo\ShapeRemoveRule — native implementation of
 * PHPStan\Type\Combinator\ShapeRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * RemoveRule. The native TypeCombinator runs the body directly
 * (pt_shape_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/ShapeRemoveRule.h"

namespace sigs = ptdecl::ShapeRemoveRule::sig;

zend_class_entry *pt_ce_shape_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\ShapeRemoveRule. */
class ShapeRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		if (!isExactly(fromType, pt_ce_constant_array_type) || !isExactly(typeToRemove, pt_ce_constant_array_type)) {
			return zv::Val::null();
		}
		zend_long unsealed = pt_type_op_trinary(Z_OBJ_P(fromType), PT_OP_IS_UNSEALED, 0, NULL);
		if (UNEXPECTED(unsealed < 0)) return zv::Val();
		if (unsealed == PT_TRI_YES) {
			return zv::Val::null();
		}
		unsealed = pt_type_op_trinary(Z_OBJ_P(typeToRemove), PT_OP_IS_UNSEALED, 0, NULL);
		if (UNEXPECTED(unsealed < 0)) return zv::Val();
		if (unsealed == PT_TRI_YES) {
			return zv::Val::null();
		}
		/* a shape whose key order is known leaves the other orders of the keys in one that does not know it */
		int otherKeyOrderKnown = callBool(typeToRemove, PT_LC("iskeyorderknown"));
		if (UNEXPECTED(otherKeyOrderKnown < 0)) return zv::Val();
		if (otherKeyOrderKnown) {
			int keyOrderKnown = callBool(fromType, PT_LC("iskeyorderknown"));
			if (UNEXPECTED(keyOrderKnown < 0)) return zv::Val();
			if (!keyOrderKnown) {
				return zv::Val::null();
			}
		}

		zv::Val keyTypes = pt_type_op(Z_OBJ_P(fromType), PT_OP_GET_KEY_TYPES, 0, NULL);
		if (UNEXPECTED(keyTypes.isUndef())) return zv::Val();
		zv::Val otherKeyTypes = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_KEY_TYPES, 0, NULL);
		if (UNEXPECTED(otherKeyTypes.isUndef())) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(keyTypes.raw())) != zend_hash_num_elements(Z_ARRVAL_P(otherKeyTypes.raw()))) {
			return zv::Val::null();
		}
		zv::Val optionalKeys = pt_type_op(Z_OBJ_P(fromType), PT_OP_GET_OPTIONAL_KEYS, 0, NULL);
		if (UNEXPECTED(optionalKeys.isUndef())) return zv::Val();
		zv::Val otherOptionalKeys = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_OPTIONAL_KEYS, 0, NULL);
		if (UNEXPECTED(otherOptionalKeys.isUndef())) return zv::Val();
		if (!zend_is_identical(optionalKeys.raw(), otherOptionalKeys.raw())) {
			return zv::Val::null();
		}

		zv::Val valueTypes = pt_type_op(Z_OBJ_P(fromType), PT_OP_GET_VALUE_TYPES, 0, NULL);
		if (UNEXPECTED(valueTypes.isUndef())) return zv::Val();
		zv::Val otherValueTypes = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_VALUE_TYPES, 0, NULL);
		if (UNEXPECTED(otherValueTypes.isUndef())) return zv::Val();
		bool hasDifferingKey = false;
		zend_ulong differingKey = 0;
		for (zv::ArrayEntry entry : zv::ArrRef(keyTypes.raw())) {
			if (UNEXPECTED(entry.hasStringKey())) {
				return zv::Val::null(); /* unreachable: the key types are a list */
			}
			zend_ulong i = entry.indexKey();
			zval *otherKeyType = zend_hash_index_find(Z_ARRVAL_P(otherKeyTypes.raw()), i);
			zval *valueType = zend_hash_index_find(Z_ARRVAL_P(valueTypes.raw()), i);
			zval *otherValueType = zend_hash_index_find(Z_ARRVAL_P(otherValueTypes.raw()), i);
			if (UNEXPECTED(otherKeyType == NULL || valueType == NULL || otherValueType == NULL)) {
				zend_throw_error(NULL, "phpstan_turbo: ShapeRemoveRule: undefined array key " ZEND_ULONG_FMT, i);
				return zv::Val();
			}
			zv::Val keyValue = pt_type_op(Z_OBJ_P(entry.value().deref().raw()), PT_OP_GET_VALUE, 0, NULL);
			if (UNEXPECTED(keyValue.isUndef())) return zv::Val();
			zv::Val otherKeyValue = pt_type_op(Z_OBJ_P(otherKeyType), PT_OP_GET_VALUE, 0, NULL);
			if (UNEXPECTED(otherKeyValue.isUndef())) return zv::Val();
			if (!zend_is_identical(keyValue.raw(), otherKeyValue.raw())) {
				return zv::Val::null();
			}
			int equal = typeEquals(valueType, otherValueType);
			if (UNEXPECTED(equal < 0)) return zv::Val();
			if (equal) {
				continue;
			}
			if (hasDifferingKey) {
				return zv::Val::null();
			}
			zv::Args isOptionalArgs{(zend_long) i};
			int isOptional = callBool(fromType, PT_LC("isoptionalkey"), 1, isOptionalArgs);
			if (UNEXPECTED(isOptional < 0)) return zv::Val();
			if (isOptional) {
				return zv::Val::null();
			}
			hasDifferingKey = true;
			differingKey = i;
		}
		if (!hasDifferingKey) {
			return zv::Val::null();
		}

		zv::Val valueType = pt_type_combinator_remove(zend_hash_index_find(Z_ARRVAL_P(valueTypes.raw()), differingKey), zend_hash_index_find(Z_ARRVAL_P(otherValueTypes.raw()), differingKey));
		if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		if (isInstance(valueType.raw(), pt_ce_never_type)) {
			return valueType;
		}
		zv::Arr newValueTypes = zv::Arr::adoptVal(std::move(valueTypes));
		newValueTypes.separate();
		zval v = valueType.take();
		zend_hash_index_update(newValueTypes.table(), differingKey, &v);

		zv::Val nextAutoIndexes = pt_type_call(Z_OBJ_P(fromType), PT_LC("getnextautoindexes"), 0, NULL);
		if (UNEXPECTED(nextAutoIndexes.isUndef())) return zv::Val();
		zv::Val isList = pt_type_op(Z_OBJ_P(fromType), PT_OP_IS_LIST, 0, NULL);
		if (UNEXPECTED(isList.isUndef())) return zv::Val();
		zv::Val unsealedTypes = pt_type_call(Z_OBJ_P(fromType), PT_LC("getunsealedtypes"), 0, NULL);
		if (UNEXPECTED(unsealedTypes.isUndef())) return zv::Val();
		int keyOrderKnown = callBool(fromType, PT_LC("iskeyorderknown"));
		if (UNEXPECTED(keyOrderKnown < 0)) return zv::Val();

		zval result;
		if (UNEXPECTED(!pt_constant_array_type_new(&result, keyTypes.raw(), newValueTypes.raw(), nextAutoIndexes.raw(), optionalKeys.raw(), isList.raw(), unsealedTypes.raw(), keyOrderKnown != 0))) return zv::Val();
		return zv::Val::adopt(result);
	}

private:
	/* $type->method(...) returning bool; -1 = pending exception */
	static int callBool(zval *type, const char *lcname, size_t len, uint32_t argc = 0, zval *argv = NULL)
	{
		zv::Val result = pt_type_call(Z_OBJ_P(type), lcname, len, argc, argv);
		if (UNEXPECTED(result.isUndef())) return -1;
		return zend_is_true(result.raw()) ? 1 : 0;
	}
};

} // namespace phpstanturbo

zv::Val pt_shape_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::ShapeRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_shape_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\ShapeRemoveRule");
	ptdecl::ShapeRemoveRule::declareClass(cls);
	ptdecl::ShapeRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::ShapeRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_shape_remove_rule);
}
