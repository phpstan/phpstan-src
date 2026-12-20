/*
 * The native array rules of TypeCombinator::union() and widen(): what
 * ArrayUnion.cpp, ArrayWidening.cpp, the array union rules
 * (ShapeUnionRule.cpp, FoldedShapeUnionRule.cpp, GeneralArrayUnionRule.cpp,
 * MergedGeneralArrayUnionRule.cpp, OverlappingArrayUnionRule.cpp,
 * AbsorbedArrayUnionRule.cpp, IterableUnionRule.cpp) and the widening steps
 * (GeneralArrayWidening.cpp, SameKeysShapeWidening.cpp,
 * SharedKeyShapeWidening.cpp, OversizedArrayWidening.cpp) share: the C++
 * entry points the files call each other through without a frame, the
 * helpers over a list of types, and — in one block — every call into a PHP
 * class another port owns.
 *
 * A twin's `list<Type>` is a TypeList of owned values in the same order; its
 * `array<int, Type>` of members by their index in the list is the ascending
 * list of those indices (the twins only ever insert the indices in that
 * order). A rule's apply() answers whether it changed the list: unchanged,
 * the glue hands back the very array the twin would have returned.
 */

#ifndef PHPSTANTURBO_ARRAYUNION_H
#define PHPSTANTURBO_ARRAYUNION_H

#include "TypeTraits.h"
#include "TypeOps.h"
#include "Engine.h"
#include "UnionRules.h"

#include <vector>

