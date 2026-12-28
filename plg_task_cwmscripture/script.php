<?php

/**
 * CWM Scripture Task Plugin - Installation Script
 *
 * On install: auto-enables the plugin and schedules a one-shot core
 * translation download task that runs on the next scheduler trigger.
 *
 * @package    CWM.Plugin.Task.Cwmscripture
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;

return new class () implements InstallerScriptInterface {
    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        $this->consumer('unregister');

        return true;
    }

    /**
     * Declare, or withdraw, this plugin's dependency on lib_cwmscripture.
     *
     * Joomla tracks no dependencies between extensions, so the library cannot
     * discover who relies on it. Registering means the library refuses to be
     * uninstalled while we are installed, and the shared #__bsms_bible_* tables
     * are not dropped while we still read them.
     *
     * The library's own entry point handles autoloading, version tolerance and
     * error handling, so this stays two lines. Note the group is part of the
     * registry key — a plugin registered without it never matches on lookup.
     *
     * @param   string  $action  'register' on install/update, 'unregister' on removal
     *
     * @return  void
     *
     * @since   1.2.0
     */
    private function consumer(string $action): void
    {
        if (!is_file($helper = JPATH_LIBRARIES . '/cwmscripture/src/consumer.php')) {
            return;
        }

        $registry = require $helper;

        // Not one dynamic call: unregister() takes no display name.
        if ($action === 'register') {
            $registry->register('cwmscripture', 'plugin', 'task', 'Scripture task plugin (plg_task_cwmscripture)');

            return;
        }

        $registry->unregister('cwmscripture', 'plugin', 'task');
    }

    /**
     * Auto-enable the plugin and queue a one-shot core download task.
     *
     * Joomla ships task plugins disabled by default; the scheduler only
     * dispatches events to enabled plugins, so nothing would run without
     * this auto-enable.  The scheduled task itself carries an execution
     * time in the past so the next lazy trigger (any admin page visit)
     * will pick it up.
     *
     * @param   string            $type     Install type
     * @param   InstallerAdapter  $adapter  The installer adapter
     *
     * @return  bool
     *
     * @since   1.1.0
     */
    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->createQuery()
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('enabled') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('task'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('cwmscripture'));
            $db->setQuery($query);
            $db->execute();

            $this->scheduleCoreDownload($db);
            $this->scheduleWeeklyUpdate($db);
            $this->consumer('register');
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage(
                'plg_task_cwmscripture: postflight failed — ' . $e->getMessage(),
                'warning'
            );
        }

        return true;
    }

    /**
     * Insert a one-shot row in #__scheduler_tasks for the download routine.
     *
     * Uses interval-minutes=1 with next_execution set to NOW so the
     * scheduler fires it at the earliest opportunity.  The task itself
     * deletes its row on successful completion so it won't repeat.
     *
     * @since 1.1.0
     */
    private function scheduleCoreDownload(\Joomla\Database\DatabaseInterface $db): void
    {
        // Skip if Joomla scheduler tables aren't present (shouldn't happen
        // on J5+/J6+) or if a task of this type already exists.
        $tables = $db->getTableList();

        if (!\in_array($db->getPrefix() . 'scheduler_tasks', $tables, true)) {
            return;
        }

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__scheduler_tasks'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('cwmscripture.downloadCoreTranslations'));
        $db->setQuery($query);

        if ((int) $db->loadResult() > 0) {
            return;
        }

        $executionRules = json_encode([
            'rule-type'        => 'interval-minutes',
            'interval-minutes' => 1,
            'exec-day'         => '*',
            'exec-time'        => '',
        ]);

        $cronRules = json_encode([
            'type' => 'interval',
            'exp'  => 'PT1M',
        ]);

        $params = json_encode([
            'individual_log' => 0,
            'notifications'  => ['success_mail' => 0, 'failure_mail' => 0, 'fatal_failure_mail' => 0, 'orphan_mail' => 0],
            'translations'   => ['kjv', 'web', 'asv'],
        ]);

        $columns = [
            'title', 'type', 'execution_rules', 'cron_rules', 'state',
            'last_exit_code', 'last_execution', 'next_execution', 'times_executed',
            'times_failed', 'locked', 'priority', 'note', 'created', 'created_by', 'params',
        ];

        $now  = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $past = (new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $values = [
            $db->quote('CWM Scripture: Download Core Translations'),
            $db->quote('cwmscripture.downloadCoreTranslations'),
            $db->quote($executionRules),
            $db->quote($cronRules),
            1,                                                // state = enabled
            0,                                                // last_exit_code
            'NULL',                                           // last_execution
            $db->quote($past),                                // next_execution (in past → runs ASAP)
            0,                                                // times_executed
            0,                                                // times_failed
            'NULL',                                           // locked
            0,                                                // priority
            $db->quote(''),                                   // note
            $db->quote($now),                                 // created
            0,                                                // created_by
            $db->quote($params),
        ];

        $insert = $db->createQuery()
            ->insert($db->quoteName('#__scheduler_tasks'))
            ->columns($db->quoteName($columns))
            ->values(implode(',', $values));
        $db->setQuery($insert);
        $db->execute();
    }

    /**
     * Create the weekly "Update Downloaded Translations" task, once per site.
     *
     * The plugin's params record that it was created, so a task an admin
     * deletes is not created again by a later update. It runs at 03:00 UTC,
     * updating only the translations GetBible has changed.
     *
     * @param   \Joomla\Database\DatabaseInterface  $db  Database driver
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    private function scheduleWeeklyUpdate(\Joomla\Database\DatabaseInterface $db): void
    {
        if (!\in_array($db->getPrefix() . 'scheduler_tasks', $db->getTableList(), true)) {
            return;
        }

        $query = $db->createQuery()
            ->select($db->quoteName(['extension_id', 'params']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('task'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('cwmscripture'));
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            return;
        }

        $pluginParams = new \Joomla\Registry\Registry($row->params ?: '{}');

        if ((int) $pluginParams->get('update_task_created', 0) === 1) {
            return;
        }

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__scheduler_tasks'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('cwmscripture.updateTranslations'));

        if ((int) $db->setQuery($query)->loadResult() === 0) {
            $utc  = new \DateTimeZone('UTC');
            $now  = new \DateTimeImmutable('now', $utc);
            $next = $now->modify('tomorrow')->setTime(3, 0);

            $task = (object) [
                'title'           => 'CWM Scripture: Update Downloaded Translations',
                'type'            => 'cwmscripture.updateTranslations',
                'execution_rules' => json_encode([
                    'rule-type'     => 'interval-days',
                    'interval-days' => 7,
                    'exec-day'      => '*',
                    'exec-time'     => '03:00',
                ]),
                'cron_rules'     => json_encode(['type' => 'interval', 'exp' => 'P7D']),
                'state'          => 1,
                'last_exit_code' => 0,
                'next_execution' => $next->format('Y-m-d H:i:s'),
                'times_executed' => 0,
                'times_failed'   => 0,
                'priority'       => 0,
                'note'           => '',
                'created'        => $now->format('Y-m-d H:i:s'),
                'created_by'     => 0,
                'params'         => json_encode([
                    'individual_log' => 0,
                    'notifications'  => ['success_mail' => 0, 'failure_mail' => 0, 'fatal_failure_mail' => 0, 'orphan_mail' => 0],
                    'scope'          => 'outdated',
                ]),
            ];

            $db->insertObject('#__scheduler_tasks', $task);
        }

        $pluginParams->set('update_task_created', 1);

        $db->setQuery(
            $db->createQuery()
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote($pluginParams->toString()))
                ->where($db->quoteName('extension_id') . ' = ' . (int) $row->extension_id)
        )->execute();
    }
};
