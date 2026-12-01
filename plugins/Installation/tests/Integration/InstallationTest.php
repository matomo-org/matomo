<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Installation\tests\Integration;

use Piwik\Plugins\Installation\Exception\DatabaseConnectionFailedException;
use Piwik\Plugins\Installation\Installation;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Installation
 * @group Plugins
 */
class InstallationTest extends IntegrationTestCase
{
    public function tearDown(): void
    {
        $_GET = [];

        parent::tearDown();
    }

    public function testDisplayDbConnectionMessageHidesTheLimitErrorsOfTheDatabaseAccount(): void
    {
        $_GET = ['module' => 'API', 'method' => 'API.getMatomoVersion'];

        $message = "SQLSTATE[42000]: Syntax error or access violation: 1226 User 'some' has exceeded the 'max_questions' resource (current value: 5)";

        try {
            (new Installation())->displayDbConnectionMessage(new \Zend_Db_Statement_Exception($message, 42000));
            $this->fail('An exception was expected.');
        } catch (DatabaseConnectionFailedException $e) {
            $this->assertSame('General_ExceptionDatabaseResourceLimit', $e->getMessage());
        }
    }
}
