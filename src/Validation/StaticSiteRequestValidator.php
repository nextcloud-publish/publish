<?php

declare(strict_types=1);

namespace App\Validation;

use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Validates the request bodies of the static-site endpoints.
 * Every public method except the constructor throws \InvalidArgumentException carrying the error message of the 400.
 *
 * ALLOWED_NEXTCLOUD_ORIGINS: the origins (http or https, host, optional port, no path) content_download_url and
 * callback_status_url may point to, separated by `,`, whitespace or `;`, or `ALL` for any.
 * An empty value, or one with an entry that is not such an origin, cannot be constructed, like an unset one:
 * the container builds this before any controller runs, so every request that needs it fails with a 500,
 * and a misconfigured deployment is closed and loud.
 *
 * @param string $allowedNextcloudOrigins The value of ALLOWED_NEXTCLOUD_ORIGINS.
 * @throws \InvalidArgumentException if $allowedNextcloudOrigins is empty or has an entry that is not an origin
 */
final class StaticSiteRequestValidator
{
    /** @var ?list<string> the allowed origins as `scheme://host:port`, null for `ALL` */
    private readonly ?array $allowedOrigins;

    public function __construct(string $allowedNextcloudOrigins)
    {
        $this->allowedOrigins = self::parseAllowedOrigins($allowedNextcloudOrigins);
    }

    /**
     * Allow-list for slug, which publish-worker uses as a directory name without checking it again.
     * Dots are excluded, so `..` cannot pass. static_site_id, also a directory name, must be a UUIDv7 instead.
     */
    private const SAFE_ID = '/^[A-Za-z0-9_-]{1,128}$/';

    /** Rendered into every page's header; escaped downstream, but not unbounded. */
    private const MAX_TITLE_LENGTH = 200;

    /** The longest nextcloud_instance_id, as long as Collective's column; Nextcloud's instanceid is `oc` and 10 random characters. */
    public const MAX_NEXTCLOUD_INSTANCE_ID_LENGTH = 64;

    /** The longest collective_id, as long as Collective's column; an integer id, or one joined with the collective's name. */
    public const MAX_COLLECTIVE_ID_LENGTH = 255;

    /** The ALLOWED_NEXTCLOUD_ORIGINS value that allows any URL. */
    private const ALL = 'ALL';

    /** The schemes accepted for content_download_url and callback_status_url, with the port a URL without one connects to. */
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /**
     * Returns the fields under `data` in the body of $request; anything outside it is ignored.
     *
     * @param Request $request The request.
     * @return array<mixed> the decoded fields
     * @throws \InvalidArgumentException if the body is not valid JSON or has no `data` object
     */
    public function payload(Request $request): array
    {
        // The firewall answers an unauthenticated request with a 401 on kernel.request, so
        // toArray() is never reached without a valid token.
        try {
            $payload = $request->toArray()['data'] ?? null;
        } catch (JsonException) {
            throw new \InvalidArgumentException('body is not valid JSON');
        }

        if (!\is_array($payload)) {
            throw new \InvalidArgumentException('data must be an object');
        }

        return $payload;
    }

    /**
     * Returns the fields of a create, title trimmed, both UUIDs in lower-case canonical form and collective_id as a string.
     * Every value must be a string, collective_id also an integer: anything else would reach a `string` type as a TypeError instead of a 400.
     *
     * @param array<mixed> $payload The decoded fields.
     * @return array{static_site_id: string, build_id: string, slug: string, nextcloud_instance_id: string, collective_id: string, title: string, content_download_url: string, callback_status_url: string, render_options: mixed} the checked fields
     * @throws \InvalidArgumentException with the error message for the 400 when $payload is invalid
     */
    public function validateCreate(array $payload): array
    {
        $this->requireFields($payload, ['static_site_id', 'build_id', 'slug', 'nextcloud_instance_id', 'collective_id', 'title', 'content_download_url', 'callback_status_url']);

        return [
            'static_site_id' => $this->validateUuidV7($payload['static_site_id'], 'static_site_id'),
            'build_id' => $this->validateUuidV7($payload['build_id'], 'build_id'),
            'slug' => $this->validateSafeId($payload['slug'], 'slug'),
            'nextcloud_instance_id' => $this->validateNextcloudInstanceId($payload['nextcloud_instance_id']),
            'collective_id' => $this->validateCollectiveId($payload['collective_id']),
            'content_download_url' => $this->validateUrl($payload['content_download_url'], 'content_download_url'),
            'callback_status_url' => $this->validateUrl($payload['callback_status_url'], 'callback_status_url'),
            'title' => $this->validateTitle($payload['title']),
            'render_options' => $payload['render_options'] ?? null,
        ];
    }

