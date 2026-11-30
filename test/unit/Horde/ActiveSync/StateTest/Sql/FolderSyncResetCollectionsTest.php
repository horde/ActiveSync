<?php

/**
 * FolderSync synckey=0 keeps the collection synckeys in the SyncCache.
 *
 * A full hierarchy resync rebuilds the folder list only. The item sync state
 * of the collections stays in storage and the folder UIDs do not change, so
 * the client keeps using its collection synckeys. Dropping them from the
 * SyncCache made explicit PING requests ignore every folder until the client
 * issued a SYNC for it again.
 *
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (GPL). If you
 * did not receive this file, see http://www.horde.org/licenses/gpl.
 *
 * @author Torben Dannhauer <torben@dannhauer.de>
 * @category Horde
 * @copyright 2026 The Horde Project
 * @license http://www.horde.org/licenses/gpl GPLv2
 * @package ActiveSync
 * @subpackage UnitTests
 */

namespace Horde\ActiveSync\StateTest\Sql;

use Horde\ActiveSync\Test\Helpers\DbHelper;
use Horde_ActiveSync;
use Horde_ActiveSync_Collections;
use Horde_ActiveSync_Exception_StateGone;
use Horde_ActiveSync_Log_Logger;
use Horde_ActiveSync_Message_Folder;
use Horde_ActiveSync_State_Sql;
use Horde_ActiveSync_SyncCache;
use Horde_Db_Adapter_Pdo_Sqlite;
use Horde_Log_Handler_Null;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

