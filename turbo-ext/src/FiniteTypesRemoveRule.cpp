/*
 * PHPStanTurbo\FiniteTypesRemoveRule — native implementation of
 * PHPStan\Type\Combinator\FiniteTypesRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * RemoveRule. The native TypeCombinator runs the body directly
 * (pt_finite_types_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/FiniteTypesRemoveRule.h"

namespace sigs = ptdecl::FiniteTypesRemoveRule::sig;

zend_class_entry *pt_ce_finite_types_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\FiniteTypesRemoveRule. */
class FiniteTypesRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		zv::Val fromFiniteTypes = pt_type_call(Z_OBJ_P(fromType), PT_LC("getfinitetypes"), 0, NULL);
		if (UNEXPECTED(fromFiniteTypes.isUndef())) return zv::Val();
		uint32_t fromCount = zend_hash_num_elements(Z_ARRVAL_P(fromFiniteTypes.raw()));
		if (fromCount == 0) {
			return zv::Val::null();
		}
		zv::Val finiteTypesToRemove = pt_type_call(Z_OBJ_P(typeToRemove), PT_LC("getfinitetypes"), 0, NULL);
		if (UNEXPECTED(finiteTypesToRemove.isUndef())) return zv::Val();
		uint32_t removeCount = zend_hash_num_elements(Z_ARRVAL_P(finiteTypesToRemove.raw()));
		if (removeCount == 0) {
			return zv::Val::null();
		}

		/* a template of several values stands for an unknown part of them, not for all of them */
		if (removeCount > 1) {
			int isTemplate = isInstanceMap(typeToRemove, PT_CLASS_TEMPLATE_TYPE);
			if (UNEXPECTED(isTemplate < 0)) return zv::Val();
			if (isTemplate) {
				return zv::Val::null();
			}
		}

		TypeList result;
		for (zv::ArrayEntry entry : zv::ArrRef(fromFiniteTypes.raw())) {
			zval *finiteType = entry.value().deref().raw();
			bool removed = false;
			for (zv::ArrayEntry removeEntry : zv::ArrRef(finiteTypesToRemove.raw())) {
				int equal = typeEquals(finiteType, removeEntry.value().deref().raw());
				if (UNEXPECTED(equal < 0)) return zv::Val();
				if (equal) {
					removed = true;
					break;
				}
			}
			if (removed) continue;

			result.push_back(zv::Val::copyOf(zv::Ref(finiteType)));
		}

		if (result.size() == fromCount) {
			return zv::Val::copyOf(zv::Ref(fromType));
		}
		if (result.empty()) {
			return newNeverType();
		}
		if (result.size() == 1) {
			return std::move(result[0]);
		}

		zv::Arr members = arrayOfList(result);
		zval unionType;
		if (UNEXPECTED(!pt_union_type_new(&unionType, members.raw()))) return zv::Val();
		return zv::Val::adopt(unionType);
	}
};

} // namespace phpstanturbo

zv::Val pt_finite_types_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::FiniteTypesRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_finite_types_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\FiniteTypesRemoveRule");
	ptdecl::FiniteTypesRemoveRule::declareClass(cls);
	ptdecl::FiniteTypesRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::FiniteTypesRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_finite_types_remove_rule);
}
