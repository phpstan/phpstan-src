/*
 * PHPStanTurbo\ArrayKeyTemplateHelper — native implementation of
 * PHPStan\Type\Generic\ArrayKeyTemplateHelper.
 *
 * When the extension is active, PHPStan\Type\Generic\ArrayKeyTemplateHelper
 * is this class, declared under that name at activation (final, like the
 * twin). Every method is static and called from the array types: the
 * substitutions are TypeTraverser::map() over native bodies behind
 * PHPStanTurbo\NativeCallback holders (the closure's `use` variables in the
 * holder's state slots), the rest straight-line Type calls.
 */

#include "support.h"
#include "generated/ArrayKeyTemplateHelper.h"

namespace sigs = ptdecl::ArrayKeyTemplateHelper::sig;
#include "zv.h"
#include "TypeTraits.h"

zend_class_entry *pt_ce_array_key_template_helper = NULL;

/* the twin's private const FINITE_KEYS_LIMIT */
#define PT_AKTH_FINITE_KEYS_LIMIT 16

/* the packed `use` array of substituteWhereRead()'s closure, by index */
#define PT_AKTH_USE_TEMPLATE 0
#define PT_AKTH_USE_STANDIN 1
#define PT_AKTH_USE_REFERENCES 2

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Generic\ArrayKeyTemplateHelper (static methods only). */
class ArrayKeyTemplateHelper
{
public:
	/* findTemplate(): the template, or null; UNDEF = pending exception */
	static zv::Val findTemplate(zval *keyType)
	{
		zv::Val has = pt_type_op(Z_OBJ_P(keyType), PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE, 0, NULL);
		if (UNEXPECTED(has.isUndef())) return zv::Val();
		if (!zend_is_true(has.raw())) return zv::Val::null();

		zval *invariant = pt_template_type_variance_singleton(PT_TEMPLATE_TYPE_VARIANCE_INVARIANT);
		if (UNEXPECTED(invariant == NULL)) return zv::Val();
		zv::Val references = pt_type_op(Z_OBJ_P(keyType), PT_OP_GET_REFERENCED_TEMPLATE_TYPES, 1, invariant);
		if (UNEXPECTED(references.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(references.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getReferencedTemplateTypes() must return array");
			return zv::Val();
		}
		for (zv::ArrayEntry entry : zv::ArrRef(references.raw())) {
			zv::Ref reference = entry.value().deref();
			if (UNEXPECTED(!reference.isObject())) {
				zend_type_error("phpstan_turbo: a template type reference must be an object");
				return zv::Val();
			}
			zv::Val type, positionVariance;
			if (UNEXPECTED(!pt_template_type_reference_parts(reference.raw(), type, positionVariance))) return zv::Val();
			zv::Val scope = callObject(type.raw(), PT_LC("getscope"));
			if (UNEXPECTED(scope.isUndef())) return zv::Val();
			bool isArrayKey;
			if (UNEXPECTED(!pt_template_type_scope_is_array_key(scope.raw(), isArrayKey))) return zv::Val();
			if (isArrayKey) return type;
		}

		return zv::Val::null();
	}

	/* resolveKeyType(); UNDEF = pending exception */
	static zv::Val resolveKeyType(zval *keyType, zval *templateType)
	{
		zv::Val bound = callObject(templateType, PT_LC("getbound"));
		if (UNEXPECTED(bound.isUndef())) return zv::Val();
		return substitute(keyType, templateType, bound.raw());
	}

	/* getValueType(); offsetType NULL for null; UNDEF = pending exception */
	static zv::Val getValueType(zval *keyType, zval *itemType, zval *templateType, zval *offsetType)
	{
		if (offsetType == NULL) {
			zv::Val bound = callObject(templateType, PT_LC("getbound"));
			if (UNEXPECTED(bound.isUndef())) return zv::Val();
			return substituteWhereRead(itemType, templateType, bound.raw());
		}

		zv::Arr values = zv::Arr::create(1);
		bool ok = splitByKnownTemplate(keyType, templateType, offsetType, [&](zval *standin, bool exact) {
			zv::Val value = exact ? substitute(itemType, templateType, standin) : substituteWhereRead(itemType, templateType, standin);
			if (UNEXPECTED(value.isUndef())) return false;
			values.push(std::move(value));
			return true;
		});
		if (UNEXPECTED(!ok)) return zv::Val();

		return pt_type_combinator_call_spread(PT_LC("union"), values.table());
	}

	/* acceptsValue(); UNDEF = pending exception */
	static zv::Val acceptsValue(zval *keyType, zval *itemType, zval *templateType, zval *offsetType, zval *valueType, bool strictTypes)
	{
		return valueCheck(keyType, itemType, templateType, offsetType, [&](zval *expected) {
			zv::Args args{valueType, strictTypes};
			return pt_type_op(Z_OBJ_P(expected), PT_OP_ACCEPTS, 2, args);
		}, pt_type_accepts_result(PT_TRI_YES));
	}

	/* isSuperTypeOfValue(); UNDEF = pending exception */
	static zv::Val isSuperTypeOfValue(zval *keyType, zval *itemType, zval *templateType, zval *offsetType, zval *valueType)
	{
		return valueCheck(keyType, itemType, templateType, offsetType, [&](zval *expected) {
			return pt_type_op(Z_OBJ_P(expected), PT_OP_IS_SUPER_TYPE_OF, 1, valueType);
		}, pt_type_is_super_type_of_result(PT_TRI_YES));
	}

	/* acceptsEntries(); UNDEF = pending exception */
	static zv::Val acceptsEntries(zval *array, zval *templateType, zval *type, bool strictTypes)
	{
		bool isCompound;
		if (UNEXPECTED(!pt_type_instanceof(type, PT_CLASS_COMPOUND_TYPE, isCompound))) return zv::Val();
		if (isCompound) {
			/* what was written at a key of the array is what it is for that key,
			 * and the first thing a rejection names */
			zval yes;
			if (UNEXPECTED(!pt_accepts_result_singleton(&yes, PT_TRI_YES))) return zv::Val();
			zv::Val result = zv::Val::adopt(yes);
			{
				zv::Val accessoryTypes = pt_type_call_static_ce(pt_ce_type_utils, PT_LC("getaccessorytypes"), 1, type);
				if (UNEXPECTED(accessoryTypes.isUndef())) return zv::Val();
				if (UNEXPECTED(!zv::Ref(accessoryTypes.raw()).isArray())) {
					zend_type_error("phpstan_turbo: getAccessoryTypes() must return array");
					return zv::Val();
				}
				for (zv::ArrayEntry entry : zv::ArrRef(accessoryTypes.raw())) {
					zv::Ref accessoryType = entry.value().deref();
					if (!accessoryType.instanceOf(pt_ce_has_offset_value_type)) continue;
					zv::Val offsetType = callObject(accessoryType.raw(), PT_LC("getoffsettype"));
					if (UNEXPECTED(offsetType.isUndef())) return zv::Val();
					zv::Val valueType = callObject(accessoryType.raw(), PT_LC("getvaluetype"));
					if (UNEXPECTED(valueType.isUndef())) return zv::Val();
					zv::Val entryResult = acceptsEntry(array, templateType, offsetType.raw(), valueType.raw(), strictTypes);
					if (UNEXPECTED(entryResult.isUndef())) return zv::Val();
					result = pt_type_op(Z_OBJ_P(result.raw()), PT_OP_AND, 1, entryResult.raw());
					if (UNEXPECTED(result.isUndef())) return zv::Val();
				}
			}

			zv::Args args{array, strictTypes};
			zv::Val acceptedBy = pt_type_call(Z_OBJ_P(type), PT_LC("isacceptedby"), 2, args);
			if (UNEXPECTED(acceptedBy.isUndef())) return zv::Val();
			return pt_type_op(Z_OBJ_P(result.raw()), PT_OP_AND, 1, acceptedBy.raw());
		}

		if (zv::Ref(type).instanceOf(pt_ce_constant_array_type)) {
			zv::Val result = pt_type_accepts_result(PT_TRI_YES);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			bool ok = forEachEntry(type, [&](zval *keyType, zval *valueType) {
				zv::Val entryResult = acceptsEntry(array, templateType, keyType, valueType, strictTypes);
				if (UNEXPECTED(entryResult.isUndef())) return false;
				result = pt_type_op(Z_OBJ_P(result.raw()), PT_OP_AND, 1, entryResult.raw());
				return !result.isUndef();
			});
			if (UNEXPECTED(!ok)) return zv::Val();
			return result;
		}

		if (zv::Ref(type).instanceOf(pt_ce_array_type)) {
			zv::Val declared = getDeclaredTypes(type);
			if (UNEXPECTED(declared.isUndef())) return zv::Val();
			return acceptsEntry(array, templateType, pairAt(declared.raw(), 0), pairAt(declared.raw(), 1), strictTypes);
		}

		return pt_type_accepts_result(PT_TRI_NO);
	}

	/* isSuperTypeOfEntries(); UNDEF = pending exception */
	static zv::Val isSuperTypeOfEntries(zval *array, zval *templateType, zval *type)
	{
		if (zv::Ref(type).instanceOf(pt_ce_constant_array_type)) {
			zv::Val result = pt_type_is_super_type_of_result(PT_TRI_YES);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			bool ok = forEachEntry(type, [&](zval *keyType, zval *valueType) {
				zv::Val entryResult = isSuperTypeOfEntry(array, templateType, keyType, valueType);
				if (UNEXPECTED(entryResult.isUndef())) return false;
				result = pt_type_op(Z_OBJ_P(result.raw()), PT_OP_AND, 1, entryResult.raw());
				return !result.isUndef();
			});
			if (UNEXPECTED(!ok)) return zv::Val();

			zend_long value = pt_type_result_trinary(result.raw());
			if (UNEXPECTED(value < 0)) return zv::Val();
			if (value == PT_TRI_NO) {
				zend_long nonEmpty = pt_type_op_trinary(Z_OBJ_P(type), PT_OP_IS_ITERABLE_AT_LEAST_ONCE, 0, NULL);
				if (UNEXPECTED(nonEmpty < 0)) return zv::Val();
				/* [] is of every array type */
				if (nonEmpty != PT_TRI_YES) return pt_type_is_super_type_of_result(PT_TRI_MAYBE);
			}

			return result;
		}

		if (zv::Ref(type).instanceOf(pt_ce_array_type)) {
			zv::Val declared = getDeclaredTypes(type);
			if (UNEXPECTED(declared.isUndef())) return zv::Val();
			return isSuperTypeOfEntry(array, templateType, pairAt(declared.raw(), 0), pairAt(declared.raw(), 1));
		}

		bool isCompound;
		if (UNEXPECTED(!pt_type_instanceof(type, PT_CLASS_COMPOUND_TYPE, isCompound))) return zv::Val();
		if (isCompound) return pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUB_TYPE_OF, 1, array);

		return pt_type_is_super_type_of_result(PT_TRI_NO);
	}

	/* writeEntry(): the written array, or null; UNDEF = pending exception */
	static zv::Val writeEntry(zval *array, zval *templateType, zval *offsetTypeArg, zval *valueType)
	{
		zv::Val declared = getDeclaredTypes(array);
		if (UNEXPECTED(declared.isUndef())) return zv::Val();
		zv::Val offsetType = pt_type_op(Z_OBJ_P(offsetTypeArg), PT_OP_TO_ARRAY_KEY, 0, NULL);
		if (UNEXPECTED(offsetType.isUndef())) return zv::Val();

		zv::Val keyType = callObject(array, PT_LC("getkeytype"));
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		zv::Val isKey = pt_type_op(Z_OBJ_P(keyType.raw()), PT_OP_IS_SUPER_TYPE_OF, 1, offsetType.raw());
		if (UNEXPECTED(isKey.isUndef())) return zv::Val();
		zend_long isKeyValue = pt_type_result_trinary(isKey.raw());
		if (UNEXPECTED(isKeyValue < 0)) return zv::Val();
		if (isKeyValue != PT_TRI_YES) return zv::Val::null();
		zv::Val isValue = isSuperTypeOfValue(pairAt(declared.raw(), 0), pairAt(declared.raw(), 1), templateType, offsetType.raw(), valueType);
		if (UNEXPECTED(isValue.isUndef())) return zv::Val();
		zend_long isValueValue = pt_type_result_trinary(isValue.raw());
		if (UNEXPECTED(isValueValue < 0)) return zv::Val();
		if (isValueValue != PT_TRI_YES) return zv::Val::null();

		zval nonEmpty;
		if (UNEXPECTED(!pt_non_empty_array_type_new(&nonEmpty))) return zv::Val();
		zv::Val nonEmptyOwned = zv::Val::adopt(nonEmpty);

		zv::Ref offset(offsetType.raw());
		if (offset.instanceOf(pt_ce_constant_string_type) || offset.instanceOf(pt_ce_constant_integer_type)) {
			zval hasOffset;
			if (UNEXPECTED(!pt_has_offset_value_type_new(&hasOffset, offsetType.raw(), valueType))) return zv::Val();
			zv::Val hasOffsetOwned = zv::Val::adopt(hasOffset);
			zv::Args args{array, hasOffsetOwned.raw(), nonEmptyOwned.raw()};
			return pt_type_combinator_call(PT_LC("intersect"), 3, args);
		}

		zv::Args args{array, nonEmptyOwned.raw()};
		return pt_type_combinator_call(PT_LC("intersect"), 2, args);
	}

	/* getEntryTypes(): [$offsetType, $valueType]; UNDEF = pending exception */
	static zv::Val getEntryTypes(zval *offsetType, zval *valueType)
	{
		zv::Val templateType = findTemplate(offsetType);
		if (UNEXPECTED(templateType.isUndef())) return zv::Val();
		if (templateType.isNull()) return pair(zv::Val::copyOf(zv::Ref(offsetType)), zv::Val::copyOf(zv::Ref(valueType)));

		zv::Val argument = callObject(templateType.raw(), PT_LC("toargument"));
		if (UNEXPECTED(argument.isUndef())) return zv::Val();
		zv::Val offset = substitute(offsetType, templateType.raw(), argument.raw());
		if (UNEXPECTED(offset.isUndef())) return zv::Val();
		zv::Val value = substitute(valueType, templateType.raw(), argument.raw());
		if (UNEXPECTED(value.isUndef())) return zv::Val();
		return pair(std::move(offset), std::move(value));
	}

	/* getBoundEntryTypes(); UNDEF = pending exception */
	static zv::Val getBoundEntryTypes(zval *entryTypes)
	{
		zval *keyType = pairAt(entryTypes, 0);
		zval *valueType = pairAt(entryTypes, 1);
		if (UNEXPECTED(keyType == NULL || valueType == NULL)) return zv::Val();
		zv::Val templateType = findTemplate(keyType);
		if (UNEXPECTED(templateType.isUndef())) return zv::Val();
		if (templateType.isNull()) return zv::Val::copyOf(zv::Ref(entryTypes));

		zv::Val key = resolveKeyType(keyType, templateType.raw());
		if (UNEXPECTED(key.isUndef())) return zv::Val();
		zv::Val value = getValueType(keyType, valueType, templateType.raw(), NULL);
		if (UNEXPECTED(value.isUndef())) return zv::Val();
		return pair(std::move(key), std::move(value));
	}

	/* unionEntryTypes() / intersectEntryTypes(); UNDEF = pending exception */
	static zv::Val unionEntryTypes(zval *a, zval *b) { return combineEntryTypes(a, b, false); }
	static zv::Val intersectEntryTypes(zval *a, zval *b) { return combineEntryTypes(a, b, true); }

private:
	/* $object->method() of a method taking no arguments, checked to return
	 * an object; UNDEF = pending exception */
	static zv::Val callObject(zval *object, const char *lcname, size_t len)
	{
		return pt_type_call_type(Z_OBJ_P(object), lcname, len, 0, NULL);
	}

	/* [$a, $b] */
	static zv::Val pair(zv::Val a, zv::Val b)
	{
		zv::Arr result = zv::Arr::create(2);
		result.push(std::move(a));
		result.push(std::move(b));
		return zv::Val(std::move(result));
	}

	/* $pair[$index], checked to be a Type; NULL with a TypeError pending */
	static zval *pairAt(zval *pair, zend_ulong index)
	{
		zval *value = Z_TYPE_P(pair) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(pair), index) : NULL;
		if (value != NULL) ZVAL_DEREF(value);
		if (UNEXPECTED(value == NULL || Z_TYPE_P(value) != IS_OBJECT)) {
			zend_type_error("phpstan_turbo: an entry type pair must hold two Types");
			return NULL;
		}
		return value;
	}

