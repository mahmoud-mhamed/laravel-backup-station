<?php

namespace MahmoudMhamed\BackupStation\Exceptions;

use RuntimeException;

/** Another backup run holds the run lock. Nothing was backed up. */
class BackupAlreadyRunningException extends RuntimeException
{
}
