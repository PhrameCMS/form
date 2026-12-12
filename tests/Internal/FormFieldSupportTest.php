<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests\Internal;

use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\Internal\FormFieldSupport;
use PHPUnit\Framework\TestCase;

final class FormFieldSupportTest extends TestCase
{
    public function testIsBooleanDescriptorHandlesBuiltinsAndCustomTypes(): void
    {
        self::assertTrue(FormFieldSupport::isBooleanDescriptor(
            new FormFieldDescriptor('flag', 'Flag', 'boolean', 'checkbox'),
        ));

        // Built-in non-boolean field with checkbox inputType is NOT treated as boolean
        self::assertFalse(FormFieldSupport::isBooleanDescriptor(
            new FormFieldDescriptor('str_chk', 'Str', 'string', 'checkbox', schemaType: null),
        ));

        // Custom field types fall back to schemaType === 'boolean' or (schemaType === null && inputType === 'checkbox')
        self::assertTrue(FormFieldSupport::isBooleanDescriptor(
            new FormFieldDescriptor('custom_b', 'B', 'custom_toggle', 'text', schemaType: 'boolean'),
        ));
        self::assertTrue(FormFieldSupport::isBooleanDescriptor(
            new FormFieldDescriptor('custom_c', 'C', 'custom_toggle', 'checkbox', schemaType: null),
        ));
        self::assertFalse(FormFieldSupport::isBooleanDescriptor(
            new FormFieldDescriptor('custom_s', 'S', 'custom_toggle', 'checkbox', schemaType: 'string'),
        ));
        self::assertFalse(FormFieldSupport::isBooleanDescriptor(
            new FormFieldDescriptor('custom_t', 'T', 'custom_toggle', 'text', schemaType: null),
        ));
    }

    public function testParseBooleanFlagAndIsTruthyCoverAllAcceptedAndRejectedInputs(): void
    {
        self::assertTrue(FormFieldSupport::parseBooleanFlag(true));
        self::assertFalse(FormFieldSupport::parseBooleanFlag(false));
        self::assertTrue(FormFieldSupport::parseBooleanFlag(1));
        self::assertFalse(FormFieldSupport::parseBooleanFlag(0));

        foreach (['1', 'true', ' TRUE ', 'On', 'YES'] as $truthy) {
            self::assertTrue(FormFieldSupport::parseBooleanFlag($truthy), sprintf('Expected true for "%s".', $truthy));
            self::assertTrue(FormFieldSupport::isTruthy($truthy), sprintf('Expected isTruthy true for "%s".', $truthy));
        }

        foreach (['0', 'false', ' FALSE ', 'Off', 'NO', '', '   '] as $falsy) {
            self::assertFalse(FormFieldSupport::parseBooleanFlag($falsy), sprintf('Expected false for "%s".', $falsy));
            self::assertFalse(FormFieldSupport::isTruthy($falsy), sprintf('Expected isTruthy false for "%s".', $falsy));
        }

        foreach ([null, 2, -1, 1.0, 'maybe', []] as $invalid) {
            self::assertNull(FormFieldSupport::parseBooleanFlag($invalid));
            self::assertFalse(FormFieldSupport::isTruthy($invalid));
        }
    }

    public function testAssertValidScopeAcceptsValidAndRejectsInvalidWithContextLabel(): void
    {
        FormFieldSupport::assertValidScope(null);
        FormFieldSupport::assertValidScope('site');
        FormFieldSupport::assertValidScope('admin_v2');

        try {
            FormFieldSupport::assertValidScope('Bad-Scope');
            self::fail('Expected FormException for invalid form scope.');
        } catch (FormException $exception) {
            self::assertSame(
                'Invalid form scope "Bad-Scope": must match /\A[a-z][a-z0-9_]*\z/.',
                $exception->getMessage(),
            );
        }

        try {
            FormFieldSupport::assertValidScope('Bad!', 'field widget scope');
            self::fail('Expected FormException for invalid field widget scope.');
        } catch (FormException $exception) {
            self::assertSame(
                'Invalid field widget scope "Bad!": must match /\A[a-z][a-z0-9_]*\z/.',
                $exception->getMessage(),
            );
        }
    }
}
