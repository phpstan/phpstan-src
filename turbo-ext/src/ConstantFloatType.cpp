/*
 * PHPStanTurbo\ConstantFloatType — native implementation of
 * PHPStan\Type\Constant\ConstantFloatType.
 *
 * Declared as PHPStan\Type\Constant\ConstantFloatType itself at
 * activation: not final, extending the native FloatType (declared first —
 * Shadow.cpp materialises a parent plan before its child) and implementing
 * PHPStan\Type\ConstantScalarType. State is the twin's `private float
 * $value`, a declared typed property slot (IS_PROP_UNINIT until the
 * constructor writes it), so the std object handlers do GC/clone.
 *
 * The class body's methods live here; the two traits
 * (ConstantScalarTypeTrait, ConstantNumericComparisonTypeTrait) come from
 * the shared registrars in TypeTraits.cpp, run after the class's own
 * methods so the class body's isSuperTypeOf(), equals() and toBoolean()
 * win. Everything else is inherited from FloatType.
 *
 * Float conversions the twin leaves to PHP — the (string) cast under the
 * `precision` ini and under precision -1, the (int) cast with its
 * out-of-range diagnostics — go through the engine's own routines so the
 * outcome is the twin's.
 */

#include "TypeTraits.h"
#include "generated/ConstantFloatType.h"

namespace slots = ptdecl::ConstantFloatType::slot;
namespace sigs = ptdecl::ConstantFloatType::sig;

#include <cmath>
#include <cstring>

zend_class_entry *pt_ce_constant_float_type = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Constant\ConstantFloatType. State lives in the PHP
 * object's $value. */
class ConstantFloatType
{
public:
	explicit ConstantFloatType(zend_object *self) : self(self) {}

	/* __construct(private float $value): initializes the typed slot;
	 * parent::__construct() is FloatType's empty constructor */
	void construct(double value)
	{
		zval *slot = OBJ_PROP_NUM(self, slots::value);
		ZVAL_DOUBLE(slot, value);
		Z_PROP_FLAG_P(slot) = 0; /* no longer IS_PROP_UNINIT */
	}

	/* new ConstantFloatType($value); UNDEF = pending exception */
	static zv::Val create(double value)
	{
		zval object;
		if (UNEXPECTED(object_init_ex(&object, pt_ce_constant_float_type) != SUCCESS)) return zv::Val();
		ConstantFloatType(Z_OBJ(object)).construct(value);
		return zv::Val::adopt(object);
	}

	/* $this->value; false with an Error pending when the constructor never
	 * ran (ReflectionClass::newInstanceWithoutConstructor()) — the twin's
	 * typed-property read raises the same */
	[[nodiscard]] bool value(double &out) const
	{
		zval *slot = OBJ_PROP_NUM(self, slots::value);
		if (UNEXPECTED(Z_TYPE_P(slot) != IS_DOUBLE)) {
			zend_throw_error(NULL, "Typed property %s::$value must not be accessed before initialization", ZSTR_VAL(pt_ce_constant_float_type->name));
			return false;
		}
		out = Z_DVAL_P(slot);
		return true;
	}

	bool getValue(double &out) const { return value(out); }

	/* NAN alone, or the point of the value; UNDEF = pending exception */
	zv::Val toNumberSet() const
	{
		double v;
		if (UNEXPECTED(!value(v))) return zv::Val();
		NumberSetData data;
		if (std::isnan(v)) {
			data.nan = true;
		} else {
			data.floatIntervals.push_back({v, v});
		}
		return pt_number_set_new(data);
	}

	/* $type instanceof self && ($this->value === $type->value || both NAN)
	 * — the private slot declared here, read directly on a subclass too;
	 * false = pending exception */
	[[nodiscard]] bool equals(zval *type, bool &out) const
	{
		if (!instanceof_function(Z_OBJCE_P(type), pt_ce_constant_float_type)) {
			out = false;
			return true;
		}
		double v = 0.0, typeValue = 0.0;
		if (UNEXPECTED(!value(v) || !ConstantFloatType(Z_OBJ_P(type)).value(typeValue))) return false;
		out = v == typeValue || (std::isnan(v) && std::isnan(typeValue));
		return true;
	}

