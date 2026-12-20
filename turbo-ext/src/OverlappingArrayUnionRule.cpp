/*
 * PHPStanTurbo\OverlappingArrayUnionRule — native implementation of
 * PHPStan\Type\Combinator\OverlappingArrayUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * overlappingArrayUnionRuleApply() in ArrayUnion.h). The twin's
 * keyed arrays of members are index lists in the twin's insertion order.
 */

#include "ArrayUnion.h"
#include "generated/OverlappingArrayUnionRule.h"

namespace sigs = ptdecl::OverlappingArrayUnionRule::sig;

#include <algorithm>
#include <utility>

static zend_class_entry *pt_ce_overlapping_array_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\OverlappingArrayUnionRule. */
class OverlappingArrayUnionRule
{
public:
	typedef std::pair<zend_long, zend_long> Masks;

	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices mergeable, dropped;
		if (UNEXPECTED(!getMergeableArrays(types, mergeable, dropped))) return APPLIED_FAILED;
		if (mergeable.size() < 2) return APPLIED_UNCHANGED;

		Indices arrays;
		Indices generalArrays;
		Indices shapes;
		for (uint32_t i : mergeable) {
			int itself = isItselfTemplateOrLateResolvable(types[i].raw());
			if (UNEXPECTED(itself < 0)) return APPLIED_FAILED;
			if (itself) continue;
			arrays.push_back(i);
			zv::Val constantArrays = getConstantArrays(types[i].raw());
			if (UNEXPECTED(constantArrays.isUndef())) return APPLIED_FAILED;
			if (countOf(constantArrays) != 0) {
				shapes.push_back(i);
				continue;
			}
			generalArrays.push_back(i);
		}
		if (generalArrays.empty() || arrays.size() < 2) return APPLIED_UNCHANGED;

		/* the kinds of the keys and the values, which every pair compares */
		std::vector<Masks> masks(types.size());
		for (uint32_t i : arrays) {
			if (UNEXPECTED(!getKindMasks(types[i].raw(), masks[i]))) return APPLIED_FAILED;
		}

		/* The empty array, as array{} or array<never, never>, has keys and
		 * values of no kind (see the twin). Next to no other general array,
		 * it is the one the shapes merge with. */
		Indices emptyArrays;
		std::vector<bool> isEmptyArray(types.size(), false);
		for (uint32_t i : arrays) {
			if (masks[i].first != 0 || masks[i].second != 0) continue;
			emptyArrays.push_back(i);
			isEmptyArray[i] = true;
		}
		bool generalBesideEmpty = false;
		for (uint32_t i : generalArrays) {
			if (!isEmptyArray[i]) generalBesideEmpty = true;
		}
		if (!generalBesideEmpty) {
			emptyArrays.clear();
			std::fill(isEmptyArray.begin(), isEmptyArray.end(), false);
		}
		removeIndices(generalArrays, isEmptyArray);
		removeIndices(shapes, isEmptyArray);

		/* the general arrays connected by not being told apart */
		std::vector<Indices> groups;
		std::vector<bool> unvisited(types.size(), false);
		for (uint32_t i : generalArrays) {
			unvisited[i] = true;
		}
		for (uint32_t root : generalArrays) {
			if (!unvisited[root]) continue;
			unvisited[root] = false;
			Indices group{root};
			Indices queue{root};
			while (!queue.empty()) {
				uint32_t i = queue.back();
				queue.pop_back();
				for (uint32_t j : generalArrays) {
					if (!unvisited[j]) continue;
					int apart = areToldApart(types[i].raw(), masks[i], types[j].raw(), masks[j], {});
					if (UNEXPECTED(apart < 0)) return APPLIED_FAILED;
					if (apart) continue;
					unvisited[j] = false;
					group.push_back(j);
					queue.push_back(j);
				}
			}
			groups.push_back(std::move(group));
		}

