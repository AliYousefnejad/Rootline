<?php

namespace App\Models;

use App\Modules\Git\GitHost;

class Project extends Record
{
    public function fixesAutomatically(): bool
    {
        return $this->fix_test !== null;
    }

    public function host(): GitHost
    {
        return GitHost::parse($this->git_host) ?? GitHost::Plain;
    }
}
