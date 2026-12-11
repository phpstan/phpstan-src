<?php

namespace InterfaceExtendsMultiple;

interface GoodInterface
{

}

class BazClass
{

}

trait DolorTrait
{

}

interface ExtendsGoodAndClass extends GoodInterface, BazClass
{

}

interface ExtendsGoodAndTrait extends GoodInterface, DolorTrait
{

}

interface ExtendsGoodAndUnknown extends GoodInterface, UnknownInterface
{

}

interface ExtendsClassAndTrait extends BazClass, DolorTrait
{

}
