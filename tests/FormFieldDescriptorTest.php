<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FormFieldDescriptor;
use PHPUnit\Framework\TestCase;

final class FormFieldDescriptorTest extends TestCase
{
    public function testSupportsPasswordHiddenPlaceholderAutocompleteAndSerialization(): void
    {
        self::assertContains('password', FormFieldDescriptor::INPUT_TYPES);
        self::assertContains('hidden', FormFieldDescriptor::INPUT_TYPES);

        $password = new FormFieldDescriptor(
            name: 'passphrase',
            label: 'Passphrase',
            fieldType: 'string',
            inputType: 'password',
            required: true,
            minLength: 8,
            maxLength: 128,
            placeholder: 'Enter password',
            autocomplete: 'new-password',
        );

        $array = $password->toArray();
        self::assertSame([
            'name' => 'passphrase',
            'label' => 'Passphrase',
            'fieldType' => 'string',
            'inputType' => 'password',
            'required' => true,
            'multiple' => false,
            'cardinality' => 1,
            'description' => '',
            'pattern' => null,
            'min' => null,
            'max' => null,
            'enumOptions' => [],
            'defaultValue' => null,
            'widgetTemplate' => null,
            'schemaType' => null,
            'targetEntityType' => null,
            'targetBundles' => [],
            'textFormat' => null,
            'minLength' => 8,
            'maxLength' => 128,
            'weight' => 0,
            'placeholder' => 'Enter password',
            'autocomplete' => 'new-password',
        ], $array);
        self::assertSame($array, $password->jsonSerialize());

        // Equal min/max and zero/equal length bounds are valid
        $bounded = new FormFieldDescriptor(
            name: 'code',
            label: 'Code',
            fieldType: 'string',
            inputType: 'text',
            min: 5,
            max: 5,
            minLength: 0,
            maxLength: 0,
        );
        self::assertSame(5, $bounded->min);
        self::assertSame(5, $bounded->max);
        self::assertSame(0, $bounded->minLength);
        self::assertSame(0, $bounded->maxLength);

        $hidden = new FormFieldDescriptor(
            name: 'source',
            label: 'Source',
            fieldType: 'string',
            inputType: 'hidden',
            defaultValue: 'web',
        );
        self::assertSame('hidden', $hidden->inputType);

        $unlimited = new FormFieldDescriptor(
            name: 'tags',
            label: 'Tags',
            fieldType: 'string',
            inputType: 'text',
            multiple: true,
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
        );
        self::assertTrue($unlimited->multiple);
        self::assertSame(-1, $unlimited->cardinality);
    }

    public function testRejectsInvalidDescriptorArguments(): void
    {
        $invalidCases = [
            'empty name' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('   ', 'Label', 'string', 'text'), 'Form field descriptor name must be a non-empty string.'],
            'empty label' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', '  ', 'string', 'text'), 'Form field descriptor label must be a non-empty string.'],
            'empty fieldType' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', '   ', 'text'), 'Form field descriptor fieldType must be a non-empty string.'],
            'invalid inputType' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'file'), 'Invalid form inputType "file"'],
            'zero cardinality' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', cardinality: 0), 'Invalid cardinality 0 for form field "a"'],
            'below -1 cardinality' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', multiple: true, cardinality: -2), 'Invalid cardinality -2 for form field "a"'],
            'multiple mismatch' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', multiple: true, cardinality: 1), 'inconsistent multiple=true and cardinality=1'],
            'single mismatch' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', multiple: false, cardinality: 2), 'inconsistent multiple=false and cardinality=2'],
            'min > max' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'integer', 'number', min: 10, max: 5), 'minimum (10) cannot exceed maximum (5)'],
            'blank widgetTemplate' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', widgetTemplate: '  '), 'widgetTemplate must be null or a non-empty template name'],
            'invalid schemaType' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', schemaType: 'null'), 'Invalid schemaType "null"'],
            'blank targetEntityType' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'entity_reference', 'text', targetEntityType: '  '), 'targetEntityType must be null or a non-empty string'],
            'invalid textFormat' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'text', 'textarea', textFormat: 'bbcode'), 'Invalid textFormat "bbcode"'],
            'negative minLength' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', minLength: -1), 'minLength (-1) must be non-negative'],
            'negative maxLength' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', maxLength: -1), 'maxLength (-1) must be non-negative'],
            'minLength > maxLength' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', minLength: 10, maxLength: 5), 'minLength (10) cannot exceed maxLength (5)'],
            'control char placeholder' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', placeholder: "hello\nworld"), 'placeholder must not contain ASCII control characters'],
            'blank autocomplete' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', autocomplete: '   '), 'autocomplete must be a non-empty string without ASCII control characters'],
            'control char autocomplete' => [static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', autocomplete: "email\x00"), 'autocomplete must be a non-empty string without ASCII control characters'],
        ];

        foreach ($invalidCases as $case => [$factory, $expectedMessage]) {
            try {
                $factory();
                self::fail(sprintf('Expected FormException for case "%s".', $case));
            } catch (FormException $exception) {
                self::assertStringContainsString(
                    $expectedMessage,
                    $exception->getMessage(),
                    sprintf('Unexpected FormException message for case "%s".', $case),
                );
            }
        }
    }
}
