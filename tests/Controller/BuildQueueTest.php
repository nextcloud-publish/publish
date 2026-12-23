<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\StaticSiteController;
use App\Entity\StaticSite;
use App\Message\BuildJob;
use App\Tests\ResetsStaticSites;
use App\Validation\StaticSiteRequestValidator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Covers App\Controller\StaticSiteController with the Postgres queue of config/packages/messenger.yaml.
 * The test kernel replaces that transport with in-memory://, so this builds it from the file.
 */
final class BuildQueueTest extends KernelTestCase
{
    use ResetsStaticSites;

    private const PAYLOAD = [
        'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
        'nextcloud_instance_id' => 'ocabcdef1234',
        'collective_id' => 42,
        'slug' => 'some_collective',
        'title' => 'Some Collective',
        'content_download_url' => 'https://cloud.example.com/content',
        'callback_status_url' => 'https://cloud.example.com/status',
    ];

    /**
     * Builds the `builds` transport as every environment but test configures it.
     *
     * @return TransportInterface the transport, on the test database
     */
    private static function transport(): TransportInterface
    {
        /** @var array{framework: array{messenger: array{transports: array{builds: array{dsn: string, serializer: string, options: array<string, mixed>}}}}} $config */
        $config = Yaml::parseFile(\dirname(__DIR__, 2) . '/config/packages/messenger.yaml');
        $builds = $config['framework']['messenger']['transports']['builds'];

        /** @var TransportFactoryInterface<TransportInterface> $factory */
        $factory = static::getContainer()->get('messenger.transport_factory');
        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get($builds['serializer']);

        return $factory->createTransport($builds['dsn'], $builds['options'], $serializer);
    }

    /**
     * Sends a create to a controller whose bus sends to $transport.
     *
     * @param TransportInterface $transport The queue.
     * @param ?\Closure(): void $afterSend Runs in the same transaction, after the build is queued.
     * @return Response the controller's answer
     */
    private function create(TransportInterface $transport, ?\Closure $afterSend = null): Response
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use ($transport, $afterSend): Envelope {
            $envelope = $transport->send(new Envelope($message));
            $afterSend?->__invoke();

            return $envelope;
        });

        $controller = new StaticSiteController(
            $bus,
            new NullLogger(),
            static::getContainer()->get(EntityManagerInterface::class),
            600,
            new StaticSiteRequestValidator('https://cloud.example.com'),
        );

        return $controller->create(Request::create('/static-sites', 'POST', content: json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR)));
    }

    /**
     * Counts the entries of a table.
     *
     * @param 'static_site'|'messenger_messages' $table The table.
     * @return int number of entries
     */
    private static function countEntries(string $table): int
    {
        return \count(static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT id FROM ' . $table));
    }

    public function testACreateQueuesItsBuildAsJson(): void
    {
        self::assertSame(202, $this->create(self::transport())->getStatusCode());

        $row = static::getContainer()->get(Connection::class)->fetchAssociative('SELECT queue_name, body FROM messenger_messages');
        self::assertIsArray($row);
        self::assertIsString($row['body']);
        self::assertSame('builds', $row['queue_name']);
        $body = json_decode($row['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(self::PAYLOAD['build_id'], $body['build_id']);
        self::assertSame(1, self::countEntries('static_site'));
    }

    public function testAQueuedBuildIsReceivedOnceAndRemovedByTheAck(): void
    {
        $transport = self::transport();
        $this->create($transport);

        $received = [...$transport->get()];
        self::assertCount(1, $received);
        self::assertInstanceOf(BuildJob::class, $received[0]->getMessage());
        self::assertCount(0, [...$transport->get()], 'a claimed build must not be handed out again');

        $transport->ack($received[0]);
        self::assertSame(0, self::countEntries('messenger_messages'));
    }

    /** The other request commits after the controller's slug check, so only the unique constraint can refuse this one. */
    public function testASlugTakenByAParallelRequestQueuesNoBuild(): void
    {
        $otherId = '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c71';
        $parallelRequest = new class ($otherId) {
            public function __construct(private readonly string $siteId)
            {
            }

            /** Runs when the controller persists its site, which is after the check and before the transaction. */
            public function prePersist(PrePersistEventArgs $event): void
            {
                if (!$event->getObject() instanceof StaticSite) {
                    return;
                }

                $connection = $event->getObjectManager()->getConnection();
                $connection->executeStatement("INSERT INTO collective VALUES ('other', '1')");
                $connection->executeStatement(
                    "INSERT INTO static_site (id, slug, status, updated_at, nextcloud_instance_id, collective_id)
                     VALUES (?, 'some_collective', 'pending', now(), 'other', '1')",
                    [$this->siteId],
                );
            }
        };
        static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener(Events::prePersist, $parallelRequest);

        self::assertSame(503, $this->create(self::transport())->getStatusCode());
        self::assertSame([$otherId], static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT id FROM static_site'));
        self::assertSame(0, self::countEntries('messenger_messages'));
    }

    /** The dispatch fails after both entries are written, so only the rollback can remove them. */
    public function testAFailureBeforeTheCommitLeavesNoSiteAndNoQueuedBuild(): void
    {
        $written = [];
        $fail = static function () use (&$written): void {
            $written = [self::countEntries('static_site'), self::countEntries('messenger_messages')];

            throw new \RuntimeException('connection lost');
        };

        self::assertSame(503, $this->create(self::transport(), $fail)->getStatusCode());
        self::assertSame([1, 1], $written);
        self::assertSame(0, self::countEntries('static_site'));
        self::assertSame(0, self::countEntries('messenger_messages'));
    }
}
