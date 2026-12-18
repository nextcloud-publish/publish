<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Collective;
use App\Entity\StaticSite;
use App\Entity\StaticSiteStatus;
use App\Message\BuildJob;
use App\Message\BuildOperation;
use App\Validation\StaticSiteRequestValidator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Creates, updates and deletes static sites: validates the request, writes the StaticSite and enqueues a BuildJob for publish-worker.
 * Also answers whether a slug is free, so the client can offer one for a create.
 * The entry is committed before the job is dispatched, so publish-worker never looks for an entry that is not there yet.
 * A failed dispatch undoes the write. The security firewall authenticates every request before this controller is resolved.
 *
 * @param MessageBusInterface $messageBus The bus that publishes the BuildJob to the `builds` transport.
 * @param LoggerInterface $logger The app logger.
 * @param EntityManagerInterface $entityManager Stores the StaticSite.
 * @param int $pendingTimeoutSeconds How long a site may stay `pending` before a new operation may replace its current one.
 * @param StaticSiteRequestValidator $validator Checks the request bodies.
 */
final class StaticSiteController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly EntityManagerInterface $entityManager,
        private readonly int $pendingTimeoutSeconds,
        private readonly StaticSiteRequestValidator $validator,
    ) {
    }

    /** The error of the 409 for an id that is already stored. */
    private const SITE_EXISTS = 'static site already exists';

    /** The error of the 409 for a slug another site holds. */
    private const SLUG_TAKEN = 'slug already taken';

    /** The error of the 409 for a site whose last operation is still pending. */
    private const OPERATION_IN_PROGRESS = 'operation in progress';

    /** The error of the 409 for an update whose build_id does not sort after the stored one. */
    private const BUILD_NOT_NEWER = 'build_id not newer';

    /** The error of the 409 for an update or delete naming another collective than the stored one. */
    private const COLLECTIVE_MISMATCH = 'collective does not match';

    // --- routes -------------------------------------------------------------

    /**
     * Creates a static site and enqueues its first build, answering 202 once the broker confirms it.
     * Answers 401 for a missing or wrong token, 400 for an invalid payload, 409 when the id or the slug is
     * already stored, and 503 when the build could not be enqueued. Only a 202 leaves an entry behind.
     *
     * @param Request $request The POST /static-sites request.
     * @return Response an empty 202, or the error
     */
    #[Route('/static-sites', name: 'static_site_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        try {
            $fields = $this->validator->validateCreate($this->validator->payload($request));
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Build request rejected', ['reason' => $e->getMessage()]);
            return new JsonResponse(['data' => ['error_message' => $e->getMessage()]], Response::HTTP_BAD_REQUEST);
        }

        $logContext = self::logContext(BuildOperation::Create, $fields['static_site_id'], $fields['build_id'], $fields['slug']);

        $siteId = Uuid::fromString($fields['static_site_id']);
        if ($this->entityManager->find(StaticSite::class, $siteId) !== null) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::SITE_EXISTS]);
            return new JsonResponse(['data' => ['error_message' => self::SITE_EXISTS]], Response::HTTP_CONFLICT);
        }

        if ($this->entityManager->getRepository(StaticSite::class)->findOneBy(['slug' => $fields['slug']]) !== null) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::SLUG_TAKEN]);
            return new JsonResponse(['data' => ['error_message' => self::SLUG_TAKEN]], Response::HTTP_CONFLICT);
        }

        $build = new BuildJob(
            build_id: $fields['build_id'],
            static_site_id: $fields['static_site_id'],
            operation: BuildOperation::Create,
            slug: $fields['slug'],
            callback_status_url: $fields['callback_status_url'],
            created_at: self::now(),
            title: $fields['title'],
            content_download_url: $fields['content_download_url'],
            // Unchecked: ssg-library validates it, and an invalid value ends the build as failed.
            render_options: $fields['render_options'],
        );

        $collective = $this->entityManager->find(Collective::class, [
            'nextcloudInstanceId' => $fields['nextcloud_instance_id'],
            'collectiveId' => $fields['collective_id'],
        ]);
        if ($collective === null) {
            // The collective's first site stores it. A failed dispatch leaves it stored, holding no site;
            // a parallel create of the same new collective fails at its primary key in enqueue() with 503.
            $collective = new Collective($fields['nextcloud_instance_id'], $fields['collective_id']);
            $this->entityManager->persist($collective);
        }

        $site = new StaticSite($siteId, $fields['slug'], StaticSiteStatus::Pending, $collective, Uuid::fromString($fields['build_id']));
        $this->entityManager->persist($site);

        return $this->enqueue($build, $site, $logContext);
    }

    /**
     * Rebuilds a stored site from new content under its slug, answering 202 once the broker confirms it.
     * Answers 404 for an unknown id, 409 when the collective is not the site's, while the site's last operation
     * is pending, or when the build_id is not newer than the stored one, and otherwise as create().
     *
     * @param Request $request The PATCH /static-sites/{id} request.
     * @param string $id The site's static_site_id.
     * @return Response an empty 202, or the error
     */
    #[Route('/static-sites/{id}', name: 'static_site_update', methods: ['PATCH'])]
    public function update(Request $request, string $id): Response
    {
        try {
            $fields = $this->validator->validateUpdate($this->validator->payload($request));
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Build request rejected', ['reason' => $e->getMessage()]);
            return new JsonResponse(['data' => ['error_message' => $e->getMessage()]], Response::HTTP_BAD_REQUEST);
        }

        $logContext = self::logContext(BuildOperation::Update, $id, $fields['build_id']);

        // The route takes any id, so a malformed one gets the same 404 as an unknown one.
        if (preg_match('{^' . Requirement::UUID_V7 . '$}', $id) !== 1) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => 'static site not found']);
            return new JsonResponse(['data' => ['error_message' => 'static site not found']], Response::HTTP_NOT_FOUND);
        }

        $site = $this->entityManager->find(StaticSite::class, Uuid::fromString($id));
        if ($site === null) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => 'static site not found']);
            return new JsonResponse(['data' => ['error_message' => 'static site not found']], Response::HTTP_NOT_FOUND);
        }

        $logContext['slug'] = $site->slug;

        // A site never moves to another collective; both ids together identify it.
        if ($site->collective->nextcloudInstanceId !== $fields['nextcloud_instance_id']
            || $site->collective->collectiveId !== $fields['collective_id']) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::COLLECTIVE_MISMATCH]);
            return new JsonResponse(['data' => ['error_message' => self::COLLECTIVE_MISMATCH]], Response::HTTP_CONFLICT);
        }

        // UUIDv7 sorts by creation time, so a build_id that is not greater is a stale or repeated request.
        if ($site->buildId !== null && Uuid::fromString($fields['build_id'])->compare($site->buildId) <= 0) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::BUILD_NOT_NEWER]);
            return new JsonResponse(['data' => ['error_message' => self::BUILD_NOT_NEWER]], Response::HTTP_CONFLICT);
        }

        if ($site->isBusy(new \DateTimeImmutable(), $this->pendingTimeoutSeconds)) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::OPERATION_IN_PROGRESS]);
            return new JsonResponse(['data' => ['error_message' => self::OPERATION_IN_PROGRESS]], Response::HTTP_CONFLICT);
        }

        $build = new BuildJob(
            build_id: $fields['build_id'],
            static_site_id: $id,
            operation: BuildOperation::Update,
            slug: $site->slug,
            callback_status_url: $fields['callback_status_url'],
            created_at: self::now(),
            title: $fields['title'],
            content_download_url: $fields['content_download_url'],
            render_options: $fields['render_options'],
        );

        $site->startOperation(Uuid::fromString($fields['build_id']));

        return $this->enqueue($build, $site, $logContext);
    }

    /**
     * Removes a stored site through publish-worker, which deletes the entry once the files are gone, answering 202
     * once the broker confirms it. Answers 404 for an unknown id, 409 when the collective is not the site's or
     * while the site's last operation is pending, and otherwise as create().
     *
     * @param Request $request The DELETE /static-sites/{id} request.
     * @param string $id The site's static_site_id.
     * @return Response an empty 202, or the error
     */
    #[Route('/static-sites/{id}', name: 'static_site_delete', methods: ['DELETE'])]
    public function delete(Request $request, string $id): Response
    {
        try {
            $fields = $this->validator->validateDelete($this->validator->payload($request));
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Build request rejected', ['reason' => $e->getMessage()]);
            return new JsonResponse(['data' => ['error_message' => $e->getMessage()]], Response::HTTP_BAD_REQUEST);
        }

        $logContext = self::logContext(BuildOperation::Delete, $id);

        // The route takes any id, so a malformed one gets the same 404 as an unknown one.
        if (preg_match('{^' . Requirement::UUID_V7 . '$}', $id) !== 1) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => 'static site not found']);
            return new JsonResponse(['data' => ['error_message' => 'static site not found']], Response::HTTP_NOT_FOUND);
        }

        $site = $this->entityManager->find(StaticSite::class, Uuid::fromString($id));
        if ($site === null) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => 'static site not found']);
            return new JsonResponse(['data' => ['error_message' => 'static site not found']], Response::HTTP_NOT_FOUND);
        }

        $logContext['slug'] = $site->slug;

        // As for an update: only the site's own collective may remove it.
        if ($site->collective->nextcloudInstanceId !== $fields['nextcloud_instance_id']
            || $site->collective->collectiveId !== $fields['collective_id']) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::COLLECTIVE_MISMATCH]);
            return new JsonResponse(['data' => ['error_message' => self::COLLECTIVE_MISMATCH]], Response::HTTP_CONFLICT);
        }

        if ($site->isBusy(new \DateTimeImmutable(), $this->pendingTimeoutSeconds)) {
            $this->logger->warning('Build request rejected', $logContext + ['reason' => self::OPERATION_IN_PROGRESS]);
            return new JsonResponse(['data' => ['error_message' => self::OPERATION_IN_PROGRESS]], Response::HTTP_CONFLICT);
        }

        $build = new BuildJob(
            build_id: null,
            static_site_id: $id,
            operation: BuildOperation::Delete,
            slug: $site->slug,
            callback_status_url: $fields['callback_status_url'],
            created_at: self::now(),
        );

        $site->startOperation();

        return $this->enqueue($build, $site, $logContext);
    }

    /**
     * Answers whether no stored site holds a slug, whatever that site's status.
     * The answer can be outdated by the time of a create, which then answers 409.
     * Answers 400 for an invalid slug and 503 when the database cannot be reached.
     *
     * @param Request $request The POST /static-sites/slug-available request.
     * @return JsonResponse `{"data": {"available": bool}}`, or the error
     */
    #[Route('/static-sites/slug-available', name: 'static_site_slug_available', methods: ['POST'])]
    public function slugAvailable(Request $request): JsonResponse
    {
        try {
            $slug = $this->validator->validateSlugCheck($this->validator->payload($request));
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Slug check rejected', ['reason' => $e->getMessage()]);
            return new JsonResponse(['data' => ['error_message' => $e->getMessage()]], Response::HTTP_BAD_REQUEST);
        }

        try {
            $site = $this->entityManager->getRepository(StaticSite::class)->findOneBy(['slug' => $slug]);
        } catch (\Throwable $e) {
            $this->logger->error('Could not check slug', ['slug' => $slug, 'exception' => $e]);
            return new JsonResponse(['data' => ['error_message' => 'could not check slug']], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse(['data' => ['available' => $site === null]]);
    }

    // --- enqueueing --------------------------------------------------------

    /**
     * Commits the pending write, then dispatches $build, answering 202 once the broker confirms it.
     * Answers 503 when the commit or the dispatch fails.
     * The callers check the id and the slug beforehand, so a unique constraint or primary key only fails for a parallel request, also with 503.
     * After a failed dispatch the write is reverted, so a 503 leaves the entry as it was before the request:
     * a create removes $site, an update or delete undoes its startOperation().
     *
     * @param BuildJob $build The job to dispatch.
     * @param StaticSite $site The managed site $build was written to.
     * @param array<string, string> $logContext The ids of the request.
     * @return Response an empty 202, or the error
     */
    private function enqueue(BuildJob $build, StaticSite $site, array $logContext): Response
    {
        try {
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $this->logger->error('Could not enqueue build', $logContext + ['exception' => $e]);
            return new JsonResponse(['data' => ['error_message' => 'could not enqueue build']], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            // Blocks until the broker confirms the publish (confirm_timeout in config/packages/messenger.yaml).
            $this->messageBus->dispatch($build);
        } catch (\Throwable $e) {
            // Broader than Messenger's TransportException on purpose: an unset AMQP_DSN or a
            // serialization failure must not produce a 202 either.
            try {
                match ($build->operation) {
                    BuildOperation::Create => $this->entityManager->remove($site),
                    BuildOperation::Update, BuildOperation::Delete => $site->undoOperation(),
                };
                $this->entityManager->flush();
            } catch (\Throwable $undoError) {
                $this->logger->error('Could not undo the static_site entry', $logContext + ['exception' => $undoError]);
            }

            $this->logger->error('Could not enqueue build', $logContext + ['exception' => $e]);
            return new JsonResponse(['data' => ['error_message' => 'could not enqueue build']], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $this->logger->info('Build enqueued', $logContext);
        return new Response(null, Response::HTTP_ACCEPTED);
    }

    // --- helpers ------------------------------------------------------------

    /**
     * Returns the ids of a request for the log, leaving out those that are null; the URLs would repeat them.
     *
     * @param BuildOperation $operation The operation of the request.
     * @param string $staticSiteId The site's static_site_id.
     * @param ?string $buildId The request's build_id.
     * @param ?string $slug The site's slug.
     * @return array<string, string> build_id, static_site_id, operation and slug
     */
    private static function logContext(BuildOperation $operation, string $staticSiteId, ?string $buildId = null, ?string $slug = null): array
    {
        return array_filter([
            'build_id' => $buildId,
            'static_site_id' => $staticSiteId,
            'operation' => $operation->value,
            'slug' => $slug,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * Returns the current time for BuildJob's created_at.
     *
     * @return string the time in ATOM format
     */
    private static function now(): string
    {
        return (new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM);
    }
}
