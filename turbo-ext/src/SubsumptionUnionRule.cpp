/*
 * PHPStanTurbo\SubsumptionUnionRule — native implementation of
 * PHPStan\Type\Combinator\SubsumptionUnionRule.
 *
 * Declared as PHPStan\Type\Combinator\SubsumptionUnionRule itself at
 * activation: final, implementing UnionRule, no state. The pairing loop is
 * the twin's, restarts included, so tryUnion() and isSuperTypeOf() are
 * asked of the same pairs in the same order; the members' normalized
 * groups are keyed by object identity, as the twin's spl_object_id() keys
 * them while the input keeps the members alive.
 */

#include "UnionRules.h"
#include "generated/SubsumptionUnionRule.h"

#include <unordered_map>

namespace sigs = ptdecl::SubsumptionUnionRule::sig;

zend_class_entry *pt_ce_subsumption_union_rule = nullptr;

namespace phpstanturbo {

using unionrules::TypeList;

/* Mirrors PHPStan\Type\Combinator\SubsumptionUnionRule. */
class SubsumptionUnionRule
{
public:
	static zv::Val apply(zval *types, zval *normalizedGroups)
	{
		if (zend_hash_num_elements(Z_ARRVAL_P(types)) < 2) return zv::Val::copyOf(zv::Ref(types));
		std::vector<zval *> borrowed;
		if (UNEXPECTED(!unionrules::borrowObjects(types, borrowed))) return zv::Val();

		TypeList list;
		list.reserve(borrowed.size());
		std::vector<bool> isSingleValue;
		isSingleValue.reserve(borrowed.size());
		size_t singleValues = 0;
		for (zval *type : borrowed) {
			bool single = false;
			if (UNEXPECTED(!pt_single_value_union_rule_is_single_value(type, single))) return zv::Val();
			list.push_back(zv::Val::copyOf(zv::Ref(type)));
			isSingleValue.push_back(single);
			if (single) singleValues++;
		}
		bool described = false;
		if (list.size() - singleValues > DESCRIBED_MEMBERS_LIMIT) {
			if (UNEXPECTED(!mergeDescribedSame(list, isSingleValue))) return zv::Val();
			described = true;
		}
		size_t count = list.size();
		std::vector<int> classes(count);
		for (size_t i = 0; i < count; i++) {
			if (isSingleValue[i]) {
				classes[i] = SINGLE_VALUE;
				continue;
			}
			classes[i] = getClass(list[i].raw());
			if (UNEXPECTED(classes[i] < 0)) return zv::Val();
		}

		/* the other members: a member of another class is paired with these only */
		std::vector<bool> others(count, false);
		bool hasOthers = false;
		for (size_t i = 0; i < count; i++) {
			if (classes[i] != OTHER) continue;
			others[i] = true;
			hasOthers = true;
		}
		if (!hasOthers) {
			/* no pair has a member of the other class */
			return described ? unionrules::toList(list) : zv::Val::copyOf(zv::Ref(types));
		}

		/* the input unions keep their members alive, so their identities stay unique */
		Groups groups;
		for (zv::ArrayEntry entry : zv::ArrRef(normalizedGroups)) {
			zend_long group = entry.stringKeyOrNull() != NULL ? (zend_long) zend_hash_func(ZSTR_VAL(entry.stringKey()), ZSTR_LEN(entry.stringKey())) : (zend_long) entry.indexKey();
			zval *groupMembers = entry.value().deref().raw();
			if (Z_TYPE_P(groupMembers) != IS_ARRAY) continue;
			for (zv::ArrayEntry memberEntry : zv::ArrRef(groupMembers)) {
				zval *member = memberEntry.value().deref().raw();
				if (Z_TYPE_P(member) != IS_OBJECT) continue;
				std::vector<zend_long> &memberGroups = groups.byType[Z_OBJ_P(member)];
				bool seen = false;
				for (zend_long existing : memberGroups) {
					if (existing == group) {
						seen = true;
						break;
					}
				}
				if (seen) {
					groups.inTwoGroups[Z_OBJ_P(member)] = true;
					continue;
				}
				memberGroups.push_back(group);
			}
		}

		std::vector<zend_long> groupIds(count);
		for (size_t i = 0; i < count; i++) {
			groupIds[i] = getGroupId(groups, list[i].raw());
		}

		std::vector<size_t> pairs;
		for (size_t i = 0; i < count; i++) {
			if (list[i].isUndef()) continue;
			/* the candidates: the others (a snapshot), or every later member */
			pairs.clear();
			if (classes[i] != OTHER) {
				for (size_t k = 0; k < count; k++) {
					if (others[k]) pairs.push_back(k);
				}
			} else {
				for (size_t k = i + 1; k < count; k++) {
					pairs.push_back(k);
				}
			}
			bool restart = false;
			for (size_t j : pairs) {
				if (j <= i || list[j].isUndef()) continue;
				if (classes[i] != OTHER && classes[j] != OTHER) continue;
				if (!isSingleValue[i] && !isSingleValue[j]) {
					zend_long iGroup = groupIds[i];
					zend_long jGroup = groupIds[j];
					if (Z_OBJ_P(list[i].raw()) == Z_OBJ_P(list[j].raw()) || iGroup == IN_GROUPS || jGroup == IN_GROUPS) {
						if (isAlreadyNormalized(groups, list[i].raw(), list[j].raw())) continue;
					} else if (iGroup != IN_NO_GROUP && iGroup == jGroup) {
						continue;
					}
				}

				zv::Val a;
				zv::Val b;
				bool merged = false;
				if (UNEXPECTED(!merge(list[i].raw(), list[j].raw(), a, b, merged))) return zv::Val();
				if (!merged) continue;

				if (!a.isUndef()) {
					/* a member a tryUnion() made has not met the members before $j yet */
					bool isNew = Z_OBJ_P(a.raw()) != Z_OBJ_P(list[i].raw());
					list[i] = std::move(a);
					groupIds[i] = getGroupId(groups, list[i].raw());
					list[j].release();
					others[j] = false;
					if (classes[i] != OTHER) {
						int mergedClass = getMergedClass(list[i].raw());
						if (UNEXPECTED(mergedClass < 0)) return zv::Val();
						if (mergedClass == OTHER) {
							/* the members compared with the others only meet this one from the start */
							isSingleValue[i] = false;
							classes[i] = OTHER;
							others[i] = true;
							restart = true;
							break;
						}
					}
					if (isNew) {
						restart = true;
						break;
					}
					continue;
				}

				bool isNew = Z_OBJ_P(b.raw()) != Z_OBJ_P(list[j].raw());
				list[j] = std::move(b);
				groupIds[j] = getGroupId(groups, list[j].raw());
				list[i].release();
				others[i] = false;
				if (classes[j] != OTHER) {
					int mergedClass = getMergedClass(list[j].raw());
					if (UNEXPECTED(mergedClass < 0)) return zv::Val();
					if (mergedClass == OTHER) {
						isSingleValue[j] = false;
						classes[j] = OTHER;
						others[j] = true;
						restart = true;
						break;
					}
				}
				if (isNew) restart = true;
				break;
			}
			if (restart) {
				/* $i = -1: the loop's increment starts it over at 0 */
				i = (size_t) -1;
			}
		}

		return unionrules::toList(list);
	}

