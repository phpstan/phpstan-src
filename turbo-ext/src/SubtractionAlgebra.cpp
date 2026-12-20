/*
 * PHPStanTurbo\SubtractionAlgebra — native implementation of
 * PHPStan\Type\SubtractionAlgebra.
 *
 * Declared as PHPStan\Type\SubtractionAlgebra itself at activation: final,
 * static methods only. It is the tryUnion() and tryIntersect() of the
 * subtractable types (the SubstractableTypeTrait registrar, StaticType),
 * which call the bodies below directly (UnionRules.h).
 */

#include "UnionRules.h"
#include "generated/SubtractionAlgebra.h"

namespace sigs = ptdecl::SubtractionAlgebra::sig;

zend_class_entry *pt_ce_subtraction_algebra = nullptr;

/* {{{ the PHP collaborators: TypeCombinator is not native yet */

static zv::Val combinatorUnion(zval *a, zval *b)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], a);
	ZVAL_COPY_VALUE(&argv[1], b);
	return pt_type_combinator_union(2, argv);
}

/* TypeCombinator::union(...$types) */
static zv::Val combinatorUnionOf(HashTable *types)
{
	return pt_type_combinator_call_spread(PT_LC("union"), types);
}

static zv::Val combinatorIntersect(zval *a, zval *b)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], a);
	ZVAL_COPY_VALUE(&argv[1], b);
	return pt_type_combinator_intersect(2, argv);
}

static zv::Val combinatorRemove(zval *fromType, zval *typeToRemove)
{
	return pt_type_combinator_remove(fromType, typeToRemove);
}

/* }}} */

namespace phpstanturbo {

/* Mirrors PHPStan\Type\SubtractionAlgebra. */
class SubtractionAlgebra
{
public:
	static zv::Val tryUnion(zval *type, zval *otherType)
	{
		/* without a subtraction nothing is readmitted, and whether the type
		 * holds the other one is isSuperTypeOf()'s to answer */
		zv::Val subtractedType = subtractedTypeOf(type);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		if (Z_TYPE_P(subtractedType.raw()) == IS_NULL) return zv::Val::null();
		int contains = containsWithoutSubtraction(type, otherType);
		if (UNEXPECTED(contains < 0)) return zv::Val();
		if (!contains) return zv::Val::null();

		return readmit(type, otherType);
	}

