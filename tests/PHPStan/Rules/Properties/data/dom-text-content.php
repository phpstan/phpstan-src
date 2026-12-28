<?php // lint >= 8.4

namespace DomTextContentAssign;

use Dom\Element;
use Dom\Text;

function assign(Element $element, Text $text, ?string $value): void
{
	$element->textContent = 'foo';
	$element->textContent = $value;
	$element->textContent = null;
	$text->textContent = null;
	$element->textContent = 1;
}
