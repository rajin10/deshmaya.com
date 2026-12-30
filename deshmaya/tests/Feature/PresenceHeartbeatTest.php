<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\User;
use App\Models\UserPresence;
use App\Services\PresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 3: presence heartbeat + live team status. Written, not run in Step 3. */
class PresenceHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    protected function staffUser(StaffRole $role = StaffRole::ContentLead): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    public function test_heartbeat_updates_presence_and_returns_online(): void
    {
        $user = $this->staffUser();

        $this->actingAs($user)
            ->postJson(route('presence.heartbeat'), ['activity_recent' => true, 'path' => '/operations'])
            ->assertOk()
            ->assertJsonPath('status', 'online')
            ->assertJsonPath('next_heartbeat_seconds', 300);

        $this->assertDatabaseHas('user_presences', [
            'user_id' => $user->id,
            'status' => 'online',
            'current_path' => '/operations',
        ]);
        $this->assertNotNull(UserPresence::query()->where('user_id', $user->id)->value('last_heartbeat_at'));
    }

    public function test_unauthenticated_heartbeat_is_blocked(): void
    {
        $this->postJson(route('presence.heartbeat'), ['activity_recent' => true])
            ->assertUnauthorized();

        $this->assertDatabaseCount('user_presences', 0);
    }

    public function test_status_thresholds_online_idle_offline(): void
    {
        $presence = app(PresenceService::class);

        $online = $this->staffUser();
        UserPresence::create([
            'user_id' => $online->id, 'status' => 'online',
            'last_heartbeat_at' => now()->subMinutes(5),
            'last_activity_at' => now()->subMinutes(5),
        ]);
        $this->assertSame('online', $presence->statusFor($online->fresh()));

        $idle = $this->staffUser();
        UserPresence::create([
            'user_id' => $idle->id, 'status' => 'online',
            'last_heartbeat_at' => now(),
            'last_activity_at' => now()->subMinutes(20),
        ]);
        $this->assertSame('idle', $presence->statusFor($idle->fresh()));

        $offline = $this->staffUser();
        UserPresence::create([
            'user_id' => $offline->id, 'status' => 'online',
            'last_heartbeat_at' => now()->subMinutes(20),
            'last_activity_at' => now()->subMinutes(20),
        ]);
        $this->assertSame('offline', $presence->statusFor($offline->fresh()));

        $never = $this->staffUser();
        $this->assertSame('offline', $presence->statusFor($never));
        $this->assertSame('Never seen', $presence->lastSeenLabel($never));
    }

    public function test_away_status_survives_heartbeat_until_cleared(): void
    {
        $user = $this->staffUser();

        $this->actingAs($user)
            ->postJson(route('presence.status'), ['status' => 'away'])
            ->assertOk()
            ->assertJsonPath('status', 'away');

        $this->actingAs($user)
            ->postJson(route('presence.heartbeat'), ['activity_recent' => true, 'path' => '/operations'])
            ->assertOk()
            ->assertJsonPath('status', 'away');

        $this->actingAs($user)
            ->postJson(route('presence.status'), ['status' => 'online'])
            ->assertOk()
            ->assertJsonPath('status', 'online');
    }

    public function test_live_team_sorts_online_first(): void
    {
        $offline = $this->staffUser();
        $online = $this->staffUser(StaffRole::OperationManager);
        UserPresence::create([
            'user_id' => $online->id, 'status' => 'online',
            'last_heartbeat_at' => now(), 'last_activity_at' => now(),
        ]);

        $team = app(PresenceService::class)->team();

        $this->assertSame($online->id, $team->first()->id);
        $this->assertSame('online', $team->first()->presence_status);
    }

    public function test_v113_heartbeat_path_local_only_no_query(): void
    {
        $user = $this->staffUser();
        $presence = app(PresenceService::class);

        $presence->touch($user, true, '/operations?token=secret#x');
        $this->assertSame('/operations',
            UserPresence::where('user_id', $user->id)->value('current_path'));

        // External / protocol-relative path store hobe na, ager tai thakbe.
        $presence->touch($user, true, '//evil.example/steal');
        $this->assertSame('/operations',
            UserPresence::where('user_id', $user->id)->value('current_path'));
        $presence->touch($user, true, 'https://evil.example/');
        $this->assertSame('/operations',
            UserPresence::where('user_id', $user->id)->value('current_path'));
    }
}
