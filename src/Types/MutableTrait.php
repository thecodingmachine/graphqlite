<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Types;

use Exception;
use GraphQL\Error\InvariantViolation;
use GraphQL\Type\Definition\FieldDefinition;
use RuntimeException;

use function array_keys;
use function array_merge;
use function array_unique;
use function assert;

trait MutableTrait
{
    private string|null $status = null;

    /** @var array<int,callable> */
    private array $fieldsCallables = [];

    /**
     * The fields added through addFields(), kept apart from the config fields webonyx holds in its own `$fields`
     *
     * @var array<string,FieldDefinition>|null
     */
    private array|null $addedFields = null;
    /** @var class-string<object>|null */
    private string|null $className  = null;

    public function freeze(): void
    {
        $this->status = self::STATUS_FROZEN;
    }

    public function getStatus(): string
    {
        assert($this->status !== null);
        return $this->status;
    }

    public function addFields(callable $fields): void
    {
        if ($this->status !== MutableInterface::STATUS_PENDING) {
            throw new RuntimeException('Tried to add fields to a frozen MutableObjectType.');
        }
        $this->fieldsCallables[] = $fields;
    }

    /**
     * @param string $name
     *
     * @throws Exception
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint
     */
    public function getField(string $name): FieldDefinition
    {
        $this->initializeAddedFields();

        return $this->addedFields[$name] ?? parent::getField($name);
    }

    public function findField(string $name): FieldDefinition|null
    {
        $this->initializeAddedFields();

        return $this->addedFields[$name] ?? parent::findField($name);
    }

    public function hasField(string $name): bool
    {
        $this->initializeAddedFields();

        return isset($this->addedFields[$name]) || parent::hasField($name);
    }

    /**
     * @return array<string,FieldDefinition>
     *
     * @throws InvariantViolation
     */
    public function getFields(): array
    {
        $this->initializeAddedFields();
        assert($this->addedFields !== null);
        return array_merge(parent::getFields(), $this->addedFields);
    }

    /** @return array<int,string> */
    public function getFieldNames(): array
    {
        $this->initializeAddedFields();
        assert($this->addedFields !== null);

        return array_unique([...parent::getFieldNames(), ...array_keys($this->addedFields)]);
    }

    /**
     * Returns the PHP class mapping this GraphQL type (if any)
     *
     * @return class-string<object>|null
     */
    public function getMappedClassName(): string|null
    {
        return $this->className;
    }

    /**
     * Sets the PHP class of a type that was built without one
     *
     * @internal
     *
     * @param class-string<object> $className
     */
    public function setMappedClassName(string $className): void
    {
        $this->className ??= $className;
    }

    private function initializeAddedFields(): void
    {
        if ($this->status === MutableInterface::STATUS_PENDING) {
            throw new RuntimeException(
                'You must freeze() the MutableObjectType, ' . $this->className . ', before fetching its fields.',
            );
        }

        if (isset($this->addedFields)) {
            return;
        }

        $this->addedFields = [];
        foreach ($this->fieldsCallables as $fieldsCallable) {
            /** @var FieldDefinition[] $newFields */
            $newFields = FieldDefinition::defineFieldMap($this, $fieldsCallable());
            $this->addedFields +=  $newFields;
        }

        if (empty($this->addedFields) && empty(parent::getFieldNames())) {
            throw NoFieldsException::create($this->name);
        }
    }
}
