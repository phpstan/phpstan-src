/*
 * PHPStanTurbo\SubtractedMixedRemoveRule — native implementation of
 * PHPStan\Type\Combinator\SubtractedMixedRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * RemoveRule. The native TypeCombinator runs the body directly
 * (pt_subtracted_mixed_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/SubtractedMixedRemoveRule.h"

namespace sigs = ptdecl::SubtractedMixedRemoveRule::sig;

zend_class_entry *pt_ce_subtracted_mixed_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\SubtractedMixedRemoveRule. */
class SubtractedMixedRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		if (!isInstance(typeToRemove, pt_ce_mixed_type)) {
			return zv::Val::null();
		}
		zv::Val subtractedType = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		if (Z_TYPE_P(subtractedType.raw()) == IS_NULL) {
			return zv::Val::null();
		}

		zv::Args args{fromType, subtractedType.raw()};
		return pt_type_combinator_intersect(2, args);
	}
};

} // namespace phpstanturbo

zv::Val pt_subtracted_mixed_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::SubtractedMixedRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_subtracted_mixed_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SubtractedMixedRemoveRule");
	ptdecl::SubtractedMixedRemoveRule::declareClass(cls);
	ptdecl::SubtractedMixedRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::SubtractedMixedRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_subtracted_mixed_remove_rule);
}
