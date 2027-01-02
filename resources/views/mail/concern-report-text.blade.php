@if (app()->environment('staging'))
This is a test from the staging site, not a real concern.

@endif
A concern was reported through the ERN website.

Event or platform:
@foreach ($report['events'] as $event)
- {!! $event !!}
@endforeach
@if ($report['event_other'] !== '')
Which event, in the reporter's words: {!! $report['event_other'] !!}
@endif

Type of concern: {!! $report['type'] !!}
@if ($report['type_other'] !== '')
In the reporter's words: {!! $report['type_other'] !!}
@endif

Description:

{!! $report['description'] !!}

Anything else:

{!! $report['more'] !== '' ? $report['more'] : 'Nothing' !!}

Name: {!! trim($report['first'].' '.$report['last']) !== '' ? trim($report['first'].' '.$report['last']) : 'Not given' !!}
E-mail: {!! $report['email'] !== '' ? $report['email'] : 'Not given. The person cannot be answered.' !!}
@if ($report['email'] !== '')

Answer this e-mail to reply.
@endif

The website kept no copy of this report.
