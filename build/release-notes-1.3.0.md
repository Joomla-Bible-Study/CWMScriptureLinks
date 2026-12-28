CWM Scripture 1.3.0 renames its content plugin to CWM Scripture, and lists each Bible translation once. It brings CWM Scripture library 1.1.35.

- **The content plugin is now "Content - CWM Scripture".** Updating moves your settings to it and removes the earlier "Content - ScriptureLinks" plugin. `{scripture}` tags work as before.
- **`{bible}` tags have their own option, "Handle {bible} tags".** It stays on for sites that update, so existing content keeps working. New installs start with it off and handle only `{scripture}` tags. If another extension on your site handles `{bible}` tags, switch it off so the two don't both act on them.
- **Each translation is listed once,** even when more than one source carries it.
- **A passage comes from the best copy of its translation:** your site's downloaded copy first, then GetBible, then API.Bible. A passage one copy lacks is taken from the next.

## After updating

- **If your site caches pages, clear the cache.** Scripture tooltips on pages cached before the update use the plugin's earlier address until the page is cached again.
- **Proclaim users: update Proclaim to 10.7.18 as well.** Messages keep showing scripture with earlier Proclaim releases, but their Health Check reports the scripture content plugin as missing until Proclaim is updated.
