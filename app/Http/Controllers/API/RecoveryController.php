<?php

namespace App\Http\Controllers\API;

use App\Models\Traveller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class RecoveryController
{
    private const INVALID = 'Code incorrect ou expiré. Vérifiez le code ou demandez-en un nouveau.';

    private function target(Request $request): array
    {
        $data = $request->validate([
            'espace'=>'required|in:professionnel,voyageur',
            'email'=>'required|string|email|max:255',
        ]);
        $email = Str::lower(trim($data['email']));
        $class = $data['espace'] === 'voyageur' ? Traveller::class : User::class;
        return [$class, $email, 'recovery:'.$data['espace'].':'.hash('sha256', $email)];
    }

    private function find(string $class, string $email, bool $lock = false)
    {
        $query = $class::whereRaw('LOWER(email) = ?', [$email]);
        if ($lock) $query->lockForUpdate();
        $matches = $query->limit(2)->get();
        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function send(Request $request)
    {
        [$class, $email, $key] = $this->target($request);
        \App\Services\CodeMail::ensureAvailable();
        abort_unless(Cache::add($key.':cooldown', true, 60), 429, 'Attendez une minute avant de demander un autre code.');
        // Defer the account lookup and delivery until after the public response.
        \Illuminate\Support\defer(function () use ($class, $email, $key) {
            $account = $this->find($class, $email);
            if (!$account) return;
            $code = (string) random_int(100000, 999999);
            $space = $class === Traveller::class ? 'voyageur' : 'professionnel';
            $entry = ['id'=>$account->getKey(), 'version'=>hash('sha256',$account->password),
                'hash'=>Hash::make($code), 'attempts'=>5, 'expires'=>now()->timestamp + 600];
            Cache::put($key, $entry, 600);
            try {
                Mail::raw("Votre code Motoka est $code pour réinitialiser le mot de passe de votre espace $space. Il expire dans 10 minutes. Ne le communiquez à personne. Si vous n’avez rien demandé, ignorez cet e-mail.",
                    fn ($mail) => $mail->to($account->email)->subject("Motoka · Récupération du compte $space"));
            } catch (\Throwable $error) {
                // Keep the same public cooldown for registered and unknown addresses.
                if ((Cache::get($key)['hash'] ?? null) === $entry['hash']) {
                    Cache::forget($key);
                }
                logger()->error('Échec de livraison du code de récupération Motoka.', ['type'=>get_class($error)]);
            }
        });
        return response()->json(['message'=>'Si un compte correspond à cette adresse, un code sera envoyé.'], 202);
    }

    public function reset(Request $request)
    {
        [$class, $email, $key] = $this->target($request);
        $data = $request->validate(['code'=>'required|string|digits:6','password'=>'required|string|min:8|max:72|confirmed']);
        abort_if(strlen($data['password']) > 72, 422, 'Mot de passe trop long (72 octets maximum).');
        return Cache::lock($key.':lock', 15)->block(3, function () use ($key, $class, $email, $data) {
            $entry = Cache::get($key);
            abort_unless($entry && $entry['expires'] > now()->timestamp, 422, self::INVALID);
            if (!Hash::check($data['code'], $entry['hash'])) {
                if (--$entry['attempts'] <= 0) Cache::forget($key);
                else Cache::put($key, $entry, max(1,$entry['expires'] - now()->timestamp));
                abort(422, self::INVALID);
            }
            DB::transaction(function () use ($entry, $class, $email, $data) {
                $account = $this->find($class, $email, true);
                abort_unless($account && $entry['id'] === $account->getKey()
                    && $entry['version'] === hash('sha256',$account->password), 422, self::INVALID);
                $account->update(['password'=>Hash::make($data['password'])]);
                $account->tokens()->delete();
            });
            Cache::forget($key);
            return response()->noContent();
        });
    }
}
