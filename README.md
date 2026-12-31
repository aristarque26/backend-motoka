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

## Signalements hors connexion

Exécuter `php artisan migrate` avant de déployer le client mobile. La migration `2026_12_22_190000_course_signal_references` ajoute les références de départ et d’arrivée. La nouvelle tentative d’un signalement accepté ne crée pas de seconde notification. Le chauffeur ne confirme pas la course lui-même. Voir [le contrat API](documentation.md).

## Notifications push (étape 31)

Depuis **Plus → Notifications → Réglages**, chaque utilisateur peut activer son appareil et choisir les catégories à recevoir sur tous ses appareils. Les alertes internes restent accessibles dans Expo Go. Une ouverture depuis une notification système recharge le détail avec la session courante.

Appliquer `php artisan migrate`. Lancer `php artisan schedule:work` en local ou planifier `php artisan schedule:run` chaque minute en production. Si la sécurité renforcée Expo est active, définir `EXPO_ACCESS_TOKEN` uniquement côté serveur.

- `abonnements:alertes` avertit les administrateurs d’agence à 8 h (Lubumbashi), une fois dans les sept derniers jours puis une fois à partir de la veille de l’échéance.
- `motoka:push` traite chaque minute au plus 100 envois, puis consulte les reçus après 15 minutes. Un état `confirmed` indique une acceptation par le fournisseur, sans garantie de lecture. Les refus pour limite de débit autorisent quatre tentatives au total. Une réponse incertaine reste en état `unknown` sans réexpédition automatique. Un jeton signalé comme invalide par DeviceNotRegistered est supprimé.

Tester sans envoi externe avec `php artisan test --filter=PushTest`.

## Évaluation des chauffeurs (étape 33)

Après `php artisan migrate` côté serveur, ouvrir **Plus → Chauffeurs → Fiche du chauffeur → Performance**. Choisir **À noter**, sélectionner les étoiles et confirmer. Une seule évaluation administrative est autorisée par course terminée. Le même écran affiche les commentaires, la ponctualité, l’activité des quatre dernières semaines et le classement du périmètre administré.

## Plan des sièges (étape 34)

Appliquer `php artisan migrate` sur le serveur. Dans **Véhicules → Fiche du véhicule → Sièges**, choisir la disposition et toucher les numéros à bloquer avant d’enregistrer. Dans la billetterie de la course, ouvrir **Voir le plan des sièges** ou sélectionner les sièges dans l’ordre des voyageurs pendant une réservation. L’attribution automatique ignore aussi les sièges bloqués.

## Réservation administrative (étape 35)

**Courses → Réserver** affiche les départs et les places disponibles. Choisir les sièges, renseigner les voyageurs et sélectionner le délai d’émission du billet. Le mobile propose 30 minutes par défaut. Une réservation sans limite reste active jusqu’à son traitement.

Appliquer `php artisan migrate`. Le planificateur Laravel exécute `reservations:expirer` chaque minute. Pour tester uniquement les échéances en local, lancer `php artisan reservations:expirer`. L’ouverture de la fiche course et les opérations de billetterie contrôlent aussi les échéances. Les billets émis sont préservés.

## Recherche publique de voyages (étape 36A)

Après `php artisan migrate`, les anciennes courses restent privées. Pour publier un départ, ouvrir le formulaire de course avec un compte administrateur, sélectionner les deux succursales, choisir un départ futur et activer **Publier le voyage**. Renseigner le tarif passager sur l’itinéraire pour permettre la comparaison. Désactiver la publication pour retirer le voyage.

Depuis l’accueil ou la connexion, **Trouver un voyage** permet de rechercher par ville et par date, puis de comparer les départs par horaire ou tarif. La recherche publique est en lecture seule. La réservation nécessite un compte voyageur.

## Compte voyageur et réservation autonome (étape 36B)

Appliquer `php artisan migrate` et maintenir le planificateur des expirations actif. Depuis **Trouver un voyage**, choisir un départ publié avec tarif passager et places disponibles. **Réserver** ouvre la connexion ou la création du compte voyageur. Sélectionner les sièges et renseigner un nom par place.

