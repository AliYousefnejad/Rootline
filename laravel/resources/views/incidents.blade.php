@extends('layout')
@section('title', 'Incidents · Rootline')
@section('main')
<h1>{{ ucfirst($status) }} incidents</h1>
@if ($incidents->isEmpty())
<p class="muted">{{ $status === 'open' ? 'Nothing is open.' : 'Nothing has been resolved yet.' }}</p>
@else
<div class="scroll">
<table>
  <thead><tr><th>Error</th><th>Project</th><th class="number">Count</th><th>Last seen</th></tr></thead>
  <tbody>
  @foreach ($incidents as $incident)
  <tr>
    <td><a href="/incidents/{{ $incident->id }}">{{ $incident->title }}</a>@if ($incident->regression_of) <span class="tag bad">regression</span>@endif</td>
    <td>{{ $incident->project->name }} <span class="muted">{{ $incident->environment }}</span></td>
    <td class="number">{{ $incident->count }}</td>
    <td class="muted nowrap">{{ $incident->last_seen->utc()->format('Y-m-d H:i') }} UTC</td>
  </tr>
  @endforeach
  </tbody>
</table>
</div>
@if ($incidents->count() === $limit)<p class="muted">Showing the {{ $limit }} most recent.</p>@endif
@endif
@endsection
