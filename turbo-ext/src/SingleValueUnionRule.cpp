/*
 * PHPStanTurbo\SingleValueUnionRule — native implementation of
 * PHPStan\Type\Combinator\SingleValueUnionRule.
 *
 * Declared as PHPStan\Type\Combinator\SingleValueUnionRule itself at
 * activation: final, implementing UnionRule, no state. apply() finds the
 * members of one value the twin's way — ints and strings by themselves, in
 * two maps, every other value by getValueKey() — and lets the one holding
 * the other stay, asking isSuperTypeOf() in the twin's order.
 */

#include "UnionRules.h"
#include "generated/SingleValueUnionRule.h"

#include <cmath>
#include <unordered_map>

namespace sigs = ptdecl::SingleValueUnionRule::sig;

zend_class_entry *pt_ce_single_value_union_rule = nullptr;

namespace phpstanturbo {

using unionrules::TypeList;

/* Mirrors PHPStan\Type\Combinator\SingleValueUnionRule. */
class SingleValueUnionRule
{
public:
	static constexpr zend_long kindMask = PT_SINGLE_VALUE_UNION_RULE_TRAITS.kindMask;

	static zv::Val apply(zval *types, zval *normalizedGroups)
	{
		(void) normalizedGroups;
		std::vector<zval *> members;
		if (UNEXPECTED(!unionrules::borrowObjects(types, members))) return zv::Val();
		size_t count = members.size();

		/* the index of the first member of each value: ints and strings
		 * keyed by themselves, in two maps as '1' and 1 are different
		 * values, the other values by getValueKey() */
		std::unordered_map<zend_long, size_t> byInt;
		zv::ScratchTable byString(8);
		zv::ScratchTable byKey(8);
		/* the later members of a value, by the index of the first one, in
		 * the order the first repeat of each was met */
		std::vector<std::pair<size_t, std::vector<size_t>>> repeats;
		std::unordered_map<size_t, size_t> repeatsOf;
		auto repeat = [&](size_t first, size_t i) {
			auto found = repeatsOf.find(first);
			if (found == repeatsOf.end()) {
				repeatsOf.emplace(first, repeats.size());
				repeats.push_back({ first, { i } });
				return;
			}
			repeats[found->second].second.push_back(i);
		};
		/* the first index of a string key in the table, or records i */
		auto firstOf = [](HashTable *table, zend_string *key, size_t i, size_t &first) {
			zval *found = zend_hash_find(table, key);
			if (found != NULL) {
				first = (size_t) Z_LVAL_P(found);
				return true;
			}
			zval index;
			ZVAL_LONG(&index, (zend_long) i);
			zend_hash_add_new(table, key, &index);
			return false;
		};

		for (size_t i = 0; i < count; i++) {
			zval *type = members[i];
			zv::Val values = pt_type_op(Z_OBJ_P(type), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
			if (UNEXPECTED(values.isUndef())) return zv::Val();
			zv::Val key;
			if (zend_hash_num_elements(Z_ARRVAL_P(values.raw())) != 0) {
				/* bool and the unions of constants have more than one value */
				if (zend_hash_num_elements(Z_ARRVAL_P(values.raw())) != 1) continue;
				zval *value = firstValue(values.raw());
				if (Z_TYPE_P(value) == IS_LONG) {
					auto found = byInt.find(Z_LVAL_P(value));
					if (found != byInt.end()) {
						repeat(found->second, i);
					} else {
						byInt.emplace(Z_LVAL_P(value), i);
					}
					continue;
				}
				if (Z_TYPE_P(value) == IS_STRING) {
					size_t first;
					if (firstOf(byString.table(), Z_STR_P(value), i, first)) repeat(first, i);
					continue;
				}
				key = getValueKey(type);
			} else {
				key = getEnumCaseKey(type);
			}
			if (UNEXPECTED(key.isUndef())) return zv::Val();
			if (Z_TYPE_P(key.raw()) != IS_STRING) continue;
			size_t first;
			if (firstOf(byKey.table(), Z_STR_P(key.raw()), i, first)) repeat(first, i);
		}
		if (repeats.empty()) return zv::Val::copyOf(zv::Ref(types));

		TypeList list;
		list.reserve(count);
		for (zval *member : members) {
			list.push_back(zv::Val::copyOf(zv::Ref(member)));
		}
		for (auto &[first, later] : repeats) {
			std::vector<size_t> indices;
			indices.reserve(later.size() + 1);
			indices.push_back(first);
			indices.insert(indices.end(), later.begin(), later.end());
			size_t indicesCount = indices.size();
			for (size_t x = 1; x < indicesCount; x++) {
				zv::Val type = zv::Val::copyOf(zv::Ref(list[indices[x]].raw()));
				for (size_t y = 0; y < x; y++) {
					if (list[indices[y]].isUndef()) continue;
					zval *other = list[indices[y]].raw();
					/* a template stands for a type, not for the value of its bound */
					int typeHasTemplate = unionrules::hasTemplateOrLateResolvableType(type.raw());
					if (UNEXPECTED(typeHasTemplate < 0)) return zv::Val();
					int otherHasTemplate = unionrules::hasTemplateOrLateResolvableType(other);
					if (UNEXPECTED(otherHasTemplate < 0)) return zv::Val();
					if (typeHasTemplate != otherHasTemplate) continue;
					int holdsOther = unionrules::isSuperTypeOfYes(type.raw(), other);
					if (UNEXPECTED(holdsOther < 0)) return zv::Val();
					if (holdsOther) {
						list[indices[y]] = std::move(type);
						list[indices[x]].release();
						break;
					}
					int heldByOther = unionrules::isSuperTypeOfYes(other, type.raw());
					if (UNEXPECTED(heldByOther < 0)) return zv::Val();
					if (heldByOther) {
						list[indices[x]].release();
						break;
					}
				}
			}
		}

		return unionrules::toList(list);
	}

	/* whether getValueKey() of the member is not null, without building the
	 * key; false = pending exception */
	[[nodiscard]] static bool isSingleValue(zval *type, bool &out)
	{
		int isConstant = unionrules::isYes(type, PT_OP_IS_CONSTANT_SCALAR_VALUE);
		if (UNEXPECTED(isConstant < 0)) return false;
		if (isConstant) {
			zv::Val values = pt_type_op(Z_OBJ_P(type), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
			if (UNEXPECTED(values.isUndef())) return false;
			out = zend_hash_num_elements(Z_ARRVAL_P(values.raw())) == 1;
			return true;
		}

		zv::Val enumCase = pt_type_op(Z_OBJ_P(type), PT_OP_GET_ENUM_CASE_OBJECT, 0, NULL);
		if (UNEXPECTED(enumCase.isUndef())) return false;
		if (Z_TYPE_P(enumCase.raw()) == IS_NULL) {
			out = false;
			return true;
		}
		int isBoolean = unionrules::isYes(type, PT_OP_IS_BOOLEAN);
		if (UNEXPECTED(isBoolean < 0)) return false;
		out = !isBoolean;
		return true;
	}

	/* the value of a member that has one, the same for the members holding
	 * the same value, or null */
	static zv::Val getValueKey(zval *type)
	{
		int isConstant = unionrules::isYes(type, PT_OP_IS_CONSTANT_SCALAR_VALUE);
		if (UNEXPECTED(isConstant < 0)) return zv::Val();
		if (!isConstant) return getEnumCaseKey(type);

		zv::Val values = pt_type_op(Z_OBJ_P(type), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
		if (UNEXPECTED(values.isUndef())) return zv::Val();
		if (zend_hash_num_elements(Z_ARRVAL_P(values.raw())) != 1) return zv::Val::null();
		zval *value = firstValue(values.raw());

		/* the type before the value: '1', 1 and 1.0 are different values */
		switch (Z_TYPE_P(value)) {
			case IS_LONG: {
				char buf[MAX_LENGTH_OF_LONG + 8];
				int len = snprintf(buf, sizeof buf, "i" ZEND_LONG_FMT, Z_LVAL_P(value));
				return zv::Val::string(buf, (size_t) len);
			}
			case IS_STRING:
				return zv::Val::adoptString(zend_string_concat2("s", 1, Z_STRVAL_P(value), Z_STRLEN_P(value)));
			case IS_DOUBLE:
				return serializedFloat(Z_DVAL_P(value));
			case IS_TRUE:
				return zv::Val::string("bool:1", 6);
			case IS_FALSE:
				return zv::Val::string("bool:", 5);
			case IS_NULL:
				return zv::Val::string("null:", 5);
			default: {
				/* get_debug_type($value) . ':' . $value of a value no
				 * constant scalar holds */
				zend_string *str = zval_try_get_string(value);
				if (UNEXPECTED(str == NULL)) return zv::Val();
				const char *debugType = zend_zval_value_name(value);
				zend_string *result = zend_string_concat3(debugType, strlen(debugType), ":", 1, ZSTR_VAL(str), ZSTR_LEN(str));
				zend_string_release(str);
				return zv::Val::adoptString(result);
			}
		}
	}

private:
	static zval *firstValue(zval *values)
	{
		for (zv::ArrayEntry entry : zv::ArrRef(values)) {
			return entry.value().deref().raw();
		}
		return NULL;
	}

	/* serialize($value) of a float under the default serialize_precision
	 * of -1: the shortest representation, INF, -INF and NAN by name */
	static zv::Val serializedFloat(double value)
	{
		char buf[ZEND_DOUBLE_MAX_LENGTH + 4];
		memcpy(buf, "d:", 2);
		if (std::isnan(value)) {
			memcpy(buf + 2, "NAN", 3);
			buf[5] = ';';
			return zv::Val::string(buf, 6);
		}
		zend_gcvt(value, -1, '.', 'E', buf + 2);
		size_t len = strlen(buf);
		buf[len] = ';';
		return zv::Val::string(buf, len + 1);
	}

	static zv::Val getEnumCaseKey(zval *type)
	{
		zv::Val enumCase = pt_type_op(Z_OBJ_P(type), PT_OP_GET_ENUM_CASE_OBJECT, 0, NULL);
		if (UNEXPECTED(enumCase.isUndef())) return zv::Val();
		if (Z_TYPE_P(enumCase.raw()) == IS_NULL) return zv::Val::null();
		int isBoolean = unionrules::isYes(type, PT_OP_IS_BOOLEAN);
		if (UNEXPECTED(isBoolean < 0)) return zv::Val();
		if (isBoolean) return zv::Val::null();

		zv::Val className = pt_type_call(Z_OBJ_P(enumCase.raw()), PT_LC("getclassname"), 0, NULL);
		if (UNEXPECTED(className.isUndef())) return zv::Val();
		zv::Val caseName = pt_type_call(Z_OBJ_P(enumCase.raw()), PT_LC("getenumcasename"), 0, NULL);
		if (UNEXPECTED(caseName.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(className.raw()) != IS_STRING || Z_TYPE_P(caseName.raw()) != IS_STRING)) {
			zend_type_error("phpstan_turbo: getClassName() and getEnumCaseName() must return strings");
			return zv::Val();
		}
		zend_string *left = Z_STR_P(className.raw());
		zend_string *right = Z_STR_P(caseName.raw());
		size_t len = 5 + ZSTR_LEN(left) + 2 + ZSTR_LEN(right);
		zend_string *key = zend_string_alloc(len, 0);
		char *p = ZSTR_VAL(key);
		memcpy(p, "enum:", 5);
		p += 5;
		memcpy(p, ZSTR_VAL(left), ZSTR_LEN(left));
		p += ZSTR_LEN(left);
		memcpy(p, "::", 2);
		p += 2;
		memcpy(p, ZSTR_VAL(right), ZSTR_LEN(right));
		p[ZSTR_LEN(right)] = '\0';
		return zv::Val::adoptString(key);
	}
};

} // namespace phpstanturbo

using phpstanturbo::SingleValueUnionRule;

zv::Val pt_single_value_union_rule_apply(zval *types, zval *normalizedGroups)
{
	return SingleValueUnionRule::apply(types, normalizedGroups);
}

bool pt_single_value_union_rule_is_single_value(zval *type, bool &out)
{
	return SingleValueUnionRule::isSingleValue(type, out);
}

zv::Val pt_single_value_union_rule_get_value_key(zval *type)
{
	return SingleValueUnionRule::getValueKey(type);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_single_value_union_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SingleValueUnionRule");
	ptdecl::SingleValueUnionRule::declareClass(cls);
	ptdecl::SingleValueUnionRule::declareProperties(cls);

	cls.method(sigs::getKindMask, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_LONG(PT_SINGLE_VALUE_UNION_RULE_TRAITS.kindMask);
	});
	cls.method(sigs::mergesConstantScalarValues, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_BOOL(PT_SINGLE_VALUE_UNION_RULE_TRAITS.mergesConstantScalarValues);
	});
	cls.method<&SingleValueUnionRule::apply, zp::Arr, zp::Arr>(sigs::apply);
	cls.method<&SingleValueUnionRule::isSingleValue, zp::Obj>(sigs::isSingleValue);
	cls.method<&SingleValueUnionRule::getValueKey, zp::Obj>(sigs::getValueKey);

	cls.shadow(&pt_ce_single_value_union_rule);
}

/* }}} */
