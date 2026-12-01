<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Comments\ClientTranslations;
use Piwik\Plugins\Comments\Reactions;

/**
 * Keeps the translations, the client-side key list and the reactions of the browser and the server in step.
 *
 * @group Comments
 * @group CommentsUnit
 */
class CatalogueTest extends TestCase
{
    private const PLUGIN_DIR = __DIR__ . '/../..';

    public function testClientTranslationsAreExactlyTheKeysTheVueComponentsUse(): void
    {
        $used = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::PLUGIN_DIR . '/vue/src'));
        foreach ($files as $file) {
            if (!$file->isFile() || !preg_match('/\.(vue|ts)$/', $file->getFilename())) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all("/translate\(\s*'([A-Za-z]+_[A-Za-z0-9]+)'/", $source, $calls);
            preg_match_all("/'(Comments_[A-Za-z0-9]+)'/", $source, $literals);
            $used = array_merge($used, $calls[1], $literals[1]);
        }
        $used = array_values(array_unique($used));
        sort($used);

        $keys = ClientTranslations::KEYS;
        sort($keys);

        $this->assertSame($used, $keys);
    }

    public function testEveryCommentsKeyUsedInCodeIsTranslated(): void
    {
        $translations = json_decode((string) file_get_contents(self::PLUGIN_DIR . '/lang/en.json'), true)['Comments'];

        $files = array_merge(
            glob(self::PLUGIN_DIR . '/*.php') ?: [],
            glob(self::PLUGIN_DIR . '/*/*.php') ?: [],
            glob(self::PLUGIN_DIR . '/templates/*.twig') ?: []
        );
        $missing = [];
        foreach (array_merge($files, array_map(static fn () => '', [])) as $file) {
            preg_match_all("/'Comments_([A-Za-z0-9]+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $key) {
                if (!isset($translations[$key])) {
                    $missing[] = $key;
                }
            }
        }
        foreach (ClientTranslations::KEYS as $key) {
            if (strpos($key, 'Comments_') === 0 && !isset($translations[substr($key, 9)])) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }

    public function testTranslationsAreSorted(): void
    {
        $translations = json_decode((string) file_get_contents(self::PLUGIN_DIR . '/lang/en.json'), true)['Comments'];
        $keys = array_keys($translations);
        $sorted = $keys;
        sort($sorted, SORT_STRING);

        $this->assertSame($sorted, $keys);
    }

    public function testTheBrowserOffersTheReactionsOfTheServer(): void
    {
        $source = (string) file_get_contents(self::PLUGIN_DIR . '/vue/src/CommentItem/CommentItem.vue');
        preg_match_all("/\{ code: '([a-z]+)', emoji: '([^']+)' \}/u", $source, $matches);

        $this->assertSame(Reactions::EMOJI, array_combine($matches[1], $matches[2]));
        $this->assertCount(5, Reactions::EMOJI);
    }
}
