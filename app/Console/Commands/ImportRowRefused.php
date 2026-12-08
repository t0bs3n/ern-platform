<?php

namespace App\Console\Commands;

use RuntimeException;

/** A row found a problem only inside the import transaction (R1-19). The message is a fixed word. */
class ImportRowRefused extends RuntimeException {}
