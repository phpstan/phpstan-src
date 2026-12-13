<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<NewStaticInAbstractClassStaticMethodRule>
 */
class NewStaticInAbstractClassStaticMethodRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(NewStaticInAbstractClassStaticMethodRule::class);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/new-static-in-abstract-class-static-method.php'], [
			[
				'Unsafe usage of new static() in abstract class NewStaticInAbstractClassStaticMethod\Bar in static method staticDoFoo().',
				30,
				'Direct call to NewStaticInAbstractClassStaticMethod\Bar::staticDoFoo() would crash because an abstract class cannot be instantiated. If the method is only called on concrete subclasses, tag it with @phpstan-call-on-concrete-class.',
			],
		]);
	}

	public function testCallOnConcreteClass(): void
	{
		$this->analyse([__DIR__ . '/../Methods/data/call-on-concrete-class.php'], [
			[
				'Unsafe usage of new static() in abstract class CallOnConcreteClass\\Factory in static method untagged().',
				16,
				'Direct call to CallOnConcreteClass\\Factory::untagged() would crash because an abstract class cannot be instantiated. If the method is only called on concrete subclasses, tag it with @phpstan-call-on-concrete-class.',
			],
			[
				'Unsafe call to static method CallOnConcreteClass\\Factory::make() in abstract class CallOnConcreteClass\\Factory in static method fromInside().',
				21,
				'Direct call to CallOnConcreteClass\\Factory::fromInside() would crash because CallOnConcreteClass\\Factory::make() is tagged @phpstan-call-on-concrete-class. If fromInside() is only called on concrete subclasses, tag it too.',
			],
			[
				'Unsafe call to static method CallOnConcreteClass\\Factory::make() in abstract class CallOnConcreteClass\\Factory in static method fromInside().',
				22,
				'Direct call to CallOnConcreteClass\\Factory::fromInside() would crash because CallOnConcreteClass\\Factory::make() is tagged @phpstan-call-on-concrete-class. If fromInside() is only called on concrete subclasses, tag it too.',
			],
			[
				'Unsafe call to static method CallOnConcreteClass\\Factory::make() in abstract class CallOnConcreteClass\\Forwarding in static method viaParent().',
				92,
				'Direct call to CallOnConcreteClass\\Forwarding::viaParent() would crash because CallOnConcreteClass\\Factory::make() is tagged @phpstan-call-on-concrete-class. If viaParent() is only called on concrete subclasses, tag it too.',
			],
			[
				'Unsafe call to static method CallOnConcreteClass\\Factory::make() in abstract class CallOnConcreteClass\\Forwarding in static method firstClassCallable().',
				102,
				'Direct call to CallOnConcreteClass\\Forwarding::firstClassCallable() would crash because CallOnConcreteClass\\Factory::make() is tagged @phpstan-call-on-concrete-class. If firstClassCallable() is only called on concrete subclasses, tag it too.',
			],
			[
				'Unsafe usage of new static() in abstract class CallOnConcreteClass\\UntaggedOverride in static method make().',
				136,
				'Direct call to CallOnConcreteClass\\UntaggedOverride::make() would crash because an abstract class cannot be instantiated. If the method is only called on concrete subclasses, tag it with @phpstan-call-on-concrete-class.',
			],
		]);
	}

}
