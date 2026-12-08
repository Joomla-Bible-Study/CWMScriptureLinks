<?php

/**
 * @package     CWM.Plugin.Content.ScriptureLinks
 * @copyright   (C) 2026 CWM Team All rights reserved
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\ScriptureLinks\Tests\Content;

use CWM\Library\Scripture\Helper\ScriptureHelper;
use CWM\Plugin\Content\ScriptureLinks\Extension\ScriptureLinks;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Auto mode finds references in plain text, and nowhere else.
 *
 * Its pattern opened with a lookbehind of unbounded length, which PCRE2 refuses
 * to compile. preg_replace_callback() returned null, and processAutoDetect()'s
 * string return type turned that into a TypeError on every page with content.
 *
 * @since  1.2.27
 */
final class AutoDetectTest extends TestCase
{
    /**
     * Run linkReferences() with a callback that brackets each reference.
     *
     * @param   string    $text       The content
     * @param   string[]  $bookNames  Book names to look for
     * @param   string[]  $found      Receives each reference found, in order
     *
     * @return  string  The content with each reference bracketed
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    private static function link(string $text, array $bookNames, ?array &$found = null): string
    {
        $found = [];

        return (new \ReflectionMethod(ScriptureLinks::class, 'linkReferences'))->invoke(
            null,
            $text,
            $bookNames,
            static function (string $reference) use (&$found): string {
                $found[] = $reference;

                return '[' . $reference . ']';
            }
        );
    }

    /**
     * The pattern compiles and links a reference.
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('The pattern compiles and links a reference')]
    public function testThePatternLinksAReference(): void
    {
        $this->assertSame('Read [John 3:16] today.', self::link('Read John 3:16 today.', ['John'], $found));
        $this->assertSame(['John 3:16'], $found);
    }

    /**
     * Production's book list finds verses, ranges, chapters and numbered books.
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('The real book list finds verses, ranges, chapters and numbered books')]
    public function testTheRealBookList(): void
    {
        self::link(
            'See 1 John 4:8, Romans 8:28-9:2, John 3:16-18 and Psalm 23.',
            array_keys(ScriptureHelper::getAbbreviations()),
            $found
        );

        $this->assertSame(['1 John 4:8', 'Romans 8:28-9:2', 'John 3:16-18', 'Psalm 23'], $found);
    }

    /**
     * An explicit tag is left whole for processTags().
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('An explicit tag is left whole for processTags()')]
    public function testExplicitTagsAreLeftAlone(): void
    {
        $text = '{scripture}John 3:16{/scripture}, {bible version="kjv"}John 3:17{/bible} and John 3:18';

        $this->assertSame(
            '{scripture}John 3:16{/scripture}, {bible version="kjv"}John 3:17{/bible} and [John 3:18]',
            self::link($text, ['John'], $found)
        );
        $this->assertSame(['John 3:18'], $found);
    }

    /**
     * Nothing inside an existing link is linked again.
     *
     * Tooltip mode renders a reference as a link, so this is also what stops the
     * plugin's own output from being scanned twice.
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('Nothing inside an existing link is linked again')]
    public function testLinksAreSkipped(): void
    {
        self::link('<a href="/john">John 3:16</a> and <a class="x"><b>John 3:17</b></a> but John 3:18', ['John'], $found);

        $this->assertSame(['John 3:18'], $found);
    }

    /**
     * A tag's own markup, and script and style blocks, are not scanned.
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('Markup, scripts and styles are not scanned')]
    public function testMarkupIsSkipped(): void
    {
        self::link(
            '<img alt="John 3:16" src="x.png"><script>var r = "John 3:17";</script><style>/* John 3:18 */</style>John 3:19',
            ['John'],
            $found
        );

        $this->assertSame(['John 3:19'], $found);
    }

    /**
     * A book name that ends another word is not a reference.
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('A book name that ends another word is not a reference')]
    public function testAWordEndingInABookNameIsNotMatched(): void
    {
        $this->assertSame('Littlejohn 3:16', self::link('Littlejohn 3:16', ['John'], $found));
        $this->assertSame([], $found);
    }

    /**
     * A name in the site's language is found, whatever its case.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A name in the site\'s language is found, whatever its case')]
    public function testASiteLanguageNameIsFound(): void
    {
        self::link('Lesen Sie Johannes 3:16 heute.', ['johannes'], $found);

        $this->assertSame(['Johannes 3:16'], $found);
    }

    /**
     * A name that starts with a non-ASCII letter is found in either case.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A non-ASCII name is found in either case')]
    public function testANonAsciiNameIsFound(): void
    {
        self::link('Lisez Ésaïe 53:5 et ésaïe 40:31.', ['ésaïe'], $found);

        $this->assertSame(['Ésaïe 53:5', 'ésaïe 40:31'], $found);
    }

    /**
     * A letter of any script right before a name means it's part of a longer word.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('A letter of any script before a name blocks it')]
    public function testALetterOfAnyScriptBlocksAName(): void
    {
        self::link('Бытие 1:1, но не аБытие 1:2', ['бытие'], $found);
        $this->assertSame(['Бытие 1:1'], $found);

        self::link('éJean 3:16', ['jean'], $found);
        $this->assertSame([], $found);
    }

    /**
     * The names looked for include the site language's, from the library.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \ReflectionException
     */
    #[TestDox('The names looked for include the site language\'s')]
    public function testBookNamesIncludeTheSiteLanguage(): void
    {
        $names = (new \ReflectionMethod(ScriptureLinks::class, 'bookNames'))->invoke(null);

        // The library keeps its English names lower-cased, as it compares them.
        $this->assertContains('john', $names);
        $this->assertContains('1 john', $names);

        foreach (array_keys(ScriptureHelper::getTranslatedBookNames()) as $name) {
            $this->assertContains($name, $names);
        }

        $this->assertSame(array_values(array_unique($names)), $names, 'Each name once.');
    }

    /**
     * When matching fails, the content comes back unchanged.
     *
     * A failed preg_replace_callback() returns null, which the string return type
     * would turn into a TypeError. The backtrack limit forces that failure.
     *
     * @return  void
     *
     * @since   1.2.27
     * @throws  \ReflectionException
     */
    #[TestDox('When matching fails, the content comes back unchanged')]
    public function testAFailedMatchReturnsTheTextUnchanged(): void
    {
        $jit   = \ini_get('pcre.jit');
        $limit = \ini_get('pcre.backtrack_limit');

        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $text = str_repeat('Some words before. ', 50) . 'Zephyrbook 1:1';

            $this->assertSame($text, self::link($text, ['Zephyrbook'], $found));
            $this->assertSame([], $found);
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }
}
