/*
 * PHPStanTurbo\NumberUnionRule — native implementation of
 * PHPStan\Type\Combinator\NumberUnionRule.
 *
 * Declared as PHPStan\Type\Combinator\NumberUnionRule itself at activation:
 * final, implementing UnionRule, no state. The NumberSets of the members are
 * read once and handed to ScalarUnion's native body as they are.
 */

#include "UnionRules.h"
#include "generated/NumberUnionRule.h"

#include <cmath>

namespace sigs = ptdecl::NumberUnionRule::sig;

zend_class_entry *pt_ce_number_union_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\NumberUnionRule. */
class NumberUnionRule
{
public:
	static constexpr zend_long kindMask = PT_NUMBER_UNION_RULE_TRAITS.kindMask;

	static zv::Val apply(zval *types, zval *normalizedGroups)
	{
		(void) normalizedGroups;
		std::vector<zval *> members;
		if (UNEXPECTED(!unionrules::borrowObjects(types, members))) return zv::Val();

		/* the candidates: index and kind mask */
		std::vector<std::pair<size_t, zend_long>> candidates;
		for (size_t i = 0; i < members.size(); i++) {
			zend_long kind = unionrules::kindMask(members[i]);
			if (UNEXPECTED(kind < 0)) return zv::Val();
			if ((kind & ~kindMask) != 0) continue;
			candidates.emplace_back(i, kind);
		}
		if (candidates.size() < 2) return zv::Val::copyOf(zv::Ref(types));

		std::vector<pt_number_member> numberTypes;
		/* the index and the kind mask of each of numberTypes */
		std::vector<std::pair<size_t, zend_long>> numberIndices;
		for (const auto &[i, kind] : candidates) {
			zv::Val numbers = unionrules::exactNumberSet(members[i]);
			if (UNEXPECTED(numbers.isUndef())) return zv::Val();
			if (Z_TYPE_P(numbers.raw()) != IS_OBJECT) continue;
			numberTypes.push_back({ members[i], {} });
			if (UNEXPECTED(!pt_number_set_read(Z_OBJ_P(numbers.raw()), numberTypes.back().numbers))) return zv::Val();
			numberIndices.emplace_back(i, kind);
		}
		if (numberTypes.size() < 2) return zv::Val::copyOf(zv::Ref(types));

		std::vector<bool> absorbed;
		if (findAbsorbed(numberTypes, numberIndices, members.size(), absorbed)) {
			zv::Arr result = zv::Arr::create((uint32_t) members.size());
			for (size_t i = 0; i < members.size(); i++) {
				if (absorbed[i]) continue;
				result.push(zv::Ref(members[i]));
			}
			return zv::Val(std::move(result));
		}

		size_t firstIndex = numberIndices[0].first;
		std::vector<zv::Val> ranges;
		std::vector<zval *> constants;
		if (UNEXPECTED(!pt_scalar_union_union_numbers(numberTypes, ranges, constants))) return zv::Val();

		std::vector<bool> isNumber(members.size(), false);
		for (const auto &numberIndex : numberIndices) {
			isNumber[numberIndex.first] = true;
		}
		zv::Arr result = zv::Arr::create((uint32_t) (members.size() + ranges.size() + constants.size()));
		for (size_t i = 0; i < members.size(); i++) {
			if (i == firstIndex) {
				for (zv::Val &range : ranges) {
					result.push(std::move(range));
				}
				for (zval *constant : constants) {
					result.push(zv::Ref(constant));
				}
				continue;
			}
			if (isNumber[i]) continue;
			result.push(zv::Ref(members[i]));
		}

		return zv::Val(std::move(result));
	}

private:
	/* findAbsorbed(): the members a member holding every number of its kind
	 * holds — when no more than one member of each kind is left besides —
	 * marked in `absorbed` by member index; false for the twin's null */
	static bool findAbsorbed(const std::vector<pt_number_member> &numberTypes, const std::vector<std::pair<size_t, zend_long>> &indices, size_t count, std::vector<bool> &absorbed)
	{
		constexpr size_t none = (size_t) -1;
		size_t wholeInt = none;
		size_t wholeFloat = none;
		for (size_t n = 0; n < numberTypes.size(); n++) {
			const NumberSetData &numbers = numberTypes[n].numbers;
			size_t i = indices[n].first;
			zend_long kind = indices[n].second;
			if (kind == PT_KIND_INT) {
				if (wholeInt == none && numbers.integerIntervals.size() == 1 && numbers.integerIntervals[0].min.isNull && numbers.integerIntervals[0].max.isNull) {
					wholeInt = i;
				}
			} else if (kind == PT_KIND_FLOAT) {
				if (wholeFloat == none && numbers.nan && numbers.floatIntervals.size() == 1 && numbers.floatIntervals[0].min == -HUGE_VAL && numbers.floatIntervals[0].max == HUGE_VAL) {
					wholeFloat = i;
				}
			} else {
				return false;
			}
		}
		if (wholeInt == none && wholeFloat == none) return false;

		absorbed.assign(count, false);
		size_t leftInt = 0;
		size_t leftFloat = 0;
		for (const auto &[i, kind] : indices) {
			size_t whole = kind == PT_KIND_INT ? wholeInt : wholeFloat;
			if (whole != none && whole != i) {
				absorbed[i] = true;
				continue;
			}
			if (kind == PT_KIND_INT) {
				leftInt++;
			} else {
				leftFloat++;
			}
		}
		return leftInt <= 1 && leftFloat <= 1;
	}
};

} // namespace phpstanturbo

using phpstanturbo::NumberUnionRule;

zv::Val pt_number_union_rule_apply(zval *types, zval *normalizedGroups)
{
	return NumberUnionRule::apply(types, normalizedGroups);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_number_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\NumberUnionRule");
	ptdecl::NumberUnionRule::declareClass(cls);
	ptdecl::NumberUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_NUMBER_UNION_RULE_TRAITS.kindMask);
	});
	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_NUMBER_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});
	cls.method<&NumberUnionRule::apply, zp::Arr, zp::Arr>(sigs::apply);

	cls.shadow(&pt_ce_number_union_rule);
}

/* }}} */
