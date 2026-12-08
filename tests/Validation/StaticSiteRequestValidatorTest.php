<?php

declare(strict_types=1);

namespace App\Tests\Validation;

use App\Validation\StaticSiteRequestValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the ALLOWED_NEXTCLOUD_ORIGINS part of App\Validation\StaticSiteRequestValidator: which values are usable,
 * and which URLs they allow, checked through validateDelete()'s callback_status_url.
 * Also covers nextcloud_instance_id and collective_id of a create, an update and a delete.
 * StaticSiteControllerTest checks the URL bypasses through the kernel, AllowedNextcloudOriginsConfigTest
 * what a misconfigured deployment answers.
 */
final class StaticSiteRequestValidatorTest extends TestCase
{
    /**
     * Returns whether $validator accepts $url as callback_status_url.
     * Only the origin check may refuse it: a URL that is not http or https with a host fails the test.
     *
     * @param StaticSiteRequestValidator $validator The validator.
     * @param string $url The URL.
     * @return bool true when accepted, false when its origin is not allowed
     */
    private static function allows(StaticSiteRequestValidator $validator, string $url): bool
    {
        try {
            $validator->validateDelete([...self::DELETE, 'callback_status_url' => $url]);
        } catch (\InvalidArgumentException $e) {
            self::assertSame('callback_status_url origin not allowed', $e->getMessage(), $url);
            return false;
        }

        return true;
    }

    /** The example of the spec. */
    private const ORIGINS = 'http://192.168.0.123:8080,https://cloud1.com,https://cloud2.de:8443';

    /**
     * Provides values that are empty or have an entry that is not an origin, with the reason they give.
     *
     * @return array<string, array{string, string}> the value and the reason, keyed by case name
     */
    public static function provideUnusableValues(): array
    {
        $notAnOrigin = 'ALLOWED_NEXTCLOUD_ORIGINS entry is not an origin: ';

        return [
            'empty' => ['', 'ALLOWED_NEXTCLOUD_ORIGINS is empty'],
            'only whitespace' => ["  \t\n ", 'ALLOWED_NEXTCLOUD_ORIGINS is empty'],
            'only separators' => [' ,; ,', 'ALLOWED_NEXTCLOUD_ORIGINS is empty'],
            'a host without scheme' => ['cloud1.com', $notAnOrigin . 'cloud1.com'],
            'a host without scheme among origins' => ['https://cloud1.com,cloud2.de', $notAnOrigin . 'cloud2.de'],
            'a host and port without scheme' => ['cloud1.com:8443', $notAnOrigin . 'cloud1.com:8443'],
            'another scheme' => ['ftp://cloud1.com', $notAnOrigin . 'ftp://cloud1.com'],
            'a scheme without host' => ['https://', $notAnOrigin . 'https://'],
            'a path' => ['https://cloud1.com/apps/collectives', $notAnOrigin . 'https://cloud1.com/apps/collectives'],
            'a query' => ['https://cloud1.com/?x=1', $notAnOrigin . 'https://cloud1.com/?x=1'],
            'a fragment' => ['https://cloud1.com/#x', $notAnOrigin . 'https://cloud1.com/#x'],
            'credentials' => ['https://user:secret@cloud1.com', $notAnOrigin . 'https://user:secret@cloud1.com'],
            'ALL together with an origin' => ['ALL,https://cloud1.com', $notAnOrigin . 'ALL'],
            'ALL in lower case' => ['all', $notAnOrigin . 'all'],
        ];
    }

    /** Misconfigured is closed and loud: the service cannot be constructed, so every request that needs it fails. */
    #[DataProvider('provideUnusableValues')]
    public function testAnUnusableValueCannotBeConstructed(string $value, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        new StaticSiteRequestValidator($value);
    }

    /**
     * Provides URLs on an origin of ORIGINS.
     *
     * @return array<string, array{string}> the URL, keyed by case name
     */
    public static function provideAllowedUrls(): array
    {
        return [
            'http with a port on an IPv4 address' => ['http://192.168.0.123:8080/apps/collectives/content.tar.gz'],
            'https without port' => ['https://cloud1.com/apps/collectives/content.tar.gz'],
            'https with its default port' => ['https://cloud1.com:443/apps/collectives/content.tar.gz'],
            'https with a listed port' => ['https://cloud2.de:8443/status'],
            'upper case' => ['HTTPS://Cloud1.COM/content.tar.gz'],
            'a query and fragment' => ['https://cloud1.com/status?x=1#y'],
        ];
    }

    #[DataProvider('provideAllowedUrls')]
    public function testAUrlOnAListedOriginIsAllowed(string $url): void
    {
        self::assertTrue(self::allows(new StaticSiteRequestValidator(self::ORIGINS), $url));
    }

