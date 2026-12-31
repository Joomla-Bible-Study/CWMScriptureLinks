<?php

/**
 * Part of the CWM Scripture content plugin
 *
 * @package    CWM.Plugin.Content.Cwmscripture
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Plugin\Content\Cwmscripture\Extension;

use CWM\Library\Scripture\Bible\AbstractBibleProvider;
use CWM\Library\Scripture\Bible\BiblePassageResult;
use CWM\Library\Scripture\Bible\BibleProviderFactory;
use CWM\Library\Scripture\Helper\ScriptureHelper;
use CWM\Library\Scripture\Helper\ScriptureReference;
use CWM\Library\Scripture\Renderer\ScriptureRenderer;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * CWM Scripture content plugin.
 *
 * Replaces {scripture}...{/scripture} tags in article content, and
 * {bible}...{/bible} tags when the bible_tags option is on, with scripture
 * passages from the CWM Scripture Library.
 *
 * @since  1.0.0
 */
class Cwmscripture extends CMSPlugin implements SubscriberInterface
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
    private const PASSAGE_AJAX_URL = 'index.php?option=com_ajax&plugin=cwmscripture&group=content&format=raw&action=getPassage';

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
            'onContentPrepare'   => 'onContentPrepare',
            'onAjaxCwmscripture' => 'onAjaxCwmscripture',
        ];
    }

    /**
     * Serve the scripture tooltip's passages.
     *
     * Routed via `com_ajax`: `index.php?option=com_ajax&plugin=cwmscripture
     * &group=content&format=raw&action=getPassage`. com_ajax names the event
     * after the plugin, and system plugins are always loaded, so the scripture
     * package's system plugin hears this event too. It answers the
     * translations manager's actions and leaves getPassage to this plugin;
     * this plugin answers nothing else.
     *
     * @param   \Joomla\Event\Event  $event  The event object
     *
     * @return  void
     *
     * @since   1.3.0
     */
    public function onAjaxCwmscripture(\Joomla\Event\Event $event): void
    {
        $app = $this->getApplication() ?? Factory::getApplication();

        if ($app->getInput()->getCmd('action', '') !== 'getPassage') {
            return;
        }

        // getPassage serves the site's scripture tooltips. It is public and
        // read-only, so it takes no token; see ajaxGetPassage().
        header('Content-Type: application/json; charset=utf-8');

        $this->ajaxGetPassage($app);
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
            ($this->params->get('bible_tags', 0) ? stripos($row->text, '{bible') === false : true)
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
                    $reply = self::passageReply($result, $version);
                }
            }
        } catch (\Throwable $e) {
            Log::add('CWM Scripture: tooltip passage request failed: ' . $e->getMessage(), Log::ERROR, 'cwmscripture.bible');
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
            Log::add('CWM Scripture: could not read the translation catalog: ' . $e->getMessage(), Log::ERROR, 'cwmscripture.bible');

            return false;
        }
    }

    // ──────────────────────────────────────────────────────────────
    // Content processing methods
    // ──────────────────────────────────────────────────────────────

    /**
     * Process {scripture} tags in content, and {bible} tags when the
     * bible_tags option is on.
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
        return preg_replace_callback($this->tagPattern(), [$this, 'replaceTag'], $text);
    }

    /**
     * The pattern for the tags this plugin replaces.
     *
     * {scripture ...}...{/scripture} always, and {bible ...}...{/bible} when
     * the bible_tags option is on: another plugin may own {bible} on a site.
     * The first group is everything between the tag name and the closing
     * brace, the attributes; the second is the reference.
     *
     * @return  string  A PCRE pattern
     *
     * @since   1.3.0
     */
    private function tagPattern(): string
    {
        $tags = $this->params->get('bible_tags', 0) ? 'bible|scripture' : 'scripture';

        return '#\{(?:' . $tags . ')((?:\s+[^}]*)?)\}(.+?)\{/(?:' . $tags . ')\}#is';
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
     * @since   1.2.28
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
            Log::add('CWM Scripture: auto-detection skipped: ' . preg_last_error_msg(), Log::WARNING, 'cwmscripture.bible');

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
            return $this->renderPassage($referenceText, $result->text, ScriptureRenderer::copyrightHtml($result), $display, $version);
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
            'cache_days'         => $this->params->get('cache_days', 30),
        ]);

        try {
            // The library serves one copy per text: a saved "engkjv" is answered
            // by the site's own KJV when it has one. No fallback to another
            // translation here; the link shows the passage or nothing.
            if (method_exists(BibleProviderFactory::class, 'lookup')) {
                $lookup = BibleProviderFactory::lookup($queryRef, $version, $providerParams, null, false);

                return $lookup->hasText() ? $lookup->result : null;
            }

            // A library older than the one this plugin ships with.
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
            Log::add('CWM Scripture: Error fetching "' . $formattedRef . '" (' . $version . '): ' . $e->getMessage(), Log::ERROR, 'cwmscripture.bible');
        }

        return null;
    }

    /**
     * The tooltip's reply for a passage with text.
     *
     * The text is the provider's verse markup, as inline mode prints it. The
     * copyright is plain text, as the library's result holds it: the library's
     * tooltip and version switcher write it as a text node, so it is not
     * escaped here; the plugin escapes it only where it prints HTML itself, in
     * the inline and popup modes. The credit is the one the passage's source
     * asks for, such as API.Bible's linked credit, as the library's renderer
     * builds it, or empty.
     *
     * @param   BiblePassageResult  $result   The passage
     * @param   string              $version  The version asked for
     *
     * @return  array<string, mixed>
     *
     * @since  1.2.30
     */
    private static function passageReply(BiblePassageResult $result, string $version): array
    {
        return [
            'success'     => true,
            'text'        => $result->text,
            'copyright'   => $result->copyright,
            'credit'      => ScriptureRenderer::creditHtml($result),
            'translation' => $version,
        ];
    }

    /**
     * Render a scripture passage in the configured display mode.
     *
     * @param   string  $reference      Human-readable reference
     * @param   string  $text           Passage text (may contain HTML)
     * @param   string  $copyrightHtml  The copyright block, from ScriptureRenderer::copyrightHtml()
     * @param   string  $display        Display mode: 'tooltip', 'inline', 'popup'
     * @param   string  $version        Bible version the text was fetched in
     *
     * @return  string  HTML output
     *
     * @since  1.0.0
     */
    private function renderPassage(string $reference, string $text, string $copyrightHtml, string $display, string $version): string
    {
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
