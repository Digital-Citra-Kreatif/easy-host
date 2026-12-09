<?php

namespace App\Exceptions;

use RuntimeException;

/** A problem with a deploy, clone or other site operation, safe to show to users and agents. */
class SiteException extends RuntimeException {}
