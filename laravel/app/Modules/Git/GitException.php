<?php

namespace App\Modules\Git;

use RuntimeException;

/** Invalid input, a failed command or a timeout. The message never contains a credential. */
final class GitException extends RuntimeException {}
