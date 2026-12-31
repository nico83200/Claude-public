<?php

namespace App\Services;

use App\Models\HalfLease;
use App\Models\Horse;
use App\Models\RidingDay;
use App\Models\RidingDayChange;
use App\Models\RidingDayRequest;
use App\Models\RidingSession;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Support\Fr;
use App\Support\Perm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jours de monte d'un cheval partagé : chaque jour de la semaine revient à une personne (propriétaire, demi-pension…),
 * avec des échanges ponctuels (« je te laisse samedi ») ou un jour laissé libre. Seules comptent les personnes qui
 * peuvent encore monter le cheval (droit de créer des séances) : un partage terminé libère ses jours.
 */
class RidingDays
{
    /** Jours passés modifiables après coup (environ 3 mois). */
    public const PAST_DAYS = 92;

    private array $candidates = [];

    private array $mayRide = [];

    public function __construct(private HorseAccess $access) {}

    /** Personnes qui peuvent monter le cheval (créer des séances), par ordre alphabétique. */
    public function candidates(Horse $horse): Collection
    {
        return $this->candidates[$horse->id] ??= User::whereIn('id', $horse->organization->users()->pluck('users.id')
            ->merge($horse->accessGrants()->current()->pluck('user_id'))
            ->merge($horse->ownerships()->whereNotNull('user_id')->pluck('user_id'))->unique()->values())
            ->orderBy('name')->get()->filter(fn (User $u) => $this->mayRide($u, $horse))->values();
    }

    public function mayRide(User $user, Horse $horse): bool
    {
        return $this->mayRide[$user->id.':'.$horse->id] ??= $this->access->can($user, $horse, Perm::SESSIONS_CREATE);
    }

    /** Semaine type : jour (1 = lundi) => personne, sans les personnes qui ne peuvent plus monter. */
    public function weekly(Horse $horse): array
    {
        return RidingDay::with('user')->where('horse_id', $horse->id)->orderBy('weekday')->get()
            ->filter(fn (RidingDay $d) => $d->user && $this->mayRide($d->user, $horse))
            ->mapWithKeys(fn (RidingDay $d) => [$d->weekday => $d->user])->all();
    }

    /** Jours de repos de la semaine type (1 = lundi). */
    public function restWeekdays(Horse $horse): array
    {
        return RidingDay::where('horse_id', $horse->id)->where('is_rest', true)->orderBy('weekday')->pluck('weekday')->map(fn ($d) => (int) $d)->all();
    }

    public function hasAny(Horse $horse): bool
    {
        return RidingDay::where('horse_id', $horse->id)->exists() || RidingDayChange::where('horse_id', $horse->id)->where('date', '>=', today())->exists();
    }

    /** Qui monte ce jour-là : ['user' => ?User, 'changed' => échange ponctuel, 'change' => ?RidingDayChange, 'rest' => jour de repos]. */
    public function on(Horse $horse, Carbon|string $date): array
    {
        $day = Carbon::parse($date)->startOfDay();

        return $this->between(collect([$horse]), $day, $day)[$day->toDateString()][$horse->id] ?? ['user' => null, 'changed' => false, 'change' => null, 'rest' => false];
    }

