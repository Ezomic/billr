<?php

use App\Actions\RegisterFreelancer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Symfony\Component\HttpFoundation\Response;
use Thijssensoftware\IdClient\Exceptions\AccessDeniedException;

function fakeIdUser(): SocialiteUser
{
    return (new SocialiteUser)->setRaw([
        'sub' => '42',
        'name' => 'Robbin Thijssen',
        'email' => 'robbin@example.com',
        'applications' => ['billr'],
    ])->map([
        'id' => '42',
        'name' => 'Robbin Thijssen',
        'email' => 'robbin@example.com',
    ]);
}

function mockSocialite(Closure $configure): void
{
    $provider = Mockery::mock(Provider::class);
    $configure($provider);

    Socialite::shouldReceive('driver')->with('thijssensoftware')->andReturn($provider);
}

/**
 * Signs an existing freelancer in through the ID callback and returns the
 * remember-me cookie the callback set.
 *
 * @return array{string, string}
 */
function signInThroughId(): array
{
    mockSocialite(fn ($provider) => $provider->shouldReceive('user')->andReturn(fakeIdUser()));

    $recaller = Auth::guard()->getRecallerName();
    $cookie = test()->get(route('sso.callback'))->assertRedirect('/dashboard')->getCookie($recaller);

    expect($cookie)->not->toBeNull();

    return [$recaller, (string) $cookie?->getValue()];
}

/**
 * A browser coming back after its session expired, carrying nothing but the
 * remember-me cookie.
 *
 * @return TestResponse<Response>
 */
function returnWithRememberCookie(string $recaller, string $value): TestResponse
{
    Auth::forgetGuards();
    test()->flushSession();

    return test()->withCookie($recaller, $value)->get('/dashboard');
}

it('starts the sso flow from the redirect route', function () {
    mockSocialite(fn ($provider) => $provider->shouldReceive('redirect')->andReturn(redirect('https://id.test/oauth/authorize')));

    $this->get(route('sso.redirect'))->assertRedirect('https://id.test/oauth/authorize');
});

it('links an existing freelancer by email and logs them in', function () {
    $user = User::factory()->create(['email' => 'robbin@example.com', 'type' => 'freelancer', 'idp_id' => null]);

    mockSocialite(fn ($provider) => $provider->shouldReceive('user')->andReturn(fakeIdUser()));

    $this->get(route('sso.callback'))->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user->fresh());
    expect($user->fresh()->idp_id)->toBe('42');
});

it('revokes every local sign-in when ID adopts an account whose email was never proven', function () {
    $squatter = app(RegisterFreelancer::class)->handle('Squatter', 'robbin@example.com', 'squatter-password', 'Squat');
    $squatter->createToken('squatter', ['time-entries:create']);
    $squatter->forceFill(['remember_token' => 'squatter-remember-token'])->save();
    DB::table('sessions')->insert([
        'id' => 'squatter-session',
        'user_id' => $squatter->id,
        'payload' => '',
        'last_activity' => now()->getTimestamp(),
    ]);

    mockSocialite(fn ($provider) => $provider->shouldReceive('user')->andReturn(fakeIdUser()));

    $this->get(route('sso.callback'))->assertRedirect('/dashboard');

    $adopted = $squatter->fresh();

    $this->assertAuthenticatedAs($adopted);
    expect($adopted->idp_id)->toBe('42')
        ->and(Hash::check('squatter-password', (string) $adopted->password))->toBeFalse()
        ->and($adopted->remember_token)->not->toBe('squatter-remember-token')
        ->and($adopted->email_verified_at)->not->toBeNull()
        ->and($adopted->tokens()->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', 'squatter-session')->exists())->toBeFalse();

    Auth::logout();

    $this->post('/login', ['email' => 'robbin@example.com', 'password' => 'squatter-password']);
    $this->assertGuest();
});

it('keeps the local password of an account whose email was proven', function () {
    $user = User::factory()->create(['email' => 'robbin@example.com', 'type' => 'freelancer', 'idp_id' => null]);
    $user->createToken('tracker', ['time-entries:create']);

    mockSocialite(fn ($provider) => $provider->shouldReceive('user')->andReturn(fakeIdUser()));

    $this->get(route('sso.callback'))->assertRedirect('/dashboard');

    expect($user->fresh()->password)->toBe($user->password)
        ->and($user->tokens()->count())->toBe(1);
});

it('unproves the email when a user changes it', function () {
    $user = app(RegisterFreelancer::class)->handle('Owner', 'owner@example.com', 'a-local-password', 'Owner Co');
    $user->forceFill(['email_verified_at' => now()])->save();

    $this->actingAs($user)->put(route('settings.profile.update'), [
        'name' => $user->name,
        'email' => 'robbin@example.com',
    ])->assertRedirect();

    expect($user->fresh()->email)->toBe('robbin@example.com')
        ->and($user->fresh()->email_verified_at)->toBeNull();
});

it('denies an unknown user because provisioning is disabled', function () {
    mockSocialite(fn ($provider) => $provider->shouldReceive('user')->andReturn(fakeIdUser()));

    $this->get(route('sso.callback'))->assertForbidden();

    $this->assertGuest();
    expect(User::where('email', 'robbin@example.com')->exists())->toBeFalse();
});

it('denies a user without access to billr', function () {
    mockSocialite(fn ($provider) => $provider->shouldReceive('user')->andThrow(new AccessDeniedException('nope')));

    $this->get(route('sso.callback'))->assertForbidden();

    $this->assertGuest();
});

it('keeps a browser signed in through the remember-me cookie after an ID sign-in', function () {
    $user = app(RegisterFreelancer::class)->handle('Robbin Thijssen', 'robbin@example.com', 'a-local-password', 'Thijssen Software');

    [$recaller, $value] = signInThroughId();

    returnWithRememberCookie($recaller, $value)->assertOk();

    $this->assertAuthenticatedAs($user->fresh());
});

it('refuses the remember-me cookie once ID signs the user out', function () {
    config(['id-client.logout_secret' => 'test-logout-secret']);

    app(RegisterFreelancer::class)->handle('Robbin Thijssen', 'robbin@example.com', 'a-local-password', 'Thijssen Software');

    [$recaller, $value] = signInThroughId();

    returnWithRememberCookie($recaller, $value)->assertOk();

    $body = json_encode(['sub' => '42', 'issued_at' => Carbon::now()->getTimestamp()], JSON_THROW_ON_ERROR);

    $this->call('POST', route('sso.logout'), server: [
        'HTTP_X_ID_SIGNATURE' => hash_hmac('sha256', $body, 'test-logout-secret'),
        'CONTENT_TYPE' => 'application/json',
    ], content: $body)->assertOk();

    // Later, so the cookie itself is refused rather than a same-second stamp
    // ending the session it restores.
    $this->travel(1)->minute();

    returnWithRememberCookie($recaller, $value)->assertRedirect(route('login'));

    $this->assertGuest();
});