		/* the shapes connected to each group, found from its general arrays,
		 * so the shapes no group reaches are not compared among themselves */
		Indices reachingOrder;
		std::vector<std::vector<size_t>> reachingGroups(types.size());
		for (size_t g = 0; g < groups.size(); g++) {
			Indices reached;
			std::vector<bool> isReached(types.size(), false);
			Indices queue = groups[g];
			while (!queue.empty()) {
				uint32_t i = queue.back();
				queue.pop_back();
				for (uint32_t j : shapes) {
					if (isReached[j]) continue;
					int apart = areToldApart(types[i].raw(), masks[i], types[j].raw(), masks[j], {});
					if (UNEXPECTED(apart < 0)) return APPLIED_FAILED;
					if (apart) continue;
					isReached[j] = true;
					reached.push_back(j);
					queue.push_back(j);
				}
			}
			for (uint32_t j : reached) {
				if (reachingGroups[j].empty()) reachingOrder.push_back(j);
				reachingGroups[j].push_back(g);
			}
		}

		/* a shape reached from two groups stays a member of its own: merged
		 * with both, it would merge general arrays told apart */
		for (uint32_t j : reachingOrder) {
			if (reachingGroups[j].size() != 1) continue;
			groups[reachingGroups[j][0]].push_back(j);
		}

		/* like a shape, the empty array merges with the only group there is */
		if (groups.size() == 1) {
			for (uint32_t i : emptyArrays) {
				groups[0].push_back(i);
			}
		}

		std::vector<bool> replaced(types.size(), false);
		TypeList merged;
		for (Indices &members : groups) {
			if (members.size() < 2) continue;
			TypeList memberTypes;
			memberTypes.reserve(members.size());
			for (uint32_t i : members) {
				replaced[i] = true;
				memberTypes.push_back(copyOf(types[i].raw()));
			}
			zv::Val mergedArray = mergeIntoGeneralArray(memberTypes, false);
			if (UNEXPECTED(mergedArray.isUndef())) return APPLIED_FAILED;
			merged.push_back(std::move(mergedArray));
		}
		if (merged.empty()) return APPLIED_UNCHANGED;

