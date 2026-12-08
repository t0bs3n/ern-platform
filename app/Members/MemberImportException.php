<?php

namespace App\Members;

use RuntimeException;

/** The member file cannot be used at all (R1-19). The message is a fixed text: never a cell, a name or a column's text. */
class MemberImportException extends RuntimeException {}
