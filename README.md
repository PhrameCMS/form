<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Form (`phramecms/form`)

Twig-free, HTTP-free Interactive Form Engine module for **PhrameCMS** (Wave 2).

## Installation

```bash
composer require phramecms/form
```

Install `phramecms/theme` optionally if you want automatic `@form` Twig template namespace registration (`@form/form.html.twig`, `@form/fields.html.twig`), the `form_enum_label` filter, and opt-in `assets/form.js` progressive enhancement.

## Quick Start (`FormModule` + `FormProcessor`)

Register `FormModule` in your PhrameCMS `Kernel` alongside `EntityModule` (and its required modules). By default, `FormModule` scopes `SchemaFormMapper` and `FormViewBuilder` to `FormModule::SITE_SCOPE` (`'site'`) so `'admin'`-scoped widgets never leak into public forms, and sets `$exposeSiteAssets = false` so headless sites never expose `/theme/assets/*` routes:

```php
<?php

declare(strict_types=1);

use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Form\SchemaFormMapper;

// Register FormModule in your Kernel alongside EntityModule.
// Pass exposeSiteAssets: true only when serving HTML forms with phramecms/theme.
$formModule = new FormModule(exposeSiteAssets: false);

// Resolve services from the booted container:
/** @var SchemaFormMapper $mapper */
$mapper = $container->get(SchemaFormMapper::class);
/** @var FormProcessor $processor */
$processor = $container->get(FormProcessor::class);

$definition = FormDefinition::fromSchema(
    id: 'contact',
    jsonSchema: [
        'type' => 'object',
        'required' => ['email', 'message'],
        'properties' => [
            'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 120],
            'message' => ['type' => 'string', 'minLength' => 10],
        ],
        'additionalProperties' => false,
    ],
    mapper: $mapper,
    action: '/contact',
    submitLabel: 'Send message',
);

// GET: build an initial FormView (CSRF tokens are generated/verified upstream by phramecms/routing)
$initialView = $processor->createView(
    definition: $definition,
    csrfToken: $csrfToken,
);

// POST: coerce, validate against $definition->jsonSchema, and build the response FormView
$submission = $processor->process(
    definition: $definition,
    rawBody: $parsedPostBody,
    csrfToken: $csrfToken,
);

if ($submission->valid) {
    $typedPayload = $submission->data; // ['email' => '...', 'message' => '...']
} else {
    $viewWithErrors = $submission->view; // Password fields are unconditionally wiped to ''
}
```

## Responsibilities

- **Schema-Driven Form Mapping & View Building**: Maps entity bundle schemas and standalone JSON Schemas to `FormFieldDescriptor` lists (`SchemaFormMapper`), coerces HTML form submissions, and builds template-ready view models (`FormViewBuilder`) with configurable field-name prefixes, DOM ID prefixes, and unconditional password wipe-on-error.
- **Scoped Field Widgets (`phrame.field_widget`)**: Deterministic two-tier widget resolution (`FieldWidgetResolver`) with `FieldWidgetContext::$scope` (`'admin'` vs. `'site'`), `ContextAwareFieldFormWidgetInterface`, `RepeaterItemFieldFormWidgetInterface`, and `FieldCoercionResult::delegate()` for presentation-only widgets.
- **Standalone Public Forms**: Immutable `FormDefinition`, `FormView`, `FormSubmission`, and `FormProcessor` for non-entity web forms (contact, registration, profile, search) with JSON Schema + custom validation and optional `_csrf` hidden-input rendering.
- **Optional `phramecms/theme` Bridge**: Auto-wires `@form` Twig partials (`@form/form.html.twig`, `@form/fields.html.twig`), the `form_enum_label` filter, and opt-in vanilla `assets/form.js` whenever `phramecms/theme` is installed — exposing zero `/theme/assets/*` routes on headless sites by default.

## Explicitly Out of Scope

- HTTP routing, CSRF validation, or session management (handled by `phramecms/routing::CsrfMiddleware` and `phramecms/user::SessionAuthMiddleware`)
- Read-only field formatters or diff/revision display builders (`phramecms/admin`)
- File uploads / managed media pickers (RFC 001 `phramecms/media`)
- Direct Twig or PSR-7/15 dependencies in `require`

## Dependencies

- PHP `^8.5`
- `phramecms/core`, `phramecms/entity`, `psr/container`
- Optional (`suggest`): `phramecms/theme` for `@form` templates, `form_enum_label` filter, and opt-in `form.js`

## Verification

All checks run in-process with zero external database or web servers:

```bash
composer check
```

`composer check` runs:
- `composer lint` — PHP syntax checks across `src/` and `tests/`
- `composer stan` — PHPStan max-level static analysis
- `composer cs:check` — PER-CS / PHP-CS-Fixer style check (`composer cs:fix` to auto-fix)
- `composer test` — PHPUnit test suite

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution, RFC 004, and architecture docs.
