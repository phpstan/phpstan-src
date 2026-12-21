/*
 * PHPStanTurbo\SharedKeyShapeWidening — native implementation of
 * PHPStan\Type\Combinator\SharedKeyShapeWidening, a WideningStep that
 * ArrayWidening.cpp runs through sharedKeyShapeWideningApply()
 * (ArrayUnion.h). The twin's tables keyed by array keys are engine hash
 * tables, with PHP's key coercion.
 */

#include "ArrayUnion.h"
#include "generated/SharedKeyShapeWidening.h"

namespace sigs = ptdecl::SharedKeyShapeWidening::sig;

static zend_class_entry *pt_ce_shared_key_shape_widening = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\SharedKeyShapeWidening. */
class SharedKeyShapeWidening
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		int foldsToNothing = foldsToNoRecord(types);
		if (UNEXPECTED(foldsToNothing < 0)) return APPLIED_FAILED;
		if (foldsToNothing) return APPLIED_UNCHANGED;

		zv::Val merged;
		TypeList result;
		zend_long largestShapeSize = 0;
		for (zv::Val &typeVal : types) {
			zval *type = typeVal.raw();
			zv::Val shape = asShape(type);
			if (UNEXPECTED(shape.isUndef())) return APPLIED_FAILED;
			bool isShape = !shape.isNull();
			if (isShape) {
				zend_long nonEmpty = trinaryOp(shape.raw(), PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
				if (UNEXPECTED(nonEmpty < 0)) return APPLIED_FAILED;
				isShape = nonEmpty == PT_TRI_YES;
			}
			if (!isShape) {
				result.push_back(copyOf(type));
				continue;
			}
			zend_long size = keyCount(shape.raw());
			if (UNEXPECTED(size < 0)) return APPLIED_FAILED;
			largestShapeSize = largestShapeSize > size ? largestShapeSize : size;
			if (merged.isUndef()) {
				merged = std::move(shape);
				continue;
			}
			merged = fold(merged.raw(), shape.raw());
			if (UNEXPECTED(merged.isUndef())) return APPLIED_FAILED;
			if (merged.isNull()) return APPLIED_UNCHANGED;
		}
		if (merged.isUndef()) return APPLIED_UNCHANGED;

		bool folded = result.size() + 1 < types.size();
		merged = widenValueTypes(merged.raw());
		if (UNEXPECTED(merged.isUndef())) return APPLIED_FAILED;
		zend_long mergedKeyCount = keyCount(merged.raw());
		if (UNEXPECTED(mergedKeyCount < 0)) return APPLIED_FAILED;
		bool allOptional = false;
		if (folded) {
			zv::Val optionalKeys = getOptionalKeys(merged.raw());
			if (UNEXPECTED(optionalKeys.isUndef())) return APPLIED_FAILED;
			allOptional = (zend_long) countOf(optionalKeys) >= mergedKeyCount;
		}
		if (folded && allOptional) {
			if (largestShapeSize < mergedKeyCount) return APPLIED_UNCHANGED;

			/* every folded shape is non-empty, but no key is in all of them */
			zval nonEmpty;
			if (UNEXPECTED(!pt_non_empty_array_type_new(&nonEmpty))) return APPLIED_FAILED;
			TypeList accessory;
			accessory.push_back(zv::Val::adopt(nonEmpty));
			zv::Val intersected = combinatorIntersect(merged.raw(), accessory);
			if (UNEXPECTED(intersected.isUndef())) return APPLIED_FAILED;
			result.push_back(std::move(intersected));
		} else {
			result.push_back(std::move(merged));
		}
		int within = isWithinLimit(result);
		if (UNEXPECTED(within < 0)) return APPLIED_FAILED;
		if (!within) return APPLIED_UNCHANGED;
		out = std::move(result);
		return APPLIED_CHANGED;
	}

	/* count($shape->getKeyTypes()); -1 = pending exception */
	static zend_long keyCount(zval *shape)
	{
		zv::Val keyTypes = getKeyTypes(shape);
		if (UNEXPECTED(keyTypes.isUndef())) return -1;
		return (zend_long) countOf(keyTypes);
	}

	/* $table[$key] ?? 0 of a table of counts */
	static zend_long countAt(HashTable *table, zval *key)
	{
		zval *found = Z_TYPE_P(key) == IS_LONG ? zend_hash_index_find(table, (zend_ulong) Z_LVAL_P(key)) : zend_symtable_find(table, Z_STR_P(key));
		return found != NULL ? Z_LVAL_P(found) : 0;
	}

	static void setCount(HashTable *table, zval *key, zend_long count)
	{
		zval value;
		ZVAL_LONG(&value, count);
		if (Z_TYPE_P(key) == IS_LONG) {
			zend_hash_index_update(table, (zend_ulong) Z_LVAL_P(key), &value);
		} else {
			zend_symtable_update(table, Z_STR_P(key), &value);
		}
	}

	/* 1 / 0, -1 = pending exception */
	static int foldsToNoRecord(TypeList &types)
	{
		zend_long shapeCount = 0;
		zend_long largestShapeSize = 0;
		zv::ScratchTable keyCounts(8);
		zv::ScratchTable requiredCounts(8);
		for (zv::Val &typeVal : types) {
			zv::Val shape = asShape(typeVal.raw());
			if (UNEXPECTED(shape.isUndef())) return -1;
			if (shape.isNull()) continue;
			zend_long nonEmpty = trinaryOp(shape.raw(), PT_OP_IS_ITERABLE_AT_LEAST_ONCE);
			if (UNEXPECTED(nonEmpty < 0)) return -1;
			if (nonEmpty != PT_TRI_YES) continue;
			zend_long isUnsealed = trinaryOp(shape.raw(), PT_OP_IS_UNSEALED);
			if (UNEXPECTED(isUnsealed < 0)) return -1;
			if (isUnsealed == PT_TRI_YES) return 0;
			shapeCount++;
			zv::Val keyTypes = getKeyTypes(shape.raw());
			if (UNEXPECTED(keyTypes.isUndef())) return -1;
			zend_long size = (zend_long) countOf(keyTypes);
			largestShapeSize = largestShapeSize > size ? largestShapeSize : size;
			for (zv::ArrayEntry entry : zv::ArrRef(keyTypes.raw())) {
				zv::Val key = op(entry.value().deref().raw(), PT_OP_GET_VALUE);
				if (UNEXPECTED(key.isUndef())) return -1;
				if (UNEXPECTED(Z_TYPE_P(key.raw()) != IS_LONG && Z_TYPE_P(key.raw()) != IS_STRING)) {
					zend_type_error("phpstan_turbo: an array key must be int or string");
					return -1;
				}
				setCount(keyCounts.table(), key.raw(), countAt(keyCounts.table(), key.raw()) + 1);
				zv::Args args{(zend_long) entry.indexKey()};
				zv::Val optional = call(shape.raw(), PT_LC("isoptionalkey"), 1, args);
				if (UNEXPECTED(optional.isUndef())) return -1;
				if (zend_is_true(optional.raw())) continue;
				setCount(requiredCounts.table(), key.raw(), countAt(requiredCounts.table(), key.raw()) + 1);
			}
		}
		if (shapeCount < 2 || largestShapeSize >= (zend_long) keyCounts.size()) return 0;

		for (zv::ArrayEntry entry : zv::TableRef(requiredCounts.table())) {
			if (Z_LVAL_P(entry.value().raw()) == shapeCount) return 0;
		}
		return 1;
	}

	/* the fold of the two shapes, a null Val when it is no shape; UNDEF =
	 * pending exception */
	static zv::Val fold(zval *mergedArg, zval *shape)
	{
		zv::Val merged = copyOf(mergedArg);
		zv::Val mergedUnsealed = call(merged.raw(), PT_LC("getunsealedtypes"));
		if (UNEXPECTED(mergedUnsealed.isUndef())) return zv::Val();
		bool legacy = mergedUnsealed.isNull();
		if (!legacy) {
			zv::Val shapeUnsealed = call(shape, PT_LC("getunsealedtypes"));
			if (UNEXPECTED(shapeUnsealed.isUndef())) return zv::Val();
			legacy = shapeUnsealed.isNull();
		}
		if (legacy) {
			/* the legacy merge keeps only the keys of $merged - add the
			 * keys only $shape has to it first, as optional keys */
			zv::ScratchTable mergedKeys(8);
			zv::Val mergedKeyTypes = getKeyTypes(merged.raw());
			if (UNEXPECTED(mergedKeyTypes.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(mergedKeyTypes.raw())) {
				zv::Val key = op(entry.value().deref().raw(), PT_OP_GET_VALUE);
				if (UNEXPECTED(key.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(key.raw()) != IS_LONG && Z_TYPE_P(key.raw()) != IS_STRING)) {
					zend_type_error("phpstan_turbo: an array key must be int or string");
					return zv::Val();
				}
				setCount(mergedKeys.table(), key.raw(), 1);
			}
			zv::Val builder;
			zv::Val shapeKeyTypes = getKeyTypes(shape);
			if (UNEXPECTED(shapeKeyTypes.isUndef())) return zv::Val();
			for (zv::ArrayEntry entry : zv::ArrRef(shapeKeyTypes.raw())) {
				zval *keyType = entry.value().deref().raw();
				zv::Val key = op(keyType, PT_OP_GET_VALUE);
				if (UNEXPECTED(key.isUndef())) return zv::Val();
				if (UNEXPECTED(Z_TYPE_P(key.raw()) != IS_LONG && Z_TYPE_P(key.raw()) != IS_STRING)) {
					zend_type_error("phpstan_turbo: an array key must be int or string");
					return zv::Val();
				}
				if (countAt(mergedKeys.table(), key.raw()) != 0) continue;
				if (builder.isUndef()) {
					builder = pt_constant_array_type_builder_create_from_constant_array(merged.raw());
					if (UNEXPECTED(builder.isUndef())) return zv::Val();
				}
				zv::Val shapeValueTypes = getValueTypes(shape);
				if (UNEXPECTED(shapeValueTypes.isUndef())) return zv::Val();
				zval *valueType = zend_hash_index_find(Z_ARRVAL_P(shapeValueTypes.raw()), entry.indexKey());
				if (UNEXPECTED(valueType == NULL)) {
					zend_throw_error(NULL, "phpstan_turbo: a shape has no value type at a key");
					return zv::Val();
				}
				if (UNEXPECTED(!pt_constant_array_type_builder_set_offset_value_type(builder.raw(), keyType, valueType, true))) return zv::Val();
			}
			if (!builder.isUndef()) {
				zv::Val built = pt_constant_array_type_builder_get_array(builder.raw());
				if (UNEXPECTED(built.isUndef())) return zv::Val();
				zv::Val extended = asShape(built.raw());
				if (UNEXPECTED(extended.isUndef())) return zv::Val();
				if (extended.isNull()) return zv::Val::null();
				/* the keys only $shape has go where $shape lists them */
				zv::Args args{merged.raw(), shape};
				merged = call(extended.raw(), PT_LC("inmergedkeyorderof"), 2, args);
				if (UNEXPECTED(merged.isUndef())) return zv::Val();
			}
		}

		return call(merged.raw(), PT_LC("mergewith"), 1, shape);
	}
};

Applied sharedKeyShapeWideningApply(TypeList &types, TypeList &out)
{
	return SharedKeyShapeWidening::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_shared_key_shape_widening)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\SharedKeyShapeWidening");
	ptdecl::SharedKeyShapeWidening::declareClass(cls);
	ptdecl::SharedKeyShapeWidening::declareProperties(cls);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::sharedKeyShapeWideningApply, return_value);
	});

	cls.shadow(&pt_ce_shared_key_shape_widening);
}

/* }}} */
