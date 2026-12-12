<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use SensitiveParameter;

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
        #[SensitiveParameter]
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

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'method' => $this->method,
            'submitLabel' => $this->submitLabel,
            'fieldNamePrefix' => $this->fieldNamePrefix,
            'idPrefix' => $this->idPrefix,
            'csrfToken' => $this->csrfToken !== null ? '[REDACTED]' : null,
            'csrfFieldName' => $this->csrfFieldName,
            'fields' => $this->fields,
            'fieldErrors' => $this->fieldErrors,
            'formErrors' => $this->formErrors,
            'submitted' => $this->submitted,
            'valid' => $this->valid,
        ];
    }
}
