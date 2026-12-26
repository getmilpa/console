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

namespace Milpa\Console\Http;

use Milpa\Command\HttpRouteModel;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Command\SurfaceProjector;
use Milpa\Console\ConfirmTokens;
use Milpa\Console\ConfirmTokenStore;
use Milpa\Console\Consent;
use Milpa\Console\OperationRunner;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\Console\OperationStoppedException;
use Milpa\Console\SchemaCoercer;
use Milpa\Console\SchemaCoercionException;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\RouteResult;
use Milpa\Interfaces\Di\DIContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Proyecta operaciones a HTTP: una ruta por operación, y el controlador genérico al que apuntan.
 *
 * Es las dos mitades de ADR-0035 en una clase, y a propósito: {@see self::project()} produce un
 * VALOR —el modelo de ruta, sin montar nada ni consultar el contenedor— y {@see self::routes()} +
 * {@see self::handle()} materializan. Que convivan es lo que permite preguntar qué expone una
 * operación sin levantar un servidor.
 *
 * `handle()` busca la operación de la ruta que hizo match, deja que la política decida si quien
 * llama puede, aplica la compuerta de confirmación en dos pasos para lo que muta, junta ruta + query
 * + cuerpo en una sola bolsa de entrada, la valida contra el esquema declarado, llama al handler de
 * la operación y serializa lo que devuelva.
 *
 * ── LA IDENTIDAD ESTÁ DEL OTRO LADO DE UNA INTERFAZ ─────────────────────────────────────────────
 *
 * Esta clase no conoce `milpa/auth`. Quien sabe quién llama es {@see OperationHttpPolicy}, y por eso
 * el proyector pudo mudarse a `milpa/console` —junto a los otros tres— sin arrastrar identidad al
 * piso mínimo del framework. Vivía en `milpa/skeleton`, que era la única casa que tenía; cuando
 * skeleton se retiró como puerta de entrada, ésta era la capacidad que se iba con él.
 *
 * ── EL ENFORCEMENT VA EN `handle()`, NO EN EL MIDDLEWARE DE LA RUTA ─────────────────────────────
 *
 * Hay UNA instancia sirviendo TODAS las operaciones, y el `middleware[]` de una ruta se resuelve por
 * class-string a una única instancia compartida — que no puede cargar la lista de scopes de cada
 * operación. El handler genérico es el único lugar donde se sabe de qué operación se trata.
 *
 * ── UNA SOLA INSTANCIA POR APP ─────────────────────────────────────────────────────────────────
 *
 * Cada ruta sintetizada apunta a `HandlerReference(self::class, 'handle')`, que se resuelve por esa
 * misma clave al despachar. Si dos plugins registraran su propia instancia, la última ganaría la
 * ranura del contenedor y las rutas de la primera resolverían a una instancia que no conoce su
 * operación — y contestarían 404.
 *
 * ── THE STATUS IS READ FROM THE ANSWER ─────────────────────────────────────────────────────────
 *
 * What an operation answered decides its status: 201/200 by its declaration when it answered, and
 * {@see self::ANSWERED_NO} when what it answered is a negative verdict — a boolean `ok: false` at the root of its
 * result, the convention {@see OperationRunner::verdict()} owns and the terminal's exit code already honours. The
 * body is the operation's own either way.
 *
 * A call that never got that far says why too. An {@see OperationRefusedException} is the house's decision, and
 * answers with the status, the code and the message it carries; a body declared as JSON that is not JSON is a 400.
 * Any other exception is a failure, and its 500 repeats nothing of it.
 */
final class HttpProjector implements SurfaceProjector
{
    /**
     * The status of an operation that RAN and answered no.
     *
     * 409, not 422: 422 is this projector's «the input did not fit the schema», and a caller has to be able to tell
     * «fix your request» from «the house said no». Not 403 either — the projector cannot know whether the refusal
     * was about authority, and the door's own 403 means the call never reached the operation.
     */
    public const int ANSWERED_NO = 409;

    /** @var array<string, Operation> keyed by operation name */
    private array $operations = [];

