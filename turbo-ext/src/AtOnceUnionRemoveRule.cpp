/*
 * PHPStanTurbo\AtOnceUnionRemoveRule — native implementation of
 * PHPStan\Type\Combinator\AtOnceUnionRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * UnionRemoveRule. The native TypeCombinator runs the body directly
 * (pt_at_once_union_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/AtOnceUnionRemoveRule.h"

namespace sigs = ptdecl::AtOnceUnionRemoveRule::sig;

zend_class_entry *pt_ce_at_once_union_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\AtOnceUnionRemoveRule. */
class AtOnceUnionRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		zv::Val classReflections = pt_type_op(Z_OBJ_P(fromType), PT_OP_GET_OBJECT_CLASS_REFLECTIONS, 0, NULL);
		if (UNEXPECTED(classReflections.isUndef())) return zv::Val();
		bool isSealed = false;
		if (Z_TYPE_P(classReflections.raw()) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(classReflections.raw())) == 1) {
			zval *classReflection = zend_hash_index_find(Z_ARRVAL_P(classReflections.raw()), 0);
			if (UNEXPECTED(classReflection == NULL || Z_TYPE_P(classReflection) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function getAllowedSubTypes() on null");
				return zv::Val();
			}
			zv::Val allowedSubTypes = pt_type_call(Z_OBJ_P(classReflection), PT_LC("getallowedsubtypes"), 0, NULL);
			if (UNEXPECTED(allowedSubTypes.isUndef())) return zv::Val();
			isSealed = Z_TYPE_P(allowedSubTypes.raw()) != IS_NULL;
		}
		bool isUnion = isInstance(fromType, pt_ce_union_type);
		if (!isSealed && !isUnion) {
			return zv::Val::null();
		}

		zv::Val removed = pt_type_call(Z_OBJ_P(fromType), PT_LC("tryremove"), 1, typeToRemove);
		if (UNEXPECTED(removed.isUndef())) return zv::Val();
		if (Z_TYPE_P(removed.raw()) != IS_NULL) {
			return removed;
		}

		/* a union removed the whole union from each of its members and none of
		 * them changed - removing the members one at a time cannot change one
		 * either, peeling would only repeat that work */
		return isUnion ? zv::Val::copyOf(zv::Ref(fromType)) : zv::Val::null();
	}
};

} // namespace phpstanturbo

zv::Val pt_at_once_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::AtOnceUnionRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_at_once_union_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\AtOnceUnionRemoveRule");
	ptdecl::AtOnceUnionRemoveRule::declareClass(cls);
	ptdecl::AtOnceUnionRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::AtOnceUnionRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_at_once_union_remove_rule);
}
