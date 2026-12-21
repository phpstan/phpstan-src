/*
 * PHPStanTurbo\OversizedArrayWidening — native implementation of
 * PHPStan\Type\Combinator\OversizedArrayWidening, a WideningStep that
 * ArrayWidening.cpp runs through oversizedArrayWideningApply()
 * (ArrayUnion.h). The twin's traversal closures are native callbacks
 * (pt_type_native_callback(), TypeTraits.h): the outer one with the
 * by-reference `$isOversized` in its first state slot and `$keepConstants`
 * in its second, the inner one with `$keepConstants` in its first.
 */

#include "ArrayUnion.h"
#include "generated/OversizedArrayWidening.h"

namespace sigs = ptdecl::OversizedArrayWidening::sig;

#include <string>
#include <unordered_map>

static zend_class_entry *pt_ce_oversized_array_widening = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\OversizedArrayWidening. */
class OversizedArrayWidening
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		zend_long count = combinatorCountConstantArrayValueTypes(types);
		if (UNEXPECTED(count < 0)) return APPLIED_FAILED;
		bool keepConstants = count <= PT_CONSTANT_ARRAY_TYPE_BUILDER_ARRAY_COUNT_LIMIT;
		TypeList results;
		TypeList emptyArrays;
		bool eachIsOversized = true;
		for (zv::Val &typeVal : types) {
			zval *type = typeVal.raw();
			int empty = isEmptyConstantArray(type);
			if (UNEXPECTED(empty < 0)) return APPLIED_FAILED;
			if (empty) {
				emptyArrays.push_back(copyOf(type));
				continue;
			}

			zval isOversized, keep;
			ZVAL_FALSE(&isOversized);
			ZVAL_BOOL(&keep, keepConstants);
			zv::Val callback = pt_type_native_callback(degradeCallback, &isOversized, &keep);
			if (UNEXPECTED(callback.isUndef())) return APPLIED_FAILED;
			zval mapped;
			if (UNEXPECTED(!pt_type_traverser_map(&mapped, type, callback.raw()))) return APPLIED_FAILED;
			zv::Val result = zv::Val::adopt(mapped);

			zval *oversized = pt_type_native_callback_state(callback.raw(), 0);
			ZVAL_DEREF(oversized);
			if (!zend_is_true(oversized)) {
				eachIsOversized = false;
			}

			results.push_back(std::move(result));
		}

		if (!eachIsOversized || results.empty()) {
			out = std::move(emptyArrays);
			for (zv::Val &result : results) {
				out.push_back(std::move(result));
			}
			return APPLIED_CHANGED;
		}

		/* a value type holding shapes, such as `int|array{a: int}`, merges
		 * its arrays only, and the rest of it stays beside them */
		TypeList arrays;
		TypeList otherTypes;
		TypeList emptyMembers;
		for (zv::Val &resultVal : results) {
			zval *result = resultVal.raw();
			TypeList members;
			int isUnion = 0;
			if (instanceOf(result, pt_ce_union_type)) {
				int isTemplate = instanceOfMap(result, PT_CLASS_TEMPLATE_TYPE);
				if (UNEXPECTED(isTemplate < 0)) return APPLIED_FAILED;
				isUnion = !isTemplate;
			}
			if (isUnion) {
				if (UNEXPECTED(!unionMembers(result, members))) return APPLIED_FAILED;
			} else {
				members.push_back(copyOf(result));
			}
			for (zv::Val &memberVal : members) {
				zval *member = memberVal.raw();
				zend_long isArray = trinaryOp(member, PT_OP_IS_ARRAY);
				if (UNEXPECTED(isArray < 0)) return APPLIED_FAILED;
				if (isArray != PT_TRI_YES) {
					otherTypes.push_back(std::move(memberVal));
					continue;
				}
				int empty = isEmptyConstantArray(member);
				if (UNEXPECTED(empty < 0)) return APPLIED_FAILED;
				if (empty) {
					emptyMembers.push_back(std::move(memberVal));
				} else {
					arrays.push_back(std::move(memberVal));
				}
			}
		}
		if (arrays.empty()) {
			out = std::move(emptyArrays);
			for (zv::Val &result : results) {
				out.push_back(std::move(result));
			}
			return APPLIED_CHANGED;
		}

		bool eachIsList = true;
		TypeList keyTypes;
		TypeList valueTypes;
		for (zv::Val &array : arrays) {
			zv::Val keyType = op(array.raw(), PT_OP_GET_ITERABLE_KEY_TYPE);
			if (UNEXPECTED(keyType.isUndef())) return APPLIED_FAILED;
			keyTypes.push_back(std::move(keyType));
			zv::Val valueType = op(array.raw(), PT_OP_GET_ITERABLE_VALUE_TYPE);
			if (UNEXPECTED(valueType.isUndef())) return APPLIED_FAILED;
			valueTypes.push_back(std::move(valueType));
			zend_long isList = trinaryOp(array.raw(), PT_OP_IS_LIST);
			if (UNEXPECTED(isList < 0)) return APPLIED_FAILED;
			if (isList == PT_TRI_YES) continue;
			eachIsList = false;
		}

		zv::Val keyType = combinatorUnion(keyTypes);
		if (UNEXPECTED(keyType.isUndef())) return APPLIED_FAILED;
		zv::Val unionedValueType = combinatorUnion(valueTypes);
		if (UNEXPECTED(unionedValueType.isUndef())) return APPLIED_FAILED;
		zv::Val valueType = combinatorWiden(unionedValueType.raw());
		if (UNEXPECTED(valueType.isUndef())) return APPLIED_FAILED;

		if (instanceOf(valueType.raw(), pt_ce_union_type)) {
			zv::Val members = arrayOp(valueType.raw(), PT_OP_GET_TYPES, "getTypes");
			if (UNEXPECTED(members.isUndef())) return APPLIED_FAILED;
			if (countOf(members) > PT_CONSTANT_ARRAY_TYPE_BUILDER_ARRAY_COUNT_LIMIT) {
				zv::Val lessSpecific = lessSpecificPrecision();
				if (UNEXPECTED(lessSpecific.isUndef())) return APPLIED_FAILED;
				valueType = call(valueType.raw(), PT_LC("generalize"), 1, lessSpecific.raw());
				if (UNEXPECTED(valueType.isUndef())) return APPLIED_FAILED;
			}
		}

		zv::Val oversized = oversizedArray(keyType.raw(), valueType.raw(), eachIsList);
		if (UNEXPECTED(oversized.isUndef())) return APPLIED_FAILED;
		out = std::move(emptyArrays);
		for (zv::Val &member : emptyMembers) {
			out.push_back(std::move(member));
		}
		for (zv::Val &other : otherTypes) {
			out.push_back(std::move(other));
		}
		out.push_back(std::move(oversized));
		return APPLIED_CHANGED;
	}

	/* $type->isConstantArray()->yes() && $type->isIterableAtLeastOnce()->no();
	 * -1 = pending exception */
	static int isEmptyConstantArray(zval *type)
	{
		zend_long isConstantArray = trinaryOp(type, PT_OP_IS_CONSTANT_ARRAY);
		if (UNEXPECTED(isConstantArray < 0)) return -1;
		if (isConstantArray != PT_TRI_YES) return 0;
		zend_long nonEmpty = trinaryOp(type, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
		if (UNEXPECTED(nonEmpty < 0)) return -1;
		return nonEmpty == PT_TRI_NO ? 1 : 0;
	}

	static zv::Val moreSpecificPrecision()
	{
		static pt_method_site site;
		return pt_call_static_cached(site, PT_CLASS_GENERALIZE_PRECISION, PT_LC("morespecific"), 0, NULL);
	}

	static zv::Val lessSpecificPrecision()
	{
		static pt_method_site site;
		return pt_call_static_cached(site, PT_CLASS_GENERALIZE_PRECISION, PT_LC("lessspecific"), 0, NULL);
	}

	/* the (Type $type, callable $traverse) pair a traversal callback
	 * receives; false with an Error pending on anything else */
	[[nodiscard]] static bool callbackArgs(uint32_t argc, zval *argv, zval *&type, zval *&traverse)
	{
		if (UNEXPECTED(argc != 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: the OversizedArrayWidening traversal callback expects (Type, callable)");
			return false;
		}
		type = &argv[0];
		traverse = &argv[1];
		return true;
	}

	/* the outer closure of apply(): use (&$isOversized, $keepConstants) */
	static void degradeCallback(zval *isOversized, zval *keepConstants, uint32_t argc, zval *argv, zval *return_value)
	{
		zval *type, *traverse;
		if (UNEXPECTED(!callbackArgs(argc, argv, type, traverse))) return;
		if (!instanceOf(type, pt_ce_constant_array_type)) {
			(void) pt_type_traverser_traverse(return_value, traverse, type);
			return;
		}

		zend_long nonEmpty = trinaryOp(type, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
		if (UNEXPECTED(nonEmpty < 0)) return;
		if (nonEmpty == PT_TRI_NO) {
			RETURN_COPY(type);
		}

		zval *slot = isOversized;
		ZVAL_DEREF(slot);
		zval_ptr_dtor(slot);
		ZVAL_TRUE(slot);

		zv::Val degraded = degrade(type, zend_is_true(keepConstants));
		if (UNEXPECTED(degraded.isUndef())) return;
		degraded.intoReturnValue(return_value);
	}

	/* the closure of degrade() over a value: use ($keepConstants) */
	static void degradeValueCallback(zval *keepConstants, zval *unused, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) unused;
		zval *type, *innerTraverse;
		if (UNEXPECTED(!callbackArgs(argc, argv, type, innerTraverse))) return;
		bool isConstantArray = instanceOf(type, pt_ce_constant_array_type);
		if (isConstantArray) {
			zend_long nonEmpty = trinaryOp(type, PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
			if (UNEXPECTED(nonEmpty < 0)) return;
			if (nonEmpty == PT_TRI_NO) {
				RETURN_COPY(type);
			}
		}

		if (instanceOf(type, pt_ce_array_type) || isConstantArray) {
			zval oversized;
			if (UNEXPECTED(!pt_oversized_array_type_new(&oversized))) return;
			zv::Arr members = zv::Arr::create(2);
			members.push(zv::Ref(type));
			members.push(zv::Val::adopt(oversized));
			(void) pt_intersection_type_new(return_value, members.raw());
			return;
		}

		int isConstantScalar = instanceOfMap(type, PT_CLASS_CONSTANT_SCALAR_TYPE);
		if (UNEXPECTED(isConstantScalar < 0)) return;
		if (isConstantScalar) {
			if (zend_is_true(keepConstants)) {
				RETURN_COPY(type);
			}
			zv::Val moreSpecific = moreSpecificPrecision();
			if (UNEXPECTED(moreSpecific.isUndef())) return;
			zv::Val generalized = call(type, PT_LC("generalize"), 1, moreSpecific.raw());
			if (UNEXPECTED(generalized.isUndef())) return;
			generalized.intoReturnValue(return_value);
			return;
		}

		(void) pt_type_traverser_traverse(return_value, innerTraverse, type);
	}

	/* the members of a describe()-keyed map, in the order their keys were
	 * first set, each the last value set at its key */
	struct DescribedTypes
	{
		std::unordered_map<std::string, size_t> positions;
		TypeList types;

		/* false = pending exception */
		bool set(zv::Val type)
		{
			zval *precise = pt_verbosity_level_singleton(PT_VERBOSITY_LEVEL_PRECISE);
			if (UNEXPECTED(precise == NULL)) return false;
			zv::Val description = op(type.raw(), PT_OP_DESCRIBE, 1, precise);
			if (UNEXPECTED(description.isUndef())) return false;
			if (UNEXPECTED(Z_TYPE_P(description.raw()) != IS_STRING)) {
				zend_type_error("phpstan_turbo: describe() must return string");
				return false;
			}
			std::string key(Z_STRVAL_P(description.raw()), Z_STRLEN_P(description.raw()));
			auto found = positions.find(key);
			if (found != positions.end()) {
				types[found->second] = std::move(type);
				return true;
			}
			positions.emplace(std::move(key), types.size());
			types.push_back(std::move(type));
			return true;
		}
	};

	static zv::Val degrade(zval *type, bool keepConstants)
	{
		bool isList = true;
		DescribedTypes valueTypes;
		DescribedTypes keyTypes;
		zend_long nextAutoIndex = 0;
		zv::Val innerValueTypes = getValueTypes(type);
		if (UNEXPECTED(innerValueTypes.isUndef())) return zv::Val();
		zv::Val innerKeyTypes = getKeyTypes(type);
		if (UNEXPECTED(innerKeyTypes.isUndef())) return zv::Val();
		zval keep;
		ZVAL_BOOL(&keep, keepConstants);
		for (zv::ArrayEntry entry : zv::ArrRef(innerKeyTypes.raw())) {
			zval *innerKeyType = entry.value().deref().raw();
			if (!instanceOf(innerKeyType, pt_ce_constant_integer_type)) {
				isList = false;
			} else {
				zv::Val value = op(innerKeyType, PT_OP_GET_VALUE);
				if (UNEXPECTED(value.isUndef())) return zv::Val();
				zend_long key = zval_get_long(value.raw());
				if (Z_TYPE_P(value.raw()) != IS_LONG || key != nextAutoIndex) {
					isList = false;
					nextAutoIndex = key + 1;
				} else {
					nextAutoIndex++;
				}
			}

			zv::Val generalizedKeyType;
			if (keepConstants) {
				generalizedKeyType = copyOf(innerKeyType);
			} else {
				zv::Val moreSpecific = moreSpecificPrecision();
				if (UNEXPECTED(moreSpecific.isUndef())) return zv::Val();
				generalizedKeyType = call(innerKeyType, PT_LC("generalize"), 1, moreSpecific.raw());
				if (UNEXPECTED(generalizedKeyType.isUndef())) return zv::Val();
			}
			if (UNEXPECTED(!keyTypes.set(std::move(generalizedKeyType)))) return zv::Val();

			/* the inner traversal of the value position, see the twin */
			zval *innerValueType = zend_hash_index_find(Z_ARRVAL_P(innerValueTypes.raw()), entry.indexKey());
			if (UNEXPECTED(innerValueType == NULL || Z_TYPE_P(innerValueType) != IS_OBJECT)) {
				zend_throw_error(NULL, "phpstan_turbo: a shape has no value type at a key");
				return zv::Val();
			}
			zv::Val callback = pt_type_native_callback(degradeValueCallback, &keep, NULL);
			if (UNEXPECTED(callback.isUndef())) return zv::Val();
			zval mapped;
			if (UNEXPECTED(!pt_type_traverser_map(&mapped, innerValueType, callback.raw()))) return zv::Val();
			if (UNEXPECTED(!valueTypes.set(zv::Val::adopt(mapped)))) return zv::Val();
		}

		zv::Val keyType = combinatorUnion(keyTypes.types);
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		zv::Val unionedValueType = combinatorUnion(valueTypes.types);
		if (UNEXPECTED(unionedValueType.isUndef())) return zv::Val();
		zv::Val valueType = combinatorWiden(unionedValueType.raw());
		if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		return oversizedArray(keyType.raw(), valueType.raw(), isList);
	}

	static zv::Val oversizedArray(zval *keyType, zval *valueType, bool isList)
	{
		TypeList accessories;
		zval created;
		if (isList) {
			if (UNEXPECTED(!pt_accessory_array_list_type_new(&created))) return zv::Val();
			accessories.push_back(zv::Val::adopt(created));
		}
		if (UNEXPECTED(!pt_non_empty_array_type_new(&created))) return zv::Val();
		accessories.push_back(zv::Val::adopt(created));
		if (UNEXPECTED(!pt_oversized_array_type_new(&created))) return zv::Val();
		accessories.push_back(zv::Val::adopt(created));

		zval array;
		if (UNEXPECTED(!pt_array_type_new(&array, keyType, valueType))) return zv::Val();
		zv::Val arrayType = zv::Val::adopt(array);
		return combinatorIntersect(arrayType.raw(), accessories);
	}
};

Applied oversizedArrayWideningApply(TypeList &types, TypeList &out)
{
	return OversizedArrayWidening::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_oversized_array_widening)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\OversizedArrayWidening");
	ptdecl::OversizedArrayWidening::declareClass(cls);
	ptdecl::OversizedArrayWidening::declareProperties(cls);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::oversizedArrayWideningApply, return_value);
	});

	cls.shadow(&pt_ce_oversized_array_widening);
}

/* }}} */
