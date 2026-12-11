<?php

declare(strict_types=1);

namespace PhrameCms\Form\Bridge;

use PhrameCms\Form\Exception\FormException;
use PhrameCms\Form\FormModule;
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;

final readonly class FormSiteAssetProvider implements SiteAssetProviderInterface
{
    private const string PREFIX_PATTERN = '/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]+\z/';

    /** @var list<string> */
    private array $pathPrefixes;

    private string $assetsUrlPrefix;

    /**
     * @param list<string> $pathPrefixes
     *
     * @throws FormException
     */
    public function __construct(
        array $pathPrefixes = ['/'],
        string $assetsUrlPrefix = FormModule::DEFAULT_SITE_ASSETS_PREFIX,
    ) {
        $normalized = rtrim($assetsUrlPrefix, '/');
        if (preg_match(self::PREFIX_PATTERN, $normalized) !== 1) {
            throw new FormException(sprintf(
                'Invalid site assets URL prefix "%s": must be a non-root same-origin path starting with "/".',
                $assetsUrlPrefix,
            ));
        }

        $this->pathPrefixes = $pathPrefixes;
        $this->assetsUrlPrefix = $normalized;
    }

    public function namespace(): string
    {
        return FormModule::ASSET_NAMESPACE;
    }

    /**
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array
    {
        return [
            'form.js' => [
                'path' => FormModule::assetsDir() . '/form.js',
                'contentType' => 'application/javascript; charset=utf-8',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function stylesheets(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function scripts(): array
    {
        return [
            $this->assetsUrlPrefix . '/ext/' . FormModule::ASSET_NAMESPACE . '/form.js',
        ];
    }

    /**
     * @return list<string>
     */
    public function pathPrefixes(): array
    {
        return $this->pathPrefixes;
    }
}
