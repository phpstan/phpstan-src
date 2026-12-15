/*
 * PHPStanTurbo\UnresolvedTemplateArgumentType — native implementation of
 * PHPStan\Type\Generic\UnresolvedTemplateArgumentType.
 *
 * State is the twin's three promoted constructor properties — `private Expr
 * $site`, `private TemplateType $templateType`, `private ?Type
 * $initialType` — in slots 0-2, declared typed property slots in the twin's
 * declaration order.
 *
 * The class is final, so getDelegate() and withInitialType() are direct C++
 * calls; every `$this->getDelegate()->x(...)` body is one forwarding
 * handler taking the method from its own frame. The static unwrapBare()
 * closure is a native callback. Another instance's private slots are read
 * directly, as the twin does from inside the class.
 */

#include "TypeTraits.h"
#include "generated/DelegatingTypeTrait.h"
#include "generated/UnresolvedTemplateArgumentType.h"

namespace slots = ptdecl::UnresolvedTemplateArgumentType::slot;
namespace sigs = ptdecl::UnresolvedTemplateArgumentType::sig;
/* the forwards the twin takes from DelegatingTypeTrait */
namespace delegatingSigs = ptdecl::DelegatingTypeTrait::sig;

zend_class_entry *pt_ce_unresolved_template_argument_type = nullptr;

namespace ptcls {
} // namespace ptcls

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Generic\UnresolvedTemplateArgumentType. State lives
 * in the PHP object's slots. */
class UnresolvedTemplateArgumentType
{
public:
	explicit UnresolvedTemplateArgumentType(zend_object *self) : self(self) {}

	/* __construct(private Expr $site, private TemplateType $templateType,
	 * private ?Type $initialType): the promoted properties first (as the
	 * engine assigns them), then the body's guard against a marker as the
	 * initial type; every argument borrowed, $initialType NULL for null;
	 * false = pending exception */
	[[nodiscard]] bool construct(zval *site, zval *templateType, zval *initialType)
	{
		writeSlot(slots::site, site);
		writeSlot(slots::templateType, templateType);
		zval null = {};
		ZVAL_NULL(&null);
		writeSlot(slots::initialType, initialType != NULL ? initialType : &null);
		if (initialType != NULL && instanceof_function(Z_OBJCE_P(initialType), pt_ce_unresolved_template_argument_type)) {
			zval message;
			ZVAL_STRINGL(&message, "The initial type of an unresolved template argument is never itself unresolved.", sizeof("The initial type of an unresolved template argument is never itself unresolved.") - 1);
			zv::Val exception = pt_type_new(PT_CLASS_SHOULD_NOT_HAPPEN, 1, &message);
			zval_ptr_dtor(&message);
			if (UNEXPECTED(exception.isUndef())) return false;
			zval raw = exception.take();
			zend_throw_exception_object(&raw);
			return false;
		}
		return true;
	}

	/* new self($site, $templateType, $initialType); UNDEF = pending exception */
	static zv::Val create(zval *site, zval *templateType, zval *initialType)
	{
		zval object;
		if (UNEXPECTED(object_init_ex(&object, pt_ce_unresolved_template_argument_type) != SUCCESS)) return zv::Val();
		if (UNEXPECTED(!UnresolvedTemplateArgumentType(Z_OBJ(object)).construct(site, templateType, initialType))) {
			zval_ptr_dtor(&object);
			return zv::Val();
		}
		return zv::Val::adopt(object);
	}

	/* the slots (borrowed; $initialType IS_NULL or an object); NULL with an
	 * Error pending when the constructor never ran */
	zval *site() const { return slot(self, slots::site, "site"); }
	zval *templateType() const { return slot(self, slots::templateType, "templateType"); }
	zval *initialType() const { return slot(self, slots::initialType, "initialType"); }

	static zval *slot(zend_object *object, uint32_t index, const char *name) { return pt_typed_slot(object, index, pt_ce_unresolved_template_argument_type, name); }

	zv::Val getSite() const { return copyOfSlot(site()); }
	zv::Val getTemplate() const { return copyOfSlot(templateType()); }
	zv::Val getInitialType() const { return copyOfSlot(initialType()); }

	/* $this->templateType->getName() */
	zv::Val getTemplateName() const
	{
		zval *t = templateType();
		if (UNEXPECTED(t == NULL)) return zv::Val();
		return pt_type_call(Z_OBJ_P(t), PT_LC("getname"), 0, NULL);
	}

	/* $this->initialType ?? $this->templateType->getDefault() ??
	 * $this->templateType->getBound(); UNDEF = pending exception. The `??`
	 * reads $initialType with isset() semantics — an uninitialized slot
	 * counts as null, and the Error the twin raises then is
	 * $templateType's */
	zv::Val getDelegate() const
	{
		zval *initial = OBJ_PROP_NUM(self, slots::initialType);
		if (Z_TYPE_P(initial) == IS_OBJECT) return zv::Val::copyOf(zv::Ref(initial));
		zval *t = templateType();
		if (UNEXPECTED(t == NULL)) return zv::Val();
		zv::Val defaultType = pt_type_call(Z_OBJ_P(t), PT_LC("getdefault"), 0, NULL);
		if (UNEXPECTED(defaultType.isUndef())) return zv::Val();
		if (zv::Ref(defaultType.raw()).isObject()) return defaultType;
		zv::Val bound = pt_type_call(Z_OBJ_P(t), PT_LC("getbound"), 0, NULL);
		if (UNEXPECTED(bound.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(bound.raw()).isObject())) {
			zend_type_error("phpstan_turbo: getBound() must return %s", ptcls::type);
			return zv::Val();
		}
		return bound;
	}

