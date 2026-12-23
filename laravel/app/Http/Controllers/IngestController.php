<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessSignal;
use App\Models\Project;
use App\Models\SignalRecord;
use App\Modules\Signal\Connectors;
use App\Modules\Signal\InvalidPayload;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Receives webhooks. Does as little as possible: Sentry expects an answer within one second. */
class IngestController
{
    public function __invoke(Request $request, string $source, string $project): Response
    {
        $connector = Connectors::find($source) ?? abort(404);
        // An unknown project gets the same answer as a bad signature, so names cannot be probed.
        $project = Project::firstWhere('name', $project) ?? abort(401);

        $body = $request->getContent();
        $secret = Settings::secret($project->ingest_secret_ref);
        abort_unless($connector->verify($request->headers, $body, $secret), 401);

        try {
            $signal = $connector->parse($request->headers, $body);
        } catch (InvalidPayload $e) {
            abort(400, $e->getMessage());
        }
        if ($signal === null) {
            return response()->noContent(200); // valid, but not an error report
        }

        $id = SignalRecord::store($project->id, $connector->name(), $signal);
        if ($id !== null) {
            // Already saved, so a queue problem must not make the sender think it failed.
            rescue(fn () => ProcessSignal::dispatch($id));
        }

        return response()->noContent(202);
    }
}
