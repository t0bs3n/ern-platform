<?php

namespace App\Members;

/** The list of ended memberships cannot be used or written (R1-32). The message is a plain sentence for the person. */
final class ErasureListException extends \RuntimeException {}
