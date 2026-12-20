/*
 * PHPStanTurbo\DisjointFiniteUnionRemoveRule — native implementation of
 * PHPStan\Type\Combinator\DisjointFiniteUnionRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * UnionRemoveRule. The native TypeCombinator runs the body directly
 * (pt_disjoint_finite_union_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/DisjointFiniteUnionRemoveRule.h"

namespace sigs = ptdecl::DisjointFiniteUnionRemoveRule::sig;

zend_class_entry *pt_ce_disjoint_finite_union_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\DisjointFiniteUnionRemoveRule. */
class DisjointFiniteUnionRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		zval fromTypeKey;
		if (UNEXPECTED(!pt_finite_type_set_key(&fromTypeKey, fromType))) return zv::Val();
		zv::Val heldKey = zv::Val::adopt(fromTypeKey);
		if (Z_TYPE_P(heldKey.raw()) == IS_NULL) {
			return zv::Val::null();
		}

		zv::Val finiteTypeSet = pt_type_call(Z_OBJ_P(typeToRemove), PT_LC("getfinitetypeset"), 0, NULL);
		if (UNEXPECTED(finiteTypeSet.isUndef())) return zv::Val();
		if (Z_TYPE_P(finiteTypeSet.raw()) == IS_NULL) {
			return zv::Val::null();
		}
		zv::Val isComplete = pt_type_call(Z_OBJ_P(finiteTypeSet.raw()), PT_LC("iscomplete"), 0, NULL);
		if (UNEXPECTED(isComplete.isUndef())) return zv::Val();
		if (!zend_is_true(isComplete.raw())) {
			return zv::Val::null();
		}
		zv::Val has = pt_type_call(Z_OBJ_P(finiteTypeSet.raw()), PT_LC("has"), 1, heldKey.raw());
		if (UNEXPECTED(has.isUndef())) return zv::Val();
		if (zend_is_true(has.raw())) {
			return zv::Val::null();
		}

		return zv::Val::copyOf(zv::Ref(fromType));
	}
};

} // namespace phpstanturbo

zv::Val pt_disjoint_finite_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::DisjointFiniteUnionRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_disjoint_finite_union_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\DisjointFiniteUnionRemoveRule");
	ptdecl::DisjointFiniteUnionRemoveRule::declareClass(cls);
	ptdecl::DisjointFiniteUnionRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::DisjointFiniteUnionRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_disjoint_finite_union_remove_rule);
}
