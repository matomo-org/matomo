<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Fixtures;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\Option;
use Piwik\Plugins\Comments\Content\ContentParser;
use Piwik\Plugins\Comments\tests\Framework\TestReferenceType;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Framework\Fixture;

/**
 * A website with a few visits on 2026-05-06 and a conversation about a test object (`obj-1`) with replies, reactions,
 * an edited comment, a deleted comment that keeps its reply, and attached reports (a KPI, a table and one that is no
 * longer available). `obj-empty` has no comments. Times are fixed; the screenshots hide relative times.
 */
class CommentsUiFixture extends Fixture
{
    public const DATE = '2026-05-06';

    /**
     * The id of the comment with the attached reports (a KPI, a table, and one that is not available).
     */
    public const COMMENT_WITH_EMBEDS = 6;

    public $dateTime = '2026-05-06 08:00:00';
    public $idSite = 1;

    public function setUp(): void
    {
        parent::setUp();

        if (!self::siteCreated($this->idSite)) {
            self::createWebsite('2026-01-01 00:00:00', 0, 'Comments UI site', 'https://shop.example.com');
        }
        Option::set('SitesManagerHadTrafficInPast_' . $this->idSite, 1);

        $this->trackVisits();
        $this->createUsers();
        $this->createConversation();
    }

    public function provideContainerConfig()
    {
        return [
            'observers.global' => \Piwik\DI::add([
                ['Comments.addReferenceTypes', \Piwik\DI::value(function (array &$referenceTypes) {
                    $referenceTypes[] = new TestReferenceType();
                })],
            ]),
        ];
    }

    private function trackVisits(): void
    {
        $pages = ['Home' => 6, 'Pricing' => 4, 'Checkout' => 2, 'Blog / Switzerland launch' => 1];
        $hour = 8;
        foreach ($pages as $title => $count) {
            for ($i = 0; $i < $count; $i++) {
                $tracker = self::getTracker($this->idSite, Date::factory(self::DATE . ' 00:00:00')->addHour($hour + $i * 0.1)->getDatetime(), true);
                $tracker->setIp('10.0.' . $hour . '.' . $i);
                $tracker->setUrl('https://shop.example.com/' . strtolower(str_replace([' ', '/'], '-', $title)));
                self::checkResponse($tracker->doTrackPageView($title));
            }
            $hour++;
        }
    }

    private function createUsers(): void
    {
        $model = new UsersModel();
        $users = ['anna.schmidt' => 'view', 'ben.miller' => 'write', 'carla.rossi' => 'admin', 'viewer' => 'view'];
        // enough people to reach the mention cap (CommentService::MAX_MENTIONS) in the UI test
        for ($i = 1; $i <= 20; $i++) {
            $users[sprintf('member%02d', $i)] = 'view';
        }
        foreach ($users as $login => $role) {
            if (!$model->getUser($login)) {
                $model->addUser($login, password_hash('secret', PASSWORD_DEFAULT), $login . '@example.invalid', '2026-01-01 00:00:00');
            }
            $model->deleteUserAccess($login, [$this->idSite]);
            $model->addUserAccess($login, $role, [$this->idSite]);
        }
        // the super user is created when the tests start: registered before the conversation, or it would be a deleted
        // account with the same login (see SiteUsers::isSameAccount())
        Db::query(
            'UPDATE ' . Common::prefixTable('user') . ' SET date_registered = ? WHERE login = ?',
            ['2026-01-01 00:00:00', self::ADMIN_USER_LOGIN]
        );
    }

    private function createConversation(): void
    {
        $table = Common::prefixTable('comment');
        // truncated, so the ids are always the same (see COMMENT_WITH_EMBEDS)
        Db::query('TRUNCATE TABLE ' . $table);
        Db::query('TRUNCATE TABLE ' . Common::prefixTable('comment_reaction'));
        Db::query('TRUNCATE TABLE ' . Common::prefixTable('comment_watch'));

        $parser = new ContentParser();
        $logins = ['anna.schmidt', 'ben.miller', 'carla.rossi', 'viewer', 'superUserLogin'];
        $encode = static function (string $text) use ($parser, $logins): string {
            return $parser->encode($text, static fn (string $typed): ?string => in_array($typed, $logins, true) ? $typed : null);
        };

        $add = function (string $login, string $text, string $createdAt, ?int $parent = null, ?string $updatedAt = null, ?string $deletedAt = null, ?array $embeds = null) use ($table, $encode): int {
            Db::query(
                'INSERT INTO ' . $table . ' (idsite, reference_type, reference_id, parent_id, login, content, embeds, created_at, updated_at, deleted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$this->idSite, TestReferenceType::ID, 'obj-1', $parent, $login, $encode($text), $embeds === null ? null : json_encode($embeds), $createdAt, $updatedAt, $deletedAt]
            );

            return (int) Db::get()->lastInsertId();
        };

        $first = $add('anna.schmidt', "Looks like a significant uplift concentrated over 3 days.\nAny obvious campaigns targeting Switzerland, @ben.miller?", '2026-05-06 09:00:00');
        $add('ben.miller', '@anna.schmidt can you check if this is tied to the paid search increase? https://matomo.org/faq/reports/', '2026-05-06 09:30:00', $first, '2026-05-06 09:45:00');
        $add('superUserLogin', 'I will look at the campaign report tomorrow.', '2026-05-06 10:00:00', $first);

        $deleted = $add('carla.rossi', 'This one was removed.', '2026-05-06 10:15:00', null, null, '2026-05-06 10:20:00');
        $add('anna.schmidt', 'Keeping my reply for context.', '2026-05-06 10:18:00', $deleted);

        $add('superUserLogin', 'I added some supporting evidence from related reports below.', '2026-05-06 11:00:00', null, null, null, [
            ['type' => 'kpi', 'module' => 'VisitsSummary', 'action' => 'get', 'parameters' => [], 'metric' => 'nb_visits', 'period' => 'day', 'date' => self::DATE, 'segment' => '', 'limit' => null],
            ['type' => 'table', 'module' => 'Actions', 'action' => 'getPageTitles', 'parameters' => [], 'metric' => 'nb_hits', 'period' => 'day', 'date' => self::DATE, 'segment' => '', 'limit' => 3],
            ['type' => 'kpi', 'module' => 'NoSuchPlugin', 'action' => 'get', 'parameters' => [], 'metric' => 'nb_visits', 'period' => 'day', 'date' => self::DATE, 'segment' => '', 'limit' => null],
        ]);

        $add('ben.miller', "مرحبا — Grüße 👋🏽 Thanks all!\nverylongwordwithoutanyspaces_" . str_repeat('abcdefghij', 12), '2026-05-06 12:00:00');

        $reactions = Common::prefixTable('comment_reaction');
        foreach ([['ben.miller', 'thumbsup'], ['carla.rossi', 'thumbsup'], ['superUserLogin', 'smile']] as [$login, $emoji]) {
            Db::query("INSERT INTO $reactions (idcomment, login, emoji, created_at) VALUES (?, ?, ?, '2026-05-06 09:10:00')", [$first, $login, $emoji]);
        }
    }
}
