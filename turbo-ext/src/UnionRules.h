/*
 * The native bodies of the scalar half of TypeCombinator::union() and of the
 * object algebras: ScalarUnion, the union rules NumberUnionRule,
 * StringUnionRule, BooleanUnionRule, SingleValueUnionRule and
 * SubsumptionUnionRule, and SubtractionAlgebra, ObjectAlgebra and
 * GenericObjectAlgebra. Each class is shadowed (one .cpp per class); the
 * entries below are their bodies for the other native code — the native
 * types' tryUnion() / tryIntersect(), and the combinator once it is native —
 * so a caller reaches them without a frame.
 *
 * The zvals are borrowed; a returned zv::Val is owned, UNDEF = pending
 * exception.
 */

#ifndef PHPSTANTURBO_UNIONRULES_H
#define PHPSTANTURBO_UNIONRULES_H

#include "TypeTraits.h"

#include <vector>

/* a member of ScalarUnion::unionNumbers(): the type (borrowed) and its toExactNumberSet() */
struct pt_number_member
{
	zval *type;
	phpstanturbo::NumberSetData numbers;
};

/* each union rule's getKindMask() and mergesConstantScalarValues():
 * constants of its class, which its registration answers and the native
 * TypeCombinator filters its pipeline by */
struct pt_union_rule_traits
{
	zend_long kindMask;
	bool mergesConstantScalarValues;
};
inline constexpr pt_union_rule_traits PT_SINGLE_VALUE_UNION_RULE_TRAITS{PT_KIND_ALL & ~PT_KIND_ARRAY, true};
inline constexpr pt_union_rule_traits PT_NUMBER_UNION_RULE_TRAITS{PT_KIND_INT | PT_KIND_FLOAT, false};
inline constexpr pt_union_rule_traits PT_STRING_UNION_RULE_TRAITS{PT_KIND_STRING, false};
inline constexpr pt_union_rule_traits PT_BOOLEAN_UNION_RULE_TRAITS{PT_KIND_BOOL, true};
inline constexpr pt_union_rule_traits PT_SUBSUMPTION_UNION_RULE_TRAITS{PT_KIND_ALL, false};
inline constexpr pt_union_rule_traits PT_ITERABLE_UNION_RULE_TRAITS{PT_KIND_ARRAY | PT_KIND_OBJECT, true};
inline constexpr pt_union_rule_traits PT_ABSORBED_ARRAY_UNION_RULE_TRAITS{PT_KIND_ARRAY, true};
inline constexpr pt_union_rule_traits PT_SHAPE_UNION_RULE_TRAITS{PT_KIND_ARRAY, true};
inline constexpr pt_union_rule_traits PT_OVERLAPPING_ARRAY_UNION_RULE_TRAITS{PT_KIND_ARRAY, true};
inline constexpr pt_union_rule_traits PT_MERGED_GENERAL_ARRAY_UNION_RULE_TRAITS{PT_KIND_ARRAY, true};
inline constexpr pt_union_rule_traits PT_FOLDED_SHAPE_UNION_RULE_TRAITS{PT_KIND_ARRAY, true};
inline constexpr pt_union_rule_traits PT_GENERAL_ARRAY_UNION_RULE_TRAITS{PT_KIND_ARRAY, true};

/* ScalarUnion::unionNumbers($members): the ranges (owned), then the
 * constants left (the members' types, borrowed); false = pending exception */
[[nodiscard]] bool pt_scalar_union_union_numbers(const std::vector<pt_number_member> &members, std::vector<zv::Val> &ranges, std::vector<zval *> &constants);
/* ScalarUnion::unionStrings($refinements, $constantStrings) */
zv::Val pt_scalar_union_union_strings(zval *refinements, zval *constantStrings);
/* ScalarUnion::intersectIntegers($operands) / ::removeIntegers($members, $membersToRemove) */
zv::Val pt_scalar_union_intersect_integers(zval *operands);
zv::Val pt_scalar_union_remove_integers(zval *members, zval *membersToRemove);

/* (new XUnionRule())->apply($types, $normalizedGroups) — the rules hold no
 * state, so the body needs no receiver */
zv::Val pt_number_union_rule_apply(zval *types, zval *normalizedGroups);
zv::Val pt_string_union_rule_apply(zval *types, zval *normalizedGroups);
zv::Val pt_boolean_union_rule_apply(zval *types, zval *normalizedGroups);
zv::Val pt_single_value_union_rule_apply(zval *types, zval *normalizedGroups);
zv::Val pt_subsumption_union_rule_apply(zval *types, zval *normalizedGroups);

/* SingleValueUnionRule::isSingleValue($type) (false = pending exception) and
 * ::getValueKey($type) (a string or null) */
[[nodiscard]] bool pt_single_value_union_rule_is_single_value(zval *type, bool &out);
zv::Val pt_single_value_union_rule_get_value_key(zval *type);