		for (uint32_t i : dropped) {
			replaced[i] = true;
		}
		out = replaceArrayMembers(types, replaced, merged);
		return APPLIED_CHANGED;
	}

	static void removeIndices(Indices &indices, const std::vector<bool> &removed)
	{
		Indices kept;
		kept.reserve(indices.size());
		for (uint32_t i : indices) {
			if (!removed[i]) kept.push_back(i);
		}
		indices = std::move(kept);
	}

	/* 1 / 0, -1 = pending exception */
	static int isItselfTemplateOrLateResolvable(zval *array)
	{
		zv::Val has = op(array, PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE);
		if (UNEXPECTED(has.isUndef())) return -1;
		if (!zend_is_true(has.raw())) return 0;
		zv::Val keyType = op(array, PT_OP_GET_ITERABLE_KEY_TYPE);
		if (UNEXPECTED(keyType.isUndef())) return -1;
		zv::Val keyHas = op(keyType.raw(), PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE);
		if (UNEXPECTED(keyHas.isUndef())) return -1;
		if (zend_is_true(keyHas.raw())) return 0;
		zv::Val valueType = op(array, PT_OP_GET_ITERABLE_VALUE_TYPE);
		if (UNEXPECTED(valueType.isUndef())) return -1;
		zv::Val valueHas = op(valueType.raw(), PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE);
		if (UNEXPECTED(valueHas.isUndef())) return -1;
		return zend_is_true(valueHas.raw()) ? 0 : 1;
	}

	/* the kinds of the keys and of the values of the arrays the type is
	 * made of; false = pending exception */
	static bool getKindMasks(zval *array, Masks &out)
	{
		out.first = 0;
		out.second = 0;
		zv::Val arrays = getArrays(array);
		if (UNEXPECTED(arrays.isUndef())) return false;
		for (zv::ArrayEntry entry : zv::ArrRef(arrays.raw())) {
			zval *plainArray = entry.value().deref().raw();
			zv::Val keyType = op(plainArray, PT_OP_GET_ITERABLE_KEY_TYPE);
			if (UNEXPECTED(keyType.isUndef())) return false;
			zend_long keyMask = kindMask(keyType.raw());
			if (UNEXPECTED(keyMask < 0)) return false;
			out.first |= keyMask;
			zv::Val valueType = op(plainArray, PT_OP_GET_ITERABLE_VALUE_TYPE);
			if (UNEXPECTED(valueType.isUndef())) return false;
			zend_long valueMask = kindMask(valueType.raw());
			if (UNEXPECTED(valueMask < 0)) return false;
			out.second |= valueMask;
		}
		return true;
	}

	/* whether the keys or the values of two arrays are of kinds that share
	 * no value, or their values are arrays told apart so; outerPairs are
	 * the pairs of arrays the two are the values of (borrowed); 1 / 0, -1 =
	 * pending exception */
	static int areToldApart(zval *a, const Masks &aMasks, zval *b, const Masks &bMasks, std::vector<std::pair<zval *, zval *>> outerPairs)
	{
		if (pt_type_kinds_disjoint(aMasks.first, bMasks.first) || pt_type_kinds_disjoint(aMasks.second, bMasks.second)) return 1;
		if (aMasks.second != KIND_ARRAY || bMasks.second != KIND_ARRAY) return 0;
		for (const auto &outer : outerPairs) {
			int aEquals = equals(outer.first, a);
			if (UNEXPECTED(aEquals < 0)) return -1;
			if (!aEquals) continue;
			int bEquals = equals(outer.second, b);
			if (UNEXPECTED(bEquals < 0)) return -1;
			if (bEquals) return 0;
		}

		outerPairs.emplace_back(a, b);
		TypeList bArrays;
		if (UNEXPECTED(!getValueArrays(b, bArrays))) return -1;
		TypeList aArrays;
		if (UNEXPECTED(!getValueArrays(a, aArrays))) return -1;
		for (zv::Val &aArray : aArrays) {
			Masks aArrayMasks;
			if (UNEXPECTED(!getKindMasks(aArray.raw(), aArrayMasks))) return -1;
			for (zv::Val &bArray : bArrays) {
				Masks bArrayMasks;
				if (UNEXPECTED(!getKindMasks(bArray.raw(), bArrayMasks))) return -1;
				int apart = areToldApart(aArray.raw(), aArrayMasks, bArray.raw(), bArrayMasks, outerPairs);
				if (UNEXPECTED(apart < 0)) return -1;
				if (!apart) return 0;
			}
		}

		return 1;
	}

	/* the arrays in the values of the arrays the type is made of; false =
	 * pending exception */
	static bool getValueArrays(zval *array, TypeList &out)
	{
		out.clear();
		zv::Val arrays = getArrays(array);
		if (UNEXPECTED(arrays.isUndef())) return false;
		for (zv::ArrayEntry entry : zv::ArrRef(arrays.raw())) {
			zval *plainArray = entry.value().deref().raw();
			zv::Val valueType = op(plainArray, PT_OP_GET_ITERABLE_VALUE_TYPE);
			if (UNEXPECTED(valueType.isUndef())) return false;
			zv::Val valueArrays = getArrays(valueType.raw());
			if (UNEXPECTED(valueArrays.isUndef())) return false;
			for (zv::ArrayEntry valueEntry : zv::ArrRef(valueArrays.raw())) {
				out.push_back(copyOf(valueEntry.value().deref().raw()));
			}
		}
		return true;
	}
};

Applied overlappingArrayUnionRuleApply(TypeList &types, TypeList &out)
{
	return OverlappingArrayUnionRule::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_overlapping_array_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\OverlappingArrayUnionRule");
	ptdecl::OverlappingArrayUnionRule::declareClass(cls);
	ptdecl::OverlappingArrayUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_OVERLAPPING_ARRAY_UNION_RULE_TRAITS.kindMask);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_OVERLAPPING_ARRAY_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::overlappingArrayUnionRuleApply, return_value);
	});

	cls.shadow(&pt_ce_overlapping_array_union_rule);
}

/* }}} */
