<?php declare(strict_types = 1);

namespace AttributeServicesFixtures\ExtensionInterfaces;

use PHPStan\DependencyInjection\AutowiredService;

#[AutowiredService(as: AttributeMappedExtension::class)]
final class AttributeMappedServiceAsInterface implements AttributeMappedExtension
{

}