	/* new self($this->site, $this->templateType, $initialType) ($initialType
	 * NULL for null) */
	zv::Val withInitialType(zval *newInitialType) const
	{
		zval *s = site();
		zval *t = s != NULL ? templateType() : NULL;
		if (UNEXPECTED(t == NULL)) return zv::Val();
		return create(s, t, newInitialType);
	}

	/* new self($site, $templateType, $this->initialType) */
	zv::Val withSite(zval *newSite, zval *newTemplateType) const
	{
		zval *initial = initialType();
		if (UNEXPECTED(initial == NULL)) return zv::Val();
		return create(newSite, newTemplateType, Z_TYPE_P(initial) == IS_OBJECT ? initial : NULL);
	}

	/* unwrapBare(): a marker's delegate unwrapped again; an object type, or
	 * one without a marker in it, as is; else TypeTraverser::map()
	 * replacing the bare markers by their unwrapped delegates and keeping
	 * objects; UNDEF = pending exception */
	static zv::Val unwrapBare(zval *type)
	{
		if (instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) {
			zv::Val delegate = UnresolvedTemplateArgumentType(Z_OBJ_P(type)).getDelegate();
			if (UNEXPECTED(delegate.isUndef())) return zv::Val();
			return unwrapBare(delegate.raw());
		}
		zend_long isObject = pt_type_call_trinary(Z_OBJ_P(type), PT_LC("isobject"), 0, NULL);
		if (UNEXPECTED(isObject < 0)) return zv::Val();
		if (isObject == PT_TRI_YES) return zv::Val::copyOf(zv::Ref(type));
		/* asks the structure, not the values: the iterable value type of an
		 * object needs its class's ancestors, and this runs while they are
		 * being resolved */
		int hasMarker = pt_type_call_is_true(Z_OBJ_P(type), PT_LC("hasunresolvedtemplateargumenttype"), 0, NULL);
		if (UNEXPECTED(hasMarker < 0)) return zv::Val();
		if (hasMarker == 0) return zv::Val::copyOf(zv::Ref(type));
		zv::Val callback = pt_type_native_callback(unwrapBareCallback, NULL, NULL);
		if (UNEXPECTED(callback.isUndef())) return zv::Val();
		return pt_type_traverser_map_of(type, callback.raw());
	}

	/* $type instanceof self && $type->site === $this->site &&
	 * $type->templateType->getName() === $this->templateType->getName();
	 * false with an exception pending */
	[[nodiscard]] bool equals(zval *type, bool &out) const
	{
		if (!instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) {
			out = false;
			return true;
		}
		zval *theirSite = slot(Z_OBJ_P(type), slots::site, "site");
		if (UNEXPECTED(theirSite == NULL)) return false;
		zval *s = site();
		if (UNEXPECTED(s == NULL)) return false;
		if (!pt_type_same_object(theirSite, s)) {
			out = false;
			return true;
		}
		zv::Val theirName = UnresolvedTemplateArgumentType(Z_OBJ_P(type)).getTemplateName();
		if (UNEXPECTED(theirName.isUndef())) return false;
		zv::Val name = getTemplateName();
		if (UNEXPECTED(name.isUndef())) return false;
		out = zend_is_identical(theirName.raw(), name.raw());
		return true;
	}

	/* isClosureSignature(): $this->site instanceof Expr\Closure ||
	 * $this->site instanceof Expr\ArrowFunction; false = pending exception */
	[[nodiscard]] bool hasClosureSite(bool &out) const
	{
		zval *s = site();
		if (UNEXPECTED(s == NULL)) return false;
		return siteIsClosureLike(s, out);
	}

	[[nodiscard]] static bool siteIsClosureLike(zval *site, bool &out)
	{
		out = false;
		if (Z_TYPE_P(site) != IS_OBJECT) return true;
		zend_class_entry *closureCe = pt_class(PT_CLASS_CLOSURE_EXPR);
		if (UNEXPECTED(closureCe == NULL)) return false;
		if (instanceof_function(Z_OBJCE_P(site), closureCe)) {
			out = true;
			return true;
		}
		zend_class_entry *arrowCe = pt_class(PT_CLASS_ARROW_FUNCTION);
		if (UNEXPECTED(arrowCe == NULL)) return false;
		out = instanceof_function(Z_OBJCE_P(site), arrowCe);
		return true;
	}

