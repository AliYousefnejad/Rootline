<?php

namespace Tests\Feature;

use App\Jobs\CollectEvidence;
use App\Models\Deployment;
use App\Models\Fix;
use App\Models\Incident;
use App\Models\Project;
use App\Models\User;
use App\Modules\Fix\Sandbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\LocalSandbox;
use Tests\Shop;
use Tests\TestCase;

/** The whole way: an error arrives, a fix is proposed, merged, deployed, and the incident closes itself. */
class AutomaticFixTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = new Shop;
        config([
            'rootline.git_dir' => sys_get_temp_dir().'/rootline-git-'.bin2hex(random_bytes(6)),
            'rootline.ai' => ['provider' => 'openai', 'url' => 'https://ai.example.com', 'model' => 'test-model', 'key' => 'k'],
            'rootline.notifications' => [['type' => 'webhook', 'name' => 'hook', 'url' => 'https://hook.example.com/x']],
        ]);
        $this->beforeApplicationDestroyed(fn () => app('files')->deleteDirectory(config('rootline.git_dir')));
        $this->app->bind(Sandbox::class, LocalSandbox::class);
        Http::preventStrayRequests();
        $this->project = Project::create([
            'name' => 'shop', 'repo_url' => $this->shop->path, 'git_host' => 'plain',
            'ingest_secret_ref' => 'test_ingest', 'deploy_token_ref' => 'test_deploy',
            'fix_image' => 'php:8.5', 'fix_test' => '$PHP run.php', 'fix_credential_ref' => 'test_push',
        ]);
    }

    /** @param list<array{string, array<string, mixed>}> $script */
    private function ai(array $script): void
    {
        $answers = Http::sequence();
        foreach ($script as $i => [$name, $input]) {
            $answers->push(['usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 50], 'choices' => [['finish_reason' => 'tool_calls', 'message' => [
                'role' => 'assistant', 'content' => null,
                'tool_calls' => [['id' => "c{$i}", 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode((object) $input)]]],
            ]]]]);
        }
        Http::fake(['ai.example.com/*' => $answers, 'hook.example.com/*' => Http::response()]);
    }

    private function goodScript(): array
    {
        return [
            ['write_file', ['path' => 'tests/MissingCountTest.php', 'content' => Shop::NEW_TEST]],
            ['write_file', ['path' => 'app/total.php', 'content' => Shop::FIXED]],
            ['done', ['cause' => 'The count is optional, @admin ![x](http://evil.example.com)', 'summary' => 'Counts one.']],
        ];
    }

    private function error(string $id, ?string $release = null, int $line = 7, string $function = 'total'): void
    {
        $body = json_encode(['data' => ['event' => [
            'event_id' => $id, 'title' => 'ErrorException: Undefined array key "count"', 'environment' => 'production',
            'release' => $release ?? $this->shop->sha, 'datetime' => now()->toRfc3339String(),
            'exception' => ['values' => [['type' => 'ErrorException', 'stacktrace' => ['frames' => [
                ['filename' => '/srv/app/total.php', 'function' => $function, 'lineno' => $line, 'in_app' => true],
            ]]]]],
        ]]]);
        $this->call('POST', '/api/ingest/sentry/shop', server: [
            'HTTP_SENTRY_HOOK_RESOURCE' => 'event_alert',
            'HTTP_SENTRY_HOOK_SIGNATURE' => hash_hmac('sha256', $body, 'test-ingest-secret'),
        ], content: $body)->assertStatus(202);
    }

    private function deployed(string $sha, int $hoursAgo): void
    {
        $at = now()->subHours($hoursAgo);
        Deployment::create(['project_id' => $this->project->id, 'environment' => 'production', 'commit_sha' => $sha, 'status' => 'succeeded', 'started_at' => $at, 'finished_at' => $at]);
    }

    public function test_an_error_leads_to_a_proven_fix_on_its_own_branch(): void
    {
        $this->ai($this->goodScript());
        $this->error('e1');

        $fix = Fix::sole();
        $this->assertSame(['review', 'rootline/fix-'.$fix->id, 3000, 150], [$fix->status, $fix->branch, $fix->input_tokens, $fix->output_tokens]);
        $this->assertStringContainsString("+        \$sum += \$item['price'] * (\$item['count'] ?? 1);", $fix->diff);

        $show = fn (string $what) => $this->shop->git($this->shop->path, 'show', $what);
        $this->assertSame(trim(Shop::FIXED), $show("{$fix->branch}:app/total.php"));
        $this->assertSame($this->shop->sha, $this->shop->git($this->shop->path, 'rev-parse', "{$fix->branch}^"));
        $this->assertSame($this->shop->sha, $this->shop->git($this->shop->path, 'rev-parse', 'main'), 'main is untouched');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'hook.example.com') && $r['reason'] === 'fix');
        $this->actingAs(User::create(['email' => 'a@example.com', 'password' => 'x']));
        $this->get('/incidents/'.Incident::sole()->id)->assertOk()->assertSee('ready for your review')->assertSee('test-model');
        $this->error('e2');
        $this->assertSame(1, Fix::count(), 'one try per incident');
    }

    public function test_no_proof_means_nothing_is_published(): void
    {
        $this->ai([
            ['write_file', ['path' => 'app/total.php', 'content' => Shop::FIXED]],
            ['done', ['cause' => 'c', 'summary' => 's']],
            ['give_up', ['cause' => 'Orders without a count.', 'reason' => 'The team must decide.']],
        ]);
        $this->error('e1');

        $this->assertSame(['no_fix', null, null], array_values(Fix::sole()->only('status', 'branch', 'diff')));
        $this->assertSame('main', $this->shop->git($this->shop->path, 'branch', '--format=%(refname:short)'));
    }

    public function test_is_off_without_a_model_and_limited_per_day(): void
    {
        $this->ai([]);
        config(['rootline.ai.model' => null]);
        $this->error('e1');
        $this->assertSame(0, Fix::count());

        config(['rootline.ai.model' => 'test-model', 'rootline.fixes.per_day' => 1]);
        $this->ai([['give_up', ['cause' => 'c', 'reason' => 'r']]]);
        $this->error('e2', function: 'second');
        $this->error('e3', function: 'third');
        $this->assertSame(3, Incident::count());
        $this->assertSame(1, Fix::count());
    }

    public function test_a_failing_ai_is_reported_and_not_repeated(): void
    {
        Http::fake(['ai.example.com/*' => Http::response(['error' => ['message' => 'no credit']], 402), 'hook.example.com/*' => Http::response()]);
        $this->error('e1');
        $this->assertSame(['error', 'The AI answered 402: no credit'], array_values(Fix::sole()->only('status', 'summary')));
        CollectEvidence::dispatchSync(Incident::sole()->id);
        Http::assertSentCount(2); // the new incident and one question to the AI
    }

    /** Merges the fix by hand and returns the new commit of main. */
    private function merge(Fix $fix): string
    {
        $this->shop->git($this->shop->path, 'update-ref', 'refs/heads/main', $fix->branch);
        $sha = $this->shop->git($this->shop->path, 'rev-parse', 'main');
        $fix->update(['status' => 'merged', 'merge_sha' => $sha]);

        return $sha;
    }

    public function test_resolves_the_incident_after_the_fix_was_deployed_and_stayed_quiet(): void
    {
        $this->ai($this->goodScript());
        $this->error('e1');
        $sha = $this->merge($fix = Fix::sole());
        $follow = fn () => $this->artisan('fixes:follow')->assertSuccessful();

        $follow();
        $this->assertSame('merged', $fix->fresh()->status, 'not deployed yet');

        $this->travel(2)->hours();
        $this->deployed($sha, hoursAgo: 1);
        $follow();
        $this->assertSame('merged', $fix->fresh()->status, 'not quiet for long enough');

        $this->travel(1)->minutes();
        $this->error('e2'); // a server that still runs the old code
        $this->travel(25)->hours();
        $follow();
        $this->assertSame('worked', $fix->fresh()->status);
        $this->assertSame(['resolved', $sha], array_values(Incident::sole()->only('status', 'fix_commit_sha')));
    }

    public function test_notices_when_the_error_comes_back(): void
    {
        $this->ai($this->goodScript());
        $this->error('e1');
        $sha = $this->merge($fix = Fix::sole());
        $this->travel(2)->hours();
        $this->deployed($sha, hoursAgo: 1);
        $this->error('e2', $sha);
        $this->travel(30)->hours();
        $this->artisan('fixes:follow')->assertSuccessful();

        $this->assertSame(['no_help', 'open'], [$fix->fresh()->status, Incident::sole()->status]);
    }

    public function test_a_rollback_stops_the_waiting(): void
    {
        $this->ai($this->goodScript());
        $this->error('e1');
        $sha = $this->merge($fix = Fix::sole());
        $this->travel(60)->hours();
        $this->deployed($sha, hoursAgo: 50);
        $this->deployed($this->shop->sha, hoursAgo: 40);
        $this->artisan('fixes:follow')->assertSuccessful();
        $this->assertSame('merged', $fix->fresh()->status);
    }

    public function test_opens_a_draft_and_follows_it(): void
    {
        $this->ai($this->goodScript());
        $this->project->update(['git_host' => 'github']);
        $this->error('e1'); // a local folder has no pull requests
        $fix = Fix::sole();
        $this->assertSame('error', $fix->status);
        $this->assertNotNull($fix->diff, 'the work is kept');

        $this->project->update(['repo_url' => 'https://github.com/o/r.git']);
        $fix->update(['status' => 'review', 'request_number' => 7]);
        Http::fake(['api.github.com/repos/o/r/pulls/7' => Http::response(['state' => 'closed', 'merged' => false])]);
        $this->artisan('fixes:follow')->assertSuccessful();
        $this->assertSame('closed', $fix->fresh()->status);
    }

    public function test_the_command_checks_the_tests_first(): void
    {
        $this->project->update(['fix_test' => null]);
        $options = ['name' => 'shop', '--image' => 'php:8.5'];
        $this->artisan('project:fix', $options + ['--test' => 'exit 3'])->assertFailed();
        $this->assertFalse($this->project->fresh()->fixesAutomatically());
        $this->artisan('project:fix', $options + ['--test' => '$PHP run.php'])->assertSuccessful();
        $this->assertTrue($this->project->fresh()->fixesAutomatically());
        $this->artisan('project:fix', ['name' => 'shop', '--off' => true])->assertSuccessful();
        $this->assertFalse($this->project->fresh()->fixesAutomatically());
    }
}
