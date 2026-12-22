<?php

/**
 * WBXML decoder that fails instead of hanging when a parser loops.
 *
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * @author    Torben Dannhauer <torben@dannhauer.de>
 * @license   http://www.horde.org/licenses/gpl GPLv2
 * @copyright 2026 The Horde Project
 * @package   ActiveSync
 */

namespace Horde\ActiveSync\Test\Support;

use Horde_ActiveSync_Wbxml_Decoder;
use RuntimeException;

/**
 * Throws after a fixed number of getToken() reads.
 *
 * getElementStartTag(), getElementEndTag(), getElementContent(),
 * getElement() and peek() all read through getToken(), so every path a
 * request parser loop can take is bounded. A loop that re-peeks the same
 * element forever turns into a test error within milliseconds instead of
 * a PHPUnit run that spins until the CI job timeout.
 */
class BoundedWbxmlDecoder extends Horde_ActiveSync_Wbxml_Decoder
{
    /**
     * Read budget. Generous for any single element block a unit test
     * encodes, tiny compared to an infinite loop.
     */
    public const MAX_READS = 200;

    private int $reads = 0;

    public function getToken()
    {
        if (++$this->reads > self::MAX_READS) {
            throw new RuntimeException(sprintf(
                'Parser exceeded %d decoder reads; infinite loop regression.',
                self::MAX_READS
            ));
        }

        return parent::getToken();
    }
}
