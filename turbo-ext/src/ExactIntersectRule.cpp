/*
 * PHPStanTurbo\ExactIntersectRule — native implementation of
 * PHPStan\Type\Combinator\ExactIntersectRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * IntersectRule. The native TypeCombinator runs the body directly
 * (pt_exact_intersect_rule_apply(), CombinatorRules.h); apply() converts
 * the PHP list for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/ExactIntersectRule.h"

namespace sigs = ptdecl::ExactIntersectRule::sig;

zend_class_entry *pt_ce_exact_intersect_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\ExactIntersectRule. */
class ExactIntersectRule
{
public:
	/* false = pending exception */
	[[nodiscard]] static bool apply(TypeList &types)
	{
		size_t count = types.size();
		for (size_t i = 0; i < count; i++) {
			bool restart = false;
			for (size_t j = i + 1; j < count; j++) {
				zend_long iKinds = pt_type_kind_mask(Z_OBJ_P(types[i].raw()));
				if (UNEXPECTED(iKinds < 0)) return false;
				zend_long jKinds = pt_type_kind_mask(Z_OBJ_P(types[j].raw()));
				if (UNEXPECTED(jKinds < 0)) return false;
				if (pt_type_kinds_disjoint(iKinds, jKinds)) {
					zv::Val never = newNeverType();
					if (UNEXPECTED(never.isUndef())) return false;
					types.clear();
					types.push_back(std::move(never));
					return true;
				}

				zv::Val merged = pt_type_call(Z_OBJ_P(types[j].raw()), PT_LC("tryintersect"), 1, types[i].raw());
				if (UNEXPECTED(merged.isUndef())) return false;
				if (Z_TYPE_P(merged.raw()) == IS_NULL) {
					merged = pt_type_call(Z_OBJ_P(types[i].raw()), PT_LC("tryintersect"), 1, types[j].raw());
					if (UNEXPECTED(merged.isUndef())) return false;
				}
				if (Z_TYPE_P(merged.raw()) == IS_OBJECT && Z_OBJ_P(merged.raw()) == Z_OBJ_P(types[i].raw())) {
					/* the member at $i holds the other one, and the members
					 * before $j were already paired with it */
					types.erase(types.begin() + (ptrdiff_t) j);
					j--;
					count--;
					continue;
				}
				if (Z_TYPE_P(merged.raw()) != IS_NULL) {
					types.erase(types.begin() + (ptrdiff_t) j);
					TypeList members;
					if (!members_(merged, members)) return false;
					types.erase(types.begin() + (ptrdiff_t) i);
					types.insert(types.begin() + (ptrdiff_t) i, std::make_move_iterator(members.begin()), std::make_move_iterator(members.end()));
					count = types.size();
					restart = true;
					break;
				}
			}
			if (restart) {
				/* $i--; continue 2; — the loop's $i++ brings it back to $i */
				i--;
			}
		}

		return true;
	}

private:
	/* $type instanceof IntersectionType && !$type instanceof TemplateType ?
	 * $type->getTypes() : [$type]; false = pending exception */
	[[nodiscard]] static bool members_(zv::Val &type, TypeList &out)
	{
		if (isInstance(type.raw(), pt_ce_intersection_type)) {
			int isTemplate = isInstanceMap(type.raw(), PT_CLASS_TEMPLATE_TYPE);
			if (UNEXPECTED(isTemplate < 0)) return false;
			if (!isTemplate) {
				zv::Val innerTypes = pt_type_op(Z_OBJ_P(type.raw()), PT_OP_GET_TYPES, 0, NULL);
				if (UNEXPECTED(innerTypes.isUndef())) return false;
				listFromArray(innerTypes.raw(), out);
				return true;
			}
		}

		out.push_back(std::move(type));
		return true;
	}
};

} // namespace phpstanturbo

bool pt_exact_intersect_rule_apply(phpstanturbo::TypeList &types)
{
	return phpstanturbo::ExactIntersectRule::apply(types);
}

PT_MINIT_REGISTRATION(pt_register_exact_intersect_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\ExactIntersectRule");
	ptdecl::ExactIntersectRule::declareClass(cls);
	ptdecl::ExactIntersectRule::declareProperties(cls);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::TypeList list;
		phpstanturbo::listFromArray(types, list);
		if (UNEXPECTED(!phpstanturbo::ExactIntersectRule::apply(list))) RETURN_THROWS();
		PT_RETURN_VAL(zv::Val(phpstanturbo::arrayOfList(list)));
	});

	cls.shadow(&pt_ce_exact_intersect_rule);
}