	/* above this many members of more than one value, the ones described
	 * the same are merged first */
	static constexpr size_t DESCRIBED_MEMBERS_LIMIT = 16;

	static constexpr int SINGLE_VALUE = 0;
	static constexpr int SHAPE = 1;
	static constexpr int NUMBERS = 2;
	static constexpr int STRING_REFINEMENT = 3;
	/* a member of none of the classes above, paired with every other member */
	static constexpr int OTHER = 4;

	static constexpr zend_long IN_NO_GROUP = -1;
	static constexpr zend_long IN_GROUPS = -2;

private:

	/* $groupsByType (the groups of each member, in the order met) and $inTwoGroups */
	struct Groups
	{
		std::unordered_map<zend_object *, std::vector<zend_long>> byType;
		std::unordered_map<zend_object *, bool> inTwoGroups;
	};

	/* getClass(): SHAPE, NUMBERS, STRING_REFINEMENT or OTHER; -1 = pending exception */
	static int getClass(zval *type)
	{
		/* ShapeUnionRule leaves a type that contains itself apart from the shapes */
		bool isRecursive = false;
		if (UNEXPECTED(!pt_type_instanceof(type, PT_CLASS_RECURSIVE_TYPE, isRecursive))) return -1;
		if (isRecursive) return OTHER;
		int isConstantArray = unionrules::isYes(type, PT_OP_IS_CONSTANT_ARRAY);
		if (UNEXPECTED(isConstantArray < 0)) return -1;
		if (isConstantArray) return SHAPE;
		zend_long kind = unionrules::kindMask(type);
		if (UNEXPECTED(kind < 0)) return -1;
		if ((kind & ~(PT_KIND_INT | PT_KIND_FLOAT)) == 0) {
			zv::Val numbers = unionrules::exactNumberSet(type);
			if (UNEXPECTED(numbers.isUndef())) return -1;
			if (Z_TYPE_P(numbers.raw()) != IS_NULL) return NUMBERS;
		}
		if (kind == PT_KIND_STRING) {
			zend_long cells;
			bool has;
			if (UNEXPECTED(!unionrules::stringRefinement(type, cells, has))) return -1;
			if (has) return STRING_REFINEMENT;
		}

		return OTHER;
	}

