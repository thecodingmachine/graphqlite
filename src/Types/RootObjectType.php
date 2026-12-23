<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Types;

use Closure;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Introspection;

use function array_replace;
use function in_array;

/**
 * The Query, Mutation or Subscription type, which builds only the fields a request uses
 *
 * webonyx's own lazy fields (a callable per name) don't fit: they need the final field names up front and cannot
 * resolve to "no such field", while a field middleware may rename or hide a field. Here a field that isn't found by
 * name falls back to the `fields` callable of the config, which builds the complete list.
 *
 * @internal
 *
 * @phpstan-import-type ObjectConfig from ObjectType
 */
final class RootObjectType extends ObjectType
{
    /** Resolved by webonyx itself, but still looked up here by its validation rules. */
    private const META_FIELDS = [
        Introspection::SCHEMA_FIELD_NAME,
        Introspection::TYPE_FIELD_NAME,
        Introspection::TYPE_NAME_FIELD_NAME,
    ];

    /** @var array<string, FieldDefinition> */
    private array $foundFields = [];

    /** Whether the complete list has been built. */
    private bool $isComplete = false;

    /**
     * @param ObjectConfig $config
     * @param Closure(string): (FieldDefinition|null) $findField Returns null when only the complete list can tell.
     */
    public function __construct(array $config, private readonly Closure $findField)
    {
        parent::__construct($config);
    }

    public function findField(string $name): FieldDefinition|null
    {
        if (! $this->isComplete && in_array($name, self::META_FIELDS, true)) {
            return null;
        }

        $field = $this->foundFields[$name] ?? ($this->isComplete ? null : ($this->findField)($name));
        if ($field !== null) {
            return $this->foundFields[$name] = $field;
        }

        $field = parent::findField($name);
        $this->isComplete = true;

        return $field;
    }

    public function hasField(string $name): bool
    {
        return $this->findField($name) !== null;
    }

    /** @return array<string, FieldDefinition> */
    public function getFields(): array
    {
        $fields = parent::getFields();
        $this->isComplete = true;

        // Keep the instances already handed out.
        return array_replace($fields, $this->foundFields);
    }
}
