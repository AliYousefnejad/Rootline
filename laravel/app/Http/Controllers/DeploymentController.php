<?php

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Project;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** CI/CD reports deployments here. */
class DeploymentController
{
    public function __invoke(Request $request, string $project): JsonResponse
    {
        $project = Project::firstWhere('name', $project) ?? abort(401);
        $expected = Settings::secret($project->deploy_token_ref);
        abort_unless(hash_equals($expected, (string) $request->bearerToken()), 401);

        [$environment, $sha, $status] = array_map(
            fn (string $key) => is_string($value = $request->json($key)) ? trim($value) : '',
            ['environment', 'commit_sha', 'status'],
        );
        abort_unless(Deployment::isFullSha($sha), 400, 'commit_sha must be the full commit SHA');
        abort_if($environment === '' || strlen($environment) > 100, 400, 'environment must have 1 to 100 characters');
        abort_unless(in_array($status, ['started', 'succeeded', 'failed'], true), 400, 'status must be started, succeeded or failed');

        $saved = Deployment::report($project->id, $environment, strtolower($sha), $status);

        return response()->json($saved->only(['id', 'environment', 'commit_sha', 'status']), 201);
    }
}