	/* getMergedClass(): the class of what a member merged into; -1 = pending exception */
	static int getMergedClass(zval *merged)
	{
		bool single = false;
		if (UNEXPECTED(!pt_single_value_union_rule_is_single_value(merged, single))) return -1;
		return single ? SINGLE_VALUE : getClass(merged);
	}

	/* getGroupId(): the one normalized group of a member, IN_NO_GROUP, or
	 * IN_GROUPS for a member of several groups or of one twice */
	static zend_long getGroupId(const Groups &groups, zval *type)
	{
		auto found = groups.byType.find(Z_OBJ_P(type));
		if (found == groups.byType.end()) return IN_NO_GROUP;
		if (found->second.size() > 1 || groups.inTwoGroups.count(Z_OBJ_P(type)) != 0) return IN_GROUPS;
		return found->second.empty() ? IN_NO_GROUP : found->second[0];
	}

	static bool isAlreadyNormalized(const Groups &groups, zval *a, zval *b)
	{
		if (Z_OBJ_P(a) == Z_OBJ_P(b)) return groups.inTwoGroups.count(Z_OBJ_P(a)) != 0;

		auto aGroups = groups.byType.find(Z_OBJ_P(a));
		auto bGroups = groups.byType.find(Z_OBJ_P(b));
		if (aGroups == groups.byType.end() || bGroups == groups.byType.end()) return false;

		for (zend_long group : aGroups->second) {
			for (zend_long other : bGroups->second) {
				if (group == other) return true;
			}
		}
		return false;
	}

	/* merge(): the twin's array{Type, null} as a, array{null, Type} as b,
	 * merged = false for its null; false = pending exception */
	[[nodiscard]] static bool merge(zval *a, zval *b, zv::Val &outA, zv::Val &outB, bool &merged)
	{
		merged = false;
		/* values of different kinds never merge into one member */
		zend_long aKind = unionrules::kindMask(a);
		if (UNEXPECTED(aKind < 0)) return false;
		zend_long bKind = unionrules::kindMask(b);
		if (UNEXPECTED(bKind < 0)) return false;
		if (unionrules::kindsAreDisjoint(aKind, bKind)) return true;

		/* ShapeUnionRule merged the shapes that merge */
		int aClass = getClass(a);
		if (UNEXPECTED(aClass < 0)) return false;
		if (aClass == SHAPE) {
			int bClass = getClass(b);
			if (UNEXPECTED(bClass < 0)) return false;
			if (bClass == SHAPE) return true;
		}

		zv::Val unioned = pt_type_call(Z_OBJ_P(a), PT_LC("tryunion"), 1, b);
		if (UNEXPECTED(unioned.isUndef())) return false;
		if (Z_TYPE_P(unioned.raw()) == IS_OBJECT) {
			outA = std::move(unioned);
			merged = true;
			return true;
		}

		unioned = pt_type_call(Z_OBJ_P(b), PT_LC("tryunion"), 1, a);
		if (UNEXPECTED(unioned.isUndef())) return false;
		if (Z_TYPE_P(unioned.raw()) == IS_OBJECT) {
			outB = std::move(unioned);
			merged = true;
			return true;
		}

		int bHoldsA = unionrules::isSuperTypeOfYes(b, a);
		if (UNEXPECTED(bHoldsA < 0)) return false;
		if (bHoldsA) {
			outB = zv::Val::copyOf(zv::Ref(b));
			merged = true;
			return true;
		}

		int aHoldsB = unionrules::isSuperTypeOfYes(a, b);
		if (UNEXPECTED(aHoldsB < 0)) return false;
		if (aHoldsB) {
			outA = zv::Val::copyOf(zv::Ref(a));
			merged = true;
		}
		return true;
	}

