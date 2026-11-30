<?php

/**
 * Horde_ActiveSync_SyncCache::
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2010-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
/**
 * Horde_ActiveSync_SyncCache:: Wraps all functionality related to maintaining
 * the ActiveSync SyncCache.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2010-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 * @internal  Not intended for use outside of the Horde_ActiveSync library.
 *
 * The SyncCache maintains a number of "caches" - which are really more of a
 * shared memory store for keeping all relevant data from all running sync
 * requests up-to-date and available to other running requests:
 *
 * @property array    $folders             The folders cache: the list of
 *     current folders, keyed by their internal uid and containing 'class',
 *     'serverid' and 'type'.
 * @property array    $foldermap           Persistent backend-id → EAS-uid map.
 *     Survives clearFolders() / FolderSync synckey=0 so concurrent SYNC/PING
 *     never observe an empty UID map mid-rebuild. Pruned only when a folder
 *     is deleted or the hierarchy is reconciled to the live set.
 * @property integer  $hbinterval          The heartbeat interval (in seconds).
 * @property integer  $wait                The wait interval (in minutes).
 * @property integer  $pingheartbeat       The heartbeat used in PING requests.
 * @property string   $hierarchy           The hierarchy synckey.
 * @property array    $confirmed_synckeys  Array of synckeys being confirmed
 *     during a looping sync.
 * @property integer  $lastuntil           Timestamp representing the last
 *     planned looping sync end time.
 * @property integer  $lasthbsyncstarted   Timestamp of the start of the last
 *     looping sync.
 * @property integer  $lastsyncendnormal   Timestamp of the last looping sync
 *     that ended normally.
 */
class Horde_ActiveSync_SyncCache
{
    /**
     * The cache data.
     *
     * @var array
     */
    protected $_data = [];

    /**
     * The state driver
     *
     * @var Horde_ActiveSync_State_Base $state
     */
    protected $_state;

    /**
     * The username
     *
     * @var string
     */
    protected $_user;

    /**
     * The device id
     *
     * @var string
     */
    protected $_devid;

    /**
     * Logger
     *
     * @var Horde_Log_Logger
     */
    protected $_logger;

    /**
     * Track dirty properties.
     *
     * @var array
     */
    protected $_dirty = [];

    /**
     * Process id for logging.
     *
     * @var integer
     */
    protected $_procid;

    /**
     * Constructor
     *
     * @param Horde_ActiveSync_State_Base $state  The state driver
     * @param string $devid                       The device id
     * @param string $user                        The username
     * @param Horde_Log_Logger $logger            The logger object
     *
     * @return Horde_ActiveSync_SyncCache
     */
    public function __construct(
        Horde_ActiveSync_State_Base $state,
        $devid,
        $user,
        $logger = null
    ) {
        $this->_state = $state;
        $this->_devid = $devid;
        $this->_user = $user;
        $this->_logger = $logger;
        $this->loadCacheFromStorage();
        $this->_procid = getmypid();

        // @todo
        $this->_logger = empty($logger)
            ? new Horde_ActiveSync_Log_Logger(new Horde_Log_Handler_Null())
            : Horde_ActiveSync::_wrapLogger($logger);

        $this->_logger->meta('Creating new Horde_ActiveSync_SyncCache.');
        $this->ensureFolderMap();
    }

    public function __get($property)
    {
        // @todo. Fixme. This is here to allow the Collections object access
        // to be able to close/reopen the backend connection. For H6 refactor
        // things so we don't need to expose this protected property. State and
        // Storage will be uncoupled in that refactor anyway.
        if ($property == 'state') {
            return $this->_state;
        }

        if (!$this->_isValidProperty($property)) {
            throw new InvalidArgumentException($property . ' is not a valid property');
        }

        return !empty($this->_data[$property]) ? $this->_data[$property] : false;
    }

    public function __set($property, $value)
    {
        if (!$this->_isValidProperty($property)) {
            throw new InvalidArgumentException($property . ' is not a valid property');
        }
        $this->_data[$property] = $value;
        $this->_dirty[$property] = true;
    }

