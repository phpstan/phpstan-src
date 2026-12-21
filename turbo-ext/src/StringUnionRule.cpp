/*
 * PHPStanTurbo\StringUnionRule — native implementation of
 * PHPStan\Type\Combinator\StringUnionRule.
 *
 * Declared as PHPStan\Type\Combinator\StringUnionRule itself at activation:
 * final, implementing UnionRule, no state. The constants ScalarUnion drops
 * are told apart by object identity, as the twin's spl_object_id() does.
 */

#include "UnionRules.h"
#include "generated/StringUnionRule.h"

#include <unordered_set>

namespace sigs = ptdecl::StringUnionRule::sig;

zend_class_entry *pt_ce_string_union_rule = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\StringUnionRule. */
class StringUnionRule
{
public:
	static constexpr zend_long kindMask = PT_STRING_UNION_RULE_TRAITS.kindMask;

	static zv::Val apply(zval *types, zval *normalizedGroups)
	{
		(void) normalizedGroups;
		std::vector<zval *> members;
		if (UNEXPECTED(!unionrules::borrowObjects(types, members))) return zv::Val();

		std::vector<bool> isRefinement(members.size(), false);
		size_t firstIndex = (size_t) -1;
		zv::Arr refinements = zv::Arr::create(0);
		std::vector<zval *> strings;
		for (size_t i = 0; i < members.size(); i++) {
			zval *type = members[i];
			zend_long kind = unionrules::kindMask(type);
			if (UNEXPECTED(kind < 0)) return zv::Val();
			if (kind != PT_KIND_STRING) continue;
			zend_long cells;
			bool has;
			if (UNEXPECTED(!unionrules::stringRefinement(type, cells, has))) return zv::Val();
			if (has) {
				isRefinement[i] = true;
				if (firstIndex == (size_t) -1) firstIndex = i;
				refinements.push(zv::Ref(type));
				continue;
			}
			strings.push_back(type);
		}
		if (firstIndex == (size_t) -1) return zv::Val::copyOf(zv::Ref(types));

		zv::Arr constantStrings = zv::Arr::create(0);
		for (zval *type : strings) {
			/* a template stands for a type, not for the value of its bound */
			zv::Val constants = pt_type_call(Z_OBJ_P(type), PT_LC("getconstantstrings"), 0, NULL);
			if (UNEXPECTED(constants.isUndef())) return zv::Val();
			if (!isListOfItself(constants.raw(), type)) continue;
			int hasTemplate = unionrules::hasTemplateOrLateResolvableType(type);
			if (UNEXPECTED(hasTemplate < 0)) return zv::Val();
			if (hasTemplate) continue;
			constantStrings.push(zv::Ref(type));
		}
		if (zend_hash_num_elements(refinements.table()) == 1 && zend_hash_num_elements(constantStrings.table()) == 0) {
			return zv::Val::copyOf(zv::Ref(types));
		}

		zv::Val merged = pt_scalar_union_union_strings(refinements.raw(), constantStrings.raw());
		if (UNEXPECTED(merged.isUndef())) return zv::Val();
		zval *mergedRefinements = zend_hash_index_find(Z_ARRVAL_P(merged.raw()), 0);
		zval *constantsLeft = zend_hash_index_find(Z_ARRVAL_P(merged.raw()), 1);

		/* the input keeps the constants alive, so their identities stay unique */
		std::unordered_set<zend_object *> removed;
		for (zv::ArrayEntry entry : zv::ArrRef(constantStrings.raw())) {
			removed.insert(Z_OBJ_P(entry.value().raw()));
		}
		for (zv::ArrayEntry entry : zv::ArrRef(constantsLeft)) {
			removed.erase(Z_OBJ_P(entry.value().raw()));
		}
		zv::Arr result = zv::Arr::create((uint32_t) members.size());
		for (size_t i = 0; i < members.size(); i++) {
			if (i == firstIndex) {
				for (zv::ArrayEntry entry : zv::ArrRef(mergedRefinements)) {
					result.push(entry.value());
				}
				continue;
			}
			if (isRefinement[i]) continue;
			if (removed.count(Z_OBJ_P(members[i])) != 0) continue;
			result.push(zv::Ref(members[i]));
		}

		return zv::Val(std::move(result));
	}

private:
	/* $type->getConstantStrings() === [$type] */
	static bool isListOfItself(zval *constants, zval *type)
	{
		if (Z_TYPE_P(constants) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(constants)) != 1) return false;
		zval *only = zend_hash_index_find(Z_ARRVAL_P(constants), 0);
		return only != NULL && Z_TYPE_P(only) == IS_OBJECT && Z_OBJ_P(only) == Z_OBJ_P(type);
	}
};

} // namespace phpstanturbo

using phpstanturbo::StringUnionRule;

zv::Val pt_string_union_rule_apply(zval *types, zval *normalizedGroups)
{
	return StringUnionRule::apply(types, normalizedGroups);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_string_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\StringUnionRule");
	ptdecl::StringUnionRule::declareClass(cls);
	ptdecl::StringUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_STRING_UNION_RULE_TRAITS.kindMask);
	});
	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_STRING_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});
	cls.method<&StringUnionRule::apply, zp::Arr, zp::Arr>(sigs::apply);

	cls.shadow(&pt_ce_string_union_rule);
}

/* }}} */
