<?php

namespace Tests\Feature;

use App\Http\Middleware\LogActivity;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ClientsPageTest extends TestCase
{
    public function test_clients_page_renders(): void
    {
        $this->withoutMiddleware(LogActivity::class);

        $this->get(route('clients.index'))
            ->assertOk()
            ->assertViewIs('clients.index')
            ->assertSee('href="'.asset('css/mela-chat.css').'?v='.filemtime(public_path('css/mela-chat.css')).'"', false)
            ->assertSee('<title>Our Clients | Armely</title>', false)
            ->assertSee('Sage Butte Energy');
    }

    public function test_homepage_hero_links_to_the_clients_page(): void
    {
        $this->assertSame('/clients', route('clients.index', [], false));

        $html = view('partials.home-hero-1000', ['industryListings' => []])->render();

        $this->assertStringContainsString('href="'.route('clients.index').'"', $html);
    }

    public function test_header_logo_changes_only_during_december(): void
    {
        $this->withoutMiddleware(LogActivity::class);

        foreach ([
            ['2026-11-30 23:59:59', 'logo-replace-v2.png', 'armely-logo'],
            ['2026-12-01 00:00:00', 'main-logo.png', 'armely-logo armely-logo--christmas'],
            ['2026-12-31 23:59:59', 'main-logo.png', 'armely-logo armely-logo--christmas'],
            ['2027-01-01 00:00:00', 'logo-replace-v2.png', 'armely-logo'],
        ] as [$date, $logo, $class]) {
            $this->travelTo(Carbon::parse($date, config('app.timezone')));
            $logoPath = 'images/logo/'.$logo;
            $logoUrl = asset($logoPath).'?v='.filemtime(public_path($logoPath));

            $this->get(route('clients.index'))
                ->assertOk()
                ->assertSee('<img src="'.$logoUrl.'" alt="Armely logo" class="img-fluid '.$class.'"', false);
        }

        $this->travelBack();
    }
}
