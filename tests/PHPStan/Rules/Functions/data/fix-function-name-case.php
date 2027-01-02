<?php

namespace FixFunctionNameCase;

use FixFunctionNameCase\Sub as SubAlias;
use FIXFUNCTIONNAMECASE\sub as WrongCaseAlias;
use function FixFunctionNameCase\Sub\SUBFUNCTION as aliasedFunction;

foobar();
STRLEN('foo');
\StrLen('foo');
\fixfunctionnamecase\foobar();
namespace\foobar();
sub\subfunction();
namespace\SUB\subFunction();
SubAlias\subfunction();
SUBALIAS\subfunction();
WrongCaseAlias\subFunction();
aliasedFunction();
/* before */ foobar /* after */ ();
foobar(strLen(
	'foo', // comment
));

fooBar();
\strlen('foo');
