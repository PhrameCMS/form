<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Bridge\FormSiteAssetProvider;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Form\EntityReferenceOptionResolver;
use PhrameCms\Form\EntityReferenceOptions;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\ThemeModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;

final class FormModuleAndThemeBridgeTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    public function testFormModuleBootsWithoutThemeAndDefaultsToSiteScope(): void
    {
        $module = new FormModule();
        self::assertSame(FormModule::NAME, $module->name());
        self::assertSame([EntityModule::NAME], $module->dependencies());

        $adminWidget = new class implements ContextAwareFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return false;
            }

            public function supportsContext(FieldWidgetContext $context): bool
            {
                return $context->scope === FormModule::ADMIN_SCOPE && $context->fieldType === 'text';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'textarea';
            }

            public function template(): string
            {
                return '@admin/rich.html.twig';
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

        $widgetModule = new readonly class ($adminWidget) implements ModuleInterface {
            public function __construct(private FieldFormWidgetInterface $widget) {}

            public function name(): string
            {
                return 'test.widgets';
            }

            public function dependencies(): array
            {
                return [FormModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $widget = $this->widget;
                $builder->singleton('test.admin_widget', static fn(): FieldFormWidgetInterface => $widget, [FieldFormWidgetInterface::SERVICE_TAG]);
                $builder->singleton(PolicyEnforcerInterface::class, static fn(): PolicyEnforcerInterface => new class implements PolicyEnforcerInterface {
                    public function assertAllowed(
                        ActorInterface $actor,
                        string $operation,
                        array $requiredPermissions,
                        array $context = [],
                    ): void {}
                });
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new EntityModule(),
            $module,
            $widgetModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $mapper = $container->get(SchemaFormMapper::class);
        $viewBuilder = $container->get(FormViewBuilder::class);
        $resolver = $container->get(EntityReferenceOptionResolver::class);
        $processor = $container->get(FormProcessor::class);

        self::assertInstanceOf(SchemaFormMapper::class, $mapper);
        self::assertInstanceOf(FormViewBuilder::class, $viewBuilder);
        self::assertInstanceOf(EntityReferenceOptionResolver::class, $resolver);
        self::assertInstanceOf(FormProcessor::class, $processor);

        // Default 'site' scope prevents admin-only widget from leaking into site forms
        $descriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => ['body' => ['type' => 'string']],
        ]);
        self::assertNull($descriptors[0]->widgetTemplate);

        // Explicit 'admin' scope resolves it
        $adminDescriptors = $mapper->mapFields([
            'type' => 'object',
            'properties' => ['body' => ['type' => 'string']],
        ], scope: FormModule::ADMIN_SCOPE);
        self::assertSame('@admin/rich.html.twig', $adminDescriptors[0]->widgetTemplate);
    }

    public function testHeadlessWithThemeRegistersZeroRoutesWhileOptInExposesFormJs(): void
    {
        // Default exposeSiteAssets: false -> ZERO routes registered by ThemeRouteProvider
        $headlessKernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new RoutingModule(),
            new ThemeModule(),
            new EntityModule(),
            new FormModule(),
        ]);
        $headlessKernel->boot();

        $routes = $headlessKernel->container()->get(RouteCollection::class);
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame([], $routes->all());

        $headlessAssetRegistry = $headlessKernel->container()->get(ThemeModule::SITE_ASSET_REGISTRY_SERVICE);
        self::assertInstanceOf(AssetRegistry::class, $headlessAssetRegistry);
        self::assertSame([], $headlessAssetRegistry->namespaces());
        self::assertSame([], $headlessAssetRegistry->scriptsForPath('/'));

        // Opt-in exposeSiteAssets: true -> serves /assets/ext/form/form.js and scopes scripts to /contact
        $optInKernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new RoutingModule(),
            new ThemeModule(siteAssetsUrlPrefix: '/assets/'),
            new EntityModule(),
            new FormModule(
                exposeSiteAssets: true,
                siteAssetPathPrefixes: ['/contact'],
                siteAssetsUrlPrefix: '/assets/',
            ),
        ]);
        $optInKernel->boot();

        $container = $optInKernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $psr17 = new Psr17Factory();

        $jsResp = $httpKernel->handle($psr17->createServerRequest('GET', '/assets/ext/form/form.js'));
        self::assertSame(200, $jsResp->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $jsResp->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $jsResp->getHeaderLine('X-Content-Type-Options'));
        $jsBody = (string) $jsResp->getBody();
        self::assertStringContainsString('data-repeater', $jsBody);
        self::assertStringContainsString('data-color-field', $jsBody);
        self::assertStringContainsString('data-slug-target', $jsBody);

        $assetRegistry = $container->get(ThemeModule::SITE_ASSET_REGISTRY_SERVICE);
        self::assertInstanceOf(AssetRegistry::class, $assetRegistry);
        self::assertSame(['/assets/ext/form/form.js'], $assetRegistry->scriptsForPath('/contact'));
        self::assertSame([], $assetRegistry->scriptsForPath('/about'));
    }

    public function testRendersFormAndFieldsTwigPartialsAcrossAllControlsAndEscapesXss(): void
    {
        $widgetDir = $this->createTempDir();
        file_put_contents($widgetDir . '/custom_full.html.twig', '<div class="custom-full">{{ field.input_name }}={{ field.value }}</div>');
        file_put_contents($widgetDir . '/custom_item.html.twig', '<input class="custom-item" name="{{ input_name }}" value="{{ item_value }}">');

        $customFullWidget = new class implements FieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'custom_full';
            }

            public function inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string
            {
                return 'text';
            }

            public function template(): string
            {
                return '@demo_widgets/custom_full.html.twig';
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

        $customItemWidget = new class implements RepeaterItemFieldFormWidgetInterface {
            public function supports(string $fieldType): bool
            {
                return $fieldType === 'custom_item';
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
                return '@demo_widgets/custom_item.html.twig';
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

        $demoModule = new readonly class ($widgetDir, $customFullWidget, $customItemWidget) implements ModuleInterface {
            public function __construct(
                private string $widgetDir,
                private FieldFormWidgetInterface $fullWidget,
                private FieldFormWidgetInterface $itemWidget,
            ) {}

            public function name(): string
            {
                return 'test.demo_widgets';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME, FormModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $dir = $this->widgetDir;
                $full = $this->fullWidget;
                $item = $this->itemWidget;

                $builder->singleton('test.demo_ns', static fn(): SiteTemplateNamespaceProviderInterface => new readonly class ($dir) implements SiteTemplateNamespaceProviderInterface {
                    public function __construct(private string $dir) {}

                    public function namespaces(): array
                    {
                        return ['demo_widgets' => $this->dir];
                    }
                }, [SiteTemplateNamespaceProviderInterface::SERVICE_TAG]);

                $builder->singleton('test.full_w', static fn(): FieldFormWidgetInterface => $full, [FieldFormWidgetInterface::SERVICE_TAG]);
                $builder->singleton('test.item_w', static fn(): FieldFormWidgetInterface => $item, [FieldFormWidgetInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new RoutingModule(),
            new ThemeModule(),
            new EntityModule(),
            new FormModule(),
            $demoModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $processor = $container->get(FormProcessor::class);
        $renderer = $container->get(TemplateRendererInterface::class);
        $responder = $container->get(HtmlResponderInterface::class);
        self::assertInstanceOf(FormProcessor::class, $processor);
        self::assertInstanceOf(TemplateRendererInterface::class, $renderer);
        self::assertInstanceOf(HtmlResponderInterface::class, $responder);

        $definition = new FormDefinition(
            id: 'contact',
            action: '/contact',
            method: 'POST',
            submitLabel: 'Send message',
            descriptors: [
                new FormFieldDescriptor('source', 'Source', 'string', 'hidden', defaultValue: 'landing'),
                new FormFieldDescriptor('name', 'Name', 'string', 'text', required: true, placeholder: 'Ada', autocomplete: 'name'),
                new FormFieldDescriptor('secret', 'Secret', 'string', 'password', required: true),
                new FormFieldDescriptor('subscribe', 'Subscribe', 'boolean', 'checkbox', defaultValue: true),
                new FormFieldDescriptor('priority', 'Priority', 'string', 'text', enumOptions: ['low_priority', 'high_priority']),
                new FormFieldDescriptor('message', 'Message', 'text', 'textarea', description: 'Tell us more.'),
                new FormFieldDescriptor('meta', 'Metadata', 'json', 'json'),
                new FormFieldDescriptor('brand_color', 'Brand Color', 'color', 'color', required: true),
                new FormFieldDescriptor('accent_color', 'Accent Color', 'color', 'color', required: false),
                new FormFieldDescriptor('ref_select', 'Category', 'entity_reference', 'text', targetEntityType: 'content'),
                new FormFieldDescriptor('ref_datalist', 'Tag Ref', 'entity_reference', 'text', targetEntityType: 'content'),
                new FormFieldDescriptor('tags', 'Tags', 'string', 'text', multiple: true, cardinality: 3),
                new FormFieldDescriptor('custom_full', 'Custom Full', 'custom_full', 'text', widgetTemplate: '@demo_widgets/custom_full.html.twig'),
                new FormFieldDescriptor('custom_items', 'Custom Items', 'custom_item', 'text', multiple: true, cardinality: -1),
            ],
        );

        $submission = $processor->process(
            definition: $definition,
            rawBody: [
                'source' => 'landing',
                'name' => '<script>alert(1)</script>',
                'secret' => '', // triggers required error!
                'subscribe' => '1',
                'priority' => 'high_priority',
                'message' => 'Hello',
                'meta' => '{"k":1}',
                'brand_color' => '#2563eb',
                'accent_color' => ['enabled' => '1', 'value' => '#10b981'],
                'tags' => ['alpha', 'beta'],
                'custom_full' => 'val',
                'custom_items' => ['one'],
            ],
            csrfToken: 'csrf_abc123',
            referenceOptions: [
                'ref_select' => EntityReferenceOptions::select([['value' => 'c1', 'label' => 'General']]),
                'ref_datalist' => EntityReferenceOptions::datalist([['value' => 't1', 'label' => 'Support']], 'Pick suggestion'),
            ],
        );
        self::assertFalse($submission->valid);

        $html = (string) $responder->html('@form/form.html.twig', ['form' => $submission->view])->getBody();

        self::assertStringContainsString('id="contact"', $html);
        self::assertStringContainsString('action="/contact"', $html);
        self::assertStringContainsString('name="_csrf" value="csrf_abc123"', $html);
        self::assertStringContainsString('type="hidden"', $html);
        self::assertStringContainsString('name="source"', $html);
        // XSS escaped!
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        // Password input never pre-populated
        self::assertStringContainsString('type="password"', $html);
        self::assertStringContainsString('Field &quot;secret&quot; is required.', $html);
        // form_enum_label filter humanized enum options
        self::assertStringContainsString('High Priority', $html);
        self::assertStringContainsString('Low Priority', $html);
        // Plain JSON textarea (zero admin json toolbar)
        self::assertStringNotContainsString('data-json-toolbar', $html);
        self::assertStringContainsString('phrame-form-textarea-mono', $html);
        // Repeater, color, datalist, custom widgets
        self::assertStringContainsString('data-repeater-max="3"', $html);
        self::assertStringContainsString('<template data-repeater-template>', $html);
        self::assertStringContainsString('data-color-field="required"', $html);
        self::assertStringContainsString('data-color-field="optional"', $html);
        self::assertStringContainsString('<datalist id="contact_ref_datalist_options">', $html);
        self::assertStringContainsString('<div class="custom-full">custom_full=val</div>', $html);
        self::assertStringContainsString('<input class="custom-item" name="custom_items[]" value="one">', $html);
        self::assertStringContainsString('Send message', $html);
    }

    public function testFormSiteAssetProviderRejectsInvalidPrefixAndInvalidTaggedWidgetThrows(): void
    {
        try {
            new FormSiteAssetProvider(assetsUrlPrefix: '/');
            self::fail('Expected FormException for root assetsUrlPrefix.');
        } catch (FormException $exception) {
            self::assertStringContainsString('Invalid site assets URL prefix', $exception->getMessage());
        }

        $badModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_widget';
            }

            public function dependencies(): array
            {
                return [FormModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('bad.widget', static fn(): stdClass => new stdClass(), [FieldFormWidgetInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new EntityModule(),
            new FormModule(),
            $badModule,
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(SchemaFormMapper::class);
            self::fail('Expected ContainerException wrapping FormException.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(FormException::class, $exception->getPrevious());
            self::assertStringContainsString('Service tagged "phrame.field_widget" must implement', $exception->getPrevious()->getMessage());
        }
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame-form-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            $path = $item->getPathname();
            if ($item->isLink() || $item->isFile()) {
                unlink($path);
            } elseif ($item->isDir()) {
                rmdir($path);
            }
        }

        rmdir($dir);
    }
}
