<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create(['type' => 'freelancer']);
    $this->workspace = Workspace::create([
        'name' => 'Inviting Workspace',
        'slug' => 'inviting-workspace',
        'owner_id' => $this->owner->id,
        'currency' => 'USD',
        'timezone' => 'UTC',
    ]);
    $this->workspace->members()->attach($this->owner->id, ['role' => 'owner']);

    $this->client = Client::create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Acme',
        'currency' => 'USD',
    ]);
});

function workspaceInvitation(Workspace $workspace, string $email): Invitation
{
    return Invitation::create([
        'workspace_id' => $workspace->id,
        'email' => $email,
        'role' => 'member',
        'token' => Str::random(64),
        'expires_at' => now()->addDays(7),
    ]);
}

function clientInvitation(Client $client, string $email): Invitation
{
    return Invitation::create([
        'client_id' => $client->id,
        'email' => $email,
        'role' => 'client',
        'token' => Str::random(64),
        'expires_at' => now()->addDays(7),
    ]);
}

it('creates and signs in a new account from a workspace invitation', function () {
    $invitation = workspaceInvitation($this->workspace, 'newcomer@example.com');

    $this->get(route('invitations.show', $invitation->token))->assertOk();

    $this->post(route('invitations.accept', $invitation->token), [
        'name' => 'Newcomer',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard'));

    $user = User::where('email', 'newcomer@example.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect($this->workspace->members()->where('user_id', $user->id)->exists())->toBeTrue()
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('does not sign a guest into an existing account from a workspace invitation', function () {
    $existing = User::factory()->create(['email' => 'member@example.com', 'type' => 'freelancer']);
    $invitation = workspaceInvitation($this->workspace, 'member@example.com');

    $this->post(route('invitations.accept', $invitation->token), [
        'name' => 'Whoever',
        'password' => 'attacker-password',
        'password_confirmation' => 'attacker-password',
    ])->assertRedirect(route('login'));

    $this->get(route('invitations.show', $invitation->token))->assertRedirect(route('login'));

    $this->assertGuest();
    expect($this->workspace->members()->where('user_id', $existing->id)->exists())->toBeFalse()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('accepts a workspace invitation once the existing account signs in', function () {
    $existing = User::factory()->create(['email' => 'member@example.com', 'type' => 'freelancer']);
    $invitation = workspaceInvitation($this->workspace, 'member@example.com');

    $this->get(route('invitations.show', $invitation->token))->assertRedirect(route('login'));

    $this->post(route('login'), [
        'email' => 'member@example.com',
        'password' => 'password',
    ])->assertRedirect(route('invitations.show', $invitation->token));

    $this->get(route('invitations.show', $invitation->token))->assertRedirect(route('dashboard'));

    expect($this->workspace->members()->where('user_id', $existing->id)->exists())->toBeTrue()
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('refuses a workspace invitation for someone signed in as a different user', function () {
    User::factory()->create(['email' => 'member@example.com', 'type' => 'freelancer']);
    $other = User::factory()->create(['type' => 'freelancer']);
    $invitation = workspaceInvitation($this->workspace, 'member@example.com');

    $this->actingAs($other)->get(route('invitations.show', $invitation->token))->assertForbidden();
    $this->actingAs($other)->post(route('invitations.accept', $invitation->token))->assertForbidden();

    $this->assertAuthenticatedAs($other);
    expect($this->workspace->members()->where('user_id', $other->id)->exists())->toBeFalse()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('creates and signs in a new account from a client invitation', function () {
    $invitation = clientInvitation($this->client, 'buyer@example.com');

    $this->post(route('invitations.accept', $invitation->token), [
        'name' => 'Buyer',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('portal.dashboard'));

    $user = User::where('email', 'buyer@example.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect($this->client->portalUsers()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('does not sign a guest into an existing account from a client invitation', function () {
    $existing = User::factory()->create(['email' => 'buyer@example.com', 'type' => 'client']);
    $invitation = clientInvitation($this->client, 'buyer@example.com');

    $this->post(route('invitations.accept', $invitation->token), [
        'name' => 'Whoever',
        'password' => 'attacker-password',
        'password_confirmation' => 'attacker-password',
    ])->assertRedirect(route('login'));

    $this->assertGuest();
    expect($this->client->portalUsers()->where('user_id', $existing->id)->exists())->toBeFalse()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('accepts a client invitation once the existing account signs in', function () {
    $existing = User::factory()->create(['email' => 'buyer@example.com', 'type' => 'client']);
    $invitation = clientInvitation($this->client, 'buyer@example.com');

    $this->get(route('invitations.show', $invitation->token))->assertRedirect(route('login'));

    $this->post(route('login'), [
        'email' => 'buyer@example.com',
        'password' => 'password',
    ])->assertRedirect(route('invitations.show', $invitation->token));

    $this->get(route('invitations.show', $invitation->token))->assertRedirect(route('portal.dashboard'));

    expect($this->client->portalUsers()->where('user_id', $existing->id)->exists())->toBeTrue()
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('refuses a client invitation for someone signed in as a different user', function () {
    User::factory()->create(['email' => 'buyer@example.com', 'type' => 'client']);
    $other = User::factory()->create(['type' => 'client']);
    $invitation = clientInvitation($this->client, 'buyer@example.com');

    $this->actingAs($other)->get(route('invitations.show', $invitation->token))->assertForbidden();

    expect($this->client->portalUsers()->where('user_id', $other->id)->exists())->toBeFalse()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});