    /**
     * Agenda, accueil : [date => [horse_id => ['user' => ?User, 'changed' => bool, 'change' => ?RidingDayChange]]],
     * seulement pour les jours attribués ou échangés.
     */
    public function between(Collection $horses, Carbon $from, Carbon $to): array
    {
        $ids = $horses->pluck('id')->all();
        if (! $ids) {
            return [];
        }
        $weekly = RidingDay::with('user')->whereIn('horse_id', $ids)->get()->groupBy('horse_id');
        $changes = RidingDayChange::with(['user', 'fromUser'])->whereIn('horse_id', $ids)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
            ->keyBy(fn ($c) => $c->horse_id.':'.$c->date->toDateString());
        if ($weekly->isEmpty() && $changes->isEmpty()) {
            return [];
        }
        $byId = $horses->keyBy('id');
        $out = [];
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            foreach ($ids as $id) {
                $change = $changes->get($id.':'.$d->toDateString());
                $row = $weekly->get($id)?->firstWhere('weekday', $d->isoWeekday());
                // Repos : jour de repos de la semaine type, ou repos posé pour cette date.
                $rest = $change ? (bool) $change->is_rest : (bool) $row?->is_rest;
                $user = $rest ? null : ($change ? $change->user : $row?->user);
                if ($user && ! $this->mayRide($user, $byId[$id])) {
                    $user = null;
                }
                if ($user || $change || $rest) {
                    $out[$d->toDateString()][$id] = ['user' => $user, 'changed' => (bool) $change, 'change' => $change, 'rest' => $rest];
                }
            }
        }

