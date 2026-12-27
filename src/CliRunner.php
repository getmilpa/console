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

namespace Milpa\Console;

use Milpa\Command\Operation;
use Milpa\Command\InvocationContext;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use Milpa\ToolRuntime\PolicyGate;
use Milpa\ToolRuntime\Policy\AuthorizationResult;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Console\Rendering\CliRenderer;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Console\Identity\AuthorizationLedger;
use Milpa\Console\Identity\SignedEffectAuditLog;
use Milpa\Plugin\Contracts\AppRoot;
use Milpa\ToolRuntime\Identity\FileNonceLedger;
use Milpa\ToolRuntime\Identity\ExplainsRefusal;
use Milpa\ToolRuntime\Identity\GnupgSignatureVerifier;
use Milpa\ToolRuntime\Identity\SignatureRefusal;
use Milpa\ToolRuntime\Identity\SignatureVerifier;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorizer;

/**
 * Corre una operación en la terminal: deriva la entrada desde argv, pasa la compuerta de
 * consentimiento cuando la operación la exige, ejecuta y reporta.
 *
 * Salió de CliProjector porque escribía. Un projector produce un modelo y nada más (ADR-0035,
 * cláusula 1); todo lo que emite texto, resuelve servicios o ejecuta un handler es materialización,
 * y ese es el trabajo de esta clase.
 *
 * ── LO QUE TODAVÍA ESTÁ ENREDADO, DICHO ─────────────────────────────────────────────────────────
 *
 * La compuerta de firma vive aquí adentro, y no porque sea su lugar: es POLÍTICA, y la política no
 * pertenece ni a la proyección ni a la materialización. Vive en el eje `Intent → Policy → Signer`,
 * que ADR-0035 declara explícitamente fuera de su alcance. Sacarla es una decisión con su propio
 * ADR; mientras tanto queda nombrada aquí para que nadie la confunda con parte de ejecutar.
 *
 * The signature gate owns its wording. In JSON mode the renderer wraps a refusal as one error
 * document, while the human receipt and any storage warning travel separately on stderr.
 */
final class CliRunner
{
    /**
     * El renderer es un default y no una dependencia obligatoria: un host que sólo quiere correr
     * operaciones no debería tener que elegir formato para empezar. Cambiarlo por
     * {@see \Milpa\Console\Rendering\JsonCliRenderer} no toca ni esta clase ni el projector, que es
     * exactamente lo que la segunda cláusula de ADR-0035 pide poder hacer.
     *
     * @param (\Closure(VerifiedSigner): ?ToolContext)|null $signerAuthority resolves the host's current
     *                                                                       recognition after verification
     */
    public function __construct(
        private readonly SchemaCoercer $coercer = new SchemaCoercer(),
        private readonly ?OperationSigner $signer = null,
        private readonly ?OperationAuthorizer $authorizer = null,
        private readonly CliRenderer $renderer = new PlainTextCliRenderer(),
        // Opcional, como en todo lo demás: un host que no cablea eventos corre igual y lo que pierde
        // son los ganchos, no la capacidad.
        private readonly ?MilpaEventDispatcherInterface $dispatcher = null,
        private readonly ?\Closure $signerAuthority = null,
        private readonly ?ToolContext $callerAuthority = null,
        // THE VERIFIER, for the same reason `$signer` is here: without it, the branch that composes
        // the default authorizer — the one that decides WHERE replay protection is written — could
        // only be exercised with a real key, so it was never exercised at all.
        private readonly ?SignatureVerifier $verifier = null,
        // THE BOOK OF SEQUENCE RECEIPTS (greenhouse decisions/0500). Null keeps the door exactly as
        // it was: every call that needs a signature asks for one, and a signed call leaves nothing.
        private readonly ?SequenceReceipts $receipts = null,
        // TWO-ENTRY AUDIT LEDGER FOR SIGNED EFFECTS (greenhouse decisions/0675). When omitted,
        // resolved automatically from AppRoot when registered in the container.
        private readonly ?SignedEffectAuditLog $auditLog = null,
    ) {
    }