	/* $array->getDeclaredTypes(), checked to be a pair; UNDEF = pending exception */
	static zv::Val getDeclaredTypes(zval *array)
	{
		zv::Val declared = pt_type_call(Z_OBJ_P(array), PT_LC("getdeclaredtypes"), 0, NULL);
		if (UNEXPECTED(declared.isUndef())) return zv::Val();
		if (UNEXPECTED(pairAt(declared.raw(), 0) == NULL || pairAt(declared.raw(), 1) == NULL)) return zv::Val();
		return declared;
	}

	/* $type instanceof TemplateType && !$type->isArgument() && same name && same scope
	 * as $template; false = pending exception */
	[[nodiscard]] static bool isTemplate(zval *type, zval *templateType, bool &out)
	{
		out = false;
		bool isTemplateType;
		if (UNEXPECTED(!pt_type_instanceof(type, PT_CLASS_TEMPLATE_TYPE, isTemplateType))) return false;
		if (!isTemplateType) return true;
		zv::Val isArgument = pt_type_call(Z_OBJ_P(type), PT_LC("isargument"), 0, NULL);
		if (UNEXPECTED(isArgument.isUndef())) return false;
		if (zend_is_true(isArgument.raw())) return true;
		zv::Val name = pt_type_call(Z_OBJ_P(type), PT_LC("getname"), 0, NULL);
		if (UNEXPECTED(name.isUndef())) return false;
		zv::Val templateName = pt_type_call(Z_OBJ_P(templateType), PT_LC("getname"), 0, NULL);
		if (UNEXPECTED(templateName.isUndef())) return false;
		if (UNEXPECTED(!zv::Ref(name.raw()).isString() || !zv::Ref(templateName.raw()).isString())) {
			zend_type_error("phpstan_turbo: getName() must return string");
			return false;
		}
		if (!zend_string_equals(Z_STR_P(name.raw()), Z_STR_P(templateName.raw()))) return true;
		zv::Val scope = callObject(type, PT_LC("getscope"));
		if (UNEXPECTED(scope.isUndef())) return false;
		zv::Val templateScope = callObject(templateType, PT_LC("getscope"));
		if (UNEXPECTED(templateScope.isUndef())) return false;
		return pt_template_type_scope_equals(scope.raw(), templateScope.raw(), out);
	}