    /**
     * Las fábricas PSR-17 se inyectan y no se instancian.
     *
     * Un paquete de proyección no tiene por qué elegirle a nadie su implementación de PSR-7: quien
     * monta la app ya tiene una, y pedir la interfaz es lo que evita que `milpa/console` arrastre
     * una segunda a un árbol que ya la tiene.
     *
     * @param iterable<Operation> $operations
     */
    public function __construct(
        iterable $operations,
        private readonly DIContainerInterface $container,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly SchemaCoercer $coercer = new SchemaCoercer(),
        private readonly ConfirmTokens $tokens = new ConfirmTokenStore(),
        // La política se inyecta y ya no se hereda: es el eje `Intent -> Policy -> Signer`, y tenerla
        // como colaborador es lo que permite verla, sustituirla y probarla sola.
        private readonly ?OperationHttpPolicy $policy = null,
        private readonly ?\Milpa\Interfaces\Event\MilpaEventDispatcherInterface $dispatcher = null,
        // Where the detail of a failed operation goes, since it never goes to the client. Without one
        // the detail goes to `error_log()`, the SAPI's own log: dropping it would trade a leak for a
        // failure nobody can find the next day.
        private readonly ?LoggerInterface $logger = null,
    ) {
        foreach ($operations as $op) {
            if ($op->supportsSurface('http')) {
                $this->operations[$op->name] = $op;
            }
        }
    }

    /** La superficie que proyecta — con la que el registro de projectors lo encuentra. */
    public function surface(): string
    {
        return 'http';
    }

    /**
     * Si esta operación se ofrece por HTTP.
     *
     * Un proyector que reclamara todas expondría por la red las que su autor declaró sólo para la
     * terminal, que es la clase de fuga que nadie revisa porque nadie la escribió.
     */
    public function supports(Operation $op): bool
    {
        return $op->supportsSurface('http');
    }

    /**
     * La ruta que HTTP expone para esta operación, como valor: no monta nada, no atiende nada, no
     * consulta al contenedor.
     */
    public function project(Operation $op): HttpRouteModel
    {
        return new HttpRouteModel(
            method: $this->methodFor($op)->value,
            path: $this->pathFor($op),
            name: $op->name,
            scopes: $op->scopes,
            permission: $op->permission,
        );
    }

    /**
     * Una ruta por operación, todas apuntando al mismo handler genérico.
     *
     * @return list<Route>
     */
    public function routes(): array
    {
        $routes = [];
        foreach ($this->operations as $op) {
            $routes[] = new Route(
                path: $this->pathFor($op),
                methods: $this->methodFor($op),
                name: $op->name,
                handler: new HandlerReference(self::class, 'handle'),
            );
        }

        return $routes;
    }

    /**
     * Resolves the HTTP verb for an operation: honors an explicit `httpMethod` when declared on
     * the installed `milpa/command` contract, otherwise derives `POST` for mutating and `GET` for reads.
     */
    private function methodFor(Operation $op): HttpMethod
    {
        $declaredMethod = get_object_vars($op)['httpMethod'] ?? null;
        if (\is_string($declaredMethod) && $declaredMethod !== '') {
            $declared = HttpMethod::tryFrom(strtoupper($declaredMethod));
            if ($declared !== null) {
                return $declared;
            }
        }

        return $op->mutating ? HttpMethod::POST : HttpMethod::GET;
    }

    /** Atiende una petición ya ruteada: autoriza, confirma, valida, ejecuta y serializa. */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $result = $request->getAttribute(RouteResult::ATTRIBUTE);

        $route = null;
        $parameters = [];
        if ($result instanceof RouteResult) {
            $route = $result->route;
            $parameters = $result->parameters;
        }

        $op = $route?->name !== null ? ($this->operations[$route->name] ?? null) : null;

        if ($op === null) {
            return $this->json(404, ['error' => 'operation not found']);
        }

        // Una operación SIN scopes ni permiso no toca nada de esto: es idéntica a como corría antes
        // de que existiera política, y por eso un host sin identidad puede exponer operaciones.
        if ($op->scopes !== [] || $op->permission !== null) {
            if ($this->policy === null) {
                throw $op->permission !== null
                    ? UnguardedOperationException::permissioned($op->name, $op->permission)
                    : UnguardedOperationException::scoped($op->name, $op->scopes);
            }

            $denied = $this->policy->enforce($op, $request);
            if ($denied !== null) {
                return $denied;
            }
        }

