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

namespace Milpa\Console\Tests\Identity;

use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\Identity\SignedEffectAuditLog;
use Milpa\Console\OperationSigner;
use Milpa\Container\DIContainer;
use Milpa\Plugin\Contracts\AppRoot;
use Milpa\ToolRuntime\Identity\FileNonceLedger;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorizer;
use Milpa\ToolRuntime\Identity\SignatureVerifier;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use PHPUnit\Framework\TestCase;

/**
 * Proves the two-entry `--sign` executor audit ledger (greenhouse decisions/0675):
 * - Entry 1 (`intent`) is written before handler execution; failure to write fails closed (0 handler runs).
 * - Entry 2 (`outcome`) is written after handler completion (ok, refused, or error) with matching `id`.
 * - Only `argumentsSha256` is recorded — raw input secrets never appear in the audit file.
 */
final class SignedEffectAuditLogTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-signed-audit-' . bin2hex(random_bytes(5));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testSignedCallWritesIntentBeforeHandlerAndOutcomeAfterWithoutLeakingSecrets(): void
    {
        $container = new DIContainer();
        $container->registerService(AppRoot::class, new AppRoot($this->root));
        $ledgerPath = SignedEffectAuditLog::under(new AppRoot($this->root))->path();

        $sawIntentInsideHandler = false;
        $op = new Operation(
            name: 'secrets:rotate',
            description: 'Rotate a secret',
            handler: static function (array $input) use ($ledgerPath, &$sawIntentInsideHandler): array {
                $sawIntentInsideHandler = is_file($ledgerPath)
                    && \count(file($ledgerPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: []) === 1;

                return ['ok' => true, 'rotated' => true];
            },
            inputSchema: [
                'type' => 'object',
                'properties' => ['token' => ['type' => 'string']],
            ],
            mutating: true,
            requiresConfirmation: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery),
        );

        $runner = $this->signedRunner();
        $lines = [];
        $exit = $runner->run($op, ['--token=SUPER_SECRET_TOKEN_XYZ', '--sign'], $container, static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertTrue($sawIntentInsideHandler, 'Entry 1 (intent) MUST exist on disk BEFORE the handler executes.');

        $raw = (string) file_get_contents($ledgerPath);
        self::assertStringNotContainsString('SUPER_SECRET_TOKEN_XYZ', $raw);

        $entries = array_map(
            static fn (string $l): array => json_decode($l, true, 512, \JSON_THROW_ON_ERROR),
            file($ledgerPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [],
        );
        self::assertCount(2, $entries);
        self::assertSame('intent', $entries[0]['phase']);
        self::assertSame('outcome', $entries[1]['phase']);
        self::assertSame($entries[0]['id'], $entries[1]['id']);
        self::assertSame('secrets:rotate', $entries[0]['operation']);
        self::assertSame('AABBCCDD11223344', $entries[0]['signerFingerprint']);
        self::assertStringStartsWith('sha256:', $entries[0]['argumentsSha256']);
        self::assertSame('ok', $entries[1]['status']);
        self::assertSame(0, $entries[1]['exitCode']);
    }

    public function testUnwritableAuditLedgerFailsClosedBeforeHandlerExecutes(): void
    {
        $container = new DIContainer();
        $container->registerService(AppRoot::class, new AppRoot($this->root));

        // Block the audit directory path by placing a regular file where `storage/audit` would be created.
        mkdir($this->root . '/storage', 0o775, true);
        file_put_contents($this->root . '/storage/audit', 'blocked-by-regular-file');

        $ran = 0;
        $op = new Operation(
            name: 'danger:mutate',
            description: 'Mutates state',
            handler: static function () use (&$ran): array {
                $ran++;

                return ['ok' => true];
            },
            mutating: true,
            requiresConfirmation: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Irreversible),
        );

        $lines = [];
        $exit = $this->signedRunner()->run($op, ['--sign'], $container, static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(1, $exit);
        self::assertSame(0, $ran, 'Handler MUST NOT execute when Entry 1 (intent) cannot be written.');
        self::assertStringContainsString('audit intent could not be recorded', implode("\n", $lines));
    }

    public function testThrowingAndRefusedHandlersStillWriteOutcomeEntryAndUnsignedReadsWriteNothing(): void
    {
        $container = new DIContainer();
        $container->registerService(AppRoot::class, new AppRoot($this->root));
        $ledgerPath = SignedEffectAuditLog::under(new AppRoot($this->root))->path();

        // 1. Unsigned read-only op writes nothing.
        $readOp = new Operation(
            name: 'status:read',
            description: 'Read status',
            handler: static fn (): array => ['ok' => true],
            effects: EffectProfile::readOnly(),
        );
        self::assertSame(0, $this->signedRunner()->run($readOp, [], $container, static function (): void {
        }));
        self::assertFileDoesNotExist($ledgerPath);

        // 2. Signed throwing op writes intent + error outcome (with errorType, no raw message).
        $boomOp = new Operation(
            name: 'danger:boom',
            description: 'Throws',
            handler: static function (): never {
                throw new \RuntimeException('INTERNAL_SECRET_MESSAGE');
            },
            mutating: true,
            requiresConfirmation: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery),
        );
        self::assertSame(1, $this->signedRunner()->run($boomOp, ['--sign'], $container, static function (): void {
        }));

        // 3. Signed refused op (`ok: false`) writes intent + refused outcome.
        $refusedOp = new Operation(
            name: 'danger:refused',
            description: 'Returns ok false',
            handler: static fn (): array => ['ok' => false, 'reason' => 'no'],
            mutating: true,
            requiresConfirmation: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery),
        );
        self::assertSame(1, $this->signedRunner()->run($refusedOp, ['--sign'], $container, static function (): void {
        }));

        $raw = (string) file_get_contents($ledgerPath);
        self::assertStringNotContainsString('INTERNAL_SECRET_MESSAGE', $raw);
        $entries = array_map(
            static fn (string $l): array => json_decode($l, true, 512, \JSON_THROW_ON_ERROR),
            file($ledgerPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [],
        );
        self::assertCount(4, $entries);
        self::assertSame('error', $entries[1]['status']);
        self::assertSame('RuntimeException', $entries[1]['errorType']);
        self::assertSame('refused', $entries[3]['status']);
        self::assertSame(1, $entries[3]['exitCode']);
    }

    private function signedRunner(): CliRunner
    {
        $signer = new class () implements OperationSigner {
            public function sign(string $operation, array $input, string $host, int $now): array
            {
                $auth = new OperationAuthorization(
                    operation: $operation,
                    arguments: $input,
                    host: $host,
                    issuedAt: gmdate('Y-m-d\TH:i:s\Z', $now),
                    nonce: bin2hex(random_bytes(8)),
                );

                return [$auth->canonical(), 'FAKE-SIG'];
            }
        };

        $verifier = new class () implements SignatureVerifier {
            public function verify(string $payload, string $signature): ?VerifiedSigner
            {
                return new VerifiedSigner('AABBCCDD11223344', 'Rod <rodrigo@teamx.agency>');
            }
        };

        $authorizer = new OperationAuthorizer(
            $verifier,
            new FileNonceLedger($this->root . '/storage/authorizations'),
        );

        return new CliRunner(signer: $signer, authorizer: $authorizer, verifier: $verifier);
    }
}
