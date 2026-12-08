<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Covers what a deployment with an unset, empty or invalid ALLOWED_NEXTCLOUD_ORIGINS answers, through the kernel.
 * Each test replaces the value from .env.test before the kernel boots. StaticSiteController cannot be constructed then,
 * so its routes fail before any database access and no database is needed.
 */
final class AllowedNextcloudOriginsConfigTest extends WebTestCase
{
    /** Matches PUBLISH_API_TOKEN in .env.test. */
    private const AUTH = ['HTTP_AUTHORIZATION' => 'Bearer test-api-token-0123456789'];

    private const SITE_PATH = '/static-sites/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70';

    /** @var array{mixed, mixed} ALLOWED_NEXTCLOUD_ORIGINS in $_ENV and $_SERVER before the test, null when unset */
    private array $original;

    protected function setUp(): void
    {
        $this->original = [$_ENV['ALLOWED_NEXTCLOUD_ORIGINS'] ?? null, $_SERVER['ALLOWED_NEXTCLOUD_ORIGINS'] ?? null];
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        [$env, $server] = $this->original;
        if ($env === null) {
            unset($_ENV['ALLOWED_NEXTCLOUD_ORIGINS']);
        } else {
            $_ENV['ALLOWED_NEXTCLOUD_ORIGINS'] = $env;
        }
        if ($server === null) {
            unset($_SERVER['ALLOWED_NEXTCLOUD_ORIGINS']);
        } else {
            $_SERVER['ALLOWED_NEXTCLOUD_ORIGINS'] = $server;
        }
    }

    /**
     * Boots the kernel with ALLOWED_NEXTCLOUD_ORIGINS set to $value, or unset for null.
     *
     * @param ?string $value The value of ALLOWED_NEXTCLOUD_ORIGINS.
     * @return KernelBrowser the client
     */
    private static function clientWithAllowedNextcloudOrigins(?string $value): KernelBrowser
    {
        if ($value === null) {
            unset($_ENV['ALLOWED_NEXTCLOUD_ORIGINS'], $_SERVER['ALLOWED_NEXTCLOUD_ORIGINS']);
        } else {
            $_ENV['ALLOWED_NEXTCLOUD_ORIGINS'] = $_SERVER['ALLOWED_NEXTCLOUD_ORIGINS'] = $value;
        }

        return static::createClient();
    }

    /**
     * Provides every route of StaticSiteController: method, path and the fields of an otherwise valid request.
     *
     * @return array<string, array{string, string, array<string, string>}> keyed by route
     */
    public static function provideStaticSiteRoutes(): array
    {
        $url = 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70';

        return [
            'create' => ['POST', '/static-sites', [
                'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
                'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
                'nextcloud_instance_id' => 'ocabcdef1234',
                'collective_id' => '42-some-collective',
                'slug' => 'some_collective',
                'title' => 'Some Collective',
                'content_download_url' => $url,
                'callback_status_url' => $url,
            ]],
            'update' => ['PATCH', self::SITE_PATH, [
                'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5c',
                'nextcloud_instance_id' => 'ocabcdef1234',
                'collective_id' => '42-some-collective',
                'title' => 'Some Collective',
                'content_download_url' => $url,
                'callback_status_url' => $url,
            ]],
            'delete' => ['DELETE', self::SITE_PATH, [
                'nextcloud_instance_id' => 'ocabcdef1234',
                'collective_id' => '42-some-collective',
                'callback_status_url' => $url,
            ]],
            'slug check' => ['POST', '/static-sites/slug-available', ['slug' => 'some_collective']],
        ];
    }

    /**
     * Provides misconfigured values, with the message of the 500.
     *
     * @return array<string, array{?string, string}> the value (null for unset) and the message, keyed by case name
     */
    public static function provideMisconfigurations(): array
    {
        return [
            'unset' => [null, 'Environment variable not found: \\"ALLOWED_NEXTCLOUD_ORIGINS\\"'],
            'empty' => ['', 'ALLOWED_NEXTCLOUD_ORIGINS is empty'],
            'an invalid entry' => ['https://cloud.somenextcloud.com,cloud.example.org', 'ALLOWED_NEXTCLOUD_ORIGINS entry is not an origin: cloud.example.org'],
        ];
    }

    /**
     * Misconfigured is closed and loud: every route of StaticSiteController is a 500 naming the cause, and nothing is queued.
     *
     * @param array<string, string> $fields The request fields.
     */
    #[DataProvider('provideStaticSiteRoutes')]
    public function testEveryStaticSiteRouteFailsWhenMisconfigured(string $method, string $path, array $fields): void
    {
        foreach (self::provideMisconfigurations() as $case => [$value, $message]) {
            $client = self::clientWithAllowedNextcloudOrigins($value);
            $client->jsonRequest($method, $path, ['data' => $fields], self::AUTH);

            self::assertResponseStatusCodeSame(500, $case);
            self::assertStringContainsString($message, (string) $client->getResponse()->getContent(), $case);

            $transport = static::getContainer()->get('messenger.transport.builds');
            self::assertInstanceOf(InMemoryTransport::class, $transport);
            self::assertCount(0, $transport->getSent(), $case);

            self::ensureKernelShutdown();
        }
    }

    /** The token is checked first, so a caller without one learns nothing about the configuration. */
    public function testARequestWithoutATokenIsStillUnauthorized(): void
    {
        $client = self::clientWithAllowedNextcloudOrigins('');
        $client->jsonRequest('POST', '/static-sites/slug-available', ['data' => ['slug' => 'some_collective']]);

        self::assertResponseStatusCodeSame(401);
    }

    /** Neither needs the origins; the POST /auth-verification of the next change will. */
    public function testHealthAndAuthVerificationAreNotAffected(): void
    {
        $client = self::clientWithAllowedNextcloudOrigins('');

        $client->request('GET', '/health');
        self::assertResponseStatusCodeSame(200);

        $client->request('GET', '/auth-verification', server: self::AUTH);
        self::assertResponseStatusCodeSame(200);
    }

    /** A default would allow origins nobody configured, and hide an unset variable from the 500 above. */
    public function testDotEnvDefinesNoDefault(): void
    {
        self::assertDoesNotMatchRegularExpression('/^\s*ALLOWED_NEXTCLOUD_ORIGINS\s*=/m', (string) file_get_contents(__DIR__ . '/../../.env'));
    }
}
