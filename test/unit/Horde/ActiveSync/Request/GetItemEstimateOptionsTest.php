<?php

/**
 * Unit tests for parsing GETITEMESTIMATE folder OPTIONS.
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
use Horde_ActiveSync_Exception;
use Horde_ActiveSync_Log_Logger;
use Horde_ActiveSync_Request_GetItemEstimate;
use Horde_ActiveSync_Wbxml_Encoder;
use Horde_Log_Handler_Null;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The OPTIONS loop in GETITEMESTIMATE probes for a fixed set of children.
 * Like the Sync OPTIONS loop fixed in PR #132, it must consume a child it
 * does not know instead of peeking at it forever.
 */
#[CoversClass(Horde_ActiveSync_Request_GetItemEstimate::class)]
class GetItemEstimateOptionsTest extends TestCase
{
    public function testKnownChildrenAreParsed()
    {
        $options = $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FOLDERTYPE, 'Email');
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
        });

        $this->assertSame(['class' => 'Email', 'filtertype' => '3'], $options);
    }

    public function testUnknownChildAfterKnownChildDoesNotLoop()
    {
        $options = $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
            // Valid in a Sync OPTIONS block, not handled here.
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONFLICT, '1');
        });

        $this->assertSame(['filtertype' => '3'], $options);
    }

    public function testUnknownChildBeforeKnownChildIsSkipped()
    {
        $options = $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_CONFLICT, '1');
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
        });

        $this->assertSame(['filtertype' => '3'], $options);
    }

    public function testUnknownContainerIsSkippedWhole()
    {
        $options = $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
            // BodyPreference is legal in Sync OPTIONS. GETITEMESTIMATE
            // ignores it, but must step over the whole container.
            $encoder->startTag(Horde_ActiveSync::AIRSYNCBASE_BODYPREFERENCE);
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TYPE, '2');
            $this->_leaf($encoder, Horde_ActiveSync::AIRSYNCBASE_TRUNCATIONSIZE, '4096');
            $encoder->endTag();
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FOLDERTYPE, 'Email');
        });

        $this->assertSame(['filtertype' => '3', 'class' => 'Email'], $options);
    }

    public function testWindowSizeValueIsConsumed()
    {
        $options = $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_WINDOWSIZE, '50');
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
        });

        $this->assertSame(['filtertype' => '3'], $options);
    }

    public function testMaxItemsOutsideRecipientInfoFlagsInvalidCollection()
    {
        $options = $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_MAXITEMS, '10');
        });

        $this->assertSame(['invalidcollection' => true], $options);
    }

    public function testMaxItemsForRecipientInfoIsAccepted()
    {
        $options = $this->_parseOptions('RI', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_MAXITEMS, '10');
        });

        $this->assertSame([], $options);
    }

    public function testTruncatedStreamThrowsProtocolError()
    {
        $this->expectException(Horde_ActiveSync_Exception::class);

        $this->_parseOptions('INBOX', function (Horde_ActiveSync_Wbxml_Encoder $encoder) {
            $this->_leaf($encoder, Horde_ActiveSync::SYNC_FILTERTYPE, '3');
        }, truncate: true);
    }

    /**
     * Encode one OPTIONS block, then run _parseOptions() on it.
     *
     * @param string|null $collectionid  Folder id handed to the parser.
     * @param callable $body             Writes the OPTIONS children.
     * @param boolean $truncate          Drop the closing tags so the stream
     *                                   ends inside OPTIONS.
     *
     * @return array  The parsed options.
     */
    protected function _parseOptions($collectionid, callable $body, bool $truncate = false): array
    {
        $stream = fopen('php://memory', 'wb+');
        $encoder = new Horde_ActiveSync_Wbxml_Encoder($stream);
        $encoder->startWBXML();
        $encoder->startTag(Horde_ActiveSync_Request_GetItemEstimate::GETITEMESTIMATE);
        $encoder->startTag(Horde_ActiveSync::SYNC_OPTIONS);
        $body($encoder);
        if (!$truncate) {
            $encoder->endTag();
            $encoder->endTag();
        }

        rewind($stream);
        $decoder = new BoundedWbxmlDecoder($stream);
        $decoder->readWbxmlHeader();
        $this->assertNotFalse(
            $decoder->getElementStartTag(Horde_ActiveSync_Request_GetItemEstimate::GETITEMESTIMATE)
        );
        $this->assertNotFalse(
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_OPTIONS)
        );

        $ref = new ReflectionClass(Horde_ActiveSync_Request_GetItemEstimate::class);
        $request = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('_decoder')->setValue($request, $decoder);
        $ref->getProperty('_logger')->setValue(
            $request,
            new Horde_ActiveSync_Log_Logger(new Horde_Log_Handler_Null())
        );

        return $ref->getMethod('_parseOptions')->invoke($request, $collectionid);
    }

    protected function _leaf(Horde_ActiveSync_Wbxml_Encoder $encoder, $tag, $content)
    {
        $encoder->startTag($tag);
        $encoder->content($content);
        $encoder->endTag();
    }
}
