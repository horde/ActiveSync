<?php

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * @author Torben Dannhauer <torben@dannhauer.de>
 * @category Horde
 * @copyright 2026 The Horde Project
 * @license http://www.horde.org/licenses/gpl GPLv2
 * @package ActiveSync
 */

namespace Horde\ActiveSync\Exception;

use Horde_ActiveSync_Exception;
use Horde_ActiveSync_Exception_InvalidRequest;
use Horde_ActiveSync_Exception_Protocol;
use Horde_ActiveSync_Exception_StateGone;
use Horde_ActiveSync_Exception_TemporaryFailure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Pins the exception hierarchy introduced with
 * Horde_ActiveSync_Exception_Protocol: protocol failures share a common
 * parent, while storage/backend failures stay outside it.
 */
#[CoversNothing]
class ProtocolExceptionTest extends TestCase
{
    public function testProtocolExceptionIsAnActiveSyncException()
    {
        $e = new Horde_ActiveSync_Exception_Protocol('bad wbxml');

        $this->assertInstanceOf(Horde_ActiveSync_Exception::class, $e);
    }

    public function testInvalidRequestIsAProtocolException()
    {
        $e = new Horde_ActiveSync_Exception_InvalidRequest('missing element');

        $this->assertInstanceOf(Horde_ActiveSync_Exception_Protocol::class, $e);
        // Existing catch blocks on the base type must keep working.
        $this->assertInstanceOf(Horde_ActiveSync_Exception::class, $e);
    }

    public function testBackendFailuresAreNotProtocolExceptions()
    {
        $this->assertNotInstanceOf(
            Horde_ActiveSync_Exception_Protocol::class,
            new Horde_ActiveSync_Exception_StateGone('state gone')
        );
        $this->assertNotInstanceOf(
            Horde_ActiveSync_Exception_Protocol::class,
            new Horde_ActiveSync_Exception_TemporaryFailure('retry later')
        );
    }
}