    /**
     * Provides URLs whose scheme, host or port differ from every origin of ORIGINS.
     *
     * @return array<string, array{string}> the URL, keyed by case name
     */
    public static function provideRefusedUrls(): array
    {
        return [
            'http to an https origin' => ['http://cloud1.com/content.tar.gz'],
            'https to an http origin' => ['https://192.168.0.123:8080/content.tar.gz'],
            'the default port of an origin with a port' => ['https://cloud2.de/content.tar.gz'],
            'another port' => ['https://cloud1.com:8443/content.tar.gz'],
            'an origin port on another origin' => ['http://192.168.0.123/content.tar.gz'],
            'another host' => ['https://evil.example/content.tar.gz'],
            'a subdomain' => ['https://sub.cloud1.com/content.tar.gz'],
            'the parent domain' => ['https://cloud2.de.evil.example:8443/content.tar.gz'],
            'an origin as the userinfo' => ['https://cloud1.com@evil.example/content.tar.gz'],
            'another address in the LAN' => ['http://192.168.0.124:8080/content.tar.gz'],
        ];
    }

    #[DataProvider('provideRefusedUrls')]
    public function testAUrlOffEveryOriginIsRefused(string $url): void
    {
        self::assertFalse(self::allows(new StaticSiteRequestValidator(self::ORIGINS), $url));
    }

    /**
     * Provides values that allow https://cloud1.com, with every separator and spelling.
     *
     * @return array<string, array{string}> the value, keyed by case name
     */
    public static function provideValuesAllowingCloud1(): array
    {
        return [
            'alone' => ['https://cloud1.com'],
            'with a trailing slash' => ['https://cloud1.com/'],
            'with its default port' => ['https://cloud1.com:443'],
            'in upper case' => ['HTTPS://CLOUD1.COM'],
            'after a comma' => ['https://cloud2.de,https://cloud1.com'],
            'after a comma and a space' => ['https://cloud2.de, https://cloud1.com'],
            'after a trailing comma' => ['https://cloud1.com,'],
            'after a newline' => ["https://cloud2.de\nhttps://cloud1.com"],
            'after a semicolon' => ['https://cloud2.de;https://cloud1.com'],
        ];
    }

    #[DataProvider('provideValuesAllowingCloud1')]
    public function testEveryWayToWriteAnOriginIsTheSame(string $value): void
    {
        self::assertTrue(self::allows(new StaticSiteRequestValidator($value), 'https://cloud1.com/content.tar.gz'));
    }

    public function testAnIpv6OriginMatchesItsAddressAndPort(): void
    {
        $origins = new StaticSiteRequestValidator('http://[fd00::1]:8080');

        self::assertTrue(self::allows($origins, 'http://[FD00::1]:8080/content.tar.gz'));
        self::assertFalse(self::allows($origins, 'http://[fd00::1]/content.tar.gz'));
    }

    public function testAllAllowsAnyUrl(): void
    {
        foreach (['ALL', " ALL ,\n"] as $value) {
            $origins = new StaticSiteRequestValidator($value);

            self::assertTrue(self::allows($origins, 'http://collectives-api-mock:8082/content/sample-collective.tar.gz'), $value);
            self::assertTrue(self::allows($origins, 'https://elsewhere.example/status'), $value);
        }
    }

    // --- nextcloud_instance_id and collective_id -----------------------------

    /** A valid create payload, on an origin of ORIGINS. */
    private const CREATE = [
        'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
        'slug' => 'some_collective',
        'nextcloud_instance_id' => 'ocabcdef1234',
        'collective_id' => '42-some-collective',
        'title' => 'Some Collective',
        'content_download_url' => 'https://cloud1.com/content.tar.gz',
        'callback_status_url' => 'https://cloud1.com/status',
    ];

    /** A valid update payload, on an origin of ORIGINS. */
    private const UPDATE = [
        'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5c',
        'nextcloud_instance_id' => 'ocabcdef1234',
        'collective_id' => '42-some-collective',
        'title' => 'Some Collective',
        'content_download_url' => 'https://cloud1.com/content.tar.gz',
        'callback_status_url' => 'https://cloud1.com/status',
    ];

    /** A valid delete payload, on an origin of ORIGINS. */
    private const DELETE = [
        'nextcloud_instance_id' => 'ocabcdef1234',
        'collective_id' => '42-some-collective',
        'callback_status_url' => 'https://cloud1.com/status',
    ];

    /**
     * Validates $payload as a create, an update or a delete.
     *
     * @param string $operation `create`, `update` or `delete`.
     * @param array<mixed> $payload The decoded fields.
     * @return array{nextcloud_instance_id: string, collective_id: string} the checked collective fields
     */
    private static function validate(string $operation, array $payload): array
    {
        $validator = new StaticSiteRequestValidator(self::ORIGINS);
        $fields = match ($operation) {
            'create' => $validator->validateCreate($payload),
            'update' => $validator->validateUpdate($payload),
            'delete' => $validator->validateDelete($payload),
            default => throw new \LogicException('unknown operation ' . $operation),
        };

        return ['nextcloud_instance_id' => $fields['nextcloud_instance_id'], 'collective_id' => $fields['collective_id']];
    }

