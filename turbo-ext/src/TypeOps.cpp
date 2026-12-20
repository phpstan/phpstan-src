/*
 * The op contracts and the class-entry -> ops table behind pt_type_op()
 * (TypeOps.h).
 */

#include "TypeOps.h"

#include <cstring>

/* in pt_type_op_id order; lcname is what pt_type_call() looks up on the
 * engine path, argc / argKinds the handler's zpp contract */
const pt_type_op_info pt_type_op_infos[PT_OP_COUNT] = {
	/* PT_OP_EQUALS */ { "equals", sizeof("equals") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_TRAVERSE */ { "traverse", sizeof("traverse") - 1, 1, pt_type_op_kinds(PT_OPARG_ANY) },
	/* PT_OP_HAS_TEMPLATE_OR_LATE_RESOLVABLE_TYPE */ { "hastemplateorlateresolvabletype", sizeof("hastemplateorlateresolvabletype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_SUPER_TYPE_OF */ { "issupertypeof", sizeof("issupertypeof") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_IS_SUB_TYPE_OF */ { "issubtypeof", sizeof("issubtypeof") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_ACCEPTS */ { "accepts", sizeof("accepts") - 1, 2, pt_type_op_kinds(PT_OPARG_OBJECT, PT_OPARG_BOOL) },
	/* PT_OP_DESCRIBE */ { "describe", sizeof("describe") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_GET_OBJECT_CLASS_NAMES */ { "getobjectclassnames", sizeof("getobjectclassnames") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_ITERABLE_VALUE_TYPE */ { "getiterablevaluetype", sizeof("getiterablevaluetype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_ITERABLE_KEY_TYPE */ { "getiterablekeytype", sizeof("getiterablekeytype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_ITERABLE_AT_LEAST_ONCE */ { "isiterableatleastonce", sizeof("isiterableatleastonce") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_STRING */ { "isstring", sizeof("isstring") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_ARRAY */ { "isarray", sizeof("isarray") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_CONSTANT_ARRAY */ { "isconstantarray", sizeof("isconstantarray") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_CONSTANT_SCALAR_VALUE */ { "isconstantscalarvalue", sizeof("isconstantscalarvalue") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_CALLABLE */ { "iscallable", sizeof("iscallable") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_LIST */ { "islist", sizeof("islist") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_INTEGER */ { "isinteger", sizeof("isinteger") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_BOOLEAN */ { "isboolean", sizeof("isboolean") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_FLOAT */ { "isfloat", sizeof("isfloat") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_NULL */ { "isnull", sizeof("isnull") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_VOID */ { "isvoid", sizeof("isvoid") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_TO_ARRAY_KEY */ { "toarraykey", sizeof("toarraykey") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_CONSTANT_SCALAR_VALUES */ { "getconstantscalarvalues", sizeof("getconstantscalarvalues") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_CONSTANT_ARRAYS */ { "getconstantarrays", sizeof("getconstantarrays") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_REFERENCED_TEMPLATE_TYPES */ { "getreferencedtemplatetypes", sizeof("getreferencedtemplatetypes") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_AND */ { "and", sizeof("and") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_GET_ENUM_CASE_OBJECT */ { "getenumcaseobject", sizeof("getenumcaseobject") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_COMPLETE */ { "iscomplete", sizeof("iscomplete") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_UNSEALED */ { "isunsealed", sizeof("isunsealed") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_KEY_TYPES */ { "getkeytypes", sizeof("getkeytypes") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_VALUE_TYPES */ { "getvaluetypes", sizeof("getvaluetypes") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_OPTIONAL_KEYS */ { "getoptionalkeys", sizeof("getoptionalkeys") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_VALUE */ { "getvalue", sizeof("getvalue") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_CLASS_REFLECTION */ { "getclassreflection", sizeof("getclassreflection") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_TYPES */ { "gettypes", sizeof("gettypes") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_SUBTRACTED_TYPE */ { "getsubtractedtype", sizeof("getsubtractedtype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_ITEM_TYPE */ { "getitemtype", sizeof("getitemtype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_TYPE_WITHOUT_SUBTRACTED_TYPE */ { "gettypewithoutsubtractedtype", sizeof("gettypewithoutsubtractedtype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_OBJECT_CLASS_REFLECTIONS */ { "getobjectclassreflections", sizeof("getobjectclassreflections") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_REFERENCED_CLASSES */ { "getreferencedclasses", sizeof("getreferencedclasses") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_TYPE_ONLY */ { "istypeonly", sizeof("istypeonly") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_ANCESTOR_WITH_CLASS_NAME */ { "getancestorwithclassname", sizeof("getancestorwithclassname") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_HAS_METHOD */ { "hasmethod", sizeof("hasmethod") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_HAS_INSTANCE_PROPERTY */ { "hasinstanceproperty", sizeof("hasinstanceproperty") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_CHANGE_BASE_CLASS */ { "changebaseclass", sizeof("changebaseclass") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_HAS_OFFSET_VALUE_TYPE */ { "hasoffsetvaluetype", sizeof("hasoffsetvaluetype") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_GET_OFFSET_VALUE_TYPE */ { "getoffsetvaluetype", sizeof("getoffsetvaluetype") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_OR */ { "or", sizeof("or") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_GET_UNRESOLVED_INSTANCE_PROPERTY_PROTOTYPE */ { "getunresolvedinstancepropertyprototype", sizeof("getunresolvedinstancepropertyprototype") - 1, 2, pt_type_op_kinds(PT_OPARG_STRING, PT_OPARG_OBJECT) },
	/* PT_OP_GET_UNRESOLVED_METHOD_PROTOTYPE */ { "getunresolvedmethodprototype", sizeof("getunresolvedmethodprototype") - 1, 2, pt_type_op_kinds(PT_OPARG_STRING, PT_OPARG_OBJECT) },
	/* PT_OP_GET_METHOD */ { "getmethod", sizeof("getmethod") - 1, 2, pt_type_op_kinds(PT_OPARG_STRING, PT_OPARG_OBJECT) },
	/* PT_OP_GET_INSTANCE_PROPERTY */ { "getinstanceproperty", sizeof("getinstanceproperty") - 1, 2, pt_type_op_kinds(PT_OPARG_STRING, PT_OPARG_OBJECT) },
	/* PT_OP_GET_TRANSFORMED_METHOD */ { "gettransformedmethod", sizeof("gettransformedmethod") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_TRANSFORMED_PROPERTY */ { "gettransformedproperty", sizeof("gettransformedproperty") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_NAKED_METHOD */ { "getnakedmethod", sizeof("getnakedmethod") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_NAKED_PROPERTY */ { "getnakedproperty", sizeof("getnakedproperty") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_ACTIVE_TEMPLATE_TYPE_MAP */ { "getactivetemplatetypemap", sizeof("getactivetemplatetypemap") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_CALL_SITE_VARIANCE_MAP */ { "getcallsitevariancemap", sizeof("getcallsitevariancemap") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_HAS_NATIVE_METHOD */ { "hasnativemethod", sizeof("hasnativemethod") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_GET_NATIVE_METHOD */ { "getnativemethod", sizeof("getnativemethod") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_HAS_NATIVE_PROPERTY */ { "hasnativeproperty", sizeof("hasnativeproperty") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_GET_NATIVE_PROPERTY */ { "getnativeproperty", sizeof("getnativeproperty") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_IS_FINAL_BY_KEYWORD */ { "isfinalbykeyword", sizeof("isfinalbykeyword") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_FINAL */ { "isfinal", sizeof("isfinal") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_INTERFACE */ { "isinterface", sizeof("isinterface") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_TRAIT */ { "istrait", sizeof("istrait") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_BUILTIN */ { "isbuiltin", sizeof("isbuiltin") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS */ { "is", sizeof("is") - 1, 1, pt_type_op_kinds(PT_OPARG_STRING) },
	/* PT_OP_IS_SUBCLASS_OF_CLASS */ { "issubclassofclass", sizeof("issubclassofclass") - 1, 1, pt_type_op_kinds(PT_OPARG_OBJECT) },
	/* PT_OP_GET_NAME */ { "getname", sizeof("getname") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_OPTIONAL */ { "isoptional", sizeof("isoptional") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_TYPE */ { "gettype", sizeof("gettype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_PASSED_BY_REFERENCE */ { "passedbyreference", sizeof("passedbyreference") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_VARIADIC */ { "isvariadic", sizeof("isvariadic") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_DEFAULT_VALUE */ { "getdefaultvalue", sizeof("getdefaultvalue") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_IS_PUBLIC */ { "ispublic", sizeof("ispublic") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_DO_NOT_RESOLVE_TEMPLATE_TYPE_MAP_TO_BOUNDS */ { "donotresolvetemplatetypemaptobounds", sizeof("donotresolvetemplatetypemaptobounds") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_FILE_NAME */ { "getfilename", sizeof("getfilename") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_PARENT_CLASS */ { "getparentclass", sizeof("getparentclass") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_OBJECT_TYPE */ { "getobjecttype", sizeof("getobjecttype") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_TEMPLATE_TYPE_MAP */ { "gettemplatetypemap", sizeof("gettemplatetypemap") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_GET_RESOLVED_PHP_DOC */ { "getresolvedphpdoc", sizeof("getresolvedphpdoc") - 1, 0, pt_type_op_kinds() },
	/* PT_OP_WITH_TYPES */ { "withtypes", sizeof("withtypes") - 1, 1, pt_type_op_kinds() },
	/* PT_OP_GET_KIND_MASK */ { "getkindmask", sizeof("getkindmask") - 1, 0, pt_type_op_kinds() },
};

pt_type_ops_slot pt_type_ops_table[PT_TYPE_OPS_TABLE_SIZE];

void pt_type_ops_attach(zend_class_entry *ce, const pt_type_ops *ops)
{
	size_t i = pt_type_ops_hash(ce);
	for (size_t probes = 0; probes < PT_TYPE_OPS_TABLE_SIZE; probes++) {
		pt_type_ops_slot &slot = pt_type_ops_table[i];
		if (slot.ce == NULL || slot.ce == ce) {
			slot.ce = ce;
			slot.ops = ops;
			return;
		}
		i = (i + 1) & (PT_TYPE_OPS_TABLE_SIZE - 1);
	}
	zend_error_noreturn(E_CORE_ERROR, "phpstan_turbo: the native ops table is full");
}

/* the name index: the ops in an open-addressed table, built on first use.
 * pt_type_call looks a name up on every call, and most of the names it is
 * given are not ops, so a lookup hashes a few characters and usually finds an
 * empty slot or the op at the first probe, without comparing names. */
static constexpr size_t PT_TYPE_OP_NAME_SLOTS = 256;
static int8_t pt_type_op_name_slots[PT_TYPE_OP_NAME_SLOTS];
static bool pt_type_op_names_built = false;

static inline size_t pt_type_op_name_hash(const char *lcname, size_t len)
{
	const unsigned char *s = (const unsigned char *) lcname;
	return (len * 0x9E37 ^ s[0] * 0x45 ^ s[len - 1] * 0x3B1 ^ s[len / 2] * 0x1F3 ^ s[(len * 3) / 4] * 0x29) & (PT_TYPE_OP_NAME_SLOTS - 1);
}

static void pt_type_op_names_build()
{
	static_assert(PT_OP_COUNT < PT_TYPE_OP_NAME_SLOTS / 2, "the name index needs free slots to end its probes");
	memset(pt_type_op_name_slots, -1, sizeof(pt_type_op_name_slots));
	for (int op = 0; op < PT_OP_COUNT; op++) {
		size_t i = pt_type_op_name_hash(pt_type_op_infos[op].lcname, pt_type_op_infos[op].len);
		while (pt_type_op_name_slots[i] >= 0) i = (i + 1) & (PT_TYPE_OP_NAME_SLOTS - 1);
		pt_type_op_name_slots[i] = (int8_t) op;
	}
	pt_type_op_names_built = true;
}

pt_type_op_id pt_type_op_of_name(const char *lcname, size_t len)
{
	if (UNEXPECTED(!pt_type_op_names_built)) {
		pt_type_op_names_build();
	}
	if (UNEXPECTED(len == 0)) return PT_OP_COUNT;
	for (size_t i = pt_type_op_name_hash(lcname, len);; i = (i + 1) & (PT_TYPE_OP_NAME_SLOTS - 1)) {
		int8_t op = pt_type_op_name_slots[i];
		if (op < 0) return PT_OP_COUNT;
		const pt_type_op_info &info = pt_type_op_infos[op];
		if (info.len == len && memcmp(lcname, info.lcname, len) == 0) return (pt_type_op_id) op;
	}
}