    /**
     * Turns `--sign` into a verified authorization for exactly this call, or refuses.
     *
     * The refusal paths matter as much as the success one, so each says what happened and what to
     * do: a card that declined is not a bad signature, and a bad signature is not an expired one.
     *
     * The receipt returns to the caller for scope judgment before it can reach a handler.
     * Verification alone cannot spend the authority of a recognized signer (greenhouse 0317).
     *
     * @param array<string, mixed>   $input
     * @param list<string>           $argv
     * @param callable(string): void $out
     *
     * @return GrantedAuthorization|int the verified receipt, or the refusal exit code
     */
    private function authorizeBySignature(Operation $op, array $input, array $argv, callable $out, DIContainerInterface $container): GrantedAuthorization|int
    {
        if (!\in_array('--sign', $argv, true)) {
            // SAY THE FACT THE GATE READ, not one the operation may never have declared: a read with no
            // EffectProfile carries Unknown on every axis (GOV-05, greenhouse decisions/0227) and is demanded
            // for THAT — telling its author it «mutates» sends them to fix the wrong thing.
            $why = $op->mutating
                ? 'mutates'
                : ($op->effects === null
                    ? 'never declared its effects (unclassified counts as the maximum)'
                    : 'demands consent');
            return $this->refuseSignature(
                $out,
                "This operation {$why} and needs your authorization. Re-run with --sign.",
                '',
                '  --sign signs THIS call — the operation, these arguments, this host — with your',
                '  key. The authorization cannot be presented for a different target, which is',
                '  what a confirmation flag could never promise.',
            );
        }

        $host = gethostname() ?: 'unknown-host';
        $now = time();

        $signer = $this->signer ?? new GnupgOperationSigner();
        $signed = $signer->sign($op->name, $input, $host, $now);
        if ($signed === null) {
            // Declining at the card lands here, and so does a missing key. Both mean the operation
            // does not run, and neither is an error in the operation. A signer that can tell them
            // apart says which, and the one way out (greenhouse decisions/0551): on a new house the
            // usual case is no key at all, and «declined, or no key» left that person guessing.
            $why = $signer instanceof ExplainsSigningFailure ? $signer->whyNotSigned() : null;

            return $this->refuseSignature(
                $out,
                '✗ Nothing was signed, so nothing was authorized.',
                '  ' . ($why->reason ?? 'Either the signature was declined, or no usable key was found.'),
                ...array_map(static fn (string $line): string => '  ' . $line, $why->remedy ?? []),
            );
        }

        [$payload, $signature] = $signed;

        $authorizer = $this->authorizer;
        if ($authorizer === null) {
            // THE LEDGER LIVES WHERE THE APP LIVES, and this asked the FILE where it was instead.
            //
            // `dirname(__DIR__, 2)` is `platform/` from a checkout and `vendor/milpa/` from an
            // installed app, so replay protection was being written INSIDE `vendor/` — measured
            // landing at `vendor/milpa/storage/authorizations/<nonce>` on a real signed run
            // (greenhouse evidence/0990). `rm -rf vendor && composer install` is the routine
            // recovery of this ecosystem, and it wipes the one record that stops a still-fresh
            // authorization from being presented twice. A guard whose state lives in the directory
            // everyone treats as disposable stops guarding without saying so.
            //
            // So the app says where it lives, and if it does not, this REFUSES. Defaulting back to
            // a path under this file would be the silent version of the same defect — «no pude
            // leerlo» is a state, not a zero (greenhouse decisions/0312).
            $root = $container->has(AppRoot::class) ? $container->get(AppRoot::class) : null;
            if (! $root instanceof AppRoot || trim($root->path) === '') {
                return $this->refuseSignature(
                    $out,
                    '✗ This app does not say where it lives, so an authorization cannot be spent.',
                    '',
                    '  The replay ledger has to be written somewhere this app owns. Register',
                    '  Milpa\\Plugin\\Contracts\\AppRoot in the container — `config/boot.php` does it',
                    '  in one line — or hand this runner an OperationAuthorizer of your own.',
                );
            }

            $authorizer = new OperationAuthorizer(
                $this->verifier ?? new GnupgSignatureVerifier(),
                new FileNonceLedger(AuthorizationLedger::under($root)),
            );
        }

        $verdict = $authorizer->authorize($op->name, $input, $host, $payload, $signature, $now);
        if (!$verdict->granted) {
            return $this->refuseSignature($out, '✗ ' . (string) $verdict->reason);
        }

        // And carried, not just printed: the verdict used to end at that banner, which left a
        // handler wanting to persist the grant as an assertion (greenhouse decisions/0056) with
        // nothing but its own retelling. The RAW payload and signature travel with it because the
        // receipt doctrine (greenhouse evidence/0254) requires a consumer to RE-VERIFY, and a
        // paraphrase cannot be re-verified. The guards are for the types, not for doubt: a granted
        // verdict always carries its signer, and a payload the authorizer just accepted parses.
        $authorization = OperationAuthorization::fromCanonical($payload);
        if ($authorization !== null && $verdict->signer !== null) {
            return new GrantedAuthorization($authorization, $verdict->signer, $payload, $signature);
        }

        return $this->refuseSignature($out, 'The verified signature did not produce a usable authorization receipt.');
    }

