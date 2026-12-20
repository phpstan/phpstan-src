/*
 * PHPStanTurbo\OffsetValueLimitIntersectRule — native implementation of
 * PHPStan\Type\Combinator\OffsetValueLimitIntersectRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * IntersectRule, with the twin's private HAS_OFFSET_VALUE_TYPES_LIMIT. The
 * native TypeCombinator runs the body directly
 * (pt_offset_value_limit_intersect_rule_apply(), CombinatorRules.h);
 * apply() converts the PHP list for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/OffsetValueLimitIntersectRule.h"

namespace sigs = ptdecl::OffsetValueLimitIntersectRule::sig;

zend_class_entry *pt_ce_offset_value_limit_intersect_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\OffsetValueLimitIntersectRule. */
class OffsetValueLimitIntersectRule
{
public:
	static constexpr zend_long HAS_OFFSET_VALUE_TYPES_LIMIT = 32;

	/* false = pending exception */
	[[nodiscard]] static bool apply(TypeList &types)
	{
		size_t offsetValues = 0;
		for (zv::Val &type : types) {
			if (isInstance(type.raw(), pt_ce_has_offset_value_type)) {
				offsetValues++;
			}
		}
		if ((zend_long) offsetValues <= HAS_OFFSET_VALUE_TYPES_LIMIT) {
			return true;
		}

		TypeList others;
		others.reserve(types.size() - offsetValues + 1);
		for (zv::Val &type : types) {
			if (isInstance(type.raw(), pt_ce_has_offset_value_type)) continue;
			others.push_back(std::move(type));
		}
		zval oversized;
		if (UNEXPECTED(!pt_oversized_array_type_new(&oversized))) return false;
		others.push_back(zv::Val::adopt(oversized));
		types = std::move(others);
		return true;
	}
};

} // namespace phpstanturbo

bool pt_offset_value_limit_intersect_rule_apply(phpstanturbo::TypeList &types)
{
	return phpstanturbo::OffsetValueLimitIntersectRule::apply(types);
}

PT_MINIT_REGISTRATION(pt_register_offset_value_limit_intersect_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\OffsetValueLimitIntersectRule");
	ptdecl::OffsetValueLimitIntersectRule::declareClass(cls);
	ptdecl::OffsetValueLimitIntersectRule::declareProperties(cls);
	cls.privateClassConstantLong("HAS_OFFSET_VALUE_TYPES_LIMIT", phpstanturbo::OffsetValueLimitIntersectRule::HAS_OFFSET_VALUE_TYPES_LIMIT);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::TypeList list;
		phpstanturbo::listFromArray(types, list);
		if (UNEXPECTED(!phpstanturbo::OffsetValueLimitIntersectRule::apply(list))) RETURN_THROWS();
		PT_RETURN_VAL(zv::Val(phpstanturbo::arrayOfList(list)));
	});

	cls.shadow(&pt_ce_offset_value_limit_intersect_rule);
}
