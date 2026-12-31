<?php

namespace Tests\Feature;

use App\Models\HalfLease;
use App\Models\Horse;
use App\Models\RidingDay;
use App\Models\User;
use App\Services\HorseAccess;
use App\Services\RidingDays;
use App\Support\Perm;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Jours de monte modifiables après coup : jours passés corrigés (propriétaire, personne du jour, jour libre monté). */
class Version256RequestsTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fresh(): void
    {
        app()->forgetInstance(HorseAccess::class);
    }

    /** Uni : Léa en demi-pension le mardi et le jeudi, Paul le mercredi et le samedi. Aujourd'hui : samedi 17 octobre 2026. */
    private function setUpWeek(): array
    {
        Carbon::setTestNow('2026-10-17 18:00');
        $owner = $this->user(['name' => 'Paul Martin']);
        $this->grantLicense($owner->personalOrganization(), 'particulier');
        $horse = $this->horseFor($owner, null, ['official_name' => 'UNIVERS', 'usual_name' => 'Uni']);
        $lea = $this->user(['name' => 'Léa Durand', 'email' => 'lea@exemple.fr']);
        $this->actingAs($owner)->post(route('horses.half-leases.store', $horse), [
            'name' => 'Léa Durand', 'email' => 'lea@exemple.fr', 'starts_on' => '2026-09-01', 'weekdays' => [2, 4], 'monthly_amount' => '0', 'permissions' => Perm::halfLeasePreset(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($lea)->post(route('invitations.respond', HalfLease::sole()->invitation_id), ['decision' => 'accept']);
        RidingDay::create(['horse_id' => $horse->id, 'weekday' => 3, 'user_id' => $owner->id]);
        RidingDay::create(['horse_id' => $horse->id, 'weekday' => 6, 'user_id' => $owner->id]);
        $this->fresh();

        return [$owner, $horse, $lea];
    }

    private function holder(Horse $horse, string $date): ?int
    {
        $this->fresh();

        return app(RidingDays::class)->on($horse, $date)['user']?->id;
    }

    private function titles(User $user): array
    {
        return $user->notifications()->get()->pluck('data.title')->all();
    }

    public function test_owner_corrects_a_past_day_and_the_month_count_follows(): void
    {
        [$owner, $horse, $lea] = $this->setUpWeek();
        $this->actingAs($lea)->get(route('horses.riding-days', $horse))->assertSee('9 jours prévus');

        // Mardi 13 octobre : Léa n'est pas venue, Paul a monté.
        $this->actingAs($owner)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-13', 'to' => $owner->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Mardi 13 octobre corrigé : Paul Martin a monté Uni.')
            ->assertRedirect(route('horses.riding-days', [$horse, 'passe' => 1]).'#jour-2026-10-13');
        $this->assertSame($owner->id, $this->holder($horse, '2026-10-13'));
        $this->assertContains('Jour de monte corrigé : mardi 13 octobre', $this->titles($lea));
        $this->fresh();
        $this->actingAs($lea)->get(route('horses.riding-days', $horse))->assertSee('8 jours prévus');

        // Retour au jour habituel : la correction disparaît.
        $this->actingAs($owner)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-13', 'to' => $lea->id])->assertSessionHasNoErrors();
        $this->assertSame($lea->id, $this->holder($horse, '2026-10-13'));
        $this->assertDatabaseMissing('horse_riding_day_changes', ['horse_id' => $horse->id, 'date' => '2026-10-13']);

        // Jour de repos posé après coup.
        $this->actingAs($owner)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-14', 'to' => 'rest'])->assertSessionHas('success', 'Mercredi 14 octobre corrigé : jour de repos.');
        $this->fresh();
        $this->assertTrue(app(RidingDays::class)->on($horse, '2026-10-14')['rest']);
    }

    public function test_the_rider_corrects_her_own_past_day_or_claims_a_free_one(): void
    {
        [$owner, $horse, $lea] = $this->setUpWeek();
        // Son jeudi 15 : finalement pas venue.
        $this->actingAs($lea)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-15', 'to' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->holder($horse, '2026-10-15'));
        $this->assertContains('Jour de monte corrigé : jeudi 15 octobre', $this->titles($owner));

        // Lundi 12, jour libre : elle a monté.
        $this->actingAs($lea)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-12', 'to' => $lea->id])->assertSessionHasNoErrors();
        $this->assertSame($lea->id, $this->holder($horse, '2026-10-12'));
        $this->assertContains('Jour de monte corrigé : lundi 12 octobre', $this->titles($owner));

        // Pas le jour d'un autre, ni un jour libre attribué à quelqu'un d'autre.
        $this->actingAs($lea)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-14', 'to' => $lea->id])->assertSessionHasErrors('date');
        $this->actingAs($lea)->post(route('horses.riding-days.give', $horse), ['date' => '2026-10-11', 'to' => $owner->id])->assertSessionHasErrors('date');
        $this->assertSame($owner->id, $this->holder($horse, '2026-10-14'));

        // Plus de 3 mois : non modifiable.
        $this->actingAs($owner)->post(route('horses.riding-days.give', $horse), ['date' => '2026-07-01', 'to' => $owner->id])->assertSessionHasErrors('date');
    }

    public function test_past_days_page_lists_every_day_with_the_right_actions(): void
    {
        [$owner, $horse, $lea] = $this->setUpWeek();
        $this->actingAs($lea)->get(route('horses.riding-days', $horse))->assertSee('data-riding-past-open', false)->assertDontSee('data-riding-past-date', false);

        $html = $this->actingAs($lea)->get(route('horses.riding-days', [$horse, 'passe' => 1]))->assertOk()->getContent();
        $this->assertSame(28, substr_count($html, 'data-riding-past-date="'));
        $this->assertStringContainsString('data-riding-past-date="2026-10-16"', $html);
        $this->assertStringContainsString('data-riding-past-date="2026-09-19"', $html);
        $this->assertStringNotContainsString('data-riding-past-date="2026-10-17"', $html);
        // Léa : « Corriger » sur ses 8 mardis et jeudis, « J'ai monté ce jour-là » sur les 12 jours libres.
        $this->assertSame(8, substr_count($html, 'data-riding-past-edit'));
        $this->assertSame(12, substr_count($html, 'data-riding-past-claim'));
        $this->assertStringContainsString('data-riding-past-older', $html);
        // Fenêtre de choix : un bouton par possibilité, la valeur actuelle transmise pour la surbrillance.
        $this->assertSame(1, substr_count($html, 'data-riding-past-dialog'));
        $this->assertStringNotContainsString('data-riding-past-form', $html);

        // Propriétaire : tous les jours se corrigent.
        $this->fresh();
        $this->assertSame(28, substr_count($this->actingAs($owner)->get(route('horses.riding-days', [$horse, 'passe' => 1]))->getContent(), 'data-riding-past-edit'));

        // Période précédente : le mois de septembre apparaît avec ses jours prévus.
        $this->fresh();
        $this->actingAs($lea)->get(route('horses.riding-days', [$horse, 'passe' => 2]))->assertSee('data-riding-past-month', false)->assertSee('Septembre 2026 : jours et séances')
            ->assertSee('data-riding-past-date="2026-08-22"', false);
        $this->fresh();
        // Dernière période : jusqu'à 3 mois en arrière (17 juillet).
        $html = $this->actingAs($lea)->get(route('horses.riding-days', [$horse, 'passe' => 3]))->assertDontSee('data-riding-past-older', false)->getContent();
        $this->assertStringContainsString('data-riding-past-date="2026-07-17"', $html);
        $this->assertStringNotContainsString('data-riding-past-date="2026-07-16"', $html);
        $this->assertStringContainsString('id="jour-2026-07-17"', $html);
        // Correction de début août : retour sur la 3e période.
        $this->fresh();
        $this->actingAs($owner)->post(route('horses.riding-days.give', $horse), ['date' => '2026-07-20', 'to' => $owner->id])
            ->assertRedirect(route('horses.riding-days', [$horse, 'passe' => 3]).'#jour-2026-07-20');
    }
}
