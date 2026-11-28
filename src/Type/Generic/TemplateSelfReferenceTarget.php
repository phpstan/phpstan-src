<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

/**
 * The template that TemplateSelfReferenceTypes in its own bound refer to. It is set
 * once the template is created, after its bound has been resolved.
 */
final class TemplateSelfReferenceTarget
{

	private ?TemplateType $template = null;

	private ?TemplateType $argumentTemplate = null;

	private TemplateSelfReferenceType $reference;

	private ?TemplateSelfReferenceType $argumentReference = null;

	/**
	 * @param non-empty-string $name
	 */
	public function __construct(
		private TemplateTypeScope $scope,
		private string $name,
		private TemplateTypeVariance $variance,
	)
	{
		$this->reference = new TemplateSelfReferenceType($this, $scope, $name, $variance, new TemplateTypeParameterStrategy());
	}

	public function getReference(): TemplateSelfReferenceType
	{
		return $this->reference;
	}

	/**
	 * One instance, so that the argument template's bound refers back to the same object.
	 */
	public function getArgumentReference(): TemplateSelfReferenceType
	{
		return $this->argumentReference ??= new TemplateSelfReferenceType($this, $this->scope, $this->name, $this->variance, new TemplateTypeArgumentStrategy());
	}

	public function setTemplate(TemplateType $template): void
	{
		$this->template = $template;
		$this->argumentTemplate = null;
	}

	/**
	 * Null while the template's bound is being resolved.
	 */
	public function getTemplate(): ?TemplateType
	{
		return $this->template;
	}

	public function getArgumentTemplate(): ?TemplateType
	{
		if ($this->template === null) {
			return null;
		}

		return $this->argumentTemplate ??= $this->template->toArgument();
	}

}
