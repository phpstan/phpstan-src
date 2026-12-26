<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\PhpDoc\PhpDocInheritanceResolver;
use PHPStan\Rules\Comparison\ConstantConditionInTraitHelper;
use PHPStan\Rules\Comparison\ConstantConditionInTraitRule;
use PHPStan\Rules\Methods\ParentMethodHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPStan\Type\FileTypeMapper;

/**
 * @extends RuleTestCase<CompositeRule>
 */
class InvalidInheritDocTagRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		// @phpstan-ignore argument.type
		return new CompositeRule([
			new InvalidInheritDocTagRule(
				self::getContainer()->getByType(FileTypeMapper::class),
				self::getContainer()->getByType(PhpDocInheritanceResolver::class),
				self::getContainer()->getByType(ParentMethodHelper::class),
				self::createReflectionProvider(),
				self::getContainer()->getByType(ConstantConditionInTraitHelper::class),
			),
			new ConstantConditionInTraitRule(),
		]);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-inherit-doc-tag.php'], [
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\ChildWithBlockInheritDoc::methodWithoutPhpDoc() refers to a parent method that does not have a PHPDoc.',
				52,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\ClassWithoutParent::orphanedInheritDoc() refers to non-existent parent method.',
				73,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\ClassWithoutParent::orphanedBlockInheritDoc() refers to non-existent parent method.',
				81,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\ImplementsInterface::interfaceMethodWithoutPhpDoc() refers to a parent method that does not have a PHPDoc.',
				106,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\UsesTraitWithoutPhpDoc::traitMethodWithoutPhpDoc() refers to non-existent parent method.',
				216,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\UsesTraitWithPhpDoc::traitMethodWithPhpDoc() refers to non-existent parent method.',
				231,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\IssueExampleChild::f() refers to a parent method that does not have a PHPDoc.',
				254,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\ChildOfPrivateParentMethod::privateMethod() refers to non-existent parent method.',
				280,
			],
			[
				'PHPDoc tag @inheritdoc on method InvalidInheritDocTag\OrphanedInheritDocTrait::orphaned() refers to non-existent parent method.',
				293,
			],
		]);
	}

	public function testInTrait(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-inherit-doc-tag-in-trait.php'], [
			[
				'PHPDoc tag @inheritDoc on method InvalidInheritDocTagInTrait\NeverInherits::g() refers to non-existent parent method.',
				62,
			],
			[
				'PHPDoc tag @inheritDoc on method InvalidInheritDocTagInTrait\ParentWithoutPhpDocTrait::h() refers to a parent method that does not have a PHPDoc.',
				87,
			],
		]);
	}

	public function testInAliasedTrait(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-inherit-doc-tag-in-aliased-trait.php'], [
			[
				'PHPDoc tag @inheritDoc on method InvalidInheritDocTagInAliasedTrait\NeverInherits::getFoo() refers to non-existent parent method.',
				45,
			],
		]);
	}

	public function testNotInheritedPhpDoc(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-inherit-doc-tag-not-inherited-phpdoc.php'], []);
	}

	public function testAbstractTraitMethod(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-inherit-doc-tag-abstract-trait-method.php'], [
			[
				'PHPDoc tag @inheritDoc on method InvalidInheritDocTagAbstractTraitMethod\NoParent::f() refers to non-existent parent method.',
				24,
			],
			[
				'PHPDoc tag @inheritDoc on method InvalidInheritDocTagAbstractTraitMethod\ParentWithoutPhpDoc::f() refers to a parent method that does not have a PHPDoc.',
				39,
			],
		]);
	}

	public function testUnknownAncestor(): void
	{
		$this->analyse([__DIR__ . '/data/invalid-inherit-doc-tag-unknown-ancestor.php'], []);
	}

}
