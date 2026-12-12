<?php

declare(strict_types=1);

namespace PhrameCms\Form\Internal;

use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormFieldDescriptor;

/**
 * Package-internal field-type, boolean parsing, regex, and scope validation helpers
 * shared across {@see \PhrameCms\Form\SchemaFormMapper}, {@see \PhrameCms\Form\FormViewBuilder},
 * {@see \PhrameCms\Form\FormDefinition}, and {@see FieldWidgetContext}.
 *
 * @internal
 */
final readonly class FormFieldSupport
{
    public const string COLOR_HEX_REGEX = '/\A#[0-9a-fA-F]{6}\z/';
    public const string LABEL_TEMPLATE_TOKEN_REGEX = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var list<string> */
    public const array TRUTHY_STRINGS = ['1', 'true', 'on', 'yes'];

    /** @var list<string> */
    public const array FALSY_STRINGS = ['0', 'false', 'off', 'no', ''];

    /** @var list<string> */
    public const array BUILTIN_FIELD_TYPES = [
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

    private function __construct() {}

    public static function isBooleanDescriptor(FormFieldDescriptor $descriptor): bool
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

    public static function parseBooleanFlag(mixed $rawValue): ?bool
    {
        if (is_bool($rawValue)) {
            return $rawValue;
        }

        if ($rawValue === 1) {
            return true;
        }

        if ($rawValue === 0) {
            return false;
        }

        if (is_string($rawValue)) {
            $normalized = strtolower(trim($rawValue));
            if (in_array($normalized, self::TRUTHY_STRINGS, true)) {
                return true;
            }

            if (in_array($normalized, self::FALSY_STRINGS, true)) {
                return false;
            }
        }

        return null;
    }

    public static function isTruthy(mixed $value): bool
    {
        return self::parseBooleanFlag($value) === true;
    }

    /**
     * @throws FormException
     */
    public static function assertValidScope(?string $scope, string $contextLabel = 'form scope'): void
    {
        if ($scope !== null && preg_match(FieldWidgetContext::SCOPE_PATTERN, $scope) !== 1) {
            throw new FormException(sprintf(
                'Invalid %s "%s": must match %s.',
                $contextLabel,
                $scope,
                FieldWidgetContext::SCOPE_PATTERN,
            ));
        }
    }
}
