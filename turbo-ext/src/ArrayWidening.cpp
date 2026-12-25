/*
 * PHPStanTurbo\ArrayWidening — native implementation of
 * PHPStan\Type\Combinator\ArrayWidening.
 *
 * Declared as PHPStan\Type\Combinator\ArrayWidening itself at activation: a
 * final class of static methods with the twin's `private static ?array
 * $steps` slot, which stays null here — the steps are the native widening
 * steps, called through their C++ entry points (ArrayUnion.h) in the
 * twin's order: they keep no state, so one instance of each is as good as
 * another.
 */

#include "ArrayUnion.h"
#include "generated/ArrayWidening.h"

namespace sigs = ptdecl::ArrayWidening::sig;

static zend_class_entry *pt_ce_array_widening = nullptr;

/* the twin's public const UNION_SHAPES_LIMIT */
#define PT_ARRAY_WIDENING_UNION_SHAPES_LIMIT 16

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\ArrayWidening (static methods only). */
class ArrayWidening
{
public:
	static bool widen(TypeList &types, TypeList &out)
	{
		int within = isWithinLimit(types);
		if (UNEXPECTED(within < 0)) return false;
		if (within) {
			out = copyList(types);
			return true;
		}

		/* the steps fold bare shapes, and the values merged into a general
		 * array are often tagged unions of shapes - a union with members of
		 * other kinds stays one type for OversizedArrayWidening to degrade */
		TypeList members;
		members.reserve(types.size());
		for (zv::Val &typeVal : types) {
			zval *type = typeVal.raw();
			int plainUnion = isPlainUnion(type, false);
			if (UNEXPECTED(plainUnion < 0)) return false;
			if (plainUnion) {
				zend_long isArray = trinaryOp(type, PT_OP_IS_ARRAY);
				if (UNEXPECTED(isArray < 0)) return false;
				if (isArray == PT_TRI_YES) {
					TypeList unionMembersList;
					if (UNEXPECTED(!unionMembers(type, unionMembersList))) return false;
					for (zv::Val &member : unionMembersList) {
						members.push_back(std::move(member));
					}
					continue;
				}
			}
			members.push_back(copyOf(type));
		}

		Applied (*const steps[])(TypeList &, TypeList &) = {
			generalArrayWideningApply,
			sameKeysShapeWideningApply,
			sharedKeyShapeWideningApply,
			oversizedArrayWideningApply,
		};
		for (auto step : steps) {
			int stepWithin = isWithinLimit(members);
			if (UNEXPECTED(stepWithin < 0)) return false;
			if (stepWithin) break;
			TypeList applied;
			Applied outcome = step(members, applied);
			if (UNEXPECTED(outcome == APPLIED_FAILED)) return false;
			if (outcome == APPLIED_CHANGED) members = std::move(applied);
		}

		out = std::move(members);
		return true;
	}

	/* 1 / 0, -1 = pending exception */
	static int isWithinLimit(TypeList &types)
	{
		zend_long shapes = countShapes(types);
		if (UNEXPECTED(shapes < 0)) return -1;
		if (shapes > PT_ARRAY_WIDENING_UNION_SHAPES_LIMIT) return 0;
		zend_long values = combinatorCountConstantArrayValueTypes(types);
		if (UNEXPECTED(values < 0)) return -1;
		return values <= PT_CONSTANT_ARRAY_TYPE_BUILDER_ARRAY_COUNT_LIMIT ? 1 : 0;
	}

	/* 1 / 0, -1 = pending exception */
	static int isAsBigAs(zval *type, zval *join)
	{
		zv::Val typeArrays = getArrays(type);
		if (UNEXPECTED(typeArrays.isUndef())) return -1;
		zv::Val joinArrays = getArrays(join);
		if (UNEXPECTED(joinArrays.isUndef())) return -1;
		if (countOf(typeArrays) < countOf(joinArrays)) return 0;

		TypeList types, joins;
		types.push_back(copyOf(type));
		joins.push_back(copyOf(join));
		zend_long typeValues = combinatorCountConstantArrayValueTypes(types);
		if (UNEXPECTED(typeValues < 0)) return -1;
		zend_long joinValues = combinatorCountConstantArrayValueTypes(joins);
		if (UNEXPECTED(joinValues < 0)) return -1;
		return typeValues >= joinValues ? 1 : 0;
	}

