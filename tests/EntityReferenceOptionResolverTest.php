<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Form\EntityReferenceOptionResolver;
use PhrameCms\Form\EntityReferenceOptions;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FormFieldDescriptor;
use PHPUnit\Framework\TestCase;

final class EntityReferenceOptionResolverTest extends TestCase
{
    public function testEntityReferenceOptionsValidatesMode(): void
    {
        self::assertSame(EntityReferenceOptions::MODE_SELECT, EntityReferenceOptions::select([])->mode);
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, EntityReferenceOptions::datalist([])->mode);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, EntityReferenceOptions::text('Help')->mode);

        $this->expectException(FormException::class);
        /** @phpstan-ignore argument.type */
        new EntityReferenceOptions(mode: 'radio');
    }

    public function testResolverRejectsOutOfBoundsMaxInlineOptions(): void
    {
        $bus = self::makeBus([]);

        // Boundary values 1 and 500 are allowed
        self::assertInstanceOf(EntityReferenceOptionResolver::class, new EntityReferenceOptionResolver($bus, 1));
        self::assertInstanceOf(EntityReferenceOptionResolver::class, new EntityReferenceOptionResolver($bus, 500));

        try {
            new EntityReferenceOptionResolver($bus, 0);
            self::fail('Expected FormException for 0 maxInlineOptions.');
        } catch (FormException $exception) {
            self::assertStringContainsString('between 1 and 500', $exception->getMessage());
        }

        $this->expectException(FormException::class);
        $this->expectExceptionMessage('between 1 and 500');
        new EntityReferenceOptionResolver($bus, 501);
    }

    public function testResolvesSelectWithDisambiguationDatalistCapAutoDiscoveryAndFallbacks(): void
    {
        $listCalls = 0;
        $listOp = new class ($listCalls) implements OperationInterface {
            public function __construct(public int &$calls) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.list',
                    description: 'List entities',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->calls++;
                $bundle = $input['bundle'] ?? '';
                $entityType = $input['entity_type'] ?? '';

                if ($entityType === 'restricted') {
                    throw new AuthorizationException('Denied.');
                }

                if ($entityType === 'missing') {
                    throw new EntityNotFoundException('Missing.');
                }

                if ($bundle === 'many') {
                    return new OperationResult(data: [
                        'total' => 5,
                        'items' => [
                            ['id' => 'ent_1', 'fields' => ['title' => 'Item 1']],
                            ['id' => 'ent_2', 'fields' => ['title' => 'Item 2']],
                        ],
                    ]);
                }

                return new OperationResult(data: [
                    'total' => 3,
                    'items' => [
                        ['id' => 'ent_b', 'display_label' => 'Alpha'],
                        ['id' => 'ent_a', 'fields' => ['title' => 'Alpha']],
                        ['id' => 'ent_c', 'fields' => ['name' => 'Zeta']],
                    ],
                ]);
            }
        };

        $schemaOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.schema',
                    description: 'Schemas',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                if (($input['entity_type'] ?? '') === 'secret_type') {
                    throw new AuthorizationException('No schema access.');
                }

                return new OperationResult(data: [
                    'schemas' => [
                        'content' => ['article' => []],
                    ],
                ]);
            }
        };

        $bus = self::makeBus([$listOp, $schemaOp]);
        $resolver = new EntityReferenceOptionResolver($bus, maxInlineOptions: 3);
        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'u1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return ['*'];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
        $context = new ExecutionContext(actor: $actor, correlationId: 'corr-1');

        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text'),
            new FormFieldDescriptor('no_target', 'No Target', 'entity_reference', 'text', targetEntityType: null),
            new FormFieldDescriptor('ref_auto', 'Auto', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: []),
            new FormFieldDescriptor('ref_cached', 'Cached', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['article']),
            new FormFieldDescriptor('ref_cached_2', 'Cached 2', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['article']),
            new FormFieldDescriptor('ref_many', 'Many', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['many']),
            new FormFieldDescriptor('ref_denied', 'Denied', 'entity_reference', 'text', targetEntityType: 'restricted', targetBundles: ['page']),
            new FormFieldDescriptor('ref_denied_schema', 'Denied Schema', 'entity_reference', 'text', targetEntityType: 'secret_type', targetBundles: []),
            new FormFieldDescriptor('ref_missing', 'Missing', 'entity_reference', 'text', targetEntityType: 'missing', targetBundles: ['page']),
        ];

        $resolved = $resolver->resolveForDescriptors($descriptors, $context);

        self::assertArrayNotHasKey('title', $resolved);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $resolved['no_target']->mode);

        // Select mode with duplicate label disambiguation and alphabetical sort
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $resolved['ref_auto']->mode);
        self::assertSame([
            ['value' => 'ent_a', 'label' => 'Alpha (ent_a)'],
            ['value' => 'ent_b', 'label' => 'Alpha (ent_b)'],
            ['value' => 'ent_c', 'label' => 'Zeta'],
        ], $resolved['ref_auto']->options);

        // Cached target (ref_cached and ref_cached_2 share same cache entry)
        self::assertSame($resolved['ref_cached'], $resolved['ref_cached_2']);

        // Exceeds cap -> datalist mode
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $resolved['ref_many']->mode);
        self::assertCount(2, $resolved['ref_many']->options);
        self::assertNotNull($resolved['ref_many']->helpText);
        self::assertStringContainsString('Showing 2 of 5', $resolved['ref_many']->helpText);

        // RBAC denied -> text fallback
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $resolved['ref_denied']->mode);
        self::assertNotNull($resolved['ref_denied']->helpText);
        self::assertStringContainsString('read permission required', $resolved['ref_denied']->helpText);

        self::assertSame(EntityReferenceOptions::MODE_TEXT, $resolved['ref_denied_schema']->mode);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $resolved['ref_missing']->mode);
        self::assertSame(5, $listCalls);
    }

    public function testMultiBundleTruncationExactCapCachingAndExceptionFallbacks(): void
    {
        /** @var list<array<string, mixed>> $recordedListInputs */
        $recordedListInputs = [];
        /** @var list<array<string, mixed>> $recordedSchemaInputs */
        $recordedSchemaInputs = [];

        $listOp = new class ($recordedListInputs) implements OperationInterface {
            /**
             * @param list<array<string, mixed>> $inputs
             */
            public function __construct(public array &$inputs) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.list',
                    description: 'List entities',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->inputs[] = $input;
                $entityType = $input['entity_type'] ?? '';
                $bundle = $input['bundle'] ?? '';

                if ($entityType === 'invalid_target') {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError('/bundle', 'Invalid bundle', 'enum'),
                    ]));
                }

                if ($entityType === 'broken_target') {
                    throw new EntityException('Storage failure.');
                }

                return match ($bundle) {
                    'trunc_a' => new OperationResult(data: [
                        'total' => 3,
                        'items' => [
                            ['id' => 't1', 'fields' => ['title' => 'T1']],
                            ['id' => 't2', 'fields' => ['title' => 'T2']],
                            ['id' => 't3', 'fields' => ['title' => 'T3']],
                        ],
                    ]),
                    'trunc_b' => new OperationResult(data: [
                        'total' => 4,
                        'items' => [
                            ['id' => 't4', 'fields' => ['title' => 'T4']],
                        ],
                    ]),
                    'exact_a' => new OperationResult(data: [
                        'total' => 2,
                        'items' => [
                            ['id' => 'e1', 'fields' => ['title' => 'E1']],
                            ['id' => 'e2', 'fields' => ['title' => 'E2']],
                        ],
                    ]),
                    'exact_b' => new OperationResult(data: [
                        'total' => 1,
                        'items' => [
                            ['id' => 'e3', 'fields' => ['title' => 'E3']],
                        ],
                    ]),
                    'multi_a' => new OperationResult(data: [
                        'total' => 1,
                        'items' => [
                            'not-an-array',
                            ['id' => '   ', 'fields' => ['title' => 'Blank']],
                            ['id' => ' m1 ', 'display_label' => '   ', 'fields' => ['title' => '   ', 'label' => 'Über']],
                            ['id' => 'm1', 'fields' => ['title' => 'Duplicate ID']],
                        ],
                    ]),
                    'multi_b' => new OperationResult(data: [
                        'total' => 1,
                        'items' => [
                            ['id' => 'm2', 'fields' => ['slug' => ' über ']],
                        ],
                    ]),
                    'fallback_id' => new OperationResult(data: [
                        'total' => 'not-an-int',
                        'items' => [
                            ['id' => 'ent_z', 'fields' => []],
                            ['id' => 'ent_a', 'fields' => []],
                        ],
                    ]),
                    default => new OperationResult(data: ['total' => 0, 'items' => []]),
                };
            }
        };

        $schemaOp = new class ($recordedSchemaInputs) implements OperationInterface {
            /**
             * @param list<array<string, mixed>> $inputs
             */
            public function __construct(public array &$inputs) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.schema',
                    description: 'Schemas',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->inputs[] = $input;
                $entityType = $input['entity_type'] ?? '';

                if ($entityType === 'schema_missing') {
                    throw new EntityNotFoundException('No such entity type.');
                }

                if ($entityType === 'empty_type') {
                    return new OperationResult(data: ['schemas' => ['empty_type' => []]]);
                }

                return new OperationResult(data: [
                    'schemas' => [
                        'sorted_type' => [
                            '' => [],
                            'multi_b' => [],
                            'multi_a' => [],
                        ],
                    ],
                ]);
            }
        };

        $bus = self::makeBus([$listOp, $schemaOp]);
        $resolver = new EntityReferenceOptionResolver($bus, maxInlineOptions: 2);
        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'u1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return ['*'];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
        $context = new ExecutionContext(actor: $actor, correlationId: 'corr-2');

        $resolved = $resolver->resolveForDescriptors([
            // Multi-bundle truncation: trunc_a exceeds cap (total 3 > 2) & exhausts remaining -> breaks before trunc_b
            new FormFieldDescriptor('f_trunc', 'Trunc', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['trunc_a', 'trunc_b']),
            // Multi-bundle exact cap: exact_a fills remaining (total 2 == 2), exact_b probed with limit=1 -> total 3 > 2, not truncated
            new FormFieldDescriptor('f_exact', 'Exact', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['exact_a', 'exact_b']),
            // Order-independent cache key hit
            new FormFieldDescriptor('f_exact_reordered', 'Exact 2', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['exact_b', 'exact_a']),
            // Auto-discovery sorts bundles ['multi_a', 'multi_b'], ignores '', handles trimmed IDs, multibyte duplicate labels
            new FormFieldDescriptor('f_auto_sorted', 'Auto', 'entity_reference', 'text', targetEntityType: 'sorted_type', targetBundles: []),
            // Auto-discovery empty bundles & schema exception
            new FormFieldDescriptor('f_empty', 'Empty', 'entity_reference', 'text', targetEntityType: 'empty_type', targetBundles: []),
            new FormFieldDescriptor('f_schema_err', 'SchemaErr', 'entity_reference', 'text', targetEntityType: 'schema_missing', targetBundles: []),
            // ValidationException and EntityException on entity.list
            new FormFieldDescriptor('f_val_err', 'ValErr', 'entity_reference', 'text', targetEntityType: 'invalid_target', targetBundles: ['b']),
            new FormFieldDescriptor('f_ent_err', 'EntErr', 'entity_reference', 'text', targetEntityType: 'broken_target', targetBundles: ['b']),
            // Fallback ID labels and non-int total
            new FormFieldDescriptor('f_fallback', 'Fallback', 'entity_reference', 'text', targetEntityType: 'content', targetBundles: ['fallback_id']),
        ], $context);

        // Truncated multi-bundle datalist shows "+" and stops after trunc_a
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $resolved['f_trunc']->mode);
        self::assertCount(2, $resolved['f_trunc']->options);
        self::assertSame(
            'Showing 2 of 3+ content (trunc_a, trunc_b) targets. Enter an entity ID directly or select a suggestion.',
            $resolved['f_trunc']->helpText,
        );

        // Exact cap probes exact_b with limit=1 and does NOT show "+"
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $resolved['f_exact']->mode);
        self::assertCount(2, $resolved['f_exact']->options);
        self::assertSame(
            'Showing 2 of 3 content (exact_a, exact_b) targets. Enter an entity ID directly or select a suggestion.',
            $resolved['f_exact']->helpText,
        );
        self::assertSame($resolved['f_exact'], $resolved['f_exact_reordered']);

        // Sorted auto-discovery + trimmed ID + multibyte case-insensitive disambiguation
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $resolved['f_auto_sorted']->mode);
        self::assertSame([
            ['value' => 'm2', 'label' => ' über  (m2)'],
            ['value' => 'm1', 'label' => 'Über (m1)'],
        ], $resolved['f_auto_sorted']->options);

        // Empty bundles & exception fallbacks
        self::assertSame('Target: empty_type.', $resolved['f_empty']->helpText);
        self::assertSame('Target: schema_missing.', $resolved['f_schema_err']->helpText);
        self::assertSame('Target: invalid_target (b).', $resolved['f_val_err']->helpText);
        self::assertSame('Target: broken_target (b).', $resolved['f_ent_err']->helpText);

        // Fallback IDs sorted and non-int total treated as 0 (stays select mode)
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $resolved['f_fallback']->mode);
        self::assertSame([
            ['value' => 'ent_a', 'label' => 'ent_a'],
            ['value' => 'ent_z', 'label' => 'ent_z'],
        ], $resolved['f_fallback']->options);

        // Verify exact OperationRequest inputs (sort, offset, limit, bundle order, truncation skip)
        self::assertSame(
            ['trunc_a', 'exact_a', 'exact_b', 'multi_a', 'multi_b', 'b', 'b', 'fallback_id'],
            array_column($recordedListInputs, 'bundle'),
        );
        self::assertSame(2, $recordedListInputs[0]['limit']);
        self::assertSame([['field' => 'updated_at', 'direction' => 'desc']], $recordedListInputs[0]['sort']);
        self::assertSame(0, $recordedListInputs[0]['offset']);
        self::assertSame(1, $recordedListInputs[2]['limit']); // exact_b probed with limit=1 when remaining === 0
        self::assertSame(1, $recordedListInputs[4]['limit']); // multi_b gets remaining=1 after multi_a took 1
        self::assertSame(['entity_type' => 'sorted_type'], $recordedSchemaInputs[0]);
    }

    public function testCustomDisplayLabelTakesPrecedenceOverFieldFallbacksAndIgnoresLegacyCamelCaseKey(): void
    {
        $listOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.list',
                    description: 'List entities',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: [
                    'total' => 5,
                    'items' => [
                        [
                            'id' => 'prod_1',
                            'display_label' => 'SKU-042 — Widget Pro',
                            'fields' => [
                                'title' => 'Widget Pro',
                                'name' => 'widget_pro',
                                'label' => 'Widget Label',
                                'slug' => 'widget-pro',
                            ],
                        ],
                        [
                            'id' => 'prod_2',
                            'display_label' => 123,
                            'fields' => [
                                'title' => 'Non-String Display Label Fallback',
                            ],
                        ],
                        [
                            'id' => 'prod_3',
                            'display_label' => " \t\n ",
                            'fields' => [
                                'name' => 'Whitespace Display Label Fallback',
                            ],
                        ],
                        [
                            'id' => 'prod_4',
                            'displayLabel' => 'Legacy CamelCase Label',
                            'fields' => [
                                'title' => 'Legacy Key Ignored Fallback',
                            ],
                        ],
                        [
                            'id' => 'prod_5',
                            'fields' => [
                                'slug' => 'missing-display-label-key',
                            ],
                        ],
                    ],
                ]);
            }
        };

        $bus = self::makeBus([$listOp]);
        $resolver = new EntityReferenceOptionResolver($bus);
        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'u1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return ['*'];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
        $context = new ExecutionContext(actor: $actor, correlationId: 'corr-display-label');

        $resolved = $resolver->resolveForDescriptors([
            new FormFieldDescriptor(
                'product',
                'Product',
                'entity_reference',
                'text',
                targetEntityType: 'commerce',
                targetBundles: ['product'],
            ),
        ], $context);

        self::assertSame(EntityReferenceOptions::MODE_SELECT, $resolved['product']->mode);
        self::assertSame([
            ['value' => 'prod_4', 'label' => 'Legacy Key Ignored Fallback'],
            ['value' => 'prod_5', 'label' => 'missing-display-label-key'],
            ['value' => 'prod_2', 'label' => 'Non-String Display Label Fallback'],
            ['value' => 'prod_1', 'label' => 'SKU-042 — Widget Pro'],
            ['value' => 'prod_3', 'label' => 'Whitespace Display Label Fallback'],
        ], $resolved['product']->options);
    }

    /**
     * @param list<OperationInterface> $operations
     */
    private static function makeBus(array $operations): OperationBus
    {
        $registry = new OperationRegistry();
        foreach ($operations as $operation) {
            $registry->register($operation);
        }

        $policy = new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}
        };

        return new OperationBus(
            registry: $registry,
            policyEnforcer: $policy,
            auditLogger: new NullAuditLogger(),
            schemaValidator: new JsonSchemaValidator(),
        );
    }
}
