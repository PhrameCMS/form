<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Form\Exception\FormException;

final readonly class FormDefinition
{
    public const string DEFAULT_CSRF_FIELD = '_csrf';

    private const string IDENTIFIER_PATTERN = '/\A[a-z][a-z0-9_]*\z/';
    private const string ACTION_PATTERN = '/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/';
    private const string ID_PREFIX_PATTERN = '/\A[a-zA-Z][a-zA-Z0-9_-]*\z/';
    private const string CSRF_FIELD_PATTERN = '/\A[a-zA-Z_][a-zA-Z0-9_-]*\z/';

    /**
     * @param 'POST'|'GET' $method
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed>|null $jsonSchema
     *
     * @throws FormException
     */
    public function __construct(
        public string $id,
        public array $descriptors,
        public string $action = '',
        public string $method = 'POST',
        public string $fieldNamePrefix = '',
        public ?string $idPrefix = null,
        public string $submitLabel = 'Submit',
        public ?array $jsonSchema = null,
        public string $csrfFieldName = self::DEFAULT_CSRF_FIELD,
        public ?string $scope = FormModule::SITE_SCOPE,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $id) !== 1) {
            throw new FormException(sprintf(
                'Invalid form ID "%s": must match %s.',
                $id,
                self::IDENTIFIER_PATTERN,
            ));
        }

        if ($action !== '' && preg_match(self::ACTION_PATTERN, $action) !== 1) {
            throw new FormException(sprintf(
                'Invalid form action "%s": must be empty or a same-origin relative path starting with "/".',
                $action,
            ));
        }

        if ($method !== 'POST' && $method !== 'GET') {
            throw new FormException(sprintf(
                'Invalid form method "%s": must be "POST" or "GET".',
                $method,
            ));
        }

        if ($fieldNamePrefix !== '' && preg_match(self::IDENTIFIER_PATTERN, $fieldNamePrefix) !== 1) {
            throw new FormException(sprintf(
                'Invalid form fieldNamePrefix "%s": must be empty or match %s.',
                $fieldNamePrefix,
                self::IDENTIFIER_PATTERN,
            ));
        }

        if ($idPrefix !== null && preg_match(self::ID_PREFIX_PATTERN, $idPrefix) !== 1) {
            throw new FormException(sprintf(
                'Invalid form idPrefix "%s": must match %s.',
                $idPrefix,
                self::ID_PREFIX_PATTERN,
            ));
        }

        if (trim($submitLabel) === '') {
            throw new FormException('Form submitLabel must be a non-empty string.');
        }

        if (preg_match(self::CSRF_FIELD_PATTERN, $csrfFieldName) !== 1) {
            throw new FormException(sprintf(
                'Invalid form csrfFieldName "%s": must match %s.',
                $csrfFieldName,
                self::CSRF_FIELD_PATTERN,
            ));
        }

        if ($scope !== null && preg_match(FieldWidgetContext::SCOPE_PATTERN, $scope) !== 1) {
            throw new FormException(sprintf(
                'Invalid form scope "%s": must match %s.',
                $scope,
                FieldWidgetContext::SCOPE_PATTERN,
            ));
        }

        if ($method === 'POST' && $fieldNamePrefix !== '' && $fieldNamePrefix === $csrfFieldName) {
            throw new FormException(sprintf(
                'Form fieldNamePrefix "%s" in POST form "%s" collides with csrfFieldName "%s".',
                $fieldNamePrefix,
                $id,
                $csrfFieldName,
            ));
        }

        $seen = [];
        foreach ($descriptors as $descriptor) {
            if (isset($seen[$descriptor->name])) {
                throw new FormException(sprintf(
                    'Duplicate field name "%s" in form "%s".',
                    $descriptor->name,
                    $id,
                ));
            }

            if ($method === 'POST' && $fieldNamePrefix === '' && $descriptor->name === $csrfFieldName) {
                throw new FormException(sprintf(
                    'Field name "%s" in POST form "%s" collides with csrfFieldName "%s".',
                    $descriptor->name,
                    $id,
                    $csrfFieldName,
                ));
            }

            $seen[$descriptor->name] = true;
        }
    }

    public function resolvedIdPrefix(): string
    {
        return $this->idPrefix ?? ($this->id . '_');
    }

    /**
     * @param array<string, mixed> $jsonSchema
     * @param 'POST'|'GET' $method
     *
     * @throws FormException
     */
    public static function fromSchema(
        string $id,
        array $jsonSchema,
        SchemaFormMapper $mapper,
        string $action = '',
        string $method = 'POST',
        string $fieldNamePrefix = '',
        ?string $idPrefix = null,
        string $submitLabel = 'Submit',
        string $csrfFieldName = self::DEFAULT_CSRF_FIELD,
        ?string $scope = FormModule::SITE_SCOPE,
    ): self {
        return new self(
            id: $id,
            descriptors: $mapper->mapFields($jsonSchema, scope: $scope),
            action: $action,
            method: $method,
            fieldNamePrefix: $fieldNamePrefix,
            idPrefix: $idPrefix,
            submitLabel: $submitLabel,
            jsonSchema: $jsonSchema,
            csrfFieldName: $csrfFieldName,
            scope: $scope,
        );
    }
}