	static zv::Val tryIntersect(zval *type, zval *otherType)
	{
		/* without a subtraction nothing is subtracted from the other one, and
		 * whether the type holds it is isSuperTypeOf()'s to answer - but for a
		 * mixed, whose intersection with a mixed keeps the explicit one */
		zv::Val subtractedType = subtractedTypeOf(type);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		if (Z_TYPE_P(subtractedType.raw()) == IS_NULL && !instanceOf(type, pt_ce_mixed_type)) return zv::Val::null();
		int contains = containsWithoutSubtraction(type, otherType);
		if (UNEXPECTED(contains < 0)) return zv::Val();
		if (!contains) return zv::Val::null();

		subtractedType = subtractedTypeOf(type);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		return subtractFrom(otherType, subtractedType.raw());
	}

private:
	static bool instanceOf(zval *value, zend_class_entry *ce)
	{
		return Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), ce);
	}

	/* $value instanceof SubtractableType; -1 = pending exception */
	static int isSubtractable(zval *value)
	{
		bool out = false;
		if (UNEXPECTED(!pt_type_instanceof(value, PT_CLASS_SUBTRACTABLE_TYPE, out))) return -1;
		return out ? 1 : 0;
	}

	/* $type->getSubtractedType(): a Type or null */
	static zv::Val subtractedTypeOf(zval *type)
	{
		return pt_type_op(Z_OBJ_P(type), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
	}

	/* $type->getTypeWithoutSubtractedType() */
	static zv::Val withoutSubtractedType(zval *type)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_GET_TYPE_WITHOUT_SUBTRACTED_TYPE, 0, NULL);
		if (UNEXPECTED(!result.isUndef() && Z_TYPE_P(result.raw()) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: getTypeWithoutSubtractedType() must return %s", ptcls::type);
			return zv::Val();
		}
		return result;
	}

	/* $type->changeSubtractedType($subtractedType) ($subtractedType NULL for null) */
	static zv::Val changeSubtractedType(zval *type, zval *subtractedType)
	{
		zval argv[1];
		if (subtractedType == NULL) {
			ZVAL_NULL(&argv[0]);
		} else {
			ZVAL_COPY_VALUE(&argv[0], subtractedType);
		}
		return pt_type_call(Z_OBJ_P(type), PT_LC("changesubtractedtype"), 1, argv);
	}

	/* the PT_TRI_* value of $type->isSuperTypeOf($other); -1 = pending exception */
	static zend_long isSuperTypeOf(zval *type, zval *other)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, other);
		if (UNEXPECTED(result.isUndef())) return -1;
		return pt_type_result_trinary(result.raw());
	}

	static zv::Val neverType()
	{
		return pt_type_new_never_type();
	}

	/* containsWithoutSubtraction(): an explicit mixed does not contain an
	 * implicit one; -1 = pending exception */
	static int containsWithoutSubtraction(zval *type, zval *otherType)
	{
		zv::Val without = withoutSubtractedType(type);
		if (UNEXPECTED(without.isUndef())) return -1;
		zend_long result;
		if (instanceOf(without.raw(), pt_ce_mixed_type) && instanceOf(otherType, pt_ce_mixed_type)) {
			result = pt_type_call_result_trinary(Z_OBJ_P(without.raw()), PT_LC("issupertypeofmixed"), 1, otherType);
		} else {
			result = isSuperTypeOf(without.raw(), otherType);
		}
		if (UNEXPECTED(result < 0)) return -1;
		return result == PT_TRI_YES ? 1 : 0;
	}

	/* readmit(): `B~D | X` for an X that B contains: B again, minus what
	 * of D the X does not readmit */
	static zv::Val readmit(zval *type, zval *readmittedType)
	{
		zv::Val subtractedVal = subtractedTypeOf(type);
		if (UNEXPECTED(subtractedVal.isUndef())) return zv::Val();
		zval *subtractedType = subtractedVal.raw();
		if (Z_TYPE_P(subtractedType) == IS_NULL || instanceOf(readmittedType, pt_ce_never_type)) return zv::Val::copyOf(zv::Ref(type));

		zv::Val stillSubtractedType;
		if (instanceOf(readmittedType, pt_ce_intersection_type)) {
			zv::Val innerTypes = pt_type_op(Z_OBJ_P(readmittedType), PT_OP_GET_TYPES, 0, NULL);
			if (UNEXPECTED(innerTypes.isUndef())) return zv::Val();
			zv::Arr subtractedTypes = zv::Arr::create(0);
			bool hasSubtractable = false;
			for (zv::ArrayEntry entry : zv::ArrRef(innerTypes.raw())) {
				zval *innerType = entry.value().deref().raw();
				int subtractable = isSubtractable(innerType);
				if (UNEXPECTED(subtractable < 0)) return zv::Val();
				if (!subtractable) continue;

				hasSubtractable = true;
				zv::Val innerSubtractedType = subtractedTypeOf(innerType);
				if (UNEXPECTED(innerSubtractedType.isUndef())) return zv::Val();
				if (Z_TYPE_P(innerSubtractedType.raw()) == IS_NULL) continue;

				subtractedTypes.push(std::move(innerSubtractedType));
			}

			if (!hasSubtractable || zend_hash_num_elements(subtractedTypes.table()) == 0) return withoutSubtractedType(type);

			stillSubtractedType = combinatorUnionOf(subtractedTypes.table());
			if (UNEXPECTED(stillSubtractedType.isUndef())) return zv::Val();
		} else {
			zend_long isAlreadySubtracted = isSuperTypeOf(subtractedType, readmittedType);
			if (UNEXPECTED(isAlreadySubtracted < 0)) return zv::Val();

			if (isAlreadySubtracted == PT_TRI_NO) {
				return zv::Val::copyOf(zv::Ref(type));
			} else if (isAlreadySubtracted == PT_TRI_YES) {
				stillSubtractedType = combinatorRemove(subtractedType, readmittedType);
				if (UNEXPECTED(stillSubtractedType.isUndef())) return zv::Val();

				bool drop = instanceOf(stillSubtractedType.raw(), pt_ce_never_type);
				if (!drop) {
					zend_long stillHolds = isSuperTypeOf(stillSubtractedType.raw(), readmittedType);
					if (UNEXPECTED(stillHolds < 0)) return zv::Val();
					drop = stillHolds != PT_TRI_NO;
				}
				if (!drop) {
					/* what is left is nothing the type holds, like
					 * CacheableQuery~CacheableQuery<A> of a Query<A> that
					 * CacheableQuery<T> implements as Query<T> - only a class
					 * can rule it out, object and mixed hold everything
					 * subtracted from them */
					zv::Val without = withoutSubtractedType(type);
					if (UNEXPECTED(without.isUndef())) return zv::Val();
					zv::Val classNames = pt_type_op(Z_OBJ_P(without.raw()), PT_OP_GET_OBJECT_CLASS_NAMES, 0, NULL);
					if (UNEXPECTED(classNames.isUndef())) return zv::Val();
					if (Z_TYPE_P(classNames.raw()) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(classNames.raw())) != 0) {
						zv::Val withoutAgain = withoutSubtractedType(type);
						if (UNEXPECTED(withoutAgain.isUndef())) return zv::Val();
						zv::Val intersected = combinatorIntersect(withoutAgain.raw(), stillSubtractedType.raw());
						if (UNEXPECTED(intersected.isUndef())) return zv::Val();
						drop = instanceOf(intersected.raw(), pt_ce_never_type);
					}
				}

				return changeSubtractedType(type, drop ? NULL : stillSubtractedType.raw());
			} else {
				int subtractable = isSubtractable(readmittedType);
				if (UNEXPECTED(subtractable < 0)) return zv::Val();
				if (subtractable) {
					stillSubtractedType = subtractedTypeOf(readmittedType);
					if (UNEXPECTED(stillSubtractedType.isUndef())) return zv::Val();
					if (Z_TYPE_P(stillSubtractedType.raw()) == IS_NULL) return withoutSubtractedType(type);
				} else {
					zv::Val without = withoutSubtractedType(type);
					if (UNEXPECTED(without.isUndef())) return zv::Val();
					zv::Val subtractedPart = combinatorIntersect(without.raw(), subtractedType);
					if (UNEXPECTED(subtractedPart.isUndef())) return zv::Val();
					zend_long readmitsAll = isSuperTypeOf(readmittedType, subtractedPart.raw());
					if (UNEXPECTED(readmitsAll < 0)) return zv::Val();
					if (readmitsAll == PT_TRI_YES) return withoutSubtractedType(type);
					zval mixed;
					if (UNEXPECTED(!pt_mixed_type_new(&mixed, false, readmittedType))) return zv::Val();
					stillSubtractedType = zv::Val::adopt(mixed);
				}
			}
		}

		zv::Val intersected = combinatorIntersect(subtractedType, stillSubtractedType.raw());
		if (UNEXPECTED(intersected.isUndef())) return zv::Val();
		if (instanceOf(intersected.raw(), pt_ce_never_type)) return changeSubtractedType(type, NULL);

		return changeSubtractedType(type, intersected.raw());
	}

	/* subtractFrom(): `X & B~D` for an X that B contains: X without D */
	static zv::Val subtractFrom(zval *type, zval *subtractedType)
	{
		if (Z_TYPE_P(subtractedType) == IS_NULL) return zv::Val::copyOf(zv::Ref(type));

		int subtractable = isSubtractable(subtractedType);
		if (UNEXPECTED(subtractable < 0)) return zv::Val();
		if (subtractable) {
			zv::Val without = withoutSubtractedType(subtractedType);
			if (UNEXPECTED(without.isUndef())) return zv::Val();
			zend_long holds = isSuperTypeOf(without.raw(), type);
			if (UNEXPECTED(holds < 0)) return zv::Val();
			if (holds == PT_TRI_YES) {
				zv::Val subtractedSubtractedType = subtractedTypeOf(subtractedType);
				if (UNEXPECTED(subtractedSubtractedType.isUndef())) return zv::Val();
				if (Z_TYPE_P(subtractedSubtractedType.raw()) == IS_NULL) return neverType();

				return combinatorIntersect(type, subtractedSubtractedType.raw());
			}
		}

		int typeSubtractable = isSubtractable(type);
		if (UNEXPECTED(typeSubtractable < 0)) return zv::Val();
		if (typeSubtractable) {
			zv::Val typeSubtractedType = subtractedTypeOf(type);
			if (UNEXPECTED(typeSubtractedType.isUndef())) return zv::Val();
			zv::Val combined;
			if (Z_TYPE_P(typeSubtractedType.raw()) == IS_NULL) {
				combined = zv::Val::copyOf(zv::Ref(subtractedType));
			} else {
				combined = combinatorUnion(typeSubtractedType.raw(), subtractedType);
				if (UNEXPECTED(combined.isUndef())) return zv::Val();
			}

			zv::Val without = withoutSubtractedType(type);
			if (UNEXPECTED(without.isUndef())) return zv::Val();
			zv::Val intersected = combinatorIntersect(without.raw(), combined.raw());
			if (UNEXPECTED(intersected.isUndef())) return zv::Val();
			if (instanceOf(intersected.raw(), pt_ce_never_type)) return changeSubtractedType(type, NULL);

			return changeSubtractedType(type, intersected.raw());
		}

		zend_long holdsAll = isSuperTypeOf(subtractedType, type);
		if (UNEXPECTED(holdsAll < 0)) return zv::Val();
		if (holdsAll == PT_TRI_YES) return neverType();

		return combinatorRemove(type, subtractedType);
	}
};

} // namespace phpstanturbo

using phpstanturbo::SubtractionAlgebra;

zv::Val pt_subtraction_algebra_try_union(zval *type, zval *otherType)
{
	return SubtractionAlgebra::tryUnion(type, otherType);
}

zv::Val pt_subtraction_algebra_try_intersect(zval *type, zval *otherType)
{
	return SubtractionAlgebra::tryIntersect(type, otherType);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_subtraction_algebra)
{
	reg::Class cls("PHPStan\\Type\\SubtractionAlgebra");
	ptdecl::SubtractionAlgebra::declareClass(cls);
	ptdecl::SubtractionAlgebra::declareProperties(cls);

	cls.method<&SubtractionAlgebra::tryUnion, zp::Obj, zp::Obj>(sigs::tryUnion);
	cls.method<&SubtractionAlgebra::tryIntersect, zp::Obj, zp::Obj>(sigs::tryIntersect);

	cls.shadow(&pt_ce_subtraction_algebra);
}

/* }}} */
