/*
 * PHPStanTurbo\CallbackArgVisitor — native twin of
 * PHPStan\Parser\CallbackArgVisitor, declared under that name at activation
 * (final, extending PhpParser\NodeVisitorAbstract like the original).
 *
 * Marks a closure/arrow function written directly as an argument of a call.
 *
 * enterNode() always returns null, so the visitor is also registered with
 * pt_native_visitor_register(): the native NodeTraverser then runs it
 * directly per node instead of calling into the engine (ParserVisitors.h).
 */

#include "ParserVisitors.h"
#include "generated/CallbackArgVisitor.h"

namespace sigs = ptdecl::CallbackArgVisitor::sig;

static zend_class_entry *pt_ce_callback_arg_visitor = nullptr;

static const char pt_callback_arg_attribute[] = "isCallbackArg";
static zend_string *pt_callback_arg_attribute_str = nullptr;

namespace phpstanturbo {

using visitors::NodeProp;

/* Mirrors PHPStan\Parser\CallbackArgVisitor. */
class CallbackArgVisitor
{
public:
	/* enterNode(); the twin always returns null, false = pending exception */
	[[nodiscard]] static bool enterNode(zend_object *visitor, zend_object *node)
	{
		static NodeProp argValueProp = PT_NODE_PROP(PT_CLASS_ARG, "value");

		if (!visitors::isInstanceOf(node, PT_CLASS_CALL_LIKE)) return !EG(exception);
		bool isPartial;
		if (UNEXPECTED(!pt_call_like_is_partial_function_application(node, isPartial))) return false;
		if (isPartial) return true;

		zv::Val hold;
		zval *args = pt_call_like_args(node, hold);
		if (UNEXPECTED(args == NULL)) return false;
		if (Z_TYPE_P(args) != IS_ARRAY) return true;
		for (auto entry : zv::ArrRef(args)) {
			zv::Ref arg = entry.value().deref();
			if (!arg.isObject()) continue;
			zend_object *value = argValueProp.objectOf(arg.asObject(), PT_CLASS_CLOSURE_EXPR);
			if (value == NULL) {
				value = argValueProp.objectOf(arg.asObject(), PT_CLASS_ARROW_FUNCTION);
			}
			if (value == NULL) {
				if (UNEXPECTED(EG(exception))) return false;
				continue;
			}

			visitors::setAttributeTrue(value, pt_callback_arg_attribute_str);
		}
		return !EG(exception);
	}
};

} // namespace phpstanturbo

using phpstanturbo::CallbackArgVisitor;

/* {{{ engine ABI glue: parameter parsing + registration */

static const pt_native_visitor pt_callback_arg_entry = {
	&pt_ce_callback_arg_visitor,
	CallbackArgVisitor::enterNode,
	NULL,
	NULL,
};

PT_MINIT_REGISTRATION(pt_register_callback_arg_visitor)
{
	pt_callback_arg_attribute_str = zend_string_init_interned(pt_callback_arg_attribute, sizeof(pt_callback_arg_attribute) - 1, 1);

	reg::Class cls("PHPStan\\Parser\\CallbackArgVisitor");
	ptdecl::CallbackArgVisitor::declareClass(cls);
	ptdecl::CallbackArgVisitor::declareProperties(cls);
	cls.publicClassConstantString("ATTRIBUTE_NAME", pt_callback_arg_attribute);

	cls.method(sigs::enterNode, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *node;
		if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
		if (UNEXPECTED(!CallbackArgVisitor::enterNode(Z_OBJ_P(ZEND_THIS), Z_OBJ_P(node)))) RETURN_THROWS();
		RETURN_NULL();
	});

	cls.shadow(&pt_ce_callback_arg_visitor);
	pt_native_visitor_register(&pt_callback_arg_entry);
}

/* }}} */
