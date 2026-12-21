/*
 * PHPStanTurbo\ShapeUnionRule — native implementation of
 * PHPStan\Type\Combinator\ShapeUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * shapeUnionRuleApply() in ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/ShapeUnionRule.h"

namespace sigs = ptdecl::ShapeUnionRule::sig;

static zend_class_entry *pt_ce_shape_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\ShapeUnionRule. */
class ShapeUnionRule
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices arrays, dropped;
		if (UNEXPECTED(!getMergeableArrays(types, arrays, dropped))) return APPLIED_FAILED;
		/* the general arrays stay members of their own */
		Indices shapes;
		for (uint32_t i : arrays) {
			zv::Val constantArrays = getConstantArrays(types[i].raw());
			if (UNEXPECTED(constantArrays.isUndef())) return APPLIED_FAILED;
			if (countOf(constantArrays) == 0) continue;
			shapes.push_back(i);
		}
		if (shapes.empty()) return APPLIED_UNCHANGED;

		/* one array, already normalized as every operand is, has nothing to merge with */
		if (shapes.size() == 1 && dropped.empty()) return APPLIED_UNCHANGED;
		TypeList arrayList;
		arrayList.reserve(shapes.size());
		for (uint32_t i : shapes) {
			arrayList.push_back(copyOf(types[i].raw()));
		}
		TypeList accessoryTypes;
		if (UNEXPECTED(!getCommonAccessoryTypes(arrayList, accessoryTypes))) return APPLIED_FAILED;
		TypeList result;
		if (arrayList.size() == 1) {
			zv::Val intersected = combinatorIntersect(arrayList[0].raw(), accessoryTypes);
			if (UNEXPECTED(intersected.isUndef())) return APPLIED_FAILED;
			result.push_back(std::move(intersected));
		} else {
			TypeList reduced;
			if (UNEXPECTED(!reduceShapes(arrayList, reduced))) return APPLIED_FAILED;
			result.reserve(reduced.size());
			for (zv::Val &shape : reduced) {
				zv::Val withAccessories = withAccessoryTypes(shape.raw(), accessoryTypes);
				if (UNEXPECTED(withAccessories.isUndef())) return APPLIED_FAILED;
				result.push_back(std::move(withAccessories));
			}
		}

		std::vector<bool> replaced(types.size(), false);
		for (uint32_t i : shapes) {
			replaced[i] = true;
		}
		for (uint32_t i : dropped) {
			replaced[i] = true;
		}
		out = replaceArrayMembers(types, replaced, result);
		return APPLIED_CHANGED;
	}
};

Applied shapeUnionRuleApply(TypeList &types, TypeList &out)
{
	return ShapeUnionRule::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_shape_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\ShapeUnionRule");
	ptdecl::ShapeUnionRule::declareClass(cls);
	ptdecl::ShapeUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_SHAPE_UNION_RULE_TRAITS.kindMask);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_SHAPE_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::shapeUnionRuleApply, return_value);
	});

	cls.shadow(&pt_ce_shape_union_rule);
}

/* }}} */
