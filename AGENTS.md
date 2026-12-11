# AGENTS.md — `phramecms/form`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://github.com/PhrameCMS/cms/blob/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/form` is the Wave-2 Interactive Form Engine for PhrameCMS:
- Schema-driven form descriptors, coercion, and view building (`FormFieldDescriptor`, `SchemaFormMapper`, `FormViewBuilder`, `FieldCoercionResult`, `EnumLabelFormatter`)
- Scoped field widget contracts & resolution (`FieldFormWidgetInterface` / `phrame.field_widget`, `ContextAwareFieldFormWidgetInterface`, `RepeaterItemFieldFormWidgetInterface`, `FieldWidgetContext`, `FieldWidgetResolver`)
- RBAC-respecting `EntityReferenceOptions` & `EntityReferenceOptionResolver`
- Standalone public form workflow (`FormDefinition`, `FormView`, `FormSubmission`, `FormProcessor`)
- Optional `phramecms/theme` bridge (`@form/form.html.twig`, `@form/fields.html.twig`, `FormSiteTemplateNamespaceProvider`, `FormTemplateFilterProvider`, opt-in `FormSiteAssetProvider` + `assets/form.js`)

## Zero Vendor Leak Boundary (Twig-Free & HTTP-Free)
- `phramecms/form` MUST remain strictly Twig-free and PSR-7/PSR-15 HTTP-free.
- `Twig\*` and `Psr\Http\*` types MUST NEVER appear anywhere in `src/`.
- Optional `phramecms/theme` integration MUST guard on `interface_exists(...)` inside `FormModule`.

## Security & Isolation Invariants (Non-Negotiable)
- **Password wipe-on-error**: `FormViewBuilder` MUST ALWAYS emit `'value' => ''` (and `'values' => ['']` when multiple) for any descriptor with `inputType === 'password'`, even on raw validation failures.
- **Same-origin form actions**: `FormDefinition` MUST validate `$action` as `''` or a same-origin relative path matching `/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/` and reject POST `_csrf` field-name collisions when `$fieldNamePrefix === ''`.
- **Cross-surface widget isolation**: `FormModule` defaults `SchemaFormMapper` and `FormViewBuilder` to `FormModule::SITE_SCOPE` (`'site'`) so `'admin'`-scoped widgets never leak into public forms.
- **Headless safety**: `FormModule::$exposeSiteAssets` MUST default to `false` so bundling `phramecms/form` never exposes `/theme/assets/*` routes on headless sites.

## Strict Boundaries (Non-Goals)
- No HTTP routing, CSRF token verification, or session handling (`phramecms/routing`, `phramecms/user`)
- No Admin diff/revision view helpers (`PhrameCms\Admin\Http\DiffViewBuilder`)
- No read-only field formatters or file/media upload pipelines
- No required dependencies on `twig/twig`, `psr/http-*`, `phramecms/routing`, `phramecms/theme`, `phramecms/config`, `phramecms/user`, or `phramecms/admin`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Form\` -> `src/`, tests: `PhrameCms\Form\Tests\` -> `tests/`.
- All tests MUST run in-process with zero external DB servers or live web servers.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open GitHub issue blockers.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
