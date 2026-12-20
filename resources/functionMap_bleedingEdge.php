<?php // phpcs:ignoreFile

return [
	'new' => [
		'php_uname' => ['string', 'mode='=>'"a"|"s"|"n"|"r"|"v"|"m"'],
		'debug_backtrace' => ['list<array{function:string,line?:int,file?:string,class?:class-string,type?:\'::\'|\'->\',args?:list<__recursive<scalar|object|resource|null|array<array-key, __recursion>>>,object?:object}>', 'options='=>'int|bool', 'limit='=>'int'],
	],
	'old' => [
		'php_uname' => ['string', 'mode='=>'string'],
		'debug_backtrace' => ['list<array{function:string,line?:int,file?:string,class?:class-string,type?:\'::\'|\'->\',args?:list<mixed>,object?:object}>', 'options='=>'int|bool', 'limit='=>'int'],
	],
];
