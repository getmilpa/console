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
use Milpa\Console\Http\OperationRefusedException;
use Milpa\Console\OperationBoundary;
use Milpa\Console\OperationStoppedException;
use Milpa\Http\Routing\RouteResult;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

/**
 * A call the house refuses is a 4xx the client can act on; anything else that throws stays a redacted 500.
 *
 * A boundary that refused an unsigned call used to reach the client as `500 internal_error`: the
 * server took the blame for a decision, and nobody was told what was missing.
 */
final class TheRefusalReachesTheStatusTest extends TestCase
{
    /** @var list<array<string, mixed>> the inputs that reached the handler */
    private array $received = [];

    /** @var list<string> the messages that reached the log */
    private array $logged = [];

    public function testASignatureTheBoundaryDemandsIsA403ThatSaysSo(): void
    {
        $response = $this->call($this->throwingBoundary(
            new OperationRefusedException('This operation needs a signature.', 403, 'signature_required'),
        ));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => 'signature_required', 'message' => 'This operation needs a signature.'],
            $this->payload($response),
        );
        $this->assertUncachedJson($response);
        self::assertSame([], $this->received, 'the handler never ran');
        self::assertSame([], $this->logged, 'a decision of the house is not a failure of the server');
    }

    public function testAStateThatBlocksTheCallIsA409(): void
    {
        $response = $this->call($this->throwingBoundary(
            new OperationRefusedException('Absorb the standing first.', 409, 'standing_not_absorbed'),
        ));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => 'standing_not_absorbed', 'message' => 'Absorb the standing first.'],
            $this->payload($response),
        );
        $this->assertUncachedJson($response);
    }

    public function testARefusalThrownByTheHandlerItselfIsReadTheSameWay(): void
    {
        $response = $this->call(null, handler: static function (): never {
            throw new OperationRefusedException('Not on this account.');
        });

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('operation_refused', $this->payload($response)['error']);
    }

    /** A message is written by whoever refuses; broken text in it must not cost the client the code. */
    public function testAMessageThatIsNotUtf8StillAnswersTheCode(): void
    {
        $response = $this->call($this->throwingBoundary(
            new OperationRefusedException("Bad byte \xB1 here", 403, 'signature_required'),
        ));

        self::assertSame('signature_required', $this->payload($response)['error']);
    }

    /** NEGATIVE CONTROL: only the declared refusal speaks. A plain exception is a failure, and is redacted. */
    #[DataProvider('unexpectedFailures')]
    public function testAnyOtherExceptionStaysARedacted500(\Throwable $failure): void
    {
        $response = $this->call($this->throwingBoundary($failure));
        $raw = (string) $response->getBody();
        $payload = $this->payload($response);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['ok', 'error', 'reference'], array_keys($payload));
        self::assertSame('internal_error', $payload['error']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $payload['reference']);
        self::assertStringNotContainsString('secret sql password', $raw);
        self::assertStringNotContainsString(basename(__FILE__), $raw);
        self::assertSame(['secret sql password'], $this->logged, 'the detail goes to the log');
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function unexpectedFailures(): iterable
    {
        yield 'a plain runtime exception' => [new \RuntimeException('secret sql password')];
        yield 'a driver error' => [new \PDOException('secret sql password')];
        yield 'an error of the engine' => [new \TypeError('secret sql password')];
        yield 'a refusal that is only the cause' => [
            new \RuntimeException('secret sql password', 0, new OperationRefusedException('signature', 403, 'signature_required')),
        ];
    }

    public function testAListenersStopKeepsItsOwnAnswer(): void
    {
        $response = $this->call($this->throwingBoundary(new OperationStoppedException('stopped')));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'stopped', 'code' => 'MILPA_OPERATION_STOPPED'], $this->payload($response));
    }

    private function assertUncachedJson(ResponseInterface $response): void
    {
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    /** @return array<string, mixed> */
    private function payload(ResponseInterface $response): array
    {
        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload, 'the body is JSON');

        return $payload;
    }

    private function call(?OperationBoundary $boundary, ?\Closure $handler = null): ResponseInterface
    {
        $operation = new Operation(
            name: 'posts:create',
            description: 'Create a post',
            handler: $handler ?? function (array $input): array {
                $this->received[] = $input;

                return ['done' => true];
            },
            mutating: true,
            path: '/posts',
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::ManualRecovery,
                authority: Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );
        $container = $this->createMock(DIContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => $boundary !== null && $id === OperationBoundary::class);
        $container->method('get')->willReturn($boundary);
        $logger = new class (function (string $message): void {
            $this->logged[] = $message;
        }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)($context['message']);
            }
        };
        $psr17 = new Psr17Factory();

        $projector = new HttpProjector([$operation], $container, $psr17, $psr17, logger: $logger);

        return $projector->handle((new ServerRequest('POST', '/posts'))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($projector->routes()[0])));
    }

    private function throwingBoundary(\Throwable $thrown): OperationBoundary
    {
        return new class ($thrown) implements OperationBoundary {
            public function __construct(private readonly \Throwable $thrown)
            {
            }

            public function execute(Operation $operation, array $input, ?ToolContext $authority, \Closure $next): mixed
            {
                throw $this->thrown;
            }
        };
    }
}
