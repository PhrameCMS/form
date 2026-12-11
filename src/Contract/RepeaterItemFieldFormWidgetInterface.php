<?php

declare(strict_types=1);

namespace PhrameCms\Form\Contract;

/**
 * Optional companion interface for {@see FieldFormWidgetInterface} implementations
 * that supply a single-item template partial for multi-value fields.
 *
 * When a multi-value field resolves a widget implementing this interface and
 * `itemTemplate()` returns a non-null template name, `@form/fields.html.twig`
 * renders that partial inside PhrameCMS's built-in `[data-repeater]` wrapper.
 */
interface RepeaterItemFieldFormWidgetInterface extends FieldFormWidgetInterface
{
    /**
     * Optional single-item template partial (e.g. `@my_module/widgets/media_item.html.twig`).
     *
     * Receives: `field`, `item_value`, `input_name`, `input_id`, `aria_label`, `is_template`, `index`.
     */
    public function itemTemplate(): ?string;
}
