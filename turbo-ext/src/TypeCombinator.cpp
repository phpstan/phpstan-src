/*
 * PHPStanTurbo\TypeCombinator — native implementation of
 * PHPStan\Type\TypeCombinator.
 *
 * Declared as PHPStan\Type\TypeCombinator itself at activation: final, a
 * class of static methods with the twin's private static slots. The public
 * entry points union(), intersect() and remove() consult the
 * `$cacheEnabled` slot the way the twin does (lazily asking
 * TurboExtensionEnabler::isTypeCombinatorCacheEnabled()) and route through
 * the memo in TypeCombinatorCache.cpp when it says so; the memo computes a
 * miss with the doUnion()/doIntersect()/doRemove() bodies below through a
 * direct C++ call. The other native classes reach the class through the
 * exported pt_type_combinator_*() entry points (support.h) — no engine
 * frame.
 *
 * The logic lives in the TypeCombinator handle class below, structured to
 * mirror src/Type/TypeCombinator.php method for method (the private helpers
 * included, as plain C++ members: nothing can override a private static of
 * a final class). Lists of types are owned zval vectors (TypeList,
 * CombinatorRules.h).
 *
 * The rule pipelines: every rule is a shadowed class of its own
 * (ExactIntersectRule.cpp, ShapeRemoveRule.cpp, NumberUnionRule.cpp,
 * ShapeUnionRule.cpp, ...), and the combinator runs their exported bodies
 * (CombinatorRules.h, UnionRules.h, ArrayUnion.h) as direct calls, in the
 * order the twin's createIntersectRules(), createRemoveRules(),
 * createUnionRemoveRules(), createUnionRules() and createWidenRules() build
 * them — the last two per bleeding-edge flag, filtered by each rule's
 * getKindMask() / mergesConstantScalarValues() constants
 * (pt_union_rule_traits). The twin's rule slots stay unused.
 *
 * The other ports' bodies it calls (ScalarUnion, SingleValueUnionRule,
 * ArrayWidening, GeneralArrayUnionRule and the union rules) sit in the
 * block at the top.
 */

#include "ArrayUnion.h"
#include "CombinatorRules.h"
#include "Engine.h"
#include "UnionRules.h"
#include "generated/TypeCombinator.h"

namespace sigs = ptdecl::TypeCombinator::sig;

#include <iterator>
#include <string>
#include <utility>
#include <vector>

zend_class_entry *pt_ce_type_combinator = nullptr;

using phpstanturbo::TypeList;

/* an UNDEF zv::Val / a negative int = pending exception */
#define PT_FAIL_IF_UNDEF(v) \
	do { \
		if (UNEXPECTED((v).isUndef())) { \
			return zv::Val(); \
		} \
	} while (0)
#define PT_FAIL_IF_NEG(x) \
	do { \
		if (UNEXPECTED((x) < 0)) { \
			return zv::Val(); \
		} \
	} while (0)

/* {{{ the other ports' native bodies: ScalarUnion, SingleValueUnionRule
 * (UnionRules.h), ArrayWidening and GeneralArrayUnionRule (ArrayUnion.h) */

/* ScalarUnion::intersectIntegers($operands); UNDEF = pending exception */
static zv::Val scalarUnionIntersectIntegers(zval *operands)
{
	return pt_scalar_union_intersect_integers(operands);
}

/* SingleValueUnionRule::getValueKey($type): a string or null zval; UNDEF =
 * pending exception */
static zv::Val singleValueGetValueKey(zval *type)
{
	return pt_single_value_union_rule_get_value_key(type);
}

/* SingleValueUnionRule::isSingleValue($type); -1 = pending exception */
static int singleValueIsSingleValue(zval *type)
{
	bool out = false;
	if (UNEXPECTED(!pt_single_value_union_rule_is_single_value(type, out))) return -1;
	return out ? 1 : 0;
}

static bool requireObjects(uint32_t argc, zval *argv);

/* ArrayWidening::isWithinLimit($arrayTypes); -1 = pending exception */
static int arrayWideningIsWithinLimit(TypeList &arrayTypes)
{
	return phpstanturbo::arrays::isWithinLimit(arrayTypes);
}

/* count(GeneralArrayUnionRule::getGeneralArrays($arrayTypes)) <=
 * GeneralArrayUnionRule::GENERAL_ARRAYS_LIMIT; -1 = pending exception */
static int generalArraysWithinLimit(TypeList &arrayTypes)
{
	phpstanturbo::arrays::Indices generalArrays;
	if (UNEXPECTED(!phpstanturbo::arrays::getGeneralArrays(arrayTypes, generalArrays))) return -1;
	return generalArrays.size() <= PT_GENERAL_ARRAYS_LIMIT ? 1 : 0;
}

/* a union rule: its class's getKindMask() and mergesConstantScalarValues(),
 * and its apply() body — over a PHP list (UnionRules.h) or a TypeList
 * (ArrayUnion.h) */
struct NativeUnionRule
{
	pt_union_rule_traits traits;
	zv::Val (*applyArray)(zval *types, zval *normalizedGroups);
	phpstanturbo::arrays::Applied (*applyList)(TypeList &types, TypeList &out);
};

static const NativeUnionRule singleValueUnionRule{PT_SINGLE_VALUE_UNION_RULE_TRAITS, pt_single_value_union_rule_apply, nullptr};
static const NativeUnionRule numberUnionRule{PT_NUMBER_UNION_RULE_TRAITS, pt_number_union_rule_apply, nullptr};
static const NativeUnionRule stringUnionRule{PT_STRING_UNION_RULE_TRAITS, pt_string_union_rule_apply, nullptr};
static const NativeUnionRule booleanUnionRule{PT_BOOLEAN_UNION_RULE_TRAITS, pt_boolean_union_rule_apply, nullptr};
static const NativeUnionRule subsumptionUnionRule{PT_SUBSUMPTION_UNION_RULE_TRAITS, pt_subsumption_union_rule_apply, nullptr};
static const NativeUnionRule iterableUnionRule{PT_ITERABLE_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::iterableUnionRuleApply};
static const NativeUnionRule absorbedArrayUnionRule{PT_ABSORBED_ARRAY_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::absorbedArrayUnionRuleApply};
static const NativeUnionRule shapeUnionRule{PT_SHAPE_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::shapeUnionRuleApply};
static const NativeUnionRule overlappingArrayUnionRule{PT_OVERLAPPING_ARRAY_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::overlappingArrayUnionRuleApply};
static const NativeUnionRule mergedGeneralArrayUnionRule{PT_MERGED_GENERAL_ARRAY_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::mergedGeneralArrayUnionRuleApply};
static const NativeUnionRule foldedShapeUnionRule{PT_FOLDED_SHAPE_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::foldedShapeUnionRuleApply};
static const NativeUnionRule generalArrayUnionRule{PT_GENERAL_ARRAY_UNION_RULE_TRAITS, nullptr, phpstanturbo::arrays::generalArrayUnionRuleApply};

/* createUnionRules($bleedingEdge) / createWidenRules($bleedingEdge), by
 * whether bleeding edge is on */
static const NativeUnionRule *const unionRulesDefault[] = {
	&singleValueUnionRule, &numberUnionRule, &stringUnionRule, &booleanUnionRule, &iterableUnionRule, &absorbedArrayUnionRule,
	&mergedGeneralArrayUnionRule, &shapeUnionRule,
	&subsumptionUnionRule,
};
static const NativeUnionRule *const unionRulesBleedingEdge[] = {
	&singleValueUnionRule, &numberUnionRule, &stringUnionRule, &booleanUnionRule, &iterableUnionRule, &absorbedArrayUnionRule,
	&shapeUnionRule, &overlappingArrayUnionRule,
	&subsumptionUnionRule,
};
static const NativeUnionRule *const widenRulesDefault[] = {&mergedGeneralArrayUnionRule, &foldedShapeUnionRule};
static const NativeUnionRule *const widenRulesBleedingEdge[] = {&foldedShapeUnionRule, &generalArrayUnionRule};

/* $types = $rule->apply($types, $normalizedGroups), the members edited in
 * place; false = pending exception */
[[nodiscard]] static bool unionRuleApply(const NativeUnionRule &rule, TypeList &types, zval *normalizedGroups)
{
	if (rule.applyList != nullptr) {
		TypeList applied;
		phpstanturbo::arrays::Applied outcome = rule.applyList(types, applied);
		if (UNEXPECTED(outcome == phpstanturbo::arrays::APPLIED_FAILED)) return false;
		if (outcome == phpstanturbo::arrays::APPLIED_CHANGED) types = std::move(applied);
		return true;
	}
	zv::Val typesArray(phpstanturbo::arrayOfList(types));
	zv::Val applied = rule.applyArray(typesArray.raw(), normalizedGroups);
	if (UNEXPECTED(applied.isUndef())) return false;
	types.clear();
	phpstanturbo::listFromArray(applied.raw(), types);
	return true;
}

/* }}} */