	/* mergeDescribedSame(): of the members described the same, the later one
	 * in the place of the first; false = pending exception */
	[[nodiscard]] static bool mergeDescribedSame(TypeList &list, std::vector<bool> &isSingleValue)
	{
		zv::Val level = pt_type_verbosity_level(PT_VERBOSITY_LEVEL_CACHE);
		if (UNEXPECTED(level.isUndef())) return false;
		zv::ScratchTable positions(16);
		for (size_t i = 0; i < list.size(); i++) {
			if (isSingleValue[i]) continue;
			zv::Val key = pt_type_op(Z_OBJ_P(list[i].raw()), PT_OP_DESCRIBE, 1, level.raw());
			if (UNEXPECTED(key.isUndef())) return false;
			if (UNEXPECTED(Z_TYPE_P(key.raw()) != IS_STRING)) {
				zend_type_error("phpstan_turbo: describe() must return a string");
				return false;
			}
			zval *position = zend_hash_find(positions.table(), Z_STR_P(key.raw()));
			if (position != NULL) {
				list[(size_t) Z_LVAL_P(position)] = std::move(list[i]);
				continue;
			}
			zval index;
			ZVAL_LONG(&index, (zend_long) i);
			zend_hash_add_new(positions.table(), Z_STR_P(key.raw()), &index);
		}

		TypeList kept;
		std::vector<bool> keptSingleValue;
		kept.reserve(list.size());
		for (size_t i = 0; i < list.size(); i++) {
			if (list[i].isUndef()) continue;
			kept.push_back(std::move(list[i]));
			keptSingleValue.push_back(isSingleValue[i]);
		}
		list = std::move(kept);
		isSingleValue = std::move(keptSingleValue);
		return true;
	}
};

} // namespace phpstanturbo

using phpstanturbo::SubsumptionUnionRule;

zv::Val pt_subsumption_union_rule_apply(zval *types, zval *normalizedGroups)
{
	return SubsumptionUnionRule::apply(types, normalizedGroups);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_subsumption_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SubsumptionUnionRule");
	ptdecl::SubsumptionUnionRule::declareClass(cls);
	ptdecl::SubsumptionUnionRule::declareProperties(cls);
	cls.privateClassConstantLong("DESCRIBED_MEMBERS_LIMIT", (zend_long) SubsumptionUnionRule::DESCRIBED_MEMBERS_LIMIT);
	cls.privateClassConstantLong("SINGLE_VALUE", SubsumptionUnionRule::SINGLE_VALUE);
	cls.privateClassConstantLong("SHAPE", SubsumptionUnionRule::SHAPE);
	cls.privateClassConstantLong("NUMBERS", SubsumptionUnionRule::NUMBERS);
	cls.privateClassConstantLong("STRING_REFINEMENT", SubsumptionUnionRule::STRING_REFINEMENT);
	cls.privateClassConstantLong("OTHER", SubsumptionUnionRule::OTHER);
	cls.privateClassConstantLong("IN_NO_GROUP", SubsumptionUnionRule::IN_NO_GROUP);
	cls.privateClassConstantLong("IN_GROUPS", SubsumptionUnionRule::IN_GROUPS);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_SUBSUMPTION_UNION_RULE_TRAITS.kindMask);
	});
	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_SUBSUMPTION_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});
	cls.method<&SubsumptionUnionRule::apply, zp::Arr, zp::Arr>(sigs::apply);

	cls.shadow(&pt_ce_subsumption_union_rule);
}

/* }}} */
