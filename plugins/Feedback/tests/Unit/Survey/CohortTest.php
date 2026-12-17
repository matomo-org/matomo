<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Unit\Survey;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Feedback\Survey\Cohort;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\TestCohort;

/**
 * @group Feedback
 * @group Survey
 */
class CohortTest extends TestCase
{
    public function testTheBucketIsTheFirstEightHexCharactersOfTheHashModuloTenThousand(): void
    {
        $expected = hexdec(substr(hash('sha256', 'abc:campaign-1'), 0, 8)) % 10000;

        $this->assertSame($expected, Cohort::getBucket('abc', 'campaign-1'));
    }

    public function testTheBucketIsStableForAnInstallationAndCampaign(): void
    {
        $this->assertSame(Cohort::getBucket('installation', 'campaign'), Cohort::getBucket('installation', 'campaign'));
        $this->assertTrue((new TestCohort('installation'))->includes($this->campaign('campaign', 50))
            === (new TestCohort('installation'))->includes($this->campaign('campaign', 50)));
    }

    public function testTheBucketDependsOnTheCampaign(): void
    {
        $buckets = [];
        for ($i = 0; $i < 20; $i++) {
            $buckets[] = Cohort::getBucket('installation', 'campaign-' . $i);
        }

        $this->assertGreaterThan(1, count(array_unique($buckets)));
    }

    public function testRaisingThePercentageKeepsEveryMember(): void
    {
        for ($i = 0; $i < 2000; $i++) {
            $id = 'installation-' . $i;
            foreach ([1, 5, 10, 30, 50, 99.99] as $percentage) {
                if (Cohort::isInCohort($id, 'campaign', $percentage)) {
                    foreach ([5, 10, 30, 50, 99.99, 100] as $higher) {
                        if ($higher > $percentage) {
                            $this->assertTrue(Cohort::isInCohort($id, 'campaign', $higher), "$id left at $higher%");
                        }
                    }
                }
            }
        }
    }

    public function testZeroPercentIncludesNoneAndOneHundredPercentIncludesAll(): void
    {
        for ($i = 0; $i < 1000; $i++) {
            $this->assertFalse(Cohort::isInCohort('installation-' . $i, 'campaign', 0));
            $this->assertTrue(Cohort::isInCohort('installation-' . $i, 'campaign', 100));
        }
    }

    public function testTheBoundaryIsBucketBelowPercentageTimesOneHundred(): void
    {
        [$id, $bucket] = $this->findInstallationWithBucketAbove(0);

        // a bucket of 1234 is included from 12.35% and not at 12.34%
        $this->assertFalse(Cohort::isInCohort($id, 'campaign', $bucket / 100));
        $this->assertTrue(Cohort::isInCohort($id, 'campaign', ($bucket + 1) / 100));
    }

    public function testFractionalPercentagesAreNotCutByFloatingPointErrors(): void
    {
        // 1.1 * 100 is 110.00000000000001 and 0.29 * 100 is 28.999999999999996
        [$id] = $this->findInstallationWithBucket(28);
        $this->assertTrue(Cohort::isInCohort($id, 'campaign', 0.29));

        [$id] = $this->findInstallationWithBucket(110);
        $this->assertFalse(Cohort::isInCohort($id, 'campaign', 1.1));
    }

    /**
     * @dataProvider getDistributionCases
     */
    public function testTheShareOfIncludedInstallationsMatchesThePercentage(float $percentage, float $tolerance): void
    {
        $included = 0;
        for ($i = 0; $i < 10000; $i++) {
            if (Cohort::isInCohort(hash('sha256', 'simulated-' . $i), 'survey-2027', $percentage)) {
                $included++;
            }
        }

        $this->assertEqualsWithDelta($percentage, $included / 100, $tolerance);
    }

    public function getDistributionCases(): iterable
    {
        yield '1%' => [1.0, 0.5];
        yield '30%' => [30.0, 1.5];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function findInstallationWithBucket(int $bucket): array
    {
        for ($i = 0; $i < 1000000; $i++) {
            if (Cohort::getBucket('installation-' . $i, 'campaign') === $bucket) {
                return ['installation-' . $i, $bucket];
            }
        }

        $this->fail("No installation with bucket $bucket");
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function findInstallationWithBucketAbove(int $bucket): array
    {
        for ($i = 0; $i < 1000; $i++) {
            $found = Cohort::getBucket('installation-' . $i, 'campaign');
            if ($found > $bucket) {
                return ['installation-' . $i, $found];
            }
        }

        $this->fail("No installation with a bucket above $bucket");
    }

    /**
     * @param int|float $percentage
     * @return array<string, mixed>
     */
    private function campaign(string $id, $percentage): array
    {
        return ['id' => $id, 'percentage' => $percentage];
    }
}
