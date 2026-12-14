<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ReflectionProvider;
use ShipMonk\PHPStan\DeadCode\Enum\AccessType;
use ShipMonk\PHPStan\DeadCode\Graph\ClassPropertyRef;
use ShipMonk\PHPStan\DeadCode\Graph\ClassPropertyUsage;
use ShipMonk\PHPStan\DeadCode\Graph\UsageOrigin;
use ShipMonk\PHPStan\DeadCode\Provider\MemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;
use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;

/**
 * Tells the dead code detector that JsonStreamer writes the public properties of a #[JsonStreamable] class, and of
 * the classes of the app that its property types reach, when it reads JSON into it. Follows the README's
 * "Serialization" section and walks the types as the detector's TemplateViewDataTraverser does.
 */
final readonly class JsonStreamerUsageProvider implements MemberUsageProvider
{
    public function __construct(private ReflectionProvider $reflectionProvider)
    {
    }

    public function getUsages(Node $node, Scope $scope): array
    {
        // @phpstan-ignore phpstanApi.instanceofAssumption (the detector's ReflectionBasedMemberUsageProvider makes the same check)
        if (!$node instanceof InClassNode) {
            return [];
        }
        $root = $node->getClassReflection();
        if ([] === $root->getNativeReflection()->getAttributes(JsonStreamable::class)) {
            return [];
        }

        $origin = UsageOrigin::createVirtual($this, VirtualUsageData::withNote("JsonStreamer writes it when it reads {$root->getName()}"));
        $usages = [];
        $visited = [];
        $queue = [$root->getName()];
        while (null !== $className = array_shift($queue)) {
            if (isset($visited[$className]) || !str_starts_with($className, 'App\\') || !$this->reflectionProvider->hasClass($className)) {
                continue;
            }
            $visited[$className] = true;
            $class = $this->reflectionProvider->getClass($className);
            foreach ($class->getNativeReflection()->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                $usages[] = new ClassPropertyUsage($origin, new ClassPropertyRef($className, $property->getName(), possibleDescendant: false), AccessType::WRITE);
                array_push($queue, ...$class->getNativeProperty($property->getName())->getReadableType()->getReferencedClasses());
            }
        }

        return $usages;
    }
}
