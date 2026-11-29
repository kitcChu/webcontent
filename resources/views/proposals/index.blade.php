<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>WebContent — agent proposals</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body { font-family: -apple-system, "Segoe UI", Roboto, sans-serif; margin: 2rem auto; max-width: 960px; padding: 0 1rem; color: #1f2937; }
        h1 { font-size: 1.4rem; }
        table { border-collapse: collapse; width: 100%; font-size: .9rem; }
        th, td { border: 1px solid #e5e7eb; padding: .5rem .6rem; text-align: left; vertical-align: top; }
        th { background: #f9fafb; }
        .badge { display: inline-block; padding: .1rem .45rem; border-radius: .3rem; font-size: .75rem; font-weight: 600; }
        .add { background: #d1fae5; color: #065f46; }
        .update { background: #dbeafe; color: #1e40af; }
        .remove { background: #fee2e2; color: #991b1b; }
        .pending { color: #92400e; }
        .applied { color: #065f46; }
        .rejected { color: #6b7280; }
        a.btn, button { display: inline-block; padding: .3rem .7rem; border-radius: .35rem; text-decoration: none; font-size: .8rem; border: 0; cursor: pointer; }
        .approve { background: #059669; color: #fff; }
        .discard { background: #9ca3af; color: #fff; }
        .alert { padding: .6rem .8rem; border-radius: .35rem; margin-bottom: 1rem; }
        .alert-success { background: #d1fae5; } .alert-error { background: #fee2e2; }
        .muted { color: #6b7280; font-size: .8rem; }
        .panel { border: 1px solid #e5e7eb; border-radius: .5rem; padding: .9rem 1rem; margin-bottom: 1.5rem; background: #fcfcfd; }
        .panel h2 { font-size: 1rem; margin: 0 0 .3rem; }
        .panel textarea { width: 100%; box-sizing: border-box; min-height: 5.5rem; font: inherit; font-size: .88rem; padding: .5rem .6rem; border: 1px solid #d1d5db; border-radius: .35rem; }
        .panel .actions { margin-top: .6rem; display: flex; gap: .6rem; align-items: center; flex-wrap: wrap; }
        .save { background: #2563eb; color: #fff; }
        .reset { background: #f3f4f6; color: #374151; border: 1px solid #d1d5db; }
        .tag { display: inline-block; padding: .05rem .4rem; border-radius: .25rem; font-size: .72rem; font-weight: 600; background: #e5e7eb; color: #374151; }
        .tag.db { background: #dbeafe; color: #1e40af; }
        .status { margin: 0 0 1.25rem; }
    </style>
</head>
<body>
<h1>🤖 WebContent — agent proposals</h1>

@if ($success ?? false)<div class="alert alert-success">{{ $success }}</div>@endif
@if ($error ?? false)<div class="alert alert-error">{{ $error }}</div>@endif

<p class="muted status">
    AI model <code>{{ config('webcontent.ai.model') }}</code>
    &nbsp;·&nbsp; Web search:
    @if ($searchProviders === [])
        <span class="tag">off</span>
    @else
        @foreach ($searchProviders as $provider)<span class="tag db">{{ $provider }}</span> @endforeach
    @endif
    &nbsp;·&nbsp; Schedule <code>{{ config('webcontent.agent.schedule_enabled') ? config('webcontent.agent.cron') : 'off' }}</code>
    &nbsp;·&nbsp; Max <code>{{ config('webcontent.agent.max_pages_per_run') }}</code> pages/run
</p>

<section class="panel">
    <h2>Discovery topics
        <span class="tag {{ $topicsSource === 'database' ? 'db' : '' }}">{{ $topicsSource === 'database' ? 'edited here' : 'from .env default' }}</span>
    </h2>
    <p class="muted" style="margin:.1rem 0 .6rem">
        One topic per line. Each run, the agent web-searches these to propose <b>new</b> pages
        (it is shown what it already proposed, so topics are not repeated).
        An empty list switches discovery off.
    </p>
    <form method="post" action="{{ route('webcontent.proposals.topics') }}">
        @csrf
        @method('PUT')
        <textarea name="topics" rows="4" placeholder="UK self storage market prices 2026&#10;Hong Kong relocation regulations update">{{ implode("\n", $topics) }}</textarea>
        <div class="actions">
            <button type="submit" class="save">Save topics</button>
            <span class="muted">{{ count($topics) }} topic{{ count($topics) === 1 ? '' : 's' }} · max {{ \Kit\WebContent\Services\DiscoveryTopics::MAX_TOPICS }}</span>
        </div>
    </form>
    @if ($topicsSource === 'database')
        <div class="actions">
            <form method="post" action="{{ route('webcontent.proposals.topics.reset') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="reset">Reset to .env default</button>
            </form>
            @if ($defaultTopics !== [])
                <span class="muted">default: {{ implode(' · ', $defaultTopics) }}</span>
            @endif
        </div>
    @endif
</section>

<table>
    <thead>
    <tr>
        <th>When</th><th>Action</th><th>Slug</th><th>Rationale</th>
        <th>Conf.</th><th>Sources</th><th>Status</th><th></th>
    </tr>
    </thead>
    <tbody>
    @forelse ($proposals as $proposal)
        <tr>
            <td class="muted">{{ $proposal->created_at?->format('Y-m-d H:i') }}</td>
            <td><span class="badge {{ $proposal->action }}">{{ strtoupper($proposal->action) }}</span></td>
            <td>{{ $proposal->slug }}<br><span class="muted">{{ $proposal->title }}</span></td>
            <td>{{ Str::limit($proposal->rationale, 220) }}
                @if ($proposal->sources)
                    <br><span class="muted">{{ collect($proposal->sources)->pluck('url')->implode(', ') }}</span>
                @endif
            </td>
            <td>{{ $proposal->confidence !== null ? round((float) $proposal->confidence, 2) : '—' }}</td>
            <td>{{ collect($proposal->sources ?? [])->count() }}</td>
            <td class="{{ $proposal->status }}">{{ $proposal->status }}</td>
            <td>
                @if ($proposal->status === 'pending')
                    <a class="btn approve" href="{{ ($approveUrl)($proposal) }}">Approve</a>
                    <a class="btn discard" href="{{ ($discardUrl)($proposal) }}">Discard</a>
                @elseif ($proposal->applied_at)
                    <span class="muted">{{ $proposal->applied_at->format('Y-m-d H:i') }}</span>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="8">No proposals yet. The agent runs via <code>webcontent:research</code>.</td></tr>
    @endforelse
    </tbody>
</table>

{{ $proposals->links() }}
</body>
</html>
