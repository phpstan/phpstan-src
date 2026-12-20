/*
 * PHPStanTurbo\SubsumptionIntersectRule — native implementation of
 * PHPStan\Type\Combinator\SubsumptionIntersectRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * IntersectRule. The native TypeCombinator runs the body directly
 * (pt_subsumption_intersect_rule_apply(), CombinatorRules.h); apply()
 * converts the PHP list for anyone else holding the rule.
 */

#include "CombinatorRules.h"
#include "generated/SubsumptionIntersectRule.h"

namespace sigs = ptdecl::SubsumptionIntersectRule::sig;

zend_class_entry *pt_ce_subsumption_intersect_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\SubsumptionIntersectRule. */
class SubsumptionIntersectRule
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
					return neverOnly(types, NULL);
				}

				/* an iterable holds a mixed only when the mixed is known to be iterable */
				zv::Val isSuperTypeA = isSuperTypeOf(types[j].raw(), types[i].raw());
				if (UNEXPECTED(isSuperTypeA.isUndef())) return false;
				zend_long a = pt_type_result_trinary(isSuperTypeA.raw());
				if (UNEXPECTED(a < 0)) return false;
				if (a == PT_TRI_YES) {
					types.erase(types.begin() + (ptrdiff_t) j);
					j--;
					count--;
					continue;
				}

				zv::Val isSuperTypeB = isSuperTypeOf(types[i].raw(), types[j].raw());
				if (UNEXPECTED(isSuperTypeB.isUndef())) return false;
				zend_long b = pt_type_result_trinary(isSuperTypeB.raw());
				if (UNEXPECTED(b < 0)) return false;
				if (b == PT_TRI_MAYBE) {
					continue;
				}

				if (b == PT_TRI_YES) {
					types.erase(types.begin() + (ptrdiff_t) i);
					count--;
					restart = true;
					break;
				}

				if (a == PT_TRI_NO) {
					zv::Val reasons = pt_type_call(Z_OBJ_P(isSuperTypeA.raw()), PT_LC("getreasons"), 0, NULL);
					if (UNEXPECTED(reasons.isUndef())) return false;
					zval *reason = Z_TYPE_P(reasons.raw()) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(reasons.raw()), 0) : NULL;
					return neverOnly(types, reason);
				}
			}
			if (restart) {
				/* array_splice($types, $i--, 1); continue 2; */
				i--;
			}
		}

		return true;
	}

private:
	/* $type instanceof IterableType ? $type->isSuperTypeOfMixed($other) :
	 * $type->isSuperTypeOf($other); UNDEF = pending exception */
	static zv::Val isSuperTypeOf(zval *type, zval *other)
	{
		if (isInstance(type, pt_ce_iterable_type)) {
			return pt_type_call(Z_OBJ_P(type), PT_LC("issupertypeofmixed"), 1, other);
		}
		return pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, other);
	}

	/* return [new NeverType(reason: $reason)] ($reason NULL for none, a
	 * reference dereferenced); false = pending exception */
	[[nodiscard]] static bool neverOnly(TypeList &types, zval *reason)
	{
		zval nullReason;
		ZVAL_NULL(&nullReason);
		if (reason != NULL) {
			ZVAL_DEREF(reason);
		}
		zv::Val never = newNeverTypeWithReason(reason != NULL ? reason : &nullReason);
		if (UNEXPECTED(never.isUndef())) return false;
		types.clear();
		types.push_back(std::move(never));
		return true;
	}
};

} // namespace phpstanturbo

bool pt_subsumption_intersect_rule_apply(phpstanturbo::TypeList &types)
{
	return phpstanturbo::SubsumptionIntersectRule::apply(types);
}

PT_MINIT_REGISTRATION(pt_register_subsumption_intersect_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SubsumptionIntersectRule");
	ptdecl::SubsumptionIntersectRule::declareClass(cls);
	ptdecl::SubsumptionIntersectRule::declareProperties(cls);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::TypeList list;
		phpstanturbo::listFromArray(types, list);
		if (UNEXPECTED(!phpstanturbo::SubsumptionIntersectRule::apply(list))) RETURN_THROWS();
		PT_RETURN_VAL(zv::Val(phpstanturbo::arrayOfList(list)));
	});

	cls.shadow(&pt_ce_subsumption_intersect_rule);
}
