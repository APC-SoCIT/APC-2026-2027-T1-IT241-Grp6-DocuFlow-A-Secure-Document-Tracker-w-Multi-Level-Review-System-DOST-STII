<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A Google sign-in that could not finish. Its message is shown on the login page.
 */
class GoogleLoginFailed extends RuntimeException {}
