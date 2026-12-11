<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\Bridge\FormSiteAssetProvider;
use PhrameCms\Form\Bridge\FormSiteTemplateNamespaceProvider;
use PhrameCms\Form\Bridge\FormTemplateFilterProvider;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use Psr\Container\ContainerInterface;

final readonly class FormModule implements ModuleInterface
{
    public const string NAME = 'phrame.form';
    public const string TEMPLATE_NAMESPACE = 'form';
    public const string ASSET_NAMESPACE = 'form';
    public const string SITE_SCOPE = 'site';
    public const string ADMIN_SCOPE = 'admin';
    public const string DEFAULT_SITE_ASSETS_PREFIX = '/theme/assets';

    /**
     * @param list<string> $siteAssetPathPrefixes Path prefixes where form.js is enqueued when `$exposeSiteAssets` is true.
     */
    public function __construct(
        private bool $exposeSiteAssets = false,
        private array $siteAssetPathPrefixes = ['/'],
        private string $siteAssetsUrlPrefix = self::DEFAULT_SITE_ASSETS_PREFIX,
        private int $maxInlineReferenceOptions = EntityReferenceOptionResolver::DEFAULT_MAX_INLINE_OPTIONS,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [EntityModule::NAME];
    }

    /** Absolute path to bundled `@form` Twig partials (`templates/`). */
    public static function templatesDir(): string
    {
        return dirname(__DIR__) . '/templates';
    }

    /** Absolute path to bundled progressive-enhancement assets (`assets/`). */
    public static function assetsDir(): string
    {
        return dirname(__DIR__) . '/assets';
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $exposeSiteAssets = $this->exposeSiteAssets;
        $siteAssetPathPrefixes = $this->siteAssetPathPrefixes;
        $siteAssetsUrlPrefix = $this->siteAssetsUrlPrefix;
        $maxInlineReferenceOptions = $this->maxInlineReferenceOptions;

        $builder->singleton(
            SchemaFormMapper::class,
            static fn(ContainerInterface $container): SchemaFormMapper => new SchemaFormMapper(
                widgets: self::resolveFieldWidgets($container),
                defaultScope: self::SITE_SCOPE,
            ),
        );

        $builder->singleton(
            FormViewBuilder::class,
            static fn(ContainerInterface $container): FormViewBuilder => new FormViewBuilder(
                widgets: self::resolveFieldWidgets($container),
                defaultScope: self::SITE_SCOPE,
            ),
        );

        $builder->singleton(
            EntityReferenceOptionResolver::class,
            static fn(ContainerInterface $container): EntityReferenceOptionResolver => new EntityReferenceOptionResolver(
                operationBus: self::resolveTyped($container, OperationBus::class, OperationBus::class),
                maxInlineOptions: $maxInlineReferenceOptions,
            ),
        );

        $builder->singleton(
            FormProcessor::class,
            static fn(ContainerInterface $container): FormProcessor => new FormProcessor(
                mapper: self::resolveTyped($container, SchemaFormMapper::class, SchemaFormMapper::class),
                viewBuilder: self::resolveTyped($container, FormViewBuilder::class, FormViewBuilder::class),
                schemaValidator: $container->has(SchemaValidatorInterface::class)
                    ? self::resolveTyped($container, SchemaValidatorInterface::class, SchemaValidatorInterface::class)
                    : new JsonSchemaValidator(),
            ),
        );

        if (interface_exists(SiteTemplateNamespaceProviderInterface::class)) {
            $builder->singleton(
                FormSiteTemplateNamespaceProvider::class,
                static fn(): FormSiteTemplateNamespaceProvider => new FormSiteTemplateNamespaceProvider(),
                [SiteTemplateNamespaceProviderInterface::SERVICE_TAG],
            );
        }

        if (interface_exists(TemplateFilterProviderInterface::class)) {
            $builder->singleton(
                FormTemplateFilterProvider::class,
                static fn(): FormTemplateFilterProvider => new FormTemplateFilterProvider(),
                [TemplateFilterProviderInterface::SERVICE_TAG],
            );
        }

        if ($exposeSiteAssets && interface_exists(SiteAssetProviderInterface::class)) {
            $builder->singleton(
                FormSiteAssetProvider::class,
                static fn(): FormSiteAssetProvider => new FormSiteAssetProvider(
                    pathPrefixes: $siteAssetPathPrefixes,
                    assetsUrlPrefix: $siteAssetsUrlPrefix,
                ),
                [SiteAssetProviderInterface::SERVICE_TAG],
            );
        }
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @return list<FieldFormWidgetInterface>
     *
     * @throws FormException
     */
    private static function resolveFieldWidgets(ContainerInterface $container): array
    {
        $widgets = [];

        if ($container instanceof TaggedContainerInterface) {
            foreach ($container->tagged(FieldFormWidgetInterface::SERVICE_TAG) as $widget) {
                if (!$widget instanceof FieldFormWidgetInterface) {
                    throw new FormException(sprintf(
                        'Service tagged "%s" must implement %s, got %s.',
                        FieldFormWidgetInterface::SERVICE_TAG,
                        FieldFormWidgetInterface::class,
                        get_debug_type($widget),
                    ));
                }

                $widgets[] = $widget;
            }
        }

        return $widgets;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $expectedClass
     *
     * @return T
     *
     * @throws FormException
     */
    private static function resolveTyped(ContainerInterface $container, string $serviceId, string $expectedClass): object
    {
        $service = $container->get($serviceId);

        if (!$service instanceof $expectedClass) {
            throw new FormException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $serviceId,
                $expectedClass,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