    /** @param callable(string): void $out */
    private function refuseSignature(callable $out, string ...$lines): int
    {
        if ($this->renderer instanceof JsonCliRenderer) {
            $lines = $this->renderer->presentError(implode("\n", $lines));
        }
        foreach ($lines as $line) {
            $out($line);
        }

        return 1;
    }

    /** @param callable(string): void $out */
    private function signatureNotice(callable $out, string $message): void
    {
        if ($this->renderer instanceof JsonCliRenderer) {
            file_put_contents('php://stderr', $message . PHP_EOL, FILE_APPEND);

            return;
        }

        $out($message);
    }

    /**
     * Turns raw argv tokens into the typed input the handler declares.
     *
     * Separate from {@see self::run()} because what gets SIGNED has to be what RUNS: the
     * signature is over the derived arguments, so they have to exist before the gate, not after.
     *
     * @param list<string> $argv tokens after the command name
     *
     * @return array<string, mixed>
     *
     * @throws SchemaCoercionException
     */
    public function deriveInput(Operation $op, array $argv): array
    {
        // `--sign` controls this surface; it is not input for the operation. The original argv stays
        // intact for the signature gate, while the schema sees only the arguments it declares.
        $inputArgv = array_values(array_filter($argv, static fn (string $token): bool => $token !== '--sign'));

        return $this->coercer->coerce($op->inputSchema ?? [], $this->rawBag($inputArgv, $op->inputSchema ?? []));
    }

