{{-- The HTML part of an e-mail to all members (R8-05): the message and the fixed footer. Used by the e-mail and by the admin preview, so the preview is exactly the e-mail. $html is the converted Markdown (raw HTML is already escaped by it). --}}
<div style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    {!! $html !!}
    <p style="margin-top: 2rem; font-size: .875rem; color: #5a6270;">{{ \App\Mail\MemberMailingMail::FOOTER }}</p>
</div>
