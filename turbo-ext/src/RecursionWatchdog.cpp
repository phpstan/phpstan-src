/*
 * RecursionWatchdog — stops a PHP recursion that does not end before it
 * exhausts the memory limit.
 *
 * A PHP function calling a PHP function keeps its frame on the VM stack,
 * which the engine allocates from the heap: a recursion that does not end,
 * like walking the values of a recursive type until they are not arrays,
 * never reaches PHP's C stack limit and ends in the fatal "Allowed memory
 * size exhausted", which no catch block sees and which names no file.
 *
 * A thread wakes every PT_RECURSION_WATCHDOG_TICK_NS and raises
 * EG(vm_interrupt), which the VM checks when it enters a function, jumps
 * back in a loop or returns from an internal one, and then calls
 * zend_interrupt_function on the PHP thread, the way the engine runs pcntl's
 * asynchronous signal handlers. The thread touches nothing else of the
 * engine: it stores to the atomic flag of the PHP thread, whose address it
 * was given, and the PHP thread does all the work. The handler counts the
 * frames of the current call; past the limit it throws the configured Error
 * subclass, which unwinds the recursion like any exception.
 *
 * The exception is created with no current frame, so the engine does not
 * collect a trace of every frame (a few hundred megabytes for a million
 * frames); its trace is the innermost and the outermost frames instead,
 * which hold the repeating calls and where the analysis entered them.
 *
 * The thread does not survive pcntl_fork(): a pthread_atfork() child hook
 * starts it again in every forked worker.
 */

#define PHPSTANTURBO_ABI_IMPL
#include "support.h"
#include "RecursionWatchdog.h"

#include "reg.h"
#include "Engine.h"
#include "zend_builtin_functions.h"
#include "zend_exceptions.h"

#ifndef PHP_WIN32
#include <pthread.h>
#include <time.h>

#include <atomic>
#endif

/* how often the frames are counted: a runaway recursion grows by about
 * 1.5 million frames a second, about 800 MB, so it is stopped well below
 * the limit plus 15 000 frames */
#define PT_RECURSION_WATCHDOG_TICK_NS 10000000L
/* the frames of the trace of the exception: the innermost ones hold the
 * repeating calls, the outermost ones where the analysis entered them */
#define PT_RECURSION_WATCHDOG_TRACE_TOP_LIMIT 60
#define PT_RECURSION_WATCHDOG_TRACE_BOTTOM_LIMIT 40
/* A stack deeper than a tenth of the frame limit, or nested in this many
 * fresh C stack segments (Engine.h), stops growing once it uses half of the
 * memory limit: a recursion that allocates on every level, or runs in the
 * native code where it grows few PHP frames, would exhaust it before
 * reaching the frame limit. */
#define PT_RECURSION_WATCHDOG_DEEP_DIVISOR 10
#define PT_RECURSION_WATCHDOG_DEEP_SEGMENTS_LIMIT 4
#define PT_RECURSION_WATCHDOG_MEMORY_SHARE_DIVISOR 2

#ifndef PHP_WIN32

