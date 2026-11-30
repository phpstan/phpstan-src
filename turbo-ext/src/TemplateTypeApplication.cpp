/*
 * PHPStanTurbo\TemplateTypeApplication — native implementation of
 * PHPStan\Type\Generic\TemplateTypeApplication.
 *
 * Declared as PHPStan\Type\Generic\TemplateTypeApplication itself at
 * activation: final, implementing PHPStan\Type\CompoundType and
 * PHPStan\Type\LateResolvableType. State is the twin's promoted
 * `private Type $constructor`, `private GenericStaticType $application` and
 * `private bool $consistent` in slots 0 to 2; LateResolvableTypeTrait's `private ?Type $result`
 * follows them, declared by the shared registrar in TypeTraits.cpp that also
 * supplies the trait's forwards; NonGeneralizableTypeTrait's generalize()
 * comes from its registrar.
 *
 * The class is final, so the twin's $this-calls (isResolvable(), resolve(),
 * the trait's private isSuperTypeOfDefault(), the private
 * isSameUnresolvedClass() and create()) are direct C++ calls; another
 * instance's private slots are read directly, as the twin does from inside
 * the class.
 */

#include "TypeTraits.h"
#include "generated/TemplateTypeApplication.h"

namespace slots = ptdecl::TemplateTypeApplication::slot;
namespace sigs = ptdecl::TemplateTypeApplication::sig;

zend_class_entry *pt_ce_template_type_application = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Generic\TemplateTypeApplication. State lives in the
 * PHP object's slots. */
class TemplateTypeApplication
{
public:
	explicit TemplateTypeApplication(zend_object *self) : self(self) {}

	/* __construct(private Type $constructor, private GenericStaticType $application,
	 * private bool $consistent); borrowed */
	void construct(zval *constructor, zval *application, bool consistent)
	{
		assign(slots::constructor, constructor);
		assign(slots::application, application);
		zval flag;
		ZVAL_BOOL(&flag, consistent);
		assign(slots::consistent, &flag);
	}

	/* new self($constructor, $application, $consistent); UNDEF = pending exception */
	static zv::Val createInstance(zval *constructor, zval *application, bool consistent)
	{
		zval object;
		if (UNEXPECTED(object_init_ex(&object, pt_ce_template_type_application) != SUCCESS)) return zv::Val();
		TemplateTypeApplication(Z_OBJ(object)).construct(constructor, application, consistent);
		return zv::Val::adopt(object);
	}

	/* ofCalledOnType(Type $calledOnType, StaticType $static): ?self —
	 * `static<U>` called on a TColl, or on a TColl<…> that is not known yet,
	 * is TColl<U> when the class has `@phpstan-consistent-templates`;
	 * IS_NULL for none, UNDEF = pending exception */
	static zv::Val ofCalledOnType(zval *calledOnType, zval *staticType)
	{
		if (!instanceof_function(Z_OBJCE_P(staticType), pt_ce_generic_static_type)) return zv::Val::null();

		if (instanceof_function(Z_OBJCE_P(calledOnType), pt_ce_template_type_application)) {
			TemplateTypeApplication calledOn(Z_OBJ_P(calledOnType));
			bool resolvable;
			if (UNEXPECTED(!calledOn.isResolvable(resolvable))) return zv::Val();
			if (resolvable) return zv::Val::null();
			zval *ctor = calledOn.constructor();
			if (UNEXPECTED(ctor == NULL)) return zv::Val();
			return createInstance(ctor, staticType, true);
		}

		bool isTemplate;
		if (UNEXPECTED(!pt_type_instanceof(calledOnType, PT_CLASS_TEMPLATE_TYPE, isTemplate))) return zv::Val();
		if (!isTemplate) return zv::Val::null();

		zv::Val classReflection = pt_type_call(Z_OBJ_P(staticType), PT_LC("getclassreflection"), 0, NULL);
		if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
		zv::Val helper = pt_type_new(PT_CLASS_CONSISTENT_TEMPLATES_HELPER, 0, NULL);
		if (UNEXPECTED(helper.isUndef())) return zv::Val();
		zv::Val found = pt_type_call(Z_OBJ_P(helper.raw()), PT_LC("findconsistenttemplatesclass"), 1, classReflection.raw());
		if (UNEXPECTED(found.isUndef())) return zv::Val();
		if (Z_TYPE_P(found.raw()) == IS_NULL) return zv::Val::null();

		return createInstance(calledOnType, staticType, true);
	}

