/*
 * PHPStanTurbo\TemplateIntegerRangeType — native implementation of
 * PHPStan\Type\Generic\TemplateIntegerRangeType.
 *
 * Declared as PHPStan\Type\Generic\TemplateIntegerRangeType itself at
 * activation: final, extending the native IntegerRangeType and implementing
 * the PHP TemplateType interface. The twin composes TemplateTypeTrait — the
 * shared registrar in TypeTraits.cpp supplies its methods and the trait's six
 * slots (after the parent's); the constructor runs
 * parent::__construct($bound->getMin(), $bound->getMax()) and then the
 * trait's slot writes. The comparisons are IntegerRangeType's own: a T holds
 * only values of its range, so what holds for every value of the range holds
 * for the T.
 */

#include "TypeTraits.h"
#include "generated/TemplateIntegerRangeType.h"

namespace sigs = ptdecl::TemplateIntegerRangeType::sig;

zend_class_entry *pt_ce_template_integer_range_type = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Generic\TemplateIntegerRangeType. State lives in the
 * parent's slots and the trait's six. */
class TemplateIntegerRangeType
{
public:
	explicit TemplateIntegerRangeType(zend_object *self) : self(self) {}

	/* __construct($scope, $templateTypeStrategy, $templateTypeVariance, $name, $bound, $default); every argument borrowed ($defaultType NULL or IS_NULL for null); false = pending exception */
	[[nodiscard]] bool construct(zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType) const
	{
		/* parent::__construct($bound->getMin(), $bound->getMax()) */
		NullableLong min = NullableLong::null(), max = NullableLong::null();
		if (UNEXPECTED(!pt_integer_range_bounds(Z_OBJ_P(bound), min, max))) return false;
		zval args[2];
		if (min.isNull) {
			ZVAL_NULL(&args[0]);
		} else {
			ZVAL_LONG(&args[0], min.value);
		}
		if (max.isNull) {
			ZVAL_NULL(&args[1]);
		} else {
			ZVAL_LONG(&args[1], max.value);
		}
		if (UNEXPECTED(!pt_template_type_parent_construct(self, pt_ce_template_integer_range_type, 2, args))) return false;
		pt_template_type_init(self, pt_ce_template_integer_range_type, scope, strategy, variance, name, bound, defaultType);
		return true;
	}

	/* new self(...) — exactly the class, as the twin's sites spell it; the
	 * bound checked as the twin's typed parameter checks it; UNDEF =
	 * pending exception */
	static zv::Val create(zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType)
	{
		return pt_template_type_create<TemplateIntegerRangeType>(pt_ce_template_integer_range_type, scope, strategy, variance, name, bound, defaultType);
	}

private:
	zend_object *self;
};

} // namespace phpstanturbo

using phpstanturbo::TemplateIntegerRangeType;

bool pt_template_integer_range_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType)
{
	return pt_val_into(TemplateIntegerRangeType::create(scope, strategy, variance, name, bound, defaultType), out);
}

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS TemplateIntegerRangeType(Z_OBJ_P(ZEND_THIS))

PT_MINIT_REGISTRATION(pt_register_template_integer_range_type)
{
	reg::Class cls("PHPStan\\Type\\Generic\\TemplateIntegerRangeType");
	ptdecl::TemplateIntegerRangeType::declareClass(cls);
	ptdecl::TemplateIntegerRangeType::declareProperties(cls);

	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		pt_template_ctor_args args;
		PT_TEMPLATE_TYPE_PARSE_CTOR(args);
		if (UNEXPECTED(!PT_THIS.construct(args.scope, args.strategy, args.variance, args.name, args.bound, args.defaultType))) RETURN_THROWS();
	});

	/* mirrors tryUnion() and tryIntersect(): a T merged with another range would no longer be a T */
	cls.method(sigs::tryUnion, pt_type_try_null_handler);
	cls.method(sigs::tryIntersect, pt_type_try_null_handler);

	/* the traits the twin uses, after the class's own methods */
	ptdecl::TemplateIntegerRangeType::registerTraits(cls);

	cls.shadow(&pt_ce_template_integer_range_type);
}

/* }}} */
