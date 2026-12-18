# Motoka · API Laravel

Motoka gère les agences de transport, leurs succursales, les trajets, les voyageurs, les colis et la caisse. Cette branche `backEvoluer` contient les évolutions issues de `backtest` jusqu’au support à deux niveaux. État du 18 décembre 2026.

**Pour développer l’interface web**, commencer par le [contrat HTTP](documentation.md), puis suivre la [recette intersuccursales](documentation.md#recette). Le client de référence est [motoka-mobile-admin sur adminAgence](https://github.com/Avicenne1/motoka-mobile-admin/tree/adminAgence). Vérifier que les deux copies incluent la migration `000004_support_levels` et les écrans de support avant de comparer leurs comportements.

## Démarrage local

Prérequis du projet dans [composer.json](composer.json) et `composer.lock`. Utiliser PHP compatible avec le verrou Composer, Composer et PDO SQLite pour le parcours ci-dessous. Le manifeste demande PHP ^8.2, Laravel 12 et Sanctum 4.

Pour une **installation neuve**, ouvrir PowerShell à la racine Laravel et préparer les fichiers locaux.

```powershell
composer install
if (!(Test-Path .env)) { Copy-Item .env.example .env }
if (!(Test-Path database/database.sqlite)) { New-Item database/database.sqlite -ItemType File }
```

Vérifier `DB_CONNECTION=sqlite` et le chemin de la base dans `.env`. Générer la clé uniquement si `APP_KEY` est vide. Une clé existante sert notamment à vérifier les codes de remise.

```powershell
php artisan key:generate
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

Ouvrir [le test public](http://127.0.0.1:8000/api/test). Pour disposer d’un compte de développement sur une base vide, examiner [SuperAdminSeeder](database/seeders/SuperAdminSeeder.php) avant de lancer `php artisan db:seed --class=SuperAdminSeeder`. Réserver les identifiants de démonstration au local. La migration des abonnements initialise déjà les formules.

### Mise à niveau depuis backtest

Sauvegarder la base, conserver `.env` et `APP_KEY`, installer les dépendances puis exécuter `php artisan migrate:status` et `php artisan migrate`. Les [migrations](database/migrations) des 15, 16 et 18 décembre s’appliquent dans l’ordre du dépôt. Éviter `migrate:fresh` sur une base à conserver.

| Évolution | Effet à vérifier après migration |
|---|---|
| Abonnements et maintenance | Formules reliées aux agences, historique et dépenses d’entretien |
| Billetterie et colis | Références, places, émission, tarification, contrôle de remise |
| Finance et paie | Journal par devise, annulations, unicité de la paie par chauffeur et mois |
| Départs et arrivées | Branche destinataire distincte, signalements et confirmations datés |
| Réception | Reprise des colis des courses terminées avec arrivée confirmée et destination connue |
| Assistance | Historique, affectation, rattachement à l’agence et séparation interne / Motoka |

Contrôler les anciens dossiers sans destination et les courses sans commission enregistrée. Les migrations ne permettent pas de déduire un taux historique absent. La séparation du support classe les tickets avec agence en interne et ceux sans agence chez Motoka. Les anciennes affectations internes à un super administrateur sont retirées.

## Repères pour la maintenance

- [Routes](routes/api.php) et [contrôleurs](app/Http/Controllers/API) pour les droits, les entrées et les transitions. [ActiveAccount](app/Http/Middleware/ActiveAccount.php) et [SubscriptionQuota](app/Http/Middleware/SubscriptionQuota.php) contrôlent aussi les accès.
- [CourseControlleur](app/Http/Controllers/API/CourseControlleur.php) orchestre affectation, disponibilité, clôture, recette, réception et commission. [ColisController](app/Http/Controllers/API/ColisController.php) gère la remise.
- [FinanceScope](app/Http/Controllers/API/FinanceScope.php) centralise les règles de caisse. [TicketSupportController](app/Http/Controllers/API/TicketSupportController.php) définit la visibilité des conversations.
- [Tests fonctionnels](tests/Feature) pour les cas acceptés et refusés. La recette HTTP du dépôt mobile utilise un serveur séparé et une base temporaire.

```powershell
php artisan route:list --path=api
php artisan test
git diff --check
```

Avant publication, vérifier les tests avec la configuration de test SQLite en mémoire de [phpunit.xml](phpunit.xml). Comparer l’inventaire HTTP aux routes et reporter le même contrat dans `src/documentation.md` côté mobile. Aucun secret, jeton, fichier de base ou code de retrait réel ne doit figurer dans les exemples.
