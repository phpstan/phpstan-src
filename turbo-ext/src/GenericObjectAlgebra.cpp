/*
 * PHPStanTurbo\GenericObjectAlgebra — native implementation of
 * PHPStan\Type\Generic\GenericObjectAlgebra.
 *
 * Declared as PHPStan\Type\Generic\GenericObjectAlgebra itself at
 * activation: final, static methods only. It is the tryUnion() and
 * tryIntersect() of GenericObjectType, which call the bodies below directly
 * (UnionRules.h), as these call SubtractionAlgebra's and ObjectAlgebra's.
 */

#include "UnionRules.h"
#include "generated/GenericObjectAlgebra.h"

namespace sigs = ptdecl::GenericObjectAlgebra::sig;

zend_class_entry *pt_ce_generic_object_algebra = nullptr;

/* {{{ the PHP collaborators: TypeCombinator is not native yet */

static zv::Val combinatorUnion(zval *a, zval *b)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], a);
	ZVAL_COPY_VALUE(&argv[1], b);
	return pt_type_combinator_union(2, argv);
}

static zv::Val combinatorIntersect(zval *a, zval *b)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], a);
	ZVAL_COPY_VALUE(&argv[1], b);
	return pt_type_combinator_intersect(2, argv);
}

/* }}} */

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Generic\GenericObjectAlgebra. */
class GenericObjectAlgebra
{
public:
	static zv::Val tryUnion(zval *type, zval *otherType)
	{
		zv::Val result = pt_subtraction_algebra_try_union(type, otherType);
		if (UNEXPECTED(result.isUndef()) || Z_TYPE_P(result.raw()) != IS_NULL) return result;
		return pickEquivalent(type, otherType, true);
	}