namespace phpstanturbo {

/* {{{ helpers */

static zv::Val copy(zval *value)
{
	return zv::Val::copyOf(zv::Ref(value));
}

static bool isNullVal(zv::Val &value)
{
	return Z_TYPE_P(value.raw()) == IS_NULL;
}

static bool sameObject(zval *a, zval *b)
{
	return Z_TYPE_P(a) == IS_OBJECT && Z_TYPE_P(b) == IS_OBJECT && Z_OBJ_P(a) == Z_OBJ_P(b);
}

/* $object->method(...$args); UNDEF = pending exception */
static zv::Val call(zval *object, const char *lcname, size_t len, uint32_t argc = 0, zval *argv = NULL)
{
	return pt_type_call(Z_OBJ_P(object), lcname, len, argc, argv);
}

/* $object->method(...$args) returning bool; -1 = pending exception */
static int callBool(zval *object, const char *lcname, size_t len, uint32_t argc = 0, zval *argv = NULL)
{
	zv::Val result = call(object, lcname, len, argc, argv);
	if (UNEXPECTED(result.isUndef())) return -1;
	return zend_is_true(result.raw()) ? 1 : 0;
}

/* $type->op() returning TrinaryLogic: the PT_TRI_* value; -1 = pending
 * exception */
static zend_long opTrinary(zval *type, pt_type_op_id op)
{
	return pt_type_op_trinary(Z_OBJ_P(type), op, 0, NULL);
}

/* $type->isX()->yes() for a TrinaryLogic op; -1 = pending exception */
static int isYes(zval *type, pt_type_op_id op)
{
	zend_long value = opTrinary(type, op);
	if (UNEXPECTED(value < 0)) return -1;
	return value == PT_TRI_YES ? 1 : 0;
}

/* $type->isSuperTypeOf($other)->yes(); -1 = pending exception */
static int holds(zval *type, zval *other)
{
	zend_long value = isSuperTypeOfValue(type, other);
	if (UNEXPECTED(value < 0)) return -1;
	return value == PT_TRI_YES ? 1 : 0;
}

/* $type->getKindMask(); -1 = pending exception */
static zend_long kindMaskOf(zval *type)
{
	return pt_type_kind_mask(Z_OBJ_P(type));
}

/* $compound->getTypes(); UNDEF = pending exception */
static zv::Val getTypes(zval *compound)
{
	return pt_type_op(Z_OBJ_P(compound), PT_OP_GET_TYPES, 0, NULL);
}

/* count($type->getConstantScalarValues()); -1 = pending exception */
static zend_long constantScalarValuesCount(zval *type)
{
	zv::Val values = pt_type_op(Z_OBJ_P(type), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
	if (UNEXPECTED(values.isUndef())) return -1;
	return Z_TYPE_P(values.raw()) == IS_ARRAY ? (zend_long) zend_hash_num_elements(Z_ARRVAL_P(values.raw())) : 0;
}

/* $type instanceof TemplateType; -1 = pending exception */
static int isTemplate(zval *type)
{
	return isInstanceMap(type, PT_CLASS_TEMPLATE_TYPE);
}

/* $type instanceof UnionType && !$type instanceof TemplateType; -1 =
 * pending exception */
static int isPlainUnion(zval *type)
{
	if (!isInstance(type, pt_ce_union_type)) return 0;
	int templated = isTemplate(type);
	if (UNEXPECTED(templated < 0)) return -1;
	return templated ? 0 : 1;
}

/* $type instanceof NeverType && !$type->isExplicit(); -1 = pending
 * exception */
static int isImplicitNever(zval *type)
{
	if (!isInstance(type, pt_ce_never_type)) return 0;
	bool isExplicit;
	if (UNEXPECTED(!pt_never_type_is_explicit(Z_OBJ_P(type), isExplicit))) return -1;
	return isExplicit ? 0 : 1;
}

/* $type instanceof MixedType && !$type->isExplicitMixed() && !$type
 * instanceof TemplateMixedType && $type->getSubtractedType() === null; -1 =
 * pending exception */
static int isPlainMixed(zval *type)
{
	if (!isInstance(type, pt_ce_mixed_type)) return 0;
	int isExplicitMixed = callBool(type, PT_LC("isexplicitmixed"));
	if (UNEXPECTED(isExplicitMixed < 0)) return -1;
	if (isExplicitMixed) return 0;
	if (isInstance(type, pt_ce_template_mixed_type)) return 0;
	zv::Val subtracted = pt_type_op(Z_OBJ_P(type), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
	if (UNEXPECTED(subtracted.isUndef())) return -1;
	return isNullVal(subtracted) ? 1 : 0;
}

/* $type instanceof UnresolvedTemplateArgumentType &&
 * !$type->isClosureSignature(); -1 = pending exception */
static int isMarker(zval *type)
{
	if (!isInstance(type, pt_ce_unresolved_template_argument_type)) return 0;
	bool isClosureSignature;
	if (UNEXPECTED(!pt_unresolved_template_argument_type_is_closure_signature(type, isClosureSignature))) return -1;
	return isClosureSignature ? 0 : 1;
}

/* the shadowed classes' constructors; UNDEF = pending exception */
static zv::Val adopted(bool created, zval &raw)
{
	if (UNEXPECTED(!created)) return zv::Val();
	return zv::Val::adopt(raw);
}

static zv::Val nullType()
{
	zval raw;
	return adopted(pt_null_type_new(&raw), raw);
}

static zv::Val unionType(TypeList &types, bool normalized)
{
	zv::Arr members = arrayOfList(types);
	zval raw;
	return adopted(pt_union_type_new(&raw, members.raw(), normalized), raw);
}

static zv::Val unionType2(zval *a, zval *b, bool normalized)
{
	zv::Arr members = zv::Arr::create(2);
	members.push(zv::Ref(a));
	members.push(zv::Ref(b));
	zval raw;
	return adopted(pt_union_type_new(&raw, members.raw(), normalized), raw);
}

static zv::Val benevolentUnionType(TypeList &types, bool normalized)
{
	zv::Arr members = arrayOfList(types);
	zval raw;
	return adopted(pt_benevolent_union_type_new(&raw, members.raw(), normalized), raw);
}

static zv::Val intersectionType(TypeList &types)
{
	zv::Arr members = arrayOfList(types);
	zval raw;
	return adopted(pt_intersection_type_new(&raw, members.raw()), raw);
}

/* new MixedType(witnessType: $witnessType) ($witnessType a type or null zval) */
static zv::Val mixedTypeWithWitness(zval *witnessType)
{
	zv::Args args{false, zv::null, witnessType};
	return pt_type_new_ce(pt_ce_mixed_type, 3, args);
}

/* the operations over argument vectors and lists; UNDEF = pending exception */
static zv::Val unionOf(TypeList &types)
{
	return pt_type_combinator_union((uint32_t) types.size(), argvOf(types));
}

static zv::Val union2(zval *a, zval *b)
{
	zv::Args args{a, b};
	return pt_type_combinator_union(2, args);
}

static zv::Val intersectOf(TypeList &types)
{
	return pt_type_combinator_intersect((uint32_t) types.size(), argvOf(types));
}

/* }}} */

/* {{{ usort() over a list: the engine's sort (zend_sort) with usort()'s
 * stable fallback on the original order, over the comparator's own -1/0/1
 * answers (the comparator here only tells classes apart and never fails) */

typedef int (*ListComparator)(zval *a, zval *b);

static ListComparator sortComparator = NULL;

static int compareBuckets(Bucket *a, Bucket *b)
{
	int result = sortComparator(&a->val, &b->val);
	if (result == 0) {
		/* usort()'s stable fallback: the original order */
		return Z_EXTRA(a->val) > Z_EXTRA(b->val) ? 1 : (Z_EXTRA(a->val) < Z_EXTRA(b->val) ? -1 : 0);
	}
	return result > 0 ? 1 : -1;
}

/* usort($list, $comparator) */
static void usortList(TypeList &list, ListComparator comparator)
{
	if (list.size() < 2) return;
	zv::Arr array = arrayOfList(list);
	ListComparator previousComparator = sortComparator;
	sortComparator = comparator;
	zend_hash_sort_ex(array.table(), zend_sort, compareBuckets, 1);
	sortComparator = previousComparator;
	list.clear();
	listFromArray(array.raw(), list);
}

/* }}} */

/* Mirrors PHPStan\Type\TypeCombinator. */
class TypeCombinator
{
public:
	/* doUnion() drops repeated operands by a scan up to this many, by a hash
	 * table beyond */
	static constexpr uint32_t UNIQUE_SCAN_LIMIT = 16;

	/* {{{ the twin's private static slots */

	/* self::$<name> of the shadowing class (borrowed, dereferenced); NULL
	 * with an Error pending when the class does not declare it */
	static zval *staticSlot(const char *name, size_t len)
	{
		zend_class_entry *ce = pt_ce_type_combinator;
		if (UNEXPECTED(ce == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: TypeCombinator is not active");
			return NULL;
		}
		zend_property_info *info = (zend_property_info *) zend_hash_str_find_ptr(&PT_CE(ce, properties_info), name, len);
		if (UNEXPECTED(info == NULL || (info->flags & ZEND_ACC_STATIC) == 0)) {
			zend_throw_error(NULL, "phpstan_turbo: %s::$%s not found", ZSTR_VAL(ce->name), name);
			return NULL;
		}
		if (UNEXPECTED(CE_STATIC_MEMBERS(ce) == NULL)) {
			zend_class_init_statics(ce);
		}
		zval *slot = &CE_STATIC_MEMBERS(ce)[info->offset];
		ZVAL_DEREF(slot);
		return slot;
	}

	/* self::$cacheEnabled ??= TurboExtensionEnabler::isTypeCombinatorCacheEnabled();
	 * false = pending exception */
	[[nodiscard]] static bool cacheEnabled(bool &out)
	{
		static zend_class_entry *slotCe = NULL;
		static uint32_t slotGeneration = 0;
		static zval *slot = NULL;
		if (UNEXPECTED(slotCe != pt_ce_type_combinator || slotGeneration != pt_engine_generation)) {
			slot = staticSlot(PT_LC("cacheEnabled"));
			if (UNEXPECTED(slot == NULL)) return false;
			slotCe = pt_ce_type_combinator;
			slotGeneration = pt_engine_generation;
		}
		if (EXPECTED(Z_TYPE_P(slot) == IS_TRUE || Z_TYPE_P(slot) == IS_FALSE)) {
			out = Z_TYPE_P(slot) == IS_TRUE;
			return true;
		}
		zv::Val enabled = pt_type_call_static(PT_CLASS_TURBO_EXTENSION_ENABLER, PT_LC("istypecombinatorcacheenabled"), 0, NULL);
		if (UNEXPECTED(enabled.isUndef())) return false;
		out = zend_is_true(enabled.raw());
		zval_ptr_dtor(slot);
		ZVAL_BOOL(slot, out);
		return true;
	}

	/* }}} */

	/* clearCache(); false = pending exception */
	[[nodiscard]] static bool clearCache()
	{
		bool enabled;
		if (UNEXPECTED(!cacheEnabled(enabled))) return false;
		if (!enabled) return true;
		pt_type_combinator_cache_clear();
		return true;
	}

	static zv::Val addNull(zval *type)
	{
		/* asking the type itself is both cheaper than NullType::isSuperTypeOf()
		 * (UnionType memoizes isNull(), isSubTypeOf() recomputes) and right for
		 * `never`, of which null is a supertype without never containing it */
		zend_long isNull = opTrinary(type, PT_OP_IS_NULL);
		PT_FAIL_IF_NEG(isNull);
		if (isNull == PT_TRI_NO) {
			zv::Val null = nullType();
			PT_FAIL_IF_UNDEF(null);
			return union2(type, null.raw());
		}

		return copy(type);
	}

	/* {{{ remove() */

	static zv::Val remove(zval *fromType, zval *typeToRemove)
	{
		bool enabled;
		if (UNEXPECTED(!cacheEnabled(enabled))) return zv::Val();
		if (enabled) return pt_type_combinator_cache_remove(fromType, typeToRemove);

		return doRemove(fromType, typeToRemove);
	}

	typedef zv::Val (*RemoveRuleFn)(zval *fromType, zval *typeToRemove);

	static zv::Val doRemove(zval *fromType, zval *typeToRemove)
	{
		/* the rules of createUnionRemoveRules() and createRemoveRules(), in
		 * their order, the first answer winning */
		static const RemoveRuleFn unionRemoveRules[] = {
			pt_integer_union_remove_rule_try_remove,
			pt_at_once_union_remove_rule_try_remove,
			pt_mixed_union_remove_rule_try_remove,
			pt_disjoint_finite_union_remove_rule_try_remove,
			pt_peel_union_remove_rule_try_remove,
		};
		static const RemoveRuleFn removeRules[] = {
			pt_subsumption_remove_rule_try_remove,
			pt_subtracted_mixed_remove_rule_try_remove,
			pt_shape_remove_rule_try_remove,
			pt_type_remove_rule_try_remove,
			pt_finite_types_remove_rule_try_remove,
		};
		if (isInstance(typeToRemove, pt_ce_union_type)) {
			for (RemoveRuleFn rule : unionRemoveRules) {
				zv::Val removed = rule(fromType, typeToRemove);
				PT_FAIL_IF_UNDEF(removed);
				if (!isNullVal(removed)) return removed;
			}

			return copy(fromType);
		}

		for (RemoveRuleFn rule : removeRules) {
			zv::Val removed = rule(fromType, typeToRemove);
			PT_FAIL_IF_UNDEF(removed);
			if (!isNullVal(removed)) return removed;
		}

		return copy(fromType);
	}

	static zv::Val removeNull(zval *type)
	{
		int contains = containsNull(type);
		PT_FAIL_IF_NEG(contains);
		if (contains) {
			zv::Val null = nullType();
			PT_FAIL_IF_UNDEF(null);
			return remove(type, null.raw());
		}

		return copy(type);
	}

	/* -1 = pending exception */
	static int containsNull(zval *type)
	{
		if (isInstance(type, pt_ce_union_type)) {
			zv::Val innerTypes = getTypes(type);
			if (UNEXPECTED(innerTypes.isUndef())) return -1;
			for (zv::ArrayEntry entry : zv::ArrRef(innerTypes.raw())) {
				int isNull = isYes(entry.value().deref().raw(), PT_OP_IS_NULL);
				if (UNEXPECTED(isNull < 0)) return -1;
				if (isNull) return 1;
			}

			return 0;
		}

		return isInstance(type, pt_ce_null_type) ? 1 : 0;
	}

	/* }}} */

	static zv::Val widen(zval *type)
	{
		/* no member is an array */
		zend_long kinds = kindMaskOf(type);
		PT_FAIL_IF_NEG(kinds);
		if ((kinds & PT_KIND_ARRAY) == 0) {
			return copy(type);
		}

		TypeList types;
		int plainUnion = isPlainUnion(type);
		PT_FAIL_IF_NEG(plainUnion);
		if (plainUnion) {
			zv::Val members = getTypes(type);
			PT_FAIL_IF_UNDEF(members);
			listFromArray(members.raw(), types);
		} else {
			types.push_back(copy(type));
		}
		TypeList arrayTypes;
		TypeList otherTypes;
		for (zv::Val &member : types) {
			int isArray = isYes(member.raw(), PT_OP_IS_ARRAY);
			PT_FAIL_IF_NEG(isArray);
			if (isArray) {
				int lateResolvable = isInstanceMap(member.raw(), PT_CLASS_LATE_RESOLVABLE_TYPE);
				PT_FAIL_IF_NEG(lateResolvable);
				int recursive = lateResolvable ? 0 : isInstanceMap(member.raw(), PT_CLASS_RECURSIVE_TYPE);
				PT_FAIL_IF_NEG(recursive);
				int recursiveReference = lateResolvable || recursive ? 0 : isInstanceMap(member.raw(), PT_CLASS_RECURSIVE_TYPE_REFERENCE);
				PT_FAIL_IF_NEG(recursiveReference);
				if (!lateResolvable && !recursive && !recursiveReference) {
					arrayTypes.push_back(std::move(member));
					continue;
				}
			}
			otherTypes.push_back(std::move(member));
		}
		if (arrayTypes.empty()) {
			return copy(type);
		}

		bool bleedingEdge;
		if (UNEXPECTED(!pt_is_bleeding_edge(bleedingEdge))) return zv::Val();
		int withinLimit = arrayWideningIsWithinLimit(arrayTypes);
		PT_FAIL_IF_NEG(withinLimit);
		if (withinLimit) {
			int generalWithinLimit = bleedingEdge ? generalArraysWithinLimit(arrayTypes) : 1;
			PT_FAIL_IF_NEG(generalWithinLimit);
			if (generalWithinLimit) {
				return copy(type);
			}
		}

		TypeList widenedTypes;
		widenedTypes.reserve(otherTypes.size() + arrayTypes.size());
		for (zv::Val &member : otherTypes) {
			widenedTypes.push_back(std::move(member));
		}
		for (zv::Val &member : arrayTypes) {
			widenedTypes.push_back(std::move(member));
		}
		zval noGroups;
		ZVAL_EMPTY_ARRAY(&noGroups);
		if (bleedingEdge) {
			for (const NativeUnionRule *rule : widenRulesBleedingEdge) {
				if (UNEXPECTED(!unionRuleApply(*rule, widenedTypes, &noGroups))) return zv::Val();
			}
		} else {
			for (const NativeUnionRule *rule : widenRulesDefault) {
				if (UNEXPECTED(!unionRuleApply(*rule, widenedTypes, &noGroups))) return zv::Val();
			}
		}

		zv::Val widened = union_((uint32_t) widenedTypes.size(), argvOf(widenedTypes));
		PT_FAIL_IF_UNDEF(widened);
		if (isInstance(type, pt_ce_benevolent_union_type)) {
			return pt_union_to_benevolent(widened.raw());
		}

		return widened;
	}

	/* the twin's early return for a join without arrays is the one widen()
	 * starts with: it saves a userland call there */
	static zv::Val widenJoin(zval *join, HashTable *types)
	{
		zv::Val widened = widen(join);
		PT_FAIL_IF_UNDEF(widened);
		if (Z_OBJ_P(widened.raw()) == Z_OBJ_P(join)) {
			return widened;
		}

		for (zv::ArrayEntry entry : zv::TableRef(types)) {
			zval *type = entry.value().deref().raw();
			if (UNEXPECTED(!requireObjects(1, type))) return zv::Val();
			int asBig = phpstanturbo::arrays::isAsBigAs(type, join);
			PT_FAIL_IF_NEG(asBig);
			if (asBig) {
				return copy(join);
			}
		}

		return widened;
	}

	static zv::Val union_(uint32_t argc, zval *argv)
	{
		bool enabled;
		if (UNEXPECTED(!cacheEnabled(enabled))) return zv::Val();
		if (enabled) return pt_type_combinator_cache_union(argc, argv);

		return doUnion(argc, argv);
	}

	/* {{{ joinValues(), joinNarrowedValues(), witnessAbsorbedTypes() */

	static zv::Val joinValues(uint32_t argc, zval *argv)
	{
		zv::Val unioned = union_(argc, argv);
		PT_FAIL_IF_UNDEF(unioned);
		if (!isInstance(unioned.raw(), pt_ce_mixed_type) || !holdsWitnessType(unioned.raw()) || argc < 2) {
			return unioned;
		}

		return witnessAbsorbedTypes(unioned.raw(), argc, argv);
	}

	/* the types and, at the same index, the type each was narrowed from
	 * (NULL, a null zval or UNDEF for none) */
	static zv::Val joinNarrowedValues(uint32_t argc, zval *types, zval **narrowedFromTypes)
	{
		zv::Val unioned = union_(argc, types);
		PT_FAIL_IF_UNDEF(unioned);
		if (!isInstance(unioned.raw(), pt_ce_mixed_type) || !holdsWitnessType(unioned.raw()) || argc < 2) {
			return unioned;
		}

		TypeList witnessSources;
		witnessSources.reserve(argc);
		for (uint32_t i = 0; i < argc; i++) {
			zval *narrowedFrom = narrowedFromTypes[i];
			if (narrowedFrom != NULL) {
				ZVAL_DEREF(narrowedFrom);
			}
			if (narrowedFrom != NULL && isInstance(narrowedFrom, pt_ce_mixed_type) && holdsWitnessType(narrowedFrom)) {
				zv::Val witnessType = call(narrowedFrom, PT_LC("getwitnesstype"));
				PT_FAIL_IF_UNDEF(witnessType);
				zv::Val narrowedWitness;
				if (isNullVal(witnessType)) {
					narrowedWitness = zv::Val::null();
				} else {
					zv::Args args{witnessType.raw(), &types[i]};
					narrowedWitness = pt_type_combinator_intersect(2, args);
					PT_FAIL_IF_UNDEF(narrowedWitness);
				}
				zv::Val type = mixedTypeWithWitness(narrowedWitness.raw());
				PT_FAIL_IF_UNDEF(type);
				witnessSources.push_back(std::move(type));
				continue;
			}
			witnessSources.push_back(copy(&types[i]));
		}

		return witnessAbsorbedTypes(unioned.raw(), (uint32_t) witnessSources.size(), argvOf(witnessSources));
	}

	/* a plain mixed or error keeps a witness type; a template or another
	 * mixed of its own kind does not */
	static bool holdsWitnessType(zval *type)
	{
		return isExactly(type, pt_ce_mixed_type) || isExactly(type, pt_ce_error_type);
	}

	/* TypeTraverser::map()'s callback dropping the witness of a witness */
	static void dropNestedWitnessCallback(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) state0;
		(void) state1;
		if (UNEXPECTED(argc < 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: a TypeTraverser callback expects a Type and the traverse callable");
			return;
		}
		zval *type = &argv[0];
		if (isInstance(type, pt_ce_mixed_type) && holdsWitnessType(type)) {
			zv::Val witnessType = call(type, PT_LC("getwitnesstype"));
			if (UNEXPECTED(witnessType.isUndef())) return;
			if (!isNullVal(witnessType)) {
				zv::Args args{zv::null};
				zv::Val changed = call(type, PT_LC("changewitnesstype"), 1, args);
				if (UNEXPECTED(changed.isUndef())) return;
				changed.intoReturnValue(return_value);
				return;
			}
		}

		zval traversed;
		if (UNEXPECTED(!pt_type_traverser_traverse(&traversed, &argv[1], type))) return;
		ZVAL_COPY_VALUE(return_value, &traversed);
	}

	static zv::Val witnessAbsorbedTypes(zval *unioned, uint32_t argc, zval *argv)
	{
		bool bleedingEdge;
		if (UNEXPECTED(!pt_is_bleeding_edge(bleedingEdge))) return zv::Val();
		if (!bleedingEdge) {
			return copy(unioned);
		}

		TypeList witnessTypes;
		for (uint32_t i = 0; i < argc; i++) {
			zval *type = &argv[i];
			TypeList members;
			int plainUnion = isPlainUnion(type);
			PT_FAIL_IF_NEG(plainUnion);
			if (plainUnion && !isInstance(type, pt_ce_benevolent_union_type)) {
				zv::Val innerTypes = getTypes(type);
				PT_FAIL_IF_UNDEF(innerTypes);
				listFromArray(innerTypes.raw(), members);
			} else {
				members.push_back(copy(type));
			}
			for (zv::Val &member : members) {
				if (isInstance(member.raw(), pt_ce_mixed_type) && holdsWitnessType(member.raw())) {
					zv::Val witnessType = call(member.raw(), PT_LC("getwitnesstype"));
					PT_FAIL_IF_UNDEF(witnessType);
					if (!isNullVal(witnessType)) {
						witnessTypes.push_back(std::move(witnessType));
					}
					continue;
				}

				if (isInstance(member.raw(), pt_ce_mixed_type) || isInstance(member.raw(), pt_ce_never_type) || isInstance(member.raw(), pt_ce_unresolved_template_argument_type)) {
					continue;
				}
				int accessory = isInstanceMap(member.raw(), PT_CLASS_ACCESSORY_TYPE);
				PT_FAIL_IF_NEG(accessory);
				if (accessory) {
					continue;
				}

				witnessTypes.push_back(std::move(member));
			}
		}

		/* a witness of a witness would grow with every loop iteration that wraps the value */
		zv::Val witnessType = zv::Val::null();
		if (!witnessTypes.empty()) {
			zv::Val unionedWitness = unionOf(witnessTypes);
			PT_FAIL_IF_UNDEF(unionedWitness);
			zv::Val callback = pt_type_native_callback(dropNestedWitnessCallback, NULL, NULL);
			PT_FAIL_IF_UNDEF(callback);
			witnessType = pt_type_traverser_map_of(unionedWitness.raw(), callback.raw());
			PT_FAIL_IF_UNDEF(witnessType);
		}
		zv::Val unionWitness = call(unioned, PT_LC("getwitnesstype"));
		PT_FAIL_IF_UNDEF(unionWitness);
		/* $witnessType === $union->getWitnessType(), or both a type and equal
		 * (the getter answers the same slot each time the twin asks it) */
		if ((isNullVal(witnessType) && isNullVal(unionWitness)) || sameObject(witnessType.raw(), unionWitness.raw())) {
			return copy(unioned);
		}
		if (!isNullVal(witnessType) && !isNullVal(unionWitness)) {
			int equal = typeEquals(witnessType.raw(), unionWitness.raw());
			PT_FAIL_IF_NEG(equal);
			if (equal) {
				return copy(unioned);
			}
		}

		return call(unioned, PT_LC("changewitnesstype"), 1, witnessType.raw());
	}

	/* }}} */

	/* {{{ doUnion() */

	/* an unresolved template argument of one site, by spl_object_id($site) .
	 * '#' . $templateName, in the order the keys were first added */
	typedef std::vector<std::pair<std::string, zv::Val>> MarkerMap;

	static zv::Val doUnion(uint32_t argc, zval *argv)
	{
		if (argc == 0) {
			return newNeverType();
		}

		/* Fast path for single non-union type */
		if (argc == 1) {
			zval *singleType = &argv[0];
			/* a union is normalized already */
			if (isInstance(singleType, pt_ce_union_type)) {
				return copy(singleType);
			}
			int isArray = isYes(singleType, PT_OP_IS_ARRAY);
			PT_FAIL_IF_NEG(isArray);
			if (!isArray) {
				return copy(singleType);
			}
		}

		/* Fast path for common 2-type cases */
		if (argc == 2) {
			zval *a = &argv[0];
			zval *b = &argv[1];

			/* union(never, X) = X and union(X, never) = X */
			int never = isImplicitNever(a);
			PT_FAIL_IF_NEG(never);
			if (never) return copy(b);
			never = isImplicitNever(b);
			PT_FAIL_IF_NEG(never);
			if (never) return copy(a);

			/* union(mixed, X) = mixed (non-explicit, non-template, no subtracted) */
			int mixed = isPlainMixed(a);
			PT_FAIL_IF_NEG(mixed);
			if (mixed) return copy(a);
			mixed = isPlainMixed(b);
			PT_FAIL_IF_NEG(mixed);
			if (mixed) return copy(b);

			/* union(X, X) = X — for equal array operands, not just identical
			 * ones (the twin explains why equal non-array operands are left to
			 * findAbsorbingOperand() and the rules) */
			if (sameObject(a, b)) {
				return copy(a);
			}
			int equal = typeEquals(a, b);
			PT_FAIL_IF_NEG(equal);
			if (equal) {
				int isArray = isYes(a, PT_OP_IS_ARRAY);
				PT_FAIL_IF_NEG(isArray);
				if (isArray) return copy(a);
			}

			/* union(A, B) = A when A holds B, as `float|int` holds `0` */
			zv::Val absorbing = findAbsorbingOperand(a, b);
			PT_FAIL_IF_UNDEF(absorbing);
			if (!isNullVal(absorbing)) {
				return absorbing;
			}
		}

		/* A member passed more than once contributes nothing; dropping the
		 * repeats up front keeps the pairwise comparison below from paying for
		 * them (array_values() of a shape unions the same value type per slot). */
		TypeList types;
		types.reserve(argc);
		if (argc > 2) {
			std::vector<zend_object *> seenTypes;
			seenTypes.reserve(argc);
			HashTable seenIds;
			bool useTable = argc > UNIQUE_SCAN_LIMIT;
			if (useTable) {
				zend_hash_init(&seenIds, argc, NULL, NULL, 0);
			}
			for (uint32_t i = 0; i < argc; i++) {
				zend_object *object = Z_OBJ(argv[i]);
				bool seen = false;
				if (useTable) {
					zval marker;
					ZVAL_TRUE(&marker);
					seen = zend_hash_index_add(&seenIds, (zend_ulong) object->handle, &marker) == NULL;
				} else {
					for (zend_object *seenObject : seenTypes) {
						if (seenObject == object) {
							seen = true;
							break;
						}
					}
					seenTypes.push_back(object);
				}
				if (seen) continue;
				types.push_back(copy(&argv[i]));
			}
			if (useTable) {
				zend_hash_destroy(&seenIds);
			}
			if (types.size() == 1) {
				return std::move(types[0]);
			}
			if (types.size() == 2) {
				return union2(types[0].raw(), types[1].raw());
			}
		} else {
			for (uint32_t i = 0; i < argc; i++) {
				types.push_back(copy(&argv[i]));
			}
		}

		std::vector<zv::Val> alreadyNormalized;

		/* the benevolent members, by identity, in the order first seen */
		std::vector<zend_object *> benevolentTypes;
		size_t neverCount = 0;
		MarkerMap markers;
		/* transform A | (B | C) to A | B | C - in one pass, a union's members are
		 * never unions, implicit never or implicit mixed themselves */
		TypeList flattenedTypes;
		flattenedTypes.reserve(types.size());
		for (zv::Val &typeVal : types) {
			zval *type = typeVal.raw();
			int mixed = isPlainMixed(type);
			PT_FAIL_IF_NEG(mixed);
			if (mixed) {
				return copy(type);
			}
			int marker = isMarker(type);
			PT_FAIL_IF_NEG(marker);
			if (marker) {
				if (UNEXPECTED(!addMarker(markers, type))) return zv::Val();
				continue;
			}
			int never = isImplicitNever(type);
			PT_FAIL_IF_NEG(never);
			if (never) {
				neverCount++;
				flattenedTypes.push_back(copy(type));
				continue;
			}
			if (isInstance(type, pt_ce_benevolent_union_type)) {
				int templated = isTemplate(type);
				PT_FAIL_IF_NEG(templated);
				if (templated) {
					flattenedTypes.push_back(copy(type));
					continue;
				}
				zv::Val innerTypes = getTypes(type);
				PT_FAIL_IF_UNDEF(innerTypes);
				for (zv::ArrayEntry entry : zv::ArrRef(innerTypes.raw())) {
					zval *benevolentInnerType = entry.value().deref().raw();
					bool known = false;
					for (zend_object *benevolentType : benevolentTypes) {
						if (benevolentType == Z_OBJ_P(benevolentInnerType)) {
							known = true;
							break;
						}
					}
					if (!known) {
						benevolentTypes.push_back(Z_OBJ_P(benevolentInnerType));
					}
					flattenedTypes.push_back(copy(benevolentInnerType));
				}
				continue;
			}
			int plainUnion = isPlainUnion(type);
			PT_FAIL_IF_NEG(plainUnion);
			if (!plainUnion) {
				flattenedTypes.push_back(copy(type));
				continue;
			}

			zv::Val typesInner = getTypes(type);
			PT_FAIL_IF_UNDEF(typesInner);
			for (zv::ArrayEntry entry : zv::ArrRef(typesInner.raw())) {
				zval *innerType = entry.value().deref().raw();
				int innerMarker = isMarker(innerType);
				PT_FAIL_IF_NEG(innerMarker);
				if (innerMarker) {
					if (UNEXPECTED(!addMarker(markers, innerType))) return zv::Val();
					continue;
				}
				flattenedTypes.push_back(copy(innerType));
			}
			alreadyNormalized.push_back(std::move(typesInner));
		}
		if (!markers.empty()) {
			zv::Val rest = unionOf(flattenedTypes);
			PT_FAIL_IF_UNDEF(rest);
			return unionWithMarkers(rest.raw(), markers);
		}
		types = std::move(flattenedTypes);

		/* Bulk-remove implicit NeverTypes (skipped during the loop above) */
		if (neverCount > 0) {
			if (neverCount == types.size()) {
				return newNeverType();
			}

			TypeList filtered;
			filtered.reserve(types.size() - neverCount);
			for (zv::Val &type : types) {
				int never = isImplicitNever(type.raw());
				PT_FAIL_IF_NEG(never);
				if (never) continue;
				filtered.push_back(std::move(type));
			}
			types = std::move(filtered);

			if (types.empty()) {
				return newNeverType();
			}
			if (types.size() == 1) {
				int isArray = isYes(types[0].raw(), PT_OP_IS_ARRAY);
				PT_FAIL_IF_NEG(isArray);
				if (!isArray) return std::move(types[0]);
			}
			if (types.size() == 2) {
				return union2(types[0].raw(), types[1].raw());
			}
		}

		if (types.empty()) {
			return newNeverType();
		}

		if (types.size() == 1) {
			int isArray = isYes(types[0].raw(), PT_OP_IS_ARRAY);
			PT_FAIL_IF_NEG(isArray);
			if (!isArray) return std::move(types[0]);
		}

		/* the kinds of the members, never - of no values - overlapping every kind,
		 * and of those that are not one constant scalar value */
		zend_long kindMask = 0;
		zend_long nonConstantKindMask = 0;
		for (zv::Val &type : types) {
			zend_long memberKindMask = kindMaskOf(type.raw());
			PT_FAIL_IF_NEG(memberKindMask);
			if (memberKindMask == 0) {
				memberKindMask = PT_KIND_ALL;
			}
			kindMask |= memberKindMask;
			zend_long valuesCount = constantScalarValuesCount(type.raw());
			PT_FAIL_IF_NEG(valuesCount);
			if (valuesCount == 1) {
				continue;
			}
			nonConstantKindMask |= memberKindMask;
		}
		bool bleedingEdge;
		if (UNEXPECTED(!pt_is_bleeding_edge(bleedingEdge))) return zv::Val();
		/* the groups as the PHP array the rules take, built once the first
		 * rule applies */
		zv::Val normalizedGroups;
		const NativeUnionRule *const *rules = bleedingEdge ? unionRulesBleedingEdge : unionRulesDefault;
		size_t rulesCount = bleedingEdge ? std::size(unionRulesBleedingEdge) : std::size(unionRulesDefault);
		for (size_t i = 0; i < rulesCount; i++) {
			const NativeUnionRule &rule = *rules[i];
			if ((rule.traits.kindMask & (rule.traits.mergesConstantScalarValues ? kindMask : nonConstantKindMask)) == 0) {
				continue;
			}
			if (normalizedGroups.isUndef()) {
				zv::Arr groups = zv::Arr::create((uint32_t) alreadyNormalized.size());
				for (zv::Val &group : alreadyNormalized) {
					groups.push(group.ref());
				}
				normalizedGroups = zv::Val(std::move(groups));
			}
			if (UNEXPECTED(!unionRuleApply(rule, types, normalizedGroups.raw()))) return zv::Val();
		}
		if (types.size() == 1) {
			return std::move(types[0]);
		}

		if (!benevolentTypes.empty()) {
			bool allBenevolent = true;
			for (zv::Val &type : types) {
				/* the input types keep the benevolent members alive, so their ids stay unique */
				bool isBenevolentMember = false;
				for (zend_object *benevolentType : benevolentTypes) {
					if (benevolentType == Z_OBJ_P(type.raw())) {
						isBenevolentMember = true;
						break;
					}
				}
				if (isBenevolentMember) continue;

				/* a member that absorbed a benevolent member stays benevolent,
				 * like int absorbing int<1, max> from (int<1, max>|string) and 0 */
				bool absorbed = false;
				for (zend_object *benevolentType : benevolentTypes) {
					zval benevolentZv;
					ZVAL_OBJ(&benevolentZv, benevolentType);
					int holdsIt = holds(type.raw(), &benevolentZv);
					PT_FAIL_IF_NEG(holdsIt);
					if (holdsIt) {
						absorbed = true;
						break;
					}
				}
				if (absorbed) continue;

				allBenevolent = false;
				break;
			}

			if (allBenevolent) {
				return benevolentUnionType(types, true);
			}
		}

		return unionType(types, true);
	}

	/* the union of two operands when it is known without the rules (see the
	 * twin); a null zval otherwise, UNDEF = pending exception */
	static zv::Val findAbsorbingOperand(zval *a, zval *b)
	{
		zend_long aKinds = kindMaskOf(a);
		PT_FAIL_IF_NEG(aKinds);
		zend_long bKinds = kindMaskOf(b);
		PT_FAIL_IF_NEG(bKinds);
		bool aIsUnion = isInstance(a, pt_ce_union_type);
		bool bIsUnion = isInstance(b, pt_ce_union_type);
		bool aIsMarker = isInstance(a, pt_ce_unresolved_template_argument_type);
		bool bIsMarker = isInstance(b, pt_ce_unresolved_template_argument_type);
		if (
			(aKinds & bKinds) == 0
			&& aKinds != 0
			&& bKinds != 0
			&& ((aKinds | bKinds) & PT_KIND_ARRAY) == 0
			/* true and false merge into bool */
			&& ((aKinds & PT_KIND_BOOL) == 0 || (bKinds & PT_KIND_BOOL) == 0)
			&& !aIsUnion
			&& !bIsUnion
			&& !aIsMarker
			&& !bIsMarker
		) {
			/* values of different kinds never merge into one member */
			return unionType2(a, b, true);
		}
		if (
			(aKinds & bKinds) == 0
			|| ((aKinds | bKinds) & PT_KIND_ARRAY) != 0
			|| aIsMarker
			|| bIsMarker
		) {
			return zv::Val::null();
		}

		if (aIsUnion || bIsUnion) {
			zv::Val result = unionWithNormalizedUnion(a, b, false);
			if (!result.isUndef() && isNullVal(result)) {
				result = unionWithNormalizedUnion(b, a, true);
			}
			if (!result.isUndef() && isNullVal(result)) {
				result = unionHeldByOperand(a, b);
			}
			if (!result.isUndef() && isNullVal(result)) {
				result = unionHeldByOperand(b, a);
			}
			return result;
		}
		int aApart = isValueApartFromSingleValues(a);
		PT_FAIL_IF_NEG(aApart);
		if (aApart) {
			int bApart = isValueApartFromSingleValues(b);
			PT_FAIL_IF_NEG(bApart);
			if (bApart) {
				zv::Val aKey = singleValueGetValueKey(a);
				PT_FAIL_IF_UNDEF(aKey);
				zv::Val bKey = singleValueGetValueKey(b);
				PT_FAIL_IF_UNDEF(bKey);
				if (!zend_is_identical(aKey.raw(), bKey.raw())) {
					return unionType2(a, b, true);
				}
			}
		}

		int aHoldsB = holds(a, b);
		PT_FAIL_IF_NEG(aHoldsB);
		int bHoldsA = holds(b, a);
		PT_FAIL_IF_NEG(bHoldsA);
		if (aHoldsB != bHoldsA) {
			return copy(aHoldsB ? a : b);
		}
		if (!aHoldsB) {
			return zv::Val::null();
		}
		zv::Val merged = call(a, PT_LC("tryunion"), 1, b);
		PT_FAIL_IF_UNDEF(merged);
		if (!isNullVal(merged)) {
			return zv::Val::null();
		}
		merged = call(b, PT_LC("tryunion"), 1, a);
		PT_FAIL_IF_UNDEF(merged);
		if (!isNullVal(merged)) {
			return zv::Val::null();
		}

		/* two values SingleValueUnionRule keeps apart, as -0.0 and 0.0 */
		zv::Val aKey = singleValueGetValueKey(a);
		PT_FAIL_IF_UNDEF(aKey);
		zv::Val bKey = singleValueGetValueKey(b);
		PT_FAIL_IF_UNDEF(bKey);
		if (!isNullVal(aKey) && !isNullVal(bKey) && !zend_is_identical(aKey.raw(), bKey.raw())) {
			return zv::Val::null();
		}

		return copy(b);
	}

	/* the union of a normalized union and another operand that one of its
	 * members holds (see the twin); a null zval otherwise, UNDEF = pending
	 * exception */
	static zv::Val unionWithNormalizedUnion(zval *unionOperand, zval *other, bool otherFirst)
	{
		if (!isInstance(unionOperand, pt_ce_union_type) || isInstance(other, pt_ce_union_type)) {
			return zv::Val::null();
		}
		int templated = isTemplate(unionOperand);
		PT_FAIL_IF_NEG(templated);
		if (templated) {
			return zv::Val::null();
		}

		zend_long otherKinds = kindMaskOf(other);
		PT_FAIL_IF_NEG(otherKinds);
		int canAddValue = isValueApartFromSingleValues(other);
		PT_FAIL_IF_NEG(canAddValue);
		bool canAdd = canAddValue != 0;
		zv::Val otherValues = zv::Val::null();
		if (canAdd) {
			otherValues = pt_type_op(Z_OBJ_P(other), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
			PT_FAIL_IF_UNDEF(otherValues);
		}
		zval *otherValue = NULL;
		if (!isNullVal(otherValues)) {
			otherValue = Z_TYPE_P(otherValues.raw()) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(otherValues.raw()), 0) : NULL;
			if (UNEXPECTED(otherValue == NULL)) {
				zend_throw_error(NULL, "phpstan_turbo: TypeCombinator: undefined array key 0");
				return zv::Val();
			}
			ZVAL_DEREF(otherValue);
			if (Z_TYPE_P(otherValue) == IS_DOUBLE) {
				/* -0.0 === 0.0 and NAN !== NAN, the value keys tell floats apart */
				otherValue = NULL;
			}
		}
		zv::Val otherKey = singleValueGetValueKey(other);
		PT_FAIL_IF_UNDEF(otherKey);
		zv::Val members = getTypes(unionOperand);
		PT_FAIL_IF_UNDEF(members);
		for (zv::ArrayEntry entry : zv::ArrRef(members.raw())) {
			zval *member = entry.value().deref().raw();
			/* a member of other kinds neither holds the value nor merges with it */
			zend_long memberKinds = kindMaskOf(member);
			PT_FAIL_IF_NEG(memberKinds);
			if ((memberKinds & otherKinds) == 0) {
				continue;
			}
			if (otherValue != NULL) {
				int memberIsValue = isYes(member, PT_OP_IS_CONSTANT_SCALAR_VALUE);
				PT_FAIL_IF_NEG(memberIsValue);
				if (memberIsValue) {
					zv::Val memberValues = pt_type_op(Z_OBJ_P(member), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
					PT_FAIL_IF_UNDEF(memberValues);
					/* a single value holds only its own value */
					if (Z_TYPE_P(memberValues.raw()) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(memberValues.raw())) == 1) {
						zval *memberValue = zend_hash_index_find(Z_ARRVAL_P(memberValues.raw()), 0);
						if (UNEXPECTED(memberValue == NULL)) {
							zend_throw_error(NULL, "phpstan_turbo: TypeCombinator: undefined array key 0");
							return zv::Val();
						}
						ZVAL_DEREF(memberValue);
						if (!zend_is_identical(memberValue, otherValue)) {
							continue;
						}
					}
				}
			}
			int memberHolds = holds(member, other);
			PT_FAIL_IF_NEG(memberHolds);
			bool keysAgree = true;
			if (memberHolds && !isNullVal(otherKey)) {
				/* two values SingleValueUnionRule keeps apart, as -0.0 and 0.0 */
				zv::Val memberKey = singleValueGetValueKey(member);
				PT_FAIL_IF_UNDEF(memberKey);
				keysAgree = zend_is_identical(isNullVal(memberKey) ? otherKey.raw() : memberKey.raw(), otherKey.raw());
			}
			if (memberHolds && keysAgree) {
				/* a member the rules would merge with the operand into another type,
				 * as a star projection with its class written without type arguments */
				zv::Val merged = call(member, PT_LC("tryunion"), 1, other);
				PT_FAIL_IF_UNDEF(merged);
				if (isNullVal(merged)) {
					merged = call(other, PT_LC("tryunion"), 1, member);
					PT_FAIL_IF_UNDEF(merged);
				}
				if (!isNullVal(merged) && !sameObject(merged.raw(), member)) {
					int equal = typeEquals(member, merged.raw());
					PT_FAIL_IF_NEG(equal);
					if (!equal) {
						return zv::Val::null();
					}
				}

				return copy(unionOperand);
			}
			if (canAdd) {
				int memberIsValue = isYes(member, PT_OP_IS_CONSTANT_SCALAR_VALUE);
				PT_FAIL_IF_NEG(memberIsValue);
				int singleValue = memberIsValue ? singleValueIsSingleValue(member) : 0;
				PT_FAIL_IF_NEG(singleValue);
				canAdd = memberIsValue && singleValue;
			}
		}
		if (!canAdd) {
			return zv::Val::null();
		}

		/* a benevolent union with a value apart from its members is a plain one */
		TypeList combined;
		if (otherFirst) {
			combined.push_back(copy(other));
		}
		listFromArray(members.raw(), combined);
		if (!otherFirst) {
			combined.push_back(copy(other));
		}
		return unionType(combined, true);
	}

	/* the operand that holds a plain normalized union (see the twin); a null
	 * zval otherwise, UNDEF = pending exception */
	static zv::Val unionHeldByOperand(zval *operand, zval *unionOperand)
	{
		if (
			isInstance(operand, pt_ce_union_type)
			|| !isExactly(unionOperand, pt_ce_union_type)
		) {
			return zv::Val::null();
		}
		int operandIsValue = isYes(operand, PT_OP_IS_CONSTANT_SCALAR_VALUE);
		PT_FAIL_IF_NEG(operandIsValue);
		if (operandIsValue) {
			return zv::Val::null();
		}

		/* it holds the union when it holds every member, asked until one is not */
		zv::Val members = getTypes(unionOperand);
		PT_FAIL_IF_UNDEF(members);
		for (zv::ArrayEntry entry : zv::ArrRef(members.raw())) {
			int holdsMember = holds(operand, entry.value().deref().raw());
			PT_FAIL_IF_NEG(holdsMember);
			if (!holdsMember) {
				return zv::Val::null();
			}
		}

		zv::Val finiteTypes = call(operand, PT_LC("getfinitetypes"));
		PT_FAIL_IF_UNDEF(finiteTypes);
		if (Z_TYPE_P(finiteTypes.raw()) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(finiteTypes.raw())) != 0) {
			int unionHolds = holds(unionOperand, operand);
			PT_FAIL_IF_NEG(unionHolds);
			if (unionHolds) {
				return zv::Val::null();
			}
		}

		return copy(operand);
	}

	/* a constant scalar that never merges with another single value; -1 =
	 * pending exception */
	static int isValueApartFromSingleValues(zval *type)
	{
		zend_long kinds = kindMaskOf(type);
		if (UNEXPECTED(kinds < 0)) return -1;
		if ((kinds & PT_KIND_BOOL) != 0) return 0;
		int isValue = isYes(type, PT_OP_IS_CONSTANT_SCALAR_VALUE);
		if (UNEXPECTED(isValue <= 0)) return isValue;
		int singleValue = singleValueIsSingleValue(type);
		if (UNEXPECTED(singleValue <= 0)) return singleValue;
		zv::Val hasTemplate = pt_type_op(Z_OBJ_P(type), PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE, 0, NULL);
		if (UNEXPECTED(hasTemplate.isUndef())) return -1;
		return zend_is_true(hasTemplate.raw()) ? 0 : 1;
	}

	/* an unresolved template argument is a variable of its site (see the
	 * twin); false = pending exception */
	[[nodiscard]] static bool addMarker(MarkerMap &markers, zval *marker)
	{
		zval *site = pt_unresolved_template_argument_type_site(marker);
		if (UNEXPECTED(site == NULL)) return false;
		zv::Val templateName = pt_unresolved_template_argument_type_get_template_name(marker);
		if (UNEXPECTED(templateName.isUndef())) return false;
		if (UNEXPECTED(Z_TYPE_P(site) != IS_OBJECT || Z_TYPE_P(templateName.raw()) != IS_STRING)) {
			zend_throw_error(NULL, "phpstan_turbo: an unresolved template argument without a site or a template name");
			return false;
		}
		std::string key = std::to_string(Z_OBJ_HANDLE_P(site));
		key += '#';
		key.append(Z_STRVAL_P(templateName.raw()), Z_STRLEN_P(templateName.raw()));
		zv::Val *existing = NULL;
		for (auto &entry : markers) {
			if (entry.first == key) {
				existing = &entry.second;
				break;
			}
		}
		if (existing == NULL) {
			markers.emplace_back(std::move(key), copy(marker));
			return true;
		}
		if (sameObject(existing->raw(), marker)) {
			*existing = copy(marker);
			return true;
		}

		zv::Val existingInitial = pt_unresolved_template_argument_type_get_initial_type(existing->raw());
		if (UNEXPECTED(existingInitial.isUndef())) return false;
		zv::Val initial = pt_unresolved_template_argument_type_get_initial_type(marker);
		if (UNEXPECTED(initial.isUndef())) return false;
		if (isNullVal(existingInitial) || isNullVal(initial)) {
			/* nothing inferred stands for the template's default or bound */
			if (!isNullVal(existingInitial)) {
				*existing = copy(marker);
			}
			return true;
		}

		zv::Val unionedInitial = union2(existingInitial.raw(), initial.raw());
		if (UNEXPECTED(unionedInitial.isUndef())) return false;
		zv::Val widened = pt_unresolved_template_argument_type_with_initial_type(existing->raw(), unionedInitial.raw());
		if (UNEXPECTED(widened.isUndef())) return false;
		*existing = std::move(widened);
		return true;
	}

	static zv::Val unionWithMarkers(zval *rest, MarkerMap &markers)
	{
		if (isInstance(rest, pt_ce_mixed_type) && !isInstance(rest, pt_ce_template_mixed_type)) {
			zv::Val subtracted = pt_type_op(Z_OBJ_P(rest), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
			PT_FAIL_IF_UNDEF(subtracted);
			if (isNullVal(subtracted)) {
				return copy(rest);
			}
		}

		TypeList members;
		int plainUnion = 0;
		if (!isInstance(rest, pt_ce_never_type)) {
			plainUnion = isPlainUnion(rest);
			PT_FAIL_IF_NEG(plainUnion);
			if (plainUnion) {
				zv::Val restMembers = getTypes(rest);
				PT_FAIL_IF_UNDEF(restMembers);
				listFromArray(restMembers.raw(), members);
			} else {
				members.push_back(copy(rest));
			}
		}
		for (auto &entry : markers) {
			members.push_back(copy(entry.second.raw()));
		}
		if (members.size() == 1) {
			return std::move(members[0]);
		}
		if (isInstance(rest, pt_ce_benevolent_union_type)) {
			int templated = isTemplate(rest);
			PT_FAIL_IF_NEG(templated);
			if (!templated) {
				return benevolentUnionType(members, true);
			}
		}

		return unionType(members, true);
	}

	/* }}} */

	/* {{{ countConstantArrayValueTypes() */

	/* the twin's `&$count` and `&$countsByType`: the count per type seen, by
	 * spl_object_id(), and the types themselves, held so that their object
	 * ids are not reused */
	struct CountContext
	{
		zend_long count = 0;
		HashTable countsByType;
		zv::Val callback;

		CountContext() { zend_hash_init(&countsByType, 8, NULL, NULL, 0); }
		~CountContext() { zend_hash_destroy(&countsByType); }
		CountContext(const CountContext &) = delete;
		CountContext &operator=(const CountContext &) = delete;
		std::vector<zv::Val> held;
	};

	/* -1 = pending exception */
	static zend_long countConstantArrayValueTypes(zval *types)
	{
		TypeList list;
		listFromArray(types, list);
		return countConstantArrayValueTypes((uint32_t) list.size(), argvOf(list));
	}

	static zend_long countConstantArrayValueTypes(uint32_t argc, zval *argv)
	{
		CountContext context;
		for (uint32_t i = 0; i < argc; i++) {
			zval *type = &argv[i];
			if (UNEXPECTED(Z_TYPE_P(type) != IS_OBJECT)) {
				zend_throw_error(NULL, "Call to a member function isConstantScalarValue() on %s", zend_zval_value_name(type));
				return -1;
			}
			/* a constant scalar holds no other type */
			int isValue = isYes(type, PT_OP_IS_CONSTANT_SCALAR_VALUE);
			if (UNEXPECTED(isValue < 0)) return -1;
			if (isValue) continue;
			if (UNEXPECTED(!countConstantArrayValues(type, context))) return -1;
		}
		return context.count;
	}

	/* the inner types walked through Type::traverse() itself; false =
	 * pending exception */
	[[nodiscard]] static bool countConstantArrayValues(zval *type, CountContext &context)
	{
		zend_ulong id = (zend_ulong) Z_OBJ_HANDLE_P(type);
		zval *known = zend_hash_index_find(&context.countsByType, id);
		if (known != NULL) {
			context.count += Z_LVAL_P(known);
			return true;
		}

		zend_long countBefore = context.count;
		if (isInstance(type, pt_ce_constant_array_type)) {
			zv::Val valueTypes = pt_type_op(Z_OBJ_P(type), PT_OP_GET_VALUE_TYPES, 0, NULL);
			if (UNEXPECTED(valueTypes.isUndef())) return false;
			context.count += Z_TYPE_P(valueTypes.raw()) == IS_ARRAY ? (zend_long) zend_hash_num_elements(Z_ARRVAL_P(valueTypes.raw())) : 0;
		}

		if (context.callback.isUndef()) {
			zval contextPointer;
			ZVAL_LONG(&contextPointer, (zend_long) (uintptr_t) &context);
			context.callback = pt_type_native_callback(countConstantArrayValuesCallback, &contextPointer, NULL);
			if (UNEXPECTED(context.callback.isUndef())) return false;
		}
		zv::Val traversed = pt_type_op(Z_OBJ_P(type), PT_OP_TRAVERSE, 1, context.callback.raw());
		if (UNEXPECTED(traversed.isUndef())) return false;
		zval counted;
		ZVAL_LONG(&counted, context.count - countBefore);
		zend_hash_index_update(&context.countsByType, id, &counted);
		context.held.push_back(copy(type));
		return true;
	}

	/* the `static function (Type $innerType) use (&$count, &$countsByType)`
	 * countConstantArrayValues() hands to traverse() */
	static void countConstantArrayValuesCallback(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) state1;
		if (UNEXPECTED(argc < 1 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: a traverse() callback expects a Type");
			return;
		}
		CountContext *context = (CountContext *) (uintptr_t) Z_LVAL_P(state0);
		if (UNEXPECTED(!countConstantArrayValues(&argv[0], *context))) return;
		ZVAL_COPY(return_value, &argv[0]);
	}

	/* }}} */

	/* {{{ intersect() */

	/* get_class($type) is UnionType or BenevolentUnionType */
	static bool isPlainOrBenevolentUnion(zval *type)
	{
		return isExactly(type, pt_ce_union_type) || isExactly(type, pt_ce_benevolent_union_type);
	}

	/* the identity-keyed set intersection of two unions of finite values; a
	 * null zval when the fast path does not apply, UNDEF = pending exception */
	static zv::Val intersectFiniteUnions(zval *a, zval *b)
	{
		zv::Val membersA = finiteUnionMembers(a);
		PT_FAIL_IF_UNDEF(membersA);
		if (isNullVal(membersA)) {
			return zv::Val::null();
		}

		zv::Val membersB = finiteUnionMembers(b);
		PT_FAIL_IF_UNDEF(membersB);
		if (isNullVal(membersB)) {
			return zv::Val::null();
		}

		TypeList common;
		HashTable *tableB = Z_ARRVAL_P(membersB.raw());
		for (zv::ArrayEntry entry : zv::ArrRef(membersA.raw())) {
			zend_string *key = entry.stringKeyOrNull();
			bool exists = key != NULL ? zend_hash_exists(tableB, key) : zend_hash_index_exists(tableB, entry.indexKey());
			if (!exists) {
				continue;
			}

			common.push_back(zv::Val::copyOf(entry.value().deref()));
		}

		if (common.empty()) {
			return newNeverType();
		}

		return unionOf(common);
	}

	/* the union's members keyed by identity (see the twin); a null zval when
	 * the fast path does not apply, UNDEF = pending exception */
	static zv::Val finiteUnionMembers(zval *unionOperand)
	{
		zv::Val finiteTypeSet = call(unionOperand, PT_LC("getfinitetypeset"));
		PT_FAIL_IF_UNDEF(finiteTypeSet);
		if (isNullVal(finiteTypeSet)) {
			return zv::Val::null();
		}
		int complete = callBool(finiteTypeSet.raw(), PT_LC("iscomplete"));
		PT_FAIL_IF_NEG(complete);
		if (!complete) {
			return zv::Val::null();
		}

		return call(finiteTypeSet.raw(), PT_LC("getmembers"));
	}

	/* the pair rules createIntersectRules() hands DuplicateIntersectRule */
	static bool applyPairRules(TypeList &pair, void *context)
	{
		(void) context;
		return pt_exact_intersect_rule_apply(pair) && pt_subsumption_intersect_rule_apply(pair);
	}

	static zv::Val intersect(uint32_t argc, zval *argv)
	{
		bool enabled;
		if (UNEXPECTED(!cacheEnabled(enabled))) return zv::Val();
		if (enabled) return pt_type_combinator_cache_intersect(argc, argv);

		return doIntersect(argc, argv);
	}

	/* usort()'s comparator: only unions are ordered relative to each other,
	 * templates first, then benevolent unions */
	static int sortTypes(zval *a, zval *b)
	{
		if (!isInstance(a, pt_ce_union_type) || !isInstance(b, pt_ce_union_type)) {
			return 0;
		}

		bool aTemplate = false;
		bool bTemplate = false;
		/* the class-map lookup cannot fail for TemplateType, which every
		 * template union implements; a failure orders nothing */
		if (UNEXPECTED(!pt_type_instanceof(a, PT_CLASS_TEMPLATE_TYPE, aTemplate) || !pt_type_instanceof(b, PT_CLASS_TEMPLATE_TYPE, bTemplate))) {
			return 0;
		}
		if (aTemplate) {
			return -1;
		}
		if (bTemplate) {
			return 1;
		}

		if (isInstance(a, pt_ce_benevolent_union_type)) {
			return -1;
		}
		if (isInstance(b, pt_ce_benevolent_union_type)) {
			return 1;
		}

		return 0;
	}

	static zv::Val doIntersect(uint32_t argc, zval *argv)
	{
		if (argc == 0) {
			return newNeverType();
		}

		TypeList types;
		types.reserve(argc);
		for (uint32_t i = 0; i < argc; i++) {
			types.push_back(copy(&argv[i]));
		}
		if (argc == 1) {
			return std::move(types[0]);
		}

		bool hasRecursiveUnion = false;
		size_t recursiveIndex = 0;
		for (size_t i = 0; i < types.size(); i++) {
			zval *type = types[i].raw();
			/* a reference not bound yet is only known to be itself, which would make the intersection never;
			 * it is kept until the reference is bound and answers like the recursive type it refers to */
			int reference = isInstanceMap(type, PT_CLASS_RECURSIVE_TYPE_REFERENCE);
			PT_FAIL_IF_NEG(reference);
			if (reference) {
				zv::Val binder = call(type, PT_LC("getbinder"));
				PT_FAIL_IF_UNDEF(binder);
				if (isNullVal(binder)) {
					return intersectionType(types);
				}
			}

			int recursive = isInstanceMap(type, PT_CLASS_RECURSIVE_TYPE);
			PT_FAIL_IF_NEG(recursive);
			if (!recursive || hasRecursiveUnion) {
				continue;
			}
			zv::Val unfolded = call(type, PT_LC("unfold"));
			PT_FAIL_IF_UNDEF(unfolded);
			if (!isInstance(unfolded.raw(), pt_ce_union_type)) {
				continue;
			}

			hasRecursiveUnion = true;
			recursiveIndex = i;
		}

		/* a recursive type that is a union at the top, like `Value = Num|Flag|Seq`, is intersected
		 * member by member like the union, so that a condition keeps only the members it holds;
		 * when it keeps all of them, the intersection is the recursive type itself */
		if (hasRecursiveUnion) {
			zv::Val recursiveType = std::move(types[recursiveIndex]);
			zv::Val unfolded = call(recursiveType.raw(), PT_LC("unfold"));
			PT_FAIL_IF_UNDEF(unfolded);
			types[recursiveIndex] = copy(unfolded.raw());
			zv::Val intersection = intersectOf(types);
			PT_FAIL_IF_UNDEF(intersection);
			int equal = typeEquals(intersection.raw(), unfolded.raw());
			PT_FAIL_IF_NEG(equal);

			return equal ? std::move(recursiveType) : std::move(intersection);
		}

		/* The comparator only orders UnionTypes relative to each other, so sorting is
		 * a no-op unless there are at least two of them. Skip it in the common case. */
		size_t unionTypesCount = 0;
		for (zv::Val &type : types) {
			int never = isImplicitNever(type.raw());
			PT_FAIL_IF_NEG(never);
			if (never) {
				return copy(type.raw());
			}
			if (!isInstance(type.raw(), pt_ce_union_type)) {
				continue;
			}
			unionTypesCount++;
		}

		/* Fast path: the intersection of two unions whose members are all finite,
		 * mutually-disjoint values (constant scalars and/or enum cases) is their
		 * identity-keyed set intersection (see the twin) */
		if (
			types.size() == 2
			&& isPlainOrBenevolentUnion(types[0].raw())
			&& isPlainOrBenevolentUnion(types[1].raw())
		) {
			zval *a = types[0].raw();
			zval *b = types[1].raw();
			if (isInstance(b, pt_ce_benevolent_union_type) && !isInstance(a, pt_ce_benevolent_union_type)) {
				std::swap(a, b);
			}
			zv::Val finiteIntersection = intersectFiniteUnions(a, b);
			PT_FAIL_IF_UNDEF(finiteIntersection);
			if (!isNullVal(finiteIntersection)) {
				return isInstance(a, pt_ce_benevolent_union_type) ? pt_union_to_benevolent(finiteIntersection.raw()) : std::move(finiteIntersection);
			}
		}

		/* Integers, ranges and their plain unions intersect by their intervals,
		 * instead of distributing `A & (B | C)` over each pair of members. */
		if (unionTypesCount > 0) {
			zv::Arr operands = zv::Arr::create((uint32_t) types.size());
			bool applicable = true;
			for (zv::Val &type : types) {
				if (!isInstance(type.raw(), pt_ce_union_type)) {
					zv::Arr single = zv::Arr::create(1);
					single.push(type.ref());
					operands.push(zv::Val(std::move(single)));
					continue;
				}
				if (!isExactly(type.raw(), pt_ce_union_type)) {
					applicable = false;
					break;
				}
				zv::Val members = getTypes(type.raw());
				PT_FAIL_IF_UNDEF(members);
				operands.push(std::move(members));
			}
			if (applicable) {
				zv::Val integers = scalarUnionIntersectIntegers(operands.raw());
				PT_FAIL_IF_UNDEF(integers);
				if (!isNullVal(integers)) {
					if (UNEXPECTED(Z_TYPE_P(integers.raw()) != IS_ARRAY)) {
						zend_type_error("ScalarUnion::intersectIntegers(): Return value must be of type ?array, %s returned", zend_zval_value_name(integers.raw()));
						return zv::Val();
					}
					return pt_type_combinator_call_spread(PT_LC("union"), Z_ARRVAL_P(integers.raw()));
				}
			}
		}

		if (unionTypesCount >= 2) {
			usortList(types, sortTypes);
		}
		/* transform A & (B | C) to (A & B) | (A & C) */
		for (size_t i = 0; i < types.size(); i++) {
			zval *type = types[i].raw();
			if (!isInstance(type, pt_ce_union_type)) {
				continue;
			}

			zv::Val innerTypesArray = getTypes(type);
			PT_FAIL_IF_UNDEF(innerTypesArray);
			TypeList innerTypes;
			listFromArray(innerTypesArray.raw(), innerTypes);
			size_t innerUnionTypesCount = 0;
			for (zv::Val &innerType : innerTypes) {
				if (!isInstance(innerType.raw(), pt_ce_union_type)) {
					continue;
				}
				innerUnionTypesCount++;
				if (innerUnionTypesCount >= 2) {
					break;
				}
			}
			if (innerUnionTypesCount >= 2) {
				usortList(innerTypes, sortTypes);
			}
			TypeList topLevelUnionSubTypes;
			topLevelUnionSubTypes.reserve(innerTypes.size());
			for (zv::Val &innerUnionSubType : innerTypes) {
				/* self::intersect($innerUnionSubType, ...$slice1, ...$slice2) */
				TypeList operands;
				operands.reserve(types.size());
				operands.push_back(copy(innerUnionSubType.raw()));
				for (size_t k = 0; k < types.size(); k++) {
					if (k == i) continue;
					operands.push_back(copy(types[k].raw()));
				}
				zv::Val subType = intersectOf(operands);
				PT_FAIL_IF_UNDEF(subType);
				topLevelUnionSubTypes.push_back(std::move(subType));
			}

			zv::Val unioned = unionOf(topLevelUnionSubTypes);
			PT_FAIL_IF_UNDEF(unioned);
			if (isInstance(unioned.raw(), pt_ce_never_type)) {
				return unioned;
			}

			if (isInstance(type, pt_ce_benevolent_union_type)) {
				unioned = pt_union_to_benevolent(unioned.raw());
				PT_FAIL_IF_UNDEF(unioned);
			}

			if (isInstance(type, pt_ce_template_union_type) || isInstance(type, pt_ce_template_benevolent_union_type)) {
				zv::Val scope = call(type, PT_LC("getscope"));
				PT_FAIL_IF_UNDEF(scope);
				zv::Val name = call(type, PT_LC("getname"));
				PT_FAIL_IF_UNDEF(name);
				zv::Val variance = call(type, PT_LC("getvariance"));
				PT_FAIL_IF_UNDEF(variance);
				zv::Val strategy = call(type, PT_LC("getstrategy"));
				PT_FAIL_IF_UNDEF(strategy);
				zv::Val defaultType = call(type, PT_LC("getdefault"));
				PT_FAIL_IF_UNDEF(defaultType);
				unioned = pt_template_type_factory_create(scope.raw(), name.raw(), unioned.raw(), variance.raw(), strategy.raw(), defaultType.raw());
				PT_FAIL_IF_UNDEF(unioned);
			}

			return unioned;
		}

		/* transform A & (B & C) to A & B & C */
		TypeList members;
		members.reserve(types.size());
		for (zv::Val &type : types) {
			if (isInstance(type.raw(), pt_ce_intersection_type)) {
				int templated = isTemplate(type.raw());
				PT_FAIL_IF_NEG(templated);
				if (!templated) {
					zv::Val innerTypes = getTypes(type.raw());
					PT_FAIL_IF_UNDEF(innerTypes);
					listFromArray(innerTypes.raw(), members);
					continue;
				}
			}
			members.push_back(std::move(type));
		}

		/* the rules of createIntersectRules(), in their order */
		if (UNEXPECTED(!pt_duplicate_intersect_rule_apply(members, applyPairRules, NULL))) return zv::Val();
		if (UNEXPECTED(!pt_offset_value_limit_intersect_rule_apply(members))) return zv::Val();
		if (UNEXPECTED(!pt_exact_intersect_rule_apply(members))) return zv::Val();
		if (UNEXPECTED(!pt_subsumption_intersect_rule_apply(members))) return zv::Val();
		types = std::move(members);

		if (types.size() == 1) {
			return std::move(types[0]);
		}

		bool allAccessories = true;
		TypeList accessoryBaseTypes;
		for (zv::Val &type : types) {
			int accessory = isInstanceMap(type.raw(), PT_CLASS_ACCESSORY_TYPE);
			PT_FAIL_IF_NEG(accessory);
			if (!accessory) {
				allAccessories = false;
				break;
			}
			/* Accessory types share their default base type (see the twin):
			 * adding the same base type again narrows nothing */
			zv::Val baseType = call(type.raw(), PT_LC("getdefaultbasetype"));
			PT_FAIL_IF_UNDEF(baseType);
			bool added = false;
			for (zv::Val &addedBaseType : accessoryBaseTypes) {
				int equal = typeEquals(addedBaseType.raw(), baseType.raw());
				PT_FAIL_IF_NEG(equal);
				if (equal) {
					added = true;
					break;
				}
			}
			if (added) continue;
			accessoryBaseTypes.push_back(std::move(baseType));
		}
		if (allAccessories) {
			/* Accessory types never stand alone — supply the base type they refine. */
			zv::Val base = intersectOf(accessoryBaseTypes);
			PT_FAIL_IF_UNDEF(base);
			TypeList operands;
			operands.reserve(types.size() + 1);
			operands.push_back(std::move(base));
			for (zv::Val &type : types) {
				operands.push_back(copy(type.raw()));
			}
			return intersectOf(operands);
		}

		return intersectionType(types);
	}

	/* }}} */

	static zv::Val removeFalsey(zval *type)
	{
		zv::Val falsey = pt_static_type_factory_falsey();
		PT_FAIL_IF_UNDEF(falsey);
		return remove(type, falsey.raw());
	}

	static zv::Val removeTruthy(zval *type)
	{
		zv::Val truthy = pt_static_type_factory_truthy();
		PT_FAIL_IF_UNDEF(truthy);
		return remove(type, truthy.raw());
	}
};

} // namespace phpstanturbo

using phpstanturbo::TypeCombinator;

/* {{{ the exported entry points (support.h) */

/* the twins' `Type` parameters: every argument an object (the class check
 * is the engine's on the PHP-visible methods; the native callers pass
 * Types); false with a TypeError pending otherwise */
static bool requireObjects(uint32_t argc, zval *argv)
{
	for (uint32_t i = 0; i < argc; i++) {
		if (UNEXPECTED(Z_TYPE_P(&argv[i]) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: TypeCombinator expects Type objects, %s given", zend_zval_value_name(&argv[i]));
			return false;
		}
	}
	return true;
}

zv::Val pt_type_combinator_union(uint32_t argc, zval *argv)
{
	if (UNEXPECTED(!requireObjects(argc, argv))) return zv::Val();
	return TypeCombinator::union_(argc, argv);
}

zv::Val pt_type_combinator_join_values(uint32_t argc, zval *argv)
{
	if (UNEXPECTED(!requireObjects(argc, argv))) return zv::Val();
	return TypeCombinator::joinValues(argc, argv);
}

zv::Val pt_type_combinator_join_narrowed_values(uint32_t argc, zval *types, zval *narrowedFromTypes)
{
	if (UNEXPECTED(!requireObjects(argc, types))) return zv::Val();
	std::vector<zval *> narrowedFrom(argc);
	for (uint32_t i = 0; i < argc; i++) {
		narrowedFrom[i] = Z_TYPE(narrowedFromTypes[i]) == IS_OBJECT ? &narrowedFromTypes[i] : NULL;
	}
	return TypeCombinator::joinNarrowedValues(argc, types, narrowedFrom.data());
}

zv::Val pt_type_combinator_intersect(uint32_t argc, zval *argv)
{
	if (UNEXPECTED(!requireObjects(argc, argv))) return zv::Val();
	return TypeCombinator::intersect(argc, argv);
}

zv::Val pt_type_combinator_remove(zval *fromType, zval *typeToRemove)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], fromType);
	ZVAL_COPY_VALUE(&argv[1], typeToRemove);
	if (UNEXPECTED(!requireObjects(2, argv))) return zv::Val();
	return TypeCombinator::remove(fromType, typeToRemove);
}

zv::Val pt_type_combinator_remove_null(zval *type)
{
	if (UNEXPECTED(!requireObjects(1, type))) return zv::Val();
	return TypeCombinator::removeNull(type);
}

zv::Val pt_type_combinator_add_null(zval *type)
{
	if (UNEXPECTED(!requireObjects(1, type))) return zv::Val();
	return TypeCombinator::addNull(type);
}

bool pt_type_combinator_contains_null(zval *type, bool &out)
{
	if (UNEXPECTED(!requireObjects(1, type))) return false;
	int contains = TypeCombinator::containsNull(type);
	if (UNEXPECTED(contains < 0)) return false;
	out = contains != 0;
	return true;
}

zv::Val pt_type_combinator_widen(zval *type)
{
	if (UNEXPECTED(!requireObjects(1, type))) return zv::Val();
	return TypeCombinator::widen(type);
}

zv::Val pt_type_combinator_widen_join(zval *join, HashTable *types)
{
	if (UNEXPECTED(!requireObjects(1, join))) return zv::Val();
	return TypeCombinator::widenJoin(join, types);
}

zend_long pt_type_combinator_count_constant_array_value_types(uint32_t argc, zval *argv)
{
	return TypeCombinator::countConstantArrayValueTypes(argc, argv);
}

zv::Val pt_type_combinator_do_union(uint32_t argc, zval *argv)
{
	if (UNEXPECTED(!requireObjects(argc, argv))) return zv::Val();
	return TypeCombinator::doUnion(argc, argv);
}

zv::Val pt_type_combinator_do_intersect(uint32_t argc, zval *argv)
{
	if (UNEXPECTED(!requireObjects(argc, argv))) return zv::Val();
	return TypeCombinator::doIntersect(argc, argv);
}

zv::Val pt_type_combinator_do_remove(zval *fromType, zval *typeToRemove)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], fromType);
	ZVAL_COPY_VALUE(&argv[1], typeToRemove);
	if (UNEXPECTED(!requireObjects(2, argv))) return zv::Val();
	return TypeCombinator::doRemove(fromType, typeToRemove);
}