        return $out;
    }

    /** Semaine type modifiée par le propriétaire ou le gérant ; les personnes dont les jours changent sont prévenues. */
    public function setWeekly(Horse $horse, array $assignments, User $by): void
    {
        $allowed = $this->candidates($horse)->keyBy('id');
        $before = $this->weekly($horse);
        DB::transaction(function () use ($horse, $assignments, $allowed) {
            foreach (array_keys(RidingDay::WEEKDAYS) as $weekday) {
                if (($assignments[$weekday] ?? null) === 'rest') {
                    RidingDay::updateOrCreate(['horse_id' => $horse->id, 'weekday' => $weekday], ['user_id' => null, 'is_rest' => true]);

                    continue;
                }
                $userId = (int) ($assignments[$weekday] ?? 0);
                if ($userId && ! $allowed->has($userId)) {
                    throw ValidationException::withMessages(['days.'.$weekday => 'Cette personne ne peut pas monter ce cheval.']);
                }
                $userId
                    ? RidingDay::updateOrCreate(['horse_id' => $horse->id, 'weekday' => $weekday], ['user_id' => $userId, 'is_rest' => false])
                    : RidingDay::where('horse_id', $horse->id)->where('weekday', $weekday)->delete();
            }
        });
        $after = $this->weekly($horse);
        app(HalfLeases::class)->syncFromWeek($horse);
        $daysOf = fn (array $map, int $id) => collect($map)->filter(fn ($u) => $u->id === $id)->keys()->sort()->values()->all();
        $people = collect($before)->merge($after)->unique('id')->reject(fn ($u) => $u->id === $by->id);
        foreach ($people as $person) {
            $days = $daysOf($after, $person->id);
            if ($days === $daysOf($before, $person->id)) {
                continue;
            }
            $person->notify(new AppNotification('riding_day', 'Jours de monte de '.$horse->shortName(),
                $days ? 'Vos jours de monte avec '.$horse->shortName().' : '.self::list($days).'.' : 'Vous n\'avez plus de jour de monte habituel avec '.$horse->shortName().'.',
                route('horses.riding-days', $horse)));
        }
    }

    /**
     * Échange ponctuel : la personne du jour (ou le propriétaire, le gérant) laisse ce jour à quelqu'un d'autre, ou le laisse libre.
     * Prévient la personne qui reçoit le jour ; un jour libéré par une demi-pension est signalé au propriétaire.
     */
    public function give(Horse $horse, Carbon $date, ?User $to, User $by, bool $rest = false): RidingDayChange
    {
        $to = $rest ? null : $to;
        $day = $date->copy()->startOfDay();
        // Jour passé : correction après coup (qui a vraiment monté), sur les 3 derniers mois.
        $past = $day->lt(today());
        if ($past && $day->lt(today()->subDays(self::PAST_DAYS))) {
            throw ValidationException::withMessages(['date' => 'Les jours passés se corrigent sur les 3 derniers mois.']);
        }
        $info = $this->on($horse, $day);
        $current = $info['user'];
        $manager = $this->access->can($by, $horse, Perm::HORSE_MANAGE);
        // Jour passé resté libre : un cavalier peut indiquer qu'il a monté ce jour-là.
        $claimsFreeDay = $past && ! $current && empty($info['rest']) && $to?->id === $by->id && ! $rest;
        if (! $manager && $current?->id !== $by->id && ! $claimsFreeDay) {
            throw ValidationException::withMessages(['date' => $past
                ? 'Seule la personne de ce jour-là (ou le propriétaire) peut le corriger.'
                : 'Seule la personne qui monte ce jour-là (ou le propriétaire) peut le laisser.']);
        }
        if ($to && ! $this->candidates($horse)->contains('id', $to->id)) {
            throw ValidationException::withMessages(['to' => 'Cette personne ne peut pas monter ce cheval.']);
        }
        $usual = $this->weekly($horse)[$day->isoWeekday()] ?? null;
        $usualRest = in_array($day->isoWeekday(), $this->restWeekdays($horse), true);
        // Retour au jour habituel (même personne, ou repos un jour de repos) : l'échange disparaît.
        if ($rest ? $usualRest : (! $usualRest && $to?->id === $usual?->id)) {
            RidingDayChange::where('horse_id', $horse->id)->whereDate('date', $day)->delete();
            $change = new RidingDayChange(['horse_id' => $horse->id, 'date' => $day, 'user_id' => $to?->id, 'is_rest' => $rest, 'from_user_id' => $current?->id, 'created_by' => $by->id]);
        } else {
            $change = RidingDayChange::updateOrCreate(['horse_id' => $horse->id, 'date' => $day->toDateString()],
                ['user_id' => $to?->id, 'is_rest' => $rest, 'from_user_id' => $current?->id, 'created_by' => $by->id]);
        }
        $when = $day->translatedFormat('l j F');
        $link = route('horses.riding-days', $past ? [$horse, 'passe' => 1] : $horse);
        if ($past) {
            $this->notifyPastCorrection($horse, $when, $current, $to, $rest, $by, $manager, $link);

            return $change;
        }
        if ($to && $to->id !== $by->id) {
            $to->notify(new AppNotification('riding_day', 'Jour de monte : '.$when,
                $by->name.' vous laisse '.$when.' avec '.$horse->shortName().'.', $link));
        }
        if ($current && $current->id !== $by->id && $current->id !== $to?->id) {
            $current->notify(new AppNotification('riding_day', 'Jour de monte : '.$when,
                $by->name.' a attribué '.$when.' '.($to ? 'à '.$to->name : ($rest ? 'comme jour de repos' : 'comme jour libre')).' pour '.$horse->shortName().'.', $link));
        }
        if (! $to && ! $manager) {
            foreach ($this->candidates($horse)->filter(fn ($u) => $u->id !== $by->id && $this->access->can($u, $horse, Perm::HORSE_MANAGE)) as $owner) {
                $owner->notify(new AppNotification('riding_day', ($rest ? 'Jour de repos : ' : 'Jour de monte libéré : ').$when,
                    $by->name.($rest ? ' met '.$horse->shortName().' au repos '.$when.'.' : ' laisse '.$when.' libre pour '.$horse->shortName().'.'), route('horses.riding-days', $horse)));
            }
        }

        return $change;
    }

    /**
     * Correction d'un jour passé : les personnes concernées (ancienne et nouvelle personne du jour) sont prévenues ;
     * le propriétaire l'est quand la correction vient d'un cavalier (jours prévus du mois, demi-pension).
     */
    private function notifyPastCorrection(Horse $horse, string $when, ?User $current, ?User $to, bool $rest, User $by, bool $manager, string $link): void
    {
        $what = $to ? $to->name.' a monté '.$horse->shortName().' '.$when : ($rest ? $horse->shortName().' était au repos '.$when : $when.' était un jour libre pour '.$horse->shortName());
        $text = $by->name.' a corrigé un jour passé : '.$what.'.';
        $title = 'Jour de monte corrigé : '.$when;
        $notified = collect([$current, $to])->filter()->unique('id')->reject(fn (User $u) => $u->id === $by->id);
        if (! $manager) {
            $notified = $notified->merge($this->candidates($horse)->filter(fn ($u) => $u->id !== $by->id && $this->access->can($u, $horse, Perm::HORSE_MANAGE)))->unique('id');
        }
        foreach ($notified as $person) {
            $person->notify(new AppNotification('riding_day', $title, $text, $link));
        }
    }

    /**
     * « Puis-je monter samedi ? » : demande à la personne du jour (au propriétaire pour un jour libre),
     * éventuellement contre un de ses propres jours (échange).
     */
    public function request(Horse $horse, Carbon $date, User $by, ?Carbon $swap = null): RidingDayRequest
    {
        $day = $date->copy()->startOfDay();
        if ($day->lt(today())) {
            throw ValidationException::withMessages(['date' => 'Ce jour est passé.']);
        }
        if (! $this->mayRide($by, $horse)) {
            throw ValidationException::withMessages(['date' => 'Vous ne pouvez pas monter ce cheval.']);
        }
        $info = $this->on($horse, $day);
        $holder = $info['user'];
        if ($holder?->id === $by->id) {
            throw ValidationException::withMessages(['date' => 'C\'est déjà votre jour.']);
        }
        if ($swap) {
            $swap = $swap->copy()->startOfDay();
            if (! $holder || $swap->lt(today()) || $swap->isSameDay($day) || $this->on($horse, $swap)['user']?->id !== $by->id) {
                throw ValidationException::withMessages(['swap_date' => 'L\'échange se fait contre un de vos jours à venir, avec la personne du jour.']);
            }
        }
        if (RidingDayRequest::pending()->where('horse_id', $horse->id)->where('requester_id', $by->id)->whereDate('date', $day)->exists()) {
            throw ValidationException::withMessages(['date' => 'Vous avez déjà demandé ce jour.']);
        }
        $request = RidingDayRequest::create(['horse_id' => $horse->id, 'requester_id' => $by->id, 'holder_id' => $holder?->id,
            'date' => $day->toDateString(), 'swap_date' => $swap?->toDateString()]);
        $when = $day->translatedFormat('l j F');
        $text = $by->name.' aimerait monter '.$horse->shortName().' '.$when.(! empty($info['rest']) ? ' (jour de repos)' : '').($swap ? ', en échange de son '.$swap->translatedFormat('l j F') : '').'.';
        $recipients = $holder ? collect([$holder]) : $this->candidates($horse)->filter(fn ($u) => $u->id !== $by->id && $this->access->can($u, $horse, Perm::HORSE_MANAGE));
        foreach ($recipients as $person) {
            $person->notify(new AppNotification('riding_day', 'Demande de jour : '.$when, $text, route('horses.riding-days', $horse)));
        }

        return $request;
    }

    /** Réponse de la personne du jour (ou du propriétaire) : le jour, et l'échange s'il y en a un, sont appliqués à l'accord. */
    public function answer(RidingDayRequest $request, bool $accept, User $by): void
    {
        $horse = $request->horse;
        if ($request->status !== 'pending' || $request->date->lt(today())) {
            throw ValidationException::withMessages(['request' => 'Cette demande n\'est plus en attente.']);
        }
        $holder = $this->on($horse, $request->date)['user'];
        if ($holder?->id !== $by->id && ! $this->access->can($by, $horse, Perm::HORSE_MANAGE)) {
            throw ValidationException::withMessages(['request' => 'Seule la personne du jour (ou le propriétaire) peut répondre.']);
        }
        $requester = $request->requester;
        DB::transaction(function () use ($request, $accept, $by, $horse, $holder, $requester) {
            $request->update(['status' => $accept ? 'accepted' : 'declined', 'answered_by' => $by->id, 'answered_at' => now()]);
            if (! $accept) {
                return;
            }
            $this->give($horse, $request->date, $requester, $by);
            // Échange : le jour proposé en retour revient à la personne qui a laissé le sien.
            if ($request->swap_date && $holder && $request->swap_date->gte(today()) && $this->on($horse, $request->swap_date)['user']?->id === $requester->id) {
                $this->give($horse, $request->swap_date, $holder, $requester);
            }
        });
        if (! $accept) {
            $requester->notify(new AppNotification('riding_day', 'Jour de monte : '.$request->date->translatedFormat('l j F'),
                $by->name.' ne peut pas vous laisser '.$request->date->translatedFormat('l j F').' avec '.$horse->shortName().'.', route('horses.riding-days', $horse)));
        }
    }

    /**
     * Absence : tous ses jours de la période libérés (ou laissés à quelqu'un) en une fois, une seule notification.
     *
     * @return int nombre de jours concernés
     */
    public function absence(Horse $horse, User $by, Carbon $from, Carbon $to, ?User $giveTo = null): int
    {
        $from = $from->copy()->startOfDay()->max(today());
        $to = $to->copy()->startOfDay();
        if ($to->lt($from) || $from->diffInDays($to) > 92) {
            throw ValidationException::withMessages(['to' => 'Période de 3 mois au plus, à venir.']);
        }
        if ($giveTo && (! $this->candidates($horse)->contains('id', $giveTo->id) || $giveTo->id === $by->id)) {
            throw ValidationException::withMessages(['give_to' => 'Cette personne ne peut pas monter ce cheval.']);
        }
        $weekly = $this->weekly($horse);
        $days = collect($this->between(collect([$horse]), $from, $to))->filter(fn ($byHorse) => ($byHorse[$horse->id]['user'] ?? null)?->id === $by->id)->keys();
        DB::transaction(function () use ($days, $horse, $by, $giveTo, $weekly) {
            foreach ($days as $date) {
                $usual = $weekly[Carbon::parse($date)->isoWeekday()] ?? null;
                if ($giveTo && $usual?->id === $giveTo->id) {
                    RidingDayChange::where('horse_id', $horse->id)->whereDate('date', $date)->delete();
                } else {
                    RidingDayChange::updateOrCreate(['horse_id' => $horse->id, 'date' => $date], ['user_id' => $giveTo?->id, 'from_user_id' => $by->id, 'created_by' => $by->id]);
                }
            }
        });
        if ($days->isNotEmpty()) {
            $list = $days->map(fn ($d) => Carbon::parse($d)->translatedFormat('l j'))->implode(', ');
            $period = 'du '.$from->translatedFormat('j F').' au '.$to->translatedFormat('j F');
            $recipients = $giveTo ? collect([$giveTo]) : $this->candidates($horse)->filter(fn ($u) => $u->id !== $by->id && $this->access->can($u, $horse, Perm::HORSE_MANAGE));
            foreach ($recipients as $person) {
                $person->notify(new AppNotification('riding_day', 'Absence : jours de monte de '.$horse->shortName(), $giveTo
                    ? $by->name.' vous laisse ses jours avec '.$horse->shortName().' '.$period.' : '.$list.'.'
                    : $by->name.' ne monte pas '.$period.' : '.Fr::count($days->count(), 'jour libéré', 'jours libérés').' ('.$list.').', route('horses.riding-days', $horse)));
            }
        }

        return $days->count();
    }

    /**
     * Jours passés d'une période, du plus récent au plus ancien, jours libres compris (pour corriger après coup) :
     * [date => ['user' => ?User, 'changed' => bool, 'change' => ?RidingDayChange, 'rest' => bool]].
     */
    public function past(Horse $horse, Carbon $from, Carbon $to): array
    {
        $map = $this->between(collect([$horse]), $from, $to);
        $out = [];
        for ($d = $to->copy()->startOfDay(); $d->gte($from); $d->subDay()) {
            $out[$d->toDateString()] = $map[$d->toDateString()][$horse->id] ?? ['user' => null, 'changed' => false, 'change' => null, 'rest' => false];
        }

        return $out;
    }

    /** Mois en cours (ou donné) : jours prévus et séances notées, par personne. */
    public function monthCount(Horse $horse, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        // Demi-pension : seulement les jours entre son début et sa fin.
        $leases = HalfLease::where('horse_id', $horse->id)->whereIn('status', ['active', 'ended'])->whereNotNull('user_id')->get()->keyBy('user_id');
        $planned = collect($this->between(collect([$horse]), $start, $end))
            ->map(fn ($byHorse, $date) => ($u = $byHorse[$horse->id]['user'] ?? null) && (! ($l = $leases->get($u->id)) || ($date >= $l->starts_on->toDateString() && (! $l->ends_on || $date <= $l->ends_on->toDateString()))) ? $u : null)
            ->filter()->countBy(fn ($u) => $u->id);
        $sessions = RidingSession::where('horse_id', $horse->id)->where('status', 'completed')->whereBetween('scheduled_at', [$start, $end])->get(['rider_id', 'created_by'])
            ->countBy(fn ($s) => $s->rider_id ?: $s->created_by);
        $people = $this->candidates($horse)->keyBy('id');

        return collect($planned->keys())->merge($sessions->keys())->unique()->filter(fn ($id) => $people->has($id))
            ->mapWithKeys(fn ($id) => [$id => ['user' => $people[$id], 'planned' => (int) ($planned[$id] ?? 0), 'sessions' => (int) ($sessions[$id] ?? 0)]])
            ->sortByDesc('planned')->all();
    }

    /** Séance prévue le jour de quelqu'un d'autre : la personne du jour (ou null). */
    public function conflict(RidingSession $session): ?User
    {
        $session->loadMissing('horse');
        if (! $session->horse || ! $session->scheduled_at || $session->status === 'cancelled') {
            return null;
        }
        $owner = $this->on($session->horse, $session->scheduled_at)['user'];
        $rider = $session->rider_id ?: $session->created_by;

        return $owner && $owner->id !== $rider ? $owner : null;
    }

    /** Prévient la personne du jour qu'une séance est prévue sur son jour. */
    public function notifyConflict(RidingSession $session, User $by): ?User
    {
        $owner = $this->conflict($session);
        if ($owner && $owner->id !== $by->id) {
            $owner->notify(new AppNotification('riding_day', 'Séance prévue sur votre jour',
                $by->name.' a prévu une séance avec '.$session->horse->shortName().' '.$session->scheduled_at->translatedFormat('l j F').' à '.$session->scheduled_at->format('H:i').', votre jour de monte.',
                route('sessions.show', $session)));
        }

        return $owner;
    }

    /** « lundi, mercredi et samedi » */
    public static function list(array $weekdays): string
    {
        $names = collect($weekdays)->map(fn ($d) => mb_strtolower(RidingDay::WEEKDAYS[$d]))->values();

        return $names->count() > 1 ? $names->slice(0, -1)->implode(', ').' et '.$names->last() : (string) $names->first();
    }

    /** Données pour l'aide du formulaire de séance (prochaines semaines) : [horse_id => ['dates' => [date => [id, nom]]]]. */
    public function hintsFor(Collection $horses, int $days = 90): array
    {
        $map = $this->between($horses, today(), today()->addDays($days));
        $out = [];
        foreach ($map as $date => $byHorse) {
            foreach ($byHorse as $horseId => $info) {
                $out[$horseId][$date] = $info['user'] ? [$info['user']->id, $info['user']->name] : null;
            }
        }

        return $out;
    }
}
