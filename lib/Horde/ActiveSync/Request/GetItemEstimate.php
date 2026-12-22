<?php

/**
 * Horde_ActiveSync_Request_GetItemEstimate::
 *
 * Portions of this class were ported from the Z-Push project:
 *   File      :   wbxml.php
 *   Project   :   Z-Push
 *   Descr     :   WBXML mapping file
 *
 *   Created   :   01.10.2007
 *
 *   © Zarafa Deutschland GmbH, www.zarafaserver.de
 *   This file is distributed under GPL-2.0.
 *   Consult LICENSE file for details
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2009-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
/**
 * Handle GetItemEstimate requests.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2009-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 * @internal
 */
class Horde_ActiveSync_Request_GetItemEstimate extends Horde_ActiveSync_Request_Base
{
    /** Status Codes **/
    public const STATUS_SUCCESS    = 1;
    public const STATUS_INVALIDCOL = 2;
    public const STATUS_NOTPRIMED  = 3;
    public const STATUS_KEYMISM    = 4;

    /* Request tag constants */
    public const GETITEMESTIMATE = 'GetItemEstimate:GetItemEstimate';
    public const VERSION         = 'GetItemEstimate:Version';
    public const FOLDERS         = 'GetItemEstimate:Folders';
    public const FOLDER          = 'GetItemEstimate:Folder';
    public const FOLDERTYPE      = 'GetItemEstimate:FolderType';
    public const FOLDERID        = 'GetItemEstimate:FolderId';
    public const DATETIME        = 'GetItemEstimate:DateTime';
    public const ESTIMATE        = 'GetItemEstimate:Estimate';
    public const RESPONSE        = 'GetItemEstimate:Response';
    public const STATUS          = 'GetItemEstimate:Status';

