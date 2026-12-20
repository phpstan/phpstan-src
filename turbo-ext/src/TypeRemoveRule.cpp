/*
 * PHPStanTurbo\TypeRemoveRule — native implementation of
 * PHPStan\Type\Combinator\TypeRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * RemoveRule. The native TypeCombinator runs the body directly
 * (pt_type_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/TypeRemoveRule.h"

namespace sigs = ptdecl::TypeRemoveRule::sig;

zend_class_entry *pt_ce_type_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\TypeRemoveRule. */
class TypeRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		return pt_type_call(Z_OBJ_P(fromType), PT_LC("tryremove"), 1, typeToRemove);
	}
};

} // namespace phpstanturbo

zv::Val pt_type_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::TypeRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_type_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\TypeRemoveRule");
	ptdecl::TypeRemoveRule::declareClass(cls);
	ptdecl::TypeRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::TypeRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_type_remove_rule);
}