namespace {

zend_class_entry *pt_rw_exception_class = nullptr;
zend_long pt_rw_frame_limit = 0;
void (*pt_rw_previous_interrupt)(zend_execute_data *executeData) = nullptr;
bool pt_rw_interrupt_installed = false;

/* the PHP thread's EG(vm_interrupt), taken on the PHP thread: in a ZTS
 * build EG() is thread-local and would name another one on the ticker */
zend_atomic_bool *pt_rw_vm_interrupt = nullptr;
std::atomic<bool> pt_rw_tick{false};
std::atomic<bool> pt_rw_running{false};
pthread_t pt_rw_thread;
bool pt_rw_atfork_installed = false;

void *tickLoop(void *)
{
	struct timespec interval = { 0, PT_RECURSION_WATCHDOG_TICK_NS };
	while (pt_rw_running.load(std::memory_order_relaxed)) {
		nanosleep(&interval, NULL);
		pt_rw_tick.store(true, std::memory_order_relaxed);
		zend_atomic_bool_store(pt_rw_vm_interrupt, true);
	}
	return NULL;
}

void startThread()
{
	pt_rw_running.store(true, std::memory_order_relaxed);
	if (pthread_create(&pt_rw_thread, NULL, tickLoop, NULL) != 0) {
		/* no watchdog, the analysis runs as without the extension */
		pt_rw_running.store(false, std::memory_order_relaxed);
	}
}

/* in a forked child only the forking thread exists */
void atforkChild()
{
	if (!pt_rw_running.load(std::memory_order_relaxed)) return;
	startThread();
}

/* the frame `steps` frames out of `frame` */
zend_execute_data *frameOut(zend_execute_data *frame, zend_long steps)
{
	for (zend_long i = 0; i < steps && frame != NULL; i++) {
		frame = frame->prev_execute_data;
	}
	return frame;
}

/* the trace from `from` outwards, at most `limit` frames (0 = all) */
void traceFrom(zend_execute_data *from, int limit, zval *out)
{
	zend_execute_data *current = EG(current_execute_data);
	EG(current_execute_data) = from;
	zend_fetch_debug_backtrace(out, 0, DEBUG_BACKTRACE_IGNORE_ARGS, limit);
	EG(current_execute_data) = current;
}

/* the innermost and the outermost frames, and how many lie between them */
void appendShortTrace(zend_execute_data *top, zend_long frames, zval *trace)
{
	traceFrom(top, PT_RECURSION_WATCHDOG_TRACE_TOP_LIMIT, trace);
	zval omitted;
	array_init(&omitted);
	add_assoc_str(&omitted, "function", zend_strpprintf(0, "{" ZEND_LONG_FMT " frames omitted}", frames - PT_RECURSION_WATCHDOG_TRACE_TOP_LIMIT - PT_RECURSION_WATCHDOG_TRACE_BOTTOM_LIMIT));
	add_next_index_zval(trace, &omitted);
	zval bottom;
	traceFrom(frameOut(top, frames - PT_RECURSION_WATCHDOG_TRACE_BOTTOM_LIMIT), 0, &bottom);
	zval *entry;
	ZEND_HASH_FOREACH_VAL(Z_ARRVAL(bottom), entry) {
		Z_TRY_ADDREF_P(entry);
		add_next_index_zval(trace, entry);
	} ZEND_HASH_FOREACH_END();
	zval_ptr_dtor(&bottom);
}

void throwRunaway(zend_execute_data *top, zend_long frames, uint32_t segments)
{
	zval trace;
	if (frames <= PT_RECURSION_WATCHDOG_TRACE_TOP_LIMIT + PT_RECURSION_WATCHDOG_TRACE_BOTTOM_LIMIT) {
		traceFrom(top, 0, &trace);
	} else {
		appendShortTrace(top, frames, &trace);
	}

	/* no current frame: the engine collects no trace of its own */
	zval exception;
	EG(current_execute_data) = NULL;
	object_init_ex(&exception, pt_rw_exception_class);
	EG(current_execute_data) = top;

	zend_object *object = Z_OBJ(exception);
	zend_string *message = segments > 0
		? zend_strpprintf(0, "Infinite recursion: the call stack grew to " ZEND_LONG_FMT " frames and %u native stack segments of %zu MB.", frames, segments, PT_ENGINE_FRESH_STACK_SIZE_LIMIT / 1024 / 1024)
		: zend_strpprintf(0, "Infinite recursion: the call stack grew to " ZEND_LONG_FMT " frames.", frames);
	zend_update_property_str(zend_ce_error, object, ZEND_STRL("message"), message);
	zend_string_release(message);
	zend_string *file = zend_get_executed_filename_ex();
	if (file != NULL) {
		zend_update_property_str(zend_ce_error, object, ZEND_STRL("file"), file);
	}
	zend_update_property_long(zend_ce_error, object, ZEND_STRL("line"), zend_get_executed_lineno());
	zend_update_property(zend_ce_error, object, ZEND_STRL("trace"), &trace);
	zval_ptr_dtor(&trace);

	zend_throw_exception_object(&exception);
}

/* whether the memory the request uses is past the share of its limit at
 * which a deep stack is taken for one that does not stop growing */
bool memoryNearLimit()
{
	zend_long limit = PG(memory_limit);
	return limit > 0 && (zend_long) zend_memory_usage(false) > limit / PT_RECURSION_WATCHDOG_MEMORY_SHARE_DIVISOR;
}

void check()
{
	zend_execute_data *top = EG(current_execute_data);
	zend_long frames = 0;
	for (zend_execute_data *frame = top; frame != NULL; frame = frame->prev_execute_data) {
		frames++;
	}
	uint32_t segments = pt_engine_fresh_stack_depth();
	bool deep = frames > pt_rw_frame_limit / PT_RECURSION_WATCHDOG_DEEP_DIVISOR || segments >= PT_RECURSION_WATCHDOG_DEEP_SEGMENTS_LIMIT;
	if (frames <= pt_rw_frame_limit && !(deep && memoryNearLimit())) return;

	throwRunaway(top, frames, segments);
}

void interrupt(zend_execute_data *executeData)
{
	if (pt_rw_previous_interrupt != NULL) {
		pt_rw_previous_interrupt(executeData);
	}
	if (!pt_rw_tick.exchange(false, std::memory_order_relaxed)) return;
	if (EG(exception) != NULL || pt_rw_exception_class == nullptr) return;

	check();
}

} // namespace

