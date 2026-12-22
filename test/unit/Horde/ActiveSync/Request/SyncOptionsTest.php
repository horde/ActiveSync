<?php

/**
 * Unit tests for parsing Sync OPTIONS.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2026 Horde LLC (http://www.horde.org)
 * @package   ActiveSync
 */

namespace Horde\ActiveSync;

use Horde_ActiveSync;
use Horde_ActiveSync_Driver_Base;
use Horde_ActiveSync_Request_Sync;
use Horde_ActiveSync_Wbxml_Decoder;
use Horde_ActiveSync_Wbxml_Encoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * PR https://github.com/horde/ActiveSync/pull/132 regression test
 */
#[CoversClass(Horde_ActiveSync_Request_Sync::class)]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class SyncOptionsTest extends TestCase
{
    public function testUnknownElementAfterKnownElementDoesNotLoop()
    {
        $stream = fopen('php://memory', 'wb+');
        $encoder = new Horde_ActiveSync_Wbxml_Encoder($stream);
        $encoder->startWBXML();
        $encoder->startTag(Horde_ActiveSync::SYNC_SYNCHRONIZE);
        $encoder->startTag(Horde_ActiveSync::SYNC_OPTIONS);
        $encoder->startTag(Horde_ActiveSync::SYNC_FILTERTYPE);
        $encoder->content('3');
        $encoder->endTag();
        $encoder->startTag(Horde_ActiveSync::SYNC_CONVERSATIONMODE);
        $encoder->content('1');
        $encoder->endTag();
        $encoder->endTag();
        $encoder->endTag();

        rewind($stream);
        $decoder = new Horde_ActiveSync_Wbxml_Decoder($stream);
        $decoder->readWbxmlHeader();
        $this->assertNotFalse(
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_SYNCHRONIZE)
        );
        $this->assertNotFalse(
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_OPTIONS)
        );

        $sync = (new ReflectionClass(Horde_ActiveSync_Request_Sync::class))
            ->newInstanceWithoutConstructor();
        $this->_setProperty($sync, '_decoder', $decoder);
        $this->_setProperty($sync, '_device', (object) [
            'version' => Horde_ActiveSync::VERSION_TWELVEONE,
        ]);
        $this->_setProperty($sync, '_driver', $this->_driver());

        $collection = [];
        $method = (new ReflectionClass($sync))->getMethod('_parseSyncOptions');
        $method->invokeArgs($sync, [&$collection]);

        $this->assertSame('3', $collection['filtertype']);
    }

    protected function _driver()
    {
        $abstractMethods = array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(Horde_ActiveSync_Driver_Base::class))
                ->getMethods(ReflectionMethod::IS_ABSTRACT)
        );

        return $this->getMockBuilder(Horde_ActiveSync_Driver_Base::class)
            ->disableOriginalConstructor()
            ->onlyMethods($abstractMethods)
            ->getMock();
    }

    protected function _setProperty($object, $name, $value)
    {
        (new ReflectionClass($object))->getProperty($name)->setValue($object, $value);
    }
}