    /**
     * Provides a create, an update and a delete payload.
     *
     * @return array<string, array{string, array<string, string>}> the operation and its payload, keyed by operation
     */
    public static function provideCollectiveOperations(): array
    {
        return [
            'create' => ['create', self::CREATE],
            'update' => ['update', self::UPDATE],
            'delete' => ['delete', self::DELETE],
        ];
    }

    /** @param array<string, string> $payload The valid payload. */
    #[DataProvider('provideCollectiveOperations')]
    public function testBothIdsArePassedOnAsSent(string $operation, array $payload): void
    {
        self::assertSame(
            ['nextcloud_instance_id' => 'ocabcdef1234', 'collective_id' => '42-some-collective'],
            self::validate($operation, $payload),
        );
    }

    /**
     * Collectives may send its integer id as a JSON number; `42` and `"42"` must be one collective.
     *
     * @param array<string, string> $payload The valid payload.
     */
    #[DataProvider('provideCollectiveOperations')]
    public function testAnIntegerCollectiveIdBecomesItsDecimalString(string $operation, array $payload): void
    {
        self::assertSame('42', self::validate($operation, [...$payload, 'collective_id' => 42])['collective_id']);
    }

    /** The column limits are inclusive. */
    public function testBothIdsMayBeAsLongAsTheirColumns(): void
    {
        $fields = self::validate('create', [
            ...self::CREATE,
            'nextcloud_instance_id' => str_repeat('a', StaticSiteRequestValidator::MAX_NEXTCLOUD_INSTANCE_ID_LENGTH),
            'collective_id' => str_repeat('ä', StaticSiteRequestValidator::MAX_COLLECTIVE_ID_LENGTH),
        ]);

        self::assertSame(StaticSiteRequestValidator::MAX_NEXTCLOUD_INSTANCE_ID_LENGTH, mb_strlen($fields['nextcloud_instance_id']));
        self::assertSame(StaticSiteRequestValidator::MAX_COLLECTIVE_ID_LENGTH, mb_strlen($fields['collective_id']));
    }

    /**
     * Provides every invalid collective value once for each operation, with the message of the 400.
     *
     * @return array<string, array{string, array<string, mixed>, string}> operation, payload and message, keyed by case name
     */
    public static function provideInvalidCollectiveFields(): array
    {
        $instanceIdMessage = 'nextcloud_instance_id must be a non-empty string of at most 64 characters';
        $collectiveIdMessage = 'collective_id must be an integer or a non-empty string of at most 255 characters';
        $cases = [
            'nextcloud_instance_id empty' => ['nextcloud_instance_id', '', $instanceIdMessage],
            'nextcloud_instance_id an integer' => ['nextcloud_instance_id', 42, $instanceIdMessage],
            'nextcloud_instance_id an array' => ['nextcloud_instance_id', ['oc1'], $instanceIdMessage],
            'nextcloud_instance_id too long' => ['nextcloud_instance_id', str_repeat('a', 65), $instanceIdMessage],
            'collective_id empty' => ['collective_id', '', $collectiveIdMessage],
            'collective_id a float' => ['collective_id', 4.2, $collectiveIdMessage],
            'collective_id a boolean' => ['collective_id', true, $collectiveIdMessage],
            'collective_id an array' => ['collective_id', ['42'], $collectiveIdMessage],
            'collective_id too long' => ['collective_id', str_repeat('a', 256), $collectiveIdMessage],
        ];

        $out = [];
        foreach (self::provideCollectiveOperations() as $operation => [, $payload]) {
            foreach ($cases as $name => [$field, $value, $message]) {
                $out[$operation . ': ' . $name] = [$operation, [...$payload, $field => $value], $message];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $payload The payload with one invalid field. */
    #[DataProvider('provideInvalidCollectiveFields')]
    public function testAnInvalidCollectiveFieldIsRejected(string $operation, array $payload, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        self::validate($operation, $payload);
    }

    /**
     * Provides each operation missing one of the two fields.
     *
     * @return array<string, array{string, array<string, string>}> operation and payload, keyed by case name
     */
    public static function provideMissingCollectiveFields(): array
    {
        $out = [];
        foreach (self::provideCollectiveOperations() as $operation => [, $payload]) {
            foreach (['nextcloud_instance_id', 'collective_id'] as $field) {
                $incomplete = $payload;
                unset($incomplete[$field]);
                $out[$operation . ' without ' . $field] = [$operation, $incomplete];
            }
        }

        return $out;
    }

    /** @param array<string, string> $payload The payload without one of the fields. */
    #[DataProvider('provideMissingCollectiveFields')]
    public function testBothFieldsAreRequired(string $operation, array $payload): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing required fields');

        self::validate($operation, $payload);
    }
}
