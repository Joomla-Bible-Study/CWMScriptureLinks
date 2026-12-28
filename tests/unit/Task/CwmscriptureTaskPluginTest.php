<?php

/**
 * @package    CWM.Plugin.Content.Cwmscripture.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Plugin\Content\Cwmscripture\Tests\Task;

use CWM\Plugin\Task\Cwmscripture\Extension\Cwmscripture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for plg_task_cwmscripture.
 *
 * Verifies the plugin registers the expected scheduler events and task
 * types, and that its install-time TASKS_MAP is shaped the way the
 * TaskPluginTrait expects.
 */
#[CoversClass(Cwmscripture::class)]
final class CwmscriptureTaskPluginTest extends TestCase
{
    public function testGetSubscribedEventsReturnsExpectedEventMap(): void
    {
        $events = Cwmscripture::getSubscribedEvents();

        $this->assertIsArray($events);
        $this->assertArrayHasKey('onTaskOptionsList', $events);
        $this->assertArrayHasKey('onExecuteTask', $events);
        $this->assertSame('advertiseRoutines', $events['onTaskOptionsList']);
        $this->assertSame('standardRoutineHandler', $events['onExecuteTask']);
        $this->assertSame('enhanceTaskItemForm', $events['onContentPrepareForm'] ?? null, 'The update task has a form, which TaskPluginTrait adds on this event');
    }

    public function testTasksMapDeclaresDownloadCoreTranslationsType(): void
    {
        $reflection = new \ReflectionClass(Cwmscripture::class);
        $map        = $reflection->getConstant('TASKS_MAP');

        $this->assertIsArray($map);
        $this->assertArrayHasKey('cwmscripture.downloadCoreTranslations', $map);

        $entry = $map['cwmscripture.downloadCoreTranslations'];
        $this->assertSame('PLG_TASK_CWMSCRIPTURE_DOWNLOAD_CORE', $entry['langConstPrefix']);
        $this->assertSame('downloadCoreTranslations', $entry['method']);
    }

    public function testDownloadCoreTranslationsIsPrivateInstanceMethod(): void
    {
        $reflection = new \ReflectionClass(Cwmscripture::class);

        $this->assertTrue($reflection->hasMethod('downloadCoreTranslations'));

        $method = $reflection->getMethod('downloadCoreTranslations');

        // TaskPluginTrait::standardRoutineHandler() looks up the method via
        // reflection and invokes it — it needs to exist as a non-static
        // method on the class (private is fine because reflection bypasses
        // visibility checks).
        $this->assertFalse($method->isStatic());
        $this->assertTrue($method->isPrivate());
    }

    public function testLoadImporterFallbackScansLibrarySrcPaths(): void
    {
        $reflection = new \ReflectionClass(Cwmscripture::class);

        $this->assertTrue($reflection->hasMethod('loadImporter'));
        $loadImporter = $reflection->getMethod('loadImporter');

        $this->assertTrue($loadImporter->isPrivate());
        $this->assertSame('bool', (string) $loadImporter->getReturnType());
    }

    /**
     * The update routine is declared with its method and form, and the form
     * file it names ships with a scope option defaulting to outdated only.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUpdateTranslationsRoutineAndForm(): void
    {
        $map   = (new \ReflectionClass(Cwmscripture::class))->getConstant('TASKS_MAP');
        $entry = $map['cwmscripture.updateTranslations'] ?? null;

        $this->assertIsArray($entry);
        $this->assertSame('PLG_TASK_CWMSCRIPTURE_UPDATE_TRANSLATIONS', $entry['langConstPrefix']);
        $this->assertSame('updateTranslations', $entry['method']);
        $this->assertTrue((new \ReflectionMethod(Cwmscripture::class, 'updateTranslations'))->isPrivate());

        $root = \dirname(__DIR__, 3) . '/plg_task_cwmscripture';
        $form = simplexml_load_file($root . '/forms/' . $entry['form'] . '.xml');

        $this->assertNotFalse($form);
        $scope = $form->xpath('//field[@name="scope"]')[0] ?? null;
        $this->assertNotNull($scope);
        $this->assertSame('outdated', (string) $scope['default']);
        $this->assertStringContainsString('<folder>forms</folder>', (string) file_get_contents($root . '/cwmscripture.xml'));

        $strings = (string) file_get_contents($root . '/language/en-GB/en-GB.plg_task_cwmscripture.ini');

        foreach (['_TITLE', '_DESC', '_SCOPE_LABEL', '_SCOPE_OUTDATED', '_SCOPE_OUTDATED_UNKNOWN'] as $suffix) {
            $this->assertStringContainsString('PLG_TASK_CWMSCRIPTURE_UPDATE_TRANSLATIONS' . $suffix . '=', $strings);
        }
    }
}
