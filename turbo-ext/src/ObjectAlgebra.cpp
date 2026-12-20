/*
 * PHPStanTurbo\ObjectAlgebra — native implementation of
 * PHPStan\Type\ObjectAlgebra.
 *
 * Declared as PHPStan\Type\ObjectAlgebra itself at activation: final, static
 * methods only. It is the tryIntersect() of ObjectType (and, through
 * GenericObjectAlgebra, of GenericObjectType), which call the body below
 * directly (UnionRules.h). The template names key the maps the twin builds
 * as they key the arrays they come from.
 */

#include "UnionRules.h"
#include "generated/ObjectAlgebra.h"

namespace sigs = ptdecl::ObjectAlgebra::sig;

zend_class_entry *pt_ce_object_algebra = nullptr;

/* {{{ the PHP collaborators: TypeCombinator is not native yet */

static zv::Val combinatorIntersect(zval *a, zval *b)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], a);
	ZVAL_COPY_VALUE(&argv[1], b);
	return pt_type_combinator_intersect(2, argv);
}

static zv::Val combinatorUnion(zval *a, zval *b)
{
	zval argv[2];
	ZVAL_COPY_VALUE(&argv[0], a);
	ZVAL_COPY_VALUE(&argv[1], b);
	return pt_type_combinator_union(2, argv);
}

static zv::Val combinatorRemove(zval *fromType, zval *typeToRemove)
{
	return pt_type_combinator_remove(fromType, typeToRemove);
}

/* }}} */

