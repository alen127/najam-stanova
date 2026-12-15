<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * The entities store dates as UTC. Without a type, Doctrine binds a date as datetime_immutable and formats it in the
 * zone of the date, so a clock outside UTC shifts the comparison (fixed in 2fbe901).
 *
 * @implements Rule<MethodCall>
 */
final readonly class UtcParameterRule implements Rule
{
    private const array QUERIES = [QueryBuilder::class, AbstractQuery::class, DbalQueryBuilder::class];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || 'setparameter' !== $node->name->toLowerString()) {
            return [];
        }
        $args = $node->getArgs();
        if (\count($args) < 2 || isset($args[2]) || !$this->isQuery($scope->getType($node->var))
            || !(new ObjectType(\DateTimeInterface::class))->isSuperTypeOf($scope->getType($args[1]->value))->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message('setParameter() binds a date without a type, so Doctrine formats it in the zone of the date instead of UTC.')
                ->identifier('app.utc')
                ->line($node->name->getStartLine())
                ->tip('Pass Types::DATETIME_UTC_IMMUTABLE as the third argument, the type of the date columns: setParameter(\'since\', $since, Types::DATETIME_UTC_IMMUTABLE).')
                ->build(),
        ];
    }

    private function isQuery(Type $type): bool
    {
        foreach (self::QUERIES as $class) {
            if (!(new ObjectType($class))->isSuperTypeOf($type)->no()) {
                return true;
            }
        }

        return false;
    }
}