	/* the (Type $type, callable $traverse) pair a traversal callback receives;
	 * false with an Error pending on anything else */
	[[nodiscard]] static bool callbackArgs(uint32_t argc, zval *argv, zval *&type, zval *&traverse)
	{
		if (UNEXPECTED(argc != 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: the ArrayKeyTemplateHelper traversal callback expects (Type, callable)");
			return false;
		}
		type = &argv[0];
		traverse = &argv[1];
		return true;
	}

	/* TypeTraverser::map($type, $callback) */
	static zv::Val mapWith(zval *type, zv::Val callback)
	{
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		zval mapped;
		if (UNEXPECTED(!pt_type_traverser_map(&mapped, type, callback.raw()))) return zv::Val();
		return zv::Val::adopt(mapped);
	}

	/* resolveChanged(): $traverse($type) into return_value, resolved when it is a
	 * late-resolvable type the traversal replaced something in */
	static void traverseResolvingChanged(zval *traverse, zval *type, zval *return_value)
	{
		if (UNEXPECTED(!pt_type_traverser_traverse(return_value, traverse, type))) return;
		if (Z_TYPE_P(return_value) != IS_OBJECT || Z_OBJ_P(return_value) == Z_OBJ_P(type)) return;
		bool lateResolvable;
		if (UNEXPECTED(!pt_type_instanceof(return_value, PT_CLASS_LATE_RESOLVABLE_TYPE, lateResolvable))) {
			zval_ptr_dtor(return_value);
			ZVAL_UNDEF(return_value);
			return;
		}
		if (!lateResolvable) return;
		zv::Val traversed = zv::Val::adopt(*return_value);
		ZVAL_UNDEF(return_value);
		zv::Val resolved = pt_type_utils_resolve_late_resolvable_types(traversed.raw());
		if (UNEXPECTED(resolved.isUndef())) return;
		ZVAL_COPY(return_value, resolved.raw());
	}

	/* substitute(): use ($template, $standin) in the holder's two slots */
	static zv::Val substitute(zval *type, zval *templateType, zval *standin)
	{
		return mapWith(type, pt_type_native_callback(substituteCallback, templateType, standin));
	}

	static void substituteCallback(zval *templateType, zval *standin, uint32_t argc, zval *argv, zval *return_value)
	{
		zval *type, *traverse;
		if (UNEXPECTED(!callbackArgs(argc, argv, type, traverse))) return;
		bool matches;
		if (UNEXPECTED(!isTemplate(type, templateType, matches))) return;
		if (matches) {
			RETURN_COPY(standin);
		}
		traverseResolvingChanged(traverse, type, return_value);
	}

	/* substituteWhereRead(): use ($template, $standin, $references), packed
	 * into the holder's first slot */
	static zv::Val substituteWhereRead(zval *type, zval *templateType, zval *standin)
	{
		zval *covariant = pt_template_type_variance_singleton(PT_TEMPLATE_TYPE_VARIANCE_COVARIANT);
		if (UNEXPECTED(covariant == NULL)) return zv::Val();
		zv::Val references = pt_type_op(Z_OBJ_P(type), PT_OP_GET_REFERENCED_TEMPLATE_TYPES, 1, covariant);
		if (UNEXPECTED(references.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(references.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getReferencedTemplateTypes() must return array");
			return zv::Val();
		}

		zv::Arr uses = zv::Arr::create(3);
		uses.push(zv::Ref(templateType));
		uses.push(zv::Ref(standin));
		uses.push(std::move(references));
		return mapWith(type, pt_type_native_callback(substituteWhereReadCallback, uses.raw(), NULL));
	}

	static void substituteWhereReadCallback(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) state1;
		zval *type, *traverse;
		if (UNEXPECTED(!callbackArgs(argc, argv, type, traverse))) return;
		HashTable *uses = Z_ARRVAL_P(state0);
		zval *templateType = zend_hash_index_find(uses, PT_AKTH_USE_TEMPLATE);
		zval *standin = zend_hash_index_find(uses, PT_AKTH_USE_STANDIN);
		zval *references = zend_hash_index_find(uses, PT_AKTH_USE_REFERENCES);
		ZEND_ASSERT(templateType != NULL && standin != NULL && references != NULL);

		bool matches;
		if (UNEXPECTED(!isTemplate(type, templateType, matches))) return;
		if (!matches) {
			traverseResolvingChanged(traverse, type, return_value);
			return;
		}

		for (zv::ArrayEntry entry : zv::ArrRef(references)) {
			zv::Ref reference = entry.value().deref();
			if (UNEXPECTED(!reference.isObject())) {
				zend_type_error("phpstan_turbo: a template type reference must be an object");
				return;
			}
			zv::Val referenceType, positionVariance;
			if (UNEXPECTED(!pt_template_type_reference_parts(reference.raw(), referenceType, positionVariance))) return;
			/* identity tells apart the occurrences of the template, as in resolveTemplateTypes() */
			if (Z_TYPE_P(referenceType.raw()) != IS_OBJECT || Z_OBJ_P(referenceType.raw()) != Z_OBJ_P(type)) continue;
			zend_long variance;
			if (UNEXPECTED(!pt_template_type_variance_value_of(positionVariance.raw(), variance))) return;
			if (variance == PT_TEMPLATE_TYPE_VARIANCE_CONTRAVARIANT) {
				(void) pt_non_accepting_never_type_new(return_value);
				return;
			}
		}

		RETURN_COPY(standin);
	}

	/* the shared loop of acceptsValue() / isSuperTypeOfValue(): $result =
	 * $result->and($check(<item type for the standin>)) over the split */
	template <typename Check>
	static zv::Val valueCheck(zval *keyType, zval *itemType, zval *templateType, zval *offsetType, Check check, zv::Val result)
	{
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		bool ok = splitByKnownTemplate(keyType, templateType, offsetType, [&](zval *standin, bool exact) {
			zv::Val argument;
			if (!exact) {
				argument = callObject(templateType, PT_LC("toargument"));
				if (UNEXPECTED(argument.isUndef())) return false;
			}
			zv::Val expected = substitute(itemType, templateType, exact ? standin : argument.raw());
			if (UNEXPECTED(expected.isUndef())) return false;
			zv::Val checked = check(expected.raw());
			if (UNEXPECTED(checked.isUndef())) return false;
			result = pt_type_op(Z_OBJ_P(result.raw()), PT_OP_AND, 1, checked.raw());
			return !result.isUndef();
		});
		if (UNEXPECTED(!ok)) return zv::Val();
		return result;
	}

	/* the foreach over a constant array's key and value types, then its
	 * declared unsealed pair when it is unsealed; false = pending exception */
	template <typename Fn>
	[[nodiscard]] static bool forEachEntry(zval *type, Fn fn)
	{
		zv::Val keyTypes = pt_type_op(Z_OBJ_P(type), PT_OP_GET_KEY_TYPES, 0, NULL);
		if (UNEXPECTED(keyTypes.isUndef())) return false;
		zv::Val valueTypes = pt_type_op(Z_OBJ_P(type), PT_OP_GET_VALUE_TYPES, 0, NULL);
		if (UNEXPECTED(valueTypes.isUndef())) return false;
		if (UNEXPECTED(!zv::Ref(keyTypes.raw()).isArray() || !zv::Ref(valueTypes.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getKeyTypes() / getValueTypes() must return array");
			return false;
		}
		for (zv::ArrayEntry entry : zv::ArrRef(keyTypes.raw())) {
			zv::Ref keyType = entry.value().deref();
			zval *valueType = entry.hasStringKey() ? NULL : zend_hash_index_find(Z_ARRVAL_P(valueTypes.raw()), entry.indexKey());
			if (UNEXPECTED(valueType == NULL)) {
				zend_type_error("phpstan_turbo: a constant array must have a value type for each key type");
				return false;
			}
			ZVAL_DEREF(valueType);
			if (UNEXPECTED(!keyType.isObject() || Z_TYPE_P(valueType) != IS_OBJECT)) {
				zend_type_error("phpstan_turbo: a constant array's key and value types must be Types");
				return false;
			}
			if (UNEXPECTED(!fn(keyType.raw(), valueType))) return false;
		}

		zend_long isUnsealed = pt_type_op_trinary(Z_OBJ_P(type), PT_OP_IS_UNSEALED, 0, NULL);
		if (UNEXPECTED(isUnsealed < 0)) return false;
		if (isUnsealed != PT_TRI_YES) return true;
		zv::Val unsealed = pt_type_call(Z_OBJ_P(type), PT_LC("getunsealeddeclaredtypes"), 0, NULL);
		if (UNEXPECTED(unsealed.isUndef())) return false;
		if (unsealed.isNull()) return true;
		zval *keyType = pairAt(unsealed.raw(), 0);
		zval *valueType = pairAt(unsealed.raw(), 1);
		if (UNEXPECTED(keyType == NULL || valueType == NULL)) return false;
		return fn(keyType, valueType);
	}

	/* acceptsEntry(); UNDEF = pending exception */
	static zv::Val acceptsEntry(zval *array, zval *templateType, zval *keyTypeArg, zval *valueTypeArg, bool strictTypes)
	{
		zv::Val declared = getDeclaredTypes(array);
		if (UNEXPECTED(declared.isUndef())) return zv::Val();
		zv::Val entry = getEntryTypes(keyTypeArg, valueTypeArg);
		if (UNEXPECTED(entry.isUndef())) return zv::Val();
		zval *keyType = pairAt(entry.raw(), 0);
		zval *valueType = pairAt(entry.raw(), 1);

		/* a key is one of the array when it is one of its bound, whatever it tells K is */
		zv::Val arrayKeyType = callObject(array, PT_LC("getkeytype"));
		if (UNEXPECTED(arrayKeyType.isUndef())) return zv::Val();
		zv::Args args{keyType, strictTypes};
		zv::Val keyResult = pt_type_op(Z_OBJ_P(arrayKeyType.raw()), PT_OP_ACCEPTS, 2, args);
		if (UNEXPECTED(keyResult.isUndef())) return zv::Val();
		zend_long keyValue = pt_type_result_trinary(keyResult.raw());
		if (UNEXPECTED(keyValue < 0)) return zv::Val();
		if (keyValue == PT_TRI_NO) {
			zv::Val arrayKeyDescription = pt_type_call(Z_OBJ_P(arrayKeyType.raw()), PT_LC("describe"), 1, pt_type_verbosity_level(PT_VERBOSITY_LEVEL_PRECISE).raw());
			if (UNEXPECTED(arrayKeyDescription.isUndef())) return zv::Val();
			zv::Val offsetDescription = pt_type_call(Z_OBJ_P(keyType), PT_LC("describe"), 1, pt_type_verbosity_level(PT_VERBOSITY_LEVEL_PRECISE).raw());
			if (UNEXPECTED(offsetDescription.isUndef())) return zv::Val();
			if (UNEXPECTED(Z_TYPE_P(arrayKeyDescription.raw()) != IS_STRING || Z_TYPE_P(offsetDescription.raw()) != IS_STRING)) {
				zend_type_error("phpstan_turbo: describe() must return string");
				return zv::Val();
			}
			zv::Arr reasons = zv::Arr::create(1);
			reasons.push(zv::Val::adoptString(zend_strpprintf(0, "Array key type %s does not accept offset %s.", Z_STRVAL_P(arrayKeyDescription.raw()), Z_STRVAL_P(offsetDescription.raw()))));
			zval trinaryRv;
			zval *trinary = zend_read_property(Z_OBJCE_P(keyResult.raw()), Z_OBJ_P(keyResult.raw()), PT_LC("result"), 0, &trinaryRv);
			if (UNEXPECTED(EG(exception) != NULL || trinary == NULL)) return zv::Val();
			zval reasonsZv;
			ZVAL_COPY(&reasonsZv, reasons.raw());
			zval out;
			if (UNEXPECTED(!pt_accepts_result_create(&out, trinary, &reasonsZv))) return zv::Val();
			return zv::Val::adopt(out);
		}
		zv::Val valueResult = acceptsValue(pairAt(declared.raw(), 0), pairAt(declared.raw(), 1), templateType, keyType, valueType, strictTypes);
		if (UNEXPECTED(valueResult.isUndef())) return zv::Val();
		zv::Val result = pt_type_op(Z_OBJ_P(keyResult.raw()), PT_OP_AND, 1, valueResult.raw());
		if (UNEXPECTED(result.isUndef())) return zv::Val();
		zend_long value = pt_type_result_trinary(result.raw());
		if (UNEXPECTED(value < 0)) return zv::Val();
		if (value == PT_TRI_YES) return result;

		/* the whole array the entry is in does not tell which entry it is */
		zv::Val expectedType = getValueType(pairAt(declared.raw(), 0), pairAt(declared.raw(), 1), templateType, keyType);
		if (UNEXPECTED(expectedType.isUndef())) return zv::Val();
		zv::Val verbosity = pt_type_verbosity_recommended(expectedType.raw(), valueType);
		if (UNEXPECTED(verbosity.isUndef())) return zv::Val();
		zv::Val keyDescription = pt_type_call(Z_OBJ_P(keyType), PT_LC("describe"), 1, pt_type_verbosity_level(PT_VERBOSITY_LEVEL_PRECISE).raw());
		if (UNEXPECTED(keyDescription.isUndef())) return zv::Val();
		zv::Val expectedDescription = pt_type_call(Z_OBJ_P(expectedType.raw()), PT_LC("describe"), 1, verbosity.raw());
		if (UNEXPECTED(expectedDescription.isUndef())) return zv::Val();
		zv::Val valueDescription = pt_type_call(Z_OBJ_P(valueType), PT_LC("describe"), 1, verbosity.raw());
		if (UNEXPECTED(valueDescription.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(keyDescription.raw()) != IS_STRING || Z_TYPE_P(expectedDescription.raw()) != IS_STRING || Z_TYPE_P(valueDescription.raw()) != IS_STRING)) {
			zend_type_error("phpstan_turbo: describe() must return string");
			return zv::Val();
		}

		zval rv;
		zval *reasons = zend_read_property(Z_OBJCE_P(result.raw()), Z_OBJ_P(result.raw()), PT_LC("reasons"), 0, &rv);
		if (UNEXPECTED(EG(exception) != NULL || reasons == NULL || Z_TYPE_P(reasons) != IS_ARRAY)) {
			if (EG(exception) == NULL) zend_type_error("phpstan_turbo: ->reasons must be an array");
			return zv::Val();
		}
		uint32_t count = zend_hash_num_elements(Z_ARRVAL_P(reasons));
		zv::Arr decorated = zv::Arr::create(count > 0 ? count : 1);
		const char *k = Z_STRVAL_P(keyDescription.raw()), *e = Z_STRVAL_P(expectedDescription.raw()), *v = Z_STRVAL_P(valueDescription.raw());
		if (count == 0) {
			decorated.push(zv::Val::adoptString(zend_strpprintf(0, "Offset %s (%s) does not accept type %s.", k, e, v)));
		} else {
			for (zv::ArrayEntry entry : zv::ArrRef(reasons)) {
				zv::Ref reason = entry.value().deref();
				if (UNEXPECTED(!reason.isString())) {
					zend_type_error("phpstan_turbo: a reason must be a string");
					return zv::Val();
				}
				decorated.push(zv::Val::adoptString(zend_strpprintf(0, "Offset %s (%s) does not accept type %s: %s", k, e, v, ZSTR_VAL(reason.asString()))));
			}
		}
		zval trinaryRv;
		zval *trinary = zend_read_property(Z_OBJCE_P(result.raw()), Z_OBJ_P(result.raw()), PT_LC("result"), 0, &trinaryRv);
		if (UNEXPECTED(EG(exception) != NULL || trinary == NULL)) return zv::Val();
		zval reasonsZv;
		ZVAL_COPY(&reasonsZv, decorated.raw());
		zval out;
		if (UNEXPECTED(!pt_accepts_result_create(&out, trinary, &reasonsZv))) return zv::Val();
		return zv::Val::adopt(out);
	}

	/* isSuperTypeOfEntry(); UNDEF = pending exception */
	static zv::Val isSuperTypeOfEntry(zval *array, zval *templateType, zval *keyTypeArg, zval *valueTypeArg)
	{
		zv::Val declared = getDeclaredTypes(array);
		if (UNEXPECTED(declared.isUndef())) return zv::Val();
		zv::Val entry = getEntryTypes(keyTypeArg, valueTypeArg);
		if (UNEXPECTED(entry.isUndef())) return zv::Val();
		zval *keyType = pairAt(entry.raw(), 0);
		zval *valueType = pairAt(entry.raw(), 1);

		zv::Val arrayKeyType = callObject(array, PT_LC("getkeytype"));
		if (UNEXPECTED(arrayKeyType.isUndef())) return zv::Val();
		zv::Val keyResult = pt_type_op(Z_OBJ_P(arrayKeyType.raw()), PT_OP_IS_SUPER_TYPE_OF, 1, keyType);
		if (UNEXPECTED(keyResult.isUndef())) return zv::Val();
		zv::Val valueResult = isSuperTypeOfValue(pairAt(declared.raw(), 0), pairAt(declared.raw(), 1), templateType, keyType, valueType);
		if (UNEXPECTED(valueResult.isUndef())) return zv::Val();
		return pt_type_op(Z_OBJ_P(keyResult.raw()), PT_OP_AND, 1, valueResult.raw());
	}

	/* the shared body of unionEntryTypes() / intersectEntryTypes(): which
	 * pair is kept as it is declared when one array has all the extras of
	 * the other one; UNDEF = pending exception */
	static zv::Val combineEntryTypes(zval *aArg, zval *bArg, bool intersect)
	{
		zv::Val a = zv::Val::copyOf(zv::Ref(aArg));
		zv::Val b = zv::Val::copyOf(zv::Ref(bArg));
		zval *aKey = pairAt(a.raw(), 0);
		zval *bKey = pairAt(b.raw(), 0);
		if (UNEXPECTED(aKey == NULL || bKey == NULL || pairAt(a.raw(), 1) == NULL || pairAt(b.raw(), 1) == NULL)) return zv::Val();

		zv::Val aTemplate = findTemplate(aKey);
		if (UNEXPECTED(aTemplate.isUndef())) return zv::Val();
		bool hasTemplate = !aTemplate.isNull();
		if (!hasTemplate) {
			zv::Val bTemplate = findTemplate(bKey);
			if (UNEXPECTED(bTemplate.isUndef())) return zv::Val();
			hasTemplate = !bTemplate.isNull();
		}
		if (hasTemplate) {
			zval aArray, bArray;
			if (UNEXPECTED(!pt_array_type_new(&aArray, aKey, pairAt(a.raw(), 1)))) return zv::Val();
			zv::Val aArrayOwned = zv::Val::adopt(aArray);
			if (UNEXPECTED(!pt_array_type_new(&bArray, bKey, pairAt(b.raw(), 1)))) return zv::Val();
			zv::Val bArrayOwned = zv::Val::adopt(bArray);

			/* union: $a when it has all of $b, then $b when it has all of $a;
			 * intersect: the other way round */
			zval *first = intersect ? bArrayOwned.raw() : aArrayOwned.raw();
			zval *second = intersect ? aArrayOwned.raw() : bArrayOwned.raw();
			zend_long firstHasAll;
			if (UNEXPECTED(!isSuperTypeOfYes(first, second, firstHasAll))) return zv::Val();
			if (firstHasAll) return a;
			zend_long secondHasAll;
			if (UNEXPECTED(!isSuperTypeOfYes(second, first, secondHasAll))) return zv::Val();
			if (secondHasAll) return b;

			/* union: the same key with its template named otherwise keeps the template */
			if (!intersect) {
				zv::Val renamed = withKeyTemplateOf(a.raw(), b.raw());
				if (UNEXPECTED(renamed.isUndef())) return zv::Val();
				if (!renamed.isNull()) {
					zv::Args values{pairAt(a.raw(), 1), pairAt(renamed.raw(), 1)};
					zv::Val valueType = pt_type_combinator_call(PT_LC("union"), 2, values);
					if (UNEXPECTED(valueType.isUndef())) return zv::Val();
					return pair(zv::Val::copyOf(zv::Ref(pairAt(a.raw(), 0))), std::move(valueType));
				}
			}

			a = getBoundEntryTypes(a.raw());
			if (UNEXPECTED(a.isUndef())) return zv::Val();
			b = getBoundEntryTypes(b.raw());
			if (UNEXPECTED(b.isUndef())) return zv::Val();
		}

		const char *lcname = intersect ? "intersect" : "union";
		size_t len = intersect ? sizeof("intersect") - 1 : sizeof("union") - 1;
		zv::Args keys{pairAt(a.raw(), 0), pairAt(b.raw(), 0)};
		zv::Val keyType = pt_type_combinator_call(lcname, len, 2, keys);
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		zv::Args values{pairAt(a.raw(), 1), pairAt(b.raw(), 1)};
		zv::Val valueType = pt_type_combinator_call(lcname, len, 2, values);
		if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		return pair(std::move(keyType), std::move(valueType));
	}

	/* withKeyTemplateOf(): $b with the template of its key replaced by the one
	 * of $a when the keys are then equal, NULL when not; UNDEF = pending exception */
	static zv::Val withKeyTemplateOf(zval *a, zval *b)
	{
		zval *aKey = pairAt(a, 0);
		zval *bKey = pairAt(b, 0);
		if (UNEXPECTED(aKey == NULL || bKey == NULL || pairAt(b, 1) == NULL)) return zv::Val();
		zv::Val aTemplate = findTemplate(aKey);
		if (UNEXPECTED(aTemplate.isUndef())) return zv::Val();
		zv::Val bTemplate = findTemplate(bKey);
		if (UNEXPECTED(bTemplate.isUndef())) return zv::Val();
		zval nullZv;
		ZVAL_NULL(&nullZv);
		if (aTemplate.isNull() || bTemplate.isNull()) return zv::Val::copyOf(zv::Ref(&nullZv));

		zv::Val aBound = callObject(aTemplate.raw(), PT_LC("getbound"));
		if (UNEXPECTED(aBound.isUndef())) return zv::Val();
		zv::Val bBound = callObject(bTemplate.raw(), PT_LC("getbound"));
		if (UNEXPECTED(bBound.isUndef())) return zv::Val();
		zv::Val boundsEqual = pt_type_op(Z_OBJ_P(aBound.raw()), PT_OP_EQUALS, 1, bBound.raw());
		if (UNEXPECTED(boundsEqual.isUndef())) return zv::Val();
		if (Z_TYPE_P(boundsEqual.raw()) != IS_TRUE) return zv::Val::copyOf(zv::Ref(&nullZv));

		zv::Val keyType = substitute(bKey, bTemplate.raw(), aTemplate.raw());
		if (UNEXPECTED(keyType.isUndef())) return zv::Val();
		zv::Val keysEqual = pt_type_op(Z_OBJ_P(keyType.raw()), PT_OP_EQUALS, 1, aKey);
		if (UNEXPECTED(keysEqual.isUndef())) return zv::Val();
		if (Z_TYPE_P(keysEqual.raw()) != IS_TRUE) return zv::Val::copyOf(zv::Ref(&nullZv));

		zv::Val valueType = substitute(pairAt(b, 1), bTemplate.raw(), aTemplate.raw());
		if (UNEXPECTED(valueType.isUndef())) return zv::Val();
		return pair(std::move(keyType), std::move(valueType));
	}

	/* $a->isSuperTypeOf($b)->yes(); false = pending exception */
	[[nodiscard]] static bool isSuperTypeOfYes(zval *a, zval *b, zend_long &out)
	{
		zv::Val result = pt_type_op(Z_OBJ_P(a), PT_OP_IS_SUPER_TYPE_OF, 1, b);
		if (UNEXPECTED(result.isUndef())) return false;
		zend_long value = pt_type_result_trinary(result.raw());
		if (UNEXPECTED(value < 0)) return false;
		out = value == PT_TRI_YES;
		return true;
	}

	/* splitByKnownTemplate(): fn($standin, $exact) per standin, in the
	 * twin's order; false = pending exception (or fn's false) */
	template <typename Fn>
	[[nodiscard]] static bool splitByKnownTemplate(zval *keyType, zval *templateType, zval *offsetTypeArg, Fn fn)
	{
		zv::Val offsetType = pt_type_op(Z_OBJ_P(offsetTypeArg), PT_OP_TO_ARRAY_KEY, 0, NULL);
		if (UNEXPECTED(offsetType.isUndef())) return false;
		zv::Val finiteTypes = finiteTypesOf(offsetType.raw());
		if (UNEXPECTED(finiteTypes.isUndef())) return false;
		uint32_t finiteCount = zv::ArrRef(finiteTypes.raw()).size();
		if (finiteCount > 0 && finiteCount <= PT_AKTH_FINITE_KEYS_LIMIT) {
			for (zv::ArrayEntry entry : zv::ArrRef(finiteTypes.raw())) {
				zv::Ref finiteType = entry.value().deref();
				if (UNEXPECTED(!finiteType.isObject())) {
					zend_type_error("phpstan_turbo: getFiniteTypes() must return a list of Types");
					return false;
				}
				zv::Val standin = inferStandin(keyType, templateType, finiteType.raw());
				if (UNEXPECTED(standin.isUndef())) return false;
				if (UNEXPECTED(!fn(standin.raw(), true))) return false;
			}
			return true;
		}

		zv::Val standin = inferStandin(keyType, templateType, offsetType.raw());
		if (UNEXPECTED(standin.isUndef())) return false;
		bool isTemplateType;
		if (UNEXPECTED(!pt_type_instanceof(standin.raw(), PT_CLASS_TEMPLATE_TYPE, isTemplateType))) return false;
		if (isTemplateType) return fn(standin.raw(), true);

		/* a key that leaves K to a few constant values, as string for array<K of 'a'|'b', V> */
		zv::Val finiteStandins = finiteTypesOf(standin.raw());
		if (UNEXPECTED(finiteStandins.isUndef())) return false;
		uint32_t standinCount = zv::ArrRef(finiteStandins.raw()).size();
		if (standinCount > 0 && standinCount <= PT_AKTH_FINITE_KEYS_LIMIT) {
			for (zv::ArrayEntry entry : zv::ArrRef(finiteStandins.raw())) {
				zv::Ref finiteStandin = entry.value().deref();
				if (UNEXPECTED(!finiteStandin.isObject())) {
					zend_type_error("phpstan_turbo: getFiniteTypes() must return a list of Types");
					return false;
				}
				if (UNEXPECTED(!fn(finiteStandin.raw(), true))) return false;
			}
			return true;
		}

		return fn(standin.raw(), false);
	}

	/* $type->getFiniteTypes(), checked to be an array; UNDEF = pending exception */
	static zv::Val finiteTypesOf(zval *type)
	{
		zv::Val finiteTypes = pt_type_call(Z_OBJ_P(type), PT_LC("getfinitetypes"), 0, NULL);
		if (UNEXPECTED(finiteTypes.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(finiteTypes.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getFiniteTypes() must return array");
			return zv::Val();
		}
		return finiteTypes;
	}

	/* inferStandin(); UNDEF = pending exception */
	static zv::Val inferStandin(zval *keyType, zval *templateType, zval *offsetType)
	{
		zv::Val map = pt_type_call_type(Z_OBJ_P(keyType), PT_LC("infertemplatetypes"), 1, offsetType);
		if (UNEXPECTED(map.isUndef())) return zv::Val();
		zv::Val name = pt_type_call(Z_OBJ_P(templateType), PT_LC("getname"), 0, NULL);
		if (UNEXPECTED(name.isUndef())) return zv::Val();
		zv::Val inferred = pt_type_call(Z_OBJ_P(map.raw()), PT_LC("gettype"), 1, name.raw());
		if (UNEXPECTED(inferred.isUndef())) return zv::Val();
		zv::Ref inferredRef(inferred.raw());
		if (inferred.isNull() || inferredRef.instanceOf(pt_ce_error_type) || inferredRef.instanceOf(pt_ce_never_type)) {
			return callObject(templateType, PT_LC("getbound"));
		}

		bool isTemplateType;
		if (UNEXPECTED(!pt_type_instanceof(inferred.raw(), PT_CLASS_TEMPLATE_TYPE, isTemplateType))) return zv::Val();
		if (isTemplateType) return inferred;

		zv::Val bound = callObject(templateType, PT_LC("getbound"));
		if (UNEXPECTED(bound.isUndef())) return zv::Val();
		zv::Args args{bound.raw(), inferred.raw()};
		zv::Val standin = pt_type_combinator_call(PT_LC("intersect"), 2, args);
		if (UNEXPECTED(standin.isUndef())) return zv::Val();
		if (zv::Ref(standin.raw()).instanceOf(pt_ce_never_type)) {
			return callObject(templateType, PT_LC("getbound"));
		}

		return standin;
	}
};

} // namespace phpstanturbo

using phpstanturbo::ArrayKeyTemplateHelper;

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

/* the twin's `TemplateType $template` parameter check (the interface is a
 * class-map entry the arginfo cannot name); false with a TypeError pending */
static bool pt_akth_check_template(zval *value, uint32_t argNum)
{
	bool is;
	if (UNEXPECTED(!pt_type_instanceof(value, PT_CLASS_TEMPLATE_TYPE, is))) return false;
	if (is) return true;
	zend_class_entry *ce = pt_class(PT_CLASS_TEMPLATE_TYPE);
	zend_argument_type_error(argNum, "must be of type %s, %s given", ce != NULL ? ZSTR_VAL(ce->name) : "PHPStan\\Type\\Generic\\TemplateType", zend_zval_value_name(value));
	return false;
}

PT_MINIT_REGISTRATION(pt_register_array_key_template_helper)
{
	reg::Class cls("PHPStan\\Type\\Generic\\ArrayKeyTemplateHelper");
	ptdecl::ArrayKeyTemplateHelper::declareClass(cls);
	ptdecl::ArrayKeyTemplateHelper::declareProperties(cls);
	cls.privateClassConstantLong("FINITE_KEYS_LIMIT", PT_AKTH_FINITE_KEYS_LIMIT);

	cls.method(sigs::findTemplate, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *keyType;
		if (!zp::parse<zp::TypeObj>(execute_data, keyType)) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::findTemplate(keyType));
	});

	cls.method(sigs::resolveKeyType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *keyType, *templateType;
		if (!zp::parse<zp::TypeObj, zp::Obj>(execute_data, keyType, templateType)) RETURN_THROWS();
		if (UNEXPECTED(!pt_akth_check_template(templateType, 2))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::resolveKeyType(keyType, templateType));
	});

	cls.method(sigs::getValueType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *keyType, *itemType, *templateType, *offsetType;
		if (!zp::parse<zp::TypeObj, zp::TypeObj, zp::Obj, zp::TypeObjOrNull>(execute_data, keyType, itemType, templateType, offsetType)) RETURN_THROWS();
		if (UNEXPECTED(!pt_akth_check_template(templateType, 3))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::getValueType(keyType, itemType, templateType, offsetType));
	});

	cls.method(sigs::acceptsValue, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *keyType, *itemType, *templateType, *offsetType, *valueType;
		bool strictTypes;
		if (!zp::parse<zp::TypeObj, zp::TypeObj, zp::Obj, zp::TypeObj, zp::TypeObj, zp::Bool>(execute_data, keyType, itemType, templateType, offsetType, valueType, strictTypes)) RETURN_THROWS();
		if (UNEXPECTED(!pt_akth_check_template(templateType, 3))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::acceptsValue(keyType, itemType, templateType, offsetType, valueType, strictTypes));
	});

