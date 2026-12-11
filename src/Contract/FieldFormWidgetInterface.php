<?php

declare(strict_types=1);

namespace PhrameCms\Form\Contract;

use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FormFieldDescriptor;

interface FieldFormWidgetInterface
{
    public const string SERVICE_TAG = 'phrame.field_widget';

    public function supports(string $fieldType): bool;

    /**
     * Resolves the HTML input type for this widget.
     * Both `$storage` and `$instance` are null for standalone (non-entity) forms.
     */
    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string;

    /**
     * Optional template partial (e.g., "@my_module/widgets/money.html.twig").
     * Return null to render using the built-in `@form/fields.html.twig` control.
     */
    public function template(): ?string;

    /**
     * Coerce a submitted HTML input value into a typed field value.
     * Return {@see FieldCoercionResult::delegate()} to fall back to built-in field coercion
     * (useful for presentation-only widgets such as rich text or JSON editors).
     */
    public function coerce(
        mixed $rawValue,
        FormFieldDescriptor $descriptor,
        string $path,
    ): FieldCoercionResult;

    /**
     * Format a stored/default field value for HTML form display.
     * Return null to fall back to {@see \PhrameCms\Form\FormViewBuilder}'s built-in formatting.
     */
    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string;
}
