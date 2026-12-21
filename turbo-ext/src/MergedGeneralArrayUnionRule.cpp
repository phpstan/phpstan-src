/*
 * PHPStanTurbo\MergedGeneralArrayUnionRule — native implementation of
 * PHPStan\Type\Combinator\MergedGeneralArrayUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * mergedGeneralArrayUnionRuleApply() in ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/MergedGeneralArrayUnionRule.h"

namespace sigs = ptdecl::MergedGeneralArrayUnionRule::sig;

static zend_class_entry *pt_ce_merged_general_array_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\MergedGeneralArrayUnionRule. */
class MergedGeneralArrayUnionRule
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices arrays, dropped;
		if (UNEXPECTED(!getMergeableArrays(types, arrays, dropped))) return APPLIED_FAILED;
		if (arrays.size() < 2) return APPLIED_UNCHANGED;

		for (uint32_t i : arrays) {
			zv::Val constantArrays = getConstantArrays(types[i].raw());
			if (UNEXPECTED(constantArrays.isUndef())) return APPLIED_FAILED;
			if (countOf(constantArrays) != 0) continue;

			TypeList arrayList;
			arrayList.reserve(arrays.size());
			for (uint32_t j : arrays) {
				arrayList.push_back(copyOf(types[j].raw()));
			}
			zv::Val merged = mergeIntoGeneralArray(arrayList, false);
			if (UNEXPECTED(merged.isUndef())) return APPLIED_FAILED;
			TypeList result;
			result.push_back(std::move(merged));
			std::vector<bool> replaced(types.size(), false);
			for (uint32_t j : arrays) {
				replaced[j] = true;
			}
			for (uint32_t j : dropped) {
				replaced[j] = true;
			}
			out = replaceArrayMembers(types, replaced, result);
			return APPLIED_CHANGED;
		}

		return APPLIED_UNCHANGED;
	}
};

Applied mergedGeneralArrayUnionRuleApply(TypeList &types, TypeList &out)
{
	return MergedGeneralArrayUnionRule::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_merged_general_array_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\MergedGeneralArrayUnionRule");
	ptdecl::MergedGeneralArrayUnionRule::declareClass(cls);
	ptdecl::MergedGeneralArrayUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_MERGED_GENERAL_ARRAY_UNION_RULE_TRAITS.kindMask);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_MERGED_GENERAL_ARRAY_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::mergedGeneralArrayUnionRuleApply, return_value);
	});

	cls.shadow(&pt_ce_merged_general_array_union_rule);
}

/* }}} */
