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

namespace Milpa\Console\Identity;

use Milpa\Plugin\Contracts\AppRoot;
use Milpa\ToolRuntime\Identity\VerifiedSigner;

/**
 * Two-entry append-only audit ledger for signed terminal effects (greenhouse decisions/0675).
 *
 * Entry 1 (`intent`) is written BEFORE the operation handler runs and fails closed: if the intent
 * record cannot be durably appended, the runner refuses execution before any side effect occurs.
 * Entry 2 (`outcome`) is written AFTER execution (success, refused verdict, vetoed, or exception)
 * correlated by the exact same `id`, storing only `argumentsSha256` and never raw input secrets.
 */
final readonly class SignedEffectAuditLog
{
    public const RELATIVE_PATH = 'storage/audit/signed-effects.jsonl';

    public function __construct(
        private string $path,
    ) {
        if (trim($path) === '') {
            throw new \InvalidArgumentException('SignedEffectAuditLog path cannot be empty.');
        }
    }

    /**
     * Resolves the canonical signed-effect audit ledger under the declared application root.
     */
    public static function under(AppRoot $root): self
    {
        return new self(rtrim($root->path, '/') . '/' . self::RELATIVE_PATH);
    }

    /**
     * Absolute path of the JSONL audit ledger.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Appends Entry 1 (`intent`) before executing `$operation`. Throws on write failure so callers fail closed.
     *
     * @param array<string, mixed> $input
     *
     * @throws \RuntimeException when the intent record cannot be persisted
     */
    public function recordIntent(
        string $operation,
        VerifiedSigner $signer,
        string $authorizationId,
        array $input,
        string $surface = 'cli',
    ): string {
        $id = 'sea-' . bin2hex(random_bytes(12));
        $entry = [
            'id' => $id,
            'phase' => 'intent',
            'at' => gmdate(\DATE_ATOM),
            'operation' => $operation,
            'surface' => $surface,
            'signerFingerprint' => $signer->fingerprint,
            'signerPrincipal' => $signer->principal(),
            'authorizationId' => $authorizationId,
            'argumentsSha256' => self::digestInput($input),
        ];

        $this->append($entry);

        return $id;
    }

    /**
     * Appends Entry 2 (`outcome`) after execution completes, correlated by `$intentId`.
     *
     * @throws \RuntimeException when the outcome record cannot be persisted
     */
    public function recordOutcome(
        string $intentId,
        string $operation,
        VerifiedSigner $signer,
        string $status,
        int $exitCode,
        ?string $errorType = null,
    ): void {
        $entry = [
            'id' => $intentId,
            'phase' => 'outcome',
            'at' => gmdate(\DATE_ATOM),
            'operation' => $operation,
            'signerFingerprint' => $signer->fingerprint,
            'status' => $status,
            'exitCode' => $exitCode,
        ];
        if ($errorType !== null && $errorType !== '') {
            $entry['errorType'] = $errorType;
        }

        $this->append($entry);
    }

    /**
     * Deterministic SHA-256 digest of coerced arguments (key-order independent, zero raw secrets stored).
     *
     * @param array<string, mixed> $input
     */
    public static function digestInput(array $input): string
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (!\is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map($normalize, $value);
        };

        $encoded = json_encode($normalize($input), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return 'sha256:' . hash('sha256', $encoded);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function append(array $entry): void
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create signed-effect audit directory: ' . $dir);
        }

        $line = json_encode($entry, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n";
        $written = @file_put_contents($this->path, $line, \FILE_APPEND | \LOCK_EX);
        if ($written !== \strlen($line)) {
            throw new \RuntimeException('Cannot write signed-effect audit record to ' . $this->path);
        }
    }
}