	/* Mirrors the private isDistinctClosureParameter(); false = pending
	 * exception */
	[[nodiscard]] bool isDistinctClosureParameter(zval *type, bool &out) const
	{
		out = false;
		if (Z_TYPE_P(type) != IS_OBJECT || !instanceof_function(Z_OBJCE_P(type), pt_ce_unresolved_template_argument_type)) return true;
		bool equal;
		if (UNEXPECTED(!equals(type, equal))) return false;
		if (equal) return true;
		bool ours;
		if (UNEXPECTED(!hasClosureSite(ours))) return false;
		if (!ours) return true;
		return UnresolvedTemplateArgumentType(Z_OBJ_P(type)).hasClosureSite(out);
	}

	/* 'unresolved#<site id>(<delegate>)' at the cache level,
	 * 'unresolved(<delegate>)' otherwise; UNDEF = pending exception */
	zv::Val describe(zval *level) const
	{
		zend_long levelValue;
		if (UNEXPECTED(!pt_verbosity_level_value_of(level, levelValue))) return zv::Val();
		zval *s = NULL;
		bool closureSite = false;
		if (levelValue == PT_VERBOSITY_LEVEL_CACHE) {
			s = site();
			if (UNEXPECTED(s == NULL)) return zv::Val();
		} else if (UNEXPECTED(!hasClosureSite(closureSite))) {
			// read before the delegate, as the twin's instanceof check reads $site
			return zv::Val();
		}
		zv::Val delegate = getDelegate();
		if (UNEXPECTED(delegate.isUndef())) return zv::Val();
		zv::Val description = pt_type_op(Z_OBJ_P(delegate.raw()), PT_OP_DESCRIBE, 1, level);
		if (UNEXPECTED(description.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(description.raw()).isString())) {
			zend_type_error("phpstan_turbo: describe() must return a string");
			return zv::Val();
		}
		if (s != NULL) {
			/* spl_object_id($this->site) */
			return zv::Val::adoptString(zend_strpprintf(0, "unresolved#" ZEND_LONG_FMT "(%s)", (zend_long) Z_OBJ_HANDLE_P(s), ZSTR_VAL(Z_STR_P(description.raw()))));
		}
		// a closure signature marker outlives the observation pass when its
		// site settled on the declared types it stands for
		if (closureSite) return description;
		return zv::Val::adoptString(zend_strpprintf(0, "unresolved(%s)", ZSTR_VAL(Z_STR_P(description.raw()))));
	}

	/* $this->getDelegate()->method(...$args); UNDEF = pending exception */
	zv::Val delegate(const char *lcname, size_t len, uint32_t argc, zval *argv) const
	{
		zv::Val target = getDelegate();
		if (UNEXPECTED(target.isUndef())) return zv::Val();
		return pt_type_call(Z_OBJ_P(target.raw()), lcname, len, argc, argv);
	}

	/* the same for a hot operation (TypeOps.h): the delegate's direct entry
	 * when it is a native class */
	zv::Val delegateOp(pt_type_op_id op, uint32_t argc, zval *argv) const
	{
		zv::Val target = getDelegate();
		if (UNEXPECTED(target.isUndef())) return zv::Val();
		return pt_type_op(Z_OBJ_P(target.raw()), op, argc, argv);
	}

	/* the same with the method named by the forwarding method's own frame */
	zv::Val delegateNamed(zend_string *name, uint32_t argc, zval *argv) const
	{
		zv::Val target = getDelegate();
		if (UNEXPECTED(target.isUndef())) return zv::Val();
		zend_object *object = Z_OBJ_P(target.raw());
		zend_function *fn = (zend_function *) zend_hash_find_ptr_lc(&PT_CE(object->ce, function_table), name);
		if (UNEXPECTED(fn == NULL)) {
			zend_throw_error(NULL, "Call to undefined method %s::%s()", ZSTR_VAL(object->ce->name), ZSTR_VAL(name));
			return zv::Val();
		}
		zval ret;
		zend_call_known_function(fn, object, object->ce, &ret, argc, argv, NULL);
		if (UNEXPECTED(EG(exception))) {
			zval_ptr_dtor(&ret);
			return zv::Val();
		}
		return zv::Val::adopt(ret);
	}

	/* $acceptingType->accepts($this->getDelegate(), $strictTypes) */
	zv::Val isAcceptedBy(zval *acceptingType, bool strictTypes) const
	{
		zv::Val target = getDelegate();
		if (UNEXPECTED(target.isUndef())) return zv::Val();
		zv::Args args{target.raw(), strictTypes};
		return pt_type_op(Z_OBJ_P(acceptingType), PT_OP_ACCEPTS, 2, args);
	}

	/* $otherType->isSuperTypeOf($this->getDelegate()) */
	zv::Val isSubTypeOf(zval *otherType) const { return reversed(otherType, PT_LC("issupertypeof"), NULL); }

	/* $otherType->isSmallerThan($this->getDelegate(), $phpVersion) */
	zv::Val isGreaterThan(zval *otherType, zval *phpVersion) const { return reversed(otherType, PT_LC("issmallerthan"), phpVersion); }

	/* $otherType->isSmallerThanOrEqual($this->getDelegate(), $phpVersion) */
	zv::Val isGreaterThanOrEqual(zval *otherType, zval *phpVersion) const { return reversed(otherType, PT_LC("issmallerthanorequal"), phpVersion); }

