<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;
use SensitiveParameter;

final readonly class FormProcessor
{
    public function __construct(
        private SchemaFormMapper $mapper,
        private FormViewBuilder $viewBuilder,
        private SchemaValidatorInterface $schemaValidator = new JsonSchemaValidator(),
    ) {}

    /**
     * @param array<string, mixed> $initialValues
     * @param array<string, EntityReferenceOptions> $referenceOptions
     */
    public function createView(
        FormDefinition $definition,
        #[SensitiveParameter]
        array $initialValues = [],
        #[SensitiveParameter]
        ?string $csrfToken = null,
        array $referenceOptions = [],
        ?string $labelTemplate = null,
        bool $autoSlug = false,
    ): FormView {
        $idPrefix = $definition->resolvedIdPrefix();

        $fields = $this->viewBuilder->buildFieldViews(
            descriptors: $definition->descriptors,
            values: $initialValues,
            fieldErrors: [],
            isRawSubmission: false,
            referenceOptions: $referenceOptions,
            labelTemplate: $labelTemplate,
            autoSlug: $autoSlug,
            fieldNamePrefix: $definition->fieldNamePrefix,
            idPrefix: $idPrefix,
            scope: $definition->scope,
        );

        return new FormView(
            id: $definition->id,
            action: $definition->action,
            method: $definition->method,
            submitLabel: $definition->submitLabel,
            fieldNamePrefix: $definition->fieldNamePrefix,
            idPrefix: $idPrefix,
            csrfToken: $csrfToken,
            csrfFieldName: $definition->csrfFieldName,
            fields: $fields,
            fieldErrors: [],
            formErrors: [],
            submitted: false,
            valid: true,
        );
    }

    /**
     * @param array<array-key, mixed> $rawBody Raw parsed form body (e.g. from RequestHelper::extractFormData()).
     * @param (callable(array<string, mixed>): ValidationResult)|null $customValidator
     * @param array<string, EntityReferenceOptions> $referenceOptions
     */
    public function process(
        FormDefinition $definition,
        #[SensitiveParameter]
        array $rawBody,
        #[SensitiveParameter]
        ?string $csrfToken = null,
        bool $fullUpdate = false,
        ?callable $customValidator = null,
        array $referenceOptions = [],
        ?string $labelTemplate = null,
        bool $autoSlug = false,
    ): FormSubmission {
        $submitted = self::extractSubmittedFields($rawBody, $definition->fieldNamePrefix);
        $idPrefix = $definition->resolvedIdPrefix();
        $coerced = [];
        $validationException = null;

        try {
            $coerced = $fullUpdate
                ? $this->mapper->coerceFullUpdateSubmission(
                    descriptors: $definition->descriptors,
                    submitted: $submitted,
                    scope: $definition->scope,
                )
                : $this->mapper->coerceSubmission(
                    descriptors: $definition->descriptors,
                    submitted: $submitted,
                    includeNullForEmptyOptional: false,
                    rejectEmptyRequired: true,
                    scope: $definition->scope,
                );
        } catch (ValidationException $exception) {
            $validationException = $exception;
        }

        if ($validationException === null && $definition->jsonSchema !== null) {
            $schemaResult = $this->schemaValidator->validate($coerced, $definition->jsonSchema);
            if (!$schemaResult->isValid()) {
                $validationException = ValidationException::fromResult($schemaResult);
            }
        }

        if ($validationException === null && $customValidator !== null) {
            $customResult = $customValidator($coerced);
            if (!$customResult->isValid()) {
                $validationException = ValidationException::fromResult($customResult);
            }
        }

        if ($validationException !== null) {
            $mapped = $this->viewBuilder->mapValidationException($validationException, $definition->descriptors);
            $fields = $this->viewBuilder->buildFieldViews(
                descriptors: $definition->descriptors,
                values: $submitted,
                fieldErrors: $mapped['field_errors'],
                isRawSubmission: true,
                referenceOptions: $referenceOptions,
                labelTemplate: $labelTemplate,
                autoSlug: $autoSlug,
                fieldNamePrefix: $definition->fieldNamePrefix,
                idPrefix: $idPrefix,
                scope: $definition->scope,
            );

            $view = new FormView(
                id: $definition->id,
                action: $definition->action,
                method: $definition->method,
                submitLabel: $definition->submitLabel,
                fieldNamePrefix: $definition->fieldNamePrefix,
                idPrefix: $idPrefix,
                csrfToken: $csrfToken,
                csrfFieldName: $definition->csrfFieldName,
                fields: $fields,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                submitted: true,
                valid: false,
            );

            return new FormSubmission(
                valid: false,
                data: [],
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                view: $view,
            );
        }

        $fields = $this->viewBuilder->buildFieldViews(
            descriptors: $definition->descriptors,
            values: $coerced,
            fieldErrors: [],
            isRawSubmission: false,
            referenceOptions: $referenceOptions,
            labelTemplate: $labelTemplate,
            autoSlug: $autoSlug,
            fieldNamePrefix: $definition->fieldNamePrefix,
            idPrefix: $idPrefix,
            scope: $definition->scope,
        );

        $view = new FormView(
            id: $definition->id,
            action: $definition->action,
            method: $definition->method,
            submitLabel: $definition->submitLabel,
            fieldNamePrefix: $definition->fieldNamePrefix,
            idPrefix: $idPrefix,
            csrfToken: $csrfToken,
            csrfFieldName: $definition->csrfFieldName,
            fields: $fields,
            fieldErrors: [],
            formErrors: [],
            submitted: true,
            valid: true,
        );

        return new FormSubmission(
            valid: true,
            data: $coerced,
            fieldErrors: [],
            formErrors: [],
            view: $view,
        );
    }

    /**
     * @param array<array-key, mixed> $rawBody
     *
     * @return array<string, mixed>
     */
    private static function extractSubmittedFields(#[SensitiveParameter] array $rawBody, string $fieldNamePrefix): array
    {
        if ($fieldNamePrefix !== '') {
            $nested = $rawBody[$fieldNamePrefix] ?? null;
            if (!is_array($nested)) {
                return [];
            }

            $source = $nested;
        } else {
            $source = $rawBody;
        }

        $normalized = [];
        foreach ($source as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