**Mes voyages et billets** affiche les dossiers du compte, les QR individuels et le profil. Les paiements restent gérés en agence.

## Paiement au guichet (étape 37)

Après `php artisan migrate`, les nouvelles réservations en ligne restent valables jusqu’à deux heures avant le départ par défaut. Choisir la marge dans le formulaire de la course publiée. Le voyageur voit le guichet, sa référence et la date limite en heure de Lubumbashi. Les anciennes réservations conservent leur échéance.

Dans **Passagers et billets → À encaisser**, rechercher la référence du client. Après réception en espèces du montant choisi, au moins égal au minimum convenu, confirmer l’encaissement une seule fois. Chaque voyageur reçoit alors son billet dans **Mes voyages**. Aucun appel ni transfert Mobile Money n’est requis. Maintenir le planificateur Laravel actif pour libérer les places impayées à l’échéance.

## Billet individuel

Dans **Mes voyages**, ouvrir la réservation puis choisir le passager pour afficher son QR et partager ou imprimer son billet A5. Sur Android, « Enregistrer le PDF » permet de choisir un dossier. Sur iOS, utiliser le menu de partage. Chaque passager a sa propre référence, même pour une réservation groupée.

L’espace voyageur utilise `GET /api/voyageur/reservations/{id}/billets/{person}` avec le jeton du titulaire et l’identifiant individuel `voyageurs[].id`. Les horaires sont affichés à l’heure de Lubumbashi. Télécharger un billet ne déclenche aucun paiement ni nouvel enregistrement d’embarquement.

## Portefeuille hors connexion

Ouvrir **Mes voyages** en ligne et attendre la confirmation de disponibilité hors connexion. L’application conserve dans Expo SecureStore les réservations à venir de la session et du serveur courants. En cas de coupure, rouvrir **Espace voyageur** pour présenter un QR. La copie disparaît à la déconnexion et les billets sont masqués à l’heure prévue du départ. En cas de retard ou de changement, actualiser en ligne.

Le PDF distingue le tarif, le paiement et le solde du siège des totaux de la réservation groupée. Enregistrer le PDF avant la coupure pour l’ouvrir ensuite avec le lecteur du téléphone. Les PDF exportés restent dans le dossier choisi après la déconnexion.

## Alertes et profil voyageur

Les alertes utilisent `GET /api/voyageur/reservations?wallet=1` pour synchroniser les réservations en attente et les billets actifs. Les reports sont détectés par comparaison avec la dernière synchronisation de cette session. La version installée propose des rappels locaux facultatifs à 2 h et 30 min du départ et 1 h avant l’échéance du guichet. Ouvrir l’espace voyageur en ligne pour mettre à jour les rappels après un changement. Expo Go affiche les alertes internes.

Le profil donne accès au thème de l’application et au changement de mot de passe via `PUT /api/voyageur/mot-de-passe`. La session courante est conservée. Les autres sessions sont révoquées côté serveur.

## Mot de passe oublié

Les deux formulaires de connexion proposent une récupération par code e-mail à six chiffres. Le code est lié à l’espace choisi et expire après dix minutes ou cinq erreurs. Après succès, se reconnecter avec le nouveau mot de passe. Les sessions du compte concerné sont révoquées.

Le backend requiert un cache persistant partagé et un transport e-mail configuré. En développement local, `MAIL_MAILER=log` écrit les messages dans les journaux Laravel et ne livre aucun e-mail. Réserver cette configuration aux données de test. Pour une livraison réelle, configurer `MAIL_MAILER=smtp`, les paramètres du fournisseur et l’expéditeur, puis actualiser la configuration Laravel. Voir la section « Récupération de compte sans connexion » de la documentation API.

## Suivi public des colis et vérification des billets

Choisir **Suivre un colis ou vérifier un billet** depuis la connexion, l’accueil ou la recherche de voyages. Scanner le QR du bordereau ou du billet, ou saisir la référence complète. Une connexion Internet est nécessaire. Le suivi utilise `POST /api/public/verification` sans jeton. La consultation ne déclenche ni retrait ni embarquement. Garder le QR du billet confidentiel et réserver le code de retrait au guichet.

