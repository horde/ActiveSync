<?php

/**
 * Horde_ActiveSync_State_Sql::
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2010-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
/**
 * SQL based state management. Responsible for maintaining device state
 * information such as last sync time, provisioning status, client-sent changes,
 * and for calculating deltas between server and client.
 *
 * Needs a number of SQL tables present:
 *    syncStateTable (horde_activesync_state):
 *        sync_timestamp:    - The timestamp of last sync
 *        sync_key:     - The syncKey for the last sync
 *        sync_pending: - If the last sync resulted in a MOREAVAILABLE, this
 *                        contains a list of UIDs that still need to be sent to
 *                        the client. Used by SYNC only; PING must ignore this
 *                        column and poll IMAP STATUS instead (see getChanges()).
 *        sync_data:    - Any state data that we need to track for the specific
 *                        syncKey. Data such as current folder list on the client
 *                        (for a FOLDERSYNC) and IMAP email UIDs (for Email
 *                        collections during a SYNC).
 *        sync_devid:   - The device id.
 *        sync_folderid:- The folder id for this sync.
 *        sync_user:    - The user for this synckey.
 *        sync_mod:     - The last modification stamp.
 *
 *    syncMapTable (horde_activesync_map):
 *        message_uid    - The server uid for the object
 *        sync_modtime   - The time the change was received from the client and
 *                         applied to the server data store.
 *        sync_key       - The syncKey that was current at the time the change
 *                         was received.
 *        sync_devid     - The device id this change was done on.
 *        sync_user      - The user that initiated the change.
 *
 *    syncDeviceTable (horde_activesync_device):
 *        device_id         - The unique id for this device
 *        device_type       - The device type the client identifies itself with
 *        device_agent      - The user agent string sent by the device
 *        device_policykey  - The current policykey for this device
 *        device_rwstatus   - The current remote wipe status for this device
 *
 *    syncUsersTable (horde_activesync_device_users):
 *        device_user      - A username attached to the device
 *        device_id        - The device id
 *        device_policykey - The provisioned policykey for this device/user
 *                           combination.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2010-2020 Horde LLC (http://www.horde.org/)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
class Horde_ActiveSync_State_Sql extends Horde_ActiveSync_State_Base
{
    /**
     * DB handle
     *
     * @var Horde_Db_Adapter
     */
    protected $_db;

    /**
     * State table name. This table holds the device's current state.
     *
     * @var string
     */
    protected $_syncStateTable;

    /**
     * The Sync Map table. This table temporarily holds information about
     * changes received FROM the client and is used to prevent mirroring back
     * changes to the client that originated there.
     *
     * @var string
     */
    protected $_syncMapTable;

    /**
     * The Sync Mail Map table. Same principle as self::_syncMapTable, but for
     * email collection data.
     *
     * @var string
     */
    protected $_syncMailMapTable;

    /**
     * Device information table.  Holds information about each client.
     *
     * @var string
     */
    protected $_syncDeviceTable;

    /**
     * Users table. Holds information specific to a user.
     *
     * @var string
     */
    protected $_syncUsersTable;

    /**
     * The Synccache table. Holds the sync cache and is used to cache info
     * about SYNC and PING request that are only sent a single time. Also stores
     * data supported looping SYNC requests.
     *
     * @var string
     */
    protected $_syncCacheTable;

    /**
     * Table used to serialize state access per device/user/folder collection.
     */
    protected const COLLECTION_LOCK_TABLE = 'horde_activesync_collection_lock';

    /**
     * True while a collection lock is held (released on save(),
     * updateSyncStamp(), or updateServerIdInState()).
     *
     * The lock is the committed token row in COLLECTION_LOCK_TABLE, not an
     * open database transaction: no Horde_Db transaction stays open while
     * control is handed to the backend (imports, getSyncStamp(), ...). A
     * failed backend statement must only fail that item - on PostgreSQL it
     * would otherwise abort the shared transaction (SQLSTATE 25P02) and take
     * every following state query of the request down with it.
     *
     * @var boolean
     */
    protected $_collectionLockHeld = false;

    /**
     * Token set when this instance acquired the collection lock.
     *
     * @var integer|null
     */
    protected $_collectionLockToken = null;

    /**
     * Folder id used for the active collection lock, if any.
     *
     * @var string|null
     */
    protected $_collectionLockFolderId = null;

    /**
     * Memoized state rows for read-only (PING/heartbeat polling) loads,
     * keyed by folder id. Each entry holds the synckey it was loaded for
     * plus the already binary-decoded sync_mod/sync_data/sync_pending
     * values. Invalidated on any mutating load or save for the folder.
     *
     * @see self::_loadStateReadonly()
     * @var array
     */
    protected $_readonlyStateMemo = [];

    /**
     * Per-request cache of Horde_Db column metadata, keyed by table name.
     * Schema does not change within a request.
     *
     * @var array
     */
    protected $_columnsCache = [];

    /**
     * Const'r
     *
     * @param array  $params   Must contain:
     *      - db:  (Horde_Db_Adapter_Base)  The Horde_Db instance.
     *
     * @return Horde_ActiveSync_State_Sql
     */
    public function __construct(array $params = [])
    {
        parent::__construct($params);
        if (empty($this->_params['db']) || !($this->_params['db'] instanceof Horde_Db_Adapter)) {
            throw new InvalidArgumentException('Missing or invalid Horde_Db parameter.');
        }

        $this->_syncStateTable   = 'horde_activesync_state';
        $this->_syncMapTable     = 'horde_activesync_map';
        $this->_syncDeviceTable  = 'horde_activesync_device';
        $this->_syncUsersTable   = 'horde_activesync_device_users';
        $this->_syncMailMapTable = 'horde_activesync_mailmap';
        $this->_syncCacheTable   = 'horde_activesync_cache';

        $this->_db = $params['db'];
    }

    /**
     * Release a collection lock left behind when the request ends without
     * save().
     */
    public function __destruct()
    {
        if ($this->_collectionLockHeld) {
            $this->_releaseCollectionLock(false);
        }
    }

    /**
     * Read the current sync state row.
     *
     * The row is selected FOR UPDATE inside a short transaction that is
     * committed as soon as the row has been read: a parallel save() of the
     * same sync_key is waited for and its committed row is returned, but no
     * transaction is kept open across the request. Serializing mutating
     * loads against each other is the job of the collection lock.
     *
     * Only a row stored for the requesting device and user is returned. A
     * sync key that exists for another device is reported as missing state
     * (device change, @see self::_isOwnStateRow()).
     *
     * @return array  The state row (sync_data, sync_devid, sync_mod,
     *                sync_pending).
     * @throws Horde_ActiveSync_Exception
     * @throws Horde_ActiveSync_Exception_StateGone
     */
    protected function _readStateRow()
    {
        $started = false;
        if (!$this->_db->transactionStarted()) {
            $this->_db->beginDbTransaction();
            $started = true;
        }

        [$sql, $values] = $this->_ownStateRowQuery();
        /* addLock() appends FOR UPDATE on MySQL/PostgreSQL but is a no-op on
         * SQLite (Horde_Db_Adapter_Pdo_Sqlite). SQLite's file-level locking
         * serializes writes anyway, so the row lock is advisory only there. */
        $this->_db->addLock($sql);

        try {
            $results = $this->_db->selectOne($sql, $values);
        } catch (Horde_Db_Exception $e) {
            if ($started) {
                try {
                    $this->_db->rollbackDbTransaction();
                } catch (Horde_Db_Exception $e2) {
                }
            }
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }

        if ($started) {
            try {
                $this->_db->commitDbTransaction();
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }
        }

        if (empty($results)) {
            $this->_logStateNotFound();
            throw new Horde_ActiveSync_Exception_StateGone();
        }

        return $results;
    }

    /**
     * Build the query that reads the state row of the current sync key for
     * the requesting device and user.
     *
     * The device and user restriction is what keeps a changed device from
     * adopting another device's sync key series
     * (@see self::_isOwnStateRow()).
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @return array  [SQL string, bound values].
     */
    protected function _ownStateRowQuery()
    {
        $sql = 'SELECT sync_data, sync_devid, sync_mod, sync_pending FROM '
            . $this->_syncStateTable
            . ' WHERE sync_key = ? AND sync_devid = ? AND sync_user = ?';
        $values = [
            $this->_syncKey,
            $this->_deviceInfo->id,
            $this->_deviceInfo->user,
        ];
        if (!empty($this->_collection['id'])) {
            $sql .= ' AND sync_folderid = ?';
            $values[] = $this->_collection['id'];
        }

        return [$sql, $values];
    }

    /**
     * Tell whether a state row belongs to the requesting device, user and
     * folder.
     *
     * DEVICE CHANGE - why state rows have an owner check
     * --------------------------------------------------
     * horde_activesync_state has the sync key as its only primary key, but
     * every row also records the device (sync_devid), user (sync_user) and
     * folder (sync_folderid) it was written for. Sync keys are generated per
     * device, so normally nobody else ever presents them.
     *
     * A device change breaks that assumption. When an account is moved to a
     * new phone (device-to-device transfer, restore from a backup), the
     * client keeps its per-folder sync keys but reports a NEW DeviceId. The
     * new device then presents sync keys that were issued to the old device.
     * If the old phone stays online, two device ids advance the same key
     * series ("{guid}N" -> "{guid}N+1") at the same time. Because only one
     * row can exist per sync key, the device that falls behind can never
     * store its next state: its UPDATE does not match (other sync_devid) and
     * its INSERT violates the primary key. It then repeats the same SYNC
     * request forever, each attempt ending in HTTP 500.
     *
     * The state of two devices must therefore never share a key series.
     * Three places enforce this, all based on this ownership test:
     *
     *  1. Mutating loads (self::_ownStateRowQuery()): a sync key that is
     *     stored for another device or user is treated as unknown. The
     *     request gets Horde_ActiveSync_Exception_StateGone, which SYNC
     *     answers with a key mismatch status; the client restarts the
     *     folder with sync key 0 and receives a key series of its own. This
     *     is what a changed device hits on its first SYNC.
     *
     *  2. Mutating loads (self::_assertNextSyncKeyAvailable()): if the NEXT
     *     key of the series already belongs to another device, the series
     *     has been continued by that device (rows written before check 1
     *     existed, or a race). The requesting device is reset the same way,
     *     before any client changes are imported or response data is sent.
     *
     *  3. Saving (self::_saveSyncStateRow()): a row owned by another device
     *     is never overwritten. The save fails, and check 2 resets the
     *     device on its next request.
     *
     * Read-only loads (PING, self::_loadStateReadonly()) are exempt on
     * purpose; the reason is documented there.
     *
     * Resetting is always safe for the other device: a folder reset only
     * deletes rows of the requesting device (self::_resetDeviceState()).
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @param array $owner  A row as returned by self::_syncStateOwner().
     *
     * @return boolean
     */
    protected function _isOwnStateRow(array $owner)
    {
        return (string) $owner['sync_devid'] === (string) $this->_deviceInfo->id
            && (string) $owner['sync_user'] === (string) $this->_deviceInfo->user
            && (string) $owner['sync_folderid'] === (string) $this->_stateFolderId();
    }

    /**
     * Return the owner columns of the state row stored under a sync key,
     * regardless of which device it belongs to.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @param string $syncKey  The sync key.
     *
     * @return array|null  Hash with sync_devid, sync_user and sync_folderid,
     *                     or null if no row exists for the key.
     * @throws Horde_Db_Exception
     */
    protected function _syncStateOwner($syncKey)
    {
        $row = $this->_db->selectOne(
            'SELECT sync_devid, sync_user, sync_folderid FROM '
            . $this->_syncStateTable . ' WHERE sync_key = ?',
            [$syncKey]
        );

        return empty($row) ? null : $row;
    }

    /**
     * Log why no state row could be loaded for the current sync key.
     *
     * A key that exists for another device is logged as such, so a device
     * change (@see self::_isOwnStateRow()) can be told apart from state that
     * is really gone. The lookup is diagnostic only: the caller raises
     * Horde_ActiveSync_Exception_StateGone in both cases.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     */
    protected function _logStateNotFound()
    {
        $owner = null;
        try {
            $owner = $this->_syncStateOwner($this->_syncKey);
        } catch (Horde_Db_Exception $e) {
            // Only the reason is lost; fall back to the generic message.
            $this->_logger->err($e->getMessage());
        }

        if ($owner !== null && !$this->_isOwnStateRow($owner)) {
            $this->_logger->warn(
                sprintf(
                    'STATE: Synckey %s is stored for device %s, not for the requesting device %s (device change). Treating the state as gone so the client resyncs with its own keys.',
                    $this->_syncKey,
                    $owner['sync_devid'],
                    $this->_deviceInfo->id
                )
            );
            return;
        }

        $this->_logger->warn(
            sprintf(
                'STATE: Could not find state for synckey %s.',
                $this->_syncKey
            )
        );
    }

    /**
     * Ensure the next sync key of the current series can be stored by the
     * requesting device.
     *
     * If the next key already exists for another device, that device has
     * continued this key series (device change,
     * @see self::_isOwnStateRow()) and the requesting device could never
     * save its next state. It is reset instead, while nothing has been
     * imported or sent yet.
     *
     * A next key owned by the requesting device itself is fine: the client
     * did not receive the previous response and repeats the request, and
     * the save updates that row.
     *
     * Only mutating loads check this. Read-only loads (PING) never store a
     * new key; the client is reset by the SYNC it sends once PING reports
     * changes (@see self::_loadStateReadonly()).
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @throws Horde_ActiveSync_Exception
     * @throws Horde_ActiveSync_Exception_StateGone
     */
    protected function _assertNextSyncKeyAvailable()
    {
        // Same key format loadState() accepts.
        if (!preg_match('/^(\{[0-9A-Za-z-]+\})([0-9]+)$/', (string) $this->_syncKey, $matches)) {
            return;
        }
        $nextKey = $matches[1] . ((int) $matches[2] + 1);

        try {
            $owner = $this->_syncStateOwner($nextKey);
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }

        if ($owner === null || $this->_isOwnStateRow($owner)) {
            return;
        }

        $this->_logger->warn(
            sprintf(
                'STATE: Next synckey %s is already stored for device %s (device change). The requesting device %s cannot continue this key series; treating the state as gone so the client resyncs with its own keys.',
                $nextKey,
                $owner['sync_devid'],
                $this->_deviceInfo->id
            )
        );
        throw new Horde_ActiveSync_Exception_StateGone(
            'Sync key series continued by another device.'
        );
    }

    /**
     * Return the folder id used for collection locking.
     *
     * @param string|null $folderId  Optional folder id override.
     *
     * @return string
     */
    protected function _collectionLockFolderId($folderId = null)
    {
        if ($folderId !== null) {
            return $folderId;
        }

        if ($this->_type == Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC) {
            return Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC;
        }

        return !empty($this->_collection['id'])
            ? $this->_collection['id']
            : Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC;
    }

    /**
     * Return [sync_user, sync_devid, sync_folderid] for collection locking.
     *
     * @param string|null $folderId  Optional folder id override.
     *
     * @return array
     */
    protected function _collectionLockIdentity($folderId = null)
    {
        if ($folderId === null && $this->_collectionLockFolderId !== null) {
            $folderId = $this->_collectionLockFolderId;
        }

        return [
            $this->_deviceInfo->user,
            $this->_deviceInfo->id,
            $this->_collectionLockFolderId($folderId),
        ];
    }

    /**
     * True when collection locking should not fail the request (SQLite).
     *
     * @return boolean
     */
    protected function _collectionLockIsBestEffort()
    {
        return $this->_db instanceof Horde_Db_Adapter_Pdo_Sqlite;
    }

    /**
     * Ensure a collection lock row exists.
     *
     * @param string $user
     * @param string $devid
     * @param string $folderid
     *
     * @throws Horde_Db_Exception
     */
    protected function _ensureCollectionLockRow($user, $devid, $folderid)
    {
        if ($this->_db->selectValue(
            'SELECT 1 FROM ' . self::COLLECTION_LOCK_TABLE
            . ' WHERE sync_user = ? AND sync_devid = ? AND sync_folderid = ?',
            [$user, $devid, $folderid]
        )) {
            return;
        }

        try {
            $this->_db->insert(
                'INSERT INTO ' . self::COLLECTION_LOCK_TABLE
                . ' (sync_user, sync_devid, sync_folderid, lock_token, lock_time)'
                . ' VALUES (?, ?, ?, NULL, NULL)',
                [$user, $devid, $folderid]
            );
        } catch (Horde_Db_Exception $e) {
            if ($this->_db->selectValue(
                'SELECT 1 FROM ' . self::COLLECTION_LOCK_TABLE
                . ' WHERE sync_user = ? AND sync_devid = ? AND sync_folderid = ?',
                [$user, $devid, $folderid]
            )) {
                return;
            }

            throw $e;
        }
    }

    /**
     * Acquire an exclusive collection lock using portable SQL only.
     *
     * The check-and-set of the lock token runs in a transaction that is
     * committed before this method returns; the committed token row is the
     * lock (bounded by STATE_ROW_LOCK_STALE_SECONDS). No transaction stays
     * open while the request hands control to the backend.
     *
     * @param string|null $folderId  Optional folder id override.
     *
     * @throws Horde_ActiveSync_Exception
     */
    protected function _acquireCollectionLock($folderId = null)
    {
        if ($this->_collectionLockHeld) {
            return;
        }

        if (!in_array(self::COLLECTION_LOCK_TABLE, $this->_db->tables())) {
            return;
        }

        $started = false;
        try {
            [$user, $devid, $lockFolderid] = $this->_collectionLockIdentity($folderId);
            if (!$this->_db->transactionStarted()) {
                $this->_db->beginDbTransaction();
                $started = true;
            }

            $this->_ensureCollectionLockRow($user, $devid, $lockFolderid);

            $sql = 'SELECT lock_token, lock_time FROM ' . self::COLLECTION_LOCK_TABLE
                . ' WHERE sync_user = ? AND sync_devid = ? AND sync_folderid = ?';
            $values = [$user, $devid, $lockFolderid];
            $this->_db->addLock($sql);

            $row = $this->_db->selectOne($sql, $values);
            if (empty($row)) {
                if ($started) {
                    $this->_db->rollbackDbTransaction();
                }
                throw new Horde_ActiveSync_Exception('Collection lock row missing.');
            }

            $now = time();
            $staleBefore = $now - self::STATE_ROW_LOCK_STALE_SECONDS;
            $held = ($row['lock_token'] !== null && $row['lock_token'] !== '');
            $stale = $held && ((int) $row['lock_time'] < $staleBefore);

            if ($held && !$stale) {
                if ($started) {
                    $this->_db->rollbackDbTransaction();
                }
                // Contention with a parallel request is a transient
                // condition, not corrupt state - callers must not react
                // with a state reset.
                throw new Horde_ActiveSync_Exception_TemporaryFailure('Collection lock held.');
            }

            $token = random_int(1, PHP_INT_MAX);
            $this->_db->update(
                'UPDATE ' . self::COLLECTION_LOCK_TABLE
                . ' SET lock_token = ?, lock_time = ?'
                . ' WHERE sync_user = ? AND sync_devid = ? AND sync_folderid = ?',
                [$token, $now, $user, $devid, $lockFolderid]
            );

            // Publish the token: the lock must not depend on this
            // connection's transaction state once the backend runs.
            if ($started) {
                $this->_db->commitDbTransaction();
                $started = false;
            }

            $this->_collectionLockHeld = true;
            $this->_collectionLockToken = $token;
            $this->_collectionLockFolderId = $lockFolderid;
        } catch (Throwable $e) {
            if ($started) {
                try {
                    $this->_db->rollbackDbTransaction();
                } catch (Horde_Db_Exception $e2) {
                }
            }

            if ($this->_collectionLockIsBestEffort()) {
                $this->_collectionLockHeld = false;
                $this->_collectionLockToken = null;
                $this->_collectionLockFolderId = null;
                $this->_logger->meta(
                    'STATE: Collection lock skipped on SQLite: ' . $e->getMessage()
                );
                return;
            }

            throw ($e instanceof Horde_ActiveSync_Exception)
                ? $e
                : new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Release a collection lock acquired by _acquireCollectionLock().
     *
     * The token is cleared in autocommit mode. If the clearing UPDATE fails
     * while a transaction is open on the connection - a backend left it
     * behind, or PostgreSQL aborted it after a failed backend statement -
     * that transaction is rolled back and the UPDATE is retried once, so the
     * lock row does not have to wait for the stale timeout.
     *
     * @param boolean $commit  Kept for the Horde_ActiveSync_State_Base
     *                         contract; the token is cleared either way as
     *                         the lock no longer lives in a transaction.
     */
    protected function _releaseCollectionLock($commit = false)
    {
        if (!$this->_collectionLockHeld) {
            return;
        }

        [$user, $devid, $lockFolderid] = $this->_collectionLockIdentity();
        $sql = 'UPDATE ' . self::COLLECTION_LOCK_TABLE
            . ' SET lock_token = NULL, lock_time = NULL'
            . ' WHERE sync_user = ? AND sync_devid = ? AND sync_folderid = ?'
            . ' AND lock_token = ?';
        $values = [$user, $devid, $lockFolderid, $this->_collectionLockToken];

        try {
            $this->_db->update($sql, $values);
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            if ($this->_db->transactionStarted()) {
                $this->_logger->warn(
                    'STATE: Rolling back a foreign transaction left open on the state connection to release the collection lock.'
                );
                $this->_rollbackDbOnFailure();
                try {
                    $this->_db->update($sql, $values);
                } catch (Horde_Db_Exception $e2) {
                    $this->_logger->err($e2->getMessage());
                }
            }
        }

        $this->_collectionLockHeld = false;
        $this->_collectionLockToken = null;
        $this->_collectionLockFolderId = null;
    }

    /**
     * Unserialize stored PHP data without emitting E_WARNING on failure.
     *
     * Stale or PHP-version-mismatched blobs (e.g. after Horde/PHP upgrades)
     * cause unserialize() to warn; callers already treat false as empty state.
     *
     * @param string|null $data  Raw serialized string.
     *
     * @return mixed|false  The value, or false on failure.
     */
    protected function _unserializeState($data)
    {
        if ($data === '' || $data === null) {
            return false;
        }
        set_error_handler(static function () {
            return true;
        });
        try {
            return unserialize($data);
        } catch (Throwable $e) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Update the serverid for a given folder uid in the folder's state object.
     * Needed when a folder is renamed on a client, but the UID must remain the
     * same.
     *
     * @param string $uid       The folder UID.
     * @param string $serverid  The new serverid for this uid.
     * @since 2.4.0
     */
    public function updateServerIdInState($uid, $serverid)
    {
        $this->_logger->meta(
            sprintf(
                'STATE: Updating serverid in folder state. Setting %s for %s.',
                $serverid,
                $uid
            )
        );

        $this->_acquireCollectionLock($uid);
        try {
            $sql = 'SELECT sync_key, sync_data FROM ' . $this->_syncStateTable . ' WHERE '
                . 'sync_devid = ? AND sync_user = ? AND sync_folderid = ?';

            try {
                $results = $this->_db->select(
                    $sql,
                    [$this->_deviceInfo->id, $this->_deviceInfo->user, $uid]
                );
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }

            try {
                $columns = $this->_db->columns($this->_syncStateTable);
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }

            $update = 'UPDATE ' . $this->_syncStateTable . ' SET sync_data = ? WHERE '
                . 'sync_devid = ? AND sync_user = ? AND sync_folderid = ? AND sync_key = ?';

            foreach ($results as $result) {
                $folder = $this->_unserializeState(
                    $columns['sync_data']->binaryToString($result['sync_data'])
                );
                if ($folder === false) {
                    continue;
                }
                $folder->setServerId($serverid);
                $folder = serialize($folder);
                try {
                    $this->_db->update(
                        $update,
                        [
                            new Horde_Db_Value_Binary($folder),
                            $this->_deviceInfo->id,
                            $this->_deviceInfo->user,
                            $uid,
                            $result['sync_key'],
                        ]
                    );
                } catch (Horde_Db_Exception $e) {
                    $this->_logger->err($e->getMessage());
                    throw new Horde_ActiveSync_Exception($e);
                }
            }

            $this->_releaseCollectionLock(true);
        } catch (Throwable $e) {
            $this->_releaseCollectionLock(false);
            throw $e;
        }
    }

    /**
     * Load the state represented by $syncKey from storage.
     *
     * @throws Horde_ActiveSync_Exception, Horde_ActiveSync_Exception_StateGone
     */
    protected function _loadState()
    {
        if ($this->_loadReadonly) {
            $this->_loadStateReadonly();
            return;
        }

        // A mutating load may change the state; drop any read-only memo.
        unset($this->_readonlyStateMemo[$this->_stateFolderId()]);

        $results = $this->_readStateRow();
        // Device change: stop here if another device already continued
        // this key series (@see self::_isOwnStateRow()).
        $this->_assertNextSyncKeyAvailable();
        $this->_loadStateFromResults($results);
    }

    /**
     * Load the state represented by $syncKey for peeking only (PING /
     * heartbeat polling): a plain SELECT without row lock, transaction, or
     * garbage collection. Repeated loads of the same folder and synckey
     * within this request are served from memory without touching the
     * database; the state objects are still rehydrated from the raw blobs
     * on every call, so each poll iteration operates on a pristine copy.
     *
     * The memo is invalidated by any mutating load or save for the folder;
     * a synckey advanced by a parallel SYNC misses the memo and is read
     * fresh from the database.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @throws Horde_ActiveSync_Exception, Horde_ActiveSync_Exception_StateGone
     */
    protected function _loadStateReadonly()
    {
        $folderid = $this->_stateFolderId();

        $memo = $this->_readonlyStateMemo[$folderid] ?? null;
        if ($memo && $memo['synckey'] === $this->_syncKey) {
            $this->_applyStateData($memo['sync_mod'], $memo['sync_data'], $memo['sync_pending']);
            return;
        }
        unset($this->_readonlyStateMemo[$folderid]);

        // Deliberately NOT restricted to the requesting device, unlike
        // _readStateRow(): after a device change
        // (@see self::_isOwnStateRow()) the peek may read the row the key
        // was copied from. That is harmless, as nothing is written here, and
        // it keeps PING working until the client's next SYNC for the folder
        // is reset. Reporting the state as gone instead would make
        // Horde_ActiveSync_Collections::pollForChanges() drop the folder
        // from the device's PING set, so nothing would trigger that SYNC.
        $sql = 'SELECT sync_data, sync_devid, sync_mod, sync_pending FROM '
            . $this->_syncStateTable . ' WHERE sync_key = ?';
        $values = [$this->_syncKey];
        if (!empty($this->_collection['id'])) {
            $sql .= ' AND sync_folderid = ?';
            $values[] = $this->_collection['id'];
        }

        try {
            $results = $this->_db->selectOne($sql, $values);
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }
        if (empty($results)) {
            $this->_logger->warn(
                sprintf(
                    'STATE: Could not find state for synckey %s.',
                    $this->_syncKey
                )
            );
            throw new Horde_ActiveSync_Exception_StateGone();
        }

        // Decode binary columns once; memoize the decoded strings so the
        // memo stays valid on drivers returning stream resources.
        $columns = $this->_columns($this->_syncStateTable);
        $syncMod = !empty($results['sync_mod']) ? $results['sync_mod'] : 0;
        $rawSyncData = $columns['sync_data']->binaryToString($results['sync_data']);
        $rawSyncPending = !empty($results['sync_pending'])
            ? $columns['sync_pending']->binaryToString($results['sync_pending'])
            : '';

        $this->_readonlyStateMemo[$folderid] = [
            'synckey' => $this->_syncKey,
            'sync_mod' => $syncMod,
            'sync_data' => $rawSyncData,
            'sync_pending' => $rawSyncPending,
        ];

        $this->_applyStateData($syncMod, $rawSyncData, $rawSyncPending);
    }

    /**
     * Return the folder id identifying the current state row.
     *
     * @return string
     */
    protected function _stateFolderId()
    {
        return !empty($this->_collection['id'])
            ? $this->_collection['id']
            : Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC;
    }

    /**
     * Return (and cache per request) the column metadata for a table.
     *
     * @param string $table  The table name.
     *
     * @return array  The Horde_Db column objects, keyed by column name.
     * @throws Horde_ActiveSync_Exception
     */
    protected function _columns($table)
    {
        if (!isset($this->_columnsCache[$table])) {
            try {
                $this->_columnsCache[$table] = $this->_db->columns($table);
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }
        }

        return $this->_columnsCache[$table];
    }

    /**
     * Actually load the state data into the object from the query results.
     *
     * @param array $results  The results array from the state query.
     */
    protected function _loadStateFromResults($results)
    {
        $columns = $this->_columns($this->_syncStateTable);
        $rawSyncData = $columns['sync_data']->binaryToString($results['sync_data']);
        $rawSyncPending = !empty($results['sync_pending'])
            ? $columns['sync_pending']->binaryToString($results['sync_pending'])
            : '';

        $this->_applyStateData(
            !empty($results['sync_mod']) ? $results['sync_mod'] : 0,
            $rawSyncData,
            $rawSyncPending
        );
    }

    /**
     * Populate the state object from the raw (binary-decoded) state row
     * values.
     *
     * @param integer|string $syncMod  The sync_mod column value.
     * @param string $rawSyncData      The serialized sync_data blob.
     * @param string $rawSyncPending   The serialized sync_pending blob.
     */
    protected function _applyStateData($syncMod, $rawSyncData, $rawSyncPending)
    {
        // Load the last known sync time for this collection
        $this->_lastSyncStamp = !empty($syncMod) ? $syncMod : 0;

        // Pre-Populate the current sync timestamp in case this is only a
        // Client -> Server sync.
        $this->_thisSyncStamp = $this->_lastSyncStamp;

        // Restore any state or pending changes
        $data = $this->_unserializeState($rawSyncData);
        $this->_syncPendingBlob = ($rawSyncPending !== '') ? $rawSyncPending : null;
        $pending = $this->_unserializeState($rawSyncPending);

        if ($this->_type == Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC) {
            $this->_folder = ($data !== false) ? $data : [];
            $this->_logger->meta(
                sprintf(
                    'STATE: Loading FOLDERSYNC state containing %d folders.',
                    count($this->_folder)
                )
            );
        } elseif ($this->_type == Horde_ActiveSync::REQUEST_TYPE_SYNC) {
            $data = $this->_normalizeSyncFolderData($data, $rawSyncData);
            $this->_folder = (
                $data !== false
                ? $data
                : $this->_createEmptySyncFolder()
            );
            $this->_changes = ($pending !== false) ? $pending : null;
            if ($this->_changes) {
                $this->_logger->meta(
                    sprintf(
                        'STATE: Found %d changes remaining from previous SYNC.',
                        count($this->_changes)
                    )
                );
            }
        }
    }

    /**
     * Update the syncStamp in the collection state, outside of any other changes.
     * Used to prevent extremely large differences in syncStamps for clients
     * and collections that don't often have changes and the backend server
     * doesn't keep separate syncStamp values per collection.
     *
     * @throws  Horde_ActiveSync_Exception
     */
    public function updateSyncStamp()
    {
        $updated = false;
        if (($this->_thisSyncStamp - $this->_lastSyncStamp) >= self::SYNCSTAMP_UPDATE_THRESHOLD) {
            $this->_logger->meta(
                sprintf(
                    'STATE: Updating sync_mod value from %s to %s without changes.',
                    $this->_lastSyncStamp,
                    $this->_thisSyncStamp
                )
            );
            $sql = 'UPDATE ' . $this->_syncStateTable . ' SET sync_mod = ?'
                . ' WHERE sync_mod = ? AND sync_key = ? AND sync_user = ? AND sync_folderid = ?';
            try {
                $updated = (bool) $this->_db->update(
                    $sql,
                    [
                        $this->_thisSyncStamp,
                        $this->_lastSyncStamp,
                        $this->_syncKey,
                        $this->_deviceInfo->user,
                        $this->_collection['id'],
                    ]
                );
            } catch (Horde_Db_Exception $e) {
                $this->_releaseCollectionLock(false);
                throw new Horde_ActiveSync_Exception($e);
            }
            if ($updated) {
                // sync_mod changed; refresh any read-only memo.
                unset($this->_readonlyStateMemo[$this->_stateFolderId()]);
            }
        }

        if ($this->_collectionLockHeld) {
            $this->_releaseCollectionLock($updated);
        }
    }

    /**
     * Save the current state to storage
     *
     * @param array $options  @see Horde_ActiveSync_State_Base::save()
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function save(array $options = [])
    {
        try {
            $this->_saveState($options);
            if ($this->_collectionLockHeld) {
                $this->_releaseCollectionLock(true);
            }
        } catch (Throwable $e) {
            if ($this->_collectionLockHeld) {
                $this->_releaseCollectionLock(false);
            }
            throw $e;
        }
    }

    /**
     * @param array $options  @see Horde_ActiveSync_State_Base::save()
     *
     * @throws Horde_ActiveSync_Exception
     */
    protected function _saveState(array $options = [])
    {
        $this->_assertValidSyncFolderBeforeSave();

        // Prepare state and pending data
        if ($this->_type == Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC) {
            $data = (isset($this->_folder) ? serialize($this->_folder) : '');
            $pending = '';
        } elseif ($this->_type == Horde_ActiveSync::REQUEST_TYPE_SYNC) {
            if (empty($options['preservePending'])) {
                $this->_finalizeInitialSyncIfComplete();
            }
            $data = (isset($this->_folder) ? serialize($this->_folder) : '');
            if (!empty($options['preservePending']) && $this->_syncPendingBlob !== null) {
                $pendingString = (string) $this->_syncPendingBlob;
            } else {
                $pendingString = (isset($this->_changes)
                    ? serialize(array_values($this->_changes))
                    : '');
                if ($pendingString !== '') {
                    $this->_syncPendingBlob = $pendingString;
                }
            }
        } else {
            $pending = '';
            $data = '';
        }

        if ($this->_type == Horde_ActiveSync::REQUEST_TYPE_SYNC) {
            $this->_assertSyncDataBlob($data);
        }

        // If we are setting the first synckey iteration, do not save the
        // syncstamp/mod, otherwise we will never get the initial set of data.
        $pendingString ??= '';
        $params = [
            'sync_key' => $this->_syncKey,
            'sync_data' => new Horde_Db_Value_Binary((string) $data),
            'sync_devid' => $this->_deviceInfo->id,
            'sync_mod' => (self::getSyncKeyCounter($this->_syncKey) == 1 ? 0 : $this->_thisSyncStamp),
            'sync_folderid' => (!empty($this->_collection['id']) ? $this->_collection['id'] : Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC),
            'sync_user' => $this->_deviceInfo->user,
            'sync_pending' => $pendingString,
            'sync_timestamp' => time(),
        ];
        $this->_logger->meta(
            sprintf(
                'STATE: Saving state: %s',
                serialize([
                    $params['sync_key'],
                    strlen($data),
                    $params['sync_devid'],
                    $params['sync_mod'],
                    $params['sync_folderid'],
                    $params['sync_user'],
                    $this->_changes ? count($this->_changes) : 0,
                    strlen($pendingString),
                    time()])
            )
        );
        $this->_saveSyncStateRow($params);
    }

    /**
     * Persist sync state using Horde_Db (update, else insert).
     *
     * The write runs in its own short transaction (unless the caller already
     * opened one). Mutating SYNC workers for the same folder are serialized
     * by the collection lock, so no row lock has to be carried from
     * _loadState() to this point.
     *
     * The UPDATE only matches a row of the requesting device, user and
     * folder. If it matches nothing and the INSERT then fails, the sync key
     * is already taken: either by a parallel request of the same device
     * (the row is updated instead) or by another device after a device
     * change (the row is left alone and the save fails,
     * @see self::_recoverFromFailedStateInsert()).
     *
     * @param array $params  Column data for horde_activesync_state.
     *
     * @throws Horde_ActiveSync_Exception
     */
    protected function _saveSyncStateRow(array $params)
    {
        // State is changing; any read-only memo for this folder is stale.
        unset($this->_readonlyStateMemo[$params['sync_folderid']]);

        $where = [
            'sync_key = ? AND sync_folderid = ? AND sync_devid = ? AND sync_user = ?',
            [
                $params['sync_key'],
                $params['sync_folderid'],
                $params['sync_devid'],
                $params['sync_user'],
            ],
        ];
        $started = false;

        if (!$this->_db->transactionStarted()) {
            $this->_db->beginDbTransaction();
            $started = true;
        }

        try {
            $updated = $this->_db->updateBlob($this->_syncStateTable, $params, $where);
            if ($updated) {
                if ($started) {
                    $this->_db->commitDbTransaction();
                }
                return;
            }

            try {
                $this->_db->insertBlob(
                    $this->_syncStateTable,
                    $params,
                    'sync_key',
                    $params['sync_key']
                );
            } catch (Horde_Db_Exception $e) {
                // PostgreSQL aborts the whole transaction when a statement
                // fails: every further statement, including the lookup
                // that decides how to recover, is rejected with SQLSTATE
                // 25P02 until the transaction is rolled back. Nothing else
                // was written in it (the UPDATE above matched no row), so
                // start over with a fresh one.
                //
                // A caller's transaction is not ours to roll back. The
                // recovery then only works on databases that keep a
                // transaction usable after a constraint violation.
                if ($started) {
                    $this->_db->rollbackDbTransaction();
                    $this->_db->beginDbTransaction();
                }
                $this->_recoverFromFailedStateInsert($params, $where, $e);
            }

            if ($started) {
                $this->_db->commitDbTransaction();
            }
        } catch (Horde_Db_Exception $e) {
            if ($started) {
                try {
                    $this->_db->rollbackDbTransaction();
                } catch (Horde_Db_Exception $e2) {
                }
            }

            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Decide what to do after the INSERT of a state row failed.
     *
     * Must run in a usable transaction (@see self::_saveSyncStateRow()).
     *
     *  - No row exists under the sync key: the INSERT failed for another
     *    reason; the failure is passed on.
     *  - The row belongs to the requesting device, user and folder: a
     *    parallel request inserted it first; it is updated instead.
     *  - The row belongs to another device: device change
     *    (@see self::_isOwnStateRow()). The other device's state must not
     *    be overwritten, so the failure is passed on. The requesting
     *    device is reset on its next request by
     *    self::_assertNextSyncKeyAvailable().
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @param array $params          Column data for horde_activesync_state.
     * @param array $where           The UPDATE condition matching the
     *                               requesting device's own row.
     * @param Horde_Db_Exception $e  The INSERT failure.
     *
     * @throws Horde_Db_Exception
     */
    protected function _recoverFromFailedStateInsert(
        array $params,
        array $where,
        Horde_Db_Exception $e
    ) {
        $owner = $this->_syncStateOwner($params['sync_key']);

        if ($owner === null) {
            $this->_logger->err(
                sprintf(
                    'STATE: Persist INSERT failed for synckey %s folder %s: %s',
                    $params['sync_key'],
                    $params['sync_folderid'],
                    $e->getMessage()
                )
            );
            throw $e;
        }

        if (!$this->_isOwnStateRow($owner)) {
            $this->_logger->err(
                sprintf(
                    'STATE: Synckey %s is already stored for device %s (device change). Not overwriting it with the state of the requesting device %s.',
                    $params['sync_key'],
                    $owner['sync_devid'],
                    $params['sync_devid']
                )
            );
            throw $e;
        }

        $this->_logger->meta(
            'STATE: Concurrent insert for synckey '
            . $params['sync_key']
            . '; updating existing row.'
        );
        if (!$this->_db->updateBlob($this->_syncStateTable, $params, $where)) {
            throw $e;
        }
    }

    /**
     * Update the state to reflect changes
     *
     * Notes: If we are importing client changes, need to update the syncMapTable
     * so we don't mirror back the changes on next sync. If we are exporting
     * server changes, we need to track which changes have been sent (by
     * removing them from $this->_changes) so we know which items to send on the
     * next sync if a MOREAVAILBLE response was needed.  If this is being called
     * from a FOLDERSYNC command, update state accordingly.
     *
     * @param string $type      The type of change (change, delete, flags or
     *                          foldersync)
     * @param array $change     A stat/change hash describing the change.
     *  Contains:
     *    - id: (mixed)         The message uid the change applies to.
     *    - serverid: (string)  The backend server id for the folder.
     *    - folderuid: (string) The EAS folder UID for the folder.
     *    - parent: (string)    The parent of the current folder, if any.
     *    - flags: (array)      If this is a flag change, the state of the flags.
     *    - mod: (integer)      The modtime of this change.
     *
     * @param integer $origin   Flag to indicate the origin of the change:
     *    Horde_ActiveSync::CHANGE_ORIGIN_NA  - Not applicapble/not important
     *    Horde_ActiveSync::CHANGE_ORIGIN_PIM - Change originated from client
     *
     * @param string $user      The current sync user, only needed if change
     *                          origin is CHANGE_ORIGIN_PIM
     * @param string $clientid  client clientid sent when adding a new message
     *
     * @todo This method needs some cleanup, abstraction.
     */
    public function updateState(
        $type,
        array $change,
        $origin = Horde_ActiveSync::CHANGE_ORIGIN_NA,
        $user = null,
        $clientid = ''
    ) {
        $this->_logger->meta(sprintf('STATE: Updating state during %s', $type));

        if ($origin == Horde_ActiveSync::CHANGE_ORIGIN_PIM) {
            if ($this->_type == Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC) {
                foreach ($this->_folder as $fi => $state) {
                    if ($state['id'] == $change['id']) {
                        unset($this->_folder[$fi]);
                        break;
                    }
                }
                if ($type != Horde_ActiveSync::CHANGE_TYPE_DELETE) {
                    $this->_folder[] = $change;
                }
                $this->_folder = array_values($this->_folder);
                return;
            }

            // Some requests like e.g., MOVEITEMS do not include the state
            // information since there is no SYNCKEY. Attempt to map this from
            // the $change array.
            if (empty($this->_collection)) {
                $this->_collection = [
                    'class' => $change['class'],
                    'id' => $change['folderuid']];
            }
            $syncKey = empty($this->_syncKey)
                ? $this->getLatestSynckeyForCollection($this->_collection['id'])
                : $this->_syncKey;

            // This is an incoming change from the client, store it so we
            // don't mirror it back to device.
            // @todo: Use bitmask for the change type so we don't have to
            // maintain a separate field for each type.
            switch ($this->_collection['class']) {
                case Horde_ActiveSync::CLASS_EMAIL:
                    if ($type == Horde_ActiveSync::CHANGE_TYPE_CHANGE
                        && isset($change['flags']) && is_array($change['flags'])
                        && !empty($change['flags'])) {
                        $type = Horde_ActiveSync::CHANGE_TYPE_FLAGS;
                    }
                    switch ($type) {
                        case Horde_ActiveSync::CHANGE_TYPE_FLAGS:
                            if (isset($change['flags']['read'])) {
                                // This is a mail sync changing only a read flag.
                                $sql = 'INSERT INTO ' . $this->_syncMailMapTable
                                    . ' (message_uid, sync_key, sync_devid,'
                                    . ' sync_folderid, sync_user, sync_read)'
                                    . ' VALUES (?, ?, ?, ?, ?, ?)';
                                $flag_value = !empty($change['flags']['read']);
                            } elseif (isset($change['flags']['flagged'])) {
                                $sql = 'INSERT INTO ' . $this->_syncMailMapTable
                                    . ' (message_uid, sync_key, sync_devid,'
                                    . ' sync_folderid, sync_user, sync_flagged)'
                                    . ' VALUES (?, ?, ?, ?, ?, ?)';
                                $flag_value = !empty($change['flags']['flagged']);
                            }
                            if (isset($change['categories']) && $change['categories']) {
                                $sql = 'INSERT INTO ' . $this->_syncMailMapTable
                                   . ' (message_uid, sync_key, sync_devid,'
                                   . ' sync_folderid, sync_user, sync_category)'
                                   . ' VALUES (?, ?, ?, ?, ?, ?)';
                                $flag_value = md5(implode('', $change['categories']));
                            }
                            break;
                        case Horde_ActiveSync::CHANGE_TYPE_DELETE:
                            $sql = 'INSERT INTO ' . $this->_syncMailMapTable
                                . ' (message_uid, sync_key, sync_devid,'
                                . ' sync_folderid, sync_user, sync_deleted)'
                                . ' VALUES (?, ?, ?, ?, ?, ?)';
                            $flag_value = true;
                            break;
                        case Horde_ActiveSync::CHANGE_TYPE_CHANGE:
                            // Used to remember "new" messages that are a result of
                            // a MOVEITEMS request.
                            $sql = 'INSERT INTO ' . $this->_syncMailMapTable
                                . ' (message_uid, sync_key, sync_devid,'
                                . ' sync_folderid, sync_user, sync_changed)'
                                . ' VALUES (?, ?, ?, ?, ?, ?)';
                            $flag_value = true;
                            break;
                        case Horde_ActiveSync::CHANGE_TYPE_DRAFT:
                            // Incoming draft messge.
                            $sql = 'INSERT INTO ' . $this->_syncMailMapTable
                                . ' (message_uid, sync_key, sync_devid,'
                                . ' sync_folderid, sync_user, sync_draft)'
                                . ' VALUES (?, ?, ?, ?, ?, ?)';
                            $flag_value = true;
                            break;
                    }
                    $params = [$change['id'], $syncKey, $this->_deviceInfo->id,
                        $change['serverid'], $user, $flag_value,
                    ];
                    break;

                default:
                    $sql = 'INSERT INTO ' . $this->_syncMapTable
                        . ' (message_uid, sync_modtime, sync_key, sync_devid,'
                        . ' sync_folderid, sync_user, sync_clientid, sync_deleted)'
                        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
                    $params = [
                        $change['id'],
                        $change['mod'],
                        $syncKey,
                        $this->_deviceInfo->id,
                        $change['serverid'],
                        $user,
                        $clientid,
                        $type == Horde_ActiveSync::CHANGE_TYPE_DELETE];
            }

            try {
                $this->_db->insert($sql, $params);
            } catch (Horde_Db_Exception $e) {
                throw new Horde_ActiveSync_Exception($e);
            }
        } else {
            // We are sending server changes; $this->_changes contains changes.
            // We need to track which ones are sent since not all may be sent.
            // Store the leftovers for sending next request via MOREAVAILABLE.
            //
            // @todo FIX BC HACK for differing data structures when sending
            // initial change set.
            foreach ($this->_changes as $key => $value) {
                if ((is_array($value) && $value['id'] == $change['id']) || $value == $change['id']) {
                    if ($this->_type == Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC) {
                        foreach ($this->_folder as $fi => $state) {
                            if ($state['id'] == $value['id']) {
                                unset($this->_folder[$fi]);
                                break;
                            }
                        }
                        // Only save what we need. Note that 'mod' is eq to the
                        // folder id, since that is the only thing that can
                        // change in a folder.
                        if ($type != Horde_ActiveSync::CHANGE_TYPE_DELETE) {
                            $folder = $this->_backend->getFolder($value['serverid']);
                            $stat = $this->_backend->statFolder(
                                $value['id'],
                                (empty($value['parent']) ? '0' : $value['parent']),
                                $folder->displayname,
                                $folder->_serverid,
                                $folder->type
                            );
                            $this->_folder[] = $stat;
                            $this->_folder = array_values($this->_folder);
                        }
                    }
                    unset($this->_changes[$key]);
                    $this->_acknowledgeExportedChange($type, $change);
                    break;
                }
            }
        }
    }

    /**
     * Load the device object.
     *
     * @param string $devId   The device id to obtain
     * @param string $user    The user to retrieve user-specific device info for
     * @param array  $params  Additional parameters:
     *   - force: (boolean)  If true, reload the device info even if it's
     *     already loaded. Used to refresh values such as device_rwstatus that
     *     may have changed during a long running PING/SYNC. DEFAULT: false.
     *     @since  2.31.0
     *
     * @return Horde_ActiveSync_Device  The device object
     * @throws Horde_ActiveSync_Exception
     */
    public function loadDeviceInfo($devId, $user = null, $params = [])
    {
        // See if we already have this device, for this user loaded
        if (empty($params['force'])
            && !empty($this->_deviceInfo)
            && $this->_deviceInfo->id == $devId
            && !empty($this->_deviceInfo)
            && $user == $this->_deviceInfo->user) {
            return $this->_deviceInfo;
        }

        $query = 'SELECT device_type, device_agent, '
            . 'device_rwstatus, device_supported, device_properties FROM '
            . $this->_syncDeviceTable . ' WHERE device_id = ?';

        try {
            if (!$device = $this->_db->selectOne($query, [$devId])) {
                throw new Horde_ActiveSync_Exception('Device not found.');
            }
            $columns = $this->_db->columns($this->_syncDeviceTable);
            $device['device_properties'] = $columns['device_properties']
                ->binaryToString($device['device_properties']);
            $device['device_supported'] = $columns['device_supported']
                ->binaryToString($device['device_supported']);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }

        $duser = [];
        if (!empty($user)) {
            $query = 'SELECT device_policykey, device_accountonly_rwstatus FROM '
                . $this->_syncUsersTable
                . ' WHERE device_id = ? AND device_user = ?';
            try {
                $duser = $this->_db->selectOne($query, [$devId, $user]) ?: [];
            } catch (Horde_Db_Exception $e) {
                throw new Horde_ActiveSync_Exception($e);
            }
        }

        $this->_deviceInfo = new Horde_ActiveSync_Device($this);
        $this->_deviceInfo->rwstatus = $device['device_rwstatus'];
        $this->_deviceInfo->accountOnlyRwstatus = !empty($duser['device_accountonly_rwstatus'])
            ? $duser['device_accountonly_rwstatus']
            : Horde_ActiveSync::RWSTATUS_NA;
        $this->_deviceInfo->deviceType = $device['device_type'];
        $this->_deviceInfo->userAgent = $device['device_agent'];
        $this->_deviceInfo->id = $devId;
        $this->_deviceInfo->user = $user;
        $this->_deviceInfo->supported = $this->_unserializeState($device['device_supported']) ?: [];
        if (empty($duser)) {
            $this->_deviceInfo->policykey = 0;
        } else {
            $this->_deviceInfo->policykey = empty($duser['device_policykey'])
                ? 0
                : $duser['device_policykey'];
        }
        $this->_deviceInfo->properties = $this->_unserializeState($device['device_properties']) ?: [];

        return $this->_deviceInfo;
    }

    /**
     * Set new device info
     *
     * @param Horde_ActiveSync_Device $data  The device information
     * @param array $dirty                   Array of dirty properties.
     *                                       @since 2.9.0
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function setDeviceInfo(Horde_ActiveSync_Device $data, array $dirty = [])
    {
        // Make sure we have the device entry
        try {
            if (!$this->deviceExists($data->id)) {
                $this->_logger->meta(sprintf('STATE: Device entry does not exist for %s creating it.', $data->id));
                $query = 'INSERT INTO ' . $this->_syncDeviceTable
                    . ' (device_type, device_agent, device_rwstatus, device_id, device_supported)'
                    . ' VALUES(?, ?, ?, ?, ?)';
                $values = [
                    $data->deviceType,
                    (!empty($data->userAgent) ? $data->userAgent : ''),
                    $data->rwstatus,
                    $data->id,
                    (!empty($data->supported) ? serialize($data->supported) : ''),
                ];
                $this->_db->insert($query, $values);
            } else {
                $this->_logger->meta(
                    (sprintf(
                        'STATE: Device entry exists for %s, updating userAgent, version, and supported.',
                        $data->id
                    ))
                );
                // device_supported is immutable, and only sent during the initial
                // sync request, so only set it if it's non-empty.
                $query = 'UPDATE ' . $this->_syncDeviceTable
                    . ' SET device_agent = ?, device_properties = ?' . (!empty($data->supported) ? ', device_supported = ?' : '')
                    . ' WHERE device_id = ?';
                $values = [
                    (!empty($data->userAgent) ? $data->userAgent : ''),
                    serialize($data->properties),
                ];
                if (!empty($data->supported)) {
                    $values[] = serialize($data->supported);
                }
                $values[] = $data->id;
                $this->_db->update($query, $values);
            }
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }

        $this->_deviceInfo = $data;

        // See if we have the user already also
        try {
            $query = 'SELECT COUNT(*) FROM ' . $this->_syncUsersTable . ' WHERE device_id = ? AND device_user = ?';
            $cnt = $this->_db->selectValue($query, [$data->id, $data->user]);
            if ($cnt == 0) {
                $this->_logger->meta(
                    sprintf(
                        'STATE: Device entry does not exist for device %s and user %s - creating it.',
                        $data->id,
                        $data->user
                    )
                );
                $query = 'INSERT INTO ' . $this->_syncUsersTable
                    . ' (device_id, device_user, device_policykey)'
                    . ' VALUES(?, ?, ?)';

                $values = [
                    $data->id,
                    $data->user,
                    $data->policykey,
                ];
                return $this->_db->insert($query, $values);
            }
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Set the device's properties as sent by a SETTINGS request.
     *
     * @param array $data       The device settings
     * @param string $deviceId  The device id.
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function setDeviceProperties(array $data, $deviceId)
    {
        $query = 'UPDATE ' . $this->_syncDeviceTable . ' SET device_properties = ?'
            . ' WHERE device_id = ?';
        $properties = [
            serialize($data),
            $deviceId];
        try {
            $this->_db->update($query, $properties);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Check that a given device id is known to the server. This is regardless
     * of Provisioning status. If $user is provided, checks that the device
     * is attached to the provided username.
     *
     * @param string $devId  The device id to check.
     * @param string $user   The device should be owned by this user.
     *
     * @return integer  The numer of device entries found for the give devId,
     *                  user combination. I.e., 0 == no device exists.
     */
    public function deviceExists($devId, $user = null)
    {
        if (!empty($user)) {
            $query = 'SELECT COUNT(*) FROM ' . $this->_syncDeviceTable
                . ' d INNER JOIN ' . $this->_syncUsersTable
                . ' u on d.device_id = u.device_id'
                . ' WHERE u.device_id = ? AND device_user = ?';
            $values = [$devId, $user];
        } else {
            $query = 'SELECT COUNT(*) FROM ' . $this->_syncDeviceTable . ' WHERE device_id = ?';
            $values = [$devId];
        }

        try {
            return $this->_db->selectValue($query, $values);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * List all devices that we know about.
     *
     * @param string $user  The username to list devices for. If empty, will
     *                      return all devices.
     * @param array $filter An array of optional filters where the keys are
     *                      field names and the values are values to match.
     *
     * @return array  An array of device hashes
     * @throws Horde_ActiveSync_Exception
     */
    public function listDevices($user = null, $filter = [])
    {
        $query = 'SELECT d.device_id AS device_id, device_type, device_agent,'
            . ' device_policykey, device_rwstatus, device_accountonly_rwstatus,'
            . ' device_user, device_properties FROM '
            . $this->_syncDeviceTable . ' d  INNER JOIN ' . $this->_syncUsersTable
            . ' u ON d.device_id = u.device_id';
        $values = [];
        $glue = false;
        if (!empty($user)) {
            $query .= ' WHERE u.device_user = ?';
            $values[] = $user;
            $glue = true;
        }
        $explicit_fields = ['device_id', 'device_type', 'device_agent', 'device_user'];
        foreach ($filter as $key => $value) {
            if (in_array($key, $explicit_fields)) {
                $query .= ($glue ? ' AND ' : ' WHERE ') . 'd.' . $key . ' LIKE ?';
                $values[] = $value . '%';
            }
        }

        try {
            return $this->_db->selectAll($query, $values);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Get the last time the loaded device issued a SYNC request.
     *
     * @param string $id   The (optional) devivce id. If empty will use the
     *                     currently loaded device.
     * @param string $user The (optional) user id. If empty wil use the
     *                     currently loaded device.
     *
     * @return integer  The timestamp of the last sync, regardless of collection
     * @throws Horde_ActiveSync_Exception
     */
    public function getLastSyncTimestamp($id = null, $user = null)
    {
        if (empty($id) && empty($this->_deviceInfo)) {
            throw new Horde_ActiveSync_Exception('Device not loaded.');
        }
        $id = empty($id) ? $this->_deviceInfo->id : $id;
        $user = empty($user) ? $this->_deviceInfo->user : $user;
        $params = [$id];

        $sql = 'SELECT MAX(sync_timestamp) FROM ' . $this->_syncStateTable . ' WHERE sync_devid = ?';
        if (!empty($user)) {
            $sql .= ' AND sync_user = ?';
            $params[] = $user;
        }

        try {
            return $this->_db->selectValue($sql, $params);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Save a new device policy key to storage.
     *
     * @param string $devId  The device id
     * @param integer $key   The new policy key
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function setPolicyKey($devId, $key)
    {
        if (empty($this->_deviceInfo) || $devId != $this->_deviceInfo->id) {
            $this->_logger->err('STATE: Device not loaded');
            throw new Horde_ActiveSync_Exception('Device not loaded');
        }

        $query = 'UPDATE ' . $this->_syncUsersTable
            . ' SET device_policykey = ? WHERE device_id = ? AND device_user = ?';
        try {
            $this->_db->update($query, [$key, $devId, $this->_backend->getUser()]);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Reset ALL device policy keys. Used when server policies have changed
     * and you want to force ALL devices to pick up the changes. This will
     * cause all devices that support provisioning to be reprovisioned.
     *
     * @throws Horde_ActiveSync_Exception
     *
     */
    public function resetAllPolicyKeys()
    {
        $query = 'UPDATE ' . $this->_syncUsersTable . ' SET device_policykey = 0';
        try {
            $this->_db->update($query);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Set a new remotewipe status for the device
     *
     * @param string $devId    The device id.
     * @param string $status   A Horde_ActiveSync::RWSTATUS_* constant.
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function setDeviceRWStatus($devId, $status)
    {
        if ($status == Horde_ActiveSync::RWSTATUS_ACCOUNTONLY_PENDING
            || $status == Horde_ActiveSync::RWSTATUS_ACCOUNTONLY_WIPED) {
            throw new Horde_ActiveSync_Exception(
                'Account-only remote wipe status must be set via setAccountOnlyRWStatus().'
            );
        }

        $query = 'UPDATE ' . $this->_syncDeviceTable . ' SET device_rwstatus = ?'
            . ' WHERE device_id = ?';
        $values = [$status, $devId];
        try {
            $this->_db->update($query, $values);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }

        if ($status == Horde_ActiveSync::RWSTATUS_PENDING) {
            // Need to clear the policykey to force a PROVISION. Clear ALL
            // entries, to ensure the device is wiped.
            $query = 'UPDATE ' . $this->_syncUsersTable
                . ' SET device_policykey = 0 WHERE device_id = ?';
            try {
                $this->_db->update($query, [$devId]);
            } catch (Horde_Db_Exception $e) {
                throw new Horde_ActiveSync_Exception($e);
            }
        }
    }

    /**
     * Set account-only remote wipe status for a device user.
     *
     * @param string $devId    The device id.
     * @param string $user     The device user.
     * @param string $status   A Horde_ActiveSync::RWSTATUS_* constant.
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function setAccountOnlyRWStatus($devId, $user, $status)
    {
        $query = 'UPDATE ' . $this->_syncUsersTable
            . ' SET device_accountonly_rwstatus = ?'
            . ' WHERE device_id = ? AND device_user = ?';
        $values = [$status, $devId, $user];
        try {
            $this->_db->update($query, $values);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }

        if ($status == Horde_ActiveSync::RWSTATUS_ACCOUNTONLY_PENDING) {
            $query = 'UPDATE ' . $this->_syncUsersTable
                . ' SET device_policykey = 0 WHERE device_id = ? AND device_user = ?';
            try {
                $this->_db->update($query, [$devId, $user]);
            } catch (Horde_Db_Exception $e) {
                throw new Horde_ActiveSync_Exception($e);
            }
        }

        if (!empty($this->_deviceInfo)
            && $this->_deviceInfo->id == $devId
            && $this->_deviceInfo->user == $user) {
            $this->_deviceInfo->accountOnlyRwstatus = $status;
        }
    }

    /**
     * Explicitly remove a state from storage.
     *
     * @param array $options  An options array containing at least one of:
     *   - synckey: (string)  Remove only the state associated with this synckey.
     *              DEFAULT: All synckeys are removed for the specified device.
     *   - devId:   (string)  Remove all information for this device.
     *              DEFAULT: None. If no device, a synckey is required.
     *   - user:    (string) Restrict to removing data for this user only.
     *              DEFAULT: None - all users for the specified device are removed.
     *   - id:      (string)  When removing device state, restrict ro removing data
     *                        only for this collection.
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function removeState(array $options)
    {
        $state_query = 'DELETE FROM ' . $this->_syncStateTable . ' WHERE';
        $map_query = 'DELETE FROM %TABLE% WHERE';

        // If the device is flagged as wiped, and we are removing the state,
        // we MUST NOT restrict to user since it will not remove the device's
        // device table entry, and the device will continue to be wiped each
        // time it connects.
        if (!empty($options['devId']) && !empty($options['user'])) {
            $q = 'SELECT device_rwstatus FROM ' . $this->_syncDeviceTable
                . ' WHERE device_id = ?';

            try {
                $results = $this->_db->selectValue($q, [$options['devId']]);
                if ($results != Horde_ActiveSync::RWSTATUS_NA
                    && $results != Horde_ActiveSync::RWSTATUS_OK) {
                    return $this->removeState(['devId' => $options['devId']]);
                }
            } catch (Horde_Db_Exception $e) {
                throw new Horde_ActiveSync_Exception($e);
            }

            $state_query .= ' sync_devid = ? AND sync_user = ?';
            $map_query .= ' sync_devid = ? AND sync_user = ?';
            $user_query = 'DELETE FROM ' . $this->_syncUsersTable
                . ' WHERE device_id = ? AND device_user = ?';
            $state_values = $values = [$options['devId'], $options['user']];

            if (!empty($options['id'])) {
                $state_query .= ' AND sync_folderid = ?';
                $map_query .= ' AND sync_folderid = ?';
                $state_values[] = $options['id'];

                $this->_logger->meta(
                    sprintf(
                        'STATE: Removing device %s state for user %s and collection %s.',
                        $options['devId'],
                        $options['user'],
                        $options['id']
                    )
                );
            } else {
                $this->_logger->meta(
                    sprintf(
                        'STATE: Removing device %s state for user %s.',
                        $options['devId'],
                        $options['user']
                    )
                );
                $this->deleteSyncCache($options['devId'], $options['user']);
            }
        } elseif (!empty($options['devId'])) {
            $state_query .= ' sync_devid = ?';
            $map_query .= ' sync_devid = ?';
            $user_query = 'DELETE FROM ' . $this->_syncUsersTable
                . ' WHERE device_id = ?';
            $device_query = 'DELETE FROM ' . $this->_syncDeviceTable
                . ' WHERE device_id = ?';
            $state_values = $values = [$options['devId']];
            $this->_logger->meta(
                sprintf(
                    'STATE: Removing all device state for device %s.',
                    $options['devId']
                )
            );
            $this->deleteSyncCache($options['devId']);
        } elseif (!empty($options['user'])) {
            $state_query .= ' sync_user = ?';
            $map_query .= ' sync_user = ?';
            $user_query = 'DELETE FROM ' . $this->_syncUsersTable
                . ' WHERE device_user = ?';
            $state_values = $values = [$options['user']];
            $this->_logger->meta(
                sprintf(
                    'STATE: Removing all device state for user %s.',
                    $options['user']
                )
            );
            $this->deleteSyncCache(null, $options['user']);
        } elseif (!empty($options['synckey'])) {
            $state_query .= ' sync_key = ?';
            $map_query .= ' sync_key = ?';
            $state_values = $values = [$options['synckey']];
            $this->_logger->meta(
                sprintf(
                    'STATE: Removing device state for sync_key %s only.',
                    $options['synckey']
                )
            );
        } else {
            return;
        }

        try {
            $this->_db->delete($state_query, $state_values);
            $this->_db->delete(
                str_replace('%TABLE%', $this->_syncMapTable, $map_query),
                $state_values
            );
            $this->_db->delete(
                str_replace('%TABLE%', $this->_syncMailMapTable, $map_query),
                $state_values
            );

            if (!empty($user_query)) {
                $this->_db->delete($user_query, $values);
            }
            if (!empty($device_query)) {
                $this->_db->delete($device_query, $values);
            } elseif (!empty($user_query)) {
                $sql = 'SELECT t1.device_id FROM horde_activesync_device t1 '
                    . 'LEFT JOIN horde_activesync_device_users t2 '
                    . 'ON t1.device_id = t2.device_id WHERE t2.device_id IS NULL';
                try {
                    $devids = $this->_db->selectValues($sql);
                    foreach ($devids as $id) {
                        $this->_db->delete(
                            'DELETE FROM horde_activesync_device WHERE device_id = ?',
                            [$id]
                        );
                    }
                } catch (Horde_Db_Exception $e) {
                    throw new Horde_ActiveSync_Exception($e->getMessage());
                }
            }
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Check and see that we didn't already see the incoming change from the client.
     * This would happen e.g., if the client failed to receive the server response
     * after successfully importing new messages.
     *
     * @param string $id  The client id sent during message addition.
     *
     * @return string The UID for the given clientid, null if none found.
     * @throws Horde_ActiveSync_Exception
     */
    public function isDuplicatePIMAddition($id)
    {
        $sql = 'SELECT message_uid FROM ' . $this->_syncMapTable
            . ' WHERE sync_clientid = ? AND sync_user = ? AND sync_devid = ?';
        $params = [$id, $this->_deviceInfo->user, $this->_deviceInfo->id];
        if (!empty($this->_collection['serverid'])) {
            $sql .= ' AND sync_folderid = ?';
            $params[] = $this->_collection['serverid'];
        }
        try {
            $uid = $this->_db->selectValue($sql, $params);

            return $uid;
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Check if the UID provided was altered during the SYNC_KEY provided.
     *
     * @param string $uid      The UID to check.
     * @param string $synckey  The synckey to check.
     *
     * @return boolean  True if the provided UID was updated during the
     *                  SYNC for the synckey provided.
     * @since  2.31.0
     */
    public function isDuplicatePIMChange($uid, $synckey)
    {
        $sql = 'SELECT count(*) FROM ' . $this->_syncMapTable
            . ' WHERE message_uid = ? AND sync_user = ? AND sync_key = ?'
            . ' AND sync_devid = ?';
        try {
            return (bool) $this->_db->selectValue(
                $sql,
                [$uid, $this->_deviceInfo->user, $synckey, $this->_deviceInfo->id]
            );
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * @since 3.0.3
     */
    public function getAppliedPIMChange($serverid, $synckey)
    {
        if (empty($this->_collection['serverid'])) {
            return null;
        }
        $clientid = self::draftModifyClientId(
            $this->_collection['serverid'],
            $serverid
        );
        $sql = 'SELECT message_uid FROM ' . $this->_syncMapTable
            . ' WHERE sync_clientid = ? AND sync_key = ? AND sync_user = ?'
            . ' AND sync_devid = ? AND sync_folderid = ?';
        try {
            $uid = $this->_db->selectValue(
                $sql,
                [
                    $clientid,
                    $synckey,
                    $this->_deviceInfo->user,
                    $this->_deviceInfo->id,
                    $this->_collection['serverid'],
                ]
            );
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
        if ($uid === null || $uid === false) {
            return null;
        }

        return ['id' => $uid, 'mod' => 0, 'flags' => []];
    }

    /**
     * @since 3.0.3
     */
    public function recordAppliedPIMChange($oldId, array $stat, $synckey)
    {
        if (empty($this->_collection['serverid']) || empty($stat['id'])) {
            return;
        }
        $this->_insertMapClientIdRow(
            self::draftModifyClientId($this->_collection['serverid'], $oldId),
            $stat['id'],
            $this->_collection['serverid'],
            $synckey,
            !empty($stat['mod']) ? $stat['mod'] : 0
        );
    }

    /**
     * @since 3.0.3
     */
    public function recordPIMAddition($clientid, $uid, $folderId, $synckey = null)
    {
        if ($clientid === '' || $clientid === null || $clientid === false) {
            return;
        }
        $syncKey = $synckey ?: (empty($this->_syncKey)
            ? $this->getLatestSynckeyForCollection($this->_collection['id'] ?? '')
            : $this->_syncKey);
        $this->_insertMapClientIdRow($clientid, $uid, $folderId, $syncKey, time());
    }

    /**
     * @since 3.0.3
     */
    public function isMailMapChangeApplied($uid, $type, $synckey = null)
    {
        if (empty($this->_collection['serverid'])) {
            return false;
        }
        // PostgreSQL mailmap.message_uid is integer (IMAP UID). Non-mail
        // collections use UUID strings; querying them aborts the txn (22P02).
        if (!$this->_isMailMapMessageUid($uid)) {
            return false;
        }
        $column = null;
        switch ($type) {
            case Horde_ActiveSync::CHANGE_TYPE_DELETE:
                $column = 'sync_deleted';
                break;
            case Horde_ActiveSync::CHANGE_TYPE_FLAGS:
                // Any flag column counts as applied for short-circuit.
                $sql = 'SELECT COUNT(*) FROM ' . $this->_syncMailMapTable
                    . ' WHERE message_uid = ? AND sync_devid = ? AND sync_user = ?'
                    . ' AND sync_folderid = ? AND ('
                    . 'sync_read IS NOT NULL OR sync_flagged IS NOT NULL'
                    . ' OR sync_category IS NOT NULL)';
                $params = [
                    $uid,
                    $this->_deviceInfo->id,
                    $this->_deviceInfo->user,
                    $this->_collection['serverid'],
                ];
                if ($synckey !== null) {
                    $sql .= ' AND sync_key = ?';
                    $params[] = $synckey;
                }
                try {
                    return (bool) $this->_db->selectValue($sql, $params);
                } catch (Horde_Db_Exception $e) {
                    $this->_rollbackDbOnFailure();
                    throw new Horde_ActiveSync_Exception($e);
                }
            case Horde_ActiveSync::CHANGE_TYPE_DRAFT:
                $column = 'sync_draft';
                break;
            case Horde_ActiveSync::CHANGE_TYPE_CHANGE:
                $column = 'sync_changed';
                break;
            default:
                return false;
        }
        $sql = 'SELECT COUNT(*) FROM ' . $this->_syncMailMapTable
            . ' WHERE message_uid = ? AND sync_devid = ? AND sync_user = ?'
            . ' AND sync_folderid = ? AND ' . $column . ' IS NOT NULL'
            . ' AND ' . $column . ' = ?';
        $params = [
            $uid,
            $this->_deviceInfo->id,
            $this->_deviceInfo->user,
            $this->_collection['serverid'],
            true,
        ];
        if ($synckey !== null) {
            $sql .= ' AND sync_key = ?';
            $params[] = $synckey;
        }
        try {
            return (bool) $this->_db->selectValue($sql, $params);
        } catch (Horde_Db_Exception $e) {
            $this->_rollbackDbOnFailure();
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Whether $uid is a valid mailmap message_uid (IMAP integer).
     *
     * @param mixed $uid  Candidate server id.
     *
     * @return boolean
     */
    protected function _isMailMapMessageUid($uid)
    {
        if (is_int($uid)) {
            return $uid >= 0;
        }

        return is_string($uid) && $uid !== '' && ctype_digit($uid);
    }

    /**
     * Roll back an open DB transaction after a failed query so PostgreSQL
     * does not leave the connection in SQLSTATE 25P02 (aborted txn).
     */
    protected function _rollbackDbOnFailure()
    {
        if (!$this->_db->transactionStarted()) {
            return;
        }
        try {
            $this->_db->rollbackDbTransaction();
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
        }
    }

    /**
     * @since 3.0.3
     */
    public function getAppliedMailMove($oldUid, $synckey)
    {
        if (empty($this->_collection['serverid'])) {
            return null;
        }
        $clientid = self::mailMoveClientId(
            $this->_collection['serverid'],
            $oldUid
        );
        $sql = 'SELECT message_uid FROM ' . $this->_syncMapTable
            . ' WHERE sync_clientid = ? AND sync_key = ? AND sync_user = ?'
            . ' AND sync_devid = ?';
        try {
            $uid = $this->_db->selectValue(
                $sql,
                [
                    $clientid,
                    $synckey,
                    $this->_deviceInfo->user,
                    $this->_deviceInfo->id,
                ]
            );
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
        if ($uid === null || $uid === false) {
            return null;
        }

        return $uid;
    }

    /**
     * @since 3.0.3
     */
    public function recordAppliedMailMove($oldUid, $newUid, $synckey, $dstFolderId)
    {
        if (empty($this->_collection['serverid'])) {
            return;
        }
        $this->_insertMapClientIdRow(
            self::mailMoveClientId($this->_collection['serverid'], $oldUid),
            $newUid,
            $dstFolderId,
            $synckey,
            time()
        );
    }

    /**
     * Insert a sync_map row keyed by sync_clientid.
     *
     * @param string $clientid
     * @param string|integer $messageUid
     * @param string $folderId
     * @param string $synckey
     * @param integer $modtime
     *
     * @throws Horde_ActiveSync_Exception
     */
    protected function _insertMapClientIdRow(
        $clientid,
        $messageUid,
        $folderId,
        $synckey,
        $modtime
    ) {
        $sql = 'INSERT INTO ' . $this->_syncMapTable
            . ' (message_uid, sync_modtime, sync_key, sync_devid,'
            . ' sync_folderid, sync_user, sync_clientid, sync_deleted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
        try {
            $this->_db->insert($sql, [
                (string) $messageUid,
                $modtime,
                $synckey,
                $this->_deviceInfo->id,
                $folderId,
                $this->_deviceInfo->user,
                $clientid,
                false,
            ]);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }
    /**
     * Return the sync cache.
     *
     * @param string $devid  The device id.
     * @param string $user   The user id.
     * @param array $fields  An array of fields to return. Default is to return
     *                       the full cache.  @since 2.9.0
     *
     * @return array  The current sync cache for the user/device combination.
     * @throws Horde_ActiveSync_Exception
     */
    public function getSyncCache($devid, $user, ?array $fields = null)
    {
        $sql = 'SELECT cache_data FROM ' . $this->_syncCacheTable
            . ' WHERE cache_devid = ? AND cache_user = ?';
        try {
            $data = $this->_db->selectValue($sql, [$devid, $user]);
            $columns = $this->_columns($this->_syncCacheTable);
            $data = $columns['cache_data']->binaryToString($data);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
        if (!$data = $this->_unserializeState($data)) {
            $data = [
                'confirmed_synckeys' => [],
                'lasthbsyncstarted' => false,
                'lastsyncendnormal' => false,
                'timestamp' => false,
                'wait' => false,
                'hbinterval' => false,
                'folders' => [],
                'foldermap' => [],
                'hierarchy' => false,
                'collections' => [],
                'pingheartbeat' => false,
                'synckeycounter' => []];
        }
        if (!is_null($fields)) {
            $data = array_intersect_key($data, array_flip($fields));
        }

        return $data;
    }

    /**
     * Save the provided sync_cache.
     *
     * @param array $cache   The cache to save.
     * @param string $devid  The device id.
     * @param string $user   The user id.
     * @param array $dirty   An array of dirty properties. @since 2.9.0
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function saveSyncCache(array $cache, $devid, $user, array $dirty = [])
    {
        $cache['timestamp'] = strval($cache['timestamp']);

        // Load the currently stored cache. Also tells us whether a row
        // exists at all (replaces the former SELECT count(*)).
        $sql = 'SELECT cache_data FROM ' . $this->_syncCacheTable
            . ' WHERE cache_devid = ? AND cache_user = ?';
        try {
            $stored_raw = $this->_db->selectValue($sql, [$devid, $user]);
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }

        if (!$stored_raw) {
            // No existing row; persist the full cache.
            $this->_logger->meta(
                sprintf(
                    'STATE: Adding new SYNC_CACHE entry for user %s and device %s.',
                    $user,
                    $devid
                )
            );
            $sql = 'INSERT INTO ' . $this->_syncCacheTable
                . ' (cache_data, cache_devid, cache_user) VALUES (?, ?, ?)';
            try {
                $this->_db->insert(
                    $sql,
                    [serialize($cache), $devid, $user]
                );
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }
            return;
        }

        if (empty($dirty)) {
            // Nothing changed; avoid the write completely.
            $this->_logger->meta(
                sprintf(
                    'STATE: No dirty SYNC_CACHE fields for user %s and device %s, skipping save.',
                    $user,
                    $devid
                )
            );
            return;
        }

        // Merge only the dirty properties into the stored data so parallel
        // requests do not clobber each other's changes. Mirrors the
        // field-level updates of the Mongo backend. A corrupt stored blob
        // falls back to a full replace with the in-memory cache.
        $columns = $this->_columns($this->_syncCacheTable);
        $stored = $this->_unserializeState(
            $columns['cache_data']->binaryToString($stored_raw)
        );
        $data = is_array($stored)
            ? $this->_mergeDirtySyncCache($stored, $cache, $dirty)
            : $cache;

        $this->_logger->meta(
            sprintf(
                'STATE: Updating SYNC_CACHE fields [%s] for user %s and device %s.',
                implode(',', array_keys($dirty)),
                $user,
                $devid
            )
        );
        $sql = 'UPDATE ' . $this->_syncCacheTable
            . ' SET cache_data = ? WHERE cache_devid = ? AND cache_user = ?';
        try {
            $this->_db->update(
                $sql,
                [serialize($data), $devid, $user]
            );
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Merge the dirty properties of an in-memory sync cache into the stored
     * sync cache data.
     *
     * The 'collections' property supports per-collection granularity: when
     * its dirty entry is an array, only the listed collection ids are
     * replaced (or removed when no longer present in the in-memory cache).
     * A dirty entry of true replaces the whole property, as for any other
     * property.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @param array $stored  The currently stored sync cache data.
     * @param array $cache   The in-memory sync cache data being saved.
     * @param array $dirty   The dirty property map.
     *
     * @return array  The merged sync cache data.
     */
    protected function _mergeDirtySyncCache(array $stored, array $cache, array $dirty)
    {
        foreach ($dirty as $property => $value) {
            if ($property == 'collections' && is_array($value)) {
                if (!isset($stored['collections']) || !is_array($stored['collections'])) {
                    $stored['collections'] = [];
                }
                foreach (array_keys($value) as $id) {
                    if (isset($cache['collections'][$id])) {
                        $stored['collections'][$id] = $cache['collections'][$id];
                    } else {
                        // Collection was removed from the cache.
                        unset($stored['collections'][$id]);
                    }
                }
                continue;
            }
            if (array_key_exists($property, $cache)) {
                $stored[$property] = $cache[$property];
            } else {
                unset($stored[$property]);
            }
        }

        return $stored;
    }

    /**
     * Delete a complete sync cache
     *
     * @param string $devid  The device id
     * @param string $user   The user name.
     *
     * @throws Horde_ActiveSync_Exception
     */
    public function deleteSyncCache($devid, $user = null)
    {
        $this->_logger->meta(
            sprintf(
                'Horde_ActiveSync_State_Sql::deleteSyncCache(%s, %s)',
                $devid,
                $user
            )
        );

        $sql = 'DELETE FROM ' . $this->_syncCacheTable . ' WHERE ';

        $params = [];
        if (!empty($devid)) {
            $sql .= 'cache_devid = ? ';
            $params[] = $devid;
        }
        if (!empty($user)) {
            $sql .= (!empty($devid) ? 'AND ' : '') . 'cache_user = ?';
            $params[] = $user;
        }
        try {
            $this->_db->delete($sql, $params);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Return an array of timestamps from the map table for the last
     * client-initiated change for the provided uid. Used to avoid mirroring back
     * changes to the client that it sent to the server.
     *
     * @param array $changes  The changes array, each entry a hash containing
     *                        'id' and 'type' keys.
     *
     * @return array  An array of UID -> timestamp of the last client-initiated
     *                change for the specified UIDs, or null if none found.
     */
    protected function _getPIMChangeTS(array $changes)
    {
        // Initial sync.
        // @TODO implement a changes object that encapsulates
        // this knowledge.
        if (count($changes) > 0 && !is_array($changes[0])) {
            return null;
        }

        $sql = 'SELECT message_uid, MAX(sync_modtime) FROM ' . $this->_syncMapTable
            . ' WHERE sync_devid = ? AND sync_user = ? AND sync_folderid = ? AND sync_key IN (?, ?) ';

        // Get the allowed synckeys to include.
        $uuid = self::getSyncKeyUid($this->_syncKey);
        $cnt = self::getSyncKeyCounter($this->_syncKey);
        $values = [$this->_deviceInfo->id,
            $this->_deviceInfo->user,
            $this->_collection['serverid'],
        ];
        foreach ([$this->_syncKey, $uuid . ($cnt - 1)] as $v) {
            $values[] = $v;
        }

        $conditions = [];
        foreach ($changes as $change) {
            $d = $change['type'] == Horde_ActiveSync::CHANGE_TYPE_DELETE;
            $conditions[] = '(message_uid = ?' . ($d ? ' AND sync_deleted = ?) ' : ') ');
            $values[] = $change['id'];
            if ($d) {
                $values[] = $d;
            }
        }

        $sql .= 'AND (' . implode('OR ', $conditions) . ') GROUP BY message_uid';
        try {
            return $this->_db->selectAssoc($sql, $values);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Check for the existence of ANY entries in the map table for this device
     * and user.
     *
     * An extra database query for each sync, but the payoff is that we avoid
     * having to stat every message change we send to the client if there are no
     * client generated changes for this sync period.
     *
     * @return boolean
     * @throws Horde_ActiveSync_Exception
     */
    protected function _havePIMChanges()
    {
        // No benefit from making this extra query for email collections.
        if ($this->_collection['class'] == Horde_ActiveSync::CLASS_EMAIL) {
            return true;
        }
        $sql = 'SELECT COUNT(*) FROM ' . $this->_syncMapTable
            . ' WHERE sync_devid = ? AND sync_user = ? AND sync_folderid = ?';
        try {
            return (bool) $this->_db->selectValue(
                $sql,
                [$this->_deviceInfo->id, $this->_deviceInfo->user, $this->_collection['serverid']]
            );
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Return all available mailMap changes for the current folder.
     *
     * @param  array  $changes  The changes array
     *
     * @return array  An array of hashes, each in the form of
     *   {uid} => array(
     *     Horde_ActiveSync::CHANGE_TYPE_FLAGS => true|false,
     *     Horde_ActiveSync::CHANGE_TYPE_DELETE => true|false,
     *     Horde_ActiveSync::CHANGE_TYPE_DRAFT  => true|false,
     *   )
     */
    protected function _getMailMapChanges(array $changes)
    {
        $sql = 'SELECT message_uid, sync_read, sync_flagged, sync_deleted,'
            . 'sync_changed, sync_category, sync_draft FROM '
            . $this->_syncMailMapTable
            . ' WHERE sync_folderid = ? AND sync_devid = ?'
            . ' AND sync_user = ? AND message_uid IN '
            . '(' . implode(',', array_fill(0, count($changes), '?')) . ')';

        $ids = [];
        foreach ($changes as $change) {
            $ids[] = $change['id'];
        }

        $values = array_merge(
            [$this->_collection['serverid'],
                $this->_deviceInfo->id,
                $this->_deviceInfo->user],
            $ids
        );

        try {
            $rows = $this->_db->select($sql, $values);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }
        $results = [];
        foreach ($rows as $row) {
            foreach ($changes as $change) {
                if ($change['id'] == $row['message_uid']) {
                    switch ($change['type']) {
                        case Horde_ActiveSync::CHANGE_TYPE_FLAGS:
                            $results[$row['message_uid']][$change['type']]
                                = (!is_null($row['sync_read']) && $row['sync_read'] == $change['flags']['read'])
                                || (!is_null($row['sync_flagged']) && $row['sync_flagged'] == $change['flags']['flagged'])
                                || (!is_null($row['sync_category']) && !empty($change['categories']) && $row['sync_category'] == md5(implode('', $change['categories'])));
                            continue 3;
                        case Horde_ActiveSync::CHANGE_TYPE_DELETE:
                            $results[$row['message_uid']][$change['type']]
                                = !is_null($row['sync_deleted']) && $row['sync_deleted'] == true;
                            continue 3;
                        case Horde_ActiveSync::CHANGE_TYPE_CHANGE:
                            $results[$row['message_uid']][$change['type']]
                                = !is_null($row['sync_changed']) && $row['sync_changed'] == true;
                            continue 3;
                        case Horde_ActiveSync::CHANGE_TYPE_DRAFT:
                            $results[$row['message_uid']][$change['type']]
                                = !is_null($row['sync_draft']) && $row['sync_draft'] == true;
                            continue 3;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Check for the (rare) possibility of a synckey collision between
     * collections.
     *
     * @param string $guid The GUID portion of the synckey to check.
     *
     * @return boolean  true if there was a collision.
     */
    protected function _checkCollision($guid)
    {
        $sql = 'SELECT COUNT(sync_key) FROM ' . $this->_syncStateTable
            . ' WHERE sync_devid = ? AND sync_folderid != ? AND sync_key LIKE ?';
        $values = [$this->_deviceInfo->id, $this->_collection['id'], '{' . $guid . '}%'];

        try {
            return (bool) $this->_db->selectValue($sql, $values);
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }
    }

    /**
     * Garbage collector - clean up from previous sync requests.
     *
     * @param string $syncKey  The sync key
     *
     * @throws Horde_ActiveSync_Exception
     */
    protected function _gc($syncKey)
    {
        if (!preg_match('/^\{([0-9A-Za-z-]+)\}([0-9]+)$/', $syncKey, $matches)) {
            return;
        }
        $guid = $matches[1];
        $n = $matches[2];

        // Clean up all but the last 2 syncs for any given sync series, this
        // ensures that we can still respond to SYNC requests for the previous
        // key if the client never received the new key in a SYNC response.
        $sql = 'SELECT sync_key FROM ' . $this->_syncStateTable
            . ' WHERE sync_devid = ? AND sync_folderid = ? AND sync_user = ?';
        $values = [
            $this->_deviceInfo->id,
            !empty($this->_collection['id'])
                ? $this->_collection['id']
                : Horde_ActiveSync::CHANGE_TYPE_FOLDERSYNC,
            $this->_deviceInfo->user];

        try {
            $results = $this->_db->select($sql, $values);
        } catch (Horde_Db_Exception $e) {
            $this->_logger->err($e->getMessage());
            throw new Horde_ActiveSync_Exception($e);
        }
        $remove = [];
        $guids = [$guid];
        foreach ($results as $oldkey) {
            if (preg_match('/^\{([0-9A-Za-z-]+)\}([0-9]+)$/', $oldkey['sync_key'], $matches)) {
                if ($matches[1] == $guid && $matches[2] < ($n - 1)) {
                    $remove[] = $oldkey['sync_key'];
                }
            } else {
                /* stale key from previous key series */
                $remove[] = $oldkey['sync_key'];
                $guids[] = $matches[1];
            }
        }
        if (count($remove)) {
            $sql = 'DELETE FROM ' . $this->_syncStateTable . ' WHERE sync_key IN ('
                . str_repeat('?,', count($remove) - 1) . '?)';

            try {
                $this->_db->delete($sql, $remove);
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }
        }

        // Also clean up the map table since this data is only needed for one
        // SYNC cycle. Keep the same number of old keys for the same reasons as
        // above.
        foreach ([$this->_syncMapTable, $this->_syncMailMapTable] as $table) {
            $remove = [];
            $sql = 'SELECT DISTINCT sync_key FROM ' . $table
                . ' WHERE sync_devid = ? AND sync_user = ?';

            try {
                $maps = $this->_db->selectValues(
                    $sql,
                    [$this->_deviceInfo->id, $this->_deviceInfo->user]
                );
            } catch (Horde_Db_Exception $e) {
                $this->_logger->err($e->getMessage());
                throw new Horde_ActiveSync_Exception($e);
            }
            foreach ($maps as $key) {
                if (preg_match('/^\{([0-9A-Za-z-]+)\}([0-9]+)$/', $key, $matches)) {
                    if ($matches[1] == $guid && $matches[2] < $n) {
                        $remove[] = $key;
                    }
                }
            }
            if (count($remove)) {
                $sql = 'DELETE FROM ' . $table . ' WHERE sync_key IN ('
                    . str_repeat('?,', count($remove) - 1) . '?)';

                try {
                    $this->_db->delete($sql, $remove);
                } catch (Horde_Db_Exception $e) {
                    $this->_logger->err($e->getMessage());
                    throw new Horde_ActiveSync_Exception($e);
                }
            }
        }
    }

    /**
     * Reset the sync state for this device, for the specified collection.
     *
     * @param string $id  The collection to reset.
     *
     * @return void
     * @throws Horde_ActiveSync_Exception
     */
    protected function _resetDeviceState($id)
    {
        $this->_logger->meta(
            sprintf(
                'STATE: Resetting device state for device: %s, user: %s, and collection: %s.',
                $this->_deviceInfo->id,
                $this->_deviceInfo->user,
                $id
            )
        );
        $state_query = 'DELETE FROM ' . $this->_syncStateTable . ' WHERE sync_devid = ? AND sync_folderid = ? AND sync_user = ?';
        $map_query = 'DELETE FROM ' . $this->_syncMapTable . ' WHERE sync_devid = ? AND sync_folderid = ? AND sync_user = ?';
        $mailmap_query = 'DELETE FROM ' . $this->_syncMailMapTable . ' WHERE sync_devid = ? AND sync_folderid = ? AND sync_user = ?';
        try {
            $this->_db->delete($state_query, [$this->_deviceInfo->id, $id, $this->_deviceInfo->user]);
            $this->_db->delete($map_query, [$this->_deviceInfo->id, $id, $this->_deviceInfo->user]);
            $this->_db->delete($mailmap_query, [$this->_deviceInfo->id, $id, $this->_deviceInfo->user]);
        } catch (Horde_Db_Exception $e) {
            throw new Horde_ActiveSync_Exception($e);
        }

        // Remove the collection data from the synccache as well.
        $cache = new Horde_ActiveSync_SyncCache($this, $this->_deviceInfo->id, $this->_deviceInfo->user, $this->_logger);
        if ($id != Horde_ActiveSync::REQUEST_TYPE_FOLDERSYNC) {
            $cache->removeCollection($id, false);
        } else {
            // Do not clearFolders() here. Clearing and saving an empty folders
            // map opens a race where concurrent SYNC/PING see FolderGone for
            // every collection until this FolderSync finishes rebuilding.
            // Hierarchy diff uses State::_folder (reset separately); SyncCache
            // folders + foldermap stay available and are reconciled to the live
            // set at the end of FolderSync (synckey=0).
            //
            // Do not clearCollections() either. FolderSync synckey=0 rebuilds
            // the hierarchy only: the item sync state of the collections is
            // left in storage and folder UIDs stay the same, so the client
            // keeps using its collection synckeys. Dropping them from the
            // SyncCache made an explicit PING silently ignore every folder
            // until the client happened to SYNC it again. Collections whose
            // folder is gone are removed when the hierarchy is reconciled.
            //
            // @author Torben Dannhauer <torben@dannhauer.de>
            $this->_logger->notice('STATE: Resetting foldersync hierarchy key in synccache (keeping folders, foldermap and collections).');
            $cache->ensureFolderMap();
            $cache->hierarchy = '0';
        }
        $cache->save();
        $this->resetFolderUidMap();
    }

    /**
     * Close the underlying backend storage connection.
     * To be used during PING or looping SYNC operations.
     */
    public function disconnect()
    {
        $this->_db->disconnect();
    }

    /**
     * (Re)open backend storage connection.
     */
    public function connect()
    {
        $this->_db->connect();
    }

}
