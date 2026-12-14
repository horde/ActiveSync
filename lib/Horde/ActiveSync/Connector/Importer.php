<?php

/**
 * Horde_ActiveSync_Connector_Importer::
 *
 * Portions of this class were ported from the Z-Push project:
 *   File      :   wbxml.php
 *   Project   :   Z-Push
 *   Descr     :   WBXML mapping file
 *
 *   Created   :   01.10.2007
 *
 *   � Zarafa Deutschland GmbH, www.zarafaserver.de
 *   This file is distributed under GPL-2.0.
 *   Consult LICENSE file for details
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2011-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
/**
 * Horde_ActiveSync_Connector_Imports:: Receives Wbxml from device.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2011-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
class Horde_ActiveSync_Connector_Importer
{
    /**
     * State machine
     *
     * @var Horde_ActiveSync_State_Base
     */
    protected $_state;

    /**
     * The server object.
     *
     * @var Horde_ActiveSync
     */
    protected $_as;

    /**
     * Conflict resolution flags
     *
     * @var integer
     */
    protected $_flags;

    /**
     * The backend specific folder id
     *
     * @var string
     */
    protected $_folderId;

    /**
     * The EAS folder uid
     *
     * @var string
     */
    protected $_folderUid;

    /**
     * Logger
     *
     * @var Horde_Log_Logger
     */
    protected $_logger;

    /**
     * Process id for logging.
     *
     * @var integer
     */
    protected $_procid;

    /**
     * Const'r
     *
     * @param Horde_ActiveSync $as  The server object.
     */
    public function __construct(Horde_ActiveSync $as)
    {
        $this->_as = $as;
        $this->_procid = getmypid();
    }

    /**
     * Initialize the importer for this collection
     *
     * @param Horde_ActiveSync_State_Base $state  The state machine.
     * @param string $folderId                    The collection's uid.
     * @param integer $flags                      Conflict resolution flags.
     */
    public function init(Horde_ActiveSync_State_Base $state, $folderId = null, $flags = 0)
    {
        $this->_state = $state;
        $this->_flags = $flags;
        if (!empty($folderId)) {
            $this->_folderId = $this->_as->getCollectionsObject()->getBackendIdForFolderUid($folderId);
            $this->_folderUid = $folderId;
        }
    }

    /**
     * Setter for a logger instance
     *
     * @param Horde_Log_Logger $logger  The logger
     */
    public function setLogger($logger)
    {
        $this->_logger = Horde_ActiveSync::_wrapLogger($logger);
    }

    /**
     * Import a message change from the wbxml stream
     *
     * @param string|boolean $id                       A server message id or
     *                                                 false if a new message.
     * @param Horde_ActiveSync_Message_Base $message   A message object
     * @param Horde_ActiveSync_Device $device          A device descriptor
     * @param integer $clientid                        Client id sent from client.
     *                                                 on message addition.
     * @param string $class    The collection class - needed for SMS since the
     *                         actual serverid will be for an email folder.
     *                         @since 2.6.0
     * @param string $synckey  The synckey currently being processed when
     *                         processing a SYNC_MODIFY command.
     *                         @since  2.31.0
     *
     * @todo Revisit passing $class for SMS. Probably pass class in the
     *       const'r.
     *
     * @deprecated since 3.4.0 (SMS handling only) — SMS items are not
     *             passed to the backend; the importer answers with a phantom
     *             `IGNORESMS_<clientid>` server id so clients that insist on
     *             SMS sync do not break mail sync. The Horde 6.2 `src/`
     *             stack hands SMS collections to the backend and lets it opt
     *             in or out; Horde 7 removes the stub. Do not build on the
     *             `IGNORESMS_` prefix.
     *
     * @return array|boolean  A stat array, or an array containing the 'error'
     *                        key on error, or false on duplicate addition.
     */
    public function importMessageChange(
        $id,
        Horde_ActiveSync_Message_Base $message,
        Horde_ActiveSync_Device $device,
        $clientid,
        $class = false,
        $synckey = false
    ) {
        // Don't support SMS, but can't tell client that. Send back a phoney
        // UID for any imported SMS objects.
        if ($class == Horde_ActiveSync::CLASS_SMS
            || strpos((string) $id, 'IGNORESMS_') === 0) {
            return 'IGNORESMS_' . $clientid;
        }

        // Idempotent email Draft Modify: same SyncKey + ServerId must not
        // append another IMAP message when the client retries a lost response.
        if ($id
            && $synckey
            && ($message instanceof Horde_ActiveSync_Message_Mail)
            && !empty($message->airsyncbasebody)
            && ($applied = $this->_state->getAppliedPIMChange($id, $synckey))) {
            $this->_logger->notice(
                sprintf(
                    'Duplicate draft modify for %s under %s; mapped to %s',
                    $id,
                    $synckey,
                    $applied['id']
                )
            );
            // Reply ServerEntryId stays $id (client ServerId); $applied['id']
            // is only the post-append IMAP UID used for conversationindex.
            // Refresh the wire-identity alias in case the original request
            // died before the folder state was persisted.
            $this->_state->recordDraftUidAlias($id, $applied['id']);
            return $this->_draftModifyStat($applied['id'], $message, $synckey, $id);
        }

        // The client may reference a draft by the ServerId it was told to
        // keep although append+delete moved the message to a new IMAP UID
        // (@see Horde_ActiveSync_Folder_Imap::setDraftUidAlias()). Resolve
        // to the live UID for all backend operations; replies and the retry
        // maps stay on the client's ServerId.
        $backendId = $id;
        if ($id
            && ($message instanceof Horde_ActiveSync_Message_Mail)
            && ($alias = $this->_state->getDraftUidForClientId($id))) {
            $this->_logger->info(sprintf(
                'Resolved draft alias %s to live UID %s in %s.',
                $id,
                $alias,
                $this->_folderId
            ));
            $backendId = $alias;
        }

        // No-op email Draft Modify: some clients (e.g. Gmail) echo a Modify
        // for every draft Add/Change they receive even though the user
        // changed nothing. Applying it as IMAP append+delete would rewrite
        // the message under a new UID and materialize the client's copy
        // over server-side state (e.g. resurrect a draft a third-party IMAP
        // client already flagged \Deleted). Native Exchange does not rewrite
        // an item when a Modify carries no changes; neither do we.
        if ($id
            && ($message instanceof Horde_ActiveSync_Message_Mail)
            && !empty($message->airsyncbasebody)
            && $this->_isNoOpDraftModify($message, $backendId)) {
            $this->_logger->notice(
                sprintf(
                    'Draft modify for %s carries no changes; acknowledging without rewrite.',
                    $id
                )
            );
            return $this->_draftModifyStat(
                $backendId,
                $message,
                $synckey ?: '',
                $id,
                ['id' => $backendId, 'mod' => 0, 'flags' => []]
            );
        }

        // Idempotent email flag Modify under the same SyncKey.
        if ($id
            && $synckey
            && ($message instanceof Horde_ActiveSync_Message_Mail)
            && empty($message->airsyncbasebody)
            && $this->_state->isMailMapChangeApplied(
                $backendId,
                Horde_ActiveSync::CHANGE_TYPE_FLAGS,
                $synckey
            )) {
            $this->_logger->notice(
                sprintf(
                    'Duplicate flag modify for %s under %s',
                    $id,
                    $synckey
                )
            );
            return [
                'id' => $id,
                'mod' => 0,
                'flags' => [],
                'serverid' => $this->_folderId,
            ];
        }

        // Changing an existing object
        if ($id && $this->_flags == Horde_ActiveSync::CONFLICT_OVERWRITE_PIM) {
            // This is complicated by the fact that in EAS 16.0, clients
            // will send a CHANGE for adding/editing an exception along with
            // a seperate change with the entire appointment - even if nothing
            // else has changed. This leads to conficts (since the appointment
            // is marked as changed after the first edit). Sniff that out here
            // and prevent the conflict check for those messages.
            if (!($message instanceof Horde_ActiveSync_Message_Appointment)
                 && !($message instanceof Horde_ActiveSync_Message_Task
                     && $message->isRecurrenceInstanceMasterChange())
                 && $this->_state->isDuplicatePIMChange($id, $synckey)) {

                $conflict = $this->_isConflict(
                    Horde_ActiveSync::CHANGE_TYPE_CHANGE,
                    $this->_folderId,
                    $id
                );
                if ($conflict) {
                    $this->_logger->notice(
                        sprintf(
                            'Conflict when updating %s, will overwrite client version on next sync.',
                            $id
                        )
                    );
                    return [
                        $id,
                        'error' => Horde_ActiveSync_Request_Sync::STATUS_CONFLICT,
                    ];
                }
            }
        } elseif (!$id && ($uid = $this->_state->isDuplicatePIMAddition($clientid))) {
            // iOS reuses ClientEntryId when toggling recurrence instance
            // completion; apply the update instead of ignoring the change.
            if ($message instanceof Horde_ActiveSync_Message_Task) {
                $uid = $this->_as->driver->resolveTaskSeriesMasterUid(
                    $uid,
                    $message
                );
            }
            if ($message instanceof Horde_ActiveSync_Message_Task
                && ($stat = $this->_as->driver->changeMessage(
                    $this->_folderId,
                    $uid,
                    $message,
                    $device
                ))
                && empty($stat['error'])) {
                $stat['serverid'] = $this->_folderId;
                $this->_state->updateState(
                    Horde_ActiveSync::CHANGE_TYPE_CHANGE,
                    $stat,
                    Horde_ActiveSync::CHANGE_ORIGIN_PIM,
                    $this->_as->driver->getUser(),
                    $clientid
                );

                return $stat;
            }

            // Already saw this addition, but client never received UID
            $this->_logger->notice(
                sprintf(
                    'Duplicate addition for %s',
                    $uid
                )
            );
            return $uid;
        }

        // Set the supported/ghosted data if this is a SYNC_MODIFY.
        if ($id && !empty($device->supported[$class])) {
            $message->setSupported($device->supported[$class]);
        }

        // Tell the backend about the change
        $stat = $this->_as->driver->changeMessage($this->_folderId, $backendId, $message, $device);
        if (!$stat || !empty($stat['error'])) {
            // The backend may name the per-item status to report (e.g.
            // STATUS_INVALID for rejected client data, which the client
            // must not retry); a plain false is a retryable server error.
            $status = !empty($stat['error'])
                ? $stat['error']
                : Horde_ActiveSync_Request_Sync::STATUS_SERVERERROR;
            $this->_logger->err(
                sprintf(
                    'Change message failed when updating %s (status %d)',
                    $id,
                    $status
                )
            );
            return [0 => $id ?: false, 'error' => $status];
        }
        $stat['serverid'] = $this->_folderId;

        // Email Draft Modify: IMAP append+delete creates a new UID. Record the
        // applied mapping before mailmap so a lost response can be retried
        // without another append, and suppress mirror Add/Delete export.
        if ($message instanceof Horde_ActiveSync_Message_Mail
            && !empty($message->airsyncbasebody)
            && !empty($id)) {
            if ($synckey) {
                $this->_state->recordAppliedPIMChange($id, $stat, $synckey);
            }
            // Persist the wire identity: the client stays on $id while the
            // message now lives under the post-append UID. Later
            // server-originated changes are exported under $id and later
            // client commands referencing $id resolve to the live UID.
            $this->_state->recordDraftUidAlias($id, $stat['id']);
            $user = $this->_as->driver->getUser();
            $this->_state->updateState(
                Horde_ActiveSync::CHANGE_TYPE_DRAFT,
                $stat,
                Horde_ActiveSync::CHANGE_ORIGIN_PIM,
                $user
            );
            $this->_state->updateState(
                Horde_ActiveSync::CHANGE_TYPE_DELETE,
                [
                    'id' => $backendId,
                    'mod' => !empty($stat['mod']) ? $stat['mod'] : 0,
                    'serverid' => $this->_folderId,
                ],
                Horde_ActiveSync::CHANGE_ORIGIN_PIM,
                $user
            );
            return $this->_draftModifyStat(
                $stat['id'],
                $message,
                $synckey ?: '',
                $id,
                $stat
            );
        }

        if ($message instanceof Horde_ActiveSync_Message_Mail) {
            // Flag change or new Draft mail.
            $changeType = !empty($message->airsyncbasebody)
                ? Horde_ActiveSync::CHANGE_TYPE_DRAFT
                : Horde_ActiveSync::CHANGE_TYPE_FLAGS;
        } else {
            $changeType = Horde_ActiveSync::CHANGE_TYPE_CHANGE;
        }

        $this->_state->updateState(
            $changeType,
            $stat,
            Horde_ActiveSync::CHANGE_ORIGIN_PIM,
            $this->_as->driver->getUser(),
            $clientid
        );

        // Email Add: mailmap has no sync_clientid; dual-write to sync_map so
        // isDuplicatePIMAddition() can catch retries after a lost response.
        if (!$id && $clientid
            && ($message instanceof Horde_ActiveSync_Message_Mail)) {
            $this->_state->recordPIMAddition(
                $clientid,
                $stat['id'],
                $this->_folderId,
                $synckey ?: null
            );
        }

        // Replies must reference the ServerId the client holds, not the
        // alias-resolved live UID (the state above keeps the live UID).
        if ($id && $backendId !== $id
            && ($message instanceof Horde_ActiveSync_Message_Mail)
            && !empty($stat['id'])
            && (string) $stat['id'] === (string) $backendId) {
            $stat['id'] = $id;
        }

        return $stat;
    }

    /**
     * Build a Draft Modify stat array suitable for Sync replies, including
     * conversation fields so EAS 16 clients accept the response on retry.
     *
     * SyncReplies must echo the client's ServerEntryId ($oldId). IMAP
     * append+delete yields a new UID ($newId) that only the applied map and
     * mailmap track; putting it in Replies makes Gmail reject the SyncKey.
     *
     * @param string|integer $newId  Post-append IMAP UID (conversationindex).
     * @param Horde_ActiveSync_Message_Base $message
     * @param string $synckey
     * @param string|integer $oldId  Client ServerId for SyncReplies.
     * @param array $stat  Optional driver stat to merge (atchash, etc.).
     *
     * @return array
     */
    protected function _draftModifyStat(
        $newId,
        Horde_ActiveSync_Message_Base $message,
        $synckey,
        $oldId,
        array $stat = []
    ) {
        $out = array_merge(
            [
                'id' => $oldId,
                'mod' => 0,
                'flags' => [],
            ],
            $stat
        );
        // Force client ServerId even if $stat carried the new IMAP UID.
        $out['id'] = $oldId;
        $out['serverid'] = $this->_folderId;
        // Stable conversation fields (not time()) so retries emit the same
        // SyncReplies shape Gmail requires for Drafts up-sync. Never leave
        // conversationid empty: Sync skips email Modify replies when both
        // conversations and atchash are empty (!empty('') is false).
        if ($message instanceof Horde_ActiveSync_Message_Mail) {
            $subject = (string) $message->subject;
            $out['conversationid'] = bin2hex(
                $subject !== '' ? $subject : ('draft:' . $oldId)
            );
            $out['conversationindex'] = crc32($synckey . ':' . $oldId . ':' . $newId);
        }

        return $out;
    }

    /**
     * Determine whether an incoming Draft Modify carries no changes compared
     * to the message currently stored on the server.
     *
     * EAS Modify semantics: an omitted property keeps its server value, so
     * only properties the client actually sent can change the message. The
     * comparison is deliberately conservative — any doubt (fetch failure,
     * attachment instructions, unexpected shape, mismatch) reports a change
     * so the regular rewrite path runs.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @param Horde_ActiveSync_Message_Mail $message  The incoming message.
     * @param string|integer $id  The live IMAP UID of the current draft.
     *
     * @return boolean  True when the Modify would not change the message.
     */
    protected function _isNoOpDraftModify(
        Horde_ActiveSync_Message_Mail $message,
        $id
    ) {
        // Attachment add/remove instructions always change the message.
        if (!empty($message->airsyncbaseattachments)) {
            return false;
        }

        $body = $message->airsyncbasebody;
        try {
            $current = $this->_as->driver->fetch($this->_folderId, $id, [
                'protocolversion' => $message->getProtocolVersion(),
                'bodyprefs' => [
                    $body->type => [
                        'type' => $body->type,
                        'truncationsize' => 0,
                    ],
                ],
                'mimesupport' => 0,
            ]);
        } catch (Horde_Exception $e) {
            $this->_logger->info(sprintf(
                'Draft no-op check for %s: fetch failed (%s); assuming change.',
                $id,
                $e->getMessage()
            ));
            return false;
        }
        if (!($current instanceof Horde_ActiveSync_Message_Mail)
            || empty($current->airsyncbasebody)
            || (int) $current->airsyncbasebody->type !== (int) $body->type) {
            $this->_logger->info(sprintf(
                'Draft no-op check for %s: unexpected message shape; assuming change.',
                $id
            ));
            return false;
        }

        foreach (['subject', 'to', 'cc', 'bcc'] as $field) {
            $sent = $message->$field;
            if (is_null($sent) || $sent === false || $sent === '') {
                continue;
            }
            if (trim((string) $sent) !== trim((string) $current->$field)) {
                return $this->_logDraftMismatch($id, $field);
            }
        }

        // NOTE: the POOMMAIL:Read state is deliberately NOT compared. A
        // draft's read state is metadata, not content — a difference must
        // never cost an append+delete rewrite. Gmail hardcodes Read 0 in
        // its echoed Modifies, so comparing read would rewrite any draft
        // that was ever displayed (\Seen) by another client.
        $sent = $message->importance;
        if (!is_null($sent) && $sent !== false && $sent !== ''
            && (int) $sent !== (int) $current->importance) {
            return $this->_logDraftMismatch($id, 'importance');
        }

        // A requested follow-up flag state that differs is a change; an
        // empty <Flag/> container carries no request.
        $sentFlag = !empty($message->flag) ? (int) $message->flag->flagstatus : 0;
        $currentFlag = !empty($current->flag) ? (int) $current->flag->flagstatus : 0;
        if ($sentFlag && $sentFlag !== $currentFlag) {
            return $this->_logDraftMismatch($id, 'flag');
        }

        if (!empty($message->categories)
            && $message->categories != ($current->categories ?: [])) {
            return $this->_logDraftMismatch($id, 'categories');
        }

        if ($this->_draftBodyString($body->data)
            !== $this->_draftBodyString($current->airsyncbasebody->data)) {
            return $this->_logDraftMismatch($id, 'body');
        }

        return true;
    }

    /**
     * Log which field failed the draft no-op comparison.
     *
     * @param string|integer $id  The message UID being compared.
     * @param string $field       The mismatching field.
     *
     * @return boolean  Always false, for use as a return shortcut.
     */
    protected function _logDraftMismatch($id, $field)
    {
        $this->_logger->info(sprintf(
            'Draft no-op check for %s: %s differs; applying as rewrite.',
            $id,
            $field
        ));

        return false;
    }

    /**
     * Normalize AirSyncBaseBody data for comparison: resolve streams and
     * unify line endings / trailing whitespace.
     *
     * @param mixed $data  The body data (string, stream resource, or
     *                     Horde_Stream).
     *
     * @return string  The normalized body text.
     */
    protected function _draftBodyString($data)
    {
        // Leave streams rewound: when the comparison reports a change, the
        // regular rewrite path still needs to read the body from the start.
        if ($data instanceof Horde_Stream) {
            $string = $data->getString(0);
            $data->rewind();
            $data = $string;
        } elseif (is_resource($data)) {
            rewind($data);
            $contents = stream_get_contents($data);
            rewind($data);
            $data = $contents;
        }

        return rtrim(str_replace("\r\n", "\n", (string) $data));
    }

    /**
     * Import message deletions. This may conflict if the local object has been
     * modified.
     *
     * @param array $ids            Server message uids to delete
     * @param string $class         The server collection class.
     * @param boolean $instanceids  If true, $ids is a hash of
     *                              uid => instanceid. @since 2.31.0
     *
     * @return array  An array containing ids of successfully deleted messages.
     */
    public function importMessageDeletion(array $ids, $class, $instanceids = false)
    {
        // Don't support SMS, but can't tell client that.
        if ($class == Horde_ActiveSync::CLASS_SMS) {
            return [];
        }

        if ($instanceids) {
            foreach ($ids as $uid => $iid) {
                $mod = $this->_as->driver->getSyncStamp($this->_folderId);
                $this->_as->driver->deleteMessage($this->_folderId, [$uid => $iid], true);
                $change = [
                    'id' => $uid,
                    'mod' => $mod,
                    'serverid' => $this->_folderId,
                ];
                // Log this as a change in the state, not a deletion because
                // these are actually instances of recurring series being
                // deleted, not the entire item being deleted.
                $this->_state->updateState(
                    Horde_ActiveSync::CHANGE_TYPE_CHANGE,
                    $change,
                    Horde_ActiveSync::CHANGE_ORIGIN_PIM,
                    $this->_as->driver->getUser()
                );
            }

            return $ids;
        }

        $already = [];
        $toDelete = [];
        $clientIds = [];
        foreach ($ids as $id) {
            if (strpos((string) $id, 'IGNORESMS_') === 0) {
                continue;
            }
            // The client may reference an edited draft by the ServerId it
            // kept while append+delete moved the message to a new IMAP UID.
            // Delete the live UID; report back the client's ServerId.
            $backendId = $id;
            if ($class == Horde_ActiveSync::CLASS_EMAIL
                && ($alias = $this->_state->getDraftUidForClientId($id))) {
                $backendId = $alias;
                $clientIds[$backendId] = $id;
            }
            // mailmap.message_uid is an IMAP integer; never query it for
            // Notes/Calendar/Contacts/Tasks (UUID string server ids).
            if ($class == Horde_ActiveSync::CLASS_EMAIL
                && $this->_state->isMailMapChangeApplied(
                    $backendId,
                    Horde_ActiveSync::CHANGE_TYPE_DELETE
                )) {
                $already[] = $id;
            } else {
                $toDelete[] = $backendId;
            }
        }

        $mod = $this->_as->driver->getSyncStamp($this->_folderId);
        $deleted = $toDelete
            ? $this->_as->driver->deleteMessage($this->_folderId, $toDelete)
            : [];
        if (!is_array($deleted)) {
            $deleted = [];
        }

        // UIDs the driver did not return are treated as already gone so a
        // retried Remove after a lost response is not reported as missing.
        $gone = array_diff($toDelete, $deleted);
        foreach (array_merge($deleted, $gone) as $backendId) {
            $this->_state->updateState(
                Horde_ActiveSync::CHANGE_TYPE_DELETE,
                [
                    'id' => $backendId,
                    'mod' => $mod,
                    'serverid' => $this->_folderId,
                ],
                Horde_ActiveSync::CHANGE_ORIGIN_PIM,
                $this->_as->driver->getUser()
            );
        }
        $this->_state->removeDraftUidAliases(array_merge($deleted, $gone));

        // Report success under the ServerIds the client sent.
        $confirmed = array_map(
            function ($backendId) use ($clientIds) {
                return $clientIds[$backendId] ?? $backendId;
            },
            array_merge($deleted, $gone)
        );

        return array_values(array_unique(array_merge($already, $confirmed)));
    }

    /**
     * Import a change in 'read' flags. This can never conflict.
     *
     * @param integer $id   Server message id (The IMAP UID).
     * @param string $flag  The state of the /seen flag
     */
    public function importMessageReadFlag($id, $flag)
    {
        // Resolve a draft UID alias so the flag lands on the live message
        // and the mirror suppression row carries the live UID.
        $backendId = $this->_state->getDraftUidForClientId($id) ?: $id;

        $change = [];
        $change['id'] = $backendId;
        $change['flags'] = ['read' => $flag];
        $change['parent'] = $this->_folderId;
        $this->_state->updateState(
            Horde_ActiveSync::CHANGE_TYPE_FLAGS,
            $change,
            Horde_ActiveSync::CHANGE_ORIGIN_PIM,
            $this->_as->driver->getUser()
        );

        $this->_as->driver->setReadFlag($this->_folderId, $backendId, $flag);
    }

    /**
     * Perform a message move initiated on the clinet.
     *
     * @param array $uids     The source message ids.
     * @param string $dst     The destination folder uid.
     * @param string $class   The collection class (only needed for SMS).
     *                        @since 2.10.0
     *
     * @return array  An array containing the following keys:
     *   - results: An array with old uids as keys and new uids as values.
     *   - missing: An array containing source uids that were not found on the
     *              IMAP server.
     */
    public function importMessageMove(array $uids, $dst, $class = null)
    {
        // Don't support SMS, but can't tell client that. Send back a phoney
        // UID for any imported SMS objects.
        if ($class == Horde_ActiveSync::CLASS_SMS) {
            return $uids;
        }
        // Filter out SMS if $class is not CLASS_SMS
        $uids = array_filter(
            $uids,
            function ($e) {
                return strpos($e, 'IGNORESMS_') === false;
            }
        );
        $collections = $this->_as->getCollectionsObject();
        $collectionClass = $class ?: $collections->getCollectionClass($this->_folderUid);
        if (empty($collectionClass) || $collectionClass == 'RI') {
            $collectionClass = Horde_ActiveSync::CLASS_EMAIL;
        }
        $dst = $collections->getBackendIdForFolderUid($dst);
        $synckey = $this->_state->getCurrentSyncKey();

        $results = [];
        $pending = [];
        $clientIds = [];
        foreach ($uids as $uid) {
            if ($synckey
                && ($prev = $this->_state->getAppliedMailMove($uid, $synckey))) {
                $results[$uid] = $prev;
                continue;
            }
            // The client may reference an edited draft by the ServerId it
            // kept while append+delete moved the message to a new IMAP UID.
            $backendId = $uid;
            if ($collectionClass == Horde_ActiveSync::CLASS_EMAIL
                && ($alias = $this->_state->getDraftUidForClientId($uid))) {
                $backendId = $alias;
                $clientIds[$backendId] = $uid;
            }
            $pending[] = $backendId;
        }

        if ($pending) {
            $moved = $this->_as->driver->moveMessage(
                $this->_folderId,
                $pending,
                $dst
            );
            if (is_array($moved)) {
                foreach ($moved as $old => $new) {
                    $results[$clientIds[$old] ?? $old] = $new;
                }
            }
        }

        // Check for any missing (not found) source messages.
        $missing = count($results) != count($uids)
            ? array_diff($uids, array_keys($results))
            : [];

        // Update client state. For MOVEITEMS, we are supposed to send
        // a DELETE and ADD command to the appropriate folders on the next
        // sync, but some broken clients don't like this. Save the import
        // in the map table in case we need it later.
        $mod = $this->_as->driver->getSyncStamp($this->_folderId);
        foreach ($pending as $backendId) {
            $uid = $clientIds[$backendId] ?? $backendId;
            if (empty($results[$uid])) {
                continue;
            }
            $change = [];
            $change['id'] = $results[$uid];
            $change['mod'] = $mod;
            $change['serverid'] = $dst;
            $change['class'] = $collectionClass;
            $change['folderuid'] = $this->_folderUid;
            $this->_state->updateState(
                Horde_ActiveSync::CHANGE_TYPE_CHANGE,
                $change,
                Horde_ActiveSync::CHANGE_ORIGIN_PIM,
                $this->_as->driver->getUser()
            );
            if ($synckey) {
                $this->_state->recordAppliedMailMove(
                    $uid,
                    $results[$uid],
                    $synckey,
                    $dst
                );
            }
            // The message left this folder; its wire identity is settled.
            $this->_state->removeDraftUidAliases([$backendId]);
        }

        return ['results' => $results, 'missing' => array_values($missing)];
    }

    /**
     * Import a folder change from the wbxml stream
     *
     * @param string $uid          The folder uid
     * @param string $displayname  The folder display name
     * @param string $parent       The parent folder id.
     * @param integer $type        The EAS Folder type. @since 2.9.0
     *
     * @return Horde_ActiveSync_Message_Folder The new folder object.
     */
    public function importFolderChange($uid, $displayname, $parent = Horde_ActiveSync::FOLDER_ROOT, $type = null)
    {
        $this->_logger->meta(
            sprintf(
                'Horde_ActiveSync_Connector_Importer::importFolderChange(%s, %s, %s, %s)',
                $uid,
                $displayname,
                $parent,
                $type
            )
        );

        // Convert the uids to serverids.
        $collections = $this->_as->getCollectionsObject();
        $parent_sid = !empty($parent)
            ? $collections->getBackendIdForFolderUid($parent)
            : $parent;
        $folderid = !empty($uid)
            ? $collections->getBackendIdForFolderUid($uid)
            : false;

        // Perform the creation in the backend.
        try {
            $results = $this->_as->driver->changeFolder(
                $folderid,
                $displayname,
                $parent_sid,
                $uid,
                $type
            );
        } catch (Horde_ActiveSync_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw $e;
        }

        // @todo Horde 6 this should always return an object.
        if ($results instanceof Horde_ActiveSync_Message_Folder) {
            $folderid = $results->_serverid;
            $uid = $results->serverid;
        } else {
            $this->_logger->meta('Using older BC codepath.');
            // @TODO Remove for 3.0 Need to build a message folder object here
            // for BC reasons.
            $serverid = $results;
            $results = $this->_as->messageFactory('Folder');
            $results->serverid = $serverid;
            $results->_serverid = $folderid;
        }

        $change = [];
        $change['id'] = $uid;
        $change['folderid'] = $folderid;
        $change['mod'] = $displayname;
        $change['parent'] = $parent;
        $this->_state->updateState(
            Horde_ActiveSync::CHANGE_TYPE_CHANGE,
            $change,
            Horde_ActiveSync::CHANGE_ORIGIN_PIM
        );

        return $results;
    }

    /**
     * Imports a folder deletion from the client.
     *
     * @param string $uid     The folder uid
     * @param string $parent  The folder id of the parent folder.
     */
    public function importFolderDeletion($uid, $parent = Horde_ActiveSync::FOLDER_ROOT)
    {
        $collections = $this->_as->getCollectionsObject();
        $parent_sid = !empty($parent)
            ? $collections->getBackendIdForFolderUid($parent)
            : $parent;
        $folderid = $collections->getBackendIdForFolderUid($uid);
        $change = [];
        $change['id'] = $uid;
        $this->_as->driver->deleteFolder($folderid, $parent_sid);
        $this->_state->updateState(
            Horde_ActiveSync::CHANGE_TYPE_DELETE,
            $change,
            Horde_ActiveSync::CHANGE_ORIGIN_PIM
        );
    }

    /**
     *  Check if this change conflicts with server changes
     *  This is only true in the following situations:
     *
     *    Changed here and changed there
     *    Changed here and deleted there
     *    Deleted here and changed there
     *
     * Any other combination of operations can be done
     * (e.g. change flags & move or move & delete)
     *
     * @param string $type      The type of change('change', 'delete' etc...)
     * @param string $folderid  The id of the folder this change is from.
     * @param string $id        The uid for the changed message.
     *
     * @return boolean
     */
    protected function _isConflict($type, $folderid, $id)
    {
        $stat = $this->_as->driver->statMessage($folderid, $id);
        if (!$stat) {
            /* Message is gone, if type is change, this is a conflict */
            return $type == Horde_ActiveSync::CHANGE_TYPE_CHANGE;
        }

        return $this->_state->isConflict($stat, $type);
    }

}
