<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PHPUnit\Framework\TestCase;

final class FormProcessorTest extends TestCase
{
    public function testFormDefinitionEnforcesAllConstructorInvariants(): void
    {
        $valid = new FormDefinition(
            id: 'contact',
            descriptors: [
                new FormFieldDescriptor('name', 'Name', 'string', 'text', required: true),
            ],
            action: '/contact',
            method: 'POST',
            fieldNamePrefix: '',
            idPrefix: null,
            submitLabel: 'Send',
        );
        self::assertSame('contact_', $valid->resolvedIdPrefix());

        // GET form or prefixed POST form may have a field named _csrf without colliding
        $prefixed = new FormDefinition(
            id: 'prefixed',
            descriptors: [new FormFieldDescriptor('_csrf', 'Field', 'string', 'text')],
            method: 'POST',
            fieldNamePrefix: 'data',
            idPrefix: 'custom-prefix_',
        );
        self::assertSame('custom-prefix_', $prefixed->resolvedIdPrefix());

        $getForm = new FormDefinition(
            id: 'search',
            descriptors: [new FormFieldDescriptor('_csrf', 'Field', 'string', 'text')],
            method: 'GET',
            fieldNamePrefix: '',
        );
        self::assertSame('GET', $getForm->method);

        $prefixedGetForm = new FormDefinition(
            id: 'search_prefixed',
            descriptors: [new FormFieldDescriptor('query', 'Query', 'string', 'text')],
            method: 'GET',
            fieldNamePrefix: 'data',
            csrfFieldName: 'data',
        );
        self::assertSame('GET', $prefixedGetForm->method);

        $invalidCases = [
            'bad id' => [static fn(): FormDefinition => new FormDefinition('Bad-Id', []), 'Invalid form ID "Bad-Id"'],
            'external action' => [static fn(): FormDefinition => new FormDefinition('contact', [], action: 'https://evil.example/post'), 'Invalid form action "https://evil.example/post"'],
            'protocol-relative action' => [static fn(): FormDefinition => new FormDefinition('contact', [], action: '//evil.example/post'), 'Invalid form action "//evil.example/post"'],
            'backslash action' => [static fn(): FormDefinition => new FormDefinition('contact', [], action: '/\\evil.example'), 'Invalid form action "/\\evil.example"'],
            'javascript action' => [static fn(): FormDefinition => new FormDefinition('contact', [], action: 'javascript:alert(1)'), 'Invalid form action "javascript:alert(1)"'],
            'control char action' => [static fn(): FormDefinition => new FormDefinition('contact', [], action: "/ok\r\n"), 'Invalid form action'],
            'bad method' => [static fn(): FormDefinition => new FormDefinition('contact', [], method: /** @phpstan-ignore argument.type */ 'PUT'), 'Invalid form method "PUT"'],
            'bad fieldNamePrefix' => [static fn(): FormDefinition => new FormDefinition('contact', [], fieldNamePrefix: 'Bad-Prefix'), 'Invalid form fieldNamePrefix "Bad-Prefix"'],
            'bad idPrefix' => [static fn(): FormDefinition => new FormDefinition('contact', [], idPrefix: '123bad'), 'Invalid form idPrefix "123bad"'],
            'empty submitLabel' => [static fn(): FormDefinition => new FormDefinition('contact', [], submitLabel: '   '), 'submitLabel must be a non-empty string'],
            'bad csrfFieldName' => [static fn(): FormDefinition => new FormDefinition('contact', [], csrfFieldName: 'bad field!'), 'Invalid form csrfFieldName "bad field!"'],
            'bad scope' => [static fn(): FormDefinition => new FormDefinition('contact', [], scope: 'Bad!'), 'Invalid form scope "Bad!"'],
            'duplicate field' => [static fn(): FormDefinition => new FormDefinition('contact', [
                new FormFieldDescriptor('email', 'Email', 'email', 'email'),
                new FormFieldDescriptor('email', 'Email 2', 'email', 'email'),
            ]), 'Duplicate field name "email" in form "contact"'],
            'post csrf collision' => [static fn(): FormDefinition => new FormDefinition('contact', [
                new FormFieldDescriptor('_csrf', 'Csrf', 'string', 'text'),
            ], method: 'POST', fieldNamePrefix: ''), 'Field name "_csrf" in POST form "contact" collides with csrfFieldName "_csrf"'],
            'post prefix csrf collision' => [static fn(): FormDefinition => new FormDefinition(
                'contact',
                [new FormFieldDescriptor('email', 'Email', 'email', 'email')],
                method: 'POST',
                fieldNamePrefix: 'data',
                csrfFieldName: 'data',
            ), 'Form fieldNamePrefix "data" in POST form "contact" collides with csrfFieldName "data"'],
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

    public function testFromSchemaCreateViewAndProcessHappyAndErrorPaths(): void
    {
        $mapper = new SchemaFormMapper(defaultScope: 'site');
        $viewBuilder = new FormViewBuilder(defaultScope: 'site');
        $processor = new FormProcessor($mapper, $viewBuilder);

        $definition = new FormDefinition(
            id: 'signup',
            action: '/signup',
            submitLabel: 'Create account',
            descriptors: [
                new FormFieldDescriptor('email', 'Email', 'email', 'email', required: true),
                new FormFieldDescriptor('password', 'Password', 'string', 'password', required: true, minLength: 8),
                new FormFieldDescriptor('bio', 'Bio', 'string', 'text'),
            ],
            jsonSchema: [
                'type' => 'object',
                'required' => ['email', 'password'],
                'properties' => [
                    'email' => ['type' => 'string', 'minLength' => 3],
                    'password' => ['type' => 'string', 'minLength' => 8],
                    'bio' => ['type' => 'string', 'maxLength' => 50],
                ],
                'additionalProperties' => false,
            ],
        );

        $initialView = $processor->createView($definition, initialValues: ['email' => 'ada@example.com'], csrfToken: 'tok_1');
        self::assertFalse($initialView->submitted);
        self::assertTrue($initialView->valid);
        self::assertFalse($initialView->hasErrors());
        self::assertSame('tok_1', $initialView->csrfToken);
        self::assertSame('ada@example.com', $initialView->fields[0]['value']);

        // Schema validation failure (short password) preserves email & bio, wipes password, drops undeclared keys
        $failed = $processor->process(
            definition: $definition,
            rawBody: [
                0 => 'ignored-int-key',
                'email' => 'ada@example.com',
                'password' => 'short',
                'bio' => 'Mathematician',
                'is_admin' => '1',
            ],
            csrfToken: 'tok_2',
        );
        self::assertFalse($failed->valid);
        self::assertSame([], $failed->data);
        self::assertArrayHasKey('password', $failed->fieldErrors);
        self::assertTrue($failed->view->submitted);
        self::assertFalse($failed->view->valid);
        self::assertTrue($failed->view->hasErrors());
        self::assertSame('ada@example.com', $failed->view->fields[0]['value']);
        self::assertSame('', $failed->view->fields[1]['value']);
        self::assertSame('Mathematician', $failed->view->fields[2]['value']);

        // Custom validator failure
        $customFailed = $processor->process(
            definition: $definition,
            rawBody: [
                'email' => 'taken@example.com',
                'password' => 'very-secret-pass',
            ],
            customValidator: static fn(array $data): ValidationResult => ValidationResult::invalid([
                new ValidationError('/email', 'Email already registered.', 'unique'),
            ]),
        );
        self::assertFalse($customFailed->valid);
        self::assertSame(['email' => ['Email already registered.']], $customFailed->fieldErrors);
        self::assertSame('', $customFailed->view->fields[1]['value']);

        // Valid submission ignores extra mass-assignment keys
        $ok = $processor->process(
            definition: $definition,
            rawBody: [
                'email' => 'ada@example.com',
                'password' => 'very-secret-pass',
                'is_admin' => '1',
            ],
            csrfToken: 'tok_3',
        );
        self::assertTrue($ok->valid);
        self::assertSame([
            'email' => 'ada@example.com',
            'password' => 'very-secret-pass',
        ], $ok->data);
        self::assertTrue($ok->view->submitted);
        self::assertTrue($ok->view->valid);
        self::assertFalse($ok->view->hasErrors());
        // Password stays wiped even in valid FormView
        self::assertSame('', $ok->view->fields[1]['value']);
    }

    public function testPrefixedFormAndFullUpdateModeAndFromSchemaFactory(): void
    {
        $mapper = new SchemaFormMapper(defaultScope: 'site');
        $processor = new FormProcessor($mapper, new FormViewBuilder(defaultScope: 'site'));

        $definition = FormDefinition::fromSchema(
            id: 'profile',
            jsonSchema: [
                'type' => 'object',
                'required' => ['name'],
                'properties' => [
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80],
                    'nickname' => ['type' => ['string', 'null'], 'maxLength' => 40],
                ],
            ],
            mapper: $mapper,
            action: '/profile',
            fieldNamePrefix: 'profile',
        );

        // Non-array prefixed body fails required name cleanly
        $missing = $processor->process($definition, ['profile' => 'not-an-array']);
        self::assertFalse($missing->valid);
        self::assertArrayHasKey('name', $missing->fieldErrors);

        // Full update clears optional nickname to null
        $updated = $processor->process(
            definition: $definition,
            rawBody: ['profile' => ['name' => 'Ada', 'nickname' => '']],
            fullUpdate: true,
        );
        self::assertTrue($updated->valid);
        self::assertSame(['name' => 'Ada', 'nickname' => null], $updated->data);

        // Full update accepts non-empty nullable scalar string (not misclassified as JSON)
        $withNickname = $processor->process(
            definition: $definition,
            rawBody: ['profile' => ['name' => 'Ada', 'nickname' => 'Countess']],
            fullUpdate: true,
        );
        self::assertTrue($withNickname->valid);
        self::assertSame(['name' => 'Ada', 'nickname' => 'Countess'], $withNickname->data);
    }

    public function testCreateViewAndProcessRespectAutoSlugDefaultsRawSubmissionAndCoercionShortCircuit(): void
    {
        $mapper = new SchemaFormMapper(defaultScope: 'site');
        $processor = new FormProcessor($mapper, new FormViewBuilder(defaultScope: 'site'));

        $definition = new FormDefinition(
            id: 'article',
            descriptors: [
                new FormFieldDescriptor('title', 'Title', 'string', 'text', required: true, defaultValue: 'Untitled'),
                new FormFieldDescriptor('slug', 'Slug', 'slug', 'text', required: true),
                new FormFieldDescriptor('published_at', 'Published', 'datetime', 'datetime-local'),
            ],
            jsonSchema: [
                'type' => 'object',
                'required' => ['title', 'slug'],
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1],
                    'slug' => ['type' => 'string', 'minLength' => 1],
                    'published_at' => ['type' => 'string'],
                ],
            ],
        );