#endif

void ZEND_FASTCALL pt_recursion_watchdog_watch(INTERNAL_FUNCTION_PARAMETERS)
{
	zend_string *className;
	zend_long frameLimit;
	if (!zp::parse<zp::Str, zp::Long>(execute_data, className, frameLimit)) RETURN_THROWS();

	zend_class_entry *ce = zend_lookup_class(className);
	if (ce == NULL || !instanceof_function(ce, zend_ce_error)) {
		zend_throw_error(NULL, "phpstan_turbo: %s is not a subclass of Error", ZSTR_VAL(className));
		RETURN_THROWS();
	}
	if (frameLimit <= PT_RECURSION_WATCHDOG_TRACE_TOP_LIMIT + PT_RECURSION_WATCHDOG_TRACE_BOTTOM_LIMIT) {
		zend_argument_value_error(2, "must be greater than %d", PT_RECURSION_WATCHDOG_TRACE_TOP_LIMIT + PT_RECURSION_WATCHDOG_TRACE_BOTTOM_LIMIT);
		RETURN_THROWS();
	}

#ifndef PHP_WIN32
	pt_rw_exception_class = ce;
	pt_rw_frame_limit = frameLimit;
	if (!pt_rw_interrupt_installed) {
		pt_rw_previous_interrupt = zend_interrupt_function;
		zend_interrupt_function = interrupt;
		pt_rw_interrupt_installed = true;
	}
	if (!pt_rw_atfork_installed) {
		pthread_atfork(NULL, NULL, atforkChild);
		pt_rw_atfork_installed = true;
	}
	pt_rw_vm_interrupt = &EG(vm_interrupt);
	if (!pt_rw_running.load(std::memory_order_relaxed)) {
		startThread();
	}
#endif
}

void pt_recursion_watchdog_rshutdown()
{
#ifndef PHP_WIN32
	if (pt_rw_running.exchange(false, std::memory_order_relaxed)) {
		pthread_join(pt_rw_thread, NULL);
	}
	if (pt_rw_interrupt_installed && zend_interrupt_function == interrupt) {
		zend_interrupt_function = pt_rw_previous_interrupt;
		pt_rw_interrupt_installed = false;
	}
	pt_rw_exception_class = nullptr;
#endif
}
