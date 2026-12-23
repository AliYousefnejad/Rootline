<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Modules\Git\GitHost;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('project:create
    {name : a-z, 0-9, - and _}
    {repo : Repository address, HTTPS or SSH}
    {--host=plain : github, gitlab or plain, decides what links look like}
    {--ingest-secret= : Name of the secret that signs webhooks}
    {--deploy-token= : Name of the secret that CI/CD sends}
    {--git-credential= : Name of the read-only access token, for private repositories}
    {--git-username= : User name for the access token, if the server needs one}')]
#[Description('Add a project and check that its repository can be read')]
class CreateProject extends Command
{
    public function handle(): int
    {
        if (GitHost::parse($this->option('host')) === null) {
            $this->error('--host must be github, gitlab or plain.');

            return self::FAILURE;
        }
        $project = new Project([
            'name' => $this->argument('name'),
            'repo_url' => $this->argument('repo'),
            'git_host' => $this->option('host'),
            'git_username' => $this->option('git-username'),
            'git_credential_ref' => $this->option('git-credential'),
            'ingest_secret_ref' => (string) $this->option('ingest-secret'),
            'deploy_token_ref' => (string) $this->option('deploy-token'),
        ]);
        if (Project::where('name', $project->name)->exists()) {
            $this->error('This project exists already.');

            return self::FAILURE;
        }

        // Find mistakes now, not when the first error arrives.
        Settings::secret($project->ingest_secret_ref);
        Settings::secret($project->deploy_token_ref);
        $this->line("Reading {$project->repo_url} ...");
        Settings::mirrors()->sync($project->name, $project->repo_url, Settings::gitCredential($project));

        $project->save();
        $base = rtrim(config('app.url'), '/');
        $this->line("Created project {$project->name}");
        $this->line("Sentry webhook: {$base}/api/ingest/sentry/{$project->name}");
        $this->line("Deployments:    {$base}/api/projects/{$project->name}/deployments");

        return self::SUCCESS;
    }
}