	/* -1 = pending exception */
	static zend_long countShapes(TypeList &types)
	{
		zend_long count = 0;
		for (zv::Val &type : types) {
			zv::Val shapes = getConstantArrays(type.raw());
			if (UNEXPECTED(shapes.isUndef())) return -1;
			for (zv::ArrayEntry entry : zv::ArrRef(shapes.raw())) {
				zval *shape = entry.value().deref().raw();
				zend_long isList = trinaryOp(shape, PT_OP_IS_LIST);
				if (UNEXPECTED(isList < 0)) return -1;
				if (isList != PT_TRI_YES) {
					count += 1;
					continue;
				}
				zv::Val optionalKeys = getOptionalKeys(shape);
				if (UNEXPECTED(optionalKeys.isUndef())) return -1;
				count += (zend_long) countOf(optionalKeys) + 1;
			}
		}
		return count;
	}

	static zv::Val widenValueTypes(zval *array)
	{
		zv::Val valueTypes = getValueTypes(array);
		if (UNEXPECTED(valueTypes.isUndef())) return zv::Val();
		zv::Arr widenedValueTypes;
		bool changed = false;
		for (zv::ArrayEntry entry : zv::ArrRef(valueTypes.raw())) {
			zval *valueType = entry.value().deref().raw();
			zv::Val widened = combinatorWiden(valueType);
			if (UNEXPECTED(widened.isUndef())) return zv::Val();
			if (Z_TYPE_P(widened.raw()) == IS_OBJECT && Z_TYPE_P(valueType) == IS_OBJECT && Z_OBJ_P(widened.raw()) == Z_OBJ_P(valueType)) continue;
			if (!changed) {
				widenedValueTypes = zv::Arr::copyOfTable(Z_ARRVAL_P(valueTypes.raw()));
				changed = true;
			}
			widenedValueTypes.separate();
			zv::Ref slot(zend_hash_index_find(widenedValueTypes.table(), entry.indexKey()));
			slot.assign(std::move(widened));
		}
		if (!changed) return copyOf(array);

		return shapeWithValueTypes(array, widenedValueTypes.raw());
	}

	static zv::Val shapeWithValueTypes(zval *of, zval *valueTypes)
	{
		zv::Val keyTypes = getKeyTypes(of);
		if (UNEXPECTED(keyTypes.isUndef())) return zv::Val();
		zv::Val nextAutoIndexes = arrayCall(of, PT_LC("getnextautoindexes"), "getNextAutoIndexes");
		if (UNEXPECTED(nextAutoIndexes.isUndef())) return zv::Val();
		zv::Val optionalKeys = getOptionalKeys(of);
		if (UNEXPECTED(optionalKeys.isUndef())) return zv::Val();
		zv::Val isList = op(of, PT_OP_IS_LIST);
		if (UNEXPECTED(isList.isUndef())) return zv::Val();
		zv::Val unsealed = call(of, PT_LC("getunsealedtypes"));
		if (UNEXPECTED(unsealed.isUndef())) return zv::Val();
		zv::Val keyOrderKnown = call(of, PT_LC("iskeyorderknown"));
		if (UNEXPECTED(keyOrderKnown.isUndef())) return zv::Val();
		zval created;
		if (UNEXPECTED(!pt_constant_array_type_new(&created, keyTypes.raw(), valueTypes, nextAutoIndexes.raw(), optionalKeys.raw(), isList.raw(), unsealed.isNull() ? NULL : unsealed.raw(), zend_is_true(keyOrderKnown.raw())))) return zv::Val();
		return zv::Val::adopt(created);
	}