    public function __isset($property)
    {
        if (!$this->_isValidProperty($property)) {
            throw new InvalidArgumentException($property . ' is not a valid property');
        }
        return !empty($this->_data[$property]);
    }

    protected function _isValidProperty($property)
    {
        return in_array($property, [
            'hbinterval', 'wait', 'hierarchy', 'confirmed_synckeys', 'timestamp',
            'lasthbsyncstarted', 'lastsyncendnormal', 'folders', 'foldermap',
            'pingheartbeat']);
    }

    /**
     * Validate the cache. Compares the cache timestamp with the current cache
     * timestamp in the state backend. If the timestamps are different, some
     * other request has modified the cache, so it should be invalidated.
     *
     * @param boolean $hb_only  If true, only validate the hb timestamps. @since 2.4.0
     *
     * @return boolean
     */
    public function validateCache($hb_only = false)
    {
        $cache = $this->_state->getSyncCache(
            $this->_devid,
            $this->_user,
            ['lasthbsyncstarted', 'timestamp']
        );

        if ((!$hb_only && $cache['timestamp'] > $this->_data['timestamp'])
            || (!empty($cache['lasthbsyncstarted']) && $cache['lasthbsyncstarted'] > $this->_data['lasthbsyncstarted'])) {
            return false;
        }

        return true;
    }

    /**
     * Repopulate the cache data from storage.
     */
    public function loadCacheFromStorage()
    {
        $this->_data = $this->_state->getSyncCache($this->_devid, $this->_user);
        $this->_dirty = [];
    }

    /**
     * Perform some sanity checking on the various timestamps to ensure we
     * are in a valid state. Basically checks that we are not currently running
     * a looping sync and that the last looping sync ending normally.
     *
     * @return boolean
     * @deprecated  Not needed any longer. Remove in H6.
     */
    public function validateTimestamps()
    {
        if ((!empty($this->_data['lasthbsyncstarted']) && empty($this->_data['lastsyncendnormal']))
            || (!empty($this->_data['lasthbsyncstarted']) && !empty($this->_data['lastsyncendnormal'])
            && ($this->_data['lasthbsyncstarted'] > $this->_data['lastsyncendnormal']))) {

            return false;
        }

        return true;
    }

    /**
     * Update the cache timestamp to the current time.
     */
    public function updateTimestamp()
    {
        $this->timestamp = time();
    }

    /**
     * Return all the collections in the syncCache.
     *
     * @param boolean $requireKey  If true, only return collections with an
     *                             existing synckey in the cache. Otherwise
     *                             return all collections.
     *
     * @return array
     */
    public function getCollections($requireKey = true)
    {
        $collections = [];
        foreach ($this->_data['collections'] as $key => $collection) {
            if (!$requireKey || ($requireKey && !empty($collection['lastsynckey']))) {
                $collection['id'] = $key;
                $collections[$key] = $collection;
            }
        }

        return $collections;
    }

    /**
     * Return the count of available collections in the cache
     *
     * @param integer  The count.
     */
    public function countCollections()
    {
        if (empty($this->_data['collections'])) {
            return 0;
        }

        return count($this->_data['collections']);
    }

    /**
     * Remove all collection data.
     */
    public function clearCollections()
    {
        $this->_logger->meta('Clearing collections data from cache.');
        $this->_data['collections'] = [];
        $this->_dirty['collections'] = true;
    }

    /**
     * Check for the existance of a specific collection in the cache.
     *
     * @param stirng $collectionid  The collection id to search for.
     *
     * @return boolean
     */
    public function collectionExists($collectionid)
    {
        return !empty($this->_data['collections'][$collectionid]);
    }

