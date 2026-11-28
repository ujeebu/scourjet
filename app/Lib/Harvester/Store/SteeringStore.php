<?php
namespace App\Lib\Harvester\Store;

use App\DataStores\SteeringDataStore;
use App\Lib\Harvester\Steering\SteeringProfile;

final class SteeringStore
{
    public function __construct(private readonly string $job) {}

    public function load(): SteeringProfile
    {
        $rows = (new SteeringDataStore())->find(['job' => $this->job], 1, 0, 'version', 'desc');
        foreach ($rows as $r) {
            $data = json_decode((string) ($r['profile'] ?? '{}'), true) ?: [];
            return SteeringProfile::fromArray($data);
        }
        return SteeringProfile::empty();
    }

    public function save(SteeringProfile $profile): void
    {
        $rows = (new SteeringDataStore())->find(['job' => $this->job], 1, 0, 'version', 'desc');
        $version = 1;
        foreach ($rows as $r) {
            $version = (int) ($r['version'] ?? 0) + 1;
        }
        (new SteeringDataStore())->save([
            'job' => $this->job, 'version' => $version, 'profile' => json_encode($profile->toArray()),
        ]);
    }
}
