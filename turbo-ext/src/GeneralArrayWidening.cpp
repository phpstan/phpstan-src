/*
 * PHPStanTurbo\GeneralArrayWidening — native implementation of
 * PHPStan\Type\Combinator\GeneralArrayWidening, a WideningStep that
 * ArrayWidening.cpp runs through generalArrayWideningApply() (ArrayUnion.h).
 */

#include "ArrayUnion.h"
#include "generated/GeneralArrayWidening.h"

namespace sigs = ptdecl::GeneralArrayWidening::sig;

static zend_class_entry *pt_ce_general_array_widening = nullptr;

namespace phpstanturbo::arrays {

/* Mirrors PHPStan\Type\Combinator\GeneralArrayWidening. */
class GeneralArrayWidening
{
public:
	static Applied apply(TypeList &types, TypeList &out)
	{
		TypeList generalArrays;
		TypeList result;
		for (zv::Val &typeVal : types) {
			zval *type = typeVal.raw();
			zend_long isArray = trinaryOp(type, PT_OP_IS_ARRAY);
			if (UNEXPECTED(isArray < 0)) return APPLIED_FAILED;
			if (isArray == PT_TRI_YES) {
				zv::Val constantArrays = getConstantArrays(type);
				if (UNEXPECTED(constantArrays.isUndef())) return APPLIED_FAILED;
				if (countOf(constantArrays) == 0) {
					generalArrays.push_back(copyOf(type));
					continue;
				}
			}
			result.push_back(copyOf(type));
		}
		if (generalArrays.size() < 2) return APPLIED_UNCHANGED;

		zv::Val merged = combinatorUnion(generalArrays);
		if (UNEXPECTED(merged.isUndef())) return APPLIED_FAILED;
		result.push_back(std::move(merged));
		out = std::move(result);
		return APPLIED_CHANGED;
	}
};

Applied generalArrayWideningApply(TypeList &types, TypeList &out)
{
	return GeneralArrayWidening::apply(types, out);
}

} // namespace phpstanturbo::arrays

/* {{{ engine ABI glue: parameter parsing + registration */

#include "reg.h"

PT_MINIT_REGISTRATION(pt_register_general_array_widening)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\GeneralArrayWidening");
	ptdecl::GeneralArrayWidening::declareClass(cls);
	ptdecl::GeneralArrayWidening::declareProperties(cls);

	cls.method(sigs::apply, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *types;
		if (!zp::parse<zp::Arr>(execute_data, types)) RETURN_THROWS();
		phpstanturbo::arrays::applyInto(types, phpstanturbo::arrays::generalArrayWideningApply, return_value);
	});

	cls.shadow(&pt_ce_general_array_widening);
}

/* }}} */
