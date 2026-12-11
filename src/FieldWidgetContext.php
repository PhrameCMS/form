<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Form\Exception\FormException;

/**
 * Immutable field metadata context passed to {@see \PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface::supportsContext()}.
 *
 * Contains only metadata available identically during schema mapping (before widget
 * selection), submission coercion, and form view formatting so all three phases
 * deterministically resolve the same widget.
 */
final readonly class FieldWidgetContext
{
    public const string SCOPE_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    /**
     * @param list<string> $targetBundles
     * @param list<string> $enumOptions
     *
     * @throws FormException
     */
    public function __construct(
        public string $fieldName,
        public string $fieldType,
        public bool $multiple = false,
        public int $cardinality = 1,
        public ?string $schemaType = null,
        public ?string $targetEntityType = null,
        public array $targetBundles = [],
        public array $enumOptions = [],
        public ?string $pattern = null,
        public bool $required = false,
        public ?string $textFormat = null,
        public ?string $scope = null,
    ) {
        if (trim($fieldName) === '') {
            throw new FormException('Field widget context fieldName must be a non-empty string.');
        }

        if (trim($fieldType) === '') {
            throw new FormException('Field widget context fieldType must be a non-empty string.');
        }

        if ($scope !== null && preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
            throw new FormException(sprintf(
                'Invalid field widget scope "%s": must match %s.',
                $scope,
                self::SCOPE_PATTERN,
            ));
        }
    }

    /**
     * @throws FormException
     */
    public static function fromDescriptor(FormFieldDescriptor $descriptor, ?string $scope = null): self
    {
        return new self(
            fieldName: $descriptor->name,
            fieldType: $descriptor->fieldType,
            multiple: $descriptor->multiple,
            cardinality: $descriptor->cardinality,
            schemaType: $descriptor->schemaType,
            targetEntityType: $descriptor->targetEntityType,
            targetBundles: $descriptor->targetBundles,
            enumOptions: $descriptor->enumOptions,
            pattern: $descriptor->pattern,
            required: $descriptor->required,
            textFormat: $descriptor->textFormat,
            scope: $scope,
        );
    }
}
