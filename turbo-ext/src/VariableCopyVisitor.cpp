/*
 * PHPStanTurbo\VariableCopyVisitor — native twin of
 * PHPStan\Parser\VariableCopyVisitor, declared under that name at
 * activation (final, extending PhpParser\NodeVisitorAbstract like the
 * original).
 *
 * Marks the target of a `$b = $a` with the node of what it copies when the
 * function never makes a reference to either of them. One of them can be a
 * property.
 *
 * afterTraverse() has work to do and the native visitor table has no entry
 * for it, but the traverser calls it once per file through the engine like
 * any other visitor's. The per-node hooks always return null, so they are
 * registered with pt_native_visitor_register() (ParserVisitors.h).
 */

#include "ParserVisitors.h"
#include "generated/VariableCopyVisitor.h"

namespace sigs = ptdecl::VariableCopyVisitor::sig;
namespace slots = ptdecl::VariableCopyVisitor::slot;

static zend_class_entry *pt_ce_variable_copy_visitor = nullptr;

static const char pt_variable_copy_attribute[] = "variableCopyOf";
static zend_string *pt_variable_copy_attribute_str = nullptr;

namespace phpstanturbo {

using visitors::NodeProp;

/* Mirrors PHPStan\Parser\VariableCopyVisitor. */
class VariableCopyVisitor
{
public:
	/* beforeTraverse(); the twin only resets the stacks and returns null */
	static void beforeTraverse(zend_object *visitor)
	{
		zv::ObjRef(visitor).propAtWrite(slots::copies, zv::Arr::empty());
		zv::ObjRef(visitor).propAtWrite(slots::referencedNames, zv::Arr::empty());
		enterFunction(visitor);
	}

