<?php declare(strict_types = 1);

namespace SideEffectsHeaders;

use function PHPStan\Testing\assertType;

class Foo
{

	/** they write only the response headers */
	public function headerWritesKeepOtherGlobalState(string $case, string $file): void
	{
		if (!isset($_POST['token']) || !is_string($_POST['token'])) {
			return;
		}
		if (ini_get('x') === false) {
			return;
		}
		if (!is_file($file)) {
			return;
		}
		if (function_exists('my_polyfill')) {
			return;
		}

		if ($case === 'header') {
			header('X-Frame-Options: DENY');
		} elseif ($case === 'header_remove') {
			header_remove('X-Powered-By');
		} elseif ($case === 'setcookie') {
			setcookie('seen', '1');
		} elseif ($case === 'setrawcookie') {
			setrawcookie('seen', '1');
		} else {
			http_response_code(405);
		}

		assertType('string', $_POST['token']);
		assertType('string', ini_get('x'));
		assertType('true', is_file($file));
		assertType('false', function_exists('my_polyfill'));
	}

	public function headerWritesForgetHeaderReads(): void
	{
		if (headers_list() === []) {
			assertType('array{}', headers_list());
			header('X-Frame-Options: DENY');
			assertType('list<non-empty-string>', headers_list());
		}
		if (headers_list() === []) {
			header_remove('X-Powered-By');
			assertType('list<non-empty-string>', headers_list());
		}
		if (headers_list() === []) {
			setcookie('seen', '1');
			assertType('list<non-empty-string>', headers_list());
		}
		if (headers_list() === []) {
			setrawcookie('seen', '1');
			assertType('list<non-empty-string>', headers_list());
		}
		if (headers_list() === []) {
			http_response_code(404);
			assertType('list<non-empty-string>', headers_list());
		}
		if (headers_list() === []) {
			session_start();
			assertType('list<non-empty-string>', headers_list());
		}
		if (headers_list() === []) {
			session_regenerate_id();
			assertType('list<non-empty-string>', headers_list());
		}

		if (http_response_code() === 200) {
			assertType('200', http_response_code());
			header('HTTP/1.1 404 Not Found');
			assertType('bool|int', http_response_code());
		}
		if (http_response_code() === 200) {
			header('Location: /elsewhere');
			assertType('bool|int', http_response_code());
		}
		if (http_response_code() === 200) {
			http_response_code(500);
			assertType('bool|int', http_response_code());
		}
	}

	public function headerWritesForgetApacheResponseHeaders(): void
	{
		if (apache_response_headers() === []) {
			assertType('array{}', apache_response_headers());
			header('X-Frame-Options: DENY');
			assertType('array', apache_response_headers());
		}
	}

}
