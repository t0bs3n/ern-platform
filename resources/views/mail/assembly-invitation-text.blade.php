{{-- Plain text part. $plain is an HtmlString on purpose: a text/plain part must not be HTML-escaped. Never print it on a web page. The page gets a string and escapes it. --}}{{ $plain }}
