<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\EnumLabelFormatter;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FieldWidgetResolver;
use PhrameCms\Form\FormFieldDescriptor;
use PHPUnit\Framework\TestCase;

final class FieldWidgetTest extends TestCase
{
    public function testFieldCoercionResultFactoriesAndDelegationInvariant(): void
    {
        $value = FieldCoercionResult::value('abc');
        self::assertSame('abc', $value->value);
        self::assertTrue($value->hasValue);
        self::assertFalse($value->isEmpty());
        self::assertFalse($value->isDelegated());
        self::assertTrue($value->isValid());

        $empty = FieldCoercionResult::empty();
        self::assertNull($empty->value);
        self::assertFalse($empty->hasValue);
        self::assertTrue($empty->isEmpty());
        self::assertFalse($empty->isDelegated());
        self::assertTrue($empty->isValid());

        $delegate = FieldCoercionResult::delegate();
        self::assertNull($delegate->value);
        self::assertFalse($delegate->hasValue);
        self::assertTrue($delegate->isDelegated());
        self::assertFalse($delegate->isEmpty());
        self::assertTrue($delegate->isValid());

        $error = new ValidationError(path: '/price', message: 'Invalid money', keyword: 'format');
        $errored = FieldCoercionResult::errors([$error]);
        self::assertFalse($errored->isValid());
        self::assertFalse($errored->isEmpty());
        self::assertFalse($errored->isDelegated());
        self::assertSame([$error], $errored->errors);

        $this->expectException(FormException::class);
        FieldCoercionResult::errors([]);
    }

    public function testFieldWidgetContextValidationAndFromDescriptor(): void
    {
        $descriptor = new FormFieldDescriptor(
            name: 'body',
            label: 'Body',
            fieldType: 'text',
            inputType: 'textarea',
            required: true,
            textFormat: 'markdown',
        );

        $context = FieldWidgetContext::fromDescriptor($descriptor, 'admin');
        self::assertSame('body', $context->fieldName);
        self::assertSame('text', $context->fieldType);
        self::assertSame('markdown', $context->textFormat);
        self::assertSame('admin', $context->scope);
        self::assertTrue($context->required);

        try {
            new FieldWidgetContext(fieldName: '   ', fieldType: 'text');
            self::fail('Expected FormException for empty fieldName.');
        } catch (FormException $exception) {
            self::assertStringContainsString('fieldName', $exception->getMessage());
        }

        try {
            new FieldWidgetContext(fieldName: 'body', fieldType: '   ');
            self::fail('Expected FormException for empty fieldType.');
        } catch (FormException $exception) {
            self::assertStringContainsString('fieldType', $exception->getMessage());
        }

        $this->expectException(FormException::class);
        $this->expectExceptionMessage('Invalid field widget scope "Admin!"');
        new FieldWidgetContext(fieldName: 'body', fieldType: 'text', scope: 'Admin!');
    }

    public function testFieldWidgetResolverTwoTierPrecedenceAndScopeIsolation(): void
    {
        $typeOnly = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'text';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'textarea';
            }

            public function template(): string
            {
                return '@generic/text.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
            {
                return null;
            }
        };

        $adminMarkdown = new class implements ContextAwareFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return false;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                return $context->scope === 'admin'
                    && $context->fieldType === 'text'
                    && $context->textFormat === 'markdown';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'textarea';
            }

            public function template(): string
            {
                return '@admin/markdown.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
            {
                return null;
            }
        };

        // Even when type-only widget is registered first, matching context-aware widget wins in admin scope
        $adminContext = new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'markdown',
            scope: 'admin',
        );
        self::assertSame($adminMarkdown, FieldWidgetResolver::resolve([$typeOnly, $adminMarkdown], $adminContext));

        // In site scope, adminMarkdown does NOT match, so typeOnly wins
        $siteContext = new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'markdown',
            scope: 'site',
        );
        self::assertSame($typeOnly, FieldWidgetResolver::resolve([$typeOnly, $adminMarkdown], $siteContext));

        // Context-aware widget alone returns null in site scope (does not fall back to supports())
        self::assertNull(FieldWidgetResolver::resolve([$adminMarkdown], $siteContext));

        // Unscoped (scope: null) callers also never match admin-only context-aware widgets
        $unscopedContext = new FieldWidgetContext(
            fieldName: 'body',
            fieldType: 'text',
            textFormat: 'markdown',
            scope: null,
        );
        self::assertSame($typeOnly, FieldWidgetResolver::resolve([$typeOnly, $adminMarkdown], $unscopedContext));
        self::assertNull(FieldWidgetResolver::resolve([$adminMarkdown], $unscopedContext));
    }

    public function testEnumLabelFormatterHumanizesTokensAndPreservesHumanLabels(): void
    {
        self::assertSame('', EnumLabelFormatter::humanize('   '));
        self::assertSame('In Review', EnumLabelFormatter::humanize('in_review'));
        self::assertSame('High Priority', EnumLabelFormatter::humanize('high-priority'));
        self::assertSame('First Name', EnumLabelFormatter::humanize('firstName'));
        self::assertSame('Draft', EnumLabelFormatter::humanize('draft'));
        self::assertSame('Dog Breeds', EnumLabelFormatter::humanize('Dog Breeds'));
        self::assertSame('iOS App', EnumLabelFormatter::humanize('iOS App'));
        self::assertSame('Api V2', EnumLabelFormatter::humanize('apiV2'));
        self::assertSame('Über Groß', EnumLabelFormatter::humanize('über_groß'));
        self::assertSame('Über Gross', EnumLabelFormatter::humanize('ÜBER_GROSS'));
        self::assertSame('Über Uns', EnumLabelFormatter::humanize('Über Uns'));
        self::assertSame('___', EnumLabelFormatter::humanize('___'));
        self::assertSame('Hello', EnumLabelFormatter::humanize('  _hello_  '));
    }
}
