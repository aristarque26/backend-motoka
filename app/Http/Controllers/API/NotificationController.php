<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class NotificationController extends Controller
{
    private function inbox(Request $request)
    {
        $user = $request->user();
        return DB::table('inbox')->where('user_id', $user->id)->where('role_enum', $user->role_enum)
            ->where('Idagence', $user->Idagence)->where('Idsuccursale', $user->Idsuccursale);
    }

    public function show(Request $request, int $id)
    {
        $row = $this->inbox($request)->where('IdNotification', $id)
            ->first(['IdNotification','type','resource_id','titre','message','created_at','lu_le']);
        abort_unless($row, 404);
        $row->isRead = $row->lu_le !== null;
        return $row;
    }

    private function devices(Request $request)
    {
        return DB::table('push_devices')->where('user_id', $request->user()->id);
    }

    private function sessionId(Request $request): int
    {
        $id = $request->user()->currentAccessToken()?->id;
        abort_unless($id, 401);
        return $id;
    }

    public function settings(Request $request)
    {
        $disabled = DB::table('push_preferences')->where('user_id', $request->user()->id)->value('disabled');
        return [
            'disabled'=>json_decode($disabled ?? '[]', true),
            'devices'=>$this->devices($request)->count(),
            'registered'=>$this->devices($request)->where('session_id', $this->sessionId($request))->exists(),
        ];
    }

    public function preferences(Request $request)
    {
        $validated = $request->validate(['disabled'=>'present|array|max:11',
            'disabled.*'=>'distinct|string|in:course,colis,retrait,controle,echeance,budget,transfert,vehicule,salaire,support,abonnement']);
        DB::table('push_preferences')->updateOrInsert(['user_id'=>$request->user()->id],
            ['disabled'=>json_encode(array_values($validated['disabled']))]);
        return $this->settings($request);
    }

    public function registerDevice(Request $request)
    {
        $data = $request->validate(['platform'=>'required|in:android,ios',
            'token'=>['required','string','max:255','regex:/^Expo(?:nent)?PushToken\[[A-Za-z0-9_-]{8,220}\]$/D']]);
        $session = $this->sessionId($request);
        $hash = hash('sha256', $data['token']);
        DB::transaction(function () use ($request, $session, $hash, $data) {
            $device = DB::table('push_devices')->where('fingerprint',$hash)->lockForUpdate()->first();
            if ($device && $device->session_id == $session && $device->user_id == $request->user()->id) {
                DB::table('push_devices')->where('id',$device->id)->update(['updated_at'=>now()]);
                return;
            }
            DB::table('push_devices')->where('session_id',$session)->orWhere('fingerprint',$hash)->delete();
            DB::table('push_devices')->insert([
                'user_id'=>$request->user()->id, 'session_id'=>$session, 'platform'=>$data['platform'],
                'token'=>encrypt($data['token']), 'fingerprint'=>$hash,
                'cursor'=>DB::table('inbox')->max('IdNotification') ?? 0, 'created_at'=>now(), 'updated_at'=>now(),
            ]);
        });
        return $this->settings($request);
    }

    public function removeDevice(Request $request)
    {
        $this->devices($request)->where('session_id', $this->sessionId($request))->delete();
        return $this->settings($request);
    }

    private function filtered(Request $request)
    {
        $request->validate(['q'=>'nullable|string|max:100','page'=>'integer|min:1','non_lues'=>'boolean','type'=>'nullable|in:course,colis,retrait,controle,echeance,budget,transfert,support,salaire,vehicule,abonnement']);
        return $this->inbox($request)->when($request->boolean('non_lues'), fn ($q) => $q->whereNull('lu_le'))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = strtr(trim($request->input('q')), ['!'=>'!!', '%'=>'!%', '_'=>'!_']);
                $pattern = "%{$term}%";
                $query->whereRaw("(titre LIKE ? ESCAPE '!' OR message LIKE ? ESCAPE '!')", [$pattern, $pattern]);
            });
    }

    public function readSelection(Request $request)
    {
        $request->validate(['jusqua'=>'required|integer|min:1','q'=>'required_without:type|nullable|string|max:100']);
        $this->filtered($request)->where('IdNotification','<=',$request->integer('jusqua'))
            ->whereNull('lu_le')->update(['lu_le'=>now()]);
        return response()->noContent();
    }

    public function index(Request $request)
    {
        return $this->filtered($request)
            ->latest('IdNotification')->paginate(20, ['IdNotification','type','resource_id','titre','message','created_at','lu_le'])
            ->through(function ($row) {
                $row->isRead = $row->lu_le !== null;
                $row->created_at = Carbon::parse($row->created_at)->toISOString();
                $row->lu_le = $row->isRead ? Carbon::parse($row->lu_le)->toISOString() : null;
                return $row;
            });
    }

    public function count(Request $request)
    {
        return ['non_lues'=>$this->inbox($request)->whereNull('lu_le')->count()];
    }

    public function read(Request $request, int $id)
    {
        $query = $this->inbox($request)->where('IdNotification', $id);
        abort_unless($query->exists(), 404);
        $query->whereNull('lu_le')->update(['lu_le'=>now()]);
        return response()->noContent();
    }

    public function readAll(Request $request)
    {
        $request->validate(['jusqua'=>'required|integer|min:1']);
        $this->inbox($request)->where('IdNotification', '<=', $request->integer('jusqua'))
            ->whereNull('lu_le')->update(['lu_le'=>now()]);
        return response()->noContent();
    }
}
