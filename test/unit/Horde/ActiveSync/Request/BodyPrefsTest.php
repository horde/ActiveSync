<?php

/**
 * Unit tests for parsing AirSyncBase BodyPreference blocks.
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
use Horde_ActiveSync_Log_Logger;
use Horde_ActiveSync_Request_Sync;
use Horde_ActiveSync_Request_SyncBase;
use Horde_ActiveSync_Wbxml_Encoder;
use Horde_Log_Handler_Null;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Horde_ActiveSync_Request_SyncBase::_bodyPrefs() probes for a fixed set of
 * children. Like the Sync OPTIONS loop fixed in PR #132, it must consume a
 * child it does not know instead of peeking at it forever.
 */
#[CoversClass(Horde_ActiveSync_Request_SyncBase::class)]
class BodyPrefsTest extends TestCase
{
    public function testKnownChildrenAreParsed()
    {
        $options = $this->_parseBodyPrefs(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, '2');
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TRUNCATIONSIZE, '4096');
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_ALLORNONE, '1');
        });

        $this->assertSame(
            ['type' => '2', 'truncationsize' => '4096', 'allornone' => '1'],
            $options['bodyprefs']['2']
        );
    }

    public function testUnknownChildAfterKnownChildDoesNotLoop()
    {
        $options = $this->_parseBodyPrefs(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, '2');
            // Not a BodyPreference child; the parser must skip it.
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONVERSATIONMODE, '1');
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TRUNCATIONSIZE, '4096');
        });

        $this->assertSame(
            ['type' => '2', 'truncationsize' => '4096'],
            $options['bodyprefs']['2']
        );
    }

    public function testUnknownChildBeforeKnownChildIsSkipped()
    {
        $options = $this->_parseBodyPrefs(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONVERSATIONMODE, '1');
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, '1');
        });

        $this->assertSame(['type' => '1'], $options['bodyprefs']['1']);
    }

    public function testUnknownChildWithNestedContentIsSkippedWhole()
    {
        $options = $this->_parseBodyPrefs(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, '2');
            // An unknown container with its own children must be consumed
            // as one unit, including the nested end tags.
            $encoder->startTag(Horde_ActiveSync::SYNC_OPTIONS);
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_MAXITEMS, '10');
            $encoder->endTag();
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_PREVIEW, '255');
        });

        $this->assertSame(
            ['type' => '2', 'preview' => '255'],
            $options['bodyprefs']['2']
        );
    }

    public function testUnknownEmptyChildIsSkipped()
    {
        $options = $this->_parseBodyPrefs(function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, '2');
            $encoder->startTag(Horde_ActiveSync::SYNC_CONVERSATIONMODE, false, true);
        });

        $this->assertSame(['type' => '2'], $options['bodyprefs']['2']);
    }

    /**
     * Encode one BodyPreference block, then run _bodyPrefs() on it.
     *
     * @param callable $body  Writes the BodyPreference children.
     *
     * @return array  The options array _bodyPrefs() filled in.
     */
    protected function _parseBodyPrefs(callable $body): array
    {
        $stream = fopen('php://memory', 'wb+');
        $encoder = new Horde_ActiveSync_Wbxml_Encoder($stream);
        $encoder->startWBXML();
        $encoder->startTag(Horde_ActiveSync::SYNC_SYNCHRONIZE);
        $encoder->startTag(Horde_ActiveSync::AIRSYNCBASE_BODYPREFERENCE);
        $body($encoder);
        $encoder->endTag();
        $encoder->endTag();

        rewind($stream);
        $decoder = new BoundedWbxmlDecoder($stream);
        $decoder->readWbxmlHeader();
        $this->assertNotFalse(
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_SYNCHRONIZE)
        );
        $this->assertNotFalse(
            $decoder->getElementStartTag(Horde_ActiveSync::AIRSYNCBASE_BODYPREFERENCE)
        );

        $ref = new ReflectionClass(Horde_ActiveSync_Request_Sync::class);
        $sync = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('_decoder')->setValue($sync, $decoder);
        $ref->getProperty('_logger')->setValue(
            $sync,
            new Horde_ActiveSync_Log_Logger(new Horde_Log_Handler_Null())
        );

        $options = [];
        $ref->getMethod('_bodyPrefs')->invokeArgs($sync, [&$options]);

        return $options;
    }

    protected function _leaf(Horde_ActiveSync_Wbxml_Encoder $encoder, $tag, $content)
    {
        $encoder->startTag($tag);
        $encoder->content($content);
        $encoder->endTag();
    }
}
