<?php

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2026 The Horde Project
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @package   ActiveSync
 */
/**
 * Horde_ActiveSync_Exception_Protocol:: Base type for failures that originate
 * in the EAS protocol exchange with the client — malformed or unexpected
 * WBXML, requests that violate MS-ASCMD, unsupported protocol features, and
 * similar conditions where the client-facing answer is a protocol status code
 * rather than a server error.
 *
 * Backend and storage failures (`Horde_ActiveSync_Exception_StateGone`,
 * `Horde_ActiveSync_Exception_TemporaryFailure`, ...) are deliberately not
 * protocol exceptions: they describe server-side state, not the wire
 * conversation.
 *
 * `Horde_ActiveSync_Exception_InvalidRequest` is the first concrete subtype.
 * New protocol-level failures should extend this class so request handlers
 * can distinguish "the client sent something we cannot act on" from
 * "the server failed" with a single catch.
 *
 * @license   http://www.horde.org/licenses/gpl GPLv2
 *
 * @copyright 2026 The Horde Project
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @package   ActiveSync
 * @since     3.4.0
 */
class Horde_ActiveSync_Exception_Protocol extends Horde_ActiveSync_Exception
{
}