	/* enterNode(); the twin always returns null, false = pending exception */
	[[nodiscard]] static bool enterNode(zend_object *visitor, zend_object *node)
	{
		static NodeProp assignVar = PT_NODE_PROP(PT_CLASS_ASSIGN_EXPR, "var");
		static NodeProp assignExpr = PT_NODE_PROP(PT_CLASS_ASSIGN_EXPR, "expr");
		static NodeProp assignRefVar = PT_NODE_PROP(PT_CLASS_ASSIGN_REF_EXPR, "var");
		static NodeProp assignRefExpr = PT_NODE_PROP(PT_CLASS_ASSIGN_REF_EXPR, "expr");
		static NodeProp itemByRef = PT_NODE_PROP(PT_CLASS_ARRAY_ITEM, "byRef");
		static NodeProp itemValue = PT_NODE_PROP(PT_CLASS_ARRAY_ITEM, "value");
		static NodeProp foreachByRef = PT_NODE_PROP(PT_CLASS_FOREACH_STMT, "byRef");
		static NodeProp foreachValueVar = PT_NODE_PROP(PT_CLASS_FOREACH_STMT, "valueVar");
		static NodeProp foreachExpr = PT_NODE_PROP(PT_CLASS_FOREACH_STMT, "expr");
		static NodeProp globalVars = PT_NODE_PROP(PT_CLASS_GLOBAL_STMT, "vars");
		static NodeProp staticVar = PT_NODE_PROP(PT_CLASS_STATIC_VAR, "var");
		static NodeProp useByRef = PT_NODE_PROP(PT_CLASS_CLOSURE_USE, "byRef");
		static NodeProp useVar = PT_NODE_PROP(PT_CLASS_CLOSURE_USE, "var");
		static NodeProp paramByRef = PT_NODE_PROP(PT_CLASS_PARAM, "byRef");
		static NodeProp paramVar = PT_NODE_PROP(PT_CLASS_PARAM, "var");
		static NodeProp closureUses = PT_NODE_PROP(PT_CLASS_CLOSURE_EXPR, "uses");

		if (isExactly(node, PT_CLASS_ASSIGN_EXPR)) {
			zval *target = assignVar.of(node);
			if (bindsReference(target)) {
				addReferenced(visitor, assignExpr.of(node));
			} else {
				addCopy(visitor, target, getSource(assignExpr.of(node)));
			}
		} else if (isExactly(node, PT_CLASS_ASSIGN_REF_EXPR)) {
			addReferenced(visitor, assignRefVar.of(node));
			addReferenced(visitor, assignRefExpr.of(node));
		} else if (isExactly(node, PT_CLASS_ARRAY_ITEM)) {
			if (isTrue(itemByRef.of(node))) {
				addReferenced(visitor, itemValue.of(node));
			}
		} else if (isExactly(node, PT_CLASS_FOREACH_STMT)) {
			if (isTrue(foreachByRef.of(node))) {
				addReferenced(visitor, foreachValueVar.of(node));
				addReferenced(visitor, foreachExpr.of(node));
			} else if (bindsReference(foreachValueVar.of(node))) {
				addReferenced(visitor, foreachExpr.of(node));
			}
		} else if (isExactly(node, PT_CLASS_GLOBAL_STMT)) {
			zval *vars = globalVars.of(node);
			if (vars != NULL && Z_TYPE_P(vars) == IS_ARRAY) {
				for (auto entry : zv::ArrRef(vars)) {
					addReferenced(visitor, entry.value().deref().raw());
				}
			}
		} else if (isExactly(node, PT_CLASS_STATIC_VAR)) {
			addReferenced(visitor, staticVar.of(node));
		} else if (isExactly(node, PT_CLASS_CLOSURE_USE)) {
			if (isTrue(useByRef.of(node))) {
				addReferenced(visitor, useVar.of(node));
			}
		} else if (isExactly(node, PT_CLASS_PARAM)) {
			if (isTrue(paramByRef.of(node))) {
				addReferenced(visitor, paramVar.of(node));
			}
		} else if (isExactly(node, PT_CLASS_CLOSURE_EXPR)) {
			zval *uses = closureUses.of(node);
			if (uses != NULL && Z_TYPE_P(uses) == IS_ARRAY) {
				for (auto entry : zv::ArrRef(uses)) {
					zv::Ref use = entry.value().deref();
					if (!use.isObject() || !isTrue(useByRef.of(use.asObject()))) continue;
					addReferenced(visitor, useVar.of(use.asObject()));
				}
			}
			enterFunction(visitor);
		} else if (isExactly(node, PT_CLASS_FUNCTION_STMT) || isExactly(node, PT_CLASS_CLASS_METHOD_STMT) || isExactly(node, PT_CLASS_PROPERTY_HOOK)) {
			enterFunction(visitor);
		}

		return !EG(exception);
	}

	/* leaveNode(); the twin always returns null, false = pending exception */
	[[nodiscard]] static bool leaveNode(zend_object *visitor, zend_object *node)
	{
		if (isExactly(node, PT_CLASS_CLOSURE_EXPR) || isExactly(node, PT_CLASS_FUNCTION_STMT) || isExactly(node, PT_CLASS_CLASS_METHOD_STMT) || isExactly(node, PT_CLASS_PROPERTY_HOOK)) {
			markCopies(visitor);
		}
		return !EG(exception);
	}

	static void markCopies(zend_object *visitor)
	{
		zval *copiesStack = stackOf(visitor, slots::copies);
		zval *referencedStack = stackOf(visitor, slots::referencedNames);
		zval *copies = topOf(copiesStack);
		zval *referencedNames = topOf(referencedStack);
		if (copies != NULL && referencedNames != NULL) {
			for (auto entry : zv::ArrRef(copies)) {
				HashTable *copy = Z_ARRVAL_P(entry.value().raw());
				zval *target = zend_hash_index_find(copy, 0);
				zval *rootName = zend_hash_index_find(copy, 1);
				zval *source = zend_hash_index_find(copy, 2);
				zval *sourceRootName = zend_hash_index_find(copy, 3);
				if (zend_symtable_exists(Z_ARRVAL_P(referencedNames), Z_STR_P(rootName))
					|| zend_symtable_exists(Z_ARRVAL_P(referencedNames), Z_STR_P(sourceRootName))) {
					continue;
				}
				visitors::setAttribute(Z_OBJ_P(target), pt_variable_copy_attribute_str, source);
			}
		}
		visitors::popStack(copiesStack);
		visitors::popStack(referencedStack);
	}

private:
	static zval *stackOf(zend_object *visitor, uint32_t slot)
	{
		return zv::ObjRef(visitor).propAt(slot).deref().raw();
	}