namespace phpstanturbo::arrays {

/* TypeKind::ARRAY / TypeKind::OBJECT */
inline constexpr zend_long KIND_ARRAY = 64;
inline constexpr zend_long KIND_OBJECT = 128;

/* a list of owned types; its data() is a contiguous zval vector (zv::Val
 * wraps exactly one zval), so it spreads into an argument vector as is */
typedef std::vector<zv::Val> TypeList;
static_assert(sizeof(zv::Val) == sizeof(zval), "zv::Val must wrap exactly one zval");

/* the indices of members in a TypeList, ascending */
typedef std::vector<uint32_t> Indices;

/* the outcome of a rule or a widening step: the list changed (the result
 * is in the out list), it did not (the input is the result), or an
 * exception is pending */
enum Applied : int
{
	APPLIED_FAILED = -1,
	APPLIED_UNCHANGED = 0,
	APPLIED_CHANGED = 1,
};

inline zval *argvOf(TypeList &list)
{
	return list.empty() ? NULL : reinterpret_cast<zval *>(list.data());
}

inline zv::Val copyOf(zval *value)
{
	return zv::Val::copyOf(zv::Ref(value));
}

/* the values of a PHP array, in order; false with a TypeError pending when
 * one is not an object (the twins' Type-typed elements) */
[[nodiscard]] inline bool listFrom(zval *array, TypeList &out)
{
	out.clear();
	if (UNEXPECTED(Z_TYPE_P(array) != IS_ARRAY)) {
		zend_type_error("phpstan_turbo: a list of types expected, %s given", zend_zval_value_name(array));
		return false;
	}
	out.reserve(zend_hash_num_elements(Z_ARRVAL_P(array)));
	for (zv::ArrayEntry entry : zv::ArrRef(array)) {
		zv::Ref value = entry.value().deref();
		if (UNEXPECTED(!value.isObject())) {
			zend_type_error("phpstan_turbo: a list of types expected, an element is %s", zend_zval_value_name(value.raw()));
			return false;
		}
		out.push_back(copyOf(value.raw()));
	}
	return true;
}

/* the list as a PHP list */
inline zv::Val listToArray(TypeList &list)
{
	if (list.empty()) return zv::Val(zv::Arr::empty());
	zv::Arr array = zv::Arr::create((uint32_t) list.size());
	for (zv::Val &type : list) {
		array.push(type.ref());
	}
	return zv::Val(std::move(array));
}

/* the glue of a rule's or a step's apply(): the list the native body made
 * into return_value, or the argument itself when the body changed nothing,
 * as the twin returns its $types; nothing with an exception pending */
inline void applyInto(zval *typesArg, Applied (*apply)(TypeList &, TypeList &), zval *return_value)
{
	TypeList types, applied;
	if (UNEXPECTED(!listFrom(typesArg, types))) return;
	Applied outcome = apply(types, applied);
	if (UNEXPECTED(outcome == APPLIED_FAILED)) return;
	if (outcome == APPLIED_UNCHANGED) {
		ZVAL_COPY(return_value, typesArg);
		return;
	}
	listToArray(applied).intoReturnValue(return_value);
}

/* {{{ the Type queries the twins make (borrowed receivers) */

/* $type->method()'s TrinaryLogic value; -1 = pending exception */
[[nodiscard]] inline zend_long trinaryOp(zval *type, pt_type_op_id op)
{
	return pt_type_op_trinary(Z_OBJ_P(type), op, 0, NULL);
}

[[nodiscard]] inline zend_long trinaryCall(zval *type, const char *lcname, size_t len)
{
	return pt_type_call_trinary(Z_OBJ_P(type), lcname, len, 0, NULL);
}

/* $type->method() / $type->method(...$args) */
inline zv::Val op(zval *type, pt_type_op_id id, uint32_t argc = 0, zval *argv = NULL)
{
	return pt_type_op(Z_OBJ_P(type), id, argc, argv);
}

inline zv::Val call(zval *type, const char *lcname, size_t len, uint32_t argc = 0, zval *argv = NULL)
{
	return pt_type_call(Z_OBJ_P(type), lcname, len, argc, argv);
}

/* an array a Type method returned; false with a TypeError pending otherwise */
[[nodiscard]] inline bool requireArray(zv::Val &value, const char *method)
{
	if (UNEXPECTED(value.isUndef())) return false;
	if (UNEXPECTED(Z_TYPE_P(value.raw()) != IS_ARRAY)) {
		zend_type_error("phpstan_turbo: %s() must return array", method);
		return false;
	}
	return true;
}

/* $type->getConstantArrays() / getArrays() / getKeyTypes() / ... as a PHP
 * array; UNDEF = pending exception */
inline zv::Val arrayOp(zval *type, pt_type_op_id id, const char *method)
{
	zv::Val result = op(type, id);
	if (UNEXPECTED(!requireArray(result, method))) return zv::Val();
	return result;
}

inline zv::Val arrayCall(zval *type, const char *lcname, size_t len, const char *method)
{
	zv::Val result = call(type, lcname, len);
	if (UNEXPECTED(!requireArray(result, method))) return zv::Val();
	return result;
}

inline zv::Val getConstantArrays(zval *type)
{
	return arrayOp(type, PT_OP_GET_CONSTANT_ARRAYS, "getConstantArrays");
}

inline zv::Val getArrays(zval *type)
{
	return arrayCall(type, PT_LC("getarrays"), "getArrays");
}

inline zv::Val getKeyTypes(zval *type)
{
	return arrayOp(type, PT_OP_GET_KEY_TYPES, "getKeyTypes");
}

inline zv::Val getValueTypes(zval *type)
{
	return arrayOp(type, PT_OP_GET_VALUE_TYPES, "getValueTypes");
}

inline zv::Val getOptionalKeys(zval *type)
{
	return arrayOp(type, PT_OP_GET_OPTIONAL_KEYS, "getOptionalKeys");
}

inline uint32_t countOf(zv::Val &array)
{
	return zend_hash_num_elements(Z_ARRVAL_P(array.raw()));
}

/* $type->getKindMask(); -1 = pending exception */
[[nodiscard]] inline zend_long kindMask(zval *type)
{
	return pt_type_kind_mask(Z_OBJ_P(type));
}

/* $type->isSuperTypeOf($other)->yes(); -1 = pending exception */
[[nodiscard]] inline int isSuperTypeYes(zval *type, zval *other)
{
	zv::Val result = op(type, PT_OP_IS_SUPER_TYPE_OF, 1, other);
	if (UNEXPECTED(result.isUndef())) return -1;
	zend_long value = pt_type_result_trinary(result.raw());
	if (UNEXPECTED(value < 0)) return -1;
	return value == PT_TRI_YES ? 1 : 0;
}

/* $a->equals($b); -1 = pending exception */
[[nodiscard]] inline int equals(zval *a, zval *b)
{
	zv::Val result = op(a, PT_OP_EQUALS, 1, b);
	if (UNEXPECTED(result.isUndef())) return -1;
	return zend_is_true(result.raw()) ? 1 : 0;
}

/* $value instanceof <class-map class or interface>; -1 = pending exception */
[[nodiscard]] inline int instanceOfMap(zval *value, int classIdx)
{
	bool out;
	if (UNEXPECTED(!pt_type_instanceof(value, classIdx, out))) return -1;
	return out ? 1 : 0;
}

inline bool instanceOf(zval *value, zend_class_entry *ce)
{
	return Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), ce);
}

/* $type instanceof UnionType && !$type instanceof TemplateType (&& not
 * BenevolentUnionType when benevolentToo is false); -1 = pending exception */
[[nodiscard]] inline int isPlainUnion(zval *type, bool benevolentToo)
{
	if (!instanceOf(type, pt_ce_union_type)) return 0;
	if (!benevolentToo && instanceOf(type, pt_ce_benevolent_union_type)) return 0;
	int isTemplate = instanceOfMap(type, PT_CLASS_TEMPLATE_TYPE);
	if (UNEXPECTED(isTemplate < 0)) return -1;
	return isTemplate ? 0 : 1;
}

/* the members of a union as a TypeList; false = pending exception */
[[nodiscard]] inline bool unionMembers(zval *type, TypeList &out)
{
	zv::Val members = arrayOp(type, PT_OP_GET_TYPES, "getTypes");
	if (UNEXPECTED(members.isUndef())) return false;
	return listFrom(members.raw(), out);
}

/* }}} */

/* {{{ the native entry points of the files (see each file for the twin's
 * method they mirror); false / UNDEF / -1 = pending exception */