## Destination et partage des colis

Après déploiement du backend, exécuter `php artisan migrate`. La migration reprend les destinations connues à partir des réceptions et des courses non annulées. Les nouveaux colis nécessitent une destination dans la même agence. Depuis une course, le formulaire reprend directement ses succursales.

Dans **Colis → En attente d’envoi**, choisir une course du même trajet puis confirmer. Le bouton WhatsApp prépare uniquement la référence publique du colis. Le choix du contact et la confirmation de l’envoi restent à la personne qui partage.

## Intelligence financière et rentabilité — phase A

Appliquer les migrations du backend avec `php artisan migrate`. Sur **Nouveau colis**, choisir le payeur. Le destinataire règle à l’arrivée, l’expéditeur paie au dépôt et le paiement partagé permet de saisir un acompte. Un colis gratuit ne génère aucun encaissement.

Dans **Colis**, ouvrir les règlements pour solder le transport, consulter l’historique, générer les reçus PDF ou enregistrer un remboursement autorisé. Le paiement intégral précède la remise. Les anciens colis actifs à vérifier nécessitent une reprise justifiée par un administrateur. Cette reprise ne crée aucun mouvement de caisse. Les paiements externes sont enregistrés manuellement. Voir la documentation API pour les devises, les autorisations et les contrôles de caisse.

## Intelligence financière et rentabilité — phase B

Appliquer la migration `2026_12_23_000010_trip_reconciliation` avec `php artisan migrate` avant la mise à jour des clients. Dans **Courses → Paiement**, le prix retenu se compare aux billets émis et au fret. Le détail sépare les montants payés et restant dus par devise. Une différence de tarif, des USD ou un ancien paiement inconnu demandent une justification avant de confirmer l’arrivée.

La clôture conserve une copie du bilan. Les paiements ultérieurs mettent à jour la situation courante. Pour les courses suivies, la part agence reste dans le journal sans nouvel encaissement en caisse. Les clients doivent transmettre la version du bilan affiché. Voir la phase B de la documentation API.

## Intelligence financière et rentabilité — phase C

Appliquer `php artisan migrate` côté serveur. Dans **Finances → Caisse → Transferts**, sélectionner la devise et la succursale. Le siège peut demander un reversement. La succursale peut envoyer des espèces à une autre succursale de la même agence ou au siège. Utiliser **En cours** pour traiter une demande existante. Un second agent confirme les fonds effectivement reçus.

En cas de refus, les espèces restent en transit jusqu’à la confirmation du retour par le guichet de départ. La caisse concernée doit être ouverte pour chaque entrée ou sortie. Les montants sont visibles dans les rapports et les exports sans gonfler les recettes. Voir la phase C de la documentation API.

## Intelligence financière et rentabilité — phase D

Dans Finances → Caisse → Chauffeurs, choisir une succursale de départ puis un chauffeur. Les comptes cumulent les parts de course en CDF, les avances, les versements et les restitutions. La marge estimée exclut les frais généraux et le salaire fixe. Les commissions salariales restent dans la paie mensuelle.

Appliquer la migration `2026_12_23_000012_driver_accounts` sur le serveur avant la mise à jour mobile. Rapprocher les parts historiques déjà versées avec les justificatifs et utiliser « Déjà perçu hors caisse » avant de régler un solde. Les écritures en espèces nécessitent une caisse ouverte. Voir la phase D de la documentation API.

## Pilotage financier — phase E

Ouvrir Finances → Bilan → Analyser la rentabilité. La vue Priorités signale les courses déficitaires, les dépenses à contrôler et les charges sans course. Par mois montre les résultats mensuels de la sélection. Le classement compare les courses, véhicules, itinéraires ou succursales selon le résultat et affiche le ratio résultat / recettes. Les alertes reposent sur la médiane du poste dans la période et la devise sélectionnées. Voir la phase E de la documentation API.

## Budgets mensuels — phase F