    /**
     * Set a specific collection to be PINGable.
     *
     * @param string  $id  The collection id.
     */
    public function setPingableCollection($id)
    {
        if (empty($this->_data['collections'][$id])) {
            throw new InvalidArgumentException('Collection does not exist');
        }
        $this->_data['collections'][$id]['pingable'] = true;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Set a collection as non-PINGable.
     *
     * @param string $collectionid  The collection id.
     */
    public function removePingableCollection($id)
    {
        if (empty($this->_data['collections'][$id])) {
            $this->_logger->warn(
                sprintf(
                    'Collection %s was asked to be removed from PINGABLE but does not exist.',
                    $id
                )
            );
            return;
        }
        $this->_data['collections'][$id]['pingable'] = false;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Check if a specified collection is PINGable.
     *
     * @param string $id  The collection id.
     *
     * @return boolean
     */
    public function collectionIsPingable($id)
    {
        return !empty($this->_data['collections'][$id])
               && !empty($this->_data['collections'][$id]['pingable']);
    }

    /**
     * Set the ping change flag on a collection. Indicatates that the last
     * PING was terminated with a change in this collection.
     *
     * @param string $id  The collection id.
     * @throws InvalidArgumentException
     * @since 2.3.0
     */
    public function setPingChangeFlag($id)
    {
        if (empty($this->_data['collections'][$id])) {
            throw new InvalidArgumentException('Collection does not exist.');
        }

        $this->_data['collections'][$id]['pingchange'] = true;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Checks the status of the ping change flag. If true, the last PING request
     * detected a change in the specified collection.
     *
     * @param string $collectionid  The collection id to check.
     *
     * @return boolean
     * @since 2.3.0
     */
    public function hasPingChangeFlag($collectionid)
    {
        return !empty($this->_data['collections'][$collectionid]['pingchange']);
    }

    /**
     * Reset the specified collection's ping change flag.
     *
     * @param string  $id  The collectionid to reset.
     * @since 2.3.0
     */
    public function resetPingChangeFlag($id)
    {
        $this->_data['collections'][$id]['pingchange'] = false;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Record that the last SYNC response for a collection was windowed
     * (MOREAVAILABLE): the server still holds unsent changes for it.
     *
     * Refreshed on every windowed response, so an actively draining client
     * keeps the backlog timestamp fresh. Also resets the PING trigger
     * counter (@see incrementBacklogPingCount()).
     *
     * @param string $id  The collection id.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     */
    public function setBacklogFlag($id)
    {
        if (empty($this->_data['collections'][$id])) {
            $this->_logger->warn(
                sprintf(
                    'Collection %s was asked to set the backlog flag but does not exist.',
                    $id
                )
            );
            return;
        }
        $this->_data['collections'][$id]['backlog'] = time();
        $this->_data['collections'][$id]['backlogpings'] = 0;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Clear a collection's backlog flag: a SYNC completed without
     * MOREAVAILABLE, so no unsent changes remain server-side.
     *
     * @param string $id  The collection id.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     */
    public function resetBacklogFlag($id)
    {
        if (empty($this->_data['collections'][$id])
            || (empty($this->_data['collections'][$id]['backlog'])
                && empty($this->_data['collections'][$id]['backlogpings']))) {
            return;
        }
        unset(
            $this->_data['collections'][$id]['backlog'],
            $this->_data['collections'][$id]['backlogpings']
        );
        $this->_markCollectionsDirty($id);
    }

    /**
     * Does the collection have an undrained SYNC backlog that has not been
     * refreshed for at least $grace seconds (i.e. the client stopped its
     * windowed SYNC loop mid-drain)?
     *
     * @param string $id      The collection id.
     * @param integer $grace  Minimum age of the backlog flag in seconds.
     *
     * @return boolean
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     */
    public function hasStaleBacklog($id, $grace)
    {
        return !empty($this->_data['collections'][$id]['backlog'])
            && (time() - $this->_data['collections'][$id]['backlog']) >= $grace;
    }

    /**
     * Return the number of PING/looping-SYNC recovery triggers already fired
     * for the collection's current backlog flag.
     *
     * @param string $id  The collection id.
     *
     * @return integer
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     */
    public function getBacklogPingCount($id)
    {
        return (int) ($this->_data['collections'][$id]['backlogpings'] ?? 0);
    }

    /**
     * Count a backlog-triggered recovery notification for the collection.
     *
     * @param string $id  The collection id.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     */
    public function incrementBacklogPingCount($id)
    {
        if (empty($this->_data['collections'][$id])) {
            return;
        }
        $this->_data['collections'][$id]['backlogpings']
            = $this->getBacklogPingCount($id) + 1;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Refresh the cached collections from the state backend.
     *
     */
    public function refreshCollections()
    {
        $syncCache = $this->_state->getSyncCache(
            $this->_devid,
            $this->_user,
            ['collections']
        );
        $cache_collections = !is_array($syncCache['collections']) ? [] : $syncCache['collections'];
        foreach ($cache_collections as $id => $cache_collection) {
            if (!isset($cache_collection['lastsynckey'])) {
                continue;
            }
            $cache_collection['id'] = $id;
            $cache_collection['synckey'] = $cache_collection['lastsynckey'];
            $this->_data['collections'][$id] = $cache_collection;
            $this->_markCollectionsDirty($id);
        }
        $this->_logger->meta('SyncCache collections refreshed.');
    }

    /**
     * Save the synccache to storage.
     */
    public function save()
    {
        // Iterate over the collections and persist the last known synckey.
        foreach ($this->_data['collections'] as $id => &$collection) {
            if (!empty($collection['synckey'])) {
                $collection['lastsynckey'] = $collection['synckey'];
                unset($collection['synckey']);
                $this->_markCollectionsDirty($id);
            }
        }
        $this->timestamp = time();
        $this->_state->saveSyncCache(
            $this->_data,
            $this->_devid,
            $this->_user,
            $this->_dirty
        );

        $this->_dirty = [];
    }

    /**
     * Add a new collection to the cache
     *
     * @param array $collection  The collection array
     */
    public function addCollection(array $collection)
    {
        $this->_data['collections'][$collection['id']] = [
            'class' => $collection['class'],
            'windowsize' => $collection['windowsize'] ?? null,
            'deletesasmoves' => $collection['deletesasmoves'] ?? null,
            'filtertype' => $collection['filtertype'] ?? null,
            'truncation' => $collection['truncation'] ?? null,
            'rtftruncation' => $collection['rtftruncation'] ?? null,
            'mimesupport' => $collection['mimesupport'] ?? null,
            'mimetruncation' => $collection['mimetruncation'] ?? null,
            'conflict' => $collection['conflict'] ?? null,
            'bodyprefs' => $collection['bodyprefs'] ?? null,
            'serverid' => $collection['serverid'] ?? $collection['id'],
        ];
        $this->_markCollectionsDirty($collection['id']);
    }

    /**
     * Remove a collection from the cache.
     *
     * @param string $id      The collection id.
     * @param boolean $purge  If true, completely remove the collection entry
     *                        otherwise, just resets the synckey.
     */
    public function removeCollection($id, $purge = true)
    {
        if ($purge) {
            $this->_logger->meta(
                sprintf(
                    'Removing collection %s from SyncCache.',
                    $id
                )
            );
            unset($this->_data['collections'][$id]);
            $this->_dirty['collections'] = true;
        } elseif (!empty($this->_data['collections'][$id])) {
            $this->_data['collections'][$id]['synckey'] = '0';
            $this->_markCollectionsDirty($id);
        }
    }

    /**
     * Update the windowsize for the specified collection.
     *
     * @param string $id     The collection id.
     * @param integer $size  The updated windowsize.
     */
    public function updateWindowSize($id, $windowsize)
    {
        $this->_data['collections'][$id]['windowsize'] = $windowsize;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Update the filtertype for the specified collection.
     *
     * @param string $id           The collection id.
     * @param integer $filtertype  The updated filtertype.
     * @since 2.26.0
     */
    public function updateFiltertype($id, $filtertype)
    {
        $this->_data['collections'][$id]['filtertype'] = $filtertype;
        $this->_markCollectionsDirty($id);
    }

    /**
     * Clear all synckeys from the known collections.
     */
    public function clearCollectionKeys()
    {
        $this->_logger->meta('Clearing all collection synckeys from the cache.');
        foreach ($this->_data['collections'] as $id => &$c) {
            unset($c['synckey']);
        }
        $this->_dirty['collections'] = true;
    }

    /**
     * Add a confirmed synckey to the cache.
     *
     * @param string $key  The synckey to add.
     */
    public function addConfirmedKey($key)
    {
        $this->_data['confirmed_synckeys'][$key] = true;
        $this->_dirty['confirmed_synckeys'] = true;
    }

    /**
     * Remove a confirmed sycnkey from the cache
     *
     * @param string $key  The synckey to remove.
     */
    public function removeConfirmedKey($key)
    {
        unset($this->_data['confirmed_synckeys'][$key]);
        $this->_dirty['confirmed_synckeys'] = true;
    }

    /**
     * Update a collection in the cache.
     *
     * @param array $collection  The collection data to add/update.
     * @param array $options     Options:
     *  - newsynckey: (boolean) Set the new synckey in the collection.
     *             DEFAULT: false (Do not set the new synckey).
     *  - unsetChanges: (boolean) Unset the GETCHANGES flag in the collection.
     *             DEFAULT: false (Do not unset the GETCHANGES flag).
     *  - unsetPingChangeFlag: (boolean) Unset the PINGCHANGES flag in the collection.
     *             DEFUALT: false (Do not uset the PINGCHANGES flag).
     *             @since 2.3.0
     */
    public function updateCollection(array $collection, array $options = [])
    {
        $options = array_merge(
            ['newsynckey' => false, 'unsetChanges' => false, 'unsetPingChangeFlag' => false],
            $options
        );
        if (!empty($collection['id'])) {
            if ($options['newsynckey']) {
                $this->_data['collections'][$collection['id']]['synckey'] = $collection['newsynckey'];
                $this->_markCollectionsDirty($collection['id']);
            } elseif (isset($collection['synckey'])) {
                $this->_data['collections'][$collection['id']]['synckey'] = $collection['synckey'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['class'])) {
                $this->_data['collections'][$collection['id']]['class'] = $collection['class'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['windowsize'])) {
                $this->_data['collections'][$collection['id']]['windowsize'] = $collection['windowsize'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['deletesasmoves'])) {
                $this->_data['collections'][$collection['id']]['deletesasmoves'] = $collection['deletesasmoves'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['filtertype'])) {
                $this->_data['collections'][$collection['id']]['filtertype'] = $collection['filtertype'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['truncation'])) {
                $this->_data['collections'][$collection['id']]['truncation'] = $collection['truncation'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['rtftruncation'])) {
                $this->_data['collections'][$collection['id']]['rtftruncation'] = $collection['rtftruncation'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['mimesupport'])) {
                $this->_data['collections'][$collection['id']]['mimesupport'] = $collection['mimesupport'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['mimetruncation'])) {
                $this->_data['collections'][$collection['id']]['mimetruncation'] = $collection['mimetruncation'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['conflict'])) {
                $this->_data['collections'][$collection['id']]['conflict'] = $collection['conflict'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['bodyprefs'])) {
                $this->_data['collections'][$collection['id']]['bodyprefs'] = $collection['bodyprefs'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['bodypartprefs'])) {
                $this->_data['collections'][$collection['id']]['bodypartprefs'] = $collection['bodypartprefs'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['pingable'])) {
                $this->_data['collections'][$collection['id']]['pingable'] = $collection['pingable'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if (isset($collection['serverid'])) {
                $this->_data['collections'][$collection['id']]['serverid'] = $collection['serverid'];
                $this->_markCollectionsDirty($collection['id']);
            }
            if ($options['unsetChanges']) {
                unset($this->_data['collections'][$collection['id']]['getchanges']);
                $this->_markCollectionsDirty($collection['id']);
            }
            if ($options['unsetPingChangeFlag']) {
                unset($this->_data['collections'][$collection['id']]['pingchange']);
                $this->_markCollectionsDirty($collection['id']);
            }
        } else {
            $this->_logger->meta(
                sprintf(
                    'Collection without id found: %s',
                    serialize($collection)
                )
            );
        }
    }

    /**
     * Validate the collections from the cache and fill in any missing values
     * from the folder cache.
     *
     * @param array $collections  A reference to an array of collections.
     */
    public function validateCollectionsFromCache(&$collections)
    {
        foreach ($collections as $key => $values) {
            if (!isset($values['class']) && isset($this->_data['folders'][$values['id']]['class'])) {
                $collections[$key]['class'] = $this->_data['folders'][$values['id']]['class'];
                $this->_markCollectionsDirty($key);
            }
            if (!isset($values['type']) && isset($this->_data['folders'][$values['id']]['type'])) {
                $collections[$key]['type'] = $this->_data['folders'][$values['id']]['type'];
                $this->_markCollectionsDirty($key);
            }
            if (!isset($values['filtertype']) && isset($this->_data['collections'][$values['id']]['filtertype'])) {
                $collections[$key]['filtertype'] = $this->_data['collections'][$values['id']]['filtertype'];
                $this->_markCollectionsDirty($key);
            }
            if (!isset($values['mimesupport']) && isset($this->_data['collections'][$values['id']]['mimesupport'])) {
                $collections[$key]['mimesupport'] = $this->_data['collections'][$values['id']]['mimesupport'];
                $this->_markCollectionsDirty($key);
            }
            if (empty($values['bodyprefs']) && isset($this->_data['collections'][$values['id']]['bodyprefs'])) {
                $collections[$key]['bodyprefs'] = $this->_data['collections'][$values['id']]['bodyprefs'];
                $this->_markCollectionsDirty($key);
            }
            if (empty($values['truncation']) && isset($this->_data['collections'][$values['id']]['truncation'])) {
                $collections[$key]['truncation'] = $this->_data['collections'][$values['id']]['truncation'];
                $this->_markCollectionsDirty($key);
            }
            if (empty($values['mimetruncation']) && isset($this->_data['collections'][$values['id']]['mimetruncation'])) {
                $collections[$key]['mimetruncation'] = $this->_data['collections'][$values['id']]['mimetruncation'];
                $this->_markCollectionsDirty($key);
            }
            if (empty($values['serverid']) && isset($this->_data['collections'][$values['id']]['serverid'])) {
                $collections[$key]['serverid'] = $this->_data['collections'][$values['id']]['serverid'];
                $this->_markCollectionsDirty($key);
            }

            if (!isset($values['windowsize'])) {
                $collections[$key]['windowsize']
                    = $this->_data['collections'][$values['id']]['windowsize']
                        ?? 100;
                $this->_markCollectionsDirty($key);
            }

            // According to specs, if WINDOWSIZE is out of bounds, interpret as 512.
            if ($collections[$key]['windowsize'] > Horde_ActiveSync_Request_Sync::MAX_WINDOW_SIZE
                || $collections[$key]['windowsize'] == 0) {

                $collections[$key]['windowsize'] = Horde_ActiveSync_Request_Sync::MAX_WINDOW_SIZE;
                $this->_markCollectionsDirty($key);
            }

            if (isset($values['synckey'])
                && $values['synckey'] == '0'
                && isset($this->_data['collections'][$values['id']]['synckey'])
                && $this->_data['collections'][$values['id']]['synckey'] != '0') {

                unset($this->_data['collections'][$values['id']]['synckey']);
                $this->_markCollectionsDirty($key);
            }

            if (!isset($values['pingable']) && isset($this->_data['collections'][$values['id']]['pingable'])) {
                $collections[$key]['pingable'] = $this->_data['collections'][$values['id']]['pingable'];
                $this->_markCollectionsDirty($key);
            }
        }
    }

    /**
     * Return the folders cache.
     *
     * @param array  The folders cache.
     */
    public function getFolders()
    {
        return count($this->_data['folders']) ? $this->_data['folders'] : [];
    }

    /**
     * Clear the folder cache.
     *
     * Does not clear foldermap — UID assignments must survive FolderSync
     * synckey=0 rebuilds so concurrent requests keep stable identities.
     */
    public function clearFolders()
    {
        $this->_data['folders'] = [];
        $this->_dirty['folders'] = true;
    }

    /**
     * Return the persistent backend-id → EAS-uid map.
     *
     * @return array
     * @since 3.0.3
     */
    public function getFolderMap()
    {
        if (empty($this->_data['foldermap']) || !is_array($this->_data['foldermap'])) {
            return [];
        }

        return $this->_data['foldermap'];
    }

    /**
     * Seed foldermap from the folders cache when missing (upgrade path).
     *
     * @since 3.0.3
     */
    public function ensureFolderMap()
    {
        if (!isset($this->_data['foldermap']) || !is_array($this->_data['foldermap'])) {
            $this->_data['foldermap'] = [];
        }
        if (!empty($this->_data['foldermap'])) {
            return;
        }
        if (empty($this->_data['folders']) || !is_array($this->_data['folders'])) {
            return;
        }
        foreach ($this->_data['folders'] as $uid => $folder) {
            if (!empty($folder['serverid'])) {
                $this->_data['foldermap'][$folder['serverid']] = $uid;
            }
        }
        if (!empty($this->_data['foldermap'])) {
            $this->_dirty['foldermap'] = true;
        }
    }

    /**
     * Record or refresh a backend-id → EAS-uid assignment.
     *
     * @param string $backendId  Backend folder id (e.g. INBOX).
     * @param string $uid        EAS folder uid.
     *
     * @since 3.0.3
     */
    public function setFolderMapEntry($backendId, $uid)
    {
        if ($backendId === '' || $backendId === null || $uid === '' || $uid === null) {
            return;
        }
        if (!isset($this->_data['foldermap']) || !is_array($this->_data['foldermap'])) {
            $this->_data['foldermap'] = [];
        }
        // Drop stale backend keys that previously pointed at this uid (rename).
        foreach ($this->_data['foldermap'] as $existingBackendId => $existingUid) {
            if ($existingUid === $uid && $existingBackendId !== $backendId) {
                unset($this->_data['foldermap'][$existingBackendId]);
            }
        }
        $this->_data['foldermap'][$backendId] = $uid;
        $this->_dirty['foldermap'] = true;
    }

    /**
     * Remove folders, foldermap entries and collections not in the live UID
     * set.
     *
     * Used after FolderSync synckey=0 when folders and collections were
     * intentionally left in place during rebuild: folders to avoid an
     * empty-map race, collections because their synckeys stay valid.
     *
     * @param array $liveFolderUids  EAS folder uids that still exist.
     *
     * @since 3.0.3
     */
    public function reconcileFolders(array $liveFolderUids)
    {
        $live = array_flip($liveFolderUids);
        foreach (array_keys($this->getFolders()) as $uid) {
            if (!isset($live[$uid])) {
                $this->deleteFolder($uid);
            }
        }
        // Also drop foldermap orphans whose uid is not live.
        foreach ($this->getFolderMap() as $backendId => $uid) {
            if (!isset($live[$uid])) {
                unset($this->_data['foldermap'][$backendId]);
                $this->_dirty['foldermap'] = true;
            }
        }
        // And collections without a folders[] entry whose uid is not live.
        // FolderSync synckey=0 no longer clears the collections, so this is
        // where the ones of vanished folders go. The recipient cache is not
        // tied to a backend folder (same exemption as when healing ghost
        // collections).
        //
        // @author Torben Dannhauer <torben@dannhauer.de>
        if (empty($this->_data['collections']) || !is_array($this->_data['collections'])) {
            return;
        }
        foreach (array_keys($this->_data['collections']) as $id) {
            if ($id !== 'RI' && !isset($live[$id])) {
                unset($this->_data['collections'][$id]);
                $this->_markCollectionsDirty($id);
            }
        }
    }

    /**
     * Refresh the folder cache from the backend.
     *
     * @since 2.18.0
     */
    public function refreshFolderCache()
    {
        $cache = $this->_state->getSyncCache($this->_devid, $this->_user);
        $this->_data['folders'] = $cache['folders'];
        $this->_dirty['folders'] = false;
        if (isset($cache['foldermap']) && is_array($cache['foldermap'])) {
            $this->_data['foldermap'] = $cache['foldermap'];
            $this->_dirty['foldermap'] = false;
        } else {
            $this->ensureFolderMap();
        }
    }

    /**
     * Update a folder entry in the cache.
     *
     * @param Horde_ActiveSync_Message_Folder $folder  The folder object.
     */
    public function updateFolder(Horde_ActiveSync_Message_Folder $folder)
    {
        switch ($folder->type) {
            case 7:
            case 15:
                $this->_data['folders'][$folder->serverid] = ['class' => 'Tasks'];
                break;
            case 8:
            case 13:
                $this->_data['folders'][$folder->serverid] = ['class' => 'Calendar'];
                break;
            case 9:
            case 14:
                $this->_data['folders'][$folder->serverid] = ['class' => 'Contacts'];
                break;
            case 17:
            case 10:
                $this->_data['folders'][$folder->serverid] = ['class' => 'Notes'];
                break;
            default:
                $this->_data['folders'][$folder->serverid] = ['class' => 'Email'];
        }
        $this->_data['folders'][$folder->serverid]['serverid'] = $folder->_serverid;
        $this->_data['folders'][$folder->serverid]['type'] = $folder->type;

        $this->_dirty['folders'] = true;
        if (!empty($folder->_serverid)) {
            $this->setFolderMapEntry($folder->_serverid, $folder->serverid);
        }
    }

    /**
     * Remove a folder from the cache
     *
     * @param string $folder  The folder id to remove.
     */
    public function deleteFolder($folder)
    {
        $backendId = null;
        if (!empty($this->_data['folders'][$folder]['serverid'])) {
            $backendId = $this->_data['folders'][$folder]['serverid'];
        }
        unset($this->_data['folders'][$folder]);
        unset($this->_data['collections'][$folder]);
        $this->_dirty['folders'] = true;
        $this->_markCollectionsDirty($folder);

        if ($backendId !== null
            && isset($this->_data['foldermap'][$backendId])
            && $this->_data['foldermap'][$backendId] === $folder) {
            unset($this->_data['foldermap'][$backendId]);
            $this->_dirty['foldermap'] = true;
        } elseif (!empty($this->_data['foldermap']) && is_array($this->_data['foldermap'])) {
            foreach ($this->_data['foldermap'] as $mapBackendId => $uid) {
                if ($uid === $folder) {
                    unset($this->_data['foldermap'][$mapBackendId]);
                    $this->_dirty['foldermap'] = true;
                    break;
                }
            }
        }
    }

    /**
     * Return an entry from the folder cache.
     *
     * @param string $folder  The folder id to return.
     *
     * @return array|boolean  The folder cache array entry, false if not found.
     */
    public function getFolder($folder)
    {
        return !empty($this->_data['folders'][$folder]) ? $this->_data['folders'][$folder] : false;
    }

    /**
     * Delete the entire synccache from the backend.
     */
    public function delete()
    {
        $this->_state->deleteSyncCache($this->_devid, $this->_user);
        $this->_data = [];
        $this->_dirty = [];
    }

    /**
     * Return the number of ignored FOLDERSYNC_REQUIRED responses for this device.
     *
     * @return integer
     */
    public function getFolderSyncRequiredIgnoredCount()
    {
        return (int) ($this->_data['foldersyncrequired'] ?? 0);
    }

    /**
     * Increment the ignored FOLDERSYNC_REQUIRED counter.
     *
     * @return integer  The new counter value.
     */
    public function incrementFolderSyncRequiredIgnored()
    {
        $count = $this->getFolderSyncRequiredIgnoredCount() + 1;
        $this->_data['foldersyncrequired'] = $count;
        $this->_dirty['foldersyncrequired'] = true;

        return $count;
    }

    /**
     * Reset the ignored FOLDERSYNC_REQUIRED counter after a successful FolderSync.
     */
    public function resetFolderSyncRequiredIgnored()
    {
        $this->_data['foldersyncrequired'] = 0;
        $this->_dirty['foldersyncrequired'] = true;
    }

    /**
     * Mark specific collection as dirty, but only if the entire collection
     * data is not already marked dirty.
     *
     * @param boolean $id  The collection to mark dirty.
     */
    protected function _markCollectionsDirty($id)
    {
        if (isset($this->_dirty['collections']) && is_array($this->_dirty['collections'])) {
            $this->_dirty['collections'][$id] = true;
        } elseif (!isset($this->_dirty['collections']) || $this->_dirty['collections'] !== true) {
            $this->_dirty['collections'] = [];
            $this->_markCollectionsDirty($id);
        }
    }

}
