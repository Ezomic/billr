<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Client;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;

class IngestExternalTimeEntry
{
    public function handle(
        User $user,
        string $externalSource,
        string $externalRef,
        int $minutes,
        string $spentOn,
        ?string $description,
        bool $billable,
        ?int $billrProjectId,
        ?string $clientName,
        ?string $projectName,
    ): TimeEntry {
        $workspace = $user->requireCurrentWorkspace();

        $project = $billrProjectId !== null
            ? Project::where('workspace_id', $workspace->id)->findOrFail($billrProjectId)
            : $this->resolveProject($workspace->id, $clientName ?? '', $projectName ?? '');

        $startedAt = CarbonImmutable::parse($spentOn)->startOfDay();

        $entry = TimeEntry::firstOrNew([
            'user_id' => $user->id,
            'external_source' => $externalSource,
            'external_ref' => $externalRef,
        ]);

        if ($entry->exists) {
            $this->abortIfNotUpdatable($entry, $workspace->id);
        }

        $entry->fill([
            'project_id' => $project->id,
            'description' => $description,
            'started_at' => $startedAt,
            'stopped_at' => $startedAt->addMinutes($minutes),
            'duration_minutes' => $minutes,
            'billable' => $billable,
        ])->save();

        return $entry;
    }

    // An upsert must never move an entry out of the workspace it was logged in,
    // nor change hours an invoice already states.
    private function abortIfNotUpdatable(TimeEntry $entry, int $workspaceId): void
    {
        abort_unless(
            Project::withTrashed()->whereKey($entry->project_id)->where('workspace_id', $workspaceId)->exists(),
            409,
            'This external reference belongs to an entry in another workspace.',
        );

        abort_if(
            $entry->invoices()->exists(),
            409,
            'This entry is on an invoice. Void that invoice first to change it.',
        );
    }

    private function resolveProject(int $workspaceId, string $clientName, string $projectName): Project
    {
        $client = Client::firstOrCreate([
            'workspace_id' => $workspaceId,
            'name' => $clientName,
        ]);

        return Project::firstOrCreate([
            'workspace_id' => $workspaceId,
            'client_id' => $client->id,
            'name' => $projectName,
        ], [
            'type' => 'hourly',
            'status' => 'active',
        ]);
    }
}
