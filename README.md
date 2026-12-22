# Motoka · API Laravel

Motoka gère les agences de transport, leurs succursales, les trajets, les voyageurs, les colis et la caisse. Cette branche `backEvoluer` contient les évolutions issues de `backtest` jusqu’aux notifications internes. État du 19 décembre 2026.

**Pour développer l’interface web**, commencer par le [contrat HTTP](documentation.md), puis suivre la [recette intersuccursales](documentation.md#recette). Le client de référence est [motoka-mobile-admin sur adminAgence](https://github.com/Avicenne1/motoka-mobile-admin/tree/adminAgence). Vérifier que les deux copies incluent la migration `000001_inbox` et les écrans de support avant de comparer leurs comportements.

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

Sauvegarder la base, conserver `.env` et `APP_KEY`, installer les dépendances puis exécuter `php artisan migrate:status` et `php artisan migrate`. Les [migrations](database/migrations) des 15, 16, 18 et 19 décembre s’appliquent dans l’ordre du dépôt. Éviter `migrate:fresh` sur une base à conserver.

| Évolution | Effet à vérifier après migration |
|---|---|
| Abonnements et maintenance | Formules reliées aux agences, historique et dépenses d’entretien |
| Billetterie et colis | Références, places, émission, tarification, contrôle de remise |
| Finance et paie | Journal par devise, annulations, unicité de la paie par chauffeur et mois |
| Départs et arrivées | Branche destinataire distincte, signalements et confirmations datés |
| Réception | Reprise des colis des courses terminées avec arrivée confirmée et destination connue |
| Notifications | Boîte personnelle dans la table inbox, lecture par destinataire |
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

## Étape 19 · Statistiques du tableau de bord

Les administrateurs peuvent comparer les recettes, les dépenses et le solde sur 7, 30 ou 90 jours en CDF ou en USD. Le solde est comparé à la période précédente de même durée. Les courses terminées sont attribuées à la succursale de départ. Pour chaque véhicule, le calcul déduit des recettes de course les frais d’entretien et les dépenses directement rattachées. Les coûts sans lien avec le véhicule restent hors de cette estimation.

Le [contrôleur](app/Http/Controllers/API/DashboardController.php) expose `GET /api/dashboard/statistiques`. Voir les filtres dans le [contrat API](documentation.md). Aucune migration supplémentaire pour cette étape.

## Étape 20 · Itinéraires et passages

Une ligne peut comporter jusqu’à trois succursales intermédiaires ordonnées. Le départ, les étapes et l’arrivée doivent alors être distincts et appartenir à la même agence. Les étapes et la suppression sont verrouillées dès qu’une course utilise la ligne.

Le chauffeur signale son passage à la prochaine étape après confirmation du départ. La fiche de course affiche les heures enregistrées par le serveur et se rafraîchit toutes les 20 secondes. Un oubli de passage ne bloque pas l’arrivée. Le suivi repose sur les déclarations du chauffeur, sans collecte GPS continue. Google Maps reçoit les points du trajet à l’ouverture de la carte et utilise les adresses des arrêts intermédiaires. Vérifier les adresses avant le départ.

Exécuter `php artisan migrate` avant de déployer le mobile. La migration `2026_12_19_000002_route_stops` ajoute les colonnes JSON facultatives `itineraries.etapes` et `courses.passages`.

## Étape 21 · Suivi GPS

Dans la fiche d’une course en cours, le chauffeur affecté peut activer ou arrêter le partage. Les administrateurs autorisés voient la dernière position, la trace et les relevés des dernières 24 h. Le mobile actualise la fiche GPS toutes les 15 secondes. Le partage cesse lorsque la fiche perd le focus, quand l’application passe en arrière-plan (y compris pour le guidage externe) ou à l’arrivée. Il faut le réactiver au retour.


Exécuter `php artisan migrate` et activer le planificateur Laravel (`php artisan schedule:run` chaque minute en production ou `php artisan schedule:work` en local). La tâche horaire `positions:purge` supprime les relevés de plus de 24 h. Sans planificateur, ils restent en base hors de la fenêtre visible.

## Étape 22 · Flotte en circulation

Les administrateurs accèdent à **Plus → Flotte en circulation**. Les alertes sur cet écran distinguent un départ confirmé plus de 15 minutes après l’heure prévue, un signal interrompu depuis plus de 2 minutes et un arrêt d’au moins 10 minutes dans un rayon de 100 m. Le dernier point connu peut être ancien. Une interruption peut correspondre à un arrêt volontaire du partage.

Le suivi en arrière-plan nécessite une compilation native avec les permissions Expo Location et une activation explicite par le chauffeur. Expo Go conserve le partage au premier plan. La localisation peut être suspendue par le système. Seul le suivi au premier plan s’arrête à la sortie de la fiche.

## Étape 23 · Horaires et réservations

Dans le formulaire de course, saisir le départ et, si connue, l’arrivée prévue en heure locale, date comprise. Les horaires peuvent traverser minuit. L’arrivée réelle reste signalée et confirmée séparément. Le GPS sert au suivi de la flotte sans calculer l’heure d’arrivée.

Dans **Courses → Détail → Passagers et billets**, réserver avant le départ, sélectionner les places ou conserver l’attribution automatique. Confirmer la réservation en émettant le billet. Le QR contient uniquement son numéro. Le contrôle en ligne par scan ou saisie manuelle valide un voyageur. L’annulation libère les sièges avant embarquement. Le contrôle ne déclenche aucun paiement.

Exécuter `php artisan migrate` avant la mise à jour du mobile. La migration `2026_12_19_000004_booking_seats` numérote les sièges des réservations existantes non annulées dans l’ordre des identifiants par course.

## Étape 24A · Manifeste et billets individuels

Dans **Courses → Détail → Passagers et billets**, saisir le premier voyageur puis un nom par place supplémentaire. Les noms suivent l’ordre des sièges choisis. L’émission produit un QR par personne. Vérifier le nom et le siège avant de valider le scan ou le code saisi. Le manifeste indique les présences et les voyageurs sans contrôle. Un départ avec des absents demande confirmation dans la fiche mobile.

Pour un ancien groupe, le QR d’origine correspond désormais au premier siège. Utiliser **Compléter les noms** puis distribuer les QR individuels. Les anciens contrôles collectifs restent enregistrés pour toutes les places concernées. La réservation reste unique pour le calcul du tarif. Toute annulation du groupe est bloquée dès le premier embarquement.

Exécuter `php artisan migrate` avant de déployer les clients. La migration `2026_12_21_000001_individual_tickets` crée et remplit `voyageurs`. Mettre à jour les anciens clients qui supposaient un QR collectif.

## Étape 24B · Règlements des billets

Dans **Courses → Passagers et billets → Règlements et reçus**, choisir la réservation ou un siège. Après émission, saisir un paiement intégral ou une avance en CDF. Les paiements collectifs sont affectés dans l’ordre du manifeste. Un administrateur peut enregistrer un remboursement motivé, dans l’ordre inverse pour un groupe. Les reçus restent consultables et partageables après remboursement. Rembourser les montants encaissés avant d’annuler.

Le mobile demande confirmation au contrôle d’un billet avec solde dû. Au départ, choisir **En cours** dans la fiche de la course. Un second avertissement indépendant apparaît s’il manque des contrôles, même pour les places payées. Il reste possible de confirmer le départ.

Les règlements sont déclaratifs. Ils ne déclenchent aucun transfert bancaire ou Mobile Money. La part agence continue d’être enregistrée à la clôture selon les règles existantes. Elle peut différer des règlements nets et ne doit pas être additionnée à ces derniers. Les anciens billets sans règlement individuel apparaissent avec leur tarif à recevoir. Vérifier les paiements historiques avant toute saisie.

Appliquer `php artisan migrate` avant déploiement. La migration `2026_12_21_000002_ticket_payments` crée le journal des règlements et les soldes par voyageur.

## Étape 24C · Caisse journalière

Dans **Plus → Finances → Caisse journalière**, choisir une agence, une date de Lubumbashi et une devise. La vue agence regroupe les succursales et les écritures sans succursale. Ouvrir le détail d’une succursale pour voir les mouvements par agent et par mode, les créances par siège et les parts des courses terminées.

1. Ouvrir la caisse du jour avec le fond initial, y compris zéro. L’ouverture prend en compte les mouvements déjà saisis depuis minuit. Une journée sans ouverture reste consultable.
2. Vérifier les règlements, remboursements, dépenses et autres recettes. Les espèces attendues sont le fond initial plus les entrées en espèces moins les sorties en espèces. Carte et Mobile Money sont suivis séparément. Les opérations sans mode renseigné restent hors du comptage physique.
3. Terminer les opérations de la journée avant de clôturer, y compris les courses générant une écriture. Saisir les espèces comptées et expliquer tout écart. Le bilan figé conserve les créances connues à la clôture. Les règlements ultérieurs figurent au jour de leur saisie.
4. La clôture est définitive pour la succursale, la devise et le jour. Elle bloque les écritures financières datées de cette journée. Aucun report automatique du fond au lendemain.

La caisse suit les encaissements. Le rapport financier existant suit notamment les parts agence à la clôture des courses. Pour les courses à billets, la caisse exclut cette écriture automatique de ses entrées afin de compter uniquement les règlements réels. Les parts chauffeur et agence sont affichées séparément, sans transfert automatique.

Appliquer `php artisan migrate` pour créer `journees_caisse` avant de déployer les contrôles de clôture.

## Étape 25 · Documents et rapports

- **Courses → Passagers et billets** donne accès au manifeste PDF ou Excel, et au billet PDF individuel avec QR. Un billet annulé ou dépourvu de nom ne peut pas être exporté.
- **Règlements et reçus** propose un PDF par opération, y compris les remboursements.
- **Colis** propose le bordereau PDF avec l’expéditeur, le destinataire et le trajet. Le code de retrait reste confidentiel.
- **Finances → Bilan** propose le rapport PDF ou Excel. Ouvrir les filtres, choisir le jour, le mois ou l’année en cours, puis appliquer. Pour une période passée, renseigner les deux dates. Les devises restent séparées.
- **Finances → Caisse journalière** propose la clôture d’une succursale en PDF ou Excel une fois la caisse fermée.

L’administrateur d’agence peut personnaliser le logo depuis le bilan. Le superAdmin doit sélectionner une agence et appliquer son filtre. Le nom, la couleur et les coordonnées proviennent du profil de l’agence. Les documents consolidés toutes agences utilisent Motoka. Limiter le partage des billets, manifestes et rapports aux personnes autorisées.

Installer les dépendances Composer du dépôt et activer GD et ZIP. Les logos dédiés sont conservés sur le disque Laravel local dans `document-logos`. Prévoir un stockage persistant. Aucune migration SQL supplémentaire.

## Étape 26 · Dépenses et rentabilité

Dans **Finances → Dépense**, sélectionner une course pour reprendre sa succursale de départ et son véhicule. Un administrateur peut aussi choisir un véhicule seul. Un chauffeur ne peut sélectionner que ses propres courses. Les catégories incluent péage, stationnement, mission et réparation. Pour le carburant, le volume acheté en litres est facultatif.

Dans **Finances → Bilan → Analyser la rentabilité**, appliquer les filtres du bilan et sélectionner la devise et le regroupement. Le résultat correspond aux recettes du journal moins les dépenses enregistrées, hors annulations. Les montants liés aux courses reposent sur la part de l’agence. Les dépenses de paie et d’entretien déjà enregistrées ne doivent pas être saisies de nouveau.

Les charges communes ne sont pas ventilées arbitrairement. Elles figurent dans « Non affecté » et dans le résultat global. Les litres renseignés indiquent les achats documentés. Le module ne mesure pas la consommation réelle du moteur. Les dates sont celles des écritures. Retirer le filtre de dates pour suivre un trajet dont les frais et les recettes couvrent plusieurs jours.

Déployer `php artisan migrate` pour créer les affectations facultatives dans `depenses`. Le démarrage de Laravel neutralise les espaces émis pendant l’enregistrement des fournisseurs afin de préserver les signatures binaires PDF et XLSX.

## Inscription autonome

Le parcours public vérifie l’e-mail de l’administrateur avant de créer l’agence et le compte dans une transaction. La formule Starter doit exister dans `abonnements`. Le seeder `php artisan db:seed --class=AbonnementSeeder` initialise les offres manquantes. Aucune migration supplémentaire pour ce parcours.

Utiliser un cache persistant partagé entre les instances pour les codes, les verrous et la limitation des tentatives. L’envoi est synchrone. Avec `MAIL_MAILER=log` en développement, consulter le journal Laravel pour le code de test. En production, configurer un transport d’envoi réel et l’adresse d’expédition. Garder les journaux de développement privés.

Consulter la [documentation API](documentation.md) pour les deux requêtes d’inscription et les champs attendus.
