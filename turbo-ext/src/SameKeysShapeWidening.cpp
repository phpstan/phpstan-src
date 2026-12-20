/*
 * PHPStanTurbo\SameKeysShapeWidening — native implementation of
 * PHPStan\Type\Combinator\SameKeysShapeWidening, a WideningStep that
 * ArrayWidening.cpp runs through sameKeysShapeWideningApply()
 * (ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/SameKeysShapeWidening.h"

namespace sigs = ptdecl::SameKeysShapeWidening::sig;

#include <string>
#include <unordered_map>

static zend_class_entry *pt_ce_same_keys_shape_widening = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\SameKeysShapeWidening. */
class SameKeysShapeWidening
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		/* the shapes by the signature of their keys, in the order the
		 * signatures are first seen */
		std::vector<TypeList> groups;
		std::unordered_map<std::string, size_t> groupOf;
		TypeList others;
		std::string signature;
		for (zv::Val &typeVal : types) {
			zval *type = typeVal.raw();
			zv::Val shape = asShape(type);
			if (UNEXPECTED(shape.isUndef())) return APPLIED_FAILED;
			if (shape.isNull()) {
				others.push_back(copyOf(type));
				continue;
			}
			zend_long isList = trinaryOp(shape.raw(), PT_OP_IS_LIST);
			if (UNEXPECTED(isList < 0)) return APPLIED_FAILED;
			signature.assign(isList == PT_TRI_YES ? "L" : "A");
			zv::Val keyTypes = getKeyTypes(shape.raw());
			if (UNEXPECTED(keyTypes.isUndef())) return APPLIED_FAILED;
			for (zv::ArrayEntry entry : zv::ArrRef(keyTypes.raw())) {
				zv::Val key = op(entry.value().deref().raw(), PT_OP_GET_VALUE);
				if (UNEXPECTED(key.isUndef())) return APPLIED_FAILED;
				zv::Args args{(zend_long) entry.indexKey()};
				zv::Val optional = call(shape.raw(), PT_LC("isoptionalkey"), 1, args);
				if (UNEXPECTED(optional.isUndef())) return APPLIED_FAILED;
				signature.push_back(',');
				signature.push_back(zend_is_true(optional.raw()) ? '?' : '!');
				if (Z_TYPE_P(key.raw()) == IS_LONG) {
					signature.push_back('i');
					signature.append(std::to_string(Z_LVAL_P(key.raw())));
				} else {
					zend_string *string = zval_get_string(key.raw());
					signature.push_back('s');
					signature.append(ZSTR_VAL(string), ZSTR_LEN(string));
					zend_string_release(string);
				}
			}
			auto found = groupOf.find(signature);
			if (found == groupOf.end()) {
				groupOf.emplace(signature, groups.size());
				groups.emplace_back();
				groups.back().push_back(std::move(shape));
				continue;
			}
			groups[found->second].push_back(std::move(shape));
		}

		TypeList result = std::move(others);
		bool merged = false;
		for (TypeList &group : groups) {
			if (group.size() == 1) {
				result.push_back(std::move(group[0]));
				continue;
			}
			zv::Val mergedShape = merge(group);
			if (UNEXPECTED(mergedShape.isUndef())) return APPLIED_FAILED;
			zv::Val widened = widenValueTypes(mergedShape.raw());
			if (UNEXPECTED(widened.isUndef())) return APPLIED_FAILED;
			result.push_back(std::move(widened));
			merged = true;
		}

		if (!merged) return APPLIED_UNCHANGED;
		out = std::move(result);
		return APPLIED_CHANGED;
	}

	/* the arrays merged like a chain of mergeWith() calls, the constant
	 * scalar values at a key unioned at once (see the twin); UNDEF =
	 * pending exception */
	static zv::Val merge(TypeList &arrays)
	{
		/* the value types at the keys where every array holds only
		 * constant scalars, by the index of the key (-1 = not such a key) */
		std::vector<TypeList> constantScalarValueTypes;
		std::vector<char> isConstantScalarKey;
		int firstIsTemplate = instanceOfMap(arrays[0].raw(), PT_CLASS_TEMPLATE_TYPE);
		if (UNEXPECTED(firstIsTemplate < 0)) return zv::Val();
		zend_ulong slots = 0;
		if (!firstIsTemplate) {
			zv::Val valueTypes = getValueTypes(arrays[0].raw());
			if (UNEXPECTED(valueTypes.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(valueTypes.raw())) {
				zend_ulong i = entry.indexKey();
				if (i + 1 > slots) slots = i + 1;
			}
			constantScalarValueTypes.resize(slots);
			isConstantScalarKey.resize(slots, 0);
			for (zv::ArrayEntry entry : zv::ArrRef(valueTypes.raw())) {
				isConstantScalarKey[entry.indexKey()] = 1;
			}
		}
		for (zv::Val &array : arrays) {
			zv::Val valueTypes = getValueTypes(array.raw());
			if (UNEXPECTED(valueTypes.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(valueTypes.raw())) {
				zend_ulong i = entry.indexKey();
				if (i >= slots || !isConstantScalarKey[i]) continue;
				zval *valueType = entry.value().deref().raw();
				/* the classes whose union is a plain concatenation of their
				 * members, deduplicated - not ones merely holding a constant scalar */
				int plainUnion = isPlainUnion(valueType, false);
				if (UNEXPECTED(plainUnion < 0)) return zv::Val();
				TypeList members;
				if (plainUnion) {
					if (UNEXPECTED(!unionMembers(valueType, members))) return zv::Val();
				} else {
					members.push_back(copyOf(valueType));
				}
				bool allConstantScalars = true;
				for (zv::Val &member : members) {
					int isConstantScalar = instanceOfMap(member.raw(), PT_CLASS_CONSTANT_SCALAR_TYPE);
					if (UNEXPECTED(isConstantScalar < 0)) return zv::Val();
					int isTemplate = isConstantScalar ? instanceOfMap(member.raw(), PT_CLASS_TEMPLATE_TYPE) : 0;
					if (UNEXPECTED(isTemplate < 0)) return zv::Val();
					if (!isConstantScalar || isTemplate) {
						allConstantScalars = false;
						break;
					}
				}
				if (!allConstantScalars) {
					isConstantScalarKey[i] = 0;
					constantScalarValueTypes[i].clear();
					continue;
				}
				constantScalarValueTypes[i].push_back(copyOf(valueType));
			}
		}
		bool anyConstantScalarKey = false;
		for (char is : isConstantScalarKey) {
			anyConstantScalarKey = anyConstantScalarKey || is;
		}

		zval placeholder;
		if (UNEXPECTED(!pt_never_type_new(&placeholder, true))) return zv::Val();
		zv::Val placeholderType = zv::Val::adopt(placeholder);
		zv::Val merged;
		for (zv::Val &arrayVal : arrays) {
			zv::Val array = copyOf(arrayVal.raw());
			if (anyConstantScalarKey) {
				zv::Val valueTypes = getValueTypes(array.raw());
				if (UNEXPECTED(valueTypes.isUndef())) return zv::Val();
				zv::Arr replaced = zv::Arr::copyOfTable(Z_ARRVAL_P(valueTypes.raw()));
				replaced.separate();
				for (zend_ulong i = 0; i < slots; i++) {
					if (!isConstantScalarKey[i]) continue;
					Z_ADDREF_P(placeholderType.raw());
					zend_hash_index_update(replaced.table(), i, placeholderType.raw());
				}
				array = shapeWithValueTypes(array.raw(), replaced.raw());
				if (UNEXPECTED(array.isUndef())) return zv::Val();
			}
			if (merged.isUndef()) {
				merged = std::move(array);
				continue;
			}
			merged = call(merged.raw(), PT_LC("mergewith"), 1, array.raw());
			if (UNEXPECTED(merged.isUndef())) return zv::Val();
		}

		if (!anyConstantScalarKey) return merged;

		zv::Val valueTypes = getValueTypes(merged.raw());
		if (UNEXPECTED(valueTypes.isUndef())) return zv::Val();
		zv::Arr unioned = zv::Arr::copyOfTable(Z_ARRVAL_P(valueTypes.raw()));
		unioned.separate();
		for (zend_ulong i = 0; i < slots; i++) {
			if (!isConstantScalarKey[i]) continue;
			zv::Val valueType = combinatorUnion(constantScalarValueTypes[i]);
			if (UNEXPECTED(valueType.isUndef())) return zv::Val();
			zval value = valueType.take();
			zend_hash_index_update(unioned.table(), i, &value);
		}

		return shapeWithValueTypes(merged.raw(), unioned.raw());
	}
};

Applied sameKeysShapeWideningApply(TypeList &types, TypeList &out)
{
	return SameKeysShapeWidening::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_same_keys_shape_widening)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SameKeysShapeWidening");
	ptdecl::SameKeysShapeWidening::declareClass(cls);
	ptdecl::SameKeysShapeWidening::declareProperties(cls);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::sameKeysShapeWideningApply, return_value);
	});

	cls.shadow(&pt_ce_same_keys_shape_widening);
}

/* }}} */