    /**
     * Runs the operation on this surface: derive input, pass the consent gate when the operation
     * demands it, execute, and report through `$out`.
     *
     * Returns a process exit code rather than a value — 0 ran, 1 refused or failed — which is the
     * shape a shell reads. That it executes at all is the deviation ADR-0035 names: a projector
     * should produce a model and let a renderer materialize it.
     *
     * @param list<string>           $argv
     * @param callable(string): void $out
     */
    public function run(Operation $op, array $argv, DIContainerInterface $container, callable $out): int
    {
        try {
            $input = $op->inputSchema !== null ? $this->deriveInput($op, $argv) : $this->rawBag($argv);
        } catch (SchemaCoercionException $e) {
            foreach ($this->renderer->presentError($e->getMessage()) as $linea) {
                $out($linea);
            }

            return 1;
        }

        // THE ARGUMENTS GO IN, because a descent is resolved for a CALL and not for an operation
        // in the abstract (greenhouse decisions/0029, measured inert in evidence/0152). The input is
        // already derived above, so this surface has them; the catalogue surfaces do not, and there
        // the ceiling stays up.
        $authority = $this->callerAuthority;
        $policy = new PolicyGate();
        $hostPolicy = $container->has(\Milpa\ToolRuntime\Contracts\CallPolicy::class)
            ? $container->get(\Milpa\ToolRuntime\Contracts\CallPolicy::class) : null;
        if ($hostPolicy instanceof \Milpa\ToolRuntime\Contracts\CallPolicy) {
            $policy->setCallPolicy($hostPolicy);
        }
        $tool = new \Milpa\ToolRuntime\ToolDefinition(
            McpProjector::toolName($op->name),
            $op->description,
            $op->inputSchema ?? [],
            $op->handler,
            scopes: $op->scopes,
            mutating: $op->mutating,
        );
        $admission = $this->admit($policy, $authority ?? ToolContext::cli(), $tool, $op, $input, $container);
        if (!$admission->allowed) {
            foreach ($this->renderer->presentError((string) $admission->reason) as $line) {
                $out($line);
            }
            return 1;
        }
        $context = null;
        $granted = null;
        $cited = null;
        $signing = \in_array('--sign', $argv, true);
        $sequence = $this->receipts !== null ? $op->sequenceFor($input) : null;
        $standing = !$signing && $sequence !== null ? $this->receipts->standing($sequence) : null;
        if ($sequence !== null && $standing !== null) {
            // A CALL THAT CONTINUES A SIGNED SEQUENCE CITES ITS RECEIPT (greenhouse decisions/0458,
            // 0500). The first call paid the ceremony; this one runs under it — re-verified here,
            // bound to THIS sequence, and judged against who the signer is today. If any of that
            // fails it refuses: a sequence opened by a seat never widens to the terminal's default
            // because its receipt stopped holding.
            $cited = $this->citeReceipt($op, $sequence, $standing);
            if (\is_string($cited) || $cited instanceof SignatureRefusal) {
                // A key missing from the keyring is not a tampered receipt (greenhouse evidence/1071, B9): say
                // which it was, and the one step that fits it.
                $why = $cited instanceof SignatureRefusal ? 'its signature does not verify: ' . $cited->sentence() : $cited;
                return $this->refuseSignature(
                    $out,
                    '✗ This call continues a signed sequence, and its receipt no longer holds: ' . $why . '.',
                    '  Nothing ran. ' . ($cited instanceof SignatureRefusal ? $cited->remedy() : 'Re-run with --sign to open the sequence again under a signature of today.'),
                );
            }
            try {
                $authority = $this->signerAuthority?->__invoke($cited['signer']) ?? $authority;
            } catch (\Throwable $error) {
                foreach ($this->renderer->presentError($error->getMessage()) as $line) {
                    $out($line);
                }

                return 1;
            }
            if ($authority !== null) {
                $scope = $this->admit($policy, $authority, $tool, $op, $input, $container);
                if (!$scope->allowed) {
                    foreach ($this->renderer->presentError((string) $scope->reason) as $line) {
                        $out($line);
                    }

                    return 1;
                }
            }
            $context = new InvocationContext(
                actor: 'key:' . $cited['signer']->fingerprint,
                verified: true,
                channel: 'cli',
                authorizationId: $cited['receipt'],
            );
            $this->signatureNotice($out, '✓ continuing under the signature of ' . $cited['signer']->principal() . ' (' . substr($cited['receipt'], 0, 19) . '…)');
            $this->receipts->cited($sequence, $op->name, $cited['receipt']);
        } elseif (Consent::demanded($op, $input) || $signing) {
            // The input has to be derived first now, which is the whole reason the order changed:
            // `--yes` could be answered before knowing what the arguments were, because it never
            // referred to them. A signature is over the arguments, so there is nothing to sign
            // until they exist.
            $authorized = $this->authorizeBySignature($op, $input, $argv, $out, $container);
            if (\is_int($authorized)) {
                return $authorized;
            }

            // A signature proves the current caller; the host's recognition bounds what it may do.
            // Never recover that caller from an old session's ownership assertion (greenhouse 0317).
            try {
                $authority = $this->signerAuthority?->__invoke($authorized->signer) ?? $authority;
            } catch (\Throwable $error) {
                foreach ($this->renderer->presentError($error->getMessage()) as $line) {
                    $out($line);
                }

                return 1;
            }
            if ($authority !== null) {
                $scope = $this->admit($policy, $authority, $tool, $op, $input, $container);
                if (!$scope->allowed) {
                    foreach ($this->renderer->presentError((string) $scope->reason) as $line) {
                        $out($line);
                    }

                    return 1;
                }
            }
            $context = new InvocationContext(
                actor: 'key:' . $authorized->signer->fingerprint,
                verified: true,
                channel: 'cli',
                authorizationId: 'sha256:' . hash('sha256', $authorized->payload),
            );
            // Publish only after both checks passed: a refused caller must leave no usable grant.
            $this->signatureNotice($out, '✓ authorized by ' . $authorized->signer->principal());
            $container->registerService(GrantedAuthorization::class, $authorized);
            $granted = $authorized;
        }

        $auditLog = null;
        $auditIntentId = null;
        $auditSigner = $granted !== null ? $granted->signer : ($cited !== null ? $cited['signer'] : null);
        if ($auditSigner !== null) {
            $auditLog = $this->resolveAuditLog($container);
            if ($auditLog !== null) {
                try {
                    $auditIntentId = $auditLog->recordIntent(
                        $op->name,
                        $auditSigner,
                        $context->authorizationId ?? '',
                        $input,
                        'cli',
                    );
                } catch (\Throwable $auditError) {
                    return $this->refuseSignature(
                        $out,
                        '✗ Signed-effect audit intent could not be recorded; nothing ran.',
                        '  ' . $auditError->getMessage(),
                    );
                }
            }
        }

        // Por el runner y no a mano: es la única costura por la que pasan las cuatro superficies, y
        // por lo tanto el único lugar donde un gancho ve TODO. Cuando esto resolvía el handler por su
        // cuenta, un listener que auditaba una operación que muta la veía por MCP y no aquí.
        try {
            /** @var mixed $result */
            $result = (new OperationRunner($container, $this->dispatcher))->run($op, $input, 'cli', $context, $authority);
        } catch (OperationStoppedException $e) {
            $this->recordAuditOutcome($auditLog, $auditIntentId, $op->name, $auditSigner, 'stopped', 1, get_debug_type($e));
            $this->settleReceipt($sequence, $op, $granted, $cited, null, $out);
            foreach ($this->renderer->presentError($e->getMessage()) as $linea) {
                $out($linea);
            }

            return 1;
        } catch (\Throwable $e) {
            $this->recordAuditOutcome($auditLog, $auditIntentId, $op->name, $auditSigner, 'error', 1, get_debug_type($e));
            $this->settleReceipt($sequence, $op, $granted, $cited, null, $out);
            foreach ($this->renderer->presentError($e->getMessage()) as $linea) {
                $out($linea);
            }

            return 1;
        }
        $this->settleReceipt($sequence, $op, $granted, $cited, $result, $out);

        // Un entero sigue siendo un CÓDIGO DE SALIDA y no un resultado que pintar: es la convención
        // con que un handler dice «ya reporté yo». Todo lo demás va al renderer, incluido `null` —
        // que devuelve cero líneas, no una línea vacía.
        if (\is_int($result)) {
            $this->recordAuditOutcome($auditLog, $auditIntentId, $op->name, $auditSigner, $result === 0 ? 'ok' : 'refused', $result);

            return $result;
        }

        $ok = OperationRunner::verdict($result);
        $exitCode = $ok ? 0 : 1;
        $this->recordAuditOutcome($auditLog, $auditIntentId, $op->name, $auditSigner, $ok ? 'ok' : 'refused', $exitCode);
        foreach ($this->renderer->present($result, $ok) as $linea) {
            $out($linea);
        }

        return $exitCode;
    }

