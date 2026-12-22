<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Inbox;
use App\Models\TicketSupp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketSupportController extends Controller
{
    private const MANAGERS = ['adminSuccursale', 'adminAgence', 'superAdmin'];
    private const RELATIONS = ['utilisateur:id,name', 'responsable:id,name', 'agence:Idagence,nom'];
    private const NEXT = ['ouvert'=>'en_cours', 'en_cours'=>'resolu', 'resolu'=>'ferme'];

    private function scope(User $user)
    {
        $query = TicketSupp::query();
        if ($user->role_enum === 'superAdmin') {
            return $query->where('niveau', 'motoka');
        }
        abort_unless($user->Idagence && in_array($user->role_enum, ['adminAgence','adminSuccursale','chauffeur','dispatcher']), 403);
        $query->where('Idagence', $user->Idagence);
        if ($user->role_enum === 'adminSuccursale') {
            abort_unless($user->Idsuccursale, 403);
            $query->where('Idsuccursale', $user->Idsuccursale);
        } elseif ($user->role_enum !== 'adminAgence') {
            $query->where('niveau', 'interne')->where('Idutilisateur', $user->id);
        }
        return $query;
    }

    private function canManage(TicketSupp $ticket, User $actor): bool
    {
        return $ticket->niveau === 'motoka' ? $actor->role_enum === 'superAdmin'
            : in_array($actor->role_enum, ['adminAgence', 'adminSuccursale'], true);
    }

    private function candidates(TicketSupp $ticket, User $actor)
    {
        if ($ticket->niveau === 'motoka') {
            return User::where('est_actif', true)->where('role_enum', 'superAdmin');
        }
        return User::where('est_actif', true)->where(function ($q) use ($ticket, $actor) {
            $q->whereKey($actor->id);
            if ($ticket->Idagence) {
                $q->orWhere(function ($q) use ($ticket, $actor) {
                    $q->where('Idagence', $ticket->Idagence)->where(function ($q) use ($ticket, $actor) {
                        $q->where('role_enum', 'adminSuccursale')->where('Idsuccursale', $ticket->Idsuccursale ?? 0);
                        if ($actor->role_enum !== 'adminSuccursale') {
                            $q->orWhere('role_enum', 'adminAgence');
                        }
                    });
                });
            }
        });
    }

    public function index(Request $request)
    {
        $query = $this->scope($request->user());
        $request->validate(['niveau'=>'nullable|in:interne,motoka','q'=>'nullable|string|max:100','priorite'=>'nullable|in:basse,moyenne,haute,urgente',
            'statut'=>'nullable|in:ouvert,en_cours,resolu,ferme']);
        if ($request->filled('niveau')) {
            $query->where('niveau', $request->niveau);
        }
        if ($request->filled('priorite')) {
            $query->where('priorite_ENUM', $request->input('priorite'));
        }
        if ($request->filled('statut')) {
            $query->where('statut_ENUM', $request->statut);
        }
        if ($request->filled('q')) {
            $search = '%'.$request->input('q').'%';
            $query->where(fn ($q) => $q->where('numero_ticket', 'like', $search)
                ->orWhere('sujet', 'like', $search)->orWhere('categorie', 'like', $search));
        }
        return $query->with(self::RELATIONS)->latest('updated_at')->latest('IdTicketSupp')->paginate(20);
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        $this->scope($actor);
        abort_if($actor->role_enum === 'superAdmin', 403);
        $channel = $request->validate([
            'niveau'=>'sometimes|required|in:interne,motoka',
            'source_id'=>'sometimes|required|integer|min:1|prohibited_unless:niveau,motoka',
        ]);
        $level = $channel['niveau'] ?? 'interne';
        abort_if($level === 'motoka' && !in_array($actor->role_enum, ['adminAgence','adminSuccursale']), 403);
        $data = $request->validate([
            'sujet'=>'required|string|max:50', 'message'=>'required|string|max:3000',
            'priorite_ENUM'=>'required|in:basse,moyenne,haute,urgente', 'categorie'=>'required|string|max:50',
        ]);
        return DB::transaction(function () use ($actor, $data, $channel, $level) {
            if (isset($channel['source_id'])) {
                $source = $this->scope($actor)->where('niveau', 'interne')->lockForUpdate()->findOrFail($channel['source_id']);
                abort_unless(in_array($source->statut_ENUM, ['ouvert','en_cours']), 409, 'Ticket déjà traité.');
                abort_if(TicketSupp::where('source_id', $source->getKey())->exists(), 409, 'Déjà transmis à Motoka.');
            }
            $ticket = new TicketSupp($data + ['Idutilisateur'=>$actor->id, 'statut_ENUM'=>'ouvert',
                'numero_ticket'=>'SUP-'.strtoupper(bin2hex(random_bytes(6)))]);
            $ticket->Idagence = $actor->Idagence;
            $ticket->Idsuccursale = $actor->Idsuccursale;
            $ticket->niveau = $level;
            $ticket->source_id = $channel['source_id'] ?? null;
            $ticket->save();
            Inbox::support($ticket, 'Nouveau ticket');
            if (isset($source)) {
                $this->logMessage($source, $actor, 'Demande technique transmise à Motoka.', true);
            }
            return response()->json(['data'=>$ticket], 201);
        });
    }

    public function show(Request $request, int $id)
    {
        $actor = $request->user();
        $ticket = $this->scope($actor)->with(self::RELATIONS)->findOrFail($id);
        $ticket->messages = DB::table('support_messages')->where('ticket_id', $id)->orderBy('id')->get()->map(function ($entry) {
            $entry->created_at = \Illuminate\Support\Carbon::parse($entry->created_at)->toISOString();
            $entry->evenement = (bool) $entry->evenement;
            return $entry;
        });
        $ticket->peut_gerer = $this->canManage($ticket, $actor);
        if ($ticket->peut_gerer && $ticket->niveau === 'interne') {
            $ticket->technique = $this->scope($actor)->where('source_id', $id)->first(['IdTicketSupp','numero_ticket','statut_ENUM']);
        }
        $ticket->responsables = $ticket->peut_gerer
            ? $this->candidates($ticket, $actor)->orderBy('name')->get(['id','name']) : [];
        return ['data'=>$ticket];
    }

    private function logMessage(TicketSupp $ticket, User $actor, string $text, bool $event): void
    {
        DB::table('support_messages')->insert([
            'ticket_id'=>$ticket->getKey(), 'user_id'=>$actor->id, 'auteur'=>$actor->name,
            'contenu'=>$text, 'evenement'=>$event, 'created_at'=>now(),
        ]);
        $ticket->touch();
    }

    public function reply(Request $request, int $id)
    {
        $text = $request->validate(['message'=>'required|string|max:3000'])['message'];
        return DB::transaction(function () use ($request, $id, $text) {
            $actor = $request->user();
            $ticket = $this->scope($actor)->lockForUpdate()->findOrFail($id);
            abort_if($ticket->statut_ENUM === 'ferme', 409, 'Ce ticket est fermé.');
            $this->logMessage($ticket, $actor, $text, false);
            Inbox::support($ticket, 'Réponse au ticket');
            return response()->noContent();
        });
    }

    public function update(Request $request, int $id)
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role_enum, self::MANAGERS), 403);
        $data = $request->validate([
            'responsable_id'=>'required_without:statut_ENUM|integer',
            'statut_ENUM'=>'required_without:responsable_id|in:en_cours,resolu,ferme',
            'resolution'=>'required_if:statut_ENUM,resolu|string|max:3000',
        ]);
        return DB::transaction(function () use ($actor, $id, $data) {
            $ticket = $this->scope($actor)->lockForUpdate()->findOrFail($id);
            abort_if($ticket->statut_ENUM === 'ferme', 409, 'Ce ticket est fermé.');
            abort_unless($this->canManage($ticket, $actor), 403);
            if (isset($data['responsable_id'])) {
                $agent = $this->candidates($ticket, $actor)->findOrFail($data['responsable_id']);
                $ticket->responsable_id = $agent->id;
                $this->logMessage($ticket, $actor, 'Attribution à '.$agent->name, true);
            }
            if (isset($data['statut_ENUM'])) {
                $next = $data['statut_ENUM'];
                abort_if(self::NEXT[$ticket->statut_ENUM] !== $next, 409, 'Transition impossible. Actualisez le ticket.');
                $ticket->statut_ENUM = $next;
                if ($next === 'resolu') {
                    $ticket->resolution = $data['resolution'];
                }
                $this->logMessage($ticket, $actor, match ($next) {
                    'en_cours'=>'Traitement commencé', 'resolu'=>'Résolution · '.$ticket->resolution, 'ferme'=>'Ticket fermé',
                }, true);
            }
            $ticket->save();
            Inbox::support($ticket, match ($data['statut_ENUM'] ?? null) {
                'en_cours'=>'Ticket en traitement', 'resolu'=>'Ticket résolu', 'ferme'=>'Ticket fermé',
                default=>'Attribution du ticket',
            });
            return response()->noContent();
        });
    }
}
