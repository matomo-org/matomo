<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Http\OAuth;

use Matomo\Cache\Backend\ArrayCache;
use Matomo\Cache\Lazy;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Http\EgressHostValidator;
use Piwik\Http\OAuth\TokenRequestFailedException;
use Piwik\Mail\OAuth\SmtpTokenProvider;
use Piwik\Piwik;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Psr\Log\NullLogger;

/**
 * @group Core
 * @group Mail
 */
class ClientCredentialsTokenProviderTest extends IntegrationTestCase
{
    private const PUBLIC_IP = '93.184.215.14';

    /**
     * @var array<int, array{string, array<string, mixed>}>
     */
    private array $requests = [];

    public function setUp(): void
    {
        parent::setUp();

        // answers the token request instead of the network, as long as the request gets that far
        Piwik::addAction('Http.sendHttpRequest', function (
            string $url,
            array $httpEventParams,
            ?string &$response,
            ?int &$status,
            array &$headers
        ): void {
            $this->requests[] = [$url, $httpEventParams];

            $response = (string) json_encode(['access_token' => 'the-access-token', 'expires_in' => 3600]);
            $status = 200;
            $headers = ['Content-Type' => 'application/json'];
        });
    }

    public function testRequestsTheTokenOverTheValidatedPath(): void
    {
        $this->setResolvedIps([self::PUBLIC_IP]);

        $this->assertSame('the-access-token', $this->getTokenProvider('https://login.example.test/token')->getAccessToken());

        $this->assertCount(1, $this->requests);
        [$url, $httpEventParams] = $this->requests[0];
        $this->assertSame('https://login.example.test/token', $url);
        $this->assertTrue($httpEventParams['validateEgressIp']);
    }

    /**
     * @dataProvider getTokenUrlsThatAreNotAllowed
     * @param string[] $resolvedIps
     */
    public function testFailsWithoutARequestWhenTheTokenUrlHostIsNotAllowed(
        string $tokenUrl,
        array $resolvedIps,
        string $proxyHost,
        string $expectedDetail
    ): void {
        $this->setResolvedIps($resolvedIps);
        Config::getInstance()->proxy = ['host' => $proxyHost] + Config::getInstance()->proxy;

        try {
            $this->getTokenProvider($tokenUrl)->getAccessToken();
            $this->fail('Expected exception was not thrown');
        } catch (TokenRequestFailedException $e) {
            $this->assertSame('The SMTP OAuth token endpoint could not be reached.', $e->getMessage());
            $this->assertStringContainsString($expectedDetail, $e->getDetail());
            $this->assertStringContainsString('allowed_private_egress_ranges in the [General] section', $e->getDetail());
            $this->assertStringContainsString('add the host of the token URL to exclude in the [proxy] section', $e->getDetail());
        }

        $this->assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{string, string[], string, string}>
     */
    public function getTokenUrlsThatAreNotAllowed(): iterable
    {
        yield 'address outside the allowed ranges' => [
            'https://10.0.0.5/token',
            [],
            '',
            'Refusing to fetch: host resolves to a private or reserved address.',
        ];

        yield 'host resolving outside the allowed ranges' => [
            'https://login.example.test/token',
            ['10.0.0.5'],
            '',
            'Refusing to fetch: host resolves to a private or reserved address.',
        ];

        yield 'configured proxy' => [
            'https://login.example.test/token',
            [self::PUBLIC_IP],
            'proxy.example.test',
            'cannot be routed through a configured proxy.',
        ];
    }

    public function testRequestsTheTokenFromAHostInTheAllowedRanges(): void
    {
        $this->setResolvedIps(['10.0.0.5'], ['10.0.0.0/8']);

        $this->assertSame('the-access-token', $this->getTokenProvider('https://login.example.test/token')->getAccessToken());

        $this->assertCount(1, $this->requests);
    }

    public function testRequestsTheTokenWhenTheTokenUrlHostIsExcludedFromTheProxy(): void
    {
        $this->setResolvedIps([self::PUBLIC_IP]);
        Config::getInstance()->proxy = ['host' => 'proxy.example.test', 'exclude' => 'login.example.test'] + Config::getInstance()->proxy;

        $this->assertSame('the-access-token', $this->getTokenProvider('https://login.example.test/token')->getAccessToken());

        $this->assertCount(1, $this->requests);
    }

    /**
     * @param string[] $resolvedIps
     * @param string[] $allowedPrivateRanges
     */
    private function setResolvedIps(array $resolvedIps, array $allowedPrivateRanges = []): void
    {
        StaticContainer::getContainer()->set(
            EgressHostValidator::class,
            new EgressHostValidator(fn() => $resolvedIps, $allowedPrivateRanges)
        );
    }

    private function getTokenProvider(string $tokenUrl): SmtpTokenProvider
    {
        return new class ($tokenUrl) extends SmtpTokenProvider {
            private string $tokenUrl;

            public function __construct(string $tokenUrl)
            {
                parent::__construct(new Lazy(new ArrayCache()), new NullLogger());

                $this->tokenUrl = $tokenUrl;
            }

            protected function getMailConfig(): array
            {
                return [
                    'oauth_token_url'     => $this->tokenUrl,
                    'oauth_client_id'     => 'the-client-id',
                    'oauth_client_secret' => 'the-client-secret',
                    'oauth_scope'         => 'https://mail.example.test/.default',
                ];
            }
        };
    }
}
