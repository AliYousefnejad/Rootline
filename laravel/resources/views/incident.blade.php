@extends('layout')
@section('title', $incident->title.' · Rootline')
@section('main')
<p class="muted">{{ $incident->project->name }} · {{ $incident->environment }}@if ($incident->regression_of) · <span class="tag bad">regression</span> of <a href="/incidents/{{ $incident->regression_of }}">incident {{ $incident->regression_of }}</a>@endif</p>
<h1>{{ $incident->title }}</h1>
@if ($error)<p class="error" role="alert">{{ $error }}</p>@endif
<dl>
  <div><dt>Status</dt><dd>{{ $incident->status === 'open' ? 'Open' : 'Resolved '.$incident->resolved_at->utc()->format('Y-m-d H:i').' UTC' }}</dd></div>
  <div><dt>Count</dt><dd>{{ $incident->count }}</dd></div>
  <div><dt>First seen</dt><dd>{{ $incident->first_seen->utc()->format('Y-m-d H:i') }} UTC</dd></div>
  <div><dt>Last seen</dt><dd>{{ $incident->last_seen->utc()->format('Y-m-d H:i') }} UTC</dd></div>
  @if ($incident->fix_commit_sha)<div><dt>Fixed in</dt><dd><code>{{ substr($incident->fix_commit_sha, 0, 10) }}</code></dd></div>@endif
</dl>

<h2>Suspect code</h2>
@if ($confidence === 'exact')<p class="muted">The error named this commit.</p>
@elseif ($confidence === 'inferred')<p class="muted">Commit inferred from the deployment that was live at that time.</p>
@elseif ($confidence === 'ambiguous')<p class="warn">The error happened during a deployment. Any of these commits may be the one that ran.</p>
@endif
@if ($incident->evidence === null)<p class="muted">Not collected yet. Reload in a moment.</p>@endif
@if ($incident->evidence['note'] ?? null)<p class="warn">{{ $incident->evidence['note'] }}</p>@endif
@foreach ($incident->evidence['places'] ?? [] as $place)
@php($location = $place['path'].($place['line'] ? ":{$place['line']}" : ''))
<section class="place">
  <h3>
    @if ($place['line_url'])<a href="{{ $place['line_url'] }}" rel="noreferrer">{{ $location }}</a> at @elseif ($place['path']){{ $location }} at @endif
    @if ($place['commit_url'])<a href="{{ $place['commit_url'] }}" rel="noreferrer"><code>{{ substr($place['commit'], 0, 10) }}</code></a>@else<code>{{ substr($place['commit'], 0, 10) }}</code>@endif
  </h3>
  @if ($place['code'])
  <pre>@foreach ($place['code'] as $line)<span class="line{{ $line['number'] === $place['line'] ? ' hit' : '' }}"><i>{{ $line['number'] }}</i>{{ $line['text'] }}
</span>@endforeach</pre>
  @endif
  @if ($place['recent_commits'])
  <h4>Recent changes to this file</h4>
  <ul>
  @foreach ($place['recent_commits'] as $commit)<li><code>{{ substr($commit['sha'], 0, 10) }}</code> {{ $commit['subject'] }} <span class="muted">{{ $commit['author'] }}, {{ substr($commit['date'], 0, 10) }}</span></li>@endforeach
  </ul>
  @endif
</section>
@endforeach

@if ($fix = $incident->fix)
<h2>Automatic fix</h2>
<p @class(['warn' => in_array($fix->status, ['no_fix', 'no_help', 'error', 'closed'])])>{{ $fix->label() }}.</p>
@if ($fix->request_url)<p><a href="{{ $fix->request_url }}" rel="noreferrer">Review the draft</a></p>
@elseif ($fix->branch)<p>Branch <code>{{ $fix->branch }}</code></p>@endif
@if ($fix->cause)<p><strong>Cause:</strong> {{ $fix->cause }}</p>@endif
@if ($fix->summary)<p><strong>{{ $fix->diff ? 'Fix' : 'Result' }}:</strong> {{ $fix->summary }}</p>@endif
@if ($fix->diff)
<p class="muted">Checked: the new test fails without the fix, all tests pass with it, and the existing tests pass unchanged.</p>
<details open><summary>Changes</summary>
<pre>@foreach (explode("\n", $fix->diff) as $line)<span @class(['line', 'plain', 'added' => str_starts_with($line, '+') && ! str_starts_with($line, '+++'), 'removed' => str_starts_with($line, '-') && ! str_starts_with($line, '---')])>{{ $line }}
</span>@endforeach</pre>
</details>
@endif
@if ($fix->input_tokens)<p class="muted">Written by {{ $fix->model }} with {{ number_format($fix->input_tokens + $fix->output_tokens) }} tokens.</p>@endif
@endif

@if ($signal?->frames)
<details>
  <summary>Stack trace ({{ count($signal->frames) }} frames, latest call first)</summary>
  <ol class="frames">
  @foreach ($signal->frames as $frame)<li @class(['muted' => ! $frame->inApp])>{{ $frame->file }}@if ($frame->line):{{ $frame->line }}@endif @if ($frame->function) in <code>{{ $frame->function }}</code>@endif</li>@endforeach
  </ol>
</details>
@endif
@if ($signal?->url)<p><a href="{{ $signal->url }}" rel="noreferrer">Open the latest event in its source</a></p>@endif

@if ($incident->notifications->isNotEmpty())
<h2>Notifications</h2>
<ul>@foreach ($incident->notifications as $n)<li>{{ $n->channel }}: {{ $n->status }}@if ($n->last_error) <span class="muted">({{ $n->last_error }})</span>@endif</li>@endforeach</ul>
@endif

@if ($incident->status === 'open')
<h2>Resolve</h2>
<form method="post" action="/incidents/{{ $incident->id }}/resolve">
  @csrf
  <label>Fix commit (optional) <input name="fix_commit" placeholder="SHA or branch" autocomplete="off"></label>
  <button>Mark as resolved</button>
  <p class="muted">With a fix commit, errors from servers still running older code do not count as a regression.</p>
</form>
@endif
@endsection
