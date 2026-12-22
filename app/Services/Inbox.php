<?php

namespace App\Services;

use App\Models\Course;
use App\Models\TicketSupp;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class Inbox
{
    private static function send(Builder $users, string $type, int $id, string $title, string $message): void
    {
        // La remise reste à faire même si le destinataire vient de confirmer le trajet.
        $rows = $users->where('est_actif', true)
            ->when($type !== 'colis', fn ($q) => $q->where('id', '!=', auth()->id()))
            ->get(['id', 'role_enum', 'Idagence', 'Idsuccursale'])
            ->map(fn ($user) => [
                'user_id'=>$user->id, 'role_enum'=>$user->role_enum,
                'Idagence'=>$user->Idagence, 'Idsuccursale'=>$user->Idsuccursale,
                'titre'=>$title, 'message'=>$message, 'type'=>$type, 'resource_id'=>$id,
                'created_at'=>now(),
            ]);
        if ($rows->isNotEmpty()) {
            DB::table('inbox')->insert($rows->all());
        }
    }

    private static function managers(?int $agency, array $branches): Builder
    {
        return User::where('Idagence', $agency ?? 0)->where(fn ($q) => $q->where('role_enum', 'adminAgence')
            ->orWhere(fn ($q) => $q->where('role_enum', 'adminSuccursale')
                ->whereIn('Idsuccursale', array_filter($branches))));
    }

    public static function vehicle(\App\Models\Vehicule $vehicle, array $alert): void
    {
        $admins = self::managers($vehicle->Idagence, [$vehicle->Idsuccursale])->where('est_actif', true)->get();
        foreach ($admins as $user) {
            $key = [$user->id, $user->role_enum, $user->Idagence, $user->Idsuccursale,
                $vehicle->getKey(), $alert['IdAlertemaintenance'], $alert['phase'] ?? ''];
            DB::table('inbox')->insertOrIgnore([
                'alerte_unique'=>hash('sha256', json_encode($key)),
                'user_id'=>$user->id, 'role_enum'=>$user->role_enum, 'Idagence'=>$user->Idagence,
                'Idsuccursale'=>$user->Idsuccursale, 'type'=>'vehicule', 'resource_id'=>$vehicle->getKey(),
                'titre'=>'Véhicule · '.$vehicle->immatriculation,
                'message'=>mb_substr($alert['type_alerte'].' · '.$alert['message'], 0, 255), 'created_at'=>now(),
            ]);
        }
    }

    public static function assignment(Course $course): void
    {
        $users = User::where('Idagence', $course->Idagence)->where('role_enum', 'chauffeur')
            ->whereHas('chauffeur', fn ($q) => $q->whereKey($course->Idchauffeur));
        self::send($users, 'course', $course->getKey(), 'Course affectée', $course->nomCourse);
    }

    public static function trip(Course $course, string $title, bool $signal = false): void
    {
        $users = self::managers($course->Idagence, [$course->Idsuccursale, $course->Idsuccursale_arrivee]);
        if (!$signal) {
            $users = User::where(fn ($q) => $q->whereIn('id', $users->select('id'))
                ->orWhere(fn ($q) => $q->where('Idagence', $course->Idagence)->where('role_enum', 'chauffeur')
                    ->whereHas('chauffeur', fn ($d) => $d->whereKey($course->Idchauffeur))));
        }
        self::send($users, 'course', $course->getKey(), $title, $course->nomCourse);
    }

    public static function parcels(Course $course, int $count): void
    {
        if ($count > 0) {
            $users = User::where('Idagence', $course->Idagence)->where('role_enum', 'adminSuccursale')
                ->where('Idsuccursale', $course->Idsuccursale_arrivee);
            self::send($users, 'colis', $course->getKey(), 'Colis à remettre', $course->nomCourse.' · '.$count.' colis');
        }
    }

    public static function collected(int $agency, ?int $origin, string $code, int $id): void
    {
        self::send(self::managers($agency, [$origin]), 'retrait', $id, 'Colis retiré', $code);
    }

    public static function support(TicketSupp $ticket, string $title): void
    {
        $managers = self::managers($ticket->Idagence, [$ticket->Idsuccursale]);
        $users = User::where(function ($q) use ($ticket, $managers) {
            $q->whereIn('id', $managers->select('id'));
            if ($ticket->niveau === 'motoka') {
                $q->orWhere('role_enum', 'superAdmin');
            } else {
                $q->orWhere(fn ($q) => $q->whereKey($ticket->Idutilisateur)->where('Idagence', $ticket->Idagence)
                    ->whereIn('role_enum', ['chauffeur','dispatcher']));
            }
        });
        self::send($users, 'support', $ticket->getKey(), $title, $ticket->numero_ticket.' · '.$ticket->niveau);
    }

    public static function salary(User $driver, int $id, string $period): void
    {
        self::send(User::whereKey($driver->id), 'salaire', $id, 'Versement enregistré', 'Votre fiche de paie · '.$period);
    }
}