	cls.method(sigs::isSuperTypeOfValue, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *keyType, *itemType, *templateType, *offsetType, *valueType;
		if (!zp::parse<zp::TypeObj, zp::TypeObj, zp::Obj, zp::TypeObj, zp::TypeObj>(execute_data, keyType, itemType, templateType, offsetType, valueType)) RETURN_THROWS();
		if (UNEXPECTED(!pt_akth_check_template(templateType, 3))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::isSuperTypeOfValue(keyType, itemType, templateType, offsetType, valueType));
	});

	cls.method(sigs::acceptsEntries, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *array, *templateType, *type;
		bool strictTypes;
		if (!zp::parse<zp::Obj, zp::Obj, zp::TypeObj, zp::Bool>(execute_data, array, templateType, type, strictTypes)) RETURN_THROWS();
		if (UNEXPECTED(!instanceof_function(Z_OBJCE_P(array), pt_ce_array_type))) {
			zend_argument_type_error(1, "must be of type %s, %s given", ZSTR_VAL(pt_ce_array_type->name), zend_zval_value_name(array));
			RETURN_THROWS();
		}
		if (UNEXPECTED(!pt_akth_check_template(templateType, 2))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::acceptsEntries(array, templateType, type, strictTypes));
	});

	cls.method(sigs::isSuperTypeOfEntries, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *array, *templateType, *type;
		if (!zp::parse<zp::Obj, zp::Obj, zp::TypeObj>(execute_data, array, templateType, type)) RETURN_THROWS();
		if (UNEXPECTED(!instanceof_function(Z_OBJCE_P(array), pt_ce_array_type))) {
			zend_argument_type_error(1, "must be of type %s, %s given", ZSTR_VAL(pt_ce_array_type->name), zend_zval_value_name(array));
			RETURN_THROWS();
		}
		if (UNEXPECTED(!pt_akth_check_template(templateType, 2))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::isSuperTypeOfEntries(array, templateType, type));
	});

	cls.method(sigs::writeEntry, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *array, *templateType, *offsetType, *valueType;
		if (!zp::parse<zp::Obj, zp::Obj, zp::TypeObj, zp::TypeObj>(execute_data, array, templateType, offsetType, valueType)) RETURN_THROWS();
		if (UNEXPECTED(!instanceof_function(Z_OBJCE_P(array), pt_ce_array_type))) {
			zend_argument_type_error(1, "must be of type %s, %s given", ZSTR_VAL(pt_ce_array_type->name), zend_zval_value_name(array));
			RETURN_THROWS();
		}
		if (UNEXPECTED(!pt_akth_check_template(templateType, 2))) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::writeEntry(array, templateType, offsetType, valueType));
	});

	cls.method(sigs::getEntryTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *offsetType, *valueType;
		if (!zp::parse<zp::TypeObj, zp::TypeObj>(execute_data, offsetType, valueType)) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::getEntryTypes(offsetType, valueType));
	});

	cls.method(sigs::getBoundEntryTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *entryTypes;
		if (!zp::parse<zp::Arr>(execute_data, entryTypes)) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::getBoundEntryTypes(entryTypes));
	});

	cls.method(sigs::unionEntryTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *a, *b;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, a, b)) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::unionEntryTypes(a, b));
	});

	cls.method(sigs::intersectEntryTypes, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *a, *b;
		if (!zp::parse<zp::Arr, zp::Arr>(execute_data, a, b)) RETURN_THROWS();
		PT_RETURN_VAL(ArrayKeyTemplateHelper::intersectEntryTypes(a, b));
	});

	cls.shadow(&pt_ce_array_key_template_helper);
}

