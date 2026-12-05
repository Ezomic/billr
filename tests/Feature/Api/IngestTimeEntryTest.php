<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;

beforeEach(function () {
    $this->user = User::factory()->create(['type' => 'freelancer']);
    $this->workspace = Workspace::create([
        'name' => 'Test Workspace',
        'slug' => 'test-workspace',
        'owner_id' => $this->user->id,
        'currency' => 'USD',
        'timezone' => 'UTC',
    ]);
    $this->workspace->members()->attach($this->user->id, ['role' => 'owner']);
    $this->user->update(['current_workspace_id' => $this->workspace->id]);

    $this->token = $this->user->createToken('tracker', ['time-entries:create'])->plainTextToken;
});

it('creates a client, project, and time entry from a matched-by-name payload', function () {
    $response = $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
        'description' => 'CMS-42: Fix date format',
        'billable' => true,
    ]);

    $response->assertCreated();

    $client = Client::where('name', 'Acme BV')->first();
    $project = Project::where('name', 'Portfolio CMS')->first();
    $entry = TimeEntry::where('external_ref', 'CMS-42')->first();

    expect($client)->not->toBeNull()
        ->and($project)->not->toBeNull()
        ->and($project->client_id)->toBe($client->id)
        ->and($entry)->not->toBeNull()
        ->and($entry->duration_minutes)->toBe(90)
        ->and($entry->billable)->toBeTrue();

    $response->assertJson([
        'time_entry_id' => $entry->id,
        'project_id' => $project->id,
        'client_id' => $client->id,
        'billable' => true,
    ]);
});

it('upserts on external_ref instead of creating a duplicate', function () {
    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
    ]);

    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 150,
        'spent_on' => '2026-07-19',
    ])->assertCreated();

    expect(TimeEntry::where('external_ref', 'CMS-42')->count())->toBe(1)
        ->and(TimeEntry::where('external_ref', 'CMS-42')->first()->duration_minutes)->toBe(150)
        ->and(Client::count())->toBe(1)
        ->and(Project::count())->toBe(1);
});

it('skips name matching when a known project id is given', function () {
    $client = Client::create(['workspace_id' => $this->workspace->id, 'name' => 'Acme BV']);
    $project = Project::create([
        'workspace_id' => $this->workspace->id,
        'client_id' => $client->id,
        'name' => 'Portfolio CMS',
        'type' => 'hourly',
        'status' => 'active',
    ]);

    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-43',
        'billr_project_id' => $project->id,
        'minutes' => 30,
        'spent_on' => '2026-07-19',
    ])->assertCreated();

    expect(Client::count())->toBe(1)
        ->and(Project::count())->toBe(1)
        ->and(TimeEntry::first()->project_id)->toBe($project->id);
});

it('does not touch another user entry that shares the external reference', function () {
    $victim = User::factory()->create(['type' => 'freelancer']);
    $victimWorkspace = Workspace::create([
        'name' => 'Victim WS',
        'slug' => 'victim-ws',
        'owner_id' => $victim->id,
        'currency' => 'USD',
        'timezone' => 'UTC',
    ]);
    $victimClient = Client::create(['workspace_id' => $victimWorkspace->id, 'name' => 'Victim Client']);
    $victimProject = Project::create([
        'workspace_id' => $victimWorkspace->id,
        'client_id' => $victimClient->id,
        'name' => 'Victim Project',
        'type' => 'hourly',
        'status' => 'active',
    ]);
    $victimEntry = TimeEntry::create([
        'project_id' => $victimProject->id,
        'user_id' => $victim->id,
        'description' => 'Real work',
        'started_at' => now()->subHours(3),
        'stopped_at' => now(),
        'duration_minutes' => 180,
        'billable' => true,
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
    ]);

    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 1,
        'spent_on' => '2026-07-19',
        'description' => 'Hijacked',
    ])->assertCreated();

    $victimEntry->refresh();

    expect($victimEntry->user_id)->toBe($victim->id)
        ->and($victimEntry->project_id)->toBe($victimProject->id)
        ->and($victimEntry->duration_minutes)->toBe(180)
        ->and($victimEntry->description)->toBe('Real work')
        ->and(TimeEntry::where('external_ref', 'CMS-42')->count())->toBe(2);
});

it('refuses to move an own entry out of the workspace it was logged in', function () {
    $otherWorkspace = Workspace::create([
        'name' => 'Second WS',
        'slug' => 'second-ws',
        'owner_id' => $this->user->id,
        'currency' => 'USD',
        'timezone' => 'UTC',
    ]);
    $otherWorkspace->members()->attach($this->user->id, ['role' => 'owner']);

    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
    ])->assertCreated();

    $this->user->update(['current_workspace_id' => $otherWorkspace->id]);
    app('auth')->forgetGuards();

    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Other BV',
        'project_name' => 'Other project',
        'minutes' => 30,
        'spent_on' => '2026-07-19',
    ])->assertConflict();

    $entry = TimeEntry::where('external_ref', 'CMS-42')->sole();

    expect($entry->project?->workspace_id)->toBe($this->workspace->id)
        ->and($entry->duration_minutes)->toBe(90);
});

it('refuses to rewrite an entry that is already on an invoice', function () {
    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
    ])->assertCreated();

    $entry = TimeEntry::where('external_ref', 'CMS-42')->sole();
    $invoice = Invoice::create([
        'workspace_id' => $this->workspace->id,
        'client_id' => Client::sole()->id,
        'created_by' => $this->user->id,
        'number' => 'INV-2026-0001',
        'status' => 'sent',
        'currency' => 'USD',
        'subtotal' => 0,
        'tax_amount' => 0,
        'total' => 0,
        'tax_rate' => 0,
    ]);
    $entry->invoices()->attach($invoice->id);

    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 600,
        'spent_on' => '2026-07-19',
    ])->assertConflict();

    expect($entry->fresh()->duration_minutes)->toBe(90);
});

it('rejects a token without the required ability', function () {
    $token = $this->user->createToken('tracker', ['other:ability'])->plainTextToken;

    $this->withToken($token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
    ])->assertForbidden();
});

it('requires authentication', function () {
    $this->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'client_name' => 'Acme BV',
        'project_name' => 'Portfolio CMS',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
    ])->assertUnauthorized();
});

it('requires client and project name when no project id is given', function () {
    $this->withToken($this->token)->postJson('/api/time-entries', [
        'external_source' => 'tracker',
        'external_ref' => 'CMS-42',
        'minutes' => 90,
        'spent_on' => '2026-07-19',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['client_name', 'project_name']);
});
