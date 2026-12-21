/*
 * PHPStanTurbo\IterableUnionRule — native implementation of
 * PHPStan\Type\Combinator\IterableUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * iterableUnionRuleApply() in ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/IterableUnionRule.h"

namespace sigs = ptdecl::IterableUnionRule::sig;

static zend_class_entry *pt_ce_iterable_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\IterableUnionRule. */
class IterableUnionRule
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices iterables;
		for (uint32_t i = 0; i < types.size(); i++) {
			if (!instanceOf(types[i].raw(), pt_ce_iterable_type)) continue;
			iterables.push_back(i);
		}
		if (iterables.size() < 2) return APPLIED_UNCHANGED;

		TypeList keyTypes;
		TypeList valueTypes;
		for (uint32_t i : iterables) {
			zv::Val keyType = op(types[i].raw(), PT_OP_GET_ITERABLE_KEY_TYPE);
			if (UNEXPECTED(keyType.isUndef())) return APPLIED_FAILED;
			keyTypes.push_back(std::move(keyType));
			zv::Val valueType = op(types[i].raw(), PT_OP_GET_ITERABLE_VALUE_TYPE);
			if (UNEXPECTED(valueType.isUndef())) return APPLIED_FAILED;
			valueTypes.push_back(std::move(valueType));
		}
		zv::Val keyType = combinatorUnion(keyTypes);
		if (UNEXPECTED(keyType.isUndef())) return APPLIED_FAILED;
		zv::Val valueType = combinatorUnion(valueTypes);
		if (UNEXPECTED(valueType.isUndef())) return APPLIED_FAILED;
		zval created;
		if (UNEXPECTED(!pt_iterable_type_new(&created, keyType.raw(), valueType.raw()))) return APPLIED_FAILED;
		zv::Val merged = zv::Val::adopt(created);

		TypeList result;
		result.reserve(types.size() - iterables.size() + 1);
		bool placed = false;
		size_t next = 0;
		for (uint32_t i = 0; i < types.size(); i++) {
			bool isIterable = next < iterables.size() && iterables[next] == i;
			if (!isIterable) {
				result.push_back(copyOf(types[i].raw()));
				continue;
			}
			next++;
			if (placed) continue;
			result.push_back(copyOf(merged.raw()));
			placed = true;
		}

		out = std::move(result);
		return APPLIED_CHANGED;
	}
};

Applied iterableUnionRuleApply(TypeList &types, TypeList &out)
{
	return IterableUnionRule::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_iterable_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\IterableUnionRule");
	ptdecl::IterableUnionRule::declareClass(cls);
	ptdecl::IterableUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_ITERABLE_UNION_RULE_TRAITS.kindMask);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_ITERABLE_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::iterableUnionRuleApply, return_value);
	});

	cls.shadow(&pt_ce_iterable_union_rule);
}

/* }}} */
