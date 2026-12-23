<?php

namespace Tests\Unit;

use App\Models\Deployment;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The cases live in /spec, because every version of Rootline must pass them. */
class GuessCommitTest extends TestCase
{
    public static function cases(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../../../spec/commits.json'), true) as $case) {
            yield $case['name'] => [$case['deployments'], $case['at'], $case['output']];
        }
    }

    #[DataProvider('cases')]
    public function test_spec(array $deployments, int $at, array $output): void
    {
        $time = fn (?int $minute) => $minute === null ? null : CarbonImmutable::createFromTimestampUTC(1_800_000_000 + $minute * 60);
        $rows = [];
        foreach ($deployments as $i => [$sha, $started, $finished, $status]) {
            $rows[] = new Deployment([
                'id' => $i + 1, 'commit_sha' => $sha, 'status' => $status,
                'started_at' => $time($started), 'finished_at' => $time($finished),
            ]);
        }

        $guess = Deployment::guess($rows, $time($at));

        $this->assertSame($output, [$guess->confidence, ...$guess->candidates]);
    }
}