	static zv::Val asShape(zval *type)
	{
		/* a bare ConstantArrayType is the only type whose getConstantArrays() is itself */
		zv::Val shapes = getConstantArrays(type);
		if (UNEXPECTED(shapes.isUndef())) return zv::Val();
		if (countOf(shapes) != 1) return zv::Val::null();
		zval *shape = zend_hash_index_find(Z_ARRVAL_P(shapes.raw()), 0);
		if (shape == NULL || Z_TYPE_P(shape) != IS_OBJECT || Z_OBJ_P(shape) != Z_OBJ_P(type)) return zv::Val::null();
		return copyOf(shape);
	}

	static TypeList copyList(TypeList &types)
	{
		TypeList copied;
		copied.reserve(types.size());
		for (zv::Val &type : types) {
			copied.push_back(copyOf(type.raw()));
		}
		return copied;
	}
};

/* {{{ the entry points (ArrayUnion.h) */

bool widen(TypeList &types, TypeList &out)
{
	return ArrayWidening::widen(types, out);
}

int isWithinLimit(TypeList &types)
{
	return ArrayWidening::isWithinLimit(types);
}

int isAsBigAs(zval *type, zval *join)
{
	return ArrayWidening::isAsBigAs(type, join);
}

zv::Val widenValueTypes(zval *array)
{
	return ArrayWidening::widenValueTypes(array);
}

zv::Val asShape(zval *type)
{
	return ArrayWidening::asShape(type);
}

zv::Val shapeWithValueTypes(zval *of, zval *valueTypes)
{
	return ArrayWidening::shapeWithValueTypes(of, valueTypes);
}

/* }}} */

} // namespace phpstanturbo::arrays

using phpstanturbo::arrays::ArrayWidening;
using phpstanturbo::arrays::TypeList;

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_array_widening)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\ArrayWidening");
	ptdecl::ArrayWidening::declareClass(cls);
	ptdecl::ArrayWidening::declareProperties(cls);
	cls.classConstantLong("UNION_SHAPES_LIMIT", PT_ARRAY_WIDENING_UNION_SHAPES_LIMIT);

	cls.method(sigs::widen, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *typesArg;
		if (!zp::parse<zp::Arr>(execute_data, typesArg)) RETURN_THROWS();
		TypeList types, widened;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(typesArg, types) || !ArrayWidening::widen(types, widened))) RETURN_THROWS();
		phpstanturbo::arrays::listToArray(widened).intoReturnValue(return_value);
	});

	cls.method(sigs::isWithinLimit, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *typesArg;
		if (!zp::parse<zp::Arr>(execute_data, typesArg)) RETURN_THROWS();
		TypeList types;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(typesArg, types))) RETURN_THROWS();
		int within = ArrayWidening::isWithinLimit(types);
		if (UNEXPECTED(within < 0)) RETURN_THROWS();
		RETURN_BOOL(within == 1);
	});

	cls.method(sigs::isAsBigAs, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type, *join;
		if (!zp::parse<zp::TypeObj, zp::TypeObj>(execute_data, type, join)) RETURN_THROWS();
		int asBig = ArrayWidening::isAsBigAs(type, join);
		if (UNEXPECTED(asBig < 0)) RETURN_THROWS();
		RETURN_BOOL(asBig == 1);
	});

	cls.method(sigs::widenValueTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *array;
		if (!zp::parse<zp::Obj>(execute_data, array)) RETURN_THROWS();
		zv::Val result = ArrayWidening::widenValueTypes(array);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.method(sigs::asShape, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::TypeObj>(execute_data, type)) RETURN_THROWS();
		zv::Val result = ArrayWidening::asShape(type);
		if (UNEXPECTED(result.isUndef())) RETURN_THROWS();
		result.intoReturnValue(return_value);
	});

	cls.shadow(&pt_ce_array_widening);
}

/* }}} */
