<?php

/**
 * Unit tests for parsing Sync OPTIONS.
 *
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2026 The Horde Project
 * @package   ActiveSync
 */

namespace Horde\ActiveSync\Request;

use Horde\ActiveSync\Test\Support\BoundedWbxmlDecoder;
use Horde_ActiveSync;
use Horde_ActiveSync_Driver_Base;
use Horde_ActiveSync_Request_Sync;
use Horde_ActiveSync_Wbxml_Encoder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Regression tests for Horde_ActiveSync_Request_Sync::_parseSyncOptions().
 *
 * https://github.com/horde/ActiveSync/pull/132 fixed an infinite loop when a
 * known OPTIONS child was followed by an element the parser does not handle.
 */
#[CoversClass(Horde_ActiveSync_Request_Sync::class)]
#[AllowMockObjectsWithoutExpectations]
class SyncOptionsTest extends TestCase
{
    public function testUnknownElementAfterKnownElementDoesNotLoop()
    {
        $collection = $this->_parseOptions(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONVERSATIONMODE, '1');
        });

        $this->assertSame('3', $collection['filtertype']);
        $this->assertArrayNotHasKey('conversationmode', $collection);
    }

    public function testUnknownElementBeforeKnownElementIsSkipped()
    {
        $collection = $this->_parseOptions(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONVERSATIONMODE, '1');
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
        });

        $this->assertSame('3', $collection['filtertype']);
    }

    public function testBodyPreferenceBeforeKnownElementKeepsBoth()
    {
        $collection = $this->_parseOptions(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $encoder->startTag(Horde_ActiveSync::AIRSYNCBASE_BODYPREFERENCE);
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, (string) Horde_ActiveSync::BODYPREF_TYPE_HTML);
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TRUNCATIONSIZE, '1024');
            $encoder->endTag();
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
        });

        $this->assertSame('3', $collection['filtertype']);
        $this->assertSame(
            ['type' => (string) Horde_ActiveSync::BODYPREF_TYPE_HTML, 'truncationsize' => '1024'],
            $collection['bodyprefs'][Horde_ActiveSync::BODYPREF_TYPE_HTML]
        );
    }

    public function testBodyPreferenceFollowedByUnknownElementDoesNotLoop()
    {
        $collection = $this->_parseOptions(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $encoder->startTag(Horde_ActiveSync::AIRSYNCBASE_BODYPREFERENCE);
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, (string) Horde_ActiveSync::BODYPREF_TYPE_HTML);
            $encoder->endTag();
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONVERSATIONMODE, '1');
        });

        $this->assertArrayHasKey(Horde_ActiveSync::BODYPREF_TYPE_HTML, $collection['bodyprefs']);
        // No FilterType sent: parser defaults to "no filter" per the specs.
        $this->assertSame('0', $collection['filtertype']);
    }

    /**
     * Encode a Sync OPTIONS block, then run _parseSyncOptions() on it.
     *
     * @param callable $body  Writes the OPTIONS children via the encoder.
     *
     * @return array  The resulting collection array.
     */
    protected function _parseOptions(callable $body): array
    {
        $stream = fopen('php://memory', 'wb+');
        $encoder = new Horde_ActiveSync_Wbxml_Encoder($stream);
        $encoder->startWBXML();
        $encoder->startTag(Horde_ActiveSync::SYNC_SYNCHRONIZE);
        $encoder->startTag(Horde_ActiveSync::SYNC_OPTIONS);
        $body($encoder);
        $encoder->endTag();
        $encoder->endTag();

        rewind($stream);
        // A regression of the PR #132 loop re-reads the same element forever;
        // the bounded decoder turns that into a test error, not a hung run.
        $decoder = new BoundedWbxmlDecoder($stream);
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

        return $collection;
    }

    protected function _leaf(Horde_ActiveSync_Wbxml_Encoder $encoder, $tag, $content)
    {
        $encoder->startTag($tag);
        $encoder->content($content);
        $encoder->endTag();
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
