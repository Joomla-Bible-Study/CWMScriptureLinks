This release brings CWM Scripture library 1.1.33. Translation management no longer depends on the ScriptureLinks content plugin being enabled.

- The Bible translations panel, in Proclaim's Admin Center and in the ScriptureLinks settings, now sends its requests to the System - CWM Scripture Protection plugin. A site that turns off the Content - ScriptureLinks plugin to stop {scripture} tags in articles can still download, update and remove translations.
- The content plugin still answers the panel's old requests for now, so a page left open during the update keeps working.
- The messages from downloading, updating and removing translations show text, not raw language keys, on the ScriptureLinks settings page and anywhere else Proclaim's language isn't loaded.
- If neither plugin can serve the panel, its warning names the plugin to enable.
- The count under the translations list and the usage badge show their numbers. They showed "%d" before.

No action is needed after updating: the installer enables the System - CWM Scripture Protection plugin, as it always has. Keep it enabled.