	static zv::Val tryIntersect(zval *type, zval *otherType)
	{
		/* a star projection takes the type arguments the other side determines first */
		zv::Val result = pt_object_algebra_try_intersect(type, otherType);
		if (UNEXPECTED(result.isUndef()) || Z_TYPE_P(result.raw()) != IS_NULL) return result;
		return pickEquivalent(type, otherType, false);
	}

private:
	static bool instanceOf(zval *value, zend_class_entry *ce)
	{
		return Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), ce);
	}

	/* $value instanceof TemplateType; -1 = pending exception */
	static int isTemplate(zval *value)
	{
		bool out = false;
		if (UNEXPECTED(!pt_type_instanceof(value, PT_CLASS_TEMPLATE_TYPE, out))) return -1;
		return out ? 1 : 0;
	}

	/* $type->getClassName(), a string */
	static zv::Val className(zval *type)
	{
		zv::Val name = pt_type_call(Z_OBJ_P(type), PT_LC("getclassname"), 0, NULL);
		if (UNEXPECTED(!name.isUndef() && Z_TYPE_P(name.raw()) != IS_STRING)) {
			zend_type_error("phpstan_turbo: getClassName() must return a string");
			return zv::Val();
		}
		return name;
	}

	static zv::Val arrayOf(zval *type, const char *lcname, size_t len)
	{
		zv::Val result = pt_type_call(Z_OBJ_P(type), lcname, len, 0, NULL);
		if (UNEXPECTED(!result.isUndef() && Z_TYPE_P(result.raw()) != IS_ARRAY)) {
			zend_type_error("phpstan_turbo: %s() must return array", lcname);
			return zv::Val();
		}
		return result;
	}

	/* the PT_TEMPLATE_TYPE_VARIANCE_* value of $variances[$i] ?? TemplateTypeVariance::createInvariant(); -1 = pending exception */
	static zend_long varianceAt(zval *variances, zend_ulong i)
	{
		zval *variance = zend_hash_index_find(Z_ARRVAL_P(variances), i);
		if (variance == NULL) return PT_TEMPLATE_TYPE_VARIANCE_INVARIANT;
		zend_long value = 0;
		if (UNEXPECTED(!pt_template_type_variance_value_of(variance, value))) return -1;
		return value;
	}

	static zv::Val pickEquivalent(zval *type, zval *otherType, bool unionOf)
	{
		if (!instanceOf(otherType, pt_ce_object_type)) return zv::Val::null();
		int typeIsTemplate = isTemplate(type);
		if (UNEXPECTED(typeIsTemplate < 0)) return zv::Val();
		if (typeIsTemplate) return zv::Val::null();
		int otherIsTemplate = isTemplate(otherType);
		if (UNEXPECTED(otherIsTemplate < 0)) return zv::Val();
		if (otherIsTemplate) return zv::Val::null();
		zv::Val otherClassName = className(otherType);
		if (UNEXPECTED(otherClassName.isUndef())) return zv::Val();
		zv::Val typeClassName = className(type);
		if (UNEXPECTED(typeClassName.isUndef())) return zv::Val();
		if (!zend_string_equals_ci(Z_STR_P(otherClassName.raw()), Z_STR_P(typeClassName.raw()))) return zv::Val::null();
		/* equal operands are left to the rules, which keep either */
		bool equal = false;
		if (UNEXPECTED(!pt_type_op_bool(Z_OBJ_P(type), PT_OP_EQUALS, 1, otherType, equal))) return zv::Val();
		if (equal) return zv::Val::null();
		int otherHoldsType = unionrules::isSuperTypeOfYes(otherType, type);
		if (UNEXPECTED(otherHoldsType < 0)) return zv::Val();
		if (!otherHoldsType) return zv::Val::null();
		int typeHoldsOther = unionrules::isSuperTypeOfYes(type, otherType);
		if (UNEXPECTED(typeHoldsOther < 0)) return zv::Val();
		if (!typeHoldsOther) return zv::Val::null();

		if (!instanceOf(otherType, pt_ce_generic_object_type)) return zv::Val::copyOf(zv::Ref(unionOf ? otherType : type));

		zv::Val types = arrayOf(type, PT_LC("gettypes"));
		if (UNEXPECTED(types.isUndef())) return zv::Val();
		zv::Val otherTypes = arrayOf(otherType, PT_LC("gettypes"));
		if (UNEXPECTED(otherTypes.isUndef())) return zv::Val();
		zv::Val variances = arrayOf(type, PT_LC("getvariances"));
		if (UNEXPECTED(variances.isUndef())) return zv::Val();
		zv::Val otherVariances = arrayOf(otherType, PT_LC("getvariances"));
		if (UNEXPECTED(otherVariances.isUndef())) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(types.raw())) != zend_hash_num_elements(Z_ARRVAL_P(otherTypes.raw()))) return zv::Val::null();

		zv::Arr pickedTypes = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(types.raw())));
		bool isOwn = true;
		bool isOther = true;
		for (zv::ArrayEntry entry : zv::ArrRef(types.raw())) {
			if (UNEXPECTED(entry.stringKeyOrNull() != NULL)) return zv::Val::null();
			zend_ulong i = entry.indexKey();
			zval *argument = entry.value().deref().raw();
			zval *otherArgument = zend_hash_index_find(Z_ARRVAL_P(otherTypes.raw()), i);
			if (otherArgument == NULL || Z_TYPE_P(otherArgument) == IS_NULL) return zv::Val::null();
			zend_long variance = varianceAt(variances.raw(), i);
			if (UNEXPECTED(variance < 0)) return zv::Val();
			zend_long otherVariance = varianceAt(otherVariances.raw(), i);
			if (UNEXPECTED(otherVariance < 0)) return zv::Val();
			if (variance != otherVariance) return zv::Val::null();

			zv::Val picked = unionOf ? combinatorUnion(argument, otherArgument) : combinatorIntersect(argument, otherArgument);
			if (UNEXPECTED(picked.isUndef())) return zv::Val();
			bool sameAsOwn = Z_TYPE_P(picked.raw()) == IS_OBJECT && Z_TYPE_P(argument) == IS_OBJECT && Z_OBJ_P(picked.raw()) == Z_OBJ_P(argument);
			bool sameAsOther = Z_TYPE_P(picked.raw()) == IS_OBJECT && Z_TYPE_P(otherArgument) == IS_OBJECT && Z_OBJ_P(picked.raw()) == Z_OBJ_P(otherArgument);
			isOwn = isOwn && sameAsOwn;
			isOther = isOther && sameAsOther;
			zval pickedZv = picked.take();
			zend_hash_index_update(pickedTypes.table(), i, &pickedZv);
		}

		if (isOwn) return zv::Val::copyOf(zv::Ref(type));
		if (isOther) return zv::Val::copyOf(zv::Ref(otherType));

		zv::Val name = className(type);
		if (UNEXPECTED(name.isUndef())) return zv::Val();
		zv::Val subtractedType = pt_type_op(Z_OBJ_P(type), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		zval result;
		if (UNEXPECTED(!pt_generic_object_type_new(&result, Z_STR_P(name.raw()), pickedTypes.raw(), subtractedType.raw(), NULL, variances.raw()))) return zv::Val();
		return zv::Val::adopt(result);
	}
};

} // namespace phpstanturbo

using phpstanturbo::GenericObjectAlgebra;

zv::Val pt_generic_object_algebra_try_union(zval *type, zval *otherType)
{
	return GenericObjectAlgebra::tryUnion(type, otherType);
}

zv::Val pt_generic_object_algebra_try_intersect(zval *type, zval *otherType)
{
	return GenericObjectAlgebra::tryIntersect(type, otherType);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_generic_object_algebra)
{
	reg::Class cls("PHPStan\\Type\\Generic\\GenericObjectAlgebra");
	ptdecl::GenericObjectAlgebra::declareClass(cls);
	ptdecl::GenericObjectAlgebra::declareProperties(cls);

	cls.method<&GenericObjectAlgebra::tryUnion, zp::Obj, zp::Obj>(sigs::tryUnion);
	cls.method<&GenericObjectAlgebra::tryIntersect, zp::Obj, zp::Obj>(sigs::tryIntersect);

	cls.shadow(&pt_ce_generic_object_algebra);
}

/* }}} */
