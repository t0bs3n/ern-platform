<?php

namespace App\Conference;

use RuntimeException;

/** A time of the program does not exist on the new day or in the new zone, because the clocks change (R4-39). The message is the time, "02:30". */
final class ProgramTimeMissing extends RuntimeException {}