static bool lcnameIs(const char *lcname, size_t len, const char *literal, size_t literalLen)
{
	return len == literalLen && memcmp(lcname, literal, len) == 0;
}

/* a `bool` result as a Val; UNDEF = pending exception */
static zv::Val boolResult(bool ok, bool value)
{
	if (UNEXPECTED(!ok)) return zv::Val();
	return zv::Val::boolean(value);
}

zv::Val pt_type_combinator_call(const char *lcname, size_t len, uint32_t argc, zval *argv)
{
	if (lcnameIs(lcname, len, PT_LC("union"))) return pt_type_combinator_union(argc, argv);
	if (lcnameIs(lcname, len, PT_LC("joinvalues"))) return pt_type_combinator_join_values(argc, argv);
	if (lcnameIs(lcname, len, PT_LC("intersect"))) return pt_type_combinator_intersect(argc, argv);
	if (argc == 2 && lcnameIs(lcname, len, PT_LC("remove"))) return pt_type_combinator_remove(&argv[0], &argv[1]);
	if (argc == 1) {
		if (lcnameIs(lcname, len, PT_LC("removenull"))) return pt_type_combinator_remove_null(&argv[0]);
		if (lcnameIs(lcname, len, PT_LC("addnull"))) return pt_type_combinator_add_null(&argv[0]);
		if (lcnameIs(lcname, len, PT_LC("containsnull"))) {
			bool contains = false;
			return boolResult(pt_type_combinator_contains_null(&argv[0], contains), contains);
		}
		if (lcnameIs(lcname, len, PT_LC("removefalsey"))) return requireObjects(1, argv) ? TypeCombinator::removeFalsey(&argv[0]) : zv::Val();
		if (lcnameIs(lcname, len, PT_LC("removetruthy"))) return requireObjects(1, argv) ? TypeCombinator::removeTruthy(&argv[0]) : zv::Val();
		if (lcnameIs(lcname, len, PT_LC("widen"))) return pt_type_combinator_widen(&argv[0]);
	}
	if (UNEXPECTED(pt_ce_type_combinator == NULL)) {
		zend_throw_error(NULL, "phpstan_turbo: TypeCombinator::%s() called before the shadowing classes were activated", lcname);
		return zv::Val();
	}
	return pt_type_call_static_ce(pt_ce_type_combinator, lcname, len, argc, argv);
}

