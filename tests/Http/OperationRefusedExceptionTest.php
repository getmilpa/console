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

use Milpa\Console\Http\OperationRefusedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A refusal carries the status and the code a client reads, and can carry no other kind of status. */
final class OperationRefusedExceptionTest extends TestCase
{
    public function testItDefaultsToForbiddenAndStaysARuntimeException(): void
    {
        $refused = new OperationRefusedException('This operation needs a signature.');

        self::assertInstanceOf(\RuntimeException::class, $refused);
        self::assertSame('This operation needs a signature.', $refused->getMessage());
        self::assertSame(403, $refused->httpStatus);
        self::assertSame('operation_refused', $refused->errorCode);
        self::assertNull($refused->getPrevious());
    }

    public function testItCarriesTheStatusTheCodeAndTheCauseItWasGiven(): void
    {
        $cause = new \LogicException('the standing is not absorbed');

        $refused = new OperationRefusedException('Absorb the standing first.', 409, 'standing_not_absorbed', $cause);

        self::assertSame(409, $refused->httpStatus);
        self::assertSame('standing_not_absorbed', $refused->errorCode);
        self::assertSame($cause, $refused->getPrevious());
    }

    /** Both edges of the 4xx range are accepted. */
    public function testItAcceptsTheWholeClientErrorRange(): void
    {
        self::assertSame(400, (new OperationRefusedException('no', 400))->httpStatus);
        self::assertSame(499, (new OperationRefusedException('no', 499))->httpStatus);
    }

    /** @return iterable<string, array{int}> */
    public static function statusesThatAreNotARefusal(): iterable
    {
        yield 'success' => [200];
        yield 'last status below the range' => [399];
        yield 'first status above the range' => [500];
        yield 'nothing' => [0];
    }

    #[DataProvider('statusesThatAreNotARefusal')]
    public function testItRejectsAStatusOutsideTheClientErrorRange(int $status): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage((string) $status);

        new OperationRefusedException('no', $status);
    }

    #[DataProvider('blankCodes')]
    public function testItRejectsABlankErrorCode(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('error code');

        new OperationRefusedException('no', 403, $code);
    }

    /** @return iterable<string, array{string}> */
    public static function blankCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'only spaces' => ['  '];
    }
}