/* SubtractionAlgebra::tryUnion() / ::tryIntersect(), ObjectAlgebra::tryIntersect(),
 * GenericObjectAlgebra::tryUnion() / ::tryIntersect() — a Type or null */
zv::Val pt_subtraction_algebra_try_union(zval *type, zval *otherType);
zv::Val pt_subtraction_algebra_try_intersect(zval *type, zval *otherType);
zv::Val pt_object_algebra_try_intersect(zval *type, zval *otherType);
zv::Val pt_generic_object_algebra_try_union(zval *type, zval *otherType);
zv::Val pt_generic_object_algebra_try_intersect(zval *type, zval *otherType);
/* ShapeUnionAlgebra::tryUnion($array, $otherType) — a Type or null — and
 * ::tryUnionBesideEmptyArray($array, $otherType) — a ConstantArrayType or
 * null; $array (and $otherType for the latter) a ConstantArrayType */
zv::Val pt_shape_union_algebra_try_union(zval *array, zval *otherType);
zv::Val pt_shape_union_algebra_try_union_beside_empty_array(zval *array, zval *otherType);

namespace phpstanturbo::unionrules {

/* a list of types under construction: owned copies of the members, a
 * removed member is UNDEF (the twin's unset($types[$i])) */
using TypeList = std::vector<zv::Val>;

/* the members of a list<Type> */
inline TypeList copyList(zval *array)
{
	TypeList list;
	list.reserve(zend_hash_num_elements(Z_ARRVAL_P(array)));
	for (zv::ArrayEntry entry : zv::ArrRef(array)) {
		list.push_back(zv::Val::copyOf(entry.value().deref()));
	}
	return list;
}

/* array_values() of the members left */
inline zv::Val toList(TypeList &list)
{
	uint32_t count = 0;
	for (zv::Val &member : list) {
		if (!member.isUndef()) count++;
	}
	zv::Arr result = zv::Arr::create(count);
	for (zv::Val &member : list) {
		if (member.isUndef()) continue;
		result.push(std::move(member));
	}
	return zv::Val(std::move(result));
}

/* the objects of a list<Type> parameter, borrowed from the array (a
 * TypeError for anything else, as the twin's Type-typed reads would raise);
 * false = pending exception */
[[nodiscard]] inline bool borrowObjects(zval *array, std::vector<zval *> &out)
{
	out.reserve(zend_hash_num_elements(Z_ARRVAL_P(array)));
	for (zv::ArrayEntry entry : zv::ArrRef(array)) {
		zval *value = entry.value().deref().raw();
		if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: expected a list of %s, %s found", ptcls::type, zend_zval_value_name(value));
			return false;
		}
		out.push_back(value);
	}
	return true;
}

/* $type->getKindMask(); -1 = pending exception */
inline zend_long kindMask(zval *type)
{
	return pt_type_kind_mask(Z_OBJ_P(type));
}

/* $type->isX()->yes() of an op returning TrinaryLogic; -1 = pending exception */
inline int isYes(zval *type, pt_type_op_id op)
{
	zend_long value = pt_type_op_trinary(Z_OBJ_P(type), op, 0, NULL);
	if (UNEXPECTED(value < 0)) return -1;
	return value == PT_TRI_YES ? 1 : 0;
}

/* $type->isSuperTypeOf($other)->yes(); -1 = pending exception */
inline int isSuperTypeOfYes(zval *type, zval *other)
{
	zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, other);
	if (UNEXPECTED(result.isUndef())) return -1;
	zend_long value = pt_type_result_trinary(result.raw());
	if (UNEXPECTED(value < 0)) return -1;
	return value == PT_TRI_YES ? 1 : 0;
}

/* $type->hasTemplateOrLateResolvableType(); -1 = pending exception */
inline int hasTemplateOrLateResolvableType(zval *type)
{
	bool out = false;
	if (UNEXPECTED(!pt_type_op_bool(Z_OBJ_P(type), PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE, 0, NULL, out))) return -1;
	return out ? 1 : 0;
}

/* $type->getStringRefinement(): the cells, or has = false for null; false =
 * pending exception */
[[nodiscard]] inline bool stringRefinement(zval *type, zend_long &cells, bool &has)
{
	zv::Val result = pt_type_call(Z_OBJ_P(type), PT_LC("getstringrefinement"), 0, NULL);
	if (UNEXPECTED(result.isUndef())) return false;
	has = Z_TYPE_P(result.raw()) == IS_LONG;
	cells = has ? Z_LVAL_P(result.raw()) : 0;
	return true;
}

/* $type->toExactNumberSet(): the NumberSet or null; UNDEF = pending exception */
inline zv::Val exactNumberSet(zval *type)
{
	return pt_type_call(Z_OBJ_P(type), PT_LC("toexactnumberset"), 0, NULL);
}

/* TypeKind::areDisjoint($a, $b) */
constexpr bool kindsAreDisjoint(zend_long a, zend_long b)
{
	return (a & b) == 0 && a != 0 && b != 0;
}

} // namespace phpstanturbo::unionrules

#endif
