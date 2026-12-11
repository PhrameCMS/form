<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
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

        try {
            new EntityReferenceOptionResolver($bus, 0);
            self::fail('Expected FormException for 0 maxInlineOptions.');
        } catch (FormException $exception) {
            self::assertStringContainsString('between 1 and 500', $exception->getMessage());
        }

        $this->expectException(FormException::class);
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
                        ['id' => 'ent_b', 'displayLabel' => 'Alpha'],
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