	/* yes/no by equals() for a ConstantFloatType, no for a FloatRangeType
	 * without the value and maybe with it, maybe for any other FloatType,
	 * the CompoundType callback, no otherwise; UNDEF = pending exception */
	zv::Val isSuperTypeOf(zval *type) const
	{
		zval selfZv;
		ZVAL_OBJ(&selfZv, self);

		if (instanceof_function(Z_OBJCE_P(type), pt_ce_constant_float_type)) {
			/* $this->equals($type) — through the object's class, which a
			 * PHP subclass may override */
			bool equal;
			if (EXPECTED(self->ce == pt_ce_constant_float_type)) {
				if (UNEXPECTED(!equals(type, equal))) return zv::Val();
			} else {
				zv::Val result = pt_type_op(self, PT_OP_EQUALS, 1, type);
				if (UNEXPECTED(result.isUndef())) return zv::Val();
				equal = zend_is_true(result.raw());
			}
			return pt_type_is_super_type_of_result(equal ? PT_TRI_YES : PT_TRI_NO);
		}

		if (instanceof_function(Z_OBJCE_P(type), pt_ce_float_range_type)) {
			/* $type->isSuperTypeOf($this)->no() */
			zv::Val result = pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUPER_TYPE_OF, 1, &selfZv);
			if (UNEXPECTED(result.isUndef())) return zv::Val();
			zend_long contains = pt_type_result_trinary(result.raw());
			if (UNEXPECTED(contains == -1)) return zv::Val();
			return pt_type_is_super_type_of_result(contains == PT_TRI_NO ? PT_TRI_NO : PT_TRI_MAYBE);
		}

		/* $type instanceof parent */
		if (instanceof_function(Z_OBJCE_P(type), pt_ce_float_type)) return pt_type_is_super_type_of_result(PT_TRI_MAYBE);

		bool compound;
		if (UNEXPECTED(!pt_type_instanceof(type, PT_CLASS_COMPOUND_TYPE, compound))) return zv::Val();
		if (compound) return pt_type_op(Z_OBJ_P(type), PT_OP_IS_SUB_TYPE_OF, 1, &selfZv);