	/* $stack[count($stack) - 1]; NULL when the stack is empty */
	static zval *topOf(zval *stack)
	{
		uint32_t count = zend_hash_num_elements(Z_ARRVAL_P(stack));
		return count == 0 ? NULL : zend_hash_index_find(Z_ARRVAL_P(stack), (zend_ulong) (count - 1));
	}

	/* topOf() separated for a write */
	static zval *topForWrite(zval *stack)
	{
		SEPARATE_ARRAY(stack);
		zval *top = topOf(stack);
		if (top != NULL) {
			SEPARATE_ARRAY(top);
		}
		return top;
	}

	static void enterFunction(zend_object *visitor)
	{
		zval frame;
		ZVAL_EMPTY_ARRAY(&frame);
		visitors::pushStack(stackOf(visitor, slots::copies), &frame);
		visitors::pushStack(stackOf(visitor, slots::referencedNames), &frame);
	}

	/* enterNode()'s Assign case for a target that binds no reference */
	static void addCopy(zend_object *visitor, zval *target, zval *source)
	{
		if (target == NULL || Z_TYPE_P(target) != IS_OBJECT || source == NULL || Z_TYPE_P(source) != IS_OBJECT) return;
		if (visitors::isInstanceOf(Z_OBJ_P(source), PT_CLASS_VARIABLE)) {
			zend_string *name = variableName(Z_OBJ_P(source));
			if (name != NULL && zend_string_equals_literal(name, "this")) return;
		} else if (!visitors::isInstanceOf(Z_OBJ_P(target), PT_CLASS_VARIABLE)) {
			return;
		}
		zend_string *rootName = getRootName(target);
		zend_string *sourceRootName = getRootName(source);
		if (rootName == NULL || sourceRootName == NULL || zend_string_equals(rootName, sourceRootName)) return;

		zval *top = topForWrite(stackOf(visitor, slots::copies));
		if (UNEXPECTED(top == NULL)) return;
		zval copy;
		zval value;
		array_init_size(&copy, 4);
		ZVAL_COPY(&value, target);
		zend_hash_next_index_insert(Z_ARRVAL(copy), &value);
		ZVAL_STR_COPY(&value, rootName);
		zend_hash_next_index_insert(Z_ARRVAL(copy), &value);
		ZVAL_COPY(&value, source);
		zend_hash_next_index_insert(Z_ARRVAL(copy), &value);
		ZVAL_STR_COPY(&value, sourceRootName);
		zend_hash_next_index_insert(Z_ARRVAL(copy), &value);
		zend_hash_next_index_insert(Z_ARRVAL_P(top), &copy);
	}

	/* A reference to an array item is a reference in the array the variable
	 * holds, and one to a property ends the copies of all properties of the
	 * variable. */
	static void addReferenced(zend_object *visitor, zval *node)
	{
		static NodeProp dimFetchVar = PT_NODE_PROP(PT_CLASS_ARRAY_DIM_FETCH, "var");
		static NodeProp propertyFetchVar = PT_NODE_PROP(PT_CLASS_PROPERTY_FETCH, "var");

		while (node != NULL && Z_TYPE_P(node) == IS_OBJECT) {
			if (visitors::isInstanceOf(Z_OBJ_P(node), PT_CLASS_ARRAY_DIM_FETCH)) {
				node = dimFetchVar.of(Z_OBJ_P(node));
			} else if (visitors::isInstanceOf(Z_OBJ_P(node), PT_CLASS_PROPERTY_FETCH)) {
				node = propertyFetchVar.of(Z_OBJ_P(node));
			} else {
				break;
			}
		}
		zend_string *name = getRootName(node);
		if (name == NULL) return;
		zval *top = topForWrite(stackOf(visitor, slots::referencedNames));
		if (UNEXPECTED(top == NULL)) return;
		zval value;
		ZVAL_TRUE(&value);
		zend_symtable_update(Z_ARRVAL_P(top), name, &value);
	}

