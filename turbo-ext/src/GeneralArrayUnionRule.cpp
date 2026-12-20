/*
 * PHPStanTurbo\GeneralArrayUnionRule — native implementation of
 * PHPStan\Type\Combinator\GeneralArrayUnionRule, a UnionRule TypeCombinator runs
 * through its apply() (and a native TypeCombinator through
 * generalArrayUnionRuleApply() in ArrayUnion.h). getGeneralArrays() is an entry
 * point of its own, which ArrayUnion.h declares for TypeCombinator::widen().
 */

#include "ArrayUnion.h"
#include "generated/GeneralArrayUnionRule.h"

namespace sigs = ptdecl::GeneralArrayUnionRule::sig;

/* the twin's public const GENERAL_ARRAYS_LIMIT */
#define PT_GENERAL_ARRAYS_LIMIT 8

static zend_class_entry *pt_ce_general_array_union_rule = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\GeneralArrayUnionRule. */
class GeneralArrayUnionRule
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		Indices indices;
		if (UNEXPECTED(!getGeneralArrays(types, indices))) return APPLIED_FAILED;
		if (indices.size() <= PT_GENERAL_ARRAYS_LIMIT) return APPLIED_UNCHANGED;

		/* the twin's $arrays and $masks by the index of the member, in the
		 * same ascending order; a merged-away one is no longer alive */
		size_t count = indices.size();
		TypeList arrays;
		std::vector<std::pair<zend_long, zend_long>> masks(count);
		std::vector<char> alive(count, 1);
		arrays.reserve(count);
		for (size_t p = 0; p < count; p++) {
			arrays.push_back(copyOf(types[indices[p]].raw()));
			if (UNEXPECTED(!getKindMasks(arrays[p].raw(), masks[p]))) return APPLIED_FAILED;
		}

		std::vector<bool> replaced(types.size(), false);
		size_t aliveCount = count;
		while (aliveCount > PT_GENERAL_ARRAYS_LIMIT) {
			bool found = false;
			size_t closestI = 0, closestJ = 0;
			int closestDistance = 0;
			for (size_t i = 0; i < count; i++) {
				if (!alive[i]) continue;
				for (size_t j = i + 1; j < count; j++) {
					if (!alive[j]) continue;
					int distance = countBits(masks[i].first ^ masks[j].first) + countBits(masks[i].second ^ masks[j].second);
					if (found && distance >= closestDistance) continue;
					closestI = i;
					closestJ = j;
					closestDistance = distance;
					found = true;
				}
			}
			if (!found) break;

			replaced[indices[closestI]] = true;
			replaced[indices[closestJ]] = true;
			TypeList pair;
			pair.push_back(std::move(arrays[closestI]));
			pair.push_back(std::move(arrays[closestJ]));
			arrays[closestI] = mergeIntoGeneralArray(pair, true);
			if (UNEXPECTED(arrays[closestI].isUndef())) return APPLIED_FAILED;
			if (UNEXPECTED(!getKindMasks(arrays[closestI].raw(), masks[closestI]))) return APPLIED_FAILED;
			alive[closestJ] = 0;
			aliveCount--;
		}

		TypeList merged;
		for (size_t p = 0; p < count; p++) {
			if (!alive[p] || !replaced[indices[p]]) continue;
			merged.push_back(std::move(arrays[p]));
		}

		out = replaceArrayMembers(types, replaced, merged);
		return APPLIED_CHANGED;
	}

	static bool getGeneralArrays(TypeList &types, Indices &out)
	{
		out.clear();
		Indices arrays, dropped;
		if (UNEXPECTED(!getMergeableArrays(types, arrays, dropped))) return false;
		for (uint32_t i : arrays) {
			zval *array = types[i].raw();
			zv::Val constantArrays = getConstantArrays(array);
			if (UNEXPECTED(constantArrays.isUndef())) return false;
			if (countOf(constantArrays) != 0) continue;
			zv::Val hasTemplate = op(array, PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE);
			if (UNEXPECTED(hasTemplate.isUndef())) return false;
			if (zend_is_true(hasTemplate.raw())) continue;
			out.push_back(i);
		}
		return true;
	}

	/* [$keyMask, $valueMask]; false = pending exception */
	static bool getKindMasks(zval *array, std::pair<zend_long, zend_long> &out)
	{
		zv::Val keyType = op(array, PT_OP_GET_ITERABLE_KEY_TYPE);
		if (UNEXPECTED(keyType.isUndef())) return false;
		out.first = kindMask(keyType.raw());
		if (UNEXPECTED(out.first < 0)) return false;
		zv::Val valueType = op(array, PT_OP_GET_ITERABLE_VALUE_TYPE);
		if (UNEXPECTED(valueType.isUndef())) return false;
		out.second = kindMask(valueType.raw());
		return out.second >= 0;
	}

	// MSVC has no __builtin_popcountll, and a kind mask has only a few bits
	static int countBits(zend_long mask)
	{
		int count = 0;
		for (unsigned long long bits = (unsigned long long) mask; bits != 0; bits &= bits - 1) {
			count++;
		}
		return count;
	}
};

Applied generalArrayUnionRuleApply(TypeList &types, TypeList &out)
{
	return GeneralArrayUnionRule::apply(types, out);
}

bool getGeneralArrays(TypeList &types, Indices &out)
{
	return GeneralArrayUnionRule::getGeneralArrays(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_general_array_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\GeneralArrayUnionRule");
	ptdecl::GeneralArrayUnionRule::declareClass(cls);
	ptdecl::GeneralArrayUnionRule::declareProperties(cls);
	cls.classConstantLong("GENERAL_ARRAYS_LIMIT", PT_GENERAL_ARRAYS_LIMIT);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(phpstanturbo::arrays::KIND_ARRAY);
	});

	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_TRUE;
	});

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types, *normalizedGroups;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, types, normalizedGroups)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::generalArrayUnionRuleApply, return_value);
	});

	cls.method(sigs::getGeneralArrays, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *typesArg;
		if (!zp::parse<zp::Arr>(execute_data, typesArg)) RETURN_THROWS();
		phpstanturbo::arrays::TypeList types;
		phpstanturbo::arrays::Indices arrays;
		if (UNEXPECTED(!phpstanturbo::arrays::listFrom(typesArg, types) || !phpstanturbo::arrays::GeneralArrayUnionRule::getGeneralArrays(types, arrays))) RETURN_THROWS();
		if (arrays.empty()) {
			RETURN_EMPTY_ARRAY();
		}
		zv::Arr result = zv::Arr::create((uint32_t) arrays.size());
		for (uint32_t i : arrays) {
			zval *type = types[i].raw();
			Z_ADDREF_P(type);
			zend_hash_index_update(result.table(), i, type);
		}
		zv::Val(std::move(result)).intoReturnValue(return_value);
	});

	cls.shadow(&pt_ce_general_array_union_rule);
}

/* }}} */
