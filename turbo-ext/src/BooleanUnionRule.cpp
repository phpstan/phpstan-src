/*
 * PHPStanTurbo\BooleanUnionRule — native implementation of
 * PHPStan\Type\Combinator\BooleanUnionRule.
 *
 * Declared as PHPStan\Type\Combinator\BooleanUnionRule itself at
 * activation: final, implementing UnionRule, no state.
 */

#include "UnionRules.h"
#include "generated/BooleanUnionRule.h"

namespace sigs = ptdecl::BooleanUnionRule::sig;

zend_class_entry *pt_ce_boolean_union_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\BooleanUnionRule. */
class BooleanUnionRule
{
public:
	static constexpr zend_long kindMask = PT_BOOLEAN_UNION_RULE_TRAITS.kindMask;

	static zv::Val apply(zval *types, zval *normalizedGroups)
	{
		(void) normalizedGroups;
		std::vector<zval *> members;
		if (UNEXPECTED(!unionrules::borrowObjects(types, members))) return zv::Val();

		constexpr size_t none = (size_t) -1;
		size_t trueIndex = none;
		size_t falseIndex = none;
		for (size_t i = 0; i < members.size(); i++) {
			zval *type = members[i];
			zend_long kind = unionrules::kindMask(type);
			if (UNEXPECTED(kind < 0)) return zv::Val();
			if ((kind & ~PT_KIND_BOOL) != 0) continue;
			int isBoolean = unionrules::isYes(type, PT_OP_IS_BOOLEAN);
			if (UNEXPECTED(isBoolean < 0)) return zv::Val();
			if (!isBoolean) continue;
			int isConstant = unionrules::isYes(type, PT_OP_IS_CONSTANT_SCALAR_VALUE);
			if (UNEXPECTED(isConstant < 0)) return zv::Val();
			if (!isConstant) continue;
			int hasTemplate = unionrules::hasTemplateOrLateResolvableType(type);
			if (UNEXPECTED(hasTemplate < 0)) return zv::Val();
			if (hasTemplate) continue;

			zend_long isTrue = pt_type_call_trinary(Z_OBJ_P(type), PT_LC("istrue"), 0, NULL);
			if (UNEXPECTED(isTrue < 0)) return zv::Val();
			if (isTrue == PT_TRI_YES) {
				trueIndex = i;
				continue;
			}
			zend_long isFalse = pt_type_call_trinary(Z_OBJ_P(type), PT_LC("isfalse"), 0, NULL);
			if (UNEXPECTED(isFalse < 0)) return zv::Val();
			if (isFalse == PT_TRI_YES) falseIndex = i;
		}
		if (trueIndex == none || falseIndex == none) return zv::Val::copyOf(zv::Ref(types));

		size_t firstIndex = trueIndex < falseIndex ? trueIndex : falseIndex;
		zv::Arr result = zv::Arr::create((uint32_t) members.size());
		for (size_t i = 0; i < members.size(); i++) {
			if (i == firstIndex) {
				zval boolean;
				if (UNEXPECTED(!pt_boolean_type_new(&boolean))) return zv::Val();
				result.push(zv::Val::adopt(boolean));
				continue;
			}
			if (i == trueIndex || i == falseIndex) continue;
			result.push(zv::Ref(members[i]));
		}

		return zv::Val(std::move(result));
	}
};

} // namespace phpstanturbo

using phpstanturbo::BooleanUnionRule;

zv::Val pt_boolean_union_rule_apply(zval *types, zval *normalizedGroups)
{
	return BooleanUnionRule::apply(types, normalizedGroups);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_boolean_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\BooleanUnionRule");
	ptdecl::BooleanUnionRule::declareClass(cls);
	ptdecl::BooleanUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_BOOLEAN_UNION_RULE_TRAITS.kindMask);
	});
	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_BOOLEAN_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});
	cls.method<&BooleanUnionRule::apply, zp::Arr, zp::Arr>(sigs::apply);

	cls.shadow(&pt_ce_boolean_union_rule);
}

/* }}} */