        $body = $this->bodyParameters($request);
        if ($body === null) {
            return $this->refused(400, 'invalid_json', 'Request body is not valid JSON.');
        }

        // Check each source before merging. A matching body must never hide a conflicting query.
        $raw = $parameters;
        foreach ([$request->getQueryParams(), $body] as $source) {
            foreach ($source as $key => $value) {
                if (!\is_string($key)) {
                    continue;
                }
                if (isset($parameters[$key])) {
                    $candidate = \is_int($value) ? (string) $value : $value;
                    if ($candidate !== $parameters[$key]) {
                        return $this->json(422, ['errors' => ["field '{$key}' conflicts with the matched path parameter"]]);
                    }
                    continue;
                }
                $raw[$key] = $value;
            }
        }

        if (Consent::demanded($op)) {
            $token = $request->getHeaderLine('Confirm-Token');
            if ($token === '') {
                return $this->json(428, [
                    'requires_confirmation' => true,
                    'confirm_token' => $this->tokens->issue($op->name),
                ]);
            }
            if (!$this->tokens->consume($token, $op->name)) {
                return $this->json(428, [
                    'requires_confirmation' => true,
                    'error' => 'invalid or expired confirmation token',
                    'confirm_token' => $this->tokens->issue($op->name),
                ]);
            }
        }

        try {
            $input = $this->coercer->coerce($op->inputSchema ?? [], $raw);
        } catch (SchemaCoercionException $e) {
            return $this->json(422, ['errors' => $e->errors]);
        }

        // Por el runner, como las otras tres superficies: es donde viven los ganchos y el veredicto.
        try {
            /** @var mixed $data */
            $data = (new OperationRunner($this->container, $this->dispatcher))
                ->run($op, $input, 'http', $this->contextoDe($request, $op), $this->authorityFrom($request));
        } catch (OperationStoppedException $e) {
            // Detenida por un listener: 409, porque no es culpa de quien llamó ni un error del
            // servidor — es un estado que impide correrla ahora.
            return $this->json(409, ['error' => $e->getMessage(), 'code' => 'MILPA_OPERATION_STOPPED']);
        } catch (OperationRefusedException $e) {
            // The house said no and wrote the sentence for the caller. BEFORE the catch below, which would
            // answer the same decision as a 500 and keep the reason to itself.
            return $this->refused($e->httpStatus, $e->errorCode, $e->getMessage());
        } catch (\Throwable $e) {
            return $this->failed($request, $op, $e);
        }

        // WHAT IT ANSWERED DECIDES THE STATUS, NOT HOW IT WAS DECLARED (greenhouse decisions/0583). An operation
        // that ran and answered `ok: false` said no: 409, with its own body untouched — the status says the house
        // refused, the body says why, and never the other way round. The rule is the runner's, the one the terminal
        // exits 1 on. 422 stays «the input did not fit the schema», so a caller can tell «fix your request» from
        // «the house said no»; and the 409 above, of a call a listener stopped, carries no `ok` to mistake it for.
        if (!OperationRunner::verdict($data)) {
            return $this->json(self::ANSWERED_NO, $data);
        }

        $status = $op->mutating && $this->methodFor($op) === HttpMethod::POST ? 201 : 200;

