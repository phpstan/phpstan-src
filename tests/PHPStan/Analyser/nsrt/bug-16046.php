<?php

namespace Bug16046;

use DOMNode;
use SimpleXMLElement;
use function PHPStan\Testing\assertType;

class MyXml extends SimpleXMLElement
{
}

function testLoadString(string $xml, string $className): void
{
	assertType('SimpleXMLElement|false', simplexml_load_string($xml));
	assertType('SimpleXMLElement|false', simplexml_load_string($xml, SimpleXMLElement::class));
	assertType('Bug16046\MyXml|false', simplexml_load_string($xml, MyXml::class));
	assertType('SimpleXMLElement|false', simplexml_load_string($xml, $className));
	assertType('SimpleXMLElement|false', simplexml_load_string($xml, null));
}

function testLoadFile(string $filename, string $className): void
{
	assertType('SimpleXMLElement|false', simplexml_load_file($filename));
	assertType('SimpleXMLElement|false', simplexml_load_file($filename, SimpleXMLElement::class));
	assertType('Bug16046\MyXml|false', simplexml_load_file($filename, MyXml::class));
	assertType('SimpleXMLElement|false', simplexml_load_file($filename, $className));
	assertType('SimpleXMLElement|false', simplexml_load_file($filename, null));
}

function testImportDom(DOMNode $node, string $className): void
{
	assertType('SimpleXMLElement|null', simplexml_import_dom($node));
	assertType('SimpleXMLElement|null', simplexml_import_dom($node, SimpleXMLElement::class));
	assertType('Bug16046\MyXml|null', simplexml_import_dom($node, MyXml::class));
	assertType('SimpleXMLElement|null', simplexml_import_dom($node, $className));
	assertType('SimpleXMLElement|null', simplexml_import_dom($node, null));
}
