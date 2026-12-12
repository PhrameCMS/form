<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Field\Type\ColorFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\SchemaFormMapper;
use PHPUnit\Framework\TestCase;

final class SchemaFormMapperTest extends TestCase
{
    public function testMapsStandaloneJsonSchemaAndInfersTypesOrderingAndHints(): void
    {
        $mapper = new SchemaFormMapper(defaultScope: 'site');

        $schema = [
            'type' => 'object',
            'x-phrame-label-template' => '{headline}',
            'required' => ['headline', 'email'],
            'properties' => [
                'zeta' => ['type' => 'string', 'maxLength' => 50, 'x-phrame-placeholder' => 'Zeta', 'x-phrame-autocomplete' => ' off '],
                'bad_hints' => ['type' => 'string', 'maxLength' => 50, 'x-phrame-placeholder' => "bad\nline", 'x-phrame-autocomplete' => '   '],
                'headline' => ['type' => 'string', 'maxLength' => 120, 'title' => 'Headline'],
                'slug' => ['type' => 'string', 'pattern' => SlugFieldType::JSON_SCHEMA_PATTERN],
                'body' => ['type' => 'string', 'x-phrame-text-format' => 'markdown'],
                'count' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                'price' => ['type' => 'number', 'minimum' => 0.5],
                'active' => ['type' => 'boolean', 'default' => true],
                'published_at' => ['type' => 'string', 'format' => 'date-time'],
                'website' => ['type' => 'string', 'format' => 'uri'],
                'email' => ['type' => 'string', 'format' => 'email'],
                'accent' => ['type' => 'string', 'pattern' => ColorFieldType::JSON_SCHEMA_PATTERN],
                'meta' => ['type' => 'object'],
                'author' => ['type' => 'string', 'x-target-entity-type' => 'content', 'x-target-bundles' => ['author', 'editor']],
                'tags' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'string', 'maxLength' => 40]],
                'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
                'pinned' => ['type' => 'string', 'maxLength' => 20, 'x-phrame-weight' => -10],
            ],
        ];

        $descriptors = $mapper->mapFields($schema);
        $byName = [];
        foreach ($descriptors as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        // Ordering: weight (-10 pinned) -> x-phrame-label-template (headline) -> editorial lead (slug, body) -> alphabetical
        self::assertSame('pinned', $descriptors[0]->name);
        self::assertSame('headline', $descriptors[1]->name);
        self::assertSame('slug', $descriptors[2]->name);
        self::assertSame('body', $descriptors[3]->name);

        self::assertSame('Zeta', $byName['zeta']->placeholder);
        self::assertSame('off', $byName['zeta']->autocomplete);
        self::assertNull($byName['bad_hints']->placeholder);
        self::assertNull($byName['bad_hints']->autocomplete);

        self::assertSame('text', $byName['body']->fieldType);
        self::assertSame('textarea', $byName['body']->inputType);
        self::assertSame('markdown', $byName['body']->textFormat);
        self::assertSame('integer', $byName['count']->fieldType);
        self::assertSame('number', $byName['count']->inputType);
        self::assertSame('float', $byName['price']->fieldType);
        self::assertSame('boolean', $byName['active']->fieldType);
        self::assertSame('checkbox', $byName['active']->inputType);
        self::assertSame('datetime', $byName['published_at']->fieldType);
        self::assertSame('datetime-local', $byName['published_at']->inputType);
        self::assertSame('url', $byName['website']->fieldType);
        self::assertSame('email', $byName['email']->fieldType);
        self::assertTrue($byName['email']->required);
        self::assertSame('color', $byName['accent']->fieldType);
        self::assertSame('json', $byName['meta']->fieldType);
        self::assertSame('entity_reference', $byName['author']->fieldType);
        self::assertSame('content', $byName['author']->targetEntityType);
        self::assertSame(['author', 'editor'], $byName['author']->targetBundles);
        self::assertTrue($byName['tags']->multiple);
        self::assertSame(5, $byName['tags']->cardinality);
        self::assertSame(['draft', 'published'], $byName['status']->enumOptions);
    }

    public function testScopedWidgetSelectionAndDelegatedCoercionOnSingleAndMultipleFields(): void
    {
        $adminMarkdownWidget = new class implements ContextAwareFieldFormWidgetInterface {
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
                return '@admin/widgets/markdown.html.twig';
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

        $customMoneyWidget = new class implements FieldFormWidgetInterface {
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
                return '@money/widget.html.twig';
            }

            public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
            {
                if (!is_string($rawValue) || trim($rawValue) === '') {
                    return FieldCoercionResult::empty();
                }

                if (!is_numeric(trim($rawValue))) {
                    return FieldCoercionResult::errors([
                        new ValidationError(path: $path, message: 'Invalid amount', keyword: 'format'),
                    ]);
                }

                return FieldCoercionResult::value(['amount' => (int) trim($rawValue), 'currency' => 'EUR']);
            }

            public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string
            {
                return is_array($value) && is_int($value['amount'] ?? null) ? (string) $value['amount'] : '';
            }
        };

        $mapper = new SchemaFormMapper([$adminMarkdownWidget, $customMoneyWidget], defaultScope: 'site');
        $schema = [
            'type' => 'object',
            'properties' => [
                'body' => ['type' => 'string', 'x-phrame-text-format' => 'markdown'],
                'notes' => ['type' => 'array', 'items' => ['type' => 'string', 'x-phrame-text-format' => 'markdown']],
            ],
        ];

        // Site scope: admin markdown widget MUST NOT match
        $siteDescriptors = $mapper->mapFields($schema);
        self::assertNull($siteDescriptors[0]->widgetTemplate);
        self::assertNull($siteDescriptors[1]->widgetTemplate);

        // Admin scope: admin markdown widget matches AND delegates coercion to built-in string/LF coercion
        $adminDescriptors = $mapper->mapFields($schema, scope: 'admin');
        self::assertSame('@admin/widgets/markdown.html.twig', $adminDescriptors[0]->widgetTemplate);
        self::assertSame('@admin/widgets/markdown.html.twig', $adminDescriptors[1]->widgetTemplate);

        $coerced = $mapper->coerceSubmission(
            descriptors: $adminDescriptors,
            submitted: [
                'body' => "Line 1\r\nLine 2\rLine 3",
                'notes' => ["Note A\r\nMore", '   ', "Note B\rEnd"],
            ],
            scope: 'admin',
        );
        self::assertSame("Line 1\nLine 2\nLine 3", $coerced['body']);
        self::assertSame(["Note A\nMore", "Note B\nEnd"], $coerced['notes']);

        // Standalone widget inputType() works with null storage/instance + entity-backed money field coercion
        $moneyStorage = new FieldStorageDefinition(entityType: 'content', name: 'price', type: 'money', cardinality: 1);
        $moneyInstance = new FieldInstanceDefinition(entityType: 'content', bundle: 'product', fieldName: 'price', label: 'Price', required: false);
        $moneyDescriptors = $mapper->mapFields(
            ['type' => 'object', 'properties' => ['price' => ['type' => 'object']]],
            instances: [$moneyInstance],
            storages: [$moneyStorage],
        );
        self::assertSame('text', $moneyDescriptors[0]->inputType);
        self::assertSame('@money/widget.html.twig', $moneyDescriptors[0]->widgetTemplate);

        $moneyCoerced = $mapper->coerceSubmission($moneyDescriptors, ['price' => '2500']);
        self::assertSame(['price' => ['amount' => 2500, 'currency' => 'EUR']], $moneyCoerced);

        $emptyMoney = $mapper->coerceFullUpdateSubmission($moneyDescriptors, ['price' => '']);
        self::assertSame(['price' => null], $emptyMoney);

        try {
            $mapper->coerceSubmission($moneyDescriptors, ['price' => 'nope']);
            self::fail('Expected ValidationException for invalid money.');
        } catch (ValidationException $exception) {
            self::assertSame('/price', $exception->errors()[0]->path);
        }
    }

    public function testCoercesAllBuiltInTypesFullUpdateAndValidationErrors(): void
    {
        $mapper = new SchemaFormMapper();

        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text', required: true),
            new FormFieldDescriptor('age', 'Age', 'integer', 'number'),
            new FormFieldDescriptor('rating', 'Rating', 'float', 'number'),
            new FormFieldDescriptor('featured', 'Featured', 'boolean', 'checkbox'),
            new FormFieldDescriptor('published_at', 'Published', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('meta', 'Meta', 'json', 'json'),
            new FormFieldDescriptor('website', 'Website', 'url', 'url'),
            new FormFieldDescriptor('email', 'Email', 'email', 'email'),
            new FormFieldDescriptor('color', 'Color', 'color', 'color'),
            new FormFieldDescriptor('slug', 'Slug', 'slug', 'text'),
            new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: -1),
        ];

        $coerced = $mapper->coerceSubmission($descriptors, [
            'title' => "Hello\r\nWorld",
            'age' => '42',
            'rating' => '4.5',
            'featured' => '1',
            'published_at' => '2026-12-11T14:30',
            'meta' => '{"ok": true}',
            'website' => 'https://example.com/path',
            'email' => 'ada@example.com',
            'color' => ['enabled' => '1', 'value' => '#AABBCC'],
            'slug' => '  hello-world  ',
            'tags' => "php\r\ncms\n\n",
        ]);

        self::assertSame("Hello\nWorld", $coerced['title']);
        self::assertSame(42, $coerced['age']);
        self::assertSame(4.5, $coerced['rating']);
        self::assertTrue($coerced['featured']);
        self::assertSame('2026-12-11T14:30:00Z', $coerced['published_at']);
        self::assertSame(['ok' => true], $coerced['meta']);
        self::assertSame('https://example.com/path', $coerced['website']);
        self::assertSame('ada@example.com', $coerced['email']);
        self::assertSame('#aabbcc', $coerced['color']);
        self::assertSame('hello-world', $coerced['slug']);
        self::assertSame(['php', 'cms'], $coerced['tags']);

        // Disabled optional color becomes null on full update; missing required title fails
        try {
            $mapper->coerceFullUpdateSubmission($descriptors, [
                'title' => '',
                'color' => ['enabled' => '0', 'value' => '#000000'],
            ]);
            self::fail('Expected ValidationException for missing required title.');
        } catch (ValidationException $exception) {
            self::assertSame('/title', $exception->errors()[0]->path);
        }

        // Valid full update clears optional fields to null and unchecked boolean to false
        $updated = $mapper->coerceFullUpdateSubmission($descriptors, [
            'title' => 'Updated',
            'color' => ['enabled' => '0', 'value' => '#000000'],
        ]);
        self::assertSame('Updated', $updated['title']);
        self::assertNull($updated['age']);
        self::assertFalse($updated['featured']);
        self::assertNull($updated['color']);
        self::assertNull($updated['tags']);

        // Invalid values collect errors across fields
        try {
            $mapper->coerceSubmission($descriptors, [
                'title' => 'Ok',
                'age' => '3.14',
                'rating' => 'NaN',
                'featured' => 'maybe',
                'meta' => 'not-json',
                'website' => 'javascript:alert(1)',
                'email' => 'not-an-email',
                'color' => '#fff',
            ]);
            self::fail('Expected ValidationException for invalid field types.');
        } catch (ValidationException $exception) {
            $paths = array_map(static fn(ValidationError $e): string => $e->path, $exception->errors());
            self::assertContains('/age', $paths);
            self::assertContains('/rating', $paths);
            self::assertContains('/featured', $paths);
            self::assertContains('/meta', $paths);
            self::assertContains('/website', $paths);
            self::assertContains('/email', $paths);
            self::assertContains('/color', $paths);
        }
    }

    public function testCoercesEdgeCasesFallbackTypesUnionSchemasAndMultiValueWidgets(): void
    {
        $mapper = new SchemaFormMapper();

        // Union schema types & array-wrapper without maxItems (unlimited)
        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'nullable_obj' => ['type' => ['object', 'null']],
                'nullable_arr' => ['type' => ['array', 'null']],
                'nullable_num' => ['type' => ['number', 'null']],
                'nullable_int' => ['type' => ['integer', 'null']],
                'nullable_bool' => ['type' => ['boolean', 'null']],
                'nullable_str' => ['type' => ['string', 'null']],
                'long_text' => ['type' => 'string', 'maxLength' => 500],
                'md_media' => ['type' => 'string', 'contentMediaType' => 'text/markdown'],
                'unlimited_list' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ]);
        $byName = [];
        foreach ($descriptors as $d) {
            $byName[$d->name] = $d;
        }
        self::assertSame('object', $byName['nullable_obj']->schemaType);
        self::assertSame('json', $byName['nullable_obj']->fieldType);
        self::assertSame('json', $byName['nullable_obj']->inputType);

        self::assertSame('array', $byName['nullable_arr']->schemaType);
        self::assertSame('json', $byName['nullable_arr']->fieldType);
        self::assertSame('json', $byName['nullable_arr']->inputType);
        self::assertFalse($byName['nullable_arr']->multiple);

        self::assertSame('number', $byName['nullable_num']->schemaType);
        self::assertSame('float', $byName['nullable_num']->fieldType);
        self::assertSame('number', $byName['nullable_num']->inputType);

        self::assertSame('integer', $byName['nullable_int']->schemaType);
        self::assertSame('integer', $byName['nullable_int']->fieldType);
        self::assertSame('number', $byName['nullable_int']->inputType);

        self::assertSame('boolean', $byName['nullable_bool']->schemaType);
        self::assertSame('boolean', $byName['nullable_bool']->fieldType);
        self::assertSame('checkbox', $byName['nullable_bool']->inputType);

        self::assertSame('string', $byName['nullable_str']->schemaType);
        self::assertSame('text', $byName['nullable_str']->fieldType);
        self::assertSame('textarea', $byName['nullable_str']->inputType);

        self::assertSame('text', $byName['long_text']->fieldType);
        self::assertSame('markdown', $byName['md_media']->textFormat);
        self::assertSame(-1, $byName['unlimited_list']->cardinality);

        // Custom field types falling through coerceFallbackValue (with schemaType and with schemaType: null)
        $customDescriptors = [
            new FormFieldDescriptor('c_obj', 'Obj', 'custom_obj', 'json', schemaType: 'object'),
            new FormFieldDescriptor('c_int', 'Int', 'custom_int', 'number', schemaType: 'integer'),
            new FormFieldDescriptor('c_num', 'Num', 'custom_num', 'number', schemaType: 'number'),
            new FormFieldDescriptor('c_bool', 'Bool', 'custom_bool', 'checkbox', schemaType: 'boolean'),
            new FormFieldDescriptor('c_str', 'Str', 'custom_str', 'text', schemaType: 'string'),
            new FormFieldDescriptor('c_null_json', 'NJ', 'custom_nj', 'json', schemaType: null),
            new FormFieldDescriptor('c_null_num', 'NN', 'custom_nn', 'number', schemaType: null),
            new FormFieldDescriptor('c_null_chk', 'NC', 'custom_nc', 'checkbox', schemaType: null),
            new FormFieldDescriptor('c_null_txt', 'NT', 'custom_nt', 'text', schemaType: null),
            new FormFieldDescriptor('dt_sec', 'DT Sec', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('dt_iso', 'DT ISO', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('json_list', 'JSON List', 'json', 'json', multiple: true, cardinality: -1),
        ];

        $coerced = $mapper->coerceSubmission($customDescriptors, [
            'c_obj' => '{"a":1}',
            'c_int' => 7,
            'c_num' => '2.5',
            'c_bool' => 1,
            'c_str' => 'plain',
            'c_null_json' => ['already' => true],
            'c_null_num' => 3.5,
            'c_null_chk' => 'true',
            'c_null_txt' => 'hello',
            'dt_sec' => '2026-12-11t14:30:45',
            'dt_iso' => '2026-12-11T14:30:45+01:00',
            'json_list' => '{"k":"v"}',
        ]);

        self::assertSame(['a' => 1], $coerced['c_obj']);
        self::assertSame(7, $coerced['c_int']);
        self::assertSame(2.5, $coerced['c_num']);
        self::assertTrue($coerced['c_bool']);
        self::assertSame('plain', $coerced['c_str']);
        self::assertSame(['already' => true], $coerced['c_null_json']);
        self::assertSame(3.5, $coerced['c_null_num']);
        self::assertTrue($coerced['c_null_chk']);
        self::assertSame('hello', $coerced['c_null_txt']);
        self::assertSame('2026-12-11T14:30:45Z', $coerced['dt_sec']);
        self::assertSame('2026-12-11T14:30:45+01:00', $coerced['dt_iso']);
        self::assertSame([['k' => 'v']], $coerced['json_list']);

        // Error edge cases: non-string / control chars / scalar json / bad color array
        $errorDescriptors = [
            new FormFieldDescriptor('url_ctl', 'URL', 'url', 'url'),
            new FormFieldDescriptor('url_type', 'URL2', 'url', 'url'),
            new FormFieldDescriptor('email_ctl', 'Email', 'email', 'email'),
            new FormFieldDescriptor('email_type', 'Email2', 'email', 'email'),
            new FormFieldDescriptor('color_ctl', 'Color', 'color', 'color'),
            new FormFieldDescriptor('color_arr_bad', 'Color2', 'color', 'color'),
            new FormFieldDescriptor('color_arr_flag', 'Color3', 'color', 'color'),
            new FormFieldDescriptor('dt_type', 'DT', 'datetime', 'datetime-local'),
            new FormFieldDescriptor('json_scalar', 'JS', 'json', 'json'),
            new FormFieldDescriptor('json_type', 'JT', 'json', 'json'),
            new FormFieldDescriptor('slug_type', 'ST', 'slug', 'text'),
            new FormFieldDescriptor('str_type', 'STRT', 'string', 'text'),
        ];

        try {
            $mapper->coerceSubmission($errorDescriptors, [
                'url_ctl' => "https://example.com\n",
                'url_type' => 123,
                'email_ctl' => "a@b.com\n",
                'email_type' => 123,
                'color_ctl' => "#112233\n",
                'color_arr_bad' => ['foo' => 'bar'],
                'color_arr_flag' => ['enabled' => 'maybe', 'value' => '#112233'],
                'dt_type' => 123,
                'json_scalar' => '"just-a-string"',
                'json_type' => 123,
                'slug_type' => ['bad'],
                'str_type' => ['bad'],
            ]);
            self::fail('Expected ValidationException for malformed submissions.');
        } catch (ValidationException $exception) {
            self::assertCount(12, $exception->errors());
        }
    }

    public function testRejectsInvalidScope(): void
    {
        try {
            new SchemaFormMapper(defaultScope: 'Bad-Scope');
            self::fail('Expected FormException for invalid defaultScope.');
        } catch (FormException $exception) {
            self::assertStringContainsString('Invalid form scope', $exception->getMessage());
        }

        $mapper = new SchemaFormMapper();
        $this->expectException(FormException::class);
        $mapper->mapFields(['type' => 'object', 'properties' => []], scope: 'Bad!');
    }

    public function testUnwrapsNullableUnionsPreservesMultiTypeUnionsAndCoercesValues(): void
    {
        $mapper = new SchemaFormMapper();

        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => [
                'nullable_short_str' => ['type' => ['string', 'null'], 'maxLength' => 40],
                'null_first_email' => ['type' => ['null', 'string'], 'format' => 'email'],
                'nullable_dt' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'nullable_url' => ['type' => ['string', 'null'], 'format' => 'uri'],
                'nullable_enum' => ['type' => ['string', 'null'], 'enum' => ['draft', 'published']],
                'nullable_slug' => ['type' => ['string', 'null'], 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'],
                'nullable_color' => ['type' => ['string', 'null'], 'pattern' => '^#[0-9a-fA-F]{6}$'],
                'nullable_ref' => ['type' => ['string', 'null'], 'x-target-entity-type' => 'node'],
                'null_first_int' => ['type' => ['null', 'integer']],
                'null_first_num' => ['type' => ['null', 'number']],
                'null_first_bool' => ['type' => ['null', 'boolean']],
                'nullable_tags' => [
                    'type' => ['array', 'null'],
                    'items' => ['type' => 'string', 'maxLength' => 30],
                    'maxItems' => 3,
                ],
                'null_first_ids' => [
                    'type' => ['null', 'array'],
                    'items' => ['type' => ['integer', 'null']],
                ],
                'multi_union' => ['type' => ['string', 'integer']],
                'multi_nullable_union' => ['type' => ['string', 'integer', 'null']],
                'only_null_union' => ['type' => ['null']],
                'non_string_union' => ['type' => ['string', 123]],
            ],
        ]);

        $byName = [];
        foreach ($descriptors as $descriptor) {
            $byName[$descriptor->name] = $descriptor;
        }

        self::assertSame('string', $byName['nullable_short_str']->fieldType);
        self::assertSame('text', $byName['nullable_short_str']->inputType);
        self::assertSame('string', $byName['nullable_short_str']->schemaType);

        self::assertSame('email', $byName['null_first_email']->fieldType);
        self::assertSame('email', $byName['null_first_email']->inputType);

        self::assertSame('datetime', $byName['nullable_dt']->fieldType);
        self::assertSame('datetime-local', $byName['nullable_dt']->inputType);

        self::assertSame('url', $byName['nullable_url']->fieldType);
        self::assertSame('url', $byName['nullable_url']->inputType);

        self::assertSame('string', $byName['nullable_enum']->fieldType);
        self::assertSame('text', $byName['nullable_enum']->inputType);
        self::assertSame(['draft', 'published'], $byName['nullable_enum']->enumOptions);

        self::assertSame('slug', $byName['nullable_slug']->fieldType);
        self::assertSame('text', $byName['nullable_slug']->inputType);

        self::assertSame('color', $byName['nullable_color']->fieldType);
        self::assertSame('color', $byName['nullable_color']->inputType);

        self::assertSame('entity_reference', $byName['nullable_ref']->fieldType);
        self::assertSame('text', $byName['nullable_ref']->inputType);
        self::assertSame('node', $byName['nullable_ref']->targetEntityType);

        self::assertSame('integer', $byName['null_first_int']->fieldType);
        self::assertSame('number', $byName['null_first_int']->inputType);

        self::assertSame('float', $byName['null_first_num']->fieldType);
        self::assertSame('number', $byName['null_first_num']->inputType);

        self::assertSame('boolean', $byName['null_first_bool']->fieldType);
        self::assertSame('checkbox', $byName['null_first_bool']->inputType);

        self::assertTrue($byName['nullable_tags']->multiple);
        self::assertSame(3, $byName['nullable_tags']->cardinality);
        self::assertSame('string', $byName['nullable_tags']->fieldType);
        self::assertSame('text', $byName['nullable_tags']->inputType);

        self::assertTrue($byName['null_first_ids']->multiple);
        self::assertSame(-1, $byName['null_first_ids']->cardinality);
        self::assertSame('integer', $byName['null_first_ids']->fieldType);
        self::assertSame('number', $byName['null_first_ids']->inputType);

        // Genuine multi-type / degenerate unions stay 'json'
        self::assertSame('json', $byName['multi_union']->fieldType);
        self::assertSame('json', $byName['multi_union']->inputType);
        self::assertSame('json', $byName['multi_nullable_union']->fieldType);
        self::assertSame('json', $byName['multi_nullable_union']->inputType);
        self::assertSame('json', $byName['only_null_union']->fieldType);
        self::assertSame('json', $byName['only_null_union']->inputType);
        self::assertSame('json', $byName['non_string_union']->fieldType);
        self::assertSame('json', $byName['non_string_union']->inputType);

        // Non-empty coercion works on all nullable scalar & array fields
        $coerced = $mapper->coerceSubmission($descriptors, [
            'nullable_short_str' => 'Ada',
            'null_first_email' => 'ada@example.com',
            'nullable_dt' => '2026-12-11T14:30',
            'nullable_url' => 'https://example.com',
            'nullable_enum' => 'published',
            'nullable_slug' => 'hello-world',
            'nullable_color' => '#abcdef',
            'nullable_ref' => 'node-1',
            'null_first_int' => '42',
            'null_first_num' => '3.5',
            'null_first_bool' => '1',
            'nullable_tags' => ['php', 'cms'],
            'null_first_ids' => ['10', '20'],
        ]);

        self::assertSame('Ada', $coerced['nullable_short_str']);
        self::assertSame('ada@example.com', $coerced['null_first_email']);
        self::assertSame('2026-12-11T14:30:00Z', $coerced['nullable_dt']);
        self::assertSame('https://example.com', $coerced['nullable_url']);
        self::assertSame('published', $coerced['nullable_enum']);
        self::assertSame('hello-world', $coerced['nullable_slug']);
        self::assertSame('#abcdef', $coerced['nullable_color']);
        self::assertSame('node-1', $coerced['nullable_ref']);
        self::assertSame(42, $coerced['null_first_int']);
        self::assertSame(3.5, $coerced['null_first_num']);
        self::assertTrue($coerced['null_first_bool']);
        self::assertSame(['php', 'cms'], $coerced['nullable_tags']);
        self::assertSame([10, 20], $coerced['null_first_ids']);
    }

    public function testStrictlyValidatesDateTimeValuesAndRejectsMalformedOrImpossibleDates(): void
    {
        $mapper = new SchemaFormMapper();
        $descriptors = [
            new FormFieldDescriptor('published_at', 'Published At', 'datetime', 'datetime-local'),
        ];

        // Valid datetime-local and RFC 3339 inputs (including leap day, upper bounds, fractional seconds, offsets)
        $validInputs = [
            '2026-12-11T23:59' => '2026-12-11T23:59:00Z',
            '2026-12-11t00:00' => '2026-12-11T00:00:00Z',
            '2026-12-11T23:59:59' => '2026-12-11T23:59:59Z',
            '2026-12-11t14:30:45.123' => '2026-12-11T14:30:45.123Z',
            '2024-02-29T12:00:00Z' => '2024-02-29T12:00:00Z',
            '2026-12-11T14:30:45+01:00' => '2026-12-11T14:30:45+01:00',
            '2026-12-11T14:30:45-23:59' => '2026-12-11T14:30:45-23:59',
            '2026-12-11T14:30:45.123456+05:30' => '2026-12-11T14:30:45.123456+05:30',
        ];

        foreach ($validInputs as $input => $expected) {
            $coerced = $mapper->coerceSubmission($descriptors, ['published_at' => $input]);
            self::assertSame($expected, $coerced['published_at'], sprintf('Failed asserting valid datetime "%s".', $input));
        }

        // Invalid datetime strings must emit keyword: 'format'
        $invalidInputs = [
            'arbitrary string' => ['not-a-date', 'ISO-8601 / RFC 3339'],
            'impossible calendar & time' => ['2026-02-31T25:99', 'ISO-8601 / RFC 3339'],
            'non-leap Feb 29' => ['2026-02-29T12:00:00Z', 'ISO-8601 / RFC 3339'],
            'hour out of range' => ['2026-12-11T24:00:00Z', 'ISO-8601 / RFC 3339'],
            'minute out of range' => ['2026-12-11T23:60:00Z', 'ISO-8601 / RFC 3339'],
            'second out of range' => ['2026-12-11T23:59:60Z', 'ISO-8601 / RFC 3339'],
            'offset hour out of range' => ['2026-12-11T14:30:45+24:00', 'ISO-8601 / RFC 3339'],
            'offset minute out of range' => ['2026-12-11T14:30:45+01:60', 'ISO-8601 / RFC 3339'],
            'missing timezone on sql string' => ['2026-12-11 14:30:45', 'ISO-8601 / RFC 3339'],
            'control char newline' => ["2026-12-11T14:30\n", 'control characters'],
            'control char nul' => ["2026-12-11T14:30:00Z\x00", 'control characters'],
        ];

        foreach ($invalidInputs as $case => [$input, $expectedMessageFragment]) {
            try {
                $mapper->coerceSubmission($descriptors, ['published_at' => $input]);
                self::fail(sprintf('Expected ValidationException for datetime case "%s" (%s).', $case, $input));
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
                self::assertCount(1, $errors, sprintf('Expected 1 error for case "%s".', $case));
                self::assertSame('/published_at', $errors[0]->path);
                self::assertSame('format', $errors[0]->keyword, sprintf('Expected format keyword for case "%s".', $case));
                self::assertStringContainsString($expectedMessageFragment, $errors[0]->message);
            }
        }
    }
}