	/* $this without an initial type or when the callback kept it, else the
	 * marker over the callback's result unwrapped; UNDEF = pending exception */
	zv::Val traverse(zend_fcall_info *fci, zend_fcall_info_cache *fcc) const { return traverseWith(NULL, fci, fcc); }

	/* the same with $right as the callback's second argument */
	zv::Val traverseSimultaneously(zval *right, zend_fcall_info *fci, zend_fcall_info_cache *fcc) const { return traverseWith(right, fci, fcc); }

	/* $this without an initial type, else the marker over the initial type
	 * generalized */
	zv::Val generalize(zval *precision) const
	{
		zval *initial = initialType();
		if (UNEXPECTED(initial == NULL)) return zv::Val();
		if (Z_TYPE_P(initial) != IS_OBJECT) return thisValue();
		zv::Val generalized = pt_type_call(Z_OBJ_P(initial), PT_LC("generalize"), 1, precision);
		if (UNEXPECTED(generalized.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(generalized.raw()).isObject())) {
			zend_type_error("phpstan_turbo: generalize() must return %s", ptcls::type);
			return zv::Val();
		}
		return withInitialType(generalized.raw());
	}

private:
	zend_object *self;

	zv::Val thisValue() const { return pt_this_value(self); }

	static zv::Val copyOfSlot(zval *p)
	{
		if (UNEXPECTED(p == NULL)) return zv::Val();
		return zv::Val::copyOf(zv::Ref(p));
	}

	void writeSlot(uint32_t index, zval *value) { pt_write_slot(self, index, value); }

	/* $otherType->method($this->getDelegate()[, $phpVersion]) */
	zv::Val reversed(zval *otherType, const char *lcname, size_t len, zval *phpVersion) const
	{
		zv::Val target = getDelegate();
		if (UNEXPECTED(target.isUndef())) return zv::Val();
		zval args[2];
		ZVAL_COPY_VALUE(&args[0], target.raw());
		if (phpVersion != NULL) {
			ZVAL_COPY_VALUE(&args[1], phpVersion);
		}
		return pt_type_call(Z_OBJ_P(otherType), lcname, len, phpVersion != NULL ? 2 : 1, args);
	}

	/* unwrapBare()'s `static function (Type $type, callable $traverse)`: a
	 * marker becomes its unwrapped delegate, an object type stays, anything
	 * else is traversed */
	static void unwrapBareCallback(zval *state0, zval *state1, uint32_t argc, zval *argv, zval *return_value)
	{
		(void) state0;
		(void) state1;
		if (UNEXPECTED(argc != 2 || Z_TYPE(argv[0]) != IS_OBJECT)) {
			zend_throw_error(NULL, "phpstan_turbo: TypeTraverser::map() must call back with a Type and the traverse callable");
			return;
		}
		if (instanceof_function(Z_OBJCE(argv[0]), pt_ce_unresolved_template_argument_type)) {
			zv::Val delegate = UnresolvedTemplateArgumentType(Z_OBJ(argv[0])).getDelegate();
			if (UNEXPECTED(delegate.isUndef())) return;
			zv::Val unwrapped = unwrapBare(delegate.raw());
			if (UNEXPECTED(unwrapped.isUndef())) return;
			unwrapped.intoReturnValue(return_value);
			return;
		}
		zend_long isObject = pt_type_call_trinary(Z_OBJ(argv[0]), PT_LC("isobject"), 0, NULL);
		if (UNEXPECTED(isObject < 0)) return;
		if (isObject == PT_TRI_YES) {
			ZVAL_COPY(return_value, &argv[0]);
			return;
		}
		zval traversed;
		if (UNEXPECTED(!pt_type_traverser_traverse(&traversed, &argv[1], &argv[0]))) return;
		ZVAL_COPY_VALUE(return_value, &traversed);
	}

	/* traverse() / traverseSimultaneously() ($right NULL for the former) */
	zv::Val traverseWith(zval *right, zend_fcall_info *fci, zend_fcall_info_cache *fcc) const
	{
		zval *initial = initialType();
		if (UNEXPECTED(initial == NULL)) return zv::Val();
		if (Z_TYPE_P(initial) != IS_OBJECT) return thisValue();
		zv::Val newInitialType = pt_type_traverse_call(fci, fcc, initial, right);
		if (UNEXPECTED(newInitialType.isUndef())) return zv::Val();
		if (pt_type_same_object(newInitialType.raw(), initial)) return thisValue();
		zv::Val unwrapped = unwrapBare(newInitialType.raw());
		if (UNEXPECTED(unwrapped.isUndef())) return zv::Val();
		if (UNEXPECTED(!zv::Ref(unwrapped.raw()).isObject())) {
			zend_type_error("phpstan_turbo: unwrapBare() must return %s", ptcls::type);
			return zv::Val();
		}
		return withInitialType(unwrapped.raw());
	}
};

} // namespace phpstanturbo

using phpstanturbo::UnresolvedTemplateArgumentType;

