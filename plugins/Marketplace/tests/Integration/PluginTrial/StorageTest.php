<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace\tests\Integration\PluginTrial;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\Marketplace\Marketplace;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Plugins\Marketplace\PluginTrial\Storage;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Marketplace
 * @group PluginTrial
 * @group Plugins
 */
class StorageTest extends IntegrationTestCase
{
    public function testConstructorFailsOnInvalidPlugin()
    {
        self::expectException(\Exception::class);

        $storage = new Storage('Inval$dPlü§1n');
    }

    public function testWasRequested()
    {
        $storage = new Storage('PremiumPlugin');
        self::assertFalse($storage->wasRequested());

        $storage->setRequested();
        self::assertTrue($storage->wasRequested());

        // ensure same result with new object
        $storage = new Storage('PremiumPlugin');
        self::assertTrue($storage->wasRequested());
    }

    public function testClearStorage()
    {
        $this->setRequestOnlyInOption(time() - 60, 'olaf');

        $storage = new Storage('PremiumPlugin');
        $storage->clearStorage();
        self::assertFalse(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'));
    }

    public function testARequestDoesNotExpire()
    {
        $this->setRequestOnlyInOption(time() - 400 * 24 * 3600, 'olaf');

        self::assertTrue((new Storage('PremiumPlugin'))->wasRequested());
        self::assertNotFalse(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'));
    }

    public function testDismissRequest()
    {
        $this->setRequestOnlyInOption(time(), 'olaf', [], [Piwik::getCurrentUserLogin()]);
        $storage = new Storage('PremiumPlugin');
        self::assertTrue($storage->wasRequested());
        self::assertFalse($storage->isNotificationDismissed());
        $storage->setNotificationDismissed();
        self::assertTrue($storage->isNotificationDismissed());
    }

    public function testGetPluginsInStorage()
    {
        // Manually create some requests
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode([
            'requestTime' => time() - 10,
            'displayName' => 'A useful plugin',
            'dismissed' => [],
            'requestedBy' => 'olaf',
        ]));
        Option::set('Marketplace.PluginTrialRequest.BestPluginEver', json_encode([
            'requestTime' => time(),
            'displayName' => '',
            'dismissed' => ['admin'],
            'requestedBy' => 'peter',
        ]));

        self::assertEquals(['BestPluginEver', 'PremiumPlugin'], Storage::getPluginsInStorage());

        $displayNames = [];
        foreach (Storage::getAllInStorage() as $pluginName => $storage) {
            $displayNames[$pluginName] = $storage->getDisplayName();
        }
        self::assertSame(['BestPluginEver' => 'BestPluginEver', 'PremiumPlugin' => 'A useful plugin'], $displayNames);
    }

    public function testTheChangeMarkerChangesWithEveryWrite()
    {
        $markers = [Storage::getChangeMarker()];
        $storage = new Storage('PremiumPlugin');

        $storage->setRequested('Premium Plugin');
        $markers[] = Storage::getChangeMarker();
        $storage->setNotificationDismissed();
        $markers[] = Storage::getChangeMarker();
        $storage->clearStorage();
        $markers[] = Storage::getChangeMarker();

        self::assertCount(4, array_unique($markers));
    }

    public function testTheChangeMarkerIsNotReadAsARequest()
    {
        (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');

        self::assertSame(['PremiumPlugin'], Storage::getPluginsInStorage());
    }

    public function testSetRequestedRecordsAUsersRequestOnceWhenTwoArriveTogether()
    {
        // both loaded before either wrote, as two requests at the same moment are
        $first = new Storage('PremiumPlugin');
        $second = new Storage('PremiumPlugin');

        self::assertSame(Storage::REQUEST_PENDING, $first->setRequested('Premium Plugin'));
        self::assertSame(Storage::REQUEST_ALREADY_RECORDED, $second->setRequested('Premium Plugin'));

        $requests = (new RequestHistory())->getRequests('PremiumPlugin');
        self::assertSame([Piwik::getCurrentUserLogin()], array_column($requests, 'login'));
    }

    public function testARequestByAnotherUserKeepsThePendingRequestAndItsDismissals()
    {
        $this->setRequestOnlyInOption(time() - 60, 'olaf', ['anna']);
        $pendingRequest = Option::get('Marketplace.PluginTrialRequest.PremiumPlugin');

        $result = (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');

        self::assertSame(Storage::REQUEST_ADDED_TO_PENDING, $result);
        Option::clearCachedOption('Marketplace.PluginTrialRequest.PremiumPlugin');
        self::assertSame($pendingRequest, Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'));
        self::assertTrue((new Storage('PremiumPlugin'))->wasRequestedByCurrentUser());
    }

    public function testARequestReplacesADismissalSavedWithoutItsRequest()
    {
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode(['dismissed' => ['anna']]));

        $result = (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');

        self::assertSame(Storage::REQUEST_PENDING, $result);
        Option::clearCachedOption('Marketplace.PluginTrialRequest.PremiumPlugin');
        $stored = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertSame(Piwik::getCurrentUserLogin(), $stored['requestedBy']);
        self::assertSame([], $stored['dismissed']);
    }

    public function testSetFulfilledEndsThePendingRequestButKeepsItInHistory()
    {
        $storage = new Storage('PremiumPlugin');
        $storage->setRequested('Premium Plugin');
        $storage->setFulfilled();

        $storage = new Storage('PremiumPlugin');
        self::assertFalse($storage->wasRequested());
        self::assertTrue($storage->wasRequestedByCurrentUser());
        self::assertCount(1, (new RequestHistory())->getRequests('PremiumPlugin'));
    }

    public function testARequestOnlyTheOptionHoldsCountsForItsRequester()
    {
        $this->setRequestOnlyInOption(time(), Piwik::getCurrentUserLogin());

        self::assertTrue((new Storage('PremiumPlugin'))->wasRequestedByCurrentUser());
    }

    public function testANewRequestRecordsThePendingOneWhenOnlyTheOptionHeldIt()
    {
        $this->setRequestOnlyInOption(time() - 60, 'olaf');

        (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');

        $logins = array_column((new RequestHistory())->getRequests('PremiumPlugin'), 'login');
        self::assertSame([Piwik::getCurrentUserLogin(), 'olaf'], $logins);
    }

    public function testANewRequestRecordsThePendingOneEvenWhenAnotherUserRequestedInTheSameSecond()
    {
        $requestTime = time() - 60;
        (new RequestHistory())->add('PremiumPlugin', 'anna', $requestTime);
        $this->setRequestOnlyInOption($requestTime, 'olaf');

        (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');

        $logins = array_column((new RequestHistory())->getRequests('PremiumPlugin'), 'login');
        sort($logins);
        self::assertSame(['anna', 'olaf', Piwik::getCurrentUserLogin()], $logins);
    }

    public function testFulfillingRecordsARequestOnlyTheOptionHeld()
    {
        $this->setRequestOnlyInOption(time() - 60, 'olaf');

        (new Storage('PremiumPlugin'))->setFulfilled();

        $requests = (new RequestHistory())->getRequests('PremiumPlugin');
        self::assertCount(1, $requests);
        self::assertSame('olaf', $requests[0]['login']);
    }

    public function testFulfillingDoesNotRecordADeletedRequesterAgainWhenTheUpdateAnonymisedTheirRequest()
    {
        $requestTime = time() - 60;
        $this->setRequestOnlyInOption($requestTime, 'olaf');
        Db::query(
            'INSERT INTO ' . Common::prefixTable(RequestHistory::TABLE_NAME) . ' (plugin_name, login, ts_requested) VALUES (?, NULL, ?)',
            ['PremiumPlugin', Date::factory($requestTime)->getDatetime()]
        );

        (new Storage('PremiumPlugin'))->setFulfilled();

        self::assertSame([null], array_column((new RequestHistory())->getRequests('PremiumPlugin'), 'login'));
    }

    /**
     * @param string[] $dismissed
     * @param string[]|null $superUsers null stores the request as Matomo did before super users were recorded with it
     */
    private function setRequestOnlyInOption(int $requestTime, string $login, array $dismissed = [], ?array $superUsers = null): void
    {
        $request = [
            'requestTime' => $requestTime,
            'displayName' => 'Premium Plugin',
            'dismissed' => $dismissed,
            'requestedBy' => $login,
        ];
        if ($superUsers !== null) {
            $request['superUsers'] = $superUsers;
        }

        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode($request));
    }

    public function testSetRequestedKeepsNoHistoryWhenTheOptionCannotBeSaved()
    {
        $storage = new class ('PremiumPlugin') extends Storage {
            protected function insertStorage(array $request): bool
            {
                throw new \RuntimeException('option write failed');
            }
        };

        try {
            $storage->setRequested('Premium Plugin');
            self::fail('Expected the failed option write to be rethrown');
        } catch (\RuntimeException $e) {
            self::assertSame('option write failed', $e->getMessage());
        }

        self::assertFalse($storage->wasRequested());
        self::assertSame([], (new RequestHistory())->getRequests('PremiumPlugin'));
    }

    public function testSetRequestedAddsToAnotherUsersRequestMadePendingAtTheSameMoment()
    {
        $otherRequest = json_encode([
            'requestTime' => time(),
            'displayName' => 'Premium Plugin',
            'dismissed' => [],
            'requestedBy' => 'olaf',
        ]);
        $storage = new class ('PremiumPlugin', $otherRequest) extends Storage {
            private $otherRequest;

            public function __construct(string $pluginName, string $otherRequest)
            {
                parent::__construct($pluginName);
                $this->otherRequest = $otherRequest;
            }

            protected function insertStorage(array $request): bool
            {
                // committed by the other request after this one read the option
                Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', $this->otherRequest);

                return parent::insertStorage($request);
            }
        };

        self::assertSame(Storage::REQUEST_ADDED_TO_PENDING, $storage->setRequested('Premium Plugin'));
        self::assertSame(['olaf'], $storage->getLogins());
        self::assertSame($otherRequest, Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'));
        self::assertSame([Piwik::getCurrentUserLogin()], array_column((new RequestHistory())->getRequests('PremiumPlugin'), 'login'));
    }

    public function testSetFulfilledLeavesTheRequestPendingWhenTheOptionCannotBeCleared()
    {
        $storage = $this->createStorageThatCannotClear();
        $storage->setRequested('Premium Plugin');

        $this->assertOptionClearFailure(fn() => $storage->setFulfilled());

        self::assertNotFalse(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'));
    }

    public function testDeletingUserRemovesTheirLoginFromPendingRequestsAndHistory()
    {
        Fixture::createSuperUser();
        UsersManagerAPI::getInstance()->addUser('alice', 'secret-password-1', 'alice@example.com');
        UsersManagerAPI::getInstance()->addUser('bob', 'secret-password-2', 'bob@example.com');

        (new RequestHistory())->add('PremiumPlugin', 'alice', time());
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode([
            'requestTime' => time(),
            'displayName' => 'Premium Plugin',
            'dismissed' => ['bob', 'alice'],
            'requestedBy' => 'alice',
            'superUsers' => ['alice', 'bob'],
        ]));
        Option::set('Marketplace.PluginTrialRequest.OtherPlugin', json_encode([
            'requestTime' => time(),
            'displayName' => 'Other Plugin',
            'dismissed' => ['alice'],
            'requestedBy' => 'bob',
        ]));

        UsersManagerAPI::getInstance()->deleteUser('alice');

        $premium = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertNull($premium['requestedBy']);
        self::assertSame(['bob'], $premium['dismissed']);
        self::assertSame(['bob'], $premium['superUsers']);

        $other = json_decode(Option::get('Marketplace.PluginTrialRequest.OtherPlugin'), true);
        self::assertSame('bob', $other['requestedBy']);
        self::assertSame([], $other['dismissed']);

        self::assertSame([null], array_column((new RequestHistory())->getRequests('PremiumPlugin'), 'login'));
    }

    public function testARequestRecordsTheSuperUsersAtTheTimeItWasMade()
    {
        Fixture::createSuperUser();
        UsersManagerAPI::getInstance()->addUser('bob', 'secret-password-2', 'bob@example.com');

        (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');
        (new UsersModel())->setSuperUserAccess('bob', true);

        $request = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertSame([Fixture::ADMIN_USER_LOGIN], $request['superUsers']);
    }

    public function testOnlyTheSuperUsersRecordedWithARequestAreNotified()
    {
        UsersManagerAPI::getInstance()->addUser('olaf', 'secret-password-1', 'olaf@example.com');
        (new UsersModel())->setSuperUserAccess('olaf', true);

        $this->setRequestOnlyInOption(time(), 'olaf', [], [Piwik::getCurrentUserLogin()]);
        self::assertFalse((new Storage('PremiumPlugin'))->isNotificationDismissed());

        $this->setRequestOnlyInOption(time(), 'olaf', [], ['olaf']);
        self::assertTrue((new Storage('PremiumPlugin'))->isNotificationDismissed());
    }

    public function testARequestIsShownToEverySuperUserOnceItsRecordedSuperUsersWereDeleted()
    {
        Fixture::createSuperUser();
        UsersManagerAPI::getInstance()->addUser('alice', 'secret-password-1', 'alice@example.com');
        (new UsersModel())->setSuperUserAccess('alice', true);
        $this->setRequestOnlyInOption(time(), 'olaf', [], ['alice']);

        UsersManagerAPI::getInstance()->deleteUser('alice');

        $request = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertSame([], $request['superUsers']);
        self::assertFalse((new Storage('PremiumPlugin'))->isNotificationDismissed());
    }

    public function testARequestIsShownToEverySuperUserOnceItsRecordedSuperUsersLostAccess()
    {
        Fixture::createSuperUser();
        UsersManagerAPI::getInstance()->addUser('alice', 'secret-password-1', 'alice@example.com');
        (new UsersModel())->setSuperUserAccess('alice', true);
        $this->setRequestOnlyInOption(time(), 'olaf', [], ['alice']);
        self::assertTrue((new Storage('PremiumPlugin'))->isNotificationDismissed());

        (new UsersModel())->setSuperUserAccess('alice', false);

        self::assertFalse((new Storage('PremiumPlugin'))->isNotificationDismissed());
    }

    public function testARequestAddedToAPendingOneAlsoNotifiesTheSuperUsersGrantedSince()
    {
        Fixture::createSuperUser();
        UsersManagerAPI::getInstance()->addUser('bob', 'secret-password-2', 'bob@example.com');
        (new UsersModel())->setSuperUserAccess('bob', true);
        $this->setRequestOnlyInOption(time() - 60, 'olaf', ['olaf'], ['olaf']);

        $result = (new Storage('PremiumPlugin'))->setRequested('Premium Plugin');

        self::assertSame(Storage::REQUEST_ADDED_TO_PENDING, $result);
        $request = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        $superUsers = $request['superUsers'];
        sort($superUsers);
        self::assertSame(['bob', 'olaf', Fixture::ADMIN_USER_LOGIN], $superUsers);
        self::assertSame(['olaf'], $request['dismissed']);
        self::assertSame('olaf', $request['requestedBy']);
    }

    public function testARequestAddedToOneStoredWithoutSuperUsersKeepsItShownToEverySuperUser()
    {
        $this->setRequestOnlyInOption(time() - 60, 'olaf');

        self::assertSame(Storage::REQUEST_ADDED_TO_PENDING, (new Storage('PremiumPlugin'))->setRequested('Premium Plugin'));

        $request = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertArrayNotHasKey('superUsers', $request);
    }

    public function testARequestAddedToAPendingOneDoesNotRecordASuperUserDeletedWhileItWasMade()
    {
        UsersManagerAPI::getInstance()->addUser('bob', 'secret-password-2', 'bob@example.com');
        (new UsersModel())->setSuperUserAccess('bob', true);
        $this->setRequestOnlyInOption(time() - 60, 'olaf', [], ['olaf']);
        $storage = new class ('PremiumPlugin') extends Storage {
            protected function insertStorage(array $request): bool
            {
                // bob's deletion lands while the request is being recorded, before anonymizeLogin() could remove him
                Db::query('DELETE FROM ' . Common::prefixTable('user') . ' WHERE login = ?', ['bob']);
                return parent::insertStorage($request);
            }
        };

        self::assertSame(Storage::REQUEST_ADDED_TO_PENDING, $storage->setRequested('Premium Plugin'));

        $request = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertNotContains('bob', $request['superUsers']);
    }

    public function testANewRequestIsShownToEverySuperUserWhenItsSuperUsersCannotBeRecorded()
    {
        $storage = new class ('PremiumPlugin') extends Storage {
            protected function saveStorage(): void
            {
                throw new \RuntimeException('option write failed');
            }
        };

        self::assertSame(Storage::REQUEST_PENDING, $storage->setRequested('Premium Plugin'));
        self::assertSame([], json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true)['superUsers']);
        self::assertFalse((new Storage('PremiumPlugin'))->isNotificationDismissed());
    }

    public function testIsNotificationDismissedUsesTheSuperUsersItIsGiven()
    {
        $this->setRequestOnlyInOption(time(), 'olaf', [], ['alice']);
        $storage = new Storage('PremiumPlugin');

        self::assertTrue($storage->isNotificationDismissed(fn(): array => ['alice']));
        self::assertFalse($storage->isNotificationDismissed());
    }

    public function testARequestAddedToAPendingOneIsKeptWhenItsSuperUsersCannotBeAdded()
    {
        Fixture::createSuperUser();
        $this->setRequestOnlyInOption(time() - 60, 'olaf', [], []);
        $storage = new class ('PremiumPlugin') extends Storage {
            protected function saveStorage(): void
            {
                throw new \RuntimeException('option write failed');
            }
        };

        self::assertSame(Storage::REQUEST_ADDED_TO_PENDING, $storage->setRequested('Premium Plugin'));
        self::assertTrue($storage->wasRequested());
        self::assertTrue($storage->wasRequestedByCurrentUser());
        self::assertSame([], json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true)['superUsers']);
    }

    public function testDismissingOnlyHidesTheRequestFromTheSuperUserWhoDismissedIt()
    {
        $this->setRequestOnlyInOption(time(), 'olaf', ['olaf'], ['olaf', Piwik::getCurrentUserLogin()]);

        self::assertFalse((new Storage('PremiumPlugin'))->isNotificationDismissed());
    }

    public function testARequestStoredWithoutSuperUsersIsShownToEverySuperUser()
    {
        $this->setRequestOnlyInOption(time(), 'olaf');

        self::assertFalse((new Storage('PremiumPlugin'))->isNotificationDismissed());
    }

    public function testActivatingMarketplaceRemovesLoginsOfUsersDeletedWhileItWasDeactivated()
    {
        UsersManagerAPI::getInstance()->addUser('bob', 'secret-password-2', 'bob@example.com');

        (new RequestHistory())->add('PremiumPlugin', 'bob', time() - 60);
        (new RequestHistory())->add('PremiumPlugin', 'carol', time());
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode([
            'requestTime' => time(),
            'displayName' => 'Premium Plugin',
            'dismissed' => ['bob', 'dave'],
            'requestedBy' => 'carol',
            'superUsers' => ['bob', 'erin'],
        ]));

        (new Marketplace())->activate();

        $premium = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertNull($premium['requestedBy']);
        self::assertSame(['bob'], $premium['dismissed']);
        self::assertSame(['bob'], $premium['superUsers']);
        self::assertSame([null, 'bob'], array_column((new RequestHistory())->getRequests('PremiumPlugin'), 'login'));
    }

    public function testAnonymizingKeepsARequestThatReplacedTheLoadedOne()
    {
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode([
            'requestTime' => time() - 3600,
            'displayName' => 'Premium Plugin',
            'dismissed' => ['alice'],
            'requestedBy' => 'alice',
        ]));
        $staleStorage = new Storage('PremiumPlugin');

        $newRequest = [
            'requestTime' => time(),
            'displayName' => 'Premium Plugin',
            'dismissed' => ['alice'],
            'requestedBy' => 'bob',
        ];
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode($newRequest));

        $staleStorage->anonymizeLogin('alice');

        $stored = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertSame(array_merge($newRequest, ['dismissed' => []]), $stored);
    }

    public function testAnonymisingRemovesALoginOnlyRecordedAsASuperUser()
    {
        $this->setRequestOnlyInOption(time(), 'olaf', [], ['alice', 'bob']);

        (new Storage('PremiumPlugin'))->anonymizeLogin('bob');

        $stored = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertSame(['alice'], $stored['superUsers']);
        self::assertSame('olaf', $stored['requestedBy']);
    }

    public function testDismissingKeepsALoginAnonymisedSinceItWasLoaded()
    {
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode([
            'requestTime' => time(),
            'displayName' => 'Premium Plugin',
            'dismissed' => ['alice'],
            'requestedBy' => 'alice',
        ]));
        $staleStorage = new Storage('PremiumPlugin');

        (new Storage('PremiumPlugin'))->anonymizeLogin('alice');
        $staleStorage->setNotificationDismissed();

        $stored = json_decode(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'), true);
        self::assertNull($stored['requestedBy']);
        self::assertSame([Piwik::getCurrentUserLogin()], $stored['dismissed']);
    }

    public function testDismissingDoesNotRestoreARequestRemovedSinceItWasLoaded()
    {
        $storage = new Storage('PremiumPlugin');
        $storage->setRequested('Premium Plugin');
        Option::delete('Marketplace.PluginTrialRequest.PremiumPlugin');

        $storage->setNotificationDismissed();

        self::assertFalse(Option::get('Marketplace.PluginTrialRequest.PremiumPlugin'));
    }

    public function testRequestsKeepWorkingBeforeTheUpdateCreatesTheHistoryTable()
    {
        Db::query('DROP TABLE ' . Common::prefixTable(RequestHistory::TABLE_NAME));

        try {
            $storage = new Storage('PremiumPlugin');
            $storage->setRequested('Premium Plugin');
            self::assertTrue((new Storage('PremiumPlugin'))->wasRequested());
            self::assertTrue((new Storage('PremiumPlugin'))->wasRequestedByCurrentUser());

            $storage->setFulfilled();
            self::assertFalse((new Storage('PremiumPlugin'))->wasRequested());
        } finally {
            DbHelper::createTables();
        }
    }

    public function testADismissalSavedWithoutItsRequestIsNoPendingRequestBeforeTheUpdate()
    {
        Option::set('Marketplace.PluginTrialRequest.PremiumPlugin', json_encode(['dismissed' => ['anna']]));
        Db::query('DROP TABLE ' . Common::prefixTable(RequestHistory::TABLE_NAME));

        try {
            $storage = new Storage('PremiumPlugin');
            self::assertFalse($storage->wasRequested());
            self::assertFalse($storage->wasRequestedByCurrentUser());
        } finally {
            DbHelper::createTables();
        }
    }

    private function createStorageThatCannotClear(): Storage
    {
        return new class ('PremiumPlugin') extends Storage {
            public function clearStorage(): void
            {
                throw new \RuntimeException('option delete failed');
            }
        };
    }

    private function assertOptionClearFailure(callable $write): void
    {
        try {
            $write();
            self::fail('Expected the failed option delete to be rethrown');
        } catch (\RuntimeException $e) {
            self::assertSame('option delete failed', $e->getMessage());
        }
    }
}
