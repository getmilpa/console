<?php

/**
 * This file is part of Milpa Console — the projection layer that turns one declared Operation into the shape each surface speaks.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/console
 */

declare(strict_types=1);

namespace Milpa\Console\Tests\Http;

use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Console\Http\HttpProjector;
use Milpa\Http\Routing\RouteResult;
use Milpa\Interfaces\Di\DIContainerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * A body declared as JSON is JSON or the call is a 400; it is never read as «nothing was sent».
 *
 * A truncated body used to count as an empty one: the operation ran on an input nobody wrote, and the
 * caller was told it had worked.
 */
final class ABodyDeclaredAsJsonIsJsonTest extends TestCase
{
    /** @var list<array<string, mixed>> the inputs that reached the handler */
    private array $received = [];

    /** @return iterable<string, array{string, string}> */
    public static function bodiesThatAreNotJson(): iterable
    {
        yield 'truncated object' => ['application/json', '{"title":"Hi"'];
        yield 'plain text' => ['application/json', 'title=Hi'];
        yield 'only spaces' => ['application/json', '   '];
        yield 'with parameters and capitals' => ['Application/JSON; charset=utf-8', '{'];
        yield 'a structured suffix' => ['application/vnd.api+json', '{'];
        yield 'a byte that is not UTF-8' => ['application/json', "{\"title\":\"\xB1\"}"];
    }

    #[DataProvider('bodiesThatAreNotJson')]
    public function testABodyDeclaredAsJsonThatIsNotJsonIsA400(string $contentType, string $body): void
    {
        $response = $this->call($contentType, $body);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => 'invalid_json', 'message' => 'Request body is not valid JSON.'],
            $this->payload($response),
        );
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame([], $this->received, 'the handler never ran on an input nobody sent');
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function bodiesThatKeepWorking(): iterable
    {
        yield 'no body' => ['application/json', '', []];
        yield 'an empty object' => ['application/json', '{}', []];
        yield 'an object' => ['application/json', '{"title":"Hi"}', ['title' => 'Hi']];
        yield 'an object under a structured suffix' => ['application/vnd.api+json', '{"title":"Hi"}', ['title' => 'Hi']];
        yield 'JSON that is not an object' => ['application/json', 'null', []];
        yield 'a form' => ['application/x-www-form-urlencoded', 'title=Hi', ['title' => 'Hi']];
        yield 'a form that looks like broken JSON' => ['application/x-www-form-urlencoded', 'title={', ['title' => '{']];
        yield 'text nobody declared as JSON' => ['text/plain', '{"title"', []];
        yield 'an object nobody declared as JSON' => ['', '{"title":"Hi"}', ['title' => 'Hi']];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('bodiesThatKeepWorking')]
    public function testEveryOtherBodyReachesTheHandlerAsBefore(string $contentType, string $body, array $expected): void
    {
        $response = $this->call($contentType, $body);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([$expected], $this->received);
        self::assertFalse($response->hasHeader('Cache-Control'), 'an ordinary answer keeps its own headers');
    }

    public function testAnInputThatDoesNotFitTheSchemaIsStillA422(): void
    {
        $response = $this->call('application/json', '{"title":["not","text"]}');

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('errors', $this->payload($response));
        self::assertSame([], $this->received);
    }

    public function testABrokenBodyDoesNotSpendTheConfirmationToken(): void
    {
        $projector = $this->projector(confirmed: true);
        $token = $this->payload($projector->handle($this->request($projector)))['confirm_token'];

        $broken = $projector->handle($this->request($projector, body: '{')->withHeader('Confirm-Token', $token));
        $repaired = $projector->handle($this->request($projector, body: '{}')->withHeader('Confirm-Token', $token));

        self::assertSame(400, $broken->getStatusCode());
        self::assertSame(201, $repaired->getStatusCode(), 'the token survived the broken attempt');
    }

    /** @return array<string, mixed> */
    private function payload(ResponseInterface $response): array
    {
        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload, 'the body is JSON');

        return $payload;
    }

    private function call(string $contentType, string $body): ResponseInterface
    {
        $projector = $this->projector();

        return $projector->handle($this->request($projector, $contentType, $body));
    }

    private function request(HttpProjector $projector, string $contentType = 'application/json', string $body = ''): ServerRequest
    {
        return (new ServerRequest('POST', '/posts', $contentType === '' ? [] : ['Content-Type' => $contentType], $body))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($projector->routes()[0]));
    }

    private function projector(bool $confirmed = false): HttpProjector
    {
        $operation = new Operation(
            name: 'posts:create',
            description: 'Create a post',
            handler: function (array $input): array {
                $this->received[] = $input;

                return ['done' => true];
            },
            inputSchema: ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]],
            mutating: true,
            requiresConfirmation: $confirmed,
            path: '/posts',
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::ManualRecovery,
                authority: Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );
        $psr17 = new Psr17Factory();

        return new HttpProjector([$operation], $this->createMock(DIContainerInterface::class), $psr17, $psr17);
    }
}
