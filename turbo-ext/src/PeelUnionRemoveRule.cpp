/*
 * PHPStanTurbo\PeelUnionRemoveRule — native implementation of
 * PHPStan\Type\Combinator\PeelUnionRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * UnionRemoveRule. The native TypeCombinator runs the body directly
 * (pt_peel_union_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/PeelUnionRemoveRule.h"

namespace sigs = ptdecl::PeelUnionRemoveRule::sig;

zend_class_entry *pt_ce_peel_union_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\PeelUnionRemoveRule. */
class PeelUnionRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		zv::Val members = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_TYPES, 0, NULL);
		if (UNEXPECTED(members.isUndef())) return zv::Val();
		zv::Val result = zv::Val::copyOf(zv::Ref(fromType));
		for (zv::ArrayEntry entry : zv::ArrRef(members.raw())) {
			result = pt_type_combinator_remove(result.raw(), entry.value().deref().raw());
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			if (isInstance(result.raw(), pt_ce_never_type)) {
				/* there is nothing left to remove from */
				break;
			}
		}

		return result;
	}
};

} // namespace phpstanturbo

zv::Val pt_peel_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::PeelUnionRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_peel_union_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\PeelUnionRemoveRule");
	ptdecl::PeelUnionRemoveRule::declareClass(cls);
	ptdecl::PeelUnionRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::PeelUnionRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_peel_union_remove_rule);
}