		return pt_type_is_super_type_of_result(PT_TRI_NO);
	}

	/* (string) $value under ini precision -1 ('NAN' for a NAN), with '.0'
	 * appended when finite and the result carries no '.' — the shortest
	 * round-trip form zend_double_to_str() produces under that ini value:
	 * its negative ndigit selects zend_gcvt()'s mode-0 conversion */
	static zv::Val castFloatToString(double value)
	{
		if (std::isnan(value)) return zv::Val::string("NAN", 3);
		char buf[ZEND_DOUBLE_MAX_LENGTH];
		zend_gcvt(value, -1, '.', 'E', buf);
		size_t len = strlen(buf);
		if (std::isfinite(value) && memchr(buf, '.', len) == NULL) {
			memcpy(buf + len, ".0", 3);
			len += 2;
		}
		return zv::Val::string(buf, len);
	}

	/* $level->handle(static fn () => 'float', fn () => $this->castFloatToString($this->value)):
	 * 'float' for the type-only level, the value for every other one (the
	 * precise and cache callbacks are not given, so handle() falls through
	 * to the value callback); UNDEF = pending exception */
	zv::Val describe(zval *level) const
	{
		zv::Val typeOnly = pt_type_call(Z_OBJ_P(level), PT_LC("istypeonly"), 0, NULL);
		if (UNEXPECTED(typeOnly.isUndef())) return zv::Val();
		if (zend_is_true(typeOnly.raw())) return zv::Val::string("float", 5);
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return zv::Val();
		return castFloatToString(v);
	}

	/* new UnionType([new ConstantStringType('0'), new ConstantStringType('-0')])
	 * for 0.0 (and -0.0, which === 0.0), new ConstantStringType('NAN') for a
	 * NAN, which PHP 8.5's zend_double_to_str() would convert with a warning,
	 * new ConstantStringType((string) $this->value) otherwise — the cast under
	 * the current `precision` ini */
	zv::Val toString() const
	{
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return zv::Val();
		if (v == 0.0) {
			zv::Val zero = pt_type_new_constant_string("0", 1);
			if (UNEXPECTED(zero.isUndef())) return zv::Val();
			zv::Val negativeZero = pt_type_new_constant_string("-0", 2);
			if (UNEXPECTED(negativeZero.isUndef())) return zv::Val();
			zv::Arr types = zv::Arr::create(2);
			types.push(std::move(zero));
			types.push(std::move(negativeZero));
			return pt_type_new_union(std::move(types));
		}
		if (std::isnan(v)) return pt_type_new_constant_string("NAN", 3);
		zend_string *str = zend_double_to_str(v);
		zv::Val result = pt_type_new_constant_string(ZSTR_VAL(str), ZSTR_LEN(str));
		zend_string_release(str);
		return result;
	}

	/* new ConstantBooleanType($this->value !== 0.0) — false for both zeros,
	 * true for NAN */
	zv::Val toBoolean() const
	{
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return zv::Val();
		zval created;
		if (UNEXPECTED(!pt_constant_boolean_type_new(&created, v != 0.0))) return zv::Val();
		return zv::Val::adopt(created);
	}

	/* new ConstantIntegerType($this->toIntegerValue()) */
	zv::Val toInteger() const
	{
		zend_long v;
		if (UNEXPECTED(!integerValue(v))) return zv::Val();
		return pt_type_new_constant_integer(v);
	}

	/* new ConstantIntegerType(~ $this->toIntegerValue()) */
	zv::Val toBitwiseNotType() const
	{
		zend_long v;
		if (UNEXPECTED(!integerValue(v))) return zv::Val();
		return pt_type_new_constant_integer(~v);
	}

	/* new self(abs($this->value)) */
	zv::Val toAbsoluteNumber() const
	{
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return zv::Val();
		return create(std::fabs(v));
	}

	/* new ConstantIntegerType($this->toIntegerValue()) */
	zv::Val toArrayKey() const { return toInteger(); }

	/* [] for a NAN, [$this] otherwise */
	zv::Val getFiniteTypes() const
	{
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return zv::Val();
		if (std::isnan(v)) return zv::Val(zv::Arr::empty());
		zv::Arr types = zv::Arr::create(1);
		zval selfZv;
		ZVAL_OBJ(&selfZv, self);
		types.push(zv::Ref(&selfZv));
		return zv::Val(std::move(types));
	}

	/* new FloatType() */
	static zv::Val generalize()
	{
		return pt_val_of<pt_float_type_new>();
	}

	/* new GenericTypeNode(new IdentifierTypeNode('float'), [new
	 * IdentifierTypeNode('min'), new IdentifierTypeNode('min')]) for -INF,
	 * new ConstTypeNode(new ConstExprFloatNode($this->castFloatToString($this->value)))
	 * otherwise; UNDEF = pending exception */
	zv::Val toPhpDocNode() const
	{
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return zv::Val();
		if (v == -HUGE_VAL) {
			zv::Val floatName = zv::Val::string("float", 5);
			zv::Val floatNode = pt_type_new(PT_CLASS_IDENTIFIER_TYPE_NODE, 1, floatName.raw());
			if (UNEXPECTED(floatNode.isUndef())) return zv::Val();
			zv::Arr genericTypes = zv::Arr::create(2);
			for (int i = 0; i < 2; i++) {
				zv::Val minName = zv::Val::string("min", 3);
				zv::Val minNode = pt_type_new(PT_CLASS_IDENTIFIER_TYPE_NODE, 1, minName.raw());
				if (UNEXPECTED(minNode.isUndef())) return zv::Val();
				genericTypes.push(std::move(minNode));
			}
			zv::Args args{floatNode.raw(), genericTypes.raw()};
			return pt_type_new(PT_CLASS_GENERIC_TYPE_NODE, 2, args);
		}
		zv::Val str = castFloatToString(v);
		zv::Val constExpr = pt_type_new(PT_CLASS_CONST_EXPR_FLOAT_NODE, 1, str.raw());
		if (UNEXPECTED(constExpr.isUndef())) return zv::Val();
		return pt_type_new(PT_CLASS_CONST_TYPE_NODE, 1, constExpr.raw());
	}

private:
	zend_object *self;

	/* (int) $this->value — the engine's cast, with the diagnostics it
	 * raises for a NAN, an infinity or an out-of-range value; false =
	 * pending exception */
	/* $this->toIntegerValue(): 0 for NAN and the infinities, the engine's
	 * (int) cast with its out-of-range diagnostics for any other float */
	bool integerValue(zend_long &out) const
	{
		double v = 0.0;
		if (UNEXPECTED(!value(v))) return false;
		if (!std::isfinite(v)) {
			out = 0;
			return true;
		}
		zval asDouble;
		ZVAL_DOUBLE(&asDouble, v);
		out = zval_get_long(&asDouble);
		return !EG(exception);
	}
};

} // namespace phpstanturbo

