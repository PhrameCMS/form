<?php

declare(strict_types=1);

namespace PhrameCms\Form\Contract;

use PhrameCms\Form\FieldWidgetContext;

/**
 * Optional companion interface for {@see FieldFormWidgetInterface} implementations that
 * inspect field metadata beyond the base field type (including `$context->scope` and
 * `$context->textFormat`).
 *
 * Implementations that only handle a contextual subset of a base field type SHOULD
 * return false from `supports(string $fieldType)` so type-only callers do not
 * inadvertently select them for unrelated fields of the same base type.
 */
interface ContextAwareFieldFormWidgetInterface extends FieldFormWidgetInterface
{
    public function supportsContext(FieldWidgetContext $context): bool;
}
