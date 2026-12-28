<?php

/**
 * Every language file this repository ships must reach the site.
 *
 * Joomla installs a plugin's language files two ways: <languages> copies the
 * files it names into administrator/language/<tag>/, and only when that folder
 * already exists; <folder>language</folder> in <files> copies the whole folder
 * into the plugin's own directory, where Joomla looks next. The content plugin
 * listed only its en-GB files and copied no folder, so its other languages were
 * packed into the zip and never installed.
 *
 * A folder must also be named for a tag a Joomla language pack uses: Norwegian
 * sat in no-NO, while Joomla's Norwegian (Bokmål) pack is nb-NO.
 *
 * @package    CWM.Plugin.Content.Cwmscripture.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * @since  1.2.24
 */

namespace CWM\Plugin\Content\Cwmscripture\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards how each manifest installs its language folder, and the folder names.
 *
 * @since  1.2.24
 */
final class LanguageInstallTest extends TestCase
{
    /**
     * The plugin manifests, relative to the repository root.
     *
     * @var string[]
     * @since 1.2.24
     */
    private const array MANIFESTS = [
        'cwmscripture.xml',
        'plg_system_cwmscripture/cwmscripture.xml',
        'plg_task_cwmscripture/cwmscripture.xml',
    ];

    /**
     * Tags no Joomla language pack uses, each with the tag that pack does use.
     *
     * @var array<string, string>
     * @since 1.2.24
     */
    private const array UNPUBLISHED_TAGS = [
        'no-NO' => 'nb-NO',
    ];

    /**
     * Repository root.
     *
     * @return  string  Absolute path
     *
     * @since   1.2.24
     */
    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    /**
     * One case per plugin manifest.
     *
     * @return  array<string, array{0: string}>  Manifest path, keyed by itself
     *
     * @since   1.2.24
     */
    public static function manifestProvider(): array
    {
        $cases = [];

        foreach (self::MANIFESTS as $manifest) {
            $cases[$manifest] = [$manifest];
        }

        return $cases;
    }

    /**
     * One case per shipped language folder, across every plugin.
     *
     * @return  array<string, array{0: string, 1: string}>  Language directory, relative to the repository root, and tag
     *
     * @since   1.2.24
     */
    public static function languageFolderProvider(): array
    {
        $cases = [];

        foreach (self::MANIFESTS as $manifest) {
            $languageDir = ltrim(\dirname($manifest) . '/language', './');

            foreach (glob(self::root() . '/' . $languageDir . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
                $cases[$languageDir . '/' . basename($folder)] = [$languageDir, basename($folder)];
            }
        }

        self::assertNotSame([], $cases, 'No language folders found: has the layout moved?');

        return $cases;
    }

    /**
     * Each language file next to a manifest is installed by it.
     *
     * @param   string  $manifest  Manifest path, relative to the repository root
     *
     * @return  void
     *
     * @since   1.2.24
     */
    #[DataProvider('manifestProvider')]
    public function testManifestInstallsEveryShippedLanguageFile(string $manifest): void
    {
        $xml = simplexml_load_file(self::root() . '/' . $manifest);

        $this->assertNotFalse($xml, "$manifest must be valid XML.");

        $folders = array_map('strval', $xml->xpath('/extension/files/folder') ?: []);

        if (\in_array('language', $folders, true)) {
            $this->addToAssertionCount(1);

            return;
        }

        $listed = [];

        foreach ($xml->xpath('/extension/languages') ?: [] as $languages) {
            $base = trim((string) $languages['folder'], '/');

            foreach ($languages->language as $file) {
                $listed[] = ltrim($base . '/' . $file, '/');
            }
        }

        $languageDir = \dirname(self::root() . '/' . $manifest) . '/language';
        $missing     = [];

        foreach (glob($languageDir . '/*/*.ini') ?: [] as $file) {
            $relative = 'language/' . basename(\dirname($file)) . '/' . basename($file);

            if (!\in_array($relative, $listed, true)) {
                $missing[] = $relative;
            }
        }

        $this->assertSame(
            [],
            $missing,
            "$manifest neither copies its language folder nor lists these files, so they are never installed: "
            . implode(', ', $missing)
        );
    }

    /**
     * A folder named for a tag no Joomla pack uses is never read.
     *
     * @param   string  $languageDir  The plugin's language directory, relative to the repository root
     * @param   string  $tag          Language folder name
     *
     * @return  void
     *
     * @since   1.2.24
     */
    #[DataProvider('languageFolderProvider')]
    public function testFolderUsesATagJoomlaInstalls(string $languageDir, string $tag): void
    {
        $this->assertArrayNotHasKey(
            $tag,
            self::UNPUBLISHED_TAGS,
            "$languageDir/$tag is never loaded: Joomla's pack for this language is "
            . (self::UNPUBLISHED_TAGS[$tag] ?? '') . '.'
        );
    }

    /**
     * Each file carries its folder's tag, so a rename can't stop halfway.
     *
     * @param   string  $languageDir  The plugin's language directory, relative to the repository root
     * @param   string  $tag          Language folder name
     *
     * @return  void
     *
     * @since   1.2.24
     */
    #[DataProvider('languageFolderProvider')]
    public function testEveryFileCarriesItsFolderTag(string $languageDir, string $tag): void
    {
        $files = array_map('basename', glob(self::root() . "/$languageDir/$tag/*.ini") ?: []);

        $this->assertNotSame([], $files, "$languageDir/$tag has no .ini files.");

        foreach ($files as $file) {
            $this->assertStringStartsWith("$tag.", $file, "$languageDir/$tag/$file is named for another tag.");
        }
    }
}