using phpstanturbo::ConstantFloatType;

bool pt_constant_float_type_new(zval *out, double value)
{
	return pt_val_into(ConstantFloatType::create(value), out);
}

bool pt_constant_float_get_value(zend_object *object, double &out)
{
	if (EXPECTED(object->ce == pt_ce_constant_float_type)) return ConstantFloatType(object).value(out);
	/* a subclass may override getValue() */
	zv::Val result = pt_type_call(object, PT_LC("getvalue"), 0, NULL);
	if (UNEXPECTED(result.isUndef())) return false;
	if (UNEXPECTED(Z_TYPE_P(result.raw()) != IS_DOUBLE)) {
		zend_type_error("phpstan_turbo: %s::getValue() must return float", ZSTR_VAL(object->ce->name));
		return false;
	}
	out = Z_DVAL_P(result.raw());
	return true;
}

zv::Val pt_constant_float_cast_to_string(double value)
{
	return ConstantFloatType::castFloatToString(value);
}

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS ConstantFloatType(Z_OBJ_P(ZEND_THIS))

PT_MINIT_REGISTRATION(pt_register_constant_float_type)
{
	reg::Class cls("PHPStan\\Type\\Constant\\ConstantFloatType");
	ptdecl::ConstantFloatType::declareClass(cls);
	/* "value" must stay the first declared property (slots::value) */
	ptdecl::ConstantFloatType::declareProperties(cls);

	cls.method<&ConstantFloatType::construct, zp::Double>(sigs::__construct);

	cls.method(sigs::getValue, [](INTERNAL_FUNCTION_PARAMETERS) {
		ZEND_PARSE_PARAMETERS_NONE();
		double value = 0.0;
		if (UNEXPECTED(!PT_THIS.getValue(value))) RETURN_THROWS();
		RETURN_DOUBLE(value);
	});

	cls.method<&ConstantFloatType::isSuperTypeOf, zp::Obj>(sigs::isSuperTypeOf);
	cls.op<PT_OP_IS_SUPER_TYPE_OF, &ConstantFloatType::isSuperTypeOf>();

	cls.method<&ConstantFloatType::equals, zp::TypeObj>(sigs::equals);
	cls.op<PT_OP_EQUALS, &ConstantFloatType::equals>();

	cls.method<&ConstantFloatType::describe, zp::Obj>(sigs::describe);
	cls.op<PT_OP_DESCRIBE, &ConstantFloatType::describe>();

	cls.method<&ConstantFloatType::toString>(sigs::toString);

	cls.method<&ConstantFloatType::toBoolean>(sigs::toBoolean);

	cls.method<&ConstantFloatType::toInteger>(sigs::toInteger);
	cls.method<&ConstantFloatType::toNumberSet>(sigs::toNumberSet);
	/* mirrors toExactNumberSet() */
	cls.method(sigs::toExactNumberSet, pt_type_exact_number_set_handler);

	cls.method<&ConstantFloatType::toBitwiseNotType>(sigs::toBitwiseNotType);

	cls.method<&ConstantFloatType::toAbsoluteNumber>(sigs::toAbsoluteNumber);

	cls.method<&ConstantFloatType::toArrayKey>(sigs::toArrayKey);
	cls.op<PT_OP_TO_ARRAY_KEY, &ConstantFloatType::toArrayKey>();

	cls.method<&ConstantFloatType::getFiniteTypes>(sigs::getFiniteTypes);

	cls.method(sigs::generalize, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *precision;
		if (!zp::parse<zp::Obj>(execute_data, precision)) RETURN_THROWS();
		PT_RETURN_VAL(ConstantFloatType::generalize());
	});

	cls.method<&ConstantFloatType::toPhpDocNode>(sigs::toPhpDocNode);

	/* the traits, in the twin's `use` order; the class body above wins over
	 * every name it declares (isSuperTypeOf, equals, toBoolean, getFiniteTypes) */
	ptdecl::ConstantFloatType::registerTraits(cls);

	cls.shadow(&pt_ce_constant_float_type);
}

/* }}} */
