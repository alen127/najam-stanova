<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Attribute\AsTwigTest;
use Twig\Extension\ExtensionInterface;

/**
 * A reader learns what a class of App is from its name and its folder: Symfony's naming conventions for exceptions,
 * interfaces and abstract classes, a Twig extension ends with Extension, and the classes that JsonStreamer reads sit
 * in a Json folder beside their reader.
 *
 * @implements Rule<InClassNode>
 */
final readonly class ClassKindRule implements Rule
{
    private const array TWIG_ATTRIBUTES = [AsTwigFilter::class, AsTwigFunction::class, AsTwigTest::class];

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if (!str_starts_with($class->getName(), 'App\\') || $class->isAnonymous()) {
            return [];
        }
        $name = $class->getNativeReflection()->getShortName();
        $errors = [];

        $throwable = $class->implementsInterface(\Throwable::class);
        if ($throwable !== str_ends_with($name, 'Exception')) {
            $errors[] = self::error('app.exceptionName', $throwable
                ? \sprintf('%s is an exception, and its name does not end with Exception.', $class->getName())
                : \sprintf('%s ends with Exception, and it is not an exception.', $class->getName()),
                'Name an exception after what went wrong, with the suffix Exception, as UnreadableBodyException. Symfony\'s naming conventions: https://symfony.com/doc/current/contributing/code/standards.html#naming-conventions');
        }
        if ($class->isInterface() !== str_ends_with($name, 'Interface')) {
            $errors[] = self::error('app.interfaceName', $class->isInterface()
                ? \sprintf('%s is an interface, and its name does not end with Interface.', $class->getName())
                : \sprintf('%s ends with Interface, and it is not an interface.', $class->getName()),
                'Suffix an interface with Interface, as SourceAdapterInterface, and only an interface.');
        }
        $abstract = $class->isAbstract() && !$class->isInterface();
        if ($abstract !== str_starts_with($name, 'Abstract')) {
            $errors[] = self::error('app.abstractName', $abstract
                ? \sprintf('%s is abstract, and its name does not start with Abstract.', $class->getName())
                : \sprintf('%s starts with Abstract, and it is not an abstract class.', $class->getName()),
                'Prefix an abstract class with Abstract, and only an abstract class. Name a class that holds the JSON key "abstract" after what it holds, as CardLine.');
        }
        if ($this->isTwigExtension($class) && !str_ends_with($name, 'Extension')) {
            $errors[] = self::error('app.twigExtensionName', \sprintf('%s adds Twig filters, functions or tests, and its name does not end with Extension.', $class->getName()),
                'Name the class after what it adds, with the suffix Extension, as src/Twig/LabelExtension.php.');
        }

        return [...$errors, ...$this->jsonErrors($class)];
    }

    /**
     * A class that JsonStreamer reads, and every class of App that its properties hold, are in a Json namespace. So
     * a reader tells the shapes of a site's JSON from the services at a glance.
     *
     * @return list<IdentifierRuleError>
     */
    private function jsonErrors(ClassReflection $class): array
    {
        $inJson = str_contains($class->getName(), '\\Json\\');
        $streamable = [] !== $class->getNativeReflection()->getAttributes(JsonStreamable::class);
        if (!$inJson && !$streamable) {
            return [];
        }
        $tip = 'Move the class to the Json folder beside the class that reads it, as src/Source/Njuskalo/Json/ holds what NjuskaloAdapter reads.';
        if (!$inJson) {
            return [self::error('app.jsonNamespace', \sprintf('%s is #[JsonStreamable], and it is outside a Json namespace.', $class->getName()), $tip)];
        }
        $errors = [];
        foreach ($class->getNativeReflection()->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            foreach ($class->getNativeProperty($property->getName())->getReadableType()->getReferencedClasses() as $held) {
                if (str_starts_with($held, 'App\\') && !str_contains($held, '\\Json\\')) {
                    $errors[] = self::error('app.jsonNamespace', \sprintf('%s::$%s holds %s, which JsonStreamer reads too, and it is outside a Json namespace.', $class->getName(), $property->getName(), $held), $tip);
                }
            }
        }

        return $errors;
    }

    private function isTwigExtension(ClassReflection $class): bool
    {
        if ($class->implementsInterface(ExtensionInterface::class)) {
            return true;
        }
        foreach ($class->getNativeReflection()->getMethods() as $method) {
            foreach ($method->getAttributes() as $attribute) {
                if (\in_array($attribute->getName(), self::TWIG_ATTRIBUTES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function error(string $identifier, string $message, string $tip): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier($identifier)->tip($tip)->build();
    }
}
