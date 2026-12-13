<?php

namespace App\Http\Controllers;

use App\Conference\BookPdf;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Conference;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Book of Abstracts of a conference as a PDF (R4-19). Public, and the route has no session, so no cookie goes out and a
 * cache may keep the answer for an hour. The conference is looked up by hand, never by route binding: an unknown short name,
 * a draft conference, no file, a path that was not made for this conference and a missing file all answer 404, alike.
 * The framework's file response streams the file from the disk (a book may be 40 MB), answers a range request with 206, and
 * the controller answers "not modified" with 304 (the file response does not compare dates by itself). The answer is always `application/pdf`, shown in the page of the browser (`inline`), never under
 * the name the uploader gave.
 */
class BookPdfController extends Controller
{
    public function show(Request $request, string $slug): BinaryFileResponse
    {
        $conference = Conference::query()->where('slug', $slug)->where('status', '!=', Conference::DRAFT)->first();
        abort_if($conference === null || ! $conference->hasBookFile(), 404);

        $response = response()->file(BookPdf::absolutePath((string) $conference->book_pdf_path), [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            // The task's value: a removed book may stay in a browser that opened it for up to one hour.
            'Cache-Control' => 'public, max-age=3600',
            // Its own policy, kept by SecurityHeaders (see the comment there): the site policy would stop the browser's PDF viewer.
            'Content-Security-Policy' => SecurityHeaders::BOOK_PDF_CSP,
        ]);
        $response->setContentDisposition('inline', $conference->slug.'-book-of-abstracts.pdf');
        // The file response sets Last-Modified itself but does not compare it: a browser that holds the book gets "304 not modified".
        $response->isNotModified($request);

        return $response;
    }
}