/* ArrayUnion.cpp */
[[nodiscard]] bool getArrayMembers(TypeList &types, Indices &out);
[[nodiscard]] bool getMergeableArrays(TypeList &types, Indices &arrays, Indices &dropped);
/* the members other than the replaced ones (replaced[i] for the member at
 * index i; shorter than types for the trailing ones kept), then the arrays */
TypeList replaceArrayMembers(TypeList &types, const std::vector<bool> &replaced, TypeList &arrays);
[[nodiscard]] bool getCommonAccessoryTypes(TypeList &arrayTypes, TypeList &out);
zv::Val withAccessoryTypes(zval *array, TypeList &accessoryTypes);
zv::Val mergeIntoGeneralArray(TypeList &arrayTypes, bool widen);
[[nodiscard]] bool reduceShapes(TypeList &arrayTypes, TypeList &out);

/* ArrayWidening.cpp: widen() into out (out is the input when nothing
 * widened) */
[[nodiscard]] bool widen(TypeList &types, TypeList &out);
[[nodiscard]] int isWithinLimit(TypeList &types);
zv::Val widenValueTypes(zval *array);
/* asShape(): the bare shape, a null Val when the type is not one */
zv::Val asShape(zval *type);
/* new ConstantArrayType($of->getKeyTypes(), $valueTypes,
 * $of->getNextAutoIndexes(), $of->getOptionalKeys(), $of->isList(),
 * $of->getUnsealedTypes(), $of->isKeyOrderKnown()) — the shape the twins
 * rebuild with other values ($valueTypes borrowed) */
zv::Val shapeWithValueTypes(zval *of, zval *valueTypes);

/* GeneralArrayUnionRule.cpp */
[[nodiscard]] bool getGeneralArrays(TypeList &types, Indices &out);

/* the widening steps' apply() */
Applied generalArrayWideningApply(TypeList &types, TypeList &out);
Applied sameKeysShapeWideningApply(TypeList &types, TypeList &out);
Applied sharedKeyShapeWideningApply(TypeList &types, TypeList &out);
Applied oversizedArrayWideningApply(TypeList &types, TypeList &out);

/* the union rules' apply($types, $normalizedGroups) — none of them reads
 * the groups — for a native TypeCombinator to run without a frame */
Applied shapeUnionRuleApply(TypeList &types, TypeList &out);
Applied foldedShapeUnionRuleApply(TypeList &types, TypeList &out);
Applied generalArrayUnionRuleApply(TypeList &types, TypeList &out);
Applied mergedGeneralArrayUnionRuleApply(TypeList &types, TypeList &out);
Applied overlappingArrayUnionRuleApply(TypeList &types, TypeList &out);
Applied absorbedArrayUnionRuleApply(TypeList &types, TypeList &out);
Applied iterableUnionRuleApply(TypeList &types, TypeList &out);

/* }}} */

/* {{{ the calls into PHP classes other ports own — each crossing in one
 * place, so the port of the callee switches it to a direct native call
 * here; UNDEF / -1 = pending exception */

/* TypeCombinator::union(...$types) (support.h's memoizing entry) */
inline zv::Val combinatorUnion(TypeList &types)
{
	return pt_type_combinator_union((uint32_t) types.size(), argvOf(types));
}

/* TypeCombinator::intersect($type, ...$more) */
inline zv::Val combinatorIntersect(zval *type, TypeList &more)
{
	std::vector<zval> argv(more.size() + 1);
	ZVAL_COPY_VALUE(&argv[0], type);
	for (size_t i = 0; i < more.size(); i++) {
		ZVAL_COPY_VALUE(&argv[i + 1], more[i].raw());
	}
	return pt_type_combinator_intersect((uint32_t) argv.size(), argv.data());
}

/* TypeCombinator::widen($type) */
inline zv::Val combinatorWiden(zval *type)
{
	static pt_method_site site;
	return pt_call_static_cached(site, PT_CLASS_TYPE_COMBINATOR, PT_LC("widen"), 1, type);
}

/* TypeCombinator::countConstantArrayValueTypes($types) */
[[nodiscard]] inline zend_long combinatorCountConstantArrayValueTypes(TypeList &types)
{
	zv::Val list = listToArray(types);
	static pt_method_site site;
	zv::Val count = pt_call_static_cached(site, PT_CLASS_TYPE_COMBINATOR, PT_LC("countconstantarrayvaluetypes"), 1, list.raw());
	if (UNEXPECTED(count.isUndef())) return -1;
	if (UNEXPECTED(Z_TYPE_P(count.raw()) != IS_LONG)) {
		zend_type_error("phpstan_turbo: TypeCombinator::countConstantArrayValueTypes() must return int");
		return -1;
	}
	return Z_LVAL_P(count.raw());
}

/* SingleValueUnionRule::isSingleValue($type) (UnionRules.h) */
[[nodiscard]] inline int singleValueUnionRuleIsSingleValue(zval *type)
{
	bool out = false;
	if (UNEXPECTED(!pt_single_value_union_rule_is_single_value(type, out))) return -1;
	return out ? 1 : 0;
}

/* }}} */

} // namespace phpstanturbo::arrays

#endif