    /**
     * Returns the fields of an update.
     *
     * @param array<mixed> $payload The decoded fields.
     * @return array{build_id: string, nextcloud_instance_id: string, collective_id: string, title: string, content_download_url: string, callback_status_url: string, render_options: mixed} the checked fields
     * @throws \InvalidArgumentException with the error message for the 400 when $payload is invalid
     */
    public function validateUpdate(array $payload): array
    {
        $this->requireFields($payload, ['build_id', 'nextcloud_instance_id', 'collective_id', 'title', 'content_download_url', 'callback_status_url']);

        return [
            'build_id' => $this->validateUuidV7($payload['build_id'], 'build_id'),
            'nextcloud_instance_id' => $this->validateNextcloudInstanceId($payload['nextcloud_instance_id']),
            'collective_id' => $this->validateCollectiveId($payload['collective_id']),
            'content_download_url' => $this->validateUrl($payload['content_download_url'], 'content_download_url'),
            'callback_status_url' => $this->validateUrl($payload['callback_status_url'], 'callback_status_url'),
            'title' => $this->validateTitle($payload['title']),
            'render_options' => $payload['render_options'] ?? null,
        ];
    }

    /**
     * Returns the fields of a delete.
     *
     * @param array<mixed> $payload The decoded fields.
     * @return array{nextcloud_instance_id: string, collective_id: string, callback_status_url: string} the checked fields
     * @throws \InvalidArgumentException with the error message for the 400 when $payload is invalid
     */
    public function validateDelete(array $payload): array
    {
        $this->requireFields($payload, ['nextcloud_instance_id', 'collective_id', 'callback_status_url']);

        return [
            'nextcloud_instance_id' => $this->validateNextcloudInstanceId($payload['nextcloud_instance_id']),
            'collective_id' => $this->validateCollectiveId($payload['collective_id']),
            'callback_status_url' => $this->validateUrl($payload['callback_status_url'], 'callback_status_url'),
        ];
    }

    /**
     * Returns the slug of a slug-availability check.
     *
     * @param array<mixed> $payload The decoded fields.
     * @return string the slug
     * @throws \InvalidArgumentException with the error message for the 400 when $payload is invalid
     */
    public function validateSlugCheck(array $payload): string
    {
        $this->requireFields($payload, ['slug']);

        return $this->validateSafeId($payload['slug'], 'slug');
    }

    /**
     * Checks that every field in $fields is set in $payload.
     *
     * @param array<mixed> $payload The decoded fields.
     * @param list<string> $fields The required field names.
     * @return void
     * @throws \InvalidArgumentException if one is missing
     */
    private function requireFields(array $payload, array $fields): void
    {
        foreach ($fields as $field) {
            if (!isset($payload[$field])) {
                throw new \InvalidArgumentException('missing required fields');
            }
        }
    }

    /**
     * Returns $value when it is a string matching SAFE_ID.
     *
     * @param mixed $value The value to check.
     * @param string $field The field name for the error message.
     * @return string $value
     * @throws \InvalidArgumentException if $value is not a safe id
     */
    private function validateSafeId(mixed $value, string $field): string
    {
        if (!\is_string($value) || preg_match(self::SAFE_ID, $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s must match [A-Za-z0-9_-]{1,128}', $field));
        }

        return $value;
    }

    /**
     * Returns $value in lower-case canonical form when it is a version 7 UUID string.
     * The client generates both ids as UUIDv7, which sort by creation time.
     * static_site_id is the primary key and both are directory names in publish-worker, so one id must not arrive in two spellings.
     *
     * @param mixed $value The value to check.
     * @param string $field The field name for the error message.
     * @return string the UUID, lower case
     * @throws \InvalidArgumentException if $value is not a version 7 UUID
     */
    private function validateUuidV7(mixed $value, string $field): string
    {
        if (!\is_string($value) || !Uuid::isValid($value) || !Uuid::fromString($value) instanceof UuidV7) {
            throw new \InvalidArgumentException(sprintf('%s must be a UUIDv7', $field));
        }

        return Uuid::fromString($value)->toRfc4122();
    }

    /**
     * Returns $value when it is a string of 1 to MAX_NEXTCLOUD_INSTANCE_ID_LENGTH characters.
     * The id is stored and compared, never used as a path, so any characters pass.
     *
     * @param mixed $value The value to check.
     * @return string $value
     * @throws \InvalidArgumentException if $value is not such a string
     */
    private function validateNextcloudInstanceId(mixed $value): string
    {
        if (!\is_string($value) || $value === '' || mb_strlen($value) > self::MAX_NEXTCLOUD_INSTANCE_ID_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'nextcloud_instance_id must be a non-empty string of at most %d characters',
                self::MAX_NEXTCLOUD_INSTANCE_ID_LENGTH,
            ));
        }

