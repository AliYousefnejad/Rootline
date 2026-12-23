<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\SignalRecord;
use App\Modules\Git\GitException;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class IncidentController
{
    private const int PAGE = 100;

    public function index(Request $request): Response
    {
        $status = $request->query('status') === 'resolved' ? 'resolved' : 'open';

        return response()->view('incidents', [
            'status' => $status,
            'incidents' => Incident::with('project')->where('status', $status)->latest('last_seen')->limit(self::PAGE)->get(),
            'limit' => self::PAGE,
        ]);
    }

    public function show(Incident $incident): Response
    {
        return $this->page($incident);
    }

    public function resolve(Request $request, Incident $incident): RedirectResponse|Response
    {
        if ($incident->status === 'open') {
            $wanted = trim((string) $request->string('fix_commit'));
            $fix = $wanted === '' ? null : $this->findFix($incident, $wanted);
            if ($wanted !== '' && $fix === null) {
                return $this->page($incident, 'That commit was not found in the repository.');
            }
            $incident->resolve($fix);
        }

        return redirect("/incidents/{$incident->id}");
    }

    private function page(Incident $incident, ?string $error = null): Response
    {
        $latest = SignalRecord::latestFor($incident->id);

        return response()->view('incident', [
            'incident' => $incident,
            'signal' => $latest?->signal(),
            'confidence' => $latest?->commit_confidence,
            'error' => $error,
        ], $error === null ? 200 : 400);
    }

    /** Full SHA of the fix. Fetches first if the commit is new. */
    private function findFix(Incident $incident, string $wanted): ?string
    {
        $project = $incident->project;
        $mirrors = Settings::mirrors();
        try {
            $sha = $mirrors->resolve($project->name, $wanted);
        } catch (GitException) {
            $sha = null; // not synced yet
        }
        if ($sha !== null) {
            return $sha;
        }
        try {
            $mirrors->sync($project->name, $project->repo_url, Settings::gitCredential($project));

            return $mirrors->resolve($project->name, $wanted);
        } catch (GitException $e) {
            Log::warning('Could not look up the fix commit', ['project' => $project->name, 'reason' => $e->getMessage()]);

            return null;
        }
    }
}
