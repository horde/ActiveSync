<?php

/**
 * Unit tests for Find per-hit fetch error handling during result encoding.
 *
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2026 The Horde Project
 * @package   ActiveSync
 */

namespace Horde\ActiveSync\Request;

use Horde_ActiveSync_Driver_Base;
use Horde_ActiveSync_Exception;
use Horde_ActiveSync_Exception_TemporaryFailure;
use Horde_ActiveSync_Log_Logger;
use Horde_ActiveSync_Request_Find;
use Horde_Exception_NotFound;
use Horde_Log_Handler_Null;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Horde_ActiveSync_Wbxml_Encoder;
use Throwable;

#[CoversClass(Horde_ActiveSync_Request_Find::class)]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class FindEncodeResultTest extends TestCase
{
    public function testEncodeResultSkipsNotFoundMessages()
    {
        $find = $this->_findWithDriverThrowing(
            new Horde_Exception_NotFound('gone')
        );

        $this->assertFalse(
            $this->_encodeResult($find, [
                'uniqueid' => 'INBOX:42',
                'searchfolderid' => 'INBOX',
            ])
        );
    }

    public function testEncodeResultSkipsActiveSyncFetchErrors()
    {
        $find = $this->_findWithDriverThrowing(
            new Horde_ActiveSync_Exception('IMAP error reported by server.')
        );

        $this->assertFalse(
            $this->_encodeResult($find, [
                'uniqueid' => 'INBOX/Archive:99',
                'searchfolderid' => 'INBOX/Archive',
            ])
        );
    }

    public function testEncodeResultRethrowsTemporaryFailure()
    {
        $find = $this->_findWithDriverThrowing(
            new Horde_ActiveSync_Exception_TemporaryFailure('disconnect')
        );

        $this->expectException(Horde_ActiveSync_Exception_TemporaryFailure::class);
        $this->_encodeResult($find, [
            'uniqueid' => 'INBOX:7',
            'searchfolderid' => 'INBOX',
        ]);
    }

    public function testFormatFindFetchErrorIncludesDetails()
    {
        $find = (new ReflectionClass(Horde_ActiveSync_Request_Find::class))
            ->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(Horde_ActiveSync_Request_Find::class))
            ->getMethod('_formatFindFetchError');

        $e = new Horde_ActiveSync_Exception('IMAP error reported by server.');
        $e->details = 'NO [NONEXISTENT] Mailbox does not exist';

        $this->assertSame(
            'IMAP error reported by server. [NO [NONEXISTENT] Mailbox does not exist]',
            $method->invoke($find, $e)
        );
    }

    /**
     * @param Throwable $e
     */
    protected function _findWithDriverThrowing(Throwable $e): Horde_ActiveSync_Request_Find
    {
        $driver = $this->createMock(Horde_ActiveSync_Driver_Base::class);
        $driver->method('itemOperationsFetchMailbox')->willThrowException($e);

        $find = (new ReflectionClass(Horde_ActiveSync_Request_Find::class))
            ->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($find);
        $ref->getProperty('_driver')->setValue($find, $driver);
        $ref->getProperty('_encoder')->setValue(
            $find,
            $this->createMock(Horde_ActiveSync_Wbxml_Encoder::class)
        );
        $ref->getProperty('_logger')->setValue(
            $find,
            new Horde_ActiveSync_Log_Logger(new Horde_Log_Handler_Null())
        );

        return $find;
    }

    /**
     * @param Horde_ActiveSync_Request_Find $find
     * @param array $row
     */
    protected function _encodeResult(Horde_ActiveSync_Request_Find $find, array $row): bool
    {
        $method = (new ReflectionClass(Horde_ActiveSync_Request_Find::class))
            ->getMethod('_encodeResult');

        return $method->invoke($find, $row, 'mailbox', ['preview' => 255], 0);
    }
}