	/* What `$b = $c = $a` copies into each of its targets. */
	static zval *getSource(zval *expr)
	{
		static NodeProp assignVar = PT_NODE_PROP(PT_CLASS_ASSIGN_EXPR, "var");
		static NodeProp assignExpr = PT_NODE_PROP(PT_CLASS_ASSIGN_EXPR, "expr");

		while (expr != NULL && Z_TYPE_P(expr) == IS_OBJECT
			&& visitors::isInstanceOf(Z_OBJ_P(expr), PT_CLASS_ASSIGN_EXPR)
			&& assignVar.objectOf(Z_OBJ_P(expr), PT_CLASS_VARIABLE) != NULL) {
			expr = assignExpr.of(Z_OBJ_P(expr));
		}
		return expr;
	}

	/* The name of a variable or of the one a property is fetched on, an empty
	 * string for a static property, NULL when the node is neither. */
	static zend_string *getRootName(zval *node)
	{
		static NodeProp propertyFetchVar = PT_NODE_PROP(PT_CLASS_PROPERTY_FETCH, "var");
		static NodeProp propertyFetchName = PT_NODE_PROP(PT_CLASS_PROPERTY_FETCH, "name");
		static NodeProp staticFetchClass = PT_NODE_PROP(PT_CLASS_STATIC_PROPERTY_FETCH, "class");
		static NodeProp staticFetchName = PT_NODE_PROP(PT_CLASS_STATIC_PROPERTY_FETCH, "name");

		while (node != NULL && Z_TYPE_P(node) == IS_OBJECT
			&& visitors::isInstanceOf(Z_OBJ_P(node), PT_CLASS_PROPERTY_FETCH)
			&& propertyFetchName.objectOf(Z_OBJ_P(node), PT_CLASS_IDENTIFIER) != NULL) {
			node = propertyFetchVar.of(Z_OBJ_P(node));
		}
		if (node == NULL || Z_TYPE_P(node) != IS_OBJECT) return NULL;
		if (visitors::isInstanceOf(Z_OBJ_P(node), PT_CLASS_STATIC_PROPERTY_FETCH)) {
			return staticFetchClass.objectOf(Z_OBJ_P(node), PT_CLASS_NAME) != NULL && staticFetchName.objectOf(Z_OBJ_P(node), PT_CLASS_VAR_LIKE_IDENTIFIER) != NULL ? ZSTR_EMPTY_ALLOC() : NULL;
		}
		return visitors::isInstanceOf(Z_OBJ_P(node), PT_CLASS_VARIABLE) ? variableName(Z_OBJ_P(node)) : NULL;
	}

	/* Whether destructuring into `target` makes references to items of the destructured array. */
	static bool bindsReference(zval *target)
	{
		static NodeProp listItems = PT_NODE_PROP(PT_CLASS_LIST_EXPR, "items");
		static NodeProp arrayItems = PT_NODE_PROP(PT_CLASS_ARRAY_EXPR, "items");
		static NodeProp itemByRef = PT_NODE_PROP(PT_CLASS_ARRAY_ITEM, "byRef");
		static NodeProp itemValue = PT_NODE_PROP(PT_CLASS_ARRAY_ITEM, "value");

		if (target == NULL || Z_TYPE_P(target) != IS_OBJECT) return false;
		zval *items;
		if (visitors::isInstanceOf(Z_OBJ_P(target), PT_CLASS_LIST_EXPR)) {
			items = listItems.of(Z_OBJ_P(target));
		} else if (visitors::isInstanceOf(Z_OBJ_P(target), PT_CLASS_ARRAY_EXPR)) {
			items = arrayItems.of(Z_OBJ_P(target));
		} else {
			return false;
		}
		if (items == NULL || Z_TYPE_P(items) != IS_ARRAY) return false;
		for (auto entry : zv::ArrRef(items)) {
			zv::Ref item = entry.value().deref();
			if (!item.isObject()) continue;
			if (isTrue(itemByRef.of(item.asObject())) || bindsReference(itemValue.of(item.asObject()))) return true;
		}
		return false;
	}

