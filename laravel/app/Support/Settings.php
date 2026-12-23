<?php

namespace App\Support;

use App\Models\Project;
use App\Modules\Ai\Model;
use App\Modules\Ai\ModelFactory;
use App\Modules\Fix\Sandbox;
use App\Modules\Git\Credential;
use App\Modules\Git\Mirrors;
use App\Modules\Notify\Channel;
use App\Modules\Notify\ChannelFactory;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Typed access to config/rootline.php. */
final class Settings
{
    public static function secret(string $name): string
    {
        $value = config('rootline.secrets')[strtolower($name)] ?? '';

        return $value !== ''
            ? $value
            : throw new RuntimeException('The secret ROOTLINE_SECRET_'.strtoupper($name).' is not set');
    }

    public static function mirrors(): Mirrors
    {
        return new Mirrors(config('rootline.git_dir'), config('rootline.allow_local_repos'), Log::driver());
    }

    public static function gitCredential(Project $project): ?Credential
    {
        if ($project->git_credential_ref === null) {
            return null;
        }

        // GitHub and GitLab both accept any non-empty name next to an access token.
        return new Credential($project->git_username ?? 'oauth2', self::secret($project->git_credential_ref));
    }

    /** The token that may push branches and open merge requests. Null without one. */
    public static function fixCredential(Project $project): ?Credential
    {
        return $project->fix_credential_ref === null
            ? null
            : new Credential($project->git_username ?? 'oauth2', self::secret($project->fix_credential_ref));
    }

    public static function ai(): Model
    {
        return ModelFactory::make(config('rootline.ai'));
    }

    public static function sandbox(Project $project): Sandbox
    {
        return app()->makeWith(Sandbox::class, ['image' => $project->fix_image]);
    }

    /** @return list<string> */
    public static function channelNames(): array
    {
        return array_column(config('rootline.notifications'), 'name');
    }

    /** Null when the channel was removed from the config. */
    public static function channel(string $name): ?Channel
    {
        $config = array_find(config('rootline.notifications'), fn (array $c) => $c['name'] === $name);

        return $config ? ChannelFactory::make($config) : null;
    }
}