zv::Val pt_type_combinator_call_spread(const char *lcname, size_t len, HashTable *args)
{
	/* a packed table without holes is a contiguous zval array already
	 * (borrowed); any other layout is copied into a vector */
	uint32_t count = zend_hash_num_elements(args);
	if (EXPECTED(HT_IS_PACKED(args) && HT_IS_WITHOUT_HOLES(args))) return pt_type_combinator_call(lcname, len, count, args->arPacked);
	std::vector<zval> argv;
	argv.reserve(count);
	for (zv::ArrayEntry entry : zv::TableRef(args)) {
		zval value;
		ZVAL_COPY_VALUE(&value, entry.value().deref().raw());
		argv.push_back(value);
	}
	return pt_type_combinator_call(lcname, len, (uint32_t) argv.size(), argv.data());
}

/* }}} */

/* {{{ engine ABI glue: parameter parsing + registration */

/* the twin's `Type ...$types` parameter check for the variadic entry
 * points; false with the engine's TypeError pending */
static bool requireTypeArguments(uint32_t count, zval *types)
{
	for (uint32_t i = 0; i < count; i++) {
		bool isType;
		if (UNEXPECTED(!pt_type_instanceof(&types[i], PT_CLASS_TYPE, isType))) return false;
		if (UNEXPECTED(!isType)) {
			zend_argument_type_error(i + 1, "must be of type %s, %s given", ptcls::type, zend_zval_value_name(&types[i]));
			return false;
		}
	}
	return true;
}