Appliquer la migration `2026_12_23_000013_monthly_budgets` avant de déployer le code qui enregistre les dépenses. Ouvrir Finances → Bilan → Budgets mensuels et choisir la succursale, le mois et la devise. Les six enveloppes déterminent le budget global. Les alertes à 80 % et 100 % ne bloquent aucune dépense. La projection du mois courant repose sur le rythme moyen de dépense. Les charges enregistrées au siège sans succursale sont exclues. Voir la phase F de la documentation API.

## Créances et dettes — phase G

Appliquer la migration `2026_12_24_000014_supplier_debts` et activer le planificateur Laravel pour les alertes de 08 h 15, heure de Lubumbashi. Dans Finances → Bilan → Créances et dettes, suivre les billets émis et les colis impayés, enregistrer les factures par succursale et régler les fournisseurs en espèces. Chaque règlement crée une dépense. Ne pas ressaisir ce paiement dans le journal. Voir la phase G de la documentation API.

## Contrôle financier — phase H

Appliquer la migration `2026_12_24_000015_financial_control` avant le déploiement. Dans Finances → Bilan → Contrôle financier, consulter les écritures, les doublons possibles et les demandes. Les administrateurs centraux gèrent les plafonds individuels par opération et devise. Aucune limite n’est fixée par défaut. Le dépassement d’un plafond pour une dépense manuelle produit une demande HTTP 202 sans écriture comptable. Les décisions et les annulations sont tracées à partir de la migration. Voir la phase H de la documentation API pour les limites et les circuits concernés.

## Identité visuelle — phase I

Dans Plus → Identité de l’agence, un administrateur d’agence peut choisir un logo et une couleur, puis vérifier le rendu clair et sombre avant enregistrement. Le super administrateur sélectionne d’abord une agence. Les autres membres de l’équipe bénéficient de l’identité publiée. Les prochains documents utilisent les mêmes ressources. Le stockage privé des logos et la colonne couleur_primaire existante sont réutilisés. Voir la phase I de la documentation API.

## Documents commerciaux — phase J

Appliquer la migration `2026_12_24_000016_agency_documents`. Ouvrir Plus → Identité de l’agence → Documents commerciaux. Configurer l’en-tête, les coordonnées, la mention commerciale, le remerciement, le pied de page et les consignes par type. Vérifier un spécimen dans la fenêtre d’impression avant publication. Les textes s’appliquent également aux rééditions des PDF. Les billets de l’équipe et des voyageurs utilisent le même modèle A5. Voir la phase J de la documentation API.

## Règles commerciales — phase K

Appliquer la migration `2026_12_24_000017_commercial_rules` et mettre à jour les clients de réservation avant de publier les premières conditions. Plus → Règles commerciales permet de régler le délai de réservation en ligne, le minimum à encaisser au guichet, les limites d’embarquement, d’annulation et de modification, le poids maximal par colis et les consignes de transport et de report. Par défaut le paiement au guichet reste intégral. Les nouvelles conditions ne remplacent pas celles des dossiers antérieurs. Voir la phase K de la documentation API.

## Phase L — Annuaire des agences

Depuis **Voyageur → Agences de transport**, recherchez une agence ou une ville, consultez les trajets, les conditions et les départs, puis sélectionnez une course pour réserver. Les favoris sont liés au compte voyageur. Une agence sans départ public à venir disparaît temporairement de l’annuaire et de la liste des favoris, sans effacer la préférence.

Dans **Plus → Identité de l’agence**, l’administrateur peut renseigner une présentation publique et autoriser la diffusion du logo. Après remplacement, vérifier le choix de visibilité avant de confirmer. La couleur de l’agence s’applique à sa fiche. Le reste de l’espace public conserve la marque Motoka.

Appliquer la migration `2026_12_26_000018_agency_directory` avec `php artisan migrate` côté serveur avant de déployer la mise à jour mobile.

## Phase M — Fidélisation et avis

Appliquer la migration `2026_12_26_000019_agency_reviews` avec `php artisan migrate` avant la mise à jour mobile.

