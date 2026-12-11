<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Form\EntityReferenceOptions;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormViewBuilder;
use PHPUnit\Framework\TestCase;

final class FormViewBuilderTest extends TestCase
{
    public function testBuildsNamesPrefixesIdsSlugSourceAndUnconditionallyWipesPasswords(): void
    {
        $builder = new FormViewBuilder(defaultScope: 'site');

        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text', placeholder: 'Post title', autocomplete: 'off'),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
            new FormFieldDescriptor('password', 'Password', 'string', 'password', required: true, defaultValue: 'default-secret'),
            new FormFieldDescriptor('pins', 'Pins', 'string', 'password', multiple: true, cardinality: -1),
            new FormFieldDescriptor('author', 'Author', 'entity_reference', 'text', targetEntityType: 'content'),
        ];

        // Flat fieldNamePrefix '' and custom idPrefix 'reg_'
        $views = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'title' => 'Hello',
                'password' => 'super-secret-123',
                'pins' => ['1234', '5678'],
                'author' => 'ent_legacy',
            ],
            fieldErrors: ['password' => ['Too short']],
            isRawSubmission: true,
            referenceOptions: [
                'author' => EntityReferenceOptions::select([
                    ['value' => 'ent_1', 'label' => 'Ada'],
                ]),
            ],
            labelTemplate: '{title}',
            autoSlug: true,
            fieldNamePrefix: '',
            idPrefix: 'reg_',
        );

        self::assertSame('title', $views[0]['input_name']);
        self::assertSame('title[]', $views[0]['item_input_name']);
        self::assertSame('reg_title', $views[0]['input_id']);
        self::assertSame('Post title', $views[0]['placeholder']);
        self::assertSame('off', $views[0]['autocomplete']);

        // slug_source_id respects custom idPrefix!
        self::assertSame('reg_title', $views[1]['slug_source_id']);

        // Password safety invariant: NEVER echoed on raw submission or default value
        self::assertSame('', $views[2]['value']);
        self::assertSame(['Too short'], $views[2]['errors']);
        self::assertSame([''], $views[3]['values']);

        // Select reference preserves unknown current value
        self::assertSame('ent_legacy', $views[4]['reference_options'][0]['value']);
        self::assertSame('ent_legacy (current value)', $views[4]['reference_options'][0]['label']);

        // Prefixed fieldNamePrefix 'contact'
        $prefixed = $builder->buildFieldViews(
            descriptors: [$descriptors[0]],
            fieldNamePrefix: 'contact',
            idPrefix: 'contact_',
        );
        self::assertSame('contact[title]', $prefixed[0]['input_name']);
        self::assertSame('contact[title][]', $prefixed[0]['item_input_name']);
        self::assertSame('contact_title', $prefixed[0]['input_id']);
    }

    public function testDelegatedNullFormatForFormFallsBackToBooleanColorJsonAndRepeaterFormatting(): void
    {
        $delegatingWidget = new class implements ContextAwareFieldFormWidgetInterface, RepeaterItemFieldFormWidgetInterface {
            public int $formatCalls = 0;

            public function supports(string $fieldType): bool
            {
                return false;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                return $context->scope === 'admin';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'text';
            }

            public function template(): ?string
            {
                return null;
            }

            public function itemTemplate(): string
            {
                return '@admin/item.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
            {
                $this->formatCalls++;

                return null;
            }
        };

        $builder = new FormViewBuilder([$delegatingWidget], defaultScope: 'site');
        $descriptors = [
            new FormFieldDescriptor('enabled', 'Enabled', 'boolean', 'checkbox'),
            new FormFieldDescriptor('accent', 'Accent', 'color', 'color'),
            new FormFieldDescriptor('payload', 'Payload', 'json', 'json'),
            new FormFieldDescriptor('published_at', 'Published', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('items', 'Items', 'json', 'json', multiple: true, cardinality: -1),
        ];

        $views = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'enabled' => true,
                'accent' => '#AABBCC',
                'payload' => ['a' => 1],
                'published_at' => '2026-12-11T14:30:00Z',
                'items' => [['x' => 1]],
            ],
            scope: 'admin',
        );

        self::assertTrue($views[0]['has_custom_widget']);
        self::assertTrue($views[0]['checked']);
        self::assertSame('1', $views[0]['value']);

        self::assertTrue($views[1]['has_custom_widget']);
        self::assertTrue($views[1]['color_enabled']);
        self::assertSame('#aabbcc', $views[1]['value']);

        self::assertStringContainsString('"a": 1', $views[2]['value']);
        self::assertSame('2026-12-11T14:30:00', $views[3]['value']);
        self::assertSame('@admin/item.html.twig', $views[4]['widget_item_template']);
        self::assertStringContainsString('"x": 1', $views[4]['values'][0]);

        // Ensure formatForForm() is called at most once per scalar/item value
        self::assertSame(5, $delegatingWidget->formatCalls);

        // Site scope: admin widget does not match
        $siteViews = $builder->buildFieldViews($descriptors, ['enabled' => true]);
        self::assertFalse($siteViews[0]['has_custom_widget']);
        self::assertNull($siteViews[4]['widget_item_template']);
    }

    public function testCustomWidgetFormatForFormOverridesDefaultFormatting(): void
    {
        $widget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'money';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@money/input.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_array($value) && is_int($value['amount'] ?? null)
                    ? sprintf('%.2f', $value['amount'] / 100)
                    : '';
            }
        };

        $builder = new FormViewBuilder([$widget]);
        $descriptor = new FormFieldDescriptor('price', 'Price', 'money', 'text');

        $stored = $builder->buildFieldViews([$descriptor], ['price' => ['amount' => 1995]]);
        self::assertSame('19.95', $stored[0]['value']);

        $raw = $builder->buildFieldViews([$descriptor], ['price' => 'bad-money'], isRawSubmission: true);
        self::assertSame('bad-money', $raw[0]['value']);
    }

    public function testMapsValidationExceptionAndEntityExceptionErrors(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('email', 'Email', 'email', 'email'),
            new FormFieldDescriptor('title', 'Title', 'string', 'text'),
        ];

        $validationException = ValidationException::fromResult(ValidationResult::invalid([
            new ValidationError('/fields/email', 'Invalid email.', 'format'),
            new ValidationError('/title', 'Required.', 'required'),
            new ValidationError('/other', 'Other issue.', 'custom'),
            new ValidationError('', 'General failure.', 'custom'),
        ]));

        $mapped = $builder->mapValidationException($validationException, $descriptors);
        self::assertSame(['email' => ['Invalid email.'], 'title' => ['Required.']], $mapped['field_errors']);
        self::assertSame(['/other: Other issue.', 'General failure.'], $mapped['form_errors']);

        // EntityException patterns
        $bundleError = new EntityException('Entity fields validation failed for "article": /fields/email: Bad email; General error');
        $mappedEntity1 = $builder->mapEntityException($bundleError, $descriptors);
        self::assertSame(['email' => ['Bad email']], $mappedEntity1['field_errors']);
        self::assertSame(['General error'], $mappedEntity1['form_errors']);

        $fieldError = new EntityException('Field "title[0]" validation failed: Too long');
        $mappedEntity2 = $builder->mapEntityException($fieldError, $descriptors);
        self::assertSame(['title' => ['Too long']], $mappedEntity2['field_errors']);

        $refError = new EntityException('Entity reference field "title" target not found.');
        $mappedEntity3 = $builder->mapEntityException($refError, $descriptors);
        self::assertSame(['title' => ['Entity reference field "title" target not found.']], $mappedEntity3['field_errors']);

        $unknownError = new EntityException('Something unexpected.');
        $mappedEntity4 = $builder->mapEntityException($unknownError, $descriptors);
        self::assertSame([], $mappedEntity4['field_errors']);
        self::assertSame(['Something unexpected.'], $mappedEntity4['form_errors']);
    }

    public function testRejectsInvalidScope(): void
    {
        try {
            new FormViewBuilder(defaultScope: 'Bad-Scope');
            self::fail('Expected FormException for invalid defaultScope.');
        } catch (FormException $exception) {
            self::assertStringContainsString('Invalid form scope', $exception->getMessage());
        }

        $builder = new FormViewBuilder();
        $this->expectException(FormException::class);
        $builder->buildFieldViews([], scope: 'Bad!');
    }
}
