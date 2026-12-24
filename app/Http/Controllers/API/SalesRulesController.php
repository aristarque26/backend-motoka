<?php
namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agence;
use App\Services\SalesRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesRulesController extends Controller
{
    private function authorizeAgency(Request $r,int $id): void
    {
        $user = $r->user();
        abort_unless($user->role_enum==='superAdmin' || ($user->role_enum==='adminAgence' && $user->Idagence==$id),403);
    }
    public function index(Request $r,int $id)
    {
        $this->authorizeAgency($r,$id);
        return ['data'=>SalesRules::current($id)];
    }
    public function save(Request $r,int $id)
    {
        $this->authorizeAgency($r,$id);
        $values = $r->validate(['version'=>'required|integer|min:0','reservation'=>'present|nullable|integer|between:1,43200',
            'acompte'=>'required|integer|between:1,100','embarquement'=>'present|nullable|integer|between:0,1440',
            'annulation'=>'present|nullable|integer|between:0,43200','modification'=>'present|nullable|integer|between:0,43200',
            'poids_colis'=>'present|nullable|numeric|decimal:0,2|between:0.1,999999',
            'bagages'=>'present|nullable|string|max:300','colis'=>'present|nullable|string|max:300',
            'report'=>'present|nullable|string|max:300']);
        return DB::transaction(function () use ($values,$id) {
            $agency = Agence::lockForUpdate()->findOrFail($id);
            $version = $agency->conditions_vente['version']??0;
            abort_if($version!==(int)$values['version'],409,'Les conditions ont changé. Rechargez la version publiée.');
            foreach (['reservation','acompte','embarquement','annulation','modification'] as $key) {
                if ($values[$key]!==null) $values[$key]=(int)$values[$key];
            }
            foreach (['bagages','colis','report'] as $key) $values[$key] ??= '';
            if ($values['poids_colis']!==null) $values['poids_colis']=(float)$values['poids_colis'];
            $values['version']=$version+1;
            $agency->conditions_vente=$values;
            $agency->save();
            return ['data'=>$values];
        });
    }
}
