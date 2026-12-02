/*
 * PHPStanTurbo\ErrorType — native implementation of PHPStan\Type\ErrorType.
 *
 * Declared as PHPStan\Type\ErrorType itself at activation: not final
 * (CircularTypeAliasErrorType and AbsorbedTemplateArgumentType extend it,
 * natively; a PHP subclass may too), extending the native MixedType. The
 * twin's state is the promoted `private ?string $reason`, in the slot
 * following MixedType's two; its constructor calls parent::__construct(),
 * which goes to MixedType's constructor body directly.
 *
 * `self` in the twin (recreate(), equals()) is ErrorType itself, never
 * `static` — the native bodies hold the class entry the same way. The one
 * `parent::` call (describe()) goes to MixedType's native body run on the
 * object, so a subclass overriding describeSubtractedType() is still
 * honoured inside it.
 */

#include "TypeTraits.h"
#include "generated/ErrorType.h"

namespace slots = ptdecl::ErrorType::slot;
namespace sigs = ptdecl::ErrorType::sig;

zend_class_entry *pt_ce_error_type = nullptr;

static void ZEND_FASTCALL etRecreate(INTERNAL_FUNCTION_PARAMETERS);

namespace phpstanturbo {

/* Mirrors PHPStan\Type\ErrorType. State lives in the PHP object's $reason
 * (its own) and MixedType's slots. */
class ErrorType
{
public:
	explicit ErrorType(zend_object *self) : self(self) {}

	/* __construct(private ?string $reason = null, ?Type $witnessType = null)
	 * { parent::__construct(witnessType: $witnessType); }: the promoted
	 * property first (as the engine assigns it), then MixedType's
	 * constructor body; both borrowed, NULL for null */
	void construct(zend_string *reason, zval *witnessType = NULL)
	{
		zval *reasonSlot = OBJ_PROP_NUM(self, slots::reason);
		/* the slot is overwritten in place: a repeated __construct() call
		 * would otherwise leak the first value */
		zval previous;
		ZVAL_COPY_VALUE(&previous, reasonSlot);
		if (reason == NULL) {
			ZVAL_NULL(reasonSlot);
		} else {
			ZVAL_STR_COPY(reasonSlot, reason);
		}
		Z_PROP_FLAG_P(reasonSlot) = 0; /* no longer IS_PROP_UNINIT */
		if (Z_TYPE(previous) != IS_UNDEF) {
			zval_ptr_dtor(&previous);
		}
		pt_mixed_type_construct(self, false, NULL, witnessType);
	}

	/* new ErrorType() / new self() — exactly the class, as the twin's sites
	 * spell it; UNDEF = pending exception */
	static zv::Val create(zend_string *reason = NULL, zval *witnessType = NULL)
	{
		zval object;
		if (UNEXPECTED(object_init_ex(&object, pt_ce_error_type) != SUCCESS)) return zv::Val();
		ErrorType(Z_OBJ(object)).construct(reason, witnessType);
		return zv::Val::adopt(object);
	}

	/* $this->reason (borrowed, IS_NULL or IS_STRING); NULL with an Error
	 * pending when the constructor never ran
	 * (ReflectionClass::newInstanceWithoutConstructor()) — the twin's
	 * typed-property read raises the same */
	[[nodiscard]] zval *reason() const
	{
		zval *slot = OBJ_PROP_NUM(self, slots::reason);
		if (UNEXPECTED(Z_TYPE_P(slot) == IS_UNDEF)) {
			zend_throw_error(NULL, "Typed property %s::$reason must not be accessed before initialization", ZSTR_VAL(pt_ce_error_type->name));
			return NULL;
		}
		return slot;
	}

	/* $level->handle(): parent::describe($level) for the type-only and
	 * value levels, '*ERROR*' . $this->describeWitnessType($level) for the
	 * precise level and (no cache callback given) the cache level; UNDEF =
	 * pending exception */
	zv::Val describe(zval *level) const
	{
		pt_verbosity_case which;
		if (UNEXPECTED(!pt_type_verbosity_case(level, which))) return zv::Val();
		if (which == PT_VERBOSITY_TYPE_ONLY || which == PT_VERBOSITY_VALUE) return pt_mixed_type_describe(self, level);
		zval *witness = pt_mixed_type_witness(self);
		if (UNEXPECTED(witness == NULL)) return zv::Val();
		if (Z_TYPE_P(witness) == IS_NULL) return zv::Val::string("*ERROR*", sizeof("*ERROR*") - 1);
		/* sprintf('+(%s)', ...) for a UnionType witness, sprintf('+%s', ...) otherwise */
		zv::Val witnessDescription = pt_type_call(Z_OBJ_P(witness), PT_LC("describe"), 1, level);
		if (UNEXPECTED(witnessDescription.isUndef() || !zv::Ref(witnessDescription.raw()).isString())) {
			if (!EG(exception)) zend_type_error("phpstan_turbo: describe() must return string");
			return zv::Val();
		}
		bool parenthesized = instanceof_function(Z_OBJCE_P(witness), pt_ce_union_type);
		smart_str description = {NULL, 0};
		smart_str_appendl(&description, parenthesized ? "*ERROR*+(" : "*ERROR*+", parenthesized ? 9 : 8);
		smart_str_append(&description, zv::Ref(witnessDescription.raw()).asString());
		if (parenthesized) smart_str_appendc(&description, ')');
		smart_str_0(&description);
		zval result;
		ZVAL_STR(&result, description.s);
		return zv::Val::adopt(result);
	}

	/* new ErrorType() */
	static zv::Val getIterableKeyType() { return create(); }

	/* new ErrorType() */
	static zv::Val getIterableValueType() { return create(); }