#[CoversNothing]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class FolderSyncResetCollectionsTest extends TestCase
{
    private const DEVICE = 'device';
    private const USER = 'alice@example.com';

    private const CONTACTS_UID = 'C0000c0de';
    private const CONTACTS_BACKEND = 'Contacts:addressbook1';
    private const INBOX_UID = 'F0000beef';
    private const INBOX_BACKEND = 'INBOX';

    private const SYNCKEY = '{11111111-2222-3333-4444-555500000000}5';
    private const SYNCKEY_NEW_SERIES = '{99999999-2222-3333-4444-555500000000}1';
    private const HIERARCHY_KEY = '{aaaaaaaa-2222-3333-4444-555500000000}1';
    private const HIERARCHY_KEY_REBUILT = '{bbbbbbbb-2222-3333-4444-555500000000}1';

    /**
     * @var Horde_Db_Adapter_Pdo_Sqlite
     */
    private $_db;

    /**
     * The reset at the start of FolderSync synckey=0 invalidates the
     * hierarchy key only. The collection keeps its synckey, PING flag and
     * options, and an explicit PING can load its state.
     */
    public function testHierarchyResetKeepsCollectionSyncKey()
    {
        $state = $this->_bootSyncedDevice();

        $collections = $this->_collections($state);
        $collections->initHierarchySync('0');

        $this->assertFalse($collections->haveHierarchy());

        $cache = $this->_cache($state);
        $cached = $cache->getCollections(false);
        $this->assertSame(self::SYNCKEY, $cached[self::CONTACTS_UID]['lastsynckey']);
        $this->assertSame(2, $cached[self::CONTACTS_UID]['filtertype']);
        $this->assertSame(25, $cached[self::CONTACTS_UID]['windowsize']);
        $this->assertTrue($cache->collectionIsPingable(self::CONTACTS_UID));

        // Explicit PING folder entry: the key is found and its state loads.
        $ping = $this->_collections($state);
        $ping->addCollection(['id' => self::CONTACTS_UID, 'class' => Horde_ActiveSync::CLASS_CONTACTS], true);
        $loaded = $this->_loadedCollections($ping);
        $this->assertSame(self::SYNCKEY, $loaded[self::CONTACTS_UID]['synckey']);
        $ping->initCollectionState($loaded[self::CONTACTS_UID], true, true);
    }

    /**
     * A complete FolderSync synckey=0 that lists the folder again leaves the
     * collection as it was.
     */
    public function testCompleteFolderSyncKeepsCollectionOfLiveFolder()
    {
        $state = $this->_bootSyncedDevice();

        $this->_folderSyncKeyZero($state, [
            self::CONTACTS_UID => [self::CONTACTS_BACKEND, Horde_ActiveSync::FOLDER_TYPE_USER_CONTACT],
            self::INBOX_UID => [self::INBOX_BACKEND, Horde_ActiveSync::FOLDER_TYPE_INBOX],
        ]);

        $collections = $this->_collections($state);
        $this->assertTrue($collections->haveHierarchy());

        $cache = $this->_cache($state);
        $cached = $cache->getCollections();
        $this->assertSame([self::CONTACTS_UID], array_keys($cached));
        $this->assertSame(self::SYNCKEY, $cached[self::CONTACTS_UID]['lastsynckey']);
        $this->assertSame(self::CONTACTS_BACKEND, $cached[self::CONTACTS_UID]['serverid']);
        $this->assertTrue($cache->collectionIsPingable(self::CONTACTS_UID));

        $collections->addCollection(['id' => self::CONTACTS_UID, 'class' => Horde_ActiveSync::CLASS_CONTACTS], true);
        $loaded = $this->_loadedCollections($collections);
        $this->assertSame(self::SYNCKEY, $loaded[self::CONTACTS_UID]['synckey']);
    }

    /**
     * A folder that is no longer part of the hierarchy loses its collection
     * when the hierarchy is reconciled.
     */
    public function testCompleteFolderSyncDropsCollectionOfRemovedFolder()
    {
        $state = $this->_bootSyncedDevice();

        $this->_folderSyncKeyZero($state, [
            self::INBOX_UID => [self::INBOX_BACKEND, Horde_ActiveSync::FOLDER_TYPE_INBOX],
        ]);

        $cache = $this->_cache($state);
        $this->assertSame([], $cache->getCollections(false));
        $this->assertFalse($cache->getFolder(self::CONTACTS_UID));
        $this->assertSame([self::INBOX_BACKEND => self::INBOX_UID], $cache->getFolderMap());

        $this->expectException(Horde_ActiveSync_Exception_StateGone::class);
        $this->_collections($state)->addCollection(
            ['id' => self::CONTACTS_UID, 'class' => Horde_ActiveSync::CLASS_CONTACTS],
            true
        );
    }

    /**
     * A collection that has a synckey but neither a folders[] entry nor a
     * foldermap mapping must not survive the rebuild either.
     */
    public function testCompleteFolderSyncDropsCollectionWithoutFolderEntry()
    {
        $state = $this->_bootSyncedDevice();

        $cache = $this->_cache($state);
        $cache->folders = [
            self::INBOX_UID => [
                'class' => Horde_ActiveSync::CLASS_EMAIL,
                'serverid' => self::INBOX_BACKEND,
                'type' => Horde_ActiveSync::FOLDER_TYPE_INBOX,
            ],
        ];
        $cache->foldermap = [self::INBOX_BACKEND => self::INBOX_UID];
        $cache->save();
        $this->assertArrayHasKey(self::CONTACTS_UID, $this->_cache($state)->getCollections());

        $this->_folderSyncKeyZero($state, [
            self::INBOX_UID => [self::INBOX_BACKEND, Horde_ActiveSync::FOLDER_TYPE_INBOX],
        ]);

        $this->assertSame([], $this->_cache($state)->getCollections(false));
    }

    /**
     * A client that set the account up again restarts the collection with
     * synckey 0. That replaces the key kept across the hierarchy rebuild.
     */
    public function testInitialSyncAfterFolderSyncReplacesKeptSyncKey()
    {
        $state = $this->_bootSyncedDevice();

        $this->_folderSyncKeyZero($state, [
            self::CONTACTS_UID => [self::CONTACTS_BACKEND, Horde_ActiveSync::FOLDER_TYPE_USER_CONTACT],
            self::INBOX_UID => [self::INBOX_BACKEND, Horde_ActiveSync::FOLDER_TYPE_INBOX],
        ]);

        $collection = $this->_contactsCollection();
        $state->loadState($collection, '0', Horde_ActiveSync::REQUEST_TYPE_SYNC, self::CONTACTS_UID);
        $this->assertSame(0, $this->_countStateRows(self::SYNCKEY));
        $this->_setProperty($state, '_thisSyncStamp', 200);
        $state->setNewSyncKey(self::SYNCKEY_NEW_SERIES);
        $state->save();

        $sync = $this->_collections($state);
        $sync->updateCollection(
            $collection + ['newsynckey' => self::SYNCKEY_NEW_SERIES],
            ['newsynckey' => true]
        );
        $sync->save();

        $ping = $this->_collections($state);
        $ping->addCollection(['id' => self::CONTACTS_UID, 'class' => Horde_ActiveSync::CLASS_CONTACTS], true);
        $loaded = $this->_loadedCollections($ping);
        $this->assertSame(self::SYNCKEY_NEW_SERIES, $loaded[self::CONTACTS_UID]['synckey']);
        $ping->initCollectionState($loaded[self::CONTACTS_UID], true, true);
    }

    /**
     * A device with a completed FolderSync, one synced contacts collection
     * (stored item state for self::SYNCKEY) that is part of the PING set,
     * and an inbox that was never synced.
     *
     * @return Horde_ActiveSync_State_Sql
     */
    protected function _bootSyncedDevice()
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('PDO SQLite extension is not loaded');
        }

        $this->_db = DbHelper::createSqliteDb([
            'migrations' => [[
                'migrationsPath' => dirname(__DIR__, 6) . '/migration/Horde/ActiveSync',
                'schemaTableName' => 'horde_activesync_schema_info',
            ]],
        ]);

        $state = new Horde_ActiveSync_State_Sql(['db' => $this->_db]);
        $this->_setProperty($state, '_logger', $this->_logger());
        $this->_setProperty($state, '_deviceInfo', $this->_device());

        $cache = $this->_cache($state);
        $cache->folders = [
            self::CONTACTS_UID => [
                'class' => Horde_ActiveSync::CLASS_CONTACTS,
                'serverid' => self::CONTACTS_BACKEND,
                'type' => Horde_ActiveSync::FOLDER_TYPE_USER_CONTACT,
            ],
            self::INBOX_UID => [
                'class' => Horde_ActiveSync::CLASS_EMAIL,
                'serverid' => self::INBOX_BACKEND,
                'type' => Horde_ActiveSync::FOLDER_TYPE_INBOX,
            ],
        ];
        $cache->foldermap = [
            self::CONTACTS_BACKEND => self::CONTACTS_UID,
            self::INBOX_BACKEND => self::INBOX_UID,
        ];
        $cache->hierarchy = self::HIERARCHY_KEY;
        $cache->save();

        $collection = $this->_contactsCollection();
        $state->loadState($collection, '0', Horde_ActiveSync::REQUEST_TYPE_SYNC, self::CONTACTS_UID);
        $this->_setProperty($state, '_thisSyncStamp', 100);
        $state->setNewSyncKey(self::SYNCKEY);
        $state->save();
        $this->assertSame(1, $this->_countStateRows(self::SYNCKEY));

        $cache = $this->_cache($state);
        $cache->updateCollection($collection + [
            'synckey' => self::SYNCKEY,
            'filtertype' => 2,
            'windowsize' => 25,
        ]);
        $cache->setPingableCollection(self::CONTACTS_UID);
        $cache->save();

        return $state;
    }

    /**
     * Run the cache and state operations of a FolderSync request with
     * synckey 0, in the order of Horde_ActiveSync_Request_FolderSync.
     *
     * @param Horde_ActiveSync_State_Sql $state  The state driver.
     * @param array $live  The folders the backend reports: EAS uid =>
     *                     [backend id, folder type].
     */
    protected function _folderSyncKeyZero(Horde_ActiveSync_State_Sql $state, array $live)
    {
        $collections = $this->_collections($state);
        $seen = $collections->initHierarchySync('0');
        $this->assertSame([], $seen);

        foreach ($live as $uid => [$backendId, $type]) {
            $folder = new Horde_ActiveSync_Message_Folder([
                'protocolversion' => Horde_ActiveSync::VERSION_SIXTEENONE,
            ]);
            $folder->serverid = $uid;
            $folder->_serverid = $backendId;
            $folder->parentid = '0';
            $folder->displayname = $backendId;
            $folder->type = $type;
            $seen[] = $uid;
            $collections->updateFolderinHierarchy($folder);
        }

        $collections->updateHierarchyKey(self::HIERARCHY_KEY_REBUILT);
        $collections->reconcileHierarchyFolders($seen);
        $collections->save();
    }

    protected function _contactsCollection()
    {
        return [
            'id' => self::CONTACTS_UID,
            'class' => Horde_ActiveSync::CLASS_CONTACTS,
            'serverid' => self::CONTACTS_BACKEND,
        ];
    }

    protected function _device()
    {
        return (object) [
            'id' => self::DEVICE,
            'user' => self::USER,
            'version' => Horde_ActiveSync::VERSION_SIXTEENONE,
        ];
    }

    protected function _logger()
    {
        return new Horde_ActiveSync_Log_Logger(new Horde_Log_Handler_Null());
    }

    protected function _cache(Horde_ActiveSync_State_Sql $state)
    {
        return new Horde_ActiveSync_SyncCache($state, self::DEVICE, self::USER, $this->_logger());
    }

    protected function _collections(Horde_ActiveSync_State_Sql $state)
    {
        $as = $this->createMock(Horde_ActiveSync::class);
        $as->logger = $this->_logger();
        $as->state = $state;
        $as->device = $this->_device();

        return new Horde_ActiveSync_Collections($this->_cache($state), $as);
    }

    protected function _loadedCollections(Horde_ActiveSync_Collections $collections)
    {
        $property = new ReflectionProperty(Horde_ActiveSync_Collections::class, '_collections');
        $property->setAccessible(true);

        return $property->getValue($collections);
    }

    protected function _countStateRows($synckey)
    {
        return (int) $this->_db->selectValue(
            'SELECT COUNT(*) FROM horde_activesync_state'
            . ' WHERE sync_devid = ? AND sync_user = ? AND sync_folderid = ? AND sync_key = ?',
            [self::DEVICE, self::USER, self::CONTACTS_UID, $synckey]
        );
    }

    protected function _setProperty($object, $name, $value)
    {
        $reflection = new ReflectionClass($object);
        while (!$reflection->hasProperty($name)) {
            $reflection = $reflection->getParentClass();
        }
        $property = $reflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($object, $value);
    }
}
