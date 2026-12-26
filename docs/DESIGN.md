# Design system

`mod_guacamole` uses **Moodle Boost / Bootstrap core** as its only design system. Pages must look like native Moodle: Boost layout, Bootstrap components, and the spacing, type and colour tokens already shipped with the theme.

Do not invent a second visual language. Do not add arbitrary CSS values (custom hex colours, pixel radii, one-off margins, or thick accent borders).

## Design tokens

| Token | Allowed values | Use |
|---|---|---|
| Spacing | Bootstrap `m-*`, `p-*`, `gap-*` scale (`0`–`5`, plus `auto`) | Margin, padding, gaps between stacked blocks |
| Layout | `.container`, `.row`, `.col-*`, `.col-sm-*`, `.col-md-*` | Page structure; one column below `sm` (576px) |
| Surfaces | `.card`, `.card-body`, `.alert`, `.alert-*` | Machine details, notices, blocking states |
| Lists | `.row` definition lists (`dl` / `dt` / `dd`) | Label/value pairs |
| Radius | Theme `.card` and `.alert` radius only | Corners come from Boost, not custom CSS |
| Typography | `.h4`, `.h5`, `.alert-heading`, body text, `dl` labels | Headings and labels |
| Actions | `.btn`, `.btn-primary`, `.btn-lg` | Primary lab actions; `btn-lg` keeps a readable touch target |
| Status | `.badge` plus Bootstrap colour utilities | Exceptions only: deleting, failed, outdated base image |
| Breakpoints | Bootstrap `sm` 576px, `md` 768px, `lg` 992px, `xl` 1200px | Responsive stacking |

`styles.css` may keep functional rules that Bootstrap does not provide (for example the full-page start loader). Those rules must not restyle cards, alerts, buttons, or type.

## UI rules

- Use native Boost / Bootstrap cards, alerts, definition lists, and buttons.
- Do not put thick coloured left borders on cards or rows.
- Do not add filler sentences under headings or buttons when the label is already clear.
- Use literal labels (`Start virtual machine`, `Free lab slots: 2 of 5`).
- Do not add KPI or metric strips above the main content.
- Show badges only for exceptions that need attention. Normal states such as running or stopped stay plain text in the definition list.
- Keep layout stable: no late-loading decorative images, no collapsing placeholders.
- Stack to one column on small viewports. Primary actions stay easy to tap.

## Dates and help

- Format dates with `userdate()` so timezone and language follow the current user.
- Format remaining time with `format_time()`.
- Render admin help with `format_text()` only when the setting is not empty.
