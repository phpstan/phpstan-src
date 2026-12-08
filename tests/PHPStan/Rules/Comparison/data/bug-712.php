<?php

namespace Bug712;

class Result {
	public ?bool $is_email_valid = null;
}

function doFoo(string $response, Result $result):void {
	switch(strtolower($response)) {
		case 'valid': $result->is_email_valid = true; break;
		case 'invalid': $result->is_email_valid = false; break;
		case 'disposable': $result->is_email_valid = false; break;
		case 'catchall': $result->is_email_valid = false; break;
		case 'unknown': $result->is_email_valid = false; break;
		case 'catchall': $result->is_email_valid = true; break;
		case 'unknown': $result->is_email_valid = true; break;
	}
}
