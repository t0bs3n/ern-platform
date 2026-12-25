Hello {!! $recipientFirstName !!},

{!! $senderName !!} wrote to you through the member directory of the Esports Research Network:

{!! $body !!}

@if ($senderPage)
Their page: {!! $senderPage !!}

@endif
Answer this e-mail to reply to {!! $senderFirstName !!}. They do not see your address until you answer. If you no longer want messages, untick "Members may write to me" under "My details".

To report misuse, use the form "Report a concern": {!! route('concern') !!}

Esports Research Network
