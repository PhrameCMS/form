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

    public function testUnescapesRfc6901PointersAndHandlesMultilineEntityErrors(): void
    {
        $builder = new FormViewBuilder();
        $descriptors = [
            new FormFieldDescriptor('a/b~c', 'Special', 'string', 'text'),
            new FormFieldDescriptor('k~1v', 'Order', 'string', 'text'),
            new FormFieldDescriptor('title', 'Title', 'string', 'text'),
        ];

        $validation = ValidationException::fromResult(ValidationResult::invalid([
            new ValidationError('/a~1b~0c', 'Direct escaped', 'custom'),
            new ValidationError('/fields/a~1b~0c', 'Nested escaped', 'custom'),
            new ValidationError('/k~01v', 'RFC 6901 order', 'custom'),
            new ValidationError('/fields', 'Missing nested segment', 'custom'),
            new ValidationError('/', 'Root slash only', 'custom'),
        ]));

        $mapped = $builder->mapValidationException($validation, $descriptors);
        self::assertSame([
            'a/b~c' => ['Direct escaped', 'Nested escaped'],
            'k~1v' => ['RFC 6901 order'],
        ], $mapped['field_errors']);
        self::assertSame(['/fields: Missing nested segment', '/: Root slash only'], $mapped['form_errors']);

        // Multiline EntityException messages, whitespace trimming, and "for field" pattern
        $multiLineBundle = new EntityException(
            "Entity fields validation failed for \"article\":   /fields/a~1b~0c:   Line 1\nLine 2  ;   ; /title:  Trimmed  ",
        );
        $mappedMulti = $builder->mapEntityException($multiLineBundle, $descriptors);
        self::assertSame([
            'a/b~c' => ["Line 1\nLine 2"],
            'title' => ['Trimmed'],
        ], $mappedMulti['field_errors']);
        self::assertSame([], $mappedMulti['form_errors']);

        $multiLineField = new EntityException("Field \"title\" validation failed:   Line A\nLine B  ");
        $mappedField = $builder->mapEntityException($multiLineField, $descriptors);
        self::assertSame(['title' => ["Line A\nLine B"]], $mappedField['field_errors']);

        $forField = new EntityException('Invalid value for field "title".');
        $mappedForField = $builder->mapEntityException($forField, $descriptors);
        self::assertSame(['title' => ['Invalid value for field "title".']], $mappedForField['field_errors']);

        // Only form errors (no field errors) and only field errors (no form errors) do not append fallback message
        $onlyField = ValidationException::fromResult(ValidationResult::invalid([
            new ValidationError('/title', 'Bad title', 'required'),
        ]));
        self::assertSame(['field_errors' => ['title' => ['Bad title']], 'form_errors' => []], $builder->mapValidationException($onlyField, $descriptors));

        $onlyForm = ValidationException::fromResult(ValidationResult::invalid([
            new ValidationError('', 'Top level', 'custom'),
        ]));
        self::assertSame(['field_errors' => [], 'form_errors' => ['Top level']], $builder->mapValidationException($onlyForm, $descriptors));
    }

    public function testColorStatesCheckboxWidgetsSlugSourceRulesMultiValuesAndPrettyJson(): void
    {
        $checkboxWidget = new class implements FieldFormWidgetInterface, RepeaterItemFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'custom_toggle' || $fieldType === 'blank_item_tpl';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'checkbox';
            }

            public function template(): ?string
            {
                return null;
            }

            public function itemTemplate(): string
            {
                return '   ';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                if ($descriptor->fieldType === 'blank_item_tpl') {
                    return 'formatted:' . (is_string($value) ? $value : '');
                }

                return $value === 'yes' ? '1' : '0';
            }
        };

        $trimmedItemWidget = new class implements FieldFormWidgetInterface, RepeaterItemFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'padded_item';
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
                return '  @custom/item.html.twig  ';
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

        $builder = new FormViewBuilder([$checkboxWidget, $trimmedItemWidget]);

        $descriptors = [
            new FormFieldDescriptor('headline', 'Headline', 'string', 'text', schemaType: 'string', minLength: 2, maxLength: 100),
            new FormFieldDescriptor('name', 'Name', 'string', 'text', defaultValue: 'Fallback Name'),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
            new FormFieldDescriptor('slug_multi', 'Multi Slug', 'slug', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('slug_custom', 'Custom Slug', 'slug', 'text', widgetTemplate: '@custom/slug.html.twig'),
            new FormFieldDescriptor('color_enabled_arr', 'Color1', 'color', 'color'),
            new FormFieldDescriptor('color_disabled_arr', 'Color2', 'color', 'color'),
            new FormFieldDescriptor('color_missing_flag', 'Color3', 'color', 'color'),
            new FormFieldDescriptor('color_blank', 'Color4', 'color', 'color'),
            new FormFieldDescriptor('color_multi', 'Color5', 'color', 'color', multiple: true, cardinality: -1),
            new FormFieldDescriptor('toggle_on', 'Toggle On', 'custom_toggle', 'checkbox'),
            new FormFieldDescriptor('toggle_off', 'Toggle Off', 'custom_toggle', 'checkbox'),
            new FormFieldDescriptor('non_bool_chk', 'NB Chk', 'string', 'checkbox'),
            new FormFieldDescriptor('meta', 'Meta', 'json', 'json'),
            new FormFieldDescriptor('custom_json', 'Custom JSON', 'custom_data', 'json'),
            new FormFieldDescriptor('multi_empty', 'Multi Empty', 'string', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('multi_assoc', 'Multi Assoc', 'string', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('multi_scalar', 'Multi Scalar', 'string', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('multi_raw_widget', 'Multi Raw', 'blank_item_tpl', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('padded', 'Padded', 'padded_item', 'text', multiple: true, cardinality: -1),
            new FormFieldDescriptor('ref_sel', 'Ref', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['article'], textFormat: null, multiple: true, cardinality: -1),
            new FormFieldDescriptor('body', 'Body', 'text', 'textarea', textFormat: 'markdown'),
        ];

        $views = $builder->buildFieldViews(
            descriptors: $descriptors,
            values: [
                'headline' => 'Hello',
                'slug' => 'existing',
                'color_enabled_arr' => ['enabled' => '1', 'value' => '#AABBCC'],
                'color_disabled_arr' => ['enabled' => '0', 'value' => '#AABBCC'],
                'color_missing_flag' => ['value' => '#AABBCC'],
                'color_blank' => '   ',
                'color_multi' => ['#AABBCC'],
                'toggle_on' => 'yes',
                'toggle_off' => 'no',
                'non_bool_chk' => '1',
                'meta' => ['url' => 'https://example.com/a/b', 'city' => 'Café'],
                'custom_json' => '{"raw":true}',
                'multi_empty' => [],
                'multi_assoc' => [2 => 'first', 7 => 'second'],
                'multi_scalar' => 'solo',
                'multi_raw_widget' => ['raw-item'],
                'padded' => ['p1'],
                'ref_sel' => ['   ', 'ent_1', 'ent_unknown', 'ent_unknown'],
            ],
            isRawSubmission: false,
            referenceOptions: [
                'ref_sel' => EntityReferenceOptions::select([
                    ['value' => 'ent_1', 'label' => 'First'],
                    ['value' => 'ent_2', 'label' => 'Second'],
                ]),
            ],
            labelTemplate: '{headline}',
            autoSlug: false,
        );

        $byName = [];
        foreach ($views as $view) {
            $byName[$view['name']] = $view;
        }

        // Verify metadata keys
        self::assertSame('string', $byName['headline']['schema_type']);
        self::assertSame(2, $byName['headline']['min_length']);
        self::assertSame(100, $byName['headline']['max_length']);
        self::assertFalse($byName['headline']['checked']);
        self::assertFalse($byName['headline']['color_enabled']);
        self::assertSame('content', $byName['ref_sel']['target_entity_type']);
        self::assertSame(['article'], $byName['ref_sel']['target_bundles']);
        self::assertSame('markdown', $byName['body']['text_format']);

        // Default value applied when not raw submission
        self::assertSame('Fallback Name', $byName['name']['value']);

        // Slug source rules: autoSlug=false + non-empty slug => null; multiple & custom template => null
        self::assertNull($byName['slug']['slug_source_id']);
        self::assertNull($byName['slug_multi']['slug_source_id']);
        self::assertNull($byName['slug_custom']['slug_source_id']);

        // Color states
        self::assertSame('#aabbcc', $byName['color_enabled_arr']['value']);
        self::assertTrue($byName['color_enabled_arr']['color_enabled']);
        self::assertFalse($byName['color_enabled_arr']['checked']);
        self::assertSame('', $byName['color_disabled_arr']['value']);
        self::assertFalse($byName['color_disabled_arr']['color_enabled']);
        self::assertSame('', $byName['color_missing_flag']['value']);
        self::assertFalse($byName['color_missing_flag']['color_enabled']);
        self::assertSame('', $byName['color_blank']['value']);
        self::assertFalse($byName['color_blank']['color_enabled']);
        self::assertSame(['#aabbcc'], $byName['color_multi']['values']);

        // Custom checkbox widget & non-boolean checkbox input
        self::assertSame('1', $byName['toggle_on']['value']);
        self::assertTrue($byName['toggle_on']['checked']);
        self::assertFalse($byName['toggle_on']['color_enabled']);
        self::assertSame('0', $byName['toggle_off']['value']);
        self::assertFalse($byName['toggle_off']['checked']);
        self::assertTrue($byName['non_bool_chk']['checked']);
        self::assertFalse($byName['non_bool_chk']['color_enabled']);

        // Pretty JSON preserves unescaped slashes & unicode
        self::assertStringContainsString('https://example.com/a/b', $byName['meta']['value']);
        self::assertStringContainsString('Café', $byName['meta']['value']);
        self::assertSame('{"raw":true}', $byName['custom_json']['value']);

        // Multi-value edge cases & widget item templates
        self::assertSame([''], $byName['multi_empty']['values']);
        self::assertSame(['first', 'second'], $byName['multi_assoc']['values']);
        self::assertSame(['solo'], $byName['multi_scalar']['values']);
        self::assertSame(['formatted:raw-item'], $byName['multi_raw_widget']['values']);
        self::assertNull($byName['multi_raw_widget']['widget_item_template']);
        self::assertSame('@custom/item.html.twig', $byName['padded']['widget_item_template']);

        // Preserved reference options keep all original options, skip blank & already-known, dedupe unknown
        self::assertSame([
            ['value' => 'ent_unknown', 'label' => 'ent_unknown (current value)'],
            ['value' => 'ent_1', 'label' => 'First'],
            ['value' => 'ent_2', 'label' => 'Second'],
        ], $byName['ref_sel']['reference_options']);

        // Raw submission preserves raw color string, skips defaultValue, skips widget formatForForm on multi-value raw string
        $rawViews = $builder->buildFieldViews(
            descriptors: [
                $descriptors[1], // name (has defaultValue)
                $descriptors[2], // slug (empty -> gets fallback slug_source_id 'field_name')
                $descriptors[5], // color_enabled_arr
                $descriptors[9], // color_multi
                $descriptors[18], // multi_raw_widget
            ],
            values: [
                'color_enabled_arr' => ['enabled' => '1', 'value' => '#AABBCC'],
                'color_multi' => ['#AABBCC'],
                'multi_raw_widget' => ['raw-kept'],
            ],
            isRawSubmission: true,
        );
        self::assertSame('', $rawViews[0]['value']);
        self::assertSame('field_name', $rawViews[1]['slug_source_id']);
        self::assertSame('#AABBCC', $rawViews[2]['value']);
        self::assertTrue($rawViews[2]['color_enabled']);
        self::assertSame(['#AABBCC'], $rawViews[3]['values']);
        self::assertSame(['raw-kept'], $rawViews[4]['values']);
    }
}