- **Voyageur → Mes voyages → Voyages terminés** permet de filtrer par agence et de donner une note de 1 à 5 avec un commentaire facultatif de 400 caractères maximum. Le compte qui a réservé peut envoyer un seul avis par course terminée, si au moins un billet de sa réservation active a été contrôlé.
- **Voyageur → Alertes** affiche jusqu’à dix départs encore publics, publiés ou republiés depuis l’ajout aux favoris. Actualisation chaque minute dans l’espace voyageur ouvert. Le compteur indique les alertes disponibles, y compris celles déjà consultées. Aucune notification système en arrière-plan pour ces départs.
- **Plus → Identité de l’agence → Satisfaction des voyageurs** affiche la moyenne, le nombre d’avis et les commentaires par pages de dix pour l’administrateur de l’agence et le super administrateur. Les coordonnées et les identifiants des voyageurs sont exclus de la réponse.

## Phase N1 à N3 — Fidélité par agence

Appliquer la migration `2026_12_26_000020_agency_loyalty` avec `php artisan migrate` avant le déploiement.

- **Plus → Fidélité voyageurs** permet au super administrateur et à l’administrateur de l’agence de configurer les crédits. Programme initialement désactivé. Les réglages proposés sont 10 points par voyage et une validité de 12 mois.
- À la confirmation de l’arrivée, le compte voyageur qui a réservé reçoit un crédit par course si au moins un billet de sa réservation non annulée est payant, intégralement payé et contrôlé. Les réservations de groupe donnent un seul crédit. Aucun rattrapage pour les courses déjà clôturées.
- **Espace voyageur → Profil → Ma fidélité** présente les soldes par agence et l’historique paginé. La désactivation suspend les crédits futurs. Chaque crédit garde sa date d’expiration initiale et reste dans l’historique après expiration.
- Le cumul et la consultation des points sont complétés par les règles de la phase N5.

## N4 — Catalogue des récompenses

Appliquer la migration `2026_12_26_000021_loyalty_rewards` avec `php artisan migrate` avant le déploiement mobile.

Dans **Plus → Fidélité voyageurs → Catalogue des récompenses**, choisir **Ajouter une récompense** ou toucher une offre pour la modifier. Définir un nom, un avantage et un seuil de points. La visibilité est désactivée par défaut. Pour retirer une offre du catalogue voyageur, désactiver sa visibilité et enregistrer.

Dans **Profil → Ma fidélité**, chaque carte affiche les offres visibles de son agence par ordre de points croissant, avec la progression vers chaque seuil. Un programme suspendu masque les récompenses. Atteindre un palier ne débite aucun point et ne change pas le prix du billet.

## N5 — Utiliser des points pour une réservation individuelle

Appliquer `2026_12_26_000022_loyalty_redemptions` via `php artisan migrate` avant la mise à jour du mobile. Ne pas retirer la migration sur une base contenant des utilisations de points sans préserver les débits et les tarifs d’origine.

1. Le voyageur choisit un siège puis une offre de l’agence. Il vérifie la réduction, le nouveau total et son solde avant de confirmer. Une seule offre est autorisée sur un dossier individuel en CDF.
2. Pour un dossier déjà réservé et encore impayé, le titulaire ouvre **Mes voyages → Utiliser mes points au guichet** et confirme sur son appareil. L’agent actualise ensuite la réservation. Il ne peut pas dépenser les points du voyageur à sa place.
3. Le guichet encaisse le tarif réduit ou l’acompte calculé sur ce tarif. Pour une remise totale, il émet le billet sans règlement. Le délai de retrait reste applicable.
4. Les points sont réservés dès la confirmation de l’offre, en commençant par les crédits qui expirent le plus tôt. L’émission du billet rend le débit définitif tant que la réservation reste valide. Une expiration ou une annulation acceptée libère les points encore valides. Un remboursement seul ne libère pas les points.

## N6 — Statistiques de fidélité

Dans **Plus → Fidélité voyageurs**, les onglets **Statistiques**, **Programme** et **Récompenses** séparent le suivi des résultats et les réglages. L’administrateur de l’agence et le super administrateur peuvent consulter le cumul depuis le premier crédit, même si le programme est suspendu. Le bouton d’actualisation recalcule les indicateurs.

