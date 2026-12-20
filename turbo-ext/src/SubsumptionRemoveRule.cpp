/*
 * PHPStanTurbo\SubsumptionRemoveRule — native implementation of
 * PHPStan\Type\Combinator\SubsumptionRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * RemoveRule. The native TypeCombinator runs the body directly
 * (pt_subsumption_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/SubsumptionRemoveRule.h"

namespace sigs = ptdecl::SubsumptionRemoveRule::sig;

zend_class_entry *pt_ce_subsumption_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\SubsumptionRemoveRule. */
class SubsumptionRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		zend_long isSuperType = isSuperTypeOfValue(typeToRemove, fromType);
		if (UNEXPECTED(isSuperType < 0)) return zv::Val();
		if (isSuperType == PT_TRI_YES) {
			return newNeverType();
		}
		if (isSuperType == PT_TRI_NO) {
			return zv::Val::copyOf(zv::Ref(fromType));
		}

		return zv::Val::null();
	}
};

} // namespace phpstanturbo

zv::Val pt_subsumption_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::SubsumptionRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_subsumption_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SubsumptionRemoveRule");
	ptdecl::SubsumptionRemoveRule::declareClass(cls);
	ptdecl::SubsumptionRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::SubsumptionRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_subsumption_remove_rule);
}
