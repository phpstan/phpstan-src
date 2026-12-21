/*
 * PHPStanTurbo\IntegerUnionRemoveRule — native implementation of
 * PHPStan\Type\Combinator\IntegerUnionRemoveRule.
 *
 * Declared as the twin itself at activation: final, implementing
 * UnionRemoveRule. The native TypeCombinator runs the body directly
 * (pt_integer_union_remove_rule_try_remove(), CombinatorRules.h); tryRemove() is the same body
 * for anyone else holding the rule. ScalarUnion::removeIntegers() is
 * ScalarUnion.cpp's body (UnionRules.h).
 */

#include "CombinatorRules.h"
#include "Engine.h"
#include "UnionRules.h"
#include "generated/IntegerUnionRemoveRule.h"

namespace sigs = ptdecl::IntegerUnionRemoveRule::sig;

zend_class_entry *pt_ce_integer_union_remove_rule = nullptr;

/* ScalarUnion::removeIntegers($members, $removedMembers); UNDEF = pending
 * exception */
static zv::Val scalarUnionRemoveIntegers(zval *members, zval *removedMembers)
{
	return pt_scalar_union_remove_integers(members, removedMembers);
}

namespace phpstanturbo {

/* Mirrors PHPStan\Type\Combinator\IntegerUnionRemoveRule. */
class IntegerUnionRemoveRule
{
public:
	/* the type, a null zval when the rule does not apply; UNDEF = pending
	 * exception */
	static zv::Val tryRemove(zval *fromType, zval *typeToRemove)
	{
		if (!isExactly(typeToRemove, pt_ce_union_type)) {
			return zv::Val::null();
		}

		zv::Val members;
		if (isExactly(fromType, pt_ce_union_type)) {
			members = pt_type_op(Z_OBJ_P(fromType), PT_OP_GET_TYPES, 0, NULL);
			if (UNEXPECTED(members.isUndef())) return zv::Val();
		} else {
			zv::Arr single = zv::Arr::create(1);
			single.push(zv::Ref(fromType));
			members = zv::Val(std::move(single));
		}
		zv::Val removedMembers = pt_type_op(Z_OBJ_P(typeToRemove), PT_OP_GET_TYPES, 0, NULL);
		if (UNEXPECTED(removedMembers.isUndef())) return zv::Val();
		zv::Val integers = scalarUnionRemoveIntegers(members.raw(), removedMembers.raw());
		if (UNEXPECTED(integers.isUndef())) return zv::Val();
		if (Z_TYPE_P(integers.raw()) == IS_NULL) {
			return zv::Val::null();
		}
		if (UNEXPECTED(Z_TYPE_P(integers.raw()) != IS_ARRAY)) {
			zend_type_error("ScalarUnion::removeIntegers(): Return value must be of type ?array, %s returned", zend_zval_value_name(integers.raw()));
			return zv::Val();
		}
		if (zend_hash_num_elements(Z_ARRVAL_P(integers.raw())) == 0) {
			return newNeverType();
		}

		return pt_type_combinator_call_spread(PT_LC("union"), Z_ARRVAL_P(integers.raw()));
	}
};

} // namespace phpstanturbo

zv::Val pt_integer_union_remove_rule_try_remove(zval *fromType, zval *typeToRemove)
{
	return phpstanturbo::IntegerUnionRemoveRule::tryRemove(fromType, typeToRemove);
}

PT_MINIT_REGISTRATION(pt_register_integer_union_remove_rule)
{
	reg::Class cls("PHPStan\\Type\\Combinator\\IntegerUnionRemoveRule");
	ptdecl::IntegerUnionRemoveRule::declareClass(cls);
	ptdecl::IntegerUnionRemoveRule::declareProperties(cls);

	cls.method(sigs::tryRemove, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *fromType, *typeToRemove;
		if (!zp::parse<zp::Obj, zp::Obj>(execute_data, fromType, typeToRemove)) RETURN_THROWS();
		PT_RETURN_VAL(phpstanturbo::IntegerUnionRemoveRule::tryRemove(fromType, typeToRemove));
	});

	cls.shadow(&pt_ce_integer_union_remove_rule);
}
