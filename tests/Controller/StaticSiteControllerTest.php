<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\StaticSiteController;
use App\Entity\Collective;
use App\Entity\StaticSite;
use App\Entity\StaticSiteStatus;
use App\Message\BuildJob;
use App\Message\BuildOperation;
use App\Validation\StaticSiteRequestValidator;
use App\Tests\ResetsStaticSites;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * Covers App\Controller\StaticSiteController through the kernel, including the security firewall and the database.
 * The test kernel swaps the AMQP transport for in-memory://, so sent messages can be inspected.
 * The client reboots the kernel before each further request, so the transport and the log only hold the last request's entries.
 */
final class StaticSiteControllerTest extends WebTestCase
{
    use ResetsStaticSites;

    /** Matches PUBLISH_API_TOKEN in .env.test, which the test kernel boots with. */
    private const TOKEN = 'test-api-token-0123456789';

    /** Server parameters carrying the bearer token POST /static-sites requires. */
    private const AUTH = ['HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN];

    /** The Nextcloud instance every request here comes from. */
    private const INSTANCE_ID = 'ocabcdef1234';

    /** The collective every site here belongs to. */
    private const COLLECTIVE_ID = '42-some-collective';

    /** A complete, valid build request payload. */
    private const PAYLOAD = [
        'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
        'nextcloud_instance_id' => self::INSTANCE_ID,
        'collective_id' => self::COLLECTIVE_ID,
        'slug' => 'some_collective',
        'title' => 'Some Collective',
        'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
    ];

    /**
     * Returns the envelopes sent to the builds transport, which when@test makes in-memory.
     *
     * @return Envelope[]
     */
    private static function sentToBuilds(): array
    {
        $transport = static::getContainer()->get('messenger.transport.builds');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport->getSent();
    }

    /**
     * Returns every record logged during the request, which when@test keeps in memory.
     *
     * @return LogRecord[]
     */
    private static function logged(): array
    {
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);

        return $handler->getRecords();
    }

    /**
     * Returns the records our code logged to the app channel.
     *
     * @return LogRecord[]
     */
    private static function appLogged(): array
    {
        return array_values(array_filter(self::logged(), static fn (LogRecord $record): bool => $record->channel === 'app'));
    }

    /**
     * POSTs $fields to /static-sites under "data", as Collectives sends them.
     *
     * @param KernelBrowser $client The test client.
     * @param array<mixed> $fields The fields of the static site.
     * @param array<string, string> $server The server parameters, such as the Authorization header.
     */
    private static function postSite(KernelBrowser $client, array $fields, array $server = []): void
    {
        $client->jsonRequest('POST', '/static-sites', ['data' => $fields], $server);
    }

    public function testBuildEnqueuedOnCompletePayload(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);

        // A 202 means every step of the auth chain granted access: header extractor,
        // ApiTokenHandler, api_clients provider, ROLE_API and the access_control rule.
        self::assertResponseStatusCodeSame(202);
        self::assertSame('', (string) $client->getResponse()->getContent());

        self::assertEmpty(
            $client->getResponse()->headers->getCookies(),
            'A stateless firewall must not issue a session cookie.',
        );

        // The message went through the real bus and routing config, not a test double.
        $sent = self::sentToBuilds();
        self::assertCount(1, $sent);

        $build = $sent[0]->getMessage();
        self::assertInstanceOf(BuildJob::class, $build);
        self::assertSame('0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b', $build->build_id, 'the build_id the client sent, not a new one');
        self::assertSame('0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70', $build->static_site_id);
        self::assertSame('some_collective', $build->slug);

        self::assertSame('Some Collective', $build->title);

