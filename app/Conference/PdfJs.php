<?php

namespace App\Conference;

/**
 * Where the platform's own copy of Mozilla's pdf.js lives (R4-32). The version is the name of the folder under
 * `public/vendor/pdfjs/` and is written in `public/vendor/pdfjs/README.md` and in `docs/DECISIONS.md` section 1; a test fails when
 * they differ. The addresses are root-relative on purpose: a scheme or host that differs from the page's would make pdf.js treat
 * the worker as foreign and wrap it in a `blob:` address, which the policy refuses.
 */
final class PdfJs
{
    public const VERSION = '5.4.624';

    public static function folder(): string
    {
        return public_path('vendor/pdfjs/'.self::VERSION);
    }

    public static function moduleUrl(): string
    {
        return '/vendor/pdfjs/'.self::VERSION.'/pdf.min.mjs';
    }

    public static function workerUrl(): string
    {
        return '/vendor/pdfjs/'.self::VERSION.'/pdf.worker.min.mjs';
    }
}
