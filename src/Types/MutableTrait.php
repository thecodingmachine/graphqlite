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

    /** @var array<string,FieldDefinition>|null */
    private array|null $mutableFields = null;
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
        $this->initializeMutableFields();

        return $this->mutableFields[$name] ?? parent::getField($name);
    }

    public function findField(string $name): FieldDefinition|null
    {
        $this->initializeMutableFields();

        return $this->mutableFields[$name] ?? parent::findField($name);
    }

    public function hasField(string $name): bool
    {
        $this->initializeMutableFields();

        return isset($this->mutableFields[$name]) || parent::hasField($name);
    }

    /**
     * @return array<string,FieldDefinition>
     *
     * @throws InvariantViolation
     */
    public function getFields(): array
    {
        $this->initializeMutableFields();
        assert($this->mutableFields !== null);
        return array_merge(parent::getFields(), $this->mutableFields);
    }

    /** @return array<int,string> */
    public function getFieldNames(): array
    {
        $this->initializeMutableFields();
        assert($this->mutableFields !== null);

        return array_unique([...parent::getFieldNames(), ...array_keys($this->mutableFields)]);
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

    private function initializeMutableFields(): void
    {
        if ($this->status === MutableInterface::STATUS_PENDING) {
            throw new RuntimeException(
                'You must freeze() the MutableObjectType, ' . $this->className . ', before fetching its fields.',
            );
        }

        if (isset($this->mutableFields)) {
            return;
        }

        $this->mutableFields = [];
        foreach ($this->fieldsCallables as $fieldsCallable) {
            /** @var FieldDefinition[] $newFields */
            $newFields = FieldDefinition::defineFieldMap($this, $fieldsCallable());
            $this->mutableFields +=  $newFields;
        }

        if (empty($this->mutableFields) && empty(parent::getFieldNames())) {
            throw NoFieldsException::create($this->name);
        }
    }
}