    private function resolveAuditLog(DIContainerInterface $container): ?SignedEffectAuditLog
    {
        if ($this->auditLog !== null) {
            return $this->auditLog;
        }
        $root = $container->has(AppRoot::class) ? $container->get(AppRoot::class) : null;

        return $root instanceof AppRoot && trim($root->path) !== ''
            ? SignedEffectAuditLog::under($root)
            : null;
    }

    private function recordAuditOutcome(
        ?SignedEffectAuditLog $auditLog,
        ?string $intentId,
        string $operation,
        ?VerifiedSigner $signer,
        string $status,
        int $exitCode,
        ?string $errorType = null,
    ): void {
        if ($auditLog === null || $intentId === null || $signer === null) {
            return;
        }
        try {
            $auditLog->recordOutcome($intentId, $operation, $signer, $status, $exitCode, $errorType);
        } catch (\Throwable) {
            // Outcome write failure after execution must not mask the operation's outcome.
        }
    }

    /**
     * The authority verdict for one call: its scopes through the PolicyGate, then — for a finite
     * caller — its permission through the host's {@see OperationPermissionPolicy}.
     *
     * Up to 0.22.1 only the scopes were judged here: the ToolDefinition carried `scopes` and never
     * `permission`, so an enrolled seat signing a leg, or a scoped token, ran a permission-typed
     * operation unjudged while a scopes-typed one was refused. A caller whose authority holds the
     * terminal's wildcard (`*`: the local shell, or a signer the house recognizes as owner) is not
     * asked — the wildcard already passes every scope here, and that trust model is unchanged. A
     * finite caller is refused when there is no policy to judge it: not knowing is not allowing.
     *
     * @param array<string, mixed> $input
     */
    private function admit(PolicyGate $gate, ToolContext $caller, \Milpa\ToolRuntime\ToolDefinition $tool, Operation $op, array $input, DIContainerInterface $container): AuthorizationResult
    {
        $scope = $gate->authorizeCall($caller, $tool, $input);
        if (!$scope->allowed || $op->permission === null || $caller->hasScope('*')) {
            return $scope;
        }

        $judge = $container->has(OperationPermissionPolicy::class) ? $container->get(OperationPermissionPolicy::class) : null;
        if (!$judge instanceof OperationPermissionPolicy) {
            return AuthorizationResult::denied(\sprintf(
                "Operation '%s' requires the permission '%s' and this host wired no %s to judge '%s'. Nothing ran.",
                $op->name,
                $op->permission,
                OperationPermissionPolicy::class,
                (string) $caller->principal,
            ));
        }

        return PermissionCallPolicy::judge($judge, $op, $caller, $input);
    }

