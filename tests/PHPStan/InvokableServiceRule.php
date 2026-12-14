<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A class of src/ with a public __invoke() is called like a function, and its name becomes a verb. Symfony calls
 * __invoke() of the classes below, so they keep it.
 *
 * @implements Rule<InClassNode>
 */
final readonly class InvokableServiceRule implements Rule
{
    private const array INVOKED_BY_SYMFONY = [AsCommand::class, AsController::class, AsEventListener::class, AsMessageHandler::class];

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $native = $class->getNativeReflection();
        if (!str_starts_with($class->getName(), 'App\\') || str_starts_with($class->getName(), 'App\\Tests\\')
            || !$native->hasMethod('__invoke') || !$native->getMethod('__invoke')->isPublic()
            || \in_array(AbstractController::class, $class->getParentClassesNames(), true)) {
            return [];
        }
        foreach ($native->getAttributes() as $attribute) {
            if (\in_array($attribute->getName(), self::INVOKED_BY_SYMFONY, true)) {
                return [];
            }
        }

        return [
            RuleErrorBuilder::message(\sprintf('%s has a public __invoke(), so its callers call it like a function.', $class->getName()))
                ->identifier('app.invokable')
                ->tip('Name the class after what it is and give it a method named after what it does, as ResponseParser::parse() does. Only a console command, a controller, a message handler or an event listener has a public __invoke().')
                ->build(),
        ];
    }
}
