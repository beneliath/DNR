# MOED button design system

MOED and MessageMonkey share the text action component in [buttons.css](../src/assets/css/buttons.css). The shared page head loads the built stylesheet after the workspace and page styles. Use the component on buttons with text, including visible labels beside icons, and on links that look like actions. Keep the element appropriate to the operation. A link navigates, a submit button submits its form, and a local command uses `type="button"`.

## Choosing an action

| Purpose | Markup | Appearance and placement |
| --- | --- | --- |
| Primary | `data-button="primary"` | Solid iris with white text. Use once per task, at the end of its action row. |
| Secondary | `data-button="secondary"` | Outlined surface. Use for alternatives, tools, and Search or Apply at rest. |
| Tertiary | `data-button="tertiary"` | Quiet text with a full hit area. Use for Cancel, Close, Clear, Back and reversible resets. |
| Destructive | `data-button="destructive"` | Red text and outline. Separate it from routine actions. Reserve solid red for the final destructive confirmation. |
| Selection | `data-button="toggle" aria-pressed="false"` | A tint and an even 2 px stroke on all sides identify the selected choice in both themes. The stroke stays inside the control so the label and adjacent actions stay in place. |
| Pending | `data-pending-reminder="unique-form-key"` | A steady amber surface, leading bar and outer ring show changes awaiting the action. A keyboard focus ring can replace the outer ring while the bar remains. |

The existing `.save-button`, `.primary`, `.button-secondary`, `.cancel-button`, `.danger-text`, `.audience-button` and related helpers share these rules. Prefer the explicit attributes for new markup. Add the role at creation time for client-built actions. Keep existing handler classes, names, values, access checks and visible labels. Use the native disabled attribute when possible. Respect the interaction contract of any link with `aria-disabled`.

```html
<div class="dialog-actions">
  <button type="button" data-button="tertiary" data-close-dialog>Cancel</button>
  <button type="submit" data-button="primary" data-pending-reminder="account-details">Save Changes</button>
</div>
```

## Layout and interaction

- Place the main task at the trailing edge of page headers, form footers and dialogs. Order Reset or a separate destructive operation first, then Cancel, then Save or Apply. A final confirmation pairs Cancel with the operation being confirmed. Keep visual and keyboard order the same.
- Place Search or Apply beside the fields it affects and Clear immediately after it. Use the existing form, dialog and toolbar containers. Keep the 10 px action gap and let text wrap on small screens. Preserve the layout of existing icon groups.
- Use the workspace font at weight 600, a 1 px border, a 9 px radius, 6 px vertical and 14 px horizontal padding, and a 7 px gap for a decorative icon, normally 1.2 em. Keep decorative SVGs hidden from assistive technology. Leave the label in the DOM.
- The normal minimum height is 40 px with a 3 rem minimum width where space permits. Dense table actions and pagination use 34 px. Use `data-button-size="compact"` only for similar contexts. Menu rows use 36 px. Touch and small-screen actions generally use 44 px. Match adjacent fields in search and Analytics rows. The login action uses 48 px.
- The light palette uses iris on paper. Dark mode uses lighter text and a deeper surface. Dark toolbars retain their own palette. Menus inside them use the surrounding page palette. Keep color decisions in the shared tokens.
- Hover and press change surface contrast. Keyboard focus adds a 3 px outline. Color transitions last 140 ms and respect reduced motion. Selection uses `aria-pressed`, `aria-checked`, `aria-selected` or `aria-current` according to the widget. The label stays fixed while busy. Use the existing `DnrButtonFeedback.begin(control, label)` and call its returned cleanup function when the operation settles.

## Pending changes

[Form reminders](../src/assets/js/form-reminders.js) compare current form values with a baseline. Use the same reminder key for two submit controls on one form. Give repeated record forms distinct keys that include the record ID. Use `data-pending-ignore` for temporary lookup fields. Changes to version, CSRF and submitter fields do not count.

GET filters start from the rendered defaults. POST forms can recover the original baseline fingerprint after a validation error using the shared page head. The metadata contains a key, a fingerprint when available, and a pending flag. Never put raw form values into reminder metadata. A browser without Web Crypto can retain the failed POST flag but cannot compare a retyped value with the previous page's fingerprint.

Use `data-pending-local` on a reminder for a client-managed form that should omit POST recovery metadata. Call `DnrFormReminders.reset(form)` after populating a reused dialog. Call `update(form)` after programmatic changes that do not fire input or change events.

For asynchronous updates, capture the submitted state before sending and advance the baseline only after validating the response. Rejections, interrupted requests and validation failures keep the reminder visible. A newer edit made during the request remains pending.

```js
const submitted = DnrFormReminders.snapshot(form);
const result = await applyFilters(form);
if (result.ok) DnrFormReminders.reset(form, submitted);
```

Editors that store a document or a staged value outside native form fields own their comparison. Set `data-unsaved-changes` on the relevant action while the values differ, remove it on success or reversion, and keep existing accessible status messages. Keep a pending draft, a queued publish action and an active selection distinct.

## Boundaries

Action icons retain their existing styles, sizing, placement, keyboard behavior and tooltips. Never put a text action attribute on an icon-only control. The component deliberately avoids a universal button reset. Sidebar navigation, switches, date grids, drag handles, editor formatting glyphs, file drop targets and data visualizations keep the geometry appropriate to their function. Labeled tools use shared feedback where their layout is constrained. Email content, branded public collection designs and previews keep their authored colors and typography.

## Audit and verification

The source inventory covered 1,051 literal button tags across 211 files, four button-type inputs, and candidate action links, summaries, custom roles and script-created controls. This includes conditional templates, hidden submitters and excluded icons. Counts describe source occurrences, not the number visible to one account. The main inconsistencies were competing primary actions, several unrelated hover palettes and heights, reversed dialog order, and blinking reminders that could clear as submission began.

The local review covered dashboards, directories, record forms, workflow lists, calendars, maps, expenses, account administration, sign-in, campaign tools, inbox, audience management, analytics, designer, automations and settings. For changes to the component, check both themes, narrow and wide screens, desktop and touch input, and keyboard order. Check reversion, failed submissions, edits during saving and opening a dialog for another record. Compare nearby icon controls with the component enabled and disabled.

- Run `npm test` to rebuild CSS, scripts and the asset manifest, check JavaScript syntax and run unit tests. Keep generated assets with their sources.
- Run `composer lint` and `composer test` for PHP checks. Database-dependent tests require their own disposable fixtures.
- Run `node tests/browser/buttons.test.cjs` for component contrast, focus, geometry, icon isolation and busy/pending behavior. Run `npm run test:browser` and `npm run test:browser -- --extended` for the application fixtures.