        return $this->json($status, $data);
    }

    /**
     * The fields the body carries, or null when it was declared as JSON and is not.
     *
     * Null and not an empty list: `[]` is what a caller who sent nothing gets, and reading a truncated
     * body as nothing sent ran the operation on an input nobody wrote. A body that never claimed to be
     * JSON claims nothing this method could hold it to, so it still counts as no fields.
     *
     * @return array<array-key, mixed>|null
     */
    private function bodyParameters(ServerRequestInterface $request): ?array
    {
        $contentType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($contentType === 'application/x-www-form-urlencoded') {
            $parsed = $request->getParsedBody();
            if (\is_array($parsed) && $parsed !== []) {
                return $parsed;
            }
            parse_str((string) $request->getBody(), $fields);

            return $fields;
        }

        $content = (string) $request->getBody();
        $body = json_decode($content, true);
        $declaredJson = $contentType === 'application/json' || str_ends_with($contentType, '+json');
        if ($declaredJson && $content !== '' && json_last_error() !== \JSON_ERROR_NONE) {
            return null;
        }

        return \is_array($body) ? $body : [];
    }

    /**
     * Quién está corriendo esto, traducido de lo que la autenticación ya dejó en la petición.
     *
     * ── POR QUÉ AQUÍ Y NO EN EL CONTENEDOR ──────────────────────────────────────────────────────
     *
     * Porque la identidad es de la PETICIÓN y el contenedor es de la aplicación. Guardarla ahí crea
     * estado ambiental: una operación puede olvidarse de leer al actor y seguir funcionando, y el
     * contenedor puede conservar el de la petición anterior. Aquí se traduce y viaja.
     *
     * ── LO QUE SE TRADUCE Y LO QUE SE DEJA ──────────────────────────────────────────────────────
     *
     * InvocationContext carries attribution only. Scope authority travels separately through
     * authorityFrom(), for a driver that originates further governed calls. Admission to the outer
     * operation does not authorize its child calls (greenhouse decisions/0316).
     *
     * Sin actor autenticado se devuelve un contexto **sin actor** —no uno con el proceso del servidor
     * en su lugar—. Poner `www-data` donde iba una persona convierte una cadena de custodia real en
     * una falsa, y una operación que exija atribución tiene que poder negarse.
     */
    private function contextoDe(ServerRequestInterface $request, Operation $op): InvocationContext
    {
        // SE LEE EL ATRIBUTO, NO LA CLASE. Este paquete no depende de `milpa/auth` y no debe:
        // acoplarlo obligaría a que cualquiera que quiera servir operaciones por HTTP se traiga el
        // sistema de identidad. El atributo `milpa.auth` es la costura, y quien lo pone declara su
        // forma — un actor con `id`. Sin esa forma, no hay actor.
        $auth = $request->getAttribute('milpa.auth');
        $ejecutor = (getenv('USER') ?: getenv('USERNAME') ?: 'unknown') . '@' . (gethostname() ?: 'unknown');
        $actor = \is_object($auth) && property_exists($auth, 'actor') ? $auth->actor : null;
        $actorId = \is_object($actor) && property_exists($actor, 'id') && \is_string($actor->id) ? $actor->id : null;

        $correlationId = $this->correlationIdOf($request);

        if ($actorId !== null && $actorId !== '') {
            return InvocationContext::web(
                actor: 'actor:' . $actorId,
                // LA DECISIÓN QUE AUTORIZÓ, nombrada. Sin esto «autorizado» es una palabra: la
                // operación se nombra a sí misma como la decisión bajo la que corrió.
                authorizationId: $op->name,
                executor: $ejecutor,
                correlationId: $correlationId,
            );
        }

        return new InvocationContext(
            actor: null,
            verified: false,
            channel: 'web',
            executor: $ejecutor,
            correlationId: $correlationId,
        );
    }

    /**
     * Resolves an inbound HTTP correlation identifier without coupling to `milpa/telemetry`:
     * prefers a telemetry request attribute when present, then `X-Correlation-Id`, `X-Request-Id`,
     * and finally the 32-hex W3C `traceparent` trace-id (greenhouse decisions/0650).
     */
    private function correlationIdOf(ServerRequestInterface $request): ?string
    {
        $telemetry = $request->getAttribute('milpa.telemetry.context');
        if (\is_object($telemetry) && property_exists($telemetry, 'correlationId') && \is_string($telemetry->correlationId) && $telemetry->correlationId !== '') {
            return $telemetry->correlationId;
        }

        foreach (['X-Correlation-Id', 'X-Request-Id'] as $header) {
            $value = trim($request->getHeaderLine($header));
            if ($value !== '') {
                return $value;
            }
        }

        $traceparent = trim($request->getHeaderLine('traceparent'));
        if ($traceparent !== '' && preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/', strtolower($traceparent), $m) === 1) {
            if ($m[1] !== str_repeat('0', 32) && $m[2] !== str_repeat('0', 16)) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * Carry the authenticated request's authority separately from attribution, for handlers that
     * originate governed tool calls. Empty or absent scopes never become a local wildcard.
     * No request identity is stored in the application container (greenhouse decisions/0316).
     */
    private function authorityFrom(ServerRequestInterface $request): ToolContext
    {
        $auth = $request->getAttribute('milpa.auth');
        $authenticated = \is_object($auth) && \is_callable([$auth, 'isAuthenticated']) && $auth->isAuthenticated();
        $actor = $authenticated && property_exists($auth, 'actor') ? $auth->actor : null;
        $id = \is_object($actor) && property_exists($actor, 'id') && \is_string($actor->id) ? $actor->id : null;
        $scopes = \is_object($actor) && property_exists($actor, 'scopes') && \is_array($actor->scopes)
            ? array_values(array_filter($actor->scopes, '\\is_string'))
            : [];

        return new ToolContext(principal: $id, channel: 'web', scopes: $scopes);
    }

    /**
     * La ruta de una operación: la que declaró, o una derivada de su nombre (`_` → `-`, `:` → `/`).
     */
    private function pathFor(Operation $op): string
    {
        if ($op->path !== null) {
            return $op->path;
        }
        $segments = array_map(
            static fn (string $s): string => str_replace('_', '-', $s),
            explode(':', $op->name),
        );

        $this->assertValidDerivedSegments($op->name, $segments);

        return '/' . implode('/', $segments);
    }

    /**
     * Protege una ruta DERIVADA —nunca una declarada— de degenerar en algo que la gramática del
     * router no puede expresar: un segmento vacío (`//` o una barra final) o con `{`/`}`, que
     * formaría a medias un parámetro que nadie quiso. Falla al sintetizar la ruta, en el arranque, en
     * vez de registrar en silencio una ruta rota.
     *
     * @param list<string> $segments
     */
    private function assertValidDerivedSegments(string $name, array $segments): void
    {
        foreach ($segments as $segment) {
            if ($segment === '' || str_contains($segment, '{') || str_contains($segment, '}')) {
                throw new \InvalidArgumentException(
                    "Operation '{$name}' derives an invalid HTTP path segment from its name "
                    . "(derived path: '/" . implode('/', $segments) . "'). "
                    . 'Set an explicit path: on the Operation instead of relying on derivation.',
                );
            }
        }
    }

    /**
     * The 500 of an operation that threw: no part of the exception crosses to the client.
     *
     * It used to answer `{"error": $e->getMessage()}`, and a message is whatever the thrower wrote —
     * measured downstream (app-docentes ST-0013), with the database down it was the driver's text:
     * host, port, SQLSTATE. The rule is the one `milpa/runtime`'s ExceptionMiddleware keeps
     * (greenhouse decisions/0215): the message and the trace go to the log, joined to the response by
     * a random reference, and the body says only that it failed.
     *
     * It does NOT map exception types to statuses: a database that is down being a 503 is a decision
     * the app makes — the runner already hands it the exception in `operation.executed`.
     */
    private function failed(ServerRequestInterface $request, Operation $op, \Throwable $e): ResponseInterface
    {
        // Random per failure: it names an OCCURRENCE, never the app, the route or the user.
        $reference = bin2hex(random_bytes(8));

        $context = [
            'operation' => $op->name,
            'class' => $e::class,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'message' => $e->getMessage(),
            'reference' => $reference,
            'exception' => $e,
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
        ];
        if ($this->logger !== null) {
            $this->logger->error('Operation {operation} failed: {class} at {file}:{line} — {message} [ref {reference}]', $context);
        } else {
            error_log(\sprintf(
                'Operation %s failed: %s at %s:%d — %s [ref %s]',
                $op->name,
                $e::class,
                $e->getFile(),
                $e->getLine(),
                $e->getMessage(),
                $reference,
            ));
        }

        return $this->json(500, ['ok' => false, 'error' => 'internal_error', 'reference' => $reference]);
    }

    /**
     * The 4xx of a call that was turned away before it could answer: a code for the program, a sentence for
     * the person. Never stored by a cache, because the next attempt — signed, repaired — may be let through.
     *
     * The sentence may quote text nobody checked, so bytes that are not UTF-8 are substituted: refusing to
     * encode them would send an empty body and lose the code with them.
     */
    private function refused(int $status, string $error, string $message): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream((string) json_encode(
                ['ok' => false, 'error' => $error, 'message' => $message],
                \JSON_INVALID_UTF8_SUBSTITUTE,
            )));
    }

    private function json(int $status, mixed $data): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream((string) json_encode($data)));
    }
}
