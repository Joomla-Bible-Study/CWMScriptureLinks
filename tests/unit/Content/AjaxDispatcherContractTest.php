<?php

/**
 * Every AJAX action advertised must resolve to a method that exists, at an
 * endpoint that is listening.
 *
 * The dispatcher looks its target up in a string map and calls it dynamically,
 * so a typo or a renamed handler is not a compile error — it is an Error at
 * click time. Two actions forwarded to BibleImporter methods that were never
 * written (CWMScriptureLinks#46): "Remove all translations" and "Clean up
 * provider" both answered a bodyless 500 and the admin UI simply hung, because
 * the handlers caught \Exception and an Error is not one.
 *
 * The map and its handlers live in the library's TranslationsManagerActions
 * now. This plugin forwards to it and the scripture package's system plugin
 * hosts it, so the checks run against the library class, plus one this move
 * needs: com_ajax names its event after the URL's `plugin`, so each URL the
 * library's field posts to must match an event a plugin subscribes to.
 *
 * @package    CWM.Plugin.Content.Cwmscripture.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * @since  1.2.14
 */

namespace CWM\Plugin\Content\Cwmscripture\Tests\Content;

use CWM\Library\Scripture\Ajax\TranslationsManagerActions;
use CWM\Plugin\Content\Cwmscripture\Extension\Cwmscripture as ContentPlugin;
use CWM\Plugin\System\Cwmscripture\Extension\Cwmscripture;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * @since 1.2.14
 */
final class AjaxDispatcherContractTest extends TestCase
{
    /**
     * Every com_ajax URL a source file names, as written.
     *
     * @param   string  $path  The source file to read
     *
     * @return  list<string>  The URLs
     *
     * @since   1.2.29
     */
    private static function ajaxUrls(string $path): array
    {
        $source = file_get_contents($path);
        self::assertIsString($source, $path . ' must be readable');

        preg_match_all("/'(index\.php\?option=com_ajax&[^']*)'/", $source, $urls);

        return $urls[1];
    }

    /**
     * Every action the content plugin answers: getPassage, the scripture
     * tooltip. The system plugin answers the translations manager's actions.
     *
     * @return  list<string>  The action names
     *
     * @since   1.2.29
     */
    private static function contentPluginActions(): array
    {
        return ['getPassage'];
    }

    /**
     * Every action in the dispatcher map resolves to a method that exists.
     *
     * @return  void
     *
     * @since   1.2.14
     */
    #[TestDox('⚠️ Every advertised AJAX action resolves to a handler that exists')]
    public function testEveryDispatcherTargetExists(): void
    {
        $missing = [];

        foreach (TranslationsManagerActions::JSON_ACTIONS as $action => $handler) {
            if (!method_exists(TranslationsManagerActions::class, $handler)) {
                $missing[] = $action . ' => ' . $handler . '()';
            }
        }

        self::assertSame(
            [],
            $missing,
            "The dispatcher calls its target dynamically, so a missing handler is not a compile error.\n"
            . 'It is an Error at click time, and the browser gets a 500 with no JSON body.'
        );
    }

    /**
     * The map was read, and covers the two actions from #46.
     *
     * @return  void
     *
     * @since   1.2.14
     */
    #[TestDox('The dispatcher map was actually read, and covers the two actions from #46')]
    public function testScanIsNotVacuous(): void
    {
        self::assertGreaterThanOrEqual(8, \count(TranslationsManagerActions::JSON_ACTIONS), 'The dispatcher map should have been read');
        self::assertArrayHasKey('removeAllTranslations', TranslationsManagerActions::JSON_ACTIONS);
        self::assertArrayHasKey('cleanupProvider', TranslationsManagerActions::JSON_ACTIONS);
    }

    /**
     * Each URL the content plugin registers names an action it answers.
     *
     * @return  void
     *
     * @since   1.2.14
     */
    #[TestDox('⚠️ Every com_ajax URL the plugin registers names an action the dispatcher handles')]
    public function testRegisteredUrlsNameHandledActions(): void
    {
        $urls = self::ajaxUrls((string) (new \ReflectionClass(ContentPlugin::class))->getFileName());
        self::assertNotEmpty($urls, 'The tooltip URL, at least, should have been found');

        foreach ($urls as $url) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            self::assertArrayNotHasKey('task', $query, $url . ': the dispatcher reads `action`, so `task` gets "Unknown action"');
            self::assertArrayHasKey('action', $query, $url . ' names no action');
            self::assertContains($query['action'], self::contentPluginActions(), $url . ' names an action the dispatcher does not handle');
        }
    }

    /**
     * Each endpoint the library's field posts to reaches a plugin that
     * subscribes to the event com_ajax dispatches for it.
     *
     * @return  void
     *
     * @since   1.2.29
     */
    #[TestDox('⚠️ Each endpoint the translations manager posts to is an event its plugin subscribes to')]
    public function testFieldEndpointsReachASubscribedEvent(): void
    {
        // Read by path: loading the field needs Joomla's form classes.
        $library = \dirname((string) (new \ReflectionClass(TranslationsManagerActions::class))->getFileName(), 2);
        $hosts   = ['system' => Cwmscripture::class, 'content' => ContentPlugin::class];

        // The field's other endpoint names the content plugin's earlier element,
        // built from a constant, for sites that still have it; this package
        // doesn't ship that plugin, so only the complete URL is checked here.
        $urls = array_values(array_filter(
            self::ajaxUrls($library . '/Field/TranslationsmanagerField.php'),
            static fn (string $url): bool => !str_ends_with($url, 'plugin=')
        ));

        self::assertCount(1, $urls, 'The field should name the system plugin');

        foreach ($urls as $url) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            self::assertArrayHasKey($query['group'] ?? '', $hosts, $url . ' names a group no plugin here is in');

            // com_ajax dispatches 'onAjax' . ucfirst(plugin) to the group it imports.
            $event = 'onAjax' . ucfirst((string) ($query['plugin'] ?? ''));
            $host  = $hosts[$query['group']];

            self::assertArrayHasKey($event, $host::getSubscribedEvents(), $url . ' dispatches ' . $event . ', which ' . $host . ' does not subscribe to');
            self::assertTrue(method_exists($host, $host::getSubscribedEvents()[$event]), $host . ' subscribes ' . $event . ' to a method that does not exist');
        }
    }

    /**
     * Handlers that answer with JSON catch Throwable, so an Error still gets
     * a JSON body.
     *
     * @return  void
     *
     * @since   1.2.14
     */
    #[TestDox('AJAX handlers catch Throwable, so a fatal becomes a JSON error')]
    public function testAjaxHandlersCatchThrowable(): void
    {
        $file   = file((string) (new \ReflectionClass(TranslationsManagerActions::class))->getFileName());
        $caught = 0;

        self::assertIsArray($file);

        foreach (TranslationsManagerActions::JSON_ACTIONS as $handler) {
            $method = new \ReflectionMethod(TranslationsManagerActions::class, $handler);
            $body   = implode('', \array_slice($file, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

            // Only assert on handlers that actually catch something; a handler
            // with no try/catch is a separate concern from catching too narrowly.
            if (!str_contains($body, 'catch (')) {
                continue;
            }

            $caught++;

            self::assertStringNotContainsString(
                'catch (\Exception $e)',
                $body,
                $handler . '() answers with JSON, so it must catch \\Throwable: an Error from a missing '
                . 'library method is not an \\Exception and would escape as a 500 with no body.'
            );
        }

        self::assertGreaterThanOrEqual(8, $caught, 'The handlers should have been read');
    }
}
