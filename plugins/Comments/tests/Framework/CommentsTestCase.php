<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Framework;

use PHPMailer\PHPMailer\PHPMailer;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Option;
use Piwik\Plugins\Comments\API;
use Piwik\Plugins\Comments\Embeds\ReportCatalog;
use Piwik\Plugins\Comments\Notifications\DigestSender;
use Piwik\Plugins\Comments\ReferenceTypes;
use Piwik\Plugins\Comments\SiteUsers;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Two websites, one user per role and a reference type of its own; emails are captured instead of sent.
 *
 * Users: `superuser` (super user), `admin1`, `write1`, `view1` (on website 1), `view2` (only website 2), `removed`
 * and `deleted` (view on website 1, for the lifecycle tests), and `anonymous` with view access to website 1.
 */
abstract class CommentsTestCase extends IntegrationTestCase
{
    protected const REF = TestReferenceType::ID;

    /**
     * @var PHPMailer[]
     */
    protected array $mails = [];

    protected bool $failMails = false;

    /**
     * @var string[] the language the translator used for each captured email
     */
    protected array $mailLanguages = [];

    protected API $api;

    public function setUp(): void
    {
        parent::setUp();
        Fixture::loadAllTranslations();
        // the rate limits' defaults, whatever the local config says (RateLimitTest sets its own)
        Config::getInstance()->Comments = [];

        Fixture::createWebsite('2026-01-01 00:00:00', 0, 'Site One');
        Fixture::createWebsite('2026-01-01 00:00:00', 0, 'Site Two');

        $model = new UsersModel();
        foreach (['superuser', 'admin1', 'write1', 'view1', 'view2', 'removed', 'deleted', 'anonymous'] as $login) {
            $model->addUser($login, password_hash('secret', PASSWORD_DEFAULT), $login === 'anonymous' ? '' : $login . '@example.invalid', Date::now()->getDatetime());
        }
        $model->setSuperUserAccess('superuser', true);
        $model->addUserAccess('admin1', 'admin', [1]);
        $model->addUserAccess('write1', 'write', [1]);
        $model->addUserAccess('view1', 'view', [1]);
        $model->addUserAccess('view2', 'view', [2]);
        $model->addUserAccess('removed', 'view', [1]);
        $model->addUserAccess('deleted', 'view', [1]);
        $model->addUserAccess('anonymous', 'view', [1]);

        $this->mails = [];
        $this->mailLanguages = [];
        $this->failMails = false;
        StaticContainer::get(ReferenceTypes::class)->reset();
        $this->api = API::getInstance();
        $this->as('superuser');
    }

    public function tearDown(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        Fixture::resetTranslations();
        parent::tearDown();
    }

    /**
     * Makes the rest of the test run as this user, with the access the database gives them.
     */
    protected function as(string $login): void
    {
        StaticContainer::get(SiteUsers::class)->reset();
        StaticContainer::get(ReportCatalog::class)->reset();

        $user = (new UsersModel())->getUser($login);
        if ($login === 'superuser' || !empty($user['superuser_access'])) {
            FakeAccess::clearAccess(true, [], [], $login);
            return;
        }

        $access = ['view' => [], 'write' => [], 'admin' => []];
        foreach ((new UsersModel())->getSitesAccessFromUser($login) as $row) {
            $access[$row['access']][] = (int) $row['site'];
        }
        FakeAccess::clearAccess(false, $access['admin'], $access['view'], $login, $access['write']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function addComment(string $content, string $referenceId = 'obj-1', int $idParent = 0, int $idSite = 1, $embeds = ''): array
    {
        return $this->api->addComment($idSite, self::REF, $referenceId, $content, $idParent, $embeds)['comment'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function thread(string $referenceId = 'obj-1', string $sort = 'oldest', int $idSite = 1, int $after = 0): array
    {
        return $this->api->getComments($idSite, self::REF, $referenceId, $sort, $after);
    }

    /**
     * Starts the watchers' digest from now on: the first run only sets the cursor.
     */
    protected function startDigest(): void
    {
        Option::delete(DigestSender::CURSOR_OPTION);
        $this->runDigest();
        $this->mails = [];
        $this->mailLanguages = [];
    }

    /**
     * @return array{digests: int, single: int}
     */
    protected function runDigest(): array
    {
        StaticContainer::get(SiteUsers::class)->reset();

        return StaticContainer::get(DigestSender::class)->run();
    }

    /**
     * @return array<int, array{to: string, subject: string, html: string, text: string}>
     */
    protected function sentMails(): array
    {
        $sent = [];
        foreach ($this->mails as $mail) {
            $sent[] = [
                'to' => (string) ($mail->getToAddresses()[0][0] ?? ''),
                'subject' => (string) $mail->Subject,
                'html' => (string) $mail->Body,
                'text' => (string) $mail->AltBody,
            ];
        }

        return $sent;
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
            'observers.global' => \Piwik\DI::add([
                ['Comments.addReferenceTypes', \Piwik\DI::value(function (array &$referenceTypes) {
                    $referenceTypes[] = new TestReferenceType();
                })],
                ['Test.Mail.send', \Piwik\DI::value(function (PHPMailer $mail) {
                    if ($this->failMails) {
                        throw new \Exception('The mail transport is down');
                    }
                    $mail->preSend();
                    $this->mails[] = $mail;
                    $this->mailLanguages[] = StaticContainer::get(\Piwik\Translation\Translator::class)->getCurrentLanguage();
                })],
            ]),
        ];
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = false;
    }
}
