<?php

/**
 * @package    CWM.Plugin.Content.Cwmscripture.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace CWM\Plugin\Content\Cwmscripture\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every file and folder a plugin's manifest lists is packaged by the build.
 *
 * Joomla's installer refuses a plugin whose manifest names a folder the
 * zip lacks, and with it the whole package.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PackageSourcesTest extends TestCase
{
    /**
     * The inline plugin builds in cwm-build.config.json.
     *
     * @return  array<string, array{0: array<string, mixed>}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function inlineBuilds(): array
    {
        $config = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/cwm-build.config.json'), true, 32, JSON_THROW_ON_ERROR);
        $builds = [];

        foreach ($config['package']['includes'] ?? [] as $include) {
            if (($include['type'] ?? '') === 'inline') {
                $builds[$include['outputName']] = [$include['config']];
            }
        }

        return $builds;
    }

    /**
     * The build config has the package's three plugin builds.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testThePluginBuildsAreFound(): void
    {
        $this->assertCount(3, self::inlineBuilds());
    }

    /**
     * Each folder and file in the manifest's files element is packaged.
     *
     * @param   array<string, mixed>  $build  One inline build's config
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('inlineBuilds')]
    public function testManifestEntriesArePackaged(array $build): void
    {
        $root     = \dirname(__DIR__, 2);
        $manifest = simplexml_load_file($root . '/' . $build['manifest']);

        $this->assertNotFalse($manifest);

        $packaged = array_map(static fn (array $source): string => $source['to'], $build['sources'] ?? []);

        if (!empty($build['scriptFile'])) {
            $packaged[] = basename($build['scriptFile']);
        }

        foreach ($manifest->files->children() as $entry) {
            $name = (string) $entry;

            if ($entry->getName() === 'filename' && file_exists(\dirname($root . '/' . $build['manifest']) . '/' . $name) && !\in_array($name, $packaged, true)) {
                // A plain file beside the manifest must come from a source too.
                $this->fail(\sprintf('%s lists %s, which the build does not package', $build['manifest'], $name));
            }

            if ($entry->getName() === 'folder') {
                $this->assertContains($name, $packaged, \sprintf('%s lists the folder %s, which the build does not package', $build['manifest'], $name));
            }
        }
    }
}