- Un membre est un compte ayant reçu des points dans l’agence. Le taux de retour mesure la part des membres crédités sur au moins deux courses distinctes. Il reste indéfini si le programme n’a aucun membre.
- Les points distribués se répartissent entre disponibles, réservés, consommés et expirés. Une réservation sans billet ne bloque les points que jusqu’à son échéance. L’expiration concerne uniquement le reliquat des crédits.
- Les remises comprennent les trajets offerts et les réductions sur les billets émis, hors réservations annulées. Chaque billet compte une fois même si plusieurs crédits ont servi à financer sa remise.
- Les deux classements montrent les dix premiers voyageurs par nombre de voyages crédités et les dix premières versions d’offres par nombre de billets. Les versions sont séparées pour préserver les anciennes conditions.

Aucune nouvelle migration pour N6. Les migrations de fidélité jusqu’à `000022_loyalty_redemptions` doivent être appliquées.

## N7 — Impact financier de la fidélité

Dans **Finances → Bilan → Analyser la rentabilité**, choisir **CDF**, puis ouvrir **Impact de la fidélité**. Le périmètre suit les droits de l’administrateur et les filtres d’agence et de succursale de départ.

Le rapport sélectionne les courses avec au moins un dossier fidélité, y compris un dossier annulé ou expiré. Les dates portent sur le départ prévu, en heure de Lubumbashi. Pour chaque course, il reprend tous les billets émis et non annulés en CDF, y compris ceux au plein tarif, et toutes les écritures en CDF liées à cette course. Le bilan général utilise les dates des écritures. Ces deux vues peuvent donc porter sur des mouvements différents.

- Le tarif brut correspond au tarif net des billets augmenté des remises. La valeur faciale des trajets offerts est déjà incluse dans les remises.
- Le résultat comptabilisé correspond aux recettes de l’agence moins les charges affectées à la course. Les remises ne sont jamais déduites une seconde fois. La part de l’agence peut différer du tarif net selon le contrat du chauffeur.
- Les remboursements portent sur les dossiers fidélité. Le rapport distingue les points restitués à la libération de la réservation et ceux déjà expirés à cette date. Un même point peut être réutilisé puis restitué plusieurs fois.
- **À vérifier** limite les totaux et la liste aux courses présentant des écarts. Ouvrir une course pour retrouver les numéros de réservation et les motifs. Aucune correction automatique des écritures.
- Le bilan de course affiche les remises et la valeur des trajets offerts lors du contrôle avant clôture. Les anciens bilans archivés restent inchangés.

Aucune migration supplémentaire pour N7 après la migration de N5.

## N8 — Alertes de fidélité

Appliquer la migration `2026_12_26_000023_loyalty_alerts` avec `php artisan migrate` avant de mettre à jour le mobile.

Dans **Espace voyageur → Alertes → Fidélité**, ouvrir les préférences pour choisir les catégories. Toucher une alerte pour la marquer comme lue ou utiliser l’action de lecture groupée. Le bouton des cartes ouvre directement **Profil → Ma fidélité**.

- Le compte conserve les préférences et la lecture. Les six catégories sont activées au départ. Le compteur de fidélité indique les alertes non lues du flux courant.
- Le flux est synchronisé chaque minute dans l’espace voyageur actif. Il inclut les gains, utilisations et restitutions des 30 derniers jours, les récompenses accessibles, le prochain palier atteignable en un voyage crédité et les points disponibles expirant dans les sept jours.
- Seule l’émission du billet confirme l’utilisation des points. Après annulation ou expiration du dossier, seuls les points encore valides au moment de la libération sont signalés comme restitués.
- Sur une version native compatible, le voyageur peut autoriser un rappel local la veille de l’expiration à 9 h, heure de Lubumbashi. Le rappel est regroupé par date, sans montant ni nom sur l’écran verrouillé. Les dix prochaines dates sont programmées après synchronisation. La déconnexion les supprime.
- Expo Go et le web conservent le flux dans l’application. Les rappels locaux dépendent de la dernière synchronisation et des autorisations de l’appareil. Les autres événements ne déclenchent pas de push distant.

