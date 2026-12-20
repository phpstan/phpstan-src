/*
 * PHPStanTurbo\MixedUnionRemoveRule — native implementation of
 * PHPStan\Type\Combinator\MixedUnionRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * UnionRemoveRule. The native TypeCombinator runs the body directly
 * (pt_mixed_union_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/MixedUnionRemoveRule.h"

namespace sigs = ptdecl::MixedUnionRemoveRule::sig;

zend_class_entry *pt_ce_mixed_union_remove_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\MixedUnionRemoveRule. */
class MixedUnionRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		if (!isInstance(fromType, pt_ce_mixed_type)) {
			return zv::Val::null();
		}
		int isTemplate = isInstanceMap(fromType, PT_CLASS_TEMPLATE_TYPE);
		if (UNEXPECTED(isTemplate < 0)) return zv::Val();
		if (isTemplate) {
			return zv::Val::null();
		}

		zv::Val subtractedType = pt_type_op(Z_OBJ_P(fromType), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		bool hasSubtracted = Z_TYPE_P(subtractedType.raw()) != IS_NULL;
		zv::Val members = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_TYPES, 0, NULL);
		if (UNEXPECTED(members.isUndef())) return zv::Val();
		TypeList remainingTypes;
		for (zv::ArrayEntry entry : zv::ArrRef(members.raw())) {
			zval *member = entry.value().deref().raw();
			if (hasSubtracted) {
				zend_long holds = isSuperTypeOfValue(subtractedType.raw(), member);
				if (UNEXPECTED(holds < 0)) return zv::Val();
				if (holds == PT_TRI_YES) continue;
			}
			remainingTypes.push_back(zv::Val::copyOf(zv::Ref(member)));
		}

		if (remainingTypes.empty()) {
			return zv::Val::copyOf(zv::Ref(fromType));
		}

		zv::Val removed;
		if (remainingTypes.size() == 1) {
			removed = std::move(remainingTypes[0]);
		} else {
			zv::Arr remaining = arrayOfList(remainingTypes);
			zval unionType;
			if (UNEXPECTED(!pt_union_type_new(&unionType, remaining.raw()))) return zv::Val();
			removed = zv::Val::adopt(unionType);
		}
		return pt_type_call(Z_OBJ_P(fromType), PT_LC("subtract"), 1, removed.raw());
	}
};

} // namespace phpstanturbo

zv::Val pt_mixed_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::MixedUnionRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_mixed_union_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\MixedUnionRemoveRule");
	ptdecl::MixedUnionRemoveRule::declareClass(cls);
	ptdecl::MixedUnionRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::MixedUnionRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_mixed_union_remove_rule);
}
