<?php

/**
 * Part of CWM ScriptureLinks Plugin
 *
 * @package    CWM.Plugin.Content.ScriptureLinks
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Plugin\Content\ScriptureLinks\Extension;

use CWM\Library\Scripture\Bible\AbstractBibleProvider;
use CWM\Library\Scripture\Bible\BiblePassageResult;
use CWM\Library\Scripture\Bible\BibleProviderFactory;
use CWM\Library\Scripture\Helper\ScriptureHelper;
use CWM\Library\Scripture\Helper\ScriptureParamsHelper;
use CWM\Library\Scripture\Helper\ScriptureReference;
use CWM\Library\Scripture\Importer\BibleImporter;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Http\HttpFactory;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * ScriptureLinks Content Plugin.
 *
 * Replaces {bible}...{/bible} and {scripture}...{/scripture} tags in article
 * content with scripture passages from the CWM Scripture Library.
 *
 * @since  1.0.0
 */
class ScriptureLinks extends CMSPlugin implements SubscriberInterface
{
    /**
     * Where the scripture tooltip fetches passage text: ajaxGetPassage().
     *
     * lib_cwmscripture's scripture-tooltip.es6.js appends `reference` and
     * `version` to it. The action is named by `action`, the parameter the
     * dispatcher reads; this URL used to say `task=getPassage`, and every
     * tooltip it served answered "Unknown action" (#62).
     *
     * @var    string
     * @since  1.2.20
     */
    private const PASSAGE_AJAX_URL = 'index.php?option=com_ajax&plugin=scripturelinks&group=content&format=raw&action=getPassage';

