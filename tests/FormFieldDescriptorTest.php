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
        self::assertSame('password', $array['inputType']);
        self::assertSame('Enter password', $array['placeholder']);
        self::assertSame('new-password', $array['autocomplete']);
        self::assertSame($array, $password->jsonSerialize());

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
            'empty name' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('', 'Label', 'string', 'text'),
            'empty label' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', '  ', 'string', 'text'),
            'empty fieldType' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', '', 'text'),
            'invalid inputType' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'file'),
            'zero cardinality' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', cardinality: 0),
            'below -1 cardinality' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', multiple: true, cardinality: -2),
            'multiple mismatch' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', multiple: true, cardinality: 1),
            'min > max' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'integer', 'number', min: 10, max: 5),
            'blank widgetTemplate' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', widgetTemplate: '  '),
            'invalid schemaType' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', schemaType: 'null'),
            'blank targetEntityType' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'entity_reference', 'text', targetEntityType: '  '),
            'invalid textFormat' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'text', 'textarea', textFormat: 'bbcode'),
            'negative minLength' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', minLength: -1),
            'negative maxLength' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', maxLength: -1),
            'minLength > maxLength' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', minLength: 10, maxLength: 5),
            'control char placeholder' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', placeholder: "hello\nworld"),
            'blank autocomplete' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', autocomplete: '   '),
            'control char autocomplete' => static fn(): FormFieldDescriptor => new FormFieldDescriptor('a', 'A', 'string', 'text', autocomplete: "email\x00"),
        ];

        foreach ($invalidCases as $case => $factory) {
            try {
                $factory();
                self::fail(sprintf('Expected FormException for case "%s".', $case));
            } catch (FormException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
