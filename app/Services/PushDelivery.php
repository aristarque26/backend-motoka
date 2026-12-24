<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class PushDelivery
{
    private const ENDPOINT = 'https://exp.host/--/api/v2/push/';
    private const TITLES = [
        'course'=>'Course', 'colis'=>'Colis', 'retrait'=>'Retrait', 'support'=>'Support',
        'vehicule'=>'Véhicule', 'salaire'=>'Salaire', 'abonnement'=>'Abonnement',
    ];

    public function run(): void
    {
        DB::table('push_deliveries')->where('updated_at','<',now()->subDays(7))->delete();
        DB::table('push_deliveries')->where('state','sending')->where('updated_at','<',now()->subMinutes(10))
            ->update(['state'=>'unknown']);
        DB::table('push_devices')->chunkById(100, function ($devices) {
            foreach ($devices as $device) {
                $user = User::find($device->user_id);
                if (!$user || !$user->est_actif || $user->agencyIsInactive() ||
                    !$user->tokens()->whereKey($device->session_id)
                        ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at','>',now()))->exists()) {
                    DB::table('push_devices')->where('id',$device->id)->delete();
                    continue;
                }
                $this->collect($device, $user);
            }
        });
        $this->dispatch();
        $this->receipts();
    }

    private function collect(object $device, User $user): void
    {
        $disabled = json_decode(DB::table('push_preferences')->where('user_id',$user->id)->value('disabled') ?? '[]',true);
        $rows = DB::table('inbox')->where('user_id',$user->id)->where('IdNotification','>',$device->cursor)
            ->orderBy('IdNotification')->limit(200)->get();
        if ($rows->isEmpty()) return;
        DB::transaction(function () use ($device,$user,$disabled,$rows) {
            foreach ($rows as $row) {
                if ($row->lu_le || $row->role_enum !== $user->role_enum || $row->Idagence != $user->Idagence ||
                    $row->Idsuccursale != $user->Idsuccursale || !isset(self::TITLES[$row->type]) ||
                    in_array($row->type,$disabled,true) || $row->created_at < now()->subDay()->toDateTimeString()) continue;
                DB::table('push_deliveries')->insertOrIgnore([
                    'device_id'=>$device->id, 'notification_id'=>$row->IdNotification, 'state'=>'queued',
                    'next_at'=>now(), 'created_at'=>now(), 'updated_at'=>now(),
                ]);
            }
            DB::table('push_devices')->where('id',$device->id)->where('cursor','<',$rows->last()->IdNotification)
                ->update(['cursor'=>$rows->last()->IdNotification]);
        });
    }

    private function client()
    {
        $http = Http::acceptJson()->asJson()->connectTimeout(4)->timeout(12);
        $token = config('services.expo.access_token');
        return $token ? $http->withToken($token) : $http;
    }

    private function finish(object $row, string $state, ?string $ticket = null): void
    {
        if ($state === 'queued' && $row->attempts >= 4) $state = 'failed';
        DB::table('push_deliveries')->where('id',$row->id)->update([
            'state'=>$state, 'ticket'=>$ticket, 'updated_at'=>now(),
            'next_at'=>$state === 'accepted' ? now()->addMinutes(15) : now()->addMinutes(2 ** $row->attempts),
        ]);
    }

    private function result(object $row, ?array $result, bool $receipt): void
    {
        $error = $result['details']['error'] ?? null;
        if ($error === 'DeviceNotRegistered') {
            DB::table('push_devices')->where('id',$row->device_id)->delete();
        } elseif (($result['status'] ?? null) === 'ok' && ($receipt || isset($result['id']))) {
            $this->finish($row, $receipt ? 'confirmed' : 'accepted', $result['id'] ?? null);
        } else {
            $this->finish($row, $error === 'MessageRateExceeded' && !$receipt ? 'queued' : ($result ? 'failed' : 'unknown'));
        }
    }

    private function dispatch(): void
    {
        $rows = DB::table('push_deliveries as p')->join('push_devices as d','d.id','=','p.device_id')
            ->join('inbox as i','i.IdNotification','=','p.notification_id')->join('users as u','u.id','=','d.user_id')
            ->leftJoin('push_preferences as pref','pref.user_id','=','u.id')
            ->where('p.state','queued')->where('p.next_at','<=',now())->orderBy('p.id')->limit(100)
            ->get(['p.*','d.token','i.type','i.lu_le','i.role_enum','i.Idagence','i.Idsuccursale',
                'u.role_enum as role','u.Idagence as agency','u.Idsuccursale as branch','pref.disabled']);
        $batch = [];
        $claimed = [];
        foreach ($rows as $row) {
            if ($row->lu_le || $row->role !== $row->role_enum || $row->agency != $row->Idagence ||
                $row->branch != $row->Idsuccursale || in_array($row->type,json_decode($row->disabled ?? '[]',true),true)) {
                $this->finish($row,'skipped');
                continue;
            }
            if (!DB::table('push_deliveries')->where('id',$row->id)->where('state','queued')
                ->update(['state'=>'sending','attempts'=>++$row->attempts,'updated_at'=>now()])) continue;
            try {
                $to = decrypt($row->token);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                $this->finish($row,'failed');
                continue;
            }
            $claimed[] = $row;
            $batch[] = [
                'to'=>$to, 'title'=>'Motoka · '.self::TITLES[$row->type], 'body'=>'Ouvrez Motoka pour consulter cette alerte.',
                'sound'=>'default','channelId'=>'motoka','ttl'=>3600,
                'data'=>['notificationId'=>$row->notification_id],
            ];
        }
        if (!$batch) return;
        try {
            $response = $this->client()->post(self::ENDPOINT.'send',$batch);
            foreach ($claimed as $i=>$row) {
                if ($response->status() === 429) $this->finish($row,'queued');
                else $this->result($row,$response->json("data.$i"),false);
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // A timeout can follow acceptance. Replaying it could notify twice.
            foreach ($claimed as $row) $this->finish($row,'unknown');
        }
    }

    private function receipts(): void
    {
        $rows = DB::table('push_deliveries')->where('state','accepted')->where('next_at','<=',now())
            ->orderBy('next_at')->limit(300)->get();
        if ($rows->isEmpty()) return;
        try {
            $response = $this->client()->post(self::ENDPOINT.'getReceipts',['ids'=>$rows->pluck('ticket')->all()]);
            $results = $response->json('data') ?? [];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $results = [];
        }
        foreach ($rows as $row) {
            if (isset($results[$row->ticket])) $this->result($row,$results[$row->ticket],true);
            elseif ($row->created_at < now()->subDay()->toDateTimeString()) $this->finish($row,'unknown');
            else $this->finish($row,'accepted',$row->ticket);
        }
    }
}