#define PT_TC_VARIADIC_TYPES(types, count) \
	ZEND_PARSE_PARAMETERS_START(0, -1) \
		Z_PARAM_VARIADIC('*', types, count) \
	ZEND_PARSE_PARAMETERS_END(); \
	if (UNEXPECTED(!requireTypeArguments(count, types))) RETURN_THROWS()

PT_MINIT_REGISTRATION(pt_register_type_combinator)
{
	reg::Class cls("PHPStan\\Type\\TypeCombinator");
	ptdecl::TypeCombinator::declareClass(cls);
	/* the twin's private static slots: $cacheEnabled, which the entry
	 * points consult, and the union rule lists, which hold the PHP rule
	 * objects; the intersect and remove rule lists stay null, their rules
	 * run natively */
	ptdecl::TypeCombinator::declareProperties(cls);

	cls.method(sigs::clearCache, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		if (UNEXPECTED(!TypeCombinator::clearCache())) RETURN_THROWS();
	});
	cls.method(sigs::addNull, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::Obj>(execute_data, type)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::addNull(type));
	});
	cls.method(sigs::remove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::remove(fromType, typeToRemove));
	});
	cls.method(sigs::doRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::doRemove(fromType, typeToRemove));
	});
	cls.method(sigs::removeNull, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::Obj>(execute_data, type)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::removeNull(type));
	});
	cls.method(sigs::containsNull, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::Obj>(execute_data, type)) RETURN_THROWS();
		int contains = TypeCombinator::containsNull(type);
		if (UNEXPECTED(contains < 0)) RETURN_THROWS();
		RETURN_BOOL(contains);
	});
	cls.method(sigs::widen, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::Obj>(execute_data, type)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::widen(type));
	});
	cls.method(sigs::union_, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		uint32_t count;
		PT_TC_VARIADIC_TYPES(types, count);
		PT_RETURN_VAL(TypeCombinator::union_(count, types));
	});
	cls.method(sigs::widenJoin, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *join, *types;
		if (!zp::parse<zp::TypeObj, zp::Arr>(execute_data, join, types)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::widenJoin(join, Z_ARRVAL_P(types)));
	});
	cls.method(sigs::joinValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		uint32_t count;
		PT_TC_VARIADIC_TYPES(types, count);
		PT_RETURN_VAL(TypeCombinator::joinValues(count, types));
	});
	cls.method(sigs::joinNarrowedValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *narrowedFromTypes;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, narrowedFromTypes)) RETURN_THROWS();
		/* self::union(...$types), and $narrowedFromTypes[$i] ?? null at each key $i */
		std::vector<zval> typeArgs;
		std::vector<zval *> narrowedFrom;
		typeArgs.reserve(zend_hash_num_elements(Z_ARRVAL_P(types)));
		for (zv::ArrayEntry entry : zv::ArrRef(types)) {
			zval value;
			ZVAL_COPY_VALUE(&value, entry.value().deref().raw());
			typeArgs.push_back(value);
			zend_string *key = entry.stringKeyOrNull();
			zval *found = key != NULL ? zend_hash_find(Z_ARRVAL_P(narrowedFromTypes), key) : zend_hash_index_find(Z_ARRVAL_P(narrowedFromTypes), entry.indexKey());
			if (found != NULL) {
				ZVAL_DEREF(found);
			}
			narrowedFrom.push_back(found != NULL && Z_TYPE_P(found) == IS_OBJECT ? found : NULL);
		}
		if (UNEXPECTED(!requireTypeArguments((uint32_t) typeArgs.size(), typeArgs.data()))) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::joinNarrowedValues((uint32_t) typeArgs.size(), typeArgs.data(), narrowedFrom.data()));
	});
	cls.method(sigs::witnessAbsorbedTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *unioned, *types;
		uint32_t count;
		ZEND_PARSE_PARAMETERS_START(1, -1)
			Z_PARAM_OBJECT_OF_CLASS(unioned, pt_ce_mixed_type)
			Z_PARAM_VARIADIC('*', types, count)
		ZEND_PARSE_PARAMETERS_END();
		if (UNEXPECTED(!requireTypeArguments(count, types))) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::witnessAbsorbedTypes(unioned, count, types));
	});
	cls.method(sigs::doUnion, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		uint32_t count;
		PT_TC_VARIADIC_TYPES(types, count);
		PT_RETURN_VAL(TypeCombinator::doUnion(count, types));
	});
	cls.method(sigs::countConstantArrayValueTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		zend_long count = TypeCombinator::countConstantArrayValueTypes(types);
		if (UNEXPECTED(count < 0)) RETURN_THROWS();
		RETURN_LONG(count);
	});
	cls.method(sigs::intersect, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		uint32_t count;
		PT_TC_VARIADIC_TYPES(types, count);
		PT_RETURN_VAL(TypeCombinator::intersect(count, types));
	});
	cls.method(sigs::doIntersect, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		uint32_t count;
		PT_TC_VARIADIC_TYPES(types, count);
		PT_RETURN_VAL(TypeCombinator::doIntersect(count, types));
	});
	cls.method(sigs::removeFalsey, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::Obj>(execute_data, type)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::removeFalsey(type));
	});
	cls.method(sigs::removeTruthy, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::Obj>(execute_data, type)) RETURN_THROWS();
		PT_RETURN_VAL(TypeCombinator::removeTruthy(type));
	});

	cls.shadow(&pt_ce_type_combinator);
}

/* }}} */
