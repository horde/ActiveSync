<?php

/**
 * Horde_ActiveSync_Interface_LoggerFactory::
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2012-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
/**
 * Horde_ActiveSync_Interface_LoggerFactory:: Defines an interface for a factory
 * object that knows how to provide an appropriate Horde_Log_Logger object.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2012-2020 Horde LLC (http://www.horde.org)
 * @author    Michael J Rubinsky <mrubinsk@horde.org>
 * @package   ActiveSync
 */
interface Horde_ActiveSync_Interface_LoggerFactory
{
    /**
     * Factory for a log object. Attempts to create a device specific file if
     * custom logging is requested.
     *
     * @param array $properties  The property array.
     *
     * @return Horde_Log_Logger  The logger object, correctly configured.
     * @deprecated since 3.4.0 — the return type becomes a PSR-3
     *             `Psr\Log\LoggerInterface` (for example `Horde\Log\Logger`)
     *             in the next major release; `Horde_Log_Logger` will no
     *             longer be accepted.
     */
    public function create($properties = []);
}
