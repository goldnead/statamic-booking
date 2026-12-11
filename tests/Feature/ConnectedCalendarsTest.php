<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/** One screen for all connected calendars: it arranges what the three provider screens hold and saves through them. */
class ConnectedCalendarsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('statamic.editions.pro', true);
        config(['statamic-booking.native.google.client_id' => 'id', 'statamic-booking.native.google.client_secret' => 'secret']);
    }

    private function signIn(string ...$permissions): void
    {
        $role = Role::make('connected-'.count($permissions))->addPermission('access cp');
        foreach ($permissions as $permission) {
            $role->addPermission($permission);
        }
        $role->save();
        $user = User::make()->email('connected-'.count($permissions).'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    /** @return array{GoogleConnection, GoogleCalendarEntry, CalDavConnection, CalDavCalendarEntry} */
    private function accounts(): array
    {
        $google = GoogleConnection::create([
            'email' => 'info@example.test', 'access_token' => 'ya29.access', 'access_expires_at' => now()->addHour(), 'refresh_token' => '1//refresh',
            'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_CALENDAR_LIST, 'connected_at' => now(),
        ]);
        $primary = GoogleCalendarEntry::create([
            'google_id' => $google->id, 'calendar_id' => 'primary', 'summary' => 'Info', 'is_primary' => true, 'writable' => true,
            'read_busy' => true, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ]);
        $caldav = CalDavConnection::create([
            'label' => 'iCloud', 'server_url' => 'https://caldav.example.test', 'username' => 'me', 'password' => 'secret-password',
            'status' => 'connected', 'connected_at' => now(),
        ]);
        $family = CalDavCalendarEntry::create([
            'caldav_id' => $caldav->id, 'url' => 'https://caldav.example.test/family/', 'summary' => 'Family', 'writable' => true,
            'read_busy' => false, 'is_target' => false,
        ]);

        return [$google, $primary, $caldav, $family];
    }

    public function test_the_screen_needs_the_setup_permission_and_lists_every_provider_without_secrets(): void
    {
        $this->accounts();
        $this->signIn();
        $this->getJson('/cp/booking/connected')->assertForbidden();

        $this->signIn('manage booking setup');
        $this->get('/cp/booking/connected')->assertOk()
            ->assertInertia(fn ($page) => $page->component('statamic-booking::Connected/Index')
                ->has('accounts', 2)
                ->where('accounts.0.provider', 'google')->where('accounts.0.name', 'info@example.test')
                ->where('accounts.0.calendars.0.isTarget', true)->where('accounts.0.calendars.0.readBusy', true)
                ->where('accounts.1.provider', 'caldav')->where('accounts.1.name', 'iCloud')
                ->where('accounts.1.calendars.0.readBusy', false)
                ->has('providers', 3)
                ->where('updateUrls.caldav', cp_route('booking.caldav.update')))
            ->assertDontSee('ya29.access')->assertDontSee('1//refresh')->assertDontSee('secret-password');
    }

    public function test_oauth_callbacks_return_to_the_screen_that_started_the_connection(): void
    {
        config([
            'statamic-booking.native.microsoft.client_id' => 'id',
            'statamic-booking.native.microsoft.client_secret' => 'secret',
        ]);
        $this->signIn('manage booking setup');

        $this->get('/cp/booking/connected')->assertInertia(fn ($page) => $page
            ->where('providers.0.url', cp_route('booking.google.connect', ['return' => 'connected']))
            ->where('providers.1.url', cp_route('booking.microsoft.connect', ['return' => 'connected'])));

        foreach (['google', 'microsoft'] as $provider) {
            $base = "/cp/booking/$provider";
            $sessionPrefix = "statamic-booking.$provider";
            $this->get($base.'/connect?return=connected')->assertRedirect()->assertSessionHas($sessionPrefix.'.return', 'connected');
            $state = session($sessionPrefix.'.state');
            $this->get($base.'/callback?error=access_denied&state='.$state)
                ->assertRedirect(cp_route('booking.connected.index'))->assertSessionHas('error')
                ->assertSessionMissing($sessionPrefix.'.return');

            $this->get($base.'/connect?return=connected')->assertRedirect();
            $this->get($base.'/connect?return=https%3A%2F%2Fexample.test')->assertRedirect()->assertSessionMissing($sessionPrefix.'.return');
            $state = session($sessionPrefix.'.state');
            $this->get($base.'/callback?error=access_denied&return=connected&state='.$state)
                ->assertRedirect(cp_route("booking.$provider.index"))->assertSessionHas('error');
        }
    }

    public function test_ticking_and_choosing_a_target_go_through_the_provider_routes_the_screen_names(): void
    {
        Http::fake();
        [, $primary, , $family] = $this->accounts();
        $this->signIn('manage booking setup');

        // The shape the screen sends: every tick of the provider, and the host's target or null (never 0).
        $this->patch('/cp/booking/caldav', ['read' => [$family->id], 'targets' => [1 => $family->id]])->assertSessionHasNoErrors();
        $this->assertTrue($family->refresh()->read_busy);
        $this->assertTrue($family->is_target);
        // The target of a host lives in one provider only: choosing a CalDAV calendar took Google's back.
        $this->assertFalse($primary->refresh()->is_target);

        $this->patch('/cp/booking/caldav', ['read' => [], 'targets' => [1 => null]])->assertSessionHasNoErrors();
        $this->assertFalse($family->refresh()->read_busy);
        $this->assertFalse($family->is_target);
    }

    public function test_removing_an_account_leaves_the_others_and_comes_back_to_this_screen(): void
    {
        Http::fake();
        [$google, , $caldav] = $this->accounts();
        $this->signIn('manage booking setup');

        $this->delete('/cp/booking/connected/caldav/'.$caldav->id)->assertRedirect(cp_route('booking.connected.index'))->assertSessionHas('success');
        $this->assertNull(CalDavConnection::query()->find($caldav->id));
        $this->assertNotNull(GoogleConnection::query()->find($google->id));

        $this->deleteJson('/cp/booking/connected/nope/1')->assertNotFound();
    }

    public function test_removing_needs_the_setup_permission(): void
    {
        [, , $caldav] = $this->accounts();
        $this->signIn();

        $this->deleteJson('/cp/booking/connected/caldav/'.$caldav->id)->assertForbidden();
        $this->assertNotNull(CalDavConnection::query()->find($caldav->id));
    }
}
