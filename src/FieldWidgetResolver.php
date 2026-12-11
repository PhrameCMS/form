<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;

/**
 * Deterministic two-tier widget resolution shared by {@see SchemaFormMapper} and {@see FormViewBuilder}.
 *
 * Matching {@see ContextAwareFieldFormWidgetInterface} implementations take precedence
 * over type-only {@see FieldFormWidgetInterface} widgets, preserving caller priority
 * order within each tier.
 */
final readonly class FieldWidgetResolver
{
    /**
     * @param list<FieldFormWidgetInterface> $widgets
     */
    public static function resolve(array $widgets, FieldWidgetContext $context): ?FieldFormWidgetInterface
    {
        foreach ($widgets as $widget) {
            if ($widget instanceof ContextAwareFieldFormWidgetInterface && $widget->supportsContext($context)) {
                return $widget;
            }
        }

        foreach ($widgets as $widget) {
            if (!$widget instanceof ContextAwareFieldFormWidgetInterface && $widget->supports($context->fieldType)) {
                return $widget;
            }
        }

        return null;
    }
}
