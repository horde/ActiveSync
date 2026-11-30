<?php

/**
 * Unit tests for Horde_ActiveSync_Connector_Exporter_Sync.
 *
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2026 Horde LLC (http://www.horde.org)
 * @package   ActiveSync
 */

namespace Horde\ActiveSync;

use Horde_ActiveSync;
use Horde_ActiveSync_Connector_Exporter_Sync;
use Horde_ActiveSync_Driver_Base;
use Horde_ActiveSync_Log_Logger;
use Horde_ActiveSync_Request_Sync;
use Horde_ActiveSync_State_Base;
use Horde_ActiveSync_Wbxml;
use Horde_ActiveSync_Wbxml_Decoder;
use Horde_ActiveSync_Wbxml_Encoder;
use Horde_Controller_Request_Mock;
use Horde_Log_Handler_Null;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Horde_ActiveSync_Device;
use Horde_ActiveSync_Message_Base;
use Horde_Exception_NotFound;

#[CoversClass(Horde_ActiveSync_Connector_Exporter_Sync::class)]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class SyncTest extends TestCase
{
    /**
     * MS-ASCMD Sync Replies Remove must echo ServerEntryId when the client
     * sent ServerEntryId. iOS maild crashes if ClientEntryId is used instead
     * (STATUS 8 / object not found on permanent delete from Trash).
     */
    public function testMissingRemoveReplyUsesServerEntryIdAndStatusNotFound()
    {
        $replies = $this->_decodeRemoveReplies(
            $this->_encodeMissingRemove(['173417'])
        );

        $this->assertCount(1, $replies);
        $this->assertSame('173417', $replies[0]['serverEntryId']);
        $this->assertNull($replies[0]['clientEntryId']);
        $this->assertSame(
            Horde_ActiveSync_Request_Sync::STATUS_NOTFOUND,
            $replies[0]['status']
        );
    }

    public function testMissingRemoveReplyEmittedForEachMissingId()
    {
        $replies = $this->_decodeRemoveReplies(
            $this->_encodeMissingRemove(['173417', '173418'])
        );

        $this->assertCount(2, $replies);
        $this->assertSame('173417', $replies[0]['serverEntryId']);
        $this->assertSame('173418', $replies[1]['serverEntryId']);
        $this->assertSame(
            Horde_ActiveSync_Request_Sync::STATUS_NOTFOUND,
            $replies[0]['status']
        );
        $this->assertSame(
            Horde_ActiveSync_Request_Sync::STATUS_NOTFOUND,
            $replies[1]['status']
        );
    }

    public function testFetchIdsRecordsNotFoundFailuresAndRepliesStatusNotFound()
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_FOURTEEN);

        $driver = $this->createMock(Horde_ActiveSync_Driver_Base::class);
        $driver->method('fetch')
            ->willThrowException(new Horde_Exception_NotFound());

        $collection = [
            'serverid' => 'INBOX',
            'fetchids' => ['169864'],
        ];
        $fixture->exporter->fetchIds($driver, $collection);

        $this->assertSame(['169864'], $fixture->exporter->getFailedFetchIds());

        $replies = $this->_decodeFetchReplies($this->_readExporterOutput($fixture));
        $this->assertCount(1, $replies);
        $this->assertSame('169864', $replies[0]['serverEntryId']);
        $this->assertSame(
            Horde_ActiveSync_Request_Sync::STATUS_NOTFOUND,
            $replies[0]['status']
        );
    }

    public function testFetchIdsResolvesAliasedServerIdAndEchoesRequestedId()
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_SIXTEEN);
        $fixture->state->method('getDraftUidForClientId')
            ->willReturnMap([['55500', '55700']]);

        $message = $this->createMock(Horde_ActiveSync_Message_Base::class);
        $driver = $this->createMock(Horde_ActiveSync_Driver_Base::class);
        $driver->expects($this->once())
            ->method('fetch')
            ->with('INBOX/Drafts', '55700', $this->anything())
            ->willReturn($message);

        $collection = [
            'serverid' => 'INBOX/Drafts',
            'fetchids' => ['55500'],
        ];
        $fixture->exporter->fetchIds($driver, $collection);

        $this->assertSame([], $fixture->exporter->getFailedFetchIds());
        $replies = $this->_decodeFetchReplies($this->_readExporterOutput($fixture));
        $this->assertCount(1, $replies);
        $this->assertSame('55500', $replies[0]['serverEntryId']);
    }

    public function testFetchIdsResetsFailureListOnSuccessfulFetch()
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_FOURTEEN);

        $failingDriver = $this->createMock(Horde_ActiveSync_Driver_Base::class);
        $failingDriver->method('fetch')
            ->willThrowException(new Horde_Exception_NotFound());
        $collection = [
            'serverid' => 'INBOX',
            'fetchids' => ['169864'],
        ];
        $fixture->exporter->fetchIds($failingDriver, $collection);
        $this->assertSame(['169864'], $fixture->exporter->getFailedFetchIds());

        $message = $this->createMock(Horde_ActiveSync_Message_Base::class);
        $driver = $this->createMock(Horde_ActiveSync_Driver_Base::class);
        $driver->method('fetch')->willReturn($message);
        $fixture->exporter->fetchIds($driver, $collection);

        $this->assertSame([], $fixture->exporter->getFailedFetchIds());
    }

    public function testSyncModifiedResponseIncludesServerEntryIdForEmailAttachmentChanges()
    {
        $collection = [
            'class' => Horde_ActiveSync::CLASS_EMAIL,
            'modifiedids' => ['42'],
            'atchash' => [
                '42' => [
                    'add' => ['1' => 'INBOX/Drafts:42:1'],
                ],
            ],
        ];
        $wbxml = $this->_encodeSyncModifiedResponse($collection);
        $replies = $this->_decodeModifyReplies($wbxml);

        $this->assertCount(1, $replies);
        $this->assertSame('42', $replies[0]['serverEntryId']);
        $this->assertNotSame('', $wbxml);
    }

    public function testSyncModifiedResponseSkipsEmailModifyWithoutAttachmentOrConversationData()
    {
        $replies = $this->_decodeModifyReplies(
            $this->_encodeSyncModifiedResponse([
                'class' => Horde_ActiveSync::CLASS_EMAIL,
                'modifiedids' => ['42'],
                'conversations' => [],
                'atchash' => [],
            ])
        );

        $this->assertCount(0, $replies);
    }

    /**
     * A server-originated deletion of an edited draft must be exported under
     * the ServerId the client holds (draft UID alias), not the post-append
     * IMAP UID the client has never seen (Issue #92). State bookkeeping must
     * stay on the live IMAP UID.
     */
    public function testDeletionExportedUnderAliasedClientServerId()
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_SIXTEEN);
        $fixture->state->method('getDraftClientIdForUid')
            ->willReturnMap([['55700', '55500']]);
        $fixture->state->expects($this->once())
            ->method('updateState')
            ->with(
                Horde_ActiveSync::CHANGE_TYPE_DELETE,
                $this->callback(function ($change) {
                    return $change['id'] === '55700';
                })
            );

        $fixture->exporter->setChanges(
            [['type' => Horde_ActiveSync::CHANGE_TYPE_DELETE, 'id' => '55700']],
            ['class' => Horde_ActiveSync::CLASS_EMAIL, 'id' => 'drafts-uid']
        );
        $this->assertTrue($fixture->exporter->sendNextChange());

        $replies = $this->_decodeRemoveReplies($this->_readExporterOutput($fixture));
        $this->assertCount(1, $replies);
        $this->assertSame('55500', $replies[0]['serverEntryId']);
    }

    public function testDeletionWithoutAliasExportsLiveUid()
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_SIXTEEN);
        $fixture->state->method('getDraftClientIdForUid')->willReturn(null);

        $fixture->exporter->setChanges(
            [['type' => Horde_ActiveSync::CHANGE_TYPE_DELETE, 'id' => '55700']],
            ['class' => Horde_ActiveSync::CLASS_EMAIL, 'id' => 'drafts-uid']
        );
        $this->assertTrue($fixture->exporter->sendNextChange());

        $replies = $this->_decodeRemoveReplies($this->_readExporterOutput($fixture));
        $this->assertCount(1, $replies);
        $this->assertSame('55700', $replies[0]['serverEntryId']);
    }

    public function testFlagChangeExportedUnderAliasedClientServerId()
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_SIXTEEN);
        $fixture->state->method('getDraftClientIdForUid')
            ->willReturnMap([['55700', '55500']]);

        $fixture->exporter->setChanges(
            [[
                'type' => Horde_ActiveSync::CHANGE_TYPE_FLAGS,
                'id' => '55700',
                'flags' => ['read' => 1],
            ]],
            ['class' => Horde_ActiveSync::CLASS_EMAIL, 'id' => 'drafts-uid']
        );
        $this->assertTrue($fixture->exporter->sendNextChange());

        $replies = $this->_decodeModifyReplies($this->_readExporterOutput($fixture));
        $this->assertCount(1, $replies);
        $this->assertSame('55500', $replies[0]['serverEntryId']);
    }

    /**
     * @param list<string> $missing
     */
    protected function _encodeMissingRemove(array $missing): string
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_FOURTEEN);
        $fixture->exporter->missingRemove(['missing' => $missing]);

        return $this->_readExporterOutput($fixture);
    }

    /**
     * @param array<string, mixed> $collection
     */
    protected function _encodeSyncModifiedResponse(array $collection): string
    {
        $fixture = $this->_createExporter(Horde_ActiveSync::VERSION_SIXTEENONE);
        $fixture->exporter->syncModifiedResponse($collection);

        return $this->_readExporterOutput($fixture);
    }

    /**
     * @return object{exporter: Horde_ActiveSync_Connector_Exporter_Sync, output: resource}
     */
    protected function _createExporter(string $clientVersion): object
    {
        $logger = new Horde_ActiveSync_Log_Logger(new Horde_Log_Handler_Null());
        $output = fopen('php://memory', 'wb+');
        $encoder = new Horde_ActiveSync_Wbxml_Encoder($output);
        $encoder->setLogger($logger);
        $encoder->startWBXML();

        $driver = $this->createMock(Horde_ActiveSync_Driver_Base::class);
        $input = fopen('php://memory', 'wb+');
        $decoder = new Horde_ActiveSync_Wbxml_Decoder($input);
        $state = $this->createMock(Horde_ActiveSync_State_Base::class);
        $request = new Horde_Controller_Request_Mock([
            'server' => [
                'HTTP_MS_ASPROTOCOLVERSION' => $clientVersion,
            ],
        ]);

        $server = new Horde_ActiveSync(
            $driver,
            $decoder,
            $encoder,
            $state,
            $request
        );
        $server->setSupportedVersion($clientVersion);

        $device = new Horde_ActiveSync_Device($state);
        $device->version = $clientVersion;
        $deviceRef = new ReflectionProperty(Horde_ActiveSync::class, '_device');
        $deviceRef->setAccessible(true);
        $deviceRef->setValue(null, $device);
        $versionRef = new ReflectionProperty(Horde_ActiveSync::class, '_version');
        $versionRef->setAccessible(true);
        $versionRef->setValue(null, $clientVersion);
        $loggerRef = new ReflectionProperty(Horde_ActiveSync::class, '_logger');
        $loggerRef->setAccessible(true);
        $loggerRef->setValue(null, $logger);

        $exporter = new Horde_ActiveSync_Connector_Exporter_Sync($server, $encoder);

        return (object) [
            'exporter' => $exporter,
            'output' => $output,
            'state' => $state,
        ];
    }

    /**
     * @param object{output: resource} $fixture
     */
    protected function _readExporterOutput(object $fixture): string
    {
        rewind($fixture->output);
        $wbxml = stream_get_contents($fixture->output);
        fclose($fixture->output);

        return $wbxml;
    }

    /**
     * @return list<array{serverEntryId: ?string, clientEntryId: ?string, status: ?int}>
     */
    protected function _decodeRemoveReplies(string $wbxml): array
    {
        $stream = fopen('php://memory', 'wb+');
        fwrite($stream, $wbxml);
        rewind($stream);

        $decoder = new Horde_ActiveSync_Wbxml_Decoder($stream);
        $decoder->readWbxmlHeader();

        $replies = [];
        while (($next = $decoder->peek()) !== false
            && $next[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG
            && $next[Horde_ActiveSync_Wbxml::EN_TAG] === Horde_ActiveSync::SYNC_REMOVE
        ) {
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_REMOVE);
            $reply = [
                'serverEntryId' => null,
                'clientEntryId' => null,
                'status' => null,
            ];

            while (($child = $decoder->peek()) !== false
                && $child[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG
            ) {
                $tag = $child[Horde_ActiveSync_Wbxml::EN_TAG];
                $decoder->getElementStartTag($tag);
                $content = $decoder->getElementContent();
                $decoder->getElementEndTag();

                if ($tag === Horde_ActiveSync::SYNC_SERVERENTRYID) {
                    $reply['serverEntryId'] = $content;
                } elseif ($tag === Horde_ActiveSync::SYNC_CLIENTENTRYID) {
                    $reply['clientEntryId'] = $content;
                } elseif ($tag === Horde_ActiveSync::SYNC_STATUS) {
                    $reply['status'] = (int) $content;
                }
            }

            $decoder->getElementEndTag();
            $replies[] = $reply;
        }

        fclose($stream);

        return $replies;
    }

    /**
     * @return list<array{serverEntryId: ?string, status: ?int}>
     */
    protected function _decodeFetchReplies(string $wbxml): array
    {
        $stream = fopen('php://memory', 'wb+');
        fwrite($stream, $wbxml);
        rewind($stream);

        $decoder = new Horde_ActiveSync_Wbxml_Decoder($stream);
        $decoder->readWbxmlHeader();

        $replies = [];
        while (($next = $decoder->peek()) !== false
            && $next[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG
            && $next[Horde_ActiveSync_Wbxml::EN_TAG] === Horde_ActiveSync::SYNC_FETCH
        ) {
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_FETCH);
            $reply = [
                'serverEntryId' => null,
                'status' => null,
            ];

            while (($child = $decoder->peek()) !== false
                && $child[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG
            ) {
                $tag = $child[Horde_ActiveSync_Wbxml::EN_TAG];
                $decoder->getElementStartTag($tag);
                $content = $decoder->getElementContent();
                $decoder->getElementEndTag();

                if ($tag === Horde_ActiveSync::SYNC_SERVERENTRYID) {
                    $reply['serverEntryId'] = $content;
                } elseif ($tag === Horde_ActiveSync::SYNC_STATUS) {
                    $reply['status'] = (int) $content;
                }
            }

            $decoder->getElementEndTag();
            $replies[] = $reply;
        }

        fclose($stream);

        return $replies;
    }

    /**
     * @return list<array{serverEntryId: ?string, status: ?int}>
     */
    protected function _decodeModifyReplies(string $wbxml): array
    {
        $stream = fopen('php://memory', 'wb+');
        fwrite($stream, $wbxml);
        rewind($stream);

        $decoder = new Horde_ActiveSync_Wbxml_Decoder($stream);
        $decoder->readWbxmlHeader();

        $replies = [];
        while (($next = $decoder->peek()) !== false
            && $next[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG
            && $next[Horde_ActiveSync_Wbxml::EN_TAG] === Horde_ActiveSync::SYNC_MODIFY
        ) {
            $decoder->getElementStartTag(Horde_ActiveSync::SYNC_MODIFY);
            $reply = [
                'serverEntryId' => null,
                'status' => null,
            ];

            while (($child = $decoder->peek()) !== false
                && $child[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG
            ) {
                $tag = $child[Horde_ActiveSync_Wbxml::EN_TAG];
                if ($tag === Horde_ActiveSync::SYNC_DATA) {
                    $decoder->getElementStartTag($tag);
                    $depth = 1;
                    while ($depth > 0) {
                        $el = $decoder->getElement();
                        if ($el === false) {
                            break;
                        }
                        if ($el[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_STARTTAG) {
                            ++$depth;
                        } elseif ($el[Horde_ActiveSync_Wbxml::EN_TYPE] === Horde_ActiveSync_Wbxml::EN_TYPE_ENDTAG) {
                            --$depth;
                        }
                    }
                    continue;
                }

                $decoder->getElementStartTag($tag);
                $content = $decoder->getElementContent();
                $decoder->getElementEndTag();

                if ($tag === Horde_ActiveSync::SYNC_SERVERENTRYID) {
                    $reply['serverEntryId'] = $content;
                } elseif ($tag === Horde_ActiveSync::SYNC_STATUS) {
                    $reply['status'] = (int) $content;
                }
            }

            $decoder->getElementEndTag();
            $replies[] = $reply;
        }

        fclose($stream);

        return $replies;
    }
    protected function tearDown(): void
    {
        $deviceRef = new ReflectionProperty(Horde_ActiveSync::class, '_device');
        $deviceRef->setAccessible(true);
        $deviceRef->setValue(null, null);

        $versionRef = new ReflectionProperty(Horde_ActiveSync::class, '_version');
        $versionRef->setAccessible(true);
        $versionRef->setValue(null, null);

        $loggerRef = new ReflectionProperty(Horde_ActiveSync::class, '_logger');
        $loggerRef->setAccessible(true);
        $loggerRef->setValue(null, null);

        parent::tearDown();
    }
}
