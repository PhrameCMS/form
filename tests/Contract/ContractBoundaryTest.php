<?php

declare(strict_types=1);

namespace PhrameCms\Form\Tests\Contract;

use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Form\Bridge\FormSiteAssetProvider;
use PhrameCms\Form\Bridge\FormSiteTemplateNamespaceProvider;
use PhrameCms\Form\Bridge\FormTemplateFilterProvider;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Form\EntityReferenceOptionResolver;
use PhrameCms\Form\EntityReferenceOptions;
use PhrameCms\Form\EnumLabelFormatter;
use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FieldWidgetResolver;
use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Form\FormSubmission;
use PhrameCms\Form\FormView;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;

final class ContractBoundaryTest extends TestCase
{
    public function testZeroTwigAndZeroPsrHttpImportsAnywhereInSrc(): void
    {
        $srcRoot = dirname(__DIR__, 2) . '/src';
        self::assertDirectoryExists($srcRoot);

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
        $checkedFiles = 0;

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getRealPath();
            self::assertNotFalse($path);

            $contents = file_get_contents($path);
            self::assertIsString($contents);

            self::assertStringNotContainsString(
                'Twig\\',
                $contents,
                sprintf('File "%s" must not reference any Twig\\* types.', $path),
            );
            self::assertStringNotContainsString(
                'Psr\\Http\\',
                $contents,
                sprintf('File "%s" must not reference any Psr\\Http\\* types.', $path),
            );

            ++$checkedFiles;
        }

        self::assertGreaterThan(0, $checkedFiles);
    }

    public function testPublicSignaturesNeverLeakTwigOrPsrHttpTypes(): void
    {
        $classes = [
            FormModule::class,
            FormException::class,
            FieldFormWidgetInterface::class,
            ContextAwareFieldFormWidgetInterface::class,
            RepeaterItemFieldFormWidgetInterface::class,
            FieldCoercionResult::class,
            FieldWidgetContext::class,
            FieldWidgetResolver::class,
            EnumLabelFormatter::class,
            FormFieldDescriptor::class,
            EntityReferenceOptions::class,
            EntityReferenceOptionResolver::class,
            SchemaFormMapper::class,
            FormViewBuilder::class,
            FormDefinition::class,
            FormView::class,
            FormSubmission::class,
            FormProcessor::class,
            FormSiteTemplateNamespaceProvider::class,
            FormTemplateFilterProvider::class,
            FormSiteAssetProvider::class,
        ];

        foreach ($classes as $className) {
            $reflection = new ReflectionClass($className);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $returnType = $method->getReturnType();
                if ($returnType instanceof ReflectionNamedType) {
                    self::assertStringNotContainsString('Twig\\', $returnType->getName());
                    self::assertStringNotContainsString('Psr\\Http\\', $returnType->getName());
                }

                foreach ($method->getParameters() as $parameter) {
                    $paramType = $parameter->getType();
                    if ($paramType instanceof ReflectionNamedType) {
                        self::assertStringNotContainsString('Twig\\', $paramType->getName());
                        self::assertStringNotContainsString('Psr\\Http\\', $paramType->getName());
                    }
                }
            }
        }
    }

    public function testServiceTagsExceptionHierarchyAndBundledDirectories(): void
    {
        self::assertSame('phrame.field_widget', FieldFormWidgetInterface::SERVICE_TAG);
        self::assertSame('phrame.form', FormModule::NAME);
        self::assertSame('form', FormModule::TEMPLATE_NAMESPACE);
        self::assertSame('form', FormModule::ASSET_NAMESPACE);
        self::assertSame('site', FormModule::SITE_SCOPE);
        self::assertSame('admin', FormModule::ADMIN_SCOPE);

        $exception = new FormException('Invalid form.');
        self::assertInstanceOf(CoreException::class, $exception);

        self::assertDirectoryExists(FormModule::templatesDir());
        self::assertFileExists(FormModule::templatesDir() . '/form.html.twig');
        self::assertFileExists(FormModule::templatesDir() . '/fields.html.twig');
        self::assertDirectoryExists(FormModule::assetsDir());
        self::assertFileExists(FormModule::assetsDir() . '/form.js');
    }

    public function testFormViewBuilderExcludesAdminDiffHelpers(): void
    {
        $reflection = new ReflectionClass(FormViewBuilder::class);

        self::assertFalse($reflection->hasMethod('buildDiffPreview'));
        self::assertFalse($reflection->hasMethod('buildRevisionFieldDiff'));
        self::assertFalse($reflection->hasMethod('formatDisplayValue'));
    }
}
