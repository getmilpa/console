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

namespace Milpa\Console\Tests;

use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Console\Events\ConsoleEvents;
use Milpa\Console\Events\OperationExecutedEvent;
use Milpa\Console\Http\HttpProjector;
use Milpa\Console\SchemaCoercer;
use Milpa\Console\SchemaCoercionException;
use Milpa\Console\Tui\OperationScreen;
use Milpa\Eventing\EventDispatcher;
use Milpa\Http\Routing\RouteResult;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Verifies Wave A surface parity fixes in `milpa/console` (greenhouse decisions/0650):
 * - HttpProjector correlates `milpa.telemetry.context`, `X-Correlation-Id`, `X-Request-Id`, and W3C `traceparent`.
 * - SchemaCoercer validates `minLength`/`maxLength`/`minimum`/`maximum` and honors `nullable: true`.
 * - OperationScreen uses `Consent::demanded()`, `php bin/coa`, and enforces `PolicyGate`/`OperationPermissionPolicy`.
 */
final class WaveAConsoleParityTest extends TestCase
{
    public function testHttpProjectorExtractsCorrelationFromTelemetryAttributeHeadersAndTraceparent(): void
    {
        $psr17 = new Psr17Factory();
        $dispatcher = new EventDispatcher(new NullLogger());
        $seen = [];
        $dispatcher->subscribe(ConsoleEvents::EXECUTED, static function (string $event, array $payload) use (&$seen): void {
            $e = $payload['event'] ?? null;
            if ($e instanceof OperationExecutedEvent) {
                $seen[] = $e->context?->correlationId;
            }
        });

        $op = new Operation(
            name: 'ping:show',
            description: 'Ping',
            handler: static fn (array $in): array => ['ok' => true],
            inputSchema: ['type' => 'object', 'properties' => []],
            effects: new EffectProfile(mutation: Mutation::None, externality: Externality::None, reversibility: Reversibility::NotApplicable, authority: Authority::Read, subject: Subject::None),
        );

        $container = $this->createStub(DIContainerInterface::class);

        $projector = new HttpProjector([$op], $container, $psr17, $psr17, dispatcher: $dispatcher);
        $route = $projector->routes()[0];
        $matched = RouteResult::matched($route, []);

        // 1. Telemetry attribute takes precedence over headers
        $telemetryObj = new class () {
            public string $correlationId = 'corr-from-telemetry';
        };
        $projector->handle(
            (new ServerRequest('GET', '/ping/show'))
                ->withAttribute(RouteResult::ATTRIBUTE, $matched)
                ->withAttribute('milpa.telemetry.context', $telemetryObj)
                ->withHeader('X-Correlation-Id', 'corr-header'),
        );

        // 2. X-Correlation-Id beats X-Request-Id
        $projector->handle(
            (new ServerRequest('GET', '/ping/show'))
                ->withAttribute(RouteResult::ATTRIBUTE, $matched)
                ->withHeader('X-Correlation-Id', 'corr-header')
                ->withHeader('X-Request-Id', 'req-header'),
        );

        // 3. W3C traceparent extracts 32-hex trace-id when correlation headers absent
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $projector->handle(
            (new ServerRequest('GET', '/ping/show'))
                ->withAttribute(RouteResult::ATTRIBUTE, $matched)
                ->withHeader('traceparent', "00-{$traceId}-00f067aa0ba902b7-01"),
        );

        self::assertSame(['corr-from-telemetry', 'corr-header', $traceId], $seen);
    }

    public function testSchemaCoercerEnforcesStringLengthNumberRangeAndNullable(): void
    {
        $coercer = new SchemaCoercer();
        $schema = [
            'type' => 'object',
            'properties' => [
                'code' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 5],
                'qty' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'note' => ['type' => 'string', 'nullable' => true],
            ],
        ];

        $ok = $coercer->coerce($schema, ['code' => 'ABC', 'qty' => '5', 'note' => null]);
        self::assertSame(['code' => 'ABC', 'qty' => 5, 'note' => null], $ok);

        try {
            $coercer->coerce($schema, ['code' => 'AB', 'qty' => '99']);
            self::fail('Expected SchemaCoercionException for out-of-range values.');
        } catch (SchemaCoercionException $e) {
            self::assertCount(2, $e->errors);
            self::assertStringContainsString('too short', $e->errors[0]);
            self::assertStringContainsString('too large', $e->errors[1]);
        }
    }

    public function testOperationScreenShowsSignatureWarningForEffectProfileGatedOpUsesPhpBinCoaAndEnforcesScopes(): void
    {
        $container = $this->createStub(DIContainerInterface::class);

        // Effect-profile-gated op (requiresConfirmation: false, but Subject::Executable + Authority::Privileged demands consent via Rule S2)
        $gated = new Operation(
            name: 'orders:purge',
            description: 'Purges old orders',
            handler: static fn (array $in): array => ['ok' => true],
            inputSchema: ['type' => 'object', 'properties' => []],
            mutating: true,
            requiresConfirmation: false,
            effects: new EffectProfile(mutation: Mutation::Persistent, externality: Externality::None, reversibility: Reversibility::Irreversible, authority: Authority::Privileged, subject: Subject::Executable),
        );

        $screen = new OperationScreen($gated, $container, 80, 16, false);
        self::assertStringContainsString('needs a signature', $screen->render());
        $screen->press('enter');
        self::assertStringContainsString('php bin/coa orders:purge --sign', implode("\n", $screen->output()));

        // Scoped read op refused when standalone OperationScreen runs with finite authority lacking scope
        $ran = false;
        $scoped = new Operation(
            name: 'secrets:list',
            description: 'Lists secret keys',
            handler: static function (array $in) use (&$ran): array {
                $ran = true;

                return ['ok' => true];
            },
            inputSchema: ['type' => 'object', 'properties' => []],
            scopes: ['secrets:read'],
            effects: new EffectProfile(mutation: Mutation::None, externality: Externality::None, reversibility: Reversibility::NotApplicable, authority: Authority::Read, subject: Subject::None),
        );

        $limitedAuthority = new ToolContext(principal: 'token:limited', channel: 'tui', scopes: ['other:read']);
        $scopedScreen = new OperationScreen($scoped, $container, 80, 16, false, authority: $limitedAuthority);
        $scopedScreen->press('enter');

        self::assertFalse($ran);
        self::assertFalse($scopedScreen->ok());
    }
}
