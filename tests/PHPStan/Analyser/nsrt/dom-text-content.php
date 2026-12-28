<?php // lint >= 8.4

namespace DomTextContent;

use Dom\Attr;
use Dom\Document;
use Dom\DocumentFragment;
use Dom\DocumentType;
use Dom\Element;
use Dom\HTMLElement;
use Dom\Node;
use Dom\ProcessingInstruction;
use Dom\Text;
use Dom\XMLDocument;
use function PHPStan\Testing\assertType;

function neverNull(Element $element, HTMLElement $htmlElement, Attr $attr, Text $text, ProcessingInstruction $processingInstruction, DocumentFragment $fragment): void
{
	assertType('string', $element->textContent);
	assertType('string', $htmlElement->textContent);
	assertType('string', $attr->textContent);
	assertType('string', $text->textContent);
	assertType('string', $processingInstruction->textContent);
	assertType('string', $fragment->textContent);
}

function nullable(Node $node, Document $document, XMLDocument $xmlDocument, DocumentType $documentType): void
{
	assertType('string|null', $node->textContent);
	assertType('string|null', $document->textContent);
	assertType('string|null', $xmlDocument->textContent);
	assertType('string|null', $documentType->textContent);
	if ($node instanceof Element) {
		assertType('string', $node->textContent);
	}
}

function assign(Element $element, ?string $value): void
{
	$element->textContent = $value;
	assertType('string', $element->textContent);

	$element->textContent = null;
	assertType('string', $element->textContent);
}
