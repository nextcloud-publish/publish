<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\StaticSiteController;
use App\Validation\StaticSiteRequestValidator;
use App\Tests\Controller\StaticSiteControllerTest;
use App\Tests\Controller\StaticSiteEnqueueTest;
use App\Tests\ResetsStaticSites;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Checks openapi.yaml against the app: every answer the app gives must match the spec,
 * and the spec must reject the payloads the app rejects.
 */
final class OpenApiTest extends WebTestCase
{
    use ResetsStaticSites;

    private const SPEC = __DIR__ . '/../openapi.yaml';

    /** Matches PUBLISH_API_TOKEN in .env.test. */
    private const AUTH = ['HTTP_AUTHORIZATION' => 'Bearer test-api-token-0123456789'];

    private const PAYLOAD = [
        'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
        'nextcloud_instance_id' => 'ocabcdef1234',
        'collective_id' => '42-some-collective',
        'slug' => 'some_collective',
        'title' => 'Some Collective',
        'content_download_url' => 'https://cloud.example.org/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
        'callback_status_url' => 'https://cloud.example.org/collectives/publish/0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c70',
    ];

    /**
     * Returns the validators for openapi.yaml.
     *
     * @return ValidatorBuilder the builder, with the spec loaded
     */
    private static function validators(): ValidatorBuilder
    {
        return (new ValidatorBuilder())->fromYamlFile(self::SPEC);
    }

    /**
     * Fails unless $response is an answer the spec allows for $method $path.
     *
     * @param Response $response The app's answer.
     * @param string $method The request method, lower case.
     * @param string $path The path as the spec writes it.
     * @return void
     */
    private function assertAnswerMatchesSpec(Response $response, string $method, string $path): void
    {
        $factory = new Psr17Factory();
        $psrResponse = (new PsrHttpFactory($factory, $factory, $factory, $factory))->createResponse($response);

        try {
            self::validators()->getResponseValidator()->validate(new OperationAddress($path, $method), $psrResponse);
        } catch (ValidationFailed $e) {
            self::fail(sprintf('%d answer to %s %s does not match openapi.yaml: %s', $response->getStatusCode(), $method, $path, self::reason($e)));
        }

        $this->addToAssertionCount(1);
    }

    /**
     * Returns whether the spec accepts $payload as the data of POST /static-sites.
     *
     * @param array<string, mixed> $payload The request body.
     * @return bool true when the spec accepts it
     */
    private static function specAccepts(array $payload): bool
    {
        $factory = new Psr17Factory();
        $request = $factory->createRequest('POST', 'https://publish.example.org/static-sites')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', self::AUTH['HTTP_AUTHORIZATION'])
            ->withBody($factory->createStream(json_encode(['data' => $payload], JSON_THROW_ON_ERROR)));

        try {
            self::validators()->getRequestValidator()->validate($request);
        } catch (ValidationFailed) {
            return false;
        }

        return true;
    }

    /**
     * Returns the message of $e and of every exception it wraps, so a failure names the field.
     *
     * @param \Throwable $e The validation failure.
     * @return string the messages, outermost first
     */
    private static function reason(\Throwable $e): string
    {
        $messages = [];
        for (; $e !== null; $e = $e->getPrevious()) {
            $messages[] = $e->getMessage();
        }

        return implode(' <- ', $messages);
    }

    /**
     * Sends $body to POST /static-sites as JSON and returns the answer.
     *
     * @param KernelBrowser $client The test client.
     * @param string $body The raw request body.
     * @param array<string, string> $server The server parameters, such as the Authorization header.
     * @return Response the app's answer
     */
    private static function postBuild(KernelBrowser $client, string $body, array $server): Response
    {
        $client->request('POST', '/static-sites', server: $server + ['CONTENT_TYPE' => 'application/json'], content: $body);

        return $client->getResponse();
    }

    public function testTheSpecIsValid(): void
    {
        $spec = self::validators()->getRequestValidator()->getSchema();

        self::assertTrue($spec->validate(), implode("\n", $spec->getErrors()));
    }

    public function testTheHealthAnswerMatchesTheSpec(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        $this->assertAnswerMatchesSpec($client->getResponse(), 'get', '/health');
    }

    /**
     * Returns the server parameters of the /auth-verification cases: a valid token, none and a wrong one.
     *
     * @return array<string, array{array<string, string>}> the server parameters per case
     */
    public static function provideAuthVerificationRequests(): array
    {
        return [
            'valid token' => [self::AUTH],
            'no token' => [[]],
            'wrong token' => [['HTTP_AUTHORIZATION' => 'Bearer not-the-configured-token']],
        ];
    }

