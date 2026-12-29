<?php

/**
 * @package    CWM.Plugin.Task.Cwmscripture
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Plugin\Task\Cwmscripture\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;

/**
 * Task plugin for background scripture library setup.
 *
 * Runs the scripture library's background jobs: the one-shot download of the
 * core public-domain translations (KJV, WEB, ASV) scheduled during install,
 * which keeps the ~40-second GetBible downloads out of postflight, and the
 * weekly update of downloaded translations GetBible has since changed.
 *
 * @since  1.1.0
 */
class Cwmscripture extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;
    use DatabaseAwareTrait;

    /**
     * Map of task types this plugin handles.
     *
     * @var  array<string, array<string, string>>
     * @since  1.1.0
     */
    protected const TASKS_MAP = [
        'cwmscripture.downloadCoreTranslations' => [
            'langConstPrefix' => 'PLG_TASK_CWMSCRIPTURE_DOWNLOAD_CORE',
            'method'          => 'downloadCoreTranslations',
        ],
        'cwmscripture.updateTranslations' => [
            'langConstPrefix' => 'PLG_TASK_CWMSCRIPTURE_UPDATE_TRANSLATIONS',
            'method'          => 'updateTranslations',
            'form'            => 'updateTranslations',
        ],
    ];

    /**
     * Default translations to download when no explicit params are provided.
     *
     * @var  string[]
     * @since  1.1.0
     */
    private const DEFAULT_CORE_TRANSLATIONS = ['kjv', 'web', 'asv'];

    /**
     * @return  array
     *
     * @since   1.1.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    /**
     * Download core public-domain translations via BibleImporter.
     *
     * Called by the scheduler when the one-shot task scheduled by the
     * plugin's install script fires.  Deletes its own scheduler task row
     * on successful completion so it runs exactly once.
     *
     * @param   ExecuteTaskEvent  $event  The task event
     *
     * @return  int  Task status code
     *
     * @since   1.1.0
     */
    private function downloadCoreTranslations(ExecuteTaskEvent $event): int
    {
        // Scheduler tasks have no default execution time limit; just make
        // sure slow downloads don't hit a hardcoded web timeout.
        @set_time_limit(0);

        if (!$this->loadImporter()) {
            $this->logTask('BibleImporter not loadable — cannot run core translation downloads', 'error');

            return Status::KNOCKOUT;
        }

        $params       = $event->getArgument('params');
        $translations = self::DEFAULT_CORE_TRANSLATIONS;

        if (\is_object($params) && !empty($params->translations)) {
            $translations = array_values(array_filter(array_map('strval', (array) $params->translations)));
        }

        $failures = 0;

        foreach ($translations as $abbr) {
            try {
                $count = \CWM\Library\Scripture\Importer\BibleImporter::downloadAndImport($abbr);

                if ($count > 0) {
                    $this->logTask(
                        \sprintf('Imported %d verses for "%s"', $count, $abbr),
                        'info'
                    );
                } else {
                    $failures++;
                    $this->logTask(
                        \sprintf('Import returned no verses for "%s" — remote fetch may have failed', $abbr),
                        'warning'
                    );
                }
            } catch (\Throwable $e) {
                $failures++;
                $this->logTask(
                    \sprintf('Failed to import "%s": %s', $abbr, $e->getMessage()),
                    'error'
                );
            }
        }

        // Delete the one-shot task row so it doesn't appear in Task Manager
        // after its job is done.  Only remove it if nothing failed — a
        // failure leaves the row behind for manual retry.
        if ($failures === 0) {
            $this->removeOwnTask($event);
        }

        return $failures === 0 ? Status::OK : Status::KNOCKOUT;
    }

    /**
     * Download again the translations GetBible has changed since they were
     * downloaded.
     *
     * The task's scope option widens it to copies whose version isn't known.
     * Each download replaces a copy only once the new text is complete, so a
     * failure leaves the site the copy it had. GDPR mode and the GetBible
     * switch don't apply: they govern live passage lookups.
     *
     * @param   ExecuteTaskEvent  $event  The task event
     *
     * @return  int  Task status code
     *
     * @since   1.3.1
     */
    private function updateTranslations(ExecuteTaskEvent $event): int
    {
        @set_time_limit(0);

        $updates  = \CWM\Library\Scripture\Importer\TranslationUpdates::class;
        $settings = \CWM\Library\Scripture\Helper\ScriptureParamsHelper::class;

        if (!$this->loadImporter() || !class_exists($updates) || !class_exists($settings)) {
            $this->logTask('The installed scripture library cannot check translation versions; update it to run this task', 'error');

            return Status::KNOCKOUT;
        }

        $check = $updates::check($settings::getParams());

        if ($check === $updates::SKIPPED) {
            $this->logTask('Translation updates skipped: the scripture library has not added its version columns yet', 'info');

            return Status::OK;
        }

        if ($check === $updates::FAILED) {
            $this->logTask('Could not read GetBible\'s translation versions; nothing was updated', 'warning');

            return Status::KNOCKOUT;
        }

        $params = $event->getArgument('params');
        $scope  = \is_object($params) ? (string) ($params->scope ?? 'outdated') : 'outdated';

        $abbreviations = $scope === 'outdated_unknown'
            ? $updates::needingUpdate()
            : array_map(static fn (object $row): string => (string) $row->abbreviation, $updates::outdated());

        if ($abbreviations === []) {
            $this->logTask('Every downloaded translation is the latest GetBible has', 'info');

            return Status::OK;
        }

        $failures = 0;

        foreach ($abbreviations as $abbr) {
            try {
                $count = \CWM\Library\Scripture\Importer\BibleImporter::downloadAndImport($abbr, true);
            } catch (\Throwable $e) {
                $count = -1;
                $this->logTask(\sprintf('Updating "%s" failed: %s', $abbr, $e->getMessage()), 'error');
            }

            if ($count > 0) {
                $this->logTask(\sprintf('Updated "%s" (%d verses)', $abbr, $count), 'info');
            } else {
                $failures++;
                $this->logTask(\sprintf('Updating "%s" failed; the copy the site had is still in use', $abbr), 'warning');
            }
        }

        return $failures === 0 ? Status::OK : Status::KNOCKOUT;
    }

    /**
     * Ensure CWM\Library\Scripture\Importer\BibleImporter is loadable.
     *
     * Joomla's PSR-4 autoload cache usually resolves the library namespace
     * by the time the scheduler runs (it's rebuilt between requests), but
     * we defensively require_once the importer + its direct dependencies
     * by absolute path as a belt-and-braces fallback.
     *
     * @since 1.1.0
     */
    private function loadImporter(): bool
    {
        if (class_exists(\CWM\Library\Scripture\Importer\BibleImporter::class, true)) {
            return true;
        }

        $libSrc = JPATH_LIBRARIES . '/cwmscripture/src';

        foreach (
            [
                '/Bible/BibleProviderInterface.php',
                '/Bible/BibleProviderFactory.php',
                '/Bible/BiblePassageResult.php',
                '/Importer/BibleImporter.php',
            ] as $relative
        ) {
            $path = $libSrc . $relative;

            if (file_exists($path)) {
                require_once $path;
            }
        }

        return class_exists(\CWM\Library\Scripture\Importer\BibleImporter::class, false);
    }

    /**
     * Delete the scheduler task row that triggered this execution.
     *
     * @since 1.1.0
     */
    private function removeOwnTask(ExecuteTaskEvent $event): void
    {
        try {
            $taskId = (int) $event->getArgument('subject')?->get('id', 0);

            if ($taskId <= 0) {
                return;
            }

            $db    = $this->getDatabase();
            $query = $db->createQuery()
                ->delete($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $taskId, \Joomla\Database\ParameterType::INTEGER);
            $db->setQuery($query);
            $db->execute();
        } catch (\Throwable $e) {
            // Non-fatal — leave the row for manual cleanup if delete fails.
        }
    }

    /**
     * Write to the cwmscripture install log.
     *
     * @since 1.1.0
     */
    private function logTask(string $message, string $level): void
    {
        $priority = match ($level) {
            'error'   => Log::ERROR,
            'warning' => Log::WARNING,
            default   => Log::INFO,
        };

        Log::add('plg_task_cwmscripture: ' . $message, $priority, 'cwmscripture.install');
    }
}
