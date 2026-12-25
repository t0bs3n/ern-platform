<?php

namespace App\Http\Middleware;

use App\Teaching\UnitSlides;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Standard protective headers on every answer: no framing by other sites, no guessing of
 * file types, and no full addresses (which can hold signed links) passed on to other sites: they get the bare
 * site name at most, which the Twitch player needs to accept being shown here.
 * Pages for signed-in visitors, and everything under /members, /admin and /saved, are not stored by the
 * browser (R1-27), so that after signing out on a shared computer the Back button shows no member page.
 * HSTS only on the live site, so that staging and local use stay flexible.
 */
class SecurityHeaders
{
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."frame-src https://player.twitch.tv https://www.youtube-nocookie.com; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    /**
     * The policy of a Book of Abstracts PDF (R4-19). The site policy cannot be used for it: its `object-src 'none'` makes Chrome
     * refuse its own PDF viewer for a PDF opened on its own, and a `sandbox` policy would stop the viewers of the browsers too.
     * So this one has no `sandbox`, no `object-src` and no `default-src`: only the ban on being framed by another site.
     * It is kept only on an answer whose type is `application/pdf`; on any other answer it is replaced by the site policy.
     */
    public const BOOK_PDF_CSP = "frame-ancestors 'none'";

    /**
     * The policy of the Book as PDF tab with the viewer (R4-32): the site policy plus `worker-src 'self'`, and nothing else.
     * Measured in Chromium with the real pdf.js files: a page is drawn and its text layer built with no violation, so
     * no `blob:` (pdf.js makes one only to wrap a worker from another origin; the worker address is root-relative),
     * no `data:` (fonts reach the browser as bytes through the FontFace API, which is no fetch), no `'wasm-unsafe-eval'`
     * (no wasm file is copied) and no `'unsafe-eval'` (the script passes `isEvalSupported: false`). `worker-src 'self'`
     * widens nothing, because without it workers fall back to `script-src 'self'`; it names the intent.
     * It is kept only when it is exactly this value and the route is the conference page.
     */
    public const BOOK_VIEWER_CSP = self::CSP."; worker-src 'self'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // "My lectures" (R3-15) and the submission pages (R5-04): their addresses can hold a private token, so a page there passes on no address at all.
        $response->headers->set('Referrer-Policy', self::isPrivateLink($request) ? 'no-referrer' : 'strict-origin-when-cross-origin');
        // Only the site's own scripts, styles and images; the Twitch and the YouTube (no-cookie) players are the only outside frames.
        // Inline style attributes are allowed (the templates use them); inline scripts are not.
        // The slides download (R3-05) keeps its own, stricter policy. Only that one fixed value is kept;
        // any other policy a response carries is replaced by the site's.
        // The same for the Book of Abstracts PDF (R4-19), but only on an answer that really is a PDF.
        $kept = $response->headers->get('Content-Security-Policy');
        // A "304 not modified" of the book's own route keeps the policy too: it has no body and no type, and a browser takes its headers over.
        $isBookPdf = $kept === self::BOOK_PDF_CSP && ($response->headers->get('Content-Type') === 'application/pdf' || ($response->getStatusCode() === 304 && $request->routeIs('conferences.book-pdf')));
        $isBookViewer = $kept === self::BOOK_VIEWER_CSP && $request->routeIs('conferences.show');
        if ($kept !== UnitSlides::DOWNLOAD_CSP && ! $isBookPdf && ! $isBookViewer) {
            $response->headers->set('Content-Security-Policy', self::CSP);
        }

        // Browsers keep a permanent redirect for good. If the domain has to go back to the old website (docs/CUTOVER.md), these
        // visitors would be stuck (R1-86).
        if ($response->getStatusCode() === 301) {
            $response->headers->set('Cache-Control', 'no-cache, private');
        }

        if (self::shouldNotBeStored($request, $response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        // Only the live site may appear in search engines; staging and local copies say so. "My lectures" never does.
        if (! app()->environment('production') || self::isPrivateLink($request)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        } elseif ($request->is('atlas/people', 'atlas/people/*', 'atlas/report', 'atlas/report/*')) {
            // R9-23: the platform should not become the first search result for a name. By path, so errors and redirects say it too.
            // These paths must not stand in robots.txt: whoever may not open a page never sees this.
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        if (app()->environment('production') && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    /**
     * Signed-in visitors and the private areas get no-store, unless the controller chose its own
     * caching on purpose: a max-age above zero (the public feeds send "public, max-age=900").
     * The framework's own default ("no-cache, private") and the bare "public" that file responses
     * carry are not a choice, so they are replaced.
     */
    private static function shouldNotBeStored(Request $request, Response $response): bool
    {
        $private = $request->is('members', 'members/*', 'admin', 'admin/*', 'saved', 'saved/*', 'report-a-concern', 'join')
            || self::isPrivateLink($request)
            || self::isSignedIn($request);

        if (! $private) {
            return false;
        }

        $cacheControl = (string) $response->headers->get('Cache-Control');

        return ! (preg_match('/(?:^|[\s,])(?:max-age|s-maxage)=([1-9]\d*)/i', $cacheControl) === 1
            && stripos($cacheControl, 'no-store') === false);
    }

    /**
     * The speaker's page and the private link behind it (R3-15), and the author's submission pages (R5-04). Set by path, so the 404,
     * 419, 429 and redirect answers carry it too. R6-07: also the one-click stop link of the saved-search e-mail (its address holds the
     * token): the 200, 404, 405, 429 and 413 answers all pass on no address and are kept out of search engines, also on the live site.
     */
    private static function isPrivateLink(Request $request): bool
    {
        return $request->is('teaching/my-lectures', 'teaching/my-lectures/*', 'submissions', 'submissions/*', 'saved/stop-emails', 'saved/stop-emails/*');
    }

    private static function isSignedIn(Request $request): bool
    {
        // Answers without a session (the feeds) never belong to a signed-in visitor.
        return $request->hasSession() && $request->user() !== null;
    }
}
