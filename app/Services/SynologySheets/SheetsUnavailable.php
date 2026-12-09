<?php

namespace App\Services\SynologySheets;

use RuntimeException;

/**
 * The Synology sheet could not be read or written (API down, NAS not
 * answering, login refused, unexpected content). The message is safe to log
 * and show: no cell values, no credentials.
 */
class SheetsUnavailable extends RuntimeException {}
