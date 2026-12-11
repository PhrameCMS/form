<?php

declare(strict_types=1);

namespace PhrameCms\Form\Bridge;

use PhrameCms\Form\EnumLabelFormatter;
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;

final readonly class FormTemplateFilterProvider implements TemplateFilterProviderInterface
{
    /**
     * @return list<TemplateFilterDefinition>
     */
    public function filters(): array
    {
        return [
            new TemplateFilterDefinition(
                name: 'form_enum_label',
                callable: [EnumLabelFormatter::class, 'humanize'],
                isSafeHtml: false,
                scopes: [],
            ),
        ];
    }
}
