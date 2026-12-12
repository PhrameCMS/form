<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Form\FormSubmission;
use PhrameCms\Form\FormView;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;

final class SecretHygieneTest extends TestCase
{
    public function testSensitiveParameterAttributesArePresentOnPayloadAndCsrfParameters(): void
    {
        /** @var list<array{0: class-string, 1: string, 2: string}> $expected */
        $expected = [
            [FormProcessor::class, 'createView', 'initialValues'],
            [FormProcessor::class, 'createView', 'csrfToken'],
            [FormProcessor::class, 'process', 'rawBody'],
            [FormProcessor::class, 'process', 'csrfToken'],
            [FormProcessor::class, 'extractSubmittedFields', 'rawBody'],
            [FormView::class, '__construct', 'csrfToken'],
            [FormSubmission::class, '__construct', 'data'],
            [SchemaFormMapper::class, 'coerceSubmission', 'submitted'],
            [SchemaFormMapper::class, 'coerceFullUpdateSubmission', 'submitted'],
            [SchemaFormMapper::class, 'doCoerceSubmission', 'submitted'],
            [FormViewBuilder::class, 'buildFieldViews', 'values'],
        ];

        foreach ($expected as [$className, $methodName, $parameterName]) {
            $method = new ReflectionMethod($className, $methodName);
            $matched = null;
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->getName() === $parameterName) {
                    $matched = $parameter;
                    break;
                }
            }

            self::assertInstanceOf(
                ReflectionParameter::class,
                $matched,
                sprintf('Expected parameter $%s on %s::%s().', $parameterName, $className, $methodName),
            );
            self::assertNotEmpty(
                $matched->getAttributes(SensitiveParameter::class),
                sprintf('Parameter $%s on %s::%s() must carry #[SensitiveParameter].', $parameterName, $className, $methodName),
            );
        }
    }

    public function testFormViewDebugInfoRedactsCsrfTokenWhilePreservingPublicProperty(): void
    {
        $secretToken = 'csrf-secret-token-9f8e7d6c';
        $withToken = new FormView(
            id: 'login',
            action: '/login',
            method: 'POST',
            submitLabel: 'Sign in',
            fieldNamePrefix: 'auth',
            idPrefix: 'login_',
            csrfToken: $secretToken,
            csrfFieldName: '_csrf',
            fields: [['name' => 'email', 'value' => 'ada@example.com']],
            fieldErrors: ['password' => ['Invalid credentials.']],
            formErrors: ['Login failed.'],
            submitted: true,
            valid: false,
        );

        // Public property remains intact for template rendering
        self::assertSame($secretToken, $withToken->csrfToken);

        // __debugInfo() redacts csrfToken and preserves all other fields
        self::assertSame([
            'id' => 'login',
            'action' => '/login',
            'method' => 'POST',
            'submitLabel' => 'Sign in',
            'fieldNamePrefix' => 'auth',
            'idPrefix' => 'login_',
            'csrfToken' => '[REDACTED]',
            'csrfFieldName' => '_csrf',
            'fields' => [['name' => 'email', 'value' => 'ada@example.com']],
            'fieldErrors' => ['password' => ['Invalid credentials.']],
            'formErrors' => ['Login failed.'],
            'submitted' => true,
            'valid' => false,
        ], $withToken->__debugInfo());

        $printed = print_r($withToken, true);
        self::assertStringContainsString('[REDACTED]', $printed);
        self::assertStringNotContainsString($secretToken, $printed);

        // Null csrfToken stays null in __debugInfo()
        $withoutToken = new FormView(
            id: 'search',
            action: '/search',
            method: 'GET',
            submitLabel: 'Search',
            fieldNamePrefix: '',
            idPrefix: 'search_',
            csrfToken: null,
            csrfFieldName: '_csrf',
            fields: [],
        );
        self::assertNull($withoutToken->__debugInfo()['csrfToken']);
    }

    public function testExceptionStackTraceRedactsRawBodyAndCsrfTokenInFormProcessor(): void
    {
        $processor = new FormProcessor(new SchemaFormMapper(), new FormViewBuilder());
        $definition = new FormDefinition(
            id: 'login',
            descriptors: [
                new FormFieldDescriptor('password', 'Password', 'string', 'password', required: true),
            ],
        );

        $secretPassword = 'ultra-secret-password-value';
        $secretCsrf = 'ultra-secret-csrf-value';
        /** @var list<array<string, mixed>> $capturedTrace */
        $capturedTrace = [];

        try {
            $processor->process(
                definition: $definition,
                rawBody: ['password' => $secretPassword],
                csrfToken: $secretCsrf,
                customValidator: static function (array $data) use (&$capturedTrace): never {
                    $capturedTrace = debug_backtrace(0);

                    throw new RuntimeException('Downstream failure.');
                },
            );
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $exception) {
            $traceString = $exception->getTraceAsString();
            self::assertStringNotContainsString($secretPassword, $traceString);
            self::assertStringNotContainsString($secretCsrf, $traceString);

            $processFrame = null;
            foreach ($capturedTrace as $frame) {
                if (($frame['class'] ?? null) === FormProcessor::class && ($frame['function'] ?? null) === 'process') {
                    $processFrame = $frame;
                    break;
                }
            }

            self::assertNotNull($processFrame);
            $args = $processFrame['args'] ?? null;
            self::assertIsArray($args);
            self::assertInstanceOf(SensitiveParameterValue::class, $args[1]);
            self::assertInstanceOf(SensitiveParameterValue::class, $args[2]);
        }
    }
}
