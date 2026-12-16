<?php

namespace MahmoudMhamed\BackupStation\Exceptions;

use RuntimeException;

/**
 * Someone stopped the run from the dashboard. Ends the run without
 * recording a failed backup or sending a failure notification.
 */
class BackupStoppedException extends RuntimeException
{
}
