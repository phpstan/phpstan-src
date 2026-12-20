/*
 * The native TypeCombinator's rules: the bodies of the IntersectRule,
 * RemoveRule and UnionRemoveRule classes it runs (one shadowed class per
 * file — ExactIntersectRule.cpp, ShapeRemoveRule.cpp, ...), exported so
 * TypeCombinator.cpp runs its pipelines as direct C++ calls, in the order
 * of the twin's createIntersectRules(), createRemoveRules() and
 * createUnionRemoveRules(). A rule's PHP-visible apply() / tryRemove()
 * converts its arguments and calls the same body.
 *
 * Lists of types are owned zval vectors (TypeList); the rules edit them in
 * place where the twins splice their arrays.
 */

#ifndef PHPSTANTURBO_COMBINATORRULES_H
#define PHPSTANTURBO_COMBINATORRULES_H

#include "TypeTraits.h"

#include <vector>

namespace phpstanturbo {

/* a list of owned types; its data() is a contiguous zval vector (zv::Val
 * wraps exactly one zval), so it spreads into an argument vector as is */
typedef std::vector<zv::Val> TypeList;
static_assert(sizeof(zv::Val) == sizeof(zval), "zv::Val must wrap exactly one zval");

inline zval *argvOf(TypeList &list)
{
	return list.empty() ? NULL : reinterpret_cast<zval *>(list.data());
}

/* the copies of a PHP array's values, in order — array_values() */
inline void listFromArray(zval *array, TypeList &out)
{
	out.reserve(out.size() + zend_hash_num_elements(Z_ARRVAL_P(array)));
	for (zv::ArrayEntry entry : zv::ArrRef(array)) {
		out.push_back(zv::Val::copyOf(entry.value().deref()));
	}
}

/* the list as a PHP list (copies) */
inline zv::Arr arrayOfList(TypeList &list)
{
	if (list.empty()) return zv::Arr::empty();
	zv::Arr result = zv::Arr::create((uint32_t) list.size());
	for (zv::Val &type : list) {
		result.push(type.ref());
	}
	return result;
}

/* the one-member list [$type] */
inline TypeList listOf(zv::Val type)
{
	TypeList list;
	list.push_back(std::move(type));
	return list;
}

/* $value instanceof the class of ce */
inline bool isInstance(zval *value, zend_class_entry *ce)
{
	return Z_TYPE_P(value) == IS_OBJECT && ce != NULL && instanceof_function(Z_OBJCE_P(value), ce);
}

/* $value instanceof a class-map class or interface; -1 = pending exception */
inline int isInstanceMap(zval *value, int classIdx)
{
	bool out;
	if (UNEXPECTED(!pt_type_instanceof(value, classIdx, out))) return -1;
	return out ? 1 : 0;
}

/* get_class($value) === the class of ce */
inline bool isExactly(zval *value, zend_class_entry *ce)
{
	return Z_TYPE_P(value) == IS_OBJECT && Z_OBJCE_P(value) == ce;
}

/* new NeverType() / new NeverType(reason: $reason) ($reason a string or
 * null zval); UNDEF = pending exception */
inline zv::Val newNeverType()
{
	zval raw;
	if (UNEXPECTED(!pt_never_type_new(&raw))) return zv::Val();
	return zv::Val::adopt(raw);
}

inline zv::Val newNeverTypeWithReason(zval *reason)
{
	zv::Args args{false, reason};
	return pt_type_new_ce(pt_ce_never_type, 2, args);
}

/* $type->isSuperTypeOf($other): the PT_TRI_* value of the result; -1 =
 * pending exception */
inline zend_long isSuperTypeOfValue(zval *type, zval *other)
{
	zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, other);
	if (UNEXPECTED(result.isUndef())) return -1;
	return pt_type_result_trinary(result.raw());
}

/* $a->equals($b); -1 = pending exception */
inline int typeEquals(zval *a, zval *b)
{
	zv::Val result = pt_type_op(Z_OBJ_P(a), PT_OP_EQUALS, 1, b);
	if (UNEXPECTED(result.isUndef())) return -1;
	return zend_is_true(result.raw()) ? 1 : 0;
}

} // namespace phpstanturbo

/* the shadowing classes (TypeCombinator.cpp and one file per rule) */
extern zend_class_entry *pt_ce_type_combinator;
extern zend_class_entry *pt_ce_exact_intersect_rule;
extern zend_class_entry *pt_ce_subsumption_intersect_rule;
extern zend_class_entry *pt_ce_duplicate_intersect_rule;
extern zend_class_entry *pt_ce_offset_value_limit_intersect_rule;
extern zend_class_entry *pt_ce_subsumption_remove_rule;
extern zend_class_entry *pt_ce_subtracted_mixed_remove_rule;
extern zend_class_entry *pt_ce_shape_remove_rule;
extern zend_class_entry *pt_ce_type_remove_rule;
extern zend_class_entry *pt_ce_finite_types_remove_rule;
extern zend_class_entry *pt_ce_integer_union_remove_rule;
extern zend_class_entry *pt_ce_at_once_union_remove_rule;
extern zend_class_entry *pt_ce_mixed_union_remove_rule;
extern zend_class_entry *pt_ce_disjoint_finite_union_remove_rule;
extern zend_class_entry *pt_ce_peel_union_remove_rule;

/* the IntersectRule bodies over the members (edited in place); false =
 * pending exception */
[[nodiscard]] bool pt_exact_intersect_rule_apply(phpstanturbo::TypeList &types);
[[nodiscard]] bool pt_subsumption_intersect_rule_apply(phpstanturbo::TypeList &types);
[[nodiscard]] bool pt_offset_value_limit_intersect_rule_apply(phpstanturbo::TypeList &types);
/* DuplicateIntersectRule's body, the pair rules it was constructed with run
 * by pairRules over each pair (edited in place); false = pending exception */
typedef bool (*pt_intersect_pair_rules)(phpstanturbo::TypeList &pair, void *context);
[[nodiscard]] bool pt_duplicate_intersect_rule_apply(phpstanturbo::TypeList &types, pt_intersect_pair_rules pairRules, void *context);

/* the RemoveRule and UnionRemoveRule bodies: the type without the other
 * one, a null zval when the rule does not apply; UNDEF = pending exception */
zv::Val pt_subsumption_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_subtracted_mixed_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_shape_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_type_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_finite_types_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_integer_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_at_once_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_mixed_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_disjoint_finite_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_peel_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove);

#endif
