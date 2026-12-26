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

/**
 * The house decided not to run this call, and says so to whoever made it.
 *
 * Throw it from an {@see \Milpa\Console\OperationBoundary} or from a handler when the refusal is a
 * decision and not a failure: a missing signature or permission is a 403, a state that blocks the call
 * for now is a 409. {@see HttpProjector} answers with this status, this code and this message, while
 * any other exception stays a 500 that says nothing about itself.
 *
 * THE MESSAGE REACHES THE CLIENT. Write it for them, and never copy into it the message of an exception
 * you caught: pass that one as `$previous`, which is never sent.
 *
 * It extends \RuntimeException so that code which already catches a boundary's refusal keeps catching it,
 * and it is open so that a package with a refusal type of its own can give it a status without losing it.
 */
class OperationRefusedException extends \RuntimeException
{
    /**
     * @param string $message    the sentence the client reads
     * @param int    $httpStatus a client error, from 400 to 499
     * @param string $errorCode  the stable name a program branches on, e.g. `signature_required`
     *
     * @throws \InvalidArgumentException when the status is not a client error or the code is blank
     */
    public function __construct(
        string $message,
        public readonly int $httpStatus = 403,
        public readonly string $errorCode = 'operation_refused',
        ?\Throwable $previous = null,
    ) {
        if ($httpStatus < 400 || $httpStatus >= 500) {
            throw new \InvalidArgumentException("A refusal answers with a client error, from 400 to 499: {$httpStatus} is not one.");
        }
        if (trim($errorCode) === '') {
            throw new \InvalidArgumentException('A refusal needs an error code a program can branch on: it was blank.');
        }

        parent::__construct($message, 0, $previous);
    }
}
