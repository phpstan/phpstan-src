/*
 * RecursionWatchdog — stops a PHP recursion that does not end before it
 * exhausts the memory limit (RecursionWatchdog.cpp). Version-specific: it
 * walks the engine's call frames and sets the members of an Error.
 */

#ifndef PHPSTANTURBO_RECURSION_WATCHDOG_H
#define PHPSTANTURBO_RECURSION_WATCHDOG_H

#include "php.h"

/* PHPStanTurbo\Runtime::watchRecursion(string $exceptionClass, int $frameLimit) */
void ZEND_FASTCALL pt_recursion_watchdog_watch(INTERNAL_FUNCTION_PARAMETERS);

/* stops the watchdog: the class it throws ends with the request */
void pt_recursion_watchdog_rshutdown();

#endif
