<?php

namespace Tests\Feature\Modules\Catalogue;

use App\Modules\SportsData\Contracts\SportsDataProvider;
use App\Modules\SportsData\Enums\EventStatus;
use App\Modules\SportsData\Enums\MarketStatus;
use App\Modules\SportsData\Models\Competition;
use App\Modules\SportsData\Models\Event;
use App\Modules\SportsData\Providers\FakeSportsDataProvider;
use App\Modules\SportsData\Services\CatalogueSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogueApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['sports_data.max_odds_age_minutes' => 300]);
        $this->app->instance(SportsDataProvider::class, new FakeSportsDataProvider);
        $sync = app(CatalogueSyncService::class);
        $sync->sync('soccer_epl');     // 2 matchs (Arsenal–Chelsea, Liverpool–Everton)
        $sync->sync('basketball_nba'); // 1 match
    }

    private function event(string $externalId): Event
    {
        return Event::where('external_id', $externalId)->firstOrFail();
    }

    public function test_sports_list_open_competitions_with_counts(): void
    {
        $this->getJson('/api/v1/sports')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'soccer')
            ->assertJsonPath('data.0.name', 'Football')
            ->assertJsonPath('data.0.events_count', 2)
            ->assertJsonPath('data.0.competitions.0.name', 'Premier League')
            ->assertJsonPath('data.1.slug', 'basketball')
            ->assertJsonPath('data.1.events_count', 1);
    }

    public function test_sports_group_competitions_by_country_then_division_then_cups(): void
    {
        // Un match ouvert par compétition, copié du premier match de Premier League.
        $source = $this->event('fake-1');
        foreach ([
            'soccer_spain_copa_del_rey', 'soccer_spain_segunda_division', 'soccer_spain_la_liga',
            'soccer_uefa_europa_league', 'soccer_uefa_champs_league', 'soccer_efl_champ', 'soccer_fa_cup',
            'soccer_greece_super_league',
        ] as $i => $key) {
            $label = config("sports_data.competition_labels.{$key}");
            $competition = Competition::create([
                'sport_id' => $source->competition->sport_id, 'provider' => $source->competition->provider,
                'external_key' => $key, 'name' => $label['name'], 'country' => $label['country'], 'is_active' => true,
            ]);
            $event = $source->replicate()->fill(['external_id' => "copie-{$i}", 'competition_id' => $competition->id]);
            $event->save();
            $market = $source->markets()->where('key', 'h2h')->firstOrFail();
            $copy = $market->replicate()->fill(['event_id' => $event->id]);
            $copy->save();
            $market->selections->each(fn ($s) => $s->replicate()->fill(['market_id' => $copy->id])->save());
        }

        $football = $this->getJson('/api/v1/sports')->assertOk()->json('data.0.competitions');

        // Europe (Ligue des champions en tête des « top compétitions »), Angleterre, Espagne, puis la Grèce (hors top).
        $this->assertSame([
            ['Ligue des champions', 'Europe', null], ['Ligue Europa', 'Europe', null],
            ['Premier League', 'Angleterre', 'd1'], ['Championship', 'Angleterre', 'd2'], ['FA Cup', 'Angleterre', 'cup'],
            ['LaLiga', 'Espagne', 'd1'], ['LaLiga 2', 'Espagne', 'd2'], ['Coupe du Roi', 'Espagne', 'cup'],
            ['Super League', 'Grèce', 'd1'],
        ], array_map(fn ($c) => [$c['name'], $c['country'], $c['tier']], $football));
    }

    public function test_events_are_listed_by_start_time_with_inline_1x2_odds(): void
    {
        $response = $this->getJson('/api/v1/events')->assertOk()->assertJsonCount(3, 'data');

        $first = $response->json('data.0');
        $this->assertSame('Arsenal', $first['home_team']);
        $this->assertSame('Football', $first['sport']['name']);
        // La liste ne montre que le 1X2, même quand le match a un plus/moins.
        $this->assertSame([['h2h'], ['h2h'], ['h2h']], array_map(fn ($e) => array_column($e['markets'], 'key'), $response->json('data')));
        $this->assertNull($first['markets'][0]['line']);
        $this->assertSame(1, $first['markets'][0]['odds_version']);
        $this->assertSame(
            [['1', 'Arsenal', '2.10'], ['X', 'Match nul', '3.25'], ['2', 'Chelsea', '3.40']],
            array_map(fn ($s) => [$s['label'], $s['name'], $s['odds']], $first['markets'][0]['selections']),
        );

        $starts = array_column($response->json('data'), 'starts_at');
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts);
    }

    public function test_odds_are_always_strings(): void
    {
        $odds = $this->getJson('/api/v1/events')->json('data.0.markets.0.selections.0.odds');

        $this->assertIsString($odds);
    }

    public function test_events_can_be_filtered_by_sport_and_competition(): void
    {
        $this->getJson('/api/v1/events?sport=basketball')->assertJsonCount(1, 'data')->assertJsonPath('data.0.home_team', 'Boston Celtics');

        $competitionId = $this->event('fake-1')->competition_id;
        $this->getJson("/api/v1/events?competition={$competitionId}")->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/events?sport=tennis')->assertJsonCount(0, 'data');
    }

    public function test_fresh_odds_are_bettable(): void
    {
        $this->getJson('/api/v1/events')->assertJsonPath('data.0.markets.0.bettable', true);
    }

    public function test_stale_odds_hide_the_event_until_they_are_refreshed(): void
    {
        $epl = $this->event('fake-1');
        $nba = $this->event('fake-3');
        // Les cotes du foot ne sont plus rafraîchies (crédits du fournisseur épuisés) ; celles du basket, si.
        $this->travel(301)->minutes();
        $nba->markets()->update(['odds_updated_at' => now()]);

        $this->getJson('/api/v1/events')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $nba->id)
            ->assertJsonPath('data.0.markets.0.bettable', true);
        $this->getJson("/api/v1/events/{$epl->id}/markets")->assertNotFound();
        $this->getJson('/api/v1/sports')->assertOk()->assertJsonCount(1, 'data');

        // Cote rafraîchie : le match revient, pariable.
        $epl->markets()->update(['odds_updated_at' => now()]);
        $this->getJson("/api/v1/events/{$epl->id}/markets")->assertOk()->assertJsonPath('data.markets.0.bettable', true);
    }

    public function test_a_stale_market_is_hidden_inside_a_visible_event(): void
    {
        $event = $this->event('fake-1');
        $this->travel(301)->minutes();
        $event->markets()->where('key', 'h2h')->update(['odds_updated_at' => now()]);

        $markets = $this->getJson("/api/v1/events/{$event->id}/markets")->assertOk()->json('data.markets');
        $this->assertSame(['h2h'], array_column($markets, 'key'));
    }

    public function test_suspended_market_started_or_finished_events_are_hidden(): void
    {
        $this->event('fake-1')->markets()->update(['status' => MarketStatus::Suspended, 'suspension_reason' => 'Décision opérateur']);
        $this->event('fake-2')->update(['status' => EventStatus::Cancelled]);
        $this->event('fake-3')->update(['starts_at' => now()->subMinute()]);

        $this->getJson('/api/v1/events')->assertJsonCount(0, 'data');
    }

    public function test_a_live_match_no_longer_followed_is_hidden(): void
    {
        config(['sports_data.live_window_minutes' => 180]);
        $event = $this->event('fake-3');
        $event->update(['status' => EventStatus::Live, 'starts_at' => now()->subMinutes(170)]);

        $this->getJson('/api/v1/events?sport=basketball')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'live');

        // Plus de mise à jour du direct au-delà de la fenêtre : il ne reste pas « en direct » indéfiniment.
        $this->travel(11)->minutes();
        $this->getJson('/api/v1/events?sport=basketball')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/events/{$event->id}/markets")->assertNotFound();
    }

    public function test_event_detail_returns_its_bettable_markets(): void
    {
        $id = $this->event('fake-2')->id;

        $this->getJson("/api/v1/events/{$id}/markets")
            ->assertOk()
            ->assertJsonPath('data.home_team', 'Liverpool')
            ->assertJsonPath('data.markets.0.name', 'Résultat du match (1X2)')
            ->assertJsonCount(3, 'data.markets.0.selections');
    }

    public function test_event_detail_returns_all_its_markets_in_order(): void
    {
        $id = $this->event('fake-1')->id;

        $markets = $this->getJson("/api/v1/events/{$id}/markets")->assertOk()->json('data.markets');
        $selections = fn (array $market) => array_map(fn ($s) => [$s['key'], $s['label'], $s['name'], $s['odds']], $market['selections']);

        $this->assertSame(['h2h', 'double_chance', 'totals', 'btts'], array_column($markets, 'key'));
        $this->assertSame(['Résultat du match (1X2)', 'Double chance', 'Nombre de buts', 'Les deux équipes marquent'], array_column($markets, 'name'));
        $this->assertSame([null, null, '2.5', null], array_column($markets, 'line'));
        $this->assertSame([true, true, true, true], array_column($markets, 'bettable'));
        $this->assertSame(1, $markets[2]['odds_version']);
        $this->assertSame(
            [['home_draw', '1X', 'Arsenal ou nul', '1.27'], ['home_away', '12', 'Arsenal ou Chelsea', '1.30'], ['draw_away', 'X2', 'Nul ou Chelsea', '1.66']],
            $selections($markets[1]),
        );
        $this->assertSame([['over', '> 2.5', 'Plus de 2.5', '1.80'], ['under', '< 2.5', 'Moins de 2.5', '2.00']], $selections($markets[2]));
        $this->assertSame([['yes', 'Oui', 'Oui', '1.70'], ['no', 'Non', 'Non', '2.05']], $selections($markets[3]));
    }

    public function test_the_list_can_show_another_market_instead_of_the_1x2(): void
    {
        $response = $this->getJson('/api/v1/events?market=double_chance')->assertOk()->assertJsonCount(3, 'data');

        // Même liste de matchs ; le basket (2e par heure de début) n'a pas de double chance : listé sans cotes.
        $this->assertSame([['double_chance'], [], ['double_chance']], array_map(fn ($e) => array_column($e['markets'], 'key'), $response->json('data')));
        $this->assertSame(['1X', '12', 'X2'], array_column($response->json('data.0.markets.0.selections'), 'label'));

        $this->getJson('/api/v1/events?market=btts')->assertJsonPath('data.2.markets.0.selections.0.odds', '1.75');
        $this->getJson('/api/v1/events?market=totals')->assertJsonPath('data.0.markets.0.line', '2.5');
        $this->getJson('/api/v1/events?market=handicap')->assertUnprocessable();
    }

    public function test_totals_outside_football_is_a_points_total(): void
    {
        $event = $this->event('fake-3');
        $market = $event->markets()->create(['key' => 'totals', 'line' => '215.5', 'odds_updated_at' => now()]);
        $market->selections()->create(['key' => 'under', 'name' => 'Moins de 215.5', 'odds' => '1.90']);
        $market->selections()->create(['key' => 'over', 'name' => 'Plus de 215.5', 'odds' => '1.90']);

        $this->getJson("/api/v1/events/{$event->id}/markets")
            ->assertOk()
            ->assertJsonPath('data.markets.1.name', 'Total de points')
            ->assertJsonPath('data.markets.1.selections.0.label', '> 215.5')
            ->assertJsonPath('data.markets.1.selections.1.label', '< 215.5');
    }

    public function test_an_event_with_only_totals_displayable_is_not_listed(): void
    {
        $event = $this->event('fake-1');
        $event->markets()->where('key', 'h2h')->update(['status' => MarketStatus::Suspended, 'suspension_reason' => 'Décision opérateur']);

        $this->getJson('/api/v1/events?sport=soccer')->assertJsonCount(1, 'data')->assertJsonPath('data.0.home_team', 'Liverpool');
        $this->getJson('/api/v1/sports')->assertJsonPath('data.0.events_count', 1);
        $this->getJson("/api/v1/events/{$event->id}/markets")->assertOk()->assertJsonPath('data.markets.1.key', 'totals');
    }

    public function test_hidden_or_unknown_event_returns_404(): void
    {
        $event = $this->event('fake-2');
        $event->markets()->update(['status' => MarketStatus::Suspended]);

        $this->getJson("/api/v1/events/{$event->id}/markets")->assertNotFound();
        $this->getJson('/api/v1/events/999999/markets')->assertNotFound();
        $this->getJson('/api/v1/events/abc/markets')->assertNotFound();
    }

    public function test_competitions_list_only_open_ones(): void
    {
        $this->getJson('/api/v1/competitions')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/competitions?sport=soccer')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Premier League');
    }

    public function test_catalogue_is_public(): void
    {
        $this->getJson('/api/v1/events')->assertOk();
        $this->getJson('/api/v1/sports')->assertOk();
    }
}
