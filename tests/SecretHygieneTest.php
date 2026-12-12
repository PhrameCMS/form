<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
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
            [SchemaFormMapper::class, 'coerceMultiple', 'rawValue'],
            [FormViewBuilder::class, 'buildFieldViews', 'values'],
            [FormViewBuilder::class, 'formatSingleFieldState', 'rawValue'],
            [FormViewBuilder::class, 'formatMultipleValues', 'rawValue'],
            [FormViewBuilder::class, 'formatScalarInputValue', 'value'],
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

    public function testExceptionStackTraceRedactsRawValueWhenCustomWidgetThrowsDuringMultipleCoercion(): void
    {
        $secretToken = 'ultra-secret-multi-coercion-token';
        /** @var list<array<string, mixed>> $capturedTrace */
        $capturedTrace = [];

        $throwingWidget = new class ($capturedTrace) implements FieldFormWidgetInterface {
            /**
             * @param list<array<string, mixed>> $capturedTrace
             */
            public function __construct(private array &$capturedTrace) {}

            public function supports(string $fieldType): bool
            {
                return $fieldType === 'secret_token';
            }

            public function inputType(
                ?FieldStorageDefinition $storage = null,
                ?FieldInstanceDefinition $instance = null,
            ): string {
                return 'text';
            }

            public function template(): ?string
            {
                return null;
            }

            public function coerce(
                #[SensitiveParameter]
                mixed $rawValue,
                FormFieldDescriptor $descriptor,
                string $path,
            ): FieldCoercionResult {
                $this->capturedTrace = debug_backtrace(0);

                throw new RuntimeException('Custom widget coercion failure.');
            }

            public function formatForForm(
                #[SensitiveParameter]
                mixed $value,
                FormFieldDescriptor $descriptor,
            ): ?string {
                return null;
            }
        };

        $mapper = new SchemaFormMapper([$throwingWidget]);
        $descriptor = new FormFieldDescriptor(
            name: 'api_tokens',
            label: 'API Tokens',
            fieldType: 'secret_token',
            inputType: 'text',
            multiple: true,
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
        );

        try {
            $mapper->coerceSubmission([$descriptor], ['api_tokens' => [$secretToken]]);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $exception) {
            self::assertStringNotContainsString($secretToken, $exception->getTraceAsString());

            $coerceMultipleFrame = self::findTraceFrame($capturedTrace, SchemaFormMapper::class, 'coerceMultiple');
            self::assertNotNull($coerceMultipleFrame);
            $args = $coerceMultipleFrame['args'] ?? null;
            self::assertIsArray($args);
            self::assertInstanceOf(SensitiveParameterValue::class, $args[2]);

            $doCoerceFrame = self::findTraceFrame($capturedTrace, SchemaFormMapper::class, 'doCoerceSubmission');
            self::assertNotNull($doCoerceFrame);
            $doCoerceArgs = $doCoerceFrame['args'] ?? null;
            self::assertIsArray($doCoerceArgs);
            self::assertInstanceOf(SensitiveParameterValue::class, $doCoerceArgs[1]);
        }
    }

    public function testExceptionStackTraceRedactsValueWhenCustomWidgetThrowsDuringSingleAndMultipleFormatting(): void
    {
        $singleSecret = 'ultra-secret-single-format-value';
        $multiSecret = 'ultra-secret-multi-format-value';
        /** @var list<array<string, mixed>> $capturedTrace */
        $capturedTrace = [];

        $throwingWidget = new class ($capturedTrace) implements FieldFormWidgetInterface {
            /**
             * @param list<array<string, mixed>> $capturedTrace
             */
            public function __construct(private array &$capturedTrace) {}

            public function supports(string $fieldType): bool
            {
                return $fieldType === 'secret_token';
            }

            public function inputType(
                ?FieldStorageDefinition $storage = null,
                ?FieldInstanceDefinition $instance = null,
            ): string {
                return 'text';
            }

            public function template(): ?string
            {
                return null;
            }

            public function coerce(
                #[SensitiveParameter]
                mixed $rawValue,
                FormFieldDescriptor $descriptor,
                string $path,
            ): FieldCoercionResult {
                return FieldCoercionResult::delegate();
            }

            public function formatForForm(
                #[SensitiveParameter]
                mixed $value,
                FormFieldDescriptor $descriptor,
            ): ?string {
                $this->capturedTrace = debug_backtrace(0);

                throw new RuntimeException('Custom widget formatting failure.');
            }
        };

        $viewBuilder = new FormViewBuilder([$throwingWidget]);

        // 1. Single-value formatting path -> formatSingleFieldState()
        $singleDescriptor = new FormFieldDescriptor(
            name: 'api_token',
            label: 'API Token',
            fieldType: 'secret_token',
            inputType: 'text',
            multiple: false,
        );

        try {
            $viewBuilder->buildFieldViews([$singleDescriptor], ['api_token' => $singleSecret]);
            self::fail('Expected RuntimeException for single-value formatting.');
        } catch (RuntimeException $exception) {
            self::assertStringNotContainsString($singleSecret, $exception->getTraceAsString());

            $singleStateFrame = self::findTraceFrame($capturedTrace, FormViewBuilder::class, 'formatSingleFieldState');
            self::assertNotNull($singleStateFrame);
            $singleArgs = $singleStateFrame['args'] ?? null;
            self::assertIsArray($singleArgs);
            self::assertInstanceOf(SensitiveParameterValue::class, $singleArgs[1]);

            $buildFrame = self::findTraceFrame($capturedTrace, FormViewBuilder::class, 'buildFieldViews');
            self::assertNotNull($buildFrame);
            $buildArgs = $buildFrame['args'] ?? null;
            self::assertIsArray($buildArgs);
            self::assertInstanceOf(SensitiveParameterValue::class, $buildArgs[1]);
        }

        // 2. Multiple-value formatting path -> formatMultipleValues() -> formatScalarInputValue()
        $capturedTrace = [];
        $multiDescriptor = new FormFieldDescriptor(
            name: 'api_tokens',
            label: 'API Tokens',
            fieldType: 'secret_token',
            inputType: 'text',
            multiple: true,
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
        );

        try {
            $viewBuilder->buildFieldViews([$multiDescriptor], ['api_tokens' => [$multiSecret]]);
            self::fail('Expected RuntimeException for multiple-value formatting.');
        } catch (RuntimeException $exception) {
            self::assertStringNotContainsString($multiSecret, $exception->getTraceAsString());

            $multiFrame = self::findTraceFrame($capturedTrace, FormViewBuilder::class, 'formatMultipleValues');
            self::assertNotNull($multiFrame);
            $multiArgs = $multiFrame['args'] ?? null;
            self::assertIsArray($multiArgs);
            self::assertInstanceOf(SensitiveParameterValue::class, $multiArgs[1]);

            $scalarFrame = self::findTraceFrame($capturedTrace, FormViewBuilder::class, 'formatScalarInputValue');
            self::assertNotNull($scalarFrame);
            $scalarArgs = $scalarFrame['args'] ?? null;
            self::assertIsArray($scalarArgs);
            self::assertInstanceOf(SensitiveParameterValue::class, $scalarArgs[1]);

            $buildFrame = self::findTraceFrame($capturedTrace, FormViewBuilder::class, 'buildFieldViews');
            self::assertNotNull($buildFrame);
            $buildArgs = $buildFrame['args'] ?? null;
            self::assertIsArray($buildArgs);
            self::assertInstanceOf(SensitiveParameterValue::class, $buildArgs[1]);
        }
    }

    /**
     * @param list<array<string, mixed>> $trace
     *
     * @return array<string, mixed>|null
     */
    private static function findTraceFrame(array $trace, string $className, string $functionName): ?array
    {
        foreach ($trace as $frame) {
            if (($frame['class'] ?? null) === $className && ($frame['function'] ?? null) === $functionName) {
                return $frame;
            }
        }

        return null;
    }
}
