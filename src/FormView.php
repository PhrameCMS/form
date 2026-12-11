<?php

declare(strict_types=1);

namespace PhrameCms\Form;

final readonly class FormView
{
    /**
     * @param 'POST'|'GET' $method
     * @param list<array<string, mixed>> $fields
     * @param array<string, list<string>> $fieldErrors
     * @param list<string> $formErrors
     */
    public function __construct(
        public string $id,
        public string $action,
        public string $method,
        public string $submitLabel,
        public string $fieldNamePrefix,
        public string $idPrefix,
        public ?string $csrfToken,
        public string $csrfFieldName,
        public array $fields,
        public array $fieldErrors = [],
        public array $formErrors = [],
        public bool $submitted = false,
        public bool $valid = true,
    ) {}

    public function hasErrors(): bool
    {
        return $this->formErrors !== [] || $this->fieldErrors !== [];
    }
}