bool pt_unresolved_template_argument_type_new(zval *out, zval *site, zval *templateType, zval *initialType)
{
	return pt_val_into(UnresolvedTemplateArgumentType::create(site, templateType, initialType), out);
}

bool pt_unresolved_template_argument_type_is_closure_signature(zval *marker, bool &out)
{
	return UnresolvedTemplateArgumentType(Z_OBJ_P(marker)).hasClosureSite(out);
}

zval *pt_unresolved_template_argument_type_site(zval *marker)
{
	return UnresolvedTemplateArgumentType(Z_OBJ_P(marker)).site();
}

zv::Val pt_unresolved_template_argument_type_get_template_name(zval *marker)
{
	return UnresolvedTemplateArgumentType(Z_OBJ_P(marker)).getTemplateName();
}

zv::Val pt_unresolved_template_argument_type_get_initial_type(zval *marker)
{
	return UnresolvedTemplateArgumentType(Z_OBJ_P(marker)).getInitialType();
}

zv::Val pt_unresolved_template_argument_type_get_delegate(zval *marker)
{
	return UnresolvedTemplateArgumentType(Z_OBJ_P(marker)).getDelegate();
}

zv::Val pt_unresolved_template_argument_type_with_initial_type(zval *marker, zval *initialType)
{
	return UnresolvedTemplateArgumentType(Z_OBJ_P(marker)).withInitialType(initialType);
}

zv::Val pt_unresolved_template_argument_type_unwrap_bare(zval *type)
{
	return UnresolvedTemplateArgumentType::unwrapBare(type);
}

bool pt_unresolved_template_argument_type_is_closure_return(zval *marker, bool &out)
{
	UnresolvedTemplateArgumentType handle(Z_OBJ_P(marker));
	zv::Val name = handle.getTemplateName();
	if (UNEXPECTED(name.isUndef())) return false;
	if (Z_TYPE_P(name.raw()) != IS_STRING || !zend_string_equals_literal(Z_STR_P(name.raw()), "@return")) {
		out = false;
		return true;
	}
	return handle.hasClosureSite(out);
}

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS UnresolvedTemplateArgumentType(Z_OBJ_P(ZEND_THIS))

/* `return $this->getDelegate()->x(...$args)` — the body of every forwarding
 * method, for every arity: the method is the frame's own, the arguments
 * the frame's (counted as the twin counts them, their types checked by the
 * delegate's method as the twin's typed parameters would) */
static void ZEND_FASTCALL utaDelegate(INTERNAL_FUNCTION_PARAMETERS)
{
	const zend_function *fn = EX(func);
	uint32_t argc = ZEND_NUM_ARGS();
	if (UNEXPECTED(argc < fn->common.required_num_args || argc > fn->common.num_args)) {
		zend_wrong_parameters_count_error(fn->common.required_num_args, fn->common.num_args);
		RETURN_THROWS();
	}
	PT_RETURN_VAL(PT_THIS.delegateNamed(fn->common.function_name, argc, argc > 0 ? ZEND_CALL_ARG(execute_data, 1) : NULL));
}

