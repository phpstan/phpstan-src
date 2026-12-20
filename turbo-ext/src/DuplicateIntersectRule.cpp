/*
 * PHPStanTurbo\DuplicateIntersectRule — native implementation of
 * PHPStan\Type\Combinator\DuplicateIntersectRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * IntersectRule, with the twin's `private array $pairRules` slot. The
 * native TypeCombinator runs the body directly with its own pair rules
 * (pt_duplicate_intersect_rule_apply(), CombinatorRules.h); apply() runs
 * the rules the object was constructed with — an ExactIntersectRule or a
 * SubsumptionIntersectRule through its native body, any other rule through
 * its apply().
 */

#include "CombinatorRules.h"
#include "generated/DuplicateIntersectRule.h"

namespace sigs = ptdecl::DuplicateIntersectRule::sig;

zend_class_entry *pt_ce_duplicate_intersect_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\DuplicateIntersectRule. */
class DuplicateIntersectRule
{
public:
	/* false = pending exception */
	[[nodiscard]] static bool apply(TypeList &types, pt_intersect_pair_rules pairRules, void *context)
	{
		size_t count = types.size();
		for (size_t i = 0; i < count; i++) {
			/* the members unset() by the inner loop are UNDEF until
			 * array_values() below */
			for (size_t j = i + 1; j < count; j++) {
				if (types[j].isUndef()) continue;
				zval *a = types[i].raw();
				zval *b = types[j].raw();
				if (Z_OBJCE_P(a) != Z_OBJCE_P(b)) continue;
				int equal = typeEquals(a, b);
				if (UNEXPECTED(equal < 0)) return false;
				if (!equal) continue;

				if (Z_OBJ_P(a) == Z_OBJ_P(b)) {
					types[j] = zv::Val();
					continue;
				}

				TypeList pair;
				pair.push_back(zv::Val::copyOf(zv::Ref(a)));
				pair.push_back(zv::Val::copyOf(zv::Ref(b)));
				if (UNEXPECTED(!pairRules(pair, context))) return false;
				if (pair.size() != 1) continue;

				types[i] = std::move(pair[0]);
				types[j] = zv::Val();
			}
			/* $types = array_values($types); */
			size_t kept = 0;
			for (size_t k = 0; k < types.size(); k++) {
				if (types[k].isUndef()) continue;
				if (kept != k) {
					types[kept] = std::move(types[k]);
				}
				kept++;
			}
			types.resize(kept);
			count = kept;
		}

		return true;
	}

	/* foreach ($this->pairRules as $rule) { $pair = $rule->apply($pair); }
	 * over the object's rules (context: the pairRules array zval) */
	static bool applyPairRules(TypeList &pair, void *context)
	{
		zval *rules = static_cast<zval *>(context);
		for (zv::ArrayEntry entry : zv::ArrRef(rules)) {
			zval *rule = entry.value().deref().raw();
			if (isExactly(rule, pt_ce_exact_intersect_rule)) {
				if (UNEXPECTED(!pt_exact_intersect_rule_apply(pair))) return false;
				continue;
			}
			if (isExactly(rule, pt_ce_subsumption_intersect_rule)) {
				if (UNEXPECTED(!pt_subsumption_intersect_rule_apply(pair))) return false;
				continue;
			}
			if (UNEXPECTED(Z_TYPE_P(rule) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function apply() on %s", zend_zval_value_name(rule));
				return false;
			}
			zv::Arr pairArray = arrayOfList(pair);
			zv::Val applied = pt_type_call(Z_OBJ_P(rule), PT_LC("apply"), 1, pairArray.raw());
			if (UNEXPECTED(applied.isUndef())) return false;
			if (UNEXPECTED(Z_TYPE_P(applied.raw()) != IS_ARRAY)) {
				zend_type_error("%s::apply(): Return value must be of type array, %s returned", ZSTR_VAL(Z_OBJCE_P(rule)->name), zend_zval_value_name(applied.raw()));
				return false;
			}
			pair.clear();
			listFromArray(applied.raw(), pair);
		}
		return true;
	}
};

} // namespace phpstanturbo

bool pt_duplicate_intersect_rule_apply(phpstanturbo::TypeList &types, pt_intersect_pair_rules pairRules, void *context)
{
	return phpstanturbo::DuplicateIntersectRule::apply(types, pairRules, context);
}

PT_MINIT_REGISTRATION(pt_register_duplicate_intersect_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\DuplicateIntersectRule");
	ptdecl::DuplicateIntersectRule::declareClass(cls);
	ptdecl::DuplicateIntersectRule::declareProperties(cls);

	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *pairRules;
		if (!zp::parse<zp::Arr>(execute_data, pairRules)) RETURN_THROWS();
		zv::ObjRef(ZEND_THIS).propAtWrite(ptdecl::DuplicateIntersectRule::slot::pairRules, zv::Val::copyOf(zv::Ref(pairRules)));
		Z_PROP_FLAG_P(OBJ_PROP_NUM(Z_OBJ_P(ZEND_THIS), ptdecl::DuplicateIntersectRule::slot::pairRules)) = 0; /* no longer IS_PROP_UNINIT */
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		zval *pairRules = OBJ_PROP_NUM(Z_OBJ_P(ZEND_THIS), ptdecl::DuplicateIntersectRule::slot::pairRules);
		if (UNEXPECTED(Z_TYPE_P(pairRules) != IS_ARRAY)) {
			zend_throw_error(NULL, "Typed property %s::$pairRules must not be accessed before initialization", ZSTR_VAL(Z_OBJCE_P(ZEND_THIS)->name));
			RETURN_THROWS();
		}
		/* the rules array is held for the call: a rule cannot replace it */
		zv::Val heldRules = zv::Val::copyOf(zv::Ref(pairRules));
		phpstanturbo::TypeList list;
		phpstanturbo::listFromArray(types, list);
		if (UNEXPECTED(!phpstanturbo::DuplicateIntersectRule::apply(list, phpstanturbo::DuplicateIntersectRule::applyPairRules, heldRules.raw()))) RETURN_THROWS();
		PT_RETURN_VAL(zv::Val(phpstanturbo::arrayOfList(list)));
	});

	cls.shadow(&pt_ce_duplicate_intersect_rule);
}
