/*
 * PHPStanTurbo\FoldedShapeUnionRule — native implementation of
 * PHPStan\Type\Combinator\FoldedShapeUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * foldedShapeUnionRuleApply() in ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/FoldedShapeUnionRule.h"

namespace sigs = ptdecl::FoldedShapeUnionRule::sig;

static zend_class_entry *pt_ce_folded_shape_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\FoldedShapeUnionRule. */
class FoldedShapeUnionRule
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices arrays, dropped;
		if (UNEXPECTED(!getMergeableArrays(types, arrays, dropped))) return APPLIED_FAILED;
		if (arrays.empty()) return APPLIED_UNCHANGED;

		TypeList shapes;
		Indices kept;
		for (uint32_t i : arrays) {
			zval *array = types[i].raw();
			zv::Val constantArrays = getConstantArrays(array);
			if (UNEXPECTED(constantArrays.isUndef())) return APPLIED_FAILED;
			/* the general arrays are bounded by GeneralArrayUnionRule */
			if (countOf(constantArrays) == 0) continue;
			kept.push_back(i);
			zend_long isConstantArray = trinaryOp(array, PT_OP_IS_CONSTANT_ARRAY);
			if (UNEXPECTED(isConstantArray < 0)) return APPLIED_FAILED;
			if (isConstantArray != PT_TRI_YES) {
				shapes.push_back(copyOf(array));
				continue;
			}
			for (zv::ArrayEntry entry : zv::ArrRef(constantArrays.raw())) {
				shapes.push_back(copyOf(entry.value().deref().raw()));
			}
		}

		if (shapes.empty()) return APPLIED_UNCHANGED;

		TypeList keptArrays;
		keptArrays.reserve(kept.size());
		for (uint32_t i : kept) {
			keptArrays.push_back(copyOf(types[i].raw()));
		}
		TypeList accessoryTypes;
		if (UNEXPECTED(!getCommonAccessoryTypes(keptArrays, accessoryTypes))) return APPLIED_FAILED;
		TypeList widened;
		if (UNEXPECTED(!widen(shapes, widened))) return APPLIED_FAILED;
		TypeList reduced;
		if (UNEXPECTED(!reduceShapes(widened, reduced))) return APPLIED_FAILED;
		TypeList result;
		result.reserve(reduced.size());
		for (zv::Val &shape : reduced) {
			zv::Val withAccessories = withAccessoryTypes(shape.raw(), accessoryTypes);
			if (UNEXPECTED(withAccessories.isUndef())) return APPLIED_FAILED;
			result.push_back(std::move(withAccessories));
		}

		std::vector<bool> replaced(types.size(), false);
		for (uint32_t i : kept) {
			replaced[i] = true;
		}
		for (uint32_t i : dropped) {
			replaced[i] = true;
		}
		out = replaceArrayMembers(types, replaced, result);
		return APPLIED_CHANGED;
	}
};

Applied foldedShapeUnionRuleApply(TypeList &types, TypeList &out)
{
	return FoldedShapeUnionRule::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_folded_shape_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\FoldedShapeUnionRule");
	ptdecl::FoldedShapeUnionRule::declareClass(cls);
	ptdecl::FoldedShapeUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_FOLDED_SHAPE_UNION_RULE_TRAITS.kindMask);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_FOLDED_SHAPE_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::foldedShapeUnionRuleApply, return_value);
	});

	cls.shadow(&pt_ce_folded_shape_union_rule);
}

/* }}} */
