<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Modules\Fix\Workspace;
use App\Modules\Git\GitException;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('project:fix
    {name : The project}
    {--image= : Docker image that can run the tests, for example composer:2}
    {--setup= : Command that installs the dependencies, runs with network}
    {--test= : Command that runs the tests, runs without network}
    {--credential= : Name of a token that may push branches and open merge requests}
    {--branch= : Branch to fix, normally the default branch}
    {--off : Turn automatic fixes off}')]
#[Description('Turn on automatic fixes for a project, after checking that its tests can run')]
class ProjectFix extends Command
{
    public function handle(): int
    {
        $project = Project::where('name', $this->argument('name'))->firstOrFail();
        if ($this->option('off')) {
            $project->update(['fix_test' => null]);
            $this->line("Automatic fixes are off for {$project->name}.");

            return self::SUCCESS;
        }
        if (blank($this->option('image')) || blank($this->option('test'))) {
            $this->error('--image and --test are needed.');

            return self::FAILURE;
        }
        $project->fill([
            'fix_image' => $this->option('image'),
            'fix_setup' => $this->option('setup'),
            'fix_test' => $this->option('test'),
            'fix_branch' => $this->option('branch'),
            'fix_credential_ref' => $this->option('credential'),
        ]);
        Settings::ai(); // complains when the model is not set
        Settings::fixCredential($project);

        $mirrors = Settings::mirrors();
        $mirrors->sync($project->name, $project->repo_url, Settings::gitCredential($project));
        $branch = $project->fix_branch ?? $mirrors->defaultBranch($project->name);
        $sha = $mirrors->resolve($project->name, $branch) ?? throw new GitException("the branch {$branch} does not exist");

        $this->line("Running the tests of {$branch} in {$project->fix_image} ...");
        $workspace = new Workspace($mirrors->snapshot($project->name, $sha), Settings::sandbox($project), $project->fix_setup, $project->fix_test);
        $result = $workspace->test();
        if (! $result->passed()) {
            $this->line($result->output);
            $this->error('The tests do not pass, so a fix could not be proven. Nothing was changed.');

            return self::FAILURE;
        }
        $project->save();
        $this->line("Automatic fixes are on for {$project->name}: at most ".config('rootline.fixes.per_day').' per day, always as a draft for you to review.');

        return self::SUCCESS;
    }
}