	/* $this->recreate(false, null, $witnessType !== null ?
	 * TypeCombinator::remove($witnessType, $type) : null); UNDEF = pending
	 * exception */
	zv::Val subtract(zval *type) const
	{
		zval *witness = pt_mixed_type_witness(self);
		if (UNEXPECTED(witness == NULL)) return zv::Val();
		zv::Val remainingWitness;
		if (Z_TYPE_P(witness) != IS_NULL) {
			remainingWitness = pt_type_combinator_remove(witness, type);
			if (UNEXPECTED(remainingWitness.isUndef())) return zv::Val();
		}
		zval *remaining = remainingWitness.isUndef() ? NULL : remainingWitness.raw();
		if (EXPECTED(pt_type_method_is(self, PT_LC("recreate"), etRecreate))) return recreate(remaining);
		zval args[3];
		ZVAL_FALSE(&args[0]);
		ZVAL_NULL(&args[1]);
		if (remaining == NULL) ZVAL_NULL(&args[2]); else ZVAL_COPY_VALUE(&args[2], remaining);
		return pt_type_call(self, PT_LC("recreate"), 3, args);
	}

	/* $type instanceof self, with equal witnesses (both null or equals());
	 * false with an exception pending */
	[[nodiscard]] bool equals(zval *type, bool &out) const
	{
		out = false;
		if (!instanceof_function(Z_OBJCE_P(type), pt_ce_error_type)) return true;
		return pt_mixed_type_witness_equals(self, type, out);
	}

	/* protected recreate(): new self($this->reason, $witnessType) (an error
	 * has nothing subtracted and is not an explicit mixed); UNDEF = pending
	 * exception */
	zv::Val recreate(zval *witnessType) const
	{
		zval *reasonSlot = reason();
		if (UNEXPECTED(reasonSlot == NULL)) return zv::Val();
		return create(Z_TYPE_P(reasonSlot) == IS_NULL ? NULL : Z_STR_P(reasonSlot), witnessType);
	}

private:
	zend_object *self;
};

} // namespace phpstanturbo

using phpstanturbo::ErrorType;

bool pt_error_type_new(zval *out, zend_string *reason)
{
	return pt_val_into(ErrorType::create(reason), out);
}

void pt_error_type_construct(zend_object *self, zend_string *reason)
{
	ErrorType(self).construct(reason);
}

static void ZEND_FASTCALL etRecreate(INTERNAL_FUNCTION_PARAMETERS)
{
	bool isExplicitMixed;
	zval *subtractedType, *witnessType;
	if (!zp::parse<zp::Bool, zp::TypeObjOrNull, zp::TypeObjOrNull>(execute_data, isExplicitMixed, subtractedType, witnessType)) RETURN_THROWS();
	PT_RETURN_VAL(ErrorType(Z_OBJ_P(ZEND_THIS)).recreate(witnessType));
}

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS ErrorType(Z_OBJ_P(ZEND_THIS))

/* new ErrorType() — the bodies getIterableKeyType() and
 * getIterableValueType() share (one handler per arity; each method is
 * still declared exactly once, at its registration line) */
static void ZEND_FASTCALL etError0(INTERNAL_FUNCTION_PARAMETERS)
{
	ZEND_PARSE_PARAMETERS_NONE();
	PT_RETURN_VAL(ErrorType::create());
}

PT_MINIT_REGISTRATION(pt_register_error_type)
{
	reg::Class cls("PHPStan\\Type\\ErrorType");
	ptdecl::ErrorType::declareClass(cls);
	/* "reason" is the class's only declared property, in the slot after the
	 * parent's two (slots::reason) */
	ptdecl::ErrorType::declareProperties(cls);

	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		zend_string *reason = NULL;
		zval *witnessType = NULL;
		if (!zp::parse<zp::Opt<zp::StrOrNull>, zp::Opt<zp::TypeObjOrNull>>(execute_data, reason, witnessType)) RETURN_THROWS();
		PT_THIS.construct(reason, witnessType);
	});

	cls.method(sigs::getReason, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		zval *reason = PT_THIS.reason();
		if (UNEXPECTED(reason == NULL)) RETURN_THROWS();
		RETURN_COPY(reason);
	});

	cls.method<&ErrorType::describe, zp::Obj>(sigs::describe);
	cls.op<PT_OP_DESCRIBE, &ErrorType::describe>();

	cls.method(sigs::getIterableKeyType, etError0);
	cls.op(PT_OP_GET_ITERABLE_KEY_TYPE, PT_OP_LAMBDA { return ErrorType::create(); });
	cls.method(sigs::getIterableValueType, etError0);
	cls.op(PT_OP_GET_ITERABLE_VALUE_TYPE, PT_OP_LAMBDA { return ErrorType::create(); });

	cls.method(sigs::subtract, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::TypeObj>(execute_data, type)) RETURN_THROWS();
		PT_RETURN_VAL(PT_THIS.subtract(type));
	});

	cls.method(sigs::equals, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *type;
		if (!zp::parse<zp::TypeObj>(execute_data, type)) RETURN_THROWS();
		bool result;
		if (UNEXPECTED(!PT_THIS.equals(type, result))) RETURN_THROWS();
		RETURN_BOOL(result);
	});
	cls.op(PT_OP_EQUALS, PT_OP_LAMBDA {
		bool result;
		if (UNEXPECTED(!ErrorType(self).equals(argv, result))) return zv::Val();
		return zv::Val::boolean(result);
	});

	cls.method(sigs::recreate, etRecreate);

	cls.method(sigs::toNativePhpTypeNode, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *position;
		if (!zp::parse<zp::Obj>(execute_data, position)) RETURN_THROWS();
		/* null */
		RETURN_NULL();
	});

	cls.shadow(&pt_ce_error_type);
}

/* }}} */
