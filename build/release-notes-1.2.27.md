This release fixes automatic linking. With **Mode** set to Auto, the pattern ScriptureLinks uses to find references didn't compile, so pages with content failed with an error on every site that had switched auto mode on. Tag mode, the default, was never affected.

- Auto mode now finds references in an article's text and links them, as it was meant to.
- It leaves `{bible}` and `{scripture}` tags to tag processing, and doesn't link a reference that's already inside a link, a script or style block, or an HTML attribute.
- If finding references ever fails, the article is shown unchanged and the failure is logged, rather than the page failing.

No action is needed after updating.
