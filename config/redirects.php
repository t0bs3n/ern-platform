<?php

/*
| Addresses of the old website and where they lead now (R1-18). Permanent redirects (301).
| Add a line per old page: 'old/address' => '/new/address'. Leave out the slash at the start
| of the old address. The old news addresses (/2026/08/10/post-name/) are handled in
| routes/web.php and lead to the post of the same name.
|
| Old addresses that are the same on the new site (about, news, imprint, get-involved)
| need no line: they answer directly.
*/

return [
    'concern' => '/report-a-concern',
    'lectures' => '/teaching',
    'conference' => '/conferences',
    'getinvolved' => '/get-involved',
    // R1-70: from the page list of the old website (docs/old-site-addresses.txt).
    'about-us' => '/about',
    'codeofconduct' => '/code-of-conduct',
    'podcast-the-esport-research-report' => '/podcast',
    'registration' => '/conferences',
    'ernc26_cfa' => '/conferences/ernc26',
    'ernc26-summary' => '/conferences/ernc26',
    'ernc27_cfa' => '/conferences/ernc27',
    // The feed address of every WordPress site (R1-70).
    'feed' => '/feed/news.xml',
    // R1-64: the old form. The tab never leads back here once this address is our own (SubmissionWindow::leadsToOldForm).
    'submission' => '/conferences/ernc27/submit',
    'ernc21-summary' => '/conferences/ernc21',
    'ernc22-summary' => '/conferences/ernc22',
    'ernc24-summary' => '/conferences/ernc24',
    'ernc25-summary' => '/conferences/ernc25',

    // R4-36: the old Book of Abstracts files (book_pdf_url in database/seeders/content/conferences.json) lead to the
    // book on its conference page. Every book is uploaded before going live (Tobi, 12 December 2026; R4-27, R4-31).
    'wp-content/uploads/2026/02/ERNC21-Book-of-Abstracts.pdf' => '/conferences/ernc21/book.pdf',
    'wp-content/uploads/2026/02/ERNC22-Book-of-Abstracts.pdf' => '/conferences/ernc22/book.pdf',
    'wp-content/uploads/2026/02/ERNC24-Book-of-Abstracts.pdf' => '/conferences/ernc24/book.pdf',
    'wp-content/uploads/2026/02/Book-of-Abstracts_ERNC25_FINAL.pdf' => '/conferences/ernc25/book.pdf',
    'wp-content/uploads/2026/09/ERNC26-Book-of-Abstracts.pdf' => '/conferences/ernc26/book.pdf',
];
