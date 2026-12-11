<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Form\Exception\FormException;

final readonly class FieldCoercionResult
{
    /**
     * @param list<ValidationError> $errors
     */
    private function __construct(
        public mixed $value,
        public bool $hasValue,
        public array $errors,
        private bool $delegated = false,
    ) {}

    public static function value(mixed $value): self
    {
        return new self(value: $value, hasValue: true, errors: [], delegated: false);
    }

    public static function empty(): self
    {
        return new self(value: null, hasValue: false, errors: [], delegated: false);
    }

    /**
     * Signals that a presentation-only widget delegates coercion to
     * {@see SchemaFormMapper}'s built-in field coercion logic.
     */
    public static function delegate(): self
    {
        return new self(value: null, hasValue: false, errors: [], delegated: true);
    }

    /**
     * @param list<ValidationError> $errors
     *
     * @throws FormException
     */
    public static function errors(array $errors): self
    {
        if ($errors === []) {
            throw new FormException('FieldCoercionResult::errors() must contain at least one ValidationError.');
        }

        return new self(value: null, hasValue: false, errors: $errors, delegated: false);
    }

    public function isDelegated(): bool
    {
        return $this->delegated;
    }

    public function isEmpty(): bool
    {
        return !$this->hasValue && !$this->delegated && $this->errors === [];
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