    /**
     * Handle the request
     *
     * @return boolean
     * @throws Horde_ActiveSync_Exception
     */
    protected function _handle()
    {
        $this->_logger->meta('Handling GETITEMESTIMATE command.');
        if (!$this->checkPolicyKey($this->_activeSync->getPolicyKey(), self::GETITEMESTIMATE)) {
            return true;
        }

        $status = [];
        $gStatus = self::STATUS_SUCCESS;

        $collections = $this->_activeSync->getCollectionsObject();
        if (!$this->_decoder->getElementStartTag(self::GETITEMESTIMATE)
            || !$this->_decoder->getElementStartTag(self::FOLDERS)) {
            return false;
        }

        while ($this->_decoder->getElementStartTag(self::FOLDER)) {
            $options = [];
            $cStatus = self::STATUS_SUCCESS;
            while (($type = ($this->_decoder->getElementStartTag(self::FOLDERTYPE) ? self::FOLDERTYPE
                            : ($this->_decoder->getElementStartTag(self::FOLDERID) ? self::FOLDERID
                            : ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_FILTERTYPE) ? Horde_ActiveSync::SYNC_FILTERTYPE
                            : ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_SYNCKEY) ? Horde_ActiveSync::SYNC_SYNCKEY
                            : ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_CONVERSATIONMODE) ? Horde_ActiveSync::SYNC_CONVERSATIONMODE
                            : ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_OPTIONS) ? Horde_ActiveSync::SYNC_OPTIONS
                            : -1))))))) != -1) {
                switch ($type) {
                    case self::FOLDERTYPE:
                        $class = $this->_decoder->getElementContent();
                        if (!$this->_decoder->getElementEndTag()) {
                            return false;
                        }
                        break;
                    case self::FOLDERID:
                        $collectionid = $this->_decoder->getElementContent();
                        if (!$this->_decoder->getElementEndTag()) {
                            return false;
                        }
                        break;
                    case Horde_ActiveSync::SYNC_CONVERSATIONMODE:
                        $conversationmode = $this->_decoder->getElementContent();
                        if ($conversationmode !== false && !$this->_decoder->getElementEndTag()) {
                            throw new Horde_ActiveSync_Exception('Protocol Error');
                        } elseif ($conversationmode === false) {
                            $conversationmode = true;
                        }
                        break;
                    case Horde_ActiveSync::SYNC_FILTERTYPE:
                        $filtertype = $this->_decoder->getElementContent();
                        if (!$this->_decoder->getElementEndTag()) {
                            return false;
                        }
                        break;
                    case Horde_ActiveSync::SYNC_SYNCKEY:
                        $synckey = $this->_decoder->getElementContent();
                        if (empty($synckey)) {
                            $cStatus = self::STATUS_NOTPRIMED;
                        }
                        if (!$this->_decoder->getElementEndTag()) {
                            return false;
                        }
                        break;
                    case Horde_ActiveSync::SYNC_OPTIONS:
                        // EAS > 12.1 only.
                        $folderOptions = $this->_parseOptions($collectionid ?? null);
                        if (isset($folderOptions['class'])) {
                            $class = $folderOptions['class'];
                        }
                        if (isset($folderOptions['filtertype'])) {
                            $filtertype = $folderOptions['filtertype'];
                        }
                        if (!empty($folderOptions['invalidcollection'])) {
                            $gStatus = self::STATUS_INVALIDCOL;
                        }
                }
            }
            // End the FOLDER element
            if (!$this->_decoder->getElementEndTag()) {
                return false;
            }

            // Build the collection array
            $collection = [];
            $collection['synckey'] = $synckey;
            $collection['filtertype'] = !empty($filtertype) ? $filtertype : false;
            $collection['id'] = $collectionid;
            $collection['conversationmode'] = $conversationmode ?? false;
            $status[$collection['id']] = $cStatus;
            if (!empty($class)) {
                $collection['class'] = $class;
            } else {
                $needCache = true;
            }
            $collections->addCollection($collection);
        }

        if (!empty($needCache)) {
            $collections->validateFromCache();
        }

        // End Folders
        $this->_decoder->getElementEndTag();

        // End GETITEMESTIMATE
        $this->_decoder->getElementEndTag();

        $this->_encoder->startWBXML();
        $this->_encoder->startTag(self::GETITEMESTIMATE);
        foreach ($collections as $collection) {
            $status = self::STATUS_SUCCESS;
            try {
                $collections->initCollectionState($collection);
                $count = $collections->getCollectionChangeCount();
            } catch (Horde_ActiveSync_Exception_StaleState $e) {
                $this->_logger->warn(
                    sprintf(
                        'Stale state detected: %s',
                        $e->getMessage()
                    )
                );
                $status = self::STATUS_KEYMISM;
            } catch (Horde_ActiveSync_Exception_StateGone $e) {
                $this->_logger->warn('State Gone. Terminating GETITEMESTIMATE');
                $status = self::STATUS_NOTPRIMED;
            } catch (Horde_ActiveSync_Exception $e) {
                $this->_logger->err('Unknown error in GETITEMESTIMATE');
                $status = self::STATUS_NOTPRIMED;
            }
            $this->_encoder->startTag(self::RESPONSE);
            $this->_encoder->startTag(self::STATUS);
            $this->_encoder->content($status);
            $this->_encoder->endTag();
            $this->_encoder->startTag(self::FOLDER);
            if ($this->_device->version <= Horde_ActiveSync::VERSION_TWELVE) {
                $this->_encoder->startTag(self::FOLDERTYPE);
                $this->_encoder->content($collection['class']);
                $this->_encoder->endTag();
            }
            $this->_encoder->startTag(self::FOLDERID);
            $this->_encoder->content($collection['id']);
            $this->_encoder->endTag();
            if ($status == self::STATUS_SUCCESS) {
                $this->_encoder->startTag(self::ESTIMATE);
                $this->_encoder->content($count);
                $this->_encoder->endTag();
            }
            $this->_encoder->endTag();
            $this->_encoder->endTag();
        }
        $this->_encoder->endTag();

        return true;
    }

    /**
     * Parse the OPTIONS block of a GETITEMESTIMATE folder.
     *
     * The opening OPTIONS tag has already been consumed. Children may come
     * in any order; unknown children are skipped so the loop always
     * advances.
     *
     * @author Torben Dannhauer <torben@dannhauer.de>
     *
     * @param string|null $collectionid  The folder id, if already parsed.
     *
     * @return array  Parsed values. Keys (each present only when sent):
     *   - class: (string) Collection class from FOLDERTYPE.
     *   - filtertype: (string) FILTERTYPE value.
     *   - invalidcollection: (boolean) True if MAXITEMS was sent for a
     *     collection other than 'RI'.
     *
     * @throws Horde_ActiveSync_Exception  On a malformed or truncated stream.
     */
    protected function _parseOptions($collectionid)
    {
        $options = [];

        while (1) {
            $haveElement = false;

            if ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_FOLDERTYPE)) {
                $haveElement = true;
                $options['class'] = $this->_decoder->getElementContent();
                if (!$this->_decoder->getElementEndTag()) {
                    throw new Horde_ActiveSync_Exception('Protocol Error');
                }
            }

            if ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_FILTERTYPE)) {
                $haveElement = true;
                $options['filtertype'] = $this->_decoder->getElementContent();
                if (!$this->_decoder->getElementEndTag()) {
                    throw new Horde_ActiveSync_Exception('Protocol Error');
                }
            }

            if ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_WINDOWSIZE)) {
                $haveElement = true;
                // Not used for the estimate; consume the value.
                $this->_decoder->getElementContent();
                if (!$this->_decoder->getElementEndTag()) {
                    throw new Horde_ActiveSync_Exception('Protocol Error');
                }
            }

            // Only supported for 'RI' searches - which we don't support.
            // Parse it anyway to keep the WBXML stream in sync.
            if ($this->_decoder->getElementStartTag(Horde_ActiveSync::SYNC_MAXITEMS)) {
                $haveElement = true;
                $this->_decoder->getElementContent();
                if ($collectionid != 'RI') {
                    $options['invalidcollection'] = true;
                }
                if (!$this->_decoder->getElementEndTag()) {
                    throw new Horde_ActiveSync_Exception('Protocol Error');
                }
            }

            $elm = $this->_decoder->peek();
            if ($elm !== false && $elm[Horde_ActiveSync_Wbxml::EN_TYPE] == Horde_ActiveSync_Wbxml::EN_TYPE_ENDTAG) {
                $this->_decoder->getElementEndTag();
                break;
            } elseif (!$haveElement && !$this->_skipElement()) {
                throw new Horde_ActiveSync_Exception('Protocol Error');
            }
        }

        return $options;
    }
}
