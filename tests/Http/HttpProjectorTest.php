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
use Milpa\Console\Http\OperationHttpPolicy;
use Milpa\Console\Http\UnguardedOperationException;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\RouteResult;
use Milpa\Interfaces\Di\DIContainerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * La proyección HTTP de una operación, ya en la casa donde viven los otros tres projectors.
 *
 * Vino de `milpa/skeleton`, que era su única casa: cuando skeleton se retiró como puerta de entrada
 * (P14.3), ésta era la capacidad que se iba con él — la ÚNICA forma que tiene la familia de exponer
 * un átomo por HTTP. Lo que cambió en la mudanza es que la identidad quedó del otro lado de
 * {@see OperationHttpPolicy}, y estas pruebas lo miden: corren SIN `milpa/auth` instalado.
 */
final class HttpProjectorTest extends TestCase
{
    // Unscoped on purpose: these cases exercise the confirm gate + coercion in isolation, which is
    // the byte-identical empty-scope path. Scope enforcement (the closed Artifact 09 hole) has its
    // own dedicated fixture and suite in HttpProjectorScopeEnforcementTest.
    private function createPostOperation(): Operation
    {
        return new Operation(
            name: 'create_post',
            description: 'Create a post',
            handler: static fn (array $i): array => ['id' => 1] + $i,
            inputSchema: ['type' => 'object', 'properties' => [
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string'],
            ], 'required' => ['title', 'body'], 'additionalProperties' => false],
            mutating: true,
            requiresConfirmation: true,
            path: '/posts',
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Guaranteed,
                authority: Authority::Read,
                subject: Subject::Data,
                rollbackContract: 'probe:undo',
            ),
        );
    }

    private function projector(Operation ...$ops): HttpProjector
    {
        $psr17 = new Psr17Factory();

        return new HttpProjector($ops, $this->createMock(DIContainerInterface::class), $psr17, $psr17);
    }

    public function testSynthesizesOneRoutePerOperationWithVerbFromMutating(): void
    {
        $routes = $this->projector($this->createPostOperation())->routes();

        self::assertCount(1, $routes);
        self::assertSame('/posts', $routes[0]->path);
        self::assertSame([HttpMethod::POST], $routes[0]->methods);
        self::assertSame('create_post', $routes[0]->name);
        self::assertNotNull($routes[0]->handler);
    }

    public function testDerivesPathFromNameWhenNotDeclared(): void
    {
        $op = new Operation(
            'board:seed',
            'Seed',
            static fn (array $i): array => $i,
            inputSchema: ['type' => 'object'],
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
        $routes = $this->projector($op)->routes();

        self::assertSame('/board/seed', $routes[0]->path);
        self::assertSame([HttpMethod::GET], $routes[0]->methods); // not mutating -> GET
    }

    public function testMutatingRequestWithoutTokenReturns428WithAToken(): void
    {
        $projector = $this->projector($this->createPostOperation());
        $request = $this->matched($projector, 'POST', '/posts', '{"title":"Hi","body":"Yo"}');

        $response = $projector->handle($request);

        self::assertSame(428, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertTrue($payload['requires_confirmation']);
        self::assertNotEmpty($payload['confirm_token']);
    }

    public function testConfirmedRequestCreatesAndReturns201(): void
    {
        $projector = $this->projector($this->createPostOperation());
        $token = json_decode((string) $projector->handle(
            $this->matched($projector, 'POST', '/posts', '{"title":"Hi","body":"Yo"}')
        )->getBody(), true)['confirm_token'];

        $confirmed = $this->matched($projector, 'POST', '/posts', '{"title":"Hi","body":"Yo"}')
            ->withHeader('Confirm-Token', $token);

        $response = $projector->handle($confirmed);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['id' => 1, 'title' => 'Hi', 'body' => 'Yo'], json_decode((string) $response->getBody(), true));
    }

    /**
     * A property declaring a LIST of JSON types hands the handler the decoded value itself (greenhouse
     * evidence/1059): the JSON `true` a `config:set`-shaped door receives is `true`, not `"1"`, and an
     * object is an object instead of a 422.
     */
    public function testADeclaredTypeListReachesTheHandlerAsTheDecodedValue(): void
    {
        $op = new Operation(
            name: 'set_value',
            description: 'Echo the value it received',
            handler: static fn (array $i): array => ['received' => $i['value'], 'type' => get_debug_type($i['value'])],
            inputSchema: ['type' => 'object', 'properties' => [
                'value' => ['type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null']],
            ], 'required' => ['value']],
            path: '/value',
            effects: EffectProfile::readOnly(),
        );
        $projector = $this->projector($op);

        foreach (['true' => 'bool', '12' => 'int', '"Answer briefly."' => 'string', '{"maxTurns":3}' => 'array'] as $json => $type) {
            $response = $projector->handle($this->matched($projector, 'GET', '/value', '{"value":' . (string) $json . '}'));

            self::assertSame(200, $response->getStatusCode(), (string) $json);
            self::assertSame(['received' => json_decode((string) $json, true), 'type' => $type], json_decode((string) $response->getBody(), true));
        }
    }

    public function testInvalidBodyReturns422(): void
    {
        $projector = $this->projector($this->createPostOperation());
        $confirmed = $this->matched($projector, 'POST', '/posts', '{"title":"Hi"}') // body missing
            ->withHeader('Confirm-Token', json_decode((string) $projector->handle(
                $this->matched($projector, 'POST', '/posts', '{"title":"Hi"}')
            )->getBody(), true)['confirm_token']);

        $response = $projector->handle($confirmed);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('body', (string) $response->getBody());
    }

    public function testUnknownFieldAgainstClosedSchemaReturns422AndNamesField(): void
    {
        $projector = $this->projector($this->createPostOperation());
        $body = '{"title":"Hi","body":"Yo","admin":true}';
        $confirmed = $this->matched($projector, 'POST', '/posts', $body)
            ->withHeader('Confirm-Token', json_decode((string) $projector->handle(
                $this->matched($projector, 'POST', '/posts', $body)
            )->getBody(), true)['confirm_token']);

        $response = $projector->handle($confirmed);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            ['errors' => ["unknown field 'admin'"]],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testDerivedPathWithEmptySegmentThrowsAtRouteSynthesis(): void
    {
        // 'bad::name' -> explode(':', ...) -> ['bad', '', 'name'] -> an empty middle segment,
        // which the Router's grammar cannot express (would produce a `//` in the path).
        $op = new Operation(
            'bad::name',
            'Bad',
            static fn (array $i): array => $i,
            inputSchema: ['type' => 'object'],
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
        $projector = $this->projector($op);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/bad::name/');

        $projector->routes();
    }

    public function testDerivedPathContainingBraceThrowsAtRouteSynthesis(): void
    {
        // A name containing '{' would accidentally synthesize a Router placeholder segment.
        $op = new Operation(
            'board:{seed}',
            'Seed',
            static fn (array $i): array => $i,
            inputSchema: ['type' => 'object'],
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
        $projector = $this->projector($op);

        $this->expectException(\InvalidArgumentException::class);

        $projector->routes();
    }

    public function testUnknownOperationReturns404(): void
    {
        $projector = $this->projector($this->createPostOperation());
        // a matched RouteResult whose route name is not one of the projector's operations
        $stray = new \Milpa\Http\Routing\Route('/other', HttpMethod::GET, name: 'ghost');
        $request = (new ServerRequest('GET', '/other'))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($stray));

        self::assertSame(404, $projector->handle($request)->getStatusCode());
    }

    /**
     * A handler that throws answers a 500 that carries NO part of the exception's message.
     *
     * Measured downstream (app-docentes ST-0013 / S-0031): with the database down, the 500 body was the
     * driver's own text — host, port, SQLSTATE — handed to whoever called. The rule is the one
     * `milpa/runtime`'s ExceptionMiddleware already keeps (greenhouse decisions/0215): the message and
     * the trace go to the log, joined to the response by a reference the body carries.
     */
    public function testAThrowingHandlerAnswers500WithoutTheExceptionMessage(): void
    {
        $projector = $this->projector($this->throwingOperation());

        $response = $projector->handle($this->matched($projector, 'GET', '/explode', ''));
        $raw = (string) $response->getBody();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('SQLSTATE', $raw, 'the exception message never reaches the client');
        self::assertStringNotContainsString('db.internal', $raw);
        $payload = json_decode($raw, true);
        self::assertIsArray($payload);
        self::assertFalse($payload['ok']);
        self::assertSame('internal_error', $payload['error']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $payload['reference']);
    }

    /** The detail is not lost: it goes to the logger, under the reference the response carries. */
    public function testTheDetailGoesToTheLoggerUnderTheReferenceTheResponseCarries(): void
    {
        $logger = new class () extends \Psr\Log\AbstractLogger {
            /** @var list<array{level: mixed, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'context' => $context];
            }
        };
        $psr17 = new Psr17Factory();
        $projector = new HttpProjector(
            [$this->throwingOperation()],
            $this->createMock(DIContainerInterface::class),
            $psr17,
            $psr17,
            logger: $logger,
        );

        $response = $projector->handle($this->matched($projector, 'GET', '/explode', ''));
        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload);

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame($payload['reference'], $logger->records[0]['context']['reference']);
        self::assertStringContainsString('SQLSTATE[08006]', $logger->records[0]['context']['message']);
        self::assertInstanceOf(\RuntimeException::class, $logger->records[0]['context']['exception']);
    }

    private function throwingOperation(): Operation
    {
        return new Operation(
            name: 'explode',
            description: 'Throws with an internal detail',
            handler: static function (): never {
                throw new \RuntimeException('SQLSTATE[08006] connection to server at "db.internal", port 5432 failed');
            },
            inputSchema: ['type' => 'object'],
            path: '/explode',
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
    }

    private function matched(HttpProjector $projector, string $method, string $path, string $body): ServerRequest
    {
        $route = null;
        foreach ($projector->routes() as $r) {
            if ($r->path === $path) {
                $route = $r;
                break;
            }
        }
        self::assertNotNull($route, "no synthesized route for {$path}");

        return (new ServerRequest($method, $path, ['Content-Type' => 'application/json'], $body))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($route));
    }

    public function testItNamesItsSurfaceAndClaimsOnlyOperationsThatOfferIt(): void
    {
        // The projector registry routes by these two answers. A projector that
        // claimed every operation would expose CLI-only ones over HTTP.
        $psr17 = new Psr17Factory();
        $projector = new HttpProjector([], $this->createMock(DIContainerInterface::class), $psr17, $psr17);
        $solaHttp = new Operation(
            'solo_http',
            'Solo HTTP',
            static fn (array $i): array => $i,
            surfaces: ['http'],
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
        $solaCli = new Operation(
            'solo_cli',
            'Solo CLI',
            static fn (array $i): array => $i,
            surfaces: ['cli'],
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );

        self::assertSame('http', $projector->surface());
        self::assertTrue($projector->supports($solaHttp));
        self::assertFalse($projector->supports($solaCli), 'A CLI-only operation is not reachable over the wire.');
    }

    /**
     * Una operación con scopes y SIN política cableada se niega con un 500 — no corre.
     *
     * Es la mitad que no se puede perder de la mudanza: la política es opcional para el proyector
     * (un host sin identidad expone operaciones sin scopes y nunca la toca), pero «opcional» no puede
     * significar «entonces adelante». Correr una operación protegida sin nadie que mire sus scopes es
     * exactamente el agujero que esta capa cerró.
     */
    public function testAScopedOperationWithoutAPolicyRefusesInsteadOfRunningNaked(): void
    {
        $op = new Operation(
            name: 'protegida',
            description: 'Protegida',
            handler: static fn (array $i): array => $i,
            inputSchema: ['type' => 'object'],
            scopes: ['posts:write'],
            path: '/protegida',
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
        $projector = $this->projector($op);

        $this->expectException(UnguardedOperationException::class);
        $this->expectExceptionMessageMatches('/posts:write/');

        $projector->handle($this->matched($projector, 'GET', '/protegida', ''));
    }

    /** Con política cableada, una negativa de la política ES la respuesta — el handler no corre. */
    public function testThePolicysRefusalIsTheAnswerAndTheHandlerNeverRuns(): void
    {
        $corrio = false;
        $op = new Operation(
            name: 'protegida',
            description: 'Protegida',
            handler: static function (array $i) use (&$corrio): array {
                $corrio = true;

                return $i;
            },
            inputSchema: ['type' => 'object'],
            scopes: ['posts:write'],
            path: '/protegida',
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );

        $psr17 = new Psr17Factory();
        $politica = new class ($psr17) implements OperationHttpPolicy {
            public function __construct(private readonly Psr17Factory $psr17)
            {
            }

            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                return $this->psr17->createResponse(403)->withBody($this->psr17->createStream('{"code":"NEGADO"}'));
            }
        };

        $projector = new HttpProjector([$op], $this->createMock(DIContainerInterface::class), $psr17, $psr17, policy: $politica);

        $respuesta = $projector->handle($this->matched($projector, 'GET', '/protegida', ''));

        self::assertSame(403, $respuesta->getStatusCode());
        self::assertStringContainsString('NEGADO', (string) $respuesta->getBody());
        self::assertFalse($corrio, 'una operación negada no puede haber corrido de todos modos');
    }

    /** Y una operación SIN scopes ni permiso nunca consulta a la política, aunque esté cableada. */
    public function testAnUnprotectedOperationNeverConsultsThePolicy(): void
    {
        $consultada = false;
        $politica = new class ($consultada) implements OperationHttpPolicy {
            public function __construct(private bool &$consultada)
            {
            }

            public function enforce(Operation $op, ServerRequestInterface $request): ?ResponseInterface
            {
                $this->consultada = true;

                return null;
            }
        };

        $op = new Operation(
            'libre',
            'Libre',
            static fn (array $i): array => ['ok' => true],
            inputSchema: ['type' => 'object'],
            path: '/libre',
            effects: new EffectProfile(
                mutation: Mutation::None,
                externality: Externality::None,
                reversibility: Reversibility::NotApplicable,
                authority: Authority::Read,
                subject: Subject::None,
            ),
        );
        $psr17 = new Psr17Factory();
        $projector = new HttpProjector([$op], $this->createMock(DIContainerInterface::class), $psr17, $psr17, policy: $politica);

        self::assertSame(200, $projector->handle($this->matched($projector, 'GET', '/libre', ''))->getStatusCode());
        self::assertFalse($consultada);
    }

    /**
     * SIN actor autenticado, el contexto NO trae actor — y jamás el proceso del servidor en su lugar.
     *
     * Es el falsificador que nombró Rod: «HTTP autorizado, pero el evento registra www-data». Poner el
     * ejecutor donde iba una persona convierte una cadena de custodia real en una falsa, y una
     * operación que exija atribución tiene que poder negarse en vez de firmar por el servidor.
     */
    public function testWithoutAnAuthenticatedActorTheContextCarriesNoneAndNeverTheServerProcess(): void
    {
        $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();
        $proyector = new HttpProjector([], $this->createMock(DIContainerInterface::class), $psr17, $psr17);
        $metodo = new \ReflectionMethod($proyector, 'contextoDe');

        $ctx = $metodo->invoke(
            $proyector,
            new ServerRequest('POST', '/whatever'),
            new Operation(
                'x',
                'x',
                static fn (array $i): array => $i,
                effects: new EffectProfile(
                    mutation: Mutation::None,
                    externality: Externality::None,
                    reversibility: Reversibility::NotApplicable,
                    authority: Authority::Read,
                    subject: Subject::None,
                ),
            ),
        );

        self::assertNull($ctx->actor, 'sin identidad no se inventa una');
        self::assertFalse($ctx->verified);
        self::assertFalse($ctx->isAttributable(), 'y una operación que exija atribución puede negarse');
        self::assertNotNull($ctx->executor, 'el ejecutor sí se conoce — al lado, no en lugar de');
        self::assertNotSame($ctx->executor, $ctx->actor);
    }

    /**
     * CON actor autenticado, el contexto lo trae verificado y nombra la decisión que lo autorizó.
     *
     * El actor se lee del atributo de la petición y no de una clase: este paquete no depende de
     * `milpa/auth` y no debe — acoplarlo obligaría a que cualquiera que sirva operaciones por HTTP se
     * traiga el sistema de identidad.
     */
    public function testWithAnAuthenticatedActorTheContextCarriesItVerified(): void
    {
        $auth = new class () {
            public object $actor;

            public function __construct()
            {
                $this->actor = new class () {
                    public string $id = 'member:42';
                };
            }
        };

        $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();
        $proyector = new HttpProjector([], $this->createMock(DIContainerInterface::class), $psr17, $psr17);
        $metodo = new \ReflectionMethod($proyector, 'contextoDe');

        $ctx = $metodo->invoke(
            $proyector,
            (new ServerRequest('POST', '/whatever'))->withAttribute('milpa.auth', $auth),
            new Operation(
                'agent:answer',
                'x',
                static fn (array $i): array => $i,
                effects: new EffectProfile(
                    mutation: Mutation::None,
                    externality: Externality::None,
                    reversibility: Reversibility::NotApplicable,
                    authority: Authority::Read,
                    subject: Subject::None,
                ),
            ),
        );

        self::assertSame('actor:member:42', $ctx->actor);
        self::assertTrue($ctx->verified);
        self::assertSame('web', $ctx->channel);
        self::assertSame('agent:answer', $ctx->authorizationId, 'la decisión que autorizó tiene nombre');
    }

    public function testHonorsDeclaredHttpMethodForPutPatchDeleteAndReturns200(): void
    {
        if (!property_exists(Operation::class, 'httpMethod')) {
            self::markTestSkipped('Explicit HTTP methods require milpa/command 0.32 or later.');
        }

        foreach ([HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::DELETE] as $method) {
            $op = new Operation(
                name: 'posts:update',
                description: 'Update a post',
                handler: static fn (array $i): array => ['updated' => true] + $i,
                inputSchema: ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'string'],
                    'title' => ['type' => 'string'],
                ], 'required' => ['id', 'title']],
                mutating: true,
                path: '/posts/{id}',
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::ManualRecovery,
                    authority: Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
                httpMethod: $method->value,
            );
            $projector = $this->projector($op);
            self::assertSame($method->value, $projector->project($op)->method);
            $route = $projector->routes()[0];
            self::assertSame([$method], $route->methods);

            $request = (new ServerRequest($method->value, '/posts/42', ['Content-Type' => 'application/json'], '{"title":"Updated"}'))
                ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($route, ['id' => '42']));
            $response = $projector->handle($request);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['updated' => true, 'id' => '42', 'title' => 'Updated'], json_decode((string) $response->getBody(), true));
        }
    }

    public function testConflictingPathParametersNeverReachTheHandler(): void
    {
        $calls = 0;
        $op = new Operation(
            name: 'posts:show',
            description: 'Show a post',
            handler: static function (array $input) use (&$calls): array {
                ++$calls;

                return $input;
            },
            inputSchema: ['type' => 'object', 'properties' => [
                'id' => ['type' => ['string', 'integer']],
                'label' => ['type' => 'string'],
                'page' => ['type' => 'string'],
            ]],
            path: '/posts/{id}',
            effects: EffectProfile::readOnly(),
        );
        $projector = $this->projector($op);
        $request = (new ServerRequest('GET', '/posts/1'))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($projector->routes()[0], ['id' => '1']));
        $form = $request->withHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
        $factory = new Psr17Factory();
        $json = $request->withHeader('Content-Type', 'application/json');
        foreach ([
            'query' => $request->withQueryParams(['id' => '2']),
            'leading zero' => $request->withQueryParams(['id' => '01']),
            'array' => $request->withQueryParams(['id' => ['1']]),
            'form' => $form->withBody($factory->createStream('id=2')),
            'parsed form' => $form->withParsedBody(['id' => '2']),
            'json' => $json->withBody($factory->createStream('{"id":2}')),
            'boolean' => $json->withBody($factory->createStream('{"id":true}')),
            'null' => $json->withBody($factory->createStream('{"id":null}')),
            'float' => $json->withBody($factory->createStream('{"id":1.0}')),
            'conflict masked by body' => $json->withQueryParams(['id' => '2'])->withBody($factory->createStream('{"id":1}')),
        ] as $label => $case) {
            $response = $projector->handle($case);
            self::assertSame(422, $response->getStatusCode(), $label);
            self::assertStringContainsString('id', json_decode((string) $response->getBody(), true)['errors'][0]);
        }
        self::assertSame(0, $calls);

        $same = $json->withQueryParams(['id' => '1', 'label' => 'query', 'page' => '2'])
            ->withBody($factory->createStream('{"id":1,"label":"body"}'));
        $response = $projector->handle($same);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => '1', 'label' => 'body', 'page' => '2'], json_decode((string) $response->getBody(), true));
        self::assertSame(1, $calls);
    }

    public function testAConflictingPathParameterDoesNotSpendAConfirmationToken(): void
    {
        $op = new Operation(
            name: 'posts:edit',
            description: 'Edit a post',
            handler: static fn (array $input): array => $input,
            mutating: true,
            requiresConfirmation: true,
            path: '/posts/{id}',
            effects: $this->createPostOperation()->effects,
        );
        $projector = $this->projector($op);
        $request = (new ServerRequest('POST', '/posts/42'))
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($projector->routes()[0], ['id' => '42']));
        $challenge = $projector->handle($request);
        self::assertSame(428, $challenge->getStatusCode());
        $confirmed = $request->withHeader('Confirm-Token', json_decode((string) $challenge->getBody(), true)['confirm_token']);
        self::assertSame(422, $projector->handle($confirmed->withQueryParams(['id' => '43']))->getStatusCode());
        self::assertSame(201, $projector->handle($confirmed)->getStatusCode());
        self::assertSame(428, $projector->handle($confirmed)->getStatusCode());
    }

    public function testParsesFormUrlEncodedBodiesAlongsideJson(): void
    {
        $op = new Operation(
            name: 'contacts:create',
            description: 'Create contact',
            handler: static fn (array $i): array => $i,
            inputSchema: ['type' => 'object', 'properties' => [
                'email' => ['type' => 'string', 'format' => 'email'],
                'age' => ['type' => 'integer', 'minimum' => 18],
            ], 'required' => ['email', 'age']],
            mutating: true,
            path: '/contacts',
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::ManualRecovery,
                authority: Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );

        $projector = $this->projector($op);
        $route = $projector->routes()[0];

        $formRequest = (new ServerRequest(
            'POST',
            '/contacts',
            ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
            'email=dev%40milpahq.com&age=29',
        ))->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($route));

        $response = $projector->handle($formRequest);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['email' => 'dev@milpahq.com', 'age' => 29], json_decode((string) $response->getBody(), true));

        $parsedBodyRequest = (new ServerRequest(
            'POST',
            '/contacts',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
        ))
            ->withParsedBody(['email' => 'parsed@milpahq.com', 'age' => '31'])
            ->withAttribute(RouteResult::ATTRIBUTE, RouteResult::matched($route));

        $parsedResponse = $projector->handle($parsedBodyRequest);
        self::assertSame(201, $parsedResponse->getStatusCode());
        self::assertSame(['email' => 'parsed@milpahq.com', 'age' => 31], json_decode((string) $parsedResponse->getBody(), true));
    }
}
