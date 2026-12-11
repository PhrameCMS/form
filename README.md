<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Form (`phramecms/form`)

Twig-free, HTTP-free Interactive Form Engine module for **PhrameCMS** (Wave 2).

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
- `phramecms/core`, `phramecms/entity`
- Optional (`suggest`): `phramecms/theme` for `@form` templates, `form_enum_label` filter, and opt-in `form.js`

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution, RFC 004, and architecture docs.
