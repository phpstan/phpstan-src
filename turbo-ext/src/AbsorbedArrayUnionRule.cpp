/*
 * PHPStanTurbo\AbsorbedArrayUnionRule — native implementation of
 * PHPStan\Type\Combinator\AbsorbedArrayUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * absorbedArrayUnionRuleApply() in ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/AbsorbedArrayUnionRule.h"

namespace sigs = ptdecl::AbsorbedArrayUnionRule::sig;

static zend_class_entry *pt_ce_absorbed_array_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\AbsorbedArrayUnionRule. */
class AbsorbedArrayUnionRule
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices arrays;
		if (UNEXPECTED(!getArrayMembers(types, arrays))) return APPLIED_FAILED;
		if (arrays.empty() || arrays.size() == types.size()) return APPLIED_UNCHANGED;

		std::vector<bool> isArrayMember(types.size(), false);
		for (uint32_t i : arrays) {
			isArrayMember[i] = true;
		}
		std::vector<zval *> holders;
		for (uint32_t i = 0; i < types.size(); i++) {
			if (isArrayMember[i]) continue;
			int singleValue = singleValueUnionRuleIsSingleValue(types[i].raw());
			if (UNEXPECTED(singleValue < 0)) return APPLIED_FAILED;
			if (singleValue) continue;
			holders.push_back(types[i].raw());
		}

		std::vector<bool> removed(types.size(), false);
		bool anyRemoved = false;
		for (uint32_t i : arrays) {
			zval *array = types[i].raw();
			for (zval *holder : holders) {
				zend_long holderMask = kindMask(holder);
				if (UNEXPECTED(holderMask < 0)) return APPLIED_FAILED;
				zend_long arrayMask = kindMask(array);
				if (UNEXPECTED(arrayMask < 0)) return APPLIED_FAILED;
				if (pt_type_kinds_disjoint(holderMask, arrayMask)) continue;
				int holds = isSuperTypeYes(holder, array);
				if (UNEXPECTED(holds < 0)) return APPLIED_FAILED;
				if (!holds) continue;
				removed[i] = true;
				anyRemoved = true;
				break;
			}
		}

		/* array_values($types): the same list when nothing was dropped */
		if (!anyRemoved) return APPLIED_UNCHANGED;
		TypeList none;
		out = replaceArrayMembers(types, removed, none);
		return APPLIED_CHANGED;
	}
};

Applied absorbedArrayUnionRuleApply(TypeList &types, TypeList &out)
{
	return AbsorbedArrayUnionRule::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_absorbed_array_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\AbsorbedArrayUnionRule");
	ptdecl::AbsorbedArrayUnionRule::declareClass(cls);
	ptdecl::AbsorbedArrayUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_ABSORBED_ARRAY_UNION_RULE_TRAITS.kindMask);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_ABSORBED_ARRAY_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::absorbedArrayUnionRuleApply, return_value);
	});

	cls.shadow(&pt_ce_absorbed_array_union_rule);
}

/* }}} */