PT_MINIT_REGISTRATION(pt_register_unresolved_template_argument_type)
{

	reg::Class cls("PHPStan\\Type\\Generic\\UnresolvedTemplateArgumentType");
	ptdecl::UnresolvedTemplateArgumentType::declareClass(cls);
	/* the slots must stay in this order (PT_UTA_PROP_*) */
	ptdecl::UnresolvedTemplateArgumentType::declareProperties(cls);

	/* mirrors tryUnion() and tryIntersect() */
	cls.method(delegatingSigs::tryUnion, pt_type_try_null_handler);
	cls.method(delegatingSigs::tryIntersect, pt_type_try_null_handler);

	/* mirrors getStringRefinement() */
	cls.method(delegatingSigs::getStringRefinement, pt_type_null_handler);

	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *site, *templateType, *initialType;
		if (!zp::parse<zp::Obj, zp::Obj, zp::TypeObjOrNull>(execute_data, site, templateType, initialType)) RETURN_THROWS();
		if (UNEXPECTED(!PT_THIS.construct(site, templateType, initialType))) RETURN_THROWS();
	});

	cls.method<&UnresolvedTemplateArgumentType::getSite>(sigs::getSite);
	cls.method<&UnresolvedTemplateArgumentType::getTemplateName>(sigs::getTemplateName);
	cls.method<&UnresolvedTemplateArgumentType::getTemplate>(sigs::getTemplate);
	cls.method<&UnresolvedTemplateArgumentType::getInitialType>(sigs::getInitialType);
	cls.method<&UnresolvedTemplateArgumentType::getDelegate>(sigs::getDelegate);
	cls.method<&UnresolvedTemplateArgumentType::hasClosureSite>(sigs::isClosureSignature);

	cls.method<&UnresolvedTemplateArgumentType::withInitialType, zp::ObjOrNull>(sigs::withInitialType);

	cls.method<&UnresolvedTemplateArgumentType::withSite, zp::Obj, zp::Obj>(sigs::withSite);

	cls.method<&UnresolvedTemplateArgumentType::unwrapBare, zp::Obj>(sigs::unwrapBare);

	cls.method<&UnresolvedTemplateArgumentType::equals, zp::TypeObj>(sigs::equals);

	cls.method<&UnresolvedTemplateArgumentType::describe, zp::Obj>(sigs::describe);

	/* a distinct closure parameter marker answers maybe before delegating */
	cls.method(sigs::accepts, [](INTERNAL_FUNCTION_PARAMETERS) {
		if (ZEND_NUM_ARGS() >= 1 && Z_TYPE_P(ZEND_CALL_ARG(execute_data, 1)) == IS_OBJECT) {
			bool distinct;
			if (UNEXPECTED(!PT_THIS.isDistinctClosureParameter(ZEND_CALL_ARG(execute_data, 1), distinct))) RETURN_THROWS();
			if (distinct) {
				if (UNEXPECTED(!pt_accepts_result_singleton(return_value, PT_TRI_MAYBE))) RETURN_THROWS();
				return;
			}
		}
		utaDelegate(INTERNAL_FUNCTION_PARAM_PASSTHRU);
	});
	/* for a distinct closure parameter, no when the delegates share no value
	 * (TypeCombinator::intersect() gives a NeverType) and maybe otherwise;
	 * else the delegate's answer */
	cls.method(sigs::isSuperTypeOf, [](INTERNAL_FUNCTION_PARAMETERS) {
		if (ZEND_NUM_ARGS() >= 1 && Z_TYPE_P(ZEND_CALL_ARG(execute_data, 1)) == IS_OBJECT) {
			zval *type = ZEND_CALL_ARG(execute_data, 1);
			bool distinct;
			if (UNEXPECTED(!PT_THIS.isDistinctClosureParameter(type, distinct))) RETURN_THROWS();
			if (distinct) {
				zv::Val delegate = PT_THIS.getDelegate();
				if (UNEXPECTED(delegate.isUndef())) RETURN_THROWS();
				zv::Val otherDelegate = UnresolvedTemplateArgumentType(Z_OBJ_P(type)).getDelegate();
				if (UNEXPECTED(otherDelegate.isUndef())) RETURN_THROWS();
				zval argv[2];
				ZVAL_COPY_VALUE(&argv[0], delegate.raw());
				ZVAL_COPY_VALUE(&argv[1], otherDelegate.raw());
				zv::Val intersection = pt_type_combinator_call(PT_LC("intersect"), 2, argv);
				if (UNEXPECTED(intersection.isUndef())) RETURN_THROWS();
				bool never = Z_TYPE_P(intersection.raw()) == IS_OBJECT && instanceof_function(Z_OBJCE_P(intersection.raw()), pt_ce_never_type);
				if (UNEXPECTED(!pt_is_super_type_of_result_singleton(return_value, never ? PT_TRI_NO : PT_TRI_MAYBE))) RETURN_THROWS();
				return;
			}
		}
		utaDelegate(INTERNAL_FUNCTION_PARAM_PASSTHRU);
	});

	cls.method<&UnresolvedTemplateArgumentType::isAcceptedBy, zp::Obj, zp::Bool>(sigs::isAcceptedBy);

	cls.method<&UnresolvedTemplateArgumentType::isSubTypeOf, zp::Obj>(sigs::isSubTypeOf);

	cls.method<&UnresolvedTemplateArgumentType::isGreaterThan, zp::Obj, zp::Obj>(sigs::isGreaterThan);

	cls.method<&UnresolvedTemplateArgumentType::isGreaterThanOrEqual, zp::Obj, zp::Obj>(sigs::isGreaterThanOrEqual);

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

	cls.method<&UnresolvedTemplateArgumentType::generalize, zp::Obj>(sigs::generalize);

	cls.method(delegatingSigs::tryRemove, utaDelegate);
	cls.method(delegatingSigs::toCoercedArgumentType, utaDelegate);
	cls.method(sigs::hasTemplateOrLateResolvableType, utaDelegate);
	cls.method(sigs::hasUnresolvedTemplateArgumentType, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		RETURN_TRUE;
	});
	cls.method(sigs::toPhpDocNode, utaDelegate);
	cls.method(delegatingSigs::toNativePhpTypeNode, utaDelegate);
	cls.method(sigs::getReferencedClasses, utaDelegate);
	cls.op(PT_OP_GET_REFERENCED_CLASSES, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_GET_REFERENCED_CLASSES, argc, argv); });
	cls.method(delegatingSigs::getObjectClassNames, utaDelegate);
	cls.method(delegatingSigs::getObjectClassReflections, utaDelegate);
	cls.op(PT_OP_GET_OBJECT_CLASS_REFLECTIONS, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_GET_OBJECT_CLASS_REFLECTIONS, argc, argv); });
	cls.method(delegatingSigs::getClassStringType, utaDelegate);
	cls.method(delegatingSigs::getClassStringObjectType, utaDelegate);
	cls.method(delegatingSigs::getObjectTypeOrClassStringObjectType, utaDelegate);
	cls.method(delegatingSigs::isObject, utaDelegate);
	cls.method(delegatingSigs::isEnum, utaDelegate);
	cls.method(delegatingSigs::getArrays, utaDelegate);
	cls.method(delegatingSigs::getConstantArrays, utaDelegate);
	cls.method(delegatingSigs::getConstantStrings, utaDelegate);
	cls.method(delegatingSigs::canAccessProperties, utaDelegate);
	cls.method(delegatingSigs::hasProperty, utaDelegate);
	cls.method(delegatingSigs::getProperty, utaDelegate);
	cls.method(delegatingSigs::getUnresolvedPropertyPrototype, utaDelegate);
	cls.method(delegatingSigs::hasInstanceProperty, utaDelegate);
	cls.op(PT_OP_HAS_INSTANCE_PROPERTY, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_HAS_INSTANCE_PROPERTY, argc, argv); });
	cls.method(delegatingSigs::getInstanceProperty, utaDelegate);
	cls.method(delegatingSigs::getUnresolvedInstancePropertyPrototype, utaDelegate);
	cls.op(PT_OP_GET_UNRESOLVED_INSTANCE_PROPERTY_PROTOTYPE, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_GET_UNRESOLVED_INSTANCE_PROPERTY_PROTOTYPE, argc, argv); });
	cls.method(delegatingSigs::hasStaticProperty, utaDelegate);
	cls.method(delegatingSigs::getStaticProperty, utaDelegate);
	cls.method(delegatingSigs::getUnresolvedStaticPropertyPrototype, utaDelegate);
	cls.method(delegatingSigs::canCallMethods, utaDelegate);
	cls.method(delegatingSigs::hasMethod, utaDelegate);
	cls.op(PT_OP_HAS_METHOD, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_HAS_METHOD, argc, argv); });
	cls.method(delegatingSigs::getMethod, utaDelegate);
	cls.method(delegatingSigs::getUnresolvedMethodPrototype, utaDelegate);
	cls.op(PT_OP_GET_UNRESOLVED_METHOD_PROTOTYPE, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_GET_UNRESOLVED_METHOD_PROTOTYPE, argc, argv); });
	cls.method(delegatingSigs::canAccessConstants, utaDelegate);
	cls.method(delegatingSigs::hasConstant, utaDelegate);
	cls.method(delegatingSigs::getConstant, utaDelegate);
	cls.method(delegatingSigs::isIterable, utaDelegate);
	cls.method(delegatingSigs::isIterableAtLeastOnce, utaDelegate);
	cls.method(delegatingSigs::getArraySize, utaDelegate);
	cls.method(delegatingSigs::getIterableKeyType, utaDelegate);
	cls.method(delegatingSigs::getFirstIterableKeyType, utaDelegate);
	cls.method(delegatingSigs::getLastIterableKeyType, utaDelegate);
	cls.method(delegatingSigs::getIterableValueType, utaDelegate);
	cls.method(delegatingSigs::getFirstIterableValueType, utaDelegate);
	cls.method(delegatingSigs::getLastIterableValueType, utaDelegate);
	cls.method(delegatingSigs::isArray, utaDelegate);
	cls.method(delegatingSigs::isConstantArray, utaDelegate);
	cls.method(delegatingSigs::isOversizedArray, utaDelegate);
	cls.method(delegatingSigs::isList, utaDelegate);
	cls.method(delegatingSigs::isOffsetAccessible, utaDelegate);
	cls.method(delegatingSigs::isOffsetAccessLegal, utaDelegate);
	cls.method(delegatingSigs::hasOffsetValueType, utaDelegate);
	cls.op(PT_OP_HAS_OFFSET_VALUE_TYPE, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_HAS_OFFSET_VALUE_TYPE, argc, argv); });
	cls.method(delegatingSigs::getOffsetValueType, utaDelegate);
	cls.op(PT_OP_GET_OFFSET_VALUE_TYPE, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_GET_OFFSET_VALUE_TYPE, argc, argv); });
	cls.method(delegatingSigs::setOffsetValueType, utaDelegate);
	cls.method(delegatingSigs::setExistingOffsetValueType, utaDelegate);
	cls.method(delegatingSigs::unsetOffset, utaDelegate);
	cls.method(delegatingSigs::getKeysArrayFiltered, utaDelegate);
	cls.method(delegatingSigs::getKeysArray, utaDelegate);
	cls.method(delegatingSigs::getValuesArray, utaDelegate);
	cls.method(delegatingSigs::chunkArray, utaDelegate);
	cls.method(delegatingSigs::fillKeysArray, utaDelegate);
	cls.method(delegatingSigs::flipArray, utaDelegate);
	cls.method(delegatingSigs::intersectKeyArray, utaDelegate);
	cls.method(delegatingSigs::popArray, utaDelegate);
	cls.method(delegatingSigs::reverseArray, utaDelegate);
	cls.method(delegatingSigs::searchArray, utaDelegate);
	cls.method(delegatingSigs::shiftArray, utaDelegate);
	cls.method(delegatingSigs::shuffleArray, utaDelegate);
	cls.method(delegatingSigs::sliceArray, utaDelegate);
	cls.method(delegatingSigs::spliceArray, utaDelegate);
	cls.method(delegatingSigs::truncateListToSize, utaDelegate);
	cls.method(delegatingSigs::makeListMaybe, utaDelegate);
	cls.method(delegatingSigs::mapValueType, utaDelegate);
	cls.method(delegatingSigs::mapKeyType, utaDelegate);
	cls.method(delegatingSigs::makeAllArrayKeysOptional, utaDelegate);
	cls.method(delegatingSigs::changeKeyCaseArray, utaDelegate);
	cls.method(delegatingSigs::filterArrayRemovingFalsey, utaDelegate);
	cls.method(delegatingSigs::getEnumCases, utaDelegate);
	cls.method(delegatingSigs::getEnumCaseObject, utaDelegate);
	cls.op(PT_OP_GET_ENUM_CASE_OBJECT, PT_OP_LAMBDA { return UnresolvedTemplateArgumentType(self).delegateOp(PT_OP_GET_ENUM_CASE_OBJECT, argc, argv); });
	cls.method(delegatingSigs::getFiniteTypes, utaDelegate);
	cls.method(delegatingSigs::arithmeticPower, utaDelegate);
	cls.method(delegatingSigs::isCallable, utaDelegate);
	cls.method(delegatingSigs::getCallableParametersAcceptors, utaDelegate);
	cls.method(delegatingSigs::isCloneable, utaDelegate);
	cls.method(delegatingSigs::toBoolean, utaDelegate);
	cls.method(delegatingSigs::toValueSet, utaDelegate);
	cls.method(delegatingSigs::toNumber, utaDelegate);
	cls.method(delegatingSigs::toBitwiseNotType, utaDelegate);
	cls.method(delegatingSigs::toGetClassResultType, utaDelegate);
	cls.method(delegatingSigs::toClassConstantType, utaDelegate);
	cls.method(delegatingSigs::toObjectTypeForInstanceofCheck, utaDelegate);
	cls.method(delegatingSigs::toObjectTypeForIsACheck, utaDelegate);
	cls.method(delegatingSigs::toInteger, utaDelegate);
	cls.method(delegatingSigs::toFloat, utaDelegate);
	cls.method(delegatingSigs::toString, utaDelegate);
	cls.method(delegatingSigs::toArray, utaDelegate);
	cls.method(delegatingSigs::toArrayKey, utaDelegate);
	cls.method(delegatingSigs::isSmallerThan, utaDelegate);
	cls.method(delegatingSigs::isSmallerThanOrEqual, utaDelegate);
	cls.method(delegatingSigs::isConstantValue, utaDelegate);
	cls.method(delegatingSigs::isConstantScalarValue, utaDelegate);
	cls.method(delegatingSigs::getConstantScalarTypes, utaDelegate);
	cls.method(delegatingSigs::getConstantScalarValues, utaDelegate);
	/* mirrors getKindMask() */
	cls.method(sigs::getKindMask, pt_type_kind_mask_handler<PT_KIND_ALL>);
	cls.op(PT_OP_GET_KIND_MASK, PT_OP_LAMBDA { return zv::Val::integer(PT_KIND_ALL); });
	cls.method(delegatingSigs::isNull, utaDelegate);
	cls.method(delegatingSigs::isTrue, utaDelegate);
	cls.method(delegatingSigs::isFalse, utaDelegate);
	cls.method(delegatingSigs::isBoolean, utaDelegate);
	cls.method(delegatingSigs::isFloat, utaDelegate);
	cls.method(delegatingSigs::isInteger, utaDelegate);
	cls.method(delegatingSigs::isString, utaDelegate);
	cls.method(delegatingSigs::isNumericString, utaDelegate);
	cls.method(delegatingSigs::isDecimalIntegerString, utaDelegate);
	cls.method(delegatingSigs::isNonEmptyString, utaDelegate);
	cls.method(delegatingSigs::isNonFalsyString, utaDelegate);
	cls.method(delegatingSigs::isLiteralString, utaDelegate);
	cls.method(delegatingSigs::isLowercaseString, utaDelegate);
	cls.method(delegatingSigs::isUppercaseString, utaDelegate);
	cls.method(delegatingSigs::isClassString, utaDelegate);
	cls.method(delegatingSigs::isVoid, utaDelegate);
	cls.method(delegatingSigs::isScalar, utaDelegate);
	cls.method(sigs::looseCompare, utaDelegate);
	cls.method(delegatingSigs::getSmallerType, utaDelegate);
	cls.method(delegatingSigs::getSmallerOrEqualType, utaDelegate);
	cls.method(delegatingSigs::getGreaterType, utaDelegate);
	cls.method(delegatingSigs::getGreaterOrEqualType, utaDelegate);
	cls.method(delegatingSigs::getTemplateType, utaDelegate);
	cls.method(delegatingSigs::inferTemplateTypes, utaDelegate);
	cls.method(sigs::getReferencedTemplateTypes, utaDelegate);
	cls.method(delegatingSigs::toAbsoluteNumber, utaDelegate);

	pt_type_trait_operator(cls);
	cls.shadow(&pt_ce_unresolved_template_argument_type);
}

/* }}} */