## O2 — Contrôle des règlements et rapprochement de caisse

Le mobile communique au serveur le montant net déjà payé et le numéro du dernier reçu lors des paiements et remboursements de billets et colis. Un changement depuis l’ouverture du dossier entraîne un refus et une actualisation. Après une réponse incertaine, vérifier le reçu associé à la référence avant de saisir une autre opération.

Le serveur vérifie la concordance entre les reçus et les montants enregistrés. Pour un billet, il vérifie également les affectations par siège. Pour un colis, la reprise d’un ancien paiement est incluse dans le solde sans créer un nouvel encaissement. En cas d’écart persistant, rapprocher les justificatifs et les reçus. Aucune correction automatique des écritures historiques.

La caisse suit les mouvements selon leur date et leur mode de paiement. Le bilan de clôture de la course conserve les montants connus lors de la confirmation. Un paiement ultérieur actualise le bilan courant. La part agence ventilée à la clôture ne constitue pas un deuxième mouvement de caisse. Les commissions déjà comprises dans le salaire ne sont pas à ressaisir comme dépense.

Aucune migration supplémentaire pour O2.

### O9 — Préparation à la production

Consulter le [rapport O9](AUDIT-O9.md) pour les dépendances, la configuration SMTP, les notifications Firebase et Expo, la carte Android, les sauvegardes et les vérifications de recette.

### P2 — Courrier et codes de vérification

Le développement courant utilise `MAIL_MAILER=log`. Les codes se trouvent dans les journaux Laravel locaux. Ce mode est limité aux données de test. Pour vérifier le protocole SMTP sans compte fournisseur, exécuter depuis le backend.

```powershell
node --test tests/smtp.integration.cjs
php artisan test --filter=CodeMailTest
```

Le premier test lance un récepteur SMTP temporaire sur 127.0.0.1, alloue un port libre et démarre Laravel avec SQLite en mémoire. Il vérifie les trois messages destinés au créateur d’agence, au professionnel et au voyageur, ainsi que l’absence de message pour un voyageur inconnu. Les codes restent dans la mémoire du test. Le récepteur ne vérifie ni l’authentification du fournisseur, ni le chiffrement, ni la livraison en boîte réelle.

#### Lorsque le fournisseur sera choisi

Dans l’environnement du backend uniquement, renseigner les variables suivantes. Conserver les secrets hors du dépôt et du mobile.

| Variable | Valeur attendue |
| --- | --- |
| MAIL_MAILER | smtp |
| MAIL_HOST | Nom du serveur du fournisseur |
| MAIL_SCHEME et MAIL_PORT | Selon le fournisseur, généralement smtp et 587 pour STARTTLS ou smtps et 465 pour TLS implicite |
| MAIL_REQUIRE_TLS | true. Le test sur la boucle locale désactive cette option dans son processus isolé. |
| MAIL_TIMEOUT | 15 secondes par défaut |
| MAIL_USERNAME et MAIL_PASSWORD | Identifiants du relais si authentification requise |
| MAIL_FROM_ADDRESS et MAIL_FROM_NAME | Expéditeur validé et nom Motoka |

Laisser MAIL_URL absente ou vide pour les paramètres séparés. Le contrôle ci-dessous ne valide pas une configuration par URL. Après modification, exécuter `php artisan config:clear` en local ou reconstruire le cache de configuration au déploiement.

- `php artisan motoka:mail-check` vérifie la cohérence des paramètres sans connexion et sans afficher les secrets. Il échoue volontairement tant que le transport reste en mode log.
- Pour une recette autorisée, ajouter `--to=adresse_de_test` avec une adresse réelle contrôlée par l’équipe. Cette option envoie un message sans code. Vérifier ensuite la boîte et les indésirables.
- Tester séparément les trois parcours, la durée de dix minutes et le refus de réutilisation. Vérifier que le cache des codes est partagé entre les instances.

En production, les deux routes de demande de code refusent les transports log et array, y compris dans une chaîne de secours. Un échec de création d’agence libère immédiatement la nouvelle demande de code. En récupération, le délai de 60 secondes est conservé pour éviter de distinguer les comptes.
