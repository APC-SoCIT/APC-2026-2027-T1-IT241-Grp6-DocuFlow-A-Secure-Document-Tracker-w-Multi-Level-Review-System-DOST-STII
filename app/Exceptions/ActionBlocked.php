<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A workflow action that can't happen right now, e.g. a review of a
 * document that is no longer waiting for this reviewer. The message is
 * shown to the person as is.
 */
class ActionBlocked extends RuntimeException {}