    /**
     * Whether the standing receipt authorizes THIS call to continue its sequence, re-checked now.
     *
     * Four ways to be wrong, each its own refusal (greenhouse decisions/0500): the bytes were
     * altered or the key no longer signs (gpg answers no GOODSIG for an expired or revoked key); the
     * stored fingerprint is not the live one; the payload signed another operation (one this operation does not
     * name in {@see Operation::$citesReceiptsOf}) or another host;
     * or the signed arguments name a DIFFERENT sequence — a receipt lifted from another session
     * fails here with no extra machinery, because the binding was signed. Freshness and the nonce
     * are not asked again: this is not the authorization of this call but the citation of the one
     * that opened the sequence, and the book stops returning it when the sequence ends.
     *
     * @param array<string, mixed> $standing
     *
     * @return array{signer: VerifiedSigner, receipt: string}|SignatureRefusal|string the signer and receipt id, or why not
     */
    private function citeReceipt(Operation $op, string $sequence, array $standing): array|SignatureRefusal|string
    {
        $payload = $standing['payload'] ?? null;
        $signature = $standing['signature'] ?? null;
        if (!\is_string($payload) || $payload === '' || !\is_string($signature) || $signature === '') {
            return 'the kept receipt carries no signed bytes to re-verify';
        }
        $verifier = $this->verifier ?? new GnupgSignatureVerifier();
        $signer = $verifier->verify($payload, $signature);
        if ($signer === null) {
            // Refused already; the explanation only names which refusal it was, and never grants.
            $refusal = $verifier instanceof ExplainsRefusal ? $verifier->whyNot($payload, $signature) : null;

            return $refusal ?? 'its signature does not verify — the receipt was altered, or the key expired or was revoked';
        }
        if (($standing['fingerprint'] ?? null) !== $signer->fingerprint) {
            return 'the key it names is not the key that signed it';
        }
        $authorization = OperationAuthorization::fromCanonical($payload);
        if ($authorization === null) {
            return 'the signed payload is not an operation authorization';
        }
        // Its own operation's receipt, or one the operation NAMES (greenhouse decisions/0526 §2: `agent:answer` names
        // `agent`, so a signed chat in ask mode answers its own questions). Never the other way round, and never
        // across sequences: the binding below still applies this operation's own `continues` to what was signed.
        if (!$op->mayCiteReceiptOf($authorization->operation)) {
            return "it signed '{$authorization->operation}', not '{$op->name}'";
        }
        $host = gethostname() ?: 'unknown-host';
        if ($authorization->host !== $host) {
            return "it was signed on host '{$authorization->host}', not on this one";
        }
        if ($op->sequenceFor($authorization->arguments) !== $sequence) {
            return "it was signed for a different sequence than «{$sequence}»";
        }

        return ['signer' => $signer, 'receipt' => 'sha256:' . hash('sha256', $payload)];
    }