        // createView uses isRawSubmission: false (uses defaultValue & formats UTC datetime) and autoSlug: false
        $initial = $processor->createView($definition, initialValues: [
            'slug' => 'existing-slug',
            'published_at' => '2026-12-11T14:30:00Z',
        ]);
        self::assertSame('Untitled', $initial->fields[0]['value']);
        self::assertNull($initial->fields[1]['slug_source_id']);
        self::assertSame('2026-12-11T14:30:00', $initial->fields[2]['value']);

        // Coercion failure short-circuits JSON Schema validation and preserves raw submission (isRawSubmission: true)
        $coercionFailed = $processor->process($definition, [
            'title' => 'Hello',
            'slug' => 'hello',
            'published_at' => 'not-a-date',
        ]);
        self::assertFalse($coercionFailed->valid);
        self::assertArrayHasKey('published_at', $coercionFailed->fieldErrors);
        self::assertArrayNotHasKey('title', $coercionFailed->fieldErrors);
        self::assertSame('not-a-date', $coercionFailed->view->fields[2]['value']);

        // Coercion failure on empty title does NOT also run JSON Schema validation (no duplicate required error)
        $coercionErrorWithInvalidDt = $processor->process($definition, [
            'published_at' => '2026-12-11T14:30:00Z',
            'title' => ['bad-array'],
            'slug' => 'ok',
        ]);
        self::assertFalse($coercionErrorWithInvalidDt->valid);
        // Raw datetime string stays verbatim on error view because isRawSubmission: true
        self::assertSame('2026-12-11T14:30:00Z', $coercionErrorWithInvalidDt->view->fields[2]['value']);
        self::assertArrayHasKey('title', $coercionErrorWithInvalidDt->fieldErrors);
        self::assertArrayNotHasKey('slug', $coercionErrorWithInvalidDt->fieldErrors);

        // Valid submission builds view with isRawSubmission: false (formats UTC datetime) and autoSlug: false
        $valid = $processor->process($definition, [
            'title' => 'Hello',
            'slug' => 'hello',
            'published_at' => '2026-12-11T14:30',
        ]);
        self::assertTrue($valid->valid);
        self::assertNull($valid->view->fields[1]['slug_source_id']);
        self::assertSame('2026-12-11T14:30:00', $valid->view->fields[2]['value']);
    }
}
