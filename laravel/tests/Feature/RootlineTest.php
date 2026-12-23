<?php

namespace Tests\Feature;

use App\Jobs\SendNotification;
use App\Models\CommitGuess;
use App\Models\Deployment;
use App\Models\Incident;
use App\Models\Project;
use App\Models\SignalRecord;
use App\Models\User;
use App\Modules\Signal\Connectors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\HeaderBag;
use Tests\Repo;
use Tests\TestCase;

/** End-to-end: a webhook comes in, we look at what a user would see. Same scenarios as rust/tests/app.rs. */
class RootlineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The mirror folder is named after the project, so every test starts with a clean one.
        config(['rootline.git_dir' => sys_get_temp_dir().'/rootline-git-'.bin2hex(random_bytes(6))]);
        $this->beforeApplicationDestroyed(fn () => app('files')->deleteDirectory(config('rootline.git_dir')));
    }

    private function project(?Repo $repo = null): Project
    {
        return Project::create([
            'name' => 'shop',
            'repo_url' => ($repo ?? new Repo)->path,
            'git_host' => 'github',
            'ingest_secret_ref' => 'test_ingest',
            'deploy_token_ref' => 'test_deploy',
        ]);
    }

    private function event(string $id, ?string $release = null, array $extra = []): string
    {
        return json_encode(['action' => 'triggered', 'data' => ['event' => [
            'event_id' => $id,
            'title' => 'PaymentException: card declined',
            'environment' => 'production',
            'release' => $release,
            'datetime' => now()->toRfc3339String(),
            'web_url' => 'https://sentry.example.com/issues/1/',
            'exception' => ['values' => [[
                'type' => 'PaymentException',
                'value' => 'card declined',
                'stacktrace' => ['frames' => [
                    ['filename' => '/var/www/html/vendor/framework/Router.php', 'function' => 'run', 'lineno' => 5, 'in_app' => false],
                    ['filename' => '/var/www/html/app/Services/Payment.php', 'function' => 'charge', 'lineno' => 10, 'in_app' => true],
                ]],
            ]]],
            ...$extra,
        ]]]);
    }

    private function send(string $body, ?string $signature = null, string $project = 'shop'): TestResponse
    {
        return $this->call('POST', "/api/ingest/sentry/{$project}", server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SENTRY_HOOK_RESOURCE' => 'event_alert',
            'HTTP_SENTRY_HOOK_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, 'test-ingest-secret'),
        ], content: $body);
    }

    private function deployed(Project $project, string $sha, int $started, ?int $finished): void
    {
        Deployment::create([
            'project_id' => $project->id,
            'environment' => 'production',
            'commit_sha' => $sha,
            'status' => $finished === null ? 'started' : 'succeeded',
            'started_at' => now()->addMinutes($started),
            'finished_at' => $finished === null ? null : now()->addMinutes($finished),
        ]);
    }

    private function logIn(): void
    {
        $this->actingAs(User::create(['email' => 'dev@example.com', 'password' => 'a long password']));
    }

    public function test_rejects_unsigned_and_unknown(): void
    {
        $this->project();
        $this->send($this->event('e1'), signature: '')->assertUnauthorized();
        $this->send($this->event('e1'), signature: str_repeat('0', 64))->assertUnauthorized();
        $this->send($this->event('e1'), project: 'no-such-project')->assertUnauthorized();
        $this->post('/api/ingest/unknown/shop')->assertNotFound();
        $this->assertSame(0, SignalRecord::count());
    }

    public function test_repeats_are_counted_and_redeliveries_are_not(): void
    {
        $this->project();
        foreach (range(0, 19) as $n) {
            $this->send($this->event("e{$n}"))->assertStatus(202);
        }
        $this->send($this->event('e0'))->assertStatus(202); // Sentry delivers the first one again

        $this->assertSame([20], Incident::pluck('count')->all());
    }

    public function test_a_job_that_runs_twice_counts_once(): void
    {
        $this->project();
        Queue::fake();
        $this->send($this->event('e1'));
        $row = SignalRecord::sole();
        foreach (range(1, 2) as $_) {
            Incident::record($row, $row->signal(), CommitGuess::unknown(), null, ['a', 'b']);
        }

        $this->assertSame(1, Incident::sole()->count);
        $this->assertCount(2, Incident::sole()->notifications);
    }

    public function test_shows_the_code_of_the_released_commit(): void
    {
        $repo = new Repo;
        $old = $repo->commit('old');
        $repo->commit('new');
        $this->project($repo);
        $this->send($this->event('e1', $old));

        $this->assertSame('exact', SignalRecord::sole()->commit_confidence);
        $evidence = Incident::sole()->evidence;
        $this->assertNull($evidence['note']);
        $place = $evidence['places'][0];
        $this->assertSame([$old, Repo::FILE, 10], [$place['commit'], $place['path'], $place['line']]);
        $this->assertContainsEquals(['number' => 10, 'text' => 'line 10 old'], $place['code']);
        $this->assertCount(1, $place['recent_commits'], 'newer commits were not deployed');
    }

    public function test_an_error_during_a_deployment_is_ambiguous(): void
    {
        $repo = new Repo;
        [$old, $new] = [$repo->commit('old'), $repo->commit('new')];
        $project = $this->project($repo);
        $this->deployed($project, $old, -60, -59);
        $this->deployed($project, $new, -1, null);
        $this->send($this->event('e1'));

        $signal = SignalRecord::sole();
        $this->assertSame(['ambiguous', null], [$signal->commit_confidence, $signal->commit_sha]);
        $this->assertSame([$old, $new], array_column(Incident::sole()->evidence['places'], 'commit'));
        $this->logIn();
        $this->get('/incidents/'.Incident::sole()->id)->assertOk()->assertSee('happened during a deployment');
    }

    public function test_a_return_after_resolving_is_a_linked_regression(): void
    {
        $this->project();
        $this->send($this->event('e1'));
        $first = Incident::sole();
        $this->logIn();
        $this->post("/incidents/{$first->id}/resolve")->assertRedirect("/incidents/{$first->id}");
        $this->travel(1)->minutes();
        $this->send($this->event('e2'));

        $this->assertSame('resolved', $first->fresh()->status);
        $second = Incident::latest('id')->first();
        $this->assertSame(['open', $first->id], [$second->status, $second->regression_of]);
    }

    public function test_an_error_from_before_resolving_that_arrives_late_is_not_a_regression(): void
    {
        $this->project();
        $this->send($this->event('e1'));
        Incident::sole()->resolve(null);
        $this->send($this->event('e2', extra: ['datetime' => now()->subMinutes(5)->toRfc3339String()]));

        $this->assertSame(2, Incident::sole()->count);
    }

    public function test_old_code_still_running_is_not_a_regression(): void
    {
        $repo = new Repo;
        $old = $repo->commit('old');
        $this->project($repo);
        $this->send($this->event('e1', $old));
        $fix = $repo->commit('fix'); // newer than the mirror, so resolving has to fetch it
        $this->logIn();
        $incident = Incident::sole();
        $url = "/incidents/{$incident->id}/resolve";

        $this->post($url, ['fix_commit' => str_repeat('f', 40)])->assertStatus(400)->assertSee('not found');
        $this->post($url, ['fix_commit' => substr($fix, 0, 10)])->assertRedirect();
        $this->assertSame($fix, $incident->fresh()->fix_commit_sha);

        $this->travel(1)->minutes();
        $this->send($this->event('e2', $old)); // a server that still runs the old commit
        $this->assertSame(2, Incident::sole()->count);

        $this->send($this->event('e3', $fix)); // the fixed commit fails too: the fix did not work
        $this->assertSame($incident->id, Incident::latest('id')->first()->regression_of);
    }

    public function test_deployments_need_the_token(): void
    {
        $this->project();
        $url = '/api/projects/shop/deployments';
        $report = fn (string $status) => ['environment' => 'production', 'commit_sha' => str_repeat('a', 40), 'status' => $status];
        $this->postJson($url, $report('started'))->assertUnauthorized();

        $this->withToken('test-deploy-token');
        $id = $this->postJson($url, $report('started'))->assertCreated()->json('id');
        $this->postJson($url, $report('succeeded'))->assertCreated()->assertJson(['id' => $id, 'status' => 'succeeded']);
        $this->postJson($url, ['commit_sha' => 'abc'] + $report('started'))->assertStatus(400);
        $this->postJson($url, $report('unknown'))->assertStatus(400);
        $this->postJson($url, ['environment' => ['x']] + $report('started'))->assertStatus(400);
    }

    public function test_pages_need_a_login_and_escape_error_text(): void
    {
        $this->project();
        $this->send($this->event('e1', extra: ['title' => '<script>alert(1)</script>']));
        $page = '/incidents/'.Incident::sole()->id;

        foreach (['/', $page] as $url) {
            $this->get($url)->assertRedirect('/sign-in');
        }
        $this->post("{$page}/resolve")->assertRedirect('/sign-in');
        $this->assertSame('open', Incident::sole()->status);

        $this->logIn();
        foreach (['/', $page] as $url) {
            $this->get($url)->assertOk()->assertSee('<script>alert(1)')->assertDontSee('<script>', escape: false);
        }
    }

    public function test_signing_in_needs_the_right_password_and_is_limited(): void
    {
        User::create(['email' => 'dev@example.com', 'password' => 'a long password']);
        $try = fn (string $password) => $this->post('/sign-in', ['email' => 'Dev@example.com', 'password' => $password]);

        $try('wrong')->assertUnauthorized();
        $this->assertGuest();
        $try('a long password')->assertRedirect('/');
        $this->assertAuthenticated();

        $this->post('/sign-out')->assertRedirect('/sign-in');
        $this->assertGuest();
        foreach (range(1, 5) as $_) {
            $try('wrong')->assertUnauthorized();
        }
        $try('a long password')->assertStatus(429);
    }

    public function test_a_new_incident_reaches_every_configured_channel_once(): void
    {
        config(['rootline.notifications' => [
            ['type' => 'webhook', 'name' => 'good', 'url' => 'https://good.example.com/hook'],
            ['type' => 'webhook', 'name' => 'bad', 'url' => 'https://bad.example.com/hook'],
        ]]);
        Http::fake(['good.example.com/*' => Http::response(), 'bad.example.com/*' => Http::response('no', 404)]);
        $this->project();
        $this->send($this->event('e1'));
        $this->send($this->event('e2'));

        $incident = Incident::sole();
        $this->assertSame(['good' => 'sent', 'bad' => 'failed'], $incident->notifications->pluck('status', 'channel')->all());
        SendNotification::dispatchSync($incident->notifications[0]->id); // the job runs again
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['project'] === 'shop' && str_ends_with($r['url'], "/incidents/{$incident->id}"));
    }

    public function test_sweep_picks_up_what_was_never_queued(): void
    {
        $body = $this->event('e1');
        $signal = Connectors::find('sentry')->parse(new HeaderBag(['Sentry-Hook-Resource' => 'event_alert']), $body);
        SignalRecord::store($this->project()->id, 'sentry', $signal);
        SignalRecord::query()->update(['received_at' => now()->subMinutes(5)]);
        $this->artisan('sweep')->assertSuccessful();

        $this->assertSame(1, Incident::sole()->count);
    }
}