    /**
     * @param array<string, string> $server The server parameters, carrying the Authorization header if any.
     */
    #[DataProvider('provideAuthVerificationRequests')]
    public function testTheAuthVerificationAnswerMatchesTheSpec(array $server): void
    {
        $client = static::createClient();
        $client->request('GET', '/auth-verification', server: $server);

        $this->assertAnswerMatchesSpec($client->getResponse(), 'get', '/auth-verification');
    }

    public function testTheSpecAcceptsAValidBuildRequestAndTheAppItsAnswer(): void
    {
        self::assertTrue(self::specAccepts(self::PAYLOAD));

        $client = static::createClient();
        $response = self::postBuild($client, json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR), self::AUTH);

        self::assertSame(202, $response->getStatusCode());
        $this->assertAnswerMatchesSpec($response, 'post', '/static-sites');
    }

    /** The second request for the same site is refused, and so is a slug another site holds. */
    public function testTheConflictsMatchTheSpec(): void
    {
        $client = static::createClient();
        self::assertSame(202, self::postBuild($client, json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR), self::AUTH)->getStatusCode());

        $sameSite = self::postBuild($client, json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR), self::AUTH);
        self::assertSame(409, $sameSite->getStatusCode());
        $this->assertAnswerMatchesSpec($sameSite, 'post', '/static-sites');

        $sameSlug = [...self::PAYLOAD, 'static_site_id' => '0192f3c4-7b1e-7a3e-9f4c-2d5e8a1b6c71'];
        $response = self::postBuild($client, json_encode(['data' => $sameSlug], JSON_THROW_ON_ERROR), self::AUTH);
        self::assertSame(409, $response->getStatusCode());
        $this->assertAnswerMatchesSpec($response, 'post', '/static-sites');
    }

    /**
     * Provides requests the app rejects, with the status it answers.
     *
     * @return array<string, array{string, array<string, string>, int}> body, server parameters and status, keyed by case name
     */
    public static function provideRejectedRequests(): array
    {
        $json = ['HTTP_ACCEPT' => 'application/json'];

        return [
            'invalid field' => [json_encode(['data' => [...self::PAYLOAD, 'slug' => '../escape']], JSON_THROW_ON_ERROR), self::AUTH, 400],
            'content origin not allowed' => [json_encode(['data' => [...self::PAYLOAD, 'content_download_url' => 'https://evil.example/content.tar.gz']], JSON_THROW_ON_ERROR), self::AUTH, 400],
            'callback origin not allowed' => [json_encode(['data' => [...self::PAYLOAD, 'callback_status_url' => 'https://evil.example/status']], JSON_THROW_ON_ERROR), self::AUTH, 400],
            'body not JSON' => ['{not json', self::AUTH + $json, 400],
            'no token' => [json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR), $json, 401],
            'wrong token' => [json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR), ['HTTP_AUTHORIZATION' => 'Bearer wrong-token'], 401],
        ];
    }

    /**
     * @param string $body The request body.
     * @param array<string, string> $server The server parameters.
     * @param int $status The status the app answers.
     */
    #[DataProvider('provideRejectedRequests')]
    public function testARejectionMatchesTheSpec(string $body, array $server, int $status): void
    {
        $client = static::createClient();
        $response = self::postBuild($client, $body, $server);

        self::assertSame($status, $response->getStatusCode());
        $this->assertAnswerMatchesSpec($response, 'post', '/static-sites');
    }

    /** The broker cannot fail in the test kernel, so the controller gets a bus that does. */
    public function testTheBrokerFailureMatchesTheSpec(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new TransportException('connection refused'));

        $request = Request::create('/static-sites', 'POST', content: json_encode(['data' => self::PAYLOAD], JSON_THROW_ON_ERROR));
        $response = (new StaticSiteController($bus, new NullLogger(), StaticSiteEnqueueTest::emptyEntityManager(), 600, new StaticSiteRequestValidator('https://cloud.example.org')))->create($request);

        self::assertSame(503, $response->getStatusCode());
        $this->assertAnswerMatchesSpec($response, 'post', '/static-sites');
    }

    /**
     * Provides every payload StaticSiteControllerTest shows the app rejecting with a 400.
     *
     * @return array<string, array{string, mixed}> field name and invalid value, keyed by case name
     */
    public static function provideInvalidFields(): array
    {
        $titles = [];
        foreach (StaticSiteControllerTest::provideInvalidTitles() as $name => [$title]) {
            $titles['title: ' . $name] = ['title', $title];
        }

        return StaticSiteControllerTest::provideUnsafeDirectoryNames() + StaticSiteControllerTest::provideInvalidUrls() + StaticSiteControllerTest::provideInvalidIds()
            + StaticSiteControllerTest::provideInvalidCollectiveIds() + $titles;
    }

    #[DataProvider('provideInvalidFields')]
    public function testTheSpecRejectsWhatTheAppRejects(string $field, mixed $value): void
    {
        self::assertFalse(self::specAccepts([...self::PAYLOAD, $field => $value]));
    }

    /**
     * Provides the answers of an update and a delete: queued, unknown id, and pending.
     *
     * @return array<string, array{string, array<string, string>}> method and data, keyed by operation
     */
    public static function siteOperations(): array
    {
        $delete = [
            'nextcloud_instance_id' => self::PAYLOAD['nextcloud_instance_id'],
            'collective_id' => self::PAYLOAD['collective_id'],
            'callback_status_url' => self::PAYLOAD['callback_status_url'],
        ];

        return [
            'update' => ['PATCH', [
                ...$delete,
                'build_id' => '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5c',
                'title' => 'Revised',
                'content_download_url' => self::PAYLOAD['content_download_url'],
            ]],
            'delete' => ['DELETE', $delete],
        ];
    }

    /** @param array<string, string> $data The request fields. */
    #[DataProvider('siteOperations')]
    public function testTheUpdateAndDeleteAnswersMatchTheSpec(string $method, array $data): void
    {
        $client = static::createClient();
        $path = '/static-sites/' . self::PAYLOAD['static_site_id'];

        $client->jsonRequest($method, $path, ['data' => $data], self::AUTH);
        self::assertSame(404, $client->getResponse()->getStatusCode());
        $this->assertAnswerMatchesSpec($client->getResponse(), strtolower($method), '/static-sites/{id}');

        $client->jsonRequest('POST', '/static-sites', ['data' => self::PAYLOAD], self::AUTH);
        $client->jsonRequest($method, $path, ['data' => $data], self::AUTH);
        self::assertSame(409, $client->getResponse()->getStatusCode(), 'the create is still pending');
        $this->assertAnswerMatchesSpec($client->getResponse(), strtolower($method), '/static-sites/{id}');

        static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection()
            ->executeStatement("UPDATE static_site SET status = 'published'");
        $client->jsonRequest($method, $path, ['data' => $data], self::AUTH);
        self::assertSame(202, $client->getResponse()->getStatusCode());
        $this->assertAnswerMatchesSpec($client->getResponse(), strtolower($method), '/static-sites/{id}');
    }

    /**
     * The origin check runs with the validation, before the site is looked up, so no site is needed.
     *
     * @param array<string, string> $data The request fields.
     */
    #[DataProvider('siteOperations')]
    public function testAnUpdateOrDeleteWithACallbackOffTheAllowedOriginsMatchesTheSpec(string $method, array $data): void
    {
        $client = static::createClient();
        $client->jsonRequest($method, '/static-sites/' . self::PAYLOAD['static_site_id'], ['data' => [...$data, 'callback_status_url' => 'https://evil.example/status']], self::AUTH);

        self::assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertAnswerMatchesSpec($client->getResponse(), strtolower($method), '/static-sites/{id}');
    }

    public function testTheSlugCheckAnswersMatchTheSpec(): void
    {
        $client = static::createClient();
        $check = ['data' => ['slug' => self::PAYLOAD['slug']]];

        $client->jsonRequest('POST', '/static-sites/slug-available', $check, self::AUTH);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertAnswerMatchesSpec($client->getResponse(), 'post', '/static-sites/slug-available');

        $client->jsonRequest('POST', '/static-sites', ['data' => self::PAYLOAD], self::AUTH);
        $client->jsonRequest('POST', '/static-sites/slug-available', $check, self::AUTH);
        self::assertSame('{"data":{"available":false}}', $client->getResponse()->getContent());
        $this->assertAnswerMatchesSpec($client->getResponse(), 'post', '/static-sites/slug-available');

        $client->jsonRequest('POST', '/static-sites/slug-available', ['data' => ['slug' => '../x']], self::AUTH);
        self::assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertAnswerMatchesSpec($client->getResponse(), 'post', '/static-sites/slug-available');
    }
}