        $logged = self::appLogged();
        self::assertCount(1, $logged);
        self::assertSame(Level::Info, $logged[0]->level);
        self::assertSame('Build enqueued', $logged[0]->message);
        self::assertSame(
            ['build_id' => $build->build_id, 'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70', 'operation' => 'create', 'slug' => 'some_collective'],
            $logged[0]->context,
        );
    }

    /**
     * Returns the stored site with $id as the database holds it, or null.
     *
     * @param string $id The site's UUID.
     * @return ?StaticSite the site
     */
    private static function storedSite(string $id): ?StaticSite
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        // Drops what the identity map remembers, so find() reads the entry.
        $entityManager->clear();

        return $entityManager->find(StaticSite::class, Uuid::fromString($id));
    }

    /**
     * Returns the BuildJob of the last request, failing unless exactly one was sent.
     *
     * @return BuildJob the job
     */
    private static function onlySentBuild(): BuildJob
    {
        $sent = self::sentToBuilds();
        self::assertCount(1, $sent);
        $build = $sent[0]->getMessage();
        self::assertInstanceOf(BuildJob::class, $build);

        return $build;
    }

    /**
     * Fails unless the last answer is the 409 with $error and nothing was enqueued for it.
     *
     * @param KernelBrowser $client The test client.
     * @param string $error The expected error.
     * @return void
     */
    private static function assertConflict(KernelBrowser $client, string $error): void
    {
        self::assertResponseStatusCodeSame(409);
        self::assertJsonStringEqualsJsonString(
            (string) json_encode(['data' => ['error_message' => $error]]),
            (string) $client->getResponse()->getContent(),
        );
        self::assertCount(0, self::sentToBuilds(), 'a rejected request must not be enqueued');

        $logged = self::appLogged();
        self::assertCount(1, $logged);
        self::assertSame(Level::Warning, $logged[0]->level);
        self::assertSame('Build request rejected', $logged[0]->message);
        self::assertSame($error, $logged[0]->context['reason']);
    }

    public function testACreatedSiteIsStoredWithItsFirstBuild(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);

        self::assertResponseStatusCodeSame(202);
        $build = self::onlySentBuild();

        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site);
        self::assertSame('some_collective', $site->slug);
        self::assertSame(StaticSiteStatus::Pending, $site->status);
        self::assertNotNull($site->buildId);
        self::assertSame($build->build_id, $site->buildId->toRfc4122());
        self::assertSame(self::INSTANCE_ID, $site->collective->nextcloudInstanceId);
        self::assertSame(self::COLLECTIVE_ID, $site->collective->collectiveId);
    }

    /**
     * Returns the stored collectives as [nextcloud_instance_id, collective_id] pairs, ordered.
     *
     * @return list<array{string, string}> the pairs
     */
    private static function storedCollectives(): array
    {
        $collectives = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Collective::class)
            ->findBy([], ['nextcloudInstanceId' => 'ASC', 'collectiveId' => 'ASC']);

        return array_map(
            static fn (Collective $collective): array => [$collective->nextcloudInstanceId, $collective->collectiveId],
            $collectives,
        );
    }

    public function testSitesOfOneCollectiveShareItsEntry(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);
        self::assertResponseStatusCodeSame(202);

        self::postSite($client, [
            ...self::PAYLOAD,
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c71',
            'slug' => 'another_slug',
        ], self::AUTH);
        self::assertResponseStatusCodeSame(202);

        self::assertSame([[self::INSTANCE_ID, self::COLLECTIVE_ID]], self::storedCollectives());
    }

    /** collective_id is only unique within one instance, so the same one from another instance is another collective. */
    public function testTheSameCollectiveIdOnAnotherInstanceIsAnotherCollective(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);
        self::assertResponseStatusCodeSame(202);

        self::postSite($client, [
            ...self::PAYLOAD,
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c71',
            'slug' => 'another_slug',
            'nextcloud_instance_id' => 'ocother56789',
        ], self::AUTH);
        self::assertResponseStatusCodeSame(202);

        self::assertSame(
            [[self::INSTANCE_ID, self::COLLECTIVE_ID], ['ocother56789', self::COLLECTIVE_ID]],
            self::storedCollectives(),
        );
    }

    /** An integer and its decimal string name one collective. */
    public function testAnIntegerCollectiveIdIsStoredAsAString(): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, 'collective_id' => 42], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        self::assertSame([[self::INSTANCE_ID, '42']], self::storedCollectives());
    }

    /**
     * Provides values that are not a valid nextcloud_instance_id or collective_id.
     * StaticSiteRequestValidatorTest covers them in full; these check the 400 through the kernel and the spec.
     *
     * @return array<string, array{string, mixed}> field name and invalid value, keyed by case name
     */
    public static function provideInvalidCollectiveIds(): array
    {
        return [
            'nextcloud_instance_id: empty' => ['nextcloud_instance_id', ''],
            'nextcloud_instance_id: an integer' => ['nextcloud_instance_id', 42],
            'nextcloud_instance_id: too long' => ['nextcloud_instance_id', str_repeat('a', 65)],
            'collective_id: empty' => ['collective_id', ''],
            'collective_id: a float' => ['collective_id', 4.2],
            'collective_id: an array' => ['collective_id', ['42']],
            'collective_id: too long' => ['collective_id', str_repeat('a', 256)],
        ];
    }

    /** Without the type checks, a TypeError from Collective would be caught as a 503. */
    #[DataProvider('provideInvalidCollectiveIds')]
    public function testAnInvalidCollectiveIsABadRequest(string $field, mixed $value): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, $field => $value], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString($field, (string) $client->getResponse()->getContent());
        self::assertCount(0, self::sentToBuilds());
        self::assertSame([], self::storedCollectives());
    }

    /** The id is a primary key and a directory name, so one site must not arrive in two spellings. */
    public function testAnUpperCaseIdIsStoredAndEnqueuedInLowerCase(): void
    {
        $client = static::createClient();
        self::postSite($client, [
            ...self::PAYLOAD,
            'static_site_id' => strtoupper(self::PAYLOAD['static_site_id']),
        ], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(self::PAYLOAD['static_site_id'], self::onlySentBuild()->static_site_id);
        self::assertNotNull(self::storedSite(self::PAYLOAD['static_site_id']));
    }

    /**
     * Provides static_site_id and build_id values that are not a UUIDv7, the version Collectives generates.
     *
     * @return array<string, array{string, mixed}> field name and invalid value, keyed by case name
     */
    public static function provideInvalidIds(): array
    {
        $out = [];
        foreach (['static_site_id', 'build_id'] as $field) {
            $out[$field . ': not a UUID'] = [$field, '1234-5678'];
            $out[$field . ': a UUIDv4'] = [$field, '4b6c1e2a-9d3f-4a7b-8c5e-2f1d0a9b8c7d'];
            $out[$field . ': the nil UUID'] = [$field, '00000000-0000-0000-0000-000000000000'];
            $out[$field . ': not a string'] = [$field, 42];
        }

        return $out;
    }

    #[DataProvider('provideInvalidIds')]
    public function testAnIdThatIsNotAUuidV7IsABadRequest(string $field, mixed $value): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, $field => $value], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertJsonStringEqualsJsonString(
            sprintf('{"data":{"error_message":"%s must be a UUIDv7"}}', $field),
            (string) $client->getResponse()->getContent(),
        );
        self::assertCount(0, self::sentToBuilds());
    }

    /** Collectives generates the build id; publish takes it as sent, in lower case like the site id. */
    public function testTheClientsBuildIdIsStoredAndEnqueuedInLowerCase(): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, 'build_id' => strtoupper(self::PAYLOAD['build_id'])], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(self::PAYLOAD['build_id'], self::onlySentBuild()->build_id);
        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site);
        self::assertSame(self::PAYLOAD['build_id'], $site->buildId?->toRfc4122());
    }

    /**
     * Provides bodies that do not carry the fields under "data".
     *
     * @return array<string, array{array<mixed>}> the request body, keyed by case name
     */
    public static function provideBodiesWithoutData(): array
    {
        return [
            'fields at the top level' => [self::PAYLOAD],
            'data is a string' => [['data' => 'not an object']],
            'data is null' => [['data' => null]],
        ];
    }

    /**
     * @param array<mixed> $body The whole request body.
     */
    #[DataProvider('provideBodiesWithoutData')]
    public function testFieldsOutsideDataAreMissing(array $body): void
    {
        $client = static::createClient();
        $client->jsonRequest('POST', '/static-sites', $body, self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertJsonStringEqualsJsonString(
            '{"data":{"error_message":"data must be an object"}}',
            (string) $client->getResponse()->getContent(),
        );
        self::assertCount(0, self::sentToBuilds());
    }

    /** POST only creates: a second request for the same id changes nothing. */
    public function testAnExistingIdIsAConflict(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);
        self::assertResponseStatusCodeSame(202);
        $firstBuild = self::onlySentBuild();

        self::postSite($client, [...self::PAYLOAD, 'slug' => 'another_slug'], self::AUTH);

        self::assertConflict($client, 'static site already exists');
        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site);
        self::assertSame('some_collective', $site->slug);
        self::assertNotNull($site->buildId);
        self::assertSame($firstBuild->build_id, $site->buildId->toRfc4122());
    }

    public function testASlugAnotherSiteHoldsIsAConflict(): void
    {
        $otherId = '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c71';

        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);
        self::assertResponseStatusCodeSame(202);

        self::postSite($client, [...self::PAYLOAD, 'static_site_id' => $otherId], self::AUTH);

        self::assertConflict($client, 'slug already taken');
        self::assertNull(self::storedSite($otherId));
    }

    /**
     * The broker cannot fail in the test kernel, so the controller gets a bus that does, and the real entity manager.
     * The insert must be rolled back: an entry left behind would answer the client's retry with a 409.
     */
    public function testAFailedDispatchLeavesNoRow(): void
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new TransportException('connection refused'));

        $request = Request::create(
            '/static-sites',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR),
        );
        $response = (new StaticSiteController($bus, new NullLogger(), $entityManager, 600, new StaticSiteRequestValidator('https://cloud.somenextcloud.com')))->create($request);

        self::assertSame(503, $response->getStatusCode());
        // Through the connection: a failed transaction closes the entity manager.
        self::assertFalse($entityManager->getConnection()->fetchOne('SELECT 1 FROM static_site'));
    }

    public function testNoLogRecordCarriesARequestUrl(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, self::AUTH);

        self::assertResponseStatusCodeSame(202);

        // Every channel logs at debug in tests, so framework lines are covered too.
        foreach (self::logged() as $record) {
            $line = (string) json_encode($record->toArray(), JSON_UNESCAPED_SLASHES);
            self::assertStringNotContainsString('/collectives/publish/', $line);
        }
    }

    public function testARejectedRequestLogsTheReason(): void
    {
        $client = static::createClient();
        self::postSite($client, ['slug' => '../etc'] + self::PAYLOAD, self::AUTH);

        self::assertResponseStatusCodeSame(400);

        $logged = self::appLogged();
        self::assertCount(1, $logged);
        self::assertSame(Level::Warning, $logged[0]->level);
        self::assertSame('Build request rejected', $logged[0]->message);
        self::assertSame(['reason' => 'slug must match [A-Za-z0-9_-]{1,128}'], $logged[0]->context);
    }

    /** The slug allow-list excludes spaces, so a readable heading has to travel as its own field. */
    public function testATitleTravelsSeparatelyFromTheSlug(): void
    {
        $client = static::createClient();
        self::postSite($client, [
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
            'nextcloud_instance_id' => self::INSTANCE_ID,
            'collective_id' => self::COLLECTIVE_ID,
            'slug' => 'my-team-handbook',
            'title' => 'My Team Handbook',
            'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        ], self::AUTH);

        self::assertResponseStatusCodeSame(202);

        $build = self::sentToBuilds()[0]->getMessage();
        self::assertInstanceOf(BuildJob::class, $build);
        self::assertSame('my-team-handbook', $build->slug);
        self::assertSame('My Team Handbook', $build->title);
    }

    /**
     * Provides every unsafe value once for slug and once for static_site_id.
     *
     * @return array<string, array{string, string}> field name and unsafe value, keyed by case name
     */
    public static function provideUnsafeDirectoryNames(): array
    {
        $cases = [
            'parent traversal' => '../escape',
            'nested traversal' => '../../etc/cron.d',
            'bare dotdot' => '..',
            'absolute path' => '/etc/cron.d',
            'contains slash' => 'site/nested',
            'contains a space' => 'My Team Handbook',
            'contains a dot' => 'site.name',
            'empty' => '',
            'too long' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        ];

        $out = [];
        foreach ($cases as $name => $value) {
            $out['slug: ' . $name] = ['slug', $value];
            $out['static_site_id: ' . $name] = ['static_site_id', $value];
        }

        return $out;
    }

    /** Both fields become directory names in publish-worker, so they are rejected here with a synchronous 400. */
    #[DataProvider('provideUnsafeDirectoryNames')]
    public function testBuildRejectedOnAnUnsafeDirectoryName(string $field, string $value): void
    {
        $client = static::createClient();
        self::postSite($client, [
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
            'nextcloud_instance_id' => self::INSTANCE_ID,
            'collective_id' => self::COLLECTIVE_ID,
            'slug' => 'some_collective',
            'title' => 'Some Collective',
            'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            $field => $value,
        ], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString($field, (string) $client->getResponse()->getContent());

        self::assertCount(0, self::sentToBuilds(), 'an unsafe name must never be enqueued');
    }

    /** Without the is_string() check, the TypeError from BuildJob would be caught as a 503. */
    public function testANonStringSlugIsABadRequestNotAServiceError(): void
    {
        $client = static::createClient();
        self::postSite($client, [
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
            'nextcloud_instance_id' => self::INSTANCE_ID,
            'collective_id' => self::COLLECTIVE_ID,
            'slug' => ['not', 'a', 'string'],
            'title' => 'Some Collective',
            'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        ], self::AUTH);

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * Provides every invalid value once for content_download_url and once for callback_status_url.
     *
     * @return array<string, array{string, mixed}> field name and invalid value, keyed by case name
     */
    public static function provideInvalidUrls(): array
    {
        $cases = [
            'file scheme' => 'file:///etc/passwd',
            'ftp scheme' => 'ftp://example.org/content.tar.gz',
            'no scheme' => 'example.org/content.tar.gz',
            'no host' => 'https:///content.tar.gz',
            'empty' => '',
            'integer' => 42,
            'array' => ['not', 'a', 'string'],
        ];

        $out = [];
        foreach ($cases as $name => $value) {
            $out['content_download_url: ' . $name] = ['content_download_url', $value];
            $out['callback_status_url: ' . $name] = ['callback_status_url', $value];
        }

        return $out;
    }

    /** publish-worker fetches and calls both URLs without checking them again, so they are rejected here with a synchronous 400. */
    #[DataProvider('provideInvalidUrls')]
    public function testBuildRejectedOnAnInvalidUrl(string $field, mixed $value): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, $field => $value], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString($field, (string) $client->getResponse()->getContent());
        self::assertCount(0, self::sentToBuilds());
    }

    /** ALLOWED_NEXTCLOUD_ORIGINS in .env.test lists http://example.org, so plain http is fine on that origin. */
    public function testPlainHttpUrlsOnAListedHttpOriginAreAccepted(): void
    {
        $client = static::createClient();
        self::postSite($client, [
            ...self::PAYLOAD,
            'content_download_url' => 'http://example.org/content.tar.gz',
            'callback_status_url' => 'http://example.org/status',
        ], self::AUTH);

        self::assertResponseStatusCodeSame(202);
    }

    // --- allowed nextcloud origins ------------------------------------------

    /**
     * Provides URLs off every origin of ALLOWED_NEXTCLOUD_ORIGINS in .env.test, most of them dressed up as one on it:
     * all of them for content_download_url, a selection for callback_status_url.
     *
     * @return array<string, array{string, string}> the field and the URL, keyed by case name
     */
    public static function provideUrlsOffTheAllowedOrigins(): array
    {
        $urls = [
            'another host' => 'https://evil.example/content.tar.gz',
            'plain http to an https origin' => 'http://cloud.somenextcloud.com/content.tar.gz',
            'https to an http origin' => 'https://example.org/content.tar.gz',
            'another port of an origin' => 'https://cloud.somenextcloud.com:8443/content.tar.gz',
            'a subdomain of an origin' => 'https://sub.cloud.somenextcloud.com/content.tar.gz',
            'the parent domain of an origin' => 'https://somenextcloud.com/content.tar.gz',
            'an origin host as a suffix' => 'https://evilcloud.somenextcloud.com/content.tar.gz',
            'an origin host as a prefix' => 'https://cloud.somenextcloud.com.evil.example/content.tar.gz',
            'an origin host as the userinfo' => 'https://cloud.somenextcloud.com@evil.example/content.tar.gz',
            'an origin host and port as the userinfo' => 'https://cloud.somenextcloud.com:443@evil.example/content.tar.gz',
            'an origin host before a backslash' => 'https://cloud.somenextcloud.com\@evil.example/content.tar.gz',
            'an origin in the path' => 'https://evil.example/https://cloud.somenextcloud.com/content.tar.gz',
            'an origin host in the query' => 'https://evil.example/?@cloud.somenextcloud.com',
            'an origin host in the fragment' => 'https://evil.example/#@cloud.somenextcloud.com',
            'a trailing dot' => 'https://cloud.somenextcloud.com./content.tar.gz',
            'a percent-encoded dot' => 'https://cloud%2Esomenextcloud.com/content.tar.gz',
            'a Cyrillic homograph' => "https://\u{0441}loud.somenextcloud.com/content.tar.gz",
            'loopback' => 'http://127.0.0.1/content.tar.gz',
            'IPv6 loopback' => 'http://[::1]/content.tar.gz',
            'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
            'an internal service' => 'http://postgres:5432/',
        ];
        $forCallback = ['another host', 'another port of an origin', 'an origin host as the userinfo', 'cloud metadata', 'an internal service'];

        $out = [];
        foreach ($urls as $name => $url) {
            $out['content_download_url: ' . $name] = ['content_download_url', $url];
            if (\in_array($name, $forCallback, true)) {
                $out['callback_status_url: ' . $name] = ['callback_status_url', str_replace('content.tar.gz', 'status', $url)];
            }
        }

        return $out;
    }

    #[DataProvider('provideUrlsOffTheAllowedOrigins')]
    public function testACreateWithAUrlOffTheAllowedOriginsIsABadRequest(string $field, string $url): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, $field => $url], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertJsonStringEqualsJsonString(
            (string) json_encode(['data' => ['error_message' => $field . ' origin not allowed']]),
            (string) $client->getResponse()->getContent(),
        );
        self::assertCount(0, self::sentToBuilds());
        self::assertNull(self::storedSite(self::PAYLOAD['static_site_id']));

        $logged = self::appLogged();
        self::assertCount(1, $logged);
        self::assertSame(Level::Warning, $logged[0]->level);
        self::assertSame('Build request rejected', $logged[0]->message);
        self::assertSame(['reason' => $field . ' origin not allowed'], $logged[0]->context);
    }

    /**
     * Provides URLs on an origin of ALLOWED_NEXTCLOUD_ORIGINS in .env.test.
     *
     * @return array<string, array{string}> the URL, keyed by case name
     */
    public static function provideUrlsOnTheAllowedOrigins(): array
    {
        return [
            'the first origin' => ['https://cloud.somenextcloud.com/content.tar.gz'],
            'the second origin' => ['https://cloud.example.org/content.tar.gz'],
            'the http origin' => ['http://example.org/content.tar.gz'],
            'the default port, explicit' => ['https://cloud.somenextcloud.com:443/content.tar.gz'],
            'an upper-case host' => ['https://CLOUD.SomeNextcloud.COM/content.tar.gz'],
            'an upper-case scheme' => ['HTTPS://cloud.somenextcloud.com/content.tar.gz'],
        ];
    }

    #[DataProvider('provideUrlsOnTheAllowedOrigins')]
    public function testACreateWithUrlsOnTheAllowedOriginsIsEnqueuedUnchanged(string $url): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, 'content_download_url' => $url, 'callback_status_url' => $url], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        $build = self::onlySentBuild();
        self::assertSame($url, $build->content_download_url);
        self::assertSame($url, $build->callback_status_url);
    }

    /**
     * Provides an update or delete with one URL off the allowed origins.
     *
     * @return array<string, array{string, array<string, string>, string}> method, payload and the field, keyed by case name
     */
    public static function provideOperationsWithAUrlOffTheAllowedOrigins(): array
    {
        $evil = 'https://evil.example/status';

        return [
            'update, content_download_url' => ['PATCH', [...self::UPDATE, 'content_download_url' => $evil], 'content_download_url'],
            'update, callback_status_url' => ['PATCH', [...self::UPDATE, 'callback_status_url' => $evil], 'callback_status_url'],
            'delete, callback_status_url' => ['DELETE', [...self::DELETE, 'callback_status_url' => $evil], 'callback_status_url'],
        ];
    }

    /**
     * An update or delete is checked like a create, and leaves the site as it was.
     *
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('provideOperationsWithAUrlOffTheAllowedOrigins')]
    public function testAnOperationWithAUrlOffTheAllowedOriginsIsABadRequest(string $method, array $payload, string $field): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertJsonStringEqualsJsonString(
            (string) json_encode(['data' => ['error_message' => $field . ' origin not allowed']]),
            (string) $client->getResponse()->getContent(),
        );
        self::assertCount(0, self::sentToBuilds());
        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site);
        self::assertSame(StaticSiteStatus::Published, $site->status);
        self::assertSame(self::PAYLOAD['build_id'], $site->buildId?->toRfc4122());
    }

    /**
     * Provides title values that are present but not usable.
     *
     * @return array<string, array{mixed}> the title value, keyed by case name
     */
    public static function provideInvalidTitles(): array
    {
        return [
            'blank' => ['   '],
            'empty' => [''],
            'non-string' => [['not', 'a', 'string']],
            'too long' => [str_repeat('a', 201)],
        ];
    }

    #[DataProvider('provideInvalidTitles')]
    public function testBuildRejectedOnAnInvalidTitle(mixed $title): void
    {
        $client = static::createClient();
        self::postSite($client, [
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
            'nextcloud_instance_id' => self::INSTANCE_ID,
            'collective_id' => self::COLLECTIVE_ID,
            'slug' => 'some_collective',
            'title' => $title,
            'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        ], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('title', (string) $client->getResponse()->getContent());
        self::assertCount(0, self::sentToBuilds());
    }

    public function testBuildRejectedOnAMissingTitle(): void
    {
        $client = static::createClient();
        self::postSite($client, [
            'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
            'nextcloud_instance_id' => self::INSTANCE_ID,
            'collective_id' => self::COLLECTIVE_ID,
            'slug' => 'some_collective',
            'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
            'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        ], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertJsonStringEqualsJsonString(
            '{"data":{"error_message":"missing required fields"}}',
            (string) $client->getResponse()->getContent(),
        );
    }

    public function testBuildRejectedOnMissingPayloadValues(): void
    {
        $payload = self::PAYLOAD;
        unset($payload['slug']);

        $client = static::createClient();
        self::postSite($client, $payload, self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertJsonStringEqualsJsonString(
            '{"data":{"error_message":"missing required fields"}}',
            (string) $client->getResponse()->getContent(),
        );

        self::assertCount(0, self::sentToBuilds());
    }

    /**
     * Provides each way a request can fail to authenticate, with the challenge it gets.
     * HeaderAccessTokenExtractor matches `/^Bearer\s+([\w\-\+~\/\.]+=*)$/` case-sensitively, so the first four yield no token and Symfony's default 401 has no challenge.
     * Only the wrong token reaches ApiTokenHandler, and AccessTokenAuthenticator adds `error="invalid_token"` to that one (RFC 6750 §3).
     *
     * @return iterable<string, array{?string, ?string}> the Authorization header (null for none) and the expected WWW-Authenticate value (null for none), keyed by case name
     */
    public static function unauthenticatedRequests(): iterable
    {
        yield 'no Authorization header' => [null, null];
        yield 'non-bearer scheme' => ['Basic ' . self::TOKEN, null];
        yield 'bare token without scheme' => [self::TOKEN, null];
        yield 'lower-case bearer scheme' => ['bearer ' . self::TOKEN, null];
        yield 'wrong token' => [
            'Bearer ' . str_repeat('x', strlen(self::TOKEN)),
            'Bearer error="invalid_token",error_description="Invalid credentials."',
        ];
    }

    #[DataProvider('unauthenticatedRequests')]
    public function testBuildRejectedWithoutAValidApiToken(?string $authorization, ?string $challenge): void
    {
        $server = $authorization === null ? [] : ['HTTP_AUTHORIZATION' => $authorization];

        // The payload is otherwise valid, so the 401 is what stopped it.
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, $server);

        self::assertResponseStatusCodeSame(401);
        self::assertSame($challenge, $client->getResponse()->headers->get('WWW-Authenticate'));

        self::assertCount(0, self::sentToBuilds());
    }

    public function testAWrongTokenIsLoggedWithTheClientAddress(): void
    {
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD, [
            'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('x', strlen(self::TOKEN)),
            'REMOTE_ADDR' => '203.0.113.7',
        ]);

        self::assertResponseStatusCodeSame(401);

        $logged = self::appLogged();
        self::assertCount(1, $logged);
        self::assertSame(Level::Warning, $logged[0]->level);
        self::assertSame('Rejected API token', $logged[0]->message);
        self::assertSame(['ip' => '203.0.113.7'], $logged[0]->context);
    }

    public function testARequestWithoutATokenIsNotLogged(): void
    {
        // No token reaches an authenticator, so there is no failure to log.
        $client = static::createClient();
        self::postSite($client, self::PAYLOAD);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], self::appLogged());
    }

    public function testMalformedJsonWithoutATokenIsRejectedBeforeItIsParsed(): void
    {
        // toArray() would throw JsonException on this body, so a 401 proves the firewall
        // answered before the controller was resolved.
        $client = static::createClient();
        $client->request(
            'POST',
            '/static-sites',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: 'not json at all',
        );

        self::assertResponseStatusCodeSame(401);
    }

    public function testMalformedJsonWithATokenIsABadRequest(): void
    {
        $client = static::createClient();
        $client->request(
            'POST',
            '/static-sites',
            server: ['CONTENT_TYPE' => 'application/json', ...self::AUTH],
            content: 'not json at all',
        );

        self::assertResponseStatusCodeSame(400);
        self::assertJsonStringEqualsJsonString(
            '{"data":{"error_message":"body is not valid JSON"}}',
            (string) $client->getResponse()->getContent(),
        );
    }

    // --- update and delete --------------------------------------------------

    /** The build of an update or delete, a UUIDv7 other than PAYLOAD's. */
    private const NEXT_BUILD_ID = '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5c';

    /** A complete, valid update payload. */
    private const UPDATE = [
        'build_id' => self::NEXT_BUILD_ID,
        'nextcloud_instance_id' => self::INSTANCE_ID,
        'collective_id' => self::COLLECTIVE_ID,
        'title' => 'Some Collective, revised',
        'content_download_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
    ];

    /** A complete, valid delete payload. */
    private const DELETE = [
        'nextcloud_instance_id' => self::INSTANCE_ID,
        'collective_id' => self::COLLECTIVE_ID,
        'callback_status_url' => 'https://cloud.somenextcloud.com/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
    ];

    /** The path of PAYLOAD's site. */
    private const SITE_PATH = '/static-sites/' . self::PAYLOAD['static_site_id'];

    /**
     * Creates PAYLOAD's site and sets $status on it, as publish-worker would after its first build.
     *
     * @param KernelBrowser $client The test client.
     * @param StaticSiteStatus $status The status to leave the site in.
     * @return void
     */
    private static function givenAStoredSite(KernelBrowser $client, StaticSiteStatus $status = StaticSiteStatus::Published): void
    {
        self::postSite($client, self::PAYLOAD, self::AUTH);
        self::assertResponseStatusCodeSame(202);

        self::connection()->executeStatement('UPDATE static_site SET status = ?', [$status->value]);
    }

    /**
     * Returns the test database connection.
     *
     * @return \Doctrine\DBAL\Connection the connection
     */
    private static function connection(): \Doctrine\DBAL\Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    public function testAnUpdateRebuildsTheSite(): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest('PATCH', self::SITE_PATH, ['data' => self::UPDATE], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        $build = self::onlySentBuild();
        self::assertSame(BuildOperation::Update, $build->operation);
        self::assertSame(self::PAYLOAD['static_site_id'], $build->static_site_id);
        self::assertSame(self::NEXT_BUILD_ID, $build->build_id);
        self::assertSame('some_collective', $build->slug);
        self::assertSame('Some Collective, revised', $build->title);

        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site);
        self::assertSame(StaticSiteStatus::Pending, $site->status);
        self::assertSame(self::NEXT_BUILD_ID, $site->buildId?->toRfc4122());
    }

    /** Changing the slug is not part of an update, so a slug in the request changes nothing. */
    public function testAnUpdateKeepsTheSlugOfTheSite(): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest('PATCH', self::SITE_PATH, ['data' => [...self::UPDATE, 'slug' => 'renamed']], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('some_collective', self::onlySentBuild()->slug);
        self::assertSame('some_collective', self::storedSite(self::PAYLOAD['static_site_id'])?->slug);
    }

    /**
     * Provides update and delete payloads naming another collective than PAYLOAD's.
     *
     * @return array<string, array{string, array<string, string>}> method and payload, keyed by case name
     */
    public static function provideOtherCollectives(): array
    {
        $cases = [];
        foreach (['update' => ['PATCH', self::UPDATE], 'delete' => ['DELETE', self::DELETE]] as $name => [$method, $payload]) {
            $cases[$name . ', another collective_id'] = [$method, [...$payload, 'collective_id' => '43-other-collective']];
            $cases[$name . ', another nextcloud_instance_id'] = [$method, [...$payload, 'nextcloud_instance_id' => 'ocother56789']];
        }

        return $cases;
    }

    /**
     * A site never moves to another collective, and only its own collective removes it,
     * so an update or delete naming another one changes nothing.
     *
     * @param string $method The HTTP method.
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('provideOtherCollectives')]
    public function testAnUpdateOrDeleteForAnotherCollectiveIsAConflict(string $method, array $payload): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertConflict($client, 'collective does not match');
        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site);
        self::assertSame(StaticSiteStatus::Published, $site->status);
        self::assertSame(self::PAYLOAD['build_id'], $site->buildId?->toRfc4122());
        self::assertSame([[self::INSTANCE_ID, self::COLLECTIVE_ID]], self::storedCollectives());
    }

    /**
     * An integer collective_id matches the decimal string the site was created with.
     *
     * @param string $method The HTTP method.
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('operations')]
    public function testAnUpdateOrDeleteWithTheCollectiveIdAsAnIntegerMatches(string $method, array $payload): void
    {
        $client = static::createClient();
        self::postSite($client, [...self::PAYLOAD, 'collective_id' => '42'], self::AUTH);
        self::assertResponseStatusCodeSame(202);
        self::connection()->executeStatement("UPDATE static_site SET status = 'published'");

        $client->jsonRequest($method, self::SITE_PATH, ['data' => [...$payload, 'collective_id' => 42]], self::AUTH);

        self::assertResponseStatusCodeSame(202);
    }

    /**
     * Provides build_ids that do not sort after the stored one, PAYLOAD's.
     *
     * @return array<string, array{string}> the build_id, keyed by case name
     */
    public static function provideBuildIdsNotNewer(): array
    {
        return [
            'the same build_id' => [self::PAYLOAD['build_id']],
            'an older build_id' => ['0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5a'],
        ];
    }

    /** A repeated or stale update must not rebuild the site or replace its build_id. */
    #[DataProvider('provideBuildIdsNotNewer')]
    public function testAnUpdateWhoseBuildIdIsNotNewerIsAConflict(string $buildId): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest('PATCH', self::SITE_PATH, ['data' => [...self::UPDATE, 'build_id' => $buildId]], self::AUTH);

        self::assertConflict($client, 'build_id not newer');
        self::assertSame(self::PAYLOAD['build_id'], self::storedSite(self::PAYLOAD['static_site_id'])?->buildId?->toRfc4122());
    }

    /**
     * Provides an update and a delete request for the cases both answer alike.
     *
     * @return array<string, array{string, array<string, string>}> method and payload, keyed by operation
     */
    public static function operations(): array
    {
        return [
            'update' => ['PATCH', self::UPDATE],
            'delete' => ['DELETE', self::DELETE],
        ];
    }

    /** @param array<string, string> $payload The request fields. */
    #[DataProvider('operations')]
    public function testAnUnknownSiteIsNotFound(string $method, array $payload): void
    {
        $client = static::createClient();

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString(
            '{"data":{"error_message":"static site not found"}}',
            (string) $client->getResponse()->getContent(),
        );
        self::assertCount(0, self::sentToBuilds());
    }

    /** @param array<string, string> $payload The request fields. */
    #[DataProvider('operations')]
    public function testAPathIdThatIsNotAUuidV7IsNotFound(string $method, array $payload): void
    {
        $client = static::createClient();

        foreach (['not-a-uuid', '4b6c1e2a-9d3f-4a7b-8c5e-2f1d0a9b8c7d'] as $id) {
            $client->jsonRequest($method, '/static-sites/' . $id, ['data' => $payload], self::AUTH);

            self::assertResponseStatusCodeSame(404);
            self::assertJsonStringEqualsJsonString(
                '{"data":{"error_message":"static site not found"}}',
                (string) $client->getResponse()->getContent(),
            );
        }
    }

    /**
     * One operation per site: a second one while the first is pending is refused.
     *
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('operations')]
    public function testASitePendingAnotherOperationIsAConflict(string $method, array $payload): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client, StaticSiteStatus::Pending);

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertConflict($client, 'operation in progress');
    }

    /**
     * A site pending for longer than PENDING_TIMEOUT_SECONDS counts as stuck, so a new operation may replace it.
     *
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('operations')]
    public function testASiteStuckInPendingAcceptsANewOperation(string $method, array $payload): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client, StaticSiteStatus::Pending);
        self::connection()->executeStatement("UPDATE static_site SET updated_at = now() - interval '1 day'");

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertResponseStatusCodeSame(202);
    }

    /**
     * A site whose last operation failed takes a new one.
     *
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('operations')]
    public function testAFailedSiteAcceptsANewOperation(string $method, array $payload): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client, StaticSiteStatus::Failed);

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertResponseStatusCodeSame(202);
    }

    /**
     * Provides an update or a delete missing one required field.
     *
     * @return array<string, array{string, array<string, string>}> method and payload, keyed by the missing field
     */
    public static function incompleteOperations(): array
    {
        $cases = [];
        foreach (['update' => ['PATCH', self::UPDATE], 'delete' => ['DELETE', self::DELETE]] as $name => [$method, $payload]) {
            foreach (array_keys($payload) as $field) {
                $incomplete = $payload;
                unset($incomplete[$field]);
                $cases[$name . ' without ' . $field] = [$method, $incomplete];
            }
        }

        return $cases;
    }

    /** @param array<string, string> $payload The request fields. */
    #[DataProvider('incompleteOperations')]
    public function testAnOperationMissingAFieldIsABadRequest(string $method, array $payload): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest($method, self::SITE_PATH, ['data' => $payload], self::AUTH);

        self::assertResponseStatusCodeSame(400);
        self::assertCount(0, self::sentToBuilds());
    }

    /** A delete builds nothing, so it sends no build_id and leaves the stored one as it is. */
    public function testADeleteMarksTheSitePendingAndSendsNoContent(): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);

        $client->jsonRequest('DELETE', self::SITE_PATH, ['data' => self::DELETE], self::AUTH);

        self::assertResponseStatusCodeSame(202);
        $build = self::onlySentBuild();
        self::assertSame(BuildOperation::Delete, $build->operation);
        self::assertSame('some_collective', $build->slug);
        self::assertNull($build->build_id);
        self::assertNull($build->title);
        self::assertNull($build->content_download_url);

        $site = self::storedSite(self::PAYLOAD['static_site_id']);
        self::assertNotNull($site, 'publish-worker deletes the entry, not publish');
        self::assertSame(StaticSiteStatus::Pending, $site->status);
        self::assertSame(self::PAYLOAD['build_id'], $site->buildId?->toRfc4122());
    }

    /**
     * A failed dispatch puts the site back as it was, so it is not left pending for a job nobody runs.
     *
     * @param array<string, string> $payload The request fields.
     */
    #[DataProvider('operations')]
    public function testAFailedDispatchLeavesTheSiteAsItWas(string $method, array $payload): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new TransportException('connection refused'));
        $controller = new StaticSiteController($bus, new NullLogger(), $entityManager, 600, new StaticSiteRequestValidator('https://cloud.somenextcloud.com'));

        $request = Request::create(
            self::SITE_PATH,
            $method,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['data' => $payload], JSON_THROW_ON_ERROR),
        );
        $id = self::PAYLOAD['static_site_id'];
        $response = $method === 'PATCH' ? $controller->update($request, $id) : $controller->delete($request, $id);

        self::assertSame(503, $response->getStatusCode());
        $row = self::connection()->fetchAssociative('SELECT slug, status, build_id FROM static_site');
        self::assertSame(['slug' => 'some_collective', 'status' => 'published', 'build_id' => self::PAYLOAD['build_id']], $row);
    }

    public function testAnUpdateWithoutATokenIsUnauthorized(): void
    {
        $client = static::createClient();

        $client->jsonRequest('PATCH', self::SITE_PATH, ['data' => self::UPDATE]);

        self::assertResponseStatusCodeSame(401);
    }

    // --- slug check ---------------------------------------------------------

    public function testASlugNoSiteHoldsIsAvailable(): void
    {
        $client = static::createClient();

        $client->jsonRequest('POST', '/static-sites/slug-available', ['data' => ['slug' => 'some_collective']], self::AUTH);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['data' => ['available' => true]], json_decode((string) $client->getResponse()->getContent(), true));
    }

    /**
     * Provides every status a stored site can have.
     *
     * @return array<string, array{StaticSiteStatus}> the status, keyed by its value
     */
    public static function provideStatuses(): array
    {
        $cases = [];
        foreach (StaticSiteStatus::cases() as $status) {
            $cases[$status->value] = [$status];
        }

        return $cases;
    }

    /** A create with the slug would be a 409 whatever the status of the site holding it. */
    #[DataProvider('provideStatuses')]
    public function testASlugAStoredSiteHoldsIsNotAvailable(StaticSiteStatus $status): void
    {
        $client = static::createClient();
        self::givenAStoredSite($client, $status);

        $client->jsonRequest('POST', '/static-sites/slug-available', ['data' => ['slug' => self::PAYLOAD['slug']]], self::AUTH);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['data' => ['available' => false]], json_decode((string) $client->getResponse()->getContent(), true));
    }

    /**
     * Provides slug check payloads without a valid slug.
     *
     * @return array<string, array{array<string, mixed>}> the payload, keyed by what is wrong with it
     */
    public static function provideInvalidSlugChecks(): array
    {
        return [
            'no slug' => [[]],
            'a parent directory' => [['slug' => '../x']],
            'an empty slug' => [['slug' => '']],
            'a number' => [['slug' => 123]],
        ];
    }

    /**
     * An unchecked slug would otherwise be reported as available.
     *
     * @param array<string, mixed> $payload The request fields.
     */
    #[DataProvider('provideInvalidSlugChecks')]
    public function testASlugCheckWithoutAValidSlugIsABadRequest(array $payload): void
    {
        $client = static::createClient();

        $client->jsonRequest('POST', '/static-sites/slug-available', ['data' => $payload], self::AUTH);

        self::assertResponseStatusCodeSame(400);
    }

    public function testASlugCheckWithoutATokenIsUnauthorized(): void
    {
        $client = static::createClient();

        $client->jsonRequest('POST', '/static-sites/slug-available', ['data' => ['slug' => 'some_collective']]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testASlugCheckWithoutTheDatabaseIsAServiceError(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willThrowException(new \RuntimeException('connection refused'));
        $controller = new StaticSiteController($this->createStub(MessageBusInterface::class), new NullLogger(), $entityManager, 600, new StaticSiteRequestValidator('https://cloud.somenextcloud.com'));

        $request = Request::create(
            '/static-sites/slug-available',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['data' => ['slug' => 'some_collective']], JSON_THROW_ON_ERROR),
        );
        $response = $controller->slugAvailable($request);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['data' => ['error_message' => 'could not check slug']], json_decode((string) $response->getContent(), true));
    }
}
