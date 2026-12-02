<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\System;

use Piwik\Plugins\Comments\tests\Fixtures\CommentsUiFixture;
use Piwik\Tests\Framework\TestCase\SystemTestCase;

/**
 * The API responses of the Comments plugin for the conversation of {@see CommentsUiFixture}, in XML and JSON.
 *
 * @group Comments
 * @group CommentsSystem
 * @group Plugins
 */
class ApiTest extends SystemTestCase
{
    /**
     * @var CommentsUiFixture
     */
    public static $fixture = null;

    /**
     * @dataProvider getApiForTesting
     * @param string|string[] $api
     * @param array<string, mixed> $params
     */
    public function testApi($api, $params)
    {
        $this->runApiTests($api, $params);
    }

    /**
     * @return array<int, array{0: string|string[], 1: array<string, mixed>}>
     */
    public function getApiForTesting()
    {
        $reference = ['referenceType' => 'testobject', 'referenceId' => 'obj-1'];
        $base = ['idSite' => 1, 'date' => CommentsUiFixture::DATE, 'periods' => ['day']];

        return [
            ['Comments.getComments', $base + [
                'otherRequestParameters' => $reference,
                'testSuffix' => 'oldestFirst',
            ]],
            ['Comments.getComments', $base + [
                'format' => 'json',
                'otherRequestParameters' => $reference,
                'testSuffix' => 'oldestFirstJson',
            ]],
            ['Comments.getComments', $base + [
                'otherRequestParameters' => $reference + ['sort' => 'newest'],
                'testSuffix' => 'newestFirst',
            ]],
            ['Comments.getComments', $base + [
                'otherRequestParameters' => ['referenceType' => 'testobject', 'referenceId' => 'obj-empty'],
                'testSuffix' => 'empty',
            ]],
            ['Comments.getMentionableUsers', $base + [
                'otherRequestParameters' => $reference + ['query' => ''],
            ]],
            ['Comments.getEmbed', $base + [
                'otherRequestParameters' => ['idComment' => CommentsUiFixture::COMMENT_WITH_EMBEDS, 'index' => 0],
                'testSuffix' => 'kpi',
            ]],
            ['Comments.getEmbed', $base + [
                'otherRequestParameters' => ['idComment' => CommentsUiFixture::COMMENT_WITH_EMBEDS, 'index' => 1],
                'testSuffix' => 'table',
            ]],
            // viewed on a page with a segment: the embed keeps its own (none), same values as without
            ['Comments.getEmbed', $base + [
                'segment' => 'browserCode==XX',
                'otherRequestParameters' => ['idComment' => CommentsUiFixture::COMMENT_WITH_EMBEDS, 'index' => 0],
                'testSuffix' => 'kpiOnSegmentedPage',
            ]],
            ['Comments.getEmbed', $base + [
                'otherRequestParameters' => ['idComment' => CommentsUiFixture::COMMENT_WITH_EMBEDS, 'index' => 2],
                'testSuffix' => 'unavailable',
            ]],
            // a link to a reply: its top-level comment and the page that lists it (B9)
            ['Comments.getCommentLocation', $base + [
                'otherRequestParameters' => $reference + ['idComment' => 5],
                'testSuffix' => 'reply',
            ]],
            ['Comments.getCommentLocation', $base + [
                'otherRequestParameters' => $reference + ['idComment' => 999],
                'testSuffix' => 'unknown',
            ]],
        ];
    }

    public static function getOutputPrefix()
    {
        return '';
    }

    public static function getPathToTestDirectory()
    {
        return __DIR__;
    }
}

ApiTest::$fixture = new CommentsUiFixture();