    /**
     * Returns an array of events this subscriber will listen to.
     *
     * @return  array
     *
     * @since   1.0.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepare'     => 'onContentPrepare',
            'onAjaxScripturelinks' => 'onAjaxScripturelinks',
        ];
    }

    /**
     * AJAX dispatcher for the scripture tooltip and scripture management.
     *
     * Routed via `com_ajax`: `index.php?option=com_ajax&plugin=scripturelinks
     * &group=content&format=raw&action={action}`. The action is read from
     * `action`; a URL that names it any other way gets "Unknown action".
     *
     * Only getPassage, the scripture tooltip's read-only endpoint, is public.
     * Every other action manages the site's Bible translations and needs
     * mayManageTranslations().
     *
     * @param   \Joomla\Event\Event  $event  The event object
     *
     * @return  void
     *
     * @since  1.1.0
     */
    public function onAjaxScripturelinks(\Joomla\Event\Event $event): void
    {
        $app    = $this->getApplication() ?? Factory::getApplication();
        $action = $app->getInput()->getCmd('action', '');

        // Actions used by the plugin's own Translations Manager tab.
        // These use com_ajax's event result pattern (POST + addResult).
        $pluginActions = ['download', 'refresh', 'remove'];

        // A CSRF token is not a permission check: Joomla gives one to every
        // visitor, on every page that loads its core script. So the user is
        // checked here, before any action runs, and the actions keep their
        // token checks as well.
        if ($action !== 'getPassage' && !$this->mayManageTranslations($app)) {
            if (\in_array($action, $pluginActions, true)) {
                throw new \RuntimeException(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
            }

            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        if (\in_array($action, $pluginActions, true)) {
            Session::checkToken('post') || throw new \RuntimeException('Invalid token', 403);

            $abbr = $app->getInput()->getCmd('abbreviation', '');

            if (empty($abbr)) {
                throw new \RuntimeException('Missing translation abbreviation', 400);
            }

            AbstractBibleProvider::registerLogger();

            $result = match ($action) {
                'download' => $this->handlePluginDownload($abbr, false),
                'refresh'  => $this->handlePluginDownload($abbr, true),
                'remove'   => $this->handlePluginRemove($abbr),
            };

            $event->addResult($result);

            return;
        }

        // Actions that answer with raw JSON (echo + $app->close()).
        // getPassage serves the site's scripture tooltips. It is public and
        // read-only, so it takes no token; see ajaxGetPassage(). The rest serve
        // the translations manager, in Proclaim's Admin Center and in this
        // plugin's settings, and take a GET token.
        header('Content-Type: application/json; charset=utf-8');

        $dispatchers = [
            'getPassage'            => 'ajaxGetPassage',
            'getStatus'             => 'ajaxGetStatus',
            'getTranslations'       => 'ajaxGetTranslations',
            'downloadTranslation'   => 'ajaxDownloadTranslation',
            'removeTranslation'     => 'ajaxRemoveTranslation',
            'removeAllTranslations' => 'ajaxRemoveAllTranslations',
            'updateAllTranslations' => 'ajaxUpdateAllTranslations',
            'syncApiBible'          => 'ajaxSyncApiBible',
            'cleanupProvider'       => 'ajaxCleanupProvider',
            'saveParams'            => 'ajaxSaveParams',
        ];

        if (!isset($dispatchers[$action])) {
            echo json_encode(['success' => false, 'message' => 'Unknown action'], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        $this->{$dispatchers[$action]}($app);
    }

    /**
     * Whether the current user may manage the site's Bible translations.
     *
     * Only in the administrator, and only for users who can open and edit this
     * plugin's settings, since the translations are part of its configuration:
     * `core.manage` and `core.edit` on com_plugins.
     * - That admits the plugin editors who see the Translations Manager tab in
     *   the plugin's settings.
     * - It also admits Super Users, the only users Proclaim's Admin Center
     *   lets in.
     * - `core.edit` alone is not enough. Joomla's default Manager group
     *   inherits it site-wide, but can't open the plugin manager.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  bool
     *
     * @since  1.2.20
     */
    private function mayManageTranslations($app): bool
    {
        if (!$app->isClient('administrator')) {
            return false;
        }

        $user = $app->getIdentity();

        return $user !== null
            && !$user->guest
            && $user->authorise('core.manage', 'com_plugins')
            && $user->authorise('core.edit', 'com_plugins');
    }

    /**
     * Handle download/refresh for the plugin's translations manager tab.
     *
     * @param   string  $abbreviation  Translation abbreviation
     * @param   bool    $force         Force re-download
     *
     * @return  array  Result data for com_ajax response
     *
     * @since  1.1.0
     */
    private function handlePluginDownload(string $abbreviation, bool $force): array
    {
        $count = BibleImporter::downloadAndImport($abbreviation, $force);

        if ($count < 0) {
            throw new \RuntimeException(
                \sprintf('Failed to download translation "%s". Check the log file for details.', strtoupper($abbreviation)),
                500
            );
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['installed', 'verse_count', 'data_size']))
            ->from($db->quoteName('#__bsms_bible_translations'))
            ->where($db->quoteName('abbreviation') . ' = :abbr')
            ->bind(':abbr', $abbreviation);
        $db->setQuery($query);
        $row = $db->loadObject();

        return [
            'abbreviation' => $abbreviation,
            'installed'    => (int) ($row->installed ?? 1),
            'verse_count'  => (int) ($row->verse_count ?? $count),
            'data_size'    => (int) ($row->data_size ?? 0),
            'message'      => \sprintf(
                '%s: %s verses downloaded successfully.',
                strtoupper($abbreviation),
                number_format($count)
            ),
        ];
    }

    /**
     * Handle removal for the plugin's translations manager tab.
     *
     * @param   string  $abbreviation  Translation abbreviation
     *
     * @return  array  Result data for com_ajax response
     *
     * @since  1.1.0
     */
    private function handlePluginRemove(string $abbreviation): array
    {
        BibleImporter::removeTranslation($abbreviation);

        return [
            'abbreviation' => $abbreviation,
            'installed'    => 0,
            'verse_count'  => 0,
            'data_size'    => 0,
            'message'      => \sprintf('%s: translation removed.', strtoupper($abbreviation)),
        ];
    }

    /**
     * Plugin that replaces scripture tags with linked passages.
     *
     * @param   \Joomla\Event\Event  $event  The event object
     *
     * @return  void
     *
     * @since   1.0.0
     */
    public function onContentPrepare(\Joomla\Event\Event $event): void
    {
        [$context, $row, $params, $page] = array_values($event->getArguments());

        if ($context === 'com_finder.indexer') {
            return;
        }

        if (empty($row->text)) {
            return;
        }

        // Check for tags first (fast bail-out)
        if (
            stripos($row->text, '{bible') === false
            && stripos($row->text, '{scripture') === false
        ) {
            // Auto-detect mode check
            $mode = $this->params->get('mode', 'tag');

            if ($mode !== 'auto') {
                return;
            }
        }

        AbstractBibleProvider::registerLogger();

        $mode = $this->params->get('mode', 'tag');

        // Auto-detect before the tags: it skips them while they are still tags,
        // but would scan the reference and passage text they render into.
        if ($mode === 'auto') {
            $row->text = $this->processAutoDetect($row->text);
        }

        // Always process explicit tags
        $row->text = $this->processTags($row->text);
    }

    // ──────────────────────────────────────────────────────────────
    // AJAX action handlers (called from onAjaxScripturelinks)
    // ──────────────────────────────────────────────────────────────

    /**
     * Passage text for the scripture tooltip.
     *
     * renderPassage() registers PASSAGE_AJAX_URL for lib_cwmscripture's
     * scripture-tooltip.es6.js, which adds `reference` and `version` and reads
     * `success`, `text` and `copyright` from the reply.
     *
     * Site visitors call this, so it is the one action with no token and no
     * permission check, and it must stay read-only:
     * - It changes nothing, so there is nothing to forge. A token would only
     *   break tooltips on pages served from the page cache, or left open past
     *   the session lifetime, because those carry a token that no longer
     *   matches.
     * - Request values never reach a provider as sent. The reference must
     *   parse, and fetchPassage() rebuilds it from the parse, so a request can
     *   only ask for what an article tag could.
     * - The version must look like a translation abbreviation, and must be one
     *   the site offers (servesVersion()). Otherwise anyone could make the site
     *   fetch, and cache, translations it never shows.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.2.20
     */
    private function ajaxGetPassage($app): void
    {
        // Nothing here needs the session. Release its lock before a provider is
        // asked, so a page's tooltips don't queue behind each other.
        session_write_close();

        $reply = ['success' => false, 'message' => 'Passage unavailable'];

        try {
            $input     = $app->getInput();
            $reference = trim($input->getString('reference', ''));
            $version   = trim($input->getString('version', ''));

            if ($version === '') {
                $version = (string) $this->params->get('default_version', 'kjv');
            }

            $ref = mb_strlen($reference) <= 100 ? ScriptureHelper::parseReference($reference) : null;

            if ($ref === null) {
                $reply['message'] = 'Not a scripture reference';
            } elseif (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,31}$/u', $version)) {
                $reply['message'] = 'Not a Bible version';
            } elseif (!$this->servesVersion($version)) {
                $reply['message'] = 'Bible version not offered here';
            } else {
                $result = $this->fetchPassage($ref, $version);

                if ($result !== null) {
                    // The tooltip writes both into the popover as HTML. The text
                    // is the provider's verse markup, as inline mode prints it;
                    // the copyright is plain text, escaped as inline mode does.
                    $reply = [
                        'success'     => true,
                        'text'        => $result->text,
                        'copyright'   => htmlspecialchars($result->copyright),
                        'translation' => $version,
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::add('ScriptureLinks: tooltip passage request failed: ' . $e->getMessage(), Log::ERROR, 'cwmscripture.bible');
        }

        // Always JSON. The tooltip's fetch treats anything else as a login wall.
        echo json_encode($reply, JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"success":false}';

        $app->close();
    }

    /**
     * Whether the site offers a Bible version: its default, or one in its
     * translation catalog (#__bsms_bible_translations), which the version
     * pickers list.
     *
     * The tooltip endpoint is public. For a version the catalog doesn't know,
     * the provider factory falls back to GetBible, so without this check
     * anyone could make the site fetch and cache translations it never shows.
     * It fails closed: if the catalog can't be read, only the default is
     * offered.
     *
     * @param   string  $version  Bible version abbreviation
     *
     * @return  bool
     *
     * @since  1.2.20
     */
    private function servesVersion(string $version): bool
    {
        if ($version === (string) $this->params->get('default_version', 'kjv')) {
            return true;
        }

        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select('1')
                ->from($db->quoteName('#__bsms_bible_translations'))
                ->where($db->quoteName('abbreviation') . ' = :abbreviation')
                ->bind(':abbreviation', $version);

            return (bool) $db->setQuery($query, 0, 1)->loadResult();
        } catch (\Throwable $e) {
            Log::add('ScriptureLinks: could not read the translation catalog: ' . $e->getMessage(), Log::ERROR, 'cwmscripture.bible');

            return false;
        }
    }

    /**
     * Get count of locally installed translations.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxGetStatus($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        try {
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select('COUNT(*)')
                ->from($db->quoteName('#__bsms_bible_translations'))
                ->where($db->quoteName('installed') . ' = 1');
            $db->setQuery($query);
            $localCount = (int) $db->loadResult();

            echo json_encode([
                'success'     => true,
                'local_count' => $localCount,
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success'     => true,
                'local_count' => 0,
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Get list of available translations with install status.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxGetTranslations($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        try {
            // Auto-seed GetBible catalog if provider is enabled but catalog is depleted
            $pluginParams    = $this->params;
            $getbibleEnabled = (int) $pluginParams->get('provider_getbible', 1) === 1
                && (int) $pluginParams->get('gdpr_mode', 0) !== 1;

            if ($getbibleEnabled) {
                BibleImporter::seedGetBibleCatalog();
            }

            $db = Factory::getContainer()->get(DatabaseInterface::class);

            // data_size and downloaded_at are columns added in 10.1.0 — may not
            // exist yet if the migrations haven't run.  Detect and fall back.
            $colCheck = $db->setQuery(
                'SHOW COLUMNS FROM ' . $db->quoteName('#__bsms_bible_translations')
                . ' WHERE ' . $db->quoteName('Field') . ' IN ('
                . $db->quote('data_size') . ', ' . $db->quote('downloaded_at') . ')'
            )->loadObjectList('Field');

            $hasDataSize   = isset($colCheck['data_size']);
            $hasDownloaded = isset($colCheck['downloaded_at']);

            $cols = ['t.abbreviation', 't.name', 't.language', 't.installed', 't.verse_count', 't.source', 't.bundled', 't.estimated_size'];

            if ($hasDataSize) {
                $cols[] = 't.data_size';
            }

            if ($hasDownloaded) {
                $cols[] = 't.downloaded_at';
            }

            $query = $db->createQuery()
                ->select($db->quoteName($cols))
                ->from($db->quoteName('#__bsms_bible_translations', 't'))
                ->order($db->quoteName('t.name') . ' ASC');
            $db->setQuery($query);
            $translations = $db->loadObjectList();

            // Build usage counts from studies table (separate query, fail-safe)
            $usageCounts = [];

            try {
                $query = $db->createQuery()
                    ->select($db->quoteName('bible_version') . ' AS ' . $db->quoteName('abbr'))
                    ->select('COUNT(*) AS ' . $db->quoteName('cnt'))
                    ->from($db->quoteName('#__bsms_studies'))
                    ->where($db->quoteName('bible_version') . ' IS NOT NULL')
                    ->where($db->quoteName('bible_version') . ' != ' . $db->quote(''))
                    ->group($db->quoteName('bible_version'));
                $db->setQuery($query);

                foreach ($db->loadObjectList() as $row) {
                    $usageCounts[$row->abbr] = (int) $row->cnt;
                }

                $query = $db->createQuery()
                    ->select($db->quoteName('bible_version2') . ' AS ' . $db->quoteName('abbr'))
                    ->select('COUNT(*) AS ' . $db->quoteName('cnt'))
                    ->from($db->quoteName('#__bsms_studies'))
                    ->where($db->quoteName('bible_version2') . ' IS NOT NULL')
                    ->where($db->quoteName('bible_version2') . ' != ' . $db->quote(''))
                    ->group($db->quoteName('bible_version2'));
                $db->setQuery($query);

                foreach ($db->loadObjectList() as $row) {
                    $usageCounts[$row->abbr] = ($usageCounts[$row->abbr] ?? 0) + (int) $row->cnt;
                }
            } catch (\Exception) {
                // bible_version columns may not exist yet — usage counts stay empty
            }

            // Quick reconciliation: if a bundled translation shows installed=0
            // but already has verses in the DB, update the flag
            foreach ($translations as $t) {
                if ((int) ($t->bundled ?? 0) === 1 && (int) ($t->installed ?? 0) === 0) {
                    $countQ = $db->createQuery()
                        ->select('COUNT(*)')
                        ->from($db->quoteName('#__bsms_bible_verses'))
                        ->where($db->quoteName('translation') . ' = ' . $db->quote($t->abbreviation));
                    $db->setQuery($countQ);
                    $vcnt = (int) $db->loadResult();

                    if ($vcnt > 0) {
                        $upQ = $db->createQuery()
                            ->update($db->quoteName('#__bsms_bible_translations'))
                            ->set($db->quoteName('installed') . ' = 1')
                            ->set($db->quoteName('verse_count') . ' = ' . $vcnt)
                            ->where($db->quoteName('abbreviation') . ' = ' . $db->quote($t->abbreviation));
                        $db->setQuery($upQ);
                        $db->execute();

                        $t->installed   = 1;
                        $t->verse_count = $vcnt;
                    }
                }
            }

            // Sum total installed size; attach usage counts
            $totalSize = 0;

            foreach ($translations as $t) {
                $totalSize += (int) ($t->data_size ?? 0);
                $t->usage_count  = $usageCounts[$t->abbreviation] ?? 0;
            }

            echo json_encode([
                'success'      => true,
                'translations' => $translations,
                'total_size'   => $totalSize,
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Download and install a Bible translation locally.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxDownloadTranslation($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        $abbreviation = $app->getInput()->getCmd('abbreviation', '');
        $force        = (bool) $app->getInput()->getInt('force', 0);

        if (empty($abbreviation)) {
            echo json_encode(['success' => false, 'message' => 'No abbreviation provided'], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        try {
            @set_time_limit(600);

            $count = BibleImporter::downloadAndImport($abbreviation, $force);

            if ($count < 0) {
                echo json_encode([
                    'success' => false,
                    'message' => Text::sprintf('JBS_ADM_BIBLE_DOWNLOAD_FAILED', strtoupper($abbreviation)),
                ], JSON_THROW_ON_ERROR);
            } else {
                echo json_encode([
                    'success'     => true,
                    'verse_count' => $count,
                    'message'     => Text::sprintf('JBS_ADM_BIBLE_DOWNLOAD_SUCCESS', strtoupper($abbreviation), $count),
                ], JSON_THROW_ON_ERROR);
            }
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Remove a locally installed Bible translation.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxRemoveTranslation($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        $abbreviation = $app->getInput()->getCmd('abbreviation', '');

        if (empty($abbreviation)) {
            echo json_encode(['success' => false, 'message' => 'No abbreviation provided'], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        try {
            BibleImporter::removeTranslation($abbreviation);

            echo json_encode([
                'success' => true,
                'message' => Text::sprintf('JBS_ADM_BIBLE_REMOVED', strtoupper($abbreviation)),
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Remove all installed translations and their verses.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxRemoveAllTranslations($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        try {
            $count = BibleImporter::removeAllTranslations();

            echo json_encode([
                'success' => true,
                'message' => Text::sprintf('JBS_ADM_BIBLE_REMOVED_ALL', $count),
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Re-download all installed getbible translations from the API.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxUpdateAllTranslations($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        try {
            @set_time_limit(0);

            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName('abbreviation'))
                ->from($db->quoteName('#__bsms_bible_translations'))
                ->where($db->quoteName('installed') . ' = 1')
                ->where($db->quoteName('source') . ' = ' . $db->quote('getbible'));
            $db->setQuery($query);
            $rows = $db->loadColumn();

            $updated = 0;
            $failed  = 0;
            $total   = \count($rows);

            foreach ($rows as $abbr) {
                $count = BibleImporter::downloadAndImport($abbr, true);

                if ($count > 0) {
                    $updated++;
                } else {
                    $failed++;
                }
            }

            echo json_encode([
                'success' => true,
                'updated' => $updated,
                'failed'  => $failed,
                'total'   => $total,
                'message' => Text::sprintf('JBS_ADM_BIBLE_UPDATE_ALL_COMPLETE', $updated, $failed),
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Sync translations from API.Bible using the configured API key.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxSyncApiBible($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        session_write_close();

        try {
            // Prefer the live key from the form (user may not have saved yet)
            $liveKey = $app->getInput()->getString('api_key', '');
            $apiKey  = !empty($liveKey) ? $liveKey : (string) $this->params->get('api_bible_api_key', '');

            if (empty($apiKey)) {
                echo json_encode([
                    'success' => false,
                    'message' => Text::_('JBS_ADM_API_BIBLE_KEY_DESC'),
                ], JSON_THROW_ON_ERROR);
                $app->close();

                return;
            }

            $http     = (new HttpFactory())->getHttp();
            $response = $http->get(
                'https://rest.api.bible/v1/bibles',
                ['api-key' => $apiKey],
                30
            );

            $httpCode = $response->getStatusCode();
            $httpBody = (string) $response->getBody();

            if ($httpCode !== 200) {
                $apiError = '';

                try {
                    $decoded = json_decode($httpBody, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $decoded = null;
                }

                if (\is_array($decoded) && isset($decoded['message'])) {
                    $apiError = $decoded['message'];
                } elseif (\is_array($decoded) && isset($decoded['error'])) {
                    $apiError = $decoded['error'];
                }

                $detail = $apiError
                    ? Text::sprintf('JBS_ADM_SYNC_FAILED_DETAIL', $httpCode, $apiError)
                    : Text::sprintf('JBS_ADM_SYNC_FAILED_CODE', $httpCode);

                echo json_encode([
                    'success' => false,
                    'message' => $detail,
                ], JSON_THROW_ON_ERROR);
                $app->close();

                return;
            }

            try {
                $data = json_decode($httpBody, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $data = null;
            }

            if (!\is_array($data) || !isset($data['data'])) {
                $snippet = substr($httpBody, 0, 200);

                echo json_encode([
                    'success' => false,
                    'message' => Text::sprintf(
                        'JBS_ADM_SYNC_FAILED_DETAIL',
                        $httpCode,
                        'Unexpected response format: ' . $snippet
                    ),
                ], JSON_THROW_ON_ERROR);
                $app->close();

                return;
            }

            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $count = 0;

            foreach ($data['data'] as $bible) {
                $bibleId  = $bible['id'] ?? '';
                $name     = $bible['name'] ?? ($bible['nameLocal'] ?? '');
                $abbr     = strtolower($bible['abbreviation'] ?? $bible['abbreviationLocal'] ?? '');
                $language = $bible['language']['id'] ?? 'en';

                if (empty($bibleId) || empty($abbr) || empty($name)) {
                    continue;
                }

                $abbr = substr($abbr, 0, 20);

                $query = $db->createQuery()
                    ->select($db->quoteName(['id', 'source']))
                    ->from($db->quoteName('#__bsms_bible_translations'))
                    ->where($db->quoteName('abbreviation') . ' = :abbr')
                    ->bind(':abbr', $abbr);
                $db->setQuery($query);
                $existing = $db->loadObject();

                if ($existing && $existing->source !== 'api_bible') {
                    continue;
                }

                if ($existing) {
                    $query = $db->createQuery()
                        ->update($db->quoteName('#__bsms_bible_translations'))
                        ->set($db->quoteName('name') . ' = :name')
                        ->set($db->quoteName('language') . ' = :lang')
                        ->set($db->quoteName('provider_id') . ' = :pid')
                        ->where($db->quoteName('id') . ' = ' . (int) $existing->id)
                        ->bind(':name', $name)
                        ->bind(':lang', $language)
                        ->bind(':pid', $bibleId);
                    $db->setQuery($query);
                    $db->execute();
                } else {
                    $source = 'api_bible';
                    $query  = $db->createQuery()
                        ->insert($db->quoteName('#__bsms_bible_translations'))
                        ->columns($db->quoteName(['abbreviation', 'name', 'language', 'source', 'provider_id']))
                        ->values(':abbr2, :name2, :lang2, :source2, :pid2')
                        ->bind(':abbr2', $abbr)
                        ->bind(':name2', $name)
                        ->bind(':lang2', $language)
                        ->bind(':source2', $source)
                        ->bind(':pid2', $bibleId);
                    $db->setQuery($query);
                    $db->execute();
                }

                $count++;
            }

            echo json_encode([
                'success' => true,
                'count'   => $count,
                'message' => Text::sprintf('JBS_ADM_SYNC_COMPLETE', $count),
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => Text::sprintf(
                    'JBS_ADM_SYNC_FAILED_DETAIL',
                    0,
                    $e->getMessage()
                ),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Remove non-installed translation records from a provider.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxCleanupProvider($app): void
    {
        if (!Session::checkToken('get')) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        $source = $app->getInput()->getCmd('source', '');

        if (empty($source)) {
            echo json_encode(['success' => false, 'message' => 'No source provided'], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        try {
            $count = BibleImporter::removeProviderEntries($source);

            echo json_encode([
                'success' => true,
                'count'   => $count,
                'message' => Text::sprintf('JBS_ADM_PROVIDER_CLEANUP_DONE', $count),
            ], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    /**
     * Save scripture params to the plugin's #__extensions row.
     *
     * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app  Application
     *
     * @return  void
     *
     * @since  1.1.0
     */
    private function ajaxSaveParams($app): void
    {
        if (!Session::checkToken()) {
            echo json_encode(['success' => false, 'message' => Text::_('JINVALID_TOKEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        if (!$app->getIdentity()->authorise('core.admin')) {
            echo json_encode(['success' => false, 'message' => Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN')], JSON_THROW_ON_ERROR);
            $app->close();

            return;
        }

        try {
            $input  = $app->getInput();
            $params = ScriptureParamsHelper::getParams();

            // Update only known scripture keys
            $keys = ['provider_getbible', 'gdpr_mode', 'provider_api_bible', 'api_bible_api_key', 'cache_days', 'default_version'];

            foreach ($keys as $key) {
                $value = $input->getString($key, null);

                if ($value !== null) {
                    $params->set($key, $value);
                }
            }

            ScriptureParamsHelper::save($params);

            echo json_encode(['success' => true], JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_THROW_ON_ERROR);
        }

        $app->close();
    }

    // ──────────────────────────────────────────────────────────────
    // Content processing methods
    // ──────────────────────────────────────────────────────────────

    /**
     * Process {bible} and {scripture} tags in content.
     *
     * Supports:
     * - {scripture}John 3:16{/scripture}
     * - {scripture kjv}John 3:16{/scripture}             (legacy shorthand)
     * - {bible}John 3:16{/bible}
     * - {scripture version="kjv"}John 3:16{/scripture}   (attribute style)
     * - {scripture display="tooltip"}John 3:16{/scripture}
     * - {scripture version="nkjv" display="popup"}John 3:16{/scripture}
     *
     * @param   string  $text  Article content
     *
     * @return  string  Content with tags replaced
     *
     * @since  1.0.0
     */
    private function processTags(string $text): string
    {
        // Match {scripture ...}...{/scripture} and {bible ...}...{/bible}
        // Captures everything between the tag name and closing > as the attributes string
        $pattern = '#\{(?:bible|scripture)((?:\s+[^}]*)?)\}(.+?)\{/(?:bible|scripture)\}#is';

        return preg_replace_callback($pattern, [$this, 'replaceTag'], $text);
    }

    /**
     * Callback for tag replacement.
     *
     * @param   array  $matches  Regex matches
     *
     * @return  string  Replacement HTML
     *
     * @since  1.0.0
     */
    private function replaceTag(array $matches): string
    {
        $attrString    = trim($matches[1]);
        $referenceText = trim($matches[2]);

        if (empty($referenceText)) {
            return '';
        }

        // Parse attributes — supports both legacy shorthand and attribute style
        $version = $this->params->get('default_version', 'kjv');
        $display = null; // null = use plugin default

        if (!empty($attrString)) {
            // Try attribute-style: version="kjv" display="tooltip"
            $attrs = $this->parseTagAttributes($attrString);

            if (!empty($attrs)) {
                if (isset($attrs['version'])) {
                    $version = $attrs['version'];
                }

                if (isset($attrs['display'])) {
                    $display = $attrs['display'];
                }
            } else {
                // Legacy shorthand: just a version abbreviation
                $version = $attrString;
            }
        }

        return $this->buildScriptureLink($referenceText, $version, $display);
    }

    /**
     * Parse attribute-style parameters from a tag.
     *
     * Parses: version="kjv" display="tooltip"
     * Returns: ['version' => 'kjv', 'display' => 'tooltip']
     * Returns empty array if no attribute-style params found.
     *
     * @param   string  $attrString  Raw attribute string
     *
     * @return  array<string, string>
     *
     * @since  1.1.0
     */
    private function parseTagAttributes(string $attrString): array
    {
        $attrs = [];

        if (preg_match_all('#(\w+)\s*=\s*"([^"]*)"#', $attrString, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $attrs[strtolower($match[1])] = $match[2];
            }
        }

        return $attrs;
    }

    /**
     * Auto-detect scripture references in content and replace them.
     *
     * @param   string  $text  Article content
     *
     * @return  string  Content with detected references replaced
     *
     * @since  1.0.0
     */
    private function processAutoDetect(string $text): string
    {
        $version = $this->params->get('default_version', 'kjv');

        return self::linkReferences(
            $text,
            self::bookNames(),
            function (string $reference) use ($version): string {
                // Only a reference the library can read becomes a link.
                return ScriptureHelper::parseReference($reference) === null
                    ? $reference
                    : $this->buildScriptureLink($reference, $version);
            }
        );
    }

    /**
     * The book names auto-detection looks for: English, and the site's language.
     *
     * The site's names come from library 1.1.32 and later. With an older library
     * auto-detection finds English names alone, as it always did.
     *
     * @return  string[]  Book names and abbreviations, each once
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function bookNames(): array
    {
        $names = array_keys(ScriptureHelper::getAbbreviations());

        if (method_exists(ScriptureHelper::class, 'getTranslatedBookNames')) {
            $names = array_merge($names, array_keys(ScriptureHelper::getTranslatedBookNames()));
        }

        return array_values(array_unique($names));
    }

    /**
     * Replace each "Book Chapter[:Verse[-Verse]]" reference in the text with a link.
     *
     * A {bible} or {scripture} tag is left for processTags(), and nothing inside
     * an existing link, a script or style block, or a tag's own markup is
     * touched. Those are skipped with (*SKIP)(*FAIL): a lookbehind that tried to
     * do it had an unbounded length, which PCRE2 refuses to compile.
     *
     * Names are matched as UTF-8 and without regard to case, so "Ésaïe" and
     * "ésaïe" are found, and a name only counts where a letter or digit of any
     * script doesn't come right before it.
     *
     * @param   string    $text       The content
     * @param   string[]  $bookNames  Book names and abbreviations to look for
     * @param   callable  $link       Turns a reference's text into its replacement
     *
     * @return  string  The content with each reference replaced, or unchanged if matching failed
     *
     * @since   1.2.27
     */
    private static function linkReferences(string $text, array $bookNames, callable $link): string
    {
        // Longest first, so "1 John" wins over "John".
        usort($bookNames, static fn (string $a, string $b): int => \strlen($b) - \strlen($a));

        $books   = implode('|', array_map(static fn (string $name): string => preg_quote($name, '#'), $bookNames));
        $pattern = '#(?:\{(bible|scripture)\b[^}]*\}.*?\{/\1\}'
            . '|<(script|style)\b.*?</\2\s*>'
            . '|<a\b.*?</a\s*>'
            . '|<[^>]*>'
            . ')(*SKIP)(*FAIL)'
            . '|(?<![\p{L}\p{N}_])(' . $books . ')\s+(\d{1,3})(?::(\d{1,3})(?:\s*-\s*(?:(\d{1,3}):)?(\d{1,3}))?)?\b#isu';

        $result = preg_replace_callback($pattern, static fn (array $matches): string => $link($matches[0]), $text);

        if ($result === null) {
            Log::add('ScriptureLinks: auto-detection skipped: ' . preg_last_error_msg(), Log::WARNING, 'cwmscripture.bible');

            return $text;
        }

        return $result;
    }

    /**
     * Build the HTML output for a scripture reference.
     *
     * @param   string  $referenceText  Human-readable reference (e.g. "John 3:16")
     * @param   string  $version        Bible version abbreviation
     *
     * @return  string  HTML output
     *
     * @since  1.0.0
     */
    private function buildScriptureLink(string $referenceText, string $version, ?string $displayOverride = null): string
    {
        $display = $displayOverride ?? $this->params->get('display', 'inline');

        // Parse the reference to build the API query
        $ref = ScriptureHelper::parseReference($referenceText);

        if ($ref === null) {
            return $referenceText;
        }

        $result = $this->fetchPassage($ref, $version);

        if ($result !== null) {
            return $this->renderPassage($referenceText, $result->text, $result->copyright, $display, $version);
        }

        // Fallback: return the reference as styled plain text
        return '<span class="scripture-ref scripture-unavailable">'
            . htmlspecialchars($referenceText)
            . '</span>';
    }

    /**
     * Ask a provider for a parsed reference, the way an article tag does.
     *
     * Shared by buildScriptureLink() and ajaxGetPassage(). A tooltip is then
     * answered by the same provider, with the same settings and from the same
     * cache entry, as the page that rendered its link.
     *
     * @param   ScriptureReference  $ref      The parsed reference
     * @param   string              $version  Bible version abbreviation
     *
     * @return  ?BiblePassageResult  The provider's answer when it has text, otherwise null
     *
     * @since  1.2.20
     */
    private function fetchPassage(ScriptureReference $ref, string $version): ?BiblePassageResult
    {
        // Build a + separated reference for the provider. It is rebuilt from the
        // parse, so the text a request sent never reaches a provider, or the log.
        $formattedRef = ScriptureHelper::formatReference(
            $ref->booknumber,
            $ref->chapterBegin,
            $ref->verseBegin,
            $ref->chapterEnd,
            $ref->verseEnd
        );

        $queryRef = str_replace(' ', '+', $formattedRef);

        // Fetch the passage text from a provider
        $providerParams = new Registry([
            'provider_getbible'  => $this->params->get('provider_getbible', 1),
            'provider_api_bible' => $this->params->get('provider_api_bible', 0),
            'api_bible_api_key'  => $this->params->get('api_bible_api_key', ''),
            'gdpr_mode'          => $this->params->get('gdpr_mode', 0),
        ]);

        try {
            $provider = BibleProviderFactory::getProviderForTranslation($version, $providerParams);

            $cacheDays = (int) $this->params->get('cache_days', 30);

            if ($cacheDays > 0) {
                $provider->setCacheTtl($cacheDays * 86400);
            }

            $result = $provider->getPassage($queryRef, $version);

            if ($result->hasText()) {
                return $result;
            }
        } catch (\Throwable $e) {
            Log::add('ScriptureLinks: Error fetching "' . $formattedRef . '" (' . $version . '): ' . $e->getMessage(), Log::ERROR, 'cwmscripture.bible');
        }

        return null;
    }

    /**
     * Render a scripture passage in the configured display mode.
     *
     * @param   string  $reference  Human-readable reference
     * @param   string  $text       Passage text (may contain HTML)
     * @param   string  $copyright  Copyright notice
     * @param   string  $display    Display mode: 'tooltip', 'inline', 'popup'
     * @param   string  $version    Bible version the text was fetched in
     *
     * @return  string  HTML output
     *
     * @since  1.0.0
     */
    private function renderPassage(string $reference, string $text, string $copyright, string $display, string $version): string
    {
        $copyrightHtml = '';

        if (!empty($copyright)) {
            $copyrightHtml = '<div class="scripture-copyright">' . htmlspecialchars($copyright) . '</div>';
        }

        switch ($display) {
            case 'tooltip':
                // Render as a Bootstrap 5 popover link that the
                // scripture-tooltip.es6.js picks up on hover/tap.
                // The JS fetches the verse text via AJAX and shows it
                // in a styled popover — no need to embed text here.
                try {
                    $app = Factory::getApplication();
                    $doc = $app->getDocument();
                    $wa  = $doc->getWebAssetManager();
                    $wa->getRegistry()->addExtensionRegistryFile('lib_cwmscripture');
                    $wa->useScript('lib_cwmscripture.scripture-tooltip');
                    $wa->useStyle('lib_cwmscripture.scripture-tooltip');

                    // Point the tooltip JS at ajaxGetPassage(), unless the page
                    // already has an endpoint, as a Proclaim view registers its
                    // own. This plugin answers its own links from the provider
                    // and cache entry they were rendered from, so it doesn't
                    // need Proclaim. Proclaim used to be preferred whenever its
                    // controller class existed, which it still does while
                    // Proclaim is disabled; the URL then led to a 404 (#62).
                    $existing = $doc->getScriptOptions('cwmscripture.options');

                    if (empty($existing['ajaxUrl'])) {
                        $doc->addScriptOptions('cwmscripture.options', [
                            'ajaxUrl' => Route::_(self::PASSAGE_AJAX_URL, false),
                        ]);
                    }
                } catch (\Throwable) {
                    // Assets need a document. Without one (the console
                    // application has no getDocument()) the call fails with an
                    // Error, not an Exception, and the link must still render.
                }

                // The tooltip asks for data-bible-version, so it must be the
                // version this link was rendered from: the tag's own, if it
                // names one, not always the default.
                return '<a href="javascript:void(0)" class="proclaim-scripture-ref" tabindex="0" role="button"'
                    . ' data-scripture-ref="' . htmlspecialchars($reference) . '"'
                    . ' data-bible-version="' . htmlspecialchars($version) . '">'
                    . htmlspecialchars($reference)
                    . '</a>';

            case 'inline':
                return '<div class="scripture-container scripture-inline">'
                    . '<strong class="scripture-ref">' . htmlspecialchars($reference) . '</strong> '
                    . '<div class="scripture-text">'
                    . '<div class="scripture-body">' . $text . '</div>'
                    . $copyrightHtml
                    . '</div></div>';

            case 'popup':
                $id = 'scripture_' . md5($reference . $text);

                return '<a href="#" class="scripture-link scripture-popup-trigger" '
                    . 'onclick="var w=window.open(\'\',\'scripture\',\'width=700,height=500,scrollbars=yes\');'
                    . 'var t=document.getElementById(\'' . $id . '\');'
                    . 'if(w){w.document.open();w.document.write(t.innerHTML);w.document.close();}return false;">'
                    . htmlspecialchars($reference)
                    . '</a>'
                    . '<template id="' . $id . '">'
                    . '<!DOCTYPE html><html><head><meta charset="utf-8">'
                    . '<title>' . htmlspecialchars($reference) . '</title>'
                    . '<style>body{font-family:Georgia,serif;line-height:1.8;padding:2em;max-width:700px;margin:0 auto;color:#333;}'
                    . 'sup{font-size:0.65em;font-weight:700;color:#8b4513;margin-right:2px;}'
                    . '.scripture-copyright{margin-top:1em;padding-top:0.75em;border-top:1px solid #e0ddd5;font-size:0.8em;color:#888;font-style:italic;}</style>'
                    . '</head><body>'
                    . '<h3>' . htmlspecialchars($reference) . '</h3>'
                    . $text . $copyrightHtml
                    . '</body></html></template>';

            default:
                return htmlspecialchars($reference);
        }
    }
}
