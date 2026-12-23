<?php

namespace App\Modules\Git;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/** Opens and follows draft pull requests (GitHub) and merge requests (GitLab). It never merges. */
final readonly class MergeRequests
{
    private string $base;

    private string $path;

    public function __construct(private GitHost $host, string $repoUrl, #[SensitiveParameter] private Credential $credential)
    {
        $remote = RemoteUrl::parse($repoUrl);
        $origin = $remote->scheme === 'ssh' ? "https://{$remote->host}" : $remote->origin();
        $this->path = preg_replace('~\.git\z~', '', rtrim($remote->path, '/'));
        $this->base = match ($host) {
            GitHost::Github => $remote->host === 'github.com' ? 'https://api.github.com' : "{$origin}/api/v3",
            GitHost::Gitlab => "{$origin}/api/v4",
            GitHost::Plain => throw new GitException('invalid input: this git host has no merge requests'),
        };
    }

    /** @return array{number: int, url: string} */
    public function open(string $branch, string $target, string $title, string $body): array
    {
        if ($this->host === GitHost::Gitlab) {
            $reply = $this->send('post', $this->url(), [
                'source_branch' => $branch, 'target_branch' => $target, 'title' => "Draft: {$title}", 'description' => $body,
            ]);

            return self::opened($reply, 'iid', 'web_url');
        }
        $data = ['head' => $branch, 'base' => $target, 'title' => $title, 'body' => $body];
        try {
            $reply = $this->send('post', $this->url(), $data + ['draft' => true]);
        } catch (GitException $e) {
            // Private repositories on the free plan have no drafts.
            if (! str_contains(strtolower($e->getMessage()), 'draft')) {
                throw $e;
            }
            $reply = $this->send('post', $this->url(), ['title' => "[Draft] {$title}"] + $data);
        }

        return self::opened($reply, 'number', 'html_url');
    }

    /** @return array{state: 'open'|'merged'|'closed', sha: ?string} The commit that brought the change in. */
    public function status(int $number): array
    {
        $reply = $this->send('get', $this->url()."/{$number}");
        $merged = $this->host === GitHost::Gitlab ? $reply->json('state') === 'merged' : $reply->json('merged') === true;
        // GitLab: a merge commit, a squash commit, or a plain fast-forward.
        $sha = $this->host === GitHost::Gitlab
            ? $reply->json('merge_commit_sha') ?? $reply->json('squash_commit_sha') ?? $reply->json('sha')
            : $reply->json('merge_commit_sha');

        return [
            'state' => $merged ? 'merged' : ($reply->json('state') === 'closed' ? 'closed' : 'open'),
            'sha' => $merged && is_string($sha) && Validate::isHex($sha) ? $sha : null,
        ];
    }

    private function url(): string
    {
        return $this->host === GitHost::Gitlab
            ? "{$this->base}/projects/".rawurlencode($this->path).'/merge_requests'
            : "{$this->base}/repos/{$this->path}/pulls";
    }

    private static function opened(Response $reply, string $number, string $url): array
    {
        [$number, $url] = [$reply->json($number), $reply->json($url)];
        if (! is_int($number) || ! is_string($url) || ! preg_match('~^https?://~', $url)) {
            throw new GitException('the git host gave an unexpected answer');
        }

        return ['number' => $number, 'url' => $url];
    }

    private function send(string $method, string $url, array $data = []): Response
    {
        try {
            $reply = $this->client()->$method($url, $data);
        } catch (Throwable) {
            throw new GitException('the git host did not answer');
        }
        if (! $reply->successful()) {
            $text = str_replace($this->credential->token, '[redacted]', $reply->body());
            throw new GitException('the git host answered '.$reply->status().': '.Text::utf8(trim($text), 300));
        }

        return $reply;
    }

    private function client(): PendingRequest
    {
        $client = Http::acceptJson()->withUserAgent('rootline')->withoutRedirecting()->connectTimeout(5)->timeout(30);

        return $this->host === GitHost::Gitlab
            ? $client->withHeader('PRIVATE-TOKEN', $this->credential->token)
            : $client->withToken($this->credential->token);
    }
}