    /**
     * Tell the book how a call that continues a sequence ended: keep the signature a signed call
     * ran under, or let a cited one say whether the sequence is over.
     *
     * After the call and not before, because the handler is what creates the sequence and its
     * result is what says whether the sequence ended. A book that cannot keep the receipt is said
     * out loud and fails closed: the next call simply asks for --sign.
     *
     * @param array{signer: VerifiedSigner, receipt: string}|string|null $cited
     * @param callable(string): void                                     $out
     */
    private function settleReceipt(?string $sequence, Operation $op, ?GrantedAuthorization $granted, array|string|null $cited, mixed $result, callable $out): void
    {
        if ($sequence === null || $this->receipts === null) {
            return;
        }
        try {
            if ($granted !== null) {
                $this->receipts->record($sequence, $op->name, $granted, $result);
            } elseif (\is_array($cited)) {
                $this->receipts->settled($sequence, $op->name, $result);
            }
        } catch (\Throwable $error) {
            $this->signatureNotice($out, '  (the signature could not be kept for this sequence — the next call will ask for --sign: ' . $error->getMessage() . ')');
        }
    }

    /**
     * The elements of a flag value that is a JSON list, or null when it is not one.
     *
     * Only a LIST counts — a JSON object, a scalar or a malformed string is a single element, as it
     * always was. The first character is checked before decoding so an ordinary value is never handed
     * to the parser at all.
     *
     * @return list<mixed>|null
     */
    private static function jsonList(string $value): ?array
    {
        $trimmed = ltrim($value);
        if ($trimmed === '' || $trimmed[0] !== '[') {
            return null;
        }
        try {
            $decoded = json_decode($trimmed, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) && array_is_list($decoded) ? $decoded : null;
    }

    /**
     * Los tokens `--clave=valor` como bolsa cruda, consultando el esquema para saber qué se repite.
     *
     * Una bandera que aparece dos veces gana la última, SALVO que su propiedad esté declarada
     * `type: array` — entonces se acumulan en una lista. Sin esta consulta el protocolo de tokens no
     * podía transportar una lista en absoluto: la bolsa sólo producía cadenas y la rama `array` del
     * coercer exige un arreglo ya hecho, así que una entrada repetible quedaba imposible de
     * satisfacer desde una terminal. Se descubrió al convertir un comando con filtros repetibles.
     *
     * Que la forma dependa del ESQUEMA y no de cuántas veces se escribió la bandera es deliberado:
     * `--producer=a` con una sola aparición tiene que llegar como lista de uno, o el consumidor
     * tendría que aceptar las dos formas y ahí nace el `is_array()` defensivo de siempre.
     *
     * @param list<string>         $argv
     * @param array<string, mixed> $inputSchema
     *
     * @return array<string, string|list<mixed>>
     */
    private function rawBag(array $argv, array $inputSchema = []): array
    {
        /** @var array<string, array<string, mixed>> $propiedades */
        $propiedades = \is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [];

        $bag = [];
        foreach ($argv as $token) {
            if (!str_starts_with($token, '--')) {
                continue;
            }
            $cuerpo = substr($token, 2);
            [$clave, $valor] = str_contains($cuerpo, '=') ? explode('=', $cuerpo, 2) : [$cuerpo, '1'];

            if (($propiedades[$clave]['type'] ?? null) === 'array') {
                /** @var list<mixed> $previo */
                $previo = \is_array($bag[$clave] ?? null) ? $bag[$clave] : [];
                // A LIST OF OBJECTS HAS NO OTHER SPELLING ON A TERMINAL (greenhouse evidence/0995). The
                // convention here is one flag per element — `--tag=a --tag=b` — and that can only carry
                // scalars. So `screen:declare --columns='[{"key":"title","label":"Title"}]'` arrived as a
                // list of ONE STRING, the coercer took it as an array, and the screen rendered with no
                // columns: an operation whose schema asks for objects was inexpressible from the one surface
                // a human types into. A value that is itself a JSON list is taken as its elements; every
                // other value is still one element, so a repeated scalar flag behaves exactly as before.
                $lista = self::jsonList($valor);
                if ($lista !== null) {
                    array_push($previo, ...$lista);
                } else {
                    $previo[] = $valor;
                }
                $bag[$clave] = $previo;

                continue;
            }

            $bag[$clave] = $valor;
        }

        return $bag;
    }
}
