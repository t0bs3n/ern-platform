<?php

namespace App\Press;

/** What one press of a button did to one headline (R6-04). Only `Done` changed something. */
enum PressCheckOutcome
{
    case Done;
    // The headline was not in the state the button needs (checked already, or another editor was first): nothing changed.
    case Skipped;
    // The headline is gone (its source was removed, or the daily deletion took it).
    case Missing;
    // "Show" only: the link no longer leads to the source's own website.
    case LinkRefused;
}