/* }}} */

/* {{{ exported helpers (support.h) */

zv::Val pt_array_key_template_helper_find_template(zval *keyType)
{
	return ArrayKeyTemplateHelper::findTemplate(keyType);
}

zv::Val pt_array_key_template_helper_resolve_key_type(zval *keyType, zval *templateType)
{
	return ArrayKeyTemplateHelper::resolveKeyType(keyType, templateType);
}

zv::Val pt_array_key_template_helper_get_value_type(zval *keyType, zval *itemType, zval *templateType, zval *offsetType)
{
	return ArrayKeyTemplateHelper::getValueType(keyType, itemType, templateType, offsetType);
}

zv::Val pt_array_key_template_helper_accepts_entries(zval *array, zval *templateType, zval *type, bool strictTypes)
{
	return ArrayKeyTemplateHelper::acceptsEntries(array, templateType, type, strictTypes);
}

zv::Val pt_array_key_template_helper_is_super_type_of_entries(zval *array, zval *templateType, zval *type)
{
	return ArrayKeyTemplateHelper::isSuperTypeOfEntries(array, templateType, type);
}

zv::Val pt_array_key_template_helper_write_entry(zval *array, zval *templateType, zval *offsetType, zval *valueType)
{
	return ArrayKeyTemplateHelper::writeEntry(array, templateType, offsetType, valueType);
}