	/* ofInstantiation(Type $objectType): ?self — `new $class(…)` on a
	 * class-string<TColl> whose bound class has consistent templates is
	 * TColl applied to that class's own template types; IS_NULL for none,
	 * UNDEF = pending exception */
	static zv::Val ofInstantiation(zval *objectType)
	{
		bool isTemplate;
		if (UNEXPECTED(!pt_type_instanceof(objectType, PT_CLASS_TEMPLATE_TYPE, isTemplate))) return zv::Val();
		if (!isTemplate) return zv::Val::null();

		zv::Val bound = pt_type_call(Z_OBJ_P(objectType), PT_LC("getbound"), 0, NULL);
		if (UNEXPECTED(bound.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(bound.raw()).isObject())) {
			zend_type_error("phpstan_turbo: getBound() must return %s", ptcls::type);
			return zv::Val();
		}
		zv::Val reflections = pt_type_call(Z_OBJ_P(bound.raw()), PT_LC("getobjectclassreflections"), 0, NULL);
		if (UNEXPECTED(reflections.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(reflections.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getObjectClassReflections() must return an array");
			return zv::Val();
		}
		if (zend_hash_num_elements(Z_ARRVAL_P(reflections.raw())) != 1) return zv::Val::null();
		zval *first = zend_hash_index_find(Z_ARRVAL_P(reflections.raw()), 0);
		if (UNEXPECTED(first == NULL)) {
			zend_throw_error(NULL, "phpstan_turbo: getObjectClassReflections() must return a list");
			return zv::Val();
		}
		ZVAL_DEREF(first);
		zv::Val name = pt_type_call(Z_OBJ_P(first), PT_LC("getname"), 0, NULL);
		if (UNEXPECTED(name.isUndef())) return zv::Val();
		zv::Val provider = pt_reflection_provider_instance();
		if (UNEXPECTED(provider.isUndef())) return zv::Val();
		zv::Val classReflection = pt_reflection_provider_get_class(Z_OBJ_P(provider.raw()), name.raw());
		if (UNEXPECTED(classReflection.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(classReflection.raw()).isObject())) {
			zend_type_error("phpstan_turbo: getClass() must return an object");
			return zv::Val();
		}
		bool isGeneric;
		if (UNEXPECTED(!pt_type_call_bool(Z_OBJ_P(classReflection.raw()), PT_LC("isgeneric"), 0, NULL, isGeneric))) return zv::Val();
		if (!isGeneric) return zv::Val::null();

		zv::Val helper = pt_type_new(PT_CLASS_CONSISTENT_TEMPLATES_HELPER, 0, NULL);
		if (UNEXPECTED(helper.isUndef())) return zv::Val();
		zv::Val found = pt_type_call(Z_OBJ_P(helper.raw()), PT_LC("findconsistenttemplatesclass"), 1, classReflection.raw());
		if (UNEXPECTED(found.isUndef())) return zv::Val();
		if (Z_TYPE_P(found.raw()) == IS_NULL) return zv::Val::null();

		zv::Val templateTypeMap = pt_class_reflection_get_template_type_map(Z_OBJ_P(classReflection.raw()));
		if (UNEXPECTED(templateTypeMap.isUndef())) return zv::Val();
		zv::Val types = pt_class_reflection_type_map_to_list(Z_OBJ_P(classReflection.raw()), templateTypeMap.raw());
		if (UNEXPECTED(types.isUndef())) return zv::Val();
		zv::Arr noVariances = zv::Arr::empty();
		zval application;
		if (UNEXPECTED(!pt_generic_static_type_new(&application, classReflection.raw(), types.raw(), NULL, noVariances.raw()))) return zv::Val();
		zv::Val applicationVal = zv::Val::adopt(application);

		return createInstance(objectType, applicationVal.raw(), true);
	}

	/* the slots (borrowed); NULL with an Error pending when the constructor
	 * never ran — the twin's typed-property read raises the same */
	[[nodiscard]] zval *constructor() const { return slot(self, slots::constructor, "constructor"); }
	[[nodiscard]] zval *application() const { return slot(self, slots::application, "application"); }

	static zval *slot(zend_object *object, uint32_t index, const char *name)
	{
		zval *p = OBJ_PROP_NUM(object, index);
		if (UNEXPECTED(Z_TYPE_P(p) == IS_UNDEF)) {
			zend_throw_error(NULL, "Typed property %s::$%s must not be accessed before initialization", ZSTR_VAL(pt_ce_template_type_application->name), name);
			return NULL;
		}
		return p;
	}

	/* the flag slot; false with an Error pending when the constructor never ran */
	[[nodiscard]] bool consistent(bool &out) const
	{
		zval *p = slot(self, slots::consistent, "consistent");
		if (UNEXPECTED(p == NULL)) return false;
		out = Z_TYPE_P(p) == IS_TRUE;
		return true;
	}

	[[nodiscard]] bool isConsistent(bool &out) const { return consistent(out); }

	zv::Val getConstructor() const { return copied(constructor()); }

	zv::Val getApplication() const { return copied(application()); }

	/* array_merge() of the constructor's and the application's getReferencedClasses() */
	zv::Val getReferencedClasses() const { return mergedOfParts(PT_LC("getreferencedclasses"), 0, NULL); }

	/* array_merge() of the constructor's and the application's getReferencedTemplateTypes($positionVariance) */
	zv::Val getReferencedTemplateTypes(zval *positionVariance) const { return mergedOfParts(PT_LC("getreferencedtemplatetypes"), 1, positionVariance); }

	/* $type instanceof self && equal constructors && equal applications;
	 * false with an exception pending */
	[[nodiscard]] bool equals(zval *type, bool &out) const
	{
		out = false;
		if (!instanceof_function(Z_OBJCE_P(type), pt_ce_template_type_application)) return true;
		static const uint32_t parts[2] = { slots::constructor, slots::application };
		static const char *const names[2] = { "constructor", "application" };
		for (int i = 0; i < 2; i++) {
			zval *mine = slot(self, parts[i], names[i]);
			if (UNEXPECTED(mine == NULL)) return false;
			zval *theirs = slot(Z_OBJ_P(type), parts[i], names[i]);
			if (UNEXPECTED(theirs == NULL)) return false;
			bool equal;
			if (UNEXPECTED(!pt_type_call_bool(Z_OBJ_P(mine), PT_LC("equals"), 1, theirs, equal))) return false;
			if (!equal) return true;
		}
		out = true;
		return true;
	}

	/* the resolved type's description for a known class; else
	 * `<name>`<the arguments>`, the constructor's cache description in
	 * place of the name at the cache level; UNDEF = pending exception */
	zv::Val describe(zval *level) const
	{
		bool resolvable;
		if (UNEXPECTED(!isResolvable(resolvable))) return zv::Val();
		if (resolvable) {
			zv::Val resolved = resolve();
			if (UNEXPECTED(resolved.isUndef())) return zv::Val();
			return pt_type_call(Z_OBJ_P(resolved.raw()), PT_LC("describe"), 1, level);
		}

		zval *app = application();
		if (UNEXPECTED(app == NULL)) return zv::Val();
		zv::Val types = pt_type_call(Z_OBJ_P(app), PT_LC("gettypes"), 0, NULL);
		if (UNEXPECTED(types.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(types.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getTypes() must return array");
			return zv::Val();
		}
		/* implode(', ', array_map(fn (Type $type): string => $type->describe($level), ...)) */
		smart_str arguments = {};
		bool first = true;
		for (zv::ArrayEntry entry : zv::ArrRef(types.raw())) {
			zv::Ref type = entry.value().deref();
			if (UNEXPECTED(!type.isObject())) {
				smart_str_free(&arguments);
				zend_type_error("phpstan_turbo: a type argument must be %s", ptcls::type);
				return zv::Val();
			}
			zv::Val description = pt_type_call(type.asObject(), PT_LC("describe"), 1, level);
			if (UNEXPECTED(description.isUndef() || !zv::Ref(description.raw()).isString())) {
				smart_str_free(&arguments);
				if (!description.isUndef()) zend_type_error("phpstan_turbo: describe() must return string");
				return zv::Val();
			}
			if (!first) smart_str_appendl(&arguments, ", ", 2);
			first = false;
			smart_str_append(&arguments, Z_STR_P(description.raw()));
		}
		smart_str_0(&arguments);

		zval *ctor = constructor();
		zend_long levelValue;
		zv::Val name = ctor == NULL || !pt_verbosity_level_value_of(level, levelValue)
			? zv::Val()
			: (levelValue == PT_VERBOSITY_LEVEL_CACHE
				? pt_type_call(Z_OBJ_P(ctor), PT_LC("describe"), 1, pt_verbosity_level_singleton(PT_VERBOSITY_LEVEL_CACHE))
				: pt_type_call(Z_OBJ_P(ctor), PT_LC("getname"), 0, NULL));
		if (UNEXPECTED(name.isUndef() || !zv::Ref(name.raw()).isString())) {
			smart_str_free(&arguments);
			if (!name.isUndef()) zend_type_error("phpstan_turbo: the name must be string");
			return zv::Val();
		}
		zend_string *result = zend_strpprintf(0, "%s<%s>", Z_STRVAL_P(name.raw()), arguments.s != NULL ? ZSTR_VAL(arguments.s) : "");
		smart_str_free(&arguments);
		zval out;
		ZVAL_STR(&out, result);
		return zv::Val::adopt(out);
	}

	/* !$this->consistent || !$this->constructor instanceof TemplateType;
	 * false = pending exception */
	[[nodiscard]] bool isResolvable(bool &out) const
	{
		bool isConsistent;
		if (UNEXPECTED(!consistent(isConsistent))) return false;
		if (!isConsistent) {
			out = true;
			return true;
		}
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return false;
		bool isTemplate;
		if (UNEXPECTED(!pt_type_instanceof(ctor, PT_CLASS_TEMPLATE_TYPE, isTemplate))) return false;
		out = !isTemplate;
		return true;
	}

	/* the application's class carried to each class below it the constructor
	 * is, their union; the application's static object type without one;
	 * UNDEF = pending exception */
	zv::Val getResult() const
	{
		bool isConsistent;
		if (UNEXPECTED(!consistent(isConsistent))) return zv::Val();
		zval *app = application();
		if (UNEXPECTED(app == NULL)) return zv::Val();
		if (!isConsistent) return pt_type_call(Z_OBJ_P(app), PT_LC("getstaticobjecttype"), 0, NULL);
		zv::Val applicationReflection = pt_type_call(Z_OBJ_P(app), PT_LC("getclassreflection"), 0, NULL);
		if (UNEXPECTED(applicationReflection.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(applicationReflection.raw()).isObject())) {
			zend_type_error("phpstan_turbo: getClassReflection() must return an object");
			return zv::Val();
		}
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return zv::Val();
		zv::Val reflections = pt_type_op(Z_OBJ_P(ctor), PT_OP_GET_OBJECT_CLASS_REFLECTIONS, 0, NULL);
		if (UNEXPECTED(reflections.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(reflections.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getObjectClassReflections() must return array");
			return zv::Val();
		}
		zv::Arr results = zv::Arr::create(0);
		for (zv::ArrayEntry entry : zv::ArrRef(reflections.raw())) {
			zv::Ref reflection = entry.value().deref();
			if (UNEXPECTED(!reflection.isObject())) {
				zend_type_error("phpstan_turbo: getObjectClassReflections() must return ClassReflection objects");
				return zv::Val();
			}
			zv::Val name = pt_class_reflection_get_name(reflection.asObject());
			if (UNEXPECTED(name.isUndef())) return zv::Val();
			zv::Val applicationName = pt_class_reflection_get_name(Z_OBJ_P(applicationReflection.raw()));
			if (UNEXPECTED(applicationName.isUndef())) return zv::Val();
			if (!zend_is_identical(name.raw(), applicationName.raw())) {
				bool subclass;
				if (UNEXPECTED(!pt_class_reflection_is_subclass_of_class(reflection.asObject(), applicationReflection.raw(), subclass))) return zv::Val();
				if (!subclass) continue;
			}
			zv::Val changed = pt_type_call(Z_OBJ_P(app), PT_LC("changebaseclass"), 1, reflection.raw());
			if (UNEXPECTED(changed.isUndef())) return zv::Val();
			if (UNEXPECTED(!zv::Ref(changed.raw()).isObject())) {
				zend_type_error("phpstan_turbo: changeBaseClass() must return an object");
				return zv::Val();
			}
			zv::Val objectType = pt_type_call(Z_OBJ_P(changed.raw()), PT_LC("getstaticobjecttype"), 0, NULL);
			if (UNEXPECTED(objectType.isUndef())) return zv::Val();
			results.push(std::move(objectType));
		}
		if (zend_hash_num_elements(results.table()) == 0) return pt_type_call(Z_OBJ_P(app), PT_LC("getstaticobjecttype"), 0, NULL);


		/* TypeCombinator::union(...$results), the results borrowed */
		zv::Val resultsVal(std::move(results));
		uint32_t argc = 0;
		zval *argv = (zval *) safe_emalloc(zend_hash_num_elements(Z_ARRVAL_P(resultsVal.raw())), sizeof(zval), 0);
		for (zv::ArrayEntry entry : zv::ArrRef(resultsVal.raw())) {
			ZVAL_COPY_VALUE(&argv[argc++], entry.value().raw());
		}
		zv::Val union_ = pt_type_combinator_union(argc, argv);
		efree(argv);
		return union_;
	}

	/* the applications' static object types for the same unresolved class,
	 * the trait's default otherwise; UNDEF = pending exception */
	zv::Val isSuperTypeOf(zval *type) const
	{
		bool same;
		if (UNEXPECTED(!isSameUnresolvedClass(type, same))) return zv::Val();
		if (same) return staticObjectTypesCall(PT_OP_IS_SUPER_TYPE_OF, type, NULL);
		return pt_type_late_resolvable_is_super_type_of_default(self, pt_ce_template_type_application, type);
	}

	/* the applications' static object types for the same unresolved class,
	 * else the resolved type's answer, held to maybe while the class is not
	 * known; UNDEF = pending exception */
	zv::Val accepts(zval *type, bool strictTypes) const
	{
		bool same;
		if (UNEXPECTED(!isSameUnresolvedClass(type, same))) return zv::Val();
		zval strict;
		ZVAL_BOOL(&strict, strictTypes);
		if (same) return staticObjectTypesCall(PT_OP_ACCEPTS, type, &strict);

		zv::Val resolved = resolve();
		if (UNEXPECTED(resolved.isUndef())) return zv::Val();
		zval args[2];
		ZVAL_COPY_VALUE(&args[0], type);
		ZVAL_COPY_VALUE(&args[1], &strict);
		zv::Val accepted = pt_type_op(Z_OBJ_P(resolved.raw()), PT_OP_ACCEPTS, 2, args);
		if (UNEXPECTED(accepted.isUndef())) return zv::Val();
		bool resolvable;
		if (UNEXPECTED(!isResolvable(resolvable))) return zv::Val();
		if (resolvable) return accepted;
		zv::Val maybe = pt_type_accepts_result(PT_TRI_MAYBE);
		if (UNEXPECTED(maybe.isUndef())) return zv::Val();
		zval anded;
		if (UNEXPECTED(!pt_accepts_result_and(&anded, accepted.raw(), maybe.raw()))) return zv::Val();
		return zv::Val::adopt(anded);
	}

	/* $this->constructor->inferTemplateTypes($receivedType)
	 *     ->union($this->application->getStaticObjectType()->inferTemplateTypes($receivedType));
	 * UNDEF = pending exception */
	zv::Val inferTemplateTypes(zval *receivedType) const
	{
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return zv::Val();
		zv::Val fromConstructor = pt_type_call(Z_OBJ_P(ctor), PT_LC("infertemplatetypes"), 1, receivedType);
		if (UNEXPECTED(fromConstructor.isUndef())) return zv::Val();
		zv::Val staticObject = applicationStaticObjectType(self);
		if (UNEXPECTED(staticObject.isUndef())) return zv::Val();
		zv::Val fromApplication = pt_type_call(Z_OBJ_P(staticObject.raw()), PT_LC("infertemplatetypes"), 1, receivedType);
		if (UNEXPECTED(fromApplication.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(fromConstructor.raw()).isObject())) {
			zend_type_error("phpstan_turbo: inferTemplateTypes() must return %s", "PHPStan\\Type\\Generic\\TemplateTypeMap");
			return zv::Val();
		}
		return pt_type_call(Z_OBJ_P(fromConstructor.raw()), PT_LC("union"), 1, fromApplication.raw());
	}

	/* the constructor and the application mapped by the callback, $this when
	 * neither changed, else create(); UNDEF = pending exception */
	zv::Val traverse(zend_fcall_info *fci, zend_fcall_info_cache *fcc) const
	{
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return zv::Val();
		zv::Val newConstructor = pt_type_traverse_call(fci, fcc, ctor);
		if (UNEXPECTED(newConstructor.isUndef())) return zv::Val();
		zval *app = application();
		if (UNEXPECTED(app == NULL)) return zv::Val();
		/* $this->application->traverse($cb) */
		zv::Val newApplication = pt_type_call(Z_OBJ_P(app), PT_LC("traverse"), 1, &fci->function_name);
		if (UNEXPECTED(newApplication.isUndef())) return zv::Val();
		return traversed(std::move(newConstructor), std::move(newApplication));
	}

	/* $this for a $right of another class, else traverse() with $right's
	 * constructor and application as the callback's second arguments */
	zv::Val traverseSimultaneously(zval *right, zend_fcall_info *fci, zend_fcall_info_cache *fcc) const
	{
		if (!instanceof_function(Z_OBJCE_P(right), pt_ce_template_type_application)) return thisValue();
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return zv::Val();
		zval *theirConstructor = slot(Z_OBJ_P(right), slots::constructor, "constructor");
		if (UNEXPECTED(theirConstructor == NULL)) return zv::Val();
		zv::Val newConstructor = pt_type_traverse_call(fci, fcc, ctor, theirConstructor);
		if (UNEXPECTED(newConstructor.isUndef())) return zv::Val();
		zval *app = application();
		if (UNEXPECTED(app == NULL)) return zv::Val();
		zval *theirApplication = slot(Z_OBJ_P(right), slots::application, "application");
		if (UNEXPECTED(theirApplication == NULL)) return zv::Val();
		/* $this->application->traverseSimultaneously($right->application, $cb) */
		zval args[2];
		ZVAL_COPY_VALUE(&args[0], theirApplication);
		ZVAL_COPY_VALUE(&args[1], &fci->function_name);
		zv::Val newApplication = pt_type_call(Z_OBJ_P(app), PT_LC("traversesimultaneously"), 2, args);
		if (UNEXPECTED(newApplication.isUndef())) return zv::Val();
		return traversed(std::move(newConstructor), std::move(newApplication));
	}

	/* new GenericTypeNode(<the constructor's node>, <the arguments' nodes>)
	 * for a constructor written as a name, the resolved type's node
	 * otherwise; UNDEF = pending exception */
	zv::Val toPhpDocNode() const
	{
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return zv::Val();
		zv::Val constructorNode = pt_type_call(Z_OBJ_P(ctor), PT_LC("tophpdocnode"), 0, NULL);
		if (UNEXPECTED(constructorNode.isUndef())) return zv::Val();
		bool identifier;
		if (UNEXPECTED(!pt_type_instanceof(constructorNode.raw(), PT_CLASS_IDENTIFIER_TYPE_NODE, identifier))) return zv::Val();
		if (!identifier) {
			zv::Val resolved = resolve();
			if (UNEXPECTED(resolved.isUndef())) return zv::Val();
			return pt_type_call(Z_OBJ_P(resolved.raw()), PT_LC("tophpdocnode"), 0, NULL);
		}
		zval *app = application();
		if (UNEXPECTED(app == NULL)) return zv::Val();
		zv::Val types = pt_type_call(Z_OBJ_P(app), PT_LC("gettypes"), 0, NULL);
		if (UNEXPECTED(types.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(types.raw()).isArray())) {
			zend_type_error("phpstan_turbo: getTypes() must return array");
			return zv::Val();
		}
		zv::Arr nodes = zv::Arr::create(zv::ArrRef(types.raw()).size());
		for (zv::ArrayEntry entry : zv::ArrRef(types.raw())) {
			zv::Ref type = entry.value().deref();
			if (UNEXPECTED(!type.isObject())) {
				zend_type_error("phpstan_turbo: a type argument must be %s", ptcls::type);
				return zv::Val();
			}
			zv::Val node = pt_type_call(type.asObject(), PT_LC("tophpdocnode"), 0, NULL);
			if (UNEXPECTED(node.isUndef())) return zv::Val();
			nodes.push(std::move(node));
		}
		zv::Val nodesVal(std::move(nodes));
		zval args[2];
		ZVAL_COPY_VALUE(&args[0], constructorNode.raw());
		ZVAL_COPY_VALUE(&args[1], nodesVal.raw());
		return pt_type_new(PT_CLASS_GENERIC_TYPE_NODE, 2, args);
	}

	/* $this->result ??= $this->getResult() — the trait's body */
	zv::Val resolve() const { return pt_type_late_resolvable_resolve(self, pt_ce_template_type_application); }

	/* $type instanceof self && !$this->isResolvable()
	 *     && $this->constructor->equals($type->constructor); false = pending exception */
	[[nodiscard]] bool isSameUnresolvedClass(zval *type, bool &out) const
	{
		out = false;
		if (!instanceof_function(Z_OBJCE_P(type), pt_ce_template_type_application)) return true;
		bool resolvable;
		if (UNEXPECTED(!isResolvable(resolvable))) return false;
		if (resolvable) return true;
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return false;
		zval *theirs = slot(Z_OBJ_P(type), slots::constructor, "constructor");
		if (UNEXPECTED(theirs == NULL)) return false;
		return pt_type_call_bool(Z_OBJ_P(ctor), PT_LC("equals"), 1, theirs, out);
	}

	/* create(): the application a traversal turned into anything else
	 * stands on its own, else new self($constructor, $application,
	 * $this->consistent); UNDEF = pending exception */
	zv::Val create(zval *newConstructor, zval *newApplication) const
	{
		if (!zv::Ref(newApplication).isObject() || !instanceof_function(Z_OBJCE_P(newApplication), pt_ce_generic_static_type)) {
			return zv::Val::copyOf(zv::Ref(newApplication));
		}
		bool isConsistent;
		if (UNEXPECTED(!consistent(isConsistent))) return zv::Val();
		return createInstance(newConstructor, newApplication, isConsistent);
	}

	/* the methods and properties of the class TColl will be, where `static`
	 * is that class: $this->getUnresolved…Prototype(…)->getTransformed…();
	 * UNDEF = pending exception */
	zv::Val getMethod(zend_string *name, zval *scope) const { return transformed(PT_LC("getunresolvedmethodprototype"), name, scope, PT_LC("gettransformedmethod")); }
	zv::Val getProperty(zend_string *name, zval *scope) const { return transformed(PT_LC("getunresolvedpropertyprototype"), name, scope, PT_LC("gettransformedproperty")); }
	zv::Val getInstanceProperty(zend_string *name, zval *scope) const { return transformed(PT_LC("getunresolvedinstancepropertyprototype"), name, scope, PT_LC("gettransformedproperty")); }
	zv::Val getStaticProperty(zend_string *name, zval *scope) const { return transformed(PT_LC("getunresolvedstaticpropertyprototype"), name, scope, PT_LC("gettransformedproperty")); }

	/* $this->resolve()->getUnresolved…Prototype($name, $scope), called on
	 * (fetched on) $this while the constructor is not known yet; UNDEF =
	 * pending exception */
	zv::Val getUnresolvedMethodPrototype(zend_string *name, zval *scope) const { return prototype(PT_LC("getunresolvedmethodprototype"), name, scope, PT_LC("withcalledontype")); }
	zv::Val getUnresolvedPropertyPrototype(zend_string *name, zval *scope) const { return prototype(PT_LC("getunresolvedpropertyprototype"), name, scope, PT_LC("withfechedontype")); }
	zv::Val getUnresolvedInstancePropertyPrototype(zend_string *name, zval *scope) const { return prototype(PT_LC("getunresolvedinstancepropertyprototype"), name, scope, PT_LC("withfechedontype")); }
	zv::Val getUnresolvedStaticPropertyPrototype(zend_string *name, zval *scope) const { return prototype(PT_LC("getunresolvedstaticpropertyprototype"), name, scope, PT_LC("withfechedontype")); }

	/* a TColl<X> is a TColl: yes while the constructor is not known yet and
	 * $otherType is a supertype of it (accepts it); else the trait's body;
	 * UNDEF = pending exception */
	zv::Val isSubTypeOf(zval *otherType) const
	{
		bool resolvable;
		if (UNEXPECTED(!isResolvable(resolvable))) return zv::Val();
		if (!resolvable) {
			zval *ctor = constructor();
			if (UNEXPECTED(ctor == NULL)) return zv::Val();
			zend_long result = pt_type_call_result_trinary(Z_OBJ_P(otherType), PT_LC("issupertypeof"), 1, ctor);
			if (UNEXPECTED(result < 0)) return zv::Val();
			if (result == PT_TRI_YES) return pt_type_is_super_type_of_result(PT_TRI_YES);
		}
		return pt_type_late_resolvable_is_sub_type_of(self, pt_ce_template_type_application, otherType);
	}

	zv::Val isAcceptedBy(zval *acceptingType, bool strictTypes) const
	{
		bool resolvable;
		if (UNEXPECTED(!isResolvable(resolvable))) return zv::Val();
		if (!resolvable) {
			zval *ctor = constructor();
			if (UNEXPECTED(ctor == NULL)) return zv::Val();
			zval args[2];
			ZVAL_COPY_VALUE(&args[0], ctor);
			ZVAL_BOOL(&args[1], strictTypes);
			zend_long result = pt_type_call_result_trinary(Z_OBJ_P(acceptingType), PT_LC("accepts"), 2, args);
			if (UNEXPECTED(result < 0)) return zv::Val();
			if (result == PT_TRI_YES) return pt_type_accepts_result(PT_TRI_YES);
		}
		return pt_type_late_resolvable_is_accepted_by(self, pt_ce_template_type_application, acceptingType, strictTypes);
	}

private:
	zend_object *self;

	zv::Val prototype(const char *lcname, size_t len, zend_string *name, zval *scope, const char *withLcname, size_t withLen) const
	{
		zv::Val resolved = resolve();
		if (UNEXPECTED(resolved.isUndef())) return zv::Val();
		zval args[2];
		ZVAL_STR(&args[0], name);
		ZVAL_COPY_VALUE(&args[1], scope);
		zv::Val found = pt_type_call(Z_OBJ_P(resolved.raw()), lcname, len, 2, args);
		if (UNEXPECTED(found.isUndef())) return zv::Val();
		bool resolvable;
		if (UNEXPECTED(!isResolvable(resolvable))) return zv::Val();
		if (resolvable) return found;
		if (UNEXPECTED(!zv::Ref(found.raw()).isObject())) {
			zend_type_error("phpstan_turbo: an unresolved member prototype must be an object");
			return zv::Val();
		}
		zv::Val thisVal = thisValue();
		return pt_type_call(Z_OBJ_P(found.raw()), withLcname, withLen, 1, thisVal.raw());
	}

	zv::Val transformed(const char *lcname, size_t len, zend_string *name, zval *scope, const char *getLcname, size_t getLen) const
	{
		zval args[2];
		ZVAL_STR(&args[0], name);
		ZVAL_COPY_VALUE(&args[1], scope);
		zv::Val thisVal = thisValue();
		zv::Val found = pt_type_call(Z_OBJ_P(thisVal.raw()), lcname, len, 2, args);
		if (UNEXPECTED(found.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(found.raw()).isObject())) {
			zend_type_error("phpstan_turbo: an unresolved member prototype must be an object");
			return zv::Val();
		}
		return pt_type_call(Z_OBJ_P(found.raw()), getLcname, getLen, 0, NULL);
	}

	zv::Val thisValue() const { return pt_this_value(self); }

	static zv::Val copied(zval *value)
	{
		if (UNEXPECTED(value == NULL)) return zv::Val();
		return zv::Val::copyOf(zv::Ref(value));
	}

	void assign(uint32_t index, zval *value)
	{
		zval *p = OBJ_PROP_NUM(self, index);
		/* the slot is overwritten in place: a repeated __construct() call
		 * would otherwise leak the first value */
		zval previous;
		ZVAL_COPY_VALUE(&previous, p);
		ZVAL_COPY(p, value);
		Z_PROP_FLAG_P(p) = 0; /* no longer IS_PROP_UNINIT */
		if (Z_TYPE(previous) != IS_UNDEF) {
			zval_ptr_dtor(&previous);
		}
	}

	zv::Val mergedOfParts(const char *lcname, size_t len, uint32_t argc, zval *argv) const
	{
		static const uint32_t parts[2] = { slots::constructor, slots::application };
		static const char *const names[2] = { "constructor", "application" };
		zv::Arr merged = zv::Arr::create(0);
		for (int i = 0; i < 2; i++) {
			zval *part = slot(self, parts[i], names[i]);
			if (UNEXPECTED(part == NULL)) return zv::Val();
			zv::Val ofPart = pt_type_call(Z_OBJ_P(part), lcname, len, argc, argv);
			if (UNEXPECTED(ofPart.isUndef() || !pt_callable_array_merge_into(merged, ofPart.raw()))) return zv::Val();
		}
		return zv::Val(std::move(merged));
	}

	/* $object->application->getStaticObjectType(); UNDEF = pending exception */
	static zv::Val applicationStaticObjectType(zend_object *object)
	{
		zval *app = slot(object, slots::application, "application");
		if (UNEXPECTED(app == NULL)) return zv::Val();
		zv::Val staticObject = pt_type_call(Z_OBJ_P(app), PT_LC("getstaticobjecttype"), 0, NULL);
		if (UNEXPECTED(staticObject.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(staticObject.raw()).isObject())) {
			zend_type_error("phpstan_turbo: getStaticObjectType() must return an object");
			return zv::Val();
		}
		return staticObject;
	}

	/* the operation of this application's static object type on $type's,
	 * with $extra as the second argument; UNDEF = pending exception */
	zv::Val staticObjectTypesCall(pt_type_op_id op, zval *type, zval *extra) const
	{
		zv::Val mine = applicationStaticObjectType(self);
		if (UNEXPECTED(mine.isUndef())) return zv::Val();
		zv::Val theirs = applicationStaticObjectType(Z_OBJ_P(type));
		if (UNEXPECTED(theirs.isUndef())) return zv::Val();
		zval args[2];
		ZVAL_COPY_VALUE(&args[0], theirs.raw());
		if (extra != NULL) ZVAL_COPY_VALUE(&args[1], extra);
		return pt_type_op(Z_OBJ_P(mine.raw()), op, extra != NULL ? 2 : 1, args);
	}

	/* `$this->constructor === $constructor && $this->application === $application
	 * ? $this : self::create($constructor, $application)` (UNDEF in = UNDEF out) */
	zv::Val traversed(zv::Val newConstructor, zv::Val newApplication) const
	{
		if (UNEXPECTED(newConstructor.isUndef() || newApplication.isUndef())) return zv::Val();
		zval *ctor = constructor();
		if (UNEXPECTED(ctor == NULL)) return zv::Val();
		zval *app = application();
		if (UNEXPECTED(app == NULL)) return zv::Val();
		if (pt_type_same_object(ctor, newConstructor.raw()) && pt_type_same_object(app, newApplication.raw())) return thisValue();
		return create(newConstructor.raw(), newApplication.raw());
	}
};

} // namespace phpstanturbo

using phpstanturbo::TemplateTypeApplication;

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS TemplateTypeApplication(Z_OBJ_P(ZEND_THIS))

PT_MINIT_REGISTRATION(pt_register_template_type_application)
{
	reg::Class cls("PHPStan\\Type\\Generic\\TemplateTypeApplication");
	ptdecl::TemplateTypeApplication::declareClass(cls);
	/* the slots must stay first (slots::constructor, slots::application,
	 * slots::consistent);
	 * the trait registrar declares $result after them */
	ptdecl::TemplateTypeApplication::declareProperties(cls);

	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *constructor;
		zval *application;
		bool consistent;
		ZEND_PARSE_PARAMETERS_START(3, 3)
			Z_PARAM_OBJECT_OF_CLASS(constructor, pt_ce_type_interface())
			Z_PARAM_OBJECT_OF_CLASS(application, pt_ce_generic_static_type)
			Z_PARAM_BOOL(consistent)
		ZEND_PARSE_PARAMETERS_END();
		PT_THIS.construct(constructor, application, consistent);
	});

	cls.method(sigs::ofCalledOnType, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *calledOnType;
		zval *staticType;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT_OF_CLASS(calledOnType, pt_ce_type_interface())
			Z_PARAM_OBJECT_OF_CLASS(staticType, pt_ce_static_type)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(TemplateTypeApplication::ofCalledOnType(calledOnType, staticType));
	});

	cls.method(sigs::ofInstantiation, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *objectType;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_OBJECT_OF_CLASS(objectType, pt_ce_type_interface())
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(TemplateTypeApplication::ofInstantiation(objectType));
	});

	cls.method<&TemplateTypeApplication::isSubTypeOf, zp::TypeObj>(sigs::isSubTypeOf);
	cls.method<&TemplateTypeApplication::isAcceptedBy, zp::TypeObj, zp::Bool>(sigs::isAcceptedBy);

	cls.method<&TemplateTypeApplication::isConsistent>(sigs::isConsistent);

	cls.method<&TemplateTypeApplication::getConstructor>(sigs::getConstructor);
	cls.method<&TemplateTypeApplication::getApplication>(sigs::getApplication);

	cls.method<&TemplateTypeApplication::getReferencedClasses>(sigs::getReferencedClasses);
	cls.op<PT_OP_GET_REFERENCED_CLASSES, &TemplateTypeApplication::getReferencedClasses>();

	cls.method<&TemplateTypeApplication::getReferencedTemplateTypes, zp::Obj>(sigs::getReferencedTemplateTypes);

	cls.method<&TemplateTypeApplication::equals, zp::TypeObj>(sigs::equals);

	cls.method<&TemplateTypeApplication::describe, zp::Obj>(sigs::describe);

	cls.method<&TemplateTypeApplication::isResolvable>(sigs::isResolvable);

	cls.method<&TemplateTypeApplication::getResult>(sigs::getResult);

	cls.method<&TemplateTypeApplication::isSuperTypeOf, zp::TypeObj>(sigs::isSuperTypeOf);

	cls.method<&TemplateTypeApplication::accepts, zp::TypeObj, zp::Bool>(sigs::accepts);

	cls.method<&TemplateTypeApplication::inferTemplateTypes, zp::TypeObj>(sigs::inferTemplateTypes);

	cls.method(sigs::traverse, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_fcall_info fci;
		zend_fcall_info_cache fcc;
		ZEND_PARSE_PARAMETERS_START(1, 1)
			Z_PARAM_FUNC(fci, fcc)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.traverse(&fci, &fcc));
	});

	cls.method(sigs::traverseSimultaneously, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *right;
		zend_fcall_info fci;
		zend_fcall_info_cache fcc;
		ZEND_PARSE_PARAMETERS_START(2, 2)
			Z_PARAM_OBJECT(right)
			Z_PARAM_FUNC(fci, fcc)
		ZEND_PARSE_PARAMETERS_END();
		PT_RETURN_VAL(PT_THIS.traverseSimultaneously(right, &fci, &fcc));
	});

	cls.method<&TemplateTypeApplication::isSameUnresolvedClass, zp::TypeObj>(sigs::isSameUnresolvedClass);

	cls.method<&TemplateTypeApplication::create, zp::TypeObj, zp::TypeObj>(sigs::create);

	cls.method<&TemplateTypeApplication::toPhpDocNode>(sigs::toPhpDocNode);

	cls.method<&TemplateTypeApplication::getMethod, zp::Str, zp::Obj>(sigs::getMethod);
	cls.method<&TemplateTypeApplication::getProperty, zp::Str, zp::Obj>(sigs::getProperty);
	cls.method<&TemplateTypeApplication::getInstanceProperty, zp::Str, zp::Obj>(sigs::getInstanceProperty);
	cls.method<&TemplateTypeApplication::getStaticProperty, zp::Str, zp::Obj>(sigs::getStaticProperty);
	cls.method<&TemplateTypeApplication::getUnresolvedMethodPrototype, zp::Str, zp::Obj>(sigs::getUnresolvedMethodPrototype);
	cls.method<&TemplateTypeApplication::getUnresolvedPropertyPrototype, zp::Str, zp::Obj>(sigs::getUnresolvedPropertyPrototype);
	cls.method<&TemplateTypeApplication::getUnresolvedInstancePropertyPrototype, zp::Str, zp::Obj>(sigs::getUnresolvedInstancePropertyPrototype);
	cls.method<&TemplateTypeApplication::getUnresolvedStaticPropertyPrototype, zp::Str, zp::Obj>(sigs::getUnresolvedStaticPropertyPrototype);

	/* the traits, in the twin's `use` order; the class body above wins over
	 * every name it declares */
	ptdecl::TemplateTypeApplication::registerTraits(cls);

	cls.shadow(&pt_ce_template_type_application);
}

/* }}} */

zv::Val pt_template_type_application_of_called_on_type(zval *calledOnType, zval *staticType)
{
	return TemplateTypeApplication::ofCalledOnType(calledOnType, staticType);
}

zv::Val pt_template_type_application_of_instantiation(zval *objectType)
{
	return TemplateTypeApplication::ofInstantiation(objectType);
}

zv::Val pt_template_type_application_new(zval *constructor, zval *application, bool consistent)
{
	return TemplateTypeApplication::createInstance(constructor, application, consistent);
}
