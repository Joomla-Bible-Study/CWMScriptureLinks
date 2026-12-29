CWM Scripture 1.3.2 keeps downloaded Bible translations up to date. It brings CWM Scripture library 1.1.36.

- **A new scheduled task, "CWM Scripture: Update Downloaded Translations",** downloads again any translation GetBible has changed. Updating adds it once, switched on, to run weekly at 03:00 UTC. You can change its schedule or turn it off under System → Scheduled Tasks; if you delete it, later updates won't add it back. Its option can also include translations downloaded before versions were recorded.
- **The translations manager shows an Update button** on a translation GetBible has changed, or one whose version wasn't recorded, and an **Updates available** filter lists them. **Update All** now downloads only those.
- **An update can't leave a translation half-downloaded.** The new copy replaces the old one only once it is complete; if anything fails, the site keeps the copy it had.

Nothing is checked or downloaded with GDPR mode on or GetBible turned off.

## After updating

- **Scheduled tasks need Joomla's scheduler running:** the Lazy Scheduler (on by default) or a cron job running `cli/joomla.php scheduler:run`.
