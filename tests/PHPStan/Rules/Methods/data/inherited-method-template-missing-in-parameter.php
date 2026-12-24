<?php declare(strict_types = 1);

namespace InheritedMethodTemplateMissingInParameter;

interface Contract
{

	/**
	 * @template T
	 * @return T
	 */
	public function retOnly();

}

class Inherited implements Contract
{

	public function retOnly()
	{
		return null;
	}

}
