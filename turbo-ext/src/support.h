/*
 * phpstan_turbo — shared native support layer.
 *
 * Infrastructure used by all native classes: the configurable class map,
 * TrinaryLogic singletons, callback helpers into userland (TypeCombinator,
 * Type::equals, describe), the per-class node info cache (subnode property
 * offsets, attribute table offset), native node attributes, expression keys,
 * the recursive findFirst walker and ExpressionTypeHolder helpers.
 *
 * The function names deliberately match the proven C implementation this
 * extension was ported from (turbo-ext/native at the time of the port) so the
 * two stay diffable.
 */

#ifndef PHPSTANTURBO_SUPPORT_H
#define PHPSTANTURBO_SUPPORT_H

/* The Zend engine headers are not warning-clean under the strict flags this
 * extension is built with in CI; exempt them without relaxing the flags for
 * our own code. The -Wpragmas / -Wunknown-warning-option ignores make the
 * compiler-specific entries below portable across gcc/clang. */
#pragma GCC diagnostic push
#pragma GCC diagnostic ignored "-Wpragmas"
#pragma GCC diagnostic ignored "-Wunknown-warning-option"
#pragma GCC diagnostic ignored "-Wunused-parameter"
#pragma GCC diagnostic ignored "-Wignored-qualifiers"
#pragma GCC diagnostic ignored "-Wdeprecated-declarations"
/* zend_vm_opcodes.h uses the preserve_none calling convention, which not
 * every gcc/libc target supports — gcc then warns the attribute is ignored */
#pragma GCC diagnostic ignored "-Wattributes"

/* zend_portability.h first: zend_globals_macros.h includes it itself only
 * from PHP 8.4, and it brings in the configuration defining ZTS */
extern "C" {
#include "php_version.h"
#include "zend_portability.h"
#include "zend_globals_macros.h"
}

/* PHP 8.6's thread-safe EG() and CG() reach the globals at an offset the
 * headers compute from sizeof(zend_executor_globals) and
 * sizeof(zend_compiler_globals) — a constant compiled into every use, which
 * the module API number does not guard: 8.6.0RC4 appended a field to the
 * executor globals, and an extension built against RC3's headers read and
 * wrote every EG() field 32 bytes off. Read through the offsets the engine
 * exports instead, as the headers do up to 8.5, so a field appended by a
 * later release moves nothing. Redefined before the rest of the headers, so
 * their inline functions get it too. */
#if defined(ZTS) && PHP_VERSION_ID >= 80600
#undef EG
#undef CG
#define EG(v) ZEND_TSRMG_FAST(executor_globals_offset, zend_executor_globals *, v)
#define CG(v) ZEND_TSRMG_FAST(compiler_globals_offset, zend_compiler_globals *, v)
#endif

/* PHP 8.3 appended `closure` to zend_fcall_info_cache. Against older headers
 * the shared code declares its own with 8.3's layout (abi.h), on top of the
 * headers' four-member struct, declared under another name here — so the
 * shared code compiles to the same frames against every header set. The
 * older engines read and write the first four members only, and nothing in
 * the shared code reads `closure`. The engine's structures embedding one by
 * value keep their layout only when declared before abi.h: their headers
 * are included below. */
#if PHP_VERSION_ID < 80300 && !defined(PHPSTANTURBO_ABI_IMPL)
#define _zend_fcall_info_cache pt_abi_zend_fcall_info_cache_before_83
#define zend_fcall_info_cache pt_abi_zend_fcall_info_cache_before_83_t
#define PT_ABI_FCALL_INFO_CACHE_BEFORE_83
#endif

extern "C" {
#include "php.h"
#include "zend_exceptions.h"
#include "zend_interfaces.h"
#include "zend_smart_str.h"
#include "zend_fibers.h"
}

#pragma GCC diagnostic pop

#include "abi.h"

#include <initializer_list>

#ifdef _WIN32
/* the engine headers pull in windows.h, whose min() / max() macros would
 * rewrite every member and call of those names */
#undef min
#undef max
#endif

/* zend_portability.h silences -Wassume for the rest of the translation unit:
 * under clang ZEND_ASSERT is __builtin_assume, and the Z_PARAM_* macros
 * expanding it in our code assume expressions with potential side effects.
 * The pop above discarded that along with our own exemptions — restore it. */
#if defined(__clang__)
#pragma clang diagnostic ignored "-Wassume"
#endif

/* {{{ configurable class references */

typedef struct _pt_class_ref {
	const char *key;          /* key in the Runtime::configure() map */
	const char *default_name; /* fallback FQCN when not configured */
	zend_string *configured;  /* name set via configure(), owned */
	zend_class_entry *ce;     /* resolved entry, per-request cache */
} pt_class_ref;

enum {
	PT_CLASS_SHOULD_NOT_HAPPEN = 0,
	PT_CLASS_VARIABLE,
	PT_CLASS_FUNC_CALL,
	PT_CLASS_VIRTUAL_NODE,
	PT_CLASS_NODE,
	PT_CLASS_NAME,
	PT_CLASS_EXPR,
	PT_CLASS_PROPERTY_FETCH,
	PT_CLASS_NULLSAFE_PROPERTY_FETCH,
	PT_CLASS_IDENTIFIER,
	PT_CLASS_INTERTWINED_VAR,
	PT_CLASS_ARRAY_DIM_FETCH,
	PT_CLASS_METHOD_CALL,
	PT_CLASS_FUNCTION_LIKE,
	PT_CLASS_CALL_LIKE,
	PT_CLASS_STATIC_CALL,
	PT_CLASS_NEW,
	PT_CLASS_CLASS_STMT,
	PT_CLASS_VARIADIC_PLACEHOLDER,
	PT_CLASS_ARG_PLACEHOLDER,
	PT_CLASS_SCALAR,
	PT_CLASS_ARRAY_EXPR,
	PT_CLASS_UNARY_MINUS,
	PT_CLASS_YIELD,
	PT_CLASS_YIELD_FROM,
	PT_CLASS_STMT,
	PT_CLASS_NODE_VISITOR_ABSTRACT,
	PT_CLASS_CLOSURE_EXPR,
	PT_CLASS_ARROW_FUNCTION,
	PT_CLASS_TYPE,
	PT_CLASS_CLASS_NAME_TO_OBJECT_TYPE_RESULT,
	PT_CLASS_IDENTIFIER_TYPE_NODE,
	PT_CLASS_COMPOUND_TYPE,
	PT_CLASS_CONSTANT_SCALAR_TYPE,
	PT_CLASS_GENERIC_TYPE_NODE,
	PT_CLASS_CONST_TYPE_NODE,
	PT_CLASS_CONST_EXPR_INTEGER_NODE,
	PT_CLASS_REFLECTION_PROVIDER_STATIC_ACCESSOR,
	PT_CLASS_PHP_VERSION_STATIC_ACCESSOR,
	PT_CLASS_REPORT_UNSAFE_ARRAY_STRING_KEY_CASTING_TOGGLE,
	PT_CLASS_OUT_OF_CLASS_SCOPE,
	PT_CLASS_FUNCTION_CALLABLE_VARIANT,
	PT_CLASS_INACCESSIBLE_METHOD,
	PT_CLASS_TEMPLATE_TYPE,
	PT_CLASS_NARROWED_SUBJECT_TYPE,
	PT_CLASS_CONDITIONAL_TYPE_RESOLVER,
	PT_CLASS_GENERALIZE_PRECISION,
	PT_CLASS_CONST_EXPR_STRING_NODE,
	PT_CLASS_NETTE_STRINGS,
	PT_CLASS_NETTE_REGEXP_EXCEPTION,
	PT_CLASS_CONST_EXPR_FLOAT_NODE,
	PT_CLASS_SUBTRACTABLE_TYPE,
	PT_CLASS_DUMMY_PROPERTY_REFLECTION,
	PT_CLASS_DUMMY_METHOD_REFLECTION,
	PT_CLASS_DUMMY_CLASS_CONSTANT_REFLECTION,
	PT_CLASS_TYPE_WITH_CLASS_NAME,
	PT_CLASS_OBJECT_SHAPE_PROPERTY_REFLECTION,
	PT_CLASS_UNIVERSAL_OBJECT_CRATES_CLASS_REFLECTION_EXTENSION,
	PT_CLASS_MISSING_PROPERTY_FROM_REFLECTION_EXCEPTION,
	PT_CLASS_THIS_TYPE_NODE,
	PT_CLASS_OBJECT_SHAPE_NODE,
	PT_CLASS_OBJECT_SHAPE_ITEM_NODE,
	PT_CLASS_UNSAFE_ARRAY_STRING_KEY_CASTING_TRAVERSER,
	PT_CLASS_ALLOWED_ARRAY_KEYS_TYPES,
	PT_CLASS_CLASS_NOT_FOUND_EXCEPTION,
	PT_CLASS_UNION_TYPE_UNRESOLVED_PROPERTY_PROTOTYPE_REFLECTION,
	PT_CLASS_ENUM_UNRESOLVED_PROPERTY_PROTOTYPE_REFLECTION,
	PT_CLASS_ENUM_PROPERTY_REFLECTION,
	PT_CLASS_CONST_FETCH_NODE,
	PT_CLASS_CALLABLE_ASSERTIONS_HELPER,
	PT_CLASS_CALLABLE_PARAMETERS_ACCEPTOR,
	PT_CLASS_SIMPLE_THROW_POINT,
	PT_CLASS_EXTENDED_PARAMETER_REFLECTION,
	PT_CLASS_CLOSURE_CALL_UNRESOLVED_METHOD_PROTOTYPE_REFLECTION,
	PT_CLASS_CALLABLE_TYPE_NODE,
	PT_CLASS_CALLABLE_TYPE_PARAMETER_NODE,
	PT_CLASS_TEMPLATE_TAG_VALUE_NODE,
	PT_CLASS_BLEEDING_EDGE_TOGGLE,
	PT_CLASS_CONSTANT_ARRAY_TYPE_AND_METHOD,
	PT_CLASS_ARRAY_SHAPE_NODE,
	PT_CLASS_ARRAY_SHAPE_ITEM_NODE,
	PT_CLASS_ARRAY_SHAPE_UNSEALED_TYPE_NODE,
	PT_CLASS_LATE_RESOLVABLE_TYPE,
	PT_CLASS_UNION_TYPE_UNRESOLVED_METHOD_PROTOTYPE_REFLECTION,
	PT_CLASS_MISSING_METHOD_FROM_REFLECTION_EXCEPTION,
	PT_CLASS_MISSING_CONSTANT_FROM_REFLECTION_EXCEPTION,
	PT_CLASS_INTERSECTION_TYPE_UNRESOLVED_PROPERTY_PROTOTYPE_REFLECTION,
	PT_CLASS_INTERSECTION_TYPE_UNRESOLVED_METHOD_PROTOTYPE_REFLECTION,
	PT_CLASS_ACCESSORY_TYPE,
	PT_CLASS_UNION_TYPE_NODE,
	PT_CLASS_INTERSECTION_TYPE_NODE,
	PT_CLASS_TYPE_TRAVERSER_CALLABLE,
	PT_CLASS_LATE_RESOLVABLE_TRAVERSER,
	PT_CLASS_REFLECTION_UNION_TYPE,
	PT_CLASS_REFLECTION_INTERSECTION_TYPE,
	PT_CLASS_REFLECTION_NAMED_TYPE,
	PT_CLASS_FULLY_QUALIFIED,
	PT_CLASS_PARSER_NODE_TYPE_TO_PHPSTAN_TYPE,
	PT_CLASS_TURBO_EXTENSION_ENABLER,
	PT_CLASS_PARAMETERS_ACCEPTOR,
	PT_CLASS_OFFSET_ACCESS_TYPE_NODE,
	PT_CLASS_CONDITIONAL_TYPE_NODE,
	PT_CLASS_CONDITIONAL_TYPE_FOR_PARAMETER_NODE,
	PT_CLASS_REFLECTION_ENUM,
	PT_CLASS_MEMOIZING_REFLECTION_PROVIDER,
	PT_CLASS_UNRESOLVABLE_TYPE_RESULT,
	PT_CLASS_RULE_LEVEL_HELPER_ACCEPTS_RESULT,
	PT_CLASS_FOUND_TYPE_RESULT,
	PT_CLASS_RULE_ERROR_BUILDER,
	PT_CLASS_UNDEFINED_VARIABLE_EXCEPTION,
	PT_CLASS_PROPERTY_INITIALIZATION_EXPR,
	PT_CLASS_CONST_FETCH,
	PT_CLASS_HALT_COMPILER,
	PT_CLASS_EXTENDED_PARAMETERS_ACCEPTOR,
	PT_CLASS_MATCH,
	PT_CLASS_NULLSAFE_METHOD_CALL,
	PT_CLASS_STATIC_PROPERTY_FETCH,
	PT_CLASS_CLASS_CONST_FETCH,
	PT_CLASS_SCALAR_STRING,
	PT_CLASS_SCALAR_INT,
	PT_CLASS_SCALAR_FLOAT,
	PT_CLASS_VAR_LIKE_IDENTIFIER,
	PT_CLASS_EXTENDED_METHOD_REFLECTION,
	PT_CLASS_ARG,
	PT_CLASS_FUNCTION_REFLECTION,
	PT_CLASS_PHP_VERSIONS,
	PT_CLASS_PARAM,
	PT_CLASS_TRANSFORM_STATIC_TYPE_TRAVERSER,
	PT_CLASS_PHP_METHOD_FROM_PARSER_NODE_REFLECTION,
	PT_CLASS_PHP_FUNCTION_FROM_PARSER_NODE_REFLECTION,
	PT_CLASS_PARAMETER_VARIABLE_ORIGINAL_VALUE_EXPR,
	PT_CLASS_WRAPPED_EXTENDED_METHOD_REFLECTION,
	PT_CLASS_EXTENDED_PROPERTY_REFLECTION,
	PT_CLASS_WRAPPED_EXTENDED_PROPERTY_REFLECTION,
	PT_CLASS_ENUM_CASE_REFLECTION,
	PT_CLASS_REFLECTION_ENUM_BACKED_CASE,
	PT_CLASS_REAL_CLASS_CLASS_CONSTANT_REFLECTION,
	PT_CLASS_TYPE_ALIAS,
	PT_CLASS_CIRCULAR_TYPE_ALIAS_DEFINITION_EXCEPTION,
	PT_CLASS_VARIABLE_WRITE,
	PT_CLASS_LIST_EXPR,
	PT_CLASS_VARIABLE_WRITES_NODE,
	PT_CLASS_VOID_TO_NULL_TRAVERSER,
	PT_CLASS_ALWAYS_REMEMBERED_EXPR,
	PT_CLASS_NATIVE_METHOD_REFLECTION,
	PT_CLASS_ENUM_CASES_METHOD_REFLECTION,
	PT_CLASS_BACKED_ENUM_FROM_METHOD_REFLECTION,
	PT_CLASS_PRIVATE_PROPERTY_ATTRIBUTE,
	PT_CLASS_PROTECTED_PROPERTY_ATTRIBUTE,
	PT_CLASS_ADAPTER_REFLECTION_METHOD,
	PT_CLASS_EXPRESSION_STMT,
	PT_CLASS_ASSIGN_EXPR,
	PT_CLASS_NAMESPACE_STMT,
	PT_CLASS_DECLARE_STMT,
	PT_CLASS_CLASS_METHOD_STMT,
	PT_CLASS_ADAPTER_REFLECTION_CLASS,
	PT_CLASS_BETTER_REFLECTION_CLASS,
	PT_CLASS_SET_EXISTING_OFFSET_VALUE_TYPE_EXPR,
	PT_CLASS_NATIVE_TYPE_EXPR,
	PT_CLASS_CLONE_REINITIALIZATION_EXPR,
	PT_CLASS_METHOD_REFLECTION,
	PT_CLASS_PRE_INC,
	PT_CLASS_PRE_DEC,
	PT_CLASS_POST_INC,
	PT_CLASS_POST_DEC,
	PT_CLASS_ISSET_EXPR,
	PT_CLASS_EMIT_COLLECTED_DATA_NODE,
	PT_CLASS_LAZY_CLASS_REFLECTION_EXTENSION_REGISTRY_PROVIDER,
	PT_CLASS_CLASS_REFLECTION_EXTENSION_REGISTRY,
	PT_CLASS_LAZY_INTERNAL_SCOPE_FACTORY,
	/* the php-parser node classes the PHPStan\Parser\*Visitor ports check */
	PT_CLASS_MAGIC_CONST,
	PT_CLASS_ASSIGN_REF_EXPR,
	PT_CLASS_ASSIGN_OP_EXPR,
	PT_CLASS_TRAIT_STMT,
	PT_CLASS_INLINE_HTML_STMT,
	PT_CLASS_INTERPOLATED_STRING,
	PT_CLASS_INSTANCEOF_EXPR,
	PT_CLASS_TRY_CATCH_STMT,
	PT_CLASS_CATCH_STMT,
	PT_CLASS_CLASS_PROPERTY_NODE,
	PT_CLASS_PROPERTY_ASSIGN_NODE,
	PT_CLASS_METHOD_RETURN_STATEMENTS_NODE,
	PT_CLASS_METHOD_CALLABLE_NODE,
	PT_CLASS_STATIC_METHOD_CALLABLE_NODE,
	PT_CLASS_FUNCTION_CALLABLE_NODE,
	PT_CLASS_INSTANTIATION_CALLABLE_NODE,
	PT_CLASS_SET_OFFSET_VALUE_TYPE_EXPR,
	PT_CLASS_GATHERED_METHOD_CALL,
	PT_CLASS_PROPERTY_READ,
	PT_CLASS_PROPERTY_WRITE,
	PT_CLASS_PROPERTY_ASSIGN,
	PT_CLASS_GATHERED_CLASS_METHOD,
	PT_CLASS_CLASS_CONSTANT_FETCH,
	PT_CLASS_COALESCE_ASSIGN_OP_EXPR,
	PT_CLASS_CLASS_CONST_STMT,
	PT_CLASS_EXPR_HANDLER,
	PT_CLASS_STMT_HANDLER,
	PT_CLASS_CONTINUE_STMT,
	PT_CLASS_BREAK_STMT,
	PT_CLASS_RESOLVED_FUNCTION_VARIANT,
	PT_CLASS_EXTENSION_CLASS_HELPER,
	PT_CLASS_LAZY_EXTENSIONS_COLLECTION,
	PT_CLASS_BOOLEAN_AND_EXPR,
	PT_CLASS_LOGICAL_AND_EXPR,
	PT_CLASS_BOOLEAN_OR_EXPR,
	PT_CLASS_LOGICAL_OR_EXPR,
	PT_CLASS_PARSER_ISSET_EXPR,
	PT_CLASS_COALESCE_EXPR,
	PT_CLASS_TYPE_EXPR,
	PT_CLASS_IDENTICAL_EXPR,
	/* the walk hub (NodeScopeResolver.cpp, StatementsHandler.cpp,
	 * NonNullabilityHelper.cpp) */
	PT_CLASS_STATIC_STMT,
	PT_CLASS_GLOBAL_STMT,
	PT_CLASS_PROPERTY_STMT,
	PT_CLASS_CONST_STMT,
	PT_CLASS_CLASS_LIKE_STMT,
	PT_CLASS_FUNCTION_STMT,
	PT_CLASS_ECHO_STMT,
	PT_CLASS_FOREACH_STMT,
	PT_CLASS_IF_STMT,
	PT_CLASS_RETURN_STMT,
	PT_CLASS_SWITCH_STMT,
	PT_CLASS_UNSET_STMT,
	PT_CLASS_WHILE_STMT,
	PT_CLASS_DO_STMT,
	PT_CLASS_FOR_STMT,
	PT_CLASS_LABEL_STMT,
	PT_CLASS_NOP_STMT,
	PT_CLASS_GOTO_STMT,
	PT_CLASS_EVAL_EXPR,
	PT_CLASS_INCLUDE_EXPR,
	PT_CLASS_DOC_COMMENT,
	PT_CLASS_NODE_FINDER,
	PT_CLASS_NODE_ABSTRACT,
	PT_CLASS_PHP_METHOD_REFLECTION,
	PT_CLASS_NOOP_NODE_CALLBACK,
	PT_CLASS_FUNCTION_CALL_EXPRESSION_NODE,
	PT_CLASS_METHOD_CALL_EXPRESSION_NODE,
	PT_CLASS_STATIC_METHOD_CALL_EXPRESSION_NODE,
	PT_CLASS_EXECUTION_END_NODE,
	PT_CLASS_UNREACHABLE_STATEMENT_NODE,
	PT_CLASS_VAR_TAG_CHANGED_EXPRESSION_TYPE_NODE,
	PT_CLASS_PROPERTY_HOOK_STATEMENT_NODE,
	PT_CLASS_TEMPLATE_ARGUMENT_STATS,
	PT_CLASS_CLOSURE_WALK_TEMPLATE_TYPES,
	PT_CLASS_INVALIDATE_EXPR_NODE,
	/* the assignment handlers (AssignHandler.cpp, AssignOpHandler.cpp) */
	PT_CLASS_TERNARY_EXPR,
	PT_CLASS_BINARY_OP_MINUS,
	PT_CLASS_BINARY_OP_PLUS,
	PT_CLASS_BINARY_OP_NOT_IDENTICAL,
	PT_CLASS_ASSIGN_OP_CONCAT,
	PT_CLASS_ASSIGN_OP_BITWISE_AND,
	PT_CLASS_ASSIGN_OP_BITWISE_OR,
	PT_CLASS_ASSIGN_OP_BITWISE_XOR,
	PT_CLASS_ASSIGN_OP_DIV,
	PT_CLASS_ASSIGN_OP_MOD,
	PT_CLASS_ASSIGN_OP_PLUS,
	PT_CLASS_ASSIGN_OP_MINUS,
	PT_CLASS_ASSIGN_OP_MUL,
	PT_CLASS_ASSIGN_OP_POW,
	PT_CLASS_ASSIGN_OP_SHIFT_LEFT,
	PT_CLASS_ASSIGN_OP_SHIFT_RIGHT,
	PT_CLASS_EXISTING_ARRAY_DIM_FETCH,
	PT_CLASS_VARIABLE_ASSIGN_NODE,
	PT_CLASS_VIRTUAL_ASSIGN_NODE_CALLBACK,
	PT_CLASS_COALESCE_EXPRESSION_NODE,
	PT_CLASS_THROW_EXPR,
	PT_CLASS_NOOP_EXPRESSION_NODE,
	PT_CLASS_BLOCK_STMT,
	PT_CLASS_INTERFACE_STMT,
	PT_CLASS_ENUM_STMT,
	PT_CLASS_NODE_TO_REFLECTION,
	PT_CLASS_LOCATED_SOURCE,
	PT_CLASS_BETTER_REFLECTION_ENUM,
	PT_CLASS_IN_CLASS_METHOD_NODE,
	PT_CLASS_IN_FUNCTION_NODE,
	PT_CLASS_FUNCTION_RETURN_STATEMENTS_NODE,
	PT_CLASS_RETURN_AFTER_FINALLY_NODE,
	PT_CLASS_RETURN_STATEMENT,
	PT_CLASS_YIELD_STATEMENT,
	PT_CLASS_IN_CLASS_NODE,
	PT_CLASS_CLASS_PROPERTIES_NODE,
	PT_CLASS_CLASS_METHODS_NODE,
	PT_CLASS_CLASS_CONSTANTS_NODE,
	PT_CLASS_FILE_READER,
	PT_CLASS_DUMMY_CONSTRUCTOR_REFLECTION,
	PT_CLASS_GENERIC_TYPE_TEMPLATE_TRAVERSER,
	PT_CLASS_ALLOWED_CONSTANTS_RESULT,
	PT_CLASS_GENERIC_PARAMETERS_ACCEPTOR_RESOLVER,
	/* the function-call cluster (FuncCallHandler.cpp,
	 * FuncCallScopeEffectsHelper.cpp, FunctionReflectionAccess.cpp) */
	PT_CLASS_NATIVE_FUNCTION_REFLECTION,
	PT_CLASS_CLONE_EXPR,
	PT_CLASS_CLOSURE_RETURN_STATEMENTS_NODE,
	PT_CLASS_BETTER_REFLECTION_PROVIDER,
	PT_CLASS_NULLSAFE_PROPERTY_FETCH_EXPRESSION_NODE,
	PT_CLASS_PHP_VERSION,
	PT_CLASS_CLOSURE_PARAMETER_TYPES,
	PT_CLASS_IN_CLOSURE_NODE,
	PT_CLASS_IN_ARROW_FUNCTION_NODE,
	PT_CLASS_BOOLEAN_AND_NODE,
	PT_CLASS_BOOLEAN_OR_NODE,
	PT_CLASS_BINARY_OP_EXPR,
	PT_CLASS_BOOLEAN_NOT_EXPR,
	PT_CLASS_SMALLER_EXPR,
	PT_CLASS_SMALLER_OR_EQUAL_EXPR,
	PT_CLASS_GREATER_EXPR,
	PT_CLASS_GREATER_OR_EQUAL_EXPR,
	PT_CLASS_EQUAL_EXPR,
	PT_CLASS_NOT_EQUAL_EXPR,
	PT_CLASS_LOGICAL_XOR_EXPR,
	PT_CLASS_SPACESHIP_EXPR,
	PT_CLASS_CONCAT_EXPR,
	PT_CLASS_BITWISE_AND_EXPR,
	PT_CLASS_BITWISE_OR_EXPR,
	PT_CLASS_BITWISE_XOR_EXPR,
	PT_CLASS_DIV_EXPR,
	PT_CLASS_MOD_EXPR,
	PT_CLASS_MUL_EXPR,
	PT_CLASS_POW_EXPR,
	PT_CLASS_SHIFT_LEFT_EXPR,
	PT_CLASS_SHIFT_RIGHT_EXPR,
	PT_CLASS_PIPE_EXPR,
	/* the loop and control-flow statement handlers (WhileHandler.cpp,
	 * DoWhileHandler.cpp, ForHandler.cpp, SwitchHandler.cpp, TryCatchHandler.cpp,
	 * ForeachHandler.cpp) */
	PT_CLASS_BREAKLESS_WHILE_LOOP_NODE,
	PT_CLASS_DO_WHILE_LOOP_CONDITION_NODE,
	PT_CLASS_SWITCH_CONDITION_ARM,
	PT_CLASS_SWITCH_CONDITION_NODE,
	PT_CLASS_CATCH_TYPE_NODE,
	PT_CLASS_CATCH_WITH_UNTHROWN_EXCEPTION_NODE,
	PT_CLASS_FINALLY_EXIT_POINTS_NODE,
	/* ForeachHandler.cpp */
	PT_CLASS_IN_FOREACH_NODE,
	PT_CLASS_FOREACH_VALUE_BY_REF_EXPR,
	/* ClosureHandler.cpp, FuncCallHandler.cpp, and the handlers rebinding a variable */
	PT_CLASS_CLOSURE_BY_REF_USE_EXPR,
	PT_CLASS_PROPERTY_HOOK,
	PT_CLASS_IN_PROPERTY_HOOK_NODE,
	PT_CLASS_PROPERTY_HOOK_RETURN_STATEMENTS_NODE,
	PT_CLASS_LINE_ATTRIBUTES_VISITOR,
	PT_CLASS_TRAIT_USE_STMT,
	PT_CLASS_ENUM_CASE_STMT,
	PT_CLASS_TRAIT_USE_ADAPTATION_ALIAS,
	PT_CLASS_IN_TRAIT_NODE,
	PT_CLASS_USE_STMT,
	PT_CLASS_GROUP_USE_STMT,
	PT_CLASS_UNSET_OFFSET_EXPR,
	/* the unary, cast and string expression handlers */
	PT_CLASS_CAST_EXPR,
	PT_CLASS_CAST_STRING,
	PT_CLASS_CAST_UNSET,
	PT_CLASS_CAST_BOOL,
	PT_CLASS_CAST_INT,
	PT_CLASS_CAST_DOUBLE,
	PT_CLASS_CAST_ARRAY,
	PT_CLASS_CAST_OBJECT,
	PT_CLASS_UNARY_PLUS,
	PT_CLASS_BITWISE_NOT,
	PT_CLASS_INTERPOLATED_STRING_PART,
	/* the clone, eval, exit, include, print, shell-exec, throw,
	 * error-suppress and pipe handlers */
	PT_CLASS_EXIT_EXPR,
	PT_CLASS_PRINT_EXPR,
	PT_CLASS_SHELL_EXEC_EXPR,
	PT_CLASS_ERROR_SUPPRESS_EXPR,
	PT_CLASS_LITERAL_ARRAY_ITEM,
	PT_CLASS_LITERAL_ARRAY_NODE,
	PT_CLASS_ISSET_EXPRESSION_NODE,
	PT_CLASS_EMPTY_EXPRESSION_NODE,
	PT_CLASS_NULLSAFE_METHOD_CALL_EXPRESSION_NODE,
	PT_CLASS_EMPTY_EXPR,
	PT_CLASS_MATCH_EXPRESSION_ARM,
	PT_CLASS_MATCH_EXPRESSION_ARM_BODY,
	PT_CLASS_MATCH_EXPRESSION_ARM_CONDITION,
	PT_CLASS_MATCH_EXPRESSION_NODE,
	PT_CLASS_ARRAY_ITEM,
	PT_CLASS_ASSERT_TAG,
	PT_CLASS_RESOLVED_PHP_DOC_BLOCK,
	PT_CLASS_MAGIC_CONST_FILE,
	PT_CLASS_MAGIC_CONST_DIR,
	PT_CLASS_MAGIC_CONST_LINE,
	PT_CLASS_MAGIC_CONST_CLASS,
	PT_CLASS_MAGIC_CONST_NAMESPACE,
	PT_CLASS_MAGIC_CONST_METHOD,
	PT_CLASS_MAGIC_CONST_FUNCTION,
	PT_CLASS_MAGIC_CONST_TRAIT,
	PT_CLASS_MAGIC_CONST_PROPERTY,
	PT_CLASS_TEMPLATE_TAG,
	PT_CLASS_SCOPE,
	PT_CLASS_ADAPTER_REFLECTION_PARAMETER,
	PT_CLASS_ADAPTER_REFLECTION_FUNCTION,
	PT_CLASS_BETTER_REFLECTION_CONSTANT,
	PT_CLASS_TEMPLATE_ARGUMENT_SOLVER,
	/* the BetterReflection adapter readers (BetterReflectionAccess.cpp) */
	PT_CLASS_BETTER_REFLECTION_METHOD,
	PT_CLASS_ADAPTER_REFLECTION_PROPERTY,
	PT_CLASS_BETTER_REFLECTION_PROPERTY,
	PT_CLASS_BETTER_REFLECTION_NAMED_TYPE,
	PT_CLASS_BETTER_REFLECTION_PARAMETER,
	PT_CLASS_INTERNAL_LOCATED_SOURCE,
	PT_CLASS_BETTER_REFLECTION_CLASS_CONSTANT,
	/* the Name readers (NameNodeAccess.cpp) */
	PT_CLASS_RELATIVE_NAME,
	PT_CLASS_ITERABLE_HELPER,
	PT_CLASS_CLOSURE_CALL_CONTEXT_MATCHER,
	PT_CLASS_CLASS_CONSTANT_PATTERN_RESOLVER,
	/* the dependencies of the handlers' results */
	PT_CLASS_DEPENDENCY_TYPES,
	/* the compound arms of Type::toNativePhpTypeNode() */
	PT_CLASS_NATIVE_PHP_TYPE_NODE_HELPER,
	/* the class names of Type::toPhpDocNode() and how describe() prints them */
	PT_CLASS_FULLY_QUALIFIED_NAME_NODE,
	PT_CLASS_TYPE_NODE_DESCRIBER,
	/* the null array_map() passes for the shorter arrays */
	PT_CLASS_ARRAY_MAP_CALLBACK_PARAMETER_TYPES,
	/* the result cache's record of what a declaration's resolution looked up */
	PT_CLASS_VALUE_DEPENDENCY_COLLECTOR,
	/* the closure parameters of a partial function application */
	PT_CLASS_PARTIAL_FUNCTION_APPLICATION_PARAMETERS,
	/* the callee of a closure created from a callable, and the replay of its calls */
	PT_CLASS_CLOSURE_ORIGIN,
	PT_CLASS_CLOSURE_ORIGIN_CALL_REPLAY,
	/* tryUnion() of HasOffsetValueType, tryIntersect() of ConstantArrayType, OversizedArrayType, ArrayType and IterableType */
	PT_CLASS_ARRAY_ALGEBRA,
	/* tryUnion() of IntersectionType */
	PT_CLASS_INTERSECTION_ALGEBRA,
	/* tryIntersect() of GenericClassStringType */
	PT_CLASS_CLASS_STRING_ALGEBRA,
	/* the string refinements ScalarUnion merges: StringRefinement::ofConstant() and ::toType() */
	PT_CLASS_STRING_REFINEMENT,
	PT_CLASS_OBJECT_ALIAS_EXPR,
	PT_CLASS_TEMPLATE_DECLARATION_TYPE_NODE,
	PT_CLASS_OFFSET_WRITE_BASE_EXPR,
	PT_CLASS_TEMPLATE_SELF_REFERENCE_TYPE,
	PT_CLASS_RECURSIVE_TYPE,
	PT_CLASS_RECURSIVE_TYPE_REFERENCE,
	PT_CLASS_ESCAPED_CONST_EXPR_STRING_NODE,
	PT_CLASS_UNION_TYPE_CLASS_CONSTANT_REFLECTION,
	PT_CLASS_UNION_TYPE_METHOD_REFLECTION,
	PT_CLASS_UNION_TYPE_PROPERTY_REFLECTION,
	/* the references VariableCopyVisitor looks for */
	PT_CLASS_STATIC_VAR,
	PT_CLASS_CLOSURE_USE,
	PT_CLASS_COUNT
};

/* Resolves a configured/default class; throws and returns NULL on failure. */
zend_class_entry *pt_class(int idx);
/* pt_class() without autoloading: the class when it is already declared
 * (cached like pt_class()'s), NULL with no exception when it is not — what
 * an `instanceof` against an undeclared class sees; throws only when the
 * key has neither a configured nor a default name */
zend_class_entry *pt_class_loaded(int idx);

/* Each CombinationsHelper combination, without materializing the product.
 * The consumer borrows one list for the duration of the call and returns
 * false to stop; false from the outer helper means it stopped. */
using pt_combination_consumer = bool (*)(zval *combination, void *context);
bool pt_combinations_helper_for_each(zval *arrays, pt_combination_consumer consumer, void *context);


/* Called by Runtime::configure() */
PT_CORE_API void pt_class_map_configure(zend_string *key, zend_string *value);

/* Fills return_value with key => default FQCN (or null) for every
 * pt_class_refs entry — Runtime::classRefs(), backing the smoke test's
 * structural checks against the generated class map. */
PT_CORE_API void pt_class_refs_dump(zval *return_value);

/* }}} */

/* {{{ globals (NTS; the extension targets the CLI like the analysis itself) */

struct pt_globals_t {
	zval trinary_yes;
	zval trinary_maybe;
	zval trinary_no;
	bool trinary_inited;
	pt_class_ref class_refs[PT_CLASS_COUNT];
	/* TrustedTypes.cpp: the filename prefix armed by Runtime::trustTypesUnder()
	 * (empty = off) */
	size_t trusted_types_prefix_len;
	char trusted_types_prefix[MAXPATHLEN + 16];
};

extern pt_globals_t pt_globals;
PT_CORE_API pt_globals_t *pt_core_globals();
#ifdef PHPSTANTURBO_ABI_IMPL
#define pt_globals (*pt_core_globals())
#endif

#define PT_G(v) (pt_globals.v)

/* the PHPStan\Type\Type interface — pt_class(PT_CLASS_TYPE) with its cached
 * hit inline; NULL with an Error pending when it cannot be resolved */
inline zend_class_entry *pt_ce_type_interface()
{
	zend_class_entry *ce = PT_G(class_refs)[PT_CLASS_TYPE].ce;
	return EXPECTED(ce != NULL) ? ce : pt_class(PT_CLASS_TYPE);
}

/* a string literal as the (chars, length) argument pair of the by-name helpers */
#define PT_LC(literal) literal, sizeof(literal) - 1

/* per-request lifecycle, wired to PHP-CPP's onRequest/onIdle */
void pt_support_rinit();
void pt_support_rshutdown();

/* }}} */

/* {{{ module-startup registrations
 *
 * Each file registers its classes from a function it defines with
 * PT_MINIT_REGISTRATION(pt_register_foo) { ... }: the macro links the
 * function into a list when the extension is loaded, and MINIT runs the
 * list in name order (pt_minit_registrations_run()) — a new file needs no
 * edit anywhere else. The order is free: the shadowing classes are only
 * recorded at startup and declared at activation, each parent first
 * (Shadow.cpp), and the internal helper classes name no other class. */

struct pt_minit_registration {
	const char *name;
	void (*run)();
	pt_minit_registration *next;

	/* links itself into the name-ordered list; the objects are file-statics
	 * constructed while the extension is loaded, before MINIT */
	pt_minit_registration(const char *name, void (*run)()) noexcept;
};

PT_CORE_API void pt_minit_registrations_run();

/* the module hooks of the shared core, called by main.cpp */
PT_CORE_API void pt_core_rinit();
PT_CORE_API void pt_core_rshutdown();
PT_CORE_API void pt_core_mshutdown();

#define PT_MINIT_REGISTRATION(fn) \
	static ZEND_COLD void fn(); \
	static pt_minit_registration fn##_minit_registration{#fn, &fn}; \
	static ZEND_COLD void fn()

/* }}} */

/* {{{ native class entries (registered in the per-class files) */

extern zend_class_entry *pt_ce_trinary;
extern zend_class_entry *pt_ce_expr_type_holder;
extern zend_class_entry *pt_ce_cond_expr_holder;
extern zend_class_entry *pt_ce_type_combinator_cache;
extern zend_class_entry *pt_ce_accepts_result;
extern zend_class_entry *pt_ce_is_super_type_of_result;
/* the shadowing Type classes (BooleanType.cpp, ConstantBooleanType.cpp,
 * IntegerType.cpp, ConstantIntegerType.cpp, IntegerRangeType.cpp,
 * StringType.cpp, ConstantStringType.cpp, ClassStringType.cpp,
 * GenericClassStringType.cpp) */
extern zend_class_entry *pt_ce_boolean_type;
extern zend_class_entry *pt_ce_constant_boolean_type;
extern zend_class_entry *pt_ce_integer_type;
extern zend_class_entry *pt_ce_constant_integer_type;
extern zend_class_entry *pt_ce_integer_range_type;
extern zend_class_entry *pt_ce_string_type;
extern zend_class_entry *pt_ce_constant_string_type;
extern zend_class_entry *pt_ce_class_string_type;
extern zend_class_entry *pt_ce_generic_class_string_type;
/* FloatType.cpp, ConstantFloatType.cpp, NullType.cpp, VoidType.cpp */
extern zend_class_entry *pt_ce_float_type;
extern zend_class_entry *pt_ce_constant_float_type;
extern zend_class_entry *pt_ce_float_range_type;
extern zend_class_entry *pt_ce_null_type;
extern zend_class_entry *pt_ce_void_type;
/* the never/mixed family (NeverType.cpp, MixedType.cpp, StrictMixedType.cpp) */
extern zend_class_entry *pt_ce_never_type;
extern zend_class_entry *pt_ce_mixed_type;
extern zend_class_entry *pt_ce_strict_mixed_type;
/* the object family (ObjectWithoutClassType.cpp, StaticType.cpp,
 * ThisType.cpp, GenericStaticType.cpp, ObjectShapeType.cpp,
 * NonexistentParentClassType.cpp) */
extern zend_class_entry *pt_ce_object_without_class_type;
extern zend_class_entry *pt_ce_static_type;
extern zend_class_entry *pt_ce_this_type;
extern zend_class_entry *pt_ce_generic_static_type;
extern zend_class_entry *pt_ce_object_shape_type;
extern zend_class_entry *pt_ce_nonexistent_parent_class_type;

/* registration hooks, called from the extension's onStartup. ZEND_COLD on
 * each declaration: they run once per process, so the compiler optimises
 * them for size and moves them out of the hot text. That covers only their
 * own bodies — the method handlers they register are separate functions
 * whose addresses escape, and keep their normal optimisation. */
/* Shadow.cpp — Runtime::activateShadowing() */
bool pt_shadow_activate(HashTable *twinFiles, zend_string *prefix);
bool pt_shadow_is_active();
/* ce is the shadowed class nativeCe (or a subclass) — under the prefixed
 * activation of the differential tests, where nativeCe is PHPStanTurbo\<Short>
 * and a PHP collaborator creates the real-named PHP twin, that twin counts
 * too. realName is the shadowed class's real name. */
[[nodiscard]] bool pt_shadow_instanceof(zend_class_entry *ce, zend_class_entry *nativeCe, const char *realName, size_t realNameLen);

void pt_integer_range_type_rinit();
void pt_is_super_type_of_result_rinit();
void pt_is_super_type_of_result_rshutdown();
void pt_accepts_result_rinit();
void pt_accepts_result_rshutdown();

/* per-request hooks of individual classes */
void pt_node_traverser_rinit();
void pt_node_traverser_rshutdown();
void pt_scope_ops_rinit();
void pt_scope_ops_rshutdown();
void pt_type_combinator_cache_rinit();
void pt_type_combinator_cache_rshutdown();

/* module-shutdown backstop: destroys the arena mapping if the run skipped
 * ArenaCache::destroy() on a graceful exit */
void pt_arena_mshutdown();

/* Runtime::enablePharForkGuard() — privatizes the phar archive's fd cursor
 * in pcntl_fork()ed children via pthread_atfork (see PharForkGuard.cpp);
 * a no-op on Windows */
PT_CORE_API void pt_phar_fork_guard_register(zend_string *path);

/* Runtime::trustTypesUnder() — arms the optimizer pass that drops the
 * engine's argument and return type checks from scripts under the prefix
 * (see TrustedTypes.cpp); false when opcache's pass registration is not
 * available */
bool pt_trusted_types_set_prefix(zend_string *prefix);

/* }}} */

/* {{{ TrinaryLogic values and singletons */

#define PT_TRI_YES 3
#define PT_TRI_MAYBE 1
#define PT_TRI_NO 0

/* TrinaryLogic::and() / or() of two PT_TRI_* values (yes > maybe > no) */
static constexpr zend_long pt_trinary_and(zend_long a, zend_long b) { return a < b ? a : b; }
static constexpr zend_long pt_trinary_or(zend_long a, zend_long b) { return a > b ? a : b; }

#define PT_TRI_PROP_VALUE 0
#define PT_ETH_PROP_EXPR 0
#define PT_ETH_PROP_TYPE 1
#define PT_ETH_PROP_CERTAINTY 2
#define PT_ETH_PROP_NARROWED_FROM 3
#define PT_ETH_PROP_VALUE_ID 4
#define PT_CEH_PROP_CONDS 0
#define PT_CEH_PROP_TYPEHOLDER 1

/* Returns the singleton for the given value (instances of the shadowing
 * TrinaryLogic class). Borrowed zval; callers must copy. */
zval *pt_trinary_singleton(zend_long value);

static zend_always_inline zend_long pt_trinary_value(zend_object *obj)
{
	return Z_LVAL_P(OBJ_PROP_NUM(obj, PT_TRI_PROP_VALUE));
}

static zend_always_inline zend_long pt_holder_certainty_value(zend_object *holder)
{
	return pt_trinary_value(Z_OBJ_P(OBJ_PROP_NUM(holder, PT_ETH_PROP_CERTAINTY)));
}

/* $holder->valueId, 0 for null (no ID is 0) */
static zend_always_inline zend_long pt_holder_value_id(zend_object *holder)
{
	zval *valueId = OBJ_PROP_NUM(holder, PT_ETH_PROP_VALUE_ID);
	return Z_TYPE_P(valueId) == IS_LONG ? Z_LVAL_P(valueId) : 0;
}

/* }}} */

/* {{{ userland callback helpers */

/* the engine's "Call to undefined method X::y()" Error for a by-name call
 * (lcname: the lowercase name the natives call by) */
ZEND_COLD void pt_throw_undefined_method(zend_class_entry *ce, const char *lcname, size_t len);
/* the method of ce by lowercase name; NULL with that Error pending */
zend_function *pt_find_method(zend_class_entry *ce, const char *lcname, size_t len);
bool pt_call_type_equals(zval *type_a, zval *type_b);
bool pt_types_identical_or_equal(zval *type_a, zval *type_b);
/* TypeCombinator::<lcname>($a, $b) */
bool pt_type_combinator_binary(const char *lcname, size_t len, zval *type_a, zval *type_b, zval *result);
/* $type->describe(VerbosityLevel::precise()) */
bool pt_type_describe_precise(zval *type, zval *result);
void pt_throw_should_not_happen();

/* the per-request AcceptsResult / IsSuperTypeOfResult singletons for a
 * PT_TRI_* value (createYes()/createMaybe()/createNo() with no reasons —
 * createFromBoolean() maps to the yes/no ones); owned copy in *out, false =
 * pending exception (AcceptsResult.cpp / IsSuperTypeOfResult.cpp) */
bool pt_accepts_result_singleton(zval *out, zend_long value);
bool pt_is_super_type_of_result_singleton(zval *out, zend_long value);
/* $self->and($other) on two AcceptsResult instances; false = pending
 * exception (AcceptsResult.cpp) */
[[nodiscard]] bool pt_accepts_result_and(zval *out, zval *self, zval *other);
/* new AcceptsResult($trinary, $reasons); $reasons is owned and consumed;
 * false = pending exception (AcceptsResult.cpp) */
[[nodiscard]] bool pt_accepts_result_create(zval *out, zval *trinary, zval *reasons);
/* ->result's trinary value of a native result object; -1 with an Error
 * pending for an object that skipped its constructor (AcceptsResult.cpp) */
[[nodiscard]] zend_long pt_result_value(zend_object *object);

/* new BooleanType() / new ConstantBooleanType($value) — instances of the
 * shadowing classes (BooleanType.cpp / ConstantBooleanType.cpp); false =
 * pending exception */
bool pt_boolean_type_new(zval *out);
bool pt_constant_boolean_type_new(zval *out, bool value);
/* the $value of an instance of the shadowing ConstantBooleanType; false
 * with an Error pending when uninitialized */
bool pt_constant_boolean_type_value(zend_object *object, bool &out);

/* new IntegerType() / new ConstantIntegerType($value) — instances of the
 * shadowing classes (IntegerType.cpp / ConstantIntegerType.cpp); false =
 * pending exception */
bool pt_integer_type_new(zval *out);
bool pt_constant_integer_type_new(zval *out, zend_long value);
/* the $value of an instance of the shadowing ConstantIntegerType; false
 * with an Error pending when uninitialized */
bool pt_constant_integer_type_value(zend_object *object, zend_long &out);

/* new StringType() / new ClassStringType() / new ConstantStringType($value,
 * $isClassString) — instances of the shadowing classes (StringType.cpp /
 * ClassStringType.cpp / ConstantStringType.cpp; $value borrowed); false =
 * pending exception */
bool pt_string_type_new(zval *out);
bool pt_class_string_type_new(zval *out);
bool pt_constant_string_type_new(zval *out, zend_string *value, bool isClassString = false);

/* new FloatType() / new ConstantFloatType($value) / new NullType() /
 * new VoidType() — instances of the shadowing classes (FloatType.cpp /
 * ConstantFloatType.cpp / NullType.cpp / VoidType.cpp); false = pending
 * exception */
[[nodiscard]] bool pt_float_type_new(zval *out);
bool pt_constant_float_type_new(zval *out, double value);
bool pt_null_type_new(zval *out);
bool pt_void_type_new(zval *out);
/* new NeverType($isExplicit) / new MixedType($isExplicitMixed, $subtractedType)
 * — instances of the shadowing classes (NeverType.cpp / MixedType.cpp;
 * $subtractedType borrowed, NULL for null); false = pending exception */
[[nodiscard]] bool pt_never_type_new(zval *out, bool isExplicit = false);
bool pt_mixed_type_new(zval *out, bool isExplicitMixed = false, zval *subtractedType = NULL);
/* MixedType::isBareMixed($type, $level), $level NULL for VerbosityLevel::value();
 * false = pending exception */
[[nodiscard]] bool pt_mixed_type_is_bare_mixed(zval *type, zval *level, bool &out);
/* new ObjectWithoutClassType($subtractedType) / new StaticType($classReflection,
 * $subtractedType) / new ThisType($classReflection, $subtractedType) /
 * new GenericStaticType($classReflection, $types, $subtractedType, $variances)
 * / new ObjectShapeType($properties, $optionalProperties) /
 * new NonexistentParentClassType() — instances of the shadowing classes
 * (arguments borrowed, NULL for null); false = pending exception */
[[nodiscard]] bool pt_object_without_class_type_new(zval *out, zval *subtractedType = NULL);
bool pt_static_type_new(zval *out, zval *classReflection, zval *subtractedType = NULL);
bool pt_this_type_new(zval *out, zval *classReflection, zval *subtractedType = NULL);
bool pt_generic_static_type_new(zval *out, zval *classReflection, zval *types, zval *subtractedType, zval *variances);
bool pt_object_shape_type_new(zval *out, zval *properties, zval *optionalProperties);
bool pt_nonexistent_parent_class_type_new(zval *out);

/* }}} */

/* {{{ dual string/int key hashtable helpers
 *
 * Expression tables are keyed by printed expression strings, but PHP converts
 * numeric-string keys to integer keys on write, so table operations must
 * handle both key kinds like PHP array ops do.
 */

static zend_always_inline zval *pt_ht_find(HashTable *ht, zend_string *skey, zend_ulong idx)
{
	return skey != NULL ? zend_hash_find(ht, skey) : zend_hash_index_find(ht, idx);
}

static zend_always_inline bool pt_ht_exists(HashTable *ht, zend_string *skey, zend_ulong idx)
{
	return skey != NULL ? zend_hash_exists(ht, skey) : zend_hash_index_exists(ht, idx);
}

static zend_always_inline void pt_ht_add_new(HashTable *ht, zend_string *skey, zend_ulong idx, zval *val)
{
	if (skey != NULL) {
		zend_hash_add_new(ht, skey, val);
	} else {
		zend_hash_index_add_new(ht, idx, val);
	}
}

static zend_always_inline void pt_ht_update(HashTable *ht, zend_string *skey, zend_ulong idx, zval *val)
{
	if (skey != NULL) {
		zend_hash_update(ht, skey, val);
	} else {
		zend_hash_index_update(ht, idx, val);
	}
}

static zend_always_inline void pt_ht_del(HashTable *ht, zend_string *skey, zend_ulong idx)
{
	if (skey != NULL) {
		zend_hash_del(ht, skey);
	} else {
		zend_hash_index_del(ht, idx);
	}
}

/* }}} */

/* {{{ node class info, attributes, keys, findFirst */

typedef struct _pt_node_class_info {
	uint32_t *subnode_offsets;
	uint32_t subnode_count; /* UINT32_MAX: not resolvable */
	int32_t attributes_offset;
	int32_t name_offset;
	bool is_variable;
	/* the printer's dispatch kind (getType(), a short List_ counted as an
	 * Array_ since both print alike), as a small id; 0 = not resolved yet */
	uint32_t print_kind;
} pt_node_class_info;

#define PT_HAS_SUBNODES(info) ((info)->subnode_offsets != NULL && (info)->subnode_count != UINT32_MAX)

/* cheap info (offsets/flags); does not resolve subnodes */
pt_node_class_info *pt_get_node_class_info(zend_class_entry *ce);
/* resolves subnode offsets on first sight of an instance */
pt_node_class_info *pt_node_class_info_for_object(zend_object *obj);

int32_t pt_instance_prop_offset(zend_class_entry *ce, const char *name, size_t len);

/* cached attribute-name strings, created lazily per request */
extern zend_string *pt_str_cache_printer;
extern zend_string *pt_str_contains_super_global;
extern zend_string *pt_str_contains_call;
extern zend_string *pt_str_array_map_args;
extern zend_string *pt_str_start_file_pos;
void pt_init_strs();

zval *pt_node_attribute(zend_object *node, zend_string *name);
/* pt_node_class_info::print_kind of the node's class, resolved on first use;
 * 0 with an exception pending */
uint32_t pt_node_print_kind(zend_object *node);
bool pt_node_set_attribute(zend_object *node, zend_string *name, zval *value);

/* the shadowing ExprPrinter (ExprPrinter.cpp) — the miss half of
 * ExprPrinter::printExpr(): $exprPrinter->printer->prettyPrintExpr($node)
 * plus the cache write, for a caller that has already taken the Variable
 * and attribute-cache fast paths. The native body for the shadowing
 * ExprPrinter, the twin's printExpr() (which re-takes those fast paths, to
 * the same result) for anything else. Returned string owned by caller; NULL
 * on failure (exception thrown). */
extern zend_class_entry *pt_ce_expr_printer;
zend_string *pt_expr_printer_print_uncached(zval *exprPrinter, zend_object *node);

/* Expression key for the node (MutatingScope::getNodeKey semantics); the
 * ExprPrinter is called on cache misses. Returned string owned by caller;
 * NULL on failure (exception thrown). */
zend_string *pt_node_key(zend_object *node, zval *expr_printer);

typedef struct _pt_find_ctx {
	zend_class_entry *target_ce;
	zend_string *invalidate_str;
	zval *expr_printer;
	bool is_this;
	zval *scope;
	zval class_reflection;
	bool class_reflection_fetched;
	bool failed;
} pt_find_ctx;

typedef bool (*pt_node_matcher)(zend_object *node, void *ctx);

zend_object *pt_find_first_recursive(zend_object *node, pt_node_matcher matcher, void *ctx);

bool pt_is_superglobal_name(zend_string *name);
/* CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME-cached superglobal scan */
bool pt_expr_contains_superglobal(zend_object *expr);

/* }}} */

/* {{{ natively dispatched node visitors */

/*
 * Node visitors the native NodeTraverser dispatches in C++ instead of
 * crossing into the engine once per node: the PHPStan\Parser\*Visitor ports
 * whose enterNode()/leaveNode() always return null and whose beforeTraverse()
 * only resets state. Each native visitor registers its entry from its MINIT
 * registrar; NodeTraverser's per-traverse visitor plan looks the entry up by
 * class entry and calls the function pointers directly, so a visitor that
 * only reacts to one node type costs a type check instead of a PHP frame.
 *
 * A NULL hook falls back to the engine call — the table is an optimisation,
 * never the definition of what the visitor does (the PHP twin is).
 */
typedef bool (*pt_visitor_node_fn)(zend_object *visitor, zend_object *node); /* false = pending exception */
typedef void (*pt_visitor_reset_fn)(zend_object *visitor);

typedef struct _pt_native_visitor {
	/* the shadowing class's entry, filled at activation (reg::Class::shadow()) */
	zend_class_entry **ce;
	pt_visitor_node_fn enter;
	pt_visitor_node_fn leave;
	pt_visitor_reset_fn before;
} pt_native_visitor;

/* MINIT only; the entry must outlive the process (a file-static) */
void pt_native_visitor_register(const pt_native_visitor *entry);
/* NULL when the class is not one of the natively dispatched visitors */
const pt_native_visitor *pt_native_visitor_for(zend_class_entry *ce);
/* drops the class-entry index; called per request and after activation
 * declared the shadowing classes */
PT_CORE_API void pt_native_visitor_index_reset();

/* }}} */

/* {{{ ExpressionTypeHolder helpers (no zpp; used by holders and ScopeOps) */

bool pt_check_holder(zval *zv);
/* creates an instance of the shadowing ExpressionTypeHolder class */
void pt_holder_create(zval *result, zval *expr, zval *type, zend_long certainty);
/* the same with the type of the value narrowing refined into $type (NULL or a
 * null zval for a value of its own) */
void pt_holder_create_narrowed(zval *result, zval *expr, zval *type, zend_long certainty, zval *narrowed_from);
/* $holder->narrow($expr, $type, $certainty) */
void pt_holder_narrow(zval *holder, zval *expr, zval *type, zend_long certainty, zval *result);
bool pt_holder_and(zval *a, zval *b, zval *result);
/* $holder->generalize($other, $type); false = pending exception */
bool pt_holder_generalize(zval *holder, zval *other, zval *type, zval *result);
bool pt_holder_equals(zval *a, zval *b, bool *out);
bool pt_holder_equal_types(zval *a, zval *b, bool *out);
/* ExpressionTypeHolder::createValueId() */
zend_long pt_holder_create_value_id();
/* ExpressionTypeHolder::createForeachValueId() */
static zend_always_inline zend_long pt_holder_create_foreach_value_id(zend_object *foreach, bool isKey)
{
	return -2 * (zend_long) foreach->handle - (isKey ? 1 : 0);
}
/* ExpressionTypeHolder::isForeachKeyValueId(), 0 for null */
static zend_always_inline bool pt_holder_is_foreach_key_value_id(zend_long value_id)
{
	return value_id < 0 && value_id % 2 != 0;
}
/* $holder->withValueId($valueId), 0 for null */
void pt_holder_with_value_id(zval *holder, zend_long value_id, zval *result);
/* $holder->joinValueId($ours, $theirs, $joinedValueIds) */
void pt_holder_join_value_id(zval *holder, zval *ours, zval *theirs, HashTable *joined_value_ids, zval *result);

/* ConditionalExpressionHolder::getKey() builder, shared with ScopeOps */
zend_string *pt_ceh_key_build(HashTable *conds, zval *type_holder);
/* the two parts of a single-condition key, which concatenated equal pt_ceh_key_build(): "<expr>=<type>" and " => <type> (<certainty>)" */
zend_string *pt_ceh_key_condition_part(zend_string *key_str, zend_ulong kidx, zval *holder);
zend_string *pt_ceh_key_target_part(zval *type_holder);

/* calls a (possibly private) method on the scope, coercing result to bool */
bool pt_call_scope_bool(zval *scope, const char *lcname, size_t len, uint32_t argc, zval *argv, bool *out);

/* }}} */

/* merged from the parallel port branch */
/* the array family (ArrayType.cpp, NonEmptyArrayType.cpp,
 * AccessoryArrayListType.cpp, OversizedArrayType.cpp, HasOffsetType.cpp,
 * HasOffsetValueType.cpp) */
extern zend_class_entry *pt_ce_array_type;
extern zend_class_entry *pt_ce_non_empty_array_type;
extern zend_class_entry *pt_ce_accessory_array_list_type;
extern zend_class_entry *pt_ce_oversized_array_type;
extern zend_class_entry *pt_ce_has_offset_type;
extern zend_class_entry *pt_ce_has_offset_value_type;
/* new ArrayType($keyType, $itemType) / new NonEmptyArrayType() /
 * new AccessoryArrayListType() / new OversizedArrayType() /
 * new HasOffsetType($offsetType) / new HasOffsetValueType($offsetType, $valueType)
 * — instances of the shadowing classes (ArrayType.cpp and the accessory
 * files; the Type arguments borrowed, checked as the twins' typed
 * parameters check them); false = pending exception */
[[nodiscard]] bool pt_array_type_new(zval *out, zval *keyType, zval *itemType);
bool pt_non_empty_array_type_new(zval *out);
bool pt_accessory_array_list_type_new(zval *out);
bool pt_oversized_array_type_new(zval *out);
bool pt_has_offset_type_new(zval *out, zval *offsetType);
bool pt_has_offset_value_type_new(zval *out, zval *offsetType, zval *valueType);

/* the string accessory family (AccessoryNumericStringType.cpp,
 * AccessoryNonEmptyStringType.cpp, AccessoryNonFalsyStringType.cpp,
 * AccessoryLiteralStringType.cpp, AccessoryLowercaseStringType.cpp,
 * AccessoryUppercaseStringType.cpp, AccessoryDecimalIntegerStringType.cpp)
 * and the member accessories (HasMethodType.cpp, HasPropertyType.cpp) */
extern zend_class_entry *pt_ce_accessory_numeric_string_type;
extern zend_class_entry *pt_ce_accessory_non_empty_string_type;
extern zend_class_entry *pt_ce_accessory_non_falsy_string_type;
extern zend_class_entry *pt_ce_accessory_literal_string_type;
extern zend_class_entry *pt_ce_accessory_lowercase_string_type;
extern zend_class_entry *pt_ce_accessory_uppercase_string_type;
extern zend_class_entry *pt_ce_accessory_decimal_integer_string_type;
extern zend_class_entry *pt_ce_has_method_type;
extern zend_class_entry *pt_ce_has_property_type;
/* new AccessoryNumericStringType() / new AccessoryNonEmptyStringType() /
 * new AccessoryNonFalsyStringType() / new AccessoryLiteralStringType() /
 * new AccessoryLowercaseStringType() / new AccessoryUppercaseStringType() /
 * new AccessoryDecimalIntegerStringType($inverse) /
 * new HasMethodType($methodName) / new HasPropertyType($propertyName) —
 * instances of the shadowing classes (the string arguments borrowed); false
 * = pending exception */
[[nodiscard]] bool pt_accessory_numeric_string_type_new(zval *out);
bool pt_accessory_non_empty_string_type_new(zval *out);
bool pt_accessory_non_falsy_string_type_new(zval *out);
bool pt_accessory_literal_string_type_new(zval *out);
bool pt_accessory_lowercase_string_type_new(zval *out);
bool pt_accessory_uppercase_string_type_new(zval *out);
bool pt_accessory_decimal_integer_string_type_new(zval *out, bool inverse = false);
bool pt_has_method_type_new(zval *out, zend_string *methodName);
bool pt_has_property_type_new(zval *out, zend_string *propertyName);

/* merged from the parallel port branch */
/* the object family (ObjectType.cpp, GenericObjectType.cpp, EnumCaseObjectType.cpp) */
extern zend_class_entry *pt_ce_object_type;
extern zend_class_entry *pt_ce_generic_object_type;
extern zend_class_entry *pt_ce_enum_case_object_type;
void pt_object_type_rinit();
void pt_object_type_rshutdown();
/* TypeTraverser.cpp: the traversals a bailout left in progress */
void pt_type_traverser_rshutdown();
/* new ObjectType($className, $subtractedType, $classReflection) / new
 * GenericObjectType($mainType, $types, $subtractedType, $classReflection,
 * $variances) / new EnumCaseObjectType($className, $enumCaseName,
 * $classReflection) — instances of the shadowing classes (ObjectType.cpp /
 * GenericObjectType.cpp / EnumCaseObjectType.cpp; every argument borrowed,
 * NULL for a null or a default); false = pending exception */
[[nodiscard]] bool pt_object_type_new(zval *out, zend_string *className, zval *subtractedType = NULL, zval *classReflection = NULL);
bool pt_generic_object_type_new(zval *out, zend_string *mainType, zval *types, zval *subtractedType = NULL, zval *classReflection = NULL, zval *variances = NULL);
bool pt_enum_case_object_type_new(zval *out, zend_string *className, zend_string *enumCaseName, zval *classReflection = NULL);

/* merged from the parallel port branch */
/* the callable family (IterableType.cpp, CallableType.cpp, ClosureType.cpp) */
extern zend_class_entry *pt_ce_iterable_type;
extern zend_class_entry *pt_ce_callable_type;
extern zend_class_entry *pt_ce_closure_type;
/* new IterableType($keyType, $itemType) / new CallableType($parameters,
 * $returnType, $variadic, $templateTypeMap, $resolvedTemplateTypeMap,
 * $templateTags, $isPure, $assertions) / new ClosureType($parameters,
 * $returnType, $variadic, $templateTypeMap, $resolvedTemplateTypeMap,
 * $callSiteVarianceMap, $templateTags, $throwPoints, $impurePoints,
 * $invalidateExpressions, $usedVariables, $acceptsNamedArguments,
 * $mustUseReturnValue, $assertions, $isStatic) — instances of the shadowing
 * classes (IterableType.cpp / CallableType.cpp / ClosureType.cpp; every
 * argument borrowed, NULL for a null or a default — the twins' `?array`
 * and `?Type` parameters at null decide isCommonCallable); false = pending
 * exception */
[[nodiscard]] bool pt_iterable_type_new(zval *out, zval *keyType, zval *itemType);
bool pt_callable_type_new(zval *out, zval *parameters = NULL, zval *returnType = NULL, bool variadic = true, zval *templateTypeMap = NULL, zval *resolvedTemplateTypeMap = NULL, zval *templateTags = NULL, zval *isPure = NULL, zval *assertions = NULL);
bool pt_closure_type_new(zval *out, zval *parameters = NULL, zval *returnType = NULL, bool variadic = true, zval *templateTypeMap = NULL, zval *resolvedTemplateTypeMap = NULL, zval *callSiteVarianceMap = NULL, zval *templateTags = NULL, zval *throwPoints = NULL, zval *impurePoints = NULL, zval *invalidateExpressions = NULL, zval *usedVariables = NULL, zval *acceptsNamedArguments = NULL, zval *mustUseReturnValue = NULL, zval *assertions = NULL, zval *isStatic = NULL, zval *byRefUseTypes = NULL, zval *origin = NULL, zval *thisMarker = NULL);

/* merged from the parallel port branch */
/* the array-shape type (ConstantArrayType.cpp) */
extern zend_class_entry *pt_ce_constant_array_type;
/* new ConstantArrayType($keyTypes, $valueTypes, $nextAutoIndexes = [0],
 * $optionalKeys = [], $isList = null, $unsealed = null) — an instance of the
 * shadowing class, the arguments borrowed and checked as the twin's typed
 * parameters check them; NULL stands for a parameter left at its default;
 * false = pending exception */
[[nodiscard]] bool pt_constant_array_type_new(zval *out, zval *keyTypes, zval *valueTypes, zval *nextAutoIndexes = NULL, zval *optionalKeys = NULL, zval *isList = NULL, zval *unsealed = NULL, bool keyOrderKnown = true);
/* ConstantArrayType::isValidIdentifier($value); false = pending exception */
[[nodiscard]] bool pt_constant_array_type_is_valid_identifier(zend_string *value, bool &out);

/* merged from the parallel port branch */
/* the compound family (UnionType.cpp, BenevolentUnionType.cpp,
 * IntersectionType.cpp) */
extern zend_class_entry *pt_ce_union_type;
extern zend_class_entry *pt_ce_benevolent_union_type;
extern zend_class_entry *pt_ce_intersection_type;
/* new UnionType($types, $normalized) / new BenevolentUnionType($types,
 * $normalized) / new IntersectionType($types) — instances of the shadowing
 * classes ($types borrowed, checked as the twins' `array` parameters and
 * constructors check it — fewer than two members throw); false = pending
 * exception */
[[nodiscard]] bool pt_union_type_new(zval *out, zval *types, bool normalized = false);
bool pt_benevolent_union_type_new(zval *out, zval *types, bool normalized = false);
bool pt_intersection_type_new(zval *out, zval *types);

/* merged from the parallel port branch */
/* the Type-kernel helper classes (TypeTraverser.cpp, VerbosityLevel.cpp,
 * RecursionGuard.cpp, FiniteTypeSet.cpp) */
extern zend_class_entry *pt_ce_type_traverser;
extern zend_class_entry *pt_ce_verbosity_level;
extern zend_class_entry *pt_ce_recursion_guard;
extern zend_class_entry *pt_ce_finite_type_set;
/* TypeTraverser::map($type, $cb) — $cb a TypeTraverserCallable or any
 * callable (borrowed); false = pending exception */
[[nodiscard]] bool pt_type_traverser_map(zval *out, zval *type, zval *cb);
/* TypeTraverser::mapMemoized($type, $cb); false = pending exception */
[[nodiscard]] bool pt_type_traverser_map_memoized(zval *out, zval *type, zval *cb);
/* $traverse($type) for the `callable $traverse` a TypeTraverser callback
 * receives: the native traverser's traverseInternal() directly when it is
 * its own [$traverser, 'traverseInternal'] array, any other callable
 * through the engine; false = pending exception */
[[nodiscard]] bool pt_type_traverser_traverse(zval *out, zval *traverse, zval *type);
/* the twin's private level constants */
#define PT_VERBOSITY_LEVEL_TYPE_ONLY 1
#define PT_VERBOSITY_LEVEL_VALUE 2
#define PT_VERBOSITY_LEVEL_PRECISE 3
#define PT_VERBOSITY_LEVEL_CACHE 4
/* VerbosityLevel::typeOnly() / value() / precise() / cache() for a
 * PT_VERBOSITY_LEVEL_* value — the twin's singletons, held in its static
 * properties; borrowed zval, callers copy; NULL = pending exception */
[[nodiscard]] zval *pt_verbosity_level_singleton(zend_long value);
/* $level->getLevelValue(): the slot of a native instance, the method of
 * anything else (the PHP twin declared next to the native class in the
 * differential tests); false = pending exception */
[[nodiscard]] bool pt_verbosity_level_value_of(zval *level, zend_long &out);
/* VerbosityLevel::getRecommendedLevelByType($acceptingType, $acceptedType)
 * ($acceptedType NULL for null); false = pending exception */
[[nodiscard]] bool pt_verbosity_level_recommended(zval *out, zval *acceptingType, zval *acceptedType);
/* RecursionGuard::run($type, $callback) / runOnObjectIdentity($type,
 * $callback) — $callback any callable (borrowed); false = pending exception */
[[nodiscard]] bool pt_recursion_guard_run(zval *out, zval *type, zval *callback);
bool pt_recursion_guard_run_on_object_identity(zval *out, zval *type, zval *callback);
/* whether RecursionGuard::$context is non-empty (or unreadable) — the
 * TypeCombinatorCache memo stays out while it is */
bool pt_recursion_guard_active();
/* FiniteTypeSet::create($types) (the set or null in *out) and
 * FiniteTypeSet::key($type) (a string or null in *out); false = pending
 * exception */
[[nodiscard]] bool pt_finite_type_set_create(zval *out, zval *types);
bool pt_finite_type_set_key(zval *out, zval *type);

/* merged from the parallel port branch */
/* the small Type classes (ErrorType.cpp, CircularTypeAliasErrorType.cpp,
 * AbsorbedTemplateArgumentType.cpp, NonAcceptingNeverType.cpp,
 * StringAlwaysAcceptingObjectWithToStringType.cpp,
 * StringNeverAcceptingObjectWithToStringType.cpp, ResourceType.cpp) */
extern zend_class_entry *pt_ce_error_type;
extern zend_class_entry *pt_ce_circular_type_alias_error_type;
extern zend_class_entry *pt_ce_absorbed_template_argument_type;
extern zend_class_entry *pt_ce_non_accepting_never_type;
extern zend_class_entry *pt_ce_string_always_accepting_object_with_to_string_type;
extern zend_class_entry *pt_ce_string_never_accepting_object_with_to_string_type;
extern zend_class_entry *pt_ce_resource_type;
/* new ErrorType($reason) / new CircularTypeAliasErrorType($reason) / new
 * AbsorbedTemplateArgumentType($reason) ($reason borrowed, NULL for the
 * twins' null default) / new NonAcceptingNeverType() / new
 * StringAlwaysAcceptingObjectWithToStringType() / new
 * StringNeverAcceptingObjectWithToStringType() / new ResourceType() —
 * instances of the shadowing classes; false = pending exception */
[[nodiscard]] bool pt_error_type_new(zval *out, zend_string *reason = NULL);
bool pt_circular_type_alias_error_type_new(zval *out, zend_string *reason = NULL);
bool pt_absorbed_template_argument_type_new(zval *out, zend_string *reason = NULL);
bool pt_non_accepting_never_type_new(zval *out);
bool pt_string_always_accepting_object_with_to_string_type_new(zval *out);
bool pt_string_never_accepting_object_with_to_string_type_new(zval *out);
bool pt_resource_type_new(zval *out);
/* the body of ErrorType::__construct($reason) on the object (its own
 * $reason slot, then MixedType's constructor body), for the children's
 * inherited constructor; $reason borrowed, NULL for null */
void pt_error_type_construct(zend_object *self, zend_string *reason);
/* the static type helpers (TypeUtils.cpp) */
extern zend_class_entry *pt_ce_type_utils;
/* the native-type decision helpers (TypehintHelper.cpp) */
extern zend_class_entry *pt_ce_typehint_helper;

/* merged from the parallel port branch */
/* $scope->services->exprPrinter (MutatingScope.cpp); NULL with an Error
 * pending, an UNDEF zval when $services is unwritten */
zval *pt_mutating_scope_expr_printer(zval *scope);

/* facts about what a type contains, remembered on the type object (types
 * are immutable) — each fact one bit, its "known" bit the next one up
 * (TypeCombinatorCache.cpp): pt_type_cached_fact() answers 1 / 0, or -1
 * when not known (or the object carries no header); pt_type_cache_fact()
 * records it */
enum : uint32_t
{
	PT_TYPE_FACT_CONTAINS_STATIC = 1u << 0,
	PT_TYPE_FACT_CONTAINS_TEMPLATE = 1u << 2,
};
int pt_type_cached_fact(zend_object *type, uint32_t fact);
void pt_type_cache_fact(zend_object *type, uint32_t fact, bool holds);

namespace zv { class Val; }
/* A copy of a node's attributes without its printed expression key
 * (ExprPrinter::ATTRIBUTE_CACHE_KEY): a node built from another node's
 * attributes must not inherit that node's key. The array is separated only
 * when the key is present; a non-array passes through. */
zv::Val pt_attributes_without_expression_key(zval *attributes);
/* TypeCombinator::<lcname>(...$args) (TypeCombinator.cpp) — the public
 * entry points answered in C++ (union, joinValues, intersect, remove,
 * removeNull, addNull, containsNull, removeFalsey, removeTruthy, widen),
 * anything else through the class entry; the arguments borrowed; UNDEF =
 * pending exception */
zv::Val pt_type_combinator_call(const char *lcname, size_t len, uint32_t argc, zval *argv);
/* the same with the arguments spread from a PHP array
 * (`TypeCombinator::union(...$types)`) */
zv::Val pt_type_combinator_call_spread(const char *lcname, size_t len, HashTable *args);
/* the hot entry points directly: TypeCombinator::union(...$types) /
 * intersect(...$types) (memoized when the twin's $cacheEnabled says so) /
 * remove($fromType, $typeToRemove) / removeNull($type) / addNull($type) /
 * containsNull($type) (false = pending exception), and the unmemoized
 * doUnion() / doIntersect() / doRemove() bodies TypeCombinatorCache
 * computes a miss with; the arguments borrowed; UNDEF = pending exception */
zv::Val pt_type_combinator_union(uint32_t argc, zval *argv);
/* TypeCombinator::joinValues(...$types); UNDEF = pending exception */
zv::Val pt_type_combinator_join_values(uint32_t argc, zval *argv);
/* TypeCombinator::joinNarrowedValues($types, $narrowedFromTypes) of argc
 * types and the narrowedFrom zval at the same index (null or UNDEF for none);
 * UNDEF = pending exception */
zv::Val pt_type_combinator_join_narrowed_values(uint32_t argc, zval *types, zval *narrowedFromTypes);
zv::Val pt_type_combinator_intersect(uint32_t argc, zval *argv);
zv::Val pt_type_combinator_remove(zval *fromType, zval *typeToRemove);
zv::Val pt_type_combinator_remove_null(zval *type);
zv::Val pt_type_combinator_add_null(zval *type);
bool pt_type_combinator_contains_null(zval *type, bool &out);
zv::Val pt_type_combinator_do_union(uint32_t argc, zval *argv);
zv::Val pt_type_combinator_do_intersect(uint32_t argc, zval *argv);
zv::Val pt_type_combinator_do_remove(zval *fromType, zval *typeToRemove);
/* TypeCombinator::widen($type) (UNDEF = pending exception) and
 * ::countConstantArrayValueTypes($types) over argc types (-1 = pending
 * exception) */
zv::Val pt_type_combinator_widen(zval *type);
zend_long pt_type_combinator_count_constant_array_value_types(uint32_t argc, zval *argv);
/* TypeCombinatorCache::union(...$types) / intersect(...$types) /
 * remove($fromType, $typeToRemove) / clearCache() (TypeCombinatorCache.cpp):
 * the memoized operations, the arguments borrowed; UNDEF = pending
 * exception */
zv::Val pt_type_combinator_cache_union(uint32_t argc, zval *argv);
zv::Val pt_type_combinator_cache_intersect(uint32_t argc, zval *argv);
zv::Val pt_type_combinator_cache_remove(zval *fromType, zval *typeToRemove);
void pt_type_combinator_cache_clear();
PT_CORE_API void pt_type_combinator_cache_adopt_class(zend_class_entry *ce, const char *realName);

/* merged from the parallel port branch */
/* merged from the parallel port branch */
/* the template-type helper classes (TemplateTypeVariance.cpp,
 * TemplateTypeVarianceMap.cpp, TemplateTypeMap.cpp, TemplateTypeScope.cpp,
 * TemplateTypeReference.cpp, TemplateTypeHelper.cpp) */
extern zend_class_entry *pt_ce_template_type_variance;
extern zend_class_entry *pt_ce_template_type_variance_map;
extern zend_class_entry *pt_ce_template_type_map;
extern zend_class_entry *pt_ce_template_type_scope;
extern zend_class_entry *pt_ce_template_type_reference;
extern zend_class_entry *pt_ce_template_type_helper;
/* the twin's private variance constants */
#define PT_TEMPLATE_TYPE_VARIANCE_INVARIANT 1
#define PT_TEMPLATE_TYPE_VARIANCE_COVARIANT 2
#define PT_TEMPLATE_TYPE_VARIANCE_CONTRAVARIANT 3
#define PT_TEMPLATE_TYPE_VARIANCE_STATIC 4
#define PT_TEMPLATE_TYPE_VARIANCE_BIVARIANT 5
/* TemplateTypeVariance::create*() for a PT_TEMPLATE_TYPE_VARIANCE_* value —
 * the twin's singletons, held in its static $registry; borrowed zval,
 * callers copy; NULL = pending exception */
[[nodiscard]] zval *pt_template_type_variance_singleton(zend_long value);
/* the $value of a variance instance: the slot of a native instance, the
 * is-queries of anything else (the PHP twin declared next to the native
 * class in the differential tests); false = pending exception */
[[nodiscard]] bool pt_template_type_variance_value_of(zval *variance, zend_long &out);
/* $self->compose($other) — natively for a native $self, through the
 * method otherwise; false = pending exception */
[[nodiscard]] bool pt_template_type_variance_compose(zval *out, zval *self, zval *other);
/* TemplateTypeVarianceMap::createEmpty() / new TemplateTypeVarianceMap($variances)
 * — the twin's singleton (held in its static $empty) and a fresh instance
 * ($variances borrowed, checked as the twin's `array` parameter); false =
 * pending exception */
bool pt_template_type_variance_map_empty(zval *out);
bool pt_template_type_variance_map_new(zval *out, zval *variances);
/* TemplateTypeMap::createEmpty() / new TemplateTypeMap($types,
 * $lowerBoundTypes) — the twin's singleton (held in its static $empty) and
 * a fresh instance (the arrays borrowed, checked as the twin's `array`
 * parameters; the second one, stored as the upper bounds, NULL for the
 * default []); false = pending exception */
[[nodiscard]] bool pt_template_type_map_empty(zval *out);
bool pt_template_type_map_new(zval *out, zval *types, zval *upperBoundTypes = NULL);
/* new TemplateTypeScope($className, $functionName) — the twin's private
 * constructor behind its create*() factories (NULL for null, the strings
 * borrowed); false = pending exception */
[[nodiscard]] bool pt_template_type_scope_new(zval *out, zend_string *className, zend_string *functionName);
/* $self->equals($other) — natively for two native scopes, through the
 * method otherwise; false = pending exception */
[[nodiscard]] bool pt_template_type_scope_equals(zval *self, zval *other, bool &out);
/* new TemplateTypeReference($type, $positionVariance) (both borrowed,
 * checked as the twin's typed parameters check them); false = pending
 * exception */
[[nodiscard]] bool pt_template_type_reference_new(zval *out, zval *type, zval *positionVariance);
/* $scope->equals(TemplateTypeScope::createWithAnonymousFunction()) —
 * natively for a native scope, through the scope's own class otherwise;
 * false = pending exception */
[[nodiscard]] bool pt_template_type_scope_is_anonymous(zval *scope, bool &out);
/* $scope->isArrayKey() — natively for a native scope, through the method
 * otherwise; false = pending exception */
[[nodiscard]] bool pt_template_type_scope_is_array_key(zval *scope, bool &out);

/* merged from the parallel port branch */
/* merged from the parallel port branch */
/* the late-resolvable family (KeyOfType.cpp, ValueOfType.cpp,
 * OffsetAccessType.cpp, ClassConstantAccessType.cpp, NewObjectType.cpp,
 * ConditionalType.cpp, ConditionalTypeForParameter.cpp,
 * LateResolvableArrayShapeType.cpp) and the observation-pass marker
 * (UnresolvedTemplateArgumentType.cpp) */
extern zend_class_entry *pt_ce_key_of_type;
extern zend_class_entry *pt_ce_value_of_type;
extern zend_class_entry *pt_ce_offset_access_type;
extern zend_class_entry *pt_ce_class_constant_access_type;
extern zend_class_entry *pt_ce_new_object_type;
extern zend_class_entry *pt_ce_conditional_type;
extern zend_class_entry *pt_ce_conditional_type_for_parameter;
extern zend_class_entry *pt_ce_late_resolvable_array_shape_type;
extern zend_class_entry *pt_ce_unresolved_template_argument_type;
/* new KeyOfType($type) / new ValueOfType($type) / new OffsetAccessType($type,
 * $offset) / new ClassConstantAccessType($type, $constantName) / new
 * NewObjectType($type) / new ConditionalType($subject, $target, $if, $else,
 * $negated) / new ConditionalTypeForParameter($parameterName, $target, $if,
 * $else, $negated) / LateResolvableArrayShapeType::create($items, $unsealed,
 * $kind) ($unsealed NULL for null) / new UnresolvedTemplateArgumentType($site,
 * $templateType, $initialType) ($initialType NULL for null) — instances of
 * the shadowing classes (every argument borrowed, checked as the twins'
 * typed parameters check them); false = pending exception */
[[nodiscard]] bool pt_key_of_type_new(zval *out, zval *type);
bool pt_value_of_type_new(zval *out, zval *type);
bool pt_offset_access_type_new(zval *out, zval *type, zval *offset);
bool pt_class_constant_access_type_new(zval *out, zval *type, zend_string *constantName);
bool pt_new_object_type_new(zval *out, zval *type);
bool pt_conditional_type_new(zval *out, zval *subject, zval *target, zval *ifType, zval *elseType, bool negated);
bool pt_conditional_type_for_parameter_new(zval *out, zend_string *parameterName, zval *target, zval *ifType, zval *elseType, bool negated);
/* ConditionalTypeForParameter::resolveInType($type, fn ($name) => $passedArgs[$name] ?? null); UNDEF = pending exception */
zv::Val pt_conditional_type_for_parameter_resolve_in_type_with_args(zval *type, zval *passedArgs);
/* ConditionalTypeForParameter::resolveInType($type, $getSubjectType); UNDEF = pending exception */
zv::Val pt_conditional_type_for_parameter_resolve_in_type(zval *type, zval *getSubjectType);
/* $type->narrowTemplateType($templateType) for a ConditionalTypeForParameter; UNDEF = pending exception */
zv::Val pt_conditional_type_for_parameter_narrow_template_type(zval *type, zval *templateType);
bool pt_late_resolvable_array_shape_type_create(zval *out, zval *items, zval *unsealed, zend_string *kind);
bool pt_unresolved_template_argument_type_new(zval *out, zval *site, zval *templateType, zval *initialType);
/* ClosureSignatureInference::isClosureSignatureMarker($marker) /
 * isReturnMarker($marker) on an instance of the shadowing class; false =
 * pending exception */
[[nodiscard]] bool pt_unresolved_template_argument_type_is_closure_signature(zval *marker, bool &out);
[[nodiscard]] bool pt_unresolved_template_argument_type_is_closure_return(zval *marker, bool &out);
/* $marker->getSite() (borrowed; NULL = pending exception) / ->getTemplateName() (UNDEF = pending exception) */
zval *pt_unresolved_template_argument_type_site(zval *marker);
zv::Val pt_unresolved_template_argument_type_get_template_name(zval *marker);
/* $marker->getInitialType() (the type or PHP null) / ->getDelegate() /
 * ->withInitialType($initialType) ($initialType NULL for null) and
 * UnresolvedTemplateArgumentType::unwrapBare($type), on instances of the
 * shadowing class; UNDEF = pending exception */
zv::Val pt_unresolved_template_argument_type_get_initial_type(zval *marker);
zv::Val pt_unresolved_template_argument_type_get_delegate(zval *marker);
zv::Val pt_unresolved_template_argument_type_with_initial_type(zval *marker, zval *initialType);
zv::Val pt_unresolved_template_argument_type_unwrap_bare(zval *type);


/* merged from the parallel port branch */
/* the template family (TemplateTypeArgumentStrategy.cpp,
 * TemplateTypeParameterStrategy.cpp, the Template*Type.cpp files) */
extern zend_class_entry *pt_ce_template_type_argument_strategy;
extern zend_class_entry *pt_ce_template_type_parameter_strategy;
extern zend_class_entry *pt_ce_template_array_type;
extern zend_class_entry *pt_ce_template_benevolent_union_type;
extern zend_class_entry *pt_ce_template_boolean_type;
extern zend_class_entry *pt_ce_template_constant_array_type;
extern zend_class_entry *pt_ce_template_constant_float_type;
extern zend_class_entry *pt_ce_template_constant_integer_type;
extern zend_class_entry *pt_ce_template_constant_string_type;
extern zend_class_entry *pt_ce_template_float_range_type;
extern zend_class_entry *pt_ce_template_float_type;
extern zend_class_entry *pt_ce_template_generic_object_type;
extern zend_class_entry *pt_ce_template_integer_range_type;
extern zend_class_entry *pt_ce_template_integer_type;
extern zend_class_entry *pt_ce_template_intersection_type;
extern zend_class_entry *pt_ce_template_iterable_type;
extern zend_class_entry *pt_ce_template_mixed_type;
extern zend_class_entry *pt_ce_template_null_type;
extern zend_class_entry *pt_ce_template_object_shape_type;
extern zend_class_entry *pt_ce_template_object_type;
extern zend_class_entry *pt_ce_template_object_without_class_type;
extern zend_class_entry *pt_ce_template_strict_mixed_type;
extern zend_class_entry *pt_ce_template_string_type;
extern zend_class_entry *pt_ce_template_union_type;
/* new TemplateTypeArgumentStrategy() / new TemplateTypeParameterStrategy()
 * / new Template<X>Type($scope, $templateTypeStrategy, $templateTypeVariance,
 * $name, $bound, $default) — instances of the shadowing classes (every
 * argument borrowed, $default NULL or IS_NULL for null, $bound checked
 * against the twin's bound class); false = pending exception */
[[nodiscard]] bool pt_template_type_argument_strategy_new(zval *out);
bool pt_template_type_parameter_strategy_new(zval *out);
bool pt_template_array_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_benevolent_union_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_boolean_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_constant_array_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_constant_float_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_constant_integer_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_constant_string_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_float_range_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_float_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_generic_object_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_integer_range_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_integer_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_intersection_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_iterable_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_mixed_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_null_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_object_shape_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_object_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_object_without_class_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_strict_mixed_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_string_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
bool pt_template_union_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);
/* the static template helpers (TemplateTypeFactory.cpp,
 * TypeProjectionHelper.cpp) */
extern zend_class_entry *pt_ce_template_type_factory;
extern zend_class_entry *pt_ce_type_projection_helper;
namespace zv { class Val; }
/* TypeProjectionHelper::describe($type, $variance, $level) ($variance NULL
 * or IS_NULL for null); an owned string, UNDEF = pending exception */
zv::Val pt_type_projection_helper_describe(zval *type, zval *variance, zval *level);

/* merged from the parallel port branch */
/* merged from the parallel port branch */
/* the Type-namespace helper classes (ConstantArrayTypeBuilder.cpp,
 * UnionTypeHelper.cpp, ConstantTypeHelper.cpp, StaticTypeFactory.cpp,
 * TypeResult.cpp, CallableTypeHelper.cpp) and the late-resolvable
 * GetTemplateTypeType (GetTemplateTypeType.cpp) */
extern zend_class_entry *pt_ce_constant_array_type_builder;
extern zend_class_entry *pt_ce_union_type_helper;
extern zend_class_entry *pt_ce_constant_type_helper;
extern zend_class_entry *pt_ce_static_type_factory;
extern zend_class_entry *pt_ce_type_result;
extern zend_class_entry *pt_ce_callable_type_helper;
extern zend_class_entry *pt_ce_get_template_type_type;
/* the twin's `static $falsey` & co. — the memoized types StaticTypeFactory
 * hands out, held per request */
void pt_static_type_factory_rinit();
void pt_static_type_factory_rshutdown();
/* the twin's public const ARRAY_COUNT_LIMIT — the one place the native
 * code reads it from (the class constant is declared with the same value) */
#define PT_CONSTANT_ARRAY_TYPE_BUILDER_ARRAY_COUNT_LIMIT 256
/* ConstantArrayTypeBuilder::createEmpty() / createFromConstantArray($array)
 * ($array borrowed, checked as the twin's typed parameter); UNDEF = pending
 * exception */
zv::Val pt_constant_array_type_builder_create_empty();
zv::Val pt_constant_array_type_builder_create_from_constant_array(zval *array);
/* $builder->setOffsetValueType($offsetType, $valueType, $optional) /
 * ->makeUnsealed($keyType, $valueType) / ->degradeToGeneralArray($oversized)
 * / ->getArray() — natively for a native builder, through the method
 * otherwise ($offsetType NULL or IS_NULL for null, the Types borrowed);
 * false / UNDEF = pending exception */
[[nodiscard]] bool pt_constant_array_type_builder_set_offset_value_type(zval *builder, zval *offsetType, zval *valueType, bool optional = false);
bool pt_constant_array_type_builder_make_unsealed(zval *builder, zval *keyType, zval *valueType);
/* $builder->makeKeyOrderKnown(); false = pending exception */
[[nodiscard]] bool pt_constant_array_type_builder_make_key_order_known(zval *builder);
/* if ($array->isKeyOrderKnown()) { $builder->makeKeyOrderKnown(); } ($array
 * a borrowed ConstantArrayType); false = pending exception */
[[nodiscard]] bool pt_constant_array_type_builder_keep_key_order_of(zval *builder, zval *array);
/* $builder->forgetKeyOrder(); false = pending exception */
[[nodiscard]] bool pt_constant_array_type_builder_forget_key_order(zval *builder);
[[nodiscard]] bool pt_constant_array_type_builder_merge_unsealed(zval *builder, zval *keyType, zval *valueType);
bool pt_constant_array_type_builder_degrade_to_general_array(zval *builder, bool oversized = false);
zv::Val pt_constant_array_type_builder_get_array(zval *builder);
/* UnionTypeHelper::sortTypes($types) ($types a borrowed list of Types);
 * UNDEF = pending exception */
zv::Val pt_union_type_helper_sort_types(zval *types);
/* ConstantTypeHelper::getTypeFromValue($value) ($value borrowed); UNDEF =
 * pending exception */
zv::Val pt_constant_type_helper_get_type_from_value(zval *value);
/* StaticTypeFactory::falsey() / truthy() — copies of the memoized types;
 * UNDEF = pending exception */
zv::Val pt_static_type_factory_falsey();
zv::Val pt_static_type_factory_truthy();
/* new TypeResult($type, $reasons) (both borrowed, checked as the twin's
 * typed parameters); UNDEF = pending exception */
zv::Val pt_type_result_new(zval *type, zval *reasons);
/* CallableTypeHelper::isParametersAcceptorSuperTypeOf($ours, $theirs,
 * $treatMixedAsAny, $strictTypes) (the acceptors borrowed); UNDEF = pending
 * exception */
zv::Val pt_callable_type_helper_is_parameters_acceptor_super_type_of(zval *ours, zval *theirs, bool treatMixedAsAny, bool strictTypes = true);
/* new GetTemplateTypeType($type, $ancestorClassName, $templateTypeName)
 * (borrowed); UNDEF = pending exception */
zv::Val pt_get_template_type_type_new(zval *type, zend_string *ancestorClassName, zend_string *templateTypeName);

/* TemplateKeyOfType.cpp */
extern zend_class_entry *pt_ce_template_key_of_type;
/* new TemplateKeyOfType($scope, $templateTypeStrategy, $templateTypeVariance,
 * $name, $bound, $default) — an instance of the shadowing class (every
 * argument borrowed, $default NULL or IS_NULL for null, $bound checked
 * against KeyOfType); false = pending exception */
[[nodiscard]] bool pt_template_key_of_type_new(zval *out, zval *scope, zval *strategy, zval *variance, zend_string *name, zval *bound, zval *defaultType);

/* ScopeContext.cpp — $scope->isInClass() / ->getClassReflection() for
 * native callers: when the scope is exactly a MutatingScope (or a subclass
 * inheriting both bodies) holding a native ScopeContext, the answer comes
 * out of the context's $classReflection slot, otherwise the PHP method
 * decides; the per-request slot cache is reset by the rinit */
void pt_scope_access_rinit();
/* $scope->isInClass() (coerced to bool) / ->getClassReflection(); false /
 * UNDEF = pending exception */
[[nodiscard]] bool pt_scope_is_in_class(zend_object *scope, bool &out);
zv::Val pt_scope_get_class_reflection(zend_object *scope);

/* MutatingScope.cpp — $scope->isInExpressionAssign($expr) / ->isInTrait() /
 * ->isInAnonymousFunction() / ->getFunction() for native callers: the native
 * body while the scope's method is MutatingScope's own handler, the method
 * by name otherwise; false / UNDEF = pending exception */
[[nodiscard]] bool pt_mutating_scope_is_in_expression_assign(zend_object *scope, zend_object *expr, bool &out);
bool pt_mutating_scope_is_in_trait(zend_object *scope, bool &out);
bool pt_mutating_scope_is_in_anonymous_function(zend_object *scope, bool &out);
zv::Val pt_mutating_scope_get_function(zend_object *scope);

/* ScopeContext.cpp: the shadowing class entry, and the $classReflection
 * slot of one of its instances (borrowed; IS_NULL outside a class) */
extern zend_class_entry *pt_ce_scope_context;
zval *pt_scope_context_class_reflection(zend_object *context);

/* LruCache.cpp */
extern zend_class_entry *pt_ce_lru_cache;
/* new LruCache($maxCount, $maxWeight, $weightEvictionFloorCount) — an
 * instance of the shadowing class; false = pending exception */
[[nodiscard]] bool pt_lru_cache_new(zval *out, zend_long maxCount = 0, zend_long maxWeight = 0, zend_long weightEvictionFloorCount = 0);
/* $cache->get($key) / ->set($key, $value, $weight) / ->replace($key,
 * $value) / ->count() / ->all() — natively for a native cache, through the
 * method otherwise ($key and $value borrowed); UNDEF / false / -1 = pending
 * exception */
zv::Val pt_lru_cache_get(zval *cache, zend_string *key);
zv::Val pt_lru_cache_set(zval *cache, zend_string *key, zval *value, zend_long weight);
bool pt_lru_cache_replace(zval *cache, zend_string *key, zval *value);
zend_long pt_lru_cache_count(zval *cache);
zv::Val pt_lru_cache_all(zval *cache);

/* {{{ ReflectionAccess.cpp: slot readers of the PHP reflection provider */

void pt_reflection_access_rinit();
/* ReflectionProviderStaticAccessor::getInstance() — the registered provider
 * out of the static slot; the method (which throws) while none is
 * registered; UNDEF = pending exception */
zv::Val pt_reflection_provider_instance();
/* $provider->hasClass($className) / ->getClass($className) — the memoized
 * answer of a MemoizingReflectionProvider, the method on a miss or on any
 * other provider; false / UNDEF = pending exception */
[[nodiscard]] bool pt_reflection_provider_has_class(zend_object *provider, zval *className, bool &out);
zv::Val pt_reflection_provider_has_class_zv(zend_object *provider, zval *className);
zv::Val pt_reflection_provider_get_class(zend_object *provider, zval *className);
/* the members of the ClassReflectionExtensionRegistry the native
 * ClassReflection asks for, each naming the registry property holding it and
 * the twin's getter */
enum pt_registry_member
{
	PT_REGISTRY_PHP_CLASS_REFLECTION_EXTENSION = 0,
	PT_REGISTRY_METHODS_EXTENSIONS,
	PT_REGISTRY_PROPERTIES_EXTENSIONS,
	PT_REGISTRY_REQUIRE_EXTENDS_METHODS_EXTENSION,
	PT_REGISTRY_REQUIRE_EXTENDS_PROPERTIES_EXTENSION,
	PT_REGISTRY_ALLOWED_SUB_TYPES_EXTENSIONS,
	PT_REGISTRY_MEMBER_COUNT
};
/* $provider->getRegistry()-><getter>() — both hops out of property slots for
 * the classes the twins declare, the methods for anything else; UNDEF =
 * pending exception */
zv::Val pt_class_reflection_extension_registry_member(zend_object *provider, pt_registry_member member);

/* }}} */

/* {{{ the shadowing reflection value classes (UnresolvableTypeHelper.cpp,
 * NativeParameterReflection.cpp, CalledOnTypeUnresolved{Method,Property}PrototypeReflection.cpp,
 * CallbackUnresolved{Method,Property}PrototypeReflection.cpp) */

extern zend_class_entry *pt_ce_unresolvable_type_helper;
extern zend_class_entry *pt_ce_native_parameter_reflection;
extern zend_class_entry *pt_ce_called_on_type_unresolved_method_prototype_reflection;
extern zend_class_entry *pt_ce_called_on_type_unresolved_property_prototype_reflection;
extern zend_class_entry *pt_ce_callback_unresolved_method_prototype_reflection;
extern zend_class_entry *pt_ce_callback_unresolved_property_prototype_reflection;

/* new <Class>(...$argv) — instances of the shadowing classes over values
 * as PHP code hands them (borrowed): directly when the arguments already
 * have the constructor's parameter types, through its parameter parsing
 * otherwise; UNDEF = pending exception */
zv::Val pt_native_parameter_reflection_new(uint32_t argc, zval *argv);
zv::Val pt_called_on_type_unresolved_method_prototype_reflection_new(uint32_t argc, zval *argv);
zv::Val pt_called_on_type_unresolved_property_prototype_reflection_new(uint32_t argc, zval *argv);
zv::Val pt_callback_unresolved_method_prototype_reflection_new(uint32_t argc, zval *argv);
zv::Val pt_callback_unresolved_property_prototype_reflection_new(uint32_t argc, zval *argv);

/* }}} */

/* the native MutatingScope (MutatingScope.cpp): PHPStan\Analyser\MutatingScope
 * itself once activateShadowing() ran, NULL before that */
extern zend_class_entry *pt_ce_mutating_scope;
/* forgets the internal scope factory's slot offsets */
void pt_mutating_scope_rinit();
/* the file / traitReflection slots of a native ScopeContext, next to
 * pt_scope_context_class_reflection() (ScopeContext.cpp) */
zval *pt_scope_context_file(zend_object *context);
zval *pt_scope_context_trait_reflection(zend_object *context);
/* ScopeOps::hasVariableType($scope, $variableName) /
 * ScopeOps::hasExpressionType($scope, $node, $exprPrinter) natively
 * (ScopeOps.cpp); the TrinaryLogic singleton, UNDEF = pending exception */
zv::Val pt_scope_ops_has_variable_type(zval *scope, zend_string *variableName);
zv::Val pt_scope_ops_has_expression_type(zval *scope, zend_object *node, zval *exprPrinter);
/* StaticTypeFactory::argc() / argv() — copies of the memoized types;
 * UNDEF = pending exception */
zv::Val pt_static_type_factory_argc();
zv::Val pt_static_type_factory_argv();
/* StaticTypeFactory::generalOffsetAccessibleType() /
 * intOffsetAccessibleType() — copies of the memoized types; UNDEF =
 * pending exception */
zv::Val pt_static_type_factory_general_offset_accessible();
zv::Val pt_static_type_factory_int_offset_accessible();
/* ScopeOps::getTypeFromCache($scope, $node, $key) /
 * ScopeOps::expressionTypeByKey($scope, $node, $exprString) natively
 * (ScopeOps.cpp), for the native MutatingScope's getType() / resolveType():
 * the memoized type (null on a miss, *keyOut the owned node key either
 * way, NULL only with an exception pending) / the tracked type of a
 * certainty-yes holder (null otherwise); UNDEF = pending exception */
zv::Val pt_scope_ops_get_type_from_cache(zval *scope, zend_object *node, zend_string **keyOut);
zv::Val pt_scope_ops_expression_type_by_key(zval *scope, zend_object *node, zend_string *exprString);
/* ScopeOps::scopeWith() / ::invalidateExpressionEntries() /
 * ::invalidateMethodsOnExpression() / ::getIntertwinedRefRootVariableName()
 * natively (ScopeOps.cpp), for the native MutatingScope's assignment and
 * invalidation family; UNDEF = pending exception */
zv::Val pt_scope_ops_scope_with(zval *scope, HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions, HashTable *currentlyAssignedExpressions, HashTable *currentlyAllowedUndefinedExpressions, HashTable *inFunctionCallsStack, bool inFirstLevelStatement, bool afterExtractCall);
zv::Val pt_scope_ops_invalidate_expression_entries(zval *scope, zval *exprPrinter, zend_string *exprStringToInvalidate, zval *expressionToInvalidate, bool requireMoreCharacters, zval *invalidatingClass, HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions, bool keepPropertyFetches, HashTable *preservedPropertyNames = NULL, zval *writtenArrayKey = NULL);
/* ScopeOps::getLiteralArrayKeyType(); null for a non-literal offset, UNDEF = pending exception */
zv::Val pt_scope_ops_get_literal_array_key_type(zend_object *expr);
zv::Val pt_scope_ops_invalidate_methods_on_expression(zval *exprPrinter, zend_string *exprStringToInvalidate, HashTable *expressionTypes, HashTable *nativeExpressionTypes, HashTable *conditionalExpressions);
zv::Val pt_scope_ops_intertwined_ref_root_variable_name(zend_object *expr);
zv::Val pt_scope_ops_match_conditional_expressions(HashTable *conditionalExpressions, HashTable *specifiedExpressions);
zv::Val pt_scope_ops_merge_variable_holders(HashTable *ourVariableTypeHolders, HashTable *theirVariableTypeHolders, HashTable *differingKeys, HashTable *joinedValueIds);
zv::Val pt_scope_ops_finish_merge(HashTable *mergedExpressionTypes, HashTable *ourExpressionTypes, HashTable *theirExpressionTypes, HashTable *ourNativeExpressionTypes, HashTable *theirNativeExpressionTypes, HashTable *joinedValueIds);
zv::Val pt_scope_ops_intersect_conditional_expressions(HashTable *ourConditionalExpressions, HashTable *theirConditionalExpressions);
zv::Val pt_scope_ops_create_conditional_expressions(HashTable *conditionalExpressions, HashTable *ourExpressionTypes, HashTable *theirExpressionTypes, HashTable *mergedExpressionTypes, HashTable *differingKeys);
bool pt_scope_ops_should_invalidate_expression(zval *scope, zval *exprPrinter, zend_string *exprStringToInvalidate, zval *exprToInvalidate, zend_object *expr, zend_string *exprString, bool requireMoreCharacters, zval *invalidatingClass, bool keepPropertyFetches, HashTable *preservedPropertyNames, bool *failed, zval *writtenArrayKey = NULL);
/* the shadowing ExpressionResultStorage (ExpressionResultStorage.cpp) — new
 * ExpressionResultStorage(), $storage->findExpressionResult($expr) and
 * $storage->duplicate(): the native bodies for a native storage, the
 * methods of anything else (the PHP twin under the prefixed differential
 * activation); UNDEF = pending exception */
extern zend_class_entry *pt_ce_expression_result_storage;
/* VolatileExpressionHelper.cpp — the shadowing class entry (MutatingScope
 * calls its statics directly) */
extern zend_class_entry *pt_ce_volatile_expression_helper;
zv::Val pt_expression_result_storage_new();
zv::Val pt_expression_result_storage_find(zval *storage, zval *expr);
zv::Val pt_expression_result_storage_duplicate(zval *storage);
/* ExpressionResultStorage::findByRefInvocationWalks() / storeByRefInvocationWalk()
 * (false = pending exception) */
zv::Val pt_expression_result_storage_find_by_ref_invocation_walks(zval *storage, zval *closure);
[[nodiscard]] bool pt_expression_result_storage_store_by_ref_invocation_walk(zval *storage, zval *closure, zval *walk);
/* the shadowing ExpressionResultStorageStack (ExpressionResultStorageStack.cpp)
 * — $stack->getCurrent(): the native body for a native stack, the method for
 * anything else; UNDEF = pending exception */
extern zend_class_entry *pt_ce_expression_result_storage_stack;
zv::Val pt_expression_result_storage_stack_current(zval *stack);

/* merged from the parallel port branch */
/* the native ClassReflection (ClassReflection.cpp), shadowing
 * PHPStan\Reflection\ClassReflection */
extern zend_class_entry *pt_ce_class_reflection;
/* the getters the Type kernel calls millions of times per run: a direct
 * C++ call into the native body when the object is the shadowing class
 * (the common case), the PHP method when it is a foreign object.
 * $classReflection->getName() / ->getCacheKey() / ->getNativeReflection();
 * UNDEF = pending exception */
zv::Val pt_class_reflection_get_name(zend_object *classReflection);
zv::Val pt_class_reflection_get_cache_key(zend_object *classReflection);
zv::Val pt_class_reflection_get_native_reflection(zend_object *classReflection);
/* $classReflection->isGeneric() / ->hasMethod($methodName) /
 * ->hasFinalByKeywordOverride() / ->isEnum(), coerced to bool as the call
 * sites always did; false = pending exception */
[[nodiscard]] bool pt_class_reflection_is_generic(zend_object *classReflection, bool &out);
bool pt_class_reflection_has_method(zend_object *classReflection, zval *methodName, bool &out);
bool pt_class_reflection_has_final_by_keyword_override(zend_object *classReflection, bool &out);
bool pt_class_reflection_is_enum(zend_object *classReflection, bool &out);
/* TypehintHelper::decideTypeFromReflection() for native callers (every
 * argument borrowed, NULL for a null / the default); UNDEF = pending
 * exception */
zv::Val pt_typehint_helper_decide_type_from_reflection(zval *reflectionType, zval *phpDocType = NULL, zval *selfClass = NULL, bool isVariadic = false);

/* merged from the parallel port branch */
extern zend_string *pt_str_end_file_pos;

/* the same for a bare byte range */
bool pt_is_superglobal_cstr(const char *name, size_t len);
/* the superglobal names (Scope::SUPERGLOBAL_VARIABLES), in the twin's order */
typedef struct _pt_superglobal_name { const char *name; size_t len; } pt_superglobal_name;
const pt_superglobal_name *pt_superglobal_names(size_t *count);

/* A class constant's array-of-strings value (`private const X = ['a', 'b']`):
 * a persistent immutable list of interned strings the engine references
 * for the process lifetime. Build it once at module startup (the strings
 * are permanent interned ones then) and hand it out from the constant's
 * reg::Class::*ClassConstantValue() builder with pt_persistent_list_into(),
 * so every activation declares the same list. */
HashTable *pt_persistent_string_list(const pt_superglobal_name *names, size_t count);

static zend_always_inline void pt_persistent_list_into(zval *out, HashTable *list)
{
	ZVAL_ARR(out, list);
	Z_TYPE_INFO_P(out) = IS_ARRAY;
}

/* {{{ PhpParser CallLike reads without a call: $call->getRawArgs(),
 * ->isFirstClassCallable(), ->isPartialFunctionApplication() and ->getArgs()
 * of a FuncCall, MethodCall, NullsafeMethodCall, StaticCall or New_ (or a
 * subclass keeping those four methods) answered from its `args` slot, exactly what the methods return —
 * the class is checked once per class entry per request. A class overriding
 * one of the methods, or an instance whose `args` was never initialized,
 * gets the methods by name. */

/* $call->getRawArgs(): the `args` slot (borrowed, dereferenced), or the
 * method's result kept alive in hold; NULL = pending exception */
zval *pt_call_like_raw_args(zend_object *call, zv::Val &hold);
/* $call->isFirstClassCallable(): a single VariadicPlaceholder argument;
 * false = pending exception */
[[nodiscard]] bool pt_call_like_is_first_class_callable(zend_object *call, bool &out);
/* $call->isPartialFunctionApplication(): a VariadicPlaceholder or an
 * ArgPlaceholder among the arguments - first-class callables included;
 * false = pending exception */
[[nodiscard]] bool pt_call_like_is_partial_function_application(zend_object *call, bool &out);
/* $call->getArgs(): the `args` slot of a call that is not a partial function
 * application (borrowed, dereferenced); a partial function application gets the method,
 * whose assert() throws under zend.assertions=1 and returns the raw
 * arguments otherwise, its result kept alive in hold; NULL = pending
 * exception */
zval *pt_call_like_args(zend_object *call, zv::Val &hold);
/* ConditionalTypeResolver::resolveForCall($declaredType, $parametersAcceptor,
 * $args, $scope): `@throws` / `@phpstan-self-out` resolved against a call
 * site; UNDEF = pending exception */
zv::Val pt_conditional_type_resolver_resolve_for_call(zval *declaredType, zval *parametersAcceptor, zval *args, zval *scope);

/* }}} */

/* {{{ the NodeScopeResolver-adjacent helper services
 * (VolatileExpressionHelper.cpp, VariableFlow.cpp,
 * VariableFlowBuilder.cpp) */

extern zend_class_entry *pt_ce_variable_flow;
/* ExpressionResult.cpp */
extern zend_class_entry *pt_ce_expression_result;
/* $result->getVariableFlow() — the slot of a native result, the method
 * otherwise; UNDEF = pending exception */
zv::Val pt_expression_result_variable_flow(zval *result);
/* the per-request slot cache of VariableFlow.cpp (the class entry of the
 * PHP VariableWrite class) */
void pt_variable_flow_rinit();
/* the property slots (OBJ_PROP byte offsets) of PHPStan\Node\Variable\VariableWrite,
 * a final PHP class whose getters return its promoted properties: for an
 * object that is exactly that class with every slot initialized the slots
 * answer the getters; NULL otherwise (the caller calls the getters, which
 * answer — or throw — the way the twin's calls did), with `error` set when
 * the class map cannot resolve the class at all (exception pending) */
typedef struct _pt_variable_write_slots {
	zend_class_entry *ce;
	uint32_t variableName;
	uint32_t node;
	uint32_t id;
	uint32_t kind;
	uint32_t offsetWrite;
	uint32_t offset;
	uint32_t parentId;
	uint32_t replacesOffset;
} pt_variable_write_slots;
const pt_variable_write_slots *pt_variable_write_slots_of(zend_object *write, bool &error);
/* $storage->findExpressionResult($expr) — natively for a native storage,
 * through the method otherwise ($expr borrowed); the result or null, UNDEF
 * = pending exception */
/* VariableFlow::sequence(...$flows) / read($name, $targetId, $container,
 * $offset) / write($write, $redundantType) / escape($name) / dead($flow) /
 * throwing($type, $canContinue, $canContainAnyThrowable) — the twin's
 * factories (every argument borrowed, NULL for a null); a flow, PHP null
 * where the twin returns null, UNDEF = pending exception */
zv::Val pt_variable_flow_sequence(uint32_t argc, zval *argv);
/* VariableFlow::sequence(...$flows) spread from a PHP list */
zv::Val pt_variable_flow_sequence_list(HashTable *flows);
zv::Val pt_variable_flow_read(zend_string *name, zval *targetId, bool container, zval *offset);
zv::Val pt_variable_flow_write(zval *write, zval *redundantType);
zv::Val pt_variable_flow_escape(zend_string *name);
zv::Val pt_variable_flow_throwing(zval *type, bool canContinue, bool canContainAnyThrowable, bool readsProperties = true);

/* }}} */

/* {{{ what the analysed code depends on (Dependencies.cpp)
 *
 * The Dependencies every ExpressionResult and InternalStatementResult
 * carries. pt_dependencies_merge() is the twin's Dependencies::merge(...)
 * over borrowed values, NULL or IS_NULL for null - no call and no
 * allocation for fewer than two non-null ones; pt_dependencies_create() is
 * create() (the arrays borrowed, NULL for []), _create_in() reads the file
 * from $scope->getFile(). A Dependencies, PHP null when there is nothing to
 * depend on, UNDEF = pending exception. */
extern zend_class_entry *pt_ce_dependencies;
zv::Val pt_dependencies_create(zval *file, zval *types, zval *classNames = NULL, zval *reflections = NULL, zval *filePaths = NULL, zval *usedTraits = NULL);
zv::Val pt_dependencies_create_in(zval *scope, zval *types, zval *classNames = NULL, zval *reflections = NULL, zval *filePaths = NULL, zval *usedTraits = NULL);
zv::Val pt_dependencies_merge(uint32_t argc, zval *const *argv);
zv::Val pt_dependencies_merge(std::initializer_list<zval *> dependencies);
/* Dependencies::merge(...$list) */
zv::Val pt_dependencies_merge_list(HashTable *list);

/* }}} */


/* PhpClassReflectionExtension.cpp — the shadowing member factory behind
 * ClassReflection's has*()/get*() methods */
extern zend_class_entry *pt_ce_php_class_reflection_extension;

/* {{{ the narrowing value classes (TypeSpecifierContext.cpp,
 * SpecifiedTypes.cpp) */

/* TypeSpecifierContext.cpp — the shadowing PHPStan\Analyser\TypeSpecifierContext */
extern zend_class_entry *pt_ce_type_specifier_context;
/* TypeSpecifierContext::CONTEXT_*; PT_TSC_NULL stands for the null
 * context's $value, PT_TSC_UNINITIALIZED for a never-written one */
#define PT_TSC_CONTEXT_TRUE 0b0001
#define PT_TSC_CONTEXT_TRUTHY_BUT_NOT_TRUE 0b0010
#define PT_TSC_CONTEXT_TRUTHY (PT_TSC_CONTEXT_TRUE | PT_TSC_CONTEXT_TRUTHY_BUT_NOT_TRUE)
#define PT_TSC_CONTEXT_FALSE 0b0100
#define PT_TSC_CONTEXT_FALSEY_BUT_NOT_FALSE 0b1000
#define PT_TSC_CONTEXT_FALSEY (PT_TSC_CONTEXT_FALSE | PT_TSC_CONTEXT_FALSEY_BUT_NOT_FALSE)
#define PT_TSC_CONTEXT_BITMASK 0b1111
#define PT_TSC_NULL (-1)
#define PT_TSC_UNINITIALIZED (-2)
/* TypeSpecifierContext::createTrue() / createTruthy() / createFalse() /
 * createFalsey() / createNull(): the process-wide singleton, borrowed (the
 * class's static $registry holds it); NULL = pending exception */
[[nodiscard]] zend_object *pt_type_specifier_context_create_true();
[[nodiscard]] zend_object *pt_type_specifier_context_create_truthy();
[[nodiscard]] zend_object *pt_type_specifier_context_create_false();
[[nodiscard]] zend_object *pt_type_specifier_context_create_falsey();
[[nodiscard]] zend_object *pt_type_specifier_context_create_null();
/* $context->true() / truthy() / false() / falsey() / null() on any context
 * object — the slot of a native context, the method of anything else;
 * false = pending exception */
[[nodiscard]] bool pt_type_specifier_context_true(zend_object *context, bool &out);
[[nodiscard]] bool pt_type_specifier_context_truthy(zend_object *context, bool &out);
[[nodiscard]] bool pt_type_specifier_context_false(zend_object *context, bool &out);
[[nodiscard]] bool pt_type_specifier_context_falsey(zend_object *context, bool &out);
[[nodiscard]] bool pt_type_specifier_context_falsey_but_not_false(zend_object *context, bool &out);
[[nodiscard]] bool pt_type_specifier_context_null(zend_object *context, bool &out);
/* $context->negate(); UNDEF = pending exception */
zv::Val pt_type_specifier_context_negate(zend_object *context);

/* SpecifiedTypes.cpp — the shadowing PHPStan\Analyser\SpecifiedTypes */
extern zend_class_entry *pt_ce_specified_types;
/* new SpecifiedTypes($sureTypes, $sureNotTypes) — NULL for the [] defaults,
 * the arrays borrowed; UNDEF = pending exception */
zv::Val pt_specified_types_new(zval *sureTypes = NULL, zval *sureNotTypes = NULL);
/* SpecifiedTypes::emptySpecifyCallback(): the process-wide Closure */
zv::Val pt_specified_types_empty_specify_callback();
/* the instance methods on any SpecifiedTypes object — the native body for a
 * native instance, the method otherwise (the PHP twin in the differential
 * tests); arguments borrowed ($rootExpr NULL for null), UNDEF = pending
 * exception. intersectWith()/unionWith() take the other operand as a zval
 * (the method's own argument check applies to a foreign one). */
zv::Val pt_specified_types_set_always_overwrite_types(zend_object *specifiedTypes);
zv::Val pt_specified_types_set_root_expr(zend_object *specifiedTypes, zval *rootExpr);
zv::Val pt_specified_types_set_new_conditional_expression_holders(zend_object *specifiedTypes, zval *holders);
zv::Val pt_specified_types_set_conditional_expression_holder_recipes(zend_object *specifiedTypes, zval *recipes);
zv::Val pt_specified_types_get_conditional_expression_holder_recipes(zend_object *specifiedTypes);
zv::Val pt_specified_types_with_deferred_augment(zend_object *specifiedTypes, zval *augment);
zv::Val pt_specified_types_get_deferred_augments(zend_object *specifiedTypes);
zv::Val pt_specified_types_get_sure_types(zend_object *specifiedTypes);
zv::Val pt_specified_types_get_sure_not_types(zend_object *specifiedTypes);
zv::Val pt_specified_types_get_alternative_types(zend_object *specifiedTypes);
zv::Val pt_specified_types_without_conditional_expression_holders(zend_object *specifiedTypes);
/* false = pending exception */
[[nodiscard]] bool pt_specified_types_should_overwrite(zend_object *specifiedTypes, bool &out);
zv::Val pt_specified_types_get_new_conditional_expression_holders(zend_object *specifiedTypes);
zv::Val pt_specified_types_get_root_expr(zend_object *specifiedTypes);
zv::Val pt_specified_types_remove_expr(zend_object *specifiedTypes, zend_string *exprString);
zv::Val pt_specified_types_intersect_with(zend_object *specifiedTypes, zval *other);
zv::Val pt_specified_types_union_with(zend_object *specifiedTypes, zval *other);
/* $specifiedTypes->setEquality(); UNDEF = pending exception */
zv::Val pt_specified_types_set_equality(zend_object *specifiedTypes);
/* $specifiedTypes->isEquality(); false = pending exception */
[[nodiscard]] bool pt_specified_types_is_equality(zval *specifiedTypes, bool &out);

/* }}} */

/* {{{ the analysis-engine value classes and handler registries
 * (ExpressionContext.cpp, StatementContext.cpp, ExprHandlerRegistry.cpp,
 * StmtHandlerRegistry.cpp) */

extern zend_class_entry *pt_ce_expression_context;
extern zend_class_entry *pt_ce_statement_context;
extern zend_class_entry *pt_ce_expr_handler_registry;
extern zend_class_entry *pt_ce_stmt_handler_registry;

/* ConvergedLoopHeads.cpp: new ConvergedLoopHeads(), warmStart($loop,
 * $entryScope) and record($loop, $head); UNDEF / false = pending exception */
extern zend_class_entry *pt_ce_converged_loop_heads;
zv::Val pt_converged_loop_heads_new();
zv::Val pt_converged_loop_heads_warm_start(zval *heads, zval *loop, zval *entryScope);
[[nodiscard]] bool pt_converged_loop_heads_record(zval *heads, zval *loop, zval *head);

/* ExpressionContext::createTopLevel($resolveTemplateArguments) /
 * createDeep($resolveTemplateArguments); UNDEF = pending exception */
zv::Val pt_expression_context_create_top_level(bool resolveTemplateArguments = true);
zv::Val pt_expression_context_create_deep(bool resolveTemplateArguments = true);
/* $context->enterDeep() / enterDeepKeepingValueFlow() / withoutValueFlow() /
 * enterMatchArm() / withoutTemplateArgumentResolution() / enterThrow() /
 * enterArrayDimFetchRoot() / enterUnsetTarget() / enterPassedToType($type,
 * $nativeType) / enterRightSideAssign($variableName, $expr) /
 * enterAssignRightSideCallArgs($acceptor) / enterValueFlow($target, $direct)
 * — the native bodies for a native context, the methods of anything else
 * (every argument borrowed, NULL for a null); UNDEF = pending exception */
zv::Val pt_expression_context_enter_deep(zval *context);
zv::Val pt_expression_context_enter_deep_keeping_value_flow(zval *context);
zv::Val pt_expression_context_without_value_flow(zval *context);
zv::Val pt_expression_context_enter_match_arm(zval *context);
zv::Val pt_expression_context_without_template_argument_resolution(zval *context);
zv::Val pt_expression_context_enter_throw(zval *context);
zv::Val pt_expression_context_enter_array_dim_fetch_root(zval *context);
zv::Val pt_expression_context_enter_unset_target(zval *context);
zv::Val pt_expression_context_enter_passed_to_type(zval *context, zval *type, zval *nativeType);
zv::Val pt_expression_context_enter_passed_to_type_resolver(zval *context, zval *resolver);
zv::Val pt_expression_context_enter_right_side_assign(zval *context, zend_string *variableName, zval *expr);
zv::Val pt_expression_context_enter_assign_right_side_call_args(zval *context, zval *acceptor);
zv::Val pt_expression_context_enter_value_flow(zval *context, zval *target, bool direct);
/* $context->isDeep() / isValueConsumed() / shouldResolveTemplateArguments() /
 * isInThrow() / isValueFlowDirect() / isArrayDimFetchRoot() /
 * isUnsetTarget(); false = pending exception */
[[nodiscard]] bool pt_expression_context_is_deep(zval *context, bool &out);
[[nodiscard]] bool pt_expression_context_is_value_consumed(zval *context, bool &out);
[[nodiscard]] bool pt_expression_context_should_resolve_template_arguments(zval *context, bool &out);
[[nodiscard]] bool pt_expression_context_is_in_throw(zval *context, bool &out);
[[nodiscard]] bool pt_expression_context_is_value_flow_direct(zval *context, bool &out);
[[nodiscard]] bool pt_expression_context_is_array_dim_fetch_root(zval *context, bool &out);
[[nodiscard]] bool pt_expression_context_is_unset_target(zval *context, bool &out);
/* $context->getPassedToTypeResolver() / getPassedToType() / getNativePassedToType() /
 * getInAssignRightSideVariableName() / getInAssignRightSideExpr() /
 * getInAssignRightSideType() / getInAssignRightSideNativeType() /
 * getValueFlowTarget(); the value or null, UNDEF = pending exception */
zv::Val pt_expression_context_get_passed_to_type_resolver(zval *context);
zv::Val pt_expression_context_get_passed_to_type(zval *context);
zv::Val pt_expression_context_get_native_passed_to_type(zval *context);
zv::Val pt_expression_context_get_in_assign_right_side_variable_name(zval *context);
zv::Val pt_expression_context_get_in_assign_right_side_expr(zval *context);
zv::Val pt_expression_context_get_in_assign_right_side_type(zval *context);
zv::Val pt_expression_context_get_in_assign_right_side_native_type(zval *context);
zv::Val pt_expression_context_get_value_flow_target(zval *context);

/* StatementContext::createTopLevel($resolveTemplateArguments) /
 * createDeep($resolveTemplateArguments), and $context->isTopLevel() /
 * shouldResolveTemplateArguments() / getForeachUnrollFactor() /
 * withoutTemplateArgumentResolution() / enterDeep() /
 * enterUnrolledForeach($totalKeys) — natively for a native context, the
 * methods otherwise; UNDEF / false = pending exception */
zv::Val pt_statement_context_create_top_level(bool resolveTemplateArguments = true);
zv::Val pt_statement_context_create_deep(bool resolveTemplateArguments = true);
[[nodiscard]] bool pt_statement_context_is_top_level(zval *context, bool &out);
[[nodiscard]] bool pt_statement_context_should_converge_loops(zval *context, bool &out);
zv::Val pt_statement_context_get_loop_heads(zval *context);
zv::Val pt_statement_context_enter_loop_pass(zval *context, zval *loopHeads);
zv::Val pt_statement_context_with_loop_heads(zval *context, zval *loopHeads);
[[nodiscard]] bool pt_statement_context_should_resolve_template_arguments(zval *context, bool &out);
[[nodiscard]] bool pt_statement_context_get_foreach_unroll_factor(zval *context, zend_long &out);
zv::Val pt_statement_context_without_template_argument_resolution(zval *context);
zv::Val pt_statement_context_enter_deep(zval *context);
zv::Val pt_statement_context_enter_unrolled_foreach(zval *context, zend_long totalKeys);
zv::Val pt_statement_context_with_expected_return_type(zval *context, zval *expectedReturnType, zval *nativeExpectedReturnType);
zv::Val pt_statement_context_get_expected_return_type(zval *context);
zv::Val pt_statement_context_get_native_expected_return_type(zval *context);

/* ExprHandlerRegistry::resolve($expr, $container) /
 * StmtHandlerRegistry::resolve($stmt, $container): the handler or null
 * (both arguments borrowed); UNDEF = pending exception */
zv::Val pt_expr_handler_registry_resolve(zend_object *expr, zval *container);
zv::Val pt_stmt_handler_registry_resolve(zend_object *stmt, zval *container);

/* }}} */

/* {{{ the analysis-engine foundation (Engine.h / Engine.cpp) and its first
 * handler ports (ScalarHandler.cpp, VariableHandler.cpp) */

/* MutatingScope.cpp — $scope->doNotTreatPhpDocTypesAsCertain() /
 * ->hasVariableType($name) (the TrinaryLogic singleton) /
 * ->getVariableType($name) / ->applySpecifiedTypes($specifiedTypes) for the
 * engine ports: the native body for a MutatingScope (or a subclass
 * inheriting the method), the method otherwise; UNDEF = pending exception */
zv::Val pt_mutating_scope_do_not_treat_phpdoc_types_as_certain(zend_object *scope);
[[nodiscard]] bool pt_mutating_scope_changes_types_tracked_by(zend_object *scope, zend_object *before, bool &out);
[[nodiscard]] bool pt_mutating_scope_tracks_same_types_in(zend_object *scope, zval *expr, zend_object *other, bool useNativeTypes, bool &out);
[[nodiscard]] bool pt_mutating_scope_contains_changes_between(zend_object *scope, zend_object *before, zend_object *after, bool &out);
zv::Val pt_mutating_scope_has_variable_type(zend_object *scope, zend_string *variableName);
zv::Val pt_mutating_scope_get_variable_type(zend_object *scope, zend_string *variableName);
zv::Val pt_mutating_scope_apply_specified_types(zend_object *scope, zval *specifiedTypes);

/* VariableFlow.cpp — VariableFlow::mention($name) / VariableFlow::all(
 * VariableFlow::READ_ALL); UNDEF = pending exception */
zv::Val pt_variable_flow_mention(zend_string *name);
zv::Val pt_variable_flow_all_read_all();
zv::Val pt_variable_flow_all_read_properties();

/* the handler ports */
extern zend_class_entry *pt_ce_scalar_handler;
extern zend_class_entry *pt_ce_variable_handler;
/* $variableHandler->composeResult($nodeScopeResolver, $expr, $nameResult,
 * $storage, $beforeScope, $context) ($nameResult / $context NULL for null,
 * everything borrowed); UNDEF = pending exception */
zv::Val pt_variable_handler_compose_result(zval *handler, zval *nodeScopeResolver, zval *expr, zval *nameResult, zval *storage, zval *beforeScope, zval *context);

/* }}} */

/* {{{ the analyser value classes the handlers trade results with
 * (ImpurePoint.cpp, ThrowPoint.cpp, InternalThrowPoint.cpp, ArgsResult.cpp,
 * IssetabilityDescriptor.cpp). The classes are final: an entry taking an
 * instance answers natively for the native class entry and through the method
 * for anything else (the PHP twin declared next to the native class in the
 * differential tests). Every argument is borrowed, NULL for a null where
 * noted; UNDEF / false = pending exception. The getters that only read a slot
 * are inline in AnalyserValues.h. */

extern zend_class_entry *pt_ce_impure_point;
/* new ImpurePoint($scope, $node, $identifier, $description, $certain) */
zv::Val pt_impure_point_new(zval *scope, zval *node, zend_string *identifier, zend_string *description, bool certain);
/* the same with the sixth argument, $sideEffects NULL for null */
zv::Val pt_impure_point_new_with_side_effects(zval *scope, zval *node, zend_string *identifier, zend_string *description, bool certain, zval *sideEffects);
/* $impurePoint->getSideEffects()'s slot; NULL with the uninitialized-read Error pending */
zval *pt_impure_point_side_effects(zend_object *impurePoint);

extern zend_class_entry *pt_ce_throw_point;
/* ThrowPoint::createExplicit($scope, $type, $node, $canContainAnyThrowable) /
 * ThrowPoint::createImplicit($scope, $node, $type) ($type NULL for null) */
zv::Val pt_throw_point_create_explicit(zval *scope, zval *type, zval *node, bool canContainAnyThrowable);
zv::Val pt_throw_point_create_implicit(zval *scope, zval *node, zval *type = NULL);

extern zend_class_entry *pt_ce_internal_throw_point;
/* InternalThrowPoint::createExplicit(...) / ::createImplicit($scope, $node,
 * $type) ($type NULL for null) / ::createFromPublic($throwPoint, $scope) */
zv::Val pt_internal_throw_point_create_explicit(zval *scope, zval *type, zval *node, bool canContainAnyThrowable);
zv::Val pt_internal_throw_point_create_implicit(zval *scope, zval *node, zval *type = NULL);
zv::Val pt_internal_throw_point_create_from_public(zval *throwPoint, zval *scope);
/* $throwPoint->toPublic() / ->subtractCatchType($catchType) (the getters
 * are inline in AnalyserValues.h) */
zv::Val pt_internal_throw_point_to_public(zval *throwPoint);
zv::Val pt_internal_throw_point_subtract_catch_type(zval *throwPoint, zval *catchType);

extern zend_class_entry *pt_ce_args_result;
/* new ArgsResult($expressionResult, $resolvedParametersAcceptor, $argResults,
 * $byRefArguments) ($resolvedParametersAcceptor NULL for null,
 * $byRefArguments NULL for []) */
zv::Val pt_args_result_new(zval *expressionResult, zval *resolvedParametersAcceptor, zval *argResults, zval *byRefArguments = NULL);
/* $argsResult->requireArgResult($argValue) (findArgResult(),
 * isPassedByReference() and the getters are inline in AnalyserValues.h) */
zv::Val pt_args_result_require_arg_result(zval *argsResult, zval *argValue);

extern zend_class_entry *pt_ce_issetability_descriptor;
/* IssetabilityDescriptor::variable($variableName) / ::offset($varResult,
 * $dimResult) / ::property($innerResult, $reflectionResolver, $propertyFetch)
 * ($innerResult NULL for null; the resolver any callable — the twin's
 * factory types it Closure, the slot is never re-checked) */
zv::Val pt_issetability_descriptor_variable(zend_string *variableName);
zv::Val pt_issetability_descriptor_offset(zval *varResult, zval *dimResult);
zv::Val pt_issetability_descriptor_property(zval *innerResult, zval *reflectionResolver, zval *propertyFetch);
/* $descriptor->resolve($scope, $useNativeTypes, $result, $reprocessUntrackedLinks) */
zv::Val pt_issetability_descriptor_resolve(zval *descriptor, zval *scope, bool useNativeTypes, zval *result, bool reprocessUntrackedLinks = false);

/* ExpressionResult.cpp — $result->getTypeOnScope($scope, $useNativeTypes) /
 * ->getIssetabilityResolution($scope, $useNativeTypes, $reprocessUntrackedLinks)
 * (the slot getters are inline in AnalyserValues.h) */
zv::Val pt_expression_result_get_type_on_scope(zval *result, zval *scope, bool useNativeTypes);
zv::Val pt_expression_result_get_issetability_resolution(zval *result, zval *scope, bool useNativeTypes, bool reprocessUntrackedLinks);

/* MutatingScope.cpp — $scope->hasExpressionType($node) / ->getType($node) /
 * ->getNativeType($expr) ($node / $expr an Expr), next to the engine
 * foundation's hasVariableType() / getVariableType() /
 * doNotTreatPhpDocTypesAsCertain() entries above: the native body for a
 * MutatingScope (or a subclass inheriting the method), the method by name
 * otherwise */
/* (hasExpressionType(): the PT_TRI_* value of the answer, -1 = pending
 * exception) */
[[nodiscard]] zend_long pt_mutating_scope_has_expression_type(zend_object *scope, zval *node);
zv::Val pt_mutating_scope_get_type(zend_object *scope, zval *node);
zv::Val pt_mutating_scope_get_native_type(zend_object *scope, zval *expr);
/* }}} */

/* {{{ the statement results (StatementExitPoint.cpp, StatementResult.cpp,
 * EndStatementResult.cpp, InternalStatementExitPoint.cpp,
 * InternalStatementResult.cpp, InternalEndStatementResult.cpp). Conventions
 * as above; the slot getters are inline in AnalyserValues.h. */

extern zend_class_entry *pt_ce_statement_exit_point;
extern zend_class_entry *pt_ce_statement_result;
extern zend_class_entry *pt_ce_end_statement_result;
extern zend_class_entry *pt_ce_internal_statement_exit_point;
extern zend_class_entry *pt_ce_internal_statement_result;
extern zend_class_entry *pt_ce_internal_end_statement_result;

/* new StatementExitPoint($statement, $scope) / new EndStatementResult($statement,
 * $result) / new StatementResult($scope, $hasYield, $isAlwaysTerminating,
 * $exitPoints, $throwPoints, $impurePoints, $endStatements) ($endStatements
 * NULL for []) */
zv::Val pt_statement_exit_point_new(zval *statement, zval *scope);
zv::Val pt_end_statement_result_new(zval *statement, zval *result);
zv::Val pt_statement_result_new(zval *scope, bool hasYield, bool isAlwaysTerminating, zval *exitPoints, zval *throwPoints, zval *impurePoints, zval *endStatements = NULL);

/* new InternalStatementExitPoint($statement, $scope) / ->toPublic() */
zv::Val pt_internal_statement_exit_point_new(zval *statement, zval *scope);
zv::Val pt_internal_statement_exit_point_to_public(zval *exitPoint);
/* new InternalEndStatementResult($statement, $result) / ->toPublic() */
zv::Val pt_internal_end_statement_result_new(zval *statement, zval *result);
zv::Val pt_internal_end_statement_result_to_public(zval *endStatement);
/* new InternalStatementResult($scope, $hasYield, $isAlwaysTerminating,
 * $exitPoints, $throwPoints, $impurePoints, $endStatements, $variableFlow,
 * $endReachable) ($endStatements NULL for [], $variableFlow NULL for null,
 * $endReachable -1 for null, else 0/1) */
zv::Val pt_internal_statement_result_new(zval *scope, bool hasYield, bool isAlwaysTerminating, zval *exitPoints, zval *throwPoints, zval *impurePoints, zval *endStatements = NULL, zval *variableFlow = NULL, int endReachable = -1, zval *dependencies = NULL);
/* $result->filterOutLoopExitPoints() / ->getExitPointsByType($stmtClass)
 * (the class entry) / ->getExitPointsForOuterLoop() /
 * ->getLoopBackEdgeScope() (the scope or null) / ->toPublic() */
zv::Val pt_internal_statement_result_filter_out_loop_exit_points(zval *result);
/* $result->withVariableFlow($variableFlow); $variableFlow NULL for null */
zv::Val pt_internal_statement_result_with_variable_flow(zval *result, zval *variableFlow);
/* $result->withDependencies($dependencies) ($dependencies NULL or IS_NULL for null) */
zv::Val pt_internal_statement_result_with_dependencies(zval *result, zval *dependencies);
zv::Val pt_internal_statement_result_exit_points_by_type(zval *result, zend_class_entry *stmtClass);
zv::Val pt_internal_statement_result_exit_points_for_outer_loop(zval *result);
zv::Val pt_internal_statement_result_loop_back_edge_scope(zval *result);
zv::Val pt_internal_statement_result_to_public(zval *result);

/* MutatingScope.cpp — $scope->getTemplateArgumentConstraints() /
 * ->addTemplateArgumentConstraints($constraints) / ->mergeWith($otherScope,
 * $preserveVacuousConditionals, $joinsIterations) ($constraints / $otherScope NULL or IS_NULL
 * for null) */
zv::Val pt_mutating_scope_get_template_argument_constraints(zend_object *scope);
zv::Val pt_mutating_scope_add_template_argument_constraints(zend_object *scope, zval *constraints);
zv::Val pt_mutating_scope_merge_with(zend_object *scope, zval *otherScope, bool preserveVacuousConditionals = false, bool joinsIterations = false, zval *branchedFrom = NULL);

/* MutatingScope.cpp — $scope->getPhpVersion()-><lcMethod>() as PT_TRI_*;
 * negative = pending exception */
[[nodiscard]] zend_long pt_mutating_scope_php_versions_trinary(zend_object *scope, const char *lcMethod, size_t lcMethodLength);

/* }}} */

/* {{{ TemplateArgumentFrame.cpp, AssignTargetWalkMode.cpp,
 * PreparedAssignTarget.cpp. Conventions as above; the slot getters are inline
 * in AnalyserValues.h. */

extern zend_class_entry *pt_ce_template_argument_frame;
/* TemplateArgumentFrame::returnTypeOfCall($acceptor, $scope, $site,
 * $allowUnresolved) ($allowUnresolved -1 for null, else 0/1) */
zv::Val pt_template_argument_frame_return_type_of_call(zval *acceptor, zval *scope, zval *site, int allowUnresolved = -1);
/* new TemplateArgumentFrame($parent, $resolutions, $siteStatementIndexes)
 * ($parent / $resolutions NULL or IS_NULL for null, $siteStatementIndexes
 * NULL for []) */
zv::Val pt_template_argument_frame_new(zval *parent, zval *resolutions = NULL, zval *siteStatementIndexes = NULL, zval *closureSignatureBody = NULL, zval *closureSignatureStmts = NULL, zval *settledClosureSites = NULL, bool observingClosures = false, zval *byRefSites = NULL, bool resolvesTemplateArguments = true, zval *sentResolutions = NULL, zval *initialTypes = NULL, zval *widenedTemplateArguments = NULL, zval *flowSensitiveReads = NULL);
/* $frame->observedInitialType($site, $templateName) (the type or PHP null) /
 * ->getWidenedTemplateArguments(); UNDEF = pending exception */
zv::Val pt_template_argument_frame_observed_initial_type(zval *frame, zval *site, zend_string *templateName);
zv::Val pt_template_argument_frame_get_widened_template_arguments(zval *frame);
/* $frame->resolvesTemplateArguments(); false = pending exception */
[[nodiscard]] bool pt_template_argument_frame_resolves_template_arguments(zval *frame, bool &out);
/* $frame->withObservedClosures($closureResolutions, $closureSiteStatementIndexes, $settledClosureSites); UNDEF = pending exception */
zv::Val pt_template_argument_frame_with_observed_closures(zval *frame, zval *closureResolutions, zval *closureSiteStatementIndexes, zval *settledClosureSites, zval *byRefSites = NULL);
/* TemplateArgumentFrame::getByRefSiteMode(): 'local' / 'escaped' / PHP null; UNDEF = pending exception */
zv::Val pt_template_argument_frame_get_by_ref_site_mode(zval *frame, zval *site);
/* TemplateArgumentFrame::getLocalByRefSites(); UNDEF = pending exception */
zv::Val pt_template_argument_frame_get_local_by_ref_sites(zval *frame);
/* TemplateArgumentFrame::getStaticVariableTypes() ([phpdoc, native] or PHP
 * null) / withStaticVariableTypes(); UNDEF = pending exception */
zv::Val pt_template_argument_frame_get_static_variable_types(zval *frame, zval *var);
zv::Val pt_template_argument_frame_with_static_variable_types(zval *frame, zval *staticVariableTypes, zval *statementIndexes, zval *conditionalExpressions = NULL);
/* TemplateArgumentFrame::getStaticVariableConditionalExpressions() */
zv::Val pt_template_argument_frame_get_static_variable_conditional_expressions(zval *frame, zval *stmt);
/* StaticVariableInference.cpp: getSites() / isInferred() (false = pending
 * exception) / getResolvedTypes() on the service; UNDEF = pending exception */
extern zend_class_entry *pt_ce_static_variable_inference;
zv::Val pt_static_variable_inference_get_sites(zval *inference, zval *functionLike, zval *stmts);
[[nodiscard]] bool pt_static_variable_inference_is_inferred(zval *inference, zval *scope, zval *var, bool &out);
[[nodiscard]] bool pt_static_variable_inference_has_function_like_from(zval *inference, zval *functionLike, zval *stmts, zend_long index, bool &out);
zv::Val pt_static_variable_inference_get_resolved_types(zval *inference, zval *scope, zval *var);
zv::Val pt_static_variable_inference_get_runs(zval *inference, zval *functionLike, zval *stmts);
zv::Val pt_static_variable_inference_get_resolved_conditional_expressions(zval *inference, zval *scope, zval *stmt);
[[nodiscard]] bool pt_static_variable_inference_can_run_user_code(zval *inference, zval *node, zval *scope, bool &out);
/* $frame->isSettledClosureSite($site); false = pending exception */
[[nodiscard]] bool pt_template_argument_frame_is_settled_closure_site(zval *frame, zval *site, bool &out);
/* $frame->getClosureSignatureBody() / getClosureSignatureStmts(); UNDEF =
 * pending exception */
/* $frame->getParent() (PHP null at the top); UNDEF = pending exception */
zv::Val pt_template_argument_frame_get_parent(zval *frame);
zv::Val pt_template_argument_frame_get_closure_signature_body(zval *frame);
zv::Val pt_template_argument_frame_get_closure_signature_stmts(zval *frame);
/* $frame->resolve($site, $templateName) (the type or null) /
 * ->resolveOrUnconstrained($site, $template) /
 * ->getResolutionCacheKeySuffix() */
zv::Val pt_template_argument_frame_resolve(zval *frame, zval *site, zend_string *templateName);
zv::Val pt_template_argument_frame_resolve_or_unconstrained(zval *frame, zval *site, zval *templateType);
/* TemplateArgumentFrame::resolveUnconstrained($site, $template, the frame's
 * resolve()); UNDEF = pending exception */
zv::Val pt_template_argument_frame_resolve_unconstrained(zval *frame, zval *site, zval *templateType);
zv::Val pt_template_argument_frame_resolution_cache_key_suffix(zval *frame);
/* $frame->substituteResolutions($type); UNDEF = pending exception */
zv::Val pt_template_argument_frame_substitute_resolutions(zval *frame, zval *type);
/* $frame->getFlowSensitiveReads() (the object or PHP null) /
 * ->withFlowReadTypes($reads) / ->getFlowReadType($call) (the type or PHP
 * null); UNDEF = pending exception */
zv::Val pt_template_argument_frame_get_flow_sensitive_reads(zval *frame);
zv::Val pt_template_argument_frame_with_flow_read_types(zval *frame, zval *reads);
zv::Val pt_template_argument_frame_get_flow_read_type(zval *frame, zval *call);
/* FlowSensitiveReads.cpp — new FlowSensitiveReads() / $reads->startWalk() /
 * FlowSensitiveReads::isStraightLine($stmt, $scope) (false = pending
 * exception) / $reads->withReachingWrites($object, $scope) / ->record($call,
 * $type) (false = pending exception) / ->forget($call) / ->getReads() /
 * whether getReads() is not []; on instances of the shadowing class (it is
 * final); UNDEF = pending exception */
extern zend_class_entry *pt_ce_flow_sensitive_reads;
zv::Val pt_flow_sensitive_reads_new();
void pt_flow_sensitive_reads_start_walk(zval *reads);
[[nodiscard]] bool pt_flow_sensitive_reads_is_straight_line(zval *stmt, zval *scope, bool &out);
zv::Val pt_flow_sensitive_reads_with_reaching_writes(zval *reads, zval *object, zval *scope);
/* FlowSensitiveReads::withSiteArguments($readType, $object) */
zv::Val pt_flow_sensitive_reads_with_site_arguments(zval *readType, zval *object);
[[nodiscard]] bool pt_flow_sensitive_reads_record(zval *reads, zval *call, zval *type);
void pt_flow_sensitive_reads_forget(zval *reads, zval *call);
zv::Val pt_flow_sensitive_reads_get_reads(zval *reads);
bool pt_flow_sensitive_reads_has_reads(zval *reads);

/* MutatingScope.cpp — $scope->getCurrentTemplateArgumentFrame() / the
 * $scope->nativeTypesPromoted property */
zv::Val pt_mutating_scope_get_current_template_argument_frame(zend_object *scope);
/* $scope->getCurrentBodyFrame() / ->forgetMutablePropertyFetches() */
zv::Val pt_mutating_scope_get_current_body_frame(zend_object *scope);
zv::Val pt_mutating_scope_forget_mutable_property_fetches(zend_object *scope);
[[nodiscard]] bool pt_mutating_scope_native_types_promoted(zend_object *scope, bool &out);

extern zend_class_entry *pt_ce_assign_target_walk_mode;
/* new AssignTargetWalkMode(...) — what assign() / virtualAssign() /
 * readModifyWrite() / coalesceReadModifyWrite() return fresh each call */
zv::Val pt_assign_target_walk_mode_new(bool enterExpressionAssign, bool producesTargetReadResult, bool issetSemanticsForRead);

extern zend_class_entry *pt_ce_prepared_assign_target;
/* new PreparedAssignTarget(...$argv): the constructor's positional
 * arguments in the twin's order (at least the 11 required ones), an
 * omitted or UNDEF optional one taking its default (the last one,
 * $dependencies, is ptdecl::PreparedAssignTarget::slot::dependencies) */
zv::Val pt_prepared_assign_target_new(uint32_t argc, zval *argv);

/* }}} */

/* {{{ RecordingNodeCallback.cpp */

extern zend_class_entry *pt_ce_recording_node_callback;
/* $callback($node, $scope) on an instance of the shadowing class: the pair
 * recorded (pt_type_call_callable() recognizes the class itself); false =
 * pending exception */
[[nodiscard]] bool pt_recording_node_callback_record(zend_object *callback, zval *node, zval *scope);
/* {{{ the analyser helper services (EarlyTerminatingCallHelper.cpp,
 * MethodCallReturnTypeHelper.cpp, MethodThrowPointHelper.cpp) */


/* MutatingScope.cpp — $scope->filterTypeWithMethod($type, $methodName) /
 * ->getMethodReflection($type, $methodName) / ->getStateType($expr) /
 * ->getConditionalExpressions() / ->getCurrentExpressionResultStorage() /
 * ->resolveTypeByName($name) / ->specifyTypesOfNewWorldHandlerNode($node,
 * $context) for native callers, next to the value classes' getType() /
 * hasExpressionType() / nativeTypesPromoted entries above: the native body
 * while the scope's method is MutatingScope's own handler, the method by name
 * otherwise (arguments borrowed); UNDEF = pending exception */
zv::Val pt_mutating_scope_filter_type_with_method(zend_object *scope, zval *typeWithMethod, zend_string *methodName);
zv::Val pt_mutating_scope_get_method_reflection(zend_object *scope, zval *typeWithMethod, zend_string *methodName);
zv::Val pt_mutating_scope_get_state_type(zend_object *scope, zend_object *expr);
zv::Val pt_mutating_scope_get_conditional_expressions(zend_object *scope);
zv::Val pt_mutating_scope_get_current_expression_result_storage(zend_object *scope);
zv::Val pt_mutating_scope_resolve_type_by_name(zend_object *scope, zend_object *name);
zv::Val pt_mutating_scope_specify_types_of_new_world_handler_node(zend_object *scope, zend_object *node, zval *context);

/* ReflectionAccess.cpp — $collection->getAll(): the memoized list out of a
 * LazyExtensionsCollection's $extensions slot, the method on the first call
 * and for any other ExtensionsCollection; UNDEF = pending exception */
zv::Val pt_extensions_collection_get_all(zend_object *collection);

/* }}} */

/* {{{ the boolean narrowing cluster (ConditionalExpressionHolderRecipe.cpp,
 * DisjunctionBranchUnionAugment.cpp, DisjunctionHolderProjectionAugment.cpp,
 * ConditionalExpressionHolderHelper.cpp, BooleanNarrowingHelper.cpp) */

extern zend_class_entry *pt_ce_conditional_expression_holder_recipe;
extern zend_class_entry *pt_ce_disjunction_branch_union_augment;
extern zend_class_entry *pt_ce_disjunction_holder_projection_augment;
extern zend_class_entry *pt_ce_conditional_expression_holder_helper;
extern zend_class_entry *pt_ce_boolean_narrowing_helper;
/* new ConditionalExpressionHolderRecipe($conditionEntries, $holderEntries,
 * $holdersFromSureTypes) / new DisjunctionBranchUnionAugment($nodeScopeResolver,
 * $defaultNarrowingHelper, $candidates) / new DisjunctionHolderProjectionAugment(
 * $nodeScopeResolver, $defaultNarrowingHelper, $leftTruthyScope, $leftFalseyScope,
 * $rightTruthyScope, $alternativeKeys) — instances of the shadowing classes
 * (arguments borrowed); UNDEF = pending exception */
zv::Val pt_conditional_expression_holder_recipe_new(zval *conditionEntries, zval *holderEntries, bool holdersFromSureTypes);
zv::Val pt_disjunction_branch_union_augment_new(zval *nodeScopeResolver, zval *defaultNarrowingHelper, zval *candidates);
zv::Val pt_disjunction_holder_projection_augment_new(zval *nodeScopeResolver, zval *defaultNarrowingHelper, zval *leftTruthyScope, zval *leftFalseyScope, zval *rightTruthyScope, zval *alternativeKeys);
/* $recipe->evaluate($scope) / $augment->evaluate($scope) — the native body
 * for an instance of the shadowing class, the method otherwise; UNDEF =
 * pending exception */
zv::Val pt_conditional_expression_holder_recipe_evaluate(zend_object *recipe, zval *scope);
zv::Val pt_disjunction_branch_union_augment_evaluate(zend_object *augment, zval *scope);
zv::Val pt_disjunction_holder_projection_augment_evaluate(zend_object *augment, zval *scope);
/* the private keepNativeValuesOutsidePhpDoc($created, $scope, $targetExpr,
 * $phpDocType) both disjunction augments share (DisjunctionBranchUnionAugment.cpp,
 * arguments borrowed); UNDEF = pending exception */
zv::Val pt_disjunction_keep_native_values_outside_phpdoc(zval *nodeScopeResolver, zval *created, zval *scope, zval *targetExpr, zval *phpDocType);
/* $helper->buildBranchUnionAugment(...) / ->buildConditionalHolderRecipe(...)
 * ($nonVariableTargetScope / $holderSideExpr NULL for null) /
 * BooleanNarrowingHelper's ->specifyConjunction(...) / ->specifyDisjunction(...)
 * — the native bodies for the shadowing classes, the methods otherwise
 * (arguments borrowed); UNDEF = pending exception */
zv::Val pt_conditional_expression_holder_helper_build_branch_union_augment(zend_object *helper, zval *nodeScopeResolver, zval *leftTypes, zval *rightTypes, zval *leftFilteredScope, zval *rightFilteredScope, zval *types);
zv::Val pt_conditional_expression_holder_helper_build_conditional_holder_recipe(zend_object *helper, zval *composeScope, zval *conditionSpecifiedTypes, zval *holderSpecifiedTypes, bool holdersFromSureTypes, bool holderSideIsNegated, zval *nonVariableTargetScope, zval *holderSideExpr);
zv::Val pt_boolean_narrowing_helper_specify_conjunction(zend_object *helper, zval *nodeScopeResolver, zval *s, zval *context, zval *rootExpr, zval *leftExpr, zval *leftTypesCallback, zval *leftTruthyScope, zval *leftFalseyScope, zval *rightExpr, zval *rightTypesCallback, zval *rightFalseyScope);
zv::Val pt_boolean_narrowing_helper_specify_disjunction(zend_object *helper, zval *nodeScopeResolver, zval *s, zval *context, zval *rootExpr, zval *leftExpr, zval *leftTypesCallback, zval *leftTypeCallback, zval *leftTruthyScope, zval *leftFalseyScope, zval *rightExpr, zval *rightTypesCallback, zval *rightTypeCallback, zval *rightTruthyScope);

/* }}} */

/* {{{ TypeSpecifier.cpp — the shadowing PHPStan\Analyser\TypeSpecifier */

extern zend_class_entry *pt_ce_type_specifier;
/* $typeSpecifier->specifyTypesInCondition($scope, $expr, $context) — the
 * native body for the shadowing class, the method otherwise (arguments
 * borrowed); UNDEF = pending exception */
zv::Val pt_type_specifier_specify_types_in_condition(zend_object *typeSpecifier, zval *scope, zend_object *expr, zend_object *context);
/* ReflectionAccess.cpp — ExtensionClassHelper::getExtensionClassNames(
 * $reflectionProvider, $className): the static memo's list when computed,
 * the method otherwise (arguments borrowed); UNDEF = pending exception */
zv::Val pt_extension_class_helper_get_extension_class_names(zval *reflectionProvider, zval *className);

/* }}} */

/* {{{ the narrowing helpers (DefaultNarrowingHelper.cpp,
 * IdenticalNarrowingHelper.cpp) and the direct entries they read through */

/* ExpressionResult.cpp — $result->getExpr() / ->containsNullsafe() /
 * ->getTypeOnScope($scope, $useNativeTypes) / ->getCreatedTypesForScope($scope,
 * $type, $context) / ->getSpecifiedTypesForScope($scope, $context) /
 * ->getIssetabilityResolution($scope, $useNativeTypes): the native body for a
 * native result, the method otherwise (everything borrowed); UNDEF / false =
 * pending exception */
zv::Val pt_expression_result_get_created_types_for_scope(zval *result, zval *scope, zval *type, zval *context);
zv::Val pt_expression_result_get_specified_types_for_scope(zval *result, zval *scope, zval *context);

/* MutatingScope.cpp — $scope->toWalkScope() /
 * ->specifyTypesOfNewWorldHandlerNode($node, $context) /
 * ->getCurrentExpressionResultStorage() / ->getStateType($expr) /
 * ->hasExpressionType($node) / ->getMethodReflection($type, $methodName) /
 * ->resolveTypeByName($name): the native body for exactly a MutatingScope,
 * the method by name otherwise; $scope->nativeTypesPromoted of any scope
 * object. UNDEF / false = pending exception */
zv::Val pt_mutating_scope_to_walk_scope(zend_object *scope);

/* ExprPrinter.cpp — $exprPrinter->printExpr($expr): the native body for the
 * shadowing ExprPrinter, the method otherwise; owned string, NULL = pending
 * exception */
zend_string *pt_expr_printer_print(zval *exprPrinter, zend_object *expr);

/* SpecifiedTypes.cpp — (new SpecifiedTypes($sureTypes,
 * $sureNotTypes))->setRootExpr($rootExpr) in one allocation (NULL for the []
 * defaults / a null root); UNDEF = pending exception */
zv::Val pt_specified_types_new_with_root_expr(zval *sureTypes, zval *sureNotTypes, zval *rootExpr);

/* DefaultNarrowingHelper.cpp — the shadowing class and the public methods
 * for native callers: the native body for the native class, the method by
 * name otherwise (everything borrowed; a nullable argument NULL or IS_NULL
 * for null; $chainResults the by-reference array, IS_REFERENCE or not);
 * UNDEF / false = pending exception */
extern zend_class_entry *pt_ce_default_narrowing_helper;
zv::Val pt_default_narrowing_helper_specify_types_for_node(zval *helper, zval *scope, zval *node, zval *context);
zv::Val pt_default_narrowing_helper_specify_default_types(zval *helper, zval *expr, zval *context);
zv::Val pt_default_narrowing_helper_specify_default_types_with_plain_twin(zval *helper, zval *expr, zval *exprResult, zval *context, zval *s);
zv::Val pt_default_narrowing_helper_to_sure_types(zval *helper, zval *types, zval *evaluationScope);
zv::Val pt_default_narrowing_helper_create_subject_types(zval *helper, zval *s, zval *subject, zval *subjectResult, zval *type, zval *context);
zv::Val pt_default_narrowing_helper_create_subject_types_from_result_state(zval *helper, zval *s, zval *subject, zval *subjectResult, zval *type, zval *context);
zv::Val pt_default_narrowing_helper_specify_default_types_with_nullsafe_fan(zval *helper, zval *expr, zval *context, zval *beforeScope, bool nativeTypesPromoted);
zv::Val pt_default_narrowing_helper_create_nullsafe_receiver_only_types(zval *helper, zval *s, zval *subject, zval *subjectResult, zval *type, zval *context);
/* $helper->isSubjectValueRemembered($subjectResult, $subject); false = pending exception */
[[nodiscard]] bool pt_default_narrowing_helper_is_subject_value_remembered(zval *helper, zval *subjectResult, zval *subject, bool &out);
/* $helper->callMayHaveBeenSkipped($receiverResult, $receiverType, $context);
 * $receiverResult NULL (or a null zval) for null; false = pending exception */
[[nodiscard]] bool pt_default_narrowing_helper_call_may_have_been_skipped(zval *helper, zval *receiverResult, zval *receiverType, zval *context, bool &out);
zv::Val pt_default_narrowing_helper_create_for_subject(zval *helper, zval *subject, zval *type, zval *context, zval *scope, zval *resultFor = NULL);
[[nodiscard]] bool pt_default_narrowing_helper_capture_chain_results(zval *helper, zval *node, zval *storage, zval *chainResults);
zv::Val pt_default_narrowing_helper_build_chain_type_reader(zval *helper, zval *chainResults, zval *s);
zv::Val pt_default_narrowing_helper_create_isset_truthy_chain_types(zval *helper, zval *s, zval *issetExpr, zval *readType, zval *rootExpr, zval *context);
zv::Val pt_default_narrowing_helper_create_isset_single_subject_non_true_types(zval *helper, zval *s, zval *issetExpr, zval *varResult, zval *readType, zval *context, zval *rootExpr);
zv::Val pt_default_narrowing_helper_specify_types_from_asserts(zval *helper, zval *context, zval *call, zval *assertions, zval *parametersAcceptor, zval *scope);
zv::Val pt_default_narrowing_helper_specify_types_from_conditional_return_type(zval *helper, zval *context, zval *call, zval *parametersAcceptor, zval *scope);

/* IdenticalNarrowingHelper.cpp — the shadowing class and the public methods
 * for native callers: the native body for the native class, the method by
 * name otherwise (everything borrowed; a nullable argument NULL or IS_NULL
 * for null); UNDEF = pending exception */
extern zend_class_entry *pt_ce_identical_narrowing_helper;
zv::Val pt_identical_narrowing_helper_specify_identical(zval *helper, zval *nodeScopeResolver, zval *left, zval *right, zval *leftResult, zval *rightResult, zval *context, zval *evaluationScope, zval *leftArgResult, zval *rightArgResult, zval *identicalTypeCallback);
zv::Val pt_identical_narrowing_helper_specify_equal(zval *helper, zval *nodeScopeResolver, zval *left, zval *right, zval *leftResult, zval *rightResult, zval *context, zval *evaluationScope, zval *leftArgResult, zval *rightArgResult);
zv::Val pt_identical_narrowing_helper_specify_identical_against_type(zval *helper, zval *subject, zval *subjectResult, zval *constantExpr, zval *constantType, zval *context, zval *evaluationScope, zval *subjectArgResult, zval *identicalTypeCallback);
zv::Val pt_identical_narrowing_helper_capture_first_arg_result(zval *helper, zval *side, zval *storage);
/* {{{ the walk hub: NodeScopeResolver.cpp, StatementsHandler.cpp,
 * StatementListWalkState.cpp, NonNullabilityHelper.cpp, and the direct
 * entries they added to their collaborators */

extern zend_class_entry *pt_ce_statement_list_walk_state;
extern zend_class_entry *pt_ce_non_nullability_helper;
extern zend_class_entry *pt_ce_statements_handler;
extern zend_class_entry *pt_ce_node_scope_resolver;

/* NodeScopeResolver.cpp — $nodeScopeResolver->processExprNode(...) /
 * processStmtNode(...) / processStmtNodesInternal(...) /
 * processExprOnDemand($expr, $scope, $storage) /
 * processSyntheticOnDemand($expr, $scope) / findScopeStateType($expr,
 * $scope) (a Type or null) / readScopeStateOrSyntheticType($expr, $scope) /
 * requireScopeStateType($expr, $scope) /
 * readTypeOfMaybeStored($expr, $scope) / storeExpressionResult(...) /
 * callNodeCallback(...) / callNodeCallbackWithExpression(...) /
 * suspendNodeGatherers() / restoreNodeGatherers($gatherers) /
 * observingTemplateArgumentFrame($scope) (a frame or null) /
 * replayRecordingRange(...): the native body for exactly the native class
 * (not final: a PHP subclass may override), the method otherwise; every
 * argument borrowed; UNDEF / false = pending exception */
zv::Val pt_node_scope_resolver_process_expr_node(zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *context);
zv::Val pt_node_scope_resolver_process_stmt_node(zval *nodeScopeResolver, zval *stmt, zval *scope, zval *storage, zval *nodeCallback, zval *context);
zv::Val pt_node_scope_resolver_process_stmt_nodes_internal(zval *nodeScopeResolver, zval *parentNode, zval *stmts, zval *scope, zval *storage, zval *nodeCallback, zval *context);
/* $nodeScopeResolver->processLoopPassStmtNodes(...); previous IS_NULL for
 * the first pass, record receives this pass's [entries, recording] */
zv::Val pt_node_scope_resolver_process_loop_pass_stmt_nodes(zval *nodeScopeResolver, zval *parentNode, zval *stmts, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *previous, zv::Val &record);
zv::Val pt_node_scope_resolver_process_loop_final_stmt_nodes(zval *nodeScopeResolver, zval *parentNode, zval *stmts, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *lastPass);
[[nodiscard]] bool pt_node_scope_resolver_is_context_sensitive_statement(zval *nodeScopeResolver, zval *stmt, bool &out);
zv::Val pt_node_scope_resolver_process_expr_on_demand(zval *nodeScopeResolver, zval *expr, zval *scope, zval *storage);
zv::Val pt_node_scope_resolver_process_synthetic_on_demand(zval *nodeScopeResolver, zval *expr, zval *scope);
zv::Val pt_node_scope_resolver_find_scope_state_type(zval *nodeScopeResolver, zval *expr, zval *scope);
zv::Val pt_node_scope_resolver_read_scope_state_or_synthetic_type(zval *nodeScopeResolver, zval *expr, zval *scope);
zv::Val pt_node_scope_resolver_require_scope_state_type(zval *nodeScopeResolver, zval *expr, zval *scope);
zv::Val pt_node_scope_resolver_read_type_of_maybe_stored(zval *nodeScopeResolver, zval *expr, zval *scope);
[[nodiscard]] bool pt_node_scope_resolver_store_expression_result(zval *nodeScopeResolver, zval *storage, zval *expr, zval *expressionResult);
[[nodiscard]] bool pt_node_scope_resolver_call_node_callback(zval *nodeScopeResolver, zval *nodeCallback, zval *node, zval *scope, zval *storage);
[[nodiscard]] bool pt_node_scope_resolver_call_node_callback_with_expression(zval *nodeScopeResolver, zval *nodeCallback, zval *expr, zval *scope, zval *storage, zval *context);
zv::Val pt_node_scope_resolver_suspend_node_gatherers(zval *nodeScopeResolver);
[[nodiscard]] bool pt_node_scope_resolver_restore_node_gatherers(zval *nodeScopeResolver, zval *gatherers);
zv::Val pt_node_scope_resolver_observing_template_argument_frame(zval *nodeScopeResolver, zval *scope);
[[nodiscard]] bool pt_node_scope_resolver_replay_recording_range(zval *nodeScopeResolver, zval *recording, zend_long from, zend_long to, zval *nodeCallback, zval *storage, zval *scope);

/* StatementsHandler.cpp — $statementsHandler->processNodesWithStorage(...)
 * (what the statements depend on: a Dependencies or null) /
 * doProcessStmtNodes(...) / processStmtVarAnnotation(...) ($defaultExpr
 * NULL for null) / getOverridingThrowPoints($statement, $scope) (a list or
 * null) / emitVarTagChangedNode(...): the native body for the native
 * class, the method otherwise; UNDEF / false = pending exception */
zv::Val pt_statements_handler_process_nodes_with_storage(zval *handler, zval *nodeScopeResolver, zval *nodes, zval *scope, zval *storage, zval *nodeCallback);
/* $statementsHandler->getVarTagDependencies($stmt, $scope): a Dependencies or
 * null, UNDEF = pending exception */
zv::Val pt_statements_handler_get_var_tag_dependencies(zval *handler, zval *stmt, zval *scope);
zv::Val pt_statements_handler_do_process_stmt_nodes(zval *handler, zval *nodeScopeResolver, zval *parentNode, zval *stmts, zval *scope, zval *storage, zval *nodeCallback, zval *context);
/* $handler->processLoopPassStmtNodes(...): one loop convergence pass re-walking
 * only what differs from $previous (IS_NULL for the first pass); record
 * receives this pass's [entries, recording]. UNDEF = pending exception */
zv::Val pt_statements_handler_process_loop_pass_stmt_nodes(zval *handler, zval *nodeScopeResolver, zval *parentNode, zval *stmts, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *previous, zv::Val &record);
zv::Val pt_statements_handler_process_loop_final_stmt_nodes(zval *handler, zval *nodeScopeResolver, zval *parentNode, zval *stmts, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *lastPass);
zv::Val pt_statements_handler_process_stmt_var_annotation(zval *handler, zval *nodeScopeResolver, zval *scope, zval *storage, zval *stmt, zval *defaultExpr, zval *nodeCallback);
zv::Val pt_statements_handler_get_overriding_throw_points(zval *handler, zval *statement, zval *scope);
zv::Val pt_statements_handler_emit_var_tag_changed_node(zval *handler, zval *nodeScopeResolver, zval *scope, zval *storage, zval *stmt, zval *defaultExpr, zval *nodeCallback);

/* StatementListWalkState.cpp — new StatementListWalkState($scope) /
 * $state->toResult(); UNDEF = pending exception */
zv::Val pt_statement_list_walk_state_new(zval *scope);
zv::Val pt_statement_list_walk_state_to_result(zval *state);

/* NonNullabilityHelper.cpp — $helper->applyPendingEnsure($expr, $result)
 * (the result itself while no ensure is pending) and
 * $resettable->resetFileAnalysisState() of any PerFileAnalysisResettable
 * (natively for the helper); UNDEF / false = pending exception */
zv::Val pt_non_nullability_helper_apply_pending_ensure(zval *helper, zval *expr, zval *result);
[[nodiscard]] bool pt_non_nullability_helper_reset_file_analysis_state(zval *resettable);

/* MutatingScope.cpp — the walk's scope calls: the native body for exactly a
 * MutatingScope, the method through the class entry for anything else
 * (NodeCallbackScope, a third-party subclass); every argument borrowed;
 * UNDEF / false = pending exception */
zv::Val pt_mutating_scope_to_node_callback_scope(zend_object *scope);
[[nodiscard]] bool pt_mutating_scope_push_expression_result_storage(zend_object *scope, zval *storage);
[[nodiscard]] bool pt_mutating_scope_pop_expression_result_storage(zend_object *scope);
zv::Val pt_mutating_scope_exit_first_level_statements(zend_object *scope);
zv::Val pt_mutating_scope_with_template_argument_frame(zend_object *scope, zval *frame);
zv::Val pt_mutating_scope_with_template_argument_constraints(zend_object *scope, zval *constraints);
zv::Val pt_mutating_scope_get_tracked_expression_type(zend_object *scope, zend_object *expr);
/* $scope->getNarrowedFromType($expr); UNDEF = pending exception */
zv::Val pt_mutating_scope_get_narrowed_from_type(zend_object *scope, zend_object *expr);
/* $scope->assignNarrowedFrom($variableName, $assignedExpr); UNDEF = pending exception */
zv::Val pt_mutating_scope_assign_narrowed_from(zend_object *scope, zend_string *variableName, zval *assignedExpr);
/* $scope->assignValueCopy($expr, $assignedExpr) */
zv::Val pt_mutating_scope_assign_value_copy(zend_object *scope, zval *expr, zval *assignedExpr);
/* $scope->assignForeachValueId($variableName, $valueId) */
zv::Val pt_mutating_scope_assign_foreach_value_id(zend_object *scope, zend_string *variableName, zend_long valueId);
/* $scope->getVariableValueId($variableName), 0 for null; false = pending exception */
[[nodiscard]] bool pt_mutating_scope_get_variable_value_id(zend_object *scope, zend_string *variableName, zend_long &out);
/* $scope->sharesSameValuesAs($other, $variableNames); false = pending exception */
[[nodiscard]] bool pt_mutating_scope_shares_same_values_as(zend_object *scope, zend_object *other, zval *variableNames, bool &out);
[[nodiscard]] bool pt_mutating_scope_equals(zend_object *scope, zend_object *otherScope, bool &out);
zv::Val pt_mutating_scope_generalize_with(zend_object *scope, zend_object *otherScope);
zv::Val pt_mutating_scope_get_differing_variable_roots(zend_object *scope, zend_object *other);
zv::Val pt_mutating_scope_get_differing_conditional_guard_roots(zend_object *scope, zend_object *other);
zv::Val pt_mutating_scope_with_recorded_statement_delta(zend_object *scope, zend_object *recordedEntry, zend_object *recordedExit);
zv::Val pt_mutating_scope_set_allowed_undefined_expression(zend_object *scope, zend_object *expr);
zv::Val pt_mutating_scope_unset_allowed_undefined_expression(zend_object *scope, zend_object *expr);
/* $scope->isUndefinedExpressionAllowed($expr); false = pending exception */
[[nodiscard]] bool pt_mutating_scope_is_undefined_expression_allowed(zend_object *scope, zend_object *expr, bool &out);
zv::Val pt_mutating_scope_break_reference(zend_object *scope, zval *expr);
zv::Val pt_mutating_scope_get_anonymous_function_return_type(zend_object *scope);
[[nodiscard]] bool pt_mutating_scope_is_in_class(zend_object *scope, bool &out);
zv::Val pt_mutating_scope_get_class_reflection(zend_object *scope);
zv::Val pt_mutating_scope_get_trait_reflection(zend_object *scope);
zv::Val pt_mutating_scope_get_file(zend_object *scope);
[[nodiscard]] bool pt_mutating_scope_can_any_variable_exist(zend_object *scope, bool &out);
zv::Val pt_mutating_scope_assign_variable(zend_object *scope, zend_string *variableName, zval *type, zval *nativeType, zval *certainty, zval *writtenArrayKey = NULL);
zv::Val pt_mutating_scope_assign_expression(zend_object *scope, zend_object *expr, zval *type, zval *nativeType);
zv::Val pt_mutating_scope_specify_expression_type(zend_object *scope, zend_object *expr, zval *type, zval *nativeType, zval *certainty);
zv::Val pt_mutating_scope_assign_object_alias(zend_object *scope, zend_string *variableName, zval *assignedExpr, zend_long certainty = PT_TRI_YES);
zv::Val pt_mutating_scope_invalidate_expression(zend_object *scope, zval *expressionToInvalidate, bool requireMoreCharacters = false, zval *invalidatingClass = NULL, bool keepPropertyFetches = false, zval *preservedPropertyNames = NULL);

/* ExpressionResult.cpp — $result->withScope($scope) / getArgsResult() /
 * getTypeOnScope($scope, $useNativeTypes) /
 * askScopeVariableStateMatches($scope, $useNativeTypes) /
 * replacesWalkOnScope($scope) / isRepeatableOnScope($scope) /
 * isScopeAuthoritative($scope) / atAskPosition($scope)
 * / asEvaluatedFrom($beforeScope) /
 * onNonNullabilityDevicedScopes($beforeScope, $scope); UNDEF / false =
 * pending exception */
zv::Val pt_expression_result_with_scope(zval *result, zval *scope);
zv::Val pt_expression_result_get_args_result(zval *result);
[[nodiscard]] bool pt_expression_result_ask_scope_variable_state_matches(zval *result, zval *scope, bool useNativeTypes, bool &out, bool ruleFacingAsk = false);
[[nodiscard]] bool pt_expression_result_replaces_walk_on_scope(zval *result, zval *scope, bool &out);
[[nodiscard]] bool pt_expression_result_is_repeatable_on_scope(zval *result, zval *scope, bool &out);
[[nodiscard]] bool pt_expression_result_is_scope_authoritative(zval *result, zval *scope, bool &out);
zv::Val pt_expression_result_at_ask_position(zval *result, zval *scope);
zv::Val pt_expression_result_as_evaluated_from(zval *result, zval *beforeScope);
zv::Val pt_expression_result_on_non_nullability_deviced_scopes(zval *result, zval *beforeScope, zval *scope);

/* ExpressionResultStorage.cpp / ExpressionResultStorageStack.cpp —
 * $storage->storeExpressionResult($expr, $result) (an exception of the
 * method left pending) and $stack->push($storage) / pop(); false = pending
 * exception */
void pt_expression_result_storage_store(zval *storage, zval *expr, zval *expressionResult);
[[nodiscard]] bool pt_expression_result_storage_stack_push(zval *stack, zval *storage);
[[nodiscard]] bool pt_expression_result_storage_stack_pop(zval *stack);

/* ExprPrinter.cpp — $exprPrinter->printExpr($expr); owned string, NULL =
 * pending exception */

/* VariableFlow.cpp — VariableFlow::all(VariableFlow::MENTION_ALL) */
zv::Val pt_variable_flow_all_mention_all();

/* }}} */

/* {{{ ChangedTypeMethodReflection.cpp, ResolvedMethodReflection.cpp — the
 * method reflections the member prototypes create (TypeTraits.cpp), which
 * every method call's reflection goes through */

extern zend_class_entry *pt_ce_changed_type_method_reflection;
extern zend_class_entry *pt_ce_resolved_method_reflection;
/* new ChangedTypeMethodReflection(...) / new ResolvedMethodReflection(...)
 * (borrowed, already of the constructor's parameter types; NULL or IS_NULL
 * for a nullable null); UNDEF = pending exception */
zv::Val pt_changed_type_method_reflection_new(zval *declaringClass, zval *reflection, zval *variants, zval *namedArgumentsVariants, zval *selfOutType, zval *throwType, zval *assertions);
zv::Val pt_resolved_method_reflection_new(zval *reflection, zval *resolvedTemplateTypeMap, zval *callSiteVarianceMap);
/* the ExtendedMethodReflection interface's methods */
enum pt_method_reflection_member
{
	PT_MR_GET_NAME = 0,
	PT_MR_GET_PROTOTYPE,
	PT_MR_GET_VARIANTS,
	PT_MR_GET_ONLY_VARIANT,
	PT_MR_GET_NAMED_ARGUMENTS_VARIANTS,
	PT_MR_GET_DECLARING_CLASS,
	PT_MR_IS_STATIC,
	PT_MR_IS_PRIVATE,
	PT_MR_IS_PUBLIC,
	PT_MR_GET_DOC_COMMENT,
	PT_MR_IS_DEPRECATED,
	PT_MR_GET_DEPRECATED_DESCRIPTION,
	PT_MR_IS_FINAL,
	PT_MR_IS_FINAL_BY_KEYWORD,
	PT_MR_IS_INTERNAL,
	PT_MR_IS_BUILTIN,
	PT_MR_GET_THROW_TYPE,
	PT_MR_HAS_SIDE_EFFECTS,
	PT_MR_IS_PURE,
	PT_MR_GET_PURE_UNLESS_CALLABLE_IS_IMPURE_PARAMETERS,
	PT_MR_GET_PURE_UNLESS_PARAMETER_PASSED_PARAMETERS,
	PT_MR_GET_SIDE_EFFECTS,
	PT_MR_GET_ASSERTS,
	PT_MR_ACCEPTS_NAMED_ARGUMENTS,
	PT_MR_GET_SELF_OUT_TYPE,
	PT_MR_RETURNS_BY_REFERENCE,
	PT_MR_IS_ABSTRACT,
	PT_MR_GET_ATTRIBUTES,
	PT_MR_MUST_USE_RETURN_VALUE,
	PT_MR_GET_RESOLVED_PHP_DOC,
	PT_MR_MEMBER_COUNT
};
/* $method-><member>() of any method reflection (borrowed): the native body
 * of a ResolvedMethodReflection / ChangedTypeMethodReflection, the method
 * through one cached site per member otherwise; UNDEF = pending exception.
 * The per-class _call entries take that native class's body unconditionally. */
zv::Val pt_extended_method_reflection_call(zval *method, pt_method_reflection_member member);
zv::Val pt_changed_type_method_reflection_call(zend_object *method, pt_method_reflection_member member);
zv::Val pt_resolved_method_reflection_call(zend_object *method, pt_method_reflection_member member);
/* the TrinaryLogic value (PT_TRI_*) of a trinary member's answer; -1 =
 * pending exception */
zend_long pt_extended_method_reflection_trinary(zval *method, pt_method_reflection_member member);

/* ClassReflection.cpp — $classReflection->getDisplayName($withTemplateTypes)
 * / ->isBuiltin() for native callers (the native body for the shadowing
 * class, the method otherwise); UNDEF / false = pending exception */
zv::Val pt_class_reflection_get_display_name(zend_object *classReflection, bool withTemplateTypes = true);
[[nodiscard]] bool pt_class_reflection_is_builtin(zend_object *classReflection, bool &out);

/* }}} */

/* {{{ SideEffects.cpp */

extern zend_class_entry *pt_ce_side_effects;
/* $sideEffects->hasAny() / ->writesParameter($parameterName) of a
 * SideEffects (final, so always the native class), the PT_TRI_* value;
 * -1 = pending exception */
/* $sideEffects->getEffectNames() !== [] ? Yes : $sideEffects->hasOnly([SideEffects::WRITES_ARGS])->negate() as PT_TRI_*; -1 = pending exception */
zend_long pt_side_effects_own(zend_object *sideEffects);
/* $sideEffects->getCalledParameters() !== [] as 1 / 0; -1 = pending exception */
int pt_side_effects_has_called_parameters(zend_object *sideEffects);
zend_long pt_side_effects_has_any(zend_object *sideEffects);
zend_long pt_side_effects_writes_parameter(zend_object *sideEffects, zend_string *parameterName);
/* $reflection->getSideEffects()->isDeterministic()->negate() as PT_TRI_*; -1 = pending exception */
zend_long pt_function_reflection_result_varies(zval *functionReflection);
zend_long pt_side_effects_is_deterministic(zend_object *sideEffects);
/* $sideEffects->has('writes-this')->or($sideEffects->has('writes-global')) of
 * $methodReflection->getSideEffects() as PT_TRI_*; -1 = pending exception */
zend_long pt_method_reflection_writes_receiver(zval *methodReflection);
zend_long pt_method_reflection_result_varies(zval *methodReflection);
/* the same two questions asked of a call's own SideEffects, such as one a
 * dynamic side effects extension returned; -1 = pending exception */
zend_long pt_side_effects_writes_receiver(zval *sideEffects);
zend_long pt_side_effects_result_varies(zval *sideEffects);
/* $functionReflection->getSideEffects()->has('reads-global') as PT_TRI_*;
 * -1 = pending exception */
zend_long pt_function_reflection_reads_global(zval *functionReflection);
/* $reflection->getSideEffects() of a FunctionReflection / an
 * ExtendedMethodReflection; UNDEF = pending exception */
zv::Val pt_function_reflection_side_effects(zval *functionReflection);
zv::Val pt_method_reflection_side_effects(zval *methodReflection);
/* $sideEffects->getListedSubEffects($effect): null or the array; UNDEF =
 * pending exception */
zv::Val pt_side_effects_listed_sub_effects(zval *sideEffects, const char *effect, size_t len);
/* whether an impure point counts for an unused expression statement: !($impurePoint->getSideEffects()?->hasOnly(['reads-global', 'nondeterministic'])->yes() ?? false)
 * of an ImpurePoint, as 1 / 0; -1 = pending exception */
int pt_impure_point_is_observable(zend_object *impurePoint);
/* $sideEffects->hasOnly([SideEffects::WRITES_ARGS])->no() && !SimpleImpurePoint::onlyLeavesErrors($sideEffects)
 * of a SideEffects as 1 / 0; -1 = pending exception */
int pt_side_effects_has_other_than_args_and_error_writes(zval *sideEffects);

/* }}} */

/* {{{ SimpleImpurePoint.cpp */

extern zend_class_entry *pt_ce_simple_impure_point;
/* new SimpleImpurePoint($identifier, $description, $certain); UNDEF =
 * pending exception */
zv::Val pt_simple_impure_point_new(zend_string *identifier, zend_string *description, bool certain, zval *sideEffects = NULL);
/* SimpleImpurePoint::createFromVariant($function, $variant, $scope, $args)
 * without the object: exists false for the twin's null, the three
 * constructor arguments otherwise (identifier a permanent interned string,
 * sideEffects UNDEF for null,
 * description owned by the caller, who releases it); $variant / $scope NULL
 * or IS_NULL for null, $args an array; false = pending exception */
struct pt_simple_impure_point_data
{
	bool exists = false;
	zend_string *identifier = nullptr;
	zend_string *description = nullptr;
	bool certain = false;
	/* the twin's $sideEffects, owned: UNDEF for null */
	zval sideEffects = {};

	pt_simple_impure_point_data() = default;
	pt_simple_impure_point_data(const pt_simple_impure_point_data &) = delete;
	pt_simple_impure_point_data &operator=(const pt_simple_impure_point_data &) = delete;
	~pt_simple_impure_point_data() { zval_ptr_dtor(&sideEffects); }
};
/* $callSideEffects: what a dynamic side effects extension described for the call, NULL for none */
[[nodiscard]] bool pt_simple_impure_point_resolve(zval *function, zval *variant, zval *scope, zval *args, pt_simple_impure_point_data &out, zval *callSideEffects = NULL);

/* }}} */

/* {{{ MethodCallHandler.cpp, DynamicReturnTypeStoragePrimer.cpp */

extern zend_class_entry *pt_ce_method_call_handler;
extern zend_class_entry *pt_ce_dynamic_return_type_storage_primer;
/* $popPrimedStorage = $primer->pushPrimedStorage($scope, $argsResult) and,
 * in the caller's finally, $popPrimedStorage(): the native primer pushes
 * and records whether it did (no closure), any other primer's method runs
 * and its closure is kept in pop (owned, UNDEF otherwise). push false /
 * pop false = pending exception; pop releases the closure either way. */
struct pt_primed_storage
{
	zend_object *scope = nullptr;
	bool pushed = false;
	zval pop;
};
[[nodiscard]] bool pt_dynamic_return_type_storage_primer_push(zval *primer, zval *scope, zval *argsResult, pt_primed_storage &out);
[[nodiscard]] bool pt_dynamic_return_type_storage_primer_pop(pt_primed_storage &primed);

/* MutatingScope.cpp — the method call handler's scope calls, next to the
 * walk's above ($scope->invalidateExpression() with its optional parameters
 * is declared there): the native body for exactly a MutatingScope, the
 * method through the class entry otherwise; UNDEF = pending exception */
zv::Val pt_mutating_scope_get_naked_method(zend_object *scope, zval *typeWithMethod, zend_string *methodName);
zv::Val pt_mutating_scope_invalidate_volatile_expressions(zend_object *scope, bool globalStateReads);
zv::Val pt_mutating_scope_enter_closure_call(zend_object *scope, zval *thisType, zval *nativeThisType);
zv::Val pt_mutating_scope_restore_original_scope_after_closure_bind(zend_object *scope, zval *originalScope);
zv::Val pt_mutating_scope_merge_initialized_properties(zend_object *scope, zval *calledMethodScope);
zv::Val pt_mutating_scope_get_function_name(zend_object *scope);

/* ExpressionResult.cpp — $result->finalize(...) /
 * ->getKeepVoidType($nativeTypesPromoted) ($variableFlow NULL or IS_NULL
 * for null); UNDEF = pending exception */
zv::Val pt_expression_result_finalize(zval *result, zval *scope, bool hasYield, bool isAlwaysTerminating, zval *throwPoints, zval *impurePoints, zval *variableFlow, zval *dependencies);
/* $result->withDependencies($dependencies) ($dependencies NULL or IS_NULL for null) */
zv::Val pt_expression_result_with_dependencies(zval *result, zval *dependencies);
zv::Val pt_expression_result_get_keep_void_type(zval *result, bool nativeTypesPromoted);

/* VariableFlow.cpp — VariableFlow::exit(VariableFlow::STOP);
 * VariableFlowBuilder.cpp — VariableFlowBuilder::effects($expr, $throwPoints,
 * $readsProperties, $scope) / ::arguments($call, $argsResult, $storage);
 * UNDEF = pending exception */
zv::Val pt_variable_flow_exit_stop();
zv::Val pt_variable_flow_builder_effects(zval *expr, HashTable *throwPoints, bool readsProperties, zval *scope);
/* false = pending exception */
[[nodiscard]] bool pt_variable_flow_builder_is_this(zval *expr, bool &out);
[[nodiscard]] bool pt_variable_flow_builder_can_call_magic_method(zval *type, zend_string *methodName, bool &out);
/* Mirrors VariableFlowBuilder::isPropertyName() */
static inline bool pt_variable_flow_builder_is_property_name(zend_string *name)
{
	return ZSTR_LEN(name) >= 2 && ((ZSTR_VAL(name)[0] == '-' && ZSTR_VAL(name)[1] == '>') || (ZSTR_VAL(name)[0] == ':' && ZSTR_VAL(name)[1] == ':'));
}
zv::Val pt_variable_flow_builder_arguments(zval *call, zval *argsResult, zval *storage);

/* TypeUtils.cpp — TypeUtils::findThisType($type) (the ThisType or null);
 * UNDEF = pending exception */
zv::Val pt_type_utils_find_this_type(zval *type);

/* the method call handler's collaborators: EarlyTerminatingCallHelper.cpp —
 * $helper->isEarlyTerminatingMethodCall($methodName, $calledOnType);
 * MethodCallReturnTypeHelper.cpp — $helper->methodCallReturnType($scope,
 * $typeWithMethod, $methodName, $methodCall, $preResolvedAcceptor,
 * $argsResult) (the type or null; the last two NULL or IS_NULL for null);
 * MethodThrowPointHelper.cpp — $helper->getThrowPoints($methodReflection,
 * $parametersAcceptor, $normalizedMethodCall, $scope, $context,
 * $methodCallReturnType) (a list of throw points); TypeSpecifier.cpp —
 * $typeSpecifier->getMethodTypeSpecifyingExtensionsForClass($className):
 * the native body for the shadowing class, the method otherwise (everything
 * borrowed); UNDEF / false = pending exception */
[[nodiscard]] bool pt_early_terminating_call_helper_is_early_terminating_method_call(zval *helper, zval *methodName, zval *calledOnType, bool &out);
zv::Val pt_method_call_return_type_helper_method_call_return_type(zval *helper, zval *scope, zval *typeWithMethod, zval *methodName, zval *methodCall, zval *preResolvedAcceptor, zval *argsResult);
zv::Val pt_method_throw_point_helper_get_throw_points(zval *helper, zval *methodReflection, zval *parametersAcceptor, zval *normalizedMethodCall, zval *scope, zval *context, zval *methodCallReturnType);
zv::Val pt_type_specifier_get_method_type_specifying_extensions_for_class(zend_object *typeSpecifier, zval *className);

/* }}} */

/* {{{ the assignment handlers (AssignHandler.cpp, AssignOpHandler.cpp) and
 * the direct entries they added to the native classes they call */

/* MutatingScope.cpp — $scope->enterExpressionAssign($expr, $isPlainWrite) /
 * exitExpressionAssign($expr) / assignInitializedProperty($fetchedOnType,
 * $propertyName) / addConditionalExpressions($exprString, $holders) /
 * getStaticPropertyReflection($type, $propertyName) / getDefinedVariables() /
 * getMaybeDefinedVariables() / isDeclareStrictTypes(): the native body for
 * exactly a MutatingScope, the method by name otherwise (every argument
 * borrowed); UNDEF / false = pending exception */
zv::Val pt_mutating_scope_enter_expression_assign(zend_object *scope, zend_object *expr, bool isPlainWrite);
zv::Val pt_mutating_scope_exit_expression_assign(zend_object *scope, zend_object *expr);
zv::Val pt_mutating_scope_assign_initialized_property(zend_object *scope, zval *fetchedOnType, zend_string *propertyName);
zv::Val pt_mutating_scope_add_conditional_expressions(zend_object *scope, zend_string *exprString, HashTable *conditionalExpressionHolders);
zv::Val pt_mutating_scope_get_static_property_reflection(zend_object *scope, zval *typeWithProperty, zend_string *propertyName);
zv::Val pt_mutating_scope_get_defined_variables(zend_object *scope);
zv::Val pt_mutating_scope_get_maybe_defined_variables(zend_object *scope);
[[nodiscard]] bool pt_mutating_scope_is_declare_strict_types(zend_object *scope, bool &out);

/* NodeScopeResolver.cpp — $nodeScopeResolver->getAssignedVariables($expr) /
 * ->readStoredResult($expr, $storage) /
 * ->lookForSetAllowedUndefinedExpressions($scope, $expr); NonNullabilityHelper.cpp
 * — $helper->ensureNonNullability($scope, $expr): the native body for the
 * native class, the method otherwise (everything borrowed); UNDEF = pending
 * exception */
zv::Val pt_node_scope_resolver_get_assigned_variables(zval *nodeScopeResolver, zval *expr);
zv::Val pt_node_scope_resolver_read_stored_result(zval *nodeScopeResolver, zval *expr, zval *storage);
zv::Val pt_node_scope_resolver_look_for_set_allowed_undefined_expressions(zval *nodeScopeResolver, zval *scope, zval *expr);
zv::Val pt_non_nullability_helper_ensure_non_nullability(zval *helper, zval *scope, zval *expr);
/* MethodThrowPointHelper.cpp — $helper->getThrowPointsForCallOnType($scope,
 * $context, $calledOnType, $methodCall); UNDEF = pending exception */
zv::Val pt_method_throw_point_helper_get_throw_points_for_call_on_type(zval *helper, zval *scope, zval *context, zval *calledOnType, zval *methodCall);

/* VariableFlowBuilder.cpp — VariableFlowBuilder::targetRead($target, $storage,
 * $read, $targetId) / targetWrite($target, $kind, $scope, $storage,
 * $redundant) / writeSite($target, $kind, $scope, $storage) /
 * escapeRoot($expr) (NULL or an IS_NULL zval for null, everything borrowed);
 * a flow / VariableWrite or null, UNDEF = pending exception */
zv::Val pt_variable_flow_builder_target_read(zval *target, zval *storage, bool read, zval *targetId);
zv::Val pt_variable_flow_builder_target_write(zval *target, zend_long kind, zval *scope, zval *storage, zval *redundant);
zv::Val pt_variable_flow_builder_write_site(zval *target, zend_long kind, zval *scope, zval *storage);
zv::Val pt_variable_flow_builder_escape_root(zval *expr);
/* VariableFlow.cpp — VariableFlow::inputs($writeId, $targetId) /
 * choice(...$branches); UNDEF = pending exception */
zv::Val pt_variable_flow_inputs(zend_long writeId, zval *targetId);
zv::Val pt_variable_flow_choice(uint32_t argc, zval *argv);

/* AssignHandler.cpp — the shadowing class entry, its registrar and
 * $assignHandler->prepareTarget(...) / ->applyWrite(...) /
 * ->processVirtualAssign(...) / ->processByRefArgumentWrite(...) for native callers: the native body for the
 * shadowing class, the method otherwise (everything borrowed,
 * $assignedValueResult / $assignedExprResult NULL for null); UNDEF = pending
 * exception */
extern zend_class_entry *pt_ce_assign_handler;
zv::Val pt_assign_handler_prepare_target(zval *handler, zval *nodeScopeResolver, zval *scope, zval *storage, zval *stmt, zval *var, zval *assignedExpr, zval *nodeCallback, zval *context, zval *mode);
zv::Val pt_assign_handler_apply_write(zval *handler, zval *nodeScopeResolver, zval *target, zval *valueResult, zval *assignedValueResult, zval *stmt, zval *storage, zval *nodeCallback, zval *context);
zv::Val pt_assign_handler_process_virtual_assign(zval *handler, zval *nodeScopeResolver, zval *scope, zval *storage, zval *stmt, zval *var, zval *assignedExpr, zval *nodeCallback, zval *assignedExprResult);
zv::Val pt_assign_handler_process_by_ref_argument_write(zval *handler, zval *nodeScopeResolver, zval *scope, zval *storage, zval *stmt, zval *argValue, zval *writtenType, zval *nodeCallback);
/* $assignHandler->createEvaluatedTarget($nodeScopeResolver, $target, $scope, $storage) */
zv::Val pt_assign_handler_create_evaluated_target(zval *handler, zval *nodeScopeResolver, zval *target, zval *scope, zval *storage);
/* $assignHandler->createPickerMemberConditionalExpressionHolders(...) ($readFlow IS_NULL for null) */
zv::Val pt_assign_handler_create_picker_member_conditional_expression_holders(zval *handler, zval *nodeScopeResolver, zval *scope, zval *scopeAfterRead, zend_string *variableName, zval *writtenVariableNames, zval *readExpr, zval *readFlow, zval *readType, bool readsIterableValue);
/* AssignOpHandler.cpp */
extern zend_class_entry *pt_ce_assign_op_handler;

/* }}} */

/* {{{ the statement handlers (ExpressionHandler.cpp, ReturnHandler.cpp,
 * EchoHandler.cpp, BlockHandler.cpp, NopHandler.cpp) and the direct entries
 * they read through */

extern zend_class_entry *pt_ce_expression_handler;
extern zend_class_entry *pt_ce_return_handler;
extern zend_class_entry *pt_ce_echo_handler;
extern zend_class_entry *pt_ce_block_handler;
extern zend_class_entry *pt_ce_nop_handler;

/* ExpressionResult.cpp — $result->getTruthyScope() / ->getFalseyScope()
 * (withScope() is declared with the walk hub's entries): the native body for
 * a native result, the method otherwise (everything borrowed); UNDEF =
 * pending exception */
zv::Val pt_expression_result_get_truthy_scope(zval *result);
zv::Val pt_expression_result_get_falsey_scope(zval *result);

/* VariableFlow.cpp — VariableFlow::exit($kind, $level, $name) for the kind
 * constants RETURN / BREAK / CONTINUE / STOP ($name NULL for null) and
 * VariableFlow::conditional($condition, $if, $else, $truthy) (the flows NULL
 * or IS_NULL for null, $truthy -1 for null, else 0/1); UNDEF = pending
 * exception */
enum pt_variable_flow_exit_kind
{
	PT_VARIABLE_FLOW_EXIT_RETURN,
	PT_VARIABLE_FLOW_EXIT_BREAK,
	PT_VARIABLE_FLOW_EXIT_CONTINUE,
	PT_VARIABLE_FLOW_EXIT_STOP,
};
zv::Val pt_variable_flow_exit(pt_variable_flow_exit_kind kind, zend_long level = 1, zend_string *name = NULL);
zv::Val pt_variable_flow_conditional(zval *condition, zval *ifFlow, zval *elseFlow);

/* MutatingScope.cpp — $scope->getAnonymousFunctionReflection(): the native
 * body for a MutatingScope (or a subclass inheriting the method), the
 * method by name otherwise; UNDEF = pending exception */
zv::Val pt_mutating_scope_get_anonymous_function_reflection(zend_object *scope);

/* NodeScopeResolver.cpp — $nodeScopeResolver->pushNodeGatherer($gatherer) /
 * ->popNodeGatherer() / ->collectReturnSend($scope, $returnedResult): the
 * native body for exactly the native class, the method otherwise (everything
 * borrowed); false / UNDEF = pending exception */
[[nodiscard]] bool pt_node_scope_resolver_push_node_gatherer(zval *nodeScopeResolver, zval *gatherer);
[[nodiscard]] bool pt_node_scope_resolver_pop_node_gatherer(zval *nodeScopeResolver);
zv::Val pt_node_scope_resolver_collect_return_send(zval *nodeScopeResolver, zval *scope, zval *returnedResult);
/* ->collectYieldSend($scope, $keyType, $valueType) (NULL for null) /
 * ->collectYieldFromSend($scope, $delegatedType); UNDEF = pending exception */
zv::Val pt_node_scope_resolver_collect_yield_send(zval *nodeScopeResolver, zval *scope, zval *keyType, zval *valueType);
zv::Val pt_node_scope_resolver_collect_yield_from_send(zval *nodeScopeResolver, zval *scope, zval *delegatedType);

/* }}} */

/* {{{ the declaration statement handlers (ClassMethodHandler.cpp,
 * FunctionHandler.cpp, ClassLikeHandler.cpp) and the direct entries they
 * call */

extern zend_class_entry *pt_ce_class_method_handler;
extern zend_class_entry *pt_ce_function_handler;
extern zend_class_entry *pt_ce_class_like_handler;

/* MutatingScope.cpp — $scope->enterClassMethod(...$argv) (the 20 positional
 * arguments) / ->enterFunction(...$argv) (the 16 positional arguments) /
 * ->enterClass($classReflection) / ->rememberConstructorScope() /
 * ->invalidateExistenceCheckExpressions($functionNames, $declaredSymbolName)
 * (IS_NULL for null) / ->getNamespace(), next to the walk hub's
 * push/popExpressionResultStorage(), assignExpression() and getFile(): the
 * native body for exactly a MutatingScope (or one inheriting a named
 * handler) with arguments passing the glue's checks, the method by name
 * otherwise (everything borrowed); UNDEF = pending exception */
zv::Val pt_mutating_scope_enter_class_method(zend_object *scope, zval *argv);
zv::Val pt_mutating_scope_enter_function(zend_object *scope, zval *argv);
zv::Val pt_mutating_scope_enter_class(zend_object *scope, zval *classReflection);
zv::Val pt_mutating_scope_remember_constructor_scope(zend_object *scope);
zv::Val pt_mutating_scope_invalidate_existence_check_expressions(zend_object *scope, zval *functionNames, zval *declaredSymbolName);
zv::Val pt_mutating_scope_get_namespace(zend_object *scope);

/* ClassReflection.cpp — $classReflection->hasConstructor() /
 * ->getConstructor() / ->isReadOnly() / ->getFileName() /
 * ->evictPrivateSymbols(): the native body for the shadowing class, the
 * method otherwise; false / UNDEF = pending exception */
[[nodiscard]] bool pt_class_reflection_has_constructor(zend_object *classReflection, bool &out);
zv::Val pt_class_reflection_get_constructor(zend_object *classReflection);
[[nodiscard]] bool pt_class_reflection_is_read_only(zend_object *classReflection, bool &out);
zv::Val pt_class_reflection_get_file_name(zend_object *classReflection);
[[nodiscard]] bool pt_class_reflection_evict_private_symbols(zend_object *classReflection);

/* VariableLivenessResolver.cpp — VariableLivenessResolver::resolve($function,
 * $flow) ($flow NULL or IS_NULL for null); UNDEF = pending exception */
zv::Val pt_variable_liveness_resolver_resolve(zval *function, zval *flow);

/* ClassStatementsGatherer.cpp — new ClassStatementsGatherer($classReflection,
 * $nodeCallback) / its collected lists (getProperties() ... getPropertyAssigns()
 * of an instance of the shadowing class); UNDEF = pending exception */
enum pt_class_statements_gatherer_list
{
	PT_CSG_LIST_PROPERTIES,
	PT_CSG_LIST_METHODS,
	PT_CSG_LIST_METHOD_CALLS,
	PT_CSG_LIST_PROPERTY_USAGES,
	PT_CSG_LIST_CONSTANTS,
	PT_CSG_LIST_CONSTANT_FETCHES,
	PT_CSG_LIST_RETURN_STATEMENT_NODES,
	PT_CSG_LIST_PROPERTY_ASSIGNS,
};
zv::Val pt_class_statements_gatherer_new(zval *classReflection, zval *nodeCallback);
zv::Val pt_class_statements_gatherer_get(zval *gatherer, pt_class_statements_gatherer_list list);

/* }}} */

/* {{{ IfHandler.cpp */

extern zend_class_entry *pt_ce_if_handler;

/* }}} */

/* {{{ StaticCallHandler.cpp — the call handlers share CallHandlerSupport.h */

extern zend_class_entry *pt_ce_static_call_handler;

/* MutatingScope.cpp — $scope->resolveName($name) /
 * ->enterClosureBind($thisType, $nativeThisType, $scopeClasses) ($thisType /
 * $nativeThisType NULL or IS_NULL for null): the native body for exactly a
 * MutatingScope (resolveName() also for a subclass inheriting it), the
 * method otherwise; UNDEF = pending exception
 * (assignInitializedProperty() is declared with the assignment handlers') */
zv::Val pt_mutating_scope_resolve_name(zend_object *scope, zend_object *name);
zv::Val pt_mutating_scope_enter_closure_bind(zend_object *scope, zval *thisType, zval *nativeThisType, zval *scopeClasses);

/* ClassReflection.cpp — $classReflection->is($className) /
 * ->isSubclassOfClass($class) for native callers (the native body for the
 * shadowing class, the method otherwise); false = pending exception */
[[nodiscard]] bool pt_class_reflection_is(zend_object *classReflection, zval *className, bool &out);
[[nodiscard]] bool pt_class_reflection_is_subclass_of_class(zend_object *classReflection, zval *otherClassReflection, bool &out);

/* TypeSpecifier.cpp — $typeSpecifier->getStaticMethodTypeSpecifyingExtensionsForClass($className):
 * the native body for the shadowing class, the method otherwise; UNDEF =
 * pending exception */
zv::Val pt_type_specifier_get_static_method_type_specifying_extensions_for_class(zend_object *typeSpecifier, zval *className);

/* }}} */

/* {{{ NewHandler.cpp */

extern zend_class_entry *pt_ce_new_handler;

/* ClassReflection.cpp — $classReflection->isFinal() (false = pending
 * exception) / ->asFinal() / ->getTemplateTypeMap() /
 * ->getActiveTemplateTypeMap() / ->typeMapToList($typeMap) /
 * ->withTypes($types) (UNDEF = pending exception): the native body for the
 * shadowing class, the method otherwise (hasConstructor() /
 * getConstructor() are declared with the declaration statement handlers') */
[[nodiscard]] bool pt_class_reflection_is_final(zend_object *classReflection, bool &out);
zv::Val pt_class_reflection_as_final(zend_object *classReflection);
zv::Val pt_class_reflection_get_template_type_map(zend_object *classReflection);
zv::Val pt_class_reflection_get_active_template_type_map(zend_object *classReflection);
zv::Val pt_class_reflection_type_map_to_list(zend_object *classReflection, zval *typeMap);
zv::Val pt_class_reflection_with_types(zend_object *classReflection, zval *types);
/* ->inferTemplateTypesFromAncestor($resolvedAncestor, $mapArgument) with
 * $mapArgument as a C function over (context, type, templateType), NULL for
 * none; UNDEF = pending exception */
using pt_ancestor_argument_mapper = zv::Val (*)(void *context, zval *type, zval *templateType);
zv::Val pt_class_reflection_infer_template_types_from_ancestor(zend_object *classReflection, zval *resolvedAncestor, pt_ancestor_argument_mapper mapArgument, void *context);

/* TemplateTypeMap.cpp — $map->getTypes() / ->getType($name) (the type or
 * null) / ->resolveToBounds() / ->map($cb): the native body for the
 * shadowing class, the method otherwise; UNDEF = pending exception */
zv::Val pt_template_type_map_get_types(zval *map);
zv::Val pt_template_type_map_get_type(zval *map, zend_string *name);
zv::Val pt_template_type_map_resolve_to_bounds(zval *map);
zv::Val pt_template_type_map_map(zval *map, zval *cb);

/* SimpleImpurePoint.cpp —
 * SimpleImpurePoint::resolvePureUnlessCallableIsImpureVerdict($variant,
 * $scope, $args): hasVerdict false for the twin's null, verdict the PT_TRI_*
 * value otherwise; false = pending exception */
[[nodiscard]] bool pt_simple_impure_point_resolve_verdict(zval *variant, zval *scope, zval *args, bool &hasVerdict, zend_long &verdict);
/* SimpleImpurePoint::resolvePureUnlessParameterPassedVerdict($variant,
 * $args): the same answers */
[[nodiscard]] bool pt_simple_impure_point_resolve_passed_verdict(zval *variant, zval *args, bool &hasVerdict, zend_long &verdict);
/* SimpleImpurePoint::narrowByConditionalPurity($impurePoints, $variant,
 * $scope, $args) (everything borrowed); UNDEF = pending exception */
zv::Val pt_simple_impure_point_narrow_by_conditional_purity(zval *impurePoints, zval *variant, zval *scope, zval *args);

/* }}} */

/* {{{ the VariableFlow subclasses (VariableAccessFlow.cpp,
 * VariableSequenceFlow.cpp, VariableInputFlow.cpp, VariableControlFlow.cpp):
 * final native subclasses of the native VariableFlow. The factories construct
 * a fresh instance with every promoted slot written (borrowed arguments; NULL
 * for null, or [] for an array parameter); readers compare the class entry
 * and read ptdecl::Variable*Flow::slot in place. UNDEF = pending exception */

extern zend_class_entry *pt_ce_variable_access_flow;
extern zend_class_entry *pt_ce_variable_sequence_flow;
extern zend_class_entry *pt_ce_variable_input_flow;
extern zend_class_entry *pt_ce_variable_control_flow;

/* a constructor's assignment of a promoted readonly slot declared by
 * `declaring`: the engine's "Cannot modify readonly property" Error when the
 * slot is already initialized (false), the write otherwise */
[[nodiscard]] bool pt_variable_flow_init_readonly(zend_object *self, uint32_t index, zval *value, zend_class_entry *declaring, const char *name);

/* new VariableAccessFlow($kind, $name, $write, $type, $targetId, $container, $offset) */
zv::Val pt_variable_access_flow_new(zend_string *kind, zval *name, zval *write, zval *type, zval *targetId, bool container, zval *offset);
/* new VariableSequenceFlow($kind, $children) */
zv::Val pt_variable_sequence_flow_new(zend_string *kind, zval *children);
/* new VariableInputFlow($writeId, $targetId) */
zv::Val pt_variable_input_flow_new(zend_long writeId, zval *targetId);

/* the parameters of new VariableControlFlow($kind, ...) after $kind, at the
 * twin's defaults */
struct pt_variable_control_flow_args
{
	zval *children = NULL;
	zend_string *name = NULL;
	zval *type = NULL;
	zend_long level = 1;
	bool atLeastOnce = false;
	bool canExit = true;
	zval *catches = NULL;
	zval *arrow = NULL;
	zval *cases = NULL;
	bool canRepeat = true;
	bool canContainAnyThrowable = false;
	zval *stmt = NULL;
	zval *bindings = NULL;
	zval *ownWrites = NULL;
	bool readsProperties = true;
};
zv::Val pt_variable_control_flow_new(zend_string *kind, const pt_variable_control_flow_args &args);

/* }}} */

/* {{{ VarAnnotationProcessor.cpp — the shadowing DI service and
 * $processor->processVarAnnotation($scope, $variableNames, $node, $changed)
 * for native callers: the native body for the native class, the method by
 * name otherwise (everything borrowed; $variableNames an array zval;
 * *changed set to true when a tag assigns, NULL when the caller does not
 * pass $changed). The resulting scope, UNDEF = pending exception */

extern zend_class_entry *pt_ce_var_annotation_processor;
zv::Val pt_var_annotation_processor_process_var_annotation(zval *processor, zval *scope, zval *variableNames, zval *node, bool *changed);
/* {{{ the function-call cluster (FunctionReflectionAccess.cpp,
 * OutputBufferHelper.cpp, FuncCallScopeEffectsHelper.cpp) */

/* FunctionReflectionAccess.cpp — the getters of the PHP function reflection
 * classes the call handlers read on every call: the constructor-written slot
 * of exactly NativeFunctionReflection / ExtendedFunctionVariant /
 * ExtendedNativeParameterReflection / Assertions, the method (its result
 * kept in hold) for anything else; NULL / false = pending exception */
zval *pt_function_reflection_name(zval *reflection, zv::Val &hold);
zval *pt_function_reflection_variants(zval *reflection, zv::Val &hold);
zval *pt_function_reflection_named_arguments_variants(zval *reflection, zv::Val &hold);
zval *pt_function_reflection_throw_type(zval *reflection, zv::Val &hold);
zval *pt_function_reflection_asserts(zval *reflection, zv::Val &hold);
[[nodiscard]] bool pt_function_reflection_is_builtin(zval *reflection, bool &out);
/* $reflection->hasSideEffects(): the TrinaryLogic (borrowed or in hold) */
zval *pt_function_reflection_has_side_effects(zval *reflection, zv::Val &hold);
zval *pt_parameters_acceptor_return_type(zval *acceptor, zv::Val &hold);
zval *pt_parameters_acceptor_parameters(zval *acceptor, zv::Val &hold);
[[nodiscard]] bool pt_parameter_reflection_is_optional(zval *parameter, bool &out);
zval *pt_assertions_all(zval *assertions, zv::Val &hold);

/* MutatingScope.cpp — $scope->afterExtractCall() /
 * invalidateGlobalStateWrittenBy($sideEffects); UNDEF = pending exception */
zv::Val pt_mutating_scope_after_extract_call(zend_object *scope);
zv::Val pt_mutating_scope_invalidate_global_state_written_by(zend_object *scope, zval *sideEffects);

/* OutputBufferHelper.cpp — the shadowing class and its public methods for
 * native callers (the native body for the native class, the method by name
 * otherwise); ok = false / UNDEF = pending exception */
extern zend_class_entry *pt_ce_output_buffer_helper;
zend_long pt_output_buffer_helper_get_level_delta(zval *helper, zend_string *functionName, bool &ok);
zv::Val pt_output_buffer_helper_apply_level_delta(zval *helper, zval *nodeScopeResolver, zval *scope, zend_long delta);

/* FuncCallScopeEffectsHelper.cpp — the same; $functionReflection /
 * $parametersAcceptor NULL (or IS_NULL) for null */
extern zend_class_entry *pt_ce_func_call_scope_effects_helper;
zv::Val pt_func_call_scope_effects_helper_apply_array_walk_result(zval *helper, zval *nodeScopeResolver, zval *stmt, zval *arrayWalkArrayArg, zval *arrayWalkValueTypes, zval *argsResult, zval *scope, zval *storage, zval *nodeCallback);
zv::Val pt_func_call_scope_effects_helper_apply_call_scope_effects(zval *helper, zval *nodeScopeResolver, zval *stmt, zval *normalizedExpr, zval *functionReflection, zval *parametersAcceptor, zval *callSideEffects, zval *argsResult, zval *scope, zval *scopeBeforeArgs, zval *storage, zval *nodeCallback);

/* FuncCallHandler.cpp — the shadowing class (processExpr() is its handler
 * entry) */
extern zend_class_entry *pt_ce_func_call_handler;

/* TypeSpecifier.cpp — $typeSpecifier->getFunctionTypeSpecifyingExtensions();
 * EarlyTerminatingCallHelper.cpp —
 * $helper->isEarlyTerminatingFunctionCall($name); ArgsResult.cpp —
 * $argsResult->withResolvedParametersAcceptor($acceptor (NULL or IS_NULL =
 * null)); UNDEF / false = pending exception */
zv::Val pt_type_specifier_get_function_type_specifying_extensions(zval *typeSpecifier);
[[nodiscard]] bool pt_early_terminating_call_helper_is_early_terminating_function_call(zval *helper, zend_string *functionName, bool &out);
zv::Val pt_args_result_with_resolved_parameters_acceptor(zval *argsResult, zval *resolvedParametersAcceptor);

/* ArgumentsNormalizer.cpp — ArgumentsNormalizer::reorderCallUserFuncArguments($call,
 * $scope) / ::reorderCallUserFuncArrayArguments($call, $scope) ([$callbackArg,
 * $innerFuncCall] or null; a FuncCall and a scope, borrowed); UNDEF =
 * pending exception */
zv::Val pt_arguments_normalizer_reorder_call_user_func_arguments(zval *callUserFuncCall, zval *scope);
zv::Val pt_arguments_normalizer_reorder_call_user_func_array_arguments(zval *callUserFuncArrayCall, zval *scope);

/* ReflectionAccess.cpp — ValueDependencyCollector::getContext(), the
 * context lookups are recorded in: a memoized answer is given natively only
 * when it was recorded in it already; false while it cannot be read */
[[nodiscard]] bool pt_value_dependency_context(zend_long &context);

/* FunctionReflectionAccess.cpp — $reflectionProvider->hasFunction($nameNode,
 * $namespaceAnswerer) / ->getFunction(...): the memoized answer of a
 * MemoizingReflectionProvider over a BetterReflectionProvider
 * (resolvedFunctionNames / functionReflections), the method on a miss or for
 * any other provider, name or answerer; false / UNDEF = pending exception */
[[nodiscard]] bool pt_reflection_provider_has_function(zval *provider, zval *nameNode, zval *namespaceAnswerer, bool &out);
zv::Val pt_reflection_provider_get_function(zval *provider, zval *nameNode, zval *namespaceAnswerer);

/* }}} */

/* {{{ ArgumentsHandler.cpp — the shadowing
 * PHPStan\Analyser\ArgumentsHandler */

extern zend_class_entry *pt_ce_arguments_handler;
/* $argumentsHandler->processArgs($nodeScopeResolver, $stmt, $calleeReflection,
 * $nakedMethodReflection, $parametersAcceptors, $namedArgumentsVariants,
 * $callLike, $scope, $storage, $nodeCallback, $context,
 * $closureBindScopeFactory) — the native body for the shadowing class, the
 * method otherwise ($calleeReflection / $nakedMethodReflection /
 * $namedArgumentsVariants / $closureBindScopeFactory NULL or IS_NULL for
 * null, everything borrowed); UNDEF = pending exception */
zv::Val pt_arguments_handler_process_args(zval *handler, zval *nodeScopeResolver, zval *stmt, zval *calleeReflection, zval *nakedMethodReflection, zval *parametersAcceptors, zval *namedArgumentsVariants, zval *callLike, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *closureBindScopeFactory = NULL);
/* $argumentsHandler->processDroppedArgs($nodeScopeResolver, $stmt,
 * $originalCall, $normalizedCall, $scope, $storage, $context); false =
 * pending exception */
[[nodiscard]] bool pt_arguments_handler_process_dropped_args(zval *handler, zval *nodeScopeResolver, zval *stmt, zval *originalCall, zval *normalizedCall, zval *scope, zval *storage, zval *context);
/* NodeScopeResolver.cpp — $nodeScopeResolver->lookForUnsetAllowedUndefinedExpressions($scope,
 * $expr) / ->isReturningStoredExpressionResults(): the native body for the native
 * class, the method otherwise; UNDEF / false = pending exception */
zv::Val pt_node_scope_resolver_look_for_unset_allowed_undefined_expressions(zval *nodeScopeResolver, zval *scope, zval *expr);
[[nodiscard]] bool pt_node_scope_resolver_is_returning_stored_expression_results(zval *nodeScopeResolver, bool &out);
/* MutatingScope.cpp — $scope->pushInFunctionCall($reflection, $parameter,
 * $rememberTypes) ($reflection / $parameter IS_NULL for null) /
 * ->popInFunctionCall() / ->withClosureBindScopeClasses($classes) /
 * ->restoreThis($scope) / ->getIterableValueType($type) /
 * ->getIterableKeyType($type): the native body
 * for a MutatingScope (or a subclass inheriting the method), the method by
 * name otherwise (arguments borrowed); UNDEF = pending exception */
zv::Val pt_mutating_scope_push_in_function_call(zend_object *scope, zval *reflection, zval *parameter, bool rememberTypes);
zv::Val pt_mutating_scope_pop_in_function_call(zend_object *scope);
zv::Val pt_mutating_scope_with_closure_bind_scope_classes(zend_object *scope, zval *scopeClasses);
zv::Val pt_mutating_scope_restore_this(zend_object *scope, zval *restoreThisScope);
zv::Val pt_mutating_scope_get_iterable_value_type(zend_object *scope, zval *type);
zv::Val pt_mutating_scope_get_iterable_key_type(zend_object *scope, zval *type);
/* TypeUtils.cpp — TypeUtils::findCallableType($type) (the type or null);
 * UNDEF = pending exception */
zv::Val pt_type_utils_find_callable_type(zval *type);

/* }}} */

/* {{{ the parameter value classes (PassedByReference.cpp, DummyParameter.cpp,
 * ExtendedDummyParameter.cpp); the slot readers are inline in
 * ParameterValues.h */

extern zend_class_entry *pt_ce_passed_by_reference;
extern zend_class_entry *pt_ce_dummy_parameter;
extern zend_class_entry *pt_ce_extended_dummy_parameter;
/* the twin's private mode constants */
#define PT_PASSED_BY_REFERENCE_NO 1
#define PT_PASSED_BY_REFERENCE_READS_ARGUMENT 2
#define PT_PASSED_BY_REFERENCE_CREATES_NEW_VARIABLE 3
/* PassedByReference::createNo() / createReadsArgument() /
 * createCreatesNewVariable(): the process-wide singleton, borrowed (the
 * class's static $registry holds it); NULL = pending exception */
[[nodiscard]] zend_object *pt_passed_by_reference_create_no();
[[nodiscard]] zend_object *pt_passed_by_reference_create_reads_argument();
[[nodiscard]] zend_object *pt_passed_by_reference_create_creates_new_variable();
/* the PT_PASSED_BY_REFERENCE_* mode of a PassedByReference — the slot of the
 * native class, no() / createsNewVariable() of anything else; -1 = pending
 * exception */
[[nodiscard]] zend_long pt_passed_by_reference_mode(zval *passedByReference);
/* $passedByReference->combine($other) — natively for two native instances,
 * the method otherwise (borrowed); UNDEF = pending exception */
zv::Val pt_passed_by_reference_combine(zval *passedByReference, zval *other);
/* new DummyParameter($name, $type, $optional, $passedByReference, $variadic,
 * $defaultValue) ($passedByReference / $defaultValue NULL for null, the rest
 * borrowed) / DummyParameter's constructor body on an object of it or of a
 * subclass (ExtendedDummyParameter's parent::__construct()); UNDEF / false =
 * pending exception */
zv::Val pt_dummy_parameter_new(zend_string *name, zval *type, bool optional, zval *passedByReference, bool variadic, zval *defaultValue);
[[nodiscard]] bool pt_dummy_parameter_construct(zend_object *object, zend_string *name, zval *type, bool optional, zval *passedByReference, bool variadic, zval *defaultValue);
/* new ExtendedDummyParameter(...$argv) over values as PHP code hands them
 * (borrowed): directly when they already have the parameter types, through
 * the constructor's parameter parsing otherwise; UNDEF = pending exception */
zv::Val pt_extended_dummy_parameter_new(uint32_t argc, zval *argv);

/* }}} */

/* {{{ ArgumentsNormalizer.cpp — the shadowing
 * PHPStan\Analyser\ArgumentsNormalizer */

extern zend_class_entry *pt_ce_arguments_normalizer;
/* ArgumentsNormalizer::reorderArgs($parametersAcceptor, $callArgs) (the list
 * or null) / ::reorderFuncArguments($acceptor, $functionCall) /
 * ::reorderMethodArguments($acceptor, $methodCall) /
 * ::reorderStaticCallArguments($acceptor, $staticCall) /
 * ::reorderNewArguments($acceptor, $new) (the call itself when nothing was
 * reordered, a rebuilt call, or null) — arguments borrowed, of the twin's
 * parameter types; UNDEF = pending exception */
zv::Val pt_arguments_normalizer_reorder_args(zval *parametersAcceptor, zval *callArgs);
zv::Val pt_arguments_normalizer_reorder_func_arguments(zval *parametersAcceptor, zval *functionCall);
zv::Val pt_arguments_normalizer_reorder_method_arguments(zval *parametersAcceptor, zval *methodCall);
zv::Val pt_arguments_normalizer_reorder_static_call_arguments(zval *parametersAcceptor, zval *staticCall);
zv::Val pt_arguments_normalizer_reorder_new_arguments(zval *parametersAcceptor, zval *newExpr);

/* }}} */

/* {{{ ParametersAcceptorSelector.cpp — the shadowing
 * PHPStan\Reflection\ParametersAcceptorSelector */

extern zend_class_entry *pt_ce_parameters_acceptor_selector;
/* ParametersAcceptorSelector::selectFromArgs($scope, $args, $acceptors,
 * $namedArgumentsVariants) / ::selectFromTypes($types, $acceptors, $unpack) /
 * ::combineVariantsForNormalization($args, $variants, $namedArgumentsVariants)
 * / ::combineAcceptors($acceptors) — the native bodies for arguments of the
 * twin's parameter types, the method otherwise ($namedArgumentsVariants NULL
 * or IS_NULL for null, everything borrowed); UNDEF = pending exception */
zv::Val pt_parameters_acceptor_selector_select_from_args(zval *scope, zval *args, zval *parametersAcceptors, zval *namedArgumentsVariants);
zv::Val pt_parameters_acceptor_selector_select_from_types(zval *types, zval *parametersAcceptors, bool unpack);
zv::Val pt_parameters_acceptor_selector_select_from_named_types(zval *types, zval *parametersAcceptors, zval *namedArgumentsVariants, bool unpack);
zv::Val pt_parameters_acceptor_selector_combine_variants_for_normalization(zval *args, zval *variants, zval *namedArgumentsVariants);
zv::Val pt_parameters_acceptor_selector_combine_acceptors(zval *acceptors);
/* ::applyIntrinsicArgOverrides(...) over arrays, with the four getters any
 * callables (a native closure holder included — the public method's \Closure
 * types are not re-checked) */
zv::Val pt_parameters_acceptor_selector_apply_intrinsic_arg_overrides(zval *args, zval *parametersAcceptors, zval *namedArgumentsVariants, zval *scope, zval *typeGetter, zval *nativeTypeGetter, zval *iterableValueTypeGetter, zval *iterableKeyTypeGetter);
/* ::hasAcceptorTemplateOrLateResolvableType($acceptor) /
 * ::hasAcceptorTemplateOrLateResolvableParameterType($acceptor); false =
 * pending exception */
[[nodiscard]] bool pt_parameters_acceptor_selector_has_acceptor_template_or_late_resolvable_type(zval *acceptor, bool &out);
[[nodiscard]] bool pt_parameters_acceptor_selector_has_acceptor_template_or_late_resolvable_parameter_type(zval *acceptor, bool &out);

/* }}} */

/* {{{ the property fetch handlers (PropertyHookThrowPointsResolver.cpp,
 * PropertyFetchHandler.cpp, StaticPropertyFetchHandler.cpp,
 * NullsafePropertyFetchHandler.cpp) */

extern zend_class_entry *pt_ce_property_hook_throw_points_resolver;
extern zend_class_entry *pt_ce_property_fetch_handler;
extern zend_class_entry *pt_ce_static_property_fetch_handler;
extern zend_class_entry *pt_ce_nullsafe_property_fetch_handler;

/* $resolver->getThrowPointsFromPropertyHook($scope, $propertyFetch,
 * $propertyReflection, $hookName) — the native body for the shadowing class
 * and a PhpPropertyReflection, the method otherwise; UNDEF = pending
 * exception */
zv::Val pt_property_hook_throw_points_resolver_get_throw_points_from_property_hook(zval *resolver, zval *scope, zval *propertyFetch, zval *propertyReflection, zend_string *hookName);

/* $propertyFetchHandler->composeResult($nodeScopeResolver, $expr, $varResult,
 * $nameResult, $scopeBeforeVar, $beforeScope) /
 * $staticPropertyFetchHandler->composeResult($expr, $classResult,
 * $nameResult, $beforeScope) — the native body for the shadowing class, the
 * method otherwise ($classResult / $nameResult NULL or IS_NULL for null);
 * UNDEF = pending exception */
zv::Val pt_property_fetch_handler_compose_result(zval *handler, zval *nodeScopeResolver, zval *expr, zval *varResult, zval *nameResult, zval *scopeBeforeVar, zval *beforeScope);
zv::Val pt_static_property_fetch_handler_compose_result(zval *handler, zval *expr, zval *classResult, zval *nameResult, zval *beforeScope);

/* PropertyHookThrowPointsResolver.cpp — an ExtendedPropertyReflection's
 * ->getDeclaringClass() / ->hasNativeType() / ->getNativeType() /
 * ->getReadableType() / ->getWritableType(): the declared slots of the final
 * ResolvedPropertyReflection / ChangedTypePropertyReflection /
 * PhpPropertyReflection read in place where the getter only returns (or
 * forwards to) one, a filled memo included; the method through a cached site
 * otherwise. UNDEF / false = pending exception */
zv::Val pt_property_reflection_get_declaring_class(zval *reflection);
[[nodiscard]] bool pt_property_reflection_has_native_type(zval *reflection, bool &out);
zv::Val pt_property_reflection_get_native_type(zval *reflection);
zv::Val pt_property_reflection_get_readable_type(zval *reflection);
zv::Val pt_property_reflection_get_writable_type(zval *reflection);

/* MutatingScope.cpp — $scope->getInstancePropertyReflection($type, $name) /
 * ->isInWriteExpressionAssign($expr): the native body for exactly a
 * MutatingScope, the method otherwise; UNDEF / false = pending exception */
zv::Val pt_mutating_scope_get_instance_property_reflection(zend_object *scope, zval *typeWithProperty, zend_string *propertyName);
[[nodiscard]] bool pt_mutating_scope_is_in_write_expression_assign(zend_object *scope, zend_object *expr, bool &out);

/* ClassReflection.cpp — $classReflection->hasNativeProperty($name) /
 * ->getNativeProperty($name): the native body for the shadowing class, the
 * method otherwise; false / UNDEF = pending exception */
[[nodiscard]] bool pt_class_reflection_has_native_property(zend_object *classReflection, zend_string *propertyName, bool &out);
zv::Val pt_class_reflection_get_native_property(zend_object *classReflection, zend_string *propertyName);

/* NonNullabilityHelper.cpp — $helper->getActiveEnsuredOriginalType($expr,
 * $native) (a type or null) / ->ensureShallowNonNullability($scope,
 * $originalScope, $exprToSpecify) / ->revertNonNullability($scope,
 * $specifiedExpressions): the native body for the shadowing class, the method
 * otherwise; UNDEF = pending exception */
zv::Val pt_non_nullability_helper_get_active_ensured_original_type(zval *helper, zval *expr, bool native);
zv::Val pt_non_nullability_helper_ensure_shallow_non_nullability(zval *helper, zval *scope, zval *originalScope, zval *exprToSpecify);
zv::Val pt_non_nullability_helper_revert_non_nullability(zval *helper, zval *scope, zval *specifiedExpressions);

/* NodeScopeResolver.cpp — $nodeScopeResolver->processExprNodeConsumingStored(...):
 * the native body for exactly the native class, the method otherwise; UNDEF =
 * pending exception */
zv::Val pt_node_scope_resolver_process_expr_node_consuming_stored(zval *nodeScopeResolver, zval *stmt, zval *expr, zval *consumedExpr, zval *scope, zval *storage, zval *nodeCallback, zval *context);

/* }}} */

/* {{{ ArrayDimFetchHandler.cpp, VariableWriteOffset.cpp */

extern zend_class_entry *pt_ce_variable_write_offset;
extern zend_class_entry *pt_ce_array_dim_fetch_handler;

/* VariableWriteOffset::fromType($dimType): the int|string offset or PHP
 * null; UNDEF = pending exception */
zv::Val pt_variable_write_offset_from_type(zval *dimType);

/* $arrayDimFetchHandler->composeResult($nodeScopeResolver, $stmt, $expr,
 * $dimResult, $varResult, $storage, $context, $beforeScope) — the native body
 * for the shadowing class, the method otherwise ($dimResult NULL or IS_NULL
 * for null); UNDEF = pending exception */
zv::Val pt_array_dim_fetch_handler_compose_result(zval *handler, zval *nodeScopeResolver, zval *stmt, zval *expr, zval *dimResult, zval *varResult, zval *storage, zval *context, zval *beforeScope, zval *scope, zval *shortCircuitScope);

/* }}} */

/* {{{ ConstFetchHandler.cpp, ClassConstFetchHandler.cpp */

extern zend_class_entry *pt_ce_const_fetch_handler;
extern zend_class_entry *pt_ce_class_const_fetch_handler;

/* }}} */

/* {{{ AttributesHandler.cpp, ParametersProcessor.cpp — the shadowing
 * PHPStan\Analyser\AttributesHandler / ParametersProcessor */

extern zend_class_entry *pt_ce_attributes_handler;
extern zend_class_entry *pt_ce_parameters_processor;
/* $attributesHandler->processAttributeGroups($nodeScopeResolver, $stmt,
 * $attrGroups, $scope, $storage, $nodeCallback) /
 * $parametersProcessor->processParams($nodeScopeResolver, $stmt, $params,
 * $scope, $storage, $nodeCallback) — the native body for the shadowing class
 * and an array, the method otherwise (everything borrowed): what the
 * attributes / the parameters depend on (a Dependencies or null), UNDEF =
 * pending exception */
zv::Val pt_attributes_handler_process_attribute_groups(zval *handler, zval *nodeScopeResolver, zval *stmt, zval *attrGroups, zval *scope, zval *storage, zval *nodeCallback);
zv::Val pt_parameters_processor_process_params(zval *processor, zval *nodeScopeResolver, zval *stmt, zval *params, zval *scope, zval *storage, zval *nodeCallback);

/* }}} */

/* {{{ ContextualClosureParameterResolver.cpp, ClosureParameterResolver.cpp,
 * ClosureTypeResolver.cpp — the shadowing closure resolvers of
 * PHPStan\Analyser\ExprHandler\Helper */

extern zend_class_entry *pt_ce_contextual_closure_parameter_resolver;
extern zend_class_entry *pt_ce_closure_parameter_resolver;
extern zend_class_entry *pt_ce_closure_type_resolver;
/* $contextualClosureParameterResolver->hasIntrinsicArgs($expr) /
 * ->resolve($scope, $expr, $storage, $passedToType, $nativePassedToType) and
 * $closureParameterResolver->resolve($scope, $expr, $storage, $callArgs,
 * $passedToType, $nativePassedToType): the two lists of the
 * ClosureParameterTypes the methods return (each an array or null) — the
 * native bodies for the shadowing classes, the methods otherwise (the
 * nullable ones NULL or IS_NULL for null, everything borrowed); false =
 * pending exception */
[[nodiscard]] bool pt_contextual_closure_parameter_resolver_has_intrinsic_args(zval *resolver, zval *expr, bool &out);
/* $contextualClosureParameterResolver->hasOwnContext($expr) /
 * ->resolveExpectedReturnTypes($scope, $expr, $passedToType,
 * $nativePassedToType) (the two types, each null or a Type); false = pending
 * exception */
[[nodiscard]] bool pt_contextual_closure_parameter_resolver_has_own_context(zval *resolver, zval *expr, bool &out);
/* ClosureSignatureInference.cpp — $closureSignatureInference->collectSites(
 * $scope, $closureType) / getSignatureParameters($scope, $expr,
 * $declaredParameters) / getSignatureReturnType($scope, $expr, $returnType) /
 * getBodyParameters($scope, $expr) / getExpectedReturnType($scope, $expr) /
 * isClosedBody($functionLike, $stmts): the native bodies for the native
 * service, the methods otherwise; UNDEF / false = pending exception */
extern zend_class_entry *pt_ce_closure_signature_inference;
zv::Val pt_closure_signature_inference_collect_sites(zval *inference, zval *scope, zval *closureType);
zv::Val pt_closure_signature_inference_get_signature_parameters(zval *inference, zval *scope, zval *expr, zval *declaredParameters);
zv::Val pt_closure_signature_inference_get_signature_return_type(zval *inference, zval *scope, zval *expr, zval *returnType);
zv::Val pt_closure_signature_inference_get_body_parameters(zval *inference, zval *scope, zval *expr);
zv::Val pt_closure_signature_inference_get_expected_return_type(zval *inference, zval *scope, zval *expr);
[[nodiscard]] bool pt_closure_signature_inference_is_closed_body(zval *inference, zval *functionLike, zval *stmts, bool &out);
/* ClosureSignatureInference::infersInvocationReturnType() (false = pending
 * exception) / findAssignedClosures() (UNDEF = pending exception) */
[[nodiscard]] bool pt_closure_signature_inference_infers_invocation_return_type(zval *inference, zval *scope, zval *closureType, bool &out);
zv::Val pt_closure_signature_inference_find_assigned_closures(zval *inference, zval *scope, zend_string *name);
/* ClosureSignatureInference's by-ref follow-up: isByRefMarker() (false =
 * pending exception), getByRefUseMarkers() / getByRefSiteMode() /
 * getByRefSeed() on the service, and the static findCreationScope() /
 * collectCaptureEscapes() / collectInvocation() / collectByRefEntryTypes() /
 * getArrowFunctionOuterVariables(); UNDEF = pending exception */
[[nodiscard]] bool pt_closure_signature_inference_is_by_ref_marker(zval *marker, bool &out);
zv::Val pt_closure_signature_inference_get_by_ref_use_markers(zval *inference, zval *scope, zval *expr);
zv::Val pt_closure_signature_inference_get_by_ref_site_mode(zval *inference, zval *scope, zval *expr);
zv::Val pt_closure_signature_inference_get_by_ref_seed(zval *inference, zval *scope, zval *expr, zend_string *name);
zv::Val pt_closure_signature_inference_find_creation_scope(zval *scope, zval *storage, zval *expr);
zv::Val pt_closure_signature_inference_collect_capture_escapes(zval *type);
zv::Val pt_closure_signature_inference_collect_invocation(zval *scope, zval *call, zval *closureType, bool observing);
zv::Val pt_closure_signature_inference_collect_by_ref_entry_types(zval *scope);
zv::Val pt_closure_signature_inference_get_arrow_function_outer_variables(zval *expr);
/* getThisMarker($scope, $expr) / getBodyThis($scope, $expr) /
 * collectClosureThis($closureType, $thisType, $scopeType) (NULL for null) /
 * withoutThisMarkers($type); UNDEF = pending exception */
zv::Val pt_closure_signature_inference_get_this_marker(zval *inference, zval *scope, zval *expr);
zv::Val pt_closure_signature_inference_get_body_this(zval *inference, zval *scope, zval *expr);
zv::Val pt_closure_signature_inference_collect_closure_this(zval *closureType, zval *thisType, zval *scopeType);
zv::Val pt_closure_signature_inference_without_this_markers(zval *type);
/* isThisMarker($marker) / isThisScopeMarker($marker); false = pending exception */
[[nodiscard]] bool pt_closure_signature_inference_is_this_marker(zval *marker, bool &out);
[[nodiscard]] bool pt_closure_signature_inference_is_this_scope_marker(zval *marker, bool &out);
/* ClosureSignatureInference's static collectEscapes($type) /
 * collectInvokedCallee($calleeType) / collectAbsorbed($input, $result) /
 * collectAbsorbedInUnion($types) (UNDEF = pending exception) and
 * hasMarkers($type) (false = pending exception) */
zv::Val pt_closure_signature_inference_collect_escapes(zval *type);
zv::Val pt_closure_signature_inference_collect_invoked_callee(zval *calleeType);
zv::Val pt_closure_signature_inference_collect_absorbed(zval *input, zval *result);
zv::Val pt_closure_signature_inference_collect_absorbed_into(zval *inputs, zval *result);
zv::Val pt_closure_signature_inference_collect_absorbed_in_union(zval *types);
[[nodiscard]] bool pt_closure_signature_inference_has_markers(zval *type, bool &out);
/* the handlers' `$scope->addTemplateArgumentConstraints(
 * ClosureSignatureInference::collectAbsorbedInUnion($types))` for the list
 * $types (the caller checks the frame observes); UNDEF = pending exception */
zv::Val pt_closure_signature_inference_add_absorbed_in_union(zval *scope, zval *types);
/* the same for two types */
zv::Val pt_closure_signature_inference_add_absorbed_in_union_of_two(zval *scope, zval *first, zval *second);
/* $closureSignatureInference->analysesClosureInvocations($scope); false = pending exception */
[[nodiscard]] bool pt_closure_signature_inference_analyses_closure_invocations(zval *inference, zval *scope, bool &out);
/* $closureSignatureInference->isObserving($scope); false = pending exception */
[[nodiscard]] bool pt_closure_signature_inference_is_observing(zval *inference, zval *scope, bool &out);
[[nodiscard]] bool pt_contextual_closure_parameter_resolver_resolve_expected_return_types(zval *resolver, zval *scope, zval *expr, zval *passedToType, zval *nativePassedToType, zv::Val &expected, zv::Val &nativeExpected);
[[nodiscard]] bool pt_contextual_closure_parameter_resolver_resolve(zval *resolver, zval *scope, zval *expr, zval *storage, zval *passedToType, zval *nativePassedToType, zv::Val &parameters, zv::Val &nativeParameters);
[[nodiscard]] bool pt_closure_parameter_resolver_resolve(zval *resolver, zval *scope, zval *expr, zval *storage, zval *callArgs, zval *passedToType, zval *nativePassedToType, zv::Val &parameters, zv::Val &nativeParameters);
/* $closureParameterResolver->resolveCallableTypeForScope($expr, $scope);
 * UNDEF = pending exception */
zv::Val pt_closure_parameter_resolver_resolve_callable_type_for_scope(zval *resolver, zval *expr, zval *scope);
/* ClosureOrigin::forFunction($functionName) / ClosureOrigin::forMethod($calledOnType,
 * $methodName, $isStaticCall); UNDEF = pending exception */
zv::Val pt_closure_origin_for_function(zval *functionName);
zv::Val pt_closure_origin_for_method(zval *calledOnType, zval *methodName, bool isStaticCall);
/* $closureType->getByRefUseTypes(); UNDEF = pending exception */
zv::Val pt_closure_type_get_by_ref_use_types(zval *closureType);
/* $closureType->getThisMarker(); UNDEF = pending exception */
zv::Val pt_closure_type_get_this_marker(zval *closureType);
/* the ClosureType with every argument of $closureType except $byRefUseTypes
 * (a ClosureType instance); UNDEF = pending exception */
zv::Val pt_closure_type_with_by_ref_use_types(zval *closureType, zval *byRefUseTypes);
/* the ClosureType with every argument of $closureType except $thisMarker,
 * which is null; UNDEF = pending exception */
zv::Val pt_closure_type_without_this_marker(zval *closureType);
/* $closureType->hasUnresolvedTemplateArgumentType(); false = pending
 * exception */
[[nodiscard]] bool pt_closure_type_has_unresolved_template_argument(zval *closureType, bool &out);
/* $closureTypeResolver->getShallowClosureType($scope, $expr, $storage, $passedToType) /
 * ->findCachedClosureType(...) (null or the type) / ->getWalkPassedToTypes(...)
 * ([phpdoc, native]); NULL / null for null, NULL for [] */
zv::Val pt_closure_type_resolver_get_shallow_closure_type(zval *resolver, zval *scope, zval *expr, zval *storage, zval *passedToType = NULL);
zv::Val pt_closure_type_resolver_find_cached_closure_type(zval *resolver, zval *scope, zval *expr, zval *storage, zval *passedToType, zval *nativePassedToType, zval *byRefUseTypes, zend_string *templateSuffix);
zv::Val pt_closure_type_resolver_get_walk_passed_to_types(zval *resolver, zval *scope, zval *passedToType, zend_string *templateSuffix);
/* ->buildClosureTypeForClosure(...) / ->buildClosureTypeForArrowFunction(...)
 * / ->getDeclaredClosureType($scope, $expr) — the native bodies for the
 * shadowing class, the methods otherwise (the nullable ones NULL or IS_NULL
 * for null, everything borrowed); UNDEF = pending exception */
zv::Val pt_closure_type_resolver_build_closure_type_for_closure(zval *resolver, zval *scope, zval *expr, zval *returnStatements, zval *yieldStatements, zval *executionEnds, zval *throwPoints, zval *impurePoints, zval *invalidateExpressions, bool native = false, zval *storage = NULL, zval *passedToType = NULL, zval *nativePassedToType = NULL, zval *byRefUseTypes = NULL);
zv::Val pt_closure_type_resolver_build_closure_type_for_arrow_function(zval *resolver, zval *scope, zval *expr, zval *arrowScope, zval *throwPoints, zval *impurePoints, zval *invalidateExpressions, bool native = false, zval *storage = NULL, zval *passedToType = NULL, zval *nativePassedToType = NULL, zval *byRefUseTypes = NULL);
zv::Val pt_closure_type_resolver_get_declared_closure_type(zval *resolver, zval *scope, zval *expr);
/* MutatingScope.cpp — the scope calls of the closure ports:
 * ->getFunctionType($type, $isNullable, $isVariadic) /
 * ->isParameterValueNullable($param) / ->getClosureScopeCacheKey($roots) /
 * ->enterAnonymousFunctionWithoutReflection(...) /
 * ->enterArrowFunctionWithoutReflection(...) / ->getKeepVoidType($node) /
 * MutatingScope::intersectButNotNever($nativeType, $inferredType) and the
 * public $inFunctionCallsStack (the borrowed slot; NULL = the
 * uninitialized-read Error) — the native body for exactly a MutatingScope,
 * the method otherwise; UNDEF / false = pending exception */
zv::Val pt_mutating_scope_get_function_type(zend_object *scope, zval *type, bool isNullable, bool isVariadic);
[[nodiscard]] bool pt_mutating_scope_is_parameter_value_nullable(zend_object *scope, zval *parameter, bool &out);
zv::Val pt_mutating_scope_get_closure_scope_cache_key(zend_object *scope, zval *relevantRoots);
zv::Val pt_mutating_scope_enter_anonymous_function_without_reflection(zend_object *scope, zval *closure, zval *callableParameters, zval *nativeCallableParameters);
zv::Val pt_mutating_scope_enter_arrow_function_without_reflection(zend_object *scope, zval *arrowFunction, zval *callableParameters, zval *nativeCallableParameters);
zv::Val pt_mutating_scope_get_keep_void_type(zend_object *scope, zval *node);
zv::Val pt_mutating_scope_intersect_but_not_never(zval *nativeType, zval *inferredType);
zval *pt_mutating_scope_in_function_calls_stack(zend_object *scope);
/* NativeParameterReflection.cpp — $parameter->toOptional() /
 * $parameter->union($other); UNDEF = pending exception */
zv::Val pt_native_parameter_reflection_to_optional(zval *parameter);
zv::Val pt_native_parameter_reflection_union(zval *parameter, zval *other);

/* }}} */

/* {{{ ProcessClosureResult.cpp, ProcessArrowFunctionResult.cpp,
 * ClosureProcessor.cpp, ClosureHandler.cpp, ArrowFunctionHandler.cpp — the
 * shadowing closure walk */

extern zend_class_entry *pt_ce_process_closure_result;
extern zend_class_entry *pt_ce_process_arrow_function_result;
extern zend_class_entry *pt_ce_closure_processor;
extern zend_class_entry *pt_ce_closure_handler;
extern zend_class_entry *pt_ce_arrow_function_handler;
/* new ProcessClosureResult(...) / new ProcessArrowFunctionResult(...) (every
 * argument borrowed and of the constructor's type; $byRefClosureResultScope
 * NULL or IS_NULL for null, $byRefUses NULL for []); the slot readers are in
 * AnalyserValues.h. $result->applyByRefUseScope($scope): the native body for
 * the shadowing class, the method otherwise. UNDEF = pending exception */
zv::Val pt_process_closure_result_new(zval *scope, zval *throwPoints, zval *impurePoints, zval *invalidateExpressions, zval *gatheredReturnStatements, zval *gatheredYieldStatements, zval *executionEnds, zval *closureTypeImpurePoints, zval *byRefClosureResultScope = NULL, zval *byRefUses = NULL, zval *dependencies = NULL, zval *byRefClosureExitScope = NULL);
/* $result->getByRefUseExitTypes(); UNDEF = pending exception */
zv::Val pt_process_closure_result_get_by_ref_use_exit_types(zval *result);
zv::Val pt_process_closure_result_apply_by_ref_use_scope(zval *result, zval *scope);
zv::Val pt_process_arrow_function_result_new(zval *expressionResult, zval *arrowFunctionScope, zval *closureTypeThrowPoints, zval *closureTypeImpurePoints, zval *invalidateExpressions);
/* $closureProcessor->processClosureNode(...) / ->processArrowFunctionNode(...) /
 * ->processImmediatelyCalledCallable($scope, $invalidatedExpressions, $uses) —
 * the native bodies for the shadowing class, the methods otherwise (the
 * nullable ones NULL or IS_NULL for null, everything borrowed); UNDEF =
 * pending exception */
/* $closureProcessor->getClosureType($scope, $expr, $storage, $passedToType,
 * $byRefUseTypes) (NULL / null for null, NULL for []) /
 * ClosureProcessor::markCallbackArgument($expr, $invokedDuringCall) */
zv::Val pt_closure_processor_get_closure_type(zval *processor, zval *scope, zval *expr, zval *storage, zval *passedToType = NULL, zval *byRefUseTypes = NULL);
void pt_closure_processor_mark_callback_argument(zval *expr, bool invokedDuringCall);
zv::Val pt_closure_processor_process_closure_node(zval *processor, zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *context, zval *passedToType, zval *nativePassedToType = NULL);
zv::Val pt_closure_processor_process_arrow_function_node(zval *processor, zval *nodeScopeResolver, zval *stmt, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *passedToType, zval *nativePassedToType = NULL, zval *context = NULL);
zv::Val pt_closure_processor_process_immediately_called_callable(zval *processor, zval *scope, zval *invalidatedExpressions, zval *uses);
/* ClosureProcessor::processByRefInvocation() ([the scope, the throw
 * points]) / processDeferredByRefClosureBody() (what the body depends on: a
 * Dependencies or null); UNDEF = pending exception */
zv::Val pt_closure_processor_process_by_ref_invocation(zval *processor, zval *nodeScopeResolver, zval *expr, zval *call, zval *scope, zval *storage, zval *argumentTypes, zval *creationScope, bool untilFixpoint);
zv::Val pt_closure_processor_process_deferred_by_ref_closure_body(zval *processor, zval *nodeScopeResolver, zval *expr, zval *scope, zval *storage, zval *nodeCallback, zval *byRefEntryTypes);
/* ClosureHandler::getVariableFlow($closure) / ArrowFunctionHandler::getVariableFlow($arrowFunction,
 * $bodyResult) (the flow or null); UNDEF = pending exception */
zv::Val pt_closure_handler_get_variable_flow(zval *expr);
/* new ClosureByRefUseExpr($variableName); UNDEF = pending exception */
zv::Val pt_closure_by_ref_use_expr_new(zend_string *variableName);
zv::Val pt_arrow_function_handler_get_variable_flow(zval *expr, zval *bodyResult);
/* MutatingScope.cpp — ->enterAnonymousFunction(...) / ->enterArrowFunction(...)
 * / ->processClosureScope($closureScope, $prevScope, $byRefUses) /
 * ->withAnonymousFunctionReflection($closureType): the native body for
 * exactly a MutatingScope, the method otherwise (the nullable ones NULL or
 * IS_NULL for null); UNDEF = pending exception. The anonymous function
 * reflection slot of exactly a MutatingScope (borrowed; NULL for any other
 * scope or an uninitialized slot — ask the method then). */
zv::Val pt_mutating_scope_enter_anonymous_function(zend_object *scope, zval *closure, zval *callableParameters, zval *nativeCallableParameters);
zv::Val pt_mutating_scope_enter_arrow_function(zend_object *scope, zval *arrowFunction, zval *callableParameters, zval *nativeCallableParameters);
zv::Val pt_mutating_scope_process_closure_scope(zend_object *scope, zval *closureScope, zval *prevScope, zval *byRefUses);
zv::Val pt_mutating_scope_with_anonymous_function_reflection(zend_object *scope, zval *anonymousFunctionReflection);
zval *pt_mutating_scope_anonymous_function_reflection_slot(zend_object *scope);
/* ExpressionResultStorage.cpp — $storage->mergeResults($other); false =
 * pending exception */
[[nodiscard]] bool pt_expression_result_storage_merge_results(zval *storage, zval *other);
/* NodeScopeResolver.cpp — ->isReplayableConvergenceBody($loopNode,
 * $bodyStmts) / ->replayRecording($recording, $nodeCallback, $storage,
 * $scope); false = pending exception */
[[nodiscard]] bool pt_node_scope_resolver_is_replayable_convergence_body(zval *nodeScopeResolver, zval *loopNode, zval *bodyStmts, bool &out);
[[nodiscard]] bool pt_node_scope_resolver_replay_recording(zval *nodeScopeResolver, zval *recording, zval *nodeCallback, zval *storage, zval *scope);
/* VariableFlow.cpp — VariableFlow::arrow($arrow, $body, $outputs) ($body /
 * $outputs IS_NULL for null); UNDEF = pending exception */
zv::Val pt_variable_flow_arrow(zval *arrow, zval *body, zval *outputs);

/* }}} */

/* {{{ the operator handlers: BooleanAndHandler.cpp, BooleanOrHandler.cpp,
 * BooleanNotHandler.cpp, TernaryHandler.cpp (OperatorHandlers.h) */

extern zend_class_entry *pt_ce_boolean_and_handler;
extern zend_class_entry *pt_ce_boolean_or_handler;
extern zend_class_entry *pt_ce_boolean_not_handler;
extern zend_class_entry *pt_ce_ternary_handler;
/* $ternaryHandler->getCapturedResults($expr): [$condResult, $ifResult,
 * $elseResult] or null — the native body for the native class, the method
 * otherwise (borrowed); UNDEF = pending exception */
zv::Val pt_ternary_handler_get_captured_results(zval *handler, zval *expr);

/* ExpressionResult.cpp — $result->getSpecifiedTypes($context,
 * $nativeTypesPromoted) / ->answersOnScope($scope, $useNativeTypes) (next to
 * ->getTruthyScope() / ->getFalseyScope() declared with the statement
 * handlers): the native body for a native result, the method otherwise
 * (everything borrowed); UNDEF / false = pending exception */
zv::Val pt_expression_result_get_specified_types(zval *result, zval *context, bool nativeTypesPromoted);
[[nodiscard]] bool pt_expression_result_answers_on_scope(zval *result, zval *scope, bool useNativeTypes, bool &out);

/* }}} */

/* {{{ BinaryOpHandler.cpp (OperatorHandlers.h) */

extern zend_class_entry *pt_ce_binary_op_handler;
/* BinaryOpHandler::isRelationalComparison($expr): -1 = pending exception;
 * ::getRelatableReads($expr): a list or null, UNDEF = pending exception */
int pt_binary_op_handler_is_relational_comparison(zval *expr);
zv::Val pt_binary_op_handler_get_relatable_reads(zval *expr);

/* }}} */

/* {{{ CoalesceHandler.cpp, CoalesceCompositionHelper.cpp
 * (OperatorHandlers.h) */

extern zend_class_entry *pt_ce_coalesce_composition_helper;
extern zend_class_entry *pt_ce_coalesce_handler;
/* $helper->getFalseySpecifiedTypes($s, $evaluationScope, $leftExpr,
 * $leftResult, $rootExpr, $context) / ->getRightSideScopeSpecifiedTypes($s,
 * $leftExpr, $leftResult, $chainResults, $rootExpr) / ->composeType(
 * $nodeScopeResolver, $leftExpr, $leftResult, $rightResult,
 * $evaluationScope, $chainResults, $rootExpr, $nativeTypesPromoted) — the
 * native bodies for the native class, the methods otherwise (everything
 * borrowed, $chainResults an array); UNDEF = pending exception */
zv::Val pt_coalesce_composition_helper_get_falsey_specified_types(zval *helper, zval *s, zval *evaluationScope, zval *leftExpr, zval *leftResult, zval *rootExpr, zval *context);
zv::Val pt_coalesce_composition_helper_get_right_side_scope_specified_types(zval *helper, zval *s, zval *leftExpr, zval *leftResult, zval *chainResults, zval *rootExpr);
zv::Val pt_coalesce_composition_helper_compose_type(zval *helper, zval *nodeScopeResolver, zval *leftExpr, zval *leftResult, zval *rightResult, zval *evaluationScope, zval *chainResults, zval *rootExpr, bool nativeTypesPromoted);

/* }}} */

/* {{{ the loop and control-flow statement handlers (BreakContinueHandler.cpp,
 * LabelHandler.cpp, GotoHandler.cpp, WhileHandler.cpp, DoWhileHandler.cpp,
 * ForHandler.cpp, SwitchHandler.cpp, TryCatchHandler.cpp, ForeachHandler.cpp)
 * and the direct entries they added to their collaborators */

extern zend_class_entry *pt_ce_break_continue_handler;
extern zend_class_entry *pt_ce_label_handler;
extern zend_class_entry *pt_ce_goto_handler;
extern zend_class_entry *pt_ce_while_handler;
extern zend_class_entry *pt_ce_do_while_handler;
extern zend_class_entry *pt_ce_for_handler;
extern zend_class_entry *pt_ce_switch_handler;
extern zend_class_entry *pt_ce_try_catch_handler;
extern zend_class_entry *pt_ce_foreach_handler;

/* VariableFlow.cpp — VariableFlow::all(VariableFlow::OPAQUE) /
 * ::loop($condition, $body, $update, $atLeastOnce, $canExit, $canRepeat) /
 * ::loopStatement($stmt, $flow, $bindings, $ownWrites) /
 * ::switch($condition, $cases, $exhaustive) / ::tryCatch($body, $catches,
 * $finally) (flows NULL or IS_NULL for null, arrays borrowed);
 * VariableFlowBuilder.cpp — VariableFlowBuilder::child($node, $storage)
 * ($node NULL or IS_NULL for null) / ::writes($flow) /
 * ::writtenVariableNames($flow) ($flow NULL or IS_NULL for null); UNDEF =
 * pending exception */
zv::Val pt_variable_flow_all_opaque();
zv::Val pt_variable_flow_loop(zval *condition, zval *body, zval *update, bool atLeastOnce, bool canExit, bool canRepeat = true);
zv::Val pt_variable_flow_loop_statement(zval *stmt, zval *flow, zval *bindings, zval *ownWrites);
zv::Val pt_variable_flow_switch(zval *condition, zval *cases, bool exhaustive);
zv::Val pt_variable_flow_try_catch(zval *body, zval *catches, zval *finally);
zv::Val pt_variable_flow_builder_child(zval *node, zval *storage);
zv::Val pt_variable_flow_builder_writes(zval *flow);
zv::Val pt_variable_flow_builder_written_variable_names(zval *flow);

/* MutatingScope.cpp — $scope->generalizeWith($otherScope,
 * $writableVariableNames) ($writableVariableNames NULL or IS_NULL for null) /
 * ->enterForeach($originalScope, $iteratee, $iterateeType,
 * $nativeIterateeType, $valueName, $keyName, $valueByRef) ($keyName NULL for
 * null) / ->enterForeachKey(...) / ->enterCatchType($catchType,
 * $variableName) ($variableName NULL for null) /
 * ->processFinallyScope($finallyScope, $originalFinallyScope) /
 * ->processAlwaysIterableForeachScopeWithoutPollute($finalScope): the native
 * body for exactly a MutatingScope, the method otherwise (everything
 * borrowed); UNDEF = pending exception */
zv::Val pt_mutating_scope_generalize_with_names(zend_object *scope, zend_object *otherScope, zval *writableVariableNames, zend_object *loopEntryScope = NULL);
/* ->forgetLoopWrittenVariables($writtenVariableNames) (NULL or a null zval for null) */
zv::Val pt_mutating_scope_forget_loop_written_variables(zend_object *scope, zval *writtenVariableNames);
/* ->forgetChangedLoopVariables($previousScope, $writtenVariableNames) (NULL or a null zval for null; returns a null zval for null) */
zv::Val pt_mutating_scope_forget_changed_loop_variables(zend_object *scope, zend_object *previousScope, zval *writtenVariableNames);
zv::Val pt_mutating_scope_enter_foreach(zend_object *scope, zend_object *originalScope, zval *iteratee, zval *iterateeType, zval *nativeIterateeType, zend_string *valueName, zend_string *keyName, bool valueByRef);
zv::Val pt_mutating_scope_enter_foreach_key(zend_object *scope, zend_object *originalScope, zval *iteratee, zval *iterateeType, zval *nativeIterateeType, zend_string *keyName);
zv::Val pt_mutating_scope_enter_catch_type(zend_object *scope, zval *catchType, zend_string *variableName);
zv::Val pt_mutating_scope_process_finally_scope(zend_object *scope, zend_object *finallyScope, zend_object *originalFinallyScope);
zv::Val pt_mutating_scope_process_always_iterable_foreach_scope_without_pollute(zend_object *scope, zend_object *finalScope);

/* NodeScopeResolver.cpp — $nodeScopeResolver->narrowScopeWithCondition($scope,
 * $expr, $context): the native body for exactly the native class, the method
 * otherwise (everything borrowed); UNDEF = pending exception. (The loop
 * handlers also call pt_node_scope_resolver_is_replayable_convergence_body(),
 * _replay_recording(), pt_expression_result_storage_merge_results() and
 * pt_expression_result_answers_on_scope(), declared with the closure and
 * operator handlers.) */
zv::Val pt_node_scope_resolver_narrow_scope_with_condition(zval *nodeScopeResolver, zval *scope, zval *expr, zval *context);

/* }}} */

/* {{{ PhpDocsResolver.cpp, DeprecatedAttributeResolver.cpp,
 * PropertyHooksProcessor.cpp — the declaration processors */

extern zend_class_entry *pt_ce_php_docs_resolver;
extern zend_class_entry *pt_ce_deprecated_attribute_resolver;
extern zend_class_entry *pt_ce_property_hooks_processor;

/* $phpDocsResolver->getPhpDocs($scope, $node) without the array: the 22
 * values of the twin's list, owned. For the shadowing class every item is
 * set; any other resolver's method runs and its array is unpacked like the
 * caller's list() — an item it lacks stays UNDEF, unless its bit (1 << index)
 * is in `destructured`, where the list() warning is raised and null stored.
 * false = pending exception */
enum : uint32_t
{
	PT_PHP_DOCS_COUNT = 22,
	PT_PHP_DOCS_TEMPLATE_TYPE_MAP = 0,
	PT_PHP_DOCS_PARAMETER_TYPES,
	PT_PHP_DOCS_IMMEDIATELY_INVOKED_CALLABLE_PARAMETERS,
	PT_PHP_DOCS_CLOSURE_THIS_TYPE_PARAMETERS,
	PT_PHP_DOCS_RETURN_TYPE,
	PT_PHP_DOCS_THROW_TYPE,
	PT_PHP_DOCS_DEPRECATED_DESCRIPTION,
	PT_PHP_DOCS_IS_DEPRECATED,
	PT_PHP_DOCS_IS_INTERNAL,
	PT_PHP_DOCS_IS_FINAL,
	PT_PHP_DOCS_IS_PURE,
	PT_PHP_DOCS_ACCEPTS_NAMED_ARGUMENTS,
	PT_PHP_DOCS_IS_READ_ONLY,
	PT_PHP_DOCS_DOC_COMMENT,
	PT_PHP_DOCS_ASSERTS,
	PT_PHP_DOCS_SELF_OUT_TYPE,
	PT_PHP_DOCS_PARAMETER_OUT_TYPES,
	PT_PHP_DOCS_VAR_TAGS,
	PT_PHP_DOCS_IS_ALLOWED_PRIVATE_MUTATION,
	PT_PHP_DOCS_RESOLVED_PHP_DOC,
	PT_PHP_DOCS_PURE_UNLESS_CALLABLE_IS_IMPURE_PARAMETERS,
	PT_PHP_DOCS_PURE_UNLESS_PARAMETER_PASSED_PARAMETERS,
};
struct pt_php_docs
{
	zval items[PT_PHP_DOCS_COUNT];

	pt_php_docs()
	{
		for (zval &item : items) ZVAL_UNDEF(&item);
	}
	pt_php_docs(const pt_php_docs &) = delete;
	pt_php_docs &operator=(const pt_php_docs &) = delete;
	~pt_php_docs()
	{
		for (zval &item : items) zval_ptr_dtor(&item);
	}
};
[[nodiscard]] bool pt_php_docs_resolver_get_php_docs(zval *resolver, zval *scope, zval *node, uint32_t destructured, pt_php_docs &out);

/* $node->getDocComment()?->getText() of a php-parser node: the text or null
 * (PhpDocsResolver.cpp); UNDEF = pending exception */
zv::Val pt_node_doc_comment_text(zval *node);

/* $deprecatedAttributeResolver->getDeprecatedAttribute($scope, $stmt) without
 * the array: $isDeprecated and $deprecatedDescription (owned); any other
 * resolver's method runs and its array is unpacked like the callers' list()
 * (the warning for a missing key, null for a non-array); false = pending
 * exception */
[[nodiscard]] bool pt_deprecated_attribute_resolver_get_deprecated_attribute(zval *resolver, zval *scope, zval *stmt, zv::Val &isDeprecated, zv::Val &deprecatedDescription);

/* $propertyHooksProcessor->processPropertyHooks($nodeScopeResolver, $stmt,
 * $nativeTypeNode, $phpDocType, $propertyName, $hooks, $scope, $storage,
 * $nodeCallback) (what the hooks depend on: a Dependencies or null): the
 * native body for the shadowing class, the method otherwise (everything
 * borrowed, the nullable ones IS_NULL for null); UNDEF = pending exception */
zv::Val pt_property_hooks_processor_process_property_hooks(zval *processor, zval *nodeScopeResolver, zval *stmt, zval *nativeTypeNode, zval *phpDocType, zval *propertyName, zval *hooks, zval *scope, zval *storage, zval *nodeCallback);

/* ClassReflection.cpp — $classReflection->isImmutable() /
 * ->acceptsNamedArguments() / ->isAnonymous() (false = pending exception) /
 * ->getResolvedPhpDoc() (UNDEF = pending exception): the native body for
 * the shadowing class, the method otherwise */
[[nodiscard]] bool pt_class_reflection_is_immutable(zend_object *classReflection, bool &out);
[[nodiscard]] bool pt_class_reflection_accepts_named_arguments(zend_object *classReflection, bool &out);
[[nodiscard]] bool pt_class_reflection_is_anonymous(zend_object *classReflection, bool &out);
zv::Val pt_class_reflection_get_resolved_php_doc(zend_object *classReflection);

/* MutatingScope.cpp — ->getParentScope() / ->enterTrait($traitReflection) /
 * ->enterNamespace($namespaceName) / ->enterDeclareStrictTypes() /
 * ->enterPropertyHook(...) (every argument a zval, IS_NULL for null): the
 * native body for exactly a MutatingScope and arguments of the parameter
 * types, the method otherwise; UNDEF = pending exception */
zv::Val pt_mutating_scope_get_parent_scope(zend_object *scope);
zv::Val pt_mutating_scope_enter_trait(zend_object *scope, zval *traitReflection);
zv::Val pt_mutating_scope_enter_namespace(zend_object *scope, zval *namespaceName);
zv::Val pt_mutating_scope_enter_declare_strict_types(zend_object *scope);
zv::Val pt_mutating_scope_enter_property_hook(zend_object *scope, zval *hook, zval *propertyName, zval *nativePropertyTypeNode, zval *phpDocPropertyType, zval *phpDocParameterTypes, zval *throwType, zval *deprecatedDescription, zval *isDeprecated, zval *isPure, zval *phpDocComment, zval *resolvedPhpDocBlock);

/* NodeTraverser.cpp — the shadowing PhpParser\NodeTraverser (instantiated
 * by PropertyHooksProcessor.cpp) */
extern zend_class_entry *pt_ce_node_traverser;

/* NodeScopeResolver.cpp — $nodeScopeResolver->isAnalysedFile($fileName);
 * false = pending exception */
[[nodiscard]] bool pt_node_scope_resolver_is_analysed_file(zval *nodeScopeResolver, zval *fileName, bool &out);

/* }}} */

/* {{{ PropertyHandler.cpp, ClassConstHandler.cpp, ConstHandler.cpp,
 * EnumCaseHandler.cpp, TraitUseHandler.cpp, TraitHandler.cpp — the
 * declaration statement handlers */

extern zend_class_entry *pt_ce_property_handler;
extern zend_class_entry *pt_ce_class_const_handler;
extern zend_class_entry *pt_ce_const_handler;
extern zend_class_entry *pt_ce_enum_case_handler;
extern zend_class_entry *pt_ce_trait_use_handler;
extern zend_class_entry *pt_ce_trait_handler;

/* }}} */

/* {{{ NamespaceHandler.cpp, UseHandler.cpp, GroupUseHandler.cpp,
 * DeclareHandler.cpp, InlineHtmlHandler.cpp, GlobalHandler.cpp,
 * StaticVariableHandler.cpp, UnsetHandler.cpp — the remaining statement
 * handlers */

extern zend_class_entry *pt_ce_namespace_handler;
extern zend_class_entry *pt_ce_use_handler;
extern zend_class_entry *pt_ce_group_use_handler;
extern zend_class_entry *pt_ce_declare_handler;
extern zend_class_entry *pt_ce_inline_html_handler;
extern zend_class_entry *pt_ce_global_handler;
extern zend_class_entry *pt_ce_static_variable_handler;
extern zend_class_entry *pt_ce_unset_handler;
/* VariableFlow.cpp — VariableFlow::discard($write) (borrowed); UNDEF =
 * pending exception */
zv::Val pt_variable_flow_discard(zval *write);

/* }}} */

/* {{{ the unary, cast and string expression handlers (CastHandler.cpp,
 * CastStringHandler.cpp, InterpolatedStringHandler.cpp,
 * UnaryMinusHandler.cpp, UnaryPlusHandler.cpp, BitwiseNotHandler.cpp —
 * SimpleExprHandlers.h) and ImplicitToStringCallHelper.cpp */

extern zend_class_entry *pt_ce_implicit_to_string_call_helper;
extern zend_class_entry *pt_ce_cast_handler;
extern zend_class_entry *pt_ce_cast_string_handler;
extern zend_class_entry *pt_ce_interpolated_string_handler;
extern zend_class_entry *pt_ce_unary_minus_handler;
extern zend_class_entry *pt_ce_unary_plus_handler;
extern zend_class_entry *pt_ce_bitwise_not_handler;

/* $implicitToStringCallHelper->processImplicitToStringCall($expr, $scope,
 * $exprResult): the native body for the native class, the method otherwise
 * (everything borrowed); UNDEF = pending exception */
zv::Val pt_implicit_to_string_call_helper_process_implicit_to_string_call(zval *helper, zval *expr, zval *scope, zval *exprResult);

/* MutatingScope.cpp — $scope->obtainResultForNode($node): the native body
 * while the scope's method is MutatingScope's own handler, the method by
 * name otherwise; UNDEF = pending exception */
zv::Val pt_mutating_scope_obtain_result_for_node(zend_object *scope, zend_object *node);

/* }}} */

/* {{{ the increment / decrement handlers (PreIncHandler.cpp,
 * PreDecHandler.cpp, PostIncHandler.cpp, PostDecHandler.cpp —
 * SimpleExprHandlers.h) and IncDecTypeHelper.cpp */

extern zend_class_entry *pt_ce_inc_dec_type_helper;
extern zend_class_entry *pt_ce_pre_inc_handler;
extern zend_class_entry *pt_ce_pre_dec_handler;
extern zend_class_entry *pt_ce_post_inc_handler;
extern zend_class_entry *pt_ce_post_dec_handler;

/* $incDecTypeHelper->getTypeCallback($varExpr, $varResult, $increment): the
 * native closure holder for the native class (callable wherever the twin's
 * \Closure is — the handlers only hand it on as a typeCallback), the method's
 * \Closure otherwise (everything borrowed); UNDEF = pending exception */
zv::Val pt_inc_dec_type_helper_get_type_callback(zval *helper, zval *varExpr, zval *varResult, bool increment);

/* }}} */

/* {{{ the clone, eval, exit, include, print, shell-exec, throw,
 * error-suppress and pipe handlers (CloneHandler.cpp, EvalHandler.cpp,
 * ExitHandler.cpp, IncludeHandler.cpp, PrintHandler.cpp,
 * ShellExecHandler.cpp, ThrowHandler.cpp, ErrorSuppressHandler.cpp,
 * PipeHandler.cpp — SimpleExprHandlers.h) */

extern zend_class_entry *pt_ce_clone_handler;
extern zend_class_entry *pt_ce_eval_handler;
extern zend_class_entry *pt_ce_exit_handler;
extern zend_class_entry *pt_ce_include_handler;
extern zend_class_entry *pt_ce_print_handler;
extern zend_class_entry *pt_ce_shell_exec_handler;
extern zend_class_entry *pt_ce_throw_handler;
extern zend_class_entry *pt_ce_error_suppress_handler;
extern zend_class_entry *pt_ce_pipe_handler;

/* CloneHandler::resolveCloneType($exprType) (borrowed); UNDEF = pending
 * exception */
zv::Val pt_clone_handler_resolve_clone_type(zval *exprType);

/* }}} */

/* {{{ the yield handlers (YieldHandler.cpp, YieldFromHandler.cpp —
 * SimpleExprHandlers.h) and CountNarrowingHelper.cpp */

extern zend_class_entry *pt_ce_yield_handler;
extern zend_class_entry *pt_ce_yield_from_handler;
extern zend_class_entry *pt_ce_count_narrowing_helper;

/* $countNarrowingHelper->isNormalCountCall($countFuncCall, $typeToCount,
 * $scope): the PT_TRI_* value of the answer, -1 = pending exception /
 * ->specifyCountSize($countFuncCall, $type, $sizeType, $context, $scope,
 * $rootExpr): a SpecifiedTypes or null, UNDEF = pending exception — the
 * native bodies for the native class, the methods otherwise (everything
 * borrowed) */
zend_long pt_count_narrowing_helper_is_normal_count_call(zval *helper, zval *countFuncCall, zval *typeToCount, zval *scope);
zv::Val pt_count_narrowing_helper_specify_count_size(zval *helper, zval *countFuncCall, zval *type, zval *sizeType, zval *context, zval *scope, zval *rootExpr);

/* {{{ the virtual expression handlers (ExprHandler\Virtual\*:
 * AlwaysRememberedExprHandler.cpp ... UnsetOffsetExprHandler.cpp) and
 * VirtualExprResultHelper.cpp */

extern zend_class_entry *pt_ce_virtual_expr_result_helper;
extern zend_class_entry *pt_ce_type_expr_handler;
extern zend_class_entry *pt_ce_native_type_expr_handler;
extern zend_class_entry *pt_ce_unset_offset_expr_handler;
extern zend_class_entry *pt_ce_always_remembered_expr_handler;
extern zend_class_entry *pt_ce_existing_array_dim_fetch_handler;
extern zend_class_entry *pt_ce_isset_expr_handler;
extern zend_class_entry *pt_ce_set_existing_offset_value_type_expr_handler;
extern zend_class_entry *pt_ce_set_offset_value_type_expr_handler;

/* VirtualExprResultHelper.cpp — $helper->createTypeExprResult($scope, $expr)
 * / ->createUnsetOffsetExprResult($scope, $expr, $varResult, $dimResult): the
 * native body for the native class, the method otherwise (everything
 * borrowed); UNDEF = pending exception */
zv::Val pt_virtual_expr_result_helper_create_type_expr_result(zval *helper, zval *scope, zval *expr);
zv::Val pt_virtual_expr_result_helper_create_unset_offset_expr_result(zval *helper, zval *scope, zval *expr, zval *varResult, zval *dimResult);

extern zend_class_entry *pt_ce_function_callable_node_handler;
extern zend_class_entry *pt_ce_method_callable_node_handler;
extern zend_class_entry *pt_ce_static_method_callable_node_handler;
extern zend_class_entry *pt_ce_instantiation_callable_node_handler;

/* }}} */

/* {{{ InstanceofHandler.cpp, ArrayHandler.cpp */

extern zend_class_entry *pt_ce_instanceof_handler;
extern zend_class_entry *pt_ce_array_handler;

/* }}} */

/* {{{ EnsuredNonNullabilityResult.cpp,
 * EnsuredNonNullabilityResultExpression.cpp, IssetabilityLinkInfo.cpp,
 * IssetabilityResolution.cpp; the readers are in AnalyserValues.h */

extern zend_class_entry *pt_ce_ensured_non_nullability_result;
extern zend_class_entry *pt_ce_ensured_non_nullability_result_expression;
extern zend_class_entry *pt_ce_issetability_link_info;
extern zend_class_entry *pt_ce_issetability_resolution;

/* new EnsuredNonNullabilityResult($scope, $specifiedExpressions) / new
 * EnsuredNonNullabilityResultExpression($expression, $originalType,
 * $originalNativeType, $certainty) — the arguments borrowed; UNDEF = pending
 * exception */
zv::Val pt_ensured_non_nullability_result_new(zval *scope, zval *specifiedExpressions);
zv::Val pt_ensured_non_nullability_result_expression_new(zval *expression, zval *originalType, zval *originalNativeType, zval *certainty);

/* IssetabilityLinkInfo::variable() / offset() / property() ($propertyReflection
 * NULL or an IS_NULL zval for null) / leaf() — the arguments borrowed; UNDEF =
 * pending exception */
zv::Val pt_issetability_link_info_variable(zend_string *variableName, zval *hasVariable, zval *valueType);
zv::Val pt_issetability_link_info_offset(zval *isOffsetAccessible, zval *hasOffsetValue, bool hasExpressionTypeOfExpr, zval *varType, zval *dimType, zval *valueType);
zv::Val pt_issetability_link_info_property(zval *propertyReflection, zval *propertyFetch, bool reflectionNative, bool hasNativeType, zval *isVirtual, zval *writableType, zval *nativeType, bool hasExpressionTypeOfFetch, bool initializedThisProperty, bool nativeReflectionExists, bool nativeIsPromoted, bool nativeIsReadOnly, bool nativeIsHooked, bool nativeHasDefaultValue);
zv::Val pt_issetability_link_info_leaf(zval *valueType, zval *leafExpr, bool leafIsNullsafePropertyFetch);

/* $link->isVariable() / ->isOffset() / ->isProperty() of an object: the kind
 * slot of the native link, the method of anything else; false = pending
 * exception */
enum pt_issetability_link_kind
{
	PT_ISSETABILITY_LINK_VARIABLE,
	PT_ISSETABILITY_LINK_OFFSET,
	PT_ISSETABILITY_LINK_PROPERTY,
};
[[nodiscard]] bool pt_issetability_link_info_is_kind(zval *link, pt_issetability_link_kind kind, bool &out);

/* new IssetabilityResolution($link, $inner) ($inner NULL or an IS_NULL zval
 * for null) / $resolution->isSet($typeCallback) / ->notEmpty() — the native
 * body for the native class, the method of anything else; the ?bool answer
 * as a PHP bool or null, UNDEF = pending exception */
zv::Val pt_issetability_resolution_new(zval *link, zval *inner);
zv::Val pt_issetability_resolution_is_set(zval *resolution, zval *typeCallback);
zv::Val pt_issetability_resolution_not_empty(zval *resolution);

/* }}} */

/* {{{ IssetHandler.cpp, EmptyHandler.cpp, NullsafeMethodCallHandler.cpp */

extern zend_class_entry *pt_ce_isset_handler;
extern zend_class_entry *pt_ce_empty_handler;
extern zend_class_entry *pt_ce_nullsafe_method_call_handler;

/* }}} */

/* {{{ MatchHandler.cpp */

extern zend_class_entry *pt_ce_match_handler;

/* $matchHandler->getCapturedArmScopesAndTypes($expr): the native body for
 * the native class, the method otherwise; the list of [scope, type] pairs or
 * PHP null, UNDEF = pending exception */
zv::Val pt_match_handler_get_captured_arm_scopes_and_types(zval *handler, zval *expr);

/* MutatingScope.cpp — $scope->enterMatch($expr, $condType, $condNativeType) /
 * ->addTypeToExpression($expr, $type) / ->removeTypeFromExpression($expr,
 * $typeToRemove): the native body for exactly a MutatingScope, the method
 * otherwise (everything borrowed); UNDEF = pending exception */
zv::Val pt_mutating_scope_enter_match(zend_object *scope, zend_object *expr, zval *condType, zval *condNativeType);
zv::Val pt_mutating_scope_add_type_to_expression(zend_object *scope, zend_object *expr, zval *type);
zv::Val pt_mutating_scope_remove_type_from_expression(zend_object *scope, zend_object *expr, zval *typeToRemove);
/* {{{ PhpParameterReflection.cpp, ExtendedNativeParameterReflection.cpp —
 * the parameter reflections of userland and built-in functions */

extern zend_class_entry *pt_ce_php_parameter_reflection;
extern zend_class_entry *pt_ce_extended_native_parameter_reflection;
/* the ParameterReflection / ExtendedParameterReflection interfaces' methods */
enum pt_parameter_reflection_member
{
	PT_PR_GET_NAME = 0,
	PT_PR_IS_OPTIONAL,
	PT_PR_GET_TYPE,
	PT_PR_PASSED_BY_REFERENCE,
	PT_PR_IS_VARIADIC,
	PT_PR_GET_DEFAULT_VALUE,
	PT_PR_GET_PHPDOC_TYPE,
	PT_PR_HAS_NATIVE_TYPE,
	PT_PR_GET_NATIVE_TYPE,
	PT_PR_GET_OUT_TYPE,
	PT_PR_IS_IMMEDIATELY_INVOKED_CALLABLE,
	PT_PR_GET_CLOSURE_THIS_TYPE,
	PT_PR_GET_ATTRIBUTES,
	PT_PR_GET_ALLOWED_CONSTANTS,
	PT_PR_IS_PURE_UNLESS_CALLABLE_IS_IMPURE_PARAMETER,
	PT_PR_IS_PURE_UNLESS_PARAMETER_PASSED_PARAMETER,
	PT_PR_MEMBER_COUNT
};
/* $parameter-><member>() of any parameter reflection (borrowed): callers
 * use the inline pt_parameter_reflection_call() / _bool() of
 * ParameterValues.h, which read the value classes' slots in place and come
 * here for everything else — the native body of a PhpParameterReflection /
 * ExtendedNativeParameterReflection, the method through one cached site per
 * member otherwise (the engine's Error for a non-object); UNDEF = pending
 * exception. The per-class _call entries take that class's body
 * unconditionally. */
zv::Val pt_parameter_reflection_call_slow(zval *parameter, pt_parameter_reflection_member member);
zv::Val pt_php_parameter_reflection_call(zend_object *parameter, pt_parameter_reflection_member member);
zv::Val pt_extended_native_parameter_reflection_call(zend_object *parameter, pt_parameter_reflection_member member);
/* new ExtendedNativeParameterReflection(...$argv) over values as PHP code
 * hands them (borrowed): directly when they already have the parameter
 * types, through the constructor's parameter parsing otherwise; UNDEF =
 * pending exception */
zv::Val pt_extended_native_parameter_reflection_new(uint32_t argc, zval *argv);

/* }}} */

/* {{{ FunctionVariant.cpp, ExtendedFunctionVariant.cpp,
 * ExtendedCallableFunctionVariant.cpp,
 * ResolvedFunctionVariantWithOriginal.cpp, TrivialParametersAcceptor.cpp —
 * the parameters acceptors */

extern zend_class_entry *pt_ce_function_variant;
extern zend_class_entry *pt_ce_extended_function_variant;
extern zend_class_entry *pt_ce_extended_callable_function_variant;
extern zend_class_entry *pt_ce_resolved_function_variant_with_original;
extern zend_class_entry *pt_ce_trivial_parameters_acceptor;
/* the ParametersAcceptor / ExtendedParametersAcceptor / ResolvedFunctionVariant
 * / CallableParametersAcceptor methods without arguments */
enum pt_parameters_acceptor_member
{
	PT_PA_GET_TEMPLATE_TYPE_MAP = 0,
	PT_PA_GET_RESOLVED_TEMPLATE_TYPE_MAP,
	PT_PA_GET_PARAMETERS,
	PT_PA_IS_VARIADIC,
	PT_PA_GET_RETURN_TYPE,
	PT_PA_GET_PHPDOC_RETURN_TYPE,
	PT_PA_GET_NATIVE_RETURN_TYPE,
	PT_PA_GET_CALL_SITE_VARIANCE_MAP,
	PT_PA_GET_ORIGINAL_PARAMETERS_ACCEPTOR,
	PT_PA_GET_RETURN_TYPE_WITH_UNRESOLVABLE_TEMPLATE_TYPES,
	PT_PA_GET_THROW_POINTS,
	PT_PA_IS_PURE,
	PT_PA_GET_IMPURE_POINTS,
	PT_PA_GET_INVALIDATE_EXPRESSIONS,
	PT_PA_GET_USED_VARIABLES,
	PT_PA_ACCEPTS_NAMED_ARGUMENTS,
	PT_PA_MUST_USE_RETURN_VALUE,
	PT_PA_GET_ASSERTS,
	PT_PA_IS_STATIC_CLOSURE,
	PT_PA_MEMBER_COUNT
};
/* $acceptor-><member>() of any parameters acceptor (borrowed): callers use
 * the inline pt_parameters_acceptor_call() / _read() / _bool() of
 * AcceptorValues.h, which read the native variants' slots and filled memos
 * in place and come here for everything else — the native bodies of the
 * variant classes, ResolvedFunctionVariantWithOriginal and
 * TrivialParametersAcceptor, the method through one cached site per member
 * otherwise (the engine's Error for a non-object); UNDEF = pending
 * exception. _call_method() is that cached site unconditionally; the
 * per-class _call entries take the native body (pt_function_variant_call()
 * for all three FunctionVariant classes) of an object of exactly that
 * class. */
zv::Val pt_parameters_acceptor_call_slow(zval *acceptor, pt_parameters_acceptor_member member);
zv::Val pt_parameters_acceptor_call_method(zend_object *acceptor, pt_parameters_acceptor_member member);
zv::Val pt_function_variant_call(zend_object *variant, pt_parameters_acceptor_member member);
zv::Val pt_resolved_function_variant_with_original_call(zend_object *variant, pt_parameters_acceptor_member member);
zv::Val pt_trivial_parameters_acceptor_call(zend_object *acceptor, pt_parameters_acceptor_member member);
/* $acceptor->getReturnTypeWithUnresolvedTemplateArguments($site, $frame,
 * $allowUnresolved) of a ResolvedFunctionVariant (an object; the native body
 * for the native class, the method otherwise); UNDEF = pending exception */
zv::Val pt_resolved_function_variant_get_return_type_with_unresolved_template_arguments(zval *acceptor, zval *site, zval *frame, bool allowUnresolved);
/* new FunctionVariant(...$argv) / new ExtendedFunctionVariant(...$argv) / new
 * ExtendedCallableFunctionVariant(...$argv) over values as PHP code hands
 * them (borrowed): directly when they already have the parameter kinds,
 * through the constructor's parameter parsing otherwise; UNDEF = pending
 * exception */
zv::Val pt_function_variant_new(uint32_t argc, zval *argv);
zv::Val pt_extended_function_variant_new(uint32_t argc, zval *argv);
zv::Val pt_extended_callable_function_variant_new(uint32_t argc, zval *argv);
/* the constructor bodies for the subclasses' parent::__construct() (NULL
 * for the nullable nulls); false = pending exception */
[[nodiscard]] bool pt_function_variant_construct(zend_object *variant, zval *templateTypeMap, zval *resolvedTemplateTypeMap, zval *parameters, bool isVariadic, zval *returnType, zval *callSiteVarianceMap);
[[nodiscard]] bool pt_extended_function_variant_construct(zend_object *variant, zval *templateTypeMap, zval *resolvedTemplateTypeMap, zval *parameters, bool isVariadic, zval *returnType, zval *phpDocReturnType, zval *nativeReturnType, zval *callSiteVarianceMap);
/* new ResolvedFunctionVariantWithOriginal(...) (borrowed, already of the
 * constructor's parameter types) / new TrivialParametersAcceptor($callableName)
 * (NULL for the default); UNDEF = pending exception */
zv::Val pt_resolved_function_variant_with_original_new(zval *parametersAcceptor, zval *resolvedTemplateTypeMap, zval *callSiteVarianceMap, zval *passedArgs);
zv::Val pt_trivial_parameters_acceptor_new(zend_string *callableName = NULL);

/* }}} */

/* {{{ Assertions.cpp — the @phpstan-assert tags of a function or method */

extern zend_class_entry *pt_ce_assertions;
/* Assertions::createEmpty() / ::createFromResolvedPhpDocBlock($phpDocBlock)
 * (borrowed); UNDEF = pending exception */
zv::Val pt_assertions_create_empty();
zv::Val pt_assertions_create_from_resolved_php_doc_block(zval *phpDocBlock);
/* $assertions->mapTypes($callable) / ->getAsserts() / ->getAssertsIfTrue() /
 * ->getAssertsIfFalse() (which: PT_ASSERTIONS_*) — the native body for the
 * native class, the method otherwise (borrowed); UNDEF = pending exception.
 * $assertions->getAll() is pt_assertions_all(). */
zv::Val pt_assertions_map_types(zval *assertions, zval *callable);
#define PT_ASSERTIONS_UNCONDITIONAL 0
#define PT_ASSERTIONS_IF_TRUE 1
#define PT_ASSERTIONS_IF_FALSE 2
zv::Val pt_assertions_get_asserts(zval *assertions, int which);

/* }}} */

/* {{{ native -> native calls that went through the engine (R1)
 *
 * The entries native callers use instead of by-name calls between two
 * native classes; each takes the C++ body for the native class entry and
 * calls the method by name for anything else. */

/* ExpressionResult.cpp — $result->canResolveOwnType(); false = pending
 * exception */
[[nodiscard]] bool pt_expression_result_can_resolve_own_type(zend_object *result, bool &out);

/* VolatileExpressionHelper.cpp — the three static invalidations over the
 * tables a MutatingScope hands in (array zvals, separated in place when an
 * entry is removed, like the twin's by-reference arrays); $functionNames
 * NULL for the default list, $declaredSymbolName NULL for null; UNDEF =
 * pending exception */
bool pt_volatile_expression_helper_invalidate_volatile_function_calls(zval *expressionTypes, zval *nativeExpressionTypes);
bool pt_volatile_expression_helper_invalidate_superglobals(zval *expressionTypes, zval *nativeExpressionTypes);
zv::Val pt_volatile_expression_helper_invalidate_negative_existence_checks(zval *scope, zval *expressionTypes, zval *nativeExpressionTypes, HashTable *functionNames, zend_string *declaredSymbolName);
/* invalidateGlobalStateReads(); $writtenStates NULL for null; UNDEF = pending exception */
zv::Val pt_volatile_expression_helper_invalidate_global_state_reads(zval *scope, zval *reflectionProvider, zval *expressionTypes, zval *nativeExpressionTypes, zval *writtenStates = NULL);

/* PhpClassReflectionExtension.cpp — $extension->hasProperty($classReflection,
 * $name) / ->getNativeProperty() / ->hasMethod() / ->getMethod() /
 * ->hasNativeMethod() / ->getNativeMethod(): the C++ bodies for the native
 * (final) class, the methods by name otherwise (everything borrowed; the
 * class reflection an object); false / UNDEF = pending exception */
[[nodiscard]] bool pt_php_class_reflection_extension_has_property(zend_object *extension, zval *classReflection, zend_string *propertyName, bool &out);
zv::Val pt_php_class_reflection_extension_get_native_property(zend_object *extension, zval *classReflection, zend_string *propertyName);
[[nodiscard]] bool pt_php_class_reflection_extension_has_method(zend_object *extension, zval *classReflection, zend_string *methodName, bool &out);
zv::Val pt_php_class_reflection_extension_get_method(zend_object *extension, zval *classReflection, zend_string *methodName);
[[nodiscard]] bool pt_php_class_reflection_extension_has_native_method(zend_object *extension, zval *classReflection, zend_string *methodName, bool &out);
zv::Val pt_php_class_reflection_extension_get_native_method(zend_object *extension, zval *classReflection, zend_string *methodName);

/* }}} */

/* {{{ NodeCallbackScope.cpp */

extern zend_class_entry *pt_ce_node_callback_scope;

/* the native class's bodies for a receiver of exactly that class (the
 * dispatching pt_mutating_scope_* entries route NodeCallbackScope receivers
 * here): seedWalkScope() (false = pending exception), getType() /
 * getNativeType() / getKeepVoidType() ($node an Expr), toWalkScope(),
 * filterByTruthyValue() / filterByFalseyValue(), pushInFunctionCall() /
 * popInFunctionCall(), getParentScope(); UNDEF = pending exception */
[[nodiscard]] bool pt_node_callback_scope_seed_walk_scope(zend_object *scope, zval *walkScope);
zv::Val pt_node_callback_scope_get_type(zend_object *scope, zend_object *node);
zv::Val pt_node_callback_scope_get_native_type(zend_object *scope, zend_object *node);
zv::Val pt_node_callback_scope_get_keep_void_type(zend_object *scope, zend_object *node);
zv::Val pt_node_callback_scope_to_walk_scope(zend_object *scope);
zv::Val pt_node_callback_scope_filter_by_value(zend_object *scope, zend_object *expr, bool truthy);
zv::Val pt_node_callback_scope_push_in_function_call(zend_object *scope, zval *reflection, zval *parameter, bool rememberTypes);
zv::Val pt_node_callback_scope_pop_in_function_call(zend_object *scope);
zv::Val pt_node_callback_scope_get_parent_scope(zend_object *scope);

/* WeakReference::create($referent) / $weakReference->get() through the
 * engine's own methods, resolved once; UNDEF = pending exception */
zv::Val pt_weak_reference_create(zval *referent);
zv::Val pt_weak_reference_get(zend_object *weakReference);

/* MutatingScope.cpp — what NodeCallbackScope inherits: the bodies its
 * overrides wrap (parent::filterBy*Value(), ::pushInFunctionCall(),
 * ::popInFunctionCall(), ::getParentScope()), findSettledStoredResult(), the
 * walk-flavour create() of its toWalkScope(); and $scope->filterBy*Value()
 * dispatched on any scope. UNDEF = pending exception */
zv::Val pt_mutating_scope_find_settled_stored_result(zend_object *scope, zend_object *node);
zv::Val pt_mutating_scope_parent_filter_by_value(zend_object *scope, zend_object *expr, bool truthy);
zv::Val pt_mutating_scope_parent_push_in_function_call(zend_object *scope, zval *reflection, zval *parameter, bool rememberTypes);
zv::Val pt_mutating_scope_parent_pop_in_function_call(zend_object *scope);
zv::Val pt_mutating_scope_parent_get_parent_scope(zend_object *scope);
zv::Val pt_mutating_scope_create_walk_scope(zend_object *scope);
zv::Val pt_mutating_scope_filter_by_value(zend_object *scope, zend_object *expr, bool truthy);
/* {{{ InitializerExprTypeResolver.cpp — the shadowing
 * PHPStan\Reflection\InitializerExprTypeResolver (a final DI service) */

extern zend_class_entry *pt_ce_initializer_expr_type_resolver;
/* the twin's public const CALCULATE_SCALARS_LIMIT — the one place the native
 * code reads it from (the class constant is declared with the same value) */
#define PT_INITIALIZER_EXPR_TYPE_RESOLVER_CALCULATE_SCALARS_LIMIT 128
/* the twin's `callable(Expr): Type $getTypeCallback` for native callers:
 * fn(data, $expr) answers the Expr's type (UNDEF = pending exception). The
 * native resolver calls fn only synchronously, so data may point at the
 * caller's stack. Where the callback escapes into PHP — a collaborator or a
 * receiver that is handed a callable and may keep it (OversizedArrayBuilder,
 * a resolver that is not the native class) — the resolver asks
 * toCallable(data) instead: a PHP callable answering like fn that owns
 * copies of everything fn reads through data (a NativeClosure capturing
 * the values the twin's closure captures), so it stays valid after the call
 * returns; UNDEF = pending exception. */
struct pt_ietr_get_type
{
	zv::Val (*fn)(void *data, zval *expr);
	void *data;
	zv::Val (*toCallable)(void *data);
};
/* the binary operators of pt_initializer_expr_type_resolver_get_binary_op_type():
 * get<Operator>Type($left, $right, $getTypeCallback) */
enum pt_ietr_binary_operator : uint8_t
{
	PT_IETR_OP_CONCAT,
	PT_IETR_OP_BITWISE_AND,
	PT_IETR_OP_BITWISE_OR,
	PT_IETR_OP_BITWISE_XOR,
	PT_IETR_OP_SPACESHIP,
	PT_IETR_OP_DIV,
	PT_IETR_OP_MOD,
	PT_IETR_OP_PLUS,
	PT_IETR_OP_MINUS,
	PT_IETR_OP_MUL,
	PT_IETR_OP_POW,
	PT_IETR_OP_SHIFT_LEFT,
	PT_IETR_OP_SHIFT_RIGHT,
};
/* $resolver->getType($expr, $context) / ->get<Operator>Type($left, $right,
 * $getTypeCallback) / ->resolveConcatType($left, $right) /
 * ->resolveIdenticalType($leftType, $rightType) / ->resolveEqualType(...)
 * (a TypeResult) / ->getArrayType($expr, $getTypeCallback) /
 * ->getCastType($expr, $getTypeCallback) / ->getCastObjectType($exprType) /
 * ->getFunctionType($type, $isNullable, $isVariadic, $context) /
 * ->getFirstClassCallableType($expr, $context, $nativeTypesPromoted,
 * $boundArgTypes) /
 * ->createFirstClassCallable($function, $variants, $nativeTypesPromoted,
 * $partialApplicationArgs, $boundArgTypes, $origin) /
 * ->getClassConstFetchTypeByReflection($class, $constantName,
 * $classReflection, $getTypeCallback) / ->getUnaryPlusType($expr,
 * $getTypeCallback) / ->getUnaryMinusType(...) / ->getBitwiseNotType(...):
 * the native body for the native class, the method otherwise (every value
 * borrowed and of the twin's parameter types, NULL-free: PHP null as an
 * IS_NULL zval; $constantName a string zval); UNDEF = pending exception */
zv::Val pt_initializer_expr_type_resolver_get_type(zval *resolver, zval *expr, zval *context);
/* ->getEnumCaseValueType($className, $caseName, $valueExpr, $context), the
 * same dispatch; the strings borrowed */
zv::Val pt_initializer_expr_type_resolver_get_enum_case_value_type(zval *resolver, zend_string *className, zend_string *caseName, zval *valueExpr, zval *context);
zv::Val pt_initializer_expr_type_resolver_get_binary_op_type(zval *resolver, pt_ietr_binary_operator op, zval *left, zval *right, const pt_ietr_get_type &getTypeCallback);
zv::Val pt_initializer_expr_type_resolver_resolve_concat_type(zval *resolver, zval *left, zval *right);
zv::Val pt_initializer_expr_type_resolver_resolve_identical_type(zval *resolver, zval *leftType, zval *rightType);
zv::Val pt_initializer_expr_type_resolver_resolve_equal_type(zval *resolver, zval *leftType, zval *rightType, zval *phpVersions = NULL);
zv::Val pt_initializer_expr_type_resolver_get_array_type(zval *resolver, zval *expr, const pt_ietr_get_type &getTypeCallback, zval *phpVersions = NULL);
zv::Val pt_initializer_expr_type_resolver_get_cast_type(zval *resolver, zval *expr, const pt_ietr_get_type &getTypeCallback);
zv::Val pt_initializer_expr_type_resolver_get_cast_object_type(zval *resolver, zval *exprType);
zv::Val pt_initializer_expr_type_resolver_get_function_type(zval *resolver, zval *type, bool isNullable, bool isVariadic, zval *context);
zv::Val pt_initializer_expr_type_resolver_get_first_class_callable_type(zval *resolver, zval *expr, zval *context, bool nativeTypesPromoted, zval *boundArgTypes);
zv::Val pt_initializer_expr_type_resolver_create_first_class_callable(zval *resolver, zval *function, zval *variants, bool nativeTypesPromoted, zval *partialApplicationArgs, zval *boundArgTypes, zval *origin);
zv::Val pt_initializer_expr_type_resolver_get_class_const_fetch_type_by_reflection(zval *resolver, zval *class_, zval *constantName, zval *classReflection, const pt_ietr_get_type &getTypeCallback, bool nativeTypesPromoted = false);
zv::Val pt_initializer_expr_type_resolver_get_unary_plus_type(zval *resolver, zval *expr, const pt_ietr_get_type &getTypeCallback);
zv::Val pt_initializer_expr_type_resolver_get_unary_minus_type(zval *resolver, zval *expr, const pt_ietr_get_type &getTypeCallback);
zv::Val pt_initializer_expr_type_resolver_get_bitwise_not_type(zval *resolver, zval *expr, const pt_ietr_get_type &getTypeCallback);

/* }}} */

/* {{{ OperatorTypeTrait.cpp — the native body of OperatorTypeTrait::arrayUnion() */

/* PhpVersionFactory::MAX_PHP_VERSION — the PhpVersion OperatorTypeTrait's
 * deprecated exponentiate() hands arithmeticPower() (smoke.php holds it
 * against the class constant) */
#define PT_PHP_VERSION_FACTORY_MAX_PHP_VERSION 80699
/* $left->arrayUnion($right, $phpVersion) of OperatorTypeTrait (both
 * borrowed); UNDEF = pending exception */
zv::Val pt_operator_type_trait_array_union(zval *left, zval *right);
/* OperatorTypeTrait::unionConstantArrays($left, $right) — $left + $right of
 * two constant arrays (borrowed); UNDEF = pending exception */
zv::Val pt_operator_type_trait_union_constant_arrays(zval *left, zval *right);

/* }}} */

/* {{{ InitializerExprContext.cpp — the context a constant expression is
 * priced in */

extern zend_class_entry *pt_ce_initializer_expr_context;
/* InitializerExprContext::fromScope($scope) / ::fromClassReflection($classReflection)
 * / ::fromClass($className, $fileName) / ::fromFunction($functionName, $fileName)
 * / ::fromClassMethod($className, $traitName, $methodName, $fileName) /
 * ::fromReflectionParameter($parameter) / ::fromStubParameter($className,
 * $stubFile, $function) / ::fromGlobalConstant($constant) / ::createEmpty()
 * — every argument borrowed and already of the parameter's type (names
 * IS_STRING, nullable ones IS_STRING or IS_NULL, objects of the declared
 * classes); UNDEF = pending exception. The getters are the inline slot
 * readers of AnalyserValues.h (pt_initializer_expr_context_file(context, hold), ...). */
zv::Val pt_initializer_expr_context_from_scope(zval *scope);
zv::Val pt_initializer_expr_context_from_class_reflection(zval *classReflection);
zv::Val pt_initializer_expr_context_from_class(zval *className, zval *fileName);
zv::Val pt_initializer_expr_context_from_function(zval *functionName, zval *fileName);
zv::Val pt_initializer_expr_context_from_class_method(zval *className, zval *traitName, zval *methodName, zval *fileName);
zv::Val pt_initializer_expr_context_from_reflection_parameter(zval *parameter);
zv::Val pt_initializer_expr_context_from_stub_parameter(zval *className, zval *stubFile, zval *function);
zv::Val pt_initializer_expr_context_from_global_constant(zval *constant);
zv::Val pt_initializer_expr_context_create_empty();

/* }}} */

/* {{{ the template argument inference of the two-pass body walk
 * (TemplateArgumentConstraints.cpp, TemplateArgumentObserver.cpp,
 * TemplateArgumentResolver.cpp) */

extern zend_class_entry *pt_ce_template_argument_constraints;
extern zend_class_entry *pt_ce_template_argument_observer;
extern zend_class_entry *pt_ce_template_argument_resolver;
/* TemplateArgumentConstraints::createEmpty() (a fresh instance, as the
 * twin's `new self()`) / $constraints->isEmpty() / ->merge($other) /
 * ->withSite($marker) / ->withSend($marker, $type, $variance) /
 * ->withLowerBound($marker, $type) / ->withUnconstrainingSend($marker): the
 * native body for the native class, the method otherwise (every argument
 * borrowed; the receiver of the with*() entries an object); false / UNDEF =
 * pending exception */
zv::Val pt_template_argument_constraints_create_empty();
[[nodiscard]] bool pt_template_argument_constraints_is_empty(zval *constraints, bool &out);
[[nodiscard]] bool pt_template_argument_constraints_is_empty_of(zend_object *constraints, bool &out);
zv::Val pt_template_argument_constraints_merge(zval *constraints, zval *other);
/* $constraints->withRecordedFacts($entry, $exit) ($entry: the null zval for null); UNDEF = pending exception */
zv::Val pt_template_argument_constraints_with_recorded_facts(zval *constraints, zval *entry, zval *exit);
zv::Val pt_template_argument_constraints_with_site(zval *constraints, zval *marker);
zv::Val pt_template_argument_constraints_with_send(zval *constraints, zval *marker, zval *type, zval *variance);
zv::Val pt_template_argument_constraints_with_lower_bound(zval *constraints, zval *marker, zval *type);
zv::Val pt_template_argument_constraints_with_unconstraining_send(zval *constraints, zval *marker);
/* foreach ($constraints->getFacts() as $fact) fn(data, $fact) in the
 * generator's order without the list (each fact borrowed); fn returns false
 * for a pending exception; false = pending exception */
typedef bool (*pt_template_argument_fact_fn)(void *data, zval *fact);
[[nodiscard]] bool pt_template_argument_constraints_facts(zval *constraints, pt_template_argument_fact_fn fn, void *data);
/* $observer->collectSites($type) / ->collectSend($declared, $actual) /
 * ->collectArgument($parameterType, $argumentType, $isPure) /
 * ->collectCall($site, $acceptor, $argumentTypes, $classTemplates)
 * ($classTemplates NULL or IS_NULL for null) and
 * $resolver->resolve($constraints, $parent, $statementStartTokenPositions)
 * ($parent NULL or IS_NULL for null): the native body for the native
 * service, the method otherwise (borrowed); UNDEF = pending exception */
zv::Val pt_template_argument_observer_collect_sites(zval *observer, zval *type);
zv::Val pt_template_argument_observer_collect_send(zval *observer, zval *declared, zval *actual);
zv::Val pt_template_argument_observer_collect_argument(zval *observer, zval *parameterType, zval *argumentType, bool isPure);
zv::Val pt_template_argument_observer_collect_call(zval *observer, zval *site, zval *acceptor, zval *argumentTypes, zval *classTemplates);
/* $observer->collectClosureArgument($parameterType, $argumentType) /
 * collectClosureArguments($acceptor, $argumentTypes, $isPure) /
 * collectEscape($type) / carriesClosureSignatureMarkers($types); UNDEF /
 * false = pending exception */
zv::Val pt_template_argument_observer_collect_closure_argument(zval *observer, zval *parameterType, zval *argumentType);
zv::Val pt_template_argument_observer_collect_closure_arguments(zval *observer, zval *acceptor, zval *argumentTypes, bool isPure);
zv::Val pt_template_argument_observer_collect_escape(zval *observer, zval *type);
[[nodiscard]] bool pt_template_argument_observer_carries_closure_signature_markers(zval *observer, zval *types, bool &out);
zv::Val pt_template_argument_resolver_resolve(zval *resolver, zval *constraints, zval *parent, zval *statementStartTokenPositions, zval *closureSignatureBody = NULL, zval *closureSignatureStmts = NULL);
zv::Val pt_template_argument_resolver_resolve_observed_closures(zval *resolver, zval *constraints, zval *frame, zval *statementStartTokenPositions);

/* }}} */

/* {{{ the analyser helpers RicherScopeGetTypeHelper.cpp,
 * NullsafeOperatorHelper.cpp and LoopWrittenVariableNames.cpp */

extern zend_class_entry *pt_ce_richer_scope_get_type_helper;
extern zend_class_entry *pt_ce_nullsafe_operator_helper;
extern zend_class_entry *pt_ce_loop_written_variable_names;
/* $helper->getIdenticalResult($scope, $expr, $nodeScopeResolver, $leftType,
 * $rightType) / ->getNotIdenticalResult(...) ($nodeScopeResolver, $leftType,
 * $rightType NULL or IS_NULL for null): the native body for the native
 * service, the method otherwise (borrowed); the TypeResult, UNDEF = pending
 * exception */
zv::Val pt_richer_scope_get_type_helper_get_identical_result(zval *helper, zval *scope, zval *expr, zval *nodeScopeResolver, zval *leftType, zval *rightType);
zv::Val pt_richer_scope_get_type_helper_get_not_identical_result(zval *helper, zval *scope, zval *expr, zval *nodeScopeResolver, zval *leftType, zval *rightType);
/* NullsafeOperatorHelper::getNullsafeShortcircuitedExpr($expr) /
 * ::getNullsafeShortcircuitedExprRespectingScope($scope, $expr) ($expr a
 * php-parser Expr, $scope a Scope; borrowed); UNDEF = pending exception */
zv::Val pt_nullsafe_operator_helper_get_nullsafe_shortcircuited_expr(zval *expr);
zv::Val pt_nullsafe_operator_helper_get_nullsafe_shortcircuited_expr_respecting_scope(zval *scope, zval *expr);
/* LoopWrittenVariableNames::collect($loop, $passFlow) ($loop a php-parser
 * node, $passFlow NULL or IS_NULL for null; borrowed): the names array or
 * null, UNDEF = pending exception */
zv::Val pt_loop_written_variable_names_collect(zval *loop, zval *passFlow);

/* }}} */

/* {{{ the BetterReflection adapters' answers (BetterReflectionAccess.cpp)
 *
 * $adapter->method() of a vendored Adapter\ReflectionClass /
 * Adapter\ReflectionEnum / Adapter\ReflectionMethod /
 * Adapter\ReflectionProperty / Adapter\ReflectionNamedType /
 * Adapter\ReflectionParameter read from the wrapped BetterReflection
 * object's properties and filled memos for exactly the classes the readers
 * know, the method otherwise (every argument borrowed; UNDEF / false =
 * pending exception) */

/* the ReflectionClass / ReflectionEnum an adapter wraps (NULL for any other
 * adapter or wrapped class) and its filled $cachedMethods / $cachedProperties
 * memo (NULL while unfilled), borrowed */
zend_object *pt_better_reflection_class_of_adapter(zval *adapter);
zval *pt_better_reflection_class_cached_methods(zend_object *betterReflection);
zval *pt_better_reflection_class_cached_properties(zend_object *betterReflection);
zv::Val pt_class_adapter_get_name(zval *adapter);
[[nodiscard]] bool pt_class_adapter_is_final(zval *adapter, bool &out);
[[nodiscard]] bool pt_class_adapter_is_abstract(zval *adapter, bool &out);
[[nodiscard]] bool pt_class_adapter_is_read_only(zval *adapter, bool &out);
[[nodiscard]] bool pt_class_adapter_is_interface(zval *adapter, bool &out);
[[nodiscard]] bool pt_class_adapter_is_trait(zval *adapter, bool &out);
[[nodiscard]] bool pt_class_adapter_is_internal(zval *adapter, bool &out);
zv::Val pt_class_adapter_get_start_line(zval *adapter);
zv::Val pt_class_adapter_get_doc_comment(zval *adapter);
zv::Val pt_class_adapter_get_interface_names(zval *adapter);
/* the getName() / the getInterfaceNames() (flattened) of each interface
 * $adapter->getInterfaces() returns */
zv::Val pt_class_adapter_get_interfaces_names(zval *adapter);
zv::Val pt_class_adapter_get_interfaces_interface_names(zval *adapter);
/* array_map(fn ($trait) => $trait->getName(), $adapter->getTraits()) — the
 * names keyed by getTraits()' keys */
zv::Val pt_class_adapter_get_trait_names(zval *adapter);
/* ClassReflection::collectTraits($adapter) mapped to the trait names */
zv::Val pt_class_adapter_collect_trait_names(zval *adapter);
/* $adapter->getConstructor()?->getName() */
zv::Val pt_class_adapter_get_constructor_name(zval *adapter);

/* the ReflectionMethod an Adapter\ReflectionMethod wraps, NULL for any other */
zend_object *pt_better_reflection_method_of_adapter(zval *adapter);
zv::Val pt_method_adapter_get_name(zval *adapter);
[[nodiscard]] bool pt_method_adapter_is_static(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_is_public(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_is_private(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_is_final(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_is_abstract(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_is_internal(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_returns_reference(zval *adapter, bool &out);
[[nodiscard]] bool pt_method_adapter_is_variadic(zval *adapter, bool &out);
zv::Val pt_method_adapter_get_doc_comment(zval *adapter);

zv::Val pt_property_adapter_get_name(zval *adapter);
zv::Val pt_property_adapter_get_better_reflection(zval *adapter);
[[nodiscard]] bool pt_property_adapter_is_static(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_public(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_private(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_protected(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_final(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_protected_set(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_private_set(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_abstract(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_read_only(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_promoted(zval *adapter, bool &out);
[[nodiscard]] bool pt_property_adapter_is_virtual(zval *adapter, bool &out);
zv::Val pt_property_adapter_get_doc_comment(zval *adapter);

zv::Val pt_named_type_adapter_get_name(zval *adapter);
[[nodiscard]] bool pt_named_type_adapter_allows_null(zval *adapter, bool &out);
[[nodiscard]] bool pt_named_type_adapter_is_identifier(zval *adapter, bool &out);

zv::Val pt_parameter_adapter_get_name(zval *adapter);

/* array_map(fn ($parameter) => $parameter->getName(), $adapter->getParameters()) of an Adapter\ReflectionMethod */
zv::Val pt_method_adapter_get_parameter_names(zval *adapter);
/* $adapter->getBetterReflection() of an Adapter\ReflectionMethod / Adapter\ReflectionProperty */
zv::Val pt_reflection_adapter_get_better_reflection(zval *adapter);
/* $member->getDeclaringClass() / ->getImplementingClass() of a BetterReflection
 * ReflectionMethod / ReflectionProperty */
zv::Val pt_better_reflection_member_get_declaring_class(zval *member);
zv::Val pt_better_reflection_member_get_implementing_class(zval *member);
/* $class->getName() / ->isTrait() of a BetterReflection ReflectionClass */
zv::Val pt_better_reflection_class_get_name(zval *betterReflectionClass);
[[nodiscard]] bool pt_better_reflection_class_is_trait(zval *betterReflectionClass, bool &out);
/* whether the object is exactly an Adapter\ReflectionMethod or Adapter\ReflectionProperty
 * (whose getDeclaringClass() wraps the member's getImplementingClass()) */
bool pt_reflection_adapter_is_member_adapter(zval *adapter);
[[nodiscard]] bool pt_method_adapter_is_constructor(zval *adapter, bool &out);
/* $adapter->getDeclaringClass()->getName() of an Adapter\ReflectionMethod / Adapter\ReflectionProperty */
zv::Val pt_member_adapter_get_declaring_class_name(zval *adapter);
/* $adapter->hasConstant($name) && ($c = $adapter->getReflectionConstant($name)) !== false
 * ? $c->getDeclaringClass()->getName() : null; false = pending exception */
[[nodiscard]] bool pt_class_adapter_constant_declaring_class_name(zval *adapter, zend_string *name, zv::Val &out);

/* }}} */

/* {{{ the property reflections (PhpPropertyReflection.cpp,
 * ChangedTypePropertyReflection.cpp, ResolvedPropertyReflection.cpp) */

extern zend_class_entry *pt_ce_php_property_reflection;
extern zend_class_entry *pt_ce_changed_type_property_reflection;
extern zend_class_entry *pt_ce_resolved_property_reflection;

/* the ExtendedPropertyReflection interface's methods without arguments */
enum pt_property_reflection_member
{
	PT_PROP_GET_NAME = 0,
	PT_PROP_GET_DECLARING_CLASS,
	PT_PROP_IS_STATIC,
	PT_PROP_IS_PRIVATE,
	PT_PROP_IS_PUBLIC,
	PT_PROP_GET_DOC_COMMENT,
	PT_PROP_GET_READABLE_TYPE,
	PT_PROP_GET_WRITABLE_TYPE,
	PT_PROP_CAN_CHANGE_TYPE_AFTER_ASSIGNMENT,
	PT_PROP_IS_READABLE,
	PT_PROP_IS_WRITABLE,
	PT_PROP_IS_DEPRECATED,
	PT_PROP_GET_DEPRECATED_DESCRIPTION,
	PT_PROP_IS_INTERNAL,
	PT_PROP_HAS_PHP_DOC_TYPE,
	PT_PROP_GET_PHP_DOC_TYPE,
	PT_PROP_HAS_NATIVE_TYPE,
	PT_PROP_GET_NATIVE_TYPE,
	PT_PROP_IS_ABSTRACT,
	PT_PROP_IS_FINAL_BY_KEYWORD,
	PT_PROP_IS_FINAL,
	PT_PROP_IS_VIRTUAL,
	PT_PROP_IS_PROTECTED_SET,
	PT_PROP_IS_PRIVATE_SET,
	PT_PROP_GET_ATTRIBUTES,
	PT_PROP_IS_DUMMY,
	PT_PROP_MEMBER_COUNT
};

/* $property->method() of any property reflection: the native body of a
 * ResolvedPropertyReflection / ChangedTypePropertyReflection /
 * PhpPropertyReflection, the method through one cached site per member
 * otherwise; the answer as the method returns it (bools as PHP bools);
 * UNDEF = pending exception. _bool coerces the answer; false = pending
 * exception. The per-class _call entries take that class's body
 * unconditionally. */
zv::Val pt_extended_property_reflection_call(zval *property, pt_property_reflection_member member);
[[nodiscard]] bool pt_extended_property_reflection_bool(zval *property, pt_property_reflection_member member, bool &out);
/* $property->hasHook($hookType) / ->getHook($hookType) */
[[nodiscard]] bool pt_extended_property_reflection_has_hook(zval *property, zend_string *hookType, bool &out);
zv::Val pt_extended_property_reflection_get_hook(zval *property, zend_string *hookType);
zv::Val pt_php_property_reflection_call(zend_object *property, pt_property_reflection_member member);
zv::Val pt_changed_type_property_reflection_call(zend_object *property, pt_property_reflection_member member);
zv::Val pt_resolved_property_reflection_call(zend_object *property, pt_property_reflection_member member);
[[nodiscard]] bool pt_php_property_reflection_has_hook(zend_object *property, zend_string *hookType, bool &out);
zv::Val pt_php_property_reflection_get_hook(zend_object *property, zend_string *hookType);
[[nodiscard]] bool pt_changed_type_property_reflection_has_hook(zend_object *property, zend_string *hookType, bool &out);
zv::Val pt_changed_type_property_reflection_get_hook(zend_object *property, zend_string *hookType);
/* PhpPropertyReflection's getters outside the interface */
[[nodiscard]] bool pt_php_property_reflection_is_hooked(zend_object *property, bool &out);
[[nodiscard]] bool pt_php_property_reflection_is_promoted(zend_object *property, bool &out);
[[nodiscard]] bool pt_php_property_reflection_is_read_only(zend_object *property, bool &out);
zv::Val pt_php_property_reflection_get_native_reflection(zend_object *property);
/* ->getOriginalReflection() of the two wrappers */
zv::Val pt_changed_type_property_reflection_get_original_reflection(zend_object *property);
zv::Val pt_resolved_property_reflection_get_original_reflection(zend_object *property);
/* new PhpPropertyReflection(...$argv) (the constructor arguments in
 * order, borrowed) / new ChangedTypePropertyReflection(...) / new
 * ResolvedPropertyReflection(...); UNDEF = pending exception */
zv::Val pt_php_property_reflection_new(zval *argv, uint32_t argc = 20);
zv::Val pt_changed_type_property_reflection_new(zval *declaringClass, zval *reflection, zval *readableType, zval *writableType, zval *phpDocType, zval *nativeType);
zv::Val pt_resolved_property_reflection_new(zval *reflection, zval *templateTypeMap, zval *callSiteVarianceMap);
/* TypehintHelper::decideType($type, $phpDocType) for native callers (borrowed,
 * NULL or IS_NULL for a null PHPDoc type); UNDEF = pending exception */
zv::Val pt_typehint_helper_decide_type(zval *type, zval *phpDocType);

/* the ClassMemberReflection interface's methods */
enum pt_class_member_reflection_member
{
	PT_CMR_GET_DECLARING_CLASS = 0,
	PT_CMR_IS_STATIC,
	PT_CMR_IS_PRIVATE,
	PT_CMR_IS_PUBLIC,
	PT_CMR_GET_DOC_COMMENT,
	PT_CMR_MEMBER_COUNT
};
/* $member->method() of any class member reflection (a property, method or
 * constant): the property- / method-reflection dispatch for the reflections
 * it knows, the method through one cached site per member otherwise; UNDEF /
 * false = pending exception */
zv::Val pt_class_member_reflection_call(zval *member, pt_class_member_reflection_member which);
[[nodiscard]] bool pt_class_member_reflection_bool(zval *member, pt_class_member_reflection_member which, bool &out);
/* whether the class entry is exactly PhpMethodReflection (resolved through the
 * class map without autoloading) */
bool pt_is_php_method_reflection(zend_class_entry *ce);
/* a PhpMethodReflection getter answered from the object's slots, memos and
 * adapter (PhpMethodReflectionAccess.cpp): 1 = out holds the answer, 0 = the
 * method must answer (any other object, an unfilled memo, an uninitialized
 * slot), -1 = pending exception */
int pt_php_method_reflection_answer(zend_object *method, pt_method_reflection_member member, zv::Val &out);

/* }}} */

/* {{{ ResolvedPhpDocBlock's memoized answers (ResolvedPhpDocBlockAccess.cpp) */

/* the getters of PHPStan\PhpDoc\ResolvedPhpDocBlock without arguments */
enum pt_resolved_php_doc_member
{
	PT_RPD_GET_VAR_TAGS = 0,
	PT_RPD_GET_METHOD_TAGS,
	PT_RPD_GET_PROPERTY_TAGS,
	PT_RPD_GET_TEMPLATE_TAGS,
	PT_RPD_GET_EXTENDS_TAGS,
	PT_RPD_GET_IMPLEMENTS_TAGS,
	PT_RPD_GET_USES_TAGS,
	PT_RPD_GET_PARAM_TAGS,
	PT_RPD_GET_PARAM_OUT_TAGS,
	PT_RPD_GET_PARAMS_IMMEDIATELY_INVOKED_CALLABLE,
	PT_RPD_GET_PARAMS_PURE_UNLESS_CALLABLE_IS_IMPURE,
	PT_RPD_GET_PARAMS_PURE_UNLESS_PARAMETER_PASSED,
	PT_RPD_GET_PARAM_CLOSURE_THIS_TAGS,
	PT_RPD_GET_RETURN_TAG,
	PT_RPD_GET_THROWS_TAG,
	PT_RPD_GET_MIXIN_TAGS,
	PT_RPD_GET_REQUIRE_EXTENDS_TAGS,
	PT_RPD_GET_REQUIRE_IMPLEMENTS_TAGS,
	PT_RPD_GET_SEALED_TAGS,
	PT_RPD_GET_TYPE_ALIAS_TAGS,
	PT_RPD_GET_TYPE_ALIAS_IMPORT_TAGS,
	PT_RPD_GET_ASSERT_TAGS,
	PT_RPD_GET_SELF_OUT_TAG,
	PT_RPD_GET_DEPRECATED_TAG,
	PT_RPD_IS_DEPRECATED,
	PT_RPD_IS_NOT_DEPRECATED,
	PT_RPD_IS_INTERNAL,
	PT_RPD_IS_FINAL,
	PT_RPD_HAS_CONSISTENT_CONSTRUCTOR,
	PT_RPD_ACCEPTS_NAMED_ARGUMENTS,
	PT_RPD_GET_TEMPLATE_TYPE_MAP,
	PT_RPD_IS_PURE,
	PT_RPD_ARE_ALL_METHODS_PURE,
	PT_RPD_ARE_ALL_METHODS_IMPURE,
	PT_RPD_IS_READ_ONLY,
	PT_RPD_IS_IMMUTABLE,
	PT_RPD_IS_ALLOWED_PRIVATE_MUTATION,
	PT_RPD_HAS_PHP_DOC_STRING,
	PT_RPD_GET_PHP_DOC_STRING,
	PT_RPD_GET_FILENAME,
	PT_RPD_GET_NULLABLE_NAME_SCOPE,
	PT_RPD_MEMBER_COUNT
};
/* $block->getter(): the resolved memo or constructor-written slot of exactly
 * a ResolvedPhpDocBlock, the getter (which resolves and memoizes) otherwise;
 * UNDEF = pending exception. _bool coerces the answer; false = pending
 * exception */
zv::Val pt_resolved_php_doc_block_call(zval *block, pt_resolved_php_doc_member member);
[[nodiscard]] bool pt_resolved_php_doc_block_bool(zval *block, pt_resolved_php_doc_member member, bool &out);

/* }}} */

/* {{{ PhpVersion's queries (PhpVersionAccess.cpp) */

/* the PhpVersion queries the engine asks, each a comparison of $versionId
 * with a constant */
enum pt_php_version_query
{
	PT_PHP_VERSION_SUPPORTS_LEGACY_CONSTRUCTOR = 0,
	PT_PHP_VERSION_DEPRECATES_DYNAMIC_PROPERTIES,
	PT_PHP_VERSION_SUPPORTS_CALLABLE_INSTANCE_METHODS,
	PT_PHP_VERSION_NON_NUMERIC_STRING_AND_INTEGER_IS_FALSE_ON_LOOSE_COMPARISON,
	PT_PHP_VERSION_SUPPORTS_ENUMS,
	PT_PHP_VERSION_CASTS_NUMBERS_TO_STRINGS_ON_LOOSE_COMPARISON,
	PT_PHP_VERSION_ALLOWS_TRAILING_WHITESPACE_IN_NUMERIC_STRINGS,
	PT_PHP_VERSION_THROWS_ON_DIVISION_BY_ZERO,
	PT_PHP_VERSION_QUERY_COUNT
};
/* $phpVersion-><query>() / ->getVersionId(): the $versionId slot of exactly
 * a PhpVersion, the method otherwise; false / UNDEF = pending exception */
[[nodiscard]] bool pt_php_version_answer(zval *phpVersion, pt_php_version_query query, bool &out);
zv::Val pt_php_version_get_version_id(zval *phpVersion);

/* }}} */

/* {{{ php-parser Name's and Identifier's getters (NameNodeAccess.cpp) */

/* (string) $node (an owned string, NULL = pending exception) /
 * $node->toString() / ->toLowerString() / ->isFullyQualified() of a
 * php-parser Name or Identifier: the `name` slot (the class's constant for
 * isFullyQualified()) of exactly a Name, FullyQualified, Relative,
 * Identifier or VarLikeIdentifier, the conversion / method otherwise */
zend_string *pt_name_node_cast_string(zval *node);
zv::Val pt_name_node_to_string(zval *node);
zv::Val pt_name_node_to_lower_string(zval *node);
[[nodiscard]] bool pt_name_node_is_fully_qualified(zval *node, bool &out);
/* new <class-map Name / Identifier class>($name): the slots written in place
 * for exactly one of those five classes and a non-empty string, the
 * constructor otherwise; UNDEF = pending exception */
zv::Val pt_name_node_new(int classIdx, zval *name);

/* }}} */

#endif /* PHPSTANTURBO_SUPPORT_H */
