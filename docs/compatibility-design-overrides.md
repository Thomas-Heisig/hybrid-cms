# Explicit design overrides for operator-pinned compatibility pages

The unchanged selected default keeps the registered original page output. Effective non-default settings switch to the CMS shell, without changing source templates or content data. Homepage settings are scoped to the registered index route; native content continues to use the normal theme engine.

The optional private trusted-presentation manifest can register home_design_targets and design_grid_classes. Targets use only unique elements identified by tag, a class token or ID, optionally restricted to an ancestor ID. PHP/HTML/CSS/XPath from content is never executed. New text is inserted as text; image overrides are resolved via the existing public media policy. Hidden sections and original content remain intact in storage. Non-unique or missing targets are skipped. The grid classes mark existing visual card grids only; never calculator layouts or form controls.

A fixed scoped stylesheet loaded after the pinned compatibility bridge applies validated appearance choices. This is not a free-form template builder: site operators must explicitly map legacy components. Unmapped fields and theme-specific native components are not substituted. Reset removes the overrides and returns to the original output.
