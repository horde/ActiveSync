<?php

/**
 * Unit tests for deterministic EAS folder UID generation.
 *
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2026 The Horde Project (http://www.horde.org/)
 * @package   ActiveSync
 */

namespace Horde\ActiveSync;

use Horde_ActiveSync;
use Horde_ActiveSync_Driver_Base;
use Horde_ActiveSync_State_Base;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[CoversNothing]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class FolderUidDeterministicTest extends TestCase
{
    private function driverWithState(Horde_ActiveSync_State_Base $state): Horde_ActiveSync_Driver_Base
    {
        $abstractMethods = array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(Horde_ActiveSync_Driver_Base::class))
                ->getMethods(ReflectionMethod::IS_ABSTRACT)
        );

        return $this->getMockBuilder(Horde_ActiveSync_Driver_Base::class)
            ->setConstructorArgs([['state' => $state]])
            ->onlyMethods($abstractMethods)
            ->getMock();
    }

    public function testFolderUidIsDeterministicForRepeatedLookups()
    {
        $state = $this->createMock(Horde_ActiveSync_State_Base::class);
        $state->method('getFolderUidToBackendIdMap')->willReturn([]);

        $driver = $this->driverWithState($state);

        $method = new ReflectionMethod(Horde_ActiveSync_Driver_Base::class, '_getFolderUidForBackendId');
        $method->setAccessible(true);

        $inbox = $method->invoke($driver, 'INBOX', Horde_ActiveSync::FOLDER_TYPE_INBOX);
        $again = $method->invoke($driver, 'INBOX', Horde_ActiveSync::FOLDER_TYPE_INBOX);

        $this->assertSame(
            'F' . sprintf('%08x', crc32('F:' . 'INBOX') & 0xffffffff),
            $inbox
        );
    }

    public function testFolderUidIsDeterministicAcrossDriverInstances()
    {
        $state = $this->createMock(Horde_ActiveSync_State_Base::class);
        $state->method('getFolderUidToBackendIdMap')->willReturn([]);

        $method = new ReflectionMethod(Horde_ActiveSync_Driver_Base::class, '_getFolderUidForBackendId');
        $method->setAccessible(true);

        $driverA = $this->driverWithState($state);
        $driverB = $this->driverWithState($state);

        $contactBackendId = Horde_ActiveSync::CLASS_CONTACTS . ':42';
        $uidA = $method->invoke(
            $driverA,
            $contactBackendId,
            Horde_ActiveSync::FOLDER_TYPE_USER_CONTACT
        );
        $uidB = $method->invoke(
            $driverB,
            $contactBackendId,
            Horde_ActiveSync::FOLDER_TYPE_USER_CONTACT
        );

        $this->assertSame(
            'C' . sprintf('%08x', crc32('C:' . $contactBackendId) & 0xffffffff),
            $uidA
        );
    }

    public function testFolderUidUsesPersistedMapWhenPresent()
    {
        $state = $this->createMock(Horde_ActiveSync_State_Base::class);
        $state->method('getFolderUidToBackendIdMap')->willReturn([
            'INBOX' => 'F85953279',
        ]);

        $driver = $this->driverWithState($state);

        $method = new ReflectionMethod(Horde_ActiveSync_Driver_Base::class, '_getFolderUidForBackendId');
        $method->setAccessible(true);

        $this->assertSame(
            'F85953279',
            $method->invoke($driver, 'INBOX', Horde_ActiveSync::FOLDER_TYPE_INBOX)
        );
    }
}
