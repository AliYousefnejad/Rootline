<?php

namespace Tests\Unit\Git;

use App\Modules\Git\Credential;
use App\Modules\Git\GitException;
use App\Modules\Git\GitHost;
use App\Modules\Git\MergeRequests;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MergeRequestsTest extends TestCase
{
    private function for(GitHost $host, string $url): MergeRequests
    {
        Http::preventStrayRequests();

        return new MergeRequests($host, $url, new Credential('x', 'the-token'));
    }

    public function test_github(): void
    {
        Http::fake([
            'https://api.github.com/repos/o/r/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7'], 201),
            'https://api.github.com/repos/o/r/pulls/7' => Http::sequence()
                ->push(['state' => 'open', 'merged' => false, 'merge_commit_sha' => str_repeat('b', 40)])
                ->push(['state' => 'closed', 'merged' => true, 'merge_commit_sha' => str_repeat('a', 40)])
                ->push(['state' => 'closed', 'merged' => false]),
        ]);
        $requests = $this->for(GitHost::Github, 'git@github.com:o/r.git');
        $this->assertSame(['number' => 7, 'url' => 'https://github.com/o/r/pull/7'], $requests->open('rootline/fix-1', 'main', 't', 'b'));
        Http::assertSent(fn ($r) => $r['draft'] === true && $r['head'] === 'rootline/fix-1' && $r->hasHeader('Authorization', 'Bearer the-token'));
        $this->assertSame(['state' => 'open', 'sha' => null], $requests->status(7));
        $this->assertSame(['state' => 'merged', 'sha' => str_repeat('a', 40)], $requests->status(7));
        $this->assertSame(['state' => 'closed', 'sha' => null], $requests->status(7));
    }

    public function test_github_without_drafts(): void
    {
        Http::fakeSequence()->push(['message' => 'Draft pull requests are not supported in this repository.'], 422)
            ->push(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7'], 201);
        $this->assertSame(7, $this->for(GitHost::Github, 'https://github.com/o/r')->open('b', 'main', 't', 'b')['number']);
        Http::assertSent(fn ($r) => $r['title'] === '[Draft] t' && ! isset($r['draft']));
    }

    public function test_self_hosted_gitlab_with_groups(): void
    {
        Http::fake([
            'https://git.example.com/api/v4/projects/a%2Fb%2Fr/merge_requests' => Http::response(['iid' => 3, 'web_url' => 'https://git.example.com/a/b/r/-/merge_requests/3'], 201),
            'https://git.example.com/api/v4/projects/a%2Fb%2Fr/merge_requests/3' => Http::response(['state' => 'merged', 'merge_commit_sha' => null, 'squash_commit_sha' => str_repeat('c', 40)]),
        ]);
        $requests = $this->for(GitHost::Gitlab, 'ssh://git@git.example.com:2222/a/b/r.git');
        $this->assertSame(3, $requests->open('b', 'main', 't', 'b')['number']);
        Http::assertSent(fn ($r) => $r['title'] === 'Draft: t' && $r->hasHeader('PRIVATE-TOKEN', 'the-token'));
        $this->assertSame(['state' => 'merged', 'sha' => str_repeat('c', 40)], $requests->status(3));
    }

    public function test_errors_do_not_contain_the_token(): void
    {
        Http::fake(['*' => Http::response('no access for the-token', 403)]);
        $this->expectException(GitException::class);
        $this->expectExceptionMessage('403: no access for [redacted]');
        $this->for(GitHost::Github, 'https://github.com/o/r')->status(1);
    }
}
