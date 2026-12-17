<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Plugins\Feedback\Survey\SurveyBanner;

class TestSurveyBanner extends SurveyBanner
{
    public bool $anonymous = false;

    public string $login = 'alice';

    protected function isUserAnonymous(): bool
    {
        return $this->anonymous;
    }

    protected function getCurrentLogin(): string
    {
        return $this->login;
    }

    protected function runExclusivelyForUser(callable $callback): void
    {
        $callback();
    }
}