        return $value;
    }

    /**
     * Returns $value as a string when it is an integer or a string of 1 to MAX_COLLECTIVE_ID_LENGTH characters.
     * Collectives may send its integer id as a JSON number; it is stored as its decimal string, so `42` and `"42"` are one collective.
     * The id is stored and compared, never used as a path, so any characters pass.
     *
     * @param mixed $value The value to check.
     * @return string $value as a string
     * @throws \InvalidArgumentException if $value is neither
     */
    private function validateCollectiveId(mixed $value): string
    {
        if (\is_int($value)) {
            return (string) $value;
        }

        if (!\is_string($value) || $value === '' || mb_strlen($value) > self::MAX_COLLECTIVE_ID_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'collective_id must be an integer or a non-empty string of at most %d characters',
                self::MAX_COLLECTIVE_ID_LENGTH,
            ));
        }

        return $value;
    }

    /**
     * Returns $value when it is an http or https URL with a host on an origin of ALLOWED_NEXTCLOUD_ORIGINS:
     * any for `ALL`, otherwise one whose scheme, host and port equal an entry's.
     * publish-worker's HTTP client also takes the host from parse_url(), so a host hidden in the userinfo, path, query or fragment
     * is not taken for the one it connects to.
     *
     * @param mixed $value The value to check.
     * @param string $field The field name for the error message.
     * @return string $value
     * @throws \InvalidArgumentException if $value is not such a URL, or its origin is not allowed
     */
    private function validateUrl(mixed $value, string $field): string
    {
        $origin = \is_string($value) ? self::normalizeOrigin($value) : null;
        if ($origin === null) {
            throw new \InvalidArgumentException(sprintf('%s must be an http or https URL with a host', $field));
        }

        if ($this->allowedOrigins !== null && !\in_array($origin, $this->allowedOrigins, true)) {
            throw new \InvalidArgumentException(sprintf('%s origin not allowed', $field));
        }

        return $value;
    }

    /**
     * Returns the origins of ALLOWED_NEXTCLOUD_ORIGINS.
     *
     * @param string $value The value of ALLOWED_NEXTCLOUD_ORIGINS.
     * @return ?list<string> the origins as `scheme://host:port`, null for `ALL`
     * @throws \InvalidArgumentException if $value is empty or has an entry that is not an origin
     */
    private static function parseAllowedOrigins(string $value): ?array
    {
        $entries = preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($entries === false || $entries === []) {
            throw new \InvalidArgumentException('ALLOWED_NEXTCLOUD_ORIGINS is empty');
        }

        if ($entries === [self::ALL]) {
            return null;
        }

        $origins = [];
        foreach ($entries as $entry) {
            // An entry must be a bare origin: no userinfo, query, fragment or path beyond `/`.
            $parts = parse_url($entry);
            $origin = self::normalizeOrigin($entry);
            $onlyOrigin = \is_array($parts)
                && array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) === []
                && \in_array($parts['path'] ?? '', ['', '/'], true);

            if ($origin === null || !$onlyOrigin) {
                throw new \InvalidArgumentException(sprintf('ALLOWED_NEXTCLOUD_ORIGINS entry is not an origin: %s', $entry));
            }

            $origins[] = $origin;
        }

        return $origins;
    }

    /**
     * Normalises $url to its origin `scheme://host:port`: scheme and host in lower case, the scheme's port for none, path, query and fragment dropped.
     * Used for both the ALLOWED_NEXTCLOUD_ORIGINS entries and the request URLs, so both sides are compared in one form.
     *
     * @param string $url The URL.
     * @return ?string the origin, or null when $url is not http or https with a host
     */
    private static function normalizeOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = \is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = \is_array($parts) ? strtolower($parts['host'] ?? '') : '';
        if (!isset(self::DEFAULT_PORTS[$scheme]) || $host === '') {
            return null;
        }

        return sprintf('%s://%s:%d', $scheme, $host, $parts['port'] ?? self::DEFAULT_PORTS[$scheme]);
    }

    /**
     * Returns $value trimmed when it is a string of 1 to MAX_TITLE_LENGTH characters after trimming.
     *
     * @param mixed $value The value to check.
     * @return string the trimmed title
     * @throws \InvalidArgumentException if $value is not such a string
     */
    private function validateTitle(mixed $value): string
    {
        $title = \is_string($value) ? trim($value) : '';
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            throw new \InvalidArgumentException(
                sprintf('title must be a non-empty string of at most %d characters', self::MAX_TITLE_LENGTH)
            );
        }

        return $title;
    }
}
