/*
 * PHPStanTurbo\TemplateFloatRangeType — native implementation of
 * PHPStan\Type\Generic\TemplateFloatRangeType.
 *
 * Declared as PHPStan\Type\Generic\TemplateFloatRangeType itself at
 * activation: final, extending the native FloatRangeType and implementing
 * the PHP TemplateType interface. The twin composes TemplateTypeTrait — the
 * shared registrar in TypeTraits.cpp supplies its methods and the trait's six
 * slots (after the parent's); the constructor runs
 * parent::__construct($bound->getMin(), $bound->getMax()) and then the
 * trait's slot writes. The comparisons are FloatRangeType's own: a T holds
 * only values of its range, so what holds for every value of the range holds
 * for the T.
 */

#include "TypeTraits.h"
#include "generated/TemplateFloatRangeType.h"

namespace sigs = ptdecl::TemplateFloatRangeType::sig;

zend_class_entry *pt_ce_template_float_range_type = nullptr;

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Generic\TemplateFloatRangeType. State lives in the
 * parent's slots and the trait's six. */
class TemplateFloatRangeType
{
public:
	explicit TemplateFloatRangeType(zend_object *self) : self(self) {}

	/* __construct($scope, $templateTypeStrategy, $templateTypeVariance, $name, $bound, $default); every argument borrowed ($defaultType NULL or IS_NULL for null); false = pending exception */
	[[nodiscard]] bool construct(zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType) const
	{
		/* parent::__construct($bound->getMin(), $bound->getMax()) */
		double min = 0.0, max = 0.0;
		if (UNEXPECTED(!pt_float_range_bounds(Z_OBJ_P(bound), min, max))) return false;
		zval args[2];
		ZVAL_DOUBLE(&args[0], min);
		ZVAL_DOUBLE(&args[1], max);
		if (UNEXPECTED(!pt_template_type_parent_construct(self, pt_ce_template_float_range_type, 2, args))) return false;
		pt_template_type_init(self, pt_ce_template_float_range_type, scope, strategy, variance, name, bound, defaultType);
		return true;
	}

	/* new self(...) — exactly the class, as the twin's sites spell it; the
	 * bound checked as the twin's typed parameter checks it; UNDEF =
	 * pending exception */
	static zv::Val create(zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType)
	{
		return pt_template_type_create<TemplateFloatRangeType>(pt_ce_template_float_range_type, scope, strategy, variance, name, bound, defaultType);
	}

private:
	zend_object *self;
};

} // namespace phpstanturbo

using phpstanturbo::TemplateFloatRangeType;

bool pt_template_float_range_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType)
{
	return pt_val_into(TemplateFloatRangeType::create(scope, strategy, variance, name, bound, defaultType), out);
}

/* {{{ engine ABI glue: parameter parsing + registration */

#define PT_THIS TemplateFloatRangeType(Z_OBJ_P(ZEND_THIS))

PT_MINIT_REGISTRATION(pt_register_template_float_range_type)
{
	reg::Class cls("PHPStan\\Type\\Generic\\TemplateFloatRangeType");
	ptdecl::TemplateFloatRangeType::declareClass(cls);
	ptdecl::TemplateFloatRangeType::declareProperties(cls);

	cls.method(sigs::__construct, [](INTERNAL_FUNCTION_PARAMETERS) {
		pt_template_ctor_args args;
		PT_TEMPLATE_TYPE_PARSE_CTOR(args);
		if (UNEXPECTED(!PT_THIS.construct(args.scope, args.strategy, args.variance, args.name, args.bound, args.defaultType))) RETURN_THROWS();
	});

	/* mirrors tryUnion() and tryIntersect(): a T merged with another range would no longer be a T */
	cls.method(sigs::tryUnion, pt_type_try_null_handler);
	cls.method(sigs::tryIntersect, pt_type_try_null_handler);

	/* the traits the twin uses, after the class's own methods */
	ptdecl::TemplateFloatRangeType::registerTraits(cls);

	cls.shadow(&pt_ce_template_float_range_type);
}

/* }}} */
