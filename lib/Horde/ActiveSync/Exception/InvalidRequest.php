<?php

/**
 * Horde_ActiveSync_Exception_InvalidRequest::
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2010-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
/**
 * Exception thrown when the client request violates the EAS protocol
 * (malformed WBXML, missing required elements, unsupported commands).
 *
 * Extends `Horde_ActiveSync_Exception_Protocol` since 3.4.0; it is still a
 * `Horde_ActiveSync_Exception`, so existing catch blocks are unaffected.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2010-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
class Horde_ActiveSync_Exception_InvalidRequest extends Horde_ActiveSync_Exception_Protocol {}
