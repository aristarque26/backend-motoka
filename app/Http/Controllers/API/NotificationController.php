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

    public function index(Request $request)
    {
        $request->validate(['page'=>'integer|min:1','non_lues'=>'boolean','type'=>'nullable|in:course,colis,retrait,support,salaire,vehicule']);
        return $this->inbox($request)->when($request->boolean('non_lues'), fn ($q) => $q->whereNull('lu_le'))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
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