zv::Val pt_array_key_template_helper_get_entry_types(zval *offsetType, zval *valueType)
{
	return ArrayKeyTemplateHelper::getEntryTypes(offsetType, valueType);
}

zv::Val pt_array_key_template_helper_get_bound_entry_types(zval *entryTypes)
{
	return ArrayKeyTemplateHelper::getBoundEntryTypes(entryTypes);
}

zv::Val pt_array_key_template_helper_union_entry_types(zval *a, zval *b)
{
	return ArrayKeyTemplateHelper::unionEntryTypes(a, b);
}

zv::Val pt_array_key_template_helper_intersect_entry_types(zval *a, zval *b)
{
	return ArrayKeyTemplateHelper::intersectEntryTypes(a, b);
}

/* }}} */

zv::Val pt_array_key_template_helper_accepts_value(zval *keyType, zval *itemType, zval *templateType, zval *offsetType, zval *valueType, bool strictTypes)
{
	return ArrayKeyTemplateHelper::acceptsValue(keyType, itemType, templateType, offsetType, valueType, strictTypes);
}

zv::Val pt_array_key_template_helper_is_super_type_of_value(zval *keyType, zval *itemType, zval *templateType, zval *offsetType, zval *valueType)
{
	return ArrayKeyTemplateHelper::isSuperTypeOfValue(keyType, itemType, templateType, offsetType, valueType);
}
