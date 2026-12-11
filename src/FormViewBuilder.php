<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use JsonException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Form\Exception\FormException;

/**
 * Pure helper for formatting interactive web form view-models and mapping
 * validation / entity errors to per-field messages.
 */
final readonly class FormViewBuilder
{
    private const string UTC_DATETIME_LOCAL_REGEX = '/\A(\d{4}-\d{2}-\d{2})[Tt](\d{2}:\d{2}(?::\d{2})?)(?:\.\d{1,9})?[Zz]\z/';
    private const string COLOR_HEX_REGEX = '/\A#[0-9a-fA-F]{6}\z/';
    private const string LABEL_TEMPLATE_TOKEN_REGEX = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var list<string> */
    private const array SLUG_SOURCE_FALLBACK_FIELDS = ['title', 'name', 'label'];

    /** @var list<string> */
    private const array BUILTIN_FIELD_TYPES = [
        'string',
        'text',
        'integer',
        'float',
        'boolean',
        'datetime',
        'json',
        'slug',
        'entity_reference',
        'url',
        'email',
        'color',
    ];

    /** @var list<FieldFormWidgetInterface> */
    private array $widgets;

    private ?string $defaultScope;

    /**
     * @param iterable<FieldFormWidgetInterface> $widgets
     *
     * @throws FormException
     */
    public function __construct(
        iterable $widgets = [],
        ?string $defaultScope = null,
    ) {
        self::assertValidScope($defaultScope);

        $resolved = [];
        foreach ($widgets as $widget) {
            $resolved[] = $widget;
        }

        $this->widgets = $resolved;
        $this->defaultScope = $defaultScope;
    }

    /**
     * Builds template-ready field view arrays from {@see FormFieldDescriptor} lists,
     * current/submitted values, and per-field error messages.
     *
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed> $values
     * @param array<string, list<string>> $fieldErrors
     * @param array<string, EntityReferenceOptions> $referenceOptions
     *
     * @return list<array{
     *     name: string,
     *     input_name: string,
     *     item_input_name: string,
     *     input_id: string,
     *     label: string,
     *     field_type: string,
     *     input_type: string,
     *     widget_template: ?string,
     *     widget_item_template: ?string,
     *     has_custom_widget: bool,
     *     schema_type: ?string,
     *     target_entity_type: ?string,
     *     target_bundles: list<string>,
     *     text_format: ?string,
     *     slug_source_id: ?string,
     *     reference_mode: 'select'|'datalist'|'text',
     *     reference_options: list<array{value: string, label: string}>,
     *     reference_help: ?string,
     *     required: bool,
     *     multiple: bool,
     *     cardinality: int,
     *     description: string,
     *     placeholder: ?string,
     *     autocomplete: ?string,
     *     pattern: ?string,
     *     min: int|float|null,
     *     max: int|float|null,
     *     min_length: ?int,
     *     max_length: ?int,
     *     enum_options: list<string>,
     *     value: string,
     *     checked: bool,
     *     color_enabled: bool,
     *     values: list<string>,
     *     errors: list<string>,
     * }>
     *
     * @throws FormException
     */
    public function buildFieldViews(
        array $descriptors,
        array $values = [],
        array $fieldErrors = [],
        bool $isRawSubmission = false,
        array $referenceOptions = [],
        ?string $labelTemplate = null,
        bool $autoSlug = false,
        string $fieldNamePrefix = 'fields',
        string $idPrefix = 'field_',
        ?string $scope = null,
    ): array {
        self::assertValidScope($scope);
        $effectiveScope = $scope ?? $this->defaultScope;

        $views = [];
        $slugSourceField = self::resolveSlugSourceField($descriptors, $labelTemplate);

        foreach ($descriptors as $descriptor) {
            $hasValue = array_key_exists($descriptor->name, $values);
            $rawValue = $hasValue
                ? $values[$descriptor->name]
                : ($isRawSubmission ? null : $descriptor->defaultValue);

            $widget = $this->resolveWidget(FieldWidgetContext::fromDescriptor($descriptor, $effectiveScope));
            $singleValue = '';
            $checked = false;
            $colorEnabled = false;
            $multiValues = [];

            if ($descriptor->inputType === 'password') {
                // Security invariant: never echo password values back into HTML responses.
                if ($descriptor->multiple) {
                    $multiValues = [''];
                } else {
                    $singleValue = '';
                }
            } elseif ($descriptor->multiple) {
                $multiValues = $this->formatMultipleValues($descriptor, $rawValue, $isRawSubmission, $widget);
            } else {
                [$singleValue, $checked, $colorEnabled] = $this->formatSingleFieldState(
                    $descriptor,
                    $rawValue,
                    $isRawSubmission,
                    $widget,
                );
            }

            $resolvedReference = $referenceOptions[$descriptor->name] ?? null;
            $referenceMode = $resolvedReference !== null
                ? $resolvedReference->mode
                : EntityReferenceOptions::MODE_TEXT;
            $resolvedReferenceOptions = $resolvedReference !== null
                ? $resolvedReference->options
                : [];
            $referenceHelp = $resolvedReference?->helpText;

            if ($referenceMode === EntityReferenceOptions::MODE_SELECT) {
                $resolvedReferenceOptions = self::preserveCurrentReferenceOptions(
                    options: $resolvedReferenceOptions,
                    currentValues: $descriptor->multiple ? $multiValues : [$singleValue],
                );
            }

            $widgetItemTemplate = null;
            if ($widget instanceof RepeaterItemFieldFormWidgetInterface) {
                $candidateItemTemplate = $widget->itemTemplate();
                if ($candidateItemTemplate !== null && trim($candidateItemTemplate) !== '') {
                    $widgetItemTemplate = trim($candidateItemTemplate);
                }
            }

            $slugSourceId = null;
            if (
                $descriptor->fieldType === 'slug'
                && !$descriptor->multiple
                && $descriptor->widgetTemplate === null
                && $widgetItemTemplate === null
                && $slugSourceField !== null
                && ($autoSlug || $singleValue === '')
            ) {
                $slugSourceId = $idPrefix . $slugSourceField;
            }

            $inputName = $fieldNamePrefix !== ''
                ? sprintf('%s[%s]', $fieldNamePrefix, $descriptor->name)
                : $descriptor->name;

            $views[] = [
                'name' => $descriptor->name,
                'input_name' => $inputName,
                'item_input_name' => $inputName . '[]',
                'input_id' => $idPrefix . $descriptor->name,
                'label' => $descriptor->label,
                'field_type' => $descriptor->fieldType,
                'input_type' => $descriptor->inputType,
                'widget_template' => $descriptor->widgetTemplate,
                'widget_item_template' => $widgetItemTemplate,
                'has_custom_widget' => $widget !== null,
                'schema_type' => $descriptor->schemaType,
                'target_entity_type' => $descriptor->targetEntityType,
                'target_bundles' => $descriptor->targetBundles,
                'text_format' => $descriptor->textFormat,
                'slug_source_id' => $slugSourceId,
                'reference_mode' => $referenceMode,
                'reference_options' => $resolvedReferenceOptions,
                'reference_help' => $referenceHelp,
                'required' => $descriptor->required,
                'multiple' => $descriptor->multiple,
                'cardinality' => $descriptor->cardinality,
                'description' => $descriptor->description,
                'placeholder' => $descriptor->placeholder,
                'autocomplete' => $descriptor->autocomplete,
                'pattern' => $descriptor->pattern,
                'min' => $descriptor->min,
                'max' => $descriptor->max,
                'min_length' => $descriptor->minLength,
                'max_length' => $descriptor->maxLength,
                'enum_options' => $descriptor->enumOptions,
                'value' => $singleValue,
                'checked' => $checked,
                'color_enabled' => $colorEnabled,
                'values' => $multiValues,
                'errors' => $fieldErrors[$descriptor->name] ?? [],
            ];
        }

        return $views;
    }

    /**
     * Maps a ValidationException's RFC 6901 error paths to per-field and general form errors.
     *
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array{
     *     field_errors: array<string, list<string>>,
     *     form_errors: list<string>,
     * }
     */
    public function mapValidationException(ValidationException $exception, array $descriptors): array
    {
        $knownFields = self::indexFieldNames($descriptors);
        $fieldErrors = [];
        $formErrors = [];

        foreach ($exception->errors() as $error) {
            $fieldName = self::extractFieldNameFromPointer($error->path, $knownFields);
            if ($fieldName !== null) {
                $fieldErrors[$fieldName][] = $error->message;
                continue;
            }

            $formErrors[] = $error->path !== ''
                ? sprintf('%s: %s', $error->path, $error->message)
                : $error->message;
        }

        if ($fieldErrors === [] && $formErrors === []) {
            $formErrors[] = $exception->getMessage();
        }

        return [
            'field_errors' => $fieldErrors,
            'form_errors' => $formErrors,
        ];
    }

    /**
     * Parses structured EntityException field validation messages (from entity.create / entity.update)
     * into per-field and general form errors.
     *
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array{
     *     field_errors: array<string, list<string>>,
     *     form_errors: list<string>,
     * }
     */
    public function mapEntityException(EntityException $exception, array $descriptors): array
    {
        $knownFields = self::indexFieldNames($descriptors);
        $message = $exception->getMessage();
        $fieldErrors = [];
        $formErrors = [];

        if (preg_match('/\AEntity fields validation failed for "[^"]+":\s*(.+)\z/s', $message, $matches) === 1) {
            $parts = explode('; ', $matches[1]);
            foreach ($parts as $part) {
                $trimmed = trim($part);
                if ($trimmed === '') {
                    continue;
                }

                if (preg_match('/\A(\/[^:]*):\s*(.+)\z/s', $trimmed, $partMatch) === 1) {
                    $fieldName = self::extractFieldNameFromPointer($partMatch[1], $knownFields);
                    if ($fieldName !== null) {
                        $fieldErrors[$fieldName][] = trim($partMatch[2]);
                        continue;
                    }
                }

                $formErrors[] = $trimmed;
            }

            return [
                'field_errors' => $fieldErrors,
                'form_errors' => $formErrors,
            ];
        }

        if (preg_match('/\AField "([^"\[]+)(?:\[\d+\])?" validation failed:\s*(.+)\z/s', $message, $matches) === 1) {
            if (isset($knownFields[$matches[1]])) {
                return [
                    'field_errors' => [$matches[1] => [trim($matches[2])]],
                    'form_errors' => [],
                ];
            }
        }

        if (
            preg_match('/for field "([^"]+)"/', $message, $matches) === 1
            || preg_match('/\A(?:Multi-value|Entity reference) field "([^"]+)"/', $message, $matches) === 1
        ) {
            if (isset($knownFields[$matches[1]])) {
                return [
                    'field_errors' => [$matches[1] => [$message]],
                    'form_errors' => [],
                ];
            }
        }

        return [
            'field_errors' => [],
            'form_errors' => [$message],
        ];
    }

    /**
     * Formats a single-value non-password field while honoring both custom widget formatting
     * and delegated (`formatForForm() === null`) fallback to built-in boolean/color/scalar formatting.
     *
     * @return array{0: string, 1: bool, 2: bool} Tuple of `[value, checked, colorEnabled]`
     */
    private function formatSingleFieldState(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        bool $isRawSubmission,
        ?FieldFormWidgetInterface $widget,
    ): array {
        if ($widget !== null && $rawValue !== null && !($isRawSubmission && is_string($rawValue))) {
            $widgetFormatted = $widget->formatForForm($rawValue, $descriptor);
            if ($widgetFormatted !== null) {
                $checked = $descriptor->inputType === 'checkbox' && self::toBool($widgetFormatted);

                return [$widgetFormatted, $checked, false];
            }
        }

        if (self::isBooleanDescriptor($descriptor)) {
            $checked = self::toBool($rawValue);

            return [$checked ? '1' : '0', $checked, false];
        }

        if ($descriptor->fieldType === 'color') {
            $colorState = self::resolveColorViewState($rawValue, $isRawSubmission);

            return [$colorState['value'], false, $colorState['enabled']];
        }

        $singleValue = $this->formatScalarInputValue($descriptor, $rawValue, $isRawSubmission, null);
        $checked = $descriptor->inputType === 'checkbox' && self::toBool($singleValue);

        return [$singleValue, $checked, false];
    }

    /**
     * @return list<string>
     */
    private function formatMultipleValues(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        bool $isRawSubmission,
        ?FieldFormWidgetInterface $widget,
    ): array {
        if ($rawValue === null) {
            return [''];
        }

        $items = is_array($rawValue) ? array_values($rawValue) : [$rawValue];
        $formatted = [];

        foreach ($items as $item) {
            $formatted[] = $this->formatScalarInputValue($descriptor, $item, $isRawSubmission, $widget);
        }

        return $formatted === [] ? [''] : $formatted;
    }

    private function formatScalarInputValue(
        FormFieldDescriptor $descriptor,
        mixed $value,
        bool $isRawSubmission,
        ?FieldFormWidgetInterface $widget,
    ): string {
        if ($value === null) {
            return '';
        }

        if ($widget !== null) {
            if ($isRawSubmission && is_string($value)) {
                return $value;
            }

            $widgetFormatted = $widget->formatForForm($value, $descriptor);
            if ($widgetFormatted !== null) {
                return $widgetFormatted;
            }
        }

        if ($descriptor->fieldType === 'json' || $descriptor->inputType === 'json') {
            if (is_string($value)) {
                return $value;
            }

            if (is_array($value)) {
                return self::encodePrettyJson($value);
            }

            return is_scalar($value) ? (string) $value : '';
        }

        if ($descriptor->fieldType === 'datetime' && is_string($value)) {
            if (!$isRawSubmission && preg_match(self::UTC_DATETIME_LOCAL_REGEX, $value, $matches) === 1) {
                return $matches[1] . 'T' . $matches[2];
            }

            return $value;
        }

        if ($descriptor->fieldType === 'color' && is_string($value)) {
            if (!$isRawSubmission && preg_match(self::COLOR_HEX_REGEX, $value) === 1) {
                return strtolower($value);
            }

            return $value;
        }

        if (self::isBooleanDescriptor($descriptor)) {
            return self::toBool($value) ? '1' : '0';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            return self::encodePrettyJson($value);
        }

        return '';
    }

    private function resolveWidget(FieldWidgetContext $context): ?FieldFormWidgetInterface
    {
        return FieldWidgetResolver::resolve($this->widgets, $context);
    }

    /**
     * @return array{value: string, enabled: bool}
     */
    private static function resolveColorViewState(mixed $rawValue, bool $isRawSubmission): array
    {
        if (is_array($rawValue)) {
            $enabled = array_key_exists('enabled', $rawValue) && self::toBool($rawValue['enabled']);
            if (!$enabled) {
                return ['value' => '', 'enabled' => false];
            }

            $rawValue = $rawValue['value'] ?? null;
        }

        if (!is_string($rawValue) || trim($rawValue) === '') {
            return ['value' => '', 'enabled' => false];
        }

        if (!$isRawSubmission && preg_match(self::COLOR_HEX_REGEX, $rawValue) === 1) {
            return ['value' => strtolower($rawValue), 'enabled' => true];
        }

        return ['value' => $rawValue, 'enabled' => true];
    }

    private static function isBooleanDescriptor(FormFieldDescriptor $descriptor): bool
    {
        if ($descriptor->fieldType === 'boolean') {
            return true;
        }

        if (in_array($descriptor->fieldType, self::BUILTIN_FIELD_TYPES, true)) {
            return false;
        }

        return $descriptor->schemaType === 'boolean'
            || ($descriptor->schemaType === null && $descriptor->inputType === 'checkbox');
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1) {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    /**
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array<string, true>
     */
    private static function indexFieldNames(array $descriptors): array
    {
        $indexed = [];
        foreach ($descriptors as $descriptor) {
            $indexed[$descriptor->name] = true;
        }

        return $indexed;
    }

    /**
     * Resolves the best single-value text field name to act as the auto-slug source,
     * preferring the first matching field placeholder in `x-phrame-label-template`
     * before falling back to `title`, `name`, or `label`.
     *
     * @param list<FormFieldDescriptor> $descriptors
     */
    private static function resolveSlugSourceField(array $descriptors, ?string $labelTemplate): ?string
    {
        $eligible = [];
        foreach ($descriptors as $descriptor) {
            if (
                !$descriptor->multiple
                && $descriptor->inputType === 'text'
                && !in_array($descriptor->fieldType, ['slug', 'entity_reference'], true)
            ) {
                $eligible[$descriptor->name] = true;
            }
        }

        if ($labelTemplate !== null && $labelTemplate !== '') {
            if (preg_match_all(self::LABEL_TEMPLATE_TOKEN_REGEX, $labelTemplate, $matches) > 0) {
                foreach ($matches[1] as $token) {
                    if (isset($eligible[$token])) {
                        return $token;
                    }
                }
            }
        }

        foreach (self::SLUG_SOURCE_FALLBACK_FIELDS as $candidate) {
            if (isset($eligible[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $knownFields
     */
    private static function extractFieldNameFromPointer(string $pointer, array $knownFields): ?string
    {
        $trimmed = ltrim($pointer, '/');
        if ($trimmed === '') {
            return null;
        }

        $segments = explode('/', $trimmed);
        $first = str_replace(['~1', '~0'], ['/', '~'], $segments[0]);

        if ($first === 'fields' && isset($segments[1])) {
            $nested = str_replace(['~1', '~0'], ['/', '~'], $segments[1]);

            return isset($knownFields[$nested]) ? $nested : null;
        }

        return isset($knownFields[$first]) ? $first : null;
    }

    /**
     * Ensures any existing non-blank referenced entity ID(s) not present in the loaded
     * dropdown option list are preserved as selectable fallback options so editing never
     * silently drops an existing reference.
     *
     * @param list<array{value: string, label: string}> $options
     * @param list<string> $currentValues
     *
     * @return list<array{value: string, label: string}>
     */
    private static function preserveCurrentReferenceOptions(array $options, array $currentValues): array
    {
        $known = [];
        foreach ($options as $option) {
            $known[$option['value']] = true;
        }

        $preserved = [];
        foreach ($currentValues as $value) {
            if (trim($value) === '' || isset($known[$value])) {
                continue;
            }

            $known[$value] = true;
            $preserved[] = [
                'value' => $value,
                'label' => sprintf('%s (current value)', $value),
            ];
        }

        return [...$preserved, ...$options];
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function encodePrettyJson(array $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            return '{}';
        }
    }

    /**
     * @throws FormException
     */
    private static function assertValidScope(?string $scope): void
    {
        if ($scope !== null && preg_match(FieldWidgetContext::SCOPE_PATTERN, $scope) !== 1) {
            throw new FormException(sprintf(
                'Invalid form scope "%s": must match %s.',
                $scope,
                FieldWidgetContext::SCOPE_PATTERN,
            ));
        }
    }
}
