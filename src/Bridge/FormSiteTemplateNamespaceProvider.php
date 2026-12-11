<?php

declare(strict_types=1);

namespace PhrameCms\Form\Bridge;

use PhrameCms\Form\FormModule;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;

final readonly class FormSiteTemplateNamespaceProvider implements SiteTemplateNamespaceProviderInterface
{
    /**
     * @return array<string, string>
     */
    public function namespaces(): array
    {
        return [
            FormModule::TEMPLATE_NAMESPACE => FormModule::templatesDir(),
        ];
    }
}