namespace phpstanturbo {

/* Mirrors PHPStan\Type\ObjectAlgebra. */
class ObjectAlgebra
{
public:
	static zv::Val tryIntersect(zval *type, zval *otherType)
	{
		/* either side can be the generic class, and it takes its type
		 * arguments before a subtraction of the other side is applied to it */
		zv::Val determinedType = withDeterminedTypeArguments(type, otherType);
		if (UNEXPECTED(determinedType.isUndef())) return zv::Val();
		if (Z_TYPE_P(determinedType.raw()) != IS_NULL) return combinatorIntersect(determinedType.raw(), otherType);

		if (instanceOf(otherType, pt_ce_object_type)) {
			zv::Val determinedOtherType = withDeterminedTypeArguments(otherType, type);
			if (UNEXPECTED(determinedOtherType.isUndef())) return zv::Val();
			if (Z_TYPE_P(determinedOtherType.raw()) != IS_NULL) return combinatorIntersect(type, determinedOtherType.raw());
		}

		return pt_subtraction_algebra_try_intersect(type, otherType);
	}

private:
	static bool instanceOf(zval *value, zend_class_entry *ce)
	{
		return Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), ce);
	}

	/* $value instanceof TemplateType; -1 = pending exception */
	static int isTemplate(zval *value)
	{
		bool out = false;
		if (UNEXPECTED(!pt_type_instanceof(value, PT_CLASS_TEMPLATE_TYPE, out))) return -1;
		return out ? 1 : 0;
	}

	/* the PT_TEMPLATE_TYPE_VARIANCE_* value of a variance; -1 = pending exception */
	static zend_long varianceOf(zval *variance)
	{
		zend_long value = 0;
		if (UNEXPECTED(!pt_template_type_variance_value_of(variance, value))) return -1;
		return value;
	}

	/* TemplateTypeVariance::create*(), an owned copy of the singleton */
	static zv::Val variance(zend_long value)
	{
		zval *singleton = pt_template_type_variance_singleton(value);
		if (UNEXPECTED(singleton == NULL)) return zv::Val();
		return zv::Val::copyOf(zv::Ref(singleton));
	}

	/* $map[$key] for the key of an entry of another array */
	static zval *find(HashTable *map, const zv::ArrayEntry &entry)
	{
		zend_string *key = entry.stringKeyOrNull();
		return key != NULL ? zend_hash_find(map, key) : zend_hash_index_find(map, entry.indexKey());
	}

	/* $map[$key] = $value for the key of an entry of another array */
	static void set(HashTable *map, const zv::ArrayEntry &entry, zv::Val value)
	{
		zval v = value.take();
		zend_string *key = entry.stringKeyOrNull();
		if (key != NULL) {
			zend_hash_update(map, key, &v);
		} else {
			zend_hash_index_update(map, entry.indexKey(), &v);
		}
	}

	static zv::Val arrayResult(zv::Val result, const char *method)
	{
		if (UNEXPECTED(!result.isUndef() && Z_TYPE_P(result.raw()) != IS_ARRAY)) {
			zend_type_error("phpstan_turbo: %s() must return array", method);
			return zv::Val();
		}
		return result;
	}

	/* withDeterminedTypeArguments(): $type with the type arguments that
	 * $ancestorType determines in place of the ones it leaves open, or null */
	static zv::Val withDeterminedTypeArguments(zval *type, zval *ancestorType)
	{
		int typeIsTemplate = isTemplate(type);
		if (UNEXPECTED(typeIsTemplate < 0)) return zv::Val();
		if (typeIsTemplate || instanceOf(ancestorType, pt_ce_union_type)) return zv::Val::null();

		zv::Val classReflection = pt_type_op(Z_OBJ_P(type), PT_OP_GET_CLASS_REFLECTION, 0, NULL);
		if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
		if (Z_TYPE_P(classReflection.raw()) != IS_OBJECT) return zv::Val::null();
		int isGeneric = pt_type_call_is_true(Z_OBJ_P(classReflection.raw()), PT_LC("isgeneric"), 0, NULL);
		if (UNEXPECTED(isGeneric < 0)) return zv::Val();
		if (!isGeneric) return zv::Val::null();

		bool isGenericObject = instanceOf(type, pt_ce_generic_object_type);
		zv::Val typeArguments = zv::Val::null();
		zv::Val variances = zv::Val(zv::Arr::empty());
		if (isGenericObject) {
			typeArguments = arrayResult(pt_type_op(Z_OBJ_P(type), PT_OP_GET_TYPES, 0, NULL), "getTypes");
			if (UNEXPECTED(typeArguments.isUndef())) return zv::Val();
			variances = arrayResult(pt_type_call(Z_OBJ_P(type), PT_LC("getvariances"), 0, NULL), "getVariances");
			if (UNEXPECTED(variances.isUndef())) return zv::Val();
		}
		bool hasTypeArguments = isGenericObject;
		if (hasTypeArguments) {
			bool hasStarProjection = false;
			for (zv::ArrayEntry entry : zv::ArrRef(variances.raw())) {
				zend_long value = varianceOf(entry.value().deref().raw());
				if (UNEXPECTED(value < 0)) return zv::Val();
				if (value != PT_TEMPLATE_TYPE_VARIANCE_BIVARIANT) continue;

				hasStarProjection = true;
				break;
			}
			if (!hasStarProjection) return zv::Val::null();
		}

		zv::Val knownClassReflections = arrayResult(pt_type_op(Z_OBJ_P(ancestorType), PT_OP_GET_OBJECT_CLASS_REFLECTIONS, 0, NULL), "getObjectClassReflections");
		if (UNEXPECTED(knownClassReflections.isUndef())) return zv::Val();
		bool fromIterable = false;
		if (zend_hash_num_elements(Z_ARRVAL_P(knownClassReflections.raw())) == 0) {
			zend_long isIterable = pt_type_call_trinary(Z_OBJ_P(ancestorType), PT_LC("isiterable"), 0, NULL);
			if (UNEXPECTED(isIterable < 0)) return zv::Val();
			if (isIterable == PT_TRI_YES) {
				zend_long isObject = pt_type_call_trinary(Z_OBJ_P(ancestorType), PT_LC("isobject"), 0, NULL);
				if (UNEXPECTED(isObject < 0)) return zv::Val();
				if (isObject != PT_TRI_NO) {
					/* the objects among iterable<K, V> are Traversable<K, V> */
					zv::Val keyType = pt_type_op(Z_OBJ_P(ancestorType), PT_OP_GET_ITERABLE_KEY_TYPE, 0, NULL);
					if (UNEXPECTED(keyType.isUndef())) return zv::Val();
					zv::Val valueType = pt_type_op(Z_OBJ_P(ancestorType), PT_OP_GET_ITERABLE_VALUE_TYPE, 0, NULL);
					if (UNEXPECTED(valueType.isUndef())) return zv::Val();
					zv::Arr traversableTypes = zv::Arr::create(2);
					traversableTypes.push(std::move(keyType));
					traversableTypes.push(std::move(valueType));
					zend_string *traversable = zend_string_init(PT_LC("Traversable"), 0);
					zval traversableType;
					bool created = pt_generic_object_type_new(&traversableType, traversable, traversableTypes.raw());
					zend_string_release(traversable);
					if (UNEXPECTED(!created)) return zv::Val();
					zv::Val traversableVal = zv::Val::adopt(traversableType);
					knownClassReflections = arrayResult(pt_type_op(Z_OBJ_P(traversableVal.raw()), PT_OP_GET_OBJECT_CLASS_REFLECTIONS, 0, NULL), "getObjectClassReflections");
					if (UNEXPECTED(knownClassReflections.isUndef())) return zv::Val();
					fromIterable = true;
				}
			}
		}

		zv::Val templateTypeMap = pt_type_op(Z_OBJ_P(classReflection.raw()), PT_OP_GET_TEMPLATE_TYPE_MAP, 0, NULL);
		if (UNEXPECTED(templateTypeMap.isUndef())) return zv::Val();
		zv::Val templateTypes = arrayResult(pt_type_op(Z_OBJ_P(templateTypeMap.raw()), PT_OP_GET_TYPES, 0, NULL), "getTypes");
		if (UNEXPECTED(templateTypes.isUndef())) return zv::Val();
		zv::Arr typeMap = zv::Arr::create(0);
		zv::Arr determinedVariances = zv::Arr::create(0);
		zv::Arr starTypes = zv::Arr::create(0);
		for (zv::ArrayEntry knownEntry : zv::ArrRef(knownClassReflections.raw())) {
			zval *knownClassReflection = knownEntry.value().deref().raw();
			zv::Val inferred = arrayResult(pt_type_call(Z_OBJ_P(classReflection.raw()), PT_LC("infertemplatetypesfromancestor"), 1, knownClassReflection), "inferTemplateTypesFromAncestor");
			if (UNEXPECTED(inferred.isUndef())) return zv::Val();
			zval *determinedTypes = zend_hash_index_find(Z_ARRVAL_P(inferred.raw()), 0);
			zval *callSiteVariances = zend_hash_index_find(Z_ARRVAL_P(inferred.raw()), 1);
			if (UNEXPECTED(determinedTypes == NULL || callSiteVariances == NULL || Z_TYPE_P(determinedTypes) != IS_ARRAY || Z_TYPE_P(callSiteVariances) != IS_ARRAY)) {
				zend_type_error("phpstan_turbo: inferTemplateTypesFromAncestor() must return array{array, array}");
				return zv::Val();
			}
			for (zv::ArrayEntry entry : zv::ArrRef(determinedTypes)) {
				zval *determinedType = entry.value().deref().raw();
				zval *callSiteVariance = find(Z_ARRVAL_P(callSiteVariances), entry);
				if (UNEXPECTED(callSiteVariance == NULL)) {
					zend_throw_error(NULL, "phpstan_turbo: no call-site variance of a determined template type");
					return zv::Val();
				}
				zend_long callSiteValue = varianceOf(callSiteVariance);
				if (UNEXPECTED(callSiteValue < 0)) return zv::Val();
				if (callSiteValue == PT_TEMPLATE_TYPE_VARIANCE_BIVARIANT) {
					/* a star projection leaves an open argument as it is, and
					 * makes the class alone a star projection */
					if (!hasTypeArguments) set(starTypes.table(), entry, zv::Val::copyOf(zv::Ref(determinedType)));
					continue;
				}
				if (fromIterable && !hasTypeArguments && instanceOf(determinedType, pt_ce_mixed_type)) {
					int determinedIsTemplate = isTemplate(determinedType);
					if (UNEXPECTED(determinedIsTemplate < 0)) return zv::Val();
					/* iterable<mixed, mixed> holds every Traversable, so its mixed
					 * tells the class alone nothing it does not stand for already */
					if (!determinedIsTemplate) continue;
				}

				zval *templateType = find(Z_ARRVAL_P(templateTypes.raw()), entry);
				int templateIsTemplate = 0;
				if (templateType != NULL) {
					templateIsTemplate = isTemplate(templateType);
					if (UNEXPECTED(templateIsTemplate < 0)) return zv::Val();
				}
				zv::Val templateVariance;
				zend_long templateVarianceValue = -1;
				if (templateIsTemplate) {
					templateVariance = pt_type_call(Z_OBJ_P(templateType), PT_LC("getvariance"), 0, NULL);
					if (UNEXPECTED(templateVariance.isUndef())) return zv::Val();
					templateVarianceValue = varianceOf(templateVariance.raw());
					if (UNEXPECTED(templateVarianceValue < 0)) return zv::Val();
				}
				if (fromIterable && (!templateIsTemplate || templateVarianceValue != PT_TEMPLATE_TYPE_VARIANCE_COVARIANT)) {
					/* iterable<Foo> holds SplObjectStorage<Bar> for every Bar
					 * that is a Foo, and Foo<X> in a PHPDoc stands for
					 * Foo&iterable<X>, which stays as it is */
					continue;
				}

				/* Foo<covariant X> holds every Foo<Y> whose Y is an X, so the
				 * argument keeps that call-site variance unless the template
				 * already has it */
				zv::Val determinedVariance = zv::Val::copyOf(zv::Ref(callSiteVariance));
				zend_long determinedVarianceValue = callSiteValue;
				if (templateIsTemplate && templateVarianceValue == callSiteValue) {
					determinedVariance = variance(PT_TEMPLATE_TYPE_VARIANCE_INVARIANT);
					if (UNEXPECTED(determinedVariance.isUndef())) return zv::Val();
					determinedVarianceValue = PT_TEMPLATE_TYPE_VARIANCE_INVARIANT;
				}

				zval *existing = find(typeMap.table(), entry);
				if (existing == NULL) {
					set(typeMap.table(), entry, zv::Val::copyOf(zv::Ref(determinedType)));
					set(determinedVariances.table(), entry, std::move(determinedVariance));
					continue;
				}

				/* several positions determine the argument exactly unless their variances agree */
				zv::Val unioned = combinatorUnion(existing, determinedType);
				if (UNEXPECTED(unioned.isUndef())) return zv::Val();
				set(typeMap.table(), entry, std::move(unioned));
				zval *existingVariance = find(determinedVariances.table(), entry);
				zend_long existingValue = varianceOf(existingVariance);
				if (UNEXPECTED(existingValue < 0)) return zv::Val();
				if (existingValue == determinedVarianceValue) continue;

				zv::Val invariant = variance(PT_TEMPLATE_TYPE_VARIANCE_INVARIANT);
				if (UNEXPECTED(invariant.isUndef())) return zv::Val();
				set(determinedVariances.table(), entry, std::move(invariant));
			}
		}
		/* another position that determines the argument narrows the star projection to it */
		for (zv::ArrayEntry entry : zv::ArrRef(starTypes.raw())) {
			if (find(typeMap.table(), entry) == NULL) set(typeMap.table(), entry, zv::Val::copyOf(entry.value()));
			if (find(determinedVariances.table(), entry) == NULL) {
				zv::Val bivariant = variance(PT_TEMPLATE_TYPE_VARIANCE_BIVARIANT);
				if (UNEXPECTED(bivariant.isUndef())) return zv::Val();
				set(determinedVariances.table(), entry, std::move(bivariant));
			}
		}
		if (zend_hash_num_elements(typeMap.table()) == 0) return zv::Val::null();

		zv::Val boundsMap = pt_type_call(Z_OBJ_P(templateTypeMap.raw()), PT_LC("resolvetobounds"), 0, NULL);
		if (UNEXPECTED(boundsMap.isUndef())) return zv::Val();
		zv::Val bounds = arrayResult(pt_type_op(Z_OBJ_P(boundsMap.raw()), PT_OP_GET_TYPES, 0, NULL), "getTypes");
		if (UNEXPECTED(bounds.isUndef())) return zv::Val();
		zv::Arr types = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(bounds.raw())));
		zv::Arr newVariances = zv::Arr::create(zend_hash_num_elements(Z_ARRVAL_P(bounds.raw())));
		bool determinesOpenArgument = false;
		zend_ulong i = 0;
		for (zv::ArrayEntry entry : zv::ArrRef(bounds.raw())) {
			zval *boundType = entry.value().deref().raw();
			zval *given = zend_hash_index_find(Z_ARRVAL_P(variances.raw()), i);
			zv::Val argumentVariance = given != NULL ? zv::Val::copyOf(zv::Ref(given)) : variance(PT_TEMPLATE_TYPE_VARIANCE_INVARIANT);
			if (UNEXPECTED(argumentVariance.isUndef())) return zv::Val();
			bool isOpen = !hasTypeArguments;
			if (!isOpen) {
				zend_long value = varianceOf(argumentVariance.raw());
				if (UNEXPECTED(value < 0)) return zv::Val();
				isOpen = value == PT_TEMPLATE_TYPE_VARIANCE_BIVARIANT;
			}
			zval *determined = isOpen ? find(typeMap.table(), entry) : NULL;
			if (determined != NULL) {
				types.push(zv::Ref(determined));
				newVariances.push(zv::Ref(find(determinedVariances.table(), entry)));
				determinesOpenArgument = true;
			} else if (hasTypeArguments) {
				zval *argument = zend_hash_index_find(Z_ARRVAL_P(typeArguments.raw()), i);
				if (argument != NULL) {
					types.push(zv::Ref(argument));
				} else {
					types.push(zv::Val::null());
				}
				newVariances.push(std::move(argumentVariance));
			} else if (!instanceOf(boundType, pt_ce_mixed_type)) {
				/* raw Foo is accepted as any Foo<X>, and so is a mixed type
				 * argument, but any other bound is checked like an argument
				 * the type gave */
				return zv::Val::null();
			} else {
				types.push(zv::Ref(boundType));
				zv::Val invariant = variance(PT_TEMPLATE_TYPE_VARIANCE_INVARIANT);
				if (UNEXPECTED(invariant.isUndef())) return zv::Val();
				newVariances.push(std::move(invariant));
			}
			i++;
		}
		if (!determinesOpenArgument) return zv::Val::null();

		zv::Val name = pt_type_op(Z_OBJ_P(classReflection.raw()), PT_OP_GET_NAME, 0, NULL);
		if (UNEXPECTED(name.isUndef())) return zv::Val();
		if (UNEXPECTED(Z_TYPE_P(name.raw()) != IS_STRING)) {
			zend_type_error("phpstan_turbo: ClassReflection::getName() must return a string");
			return zv::Val();
		}
		zval determinedTypeZv;
		if (UNEXPECTED(!pt_generic_object_type_new(&determinedTypeZv, Z_STR_P(name.raw()), types.raw(), NULL, NULL, newVariances.raw()))) return zv::Val();
		zv::Val determinedType = zv::Val::adopt(determinedTypeZv);
		zv::Val subtractedType = pt_type_op(Z_OBJ_P(type), PT_OP_GET_SUBTRACTED_TYPE, 0, NULL);
		if (UNEXPECTED(subtractedType.isUndef())) return zv::Val();
		if (Z_TYPE_P(subtractedType.raw()) == IS_NULL) return determinedType;

		return combinatorRemove(determinedType.raw(), subtractedType.raw());
	}
};

} // namespace phpstanturbo

using phpstanturbo::ObjectAlgebra;

zv::Val pt_object_algebra_try_intersect(zval *type, zval *otherType)
{
	return ObjectAlgebra::tryIntersect(type, otherType);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_object_algebra)
{
	reg::Class cls("PHPStan\\Type\\ObjectAlgebra");
	ptdecl::ObjectAlgebra::declareClass(cls);
	ptdecl::ObjectAlgebra::declareProperties(cls);

	cls.method<&ObjectAlgebra::tryIntersect, zp::Obj, zp::Obj>(sigs::tryIntersect);

	cls.shadow(&pt_ce_object_algebra);
}

/* }}} */
