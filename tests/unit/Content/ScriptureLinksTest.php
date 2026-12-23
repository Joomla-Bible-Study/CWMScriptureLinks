<?php

/**
 * @package    CWM.ScriptureLinks.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\ScriptureLinks\Tests\Content;

use CWM\Library\Scripture\Bible\BiblePassageResult;
use CWM\Library\Scripture\Renderer\ScriptureRenderer;
use CWM\Plugin\Content\ScriptureLinks\Extension\ScriptureLinks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit tests for plg_content_scripturelinks.
 *
 * Runs against the pure PHP pieces of the plugin that don't require a
 * live database or HTTP fetch — the event registration, the dispatch
 * map, and the tag-attribute parser.
 */
#[CoversClass(ScriptureLinks::class)]
final class ScriptureLinksTest extends TestCase
{
    public function testGetSubscribedEventsRegistersContentAndAjaxHandlers(): void
    {
        $events = ScriptureLinks::getSubscribedEvents();

        $this->assertIsArray($events);
        $this->assertArrayHasKey('onContentPrepare', $events);
        $this->assertArrayHasKey('onAjaxScripturelinks', $events);
        $this->assertSame('onContentPrepare', $events['onContentPrepare']);
        $this->assertSame('onAjaxScripturelinks', $events['onAjaxScripturelinks']);
    }

    public function testParseTagAttributesExtractsQuotedValues(): void
    {
        $method = $this->privateMethod('parseTagAttributes');
        $plugin = $this->stubPlugin();

        $result = $method->invoke($plugin, 'version="kjv" display="inline"');

        $this->assertSame(['version' => 'kjv', 'display' => 'inline'], $result);
    }

    public function testParseTagAttributesLowercasesKeys(): void
    {
        $method = $this->privateMethod('parseTagAttributes');
        $plugin = $this->stubPlugin();

        $result = $method->invoke($plugin, 'VERSION="web" Display="popup"');

        $this->assertSame(['version' => 'web', 'display' => 'popup'], $result);
    }

    public function testParseTagAttributesReturnsEmptyArrayForNoMatches(): void
    {
        $method = $this->privateMethod('parseTagAttributes');
        $plugin = $this->stubPlugin();

        $this->assertSame([], $method->invoke($plugin, ''));
        $this->assertSame([], $method->invoke($plugin, 'malformed attrs without quotes'));
    }

    public function testParseTagAttributesIgnoresUnquotedValues(): void
    {
        $method = $this->privateMethod('parseTagAttributes');
        $plugin = $this->stubPlugin();

        // Only the quoted attribute survives — unquoted values are rejected
        // by the regex and simply dropped.
        $result = $method->invoke($plugin, 'version=kjv display="inline"');

        $this->assertSame(['display' => 'inline'], $result);
    }

    /**
     * The tooltip asks its endpoint for the link's data-bible-version. That
     * was always the plugin's default, so {scripture web display="tooltip"}
     * rendered from WEB and then showed the default version's text.
     *
     * @since 1.2.20
     */
    public function testTooltipLinkCarriesTheVersionItWasRenderedFrom(): void
    {
        $plugin = (new \ReflectionClass(ScriptureLinks::class))
            ->newInstance(null, ['params' => ['default_version' => 'kjv']]);

        $html = $this->privateMethod('renderPassage')
            ->invoke($plugin, 'John 3:16', '<p>For God so loved the world</p>', '', 'tooltip', 'web');

        $this->assertStringContainsString('data-bible-version="web"', $html);
        $this->assertStringNotContainsString('data-bible-version="kjv"', $html);
        $this->assertStringContainsString('data-scripture-ref="John 3:16"', $html);
    }

    /**
     * API.Bible's terms ask for a visible credit with a link. Inline and popup
     * passages show the library's copyright block, which carries it.
     *
     * @since 1.2.30
     */
    public function testInlinePassageShowsTheApiBibleCredit(): void
    {
        $result             = new BiblePassageResult(text: '<p>For God so loved the world</p>', copyright: 'Public Domain');
        $result->creditName = 'API.Bible';
        $result->creditUrl  = 'https://api.bible';

        $html = $this->privateMethod('renderPassage')->invoke(
            $this->stubPlugin(),
            'John 3:16',
            $result->text,
            ScriptureRenderer::copyrightHtml($result),
            'inline',
            'kjv'
        );

        $this->assertStringContainsString('<div class="scripture-copyright">Public Domain <span class="scripture-credit">', $html);
        $this->assertStringContainsString('<a href="https://api.bible" target="_blank" rel="noopener">API.Bible</a>', $html);
    }

    /**
     * The tooltip's reply keeps the copyright as escaped text and carries the
     * credit in its own field, which the library's tooltip and version
     * switcher show; passages from other sources send an empty credit.
     *
     * @since 1.2.30
     */
    public function testTooltipReplyCarriesTheCreditSeparately(): void
    {
        $method = $this->privateMethod('passageReply');

        $credited             = new BiblePassageResult(text: 'Text', copyright: 'A & B');
        $credited->creditName = 'API.Bible';
        $credited->creditUrl  = 'https://api.bible';

        $reply = $method->invoke(null, $credited, 'kjv');

        $this->assertSame('A &amp; B', $reply['copyright']);
        $this->assertStringContainsString('<a href="https://api.bible" target="_blank" rel="noopener">API.Bible</a>', $reply['credit']);
        $this->assertSame('', $method->invoke(null, new BiblePassageResult(text: 'Text', copyright: 'A & B'), 'kjv')['credit']);
    }

    private function privateMethod(string $name): \ReflectionMethod
    {
        return (new \ReflectionClass(ScriptureLinks::class))->getMethod($name);
    }

    private function stubPlugin(): ScriptureLinks
    {
        // ReflectionMethod::invoke() on a private method needs a real
        // instance as the bound object.  ScriptureLinks extends CMSPlugin
        // whose stub constructor (in tests/bootstrap.php) accepts an
        // optional $subject + $config array.
        return (new \ReflectionClass(ScriptureLinks::class))
            ->newInstance(null, []);
    }
}