	/* get_class($node) === X::class, what the twin's switch compares */
	static bool isExactly(zend_object *node, int classIdx)
	{
		return node->ce == pt_class(classIdx);
	}

	/* $variable->name when it is a string, NULL otherwise */
	static zend_string *variableName(zend_object *variable)
	{
		static NodeProp nameProp = PT_NODE_PROP(PT_CLASS_VARIABLE, "name");
		return visitors::nameString(variable, nameProp);
	}

	static bool isTrue(zval *value)
	{
		return value != NULL && Z_TYPE_P(value) == IS_TRUE;
	}
};

} // namespace phpstanturbo

using phpstanturbo::VariableCopyVisitor;

/* {{{ engine ABI glue: parameter parsing + registration */

static const pt_native_visitor pt_variable_copy_entry = {
	&pt_ce_variable_copy_visitor,
	VariableCopyVisitor::enterNode,
	VariableCopyVisitor::leaveNode,
	VariableCopyVisitor::beforeTraverse,
};

PT_MINIT_REGISTRATION(pt_register_variable_copy_visitor)
{
	pt_variable_copy_attribute_str = zend_string_init_interned(pt_variable_copy_attribute, sizeof(pt_variable_copy_attribute) - 1, 1);

	reg::Class cls("PHPStan\\Parser\\VariableCopyVisitor");
	ptdecl::VariableCopyVisitor::declareClass(cls);
	ptdecl::VariableCopyVisitor::declareProperties(cls);
	cls.publicClassConstantString("ATTRIBUTE_NAME", pt_variable_copy_attribute);

	cls.method(sigs::beforeTraverse, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *nodes;
		if (!zp::parse<zp::Ht>(execute_data, nodes)) RETURN_THROWS();
		(void) nodes;
		VariableCopyVisitor::beforeTraverse(Z_OBJ_P(ZEND_THIS));
		RETURN_NULL();
	});

	cls.method(sigs::enterNode, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *node;
		if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
		if (UNEXPECTED(!VariableCopyVisitor::enterNode(Z_OBJ_P(ZEND_THIS), Z_OBJ_P(node)))) RETURN_THROWS();
		RETURN_NULL();
	});

	cls.method(sigs::leaveNode, [](INTERNAL_FUNCTION_PARAMETERS) {
		zval *node;
		if (!zp::parse<zp::Obj>(execute_data, node)) RETURN_THROWS();
		if (UNEXPECTED(!VariableCopyVisitor::leaveNode(Z_OBJ_P(ZEND_THIS), Z_OBJ_P(node)))) RETURN_THROWS();
		RETURN_NULL();
	});

	cls.method(sigs::afterTraverse, [](INTERNAL_FUNCTION_PARAMETERS) {
		HashTable *nodes;
		if (!zp::parse<zp::Ht>(execute_data, nodes)) RETURN_THROWS();
		(void) nodes;
		VariableCopyVisitor::markCopies(Z_OBJ_P(ZEND_THIS));
		if (UNEXPECTED(EG(exception))) RETURN_THROWS();
		RETURN_NULL();
	});

	cls.shadow(&pt_ce_variable_copy_visitor);
	pt_native_visitor_register(&pt_variable_copy_entry);
}

/* }}} */
