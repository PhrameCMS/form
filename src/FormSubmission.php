<?php

declare(strict_types=1);

namespace PhrameCms\Form;

final readonly class FormSubmission
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $fieldErrors
     * @param list<string> $formErrors
     */
    public function __construct(
        public bool $valid,
        public array $data,
        public array $fieldErrors,
        public array $formErrors,
        public FormView $view,
    ) {}
}
